<?php
declare(strict_types=1);
/*
 * Always-current thumbnail for a cloud (Nextcloud office) attachment.
 *
 * The static thumbnail created by createoffice.php goes stale as soon as
 * the document is edited in Collabora. This endpoint re-reads the file's
 * current etag from the Nextcloud WebDAV and fetches the public preview
 * with that etag, so every edit shows up immediately. The browser can
 * cache the response (ETag / If-None-Match), so re-rendering the grid is
 * cheap: unchanged documents answer with 304.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';

$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_SESSION['questionID'] ?? ''));
$docToken = preg_replace('/[^A-Za-z0-9-]/', '', (string)($_GET['token'] ?? ''));
if ($safeID === '' || $docToken === '') { http_response_code(400); exit; }

$sidecarFile = UPLOADS_DIR . '/' . $safeID . '/' . $docToken . '.json';
if (!is_file($sidecarFile)) { http_response_code(404); exit; }
$meta = json_decode((string)file_get_contents($sidecarFile), true);
if (!is_array($meta) || ($meta['kind'] ?? '') !== 'cloud') { http_response_code(400); exit; }

$fileName = (string)($meta['stored'] ?? '');
$shareUrl = (string)($meta['nextcloudUrl'] ?? '');
$cred = json_decode((string)@file_get_contents(NEXTCLOUD_CREDENTIALS), true);
if ($fileName === '' || !is_array($cred)
    || empty($cred['base']) || empty($cred['davRoot']) || empty($cred['folder'])
    || empty($cred['user']) || empty($cred['appPassword'])) {
    http_response_code(400); exit;
}
/* recall the permissions: verify the public share, re-create it with edit
 * rights when it vanished, and persist the new link in the sidecar */
require_once __ROOT__ . '/ncshare.php';
$shr = ncEnsurePublicShare($meta, $sidecarFile, $safeID);
if (!$shr['ok']) { http_response_code(400); exit; }
$shareToken = $shr['shareToken'];
$ncBase = rtrim((string)$cred['base'], '/');
$ncAuth = $cred['user'] . ':' . $cred['appPassword'];
$davUrl = $ncBase . '/' . trim((string)$cred['davRoot'], '/')
    . '/' . trim((string)$cred['folder'], '/') . '/' . rawurlencode($safeID)
    . '/' . rawurlencode($fileName);

/* current etag of the document (changes on every edit) */
$ch = curl_init($davUrl);
curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => 'PROPFIND',
    CURLOPT_USERPWD => $ncAuth,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => ['Depth: 0', 'Content-Type: application/xml'],
    CURLOPT_POSTFIELDS => '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>',
]);
$propfind = (string)curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
$etag = '';
if ($code === 207 && preg_match('~<\w+:?getetag[^>]*>([^<]+)<~', $propfind, $m)) {
    $etag = trim(html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5), '"');
}
if ($etag === '') { http_response_code(502); exit; }

/* browser cache: unchanged document → 304 without re-fetching the preview */
header('Cache-Control: no-cache, private');
header('ETag: "' . $etag . '"');
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === '"' . $etag . '"') {
    http_response_code(304);
    exit;
}
/* HEAD probes only want the etag (thumbnail polling) — no image fetch */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    header('Content-Type: image/png');
    exit;
}

$prevUrl = $ncBase . '/apps/files_sharing/publicpreview/' . rawurlencode($shareToken)
    . '?x=400&y=566&c=' . rawurlencode($etag) . '&file=/' . rawurlencode($fileName);
$ch = curl_init($prevUrl);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
$img = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);
if ($code !== 200 || !is_string($img) || strlen($img) < 100) { http_response_code(502); exit; }

header('Content-Type: ' . (preg_match('~image/\w+~', $ctype) ? $ctype : 'image/png'));
header('Content-Length: ' . strlen($img));
echo $img;
