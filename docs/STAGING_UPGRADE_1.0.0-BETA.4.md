# Adult Core 1.0.0-beta.4 staging upgrade from beta.3

The signed runtime-only ZIP is derived from the exact beta.4 universal package. It excludes the browser installer, customer configuration/storage, mutable packages, tests, workflows, general build/signing tools and private data. Because the guided installer is for fresh installation, an upgraded beta.3 site does not rerun it; the upgraded runtime retains the existing signed installation identity and customer data.

Use only an isolated beta.3 clone with authenticated beta.3/beta.4 release sets and a separately verified encrypted backup. Stop serving and independent writers/workers with host controls, follow the documented lease/maintenance/staging/transition/database/recovery procedures, require VERSION-last activation, and verify exact installed source plus preserved configuration/storage/packages before reopening staging.

On any uncertain source, database, license, package or worker state, keep the site closed and preserve evidence. This artifact is not a production updater and closes no gate.
