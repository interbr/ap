<?php
declare(strict_types=1);
/*
 * reocr.php — the document-language question endpoint.
 *
 * Two modes (POST):
 *   confirm=1 (+ token|stored)     the user accepted the detected language:
 *                                  the ask note leaves the sidecar's pending
 *                                  list, ocrConfirmed=true.
 *   language=<code> (+ token|stored) the user picked a (possibly different)
 *                                  language: the traineddata is ensured
 *                                  (downloaded on demand), all pages are
 *                                  re-recognized with it, the English
 *                                  translation is rebuilt (de→en; en keeps
 *                                  its text) and the sidecar is updated.
 *   mode=languages (GET)           the curated language list + installed
 *                                  flags for the dropdown.
 *
 * Access: question-zone session of an UNSENT question only (the answer
 * zone is read-only), same policy family as serveupload.php.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/ocrlang.php';
require_once __ROOT__ . '/qa_session.php';
header('Content-Type: application/json; charset=UTF-8');

function rjson(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- language list for the dropdown ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['mode'] ?? '') === 'languages') {
    $installed = array_fill_keys(ocrInstalledLanguages(), true);
    $list = [];
    foreach (ocrLanguageNames() as $code => $name) {
        $list[] = ['code' => $code, 'name' => $name, 'installed' => isset($installed[$code])];
    }
    rjson(['ok' => true, 'languages' => $list]);
}

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
$token = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['token'] ?? ''));
$stored = basename((string)($_POST['stored'] ?? ''));
if ($safeID === '' || ($token === '' && $stored === '')) {
    rjson(['ok' => false, 'error' => 'Bad request'], 400);
}
require_once __ROOT__ . '/questionassentin-common.php';
if (session_name() === 'HDFEPPANSW' || qaUploadBlocked($safeID)) {
    rjson(['ok' => false, 'error' => 'The question was sent — the document language can no longer be changed.'], 403);
}

/* ---------- find the sidecar (by token or by stored file) ---------- */
$attDir = realpath(UPLOADS_DIR . '/' . $safeID);
if ($attDir === false || !is_dir($attDir)) {
    rjson(['ok' => false, 'error' => 'No uploads for this question.'], 404);
}
$metaFile = null;
if ($token !== '' && is_file($attDir . '/' . $token . '.json')) {
    $metaFile = $attDir . '/' . $token . '.json';
} else {
    foreach (glob($attDir . '/*.json') ?: [] as $mf) {
        if (basename($mf) === 'mediaextras.json') { continue; }
        $m = json_decode((string)file_get_contents($mf), true);
        if (is_array($m) && basename((string)($m['stored'] ?? '')) === $stored) {
            $metaFile = $mf;
            $token = basename($mf, '.json');
            break;
        }
    }
}
if ($metaFile === null) {
    rjson(['ok' => false, 'error' => 'Document not found.'], 404);
}
$meta = json_decode((string)file_get_contents($metaFile), true);
if (!is_array($meta)) { $meta = []; }

$language = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_POST['language'] ?? '')));
$confirmOnly = (($_POST['confirm'] ?? '') === '1');
$names = ocrLanguageNames();
if (!$confirmOnly && !isset($names[$language])) {
    rjson(['ok' => false, 'error' => 'Unknown language: ' . $language], 400);
}

/* the PDF to re-recognize: the upload itself (pdf) or the abiword conversion */
$pdfPath = null;
if (($meta['ext'] ?? '') === 'pdf' && !empty($meta['stored']) && is_file($attDir . '/' . $meta['stored'])) {
    $pdfPath = $attDir . '/' . $meta['stored'];
} elseif (is_file($attDir . '/' . $token . '-converted.pdf')) {
    $pdfPath = $attDir . '/' . $token . '-converted.pdf';
}
if ($pdfPath === null) {
    rjson(['ok' => false, 'error' => 'The PDF of this document is not available for a new text recognition.'], 404);
}

/* ---------- confirm-only: accept the detected language ---------- */
if ($confirmOnly) {
    $lang = (string)($meta['ocrLanguage'] ?? '');
    $meta['ocrConfirmed'] = true;
    $meta['pending'] = array_values(array_filter(
        (array)($meta['pending'] ?? []),
        static fn(string $n): bool => stripos($n, 'document language') === false
    ));
    if ($lang === '') { $meta['ocrLangAsk'] = false; }
    file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
    rjson(['ok' => true, 'confirmed' => true, 'pending' => $meta['pending'],
        'ocrLanguage' => $meta['ocrLanguage'] ?? null,
        'ocrLanguageName' => $meta['ocrLanguageName'] ?? null,
        'ocrConfirmed' => true]);
}

/* ---------- re-recognize in the chosen language ---------- */
if (!is_file(TESSERACT_BIN)) {
    rjson(['ok' => false, 'error' => 'Tesseract is not available on the server.'], 500);
}
if (!ocrEnsureLanguage($language)) {
    rjson(['ok' => false, 'error' => 'The language data for ' . $names[$language] . ' could not be made available.'], 500);
}
ocrUseLanguage();

/* page images already exist (pdftoppm ran on upload) — reuse them */
$pagesDir = $attDir . '/pages/' . $token;
$pageJpgs = [];
foreach ((glob($pagesDir . '/pg-*.jpg') ?: []) as $jpgFile) {
    if (preg_match('/pg-0*(\d+)\.jpg$/', $jpgFile, $m) && !str_contains($jpgFile, '-rot')) {
        $pageJpgs[(int)$m[1]] = $jpgFile;
    }
}
if (count($pageJpgs) === 0) {
    rjson(['ok' => false, 'error' => 'The page images of this document are not available.'], 404);
}

/* OCR with word positions — the same TSV fold as processupload.php */
function runCmdLocal(array $cmd): array
{
    exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $out, $code);
    return [$code, $out];
}
$tsvFold = function (string $img) use ($language): array {
    [$c, $tsv] = runCmdLocal([TESSERACT_BIN, $img, 'stdout', '-l', $language, 'tsv']);
    $ls = [];
    $confSum = 0.0;
    $confN = 0;
    foreach ($tsv as $row) {
        $cols = explode("\t", $row);
        if (count($cols) < 12 || $cols[0] !== '5') { continue; }
        $wtext = trim($cols[11]);
        if ($wtext === '') { continue; }
        $conf = (float)$cols[10];
        if ($conf >= 0) { $confSum += $conf; $confN++; }
        $key = $cols[2] . '-' . $cols[3] . '-' . $cols[4];
        $left = (int)$cols[6];
        $top = (int)$cols[7];
        if (!isset($ls[$key])) {
            $ls[$key] = ['l' => $left, 't' => $top, 'r' => $left + (int)$cols[8], 'b' => $top + (int)$cols[9], 'words' => []];
        }
        $ls[$key]['r'] = max($ls[$key]['r'], $left + (int)$cols[8]);
        $ls[$key]['b'] = max($ls[$key]['b'], $top + (int)$cols[9]);
        $ls[$key]['words'][] = $wtext;
    }
    return [$ls, $confN];
};

$pages = [];
foreach ($meta['pages'] ?? [] as $p) {
    $n = (int)($p['n'] ?? 0);
    $jpg = $pageJpgs[$n] ?? null;
    if (!$jpg) { $pages[] = $p; continue; }
    /* the OCR image: the (possibly OSD-corrected) page from the upload run */
    $ocrJpgName = (string)($p['ocrJpg'] ?? $p['jpg'] ?? '');
    $ocrJpgPath = $pagesDir . '/' . basename($ocrJpgName);
    if (!is_file($ocrJpgPath)) { $ocrJpgPath = $jpg; }
    [$ls, $confN] = $tsvFold($ocrJpgPath);
    $pageLines = [];
    foreach ($ls as $l) {
        $pageLines[] = [
            'l' => $l['l'], 't' => $l['t'], 'r' => $l['r'], 'b' => $l['b'],
            'text' => implode(' ', $l['words']),
        ];
    }
    /* plain text of the page (pdftotext keeps the embedded text layer) */
    [$tc, $tout] = runCmdLocal([PDFTOTEXT_BIN, '-f', (string)$n, '-l', (string)$n, $pdfPath, '-']);
    $pages[] = [
        'n' => $n,
        'jpg' => (string)($p['jpg'] ?? basename($jpg)),
        /* jpgFile (full path) stays in the sidecar: the reader builds the
         * relative page urls from it (the response strips it again) */
        'jpgFile' => $jpg,
        'width' => (int)($p['width'] ?? 0),
        'height' => (int)($p['height'] ?? 0),
        'rotate' => (int)($p['rotate'] ?? 0),
        'text' => trim(implode("\n", $tout)),
        'lines' => $pageLines,
        'ocrJpg' => basename($ocrJpgPath),
        'urls' => [
            'jpg' => 'pages/' . $token . '/' . basename($jpg),
            'ocrJpg' => 'pages/' . $token . '/' . basename($ocrJpgPath),
        ],
    ];
}

/* English translation rebuilt (only de→en is installed; en keeps its text) */
if ($language === 'eng') {
    foreach ($pages as $pi => $p) {
        foreach ($p['lines'] as $li => $line) {
            $pages[$pi]['lines'][$li]['textEn'] = $line['text'];
        }
    }
} elseif ($language === 'deu' && is_file(ARGOS_PY)) {
    $allLines = [];
    foreach ($pages as $pi => $page) {
        foreach ($page['lines'] as $li => $line) {
            if (mb_strlen($line['text']) > 0 && mb_strlen($line['text']) < 2000) {
                $allLines[] = ['pi' => $pi, 'li' => $li, 'text' => $line['text']];
            }
        }
    }
    if (count($allLines) > 0) {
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
        }
    }
}

/* ---------- write the sidecar ---------- */
$meta['pages'] = $pages;
$meta['ocrLanguage'] = $language;
$meta['ocrLanguageName'] = $names[$language];
$meta['ocrConfirmed'] = true;
$meta['ocrLangAsk'] = false;
$meta['pending'] = array_values(array_filter(
    (array)($meta['pending'] ?? []),
    static fn(string $n): bool => stripos($n, 'document language') === false
));
file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));

rjson([
    'ok' => true,
    'pages' => array_map(static function (array $p): array {
        unset($p['jpgFile']);
        return $p;
    }, $pages),
    'pending' => $meta['pending'],
    'ocrLanguage' => $language,
    'ocrLanguageName' => $names[$language],
    'ocrConfirmed' => true,
    'note' => $language !== 'deu' && $language !== 'eng'
        ? 'no English translation is installed for ' . $names[$language] . ' — the overlay shows the original text only'
        : null,
]);
