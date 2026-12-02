# Signed migration activation journal

`scripts/source-migration-journal.php` creates, inspects, or cancels a durable
intent receipt for a migration-bearing signed source transition. It is a
pre-execution recovery anchor, not a migration runner.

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

`inspect` reconstructs the signed plan and clean ledger under the same locks
and accepts only the original receipt. `cancel` has the same checks and
removes only a still-clean `prepared_no_database_writes` receipt. The source
journal and maintenance marker remain active and must be handled separately.
Any file, directory, symlink, malformed data, or interrupted receipt at the
migration-journal path blocks HTTP, Pro receipt admission, source-maintenance
exit, lease release, backup eligibility, and overlapping console recovery.

Example (all detached inputs and the token file must be owner-private):

```sh
php scripts/source-migration-journal.php prepare \
  /srv/adult-core /srv/adult-core-coordination \
  /srv/stages/previous /srv/stages/candidate \
  previous.zip previous.manifest.json previous.sig \
  candidate.zip candidate.manifest.json candidate.sig publisher.pem \
  < /run/secrets/source-lease-token
```

This state never loads candidate PHP, executes SQL, advances a migration
index, authorizes source activation, or proves unrelated SQL writers stopped.
Before a future live executor calls any auto-committing method, it must
durably advance the receipt to an explicit in-progress recovery state and be
able to classify the result with a fresh authenticated verifier. Ledger
absence alone is not proof that partial DDL is absent. Production crash and
power-loss rollback, independent writer/worker quiescence, real-host drills,
and owner authorization therefore remain open under Gate 9.
