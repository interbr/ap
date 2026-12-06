<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/answering-system.php';
require_once __ROOT__ . '/../../../php-dev/configuration.php';
header('Content-Type: text/html; charset=utf-8');
$pad = $_REQUEST['pad'] ?? '';
if ($pad === '') {
    echo '<div class="textdiv">Invalid pad</div>';
    exit;
}
$instance = new EtherpadLiteClient($GLOBALS['etherpadapikey'], $GLOBALS['etherpadapihost'] . '/api');
try {
    $padContents = $instance->getHTML($pad);
    $answerPreview = strip_tags($padContents->html, '<p><br>');
    echo '<div class="textdiv">The Answer is as follows:<br /><br /><div style="text-align:left">' . $answerPreview . '</div></div>';
} catch (Throwable $e) {
    error_log('savedanswerpreviewTeam Etherpad error: ' . $e->getMessage());
    echo '<div class="textdiv">Etherpad-Error (getText Failed)</div>';
}
?>
<div class="textdiv" id="sendAnswer"></div>
<div id="answerSentResult"></div>
<script type="text/javascript">
function update(){
    $.ajax({
        cache:false,
        type:'GET',
        url:'answerSentTeam.php?id=<?php echo rawurlencode($_REQUEST['id'] ?? ''); ?>&pad=<?php echo rawurlencode($_REQUEST['pad'] ?? ''); ?>',
        timeout:2000,
        success:function(data){ $("#sendAnswer").html(data); window.setTimeout(update,4000); },
        error:function(){ $("#sendAnswer").html('Timeout contacting server..'); window.setTimeout(update,8000); }
    });
}
$(document).ready(function(){ update(); });
</script>
