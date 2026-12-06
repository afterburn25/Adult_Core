# Release distribution set

Adult Core is distributed as one universal Lite/Pro product. A verified Cajun Web Pro license selects the edition; there is no separate Pro code package. A complete release set has two ZIP artifacts:

- `adult-core-<version>.zip` — the universal web-install/runtime source package for a new installation. It includes both edition descriptors and operator documentation, but excludes repository workflows, development tests, agent instructions, Composer/ignore metadata and release build/signing tools.
- `adult-core-<version>-upgrade.zip` — the exact publisher-owned runtime subset of that same signed source ZIP: `VERSION`, `src/**`, `public/**`, `config/editions/**`, four fixed installed Pro worker commands, three remote-backup transfer/retrieval/monitor commands, and two systemd unit templates. It contains no browser installer, tests, general maintainer/build/signing scripts, themes, modules, or customer configuration/storage.

Each ZIP must have its own SHA-256 sidecar, detached JSON manifest, and detached RSA/SHA-256 signature. The artifact-type field is signed: a source manifest cannot authenticate an upgrade and an upgrade manifest cannot authenticate a source package. Both signatures must verify against the same independently pinned release public key, and the upgrade inventory must exactly equal the runtime subset of the source inventory. A complete review bundle also has one `adult-core-release-set-v1` JSON manifest and detached signature binding both quartets, the exact source commit, public-key fingerprint, required documentation hashes and exact raw gate report.

Both builders use lexical path order and normalize each entry to a fixed 1980-01-01 timestamp, Unix regular-file mode 0644 and stored (uncompressed) bytes. For unchanged source bytes, separate builder processes must produce byte-identical ZIPs even when filesystem mtimes differ. The corresponding `.sha256` files differ only when the requested output basenames differ. The release tests enforce source/install and upgrade reproducibility on Linux. Final candidate acceptance still requires an independently retained rebuild on the approved toolchain and comparison with the distributed hashes.

The separate Professional Theme delivery builder is maintainer-only and excluded from both customer archives. It applies the same fixed ZIP metadata to a signed data-only theme package and performs final `PackageVerifier::inspect()` before publication, but its unsigned candidate receipt and ephemeral CI signatures are not part of the Adult Core source/upgrade release set and grant no commercial authority.

The web-install builder must run from a Git checkout with an exact lowercase 40-character `HEAD` and no tracked or untracked changes. It embeds that value as `SOURCE_COMMIT`; the file is part of the hashed archive inventory and the detached signed manifest carries the same value. Joint release-set verification refuses a current artifact without this authenticated binding and reports the commit for change-control comparison. Git must be available only on the trusted release build host, not on customer hosting.

## Development assembly workflow

The following is a maintainer workflow, not owner authorization or a production deployment procedure:

```sh
php scripts/build-release.php /private/releases/adult-core-1.0.0-beta.12.zip
php scripts/sign-source-release.php \
  /private/releases/adult-core-1.0.0-beta.12.zip \
  /private/keys/release-private.pem \
  /private/releases/adult-core-1.0.0-beta.12.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12.manifest.sig

php scripts/build-upgrade-release.php \
  /private/releases/adult-core-1.0.0-beta.12.zip \
  /private/releases/adult-core-1.0.0-beta.12.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12.manifest.sig \
  /trusted/keys/release-public.pem \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip
php scripts/sign-upgrade-release.php \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip \
  /private/keys/release-private.pem \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.sig

php scripts/verify-release-set.php \
  /private/releases/adult-core-1.0.0-beta.12.zip \
  /private/releases/adult-core-1.0.0-beta.12.zip.sha256 \
  /private/releases/adult-core-1.0.0-beta.12.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12.manifest.sig \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip.sha256 \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.sig \
  /trusted/keys/release-public.pem

# Capture stdout exactly. Exit 1 is expected while any gate remains open.
php scripts/release-matrix.php --json \
  > /private/releases/adult-core-1.0.0-beta.12.release-matrix.json

php scripts/sign-release-set.php \
  /private/releases/adult-core-1.0.0-beta.12.zip \
  /private/releases/adult-core-1.0.0-beta.12.zip.sha256 \
  /private/releases/adult-core-1.0.0-beta.12.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12.manifest.sig \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip.sha256 \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.sig \
  /private/releases/adult-core-1.0.0-beta.12.release-matrix.json \
  /trusted/keys/release-public.pem \
  /private/keys/release-private.pem \
  /private/releases/adult-core-1.0.0-beta.12.release-set.json \
  /private/releases/adult-core-1.0.0-beta.12.release-set.sig

php scripts/verify-signed-release-set.php \
  /private/releases/adult-core-1.0.0-beta.12.zip \
  /private/releases/adult-core-1.0.0-beta.12.zip.sha256 \
  /private/releases/adult-core-1.0.0-beta.12.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12.manifest.sig \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.zip.sha256 \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.json \
  /private/releases/adult-core-1.0.0-beta.12-upgrade.manifest.sig \
  /private/releases/adult-core-1.0.0-beta.12.release-matrix.json \
  /trusted/keys/release-public.pem \
  /private/releases/adult-core-1.0.0-beta.12.release-set.json \
  /private/releases/adult-core-1.0.0-beta.12.release-set.sig
```

The source must be signed before the upgrade is built: the upgrade builder reads only authenticated source bytes. It creates new files only, works in a private sibling directory, re-verifies the source after construction, and publishes by exclusive same-filesystem hard links. The offline private key is never accepted inside the repository or release output.

`verify-release-set.php` emits `production_ready: false` and `owner_authorized: false` even after all artifact cryptography and checksums pass. The top-level signer validates exactly ten substantive ordered matrix rows and refuses an internally inconsistent `production_ready` claim or an accepted row that still declares external evidence outstanding. Its signed manifest reports `candidate_ready_for_owner_authorization` only when all ten statuses are accepted, the open count is zero and production readiness is true. It always writes `owner_authorized: false` and `publication_authorized: false`; those decisions require a separate explicit owner-controlled process. Cryptographic integrity cannot substitute for the ten acceptance gates, release-owner authorization, real-host acceptance, or a tested update/rollback procedure.

The private commercial-acceptance format in `COMMERCIAL_ACCEPTANCE_SET.md` binds ten policy-pinned reviewer receipts and structured evidence digests to one exact candidate identity. `derive-commercial-candidate.php` authenticates this complete release set and emits the canonical identity, eliminating manual hash transcription. After genuine receipts support a deliberately updated zero-open matrix, `verify-commercial-release-candidate.php` reauthenticates the artifacts, signed matrix and all ten receipts together and derives the candidate internally. It refuses an open or technically unready signed matrix and never grants owner, publication or production authorization. No genuine set currently exists, so the canonical matrix remains 0/10 accepted.

## Documentation inventory

The full ZIP carries the documentation needed to evaluate and operate the candidate:

- installation: `README.md`, `docs/INSTALLATION_LIFECYCLE.md`, `docs/hosting.md`
- configuration: `docs/CONFIGURATION_REFERENCE.md`
- system requirements: `docs/SYSTEM_REQUIREMENTS.md`
- Lite/Pro comparison: `docs/LITE_PRO_COMPARISON.md`
- licensing: `docs/CAJUN_WEB_PRO_LICENSING.md`, `docs/CWP_CATALOG_SETUP.md`
- administrator and member behavior: `docs/ADMIN_GUIDE.md`, `docs/MEMBER_GUIDE.md`
- beta.8–beta.11 feature boundaries: `docs/VISUAL_LAYOUT_BUILDER.md`, `docs/PROFESSIONAL_THEMES.md`, `docs/ADVANCED_CONTENT_MANAGEMENT.md`
- backup, restore, update and incident response: `docs/BACKUP_OPERATIONS.md`, `docs/PORTABLE_BACKUP_RECOVERY.md`, `docs/PARTIAL_DDL_RECOVERY.md`, `docs/INCIDENT_RESPONSE.md`
- release assembly, authenticity and testing: `docs/RELEASE_DISTRIBUTION.md`, `docs/SIGNED_SOURCE_RELEASES.md`, `docs/TESTING.md`
- candidate status and changes: `docs/RELEASE_NOTES_1.0_RC.md`, `docs/RELEASE_NOTES_1.0.0-BETA.12.md`, `docs/CHANGELOG.md`, `docs/RELEASE_GATES.md`
- beta staging procedures: `docs/STAGING_INSTALL_1.0.0-BETA.12.md`, `docs/STAGING_UPGRADE_1.0.0-BETA.12.md`
- detailed acceptance requirements and signed receipt format: `docs/WORKSTREAM_ACCEPTANCE.md`, `docs/COMMERCIAL_ACCEPTANCE_SET.md`

The files describe current implementation and explicit limitations. Their presence is not evidence that an independent reviewer, host, provider, merchant, or release owner accepted them.
