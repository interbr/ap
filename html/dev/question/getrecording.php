<?php
declare(strict_types=1);
/*
 * Serves a stored recording back to the audio player in writequestion.php.
 * The recordings live outside the webroot, so this endpoint is the only
 * way to play them; it checks the question session and supports HTTP
 * range requests so the player can seek.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
$file = basename((string)($_GET['f'] ?? ''));
if ($safeID === '' || $file === ''
    || !preg_match('/^[A-Za-z0-9._-]+-(a|v)-[a-f0-9]{8}-(original|shortened)\.(webm|mp4|ogg)$/', $file)
        && !preg_match('/^[A-Za-z0-9._-]+-(a|v)-[a-f0-9]{8}-poster\.jpg$/', $file)) {
    http_response_code(400);
    exit('Bad request');
}

/* ---------- attachment access policy (see serveupload.php) ----------
 * Open while the question is in the writing process; CLOSED for the
 * question zone once verify/sent set the marker — then only an answering
 * agent's HDFEPPANSW session bound to this question may serve it. */
require_once __ROOT__ . '/questionassentin-common.php';
$qaAnswerZone = (session_name() === 'HDFEPPANSW');
if ($qaAnswerZone !== qaUploadBlocked($safeID)) {
    header('Cache-Control: no-store');
    http_response_code(403);
    exit('Attachments closed');
}
$path = RECORDINGS_DIR . '/' . $safeID . '/' . $file;
if (!is_file($path) || !str_starts_with(realpath($path), (string)realpath(RECORDINGS_DIR))) {
    http_response_code(404);
    exit('Not found');
}

/* MIME type by kind marker in the name (a = audio, v = video) and extension. */
$isVideo = str_contains($file, '-v-');
if (str_ends_with($file, '-poster.jpg')) {
    $mime = 'image/jpeg'; /* the grid-cell poster frame */
} elseif (($ext = pathinfo($file, PATHINFO_EXTENSION)) === 'mp4') {
    $mime = $isVideo ? 'video/mp4' : 'audio/mp4';
} elseif ($ext === 'ogg') {
    $mime = 'audio/ogg';
} else {
    $mime = $isVideo ? 'video/webm' : 'audio/webm';
}

$size = (int)filesize($path);
header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('Cache-Control: private, no-store');

$start = 0;
$end = $size - 1;
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] !== '') {
        $start = (int)$m[1];
    }
    if ($m[2] !== '') {
        $end = min((int)$m[2], $size - 1);
    }
    if ($start > $end || $start >= $size) {
        header('HTTP/1.1 416 Range Not Satisfiable');
        header('Content-Range: bytes */' . $size);
        exit;
    }
    header('HTTP/1.1 206 Partial Content');
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
} else {
    header('Content-Length: ' . $size);
    if ($end < 0) {
        exit;
    }
}

$fp = fopen($path, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit;
}
fseek($fp, $start);
$remaining = $end - $start + 1;
while ($remaining > 0 && !feof($fp)) {
    $chunk = fread($fp, (int)min(8192, $remaining));
    if ($chunk === false) {
        break;
    }
    print $chunk;
    $remaining -= strlen($chunk);
    flush();
}
fclose($fp);
