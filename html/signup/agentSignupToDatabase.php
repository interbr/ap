<?php
declare(strict_types=1);

define('__ROOT__', dirname(dirname(dirname(__FILE__))));
require_once __ROOT__ . '/php/configuration.php';
require_once __ROOT__ . '/php/class.phpmailer.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('DB connection error (signup): ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

function safeText(?string $val, int $maxLen = 2000): string {
    if ($val === null) return '';
    $s = trim(strip_tags($val));
    if ($maxLen > 0 && mb_strlen($s) > $maxLen) {
        $s = mb_substr($s, 0, $maxLen);
    }
    return $s;
}

$allowedSlots = ['0-6','6-10','10-12','12-15','15-18','18-20','20-22','22-24'];

$whyAgent = safeText($_POST['whyAgent'] ?? '', 2000);
$agentcontinent = safeText($_POST['agentContinent'] ?? '', 255);
$wantedCategories = safeText($_POST['agentWantedCategories'] ?? '', 255);
$unwantedCategories = safeText($_POST['agentUnwantedCategories'] ?? '', 255);
$agentemailRaw = $_POST['agentaddress'] ?? '';
$agenttzone = safeText($_POST['agenttimezone'] ?? '', 255);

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

if ($agentemailRaw === '' || !filter_var($agentemailRaw, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Please provide a valid email address.';
} else {
    $agentemail = mb_strtolower(trim($agentemailRaw));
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

if ($whyAgent === '') {
    $whyAgent = 'No reason provided.';
}

if ($errors) {
    // Keep 200 so frontend success-handler shows messages
    foreach ($errors as $err) {
        echo '<div class="textdiv">' . htmlspecialchars($err, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</div>\n";
    }
    $db->close();
    exit;
}

// ---------- FIXED EMAIL CHECK: only select `active` (avoid assuming `id` exists) ----------
try {
    // Only request the `active` column; many schemas use different PK names.
    $chk = $db->prepare('SELECT `active` FROM `agents` WHERE `email` = ? LIMIT 1');
    if ($chk === false) {
        throw new RuntimeException('Failed to prepare email-check statement');
    }
    $chk->bind_param('s', $agentemail);
    $chk->execute();
    $chk->bind_result($existingActive);
    $found = $chk->fetch(); // true when a row is found
    $chk->close();

    if ($found) {
        if ((int)($existingActive ?? 0) === 1) {
            echo '<div class="textdiv">This email is already registered and active. If you lost access, please contact the system administrator.</div>';
        } else {
            echo '<div class="textdiv">This email has been registered but not yet activated. If you did not receive an activation email, please contact the system administrator to resend it.</div>';
        }
        $db->close();
        exit;
    }
} catch (Throwable $e) {
    error_log('DB email check error (signup): ' . $e->getMessage());
    // keep generic message for real server errors
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    $db->close();
    exit;
}
// ---------- end email check ----------

try {
    $pcode = bin2hex(random_bytes(16));
} catch (Throwable $e) {
    $pcode = bin2hex(random_bytes(8));
}

$active = 0;

$insertSql = 'INSERT INTO agents (whyAgent, continent, wanted, unwanted, email, agenttzone, agenttime, active, pcode) 
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';

try {
    $stmt = $db->prepare($insertSql);
    if ($stmt === false) {
        throw new RuntimeException('Failed to prepare insert statement');
    }

    $types = 'sssssssis';
    $stmt->bind_param(
        $types,
        $whyAgent,
        $agentcontinent,
        $wantedCategories,
        $unwantedCategories,
        $agentemail,
        $agenttzone,
        $agenttime,
        $active,
        $pcode
    );

    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new RuntimeException('Failed to insert agent record.');
    }

    $stmt->close();
} catch (Throwable $e) {
    $isDuplicate = false;

    if ($e instanceof mysqli_sql_exception) {
        $isDuplicate = ((int)$e->getCode() === 1062);
    } else {
        $msg = $e->getMessage();
        if (stripos($msg, 'duplicate') !== false || stripos($msg, '1062') !== false) {
            $isDuplicate = true;
        }
    }

    if ($isDuplicate) {
        echo '<div class="textdiv">This email is already registered. If you did not receive the activation email, please contact the system administrator to resend it.</div>';
    } else {
        error_log('DB insert error (signup): ' . $e->getMessage());
        echo '<div class="textdiv">Sorry, there was an error saving your signup. Please try again later or contact the system administrator.</div>';
    }
    $db->close();
    exit;
}

// Send activation email (best-effort)
try {
    $mail = new PHPMailer(true);
    $mail->CharSet = 'UTF-8'; // send all mail as proper UTF-8

    $fromEmail = $GLOBALS['siteemail'] ?? ('no-reply@' . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
    $fromName  = $GLOBALS['aphost'] ?? 'Question-Answer System';

    $mail->SetFrom($fromEmail, $fromName);
    $mail->AddReplyTo($fromEmail, $fromName);
    $mail->AddAddress($agentemail);
    if (!empty($GLOBALS['sentInBCC']) && $GLOBALS['sentInBCC'] === '1' && !empty($GLOBALS['sentInBCCAddress'])) {
        $mail->AddBCC($GLOBALS['sentInBCCAddress']);
    }

    $mail->Subject = 'Agent Signup';
    $mail->IsHTML(false);

    $host = rtrim($GLOBALS['aphost'] ?? ($_SERVER['HTTP_HOST'] ?? ''), '/');
    $siteEmailContact = $GLOBALS['siteemail'] ?? $fromEmail;

    $bodyLines = [];
    $bodyLines[] = 'Thank you for signing up at ' . $host . '!';
    $bodyLines[] = '';
    $bodyLines[] = 'Please activate your account by clicking the following link:';
    $bodyLines[] = '';
    $bodyLines[] = 'Activate account:';
    $bodyLines[] = $host . '/agentstatus/changeactive.php?email=' . rawurlencode($agentemail) . '&pcode=' . rawurlencode($pcode) . '&status=1';
    $bodyLines[] = '';
    $bodyLines[] = 'Change settings (after activation):';
    $bodyLines[] = $host . '/agentstatus/settings.php?email=' . rawurlencode($agentemail) . '&pcode=' . rawurlencode($pcode) . '&settings=1';
    $bodyLines[] = '';
    $bodyLines[] = 'Pause/delete account:';
    $bodyLines[] = $host . '/agentstatus/deleteaccount.php?email=' . rawurlencode($agentemail) . '&pcode=' . rawurlencode($pcode) . '&delete=1';
    $bodyLines[] = '';
    $bodyLines[] = 'Contact: ' . $siteEmailContact;

    $mail->Body = implode(PHP_EOL, $bodyLines);

    if (!$mail->Send()) {
        error_log('PHPMailer send failed (signup): ' . ($mail->ErrorInfo ?? 'unknown'));
        echo '<div class="textdiv">Thank you! Data saved. We attempted to send an activation email but failed; please contact the system administrator.</div>';
    } else {
        echo '<div class="textdiv">Thank you! Data saved. You were sent an email with an activation-link.</div>';
    }
} catch (Throwable $e) {
    error_log('Mail error (signup): ' . $e->getMessage());
    echo '<div class="textdiv">Thank you! Data saved. However, sending the activation email failed. Please contact the system administrator.</div>';
}

$db->close();
