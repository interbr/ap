<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/question.php';
require_once __ROOT__ . '/../php/configuration.php';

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

function slotForHour(int $hour): string {
    return match (true) {
        $hour >= 0 && $hour < 6 => '0-6',
        $hour >= 6 && $hour < 10 => '6-10',
        $hour >= 10 && $hour < 12 => '10-12',
        $hour >= 12 && $hour < 15 => '12-15',
        $hour >= 15 && $hour < 18 => '15-18',
        $hour >= 18 && $hour < 20 => '18-20',
        $hour >= 20 && $hour < 22 => '20-22',
        default => '22-24',
    };
}

$zones = [
    'Pacific/Wake' => null, 'Pacific/Apia' => null, 'Pacific/Honolulu' => null,
    'America/Anchorage' => null, 'America/Los_Angeles' => null, 'America/Chihuahua' => null,
    'America/Chicago' => null, 'America/Bogota' => null, 'America/Caracas' => null,
    'America/Sao_Paulo' => null, 'America/Noronha' => null, 'Atlantic/Azores' => null,
    'Europe/London' => null, 'Europe/Berlin' => null, 'Europe/Istanbul' => null,
    'Europe/Moscow' => null, 'Asia/Tbilisi' => null, 'Asia/Karachi' => null,
    'Asia/Novosibirsk' => null, 'Asia/Bangkok' => null, 'Asia/Hong_Kong' => null,
    'Asia/Seoul' => null, 'Australia/Sydney' => null, 'Asia/Magadan' => null,
];

// compute slot for each timezone
foreach (array_keys($zones) as $tz) {
    try {
        $dt = new DateTimeImmutable('now', new DateTimeZone($tz));
        $zones[$tz] = slotForHour((int)$dt->format('G'));
    } catch (Throwable $e) {
        $zones[$tz] = '0-6';
    }
}

// build CASE mapping for SQL safely (we'll escape values with mysqli_real_escape_string)
$caseClauses = [];
foreach ($zones as $tz => $slot) {
    $caseClauses[] = "WHEN agenttzone = '" . $db->real_escape_string($tz) . "' THEN '%" . $db->real_escape_string($slot) . "%'";
}
$caseSql = implode("\n", $caseClauses);

// count active agents
$sql = "SELECT COUNT(*) AS cnt FROM agents
        WHERE active = '1' AND busy = '0' AND agenttime LIKE CASE WHEN agenttzone = 'none' THEN '%never%' $caseSql END";
try {
    $res = $db->query($sql);
    $row = $res->fetch_assoc();
    $activeNumber = (int)($row['cnt'] ?? 0);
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
