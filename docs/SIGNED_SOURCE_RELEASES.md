# Offline signed source releases (development)

Adult_Core uses **one ZIP for Lite and Pro**, with the verified Cajun Web Pro license selecting the edition during installation. The existing build script writes a SHA-256 checksum; a checksum by itself is **not** an authenticity guarantee. The offline detached signing tools in this document add a distinct authenticity check without claiming that an automatic updater, live server acceptance, or production release is ready.

## Maintainer workflow (offline)

Keep the release-signing private key **outside** the repository, public document root, and hosting deployment. Provision and securely retain an approved RSA/EC OpenSSL signing key and distribute its *public* verification key via a separate trusted channel. Protect it against unapproved signing or replacement.

Build a source archive outside the project, sign its exact contents, then separately verify the detached signature:

```sh
php scripts/build-release.php /private/releases/adult-core.zip
php scripts/sign-source-release.php \
  /private/releases/adult-core.zip \
  /private/keys/source-signing-key.pem \
  /private/releases/adult-core.manifest.json \
  /private/releases/adult-core.manifest.sig
php scripts/verify-source-release.php \
  /private/releases/adult-core.zip \
  /private/releases/adult-core.manifest.json \
  /private/releases/adult-core.manifest.sig \
  /trusted/keys/approved-source-public.pem
```

The signer never accepts an existing manifest/signature destination and refuses keys or outputs inside the source tree. The verifier requires an **independently trusted public key** (never a key bundled in the untrusted ZIP), verifies the raw manifest's OpenSSL SHA-256 signature, then streams and hashes **every** ZIP file. It rejects changed, omitted or extra entries, version mismatches, unsafe paths, case-insensitive path collisions, secret paths, non-regular Unix entries, truncated files, and ZIPs exceeding bounded entry/size limits. It does not extract, execute, update, migrate, contact Cajun Web Pro, or grant any adult-content permission.

Real builder output also contains `SOURCE_COMMIT`. The builder resolves exact Git `HEAD`, refuses tracked or untracked changes, and places the same commit in the detached manifest. Verification rejects a malformed marker or any disagreement between the signed field and authenticated ZIP bytes. Historical source archives without this newer field remain readable for rollback compatibility, but `verify-release-set.php` requires it for a current release set.

## Authenticated upgrade artifact

After the universal source ZIP has been signed, `scripts/build-upgrade-release.php` derives a separate runtime-only ZIP from those authenticated bytes. The upgrade contains exactly `VERSION`, `src/**`, `public/**`, `config/editions/**`, the installed creator-video processor/lifecycle/alert/deployment commands, the remote-backup transfer/retrieval/monitor commands, and the two systemd unit templates; its inventory must be the exact runtime subset of the source manifest. No other `scripts/**` or `examples/**` path is accepted. Sign it with `scripts/sign-upgrade-release.php`, verify it independently with `scripts/verify-upgrade-release.php`, then use `scripts/verify-release-set.php` to check both SHA-256 sidecars, both type-bound signatures, the equal version and exact subset relationship together. See `docs/RELEASE_DISTRIBUTION.md` for the complete command sequence and documentation inventory.

After that joint check, capture the exact `scripts/release-matrix.php --json` output and use `scripts/sign-release-set.php` to authenticate the complete evidence bundle. `scripts/verify-signed-release-set.php` validates the detached top-level signature and recomputes every field from both artifact quartets, the trusted public key and raw matrix bytes. The signed record includes required documentation hashes and the authenticated source commit. Its authorization fields are deliberately fixed false; it cannot approve or publish a release.

The upgrade ZIP is a reviewable artifact, not an automatic updater or permission to overwrite a live site. Its signed type is `adult-core-upgrade-v1`; a signed `adult-core-release-v1` source manifest cannot be substituted. The unsigned joint verifier always reports production and owner authorization as false. The signed top-level record additionally reports candidate eligibility from the exact matrix, but always reports owner and publication authorization false.

If any signature or ZIP check fails, reject the download; never install by ignoring the warning or trusting only the separate SHA-256 file. Retain the detached manifest, detached signature, the independently approved public key fingerprint, and release change-control records.

## Acceptance and explicit limitations

```sh
php tests/signed_source_release_tests.php
php tests/release_distribution_tests.php
php tests/upgrade_distribution_tests.php
php tests/release_security_tests.php
```

This closes only a **development-stage offline source archive verification increment**. There is **no implemented signed atomic updater**, no automatic rollback of deployed executable files, no signer custody or release-channel policy certification, and no permission to upload signed executable add-ons. Production acceptance still requires staging cPanel/VPS deployment and restore drills, independent security/legal review, live approved adult-compliance and payment integration, and completion of all ten release workstreams. Never bundle private signing keys, license keys, customer data, config secrets or installed storage in release packages.
