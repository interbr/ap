<?php
declare(strict_types=1);
/*
 * qa_session.php — session bootstrap for the question-complex endpoints.
 *
 * The question zone (writequestion/openquestion) and the answer zone
 * (answer/index.php) can be open in the SAME browser at the same time.
 * A single PHP session cannot serve both contexts: whichever zone bound
 * $_SESSION['questionID'] last would win, and a recording or upload made
 * in the other tab would land on the wrong question (or fail). Therefore
 * the answer zone uses its OWN session cookie (HDFEPPANSW, see
 * answer/index.php and answer/answer.php) and marks its requests with
 * qa_zone=answer (jQuery ajaxPrefilter + media/thumb URLs in
 * attachmentarea.php, answer context).
 *
 * Session choice here:
 *   - requests marked qa_zone=answer  → the HDFEPPANSW (answer) session;
 *   - everything else                 → the default (question) session,
 *     falling back to the answer session when the question session is
 *     empty (e.g. the old flow before the zone marker existed).
 */

$qaZone = '';
if (isset($_GET['qa_zone']) && in_array($_GET['qa_zone'], ['answer', 'question'], true)) {
    $qaZone = (string)$_GET['qa_zone'];
} elseif (($_SERVER['HTTP_X_HDFEPP_ZONE'] ?? '') === 'answer') {
    $qaZone = 'answer';
}

if ($qaZone === 'answer') {
    session_name('HDFEPPANSW');
    session_start();
    return;
}

session_start();

/* qa_zone=question: the write zone explicitly — never fall back to the
 * answer session, even when the question session is empty (a stale
 * question session with an HDFEPPANSW cookie present used to land the
 * write-zone POSTs on the answer session → empty questionID → 400) */
if ($qaZone !== 'question' && empty($_SESSION['questionID']) && !empty($_COOKIE['HDFEPPANSW'])) {
    session_write_close();
    session_name('HDFEPPANSW');
    session_start();
}

/* stale question session recovery: a long-open write tab's session may
 * have been garbage-collected — its ajax then carried no questionID and
 * mediasettings.php answered 400 "No question ID" on a symbol drop. The
 * page sends its question id (qa_id); re-bind it when that question is
 * still open (no sent marker) — exactly what openquestion.php does when
 * the write flow starts. Never binds sent/verifying questions. */
if ($qaZone === 'question' && empty($_SESSION['questionID']) && isset($_GET['qa_id'])) {
    $qaId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$_GET['qa_id']);
    if ($qaId !== '' && strlen($qaId) <= 64) {
        if (!defined('QA_DATA_DIR')) { define('QA_DATA_DIR', '/var/www/data_hdfepp.io'); }
        if (!is_file(QA_DATA_DIR . '/uploads/' . $qaId . '/questionissentin.txt')) {
            $_SESSION['questionID'] = $qaId;
        }
    }
}
