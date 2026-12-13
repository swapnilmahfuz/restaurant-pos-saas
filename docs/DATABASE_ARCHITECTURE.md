# Database architecture

MariaDB/MySQL-compatible, InnoDB, one shared database with explicit tenant keys. Verified on MariaDB 10.11.

- **Ownership keys.** Every child table carries `restaurant_id` (and `branch_id` where branch-owned). Parents expose `unique(restaurant_id, id)` (or `restaurant_id, branch_id, id`) so child foreign keys cannot point at another restaurant's row. Deletes are `RESTRICT`.
- **Identity.** `restaurants` (global unique email), `branches`, `staff` (unique email per restaurant), `branch_staff`, separate `central_admins`.
- **Commercial.** `erp_modules` (registry), `restaurant_entitlements`, `branch_entitlements`, `commercial_audit_events`; approval, expiry and tenant-type fields on restaurants/branches.
- **POS.** `menu_categories`, `menu_products`, `branch_products` (availability and optional price), `pos_bills`, `pos_orders`, `pos_order_lines` (price snapshots), `pos_payments` (unique per bill and kind), `pos_requests` (idempotency keys), `pos_audit_events`.
- **Hardening tables.** `role_permissions` (restaurant, role, permission, allowed), `pos_order_counters` (restaurant, branch, business date, last number); `pos_orders.business_date` and `day_number` are unique per branch and day; `branches.business_day_cutoff`.
- **Money.** Unsigned integer minor units.
- **Framework tables.** Sessions, cache, jobs (database drivers; no Redis needed).
- **Migration strategy.** Additive, never edit a shipped migration, never drop data. Updates run `migrate --force`. CHECK constraints on POS status, method and mode columns are added on MariaDB/MySQL (not SQLite).
