<?php
declare(strict_types=1);
/*
 * tldlist.php — the current top-level domains (IANA), for the paste box.
 *
 * The paste box recognizes website addresses WITHOUT a scheme
 * ("example.com/question"). The last domain label must be a real TLD:
 * the list is fetched from IANA and cached in
 *   /var/www/data_hdfepp.io/tld/tlds-alpha-by-domain.txt
 * (refreshed here when older than 7 days; the cached copy is served when
 * IANA is unreachable). No session involved — a TLD list is public.
 */
$tldFile = '/var/www/data_hdfepp.io/tld/tlds-alpha-by-domain.txt';
if (!is_file($tldFile) || filemtime($tldFile) < time() - 7 * 86400) {
    $fresh = @file_get_contents('https://data.iana.org/TLD/tlds-alpha-by-domain.txt', false,
        stream_context_create(['http' => ['timeout' => 8]]));
    if ($fresh !== false && strpos($fresh, 'tlds-alpha-by-domain') !== false) {
        @mkdir(dirname($tldFile), 0775, true);
        $tmp = $tldFile . '.tmp';
        if (@file_put_contents($tmp, $fresh) !== false) { @rename($tmp, $tldFile); }
    }
}
$tlds = [];
foreach (@file($tldFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') { continue; }
    $tlds[] = strtolower($line);
}
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: public, max-age=86400');
echo json_encode([
    'ok' => true,
    'count' => count($tlds),
    'tlds' => $tlds,
    'listUpdated' => is_file($tldFile) ? gmdate('c', (int)filemtime($tldFile)) : null,
]);
