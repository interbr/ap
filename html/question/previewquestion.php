<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/configuration.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
session_start();
$questionID = $_SESSION['questionID'] ?? '';
if ($questionID === '') {
    echo '<div class="textdiv">No question in progress.</div>';
    exit;
}
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
    $stmt = $db->prepare('SELECT questionText FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $questionID);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    $questionText = $row['questionText'] ?? '';
    $db->close();
} catch (Throwable $e) {
    error_log('previewquestion error: ' . $e->getMessage());
    echo '<div class="textdiv">Server error</div>';
    exit;
}
?>
<div id="previewQuestionSlide">
  <div class="textdiv" id="previewQuestionInfo"><i>Your question will be:</i></div>
  <div class="textdiv" style="text-align:left;" id="previewQuestionText"><?php echo strip_tags($questionText, '<p><br>'); ?></div>
  <div class="textdiv" id="buttonCategorizeQuestion"><button id="clickCategorizeQuestion">Categorize Question</button></div>
</div>
<script type="text/javascript">
$(function(){
  $('#clickCategorizeQuestion').on('click', function(){
    $('#categorizeQuestionDiv').load('categorizequestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>').hide().fadeIn(1000);
    $('#writeQuestionTextarea').slideUp(1000);
    $('#previewQuestionInfo').slideDown(1000);
    $('#buttonCategorizeQuestion').slideUp(1000);
    return false;
  });
});
</script>
