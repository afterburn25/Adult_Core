# Adult Core 1.0.0-beta.6 staging notes

This private installable staging beta adds the visual add-on-management milestone on top of the builder, installer and member-account improvements. It is not a public stable release, closes no commercial gate and authorizes no production deployment, live payment, adult-content publication or live provider operation. Earlier signed staging releases remain preserved.

## Visible product increment

- Added installed, active, attention, theme and configurable summary metrics to the authenticated package manager.
- Added bounded package search, canonical type/status filters, responsive cards and visible blocker/configuration badges.
- Kept discovery read-only over the existing verified package inventory; installation, update, activation, licensing and settings mutations retain their signed POST, CSRF and recent-manager controls.
- Introduced no remote marketplace or executable-extension activation path; Lite/Pro capability and paid-license restrictions remain fail closed.
- Retained the beta.5 member dashboard, guided installer and sanitized customer ZIP inventory without workflows, development tests or repository-only metadata.

## Package set and boundaries

- `adult-core-1.0.0-beta.6.zip` — universal web installation package.
- `adult-core-1.0.0-beta.6-upgrade.zip` — authenticated runtime-only upgrade derived from that exact package.
- Signed manifests, checksums, staging public key, ten-open-gate matrix, signed release set and operator instructions.

Linux CI exercises the real installed MySQL package flow, combined search/filter states and authenticated Chromium dashboard evidence. Actual owner cPanel/VPS database persistence, external license/provider acceptance, manual accessibility/cross-browser review and independent security/legal approval remain required. All ten gates stay open.
