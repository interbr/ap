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
    error_log('agentOnline DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}
$id        = trim($_REQUEST['id'] ?? '');
$agentcode = trim($_REQUEST['agentcode'] ?? '');
$authorID  = trim($_REQUEST['authorID'] ?? '');
$groupID   = trim($_REQUEST['groupID'] ?? '');

// Allow alphanumeric IDs (letters, digits, underscore, dash)
if (!preg_match('/^[A-Za-z0-9_\-]+$/', $id) || !preg_match('/^[A-Za-z0-9_]+$/', $agentcode)) {
    echo 'Invalid request';
    exit;
}

$qid = (string)$id; // treat as string
try {
    $sql = 'SELECT * FROM answer_start_system WHERE questionID = ? LIMIT 1';
    $stmt = $db->prepare($sql);
    // questionID is an alphanumeric string, bind as string ('s')
    $stmt->bind_param('s', $qid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    if (!$row) {
        echo '<div>No data</div>';
        $db->close();
        exit;
    }
    $agents = [];
    for ($i = 1; $i <= 5; $i++) {
        $agents["agent{$i}"] = (int)($row["agent{$i}"] ?? 0);
    }
    $currentAgentOnline = (int)($row[$agentcode] ?? 0);
    $ready = (int)($row['ready'] ?? 0);
    $onlinetotal = array_sum($agents);
    $agentTexts = [];
    foreach ($agents as $k => $v) {
        $agentTexts[$k] = $v === 1 ? '<span style="color:#00ff00">Ready!</span>' : 'Offline?';
    }
} catch (Throwable $e) {
    error_log('agentOnline query error: ' . $e->getMessage());
    echo '<div>Error</div>';
    $db->close();
    exit;
}
$db->close();
?>
<div>
<center>
<table>
<?php for ($i=1;$i<=5;$i++):
    $code = "agent{$i}";
?>
<tr>
  <td><?php echo htmlspecialchars("Agent{$i} is", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
  <td><?php echo $agentTexts[$code]; ?></td>
  <td><?php echo $agentcode === $code ? 'You!' : ''; ?></td>
  <td>
    <?php if ($agentcode === $code): ?>
        <?php if ($agents[$code] !== 1): ?>
            <button id="clickReady_<?php echo htmlspecialchars($agentcode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Mark yourself ready!</button>
        <?php else: ?>
            <button id="clickNotReady_<?php echo htmlspecialchars($agentcode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">Mark not ready</button>
        <?php endif; ?>
    <?php endif; ?>
  </td>
</tr>
<?php endfor; ?>
</table>
</center>
<br />
<?php if ($onlinetotal >= 3): ?>
  You are ready!<br /><br /><div id="readyAnswerButton"><button id="clickStartAnswer">Start answering.</button><br /></div>
<?php else: ?>
  Not ready yet ...
<?php endif; ?><br /><br />
<i>When at least 3 of 5 agents are marked ready, the answer can begin.<br />You will hear a sound when the answer begins</i>
</div>
<script type="text/javascript">
(function(){
    function raw(u){ return encodeURI(u); }

    // Mark ready (value=1)
    $("#clickReady_<?php echo rawurlencode($agentcode); ?>").on('click', function(){
        $.ajax({
            type: "POST",
            url: "readyToDatabase.php",
            data: { id: "<?php echo rawurlencode($id); ?>", agentcode: "<?php echo rawurlencode($agentcode); ?>", value: "1" }
        });
        return false;
    });

    // Mark not ready (value=0)
    $("#clickNotReady_<?php echo rawurlencode($agentcode); ?>").on('click', function(){
        $.ajax({
            type: "POST",
            url: "readyToDatabase.php",
            data: { id: "<?php echo rawurlencode($id); ?>", agentcode: "<?php echo rawurlencode($agentcode); ?>", value: "0" }
        });
        return false;
    });

    $("#clickStartAnswer").on('click', function(){
        $.ajax({
            type: "POST",
            url: "setSessionCookie.php?id=<?php echo rawurlencode($id); ?>&agentcode=<?php echo rawurlencode($agentcode); ?>&authorID=<?php echo rawurlencode($authorID); ?>&groupID=<?php echo rawurlencode($groupID); ?>",
            success: function(){
                $.ajax({
                    type: 'POST',
                    url: "startAnswerAll.php?id=<?php echo rawurlencode($id); ?>",
                    complete: function(){
                        try { playbell(); } catch (e) { console && console.warn && console.warn('playbell failed', e); }
                        if (typeof window.stopAgentOnline === 'function') window.stopAgentOnline();
                        $('#answerdiv').load('../answer/answer.php?id=<?php echo rawurlencode($id); ?>&agentcode=<?php echo rawurlencode($agentcode); ?>&authorID=<?php echo rawurlencode($authorID); ?>').fadeIn(1000);
                    }
                });
            }
        });
        return false;
    });
    <?php if ($ready === 1): ?>
    $(document).ready(function(){ 
        try { playbell(); } catch (e) { console && console.warn && console.warn('playbell failed', e); }
        if (typeof window.stopAgentOnline === 'function') window.stopAgentOnline();
        $('#answerdiv').load('../answer/answer.php?id=<?php echo rawurlencode($id); ?>&agentcode=<?php echo rawurlencode($agentcode); ?>&authorID=<?php echo rawurlencode($authorID); ?>').fadeIn(1000); 
    });
    <?php endif; ?>
})();
</script>
