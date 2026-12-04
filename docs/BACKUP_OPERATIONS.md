## One-time owner token for backup maintenance cleanup — 2026-11-22

`BackupMaintenanceAdmission::begin()` now returns a random 64-hex **finish token**
only to the current backup process. Its private 0600 marker stores the SHA-256
of that token, the real installed-site root fingerprint and a bounded UTC
creation stamp; it never stores the original token. `scripts/backup-job.php`
retains the token only in process memory and supplies it to `finish()`.
An unrelated process, malformed token or a corrupted/replaced marker cannot
reopen HTTP merely by calling the backup cleanup API. A successful finish
deletes the marker, so the old token cannot be replayed.

After a hard crash the in-memory token is lost and the marker remains
**fail-closed**. There is deliberately no public, timer-based or automatic
override: an operator must independently investigate backup/archive integrity,
site state, active writers and workers before a separately authorized recovery.
**Never log the finish token, store it in an archive, or return it to HTTP.**

This is only local cooperating PHP request / signed-receipt coordination.
It does **not** stop external Pro workers, independently started PHP or
database writers, distributed hosts, SQL transactions or background media
processing. The explicit operator pause acknowledgments and all production
release/restore acceptance gates remain in force.

`tests/source_http_maintenance_tests.php` now verifies refused wrong and
malformed tokens, refusal of corrupted markers with the correct token,
one-use completion, and unchanged signed Pro receipt admission boundaries.

---
## Creator planning recovery coverage — 2026-11-21 (development)

The encrypted backup engine discovers all ordinary local `ac_` InnoDB tables rather than a fixed table list, including the additive `ac_creator_profiles`, `ac_creator_drafts`, `ac_creator_actions`, `ac_creator_draft_events` and member email confirmation records. The disposable MySQL recovery integration now creates an independently installed website's owner-provisioned creator, saved/archived/submitted/rejected text plans, private feedback and numeric review events. It exports an authenticated encrypted `.acfull` archive, destroys the test DB tables, restores to a fresh empty database and verifies the entire creator snapshot, email confirmation and review queue are identical to the source. No cross-site identity or SaaS data is involved.

This is a **disposable CI recovery proof only**, not a live customer's real host recovery drill. The operator must still quiesce all writers, retain the offline key separately, copy the archive offsite and verify restore on the actual target hosting environment before relying on backups.

---

# Backup operations, verification and private vault rotation — 0.8.9-backup-ops-dev

**Development safety milestone — NOT a production backup SLA or certified offsite solution.** This extends, but does not change, the original `.acfull` format or the intentionally **fresh/empty-database-only** restore procedure in [Portable Backup Recovery](PORTABLE_BACKUP_RECOVERY.md). All commands are CLI-only and valid for either edition; the installed edition and Cajun Web Pro subscriptions are **not** altered by making a backup. Real host disaster drills remain required.

## 1. Prepare two existing private directories

Prepare a staging directory and a **separate** vault directory **outside the entire Adult_Core application root**, both restricted to the backup operator (`chmod 0700`). The filesystem vault is only offsite when **you** supply an authenticated separately hosted/mounted volume or independently replicate its contents: naming a directory `offsite` does not make it remote. A real vault needs private credentials, immutability, encryption-at-rest as applicable, monitoring and an independently tested restore. Adult Core also provides the separately configured S3-compatible transfer/retrieval path in [Encrypted S3-compatible offsite backup vault](REMOTE_BACKUP_VAULT.md); it does not mount storage or select/approve a provider.

The backup key must be a separate, securely generated **64-character lowercase hex string** held offline or in a protected secret store, **not** in the code, web config, command-line arguments, logs, or crontab. Keep key recovery separate from archive recovery. Never reuse the Adult_Core application key.

## 2. Verify an existing backup (read-only)

```bash
AC_BACKUP_KEY="$OFFLINE_KEY" php scripts/verify-backup.php /private/staging/saved.acfull
```

This streams every authenticated record, verifies schema/row order, database-field encoding, private paths, per-file length/SHA-256, mandatory files, the signed installation marker, final totals, edition and source-version metadata. It prints **only counts, edition/version and an archive digest**, never recovered rows, photos, the app key, MFA seeds or license keys. It neither writes data nor restores the website. A `0` exit means the archive was verified at that moment; a nonzero exit means it cannot be trusted. It is not proof of successful restoration on the destination host.

## 3. Transfer and rotate an already completed backup

```bash
AC_BACKUP_KEY="$OFFLINE_KEY" php scripts/ship-backup.php \
  /private/staging/saved.acfull /private/mounted-vault 7
```

The sender verifies the source *before* copying, creates a randomized private staging file (`0600`), flushes and synchronizes the copied bytes, verifies every record in the destination, compares SHA-256 digests, then atomically renames to a timestamped vault archive. Only **after** success does it retain the newest 7 named archives. It never replaces an existing archive, never removes the source or unrelated files, refuses symlinked entries, refuses a destination inside the installed site, refuses a source already in the destination vault and refuses concurrent/stale vault locks. Corrupted/unreadable older archives are **preserved for operator investigation**, not silently deleted. Retention is a count of eligible verified copies, not a fixed-day or PITR policy.

The vault must have `0700` permissions. It may be a secured remote mount, but the tool cannot prove the remote host is reachable or that a provider has replicated the bytes; verify that separately. Monitor return codes, free space, skipped invalid archives and stale locks.

### Site-bound vault retention

The transfer tool now verifies an opaque, encryption-key-scoped binding to the signed installation's random application key. Retention counts only authenticated backups from the same installation as the newly transferred archive, even when several installations accidentally share an encryption key. Valid foreign-site archives, corrupted archives and archives encrypted with another key remain untouched, regardless of age. `retained` counts all matching named archives that remain; `skipped_invalid` includes preserved foreign-site or unverifiable archives. The private comparison value and application key never appear in normal reports. Filesystem retention still requires a private trusted vault and does not provide distributed locking or remote replication assurance. The S3-compatible path uses a conditional provider-side mutex and full retrieval verification, but still requires independent provider monitoring and restore acceptance.

## 4. Controlled scheduled backup job

```bash
# FIRST stop/route away all ongoing site writes, uploads, cron/queue jobs and Pro agents.
# These variables are explicit operator acknowledgments, NOT automatic detection.
export AC_BACKUP_KEY="$OFFLINE_KEY"
export AC_BACKUP_WRITES_PAUSED=YES
# On Pro only, after stopping Pro workers:
export AC_PRO_JOBS_STOPPED=YES
php scripts/backup-job.php /private/staging /private/mounted-vault 7
```

The scheduled job now reads the signed installed edition and SQL edition only after acquiring its own maintenance marker. A mismatch or missing Pro stop acknowledgment refuses export. It authenticates the completed staging archive against the installed application key and pins its verified SHA-256 through the vault copy. A valid but substituted archive is not eligible for transfer or retention.

The job requires an already valid signed installation, an **empty backup-job lock**, an out-of-root private staging/vault pair, an external-write pause acknowledgment and, on Pro, a **stopped-Pro-worker acknowledgment**. It installs a private `storage/.backup-maintenance` marker that makes **all public and admin HTTP routes return 503**, performs an encrypted backup of the current schema/rows and files, verifies the archive, ships a verified copy, rotates only old verified vault archives, and then clears only the maintenance marker and job lock that it created. During a normal caught failure, the archive may remain in staging for salvage; the job exits nonzero and releases its own marker. After a hard crash, the maintenance marker/lock can persist and **must not be removed until an operator verifies no writer/export is active and the site state is sound**.

A maintenance marker blocks *new* web requests but **cannot stop** an in-flight PHP request or Pro worker that started earlier. Therefore an uncoordinated ordinary cron run on a busy production website is unsafe and does **not** create a consistent snapshot. Arrange actual traffic draining, paused scheduled writes and Pro-worker shutdown with the hosting provider before scheduling this job. The code does not detect or pause external processes. The job keeps its staging archive rather than risking deletion before remote confirmation, so separately monitor/prune staging storage using a documented, owner-approved procedure.

Only after arranging that host-level quiescence, a hosting scheduler/cron can call the same command at a chosen time. Do not place the offline key in a world-readable script, command line, or shared hosting web directory. Treat any backup/sync failure as an actionable monitoring alert.

## Manual full-site backup uses the same maintenance boundary

`backup-site.php` now requires `AC_BACKUP_WRITES_PAUSED=YES` and, for a signed Pro installation, `AC_PRO_JOBS_STOPPED=YES`. Use a new `.acfull` destination in an owner-only directory outside the site. The command creates its own token-owned backup maintenance marker, verifies the installed edition against the database, creates and authenticates the encrypted archive against the original site key, compares all export totals, and only then clears its own marker and reports the authenticated hash. It refuses an existing destination or active local shared guard. A caught failure clears only its own intact marker; a hard crash or damaged marker requires manual review. This does not prove independent SQL or external worker shutdown, and does not add production certification.

## Small database diagnostic snapshot (not a restore archive)

`backup-db.php` creates a bounded `.acbak` version-one encrypted JSON snapshot, not a full `.acfull` archive. It requires `AC_BACKUP_WRITES_PAUSED=YES` and on Pro `AC_PRO_JOBS_STOPPED=YES`, a new owner-only output directory outside the installation, and the same owned backup maintenance marker. It verifies signed installed identity against SQL, reads only ordinary `ac_` InnoDB tables under a read-only repeatable-read transaction, refuses oversized exports or views, and verifies the encrypted output before reporting success. It never overwrites an existing file. This is for small diagnostic exports only; it cannot restore the website or include uploaded files. The operator must still stop external writers and workers. Existing `.acbak` encryption format is unchanged.

## 5. Recovery drills, known gaps and operating requirements

Every vault archive should periodically be restored into a **new isolated same-version source + dedicated empty MySQL database**, following the strict runbook above. Never restore into a live installation. Restore still requires manual removal of the top-level `install/` after independent checks. Reconfirm that the original Cajun Web Pro license is valid for the recovered hostname and that administrator MFA recovery works. Private content and subscriber data remain subject to applicable consent/retention laws.

The local and S3-compatible vault paths add integrity checks, private copy verification, fail-closed maintenance and verified count-based retention. They **do not** add managed key escrow, automated Pro-agent shutdown, point-in-time transactional consistency between mutable files and MySQL, verified cPanel/VPS scheduling, disaster-recovery RTO/RPO, immutable provider-policy proof, customer payments, adult-content compliance, or permission to launch 1.0. Independent hosting/provider drills and recovery exercises are still release blockers.

## Backup maintenance admission now shares the request / Pro receipt barrier — 2026-11-22

`scripts/backup-job.php` now uses `BackupMaintenanceAdmission::begin()` and `::finish()`. Before publishing `storage/.backup-maintenance`, it must obtain the same nonblocking **exclusive** local `SourceHttpRequestLock` used by source maintenance. READY dynamic PHP requests and signed Pro job RECEIPT writers hold shared locks through their operations; this avoids beginning backup while a cooperating request or receipt writer is still active. The backup marker is created exclusively, saved in private storage (0600) and flushed before the interlock is released. If the marker is corrupted, replaced, or another higher-priority recovery is active, cleanup **refuses to reopen** the site and requires operator recovery.

This does **not** stop Pro transcode workers or independent database and filesystem writers. The existing explicit operator `AC_BACKUP_WRITES_PAUSED=YES` and (for Pro) `AC_PRO_JOBS_STOPPED=YES` requirements remain, but are declarations rather than technical worker quiescence proofs. Local advisory `flock` is not distributed. Do not claim backup consistency or live cutover based only on the interlock. The existing real encrypted backup verification and isolated restore exercises remain separate safety checks.

`tests/source_http_maintenance_tests.php` tests marker-free refusal with an in-flight shared reader, private marker storage, signed Pro receipt refusal, corrupt-marker fail-closed, and safe reopening after ownership verification. See also [SOURCE_HTTP_MAINTENANCE.md](SOURCE_HTTP_MAINTENANCE.md) and [PRO_JOB_MAINTENANCE.md](PRO_JOB_MAINTENANCE.md). Production update and restore gates remain open.

## Cooperating database maintenance mutex

Full-site export (manual and scheduled) acquires the same nonblocking, selected-database MySQL/MariaDB advisory lock as installation, restore and edition transition. It holds the lock through the read-only repeatable-read export and transaction completion. The diagnostic SQL export also holds this lock through encrypted snapshot output verification. A conflicting operation refuses without creating an archive; a completed encrypted archive is preserved for operator review if transaction completion fails. Full-site archive verification and vault transfer follow the export, under the existing site maintenance marker. This is not a general SQL write barrier: independent SQL clients, remote workers and older code can still write. Operator pause acknowledgments remain mandatory.
