<?php
// promote-dev-flip.php -- config-flip step of tools/promote-dev.sh
// Usage: php promote-dev-flip.php <dst-root>
//
// Uniformises the config wiring of PROMOTED php files (dev form) so it
// resolves to the LIVE ap/php at any directory depth:
//   define('__ROOT__', dirname(__FILE__));
//     -> define('__ROOT__', dirname(__FILE__, N));   N = depth + 1  (= ap/html)
//   __ROOT__ . '/(../)*php-dev/<lib>'
//     -> __ROOT__ . '/../php/<lib>'                  (= ap/php, live db hdfepp)
// Files without a php-dev reference are left untouched.

declare(strict_types=1);

$dst = $argv[1] ?? '';
if ($dst === '' || !is_dir($dst)) {
    fwrite(STDERR, "usage: php promote-dev-flip.php <dst-root>\n");
    exit(1);
}
$dst = rtrim($dst, '/');

$rii = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($dst, FilesystemIterator::SKIP_DOTS)
);
$changed = 0;
foreach ($rii as $file) {
    if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') {
        continue;
    }
    $path = $file->getPathname();
    $rel  = substr($path, strlen($dst) + 1);
    if ($rel === 'dev' || strpos($rel, 'dev/') === 0) {
        continue;                                   // the dev copy itself
    }
    if (strpos($rel, 'question/recordings/') === 0 || strpos($rel, 'uploads/') === 0) {
        continue;                                   // runtime data
    }
    $s = file_get_contents($path);
    $new = $s;
    if (strpos($s, 'php-dev/') !== false) {
        $dir    = dirname($rel);
        $depth  = ($dir === '.' ? 0 : substr_count($dir, '/') + 1);
        $levels = $depth + 1;                       // dirname(__FILE__, N) -> ap/html

        $new = preg_replace_callback(
            '/define\(\s*([\'"])(__ROOT__)\1\s*,\s*dirname\(__FILE__\)\s*\)\s*;/',
            function ($m) use ($levels) {
                return "define({$m[1]}__ROOT__{$m[1]}, dirname(__FILE__, {$levels}));";
            },
            $new
        );
        $new = preg_replace(
            "/(__ROOT__\s*\.\s*)(['\"])\/(?:\.\.\/)*php-dev\//",
            '$1$2/../php/',
            $new
        );
    }
    // Same-dir includes: in the dev tree __ROOT__ was the file's own
    // directory, so `__ROOT__ . '/qa_session.php'` meant "next to me".
    // After the depth flip __ROOT__ is the webroot -- rewrite to __DIR__
    // when (and only when) the target exists in the file's own directory.
    $new = preg_replace_callback(
        "/__ROOT__(\s*\.\s*)(['\"])\/([A-Za-z0-9_.\-]+)\g{2}/",
        function ($m) use ($path) {
            $same = dirname($path) . '/' . $m[3];
            if (is_file($same)) {
                return "__DIR__{$m[1]}{$m[2]}/{$m[3]}{$m[2]}";
            }
            return $m[0];
        },
        $new
    );
    if ($new !== $s && $new !== null) {
        file_put_contents($path, $new);
        $changed++;
    }
}
echo ">> config flipped in {$changed} file(s)\n";
