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
    error_log('answerSentTeam DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}
$id = $_REQUEST['id'] ?? '';
if (!ctype_digit((string)$id)) {
    echo 'Invalid request';
    $db->close();
    exit;
}
try {
    $stmt = $db->prepare('SELECT answer_sent FROM questions WHERE questionID = ? LIMIT 1');
    $qid = (int)$id;
    $stmt->bind_param('i', $qid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    $sentStatus = (string)($row['answer_sent'] ?? '0');
} catch (Throwable $e) {
    error_log('answerSentTeam query error: ' . $e->getMessage());
    $sentStatus = '0';
}
$db->close();
?>
<script type="text/javascript">
function update2(){
    $.ajax({
        type: "POST",
        url: "sendanswerTeam.php?id=<?php echo rawurlencode($_REQUEST['id'] ?? ''); ?>&pad=<?php echo rawurlencode($_REQUEST['pad'] ?? ''); ?>",
        success: function(){
            $("#sendAnswer").load('answerSentTeam.php?id=<?php echo rawurlencode($_REQUEST['id'] ?? ''); ?>').hide().fadeIn(1000);
        }
    });
}
$(document).ready(function(){ update2(); });
</script>
<?php if ($sentStatus === '1') { echo 'Answer has been sent to Team!'; } ?>
