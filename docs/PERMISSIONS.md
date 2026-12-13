# Permissions

Current state (Phase 1). Action-level permissions are not built yet (finding A1).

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

Counter actions: owners and managers may cancel, void, refund, apply discount/charges, and manage the menu (only owners edit existing products, set billing mode and payment methods). Cashiers may create orders and record payment, with no discount or charges. Central administrators are a separate identity and route set.
