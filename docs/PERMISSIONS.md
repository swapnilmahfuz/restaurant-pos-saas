# Permissions

Current state (Phase 1 after the hardening pass). Counter actions are action-level permissions the owner can switch per role (table `role_permissions`, catalog `App\Domain\Pos\Permissions`). No saved choice means the default below.

Access to a branch module needs all of: operational restaurant (active, approved, not retired, not expired), active staff, active approved branch assignment, platform module enabled, restaurant grant, branch grant, and a role listed for the module.

| Module | Roles allowed |
| --- | --- |
| pos | owner, manager, cashier, waiter (counter itself: owner, manager, cashier) |
| tables, reservations | owner, manager, cashier, waiter |
| kitchen | owner, manager, chef |
| receipts, crm | owner, manager, cashier |
| reports, operations | owner, manager |
| inventory | owner, manager, chef, procurement |
| procurement | owner, manager, procurement |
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
| Edit existing products and categories, billing mode, payment methods, business-day start, permissions | yes | no | no |

The owner's choices apply to the whole restaurant and take effect on the next request (permissions are re-read inside every locked counter operation). Staff passwords: the owner resets any password in the restaurant, staff change their own, minimum 6 characters. Central administrators are a separate identity and route set.
