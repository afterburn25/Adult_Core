# Token-bound source-update HTTP maintenance (development only)

> **Local mutex identity:** The shared dynamic-HTTP / signed Pro receipt / operator source-maintenance mutex and the Pro execution mutex must be ordinary owner-private files with **one filesystem link**. An unexpected hard link is treated as a deployment fault; both cooperative access and operator maintenance fail closed until the alias is investigated and removed. This only guards local cooperative processes and does not quiesce independent database writers, external Pro workers, static assets or remote nodes.

This tool extends Adult Core's existing installation gate to return HTTP **503** for dynamic application, member and administrator routes while a protected source-update marker is present. It requires the current operator-only `SourceOperationLease`. It **does not** stop static assets served directly by Apache/nginx, external scripts, database writers, background Pro workers or concurrent remote server processes; it does not constitute safe production source activation.

## 1. Prepare protected operator coordination

Do this in a restricted SSH/hosting terminal as the installed site's filesystem owner. The site must be fully installed with `install/` removed, its signed installed marker valid, and `storage/` restricted to owner access (0700). Choose a 0700 coordination directory **outside and not an ancestor of** the source tree and every web document root.

```sh
mkdir -m 700 /home/account/private-source-coordination
umask 077
php scripts/source-operation-lease.php acquire \
  /home/account/Adult_Core \
  /home/account/private-source-coordination
```

Save the printed `release_token` once to an operator-only secrets vault or a 0600 file outside all web roots. The token is never shown by `status`. Avoid logging, emailing or putting it in command-line arguments. **Do not lose the token**: interrupted and unowned markers deliberately do not self-expire.

## 2. Block dynamic HTTP access with the lease token

```sh
php scripts/source-http-maintenance.php begin \
  /home/account/Adult_Core /home/account/private-source-coordination \
  < /private/operator-source-token
php scripts/source-http-maintenance.php status \
  /home/account/Adult_Core /home/account/private-source-coordination
```

An owner-only `storage/.source-update-maintenance` is created exclusively. The front controller's `InstallationGate` handles this marker before site/admin routing, displays a generic maintenance screen, sends HTTP 503 and `Retry-After: 300`. An interrupted or symbolic-link marker still blocks application requests. The command must never be used to bypass a backup/edition/license pending-recovery state.

The read-only `status` command now cross-checks the marker's hashed owner token against the **exact private coordination lease**, not merely that both records look valid separately. A well-formed marker with a different lease hash returns `incomplete_manual_recovery_required` while HTTP remains blocked. Neither the raw token nor either credential hash appears in status output. This does not end maintenance or certify safe source activation.

Source-maintenance `begin()` and `end()` now also **recheck the exact operator token while holding their nonblocking exclusive local lock**. Lease `release` obtains that same guard before inspecting/removing its owner receipt, preventing a race that could strand a newly created source marker after its lease vanished. An in-flight cooperating local PHP request or signed Pro worker/receipt will prevent release, so retry after it finishes. This does not stop independent SQL/FFmpeg or distributed writers.

The coordination lease cannot be released while the marker exists, even with the right token. This prevents an operator from accidentally discarding the control token before dynamic HTTP is restored.

## 3. End HTTP maintenance, then release operator coordination

Only after confirming independent recovery status and deciding it is safe to reopen the site:

```sh
php scripts/source-http-maintenance.php end \
  /home/account/Adult_Core /home/account/private-source-coordination \
  < /private/operator-source-token
php scripts/source-operation-lease.php release \
  /home/account/Adult_Core /home/account/private-source-coordination \
  < /private/operator-source-token
```

End verifies the active lease, marker version, root identity, token hash and absence of higher-priority restore/upgrade/license blockers. A corrupt/incomplete marker or missing coordination lease remains blocking and requires a separate inspected recovery process. No automatic expiry or lock deletion is provided.

For a successfully finalized migration-bearing candidate, the private
`.source-candidate-finalized` completion handoff remains after both recovery
journals are retired. `end` authenticates that handoff with the same lease,
removes the ordinary maintenance marker first, then removes the handoff. If the
process dies between those steps, the handoff alone keeps InstallationGate and
Pro admission closed, prevents lease release, and allows the same lease to
resume `end`. During that marker-loss boundary, `status` reports
`candidate_finalization_exit_recovery_required` rather than falsely reporting
inactive maintenance. Never delete the handoff manually; it is not source-activation,
publication or owner authorization.

## Security and release limits

**Do not deploy code solely because HTTP maintenance is active.** This is an application front-controller gate, not an operating-system/filesystem lock or service-wide maintenance coordinator. It does not drain in-flight PHP requests, block directly served static files, pause worker queues, prevent database writes by separate commands, or guarantee atomic source activation/database rollback. The production gate remains open until worker/DB quiescence, approved migration and backup planning, live host acceptance and failure drills are complete.

Run `php tests/source_http_maintenance_tests.php` in a disposable environment to exercise private marker authenticity, 503 routing, CLI begin/end via stdin, lock precedence, symlink/corruption denial and preservation of the installed customer license. The unified Lite/Pro product continues to be licensed per independent self-hosted installation.

## Pro job receipt admission during maintenance

`ProJobAdmission` is now checked by `JobInbox::accept()` so new signed Pro receipts are refused while source, backup, edition or license recovery markers exist. This does not pause workers already running. See [PRO_JOB_MAINTENANCE.md](PRO_JOB_MAINTENANCE.md). Real worker shutdown and database-write coordination are still mandatory before deployment.

## Dynamic request lifetime coordination (local host)

From this release onward, `public/index.php` acquires a shared advisory lock on `storage/.source-http-requests.lock` before **every dynamic application HTTP route**, retaining it until the PHP request ends. `SourceUpdateMaintenance::begin()` must obtain a nonblocking exclusive lock **before** publishing the maintenance marker; if any front-controller request is still active, it refuses and creates no maintenance marker. Retry after active requests finish. `end()` also takes exclusive control until reopening has been verified. New requests receive a generic HTTP 503 when an operator holds the exclusive lock. The lock is a persistent, empty, owner-only file; do not delete or replace it while the site runs.

This is verified by disposable concurrent PHP integration tests, including an independent process holding the shared lock, and a real `public/index.php` request returning HTTP 503 under exclusive contention. It **does not** stop raw server-served static files, independent PHP/CLI scripts, Pro workers, database writers, other web nodes, or existing versions of the app that do not participate in this lock. `flock` must be tested on each actual hosting filesystem; cross-host/NFS/distributed guarantees do not exist. As a result it is not yet a safe production source cutover or rollback.

## Pro receipt coordination with source maintenance

Pro signed receipt intake now participates in the same shared advisory request lock; operator maintenance remains exclusive. This closes the local TOCTOU gap in the signed receipt **write** path, but not job execution, independent workers, raw database scripts or multi-host operations. Test concurrent operator lock contention before accepting any deployment workflow. See [PRO_JOB_MAINTENANCE.md](PRO_JOB_MAINTENANCE.md).

Lease and maintenance receipt readers now require bounded, private regular files, compare the opened inode to the named file before and after reading, and refuse changed or oversized data. Extra entries in the lease directory make ownership invalid, not merely release unsafe. Raw release-token parameters are marked sensitive. A damaged marker remains blocking and needs operator recovery; these checks do not replace private directory ownership or certify update activation.

## Source maintenance control file custody

New source lease receipts and maintenance markers are created with a restrictive umask and verified by readback before success. Both readers require exactly one filesystem link; a hard-linked original or alias cannot authorize cleanup. Offline regressions verify refusal and recovery after removing synthetic aliases. No production activation or independent worker shutdown is certified.

## Lite-to-Pro edition upgrade

The authenticated Lite-to-Pro upgrade also uses the exclusive local request
guard. It promotes the approved form's existing request lock without waiting
and returns a fixed busy response if another local request is active. CLI
edition upgrade takes the same exclusive lock directly.
