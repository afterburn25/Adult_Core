# Adult Core 1.0.0-beta.5 staging upgrade from beta.4

The signed runtime-only ZIP is derived from the exact beta.5 universal package. It excludes the browser installer, customer configuration/storage, mutable packages, tests, workflows, general build/signing tools and private data. An upgraded beta.4 site does not rerun the installer; the upgraded runtime retains the existing signed installation identity and customer data while adding the member account dashboard.

Use only an isolated beta.4 clone with authenticated beta.4/beta.5 release sets and a separately verified encrypted backup. Stop serving and independent writers/workers with host controls, follow the documented lease/maintenance/staging/transition/database/recovery procedures, require VERSION-last activation, and verify exact installed source plus preserved configuration/storage/packages before reopening staging. Confirm existing member accounts and history persist before exercising the new dashboard.

On any uncertain source, database, license, package or worker state, keep the site closed and preserve evidence. This artifact is not a production updater and closes no gate.
