<?php
declare(strict_types=1);

define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../../php-dev/configuration.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('verify.php DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

$email = $_GET['email'] ?? '';
$key   = $_GET['key'] ?? '';
$questionID = $_GET['id'] ?? '';

$validEmail = filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_strtolower($email) : '';
$validKey   = is_string($key) && strlen($key) === 32 ? $key : '';
$validQid   = is_string($questionID) ? trim($questionID) : '';

$activated = false;

if ($validEmail !== '' && $validKey !== '') {
    try {
        // Check verify row exists
        $chk = $db->prepare('SELECT 1 FROM question_verify WHERE email = ? AND activationkey = ? LIMIT 1');
        if ($chk === false) {
            throw new RuntimeException('Prepare failed');
        }
        $chk->bind_param('ss', $validEmail, $validKey);
        $chk->execute();
        $chk->store_result();
        $found = $chk->num_rows > 0;
        $chk->free_result();
        $chk->close();

        if ($found) {
            // Activate the question (mark questions.active = 1)
            if ($validQid !== '') {
                $ust = $db->prepare('UPDATE questions SET active = 1 WHERE questionID = ? LIMIT 1');
                if ($ust !== false) {
                    $ust->bind_param('s', $validQid);
                    $ust->execute();
                    $affected = $ust->affected_rows;
                    $ust->close();
                    if ($affected >= 1) {
                        $activated = true;
                    } else {
                        // Could be already active; still consider activated for UX
                        $activated = true;
                    }
                }
            } else {
                // No question ID supplied — still report success of activation-check, but cannot update question row
                $activated = true;
            }

            // Optional: remove verification row so link cannot be reused
            try {
                $del = $db->prepare('DELETE FROM question_verify WHERE email = ? AND activationkey = ?');
                if ($del !== false) {
                    $del->bind_param('ss', $validEmail, $validKey);
                    $del->execute();
                    $del->close();
                }
            } catch (Throwable $ignore) {
                // non-fatal
            }
        }
    } catch (Throwable $e) {
        error_log('verify.php error: ' . $e->getMessage());
        // fall through to output
    }
}

$db->close();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="description" content="Question verification">
    <link rel="stylesheet" href="../../css/styles.css">
</head>
<body>
<span class="aptitle"><a href="../../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
    <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>

    <?php if ($activated && $validQid !== ''): ?>
        <div class="textdiv"><i>Your question is active now. You may</i></div>
        <div class="textdiv">
            <a href="../../question/verifiedquestion.php?id=<?php echo rawurlencode($validQid); ?>">
                <button>Send your question</button>
            </a>
        </div>
        <div class="textdiv"><i>on the next page ..</i></div>
    <?php elseif ($activated): ?>
        <div class="textdiv">Verification succeeded, but no question ID was provided.</div>
    <?php else: ?>
        <div class="textdiv">Oops! Your question could not be activated. Please recheck the link or contact the system administrator.</div>
    <?php endif; ?>

</div>
</body>
</html>