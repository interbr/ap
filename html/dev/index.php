<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once(__ROOT__ . '/../../php-dev/configuration.php');
require_once(__ROOT__ . '/../../php-dev/agenttime.php');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
$db->set_charset('utf8mb4');

// How many agents are available right now? The 7-day weekly timetable
// (agents.agenttime) is examined day-aware against each agent's own
// timezone; legacy slot lists and 'never' keep their old meaning
// (see php/agenttime.php).
$activeNumber = 0;
$res = $db->query("SELECT agenttzone, agenttime FROM agents WHERE active='1' AND busy='0'");
while ($row = $res->fetch_assoc()) {
    if (agentAvailableNow((string)$row['agenttime'], (string)$row['agenttzone'])) {
        $activeNumber++;
    }
}
$res->free();

$db->close();
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<head>
    <title><?php echo htmlspecialchars($GLOBALS['sitetitle'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
    <meta charset="UTF-8">
    <meta id="hdfeppVp" name="viewport" content="width=device-width, initial-scale=1">
    <script src="js/viewport.js"></script>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Platform for people to write to and get questions answered by other people.">
    <link rel="stylesheet" href="css/styles.css">
    <link rel="icon" href="favicon.ico" type="image/x-icon">
</head>
<body>
<span class="aptitle"><a href="./"><?php echo htmlspecialchars($GLOBALS['titleslogan'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo htmlspecialchars($GLOBALS['bodyslogan'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
    <div class="textdiv">What do you want?</div>
    <div class="textdiv">Here you can:</div>
    <div class="textdiv"><a href="question"><button>Ask a question</button></a></div>
    <div class="textdiv">or</div>
    <div class="textdiv"><a href="signup"><button>Sign up to be an Agent</button></a></div>
    <div class="textdiv">There are currently</div>
    <div class="textdiv"><?php echo $activeNumber; ?></div>
    <div class="textdiv">active help-desk-agents on this website!</div>
    <div class="textdiv"><a href="about.php">About</a> | <a href="mailto:<?php echo htmlspecialchars($GLOBALS['contactemail'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Contact</a> | <a href="latest.php">Latest</a> | <a href="impressum_imprint.php">Impressum / imprint</a> | <a href="datenschutz_privacy.php">Datenschutz / privacy</a></div>
</div>
</body>
</html>
