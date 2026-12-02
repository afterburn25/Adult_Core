# Adult Core 1.0.0-beta.1 staging upgrade

The upgrade ZIP contains only `VERSION`, `src/**`, `public/**`, and `config/editions/**` authenticated from the same signed universal source package. It excludes the browser installer, customer configuration/storage, tests, maintainer documentation, themes, modules, and private data.

This artifact is reviewable upgrade material, not a push-button updater or production authorization. Gate 9 remains open for real-host quiescence, migration/cutover, power-loss, rollback and witnessed reopen evidence.

## Before staging

1. Use a cloned staging installation, not the production site.
2. Retain independently verified encrypted site/database backup evidence and the exact signed predecessor source package.
3. Verify the source and upgrade ZIP quartets together with `scripts/verify-release-set.php` and the separately pinned staging public key.
4. Confirm the reported version is `1.0.0-beta.1`, source commits match the supplied release evidence, signatures pass, and the upgrade is the exact runtime subset.
5. Review `docs/SIGNED_RUNTIME_TRANSITION.md`, `docs/PARTIAL_DDL_RECOVERY.md`, and the signed database contract before any source change.

## Controlled staging procedure

1. Stop external serving and independent writers/workers using host controls. Application maintenance markers are cooperating safeguards, not proof of full quiescence.
2. Acquire the source-operation lease and retain its private token outside logs.
3. Enter source HTTP maintenance and verify Pro receipt/worker admission is closed as applicable.
4. Stage and reverify both the predecessor and candidate signed source. Run the transition preflight and database-contract review.
5. Rehearse the exact forward and inverse transition against an isolated restore before touching the staging installation.
6. Use only the authenticated journal/coordinator paths documented by the repository. Never manually replace files, edit/delete recovery markers, skip VERSION-last ordering, or bypass an ambiguous partial-DDL state.
7. Verify installed source, migrations, license/edition/term, all six synthetic contract paths, administrator/member routes, backups, and restoration before an explicit staging reopen.

## Preservation requirements

- Preserve existing license keys, signed receipts, domain binding, database rows, customer configuration, storage, packages, and content.
- A same-edition key replacement may change `once`/`month`/`year` but does not cancel a predecessor recurring agreement.
- Lite-to-Pro remains the guarded in-place edition-upgrade workflow with its own backup acknowledgment and Pro capability checks.
- On any uncertain source, database, license, or provider state, keep the site closed and preserve the exact journal and evidence for review.

Do not use this beta upgrade on production, enable live commerce/providers, or infer that successful synthetic staging closes a commercial gate.
