<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../php-dev/configuration.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$rows = [];

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');

    $sql = "SELECT `id`,`subject`,`questionText`,`answerText` FROM `questions` WHERE `publish` = '1' ORDER BY `id` DESC LIMIT 20";
    $res = $db->query($sql);
    if ($res) {
        $rows = $res->fetch_all(MYSQLI_ASSOC) ?: [];
        $res->free();
    }
} catch (Throwable $e) {
    error_log('latest.php DB error: ' . $e->getMessage());
    // keep $rows empty so the page still renders
} finally {
    if (isset($db) && $db instanceof mysqli) {
        $db->close();
    }
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Allow a small set of formatting tags but strip others.
 * Keep this conservative to avoid XSS (no <script>, no event attributes).
 */
function allowFormatting(string $html): string
{
    return strip_tags($html, '<p><br><strong><em><ul><ol><li>');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta id="hdfeppVp" name="viewport" content="width=device-width, initial-scale=1">
    <script src="js/viewport.js"></script>
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Platform for people to write to and get questions answered by other people.">
    <link rel="stylesheet" href="css/styles.css">
    <link rel="icon" href="favicon.ico" type="image/x-icon">
</head>
<body>
    <span class="aptitle"><a href="./"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
    <div class="page">
        <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>

        <div class="textdiv">Last answered questions that were allowed to be published:</div>

        <?php if (empty($rows)): ?>
            <div class="textdiv">No published questions available.</div>
        <?php else: ?>
            <?php foreach ($rows as $row): ?>
                <div class="textdiv">
                    <b>Question:</b> <?php echo h((string)($row['subject'] ?? '')); ?><br /><br />
                    <div style="text-align:left;">
                        <?php
                        $questionText = (string)($row['questionText'] ?? '');
                        echo allowFormatting($questionText);
                        ?>
                    </div>
                    <br /><br />
                    <b>Answer:</b><br /><br />
                    <div style="text-align:left;">
                        <?php
                        $answerText = (string)($row['answerText'] ?? '');
                        echo allowFormatting($answerText);
                        ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <div class="textdiv">
            <a href="./">Start</a> | <a href="about.php">About</a> | <a href="mailto:<?php echo h($GLOBALS['siteemail'] ?? ''); ?>">Contact</a>
        </div>
    </div>
</body>
</html>
