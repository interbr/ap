<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
header('Content-Type: text/plain; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$subject = trim((string)($_POST['subject'] ?? ''));
$questionid = trim((string)($_POST['question-id'] ?? ''));
$questionemail = trim((string)($_POST['questionaddress'] ?? ''));
$categoriesRaw = $_POST['questionCategories'] ?? [];

if ($subject === '' || $questionid === '' || $questionemail === '') {
    http_response_code(400);
    echo 'Invalid input';
    exit;
}
if (!filter_var($questionemail, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo 'Invalid email';
    exit;
}
if (!preg_match('/^[A-Za-z0-9]{1,20}$/', $questionid)) {
    http_response_code(400);
    echo 'Invalid id';
    exit;
}
$allowed = [];
foreach ((array)$categoriesRaw as $c) {
    $c = trim((string)$c);
    if ($c !== '') $allowed[] = $c;
}
$allowed = array_slice(array_values(array_unique($allowed)), 0, 3);
$categories = implode(',', $allowed);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
    $sql = 'INSERT INTO questions (subject, questionCategories, questionID, email) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE subject = VALUES(subject), questionCategories = VALUES(questionCategories), email = VALUES(email)';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('ssss', $subject, $categories, $questionid, $questionemail);
    $stmt->execute();
    $stmt->close();
    $db->close();
    echo 'ok';
} catch (Throwable $e) {
    error_log('categorizeQuestionToDatabase error: ' . $e->getMessage());
    echo 'error';
}
