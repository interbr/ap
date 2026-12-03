#!/usr/bin/env bash
# make-subdir-copy.sh -- regenerate the test copy of the site under html/<SUBDIR>
#
# The application was written to be served from the webroot, so a copy in a
# subdirectory needs these adjustments:
#
#   1. absolute URLs ("/css/...", "/question", jQuery .load('/answer/...'))
#      rewritten depth-aware to relative paths by tools/rewrite-urls.php.
#      References preceded by a PHP string concatenation dot (e-mail links
#      built from $aphost) are NOT touched -- they are prefixed by $aphost,
#      which the test configuration sets to https://hdfepp.io/<SUBDIR>.
#
#   2. NO php/ directory inside the webroot. The library/config code lives in
#      ap/php (live) and ap/php-dev (test copy), both OUTSIDE html/ and thus
#      not web-servable. Every include in html/<SUBDIR>/** is rewritten from
#         __ROOT__ . '/php/...'        (top-level files, after __ROOT__ fix)
#         __ROOT__ . '/../php/...'     (sub-pages)
#      to
#         __ROOT__ . '/../../php-dev/...'
#      so that __ROOT__ = html/<SUBDIR> resolves to ap/php-dev.
#
#   3. top-level files of the copy sit one level deeper than in the original,
#      so dirname(dirname(__FILE__)) (the original __ROOT__) is collapsed to
#      dirname(__FILE__) -- making __ROOT__ = html/<SUBDIR> for those, too.
#
#   4. the copy gets its own configuration.php inside ap/php-dev (test
#      database, $aphost with subdirectory).
#
# The generated copy (html/<SUBDIR>/ and ap/php-dev/) is git-ignored.
# Re-run this script after code changes.
#
# Test DB: create it with content/sql-hdfepp-test.sql (not in git, contains
# personal data) before using the copy:
#   mariadb -u <user> -p -e "CREATE DATABASE hdfepp_test CHARACTER SET utf8mb4"
#   mariadb -u <user> -p hdfepp_test < content/sql-hdfepp-test.sql

set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
SUBDIR="${1:-dev}"
SRC="$REPO/html"
DST="$REPO/html/$SUBDIR"
PHPDEV="$REPO/php-dev"
TESTDB="${TESTDB:-hdfepp_test}"

if [ -z "$SUBDIR" ] || [[ ! "$SUBDIR" =~ ^[a-z0-9_-]+$ ]]; then
    echo "Usage: $0 <subdir-name>" >&2
    exit 1
fi

echo ">> rsync html/ -> html/$SUBDIR/"
mkdir -p "$DST"
# /$SUBDIR keeps the copy from rsyncing itself.
rsync -a --delete --exclude "/$SUBDIR" "$SRC/" "$DST/"

# clean up leftovers from earlier generator versions
rm -rf "$DST/php"
if [ -L "$SRC/php" ]; then rm -f "$SRC/php"; echo ">> removed obsolete symlink html/php"; fi

# feature preview: tools/dev-overlay/ is copied on top of the plain mirror
OVL="$REPO/tools/dev-overlay"
if [ -d "$OVL" ]; then
    echo ">> applying dev overlay (tools/dev-overlay)"
    rsync -a "$OVL/" "$DST/"
    rm -f "$DST/README.md"
fi

echo ">> collapse __ROOT__ to the file's own directory (all copied PHP files)"
# Every copied file is one level deeper than its original, so the original
# dirname(dirname(__FILE__)) chains (also triple-nested) resolve differently.
# Removing one dirname level at a time until stable makes __ROOT__ = the
# file's own directory everywhere; combined with the depth-aware include
# rewrite below this always resolves to ap/php-dev.
for _ in 1 2 3; do
    grep -rlq 'dirname(dirname(' "$DST" --include='*.php' || break
    find "$DST" -name '*.php' -exec sed -i 's/dirname(dirname(__FILE__))/dirname(__FILE__)/g' {} +
done

echo ">> rewrite all php includes to ap/php-dev (depth-aware)"
php -r '
$root = $argv[1];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$n = 0;
foreach ($rii as $file) {
    if (!$file->isFile() || substr($file->getFilename(), -4) !== ".php") continue;
    $path = $file->getPathname();
    $rel  = substr($path, strlen(rtrim($root, "/")) + 1);
    $dir  = dirname($rel);
    $depth = ($dir === "." ? 0 : substr_count($dir, "/") + 1);
    // from the file'"'"'s own directory (= __ROOT__ after the collapse) up to ap/:
    // depth 0 (html/dev/x.php)        -> ../../php-dev
    // depth 1 (html/dev/a/x.php)      -> ../../../php-dev
    $up = str_repeat("../", $depth + 2);
    $s = file_get_contents($path);
    // covers __ROOT__ . "/php/", __ROOT__."/php/", __ROOT__ . "/../php/",
    // __ROOT__ . "/../../php/" etc.
    $new = preg_replace(
        "/(__ROOT__\\s*\\.\\s*)([\"'"'"'])\\/(?:\\.\\.\\/)*php\\//",
        "\$1\$2/" . $up . "php-dev/",
        $s
    );
    if ($new !== $s) { file_put_contents($path, $new); $n++; }
}
echo ">> includes rewritten in $n file(s)\n";
' "$DST"

echo ">> maintain $PHPDEV (outside the webroot)"
mkdir -p "$PHPDEV"
rsync -a --delete --exclude 'configuration.php' "$REPO/php/" "$PHPDEV/"
cp "$REPO/php/configuration.php" "$PHPDEV/configuration.php"
sed -i \
    -e "s/^\$db *= *'[^']*';\$/\$db = '$TESTDB';/" \
    -e "s#^\$aphost *= *'[^']*'#\$aphost = 'https://hdfepp.io/$SUBDIR'#" \
    "$PHPDEV/configuration.php"
grep -nE '^\$(db|aphost) ' "$PHPDEV/configuration.php"

echo ">> depth-aware rewrite of absolute URLs"
php "$REPO/tools/rewrite-urls.php" "$DST"

echo ">> lint copied PHP files"
find "$DST" "$PHPDEV" -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null
echo ">> done. Test DB setup: see header of this script."
