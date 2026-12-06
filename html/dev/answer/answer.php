<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
header('Content-Type: text/html; charset=utf-8');
/* the attachment area JS and its endpoints are inline — never let the
 * browser cache this fragment */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('answer.php DB connection error: ' . $e->getMessage());
    echo '<div class="textdiv">Server error</div>';
    exit;
}

// Validate incoming parameters
$id = trim((string)($_GET['id'] ?? ''));
$agentcode = trim((string)($_GET['agentcode'] ?? ''));

// questionID format: allow alnum plus - and _
if ($id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
    echo '<div class="textdiv">Invalid question id</div>';
    $db->close();
    exit;
}

// agentcode should be like "agent1".."agent5"
if (!preg_match('/^agent[1-5]$/', $agentcode)) {
    $agentcode = ''; // treat as unknown but still show pad
}

/* The attachment endpoints (uploads, recordings, office, assentin reader)
 * are session questionID-scoped: bind THIS zone's own session (HDFEPPANSW,
 * see question/qa_session.php and answer/index.php) to the question being
 * answered, so the attachment grid shows and extends the question's own
 * complex without touching a question-writing tab's session. */
session_name('HDFEPPANSW');
session_start();
$_SESSION['questionID'] = $id;

$padID = '';
$groupID = '';
$authorID = '';

try {
    // Fetch access info
    $stmt = $db->prepare('SELECT groupID, padID, agent1, agent2, agent3, agent4, agent5 FROM answer_access WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();

    if ($row) {
        $groupID = $row['groupID'] ?? '';
        $padID   = $row['padID'] ?? '';
        // fetch dynamic agent column value if requested
        if ($agentcode !== '' && array_key_exists($agentcode, $row)) {
            $authorID = (string)($row[$agentcode] ?? '');
        }
    } else {
        echo '<div class="textdiv">Access not found</div>';
        $db->close();
        exit;
    }

    // fetch question preview info (optional)
    $stmt = $db->prepare('SELECT questionText, subject FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res2 = $stmt->get_result();
    $row2 = $res2->fetch_assoc();
    $stmt->close();

    $questionText = $row2['questionText'] ?? '';
    $subject      = $row2['subject'] ?? '';
} catch (Throwable $e) {
    error_log('answer.php query error: ' . $e->getMessage() . ' | id=' . $id);
    echo '<div class="textdiv">Server error</div>';
    $db->close();
    exit;
}

$db->close();

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<script src="../js/jquery-1.10.1.min.js"></script>
<script src="../js/etherpad-ap.js"></script>

<script type="text/javascript">
/* Export safe values to JS using JSON encoding */
var ANSWER_PAD_ID = <?php echo json_encode($padID); ?>;
var ANSWER_QUESTION_ID = <?php echo json_encode($id); ?>;
var ANSWER_AGENT_CODE = <?php echo json_encode($agentcode); ?>;
var ANSWER_AUTHOR_ID = <?php echo json_encode($authorID); ?>;
var ANSWER_GROUP_ID = <?php echo json_encode($groupID); ?>; // NEW
var ETHERPAD_HOST = <?php echo json_encode($GLOBALS['etherpadhost'] ?? ''); ?>;

/* Single-run guard and running-flag to avoid double polling or overlapping requests */
window._answerWhopperStarted = window._answerWhopperStarted || false;
var _answerWhopperRunning = false;
var _answerWhopperTimer = null;

function startPad() {
    if (!ANSWER_PAD_ID || !ETHERPAD_HOST) return;
    try {
        /* tool-free collaborative pad: no toolbar (settings, delete pad,
         * saved revisions/star, timeslider), no chat, no user sidebar */
        $('#answerPad').pad({
            'padId': ANSWER_PAD_ID,
            'host': ETHERPAD_HOST,
            'showControls': false,
            'showChat': false,
            'alwaysShowChat': false,
            'showLineNumbers': false
        });
    } catch (err) {
        console && console.error && console.error('pad init failed', err);
    }
}

/* Saves an initial marker to DB so the server knows a pad exists for this question.
   Fire-and-forget; handle errors silently so pad load continues. */
function notifySavedInitial() {
    try {
        $.ajax({
            type: "POST",
            url: "savedInitialAnswerToDatabaseWait.php",
            data: { id: ANSWER_QUESTION_ID },
            timeout: 4000
        }).fail(function() {
            // no-op; don't block pad load on this
        });
    } catch (e) {
        // swallow errors from old browsers
    }
}

/* Polling function for answerwhopper.php - prevents overlap and double starts */
function updateAnswerWhopper() {
    if (_answerWhopperRunning) return; // avoid concurrent requests
    _answerWhopperRunning = true;

    $.ajax({
        cache: false,
        type: 'GET',
        url: 'answerwhopper.php',
        data: {
            id: ANSWER_QUESTION_ID,
            agentcode: ANSWER_AGENT_CODE,
            pad: ANSWER_PAD_ID
        },
        timeout: 2000,
        success: function(data) {
            $("#savedAnswerWait").html(data);
            _answerWhopperTimer = window.setTimeout(function(){
                _answerWhopperRunning = false;
                updateAnswerWhopper();
            }, 8000);
        },
        error: function (XMLHttpRequest, textStatus, errorThrown) {
            $("#savedAnswerWait").html('<div class="textdiv">Timeout contacting server..</div>');
            _answerWhopperTimer = window.setTimeout(function(){
                _answerWhopperRunning = false;
                updateAnswerWhopper();
            }, 16000);
        }
    });
}

/* Call setSessionCookie on every answer load; then initialize pad and poller.
   We proceed even if setSessionCookie fails, but log useful info in console/network. */
function ensureSessionThenStart() {
    // If agent code or group id missing, skip trying to request a session
    if (!ANSWER_AGENT_CODE || !ANSWER_GROUP_ID || !ANSWER_QUESTION_ID) {
        // still start pad and poller so UI is usable
        startPad();
        notifySavedInitial();
        updateAnswerWhopper();
        return;
    }

    try {
        $.ajax({
            type: 'POST',
            url: 'setSessionCookie.php',
            data: {
                id: ANSWER_QUESTION_ID,
                agentcode: ANSWER_AGENT_CODE,
                authorID: ANSWER_AUTHOR_ID,
                groupID: ANSWER_GROUP_ID
            },
            timeout: 4000,
            success: function(resp) {
                // resp is plain text like "ok" or "no-cookie" or "error"
                if (typeof resp === 'string' && resp.indexOf('ok') === 0) {
                    // cookie should be set server-side for pad domain
                    console && console.info && console.info('setSessionCookie OK');
                } else {
                    console && console.warn && console.warn('setSessionCookie response:', resp);
                }
                // proceed to initialize UI regardless
                startPad();
                notifySavedInitial();
                updateAnswerWhopper();
            },
            error: function(xhr, status, err) {
                console && console.warn && console.warn('setSessionCookie ajax error', status, err);
                // proceed anyway
                startPad();
                notifySavedInitial();
                updateAnswerWhopper();
            }
        });
    } catch (e) {
        console && console.warn && console.warn('setSessionCookie call failed', e);
        startPad();
        notifySavedInitial();
        updateAnswerWhopper();
    }
}

jQuery(function($){
    // ensure we only start the poller once if script is eval'd more than once
    if (!window._answerWhopperStarted) {
        window._answerWhopperStarted = true;
        // Call session setup first, then start pad/poller
        ensureSessionThenStart();
    }
});
</script>

<div class="textdiv" id="answerSystemDiv">
    <div id="answerPad"></div>
</div>

<?php /* The attachment grid is NOT included here: answer/index.php already
   shows it (shared include, answer context) right below this fragment's
   position — a second copy would duplicate all element ids. */ ?>

<div id="whopper">
    <div id="savedAnswerWait"></div>
    <div id="notice"></div>
</div>
