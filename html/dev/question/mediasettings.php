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
    $volume = filter_var((string)($_POST['volume'] ?? ''), FILTER_VALIDATE_FLOAT);
    if ($volume === false || $volume < 0 || $volume > 1) {
        ms_exit(400, ['ok' => false, 'error' => 'Bad volume']);
    }
    $extras = qaReadMediaExtras($safeID);
    $extras['volume'] = round((float)$volume, 2);
    /* per-file volume: the client sends the file's stable key (recording
     * token "r:<token>" resp. upload "u:<stored file>") together with its
     * own level; files without an entry keep falling back to 'volume' */
    $key = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)($_POST['key'] ?? '')); /* ':' kept: the r:/u: prefix */
    if ($key !== '' && mb_strlen($key) <= 200) {
        $fileVolume = filter_var((string)($_POST['filevolume'] ?? ''), FILTER_VALIDATE_FLOAT);
        if ($fileVolume === false || $fileVolume < 0 || $fileVolume > 1) {
            ms_exit(400, ['ok' => false, 'error' => 'Bad file volume']);
        }
        if (!isset($extras['files']) || !is_array($extras['files'])) { $extras['files'] = []; }
        if (count($extras['files']) < 500 || isset($extras['files'][$key])) {
            $extras['files'][$key] = round((float)$fileVolume, 2);
        }
    }
    if (!qaWriteMediaExtras($safeID, $extras)) {
        ms_exit(500, ['ok' => false, 'error' => 'Could not store media extras']);
    }
    ms_exit(200, ['ok' => true, 'media' => $extras]);
}

ms_exit(200, ['ok' => true, 'media' => qaReadMediaExtras($safeID)]);
