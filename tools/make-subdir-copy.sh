#!/usr/bin/env bash
# make-subdir-copy.sh -- regenerate the test copy of the site under html/<SUBDIR>
#
# The application was written to be served from the webroot, so a copy in a
# subdirectory needs three adjustments:
#   1. absolute URLs ("/css/...", "/question", jQuery .load('/answer/...'))
#      rewritten depth-aware to relative paths. References preceded by a PHP
#      string concatenation dot (e-mail links built from $aphost) are NOT
#      touched -- they are prefixed by $aphost, which the test config sets
#      to https://hdfepp.io/<SUBDIR>.
#   2. php/ copied INSIDE the copy (html/<SUBDIR>/php/) because every script
#      does dirname(dirname(__FILE__)).'/php/configuration.php'. The copy's
#      php/ directory gets a deny-all .htaccess so credentials are not served.
#   3. the copy gets its own configuration.php (test database, $aphost with
#      subdirectory).
#
# The generated copy is git-ignored. Re-run this script after code changes.
# Test DB: create it with content/sql-hdfepp-test.sql (not in git, contains
# personal data) before using the copy:
#   mariadb -u <user> -p -e "CREATE DATABASE hdfepp_test CHARACTER SET utf8mb4"
#   mariadb -u <user> -p hdfepp_test < content/sql-hdfepp-test.sql

set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
SUBDIR="${1:-dev}"
SRC="$REPO/html"
DST="$REPO/html/$SUBDIR"
TESTDB="${TESTDB:-hdfepp_test}"

if [ -z "$SUBDIR" ] || [[ ! "$SUBDIR" =~ ^[a-z0-9_-]+$ ]]; then
    echo "Usage: $0 <subdir-name>" >&2
    exit 1
fi
if [ "$SUBDIR" = "dev" ] && [ "$REPO" = "$(pwd)" ]; then :; fi

echo ">> rsync html/ -> html/$SUBDIR/"
mkdir -p "$DST"
# /$SUBDIR keeps the copy from rsyncing itself; /php is the generated symlink
# (see below) that must survive --delete.
rsync -a --delete --exclude "/$SUBDIR" --exclude "/php" "$SRC/" "$DST/"

echo ">> copy php/ -> html/$SUBDIR/php/ (deny-all .htaccess inside)"
rm -rf "$DST/php"
cp -a "$REPO/php" "$DST/php"
cat > "$DST/php/.htaccess" <<'EOF'
# Configuration and libraries must never be served from the web copy.
Require all denied
EOF

# Sub-pages resolve includes as __ROOT__ . '/../php/...', i.e. html/php --
# a sibling of the webroot. Point that path at the COPY's own php/ (test
# configuration.php, deny-all .htaccess). The live site references nothing
# under html/php.
if [ "$(readlink "$SRC/php" 2>/dev/null)" != "$SUBDIR/php" ]; then
    ln -sfn "$SUBDIR/php" "$SRC/php"
    echo ">> symlink html/php -> $SUBDIR/php created"
fi

echo ">> write test configuration.php (db=$TESTDB, aphost=.../$SUBDIR)"
cp "$REPO/php/configuration.php" "$DST/php/configuration.php"
sed -i \
    -e "s/^\$db *= *'[^']*';\$/\$db = '$TESTDB';/" \
    -e "s#^\$aphost *= *'[^']*'#\$aphost = 'https://hdfepp.io/$SUBDIR'#" \
    "$DST/php/configuration.php"

echo ">> depth-aware rewrite of absolute URLs"
php "$REPO/tools/rewrite-urls.php" "$DST"

echo ">> fix __ROOT__ in top-level files (depth 0)"
# In the original, root files sit in the webroot, so dirname(dirname(__FILE__))
# points at the repo root. In the copy, top-level files are one level deeper;
# collapse the chain so __ROOT__ = html/<SUBDIR>/ and /php/ resolves inside
# the copy.
for f in "$DST"/*.php; do
    [ -e "$f" ] || continue
    sed -i 's/dirname(dirname(__FILE__))/dirname(__FILE__)/g' "$f"
done

echo ">> lint copied PHP files"
find "$DST" -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null
echo ">> done. Test DB setup: see header of this script."
