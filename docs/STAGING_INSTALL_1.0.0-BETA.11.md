# Adult Core 1.0.0-beta.11 staging installation

Use only on an owner-controlled staging host with a new or independently backed-up database. This beta is not authorized for production.

1. Authenticate the full ZIP, checksum, detached manifests/signatures, staging public key and signed release set. Reject any commit, version, inventory, hash, signature, key fingerprint or gate-matrix mismatch.
2. Extract above the public directory and point the domain document root exclusively at `public/`. Confirm private trees are not web-addressable.
3. Use HTTPS with MySQL 8 or MariaDB 10.11. Open `/install/` and complete all guided installer steps through the browser; no development tool or source edit may be required.
4. Confirm refused input preserves only non-secret identifiers and clears the license key and all passwords. Confirm the non-JavaScript form still exposes every required field.
5. Submit only an owner-authorized staging license. The verified grant selects Lite or Pro and the licensed term; no browser choice may override it.
6. Verify database/admin persistence and the signed installed identity, then physically delete top-level `install/` before normal routes can open.
7. Apply setup migrations and exercise Site Health, authentication, backup/empty-target restore and applicable edition restrictions.
8. In Design Studio, navigate the nested layers tree, select exact canvas nodes, exercise responsive visibility and guarded duplicate/move/delete operations, and confirm changes remain private until the existing explicit publication action.
9. Open the Professional Theme marketplace and desktop/mobile previews. Confirm previews are labeled not installed/active, contain no remote-image request, and cannot activate a catalog pack without a separately verified publisher-signed package.
10. As authorized content-moderation staff, search/filter `/admin/content` at desktop and mobile widths. Confirm unauthorized staff are refused, filters persist through continuation and no private path, key, provider reference, evidence document or byte is rendered.
11. Create free, monthly, annual and fixed-duration membership-plan drafts. Confirm each draft persists in the database, its tier remains disabled, and no membership, billing, checkout or entitlement row is created.
12. For Pro staging only, use a supervised worker and actual FFmpeg according to the existing Pro operations guide; for Lite, confirm the installed application needs no persistent process or root access.

Record the exact artifact and source commit, host/PHP/database, license contract, browser widths, keyboard/contrast results, database persistence evidence and unexpected behavior. Do not log raw keys, passwords, member data, evidence or private media. Hosted CI does not replace owner cPanel/VPS or external-provider acceptance.
