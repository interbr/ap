<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
header('Content-Type: text/html; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$id = $_REQUEST['id'] ?? '';
if ($id === '') { echo '<div>No id</div>'; exit; }
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
    $stmt = $db->prepare('SELECT questionText, subject, questionCategories, questionID, email FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    $db->close();
    if (!$row) { echo '<div>Question not found</div>'; exit; }
    $questionText = $row['questionText'] ?? '';
    $subject = $row['subject'] ?? '';
    $categories = $row['questionCategories'] ?? '';
    $questionaddress = $row['email'] ?? '';
} catch (Throwable $e) {
    error_log('savedquestionpreparetoverify error: ' . $e->getMessage());
    echo '<div class="textdiv">Server error</div>';
    exit;
}
?>
<div id="savedQuestionPrepareToVerify">
  <div class="textdiv"><i>Your question is saved on server. Don't forget to send it.</i></div>
  <div class="textdiv"><i>Your question is saved with ID:</i><br /><?php echo htmlspecialchars($id, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></div>
  <div class="textdiv"><i>It has the subject:</i><br /><?php echo htmlspecialchars($subject, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></div>
  <div class="textdiv"><i>It has the Content:</i><br /><br /><div style="text-align:left;"><?php echo strip_tags($questionText, '<p><br>'); ?></div></div>
  <div class="textdiv"><i>It's sorted to the Categories:</i><br /><?php echo htmlspecialchars($categories, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></div>
  <div class="textdiv"><i>The answer will be sent to the following address:</i><br /><?php echo htmlspecialchars($questionaddress, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?></div>
  <div class="textdiv"><button id="clickSendQuestion">Verify email-address</button></div>
</div>
<script type="text/javascript">
$('#clickSendQuestion').on('click', function(){
  $.blockUI({ message: '<br />loading ...<br /><br />' });
  $.ajax({
    type: "POST",
    url: "verify/createactivation.php?id=<?php echo rawurlencode($id); ?>",
    complete: function () {
      $.unblockUI();
      $('#createActivationResult').load('verify/createactivationresult.php?id=<?php echo rawurlencode($id); ?>').hide().fadeIn(1000);
      $('#savedQuestionPrepareToVerify').slideUp(1000);
    }
  });
  return false;
});
</script>
