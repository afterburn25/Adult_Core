# Architecture — one core, two installation profiles

## Model

- `lite`: minimum capabilities verified on compatible PHP/MySQL shared hosting.
- `pro`: all Lite capabilities plus an authenticated, local Pro service check.
- `EditionSelector` uses `config/editions/*.json` and `HostInspector` capabilities. A VPS without the provisioned Pro service qualifies only for Lite when Lite checks pass.
- Pro service downtime after a completed installation will eventually degrade affected Pro modules, **not silently downgrade the persisted edition**.

## Public Professional Theme presentation

The anonymous public renderer recognizes Home, Galleries, Videos, About, Updates, Membership, Contact and the signed legal/safety page. Fixed privacy, terms, support, legal-safety and report-content slugs map to that last role. Six stable IDs select distinct, immutable core-owned component catalogs; unknown signed themes receive a neutral core foundation. Public-default package backgrounds use logical `/theme-asset/` keys. Published local cutouts use an exact-role route that rechecks the immutable snapshot and `public_ok` before private-disk delivery. Placement CSS is generated from bounded numbers; effects map to fixed core classes. Demo assets, draft state, caller paths, publisher markup and package templates/prices are outside this boundary. Credential/member pages remain protected core shells and consume only an allowlisted core identity after active signed-generation verification—never package CSS, artwork, customization or markup.

## Installation and routing boundary

- Top-level `install/` is **outside** `public/` and holds installation-only code. `public/index.php` includes `install/index.php` only when setup is incomplete.
- The installer commits completion to private `storage/install-state.json` only after successful database migrations/admin bootstrap.
- The `InstallationGate` blocks both public and admin until the marker is valid **and** the install directory has been manually deleted. Removing the directory early leaves the site blocked.
- M3 administrator routes are handled by `src/Http/AdminController.php`, using `src/Auth/AdminAccounts.php` for MySQL credential and live role verification and `src/Auth/AdminSession.php` for hardened private sessions.
- See `docs/INSTALLATION_LIFECYCLE.md` for exact statuses and HTTP behavior. The public membership site remains a 503 placeholder; admin login and read-only dashboard are implemented but lack local real-MySQL verification.

## Module manifest model

Each `modules/<slug>/module.json` declares `id`, `version`, `minimum_core_version`, `editions`, `required_capabilities`, and `dependencies`.

`ModuleCompatibility` returns reasons for rejection and `assertInstallable()` refuses missing requirements. Package signatures, safe upload/unpack, runtime module loader and actual installation are future milestones. **Do not execute arbitrary uploaded PHP based on a manifest alone.**

## Pro service prototype

`ProAgentClient` probes a fixed loopback address `127.0.0.1:8787` using a configured bearer token, and checks service identifier, API version, health and an allowlist of capabilities. A demo agent is provided in `scripts/pro-agent-demo.py` solely for local validation. It does not transcode videos or provide streaming.

Supply the token through `AFTERBURN_PRO_AGENT_TOKEN` or keep it in the private
`config/pro-agent-secret.php` fallback. The fallback must be a readable,
single-link owner-only file (mode 0600) in a real `config/` directory that
denies group and other writes. The capability check withholds Pro readiness
when file custody fails.

## Safety boundaries

- No privileged shell commands from browser input.
- No private config, database passwords or agent tokens inside the document root or repository.
- The public front controller enforces the installation gate before dispatching any administrator route. Future PHP entry points and API controllers must also enforce it.
- Adult-content services require age verification, consent/performer records, reporting, takedowns, and approved payment processing before public launch.

## M4 signed package management (partial)

`src/Package/PackageVerifier.php` reads signed data-only ZIPs via PHP Phar ZIP, checks operator-allowlisted public publisher signatures and hashes of every asset, and rejects executable payloads. `PackageStore.php` publishes verified packages to private `storage/packages/` using a file lock and atomic registry. The `/admin/packages` admin route performs upload/enable/disable with M3 session, role and CSRF protection. `isRunnable` denies runtime use when edition, capabilities, signature or transitive dependencies are invalid. A selected compatible theme serves only its freshly verified signed CSS through `/theme.css`; manager-only `/admin/theme-preview` can inspect a disabled compatible theme without changing registry state. Theme CSS is never loaded on administrator or member control surfaces, and uploaded PHP/JavaScript/templates never execute. See `docs/PACKAGES.md`.

An optional signed theme-blueprint v1 declaration adds only inert `payload/theme.json` data. Its exact page, slot, asset-reference, responsive-transform, layer and effect schema is rechecked during archive inspection and installed-generation verification. Referenced artwork must also pass decoded MIME/dimension rules, and creator cutouts require actual PNG/WebP transparency. Exact object references distinguish public defaults from preview-only demo creator cutouts; demo assets are absent from the public catalog and use fixed `demo-` keys only for authenticated preview. The runtime derives logical keys from the verified blueprint and serves only the same in-memory bytes whose signed hash was just rechecked; active public GET/HEAD and authenticated preview never accept package paths. This creates no renderer, upload, persistence or executable authority, and legacy/asset-empty themes resolve no artwork.
