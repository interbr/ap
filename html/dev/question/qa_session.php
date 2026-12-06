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
if (isset($_GET['qa_zone']) && $_GET['qa_zone'] === 'answer') {
    $qaZone = 'answer';
} elseif (($_SERVER['HTTP_X_HDFEPP_ZONE'] ?? '') === 'answer') {
    $qaZone = 'answer';
}

if ($qaZone === 'answer') {
    session_name('HDFEPPANSW');
    session_start();
    return;
}

session_start();

if (empty($_SESSION['questionID']) && !empty($_COOKIE['HDFEPPANSW'])) {
    session_write_close();
    session_name('HDFEPPANSW');
    session_start();
}
