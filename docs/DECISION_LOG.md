# Decision log

Owner decisions and deferred issues. Add a numbered row for every business decision. Unclear rules are asked, never invented.

| # | Date | Decision | Notes |
| --- | --- | --- | --- |
| D1 | 2026-12-13 | Target hosting is Hostnin Web Hosting Starter: own panel (not cPanel), LiteSpeed, PHP 8.3, MariaDB 10.11, no SSH/Composer/Node/Redis/workers, one cron per minute, outgoing HTTPS allowed. | Source: Owner, from Hostnin support. Hosting is not yet purchased or configured. |
| D2 | 2026-12-13 | Code reaches the host as a release zip (vendor included) plus a web installer (`install.php`) with an install key. Updates: upload zip, enter key, Update. Same approach as Khulna Turf. | Reference: `swapnilmahfuz/khulna-turf-demo`, `production/`. Design and safety fixes are still to be agreed. |
| D3 | 2026-12-13 | PHP floor lowered to ^8.3 (Symfony 7.4 LTS). | Done in this branch. See `DEPLOYMENT_GUIDE.md`. |
| D4 | 2026-12-13 | The client never edits server files. Configurable items (mail, SMS, payment keys) go in a Settings page, secrets encrypted and never shown again. `.env` is written once by the installer. | |
| D5 | 2026-12-13 | Café Rimjhim is a separate, finished product (plain PHP, SQLite). It is a feature reference only. This SaaS is built first; Rimjhim-style ERP features are added to it afterwards. | Do not copy its stack or its offline POS. This SaaS stays Laravel and online-only. |
| D6 | 2026-12-13 | Rimjhim features to bring into the SaaS ERP (phases 7 and 8): Chef and Supply Chain Manager roles; chefs request, Supply Chain adds suppliers and ingredients; chef-finalized recipes; calculated stock from sales times recipe at day close, optional chef count and variance; 30-day forecast with Khulna weather; system and chef daily orders, Supply Chain finalizes and prints vendor reports; stock rises only on "Inhoused"; daily cron plus "Run now". | Details are reference only until each phase is authorized. |

## Open questions (carried from the Rimjhim reference, still to ask for the SaaS)

- Is a menu item made in one specific kitchen, or can several kitchens make it?
- Are there batch prep items (sauce, gravy, dough) that need sub-recipes?
- Which business day do sales after the day-close time (9:30 pm in Rimjhim) belong to? Is the close time per branch?
- Unit conversion (stock in kg, recipe in grams).
- Link sales to recipes by menu item ID, not by name (the SaaS already stores product IDs).
- Plus the unresolved items listed in the handover (tax, rounding, split tender, refunds, inventory trigger, payroll rules, demo retention, pricing, providers).
