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
    error_log('readyToDatabase DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$questionid = trim((string)($_REQUEST['id'] ?? ''));
$agentcode  = trim((string)($_REQUEST['agentcode'] ?? ''));
$valueRaw   = trim((string)($_REQUEST['value'] ?? '1'));

// Validate inputs
if (!preg_match('/^[A-Za-z0-9_\-]+$/', $questionid) || !preg_match('/^[A-Za-z0-9_]+$/', $agentcode)) {
    http_response_code(400);
    echo 'Invalid request';
    $db->close();
    exit;
}

// Validate value (only allow 0 or 1)
if ($valueRaw !== '0' && $valueRaw !== '1') {
    http_response_code(400);
    echo 'Invalid value';
    $db->close();
    exit;
}
$value = (int)$valueRaw;

// Ensure the dynamic column exists in answer_start_system
$colName = $db->real_escape_string($agentcode);
$check = $db->query("SHOW COLUMNS FROM `answer_start_system` LIKE '{$colName}'");
if ($check === false || $check->num_rows === 0) {
    error_log("readyToDatabase: dynamic column {$agentcode} not found in answer_start_system");
    echo 'Invalid agent column';
    $db->close();
    exit;
}

// Build safe column reference
$col = '`' . $agentcode . '`';

$sql = "INSERT INTO answer_start_system (questionID, {$col}) 
        VALUES (?, ?) 
        ON DUPLICATE KEY UPDATE {$col} = VALUES({$col})";

try {
    $stmt = $db->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('Failed to prepare statement: ' . $db->error);
    }
    // questionid is string, value is integer
    $stmt->bind_param('si', $questionid, $value);
    $stmt->execute();
    if ($stmt->errno) {
        throw new RuntimeException('Query failed: ' . $stmt->error);
    }
    $stmt->close();
    echo 'OK';
} catch (Throwable $e) {
    error_log('readyToDatabase query error: ' . $e->getMessage());
    echo 'Error';
}

$db->close();
