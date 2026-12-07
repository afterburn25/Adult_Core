# Signed add-ons and themes — Milestone 4

**Development feature, not a general PHP plugin sandbox.** Adult_Core M4 accepts **data-only** signed ZIP packages, stores them outside the web root, and records activation/selection. Signed data-only replacement, rollback, archive retention/removal and bounded information panels are implemented. A compatible selected theme can render its signed CSS on the public site, and a compatible installed theme can be privately previewed before activation. Adult Core **does not execute uploaded PHP/JavaScript/templates or provide a general native plugin runtime**. Do not describe these as working photo/video plugins or commercially accepted production themes.

The administrator catalog provides a read-only operational summary and bounded GET filters over the already authenticated package list. Search covers only the displayed package name, ID, publisher, version and type; type/status filters do not alter registry state or bypass compatibility checks. A package marked **Needs attention** remains fail-closed. Approved configurable modules distinguish **Setup required** (signed defaults, zero persisted revision) from **Configured** (an explicit local registry write), and link to a dedicated `/admin/packages/configure?id=…` workspace. That workspace accepts only the signed bounded enum schema and binds package ID, version, manifest digest and optimistic revision. It has no secret, URL, script or free-form field. All enable, update, permission, setting, rollback, retirement, removal and paid-license repair operations retain their existing POST, CSRF, signed-generation and authorization controls.

Beta.9 adds six release-bound Professional Theme source packs and responsive catalog previews. The marketplace is discovery only: it receives verified installed state from `PackageStore`, and actual activation/update/rollback remains in the existing signed package lifecycle. Optional signed `theme_catalog` metadata is strictly bounded, and theme CSS now rejects imports, URLs and legacy executable constructs. See `docs/PROFESSIONAL_THEMES.md` for exact catalog entries, offline signing and remaining external dependencies.

Those six catalog identifiers are reserved to publisher `adult-core-studio`. A correctly signed package from another configured trusted publisher cannot install, activate, preview, render, customize, update or roll back under a reserved ID. Existing mismatches are listed as blocked but remain explicitly disableable, archivable and removable; interrupted recovery may finish into a disabled quarantined state. The rule does not reserve unknown theme IDs, pin a version, embed a public key or change generic signature verification.

Beta.12 permits that signed metadata to bind exactly four local installed-package preview images: desktop, tablet, mobile and backgrounds-only. Each reference is an exact path plus SHA-256 that must equal the signed file descriptor and freshly verified bytes. The package manager serves only those closed variants to an authenticated manager with private no-store headers. Arbitrary paths/URLs, private Design Studio media, source-directory discovery, purchase grants and activation bypasses remain impossible. Packages without this optional field retain the core-owned catalog miniature.

The six version 1.6.0 publisher source packs include all four candidates under `payload/assets/previews/`, a distinct people-free active hero environment and bounded responsive creator defaults. Candidate creation deterministically inventories 15 payload files per theme, records each canonical creator-composition digest, refuses duplicate composition signatures, and refuses any preview digest that differs from its catalog reference, signed descriptor, provenance entry or decoded still-image bytes. Direct marketplace links expose each fixed variant only after the installed signed generation is freshly verified; source files alone never unlock those routes.

Beta.12 supports signed `theme-blueprint-v1` and `theme-blueprint-v2` declarations. Opted-in themes must sign `payload/theme.json`; admission and installed-generation checks require the matching document schema, exact bounded pages, typed slots, responsive transforms, layer/effect enums and signed local asset references. V2 additionally restricts every public page to closed profile, core component, variant, server text-token and core action vocabularies; protected sign-in/member pages remain sectionless. V2 may add only the fixed optional artwork roles documented in `THEME_ARTWORK_TOPOLOGY.md`; v1 retains its exact eleven roles. References may use the legacy local-path form or an exact object containing only `path`, `demo` and `public_default`. `demo=true` is valid only for a preview-only creator cutout; demo backgrounds and public-default demos fail closed. Referenced images are decoded, MIME/extension/dimensions must agree, and creator-cutout PNG/WebP bytes must contain actual transparency; this requires PHP GD with PNG/WebP decoding on hosts that install artwork-bearing themes. Runtime delivery derives fixed logical slot keys only after a fresh installed signature/hash/exact-file recheck. Unknown fields, caller paths, routes in package data, executable/template data and remote URLs are unrepresentable. A package without the declaration remains CSS-only, while an undeclared `theme.json` is refused. The six repository source packs use v2 packaged preview/public metadata but remain unsigned publisher inputs until authorized offline signing.

The bounded public presentation layer consumes only the seven anonymous marketing page declarations. Public-default background roles render through logical package keys; immutable published local cutouts render through an exact-role route with fresh active-generation and `public_ok` checks. Package demo cutouts cannot enter this catalog. Publisher templates, HTML, JavaScript, URLs and free-form placement CSS remain unsupported, and sign-in/member credential surfaces do not load the public presentation layer.

Theme package transitions and private m40 customization writes use one lock order: private package lock, then the selected database/theme mutex. Install and reinstall validate the signed target blueprint—including the empty CSS-only contract—against every retained draft, publication snapshot and history document before creating the package staging generation. Update, rollback, recovery and removal hold the same mutex through their journal/filesystem/registry commit. Removal retains customer customization rows by stable theme ID; a compatible reinstall preserves them exactly, while an incompatible target is refused before publication. Design Studio writes reverify the exact signed installed generation only after both locks are held, preventing a blueprint fetched before an update from authorizing a later stale save.

The Design Studio may show read-only Sign In and shared Global footer canvases beside those seven marketing pages, but they are not package roles. Sign In is inert core markup selected only by reverified stable theme identity and has no submission, credential data, package stylesheet or art. The footer reuses the existing private `GlobalVisualLayouts` document and manager-only no-store Design Studio asset route. Packages gain no new grammar, URL, slot, action or publication authority.

## Why these limits exist

Uploaded PHP plugins run with the same privileges as the website. Merely naming a plugin or disabling it in an admin panel does not sandbox its code. M4 therefore accepts only `.css`, `.json`, `.txt`, `.md`, `.png`, `.jpg`, `.jpeg`, and `.webp` under `payload/`; scripts, symlinks and unexpected archive entries are rejected. Additional sandboxing, API contracts, trust review and full upgrade/recovery procedures are prerequisites for executable extensions.

## Package format

```text
example.zip
├── package.json        # Exact signed JSON bytes (UTF-8)
├── package.sig         # Base64 of RSA/ECDSA SHA-256 signature over package.json bytes
└── payload/
    ├── readme.txt
    └── assets/theme.css
```

`package.json` fields:

```json
{
  "id": "example-addon",
  "name": "Example Add-on",
  "type": "module",
  "publisher": "example-author",
  "version": "1.0.0",
  "minimum_core_version": "0.1.0",
  "editions": ["lite", "pro"],
  "required_capabilities": ["fileinfo"],
  "dependencies": [],
  "files": [
    {"path": "readme.txt", "sha256": "<64-character lowercase SHA-256 hex>"}
  ]
}
```

For themes, change `type` to `theme`. The offline builder fills in the `files` array and checks file paths. Modules are accepted only when the installed edition, current capabilities, minimum core version, and **active** dependencies satisfy the manifest. Themes use the same compatibility contract; only one can be selected. Pro modules always refuse installation or activation on Lite.

The compatibility authority must match the root `VERSION` shipped in the same source release. The current private staging source is `1.0.0-beta.13`; PHP version ordering allows the six Professional Theme manifests requiring `0.8.6`, but continues to reject packages requiring stable `1.0.0` or later. Changing a fixture's signed minimum is not an acceptable substitute for updating and testing the shipped authority.

## Create a publisher key (maintainers, offline)

```sh
mkdir -p /secure/signing-keys
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out /secure/signing-keys/example-author-private.pem
openssl pkey -in /secure/signing-keys/example-author-private.pem -pubout -out example-author.pem
```

Store the **private key only on an offline trusted development machine**. Never upload or commit the private key. Gitignore is **not** a substitute for keeping it out of the project. Administrators explicitly install the corresponding **public** key into `config/trusted-publishers/example-author.pem` via hosting file manager / SSH. The installer **never auto-trusts** an uploaded key. Only publisher IDs with a matching trusted public key can install packages.

## Build, sign and assemble

```sh
# 1. Build a deterministic unsigned candidate without any key:
php scripts/build-signed-package.php candidate \
  examples/gallery-addon/manifest.json \
  examples/gallery-addon/payload \
  /secure/candidates/gallery-sample

# 2. On the authorized offline signer, sign the exact candidate manifest:
php scripts/build-signed-package.php sign \
  /secure/candidates/gallery-sample \
  /secure/signing-keys/example-author-private.pem \
  /secure/signatures/gallery-sample.sig

# 3. Assemble with the independently authenticated public key:
php scripts/build-signed-package.php assemble \
  /secure/candidates/gallery-sample \
  /secure/signatures/gallery-sample.sig \
  /secure/trusted-publishers \
  /tmp/gallery-sample.zip
```

The candidate directory is private handoff material, not an installable package. Its `candidate.json` is a deterministic non-authoritative receipt over the exact generated `package.json`; neither file asserts publisher trust. The signer reads an externally provisioned private key and emits only a detached signature. Assembly does not trust a key supplied beside that signature: `<trusted-publisher-directory>/<publisher>.pem` must have been authenticated out of band. It writes lexically ordered stored ZIP entries with the fixed 1980 timestamp and Unix 0644 mode, then closes and reopens the complete archive through `PackageVerifier::inspect()` before exclusive publication. Identical candidate bytes plus the identical detached signature produce an identical ZIP.

The unsigned candidate API is maintainer-only and intentionally unreachable from `PackageStore`. Installation, update, activation, preview and every installed-generation runtime check continue to require the publisher allowlist and a valid signature. The builder is excluded from customer source/install and runtime-upgrade archives. CI uses a disposable generated key only; it never receives a production publisher key or emits a commercial signature.

For the six fixed Professional Themes, an owner may manually dispatch `.github/workflows/export-theme-signing-candidates.yml` from an exact accepted `main` commit. It calls only the candidate operation, creates the complete set twice, compares every byte, and uploads one 30-day artifact containing six candidate directories, `candidate-set.json`, `SIGNING-INSTRUCTIONS.txt` and `SHA256SUMS.txt`. The set binds the exact Git commit/tree and every candidate file while stating `signed=false`, `installable=false`, `rights_approved=false` and `commercial_approval=false`. The workflow has read-only repository permission, uses no secret and rejects any signature, key, link or private-key boundary.

The repository is public, so this Actions artifact is not confidential and must not carry a production signature or signed commercial theme ZIP without separate publication authorization. Its Actions digest is only a transport identity. The authorized offline signer must reverify the internal checksums, complete rights review and use a separately protected private key; final assembly still requires an independently authenticated public key and a successful production `PackageVerifier::inspect()` pass.

In a *completed and cleaned-up* installation, sign in as an administrator and open `/admin/packages`. Upload the ZIP and click **Verify and install**; the package begins disabled. Verify prerequisites, then click **Enable**. The selected/active state is stored in `storage/packages/registry.json`. Uploaded files live under `storage/packages/modules/<id>` or `storage/packages/themes/<id>` and remain private.

The shared-host core doesn't require the optional `ext-zip`. Package upload uses PHP's bundled `PharData` ZIP reader; if `phar` is disabled, package installation is unavailable, but Lite can still install and operate without add-ons. Maximum compressed package size: **8 MiB**; max uncompressed payload: **16 MiB**; max individual entry: **4 MiB**; max files: **80**. Larger packages and video content should not be distributed as plugin ZIPs.

## Security and state behavior

- Requires authenticated admin privileges, HTTPS (except local loopback), session and POST CSRF token, and the completed-installation-plus-deleted-`install/` gate.
- Signed manifest is checked against the operator-managed allowlist and exact SHA-256 hashes of every declared asset. Unexpected archive files, dangerous paths and symlinks are refused. The package is copied into private staging and verified again before being published; state updates are serialized using a file lock and an atomic rename.
- Enabled modules are checked for signature, installed file hashes, core version, edition, available capabilities and **transitive active dependencies** whenever `isRunnable()` is called. Corrupt packages fail closed.
- An invalid/disabled dependency prevents other dependent modules from qualifying. Disabling a module with enabled dependents is refused. Pro-only modules cannot be installed/activated on Lite.
- Nothing can be loaded directly from an uploaded ZIP. The public `/theme.css` route serves only the selected enabled theme after a fresh trusted-signature, exact-file, edition, capability and dependency check. Theme CSS is deliberately absent from administrator and member control surfaces.
- Every theme must contain signed `payload/assets/theme.css`. Both admission and installed-byte checks reject remote/local `url(...)` loads, `@import`, invalid/control bytes and legacy CSS execution hooks. Theme packages may not import model photos, fonts, trackers or other network resources.
- A manager with package-management permission can open the **Preview signed theme without activating** link. The GET-only `/admin/theme-preview` page and its authenticated CSS endpoint repeat the signed-byte compatibility check, set private no-store/noindex headers and do not write the registry or select the theme. A failed signature, altered file, incompatible host or missing installed identity returns no preview.
- Signed update **compatibility preview** is now available in `/admin/packages` and through `PackageStore::previewUpdate()`. Upload a publisher-signed data-only ZIP with the **same installed identifier, type, publisher and paid-product SKU**, a **strictly newer** semantic version, and compatible edition/host/dependencies. The target package must first be disabled; the check reports current/proposed versions but **does not alter package files, registry entries, entitlements or activation**.
- There is still **no general executable plugin flow**. Data-only removal retains the verified signed generation in a private archive and does not cancel billing or purge customer-held evidence. Theme preview is not permission to copy or execute new ZIP contents. Back up the installation before managing packages.
- A valid publisher signature indicates origin only, **not** that a package is safe or compliant. Future runtime plugins need code audit, isolation, versioned API and a secure update process.

## Tests

```sh
php tests/package_tests.php
php tests/run.php
python3 tests/http_smoke.py
```

The lifecycle tests use generated **temporary RSA test keys**, disposable ZIPs and temporary storage; no permanent signing keys are included. The focused delivery suite builds and authoritatively inspects deterministic packages for all six exact Professional Theme source packs, then installs each independently on both Lite and Pro. It also covers wrong trust, post-signature mutation and overwrite refusal. The broader package suite retains invalid signatures, unsigned/altered files, path traversal, edition checks, dependency activation, runtime rechecks, theme switching and key revocation. Disposable MySQL/MariaDB administrator HTTP and Chromium coverage is included; real Apache/cPanel hosting and independent acceptance still require an owner-approved host.

## Data-only replacement and rollback (development acceptance)

The internal `PackageStore::applyUpdate()` and `rollbackUpdate()` operations now replace a disabled data-only package under the registry lock, retain one independently signed prior version, and restore it after rechecking identity and compatibility. Updates retain the paid SKU and publisher; rollback remains disabled until explicit reactivation. Another update is refused while the previous version is retained. A private pending marker blocks registry operations and backup admission if either rename or registry commit is interrupted. No automatic boot-time repair, previous-version retirement, executable plugin execution or migration support is included yet. Preserve the entire package tree and seek console recovery rather than deleting a pending marker. Tests cover successful replacement and rollback, enabled-package refusal and interrupted marker denial.

### Administrator update confirmation

After previewing a signed ZIP in `/admin/packages`, re-select the identical ZIP in the separate apply form and explicitly confirm replacement. The server compares the full preview identity (type, ID, publisher, current/proposed version and exact ZIP SHA-256) under the package lock. A disabled updated package can show its independently verified prior version and a separately confirmed restore form; stale version requests fail closed. Both actions require a recent password-authenticated manager session and existing role/CSRF checks. No uploaded code is executed. Retirement of retained versions and automatic boot-time repair remain unavailable.

### Real HTTP acceptance fixture

The disposable MySQL/MariaDB HTTP suite now exercises the actual multipart administrator upload, read-only update preview, exact-archive confirmed update and version-bound rollback routes with ephemeral publisher keys and synthetic text payloads. It also installs a signed CSS theme disabled, previews its exact bytes through authenticated HTML/CSS requests, proves the public theme route stays inactive and the registry stays byte-identical, and proves tampering fails closed. It checks anonymous, moderator, CSRF, incompatible edition, missing confirmation, changed ZIP and stale/replayed requests; compares installed, retained and restored bytes and registry state. This uses the local PHP server and disposable SQL, not real-host or independent security certification. No general executable extensions are enabled.

### Interrupted data-only transition recovery

New package transactions record a versioned private journal containing exact signed manifest SHA-256 identities and the uniquely named staging/retired directory. From the installed source directory, after stopping independent workers and making an offline copy of private recovery material, the operator can run `php scripts/recover-package-update.php --confirm-finish-interrupted-data-update`. Recovery obtains exclusive local HTTP and package locks, recognizes only the pre-rename, between-renames, or post-rename states, re-verifies both signed packages, product identity, compatibility and disabled registry status, and completes the intended transition. Unknown/legacy or corrupt markers, ambiguous directories, and altered payloads remain blocked. Recovered rollback retains retired bytes for inspection. This is explicit console recovery, not automatic boot-time repair, not protection against malicious local owners or storage power-loss, and not executable extension or database migration support.

### Retire and remove data-only packages

A disabled package can retire its verified prior generation by renaming it to a unique private `.retired-*` archive, freeing the rollback slot for another update. Removal requires a disabled signed current generation, no retained previous slot, and no installed dependent module or theme (including disabled dependents). The signed generation is renamed to a private `.removed-*` archive and the registry entry is removed under a recoverable journal. The console recovery command can finish a recognized interrupted removal. Administrator actions require confirmation, current version identity, CSRF and a recent manager session. These operations retain private archive bytes and paid-license records; they do not cancel billing, revoke an issuer grant or purge archives. Operators must manage archive retention separately. Executable extensions and migrations remain unsupported.

### Versioned administrative information extension API

A signed module can declare `"extension_api":"admin-info-v1"` and include an exact signed `payload/extension.json` descriptor with `schema`, `title`, and one to six `items` containing plain-text `label` and `value`. The descriptor is limited to 4 KiB and unknown fields are refused. The package manager renders a bounded set of publisher-attributed, escaped information panels only for enabled modules with current core license, signed edition, verified publisher, compatible capabilities, dependencies and any required paid add-on license. Package bytes are rechecked under the package lock. No scripts, URLs, commands, interpolation, database access, external calls by the extension, or public rendering are supported. This is a real, narrow declarative hook, not a general executable plugin sandbox. General executable extensions and migration support remain open.

### Signed dependency versions

Optional `dependency_versions` is a list of objects with `id` (already declared in `dependencies`), `min` (inclusive) and `max_exclusive` (exclusive), all canonical three-part numeric versions. Empty ranges, duplicates and undeclared IDs are refused. Admission, activation, runtime checks and package list diagnostics enforce these constraints against signed installed versions; updates, rollback and interrupted replacement recovery refuse versions incompatible with any installed dependent, even disabled dependents. Existing manifests without constraints retain ID-based compatibility. There is no automatic dependency fetching or multi-package transaction; resolve conflicting dependencies explicitly.

### Explicit extension hook permission

An enabled signed information module no longer renders until a manager separately allows its administrative information hook. Approval is local and bound to the exact signed manifest SHA-256; it is removed on disable, replacement, rollback or recovery. A manager can revoke the hook while leaving the package enabled. The action requires role, CSRF, recent manager authentication, explicit confirmation and current manifest identity. This is a single scoped permission and local setting, not a general extension settings database or executable sandbox. Real HTTP acceptance is included in the disposable SQL suite.

### Bounded extension rule execution (admin-info-v2)

A signed module can opt into `extension_api: admin-info-v2` and a matching `extension.json` schema. Each of the existing maximum six text rows may optionally contain `"when":{"setting":"display_mode","equals":"Detailed"}`. The setting must be a declared enum key and the value one of its signed choices. The core executes only exact equality checks on validated owner-selected settings after edition, license, dependency, manifest and explicit grant checks. No uploaded PHP, JavaScript, SQL, expressions, network calls, file access, callbacks or arbitrary control flow execute. The original v1 descriptor remains strict and unconditional. This is a bounded, side-effect-free extension rule API, not general executable plugin isolation.

### Local extension configuration

A signed `admin-info-v1` module may declare up to four `admin_info_settings` fields (`key`, `label`, `choices`, `default`), each with two to eight bounded plain-text choices. The administrator selects only signed choices through the approved extension's settings form. The complete value set, exact manifest digest and optimistic revision are stored in the private package registry under its existing lock. No secret or free-form field, uploaded script, external API, database query or publisher-controlled command is supported. Choices are displayed separately as administrator-selected settings. Disable/revoke hides the panel, but preserves choices for the same generation; update and recovery reset them unless a signed compatible migration applies; rollback and removal clear them. This intentionally does not implement arbitrary extension migrations.

### Controlled settings migration

A newer signed information module may optionally declare `admin_info_migration` with `from_version` and `preserve` (a list of current schema keys). Only an explicitly saved choice from the exact old generation can carry forward, and only when its key and label are unchanged and its value remains allowed. Other fields use signed defaults. The apply confirmation describes this behavior. The registry commit carries the new settings digest/revision together with the disabled package version; interrupted recovery recomputes before the registry commit or validates already-committed values without changing revision. Rollback clears settings and permissions rather than guessing a reverse migration. This is bounded data migration only, not SQL/DDL or executable migration support.

### Operator archive retention

Retired and removed signed generations are retained indefinitely by default. `php scripts/package-archives.php installed-root list` lists bounded archive identities and bytes, without listing live packages, rollback slots or paid-license records. To permanently remove one detached generation, first keep an independent backup and review its signed manifest digest, then run `php scripts/package-archives.php installed-root purge .retired-<24-hex> <manifest-sha256> --confirm-permanent-purge`. Purge is CLI-only, obtains the exclusive local request and package locks, re-verifies the exact private signed generation and isolates it before deletion. An interrupted `.purging-*` directory is retained for manual inspection; invalid or untrusted archives are never automatically deleted. This does not cancel billing, revoke licenses, run extension code or close independent security acceptance.

### Bounded signed choice migrations

A candidate may add `map_choices` to `admin_info_migration` alongside `from_version` and `preserve`. Each of at most four rules is `{"key":"display_mode","label":"Display mode","from":"Detailed","to":"Expanded"}`. The candidate declares the destination choice and exact label; the verified old generation must declare the same key and label, and the explicitly saved value must match the old choice. The rule changes only that enum setting in the same package. Preserve and map targets cannot overlap; unknown keys, duplicate targets, malformed rules and undeclared destination choices are refused. Nonmatching rules leave the signed default. The existing update and recovery commit paths apply this pure transformation and never carry permissions, run SQL or execute uploaded scripts.


### Capability-free predicate instruction API (admin-info-v3)

V3 adds a bounded boolean stack machine for administrative information rows. A row may declare `predicate` containing at most 24 instructions; the stack is limited to eight values. `equals` compares a declared setting with a declared signed choice, and `not`, `and` and `or` consume boolean operands. The program must leave exactly one boolean; unknown operations, extra operands, jumps, function calls and undeclared settings fail admission and execution. Only validated local enum choices enter the machine. The normal license, edition, dependency and per-manifest grant checks apply. The engine has no I/O, native code loading or external state access. This is portable capability-free rule execution, not a general native-code sandbox.
