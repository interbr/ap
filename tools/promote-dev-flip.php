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
    if (strpos($s, 'php-dev/') === false) {
        continue;
    }
    $dir    = dirname($rel);
    $depth  = ($dir === '.' ? 0 : substr_count($dir, '/') + 1);
    $levels = $depth + 1;                           // dirname(__FILE__, N) -> ap/html

    $new = preg_replace_callback(
        '/define\(\s*([\'"])(__ROOT__)\1\s*,\s*dirname\(__FILE__\)\s*\)\s*;/',
        function ($m) use ($levels) {
            return "define({$m[1]}__ROOT__{$m[1]}, dirname(__FILE__, {$levels}));";
        },
        $s
    );
    $new = preg_replace(
        "/(__ROOT__\s*\.\s*)([''])\/(?:\.\.\/)*php-dev\//",
        '$1$2/../php/',
        $new
    );
    if ($new !== $s && $new !== null) {
        file_put_contents($path, $new);
        $changed++;
    }
}
echo ">> config flipped in {$changed} file(s)\n";
