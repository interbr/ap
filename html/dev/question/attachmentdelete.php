<?php
declare(strict_types=1);
/*
 * attachmentdelete.php — the "×" on an attachment-grid cell moves the
 * attachment (or recording) and ALL its metadata into a trash folder
 * inside its question folder, instead of deleting anything outright.
 *
 *   uploads/<questionID>/trash/<token>*      attachments + sidecars + thumbs
 *   uploads/<questionID>/trash/pages/<token>/  document page images + OCR overlays
 *   recordings/<questionID>/trash/<token>-*  original + shortened + whisper
 *
 * The gatherers (questionassentin-reader.php, questionassentin-format.php)
 * only scan the TOP level of the question folders — a trash/ subdirectory
 * is never listed, so trashed items never reappear in the assentin format.
 *
 * Permissions, restrictive like serveupload.php:
 *   - a bound question-zone session is required (the answer zone may not
 *     delete anything);
 *   - once the question was given to verify or sent (questionissentin.txt
 *     marker) the complex is closed — no more deletions.
 */
define('__ROOT__', dirname(__FILE__));
require_once __ROOT__ . '/recordingconfig.php';
require_once __ROOT__ . '/qa_session.php';
require_once __ROOT__ . '/questionassentin-common.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function d_exit(int $code, array $payload): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* the answer zone never deletes; the question zone only while writing */
if (session_name() === 'HDFEPPANSW') {
    d_exit(403, ['ok' => false, 'error' => 'Deletions are not allowed from the answer zone.']);
}
$safeID = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_SESSION['questionID'] ?? ''));
if ($safeID === '') {
    d_exit(401, ['ok' => false, 'error' => 'No question in progress.']);
}
if (qaUploadBlocked($safeID)) {
    d_exit(409, ['ok' => false, 'error' => 'The question left the writing process — its attachments are closed.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    d_exit(405, ['ok' => false, 'error' => 'POST only.']);
}

$kind = (string)($_POST['kind'] ?? '');
$token = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['token'] ?? ''));
$stored = basename((string)($_POST['stored'] ?? ''));
$stored = preg_match('/^[A-Za-z0-9._ -]+$/', $stored) ? $stored : '';
if ($token === '' && $stored === '') {
    d_exit(400, ['ok' => false, 'error' => 'Nothing to trash: give a token or a stored file name.']);
}

/** Move one file into the trash dir (never outside the question folder).
 * Returns the moved relative name or null. */
function d_move(string $src, string $trashDir): ?string {
    if (!is_file($src)) { return null; }
    if (!is_dir($trashDir)) {
        if (!@mkdir($trashDir, 0775, true)) { return null; }
        /* mkdir() is masked by the umask — force group-writable so the
         * server admins (group www-data) can manage the trash afterwards */
        @chmod($trashDir, 0775);
    }
    $dest = $trashDir . '/' . basename($src);
    if (is_file($dest)) { /* keep both: suffix before the extension */
        $n = 1;
        do { $dest = $trashDir . '/' . basename($src) . '.' . (++$n - 1); } while (is_file($dest) && $n < 100);
    }
    if (!@rename($src, $dest)) {
        /* cross-device fallback: copy + unlink */
        if (!@copy($src, $dest) || !@unlink($src)) { return null; }
    }
    @chmod($dest, 0664);
    return basename($dest);
}

/** Move a whole directory tree (e.g. pages/<token>/) into the trash. */
function d_move_dir(string $srcDir, string $trashDir): bool {
    if (!is_dir($srcDir)) { return false; }
    $dest = $trashDir . '/' . basename($srcDir);
    if (is_dir($dest)) { return false; }
    if (@rename($srcDir, $dest)) { return true; }
    if (!@mkdir($dest, 0775, true)) { return false; }
    @chmod($dest, 0775); /* umask-safe: keep it group-writable */
    $ok = true;
    foreach (scandir($srcDir) ?: [] as $f) {
        if ($f === '.' || $f === '..') { continue; }
        $s = $srcDir . '/' . $f;
        if (is_dir($s)) { $ok = d_move_dir($s, $dest) && $ok; }
        else { $ok = (d_move($s, $dest) !== null) && $ok; }
    }
    @rmdir($srcDir);
    return $ok;
}

$moved = [];
$missing = [];

if ($kind === 'recording') {
    /* ---------- recordings/<qid>/<token>-original/shortened/whisper ---------- */
    $recDir = RECORDINGS_DIR . '/' . $safeID;
    if (!is_dir($recDir)) {
        d_exit(404, ['ok' => false, 'error' => 'No recordings for this question.']);
    }
    $trashDir = $recDir . '/trash';
    foreach (scandir($recDir) ?: [] as $f) {
        if ($f === '.' || $f === '..' || $f === 'trash') { continue; }
        /* strictly the token's own files: <token>-original.webm, -shortened…,
         * -whisper-orig.json, -whisper-en.json */
        if ($token !== '' && preg_match('/^' . preg_quote($token, '/') . '-(original|shortened|whisper-orig|whisper-en|whisper-full-orig|whisper-full-en)\.[A-Za-z0-9]+$/i', $f)) {
            $dest = d_move($recDir . '/' . $f, $trashDir);
            if ($dest !== null) { $moved[] = 'recordings/' . $safeID . '/trash/' . $dest; }
            else { $missing[] = $f; }
        }
    }
} else {
    /* ---------- attachments: sidecar + stored file + thumbs + pages ---------- */
    $attDir = UPLOADS_DIR . '/' . $safeID;
    if (!is_dir($attDir)) {
        d_exit(404, ['ok' => false, 'error' => 'No uploads for this question.']);
    }
    /* find the sidecar: by token, or by the stored file it points to */
    $metaFile = null;
    if ($token !== '' && is_file($attDir . '/' . $token . '.json')) {
        $metaFile = $attDir . '/' . $token . '.json';
    } else {
        foreach (glob($attDir . '/*.json') ?: [] as $mf) {
            if (basename($mf) === 'mediaextras.json') { continue; }
            $m = json_decode((string)file_get_contents($mf), true);
            if (is_array($m) && ($stored !== '' && basename((string)($m['stored'] ?? '')) === $stored)) {
                $metaFile = $mf;
                $token = basename($mf, '.json');
                break;
            }
        }
    }
    if ($metaFile === null) {
        d_exit(404, ['ok' => false, 'error' => 'Attachment not found (maybe already trashed).']);
    }
    $meta = json_decode((string)file_get_contents($metaFile), true);
    if (!is_array($meta)) { $meta = []; }
    $trashDir = $attDir . '/trash';

    /* 1. the stored file itself (authoritative from the sidecar) */
    $storedName = basename((string)($meta['stored'] ?? ''));
    if ($storedName !== '' && is_file($attDir . '/' . $storedName)) {
        $dest = d_move($attDir . '/' . $storedName, $trashDir);
        if ($dest !== null) { $moved[] = 'uploads/' . $safeID . '/trash/' . $dest; } else { $missing[] = $storedName; }
    }
    /* 2. every other top-level file that belongs to this token
     *    (sidecar json, office thumbnails, superfile html, converted pdfs) */
    foreach (scandir($attDir) ?: [] as $f) {
        if ($f === '.' || $f === '..' || $f === 'trash' || $f === 'pages' || $f === 'mediaextras.json') { continue; }
        if ($f === basename($metaFile) || !is_file($attDir . '/' . $f)) { continue; }
        if ($token !== '' && preg_match('/^' . preg_quote($token, '/') . '[-.]/', $f)) {
            $dest = d_move($attDir . '/' . $f, $trashDir);
            if ($dest !== null) { $moved[] = 'uploads/' . $safeID . '/trash/' . $dest; } else { $missing[] = $f; }
        }
    }
    /* 3. the sidecar json last (it is the record of what was here) */
    $dest = d_move($metaFile, $trashDir);
    if ($dest !== null) { $moved[] = 'uploads/' . $safeID . '/trash/' . $dest; }
    /* 4. page images + OCR overlays and the image thumbnail under pages/ */
    $pagesDir = $attDir . '/pages';
    if (is_dir($pagesDir)) {
        if ($token !== '' && is_dir($pagesDir . '/' . $token)) {
            if (d_move_dir($pagesDir . '/' . $token, $trashDir . '/pages')) {
                $moved[] = 'uploads/' . $safeID . '/trash/pages/' . $token . '/';
            }
        }
        foreach (scandir($pagesDir) ?: [] as $f) {
            if ($f === '.' || $f === '..') { continue; }
            if ($token !== '' && preg_match('/^' . preg_quote($token, '/') . '[-.]/', $f)) {
                $dest = d_move($pagesDir . '/' . $f, $trashDir . '/pages');
                if ($dest !== null) { $moved[] = 'uploads/' . $safeID . '/trash/pages/' . $dest; }
            }
        }
    }
    /* a cloud document also lives in Nextcloud — noted, not deleted here */
    $note = !empty($meta['nextcloudUrl'])
        ? 'The copy in Nextcloud was left in place.'
        : null;
    d_exit(200, ['ok' => true, 'trashed' => $moved, 'missing' => $missing, 'note' => $note]);
}

d_exit(200, ['ok' => true, 'trashed' => $moved, 'missing' => $missing]);
