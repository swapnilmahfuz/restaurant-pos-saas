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
