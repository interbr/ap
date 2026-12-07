<?php
declare(strict_types=1);
/*
 * doclangs.php — mark which languages are used in a document.
 *
 * POST  stored=<stored file name> (or token=<token>)  langs=<json array>
 *       → validates the language codes against the curated 25-language
 *         list, stores them as meta['docLangs'] in the attachment sidecar
 *         and returns them. The marks ride along in the question-complex
 *         (reader / mode=json) so the answer system can show them.
 *
 * Access: question-zone session of an UNSENT question only (the answer
 * zone is read-only — there the marks are displayed, not changed).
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

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
$token = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['token'] ?? ''));
$stored = basename((string)($_POST['stored'] ?? ''));
if ($safeID === '' || ($token === '' && $stored === '')) {
    rjson(['ok' => false, 'error' => 'Bad request'], 400);
}
require_once __ROOT__ . '/questionassentin-common.php';
if (session_name() === 'HDFEPPANSW' || qaUploadBlocked($safeID)) {
    rjson(['ok' => false, 'error' => 'The question was sent — the language marks can no longer be changed.'], 403);
}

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

/* the payload: a JSON array of language codes (unchecked entries vanish) */
$names = ocrLanguageNames();
$raw = json_decode((string)($_POST['langs'] ?? '[]'), true);
if (!is_array($raw)) { $raw = []; }
$marks = [];
foreach ($raw as $code) {
    $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$code));
    if ($code !== '' && isset($names[$code])) { $marks[$code] = true; }
}
$marks = array_keys($marks);

$meta['docLangs'] = $marks;
file_put_contents($metaFile, json_encode($meta, JSON_UNESCAPED_UNICODE));
rjson(['ok' => true, 'docLangs' => $marks,
    'names' => array_map(static fn(string $c): string => $names[$c], $marks)]);
