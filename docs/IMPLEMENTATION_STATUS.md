# Implementation status and audit

Audit date 2026-12-13, against `origin/main` at `a9808ac` (Phase 1 merge). Method: read the code, schema and tests; ran the suite on PHP 8.3.6 (SQLite and MariaDB 10.11). "Verified" means I ran or read it. Items marked *unverified* were not exercised.

`docs/finalized-v2.md` stays the product scope document and `docs/roadmap.md` the roadmap. Do not add duplicates.

## Phase status

| Phase | Status | Evidence |
| --- | --- | --- |
| 0 Foundation | Complete, audited | Tenancy/auth tests pass; composite foreign keys; separate central guard |
| 0.5 Commercial | Complete, audited | Approvals, grants, expiry, demo/trial isolation tests pass |
| 1 Core POS | Complete for the documented scope, with gaps below | POS and concurrency tests pass |
| 2 Tables, QR, waiter | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Tables tests pass on SQLite and MariaDB; see Phase 2 section |
| 3 Kitchen, delivery, receipts | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Kitchen/receipt tests pass on SQLite and MariaDB; see Phase 3 section |
| 4 Reports, expenses, P&L, cash closing, Excel | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Reports tests pass on SQLite and MariaDB; see Phase 4 section |
| 8 Suppliers, procurement, forecasting, transfers | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Procurement tests pass on SQLite and MariaDB; see Phase 8 section |
| 7 Recipes, costing, ingredient ledger, wastage | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Inventory tests pass on SQLite and MariaDB; see Phase 7 section |
| 6 Reservations, conflicts, arrival and advances | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Reservation tests pass on SQLite and MariaDB; see Phase 6 section |
| 5 Customer capture and CRM | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | CRM tests pass on SQLite and MariaDB; see Phase 5 section |
| 9 HR, rosters, attendance, leave, advances, payroll | Built on `claude/elegant-faraday-ldwtrq`, awaiting owner review | Payroll tests pass on SQLite and MariaDB; see Phase 9 section. Payroll policy is empty until the owner sets it (D49) |
| 10 Integrations and ERP structure | Built on `claude/elegant-faraday-ldwtrq`, structure only | Integration tests pass on SQLite and MariaDB. No provider is chosen or called; see Phase 10 section |

## Phase 0 (verified)

- Staff sign-in needs restaurant email + staff email + password; restaurant must be active, approved, unexpired, not demo. Central admins use a separate table, guard and routes.
- Every request re-checks active staff, active restaurant and active, approved branch assignment (`RequireActiveAccount`, `Staff::activeBranches`). Deactivation revokes live sessions (tested).
- Composite foreign keys tie child rows to the restaurant (assignments, grants, menu, bills, orders, payments, requests, audit). Central child routes use scoped bindings.
- Sign-in throttling per IP and per identity; sessions encrypted; responses `no-store`; strict CSP (scripts only on the counter and bill pages).
- Passwords are hashed explicitly at every creation point; minimum 6 characters for restaurant staff and owners (central administrators keep 15).

## Phase 0.5 (verified)

- Registration and branch requests need separate Super Admin approval. Rejected tenants cannot sign in.
- A module needs: platform enabled, restaurant grant, branch grant, role in the module's role list, and an operational restaurant. The database rejects a branch grant with a foreign restaurant id (tested).
- Demo and trial tenants are separate tenants; bills carry a `simulated` flag. Reset and conversion retire the old tenant and create a clean one (tested).
- Commercial audit events exist.
- *Unverified:* concurrent approval decisions beyond the row locks in the code.

## Phase 1 (verified)

- Money is integer minor units with a decimal-string input check; a bill maximum is enforced.
- Settlement is idempotent per request key (key reuse with different content or staff gives 409) and one payment and one refund per bill is enforced by a unique key. Racing settlements gave one payment on SQLite and on MariaDB.
- All counter writes lock the branch row and re-check authorization inside the transaction, so revoked access takes effect mid-request.
- Price snapshots are stored on order lines; the server re-checks prices and the expected total.
- Pay First releases to the kitchen queue only with a confirmed payment; Pay Later keeps preparation and payment separate; billing-mode change is blocked while visits are open.

## Hardening pass (2026-12-14, decisions D7 to D13)

| Finding | Result |
| --- | --- |
| A1 permissions | Done. `role_permissions` table, `Permissions` catalog, owner form under Menu and settings. Actions: discount, charges, cancel, void, refund, menu. Defaults: manager all; cashier discount only. Owner always everything. Editing existing products and billing settings stay owner-only. |
| A2 cashier discount | Done (D8). Any discount by default, audit event `discount.applied`. Charges (VAT, SD, service) stay manager-only until the tax decision. |
| A3 order number | Done (D9, D13). Per-branch daily counter, restarts at the owner-set cut-off (default 00:00, Asia/Dhaka). The long code remains the internal unique ID. Existing orders were numbered by the migration. |
| A4 checks | Done on MariaDB/MySQL (CHECK constraints on bill, order and payment statuses, payment method, billing mode). SQLite cannot add checks to existing tables, so SQLite (tests only) relies on application code. |
| A5 refund | Done (D10). Orders of a refunded bill become `refunded`; bill totals still show the original amounts. Existing refunded bills were back-filled. |
| A7 branch price | Not a bug. The form pre-fills the existing branch price, so a blank price is a deliberate "use the product price". No change. |
| A9 passwords | Done (D11). Owner resets any password in the restaurant (Team page); staff change their own (current password required). A reset or change signs the account out on other browsers (`AuthenticateSession`). Minimum 6 characters for staff set by Super Admin, owner or the staff member. Registration and trial owner passwords and central admin passwords keep 15. |
| A11 race test | Cause found: on PHP 8.3 Laravel starts SQLite transactions deferred (the IMMEDIATE mode needs PHP 8.4), so two cashiers could both read then collide on write. Fixed by taking the write lock first on SQLite. 0 failures in 60 full-suite runs (about 1 in 20 before). MariaDB is unaffected (row locks). |

Open from this pass: charges policy (tax), kitchen behavior for refunded orders already being prepared (Phase 3), a common-password check for 6-character passwords.

## Phase 2 (tables, table visits, guest QR, waiter service)

Built: table management (code, type, seats, section, active flag, history in `table_events`); QR per table (random 43-character token, PNG, single or whole-branch A4 PDF, regenerate, revoke, re-enable); guest menu page and request page at `/t/{token}`; staff request list with "checked at the table", accept and reject; table visits (one open per table, bill linked to the visit, closes on settle or void); waiter assignment with history, claim, and waiter-only ordering on own tables; `pos.settle` permission (waiters have none by default) enforced on every payment.

Rules enforced in code: a guest request is only a request (no bill, order, payment or kitchen ticket; tested). Staff must confirm "checked at the table" before accepting. Pay Later accept creates the order on the table's visit at current prices. Pay First: the request is accepted only by the counter payment itself (counter opened with the items pre-filled; the server checks the items match the request). Dead QR codes (unknown, revoked, regenerated, table or branch inactive, module or entitlement off, guest ordering off, restaurant not live) all show the same "QR not active" page. Guest submissions: CSRF, per-minute throttles, quantity 0 to 20, at most 30 lines, at most 5 waiting requests per table, idempotent by a server-issued key. Billing mode cannot change while a table visit is open.

Open for owner: see D14 to D18 in DECISION_LOG.md. Not built (later phases): kitchen display, receipts, reservations, customer capture, table transfer/merge, split bills.

## Phase 3 (kitchen display, delivery, receipts)

Built:
- **Kitchen board** (Kitchen module; roles owner, manager, chef): one ticket per accepted order, oldest first, with the short order number, table or collection token, quantities, notes, a waiting timer and a prominent ADDITIONAL ORDER marker when the bill already had an earlier live order. Reloads every 10 seconds. It never reads a money column. Steps: queued, preparing, ready (no skipping, repeats are harmless, timestamps and the chef are recorded, each step audited). Pay First tickets exist only after payment (the order is created inside the payment transaction); Pay Later tickets appear when staff accept the order. Cancelled, voided and refunded orders leave the board.
- **Per-branch ticket output:** display only, printed only, or both (owner setting). A printed ticket is a large-type page with a Print button (works with any browser printer; no hardware driver).
- **Delivery:** preparation, serving and payment are independent. Staff with `orders.deliver` mark a ready order's items served one by one or the whole order delivered (page "Ready to serve"). A waiter sees and serves only the tables assigned to them.
- **Receipts:** per-branch mode printed, digital or hybrid, thermal width 58 or 80 mm, optional footer; needs the Receipts module. An unpaid bill gets a PAYMENT SLIP - NOT A RECEIPT, never a receipt or a link. A paid bill gets a print receipt; digital receipts use a secured link `/r/{token}` (random 43 characters, created by staff, revocable, share QR, PDF download, no staff names, no-store). A refunded bill's receipt says REFUNDED and lists the refund. Public receipt links return one generic "not active" page for unknown, revoked, unpaid, module-off, branch-off or digital-off cases.
- Settings (owner only) are on the Menu and settings page.

Not built: station routing (advanced), automatic print on order (needs hardware or a printing service), SMS or WhatsApp delivery (later approved integration), cash-drawer or cutter commands (hardware dependent). Receipt tax lines show only the amounts staff entered; tax rules still wait for the owner's tax decision.

## Phase 4 (sales dashboard, expenses, profit and loss, cash closing, Excel)

Built (Reports module, owner and manager; every action has an owner switch):
- **Sales dashboard** (`reports.view`): cards for gross sales, refunds, net sales, discount, orders, average order value and items sold; a server-drawn hourly chart (24 hours including zero-sale hours, hover shows hour and amount); top items by quantity with amount. One period dropdown (Today, Yesterday, This week, Last week, This month, Lifetime) plus a separate From/To Apply form. Every fresh load defaults to Today. A single-branch owner or manager lands on it after sign-in (`/staff?workspace=1` still shows the branch list). Owners can tick "All my branches" for a consolidated view.
- **Rules:** a sale counts when its bill is paid (Pay First at payment, Pay Later at settlement); voided and unpaid bills never count; a refund counts once, on the day it is recorded; days are Asia/Dhaka business days starting at the branch cut-off; sandbox/trial bills never mix with production figures.
- **Expenses** (`reports.expenses`): date, category, description, amount, paid so far (unpaid = amount - paid), reference. A duplicate (same branch, date, category, amount, description) is refused and a repeated form submit is idempotent. Only the owner edits or voids, with a reason; before and after values are kept; nothing is deleted.
- **Profit and loss:** total sales including VAT, SD and service charge, after refunds, minus every recorded expense in full (paid or not), grouped by day, week, month or year, per branch or all branches (owner), with a chart and table. It is operational, not statutory accounting; VAT/SD paid is an ordinary expense on the date the owner chooses.
- **Cash closing** (`reports.cash`): per business day: opening float, drawer count by note, five-item checklist, handover notes. The draft autosaves to the server while typing (also works with the Save draft button). Closing is explicit, needs the whole checklist, and fixes expected cash (float + cash taken - cash refunded) and the variance. Only the owner can reopen a closed day, with a reason (audited).
- **Excel reports** (`reports.export`): orders, daily sales, items sold, payments and refunds, expenses, cash closings, waiter and table sales, and profit and loss, with date filters and (owner) all-branches. Built on the server with OpenSpout; each download is audited.

Not built here: reservations and payroll exports (their phases), expense attachments, multi-shift closings within one day, branch-to-branch consolidated cash.

## Phase 5 (optional customer capture and CRM)

Built (CRM module; capture needs the module granted to the branch):
- **Capture is always optional** and never blocks an order or payment. Places: a collapsed "Customer (optional)" box on the counter cart, a form on the bill page (once per bill), a form on an open table (waiters, own tables only; the bill picks it up), and optional name/phone fields on the guest QR page. A name or a phone is enough. Phones are normalised (`01712345678` and `+880 1712 345678` are the same person) and bad numbers are refused with a clear message.
- **Marketing consent is its own tick box, off by default**, separate from the receipt and the order. A till entry can only switch it on, never silently off; every change (on or off, who, where, when) is kept in `customer_consents`. Guest details are stored on the request only while it waits; when staff accept they move to the customer record, and on reject or table deactivation they are erased.
- **Matching:** the same phone in one restaurant is one customer across all branches; a till entry never overwrites stored details (a blank name may be filled).
- **CRM list** (`crm.view`): customers with visits (paid bills), spending (after refunds), last visit and consent, search by name or phone (wildcards are plain text), consent-only filter, detail page with visits per branch and consent history. Owners see the whole restaurant; other staff see only customers who visited the branches they work in and only those visits and amounts. Sandbox and production data are kept apart.
- **Corrections** (`crm.manage`): edit name and phone (duplicate phones refused) and change consent, audited. **Anonymise** (owner only): removes name and phone for good and withdraws consent; the sales stay.
- **Export** (`crm.export`, owner by default, can be granted): Excel list of customers (optionally consenting only) limited to the staff member's branches, audited with the row count.

Not built (later): loyalty and offers, sending SMS or messages to customers, birthdays, customer notes, merging duplicate customers, automatic data retention schedules.

## Phase 6 (reservations, conflicts, arrival and advances)

Built (Reservations module; needs POS granted; waiters can view only by default):
- **Booking:** name, phone (normalised like CRM), party size, date, time, table, notes. Each booking holds its table for the branch's `reservation_minutes` (owner setting, default 90). Overlapping bookings for the same table, an inactive table, a party above the table's seats and a time already past are refused, checked under the branch lock. Edits re-check only when the slot or table changes.
- **Status:** pending, confirmed, arrived, seated, completed, cancelled, no-show. Cancel and no-show need a reason. Invalid moves return 409. **Seat** opens a table visit (guests = party size, source `booking`; needs the Tables module and `tables.visits`; refused if the table is occupied). The reservation completes automatically when that visit closes.
- **Advance:** one per reservation, with amount, enabled method, reference for non-cash and an explicit "I received this money" tick. It is guest money, not a sale. At settlement of the seated visit's bill the advance is applied first; the sale is recognised once at the full bill total, only the rest is a payment (the counter form shows "Amount due now"). If the advance covers the whole bill no payment row is written. What is left over stays held until a person with `reservations.refund` refunds it or, after the reservation is cancelled, no-show or completed, records that the restaurant keeps it, always with a reason and audited.
- **Cash closing:** advances received in cash count as cash in, advances refunded in cash as cash out, on the day they happened. Applying an advance moves no cash.
- **Refunds of bills that used an advance are blocked** (409) until the owner decides the policy (D40). Voiding such a bill leaves the advance held for a manual decision.
- **Excel:** `Reservations and advances` report under Reports.

Not built (later): customers linked to reservations, reminders by SMS or message, deposits taken online, a table-plan view of reservations on the Tables page, waitlists, recurring bookings.

## Owner-decision build 1: menu taxes, split payment, partial refunds

- **Taxes.** The owner creates named rates (VAT, service charge, SD; 0 to 50%) in menu management and picks them per menu item, each "added on top" or "already inside the price". Service charge and SD are worked out on the price, then VAT on price + service + SD. Tax is worked out on the full price before any discount. Once a restaurant has defined any rate, taxes are automatic and typed VAT/SD/service amounts are refused; before that the old typed fields still work.
- **Pricing is server side.** The counter asks `POST .../pos/quote` for the discount, tax and total (a live round trip) instead of calculating in the browser.
- **Split payment.** Up to four payments with different methods per bill. Non-cash parts need a reference and must be exact; change comes only from the cash part (cash received is recorded, only the kept amount counts as cash paid). The old single-method fields still work.
- **Partial refunds.** The manager picks dishes and quantities (or refunds everything left). A dish's refund is its price less its share of the discount plus its share of the tax added on top; the last unit takes the exact remainder. Money goes back through the methods the bill was paid with, never more than each received. The bill becomes Refunded when nothing is left.
- **Not yet:** tax rounding is per order (the owner asked for per bill); stock is not changed by a partial refund (D42 return-or-waste is a separate step); reports still count items sold before partial refunds; a bill-level discount refund share is proportional to dish price (suggested, to confirm).

## Owner-decision build 2: money rules

- **D46.** Goods arriving is now only a payable. Each supplier payment makes its own Ingredients expense for exactly what was paid, dated when it was paid. Older receipts keep their original expense.
- **D26.** Cash paid out of the till for expenses reduces expected cash at closing (`drawer_movements`; nothing is rewritten, edits and voids add a movement back). The expense form has a "Paid by" choice: cash from the till, another method, or not from the till. Supplier payments in cash count the same way.
- **D62.** A refund shows no more than the suggested amount; the manager may type a lower amount, with the suggested amount kept in the audit.
- **D42.** Cancelling, voiding or refunding food the kitchen already started asks the manager to confirm and choose "put the stock back" or "wasted". A fully refunded started order has its kitchen ticket cancelled (unless already delivered). Stock moves per order, so it is only returned once every dish of that order is refunded.

## Owner-decision build 3: inventory

- **D47.** A transfer is received by what the receiving branch counts. A count above what was sent is refused. A shortfall is written off as a transfer loss kept on the transfer line (quantity and value at the cost when sent), shown on the transfer page and in the audit.
- **D45.** The forecast now uses the average of the same weekday over the last 8 weeks for each day it looks ahead (a weekday needs 2 past days, otherwise the overall average is used). Confidence is High with 56 days of history, Medium with 14, Low with fewer. Demand notes still scale the days they cover, and every row still lists its assumptions.

## Phase 10 (integrations and ERP structure)

- Area `operations` (module `operations`), owner only. A registry of connections (payment gateway, SMS or messaging, attendance device, accounting export, weather feed). Every connection starts switched off. No provider is chosen, no outside call is made and nothing is acted on.
- Each connection has a public inbound address `/hooks/{id}` and an encrypted signing secret shown once (replaceable at any time). Inbound events must carry `X-Timestamp`, a unique `X-Event-Id` and an HMAC-SHA256 `X-Signature` over `timestamp.eventId.body`. Events older than five minutes, bigger than 16 KB, badly signed or repeated are refused and logged. Switched-off or unknown addresses answer 404 and reveal nothing.
- A paid connection needs a monthly cost entered and approved by the owner before it can be switched on; changing the cost withdraws the approval and switches it off.
- All-branches view for the owner: sales, refunds and expenses per branch (production or sandbox, never mixed).
- `php artisan ops:verify-restore` runs read-only consistency checks after a backup restore test; the steps are in `docs/RESTORE_TEST_CHECKLIST.md`.
- Not built: Settings page for mail/SMS/payment keys (D4), any real provider call, device pairing, accounting file formats.

## Phase 9 (HR, rosters, attendance, leave, advances, payroll)

- Area `payroll` (module `payroll`, plus POS grant): roles owner, manager, hr. HR sees every employee of the restaurant; a manager sees only employees assigned to their own branches. Salaries are hidden without `payroll.salary`.
- Employees (monthly salary, optional link to a POS login, several branches, one main branch), shifts, weekly roster (week starts Saturday), holidays, manual attendance (present, absent, half day; corrections need a reason and keep an audit event), leave (paid or unpaid; request, approve, reject, cancel).
- Salary advances create one Salaries expense when given; payroll later books the net payable only, so the advance is never counted twice. Recovery is split over the chosen months and never takes the pay below zero.
- Payroll runs: preview (rebuildable) -> owner approves (locks attendance and leave for that month) -> finalise (one Salaries expense per branch) -> pay per line. After approval only the owner can record a signed correction with a reason. Payslip PDF and Excel exports are audited.
- The owner must set the payroll policy before any preview (D49). Days with no attendance mark are counted as present and flagged in the run.
- Expenses made by advances or payroll cannot be edited or voided from the Expenses screen.

## Phase 8 (suppliers, procurement, forecasting and transfers)

Built (Procurement and forecasting module; roles owner, manager, procurement):
- **Suppliers** with what each supplies: price per kg, l or piece, lead time, package size and minimum packs; one preferred supplier per ingredient; a per-branch safety buffer.
- **Reorder forecast** per ingredient: average daily use from the branch's stock ledger over up to 28 days, a weekday pattern (only with 14+ days of history) and staff-entered demand notes (promotion, season, weather, event; weather is typed in, no weather service). Each row shows its assumptions and a confidence level (none, low, medium, high) and a status: Stockout risk, Order now, Reorder soon, OK or No sales data yet, plus an order-by date and a suggested quantity rounded up to whole packs. Warnings are recomputed live, so a lead-time or preferred-supplier change moves them at once and the save message says how many ingredients now need ordering sooner. Forecast numbers are estimates and never written to stock or money records.
- **Purchasing chain, every step a person:** requisition (draft, submit) -> approve or reject -> purchase order drafts per supplier -> placed by an approver (expected date = longest lead time) -> goods received (partial receipts, never more than ordered, safe against double submit) -> payable -> supplier payments.
- **No duplicate expense:** receiving goods posts stock once and creates one Ingredients expense for that receipt; supplier payments only raise that expense's paid amount. Such expenses cannot be edited or voided from the Expenses screen.
- **Transfers between branches (optional, two-sided):** the sender ships (stock out), the receiver counts what arrived (stock in); a difference is recorded in the audit trail; the sender can cancel before receipt and gets the stock back.

Not built (later): supplier price history and weighted costing, supplier returns and credit notes, automatic expense for transfers, recurring orders, a stock location model, SMS or email to suppliers.

## Phase 7 (recipes, costing, ingredient ledger and wastage)

Built (Recipes and inventory module; needs POS granted; roles owner, manager, chef, procurement):
- **Ingredients** with a base unit (g, ml, pc) and a standard cost per kg, l or piece. Quantities are typed in kg, g, l, ml, pc or dozen and stored exactly in thousandths of the base unit (3 decimals at most). The unit cannot change once an ingredient is used.
- **Recipes:** a dish is tied to one menu item; a prep item (sauce, dough) has its own output quantity and can be used inside other recipes (up to 5 levels; loops refused). Each version has a yield, a waste allowance percentage and lines. Chefs draft and submit; an owner or manager approves or rejects (reject needs a reason). Approved versions never change: a new version replaces and retires the old one, and history stays. A version can apply to all branches or only one; the branch version wins for that branch. One draft or pending version per recipe and scope.
- **Costing:** estimated cost per portion (or per prep batch) at the current standard costs, with waste included, rounded half up once, and food cost % against the menu price.
- **Stock ledger** per branch: receipts (with the price actually paid kept on the movement), waste with a category, count corrections (the ledger gets the difference; reason required). Stock may go negative (sales are never blocked) and is flagged for a count. Forms are safe against double submit.
- **Consumption from sales:** posts at the trigger the owner picks per branch in POS settings: none (default), when the kitchen starts preparing, when it is marked ready, or when the bill is paid. It posts once per order, using the approved version at that time, and records which versions were used. A sale of an item with no approved recipe still works and leaves an audit note. A cancelled order or voided bill that already consumed stock is reversed; a refund before the kitchen started is reversed too; a refund after preparation started is not (D42). Guest QR requests have no stock effect until staff accept them as orders.
- **Excel:** stock on hand, ledger and recipe costs.

Not built (later): stock locations inside a branch, branch-to-branch transfers, supplier and purchase orders, forecasting and payables (Phase 8), automatic standard-cost updates from receipts, expiry and batch tracking, recipe photos, allergens.

## Findings (original audit)

| # | Severity | Finding | Recommendation |
| --- | --- | --- | --- |
| A1 | Medium | Authorization is role-based only (`owner/manager/cashier` checks in code). The handover requires action-level permissions (for example, who may give discounts, refund, cancel). | Add a permission table before Phase 2 adds waiters and kitchen staff. Needs owner decision on defaults. |
| A2 | Medium | Cashiers cannot apply any discount, VAT, SD or service charge (the server returns 403 if any is non-zero). The charges are manual amounts with no tax policy. | Confirm intent. Tax rules are an open owner decision. |
| A3 | Medium | Order numbers are 26-character ULIDs. Not usable by customers or kitchens. | Add a short per-branch, per-day order number. Owner to confirm format. |
| A4 | Medium | Status and mode columns are plain strings with no database CHECK; only application code limits the values. | Add CHECK constraints (MariaDB 10.6+ enforces them). |
| A5 | Low | Refund marks the bill refunded but leaves orders `accepted`; only `queued` kitchen work is cancelled. Reports must use bill status, not order status. | Handle in Phase 4 reporting; define kitchen behavior in Phase 3. |
| A6 | Low | Branch-wide row lock serializes all counter writes in a branch. Fine for the target size. | Revisit only if a branch shows contention. |
| A7 | Low | Updating availability with a blank price clears any branch price override (code path read, *unverified in the UI*). | Verify and fix in the Phase 1 hardening pass. |
| A8 | Low | Audit tables are append-only by convention, not enforced by the database. | Acceptable now; consider restricted database user later. |
| A9 | Low | Staff passwords are 15+ characters and only Super Admin can set them; there is no staff password change or reset. | Decide the reset policy. |
| A10 | Info | Dashboard default landing, sales reports, expenses and cash closing do not exist yet (Phase 4). | None now. |
| A11 | Info | The only concurrency test uses a file SQLite database and failed once in about 10 runs (`database is locked`). | Rewrite it to run on the configured database (see TEST_REPORT.md). |

No cross-tenant leak, authorization bypass or double-settlement path was found in the code read. This is a read-through plus the existing tests, not a penetration test.

## Gaps against the handover (not yet built, as expected)

Everything from Phase 3 onward; kitchen module; receipts; permissions table; customer capture; reports and Excel exports; installer and release zip (next task).

## Build 4 (customers, trials and kitchen access)

- Cashier kitchen access (D65), per-restaurant consent wording, `ops:retention` (customer anonymisation after two years, expired trial deletion after the retention days, default 10, Super Admin editable per trial). Migration `2026_12_27_000000_add_consent_text_and_trial_retention` (`restaurants.customer_consent_text`, `trial_retention_days`, `purged_at`).
- The hosting cron line `php artisan schedule:run` (every minute) runs the daily job; it can also be run by hand with `php artisan ops:retention`.

## Build 5 (paid-connection limit, service keys, device attendance)

- Migrations `2026_12_28` (restaurants.paid_connection_cap_minor), `2026_12_29` (platform_secrets), `2026_12_30` (employees.device_user_id, attendance.source, nullable recorder), `2026_12_31` (inventory trigger default ready).
- `Registry::toggle` checks the Super Admin limit; `Platform\Secrets` and `/central/settings`; `Payroll\DeviceCheckIn` called from `Integrations\Receiver` for attendance-device connections.

- Transfer loss now reduces profit in the P&L report and export (`Reports\Sales::daily` / `profit`), charged to the receiving branch.

## Workspace look (sidebar)
- Layout now has a fixed left sidebar (brand, Workspace group, Setup & control group, signed-in member) built by `App\Support\Sidebar`; only links the member can already open are shown and every target still enforces its own gates. Palette moved to Starbucks-style green with light green. Mobile collapses the sidebar to the top. No status badge is shown because the system has no sync state.
- Open: the same look for customer QR pages and the POS grid redesign are pending the owner's decision.

## Sales dashboard charts and summary Excel
- Sales dashboard adds ranked top-selling items, a payment-method donut and a daily sales trend (inline SVG, no scripts). New `Sales::paymentMix` counts money taken per method for bills settled in the period, refunds not netted.
- New Excel type `summary` (sheets: Summary, Daily sales, Payment methods, Items sold) for the chosen dates or a whole month (`?month=YYYY-MM`). Owner chose summary plus item-wise only; a per-order sheet is available in the existing Orders export.
- Stylesheet and script links carry a file-modified version (`?v=`) so browsers and host caches pick up a new release at once.

## Workspace navigation (locked demo)
- Sidebar order: Workspace (Dashboard, New sale, Active orders, Order history, Expenses, Cash checking, Reports), Setup & control (Menu management, Printing and settings, Users and access, My password), Modules (collapsible "All modules" holding the rest). Each tab uses a line icon; no letter chips. Tabs show only when the member's role, permission and module licences allow the page.
- The top bar has a branch switcher beside Sign out: active branches of the member only, plus a Combined view for owners with more than one branch (reports `?all=1`, existing owner-only rule). Pages with extra route parameters fall back to the branch overview when switching.
- Next (not built yet): edit pop-ups and delete-for-good for expenses and menu items, then the page-by-page restyle (cards, stat chips, POS grid).
- Expenses and Menu management now open Edit in a pop-up (CSS `:target`, no scripts) and have Delete with a confirm pop-up under the delete rules in DECISION_LOG (a sold menu item is hidden, not erased, so old bills and reports keep its name as a deleted item). Menu products are a table with an Available/Unavailable pill.
- Staff sign-in is two steps: find the company by restaurant email, then staff email and password.
- Public landing page at `/`, demo call-back form, central "Demo requests" list, and a Super Admin switch for the public client list.
- Landing page call-now number editable by Super Admin in Settings.
- Mobile: sidebar is a slide-in drawer (CSS only, menu button top left); branch switcher sits only beside Sign out; shaded background, banner page titles and a dark green sidebar for a richer look.
- Order confirmation (kitchen token and payment) is locked on phones for every role except waiter; waiters collect orders on phones; desktop-site mode is allowed.
- Branch switcher always shows beside Sign out (even with one branch); the "All my branches" tick was removed from report filters (combined view is chosen from the switcher).
- Menu management sub-menu with a Food items page; food item form takes price plus VAT, SD and service/other percentages (default 0%) with on-top / inside / not applicable.
- POS counter redesigned (product cards, category list, current order panel, payment pop-up) and a richer sales dashboard (settled breakdown and payment-method table).
- Order types (Dine In, Takeaway, Delivery with channel, phone and address), table pick in New sale, percent discount, rounding to the taka, food item photos and the receipt layout (logo, header, footer, rounding switch).
