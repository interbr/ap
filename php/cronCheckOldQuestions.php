<?php
define('__ROOT__', dirname(dirname(__FILE__))); 
require_once(__ROOT__.'/php/configuration.php'); //a file with configurations
require_once (__ROOT__.'/php/class.phpmailer.php');

$dbhandle = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS["dbpw"], $GLOBALS['db']);
$timeold = strtotime("+5 minutes");
$checkOldQuestions = $dbhandle->query("SELECT * FROM answer_access WHERE old = '0' AND timetoanswerSession < $timeold");
$oldQuestionResult = array();
while ($oldQuestionRow = mysqli_fetch_array($checkOldQuestions)) {
    $oldQuestionResult[] = strip_tags($oldQuestionRow['questionID']);
}
if (mysqli_affected_rows($dbhandle) > 0) {
foreach($oldQuestionResult as $questionID) {
$checkOldQuestionExcuseQ = $dbhandle->query("SELECT * FROM questions WHERE questionID='".$questionID."' AND excuse = '0' AND sent = '1' AND answer_sent = '0'");
while($excuserow = $checkOldQuestionExcuseQ->fetch_assoc()) {
$questionText = strip_tags($excuserow['questionText']);
$questionEmail = strip_tags($excuserow['email']);
$questionSubject = strip_tags($excuserow['subject']);
};
if (mysqli_affected_rows($dbhandle) > 0) {

$subject = "Sorry, Question not answered: ".strip_tags($questionSubject);
$msg = $questionText;

// send mail
$mail = new PHPMailer();
$mail->IsSendmail();
    $mail->CharSet = 'UTF-8'; // send all mail as proper UTF-8
$mail->SetFrom('no-reply@amored-police.org', 'idea.amored-police.com question-answer-system');
$mail->AddReplyTo('no-reply@amored-police.org','idea.amored-police.com question-answer-system');
$mail->AddAddress($questionEmail);
if ( $GLOBALS["sentInBCC"] == '1' ) {
  $mail->AddBCC($GLOBALS["sentInBCCAddress"]); }
$mail->Subject = $subject;
$mail->IsHTML(false);
$mail->Body = 'Sorry, this is to inform you that your question with subject: '.$questionSubject.'
wasn\'t answered.

The Question was:
'.$msg.'

Five agents who received this question had 90 minutes to answer the question.

For questions regarding this question-answer-system or suggestions, please feel free to write to felix_longolius@amored-police.org

'.$GLOBALS["aphost"].'';

if(!$mail->Send()) {
  echo "Mailer Error: " . $mail->ErrorInfo;
} else {
  echo "Question excused!";
}
$setExcuseSent = "UPDATE questions SET excuse = '1' WHERE questionID = '".$dbhandle->real_escape_string($questionID)."'";
$dbhandle->query($setExcuseSent);
$setAgentsAvailable = "UPDATE agents SET busy = '0' WHERE busy = '1' AND last_questionID = '".$dbhandle->real_escape_string($questionID)."'";
$dbhandle->query($setAgentsAvailable);
$dbhandle->close();
echo $questionID; }
}
}
?>
