# Signed runtime transition preflight (offline development tool)

This command connects the earlier private source-stage verification to a **trusted baseline of the currently installed release**. It is a read-only diagnostic. It does **not** perform an update, verify licensing, replace code, drain requests, run schema migrations, copy customer files, roll back a deployment, or authorize public launch.

## Trust requirements

Before running it, retain a separately authenticated source ZIP, detached manifest, detached signature, and pinned publisher public key for **both the installed baseline and the newer candidate**. The installed application must still match the signed baseline byte-for-byte for every selected runtime file. Local modifications or any unsigned files under `src/`, `public/`, or `config/editions/`, or changes to a baseline-owned allowlisted worker entrypoint, cause a refusal. A complete candidate must already have been copied to a separately verified, private staging directory outside all HTTP document roots.

```sh
php scripts/preflight-source-transition.php \
  /home/account/Adult_Core \
  /home/account/private-release-staging/next-release \
  /private/releases/installed.zip \
  /private/releases/installed.manifest.json \
  /private/releases/installed.manifest.sig \
  /private/releases/new-release.zip \
  /private/releases/new-release.manifest.json \
  /private/releases/new-release.manifest.sig \
  /trusted/keys/approved-source-public.pem
```

Only `VERSION`, `src/**`, `public/**`, `config/editions/**`, the four fixed installed creator-video worker commands, the three remote-backup transfer/retrieval/monitor commands, and the two systemd unit templates are included in the **proposed runtime inventory**. Other package files remain part of signed-release authentication, but are not proposed for this source transition. In particular, a removed `install/index.php` must **never** be recreated by an updater; local customer configuration (`config/license.php`, `config/database.php`, and other secrets), storage, themes, add-on modules, tests, documentation, and general maintainer/build/signing tooling are excluded. Modules and themes need their own independent signed lifecycle and migrations.

The check refuses same-version or older candidates, changes to current signed runtime files, path/symlink conflicts, unexpected unsigned runtime files (including JavaScript, nested server policy and edition declarations), and unsafe directory lifecycle custody. It reauthenticates the candidate ZIP, reruns staged-tree verification, and reports exact prospective runtime file additions/replacements/removals plus directory creations/retirements. A changed directory topology is eligible only through the fixed plan-v3 protocol described below. For customer privacy, the check does not enumerate or inspect unrelated private storage files.

The **installed baseline integrity scan** now hashes each installed runtime file through an open file handle after comparing its regular-file inode to a fresh `lstat()`. It refuses hard links even when their bytes match the signed release, bounds each read and total installed signed source bytes, and checks inode, mode, link count, size and timestamps after the read. Unlike a private staging area, ordinary installed `public/` files may legitimately be world-readable; this check does **not** demand `0600` on web assets. A point-in-time read does not stop concurrent PHP requests, deployments or database writers and does not authorize activation.

## Acceptance and limitations

```sh
php tests/signed_runtime_preflight_tests.php
php tests/private_source_stage_verifier_tests.php
php tests/release_distribution_tests.php
```

The report intentionally exposes `ready_for_activation: false`, `rollback_implemented: false`, `licensing_checked: false`, and `migration_compatibility_checked: false`. It is not an approval gate that can flip those flags. A fully supported updater still requires secure host maintenance locking, license and compatibility checks, source and database snapshots, commit/rollback coordination, safe source activation under active requests, deployment evidence and independent review. All ten production release workstreams remain open.

## Maintenance-owned installed database evidence (read-only)

A separate CLI, `scripts/check-source-maintenance-db.php`, checks the real installed MySQL/MariaDB migration ledger only while the current operator token owns an intact source HTTP maintenance marker. It holds a nonblocking exclusive **cooperating local PHP** request/receipt/worker lock for two ledger reads, rejects edition and ledger mismatches, and always reports `database_writers_quiesced: false`, `external_pro_workers_quiesced: false`, and `ready_for_activation: false`. See [SOURCE_MAINTENANCE_DATABASE_EVIDENCE.md](SOURCE_MAINTENANCE_DATABASE_EVIDENCE.md). This does not replace candidate signed-archive verification or real SQL writer shutdown.

## Optional joined installed database audit (read-only)

On an **already installed, signed** Lite or Pro website, append
`--verify-installed-db` to the same command. This opens the installed site's
private MySQL/MariaDB configuration only after validating its signed
installation gate, then runs `InstalledMigrationLedger::inspect()` and
`SignedCandidateDbContract::inspectInstalled()` after signed source integrity
checks. No credentials or private migration rows are printed.

```sh
php scripts/preflight-source-transition.php \
  /home/account/Adult_Core \
  /home/account/private-release-staging/next-release \
  /private/releases/installed.zip \
  /private/releases/installed.manifest.json \
  /private/releases/installed.manifest.sig \
  /private/releases/new-release.zip \
  /private/releases/new-release.manifest.json \
  /private/releases/new-release.manifest.sig \
  /trusted/keys/approved-source-public.pem \
  --verify-installed-db
```

Without the explicit flag, the preflight remains offline and reports
`installed_database_migrations_checked: false`. With it, the report verifies
the signed installed Lite/Pro identity matches the database edition and that
every declared baseline migration exists in the **actual** installed migration
ledger. It includes a redacted ledger SHA-256 and edition, or refuses a damaged,
mismatched or incomplete installation. The disposable MySQL/MariaDB fixture
tests this joined check and its CLI, including mismatched edition denial.

**The live database can change immediately after this SELECT-only audit.**
The flag does not hold a persistent database read transaction, drain database
writers, execute candidate migrations, prove schema compatibility, coordinate
external Pro jobs, activate a release or implement rollback. Both modes keep
`migration_compatibility_checked: false`, `database_writers_quiesced: false`,
`ready_for_activation: false`, and `rollback_implemented: false`.
All ten release workstreams remain open.

## Integrated signed database declaration review

The standard `SourceUpdatePreflight::inspect()` / `scripts/preflight-source-transition.php` output now always includes `SignedCandidateDbContract::compare()`. It authenticates the source-bundled database policy in both independent signed ZIPs and fails closed if either declaration is missing, invalid, changed outside its detached signature, or rewrites declared migration history. This prevents a source-only operator from accidentally omitting the separate migration declaration review.

The read-only JSON now exposes `signed_database_contract_checked`, `declared_database_contract_changed`, `new_declared_migration_ids`, `database_sensitive_source_changes` and `manual_database_review_required`. If *any* application PHP file changes, the reviewer requires manual database compatibility assessment, even when the contract itself is unchanged. The gate still returns `migration_compatibility_checked: false`, `installed_database_migrations_checked: false`, `ready_for_activation: false` and `rollback_implemented: false`. It does **not** execute SQL or prove the live SQL migration ledger is compatible. See [SIGNED_CANDIDATE_DB_CONTRACT.md](SIGNED_CANDIDATE_DB_CONTRACT.md) and [INSTALLED_MIGRATION_LEDGER.md](INSTALLED_MIGRATION_LEDGER.md).

`tests/signed_runtime_preflight_tests.php` checks the integrated fields and refuses an independently publisher-signed baseline with no database contract. Old distributions predating the contract require separately reviewed migration planning; no compatibility bypass is provided.

The immutable runtime inventory scan now rejects every extra regular file **and even an empty unsigned directory** in the selected runtime trees instead of relying on a PHP filename suffix. Permitted directory paths are derived solely from the publisher-signed installed baseline; a source directory created independently of that baseline is a preflight blocker, whether or not it contains content. It also scans the edition directory and refuses linked configuration ancestors. Customer configuration outside `config/editions/`, storage, themes and modules remain outside this scan. The diagnostic does not remove unknown files or activate an update. Operators must investigate unexpected paths and retain a trusted baseline before attempting a transition.

The signed ZIP inventory and detached manifest verifier reject file-versus-directory collisions and inconsistent capitalization of any shared path component, in either entry order. This keeps authenticated package paths unambiguous across case-sensitive and case-insensitive filesystems. A valid signature is necessary but does not excuse an unsafe path tree. Synthetic regression tests cover both independent verifiers; no deployment is performed.

Full-source and runtime-only stage verification now read bounded private regular files, hash the exact opened stream, reject hard links, and compare file identity and metadata before and after reads. Completion receipts are limited to 4096 bytes and both scans enforce aggregate source byte limits. Use independently copied private stage files rather than linked trees. The operator must still control all stage directories and prevent concurrent writes; these read-only checks do not authorize activation or prove crash-safe rollback.

## Deterministic reversible source transaction plan

The existing preflight CLI includes `transition_plan` and `transition_plan_sha256`. Plan schema v3 is derived only from the two authenticated release manifests and the verified installed baseline. It creates new directories parent-first, records file add/replace/remove operations with nullable old/new digests, retires directories child-first and commits VERSION last; every operation has an exact inverse and rollback order is explicit. Managed directories bind fixed mode 0755 because the signed archive inventory authenticates file paths/bytes rather than portable uid/gid metadata. The rollback-readiness audit reports the same digest after independently verifying the previous stage. No arbitrary user-supplied operations are accepted. The digest identifies the plan, not an independent signature or authorization. Database migrations, licensing, externally verified request/writer draining and production-safe rollback remain unfinished.

### Offline forward-and-inverse source rehearsal

An optional, **source-only, disposable** rehearsal can execute the independently signed plan on a fresh, private temporary copy. It copies the already-verified previous source stage's runtime paths, verifies the complete original inventory, applies every signed addition/replacement/removal in forward order (with VERSION last), verifies every candidate runtime hash and absence, executes the inverse operations in the signed reverse order, then independently verifies the complete restored baseline. Before reporting success it rechecks that the original installed source still matches its signed baseline. The temporary copy is securely removed after either success or failure.

```sh
php scripts/rehearse-source-transition.php \
  /home/account/Adult_Core \
  /private/staging/previous \
  /private/staging/candidate \
  /private/releases/previous.zip \
  /private/releases/previous.manifest.json \
  /private/releases/previous.sig \
  /private/releases/candidate.zip \
  /private/releases/candidate.manifest.json \
  /private/releases/candidate.sig \
  /private/keys/trusted-publisher.pem
```

The JSON report binds the exercised plan digest, the number of forward/inverse operations, the two authenticated versions, and the result of the complete candidate and restored-baseline inventory checks. This tool **never alters the installed site, either source stage, customer data, licensing state or live database**. It cannot demonstrate atomic cutover under active requests, quiesced database writers, safe migrations, crash-consistent database rollback or externally supervised Pro worker shutdown. A successful local rehearsal **does not** close a release gate or authorize production activation.

For an adversarial partial-update exercise, append `--simulate-interrupt-after=N` to that command (for example, `--simulate-interrupt-after=1`). `N` must be positive and **strictly smaller** than the number of signed forward operations, ensuring the final VERSION operation has not run. The private disposable copy is verified in its intermediate state, then only the operations actually applied are reversed in the plan's authenticated inverse order and the complete original inventory is reverified. The report explicitly sets `interruption_simulated: true`, `candidate_source_verified: false`, `interrupted_before_version_commit: true`, and `ready_for_activation: false`. This is a controlled in-process stop, **not** a test of surviving an actual process crash, power loss, database rollback or concurrent traffic. Never apply the signed plan to a live website using this CLI.

### Prepared transaction journal

Under an owned source-maintenance lease, `scripts/source-transition-journal.php prepare|inspect|cancel installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem < /private/lease-token` creates, re-verifies or cancels a private prepared receipt. It reauthenticates both releases and rollback material under the exclusive local request guard. The receipt binds the exact plan to the lease via HMAC, blocks reopening and lease release even if the ordinary marker is absent, and cannot be cancelled after baseline drift or corrupted metadata. Cancellation requires a verified unchanged baseline, not an executed rollback. No source files are written. Corrupt/incomplete receipts require manual recovery. External workers, migrations and real deployment remain out of scope.

## Read-only interrupted source transition classification (development)

The trusted offline preflight CLI accepts `--inspect-interruption` instead of `--verify-installed-db`. It authenticates both source archives and the private candidate stage, reconstructs the deterministic VERSION-last plan, and recognizes only an unchanged baseline, a strictly ordered partial prefix, or the full candidate inventory. Missing baseline files, unknown bytes, unsigned paths and out-of-order operations are refused. The inverse review order is descriptive only; the report explicitly denies journal authentication, external writer quiescence, database rollback and activation. Disposable signed integration tests exercise every prefix and negative cases. Run from a trusted separate checkout, not the interrupted site. All ten launch gates remain open.

### Owned recovery journal inspection

The journal CLI also accepts `inspect-interruption` with its existing signed baseline, candidate, stage and private lease inputs. Under the exclusive local guard, it authenticates the original prepared receipt against the observed transition plan and independently verifies the previous stage. An ordered partial state cannot cancel the journal. The inspection neither changes source nor journal, identifies who performed any writes, or authorizes rollback, migration, or activation.

### Authenticated interruption rollback rehearsal

Use the journal CLI action `rehearse-interruption` with the same signed inputs and lease. After authenticating the original receipt and observed prefix, the tool reconstructs that exact signed mixed runtime in a new private disposable directory, applies only its inverse operations, verifies the full baseline inventory, rechecks the real source and journal, and removes the temporary copy. No installed source or database writes occur. The result is rehearsal evidence, not automatic rollback or activation authorization.

### Restricted static-only finalization

The explicit `forward-static-step` and `rollback-static-step` actions mutate only signed flat CSS/image assets and VERSION under owned maintenance and an operator acknowledgment that static serving is stopped. After the exact complete VERSION-last candidate is observed, `finalize-static-transition` repeats all signed inventory, plan, stage, lease, maintenance, journal and unchanged application/database-contract checks before removing the prepared receipt. It never ends maintenance or releases the lease itself. This path refuses PHP, JavaScript, config, removed paths and schema-sensitive candidates and always reports database migration/rollback, independent serving/worker quiescence and production readiness false. See `docs/SIGNED_SOURCE_UPDATE_PREVIEW.md`.

### Managed executable file and directory lifecycle

`forward-executable-step`, `rollback-executable-step` and `finalize-executable-transition` use the same prepared receipt and signed inputs but must be invoked through the `scripts/source-transition-journal.php` copy inside the independently verified **previous** full-source stage. The journal verifies by reflection that its own class and `ExecutableSourceRollback` were loaded from that stage, so a partial install cannot replace its future recovery behavior. Each invocation reauthenticates both ZIPs/stages and the exact plan, obtains the exclusive cooperating local request guard and applies one signed file or directory operation. Replacements and additions publish flushed private same-filesystem files through atomic rename; removals first reverify stable ordinary single-link mode-0644 identity. Directory creation requires a safe real parent owned by the executing source-owner POSIX identity, publishes exact mode 0755, and verifies matching uid/gid; retirement requires the same metadata and an empty directory. VERSION is last. Process interruption is therefore recognized as the exact signed prefix, including empty created or not-yet-retired directory states, and can be reversed one operation at a time from the verified previous stage.

The executable path requires `--confirm-source-serving-stopped --confirm-manual-database-compatibility-review`, an unchanged signed database contract and no database-sensitive source paths. Unsupported directory modes/ownership, links, occupied additions, nonempty retirements, declared migrations, schema-sensitive source and unavailable native directory fsync are refused. File contents and final modes are fsynced before publication; affected directory entries are fsynced after rename/link/unlink/mkdir/rmdir and journal create/remove. The manual-review and serving-stop flags record operator acknowledgments, and accepted fsync barriers are not a witnessed power-loss recovery drill. They do not prove external static/PHP shutdown, independent filesystem/SQL writer drain, Pro-worker quiescence, power-loss recovery or schema compatibility. Finalization removes only the journal and leaves maintenance active. Every report keeps those independent facts, database migration/rollback and production readiness false.

### Signed migration implementation registry

`src/Database/release-migration-registry.json` closes the identity gap between an appended signed migration ID and the code that might eventually execute it. Entries follow contract order and bind one immutable implementation path, class, canonical-LF source SHA-256 and public-static forward method; the signed archive manifest separately authenticates exact packaged bytes. Once both releases contain registries, every historical entry must be identical. Candidate-only entries also require public-static forward verification, rollback and rollback verification methods. Review reads authenticated ZIP bytes and tokenizes PHP without loading candidate code. Missing registries for new IDs, source/hash/method mismatches, duplicate paths and historical rewrites fail closed.

The ordinary registry review does not establish that the methods are correct, idempotent, crash-safe or data preserving, and it never loads candidate PHP. A separate maintainer-only `DisposableMigrationRehearsal` binds the same signed plan and installed ledger to a confirmed name-restricted test database, stages the complete authenticated candidate source inventory, executes protocol phases in bounded child processes using only candidate dependencies, re-verifies stage custody, and requires an exact bounded schema/data/object inverse on real CI MySQL/MariaDB. The non-root Linux worker proves no-new-privileges, empty inheritable/permitted/effective/ambient capability sets, a read-only candidate stage, disabled PHP process/write/socket/FFI/URL primitives and candidate-stage-only filesystem scope before candidate code loads; bounding-set elimination remains false. It also expects the final forward child to disappear after its auto-committed method/ledger boundary and proves recovery through fresh rollback workers. The process still shares the maintainer UID and database network path, so the report explicitly leaves complete OS sandbox verification, power-loss recovery, independent writer quiescence, source activation and production readiness false.

### Durable migration intent before execution

For a migration-bearing candidate, prepare the ordinary source journal first and then use `scripts/source-migration-journal.php`. The second receipt binds that exact source-journal digest to the authenticated ordered migration protocol, baseline ledger/table inventory and selected database under the same lease/maintenance ownership plus the cooperating database mutex. It is MACed, fsynced and read back exactly; any interrupted object blocks reopen. Explicit one-operation commands persist an intent before each auto-committing worker, a committed-unverified boundary afterward and a verified index only after a fresh isolated verifier. Begin-only actions make intent a separately invocable boundary. Each child owns a distinct MySQL mutex and consumes a fixed fsynced request bound to the journal SHA and token MAC; parent-loss recovery cannot proceed while the child is connected, and afterward must authenticate/remove the orphan before verification. An intent may rerun only after the opposite verifier proves the clean starting state; a committed-unverified method is never rerun. Rollback uses the same sequence and cancellation requires exact baseline ledger/table restoration. Operator stop acknowledgments and advisory locks do not prove independent quiescence. See [MIGRATION_ACTIVATION_JOURNAL.md](MIGRATION_ACTIVATION_JOURNAL.md).

### Coordinated migration-bearing source phase

After the database receipt reaches exact `all_forward_verified`, invoke
`inspect-source`, `forward-source-one`, or `rollback-source-one` through the
baseline stage's copy of the migration-journal CLI. The coordinator verifies by
reflection that its own implementation, the source-journal implementation and
the executable source operator came from that authenticated immutable stage.
It then reauthenticates both receipts, release artifacts/stages, database and
migration prefix before applying at most one plan-v3 operation. Installed bytes
are the durable recovery cursor: each operation completes its existing fsync
barriers and the resulting signed prefix is independently recognized.

The exact candidate is reported only as activated under retained maintenance.
Neither receipt is deleted by a source-advance action and serving remains unauthorized. Rollback reverses
source to the exact baseline before any database inverse action can pass the
ordinary baseline-source check. Explicit source-serving, database-writer and
Pro-worker stop acknowledgments are mandatory for mutation, but independent
quiescence fields remain false. This is an internal coordinated state machine,
not storage power-loss, real-host cutover/reopen or Gate 9 acceptance evidence.

### Crash-resumable exact-candidate finalization

After exact candidate source and all signed database forward postconditions are
freshly verified, the baseline-stage CLI exposes three explicit finalization
boundaries. It persists a migration-journal intent, atomically publishes a
lease-MACed completion handoff, durably retires the exact source journal,
records that release, and only then retires the migration journal. The
completion receipt, source HTTP maintenance and lease remain; it blocks normal
readiness, Pro receipt admission, lease release and overlapping recovery.

Maintenance exit removes the ordinary marker before the completion receipt.
Loss between those steps leaves the completion receipt as a fail-closed recovery
authority, and only the matching lease can resume. This mechanical handoff does
not prove external source/DB/Pro/filesystem quiescence, power-loss durability,
real-host cutover or independent acceptance and grants no serving authorization.


## Joined preflight under owned maintenance

For an already signed, installed site with an active source-operation lease and source HTTP maintenance marker, append `--verify-maintenance-db /private/coordination < /private/lease-token` to the ordinary signed transition command (instead of `--verify-installed-db`). The private input contains exactly the 64 lowercase hexadecimal token characters, optionally followed by a newline. The preflight authenticates both releases, validates the candidate stage and installed runtime, and compares the installed edition, ledger and table inventory while holding the nonblocking exclusive local request guard and database provisioning mutex. Missing or wrong tokens, busy locks, and inconsistent evidence refuse the report. Both locks are released on return; maintenance remains active. This does not establish independent SQL writer or external worker shutdown, perform migrations or source changes, or authorize activation. Disposable MySQL/MariaDB tests cover successful CLI use, missing maintenance, wrong token and lock contention.
