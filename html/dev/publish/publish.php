<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';

header('Content-Type: text/html; charset=utf-8');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli(
        $GLOBALS['dbHost'],
        $GLOBALS['dbUser'],
        $GLOBALS['dbpw'],
        $GLOBALS['db']
    );
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('publish.php DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$emailRaw = $_GET['email'] ?? '';
$questionIDRaw = $_GET['id'] ?? '';

// Validate email and question ID (alphanumeric, length 12)
if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9]{12}$/', $questionIDRaw)) {
    http_response_code(400);
    echo '<!doctype html><html><head><meta charset="utf-8"><title>' . h($GLOBALS['sitetitle'] ?? '') . '</title></head><body>';
    echo '<div class="page"><div class="textdiv">Invalid request. Please recheck the link.</div></div>';
    echo '</body></html>';
    $db->close();
    exit;
}

$email = mb_strtolower(trim($emailRaw));
$questionID = $questionIDRaw;

$found = false;
try {
    $sql = 'SELECT 1 FROM questions WHERE email = ? AND questionID = ? LIMIT 1';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('ss', $email, $questionID);
    $stmt->execute();
    $res = $stmt->get_result();
    $found = (bool)$res->fetch_assoc();
    $stmt->close();
} catch (Throwable $e) {
    error_log('publish.php select error: ' . $e->getMessage());
    echo '<!doctype html><html><head><meta charset="utf-8"><title>' . h($GLOBALS['sitetitle'] ?? '') . '</title></head><body>';
    echo '<div class="page"><div class="textdiv">Server error. Please try again later.</div></div>';
    echo '</body></html>';
    $db->close();
    exit;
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
<?php
if ($found) {
    try {
        $update = 'UPDATE questions SET publish = 1 WHERE questionID = ? LIMIT 1';
        $ust = $db->prepare($update);
        $ust->bind_param('s', $questionID);
        $ust->execute();
        $affected = $ust->affected_rows;
        $ust->close();

        if ($affected >= 1) {
            echo '<div class="textdiv"><i>Your question is now allowed to be published.</i></div>';
        } else {
            // This is unlikely, but handle gracefully
            echo '<div class="textdiv">Publishing could not be completed. Please contact the system administrator.</div>';
        }
    } catch (Throwable $e) {
        error_log('publish.php update error: ' . $e->getMessage());
        echo '<div class="textdiv">An error occurred while publishing. Please try again later.</div>';
    }
} else {
    echo '<div class="textdiv">Oops! Publishing could not be allowed for your question. Please recheck the link or contact the system administrator.</div>';
}

$db->close();
?>
</div>
</body>
</html>
