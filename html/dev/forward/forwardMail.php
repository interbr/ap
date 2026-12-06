<?php
define('__ROOT__', dirname(__FILE__)); 
require_once(__ROOT__.'/../../../php-dev/configuration.php'); //a file with configurations
require_once(__ROOT__.'/../../../php-dev/answering-system.php'); //a file with etherpad-api-class
require_once(__ROOT__.'/../../../php-dev/agenttime.php'); //availability examination (7-day weekly timetable)
$dbhandle = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS["dbpw"], $GLOBALS['db']);
$questionToSend = $dbhandle->query("SELECT * FROM questions WHERE questionID='".$dbhandle->real_escape_string($_GET["id"])."'");
while($questionrow = $questionToSend->fetch_assoc()) {
$questionText = $questionrow['questionText'];
$questionSubject = strip_tags($questionrow['subject']);
$categories = strip_tags($questionrow['questionCategories']);
$questionIDfromDB = strip_tags($questionrow['questionID']);
$timeofsending = strip_tags($questionrow['time-of-sending']);
$questionverified = $questionrow['active'];
$answersent = $questionrow['answer_sent'];
};
if ( $questionverified == '1' ) {
if ( $answersent == '0' ) {
$agentcodeForwarding = strip_tags($_GET["agentcode"]);
$emailForwarding = strip_tags($_GET["email"]);
$authorIDForwarding = strip_tags($_GET["authorID"]);
$agentForwarding = $dbhandle->query("SELECT * FROM answer_access WHERE questionID='".$dbhandle->real_escape_string($_GET["id"])."' AND $agentcodeForwarding='".$dbhandle->real_escape_string($authorIDForwarding)."'");
if (mysqli_affected_rows($dbhandle) == 1) {
while($forwardingrow = $agentForwarding->fetch_assoc()) {
$forwardingSessionIDCol = $agentcodeForwarding."sessionID";
$forwardingSessionID = strip_tags($forwardingrow[$forwardingSessionIDCol]);
$forwardingGroupID = strip_tags($forwardingrow['groupID']);
$forwardingPadID = strip_tags($forwardingrow['padID']);
$forwardingTimeToAnswer = strip_tags($forwardingrow['timetoanswerSession']);
};
if (time() < $forwardingTimeToAnswer)
{
$agentsAlreadySent = $dbhandle->query("SELECT * FROM question_answer_agents WHERE questionID='".$dbhandle->real_escape_string($_GET["id"])."'");
while($agentsAlreadySentRow = $agentsAlreadySent->fetch_assoc()) {
$agentsAlreadySentResult = strip_tags($agentsAlreadySentRow['agents']);
};
$agentsAlreadySentArray = explode(",", $agentsAlreadySentResult);


// Which agent is available right now? The 7-day weekly timetable
// (agents.agenttime) is examined day-aware against each agent's own
// timezone; legacy slot lists and 'never' keep their old meaning
// (see php/agenttime.php).
$forwardedCandidates = array();
$candRes = $dbhandle->query("SELECT email, pcode, agenttzone, agenttime FROM agents
WHERE (active='1') AND (busy='0') AND (blocked='0')
AND (NOT FIND_IN_SET(email, '" . $dbhandle->real_escape_string($agentsAlreadySentResult ?? '') . "'))");
while ($cand = $candRes->fetch_assoc()) {
    if (agentAvailableNow((string)$cand['agenttime'], (string)$cand['agenttzone'])) {
        $forwardedCandidates[] = $cand;
    }
}
$candRes->free();
shuffle($forwardedCandidates);              // was: ORDER BY RAND() LIMIT 0,1

if (count($forwardedCandidates) > 0) {

require_once (__ROOT__.'/../../../php-dev/class.phpmailer.php');

$forwardedAgentAddress = strip_tags($forwardedCandidates[0]['email']);
$forwardedAgentPcode = strip_tags($forwardedCandidates[0]['pcode']);

$writeQuestionAnswerAgents = "UPDATE question_answer_agents SET agents = IFNULL(CONCAT(agents, ',".$dbhandle->real_escape_string($forwardedAgentAddress)."'), '".$dbhandle->real_escape_string($forwardedAgentAddress)."') WHERE questionID = '".$dbhandle->real_escape_string($_GET["id"])."'";
$dbhandle->query($writeQuestionAnswerAgents);

$instance = new EtherpadLiteClient($GLOBALS["etherpadapikey"], $GLOBALS["etherpadapihost"].'/api');
$instance->deleteSession($forwardingSessionID);


  $author = $instance->createAuthor($forwardedAgentAddress); // This really needs explaining..
  $forwardedAuthorID = $author->authorID;

$sessionID = $instance->createSession($forwardingGroupID, $forwardedAuthorID, $forwardingTimeToAnswer);
$forwardedAgentSessionID = $sessionID->sessionID;

$timetoanswer = $forwardingTimeToAnswer;
$timedisplay = date('c',$timetoanswer);
$timetomeet = strtotime('-60 minutes', $timetoanswer);
$timetomeetdisplay = gmdate('D, H:i:s',$timetomeet);

$subject = "Forwarded Question: ".strip_tags(utf8_decode($questionSubject))." -- Please answer quick or forward again!";
$msg = strip_tags($questionText);

$writeForwardedAgentData = "UPDATE answer_access SET $agentcodeForwarding = '".$dbhandle->real_escape_string($forwardedAuthorID)."', $forwardingSessionIDCol = '".$dbhandle->real_escape_string($forwardedAgentSessionID)."' WHERE questionID = '".$dbhandle->real_escape_string($_GET["id"])."'";
$dbhandle->query($writeForwardedAgentData);
$setAgentNotBusy = "UPDATE agents SET busy = '0' WHERE email = '".$dbhandle->real_escape_string($emailForwarding)."'";
$dbhandle->query($setAgentNotBusy);
$setAgentBusy = "UPDATE agents SET busy = '1', last_questionID = '".$dbhandle->real_escape_string($questionIDfromDB)."' WHERE email = '".$dbhandle->real_escape_string($forwardedAgentAddress)."'";
$dbhandle->query($setAgentBusy);
// send mail

//Create a new PHPMailer instance
$mail = new PHPMailer();
// Set PHPMailer to use the sendmail transport
$mail->IsSendmail();
//Set who the message is to be sent from
$mail->SetFrom('no-reply@amored-police.org', 'idea.amored-police.com question-answer-system');
//Set an alternative reply-to address
$mail->AddReplyTo('no-reply@amored-police.org','idea.amored-police.com question-answer-system');
//Set who the message is to be sent to
$mail->AddAddress($forwardedAgentAddress);
if ( $GLOBALS["sentInBCC"] == '1' ) {
  $mail->AddBCC($GLOBALS["sentInBCCAddress"]); }
//Set the subject line
$mail->Subject = $subject;
$mail->IsHTML(false);
//Read an HTML message body from an external file, convert referenced images to embedded, convert HTML into a basic plain-text alternative body
$mail->Body = 'You just received a forwarded question!

It has the subject: '.utf8_decode($questionSubject).'
It is sorted to the following categories: '.$categories.'

The Question is:
'.utf8_decode($msg).'

You and the other four agents who received this question will have 90 minutes to answer this question. Why not meet in 30 minutes (GMT '.$timetomeetdisplay.')?
GMT (Greenwich mean time) is i.e. Berlin-time -2, Chicago-time +6, Hong-Kong-time -8 ...

Follow this link to answer the question:
'.$GLOBALS["aphost"].'/answer/index.php?id='.$questionIDfromDB.'&agentcode='.$agentcodeForwarding.'&authorID='.$forwardedAuthorID.'

If you have no time to answer the question, too:
'.$GLOBALS["aphost"].'/forward/forward.php?id='.$questionIDfromDB.'&agentcode='.$agentcodeForwarding.'&email='.urlencode($forwardedAgentAddress).'&authorID='.$forwardedAuthorID.'


If you want to pause your account, follow this link:
'.$GLOBALS["aphost"].'/agentstatus/changeactive.php?email='.urlencode($forwardedAgentAddress).'&pcode='.$forwardedAgentPcode.'&status=0
If at any time you want to reactivate your account:
'.$GLOBALS["aphost"].'/agentstatus/changeactive.php?email='.urlencode($forwardedAgentAddress).'&pcode='.$forwardedAgentPcode.'&status=1
If you want to change your settings (i.e. availability):
'.$GLOBALS["aphost"].'/agentstatus/settings.php?email='.urlencode($forwardedAgentAddress).'&pcode='.$forwardedAgentPcode.'&settings=1
If you want to delete your account:
'.$GLOBALS["aphost"].'/agentstatus/deleteaccount.php?email='.urlencode($forwardedAgentAddress).'&pcode='.$forwardedAgentPcode.'&delete=1

For questions regarding this question-answer-system or suggestions, please feel free to write to '.$GLOBALS["siteemail"].'.';

if(!$mail->Send()) {
  echo "Mailer Error: " . $mail->ErrorInfo;
} else {
  echo "Question forwarded!";
}


}
else {
echo "No agent found"; };
}
else {
echo "Question is old and not valid anymore"; };
}
else {
echo "No question found"; };
}
else {
echo "Question answered already"; };
}
else {
echo "Forwarding not possible"; };
$dbhandle->close();


?>
