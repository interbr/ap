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
    error_log('startAnswerAll DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$id = (string)($_REQUEST['id'] ?? '');
// Accept alphanumeric question IDs (letters, digits, underscore, dash)
if (!preg_match('/^[A-Za-z0-9_\-]+$/', $id)) {
    http_response_code(400);
    echo 'Invalid request';
    $db->close();
    exit;
}

try {
    // Bind as string because questionID is alphanumeric
    $stmt = $db->prepare('UPDATE answer_start_system SET ready = 1 WHERE questionID = ?');
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed: ' . $db->error);
    }
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $stmt->close();
    echo 'ok';
} catch (Throwable $e) {
    error_log('startAnswerAll error: ' . $e->getMessage());
    echo 'error';
}
$db->close();
