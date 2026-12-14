# Permissions

Current state (Phase 1 after the hardening pass). Counter actions are action-level permissions the owner can switch per role (table `role_permissions`, catalog `App\Domain\Pos\Permissions`). No saved choice means the default below.

Access to a branch module needs all of: operational restaurant (active, approved, not retired, not expired), active staff, active approved branch assignment, platform module enabled, restaurant grant, branch grant, and a role listed for the module.

| Module | Roles allowed |
| --- | --- |
| pos | owner, manager, cashier, waiter (counter itself: owner, manager, cashier) |
| tables, reservations | owner, manager, cashier, waiter |
| kitchen | owner, manager, cashier, chef |
| inventory | owner, manager, chef, procurement (chef and procurement permissions are fixed defaults for now; the owner can configure manager only) |
| receipts, crm | owner, manager, cashier |
| reports, operations | owner, manager |
| procurement | owner, manager, procurement |
| operations | owner only (not configurable) |
| payroll | owner, manager, hr (hr permissions are fixed defaults for now; the owner configures manager only) |
| payroll | owner, manager, hr |

| Action | Owner | Manager default | Cashier default |
| --- | --- | --- | --- |
| Create orders, record payment | yes | yes | yes |
| `pos.discount` give discounts (audited) | yes | on | on |
| `pos.charges` add VAT, SD, service amounts | yes | on | off |
| `pos.cancel` cancel unpaid orders | yes | on | off |
| `pos.void` void unpaid bills | yes | on | off |
| `pos.refund` record full refunds | yes | on | off |
| `pos.menu` add categories/products, branch availability and price | yes | on | off |
| `pos.settle` take payment and settle bills | yes | on | on (waiter: off) |
| `tables.manage` tables, QR codes, guest ordering on/off | yes | on | off |
| `tables.requests` verify, accept, reject guest requests | yes | on | on |
| `tables.visits` open and close tables, assign waiters | yes | on | on |
| `tables.order` take orders for a table | yes | on | on (waiter: on, own tables only) |
| `reports.view` sales dashboard, expenses list, profit and loss | yes | on | n/a (Reports module is owner and manager only) |
| `reports.expenses` record expenses | yes | on | n/a |
| `reports.cash` prepare and close the cash count | yes | on | n/a |
| `reports.export` download Excel reports | yes | on | n/a |
| `crm.capture` ask for and save a customer name and phone | yes | on | on (waiter: on, own tables) |
| `crm.view` see customers, visits and spending | yes | on | off |
| `crm.manage` correct details, change consent | yes | on | off |
| `crm.export` download the customer list | yes | off | off |
| `reservations.view` see reservations and advances | yes | on | on (waiter: on) |
| `reservations.manage` create, change, confirm, seat, cancel | yes | on | on (waiter: off) |
| `reservations.advance` take an advance payment | yes | on | on (waiter: off) |
| `reservations.refund` refund or keep an advance | yes | on | off |
| `inventory.view` see ingredients, recipes, stock, ledger | yes | on | n/a (chef: on, procurement: on) |
| `inventory.ingredients` add ingredients, change costs | yes | on | n/a (procurement: on) |
| `inventory.recipes` draft and submit recipe versions | yes | on | n/a (chef: on) |
| `inventory.approve` approve or reject recipe versions | yes | on | n/a (chef: off) |
| `inventory.receive` record stock received | yes | on | n/a (procurement: on) |
| `inventory.adjust` record waste and count corrections | yes | on | n/a (chef: on) |
| `inventory.export` download stock and recipe cost reports | yes | on | n/a |
| `procurement.view` see suppliers, forecast, requisitions, orders, transfers | yes | on | n/a (procurement: on) |
| `procurement.suppliers` manage suppliers, prices, lead times, safety buffers | yes | on | n/a (procurement: on) |
| `procurement.request` create and submit requisitions | yes | on | n/a (procurement: on) |
| `procurement.approve` approve requisitions, place and cancel orders | yes | on | n/a (procurement: off) |
| `procurement.receive` receive goods | yes | on | n/a (procurement: on) |
| `procurement.pay` record supplier payments | yes | on | n/a (procurement: off) |
| `procurement.transfer` send and receive branch transfers | yes | on | n/a (procurement: on) |
| `procurement.demand` add promotion, season and weather notes | yes | on | n/a (procurement: on) |
| `orders.deliver` mark ready items served | yes | on | on (waiter: on, own tables only) |
| Edit existing products and categories, billing mode, payment methods, business-day start, permissions | yes | no | no |

The owner's choices apply to the whole restaurant and take effect on the next request (permissions are re-read inside every locked counter operation). Waiters sign in like other staff, must be active and assigned to the branch, and see only the Tables pages (not the counter, bill history or reports). A waiter orders only for open table visits assigned to them, can claim an unassigned visit, never gives discounts or charges, and cannot settle, void or cancel unless the owner switches `pos.settle` (or the other action) on for waiters. The Tables module needs the POS module granted too. Guest QR pages have no login; they are gated by the token, the guest-ordering switch and the same platform, restaurant and branch module grants.

The Kitchen module is for owner, manager, cashier and chef. It has no per-action switches: anyone with that module role moves tickets, and the pages never show prices. A chef has no counter, bill, receipt or report access. Receipts and payment slips need the Receipts module (owner, manager, cashier).

Editing or voiding an expense, reopening a closed cash day, and viewing all branches together are owner-only and cannot be delegated.

Anonymising a customer is owner-only. Capture works for any role with `crm.capture` once the CRM module is granted to the branch (waiters included, although they hold no CRM pages). Browsing the CRM needs the CRM module role (owner, manager, cashier) and `crm.view`.

Staff passwords: the owner resets any password in the restaurant, staff change their own, minimum 6 characters. Central administrators are a separate identity and route set.

## Taxes

Tax rates and the taxes on each item are owner only. Managers can still add products but cannot change taxes. Refunds (full, by dish, or split across methods) use the existing `pos.refund` permission.

## Phase 9 permissions (payroll area)

| Permission | Owner | Manager default | HR (fixed) |
| --- | --- | --- | --- |
| `payroll.view` see employees and roster | yes | on | on |
| `payroll.salary` see salary amounts and payroll runs | yes | off | on |
| `payroll.employees` add or edit employees and holidays | yes | off | on |
| `payroll.roster` shifts and roster | yes | on | on |
| `payroll.attendance` mark and correct attendance | yes | on | on |
| `payroll.leave` record and decide leave | yes | on | on |
| `payroll.advances` give salary advances | yes | off | on |
| `payroll.run` prepare payroll previews | yes | off | on |
| `payroll.pay` pay finalised payroll | yes | off | on |
| `payroll.export` payslips and Excel exports | yes | off | on |

Only the owner sets the payroll policy, approves a payroll run, and records corrections after approval.
