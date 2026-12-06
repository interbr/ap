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
    error_log('savedInitialAnswerToDatabaseWait DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo 'error';
    exit;
}

$questionid = (string)($_REQUEST['id'] ?? '');

/*
 Accept alphanumeric IDs and a couple safe separators (hyphen, underscore).
 Adjust regex if your question IDs allow other characters.
*/
if ($questionid === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $questionid)) {
    http_response_code(400);
    echo 'invalid';
    $db->close();
    exit;
}

try {
    $sql = "INSERT INTO answer_whopper (questionID) VALUES (?) ON DUPLICATE KEY UPDATE questionID = VALUES(questionID)";
    $stmt = $db->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed: ' . $db->error);
    }

    // Bind as string (question IDs are alphanumeric).
    $stmt->bind_param('s', $questionid);
    $stmt->execute();
    $stmt->close();

    // Success - let the client continue loading the pad
    http_response_code(200);
    echo 'ok';
} catch (Throwable $e) {
    error_log('savedInitialAnswerToDatabaseWait query error: ' . $e->getMessage() . ' | questionid=' . $questionid);
    http_response_code(500);
    echo 'error';
} finally {
    $db->close();
}
