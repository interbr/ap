#!/usr/bin/env php
<?php
// rewrite-urls.php <copy-root>
// Depth-aware rewrite of absolute web paths ("/css/...", "/question", ...)
// to relative ones inside a subdirectory copy of html/.
//
// Only references preceded by "=" (HTML attributes: href/src) or "("
// (jQuery .load(...)) are rewritten. References preceded by a PHP string
// concatenation dot are e-mail link fragments that get prefixed by $aphost
// and must stay as-is.
//
// Examples (file in question/ => depth 1, prefix "../"):
//   href="/css/styles.css"        -> href="../css/styles.css"
//   .load('/answer/answer.php')   -> .load('../answer/answer.php')
//   $host . '/agentstatus/...'    -> untouched (e-mail link via $aphost)

$root = $argv[1] ?? '';
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "Usage: rewrite-urls.php <copy-root>\n");
    exit(1);
}

$tokens = '(css|js|question|answer|signup|forward|publish|agentstatus'
        . '|latest\.php|about\.php|impressum_imprint\.php|datenschutz_privacy\.php'
        . '|favicon\.ico|robots\.txt)';

$rii = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);

$rewritten = 0;
foreach ($rii as $file) {
    if (!$file->isFile() || !preg_match('/\.(php|js|css)$/', $file->getFilename())) {
        continue;
    }
    $path  = $file->getPathname();
    $rel   = substr($path, strlen(rtrim($root, '/')) + 1);
    if ($rel === 'php' || str_starts_with($rel, 'php/')) {
        continue; // safety net: a stray php/ dir would carry no web URLs,
                  // and code like ("/"...) must not be touched
    }
    $dir   = dirname($rel);
    // 'index.php' -> depth 0; 'answer/x.php' -> depth 1; 'a/b/x.php' -> depth 2
    $depth = ($dir === '.' ? 0 : substr_count($dir, '/') + 1);
    $prefix = str_repeat('../', $depth);

    $s   = file_get_contents($path);
    // href="/" (site title link) must point to the copy's own root
    $rootRef = ($prefix === '' ? './' : $prefix);
    $new = preg_replace('/(?<=[=(])(["\'])\/(?=["\'])/', '$1' . $rootRef, $s);
    $new = preg_replace(
        '/(?<=[=(])(["\'])\/' . $tokens . '/',
        '$1' . $prefix . '$2',
        $new ?? $s
    );
    if ($new !== null && $new !== $s) {
        file_put_contents($path, $new);
        $rewritten++;
        echo "  rewritten: {$rel}\n";
    } elseif ($new === null) {
        fwrite(STDERR, "  REGEX ERROR in {$rel}: " . preg_last_error_msg() . "\n");
    }
}
echo ">> {$rewritten} file(s) rewritten\n";
