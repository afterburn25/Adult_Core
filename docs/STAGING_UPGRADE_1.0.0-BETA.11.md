# Adult Core 1.0.0-beta.11 staging upgrade from beta.7

Beta.7 is the last preserved signed staging package before this consolidated candidate. No separate beta.8, beta.9 or beta.10 package is implied. The signed runtime-only ZIP is derived from the exact beta.11 universal package and excludes the browser installer, customer configuration/storage, mutable packages, tests, workflows, general build/signing tools and private data.

Use only an isolated beta.7 clone with authenticated beta.7 and beta.11 release sets plus a separately verified encrypted backup. Stop serving and stop independent writers/workers with host controls. Follow the documented lease, maintenance, staging, transition, database and recovery procedures; require VERSION-last activation; and verify exact installed source plus preserved configuration, storage and packages before reopening staging.

After activation, verify existing administrators, members, content, moderation state, entitlements, private media, draft/published designs, signed package generations and backup archives are unchanged. Then exercise the beta.11 layer controls, non-active Professional Theme previews, read-only content library and disabled membership-plan draft wizard. Confirm Lite still requires no background daemon and that Pro services restart only under the documented supervisor configuration.

On any uncertain source, database, license, package, entitlement, media, worker or recovery state, keep the site closed and preserve evidence. This artifact is not a production updater and closes no commercial gate.
