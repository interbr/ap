<?php
declare(strict_types=1);
/*
 * Serves stored uploads and their page thumbnails back to the attachment
 * area. Files live outside the webroot; this endpoint is the only way to
 * fetch them and checks the question session. Range requests are supported
 * for audio/video replay.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
$rel = (string)($_GET['p'] ?? '');
if ($safeID === '' || $rel === '' || !preg_match('/^[A-Za-z0-9._\/-]+$/', $rel) || str_contains($rel, '..')) {
    http_response_code(400);
    exit('Bad request');
}

/* ---------- attachment access policy ----------
 * While the question is in the writing process (no verify/sent marker)
 * the author's question-zone session may fetch its attachments via the
 * website. Once the question was given to verify or sent to the agents,
 * the attachments are CLOSED for the question zone: only an answering
 * agent's session (HDFEPPANSW answer zone, bound to this question) may
 * serve them. Direct URL access without a bound session never reaches a
 * file at all — the path is built from the session's question ID only. */
require_once __ROOT__ . '/questionassentin-common.php';
$qaAnswerZone = (session_name() === 'HDFEPPANSW');
if ($qaAnswerZone !== qaUploadBlocked($safeID)) {
    header('Cache-Control: no-store');
    http_response_code(403);
    exit('Attachments closed');
}
$baseDir = realpath(UPLOADS_DIR . '/' . $safeID);
$path = realpath(UPLOADS_DIR . '/' . $safeID . '/' . $rel);
if ($baseDir === false || $path === false || !str_starts_with($path, $baseDir) || !is_file($path)) {
    http_response_code(404);
    exit('Not found');
}

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
    'tif' => 'image/tiff', 'tiff' => 'image/tiff',
    'pdf' => 'application/pdf',
    'txt' => 'text/plain', 'html' => 'text/html', 'htm' => 'text/html',
    'abw' => 'text/xml', 'rtf' => 'application/rtf',
    'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'odt' => 'application/vnd.oasis.opendocument.text',
    'wav' => 'audio/wav', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg',
    'm4a' => 'audio/mp4', 'flac' => 'audio/flac', 'opus' => 'audio/opus', 'weba' => 'audio/webm',
    'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
    'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo',
];
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=3600');

$size = (int)filesize($path);
$start = 0;
$end = $size - 1;
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] !== '') { $start = (int)$m[1]; }
    if ($m[2] !== '') { $end = min((int)$m[2], $size - 1); }
    if ($start > $end || $start >= $size) {
        header('HTTP/1.1 416 Range Not Satisfiable');
        header('Content-Range: bytes */' . $size);
        exit;
    }
    header('HTTP/1.1 206 Partial Content');
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
} else {
    header('Content-Length: ' . $size);
    if ($end < 0) { exit; }
}

$fp = fopen($path, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit;
}
fseek($fp, $start);
$remaining = $end - $start + 1;
while ($remaining > 0 && !feof($fp)) {
    $chunk = fread($fp, (int)min(65536, $remaining));
    if ($chunk === false) { break; }
    print $chunk;
    $remaining -= strlen($chunk);
    flush();
}
fclose($fp);
