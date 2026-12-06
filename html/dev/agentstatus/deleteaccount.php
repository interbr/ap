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

$emailRaw  = $_GET['email'] ?? '';
$pcodeRaw  = $_GET['pcode'] ?? '';
$deleteRaw = $_GET['delete'] ?? '';

// Basic validation
if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) ||
    !is_string($pcodeRaw) || strlen($pcodeRaw) !== 32 ||
    !in_array($deleteRaw, ['0', '1', ''], true)) {
    $invalid = true;
} else {
    $email = mb_strtolower(trim($emailRaw));
    $pcode = $pcodeRaw;
    $deletewanted = $deleteRaw;
    $invalid = false;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <link rel="stylesheet" href="../css/styles.css">
    <script src="../js/jquery-1.10.1.min.js" defer></script>
</head>
<body>
<span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
    <div class="textdiv">
<?php
if ($invalid) {
    echo '<div>Error Occurred. Please recheck the link.</div>';
    $db->close();
    echo '</div></div></body></html>';
    exit;
}

try {
    $selectSql = 'SELECT 1 FROM agents WHERE email = ? AND pcode = ? LIMIT 1';
    $stmt = $db->prepare($selectSql);
    $stmt->bind_param('ss', $email, $pcode);
    $stmt->execute();
    $result = $stmt->get_result();
    $found = (bool)$result->fetch_assoc();
    $stmt->close();

    if ($found) {
        // Show confirmation UI
        echo 'Do you really want to delete your account? If so please click:<br /><br />';
        echo '<button id="clickDeleteAccount">Delete Account</button><br /><br />';
        echo 'You may also pause your account, only. To do this click the following:<br /><br />';
        echo '<a href="../agentstatus/changeactive.php?email=' . rawurlencode($email) . '&pcode=' . rawurlencode($pcode) . '&status=0"><button>Pause your account</button></a>';
    } else {
        echo 'Oops! Your account could not be found. Please recheck the link or contact the system administrator.';
    }
} catch (Throwable $e) {
    error_log('deleteaccount error: ' . $e->getMessage());
    echo 'An error occurred. Please try again later.';
}

$db->close();
?>
    </div>
</div>

<script type="text/javascript">
document.addEventListener('DOMContentLoaded', function () {
    $('#clickDeleteAccount').on('click', function (e) {
        e.preventDefault();
        $.ajax({
            method: 'POST',
            url: 'deleteAccountFromDatabase.php',
            data: {
                email: '<?php echo rawurlencode($email); ?>',
                pcode: '<?php echo rawurlencode($pcode); ?>',
                delete: '1'
            },
            success: function () {
                // reload to show result (or user could be redirected)
                location.reload();
            },
            error: function () {
                alert('An error occurred while deleting the account. Please try again.');
            }
        });
    });
});
</script>
</body>
</html>
