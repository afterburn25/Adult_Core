## Exact six-theme installed evidence — 2026-12-06

`python3 tests/exact_theme_evidence_tests.py` validates the deterministic
six-theme/216-capture manifest topology and artifact exclusions without a
database. The parallel `exact_theme_installed_evidence` Actions job then builds
each unchanged v1.6.0 source pack with a job-local ephemeral key, installs it
through authenticated HTTP, verifies persistence and signed generation
identity, activates it and captures nine public/core states plus Design Studio
at three viewports. It also uploads, publishes, removes and replaces an exact
non-explicit transparent fixture for every installed theme at desktop and
mobile sizes. See `docs/EXACT_THEME_INSTALLED_EVIDENCE.md` for the exact
artifact contract and non-authority boundaries.

---

## Cajun Web Pro staging diagnostic (0.8.10)

Run `php tests/cwp_staging_audit_tests.php` for 44+ offline key-file/endpoint policy and negative-control tests. The real `scripts/audit-cwp-staging.php` is opt-in and never called by CI with a customer key; it is not a merchant sandbox test. See `docs/CWP_STAGING_PREFLIGHT.md`.

## Backup-and-restore security and real MySQL fixture — 0.8.8-backup-dev

Run `php tests/backup_tests.php` for wrong-key/truncation/tamper/replay/path checks and `php tests/mysql_backup_restore.php` with the **same disposable-only MySQL environment** required by `tests/mysql_install.php` for DDL/rows/files round-trip. The test uses an explicit synthetic license and removes only disposable tables and fixture directories. Do not use customer data. Independent real Lite shared-host and Pro VPS recovery drills still required.


---

## Pro worker email alerts

Run `php tests/creator_video_worker_diagnostics_tests.php` for the local telemetry/route contract. `python3 tests/pro_worker_alert_integration.py` requires the explicitly confirmed disposable MySQL/MariaDB environment variables; it installs a Pro fixture, uses a real authenticated loopback SMTP server, persists warning state, verifies cooldown suppression and browser/JSON redaction, then sends and persists recovery. It never contacts a provider or proves inbox/VPS acceptance.

---

## Administrator MFA (0.8.7-mfa-dev)

Run `php tests/mfa_tests.php` for TOTP test vectors, clock windows and session controls. Disposable MySQL integration tests in `php tests/mysql_install.php` validate persisted encrypted MFA, replay, recovery and removal detection. Real PHP HTTP integration in `python3 tests/mysql_http_auth.py` exercises enrollment, passwords, challenge, CSRF, backup codes, replay and disabling. Both integration suites *refuse* any database without `AC_TEST_DB_CONFIRM=YES_THIS_IS_A_DISPOSABLE_DATABASE` and environment-provided credentials. No live licensing endpoint or merchant gateway is used.

## 0.8.2-dev additional checks

```sh
php tests/verification_tests.php
php tests/release_security_tests.php
```

These run without MySQL. With an explicitly disposable MySQL database, rerun `tests/mysql_install.php` and `tests/mysql_http_auth.py` to check event idempotence, revocation, incomplete performer coverage and roster creation. Real provider, cPanel, VPS and backup-restore tests are still missing.

# Adult Core tests

## Preserved beta.7 to beta.11 installed upgrade

The owner-gated manual workflow `.github/workflows/beta11-installed-upgrade-acceptance.yml` downloads the existing private draft assets by immutable numeric ID, verifies both signed release sets before executing package code, installs beta.7 into disposable MySQL, applies its authenticated HTTP setup, consumes the exact signed beta.11 runtime-upgrade bytes, and rechecks persistence and authorization over HTTP and Chromium. See `docs/BETA11_INSTALLED_UPGRADE_ACCEPTANCE.md`. This is not cPanel/VPS acceptance or production update/rollback readiness.

## Preserved beta.11 to beta.12 installed upgrade

The separate owner-gated manual workflow `.github/workflows/beta12-installed-upgrade-acceptance.yml` pins all 32 unpublished beta.11/beta.12 draft assets by release ID, asset ID, size and SHA-256 digest. It verifies both signed release sets before package code runs, installs beta.11 into disposable MySQL, proves the exact beta.12 source cutover leaves database/private state unchanged, then applies beta.12 additive migrations through the real authenticated setup route. A private in-memory-key fixture signs the exact shipped Midnight source pack, installs it through `PackageStore`, and verifies the creator-image Studio over HTTP plus the upgraded dashboard in Chromium; neither the private key nor package is uploaded. See `docs/BETA12_INSTALLED_UPGRADE_ACCEPTANCE.md`. It remains synthetic hosted CI, not cPanel/VPS, production publisher or production rollback acceptance.

From the repository root using PHP 8.3+:

```sh
php tests/run.php
php tests/package_tests.php
python3 tests/http_smoke.py
find src install public tests -type f -name '*.php' -exec php -l {} \;
```

These run against temporary fixtures and do not require MySQL. The smoke test starts PHP's local development server against a temporary repository **copy**, exercises the install/cleanup gate, anonymous admin redirects, CSRF protection and failure-closed behavior, then removes the copy.

`php tests/commercial_acceptance_tests.php` requires Linux/POSIX permission
semantics, OpenSSL and ZipArchive. It builds and signs the repository source
and upgrade artifacts, derives their commercial identity, verifies all ten
test-only receipt trees, exercises the combined final-candidate verifier, and
rejects altered evidence plus a validly signed ten-open matrix. Its deliberately
synthetic fixture proves verifier behavior only and is never commercial
acceptance evidence.

## Real database integration (opt-in ONLY)

Requires PDO MySQL, a running MySQL/MariaDB server and an **empty disposable database** belonging to you. The tests create/drop `ac_` tables and must never run against an existing installation, customer database or shared environment. To opt in:

```sh
export AC_TEST_DB_CONFIRM=YES_THIS_IS_A_DISPOSABLE_DATABASE
export AC_TEST_DB_HOST=127.0.0.1
export AC_TEST_DB_PORT=3306
export AC_TEST_DB_NAME=adultcore_disposable_test
export AC_TEST_DB_USER=dedicated_test_user
export AC_TEST_DB_PASSWORD='test-only-password'
php tests/mysql_install.php
python3 tests/mysql_http_auth.py
```

The first test covers installation schema, first admin hash, edition persistence, signed state, installer deletion, credential verification, immediate role revocation and the synthetic signed migration journal. That fixture proves database forward verification, one-operation baseline-stage source activation to the exact candidate, exact source inverse before database rollback, and a separate successful-candidate path that persists finalization intent, retires both journals in order, retains a completion handoff, simulates loss after maintenance-marker removal and resumes exit on both MySQL and MariaDB CI. It does not prove external writer/worker shutdown, storage power-loss behavior or real-host cutover. The second performs a real HTTP login/logout session using a temporary source copy, a disposable MySQL database, and the PHP built-in server. It covers incorrect credentials, successful login, protected admin views, logout CSRF and HTML-escaped site names.

GitHub Actions configures a disposable MySQL service and runs both checks when code is published. This local development container **does not include `pdo_mysql` or MySQL**; passing the unit/smoke tests does not mean real installation or login works on cPanel. Test HTTPS, rewrites, filesystem permissions, cookie settings and failure recovery on real supported hosting before release.

## Data-only extension lifecycle tests

`php tests/package_tests.php` uses a disposable private key and PHP Phar-created ZIPs to cover signature and file-hash validation, malicious archive fields, mismatched editions, dependency activation/disable, corrupted installed files, theme selection and publisher key removal. No MySQL is needed. `docs/PACKAGES.md` explains the offline signing workflow. Authenticated HTTP upload on real MySQL and cPanel is not verified yet.

## Authenticated upgrade distribution

`php tests/upgrade_distribution_tests.php` requires Linux/POSIX filesystem semantics, OpenSSL and ext-zip. It builds and signs the real universal source ZIP with a disposable test key, derives and signs the runtime-only upgrade, then jointly verifies the checksums, distinct manifest types and exact inventory relationship. It also signs and independently verifies the deterministic top-level release-set record over both artifact quartets, required documentation and the raw gate matrix. Coverage includes non-runtime insertion, overwrite, forged checksum/signatures, source/upgrade type confusion, byte-changed matrix evidence, false readiness and altered top-level manifests. The test key and artifacts exist only in a private disposable directory. This is packaging evidence, not production key custody, live update/rollback, gate closure or host certification.

`php tests/release_distribution_tests.php` and the upgrade suite each run the applicable builder twice and require byte-identical ZIP SHA-256 values. The source test changes and restores `README.md`'s filesystem mtime between builds to prove that source timestamps are not part of artifact identity. These are same-toolchain reproducibility checks, not independent release-party custody.

The real source builder additionally requires a clean Git checkout and embeds `SOURCE_COMMIT`. Distribution tests compare it with actual `HEAD`; signed-source tests reject malformed markers and an authentically re-signed top-level commit that disagrees with the archive. The release-set test requires the authenticated commit in its receipt. These checks bind local provenance but do not prove review or trusted Git-host custody.
