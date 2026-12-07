<?php
declare(strict_types=1);
/*
 * questionassentin-reader.php — the recall basis for an UNSENT question.
 *
 * When the user re-enters the /question zone and reopens an unsent
 * question, the question form (writequestion.php) loads its state from
 * HERE. This endpoint is the server-side basis of the recall; the
 * browser's localStorage draft (hdfeppDraft_<id>) is only an overlay for
 * client-side state (notes, color marks, stamps, office tokens) on top
 * of it. The gathering/rendering itself lives in
 * questionassentin-common.php — the same list verifiedquestion.php shows.
 *
 *   questionassentin-reader.php            → JSON for the question form
 *   questionassentin-reader.php?mode=read  → compact human-readable listing
 *
 * A question that was given to verify (verific_sent) or already sent is
 * refused — its browser draft is stale and the form must not reload it.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __ROOT__ . '/qa_session.php';
require_once __ROOT__ . '/questionassentin-common.php';

$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_SESSION['questionID'] ?? ''));
$human = (($_GET['mode'] ?? 'json') === 'read');
$mode = (string)($_GET['mode'] ?? 'json');

function r_exit(bool $human, int $code, array $payload): void {
    http_response_code($code);
    if ($human) {
        echo '<div class="textdiv">' . htmlspecialchars((string)($payload['error'] ?? 'unavailable'), ENT_QUOTES) . '</div>';
    } else {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    exit;
}
if ($safeID === '') {
    r_exit($human, 400, ['ok' => false, 'error' => 'No question in progress.']);
}

/* ---------- question row: text + sent/verify flags ---------- */
$questionText = '';
$sent = null;
$verificSent = null;
$found = false;
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
    $stmt = $db->prepare('SELECT questionText, sent, verific_sent FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $safeID);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    $db->close();
    if ($row) {
        $found = true;
        $questionText = (string)$row['questionText'];
        $sent = (int)$row['sent'];
        $verificSent = (int)($row['verific_sent'] ?? 0);
    }
} catch (Throwable $e) {
    error_log('questionassentin-reader db error: ' . $e->getMessage());
}
/* blocked from reopening once it was given to verify (verification mail
 * sent) — and of course once it was sent to the agents. EXCEPTION
 * mode=items: the answer zone answers a question that WAS sent — there
 * the reader serves the complex of the sent question (session-scoped,
 * same gate family as serveupload/uploadstatus). */
if ($found && ($sent === 1 || $verificSent === 1) && $mode !== 'items') {
    r_exit($human, 409, [
        'ok' => false,
        'sent' => $sent === 1,
        'verifying' => $verificSent === 1,
        'error' => $sent === 1
            ? 'Question already sent to the agents.'
            : 'Question was given to verify — it is no longer reopenable.',
    ]);
}

$complex = qaGatherItems($safeID);
$items = $complex['items'];

/* ---------- mode=items: the structured state the question form and the
 * answer zone's attachment grid consume — the same gathering the reader
 * uses, in the same JSON shape questionassentin-format.php?mode=items
 * delivered (that endpoint keeps working, the reader is the basis). */
if ($mode === 'items') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => true,
        'questionID' => $safeID,
        'sent' => $sent === 1,
        'verifying' => $verificSent === 1,
        'text' => $questionText,
        'items' => $items,
        'uploadAllowed' => !qaUploadBlocked($safeID),
        'media' => qaReadMediaExtras($safeID),
        'generatedAt' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- output ---------- */
if ($human) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<div class="textdiv" id="questionAssentinReader">';
    echo '<div class="qaReaderHead"><i>Unsent question recall</i> — <span class="qaReaderId">'
        . htmlspecialchars($safeID, ENT_QUOTES) . '</span></div>';
    echo '<div class="qaReaderSection"><div class="qaReaderLabel">Question text:</div><div class="qaReaderText">'
        . ($questionText !== '' ? strip_tags($questionText, '<p><br>') : '<i>(not saved yet)</i>') . '</div></div>';
    echo qaRenderItemsHtml($items);
    echo '</div>';
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'ok' => true,
    'questionID' => $safeID,
    'sent' => false,
    'text' => $questionText,
    'items' => $items,
    'media' => qaReadMediaExtras($safeID),
    'recalledAt' => gmdate('c'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
