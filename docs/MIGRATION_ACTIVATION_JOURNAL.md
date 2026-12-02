# Signed migration activation journal

`scripts/source-migration-journal.php` creates, inspects and advances a durable
receipt for a migration-bearing signed source transition. It executes exactly
one authenticated forward or rollback boundary per command while retaining
maintenance and both journals. After every migration is freshly verified, the
independently verified baseline-stage copy of the same CLI can also apply or
reverse exactly one signed source operation under maintenance. At the exact
candidate endpoint, separate explicitly confirmed finalization commands can
retire the journals in a crash-resumable order while retaining a completion
handoff, maintenance and the lease. No action authorizes serving.

The command requires the private source-operation lease token on standard
input, token-owned source HTTP maintenance, the exact authenticated source
transition journal, both independently signed releases and their complete
append-only migration registry, a clean installed migration ledger, and the
cooperating database provisioning mutex.

`prepare` writes `storage/.source-migration-journal` as a mode-0600,
single-link receipt. It binds the installed site, selected database by a
redacted digest, both release/schema versions, ordered migration IDs,
canonical protocol digest, baseline ledger/table-inventory digests, the exact
source-journal digest, index zero, creation time, and a MAC derived from the
private lease token. File and directory fsync barriers plus exact private-file
readback complete before success is reported.

`inspect` reconstructs the signed plan and ledger prefix under the same locks.
`begin-forward` and `begin-rollback` publish only the corresponding durable
intent and exit without launching candidate code. They make the before-worker
boundary reproducible across separate operator processes.
`forward-one` durably publishes `forward_intent_recorded` before launching the
bounded worker, then `forward_committed_unverified` before launching a fresh
verification-only worker. Only successful verification advances the index to
`forward_verified` or `all_forward_verified`. `rollback-one` follows the same
intent/committed/fresh-verifier sequence in reverse and reaches
`restored_baseline` only at index zero. `recover-forward` and
`recover-rollback` classify an interrupted boundary with fresh verifiers. From
an intent state, recovery retries the method only when its primary verifier is
false and the opposite verifier proves the clean starting state. A
committed-unverified method is never rerun. If neither verifier succeeds, the
journal durably enters `forward_ambiguous_partial_ddl` or
`rollback_ambiguous_partial_ddl`; no migration method is eligible from either
quarantine state. After an externally reviewed repair, `reclassify-ambiguity`
runs both signed verifiers and no mutation method. It leaves the quarantine in
place if neither succeeds and refuses if both succeed. `abort-forward`
first accepts an already restored state or explicitly attempts the signed
inverse without ever treating a missing ledger row as proof that DDL did not
partially commit.

Advancement requires the two literal operator acknowledgments shown below.
They are prerequisites, not independent proof that external serving or
uncooperative SQL writers stopped. The complete authenticated candidate stage
is sealed read-only before candidate code loads. The fixed
`storage/.source-migration-worker-request` is created exclusively as a private
single-link file, fsynced with its directory, read back exactly, and bound to
the exact journal SHA-256 and lease-token MAC. Each non-root Linux worker owns
the separate connection-scoped
`adult_core_journaled_migration_worker_v1` MySQL mutex for its lifetime. A
verified `/proc/self/fd` inventory replaces every inherited descriptor above
stderr with `/dev/null` before exec, so the child cannot retain the parent's
PDO/provisioning socket or local source-request flock. The
two-way startup handshake reports readiness only after mutex ownership, and
candidate code cannot load until the same parent sends `GO` and closes the
authorization pipe. Parent loss before that release makes the child exit
without executing a method. A
new parent first proves that mutex is free; it cannot classify or delete an
orphan request while the prior child is still running. After worker exit it
authenticates the retained request against the exact current journal before a
durable unlink. Candidate dependencies never load in the parent.

Real MySQL 8 and MariaDB 10.11 integration uses a signed fixture that pauses
inside the candidate method only after forward or inverse SQL and ledger
changes have committed. It kills the CLI parent while the independently
locked child remains alive, requires immediate recovery to fail for the exact
active-worker reason, then recovers from the authenticated orphan request and
fresh verifier after that child exits. Both directions finish at the exact
baseline ledger/table inventory before cancellation.

`cancel` removes a still-clean prepared receipt or a receipt whose signed
rollback verifier, ledger prefix and exact baseline ledger/table inventory all
prove `restored_baseline`. The source journal and maintenance marker remain
active and must be handled separately.
Any file, directory, symlink, malformed data, or interrupted receipt at the
migration-journal or fixed worker-request path blocks HTTP, Pro receipt
admission, source-maintenance exit, lease release, backup eligibility, and
overlapping console recovery. Management/inspection refuses the worker marker;
only authenticated advancement recovery may remove it.

## Coordinated source phase

`inspect-source`, `forward-source-one`, and `rollback-source-one` must be run
from `previous-stage/scripts/source-migration-journal.php`. Reflection pins the
loaded migration coordinator, source journal and executable source operator to
that independently verified baseline stage. The source commands reauthenticate
both signed archives, the immutable source receipt, the MACed migration receipt,
the selected database, its exact verified migration prefix, the candidate
stage, owned maintenance, the local request lock and the cooperating database
mutex on every invocation.

Source advancement is denied unless the migration state is exactly
`all_forward_verified`, its index equals the complete ordered migration count,
and database execution remains authorized. Before each mutation, fresh isolated
workers rerun every signed forward postcondition; a crash-retained verifier
request is authenticated and recovered under the same child mutex rules before
retry. Each command applies one existing
plan-v3 source operation with VERSION last, completes the file and directory
fsync barriers, and then independently recognizes the resulting exact ordered
prefix. No second mutable source cursor is needed: after process loss the two
authenticated journals plus installed signed bytes identify the next operation.
The exact candidate endpoint is reported as
`candidate_activated_under_maintenance: true`; this is not permission to serve.
Repeating the matching forward action at the exact candidate or rollback action
at the exact baseline reruns the fresh database verifiers and succeeds as an
explicit no-source-write endpoint classification, so loss after the final file
operation does not require guessing whether it committed.

Rollback ordering is deliberately asymmetric. Candidate database migrations
remain in place while source is reversed one operation at a time. Database
rollback cannot begin until installed source is again the exact signed baseline.
Only after source restoration may `rollback-one` return the database to
`restored_baseline`, and only the existing cancellation rules may then remove
the migration receipt. Both source endpoints retain the source receipt and
maintenance marker.

## Exact-candidate finalization handoff

`begin-candidate-finalization`, `release-candidate-source-receipt`, and
`finalize-candidate` must also run from the independently verified previous
stage. They require the three stop acknowledgments plus the literal
`I_CONFIRM_EXACT_CANDIDATE_FINALIZATION`. Each invocation reacquires the local
request and database mutexes, reauthenticates both release archives and stages,
requires the exact complete candidate source, validates the migration journal,
and reruns every signed database forward verifier.

The durable order is:

1. transition the migration journal to `candidate_finalization_intent`;
2. atomically publish and fsync the lease-MACed
   `storage/.source-candidate-finalized` handoff;
3. durably remove the exact authenticated source journal;
4. transition to `candidate_source_receipt_released`;
5. durably remove the migration journal.

The completion handoff, normal HTTP maintenance marker and private lease remain.
The handoff blocks HTTP readiness, Pro receipt admission, lease release and
overlapping recovery even after both journals are gone. Explicit maintenance
exit removes the ordinary marker first and the completion handoff second. If a
process dies between those removals, the handoff keeps the installation in
source maintenance and the matching lease can resume the exit. A completion
receipt is not owner, publication, source-activation or production authorization.

Finalize all three boundaries in one invocation only after independent review:

```sh
php /srv/stages/previous/scripts/source-migration-journal.php finalize-candidate \
  /srv/adult-core /srv/adult-core-coordination \
  /srv/stages/previous /srv/stages/candidate \
  previous.zip previous.manifest.json previous.sig \
  candidate.zip candidate.manifest.json candidate.sig publisher.pem \
  I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED \
  I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED \
  I_ACKNOWLEDGE_PRO_WORKERS_STOPPED \
  I_CONFIRM_EXACT_CANDIDATE_FINALIZATION \
  < /run/secrets/source-lease-token
```

Example (all detached inputs and the token file must be owner-private):

```sh
php scripts/source-migration-journal.php prepare \
  /srv/adult-core /srv/adult-core-coordination \
  /srv/stages/previous /srv/stages/candidate \
  previous.zip previous.manifest.json previous.sig \
  candidate.zip candidate.manifest.json candidate.sig publisher.pem \
  < /run/secrets/source-lease-token
```

Advance one migration after the operator has separately stopped source serving
and database writers:

```sh
php scripts/source-migration-journal.php forward-one \
  /srv/adult-core /srv/adult-core-coordination \
  /srv/stages/previous /srv/stages/candidate \
  previous.zip previous.manifest.json previous.sig \
  candidate.zip candidate.manifest.json candidate.sig publisher.pem \
  I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED \
  I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED \
  < /run/secrets/source-lease-token
```

Advance one signed source operation only after all migrations are verified and
the operator has separately stopped source serving, database writers and Pro
workers:

```sh
php /srv/stages/previous/scripts/source-migration-journal.php forward-source-one \
  /srv/adult-core /srv/adult-core-coordination \
  /srv/stages/previous /srv/stages/candidate \
  previous.zip previous.manifest.json previous.sig \
  candidate.zip candidate.manifest.json candidate.sig publisher.pem \
  I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED \
  I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED \
  I_ACKNOWLEDGE_PRO_WORKERS_STOPPED \
  < /run/secrets/source-lease-token
```

This proves the repository's separate before-worker and live-child parent-loss
boundaries plus a fail-closed partial-DDL quarantine; it does not close Gate 9.
The shipped operator procedure in `PARTIAL_DDL_RECOVERY.md` requires preserved
evidence, isolated rehearsal and two-person approval before any external repair,
but the software cannot certify that review. No committed-unverified method is
automatically retried. Separate OS identity/network confinement, independent
writer/worker quiescence, storage power-loss behavior, independently witnessed
maintenance exit/cutover, real cPanel/VPS restore and partial-DDL drills, and independent
operational certification remain unproven. The coordinated source state machine
is internal development evidence only; Gate 9 remains open.
