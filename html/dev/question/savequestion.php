<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
session_start();
$questionID = $_SESSION['questionID'] ?? '';
$questionRaw = $_POST['question'] ?? '';
if ($questionID === '') {
    http_response_code(400);
    echo 'No question ID';
    exit;
}
$content = trim((string)$questionRaw);
if ($content === '') {
    http_response_code(400);
    echo 'Empty question';
    exit;
}
$content = nl2br(strip_tags($content, '<p><br>'));
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
    $sql = 'INSERT INTO questions (questionID, questionText) VALUES (?, ?) ON DUPLICATE KEY UPDATE questionText = VALUES(questionText)';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('ss', $questionID, $content);
    $stmt->execute();
    $stmt->close();
    $db->close();
    echo 'ok';
} catch (Throwable $e) {
    error_log('savequestion error: ' . $e->getMessage());
    echo 'error';
}
