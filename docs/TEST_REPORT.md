# Test report

| Date | Environment | Command | Result |
| --- | --- | --- | --- |
| 2026-12-13 | PHP 8.3.6, SQLite in-memory | `composer test` | 21 passed (342 assertions) |
| 2026-12-13 | PHP 8.3.6 | `vendor/bin/pint --test` | passed |
| 2026-12-13 | PHP 8.3.6 | `composer validate` | valid (warning: no license field) |
| 2026-12-13 | PHP 8.3.6, MariaDB 10.11.14 | all migrations | applied cleanly |
| 2026-12-13 | PHP 8.3.6, MariaDB 10.11.14 | full suite with a temporary config | 20 of 21 passed; the 21st (`CounterConcurrencyTest`) creates its own SQLite file, so it did not test MariaDB |
| 2026-12-13 | PHP 8.3.6, MariaDB 10.11.14 | temporary MariaDB copy of the race test, 5 runs | 5 of 5 gave one 200, one 409, one payment row |
| 2026-12-13 | PHP 8.3.6, SQLite file | `CounterConcurrencyTest`, about 10 runs | 1 failure (`database is locked`), others passed |

| 2026-12-13 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after making the race test database-aware | 21 passed, twice |
| 2026-12-13 | PHP 8.3.6, SQLite | `composer test` with installer unit tests | 30 passed (after adding the Unit suite to phpunit.xml) |
| 2026-12-13 | PHP 8.3.6, MariaDB, PHP built-in server | release zip build and check; web install; update; failed update; rollback | all behaved as described in DEPLOYMENT_GUIDE.md |

Not run: MySQL 8, browser/end-to-end tests, load tests, HostninPanel. CI workflows (`.github/workflows/ci.yml`, `release.yml`) are written but have not run on GitHub yet.
