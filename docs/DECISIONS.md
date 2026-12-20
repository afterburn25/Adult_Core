## Private license write boundary

Edition upgrades use the same exclusive local request guard as console
rollback. The browser promotes its existing lifetime lock after permission,
CSRF and rate checks, then reauthenticates the administrator before proceeding.
A failed lock conversion returns a fixed busy response without reading
mutable site state afterwards.

The edition upgrade maintenance marker contains the authenticated pre-upgrade
files. Publish and synchronize it before changing SQL. Authenticate the
snapshot before rollback and synchronize the restored directories before
clearing maintenance. Preserve compatibility with authenticated pending
operations that use the previous directory-based snapshot.

Edition upgrade and rollback share the verified atomic writer for the three
edition files. Before rollback changes the database, check every restore
destination against the writer's private-file requirements. A missing
destination may be recreated from the authenticated snapshot during recovery.
Clear the pending marker only after readback of each expected file and
verification of the final installed edition.

For HTTP callers, same-edition replacement and Lite-to-Pro upgrade use the
installer's normalized request-host comparison before issuer contact. A
domain move therefore takes effect only through the new registered hostname.

Under the refresh lock, replace an existing approval with a signed checking
receipt before contacting the issuer. That receipt grants neither access nor
outage grace. Only the same completed transient attempt can restore the
previous signed approval with its original timestamps. A check interrupted
before publishing its outcome requires a fresh conclusive issuer response.

The sign-in and license repair routes have their own authorization checks.
Skip automatic issuer checks at their front-controller entry. The license
page reads the signed local receipt until a permitted POST explicitly checks
or replaces the license. Other site routes continue to require the active
runtime license verdict.

Core license writes use the same private atomic publication path as initial
installation. Renewal and revocation cache updates keep the refresh lock.
Replacement and console rollback keep both license locks and the signed pending
marker through publication of the configuration and cache. The atomic writer
checks temporary file custody and rejects a changed destination before rename.

## Design Image reference check

Live library controls reuse the existing private rename, export and import
endpoints. Rename carries the name seen when the page loaded. Portable
export strips local artwork bindings. Import reads a bounded UTF-8 JSON
file and submits it to the existing repository validator. The browser
does not apply the imported layout to the canvas.

Catalog and teaser drafts and published snapshots retain references through their existing validators and reference locks. The manager's usage summary reports bounded counts and identifies an incomplete scan. A count never grants deletion or restoration authority.

## Decision: live structural editing mutates the existing validated document — 2026-12-07

The main front-end editor must not introduce a second page model merely to support direct layout work. Its section, column and component operations therefore mutate the same bounded `VisualLayout` version-one document already owned by `VisualLayoutDrafts` or `PageVisualLayouts`. The browser may project that private document into the actual canvas and maintain transient selection/undo state, but `/admin/design?live=1` remains the only write boundary and `VisualLayout::validate()` remains authoritative on save.

Private Design Image metadata can be listed only after the existing administrator gate and image bytes remain on `/admin/design/asset/{id}`. Adding a component cannot add markup, script, external URLs or a new asset store. Draft saving remains distinct from public-safe publication. Theme cutout/background customization, globals, navigation, templates and pages keep their existing owners until later integration mounts those exact authorities; this slice does not copy their state into `VisualLayout`.

---

## Decision: live editing stays on the public URL but uses the administrator authority — 2026-12-07

The true page editor is selected only by the explicit `edit=1` query on an existing published public route. Before any private draft, page ID, private asset or Studio theme state is read, the front controller delegates to the same HTTPS-bound administrator session, database account, revocation epoch, MFA and role checks used by `/admin`. This preserves the public URL as the visual canvas without turning a query parameter into authority. Anonymous and unauthorized callers receive no draft metadata.

The live canvas reuses `VisualLayout`, `VisualLayoutDrafts`/`PageVisualLayouts`, the fixed authenticated design-asset route and the existing `/admin/design` POST controller. Server-generated numeric row/column/widget coordinates are editor hints only. They cannot choose assets, paths, markup or publication state. Save is private and revision checked; publish is a distinct confirmed POST and rechecks public-safe images. Signed theme components and catalog, teaser, membership, navigation and page-copy authorities are not duplicated inside the visual-layout editor. This avoids a second persistence or publication model while delivering direct editing on the installed page.

---

## Decision: Home fidelity uses independently published core projections — 2026-12-06

Version `1.7.0` lets each Professional Theme arrange Home from the existing closed Blueprint v2 component vocabulary. The package selects only component and variant enums. Core owns all HTML, navigation and data loading, and a Home gallery, video, biography, updates or membership section becomes active only after both Home and the independently owning page resolve as published. Each source keeps its existing exact schema validation and fails closed independently.

This improves structural fidelity without granting a package content, markup, route, URL, price, benefit, checkout, private-media or entitlement authority. People-free environments, creator cutouts and foreground UI stay separate. Repository demo cutouts remain `demo=true, public_default=false`; local browser captures are diagnostic and cannot substitute for installed evidence, rights-cleared adult-lingerie art or owner approval.

---

## Decision: installed exact-theme evidence uses only ephemeral CI trust — 2026-12-06

Installed browser proof requires a package accepted by the same signature and
generation paths as the application. CI may therefore generate one private RSA
key inside a private temporary directory, trust only its public half in the
disposable installation and assemble the exact unchanged signing candidate.
The package, detached signature, key and trust fixture are never artifacts.

The evidence manifest binds source, candidate, archive and installed generation
identities, then binds each browser capture to route, viewport and creator-image
state. It also carries explicit false authority claims for production signing,
rights approval, real hosting and commercial completion. This provides
reproducible installed-path evidence without misrepresenting the unsigned source
packs as publisher-signed or distributable.

Creator lifecycle evidence uses two byte-distinct, generated transparent
ellipses. Both travel through private Studio upload and immutable publication;
the intervening state removes the assignment without deleting the background or
upload bytes. Their exact digests make present and replacement distinguishable,
but they are non-explicit acceptance fixtures rather than rights-cleared
adult-lingerie artwork or owner visual approval.

---

## Decision: public discovery is an explicit page snapshot — 2026-12-06

CMS publication and SEO publication are separate authorities. A page can remain publicly available with compatible title/canonical defaults while its private SEO draft changes; only an exact typed publish copies the bounded fields into the public snapshot. Removing that snapshot restores defaults without deleting the page or private draft. A published `indexable=false` snapshot controls both robots metadata and sitemap inclusion, while a corrupt optional snapshot fails closed to noindex without making public content unavailable.

Canonical and sitemap origins come only from the locally validated license domain over HTTPS. The editor accepts no URL, markup, code, media, price, member or entitlement fields. Sitemap projection starts from CMS-published pages and never queries private/member inventory; robots declarations remain advisory and do not replace route authorization. The m46 design is request-time only for Lite shared hosting and does not close real-host or commercial gates.

---

## Decision: visual correction preserves layer and authority boundaries — 2026-12-06

Version 1.6 replaces the active hero environment and core-owned presentation CSS for each of the six Professional Theme source packs so their installed navigation, hero, cards, membership presentation, typography, buttons, footer and breakpoint behavior follow the approved directions. Environment art remains people-free and package-local. Creator imagery remains an independently assigned transparent cutout with bounded transforms, layers and effects; no website composition or creator is flattened into an environment image.

Blueprint v2 creator cutouts render in the lead hero section's artwork stack, above its scrim and below core-owned content. Authenticated Studio pointer handling makes those inert artwork layers selectable without granting package markup, script, URL, copy, price or publication authority. New environment provenance remains `publisher_review_required` and `commercial_approval=false`. Six rights-cleared adult-lingerie cutouts, installed screenshot comparison, owner approval, production signing and real-host acceptance remain external requirements.

---

## Decision: contextual background editing mirrors canonical m40 source controls — 2026-12-06

Background artwork needs a clear editing workflow without creating a second theme customization or upload authority. The Studio therefore mirrors the selected background card's already-rendered canonical source kind, declared signed package choices and site-local Design Image choices in the right inspector. Client actions update those same fields and bounded undo/redo state; `ThemeCustomization`, the signed Blueprint, Design Image custody, optimistic repository revision and explicit publication remain authoritative.

`none` deliberately means the freshly verified signed theme default, so removing an override cannot erase the environment. New artwork continues through `/admin/design`; the contextual inspector accepts no upload bytes, paths, URLs, HTML or package code. Creator replacement and creator-only effects remain visually separate. This avoids schema and package-grammar drift while preserving cutouts, overlays and source bytes.

---

## Decision: theme identity includes a distinct bounded creator composition — 2026-12-06

Stable slot IDs protect customer customization compatibility, but identical default geometry across all six visual directions erased a material part of their identity. Version 1.5 therefore changes only signed Blueprint v2 creator defaults: bounded breakpoint transforms, layer values and closed effect enums. It does not alter the artwork assets, role vocabulary, renderer grammar or m40 sparse override model, so existing explicit customer assignments remain authoritative and are never overwritten by package defaults.

The deterministic unsigned handoff records a canonical digest over the four creator roles and refuses an atomic six-theme export with duplicate digests. This is source/retrieval evidence, not a publisher signature or commercial approval. Demo cutouts remain `public_default=false`; no production key, artwork right, real-host result or gate closure follows from geometry uniqueness.

---

## Decision: GitHub exports only non-authoritative theme signing candidates — 2026-12-06

The existing package builder deliberately separates candidate creation, offline signing and trusted assembly. GitHub Actions may automate only the first operation for the six fixed Professional Themes. One exact clean main commit produces a deterministic set manifest and checksum inventory; a second build must match byte-for-byte. The workflow is owner-gated, read-only, secret-free and refuses signature/key material. It cannot create a release or an installable package.

Actions transport digests and candidate checksums authenticate retrieval consistency, not publisher identity, artwork rights or commercial approval. The repository is public, so its candidate artifact is not a confidential channel. An authorized offline signer must independently verify the exact candidate after rights approval, and a separate assembler must use an independently authenticated publisher public key and production `PackageVerifier`. This preserves the existing trust boundary while making exact signing inputs retrievable.

---

## Decision: specialized theme pages consume existing published authorities — 2026-12-06

Professional Theme packages may select only closed core-owned page components and variants. Gallery/video components consume m45 Public Catalog projection; the video feature is the first deliberately public catalog card and never a player. Update journals consume m44 Public Teasers, membership comparison consumes published eligible tier names only, Social links revalidate the published external-navigation projection, and Biography/Support use escaped CMS body copy. Packages receive no fields, queries, URLs, prices, routes, HTML or executable authority.

Legacy `owner-content` remains accepted for backward compatibility. The six current `1.6.0` source packs retain those distinct specialized arrangements. Their provenance and default-private demo-cutout boundaries remain explicit, so the version advancement is not commercial approval or release authority.

## Decision: preview bitmaps are signed evidence, never theme authority — 2026-12-06

The six Professional Theme source packs may bind four fixed raster review variants in `theme_catalog.previews`. Creator-bearing desktop/tablet/mobile images are private demo composites; the backgrounds-only image is people-free. All are derived only from retained package art, classified as `repository_composite`, SHA-256-bound in manifest/provenance and decoded under the same still-image policy as other theme imagery. They remain presentation evidence: only fixed authenticated no-store routes can serve them, and they cannot install, activate, purchase, publish, grant entitlement or supply markup/CSS.

The source packs advance to v1.4.0 because their exact payload inventory changes. Production publisher signing and commercial approval remain deliberately external; repository tests use ephemeral keys only.

---

## Decision: Design Studio mirrors the route's canonical public authority — 2026-12-05

Galleries and Videos use the existing m45 Public Catalog repository/controller and published projection in both the public route and authenticated Studio canvas. Updates continues to use m44 Public Teasers. Studio renders the owning forms rather than copying fields into m40 or signed theme grammar; all mutations retain their existing authorization, CSRF, revision and typed-confirmation checks. Contextual return is derived only from a validated theme ID and allowlisted section. This avoids a misleading canvas where teaser publication appeared to control routes actually owned by Public Catalogs.

## Decision: contextual teaser editing reuses the owning publication authority — 2026-12-05

Galleries, Videos and Updates benefit from editing their public-safe copy while viewing the installed theme, but the Studio must not become a second content authority. The controller therefore renders one reusable core-owned Public Teaser fragment in the right inspector. Every form still posts to `/admin/public-teasers`; `PublicTeasers` alone loads/saves/publishes m44 state with manager, CSRF, optimistic revision, fixed vocabulary, approved-image and typed-confirmation checks.

Return navigation is a closed enum plus a strict stable theme ID and already validated section, producing one exact same-origin Studio path. It never accepts a caller URL or referrer. A private save cannot alter the canvas because the canvas consumes only `published()`. Package blueprints, CSS, artwork and m40 remain outside this component, and the full owning editor is the server-rendered no-JavaScript fallback.

---

## Decision: release-bound Professional Theme IDs pin their publisher name — 2026-12-05

The six stable IDs select core-owned names, component systems and credential chrome, so a signature from an unrelated trusted publisher is insufficient authority to claim them. `ProfessionalThemeCatalog` owns one exact publisher-name policy and `PackageStore` applies it before install and at every package-use transition. The cryptographic verifier remains generic: publisher trust still comes from the separately provisioned public-key allowlist, and unknown theme IDs remain open to independently trusted publishers.

An existing mismatched reserved ID is shown as blocked and cannot activate, preview, render, customize, update or roll back. Adult Core does not silently delete or rewrite customer package state. Disable, archive, removal and interrupted recovery remain available so operators can reach a stable disabled state and explicitly remediate the package.

---

## Decision: CI package mirrors fail over as separately bounded attempts — 2026-12-05

An ordered apt mirror list does not provide a useful outer time bound when an unreachable first mirror consumes the whole `apt-get update` allowance before a healthy fallback completes, or when a responsive index serves package bytes too slowly. The shared FFmpeg action therefore writes and tests one known Ubuntu mirror at a time with per-attempt connection and command limits, requires a complete error-free index refresh and full FFmpeg dependency download, then installs only from the authenticated local apt cache. Both Ubuntu runner consumers qualify changes on pull requests. The workflow still requires Ubuntu's runner-native `ffmpeg` and `ffprobe`; it does not fall back to an unrelated binary or weaken codec acceptance.

---

## Decision: package lock precedes the theme customization mutex — 2026-12-05

The signed package generation and site-local m40 documents form one compatibility boundary. Every transition therefore acquires the package lock first and the database/theme mutex second, verifies the exact signed generation only after both are held, validates all retained customization bytes against the target blueprint, and retains both locks through the filesystem, registry or database commit. Private Studio writes enter through a `PackageStore` callback so a blueprint verified before an update cannot later authorize a stale save.

Repository methods that operate under an already-held mutex require an unforgeable live `ThemeCustomizationMutex` object for the exact PDO connection and theme ID. They are an internal coordination surface, not a lock bypass. Removal deliberately retains customer customization rows; reinstall must prove compatibility before publishing a same-ID generation. This decision does not reserve catalog IDs to one publisher and does not add theme entitlement, signing or distribution authority.

---

## Decision: credential and shared-footer Studio parity uses core shell previews — 2026-12-05

Sign In and the shared Global footer are not signed theme pages. The Studio therefore must not add them to `ThemePublicPresentation::PAGE_ROLES` or let packages provide their markup, stylesheet, artwork, cutouts, actions or labels. Sign In uses fixed inert core markup after fresh generation verification and never accepts a credential or submission. The Global footer delegates to the existing `GlobalVisualLayouts` private draft authority and renders only its validated document plus exact referenced Design Studio image IDs through the existing manager-only no-store route.

Both canvases are authenticated read-only navigation aids. Their page/layer entries link to the existing owning editors; they do not duplicate save/publication authority or mutate m40. This preserves credential isolation and one publication authority per shared surface while allowing installed desktop/mobile acceptance to cover the complete public-shell navigation model.

---

## Decision: package candidate validation never grants installation authority — 2026-12-05

An unsigned candidate needs the same closed manifest, payload, CSS, blueprint, image and provenance policy as a signed package so invalid bytes are rejected before external signing. `PackageVerifier` therefore exposes one explicitly non-authoritative candidate method over in-memory exact bytes, while signature verification remains a separate allowlist-bound operation. `PackageStore` and all install, update, preview, activation and runtime generation paths continue to enter only through signed `inspect()`, `verifyManifest()` or installed verification.

The maintainer CLI separates candidate, sign and assemble custody. Assembly accepts a detached signature but trusts only the independently provisioned publisher directory, writes deterministic ZIP metadata, closes the archive and then requires the production verifier to inspect the completed bytes before exclusive publication. CI proves the flow with an ephemeral key only. Candidate validity, reproducibility and a valid signature do not establish artwork rights, commercial approval, real-host acceptance or release authorization.

---

## Decision: theme screenshots are by-products of installed assertions — 2026-12-05

The per-theme page matrix is captured inside the existing installed HTTP/Chromium acceptance pass, after each viewport has satisfied the exact signed section-art/global-layer order, responsive geometry, contrast, bounded catalog/teaser scope and leakage checks. Screenshot generation does not introduce a mock renderer or a second route configuration. A page with no published creator assignment is captured as the truthful background-preserving fallback rather than being populated with demo data for visual completeness.

The private artifact is synthetic installed evidence only. It cannot authorize publisher artwork, substitute for accessibility/security review, establish cPanel/VPS acceptance, create signed theme packages, qualify beta.12 release archives or close a commercial gate.

---

## Decision: package compatibility uses the shipped core release version — 2026-12-05

`minimum_core_version` is compared against the current packaged Adult Core release, not the historical version at which the package subsystem was introduced. `ModuleCompatibility::CORE_VERSION` therefore matches the root `VERSION` file and participates in an explicit regression. This keeps installed package checks deterministic and prevents source-pack fixtures from masking drift by lowering their signed minimums.

The current prerelease `1.0.0-beta.11` satisfies `0.8.6` but remains lower than stable `1.0.0` under PHP version comparison, so future-package refusal remains fail closed. Compatibility alone grants no publisher trust, artwork rights, signature, entitlement, activation, release or gate acceptance.

---

## Decision: public catalogs are independent immutable projections — 2026-12-05

Gallery and Video public catalogs use a new m45 singleton snapshot boundary instead of querying or copying private/member media. The published schema is a closed safe-field list and optional exact-byte approved preview binding. It deliberately stores no player/media token: video actions are fixed routes to the existing protected sign-in or member library controller, which remains the only content/stream/download authorization authority. Public filtering is bounded in memory over at most 48 published entries, preserves snapshot order and omits totals so private inventory cannot be inferred.

---

## Decision: public teasers require deliberate route snapshots — 2026-12-05

Private content records and media are not public publishing intent. Galleries, Videos and Updates therefore consume only separate owner/admin-published snapshots of bounded public title/summary text and optional already-approved Design Studio preview asset IDs. Saving a draft, publishing private content, installing a theme or publishing a CMS page cannot create or rewrite these snapshots.

The core renderer and public asset controller revalidate the fixed route, coherent publication tuple, page publication, current asset reference, approval flag and exact local bytes. Signed theme grammar remains unchanged. Prices, counts, purchase/access language, entitlements and private identifiers are rejected or structurally absent.

---

## Decision: public membership names require a separate explicit snapshot — 2026-12-05

An active membership-tier record is internal eligibility data, not public publishing intent. The public Membership page therefore reads only a manager-published ordered snapshot that copies tier IDs and names after a fresh active-state check. Saving a draft, renaming a tier, activating a page or installing a theme cannot implicitly publish names. Current inactive or missing tier records suppress their copied names immediately; a rename requires republishing.

The renderer is fixed core code and the signed theme grammar is unchanged. It emits names and a neutral sign-in clarification only—never price, benefits, inventory/counts, checkout, payment, entitlement or private-media claims. This keeps the feature Lite-safe and prevents package data or internal tier state from becoming public commerce authority.

---

## Decision: Theme Blueprint v2 selects only bounded core composition data — 2026-12-05

Version 2 is an explicit signed schema, not a template language. Every page chooses one allowlisted profile and a bounded ordered list of allowlisted core components, variants, text tokens, fixed actions and signed asset-role keys. Unknown fields and values fail admission. Packages cannot provide executable code, markup, CSS values, URLs, prices or private-media references, and the renderer revalidates the canonical page projection at its trust boundary.

Version 1 validation and rendering remain unchanged. Credential/member page declarations stay sectionless and may select only existing fixed core chrome; public legal aliases normalize to the signed legal/safety page. Demo creator assets retain `demo=true, public_default=false` and cannot become a public default. The six core-owned publisher source packs advance explicitly to version `1.2.0` v2 while preserving their exact separated artwork bytes. Checked-in source does not confer publisher signature authority, downloadable distribution or release-gate closure.

---

## Decision: contextual theme controls mirror canonical private-draft fields — 2026-12-05

The three-pane theme image editor does not introduce a second persistence model. Its responsive canvas switcher, selected-layer inspector and quick actions write only into the existing server-rendered named inputs for signed slot identity, bounded transforms, visibility, layer and effect enums. The unchanged POST path then performs the authoritative `ThemeCustomization` decode, signed-generation recheck, asset-byte validation, CSRF/role enforcement and optimistic m40 save.

Undo/redo, layer selection, Images/Layers tabs, private slot preview and cutout-free preview remain transient editing chrome. The slot preview hides sidebars but is deliberately labelled as private and never presented as the complete anonymous page canvas. The top-bar Publish affordance is an anchor to the separately confirmed immutable-snapshot form rather than a state-changing shortcut. This preserves non-JavaScript operation and prevents visual convenience controls from becoming authorization or publication authority.

---

## Decision: creator-image batch work remains ephemeral until one final optimistic save — 2026-12-05

The five-step replacement wizard stores only the authenticated administrator ID, stable theme ID, captured draft revision, bounded local asset IDs and canonical inert customization arrays in a short-lived private PHP session. Uploading creates ordinary retained private DesignImages assets, but assignment, responsive adjustment and preview do not write m40. Final confirmation alone calls `ThemeCustomizations::save()` against the captured revision, so concurrent edits fail rather than being overwritten.

The candidate vocabulary is the intersection of the freshly verified blueprint's creator slots and `ThemePublicPresentation::creatorRoles()`. Preview-demo package references are removed before state enters or leaves the wizard. Background roles are never accepted from wizard forms, while the untouched base customization carries them forward. The workflow has no package activation, snapshot publication, page publication or byte-deletion action. This preserves the existing signature, private-storage, optimistic revision and immutable-publication authorities.

---

## Decision: full-page theme components are fixed core catalogs — 2026-12-05

The six release-bound theme IDs map to immutable core-owned navigation, hero, content-card, membership, footer, typography and responsive variants. Signed packages continue to contribute only the already validated data-only page/slot blueprint and image bytes; no package field selects markup, routes, prices, CSS strings or executable templates. Unknown signed theme IDs receive a neutral core foundation composition. Published page text is escaped and remains the content authority.

The public renderer now includes the signed `legal_safety` page. Fixed public aliases (`privacy`, `terms`, `support`, `legal-safety`, `report-content`) map to it. Sign-in and authenticated member pages retain their core renderer and authorization flow; only a reverified stable theme ID may select an immutable core name/family/palette wrapper, and no package CSS, image, customization or template is consumed. A missing creator cutout never removes the signed public-default scene. Installed browser fixtures exercise all six stable IDs without making demo cutouts public or inventing membership prices. This is implementation evidence, not real-host or commercial acceptance, and closes no gate.

---

## Decision: Design Studio panel state is transient editing chrome — 2026-12-05

The professional builder workspace separates the component library, live canvas, and layer/property inspector into three regions. Components and layers may be collapsed independently, but those choices remain browser-only editing state: they are not written into portable layout JSON, revision history or published snapshots. Clean preview temporarily hides both panels and returning to edit restores the prior choices.

Why: panel visibility is an administrator workspace preference, not site content. Keeping it outside the persisted layout avoids polluting portable templates and ensures a display preference cannot become a publication, authorization or responsive-visibility mechanism. The existing revision, CSRF, asset and explicit-publication boundaries remain authoritative.

---

## Decision: public theme composition is bounded core markup over signed roles — 2026-12-05

The public renderer consumes only a freshly verified selected blueprint and an immutable published customization snapshot. It recognizes seven exact anonymous page IDs and maps each to fixed signed roles and core-owned layout classes. Public-default backgrounds survive missing or removed creator assignments. Package creator sources must resolve through the exact role's public catalog; preview/demo references therefore cannot render. Local cutouts use an exact-role URL that rechecks active theme identity, published assignment and `public_ok` before the existing private-disk safety checks.

Responsive placement CSS is generated by core from already bounded numbers. Effect enums select fixed core presets; no publisher CSS value, template, URL, HTML or script is interpolated. Sign-in and authenticated member shells remain outside this path because credential surfaces must not inherit arbitrary publisher CSS or markup. This is a renderer foundation, not full six-theme page fidelity, signed distribution, hosted acceptance or gate closure.

---

## Decision: promotion campaigns remain disabled private planning — 2026-12-04

A promotion code is price-affecting input and cannot become authority merely because an administrator typed it. Promotion drafts therefore target only an existing configured paid plan, retain bounded percentage/fixed discount, schedule and redemption-cap metadata, and are persisted with `state=disabled` and `checkout_effect=none`. Fixed discounts must use the plan currency and remain below its configured price.

There is no activation, redemption or public-offer route. The repository does not write memberships, verified billing ledgers, plan prices or entitlements. A future approved provider adapter must independently enforce current schedule, code uniqueness, customer eligibility, payment/refund/chargeback state and all content authorization boundaries. Installed browser and database tests are implementation evidence only; approved processor, real-host and independent commercial acceptance remain open.

---

## Decision: demo creator artwork is signed preview data, never a public default — 2026-12-04

The six publisher source packs reuse a single people-free environment image across every required background role, so removing or replacing a creator never damages the theme scene and duplicate binary copies are unnecessary. Creator examples remain separate transparent PNGs. Their asset references are exact signed objects with `demo=true` and `public_default=false`; they resolve only to fixed `demo-<role>` keys in authenticated administrator preview and are omitted from the active public catalog. A demo reference on a background or any `demo=true, public_default=true` combination fails closed.

Stable package IDs remain unchanged so installed registry and site-local customization ownership survive the display-name/version update. The checked-in directories are unsigned publisher source, not package authority. This decision adds no automatic publication, renderer, upload UI, signing or release authority and closes no commercial gate.

---

## 2026-12-04 — Keep theme-slot editing private and source-preserving

Decision: expose m40 through a core-owned `/admin/design/theme-slots` workspace only for freshly verified installed signed blueprints. Background and creator-cutout roles remain distinct. Replacing a source retains responsive transforms/effects, while removal is canonical omission and cannot delete package or local bytes. Creator replacement uploads reuse private DesignImages custody/metadata limits and additionally require decoded transparent PNG/WebP. Client undo/redo and cutout visibility are non-authoritative conveniences; save/history/publication continue through the strict m40 repository and `public_ok` publication boundary.

Why: a source swap should not destroy site-specific composition, and an editing convenience must not become a second validation, rendering or asset-authorization authority. This increment intentionally adds no public customization renderer, activation, artwork, arbitrary code, signing or release claim.

---

## Decision: theme customization is stable-ID private state with immutable publication snapshots — 2026-12-04

Package updates must not overwrite site-local composition, and design-asset replacement must not be confused with package ownership. Theme customization is therefore keyed by the signed package's stable theme ID and each assignment retains an exact `package` path or site-local `design` asset ID. `none` is an input instruction that canonicalizes to omission, so removal does not create a tombstone or delete either source.

Drafts use optimistic revisions and bounded retained history. Publication copies the exact canonical draft bytes into a separate snapshot; later saves and restore-as-new-revision cannot mutate it. The domain accepts only the fixed blueprint slot vocabulary, cardinality, breakpoint transforms and effect enums and contains no executable or remote surface. Local assets must exist for a draft and have existing decorative `public_ok` confirmation for publication. This is persistence authority only, not public delivery or rendering authority, and closes no commercial gate.

---

## Decision: theme blueprints are explicit signed data, never executable templates — 2026-12-04

Theme image delivery uses logical slot keys derived only from a freshly reverified signed blueprint; an HTTP parameter is never interpreted as a package path. Installed verification reads signed files into bounded memory, hashes those exact bytes and applies the same decoded-image checks used at archive admission before returning them to the resolver, avoiding a post-verification path read. Public active-theme responses may cache for five minutes with revalidation, while authenticated previews remain no-store. Legacy CSS-only themes and explicitly asset-empty scaffolds resolve no keys. This boundary intentionally adds no upload, database, renderer or executable theme authority.

Legacy signed CSS themes remain valid only because absence of a `theme_blueprint` declaration continues to mean CSS-only behavior. A theme that opts in must bind the fixed `payload/theme.json` path and schema in its signed manifest; carrying undeclared blueprint bytes or declaring a missing file fails. The package verifier validates the same strict object during ZIP admission and installed-generation checks, so activation, preview and runtime eligibility cannot rely on a one-time upload decision.

The v1 schema accepts only fixed page/layout, slot/role/type, responsive transform, z-order, visibility and effect fields. It contains no HTML, JavaScript, SQL, route, URL, template or free-form styling surface. Asset references are either legacy local signed paths or exact signed objects containing only local path, demo status and public-default status; creator cutouts are PNG/WebP and backgrounds are PNG/JPEG/WebP. Unknown keys and enums fail closed. The source packs now use packaged object references, but remain unsigned source rather than completed installable themes.

---

## Decision: new-content notifications are opt-in, on-site and authorization-late — 2026-12-04

A publication event is not itself authority to reveal a title. Notification persistence therefore retains only the content identifier, controlled event type and time. The authenticated feed joins current content state and calls the existing entitlement policy before returning any metadata; the linked private-library route independently authorizes the request again. Open reports, revoked membership, changed verification or any other current denial suppresses the notice immediately.

The preference is off by default and enabling starts after the latest retained event, so opt-in does not backfill an activity history. Mark-all-read advances to the latest event even when some events are inaccessible. That privacy-conscious choice prevents a later entitlement change from resurrecting old private activity. Delivery is server-rendered inside the installed site only: no email, push, provider request, public feed or cross-member count is created. This implementation cannot establish real-host, provider, accessibility or independent-security acceptance and closes no commercial gate.

---

## Decision: viewing history is explicit, minimal and authorization-derived — 2026-12-04

Viewing history defaults off. Enabling it is a member-only CSRF-protected choice; disabling it atomically erases retained rows, while clear supports erasure without changing the preference. Persistence contains only member/content IDs and last-viewed time, capped at 50 rows, because copied titles or media/provider/storage metadata would extend the damage of stale authorization.

Recording begins only after the established gallery detail gate succeeds. Recent rendering authorizes each numeric candidate before selecting its title and reauthorizes before returning it, so consent withdrawal, moderation, report, payment, age or publication changes hide the row without exposing an identifier, timestamp or unavailable count. The feature is identical on Lite and Pro and requires no background worker.

---

## Decision: package the qualified beta.8–beta.11 increments once as beta.11 — 2026-12-04

The feature pull requests were integrated by dependency and qualification order rather than version-number order: content, builder, themes, then membership. Retroactively labeling intermediate main commits as separate sequential beta.8, beta.9 and beta.10 releases would misrepresent their contents and could imply a downgrade. The next private package is therefore one consolidated `1.0.0-beta.11` candidate from exact accepted main.

Beta.7 remains the authenticated predecessor for upgrade acceptance and must not be overwritten. The beta.11 package names every bounded increment and every known gap, retains the ten-open-gate matrix, and stays an unpublished collaborator-private draft. CI installation/browser evidence is not real-host, provider, legal, accessibility or independent-security acceptance.

---

## Decision: membership plans are disabled provider-neutral drafts — 2026-12-04

A guided monetization interface must not turn unverified administrator input into payment or content authority. The membership wizard therefore persists only bounded descriptive configuration in the installed database and atomically creates the associated tier with `is_active=0`. Price uses integer minor units; free, monthly, annual and fixed-duration modes have strict renewal compatibility. Benefits and descriptions are data, never executable markup.

The wizard does not write memberships, provider billing ledgers or entitlements, and cannot activate checkout, confirm a payment, assign content or change existing customer state. The only represented access policy is explicit tier assignment, after which every existing age, consent, moderation, verified-provider and delivery authorization check remains mandatory. Installed disposable browser evidence is implementation acceptance, not processor, real-host, legal or commercial-gate acceptance.

---

## Decision: content operations is a projection, never publication authority — 2026-12-04

A searchable administrator library is useful only if it does not become a shortcut around the exact-media safety model. `/admin/content` therefore performs bounded reads from the installed authoritative ledgers, returns at most 24 descending-ID records and supports only canonical server-side filters. The SELECT list excludes private storage/input/output keys, provider references, evidence documents, manifests, paths, credentials and bytes. Counts and retained presentation revisions are operational context, not approval or readiness claims.

The workspace is GET-only. Owners, administrators and moderators need the existing `content.moderate` permission; anonymous users retain the normal login boundary. Review links return to the established moderation controllers, whose independent role, CSRF, scan, performer-consent, report, takedown, tier and publication checks remain unchanged. Lite needs no background process, and Pro worker/storage internals remain in separately guarded diagnostics.

Categories/tags, collection mutation, scheduling and bulk metadata are deliberately absent until their additive schema, rollback and installed upgrade contracts are reviewed. A future scheduler must revalidate every approval, exact-media/manifest, performer-consent, report/takedown, entitlement/tier and actor-permission condition at execution time; storing a future timestamp can never authorize publication. Disposable acceptance is not real hosting or independent review, and all ten commercial gates remain open.

---

## Decision: Professional Theme discovery cannot become package authority — 2026-12-04

The six beta.9 directions are release-bound source-pack discovery data, not pretrusted installed packages. Catalog cards and full previews may read only fixed local CSS and bounded metadata; they cannot download, install, purchase, select or activate a theme. Actual state is derived from `PackageStore::listPackages()`, while activation, replacement and rollback continue to reverify the private publisher-signed generation under the existing role, CSRF, recent-manager, compatibility and registry-lock boundaries. A colliding package ID from another publisher is attention-required rather than endorsed.

Free/Premium is descriptive catalog state, not an entitlement. No checkout, billing adapter, license grant or signed ZIP distribution is fabricated. Offline signing remains separate, private-key material stays outside Git/Actions/site hosts, and a site owner must explicitly trust only the publisher public key.

CSS is powerful enough to fetch remote photos, fonts and tracking pixels even without JavaScript. Theme admission and installed verification therefore require the fixed CSS entrypoint and reject every URL/import plus legacy executable constructs. The six packs use only CSS geometry, gradients and system fonts; no model image is bundled. Selecting signed CSS does not rewrite Design Studio layouts, text, navigation, style snapshots or assets, and rollback restores only the retained signed package generation. This does not establish real-host, accessibility, publisher-custody, premium-distribution or independent-security acceptance; all ten gates remain open.

---

## Decision: beta.7 packages visible workspaces without expanding authority — 2026-12-04

Beta.7 combines four visible increments that already passed exact merged disposable acceptance: trusted brand recipes, read-only setup guidance, signed enum-only add-on configuration and authorization-first member-library discovery. The version advance changes package identity only after those bytes merged normally. It does not make dashboard readiness authoritative, publish style drafts, accept provider secrets or reveal unavailable content metadata.

The full customer ZIP remains free of workflows, development tests and repository-only metadata; the upgrade remains the authenticated runtime subset and preserves customer configuration, storage and mutable packages. The owner-only workflow creates a commit-qualified unpublished draft, fetches every asset back and reauthenticates it before exporting private artifacts. This is package custody and staging evidence, not cPanel/VPS, provider, independent review, production or commercial-gate acceptance.

---

## Decision: brand recipes replace private drafts atomically, never publication state — 2026-12-04

Professional starting points should coordinate the existing global palette and typography systems without creating another theme, CSS execution path or one-click publication authority. Each trusted recipe therefore maps to one existing theme identity and passes the same bounded color/font/weight/line-height validators as manual edits. The server locks both draft rows, checks both optimistic revisions and commits both replacements in one database transaction; any stale or failed write rolls back the pair.

The operation does not switch the active theme, touch layouts or media, or change either published snapshot. Owners review/customize the resulting drafts and publish colors and typography separately through their existing guarded actions. Recipe previews use local CSS only. This provides a coordinated visible builder experience while preserving self-hosting, established data boundaries and all still-open external acceptance gates.

---

## Decision: visual add-on configuration remains signed and nonsecret — 2026-12-04

Improving configuration usability must not turn the browser into a general credential store or a second extension runtime. The dedicated add-on workspace is therefore available only for an enabled, compatible, explicitly approved `admin-info` generation whose signed manifest declares bounded enum choices. It binds package ID, version, manifest digest and optimistic settings revision, and saves through the existing manager-only CSRF/recent-login path. A zero revision means signed defaults are in effect; only an actual registry write yields the configured state.

Package cards link to the workspace but no longer contain the controls. Passwords, API keys, URLs, arbitrary text, scripts, provider callbacks and executable settings remain impossible in this schema. Updating, rollback, disable/reapproval and signed settings migrations retain their existing fail-closed behavior. This improves visible self-hosted administration without weakening data-only package isolation or implying provider, real-host or commercial-gate acceptance.

---

## Decision: setup guidance reports state but never creates authority — 2026-12-04

An easier administrator workspace must not turn checklist presentation into a security or publication decision. The dashboard guide therefore performs only bounded reads of the installed migration ledger, current administrator MFA enrollment, homepage publication row, tier-label inventory and owner-private email runtime configuration. Errors and missing state remain incomplete. The renderer accepts only fixed same-origin administrator paths, and all linked routes retain their existing role, MFA, licensing, CSRF, step-up and persistence controls.

A Ready label proves only the local condition named on that card. It cannot approve adult age/identity/consent, enable payment or entitlement, certify email delivery, publish media, close a release gate or authorize production. Navigation groups and descriptions remain presentation over the existing controller authorization model. Browser screenshots use synthetic or disposable installed data only.

---

## Decision: library discovery cannot become a metadata oracle — 2026-12-04

Member search and organization reuse the private catalog's existing bounded candidate scan rather than creating a public index or separate title endpoint. SQL computes a parameterized title-match flag for each row in that unchanged bounded scan, but the application considers it only after the complete `Entitlements::canView()` policy succeeds; rare searches therefore cannot turn the 5,000-row budget into an unbounded database scan. The UI reports neither total candidate counts nor unavailable matches, and malformed/unsupported filters fail with neutral member-only errors. Detail and media delivery continue their independent fresh authorization checks.

Search state is normalized, bounded and escaped; continuation carries only the member's own search text, canonical access type and an authorized cursor. Screenshot/HTTP fixtures use synthetic disposable data and do not establish real-host, provider, accessibility, privacy-audit or Gate 8 acceptance. All ten commercial gates remain open.

---

## Decision: beta.6 packages visual discovery without a marketplace authority — 2026-12-04

Beta.6 exposes the existing verified package inventory through metrics, filters and cards; it does not add a remote marketplace or a second source of install/activation truth. Every state mutation remains in the signed, CSRF-protected, recent-manager package lifecycle, and the release upgrade preserves mutable package storage/configuration. The customer ZIP remains free of repository workflows/tests. This is private staging evidence only; no real-host or commercial gate is inferred.

---

## Decision: package discovery is a read-only view over verified state — 2026-12-04

Making add-ons easier to find must not create a second package-state authority. The visual catalog therefore receives only `PackageStore::listPackages()` output after the normal installed-edition, host-capability, signature, dependency and paid-license checks. Search is capped at 80 bytes and matches only already displayed package metadata; canonical type/status filters are presentation-only. Summary counts and badges never imply runtime authorization: **Active** requires enabled with no current blocker, while **Needs attention** keeps every existing fail-closed action and runtime check.

No client script, remote marketplace call or executable extension path is introduced. State changes continue through the existing POST, CSRF, signed-generation, current-version and recent-manager contracts. The CI screenshot is taken only inside the disposable authenticated installation fixture and contains synthetic package records. Real-host accessibility/security review, independent acceptance and all ten commercial gates remain open.

---

## Decision: beta.5 packages the member dashboard without changing authorization — 2026-12-04

The beta.5 release identity advances only after the member dashboard passed installed MySQL HTTP and authenticated Chromium checks. Its presentation keeps local account, email, payment and creator state distinct and does not grant membership, identity, consent or content access. The signed runtime upgrade preserves configuration, storage, mutable packages and installed identity, and the full ZIP remains free of repository automation/tests. This is private staging evidence only; no real-host or commercial gate is inferred.

---

## Decision: customer install archives exclude repository automation and tests — 2026-12-04

GitHub workflows, development test fixtures, agent handoff instructions, Composer metadata and repository ignore rules are useful in the source repository but are not needed for browser installation or installed operation. Beta.4 therefore removes them from the universal customer ZIP and tests their absence while retaining the real browser installer, runtime classes/assets, edition manifests, operator commands/examples and customer/operator documentation. The authenticated upgrade remains narrower still. This is packaging hygiene, not proof of cPanel/VPS compatibility or any commercial gate.

---

## Decision: member dashboards explain state without granting state — 2026-12-04

Account usability must not collapse distinct local, email, payment, age, consent, moderation and entitlement concepts into one misleading membership badge. The dashboard therefore renders each existing read-only service result in its own labelled section and makes the separation explicit. It shows task links only when the authenticated member already has the relevant route/capability; creator access is omitted unless the local creator grant is active. No query parameter, card or billing label creates membership, identity, consent or content access, and every library/media request continues its independent authorization. Browser evidence uses a disposable synthetic installation only, so external Gate 8 acceptance remains open.

---

## Decision: progressive installer UI does not become installation authority — 2026-12-04

Breaking setup into browser steps improves comprehension but must not turn client state into a licensing or persistence decision. All fields remain in one ordinary server form, every step remains visible without JavaScript, and only the final POST reaches the existing `InstallService`. JavaScript controls navigation/review only; it stores nothing locally and cannot mark installation complete, select Lite/Pro or write a database. On refusal, the server repopulates only a fixed allowlist of non-secret site/database identifiers and administrator email. License keys and passwords always clear. The CI screenshot stops at review before persistence and therefore cannot substitute for real cPanel/VPS installation, provider authorization or any commercial gate.

---

## Decision: beta.3 receives a new signed release identity — 2026-12-04

The builder/theme increment changes installed runtime bytes and therefore cannot be attached to, substituted for or rebuilt as beta.2. Beta.3 uses a new version, exact-main commit, commit-qualified unpublished draft, signed install/upgrade manifests, aggregate release-set signature and Actions artifact IDs. Beta.1 and beta.2 remain historical immutable evidence. Package assembly still records the exact ten-open-gate matrix and false owner/publication/production authorization; a successful build is custody evidence, not real-host or commercial acceptance.

---

## Decision: starter layouts are private canvas data, not theme activation — 2026-12-04

The builder already supports advanced layout editing, so professional starting points should reuse its canonical validated document rather than introduce templates that execute code or bypass publication. Each starter is fixed image-free layout data mapped to one existing theme identity. Loading requires confirmation, stays on the unsaved private canvas, participates in undo and pauses autosave for deliberate review. It does not select the paired theme, save, publish or grant decorative/content-media approval. Server-side layout validation remains authoritative when the owner later saves. Installed screenshot evidence uses only the disposable authenticated fixture; it is not real-host or independent acceptance, and all gates remain open.

---

## Decision: paginate only after private entitlement authorization — 2026-12-04

Candidate content order cannot be used directly as a member catalog because newer unauthorized rows could hide older entitled galleries, while counts or cursors derived from those candidates would disclose private inventory. The library therefore scans bounded descending-ID batches and applies the complete current entitlement predicate before retaining an ID, title or visibility. It requests one additional authorized record solely to establish that an older authorized page exists, discards that record from the current response and uses the final displayed authorized ID as the next keyset cursor. A cursor is only a position hint: every later page, detail and media request repeats current authorization, so revocation between requests fails closed.

The public query accepts only a bounded canonical positive integer and malformed or array input returns a neutral 422 without catalog data. This does not disclose unauthorized candidate counts, add a payment or verification grant, weaken uniform detail denial or establish real-host/browser/accessibility acceptance. Gate 8 and all ten commercial gates remain open.

---

## Decision: derive backup health from a fully verified authenticated archive — 2026-12-04

Provider list metadata, an upload filename and a scheduler's last-run flag cannot establish backup freshness or recoverability. The installed monitor therefore performs only ListObjectsV2 and GetObject, selects the lexically newest strictly named object in the current site's opaque prefix, retrieves all bytes into an owner-only temporary file, and reuses the complete archive verifier. It accepts age only from the authenticated archive `created_at` field and fails closed on missing, corrupt, unreadable, implausibly future or stale state. It never takes the mutation lock or sends PUT, POST or DELETE.

Success output contains only the randomized archive basename, verified SHA-256, authenticated timestamp, age and recognized-object count. Provider identifiers, credentials, prefix and site binding remain private. Only after success, an atomic owner-only local receipt records the same bounded result and operator threshold under an installation-key HMAC. Site Health validates freshness and custody but emits only generic state. This makes host-cron/scheduler alerting and installed administrator visibility implementable on Lite and Pro without a daemon, but it cannot prove the scheduler ran, an alert arrived, a provider is approved or an isolated restore succeeds. Those remain external Gate 9 acceptance evidence.

---

## Decision: verify remote backup bytes after provider completion — 2026-12-04

An S3 success status, multipart ETag or object metadata does not prove that an Adult Core archive is recoverable. Remote backup therefore begins with deep local archive verification, uploads through a conditional site-scoped mutex, then downloads the entire completed object into a new owner-private file and repeats authentication, per-file checksums, signed installation identity and exact archive SHA-256 comparison. Rotation begins only after that round trip. Older objects count toward retention only when they also verify for the same backup-key-scoped installation; corrupt or unreadable records are preserved.

The object prefix uses an opaque HMAC binding rather than a hostname or raw application key. Fetch derives that binding locally and publishes only a fully verified named archive. This is intentionally more network-intensive than trusting provider metadata. Disposable MinIO establishes S3 protocol interoperability but cannot replace owner provider selection, real-host scheduling/monitoring, versioning and object-lock policy review, independent isolated restoration or Gate 9 acceptance.

---

## Decision: use one canonical signed billing ingress and retain the one-shot cancellation handoff — 2026-12-04

An approved processor adapter must translate official provider evidence into a small stable Adult Core contract without making browser input or provider-specific payloads authoritative. The installed application therefore accepts exact HMAC-authenticated canonical purchase/subscription registration and lifecycle events through one default-off HTTPS endpoint. Event receipt and ledger projection commit in the same transaction; registration precedes fulfillment; immutable amount, currency, period and payment ownership are rechecked; conflicting replay and terminal reversal remain fail-closed. Redacted responses distinguish unauthenticated rejection (`401`), authenticated semantic conflict (`409`) and retryable local processing unavailability (`503`) without disclosing which identity or ledger check failed.

Outbound member cancellation keeps the existing internal reservation/reconciliation boundary instead of adding a browser-callable provider action. A reviewed site-owned adapter reserves one request before transport, uses the durable idempotency key once, records acknowledgement or uncertainty, and independently reconciles any ambiguity. Only a verified canonical cancellation event can change the subscription. Private adapter configuration must be an owner-only regular file and is re-stat checked while loading. This completes an installable generic boundary without choosing a processor, bundling credentials, simulating provider acceptance, enabling checkout or closing Gate 4.

---

## Decision: upgrade carries only an exact installed operator allowlist — 2026-12-04

The core runtime-upgrade trees remain `VERSION`, `src/**`, `public/**` and `config/editions/**`, but beta.2 Pro worker operation and Lite/Pro remote recovery also depend on executable entrypoints and systemd templates outside those trees. Excluding them made a full installation complete while leaving a preserved beta.1 upgrade unable to receive the new alert, deployment/rollback or remote backup commands. The upgrade therefore admits exactly four installed worker commands, three remote-backup commands and two unit templates. It does not admit a `scripts/**` or `examples/**` wildcard; build, signing, verification, test and general maintainer assets remain full-package-only. The selected bytes are still derived from and checked against the independently signed universal source inventory.

This fixes distribution reachability only. It does not provide automatic activation, prove predecessor/database compatibility, authorize deployment or close Gate 6/Gate 9.

---

## Decision: keep prior worker units in explicit durable custody — 2026-12-04

An update that validates successfully can still fail after reactivation, so invocation-local `/tmp` copies are not an adequate rollback boundary. Before either installed worker unit changes, the deployment command now creates one fixed root-owned mode-0700 custody directory outside the application tree, stores the exact prior pair mode 0600, binds it to the canonical app root and service identity with SHA-256 metadata, fsyncs every file/directory and revalidates the complete inventory. A second update, first install or damaged snapshot fails closed rather than replacing evidence.

Rollback remains an explicit root operation under the same disabled/inactive supervision and authenticated local drain required by update. It restores both files as one reviewed operation, reloads systemd, compares exact bytes and leaves reactivation separate. Accepting the new units is also explicit: only the active exact current templates with a removed drain marker may retire custody. These local controls do not stop independent database/remote writers, prove storage power-loss behavior, attest journal/heartbeat results or substitute for an owner-approved VPS exercise and independent Gate 6 review.

---

## Decision: advance beta.2 without mutating beta.1 — 2026-12-03

Substantial installed implementation has merged since the first private beta, so the next evidence vehicle is `1.0.0-beta.2`. Its packages are built and signed only from an accepted exact-main commit into a new commit-qualified unpublished draft. The workflow must fetch back and reverify all draft assets before exporting the two ZIPs and public verification material as private finite-retention Actions artifacts.

The beta.1 draft, its 16 signed assets and its immutable retrieval workflow remain historical evidence and are never rebuilt, renamed, replaced or deleted. Beta.2 package integrity does not supply real-host, provider or independent acceptance, cannot close a commercial gate, and cannot grant production or publication authorization.

---

## Decision: derive bounded worker alerts from authenticated local diagnostics — 2026-12-03

Worker alerting is explicitly opt-in inside the existing private email configuration. The application sends only aggregate state to active manager addresses already retained by the installation; it never copies job, media, member, path or transport-credential data into the message or administrator export. A database-scoped advisory lock serializes dispatch and a bounded `ac_settings` record suppresses unchanged warnings. Recovery is sent only after a transport-accepted warning, preventing a misleading recovery for an alert that was never accepted locally.

Email failure cannot alter video-job state or make the systemd command succeed. The real worker checks prior retained telemetry before a retry and checks again after settlement, while a separate CLI supports protected monitoring invocations. Transport acceptance remains distinct from provider/inbox delivery and does not certify systemd, hosting or production readiness; real VPS/provider exercises and independent review remain Gate 6 requirements.

---

## Decision: require drain and keep reactivation separate for unit updates — 2026-12-03

An installed systemd unit may coordinate active FFmpeg work and may have been changed outside the application. The update command therefore recognizes only the exact Adult Core marker and root-owned mode, refuses an enabled/active timer or active service, and requires the authenticated application drain to be requested, valid and locally quiesced. It keeps both originals until replacement validation and restores them on interruption; an incomplete rollback preserves the recovery directory rather than deleting the last copies.

The update never resumes the application or starts the timer. The operator must activate and verify the timer while the drain marker still blocks work, then explicitly resume and observe a later heartbeat. This makes ordering reviewable but does not prove database/remote-worker quiescence or make a repository test into a real-host exercise.

---

## Decision: automate only a bounded first systemd installation — 2026-12-03

Copying example units by hand leaves path substitution, ownership, installed-edition/database readiness and post-copy verification outside the application contract. The packaged root-only deployment command therefore renders the reviewed templates from explicit constrained identifiers, performs read-only readiness as the service account, verifies syntax before mutation and compares exact installed bytes afterward. The timer's first activation is delayed for two minutes so a setup failure can remove the two newly created fixed units without racing an immediate FFmpeg invocation.

Existing units may contain operator-reviewed host changes and may already coordinate active work, so the first-install command never overwrites them. Updating those units remains a separate drained maintenance procedure until a reversible, evidence-aware update protocol exists. Local root/systemd success cannot prove alerting, external quiescence, load capacity or independent acceptance, and the command reports those limits explicitly.

---

## Decision: authenticate worker observations without web control — 2026-12-03

An installed Pro site needs to distinguish an idle cooperating processor from a timer that never runs, but a browser control that starts, retries, drains or kills FFmpeg would cross the existing operator and evidence boundaries. The worker therefore publishes one small site-key-authenticated, root-bound and monotonically sequenced local observation around its existing one-job execution. The next start preserves a prior unresolved `running` state as interruption evidence; unsafe or changed telemetry is never overwritten automatically.

The administrator surface is GET-only and reports redacted heartbeat, lifecycle and aggregate queue state. It cannot identify systemd as the caller, mutate jobs or certify supervision. Systemd handles bounded failure restart and journald locally; actual VPS installation, centralized alerting, crash drills, load results and independent review remain external Gate 6 acceptance requirements.

---

## Decision: export the verified beta by immutable asset identity — 2026-12-03

The existing signed `1.0.0-beta.1` release files must remain byte-for-byte identical, so retrieval uses the successful unpublished draft release `466750827` and its 16 fixed numeric asset IDs instead of invoking either package builder or signing workflow. The export workflow accepts only the recorded tag, exact source commit, draft/prerelease state, complete asset inventory and byte sizes, then rechecks the published checksum inventory and signed top-level release set before upload.

GitHub Actions receives three finite-retention transport artifacts: the full ZIP, the upgrade ZIP and the accompanying public verification files. GitHub denies unpublished-draft reads to its ephemeral workflow token unless `contents: write` is granted, so the owner-only workflow necessarily carries that scope while issuing only GET requests and disabling persisted checkout credentials. It has no signing secret and contains no release mutation or publication command. This availability mechanism is neither publication nor commercial acceptance and leaves every gate open.

---

## Decision: use a prerelease version for owner staging — 2026-12-02

The first coordinated installable staging build is `1.0.0-beta.1`, not `1.0.0`. A prerelease identifier permits exact package, installer, upgrade and six-SKU acceptance testing without implying stable production readiness or rewriting the ten-gate matrix. The universal Lite/Pro artifact model and verified-key edition/term authority remain unchanged.

The beta must be privately distributed with checksums, detached manifests/signatures, signer fingerprint, exact commit and known limitations. It cannot enable live payment/provider behavior or grant owner/publication/production authorization.

---

## Decision: derive commercial identity and verify the final candidate end to end — 2026-12-02

Manual copying of hashes from release outputs into `candidate.json` left two
otherwise strong trust systems disconnected. Commercial candidate identity is
now a deterministic projection of a successfully authenticated top-level
release set. The final verifier accepts no candidate file: it reauthenticates
the artifact quartets and publisher signature, requires a signed zero-open
technically ready matrix, derives the exact identity internally, and then
verifies all ten policy-pinned receipt sets against it.

The identity excludes the mutable gate-status matrix so reviewers can sign one
stable artifact candidate before change control records the resulting genuine
acceptance. The final combined check nevertheless requires that later matrix
and its top-level signature, preventing valid receipts from being presented
beside a still-open canonical release record. Success remains only readiness
for an explicit owner decision; it cannot authorize publication or production.
No real receipts exist and the current matrix remains 0/10 accepted.

---

## Decision: require one independently anchored ten-gate candidate set — 2026-12-02

Individual test reports and a self-authored release matrix cannot establish that
all commercial acceptance work applies to the same bytes. Commercial acceptance
therefore uses one exact candidate identity covering both ZIP hashes, both
signed-manifest hashes, source commit, version and publisher-key fingerprint.
A separately pinned policy key assigns each gate to a distinct reviewer key;
each signed record covers every canonical criterion and the digest of a fresh,
structured, independently witnessed, non-synthetic evidence claim. The Gate 10
certifier is necessarily distinct from every prior reviewer and release key.

This is a custody and accountability boundary, not an oracle. The verifier
cannot establish that claims are truthful or reviewers authorized, so the
policy pin and evidence remain subject to independent external control. Even a
fully verified set reports only candidate readiness for an owner decision and
cannot assert owner, publication or production authorization. No real bundle
exists and the canonical matrix remains 0/10 accepted.

---

## Decision: hand candidate completion to maintenance exit durably — 2026-12-02

Exact candidate bytes and verified database postconditions are not sufficient to
delete both recovery journals in one unrecorded step. Candidate finalization
therefore persists a MACed migration-journal intent, atomically publishes a
separate lease-bound completion receipt, retires the source journal, records
that boundary, and only then retires the migration journal. Every invocation
reauthenticates both releases/stages, installed source, journal bindings,
database identity and every signed forward verifier from the baseline stage.

The completion receipt is a handoff, not an activation authorization. It keeps
InstallationGate, Pro admission, lease release and overlapping recovery closed
after both journals are gone. Maintenance exit removes the ordinary marker
first and the completion receipt second; a process lost between those steps can
resume only with the same private lease, while the receipt still blocks serving.
The handoff itself is atomically published from a separately fsynced temporary
inode so loss before rename is retryable and loss after rename is inspectable.
Operator acknowledgments do not prove external quiescence, and this supplies no
power-loss, real-host or independent acceptance evidence. Gate 9 remains open.

---

## Decision: derive source recovery from the signed installed prefix — 2026-12-02

A second mutable source cursor would create another crash boundary that could
disagree with installed bytes. Migration-bearing source activation therefore
retains the immutable source receipt and MACed migration receipt and treats the
recognized ordered plan-v3 prefix as the recovery authority. Only the verified
baseline-stage coordinator may apply or reverse one operation, and only after
the database receipt proves the complete signed migration prefix. Each result is
fsynced and independently reclassified before success is reported.

The candidate endpoint deliberately keeps both journals and maintenance. On
rollback, candidate database state stays in place until source is exactly the
signed baseline; only then can the existing database inverse state machine run.
Operator stop acknowledgments are prerequisites, not evidence of independent
quiescence, so external serving/writer/worker and production authorization
remain false. This decision closes no gate without real-host power-loss,
quiescence, cutover/rollback and independent acceptance evidence.

---

## Decision: sign evidence completeness without signing authorization — 2026-12-02

Separate valid artifact signatures do not prove that the source, upgrade, documentation and gate report were reviewed as one candidate. A deterministic top-level manifest therefore hashes both complete artifact quartets, required signed documentation and the exact raw ten-gate report, while carrying the authenticated source commit and canonical publisher-key fingerprint. The verifier first authenticates that manifest, then recomputes it from every supplied input; substituting even semantically equivalent matrix bytes is a different evidence set.

A publisher signature is still not an owner release decision. This format can report candidate eligibility only from a structurally complete, internally consistent zero-open-gate matrix with production readiness true, and it hard-codes owner and publication authorization false. Any later authorization record must be a separate explicitly approved artifact and must not retroactively change this evidence record. Independent rebuild, key/channel custody and external acceptance remain required.

---

## Decision: bind publisher bytes to a clean Git HEAD — 2026-12-02

A content manifest alone cannot say which reviewed revision the publisher intended to package. The real builder therefore refuses to run outside a Git checkout or with any tracked/untracked change, then embeds exact lowercase `HEAD` as `SOURCE_COMMIT`. That file is part of the hashed ZIP inventory and the same value is a signed manifest field; verifiers require both to agree. The joint release-set receipt will not accept a legacy archive without it.

Generic archive verification remains backward compatible because historical baselines and synthetic transition fixtures predate the marker. This commit identity is still a publisher-side claim: independent rebuild/review custody and trusted Git/release-channel policy must establish that the commit itself was accepted.

---

## Decision: remove ZIP metadata from the release identity — 2026-12-02

An archive checksum should identify publisher bytes, not directory traversal order, source mtimes, build time or a deflate implementation. Both builders therefore write paths in lexical order with one ZIP-floor timestamp, fixed regular-file mode and `CM_STORE`. Stored entries trade a modest size increase for reproducibility across repeated supported builds and avoid compressor-version output differences. Independent archive inventory still authenticates every path and byte before publication.

This is only the deterministic construction layer. An official candidate must additionally bind the exact Git commit/toolchain, retain an independent rebuild comparison, authenticate the complete release set and pass all operational gates before owner authorization.

---

## Decision: derive upgrades only from an authenticated universal package — 2026-12-02

A second package assembled independently from the working tree could silently diverge from the install artifact or become an unofficial Pro build. The upgrade builder therefore accepts only a complete source ZIP with a valid detached source signature and independently pinned public key, selects the established runtime allowlist from those authenticated bytes, and requires exact digest equality afterward. The upgrade has its own signed `adult-core-upgrade-v1` type so neither artifact's signature can be substituted for the other. Joint verification binds both checksum files, signatures, versions and inventories.

The upgrade deliberately omits installer, tests, general maintainer/build/signing scripts, docs, themes/modules and all customer-owned configuration/storage. It is not independently installable and does not activate or overwrite a site. A positive cryptographic receipt always retains `production_ready=false` and `owner_authorized=false`; real predecessor compatibility, database migration, quiescence, rollback, host drills, key custody and ten-gate authorization are separate evidence.

---

## Decision: quarantine neither-verifier DDL before any reviewed repair — 2026-12-02

A forward or rollback intent can survive while MySQL has auto-committed only part of its DDL. When both independently launched signed verifiers refuse, the journal now persists a direction-specific authenticated quarantine rather than retaining a state that might later become eligible for automatic method execution. No mutation action accepts that state. External repair is deliberately outside Adult Core: the operator policy requires preserved evidence, an isolated restored rehearsal and approval by both the release owner and an independent database reviewer. The only software transition afterward, `reclassify-ambiguity`, runs both verifiers without running forward or rollback and accepts exactly one signed postcondition. This gives the incident a fail-closed machine state without pretending the application can authorize ad hoc production SQL.

---

## Decision: child-owned mutex and authenticated orphan request govern parent-loss recovery — 2026-12-02

The parent provisioning connection disappears when its process is killed, but an already launched candidate child can remain alive and continue auto-committing SQL. Therefore the child must own a distinct MySQL advisory mutex for its entire lifetime. Before exec, the launcher replaces every verified inherited descriptor above stderr so the child cannot keep the parent's PDO socket or local request-lock flock alive. The parent publishes one fixed private request with file/directory fsync, exact readback, current-journal SHA-256 and lease-token MAC before launch. The child reports ready only after mutex ownership and blocks until that same parent sends `GO` and closes the authorization pipe; parent loss before release cannot leave a child eligible to execute candidate code. A replacement parent first proves the child mutex is free, then authenticates that exact orphan request against the unchanged journal before removing it durably. HTTP, Pro admission, maintenance exit, lease release and unrelated console recovery treat the request path itself as fail-closed state.

Intent-only actions deliberately exit before worker launch. Recovery from intent first tests the desired postcondition; if false, it may run the method only when the opposite verifier proves the clean starting condition. A committed-unverified method is never rerun, and neither-verifier success remains ambiguous. Real MySQL/MariaDB tests kill the parent while the child sleeps after forward or inverse SQL commits, require recovery refusal while the mutex is owned, then require fresh verification and exact baseline restoration after worker exit. This is process-loss evidence, not separate-identity/network confinement, independent writer quiescence, storage power-loss safety, real-host rollback, or Gate 9 closure.

---

## Decision: persist every migration method boundary before trusting its result — 2026-12-02

MySQL auto-committing DDL creates two distinct unknown windows: after an intent is durable but before the parent knows whether the worker ran, and after the method returns but before its outcome is independently verified. The migration journal therefore advances only by atomic, token-MACed replacements: forward or rollback intent first, committed-unverified next, then a verified index only after a fresh signed-stage worker. Recovery never retries ambiguous forward DDL or interprets a missing ledger row as proof that no partial schema change occurred. An operator may explicitly invoke the authenticated inverse, while a rollback interruption remains fail-closed until its verifier succeeds. The worker request itself is bound to the exact journal digest and the candidate stage is sealed read-only.

This state machine is repository recovery machinery, not evidence that unrelated database writers, source serving or Pro workers stopped. It does not coordinate source activation and does not prove storage behavior under power loss, so Gate 9 remains open for real-host quiescence, crash/power-loss drills and independent certification.

---

## Decision: persist migration intent before any auto-committing DDL — 2026-12-02

MySQL DDL may commit outside the caller's transaction, so an operator acknowledgment or in-memory coordinator cannot be the recovery authority. A migration-bearing source transition must first publish an owner-MACed, fsynced receipt that binds the exact authenticated source journal, signed ordered protocol, clean ledger and database identity under the existing maintenance and provisioning locks. Any unexplained receipt blocks reopen and other recovery paths. The initial state is intentionally non-executable and can be cancelled only while the signed candidate IDs remain absent. The later executor durably changes that receipt before launching each migration worker and uses fresh bound verification to classify recovery. This avoids claiming that ledger absence alone proves no partial DDL. The receipt remains prerequisite evidence rather than source activation or power-loss certification.

---

## Decision: register purchased delivery but keep provider trust owner-private — 2026-12-01

Test-only front-controller injection could verify the range primitive but could not prove that the shipped site contained the intended route, gallery controls or revocation behavior. The production front controller therefore registers one fixed same-origin MP4 path. Activation is not a browser/admin toggle: a strict owner-private record names one reviewed provider namespace and the ledger query must match it exactly. Missing, malformed, linked, public or mutable records leave both purchased gallery discovery and download delivery off. Every request remains a bounded single range and repeats current session, license, payment, consent, moderation and binding authorization around exact-byte verification. The browser assembles only a complete verified object in memory after explicit user action and retains no partial download.

This decision does not make the activation record payment evidence or provider approval. A reviewed official adapter must authenticate and project real purchase/refund/chargeback events, and real-host financial, security, browser and load acceptance remains required before any gate may close.

---

## Decision: incident recovery is a new trust decision, not an availability shortcut — 2026-12-01

A written runbook is useful only if it preserves the application's fail-closed boundaries during pressure. The shipped procedure therefore requires hosting-edge isolation when disclosure/source compromise is possible, because the local source-maintenance marker covers cooperating dynamic PHP only. It keeps unexplained markers and original evidence, separates Pro supervisor stop from the bounded application drain, routes provider/legal decisions to named external authorities and rebuilds on a clean host rather than declaring an in-place repair trusted. Publication, payments, licensing and workers reopen separately after category-specific reconciliation and independent review. The repository never stores site contacts/secrets and the document cannot count as an exercised incident control; Gate 10 still requires site-specific completion, real Lite/Pro drills and independent audit.

---

## Decision: authenticate guest reachability without advertising executable capability — 2026-12-01

The operator needs a bounded way to distinguish an unavailable guest worker from one that can complete the authenticated local protocol, but that observation must not become a production capability grant. The CLI probe therefore requires a READY site and current signed Pro license, reads the separate protocol key only from standard input, and sends two fresh built-in challenges with different expected results through the fixed socket. Its report is deliberately redacted and keeps OS isolation, capability advertisement and production readiness false. Customer modules, package registry state and HTTP host inspection are untouched. Only independent VPS confinement and trust review may advance the Gate 7 production decision.

---

## ADR — six exact Adult_Core products over generic Cajun Web Pro cadence — 2026-12-01

Keep Adult_Core explicit and Cajun Web Pro generic. Adult_Core recognizes only Lite/Pro × one-time/monthly/annual product-bound SKUs because it must derive a trusted edition and term before database work. Cajun Web Pro owns reusable `once`/`month`/`year` software-product cadence, configured prices, subscription consent, paid-through entitlement and renewal state for present and future software. Do not parse SKU suffixes, duplicate issuer/payment logic, create separate installers or silently mutate existing licenses. Same-edition key replacement may change plan but does not cancel prior billing; cross-edition changes still require the guarded in-place upgrade. A future true plan switch must retain source/target products, paid-through rights and terminal predecessor billing evidence.
---

## Decision: install provider-neutral billing storage without activating commerce — 2026-12-01

Billing replay, ownership, purchase, subscription and cancellation invariants cannot be operationally exercised if their tables exist only in isolated tests. m35 therefore provisions the existing ledgers through normal Admin Setup and makes their migration marker part of site health and the signed database contract. The migration deliberately does not create a route, credential, price, membership or entitlement: only a separately reviewed provider adapter may authenticate external evidence and invoke trusted projections. Ambiguous cancellation dispatch remains reserved for reconciliation rather than automatic retry. This advances Gate 4 installation evidence without selecting a processor or claiming financial acceptance.

---

## Decision: performer consent is scoped to retained media identity, not only a performer row — 2026-12-01

A generic consent timestamp cannot prove which content/media a performer authorized. m34 therefore requires provider-signed `content_id` plus a domain-separated digest over every retained media identity for a consent grant. Revocation requires the content but not a digest, so changed media cannot prevent withdrawal. The site stores only the digest and hashed provider reference, never raw documents or storage identities in the receipt. Legacy unscoped timestamps are fail-closed rather than backfilled. Human approval, publication, restoration and delivery repeat the current comparison. Exact-byte scanner/video integrity remains independent: consent scope never substitutes for malware, byte, identity or legal review. This advances the provider-neutral state machine without claiming a contracted provider or lawful policy.

---

## Decision: keep a favorable creator appeal separate from restoration — 2026-12-01

A site-local appeal is not permission to publish or a legal determination. m33 therefore records immutable creator-visible notices and one retained appeal without modifying the original case or any content/media state. Moderators may uphold an appeal, but only owner/admin may grant a separate renewed review, and only while a retained case remains `quarantined / pending`. Blocking queries recognize that exact terminal outcome; every media, performer, plan, report, tier, presentation and final restoration check still runs later. Rejected content cannot use the path. Existing private resolution notes are not republished during backfill. This makes appeal review operationally meaningful without conflating it with restoration, erasure or approved jurisdictional policy.

## Decision: creator gallery presentation is a retained approval prerequisite — 2026-12-01

Gallery order, cover selection and accessible descriptions affect what entitled members receive, so creator-owned publication must not infer them from database insertion order. m32 stores complete append-only owner/admin revisions. A revision covers the exact retained media set, uses positions 1..N, selects exactly one cover and requires bounded UTF-8 descriptions. Adding/removing media makes the revision stale. First publication/restoration recheck it inside the locked media transaction; member detail repeats the check and fails closed. Presentation metadata never changes media review or content state, and published content is not mutable through this path. This separates customer-facing presentation from scanner/provider and final safety decisions while preserving review history.

---

## Decision: quarantined registered video needs two renewed decisions — 2026-12-01

Quarantine must immediately demote registered HLS media to pending so all approved binding and member-delivery reads fail. Reopening the prior publication is deliberately not one operation: an active owner/admin first renews only the media decision against the authenticated pending binding, fresh clean exact-manifest receipt and fully reverified retained outputs; the parent remains `quarantined / pending`. A later owner/admin content decision reauthenticates the approved binding outside the SQL transaction, then locks and rechecks registration, terminal processing state, scan freshness and the existing performer/report/takedown/tier/title/visibility conditions before restoration. Report closure, scan callbacks, processing review and renewed media approval cannot publish. This preserves immediate revocation and separates technical media evidence from the final safety decision; it does not substitute for external scanner/provider, legal or host acceptance.

---

## Decision: scanner evidence and owner result are separate, and neither publishes — 2026-12-01

m29 accepts only a signed assertion naming the exact retained m28 manifest hash. The site reauthenticates that manifest and every output before retaining the immutable scanner receipt. Clean scan changes only `pending_scan` to `pending_review`; an active owner/admin separately repeats current authorization and exact-output checks before an approved or rejected terminal processing result. Infected results fail closed, error results return to scan pending, and conflicting event replay is refused. Terminal approval remains outside `ac_media`, delivery and gallery publication so infrastructure evidence cannot unlock customers.

---

## Decision: processing output is retained pending evidence, not worker success — 2026-12-01

m28 gives each claimed attempt fresh derived-output keys, re-verifies normalized MP4, thumbnail and every signed HLS object, and retains a site-HMAC canonical manifest. The attempt may enter only `pending_scan`; the parent job remains `processing`. A worker cannot create `ac_media`, approve its own output, grant delivery or publish. Failed and stale attempts remain append-only and their partial private outputs are not automatically deleted because ownership cannot be safely guessed after a crash. A later transition must bind an exact scanner receipt and separate owner review before recording terminal success.

---

## Decision: worker claims cannot assert processing success — 2026-12-01

m27 separates queue/claim evidence from future processing results. An owner/admin may queue only a rehashed authorized Pro input; a console worker receives a one-time token and can currently report only failure. The token itself is never persisted, retries are capped at three, and there is no `done` state. A future success transition must first bind exact derived manifests, scans and human review, preventing an infrastructure claim from becoming media approval or publication.

---

## Decision: raw creator video is a retained input, never a delivery media row — 2026-12-01

Creator MP4 uploads are recorded in a separate m26 ledger and owner-only Pro workspace. They do not enter `ac_media` until a future processing workflow has produced and independently validated exact derived assets. Withdrawal and rejection retain bytes/evidence. Only owner/admin may authorize later processing after plan submission, and that authorization cannot approve performers or publish. This prevents raw unprocessed video from accidentally satisfying existing gallery/entitlement predicates while allowing Gate 5/6 work to proceed incrementally.

---

## ADR — Restoration is a new decision, never report closure or callback behavior — 2026-12-01

Restore only an earlier member/paid publication that remains quarantined and pending. A scanner callback, provider callback, report disposition or creator-takedown disposition must never restore automatically. Require active owner/admin permission, renewed human approval for every pending exact image and changed performer record, and a final locked recheck of all scans, roster evidence, reports, creator-plan submission, open/retained takedowns, tiers, title and visibility. Retained creator takedowns deliberately remain quarantined; rejected and private content have no restoration branch. Preserve the original visibility and append a distinct audit. This internal control does not establish provider, legal or hosted acceptance.

---

## ADR — Scanner evidence and first publication are separate authorities — 2026-12-01

Accept a scanner result only through a disabled-by-default, HTTPS/HMAC adapter and only when its signed SHA-256 matches the current locked private file. Retain immutable decisions and make the latest cross-provider event govern. A clean result returns media to pending; it never approves or publishes. Give only active owner/admin roles the separate `content.publish` permission. Require human approval for each currently clean image and each performer record with both independent assertions, then recheck the entire draft, exact bytes, safe container, roster, reports, takedowns, creator submission, tier and actor in the first-publication transaction. Refuse quarantined/rejected restoration in this path. A later infected result must reject the asset and quarantine delivery. If the creator later withdraws the still-submitted mapped plan, quarantine the publication and return non-rejected media to pending in the withdrawal transaction before reopening editing. This architecture does not certify a scanner/provider or satisfy legal/host acceptance.

---

## ADR — Creator takedowns are immediate, retained, and monotonic — 2026-12-01

Treat a creator whole-content takedown as a restrictive case, never as an approval or reversible publication control. Require the active confirmed local creator, owned content bridge and exact plan revision under locks; retain the bounded private reason and quarantine content in the same transaction. Enforce one open case per plan in the database. A current moderator may only retain quarantine or reject content and media, with resolver/note/audit evidence. Do not offer restore, publish or silent physical deletion. The retained ledger supports local operational review but is not a legally approved erasure/retention, notice, appeal or response-SLA program; external policy and acceptance remain mandatory.

---

## ADR — Private still images have no original-binary storage path — 2026-12-01

Require complete GD JPEG/PNG/WebP decoding and encoding for administrator and creator moderation intake. Treat the uploaded container as untrusted input: bound its size and decoded dimensions, decode it, write a fresh same-format representation into owner-only private storage, flush it, and independently recheck the stored MIME, dimensions, byte limit and strict metadata-free container policy. Do not fall back to moving original bytes when codecs are absent; withhold the upload form and report the optional host capability instead. Re-encoding removes metadata and trailing polyglot payloads but is explicitly not antivirus, content classification, identity/consent verification or publishing authority.

---

## ADR — Creator withdrawal rejects but retains pending evidence — 2026-12-01

A creator-requested withdrawal is a state transition, not physical erasure. Permit only the active local creator who owns the revision-matched plan to move one still-pending mapped image to rejected. Lock the same private content/media records used by moderator rejection, append a generic audit, and immediately deny preview/delivery. Retain the private blob because silent deletion would destroy moderation, incident and potential legal-retention evidence; a future independently reviewed retention/erasure policy must govern physical removal. Withdrawal grants no approval or publication authority and does not substitute for a complete takedown case workflow.

---

## ADR — Creator media uses a private moderation ownership bridge — 2026-12-01

A creator plan remains the authoritative creator-owned planning record. When its owner first stages an image, create one separately governed `ac_content` draft and bind it through a unique foreign-key bridge; do not turn all text plans into content records and do not give creators moderation transitions. Require an active local creator grant, confirmed member email, nonsuspended member, owned private plan, exact revision, CSRF and a real HTTP upload. Store only through `PrivateMedia`, begin content/media as private pending, retain a generic numeric audit, and expose counts—not storage keys or public media URLs—to the creator. Suspension must serialize ahead of writes. Approval/publication stays absent until independent age/identity/consent and operational acceptance exist. Gate 5 remains open.

---

## ADR — Provider payment references are globally single-purpose per installation (2026-12-01)

A verified provider payment reference may fund exactly one immutable Adult Core product attempt within its provider namespace. Purchases and subscription periods therefore share `ac_payment_identities` rather than relying only on separate table-local unique keys. The claim is inserted in the same transaction as registration; verified projections and read-only paid predicates require the exact kind and target. A missing or mismatched claim denies access. Explicit migration may backfill only unambiguous existing ledgers while application writers are quiesced; any cross-product historical collision requires manual reconciliation and must not be hidden with `INSERT IGNORE`. This invariant does not authenticate callbacks, perform checkout, settle funds or substitute for an approved adult-content processor.

---

## Bounded database maintenance inventory evidence (development)

Read-only installed migration audits now limit database result sets at the query boundary (maximum plus one for overflow detection), and hash the sorted Adult Core InnoDB table names without disclosing them. Token-owned maintenance compares both migration and table-inventory fingerprints across its two scans; equal-count table substitutions no longer appear identical. Disposable MySQL/MariaDB tests cover a same-count table rename and restored inventory, and verify CLI evidence parity. The source lease parameter is marked sensitive. This is not a full schema digest, transaction drain, or database rollback; all ten release gates remain open.

---

## Fail-closed commercial release authorization (development)

`ReleaseReadiness::productionReady()` explicitly denies authorization until independent external signoff verification is implemented; an accidentally empty checklist cannot approve launch. `scripts/release-check.php` now requires CLI execution, rejects unexpected arguments, and reports an empty checklist as blocked. Regression coverage checks both CLI outputs, unsupported arguments and an isolated empty-checklist fixture. This is a release-control hardening change, not external acceptance or production authorization; all ten workstreams remain open.

---

## ADR — Explicit local creator grants; no creator applications or central platform (2026-11-21)

Each customer independently installs Adult_Core. Only that installation's active owner/admin may enable a private, text-only creator workspace for an **existing local member with confirmed email**. This is a local permission record, not a centrally hosted creator identity or a vendor application. The member's existing login remains unchanged and no admin password is required per routine change. `CreatorSchema` adds only private owner-managed profile records, private planning drafts and numeric local audit events; its repository has no upload/publish/approve/billing/verification behavior. The former unsolicited creator-application workflow remains reverted. Email confirmation is **not** age/identity/consent verification. Nothing in this local feature closes commercial adult-content compliance or real-host launch gates.

---

## ADR — Creator accounts are site-owner controlled, not a software-platform application (2026-11-21)

Adult_Core is **one self-hosted software product installed separately on each customer's own hosting**, never a SaaS creator network. A customer's **Cajun Web Pro software license** selects Lite or Pro at installation; it does **not** create a centrally hosted site, require creator approval by the Adult_Core vendor, or confer access to any shared creator network.

Creator accounts, if implemented, belong solely to the **individual installed website** and are managed locally by **that site's owner/admin**, with local roles and content permissions. A vendor-facing or mandatory creator application/approval workflow is explicitly out of scope. The unrequested experimental `/members/creator` and `/admin/creators` intake was reverted before release. Future creator dashboards can be designed as locally provisioned capabilities, without bypassing independent adult age/identity, performer consent, moderation, payment or hosting requirements.

---

## ADR — Shared public-root safety is an installer prerequisite (2026-11-21)

The exact pathname of a web document root is not sufficient to prove safe application hosting. A malicious or accidental public PHP file, symlink, copied private tree or missing Apache rule can expose private code/data even if `realpath(document_root) === realpath(public/)`. Centralize read-only source-tree checks in `PublicRootSafety`, reuse them from the deployment preflight and `HostInspector`, and make the existing Lite/Pro `public_docroot` capability conditional on those checks. Reject unsafe layouts **before transmitting the customer license key or creating the MySQL schema**, without modifying installed edition manifests or allowing Pro to downgrade. Source archive verification must require this scanner and bundled `.htaccess`. No local scan is a substitute for independent HTTPS routing and real-host acceptance.

---

## ADR — Explicitly verified private backup vault and coordinated maintenance (2026-11-20)

A backup copy is not trusted merely because the encrypted file exists or `fwrite()` succeeded. Independently authenticate and structurally validate complete files and signed installation state after transfer; delete only known-name old *verified* archives, after a new verified copy is durable. No filename or mount path can establish remote replication. To support shared hosting with no background service, provide optional CLI/cron entry points while refusing ordinary jobs unless the operator confirms traffic and writers are drained. Backup maintenance fails new HTTP routes closed and crash markers persist. No claim of automatic Pro-agent control, real point-in-time consistency or hosted recovery readiness follows from these controls.

---

## 2026-11-20 — First-party TOTP MFA, no external secret-sharing

An authenticated password login for an MFA-enrolled administrator becomes an unprivileged, expiring challenge, not a regular admin session. Use RFC 6238 TOTP and app-key-encrypted secrets, with single-use HMAC recovery codes and authenticated, replay-safe consumption. Do not outsource enrollment QR creation to a third-party service or bypass MFA during vendor-license recovery; `/admin/mfa` is explicitly allowed by the commercial-license gate. Existing installations may add the schema through the authorized setup route and a prior enrollment marker blocks table/row-deletion downgrade. No public adult media, billing or licensing verification changes.

## ADR — In-place edition upgrade and crash containment (0.8.6.5-upgrade-dev)

A Lite-to-Pro change is an **edition metadata transition**, never a new installation and never a web-form edition override. It requires a new vendor-authorized Pro SKU, the original licensed domain, verified host Pro agent/capabilities, and strict permission + step-up credential check. Since MySQL and filesystem edits cannot commit together, create a private HMAC-authenticated snapshot of existing signed install/license metadata, write a maintenance sentinel **before** DB mutation, then update the DB, private license file, HMAC receipt, and signed marker. Clear the sentinel only after consistency checks; on ordinary exceptions restore Lite, and on process crash require operator-side CLI rollback. This does not back up content/media or promise zero downtime on active clients; production users must perform an off-server full backup and maintenance window. Do not implicitly enable unimplemented Pro features or trust user-selected edition values.

## Design decisions — edition-bound monthly licensing (2026-11-20)

Version `0.8.6.4-license-dev`: **one installable software**, key-selects Lite/Pro and either one-time or monthly term via Cajun Web Pro's four separate product SKUs. Pro eligibility is independently enforced from verified host capabilities; cross-edition license replacement is blocked until safe migration is implemented. Paid static add-ons may declare signed `license_sku` and require a distinct vendor key before enabling; runtime eligibility rechecks signed entitlement caches. Lite admin displays disabled Pro-only features with **Pro Version Only** and an upgrade link to https://cajunwebpro.com (placeholder). No customer payment or live license issuance was performed. The earlier single SKU is retired for new installs; existing installations require a matching replacement key. Operator must register catalog offerings and test actual monthly billing externally. Details: `docs/CAJUN_WEB_PRO_LICENSING.md`. Release 1.0 still blocked by production compliance, payment, streaming and security gates.

## 2026-11-20 — visual cutout geometry and safety

Store integer X/Y/Width percentages as additive design settings rather than editor-generated HTML or arbitrary CSS. Render only constants interpolated from strict validation to `/design.css` (no user-authored style strings). The editor communicates with the existing authenticated CSRF-protected route and cannot change the public-safe media flag; private images remain preview-only. Avoid per-image public endpoints, public storage exposure, unsandboxed plugins, or duplicate theme IDs. Existing images have legacy size presets converted once on upgrade.

## Visual design and decorative media separation (0.8.6-design-dev)

- Core-shipped audited theme layouts differ structurally and are CSS/escaped-PHP only. Signed external packages remain data-only: accepting a package never runs uploaded PHP/JS/HTML.
- The editor stores escaped **plain text** with existing `PageRepository`; preview `contenteditable` is only an admin UI convenience. All mutations require authenticated admin, CSRF and HTTPS.
- Decorative homepage photographs live separately in `storage/design-assets` (not `ac_media`), default private, and are public only after explicit non-explicit/rights-cleared acknowledgment, selected asset, and published homepage. This is NOT an age/performer consent approval mechanism and must not replace protected adult-media authorization.
- Custom accent CSS is server-generated from a strict `#RRGGBB` value through `/design.css`, rather than injecting inline HTML styles or scripts from stored content.

## 2026-12-08 — Front-end theme editing reuses m40 rather than creating a composite draft

The main live editor may project authenticated signed-default and current theme assignments onto the actual rendered page, but it does not own another theme document. Source replacement and bounded responsive/effect edits serialize the complete existing `ThemeCustomization` record and submit it to `ThemeSlotStudioController`. That controller retains package-lock-before-theme-mutex ordering, CSRF, optimistic revision, canonical decode, local creator-byte verification and the separately confirmed publication snapshot.

Only freshly verified package catalog keys and existing Design Image IDs reach the browser. The live editor accepts no path, URL, markup, package code or upload, and its same-page return is derived from a stable slug whose normalized theme page must match the mutation scope. Signed defaults are projected separately from current assignments so removing an override immediately previews the true verified default instead of the prior replacement. Layout and theme undo stacks remain deliberately separate until a reviewed cross-authority transaction/recovery design exists.

This is an implementation boundary, not complete-editor, visual-design, hosting, accessibility/security, packaging or commercial acceptance. All ten gates remain open.

---

## 2026-11-20 — Unified, script-free premium UI

All web-facing layouts live in `src/UI/Layout.php`, with truthful dashboard components in `src/UI/Dashboard.php`. Controllers continue performing authorization, validation and escaping before calling layout helpers. Layout methods escape titles, nav names and site branding and only accept trusted HTML assembled by server controllers. The UI does **not** introduce client-side executable scripts, remote web fonts or external analytics. Admin sidebars are rendered only after the existing gate and authenticated role revalidation; login and errors use a guest shell. Selected verified theme CSS can still override presentation, but signed assets never execute PHP or JavaScript. The design has no capability to publish unverified content or grant entitlements.

## 2026-11-20 — Member password resets and session revocation

- Member password recovery requires a previously **confirmed** email address, not self-reported age. Only `member` roles can reset through public routes; admin MFA and admin recovery stay separate.
- Store only random reset token SHA-256 digests in MySQL, with 30-minute expiry and 5-minute issuance cooldown. GET previews do not consume tokens; CSRF POST does.
- Store per-member `session_generation` in an additive recovery table. Password-reset transactions increment the value, and member plus private-media endpoints compare it on each request to revoke older sessions. Missing table/migration fails closed.
- Use a neutral response for known/unknown recovery emails, fixed HTTPS site origin and minimal PHP `mail()` adapter until a professional mail provider is selected. No real email-delivery certification.


## 2026-11-20 — Explicit separation of email ownership and adult verification

Email confirmation is a one-time hashed token delivered to an account's email address. It never changes member status to active and never grants a paid or age-verified entitlement. Database and HTTP checks require a confirmed email before private content access. Hosts may opt in to an origin-pinned PHP mail adapter; no recipient link is derived from a request Host header. A link GET is side-effect free and POST has CSRF protection to avoid scanner-triggered confirmation. Provider-reviewed identity/age and consent remain separate workflows.
## 2026-11-20 — Verification and release safety decisions

1. External verification evidence is transported through a disabled-by-default signed adapter. No real provider is included, and administrators cannot self-certify age or consent. Revocations deny access; event ordering prevents delayed verification from undoing revocation.
2. The content access predicate requires an explicit number of performers and exactly that many complete approved records. When the number is unknown, deny access rather than guess.
3. Backups may contain personal/sensitive records. Ship only authenticated encrypted snapshot foundations and never put secret keys, ID documents or plaintext DB exports under the public root. Do not call these a complete production restore solution.
4. A detached signed release manifest by itself cannot guarantee a safe automatic update. Require tested staged extraction, payload digest checking, migration rollback and full restoration before enabling 1.0 update workflows.

## ADR — Report-first quarantining and audit without publication (2026-11-20, 0.8.1-dev)

A report is treated as a high-severity safety signal. `ModerationRepository::submitReport()` locks the content row, inserts a report, marks its content quarantined and resets media review states within one database transaction. The entitlement check additionally denies access when any report is open. Unknown IDs receive the same member-facing confirmation; duplicate submissions by one member are suppressed for 24 hours. Administrator actions require a reason and append to a private review log. **There is no approve/publish action:** a human flag alone cannot establish complete performer identification/consent, verified adult status, or lawful content. Closing a report never automatically reinstates quarantined content. This prioritizes safety but creates denial-of-service potential from fraudulent reporter accounts; email verification, abuse controls, appeals and incident response are required before production.

## 2026-11-20 / New development decisions

- Plain-text public page renderer is deliberately trusted code; uploaded themes are signed CSS only and cannot include server-side executable templates.
- New member registration is pending by default and not an age verification or member entitlement.
- Private content serving defaults to denied until independent age-verification records, moderator approval, consent evidence and membership entitlement exist. No media upload/publishing UI is enabled yet.
- Pro HMAC jobs are received and deduplicated without executing shell commands or FFmpeg; 1.0 production release stays blocked pending independent validation.

# Architecture decision record

## ADR-001 — Self-hosted editions, no SaaS (2026-11-20)
Customers install Adult_Core independently with their own domains, hosting, and databases. Lite targets shared hosting; Pro targets supported VPS installations. No centralized customer billing or shared SaaS control plane is required.

## ADR-002 — Capabilities, not host labels (2026-11-20)
Environment detection uses PHP requirements and authenticated Pro-agent checks; cannot reliably tell shared/VPS from PHP metadata alone. Pro is selected only when its services are actually available. Module manifests enforce edition and capability requirements.

## ADR-003 — Removable install folder + fail-closed gate (2026-11-20)
Installation resources belong in top-level `install/`, not `public/install/`. The `public/index.php` front controller invokes them only in `setup_required`. A completed installation must have a valid marker **and** have its install folder removed before permitting frontend/admin access. This prevents the installer from staying exposed after setup and makes cleanup mandatory. M2 implemented the marker writer after schema/admin verification; production MySQL integration remains unverified locally. MySQL DDL itself is not transactional.

## ADR-004 — Web-root isolation (2026-11-20)
Only `public/` is exposed as the document root; private PHP and install state live above it. A future compatible host with no way to set a safe document root must be rejected, not silently installed into a publicly accessible application root.

## ADR-005 — One core, distinct capability-gated add-ons (2026-11-20)
Maintain shared core code and edition manifests. Installing and running add-ons must validate core version, declared edition, dependencies and actual capabilities. Package integrity/signature checks and safe runtime enforcement are still pending.

## ADR-006 — Signed completion marker and single-use fresh database (2026-11-20)

A JSON flag alone can be forged or accidentally copied. M2 generates a private application key and signs the installation completion marker with HMAC-SHA256; the access gate also requires a private DB config. Only verified completion followed by manual removal of `install/` unlocks the route guard. A fresh MySQL schema is required and existing Adult Core tables cause a hard stop. Because MySQL DDL isn't rollback-safe, partial installs require manual recovery using a new disposable database or a trusted backup; no web-based reset endpoint is provided.

## ADR-007 — Shared-host security envelope (2026-11-20)

The installation form requires HTTPS except for loopback development; CSRF, HttpOnly SameSite installer sessions, filesystem-backed attempt rate limiting, initial password hashing, and private atomic configuration files. Do not expose database diagnostics, session secrets or raw credentials to HTTP responses or audit logs. PHP `PASSWORD_DEFAULT` currently uses bcrypt; installation passwords are limited to 72 bytes to avoid silent truncation. Production app/session security remains part of M3.

## ADR-008 — Capability gate is distinct from a deployable Pro runtime (2026-11-20)

A successful Pro-agent probe qualifies a provisional Pro edition, but `scripts/pro-agent-demo.py` is *not* a production worker/streaming system. Do not advertise advanced Pro features as ready until M7 has been implemented and tested independently. Add-on manifests remain a compatibility contract, not a complete signed package loader.

## ADR-009 — Server-verified administrator authentication (2026-11-20)

The first `ac_users` admin created by installation authenticates with the existing password hash. A private server-side PHP session stores only the user ID/timestamps, never a role claim: the role and account existence are checked in MySQL on each protected admin request. Unknown roles and permissions default to denied. Login rotates the session ID; idle/absolute timeouts and POST CSRF prevent stale-session reuse and logout CSRF. Filesystem-backed login throttling runs without Redis or long-lived workers so shared hosting can support Lite. No admin access is possible until the existing mandatory installer removal gate is satisfied.

The M3 dashboard is intentionally read-only. It does not imply that private content, age verification, billing, moderator administration or production membership access are ready. PHP session and rate-limit stores may need redesign if the product later supports multiple PHP web nodes sharing a session pool.

## ADR-010 — Signed data-only extensions first; no upload-and-execute PHP (2026-11-20)

M4 uses publisher allowlisted public keys, OpenSSL SHA-256 verification over **exact** `package.json` bytes and per-asset SHA-256. Packages are private, stored outside `public/`, and never executed or served as live themes. Uploads use `PharData` ZIP parsing to avoid requiring `ext-zip` on shared hosting. File-size/entry-type constraints and explicit path validation guard against unsafe archives. Install/activate/runtime eligibility checks are separate and fail closed for Lite/Pro incompatibility, corrupt packages, invalid dependencies and expired capabilities. Trust anchors can only be installed by the site operator outside the browser upload flow.

This deliberately leaves executable plugin APIs, theme rendering, migrations and update/rollback until later milestones. A package publisher signature is **not** a sandbox, and auto-executing signed third-party PHP without review would be inappropriate for a shared-host deployment.

## 2026-11-20 — Defer production launch pending security integration

Theme runtime serves only signed static CSS; neither PHP nor JavaScript from uploaded packages runs in the core. Member data migrations are deliberately not installed automatically until disposable-MySQL and recovery coverage is in place. Billing provider adapters and media streaming are separate, reviewed integrations; cryptographic helper classes do not confer production readiness.

## ADR — Reuse Cajun Web Pro's software licensing authority (2026-11-20)

Adult_Core does not fork the Cajun_Web license generator. It calls Cajun Web Pro's fixed HTTPS `POST /api/validate.php` with the exact catalog SKU `SOFTWARE-ADULT-CORE`, key and canonical registered domain. Do not authorize missing-SKU/unknown-product responses, or treat HTTP200+`authorized:false` as an outage. Product SKU and vendor-issued entitlements require a separate owner configuration on Cajun Web Pro; don't write to its complex payment infrastructure to bootstrap or fake a license.

First-install vendor positive proof precedes MySQL DDL; a private file and HMAC-signed last-success cache enable bounded rate-limited revalidation without hammering vendor APIs. A known denial blocks immediately; transient vendor failures permit up to 72h from the last trusted success and otherwise block. A legacy installation must activate via the authenticated `/admin/license` repair route; the top-level `install/` deletion requirement and signed completion marker remain independent prerequisites. License keys never belong in Git, public HTML, JS, release ZIPs or audit logs.

## Staging licensing evidence custody (development)

The private key reader and offline report reviewer reject multiply linked files, including aliases in otherwise private directories. The key reader compares file identity, size, permissions and timestamps before and after reading and checks the path again. Synthetic CLI and unit regressions cover both original and hard-link aliases and acceptance after removal. This improves local custody only; it does not authenticate issuer evidence or complete the four-SKU live staging and billing acceptance. All ten launch gates remain open.

## Expanded external HTTPS staging controls (development)

The bounded 30-request staging audit checks direct access to the private installer PHP entrypoint, both edition configuration files, and six private source/backup maintenance or recovery state files, including the fixed migration-worker request. The expected preinstall redirect remains limited to `/install/`; installed sites must deny these paths. HTTP 429 is inconclusive rather than a successful denial or a confirmed exposure, while any independent failed control still blocks the audit. Synthetic and local PHP HTTP regression coverage is extended; real TLS cPanel/VPS acceptance remains outstanding. All ten commercial release gates remain open.

## Prepared source journal custody and bounded detached inputs (development)

The prepared source transition journal now reopens and verifies its exact private receipt after flush/fsync before reporting success. The journal CLI reads each detached manifest, signature and trusted key with its own byte limit and stable regular single-link file identity; linked or changed inputs are refused. Regression coverage exercises actual CLI inspection, oversized and hard-linked input refusal, and preservation of a multiply linked prepared receipt. These checks do not implement live activation or database rollback; all ten production workstreams remain open.

## Database-scoped cooperative source maintenance exclusion (development)

Token-owned source maintenance database evidence now shares the existing nonblocking MySQL/MariaDB provisioning advisory mutex with installation, restoration, backup and edition transitions, verifying ownership across both ledger scans and releasing the mutex and local guard on success or failure. Disposable database tests exercise independent-session contention, retained ownership, cleanup after failure and CLI evidence. Independent SQL writers and external Pro workers remain unverified; no live source activation or release authorization. All ten launch gates remain open.

## Original Pro receipt admission validation (development)

All signed receipt audits, including token-owned source maintenance snapshots, now enforce the original signed envelope admission window and size bounds rather than checking those only when selecting pending jobs. Correctly MACed but impossible future/stale-at-admission terminal receipts refuse maintenance evidence; historically valid completed receipts remain auditable. The maintenance owner marker is reverified after the scan, and receipt/lease secrets are marked sensitive. Synthetic regression coverage verifies both audit and queue refusal and maintenance snapshot recovery. No independent worker shutdown or live source activation is certified; all ten release gates remain open.

## Read-only interrupted source transition classification (development)

The trusted offline preflight CLI accepts `--inspect-interruption` instead of `--verify-installed-db`. It authenticates both source archives and the private candidate stage, reconstructs the deterministic VERSION-last plan, and recognizes only an unchanged baseline, a strictly ordered partial prefix, or the full candidate inventory. Missing baseline files, unknown bytes, unsigned paths and out-of-order operations are refused. The inverse review order is descriptive only; the report explicitly denies journal authentication, external writer quiescence, database rollback and activation. Disposable signed integration tests exercise every prefix and negative cases. Run from a trusted separate checkout, not the interrupted site. All ten launch gates remain open.

### Experimental Pro executable guest worker

Gate 7: added a disposable WebAssembly worker with no imports, WASI, guest memory or tables, fixed boolean ABI, fuel and CPU limits, plus synthetic CI. Signed-package authorization and separately isolated Pro deployment remain unimplemented; no web routing or production approval. See docs/PRO_EXTENSION_WASM.md.

## Cooperative creator-video worker drain and content-permitted storage — 2026-12-01

Creator video processing remains a supervised one-job CLI rather than an in-process web daemon. Each invocation owns a stable private lifetime lock; a separately durable drain marker blocks later cooperating invocations. Drain request is deliberately non-destructive: an already active FFmpeg attempt must settle or be independently reconciled, and only subsequent observation of a free lock can report local quiescence. Marker corruption blocks resume. This makes the future systemd stop/maintenance sequence inspectable without pretending a filesystem lock controls SQL writers, other worker implementations or remote nodes.

Google Drive will not be implemented as an Adult Core adult-media store or CDN workaround. The official policy reviewed on 2026-12-01 prohibited distribution of sexually explicit material and said Drive is not a replacement CDN. The commercial requirement is corrected to an owner-selected provider whose contract permits the content and delivery model, followed by real credential, security, recovery and load acceptance. Existing S3-compatible code is only a private read boundary, not vendor approval.

## Finalize only an exact restricted static candidate — 2026-12-01

The prepared source journal may be released on the candidate side only for the narrow static allowlist already enforced by `StaticSourceRollback`: flat CSS/images and VERSION, no removed source, executable code, config or database-contract review. VERSION is the final forward operation, so a complete candidate observation is the commit point. Finalization redoes archive/stage/plan/lease/maintenance/receipt checks and leaves maintenance active, making reopen a separate operator decision. Partial states remain rollback-capable and journal-blocked. This is intentionally not generalized to application code until crash-safe database migration/rollback and independently proven writer/worker drain exist.

## Execute replacement-only application source from the signed baseline stage — 2026-12-02

Executable recovery must not load code from the installed tree while that tree is changing. The executable journal actions therefore verify that both `SourceTransitionJournal` and `ExecutableSourceRollback` are physically loaded from the independently authenticated private baseline stage. Only existing runtime files may change: a same-filesystem temporary file is flushed and atomically renamed, making a process interruption observable as exact baseline or exact candidate bytes. VERSION remains last. Additions/removals and their directory lifecycle stay refused until they have an equally durable protocol.

An unchanged publisher-signed database contract and absence of database-sensitive path changes are necessary but not independent compatibility proof, so every executable action also requires a distinct manual-review acknowledgment and continues to report independent schema compatibility false. Source-serving stop is likewise an operator acknowledgment, not verified external quiescence. Maintenance and the journal remain fail-closed through partial states; finalization removes only the journal. Database migrations/rollback, independent SQL/static/worker shutdown and production authorization remain separate Gate 9 requirements.

## Permit signed file lifecycle only under unchanged directory topology — 2026-12-02

Executable source additions and removals use the same baseline-stage recovery authority and deterministic journal prefix as replacements. An addition publishes a flushed mode-0644 file by same-filesystem rename into an already authenticated directory; a removal rechecks the exact stable signed file before unlink; rollback removes the addition or republishes the removed baseline bytes. Additions/replacements precede removals and VERSION remains last, so every unchanged signed directory remains populated throughout forward and inverse order.

Directory creation/retirement is still refused because the signed file inventory does not yet carry an executable directory ownership/mode lifecycle. Operator acknowledgments also cannot exclude an independent filesystem writer, so reports explicitly keep `source_filesystem_writers_quiesced` false. This is process-interruption classification and recovery evidence, not power-loss durability, concurrent-writer safety or production certification.

## Represent runtime directory lifecycle with a fixed local protocol — 2026-12-02

The publisher-signed archives authenticate file paths and bytes but do not carry portable uid/gid metadata. Transition plan v3 therefore derives directory creation and retirement from the two authenticated runtime file inventories and binds each managed directory operation to fixed mode 0755. A live managed directory must be an ordinary real directory, share uid/gid with its safe non-group/world-writable parent and be operated by that source-owner POSIX process. New directories execute parent-first before their files; retired directories execute child-first after their files are removed; VERSION remains last. Rollback reverses that order and recreates the same protocol metadata.

An empty created directory and an empty not-yet-retired directory are explicit authenticated plan-prefix states, not unsigned tree drift. The protocol refuses occupied additions, nonempty retirement, unsupported modes/ownership, special bits, symlinks and non-owner execution. It does not fsync directory metadata or exclude independent pathname writers, so reports continue to keep filesystem-writer quiescence and power-loss/production certification false. Migration-bearing activation and database rollback remain separate Gate 9 work.

## Bind migration identity before building an executor — 2026-12-02

A publisher-signed migration ID alone is insufficient execution authority: it does not identify which class or source implements the change and says nothing about rollback. The signed migration registry now maps each contract ID, in order, to one immutable source path, class, canonical-LF SHA-256 and public-static forward method. The archive manifest still authenticates exact packaged bytes, so canonicalization only makes implementation identity independent of publisher checkout line-ending policy. Once a registry exists, historical entries are append-only and byte-for-byte immutable. A new candidate migration must also name forward verification, rollback and rollback verification methods that are present as public-static declarations in the authenticated source.

The reviewer tokenizes candidate PHP rather than loading it into the trusted baseline process. Method presence and signed source identity are prerequisites, not semantic proof: the registry does not establish idempotence, safe DDL behavior, data preservation or a correct inverse. Those require disposable real-database forward/rollback rehearsal followed by a separately controlled live transition with proven writer quiescence. Reports therefore keep execution readiness, migrations executed and production readiness false.

## Execute migration semantics only in a guarded disposable rehearsal — 2026-12-02

The first executor is deliberately not connected to source activation. It reuses the signed baseline/candidate review and installed-ledger audit, requires the exact disposable-database confirmation plus a restricted CI/test/rehearsal schema name, and holds the existing database-scoped cooperating provisioning mutex. It materializes only the exact manifest-authenticated, registry-bound candidate implementation in a private temporary directory, enforces public-static `(PDO): void` protocol signatures, executes forward verification, then rolls back in reverse order and executes rollback verification. Candidate migration IDs must appear exactly once in the ledger after forward and be absent after rollback.

Because MySQL DDL auto-commits, a successful method return is insufficient. The rehearsal hashes a bounded canonical inventory of table/view definitions, every bounded table row, triggers, routines and events before forward, after forward and after rollback. Forward must change the digest and rollback must restore it exactly. This proves one synthetic signed protocol on the two CI engines, not power-loss safety. The first implementation loaded candidate dependencies in the maintainer process; the following decision supersedes that boundary. Unrelated SQL writers can still ignore the advisory mutex, no source files are activated, and durable crash recovery plus real-host acceptance remain future work.

## Keep candidate dependencies out of the trusted rehearsal process — 2026-12-02

The trusted parent authenticates the release and installed ledger, holds the cooperating database mutex, stages every signed candidate `src/` file with private custody, and owns before/forward/restored database snapshots. It never registers the candidate autoloader. Each migration phase is delegated to a time-bounded child PHP process launched without a shell. That worker re-verifies the exact source inventory, reads the installed disposable database configuration, registers only the candidate stage autoloader, enforces the bound class/method origin and `(PDO): void` signatures, executes one forward/verify or rollback/verify phase, and emits no candidate output. The parent re-verifies stage bytes and ledger state after the child exits.

This removes class collisions and baseline-dependency substitution from the rehearsal process, but it is not a security sandbox. The child still runs as the maintainer OS identity and is not independently confined from the filesystem or network. Production migration activation still requires a reviewed execution identity/confinement model, independent writer/worker quiescence and durable crash recovery.

## Rehearse recovery after the auto-committed worker boundary — 2026-12-02

An ordinary success path does not exercise the state left when a migration process disappears between MySQL DDL commit and application verification. After the complete forward/verify/rollback/verify cycle restores baseline, the rehearsal therefore repeats forward execution and instructs the final isolated worker to exit with a reserved status immediately after its forward method and ledger check. The parent accepts only that exact status, independently observes the changed database and applied ledger, and launches fresh rollback/verify workers in reverse order. The final bounded database digest must again equal the original baseline.

This is deterministic child-process interruption evidence, not a claim about kernel failure, host power loss, storage durability or a production journal. Those still require externally witnessed crash injection around a migration-bearing activation protocol.

## Apply a fail-closed Linux execution profile to candidate workers — 2026-12-02

Process separation alone left candidate migration code running with every PHP primitive and active Linux capability available to the maintainer account. The trusted parent now accepts only a root-owned, non-group-writable `/usr/bin/setpriv`, requires a non-root worker, starts it with no-new-privileges and empty inheritable, permitted, effective and ambient capability sets, locks the candidate stage read-only, and passes a fixed PHP profile that disables process creation, filesystem mutation, direct socket/cURL access, FFI, dynamic loading and URL wrappers. The worker verifies `/proc/self/status` and every required PHP setting before reading its request. Once the trusted prelude authenticates the private stage and opens the selected PDO connection, it irreversibly tightens `open_basedir` to that stage before loading any candidate class. A non-root process cannot eliminate a nonempty capability bounding set without `CAP_SETPCAP`; the report keeps that property false rather than overstating confinement, while no-new-privileges prevents gaining capabilities through the subsequent exec.

This materially reduces candidate authority but is not a full OS sandbox: the process still has the maintainer UID, a live database connection and its required database network path, and PHP runtime controls are not a mount/user/network namespace. The report therefore records each hardened property while keeping `candidate_os_sandbox_verified` false. Separate execution identity, network policy and independent host certification remain required.

## Require native persistence barriers for every signed source prefix — 2026-12-02

Atomic pathname operations alone do not establish persistence after sudden power loss. Before the source-transition protocol mutates a supported filesystem, it now proves that native `fsync` works on the relevant directory streams. Written temporary files are fsynced again after their final mode change; publication syncs both the installed parent and private temporary-storage directory; file/directory removal and creation sync their parents; and journal creation, cancellation and finalization sync `storage/`. Unsupported synchronization fails closed before the corresponding mutation where possible, while a later I/O failure retains maintenance for manual recovery.

The resulting `source_transition_fsync_barriers_completed` evidence means only that the running kernel accepted every required barrier for that completed operation. It does not prove disk-controller behavior, filesystem recovery semantics, crash consistency under every injection point or successful recovery after actual host power loss. Reports therefore keep `power_loss_recovery_verified: false`. An externally witnessed crash/power-loss matrix on the real deployment storage, plus independent writer/worker quiescence and migration-aware database recovery, remains mandatory before Gate 9 can close.

## Verify both committed migration boundaries in fresh workers — 2026-12-02

A coordinator recovering after worker loss cannot safely infer migration state merely from a child exit code. The isolated protocol therefore exposes verification-only phases that first require the expected signed ledger state, load the same authenticated candidate implementation under the hardened execution profile and call only its bound verifier. The disposable rehearsal now deliberately loses the final forward worker after its method and ledger commit, runs `verify_forward` in a fresh child, then loses the first inverse worker after rollback and ledger removal and runs `verify_rollback` in another fresh child before accepting exact baseline restoration.

This separates observation from mutation at both auto-committed boundaries and supplies phases a future durable coordinator can resume. It does not itself persist coordinator intent, identify every partially executed DDL state, stop unrelated SQL writers or activate candidate source. The evidence stays disposable and keeps crash/power-loss recovery, source activation and production readiness false.

## Decision: a released evidence hold never authorizes erasure — 2026-12-01

m31 separates a local operational hold from any legal disposition. Only an active owner/admin can place or release the single current hold for creator-owned content; both actions lock ownership state, retain the complete hold record and append a generic moderation audit. The read-only assessment can identify local evidence but must always report external retention policy, jurisdictional review and erasure permission as false. This prevents a UI action or absence of a hold from being mistaken for authority to destroy files or records.
## Decision: global navigation customization cannot become route authority — 2026-12-05

The Global Navigation Builder extends the existing optimistic `ac_visual_navigation` draft and immutable publication snapshot instead of creating a theme-specific menu store. Internal entries retain only page IDs and bounded labels; public rendering rechecks the current CMS publication and menu flags. External entries accept only public HTTPS URLs without credentials, fragments, IP literals, localhost or nonstandard ports. All labels are escaped, and theme/package/layout data has no path into the navigation record.

Sign-in, membership and member-account destinations remain fixed core routes. The builder stores only their bounded labels and visibility plus closed responsive presentation enums. Anonymous public requests do not start a member session; when the existing member cookie is present, the public controller revalidates the account and password generation before selecting `/members` instead of guest actions. Entitlement-dependent dashboard links remain controller-generated and are not exposed as editable URLs. History restoration creates a new private revision; publication copies exact canonical bytes. This provides installed navigation tooling, not payment/entitlement authority, production hosting acceptance or gate closure.

---
## Extend v2 with closed optional artwork roles — 2026-12-05

Separated environment, creator and decorative artwork does not require package-selected templates or a free-form layer language. Theme Blueprint v2 therefore retains its eleven required slots and may add only five core-named list roles: decorative overlays, lighting overlays, texture overlays, theme decorations and section transitions. Existing gallery-preview and membership-banner roles remain their category authorities. V1 continues to require exactly eleven slots.

Optional roles use the existing inert responsive/layer/effect records and signed local still-image policy. They must be listed by each page that consumes them and are revalidated by the layout before rendering. The package cannot provide URLs, CSS, markup, routes or executable code. This is a topology contract, not acceptance of any artwork: the six source-pack bitmap files remain unchanged and unsigned publisher directories remain non-installable until authorized signing and distribution.

---

## 2026-12-05 — Theme marketplace previews belong to signed installed generations

Preview screenshots are optional inert package assets, not source-directory discovery and not Design Studio media. A package declares exactly desktop, tablet, mobile and backgrounds-only references as local preview paths plus SHA-256; the digest must equal the signed file descriptor and the decoded bytes. Runtime serves only fixed variants after a fresh installed signature/exact-file recheck, behind manager authentication and private no-store headers. This preserves legacy packages while preventing URLs, path selection, private-media disclosure and catalog UI from becoming an activation or purchase authority.

---

## 2026-12-05 — Theme artwork provenance authenticates claims, not rights

The v1.3.0 publisher-source packs bind every packaged PNG/JPEG/WebP exactly once through a fixed signed provenance document. Admission and installed-generation verification recompute each output digest and require bounded source identity, source digest, generation metadata, transformation recipe and people-free/cutout/demo flags. This prevents an unrecorded or substituted image from riding inside an otherwise signed theme.

The record remains a publisher statement, not independent legal or commercial approval. `publisher_review_required` must pair with `commercial_approval=false`; changing it requires external rights, model/property/trademark and disclosure review of the exact source and transformed bytes, followed by authorized offline signing and complete installed/real-host acceptance. Repository source, generated prompts or provenance alone never authorize publication, premium distribution or gate closure.
