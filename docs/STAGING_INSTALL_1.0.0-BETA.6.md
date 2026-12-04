# Adult Core 1.0.0-beta.6 staging installation

Use only on an owner-controlled staging host with a new or independently backed-up database. This beta is not authorized for production.

1. Authenticate the full ZIP, checksum, detached manifests/signatures, staging public key and signed release set. Reject any commit, version, inventory, hash, signature, key fingerprint or gate-matrix mismatch.
2. Extract above the public directory and point the domain document root exclusively at `public/`. Confirm private trees are not web-addressable.
3. Use HTTPS with MySQL 8 or MariaDB 10.11. Open `/install/` and walk all five guided steps.
4. Confirm a refusal preserves only non-secret identifiers and clears the license key and all passwords. Confirm the non-JavaScript form still contains every required field.
5. Submit only an owner-authorized staging license. The verified key selects Lite/Pro and term; no browser choice may override it.
6. Verify real database/admin persistence and signed installed identity, then physically delete top-level `install/` before normal routes can open.
7. Apply setup migrations and exercise Site Health, authentication, backup/empty-target restore, package manager and applicable edition features.
8. Sign in as a staging member and verify the account dashboard, library/profile/security/report actions, read-only membership history and the absence of unauthorized creator actions at 320, 390, 768 and 1280 pixel widths.
9. In the administrator package manager, verify summary counts, bounded search, type/status filters, blocker/configuration badges and the existing signed install/update/settings actions with only synthetic staging packages.

Record exact artifact/commit, host/PHP/database, license contract, browser widths, keyboard/contrast results, member/database persistence evidence and unexpected behavior. Do not log raw keys, passwords, member data or private media.
