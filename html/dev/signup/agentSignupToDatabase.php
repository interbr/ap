<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/../../../php-dev/class.phpmailer.php';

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
    // traditional everyday-same settings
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
// The client returns its history/memory set together with the timetable.
// From that returned set only entries marked "memorize" or "deleted" are
// processed: memorize marks feed the sticky memory (max 3), deleted marks
// strike entries from the stored history and memory. The just-saved
// timetable becomes the most recent history entry when it differs from the
// previous first entry. On the very first save the memory is fed with its
// first entry (the saved timetable). Stored in agents.agenttimehist.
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
                $out[] = ['json' => $en['json'], 'del' => !empty($en['del'])];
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

    // history: previous chain minus deleted; current timetable on top if new
    $history = array_values(array_filter($prev['history'], function ($en) use ($deleted) {
        return !in_array((string)($en['json'] ?? ''), $deleted, true);
    }));
    $prevFirst = $prev['history'][0]['json'] ?? null;
    if (is_string($prevFirst)) $prevFirst = $prevFirst;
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

    // memory: previous minus deleted, plus returned memorize marks, cap 3
    $memory = array_values(array_filter($prev['memory'], function ($en) use ($deleted) {
        return !in_array((string)($en['json'] ?? ''), $deleted, true);
    }));
    foreach ($client['memory'] as $en) {
        if ($en['del']) continue;
        if (!$has($memory, $en['json'])) {
            $memory[] = ['json' => $en['json']];
        }
    }
    if (count($memory) > 3) {
        $memory = array_slice($memory, -3);
    }
    // first save: the memory is fed with its first entry
    if (!count($memory) && !count($prev['history']) && !count($prev['memory'])) {
        $memory = [['json' => $currentWeekly]];
    }
    return json_encode(['history' => $history, 'memory' => $memory], JSON_UNESCAPED_UNICODE);
}

// normalise the just-saved scheme to weekly JSON for the history entry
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
$agenttimehist = buildAgenttimeHist(null, $histCurrent, $clientHistRaw !== '' ? $clientHistRaw : null);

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

$insertSql = 'INSERT INTO agents (whyAgent, continent, wanted, unwanted, email, agenttzone, agenttime, agenttimehist, active, pcode) 
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

try {
    $stmt = $db->prepare($insertSql);
    if ($stmt === false) {
        throw new RuntimeException('Failed to prepare insert statement');
    }

    $types = 'ssssssssis';
    $stmt->bind_param(
        $types,
        $whyAgent,
        $agentcontinent,
        $wantedCategories,
        $unwantedCategories,
        $agentemail,
        $agenttzone,
        $agenttime,
        $agenttimehist,
        $active,
        $pcode
    );

    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new RuntimeException('Failed to insert agent record.');
    }

    $stmt->close();

    // hand the freshly built, saved dataset back to the browser so the
    // "Previous settings" list feeds from the saved entries (latest first)
    echo '<script type="application/json" id="weekHistorySeed">'
       . str_replace('</', '<\/', $agenttimehist)
       . '</script>' . PHP_EOL;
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
