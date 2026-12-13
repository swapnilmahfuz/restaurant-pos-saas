# Decision log

Owner decisions and deferred issues. Add a numbered row for every business decision. Unclear rules are asked, never invented.

| # | Date | Decision | Notes |
| --- | --- | --- | --- |
| D1 | 2026-12-13 | Target hosting is Hostnin Web Hosting Starter: own panel (not cPanel), LiteSpeed, PHP 8.3, MariaDB 10.11, no SSH/Composer/Node/Redis/workers, one cron per minute, outgoing HTTPS allowed. | Source: Owner, from Hostnin support. Hosting is not yet purchased or configured. |
| D2 | 2026-12-13 | Code reaches the host as a release zip (vendor included) plus a web installer (`install.php`) with an install key. Updates: upload zip, enter key, Update. Same approach as Khulna Turf. | Reference: `swapnilmahfuz/khulna-turf-demo`, `production/`. Built 2026-12-13 with backup, maintenance mode, rollback, stale-file removal and key lockout. See DEPLOYMENT_GUIDE.md. |
| D3 | 2026-12-13 | PHP floor lowered to ^8.3 (Symfony 7.4 LTS). | Done in this branch. See `DEPLOYMENT_GUIDE.md`. |
| D4 | 2026-12-13 | The client never edits server files. Configurable items (mail, SMS, payment keys) go in a Settings page, secrets encrypted and never shown again. `.env` is written once by the installer. | |
| D5 | 2026-12-13 | Café Rimjhim is a separate, finished product (plain PHP, SQLite). It is a feature reference only. This SaaS is built first; Rimjhim-style ERP features are added to it afterwards. | Do not copy its stack or its offline POS. This SaaS stays Laravel and online-only. |
| D6 | 2026-12-13 | Rimjhim features to bring into the SaaS ERP (phases 7 and 8): Chef and Supply Chain Manager roles; chefs request, Supply Chain adds suppliers and ingredients; chef-finalized recipes; calculated stock from sales times recipe at day close, optional chef count and variance; 30-day forecast with Khulna weather; system and chef daily orders, Supply Chain finalizes and prints vendor reports; stock rises only on "Inhoused"; daily cron plus "Run now". | Details are reference only until each phase is authorized. |
| D7 | 2026-12-13 | Build per-action permissions (owner switches actions on or off per role) before Phase 2. | Audit finding A1. |
| D8 | 2026-12-13 | Cashiers may give any discount; every discount is recorded in the audit trail. | Audit finding A2. Becomes a permission switch (D7). Charges (VAT, SD, service) still wait for the tax decision. |
| D9 | 2026-12-13 | Short order number: a daily counter per branch, restarting at 1 each business day. The long unique code stays as the internal ID. | Audit finding A3. Business-day cut-off time is still to be confirmed. |
| D10 | 2026-12-13 | A full refund marks the bill's orders as refunded. | Audit finding A5. |
| D11 | 2026-12-13 | Restaurant owner can reset any staff password; staff can change their own. Staff password minimum is 6 characters (Owner's choice). Central admin passwords keep their existing minimum. | Audit finding A9. Risk noted: 6 characters is weak. Login throttling stays; consider a longer minimum or a common-password check later. |
| D12 | 2026-12-13 | Technical fixes approved by default (no policy involved): database CHECK constraints on status columns, branch-price bug check, hardening the flaky race test. | Findings A4, A7, A11. |
| D13 | 2026-12-13 | The business-day cut-off time is set by the owner for each branch (not fixed at midnight). Order-number counters and day-based reports use it. | Time zone Asia/Dhaka. Default when unset: midnight. Applies to D9. |
| D14 | 2026-12-15 | Guest QR submissions are requests only. Staff must confirm they checked at the table before accepting. Pay First requests are accepted only by taking payment at the counter. | Per handover rules; decided by Claude within them. Owner may change. |
| D15 | 2026-12-15 | Waiters have no settlement authority by default; the owner can grant `pos.settle` (and other actions) to waiters. A waiter orders only for tables assigned to them. | Per handover E4. |
| D16 | 2026-12-15 | QR codes are random tokens (no ids in the URL). Regenerating replaces the old code at once; revoking switches the table's QR off. Guest ordering is off until the owner turns it on for the branch. | Decided by Claude (security default). |
| D17 | 2026-12-15 | Table types and default seats: single 1, 2-seater 2, 4-seater 4, family 6; seats editable. A table can have one open visit; a visit gets one bill. Billing mode cannot change while a table is open. | Decided by Claude; owner to confirm the type list. |
| D18 | 2026-12-15 | Guests see an estimated total only; the final amount (discounts, charges) is set by staff. Guest requests have no payment, customer name or phone. | Customer capture stays for a later phase. |

## Open questions (carried from the Rimjhim reference, still to ask for the SaaS)

- Is a menu item made in one specific kitchen, or can several kitchens make it?
- Are there batch prep items (sauce, gravy, dough) that need sub-recipes?
- Unit conversion (stock in kg, recipe in grams).
- Link sales to recipes by menu item ID, not by name (the SaaS already stores product IDs).
- Plus the unresolved items listed in the handover (tax, rounding, split tender, refunds, inventory trigger, payroll rules, demo retention, pricing, providers).
