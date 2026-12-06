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

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$emailRaw = $_GET['email'] ?? '';
$pcodeRaw = $_GET['pcode'] ?? '';
$statusRaw = $_GET['status'] ?? '';

// Validate inputs
if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL)) {
    $error = 'Invalid email address.';
} elseif (!is_string($pcodeRaw) || strlen($pcodeRaw) !== 32) {
    $error = 'Invalid activation code.';
} elseif (!in_array($statusRaw, ['0', '1'], true)) {
    $error = 'Invalid status.';
} else {
    $email = mb_strtolower(trim($emailRaw));
    $pcode = $pcodeRaw;
    $activestatuswanted = (int)$statusRaw;
    $error = null;
}

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Platform for people to write to and get questions answered by other people.">
    <link rel="stylesheet" href="../css/styles.css">
</head>
<body>
<span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
    <div class="textdiv">
<?php

if (!empty($error)) {
    echo '<div>' . h($error) . '</div>';
    $db->close();
    echo '</div></div></body></html>';
    exit;
}

try {
    // Fetch current active status
    $selectSql = 'SELECT active FROM agents WHERE email = ? AND pcode = ? LIMIT 1';
    $stmt = $db->prepare($selectSql);
    $stmt->bind_param('ss', $email, $pcode);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();

    if (!$row) {
        echo 'Oops! Your status could not be changed. Please recheck the link or contact the system administrator.';
        $db->close();
        echo '</div></div></body></html>';
        exit;
    }

    $currentActive = (int)$row['active'];

    if ($currentActive === $activestatuswanted) {
        echo 'You are already ' . ($activestatuswanted === 1 ? 'active' : 'paused') . '.';
    } else {
        $updateSql = 'UPDATE agents SET active = ? WHERE email = ? AND pcode = ? LIMIT 1';
        $ustmt = $db->prepare($updateSql);
        $ustmt->bind_param('iss', $activestatuswanted, $email, $pcode);
        $ustmt->execute();
        $affected = $ustmt->affected_rows;
        $ustmt->close();

        if ($affected >= 1) {
            echo 'You are now ' . ($activestatuswanted === 1 ? 'active' : 'paused') . '.';
        } else {
            // No row updated — possible concurrent change or identical data
            echo 'No changes were made. (Did you already set this status?)';
        }
    }
} catch (Throwable $e) {
    error_log('changeactive error: ' . $e->getMessage());
    echo 'An error occurred while updating your status. Please try again later.';
}

$db->close();
?>
    </div>
</div>
</body>
</html>
