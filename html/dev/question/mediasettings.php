<?php
declare(strict_types=1);
/*
 * mediasettings.php — media extras of the question bearer.
 *
 * GET                → the stored extras as JSON,
 *                      e.g. {"ok":true,"media":{"volume":0.8,"files":{"r:<token>":0.5}}}
 * POST volume=0..1   → stores the default replay volume (question bearer only)
 * POST volume=0..1 + key=r:<token>|u:<file> + filevolume=0..1
 *                    → additionally stores the PER-FILE volume of that
 *                      recording/upload
 * POST key=... + stamps=<json array>
 *                    → stores the ANNOTATION STAMPS of that picture/
 *                      document (arrow, circle, question marks) with the
 *                      same stable key — they belong to the question
 *                      complex and survive a cleared browser storage
 * POST key=... + note=<text>
 *                    → stores the ANNOTATION SPACE (the note textarea)
 *                      of that attachment; empty text clears the note
 *
 * The extras live outside the webroot in
 *   /var/www/data_hdfepp.io/uploads/<questionID>/mediaextras.json
 * and are read back by questionassentin-reader.php (recall) and
 * questionassentin-format.php (answer side). Saving is bound to the
 * question bearer: only the question-zone session of a question that is
 * still in the writing process may write (same policy as the upload
 * endpoints); answering agents keep their own local volume.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';
require_once __ROOT__ . '/questionassentin-common.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function ms_exit(int $code, array $payload): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$questionID = isset($_SESSION['questionID']) ? (string)$_SESSION['questionID'] : '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', $questionID);
if ($safeID === '') {
    ms_exit(400, ['ok' => false, 'error' => 'No question ID']);
}

/* question bearer only: question-zone session, question still open */
$answerZone = (session_name() === 'HDFEPPANSW');
if ($answerZone || qaUploadBlocked($safeID)) {
    ms_exit(403, ['ok' => false, 'error' => 'Media settings closed']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $extras = qaReadMediaExtras($safeID);
    /* default replay volume — optional now (a stamps-only POST omits it) */
    $volume = filter_var((string)($_POST['volume'] ?? ''), FILTER_VALIDATE_FLOAT);
    if ($volume !== false && $volume >= 0 && $volume <= 1) {
        $extras['volume'] = round((float)$volume, 2);
    }
    /* per-file volume: the client sends the file's stable key (recording
     * token "r:<token>" resp. upload "u:<stored file>") together with its
     * own level; files without an entry keep falling back to 'volume' */
    $key = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($_POST['key'] ?? '')); /* ':' kept: the r:/u: prefix */
    if ($key !== '' && mb_strlen($key) <= 200) {
        $fileVolume = filter_var((string)($_POST['filevolume'] ?? ''), FILTER_VALIDATE_FLOAT);
        if ($fileVolume !== false && $fileVolume >= 0 && $fileVolume <= 1) {
            if (!isset($extras['files']) || !is_array($extras['files'])) { $extras['files'] = []; }
            if (count($extras['files']) < 500 || isset($extras['files'][$key])) {
                $extras['files'][$key] = round((float)$fileVolume, 2);
            }
        }
        /* annotation stamps of that picture/document page — the same stable
         * key; they belong to the question complex, so they persist on the
         * server and survive a cleared browser storage */
        $stampsRaw = json_decode((string)($_POST['stamps'] ?? ''), true);
        if (is_array($stampsRaw)) {
            $clean = [];
            foreach (array_slice($stampsRaw, 0, 60) as $st) {
                if (!is_array($st)) { continue; }
                $x = (float)($st['x'] ?? 0);
                $y = (float)($st['y'] ?? 0);
                if ($x < 0 || $x > 100 || $y < 0 || $y > 100) { continue; }
                $clean[] = [
                    'type' => substr(preg_replace('/[^a-z]/i', '', (string)($st['type'] ?? '')), 0, 16),
                    'glyph' => mb_substr((string)($st['glyph'] ?? ''), 0, 8),
                    'x' => round($x, 1),
                    'y' => round($y, 1),
                    'color' => substr(preg_replace('/[^#a-zA-Z0-9(),.% ]/', '', (string)($st['color'] ?? '')), 0, 40),
                    'page' => max(0, (int)($st['page'] ?? 0))
                ];
            }
            if (!isset($extras['stamps']) || !is_array($extras['stamps'])) { $extras['stamps'] = []; }
            $extras['stamps'][$key] = $clean;
        }
        /* the annotation space of that attachment — stored like the stamps,
         * so a note survives a cleared browser storage; an empty string
         * clears the stored note (deleting text persists, too) */
        $noteRaw = $_POST['note'] ?? null;
        if ($noteRaw !== null) {
            $note = trim((string)$noteRaw);
            if (mb_strlen($note) > 5000) { $note = mb_substr($note, 0, 5000); }
            if (!isset($extras['notes']) || !is_array($extras['notes'])) { $extras['notes'] = []; }
            $extras['notes'][$key] = $note;
        }
    }
    if (!qaWriteMediaExtras($safeID, $extras)) {
        ms_exit(500, ['ok' => false, 'error' => 'Could not store media extras']);
    }
    ms_exit(200, ['ok' => true, 'media' => $extras]);
}

ms_exit(200, ['ok' => true, 'media' => qaReadMediaExtras($safeID)]);
