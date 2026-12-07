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
 * 16 kHz mono wav: the working copy for silence detection and whisper.
 */
$wavPath = $dir . '/' . $base . '-16k.wav';
$convCmd = [FFMPEG_BIN, '-y', '-i', $originalPath, '-ar', '16000', '-ac', '1', '-vn', $wavPath];
exec(implode(' ', array_map('escapeshellarg', $convCmd)) . ' 2>&1', $convOut, $convCode);
$wavOk = ($convCode === 0 && is_file($wavPath));

/*
 * The list of speech pauses: silencedetect marks every silence longer
 * than 0.4 s below -40 dB; this list is what the video cutting below
 * and (indirectly) the shortened audio version are built from.
 */
$pauses = [];
$mediaDuration = null;
if ($wavOk) {
    $probeCmd = [FFPROBE_BIN, '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $wavPath];
    $mediaDuration = (float)trim(shell_exec(implode(' ', array_map('escapeshellarg', $probeCmd)) . ' 2>/dev/null') ?? '');
    $sdCmd = [FFMPEG_BIN, '-i', $wavPath, '-af', 'silencedetect=noise=-40dB:d=0.4', '-f', 'null', '-'];
    exec(implode(' ', array_map('escapeshellarg', $sdCmd)) . ' 2>&1', $sdOut, $sdCode);
    $silStart = null;
    foreach ($sdOut as $line) {
        if (preg_match('/silence_start:\s*([0-9.]+)/', $line, $m)) {
            $silStart = (float)$m[1];
        } elseif (preg_match('/silence_end:\s*([0-9.]+)/', $line, $m) && $silStart !== null) {
            $pauses[] = ['start' => $silStart, 'end' => (float)$m[1]];
            $silStart = null;
        }
    }
    if ($silStart !== null && $mediaDuration > 0) { /* pause runs to the end of the file */
        $pauses[] = ['start' => $silStart, 'end' => $mediaDuration];
    }
}

/*
 * Shortened version, without speech pauses:
 * - audio: silenceremove cuts the silences directly in the audio stream.
 * - video: the pause list becomes a keep-list of speaking segments; both
 *   streams are cut with select/aselect so picture and sound stay in
 *   sync ("cut speech pauses from the video"). With no pauses found the
 *   video keeps only its original.
 */
$shortenedPath = $dir . '/' . $base . '-shortened.' . $ext;
$makeShortened = false;
if ($kind === 'audio') {
    $filter = 'silenceremove=start_periods=1:start_threshold=-40dB:start_silence=0.1'
            . ':stop_periods=-1:stop_duration=0.4:stop_threshold=-40dB';
    $cmd = [FFMPEG_BIN, '-y', '-i', $originalPath, '-af', $filter, '-c:a', 'libopus', '-b:a', '64k', $shortenedPath];
    $makeShortened = true;
} elseif ($mediaDuration > 0 && count($pauses) > 0) {
    $pad = 0.1; /* a little of every pause stays in, so cuts do not sound abrupt */
    $cuts = [];
    foreach ($pauses as $p) {
        $cs = $p['start'] + $pad;
        $ce = $p['end'] - $pad;
        if ($ce > $cs) { $cuts[] = [$cs, $ce]; }
    }
    $keep = [];
    $pos = 0.0;
    foreach ($cuts as $c) {
        if ($c[0] > $pos + 0.05) { $keep[] = [$pos, $c[0]]; }
        $pos = max($pos, $c[1]);
    }
    if ($mediaDuration > $pos + 0.05) { $keep[] = [$pos, $mediaDuration]; }

    if (count($keep) > 0) {
        /* trim + concat per kept segment: every segment is re-stamped from
         * zero and concatenated. Unlike select/setpts=N/FRAME_RATE this
         * keeps the natural (variable!) frame pacing of MediaRecorder
         * recordings, so picture and sound stay in sync. */
        if (count($keep) > 200) { $keep = array_slice($keep, 0, 200); }
        $filters = [];
        $concatV = '';
        $concatA = '';
        foreach ($keep as $i => $k) {
            $filters[] = sprintf('[0:v]trim=start=%.3f:end=%.3f,setpts=PTS-STARTPTS[v%d]', $k[0], $k[1], $i);
            $filters[] = sprintf('[0:a]atrim=start=%.3f:end=%.3f,asetpts=PTS-STARTPTS[a%d]', $k[0], $k[1], $i);
            $concatV .= sprintf('[v%d]', $i);
            $concatA .= sprintf('[a%d]', $i);
        }
        $filters[] = $concatV . sprintf('concat=n=%d:v=1:a=0[vc]', count($keep));
        $filters[] = $concatA . sprintf('concat=n=%d:v=0:a=1[ac]', count($keep));
        $filterComplex = implode(';', $filters);
        $cmd = [FFMPEG_BIN, '-y', '-i', $originalPath, '-filter_complex', $filterComplex,
                '-map', '[vc]', '-map', '[ac]',
                '-fps_mode:v', 'vfr',
                '-c:v', 'libvpx', '-b:v', '1.5M', '-crf', '12', '-deadline', 'realtime', '-cpu-used', '5', '-threads', '4',
                '-c:a', 'libopus', '-b:a', '64k', $shortenedPath];
        $makeShortened = true;
    }
}

$warning = null;
if (!$makeShortened) {
    if ($kind === 'video' && count($pauses) === 0) {
        $warning = 'no speech pauses found; the video was kept in its original fashion';
    }
    $shortenedPath = null;
} else {
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $ffmpegOutput, $ffmpegCode);
    if ($ffmpegCode !== 0 || !is_file($shortenedPath) || filesize($shortenedPath) === 0) {
        error_log('saverecording: ffmpeg failed (' . $ffmpegCode . '): ' . implode(' | ', array_slice($ffmpegOutput, -3)));
        if (is_file($shortenedPath)) {
            unlink($shortenedPath);
        }
        $shortenedPath = null;
        $warning = 'the shortened version could not be created; the original was kept';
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
function saverecConvWav(string $from, string $to): bool {
    $cmd = [FFMPEG_BIN, '-y', '-i', $from, '-ar', '16000', '-ac', '1', '-vn', $to];
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
    return $code === 0 && is_file($to);
}

/** One whisper pass (original language + English translation) over a wav.
 * Returns [language, segments] — segments folded into
 * {from,to,text,textEn} in the wav's own timeline, or [null, null]. */
function saverecTranscribe(string $wavPath, string $origPrefix, string $enPrefix, ?string &$warn): array
{
    $cmdT = [WHISPER_BIN, '-m', WHISPER_MODEL, '-f', $wavPath, '-l', 'auto', '-np', '-oj', '-of', $origPrefix];
    exec(implode(' ', array_map('escapeshellarg', $cmdT)) . ' 2>&1', $wOut, $wCode);
    $origJson = $origPrefix . '.json';
    if ($wCode !== 0 || !is_file($origJson)) {
        error_log('saverecording: whisper failed (' . $wCode . '): ' . implode(' | ', array_slice($wOut, -3)));
        $warn = 'the whisper transcript could not be created';
        return [null, null];
    }
    $origData = json_decode((string)file_get_contents($origJson), true);
    $language = isset($origData['result']['language']) ? (string)$origData['result']['language'] : null;
    $origSegs = [];
    foreach (($origData['transcription'] ?? []) as $seg) {
        $origSegs[] = [
            'from' => (int)($seg['offsets']['from'] ?? 0),
            'to' => (int)($seg['offsets']['to'] ?? 0),
            'text' => trim((string)($seg['text'] ?? '')),
        ];
    }

    /* English translation; skipped when the recording is English anyway.
     * The full JSON (-ojf) carries a token stream with per-token
     * millisecond offsets, so the English words can be placed under the
     * exact time windows of the original-language segments. */
    $enTexts = null;
    if ($language === 'en') {
        $enTexts = array_map(static fn(array $s): string => $s['text'], $origSegs);
    } else {
        $cmdE = [WHISPER_BIN, '-m', WHISPER_MODEL, '-f', $wavPath, '-l', 'auto', '-tr', '-np', '-ojf', '-of', $enPrefix];
        exec(implode(' ', array_map('escapeshellarg', $cmdE)) . ' 2>&1', $eOut, $eCode);
        $enJson = $enPrefix . '.json';
        if ($eCode === 0 && is_file($enJson)) {
            $enData = json_decode((string)file_get_contents($enJson), true);
            /* Flat, time-ordered token stream without special markers. */
            $enTokens = [];
            foreach (($enData['transcription'] ?? []) as $seg) {
                foreach (($seg['tokens'] ?? []) as $tok) {
                    $tokText = (string)($tok['text'] ?? '');
                    if ($tokText === '' || $tokText[0] === '[') {
                        continue; /* [_BEG_], timestamp and other special tokens */
                    }
                    $enTokens[] = [
                        'from' => (int)($tok['offsets']['from'] ?? 0),
                        'text' => $tokText,
                    ];
                }
            }
            /* Walk the tokens through the original segments' windows. */
            $enTexts = array_fill(0, count($origSegs), '');
            $tokenCount = count($enTokens);
            $ti = 0;
            foreach ($origSegs as $i => $seg) {
                while ($ti < $tokenCount && $enTokens[$ti]['from'] < $seg['to']) {
                    $enTexts[$i] .= $enTokens[$ti]['text'];
                    $ti++;
                }
            }
            while ($ti < $tokenCount) { /* trailing tokens belong to the last portion */
                $enTexts[count($origSegs) - 1] .= $enTokens[$ti]['text'];
                $ti++;
            }
        }
    }

    /* Fold both languages into one aligned list of portions. */
    $segments = [];
    foreach ($origSegs as $i => $seg) {
        $segments[] = [
            'from' => $seg['from'],
            'to' => $seg['to'],
            'text' => $seg['text'],
            'textEn' => ($enTexts !== null && isset($enTexts[$i])) ? trim($enTexts[$i]) : '',
        ];
    }
    return [$language, $segments];
}

$language = null;
$segments = null;          /* shortened timeline — the default player version */
$segmentsOriginal = null;  /* original timeline — its own whisper run */
$whisperWarn = null;

if ($shortenedPath !== null) {
    /* A) the original recording, in its own timeline */
    $wavOrig = $dir . '/' . $base . '-16k-orig.wav';
    if (saverecConvWav($originalPath, $wavOrig)) {
        [$language, $segmentsOriginal] = saverecTranscribe(
            $wavOrig, $dir . '/' . $base . '-whisper-full-orig', $dir . '/' . $base . '-whisper-full-en', $whisperWarn
        );
        @unlink($wavOrig);
    } else {
        error_log('saverecording: wav conversion (original) failed');
        $whisperWarn = 'the recording could not be prepared for whisper';
    }
    /* B) the shortened recording, in the shortened timeline */
    $wavShort = $dir . '/' . $base . '-16k.wav';
    if (saverecConvWav($shortenedPath, $wavShort)) {
        [$langShort, $segments] = saverecTranscribe(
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
    if (saverecConvWav($originalPath, $wavPath)) {
        [$language, $segments] = saverecTranscribe(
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
    'language' => $language,
    'segments' => $segments,
    'segmentsOriginal' => $segmentsOriginal,
    'pauses' => array_map(static fn(array $p): array => [
        'start' => round($p['start'], 2),
        'end' => round($p['end'], 2),
    ], $pauses),
    'warning' => $warning,
]);
