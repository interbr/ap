<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../../php-dev/configuration.php';

header('Content-Type: text/plain; charset=utf-8');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('createactivation DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo 'Server error';
    exit;
}

$id = $_REQUEST['id'] ?? '';
if (!preg_match('/^[A-Za-z0-9]{12}$/', (string)$id)) {
    http_response_code(400);
    echo 'Invalid question id';
    $db->close();
    exit;
}

try {
    // Fetch question and its verification status
    $stmt = $db->prepare('SELECT questionText, email, subject, verific_sent FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();

    if (!$row) {
        echo 'Question not found';
        $db->close();
        exit;
    }

    $questionText = (string)$row['questionText'];
    $emailToVerify = (string)$row['email'];
    $questionSubjectToVerify = (string)$row['subject'];
    $verificationsent = (string)($row['verific_sent'] ?? '0');

    if ($verificationsent === '1') {
        echo 'Verification sent already';
        $db->close();
        exit;
    }

    // Generate a secure activation key
    try {
        $activation = bin2hex(random_bytes(16)); // 32 chars
    } catch (Throwable $e) {
        // fallback
        $activation = bin2hex(random_bytes(8));
    }

    // Insert or update activation record
    $ins = 'INSERT INTO question_verify (questionID, email, activationkey) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE activationkey = VALUES(activationkey)';
    $istmt = $db->prepare($ins);
    $istmt->bind_param('sss', $id, $emailToVerify, $activation);
    $istmt->execute();
    $istmt->close();

    // Mark verification sent on questions table
    $ust = $db->prepare('UPDATE questions SET verific_sent = 1 WHERE questionID = ? LIMIT 1');
    $ust->bind_param('s', $id);
    $ust->execute();
    $ust->close();

    /* the question process moved on: drop the "question is sent" marker so
     * the upload form and the upload endpoints refuse further uploads */
    require_once __ROOT__ . '/../questionassentin-common.php';
    qaWriteSentMarker(preg_replace('/[^A-Za-z0-9_-]/', '', (string)$id));

    // Send verification email
    require_once __ROOT__ . '/../../../../php-dev/class.phpmailer.php';
    $subject = 'Verify your email for Question: ' . $questionSubjectToVerify;
    $msg = strip_tags($questionText);

    $mail = new PHPMailer();
    $mail->IsSendmail();
    $fromEmail = $GLOBALS['siteemail'] ?? 'no-reply@' . ($_SERVER['SERVER_NAME'] ?? 'localhost');
    $fromName  = $GLOBALS['aphost'] ?? 'Question-Answer System';
    $mail->SetFrom($fromEmail, $fromName);
    $mail->AddReplyTo($fromEmail, $fromName);
    $mail->AddAddress($emailToVerify);
    if (!empty($GLOBALS['sentInBCC']) && $GLOBALS['sentInBCC'] === '1' && !empty($GLOBALS['sentInBCCAddress'])) {
        $mail->AddBCC($GLOBALS['sentInBCCAddress']);
    }
    $mail->Subject = $subject;
    $mail->IsHTML(false);

    $host = rtrim($GLOBALS['aphost'] ?? '', '/');
    $body = [];
    $body[] = 'You or somebody else wants to ask a question via ' . $host . ' with this email-address.';
    $body[] = '';
    $body[] = 'To send the question to five randomly chosen agents now, please click on this link:';
    $body[] = $host . '/question/verify/verify.php?email=' . rawurlencode($emailToVerify) . '&key=' . rawurlencode($activation) . '&id=' . rawurlencode($id);
    $body[] = '';
    $body[] = 'By the way, your question is:';
    $body[] = $msg;
    $body[] = '';
    $body[] = 'For questions regarding this question-answer-system or suggestions, please write to ' . ($GLOBALS['siteemail'] ?? $fromEmail) . '.';

    $mail->Body = implode(PHP_EOL, $body);

    if (!$mail->Send()) {
        error_log('createactivation mail error: ' . $mail->ErrorInfo);
        echo 'Mailer Error';
    } else {
        echo 'Message sent!';
    }
} catch (Throwable $e) {
    error_log('createactivation error: ' . $e->getMessage());
    echo 'Server error';
} finally {
    $db->close();
}
