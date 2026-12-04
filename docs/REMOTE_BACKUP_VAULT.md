# Encrypted S3-compatible offsite backup vault

Adult Core can transfer an existing authenticated `.acfull` archive to a private S3-compatible bucket. The feature is disabled until an operator creates `config/backup-remote.php`. It applies to Lite on-demand/host cron operation and Pro scheduled operation; it does not require a persistent PHP process.

The archive is already client-side encrypted with the offline `AC_BACKUP_KEY`. The transfer uses AWS Signature Version 4 over certificate-verified HTTPS, resolves only globally routable IPv4 addresses, pins the selected address for the request, refuses redirects and proxies, and supports multipart archives rather than limiting the existing backup size contract to one S3 PUT. Credentials and the opaque site retention identity are never printed.

## Provider and bucket prerequisites

Select a provider that contractually permits the encrypted backup contents and supports path-style S3 requests, Signature Version 4, multipart upload, `ListObjectsV2`, `GetObject`, `DeleteObject`, and conditional `PutObject` with `If-None-Match: *`. Create a dedicated private bucket with public access blocked. Give a dedicated credential only these bucket/prefix operations:

- `s3:ListBucket` limited to the configured prefix;
- `s3:GetObject`, `s3:PutObject`, `s3:DeleteObject` and multipart actions limited to that prefix.

Enable provider-side encryption, versioning and an independently enforced object-lock/lifecycle policy when available. Application rotation is verified count-based retention, not immutable regulatory retention. Provider versioning protects against an erroneous current-version delete; test its costs and lifecycle separately. Record provider region, HTTPS hostname, bucket and recovery access outside the server.

Copy `config/backup-remote.example.php` to `config/backup-remote.php`, set `config/` to mode `0700` and the file to `0600` on Linux, and replace every sample value. `host` is a hostname only—no scheme, port, path, IP address or private endpoint. `retain` is 1–365. The timeout is 300–86400 seconds. **Admin → Site health** validates only local file custody, fields and PHP cURL/OpenSSL availability; it never contacts the provider.

## Upload and scheduled operation

First create a consistent encrypted archive with the documented maintenance/quiescence procedure. Release maintenance before the potentially long remote transfer, then run:

```sh
AC_BACKUP_KEY='64-lowercase-hex-offline-key' \
  php scripts/ship-backup-s3.php /private/staging/site.acfull
```

The command deep-verifies the local archive and signed site identity, acquires a conditional site-scoped remote mutex, streams multipart parts with a 64 MiB baseline that scales to stay within the 10,000-part boundary, completes the object, downloads the entire resulting object to a new private local temporary file, and repeats cryptographic and semantic archive verification. Only then may it verify and rotate older same-site objects. Corrupt, unreadable or unrecognized objects are preserved for investigation. The mutex is released only after its random ownership token is read back exactly. A stale mutex is never auto-deleted; investigate provider audit logs and incomplete multipart uploads before removing it through provider administration.

Schedule the existing `scripts/backup-job.php` first and this command second, using the host scheduler on Lite or the reviewed supervisor/timer on Pro. Store `AC_BACKUP_KEY` in an owner-controlled secret facility, not the crontab command line, repository, application config, logs or bucket. Running local MinIO in CI proves protocol interoperability only; it is not approved offsite hosting.

## Read-only scheduled monitoring

Create a reusable owner-only (`0700`) working directory outside the web root, choose an explicit recovery-point threshold, and schedule the monitor after the expected transfer window:

```sh
mkdir -m 0700 /private/backup-monitor
AC_BACKUP_KEY='64-lowercase-hex-offline-key' \
  php scripts/check-backup-s3.php /private/backup-monitor 26
```

The final argument is 1–8760 whole hours. The command derives only this installed site's opaque prefix, lists the inventory, selects the lexically newest strictly named archive, downloads the entire object, and repeats archive authentication, checksums and signed-site verification. Freshness is measured from authenticated archive `created_at`, not mutable provider metadata or the upload filename. More than five minutes in the future, older than the configured threshold, missing, unreadable or corrupt all exit nonzero. It never acquires the upload mutex and issues no PUT, POST or DELETE. The temporary file is owner-only and removed after every result.

After installation readiness and identity have been validated, every fully attempted check atomically replaces `storage/.remote-backup-monitor.json`. Success records contain only the randomized archive basename/digest, authenticated archive time, local check time, selected age limit and recognized count; failure records contain only generic failure status, local check time and the selected age limit—never provider error text. The owner-only, single-link record is authenticated with the installation key. **Admin → Site health** validates it locally and reports only a generic current/absent result; a later failure invalidates an earlier success immediately, and a later verified success recovers health. It never renders record fields or calls the provider. A stale, malformed, tampered, linked or publicly readable record fails closed. Invalid CLI arguments, an unready installation or unavailable/unsafe site identity cannot publish state. The receipt is operational convenience, not independent evidence: a same-owner process can replace application files, and it cannot prove the scheduler invoked the command at all.

Successful output is deliberately limited to archive basename, SHA-256, authenticated timestamp, age in seconds and recognized-object count. Failure text omits endpoint, bucket, prefix, credentials, signed headers and site binding. Configure the host scheduler or an independent monitoring service to alert on every nonzero exit and on a job that fails to run at all; the command and local receipt cannot prove their own scheduler executed. Retain provider-side inventory/immutability alerts independently.

## Recovery and acceptance

List candidate object names through the private provider console, then retrieve one without overwriting an existing local file:

```sh
mkdir -m 0700 /private/recovery
AC_BACKUP_KEY='64-lowercase-hex-offline-key' \
  php scripts/fetch-backup-s3.php adult-core-YYYYMMDDTHHMMSSZ.ffffff-012345abcdef.acfull \
    /private/recovery RECORDED_64_HEX_SHA256
```

On an intact installation, fetch derives the site's opaque prefix from its private application key plus the offline backup key. On a fresh recovery source tree with no application key, provision only the separately retained `backup-remote.php`, and fetch searches beneath the configured vault for exactly one matching randomized archive name; zero or multiple matches fail closed. In both cases the separately recorded SHA-256 is mandatory at the CLI, the full object is downloaded, provider-reported length is checked, and the file is published locally only after archive authentication, content checksums, migration inventory, internally signed installation identity and exact recorded digest pass. Keep the archive name and digest with the offline recovery record but separate from credentials and the backup key. Restore only into the documented empty isolated target with the exact compatible source; never restore over the live installation.

A commercial acceptance record still requires an owner-selected provider, restricted real credentials, an actual Lite and/or Pro host upload and scheduled monitor, independent proof the scheduler and alert channel work, provider inventory/monitoring evidence, retention/versioning review, an independently observed download and isolated restore, measured RPO/RTO, credential-loss and provider-outage procedures, and security/legal approval. No local health result, CI MinIO run or successful upload/monitor alone closes Gate 9 or any other commercial gate.
