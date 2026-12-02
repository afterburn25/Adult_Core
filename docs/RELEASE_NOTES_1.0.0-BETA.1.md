# Adult Core 1.0.0-beta.1 staging notes

This is a private, installable staging beta for commercial acceptance. It is not a public stable release, does not close any of the ten commercial gates, and does not authorize production deployment, live payments, adult-content publication, or live provider operations.

## Included scope

- One universal Lite/Pro installation package. The verified Cajun Web Pro license selects the edition; there is no separate Pro installer.
- Six preserved Adult Core software-license contracts: Lite and Pro with `once`, `month`, or `year` terms.
- Generic Cajun Web Pro monthly and annual subscription receipts, paid-through entitlement, renewal/restoration, expiration, cancellation, and same-edition term replacement behavior. Changing a key does not cancel a predecessor subscription.
- Guarded browser installation, private configuration, signed installation identity, administrator/member authentication, MFA, design, creator, moderation, protected-media, backup and source-transition foundations implemented in this exact source.
- Reproducible full source/install and runtime-only upgrade ZIPs with SHA-256 sidecars, type-bound signed manifests, detached signatures, exact source-commit binding, and a signed release-set evidence record.

## Staging boundaries

- No live Cajun Web Pro checkout, charge, recurring enrollment, renewal, cancellation, customer message, or key issuance is performed by the package build or its automated tests.
- The six-SKU issuer contract is exercised with synthetic or owner-authorized staging evidence only. Merchant sandbox and real-host acceptance remain Gate 1 work.
- The runtime-only upgrade ZIP is exact signed source material, not an automatic updater or permission to overwrite a live installation. Follow the staging upgrade instructions and retain rollback material.
- Provider adapters, real Lite/cPanel and Pro/VPS drills, independent security/privacy/legal/accessibility review, production key custody, publication approval, and all other open-gate evidence remain unfinished.

## Package set

- `adult-core-1.0.0-beta.1.zip` — universal full installation/source package.
- `adult-core-1.0.0-beta.1-upgrade.zip` — authenticated runtime-only subset.
- One SHA-256 sidecar, signed JSON manifest, and detached signature for each ZIP.
- Private staging public-key file/fingerprint, raw ten-gate matrix, signed release-set manifest/signature, and this documentation.

The exact commit, hashes, signer fingerprint, automated results, and unresolved external dependencies must accompany the private owner download. Do not rename these artifacts or describe them as `1.0.0` stable.
