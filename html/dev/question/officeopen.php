<?php
declare(strict_types=1);
/*
 * Opens a created office document directly in Collabora (cool.html),
 * bypassing the Nextcloud share page:
 *   - mints a fresh WOPI token by loading the richdocuments editor page,
 *   - passes a guest display name for the Collabora session
 *     (POST /ocs/v2.php/apps/richdocuments/api/v1/wopi/guestname),
 *   - returns the ready-to-use iframe URL with WOPISrc and access token.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';
header('Content-Type: application/json; charset=utf-8');

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
if ($safeID === '') { http_response_code(400); exit(json_encode(['ok' => false, 'error' => 'no question in session'])); }

$docToken = preg_replace('/[^A-Za-z0-9-]/', '', (string)($_POST['token'] ?? ''));
if ($docToken === '') { http_response_code(400); exit(json_encode(['ok' => false, 'error' => 'no document token'])); }
$guestName = trim((string)($_POST['name'] ?? ''));
if (mb_strlen($guestName) > 64) { $guestName = mb_substr($guestName, 0, 64); }

$sidecarFile = UPLOADS_DIR . '/' . $safeID . '/' . $docToken . '.json';
if (!is_file($sidecarFile)) { http_response_code(404); exit(json_encode(['ok' => false, 'error' => 'document not found'])); }
$meta = json_decode((string)file_get_contents($sidecarFile), true);
if (!is_array($meta) || ($meta['kind'] ?? '') !== 'cloud') { http_response_code(400); exit(json_encode(['ok' => false, 'error' => 'not an office document'])); }

$shareUrl = (string)($meta['nextcloudUrl'] ?? '');
$fileName = (string)($meta['stored'] ?? '');
$cred = json_decode((string)@file_get_contents(NEXTCLOUD_CREDENTIALS), true);
if ($fileName === '' || !is_array($cred) || empty($cred['base'])) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'the Nextcloud link of this document is incomplete']));
}
/* recall the permissions: verify the public share, re-create it with edit
 * rights when it vanished, and persist the new link in the sidecar */
require_once __ROOT__ . '/ncshare.php';
$shr = ncEnsurePublicShare($meta, $sidecarFile, $safeID);
if (!$shr['ok']) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'no public share could be established for this document']));
}
$meta = $shr['meta'];
$shareToken = $shr['shareToken'];
$ncBase = rtrim((string)$cred['base'], '/');

$httpGet = function (string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, (string)$out];
};

/* ---- load the richdocuments public editor page: mints the WOPI token ---- */
$editorUrl = $ncBase . '/index.php/apps/richdocuments/public?shareToken=' . rawurlencode($shareToken)
    . '&fileName=' . rawurlencode('/' . $fileName);
[$pageCode, $pageHtml] = $httpGet($editorUrl);
if ($pageCode !== 200) {
    http_response_code(502);
    exit(json_encode(['ok' => false, 'error' => 'the Nextcloud editor page could not be loaded (HTTP ' . $pageCode . ')']));
}

$pickState = function (string $html, string $name): ?array {
    if (!preg_match('~id="initial-state-richdocuments-' . $name . '"[^>]*value="([^"]*)"~', $html, $m)) { return null; }
    $dec = json_decode(base64_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')), true);
    return is_array($dec) ? $dec : null;
};
$doc = $pickState($pageHtml, 'document');
if ($doc === null || empty($doc['token']) || empty($doc['fileId']) || empty($doc['urlsrc'])) {
    http_response_code(502);
    exit(json_encode(['ok' => false, 'error' => 'the editor page did not contain a document token']));
}
$wopiToken = (string)$doc['token'];
$fileId = (string)$doc['fileId'];
$urlSrc = (string)$doc['urlsrc'];
$ttl = (int)($doc['token_ttl'] ?? 0);

/* ---- pass the display name for this Collabora session ---- */
$nameApplied = false;
if ($guestName !== '') {
    $ch = curl_init($ncBase . '/ocs/v2.php/apps/richdocuments/api/v1/wopi/guestname');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['OCS-APIRequest: true'],
        CURLOPT_POSTFIELDS => http_build_query([
            'access_token' => $wopiToken,
            'guestName' => $guestName,
        ]),
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $nameApplied = ($code === 200);
}

/* ---- same-origin proxy: when the local Collabora proxy location is
 * active (see collabora-proxy-nginx.txt), the editor is served from
 * https://hdfepp.io/browser/... — same origin as this page, so the
 * frame-ancestors CSP of the Collabora server no longer restricts the
 * iframe. Probed cheaply, cached for 10 minutes. ---- */
$useProxy = false;
$probeFile = sys_get_temp_dir() . '/hdfepp-collabora-proxy.cache';
if (is_file($probeFile) && (time() - (int)filemtime($probeFile)) < 600) {
    $useProxy = trim((string)file_get_contents($probeFile)) === '1';
} else {
    /* /cool/websocket is the one path whose answer differs clearly:
     * proxied → coolwsd answers 400 (websocket expected), not proxied →
     * local nginx 404 (no such location/file). */
    $ch = curl_init('https://hdfepp.io/cool/websocket');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_RESOLVE => ['hdfepp.io:443:127.0.0.1'],
    ]);
    curl_exec($ch);
    $probeCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $useProxy = ($probeCode !== 0 && $probeCode !== 404);
    @file_put_contents($probeFile, $useProxy ? '1' : '0');
}

$wopiSrc = $ncBase . '/index.php/apps/richdocuments/wopi/files/' . $fileId;
$coolUrl = $urlSrc . (str_ends_with($urlSrc, '?') ? '' : '&') . 'WOPISrc=' . rawurlencode($wopiSrc);
if ($useProxy && preg_match('~^https://[^/]+(/browser/.*)$~', $coolUrl, $pm)) {
    $coolUrl = 'https://hdfepp.io' . $pm[1];
}

echo json_encode([
    'ok' => true,
    'coolUrl' => $coolUrl,
    'proxy' => $useProxy,
    'accessToken' => $wopiToken,
    'accessTokenTtl' => ($ttl > 0 ? $ttl * 1000 : 0),
    'nameApplied' => $nameApplied,
    'name' => $guestName,
], JSON_UNESCAPED_SLASHES);
