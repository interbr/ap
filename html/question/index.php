<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/question.php';
require_once __ROOT__ . '/../php/configuration.php';
require_once __ROOT__ . '/../php/agenttime.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('question/index DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

// How many agents are available right now? The 7-day weekly timetable
// (agents.agenttime) is examined day-aware against each agent's own
// timezone; legacy slot lists and 'never' keep their old meaning
// (see php/agenttime.php).
$activeNumber = 0;
try {
    $res = $db->query("SELECT agenttzone, agenttime FROM agents WHERE active='1' AND busy='0'");
    while ($row = $res->fetch_assoc()) {
        if (agentAvailableNow((string)$row['agenttime'], (string)$row['agenttzone'])) {
            $activeNumber++;
        }
    }
    $res->free();
} catch (Throwable $e) {
    error_log('question/index active agent count error: ' . $e->getMessage());
    $activeNumber = 0;
}

$db->close();

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
<meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
<meta name="description" content="Platform for people to write to and get questions answered by other people.">
<link rel="stylesheet" href="/css/styles.css">
<script src="//ajax.googleapis.com/ajax/libs/jquery/1.10.1/jquery.min.js"></script>
<script src="/js/jquery.validate.min.js"></script>
<script src="/js/jquery.blockUI.js"></script>
<script src="/js/custom.js"></script>
<script>
$(function(){
  $('#clickOpenquestion').on('click', function(){
    $('#start').slideUp('slow');
    $('#openQuestion').load('openquestion.php?id=<?php echo rawurlencode($GLOBALS['idNum'] ?? ''); ?>').hide().fadeIn(1000);
    return false;
  });
});
</script>
</head>
<body>
<span class="aptitle"><a href="/"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
  <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
  <div id="start" class="textdiv">
<?php if ($activeNumber >= (int)($GLOBALS['activeAgentsReq'] ?? 3)): ?>
    <button id="clickOpenquestion">Open Question</button>
  </div>
<?php else: ?>
    <?php echo "Please excuse the system! There are only {$activeNumber} agents available.<br /><br />We need at least ".((int)($GLOBALS['activeAgentsReq'] ?? 3))." to offer answers<br /><br />Think about making someone"; ?>
  </div>
  <div class="textdiv"><a href="/signup"><button>Sign up to be an Agent</button></a></div>
  <div class="textdiv">to make this system work again</div>
<?php endif; ?>
  <div id="openQuestion"></div>
  <div id="writeQuestion"></div>
  <div id="previewQuestion"></div>
  <div id="categorizeQuestionDiv"></div>
  <div id="savedQuestionPrepare"></div>
  <div id="createActivationResult"></div>
</div>
</body>
</html>
