#!/usr/bin/env bash
# Checks a release zip: the right files are in, the wrong ones are out, and the app starts.
set -euo pipefail
ZIP="$(readlink -f "${1:?usage: check-release.sh <zip>}")"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
unzip -q "$ZIP" -d "$T"
A="$T/restaurant-pos"
fail() { echo "RELEASE CHECK FAILED: $1" >&2; exit 1; }
for f in vendor/autoload.php public/install.php public/install.css public/index.php app/Support/Installer.php INSTALL-KEY.txt VERSION MANIFEST.txt .env.example artisan .htaccess; do [ -e "$A/$f" ] || fail "missing $f"; done
for f in .env tests phpunit.xml node_modules bin .git docs .github AGENTS.md; do [ ! -e "$A/$f" ] || fail "must not contain $f"; done
[ -z "$(find "$A/vendor" -name .git -type d -print -quit)" ] || fail "git history folders are inside vendor"
[ ! -e "$A/vendor/phpunit" ] || fail "dev packages (phpunit) are inside"
[ ! -e "$A/vendor/laravel/pint" ] || fail "dev packages (pint) are inside"
[ "$(wc -c < "$A/INSTALL-KEY.txt")" -ge 40 ] || fail "install key too short"
[ -z "$(find "$A/storage" "$A/bootstrap/cache" -type f ! -name .gitignore -print -quit)" ] || fail "storage or bootstrap/cache contains files"
if grep -rIl "BEGIN PRIVATE KEY\|BEGIN RSA PRIVATE KEY" "$A" --exclude-dir=vendor 2>/dev/null | grep -q .; then fail "a private key is inside"; fi
if grep -q '^APP_KEY=.\+' "$A/.env.example"; then fail ".env.example has an APP_KEY"; fi
! grep -qx "INSTALL-KEY.txt" "$A/MANIFEST.txt" || fail "manifest lists the install key"
php -l "$A/public/install.php" >/dev/null || fail "install.php has a syntax error"
php -l "$A/app/Support/Installer.php" >/dev/null || fail "Installer.php has a syntax error"
(cd "$A" && cp .env.example .env && php artisan key:generate --force -q && php artisan --version >/dev/null) || fail "artisan does not start"
echo "release OK: $(cat "$A/VERSION") ($(du -h "$ZIP" | cut -f1))"
