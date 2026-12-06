<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';

header('Content-Type: text/html; charset=utf-8');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

function safeStr(?string $s): string {
    return trim((string)$s);
}

$emailRaw  = $_REQUEST['email'] ?? '';
$pcodeRaw  = $_REQUEST['pcode'] ?? '';
$deleteRaw = $_REQUEST['delete'] ?? '';

if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) ||
    !is_string($pcodeRaw) || strlen($pcodeRaw) !== 32 ||
    $deleteRaw !== '1') {
    http_response_code(400);
    echo '<div class="textdiv">Invalid request.</div>';
    $db->close();
    exit;
}

$email = mb_strtolower(safeStr($emailRaw));
$pcode = safeStr($pcodeRaw);

try {
    $deleteSql = 'DELETE FROM agents WHERE email = ? AND pcode = ? LIMIT 1';
    $stmt = $db->prepare($deleteSql);
    $stmt->bind_param('ss', $email, $pcode);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($affected >= 1) {
        echo '<div class="textdiv">Account deleted. Thank you.</div>';
    } else {
        echo '<div class="textdiv">No account was deleted. Please verify the link or contact the administrator.</div>';
    }
} catch (Throwable $e) {
    error_log('deleteAccountFromDatabase error: ' . $e->getMessage());
    echo '<div class="textdiv">An internal error occurred. Please try again later.</div>';
}

$db->close();