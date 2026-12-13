# Database architecture

MariaDB/MySQL-compatible, InnoDB, one shared database with explicit tenant keys. Verified on MariaDB 10.11.

- **Ownership keys.** Every child table carries `restaurant_id` (and `branch_id` where branch-owned). Parents expose `unique(restaurant_id, id)` (or `restaurant_id, branch_id, id`) so child foreign keys cannot point at another restaurant's row. Deletes are `RESTRICT`.
- **Identity.** `restaurants` (global unique email), `branches`, `staff` (unique email per restaurant), `branch_staff`, separate `central_admins`.
- **Commercial.** `erp_modules` (registry), `restaurant_entitlements`, `branch_entitlements`, `commercial_audit_events`; approval, expiry and tenant-type fields on restaurants/branches.
- **POS.** `menu_categories`, `menu_products`, `branch_products` (availability and optional price), `pos_bills`, `pos_orders`, `pos_order_lines` (price snapshots), `pos_payments` (unique per bill and kind), `pos_requests` (idempotency keys), `pos_audit_events`.
- **Hardening tables.** `role_permissions` (restaurant, role, permission, allowed), `pos_order_counters` (restaurant, branch, business date, last number); `pos_orders.business_date` and `day_number` are unique per branch and day; `branches.business_day_cutoff`.
- **Phase 2 tables.** `dining_tables` (unique code per branch, nullable unique `public_token`, `qr_version`), `table_events` (history), `table_visits` (`active_table_id` is the table id while open and NULL after, so a unique key allows one open visit per table), `table_visit_waiters` (assignment history), `guest_requests` and `guest_request_lines` (price snapshots; `order_id` and `pos_orders.guest_request_id` are unique so a request becomes at most one order); `pos_bills.table_visit_id` (unique, one bill per visit) and `pos_orders.table_id`; `branches.guest_ordering_enabled`. All with composite ownership keys.
- **Phase 3.** `pos_orders.preparing_at, ready_at, prepared_by, delivered_at, delivered_by`; `pos_order_lines.served_at, served_by`; `pos_bills.receipt_token` (unique, nullable, opaque); `branches.kitchen_output (kds|print|both)`, `receipt_mode (printed|digital|hybrid)`, `receipt_width (58|80)`, `receipt_footer`. Kitchen and delivery steps are also written to `pos_audit_events`.
- **Phase 4.** `expenses` (amount, paid, status active|voided, `dedupe_hash` unique per branch, idempotency `request_key`), `expense_events` (before/after audit), `cash_closings` (unique per branch and business date; denominations and checklist as JSON; expected and variance fixed at close). No report table: figures are computed from bills, payments and expenses on request.
- **Money.** Unsigned integer minor units.
- **Framework tables.** Sessions, cache, jobs (database drivers; no Redis needed).
- **Migration strategy.** Additive, never edit a shipped migration, never drop data. Updates run `migrate --force`. CHECK constraints on POS status, method and mode columns are added on MariaDB/MySQL (not SQLite).
