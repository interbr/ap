<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/configuration.php';
require_once __ROOT__ . '/../php/answering-system.php';
require_once __ROOT__ . '/../php/class.phpmailer.php';
header('Content-Type: text/plain; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('sendanswer DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo 'Server error';
    exit;
}

$questionIdRaw = (string)($_REQUEST['id'] ?? '');
$padIdRaw      = (string)($_REQUEST['pad'] ?? '');

// Normalize inputs
$questionId = trim($questionIdRaw);
$padId      = trim($padIdRaw);

// questionID: allow alphanumeric + underscore + dash
if ($questionId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $questionId)) {
    http_response_code(400);
    echo 'Invalid request';
    $db->close();
    exit;
}

// pad ID: allow Etherpad group/pad conventions (includes $)
if ($padId === '' || !preg_match('/^[A-Za-z0-9_\-:\.\$\/\+]+$/', $padId)) {
    http_response_code(400);
    echo 'Invalid pad';
    $db->close();
    exit;
}

try {
    $select = 'SELECT questionText, subject, questionCategories, questionID, email, answer_sent
               FROM questions WHERE questionID = ? LIMIT 1';
    $stmt = $db->prepare($select);
    $stmt->bind_param('s', $questionId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();

    if (!$row) {
        echo 'Question not found';
        $db->close();
        exit;
    }

    $questionText      = (string)$row['questionText'];
    $questionSubject   = (string)$row['subject'];
    $categories        = (string)$row['questionCategories'];
    $questionIDfromDB  = (string)$row['questionID'];
    $question_address  = (string)$row['email'];
    $answersent        = (string)$row['answer_sent'];

    if ($answersent === '1') {
        echo 'Already sent';
        $db->close();
        exit;
    }

    // Mark answered and free agents
    $u = 'UPDATE questions SET answer_sent = 1 WHERE questionID = ?';
    $ust = $db->prepare($u);
    $ust->bind_param('s', $questionIDfromDB);
    $ust->execute();
    $ust->close();

    $ua = 'UPDATE agents SET busy = 0 WHERE busy = 1 AND last_questionID = ?';
    $asta = $db->prepare($ua);
    $asta->bind_param('s', $questionIDfromDB);
    $asta->execute();
    $asta->close();

    // Fetch Etherpad content
    $instance = new EtherpadLiteClient($GLOBALS['etherpadapikey'], rtrim($GLOBALS['etherpadapihost'], '/') . '/api');
    try {
        $padContents = $instance->getHTML($padId);
        $answerHtml  = $padContents->html ?? '';
        $answer      = strip_tags($answerHtml, '<p><br>');
    } catch (Throwable $e) {
        error_log('Etherpad getHTML error: ' . $e->getMessage() . ' | pad=' . $padId);
        $answer = 'Error in answering system';
    }

    // Store answer
    $uq = 'UPDATE questions SET answerText = ? WHERE questionID = ?';
    $ustq = $db->prepare($uq);
    $ustq->bind_param('ss', $answer, $questionIDfromDB);
    $ustq->execute();
    $ustq->close();

    // Prepare and send mail (plain text)
    $subject = 'Answer to Question: ' . $questionSubject;
    $msg     = strip_tags($questionText);
    $mail    = new PHPMailer();
    $mail->IsSendmail();
    $mail->CharSet = 'UTF-8'; // send all mail as proper UTF-8

    $fromEmail = $GLOBALS['siteemail'] ?? ('no-reply@' . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
    $fromName  = $GLOBALS['aphost'] ?? 'Question-Answer System';
    $mail->SetFrom($fromEmail, $fromName);
    $mail->AddReplyTo($fromEmail, $fromName);
    $mail->AddAddress($question_address);
    if (!empty($GLOBALS['sentInBCC']) && $GLOBALS['sentInBCC'] === '1' && !empty($GLOBALS['sentInBCCAddress'])) {
        $mail->AddBCC($GLOBALS['sentInBCCAddress']);
    }
    $mail->Subject = $subject;
    $mail->IsHTML(false);

    $answerTextPlain = preg_replace('#<br\s*/?>#i', "\n", $answer);
    $answerTextPlain = strip_tags($answerTextPlain);

    $bodyLines = [];
    $bodyLines[] = 'You just received an answer';
    $bodyLines[] = '';
    $bodyLines[] = 'The question had the subject: ' . $questionSubject;
    $bodyLines[] = 'It was sorted to the following categories: ' . $categories;
    $bodyLines[] = '';
    $bodyLines[] = 'The Question was:';
    $bodyLines[] = $msg;
    $bodyLines[] = '';
    $bodyLines[] = 'The answer is:';
    $bodyLines[] = $answerTextPlain;
    $bodyLines[] = '';
    $bodyLines[] = 'If you want to allow to publish the question and answer, please click the following link:';
    $bodyLines[] = rtrim($GLOBALS['aphost'] ?? '', '/') . '/publish/publish.php?email=' . rawurlencode($question_address) . '&id=' . rawurlencode($questionIDfromDB);
    $bodyLines[] = '';
    $bodyLines[] = 'For questions regarding this question-answer-system or suggestions, please write to ' . ($GLOBALS['siteemail'] ?? $fromEmail) . '.';
    $mail->Body = implode(PHP_EOL, $bodyLines);

    if (!$mail->Send()) {
        error_log('sendanswer mail error: ' . $mail->ErrorInfo);
        echo 'Mailer Error';
    } else {
        echo 'Message sent!';
    }
} catch (Throwable $e) {
    error_log('sendanswer error: ' . $e->getMessage());
    echo 'Server error';
}

$db->close();
