<?php
declare(strict_types=1);

define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/configuration.php';
require_once __ROOT__ . '/../php/class.phpmailer.php';

header('Content-Type: text/html; charset=utf-8');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

function safeText(?string $val, int $maxLen = 255): string {
    if ($val === null) return '';
    $s = trim(strip_tags($val));
    if ($maxLen > 0 && mb_strlen($s) > $maxLen) {
        $s = mb_substr($s, 0, $maxLen);
    }
    return $s;
}

$allowedSlots = ['0-6','6-10','10-12','12-15','15-18','18-20','20-22','22-24'];

$agentcontinent      = safeText($_POST['agentContinent'] ?? '', 255);
$wantedCategories    = safeText($_POST['agentWantedCategories'] ?? '', 255);
$unwantedCategories  = safeText($_POST['agentUnwantedCategories'] ?? '', 255);
$agentemailRaw       = $_POST['agentaddress'] ?? '';
$agenttzone          = safeText($_POST['agenttimezone'] ?? '', 255);
$originalmailRaw     = $_POST['originalmail'] ?? '';
$pcode               = safeText($_POST['pcode'] ?? '', 255);

if (isset($_POST['agenttime']) && is_array($_POST['agenttime'])) {
    $times = array_values($_POST['agenttime']);
    $filtered = [];
    foreach ($times as $t) {
        $t = (string)$t;
        if (in_array($t, $allowedSlots, true)) {
            $filtered[] = $t;
        }
    }
    $agenttime = $filtered ? implode(',', $filtered) : 'never';
} else {
    $agenttime = 'never';
}

// Basic validation
$errors = [];

if ($originalmailRaw === '' || !filter_var($originalmailRaw, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Original email is invalid.';
} else {
    $originalmail = mb_strtolower(trim($originalmailRaw));
}

if ($agentemailRaw === '' || !filter_var($agentemailRaw, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Please provide a valid email address.';
} else {
    $agentemail = mb_strtolower(trim($agentemailRaw));
}

if ($pcode === '') {
    $errors[] = 'Missing security code.';
}

if ($agenttzone === '') {
    $errors[] = 'Please select a timezone.';
}

if ($agentcontinent === '') {
    $errors[] = 'Please select your continent.';
}

if ($wantedCategories === '') {
    $errors[] = 'Please select a category you are good in.';
}

if ($unwantedCategories === '') {
    $errors[] = 'Please select a category you do not want to answer.';
}

if ($errors) {
    http_response_code(400);
    foreach ($errors as $err) {
        echo '<div class="textdiv">' . htmlspecialchars($err, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</div>\n";
    }
    $db->close();
    exit;
}

// Prepare and execute update
$updateSql = 'UPDATE agents 
              SET continent = ?, wanted = ?, unwanted = ?, email = ?, agenttzone = ?, agenttime = ?
              WHERE email = ? AND pcode = ?';

try {
    $stmt = $db->prepare($updateSql);
    if ($stmt === false) {
        throw new RuntimeException('Failed to prepare statement.');
    }

    // All values are strings: ssssssss
    $stmt->bind_param(
        'ssssssss',
        $agentcontinent,
        $wantedCategories,
        $unwantedCategories,
        $agentemail,
        $agenttzone,
        $agenttime,
        $originalmail,
        $pcode
    );

    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
} catch (Throwable $e) {
    error_log('DB update error: ' . $e->getMessage());
    echo '<div class="textdiv">Sorry, there was an error. Please retry or contact the system administrator.</div>';
    $db->close();
    exit;
}

if ($affected === 0) {
    // Could be no change or wrong credentials
    echo '<div class="textdiv">No changes were made. (Did you change anything, or is the activation code correct?)</div>';
    $db->close();
    exit;
}

// Send confirmation email
try {
    $mail = new PHPMailer();
    $mail->CharSet = 'UTF-8'; // send all mail as proper UTF-8

    // Configure sender from config if provided
    $fromEmail = $GLOBALS['siteemail'] ?? ('no-reply@' . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
    $fromName  = $GLOBALS['aphost'] ?? 'Question-Answer System';

    // If PHPMailer supports method names used below, this will work with older class.phpmailer.php
    $mail->SetFrom($fromEmail, $fromName);
    $mail->AddReplyTo($fromEmail, $fromName);
    $mail->AddAddress($agentemail);

    if (!empty($GLOBALS['sentInBCC']) && $GLOBALS['sentInBCC'] === '1' && !empty($GLOBALS['sentInBCCAddress'])) {
        $mail->AddBCC($GLOBALS['sentInBCCAddress']);
    }

    $mail->Subject = 'Confirmation for refresh of data';
    $mail->IsHTML(false);

    $host = rtrim($GLOBALS['aphost'] ?? ($_SERVER['HTTP_HOST'] ?? ''), "/");

    $bodyLines = [];
    $bodyLines[] = 'Thank you for refreshing your data at ' . $host . '!';
    $bodyLines[] = '';
    $bodyLines[] = 'Change your data again:';
    $bodyLines[] = $host . '/agentstatus/settings.php?email=' . rawurlencode($agentemail) . '&pcode=' . rawurlencode($pcode) . '&settings=1';
    $bodyLines[] = '';
    $bodyLines[] = 'At anytime you may pause or delete your account with the following link:';
    $bodyLines[] = $host . '/agentstatus/deleteaccount.php?email=' . rawurlencode($agentemail) . '&pcode=' . rawurlencode($pcode) . '&delete=1';
    $bodyLines[] = '';
    $bodyLines[] = 'Activate your account again at any time with the following link:';
    $bodyLines[] = $host . '/agentstatus/changeactive.php?email=' . rawurlencode($agentemail) . '&pcode=' . rawurlencode($pcode) . '&status=1';
    $bodyLines[] = '';
    $bodyLines[] = 'For questions regarding this question-answer-system or suggestions, please write to ' . ($GLOBALS['siteemail'] ?? $fromEmail) . '.';

    $mail->Body = implode(PHP_EOL, $bodyLines);

    if (!$mail->Send()) {
        error_log('PHPMailer send failed: ' . $mail->ErrorInfo);
        echo '<div class="textdiv">Thank you! Data saved. We attempted to send a confirmation email but failed; please contact the system administrator.</div>';
    } else {
        echo '<div class="textdiv">Thank you! Data saved. You were sent a confirmation email.</div>';
    }
} catch (Throwable $e) {
    error_log('Mail error: ' . $e->getMessage());
    echo '<div class="textdiv">Thank you! Data saved. However, sending the confirmation email failed. Please contact the system administrator.</div>';
}

$db->close();
