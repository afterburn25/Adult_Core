# Adult Core 1.0.0-beta.3 staging upgrade from beta.2

The upgrade ZIP is derived from the authenticated beta.3 universal package and contains only the reviewed runtime allowlist: `VERSION`, `src/**`, `public/**`, `config/editions/**`, fixed installed Pro worker/remote-backup commands and reviewed service templates. It excludes the browser installer, customer configuration/storage, tests, general build/signing tools, documentation, mutable themes/modules and private data.

This is reviewable staging material, not a push-button production updater or deployment authorization. Gate 9 and all other gates remain open.

## Controlled staging use

1. Use an isolated clone of a signed beta.2 installation and retain the exact beta.2 and beta.3 release sets plus a separately verified encrypted backup.
2. Authenticate both source packages and verify the beta.3 source/upgrade release set and exact commits.
3. Stop external serving and independent database/worker writers using host controls; application maintenance markers alone are not proof of full quiescence.
4. Use the documented source-operation lease, maintenance, staging, transition, signed database-contract and recovery procedures. Never manually replace files or delete recovery markers.
5. Verify `VERSION` advances last to `1.0.0-beta.3`, installed source matches the signed candidate and customer configuration/storage/packages remain unchanged.
6. Exercise the authenticated visual builder starter gallery and regression routes before explicit staging reopen. The new starters remain private drafts until separately saved and published.

On any uncertain source, database, license, package, provider or worker state, keep the site closed and preserve evidence for review. Do not use this upgrade on production or infer that a successful staging rehearsal closes a commercial gate.
