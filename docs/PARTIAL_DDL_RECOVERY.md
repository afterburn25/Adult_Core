# Partial-DDL quarantine and reviewed recovery

MySQL and MariaDB DDL may auto-commit. A killed migration can therefore leave
a state in which neither the signed forward verifier nor the signed rollback
verifier succeeds. Adult Core treats that result as an incident, not as an
invitation to retry SQL.

`recover-forward` and `recover-rollback` run both signed verifiers in fresh,
bounded workers. If both refuse, the existing authenticated migration journal
is durably changed to `forward_ambiguous_partial_ddl` or
`rollback_ambiguous_partial_ddl`. The journal remains mode 0600, token-MACed,
bound to the exact signed plan and source journal, and blocks HTTP, Pro intake,
maintenance exit, lease release and source activation. No migration or
rollback method is run while this state is current.

## Required operator procedure

1. Keep the source-operation lease, maintenance marker, migration journal,
   candidate stage and any worker request in place. Do not rename, edit or
   delete a recovery marker and do not activate either source release.
2. Extend containment beyond the application acknowledgments: stop the public
   web edge, PHP workers, schedulers, Pro supervisors and every database writer;
   independently verify those stops at the host, process and database layers.
3. Assign an incident identifier. Capture the `inspect` JSON, exact release and
   manifest hashes, journal hash, database/server versions, binary-log position,
   database error log, affected objects' `SHOW CREATE` output, bounded affected
   rows, grants, and a storage/provider snapshot. Store the evidence outside the
   site root under the organization's incident-retention policy. Never put
   customer rows, credentials or the lease token in a ticket or repository.
4. Restore a copy of the captured database into an isolated disposable host.
   A database specialist must identify the exact difference from both signed
   postconditions and write a migration-specific repair or verified full-restore
   plan. Rehearse it on the copy. Generic retries, manual ledger-only edits and
   deleting an unexpected table are not acceptable plans.
5. Obtain recorded approval from both the release owner and an independent
   database reviewer. The record must bind the incident, journal SHA-256,
   candidate release, captured snapshot, proposed terminal postcondition and
   exact reviewed repair commands. Adult Core does not create this approval.
6. Under the independently verified stop, take a fresh snapshot and perform
   only the approved repair or restore. Retain the before/after database and
   provider evidence.
7. Run `reclassify-ambiguity` with the same authenticated inputs and explicit
   stopped-serving/writer acknowledgments. This action executes both signed
   verifiers and no migration or rollback method. Exactly one postcondition
   must succeed. If neither succeeds, the quarantine remains. If both succeed,
   the command refuses because the signed protocol is contradictory.
8. Continue the ordinary journal flow only after verifier-only
   reclassification. Reopen service only after all source, database, backup,
   worker and independent acceptance requirements have separately passed.

Example after an approved repair has already been completed:

```sh
php scripts/source-migration-journal.php reclassify-ambiguity \
  /srv/adult-core /srv/adult-core-coordination \
  /srv/stages/previous /srv/stages/candidate \
  previous.zip previous.manifest.json previous.sig \
  candidate.zip candidate.manifest.json candidate.sig publisher.pem \
  I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED \
  I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED \
  < /run/secrets/source-lease-token
```

The repository tests only synthesize partial DDL on disposable MySQL 8 and
MariaDB 10.11, verify durable quarantine, and model an external repair before
verifier-only reclassification. They do not approve a repair plan, prove real
writer quiescence, exercise storage power loss, or certify a production host.
Gate 9 and all ten commercial gates remain open until real drills and
independent signoff exist.
