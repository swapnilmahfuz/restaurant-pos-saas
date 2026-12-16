# Deployment guide and hosting compatibility

No production host is chosen and nothing has been deployed. This file records portability requirements and the PHP 8.3 assessment. Hostnin/HostninPanel facts below are **unverified** and must be confirmed with the provider.

## PHP 8.3 compatibility (assessed 2026-12-13)

- Laravel 13 itself requires PHP `^8.3`. The previous `^8.4` floor came only from the locked Symfony 8.x components (`>=8.4.1`), which Laravel 13 allows as `^7.4 || ^8.0`.
- `composer.json` now requires `php ^8.3` and sets `config.platform.php` to `8.3.0`, so the lock always resolves for 8.3. Symfony resolves to 7.4 LTS; every locked package and dev package declares an 8.3-compatible constraint. `composer audit` reported no advisories at update time.
- The lock was refreshed with a full `composer update`, so Laravel moved from 13.43 to 13.46 and other minor/patch updates came with it. Review the lock diff in the PR.
- Application code uses no PHP 8.4-only syntax.
- Verified on PHP 8.3.6: `composer validate`, `composer test` (21 tests), `vendor/bin/pint --test`.
- Verified on MariaDB 10.11 (PHP 8.3.6): all migrations apply; 20 of 21 tests pass (the 21st hard-codes SQLite); a MariaDB variant of the concurrent-settlement race test passed 5 of 5 runs (exactly one payment, one 409).
- Not verified: MySQL 8 (only MariaDB tested), HostninPanel itself, the host's real PHP build.

Existing test caveat: `CounterConcurrencyTest` uses a file SQLite database and failed once in about 10 runs with `database is locked`. This is a SQLite harness flake, not seen on MariaDB. It should be hardened in a later change.

## Host requirements checklist (confirm with Hostnin before buying)

| Item | Needed |
| --- | --- |
| PHP | 8.3 or later, CLI and web the same version |
| Extensions | ctype, curl, dom, fileinfo, mbstring, openssl, pdo_mysql, tokenizer, xml, zip, intl recommended |
| Database | MySQL 8 / MariaDB 10.6+, InnoDB, utf8mb4, and foreign keys (the schema uses composite foreign keys) |
| Document root | Must point to `public/` (or the app moved above the web root with a small `index.php` path change). The existing `public/.htaccess` (standard Laravel rewrite rules) covers Apache/LiteSpeed |
| Cron | One per-minute job: `php /path/artisan schedule:run` |
| SSH / Composer | Strongly preferred. Without it, run `composer install --no-dev --optimize-autoloader` locally on PHP 8.3 and upload `vendor/` |
| HTTPS | Required (secure cookies, encrypted sessions) |
| Limits | memory_limit 256M+, adequate `max_execution_time`, `open_basedir` allowing storage writes |

## Runtime configuration for shared hosting

- Keep `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database` (the defaults). Redis, Node.js processes and long-running daemons are not required for POS transactions.
- Settlement safety relies on database row locks and idempotency keys, not on cache locks.
- Queues: shared hosting cannot run `queue:work` as a daemon. Use cron: `php artisan queue:work --stop-when-empty --max-time=55`. Keep jobs off the cashier request path; no jobs exist yet.
- Production `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` HTTPS, `SESSION_SECURE_COOKIE=true`, `DB_CONNECTION=mysql` (or `mariadb`). Never commit `.env`.
- After deploy: `php artisan migrate --force`, `php artisan config:cache`, `route:cache`, `view:cache`. Ensure `storage/` and `bootstrap/cache/` are writable.
- Backups and a restore test are required before real customers (Phase 10 item).

## Recommendation

PHP 8.3 is workable; PHP 8.4 hosting is not required. Shared hosting is acceptable for the initial 5-restaurant target only if Hostnin confirms: document-root control, per-minute cron, `pdo_mysql` with InnoDB foreign keys, SSH or a way to run Composer, and a daily database backup. If any of these is missing, choose a VPS (such as the ISP data-center option) instead. Hosting stays undecided and does not block development phases.

## Install and update (zip + install.php)

Built and tested 2026-12-13. Nothing is deployed to a real host yet. Panel menu names for Hostnin are not verified; adapt them from screenshots.

### Making the zip (developer)

GitHub: run the **Release zip** workflow (tag `prod-vX.Y.Z` or manual run with a version). It builds on PHP 8.3, checks the zip and uploads it as a build file. Download it, unpack the outer file, and keep the inner `restaurant-pos-vX.Y.Z.zip`. Locally: `bin/make-release.sh v0.1.0 /some/folder` then `bash bin/check-release.sh <zip>`.

The zip holds the app with `vendor/`, a `VERSION` file, a `MANIFEST.txt` (file list used to remove files an update drops) and a random `INSTALL-KEY.txt` (different in every zip). It never holds `.env`, tests, docs or dev packages.

### First install (client site)

1. In the hosting panel: choose PHP 8.3, create an empty database and a user with all rights, and point the domain at the `public` folder if the panel allows it. If not, extract the app into the web folder; the included root `.htaccess` sends every request to `public/`.
2. Upload the zip with File Manager and extract it.
3. Open `https://domain/install.php`. All items must be green.
4. Copy the text of `INSTALL-KEY.txt` into the page, enter the database details, the site address and the Super Admin email and password (15+ characters), and press **Install**.
5. Add the one cron line the page shows (every minute).
6. Sign in at `/staff/login` with the Super Admin email and password.

The installer writes `.env` once (mode 600), runs the migrations, creates the Super Admin, builds config and view caches, and locks itself. A failed install removes `.env` and empties the database it just filled, so it can be pressed again.

### Update

1. Upload the new release zip to the site folder (do **not** extract it).
2. Open `/install.php`, enter the install key (the one in the installed site's `INSTALL-KEY.txt`, not the new zip's), press **Update**. The site goes into maintenance mode, a database backup and a backup of every file about to change are made in `storage/app/backups/` (last 3 kept), the new files are written, files the new release no longer has are removed, the zip is deleted.
3. Press **Finish update**. This runs the database changes with the new code and brings the site back.
4. If step 3 fails, the site stays in maintenance mode and the page offers **Put the old files back**, which restores the old files and brings the site up. The database is not changed back automatically; the SQL backup is in `storage/app/backups/`.

Never touched by an update: `.env`, `INSTALL-KEY.txt`, `storage/`, `bootstrap/cache/`.

### Safety notes

- Five wrong keys lock the key form for 15 minutes.
- Anyone who can read the site's `INSTALL-KEY.txt` can update the site: keep the app folder outside the web root, or rely on the root `.htaccess`, and never share the installed key.
- The installer page is a separate plain PHP file with its own strict content rules; it does not load `vendor/` so it still works if an update fails midway.
- Route caching is not used because `routes/web.php` has a closure route.
- Without the PHP `zip` extension the page says so; update by extracting the new zip over the site in File Manager, then press **Update** (the key file is then replaced by the new zip's).
- Mail, SMS and payment keys will live in a Settings page, not in files (decision D4). That page is not built yet.

### Tested so far

Full install, update with a new file, a removed file and a new migration, a failing migration that kept the site in maintenance mode, and rollback were run with PHP 8.3.6 and MariaDB 10.11 behind PHP's built-in web server. Not tested: LiteSpeed, the Hostnin panel, a very large database backup, a host with `open_basedir` limits.
