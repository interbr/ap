#!/usr/bin/env bash
# promote-dev.sh -- make the /dev working copy productive at the webroot /
#
# Inverse of tools/make-subdir-copy.sh: html/dev/ has become the active
# development tree (question/answer attachment system, transcripts, recall
# logic), so promoting it is a copy dev -> html plus a config flip:
#
#   1. rsync html/dev/ -> html/ WITHOUT --delete. Runtime data stays local
#      (question/recordings/, uploads/, .gitignore, *.log). Production files
#      that /dev does not have are left untouched and reported.
#
#   2. In every promoted .php file, uniformise the config wiring so it
#      resolves to ap/php (LIVE database) at ANY directory depth:
#        define('__ROOT__', dirname(__FILE__));            (dev form)
#      becomes
#        define('__ROOT__', dirname(__FILE__, N));         N = depth + 1
#      so __ROOT__ is always ap/html, and every
#        __ROOT__ . '/(../)*php-dev/<lib>'
#      becomes
#        __ROOT__ . '/../php/<lib>'
#      -> ap/php/<lib>.  (The live tree mixes '/php/' and '/../php/'
#      conventions per file; the promoted files use the uniform '/../php/'
#      form everywhere instead of restoring the old mixed style.)
#      The dev configuration (php-dev/configuration.php: db hdfepp_test,
#      $aphost https://hdfepp.io/dev) is thereby replaced by the LIVE
#      ap/php/configuration.php (db hdfepp, $aphost https://hdfepp.io) --
#      no configuration file itself is copied or edited.
#
#   3. php -l every changed file. Any failure aborts with a non-zero exit.
#
# Safety:
#   - DRY RUN by default: pass --go to actually write.
#   - html/ is tracked by git: `git status html/` shows exactly what the
#     promotion changed, `git checkout -- html/` reverts it entirely.
#   - Run make-subdir-copy.sh afterwards if html/dev should be re-synced
#     the other way (careful: it uses --delete and would erase dev-only
#     work; that is why promotion does not).
#
# Usage:
#   tools/promote-dev.sh          # dry run: show the plan
#   tools/promote-dev.sh --go     # apply

set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$REPO/html/dev"
DST="$REPO/html"

GO=0
if [ "${1:-}" = "--go" ]; then GO=1; elif [ -n "${1:-}" ]; then
    echo "Usage: $0 [--go]" >&2; exit 1
fi

if [ ! -d "$SRC" ]; then echo "ERROR: $SRC not found" >&2; exit 1; fi
if [ ! -f "$REPO/php/configuration.php" ]; then
    echo "ERROR: $REPO/php/configuration.php not found" >&2; exit 1
fi

if [ "$GO" = 1 ]; then echo ">> PROMOTING html/dev/ -> html/ (live)"; else
    echo ">> DRY RUN -- nothing is written (pass --go to apply)"; fi

# ---------------------------------------------------------------- 1. copy
EXCLUDES=(
    --exclude '/dev'            # never rsync the copy onto itself
    --exclude '/question/recordings/'
    --exclude '/uploads/'
    --exclude '/.gitignore'
    --exclude '*.log'
)

echo ">> files that exist ONLY in production (left untouched):"
comm -23 \
    <(cd "$DST" && find . -path ./dev -prune -o -type f -print | sort) \
    <(cd "$SRC" && find . -path ./question/recordings -prune -o \
        -path ./uploads -prune -o -name .gitignore -prune -o \
        -type f -print | sort) \
    | sed 's/^/     /' || true

if [ "$GO" = 1 ]; then
    rsync -a --itemize-changes "${EXCLUDES[@]}" "$SRC/" "$DST/" \
        | grep -E '^[<>ch.]' | sed 's/^/     /' || true
else
    rsync -an --itemize-changes "${EXCLUDES[@]}" "$SRC/" "$DST/" \
        | grep -E '^[<>ch.]' | sed 's/^/     /' || true
fi

# ------------------------------------------------- 2. flip config wiring
if [ "$GO" = 0 ]; then
    echo ">> (dry run) config flip would be applied to php files containing 'php-dev/'"
    grep -rl "php-dev/" "$SRC" --include='*.php' | wc -l | sed 's/^/     files: /'
    echo ">> done (dry run)."
    exit 0
fi

echo ">> flipping config wiring to the LIVE ap/php in promoted files"
php -r '
$dst = $argv[1];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dst, FilesystemIterator::SKIP_DOTS));
$changed = 0; $failed = [];
foreach ($rii as $file) {
    if (!$file->isFile() || substr($file->getFilename(), -4) !== ".php") continue;
    $path = $file->getPathname();
    $rel  = substr($path, strlen(rtrim($dst, "/")) + 1);
    if ($rel === "dev" || strpos($rel, "dev/") === 0) continue;               // the dev copy itself
    if (strpos($rel, "question/recordings/") === 0 || strpos($rel, "uploads/") === 0) continue;
    $s = file_get_contents($path);
    if (strpos($s, "php-dev/") === false) continue;
    $dir  = dirname($rel);
    $depth = ($dir === "." ? 0 : substr_count($dir, "/") + 1);
    $levels = $depth + 1;                        // dirname(__FILE__, N) -> ap/html
    $new = preg_replace_callback(
        "/define\\(\\s*([\"'\"'\"'])__ROOT__\\1\\s*,\\s*dirname\\(__FILE__\\)\\s*\\)\\s*;/",
        function ($m) use ($levels) {
            return "define({$m[1]}__ROOT__{$m[1]}, dirname(__FILE__, " . $levels . "));";
        },
        $s
    );
    // __ROOT__ . "/(../)*php-dev/x"  ->  __ROOT__ . "/../php/x"
    $new = preg_replace(
        "/(__ROOT__\\s*\\.\\s*)([\"'\"'\"'])\\/(?:\\.\\.\\/)*php-dev\\//",
        "\$1\$2/../php/",
        $new
    );
    if ($new !== $s) {
        file_put_contents($path, $new);
        $changed++;
    }
}
echo ">> config flipped in $changed file(s)\n";
' "$DST"

# ------------------------------------------------------------ 3. lint
echo ">> linting all promoted php files"
FAIL=0
while IFS= read -r -d '' f; do
    php -l "$f" > /dev/null 2>&1 || { echo "   LINT FAIL: $f"; FAIL=1; }
done < <(find "$DST" -name '*.php' -not -path "$DST/dev/*" -print0)
if [ "$FAIL" = 1 ]; then
    echo ">> LINT ERRORS -- fix before serving. Revert with: git -C $REPO checkout -- html/"
    exit 1
fi

echo ">> promotion complete."
echo "   Review:  git -C $REPO status --short html/"
echo "   Revert:  git -C $REPO checkout -- html/"
echo "   NOTE: php-fpm serves the new code immediately; the LIVE database"
echo "         (hdfepp) and \$aphost https://hdfepp.io are now in effect."
