<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
header('Content-Type: text/plain; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('satisfiedAnswerToDatabaseWait DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$questionid = (string)($_REQUEST['id'] ?? '');
$agentcode = (string)($_REQUEST['agentcode'] ?? '');

// Accept alphanumeric question IDs
if ($questionid === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $questionid)) {
    http_response_code(400);
    echo 'Invalid request';
    $db->close();
    exit;
}

// restrict agentcode to agent1..agent5
if (!preg_match('/^agent[1-5]$/', $agentcode)) {
    http_response_code(400);
    echo 'Invalid request';
    $db->close();
    exit;
}

$col = '`' . $db->real_escape_string($agentcode) . '`';
$sql = "INSERT INTO answer_whopper (questionID, {$col}) VALUES (?, 1) ON DUPLICATE KEY UPDATE {$col} = VALUES({$col})";

try {
    $stmt = $db->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed: ' . $db->error);
    }
    $stmt->bind_param('s', $questionid);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    error_log('satisfiedAnswerToDatabaseWait query error: ' . $e->getMessage() . ' | id=' . $questionid);
}
$db->close();
