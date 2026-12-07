<?php
declare(strict_types=1);
/*
 * mediaretry.php — re-runs the background media processing of an uploaded
 * audio/video whose worker ended in 'failed' (speech-pause removal, both
 * whisper transcripts, translation).
 *
 * The frontend calls it with p=<storedBasename> when the player or grid
 * shows the Retry button. The access policy is the one of uploadstatus.php:
 * only the question-zone session of an unsent question or an answering
 * agent's bound session may retry. The sidecar's mediaBg is reset to
 * 'pending' and the detached worker (uploadmediabg.php) is started again —
 * it re-takes the lock exactly like the first run after the upload.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function respond(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
$rel = (string)($_POST['p'] ?? $_GET['p'] ?? '');
if ($safeID === '' || $rel === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $rel) || str_contains($rel, '..')) {
    respond(400, ['ok' => false, 'error' => 'Bad request']);
}

require_once __ROOT__ . '/questionassentin-common.php';
$qaAnswerZone = (session_name() === 'HDFEPPANSW');
if ($qaAnswerZone !== qaUploadBlocked($safeID)) {
    respond(403, ['ok' => false, 'error' => 'Attachments closed']);
}

/* the file must exist and belong to this question's uploads directory */
$attDir = realpath(UPLOADS_DIR . '/' . $safeID);
if ($attDir === false || !is_file($attDir . '/' . $rel)) {
    respond(404, ['ok' => false, 'error' => 'Not found']);
}

/* find the sidecar: exactly one token json names this stored file */
$metaFile = null;
$meta = null;
foreach (glob($attDir . '/*.json') ?: [] as $metaCandidate) {
    if (basename($metaCandidate) === 'mediaextras.json') { continue; }
    $m = json_decode((string)file_get_contents($metaCandidate), true);
    if (is_array($m) && basename((string)($m['stored'] ?? '')) === $rel) {
        $metaFile = $metaCandidate;
        $meta = $m;
        break;
    }
}
if ($meta === null) {
    respond(404, ['ok' => false, 'error' => 'Not found']);
}
if (($meta['kind'] ?? '') !== 'audio' && ($meta['kind'] ?? '') !== 'video') {
    respond(400, ['ok' => false, 'error' => 'Not a media file']);
}

/* only a FAILED processing may be retried — a stale 'running' (a killed
 * worker, e.g. after a server restart) counts as failed after 30 min,
 * exactly the threshold uploadstatus.php reports it with */
$bg = (string)($meta['mediaBg'] ?? '');
$staleRunning = $bg === 'running'
    && is_file($metaFile) && (time() - (int)filemtime($metaFile)) > 30 * 60;
if ($bg !== 'failed' && !$staleRunning) {
    respond(409, ['ok' => false,
        'error' => $bg === 'pending' || $bg === 'running'
            ? 'still processing' : 'nothing to retry']);
}

/* fresh pending state: drop everything the failed run may have left */
$meta['mediaBg'] = 'pending';
unset($meta['mediaProgress'], $meta['shortened'], $meta['transcript'],
    $meta['transcriptOriginal'], $meta['language'], $meta['pauses'], $meta['warning']);
$meta['pending'] = array_values(array_filter(
    (array)($meta['pending'] ?? []),
    static fn(string $n): bool => stripos($n, 'processing failed') === false
        && stripos($n, 'background') === false
));
$meta['pending'][] = 'the shortened version and the transcript are being prepared in the background';
file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));

/* detached background worker — the same launch processupload.php uses */
$token = basename($metaFile, '.json');
$workerCmd = 'nohup ' . escapeshellarg(MEDIA_PHP_BIN) . ' '
    . escapeshellarg(__ROOT__ . '/uploadmediabg.php') . ' '
    . escapeshellarg($safeID) . ' '
    . escapeshellarg($token) . ' '
    . escapeshellarg($rel)
    . ' >/dev/null 2>&1 &';
exec($workerCmd);

respond(200, ['ok' => true, 'mediaBg' => 'pending', 'stored' => $rel]);
