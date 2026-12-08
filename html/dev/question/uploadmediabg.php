<?php
declare(strict_types=1);
/*
 * uploadmediabg.php — detached background worker for uploaded audio/video.
 *
 * Started by processupload.php right after the upload is stored:
 *   php uploadmediabg.php <questionID> <token> <storedBasename>
 *
 * It runs the very same pipeline as saverecording.php (shared medialib):
 * the shortened version without speech pauses and two whisper transcripts
 * — the original timeline (whisper-full-orig/en) and, when a shortened
 * version exists, the shortened timeline (whisper-orig/en).
 *
 * The result is written into the upload's sidecar JSON; the frontend
 * polls uploadstatus.php until mediaBg leaves 'pending'.
 *
 * The sidecar's mediaBg field is the lock:
 *   pending -> running -> done | failed
 * so a worker can never double-process one file.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/medialib.php';
umask(0002);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$safeID = isset($argv[1]) ? preg_replace('/[^A-Za-z0-9_-]/', '', $argv[1]) : '';
$token = isset($argv[2]) ? preg_replace('/[^A-Za-z0-9._-]/', '', $argv[2]) : '';
$stored = isset($argv[3]) ? basename($argv[3]) : '';
if ($safeID === '' || $token === '' || $stored === ''
    || !preg_match('/^[A-Za-z0-9 ._()-]+$/', $stored) || str_contains($stored, '..')) {
    error_log('uploadmediabg: bad arguments');
    exit(1);
}

$dir = UPLOADS_DIR . '/' . $safeID;
$metaFile = $dir . '/' . $token . '.json';
$origPath = $dir . '/' . $stored;

/* ---------- lock: pending starts the work; a stale running (a killed
 * worker, e.g. after a server restart) may be re-taken after 30 min ---------- */
$meta = is_file($metaFile) ? json_decode((string)file_get_contents($metaFile), true) : null;
if (!is_array($meta)) {
    error_log('uploadmediabg: no sidecar for ' . $stored . ' — exiting');
    exit(0);
}
$bg = $meta['mediaBg'] ?? '';
$staleRunning = $bg === 'running'
    && is_file($metaFile) && (time() - (int)filemtime($metaFile)) > 30 * 60;
if ($bg !== 'pending' && !$staleRunning) {
    error_log('uploadmediabg: no pending lock for ' . $stored . ' (mediaBg=' . $bg . ') — exiting');
    exit(0);
}
if (!is_file($origPath)) {
    $meta['mediaBg'] = 'failed';
    file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
    exit(1);
}
$meta['mediaBg'] = 'running';
file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));

/* ---------- progress: written into the sidecar at every stage so
 * uploadstatus.php can serve percent + stage while the frontend polls.
 * startedAt (unix seconds) lets the browser extrapolate a time-left. */
function bgProgress(string $metaFile, int $percent, string $stage): void
{
    $meta = is_file($metaFile) ? json_decode((string)file_get_contents($metaFile), true) : null;
    if (!is_array($meta)) { return; }
    $prog = is_array($meta['mediaProgress'] ?? null) ? $meta['mediaProgress'] : [];
    if (empty($prog['startedAt'])) { $prog['startedAt'] = time(); }
    $prog['percent'] = max(1, min(99, $percent));
    $prog['stage'] = $stage;
    $meta['mediaProgress'] = $prog;
    file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
}
bgProgress($metaFile, 2, 'preparing the file');

/* a fatal error mid-pipeline must never leave the lock at 'running':
 * the shutdown handler flips it to 'failed' so the poller can stop */
register_shutdown_function(static function () use ($metaFile): void {
    $e = error_get_last();
    if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { return; }
    $meta = is_file($metaFile) ? json_decode((string)file_get_contents($metaFile), true) : null;
    if (is_array($meta) && ($meta['mediaBg'] ?? '') === 'running') {
        $meta['mediaBg'] = 'failed';
        $meta['pending'] = array_values(array_filter(
            (array)($meta['pending'] ?? []),
            static fn(string $n): bool => stripos($n, 'background') === false
        ));
        $meta['pending'][] = 'the background media processing failed';
        file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
    }
});

$kind = (string)($meta['kind'] ?? '');
$ext = (string)($meta['ext'] ?? '');
$base = $token; /* sidecar file names share the upload token */

$shortenedBase = null;   /* basename of the shortened version, or null */
$language = null;
$segments = null;          /* shortened timeline — the default player version */
$segmentsOriginal = null;  /* original timeline — its own whisper run */
$pauses = [];
$warning = null;

/* ---------- 16 kHz wav + speech-pause detection ---------- */
$wavPath = $dir . '/' . $base . '-16k.wav';
$wavOk = mediaConvWav($origPath, $wavPath);
if ($wavOk) {
    [$pauses, $mediaDuration] = mediaDetectPauses($wavPath);
} else {
    error_log('uploadmediabg: wav conversion failed for ' . $stored);
    [$pauses, $mediaDuration] = [[], null];
    $warning = 'the file could not be prepared for processing; the original was kept';
}

/* ---------- LONG media (over 3 minutes): processed in parts ----------
 * Every part of at most 3 minutes is cut and transcribed on its own,
 * the transcoded parts are glued into one shortened file and both
 * transcripts are merged back onto one continuous timeline. The original
 * is kept exactly as it is. */
if ($mediaDuration !== null && $mediaDuration > MEDIA_CHUNK_SECONDS) {
    bgProgress($metaFile, 10, 'processing in parts of 3 minutes');
    $long = mediaProcessLong($origPath, $dir, $base, $kind, $ext,
        static function (int $percent, string $stage) use ($metaFile): void {
            bgProgress($metaFile, $percent, $stage);
        });
    $pauses = $long['pauses'];
    if ($long['shortened'] !== null) { $shortenedBase = $long['shortened']; }
    $language = $long['language'];
    $segments = $long['segments'] ?: null;
    $segmentsOriginal = $long['segmentsOriginal'] ?: null;
    if ($long['warning'] !== null) {
        $warning = $warning !== null ? $warning . '; ' . $long['warning'] : $long['warning'];
    }
} elseif ($kind === 'audio' || $kind === 'video') {
/* ---------- shortened version without speech pauses ---------- */
    bgProgress($metaFile, 10, 'cutting the speech pauses');
    $shortenedPath = $dir . '/' . $base . '-shortened.' . $ext;
    $shortWarn = mediaMakeShortened($origPath, $shortenedPath, $kind, $pauses, $mediaDuration);
    if ($shortWarn === null) {
        $shortenedBase = basename($shortenedPath);
    } else {
        $warning = $warning !== null ? $warning . '; ' . $shortWarn : $shortWarn;
    }

    /* ---------- whisper: each timeline gets its own run ---------- */
    if ($shortenedBase !== null) {
    /* A) the original file, in its own timeline */
    bgProgress($metaFile, 18, 'transcribing (original timeline)');
    $wavOrig = $dir . '/' . $base . '-16k-orig.wav';
    if (mediaConvWav($origPath, $wavOrig)) {
        [$language, $segmentsOriginal] = mediaTranscribe(
            $wavOrig, $dir . '/' . $base . '-whisper-full-orig', $dir . '/' . $base . '-whisper-full-en', $wWarn
        );
        @unlink($wavOrig);
        if ($wWarn !== null) { $warning = $warning !== null ? $warning . '; ' . $wWarn : $wWarn; }
    } else {
        error_log('uploadmediabg: wav conversion (original) failed for ' . $stored);
        $warning = ($warning !== null ? $warning . '; ' : '') . 'the original timeline could not be prepared for whisper';
    }
    /* B) the shortened version, in the shortened timeline */
    bgProgress($metaFile, 55, 'transcribing (shortened timeline)');
    $wavShort = $dir . '/' . $base . '-16k.wav';
    if (is_file($wavShort) && mediaConvWav($shortenedPath, $wavShort)) {
        [$langShort, $segments] = mediaTranscribe(
            $wavShort, $dir . '/' . $base . '-whisper-orig', $dir . '/' . $base . '-whisper-en', $wShortWarn
        );
        if ($langShort !== null) { $language = $langShort; }
        if ($wShortWarn !== null) { $warning = $warning !== null ? $warning . '; shortened: ' . $wShortWarn : $wShortWarn; }
        @unlink($wavShort);
    } else {
        error_log('uploadmediabg: wav conversion (shortened) failed for ' . $stored);
        $warning = ($warning !== null ? $warning . '; ' : '') . 'the shortened timeline could not be prepared for whisper';
    }
    } else {
        /* one timeline only — the original run serves both versions */
        bgProgress($metaFile, 18, 'transcribing');
        $wav1 = $dir . '/' . $base . '-16k.wav';
        if (is_file($wav1) || mediaConvWav($origPath, $wav1)) {
            [$language, $segments] = mediaTranscribe(
                $wav1, $dir . '/' . $base . '-whisper-orig', $dir . '/' . $base . '-whisper-en', $wWarn
            );
            @unlink($wav1);
            if ($wWarn !== null) { $warning = $warning !== null ? $warning . '; ' . $wWarn : $wWarn; }
        } else {
            error_log('uploadmediabg: wav conversion failed for ' . $stored);
            $warning = ($warning !== null ? $warning . '; ' : '') . 'the transcript could not be created';
        }
    }
} /* end short path (audio/video under 3 minutes, other kinds) */

/* ---------- write the result into the sidecar ---------- */
bgProgress($metaFile, 95, 'finishing');
$meta = is_file($metaFile) ? json_decode((string)file_get_contents($metaFile), true) : $meta;
if (!is_array($meta)) { $meta = []; }
$meta['mediaBg'] = 'done';
unset($meta['mediaProgress']); /* done needs no percent — the poller stops here */
$meta['shortened'] = $shortenedBase;
$meta['language'] = $language;
$meta['transcript'] = $segments;
$meta['transcriptOriginal'] = $segmentsOriginal;
$meta['pauses'] = array_map(static fn(array $p): array => [
    'start' => round($p['start'], 2),
    'end' => round($p['end'], 2),
], $pauses);

/* the pending note about the running background work is fulfilled —
 * drop it and keep only a real warning, if there is one */
$meta['pending'] = array_values(array_filter(
    (array)($meta['pending'] ?? []),
    static fn(string $n): bool => stripos($n, 'background') === false
));
if ($warning !== null) {
    $meta['pending'][] = $warning;
    $meta['warning'] = $warning;
}
file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
exit(0);
