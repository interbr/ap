<?php
declare(strict_types=1);
/*
 * Creates a new, empty office document (Writer / Calc / Impress / Draw),
 * stores it in the uploads dir and pushes it to the question's Nextcloud
 * folder. The browser receives the Collabora deep link and opens the file
 * for editing. Files without page rendering: the grid cell links straight
 * into Collabora.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';
header('Content-Type: application/json; charset=utf-8');

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
if ($safeID === '') { http_response_code(400); exit(json_encode(['ok' => false, 'error' => 'no question in session'])); }
/* the "question is sent" marker locks the question complex against uploads */
require_once __ROOT__ . '/questionassentin-common.php';
if (qaUploadBlocked($safeID)) {
    error_log('createoffice: refused for sent question ' . $safeID);
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'This question was sent — new documents are no longer allowed.']));
}

$app = (string)($_POST['app'] ?? '');
$apps = [
    'writer'   => ['odt', 'application/vnd.oasis.opendocument.text',       'Writer',   'text'],
    'calc'     => ['ods', 'application/vnd.oasis.opendocument.spreadsheet', 'Calc',     'spreadsheet'],
    'impress'  => ['odp', 'application/vnd.oasis.opendocument.presentation', 'Impress', 'presentation'],
    'draw'     => ['odg', 'application/vnd.oasis.opendocument.graphics',    'Draw',     'drawing'],
];
if (!isset($apps[$app])) { http_response_code(400); exit(json_encode(['ok' => false, 'error' => 'unknown app'])); }
[$ext, $mime, $appName, $bodyKind] = $apps[$app];

$pending = [];
$token = date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
$dir = UPLOADS_DIR . '/' . $safeID;
if (!is_dir($dir)) { mkdir($dir, 0775, true); }
chmod($dir, 0775); /* group-writable so the felix group can manage the files */
$fileName = $appName . '-' . $token . '.' . $ext;
$stored = $dir . '/' . $fileName;

/* ---------- build a minimal but valid ODF package ---------- */
$w = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
   . 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
   . 'xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" '
   . 'xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" '
   . 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" '
   . 'xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0"';

$officeBodies = [
    'text'        => '<office:text><text:p/></office:text>',
    'spreadsheet' => '<office:spreadsheet><table:table table:name="Sheet1"/></office:spreadsheet>',
    'presentation'=> '<office:presentation><draw:page draw:name="page1"/></office:presentation>',
    'drawing'     => '<office:drawing><draw:page draw:name="page1"/></office:drawing>',
];

$content = '<?xml version="1.0" encoding="UTF-8"?>'
    . '<office:document-content ' . $w . ' office:version="1.2">'
    . '<office:body>' . $officeBodies[$bodyKind] . '</office:body>'
    . '</office:document-content>';

$styles = '<?xml version="1.0" encoding="UTF-8"?>'
    . '<office:document-styles xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" office:version="1.2">'
    . '<office:styles/></office:document-styles>';

$manifest = '<?xml version="1.0" encoding="UTF-8"?>'
    . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
    . '<manifest:file-entry manifest:full-path="/" manifest:media-type="' . $mime . '"/>'
    . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
    . '<manifest:file-entry manifest:full-path="styles.xml" manifest:media-type="text/xml"/>'
    . '</manifest:manifest>';

$zip = new ZipArchive();
if ($zip->open($stored, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'could not create the document file']));
}
/* mimetype must be the first entry, uncompressed */
$zip->addFromString('mimetype', $mime);
$zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
$zip->addFromString('META-INF/manifest.xml', $manifest);
$zip->addFromString('styles.xml', $styles);
$zip->addFromString('content.xml', $content);
$zip->close();
chmod($stored, 0664);

/* ---------- push to Nextcloud (WebDAV), get the Collabora deep link ---------- */
$nextcloudUrl = null;
$nextcloudEditUrl = null;
$thumbRel = null;
$nextcloudPath = null;
$cred = json_decode((string)@file_get_contents(NEXTCLOUD_CREDENTIALS), true);
if (is_array($cred) && !empty($cred['base']) && !empty($cred['davRoot']) && !empty($cred['folder']) && !empty($cred['appPassword'])) {
    $ncBase = rtrim((string)$cred['base'], '/');
    $ncAuth = $cred['user'] . ':' . $cred['appPassword'];
    $ncDav = $ncBase . '/' . trim((string)$cred['davRoot'], '/');
    $nextcloudPath = '/' . trim((string)$cred['folder'], '/') . '/' . $safeID;

    $ncHttp = function (string $method, string $url, ?string $body = null) use ($ncAuth): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERPWD => $ncAuth,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Content-Type: application/xml', 'User-Agent: hdfepp-question/1.0'],
        ]);
        if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, (string)$out];
    };

    /* folders first; 405 means they already exist */
    foreach ([trim((string)$cred['folder'], '/'), $nextcloudPath] as $ncFolder) {
        $ncHttp('MKCOL', $ncDav . '/' . $ncFolder . '/');
    }

    /* public share with edit rights (OCS Shares API): the office document
     * is then usable without a Nextcloud login; permissions 15 (read,
     * update, create, delete) — smaller sets as fallback */
    $ncShare = function (string $internalPath) use ($ncBase, $ncAuth): ?array {
        foreach ([15, 3, 1] as $perm) {
            $ch = curl_init($ncBase . '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_USERPWD => $ncAuth,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['OCS-APIRequest: true'],
                CURLOPT_POSTFIELDS => http_build_query([
                    'path' => $internalPath,
                    'shareType' => 3,
                    'permissions' => $perm,
                ]),
            ]);
            $out = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300) {
                $j = json_decode((string)$out, true);
                $d = $j['ocs']['data'] ?? null;
                if (is_array($d) && !empty($d['url'])) {
                    return ['url' => $d['url'], 'token' => (string)($d['token'] ?? ''), 'permissions' => $perm];
                }
            }
        }
        return null;
    };

    [$putCode] = $ncHttp('PUT', $ncDav . '/' . $nextcloudPath . '/' . rawurlencode($fileName),
        (string)file_get_contents($stored));
    if ($putCode === 201 || $putCode === 204) {
        /* file id for the internal deep link /f/<id>?openfile=true */
        $propfind = '<?xml version="1.0"?>'
            . '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
            . '<d:prop><oc:fileid/></d:prop></d:propfind>';
        [$pfCode, $pfXml] = $ncHttp('PROPFIND', $ncDav . '/' . $nextcloudPath . '/', $propfind);
        $fileId = null;
        if ($pfCode >= 200 && $pfCode < 300
            && preg_match('~<d:href>[^<]*/' . preg_quote($fileName, '~') . '</d:href>.*?<oc:fileid>(\d+)</oc:fileid>~s', $pfXml, $m)) {
            $fileId = $m[1];
        }
        if ($fileId !== null) {
            $nextcloudUrl = $ncBase . '/f/' . $fileId . '?openfile=true';
        } else {
            $nextcloudUrl = $ncBase . '/apps/files/files?dir=' . rawurlencode($nextcloudPath);
            $pending[] = 'the Nextcloud file id could not be read — open the folder instead';
        }
        /* the public link with edit rights is what the browser opens */
        $share = $ncShare($nextcloudPath . '/' . $fileName);
        if ($share) {
            $nextcloudEditUrl = $share['url'];
            /* thumbnail via the public preview endpoint (no login needed);
             * it shows in the grid unless the document is opened as an
             * office document */
            $prevUrl = $ncBase . '/apps/files_sharing/publicpreview/' . rawurlencode($share['token'])
                . '?x=400&y=566&file=/' . rawurlencode($fileName);
            $ch = curl_init($prevUrl);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
            $png = curl_exec($ch);
            $pngCode = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($pngCode === 200 && is_string($png) && strlen($png) > 100) {
                $thumbName = $token . '-thumb.png';
                if (@file_put_contents($dir . '/' . $thumbName, $png) !== false) {
                    chmod($dir . '/' . $thumbName, 0664);
                    $thumbRel = $thumbName;
                }
            }
        } else {
            $pending[] = 'no public share could be created — the document link needs a Nextcloud login';
        }
    } else {
        error_log('createoffice: Nextcloud PUT failed (HTTP ' . $putCode . ')');
        $pending[] = 'the upload to Nextcloud failed (HTTP ' . $putCode . ')';
    }
} else {
    $pending[] = 'Nextcloud credentials are not readable';
}

/* ---------- sidecar JSON, same scheme as the uploads ---------- */
$meta = [
    'token' => $token,
    'name' => $fileName,
    'stored' => $fileName,
    'kind' => 'cloud',
    'app' => $app,
    'mime' => $mime,
    'size' => filesize($stored),
    'pending' => $pending,
    'nextcloudUrl' => $nextcloudEditUrl ?: $nextcloudUrl,
    'nextcloudInternal' => $nextcloudUrl,
    'shareToken' => $share ? (string)$share['token'] : null,
    'thumb' => $thumbRel,
    'created' => date('c'),
];
@file_put_contents($dir . '/' . $token . '.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
chmod($dir . '/' . $token . '.json', 0664);

echo json_encode([
    'ok' => true,
    'token' => $token,
    'name' => $fileName,
    'stored' => $fileName,
    'kind' => 'cloud',
    'app' => $app,
    'pending' => $pending,
    'nextcloud' => $nextcloudEditUrl ?: $nextcloudUrl,
    'thumb' => $thumbRel,
], JSON_UNESCAPED_SLASHES);
