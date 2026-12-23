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
| D19 | 2026-12-16 | A kitchen ticket is an accepted order. A refunded, voided or cancelled order leaves the kitchen board at once, even if already being prepared. | Closes the open item from the hardening pass. Owner may want a "prepared but refunded" warning later. |
| D20 | 2026-12-16 | Preparation (queued, preparing, ready), serving and payment are three independent states. Serving is allowed only after the kitchen marks ready. | Handover rule. |
| D21 | 2026-12-16 | Kitchen access is by module role (owner, manager, chef) with no per-action switches. The `orders.deliver` permission is switchable (default: manager, cashier, waiter on own tables). | Decided by Claude. |
| D22 | 2026-12-16 | Receipts are per branch: printed, digital or hybrid, 58 or 80 mm. Digital receipts are a staff-created, revocable secure link with QR and PDF. An unpaid bill prints a payment slip marked NOT A RECEIPT. | Handover rule; SMS and WhatsApp wait for a later integration. |
| D23 | 2026-12-16 | Station routing and hardware printer drivers are not built. Printing uses the browser print dialog. | Hosting has no workers; hardware is chosen separately. |
| D24 | 2026-12-17 | The week starts on Saturday for "This week" and "Last week" and for weekly grouping. | Default chosen by Claude. Owner to confirm (one constant, `Period::WEEK_START`). |
| D25 | 2026-12-17 | Profit and loss uses net sales (gross paid sales minus refunds, a refund counted on the day it is recorded) minus all recorded expenses in full, paid or unpaid. | From the finalized scope; refund timing decided by Claude. |
| D26 | 2026-12-17 | Expected cash at closing = opening float + cash payments - cash refunds of the business day. Cash expenses are not subtracted. | Decided by Claude; owner to confirm whether cash expenses paid from the drawer should reduce it. |
| D27 | 2026-12-17 | Top-item amounts are quantity times price before discounts and charges. Discounts are shown separately as one card. | Discount allocation per item is an owner policy not yet given. |
| D28 | 2026-12-17 | Only the owner edits or voids expenses (reason required, before/after kept, never deleted) and reopens a closed cash day. A duplicate expense is refused. | Per the finalized scope: audited owner edits. |
| D29 | 2026-12-17 | Sandbox and trial sales never appear in production reports, and the reverse. A single-branch owner or manager lands on the sales dashboard after sign-in. | Handover rule on demo/trial separation. |
| D30 | 2026-12-17 | Excel reports use OpenSpout (needs PHP zip, xmlwriter and libxml extensions, already required by the installer). Reservation and payroll workbooks wait for their phases. | |
| D31 | 2026-12-18 | Customer name and phone are optional everywhere (counter, bill, table, guest QR) and never needed to order or pay. | Finalized scope. |
| D32 | 2026-12-18 | Marketing consent is a separate tick box, off by default, changed only on purpose (never silently withdrawn by a till entry), and every change is logged. Receipt links do not depend on it. | Finalized scope. |
| D33 | 2026-12-18 | One customer per phone per restaurant. Owners see all customers; other staff see customers who visited their own branches and only those visits. | Decided by Claude (privacy). Owner may widen. |
| D34 | 2026-12-18 | The customer export is owner-only by default (it contains phones) and audited. Anonymising a customer is owner-only and permanent; sales stay. | Decided by Claude. |
| D35 | 2026-12-18 | Guest name, phone and consent live on the request only while it waits; they are erased on reject or table deactivation and moved to the customer on accept. | Decided by Claude. |
| D36 | 2026-12-18 | Open for owner: how long to keep customer data, and the consent wording (English and Bangla) shown to guests and staff. Messaging customers (SMS, WhatsApp) waits for an approved provider. | Not decided. |
| D37 | 2026-12-19 | A reservation holds its table for a branch setting (default 90 minutes, 30 to 480). Overlap, capacity, inactive table and past time are refused. Open for owner: is 90 minutes right, and should the table be held earlier or released after a late arrival? | Claude |
| D38 | 2026-12-19 | An advance is guest money, not a sale. Sales are recognised once at settlement at the full bill total; the advance is applied against it and only the rest is a payment. | Claude |
| D39 | 2026-12-19 | Advance cash counts in the day's expected cash when received and when refunded in cash. Applying it to a bill moves no cash. | Claude |
| D40 | 2026-12-19 | OPEN for owner: advance refund and keep policy (no automatic refund or forfeit; staff decide with a reason), and refunds of bills that used an advance (blocked for now). Also open: whether a no-show should keep the advance by default. | Owner |
| D41 | 2026-12-20 | OPEN for owner: the inventory posting trigger. Built as a per-branch owner setting (none, kitchen starts, kitchen ready, bill paid) and left at none until chosen. | Owner |
| D42 | 2026-12-20 | Cancelled orders, voided bills and refunds before the kitchen starts reverse consumed stock; a refund after preparation started does not. OPEN for owner to confirm. | Owner |
| D43 | 2026-12-20 | Quantities are exact integers in thousandths of g, ml or pc. Recipe waste allowance is extra quantity on top of the listed amounts (listed x (100% + waste)). Costs use the standard ingredient cost; receipts keep their own price as history. Open for owner: weighted-average or last-price costing instead. | Claude |
| D44 | 2026-12-20 | Chef and procurement permissions are fixed defaults; only manager, cashier and waiter are owner-configurable for now. Open: does the owner want to configure them? | Owner |
| D45 | 2026-12-21 | Forecast baseline is average recorded use over up to 28 days with a weekday pattern after 14 days; promotions, seasons and weather are typed-in notes. OPEN for owner: is this simple method acceptable, and which extra inputs matter. | Owner |
| D46 | 2026-12-21 | Purchases are counted as an expense when goods are received (accrual), and payments change only the paid amount. OPEN for owner: confirm accrual (vs counting at payment). | Owner |
| D47 | 2026-12-21 | A transfer difference (sent minus counted) is only recorded, not booked as loss. OPEN for owner: who bears it and how it is written off. | Owner |
| D48 | 2026-12-21 | Reorder statuses: Stockout risk = stock below the demand during the lead time; Order now = stock plus ordered below lead-time demand plus buffer; Reorder soon = same with 3 more days. OPEN for owner to adjust the cut-offs. | Owner |

## Open questions (carried from the Rimjhim reference, still to ask for the SaaS)

- Is a menu item made in one specific kitchen, or can several kitchens make it?
- Are there batch prep items (sauce, gravy, dough) that need sub-recipes?
- Unit conversion (stock in kg, recipe in grams).
- Link sales to recipes by menu item ID, not by name (the SaaS already stores product IDs).
- Plus the unresolved items listed in the handover (tax, rounding, split tender, refunds, inventory trigger, payroll rules, demo retention, pricing, providers).

## Phase 9 decisions (open for the owner)

- **D49. Payroll policy.** Left empty until the owner sets it: days in a month for one day's pay (20 to 31), whether absent days and unpaid leave reduce pay, and whether the joining or leaving month is prorated by calendar days. No payroll preview works until these are set.
- **D50. Advances.** Expensed once when given; payroll expenses only the net payable. No advance limit is enforced. Recovery is an even split over the chosen months, capped by the pay available.
- **D51. Who sees and does what.** HR sees all employees; a manager only employees of their own branches. HR can pay payroll by default; only the owner approves and corrects.
- **D52. Attendance.** Manual only. Unmarked days count as present and are flagged. No device integration.
- **D53. Payslip and statutory items.** No tax, provident fund, overtime or bonus rules are built; only signed owner corrections.

## Build 1 notes (menu taxes, split payment, partial refunds)

- **D60.** Tax rounding is per order, not per bill. A Pay Later bill with several orders can differ by a few paisa from rounding once on the whole bill. Owner to confirm this is acceptable or ask for bill-level rounding.
- **D61.** Typed VAT, SD and service charge remain only for restaurants that have no tax rate yet. Existing historical orders keep their amounts; their lines were given proportional shares so they can be partly refunded.
- **D62.** A bill-level discount comes back with a refunded dish in proportion to the dish's price (largest-remainder so parts add up). Tax is not reduced by the discount, as decided.
- **D63.** Refunds of bills that used a reservation advance are still blocked (D40).
- **D64.** A partial refund does not touch stock or the kitchen ticket. Return-or-waste (D42) and the refund-while-cooking warning are still to build.

## Phase 10 decisions (open for the owner)

- **D54. Providers.** No payment gateway, SMS provider, attendance device, accounting package or weather source is chosen. The registry accepts any provider name as text.
- **D55. Paid connections.** Owner approval of the monthly cost is required before switching on; no spending cap or billing report is built.
- **D56. Secrets.** Signing secrets are stored encrypted with the application key and shown once. Provider API keys have no home yet (the Settings page, D4); they must never be put in Git.
- **D57. Inbound events.** Signature window is 5 minutes, body limit 16 KB, replays refused by event id. What each event type should do (for example mark attendance or confirm a payment) is undecided.
- **D58. Consolidation.** The all-branches view is sales less refunds and expenses only. Whether to add tax, transfers between branches or a statutory ledger is undecided.
- **D59. Backups.** How often to test a restore, who does it and how long backups are kept are undecided (see `docs/RESTORE_TEST_CHECKLIST.md`).

## Owner answers (after Phase 10)

- **D41 answered.** The owner chose to reduce ingredient stock when the dish is ready (`ready`). Existing branches keep their own setting (default `none`); the owner can set `ready` per branch in POS settings. Making `ready` the default for new branches is a follow-up code change, not yet done.
- **D40 answered.** Reservation advance on cancel: the owner decides each time (refund or keep). No automatic rule.
- **D49 answered.** The owner chooses the payroll policy (day divisor, absence and unpaid-leave deduction, proration) in the payroll policy form; nothing is fixed in code. This is already how Phase 9 works.
- **D46 answered.** Purchases count as an expense when the supplier is paid, not when goods arrive. **Code change still to do:** today a purchase receipt creates its expense at receipt (accrual). It must change so each supplier payment records the expense, and the unpaid balance is shown as a payable only.
- **D24 answered.** The week starts on Saturday (already how rosters work).
- **D26 answered.** Cash expenses paid from the drawer reduce expected cash at closing. **Code change still to do** in `Closing::cash` (today they are not subtracted). Open detail: an expense needs a "paid in cash from the till" marker on its payments.
- **Tax answered (new requirement).** VAT, service charge and SD (supplementary duty) are set by the owner in menu management, each can be inclusive or exclusive of the price, and each can be chosen per menu item. **Not built yet.** Still open: rates per item vs per category, calculation order (does VAT apply on top of service charge or SD), rounding, how discounts reduce the taxable amount, how receipts and reports show each tax, and how refunds reverse tax.
- **D42 answered.** After cooking has started, the manager chooses "return stock" or "wasted" each time an order is cancelled or refunded. **Code change still to do** (today: no return after preparation starts).
- **D43 answered (cost part).** Ingredient cost stays a standard cost typed by the owner. No code change.
- **D47 answered.** Transfer quantity difference: the receiving branch counts what arrived and the difference is written off as a transfer loss. **Code change to check** against the current transfer receive flow.
- **D36 answered (retention).** Customers with no visit for 2 years are anonymised. **Not built yet** (needs a scheduled job or manual run; hosting allows one cron per minute). Consent wording is still open.
- **Split tender answered.** A bill can be paid with any mix of methods until fully paid. **Not built yet** (today one method per bill). Open detail: how change is given on the cash part, and how a refund is split across methods.
- **Partial refunds answered.** A manager can refund part of a bill. **Not built yet** (today refunds are whole-bill). Open detail: by dish or free amount, and how tax and stock follow a partial refund.
- **Trial retention answered.** After a trial ends its data is kept 10 days by default; Super Admin can change that per trial. **Not built yet** (needs a setting plus a cleanup run).
- **Cashier kitchen access answered.** Cashiers get full access to the kitchen ticket screen (view and mark). **Code change still to do** (kitchen area currently owner, manager, chef).
- **Tax order answered.** VAT is charged on price + service charge + SD (service charge and SD first, then VAT on the total).
- **Tax rounding answered.** Each tax is calculated on the whole bill and rounded once (to the paisa, half up). Rounding the payable total to whole taka was not chosen.
- **Split-payment change answered.** Change is given only from the cash part. Cash received is entered, change is returned, and only the kept amount counts as cash paid. Non-cash parts must be exact.
- **Partial refund method answered.** The manager picks dishes and quantities; tax and stock follow automatically. No free-amount refunds.
- **Tax rate setup answered.** The owner creates named tax rates once (for example "VAT 15%", "Service charge 10%", "SD") in menu management. Each menu item picks which rates apply and whether each is inclusive or exclusive. Still open: discount allocation across items.
- **Discount and tax answered.** Tax is worked out on the full price before any discount; the discount only reduces what the customer pays. Open detail for the build: for a partial refund, how much of a bill-level discount comes back with each refunded dish (suggested: in proportion to the dish's share of the bill, to be confirmed when building).
- **D45 answered.** The forecast compares the same weekdays in past weeks, so busy days are planned for. **Code change still to do** (today: 14-day average). Open detail: how many past weeks to use.
- **D44 answered.** Chef, procurement and HR permissions stay fixed. No code change.
- **D48 answered.** Reorder status stays based on supplier lead time (current behaviour). No code change.
- **D37 answered.** Each branch sets its own table hold time (default 90 minutes). The `branches.reservation_minutes` column exists; confirm it is editable in settings.
- **D37 confirmed.** `reservation_minutes` is already editable in POS settings (30 to 480). No code change.
- **Refund while preparing answered.** Warn clearly and ask the manager to confirm; the kitchen ticket is marked cancelled. **Code change still to do**, together with the D42 return-or-waste choice.
- **Consent wording answered.** Each restaurant writes its own consent text in settings. **Not built yet** (needs a settings field and showing it where customer details are saved). Marketing opt-in is not decided.
- **D60 answered.** Tax is rounded per order (as built). A multi-order bill may differ by a few paisa from rounding once on the whole bill. No code change.
- **D62 answered.** For a refund of dishes, the system suggests the amount (price less discount share plus tax). The manager can type a lower amount, never a higher one (the limit is what the customer paid for those dishes). **Code change still to do:** an optional typed amount per refund, capped at the suggested amount, with the reason kept in the audit.
- **D45 detail answered.** The weekday forecast looks at the last 8 weeks of the same weekday.
- **Marketing consent answered.** One consent only, covering saving details and contact. Note: the customer module already has a separate marketing flag (`marketing_consent`); it needs review against this answer before any messaging feature is built.
- **D59 answered (frequency).** Test a backup restore before every big update, using `docs/RESTORE_TEST_CHECKLIST.md`. Who does it and how long backups are kept are still open.
- **D59 answered (retention).** Backup retention follows whatever the hosting plan keeps. Revisit once hosting is confirmed.
- **D55 answered.** Super Admin sets a monthly limit on paid connections per restaurant. A paid connection cannot be switched on if it would pass the limit. **Not built yet** (needs a field on the central restaurant page, a check in `Registry::toggle`, and a test).
- **D4 / D56 answered.** Service keys (SMS, email, payment gateway) are entered by Super Admin on a central settings page and stored encrypted; restaurant owners never see them. **Not built yet.**
- **D54 answered.** Payment gateway: not decided yet (payments stay manual). SMS: a local Bangladesh provider, name to be given later. Attendance device: wanted later, brand and model to be given later. Nothing is built or called for any of them.
- **D57 answered (devices).** A signed device check-in marks the employee present automatically; corrections stay audited and the month lock still applies. **Not built yet** (needs an employee-to-device-ID mapping and a handler for `attendance_device` events). For a payment gateway callback, what the event should do is still open until a gateway is chosen.

## Built from owner answers (build 2)

- D46, D26, D62 and D42 are built (see the status document). D42 note: for a partly refunded order the stock cannot be returned in parts; it is returned when the last dish of that order is refunded.
- D47 and D45 are built (see the status document). Not decided: whether a transfer loss should also appear in profit and loss as a cost (today it is only shown on the transfer and in its audit event).

## Built from owner answers (build 4: customers and trials)

- **D65 (cashier kitchen access).** Cashiers get the full Kitchen module on branches where the POS and Kitchen grants are on: they see the board and move tickets (no prices shown). Waiters still have none.
- **D36 built.** `php artisan ops:retention` (scheduled daily 03:10 through `schedule:run`, so the one cron line is enough) anonymises production customers with no settled visit for two years (never-visited customers count from the day they were saved). Name and phone are removed, consent is withdrawn with a `system` consent record, bills and totals stay. Trial and demo customers are not touched.
- **Trial retention built.** A trial's data is deleted 10 days after its access ends by default. The Super Admin changes the days per trial when creating it or on its central page (0 to 365). The restaurant row stays with `purged_at` so the central audit keeps its references; all rows carrying that `restaurant_id` are deleted and the logins stop working.
- **Consent wording built.** Each restaurant owner writes one consent sentence (customers page); it replaces the old fixed labels at the till, on the guest QR form and on the customer page. Still one tick only, off by default, never assumed. Until the owner writes one the default is "I agree to receive offers and news."

## Built from owner answers (build 5: connections, keys, attendance devices)

- **D55 built.** The Super Admin sets a monthly limit per restaurant on its central page. Enabling a paid connection is refused when it would push the total monthly cost of enabled paid connections above that limit. **Owner confirmed:** if the Super Admin sets no limit, no paid connection can be enabled. Lowering the limit does not switch off connections already enabled; it only blocks new ones (owner confirmed).
- **D4/D56 built.** Central page `/central/settings` lets the Super Admin save, replace or remove one key per service slot (messaging, payment gateway, weather, accounting, attendance device). Keys are encrypted in `platform_secrets`, never shown again, never put in audit details. Nothing calls a provider yet.
- **D57 built.** Employees can have an attendance-device number. A signed event on an enabled attendance-device connection with `{"device_user_id","at"}` marks attendance: first scan of a day = check-in, later scans = check-out. It never overwrites a day a person recorded, ignores unknown numbers, employees not assigned to the branch, times in the future or older than a day, and locked payroll months. The outcome is written on the integration event. A person can still correct a device row (reason required, and the row becomes manual). Device format is my assumption until the device is chosen.
- **D41 default.** New branches now start with stock posted when the kitchen marks a dish ready; existing branches keep their setting.

- **Transfer loss in P&L (owner answered yes).** The valued transfer loss is a cost in Profit and Loss, shown as its own "Transfer loss" column and card (and in the P&L export), subtracted from profit. **Owner confirmed:** it is charged to the receiving branch, on the day the transfer was counted in. The branch consolidated margin view does not include it yet.

- **D59 answered (who).** Claude runs the restore test before every big update, on its own spare test database with the release zip. Claude does not touch the live hosting or the live database. Because Claude cannot reach the hosting, the owner (or whoever manages the hosting) still downloads a real backup from the control panel and hands it over for the test; the result is written in this log.

- **Payment gateway callback answered (log only).** A verified gateway callback is only logged on the connection's event list. It never changes a bill, payment or stock. Staff check the payment and mark it by hand. This is what the system does today, so nothing was built. Revisit when the gateway is chosen.

- **Delete means gone for good (owner answered).** Deleting an expense or a menu item removes it for good, with no "deleted items" list and no restore. A short audit entry (who, when, which record) stays. Open point for the build: a menu item that past orders used must not break old bills, so old order lines keep their own name and price copy, and any record with money already counted in a closed day needs a rule before it can be deleted. Decide that rule with the owner when the Delete button is built.

- **Delete rules (owner confirmed).** Expense: the owner may delete for good only when its business day is not closed; a closed day's expense can only be edited, with a reason. Records owned by Procurement or Payroll cannot be deleted here. Deleting removes the expense, its drawer movement and its history, leaving one audit note. Menu item (owner changed the first rule): the owner may delete any item, sold or not. It leaves the menu and the management list at once and cannot be restored. An item never sold is removed completely; a sold item keeps a hidden row (`deleted_at`) so old bills show its name as printed, and reports show it as "(deleted item)". An item with a recipe must lose the recipe first. A manager cannot delete either.

## Two-step staff sign-in (company first)
- Step 1: the person enters the restaurant email; an active, non-demo restaurant shows a company card (initial badge + name). Step 2: staff email + password posted to the existing `POST /staff/login` with the restaurant email carried as a hidden field. Authentication rules are unchanged.
- Owner rejected a staff avatar list and PIN login: no staff names/roles are shown before authentication, and no PIN or device registration exists.
- Trade-off: the company lookup reveals whether a restaurant email is registered. Mitigation: 10 lookups per minute per IP, 200 per hour globally; suspended, expired and demo restaurants are reported as not found. Logo upload is not built; the badge uses the restaurant's initial.

## Public landing page, demo requests and client list
- `/` is a public landing page (Starbucks-style green, sales focused, no negative messaging; a video message box is reserved for later). The central login has no link anywhere; it stays reachable only by typing `/central/login`.
- "Get free demo" opens a call-back form (name, phone, optional restaurant name), not the sample demo. Requests are stored in `demo_requests`, throttled (5 per hour per IP, 100 per hour globally) with a hidden honeypot field, and listed for Super Admins under "Demo requests" with a "Mark contacted" action. Phone numbers are personal data: only central admins can read them. Retention period for requests is not decided yet (open requirement).
- The client list shows only production restaurants a Super Admin switched on ("Show in client list" on the restaurant page, audited as `restaurant.landing_listing`). Do this only with the restaurant's permission. No restaurant is shown by default.
- "Enroll" goes to the existing registration form (still reviewed and approved by a Super Admin).
- Call-now number: shown in the landing header, hero and final call-to-action for a free demo or installation. A Super Admin changes or clears it any time under Settings ("Call-now phone number"); blank hides every call button. Changes are audited (`platform.call_phone`). No default number is shipped.

## Order confirmation is locked on phones
- Owner decision: a phone browser can only collect orders (waiters). Confirming an order, which creates the kitchen token and records payment, is done by cashier, manager, staff or owner on a tablet, laptop, computer or POS terminal.
- On phones, for every role except waiter: the New sale and table-order counter pages return a "not available on a phone" page (403), placing or settling an order is refused by the server, and "New sale" is hidden from the menu. A narrow-screen CSS fallback hides the sale form for those roles on phone-sized windows.
- A phone that requests the desktop site is allowed (owner decision). The check uses the browser's device headers and screen width, so it is a guard, not a security boundary.
- Waiters are unchanged on phones. Cancel, void and refund are not blocked on phones.

## Food items page and per-item taxes
- Menu management in the sidebar opens a sub-menu: Food items (list, add, edit, delete), Categories and Tax rates. Printing and settings stays separate.
- Adding or editing a food item takes the price and, for the owner, VAT %, SD % and Service / other % (default 0%), each "Added on top", "Already in the price" or "Not applicable". 0% or Not applicable charges nothing. Rates cannot exceed 50%.
- A rate typed on an item reuses an active rate of the same kind and percentage, or creates one named like "VAT 5%". The tax calculation (service and SD first, then VAT on the total, before any discount) is unchanged. Typing any rate turns on automatic tax for the restaurant, as before (open: a restaurant with no rates still types charges by hand).
- Managers may add and edit items but cannot set taxes (owner only), as before. Photos, add-ons and extra item options are not built (open product requirement).

## POS counter and dashboard redesign (from the approved demo)
- New sale now has a search box, coloured product cards, a vertical category list and a "Current order" panel with quantity steppers (− / +), item notes, a totals list and a big Pay button. Pay opens a payment pop-up with method tiles, the total, the change to give, quick cash amounts (1000 to 10), details and optional splitting. Pay Later branches keep a direct "Send unpaid order to the kitchen" button. The server still prices every order; the idempotent submit, retry and status check logic is unchanged.
- Dashboard shows settled gross sales, orders, average order, net sales, refunds and items sold, a settled sales breakdown (sub total, VAT, SD, service charge, discount), top-selling items and a breakdown by payment method (orders and amount, every enabled method listed).
- The items first left out for a product decision (order types, delivery channels, percent discount, photos, rounding, logo, table pick) were then decided by the owner; see the next section.

## Order types, percent discount, rounding, photos, receipt layout and table pick (owner decisions)
- **Order types.** New sale has Dine In, Takeaway and Delivery. A delivery order needs a channel (Own delivery, Foodpanda, Pathao Food, HungryNaki, Other app or phone; a fixed list, editable list not requested yet), the customer phone and the address. These are stored on the bill (`order_type`, `delivery_channel`, `delivery_phone`, `delivery_address`) and shown on the receipt and in the dashboard table "Settled sales by order type". The delivery phone and address are personal data kept with the bill; a retention period is an open requirement. Table orders (visits, guest QR requests) are always Dine In. An existing open visit keeps its type.
- **Table pick.** Dine In shows a Table list when the Tables module is granted and the staff member is not a waiter. Pay Later: picking a table adds the order to that table's open visit, or opens a visit (needs the visits permission, as before). Pay First: the table is recorded on the order. A table must be an active table of the branch. Waiters still use the table pages.
- **Percent discount.** The discount can be typed as an amount or as a percent (0 to 100, two decimals), not both. The server works out the amount (on the subtotal, half up) and stores the amount; the audit event also records the percent. The discount permission is unchanged.
- **Rounding.** Each order total is rounded to the nearest whole taka (half up), shown as a signed "Rounding" line on the bill, receipt, PDF and dashboard breakdown, and stored on the order (`rounding_minor`). Payments must equal the rounded total. Refunds: the refund that finishes a bill also gives back the rounding, so the customer always gets back exactly what was paid. Rounding is a per-branch setting (owner, Receipt and bill layout). Existing branches and branches created from now on have it on; the migration only changes new orders.
- **Photos.** A food item can have one photo (JPG, PNG or WebP up to 3 MB). The upload is decoded and saved again as a 480 px JPEG on the private disk (no metadata or scripts survive), and only signed-in staff of the same restaurant can open it through the app. Product cards show the photo, or the coloured initial.
- **Receipt layout (owner only).** Under Menu management, Printing and settings: show or hide the logo, upload or remove the restaurant logo (shared by all branches, 320 px), a header message and a footer message per branch, and the rounding switch. The logo and texts appear on the printed receipt, the secured digital receipt and the PDF. The public receipt serves the logo only for a valid receipt link.
- Still not built: item add-ons or sizes, a table map inside the order window, delivery rider tracking, an editable delivery channel list.

## Order panel redesign and token (owner decisions)
- The New sale order panel follows the reference: tabs "Order details" and "Guest info"; Order type, Table and Token in one row; a Food items list with quantity stepper, note (pencil) and remove; "Clear all"; one Discount box with an Amount or Percent type; totals; a dark Pay bar with a Back button. Delivery details and the optional customer name, phone and consent live in the Guest info tab (choosing Delivery opens it).
- **Token.** Every order has a token, shown on the kitchen ticket, ready list, bill and receipt. Left blank, the token is the order's daily number (stored as the token); the cashier may type their own (for example a buzzer number). It now works in both billing modes. When the token equals the daily number it is not repeated next to "#N".
- Not built from the reference: Change Waiter in the panel (waiters are assigned on the Tables pages), Advance, Item Wise discount, order-level Notes.
- **Item wise discount (owner decision).** The Discount row has Full or Item wise. Full: one box and a % / Tk toggle for the whole order. Item wise: each cart line gets its own box and % / Tk toggle (an amount is for the whole line; a percent is of the line). The two cannot be mixed on one order. The server works out and checks every line discount (never more than the line), stores it on the order line (refunds use it), and the audit event notes `item_wise`. The discount permission is unchanged.
- **Waiter, Advance and Notes in the order panel (owner decisions).**
  - *Waiter:* the order row lists the active waiters of the branch ("No waiter" by default). The choice is stored on the order (`waiter_id`, same-restaurant foreign key) and shown on the bill. A table visit that has no waiter takes the waiter chosen on its first order (needs the visits permission). A waiter taking an order is the waiter.
  - *Advance:* only the reservation advance. The panel shows the advance still held for the table (seated reservation), for information; it is applied automatically at settlement as before. No new kind of advance payment exists.
  - *Notes:* one note for the whole order (250 characters) stored on the order, shown on the kitchen board, kitchen ticket, ready list and bill. Item notes are unchanged.
- **Pay first tick and the token (owner decisions).** Under Printing and settings the billing mode is a tick: "Pay first" (the customer pays before the food is made) or unticked, Pay Later. In Pay First the **token is a physical object** (an electronic pager or a wooden token) given to the customer, numbered 1, 2, 3 and so on. It is for tracking the order only; the team takes it back when the food is handed over.
  - The order window shows a Token number box just above Notes. The cashier **must type** the number of the token being handed out (the server refuses a Pay First order without one). The box shows the lowest free number (one tap fills it) and the numbers in use.
  - A token that is still with another order (accepted and not yet handed over) cannot be given again. It becomes free when the order is handed over or is cancelled; the same number is then reused. Comparison ignores upper and lower case, so letters work too (for example W-3).
  - The counter screen shows the token large after confirmation ("Hand this token to the customer"). It is not printed as a number to keep: receipts show a small "Token N" next to the order. The kitchen board, ticket, ready list and bill show it.
  - The Ready screen has a "Customer token" search that finds today's orders with that token in any state (queued, preparing, ready, handed over, cancelled or refunded) and hands a ready order over (the existing audited serve action).
  - Pay Later: no token box, no token stored. Open: a screen listing tokens in use with a way to release one that was never handed over (for example a lost pager).
  - **Frozen tokens and Additional order (owner decisions).** A token stays frozen while any order holding it is not handed over; it cannot be typed on another order. For more food for the same customer, the cashier ticks **Additional order** (off by default, reset after every order) and types the token the customer still holds; with the tick, the token must belong to an active order (a token nobody holds is refused). The kitchen then sees the new ticket marked ADDITIONAL ORDER, and the token is freed only when every order holding it is handed over. The order window puts the token row (token box and the Additional order tick) right under the food items, above Order type, as in the owner's reference; a line under Pay reminds that the token and the order number are different. Kitchen board, kitchen ticket and Ready/Active orders show the token as a large bold badge (also in print).
- **Menu layout like the owner's reference.** In New sale the categories are pills in a row above the items (all caps, wrapping), and each item is a photo card with the name over the picture, the price at the bottom left and a "+" button at the bottom right (tap anywhere on the card to add). Items without a photo show their first letter on a coloured tile.

## Look and feel: one terracotta/cream theme for every restaurant

- Owner decision: all restaurants share one look, taken from the owner's own Café Rimjhim POS (layout and colours only). No per-restaurant colour setting for now.
- Palette: cream page `#f8f6f2`, white cards, terracotta accent `#995940`, dark brown text `#322922`, warm borders `#e9e3dc`. The white left sidebar, white top bar, 15px card radius and compact 15px base type replace the earlier green theme.
- Kitchen board is a card grid with a status colour on top of each card (waiting amber, ready green, late red) and the large token badge.
- Only the layout language was adopted. Business rules, online-only operation and the strict CSP are unchanged. Nothing from the Café Rimjhim public site, library, offline sync or service worker is used.
- Remaining pages keep their structure and pick up the new colours; any further page-by-page layout work is a later change.

## Staff profile chooser on a remembered browser

- Owner decision: after a successful staff sign-in, the browser remembers the restaurant. The next visit to the staff sign-in page shows a profile chooser (initial circle, name, role) instead of asking for the restaurant email. Clicking a profile asks for the password only. A link switches to the staff-email form, and "Not this restaurant? Change" forgets the restaurant.
- Authentication is unchanged on the server: restaurant email, staff email and password are still all checked. The staff email now comes from the chosen profile (server side, never rendered) instead of being typed.
- The remembered restaurant is an encrypted, HTTP-only, same-site cookie (`pos_device`, one year) holding only the restaurant id. It is set after any successful staff sign-in and cleared by "Change". Suspended, expired and demo restaurants are ignored.
- Only active staff of that restaurant are listed; the list shows no email addresses. A profile id from another restaurant, an inactive member or a missing cookie is refused. Profile sign-in is throttled to 5 attempts per minute per IP and profile (30 per IP).
- Trade-off recorded: anyone using a browser that remembers a restaurant can see its staff names and roles. A new or unknown browser still finds the restaurant by email, which keeps the existing lookup throttle.
- Central administrators keep their separate sign-in and guard; they have no profile chooser.

## Payment confirmation, printing and the kitchen buttons (Café Rimjhim pattern)

- The "I confirm payment was received" tick is gone from the payment window and from the pay-later settle form. Pressing **Confirm payment and order** (or the settle button) is the confirmation. The server still requires `confirmed` in the request and the page always sends it; refunds keep their own tick.
- After a paid order the page prints the **money receipt** and then the **kitchen token**, as two separate print jobs through the browser's print dialog, so any printer the computer can use works. The receipt prints when the branch receipt mode is printed or hybrid and the bill is paid; the kitchen token prints when the branch kitchen output is print or both. Two buttons stay on screen to print either slip again. A pay-later order prints only the kitchen token; settling a pay-later bill prints only the receipt. A status check after a lost connection never re-prints.
- The kitchen board has two buttons: **Food ready** and **Delivered**. A queued ticket goes straight to ready; the preparing time and audit entry are recorded at that moment. Delivered needs Food ready first, needs the "mark served" permission, and marks every item served. Delivering releases the token, because a token is held only while an accepted order is undelivered.
- Consequence for stock: the inventory trigger "when the kitchen starts preparing" now fires when the kitchen first presses Food ready. A refund or cancel before that moment still counts as "before the kitchen started" and returns the stock. Open question for the owner: post stock when the order is accepted instead.
- Open product requirement: the owner will pick which remaining Café Rimjhim operations to add or skip from `docs/RIMJHIM_OPERATIONS.md`.

## Void password, history search and the 30-minute warning (Café Rimjhim pattern)

- **Void password.** The owner sets one for the whole restaurant in Menu and settings (it asks for the owner's own sign-in password first). It is asked, from everyone including the owner, when an order is cancelled, a bill is voided or money is refunded. It is stored hashed on the restaurant, is never part of a stored request or an audit entry, and is separate from every sign-in password. Five wrong tries in five minutes lock that person out of these actions for the rest of the window; wrong tries and lockouts are audited. The permission for each action still applies first.
- **Open choice, decided for the owner to confirm:** until the owner sets a void password the three actions keep working with permissions only, and the settings page says so. The alternative is to block them until a password exists; say if you want that.
- **History search.** Bill history can be searched by bill number, order number or token (token is not case-sensitive), with an optional date. Order numbers and tokens repeat every day, so a date narrows them to one day; a bill number alone matches on its own. Each row lists its orders and tokens. Searches only ever look at this branch.
- **30-minute warning.** An accepted order that is not marked ready 30 minutes after it was placed turns red on the kitchen board, and a red banner with the count shows on the kitchen board and on New sale until the kitchen presses Food ready. No sound or pop-up; the board reloads every 10 seconds. The limit is the constant `Tickets::OVERDUE_MINUTES`.

## New sale restarted in a structured, locked form
Owner: the New sale text looked wrong, payment should copy Cafe Rimjhim, and finished screens must stay untouched while other items are built.
Decision: Rimjhim font stack at 14px; one scrolling order body with pinned footer; visible item notes; (i) tip for Additional order; advance chip; Rimjhim payment window; screen styles split into `public/css/` and locked by hash (`docs/UI_LOCK.md`).
Open: the 13px Rimjhim base size was not copied because it is small on tablets; confirm with the owner.

## Order number replaces bill number on screen
Owner: no separate bill number; only an order id. Chosen: a permanent six-digit order number per order (random, unique per restaurant, existing orders backfilled by migration `2027_01_07_000000_add_order_ref`). Shown on receipts, kitchen tokens, Order History and the bill page. Order History is one row per order. Customer purchase history (CRM) and exports still list bills and daily numbers; confirm with the owner whether they should change too.

## StoneBox Lab becomes a software company site; staff sign in moves to a subdomain
Owner direction (supersedes the single public restaurant landing page):
- `stoneboxlab.com` shows a software company: a light first page listing services (Restaurant POS, Turf, more later) with the company's minimal logo (owner supplies it). No staff sign-in link anywhere on this site.
- Each service opens a click-through demo made of HTML, CSS and browser-only JavaScript: no backend, database or real printing. A visitor who wants a real demo uses a contact or request form; the request reaches the owner.
- Staff sign in lives only on a separate subdomain (`staff.stoneboxlab.com`), served by the same app by host name.
- Sign-in: one ID and password per person. Decision: this replaces the earlier rule "restaurant email + staff email + password". If one ID belongs to several businesses (for example a restaurant and a turf), a chooser follows sign-in. Central administrators keep their separate guard and route.
Open: the logo file; service names and wording; the exact ID format (email or a short ID); how existing staff move to one ID; whether the demo request form stays the current `demo.request`; the subdomain DNS and Hostnin setup (owner does this); security review of cross-business sign-in before building (isolation tests are mandatory).

Update to the company-site direction: no "coming soon" wording anywhere. Turf is a service the company already provides (Turf POS and Turf booking; the owner has the software and will guide); its card shows a picture only. Demos are built later: for now each service is written on the first page, and a clickable button is added when its demo exists. No demo work now.

## Company home page live at `/` (owner-approved demo)

- `/` is now the Stonebox Lab company page: cover banner, two hand-drawn service cards (Restaurant POS & ERP, Turf Management Software), three client logos (Khulna Turf, Aurora Café & Bistro, Café Rimjhim) and a Request a demo strip. Service cards and buttons open the existing `demo.request` form. No staff sign-in link, no "coming soon" wording.
- Rounded shapes everywhere, thin grey strokes, palette unchanged. Drawing and entrance animations are CSS only (no JavaScript, no inline style; works under the strict CSP). Animations stop under reduced motion.
- Request a demo (nav, service cards, contact strip) opens a WhatsApp chat with the owner (`config/landing.php`, default number 8801997509956, prefilled message). The number is not displayed and no call link is shown on the public page for now; the old demo form route and central demo-request list still exist. `site_settings.call_phone` stays a central setting but is not shown.
- The landing client list is now fixed logos. The central "show on landing" flag still exists but no longer changes the page; decide later whether to remove it.
- Staff have no link on the public page until `staff.` subdomain sign-in is built; `/staff/login` still works by address.

## Staff host and one-ID sign-in (owner decisions)

- Staff ID = the staff member's own email (existing accounts keep working; no migration). Sign-in form: ID + password. The restaurant email step ("Find your company") is removed.
- The restaurant is derived from the matching staff record. Only active staff of non-demo, operational restaurants are considered, and the password must match each candidate. Unknown ID and wrong password give the same message and the same hashing work.
- Same ID and same password in several businesses: after the password is verified the person picks one on `/staff/login/choose`. Only the verified matches are offered, the choice expires after 5 minutes, and picking anything else signs nobody in.
- Remembered-browser profile chooser is unchanged (signs in with a password only for staff of the remembered restaurant).
- `STAFF_HOST` (for example `staff.stoneboxlab.com`) moves `/staff*` to that host with a redirect and sends `/` on that host to the sign-in page. Unset = single host, as before. Guest QR pages, receipts, registration, demo and central stay on the main host. The owner creates the subdomain in Hostnin and sets `STAFF_HOST` in `.env`.
- Sessions are per host (cookie not shared); staff must sign in on the staff host. Central sign-in is unchanged and still on the main host.
- Open: rate limit is per ID + IP and per IP only; revisit if staff share one office IP heavily.

## Central administrator signs in on the same form (owner decision)

- The staff sign-in page has no "Central administrator sign-in" link. A central administrator enters email + password on the same form; when the pair matches an active central administrator the person goes to central, using the separate central guard (the staff guard is signed out). Staff and central identities stay in separate tables and guards.
- The email alone never reveals a central account: unknown email, wrong password and inactive administrator all show the same message. Same throttle as staff sign-in.
- A person who matches both a central account and staff accounts with the same email and password chooses where to go (only verified matches are offered, 5-minute expiry).
- `/central/login` still works by direct address (fallback) but is not linked from the public or staff pages.
- Planned later, inside central administration: biometric / physical security key (passkey, WebAuthn) as a second step or replacement for the password for central administrators. Not built yet; needs its own spec (enrolment, recovery, revocation).

## No central sign-in address (owner decision)

- `/central/login` is removed (GET and POST). Central administrators sign in only through the shared sign-in form; a hidden-guard middleware returns 404 for every `/central` address when the central guard is not signed in, including for signed-in staff, so the existence of central routes is not revealed. The `central-login` throttle is gone; the shared sign-in throttle applies.
- Install and README instructions now point to `/staff/login` for the Super Admin.

## Complimentary (free) items (owner request, adapted from the Café Rimjhim POS)

- Each cart line has a **C** button (staff and owner). A dialog sets how many units are free (1 up to the line quantity) and a required private reason (1 to 300 characters). Free units are still prepared, delivered and used for stock, because the line keeps its full ordered quantity (`pos_order_lines.quantity`); `comp_quantity` is the free part.
- The server prices only the paid units (quantity minus free), in integer minor units: subtotal, line and order discounts, VAT/SD/service split and rounding all use paid units. Free value is never a discount, sale, payment, VAT, receivable, refund or cash movement.
- An order whose items are all free has a zero total. The cashier explicitly confirms it, no payment row is created, the bill settles normally and keeps its order number, token, history, delivery and reprint.
- Refunds cover paid units only; free units are never refunded.
- Receipts show paid units at the billed amount and a separate "(complimentary)" line at zero. Kitchen slips are unchanged (full quantity, no prices). Reasons are never printed, exported or shown on bills, history, reports or audit entries.
- Reasons live in `pos_line_complimentary` (composite foreign key to the order line, giver, time). Only the owner can open the "Free items" page; each open is audited (row count only).
- New permission `pos.complimentary`, granted by default to manager, cashier and waiter; the owner can switch it off per role. Open: whether waiters should have it by default.
- Reports: Top selling items show Qty (all units), free units, and Sales from paid units. Hourly totals already use settled bill totals, so free value is excluded; voided bills are excluded as before. Exports add a Complimentary column.
- Not copied from the reference: its offline queue, service worker and browser store. This POS stays online-only.
- Old orders migrate with zero free units. Rollback: the migration `down()` drops the reasons table and the column; before that, orders with free units would lose their free marking.

## Sales dashboard redesign (owner approved the demo)

- The sales page (`/staff/branches/{branch}/reports`) now shows: four cards (settled sales, orders, active preparing/ready, delivered), Payment Breakdown, Order Status, an hourly area chart with exact amounts on hover/tap/arrow keys, Top Selling Items (Qty, Comp., Sales with category), and a "Sales details" section (net sales, refunds, average order, items sold, settled sales breakdown, sales by order type with a percentage bar).
- Removed: the daily "Sales trend" bars, the payment-method donut and the old hourly bar chart. All their numbers remain available elsewhere on the page or in the Excel reports.
- Order Status counts accepted orders placed in the period by business date: preparing (queued or preparing), ready, delivered. Voided and cancelled orders are excluded; sandbox and production never mix.
- The chart script is `public/dashboard.js`; the route is now in the `script-src 'self'` list. No inline script or style.
- Item thumbnails are an initial letter (no product photos here). Money keeps the existing plain format.
- Open: whether to show product photos in Top Selling Items on desktop.

## New Sale window redesign and "Token" wording (owner request)

- The visible words "Wooden token" are now "Token" everywhere: New Sale, Order History, the printed receipt ("TOKEN") and the docs. Database fields (`collection_token`) and code names are unchanged.
- New Sale keeps every field and rule. Order type is now three icon buttons (Dine In, Takeaway, Delivery) that drive the same hidden select, so table, delivery and guest rules work as before. Token has an icon; a count badge shows the units in the order.
- Desktop: the product list and the order panel scroll on their own; search, categories and the Total / Pay bar stay visible.
- Narrow screens (tablet, waiter phone): categories scroll sideways, controls are at least 44 px, Total, Order count, Pay and Back are pinned at the bottom, and the payment window opens as a bottom sheet.
- Palette for this screen: accent #B6532A, peach #F9E9DF, border #EADDD4, text #251914 / #79665C.
- Unchanged owner rule: sales are still not taken on phone-sized screens except by waiters, so the phone layout is for waiters; tablets and POS terminals get the full screen.
- UI lock hashes were regenerated for the changed locked files (pos-sale.css, pos-pay.css, pos.js, counter, history and receipt views).

## New Sale layout v3 (owner-approved demo)

- A "New sale" pop-up opens first with order type, table, waiter and (Delivery only) delivery details; "Start" closes it. The order panel shows one line ("Dine In · T3 · Rahim") with a Change button, so the item list gets the space. For Pay Later branches the pop-up also carries the optional customer fields and visit label.
- Token, "Additional order", the free/in-use token line and the optional customer fields moved into the payment window (Pay First). Field names are unchanged, so every rule works as before.
- Discount is one row, the kitchen note is one line, and totals are two columns. A drag/keyboard divider (double-click resets) lets staff give the order list more or less room; it is kept only while the page is open (no browser storage).
- The sidebar stays visible on the sale screen. A « button minimizes it to an icon strip (CSS only, nothing stored; it resets on reload). Between 901 and 1199 px it starts minimized; under 900 px it stays the slide-in menu.
- Waiter defaults: a waiter's own sales use their own account (unchanged). For owner/manager/cashier the waiter stays "No waiter" until chosen; remembering the last waiter would need browser storage, which the project forbids.
- Open: whether to keep the "Free token / In use" line in the payment window.

## Kitchen token: bigger item lines

- On the kitchen token, each item line (quantity and name) is now bold and about 1.7 times the base size, so it reads like the token number. Notes stay bold but smaller. Printed width is unchanged; long names wrap.

## Cash checking and Daily reports (owner-approved demo, Rimjhim rules)

- Cash checking is a sidebar page (reports permission). One check per business day, or one per shift when the owner turns shifts on in Printing and settings (2 to 4 shifts with names and start/end times, in order, not overlapping, inside the business day). Sales and expenses are split by the time they were recorded.
- Expected cash = starting cash + net sales (+ cash reservation advances) − cash expenses paid − Bank POS − bKash − Other Payments − Savings/Owner Transfer. Difference = counted − expected.
- Net sales = money received in the window (all methods, after discounts) minus refunds paid in the window. Voided and unpaid bills, demo and trial sales are left out.
- Only expenses paid in cash leave the drawer (read from drawer movements). A payment of an older expense shows as "Previous Unpaid", an expense paid on its own date as "Today's Expense". Bank/bKash/card expenses stay in Expenses and do not change expected cash.
- Starting cash is suggested from the previous count (previous shift, or the previous day's last count) and can be changed. Bank POS, bKash, Other Payments and Savings are typed by hand and default to 0; the POS record of each is shown only as a small grey hint, never filled in.
- Difference bands: Balanced (0), Within tolerance (up to the branch tolerance, default 100.00, owner-set), Mismatch (explanation required before closing). A missing count is "not counted", not zero, and cannot be closed.
- Denominations: ৳1000, 500, 200, 100, 50, 20, 10, 5, 2, 1 plus an Others amount.
- Saving is server-side with an operation id (a repeated tap changes nothing) and a revision (a stale page gets a conflict). Closing stores a fixed snapshot. Only the owner can reopen, with a reason; both are audited. Unlike the Rimjhim app, there are no browser drafts: nothing is kept in the browser.
- The Daily report page shows the plain report (whole day, or whole-day plus per-shift sections), a PNG download drawn in the browser (only once the day is saved; no denominations), Print / Save as PDF, and a CSV export (formula characters escaped).
- The old cash_closings table stays as history and for the older Excel "cash closings" export; new checks are stored in daily_cash_checks. A day closed in either place blocks edits of that day's expenses.
- Decided by the owner: reservation advances taken in cash stay as their own drawer line (shown only when non-zero), and Savings/Owner Transfer is a hand-typed number.

## Sidebar groups replace the pill tab bars (owner-approved demo)

- The pill tab bars on every workspace page are gone; every link lives in the left menu. A big item with small items opens on click and stays open for the page you are on; the page is highlighted. Nothing is stored in the browser.
- Order: Dashboard, New sale, Active orders, Order history, Expenses, Service (Open visits, Ready to serve, Complimentary items), Tables (Tables, Guest requests), Reservations, Customers, Menu management, Cash checking (Check cash, Daily reports), Reports (Sales report, Profit and loss, Excel reports), Inventory, Procurement, Payroll, Integrations, then Printing and settings, Users and access, My password.
- Each link still shows only when the member's role, permission and licensed modules allow it. "All modules" now holds only modules without their own pages. "Free items" is renamed "Complimentary items".
- The guest-request count shows beside "Guest requests" on the Tables pages and refreshes there.

## Date row on Sales, Profit and loss and Expenses (owner-approved demo, Rimjhim style)

- The heading sits on the left and one row on the right holds Date range, From, To and Apply. Choosing a ready-made range reloads the page; changing a date switches the box to "Custom dates"; Apply shows the dates. A ready-made range wins over the dates the row sends; "Custom dates" uses them. Nothing is stored in the browser.
- The "Excel: these dates" and "Excel: whole month" buttons left the Sales page; Excel downloads stay under Reports → Excel reports.
- Fixed: on phones and narrow windows the menu showed in the page flow instead of as the slide-in drawer (the minimize rule overrode it); the sticky rule now applies only above 900 px.

## Active Orders: item-by-item Ready (owner-supplied reference prototype and workbook)

- The Active orders page (kitchen board) now has a Ready button on every item line, a progress bar ("2/3 items ready"), and two order-level buttons. Marking the last item Ready only unlocks the order Ready button; the order stays Preparing until staff press Ready themselves. Undo on any item locks it again. A click covers the whole quantity of a line; order lines are stable by id, so identical products do not mix.
- Order Ready locks the items, keeps the order on the board and unlocks Delivered. Delivered needs Ready first, takes the delivery time and person, moves the order to the Delivered tab (today's handed-over orders) and never marks anything paid. Tabs: Active, Preparing, Ready, Delivered, each with a count.
- Everything is enforced on the server inside one transaction: the order row lock, an order version (a device with an old screen is refused and the page shows the latest), a request id per button press (a double tap or retry does nothing twice), the item rule inside the existing "ready" step (so the old direct route obeys it too), roles (kitchen roles; Delivered needs the existing deliver permission), and the branch and restaurant scope. Each action records who and when in the audit trail.
- The first item marked Ready moves a queued order to Preparing (the existing step, so stock consumption set to "preparing" still posts once). Stock consumption set to "ready" posts once at the order Ready step; re-readying after a reopen cannot post it twice.
- Reopen: an owner or manager can return a Ready, not-yet-delivered order to Preparing with a written reason (audited). Delivered is final.
- Payment status ("Paid" or "Not paid · amount due") is shown on each card only for staff who may take payment; kitchen-only roles still see no money.
- "Synchronize in real time": the board reloads every 10 seconds and every action is a live round trip to the server. No browser storage, no service worker, no offline queue and no push connection (the project rules).
- There is no cancel-one-item feature in the app today (a whole order is cancelled or refunded), so no per-item "cancelled" state exists to exclude. If one is added, cancelled lines must be left out of the readiness count. A new item always starts pending.
- Branches whose kitchen output is "Printed tickets only" show the board read-only, as before.

## Active Orders: Rimjhim-style two-step flow (owner decision, replaces the "last item only unlocks Ready" rule above)

- The order card has one big **Ready** button. Pressing it marks the order Ready (every item not yet ticked is marked in the same step), and the button is replaced by **Delivered**. Pressing Delivered takes the order off Active (it appears under the Delivered tab) and frees its token for the next order. Delivered never marks anything paid.
- Ticking items one by one is optional: staff may tick items as they are made, but Ready does not wait for it, and  An order with no items cannot be Ready.
- Unchanged: server-side order version and request ids (stale screens and double taps are refused or harmless), roles (kitchen roles Ready; the deliver permission for Delivered), audit with person and time, owner/manager reopen with a reason, summary cards and tabs.
- Known small edge: the Delivered tab lists orders by their business date, so an order placed yesterday and handed over today shows under yesterday's date in Order history, not in today's Delivered tab.

- Update (owner): ticking the last item makes the whole order Ready by itself (Delivered then replaces Ready), exactly as pressing Ready does. Items can be undone until the order is Ready; after that only an owner or manager can reopen it.

## Active Orders: the four cards are the filters (owner decision)

- The small Active / Preparing / Ready / Delivered tabs are removed; they only repeated the cards. The four cards (Preparing, Ready to collect, Overdue 30+ min, Delivered today) are the filters: clicking one shows that list, the open card is outlined, and clicking it again (or "Show all active orders") returns to every active order. "Overdue" is a new list of orders still being made for 30 minutes or more.

## Expenses (Rimjhim-style), owner-approved demo
- Expenses page: four summary cards (total, paid, unpaid, entries), status chips (Paid, Partially paid, Unpaid), a top-right "Add expense" button that jumps to the form, edit popup, Mark paid, owner-only delete, and an expenses-by-category list that adds up to the total.
- Mark paid posts only the remaining balance, today. A settled expense retried changes nothing. An edit form built from an older copy (version number) is refused.
- Payment date: staff (manager) use today only for the expense date and payment date; the owner may use earlier dates, never a future one, and the payment date cannot be before the expense date. A cash payment is counted in Cash checking on its payment date (an earlier date is placed mid-day of that business day); a payment dated on a closed day is refused. Bank, bKash and card payments never change expected cash.
- No reason is asked for an edit (owner answer). Delete stays "for good" with a short audit note, still refused on a closed day (owner answers). No "Deleted expenses" page, and Cash checking and Daily reports are unchanged (owner answer).
- Owners can add expense categories (names, unique per business, "Uncategorised" is always last). Categories stay stored as names; a category change moves no money.
- Offline queues and synchronization from the reference are not built (project rule: online only). The same protections are server-side: version check, row lock, one request key per new expense.
- Open: Mark paid on an expense that already has a payment method keeps that method on the record but uses the method chosen in the popup for the drawer decision.

## Bulk menu upload (owner-approved demo)
- Menu management has "Bulk menu upload" (owner only, because the file also sets VAT, SD and service charge). Excel (.xlsx) or CSV from a downloadable template: Food name, Category, Price, and optional VAT %, SD %, Service charge %, each with "included in the price? Yes/No". No photos or descriptions; they are added later with Edit. Items without a photo show "No photo yet".
- The file is checked first and nothing is saved until the owner confirms (the checked rows wait on the server for up to an hour, one use only). Rows with errors are left out of the import; the rest is added.
- A category that does not exist (compared ignoring letter case) is created. A food item with the same name in the same category, already on the menu or earlier in the file, is skipped and never overwritten, so a bulk upload cannot change prices.
- Up to 500 rows and 2 MB per file. New items are available at the current branch only, the same as adding one item by hand.

## Guest QR request popup

- Staff with `tables.requests` (owner, manager, cashier by default) see a popup for pending guest requests on every staff page of the branch. It asks the server every 10 seconds (`/requests/alerts`); nothing is kept in the browser. The sound repeats every 3 seconds until every request is accepted or declined (browsers may keep sound blocked until the page is clicked once).
- Accept from the popup records the staff check itself (owner decision: no separate "I checked at the table" step in the popup). Pay Later sends the order on; Pay First opens the payment window and the usual payment rules apply.
- Decline stays on the current page with an optional reason. Waiters and kitchen staff get no popup.
- Because the popup script runs on every staff page, the Content-Security-Policy allows `script-src 'self'` (still no inline script) on all signed-in staff routes.

## Floors, areas and the 2D floor plan

- A branch has floors, a floor has areas, and every area has its own 2D plan (walls, doors, bar counters) and its own tables. Tables carry a shape (square or round) and a position on the plan. Table codes stay unique inside the branch, as before; the same code may exist in another branch (owner decision).
- The system places a new table in the first free spot by its seats; the owner can then drag it. Users with `tables.manage` edit the plan (owner by default). Everyone with table access sees the same plan on the Tables page, with live state: free, busy (open visit), guest request waiting, inactive. Tapping a table jumps to its card.
- Dragging happens in the browser, but nothing is stored there. "Save layout" posts the whole arrangement to the server, which checks every block (inside the plan, no overlap between tables, counters and walls, tables of this area only) in one transaction.
- Names of floors and areas are unique (a floor name per branch, an area name per floor, case-insensitive). A floor or area can be removed only when it has no tables; a floor keeps at least one area and the branch keeps at least one floor.
- The first time someone with `tables.manage` opens the Tables page, a "Main floor / Main area" is created and tables that had no place are placed. Others never write.
- The old free-text "Section" is no longer asked for; existing values stay in the data.

- Table seats are a single number: the table type (single, 2-seater, 4-seater, family) now follows the seats, so choosing a type can no longer disagree with the seat count. Changing seats or shape keeps the table where it stands when the new size fits, otherwise it is placed again.
- Seats can be arranged around a table: the owner drags a seat dot toward another side of the table block and saves the layout. The four side counts must add up to the table's seats; without an arrangement the seats split half on top and half below.
- Selecting a table in plan edit mode shows a small form to change its name, seats and shape.

- Block size on the plan: with a block selected, Wider, Narrower, Taller and Shorter change its length and width one grid block at a time (tables, walls, doors and counters; minimum one block). The saved size is kept; it is reset to the seat-based default only when the table's seats or shape change.

## Home delivery (v0.12.33)

- **Public page and link.** Each branch has one public link `site/<link-name>`, proposed from the names (`restaurant-branch`, or just `restaurant` when the restaurant has one branch). Owner and manager can change it; a name taken by any branch, or one the site already uses (staff, central, my, t, r, …), is refused and free suggestions are shown. The page needs the platform module `delivery` (new) granted to the restaurant and the branch, plus POS. The central administrator must enable it per restaurant and branch; it starts off everywhere.
- **Open or closed.** Taking orders needs the branch switch ON (Home delivery: ON/OFF button in every staff page header; owner and manager, or anyone granted `delivery.manage`) and the day's opening hours (Bangladesh time): ordering starts 30 minutes after opening and stops 30 minutes before closing. A day must be longer than one hour and close on the same day. A branch with no hours set never opens. A closed page still shows the menu with a notice.
- **Customer account.** One platform-wide account per person (mobile number is the ID; name; password of at least 8 characters; email optional and only for password recovery). Restaurants never see accounts; they see only the name, phone, address and items of orders placed with them. A customer sees all their orders from all restaurants under My orders.
- **Password reset.** Only by email link (one use, expires in 60 minutes, same answer whether or not an account or email exists; changing the password signs the other devices out). Staff-assisted reset is switched off completely: no restaurant staff member can change a customer's password. Customers without an email contact platform support. SMS/OTP reset is a later step. Sending needs a mail account in `.env` (`MAIL_*`).
- **Limits.** One account may have at most 3 open orders and one connection (IP, stored only as a keyed hash) at most 12, across all restaurants. An order stops counting when staff decline it or release it to a rider (my reading of the owner's message, which was cut off: confirm). Sign-up, sign-in, reset and ordering are rate limited.
- **Phone numbers are not verified** (no SMS). The restaurant can call the customer from the popup before accepting; that is the check.
- **Request, then order.** A customer's order is only a request: no bill, kitchen ticket, stock or money. Staff get a popup with sound (repeats until decided, like guest QR requests) with a Call link, address, items and total, then Accept or Decline (with a reason shown to the customer). Accept re-prices at the branch's current menu and creates a normal **Pay Later** order of type Delivery, channel "Home delivery", even in a Pay First branch (the customer pays the rider cash on delivery). Accepting twice cannot create two orders.
- **Delivery charge.** A fixed amount per branch, set in the Home delivery settings. It is stored on the request when it is sent and added to the bill as a hidden system item "Home delivery charge" (never in menus, hidden from the kitchen, shown on the bill and receipt). Variable charges are later work.
- **Kitchen and Active orders.** The ticket is labelled HOME DELIVERY and the card is purple. When the kitchen marks it Ready it leaves Active orders (and Ready to serve) and waits on the new Home delivery page.
- **Home delivery page** (after Order history): Waiting, Being cooked, Ready, On the way, Delivered and Declined. Ready orders are released to a rider by entering the rider's name and phone. "Received payment" (needs the payment permission) records cash, bKash, card… with a reference for non-cash, and settles the bill, so sales and accounts see it. The customer sees Checking → Being cooked → On the way (with the rider's name and phone) → Delivered; "Ready" still shows Being cooked. The status page reloads itself every 10 seconds; no script or storage in the browser.
- **Permissions.** `delivery.requests` (accept, decline, release, receive; payment also needs `pos.settle`) defaults to manager and cashier; `delivery.manage` (switch, link, charge, hours) defaults to manager; the owner always has both. Waiters have no access.
- Open: payment gateway, variable delivery charge, SMS verification, phone number check by OTP, customer app.
- The plan colours on the Tables page (free, busy, guest request waiting, inactive) refresh from the server every 10 seconds (`plan/states`). Only the colours change; nothing is stored in the browser, and the edit mode does not refresh so unsaved arrangements are never disturbed.

## Storefront, phase 1 (v0.12.35)

- **Look.** The customer pages use a Rose Red palette kept as tokens at the top of `public/css/shop.css` (not the pink of the earlier status art, which is redrawn in phase 3). The home delivery status art is unchanged for now.
- **Restaurant first.** A branch link opens that restaurant's storefront: header with name and logo, cover, cuisine line, open or closed, "orders until", delivery charge, a search inside the restaurant only, category thumbnails, a bar that sticks under the header and follows the section being read, the menu, a floating cart bar, bottom navigation (Home, Explore, Orders, Profile) and "Explore other restaurants" at the end. Favorites, ratings, offers and delivery-time estimates are not shown because there is no data behind them.
- **Pictures.** The logo is the restaurant's receipt logo. The cover photo and a cuisine line are set in the Home delivery settings; food photos come from the food items. Anything missing shows a placeholder. Public picture routes (`/link/logo`, `/link/cover`, `/link/photo/{item}`) serve only the live branch's own pictures and only items sold there now; they may be kept 5 minutes by the browser, every other response stays non-cacheable.
- **Popular.** The "Popular with customers" row appears only when real, non-demo sales of the last 30 days exist (at least 3 units per item).
- **Marketplace opt-in.** "Explore other restaurants" lists branches whose owner ticked "show this restaurant in the marketplace" and that central has not blocked (button on the central restaurant page); the branch must be live with the delivery module granted. The marketplace page itself (own address, search, filters) is phase 4; it will use the same flag.
- **One restaurant per cart and per order** (riders' fees differ). Adding from another restaurant asks first ("Keep my cart" / "Clear and start new"); nothing is removed silently.
- **Scripts.** The storefront has its own `script-src 'self'` file (`public/shop.js`, no inline script). Without it the page still works with number boxes and an "Order now" button. The browser keeps nothing: quantities are sent to the server when "Order now" is pressed.

## Collection receipt and kitchen token redesign (v0.12.36)

- Both slips follow the owner's reference: black and white, 80 mm paper (72 mm printable) and 58 mm paper (48 mm printable). All data, totals and print logic are unchanged; only the templates and `public/css/pos-slips.css` changed (a locked screen: `docs/ui-lock.json` regenerated on purpose).
- DUPLICATE badge: The first time a receipt or kitchen ticket is opened for printing it is the original (no badge); any later print, for example from Order History, shows DUPLICATE. Stored in `pos_bills.receipt_printed_at` and `pos_orders.ticket_printed_at`.
- The ADDITIONAL ORDER banner is a full-width black bar. Browsers that cannot print backgrounds fall back to an outlined bar.
- Tokens longer than 4 characters (receipt) or 3 (kitchen) print smaller so they never break across lines. Item names wrap and are never cut.
- Currency is printed with the Taka sign on the slips. The PDF receipt is unchanged.
- Printing: before the print window opens, the page now waits for the logo to load and for the slip to render. If the receipt page answers 403/404 (Receipts module or print mode off) the cashier sees a clear message, and it is no longer overwritten by the kitchen token message. The blank-print report could not be reproduced here with the module on; this is the most likely cause and a timing fix. Needs confirmation on the real printer.

## Simple Void / Refund window (v0.12.38)

- Order History: "Void" / "Void / Refund" opens a small window with the order details, the void PIN (only when the owner set one) and the refundable amount (0 up to what was paid, default the full amount). It posts to `POST pos/bills/{bill}/reverse`, which uses the same idempotent billing path (action `reverse`).
- An unpaid bill is voided. A paid bill is refunded in full or in part (0 allowed), automatically through the payment methods used (cash first), and closed as refunded. Permissions are unchanged (`pos.void` / `pos.refund`); the void PIN is still checked and rate-limited.
- Decided defaults (owner has not answered): the reason is no longer asked (the audit entry says "Voided from order details", still with staff and time); stock is not returned for food the kitchen already started, stock of untouched orders is returned as before.
- Per-dish refunds stay available on the bill page ("Open order") as before.

## Thermal printer fit (XP-80)

- Reported: PDF print works, the XP-80 thermal printer prints nothing. The slip was centred at a fixed 72 mm; if the driver gives the browser a page wider than the roll the slip sits beyond the paper edge. The slip now starts at the left edge with no page margin, and the page has no extra height, so it falls on the paper whatever page width the driver reports.
- Printer set-up still matters: in the print window choose the printer's 80 mm roll paper size, margins None, scale 100%, headers and footers off. Open question: confirm on the real XP-80 which paper size the driver offers.
- Follow-up: the staff saw the slip only at a 15% print scale, so at normal scale it sat outside the paper. The slip now always takes 100% of the page width the driver gives (any paper size or scale), with all parent boxes reset in print; checked at 80 mm, 58 mm and 210 mm widths. A page-wide card border from the general section style was also removed from the slip.

## Active orders: no page jump

- Ready / Delivered / Served and the 10 s (kitchen board) or 15 s (Ready to serve) refresh now update the board in place (`public/live-board.js`): the page does not reload and keeps its scroll position. Every action is still a normal server round trip; if the background send fails the form is submitted the normal way. Without JavaScript the old page reload remains. The refresh pauses while someone types in a box on the board.

## Settings split into short pages (v0.12.41)

- "Printing and settings" was one long page. It is now: **Printing** (kitchen tickets, money receipt, paper width, receipt layout), **Settings** → Billing (pay first/later, business day, payment methods, cash checking), Tax rates, Void PIN, Others (reservation length, stock consumption), and **Users and access** → Team members, Who may do what (roles open one at a time, with an "x of y allowed" count). All still owner-only, as the sections were before; no permission was widened. Old `pos/manage` redirects to Billing.
- Every save goes back to the page it was made on. The save endpoints are unchanged; the Printing and Others forms send the current billing mode and payment methods unchanged.
- Categories left Menu management. They sit in a closed "Categories" box on Food items (add, rename and switch on/off as before). A new category can also be typed while adding a food item ("Or a new category"); an existing name is reused.
- The unused one-page view `pos/menu.blade.php` was removed.

## Table QR: guest ordering page and printed card

- The page a guest sees after scanning a table QR now uses the home-delivery storefront look (`public/css/guest.css` on top of `shop.css`): header with logo (or the first letters of the restaurant name), branch and table, welcome banner, search, sticky category bar, food cards with photos and Add / − + buttons, and a bottom bar. Only foods that are available for the branch (ticked in Menu management, product and category active) are listed, as before (`Menu::forBranch`).
- The button wording is **Place order** (the earlier "Send request to staff" was confusing). It is a two-step flow: the menu posts to `t/{token}/review`, which shows the chosen items (quantities can be changed or set to 0), a note and the optional CRM details; "Place order" then posts to the unchanged `requests` endpoint. The server still prices every line again and it is still only a request until staff accept it; the status page says "Order placed!", then "Order confirmed" or "Order not accepted". The chosen items are kept in the session only so "Add more food" returns to the same quantities; nothing is stored in the browser.
- New public, token-checked routes `guest.logo` and `guest.photo` serve the restaurant logo and an available food's photo (public pictures, cached 5 minutes like the storefront). `guest.table` may load `shop.js` (same-origin script only, no inline script).
- Every customer page ends with "Software provider: stoneboxlab.com", linking to `config('landing.provider_url')` (env `LANDING_PROVIDER_URL`, default `https://stoneboxlab.com`).
- Printed QR: `Qr::pdf()` draws a framed card (rounded rose frame, header band, big table number, section, QR with corner brackets, "SCAN NOW TO ORDER" ribbon, three steps, footer). The uploaded restaurant logo is shown in the header only when one exists; there is no initial letter on the card. Long table or restaurant names shrink to fit. Colour is Rose only. "All tables" gives four cards per A4 page; one table gives one large card on A5.

- The "QR image" download of one table is now the same framed card as the PDF (1000 × 1400 px PNG, `QrCardImage`, drawn with GD and the bundled DejaVu Sans font in `resources/fonts`, licence file included). If the server's PHP has no FreeType support it falls back to the plain QR picture.
- The printed card (PDF and PNG) also carries "Software provider: stoneboxlab.com" in small text at the bottom (the PDF text is a link), so guests at the table can see who provides the software. The address is `config('landing.provider_url')`.

## Text size on slips, optional token, received amount and change (owner requests)

- **Text size on slips** (Printing → "Text size on slips", owner only, per branch). Kitchen token: Food items, Token number, Everything else. Money receipt: Text, Token number. Each is 50% to 160% in steps of 5 (sliders, − / + buttons, presets Extra small / Small / Normal / Large / Extra large) with a live preview of the slip beside them (80 or 58 mm as set for the branch, optional long-name test). Saved in `branches.kot_item_pct`, `kot_token_pct`, `kot_text_pct`, `receipt_text_pct`, `receipt_token_pct` (default 100, so nothing changes until the owner changes it). Because pages may not carry inline styles, sizes are CSS classes (`tx-N`, `tk-N`, `ki-N`, see `App\Domain\Pos\SlipSize` and the end of `pos-slips.css`). The digital receipt page for customers (A4 view) is not resized.
- **Token is optional** in Pay First. Left empty, the order has no token and goes through. The kitchen token then shows the order's daily number as the big number with "No token · Order #…"; the money receipt leaves out the COLLECTION TOKEN block. A token already with another order is still refused, and the message now names the lowest free token ("Use free token 3, or tick Additional order…"). "Additional order" still needs the token the customer holds. Pay Later is unchanged (no token).
- **Received amount and change** (payment window of New sale and Settle bill, cash only). The change appears as the received amount is typed. If less than the amount is received, the window says "Still to pay" in red and Confirm is off. Quick buttons are **Exact** plus four round amounts above the bill in steps of the usual notes (50, 100, 500, 1000), for example 1,670 → 1,700, 2,000, 2,500, 3,000 and 320 → 350, 400, 500, 1,000. After confirming, the notice on the cashier's screen says "Give back change N". **Nothing about received amount or change is printed on the money receipt** (owner decision). Card and mobile methods have no received box.

## HR section (renamed from Payroll; owner requests)

- The module and sidebar group are named **HR**: Employees, Holidays and leave, Roster and attendance, Advances, Salary sheet, HR settings (owner only). Routes keep the `payroll.*` names.
- **Salary password.** One password per restaurant, separate from the login and void passwords (`payroll_policies.salary_lock_hash`). Until it is entered, salary figures are hidden on screen (`৳ ••••`) and the salary pages, advances, payslips and salary downloads are refused by the server (middleware `salary`, `Salary::visible()`). Unlocking is per signed-in person and lasts the owner's chosen inactivity time (1, 5, 10 or 15 minutes, default 5); every page view slides it; "Lock now" ends it. Five wrong tries block salary for 15 minutes (counted in the policy row, outside a transaction so failures persist). Unlocks, failures, blocks, password changes and access changes are audited (`salary.*` events) and listed under HR settings → Salary password & privacy. Only the owner sets or changes the password (current salary password, or the owner's login password to reset); it must differ from the login password. Owner and HR always may see salary; a manager only when the owner allows it; cashier, waiter and others never.
- **Employee profile**: ID code (three letters of the restaurant and a number, e.g. AUR-0007), photo (private disk, JPEG), father, mother, address, **NID or birth registration number (required, 10/13/17 digits, unique per restaurant)**, blood group. Activate, deactivate, delete: delete is refused when payroll, attendance, leave, roster or advances mention the employee (deactivate instead); inactive employees are left out of attendance, leave, advances and the salary sheet. The ID card is a 54 × 86 mm PDF (front and back; back has a QR of the ID code only), generated on demand; no salary or NID is printed.
- **Bulk upload** by CSV with a template (up to 500 rows, 1 MB). Every row is checked (name, NID format and uniqueness, salary, blood group, date); only ready rows are imported, into the current branch. Importing salaries needs the salary password. Pictures are added later one by one. `.xlsx` upload is not offered.
- **Holidays and leave.** The owner sets holidays per month (default 4) and, per year, casual 10, sick 14, earned 12, and a special leave the owner names with paid or unpaid. A request beyond the allowance is split: days inside are paid, days over are recorded as a second **unpaid** record, which the salary sheet deducts (when "unpaid leave reduces pay" is on). A holiday request must stay inside one month, other leave inside one year. Management records all requests; there are no employee logins.
- **Day rate** is the owner's choice: gross ÷ 30, or gross ÷ (30 − monthly holidays). It is stored as `divisor_days`; the old direct divisor input is still accepted. **Holiday encashment** (owner choice, default off): holidays not taken in a full month are paid at one day's pay each; not applied in a joining or leaving month. Net pay = gross − absence/unpaid deduction + encashment − advance recovery.
- **Payslips**: one employee for a month (`employees/{id}/payslip/{YYYY-MM}.pdf`) or every employee of a run in one PDF. Before the owner finalises a month the payslip is marked DRAFT. Default weekly off and opening hours are stored for employees without a roster; they do not change deductions (absence is still recorded explicitly).
- Open: a leave-type quota for a partial first year is not prorated; encashment in partial months is not paid; hours-based attendance from the default hours is not calculated.

## Attendance with entry time (owner request; same PR as the HR section)

- The sidebar has an **Attendance** folder: Mark attendance, Attendance report, Roster and shifts, Settings (owner only). Marking needs `payroll.attendance` (owner, manager, HR); the report needs `payroll.view`.
- **Mark attendance** (`hr/attendance?date=`): per person an entry-time picker (time box, −/+ five minutes, quick chips On time, +5, +10, +15, +30, +60 minutes after the start time). Present without a time means the person came at the **start time**: the rostered shift's start, else the owner's default start time (`payroll_policies.open_from`, default 10:00). Absent stores no time. A correction of an already marked day still needs a reason, and approved payroll months stay locked (existing rules).
- **Late** = entry time − start time, counted only when it is more than the **grace** (default 5 minutes, owner can set 0/5/10/15), and then counted from the start time (10:12 is 12 minutes late). A day is marked red at the owner's limit (10, 15, 20 or 30 minutes; default 15) or more. **Late never changes salary** (owner decision); it is counted and shown only. A rule such as "three late days equal one absence" is not built.
- **Report**: day wise (start, entry, late minutes, status; red rows) and month summary (present, absent, late days, red days, total late minutes), both searchable by name or ID; the Excel attendance export has Start and Late minutes columns. Half days count as present for the summary.

## Daily due list, receipt change, Unpaid bills, dashboard cards (v0.12.47)
- **Daily due list** (Cash checking menu): every active expense whose paid amount is below its amount, dated on or before the chosen business date (a future date is held at today). The PNG is drawn in the browser (like the daily report) and is offered only after the daily report of that day has been saved in Cash checking (every shift when shifts are on). Same permission as Cash checking (`reports.cash`).
- **Receipt change**: the customer receipt (print, web and PDF) shows Received and Change under a cash payment when the cashier entered the cash received. Entering it stays optional (blank means exact cash); sales and cash reports still use the bill amount. Non-cash methods never show it.
- **Open visits is now Unpaid bills** and is listed in the sidebar only when the branch is in Pay Later mode (a mode change already requires no open bills). The page explains what it is.
- **Dashboard cards** link to their pages (Settled sales to the details below, Orders and Delivered to Order history for the period, Active to Active orders; plain cards in all-branches view). Each has a small grey "i" with the explanation. "Settled sales" is the full bill total including VAT, and any service charge (SC) and SD the branch uses; the label names only the charges that apply. Order history accepts `from`/`to` and `delivered=1` filters for this.

## Dark and light mode for staff screens (v0.12.49)
- **Personal choice.** Each staff member picks Light (default) or Dark. It is saved on their own account (`staff.theme`), follows them to any device, and never changes another member's or the restaurant's screen. There is no Auto setting (owner decision). Central administrator screens and customer pages stay light.
- **Where.** A round sun or moon icon button in the header (one press, one server round trip, then back to the same page) and a two-icon switch under Appearance on **My settings** (the old "My password" page, which also keeps Change password). No script, no browser storage.
- **How the colours are made.** `public/css/dark.css` is generated by `php bin/make-dark.php` from the light stylesheets (app.css and public/css/*.css except the customer, landing, install, guest and printed slip files). Each colour rule is repeated under `html[data-theme="dark"]` with a dark colour. The light files, including locked screens, are never edited, so lock hashes are unchanged. A test fails when dark.css is out of date: after changing any staff stylesheet run `php bin/make-dark.php` and commit the result.
- **Printing.** Everything in dark.css is inside `@media screen`, so receipts, kitchen tickets, the ID card and printed reports stay as they were.
- Not covered by the generator: colours set by script (the sales chart grid and tooltip) and picture downloads, which stay light.

## Cash advances and supplier payments appear in Cash check (v0.12.50)
- Bug: a salary advance given in cash (and a cash payment against an older supplier receipt) was recorded as an expense but never as drawer money, so the Cash check "Expenses Paid Today (cash)" list and the expected cash missed it. Cash payments added to an existing expense now leave the drawer like any other cash expense, and the expense remembers its payment method. Advances given before this fix are not corrected automatically.

## Supply Chain Manager, chef ordering, supplier by date (spec agreed, not built yet)
Owner answers (2026-12): 
- **Role.** `procurement` role is shown as **Supply Chain Manager**. The owner can do everything that role does. The Supply Chain Manager's decision is final: no separate manager approval step for POs or the daily draft.
- **Supplier by date.** Each ingredient has a main supplier plus date-of-month ranges that name another supplier (example: days 1-25 supplier A, the rest supplier B). The supplier for a suggestion is chosen by the **date the goods are needed**. Rules can be set for the whole restaurant or per branch; a branch rule wins. Before a PO is issued the Supply Chain Manager can change the supplier of any line (price and lead time follow; a reason is audited).
- **Chef ordering.** A store-style page: product cards, search, category, live stock, no prices. "You are ordering for <date>" with a date picker, default tomorrow, today or any future date allowed. Units are fixed per ingredient; unusual needs go in a remarks field. A chef may change the order after submitting; the Supply Chain Manager is notified of every change. Once a line is in a PO it is locked.
- **Supply Chain window.** Chef demand, forecast and live stock side by side; a PO draft can be made from chef demand, from the forecast, or both, split by supplier. After a day closes, a draft order for the next day is prepared from recipe usage.
- **PO file.** PDF or PNG made by the system, with or without prices (chosen when generating). It is shared by hand; the system sends nothing.
- Still open: nothing blocking; demo first.
## Brands, branches, colour theme and header (spec agreed, not built yet)
Owner answers (2026-12):
- **Brand = restaurant account.** Two different brands (Aurora, Rimjhim) are two restaurant accounts, so stock, recipes, suppliers, staff and reports stay fully separate. Branch names inside a brand stay as now.
- **Central admin creates branches** and chooses: *new brand* (creates a restaurant account and its first branch) or *branch of an existing restaurant*. For a branch of an existing restaurant the admin may pick "set up like another branch" and the available menu, branch prices, tables and printing settings are copied; staff, cash, sales, stock quantities and customers are never copied. The menu itself (categories, items) is already shared at brand level, so nothing is duplicated.
- **Brand switching.** A person who has staff records in several brands (same ID and password) gets a brand switcher in the header beside the branch switcher, without signing out. Only brands where that person really has an active record are listed, the role of the chosen brand applies, nothing carries over, central administrators are never part of it.
- **Combined report across brands: not wanted** (owner decision, too complex). Combined views stay within one brand.
- **Colour theme per brand** (not per branch). The owner picks one of about eight ready colours in Settings; each is checked for readable contrast in Light and Dark. It colours the header, active menu item, buttons and links. Printed items stay black and white.
- **Header on every staff screen:** brand logo (or initials circle), brand name large, branch name small beneath, in the brand colour.

### Built in v0.12.51: brand colour, header, brand switcher
- `restaurants.brand_color` (clay default, eight ready colours). The owner picks it on My settings; it sets `data-accent` on `<html>`, with light and dark values in `public/app.css` and `bin/make-dark.php`. Brand and branch are named in the header of every staff screen (initials circle; a logo is not shown yet).
- Brand switcher in the header: only for a person whose ID and password were verified for several brands at sign-in. The list is kept in the session, and each switch re-checks that the record is active and the business operating. Not built yet: the Central "new brand / branch of an existing restaurant" form with "set up like another branch" (next change).

### Central redesign, step 1 (built in v0.12.52 candidate)
- New menu: Overview (what needs a person, counts, recent activity), Restaurants (search by name or any sign-in email, filters All/Active/Needs approval/Trials), Inbox (approvals and demo requests), New trial, Modules, Settings. A restaurant page has tabs: Overview, Branches, People, Licences, Activity (`?tab=`). All existing actions and routes are unchanged; the forms were only regrouped.
- Restaurant staff and owner passwords: minimum 6 characters (was 15 in the owner and trial forms; the staff rule was already 6). Central administrator accounts created from the command line keep 15.
- Next: the step-by-step "Add new" (brand, branch of an existing restaurant with "set up like another branch", trial) and Starter and Full licence packs (Starter = POS, Tables, Kitchen, Sales reporting; Full = all).

### Supply chain, step 1 (built in v0.12.53 candidate): supplier by day of the month
- `supplier_ranges`: for an ingredient, days of the month (1 to 31) served by a supplier that already lists it (price and lead time come from that listing). A branch rule beats a restaurant rule, which beats the preferred supplier. Overlaps in the same scope are refused. Only the owner and the Supply Chain Manager set restaurant-wide rules; a manager or chef-side role sets branch rules only (permission `procurement.suppliers`).
- Reorder warnings and requisition approval use the supplier of the day. Page: Supply chain > Supplier days (month strip, rules, add days). Role `procurement` is shown as Supply Chain Manager everywhere.
- Still to build in this feature: chef ordering store, Supply Chain window (demand + forecast + stock), PO from demand, daily draft after closing, PO PDF/PNG with or without prices.

### Supply chain, step 2: chef ordering and the Supply desk
- Chef ordering: Supply chain > Order ingredients (permission `procurement.order`: chef, manager, Supply Chain Manager, owner). A shop-style page: search, category, live stock, no prices. "You are ordering for" a date; default tomorrow; today and up to 60 days ahead allowed. One line per ingredient and date, one fixed unit per ingredient (kg, l or pieces), a remarks box. Chefs can change or remove a line until it is in a purchase order; then it is locked and the Supply Chain Manager changes it.
- Every new, changed or removed line is written to `chef_demand_log`; the Supply desk "Today" tab shows them until marked as read. States: Submitted, Seen (the manager opened Chef demand), In a purchase order, Ordered from supplier, Received.
- Supply desk (permission `procurement.request`): Today, Chef demand (chef ask + stock + forecast suggestion + supplier of that day), Draft orders, with links to Forecast and Supplier days. Draft orders can come from chef demand, the forecast or both (the larger). One draft per supplier of that day; running again adds to the same draft instead of duplicating. A cancelled order frees its chef lines.
- Change supplier on a draft line: only a supplier that lists the ingredient; price follows; a reason is required and audited. The Supply Chain Manager now holds `procurement.place` (place and cancel orders): their decision is final, no extra approval.
- Ingredients have an optional category used for the store filter.
- Still to build: day-close draft ("tomorrow's order" prepared from recipe usage), PO PDF/PNG with or without prices.
