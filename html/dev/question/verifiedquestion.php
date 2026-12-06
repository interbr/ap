<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/questionassentin-common.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Allow limited tags for stored HTML */
function allowFormatting(string $html): string {
    return strip_tags($html, '<p><br><strong><em><ul><ol><li>');
}

$id = $_GET['id'] ?? '';
$id = is_string($id) ? trim($id) : '';

if ($id === '') {
    http_response_code(400);
    echo '<div class="textdiv">Missing question id.</div>';
    exit;
}

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');

    $stmt = $db->prepare('SELECT questionText, subject, questionCategories, questionID, email, active FROM questions WHERE questionID = ? LIMIT 1');
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed');
    }
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $db->close();
} catch (Throwable $e) {
    error_log('verifiedquestion.php DB error: ' . $e->getMessage());
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

$questionText = (string)($row['questionText'] ?? '');
$subject = (string)($row['subject'] ?? '');
$categories = (string)($row['questionCategories'] ?? '');
$questionIDfromDB = (string)($row['questionID'] ?? '');
$questionaddress = (string)($row['email'] ?? '');
$questionverified = (string)($row['active'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Verified question">
    <link rel="stylesheet" href="../css/styles.css">
    <script src="../js/jquery-1.10.1.min.js"></script>
    <script src="../js/jquery.blockUI.js"></script>
    <script src="../js/custom.js"></script>
</head>
<body>
<span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>

    <div id="savedQuestionPrepareToSend">
        <div class="textdiv"><i>Your question is saved on server. Don't forget to send it.</i></div>
        <div class="textdiv"><i>Your question is saved with ID:</i><br /><?php echo h($questionIDfromDB); ?></div>
        <div class="textdiv"><i>It has the subject:</i><br /><?php echo h($subject); ?></div>
        <div class="textdiv"><i>It has the Content:</i><br /><br />
            <div style="text-align: left;"><?php echo allowFormatting($questionText); ?></div>
        </div>
        <div class="textdiv"><i>It's sorted to the Categories:</i><br /><?php echo h($categories); ?></div>
        <div class="textdiv" id="questionAssentinReader">
            <div class="qaReaderHead"><i>Attachments and recordings of this question</i> — <span class="qaReaderId"><?php echo h($questionIDfromDB !== '' ? $questionIDfromDB : $id); ?></span></div>
            <?php
            /* the questionassentin-reader attachment list: the same
             * question-complex the question form recalls */
            $qaItems = qaGatherItems($questionIDfromDB !== '' ? $questionIDfromDB : $id)['items'];
            echo qaRenderItemsHtml($qaItems);
            ?>
        </div>
        <div class="textdiv"><i>The answer will be sent to the following address:</i><br /><?php echo h($questionaddress); ?></div>
        <div class="textdiv">
            <b>Please be careful! Your question will be sent randomly to 5 email-addresses chosen from the agent-database of this website. The answer might be obscene, immature or most important: wrong! This website-system takes no influence on quality or content of answers.</b>
        </div>
        <div class="textdiv">
            <?php if ((string)$questionverified === '1'): ?>
                <button id="clickSendQuestion">Send Question</button>
            <?php else: ?>
                Not verified
            <?php endif; ?>
        </div>
    </div>
</div>

<script type="text/javascript">
$('#clickSendQuestion').on('click', function(){
    $.blockUI({ message: '<br />sending ...<br /><br />' });
    $.ajax({
        type: "POST",
        url: "sendquestion.php?id=<?php echo rawurlencode($id); ?>",
        success: function(data) {
            $.unblockUI();
            $('#savedQuestionPrepareToSend').html(data);
        },
        error: function () {
            $.unblockUI();
            $('#savedQuestionPrepareToSend').html('<div class="textdiv">An error occurred. Please try again later.</div>');
        }
    });
    return false;
});
</script>

</body>
</html>
