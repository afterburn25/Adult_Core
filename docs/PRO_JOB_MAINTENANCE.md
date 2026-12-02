# Pro signed job intake during maintenance (development foundation)

> **Local mutex identity:** The shared dynamic-HTTP / signed Pro receipt / operator source-maintenance mutex and the Pro execution mutex must be ordinary owner-private files with **one filesystem link**. An unexpected hard link is treated as a deployment fault; both cooperative access and operator maintenance fail closed until the alias is investigated and removed. This only guards local cooperative processes and does not quiesce independent database writers, external Pro workers, static assets or remote nodes.

Adult Core Pro currently provides a signed, replay-resistant **job receipt inbox**. It does not run FFmpeg or any executable video worker. This change ensures that new signed job receipts are refused when the local site is in source-update maintenance, backup maintenance, backup restore recovery, edition-upgrade recovery, or license-update recovery.

The `ProJobAdmission` policy checks local private `storage/` and these block markers without reading untrusted marker contents:

- `.source-update-maintenance`
- `.source-transition-journal` (even if the source maintenance marker is absent)
- `.source-migration-journal`
- `.source-migration-worker-request`
- `.source-candidate-finalized` (the post-journal finalization handoff)
- `.backup-maintenance`
- `.backup-restore-pending`
- `.edition-upgrade-pending`
- `.license-update-pending`

Each marker blocks if it exists, even if it is an incomplete file, dangling symlink or directory. A retained source transition journal alone closes signed receipt intake and replay, matching the HTTP installation gate. Regression coverage exercises a standalone journal file, directory and dangling symlink. No external worker shutdown is certified. A symbolic link at the storage root also blocks. `JobInbox::accept()` checks admission after verifying the signed envelope and again just before attempting a receipt file. While blocked, neither first-time acceptance nor idempotent replay is permitted. Existing stored receipt files are left untouched.

## Important security and deployment limitations

**This policy blocks new Pro job receipts only.** It does not stop an already running worker, drain a queue, cancel active FFmpeg processing, revoke an already issued segment, lock database writes, or guarantee that another independent process observes the site maintenance state. Signed receipt producers now use the shared local lock; every future actual worker must also integrate the execution lifetime guard below. No production Pro worker is shipped by this feature.

The read-only local `ProJobAdmission::status($siteRoot)` returns `job_receipt_admission_open` and always reports `existing_jobs_drained: false`, `pro_worker_quiesced: false`, and `production_ready: false`. Do not use an open intake status as evidence that a video worker is safe to run.

See [SOURCE_HTTP_MAINTENANCE.md](SOURCE_HTTP_MAINTENANCE.md) for operator HTTP maintenance. Signed Pro job envelope receipt contracts are covered by `tests/pro_release_tests.php`; new offline maintenance cases run through `php tests/pro_job_maintenance_tests.php` and GitHub Actions.

## Cooperative local Pro execution lifetime guard (development only)

`ProWorkerExecutionGuard::enter($installedRoot)` is a **new opt-in guard for future
local executable Pro job workers**. The caller must retain its returned PHP
flock handle for the full job lifetime, including media processing, database
writes and cleanup, and close it only after all work is finished. The guard
acquires the existing nonblocking `SourceHttpRequestLock` shared barrier
**before** checking a signed completed installation, Pro edition, and active
maintenance/recovery markers. Lite sites, incomplete installations, recovery
markers, and operator-exclusive source/backup maintenance refuse a new worker.

```php
$guard = \AdultCore\Pro\ProWorkerExecutionGuard::enter($installedRoot);
try {
    // Future isolated Pro executor: perform one already-authorized job here.
    // DO NOT start a worker from an unverified receipt or skip compliance.
} finally {
    fclose($guard);
}
```

An existing guard keeps source-update and backup maintenance from obtaining
their exclusive local request lock **while that cooperating job is active**.
Tests include an independently running PHP worker holder that denies both
maintenance entry points until it releases the guard, a Lite-key denial,
exclusive-lock refusal, and rejection during an existing backup marker.

**This is not a runnable job executor or worker shutdown mechanism.** No
production Pro video worker is currently integrated with this class, and a
noncooperating/remote FFmpeg process, external database writer, static media
service or distributed VPS node can still run. `ProJobReceiptAudit` may still
show pending jobs. Do not mark `pro_worker_quiesced` or any production
readiness/activation flag true. A production executor must integrate and test
this guard at every entry point; operator verification of actual worker
shutdown, database quiescence and source rollback remains mandatory.

The one self-hosted Lite/Pro application remains key-selected by Cajun Web Pro licensing. Production video, streaming, workers, real VPS acceptance and legal/consent/payment workstreams remain blocked.

## Audit existing signed receipts without mutating them

`ProJobReceiptAudit` and `scripts/audit-pro-job-inbox.php` can check every local private Pro receipt's HMAC, original signed envelope and status, then report pending/processing counts. The key comes only from stdin, and counts never prove external workers drained. See [PRO_JOB_RECEIPT_AUDIT.md](PRO_JOB_RECEIPT_AUDIT.md).

## Private receipt persistence and replay (shared-host security)

`JobInbox::accept()` now **requires**, rather than merely attempts, private
`0700` permissions on its `storage/pro-jobs` directory before it creates
or reads any receipt. After exclusive creation it verifies the new file is
an owner-only `0600` regular file with the same inode/device as the opened
handle **before writing** the signed job metadata. Persistence flushes and
fsyncs where supported; a failure rejects intake and removes the incomplete
new receipt. Existing receipts with insecure modes cannot be accepted as
idempotent replays, even if their contents have valid HMACs.

The tests check a newly written receipt's private modes, refusal of a
world-readable replay, and correction of an existing overly permissive
private inbox directory before reading. The tests run only in disposable
directories, not on customer receipts. This is filesystem integrity for
**signed job receipts only**; it does not launch a Pro worker, enable
FFmpeg/streaming, authorize private media publication, or satisfy
production compliance and security signoff.

## Shared source-operation admission lock — local host only

`JobInbox::accept()` now obtains the **same** private shared advisory flock held by dynamic `public/index.php` requests before its first admission-marker check. It holds this lock throughout receipt file creation, data persistence and duplicate-replay verification. `SourceUpdateMaintenance::begin()` and `end()` require an exclusive nonblocking lock on the same persistent `storage/.source-http-requests.lock` file. Whichever operation acquires its lock first wins: the operator refuses to publish the source marker while a signed receipt is being written, and an incoming receipt refuses when maintenance has exclusive control. `ProJobAdmission::status()` also reports closed under an operator's exclusive lock.

`tests/pro_job_maintenance_tests.php` covers intra-process and cross-process exclusive contention, persistence/refusal, symlink lock denial and restored admission; `tests/source_http_maintenance_tests.php` covers a real token-owned source marker with preexisting/blocked/resumed signed Pro receipts.

This is **not** a worker drain, daemon pause, database transaction gate, distributed lock or source updater. A signed pending receipt may still exist when maintenance begins; actual VPS Pro workers may run independently. Do not deploy source code just because this shared lock is functioning. Do not delete/replace the zero-byte owner-only lock file on a running installation.

## Local signed execution lifecycle (development integration API)

`ProJobLifecycle::execute($jobId, $secret, $trustedHandler)` provides a CLI-only execution boundary. It requires a signed installed Pro state, the shared source-maintenance lifetime guard and an exclusive owner-only local worker mutex. It verifies the receipt MAC, job signature, original receipt time and allowed payload before atomically publishing a signed `processing` receipt. Only a pending receipt may execute; done, failed and processing receipts are never automatically retried. A trusted application handler must independently authorize the asset, settle all work and cleanup, and return true for known completion or false for a known settled failure. Exceptions and uncertain results leave the processing receipt intact for review. The persistent `storage/.pro-worker-execution.lock` must not be deleted or replaced while the site is running. This is a single local worker boundary, not a daemon, scheduler, distributed queue, media processor or authorization system. No actual FFmpeg job is dispatched by this API, and no production gates are closed. Tests use synthetic handlers only, verify authenticated transitions, and check maintenance and duplicate execution refusal.

## Interrupted receipt recovery

A handler exception or process crash leaves a signed `processing` receipt. Never edit the receipt or reset it to pending. The server operator must independently stop all associated work, review and reconcile any partial database/media effects, and establish token-owned source maintenance. Then run `php scripts/resolve-pro-interrupted-job.php installed-root private-coordination-root job-id --work-stopped-and-reconciled < private-two-line-credentials` (line one is the source lease token, line two is the protected receipt signing secret). Keep credentials in an owner-only file outside the site, never in command arguments, logs or Git. The command requires the exclusive local request guard, valid signed Pro edition, private worker mutex, correct maintenance ownership and authenticated inbox. Only a processing receipt may become failed; no handler is called and no retry or successful completion is recorded. Source maintenance remains active. The operator acknowledgment is not independent proof of external worker shutdown, SQL quiescence or production readiness. Pending jobs still need handling before source maintenance; this command cannot cancel them. If a job actually completed, reconcile its effects before recording a terminal failed receipt; this is a conservative non-retry outcome, not proof of media failure.

## Bounded private MP4 thumbnail primitive

`PrivateVideoThumbnail::render($inputKey,$outputKey)` runs actual system `/usr/bin/ffmpeg` from trusted CLI application code under the signed Pro lifetime guard. A trusted handler must independently authorize an asset and resolve opaque 40-hex keys; the primitive reads only owner-private `storage/pro-video-work/<key>.mp4` and produces a new private JPEG in that directory. No shell, network protocols, external MOV track references, user-controlled FFmpeg arguments or overwrite. The tested limits are 256 MiB input, 2 MiB output, 640-pixel sides, single frame, limited decoder/filter threads, and a 30-second process deadline with direct-child termination/reaping. Generated output is checked for JPEG type, dimensions, private mode and size before no-overwrite publication. The workspace must be provisioned owner-only by the operator. A CI integration uses only generated color bars and the real signed queue lifecycle. This is not a hardened OS sandbox, upload validator, registered asset resolver, FFmpeg transcode/HLS pipeline, daemon or permission to serve media. Do not feed untrusted uploads to this primitive without isolated worker and independent content/asset authorization. No production gate is closed.

Completed private workspace files remain eligible for encrypted backup; incomplete `.thumbnail-*` staging files are explicitly excluded from export and restore. An interrupted job receipt remains subject to operator recovery.

## Bounded private short-video MP4 conversion

`PrivateVideoTranscode::render($inputKey,$outputKey)` runs the local system FFmpeg/FFprobe binaries under the Pro lifetime guard. The caller must independently authorize and map assets to opaque 40-hex filenames. It accepts an owner-private MP4 with one video and optional one audio stream, at most 120 seconds, 256 MiB and 4096-pixel sides / 8,294,400 pixels. Fixed output is H.264/YUV420p at 30 fps within 1280×720, optional AAC stereo, stripped input metadata and chapters, with a 64 MiB output ceiling and 180-second conversion deadline. Probe output is limited to 64 KiB and each probe to 15 seconds. Input and output video/audio stream durations are compared within 0.5 seconds; an oversized, incomplete or invalid result is refused. No shell, network protocols, external MOV references, arbitrary arguments or overwrite. Synthetic CI tests exercise the signed queue, audio preservation, silent input, over-duration and maintenance refusal. Incomplete `.transcode-*` staging files are excluded from encrypted recovery. The source remains unchanged. This is a short-video trusted processing primitive, not a production upload validator, OS sandbox, actual asset authorization system, HLS delivery, long-video transcoder or unattended worker daemon. No production gate closes.

## Private adaptive HLS preparation

`PrivateVideoHls::render($inputKey,$bundleKey)` takes an independently authorized, normalized owner-private H.264 MP4 (optional AAC, square pixels, at most 120 seconds and 64 MiB) and prepares two distinct private VOD renditions. Low fits 640×360 without upscaling, high retains the normalized source dimensions within 1280×720. Inputs too small for distinct renditions are refused. Fixed FFmpeg commands use aligned 30 fps/two-second GOPs, MPEG-TS segments, local-only VOD playlists and no network/external input track references. Each encoder has a 180-second deadline. Private stage growth is checked against a 96 MiB bundle ceiling, with bounded file count, per-segment limits and strict final playlist grammar, segment inventory, transport-stream framing checks and matching segment durations. A relative-path master playlist advertises measured segment bandwidth and resolution. A private stable local mutex serializes cooperating publication by directory rename; no overwrite is permitted among cooperating callers. Incomplete `.hls-*` stages are excluded from encrypted backups and restore; completed bundles remain private recovery material. The integration test uses generated non-user media and an authorized fixture handler to normalize an MP4 and prepare both renditions through the signed queue. These are trusted local preparation primitives, not comprehensive decoder/sandbox validation, independent verification of segment playback, actual asset registration, protected HTTP routes, live streaming, or an unattended worker service. No production gate closes.

## Site-bound HLS integrity inventory

Before bundle publication, `PrivateHlsIntegrity::seal()` records exact byte sizes and SHA-256 hashes for the validated master, variant playlists and every segment. The bounded private `integrity.json` is authenticated with a domain-separated HMAC using the installed application key and opaque bundle identity. The final stage budget includes the manifest. `PrivateHlsIntegrity::read()` accepts only canonical registered playlist/segment paths and returns the exact verified byte string and fixed MIME, not a filesystem path for a later unchecked read. It rejects unsigned legacy bundles, wrong site keys, relocated bundle identities, altered descriptors or bytes, symlinks and insecure permissions. The caller must enforce licensed Pro edition, current member/asset entitlement and the maintenance guard separately; a valid HMAC is not access permission. One request verifies only the requested file, with an 8 MiB segment read ceiling. The application key and bundle files must be protected; this does not defend against an operator with the signing key or establish content consent. Existing unsigned development bundles need regeneration; do not silently sign arbitrary legacy files. No HTTP serving or production gate is enabled.
