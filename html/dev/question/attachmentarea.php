<?php
/* attachmentarea.php — the shared attachment area: drop / paste / select,
 * recordings (audio + video with live transcript), the DIN A attachment
 * grid, the display area (players, document viewer, office embed), the
 * picture toolbox, annotation space, color marks and the pull-html lever.
 *
 * Included by question/writequestion.php (context "write") and by
 * answer/answer.php (context "answer"). Before including, set:
 *   $ATT_CTX   'write' (default) or 'answer'
 *   $ATT_BASE  '' in the question zone, '../question/' from the answer zone
 * All attachment endpoints are session questionID-scoped: the including
 * page must have bound $_SESSION['questionID'] to the right question. */
$ATT_CTX = (isset($ATT_CTX) && $ATT_CTX === 'answer') ? 'answer' : 'write';
$ATT_BASE = isset($ATT_BASE) ? (string)$ATT_BASE : '';
?>
    <div class="textdiv" id="mediaDiv">
      <!-- Audio: volume meter, live transcript, recording -->
      <div id="mediaAudioPanel" class="mediaPanel" style="display:none">
        <div class="mediaStatus" id="audioStatus">Audio: records your voice with a live volume meter. After you stop, whisper transcribes the recording in the original language and in English on the server, and the recording is saved in two versions: original and shortened without speech pauses.</div>
        <div class="mediaButtons">
          <button id="audioStartBtn" type="button">Start recording</button>
          <button id="audioStopBtn" type="button" style="display:none">Stop recording</button>
        </div>
        <div class="meter" id="audioMeter"></div>
        <div class="mediaResult" id="audioResult"></div>
      </div>

      <!-- Video: volume meter, live transcript, recording -->
      <div id="mediaVideoPanel" class="mediaPanel" style="display:none">
        <div class="mediaStatus" id="videoStatus">Video: records in an original fashion with a live volume meter. After you stop, the video goes straight into the attachment grid as a placeholder while whisper transcribes it on the server in the original language and in English; it is saved in two versions: original and shortened without speech pauses.</div>
        <div class="mediaButtons">
          <button id="videoStartBtn" type="button">Start recording</button>
          <button id="videoStopBtn" type="button" style="display:none">Stop recording</button>
        </div>
        <div class="meter" id="videoMeter"></div>
        <div class="mediaVideoBox"><video id="videoPreview" autoplay muted playsinline></video></div>
        <div class="mediaResult" id="videoResult"></div>
      </div>

      <!-- Desktop: records the screen (whole screen, a window or a tab) -->
      <div id="mediaDesktopPanel" class="mediaPanel" style="display:none">
        <div class="mediaStatus" id="desktopStatus">Desktop: records your screen, a window or a browser tab (the browser lets you choose; tab audio is included when you allow it). After you stop, the recording goes straight into the attachment grid while whisper transcribes it on the server — saved in two versions: original and shortened without speech pauses.</div>
        <div class="mediaButtons">
          <button id="desktopStartBtn" type="button">Start recording</button>
          <button id="desktopStopBtn" type="button" style="display:none">Stop recording</button>
        </div>
        <div class="mediaVideoBox"><video id="desktopPreview" autoplay muted playsinline></video></div>
        <div class="mediaResult" id="desktopResult"></div>
      </div>

      <!-- Attachment area: drop / paste / select, display-area, DIN A grid, color marks.
           Always visible; the template cell in the grid opens Audio, Video or the
           Create menu (Writer, Calc, Impress, Draw in Nextcloud/Collabora). -->
      <div id="mediaUploadPanel" class="mediaPanel">
        <div class="mediaStatus">Attachments: drop a file here, paste one (picture, video, text or website — text becomes a styled document, a website address becomes a full-page screenshot), or select one — or use the new-attachment cell below the grid for a recording (Audio, Video) or a new office document (Create: Writer, Calc, Impress, Draw, opened in Nextcloud). Uploads will be worked on later with different file types. Click an attachment to show it enlarged above the grid; mark it one by one with the chosen color.</div>
        <div id="uploadDrop" class="mediaDrop">Drop a file here or <button id="uploadSelectBtn" type="button" class="mediaDropSelect">Select from your device</button><input type="file" id="uploadFileInput" style="display:none" multiple></div>
        <div class="mediaPasteRow">
          <input type="text" id="uploadPaste" placeholder="Paste a picture, a video, text or a link here (Ctrl+V)">
          <button id="uploadPasteBtn" type="button">Paste in</button>
        </div>
        <div id="attPasteNote" class="mediaStatus" style="display:none"></div>

        <div id="attDisplayArea" class="attDisplayArea">
          <div class="attDisplayEmpty">Choose an attachment below to show it here enlarged.</div>
        </div>

        <div id="attToolboxRow" class="attToolboxRow" style="display:none"></div>

        <div id="attAnnoBox" class="attAnnoBox" style="display:none">
          <div class="attAnnoLabel">Annotation space:</div>
<?php if ($ATT_CTX === 'answer'): ?>
          <div id="attAnnoText" class="attAnnoPlain"></div>
<?php else: ?>
          <textarea id="attAnnoText" rows="3" placeholder="Notes about this attachment …"></textarea>
<?php endif; ?>
        </div>

        <div id="attGrid" class="attGrid"></div>

        <div id="attColorRow" class="attColorRow">
          <span class="attColorLabel">Mark as:</span>
        </div>
      </div>
    </div>
<script type="text/javascript">
$(function(){
  var ATT_CONTEXT = <?php echo json_encode($ATT_CTX); ?>;
  var ATT_BASE = <?php echo json_encode($ATT_BASE); ?>;
  /* upload permission: the write form may upload; the answer side waits for
   * the question-complex response, which carries the "question is sent"
   * marker decision (questionissentin.txt in the question's upload folder) */
  var ATT_CAN_UPLOAD = ATT_CONTEXT === 'write';
  /* answer context: every request (ajax AND media/thumb URLs) is marked
   * with qa_zone=answer so the endpoints open the answer zone's own
   * session (HDFEPPANSW) — an open question-writing tab in the same
   * browser keeps its own session untouched */
  function attZoneSuffix(url) {
    if (ATT_CONTEXT !== 'answer') { return ''; }
    return (url.indexOf('?') === -1 ? '?' : '&') + 'qa_zone=answer';
  }
  if (ATT_CONTEXT === 'answer') {
    jQuery.ajaxPrefilter(function (options) {
      if (!options.url || /^(https?:|data:)/.test(options.url)) { return; }
      options.url += attZoneSuffix(options.url);
    });
  }
  var attItems = [];   /* the whole attachment state of this page */
  var attNextId = 1;

<?php if ($ATT_CTX === 'write'): ?>
  /* write zone: mark every ajax request explicitly as the QUESTION zone —
   * qa_session.php then never falls back to the answer session. Without
   * this, a stale question session in a browser that also holds an answer
   * tab's cookie (HDFEPPANSW) made mediasettings.php answer 400
   * "No question ID" when a stamp was dropped. */
  jQuery.ajaxPrefilter(function (options) {
    if (!options.url || /^(https?:|data:)/.test(options.url)) { return; }
    options.url += (options.url.indexOf('?') === -1 ? '?' : '&') + 'qa_zone=question';
    /* the page's question id lets qa_session.php re-bind a stale session
     * (garbage-collected while the tab stayed open) — only for questions
     * still open, checked server-side against the sent marker */
    if (typeof wqQid === 'string' && wqQid) {
      options.url += '&qa_id=' + encodeURIComponent(wqQid);
    }
  });
<?php endif; ?>
<?php if ($ATT_CTX === 'write'): ?>
  /* ---------- Preview / Categorize ----------
   * Both button rows (above and below the attachment area) start with
   * ONLY "Preview". After the first preview the "Categorize Question"
   * button appears on both rows — it BLURS (disabled) as soon as anything
   * changes afterwards (question text or attachments) and comes back when
   * a fresh preview has been made. Clicking Categorize saves the text,
   * opens the preview and auto-expands the category form. */
  var wqPreviewed = false;         /* was the preview opened at least once? */
  var wqDirtySincePreview = false; /* changed since that preview? */

  function wqSyncCategorize() {
    var $btns = $('#clickCategorizeAbove, #clickCategorizeBelow');
    if (!wqPreviewed) { $btns.hide(); return; }
    /* blurred = the preview is out of date; a fresh preview un-blurs */
    $btns.prop('disabled', wqDirtySincePreview)
      .toggleClass('attCategorizeBlurred', wqDirtySincePreview)
      .show();
  }
  /* any change to the question or its attachments after the preview */
  function wqMarkChanged() {
    if (!wqPreviewed || wqDirtySincePreview) { return; }
    wqDirtySincePreview = true;
    wqSyncCategorize();
  }

  $('#clickPreviewquestion, #clickPreviewquestionBelow').on('click', function(){
    var question = $("textarea#content").val();
    $.ajax({
      type: "POST",
      url: "<?php echo $ATT_BASE; ?>savequestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>",
      data: { question: question },
      complete: function () {
        $('#previewQuestion').load('previewquestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>').hide().fadeIn(1000);
        $('#writeQuestionIDInfo').slideUp(1000);
        /* the question text is on the server now — the browser keeps the
         * full state (text + attachments) until the question is sent */
        if (typeof wqDraftKeep === 'function') { wqDraftKeep(); }
        /* the Categorize button appears from the first preview on */
        wqPreviewed = true;
        wqDirtySincePreview = false;
        wqSyncCategorize();
      }
    });
    return false;
  });

  /* Categorize (both rows): saves the text like Preview does, opens the
   * preview and auto-expands the category form (categorize=1) */
  $('#clickCategorizeAbove, #clickCategorizeBelow').on('click', function(){
    if (wqDirtySincePreview) { return false; } /* blurred: preview first */
    var question = $("textarea#content").val();
    $.ajax({
      type: "POST",
      url: "<?php echo $ATT_BASE; ?>savequestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>",
      data: { question: question },
      complete: function () {
        $('#previewQuestion').load('previewquestion.php?id=<?php echo rawurlencode($_GET['id'] ?? '') ?>&categorize=1').hide().fadeIn(1000);
        $('#writeQuestionIDInfo').slideUp(1000);
        if (typeof wqDraftKeep === 'function') { wqDraftKeep(); }
        wqPreviewed = true;
        wqDirtySincePreview = false;
        wqSyncCategorize();
      }
    });
    return false;
  });

  /* the question field counts as a change (after the first preview) */
  $("textarea#content").on('input change', wqMarkChanged);

  /* ---------- Question-state persistence: localStorage + assentin revival ----------
   * The whole question state is remembered by the browser until the
   * question is verified and sent to the agents:
   *   - the question text and
   *   - the attachment grid (uploads, recordings, notes, color marks,
   *     stamps, transcripts — everything that lives on the server; blob
   *     URLs of unsaved media are the only thing that cannot survive).
   * It is stored in localStorage under the question id and revived when
   * the user returns. When there is no local draft, the state is revived
   * from the server via questionassentin-format.php?mode=json (the
   * question-complex reader). The draft is cleared by sendquestion.php
   * once the question is sent. */
  var wqQid = <?php echo json_encode((string)($_GET['id'] ?? '')); ?>;
  var wqDraftKey = 'hdfeppDraft_' + wqQid;
  var $wqTa = $('textarea#content');
  var wqSavedText = $wqTa.val();   /* last state known to be on the server */
  var wqDirty = false;
  var wqDraftTimer = null;

  function wqItemSerializable(it) {
    /* blob: URLs die with the session — everything server-side survives */
    var src = (it.src && it.src.indexOf('blob:') === 0) ? null : (it.src || null);
    if (!src && it.blob) { return null; }
    return {
      id: it.id, name: it.name, mime: it.mime, kind: it.kind,
      src: src, size: it.size || null,
      pages: it.pages || null, thumb: it.thumb || null,
      pending: it.pending || [], nextcloud: it.nextcloud || null,
      note: it.note || '', stamps: it.stamps || [],
      transcript: it.transcript || null, versions: it.versions || null,
      transcriptOriginal: it.transcriptOriginal || null,
      mediaBg: it.mediaBg || null,
      ocrLangAsk: it.ocrLangAsk === true && !it.ocrConfirmed,
      ocrLanguage: it.ocrLanguage || null,
      ocrLanguageName: it.ocrLanguageName || null,
      docLangs: $.isArray(it.docLangs) ? it.docLangs : [],
      superfile: it.superfile === true, officeToken: it.officeToken || null,
      cat: it.cat || null, text: it.text || null,
      dupNo: it.dupNo || null
    };
  }
  function wqComplexSnapshot() {
    var items = [];
    $.each(attItems || [], function (i, it) {
      var s = wqItemSerializable(it);
      if (s) { items.push(s); }
    });
    return { v: 2, text: $wqTa.val(), savedAt: new Date().toISOString(), items: items };
  }
  function wqDraftStore() {
    /* Quota-safe: localStorage holds ~5 MB and a big document's OCR page
     * overlays can be ~100 KB each. If the full snapshot does not fit,
     * degrade gracefully (drop page overlays, then transcripts — both are
     * refilled from the server on revival) instead of losing everything. */
    var level, json;
    for (level = 0; level <= 2; level++) {
      try {
        var snap = wqComplexSnapshot();
        if (level >= 1) {
          $.each(snap.items, function (i, s) {
            if (s.pages) { s.pages = null; s.pagesWereStripped = true; }
          });
          snap.degradedPages = true;
        }
        if (level >= 2) {
          $.each(snap.items, function (i, s) {
            /* the original-timeline transcript is refilled from the server
             * first — it is the bigger one on long recordings */
            if (s.transcriptOriginal) { s.transcriptOriginal = null; s.transcriptOriginalWasStripped = true; }
            if (s.transcript) { s.transcript = null; s.transcriptWereStripped = true; }
          });
          snap.degradedTranscripts = true;
        }
        json = JSON.stringify(snap);
        localStorage.setItem(wqDraftKey, json);
        return; /* fits at this level */
      } catch (err) { /* quota exceeded — degrade and retry */ }
    }
    /* last resort: keep at least the text */
    try {
      localStorage.setItem(wqDraftKey, JSON.stringify({
        v: 2, text: $wqTa.val(), savedAt: new Date().toISOString(), items: []
      }));
    } catch (err) {}
  }
  /* refill data that a degraded draft dropped: OCR page overlays and
   * transcripts are still on the server in the question-complex */
  function wqTopUpFromServer() {
    var needPages = false, needTranscripts = false, needOcr = false;
    $.each(attItems, function (i, it) {
      if ((it.kind === 'document' || it.kind === 'pdf') && !it.pages) { needPages = true; }
      if ((it.kind === 'document' || it.kind === 'pdf') && !it._ocrInfoAsked) { needOcr = true; }
      if ((it.kind === 'audio' || it.kind === 'video')
          && (!it.transcript || !it.transcriptOriginal)) { needTranscripts = true; }
    });
    if (!needPages && !needTranscripts && !needOcr) { return; }
    $.getJSON(ATT_BASE + 'questionassentin-format.php?mode=json').done(function (d) {
      if (!d || !d.ok) { return; }
      var byName = {}, byStored = {}, recByToken = {}, got = 0;
      $.each(d.attachments || [], function (i, a) {
        byName[a.name] = a;
        /* uploads are keyed by their stored file name (the p= of the src) */
        var sm = /p=([^&]+)/.exec(a.src || a.url || '');
        if (sm) { byStored[decodeURIComponent(sm[1])] = a; }
      });
      $.each(d.recordings || [], function (i, r) { recByToken[r.token] = r; });
      $.each(attItems, function (i, it) {
        var a = byName[it.name];
        if (a && needPages && (it.kind === 'document' || it.kind === 'pdf') && !it.pages
            && a.pages && a.pages.length) {
          it.pages = $.map(a.pages, function (p) {
            var c = $.extend({}, p); delete c.jpgFile; return c;
          });
          got++;
        }
        var tok = attRecToken(it.name) || it.name;
        var r = recByToken[tok];
        if (r && needTranscripts && (it.kind === 'audio' || it.kind === 'video')
            && !it.transcript && r.transcript) {
          it.transcript = r.transcript;
          got++;
        }
        if (r && needTranscripts && (it.kind === 'audio' || it.kind === 'video')
            && !it.transcriptOriginal && r.transcriptOriginal) {
          it.transcriptOriginal = r.transcriptOriginal;
          got++;
        }
        /* uploaded audio/video: the background worker's result rides in
         * the attachment item (shortened version + both timelines).
         * mode=json carries the raw meta (shortened/transcript as plain
         * arrays), the reader items the folded shape — normalize both. */
        var sm = /p=([^&]+)/.exec(it.src || '');
        var up = sm ? byStored[decodeURIComponent(sm[1])] : null;
        if (up && (it.kind === 'audio' || it.kind === 'video')) {
          var upShort = (up.versions && up.versions.shortened) ? up.versions.shortened : (up.shortened || null);
          var upTr = up.transcript
            ? (up.transcript.segments ? up.transcript
               : { language: up.language || '?', segments: up.transcript })
            : null;
          var upTrO = up.transcriptOriginal
            ? (up.transcriptOriginal.segments ? up.transcriptOriginal
               : { language: up.language || '?', segments: up.transcriptOriginal })
            : null;
          if (!it.versions && upShort) {
            it.versions = { original: it.src, shortened: ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(upShort) };
            got++;
          } else if (it.versions && !it.versions.shortened && upShort) {
            it.versions.shortened = ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(upShort);
            got++;
          }
          if (!it.transcript && upTr) { it.transcript = upTr; got++; }
          if (!it.transcriptOriginal && upTrO) { it.transcriptOriginal = upTrO; got++; }
          if (up.mediaBg === 'pending' || up.mediaBg === 'running') { it.mediaBg = 'pending'; }
          else if (it.mediaBg === 'pending' && (!up.mediaBg || up.mediaBg === 'done')) {
            it.mediaBg = up.mediaBg || 'done';
            got++;
          }
        }
        /* the original language of documents (mode=json meta) — adopted
         * also when the ask is already settled, so the always-shown
         * language field can preselect it */
        if ((it.kind === 'document' || it.kind === 'pdf')) { it._ocrInfoAsked = true; }
        if (up && (it.kind === 'document' || it.kind === 'pdf')) {
          if (up.ocrLangAsk && !it.ocrLangAsk) { it.ocrLangAsk = true; got++; }
          if (!it.ocrLanguage && up.ocrLanguage) { it.ocrLanguage = up.ocrLanguage; got++; }
          if (!it.ocrLanguageName && up.ocrLanguageName) { it.ocrLanguageName = up.ocrLanguageName; got++; }
          if (up.ocrConfirmed && !it.ocrConfirmed) { it.ocrConfirmed = true; got++; }
          if ($.isArray(up.docLangs) && up.docLangs.length
              && (!$.isArray(it.docLangs) || !it.docLangs.length)) {
            it.docLangs = up.docLangs; got++;
          }
        }
      });
      if (got) { renderAttGrid(); }
      /* the shown document's language field may have been built before
       * the meta arrived (the top-up fetch is async) — rebuild it so
       * flag + language name show up right away */
      var curId = $('#attDisplayArea').data('attId');
      if (got && curId !== null && curId !== undefined) {
        var cur = attById(curId);
        if (cur && (cur.kind === 'document' || cur.kind === 'pdf')) { attDisplay(curId); }
      }
      attStartBgPollers();
    });
  }
  function wqDraftClear() {
    try { localStorage.removeItem(wqDraftKey); } catch (err) {}
    wqSavedText = $wqTa.val();
    wqDirty = false;
    $('#wqDraftNotice').remove();
  }
  window.wqDraftClear = wqDraftClear;
  /* called after the preview saved the text on the server: the draft stays,
   * only the dirty flag is settled */
  function wqDraftKeep() {
    wqSavedText = $wqTa.val();
    wqDirty = false;
    wqDraftStore();
  }
  window.wqDraftKeep = wqDraftKeep;

  /* One recording = one grid item: original + shortened share the token.
   * `20261206-112027-v-80d87c9e-original.webm` -> `20261206-112027-v-80d87c9e` */
  function attRecToken(name) {
    if (!name) { return null; }
    var m = String(name).match(
      /^(.*)-(original|shortened)\.(webm|wav|mp3|ogg|m4a|flac|opus|weba|mp4|mov|mkv)$/i
    );
    return m ? m[1] : null;
  }
  /* Same recording under two namings (server token vs. versioned filename)?
   * Only recording namings may collide — two different uploads may well
   * share a display name and must stay two grid items. */
  function attIsRecToken(s) {
    return !!s && /^[0-9]{8}-[0-9]{6}-[av]-[0-9a-f]{6,}$/.test(String(s));
  }
  function attRecSame(a, b) {
    if (!a || !b) { return false; }
    if (a === b) { return attIsRecToken(a); }          /* bare token twice */
    var ta = attRecToken(a), tb = attRecToken(b);
    /* bare token vs. its versioned recording name */
    if (attIsRecToken(a) && tb !== null) { return a === tb; }
    if (attIsRecToken(b) && ta !== null) { return b === ta; }
    /* two versioned names of the same recording (original vs. shortened) */
    return ta !== null && tb !== null && ta === tb;
  }
  /* Same stored file under two names (e.g. a draft item saved before the
   * server renamed a screenshot)? Compares the serveupload/getrecording
   * target of two src urls. */
  function attSrcSame(sa, sb) {
    function key(u) {
      if (!u) { return null; }
      var m = String(u).match(/[?&](?:p|f)=([^&]+)/);
      return m ? decodeURIComponent(m[1].replace(/\+/g, '%20')) : null;
    }
    var ka = key(sa), kb = key(sb);
    return ka !== null && kb !== null && ka === kb;
  }

  function wqReviveItem(s) {
    var item = attAdd({
      name: s.name, mime: s.mime, kind: s.kind, src: s.src,
      pages: s.pages, thumb: s.thumb, pending: s.pending,
      nextcloud: s.nextcloud, note: s.note, stamps: s.stamps,
      transcript: s.transcript, versions: s.versions,
      transcriptOriginal: s.transcriptOriginal || null,
      mediaBg: s.mediaBg || null,
      mediaProgress: s.mediaProgress || null
    });
    item.size = s.size || null;
    item.superfile = s.superfile === true;
    item.officeToken = s.officeToken || null;
    item.cat = s.cat || null;
    item.text = s.text || null;
    /* background media state survives the revival (attAdd drops it):
     * 'failed' shows the Retry button, pending/running the progress */
    item.mediaBg = s.mediaBg || null;
    item.mediaProgress = s.mediaProgress || null;
    /* the original language travels with the draft (the field is always
     * shown for documents, not only while the ask is open) */
    item.ocrLangAsk = s.ocrLangAsk === true;
    item.ocrConfirmed = !!s.ocrConfirmed;
    item.ocrLanguage = s.ocrLanguage || null;
    item.ocrLanguageName = s.ocrLanguageName || null;
    item.docLangs = $.isArray(s.docLangs) ? s.docLangs : [];
    if (s.dupNo) { item.dupNo = s.dupNo; }  /* the stable number from the draft */
    return item;
  }

  /* ---------- recall: questionassentin-reader.php is the basis ----------
   * The server delivers the unsent question-complex (text, attachments,
   * recordings, transcripts) in exactly the shape the form consumes. The
   * browser draft (hdfeppDraft_<id>) is only an overlay on top: it adds
   * client-side state (notes, color marks, stamps, office tokens,
   * cloud documents that live in Nextcloud) and its text wins when the
   * user typed after the last preview save. */
  function wqRecallQuestion() {
    var local = null;
    try {
      var localRaw = localStorage.getItem(wqDraftKey);
      if (localRaw) {
        var d = JSON.parse(localRaw);
        if (d && d.v === 2) { local = d; }
      }
    } catch (err) {}
    $.getJSON(ATT_BASE + 'questionassentin-reader.php').done(function (r) {
      if (!r || !r.ok) {
        if (r && (r.sent || r.verifying)) {
          /* given to verify (or already sent) — reopening is blocked and
           * the browser draft is stale: drop it and say so */
          try { localStorage.removeItem(wqDraftKey); } catch (err) {}
          $('<div class="textdiv" id="wqDraftNotice"></div>')
            .text(r.sent
              ? 'This question was already sent to the agents — it cannot be reopened.'
              : 'This question was given to verify — it is blocked from reopening.')
            .insertBefore('#writeQuestionTextarea');
        }
        return;
      }
      var recalled = 0, overlaid = 0;
      if (r.text && r.text !== $wqTa.val()) {
        $wqTa.val(r.text).change();
        wqDirty = true;
      }
      /* the question bearer's media extras: default volume + per-file
       * volumes (keyed r:<token> / u:<stored file>) */
      if (r.media) {
        if (r.media.files && typeof r.media.files === 'object') { attFileVolumes = r.media.files; }
        if (typeof r.media.volume === 'number') { setPlayerVolume(r.media.volume); }
      }
      $.each(r.items || [], function (i, s) {
        /* defensive dedupe: a draft may already carry the same recording
         * under its versioned name (…-original.webm) — keep one item */
        var dup = null;
        $.each(attItems, function (j, it) {
          if (!dup && attRecSame(s.name, it.name)) { dup = it; }
        });
        if (dup) { return; }
        wqReviveItem(s);
        recalled++;
      });
      if (local) {
        if (local.text && local.text !== $wqTa.val()) {
          $wqTa.val(local.text).change();
          wqDirty = true;
        }
        $.each(local.items || [], function (i, s) {
          var hit = null;
          $.each(attItems, function (j, it) {
            if (!hit && s.name && attRecSame(s.name, it.name)) { hit = it; }
            if (!hit && attSrcSame(s.src, it.src)) { hit = it; } /* same stored file */
          });
          if (hit) {
            /* client-side state over the server basis */
            if (s.note) { hit.note = s.note; }
            if (s.cat) { hit.cat = s.cat; }
            if (s.stamps && s.stamps.length) { hit.stamps = s.stamps; }
            if (s.size) { hit.size = s.size; }
            if (s.dupNo) { hit.dupNo = s.dupNo; }
            overlaid++;
          } else if (s.src && s.src.indexOf('blob:') !== 0) {
            /* plain links (src = http…) are remnants of the OLD url-paste
             * flow — the screenshot attachment on the server replaces
             * them; reviving them here would show every website twice */
            if (s.kind === 'link' || /^https?:/i.test(s.src)) { return true; }
            /* client-only item: office/cloud documents (Nextcloud) */
            wqReviveItem(s);
            recalled++;
          }
        });
      }
      wqTopUpFromServer();
      /* the bearer's annotation stamps + notes stored on the server (they
       * survive a cleared browser storage) — the draft overlay above
       * already applied locally known state, so it wins */
      attApplyServerStamps(r.media, attItems);
      attApplyServerNotes(r.media, attItems);
      renderAttGrid();
      /* uploads processed in the background may still be running — keep
       * polling them until uploadstatus.php reports the result */
      attStartBgPollers();
      /* the item shown in the display area (the latest media) reloads its
       * media settings — stamps, note and per-file volume are visible
       * right away, not only after the next click */
      var curId = $('#attDisplayArea').data('attId');
      if (curId !== null && curId !== undefined && attById(curId)) { attDisplay(curId); }
      if (recalled || overlaid || wqDirty) {
        $('<div class="textdiv" id="wqDraftNotice"></div>')
          .text('Unsent question recalled — basis from the server (questionassentin reader)'
            + (recalled ? ', ' + recalled + ' attachment(s)/recording(s) loaded' : '')
            + (overlaid ? ', ' + overlaid + ' local annotation(s)/mark(s) applied' : '')
            + '. It stays until the question is verified and sent.')
          .insertBefore('#writeQuestionTextarea');
      }
    });
  }
  wqRecallQuestion();

  $wqTa.on('input change', function () {
    wqDirty = $wqTa.val() !== wqSavedText;
    if (wqDraftTimer) { clearTimeout(wqDraftTimer); }
    wqDraftTimer = setTimeout(wqDraftStore, 400);
  });

  $(window).on('beforeunload', function () {
    if (wqDirty) {
      wqDraftStore();
      return 'The question was not sent yet — leaving now would lose the current text. It has been kept as a draft in this browser.';
    }
  });



<?php else: ?>
  /* ---------- Answer context: the question-complex of the question being
   * answered arrives from the server (questionassentin format, mode=items —
   * the same gathering the reader uses, without the sent-block) and is
   * shown in the same grid the question writer used. Uploads of the
   * answerer join the same question complex (the session questionID is the
   * question). */
  (function attAnswerLoad() {
    function attPrefix(u) {
      if (!u) { return null; }
      if (/^(https?:|blob:|data:)/.test(u)) { return u; }
      return ATT_BASE + u + attZoneSuffix(u);
    }
    /* questionassentin-reader.php is THE access to a question-complex —
     * its mode=items serves the sent question's state for the answer zone
     * (the questionassentin-format.php?mode=items endpoint keeps working) */
    $.getJSON(ATT_BASE + 'questionassentin-reader.php?mode=items').done(function (d) {
      if (!d || !d.ok) { return; }
      /* the "question is sent" marker decides about upload permission */
      attSetUploadPermission(d.uploadAllowed !== false);
      /* the question bearer's media extras: default volume + per-file
       * volumes as the starting levels for the answering agent's players */
      if (d.media) {
        if (d.media.files && typeof d.media.files === 'object') { attFileVolumes = d.media.files; }
        if (typeof d.media.volume === 'number') { setPlayerVolume(d.media.volume); }
      }
      $.each(d.items || [], function (i, s) {
        var it = attAdd({
          name: s.name, mime: s.mime, kind: s.kind,
          src: attPrefix(s.src), thumb: attPrefix(s.thumb),
          pages: s.pages || null, nextcloud: s.nextcloud || null,
          pending: s.pending || [],
          transcript: s.transcript || null,
          transcriptOriginal: s.transcriptOriginal || null,
          versions: s.versions ? {
            original: attPrefix(s.versions.original),
            shortened: attPrefix(s.versions.shortened)
          } : null,
          mediaBg: s.mediaBg || null,
          mediaProgress: s.mediaProgress || null
        });
        it.officeToken = s.officeToken || null;
        it.size = s.size || null;
        it.superfile = s.superfile === true;
        it.docLangs = $.isArray(s.docLangs) ? s.docLangs : [];
        /* page urls stay RAW relative (pages/<token>/pg-N.jpg) exactly as
         * in the write context — renderDocViewer wraps them with
         * ATT_BASE + serveupload.php?p= itself and appends attZoneSuffix */
      });
      /* stamps + notes stored on the server with the question complex */
      attApplyServerStamps(d.media, attItems);
      attApplyServerNotes(d.media, attItems);
      renderAttGrid();
      /* background media processing still running on the server */
      attStartBgPollers();
      /* the shown item reloads its media settings right away */
      var curId = $('#attDisplayArea').data('attId');
      if (curId !== null && curId !== undefined && attById(curId)) { attDisplay(curId); }
    });
  })();

<?php endif; ?>
  /* ---------- Media panels, opened from the template cell in the grid ---------- */

  function showPanel(which) {
    $('#mediaAudioPanel, #mediaVideoPanel, #mediaDesktopPanel').hide();
    if (which) {
      $('#' + which).slideDown(200);
      document.getElementById(which).scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  /* Paste a transcript portion into the question textarea; multi-line
   * blocks start on their own line. */
  var attPasteNoteTimer = null;
  function attPasteToQuestion(text) {
    if (!text) { return; }
    if (ATT_CONTEXT === 'answer') {
      /* the answer lives in the etherpad frame — copy the portion to the
       * clipboard and tell the user to paste it into the pad */
      try {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (err2) { ok = false; }
        document.body.removeChild(ta);
        $('#attPasteNote').text(ok
          ? 'Transcript portion copied — paste it into the answer pad (Ctrl+V).'
          : 'Copying failed — please select and copy the transcript portion by hand.').show();
        if (attPasteNoteTimer) { clearTimeout(attPasteNoteTimer); }
        attPasteNoteTimer = setTimeout(function () { $('#attPasteNote').hide(); }, 6000);
      } catch (err) {}
      return;
    }
    var $ta = $('textarea#content');
    var cur = $ta.val();
    var isBlock = text.indexOf('\n') !== -1;
    var sep = '';
    if (cur && isBlock && !/\n$/.test(cur)) { sep = '\n'; }
    else if (cur && !isBlock && !/\s$/.test(cur)) { sep = ' '; }
    $ta.val(cur + sep + text).change();
  }

  function formatSeconds(ms) {
    var s = Math.round(ms / 1000);
    return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
  }

  function fmtTime(t) {
    if (!isFinite(t)) { return '0:00'; }
    return Math.floor(t / 60) + ':' + ('0' + Math.floor(t % 60)).slice(-2);
  }

  /* ---------- Fancy volume meter (LED segments with peak hold) ---------- */
  function makeMeter(el) {
    var segCount = 24, segs = [], peak = 0, raf = null;
    var audioCtx = null, analyser = null, data = null;
    var $el = $(el);
    $el.empty();
    for (var i = 0; i < segCount; i++) { $el.append('<span class="mSeg"></span>'); }
    segs = $el.children().toArray();

    function frame() {
      var level = 0;
      if (analyser) {
        analyser.getByteTimeDomainData(data);
        var sum = 0;
        for (var i = 0; i < data.length; i++) {
          var v = (data[i] - 128) / 128;
          sum += v * v;
        }
        var rms = Math.sqrt(sum / data.length);
        level = Math.min(1, rms * 4);
      }
      var lit = Math.round(level * segCount);
      peak = Math.max(peak - 0.01, level);
      var peakSeg = Math.round(peak * segCount) - 1;
      for (var j = 0; j < segCount; j++) {
        var cls = 'mSeg';
        if (j < lit) {
          cls += j >= segCount * 0.85 ? ' mRed' : (j >= segCount * 0.6 ? ' mYellow' : ' mGreen');
        } else if (j === peakSeg) {
          cls += ' mPeak';
        }
        segs[j].className = cls;
      }
      raf = requestAnimationFrame(frame);
    }

    return {
      attach: function (stream) {
        try {
          var AC = window.AudioContext || window.webkitAudioContext;
          audioCtx = new AC();
          var src = audioCtx.createMediaStreamSource(stream);
          analyser = audioCtx.createAnalyser();
          analyser.fftSize = 512;
          data = new Uint8Array(analyser.fftSize);
          src.connect(analyser);
        } catch (e) { analyser = null; }
        if (raf === null) { raf = requestAnimationFrame(frame); }
      },
      stop: function () {
        if (raf !== null) { cancelAnimationFrame(raf); raf = null; }
        segs.forEach(function (s) { s.className = 'mSeg'; });
        peak = 0;
        if (audioCtx) { try { audioCtx.close(); } catch (e) {} audioCtx = null; }
        analyser = null;
      }
    };
  }
  var audioMeter = makeMeter('#audioMeter');
  var videoMeter = makeMeter('#videoMeter');

  /* ---------- Upload a finished recording; whisper transcribes it ---------- */
  function uploadRecording(blob, kind, resultEl, done) {
    if (!ATT_CAN_UPLOAD) { return; }
    $(resultEl).text('Saving the ' + kind + ' and transcribing with whisper — this takes about as long as the recording itself …');
    var fd = new FormData();
    fd.append('kind', kind);
    fd.append('recording', blob, kind + '.webm');
    $.ajax({
      type: 'POST',
      url: ATT_BASE + 'saverecording.php',
      data: fd,
      processData: false,
      contentType: false,
      dataType: 'json',
      success: function (res) {
        if (res && res.ok) {
          var msg = 'Saved in two versions';
          if (res.pauses && res.pauses.length) { msg += ', ' + res.pauses.length + ' speech pauses cut'; }
          msg += '. Original: ' + res.original;
          if (res.shortened) { msg += ' | Shortened without speech pauses: ' + res.shortened; }
          if (res.warning) { msg += ' (' + res.warning + ')'; }
          $(resultEl).text(msg);
        } else {
          $(resultEl).text('The ' + kind + ' could not be saved' + (res && res.error ? ': ' + res.error : '.'));
        }
        if (done) { done(res && res.ok ? res : null); }
      },
      error: function () {
        $(resultEl).text('The ' + kind + ' could not be saved (server error).');
        if (done) { done(null); }
      }
    });
  }

  /* ---------- Retry after a failed media processing ----------
   * A failed RECORDING keeps its blob in the item — the Retry button
   * re-runs the whole server pipeline (speech-pause cut, both whisper
   * transcripts, translation) on the very same recording. A failed
   * UPLOAD re-launches the background worker on the server copy
   * (mediaretry.php). */
  function attRecordingRetry(ph, kind, resultEl, upgrade) {
    if (!ph.blob || ph.processing) { return; }
    ph.pending = null;
    ph.processing = true;
    renderAttGrid();
    if ($('#attDisplayArea').data('attId') === ph.id) { attDisplay(ph.id); }
    uploadRecording(ph.blob, kind, resultEl, function (res) {
      upgrade(res, ph);
    });
  }
  function attRetryMediaBg(item) {
    if (ATT_CONTEXT !== 'write' || item.mediaBg !== 'failed') { return; }
    var m = /p=([^&]+)/.exec(item.src || '');
    if (!m) { return; }
    var stored = decodeURIComponent(m[1].replace(/\+/g, '%20'));
    $.post(ATT_BASE + 'mediaretry.php', { p: stored })
      .done(function (res) {
        if (res && res.ok) {
          item.mediaBg = 'pending';
          item.pending = null;
          item.versions = item.versions || { original: item.src, shortened: null };
          item.versions.shortened = null;
          attStartBgPoll(item);
        } else {
          item.pending = [(res && res.error) || 'the retry was refused'];
        }
        renderAttGrid();
        if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
      })
      .fail(function () {
        item.pending = ['the retry request failed (server error)'];
        renderAttGrid();
        if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
      });
  }
  /* one click handler for both failure classes */
  function attRetryProcessing(item) {
    if (typeof item._retryRec === 'function') { item._retryRec(); }
    else if (item.mediaBg === 'failed') { attRetryMediaBg(item); }
  }
  function attRetryBtn(item, label) {
    return $('<button type="button" class="attRetryBtn"></button>')
      .text(label || '↻ Retry processing')
      .on('click', function (e) {
        e.stopPropagation();
        attRetryProcessing(item);
        return false;
      });
  }

  /* ---------- Full width audio player with prominent speed settings ---------- */
  var SPEEDS = [0.75, 1, 1.5, 2, 2.5, 3];

  /* One shared DEFAULT volume for replays; every player starts there.
   * On top of that each file can carry its OWN volume, stored per file on
   * the server (mediaextras.json: {"volume": default, "files": {key: v}}).
   * The key is stable across recall: recordings "r:<token>", uploads
   * "u:<stored file>". The question bearer's settings are stored on the
   * server (mediasettings.php) and recalled with the question. */
  var playerVolume = 1;
  var attFileVolumes = {};
  var playerVolumeSaveTimer = null;

  function attVolumeKey(item) {
    if (!item) { return null; }
    var vsrc = (item.versions && (item.versions.original || item.versions.shortened)) || item.src || '';
    var m = String(vsrc).match(/[?&]f=([^&]+)/);   /* recording: token */
    if (m) {
      return ('r:' + decodeURIComponent(m[1].replace(/\+/g, '%20'))
        .replace(/-(original|shortened)\.[A-Za-z0-9]+$/i, ''))
        .replace(/[^A-Za-z0-9._:-]/g, '');
    }
    m = String(vsrc).match(/[?&]p=([^&]+)/);       /* upload: stored file */
    if (m) {
      /* normalized EXACTLY like mediasettings.php sanitizes the key —
       * otherwise filenames with spaces (server strips them) never match
       * on recall and stored stamps/notes/volumes stay invisible */
      return ('u:' + decodeURIComponent(m[1].replace(/\+/g, '%20')))
        .replace(/[^A-Za-z0-9._:-]/g, '');
    }
    return null;
  }
  function attVolumeFor(item) {
    var k = attVolumeKey(item);
    return (k && typeof attFileVolumes[k] === 'number') ? attFileVolumes[k] : playerVolume;
  }

  /* Annotation stamps persist on the server (mediaextras.json, same stable
   * key as the per-file volume) — cleared browser storage does not lose
   * the arrows, circles and question marks. Saving happens on SETTING a
   * stamp (and on removing one) immediately, no debounce: placing is a
   * deliberate click, and a reload must never lose the last stamp. */
  function attSaveStamps(item) {
    if (ATT_CONTEXT !== 'write') { return; } /* the bearer annotates only */
    var k = attVolumeKey(item);
    if (!k) { return; } /* cloud documents etc. have no server file yet */
    $.post(ATT_BASE + 'mediasettings.php', {
      volume: playerVolume, key: k, stamps: JSON.stringify(item.stamps || [])
    }).fail(function () { /* closed or offline: keep them locally */ });
  }
  function attApplyServerStamps(media, items) {
    if (!media || !media.stamps || typeof media.stamps !== 'object') { return; }
    $.each(items || [], function (i, it) {
      var k = attVolumeKey(it);
      /* the server entry is the truth: it is saved instantly on every
       * set and remove, while the browser draft is written debounced and
       * can be staler (a placed circle then vanished on recall) */
      if (k && $.isArray(media.stamps[k])) { it.stamps = media.stamps[k]; }
    });
  }

  /* The annotation space persists on the server like the stamps: saved
   * immediately when the user clicks outside the textarea (blur) and
   * debounced while typing; restored on recall. */
  var attNoteSaveTimer = null;
  var attNotePendingItem = null;
  function attSaveNote(item, immediate) {
    if (ATT_CONTEXT !== 'write') { return; } /* the bearer annotates only */
    var k = attVolumeKey(item);
    if (!k) { return; } /* cloud documents etc. have no server file yet */
    var run = function () {
      attNoteSaveTimer = null;
      attNotePendingItem = null;
      $.post(ATT_BASE + 'mediasettings.php', {
        volume: playerVolume, key: k, note: item.note || ''
      }).fail(function () { /* closed or offline: keep the note locally */ });
    };
    if (attNoteSaveTimer) { clearTimeout(attNoteSaveTimer); }
    attNotePendingItem = item;
    if (immediate) { run(); }
    else { attNoteSaveTimer = setTimeout(run, 600); }
  }
  /* modern flush: if the tab is hidden or closed while the debounce is
   * running, the pending note still goes out */
  function attFlushPendingNote() {
    if (attNoteSaveTimer && attNotePendingItem) {
      clearTimeout(attNoteSaveTimer);
      attNoteSaveTimer = null;
      var item = attNotePendingItem;
      attNotePendingItem = null;
      $.post(ATT_BASE + 'mediasettings.php', {
        volume: playerVolume, key: attVolumeKey(item), note: item.note || ''
      });
    }
  }
  $(window).on('pagehide', attFlushPendingNote);
  $(document).on('visibilitychange', function () {
    if (document.visibilityState === 'hidden') { attFlushPendingNote(); }
  });
  function attApplyServerNotes(media, items) {
    if (!media || !media.notes || typeof media.notes !== 'object') { return; }
    $.each(items || [], function (i, it) {
      var k = attVolumeKey(it);
      /* a locally known note (draft overlay) wins over the server basis */
      if (k && typeof media.notes[k] === 'string' && !(it.note && it.note.length)) {
        it.note = media.notes[k];
      }
    });
  }

  function attSavePlayerVolume() {
    if (ATT_CONTEXT !== 'write') { return; } /* the bearer's setting only */
    if (playerVolumeSaveTimer) { clearTimeout(playerVolumeSaveTimer); }
    playerVolumeSaveTimer = setTimeout(function () {
      playerVolumeSaveTimer = null;
      $.post(ATT_BASE + 'mediasettings.php', { volume: playerVolume })
        .fail(function () { /* closed or offline: keep the local level */ });
    }, 600);
  }
  function attSaveFileVolume(key, v) {
    if (ATT_CONTEXT !== 'write') { return; }
    if (playerVolumeSaveTimer) { clearTimeout(playerVolumeSaveTimer); }
    playerVolumeSaveTimer = setTimeout(function () {
      playerVolumeSaveTimer = null;
      $.post(ATT_BASE + 'mediasettings.php',
        { volume: playerVolume, key: key, filevolume: v })
        .fail(function () { /* closed or offline: keep the local level */ });
    }, 600);
  }
  function setPlayerVolume(v) {
    playerVolume = Math.max(0, Math.min(1, Number(v) || 0));
    $.each(attLiveMedia, function (i, m) { try { m.volume = playerVolume; } catch (e) {} });
    $('.pVol, .attMiniVol').each(function () { this.value = Math.round(playerVolume * 100); });
    $('.pVolPct, .attMiniVolPct').each(function () {
      $(this).text(Math.round(playerVolume * 100) + '%');
    });
    attSavePlayerVolume();
  }
  /* the volume of ONE file: applies to all of its players (mini + display)
   * and is stored per file on the server */
  function attSetFileVolume(item, v) {
    v = Math.max(0, Math.min(1, Number(v) || 0));
    playerVolume = v; /* new files start at the last used level */
    var k = attVolumeKey(item);
    if (!k) { setPlayerVolume(v); return; }
    attFileVolumes[k] = v;
    $.each(attLiveMedia, function (i, m) {
      if (m._attVolKey === k) { try { m.volume = v; } catch (e) {} }
    });
    $('.pVol, .attMiniVol').each(function () {
      if (this._attVolKey !== k) { return; }
      this.value = Math.round(v * 100);
      $(this).siblings('.pVolPct, .attMiniVolPct').text(Math.round(v * 100) + '%');
    });
    attSaveFileVolume(k, v);
  }

  function makeVolumeControl(media, item) {
    var $wrap = $('<span class="pVolWrap"></span>');
    $wrap.append('<span class="pVolIcon">🔊</span>');
    var v0 = attVolumeFor(item);
    var $slider = $('<input type="range" class="pVol" min="0" max="100" title="Volume">')
      .val(Math.round(v0 * 100));
    media.volume = v0;
    media._attVolKey = attVolumeKey(item); /* per-file volume binding */
    $slider[0]._attVolKey = media._attVolKey;
    $slider.on('input', function () { attSetFileVolume(item, this.value / 100); });
    $wrap.append($slider);
    $wrap.append($('<span class="pVolPct"></span>').text(Math.round(v0 * 100) + '%'));
    return $wrap;
  }

  /* ---------- Transcript: portions in original and English ---------- */
  /* ---------- Audio ---------- */
  var audioStream = null, audioRecorder = null, audioChunks = [];

  $('#audioStartBtn').on('click', function () {
    if (!navigator.mediaDevices || !window.MediaRecorder) {
      $('#audioStatus').text('Audio recording is not supported by this browser.');
      return false;
    }
    navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
      audioStream = stream;
      audioChunks = [];
      try { audioRecorder = new MediaRecorder(stream); }
      catch (e) { audioRecorder = new MediaRecorder(stream, { mimeType: 'audio/webm' }); }
      audioRecorder.ondataavailable = function (e) { if (e.data && e.data.size) { audioChunks.push(e.data); } };
      audioRecorder.onstop = function () {
        audioMeter.stop();
        var blob = new Blob(audioChunks, { type: audioRecorder.mimeType || 'audio/webm' });
        $('#audioStopBtn').hide(); $('#audioStartBtn').show();
        $('#audioStatus').text('Recording finished. Whisper is transcribing in the original language and in English …');
        uploadRecording(blob, 'audio', '#audioResult', function (res) {
          if (!res) { return; }
          $('#audioStatus').text('Recording finished. It is in the attachment grid and shown enlarged above it — with the transcript bound to the player.');
          /* the recording joins the grid; transcript and versions travel
           * with it so the display area shows player + transcript together */
          attAdd({
            name: res.original,
            src: ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.original),
            kind: 'audio', mime: 'audio/webm',
            versions: {
              original: ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.original),
              shortened: res.shortened ? ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.shortened) : null
            },
            transcript: (res.segments && res.segments.length)
              ? { language: res.language || '?', segments: res.segments } : null,
            transcriptOriginal: (res.segmentsOriginal && res.segmentsOriginal.length)
              ? { language: res.language || '?', segments: res.segmentsOriginal } : null
          });
        });
        if (audioStream) { audioStream.getTracks().forEach(function (t) { t.stop(); }); audioStream = null; }
      };
      audioRecorder.start();
      audioMeter.attach(stream);
      $('#audioStartBtn').hide(); $('#audioStopBtn').show();
      $('#audioStatus').text('Recording … the meter shows your volume. The whisper transcript is created on the server when you stop.');
    }).catch(function () {
      $('#audioStatus').text('The microphone could not be accessed. Please allow microphone use and try again.');
    });
    return false;
  });

  $('#audioStopBtn').on('click', function () {
    if (audioRecorder && audioRecorder.state !== 'inactive') { audioRecorder.stop(); }
    $('#audioStopBtn').hide(); $('#audioStartBtn').show();
    $('#audioStatus').text('Recording finished.');
    return false;
  });

  /* ---------- Video ---------- */
  var videoStream = null, videoRecorder = null, videoChunks = [];

  $('#videoStartBtn').on('click', function () {
    if (!navigator.mediaDevices || !window.MediaRecorder) {
      $('#videoStatus').text('Video recording is not supported by this browser.');
      return false;
    }
    navigator.mediaDevices.getUserMedia({ video: true, audio: true }).then(function (stream) {
      videoStream = stream;
      document.getElementById('videoPreview').srcObject = stream;
      videoChunks = [];
      try { videoRecorder = new MediaRecorder(stream); }
      catch (e) { videoRecorder = new MediaRecorder(stream, { mimeType: 'video/webm' }); }
      videoRecorder.ondataavailable = function (e) { if (e.data && e.data.size) { videoChunks.push(e.data); } };
      videoRecorder.onstop = function () {
        videoMeter.stop();
        var blob = new Blob(videoChunks, { type: videoRecorder.mimeType || 'video/webm' });
        $('#videoStopBtn').hide(); $('#videoStartBtn').show();
        $('#videoStatus').text('Recording finished. Whisper is transcribing in the original language and in English …');
        /* placeholder in the grid right away: the local recording plays
         * while the server transcribes and shortens; on completion the
         * placeholder is upgraded to the processed video in place */
        var ph = attAdd({
          name: 'Video — being processed', blob: blob, kind: 'video',
          mime: videoRecorder.mimeType || 'video/webm', processing: true
        });
        /* the upgrade callback is named so a FAILED run can retry with
         * the very same blob (the item keeps it) */
        ph._upgrade = function attVideoDone(res) {
          ph.processing = false;
          if (!res) {
            ph.name = 'Video';
            ph.pending = ['the recording could not be processed (transcription failed)'];
            ph._retryRec = function () {
              attRecordingRetry(ph, 'video', '#videoResult', ph._upgrade);
            };
          } else {
            $('#videoStatus').text('Recording finished and saved in two versions. It is in the attachment grid — play it enlarged above the grid, with the transcript bound to the player.');
            ph.name = res.original;
            ph.thumb = res.poster ? ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.poster) : null;
            ph.versions = {
              original: ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.original),
              shortened: res.shortened ? ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.shortened) : null
            };
            ph.transcript = (res.segments && res.segments.length)
              ? { language: res.language || '?', segments: res.segments } : null;
            ph.transcriptOriginal = (res.segmentsOriginal && res.segmentsOriginal.length)
              ? { language: res.language || '?', segments: res.segmentsOriginal } : null;
            var blobUrl = ph.src;
            ph.src = ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.original);
            if (blobUrl) { URL.revokeObjectURL(blobUrl); }
            ph.blob = null;
            ph._retryRec = null;
          }
          renderAttGrid();
          if ($('#attDisplayArea').data('attId') === ph.id) { attDisplay(ph.id); }
        };
        uploadRecording(blob, 'video', '#videoResult', ph._upgrade);
        if (videoStream) { videoStream.getTracks().forEach(function (t) { t.stop(); }); videoStream = null; }
        document.getElementById('videoPreview').srcObject = null;
      };
      videoRecorder.start();
      videoMeter.attach(stream);
      $('#videoStartBtn').hide(); $('#videoStopBtn').show();
      $('#videoStatus').text('Recording in an original fashion … The meter shows your volume; the video appears in the attachment grid as soon as you stop.');
    }).catch(function () {
      $('#videoStatus').text('Camera and microphone could not be accessed. Please allow both and try again.');
    });
    return false;
  });

  $('#videoStopBtn').on('click', function () {
    if (videoRecorder && videoRecorder.state !== 'inactive') { videoRecorder.stop(); }
    $('#videoStopBtn').hide(); $('#videoStartBtn').show();
    $('#videoStatus').text('Recording finished.');
    return false;
  });

  /* ---------- Desktop recording: screen / window / browser tab ----------
   * The browser's share picker chooses WHAT is recorded; tab audio is
   * included when the user allows it. The pipeline is the video one:
   * placeholder in the grid right away, whisper transcribes on the server,
   * saved in original + shortened versions. */
  var desktopStream = null, desktopRecorder = null, desktopChunks = [];

  function desktopStopStream() {
    if (desktopStream) { desktopStream.getTracks().forEach(function (t) { t.stop(); }); desktopStream = null; }
    document.getElementById('desktopPreview').srcObject = null;
  }

  $('#desktopStartBtn').on('click', function () {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia || !window.MediaRecorder) {
      $('#desktopStatus').text('Desktop recording is not supported by this browser.');
      return false;
    }
    navigator.mediaDevices.getDisplayMedia({ video: true, audio: true }).then(function (stream) {
      desktopStream = stream;
      document.getElementById('desktopPreview').srcObject = stream;
      desktopChunks = [];
      try { desktopRecorder = new MediaRecorder(stream); }
      catch (e) { desktopRecorder = new MediaRecorder(stream, { mimeType: 'video/webm' }); }
      desktopRecorder.ondataavailable = function (e) { if (e.data && e.data.size) { desktopChunks.push(e.data); } };
      desktopRecorder.onstop = function () {
        var blob = new Blob(desktopChunks, { type: desktopRecorder.mimeType || 'video/webm' });
        $('#desktopStopBtn').hide(); $('#desktopStartBtn').show();
        $('#desktopStatus').text('Recording finished. Whisper is transcribing in the original language and in English …');
        /* same as the video: placeholder joins the grid at once and is
         * upgraded to the processed recording when the server is done;
         * a FAILED run keeps the blob and gets a Retry button */
        var ph = attAdd({
          name: 'Desktop — being processed', blob: blob, kind: 'video',
          mime: desktopRecorder.mimeType || 'video/webm', processing: true
        });
        ph._upgrade = function attDesktopDone(res) {
          ph.processing = false;
          if (!res) {
            ph.name = 'Desktop recording';
            ph.pending = ['the recording could not be processed (transcription failed)'];
            ph._retryRec = function () {
              attRecordingRetry(ph, 'video', '#desktopResult', ph._upgrade);
            };
          } else {
            $('#desktopStatus').text('Recording finished and saved in two versions. It is in the attachment grid — play it enlarged above the grid, with the transcript bound to the player.');
            ph.name = 'Desktop: ' + (res.original || '').replace(/^[0-9-]+-[a-z]-[0-9a-f]{8}-/, '');
            ph.thumb = res.poster ? ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.poster) : null;
            ph.versions = {
              original: ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.original),
              shortened: res.shortened ? ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.shortened) : null
            };
            ph.transcript = (res.segments && res.segments.length)
              ? { language: res.language || '?', segments: res.segments } : null;
            ph.transcriptOriginal = (res.segmentsOriginal && res.segmentsOriginal.length)
              ? { language: res.language || '?', segments: res.segmentsOriginal } : null;
            var blobUrl = ph.src;
            ph.src = ATT_BASE + 'getrecording.php?f=' + encodeURIComponent(res.original);
            if (blobUrl) { URL.revokeObjectURL(blobUrl); }
            ph.blob = null;
            ph._retryRec = null;
          }
          renderAttGrid();
          if ($('#attDisplayArea').data('attId') === ph.id) { attDisplay(ph.id); }
        };
        uploadRecording(blob, 'video', '#desktopResult', ph._upgrade);
        desktopStopStream();
      };
      /* the browser's own "Stop sharing" bar ends the recording, too */
      $(stream.getVideoTracks()[0]).on('ended', function () {
        if (desktopRecorder && desktopRecorder.state !== 'inactive') { desktopRecorder.stop(); }
      });
      desktopRecorder.start();
      $('#desktopStartBtn').hide(); $('#desktopStopBtn').show();
      $('#desktopStatus').text('Recording your screen … use "Stop recording" here or the browser\'s "Stop sharing" bar when you are done.');
    }).catch(function () {
      $('#desktopStatus').text('Screen sharing was not started. Please choose a screen, window or tab and allow it.');
    });
    return false;
  });

  $('#desktopStopBtn').on('click', function () {
    if (desktopRecorder && desktopRecorder.state !== 'inactive') { desktopRecorder.stop(); }
    $('#desktopStopBtn').hide(); $('#desktopStartBtn').show();
    $('#desktopStatus').text('Recording finished.');
    return false;
  });

  /* ---------- Attachment area: grid, display-area, color marks ----------
   * attItems/attNextId are declared with the question-state persistence
   * above (the draft revival runs before this point and fills them). */

  /* Every audio/video element registers here; only one plays at a time and
   * switching attachments pauses the previous one. */
  var attLiveMedia = [];
  var attOfficeZoom = 1;   /* current Collabora editor scale (1 = 100%) */
  function attRegisterMedia(el, item) {
    if (!el) { return; }
    /* per-file volume binding: the element starts at its file's level */
    if (item) {
      el._attVolKey = attVolumeKey(item);
      try { el.volume = attVolumeFor(item); } catch (e) {}
    }
    attLiveMedia.push(el);
    if (attLiveMedia.length > 40) { attLiveMedia = attLiveMedia.slice(-20); }
    $(el).on('play.attmedia', function () {
      $.each(attLiveMedia, function (i, m) {
        if (m !== el && !m.paused) { try { m.pause(); } catch (e) {} }
      });
    });
  }
  function attPauseAllMedia() {
    $.each(attLiveMedia, function (i, m) {
      if (m && !m.paused) { try { m.pause(); } catch (e) {} }
    });
  }

  var attActiveCat = 'Main';
  var attCats = {
    Main:    { color: '#1a6fc4' },
    Info:    { color: '#2e9e4f' },
    Private: { color: '#7b3fb3' },
    Garbish: { color: '#6b6b6b' },
    Fun:     { color: '#f28c1b' },
    Thanks:  { color: '#e3356f' }
  };

  /* Color chips below the attachments */
  $.each(attCats, function (name, cat) {
    var $chip = $('<button type="button" class="attChip"></button>')
      .text(name).css('border-color', cat.color).data('cat', name);
    $chip.on('click', function () {
      attActiveCat = name;
      $('#attColorRow .attChip').removeClass('attChipActive').css('background', '');
      $chip.addClass('attChipActive').css('background', cat.color);
      return false;
    });
    $('#attColorRow').append($chip);
  });
  $('#attColorRow .attChip').first().addClass('attChipActive')
    .css('background', attCats[attActiveCat].color);

  function attKindFor(mime, name) {
    mime = (mime || '').toLowerCase();
    if (mime.indexOf('audio/') === 0) { return 'audio'; }
    if (mime.indexOf('video/') === 0) { return 'video'; }
    if (mime.indexOf('image/') === 0) { return 'image'; }
    if (/\.(mp3|wav|ogg|oga|m4a|flac|opus)$/.test(name)) { return 'audio'; }
    if (/\.(mp4|webm|mov|mkv|avi)$/.test(name)) { return 'video'; }
    if (/\.(png|jpe?g|gif|webp|bmp|svg)$/.test(name)) { return 'image'; }
    return 'file';
  }

  /* Always-current thumbnail for a cloud document: served by
   * officethumb.php with the document's current etag. `fresh` adds a
   * cache-buster for the display area; the grid relies on ETag/304. */
  function attCloudThumbUrl(item, fresh) {
    var u = ATT_BASE + 'officethumb.php?token=' + encodeURIComponent(item.officeToken || '')
      + (fresh ? '&t=' + Date.now() : '');
    return u + attZoneSuffix(u);
  }

  /* Cloud thumbnails stay current: every 15 s (and on tab focus) the
   * document's etag is probed with a cheap HEAD request; when it changed
   * (edited in the office), grid and display thumbnail refresh at once. */
  function attPollCloudThumbs() {
    var polls = [], changed = [];
    $.each(attItems, function (i, item) {
      if (item.kind !== 'cloud' || !item.officeToken) { return; }
      polls.push($.ajax({ type: 'HEAD', url: attCloudThumbUrl(item, false) })
        .then(function (d, s, jq) {
          var et = jq.getResponseHeader('ETag') || '';
          if (item._thumbEtag !== undefined && item._thumbEtag !== et) { changed.push(item); }
          item._thumbEtag = et;
        }));
    });
    if (!polls.length) { return; }
    $.when.apply($, polls).always(function () {
      if (!changed.length) { return; }
      renderAttGrid();
      var openId = $('#attDisplayArea').data('attId');
      $.each(changed, function (i, item) {
        if (openId === item.id) {
          $('#attDisplayArea .attCloudThumb').prop('src', attCloudThumbUrl(item, true));
        }
      });
    });
  }
  setInterval(attPollCloudThumbs, 15000);
  $(window).on('focus.attThumb', attPollCloudThumbs);
  $(document).on('visibilitychange.attThumb', function () {
    if (!document.hidden) { attPollCloudThumbs(); }
  });

  /* Stable duplicate-name numbering: a second item with an existing name
   * gets the next number ONCE ("name.png (2)", "(3)") — the number never
   * shifts afterwards, deleting "(2)" leaves "(3)" as "(3)". */
  function attDisplayName(item) {
    return item.name + (item.dupNo && item.dupNo > 1 ? ' (' + item.dupNo + ')' : '');
  }
  function attAssignDupNo(item) {
    var max = 0, any = false;
    $.each(attItems, function (i, it) {
      if (it !== item && it.name === item.name) {
        any = true;
        if (it.dupNo && it.dupNo > max) { max = it.dupNo; }
      }
    });
    item.dupNo = any ? (max >= 1 ? max + 1 : 2) : null;
  }

  function attAdd(opts) {
    var item = {
      id: attNextId++,
      name: opts.name || 'Attachment',
      blob: opts.blob || null,
      src: opts.src || null,      /* object URL, getrecording/serveupload URL or link */
      text: opts.text || null,
      mime: (opts.mime || '').toLowerCase(),
      kind: opts.kind || attKindFor(opts.mime, opts.name || ''),
      pages: opts.pages || null,  /* document: page thumbnails + OCR overlay lines */
      thumb: opts.thumb || null,
      pending: opts.pending || [],
      nextcloud: opts.nextcloud || null,
      note: opts.note || '',      /* annotation space */
      stamps: opts.stamps || [],  /* picture toolbox stamps */
      transcript: opts.transcript || null, /* { language, segments: [{from,to,text,textEn}] } */
      transcriptOriginal: opts.transcriptOriginal || null, /* own timeline of the ORIGINAL recording */
      versions: opts.versions || null,     /* { original, shortened } media URLs */
      processing: !!opts.processing
    };
    if (item.blob && !item.src) { item.src = URL.createObjectURL(item.blob); }
    attItems.push(item);
    /* a new attachment blurs the Categorize button (preview out of date) */
    if (ATT_CONTEXT === 'write' && typeof wqMarkChanged === 'function') { wqMarkChanged(); }
    attAssignDupNo(item);
    renderAttGrid();
    attDisplay(item.id);
    return item;
  }

  /* Uploads are processed right away on the server (abiword, PDF pages,
   * rotation by text, OCR, translation). */
  function attApplyProcessed(item, res) {
    item.processing = false;
    if (res && res.ok) {
      item.kind = (res.kind === 'pdf' || res.kind === 'document') ? 'document' : res.kind;
      if (item.kind === 'audio' || item.kind === 'video' || item.kind === 'image' || item.kind === 'other' || item.kind === 'document') {
        item.src = ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(res.stored);
      }
      /* adopt the server's name (e.g. the screenshot gets
       * "<host>-screenshot.png"): the draft then matches the server item
       * on recall instead of duplicating it under the placeholder name */
      if (res.name) { item.name = res.name; attAssignDupNo(item); }
      item.pages = (res.pages && res.pages.length) ? res.pages : null;
      item.thumb = res.thumb ? ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(res.thumb) : null;
      item.pending = res.pending || [];
      item.nextcloud = res.nextcloud || null;
      item.size = res.size || null;
      /* superfile: html container — files dropped into it are not saved on preview */
      item.superfile = !!res.superfile || (isHtmlItem(item) && /superfile/i.test(item.name || ''));
      if (item.blob && item.src) { URL.revokeObjectURL(item.src); item.blob = null; }
      /* audio/video: the shortened version + both transcripts are prepared
       * in the background — the player shows the pending note and the
       * poller adopts them when uploadstatus.php reports done */
      if (res.mediaBg === 'pending') {
        item.mediaBg = 'pending';
        item.versions = { original: item.src, shortened: null };
        attStartBgPoll(item);
      }
      /* the original language of the document (the always-shown field) */
      if ((it.kind === 'document' || it.kind === 'pdf')
          && (res.ocrLangAsk || res.ocrLanguage)) {
        item.ocrLangAsk = !!res.ocrLangAsk;
        item.ocrConfirmed = !!res.ocrConfirmed;
        item.ocrLanguage = res.ocrLanguage || null;
        item.ocrLanguageName = res.ocrLanguageName || null;
        item.ocrLanguages = res.ocrLanguages || null;
      }
    } else {
      item.pending = [(res && res.error) || 'processing failed'];
    }
    $('#attPasteNote').hide(); /* the paste-row "working" note is done */
    renderAttGrid();
    if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
  }

  /* ---------- background media progress (percent + time left) ----------
   * uploadstatus.php serves {percent, stage, startedAt} while the worker
   * runs. The polls arrive every 5 s; between them the last known rate
   * runs on (capped), so the bar and the time-left move continuously. */
  function attProgInfo(item) {
    var p = item.mediaProgress;
    if (!p || typeof p.percent !== 'number') { return null; }
    var percent = p.percent, rate = 0;
    var now = Date.now();
    if (typeof p.startedAt === 'number' && p.startedAt > 0) {
      var elapsed = Math.max(1, now / 1000 - p.startedAt);
      rate = p.percent / elapsed; /* linear overall estimate */
    }
    /* smooth between the polls, but never cross into "done" */
    if (item._progSeen && item._progSeen.percent <= p.percent) {
      var dt = (now - item._progSeen.at) / 1000;
      percent = Math.min(97, p.percent + rate * dt);
    }
    item._progSeen = { percent: p.percent, at: now };
    var left = null;
    if (rate > 0.0001 && percent < 97) { left = (100 - percent) / rate; }
    function fmtSecs(s) {
      s = Math.max(0, Math.round(s));
      var m = Math.floor(s / 60);
      return m > 0 ? m + ':' + ('0' + (s % 60)).slice(-2) + ' min' : s + ' s';
    }
    return {
      percent: Math.round(percent),
      stage: p.stage || 'processing',
      left: left !== null ? '~' + fmtSecs(left) + ' left' : null
    };
  }
  function attProgCell(item) {
    var info = attProgInfo(item);
    var $cell = $('<div class="attProcessing attProg"></div>');
    if (!info) {
      $cell.text('shortened + transcript: preparing in the background …');
      return $cell;
    }
    $cell.append($('<div class="attProgBar"></div>')
      .append($('<div class="attProgFill"></div>').css('width', info.percent + '%')));
    $cell.append($('<div class="attProgText"></div>')
      .text(info.percent + '% — ' + info.stage + (info.left ? ' — ' + info.left : '')));
    return $cell;
  }
  /* live update without a full re-display: the grid re-renders (cheap),
   * the player's "processing …" note is replaced in place — a running
   * playback is never interrupted by the progress polls */
  function attRenderProgress(item) {
    renderAttGrid();
    var inDisplay = $('#attDisplayArea').data('attId') === item.id;
    if (!inDisplay) { return; }
    var info = attProgInfo(item);
    var $pending = $('#attDisplayArea .pVersionPending');
    if ($pending.length) {
      $pending.text(info
        ? 'Shortened (no pauses) — ' + info.percent + '% — ' + info.stage
        : 'Shortened (no pauses) — processing …');
    }
  }

  /* ---------- background media processing (uploaded audio/video) ----------
   * processupload.php answers right away; uploadmediabg.php (detached
   * worker) builds the shortened version and both whisper timelines. The
   * frontend polls uploadstatus.php until mediaBg leaves pending/running,
   * then adopts the result into the item (player versions + transcripts). */
  function attStartBgPoll(item) {
    if (item._bgPoll) { return; }
    var m = /p=([^&]+)/.exec(item.src || '');
    if (!m) { return; }
    item._bgPoll = setInterval(function () {
      if ($.inArray(item, attItems) === -1) { /* the item was deleted */
        clearInterval(item._bgPoll); item._bgPoll = null; return;
      }
      $.getJSON(ATT_BASE + 'uploadstatus.php?p=' + m[1]).done(function (s) {
        if (!s || !s.ok) { return; }
        if (s.mediaBg === 'pending' || s.mediaBg === 'running') {
          /* progress ({percent, stage, startedAt}) rides along — the
           * grid cell and the player show the bar while waiting */
          item.mediaProgress = s.mediaProgress || null;
          attRenderProgress(item);
          return;
        }
        clearInterval(item._bgPoll); item._bgPoll = null;
        item.mediaBg = s.mediaBg || 'done';
        if (item.mediaBg === 'failed') {
          /* the player and the grid cell show a Retry button for this */
          item.pending = (s.pending && s.pending.length)
            ? s.pending : ['the background media processing failed'];
        }
        if (s.shortened) {
          item.versions = item.versions || { original: item.src, shortened: null };
          item.versions.shortened = ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(s.shortened);
        }
        if (s.transcript && s.transcript.segments && s.transcript.segments.length) {
          item.transcript = s.transcript;
        }
        if (s.transcriptOriginal && s.transcriptOriginal.segments && s.transcriptOriginal.segments.length) {
          item.transcriptOriginal = s.transcriptOriginal;
        }
        item.pending = s.pending || [];
        renderAttGrid();
        if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
      });
    }, 5000);
    /* safety net: stop polling after ~40 minutes whatever happens */
    setTimeout(function () {
      if (item._bgPoll) { clearInterval(item._bgPoll); item._bgPoll = null; }
    }, 40 * 60 * 1000);
  }
  /* a recalled question may still have media processing running on the
   * server — restart the pollers for every pending item */
  function attStartBgPollers() {
    $.each(attItems, function (i, it) {
      /* 'running' too: a recalled question can catch the worker mid-run */
      if ((it.mediaBg === 'pending' || it.mediaBg === 'running') && !it._bgPoll) { attStartBgPoll(it); }
    });
  }

  function processUploadFile(file) {
    if (!ATT_CAN_UPLOAD) { return; }
    var item = attAdd({ name: file.name, blob: file, mime: file.type, processing: true });
    var fd = new FormData();
    fd.append('upload', file, file.name);
    fd.append('name', file.name);
    $.ajax({
      type: 'POST',
      url: ATT_BASE + 'processupload.php',
      data: fd,
      processData: false,
      contentType: false,
      dataType: 'json',
      success: function (res) { attApplyProcessed(item, res); },
      error: function () {
        item.processing = false;
        item.pending = ['processing failed (server error)'];
        renderAttGrid();
      }
    });
  }

  /* Pasted text becomes a styled document: title, paragraphs, lists,
   * converted to PDF on the server and shown in the document viewer with
   * the translation overlay (original language and English). */
  function processPasteText(text, richHtml) {
    if (!ATT_CAN_UPLOAD) { return; }
    var first = '';
    $.each(text.split('\n'), function (i, l) {
      l = $.trim(l);
      if (l && !first) { first = l.slice(0, 48); return false; }
    });
    var item = attAdd({ name: first || 'Pasted text', kind: 'document', processing: true });
    $('#attPasteNote').text('Creating the document "' + (first || 'Pasted text')
      + '" — it appears in the attachment grid below and is converted to PDF with translation.').show();
    var fd = new FormData();
    fd.append('pastetext', text);
    if (richHtml && $.trim(richHtml)) { fd.append('pastehtml', richHtml); } /* rich formatting */
    fd.append('name', first || 'Pasted text');
    $.ajax({
      type: 'POST',
      url: ATT_BASE + 'processupload.php',
      data: fd,
      processData: false,
      contentType: false,
      dataType: 'json',
      success: function (res) { attApplyProcessed(item, res); },
      error: function () {
        item.processing = false;
        item.pending = ['processing failed (server error)'];
        renderAttGrid();
      }
    });
  }

  function attById(id) {
    for (var i = 0; i < attItems.length; i++) { if (attItems[i].id === id) { return attItems[i]; } }
    return null;
  }

  function renderAttGrid() {
    var $grid = $('#attGrid').empty();
    $.each(attItems, function (i, item) { $grid.append(attCell(item)); });
    if (ATT_CAN_UPLOAD) { $grid.append(attTemplateCell()); }
    /* every grid change is part of the remembered question state */
    if (typeof wqDraftStore === 'function') { wqDraftStore(); }
  }

  /* Uploads are locked once the question left the writing process: the
   * answer side hides the upload form (drop area, paste, file selector and
   * the new-attachment cell) — the endpoints refuse anyway. */
  function attHideUploadForm() {
    /* the Select-from-your-device button lives inside #uploadDrop —
     * hiding the drop area hides it too */
    $('#uploadDrop, .mediaPasteRow').each(function () {
      $(this).hide();
    });
    $('#uploadPaste').prop('disabled', true);
    $('#mediaUploadPanel .mediaStatus').first()
      .text('Attachments: the question was sent — the complex is read-only here. Click an attachment to show it enlarged above the grid.');
  }
  function attSetUploadPermission(allowed) {
    ATT_CAN_UPLOAD = !!allowed;
    var $status = $('#mediaUploadPanel .mediaStatus').first();
    if (!ATT_CAN_UPLOAD) {
      attHideUploadForm();
    } else {
      $('#uploadDrop').show();
      $('.mediaPasteRow').show();
      $('#uploadPaste').prop('disabled', false);
      if (attStatusOriginal) { $status.text(attStatusOriginal); }
    }
    renderAttGrid();
  }
  var attStatusOriginal = $('#mediaUploadPanel .mediaStatus').first().text();
  /* the answer side starts read-only until the marker check says otherwise */
  if (ATT_CONTEXT === 'answer') { attHideUploadForm(); }

  /* The empty template cell at the end of the grid: Audio, Video, Create.
   * Create replaces the button row with the app menu; an x closes it. */
  function attTemplateCell() {
    var $cell = $('<div class="attCell attTemplateCell"></div>');
    var $title = $('<div class="attTemplateTitle"></div>').text('New attachment');
    var $row = $('<div class="attTemplateRow"></div>');
    var $menu = $('<div class="attTemplateRow attAppMenu" style="display:none"></div>');
    var $audio = $('<button type="button" class="attTemplateBtn">Audio</button>');
    var $video = $('<button type="button" class="attTemplateBtn">Video</button>');
    var $desktop = $('<button type="button" class="attTemplateBtn" title="Record the screen, a window or a browser tab">Desktop</button>');
    var $upload = $('<button type="button" class="attTemplateBtn" title="Jump up to the upload area">Upload</button>');
    var $create = $('<button type="button" class="attTemplateBtn">Create</button>');
    $audio.on('click', function (e) { e.stopPropagation(); showPanel('mediaAudioPanel'); return false; });
    $video.on('click', function (e) { e.stopPropagation(); showPanel('mediaVideoPanel'); return false; });
    $desktop.on('click', function (e) { e.stopPropagation(); showPanel('mediaDesktopPanel'); return false; });
    $upload.on('click', function (e) {
      e.stopPropagation();
      var el = document.getElementById('mediaUploadPanel');
      if (!el) { return false; }
      el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      $(el).addClass('attJumpTarget');
      setTimeout(function () { $(el).removeClass('attJumpTarget'); }, 1700);
      return false;
    });
    $create.on('click', function (e) {
      e.stopPropagation();
      $row.hide();
      $menu.slideDown(150);
      return false;
    });
    $.each({ Writer: 'writer', Calc: 'calc', Impress: 'impress', Draw: 'draw' }, function (label, app) {
      var $b = $('<button type="button" class="attAppBtn"></button>').text(label);
      $b.on('click', function (e) {
        e.stopPropagation();
        $menu.hide();
        $row.show();
        createOfficeDoc(app);
        return false;
      });
      $menu.append($b);
    });
    var $close = $('<button type="button" class="attAppClose" title="Close the menu">×</button>');
    $close.on('click', function (e) {
      e.stopPropagation();
      $menu.hide();
      $row.show();
      return false;
    });
    $menu.append($close);
    $row.append($audio, $video, $desktop, $upload, $create);
    $cell.append($title, $row, $menu);
    return $cell;
  }

  /* Create: a new office document in the question's Nextcloud folder,
   * opened in Collabora; joins the grid as a cloud attachment. */
  function createOfficeDoc(app) {
    if (!ATT_CAN_UPLOAD) { return; }
    var labels = { writer: 'Writer', calc: 'Calc', impress: 'Impress', draw: 'Draw' };
    var icons = { writer: '📝', calc: '📊', impress: '🖥️', draw: '🖼️' };
    var item = attAdd({
      name: labels[app] + ' — creating …',
      kind: 'cloud', app: app, processing: true
    });
    item.cloudIcon = icons[app];
    renderAttGrid();
    if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
    $.post(ATT_BASE + 'createoffice.php', { app: app }, null, 'json')
      .done(function (res) {
        item.processing = false;
        if (res && res.ok) {
          item.name = res.name;
          attAssignDupNo(item);
          item.nextcloud = res.nextcloud || null;
      item.size = res.size || null;
          item.pending = res.pending || [];
          /* thumbnail from the Nextcloud public preview, if one was made */
          item.thumb = res.thumb ? ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(res.thumb) : null;
          /* local token, used to open the document with a display name */
          item.officeToken = res.token || '';
        } else {
          item.pending = [(res && res.error) || 'creating failed'];
        }
        renderAttGrid();
        if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
      })
      .fail(function () {
        item.processing = false;
        item.pending = ['creating failed (server error)'];
        renderAttGrid();
      });
  }

  /* the template cell is there from the start, before any attachment */
  renderAttGrid();

  function attMark(item, $cell, $dot) {
    item.cat = (item.cat === attActiveCat) ? null : attActiveCat;
    if (item.cat) {
      $cell.addClass('attMarked').css('border-color', attCats[item.cat].color);
      $dot.addClass('attDotMarked').css('background', attCats[item.cat].color);
    } else {
      $cell.removeClass('attMarked').css('border-color', '');
      $dot.removeClass('attDotMarked').css('background', '');
    }
    /* Keep the display-area header in sync when this one is shown. */
    if ($('#attDisplayArea').data('attId') === item.id) { attDisplay(item.id); }
  }

  /* Server-backed? Then removal must ALSO move the files on the server
   * into the question folder's trash (attachmentdelete.php):
   *   cloud/office document  → sidecar token (officeToken)
   *   uploaded attachment    → the stored file behind serveupload.php?p=
   *   recording              → the token behind getrecording.php?f=
   * Client-only items (fresh blobs, plain links) have nothing on disk. */
  function attServerDeleteInfo(item) {
    if (!ATT_CAN_UPLOAD) { return null; }
    if (item.officeToken) {
      return { kind: 'attachment', token: item.officeToken };
    }
    if (item.src && item.src.indexOf('serveupload.php?p=') !== -1) {
      var m = item.src.match(/[?&]p=([^&]+)/);
      if (m) { return { kind: 'attachment', stored: decodeURIComponent(m[1].replace(/\+/g, '%20')) }; }
    }
    var vsrc = (item.versions && (item.versions.original || item.versions.shortened)) || null;
    if (vsrc && vsrc.indexOf('getrecording.php?f=') !== -1) {
      var mv = vsrc.match(/[?&]f=([^&]+)/);
      if (mv) {
        var f = decodeURIComponent(mv[1].replace(/\+/g, '%20'));
        return { kind: 'recording', token: f.replace(/-(original|shortened)\.[A-Za-z0-9]+$/i, '') };
      }
    }
    return null;
  }

  function attCell(item) {
    var $cell = $('<div class="attCell" data-id="' + item.id + '"></div>');
    var $body = $('<div class="attCellBody"></div>');
    var $name = $('<div class="attCellName"></div>').text(attDisplayName(item));
    var $dot = $('<button type="button" class="attDot" title="Mark with the chosen color"></button>');
    /* only the writing process may remove — the answer zone / a sent
     * question is closed (serveupload policy), so no × there at all */
    var $remove = ATT_CAN_UPLOAD
      ? $('<button type="button" class="attRemove" title="Remove attachment (goes to the question folder\'s trash)">×</button>')
      : null;

    if (item.kind === 'audio') {
      $body.append(attMiniPlayer(item));
    } else if (item.kind === 'video') {
      if (item.thumb) {
        /* the poster frame instead of loading the whole video into the
         * cell — the ▶ badge opens the player enlarged above the grid */
        var $t = $('<img class="attCellImage" alt="">').prop('src', item.thumb + attZoneSuffix(item.thumb));
        var $badge = $('<button type="button" class="attVideoBadge" title="Play enlarged above the grid">▶</button>');
        $badge.on('click', function (e) {
          e.stopPropagation();
          attDisplay(item.id);
          return false;
        });
        $body.append($t, $badge);
      } else if (item.src) {
        var $v = $('<video class="attCellVideo" muted playsinline preload="metadata"></video>').prop('src', item.src);
        attRegisterMedia($v[0], item);
        var $badge2 = $('<button type="button" class="attVideoBadge" title="Play here">▶</button>');
        $badge2.on('click', function (e) {
          e.stopPropagation();
          if ($v[0].paused) { $v[0].play(); $badge2.text('❚❚'); } else { $v[0].pause(); $badge2.text('▶'); }
          return false;
        });
        $v.on('ended', function () { $badge2.text('▶'); });
        $body.append($v, $badge2);
      } else {
        $body.append($('<div class="attCellIcon" style="font-size:40px">🎬</div>'));
      }
      if (item.processing) {
        $body.append($('<div class="attProcBadge"></div>').text('whisper transcribing …'));
      }
    } else if (item.kind === 'document' && (item.thumb || (item.pages && item.pages.length))) {
      var pageUrl = item.thumb || (ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(item.pages[0].urls.jpg));
      pageUrl += attZoneSuffix(pageUrl);
      $body.append($('<img class="attCellImage" alt="">').prop('src', pageUrl));
    } else if (item.kind === 'cloud') {
      /* office document created in the Nextcloud question folder:
       * live thumbnail if one exists, otherwise the app icon */
      if (item.officeToken) {
        var $timg = $('<img class="attCellImage" alt="">')
          .prop('src', attCloudThumbUrl(item, false));
        if (item.thumb) { $timg.on('error', function () { $timg.prop('src', item.thumb); }); }
        $body.append($timg);
      } else if (item.thumb) {
        $body.append($('<img class="attCellImage" alt="">').prop('src', item.thumb));
      } else {
        $body.append($('<div class="attCloudIcon"></div>').text(item.cloudIcon || '☁️'));
      }
    } else if (item.kind === 'image') {
      $body.append($('<img class="attCellImage" alt="">').prop('src', item.src));
    } else if (item.kind === 'text' || item.kind === 'link') {
      $body.append($('<div class="attCellText"></div>').text(
        item.kind === 'link' ? item.src : (item.text || '').slice(0, 120)));
    } else {
      $body.append('<div class="attCellIcon">📄</div>');
    }

    if (item.processing) {
      $body.append('<div class="attProcessing">… processing on the server</div>');
    } else if (item.mediaBg === 'pending' || item.mediaBg === 'running') {
      /* audio/video: the shortened version + transcripts are being built
       * in the background — percent + stage + time left while waiting */
      $body.append(attProgCell(item));
    } else if (item.pending && item.pending.length) {
      /* details come as a description overlay in the display area */
      $body.append($('<div class="attPendingNote" title="Click the attachment for details">⚠ info</div>'));
      if (typeof item._retryRec === 'function' || item.mediaBg === 'failed') {
        $body.append(attRetryBtn(item, '↻ Retry'));
      }
    }

    if (item.cat) {
      $cell.addClass('attMarked').css('border-color', attCats[item.cat].color);
      $dot.addClass('attDotMarked').css('background', attCats[item.cat].color);
    }

    $dot.on('click', function (e) { e.stopPropagation(); attMark(item, $cell, $dot); return false; });
    /* $remove is null in the answer context (a sent question is closed —
     * no × button, no delete) */
    if ($remove) { $remove.on('click', function (e) {
      e.stopPropagation();
      /* server side first: files + metadata move to the question folder's
       * trash; the reader never lists trash, so it stays gone on recall */
      var del = attServerDeleteInfo(item);
      if (del) {
        $.post(ATT_BASE + 'attachmentdelete.php', del).fail(function () {
          /* grid cell is gone client-side anyway; tell the user the server
           * copy survived (it will be back on recall) */
          $('<div class="textdiv attDeleteFail"></div>')
            .text('The attachment could not be moved to the trash on the server (it stays in the question for now).')
            .insertBefore('#attDisplayArea');
          setTimeout(function () { $('.attDeleteFail').fadeOut(function () { $(this).remove(); }); }, 6000);
        });
      }
      if (item.blob && item.src) { URL.revokeObjectURL(item.src); }
      attItems = $.grep(attItems, function (x) { return x.id !== item.id; });
      /* a removed attachment blurs the Categorize button (preview out of date) */
      if (ATT_CONTEXT === 'write' && typeof wqMarkChanged === 'function') { wqMarkChanged(); }
      if ($('#attDisplayArea').data('attId') === item.id) {
        $('#attDisplayArea').empty()
          .append('<div class="attDisplayEmpty">Choose an attachment below to show it here enlarged.</div>')
          .removeData('attId');
      }
      renderAttGrid();
      /* persist the removal into the local draft at once, so a deleted
       * item cannot ghost back in on the next recall */
      if (typeof wqDraftStore === 'function') { wqDraftStore(); }
      return false;
    });
    }
    $cell.on('click', function () { attDisplay(item.id); });
    if ($remove) { $cell.append($remove); }
    $cell.append($body, $name, $dot);
    return $cell;
  }

  /* Mini player for the DIN A grid cells */
  function attMiniPlayer(item) {
    var $p = $('<div class="attMini"></div>');
    var $btn = $('<button type="button" class="attMiniPlay" title="Play">▶</button>');
    var $time = $('<div class="attMiniTime">0:00</div>');
    var $seek = $('<input type="range" class="attMiniSeek" min="0" max="1000" value="0">');
    var audio = new Audio(item.src);
    attRegisterMedia(audio, item);
    $btn.on('click', function (e) {
      e.stopPropagation();
      if (audio.paused) { audio.play(); } else { audio.pause(); }
      return false;
    });
    audio.addEventListener('play', function () { $btn.text('❚❚'); });
    audio.addEventListener('pause', function () { $btn.text('▶'); });
    audio.addEventListener('timeupdate', function () {
      $time.text(fmtTime(audio.currentTime));
      if (isFinite(audio.duration) && audio.duration > 0) {
        $seek.val(Math.round(audio.currentTime / audio.duration * 1000));
      }
    });
    audio.addEventListener('loadedmetadata', function () {
      $time.text('0:00 / ' + fmtTime(audio.duration));
    });
    $seek.on('click', function (e) { e.stopPropagation(); });
    $seek.on('input', function () {
      if (isFinite(audio.duration)) { audio.currentTime = this.value / 1000 * audio.duration; }
    });
    var $vol = $('<input type="range" class="attMiniVol" min="0" max="100" title="Volume">')
      .val(Math.round(attVolumeFor(item) * 100));
    audio.volume = attVolumeFor(item);
    audio._attVolKey = attVolumeKey(item); /* per-file volume binding */
    $vol[0]._attVolKey = audio._attVolKey;
    $vol.on('input', function () { attSetFileVolume(item, this.value / 100); });
    $vol.on('click', function (e) { e.stopPropagation(); });
    $p.append($btn, $time, $seek, $vol,
      $('<span class="attMiniVolPct"></span>').text(Math.round(attVolumeFor(item) * 100) + '%'));
    return $p;
  }

  /* Display-area above the grid: the chosen attachment, enlarged */

  /* Friendly descriptions instead of raw server messages */
  function attPendingDesc(item) {
    var msgs = (item.pending || []).map(function (m) { return String(m); });
    var out = [];
    $.each(msgs, function (i, m) {
      if (/nextcloud file id/i.test(m)) {
        out.push('The attachment is stored here and fully usable. It is also in your Nextcloud question folder — only the direct Collabora link could not be read, so "Open in Nextcloud" opens the folder instead.');
      } else if (/upload to nextcloud/i.test(m)) {
        out.push('The attachment is stored here and fully usable. The copy into your Nextcloud question folder did not succeed, so it stays local for now.');
      } else if (/credentials/i.test(m)) {
        out.push('The attachment is stored here and fully usable. Nextcloud is currently not reachable with the stored access data, so nothing was copied there.');
      } else if (/processing failed/i.test(m)) {
        out.push('This attachment could not be processed automatically. It is kept as a plain file — you can still view or play it here.');
      } else {
        out.push(m);
      }
    });
    return out;
  }

  /* The description overlay: a readable panel over the display area */
  function attShowDescOverlay($area, texts) {
    $area.find('.attDescOverlay').remove();
    var $ov = $('<div class="attDescOverlay"></div>');
    var $box = $('<div class="attDescBox"></div>');
    $box.append($('<div class="attDescTitle"></div>').text('Please note'));
    $.each(texts, function (i, t) { $box.append($('<div class="attDescLine"></div>').text(t)); });
    var $ok = $('<button type="button" class="attDescOk"></button>').text('Understood');
    $ok.on('click', function (e) { e.stopPropagation(); $ov.remove(); return false; });
    $box.append($ok);
    $ov.append($box);
    $area.append($ov);
  }

  /* Original language of a document (write side): the field is ALWAYS
   * there for documents — no confirm question, no result dialog. Changing
   * the language re-recognizes all pages with that language and rebuilds
   * the English overlay; the select stays locked until the result has
   * arrived, so attempts run strictly one after another (unlimited). */
  function attOcrLangRow($area, item) {
    if (ATT_CONTEXT !== 'write' || !item.pages || !item.pages.length) { return; }
    $area.find('.attOcrLangRow').remove();
    var detectedCode = item.ocrLanguage || null;
    var detectedName = item.ocrLanguageName || null;
    var $row = $('<div class="attOcrLangRow"></div>');
    $row.append($('<span class="attOcrLangLabel"></span>').text('Original language:'));
    function attStoredOf(it) {
      var m = /p=([^&]+)/.exec(it.src || '');
      return m ? decodeURIComponent(m[1]) : '';
    }
    var $toggle = $('<button type="button" class="attOcrToggle" title="Original language of the document — changing it re-recognizes the text"></button>');
    var FALLBACK = { deu: 'German', eng: 'English', fra: 'French', spa: 'Spanish',
      ita: 'Italian', por: 'Portuguese', nld: 'Dutch', rus: 'Russian', pol: 'Polish' };
    var langs = {};           /* code -> display name */
    var current = detectedCode || null;
    var $panel = $('<div class="attDocLangsPanel attOcrLangPanel"></div>').hide();
    var $status = $('<span class="attOcrStatus"></span>');
    if (item.ocrLangAsk && !item.ocrConfirmed && detectedName) {
      $status.text('detected: ' + detectedName);
    }
    function cleanName(name) { return String(name).replace(' (downloaded on use)', ''); }
    function refreshToggle() {
      $toggle.empty();
      if (current && langs[current]) {
        var $f = attFlagImg(current);
        if ($f) { $toggle.append($f); }
        $toggle.append($('<span class="attDocLangName"></span>').text(cleanName(langs[current])));
      } else if (detectedName) {
        $toggle.append($('<span class="attDocLangName"></span>').text(detectedName));
      } else {
        $toggle.append($('<span class="attDocLangName"></span>').text('choose language …'));
      }
    }
    function sortedCodes() {
      return Object.keys(langs).sort(function (a, b) {
        return cleanName(langs[a]).localeCompare(cleanName(langs[b]));
      });
    }
    function buildPanel() {
      $panel.empty();
      $.each(sortedCodes(), function (i, code) {
        var name = cleanName(langs[code]);
        var $opt = $('<button type="button" class="attDocLangOpt"></button>')
          .attr('data-code', code)
          .toggleClass('marked', code === current);
        var $flag = attFlagImg(code);
        if ($flag) { $opt.append($flag); }
        $opt.append($('<span class="attDocLangName"></span>').text(name));
        $opt.on('click', function (e) {
          e.stopPropagation();
          chooseLang(code, name);
          return false;
        });
        $panel.append($opt);
      });
    }
    function fillLangs(map) {
      langs = {};
      $.each(map, function (code, name) { langs[code] = name; });
      refreshToggle();
      buildPanel();
    }
    var busy = false;
    function chooseLang(lang, name) {
      if (!lang || busy) { return false; }
      closePanel();
      busy = true;
      $toggle.prop('disabled', true);
      $status.text('Recognizing text in ' + name + ' …');
      $.post(ATT_BASE + 'reocr.php', { stored: attStoredOf(item), language: lang })
        .done(function (res) {
          if (res && res.ok) {
            item.pages = (res.pages && res.pages.length) ? res.pages : item.pages;
            item.pending = res.pending || [];
            item.ocrLanguage = res.ocrLanguage || lang;
            item.ocrLanguageName = res.ocrLanguageName || null;
            item.ocrConfirmed = true;
            item.ocrLangAsk = false;
            renderAttGrid();
            attDisplay(item.id);
            /* already-recognized language: the saved overlay came back
             * instantly (no second OCR, no second translation) */
            if (res.cached) { $status.text('saved result — shown instantly'); }
            /* no result dialog: the overlay in the pages speaks for itself */
          } else {
            busy = false;
            $toggle.prop('disabled', false);
            $status.text((res && res.error) || 'the text recognition failed — please try again');
          }
        })
        .fail(function () {
          busy = false;
          $toggle.prop('disabled', false);
          $status.text('the text recognition failed (server error) — please try again');
        });
      return false;
    }
    function closePanel() {
      $panel.hide().detach();
      $(window).off('scroll.attOcrLang resize.attOcrLang');
    }
    var langsFetched = false;
    $toggle.on('click', function (e) {
      e.stopPropagation();
      if (busy) { return false; }
      if ($panel.is(':visible')) { closePanel(); return false; }
      buildPanel();
      attOpenLangPanel($toggle, $panel, 'attOcrLang', closePanel);
      if (!langsFetched) {
        langsFetched = true;
        $.getJSON(ATT_BASE + 'reocr.php?mode=languages').done(function (d) {
          if (!d || !d.ok || !d.languages) { return; }
          var map = {};
          $.each(d.languages, function (i, l) { map[l.code] = l.name + (l.installed ? '' : ' (downloaded on use)'); });
          fillLangs(map);
        });
      }
      return false;
    });
    $(document).off('click.attOcrLang').on('click.attOcrLang', closePanel);
    if (item.ocrLanguages && !$.isEmptyObject(item.ocrLanguages)) {
      fillLangs(item.ocrLanguages);
    } else {
      fillLangs(FALLBACK);
    }
    $row.append($toggle);
    $row.append($status);
    $area.append($row);
  }

  /* Languages used in a document (write side): a custom drop-down where
   * each of the main languages can be marked ("used in this document")
   * or unmarked. The marks are stored in the attachment sidecar
   * (doclangs.php) and ride along to the answer system, where they are
   * shown read-only. */
  function attDocLangsRow($area, item) {
    if (ATT_CONTEXT !== 'write' || !item.pages || !item.pages.length) { return; }
    $area.find('.attDocLangsRow').remove();
    item.docLangs = $.isArray(item.docLangs) ? item.docLangs : [];
    function attStoredOf(it) {
      var m = /p=([^&]+)/.exec(it.src || '');
      return m ? decodeURIComponent(m[1]) : '';
    }
    var $row = $('<div class="attDocLangsRow"></div>');
    $row.append($('<span class="attOcrLangLabel"></span>').text('Languages in document:'));
    var $toggle = $('<button type="button" class="attDocLangsToggle" title="Mark the languages used in this document"></button>');
    function namesOf(codes) {
      var out = [];
      $.each(codes, function (i, c) { out.push(ATT_DOC_LANG_NAMES[c] || c); });
      return out;
    }
    function refreshToggle() {
      $toggle.text(item.docLangs.length ? namesOf(item.docLangs).join(', ') : 'mark languages …');
      $toggle.toggleClass('hasMarks', item.docLangs.length > 0);
    }
    var $panel = $('<div class="attDocLangsPanel"></div>').hide();
    /* alphabetical order, the marked languages on top — easier to find */
    function sortedLangs() {
      var arr = [];
      $.each(ATT_DOC_LANG_NAMES, function (code, name) { arr.push([code, name]); });
      arr.sort(function (a, b) {
        var am = item.docLangs.indexOf(a[0]) !== -1 ? 0 : 1;
        var bm = item.docLangs.indexOf(b[0]) !== -1 ? 0 : 1;
        return am !== bm ? am - bm : a[1].localeCompare(b[1]);
      });
      return arr;
    }
    function buildPanel() {
      $panel.empty();
      /* header: count of marked languages + a Done button */
      var $head = $('<div class="attDocLangsHead"></div>');
      function refreshHead() {
        $head.empty().append(
          $('<span class="attDocLangsCount"></span>')
            .text(item.docLangs.length ? item.docLangs.length + ' marked' : 'no languages marked'),
          $('<button type="button" class="attDocLangsDone">Done</button>')
            .on('click', function (e) { e.stopPropagation(); closePanel(); return false; }));
      }
      refreshHead();
      $panel.append($head);
      $.each(sortedLangs(), function (i, pair) {
        var code = pair[0], name = pair[1];
        var marked = item.docLangs.indexOf(code) !== -1;
        var $opt = $('<button type="button" class="attDocLangOpt"></button>')
          .toggleClass('marked', marked)
          .attr('data-code', code);
        var $flag = attFlagImg(code);
        if ($flag) { $opt.append($flag); }
        $opt.append($('<span class="attDocLangName"></span>').text(name));
        $opt.on('click', function (e) {
          e.stopPropagation();
          var idx = item.docLangs.indexOf(code);
          if (idx === -1) { item.docLangs.push(code); } else { item.docLangs.splice(idx, 1); }
          refreshToggle();
          $opt.toggleClass('marked', item.docLangs.indexOf(code) !== -1);
          refreshHead();
          $.post(ATT_BASE + 'doclangs.php', {
            stored: attStoredOf(item), langs: JSON.stringify(item.docLangs)
          }).fail(function () {
            /* offline: the marks stay in the draft, the sidecar catches up */
          });
          return false;
        });
        $panel.append($opt);
      });
    }
    refreshToggle();
    function closePanel() {
      $panel.hide().detach();
      $(window).off('scroll.attDocLangs resize.attDocLangs');
    }
    $toggle.on('click', function (e) {
      e.stopPropagation();
      if ($panel.is(':visible')) { closePanel(); return false; }
      buildPanel();
      attOpenLangPanel($toggle, $panel, 'attDocLangs', closePanel);
      return false;
    });
    $(document).off('click.attDocLangs').on('click.attDocLangs', closePanel);
    $row.append($toggle);
    $area.append($row);
  }

  /* read-only info line (answer side): the languages marked in the
   * question zone, shown under the document viewer */
  function attDocLangsInfo($area, item) {
    if (ATT_CONTEXT === 'write' || !item.docLangs || !item.docLangs.length) { return; }
    $area.find('.attDocLangsInfo').remove();
    var names = [];
    $.each(item.docLangs, function (i, c) { names.push(ATT_DOC_LANG_NAMES[c] || c); });
    $area.append($('<div class="attDocLangsInfo"></div>').text('Languages in document: ' + names.join(', ')));
  }
  var ATT_DOC_LANG_NAMES = {
    deu: 'German', eng: 'English', fra: 'French', spa: 'Spanish',
    ita: 'Italian', por: 'Portuguese', nld: 'Dutch', rus: 'Russian', pol: 'Polish',
    ukr: 'Ukrainian', tur: 'Turkish', ces: 'Czech', swe: 'Swedish', dan: 'Danish',
    nor: 'Norwegian', fin: 'Finnish', ell: 'Greek', hun: 'Hungarian', ron: 'Romanian',
    ara: 'Arabic', heb: 'Hebrew', chi_sim: 'Chinese', jpn: 'Japanese',
    kor: 'Korean', hin: 'Hindi'
  };
  var ATT_DOC_LANG_FLAGS = {
    deu: 'de', eng: 'gb', fra: 'fr', spa: 'es', ita: 'it', por: 'pt',
    nld: 'nl', rus: 'ru', pol: 'pl', ukr: 'ua', tur: 'tr', ces: 'cz',
    swe: 'se', dan: 'dk', nor: 'no', fin: 'fi', ell: 'gr', hun: 'hu',
    ron: 'ro', ara: 'sa', heb: 'il', chi_sim: 'cn', jpn: 'jp',
    kor: 'kr', hin: 'in',
    /* second wave (tested argos pairs; epo/eus have no flag — the option
     * shows without one) */
    bul: 'bg', est: 'ee', slk: 'sk', slv: 'si', lav: 'lv', lit: 'lt',
    vie: 'vn', ind: 'id', cat: 'ad', fas: 'ir', gle: 'ie', glg: 'es',
    kir: 'kg', sqi: 'al', tha: 'th', urd: 'pk', chi_tra: 'tw'
  };
  function attFlagImg(code) {
    var cc = ATT_DOC_LANG_FLAGS[code];
    if (!cc) { return null; }
    return $('<img class="attFlag" alt="" src="' + ATT_BASE + 'flags/fl-' + cc + '.png">');
  }
  /* opens a language panel under its toggle button, attached to <body>
   * (the display area has overflow:hidden and would clip it) — centered
   * below the toggle, flipped upwards near the viewport bottom, clamped
   * to the document; a scroll or resize closes it */
  function attOpenLangPanel($toggle, $panel, ns, closeFn) {
    $panel.appendTo('body').css({ visibility: 'hidden', display: 'block' });
    var off = $toggle.offset();
    var pw = $panel.outerWidth(), ph = $panel.outerHeight();
    var top = off.top + $toggle.outerHeight() + 4;
    if (top + ph > $(window).scrollTop() + $(window).height() - 8) {
      top = Math.max(8, off.top - ph - 4);
    }
    var left = off.left + $toggle.outerWidth() / 2 - pw / 2;
    left = Math.max(8, Math.min(left, $(document).width() - pw - 8));
    $panel.css({ top: top + 'px', left: left + 'px', visibility: 'visible' });
    $(window).off('scroll.' + ns + ' resize.' + ns)
      .on('scroll.' + ns + ' resize.' + ns, closeFn);
  }

  function attDisplay(id) {
    var item = attById(id);
    /* switching the shown attachment always stops the previous playback */
    attPauseAllMedia();
    /* a click-armed symbol belongs to the attachment being left */
    if (attArmedStamp) { attArmedStamp.$tool.removeClass('attToolArmed'); attArmedStamp = null; }
    var $area = $('#attDisplayArea').empty().data('attId', item ? id : null);
    var $tb = $('#attToolboxRow').empty().hide();
    var $anno = $('#attAnnoBox');
    if (!item) {
      $area.append('<div class="attDisplayEmpty">Choose an attachment below to show it here enlarged.</div>');
      $anno.hide();
      return;
    }
    var catText = item.cat ? ' — marked: ' + item.cat : '';
    $area.append($('<div class="attDisplayHead"></div>').text(attDisplayName(item) + catText));

    if (item.kind === 'document' && item.pages && item.pages.length) {
      renderDocViewer($area, item);
      /* the original-language field (write side): pick the language —
       * reocr.php re-recognizes the pages */
      attOcrLangRow($area, item);
      /* mark the languages used in the document (write side); the answer
       * side shows them read-only */
      attDocLangsRow($area, item);
      attDocLangsInfo($area, item);
    } else if (item.kind === 'audio' || item.kind === 'video') {
      /* custom player (speeds, version switch) with the transcript bound to it */
      $area.append(attMediaPlayer(item));
    } else if (item.kind === 'image') {
      var $picBox = $('<div class="attPicBox"></div>');
      $picBox.append($('<img class="attDisplayImage" alt="">').prop('src', item.src));
      $.each(item.stamps, function (i, st) {
        if ((st.page || 0) !== 0) { return; }
        if (!attStampsVisible()) { return; }
        var $st = $('<div class="attStamp"></div>').text(st.glyph)
          .css({ left: st.x + '%', top: st.y + '%', color: st.color });
        if (ATT_CONTEXT === 'write') {
          $st.attr('title', 'Click to remove');
          $st.on('click', function (e) {
            e.stopPropagation();
            item.stamps.splice(i, 1);
            attSaveStamps(item);
            attDisplay(item.id);
            return false;
          });
        }
        $picBox.append($st);
      });
      attBindStampPlacement($picBox, item);
      $area.append($picBox);
    } else if (item.kind === 'text') {
      $area.append($('<div class="attDisplayText"></div>').text(item.text || ''));
    } else if (item.kind === 'link') {
      $area.append($('<div class="attDisplayText"></div>').append(
        $('<a></a>').attr('href', item.src).attr('target', '_blank').text(item.src)));
    } else if (item.kind === 'cloud') {
      /* Collabora document: thumbnail, then open it right here —
       * directly in Collabora with an optional display name */
      var $cloud = $('<div class="attCloudView"></div>');
      if (item.officeToken || item.thumb) {
        var $cthumb = $('<img class="attCloudThumb" alt="">')
          .prop('src', item.officeToken ? attCloudThumbUrl(item, true) : item.thumb);
        if (item.officeToken && item.thumb) {
          $cthumb.on('error', function () { $cthumb.prop('src', item.thumb); });
        }
        $cloud.append($cthumb);
      } else {
        $cloud.append($('<div class="attCloudIcon" style="font-size:56px"></div>').text(item.cloudIcon || '☁️'));
      }
      if (item.nextcloud) {
        var $btnRow = $('<div class="pRow attCloudBtns"></div>');
        $btnRow.append($('<button type="button" class="attCloudOpen attCloudOpenBig" title="Open the office document here with Collabora">Open here</button>')
          .on('click', function () {
            var $btn = $(this).prop('disabled', true).text('Opening …');
            $.post(ATT_BASE + 'officeopen.php', {
              token: item.officeToken || ''
            }, null, 'json')
              .done(function (res) {
                if (res && res.ok && res.coolUrl) {
                  $cloud.empty();
                  /* Zoom bar + scaled wrapper: CSS3 transform shrinks the
                   * Collabora UI until it fits the display area */
                  var $zOut = $('<span class="attZoomVal"></span>');
                  var $wrap = $('<div class="attOfficeWrap"></div>');
                  var $scaler = $('<div class="attOfficeScaler"></div>');
                  var frameName = 'collabora-frame-' + item.id;
                  var $frame = $('<iframe class="attOfficeFrame" allow="clipboard-read; clipboard-write; fullscreen">')
                    .prop('name', frameName);
                  $scaler.append($frame);
                  $wrap.append($scaler);

                  var applyZoom = function () {
                    var w = $wrap.width() || 800, h = $wrap.height() || 500;
                    $scaler.css({
                      width: (w / attOfficeZoom) + 'px',
                      height: (h / attOfficeZoom) + 'px',
                      transform: 'scale(' + attOfficeZoom + ')'
                    });
                    $zOut.text(Math.round(attOfficeZoom * 100) + '%');
                  };
                  var fitZoom = function () {
                    /* shrink until the Collabora UI (~1000×640 reference)
                     * fits into the wrapper */
                    var w = $wrap.width() || 800, h = $wrap.height() || 500;
                    attOfficeZoom = Math.max(0.4, Math.min(1, w / 1000, h / 640));
                    applyZoom();
                  };
                  var $bar = $('<div class="attOfficeBar"></div>').append(
                    $('<button type="button" class="attZoomBtn" title="Zoom out">−</button>').on('click', function () {
                      attOfficeZoom = Math.max(0.4, Math.round(attOfficeZoom * 10 - 1) / 10);
                      applyZoom();
                      return false;
                    }),
                    $zOut,
                    $('<button type="button" class="attZoomBtn" title="Zoom in">+</button>').on('click', function () {
                      attOfficeZoom = Math.min(1.5, Math.round(attOfficeZoom * 10 + 1) / 10);
                      applyZoom();
                      return false;
                    }),
                    $('<button type="button" class="attZoomBtn" title="Shrink the editor until it fits">Fit</button>').on('click', function () {
                      fitZoom();
                      return false;
                    }),
                    $('<button type="button" class="attZoomBtn attZoomFull" title="Fullscreen">⛶</button>').on('click', function () {
                      if (document.fullscreenElement) { document.exitFullscreen(); }
                      else if ($wrap[0].requestFullscreen) { $wrap[0].requestFullscreen(); }
                      return false;
                    }));

                  $cloud.append($('<div class="attOfficeHint"></div>').html(
                    (res.name ? 'You are in as “' + $('<span>').text(res.name).html() + '”. ' : '') +
                    'Use the zoom buttons if the editor does not fit — “Fit” sizes it automatically.'));
                  $cloud.append($bar, $wrap);

                  $(window).off('resize.attZoom').on('resize.attZoom', applyZoom);
                  $(document).off('fullscreenchange.attZoom').on('fullscreenchange.attZoom', applyZoom);

                  /* size the frame first, then POST the token into it */
                  fitZoom();
                  var $form = $('<form method="POST" style="display:none">')
                    .attr('action', res.coolUrl)
                    .attr('target', frameName);
                  $form.append($('<input type="hidden" name="access_token">').val(res.accessToken || ''));
                  $form.append($('<input type="hidden" name="access_token_ttl">').val(res.accessTokenTtl || 0));
                  $cloud.append($form);
                  $form.trigger('submit');

                  /* Collabora postMessage handshake: announce the host so
                   * the editor starts processing commands, then hide the
                   * sidebar as soon as the editor UI reports in — so it
                   * loads without the sidebar at startup */
                  var officeWin = $frame[0].contentWindow;
                  var officeMsg = function (id) {
                    try {
                      officeWin.postMessage(JSON.stringify({ MessageId: id }), window.location.origin);
                    } catch (e) {}
                  };
                  var officeSawEditor = false;
                  $(window).off('message.attOffice').on('message.attOffice', function (ev) {
                    var e2 = ev.originalEvent;
                    if (!officeWin || officeSawEditor || e2.source !== officeWin) { return; }
                    officeSawEditor = true;
                    officeMsg('Hide_Sidebar');
                    /* once more in case the sidebar finishes initializing late */
                    setTimeout(function () { if (officeWin) { officeMsg('Hide_Sidebar'); } }, 800);
                  });
                  [300, 900, 1800].forEach(function (ms) {
                    setTimeout(function () {
                      if (officeWin && !officeSawEditor) { officeMsg('Host_PostmessageReady'); }
                    }, ms);
                  });
                  /* fallback if the editor never sends a parent message */
                  setTimeout(function () {
                    if (officeWin && !officeSawEditor) {
                      officeMsg('Host_PostmessageReady');
                      officeMsg('Hide_Sidebar');
                    }
                  }, 4000);
                } else {
                  $btn.prop('disabled', false).text('Open here');
                  item.pending = [(res && res.error) || 'opening failed'];
                  attShowDescOverlay($area, attPendingDesc(item));
                }
              })
              .fail(function () {
                $btn.prop('disabled', false).text('Open here');
                attShowDescOverlay($area, ['The office document could not be opened (server error). Please try again.']);
              });
            return false;
          }));
        $cloud.append($btnRow);
      } else if (item.processing) {
        $cloud.append($('<div class="attDisplayText"></div>').text('The document is being created …'));
      }
      $area.append($cloud);
    } else if (item.kind === 'document') {
      /* pages failed, but the functions stay available: translation (as
       * soon as text exists) and open in the office app */
      var $bar2 = $('<div class="attPageBar"></div>');
      var $tbtn2 = $('<button type="button" class="attOverlayBtn"></button>').text('Text: off');
      $tbtn2.on('click', function () {
        attShowDescOverlay($area, ['This document has no recognized text yet, so there is nothing to show or translate. It was probably not readable as text (scanned without OCR, or an unsupported format).']);
        return false;
      });
      $bar2.append($tbtn2);
      if (item.nextcloud) {
        $bar2.append($('<a class="attNcBtn" target="_blank" rel="noopener"></a>')
          .attr('href', item.nextcloud).text('Open in Nextcloud'));
      }
      if (item.processing) {
        $area.append($bar2,
          $('<div class="attDisplayText"></div>')
            .text('The document is being processed — the pages appear here in a moment.'));
      } else {
        $area.append($bar2,
          $('<div class="attDisplayText"></div>').text('The document could not be prepared as pages.'));
      }
    } else if (isHtmlItem(item)) {
      /* uploaded .html: NOT loaded automatically — a placeholder with a
       * full-width "pull html" lever asks for confirmation first; only
       * pulling the lever loads the sandboxed frame */
      attHtmlPlaceholder(item);
    } else {
      $area.append('<div class="attCellIcon" style="font-size:44px">📄</div>',
        $('<div class="attDisplayText"></div>').text(item.mime || 'file'));
    }

    /* Description overlay for pending notes, instead of raw messages */
    if (item.pending && item.pending.length) {
      attShowDescOverlay($area, attPendingDesc(item));
    }

    /* Toolbox below pictures and document pages: three arrows, three
     * circles, three question-marks — drag them onto the picture.
     * Answer zone: no drag toolbox — a button shows/hides the bearer's
     * placed symbols instead. */
    if ((item.kind === 'image' && item.src) || (item.kind === 'document' && item.pages && item.pages.length)) {
      if (ATT_CONTEXT === 'write') {
        buildAttToolbox($tb, item);
        $tb.show();
      } else if (item.stamps && item.stamps.length) {
        $tb.empty().append(
          $('<button type="button" class="attTool attToolToggle"></button>')
            .text((attStampsHidden ? 'Show' : 'Hide') + ' symbols (' + item.stamps.length + ')')
            .attr('title', 'The question bearer placed annotation symbols on this attachment')
            .on('click', function () {
              attStampsHidden = !attStampsHidden;
              attDisplay($('#attDisplayArea').data('attId'));
              return false;
            }));
        $tb.show();
      }
    }

    /* Annotation space below every attachment */
    attSetNote(item);
    $anno.show();
  }

  /* Document viewer: page thumbnails (pagination), page image and the OCR
   * text as an overlay in the original language and in English. */
  function renderDocViewer($area, item) {
    /* page and overlay mode survive re-renders (e.g. after stamp drop) */
    var state = { page: item._curPage || 0, overlay: item._overlayMode || 0 };
    var $bar = $('<div class="attPageBar"></div>');
    var $overlayBtn = $('<button type="button" class="attOverlayBtn"></button>');
    $overlayBtn.on('click', function () {
      state.overlay = (state.overlay + 1) % 3;
      item._overlayMode = state.overlay;
      renderPage();
      return false;
    });
    $bar.append($overlayBtn);
    /* OCR text is mouse-selectable on the page; this button copies it */
    var $copyBtn = $('<button type="button" class="attOverlayBtn attCopySel" disabled title="Copy the selected text from the page">Copy</button>');
    $copyBtn.on('click', function () {
      var txt = (window.getSelection ? String(window.getSelection()) : '').trim();
      if (!txt) { return false; }
      var done = function () {
        $copyBtn.text('Copied ✓').prop('disabled', true);
        setTimeout(function () { $copyBtn.text('Copy').prop('disabled', true); }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(txt).then(done, function () { done(); });
      } else {
        var $ta = $('<textarea>').val(txt).css({ position: 'fixed', opacity: 0 }).appendTo('body');
        $ta[0].select();
        try { document.execCommand('copy'); } catch (e) {}
        $ta.remove();
        done();
      }
      return false;
    });
    $bar.append($copyBtn);
    $area.append($bar);

    var $view = $('<div class="attPageView"></div>');
    $area.append($view);

    var $pager = $('<div class="attPager"></div>');
    $.each(item.pages, function (i, p) {
      var thumbUrl = ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(p.urls.jpg);
      thumbUrl += attZoneSuffix(thumbUrl);
      var $t = $('<button type="button" class="attPageThumb"></button>')
        .append($('<img alt="page ' + p.n + '">').prop('src', thumbUrl))
        .append($('<span class="attPageNum"></span>').text(p.n));
      $t.on('click', function () { state.page = i; renderPage(); return false; });
      $pager.append($t);
    });
    $area.append($pager);

    /* track the mouse selection on the page: the Copy button is enabled
     * only while a non-empty selection sits inside the page box */
    var $curBox = null;
    $(document).off('mouseup.attSel').on('mouseup.attSel', function () {
      var sel = window.getSelection ? window.getSelection() : null;
      var txt = sel ? String(sel).trim() : '';
      var inBox = !!(sel && sel.anchorNode && $curBox && $curBox[0] &&
        ($curBox[0] === sel.anchorNode || $curBox[0].contains(sel.anchorNode)));
      if (txt && inBox) {
        $copyBtn.prop('disabled', false)
          .text('Copy (' + (txt.length > 60 ? txt.length + ' chars' : txt.split(/\s+/).length + ' words') + ')');
      } else if (!$copyBtn.text().match(/Copied/)) {
        $copyBtn.prop('disabled', true).text('Copy');
      }
    });

    function renderPage() {
      var p = item.pages[state.page];
      $view.empty();
      item._curPage = state.page;
      $overlayBtn.text(['Text: off', 'Text: original', 'Text: English'][state.overlay]);
      $copyBtn.prop('disabled', true).text('Copy');
      if (window.getSelection) { window.getSelection().removeAllRanges(); }
      var jpgUrl = state.overlay === 0 ? p.urls.jpg : (p.urls.ocrJpg || p.urls.jpg);
      var pageSrc = ATT_BASE + 'serveupload.php?p=' + encodeURIComponent(jpgUrl);
      pageSrc += attZoneSuffix(pageSrc);
      var $img = $('<img class="attPageImg" alt="">').prop('src', pageSrc);
      var $box = $('<div class="attPageBox attPicBox"></div>').append($img);
      $curBox = $box;
      attBindStampPlacement($box, item);
      $view.append($box);

      /* stamps on this page */
      $.each(item.stamps, function (i, st) {
        if ((st.page || 0) !== state.page) { return; }
        if (!attStampsVisible()) { return; }
        var $st = $('<div class="attStamp"></div>').text(st.glyph)
          .css({ left: st.x + '%', top: st.y + '%', color: st.color });
        if (ATT_CONTEXT === 'write') {
          $st.attr('title', 'Click to remove');
          $st.on('click', function (e) {
            e.stopPropagation();
            item.stamps.splice(i, 1);
            attSaveStamps(item);
            attDisplay(item.id);
            return false;
          });
        }
        $box.append($st);
      });

      if (state.overlay > 0 && p.lines && p.lines.length) {
        $img.on('load', function () {
          /* line height is a % of the page height; font size from the
           * displayed width and the known natural size — independent of
           * the layout moment */
          var dispW = $img.width() || p.width || 827;
          var scale = dispW / (p.width || dispW);
          $.each(p.lines, function (i, line) {
            /* in English mode fall back to the original text */
            var text = state.overlay === 2 ? (line.textEn || line.text) : line.text;
            if (!text) { return; }
            var $ln = $('<div class="attOcrLine"></div>')
              .css({ left: line.x + '%', top: line.y + '%', width: line.w + '%', height: line.h + '%' })
              .text(text);
            $ln.css('font-size', Math.max(5, line.h / 100 * p.height * scale * 0.85) + 'px');
            $box.append($ln);
          });
        });
      }
      $pager.find('.attPageThumb').removeClass('pActive').eq(state.page).addClass('pActive');
    }
    renderPage();
  }

  /* Picture toolbox: stamps are dragged from below the picture onto it.
   * A stamp lands in the chosen category color; click removes it.
   * The answer zone never drags: attStampsHidden only toggles whether the
   * bearer's placed symbols are shown. */
  var attStampsHidden = false;
  function attStampsVisible() {
    return ATT_CONTEXT !== 'answer' || !attStampsHidden;
  }
  var ATT_STAMPS = [
    { type: 'arrows', label: 'Three arrows', glyph: '➜' },
    { type: 'circles', label: 'Three circles', glyph: '◯' },
    { type: 'questions', label: 'Three question-marks', glyph: '❓' }
  ];
  var ATT_STAMP_MAX = 3; /* max stamps of one type per attachment */
  function attStampCount(item, type) {
    var n = 0;
    $.each(item.stamps || [], function (i, s) { if (s.type === type) { n++; } });
    return n;
  }
  function buildAttToolbox($tb, item) {
    $tb.empty().append('<span class="attToolLabel">Toolbox — drag onto the picture (max 3 of each; click a placed stamp to remove and reuse):</span>');
    $.each(ATT_STAMPS, function (i, stamp) {
      var used = attStampCount(item, stamp.type);
      var full = used >= ATT_STAMP_MAX;
      var $tool = $('<button type="button" class="attTool"></button>')
        .text(stamp.glyph)
        .attr('title', stamp.label + ' (' + used + '/' + ATT_STAMP_MAX + ' placed'
          + (full ? ' — full: click a placed stamp on the picture to remove one' : '') + ')');
      if (full) { $tool.addClass('attToolMax').prop('disabled', true); }
      /* touch grabs the symbol on the FIRST touch: the ghost jumps under
       * the finger immediately and follows it (pointer events cover mouse,
       * touch and pen; the touch fallback keeps old browsers working) */
      function grabStamp(e) {
        e.preventDefault(); /* the finger grabs the stamp, not the page */
        if (attStampCount(item, stamp.type) >= ATT_STAMP_MAX) { return false; }
        startStampDrag(stamp, item, e);
        return false;
      }
      if (window.PointerEvent) {
        $tool.on('pointerdown', grabStamp);
      } else {
        $tool.on('mousedown', grabStamp);
        $tool[0].addEventListener('touchstart', grabStamp, { passive: false });
      }
      /* click-click fallback: when the drag gesture fails on a device,
       * a simple click ARMS the symbol — the next click on the picture
       * or page places it there. A drag that ended on the picture also
       * fires on a fresh element, so a just-completed drop never arms. */
      $tool.on('click', function (e) {
        e.preventDefault();
        if (Date.now() - attJustDropped < 600) { return false; }
        if (!this.isConnected) { return false; }
        if (attStampCount(item, stamp.type) >= ATT_STAMP_MAX) { return false; }
        if (attArmedStamp) { attArmedStamp.$tool.removeClass('attToolArmed'); }
        if (attArmedStamp && attArmedStamp.stamp === stamp && attArmedStamp.item === item) {
          attArmedStamp = null; /* second click on the same tool disarms */
        } else {
          attArmedStamp = { stamp: stamp, item: item, $tool: $tool };
          $tool.addClass('attToolArmed');
        }
        $('#attDisplayArea .attPicBox').css('cursor', attArmedStamp ? 'copy' : '');
        return false;
      });
      $tb.append($tool);
    });
  }
  /* the armed symbol of the click-click fallback */
  var attArmedStamp = null;
  var attJustDropped = 0;
  /* brief pill above the display area — every refused placement says WHY,
   * a silent no-op is indistinguishable from a broken gesture */
  var attStampToastTimer = null;
  function attStampToast(msg) {
    var $t = $('#attStampToast');
    if (!$t.length) { $t = $('<div id="attStampToast"></div>').appendTo('body'); }
    $t.text(msg).addClass('attStampToastShow');
    if (attStampToastTimer) { clearTimeout(attStampToastTimer); }
    attStampToastTimer = setTimeout(function () {
      $t.removeClass('attStampToastShow');
    }, 2600);
  }
  /* place a stamp at page-relative percent coordinates — shared by the
   * drag drop and the click-click fallback; saves immediately.
   * Returns 'ok' or a refusal reason ('outside' | 'full' | 'nokey'). */
  function attPlaceStamp(stamp, item, x, y) {
    if (x < 0 || x > 100 || y < 0 || y > 100) {
      attStampToast('Drop the symbol onto the picture or page in the display area.');
      return 'outside';
    }
    if (attStampCount(item, stamp.type) >= ATT_STAMP_MAX) {
      attStampToast('All ' + ATT_STAMP_MAX + ' ' + stamp.label + ' are placed — click one on the picture to remove and reuse it.');
      return 'full';
    }
    if (ATT_CONTEXT === 'write' && !attVolumeKey(item)) {
      attStampToast('This attachment has no server file yet — the symbol cannot be saved.');
      return 'nokey';
    }
    item.stamps.push({
      type: stamp.type, glyph: stamp.glyph,
      x: Math.round(x * 10) / 10, y: Math.round(y * 10) / 10,
      color: attCats[attActiveCat].color,
      page: item._curPage || 0   /* document pages; 0 for plain pictures */
    });
    if (attArmedStamp) { attArmedStamp.$tool.removeClass('attToolArmed'); attArmedStamp = null; }
    attSaveStamps(item);
    attDisplay(item.id);
    return true;
  }
  /* click-click fallback on the target: an armed symbol lands where the
   * picture or page is clicked */
  function attBindStampPlacement($box, item) {
    $box.on('click', function (e) {
      if (!attArmedStamp || attArmedStamp.item !== item) { return; }
      e.stopPropagation();
      var off = $(this).offset();
      var x = (e.pageX - off.left) / $(this).width() * 100;
      var y = (e.pageY - off.top) / $(this).height() * 100;
      attPlaceStamp(attArmedStamp.stamp, item, x, y);
      return false;
    });
  }
  function startStampDrag(stamp, item, startEvent) {
    var $ghost = $('<div class="attStampGhost"></div>').text(stamp.glyph).appendTo('body');
    /* the ghost sits centred on the pointer — exactly where the stamp lands;
     * position:fixed needs viewport coordinates (clientX/clientY) */
    $ghost.css({ left: 0, top: 0 });
    var lastPos = null; /* pointercancel often carries no coordinates */
    function evPos(e) {
      /* pointer/mouse events carry the position directly; legacy touch
       * events on the drag listeners report it in touches */
      var t = (e.touches && e.touches.length) ? e.touches[0] : e;
      return { cx: t.clientX, cy: t.clientY, px: t.pageX, py: t.pageY };
    }
    function move(e) {
      var p = evPos(e);
      if (typeof p.cx === 'number') {
        $ghost.css({ left: p.cx, top: p.cy });
        lastPos = p;
      }
      if (e.cancelable) { e.preventDefault(); }
    }
    function detach() {
      if (window.PointerEvent) {
        document.removeEventListener('pointermove', move, false);
        document.removeEventListener('pointerup', up, false);
        document.removeEventListener('pointercancel', up, false);
      } else {
        document.removeEventListener('mousemove', move, false);
        document.removeEventListener('mouseup', up, false);
        document.removeEventListener('touchmove', move);
        document.removeEventListener('touchend', up, false);
        document.removeEventListener('touchcancel', up, false);
      }
    }
    function up(e) {
      detach();
      $ghost.remove();
      var p = evPos(e);
      /* a cancelled pointer (scroll takeover, incoming call, …) carries no
       * position — the ghost's last known spot is where the finger was */
      if (typeof p.px !== 'number' && lastPos) { p = lastPos; }
      var $box = $('#attDisplayArea .attPicBox');
      if (!$box.length) {
        attStampToast('Nothing to place the symbol on — open a picture or document first.');
        return;
      }
      var off = $box.offset();
      var x = (p.px - off.left) / $box.width() * 100;
      var y = (p.py - off.top) / $box.height() * 100;
      if (attPlaceStamp(stamp, item, x, y) === 'ok') {
        attJustDropped = Date.now(); /* the following click must not arm */
      }
    }
    if (window.PointerEvent) {
      document.addEventListener('pointermove', move, false);
      document.addEventListener('pointerup', up, false);
      document.addEventListener('pointercancel', up, false);
    } else {
      document.addEventListener('mousemove', move, false);
      document.addEventListener('mouseup', up, false);
      document.addEventListener('touchmove', move, { passive: false });
      document.addEventListener('touchend', up, false);
      document.addEventListener('touchcancel', up, false);
    }
    /* grabbed on the first touch: the ghost starts under the finger */
    if (startEvent) {
      var p0 = evPos(startEvent);
      if (typeof p0.cx === 'number') { $ghost.css({ left: p0.cx, top: p0.cy }); }
    }
  }

  /* Annotation space: in the write zone an editable textarea, saved while
   * typing and on leaving it; in the answer zone plain text only — the
   * note itself or "No annotations" */
  function attSetNote(item) {
    var note = (item && item.note) || '';
    if (ATT_CONTEXT === 'answer') {
      $('#attAnnoText').text(note ? note : 'No annotations');
    } else {
      $('#attAnnoText').val(note);
    }
  }
  if (ATT_CONTEXT === 'write') {
  $('#attAnnoText').on('input', function () {
    var id = $('#attDisplayArea').data('attId');
    var item = id === null ? null : attById(id);
    if (item) { item.note = this.value; attSaveNote(item); }
    if (typeof wqDraftStore === 'function') { wqDraftStore(); }
  });
  $('#attAnnoText').on('blur', function () {
    var id = $('#attDisplayArea').data('attId');
    var item = id === null ? null : attById(id);
    if (item) {
      item.note = this.value;
      if (typeof wqDraftStore === 'function') { wqDraftStore(); }
      attSaveNote(item, true);
    }
  });
  }

  /* Custom media player for the display area — audio and video — with the
   * prominent speed settings up to 3×, the Original⇄Shortened switch and
   * the transcript of this file bound underneath (click a line to seek). */
  function attMediaPlayer(item) {
    var $wrap = $('<div class="attMediaWrap"></div>');
    var versions = {};
    if (item.versions && item.versions.original) {
      versions.original = item.versions.original;
      if (item.versions.shortened) { versions.shortened = item.versions.shortened; }
    } else if (item.src) {
      versions.original = item.src;
    }
    var current = versions.shortened ? 'shortened' : 'original';

    /* The transcript that follows the timecode of the version actually
     * playing: `transcript` was made from the shortened recording (the
     * default), `transcriptOriginal` is the original's own whisper run.
     * Old recordings without an own original-timeline run fall back to the
     * one transcript they have. */
    function attTranscriptFor(version) {
      if (version === 'original' && item.transcriptOriginal
          && item.transcriptOriginal.segments && item.transcriptOriginal.segments.length) {
        return item.transcriptOriginal;
      }
      if (item.transcript && item.transcript.segments && item.transcript.segments.length) {
        return item.transcript;
      }
      return item.transcriptOriginal || null;
    }
    var $trWrap = $('<div class="attTranscriptWrap"></div>');
    function renderTranscript() {
      $(media).off('.attt'); /* the old box's follow-handler goes with it */
      $trWrap.empty();
      var tr = attTranscriptFor(current);
      if (tr) { $trWrap.append(buildAttTranscript(item, media, tr)); }
    }

    var isVideo = item.kind === 'video';
    var $media = isVideo
      ? $('<video class="attMediaEl attMediaVideo" playsinline preload="metadata"></video>')
      : $('<audio class="attMediaEl" preload="metadata"></audio>');
    if (isVideo && item.thumb) { $media.prop('poster', item.thumb); }
    var media = $media[0];
    attRegisterMedia(media);

    var $seek = $('<input type="range" class="pSeek" min="0" max="1000" value="0">');
    var $time = $('<span class="pTime">0:00 / 0:00</span>');
    var $play = $('<button type="button" class="pPlay attBigPlay">▶</button>');
    var $versionRow = $('<div class="pRow"></div>');
    var $speedRow = $('<div class="pRow pSpeedRow"><span class="pSpeedLabel">Speed:</span></div>');

    $.each(versions, function (name) {
      var $b = $('<button type="button" class="pVersion"></button>').text(name === 'original'
        ? 'Original' : 'Shortened (no pauses)');
      /* the version actually playing is marked selected from the start —
       * the shortened (no pauses) version is the default once it exists */
      if (name === current) { $b.addClass('pActive'); }
      $b.on('click', function () {
        if (current === name) { return false; }
        var wasPlaying = !media.paused;
        var t = media.currentTime;
        current = name;
        media.src = versions[name];
        media.load();
        media.currentTime = t;
        if (wasPlaying) { media.play(); }
        $versionRow.find('.pVersion').removeClass('pActive');
        $b.addClass('pActive');
        /* the transcript switches to the new version's own timeline */
        renderTranscript();
        return false;
      });
      $versionRow.append($b);
    });
    /* while the media is still being processed (recording in flight or
     * upload processed in the background), show that the shortened
     * version is on its way — the player re-renders with it selected as
     * soon as the server delivers both versions. A FAILED processing
     * shows a Retry button instead: a recording retries with its kept
     * blob, an upload re-launches the server worker (mediaretry.php). */
    if (item._retryRec || item.mediaBg === 'failed') {
      $versionRow.append($('<span class="pVersionFailed"></span>')
        .text('Processing failed — the ' + (isVideo ? 'video' : 'audio')
          + ' is kept; run the pause cut, transcription and translation again:'));
      $versionRow.append(attRetryBtn(item));
    } else if (item.processing || item.mediaBg === 'pending' || item.mediaBg === 'running') {
      var prog = item.processing ? null : attProgInfo(item);
      $versionRow.append($('<span class="pVersionPending"></span>')
        .text('Shortened (no pauses) — '
          + (prog ? prog.percent + '% — ' + prog.stage : 'processing …')));
    }

    $.each(SPEEDS, function (i, s) {
      var $b = $('<button type="button" class="pSpeed"></button>').text(s + '×');
      $b.on('click', function () {
        media.playbackRate = s;
        $speedRow.find('.pSpeed').removeClass('pActive');
        $b.addClass('pActive');
        return false;
      });
      if (s === 1) { $b.addClass('pActive'); }
      $speedRow.append($b);
    });

    $play.on('click', function () {
      if (media.paused) { media.play(); } else { media.pause(); }
      return false;
    });
    $media.on('play', function () { $play.text('❚❚'); });
    $media.on('pause ended', function () { $play.text('▶'); });
    $media.on('loadedmetadata', function () {
      $time.text(fmtTime(media.currentTime) + ' / ' + fmtTime(media.duration));
    });
    var seeking = false;
    $media.on('timeupdate', function () {
      $time.text(fmtTime(media.currentTime) + ' / ' + fmtTime(media.duration));
      if (!seeking && isFinite(media.duration) && media.duration > 0) {
        $seek.val(Math.round(media.currentTime / media.duration * 1000));
      }
    });
    $seek.on('input', function () {
      seeking = true;
      if (isFinite(media.duration)) { media.currentTime = this.value / 1000 * media.duration; }
    });
    $seek.on('change', function () { seeking = false; });

    var $box = $('<div class="attMediaBox"></div>');
    $box.append($('<div class="pRow attBigName"></div>').text(attDisplayName(item)));
    if (isVideo) { $box.append($('<div class="attVideoFrame"></div>').append($media)); }
    else { $box.append($media); }
    $box.append($seek,
      $('<div class="pRow pControls"></div>').append($play, $time, makeVolumeControl(media, item), $speedRow));
    if (versions.shortened || item.processing || item._retryRec
        || item.mediaBg === 'pending' || item.mediaBg === 'running'
        || item.mediaBg === 'failed') { $box.append($versionRow); }
    $wrap.append($box);

    /* transcript of the playing version, bound to the player — rebuilt
     * when the version switches (each version has its own timeline) */
    renderTranscript();
    $wrap.append($trWrap);
    if (isVideo) { $media.prop('src', versions[current]); }
    else { media.src = versions[current]; }
    return $wrap;
  }

  /* One transcript area for the current file — recorded just now or chosen
   * from the grid: portions in the original language and in English, each
   * clickable to jump to that moment in the player. $tr is the transcript
   * of the version currently playing. */
  function buildAttTranscript(item, media, tr) {
    tr = tr || item.transcript;
    var $box = $('<div class="attTranscript"></div>');
    var showEnglish = false;
    var lang = tr.language || '?';

    var $body = $('<div class="tBody attTranscriptBody"></div>');
    var $rows = [];
    $.each(tr.segments, function (i, seg) {
      var $row = $('<div class="tRow attTranscriptRow"></div>');
      /* timecode: click seeks the player */
      $row.append($('<span class="tTime"></span>').text(formatSeconds(seg.from)));
      /* text portion: click pastes it into the question textarea */
      var $text = $('<span class="tText"></span>')
        .attr('title', 'Click to paste this portion into the question field');
      $text.on('click', function (e) {
        e.stopPropagation();
        attPasteToQuestion(String($(this).text() || '').trim());
        $text.addClass('tPasted');
        setTimeout(function () { $text.removeClass('tPasted'); }, 900);
        return false;
      });
      $row.append($text);
      $row.on('click', function () {
        if (media && isFinite(seg.from)) {
          media.currentTime = seg.from / 1000; /* whisper offsets are ms */
          if (media.paused) { media.play(); }
        }
        return false;
      });
      $row.data('seg', seg);
      $rows.push($row);
      $body.append($row);
    });

    function render() {
      $.each($rows, function (i, $row) {
        var seg = $row.data('seg');
        $row.find('.tText').text(showEnglish ? (seg.textEn || seg.text) : seg.text);
      });
      $('.tLangLabel', $box).text(showEnglish ? 'Transcript (English translation)' : 'Transcript (' + lang + ')');
      $('.tSwitch', $box).text(showEnglish ? 'Original' : 'English');
    }
    var $switch = $('<button type="button" class="tSwitch"></button>');
    $switch.on('click', function () { showEnglish = !showEnglish; render(); return false; });

    /* follow the playback: highlight the current portion (whisper
     * offsets are milliseconds — media.currentTime is seconds) and keep
     * it scrolled into view while playing. Manual scrolling of the
     * transcript pauses the auto-scroll for a few seconds. */
    if (media) {
      var lastActive = -1, userScrollUntil = 0;
      $body.on('wheel.attu touchmove.attu', function () {
        userScrollUntil = Date.now() + 4000;
        $body.stop(true, true); /* a running auto-scroll never fights the user */
      });
      $(media).on('timeupdate.attt', function () {
        var t = media.currentTime, active = -1;
        $.each(tr.segments, function (i, seg) { if (t >= seg.from / 1000 - 0.15) { active = i; } });
        $.each($rows, function (i, $row) { $row.toggleClass('tActive', i === active); });
        if (active !== -1 && active !== lastActive && !media.paused) {
          var row = $rows[active][0];
          var bTop = $body[0].getBoundingClientRect().top;
          var rTop = row.getBoundingClientRect().top;
          var rBottom = rTop + row.offsetHeight;
          var outOfView = rTop < bTop + 2 || rBottom > bTop + $body[0].clientHeight - 2;
          if (outOfView && Date.now() > userScrollUntil) {
            var target = rTop - bTop + $body[0].scrollTop
              - $body[0].clientHeight / 2 + row.offsetHeight / 2;
            $body.stop(true).animate(
              { scrollTop: Math.max(0, target) }, 300);
          }
        }
        lastActive = active;
      });
    }

    $box.append(
      $('<div class="tHead"></div>').append(
        $('<span class="tLangLabel"></span>'),
        $('<span class="tHint">click a text portion to paste it into the question field</span>'),
        $switch),
      $body
    );
    render();
    return $box;
  }

  /* Input paths: drop, paste, file selector — uploads go to processing */
  /* ---------- pull html: uploaded .html files in a secure frame ---------- */
  function isHtmlItem(item) {
    var n = (item.name || '').toLowerCase();
    var m = (item.mime || '').toLowerCase();
    return m === 'text/html' || m === 'application/xhtml+xml' || /\.x?html?$/.test(n);
  }
  function attFmtSize(bytes) {
    var b = Number(bytes) || 0;
    if (b >= 1048576) { return (Math.round(b / 1048576 * 10) / 10) + ' MB'; }
    if (b >= 1024) { return (Math.round(b / 1024 * 10) / 10) + ' KB'; }
    return b + ' B';
  }
  /* confirmation placeholder: the .html file is not loaded on its own —
   * a small info line (name, size) and a full-width "pull html" lever;
   * pulling it loads the sandboxed frame */
  function attHtmlPlaceholder(item) {
    var $area = $('#attDisplayArea');
    var count = $.grep(attItems, isHtmlItem).length;
    /* the pull-html confirmation lives entirely in the display area now:
     * info line, command field ("pull html" + Enter or OK) and the
     * full-width swipe lever — all three load this file into the frame */
    function pullThis() { attHtmlFrame(item, count > 1); }
    var $win = $('<div class="pullHtmlWin attHtmlConfirmWin"></div>');
    var $info = $('<div class="pullHtmlWinInfo"></div>')
      .append($('<span class="attHtmlName"></span>').text(attDisplayName(item)),
        $('<span class="attHtmlSec"></span>')
          .text((item.size ? attFmtSize(item.size) + ' · ' : '') + '🔒 isolated after pull'));
    var $cmd = $('<input type="text" class="pullHtmlCmd" placeholder=\'type "pull html" here and press Enter — or swipe the lever below\'>');
    var $ok = $('<button type="button" class="pullHtmlOk">OK</button>');
    var cmdGo = function () {
      if (/^\s*pull\s+html\s*$/i.test($cmd.val() || '')) {
        $cmd.val('');
        pullThis();
      } else {
        $area.empty().data('attId', null)
          .append($('<div class="attDisplayText"></div>')
            .text('Unknown command — type "pull html" or pull the lever\'s knob to the right to load this file into the secure frame.'));
      }
    };
    $cmd.on('keydown', function (e) {
      if (e.key !== 'Enter') { return; }
      e.preventDefault();
      cmdGo();
      return false;
    });
    $ok.on('click', function () { cmdGo(); return false; });
    var $lever = $('<div class="pullLever pullHtmlWinLever" title="Grab the duck on the left and drag it into the pond on the right — the .html file loads the moment the duck reaches the water"></div>');
    var $track = $('<span class="pullLeverTrack"></span>');
    /* pond: line-drawn waves at the right end */
    $track.append($('<span class="pullLeverPond"></span>')
      .html('<svg viewBox="0 0 48 32" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><g fill="none" stroke="#2a6f97" stroke-width="2.2" stroke-linecap="round"><path d="M4 20 Q10 14 16 20 T28 20 T40 20"/><path d="M10 26 Q15 22 20 26 T32 26 T44 26"/></g></svg>'));
    /* the duck: line-drawn pictogram, draggable */
    $track.append($('<span class="pullLeverKnob"></span>')
      .html('<svg viewBox="0 0 44 32" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><g stroke="#6b5416" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round"><path d="M8 15 Q3 16 2 13 Q6 11 10 12 Q12 6 20 5 Q28 4 30 11 L30 13 Q35 11 40 13 Q37 17 31 17 Q30 25 20 26 Q11 27 9 20 Q8 17 8 15 Z" fill="#fff8e0"/><circle cx="25" cy="10" r="1.4" fill="#6b5416" stroke="none"/></g></svg>'));
    $lever.append($track,
      $('<span class="pullLeverLabel"></span>').text('pull html'));
    attMakeSwipeLever($lever, pullThis);
    $win.append($info,
      $('<div class="pullHtmlWinTop"></div>').append($cmd, $ok),
      $lever);
    var $phBits = [$win,
      $('<div class="attDisplayText"></div>')
        .text('This .html file is not loaded automatically. Type "pull html" + Enter (or OK), or grab the duck on the left and drag it into the pond on the right — it loads into the isolated frame the moment the duck reaches the water. Its own scripts run, but it has no access to this page, your cookies or storage.')];
    if (attIsSuperfile(item)) { $phBits.push(attSuperLegend()); }
    $area.empty().data('attId', item.id).append($phBits);
    attSetNote(item);
    $('#attAnno').show();
  }
  /* superfiles: uploaded .html containers — what is dropped into them
   * will not be saved on preview, hence the legend in the display area */
  function attIsSuperfile(item) {
    return !!item && (item.superfile === true
      || (isHtmlItem(item) && /superfile/i.test(item.name || '')));
  }
  function attSuperLegend() {
    return $('<div class="attSuperLegend"></div>')
      .html('<span class="attSuperBadge">Superfile</span> Files dropped into superfiles will not be saved on preview.');
  }
  function attHtmlFrame(item, withBack) {
    var $area = $('#attDisplayArea');
    var $bar = $('<div class="attPageBar"></div>');
    if (withBack) {
      $bar.append($('<button type="button" class="attOverlayBtn"></button>').text('← all .html files')
        .on('click', function () { attPullHtml(); return false; }));
    }
    $bar.append($('<span class="attHtmlName"></span>').text(attDisplayName(item)),
      $('<span class="attHtmlSec">🔒 isolated · own scripts only</span>'));
    if (attIsSuperfile(item)) { $bar.append($('<span class="attSuperBadge">Superfile</span>')); }
    var $frameBits = [$bar,
      $('<iframe class="attHtmlFrame" sandbox="allow-scripts" referrerpolicy="no-referrer"></iframe>')
        .prop('src', item.src || '')];
    if (attIsSuperfile(item)) { $frameBits.push(attSuperLegend()); }
    $area.empty().data('attId', item.id).append($frameBits);
    attSetNote(item);
    $('#attAnno').show();
  }
  function attPullHtml() {
    var items = $.grep(attItems, isHtmlItem);
    var $area = $('#attDisplayArea');
    if (!items.length) {
      $area.empty().data('attId', null);
      $area.append($('<div class="attDisplayText"></div>')
        .text('No uploaded .html files in this question yet — drop or select one above, then choose it in the attachment grid.'));
      return;
    }
    /* single or not: the confirmation with the duck comes first */
    if (items.length === 1) { attHtmlPlaceholder(items[0]); return; }
    var $wrap = $('<div class="attHtmlList"></div>')
      .append($('<div class="attDisplayText"></div>')
        .text(items.length + ' uploaded .html files — click one to show it in the secure frame:'));
    $.each(items, function (i, it) {
      $wrap.append($('<button type="button" class="attHtmlPick"></button>').text(it.name)
        .on('click', function () {
          /* every open path confirms first: the duck-and-pond placeholder,
           * never a direct load into the frame */
          attHtmlPlaceholder(it);
          return false;
        }));
    });
    $area.empty().data('attId', null).append($wrap);
  }
  /* The pull lever is a little canvas: grab the duck on the left and drag
   * it to the pond on the right — the moment the duck reaches the water
   * the loading is confirmed instantly, no release needed. A plain click
   * does nothing. Pointer, mouse AND touch are all bound; whichever
   * family starts the drag owns it, so every browser moves the duck. */
  var attSwipeSeq = 0;
  function attMakeSwipeLever($lever, onSwiped) {
    var track = $lever.find('.pullLeverTrack')[0];
    var knob = $lever.find('.pullLeverKnob')[0];
    if (!track || !knob) { return; }
    var dragX = 0, knobX = 0, maxLeft = 10, active = false;
    /* a fresh lever replaces the old one: drop its document listeners */
    if (attMakeSwipeLever._cleanup) { try { attMakeSwipeLever._cleanup(); } catch (err) {} }

    function xOf(e) {
      return (e.touches && e.touches[0]) ? e.touches[0].clientX : e.clientX;
    }
    function reset() {
      track.classList.remove('pullLeverDone');
      knob.style.left = '';
    }
    function fire() {
      active = false;
      track.classList.remove('pullLeverDrag');
      track.classList.add('pullLeverDone');
      try { onSwiped(); } catch (err) {}
      setTimeout(reset, 450);
    }
    function down(e) {
      if (active) { return; }   /* echo events of the other families */
      active = true;
      var r = track.getBoundingClientRect();
      maxLeft = Math.max(10, r.width - knob.offsetWidth - 4);
      dragX = xOf(e);
      knobX = parseFloat(knob.style.left) || 4;
      track.classList.add('pullLeverDrag');
      if (e.cancelable) { e.preventDefault(); }
    }
    function move(e) {
      if (!active) { return; }
      var left = Math.max(2, Math.min(maxLeft, knobX + (xOf(e) - dragX)));
      knob.style.left = left + 'px';
      if (left >= maxLeft - 30) {
        /* the duck reached the pond — confirm instantly */
        fire();
      }
    }
    function up(e) {
      if (!active) { return; }
      var left = parseFloat(knob.style.left) || 4;
      var cancelled = (e.type === 'pointercancel' || e.type === 'touchcancel');
      active = false;
      track.classList.remove('pullLeverDrag');
      if (!cancelled && left >= maxLeft - 30) {
        fire();
      } else {
        reset();
      }
    }
    /* grab the duck itself OR anywhere on the canvas */
    [knob, track].forEach(function (el) {
      el.addEventListener('pointerdown', down, false);
      el.addEventListener('mousedown', down, false);
      el.addEventListener('touchstart', down, { passive: false });
    });
    document.addEventListener('pointermove', move, false);
    document.addEventListener('mousemove', move, false);
    document.addEventListener('touchmove', move, { passive: false });
    document.addEventListener('pointerup', up, false);
    document.addEventListener('pointercancel', up, false);
    document.addEventListener('mouseup', up, false);
    document.addEventListener('touchend', up, false);
    document.addEventListener('touchcancel', up, false);
    attMakeSwipeLever._cleanup = function () {
      document.removeEventListener('pointermove', move, false);
      document.removeEventListener('mousemove', move, false);
      document.removeEventListener('touchmove', move, { passive: false });
      document.removeEventListener('pointerup', up, false);
      document.removeEventListener('pointercancel', up, false);
      document.removeEventListener('mouseup', up, false);
      document.removeEventListener('touchend', up, false);
      document.removeEventListener('touchcancel', up, false);
    };
  }

  /* the command window was removed — typing "pull html" + Enter, the OK
   * button and the swipe lever now live in the display-area confirmation
   * (attHtmlPlaceholder). attPullHtml stays for the "all .html files" back
   * button in the frame. */

  $('#uploadSelectBtn').on('click', function () { $('#uploadFileInput').trigger('click'); return false; });
  $('#uploadFileInput').on('change', function () {
    $.each(this.files || [], function (i, f) {
      processUploadFile(f);
    });
    this.value = '';
  });
  /* Current TLDs (IANA) for recognizing website addresses WITHOUT a
   * scheme ("example.com/question"). Loaded once, refreshed weekly by
   * tldlist.php on the server. */
  var attTldSet = null;
  $.getJSON(ATT_BASE + 'tldlist.php').done(function (d) {
    attTldSet = {};
    $.each(d.tlds || [], function (i, t) { attTldSet[t] = true; });
  });
  function attNormalizeUrl(v) {
    var s = $.trim(String(v || ''));
    if (/^https?:\/\/\S+$/i.test(s)) { return s; }
    if (!/^[a-z0-9][a-z0-9.\-]*\.[a-z0-9\-]+(\/\S*)?$/i.test(s)) { return null; }
    var tld = s.split('/')[0].split('.').pop().toLowerCase();
    if (!attTldSet || !attTldSet[tld]) { return null; }
    return 'https://' + s;
  }

  /* A website address: the server takes a FULL-PAGE screenshot of the site
   * (puppeteer/Chrome) which joins the grid as an image attachment. */
  function attAddLinkAndShot(url) {
    if (!ATT_CAN_UPLOAD) { return; }
    var hostPath = url.replace(/^https?:\/\//i, '');
    var item = attAdd({ name: hostPath.split('/')[0].slice(0, 60), kind: 'image', processing: true });
    $('#attPasteNote').text('Taking the full-page screenshot of ' + hostPath.split('/')[0]
      + ' — it appears in the attachment grid below.').show();
    var fd = new FormData();
    fd.append('shoturl', url);
    $.ajax({
      type: 'POST',
      url: ATT_BASE + 'processupload.php',
      data: fd,
      processData: false,
      contentType: false,
      dataType: 'json',
      success: function (res) { attApplyProcessed(item, res); },
      error: function () {
        item.processing = false;
        item.pending = ['the website could not be screenshot (server error)'];
        renderAttGrid();
      }
    });
  }

  /* Clipboard paste inside the attachment area: pictures, videos and other
   * files go straight to processing; PASTED TEXT is processed immediately
   * (styled document) — no button press needed. A plain URL also triggers
   * the full-page website screenshot. */
  function handlePasteFiles(e) {
    var oe = e.originalEvent;
    var files = oe && oe.clipboardData && oe.clipboardData.files;
    if (files && files.length) {
      e.preventDefault();
      $.each(files, function (i, f) { processUploadFile(f); });
      return true;
    }
    var text = oe && oe.clipboardData ? oe.clipboardData.getData('text/plain') : '';
    if (text && $.trim(text)) {
      e.preventDefault();
      var t = $.trim(text);
      var u = attNormalizeUrl(t);
      if (u) { attAddLinkAndShot(u); }
      else {
        /* rich variant when the clipboard carries formatting (text/html) */
        var rh = oe.clipboardData.getData('text/html');
        processPasteText(t, rh && $.trim(rh) ? rh : null);
      }
      $('#uploadPaste').val('');
      return true;
    }
    return false;
  }
  $('#uploadPaste').on('paste', handlePasteFiles);
  $('#uploadDrop').on('paste', handlePasteFiles);
  /* Paste anywhere on the question page: Chrome only fires a real paste
   * event inside editable fields, so outside of them we catch the Ctrl+V
   * keydown and read the clipboard ourselves (same flow as the paste box:
   * files to processing, text to the styled document / website shot).
   * Fields the user pastes text into are never hijacked. */
  function attPasteTargetIsField() {
    var t = document.activeElement;
    if (!t || t === document.body) { return false; }
    var tag = t.tagName ? t.tagName.toUpperCase() : '';
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT'
      || t.isContentEditable || (t.closest && !!t.closest('[contenteditable="true"]'));
  }
  document.addEventListener('keydown', function (e) {
    if (!ATT_CAN_UPLOAD) { return; }
    var key = (e.key || '').toLowerCase();
    if (!((e.ctrlKey || e.metaKey) && key === 'v') || e.altKey || e.shiftKey) { return; }
    if (attPasteTargetIsField()) { return; } /* normal paste into a field */
    e.preventDefault();
    if (!navigator.clipboard || !navigator.clipboard.read) { return; }
    navigator.clipboard.read().then(function (items) {
      var textDone = false;
      var chain = Promise.resolve();
      $.each(items || [], function (i, ci) {
        if (ci.types.indexOf('image/png') !== -1 || ci.types.indexOf('image/jpeg') !== -1) {
          chain = chain.then(function () {
            return ci.getType(ci.types.indexOf('image/png') !== -1 ? 'image/png' : 'image/jpeg');
          }).then(function (blob) { processUploadFile(blob); });
          textDone = true;
        }
      });
      chain.then(function () {
        if (textDone) { return; }
        /* rich variant: the clipboard's text/html next to the plain text */
        var htmlItem = null;
        $.each(items || [], function (i, ci) {
          if (!htmlItem && ci.types && ci.types.indexOf('text/html') !== -1) { htmlItem = ci; }
        });
        var htmlP = htmlItem
          ? htmlItem.getType('text/html').then(function (b) { return b.text(); }).catch(function () { return ''; })
          : Promise.resolve('');
        return htmlP.then(function (richHtml) {
          return navigator.clipboard.readText().then(function (txt) {
            if (!txt || !$.trim(txt)) { return; }
            var t = $.trim(txt);
            var u = attNormalizeUrl(t);
            if (u) { attAddLinkAndShot(u); }
            else { processPasteText(t, (richHtml && $.trim(richHtml)) || null); }
          });
        });
      }).catch(function () { /* clipboard refused — the paste box still works */ });
    }).catch(function () {});
  }, false);
  /* Enter in the paste box acts like the "Paste in" button */
  $('#uploadPaste').on('keydown', function (e) {
    if (e.key !== 'Enter') { return; }
    e.preventDefault();
    $('#uploadPasteBtn').trigger('click');
  });

  $('#uploadPasteBtn').on('click', function () {
    var v = $.trim($('#uploadPaste').val());
    if (!v) { return false; }
    var u = attNormalizeUrl(v);
    if (u) {
      attAddLinkAndShot(u);
    } else {
      /* styled document instead of unformatted paste */
      processPasteText(v);
    }
    $('#uploadPaste').val('');
    return false;
  });
  var dropEl = document.getElementById('uploadDrop');
  if (dropEl) {
    ['dragenter', 'dragover'].forEach(function (ev) {
      dropEl.addEventListener(ev, function (e) { e.preventDefault(); e.stopPropagation(); dropEl.className = 'mediaDrop mediaDropHover'; }, false);
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      dropEl.addEventListener(ev, function (e) { e.preventDefault(); e.stopPropagation(); dropEl.className = 'mediaDrop'; }, false);
    });
    dropEl.addEventListener('drop', function (e) {
      if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
        $.each(e.dataTransfer.files, function (i, f) {
          processUploadFile(f);
        });
      }
    }, false);
  }
});
</script>
