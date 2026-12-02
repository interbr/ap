<?php
declare(strict_types=1);
define('__ROOT__', dirname(dirname(__FILE__)));
require_once __ROOT__ . '/../php/configuration.php';
require_once __ROOT__ . '/../php/answering-system.php';
require_once __ROOT__ . '/../php/class.phpmailer.php';
header('Content-Type: text/html; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$id = $_REQUEST['id'] ?? '';
if (!preg_match('/^[A-Za-z0-9]{1,20}$/', (string)$id)) {
    echo '<div class="textdiv">Invalid request</div>';
    exit;
}

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');

    $stmt = $db->prepare('SELECT questionText, subject, questionCategories, questionID, `time-of-sending`, active, sent FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $question = $res->fetch_assoc();
    $stmt->close();

    if (!$question) {
        echo '<div class="textdiv">Question not found</div>';
        $db->close();
        exit;
    }

    $questionText = (string)$question['questionText'];
    $questionSubject = (string)$question['subject'];
    $categories = (string)$question['questionCategories'];
    $questionIDfromDB = (string)$question['questionID'];
    $questionverified = (string)$question['active'];
    $questionsent = (string)$question['sent'];

    if ($questionverified !== '1') {
        echo '<div class="textdiv">Not verified</div>';
        $db->close();
        exit;
    }
    if ($questionsent === '1') {
        echo '<div class="textdiv">Already sent</div>';
        $db->close();
        exit;
    }

    // compute timezone slots for mapping
    $zonesToCheck = [
        'Pacific/Wake', 'Pacific/Apia', 'Pacific/Honolulu',
        'America/Anchorage', 'America/Los_Angeles', 'America/Chihuahua',
        'America/Chicago', 'America/Bogota', 'America/Caracas',
        'America/Sao_Paulo', 'America/Noronha', 'Atlantic/Azores',
        'Europe/London', 'Europe/Berlin', 'Europe/Istanbul',
        'Europe/Moscow', 'Asia/Tbilisi', 'Asia/Karachi',
        'Asia/Novosibirsk', 'Asia/Bangkok', 'Asia/Hong_Kong',
        'Asia/Seoul', 'Australia/Sydney', 'Asia/Magadan'
    ];

    $slots = [];
    foreach ($zonesToCheck as $tzname) {
        try {
            $dt = new DateTimeImmutable('now', new DateTimeZone($tzname));
            $hour = (int)$dt->format('G');
        } catch (Throwable $e) {
            $hour = (int)gmdate('G');
        }
        if ($hour >= 0 && $hour < 6) $slots[$tzname] = '0-6';
        elseif ($hour >= 6 && $hour < 10) $slots[$tzname] = '6-10';
        elseif ($hour >= 10 && $hour < 12) $slots[$tzname] = '10-12';
        elseif ($hour >= 12 && $hour < 15) $slots[$tzname] = '12-15';
        elseif ($hour >= 15 && $hour < 18) $slots[$tzname] = '15-18';
        elseif ($hour >= 18 && $hour < 20) $slots[$tzname] = '18-20';
        elseif ($hour >= 20 && $hour < 22) $slots[$tzname] = '20-22';
        else $slots[$tzname] = '22-24';
    }

    // build CASE SQL for agenttime
    $case = '';
    foreach ($slots as $tz => $slot) {
        $case .= "WHEN agenttzone = '" . $db->real_escape_string($tz) . "' THEN '%" . $db->real_escape_string($slot) . "%' ";
    }

    // select up to 5 agents randomly who are active, not busy, not blocked and matching their agenttime
    $sql = "SELECT email FROM agents WHERE active='1' AND busy='0' AND blocked='0' AND
            agenttime LIKE CASE WHEN agenttzone='none' THEN '%never%' $case END
            ORDER BY RAND() LIMIT 5";
    $res = $db->query($sql);
    $agents = [];
    while ($row = $res->fetch_assoc()) {
        $agents[] = $row['email'];
    }
    if (count($agents) === 0) {
        echo '<div class="textdiv">No available agents</div>';
        $db->close();
        exit;
    }

    // prepare Etherpad group and pad
    $instance = new EtherpadLiteClient($GLOBALS['etherpadapikey'], $GLOBALS['etherpadapihost'] . '/api');
    $groupID = null;
    $padID = null;
    try {
        $g = $instance->createGroup();
        $groupID = $g->groupID;
        $p = $instance->createGroupPad($groupID, $id, 'This is our Answer:');
        $padID = $p->padID;
    } catch (Throwable $e) {
        error_log('sendquestion Etherpad error: ' . $e->getMessage());
        echo '<div class="textdiv">Etherpad error</div>';
    }

    // write answer_access and answer_start_system
    $timetoanswer = time() + 5400;
    $stmt = $db->prepare('INSERT INTO answer_access (questionID, groupID, padID, timetoanswerSession) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE groupID = VALUES(groupID), padID = VALUES(padID), timetoanswerSession = VALUES(timetoanswerSession)');
    $stmt->bind_param('sssi', $id, $groupID, $padID, $timetoanswer);
    $stmt->execute();
    $stmt->close();

    $stmt = $db->prepare('INSERT INTO answer_start_system (questionID) VALUES (?) ON DUPLICATE KEY UPDATE questionID = VALUES(questionID)');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $stmt->close();

    $stmt = $db->prepare('INSERT INTO question_answer_agents (questionID) VALUES (?) ON DUPLICATE KEY UPDATE questionID = VALUES(questionID)');
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $stmt->close();

    // for each selected agent: create author/session, send mail, update DB
    $timetoanswer = time() + 5400;
    $timetomeet = time() + 1800;
    $timetomeetdisplay = gmdate('D, H:i:s', $timetomeet);

    foreach ($agents as $idx => $agentaddress) {
        $agentcode = 'agent' . ($idx + 1);
        // fetch pcode for agent
        $pstmt = $db->prepare('SELECT pcode FROM agents WHERE email = ? LIMIT 1');
        $pstmt->bind_param('s', $agentaddress);
        $pstmt->execute();
        $pRes = $pstmt->get_result();
        $prow = $pRes->fetch_assoc();
        $pstmt->close();
        $pcodesend = $prow['pcode'] ?? '';

        // create author & session
        try {
            $author = $instance->createAuthor($agentaddress);
            $authorID = $author->authorID;
            $session = $instance->createSession($groupID, $authorID, $timetoanswer);
            $agentsessionID = $session->sessionID;
        } catch (Throwable $e) {
            error_log('sendquestion Etherpad author/session error: ' . $e->getMessage());
            $authorID = '';
            $agentsessionID = '';
        }

        // send email
        $subject = 'Question: ' . strip_tags($questionSubject) . ' -- Please answer quick or forward!';
        $msg = strip_tags($questionText);

        $mail = new PHPMailer();
        $mail->IsSendmail();
    $mail->CharSet = 'UTF-8'; // send all mail as proper UTF-8
        $fromEmail = $GLOBALS['siteemail'] ?? ('no-reply@' . ($_SERVER['SERVER_NAME'] ?? 'localhost'));
        $fromName = $GLOBALS['aphost'] ?? 'Question-Answer System';
        $mail->SetFrom($fromEmail, $fromName);
        $mail->AddReplyTo($fromEmail, $fromName);
        $mail->AddAddress($agentaddress);
        if (!empty($GLOBALS['sentInBCC']) && $GLOBALS['sentInBCC'] === '1' && !empty($GLOBALS['sentInBCCAddress'])) {
            $mail->AddBCC($GLOBALS['sentInBCCAddress']);
        }
        $mail->Subject = $subject;
        $mail->IsHTML(false);

        $body = [];
        $body[] = "You just received a question!";
        $body[] = "";
        $body[] = "It has the subject: " . $questionSubject;
        $body[] = "It is sorted to the following categories: " . $categories;
        $body[] = "";
        $body[] = "The Question is:";
        $body[] = $msg;
        $body[] = "";
        $body[] = "You and the other agents will have 90 minutes to answer this question. Meet in 30 minutes (GMT $timetomeetdisplay).";
        $body[] = "";
        $body[] = "Follow this link to answer the question:";
        $body[] = rtrim($GLOBALS['aphost'] ?? '', '/') . '/answer/index.php?id=' . rawurlencode($questionIDfromDB) . '&agentcode=' . rawurlencode($agentcode) . '&authorID=' . rawurlencode($authorID);
        $body[] = "";
        $body[] = "If you have no time to answer the question, forward it:";
        $body[] = rtrim($GLOBALS['aphost'] ?? '', '/') . '/forward/forward.php?id=' . rawurlencode($questionIDfromDB) . '&agentcode=' . rawurlencode($agentcode) . '&email=' . rawurlencode($agentaddress) . '&authorID=' . rawurlencode($authorID);
        $body[] = "";
        $body[] = "Agent links: pause/reactivate/settings/delete as in original message.";
        $mail->Body = implode(PHP_EOL, $body);

        if (!$mail->Send()) {
            error_log('sendquestion mail error for ' . $agentaddress . ': ' . $mail->ErrorInfo);
            echo "<div class=\"textdiv\">Mailer Error sending to {$agentcode}</div>";
        } else {
            echo "<div class=\"textdiv\">Message sent to {$agentcode}!</div>";
        }

        // Update answer_access: set agentX = authorID and agentXsessionID
        $updateSql = "UPDATE answer_access SET `{$agentcode}` = ?, `{$agentcode}sessionID` = ? WHERE questionID = ?";
        $ust = $db->prepare($updateSql);
        $ust->bind_param('sss', $authorID, $agentsessionID, $id);
        $ust->execute();
        $ust->close();

        // append to question_answer_agents.agents (comma separated)
        $ua = "UPDATE question_answer_agents SET agents = IFNULL(CONCAT(agents, ',' , ?), ?) WHERE questionID = ?";
        $uast = $db->prepare($ua);
        $uast->bind_param('sss', $agentaddress, $agentaddress, $id);
        $uast->execute();
        $uast->close();

        // set agent busy
        $uab = $db->prepare("UPDATE agents SET busy = '1', last_questionID = ? WHERE email = ?");
        $uab->bind_param('ss', $questionIDfromDB, $agentaddress);
        $uab->execute();
        $uab->close();
    }

    // mark question as sent
    $ustq = $db->prepare('UPDATE questions SET sent = 1 WHERE questionID = ?');
    $ustq->bind_param('s', $id);
    $ustq->execute();
    $ustq->close();

    $db->close();
} catch (Throwable $e) {
    error_log('sendquestion error: ' . $e->getMessage());
    echo '<div class="textdiv">Server error</div>';
}
