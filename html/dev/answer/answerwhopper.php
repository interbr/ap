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
    error_log('answerwhopper DB connection error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$questionid = (string)($_REQUEST['id'] ?? '');
$agentcode = (string)($_REQUEST['agentcode'] ?? '');

// allow alphanumeric + _ and -
if ($questionid === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $questionid)) {
    echo '<div>Invalid request</div>';
    $db->close();
    exit;
}

// restrict agentcode to agent1..agent5
if (!preg_match('/^agent[1-5]$/', $agentcode)) {
    echo '<div>Invalid request</div>';
    $db->close();
    exit;
}

try {
    $stmt = $db->prepare('SELECT agent1, agent2, agent3, agent4, agent5, answered FROM answer_whopper WHERE questionID = ? LIMIT 1');
    if ($stmt === false) {
        throw new RuntimeException('Prepare failed: ' . $db->error);
    }
    $stmt->bind_param('s', $questionid);
    $stmt->execute();
    $stmt->bind_result($a1, $a2, $a3, $a4, $a5, $answered);
    $fetched = $stmt->fetch();
    $stmt->close();

    if (!$fetched) {
        echo '<div>No data</div>';
        $db->close();
        exit;
    }

    $agents = [
        'agent1' => (int)($a1 ?? 0),
        'agent2' => (int)($a2 ?? 0),
        'agent3' => (int)($a3 ?? 0),
        'agent4' => (int)($a4 ?? 0),
        'agent5' => (int)($a5 ?? 0),
    ];

    $currentAgentStatus = (int)($agents[$agentcode] ?? 0);
    $answered = (int)($answered ?? 0);
    $satisfaction = array_sum($agents);

    $agentTexts = [];
    foreach ($agents as $k => $v) {
        $agentTexts[$k] = $v === 1 ? '<span style="color:#00ff00">Satisfied!</span>' : '<span style="color:#ff0000">Not Satisfied.</span>';
    }
} catch (Throwable $e) {
    error_log('answerwhopper query error: ' . $e->getMessage() . ' | id=' . $questionid);
    echo '<div>Error</div>';
    $db->close();
    exit;
}
$db->close();
?>
<div class="textdiv">
<center>
<table>
<?php for ($i=1;$i<=5;$i++):
    $code = 'agent' . $i;
?>
<tr>
  <td><?php echo htmlspecialchars("Agent{$i} =", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
  <td><?php echo $agentTexts[$code]; ?></td>
  <td><?php echo $agentcode === $code ? ' You!' : ''; ?></td>
</tr>
<?php endfor; ?>
</table>
</center><br />
<?php if ($currentAgentStatus !== 1): ?>
  <div id="satisfiedAnswerButton"><button id="clickSatisfiedAnswer_<?php echo htmlspecialchars($agentcode,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>"><?php echo htmlspecialchars($agentcode,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>: Satisfied?</button><br /></div><br />
<?php else: ?>
  <div id="cancelSatisfiedAnswerButton"><button id="clickCancelSatisfiedAnswer_<?php echo htmlspecialchars($agentcode,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>">Mark "Not satisfied"?</button><br /></div><br />
<?php endif; ?>
<?php if ($satisfaction >= 3): ?>
  You are satisfied!<br /><br /><div id="previewAnswerButton"><button id="clickPreviewAnswer"><?php echo htmlspecialchars($agentcode,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); ?>: Stop answering. Preview.</button><br /></div>
<?php else: ?>
  Not satisfied yet ...
<?php endif; ?><br /><br />
<i>When at least 3 of 5 agents have marked "satisfied",<br />the answer can be saved.<br />You will hear a sound when the answer is saved</i>
</div>
<script type="text/javascript">
(function(){
    $('#clickSatisfiedAnswer_<?php echo rawurlencode($agentcode); ?>').on('click', function(){
        $.ajax({ type: 'POST', url: 'satisfiedAnswerToDatabaseWait.php', data: { id: '<?php echo rawurlencode($questionid); ?>', agentcode: '<?php echo rawurlencode($agentcode); ?>' } });
        return false;
    });
    $('#clickCancelSatisfiedAnswer_<?php echo rawurlencode($agentcode); ?>').on('click', function(){
        $.ajax({ type: 'POST', url: 'cancelSatisfiedAnswerToDatabaseWait.php', data: { id: '<?php echo rawurlencode($questionid); ?>', agentcode: '<?php echo rawurlencode($agentcode); ?>' } });
        return false;
    });
    $('#clickPreviewAnswer').on('click', function(){
        $.ajax({
            type: 'POST',
            url: 'savedAnswerProtect.php',
            data: { id: '<?php echo rawurlencode($questionid); ?>' },
            complete: function(){
                try { playbell(); } catch (e) {}
                $('#answerdiv').load('savedanswerpreview.php?id=<?php echo rawurlencode($questionid); ?>&pad=<?php echo rawurlencode($_REQUEST['pad'] ?? ''); ?>').fadeIn(1000);
            }
        });
        return false;
    });
    <?php if ($answered === 1): ?>
        try { playbell(); } catch (e) {}
        $(document).ready(function(){ $('#answerdiv').load('savedanswerpreview.php?id=<?php echo rawurlencode($questionid); ?>&pad=<?php echo rawurlencode($_REQUEST['pad'] ?? ''); ?>').fadeIn(1000); });
    <?php endif; ?>
})();
</script>
