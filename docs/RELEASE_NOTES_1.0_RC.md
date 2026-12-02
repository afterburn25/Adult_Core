# Adult Core 1.0 release-candidate notes — draft

The private installable staging candidate is `1.0.0-beta.1`; see `docs/RELEASE_NOTES_1.0.0-BETA.1.md`. This file remains the future stable/RC note destination and does not relabel the beta as a stable 1.0 candidate.

There is no authorized Adult Core 1.0 release candidate yet. The repository version is a private beta prerelease and all ten commercial acceptance gates remain open. This file is the maintained candidate-note destination so the eventual exact signed candidate can ship one complete, reviewable note rather than reconstructing history at authorization time.

## Candidate scope

- One self-hosted universal package; a verified Cajun Web Pro license selects Lite/shared-hosting or Pro/VPS behavior.
- Guarded browser installation, physical installer cleanup, private configuration and signed installation identity.
- Administrator/member authentication, MFA, tiers, pages, Design Studio layouts, local creators, moderation and fail-closed protected media workflows.
- Provider-neutral verification, billing and delivery ledgers that remain default-off until approved adapters and real acceptance exist.
- Pro video intake/processing/review/registration/delivery foundations with supervised-worker and private-storage boundaries.
- Signed static packages and a constrained Pro guest protocol whose production confinement is still an open gate.
- Encrypted backup/restore, signed source/runtime transition evidence, coordinated migration-bearing source forward/inverse, durable migration interruption/quarantine, and crash-resumable exact-candidate finalization under retained maintenance.
- A full source/install ZIP plus a separately signed runtime-only upgrade ZIP derived from that exact signed source package.
- A deterministic top-level signed evidence manifest binding both artifact quartets, exact source commit, publisher-key fingerprint, required documentation and the raw ten-gate matrix without granting owner or publication authorization.
- A private ten-gate commercial acceptance verifier binding distinct policy-pinned reviewer receipts and structured evidence digests to a candidate deterministically derived from the authenticated release set, plus one final command requiring those receipts and the signed zero-open matrix together while keeping owner, publication and production authorization false.

## Required before these notes can become final

The exact candidate must have 10/10 genuine policy-pinned gate receipts in the private format described by `docs/COMMERCIAL_ACCEPTANCE_SET.md`, corresponding deliberate gate-state review in `docs/RELEASE_GATES.md`, real Lite and Pro host evidence, approved provider and merchant lifecycles, independent legal/security/accessibility/operations review, complete backup/update/rollback drills, public-key custody and release-channel approval, and explicit release-owner authorization. Until then, do not rename the development version to `1.0.0`, publish the artifacts, enable live commerce or providers, or describe the software as production-ready.

Detailed development history remains in `docs/CHANGELOG.md`; the final note must cite the authorized commit, artifact hashes, artifact and top-level signed manifests, acceptance receipt identities, supported upgrade baseline and known limitations.
