<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once(__ROOT__ . '/php/configuration.php');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
$db->set_charset('utf8mb4');

function hourToSlot(int $hour): string {
    if ($hour >= 0 && $hour < 6) return '0-6';
    if ($hour >= 6 && $hour < 10) return '6-10';
    if ($hour >= 10 && $hour < 12) return '10-12';
    if ($hour >= 12 && $hour < 15) return '12-15';
    if ($hour >= 15 && $hour < 18) return '15-18';
    if ($hour >= 18 && $hour < 20) return '18-20';
    if ($hour >= 20 && $hour < 22) return '20-22';
    return '22-24';
}

$timezones = [
    'none',
    'Europe/London',
    'Pacific/Wake',
    'Pacific/Apia',
    'Pacific/Honolulu',
    'America/Anchorage',
    'America/Los_Angeles',
    'America/Chihuahua',
    'America/Chicago',
    'America/Bogota',
    'America/Caracas',
    'America/Sao_Paulo',
    'America/Noronha',
    'Atlantic/Azores',
    'Europe/Berlin',
    'Europe/Istanbul',
    'Europe/Moscow',
    'Asia/Tbilisi',
    'Asia/Karachi',
    'Asia/Novosibirsk',
    'Asia/Bangkok',
    'Asia/Hong_Kong',
    'Asia/Seoul',
    'Australia/Sydney',
    'Asia/Magadan'
];

$conditions = [];
foreach ($timezones as $tz) {
    if ($tz === 'none') {
        $conditions[] = "(agenttzone = 'none' AND agenttime LIKE '%never%')";
        continue;
    }
    try {
        $dt = new DateTimeImmutable('now', new DateTimeZone($tz));
        $hour = (int)$dt->format('G');
        $slot = $db->real_escape_string(hourToSlot($hour));
        $tzEscaped = $db->real_escape_string($tz);
        $conditions[] = "(agenttzone = '{$tzEscaped}' AND agenttime LIKE '%{$slot}%')";
    } catch (Exception $e) {
        // If timezone is invalid for any reason, skip it.
        continue;
    }
}

$whereTime = $conditions ? '(' . implode(' OR ', $conditions) . ')' : "1=0";
$sql = "SELECT COUNT(*) AS cnt FROM agents WHERE active='1' AND busy='0' AND {$whereTime}";

$result = $db->query($sql);
$row = $result->fetch_assoc();
$activeNumber = isset($row['cnt']) ? (int)$row['cnt'] : 0;

$db->close();
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<head>
    <title><?php echo htmlspecialchars($GLOBALS['sitetitle'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Platform for people to write to and get questions answered by other people.">
    <link rel="stylesheet" href="/css/styles.css">
    <link rel="icon" href="/favicon.ico" type="image/x-icon">
</head>
<body>
<span class="aptitle"><a href="/"><?php echo htmlspecialchars($GLOBALS['titleslogan'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo htmlspecialchars($GLOBALS['bodyslogan'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
    <div class="textdiv">What do you want?</div>
    <div class="textdiv">Here you can:</div>
    <div class="textdiv"><a href="/question"><button>Ask a question</button></a></div>
    <div class="textdiv">or</div>
    <div class="textdiv"><a href="/signup"><button>Sign up to be an Agent</button></a></div>
    <div class="textdiv">There are currently</div>
    <div class="textdiv"><?php echo $activeNumber; ?></div>
    <div class="textdiv">active help-desk-agents on this website!</div>
    <div class="textdiv"><a href="/about.php">About</a> | <a href="mailto:<?php echo htmlspecialchars($GLOBALS['contactemail'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Contact</a> | <a href="/latest.php">Latest</a> | <a href="/impressum_imprint.php">Impressum / imprint</a> | <a href="/datenschutz_privacy.php">Datenschutz / privacy</a></div>
</div>
</body>
</html>
