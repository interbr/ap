<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/answering-system.php';
require_once __ROOT__ . '/../../../php-dev/configuration.php';
header('Content-Type: text/plain; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('savedAnswerProtect DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$questionid = (string)($_REQUEST['id'] ?? '');

if ($questionid === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $questionid)) {
    http_response_code(400);
    echo 'Invalid request';
    $db->close();
    exit;
}

$padToClose = null;
try {
    $sql = 'SELECT padID FROM answer_access WHERE questionID = ? LIMIT 1';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('s', $questionid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    if ($row) {
        $padToClose = (string)$row['padID'];
    }

    $u1 = 'UPDATE answer_access SET padPassword = ? WHERE questionID = ?';
    $ust = $db->prepare($u1);
    $password = '88888888';
    $ust->bind_param('ss', $password, $questionid);
    $ust->execute();
    $ust->close();

    $u2 = 'UPDATE answer_whopper SET answered = 1 WHERE questionID = ?';
    $ust2 = $db->prepare($u2);
    $ust2->bind_param('s', $questionid);
    $ust2->execute();
    $ust2->close();
} catch (Throwable $e) {
    error_log('savedAnswerProtect DB error: ' . $e->getMessage());
}
$db->close();

if ($padToClose !== null) {
    try {
        $instance = new EtherpadLiteClient($GLOBALS['etherpadapikey'], $GLOBALS['etherpadapihost'] . '/api');
        $instance->setPassword($padToClose, '88888888');
    } catch (Throwable $e) {
        error_log('Etherpad setPassword error: ' . $e->getMessage());
    }
}
