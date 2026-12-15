# Café Rimjhim POS: operations inventory (for the owner to choose from)

Source: the owner's own Café Rimjhim POS (`docs/` and `public/` of the zip shared on 2026-12-15). Only operations that belong in this SaaS are listed. The public site, Digital Library, GPS gate, website content and the offline engine (service worker, IndexedDB, sync) are outside the product and are not listed.

The Status column is a first reading of both systems, not a full audit; each line is re-checked before it is built.

Legend: **have** = already in this SaaS in some form; **new** = not in this SaaS; **differs** = both exist but behave differently. The owner marks each line Add / Keep / Skip. Nothing below is built until marked.

## Sale
| # | Rimjhim operation | Status here |
|---|---|---|
| S1 | Pay opens a modal; Cash / bKash / Nagad / Card / Other; quick-cash notes; exact payment when received is blank; change shown | have |
| S2 | Confirm and Print is the only confirmation (no tick box) | done in this change |
| S3 | After payment: money receipt then kitchen token print one after the other, each with its own print step and retry | done in this change |
| S4 | Required manual wooden token, one active order per token; Additional Order tick to reuse | have |
| S5 | Six-digit random order number, never sequential, searchable | differs (daily number #1, #2 ...) |
| S6 | Dine In / Takeaway; per-item kitchen note; general order note | have (plus Delivery and Table) |
| S7 | Percentage or flat discount applied across lines before VAT | have |
| S8 | Reprint of either slip from history, marked DUPLICATE | differs (reprint exists, no DUPLICATE mark) |
| S9 | Slip reads "Not printed - Retry" when a print fails; never creates a second sale | new |

## Kitchen and active orders
| # | Operation | Status here |
|---|---|---|
| K1 | Cards with large token, order number, type, items, notes, age | have |
| K2 | Only two buttons: Food ready, Delivered; no Start preparing | done in this change |
| K3 | Delivered releases the token automatically | done in this change |
| K4 | 30-minute overdue highlight and banner until Ready | done in this change |
| K5 | Per-line delivery with Pending / Partial status | have (Ready to serve page) |
| K6 | KOT without prices, big token, TAKEAWAY marked, 58/80 mm compact | have |

## History, void and refund
| # | Operation | Status here |
|---|---|---|
| H1 | Search by order number, or by token plus date | done in this change |
| H2 | Void needs a separate void password; voided sales excluded from net sales but shown as a separate figure | password done in this change (cancel, void and refund); the separate voided figure is not built |
| H3 | Owner sees any date range; staff see today only | have (role-based) |

## Reports and cash
| # | Operation | Status here |
|---|---|---|
| R1 | Dashboard KPIs: sales, orders, active, delivered; payment-method split; recent orders | have |
| R2 | Item-wise sales, date-wise, payment-method, VAT and discount totals | have |
| R3 | Cash checking: starting cash, net sales, paid expenses, bank / bKash / other / savings, note-by-note drawer count, expected vs actual, Matched / Within tolerance / Mismatch | have (compare wording and tolerance) |
| R4 | Cash report as a downloadable image | new |

## Expenses
| # | Operation | Status here |
|---|---|---|
| E1 | Name, amount, paid / unpaid; cumulative payments; Mark Paid | have |
| E2 | Owner-only delete that keeps an audit page of deleted expenses | have (check the audit page) |

## Menu and settings
| # | Operation | Status here |
|---|---|---|
| M1 | Item photo, category, price, VAT %, inclusive / exclusive, availability | have |
| M2 | Staff may toggle availability but not price or VAT | have (permissions) |
| M3 | Receipt header, footer, logo toggle, 58 / 80 mm, sample print, Test Print for money receipt and KOT | differs (no Test Print button) |

## People and sign-in
| # | Operation | Status here |
|---|---|---|
| U1 | Profile chooser sign-in | done (v0.12.10) |
| U2 | Several owners; last active owner cannot be disabled | have |
| U3 | Owner resets a staff password | have |
