# Restaurant POS SaaS V2

Use the existing checkout. The cloud task workspace is isolated. Create a worktree only when requested.

Read `docs/finalized-v2.md` for product scope and `docs/phase-0-5-technical-spec.md` for commercial authorization and schema invariants. Follow the development commands in `README.md`. Use the locked Composer dependencies, `composer test`, and `vendor/bin/pint --test` before committing.

- Use Laravel controllers, Eloquent, Blade, and relational migrations. Keep secrets, local databases, logs, and vendor dependencies out of Git.
- Staff sign in on the staff host with one ID (their staff email) and a password; the restaurant comes from the verified staff record, and a person with the same ID and password in several businesses chooses one after sign-in. Keep central administrator identities and routes behind the separate central guard.
- Derive restaurant scope from authenticated staff. Resolve any staff-facing branch through the active assignments of that member. Scope central child lookups to the restaurant in the route.
- Use composite foreign keys for relationships that must share restaurant ownership. Use transactions for changes spanning multiple records. Add isolation and revocation tests when changing authorization.
- Browser operations require a live server round trip. Keep operational responses non-cacheable. Do not introduce a service worker, offline queue, browser data store, or synchronization workflow.
- Implement the phase requested. Record decisions and open product requirements in the specifications. Follow the user's direction for commits and remote repository changes.

- Apply approval, account/tenant status, expiry, role, platform module, and both entitlement gates before branch module operations. Keep demo and trial data out of production side effects and reporting.
