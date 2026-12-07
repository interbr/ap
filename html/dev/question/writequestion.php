<?php
/* never let the browser cache this page: the pull-lever and attachment
 * logic is inline and must always match the server code */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
header('Pragma: no-cache');
?>
<div class="textdiv" id="writeQuestionIDInfo"><i>Now write your question:</i></div>
<div id="writeQuestionTextarea">
  <div class="textdiv">
    <form id="writeQuestionForm" action="#" method="post">
      <textarea id="content" rows="12" cols="50" name="content">This is my question: </textarea>
    </form>
</div>
    <div class="textdiv">
      <button id="clickPreviewquestion" type="button">Preview</button>
      <button id="clickCategorizeAbove" type="button" style="display:none" title="Open the preview with the category form">Categorize Question</button>
    </div>
    <?php $ATT_CTX = 'write'; $ATT_BASE = ''; require __DIR__ . '/attachmentarea.php'; ?>
    <div class="textdiv" id="writeQuestionPreviewBelow">
      <button id="clickPreviewquestionBelow" type="button">Preview</button>
      <button id="clickCategorizeBelow" type="button" style="display:none" title="Open the preview with the category form">Categorize Question</button>
    </div>
</div>
