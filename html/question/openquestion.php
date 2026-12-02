<?php
session_start();
if (isset($_GET['id'])) {
    $_SESSION['questionID'] = $_GET['id'];
}
?>
<div class="textdiv"><i>Your Question will have the ID: </i><?php echo htmlspecialchars($_GET['id'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
<div class="textdiv"><button id="clickWritequestion">Write Question</button></div>
<script type="text/javascript">
$(function(){
  $('#clickWritequestion').on('click', function(){
    $('#openQuestion').slideUp('slow');
    $('#writeQuestion').load('writequestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>').hide().fadeIn(1000);
    return false;
  });
});
</script>
