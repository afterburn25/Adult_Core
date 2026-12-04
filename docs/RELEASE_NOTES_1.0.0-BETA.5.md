# Adult Core 1.0.0-beta.5 staging notes

This private installable staging beta adds the member account-usability milestone on top of the guided web installer. It is not a public stable release, closes no commercial gate and authorizes no production deployment, live payment, adult-content publication or live provider operation. Earlier signed staging releases remain preserved.

## Visible product increment

- Replaced the flat authenticated member home with a responsive task-oriented account dashboard.
- Separated local account, email and profile state from membership/payment history and from age, identity, consent, moderation and content entitlement.
- Added guarded library, profile, security and reporting actions; creator access is shown only when the existing local authorization already grants it.
- Preserved member sessions, CSRF, recovery, privacy and every independent library/media authorization boundary.
- Retained the beta.4 five-step browser installer and sanitized customer ZIP inventory without workflows, development tests or repository-only metadata.

## Package set and boundaries

- `adult-core-1.0.0-beta.5.zip` — universal web installation package.
- `adult-core-1.0.0-beta.5-upgrade.zip` — authenticated runtime-only upgrade derived from that exact package.
- Signed manifests, checksums, staging public key, ten-open-gate matrix, signed release set and operator instructions.

Linux CI exercises the real installed MySQL HTTP/member flow, checks four responsive widths in authenticated Chromium and captures private member-dashboard evidence. Actual owner cPanel/VPS database persistence, external license/provider acceptance, manual accessibility/cross-browser review and independent security/legal approval remain required. All ten gates stay open.
