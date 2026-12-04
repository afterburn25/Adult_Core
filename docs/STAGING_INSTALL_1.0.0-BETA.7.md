# Adult Core 1.0.0-beta.7 staging installation

Use only on an owner-controlled staging host with a new or independently backed-up database. This beta is not authorized for production.

1. Authenticate the full ZIP, checksum, detached manifests/signatures, staging public key and signed release set. Reject any commit, version, inventory, hash, signature, key fingerprint or gate-matrix mismatch.
2. Extract above the public directory and point the domain document root exclusively at `public/`. Confirm private trees are not web-addressable.
3. Use HTTPS with MySQL 8 or MariaDB 10.11. Open `/install/` and walk all five guided steps.
4. Confirm a refusal preserves only non-secret identifiers and clears the license key and all passwords. Confirm the non-JavaScript form still contains every required field.
5. Submit only an owner-authorized staging license. The verified key selects Lite/Pro and term; no browser choice may override it.
6. Verify real database/admin persistence and signed installed identity, then physically delete top-level `install/` before normal routes can open.
7. Apply setup migrations and exercise Site Health, authentication, backup/empty-target restore and applicable edition features.
8. Verify the administrator task groups, contextual descriptions and five-step guide reflect real local schema/MFA/homepage/tier/email state without enabling any capability.
9. In Design Studio, apply each brand recipe to private drafts, confirm stale revisions fail atomically and confirm neither theme selection nor published colors/typography changes until the existing explicit publish actions run.
10. Configure an approved synthetic signed information add-on. Confirm only declared enum choices appear, setup/configured states persist in the database and update/rollback/disable paths retain their signed-generation restrictions.
11. As a staging member, search and filter the private library at mobile and desktop widths. Confirm unavailable titles, IDs and totals never appear and every gallery/media request still reauthorizes.

Record exact artifact/commit, host/PHP/database, license contract, browser widths, keyboard/contrast results, database persistence evidence and unexpected behavior. Do not log raw keys, passwords, member data or private media.
