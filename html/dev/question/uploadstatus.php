<?php
declare(strict_types=1);
/*
 * uploadstatus.php — polling endpoint for the background processing of
 * uploaded audio/video. The frontend asks every few seconds:
 *   uploadstatus.php?p=<storedBasename>
 * and receives the media-processing part of the upload's sidecar JSON:
 *   { ok, mediaBg, kind, name, stored, shortened, language,
 *     transcript, transcriptOriginal, pending, warning }
 * The access policy is the one of serveupload.php: only the question-zone
 * session of an unsent question or an answering agent's bound session may
 * read a status at all.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
$rel = (string)($_GET['p'] ?? '');
if ($safeID === '' || $rel === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $rel) || str_contains($rel, '..')) {
    http_response_code(400);
    exit('{"ok":false,"error":"Bad request"}');
}

require_once __ROOT__ . '/questionassentin-common.php';
$qaAnswerZone = (session_name() === 'HDFEPPANSW');
if ($qaAnswerZone !== qaUploadBlocked($safeID)) {
    http_response_code(403);
    exit('{"ok":false,"error":"Attachments closed"}');
}

/* the file must exist and belong to this question's uploads directory */
$attDir = realpath(UPLOADS_DIR . '/' . $safeID);
if ($attDir === false || !is_file($attDir . '/' . $rel)) {
    http_response_code(404);
    exit('{"ok":false,"error":"Not found"}');
}

/* find the sidecar: exactly one token json names this stored file */
$meta = null;
foreach (glob($attDir . '/*.json') ?: [] as $metaFile) {
    if (basename($metaFile) === 'mediaextras.json') { continue; }
    $m = json_decode((string)file_get_contents($metaFile), true);
    if (is_array($m) && basename((string)($m['stored'] ?? '')) === $rel) {
        $meta = $m;
        break;
    }
}
if ($meta === null) {
    http_response_code(404);
    exit('{"ok":false,"error":"Not found"}');
}

$metaBg = $meta['mediaBg'] ?? null;
/* recovery: a worker killed mid-run (server restart …) can never flip its
 * 'running' marker — if the sidecar has been silent for 30+ minutes the
 * status reports 'failed' instead of making the frontend poll forever */
if ($metaBg === 'running'
    && ($sidecarMtime = @filemtime($attDir . '/' . basename((string)($meta['token'] ?? '')) . '.json')) !== false
    && (time() - $sidecarMtime) > 30 * 60) {
    $metaBg = 'failed';
}

echo json_encode([
    'ok' => true,
    'mediaBg' => $metaBg,
    /* {percent, stage, startedAt} while the worker runs — the browser
     * shows the bar and extrapolates the time left from it */
    'mediaProgress' => isset($meta['mediaProgress']) && is_array($meta['mediaProgress'])
        ? $meta['mediaProgress'] : null,
    'kind' => $meta['kind'] ?? null,
    'name' => $meta['name'] ?? null,
    'stored' => $rel,
    'shortened' => $meta['shortened'] ?? null,
    'language' => $meta['language'] ?? null,
    /* the same {language, segments} shape the reader and the frontend use */
    'transcript' => !empty($meta['transcript'])
        ? ['language' => (string)($meta['language'] ?? '?'), 'segments' => $meta['transcript']]
        : null,
    'transcriptOriginal' => !empty($meta['transcriptOriginal'])
        ? ['language' => (string)($meta['language'] ?? '?'), 'segments' => $meta['transcriptOriginal']]
        : null,
    'pending' => $meta['pending'] ?? [],
    'warning' => $meta['warning'] ?? null,
], JSON_UNESCAPED_UNICODE);
