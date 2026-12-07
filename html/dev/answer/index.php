<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';

header('Content-Type: text/html; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('answer index DB error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div>Server error</div>';
    exit;
}

$id = trim($_REQUEST['id'] ?? '');
$agentcode = trim($_REQUEST['agentcode'] ?? '');
$authorID = trim($_REQUEST['authorID'] ?? '');

if ($id === '' || $agentcode === '') {
    echo '<div>Invalid request</div>';
    $db->close();
    exit;
}

/* The attachment endpoints (uploads, recordings, office, assentin items)
 * are session questionID-scoped: bind THIS zone's session to the question
 * being answered. The answer zone uses its OWN session cookie
 * (HDFEPPANSW — see question/qa_session.php), so an open question-writing
 * tab in the same browser keeps its own binding and recordings/uploads
 * from either tab land on the right question. */
session_name('HDFEPPANSW');
session_start();
$_SESSION['questionID'] = $id;


$qid = $id; // keep as string, not int

try {
    $stmt = $db->prepare(
        'SELECT groupID, padID, agent1, agent2, agent3, agent4, agent5 
         FROM answer_access 
         WHERE questionID = ? 
         LIMIT 1'
    );
    $stmt->bind_param('s', $qid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();

    if ($row) {
        $groupID = $row['groupID'] ?? '';
        $padID   = $row['padID'] ?? '';
    } else {
        echo '<div>Access not found</div>';
        $db->close();
        exit;
    }

    $stmt = $db->prepare(
        'SELECT questionText, subject, questionCategories, questionID 
         FROM questions 
         WHERE questionID = ? 
         LIMIT 1'
    );
    $stmt->bind_param('s', $qid);
    $stmt->execute();
    $res2 = $stmt->get_result();
    $row2 = $res2->fetch_assoc();
    $stmt->close();

    $questionText = $row2['questionText'] ?? '';
    $subject      = $row2['subject'] ?? '';
} catch (Throwable $e) {
    error_log('answer index query error: ' . $e->getMessage());
    echo '<div>Error</div>';
    $db->close();
    exit;
}

$db->close();

function h($s){ return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script src="../js/viewport.js"></script>
<title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
<link rel="stylesheet" href="../css/styles.css">
<link rel="stylesheet" href="../css/mediaelementplayer.min.css">
<script src="../js/jquery-1.10.1.min.js"></script>
<script src="../js/custom.js"></script>
<script src="../js/etherpad-ap.js?v=notools3"></script>
<script src="../js/mediaelement-and-player.min.js"></script>
<script type="text/javascript">
/* Agent online poller with start/stop guard to prevent duplicate polling */
window._agentOnlineStarted = window._agentOnlineStarted || false;
window._agentOnlineTimer = window._agentOnlineTimer || null;

function updateAgentOnline() {
    if (!window._agentOnlineStarted) return;
    $.ajax({
        cache: false,
        type:'GET',
        url:'agentOnline.php?id=<?php echo rawurlencode($id); ?>&agentcode=<?php echo rawurlencode($agentcode); ?>&authorID=<?php echo rawurlencode($authorID); ?>&groupID=<?php echo rawurlencode($groupID); ?>',
        timeout:2000,
        success:function(data){
            $("#online_status").html(data);
            window._agentOnlineTimer = window.setTimeout(updateAgentOnline, 4000);
        },
        error:function(){
            $("#online_status").html('Timeout contacting server..');
            window._agentOnlineTimer = window.setTimeout(updateAgentOnline, 8000);
        }
    });
}

function startAgentOnline(){
    if (window._agentOnlineStarted) return;
    window._agentOnlineStarted = true;
    updateAgentOnline();
}

function stopAgentOnline(){
    window._agentOnlineStarted = false;
    if (window._agentOnlineTimer) {
        clearTimeout(window._agentOnlineTimer);
        window._agentOnlineTimer = null;
    }
}

$(document).ready(function() {
    startAgentOnline();
});
</script>
</head>
<body>
<span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br><br>
<div class="page">
<div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
<div class="textdiv" id="start">
<i>Your question you were asked randomly has the subject:</i><br><br>
<?php echo h($subject); ?><br><br>
<i>It has the Content:</i><br><br>
<div style="text-align:left;"><?php echo strip_tags($questionText, '<p><br>'); ?></div><br><br>
</div>
<div id="answerdiv"><div class="textdiv" id="online_status"></div></div>
<?php
/* The attachment grid — the same area the question writer used (shared
 * include, answer context). It sits right at the presence whopper below
 * (the whopper loads into #answerdiv above) and is available from the
 * start: it loads the question-complex of the question being answered
 * from the server. The etherpad fragment (answer.php) loads into
 * #answerdiv later and does NOT include its own copy. */
$ATT_CTX = 'answer';
$ATT_BASE = '../question/';
require __DIR__ . '/../question/attachmentarea.php';
?>
</div>
<div style="visibility:hidden;"><audio id="startbell" src="../js/sebell.mp3"></audio></div>
<script>var player = new MediaElementPlayer('#startbell',{ startVolume:0.2 });</script>
</body>
</html>
