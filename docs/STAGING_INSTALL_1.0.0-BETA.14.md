# Adult Core 1.0.0-beta.14 staging installation

Use only on an owner-controlled staging host with a new or independently backed-up database. This beta is not authorized for production.

1. Authenticate the full ZIP, checksum, detached manifests/signatures, staging public key and signed release set. Reject any commit, version, inventory, hash, signature, key fingerprint or gate-matrix mismatch.
2. Extract above the public directory and point the domain document root exclusively at `public/`. Confirm private trees are not web-addressable.
3. Use HTTPS with MySQL 8 or MariaDB 10.11. Open `/install/` and complete all guided installer steps through the browser; no development tool or source edit may be required.
4. Submit only an owner-authorized staging license. The verified grant selects Lite or Pro and the licensed term. The browser cannot override the grant. Cover the six one-time, monthly and annual Lite and Pro products in issuer staging. Run the staging HTTPS audit before and after installation.
5. Verify database/admin persistence and the signed installed identity, then physically delete top-level `install/` before normal routes can open.
6. Apply setup migrations through m47 and exercise Site Health, authentication, backup/empty-target restore and applicable edition restrictions.
7. Open the Professional Theme marketplace. Confirm all six installed source identities are distinct, previews can show the signed environment with and without demo cutouts, and no preview action installs, activates or publishes a theme.
8. In the Theme Design Studio, upload a non-explicit rights-cleared transparent PNG or WebP, assign it to a declared creator slot, position/style it independently at desktop/tablet/mobile, save a private draft, reload it, publish deliberately and remove it. Confirm the people-free background and independent overlays never change.
9. Exercise Home, Galleries, Videos, About, Updates, Membership, Contact, Legal/Safety, Sign In and Member Dashboard presentation for each theme. Verify private media, demo cutouts, remote URLs, fabricated prices/benefits and credential values never leak.
10. Publish and remove bounded Global Navigation, Gallery/Video catalog, Updates teaser and membership-name snapshots. Confirm draft changes do not affect public output and every public mutation uses the owning editor's confirmation and revision checks.
11. Verify existing membership, moderation, consent, content, billing and media authorization behavior remains unchanged. Theme presentation must not create checkout, payment, entitlement or publication authority.
12. For Pro staging only, use supervised workers and actual FFmpeg according to the Pro operations guide; for Lite, confirm the installed application requires no persistent process or root access.

Record the exact artifact and source commit, host/PHP/database, license contract, browser widths, keyboard/contrast results, database persistence evidence and unexpected behavior. Do not log raw keys, passwords, member data, evidence or private media. Hosted CI does not replace owner cPanel/VPS, provider, accessibility, artwork-rights or independent security acceptance.
