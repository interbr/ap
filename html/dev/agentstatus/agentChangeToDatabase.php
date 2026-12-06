<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/../../../php-dev/class.phpmailer.php';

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

// Weekly 7-day availability scheme (7-day ahead stripe): a repeating week
// stored as JSON in agenttime. Falls back to the traditional slot list when
// absent or invalid. Dispatch queries (LIKE '%slot%') keep matching either
// format, because the slot tokens appear as substrings inside the JSON.
$weeklyRaw = trim((string)($_POST['agenttimeWeekly'] ?? ''));
$agenttime = null;
if ($weeklyRaw !== '') {
    $decoded = json_decode($weeklyRaw, true);
    if (is_array($decoded) && ($decoded['weekly'] ?? null) === 1
        && isset($decoded['days']) && is_array($decoded['days'])) {
        $clean = [];
        $valid = true;
        foreach (['mon','tue','wed','thu','fri','sat','sun'] as $dayKey) {
            $daySlots = $decoded['days'][$dayKey] ?? null;
            if (!is_array($daySlots)) { $valid = false; break; }
            $clean[$dayKey] = array_values(array_intersect($daySlots, $allowedSlots));
        }
        if ($valid) {
            $agenttime = json_encode(['weekly' => 1, 'days' => $clean], JSON_UNESCAPED_UNICODE);
        }
    }
}
if ($agenttime === null) {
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
} // end traditional fallback

// ---------- weekly history / memory dataset (client-fed, server-built) ------
// Same rules as at signup: from the returned set only entries marked
// "memorize" or "deleted" are processed; the just-saved timetable becomes
// the most recent history entry when it differs from the previous first
// entry. Stored in agents.agenttimehist and returned to the browser.
function buildAgenttimeHist(?string $prevRaw, string $currentWeekly, ?string $clientRaw): string {
    $prev = ['history' => [], 'memory' => []];
    if ($prevRaw !== null && $prevRaw !== '') {
        $d = json_decode($prevRaw, true);
        if (is_array($d)) {
            $prev['history'] = is_array($d['history'] ?? null) ? $d['history'] : [];
            $prev['memory']  = is_array($d['memory'] ?? null) ? $d['memory'] : [];
        }
    }
    $norm = function ($arr): array {
        $out = [];
        foreach ((array)$arr as $en) {
            if (is_string($en)) {
                $out[] = ['json' => $en, 'del' => false];
                continue;
            }
            if (is_array($en) && isset($en['json']) && is_string($en['json'])) {
                $out[] = ['json' => $en['json'], 'del' => !empty($en['del']),
                          'mem' => !empty($en['mem'])];
            }
        }
        return $out;
    };
    $client = ['memory' => [], 'history' => [], 'deleted' => []];
    if ($clientRaw !== null && $clientRaw !== '') {
        $d = json_decode($clientRaw, true);
        if (is_array($d)) {
            $client['memory']  = $norm($d['memory'] ?? []);
            $client['history'] = $norm($d['history'] ?? []);
            $client['deleted'] = array_values(array_filter((array)($d['deleted'] ?? []), 'is_string'));
        }
    }
    foreach (['memory', 'history'] as $k) {
        foreach ($client[$k] as $en) {
            if ($en['del'] && !in_array($en['json'], $client['deleted'], true)) {
                $client['deleted'][] = $en['json'];
            }
        }
    }
    $deleted = $client['deleted'];
    $has = function (array $list, string $json): bool {
        foreach ($list as $en) {
            if (($en['json'] ?? null) === $json) return true;
        }
        return false;
    };

    $history = array_values(array_filter($prev['history'], function ($en) use ($deleted) {
        return !in_array((string)($en['json'] ?? ''), $deleted, true);
    }));
    $prevFirst = $prev['history'][0]['json'] ?? null;
    if ($currentWeekly !== $prevFirst) {
        $foundAt = null;
        foreach ($history as $i => $en) {
            if (($en['json'] ?? null) === $currentWeekly) { $foundAt = $i; break; }
        }
        if ($foundAt !== null) {
            $en = $history[$foundAt];
            unset($history[$foundAt]);
            array_unshift($history, $en);
            $history = array_values($history);
        } else {
            array_unshift($history, ['json' => $currentWeekly]);
        }
    }
    if (count($history) > 5) {
        $history = array_slice($history, 0, 5);
    }

    $memory = array_values(array_filter($prev['memory'], function ($en) use ($deleted) {
        return !in_array((string)($en['json'] ?? ''), $deleted, true);
    }));
    // mem preferences from the client history: entries marked "mem" join the
    // memory (deletion marks win over memory marks)
    foreach ($client['history'] as $en) {
        if (!empty($en['mem']) && !in_array($en['json'], $deleted, true)
            && !$has($memory, $en['json'])) {
            $memory[] = ['json' => $en['json']];
        }
    }
    foreach ($client['memory'] as $en) {
        if (!empty($en['del']) || in_array($en['json'], $deleted, true)) continue;  // deletion mark wins
        if (!$has($memory, $en['json'])) {
            $memory[] = ['json' => $en['json']];
        }
    }
    if (count($memory) > 3) {
        $memory = array_slice($memory, -3);
    }
    if (!count($memory) && !count($prev['history']) && !count($prev['memory'])) {
        $memory = [['json' => $currentWeekly]];
    }
    return json_encode(['history' => $history, 'memory' => $memory], JSON_UNESCAPED_UNICODE);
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

// previous saved dataset (for the history chain) + normalised current scheme
$prevHistRaw = null;
try {
    $ph = $db->prepare('SELECT agenttimehist FROM agents WHERE email = ? AND pcode = ? LIMIT 1');
    $ph->bind_param('ss', $originalmail, $pcode);
    $ph->execute();
    $ph->bind_result($prevHistRaw);
    $ph->fetch();
    $ph->close();
} catch (Throwable $e) {
    $prevHistRaw = null;
}
$histCurrent = $agenttime;
if ($histCurrent !== '' && $histCurrent[0] !== '{') {
    $slotsH = $histCurrent === 'never' ? [] : array_values(array_intersect(explode(',', $histCurrent), $allowedSlots));
    $daysH = [];
    foreach (['mon','tue','wed','thu','fri','sat','sun'] as $dayKeyH) {
        $daysH[$dayKeyH] = $slotsH;
    }
    $histCurrent = json_encode(['weekly' => 1, 'days' => $daysH], JSON_UNESCAPED_UNICODE);
}
$clientHistRaw = trim((string)($_POST['agenttimeHistory'] ?? ''));
$agenttimehist = buildAgenttimeHist($prevHistRaw, $histCurrent, $clientHistRaw !== '' ? $clientHistRaw : null);

// Prepare and execute update
$updateSql = 'UPDATE agents 
              SET continent = ?, wanted = ?, unwanted = ?, email = ?, agenttzone = ?, agenttime = ?, agenttimehist = ?
              WHERE email = ? AND pcode = ?';

try {
    $stmt = $db->prepare($updateSql);
    if ($stmt === false) {
        throw new RuntimeException('Failed to prepare statement.');
    }

    // All values are strings: sssssssss
    $stmt->bind_param(
        'sssssssss',
        $agentcontinent,
        $wantedCategories,
        $unwantedCategories,
        $agentemail,
        $agenttzone,
        $agenttime,
        $agenttimehist,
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

// hand the freshly built, saved dataset back to the browser so the
// "Previous settings" list feeds from the saved entries (latest first)
echo '<script type="application/json" id="weekHistorySeed">'
   . str_replace('</', '<\/', $agenttimehist)
   . '</script>' . PHP_EOL;

// Send confirmation email
try {
    $mail = new PHPMailer();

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
