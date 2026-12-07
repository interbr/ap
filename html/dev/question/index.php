<?php
declare(strict_types=1);
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/question.php';
require_once __ROOT__ . '/../../../php-dev/configuration.php';
require_once __ROOT__ . '/../../../php-dev/agenttime.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
} catch (Throwable $e) {
    error_log('question/index DB connection error: ' . $e->getMessage());
    http_response_code(500);
    echo '<div class="textdiv">Server error. Please try again later.</div>';
    exit;
}

// How many agents are available right now? The 7-day weekly timetable
// (agents.agenttime) is examined day-aware against each agent's own
// timezone; legacy slot lists and 'never' keep their old meaning
// (see php/agenttime.php).
$activeNumber = 0;
try {
    $res = $db->query("SELECT agenttzone, agenttime FROM agents WHERE active='1' AND busy='0'");
    while ($row = $res->fetch_assoc()) {
        if (agentAvailableNow((string)$row['agenttime'], (string)$row['agenttzone'])) {
            $activeNumber++;
        }
    }
    $res->free();
} catch (Throwable $e) {
    error_log('question/index active agent count error: ' . $e->getMessage());
    $activeNumber = 0;
}

$db->close();

function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script src="../js/viewport.js"></script>
<title><?php echo h($GLOBALS['sitetitle'] ?? ''); ?></title>
<meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
<meta name="description" content="Platform for people to write to and get questions answered by other people.">
<link rel="stylesheet" href="../css/styles.css">
<script src="//ajax.googleapis.com/ajax/libs/jquery/1.10.1/jquery.min.js"></script>
<script src="../js/jquery.validate.min.js"></script>
<script src="../js/jquery.blockUI.js"></script>
<script src="../js/custom.js"></script>
<script>
$(function(){
  $('#clickOpenquestion').on('click', function(){
    $('#start').slideUp('slow');
    $('#openQuestion').load('openquestion.php?id=<?php echo rawurlencode($GLOBALS['idNum'] ?? ''); ?>').hide().fadeIn(1000);
    return false;
  });

  /* Re-entering the /question zone: the browser remembers unsent question
   * drafts in localStorage (hdfeppDraft_<question-id>). For EVERY remembered
   * question the server is asked (questionassentin-format.php?mode=status)
   * whether it was already sent; the result is a hyperlink menu to open any
   * of the drafts — or to forget each of them. Questions that were given to
   * verify (verific_sent) or already sent cannot be reopened; they can only
   * be forgotten. */
  var drafts = [];
  try {
    for (var i = 0; i < localStorage.length; i++) {
      var k = localStorage.key(i);
      if (k && k.indexOf('hdfeppDraft_') === 0) {
        var id = k.substring('hdfeppDraft_'.length);
        try {
          var d = JSON.parse(localStorage.getItem(k));
          if (d && d.v === 2) { drafts.push({ id: id, savedAt: d.savedAt || '' }); }
        } catch (e) {}
      }
    }
  } catch (e) {}
  drafts.sort(function (a, b) { return (a.savedAt < b.savedAt) ? 1 : -1; });
  if (drafts.length) {
    var pendingChecks = drafts.length;
    var reopenable = [], blocked = [];
    $.each(drafts, function (i, dft) {
      $.getJSON('questionassentin-format.php', { mode: 'status', id: dft.id })
        .done(function (st) {
          /* reopenable only as a real draft — a question that was given to
           * verify (verific_sent) or already sent is blocked from reopening */
          if (st && st.ok && (st.state === 'draft' || st.state === 'unknown')) {
            reopenable.push(dft);
          } else {
            blocked.push(dft);
          }
        })
        .always(function () {
          pendingChecks--;
          if (pendingChecks === 0) { showDraftMenu(reopenable, blocked); }
        });
    });
  }
  function showDraftMenu(reopenable, blocked) {
    if (!reopenable.length && !blocked.length) { return; }
    var $box = $('<div class="textdiv" id="draftMenuBox"></div>');
    var headline = reopenable.length === 1
      ? 'This browser remembers one of your unsent questions:'
      : 'This browser remembers ' + reopenable.length + ' of your unsent questions — open one of them:';
    if (!reopenable.length) {
      headline = 'This browser remembers questions that cannot be reopened (already sent or given to verify) — you can forget them:';
    }
    $box.append($('<div></div>').text(headline));
    var $ul = $('<ul class="draftMenuList"></ul>');
    function fmtSaved(savedAt) {
      try {
        var t = new Date(savedAt);
        return isNaN(t.getTime()) ? '' : t.toLocaleString();
      } catch (err) { return ''; }
    }
    function draftRow(dft, canReopen) {
      var $li = $('<li class="draftMenuItem"></li>');
      if (canReopen) {
        $li.append($('<a href="#" class="draftMenuOpen"></a>')
          .attr('data-id', dft.id)
          .text('Question ' + dft.id)
          .on('click', function () { openDraft(dft.id); return false; }));
      } else {
        $li.append($('<span class="draftMenuBlocked"></span>').text('Question ' + dft.id));
      }
      var saved = fmtSaved(dft.savedAt);
      if (saved) { $li.append($('<span class="draftMenuSaved"></span>').text(' — saved ' + saved)); }
      if (!canReopen) {
        $li.append($('<span class="draftMenuBlocked"></span>').text(' (already sent or given to verify — cannot be reopened)'));
      }
      $li.append(' ');
      $li.append($('<a href="#" class="draftMenuForget"></a>')
        .text('forget')
        .on('click', function () {
          try { localStorage.removeItem('hdfeppDraft_' + dft.id); } catch (err) {}
          $li.slideUp(200, function () {
            $li.remove();
            if (!$ul.children().length) { $box.slideUp(300, function () { $box.remove(); }); }
          });
          return false;
        }));
      return $li;
    }
    $.each(reopenable, function (i, dft) { $ul.append(draftRow(dft, true)); });
    $.each(blocked, function (i, dft) { $ul.append(draftRow(dft, false)); });
    $box.append($ul);
    if (reopenable.length) {
      $box.append($('<button type="button" id="clickStartFresh">Start a new one</button>'));
    }
    $('#start').before($box);
    $('#clickStartFresh').on('click', function () {
      $box.slideUp('slow');
      return false;
    });
  }
  function openDraft(id) {
    $('#start').slideUp('slow');
    $('#draftMenuBox').slideUp('slow');
    $('#openQuestion').load('openquestion.php?id=' + encodeURIComponent(id), function () {
      /* write the question again — writequestion revives the remembered
       * state, then the preview shows it from the server */
      $('#clickWritequestion').trigger('click');
      setTimeout(function () { $('#clickPreviewquestion').trigger('click'); }, 900);
    });
  }
});
</script>
</head>
<body>
<span class="aptitle"><a href="../"><?php echo h($GLOBALS['titleslogan'] ?? ''); ?></a></span><br /><br />
<div class="page">
  <div class="textdiv"><?php echo h($GLOBALS['bodyslogan'] ?? ''); ?></div>
  <div id="start" class="textdiv">
<?php if ($activeNumber >= (int)($GLOBALS['activeAgentsReq'] ?? 3)): ?>
    <button id="clickOpenquestion">Open Question</button>
  </div>
<?php else: ?>
    <?php echo "Please excuse the system! There are only {$activeNumber} agents available.<br /><br />We need at least ".((int)($GLOBALS['activeAgentsReq'] ?? 3))." to offer answers<br /><br />Think about making someone"; ?>
  </div>
  <div class="textdiv"><a href="../signup"><button>Sign up to be an Agent</button></a></div>
  <div class="textdiv">to make this system work again</div>
<?php endif; ?>
  <div id="openQuestion"></div>
  <div id="writeQuestion"></div>
  <div id="previewQuestion"></div>
  <div id="categorizeQuestionDiv"></div>
  <div id="savedQuestionPrepare"></div>
  <div id="createActivationResult"></div>
</div>
</body>
</html>
