# Creator video worker lifecycle (development)

Adult Core Pro ships a one-job creator-video processor at `scripts/process-creator-video.php --once`. The processor claims the oldest eligible job, runs the bounded FFmpeg normalization/thumbnail/HLS pipeline and stops at retained `pending_scan` evidence. It never approves media or publishes content.

## Local execution and drain contract

Every processing or stale-recovery invocation now holds the verified owner-private `storage/.creator-video-worker.lock` for its full execution lifetime. A second invocation fails rather than processing concurrently. The persistent zero-byte lock file must not be deleted or replaced while the site is installed.

The operator lifecycle command is:

```sh
php scripts/creator-video-worker-lifecycle.php --status
php scripts/creator-video-worker-lifecycle.php --request-drain
php scripts/creator-video-worker-lifecycle.php --status
php scripts/creator-video-worker-lifecycle.php --resume
```

`--request-drain` creates and re-verifies an owner-only marker. New cooperating processor invocations refuse to start. If a job already holds the lifetime lock, it is allowed to settle; request drain does not kill FFmpeg or guess whether partial output is safe. Stop the supervisor trigger, request drain, then poll `--status` until `local_worker_quiesced` is true before local maintenance. A supervisor stop command and the drain marker are both required: the marker is an application interlock, not process management.

`local_worker_quiesced: true` means only that a valid drain marker exists and the shipped local creator-video lifetime lock is currently free. The report intentionally keeps `queued_jobs_drained`, `database_writes_quiesced`, `external_workers_quiesced`, and `production_ready` false. It does not cover manually modified scripts, remote nodes, other Pro job families, SQL clients, HTTP requests, or unreliable network-filesystem locks.

If the marker is malformed, linked, replaced, incomplete or not owner-private, status remains fail-closed and `--resume` refuses to remove it. Investigate the host and file identity; do not blindly delete an unexplained marker. `--resume` succeeds only while no local cooperating processor holds the lock.

`--status` observes an existing lifetime lock without creating one. The worker itself creates the persistent zero-byte lock on first execution.

## Authenticated heartbeat and administrator diagnostics

Every `--once` invocation records `running` before it claims a database job and then records `idle`, `processed` or `failed`. The owner-private `storage/.creator-video-worker-status.json` record is HMAC-authenticated with the site key, bound to the canonical installation root, monotonically sequenced and atomically replaced on the Pro Linux deployment target. A new start after a retained `running` state records the prior invocation as interrupted rather than silently erasing it. Changed, linked, malformed or wrongly permissioned telemetry blocks a new cooperating worker until the operator preserves and investigates the evidence.

On a licensed Pro installation, **Admin → Video processing** (`/admin/pro-video-worker`) shows only redacted local diagnostics: recent invocation/outcome, consecutive failures, lifetime-lock/drain state, bounded queue counts, stale claims and pending scan/review counts. The page is GET-only, manager-authorized, no-store and also offers `adult-core-pro-video-worker-diagnostics.json`. It exposes no paths, credentials, job IDs, member data or media identifiers and contains no start, stop, retry, recovery or drain control.

The default timer polls every 30 seconds, so a heartbeat older than three minutes is flagged as stale. A recent heartbeat proves only that the cooperating command ran; it cannot identify systemd as the caller. `never_observed`, `stale`, `interrupted`, `failed`, `unsafe` and `queue_attention` require review of `journalctl -u adult-core-creator-video.service`, the private telemetry record and retained database evidence. Do not delete or edit the record to clear a warning.

## Opt-in email warning and recovery delivery

After configuring and testing the private email transport, a Pro operator may opt in by adding this exact block to `config/email.php`:

```php
'worker_alerts' => [
    'enabled' => true,
    'minimum_interval_seconds' => 21600,
],
```

The interval must be 300–86400 seconds. Every real `process-creator-video.php --once` invocation checks retained warning state before processing when prior telemetry exists, then checks again after success or failure. `scripts/check-creator-video-worker-alert.php --dispatch` performs the same bounded check without processing a job; `--status` is read-only. Use the standalone command only from the reviewed service account or a protected operator shell.

Warning messages go separately to at most ten active `owner`/`admin` accounts. They include only aggregate diagnostic state and a fixed link to the administrator page—never job IDs, titles, media, member data, filesystem paths, SMTP endpoints, usernames or passwords. An unchanged warning is suppressed until the configured interval. The alert fingerprint, transport attempt/result and accepted warning/recovery times are persisted under the installation's existing `ac_settings` table while a database advisory lock prevents duplicate local dispatch. A later healthy observation sends one recovery only when the prior warning was transport-accepted.

`accepted` means PHP `mail()` or the configured SMTP server accepted the message. It does not prove provider delivery, inbox placement, real systemd supervision, content-permitted hosting or production readiness. Review **Admin → Email delivery**, provider policy, SPF/DKIM/DMARC and bounce handling, then exercise failure/recovery on the actual VPS before relying on alerts. If delivery fails, the worker still fails closed on its original processing outcome and emits a generic journal warning; email failure never turns a failed job into success.

## Controlled systemd deployment

`examples/pro-worker/adult-core-creator-video.service` and `.timer` run exactly one job per activation under a dedicated unprivileged account and include baseline systemd hardening, journald output and `Restart=on-failure` bounded to three starts per ten minutes. The first poll is delayed for two minutes after the timer starts, leaving a bounded verification/rollback window. Before installation, the operator must review the service dependencies, database connectivity, read/write paths, user/group ownership, resource limits, centralized logging, configured email alerts and restart policy for the actual host.

The shipped root-only deployment command renders the reviewed templates for an exact canonical application path and service identity. It checks that systemd is the active init, `/usr/bin/php`, `/usr/bin/ffmpeg` and `/usr/bin/ffprobe` resolve to non-writable executables, the service account owns mode-0700 storage but cannot modify source, the installed license is Pro, the database is reachable and the creator-video processing schema exists. `plan` makes no host changes:

```sh
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=plan --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core
```

After reviewing that exact output, perform the first installation and then independently verify the installed unit bytes and active timer:

```sh
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=install --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core

sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=verify --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core
```

The install mode refuses any existing service or timer rather than overwriting an unknown or locally customized unit. It validates both rendered files with `systemd-analyze`, installs only the two fixed root-owned unit paths, enables and starts the timer, and removes only unit files created by that invocation if setup fails before completion. Do not delete an existing unit merely to bypass the refusal.

### Updating managed units

`update` replaces only a pair of regular root-owned mode-0644 units carrying the exact Adult Core managed marker. It requires the timer to be disabled and inactive, the service to be inactive, and the application lifecycle to report a valid requested drain with local worker quiescence. Before either installed byte changes, it writes the exact prior pair plus bounded app-root/service-identity/SHA-256 metadata to `/var/lib/adult-core/creator-video-systemd-rollback-v1`, with root-only directory/file modes and explicit file/directory sync. An existing, linked, altered, incomplete or extra snapshot blocks another install/update. The command also keeps invocation-local originals, installs and validates the newly rendered bytes, reloads systemd, and deliberately leaves both the timer and application drain stopped. Any failure restores both original units and preserves the durable snapshot; if the immediate rollback itself is incomplete, its additional root-only temporary path is reported.

Use this order during a controlled package/unit update:

```sh
sudo systemctl disable --now adult-core-creator-video.timer
php scripts/creator-video-worker-lifecycle.php --request-drain
# Poll both the service and lifecycle status until inactive/quiesced.
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=update --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core

# Keep the drain marker in place while proving the new timer can activate.
sudo systemctl enable --now adult-core-creator-video.timer
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=verify --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core
php scripts/creator-video-worker-lifecycle.php --resume

# After the delayed poll, inspect the journal and Admin → Video processing.
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=verify --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=finalize-update --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core
```

`verify` reports `rollback_snapshot_pending=true` while authenticated prior-unit custody exists. `finalize-update` refuses until the current reviewed templates are exact, the timer is enabled/active, lifecycle status is safe and the drain marker has been removed. Run it only after the delayed poll, journal and administrator heartbeat are satisfactory. If any precondition fails, preserve the units, snapshot and drain evidence; do not bypass the check with manual deletion or marker editing.

To restore the prior pair before finalization, disable supervision and request/poll the application drain exactly as for an update, then run:

```sh
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=rollback-update --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core

# The restored pair remains disabled and the application remains drained.
sudo systemctl enable --now adult-core-creator-video.timer
sudo bash scripts/deploy-creator-video-systemd.sh \
  --mode=verify --app-root=/srv/adult-core \
  --service-user=adult-core --service-group=adult-core
php scripts/creator-video-worker-lifecycle.php --resume
```

Rollback authenticates the complete fixed snapshot, restores both units, reloads systemd, verifies exact bytes/load state and retires custody only after success. If an interrupted update already restored the old bytes, the same command revalidates that state before retiring the snapshot. It never starts supervision or removes the application drain.

After two minutes, require a successful local heartbeat at **Admin → Video processing**, inspect `journalctl -u adult-core-creator-video.service`, and run `--mode=verify` again. The command deliberately prints `production_ready=false` and `external_acceptance_required=true`; root execution and a green local result are not independent acceptance.

Before maintenance, stop the timer so it cannot schedule another service, request the application drain, wait for `systemctl is-active adult-core-creator-video.service` to report inactive, and require the lifecycle status to report local quiescence. Resume the application marker before restarting the timer after maintenance. A forced service kill can leave a retained `processing` attempt; use the existing owner-authorized stale recovery only after the bounded stale interval and independent reconciliation.

The deployment command and templates have static/synthetic CI coverage only in this repository; they have not been run on an owner-approved VPS. A production Gate 6 acceptance still requires an actual restricted VPS service, recorded local plan/install/update/verify output with secrets excluded, monitored job completion/failure, controlled restart and crash drills, real load/resource measurements, independently reviewed FFmpeg isolation, database/source maintenance coordination, and evidence that no untracked worker can bypass the drain.
