# UI structure and lock

## Structure
- `public/app.css` — shell, forms, tables and every screen not yet locked. Type is the Café Rimjhim stack: Arial, Nirmala UI, Segoe UI at 14px.
- `public/css/pos-sale.css` — New sale: menu, one order panel, pinned Total/Pay footer.
- `public/css/pos-pay.css` — payment window (New sale) and settle form (bill page). Same look as Rimjhim `.payment-modal`.
- `public/css/pos-slips.css` — after payment: token card and the two printed slips.
- Matching views: `pos/counter`, `pos/payment-fields`, `pos/connection`. Behaviour: `public/pos.js`.
- Each screen loads only its own stylesheets with `@push('head')`. One screen = one stylesheet = one PR.

## New sale rules (locked)
- Current Order has one scrolling body; the Total, Pay and Back stay at the bottom.
- Every cart line shows its own item note. The whole-order kitchen note is an open box.
- Additional order is explained by a small (i) tip, not a paragraph. The reservation advance shows as a chip only when one is held.
- Payment window: total payable, method buttons, received amount (blank = exact), quick cash, change to return, Cancel and "Confirm & Print Receipt". Split payment sits behind one link; references appear only for non-cash.
- After payment: the money receipt prints first; when it is printed or cancelled the kitchen token prints next.

## Lock
`docs/ui-lock.json` holds a SHA-256 of each locked file and `tests/Feature/UiLockTest.php` fails if one changes.
A PR for another item must not touch them. A PR that is meant to change a locked screen runs `php bin/ui-lock.php`, commits the new hashes and says so in its description.
Next screens to lock one by one: kitchen board, order history, bill, menu management, login.

## Printed slips (locked)
Layouts follow the Cafe Rimjhim "Printed Slip Layouts" preview. Money receipt: restaurant name, branch, status line (PAID RECEIPT / PAYMENT SLIP / REFUNDED), "TOKEN" with the large token, order number, items with prices, totals, payments, footer. Kitchen token: "KITCHEN TOKEN", order number, order type, time, large token, items and notes, no prices. Files: `receipts/body`, `receipts/print`, `receipts/show`, `kitchen/ticket`, `css/pos-slips.css`.

## Order History (locked)
One row per order (Order #, Token, Date & time, Type, Payment, Total, Status, Action), search by order number or token, sort, one date filter. Details opens a window with items, totals, payment, and Receipt / Kitchen slip / Refund or Void / Open order. Files: `pos/history`, `css/history.css`.
After a sale there is no token card, print panel or "View confirmed bill" link: one line says "Order saved · Token N" while the receipt and then the kitchen token print.

## Order number
Staff see one number per order: a permanent six-digit order number (`pos_orders.order_ref`, unique per restaurant). The bill number is no longer shown on receipts, history or the bill page. Daily numbers stay in the database only.

## Dark mode
`public/css/dark.css` is generated from the staff stylesheets by `php bin/make-dark.php` and loaded only for staff who chose Dark. Editing a stylesheet means re-running it (a test checks). Locked files stay untouched by it.

## Printing must never change (standing rule)
Receipts, payment slips and kitchen tickets print on a roll about 272px wide, so any phone style (`max-width`) also matches when printing.
- Write every new responsive rule as `@media screen and (max-width: ...)`. `tests/Feature/PrintSafetyTest.php` fails otherwise.
- Anything fixed, floating or injected by script on every page (alerts, sheets, bars) must be hidden in `@media print`.
- A change to `layout.blade.php`, `app.css` or the sidebar/header is checked in print emulation on a receipt page (height of the page must not grow) before the PR is opened.
