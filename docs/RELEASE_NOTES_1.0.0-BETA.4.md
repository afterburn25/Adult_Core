# Adult Core 1.0.0-beta.4 staging notes

This private installable staging beta adds the guided browser-installer milestone. It is not a public stable release, closes no commercial gate and authorizes no production deployment, live payment, adult-content publication or live provider operation. Earlier signed staging releases remain preserved.

## Visible product increment

- Reorganized the universal license-selected installer into five accessible steps: License, Website, Database, Administrator and Review.
- Added contextual cPanel/MySQL/MariaDB guidance, responsive progress, password-match guidance and a complete non-JavaScript fallback.
- Failed requests repopulate only a fixed allowlist of non-secret site/database identifiers and administrator email. License and database/administrator passwords never return to HTML or browser storage.
- Final installation remains one server POST through the existing `InstallService`; the browser cannot select an edition, bypass host/license checks or mark setup complete.
- Customer installation ZIP inventory now excludes GitHub workflows, development tests, `AGENTS.md`, Composer metadata and repository ignore files.

## Package set and boundaries

- `adult-core-1.0.0-beta.4.zip` — universal web installation package.
- `adult-core-1.0.0-beta.4-upgrade.zip` — authenticated runtime-only upgrade derived from that exact package.
- Signed manifests, checksums, staging public key, ten-open-gate matrix, signed release set and operator instructions.

Linux CI exercises the real HTTP wizard at mobile width and captures private screenshot evidence. Actual owner cPanel/VPS database persistence, external license/provider acceptance, manual accessibility/cross-browser review and independent security/legal approval remain required. All ten gates stay open.
