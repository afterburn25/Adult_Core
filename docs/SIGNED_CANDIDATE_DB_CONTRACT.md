# Publisher-signed candidate database contract review

Adult Core includes `src/Database/release-schema-contract.json` and `src/Database/release-migration-registry.json` inside **one** Lite/Pro source ZIP. The detached publisher signature authenticates both declarations and every mapped implementation source. They are **not migration execution authority** and do not grant production update permission.

## Offline read-only comparison

```sh
php scripts/review-candidate-schema.php \
  /private/previous.zip /private/previous.manifest.json /private/previous.sig \
  /private/candidate.zip /private/candidate.manifest.json /private/candidate.sig \
  /private/pinned-publisher-public.pem
```

Supply **two separately authenticated source archives** and a *previously pinned* publisher public key, never a key downloaded from the same untrusted release. The command checks both complete ZIP inventories with their independent signed manifests, requires a strictly newer candidate version, and verifies that both ZIPs contain a valid versioned `src/Database/release-schema-contract.json`. This file is runtime source, not a customer-controlled config, and must not be edited on installed sites.

The initial publisher declaration is:

```json
{
  "format": "adult-core-db-contract-v1",
  "family": "adult-core-mysql",
  "revision": 1,
  "declared_migrations": []
}
```

The current development contract is revision 9 and declares the append-only sequence `m23_creator_private_media_intake_v1`, `m24_creator_takedown_cases_v1`, `m25_signed_media_scan_publication_v1`, `m26_creator_private_video_intake_v1`, `m27_creator_video_job_claims_v1`, `m28_creator_video_processing_results_v1`, `m29_creator_video_scan_review_v1`, and `m30_creator_video_delivery_registration_v1`. This declaration forces manual compatibility review; it does not execute any migration or authorize source activation.

For a future version that **introduces schema migrations**, the maintainer must increase `revision` and append unique migration IDs in `declared_migrations` without deleting or rewriting earlier entries. The read-only reviewer rejects rollback of the declared revision, reordering/removing previous migration IDs, malformed IDs, unknown fields, forged signatures, tampered ZIP contents, and missing declarations. It returns only metadata, changed core PHP paths and safe migration IDs—never customer data.

The migration registry lists the same IDs in the same order. Each entry binds `path`, `class`, canonical-LF `sha256` and a public-static `forward` method. The signed archive manifest separately authenticates the exact packaged bytes, while the canonical digest keeps implementation identity stable across publisher checkout line-ending policies. Historical entries may describe already-deployed forward-only migrations, but their mapping cannot change after registry adoption. Every candidate-only entry must also bind public-static `verify_forward`, `rollback` and `verify_rollback` methods. The reviewer reads and tokenizes the exact authenticated PHP without loading candidate code. Missing or duplicate paths, digest mismatch, absent methods and historical mapping rewrites are refused.

These read-only checks establish implementation identity, not correct behavior. The separate `DisposableMigrationRehearsal` maintainer path may execute candidate-only protocols against an explicitly confirmed, name-restricted disposable MySQL/MariaDB database. It reauthenticates this plan and the installed baseline ledger, privately stages and re-verifies the complete signed candidate source inventory, and runs each `(PDO): void` phase in a bounded child process whose dependencies come only from that stage. Non-root Linux children must prove no-new-privileges, empty inheritable/permitted/effective/ambient capability sets, a read-only candidate stage, disabled PHP process/write/socket/FFI/URL primitives and post-connect candidate-stage-only filesystem scope before candidate code loads; bounding-set elimination remains false. The trusted parent holds the cooperating database mutex and requires a bounded complete database-state digest to return exactly to baseline. A second cycle expects the final forward child to exit after its method/ledger commit and requires fresh rollback workers to restore the exact baseline. Its report distinguishes those hardened properties and verified worker-process interruption recovery from false complete OS sandbox, power-loss, independent writer quiescence, source activation and production readiness claims.

Any declaration change, changed schema-related PHP implementation, or changed application PHP code forces `manual_database_compatibility_review_required: true`. Application PHP includes additions, modifications and removals under `src/`, `public/` and `install/`, including the front controller, router and installer. Changes to `public/.htaccess` also require review because they may alter execution routing. Even CSS-only candidates retain `candidate_schema_compatibility_verified: false`, `migrations_executed: false`, `source_activation_authorized: false`, and `production_ready: false`, because publisher declarations cannot prove there is no dynamic SQL or external worker drift.

## Compare against the installed database

`SignedCandidateDbContract::inspectInstalled($root, $pdo, ...)` also invokes the existing signed installed-edition and MySQL/MariaDB migration-ledger auditor, checks that local `VERSION` agrees with the signed previous release, and refuses when any baseline-declared migration ID is absent from the actual database. This **does not** prove that every live source byte matches the prior signed ZIP: run the separate `SourceUpdatePreflight` and private signed stage verifier for that evidence.

The installed audit now re-reads the complete version/**applied_at** ledger and compares a deterministic SHA-256 against its first validated snapshot, refusing changed intermediate records even when the total record count is unchanged. It also **refuses a candidate-only migration ID that is already present in the active database**, because this can indicate a partially applied upgrade or mismatched source. The operator must investigate and use an independently reviewed recovery path; the checker never auto-deletes migration records. These two SELECT-only reads are **not** a persistent transaction, global writer lock, database migration compatibility proof, or authorization to activate source files.

Tests: `php tests/signed_candidate_db_contract_tests.php` uses disposable signed ZIPs and negative forgery cases; `tests/mysql_install.php` checks actual disposable MySQL 8 and MariaDB 10.11 migrations, missing baseline IDs, candidate additions and proper database fixture cleanup.

The durable migration journal now coordinates a verified complete migration prefix with one-operation signed source forward/inverse under retained maintenance. **Still not implemented or accepted:** separate-identity/network confinement and independently certified OS sandboxing, storage power-loss/crash-safe recovery, independent database/source/Pro-worker drain, safe externally witnessed reopen, production rollback drills, independent recovery review, and cPanel/VPS acceptance. SQL DDL usually auto-commits; **do not cut over a production database from a disposable rehearsal**. All ten release gates remain open.
