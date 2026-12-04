# Adult Core 1.0.0-beta.7 staging upgrade from beta.6

The signed runtime-only ZIP is derived from the exact beta.7 universal package. It excludes the browser installer, customer configuration/storage, mutable packages, tests, workflows, general build/signing tools and private data. An upgraded beta.6 site does not rerun the installer; the upgraded runtime retains the existing signed installation identity and customer data while adding the beta.7 visible workspaces.

Use only an isolated beta.6 clone with authenticated beta.6/beta.7 release sets and a separately verified encrypted backup. Stop serving and independent writers/workers with host controls, follow the documented lease/maintenance/staging/transition/database/recovery procedures, require VERSION-last activation, and verify exact installed source plus preserved configuration/storage/packages before reopening staging. Confirm existing accounts, content, draft/published styles, signed package state and private archives persist before exercising brand recipes, guided administration, add-on configuration and library discovery.

On any uncertain source, database, license, package, entitlement or worker state, keep the site closed and preserve evidence. This artifact is not a production updater and closes no gate.
