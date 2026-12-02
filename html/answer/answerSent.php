<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/configuration.php';
header('Content-Type: text/html; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('answerSent DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo 'Server error';
    exit;
}

$id = (string)($_REQUEST['id'] ?? '');
if ($id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
    echo 'Invalid request';
    $db->close();
    exit;
}

$sentStatus = '0';
try {
    $stmt = $db->prepare('SELECT answer_sent FROM questions WHERE questionID = ? LIMIT 1');
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed: ' . $db->error);
    }
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $stmt->bind_result($answer_sent);
    $fetched = $stmt->fetch();
    $stmt->close();
    if ($fetched) {
        $sentStatus = (string)($answer_sent ?? '0');
    }
} catch (Throwable $e) {
    error_log('answerSent query error: ' . $e->getMessage() . ' | id=' . $id);
    $sentStatus = '0';
}
$db->close();

if ($sentStatus !== '1') {
    echo '<div id="sendAnswerButton"><button id="clickSendAnswer">Send Answer</button></div>';
} else {
    echo 'Answer has been sent!';
}
?>
<script type="text/javascript">
$(function(){
    $('#clickSendAnswer').on('click', function(){
        $.ajax({
            type: "POST",
            url: "sendanswer.php",
            data: { id: <?php echo json_encode((string)($_REQUEST['id'] ?? '')); ?>, pad: <?php echo json_encode((string)($_REQUEST['pad'] ?? '')); ?> },
            success: function(){
                $("#sendAnswer").load('answerSent.php?id=<?php echo rawurlencode($_REQUEST['id'] ?? ''); ?>').hide().fadeIn(1000);
            }
        });
        return false;
    });
});
</script>
