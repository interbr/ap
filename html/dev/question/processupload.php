<?php
declare(strict_types=1);
/*
 * Receives an uploaded file, stores it outside the webroot and processes it
 * right away ("uploads are processed on upload"):
 *   - documents (doc/docx/odt/rtf/abw/txt/html) are converted to PDF with
 *     abiword and then treated like PDFs;
 *   - PDFs get one page thumbnail per page (pagination), the text per page
 *     via pdftotext, a rotation detection per page by the recognized text
 *     orientation (tesseract OSD) and an OCR of the correctly rotated page;
 *   - the OCR text lines come with their positions, so the browser can show
 *     them as an overlay on the page JPG in the original language and in
 *     English (translated with argostranslate);
 *   - images, audio and video are stored and served back as they are.
 * A sidecar JSON next to the file keeps the processing result.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/ocrlang.php';
require_once __ROOT__ . '/qa_session.php';
umask(0002);
header('Content-Type: application/json; charset=UTF-8');
set_time_limit(900);

function respond(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

function runCmd(array $cmd): array
{
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
    return [$code, $out];
}

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
if ($safeID === '') {
    respond(400, ['ok' => false, 'error' => 'Missing question ID']);
}
/* the "question is sent" marker locks the question complex against uploads */
require_once __ROOT__ . '/questionassentin-common.php';
if (qaUploadBlocked($safeID)) {
    error_log('processupload: refused for sent question ' . $safeID);
    respond(403, ['ok' => false, 'error' => 'This question was sent — uploads are no longer allowed.']);
}
$pasteText = $_POST['pastetext'] ?? null;
$isPaste = is_string($pasteText) && trim($pasteText) !== '';
/* rich variant: the clipboard's text/html alongside the plain text —
 * sanitized below, preferred over the plain rendering when usable */
$pasteHtml = $_POST['pastehtml'] ?? null;
$isPasteHtml = is_string($pasteHtml) && trim($pasteHtml) !== ''
    && mb_strlen($pasteHtml) <= 512 * 1024;
$hasShot = trim((string)($_POST['shoturl'] ?? '')) !== '';
if (!$isPaste && !$hasShot && (!isset($_FILES['upload']) || !is_uploaded_file($_FILES['upload']['tmp_name'] ?? ''))) {
    respond(400, ['ok' => false, 'error' => 'No upload received']);
}
$upload = $_FILES['upload'] ?? null;
if ($isPaste) {
    if (mb_strlen($pasteText) > 512 * 1024) {
        respond(413, ['ok' => false, 'error' => 'The pasted text is too long (max 512 KB)']);
    }
} elseif (!$hasShot && (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK)) {
    respond(400, ['ok' => false, 'error' => 'The upload failed (code ' . (int)($upload['error'] ?? 0) . ')']);
}
if (!$isPaste && !$hasShot && (($upload['size'] ?? 0) <= 0 || ($upload['size'] ?? 0) > 128 * 1024 * 1024)) {
    respond(413, ['ok' => false, 'error' => 'The file is empty or larger than 128 MB']);
}

$origName = (string)($_POST['name'] ?? ($upload['name'] ?? 'file'));
if ($isPaste) {
    /* the attachment name always comes from the pasted content */
    $firstLine = '';
    foreach (preg_split('/\r\n|\r|\n/', $pasteText) as $pl) {
        $pl = trim($pl);
        if ($pl !== '') { $firstLine = $pl; break; }
    }
    $origName = $firstLine !== '' ? $firstLine : 'Pasted text';
    if (mb_strlen($origName) > 48) { $origName = mb_substr($origName, 0, 48); }
}
$safeName = trim(preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($origName)));
if ($safeName === '' || $safeName === '.') { $safeName = $isPaste ? 'Pasted text' : 'file'; }
$ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));

$dir = UPLOADS_DIR . '/' . $safeID;
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    error_log('processupload: cannot create ' . $dir);
    respond(500, ['ok' => false, 'error' => 'Storage problem on the server']);
}
chmod($dir, 0775);

$token = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));

/* ---------- website screenshot: full-page shot of a URL ----------
 * The paste box accepts a website address; puppeteer (Chrome for Testing,
 * outside the webroot in /var/www/data_hdfepp.io/shotter) renders the WHOLE
 * page and the PNG joins the grid like an uploaded image. Only public
 * http(s) addresses on standard ports are allowed: the question bearer must
 * not be able to make the server screenshot internal hosts (SSRF). */
$shotUrl = trim((string)($_POST['shoturl'] ?? ''));
$isShot = $shotUrl !== '';
if ($isShot) {
    $shotHost = (string)parse_url($shotUrl, PHP_URL_HOST);
    $shotScheme = strtolower((string)parse_url($shotUrl, PHP_URL_SCHEME));
    if (!$shotHost || !in_array($shotScheme, ['http', 'https'], true)
            || !preg_match('/^[A-Za-z0-9.\-]+$/', $shotHost)) {
        respond(400, ['ok' => false, 'error' => 'That is not a usable website address']);
    }
    $shotPort = parse_url($shotUrl, PHP_URL_PORT);
    if ($shotPort !== null && !in_array((int)$shotPort, [80, 443], true)) {
        respond(400, ['ok' => false, 'error' => 'Only websites on standard ports (80/443) can be screenshot']);
    }
    $shotIps = @gethostbynamel($shotHost) ?: [];
    foreach (@dns_get_record($shotHost, DNS_AAAA) ?: [] as $aaaa) {
        if (!empty($aaaa['ipv6'])) { $shotIps[] = $aaaa['ipv6']; }
    }
    if (!$shotIps) {
        respond(400, ['ok' => false, 'error' => 'The website address could not be resolved']);
    }
    foreach ($shotIps as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            error_log('processupload: screenshot refused, private address for ' . $shotHost);
            respond(400, ['ok' => false, 'error' => 'Only public websites can be screenshot']);
        }
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $shotHost) . '-screenshot.png';
    $ext = 'png';
}

/* ---------- pasted text becomes a styled document (html -> abiword -> pdf) ---------- */
if ($isPaste) {
    $safeName .= '.html';
    $ext = 'html';
    $stored = $dir . '/' . $token . '-' . $safeName;
    $html = '';
    $pasteImgPending = [];
    if ($isPasteHtml) { $html = pasteSanitizeHtml($pasteHtml); }
    if (trim(strip_tags((string)$html)) === '') {
        /* no usable rich clipboard content — the plain-text renderer */
        $html = pasteToHtml($pasteText);
    } else {
        /* pictures: http(s) sources are downloaded and embedded as data
         * URIs — abiword fetches nothing from the net by itself */
        $html = pasteEmbedImages($html, $pasteImgPending);
        /* a FULL document (abiword shows a bare fragment as literal text) */
        if ($isPasteHtml && !preg_match('/<h[1-3][\s>]/i', mb_substr((string)$html, 0, 300))) {
            /* the rich paste carries no heading of its own: keep the plain
             * first line as the document title in front of it */
            $firstLine = '';
            foreach (preg_split('/\r\n|\r|\n/', $pasteText) as $pl) {
                $pl = trim($pl);
                if ($pl !== '') { $firstLine = $pl; break; }
            }
            if ($firstLine !== '' && mb_strlen($firstLine) <= 90) {
                $html = '<h1>' . htmlspecialchars($firstLine, ENT_QUOTES, 'UTF-8') . '</h1>' . $html;
            }
        }
        $html = pasteHtmlTemplate($html);
    }
    if (@file_put_contents($stored, $html) === false) {
        error_log('processupload: cannot write pasted text to ' . $stored);
        respond(500, ['ok' => false, 'error' => 'The pasted text could not be stored']);
    }
    chmod($stored, 0664);
} elseif ($isShot) {
    $stored = $dir . '/' . $token . '-' . $safeName;
    $chrome = SHOTTER_DIR . '/chrome/linux-158.0.8127.91/chrome-linux64/chrome';
    $cmd = 'SHOT_CHROME=' . escapeshellarg($chrome)
        . ' HOME=' . escapeshellarg('/tmp')
        . ' SHOT_TIMEOUT_MS=60000 ' . escapeshellarg(NODE_BIN) . ' ' . escapeshellarg(SHOTTER_DIR . '/shot.js')
        . ' ' . escapeshellarg($shotUrl) . ' ' . escapeshellarg($stored) . ' 2>&1';
    exec($cmd, $shotOut, $shotCode);
    $shotRes = json_decode((string)end($shotOut), true);
    if (!is_file($stored) || !is_array($shotRes) || empty($shotRes['ok'])) {
        @unlink($stored);
        @file_put_contents(SHOTTER_DIR . '/last-error.log', gmdate('c') . "\ncmd: $cmd\nout: "
            . implode("\n", $shotOut) . "\n", FILE_APPEND);
        error_log('processupload: screenshot failed for ' . $shotUrl . ': ' . implode(' ', $shotOut));
        respond(502, ['ok' => false, 'error' => 'The website could not be screenshot'
            . (!empty($shotRes['error']) ? ': ' . mb_substr((string)$shotRes['error'], 0, 140) : '.')]);
    }
    chmod($stored, 0664);
} else {
    $stored = $dir . '/' . $token . '-' . $safeName;
    if (!move_uploaded_file($upload['tmp_name'], $stored)) {
        error_log('processupload: cannot move upload to ' . $stored);
        respond(500, ['ok' => false, 'error' => 'The file could not be stored']);
    }
    chmod($stored, 0664);
}

/* Rich clipboard content (clipboard "text/html"): rebuilt from a strict
 * whitelist so nothing dangerous and nothing abiword cannot render
 * survives. Formatting is kept (headings, bold/italic, lists, tables,
 * links); scripts, styles, images with foreign sources and all event
 * handlers are dropped. Returns '' when nothing usable remains. */
function pasteSanitizeHtml(string $html): string
{
    $html = trim($html);
    if ($html === '' || !str_contains($html, '<')) { return ''; }
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $ok = $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    if (!$ok) { return ''; }
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) { return ''; }
    $keep = [
        'p' => 1, 'br' => 1, 'hr' => 1,
        'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1,
        'ul' => 1, 'ol' => 1, 'li' => 1,
        'b' => 1, 'strong' => 1, 'i' => 1, 'em' => 1, 'u' => 1, 's' => 1,
        'sub' => 1, 'sup' => 1, 'code' => 1, 'pre' => 1, 'blockquote' => 1,
        'span' => 1, 'div' => 1,
        'table' => 1, 'thead' => 1, 'tbody' => 1, 'tr' => 1, 'td' => 1, 'th' => 1,
        'a' => 1, 'img' => 1,
    ];
    $pasteWalk = function (DOMNode $n) use (&$pasteWalk, $keep): string {
        if ($n->nodeType === XML_TEXT_NODE) {
            return htmlspecialchars($n->textContent, ENT_QUOTES, 'UTF-8');
        }
        if ($n->nodeType !== XML_ELEMENT_NODE) { return ''; }
        $tag = strtolower($n->nodeName);
        $inner = '';
        foreach (iterator_to_array($n->childNodes) as $c) { $inner .= $pasteWalk($c); }
        if (!isset($keep[$tag])) {
            return $inner; /* unknown container: keep the content, drop the tag */
        }
        $attrs = '';
        if ($tag === 'a') {
            $href = $n->attributes->getNamedItem('href');
            $href = $href ? trim((string)$href->nodeValue) : '';
            if (preg_match('#^https?://#i', $href)) {
                $attrs = ' href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"';
            }
        } elseif ($tag === 'td' || $tag === 'th') {
            foreach (['colspan', 'rowspan'] as $attr) {
                $v = $n->attributes->getNamedItem($attr);
                if ($v && preg_match('/^\d{1,3}$/', trim((string)$v->nodeValue))) {
                    $attrs .= ' ' . $attr . '="' . (int)$v->nodeValue . '"';
                }
            }
        } elseif ($tag === 'img') {
            /* src kept only for public http(s) and data:image URIs —
             * the http ones are downloaded and embedded later by
             * pasteEmbedImages (abiword fetches nothing from the net) */
            $src = $n->attributes->getNamedItem('src');
            $src = $src ? trim((string)$src->nodeValue) : '';
            $okSrc = preg_match('#^https?://#i', $src)
                || preg_match('#^data:image/(png|jpe?g|gif|webp|bmp);base64,#i', $src);
            if (!$okSrc) { return ''; }
            $alt = $n->attributes->getNamedItem('alt');
            $alt = $alt ? htmlspecialchars(trim((string)$alt->nodeValue), ENT_QUOTES, 'UTF-8') : '';
            return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"'
                . ($alt !== '' ? ' alt="' . $alt . '"' : '') . '/>';
        }
        if ($tag === 'br') { return '<br/>'; }
        if ($tag === 'hr') { return '<hr/>'; }
        return '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
    };
    return trim($pasteWalk($body));
}

/* The document template abiword renders — a FULL html document (abiword
 * shows a bare fragment as literal text). Both paste renderers use it. */
function pasteHtmlTemplate(string $bodyHtml): string
{
    return '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<style>body { font-family: serif; font-size: 12pt; margin: 2.5cm; }'
        . ' h1 { font-size: 18pt; margin-bottom: 12pt; }'
        . ' h2, h3, h4 { font-size: 14pt; margin-bottom: 8pt; }'
        . ' p { margin: 0 0 8pt 0; line-height: 1.35; }'
        . ' li { margin-bottom: 4pt; }'
        . ' table { border-collapse: collapse; }'
        . ' td, th { border: 0.5pt solid #666; padding: 4pt 6pt; font-size: 10pt; }'
        . ' blockquote { margin: 8pt 0 8pt 24pt; font-style: italic; }</style>'
        . '</head><body>' . $bodyHtml . '</body></html>';
}

/* Pasted text -> simple styled HTML (abiword renders it to PDF):
 * first short line = title, blank-line blocks = paragraphs,
 * lines starting with - / * / • = bullet list, > text = quote. */
function pasteToHtml(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $lines = explode("\n", $text);
    $e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $title = '';
    if (count($lines) > 1) {
        foreach ($lines as $i => $l) {
            $l = trim($l);
            if ($l === '') { continue; }
            if (mb_strlen($l) <= 90) { $title = $l; unset($lines[$i]); }
            break;
        }
    }

    $body = '';
    $para = [];
    $list = null; /* null | 'ul' */
    $flushPara = function () use (&$para, &$body, $e): void {
        if ($para) {
            $body .= '<p>' . implode('<br/>', array_map($e, $para)) . '</p>';
            $para = [];
        }
    };
    $flushList = function () use (&$list, &$body): void {
        if ($list !== null) { $body .= '</' . $list . '>'; $list = null; }
    };
    foreach ($lines as $raw) {
        $l = rtrim($raw);
        $t = trim($l);
        if ($t === '') { $flushPara(); $flushList(); continue; }
        if (preg_match('/^[-*•]\s+(.*)$/', $t, $m)) {
            $flushPara();
            if ($list === null) { $body .= '<ul>'; $list = 'ul'; }
            $body .= '<li>' . $e($m[1]) . '</li>';
            continue;
        }
        $flushList();
        if (preg_match('/^>\s?(.*)$/', $t, $m)) {
            $flushPara();
            $body .= '<blockquote>' . $e($m[1]) . '</blockquote>';
            continue;
        }
        $para[] = $l;
    }
    $flushPara();
    $flushList();

    $html = '';
    if ($title !== '') { $html .= '<h1>' . $e($title) . '</h1>'; }
    $html .= $body;
    return pasteHtmlTemplate($html);
}
/* (the same template as pasteHtmlTemplate — kept local for the plain path) */

/* Paste pictures: abiword fetches nothing from the net (it renders only
 * file:// and data: sources), so every http(s) picture in the pasted rich
 * content is downloaded HERE and embedded as a data URI. Same SSRF guard
 * as the website screenshots: public http(s) hosts on standard ports
 * only, image content only, 10 MB per picture, 12 MB total. Unloadable
 * pictures are removed and reported in $pending. */
function pasteEmbedImages(string $html, array &$pending): string
{
    if (!str_contains($html, '<img')) { return $html; }
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $ok = $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    if (!$ok) { return $html; }
    $total = 0;
    $dropped = 0;
    foreach (iterator_to_array($doc->getElementsByTagName('img')) as $img) {
        $src = trim((string)$img->getAttribute('src'));
        if (preg_match('#^data:image/#i', $src)) {
            $total += (int)(strlen($src) * 0.75); /* base64 → bytes approx */
            continue;
        }
        if (!preg_match('#^(https?)://([^/:]+)(?::(\d+))?(/|$)#i', $src, $m)) {
            $img->parentNode?->removeChild($img);
            $dropped++;
            continue;
        }
        $host = $m[2];
        $port = $m[3] !== '' ? (int)$m[3] : (strtolower($m[1]) === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true) || !preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
            $img->parentNode?->removeChild($img);
            $dropped++;
            continue;
        }
        /* a literal IP address must be public right away; hostnames are
         * checked via their resolved addresses below */
        if (filter_var($host, FILTER_VALIDATE_IP)
                && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $img->parentNode?->removeChild($img);
            $dropped++;
            continue;
        }
        $ips = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $aaaa) {
            if (!empty($aaaa['ipv6'])) { $ips[] = $aaaa['ipv6']; }
        }
        $bad = !$ips;
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) { $bad = true; }
        }
        $data = null;
        if (!$bad) {
            /* stream with a hard cap so a huge file cannot fill the memory */
            $ctx = stream_context_create(['http' => [
                'timeout' => 12,
                'max_redirects' => 3,
                'header' => "User-Agent: hdfepp-paste-image\r\n",
            ]]);
            $stream = @fopen($src, 'rb', false, $ctx);
            $buf = '';
            if ($stream) {
                while (!feof($stream)) {
                    $chunk = (string)fread($stream, 65536);
                    $buf .= $chunk;
                    if (strlen($buf) > 10 * 1024 * 1024) { $buf = ''; break; }
                }
                fclose($stream);
            }
            $data = $buf !== '' && strlen($buf) > 128 ? $buf : null;
        }
        $mime = '';
        if ($data !== null) {
            /* trust the bytes, not the sender: real image? which type? */
            if (function_exists('getimagesizefromstring')) {
                $info = @getimagesizefromstring($data);
                $mime = is_array($info) && !empty($info['mime']) ? $info['mime'] : '';
            }
            if (!preg_match('#^image/(png|jpe?g|gif|webp|bmp)$#i', $mime)) { $data = null; }
        }
        if ($data === null) {
            $img->parentNode?->removeChild($img);
            $dropped++;
            continue;
        }
        $total += strlen($data);
        if ($total > 12 * 1024 * 1024) { /* document gets too heavy */
            $img->parentNode?->removeChild($img);
            $dropped++;
            continue;
        }
        $img->setAttribute('src', 'data:' . strtolower($mime) . ';base64,' . base64_encode($data));
    }
    if ($dropped > 0) {
        $pending[] = $dropped === 1
            ? 'one picture in the pasted content could not be embedded'
            : $dropped . ' pictures in the pasted content could not be embedded';
    }
    $out = $doc->saveHTML($doc->getElementsByTagName('body')->item(0) ?: $doc->documentElement);
    $out = preg_replace('#^<body>|</body>$#', '', trim((string)$out));
    return trim((string)$out);
}

/* ---------- kind detection ---------- */
/* html/htm stay unprocessed: they are shown in a sandboxed iframe in the
 * display area ("pull html"), not converted to PDF */
$docExts = ['doc', 'docx', 'odt', 'rtf', 'abw', 'txt'];
$imgExts = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'tif', 'tiff'];
$audExts = ['wav', 'mp3', 'ogg', 'oga', 'm4a', 'flac', 'opus', 'weba'];
$vidExts = ['mp4', 'webm', 'mov', 'mkv', 'avi'];

$kind = 'other';
if ($ext === 'pdf') { $kind = 'pdf'; }
elseif (in_array($ext, $docExts, true)) { $kind = 'document'; }
elseif (in_array($ext, $imgExts, true)) { $kind = 'image'; }
elseif (in_array($ext, $audExts, true)) { $kind = 'audio'; }
elseif (in_array($ext, $vidExts, true)) { $kind = 'video'; }
/* pasted text arrives as styled HTML but must become a real DOCUMENT:
 * the shared abiword -> PDF pipeline (pages, thumbnails, OCR overlay)
 * renders it; as raw html it would fall into the sandboxed-iframe path */
if ($isPaste && $kind === 'other') { $kind = 'document'; }

/* ---------- superfile detection ----------
 * A "superfile" is an uploaded .html container: either named like a
 * superfile or carrying the hdfepp-superfile marker. The display area
 * shows a legend for superfiles: files dropped into superfiles will not
 * be saved on preview. */
$isSuperfile = false;
if ($ext === 'html' || $ext === 'htm') {
    if (stripos($safeName, 'superfile') !== false) {
        $isSuperfile = true;
    } else {
        $head = (string)@file_get_contents($stored, false, null, 0, 65536);
        $isSuperfile = stripos($head, 'hdfepp-superfile') !== false
            || stripos($head, '<meta name="superfile"') !== false;
    }
}

/* ---------- documents become PDFs (abiword) ---------- */
$pdfPath = null;
$pending = $pasteImgPending ?? [];
if ($kind === 'document') {
    $pdfPath = $dir . '/' . $token . '-converted.pdf';
    [$code, $out] = runCmd([ABIWORD_BIN, '--to=pdf', '-o', $pdfPath, $stored]);
    if ($code !== 0 || !is_file($pdfPath) || filesize($pdfPath) === 0) {
        error_log('processupload: abiword failed: ' . implode(' | ', array_slice($out, -3)));
        @unlink($pdfPath);
        $pdfPath = null;
        $pending[] = 'the document could not be converted to PDF';
    }
} elseif ($kind === 'pdf') {
    $pdfPath = $stored;
}

/* ---------- PDF: page thumbnails, text, rotation by text, OCR ---------- */
$pages = [];
if ($pdfPath !== null) {
    [$code, $out] = runCmd([PDFINFO_BIN, $pdfPath]);
    $pageCount = 0;
    foreach ($out as $line) {
        if (preg_match('/^Pages:\s+(\d+)/', $line, $m)) { $pageCount = (int)$m[1]; break; }
    }
    $pageCount = min($pageCount, 20);
    if ($pageCount < 1) {
        $pending[] = 'the PDF has no readable pages';
    }

    $pagesDir = $dir . '/pages/' . $token;
    if ($pageCount > 0 && !is_dir($pagesDir) && !mkdir($pagesDir, 0775, true) && !is_dir($pagesDir)) {
        error_log('processupload: cannot create ' . $pagesDir);
        $pageCount = 0;
        $pending[] = 'the page thumbnails could not be stored';
    }
    chmod($pagesDir, 0775);

    $tesseractAvailable = is_file(TESSERACT_BIN);
    if (!$tesseractAvailable) { $pending[] = 'tesseract is missing: no text recognition yet'; }

    /* ---------- document language ----------
     * One text pass over the PDF, then the deu/eng heuristic (ocrlang).
     * A confident detection OCRs in that language; an unclear one falls
     * back to deu+eng — in BOTH cases the user is asked to confirm the
     * language in the attachment details (and can re-recognize with any
     * of the main languages, downloaded on demand). */
    $ocrLang = null;          /* detected language code (deu/eng/…) */
    $ocrLangName = null;
    $ocrLangConfident = false;
    $ocrLangUsed = 'deu+eng'; /* what the OCR actually runs with */
    if ($tesseractAvailable && $pageCount > 0) {
        [$lc, $lout] = runCmd([PDFTOTEXT_BIN, '-l', (string)min(5, $pageCount), $pdfPath, '-']);
        [$ocrLang, $ocrLangName, $ocrLangConfident] = ocrDetectLanguage($lout);
        if ($ocrLangConfident && $ocrLang !== null && ocrEnsureLanguage($ocrLang)) {
            ocrUseLanguage();
            $ocrLangUsed = $ocrLang;
        } else {
            $ocrLangConfident = false; /* unsure or unavailable → deu+eng */
        }
    }
    $ocrLangAsk = $tesseractAvailable && $pageCount > 0;

    /* all pages as JPGs in one run; map page number -> file by the digits
     * in the name, never by glob order (alphabetical for 10+ pages!) */
    runCmd([PDFTOPPM_BIN, '-r', '100', '-jpeg', $pdfPath, $pagesDir . '/pg']);
    $pageJpgs = [];
    foreach ((glob($pagesDir . '/pg-*.jpg') ?: []) as $jpgFile) {
        if (preg_match('/pg-0*(\d+)\.jpg$/', $jpgFile, $m)) {
            $pageJpgs[(int)$m[1]] = $jpgFile;
        }
    }

    for ($n = 1; $n <= $pageCount; $n++) {
        $jpg = $pageJpgs[$n] ?? null;
        if (!$jpg) { continue; }

        /* text of this page */
        [$code, $out] = runCmd([PDFTOTEXT_BIN, '-f', (string)$n, '-l', (string)$n, $pdfPath, '-']);
        $pageText = trim(implode("\n", $out));

        /* rotation by the text orientation (tesseract OSD) — but OSD can
         * mis-detect upright pages (esp. image-heavy ones) and flip them
         * upside down. So OCR BOTH the original and the OSD-corrected
         * image and keep whichever OCR pass is more confident. */
        $rotate = 0;
        $ocrJpg = $jpg;
        if ($tesseractAvailable) {
            $ocrTsv = function (string $img) use ($ocrLangUsed): array {
                /* OCR with word positions (TSV); returns [lines, meanConf, wordCount] */
                [$c, $tsv] = runCmd([TESSERACT_BIN, $img, 'stdout', '-l', $ocrLangUsed, 'tsv']);
                $ls = [];
                $confSum = 0.0; $confN = 0;
                foreach ($tsv as $row) {
                    $cols = explode("\t", $row);
                    if (count($cols) < 12 || $cols[0] !== '5') { continue; } /* level 5 = word */
                    $wtext = trim($cols[11]);
                    if ($wtext === '') { continue; }
                    $conf = (float)$cols[10];
                    if ($conf >= 0) { $confSum += $conf; $confN++; }
                    $key = $cols[2] . '-' . $cols[3] . '-' . $cols[4]; /* block-par-line */
                    $left = (int)$cols[6]; $top = (int)$cols[7];
                    $right = $left + (int)$cols[8]; $bottom = $top + (int)$cols[9];
                    if (!isset($ls[$key])) {
                        $ls[$key] = ['l' => $left, 't' => $top, 'r' => $right, 'b' => $bottom, 'words' => []];
                    }
                    $ls[$key]['l'] = min($ls[$key]['l'], $left);
                    $ls[$key]['t'] = min($ls[$key]['t'], $top);
                    $ls[$key]['r'] = max($ls[$key]['r'], $right);
                    $ls[$key]['b'] = max($ls[$key]['b'], $bottom);
                    $ls[$key]['words'][] = $wtext;
                }
                return [$ls, ($confN > 0 ? $confSum / $confN : 0.0), $confN];
            };
            [$code, $out] = runCmd([TESSERACT_BIN, $jpg, 'stdout', '--psm', '0', '-l', 'osd']);
            foreach ($out as $line) {
                if (preg_match('/Rotate:\s+(\d+)/', $line, $m)) { $rotate = (int)$m[1]; break; }
            }
            if (!in_array($rotate, [90, 180, 270], true)) { $rotate = 0; }

            /* candidate 1: the page as rendered */
            [$lines, $pageConf, $pageConfN] = $ocrTsv($jpg);
            $bestImg = $jpg;
            $bestConf = ($pageConfN > 0 ? $pageConf : -1.0);

            /* candidate 2: the OSD-corrected page (only if OSD saw a rotation) */
            if ($rotate !== 0) {
                $vf = $rotate === 90 ? 'transpose=1' : ($rotate === 270 ? 'transpose=2' : 'hflip,vflip');
                $rotated = $pagesDir . '/pg' . sprintf('-%02d', $n) . '-rot.jpg';
                [$code, $out] = runCmd([FFMPEG_BIN, '-y', '-i', $jpg, '-vf', $vf, $rotated]);
                if ($code === 0 && is_file($rotated)) {
                    [$linesRot, $rotConf, $rotConfN] = $ocrTsv($rotated);
                    if ($rotConfN > 0 && $rotConf > $bestConf) {
                        $bestImg = $rotated;
                        $lines = $linesRot;
                        $bestConf = $rotConf;
                    } else {
                        @unlink($rotated); /* OSD was wrong — drop the flipped page */
                        $rotate = 0;
                    }
                } else {
                    $rotate = 0;
                }
            }
            $ocrJpg = $bestImg;

            $pageLines = [];
            foreach ($lines as $l) {
                $pageLines[] = [
                    'l' => $l['l'], 't' => $l['t'], 'r' => $l['r'], 'b' => $l['b'],
                    'text' => implode(' ', $l['words']),
                ];
            }
        } else {
            $pageLines = [];
        }

        [$w, $h] = [0, 0];
        $imgInfo = @getimagesize($ocrJpg ?: $jpg);
        if ($imgInfo) { $w = (int)$imgInfo[0]; $h = (int)$imgInfo[1]; }

        $pages[] = [
            'n' => $n,
            'jpg' => basename($jpg),
            'jpgFile' => $jpg,
            'width' => $w,
            'height' => $h,
            'rotate' => $rotate,
            'text' => $pageText,
            'lines' => $pageLines,
            'ocrJpg' => basename($ocrJpg),
        ];
    }

    /* English translation of the OCR lines (one argostranslate batch).
     * Only German→English is installed in argos right now: a confidently
     * detected English document keeps its text as the "translation"; a
     * confidently detected OTHER language is not translated at all (the
     * de→en model would garble it) — the language question in the
     * attachment details tells the user. */
    $allLines = [];
    foreach ($pages as $pi => $page) {
        foreach ($page['lines'] as $li => $line) {
            if (mb_strlen($line['text']) > 0 && mb_strlen($line['text']) < 2000) {
                $allLines[] = ['pi' => $pi, 'li' => $li, 'text' => $line['text']];
            }
        }
    }
    if ($ocrLangConfident && $ocrLang === 'eng') {
        foreach ($allLines as $ref) {
            $pages[$ref['pi']]['lines'][$ref['li']]['textEn'] = $pages[$ref['pi']]['lines'][$ref['li']]['text'];
        }
    } elseif ($ocrLangConfident && $ocrLang !== null && $ocrLang !== 'deu') {
        $pending[] = 'no English translation is installed for ' . ($ocrLangName ?? $ocrLang)
            . ' — the overlay shows the original text only';
    } elseif (count($allLines) > 0 && is_file(ARGOS_PY)) {
        $batchIn = tempnam(sys_get_temp_dir(), 'argo');
        file_put_contents($batchIn, json_encode(
            ['lines' => array_map(static fn(array $x): string => $x['text'], $allLines)],
            JSON_UNESCAPED_UNICODE
        ));
        $translated = json_decode((string)shell_exec(
            'HOME=' . escapeshellarg(ARGOS_HOME)
            . ' XDG_DATA_HOME=' . escapeshellarg(ARGOS_DATA_DIR)
            . ' XDG_CACHE_HOME=' . escapeshellarg(ARGOS_CACHE_DIR)
            . ' XDG_CONFIG_HOME=' . escapeshellarg(ARGOS_CONFIG_DIR)
            . ' ' . escapeshellarg(ARGOS_PY) . ' ' . escapeshellarg(ARGOS_SCRIPT)
            . ' < ' . escapeshellarg($batchIn) . ' 2>> /var/www/data_hdfepp.io/argos-error.log'
        ), true);
        unlink($batchIn);
        if (is_array($translated) && count($translated) === count($allLines)) {
            foreach ($allLines as $i => $ref) {
                $pages[$ref['pi']]['lines'][$ref['li']]['textEn'] = trim((string)$translated[$i]);
            }
        } else {
            $pending[] = 'the English translation is not available yet';
        }
    }

    /* relative page paths for the frontend (served via serveupload.php) */
    foreach ($pages as $pi => $page) {
        foreach (['jpg', 'ocrJpg'] as $f) {
            $pages[$pi]['urls'][$f] = 'pages/' . $token . '/' . $page[$f];
        }
        foreach ($page['lines'] as $li => $line) {
            if ($page['width'] > 0 && $page['height'] > 0) {
                $pages[$pi]['lines'][$li]['x'] = round($line['l'] / $page['width'] * 100, 2);
                $pages[$pi]['lines'][$li]['y'] = round($line['t'] / $page['height'] * 100, 2);
                $pages[$pi]['lines'][$li]['w'] = round(($line['r'] - $line['l']) / $page['width'] * 100, 2);
                $pages[$pi]['lines'][$li]['h'] = round(($line['b'] - $line['t']) / $page['height'] * 100, 2);
            }
        }
    }
}

/* ---------- images: one thumbnail ---------- */
$thumb = null;
if ($kind === 'image') {
    $thumbFile = $dir . '/pages/' . $token . '-thumb.jpg';
    if (!is_dir(dirname($thumbFile))) { mkdir(dirname($thumbFile), 0775, true); }
    [$code, $out] = runCmd([FFMPEG_BIN, '-y', '-i', $stored, '-vf', "scale='min(400,iw)':-1", $thumbFile]);
    if ($code === 0 && is_file($thumbFile)) {
        $thumb = 'pages/' . $token . '-thumb.jpg';
    }
}

/* ---------- push documents to Nextcloud (WebDAV), get the Collabora deep link ---------- */
$nextcloudUrl = null;
$nextcloudEditUrl = null;
$nextcloudPath = null;
if ($kind === 'document' || $kind === 'pdf') {
    $cred = json_decode((string)@file_get_contents(NEXTCLOUD_CREDENTIALS), true);
    if (is_array($cred) && !empty($cred['base']) && !empty($cred['davRoot']) && !empty($cred['folder']) && !empty($cred['appPassword'])) {
        $ncBase = rtrim((string)$cred['base'], '/');
        $ncAuth = $cred['user'] . ':' . $cred['appPassword'];
        $ncDav = $ncBase . '/' . trim((string)$cred['davRoot'], '/');
        $nextcloudPath = '/' . trim((string)$cred['folder'], '/') . '/' . $safeID;

        /* folders first; 405 means they already exist */
        foreach ([trim((string)$cred['folder'], '/'), $nextcloudPath] as $ncFolder) {
            runCmd(['curl', '-s', '-u', $ncAuth, '-X', 'MKCOL', '--max-time', '30',
                '-o', '/dev/null', '-w', '%{http_code}', $ncDav . '/' . $ncFolder . '/']);
        }

        /* upload the stored document; -w puts the HTTP code on stdout;
         * the name goes URL-encoded (spaces etc. in attachment names) */
        [$ncExit, $ncPutOut] = runCmd(['curl', '-s', '-u', $ncAuth, '-X', 'PUT', '--max-time', '180',
            '-o', '/dev/null', '-w', '%{http_code}',
            '--data-binary', '@' . $stored,
            $ncDav . '/' . $nextcloudPath . '/' . rawurlencode(basename($stored))]);
        $ncPutCode = (int)trim($ncPutOut[0] ?? '0');
        if ($ncPutCode === 201 || $ncPutCode === 204) {
            /* file id for the deep link /f/<id>?openfile=true (opens Collabora) */
            $ncPropfind = '<?xml version="1.0"?>'
                . '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
                . '<d:prop><oc:fileid/></d:prop></d:propfind>';
            [$ncCode, $ncOut] = runCmd(['curl', '-s', '-u', $ncAuth, '-X', 'PROPFIND', '--max-time', '30',
                '-H', 'Depth: 1', '-H', 'Content-Type: application/xml',
                '--data', $ncPropfind, $ncDav . '/' . $nextcloudPath . '/']);
            $ncXml = implode("\n", $ncOut);
            $fileId = null;
            /* the href comes back URL-encoded (spaces as %20) */
            $ncHrefName = rawurlencode(basename($stored));
            if (preg_match('~<d:href>[^<]*/' . preg_quote($ncHrefName, '~') . '</d:href>.*?<oc:fileid>(\d+)</oc:fileid>~s', $ncXml, $m)) {
                $fileId = $m[1];
            }
            if ($fileId !== null) {
                $nextcloudUrl = $ncBase . '/f/' . $fileId . '?openfile=true';
            } else {
                $nextcloudUrl = $ncBase . '/apps/files/files?dir=' . rawurlencode($nextcloudPath);
                $pending[] = 'the Nextcloud file id could not be read';
            }

            /* public share with edit rights (OCS Shares API) so the document
             * is usable in the office app without a Nextcloud login */
            $ncInternalPath = $nextcloudPath . '/' . basename($stored);
            foreach ([15, 3, 1] as $sharePerm) {
                [$shCode, $shOut] = runCmd(['curl', '-s', '-u', $ncAuth, '--max-time', '30',
                    '-H', 'OCS-APIRequest: true',
                    '-d', 'path=' . $ncInternalPath,
                    '-d', 'shareType=3',
                    '-d', 'permissions=' . $sharePerm,
                    $ncBase . '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json']);
                $shJson = json_decode(implode("\n", $shOut), true);
                $shData = $shJson['ocs']['data'] ?? null;
                if (is_array($shData) && !empty($shData['url'])) {
                    $nextcloudEditUrl = $shData['url'];
                    break;
                }
            }
            if (empty($nextcloudEditUrl)) {
                $pending[] = 'no public share could be created — the Nextcloud link needs a login';
            }
        } else {
            error_log('processupload: Nextcloud PUT failed (HTTP ' . $ncPutCode . ', curl exit ' . $ncExit . ')');
            $pending[] = 'the upload to Nextcloud failed (HTTP ' . $ncPutCode . ')';
        }
    } else {
        $pending[] = 'Nextcloud credentials are not readable';
    }
}

/* ---------- sidecar JSON with the whole processing result ---------- */
/* audio/video: the shortened version and the two whisper transcripts are
 * prepared by the detached background worker (uploadmediabg.php) — the
 * upload answers right away and the frontend polls uploadstatus.php. */
$isMedia = $kind === 'audio' || $kind === 'video';
if ($isMedia) {
    $pending[] = 'the shortened version and the transcript are being prepared in the background';
}
$meta = [
    'token' => $token,
    'name' => $isPaste ? preg_replace('/\.html$/i', '', $safeName) : $safeName,
    'stored' => basename($stored),
    'kind' => $kind,
    'ext' => $ext,
    'size' => filesize($stored),
    'superfile' => $isSuperfile,
    'pages' => $pages,
    'thumb' => $thumb,
    'pending' => $pending,
    'nextcloudUrl' => $nextcloudEditUrl ?: $nextcloudUrl,
    'nextcloudInternal' => $nextcloudUrl,
    'nextcloudPath' => $nextcloudPath,
    'processedAt' => gmdate('c'),
];
/* the document language question: the user confirms the detection (or
 * picks the right language) in the attachment details, reocr.php then
 * re-recognizes the pages in the chosen language */
if ($ocrLangAsk) {
    if ($ocrLangConfident && $ocrLangName !== null) {
        $pending[] = 'the document language was detected as ' . $ocrLangName
            . ' — is that correct? Please confirm or change it in the attachment details';
    } else {
        $pending[] = 'the document language could not be determined'
            . ' — please pick it in the attachment details';
    }
}
$meta['ocrLanguage'] = ($ocrLangConfident && $ocrLang !== null) ? $ocrLang : null;
$meta['ocrLanguageName'] = ($ocrLangConfident && $ocrLangName !== null) ? $ocrLangName : null;
$meta['ocrConfirmed'] = false;
$meta['ocrLangAsk'] = $ocrLangAsk;
if ($isMedia) {
    $meta['mediaBg'] = 'pending';
}
file_put_contents($dir . '/' . $token . '.json', json_encode($meta, JSON_UNESCAPED_UNICODE));

/* ---------- detached background worker for audio/video ----------
 * fires uploadmediabg.php with the shared media pipeline; the sidecar's
 * mediaBg field (pending -> running -> done/failed) is the lock, so the
 * frontend polls uploadstatus.php until the shortened version and both
 * transcripts are ready. */
if ($isMedia) {
    $workerCmd = 'nohup ' . escapeshellarg(MEDIA_PHP_BIN) . ' '
        . escapeshellarg(__ROOT__ . '/uploadmediabg.php') . ' '
        . escapeshellarg($safeID) . ' '
        . escapeshellarg($token) . ' '
        . escapeshellarg(basename($stored))
        . ' >/dev/null 2>&1 &';
    exec($workerCmd);
}

respond(200, [
    'ok' => true,
    'token' => $token,
    'name' => $isPaste ? preg_replace('/\.html$/i', '', $safeName) : $safeName,
    'stored' => basename($stored),
    'kind' => $kind,
    'superfile' => $isSuperfile,
    'size' => filesize($stored),
    'pages' => array_map(static function (array $p): array {
        unset($p['jpgFile']);
        return $p;
    }, $pages),
    'thumb' => $thumb,
    'pending' => $pending,
    'nextcloud' => $nextcloudEditUrl ?: ($nextcloudUrl ?? NEXTCLOUD_FILES_URL),
    'nextcloudPath' => $nextcloudPath,
    'mediaBg' => $isMedia ? 'pending' : null,
    'ocrLanguage' => ($ocrLangConfident && $ocrLang !== null) ? $ocrLang : null,
    'ocrLanguageName' => ($ocrLangConfident && $ocrLangName !== null) ? $ocrLangName : null,
    'ocrConfirmed' => false,
    'ocrLangAsk' => $ocrLangAsk,
    'ocrLanguages' => $ocrLangAsk ? ocrLanguageNames() : null,
]);
