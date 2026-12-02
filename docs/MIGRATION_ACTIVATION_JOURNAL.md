# Signed migration activation journal

`scripts/source-migration-journal.php` creates, inspects and advances a durable
receipt for a migration-bearing signed source transition. It executes exactly
one authenticated forward or rollback boundary per command while retaining
maintenance and both journals; it never activates source.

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
`forward-one` durably publishes `forward_intent_recorded` before launching the
bounded worker, then `forward_committed_unverified` before launching a fresh
verification-only worker. Only successful verification advances the index to
`forward_verified` or `all_forward_verified`. `rollback-one` follows the same
intent/committed/fresh-verifier sequence in reverse and reaches
`restored_baseline` only at index zero. `recover-forward` and
`recover-rollback` classify an interrupted boundary with a fresh verifier;
`abort-forward` explicitly attempts the signed inverse without ever treating
a missing ledger row as proof that DDL did not partially commit.

Advancement requires the two literal operator acknowledgments shown below.
They are prerequisites, not independent proof that external serving or
uncooperative SQL writers stopped. The complete authenticated candidate stage
is sealed read-only before candidate code loads. Each non-root Linux worker
request is bound to the exact journal SHA-256 and a lease-token MAC; the parent
retains maintenance, request and database locks and re-verifies the stage and
journal around every worker. Candidate dependencies never load in the parent.

`cancel` removes a still-clean prepared receipt or a receipt whose signed
rollback verifier, ledger prefix and exact baseline ledger/table inventory all
prove `restored_baseline`. The source journal and maintenance marker remain
active and must be handled separately.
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

This closes the repository's missing durable pre/post-worker state advancement,
not Gate 9. A process loss may still leave an intent that requires explicit
classification or rollback, and no automated forward retry is allowed.
Separate OS identity/network confinement, independent writer/worker quiescence,
coordinated source activation, storage power-loss behavior, real cPanel/VPS
restore drills and independent operational certification remain unproven.
