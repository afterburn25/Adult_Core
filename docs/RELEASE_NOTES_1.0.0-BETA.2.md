# Adult Core 1.0.0-beta.2 staging notes

This is the second private, installable staging beta for commercial acceptance. It is not a public stable release, does not close any commercial gate, and does not authorize production deployment, live payments, adult-content publication or live provider operations. The signed `1.0.0-beta.1` release remains preserved byte-for-byte as the predecessor and must not be overwritten.

## Changes since beta.1

- Added private preview of compatible installed publisher-signed CSS themes without activation or registry mutation.
- Added configurable PHP-mail/authenticated-SMTP delivery, credential-redacted administrator diagnostics and real loopback SMTP acceptance for member confirmation and recovery.
- Added Pro creator-video worker heartbeat, diagnostics, cooldown-bound warning/recovery email delivery and controlled first-install/verification/drained-update systemd tooling.
- Added authenticated S3-compatible one-byte connectivity diagnostics and fail-closed retirement of unused local storage profiles without deleting remote objects.
- Added owner/admin/moderator self-service password rotation with matching confirmation, private audit and database-backed invalidation of current, idle and pending-MFA privileged sessions.
- Added MFA-bound privileged forgotten-password recovery: a fixed-origin 30-minute email token and pre-enrolled authenticator or unused recovery code are both required; success atomically consumes the factor, rotates the password, clears the token, audits the action and revokes all privileged sessions. Email alone is never sufficient.
- Added redacted owner-only readiness checks and exact server setup guidance for the independent verification, private-image scanner and creator-video scanner bridges; a local pass never represents provider acceptance.
- Added a default-off canonical billing adapter ingress for atomic purchase/subscription registration and verified payment, refund, chargeback and cancellation projections. No processor checkout or merchant credentials are bundled.
- Added default-off encrypted S3-compatible backup transfer/retrieval with conditional locking, multipart upload and mandatory complete-object re-verification before rotation, plus a read-only scheduled newest-backup freshness monitor and installation-authenticated redacted Site Health receipt. Disposable MinIO evidence is not provider, scheduler/alert or recovery acceptance.
- Retained the universal Lite/Pro installer, all six one-time/monthly/annual software-license contracts, exact runtime-only upgrade subset and signed release-set custody.

## Staging boundaries

- All ten commercial gates remain open. Synthetic CI, loopback services and disposable databases are implementation evidence, not independent acceptance.
- No owner-selected SMTP, storage, scanning, age/identity or payment provider has been approved or contacted by release assembly. Privileged recovery delivery is therefore package/loopback acceptance, not real inbox acceptance.
- Pro worker tooling has not been installed or exercised on an owner-approved VPS. Lite has not been accepted on an owner-approved cPanel host.
- Browser acceptance does not replace required Safari/mobile/accessibility review, real-host load/recovery drills or independent security/privacy/legal review.
- The runtime upgrade is signed reviewable material, not permission to update production. Use a clone, exact beta.1 predecessor artifacts, verified backups, maintenance and rollback procedures.

## Package set

- `adult-core-1.0.0-beta.2.zip` — universal full installation/source package.
- `adult-core-1.0.0-beta.2-upgrade.zip` — authenticated runtime-only subset.
- One SHA-256 sidecar, signed JSON manifest and detached signature for each ZIP.
- Staging public key, raw ten-open-gate matrix, signed release-set manifest/signature and operator documentation.

Record the exact commit, hashes, signer fingerprint, automated results and unresolved external dependencies with the private owner download. Do not rename these artifacts or describe them as stable `1.0.0`.
