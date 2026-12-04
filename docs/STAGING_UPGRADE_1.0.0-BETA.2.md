# Adult Core 1.0.0-beta.2 staging upgrade from beta.1

The upgrade ZIP contains only `VERSION`, `src/**`, `public/**`, `config/editions/**`, the four fixed installed creator-video worker commands, the three encrypted remote-backup transfer/retrieval/monitor commands and the two systemd unit templates, authenticated from the same signed beta.2 universal source package. It excludes the browser installer, customer configuration/storage, tests, general maintainer/build/signing tools, documentation, themes, modules and private data. This exact allowlist makes the beta.2 alert, deployment/rollback and remote-recovery/monitor runtime available to a preserved beta.1 installation without turning `scripts/**` into a general upgrade channel.

This artifact is reviewable staging upgrade material, not a push-button updater or production authorization. Gate 9 remains open for real-host quiescence, migration/cutover, power-loss, rollback and independently witnessed reopen evidence.

## Before staging

1. Use a clone of an installed `1.0.0-beta.1` site, never production.
2. Retain the exact preserved signed beta.1 release set, a separately verified encrypted site/database backup and a clean restoration target.
3. Authenticate both beta.1 predecessor and beta.2 candidate source packages and verify the beta.2 source/upgrade pair with their exact release-set signature and pinned staging public key.
4. Confirm the predecessor reports `1.0.0-beta.1`, the candidate reports `1.0.0-beta.2`, all source commits match recorded evidence and the upgrade is the exact candidate runtime subset.
5. Review `docs/SIGNED_RUNTIME_TRANSITION.md`, `docs/PARTIAL_DDL_RECOVERY.md`, `docs/MIGRATION_ACTIVATION_JOURNAL.md` and the signed database contract before any source change.

## Controlled staging procedure

1. Stop external serving and independent writers/workers using host controls. Application maintenance markers are cooperating safeguards, not proof of full quiescence.
2. Acquire the source-operation lease and retain its private token outside logs.
3. Enter source HTTP maintenance and request/drain the Pro worker where applicable. Verify supervisor, database and remote writers are independently stopped.
4. Stage and reverify both exact predecessor and candidate source. Run transition preflight, signed database-contract review and the disposable forward/inverse rehearsal against an isolated restore.
5. Use only the authenticated journal/coordinator paths. Never manually replace files, edit/delete recovery markers, skip VERSION-last ordering or bypass an ambiguous partial-DDL state.
6. Apply the additive Admin Setup migrations only through the installed administrator flow after source activation reaches its documented checkpoint.
7. Verify installed source and migration ledger include m36, then exercise administrator/member routes, known-password rotation and MFA-bound forgotten-password recovery through configured email. Confirm the emailed link is insufficient without a pre-enrolled authenticator or unused recovery code and that success revokes old sessions. Verify license edition/term, Lite denial, Pro worker/storage state, backups and empty-target restoration before explicit staging reopen.

## Preservation and rollback

- Preserve license keys, signed receipts, domain binding, database rows, customer configuration, storage, packages and content.
- Keep beta.1 signed source and rollback evidence immutable. Beta.2 must never replace the beta.1 draft or artifacts.
- A same-edition key replacement may change `once`/`month`/`year` but does not cancel a predecessor recurring agreement.
- On any uncertain source, database, license, provider or worker state, keep the site closed and preserve the journal/evidence for review.

Do not use this beta upgrade on production, enable live commerce/providers or infer that successful staging closes a commercial gate.
