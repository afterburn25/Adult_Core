# Adult Core 1.0.0-beta.1 staging installation

Use only on an owner-controlled staging host with a disposable or backed-up database. This beta is not authorized for a production adult membership site.

## Authenticate the download

1. Obtain the full ZIP, its `.sha256`, `.manifest.json`, `.manifest.sig`, and the staging public key through the private owner channel.
2. Compare the public-key SHA-256 fingerprint with the separately recorded release evidence.
3. Run `scripts/verify-source-release.php` from a trusted maintainer checkout, or use an independently reviewed equivalent, against the exact four files and pinned public key.
4. Reject any filename, checksum, manifest, signature, source-commit, version, inventory, or key-fingerprint mismatch. A checksum alone is not authenticity evidence.

## Install

1. Extract `adult-core-1.0.0-beta.1.zip` above the public web directory. Point the host document root exclusively at `public/`.
2. Confirm `config/`, `src/`, `storage/`, `install/`, `tests/`, and `scripts/` are not web-addressable.
3. Use HTTPS and a new staging MySQL 8 or MariaDB 10.11 database.
4. Open the browser installer and provide an owner-authorized staging Cajun Web Pro key for exactly one of the six Adult Core contracts. The verified key, never a browser selector or host guess, determines Lite/Pro and one-time/monthly/annual term.
5. For Pro, require the separately authenticated Pro capabilities and worker boundary. Never force Pro or silently downgrade a Pro key.
6. Complete database/admin setup and verify the signed installed identity.
7. Physically delete the entire top-level `install/` directory. Public and administrator routes must remain blocked until deletion is confirmed.
8. Apply additive Admin Setup migrations on the staging database, then record Site Health, license health, browser, backup and restore evidence.

## Commercial acceptance observations

Record the exact artifact/commit, host/runtime/database versions, selected SKU, domain, activation result, expiration and paid-through dates, renewal/restoration behavior, cancellation state, failure behavior, and every unexpected result. Never place raw license keys, credentials, member data, or private media in issue comments or logs.

Do not enable live payment credentials, real customer messages, public adult content, production provider callbacks, or deployment during staging installation.
