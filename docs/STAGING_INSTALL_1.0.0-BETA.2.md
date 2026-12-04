# Adult Core 1.0.0-beta.2 staging installation

Use only on an owner-controlled staging host with a disposable or independently backed-up database. This beta is not authorized for a production adult membership site.

## Authenticate the download

1. Obtain the full ZIP, `.sha256`, `.manifest.json`, `.manifest.sig`, release-set files and staging public key through the private owner channel.
2. Compare the public-key SHA-256 fingerprint with the separately recorded release evidence.
3. Run `scripts/verify-signed-release-set.php` from a trusted maintainer checkout, or use an independently reviewed equivalent, against the complete exact set.
4. Reject any filename, checksum, manifest, signature, source commit, version, inventory, matrix or key-fingerprint mismatch. A checksum alone is not authenticity evidence.

## Fresh staging installation

1. Extract `adult-core-1.0.0-beta.2.zip` above the public web directory. Point the host document root exclusively at `public/`.
2. Confirm `config/`, `src/`, `storage/`, `install/`, `tests/`, `scripts/` and private release material are not web-addressable.
3. Use HTTPS and a new staging MySQL 8 or MariaDB 10.11 database.
4. Open the browser installer and provide an owner-authorized staging Cajun Web Pro key for exactly one of the six Adult Core contracts. The verified key—not a browser selector or host guess—determines Lite/Pro and one-time/monthly/annual term.
5. For Pro, require the separately authenticated host capabilities. Do not force Pro or silently downgrade a Pro key.
6. Complete database/admin setup and verify the signed installed identity.
7. Physically delete the entire top-level `install/` directory. Public and administrator routes must remain blocked until deletion is confirmed.
8. Apply additive Admin Setup migrations, including `m36_staff_mfa_password_recovery_v1`, then exercise Site Health, known-password rotation and MFA-bound forgotten-password recovery with a non-production mailbox. Verify that email alone is refused, an unused enrolled MFA factor is required and every earlier privileged browser session is revoked. Also exercise backup and empty-target restore on staging; if an approved offsite provider is available, follow `docs/REMOTE_BACKUP_VAULT.md` for a full upload/retrieval/monitor/isolated-restore record and confirm Site Health shows only a current generic verification receipt.
9. On Pro staging, configure only owner-approved external storage and worker services. Keep remote profiles and alert delivery disabled until the exact credentials, provider policy and host controls are approved.

## Acceptance record

Record the exact artifact/commit, host/runtime/database versions, selected SKU, domain, activation result, email transport and privileged-recovery results, session-revocation evidence, worker/storage state, browser/accessibility observations, backup/restore evidence and every unexpected result. Never place raw license keys, recovery links, SMTP/storage credentials, member data, MFA material or private media in issue comments or logs.

Do not enable live payment credentials, customer messages, public adult content, production callbacks or production deployment during staging installation.
