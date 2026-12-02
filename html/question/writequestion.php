<div class="textdiv" id="writeQuestionIDInfo"><i>Now write your question:</i></div>
<div id="writeQuestionTextarea">
  <div class="textdiv">
    <form id="writeQuestionForm" action="#" method="post">
      <textarea id="content" rows="12" cols="50" name="content">This is my question: </textarea>
    </form>
</div>
    <div class="textdiv">
      <button id="clickPreviewquestion" type="button">Preview</button>
    </div>
</div>
<script type="text/javascript">
$(function(){
  $('#clickPreviewquestion').on('click', function(){
    var question = $("textarea#content").val();
    $.ajax({
      type: "POST",
      url: "savequestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>",
      data: { question: question },
      complete: function () {
        $('#previewQuestion').load('previewquestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>').hide().fadeIn(1000);
        $('#writeQuestionIDInfo').slideUp(1000);
      }
    });
    return false;
  });
});
</script>
