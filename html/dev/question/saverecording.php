<?php
declare(strict_types=1);
/*
 * Receives an audio or video recording made in writequestion.php and stores
 * it outside the webroot in two versions:
 *   - the original recording, exactly as it was captured, and
 *   - a shortened version without speech pauses (silences removed via ffmpeg).
 * It then transcribes the recording with whisper.cpp twice: once in the
 * detected original language and once translated to English, and returns
 * the aligned segment portions together with the file names.
 * The recordings are served back only through getrecording.php.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/medialib.php';
require_once __ROOT__ . '/qa_session.php';
umask(0002); /* recordings and directories stay writable for the www-data group */
header('Content-Type: application/json; charset=UTF-8');

function respond(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$kind = isset($_POST['kind']) ? (string)$_POST['kind'] : '';
if ($questionID === '' || !in_array($kind, ['audio', 'video'], true)) {
    respond(400, ['ok' => false, 'error' => 'Missing question ID or recording kind']);
}

if (!isset($_FILES['recording']) || !is_uploaded_file($_FILES['recording']['tmp_name'] ?? '')) {
    respond(400, ['ok' => false, 'error' => 'No recording received']);
}
$upload = $_FILES['recording'];
if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    respond(400, ['ok' => false, 'error' => 'The upload failed (code ' . (int)$upload['error'] . ')']);
}
if (($upload['size'] ?? 0) <= 0 || ($upload['size'] ?? 0) > 64 * 1024 * 1024) {
    respond(413, ['ok' => false, 'error' => 'The recording is empty or larger than 64 MB']);
}

/* Keep audio and video apart; MediaRecorder normally produces webm. */
$mimeType = strtolower((string)($upload['type'] ?? ''));
$allowed = ['audio/webm', 'audio/ogg', 'audio/mp4', 'video/webm', 'video/mp4'];
if ($mimeType !== '' && !in_array($mimeType, $allowed, true)) {
    respond(415, ['ok' => false, 'error' => 'Unsupported recording type: ' . $mimeType]);
}
$ext = ($mimeType === 'audio/mp4' || $mimeType === 'video/mp4') ? 'mp4' : 'webm';

/* Recordings are grouped per question ID; only safe characters survive. */
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
if ($safeID === '') {
    respond(400, ['ok' => false, 'error' => 'Invalid question ID']);
}
/* the "question is sent" marker locks the question complex against uploads */
require_once __ROOT__ . '/questionassentin-common.php';
if (qaUploadBlocked($safeID)) {
    error_log('saverecording: refused for sent question ' . $safeID);
    respond(403, ['ok' => false, 'error' => 'This question was sent — recordings are no longer allowed.']);
}
$dir = RECORDINGS_DIR . '/' . $safeID;
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    error_log('saverecording: cannot create directory ' . $dir);
    respond(500, ['ok' => false, 'error' => 'Storage problem on the server']);
}
chmod($dir, 0775);

/* The kind travels in the name so getrecording.php can pick the MIME type. */
$base = gmdate('Ymd-His') . '-' . ($kind === 'audio' ? 'a' : 'v') . '-' . bin2hex(random_bytes(4));
$originalPath = $dir . '/' . $base . '-original.' . $ext;
if (!move_uploaded_file($upload['tmp_name'], $originalPath)) {
    error_log('saverecording: cannot move upload to ' . $originalPath);
    respond(500, ['ok' => false, 'error' => 'The recording could not be stored']);
}
chmod($originalPath, 0664);

/*
 * 16 kHz mono wav (the whisper working copy) and the speech-pause list:
 * both from the shared media library (the same pipeline the background
 * worker runs for uploaded audio/video).
 */
$wavPath = $dir . '/' . $base . '-16k.wav';
$wavOk = mediaConvWav($originalPath, $wavPath);
[$pauses, $mediaDuration] = $wavOk ? mediaDetectPauses($wavPath) : [[], null];

/*
 * Poster frame for video recordings: the grid cell shows it instead of
 * loading the whole video. Served by getrecording.php like the media.
 */
$poster = null;
if ($kind === 'video') {
    $posterFile = $dir . '/' . $base . '-poster.jpg';
    exec(implode(' ', array_map('escapeshellarg', [
        FFMPEG_BIN, '-y', '-ss', '1', '-i', $originalPath,
        '-frames:v', '1', '-vf', "scale='min(400,iw)':-1", $posterFile,
    ])) . ' 2>&1', $pOut, $pCode);
    if ($pCode === 0 && is_file($posterFile)) {
        chmod($posterFile, 0664);
        $poster = basename($posterFile);
    }
}

/*
 * LONG recordings (over 3 minutes) run through the chunked pipeline:
 * parts of at most 3 minutes are cut and transcribed on their own, the
 * transcoded parts are glued into one shortened file and both transcripts
 * are merged back onto one continuous timeline (the same pipeline the
 * background worker runs for uploaded media).
 */
$longResult = null;
if ($mediaDuration !== null && $mediaDuration > MEDIA_CHUNK_SECONDS) {
    $longResult = mediaProcessLong($originalPath, $dir, $base, $kind, $ext);
    $pauses = $longResult['pauses'];
}

/*
 * Shortened version, without speech pauses — built by the shared media
 * library (the same pipeline the background worker runs for uploaded
 * audio/video). Returns null on success or a warning string; the warning
 * keeps only the original. (Short recordings only — long ones were
 * processed in parts above.)
 */
$shortenedPath = $dir . '/' . $base . '-shortened.' . $ext;
$warning = null;
if ($longResult !== null) {
    if ($longResult['shortened'] !== null) {
        $shortenedPath = $dir . '/' . $longResult['shortened'];
    } else {
        $shortenedPath = null;
        $warning = $longResult['warning'];
    }
} else {
    $warning = mediaMakeShortened($originalPath, $shortenedPath, $kind, $pauses, $mediaDuration);
    if ($warning !== null) {
        $shortenedPath = null;
    }
}

/*
 * Whisper transcription — each version gets its OWN transcript, so the
 * portions follow the timecode of the media actually playing:
 *   - the original recording  -> whisper-full-orig / whisper-full-en
 *                                (the original timeline)
 *   - the shortened recording -> whisper-orig / whisper-en (the shortened
 *                                timeline; the shape the frontend already
 *                                consumes for its default "Shortened"
 *                                version, so nothing old breaks)
 * Without a shortened version there is only one timeline: a single run is
 * written under the plain names and serves both versions.
 * Both runs produce the original language and, when it is not English
 * already, the English translation; segments stay aligned by index.
 */
$language = null;
$segments = null;          /* shortened timeline — the default player version */
$segmentsOriginal = null;  /* original timeline — its own whisper run */
$whisperWarn = null;

if ($longResult !== null) {
    /* the chunked pipeline already transcribed both timelines */
    $language = $longResult['language'];
    $segments = $longResult['segments'] ?: null;
    $segmentsOriginal = $longResult['segmentsOriginal'] ?: null;
    if ($longResult['warning'] !== null) { $whisperWarn = $longResult['warning']; }
} elseif ($shortenedPath !== null) {
    /* A) the original recording, in its own timeline */
    $wavOrig = $dir . '/' . $base . '-16k-orig.wav';
    if (mediaConvWav($originalPath, $wavOrig)) {
        [$language, $segmentsOriginal] = mediaTranscribe(
            $wavOrig, $dir . '/' . $base . '-whisper-full-orig', $dir . '/' . $base . '-whisper-full-en', $whisperWarn
        );
        @unlink($wavOrig);
    } else {
        error_log('saverecording: wav conversion (original) failed');
        $whisperWarn = 'the recording could not be prepared for whisper';
    }
    /* B) the shortened recording, in the shortened timeline */
    $wavShort = $dir . '/' . $base . '-16k.wav';
    if (mediaConvWav($shortenedPath, $wavShort)) {
        [$langShort, $segments] = mediaTranscribe(
            $wavShort, $dir . '/' . $base . '-whisper-orig', $dir . '/' . $base . '-whisper-en', $wShortWarn
        );
        if ($langShort !== null) { $language = $langShort; }
        if ($wShortWarn !== null) { $whisperWarn = $whisperWarn ? $whisperWarn . '; shortened: ' . $wShortWarn : $wShortWarn; }
        @unlink($wavShort);
    } else {
        error_log('saverecording: wav conversion (shortened) failed');
        $whisperWarn = ($whisperWarn ? $whisperWarn . '; ' : '') . 'the shortened version could not be prepared for whisper';
    }
} else {
    /* one timeline only — the original run serves both versions */
    $wavPath = $dir . '/' . $base . '-16k.wav';
    if (mediaConvWav($originalPath, $wavPath)) {
        [$language, $segments] = mediaTranscribe(
            $wavPath, $dir . '/' . $base . '-whisper-orig', $dir . '/' . $base . '-whisper-en', $whisperWarn
        );
        @unlink($wavPath);
    } else {
        error_log('saverecording: wav conversion failed');
        $whisperWarn = 'the recording could not be prepared for whisper';
    }
}
if ($whisperWarn !== null) {
    $warning = ($warning ? $warning . '; ' : '') . $whisperWarn;
}

respond(200, [
    'ok' => true,
    'original' => basename($originalPath),
    'shortened' => $shortenedPath !== null ? basename($shortenedPath) : null,
    'poster' => $poster,
    'language' => $language,
    'segments' => $segments,
    'segmentsOriginal' => $segmentsOriginal,
    'pauses' => array_map(static fn(array $p): array => [
        'start' => round($p['start'], 2),
        'end' => round($p['end'], 2),
    ], $pauses),
    'warning' => $warning,
]);
