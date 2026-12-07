<?php
declare(strict_types=1);
/*
 * questionassentin-format.php — the simple reader and the structured
 * access to a question-complex ("assentin format").
 *
 * The complex itself lives OUTSIDE the webroot in
 * /var/www/data_hdfepp.io/ and this endpoint is its reader:
 *
 *   uploads/<questionID>/*.json   attachment metadata written by processupload
 *   recordings/<questionID>/*     original + shortened recordings and the
 *                                 whisper transcripts (whisper-orig / whisper-en)
 *
 * The question text comes from the questions table.
 *
 *   questionassentin-format.php             → HTML reader (embedded beside previewquestion.php)
 *   questionassentin-format.php?mode=json   → the assentin format: the whole complex
 *                                             as structured JSON, for later consumers
 *                                             (answer page, permission mode,
 *                                             answer-whopper, etherpad text tool)
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/../../../php-dev/configuration.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __ROOT__ . '/qa_session.php';

define('QA_DATA_DIR', '/var/www/data_hdfepp.io');

$questionID = $_SESSION['questionID'] ?? '';
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$questionID);
$modeParam = (string)($_GET['mode'] ?? 'read');
$mode = in_array($modeParam, ['json', 'items', 'status'], true) ? $modeParam : 'read';

/* ---------- status mode: is a question already sent? ----------
 * Used by the /question entry page: the browser remembers draft ids in
 * localStorage and checks here whether the question was already sent to
 * the agents. Returns ONLY the sent flag — no complex data, so an id
 * guessed by someone else reveals nothing. */
if ($mode === 'status') {
    $wantID = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['id'] ?? ''));
    if ($wantID === '') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'No question id']);
        exit;
    }
    $sent = null;
    $verificSent = null;
    try {
        $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
        $db->set_charset('utf8mb4');
        $stmt = $db->prepare('SELECT sent, verific_sent FROM questions WHERE questionID = ? LIMIT 1');
        $stmt->bind_param('s', $wantID);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc();
        $stmt->close();
        $db->close();
        $sent = isset($row['sent']) ? (int)$row['sent'] : null;
        $verificSent = isset($row['verific_sent']) ? (int)$row['verific_sent'] : null;
    } catch (Throwable $e) {
        error_log('questionassentin-format status error: ' . $e->getMessage());
    }
    /* draft = still editable; verifying = handed to the verify step —
     * from there on the question is blocked from reopening */
    $state = 'draft';
    if ($sent === 1) { $state = 'sent'; }
    elseif ($verificSent === 1) { $state = 'verifying'; }
    elseif ($sent === null) { $state = 'unknown'; }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => true,
        'questionID' => $wantID,
        'sent' => $sent,
        'verificSent' => $verificSent,
        'state' => $state,
    ]);
    exit;
}


function qa_exit(string $mode, int $code, string $msg): void {
    http_response_code($code);
    if ($mode === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $msg]);
    } else {
        echo '<div class="textdiv">' . htmlspecialchars($msg, ENT_QUOTES) . '</div>';
    }
    exit;
}
if ($safeID === '') {
    qa_exit($mode, 400, 'No question in progress.');
}

/* ---------- question text ---------- */
$questionText = '';
try {
    $db = new mysqli($GLOBALS['dbHost'], $GLOBALS['dbUser'], $GLOBALS['dbpw'], $GLOBALS['db']);
    $db->set_charset('utf8mb4');
    $stmt = $db->prepare('SELECT questionText FROM questions WHERE questionID = ? LIMIT 1');
    $stmt->bind_param('s', $safeID);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res->fetch_assoc();
    $stmt->close();
    $db->close();
    $questionText = (string)($row['questionText'] ?? '');
} catch (Throwable $e) {
    error_log('questionassentin-format db error: ' . $e->getMessage());
}

/* ---------- attachments: one metadata JSON per upload ---------- */
$attachments = [];
$attDir = QA_DATA_DIR . '/uploads/' . $safeID;
if (is_dir($attDir)) {
    $files = glob($attDir . '/*.json') ?: [];
    sort($files);
    foreach ($files as $metaFile) {
        if (basename($metaFile) === 'mediaextras.json') { continue; } /* not an attachment */
        if (str_contains($metaFile, '/trash/')) { continue; } /* never list the trash */
        /* whisper output (…-whisper-en.json, …-whisper-full-orig.json) sits
         * next to the uploads for uploaded media — it is a transcript, not
         * an attachment sidecar; without this skip it showed as ? (missing) */
        if (preg_match('/-whisper-(full-)?(orig|en)\.json$/i', basename($metaFile))) { continue; }
        $meta = json_decode((string)file_get_contents($metaFile), true);
        if (!is_array($meta)) { continue; }
        if (empty($meta['stored']) || empty($meta['kind'])) { continue; } /* not a sidecar */
        $stored = basename((string)($meta['stored'] ?? ''));
        $meta['exists'] = $stored !== '' && is_file($attDir . '/' . $stored);
        $meta['url'] = $stored !== '' ? 'serveupload.php?p=' . rawurlencode($stored) : null;
        /* strip bulky per-page OCR payloads in reader view, keep them in json mode */
        $attachments[] = $meta;
    }
}

/* ---------- recordings: original/shortened + whisper transcripts ---------- */
$recordings = [];
$recDir = QA_DATA_DIR . '/recordings/' . $safeID;
if (is_dir($recDir)) {
    $groups = [];
    foreach (scandir($recDir) ?: [] as $f) {
        if ($f === '.' || $f === '..' || $f === 'trash') { continue; } /* never list the trash */
        if (is_dir($recDir . '/' . $f)) { continue; }
        if (preg_match('/^(.+)-(original|shortened)\.(webm|wav|mp3|ogg|m4a|flac|opus|weba|mp4|webm|mov|mkv)$/i', $f, $m)) {
            $groups[$m[1]][$m[2]] = $f;
        } elseif (preg_match('/^(.+)-whisper-(orig|en)\.json$/i', $f, $m)) {
            $groups[$m[1]]['whisper-' . strtolower($m[2])] = $f;
        } elseif (preg_match('/^(.+)-whisper-full-(orig|en)\.json$/i', $f, $m)) {
            $groups[$m[1]]['whisper-full-' . strtolower($m[2])] = $f;
        }
    }
    ksort($groups);
    foreach ($groups as $token => $g) {
        $rec = ['token' => $token];
        /* kind from the recording base name: …-a-… = audio, …-v-… = video */
        $rec['kind'] = preg_match('/-[av]-[0-9a-f]+$/', $token) ? (substr($token, -10, 1) === 'a' ? 'audio' : 'video') : null;
        foreach (['original', 'shortened'] as $role) {
            if (isset($g[$role])) {
                $rec[$role] = 'getrecording.php?f=' . rawurlencode($g[$role]);
                $rec[$role . 'File'] = $g[$role];
            }
        }
        foreach (['whisper-orig', 'whisper-en', 'whisper-full-orig', 'whisper-full-en'] as $role) {
            if (isset($g[$role])) {
                $data = json_decode((string)file_get_contents($recDir . '/' . $g[$role]), true);
                $rec[$role] = is_array($data) ? $data : null;
                $rec[$role . 'File'] = $g[$role];
            }
        }
        /* pre-folded transcript, exactly the shape saverecording.php returns
         * and the frontend transcript area consumes:
         * { language, segments: [{from,to,text,textEn}] } */
        $foldFrom = function (array $origData, ?array $enData) {
            $origSegs = [];
            foreach (($origData['transcription'] ?? []) as $seg) {
                $origSegs[] = [
                    'from' => (int)($seg['offsets']['from'] ?? 0),
                    'to' => (int)($seg['offsets']['to'] ?? 0),
                    'text' => trim((string)($seg['text'] ?? '')),
                ];
            }
            $enTexts = null;
            if (is_array($enData)) {
                /* whisper-en was written with -ojf: a flat token stream */
                $enTokens = [];
                foreach (($enData['transcription'] ?? []) as $seg) {
                    foreach (($seg['tokens'] ?? []) as $tok) {
                        $tokText = (string)($tok['text'] ?? '');
                        if ($tokText === '' || $tokText[0] === '[') { continue; }
                        $enTokens[] = [
                            'from' => (int)($tok['offsets']['from'] ?? 0),
                            'text' => $tokText,
                        ];
                    }
                }
                $enTexts = array_fill(0, count($origSegs), '');
                $ti = 0;
                $tokenCount = count($enTokens);
                foreach ($origSegs as $i => $seg) {
                    while ($ti < $tokenCount && $enTokens[$ti]['from'] < $seg['to']) {
                        $enTexts[$i] .= $enTokens[$ti]['text'];
                        $ti++;
                    }
                }
                while ($ti < $tokenCount) {
                    $enTexts[max(0, count($origSegs) - 1)] .= $enTokens[$ti]['text'];
                    $ti++;
                }
            } elseif (strtolower((string)($origData['result']['language'] ?? '')) === 'en') {
                $enTexts = array_map(static fn(array $s): string => $s['text'], $origSegs);
            }
            $segments = [];
            foreach ($origSegs as $i => $seg) {
                $segments[] = [
                    'from' => $seg['from'],
                    'to' => $seg['to'],
                    'text' => $seg['text'],
                    'textEn' => ($enTexts !== null && isset($enTexts[$i])) ? trim($enTexts[$i]) : '',
                ];
            }
            return [
                'language' => $origData['result']['language'] ?? null,
                'segments' => $segments,
            ];
        };
        $transcript = null;
        if (is_array($rec['whisper-orig'] ?? null)) {
            $transcript = $foldFrom($rec['whisper-orig'], $rec['whisper-en'] ?? null);
        }
        $transcriptOriginal = null;
        if (is_array($rec['whisper-full-orig'] ?? null)) {
            /* the original recording's own transcript (original timeline) */
            $transcriptOriginal = $foldFrom($rec['whisper-full-orig'], $rec['whisper-full-en'] ?? null);
        }
        $rec['transcript'] = $transcript;
        $rec['transcriptOriginal'] = $transcriptOriginal;
        $recordings[] = $rec;
    }
}

/* ---------- output ---------- */
if ($mode === 'items') {
    /* The attachment/recording state in exactly the shape the question
     * form consumes (questionassentin-common gathering, like the reader) —
     * WITHOUT the sent/verifying block: the ANSWER side loads the complex
     * of a question that was already sent and is being answered now.
     * Still session questionID-scoped. */
    require_once __ROOT__ . '/questionassentin-common.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => true,
        'questionID' => $safeID,
        'items' => qaGatherItems($safeID)['items'],
        'uploadAllowed' => !qaUploadBlocked($safeID),
        'media' => qaReadMediaExtras($safeID),
        'generatedAt' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($mode === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => true,
        'format' => 'questionassentin/1',
        'questionID' => $safeID,
        'generatedAt' => gmdate('c'),
        'question' => ['text' => $questionText],
        'attachments' => $attachments,
        'recordings' => $recordings,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* HTML reader: the same complex, simply readable.
 * NOTE: no .textdiv on this wrapper -- it is loaded INTO the
 * #questionAssentinBox .textdiv of previewquestion.php; a nested
 * fixed-width .textdiv would overflow its container. */
?>
<div id="questionAssentinReader">
  <div class="qaReaderHead"><i>Question-complex reader</i> — <span class="qaReaderId"><?php echo htmlspecialchars($safeID, ENT_QUOTES); ?></span></div>
  <div class="qaReaderSection">
    <div class="qaReaderLabel">Question text:</div>
    <div class="qaReaderText"><?php echo $questionText !== '' ? strip_tags($questionText, '<p><br>') : '<i>(not saved yet)</i>'; ?></div>
  </div>
  <div class="qaReaderSection">
    <div class="qaReaderLabel">Attachments (<?php echo count($attachments); ?>):</div>
<?php if (!$attachments): ?>
    <div class="qaReaderEmpty"><i>none yet</i></div>
<?php else: ?>
    <ul class="qaReaderList">
<?php foreach ($attachments as $a): ?>
      <li>
        <span class="qaReaderKind"><?php echo htmlspecialchars((string)($a['kind'] ?? '?'), ENT_QUOTES); ?></span>
        <?php if (!empty($a['url']) && !empty($a['exists'])): ?>
          <a href="<?php echo htmlspecialchars($a['url'], ENT_QUOTES); ?>" target="_blank" rel="noopener"><?php echo htmlspecialchars((string)($a['name'] ?? $a['stored'] ?? '?'), ENT_QUOTES); ?></a>
        <?php else: ?>
          <?php echo htmlspecialchars((string)($a['name'] ?? $a['stored'] ?? '?'), ENT_QUOTES); ?> <i>(missing)</i>
        <?php endif; ?>
        <?php if (!empty($a['size'])): ?>· <?php echo (int)$a['size']; ?> bytes<?php endif; ?>
      </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
  </div>
  <div class="qaReaderSection">
    <div class="qaReaderLabel">Recordings (<?php echo count($recordings); ?>):</div>
<?php if (!$recordings): ?>
    <div class="qaReaderEmpty"><i>none yet</i></div>
<?php else: ?>
    <ul class="qaReaderList">
<?php foreach ($recordings as $r): ?>
      <li>
        <span class="qaReaderKind"><?php echo htmlspecialchars((string)($r['token'] ?? '?'), ENT_QUOTES); ?></span>
        <?php if (!empty($r['original'])): ?>· <a href="<?php echo htmlspecialchars($r['original'], ENT_QUOTES); ?>">original</a><?php endif; ?>
        <?php if (!empty($r['shortened'])): ?>· <a href="<?php echo htmlspecialchars($r['shortened'], ENT_QUOTES); ?>">shortened</a><?php endif; ?>
        <?php if (isset($r['whisper-orig'])): ?>· transcript (orig): <?php echo count(is_array($r['whisper-orig']) ? $r['whisper-orig'] : []); ?> segments<?php endif; ?>
        <?php if (isset($r['whisper-en'])): ?>· transcript (en): <?php echo count(is_array($r['whisper-en']) ? $r['whisper-en'] : []); ?> segments<?php endif; ?>
      </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
  </div>
</div>
