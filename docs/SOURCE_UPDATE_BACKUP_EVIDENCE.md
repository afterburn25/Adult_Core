# Encrypted recovery evidence for a future source update

This is a **read-only, CLI-only development gate**, not a backup creator, database migration, site restore, or production updater. It proves an existing `.acfull` encrypted archive is authentic and belongs to the **same installed Adult Core instance**, not merely the same release/edition.

## Supply a separately protected recovery archive and key

Create a full encrypted backup using the existing operator backup tools **before** source maintenance (a backup export requires eligible READY state). Store it in an owner-only 0700 vault outside the installed app, webroots, and any source staging directories; restrict the archive itself to 0600. Keep the offline 256-bit hex backup key in a separately protected 0600 file, and never put the key in command-line arguments, a web form, GitHub, a chat log or the unified source ZIP.

```sh
php scripts/check-update-backup.php \
  /home/account/Adult_Core \
  /home/account/private-recovery-vault/full-site.acfull \
  < /private/keys/offline-backup-key
```

`SourceBackupEvidence::inspect()` checks the signed installed state and source `VERSION`, authenticates the entire AES-256-GCM archive and its database/private-file contents through `BackupVerifier`, confirms the archived signed installation **random app key** matches the current app key, and rejects mismatched Lite/Pro edition or source version. The app/backup keys and private data never appear in output. The archive must be outside the application root and in a private vault. Its filesystem link count must be exactly one; an archive hard-linked under another filename (including inside an installed site) cannot qualify as an independent recovery copy even if its AES-GCM ciphertext is authentic. The audit also compares the archive's inode, device, size, mode and timestamps before and after verification, refusing changed metadata. A valid archive from another independently installed site is refused, even if release and edition match. The audit can run while the source HTTP maintenance marker is present, but it cannot be used to bypass pending backup restores, edition/license recovery, or incomplete installation cleanup. These file checks do not prove offsite durability, immunity to later changes, or a successful restore drill.

## What a positive result does NOT certify

The report always includes `backup_age_certified: false`, `restore_drill_completed: false`, `database_writers_quiesced: false`, `source_activation_authorized: false`, and `production_ready: false`. It does not prove that the backup is current enough for a business recovery objective, that it has been restored into a fresh independent MySQL/MariaDB environment, that the external key is recoverable by the owner, or that the website is safe to switch. Those must be verified separately. All ten production release gates remain open.

Run `php tests/source_backup_evidence_tests.php` for a disposable suite of AES-GCM, site identity, edition, version, private vault, recovery marker, tampering and no-live-write tests. See also [PORTABLE_BACKUP_RECOVERY.md](PORTABLE_BACKUP_RECOVERY.md), [SOURCE_HTTP_MAINTENANCE.md](SOURCE_HTTP_MAINTENANCE.md), and [SIGNED_RUNTIME_TRANSITION.md](SIGNED_RUNTIME_TRANSITION.md).

## Optional authenticated timestamp age check

New backups include an encrypted, authenticated UTC creation timestamp. The evidence report exposes that timestamp, the calculated age using the operator machine's clock, and the age-check status. Legacy archives without a timestamp remain readable by default. For a bounded explicit policy, append `--max-age-seconds=86400` before the STDIN redirection; accepted bounds are 60–604800 seconds. Missing, future or too-old timestamps refuse that opt-in check. Malformed authenticated timestamps are rejected. This is a timestamp comparison, not proof of clock accuracy, database consistency, offsite availability or restoration; `backup_age_certified` and activation flags remain false.

## Optional installed database ledger comparison

Append `--verify-installed-db` to compare the fully authenticated archived table-name inventory and migration version/timestamp fingerprint with two SELECT-only scans of the currently configured database. A missing archived ledger, changed scan, or mismatch refuses the report. The comparison is not a full schema or row-content digest, transaction freeze, proof of database consistency, or restore drill. Independent SQL writers may still change data. The normal archive-only mode remains available. Disposable MySQL/MariaDB restore tests cover a real backup and a changed migration ledger.


The installed-ledger and candidate schema review now use the same bounded binary ordering as the archived version/timestamp fingerprint. This avoids a collation-dependent mismatch (for example, m10 and m1_ identifiers) without weakening the exact ledger-change refusal.


## Coordinated maintenance backup evidence

With an existing owned source-operation lease and active source maintenance marker, run `php scripts/check-maintenance-backup.php installed-root coordination-root recovery.acfull 86400 < /private/two-line-keys`. The input contains exactly the 64-hex lease token followed by the separate 64-hex offline backup key, each on its own line. The CLI holds the exclusive cooperating HTTP guard and database provisioning mutex throughout the archive authentication and repeated ledger scans. It rechecks lease ownership and database lock before reporting matching fingerprints; refuses contention or stale/mismatched evidence. The report does not hold locks after returning, clear maintenance, execute rollback, stop independent SQL writers or certify production. The MySQL/MariaDB disposable restore suite tests success, wrong token, missing marker and lock contention.
