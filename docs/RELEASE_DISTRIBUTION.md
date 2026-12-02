# Release distribution set

Adult Core is distributed as one universal Lite/Pro product. A verified Cajun Web Pro license selects the edition; there is no separate Pro code package. A complete release set has two ZIP artifacts:

- `adult-core-<version>.zip` — the full source and browser-installer package for a new installation. It includes both edition descriptors and the operator documentation.
- `adult-core-<version>-upgrade.zip` — the exact publisher-owned runtime subset of that same signed source ZIP: `VERSION`, `src/**`, `public/**`, and `config/editions/**`. It contains no browser installer, tests, maintainer scripts, themes, modules, or customer configuration/storage.

Each ZIP must have its own SHA-256 sidecar, detached JSON manifest, and detached RSA/SHA-256 signature. The artifact-type field is signed: a source manifest cannot authenticate an upgrade and an upgrade manifest cannot authenticate a source package. Both signatures must verify against the same independently pinned release public key, and the upgrade inventory must exactly equal the runtime subset of the source inventory.

Both builders use lexical path order and normalize each entry to a fixed 1980-01-01 timestamp, Unix regular-file mode 0644 and stored (uncompressed) bytes. For unchanged source bytes, separate builder processes must produce byte-identical ZIPs even when filesystem mtimes differ. The corresponding `.sha256` files differ only when the requested output basenames differ. The release tests enforce source/install and upgrade reproducibility on Linux. Final candidate acceptance still requires an independently retained rebuild on the approved toolchain and comparison with the distributed hashes.

The full source builder must run from a Git checkout with an exact lowercase 40-character `HEAD` and no tracked or untracked changes. It embeds that value as `SOURCE_COMMIT`; the file is part of the hashed archive inventory and the detached signed manifest carries the same value. Joint release-set verification refuses a current artifact without this authenticated binding and reports the commit for change-control comparison. Git must be available only on the trusted release build host, not on customer hosting.

## Development assembly workflow

The following is a maintainer workflow, not owner authorization or a production deployment procedure:

```sh
php scripts/build-release.php /private/releases/adult-core-0.8.13-dev.zip
php scripts/sign-source-release.php \
  /private/releases/adult-core-0.8.13-dev.zip \
  /private/keys/release-private.pem \
  /private/releases/adult-core-0.8.13-dev.manifest.json \
  /private/releases/adult-core-0.8.13-dev.manifest.sig

php scripts/build-upgrade-release.php \
  /private/releases/adult-core-0.8.13-dev.zip \
  /private/releases/adult-core-0.8.13-dev.manifest.json \
  /private/releases/adult-core-0.8.13-dev.manifest.sig \
  /trusted/keys/release-public.pem \
  /private/releases/adult-core-0.8.13-dev-upgrade.zip
php scripts/sign-upgrade-release.php \
  /private/releases/adult-core-0.8.13-dev-upgrade.zip \
  /private/keys/release-private.pem \
  /private/releases/adult-core-0.8.13-dev-upgrade.manifest.json \
  /private/releases/adult-core-0.8.13-dev-upgrade.manifest.sig

php scripts/verify-release-set.php \
  /private/releases/adult-core-0.8.13-dev.zip \
  /private/releases/adult-core-0.8.13-dev.zip.sha256 \
  /private/releases/adult-core-0.8.13-dev.manifest.json \
  /private/releases/adult-core-0.8.13-dev.manifest.sig \
  /private/releases/adult-core-0.8.13-dev-upgrade.zip \
  /private/releases/adult-core-0.8.13-dev-upgrade.zip.sha256 \
  /private/releases/adult-core-0.8.13-dev-upgrade.manifest.json \
  /private/releases/adult-core-0.8.13-dev-upgrade.manifest.sig \
  /trusted/keys/release-public.pem
```

The source must be signed before the upgrade is built: the upgrade builder reads only authenticated source bytes. It creates new files only, works in a private sibling directory, re-verifies the source after construction, and publishes by exclusive same-filesystem hard links. The offline private key is never accepted inside the repository or release output.

`verify-release-set.php` emits `production_ready: false` and `owner_authorized: false` even after all cryptography and checksums pass. Cryptographic integrity cannot substitute for the ten acceptance gates, release-owner authorization, real-host acceptance, or a tested update/rollback procedure.

## Documentation inventory

The full ZIP carries the documentation needed to evaluate and operate the candidate:

- installation: `README.md`, `docs/INSTALLATION_LIFECYCLE.md`, `docs/hosting.md`
- configuration: `docs/CONFIGURATION_REFERENCE.md`
- system requirements: `docs/SYSTEM_REQUIREMENTS.md`
- Lite/Pro comparison: `docs/LITE_PRO_COMPARISON.md`
- licensing: `docs/CAJUN_WEB_PRO_LICENSING.md`, `docs/CWP_CATALOG_SETUP.md`
- administrator and member behavior: `docs/ADMIN_GUIDE.md`, `docs/MEMBER_GUIDE.md`
- backup, restore, update and incident response: `docs/BACKUP_OPERATIONS.md`, `docs/PORTABLE_BACKUP_RECOVERY.md`, `docs/PARTIAL_DDL_RECOVERY.md`, `docs/INCIDENT_RESPONSE.md`
- candidate status and changes: `docs/RELEASE_NOTES_1.0_RC.md`, `docs/CHANGELOG.md`, `docs/RELEASE_GATES.md`

The files describe current implementation and explicit limitations. Their presence is not evidence that an independent reviewer, host, provider, merchant, or release owner accepted them.
