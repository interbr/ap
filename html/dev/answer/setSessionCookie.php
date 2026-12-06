<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/../../../php-dev/answering-system.php';
header('Content-Type: text/plain; charset=utf-8');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('setSessionCookie DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo 'error';
    exit;
}

$questionID  = trim((string)($_REQUEST['id'] ?? ''));
$agentNo     = trim((string)($_REQUEST['agentcode'] ?? ''));
$authorIDGET = trim((string)($_REQUEST['authorID'] ?? ''));

error_log(sprintf('setSessionCookie called: id=%s agentcode=%s authorID=%s', $questionID, $agentNo, $authorIDGET));

// Validate inputs
if ($questionID === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $questionID)) {
    http_response_code(400);
    echo 'invalid:id';
    $db->close();
    exit;
}
if ($agentNo === '' || !preg_match('/^agent[1-5]$/', $agentNo)) {
    http_response_code(400);
    echo 'invalid:agentcode';
    $db->close();
    exit;
}
if ($authorIDGET !== '' && !preg_match('/^[A-Za-z0-9_\-\.:\$@]+$/', $authorIDGET)) {
    http_response_code(400);
    echo 'invalid:authorID';
    $db->close();
    exit;
}

// Dynamic columns (validated agentNo ensures safety)
$sessionColName = $agentNo . 'sessionID';
$agentColName   = $agentNo;

$chk = $db->query("SHOW COLUMNS FROM `answer_access` LIKE '" . $db->real_escape_string($sessionColName) . "'");
if ($chk === false || $chk->num_rows === 0) {
    error_log("setSessionCookie: dynamic column {$sessionColName} not found in answer_access");
    echo 'no-column';
    $db->close();
    exit;
}
$chk->free();

$sessionColQuoted = '`' . $db->real_escape_string($sessionColName) . '`';
$agentColQuoted   = '`' . $db->real_escape_string($agentColName) . '`';

// Fetch sessionID, authorID, expiry, and groupID (single pass, correct binding order)
try {
    $sql = "SELECT {$sessionColQuoted} AS sessionID,
                   {$agentColQuoted}   AS authorID,
                   timetoanswerSession,
                   groupID
            FROM answer_access
            WHERE questionID = ?
            LIMIT 1";
    $stmt = $db->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed: ' . $db->error);
    }
    $stmt->bind_param('s', $questionID);
    $stmt->execute();

    // Correct order of bound results must match SELECT columns above
    $stmt->bind_result($dbSessionID, $dbAuthorID, $dbTimetoanswerSession, $dbGroupID);
    $got = $stmt->fetch();
    $stmt->close();

    if (!$got) {
        error_log('setSessionCookie: no answer_access row for questionID=' . $questionID);
        echo 'notfound';
        $db->close();
        exit;
    }

    $cookieToSet     = (string)($dbSessionID ?? '');
    $storedAuthorID  = (string)($dbAuthorID ?? '');
    $cookieTime      = (int)($dbTimetoanswerSession ?? 0); // expect a UNIX timestamp (seconds)
    $groupID         = (string)($dbGroupID ?? '');
} catch (Throwable $e) {
    error_log('setSessionCookie select error: ' . $e->getMessage());
    echo 'error';
    $db->close();
    exit;
}

// If there's no session stored, and we have author + group + future expiry, create one via Etherpad
if ($cookieToSet === '' && $storedAuthorID !== '' && $groupID !== '' && $cookieTime > time()) {
    try {
        $instance = new EtherpadLiteClient($GLOBALS['etherpadapikey'], rtrim($GLOBALS['etherpadapihost'], '/') . '/api');
        $sessionData = $instance->createSession($groupID, $storedAuthorID, $cookieTime);
        if (isset($sessionData->sessionID) && is_string($sessionData->sessionID)) {
            $cookieToSet = $sessionData->sessionID;
            // persist the session ID
            $u = "UPDATE answer_access SET {$sessionColQuoted} = ? WHERE questionID = ?";
            $ust = $db->prepare($u);
            if ($ust !== false) {
                $ust->bind_param('ss', $cookieToSet, $questionID);
                $ust->execute();
                $ust->close();
            } else {
                error_log('setSessionCookie: failed to prepare update statement: ' . $db->error);
            }
            error_log("setSessionCookie: created session for {$agentNo} question={$questionID} group={$groupID} author={$storedAuthorID}");
        } else {
            error_log('setSessionCookie: createSession returned unexpected data for question=' . $questionID);
        }
    } catch (Throwable $e) {
        error_log('setSessionCookie: createSession error: ' . $e->getMessage());
    }
}

// Finally set the cookie if available and not expired
if ($cookieToSet !== '' && $cookieTime > time()) {
    $cookieDomain = $GLOBALS['etherpadcookiehost'] ?? '';
    if ($cookieDomain !== '' && $cookieDomain[0] !== '.') {
        $cookieDomain = '.' . $cookieDomain; // share with subdomains
    }

    $secure = (stripos($GLOBALS['etherpadapihost'] ?? '', 'https://') === 0);
    $cookieOptions = [
        'expires'  => $cookieTime,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => false,
        'samesite' => 'None'
    ];
    if ($cookieDomain !== '') {
        $cookieOptions['domain'] = $cookieDomain;
    }

    $ok = setcookie('sessionID', $cookieToSet, $cookieOptions);
    if ($ok) {
        error_log("setSessionCookie: set cookie for {$agentNo} (question={$questionID}) domain=" . ($cookieDomain ?: '[none]') . " secure=" . ($secure ? '1' : '0'));
        echo 'ok';
    } else {
        error_log("setSessionCookie: setcookie() returned false for {$agentNo} question={$questionID}");
        echo 'error';
    }
} else {
    error_log("setSessionCookie: no cookie available for {$agentNo} question={$questionID} (cookieToSet empty or expired)");
    echo 'no-cookie';
}

$db->close();
