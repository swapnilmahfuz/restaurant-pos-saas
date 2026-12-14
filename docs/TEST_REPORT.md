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

| 2026-12-14 | PHP 8.3.6, SQLite | `composer test` after the hardening pass | 39 passed, 1 skipped (the MariaDB-only check test) |
| 2026-12-14 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` | 40 passed, including CHECK constraints and the order-number backfill |
| 2026-12-14 | PHP 8.3.6, SQLite | full suite 60 times in a row | 0 failures (the earlier flake was about 1 in 20) |

| 2026-12-15 | PHP 8.3.6, SQLite | `composer test` after Phase 2 | 50 passed, 1 skipped |
| 2026-12-15 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after Phase 2 | 51 passed |
| 2026-12-15 | PHP 8.3.6 | QR PNG and the PDF QR (rendered with pdftoppm) decoded with OpenCV | both returned the exact URL |

Phase 2 tests (`tests/Feature/TablesTest.php`): table CRUD and QR lifecycle, guest request creates no bill/order/payment, dead-QR sameness, access gates (modules, entitlements, restaurant and branch status), input limits and throttle, Pay Later and Pay First acceptance, rejection and deactivation, one open visit per table, waiter restrictions and settlement grant, tenant isolation and revocation, repeated accept.

| 2026-12-16 | PHP 8.3.6, SQLite | `composer test` after Phase 3 | 59 passed, 1 skipped |
| 2026-12-16 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after Phase 3 | 60 passed; the Phase 3 migration also rolled back and re-applied cleanly |

Phase 3 tests (`tests/Feature/KitchenReceiptsTest.php`): Pay First release gate and no prices on the board, Pay Later additional-order marker and cancellation, role/module/restaurant isolation and revocation, ticket output setting, serving rules and waiter table limits, payment slip versus receipt, receipt link, QR, PDF and revocation, module/branch/mode gates, refunded receipt, cross-restaurant isolation.

| 2026-12-17 | PHP 8.3.6, SQLite | `composer test` after Phase 4 | 67 passed, 1 skipped |
| 2026-12-17 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after Phase 4 | 68 passed; the Phase 4 migration rolled back and re-applied cleanly |

Phase 4 tests (`tests/Feature/ReportsTest.php`): periods, Saturday week and cut-off; exact dashboard figures (gross, refunds, net, discount, orders, items, average, hourly bucket, top items) with voids, unpaid bills and another restaurant left out; sandbox/production separation; expense duplicate, idempotency, validation, owner-only edit and void with audit, P&L including unpaid amounts; cash draft autosave, server-side counting, checklist gate, expected cash, closed-day lock and owner-only reopen; all eight workbooks open as valid XLSX, export permission and audit; consolidated view owner-only and tenant-limited; role, module and revocation checks and the landing page.

| 2026-12-18 | PHP 8.3.6, SQLite | `composer test` after Phase 5 | 77 passed, 1 skipped |

| 2026-12-19 | PHP 8.3.6, SQLite | `composer test` after Phase 6 | 83 passed, 1 skipped |
| 2026-12-19 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after Phase 6 | 84 passed; the Phase 6 migration rolled back and re-applied cleanly |

| 2026-12-20 | PHP 8.3.6, SQLite | `composer test` after Phase 7 | 88 passed, 1 skipped |
| 2026-12-20 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after Phase 7 | 89 passed; the Phase 7 migration rolled back and re-applied cleanly |

| 2026-12-21 | PHP 8.3.6, SQLite | `composer test` after Phase 8 | 92 passed, 1 skipped |
| 2026-12-21 | PHP 8.3.6, MariaDB 10.11.14 | `phpunit -c phpunit.mariadb.xml` after Phase 8 | 93 passed |

Phase 8 tests (`tests/Feature/ProcurementTest.php`): forecast statuses, quantity rounding to packs, lead-time warning movement, demand notes, no-data case; requisition to payment with approvals, partial receipts, double-submit safety, one expense per receipt, payment limits and expense lock; two-sided transfers, cancellation and isolation; role, branch, restaurant and module gates.

Phase 7 tests (`tests/Feature/InventoryTest.php`): exact unit conversion and rounding; idempotent receipts, waste and counts; role gates, branch, restaurant and module isolation; recipe approval flow, versioning and retirement, sub-recipe costing with waste (exact figures), loop refusal; once-only consumption at each trigger with exact quantities, reversal on cancel, void and early refund, missing-recipe and module-off cases; Excel exports.

Phase 6 tests (`tests/Feature/ReservationsTest.php`): overlap, capacity, inactive table, past time and edit conflicts; role, branch, restaurant and module isolation; status flow, seating and automatic completion; advance taking rules; advance applied once at settlement with exact amounts, full cover with no payment row, cash closing and refund block; refund and keep rules; Excel export.

Phase 5 tests (`tests/Feature/CrmTest.php`): phone normalisation; optional capture, phone matching and consent never switched off silently; module and permission gates that never block a sale; bill capture once; waiter table capture; guest details, consent separation, erase on reject, module-off; CRM visits, spending, last visit, per-branch visibility and cross-restaurant isolation, wildcard search; role, permission, module and sandbox gates; corrections, consent history and owner-only anonymising; export permission, consent-only filter and audit.

Phase 9 tests (`tests/Feature/PayrollTest.php`): policy required before preview; exact deduction, proration and advance-recovery amounts; owner-only approval; month lock after approval; one advance expense and one payroll expense, neither editable from Expenses; pay, correction, payslip PDF and export; manager branch scope and hidden salary; cross-restaurant isolation; leave and roster rules.

Phase 10 tests (`tests/Feature/IntegrationsTest.php`): owner-only registry; off by default; paid cost approval and withdrawal; encrypted secret; signature, stale timestamp, size, replay and rotated-secret refusals; switched-off and unknown addresses; cross-restaurant isolation; all-branches view; restore check command.

Tax, split payment and refund tests (`tests/Feature/TaxSplitRefundTest.php`): exact tax order, inclusive and exclusive amounts and single rounding; end-to-end quote and order with discount after tax; split payment rules and change from cash only; partial refunds by dish with exact amounts, capacity per method and closing the bill; full refund across methods; owner-only and cross-restaurant tax setup.

Money rule tests (`tests/Feature/MoneyRulesTest.php`, plus changes in `ProcurementTest`, `InventoryTest` and `TaxSplitRefundTest`): purchases become expenses only when paid, each payment its own expense; cash expenses, edits and voids move expected cash by the right amounts; refunds can be lowered but not raised; started food needs a confirmation and a stock choice; a fully refunded started order cancels its ticket.

Inventory build tests (in `ProcurementTest`): the forecast uses the same weekday over 8 weeks (a Friday inside the lead time makes a stockout that a flat average would miss); transfers refuse a count above what was sent and write the shortfall off as a valued transfer loss.

Not run: MySQL 8, browser/end-to-end tests, load tests, HostninPanel. CI workflows (`.github/workflows/ci.yml`, `release.yml`) are written but have not run on GitHub yet.

Build 4 tests (`RetentionTest`, plus changes in `KitchenReceiptsTest` and `CrmTest`): idle customers anonymised in production only and recent visitors kept; trial data deleted only after its own retention days, only the central admin changes them, production tenants untouched; consent wording per restaurant, owner-only, length limit; cashier moves kitchen tickets while a revoked branch grant still blocks. SQLite 112 passed, 1 skipped; MariaDB 113 tests OK; migration rollback and re-apply OK.

Build 5 tests (`IntegrationsTest` limit steps, `PlatformSecretsTest`, `DeviceCheckInTest`): paid connection blocked without or above the central limit and only the central admin sets it; keys encrypted, not shown, not audited, staff refused; device check-in/out, unknown and foreign-restaurant numbers, future and junk events, manual days and locked months. SQLite 114 passed, 1 skipped; MariaDB 115 tests OK; rollback and re-apply OK.

Transfer loss in P&L: `ProcurementTest` checks the loss appears for the receiving branch, not the sender, and on the P&L page. SQLite 114 passed, 1 skipped.
