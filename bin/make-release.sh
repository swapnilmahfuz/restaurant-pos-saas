#!/usr/bin/env bash
# Builds the zip the owner uploads to the hosting: the app WITH its vendor folder, without tests, docs, .env or dev files.
# Usage: bin/make-release.sh v1.0.0 [output-dir]      (run it with PHP 8.3 and Composer 2)
set -euo pipefail
VERSION="${1:?usage: make-release.sh <version> [output-dir]}"
[[ "$VERSION" =~ ^v[0-9]+\.[0-9]+\.[0-9]+([-.][A-Za-z0-9.]+)?$ ]] || { echo "version must look like v1.2.3" >&2; exit 1; }
OUT="$(cd "${2:-.}" && pwd)"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
APP="$STAGE/restaurant-pos"
mkdir -p "$APP"

# 1. tracked files only (git archive never includes .env, vendor or local junk)
git -C "$HERE" archive --format=tar HEAD . | tar -x -C "$APP"
rm -rf "$APP/tests" "$APP/docs" "$APP/bin" "$APP/.github" "$APP/phpunit.xml" "$APP/phpunit.mariadb.xml" "$APP/AGENTS.md" "$APP/README.md" "$APP/.env" "$APP/.editorconfig" "$APP/.gitattributes" "$APP/.gitignore"

# 2. production packages only
(cd "$APP" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist -q)
find "$APP/vendor" -name .git -type d -prune -exec rm -rf {} + 2>/dev/null || true

# 3. empty writable folders; no cached files (the site builds its own)
mkdir -p "$APP"/storage/{app/private,app/public,framework/cache/data,framework/sessions,framework/views,logs} "$APP/bootstrap/cache"
find "$APP/storage" "$APP/bootstrap/cache" -type f ! -name .gitignore -delete 2>/dev/null || true

# 4. if the host cannot point the domain at public/, this sends every request there
cat > "$APP/.htaccess" <<'HT'
# Fallback when the domain's document root is this folder instead of public/
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/public/
    RewriteRule ^(.*)$ public/$1 [L]
</IfModule>
HT

# 5. the version, the install key (random, different in every zip) and the file list used to remove old files on update
echo "$VERSION" > "$APP/VERSION"
head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$APP/INSTALL-KEY.txt"; echo >> "$APP/INSTALL-KEY.txt"
(cd "$APP" && find . -type f ! -path './storage/*' ! -path './bootstrap/cache/*' ! -name INSTALL-KEY.txt ! -name MANIFEST.txt ! -name .env | sed 's#^\./##' | LC_ALL=C sort > MANIFEST.txt)

# 6. zip
(cd "$STAGE" && zip -qr "$OUT/restaurant-pos-$VERSION.zip" restaurant-pos)
echo "$OUT/restaurant-pos-$VERSION.zip"
