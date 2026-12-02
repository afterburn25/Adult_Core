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

## Example systemd deployment

`examples/pro-worker/adult-core-creator-video.service` and `.timer` are reviewable starting points for a Linux VPS. They run exactly one job per activation under a dedicated unprivileged account and include baseline systemd hardening. Before installation, the operator must review and replace all `/srv/adult-core` paths, service dependencies, PHP/FFmpeg locations, database connectivity, read/write paths, user/group ownership, resource limits, logging/alerting and restart policy for the actual host.

A typical controlled installation is:

```sh
sudo install -m 0644 examples/pro-worker/adult-core-creator-video.service /etc/systemd/system/
sudo install -m 0644 examples/pro-worker/adult-core-creator-video.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now adult-core-creator-video.timer
```

Before maintenance, stop the timer so it cannot schedule another service, request the application drain, wait for `systemctl is-active adult-core-creator-video.service` to report inactive, and require the lifecycle status to report local quiescence. Resume the application marker before restarting the timer after maintenance. A forced service kill can leave a retained `processing` attempt; use the existing owner-authorized stale recovery only after the bounded stale interval and independent reconciliation.

These templates have synthetic CI coverage only. A production Gate 6 acceptance still requires an actual restricted VPS service, monitored job completion/failure, controlled restart and crash drills, real load/resource measurements, independently reviewed FFmpeg isolation, database/source maintenance coordination, and evidence that no untracked worker can bypass the drain.
