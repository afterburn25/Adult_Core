## Private core license replacement

The browser upgrade now promotes its request lock to exclusive before
reauthentication and edition state changes. The disposable HTTP test holds
the lock in an independent PHP worker, checks the busy response and absence
of issuer traffic, then releases the worker and checks ordinary preflight.

Lite-to-Pro upgrade publishes one private authenticated marker containing
its rollback metadata before changing SQL. The installed database fixture
now exits a dedicated PHP worker immediately after committing the edition
change, then checks authentication refusal, exact recovery and recovery
from the preceding format.

Lite-to-Pro upgrade checks all three private state paths before issuer
contact. Rollback checks them before SQL changes and can recreate a missing
state file from its authenticated snapshot. Disposable MySQL coverage checks
unsafe upgrade preflight, interrupted rollback refusal and exact restoration
before a successful Pro upgrade.

Browser license replacement and Lite-to-Pro preflight now verify the requested
binding against the actual browser hostname before licensing calls. The
disposable HTTP fixture checks both refusal paths, zero issuer dispatch and
byte-for-byte preservation of the local licensing files.

Core refresh uses a signed checking receipt to keep an old approval from
surviving an interrupted check or failed denial write. The focused fixture
checks a concurrent read, an issuer denial whose cache write fails, a PHP child
exit inside the transport, normal signed outage grace and recovery through a
conclusive response.

The license page reads the signed local receipt. Only a permitted manual
action contacts the issuer from that screen. The disposable HTTP fixture
counts actual outbound dispatch attempts for a stale receipt, invalid CSRF,
an explicit check, a limited request and ordinary runtime revalidation.

Core license refresh, same-edition replacement and console rollback use the
verified private writer for configuration and cache publication. Coverage
checks off-directory temporary allocation on both create and replace, signed
revocation and renewal persistence, and refusal of a multiply linked cache.
Require hosted PHP and installed regression results on the reviewed head.
Cajun Web Pro staging and merchant lifecycle qualification remain open.

## Design Image reference checking

Live template and section management now includes rename. Templates also
support portable JSON download and file import through the existing private
controllers. Installed browser coverage checks reload scope, stale rename
refusal, export filtering, bounded file selection and preservation of the
active draft.

The first installed Chromium run on PR #385 failed because the editor and its browser assertion still expected nine usage categories after the API added four for public catalogs and teasers. The correction keeps an exact 13-category contract in the browser. Its installed result and independent review are pending. Keep the retirement and restoration commands internal until the journal, reference authority and recovery qualification are approved.

## Opt-in live layout autosave and conflict recovery — 2026-12-12

PRs #351–353 failed the installed create-page assertion despite successful HTTP responses with the expected private editor, positive ID and private body. The outer JavaScript regex was over-escaped. Corrected all three branches with canonical positive safe-integer identity checks; new heads #351 `18f440bf40605c0355ccd63f6c870cb957e06b58`, #352 `9e6607131949c2f0f35e77c984a8f05e1825ba`, #353 `c952f42a99cea1a2843047d73a37da39a81c717c`. Require fresh qualification; no failed PR merged.

This branch adds opt-in 1.5-second debounced live layout autosave for the existing home, page and region draft endpoint. Serialized requests use CSRF and the exact optimistic revision; successful responses advance only the draft revision and saved baseline, retain undo/redo, and disable stale library/publication controls pending reload or manual save. Conflicts return bounded 409 JSON; other refused autosaves return bounded 422 JSON. Failure stops autosave and exposes an in-memory private recovery JSON copy without automatic retries, browser persistence or forced overwrite. Recovery currently requires manual copying and reconciliation; it does not automatically merge changes or restore a closed tab. Theme, navigation, SEO and global-style drafts remain separate. Added installed browser coverage for opt-in, persistence, stale revision, recovery and public exclusion. Syntax checks do not establish installed acceptance. Remaining: full runtime qualification, recovery workflow completion, library management, final live editor audit and beta.14 packaging; all ten commercial gates remain open.

---

## Live template and section library — 2026-12-12

PRs #351 and #352 initially passed three workflows but failed the installed browser create-page request because a hidden input named action shadowed form.action. Corrected browser requests to read the explicit form action attribute (including SEO). Parent #351 head `cafd60fec7899405db2afe3d766f5166105ed178`; #352 head `3ec485250e5021e4ee3de271c4e55efac74d6634` contains the same correction plus SEO-specific fix. Require fresh exact-head qualification; no failed PR was merged.

Live editor Templates and Sections panels now expose existing saved library inventories and scoped forms for saving, applying templates, duplicating and deleting library items. Saved sections insert independent validated row copies through existing layout history with row, component and serialized-byte bounds. Library submissions require the layout to match its saved baseline; existing controller revisions, confirmations, authorization, CSRF and storage remain authoritative. Return to the matching live page, private draft or shared region after actions; no automatic publication. Rename, portable import/export and full library administration remain in Studio. Added installed browser regression for saving private library items, section insertion, undo and guard. JavaScript syntax verification is not installed acceptance. Autosave/recovery, integrated library completion, audit and beta.14 packaging remain queued; all commercial gates remain open.

---

## Integrated per-page SEO workspace — 2026-12-12

PR #350 passed all four workflows and merged to main `28cc055ae3112d34eaee5d9487d353aec967a389`, verified file-identical to qualified head. PR #351 initially failed a global-style form count assertion because the page-create form shared its CSS class. Corrected form identity and dedicated CSS in two commits; corrected head `a4459b30603eaa3a07985a5e0df7b2080633f36c` requires new qualification.

This branch adds the per-page Search & social metadata workspace to the live Pages panel, including authenticated unpublished pages. Reuses PageSeoController::editorFields and the existing manager-only PageSeo::state, saveDraft, publish and unpublish authority, with independent revision/CSRF checks and exact typed confirmations. Saved actions return to server-derived page scope; no user-supplied redirect/canonical URL. All live editor SEO metadata is explicitly noindex; ordinary public SEO stays published-only. No new persistence, arbitrary markup, media or URL controls. Added markup and installed browser tests for scoped draft save, noindex, incorrect confirmation rejection, and continued private page exclusion from public URLs and sitemap. Syntax checks are not full runtime acceptance. Remaining editor work: integrated templates and reusable sections, autosave/recovery, final audit and beta.14 packaging. All ten commercial gates remain open.

---

## Private page creation and visual draft editing — 2026-12-12

PRs #347, #348 and #349 passed all twelve acceptance workflows and merged in order. Main `0c8fcc5a2ea38e64f4079a572ff70bb490a3c1fa` has the same file contents as qualified #349 head. PR #350 originally failed the m42 source-location assertion after moving its markup into NavigationEditor. Corrected the test to inspect the shared renderer and controller delegation, retaining its server-owned route and publication assertions. Corrected #350 head `3eca41665f40d0d852e034b0e3c1e500f69d0745` still needs fresh acceptance.

This stacked branch adds a Pages workspace creation form and direct visual editing of saved non-home drafts through the existing authenticated /admin/page/preview?id=ID&edit=1 route. Ordinary public /p/slug lookup remains PageRepository::published(), including edit-mode public routes. Creation reuses the existing CSRF, manager, revision/history and validation authority; forces draft status and unlisted menu state even if submitted publication fields are forged. PageRepository::save returns the ID from its existing atomic save. Private preview uses its own authenticated scope, no-store/noindex, same-origin editor CSP, and no theme Studio draft. Visual layout save/snapshot actions return to private preview; page publication remains independent, with metadata, visibility and history managed through Page settings. Added PHP projection and installed browser tests for creation, scoped save, public 404, absence from menu and unauthenticated denial. Full PHP and installed acceptance pending. Remaining editor work: SEO, template integration, autosave/recovery, packaging; all commercial gates remain open.

---

## Live navigation workspace — 2026-12-12

PRs #345 and #346 passed all eight workflows and merged in order. Main `6123056268bc4071e1388b987b1c60ff8f4b4a30` has the same file contents as qualified #346 head. PR #347 was retargeted to main; #347–349 still require installed PHP acceptance.

This branch is stacked on #349. The existing navigation form renderer was extracted into NavigationEditor and reused without adding a new mutation authority. The authenticated homepage scope /?edit=1&navigation=1 previews the saved private navigation in the actual header; the navigation links and guest actions are inert, and the builder's separate preview updates while editing. Existing CSRF, revision checks, validated HTTPS destinations, server-owned account routes, history, and explicit publication remain authoritative. Navigation scope rejects ambiguous region/page requests. Public menu rendering remains published-only. Tests cover private scope, preserved safety links, installed save/restore and anonymous isolation. Actual header preview updates after saving, not on each input. PHP and installed runtime acceptance remain required. Page/template management, autosave/recovery, and beta.14 packaging remain queued; all commercial gates remain open.

---

## Integrated global colors and typography — 2026-12-12

Stacked on PR #348 at `27f3701c32feafbaf94b56e542e454de4f93f80f`. All four earlier pending PRs have three successful workflows each; installed PHP acceptance remains outstanding. Do not merge unqualified branches.

The live Global styles workspace now projects validated palette and text style drafts, including independent revisions and explicit publication confirmation. Existing GlobalColors and GlobalTextStyles save/publish authority is reused; no new schema or arbitrary CSS input. The authorized live stylesheet previews saved draft global roles; ordinary /design.css still uses published values. Text controls can link/unlink global color and typography roles, and rows can link/unlink global background roles using the existing private layout history. Local unlinked widgets remain unchanged. Global form submissions return to the homepage editor and reopen Styles; users should save page/region changes first. Unsaved color picker changes are not yet previewed. Added PHP markup, browser role/undo and installed palette save/restore/private CSS regression tests. Full runtime qualification remains pending. Navigation, page/template management, autosave/recovery and beta.14 packaging remain open; all ten commercial gates remain open.

---

## Shared header and footer live editor — 2026-12-12

Stacked on PR #347 at `f4c2354483eaa561a6ee893002e0d7db3ac82e1f`. Parent #345 has three successful workflows with installed PHP acceptance running; #346 and #347 remain pending. Do not merge unqualified branches.

Global styles workspace links now open dedicated authenticated homepage scopes `/?edit=1&layout_region=header` and `footer`. Only the selected shared decorative draft is rendered as the editable canvas, including empty regions; the page body, other global region, published theme presentation, core navigation, and fixed safety/legal links remain independent. Scope validation rejects invalid or ambiguous page/region requests. Save and explicit publication reuse existing GlobalVisualLayouts revision, validation and history authority and return to the selected live scope. Private CSS and image previews reuse authorized routes; no new storage or publication mechanism. The shared-region editor does not edit core navigation itself. Added PHP projection and installed browser checks for scoped forms, private header persistence, restoration, footer isolation, and anonymous output. Installed acceptance remains required. Global colors/typography, navigation, page/templates, recovery and beta.14 packaging remain outstanding. All commercial gates remain open.

---

## Component appearance and device controls — 2026-12-12

Stacked on PR #346 at `7ced338a89febd18ad358f52fdf6fe66d091da5e` while the parent installed workflows are pending. The live Properties inspector now exposes existing canonical VisualLayout controls for typography, responsive text/image sizing, image rotation/offset/layer/radius, button variants, container spacing/direction, gallery spacing/columns, divider and spacer sizing, plus per-device visibility and bounded entrance/shadow/hover effects. All mutations use existing layout history and private save authority, with explicit numeric bounds and enumerated choices; no new CSS/HTML input, schema, storage or publication path. Custom palette/global-style editing remains separate. Tests cover actual renderer classes, invalid value rejection, image assignment preservation and undo. JavaScript syntax checks do not establish installed acceptance. Require parent and child workflows before merging. Global shell/navigation, page/template management, autosave/recovery and beta.14 packaging remain open; all ten commercial gates remain open.

---

## Cross-container movement — 2026-12-12

PR #345 initially passed rendered and S3 acceptance but failed the structural focus smoke and installed section reorder assertion. Corrected the focus fixture to open the Layers tab and the installed test to provision a second section if necessary, assert every action, and undo the temporary section. Corrected head `154eaac74f46996a60a19c321691e41db328d2bb` requires fresh acceptance; no failed PR was merged.

This stacked branch extends existing page-layout transfers: selection of a container makes it the insertion target; its canvas has a bounded drop target; nested leaf drag events cannot overwrite the source with the parent container. Shared transfer validation prevents nested containers and enforces the existing 12-child/20-column limits. Moves preserve the widget document and recompute the selected path after relocation. An accessible Properties destination picker uses the same operation on touch/keyboard devices. Moves append to the destination; existing layer arrows handle sibling ordering. Theme artwork persistence and publication are unchanged.

Added browser and installed HTTP editor regressions for cross-container drag, child ownership, invalid nesting, touch/keyboard transfer and undo restoration. JavaScript syntax checks are not acceptance. Qualify parent and stacked branch before merging. Expanded styling, global shell/navigation, page/template management, recovery and beta.14 packaging remain queued. All commercial gates remain open.

---

## Direct structural layer management — 2026-12-10

PR #344 passed all four reported workflows (PHP including installed HTTP/Chromium, rendered acceptance, visual browser, S3) and merged to main at `95c99e1f3618e779dcac5b8c770fe97b3157c88f`. Verified main file contents equal qualified head `8f7f34f30a1849eac8e4add3d5ec92b580f75935`.

The structural Layers tree now supports collapsible sections, columns and populated containers (local UI state only), selected-layer reorder buttons, Alt+Up/Down for section/widget siblings and Alt+Left/Right for columns. Existing layout mutations and undo/redo remain authoritative; direct reorder preserves selection and keyboard focus, and canvas selection reveals collapsed ancestors. Mobile selection from Layers keeps the drawer open for reordering; Properties is available from the toolbar. Signed theme artwork retains its separate draft and controls.

Added desktop/mobile browser and installed HTTP editor regressions, including collapse without document mutation, selected layer movement, keyboard focus, column grid preservation and undo. Syntax checks are not hosted acceptance. Require successful exact-head workflows before merging. Cross-container drag/drop, expanded styling, global shell/navigation, page/template management, recovery and beta.14 packaging remain outstanding. All ten commercial gates remain open.

---

## Live theme media pagination — 2026-12-10

PRs #342 (direct image uploads) and #343 (page media pagination) passed all eight reported workflows and were merged to main. Main commit `1eda8096adeb7d069388b3519ab0a2f0762bee47` has the same file contents as qualified PR #343 head `894b440b7a02fca5577999d3d75ac23988e676f4`. The corrected live-editor CSP permits only same-origin connections after administrator authentication and permission checks.

This branch extends the existing private 50-image metadata endpoint to the theme artwork inspector. It retains an already assigned image even outside the current page, restricts creator candidates to PNG/WebP, filters the current page, and discards stale asynchronous results when the inspector changes. A confirmed upload returns the theme library to its newest cached page without assigning artwork. Pagination performs no save, publication, storage or byte validation changes; existing m40 canonicalization, transparency checks and optimistic save remain authoritative.

Added PHP projection and browser regression tests for navigation, retained source, role eligibility, errors and unchanged drafts. JavaScript syntax checks are not installed acceptance; qualify the new PR before merging. Advanced layers, component styling, global shell, page/template management, recovery and beta.14 packaging remain queued. All commercial gates remain open.

---

## Private live media pagination — 2026-12-09

Stacked on PR #342 at `3e84f2f1d912d74634a9fbaaf290fdc11f314ba6`, this branch adds 50-item descending keyset pages to the page editor's Images workspace. The read-only authenticated `/admin/design/assets` endpoint accepts only a positive integer cursor, enforces existing design permission, and returns only ID, MIME, size, public-use flag and next cursor. It does not return filenames or storage paths, change public delivery or bypass the existing asset byte checks. The initial editor page uses the same query.

Older/newer navigation keeps one explicitly selected image pinned across pages, bounds the visible inventory, and preserves the selection and unsaved layout on errors. Search and format filters apply to the current page, as the UI states. Uploads remain separate and retain their confirmed selection without navigation. Theme-specific source search still uses its existing bounded inventory; extending pagination to that inspector remains outstanding.

Added markup, browser interaction and installed HTTP assertions covering cursor validation, read-only behavior, metadata bounds, cache headers, selection retention and failure recovery. JavaScript syntax checks do not constitute hosted acceptance. Qualify PRs #341/#342 and this branch before merging. All commercial gates remain open.

---

## Direct decorative image uploads in the live editor — 2026-12-09

Stacked branch `feat/live-editor-direct-image-upload` starts from PR #341 at `8d236d34db37407d2edf972b5beb275c9878a080` while its installed geometry acceptance is queued. The Images workspace now submits one multipart image through the existing authenticated, CSRF-protected `/admin/design/upload?live=1` handler. The same DesignImages authority enforces provenance, size, dimensions, metadata rejection and private storage; the existing explicit public-safe confirmation remains opt-in. The JSON receipt contains only ID, MIME, size and public-safe flag, never storage paths. The ordinary Studio upload redirect is unchanged.

A confirmed upload refreshes the bounded private page and eligible theme inventories, selects the new item in the page image picker and leaves unsaved page/theme documents, revisions, publication, and assigned artwork unchanged. The browser does not navigate, retry automatically, or grant public delivery. Creator candidates remain subject to existing transparency and exact-byte validation when saved.

New markup, theme inventory and real installed browser tests cover the upload, private preview, unsaved draft preservation, malformed bytes and CSRF rejection. JavaScript syntax checks are not installed acceptance; qualify both parent PR #341 and this branch before merging. Media pagination, advanced layer management, global styling/navigation, page/template management and recovery remain queued. All commercial gates remain open.

---

## Live artwork handle geometry correction — 2026-12-09

PRs #338, #339 and #340 passed all 13 workflows and were merged sequentially into main; the final merge at `1040ff1e03a35200c50ee2362b4eefa18094d9e6` has the same file tree as qualified PR #340 head `ee79cfea8eb3d2d20d0b3bdf9aab25ac2d145038`. Retargeted media/layer PRs retained their tested file contents. Main push qualification remains pending.

Installed PR #338 evidence was inspected: mobile drawers settle correctly, but fixed artwork manipulation handles appeared over toolbar and inspector chrome, including on a locked selected layer. This follow-up confines handles to the visible artwork/stage intersection outside the editor toolbar and side panels, lowers their stacking order below editor chrome, and explicitly honors hidden state. Locked, demo-only, hidden or unselected artwork, clean preview and open mobile drawers suppress the handles. Resize, scroll, editor class and panel transition changes trigger geometry updates.

Focused browser and installed geometry assertions are added; JavaScript syntax is checked. New hosted CI and screenshot review remain required before merge. No changes to asset custody, theme or layout persistence, publishing, licensing or commercial acceptance. Direct upload, pagination, advanced layer management, global editing, templates and recovery remain queued; all ten commercial gates remain open.

---

## Live theme media search and shared layer selection — 2026-12-09

Stacked branch `feat/live-editor-theme-media-search` starts from media-library PR #339 at `0bee89c9bca74600eb9cf4e1e81f7df2ca2ed705`. The theme inspector searches only its existing role-eligible Design Image inventory by ID, format and status, preserves the current assignment through filters, shows the current signed package or local source, and respects the existing edit lock for source selection. PNG/WebP candidates still require canonical server transparency and exact-byte validation; search never changes the draft.

The Layers workspace now contains the existing page structure tree and a synchronized group for rendered theme artwork. Both groups select their actual canvas nodes and existing contextual properties. Selection is mutually exclusive; page and theme documents, undo histories, save forms, optimistic revisions and explicit publication remain separate. No cross-authority reordering, upload route, new asset storage, global shell layers or combined persistence is introduced.

Browser and PHP regression coverage is added; hosted installed acceptance and independent review remain required. PRs #338 and #339 must qualify before this stacked branch is retargeted to main. All ten commercial gates remain open.

---

## Live editor private media-library integration — 2026-12-09

Stacked branch `feat/live-editor-media-library` starts at `7898635a036342f960db377b566076749bc8a2b5` (PR #338, awaiting exact-head installed acceptance). The Images panel now filters the existing bounded Design Image inventory by ID/format/status, preserves a deliberately selected image across search/filter changes, and previews only that image through the existing authenticated `/admin/design/asset/{id}` route. Image component insertion and replacement continue to use the existing validated layout document. Search and preview do not write layout, theme, asset or publication state. The panel exposes the existing upload manager link; integrated upload, broader inventory pagination, theme-source search and unified layers/history remain unfinished.

Focused PHP markup and desktop/mobile browser regression assertions cover private preview routing, allowed formats, selection retention, empty results, non-mutation and real canvas insertion. These are new tests, not yet independently executed or qualified. Review the stacked diff and CI before merging; do not treat the pending parent or this slice as acceptance. All ten commercial gates remain open.

---

## Live editor theme-artwork integration handoff — 2026-12-08

Branch `feat/live-editor-theme-layers` starts from merged structural-editor main commit `bf21ef2806a79ad38bc23e202c3a09bc4ffe7b46` (PR #337). It mounts the existing m40 creator/background authority in the actual front-end editor rather than adding another theme document, upload route or publication action. `ThemePublicPresentation::resolveStudio()` supplies authenticated current and signed-default assignments plus fixed verified package keys; `LivePageEditor` projects only bounded state and Design Image metadata; `live-theme-editor.js` selects the real rendered layers and edits source, desktop/tablet/mobile position, scale, alignment, visibility, layer and fixed effects.

The new `live-save` action posts the complete canonical customization to `ThemeSlotStudioController`, where package lock, theme mutex, CSRF, optimistic revision, `ThemeCustomization::decode()`, transparent-cutout byte recheck and same-page return validation remain authoritative. Demo cutouts remain preview-only until replaced, signed-default restore is immediate, environment artwork remains independent, undoing to the initial state becomes clean, and no action publishes. Focused theme-slot/public-presentation and desktop/mobile Chromium checks pass locally; `design_tests.php` is blocked on this Windows PHP build because `ext-fileinfo` is absent, and Docker is unavailable. Next: exact installed MySQL/MariaDB/Gate 8 browser acceptance, screenshot inspection, hosted exact-head Actions, review and merge. Integrated upload/search, unified layout/theme history and layer tree, remaining property/global/page/template/recovery work, real hosting, owner visual approval, packaging and all ten gates remain open.

---

## Unified live editor structural integration handoff — 2026-12-07

Branch `feat/unified-live-editor-structure` starts from merged `main` commit `2e035a59a9b39182108b89f1a9ab541ea5d14361` (PRs #335/#336). `docs/LIVE_EDITOR_COMPLETION_AUDIT.md` classifies all twenty-two requested areas and names the existing repository authorities that must be integrated rather than replaced.

The first implementation slice expands `LivePageEditor` to eight panels and mounts bounded structural editing on the actual page canvas: section creation/reorder/duplicate/delete, row spacing and backgrounds, column split/merge/reorder/balanced resize, native component add/drag/reorder/duplicate/delete, nested Layers selection, Design Image selection and bounded text/button/image property edits. It mutates the same `VisualLayout` document posted through `/admin/design?live=1`; `DesignController`, CSRF, optimistic revisions, server validation, private asset custody and separate publication remain authoritative. It does not claim that cutouts, theme backgrounds, all component properties, globals, page CRUD, templates or recovery/history are integrated yet.

Local evidence: `php tests/design_tests.php` passes 352 checks with `ext-fileinfo`; `node tests/live_page_editor_browser.mjs` passes desktop/mobile Chromium against Edge; the pre-existing visual-layout browser passes desktop/tablet/mobile when `CHROMIUM_BIN` points to Edge; PHP/Node lint and diff checks pass. The full `tests/run.php` remains unavailable on this Windows host because its symlink negative fixture requires privileges. Next: run installed MySQL/MariaDB plus Gate 8 Chromium, inspect the new Components/desktop/mobile screenshots, qualify exact-head GitHub Actions, review and merge. Preserve untracked `build/`. All commercial gates remain open.

---

## True live editor workspace handoff — 2026-12-07

Branch `feat/live-editor-workspace` starts from merged `main` commit `1fb92230c906a0c5333357bb4164f834d5b87310` (PR #335). It adds six accessible left-workspace panels to `LivePageEditor`: Pages, Sections, Layers, Images, Themes and Templates. `PublicSite` supplies the authenticated page inventory plus only the freshly resolved active theme ID/page identity. Published pages retain `edit=1`; draft pages link to their private CMS record. Image actions link to the existing signed-slot editor and Replace Creator Images wizard, so no duplicate upload, theme, asset, revision or publication authority is introduced.

The toolbar actions are grouped, mobile toolbar height is measured with `ResizeObserver`, drawer top/canvas offset uses that exact value, Escape and close controls dismiss the active drawer, and selecting a layer from the mobile workspace opens Properties. Browser assertions must prove the six-panel switch, editor-mode page navigation, exact toolbar/canvas boundary and settled off-canvas/single-drawer geometry. Focused Windows evidence: 351 visual-design checks and 70 theme-slot checks passed with `ext-fileinfo`; PHP/Node syntax and diff checks passed. Run the exact installed MySQL/MariaDB/Chromium workflow, inspect all four editor screenshots, review, merge and verify `main`. Do not add untracked `build/`. All commercial gates, real hosting, theme visual approval and staging packaging remain open.

---

## True live page editor handoff — 2026-12-07

Branch `feat/true-live-page-editor` starts from merged `origin/main` at `7612f8b4f3756f2989f009356efdf1834b8e01c8`. `public/index.php` sends only an explicit `edit=1` public-page request through `AdminController::handleLiveEditor()`. That gate initializes the private administrator session, revalidates account/revocation/MFA and requires `site.settings.manage` before `PublicSite::handleEditor()` reads a private layout or theme draft. Ordinary public routes remain session-free.

`PublicSite` now reuses its real page projection in editor mode, substitutes the stable private `VisualLayoutDrafts`/`PageVisualLayouts` document, uses `ThemePublicPresentation::resolveStudio()` for the verified active theme and injects `LivePageEditor` controls. `VisualLayoutRenderer::renderAdminEditor()` adds only validated numeric selection coordinates and forces images through `/admin/design/asset/`. `Layout::site()` no longer replaces the installed page with an admin builder when editor markup is present; it renders the page and then the private overlay. `/admin/design?live=1` remains the only save/publish mutation authority and retains CSRF, optimistic revision, validation, public-safe checks and separate publication.

Run the focused PHP suites with `ext-fileinfo`, Python/Node syntax checks, then the disposable installed MySQL/MariaDB HTTP suite with `AC_TEST_GATE8_BROWSER=1`. The editor browser mode must directly edit the actual rendered component, save it privately, prove it is absent anonymously and emit `adult-core-live-page-editor-{desktop,mobile}.png`. Do not add the untracked `build/` evidence directory. Real hosting, manual accessibility/security, owner visual approval, staging packaging and every commercial gate remain open.

---

## Professional Theme reference-fidelity handoff — 2026-12-06

Branch `feat/theme-reference-fidelity` advances the six unsigned source packs to `1.7.0`. Home now supports distinct theme-selected arrangements of the existing closed gallery, video, biography, updates and membership components. Core supplies those components only from independently published, schema-validated public projections; corrupt or unpublished sources fail closed and no private media, price, benefit, checkout or entitlement state is consulted.

Run the focused Blueprint/public-presentation/catalog/teaser/membership/package/candidate tests and the all-six desktop/mobile local visual fixture, then qualify the exact head through hosted Linux/MySQL/MariaDB/Chromium before merge. Local fixture PNGs are not installed evidence. The bundled cutouts are non-explicit preview fixtures, not final rights-cleared lingerie art; exact concept/installed/removed/replacement comparisons and owner approval remain required. Production signing, beta staging packages, real cPanel/VPS acceptance and all ten commercial gates remain open.

---

## Exact Professional Theme installed-evidence handoff — 2026-12-06

The parallel `exact_theme_installed_evidence` Actions job uses a disposable
MySQL database, local PHP server, hosted Chromium and one job-local ephemeral
RSA key. It assembles the unchanged candidate only in private temporary storage,
installs through `/admin/packages`, activates through HTTP and records exact
source/candidate/ZIP/installed-generation identities. The artifact is restricted
to one deterministic JSON manifest plus its referenced PNGs.

The run additionally uploads two byte-distinct transparent, non-explicit
fixtures through the real Studio route for each installed theme. It publishes
the first, removes it and publishes the replacement, with desktop/mobile public
captures and exact asset digests. Those geometric fixtures do not satisfy the
rights-cleared adult-lingerie cutout or owner visual-approval dependencies.

Run `python3 tests/exact_theme_evidence_tests.py`, Python compile and Node syntax
checks locally; hosted Linux CI is authoritative for the complete installed
run. Inspect the evidence JSON and screenshots before merge. Production signing,
rights approval, real cPanel/VPS acceptance, staging packaging and all ten gates
remain open.

---

## Professional Theme visual-correction handoff — 2026-12-06

Branch `feat/theme-visual-fidelity` advances all six unsigned source packs to `1.6.0`. Each theme now has a separate people-free active hero environment and distinct concept-aligned CSS for navigation, hero geometry, typography, cards, membership presentation, buttons, footer and responsive behavior. The v2 renderer places creator roles in the actual lead-section artwork stack above the environment scrim and below core-owned content; authenticated Studio artwork remains directly selectable. Backgrounds, cutouts and foreground UI stay independent, and packages gain no markup, script, URL, content, price, entitlement or publication authority.

All new environment provenance remains `publisher_review_required` with `commercial_approval=false`. The existing private demo cutouts are not final. Visual acceptance requires six owner-approved, rights-cleared, transparent, non-explicit adult-lingerie cutouts, exact installed desktop/mobile comparisons for concept, installed, removed and replacement states, and explicit owner approval. Run the Professional Theme, Blueprint, Studio, public-presentation, package-delivery, candidate-export, release-distribution and installed HTTP/Chromium suites, then qualify the exact PR head on hosted Linux. Production signing, beta staging packaging, real cPanel/VPS acceptance and all ten gates remain open.

---

## Per-page search/social discovery handoff — 2026-12-06

Branch `feat/beta14-public-seo` adds m46 `ac_page_seo` custody, `/admin/marketing/seo`, licensed-hostname canonical/OpenGraph metadata, `/sitemap.xml` and `/robots.txt`. Drafts are manager-only, CSRF- and revision-protected; publication and removal use exact typed confirmations. Public rendering reads only the immutable snapshot, falls back to the CMS title with no fabricated description, and fails corrupt optional SEO state closed to `noindex,nofollow` without taking the page offline. Sitemap output contains only published indexable CMS pages and no member/private/media inventory.

Run `php tests/marketing_seo_tests.php`, `php tests/mysql_page_seo.php`, the disposable MySQL installation/backup/HTTP suite, authenticated responsive Chromium, release/upgrade/signed-contract tests and MariaDB compatibility. Local Windows cannot authoritatively run the symlink-sensitive base suite or ext-zip release suites; hosted Linux CI remains required. No staging package, real-host evidence or gate closure is created by this branch.

---

## Contextual Professional Theme background editor handoff — 2026-12-06

Branch `feat/theme-background-editor` is rebased on exact green `origin/main` `5b396087b75b01bc5f1abbc4c9c171dc984f36f8`. A selected background/environment layer now opens a dedicated right-inspector Scene source workspace with its current preview, signed-default/package/uploaded states and explicit source actions. JavaScript mirrors only the already-rendered canonical m40 selects, so server-side signed Blueprint validation, Design Image custody, optimistic revisions/history and explicit publication remain unchanged. Removing the override restores the signed default and deletes no bytes; cutouts and overlays are preserved. New artwork links to the existing `/admin/design` upload rather than adding a route or schema.

Focused static PHP/JS tests and installed HTTP/Chromium assertions cover the separated controls, canonical synchronization, cutout isolation and undo/redo. This Windows environment cannot complete the symlink-dependent aggregate suite or disposable MySQL installed browser lane; require hosted exact-head Linux qualification and independent review before merge. Real hosting, accessibility/security review, authorized rights/signing, staging packages and all ten gates remain open.

---

## Professional Theme responsive creator-composition handoff — 2026-12-06

Branch `feat/theme-specific-responsive-geometry` advances all six unsigned source packs to `1.5.0` without changing stable roles or artwork bytes. Each pack now has an intentionally reviewed desktop/tablet/mobile profile for primary, secondary, biography and callout cutouts. The dedicated source contract checks exact hero and biography anchors plus all-six full-profile uniqueness. Installed Chromium reads one uncustomized stable creator role's signed defaults from the actual Studio controls at 1440, 820 and 390 pixels, so retained m40 overrides cannot masquerade as package defaults.

The keyless candidate set records a canonical `creator_composition_sha256` for each exact package and refuses duplicate signatures across the six themes. Production signatures, public keys, rights approval and release packaging remain external. Run `php tests/theme_responsive_geometry_tests.php`, the Professional Theme/source/package/delivery suites, Node/Python syntax, and hosted installed HTTP/Chromium acceptance. Real cPanel/VPS, accessibility/security review and all ten commercial gates remain open.

---

## Professional Theme signing-candidate export handoff — 2026-12-06

`scripts/export-theme-signing-candidates.php` exports the current six `1.6.0` source packs through the existing non-authoritative `build-signed-package.php candidate` primitive. It binds exact clean Git commit/tree identity, all six fixed IDs/display names, exact package and receipt hashes, all 102 candidate files, explicit false authority flags, signing instructions and a complete lexical checksum set. Two exports must be byte-identical; tampering, extra files, links, key/signature filenames and private-key boundaries fail closed.

The manual workflow requires owner plus triggering-owner on exact `main`, an exact SHA input, read-only permissions and pinned actions. It uploads one 30-day artifact and records run/artifact/source/checksum identities. Because this repository is public, the artifact is not confidential. It never signs, assembles, provisions trust, creates a release or changes the beta.13 draft. Run `php tests/theme_candidate_export_tests.php`, `php tests/theme_package_delivery_tests.php`, `php tests/release_distribution_tests.php`, PHP lint and hosted Linux CI. Rights approval, production signing, real-host installation and every commercial gate remain open.

---

## Professional Theme page-specialization handoff — 2026-12-06

Branch `feat/beta12-page-specialization` advances all six unsigned source packs to `1.4.0`. The closed Blueprint v2 vocabulary now includes Gallery collections, featured/video collection shells, Biography/Social, Update journal, Membership comparison and Support/contact. Layout rendering reuses only m45 Public Catalog, m44 Public Teaser, published tier-name, validated published external-navigation and escaped CMS authorities. No private-media/player URL, price, entitlement or package-controlled markup/code path was added.

Run `php tests/theme_page_specialization_tests.php` plus the Blueprint, public presentation, catalog, teaser, membership and Studio suites, then the hosted installed HTTP/Chromium matrix. Runtime artwork bytes are unchanged while the four review variants add exact preview provenance; production signing, rights approval, real hosting, accessibility/security review, beta.12 packaging and every gate remain open.

## Professional Theme v1.4.0 preview-package handoff — 2026-12-06

Branch `feat/beta12-theme-package-previews` adds four exact WebP review bitmaps to every source pack: desktop 640×400, tablet 420×524, mobile 300×650 and backgrounds-only 640×400. The creator-bearing variants derive only from each retained non-explicit demo cutout and environment; backgrounds-only derives from people-free environment/overlay art. All 24 files are bound by manifest SHA-256, deterministic candidate descriptors and signed provenance. Source declarations remain `publisher_review_required` and `commercial_approval=false`.

The package manager keeps the responsive `<picture>` and adds direct review links for each fixed authenticated private no-store route. `PackageStore` remains the only install/update authority; tests use an ephemeral RSA key and exercise v1.4.0 → v1.4.1 → rollback → remove → reinstall on Lite and Pro. No production signature, public package, real-host evidence, artwork approval or gate closure is created.

---

## 1.0.0-beta.12 installed-upgrade acceptance handoff — 2026-12-06

Branch `test/beta12-installed-upgrade-acceptance` starts from exact merged beta.12 main `53bd8e247f6dbb6efc241de3f95fd4a580b1fe0b`. It adds an owner-only manual workflow that reads the preserved unpublished beta.11 and beta.12 drafts by release ID and all 32 immutable asset identities, independently verifies both detached signed release sets, installs beta.11 into disposable MySQL, applies the signed beta.12 runtime upgrade, and proves the source cutover leaves the database and private installation files unchanged.

The same installed fixture then applies beta.12 additive migrations through the preserved administrator session and real CSRF-protected setup route. It creates a CI-only RSA key in memory, writes only the public key into the disposable site, signs the exact shipped Midnight source-pack bytes into a private temporary ZIP, installs it through `PackageStore`, verifies the replaceable creator-image Studio, rechecks owner/moderator/anonymous authorization, and captures the upgraded dashboard in hosted Chromium. The helper is GET-only and neither the ephemeral private key nor package enters uploaded evidence. Qualify the exact PR head on hosted Linux, merge only that head, then dispatch `.github/workflows/beta12-installed-upgrade-acceptance.yml` from exact main and retain its run/artifact IDs. This remains synthetic CI: real cPanel/VPS, production publisher/rights, provider, accessibility/security/legal and all ten commercial gates stay open.

---

## 1.0.0-beta.12 release-identity handoff — 2026-12-05

Branch `feat/beta12-release-identity` starts from exact merged main `f29f107b445f45653d6ee52b4f0592c44f02d7e2`. It advances `VERSION`, package compatibility, source/release-set inventories, workflow artifact names and operator documentation to beta.12 while leaving every preserved beta.1 through beta.11 release and owner-gated beta.11 acceptance harness unchanged. One fixed beta.12 concurrency namespace serializes owner dispatches; the workflow checks the complete `v1.0.0-beta.12-private-staging-` release namespace before materializing the signing key or building archives and rechecks immediately before draft creation. A prior draft from any commit therefore blocks a second beta.12 package. Qualify exact head on Linux with ext-zip/OpenSSL, review and merge only the accepted commit; then an owner may dispatch from exact main. The resulting draft must remain unpublished and separately feed a pinned beta.11-to-beta.12 installed-upgrade acceptance workflow. Real hosting, publisher rights/signing, accessibility/security/legal/provider acceptance and all ten gates remain open.

---

## Authoritative Public Catalog Studio handoff — 2026-12-05

The Professional Theme Studio now chooses the same core content authority as the installed public route: Galleries/Videos render the existing m45 Public Catalog fragment and published projection, while Updates retains the m44 Public Teaser fragment and projection. Catalog mutations remain solely on `/admin/public-catalogs` with its manager, CSRF, optimistic revision, safe-field/approved-image and exact typed publish/remove checks. Contextual return is the closed validated theme/section 303; arbitrary URLs and referrers are never accepted. The owning full editor is the no-JavaScript fallback, admin UI is not framed, and m40/package grammar/art/CSS receive no catalog authority.

Focused PHP checks cover the reusable compact fragment, exact return route and core inspector switching. Installed HTTP proves catalog draft byte-isolation, stale/invalid-return refusal, publish/remove propagation to both Studio canvas and public page, and truthful empty output. The Chromium matrix selects Public Catalogs for Galleries/Videos and Public Teasers for Updates at 1440/390 across all six themes. Run `php tests/public_catalog_tests.php`, `php tests/public_teaser_tests.php`, `php tests/theme_slot_studio_tests.php`, `php tests/theme_public_presentation_tests.php`, syntax checks and the disposable MySQL/MariaDB installed suite. Hosted exact-head qualification, independent review, real hosting, accessibility/security and beta.12 packaging remain open; no gate is closed.

---

## Atomic Professional Theme transition handoff — 2026-12-05

`PackageStore` now coordinates every theme install, update preview/apply, rollback, recovery and removal under package-lock then `ThemeCustomizationMutex`. Installation validates the signed target blueprint and all retained m40 documents before creating the install staging tree. Normal and recovered removal retain customer customization rows, and only a compatible same-ID reinstall may republish a package. `ThemeSlotStudioController` uses `mutatePreviewableThemeCustomization()` for every m40 write and final creator-wizard save; it receives the exact signed generation verified after both locks. `ThemeCustomizations::*WithMutex()` accepts only a live guard for the same PDO connection and theme ID.

Focused regressions cover wrong-theme and released-guard misuse, stale preverified-generation replacement, lock contention before callbacks/renames/journals, update/rollback recovery ordering, incompatible retained draft/publication/history reinstall refusal, and exact row preservation after compatible removal/reinstall. The delivery suite uses only its ephemeral CI key for all six exact themes on Lite and Pro through `1.5.0 → 1.5.1 → rollback → remove → reinstall`, preserving payload, minimum-core, edition and provenance authority. No production key/signature, commercial approval, premium entitlement or host acceptance is added.

---

## Contextual Public Teaser Studio handoff — 2026-12-05

This increment extracts the existing Public Teaser forms into a reusable core-owned fragment and renders it in the Professional Theme Studio only for Galleries, Videos and Updates. The selected core component opens the inspector client-side; without JavaScript it links to `/admin/public-teasers?section=...`. All mutations remain on that route with its existing manager, CSRF, m44 optimistic revision, fixed-vocabulary/image and typed publish/remove authority. The only contextual return is the exact validated theme/section Studio 303; arbitrary URLs/referrers are absent.

Focused PHP proves the closed contract and role refusal. Disposable installed HTTP covers anonymous/CSRF/stale/invalid-section/invalid-return refusal, exact redirects, draft byte-isolation and publish/unpublish propagation. The existing Chromium runner now visits all three sections at 1440/390 for all six themes and emits one contextual Galleries inspector screenshot per theme/viewport. Run `php tests/public_teaser_tests.php`, `php tests/theme_slot_studio_tests.php`, syntax/distribution checks, then the disposable MySQL/MariaDB installed suite. Hosted exact-head acceptance, independent review, real hosting, accessibility/security and beta.12 packaging remain open; no gate is closed.

---

## Design Studio shared-shell preview handoff — 2026-12-05

The installed theme-slot Studio page picker now includes `signin` and `global_footer` as authenticated read-only canvases. The Sign In preview is fixed core markup with inert disabled controls and no form, credential names, secrets, package CSS, package art, cutouts or customization state. The Global footer preview loads the existing private `GlobalVisualLayouts::load('footer')` draft and exposes only its exact referenced Design Studio IDs through the existing manager-only private/no-store asset route. Both canvases are same-origin, no-store and sandboxed without scripts/forms; their layer entries link to the existing owning editors and cannot mutate m40.

Run `php tests/theme_slot_studio_tests.php`, `php tests/theme_public_presentation_tests.php`, the release/upgrade inventory tests, and disposable installed HTTP/Chromium acceptance. With browser artifacts enabled, the installed fixture captures both canvases at 1440 and 390 pixels for all six themes. Hosted qualification, real hosting, accessibility/security review, signed distribution and all commercial gates remain open.

---

## Deterministic Professional Theme package-delivery handoff — 2026-12-05

`scripts/build-signed-package.php` now keeps candidate creation, signing and trusted assembly separate. Candidate validation shares the exact package policy but is explicitly non-authoritative and unused by `PackageStore`; assembly requires a detached signature plus an independently provisioned publisher key, writes fixed lexical/stored/1980/0644 ZIP metadata and reopens the completed archive through `PackageVerifier::inspect()` before exclusive publication. Customer source/install and runtime-upgrade archives exclude this maintainer tool.

`tests/theme_package_delivery_tests.php` uses only a disposable RSA key to build both deterministic candidate metadata and repeatable ZIPs for all six exact `1.5.0` source packs, verifies final archive metadata and trust/mutation refusal, and performs 12 fresh disabled installs across Lite and Pro. No production key or signature exists. Current source provenance is still `publisher_review_required` and `commercial_approval=false`; authorized external signing, rights review, real hosting, accessibility/security acceptance, staging packaging and every commercial gate remain open.

---

## Signed installed theme preview-image handoff — 2026-12-05

Branch `feat/beta12-theme-preview-assets` starts from exact main `6d4d4d09b5d56eb4326ba6e0899b16a99af4c004`. It adds optional `theme_catalog.previews` references for four fixed viewports, binds each redundant digest to the signed file descriptor, rechecks decoded immutable bytes through `previewableThemeGeneration()`, and exposes only manager-authenticated private no-store GET/HEAD routes. The marketplace chooses desktop/tablet/mobile responsively and exposes a backgrounds-only inspection link. Legacy packages keep core miniatures.

No bitmap or six-theme source-pack file is changed. Source packs remain unsigned publisher inputs; preview metadata cannot purchase, activate or publish anything and cannot reference private media or a URL. Run the Professional Theme, package, installed HTTP/Chromium, backup and release/upgrade distribution suites. Hosted exact-head qualification, independent review, authorized publisher signing, staging packaging and real hosting remain required; no gate is closed.

---

## Explicit public catalog handoff — 2026-12-05

`PublicCatalogSchema`, `PublicCatalogs`, the manager controller, route-bound exact-byte preview controller and core renderer add independently published Gallery/Video catalogs. Public state is closed to public copy/category/indicator/core action and approved image ID+digest; it never reads private content/media/member/commerce tables. Search/category/page are bounded, order is stable and no total is exposed. Video actions only enter the existing protected member shells. Run `php tests/public_catalog_tests.php`, disposable `php tests/mysql_public_catalogs.php`, installed package HTTP acceptance and the three-width section-art Chromium suite. This does not close real-host, provider, artwork, accessibility, security, packaging or commercial gates.

---

## Public teaser snapshot handoff — 2026-12-05

- Branch `feature/beta12-public-teaser-snapshots` starts from exact main `4eb31006adff3e70199528de54779713f2347195` and appends m44.
- `PublicTeasers` owns three optimistic private drafts and explicitly published snapshots containing only bounded public title, summary and optional approved Design Studio asset ID.
- `/admin/public-teasers` retains site-settings authority, CSRF, typed confirmation and separate CMS page publication. Public assets also require an active published page, current snapshot reference and exact-byte safety.
- `PublicSite` supplies data only for Galleries, Videos and Updates; `Layout` renders escaped core markup in plain/v1/v2 pages. No theme package or private content table selects the source.
- Hosted exact-head qualification, review, real hosting and staging packaging remain required. No release or gate is closed.

---

## Public membership snapshot handoff — 2026-12-05

- Branch `feat/beta12-public-membership-snapshot` is based on merged main `110e120558dfbf9d2c1138abf724ef777dbaf05b` and appends m43 after the signed Theme Blueprint v2 foundation.
- `PublicMembership` stores one optimistic private ordered-ID draft and one explicitly published copied `{id,name}` snapshot. Only active tier IDs can be saved/published; current inactive/missing records suppress output without rewriting history.
- `/admin/tiers` retains existing site-settings authority and CSRF, and adds exact typed publish/unpublish confirmations. Page publication remains separate.
- `PublicSite` supplies names only on a published Membership route; `Layout` renders escaped core markup in plain and v2 pages. No package controls the source and no price, benefit, count, purchase or private-content claim is emitted.
- Local and hosted exact-head qualification, review, real hosting and staging packaging remain required. No release or gate is closed.

---

## Beta.12 signed section-art handoff — 2026-12-05

Branch `feat/beta12-theme-section-art` starts from exact merged main `1a71cf0f868d239a108983c5559efa7819d82d77`. It extends the verified v2 projection so a section's signed `asset_key` resolves through the unchanged non-demo public catalog or immutable published customization and renders inside that exact core-owned section. The layout recomputes section membership from the canonical blueprint projection; package markup, CSS, URLs, prices and private-media paths remain unrepresentable. Missing/revoked artwork leaves safe owner content, and v1 retains its global scene DOM.

The installed fixture publishes the six inner marketing pages plus all legal/safety aliases through guarded administrator HTTP, reloads them from the real database, verifies exact section-role maps, demo exclusion and fresh-request `public_ok` revocation, and exercises Galleries, Videos, About, Updates, Membership, Contact and Privacy in Chromium at 1440, 820 and 390 pixels. All six stable themes also receive rendered worst-case light/dark contrast review. First/hero section art is eager/high-priority; below-fold art is lazy/async. The fixture returns pages to draft afterward. `public/assets/theme-public-components.css` is included in source and upgrade inventories. Hosted exact-head Actions, independent review, real Lite/Pro hosting, authorized publisher signing and beta.12 staging packaging remain required; no gate is closed.

---

## Beta.12 Theme Blueprint v2 handoff — 2026-12-05

Branch `feat/beta12-signed-theme-packages` layers on the v2 contract and converts the six publisher source directories to version `1.2.0`. Every public page now carries a theme-specific profile and ordered fixed core components while the exact background/cutout PNG hashes remain unchanged. Sign-in and member-dashboard declarations remain protected and sectionless. The directories are not signed artifacts: an authorized offline publisher key must produce and distribute the installable ZIPs before they can be described as downloadable signed packages.

Branch `feat/beta12-theme-blueprint-v2` starts from merged main `4d02d1ac8e320b79760b1b99e8e6668d9979b529`. It adds an optional signed v2 document with strict per-page profiles and bounded ordered core components while retaining the v1 admission and renderer path. Public marketing/legal pages may use the canonical v2 projection; sign-in/member declarations remain sectionless and protected. Unknown fields/components/variants/tokens/actions/asset keys fail closed, and package PHP/JS/HTML/CSS/URLs/prices/private media are not representable.

The HTTP fixture signs v2 archives, proves a correctly signed unknown component is rejected, installs the valid package and captures desktop/tablet/mobile Chromium; separate installed fixtures retain v1 regression. Release and upgrade inventories include the new runtime class and schema guide. Hosted exact-head Actions, review, authorized publisher signing, real hosting, independent accessibility/security and beta.12 staging packaging remain required; no gate is closed.

---

## Professional Theme three-pane image-editor handoff — 2026-12-05

Branch `feat/beta12-design-studio-canvas` starts from merged main `4d02d1ac8e320b79760b1b99e8e6668d9979b529`. It reorganizes `/admin/design/theme-slots` into an installed top bar, left Structure/Layers/Image Slots region, responsive private canvas and right selected-layer inspector. The inspector and quick actions mirror the existing named inputs; the server still decodes every submitted slot through `ThemeCustomization`, rechecks signed generations/local bytes and writes only an optimistic private m40 revision.

No new publication authority exists. Save draft uses the existing form, Publish merely links to the separately confirmed snapshot form, preview-without-cutouts remains non-persistent, and remove/replace never deletes package, background or local bytes. Exact-head hosted Linux/MySQL/MariaDB/Chromium, review/merge, signed packages, release archives, real hosting and all commercial gates remain pending.

---

## Beta.12 five-step creator-image batch wizard handoff — 2026-12-05

Branch `feat/beta12-theme-batch-wizard` is rebased on merged main `c5511aaaf701c103436108f80bf9d5df1492285f`. `/admin/design/theme-slots/creator-wizard` is a core-owned, session-bounded five-step workflow: batch upload, signed-role assignment, responsive adjustment, private preview and one final optimistic m40 draft save. Uploads reuse DesignImages metadata/private-storage checks plus actual-alpha validation. Only creator roles shared with `ThemePublicPresentation` are available; preview-only demo sources are stripped, and background/package assignments are copied through unchanged.

The session retains IDs and inert canonical customization only, expires after 30 minutes and is limited to three recent wizard instances. Every request re-verifies the installed signed generation and every local asset. Steps 1–4 do not mutate the draft; step 5 saves once against the revision captured at start. No action publishes a customization, activates a package, publishes a page or deletes bytes. The browser fixture uses a visible 16×16 RGBA cutout and verifies decoded transparent/opaque pixels plus nonzero six-pane composition bounds. Exact-head hosted MySQL/MariaDB/HTTP/Chromium/package/upgrade evidence, review and merge remain required. No gate is closed.

---

## Beta.12 six-theme composition handoff — 2026-12-05

- Branch `feat/beta12-theme-compositions` is based on merged main `9c0b8842c9cde1fe94a5a695765be0395be44c00`, preserving the m41 schedule, bounded public renderer, disabled promotion-draft inventories and verified theme marketplace onboarding.
- `ThemePublicComposition` maps the six stable signed package IDs to fixed core navigation, hero, cards, membership, footer, typography and responsive systems across seven marketing pages plus public legal/safety aliases.
- Layout recomputes the composition from trusted theme/page/layout identity; package data cannot supply markup or CSS. Missing creator cutouts preserve the signed environment, and preview-only demo cutouts never auto-publish. Sign-in/member pages retain the protected renderer and accept only fixed core chrome from a reverified allowlisted stable ID.
- Installed acceptance selects synthetic signed packages through guarded administrator HTTP and checks all six in Chromium at 1440, 820 and 390 pixels, producing 90 demo-preview/removed/replacement/sign-in/authenticated-dashboard screenshots when the hosted browser lane runs.
- Focused presentation (143), UI (77), member-foundation (119), customization (26), schedule (10) and disabled-promotion (17) checks pass locally. This Windows PHP lacks the GD/Fileinfo, OpenSSL and ZIP extensions required for the full signed install/upgrade suite, so exact-head hosted Linux Actions must qualify those paths.
- Dynamic authorized content/offer integration, owner-approved pricing/copy, signed beta.12 distribution, independent accessibility/security review and real Lite/Pro hosting remain. No release was published and no gate is closed.

---

## Global Navigation Builder handoff — 2026-12-05

Branch `feat/global-navigation-builder` is rebased on merged main `3dbfab6c239f40f4fa635f12be714dc362ef206c` and appends m42 after m41. It extends the existing Visual Navigation draft/publish authority with safe internal and HTTPS external links, one-level dropdowns, retained history/restore, inactive preview and closed responsive header presets. Sign-in, membership and member-account destinations remain fixed; an existing member cookie is revalidated before the core-owned `/members` action replaces guest actions. Package/theme data cannot set authentication, entitlement, markup, CSS or credential URLs.

Focused PHP/schema/UI tests and JS/Python syntax pass locally. This Windows PHP lacks Fileinfo, ZIP and MySQL, so installed MySQL/MariaDB HTTP, Chromium screenshots, clean distribution and signed-contract execution remain hosted exact-head requirements. Do not merge without successful hosted acceptance and review. No release or gate is closed.

---

## Advanced Design Studio workspace handoff — 2026-12-05

Branch `feat/beta8-studio-panel-layout` starts from merged main `2f35eca205397f46341cd474126e44031d427257`. It reorganizes the existing private visual builder into Components / live Canvas / Layers & properties regions. Both side panels collapse independently, clean preview hides them without changing the draft, and returning to edit restores the prior choices. The controls are transient browser state and create no new publication or authorization path.

Local PHP/Node syntax, 77 UI checks, and desktop/tablet/mobile Chrome interaction pass. The complete design suite is locally blocked by the workstation's missing Fileinfo extension; hosted Linux/installed MySQL/MariaDB/Chromium Actions, review and merge must qualify the exact commit. No release or commercial gate is closed.

---

## Beta.10 scheduled-publication handoff — 2026-12-04

Branch `feat/beta10-scheduled-publishing` appends m41 schedule custody and adds owner/administrator UTC schedule, reschedule, cancel, calendar and bounded due-processing controls to `/admin/content`. The installed `scripts/publish-scheduled-content.php` command is finite and cPanel-cron compatible. Every execution delegates to the existing final publication and Pro video authorities; refusal stays private and records only a generic code. Setup, Site Health, signed DB contract/registry revision 20, source/upgrade inventories, MySQL/MariaDB, installed HTTP/Chromium and full encrypted recovery are included. No real-host deployment, merge, release publication, provider acceptance or gate closure is claimed.

---

## Beta.12 public Professional Theme shell handoff — 2026-12-05

- Branch `feat/beta12-theme-public-shell` starts from merged main `3dea5471323bc3a459fb04dac66f7487bff77dcf` (through PR #289, including m41 scheduling).
- `ThemePublicPresentation` resolves only the active, selected, freshly verified signed generation plus the immutable m40 snapshot for seven exact anonymous page IDs.
- Package backgrounds use public logical keys. Published local creator images use `/theme-public-asset/<exact-role>/<id>` and are reauthorized against the active generation, exact snapshot role and current `public_ok` flag for every GET/HEAD.
- `/theme-public.css?page=<fixed-id>` contains normalized numeric placement/filter rules only; shadow/glow/outline/soft-fade map to fixed core classes. Demo package cutouts cannot resolve through the public catalog.
- Sign-in and authenticated member shells remain outside publisher-controlled rendering. The public footer adds core-owned 18+, privacy, terms, support and report-content links.
- Focused tests and disposable installed HTTP/Chromium desktop/mobile screenshot paths are included. Remaining work includes full distinct component/page fidelity, Actions/review/merge, signed packages, staging release packaging, accessibility and real Lite/Pro hosting. No gate is closed.

---

## Beta.12 Professional Theme source-artwork handoff — 2026-12-04

Branch `feat/beta12-theme-source-artwork` starts from exact merged main `eb3d68133021b50ec08c97142ad24390fd5fc7be`. It preserves the six stable package IDs, updates their approved display names/version `1.1.0`, and copies twelve verified staged PNGs byte-for-byte into unsigned publisher source packs. Each blueprint reuses one people-free environment across background roles and marks its transparent non-explicit creator cutout `demo=true, public_default=false`. Public active-theme catalogs exclude demo references; manager preview resolves only fixed `demo-<role>` keys. Removing every cutout reference leaves the public background catalog unchanged.

No signing key, signed theme ZIP, source-upload/editor UI, public page renderer, new persistence, release archive, installed screenshot or deployment is included. The source packs are not installable until separately signed through the existing offline publisher process. Local lint, static customization and exact-byte checks are available; full signed/image tests require Linux PHP with GD/fileinfo/OpenSSL/ZIP because this Windows PHP lacks those extensions and the complete suite also meets the known symlink-privilege failure. All ten gates remain open.

---

## Beta.12 theme-slot editor handoff — 2026-12-04

- Private route: `/admin/design/theme-slots`, authority `site.settings.manage`, m40 required.
- Installed signed blueprint themes only; package previews use fixed logical keys and local previews reuse authenticated design assets.
- Background and creator-cutout groups are separate. Source replacement preserves responsive/effect values; removal omits assignment and deletes no bytes.
- Transparent creator replacement accepts PNG/WebP with existing metadata/private-storage checks plus decoded alpha validation. `public_ok` remains mandatory for snapshot publication.
- Client undo/redo and preview-without-cutouts are convenience state only; canonical validation and optimistic revision checks stay server-side.
- No public customization renderer, theme activation, artwork, signing or beta.12 release was added. All ten gates remain open.

---

## Beta.12 theme-customization persistence handoff — 2026-12-04

Branch `feat/beta12-theme-customization-persistence` starts from exact merged main `4ef2bcda572bdca26c904e436c4c8505800fc630`. It appends `m40_theme_customization_persistence_v1` and adds only strict private domain/repository persistence: stable theme ownership, optimistic drafts, retained history, immutable publication snapshots, exact blueprint roles/cardinality, package/design/none sources, bounded per-breakpoint transforms and closed effects. `none` canonicalizes to omission; replacement/removal never deletes source bytes. Signed contract/registry, Setup, Site Health, release inventories, disposable MySQL/MariaDB, SQLite-compatible repository coverage and full encrypted recovery are wired.

Do not infer a working theme from these rows. There is no UI, route, asset delivery, public rendering, activation, artwork, signing or release in this branch. Require exact-head Actions, independent review and merge before integration; real Lite/Pro hosting, browser acceptance, packaging and all ten gates remain open.

---
## Beta.12 Professional Theme blueprint-contract handoff — 2026-12-04

Branch `feat/beta12-theme-asset-boundary` starts from exact merged main `4ef2bcda572bdca26c904e436c4c8505800fc630`. It adds strict decoded MIME, dimension and transparency enforcement for signed blueprint artwork, preserves verified installed bytes in memory after each full signature/hash/exact-file recheck, and derives a fixed logical-key catalog without accepting paths from HTTP callers. `/theme-asset/<logical-key>` serves only the selected enabled theme with GET/HEAD, bounded public caching and `nosniff`; `/admin/theme-preview-asset/<logical-key>?id=...` applies existing manager package-preview authorization and private no-store responses. Legacy CSS-only packages and the six `contract-only-empty` scaffolds have empty catalogs and remain compatible. No uploads, persistence, editor UI, artwork, signing, package build or release is included. Local PHP/Python syntax and diff checks pass; the full Windows suites remain blocked by the existing symlink privilege failure and missing GD/OpenSSL/ZIP extensions, so Linux CI/real-host acceptance is still required.

The six Professional Theme source manifests opt into a restricted `contract-only-empty` mode. Their null/empty assets are schema scaffolding only and must not be described as working visual themes. No m40 persistence, public asset serving, artwork, editor, signing key, package, deployment or release was added. Focused blueprint/catalog checks pass locally; the full pre-edit suite stops before assertions because this Windows process cannot create the required symlink fixture. The default PHP has no enabled OpenSSL/ZIP, and enabling its bundled DLLs reaches the existing Windows Phar-path refusal, so the signed-package/distribution suites require the accepted Linux PHP 8.3 toolchain before integration. All ten commercial gates remain open.

---

## Beta.12 private on-site notification handoff — 2026-12-04

Branch `feat/beta12-member-notifications` follows merged m37/m38 and preserved-upgrade acceptance at exact main `668b3782b04ee98466165644522ec46636c0a130`. It appends `m39_member_onsite_notifications_v1`, adds a default-off optimistic member preference, records publication/restoration events in the existing moderation transaction and exposes only currently entitled titles through `/members/notifications`. Enabling starts after existing events. Mark-all-read advances through all current events, including inaccessible ones, to prevent a later entitlement change from reviving old activity. The feature is strictly on-site and adds no email, push, provider or public-feed path.

Require focused PHP and syntax checks, disposable MySQL/MariaDB installed HTTP, authenticated 390/1280 Chromium screenshots, exact-head Actions and independent review before merge. Real hosting, beta.12 packaging and independent accessibility/security acceptance remain open; all ten commercial gates remain open.

---

## Beta.12 member favorites and collections handoff — 2026-12-04

Branch `feat/beta12-member-favorites` starts from exact main `8a8d4b3e0a231824c90fcc787c160a8a78a65fc2`. It reserves append-only m37 and adds three reference-only tables, member-session-scoped mutations, fresh entitlement filtering and a responsive saved-content workspace. The signed contract advances to revision 16 without rewriting m23–m36. Qualify the exact head through focused PHP, disposable MySQL 8/MariaDB 10.11 persistence/rollback/isolation, installed HTTP, authenticated Chromium at 390/1280 px, full Actions and independent review before merge. Do not package or publish from this branch. Real Lite/Pro hosting and all ten commercial gates remain open.

---

## Beta.12 optional viewing-history handoff — 2026-12-04

Branch `feat/beta12-private-viewing-history` follows merged m37 at exact main `0f10a3c496d5e05eed2c4e864f32ba6b6279765b`. It appends m38 preference/history tables, `/members/history`, post-authorization recording, entitlement-filtered recent items, and CSRF-protected enable/clear/disable controls. History defaults off and stores no title/media/storage/provider metadata. Require disposable MySQL/MariaDB HTTP, authenticated 390/1280 Chromium screenshots and exact-head Actions before merge; do not package, publish or deploy from this workstream. All gates remain open.

---

## Beta.7 → beta.11 installed-upgrade acceptance workstream — 2026-12-04

The schema-neutral acceptance branch adds an owner-gated workflow for the preserved beta.7 draft (`469574322`) and exact beta.11 draft (`469747742`). It pins all 32 asset IDs/sizes/digests, verifies both signed release sets before executing package code, installs beta.7 into disposable MySQL, applies beta.7 schema through authenticated CSRF-protected HTTP, and consumes the verified beta.11 upgrade bytes with the existing signed operation plan on a stopped disposable installation. It then checks exact runtime state, DB/private-file persistence, administrator/moderator/anonymous authorization and a real Chromium administrator dashboard. It neither rebuilds releases nor changes schema, and all readiness/real-host/rollback-complete claims remain false. Full evidence requires review/merge because unpublished-draft access needs an owner-dispatched default-branch workflow with `contents: write`; do not weaken that boundary to make PR execution automatic.

---

## 1.0.0-beta.11 release-preparation handoff — 2026-12-04

Branch `release/beta11-private-staging` starts at exact merged main `0aeac76cb20c7fc9363adf7c8e0f437e1a783e87`. It advances `VERSION` and the owner-only private workflow to beta.11 and binds consolidated release/install/beta.7-upgrade documents into the source inventory and signed release set. The feature PRs have merged and their exact heads passed Linux, MySQL 8, MariaDB 10.11, installed HTTP, authenticated Chromium, responsive rendering and S3 protocol checks. Qualify this release branch with fresh Actions and review, merge only the exact accepted head, then dispatch only from the resulting exact main commit. Keep the GitHub release draft unpublished; no commercial gate is closed.

---

## Beta.11 guided membership plan handoff — 2026-12-04

Branch `feat/beta11-membership-wizard` adds `TierPlanDrafts` and a four-step `/admin/tiers?view=wizard` workflow. The normalized v1 draft stores name, description, up to 12 benefits, provider-neutral display price in integer minor units, duration and renewal metadata under a private `ac_settings` key; the associated `ac_membership_tiers` row is inserted atomically with `is_active=0`. Rendering escapes all customer text, the browser review uses `textContent`, and only active owner/admin records can persist. No `ac_memberships` or billing lifecycle row is created or modified. Focused unit, syntax and UI tests pass locally. Run disposable MySQL/MariaDB `mysql_http_auth.py`, authenticated Chromium, full PHP suite, review and Actions before merge; real processor/provider acceptance and all commercial gates remain open.

---

## Advanced content management handoff — 2026-12-04

Branch `feat/beta10-advanced-content-management` starts from beta.7 main `fa00b32dbb0dc1ac1064d265d97622191f39c1d0`. It adds `/admin/content`, a moderator-authorized GET-only catalog over existing `ac_content`/media/safety/creator/video ledgers. Search and canonical filters are bounded, continuation is keyset-based, and the query never selects private storage keys, provider references, evidence or media bytes. The responsive cards report only generic retained state and link to existing authoritative moderation routes. Focused PHP/syntax checks pass locally; Windows cannot run the Unix symlink suite or disposable MySQL/Chromium acceptance. Require Linux MySQL 8/MariaDB 10.11 installed HTTP, authenticated 320/1280 px Chromium and private `adult-core-beta10-content-library-{mobile,desktop}.png` evidence before merge. Categories/tags, collections, scheduling and bulk metadata remain separate work; scheduling must revalidate all publication gates when it executes. No gate is closed.

---

## Professional Themes and Marketplace handoff — 2026-12-04

Branch `feat/beta9-professional-themes` is rebased on exact main `83e33629514f6371397e28815e03adf0bf9f8e6f`, including the accepted beta.10 content-operations increment, and owns only theme/package-preview surfaces. It adds the six Professional Theme source packs, strict signed metadata/CSS policies, authenticated responsive marketplace, full bundled preview and installed browser evidence. It deliberately does not modify the four Design Studio `ThemeCatalog` IDs or editor core.

Local focused catalog/UI/PHP/Node/Python checks pass. The Windows host cannot run OpenSSL package lifecycle, PDO MySQL/MariaDB, installed authenticated browser, POSIX permission or symlink fixtures; those must pass in Linux Actions. Publisher signing/download, Premium entitlement, real cPanel/VPS install, independent accessibility/security review, beta.9 packaging and any release publication remain outstanding. Do not merge until review and required Actions pass; no gate is closed.

---

## 1.0.0-beta.7 release-preparation handoff — 2026-12-04

Branch `release/beta7-private-staging` starts at exact merged main `5b02d6998d2cc421a712d350e2faf7543fde2d4b`, advances VERSION and the owner-only private workflow to beta.7, and binds beta.7 release/install/beta.6-upgrade documents into the source inventory and signed release set. PR #269 passed PHP, MySQL 8, MariaDB 10.11, installed HTTP, authenticated Chromium, responsive rendering, S3 protocol and release-contract checks; run `47397820772` exported ten installed screenshots as artifact `15873488596`. Merge this release branch only after its fresh Actions pass, then dispatch only from the resulting exact main commit. The draft must remain unpublished and all ten gates remain open.

---

## Coordinated brand-style handoff — 2026-12-04

Integrated commit `258b860` adds four trusted brand recipes paired exactly with the original theme IDs. `BrandStylePresets` validates each palette/text-style set through the existing global validators and replaces both private drafts in one transaction after locking and comparing both revisions. The authenticated Design Studio provides responsive previews and explicit confirmation; active themes, layouts, media and published snapshots remain untouched. Focused design/UI and desktop/mobile Chrome checks passed; `mysql_install.php` and installed HTTP/Chromium coverage now prove atomic persistence and capture private evidence in Linux CI. This Windows PHP lacks Fileinfo/PDO MySQL and cannot run those complete suites. No real-host or gate acceptance is claimed.

---

## Guided add-on configuration handoff — 2026-12-04

Branch `feat/beta7-integration-guidance` extends the merged beta.6 package catalog with canonical setup/configured states and a dedicated `/admin/packages/configure?id=…` workspace for approved signed information modules. The page binds the current package ID/version/manifest digest/settings revision and renders only the existing signed enum choices; saves still post through `PackageStore::saveAdminInfoSettings()` with CSRF, recent-manager, runtime compatibility and optimistic revision checks. Package cards no longer embed settings controls. `tests/package_configuration_ui_tests.php` provides OpenSSL-independent focused coverage, while the existing signed-package and disposable HTTP suites now cover navigation, invalid IDs, save redirects, stale revisions and configured filtering. Run full Linux/OpenSSL/MySQL/MariaDB/browser Actions and capture installed browser evidence before merge. No provider secret enters the browser, no executable extension is enabled and all ten commercial gates remain open.

---

## Guided administrator workspace handoff — 2026-12-04

Branch `feat/beta7-admin-guidance` starts from exact beta.6 main and groups the existing authenticated navigation by task, adds fixed contextual descriptions, and renders a five-step dashboard guide from persisted local state through `AdminSetupGuide`. It introduces no new mutation route and retains controller authorization/CSRF/MFA/licensing boundaries. Focused UI/member/MFA suites, full PHP lint, responsive Chromium rendering and screenshot capture pass locally. This Windows runtime cannot run the Unix permission-gated full suite or disposable MySQL installed browser path; require Linux MySQL/MariaDB Actions, review and real-host accessibility checks before merge or packaging. No gate is closed.

---

## Member library discovery handoff — 2026-12-04

Branch `feat/beta7-member-library-discovery` adds normalized 80-character title search and canonical access-type filters to `/members/library`. `MemberLibrary::page()` computes the parameterized title match inside its existing 5,000-row bounded published-candidate scan, then considers that flag only after `Entitlements::canView()` succeeds; an unavailable row cannot become a result or cursor. The server-rendered controls preserve filter state across authorized keyset continuation, publish no totals, and return neutral empty/error states. Focused member/UI/syntax checks run locally; the disposable MySQL HTTP suite and `mode=member-library` authenticated Chromium path must run on Linux CI and write `adult-core-beta7-member-library-{mobile,desktop}.png` to the existing private browser-evidence artifact. Real hosting, cross-browser/manual accessibility/security review and every gate remain open.

---

## 1.0.0-beta.6 release-preparation handoff — 2026-12-04

Branch `release/beta6-private-staging` advances VERSION and the owner-only private workflow to beta.6 on top of the exact package-manager feature branch, adds add-on-focused release/install/upgrade documents, and requires them in the release manifest and distribution regression. It inherits the sanitized customer ZIP and external package-install harness. Rebase to resulting main after the feature merge, then merge only after Actions pass and dispatch only from exact main. The draft remains unpublished and all ten gates remain open.

---

## Visual add-on manager handoff — 2026-12-04

Branch `feat/beta6-package-manager-discovery` adds `PackageCatalog` and upgrades `/admin/packages` with installed/active/attention/theme/configurable counts, bounded name/ID/publisher/version search, canonical type/status filters, responsive cards, visible configuration/blocker states and section navigation. Package state mutation remains exclusively in the existing signed POST actions. `tests/package_tests.php` covers the pure catalog model; `package_http_acceptance.py` exercises filters against a disposable installed site; the authenticated Chromium theme-preview fixture now verifies the visual manager and writes a private screenshot artifact when CI supplies an artifact directory. Local UI/model/PHP/Python/Node checks pass, while this Windows host lacks OpenSSL, ext-zip, `pdo_mysql`, Docker and symlink permission for the full suites. Complete Linux package/distribution tests, disposable MySQL/MariaDB HTTP/Chromium, review, PR merge and exact-main Actions before packaging beta.6. No real host/provider acceptance or gate closure is claimed.

---

## 1.0.0-beta.5 release-preparation handoff — 2026-12-04

Branch `release/beta5-private-staging` advances VERSION and the owner-only private workflow to beta.5, adds member-focused release/install/upgrade documents, and requires them in the release manifest and distribution regression. It inherits the beta.4 sanitized customer ZIP and external acceptance harness. Merge only after Actions pass; dispatch only from the resulting exact main commit. The draft remains unpublished and all ten gates remain open.

---

## 1.0.0-beta.4 release-preparation handoff — 2026-12-04

Branch `release/beta4-private-staging` advances the exact private release identity to beta.4, adds beta.4 operator documents, explicitly requires `install-wizard.js`/`InstallInput.php`, and removes `.github`, `tests`, `AGENTS.md`, Composer metadata and ignore files from the full customer installation ZIP. Distribution regression asserts those developer files are absent. Merge only after exact-main beta.4 feature acceptance; dispatch only from the resulting accepted main commit. The workflow remains unpublished, signed, fetch-back verified and ten-gates-open.

---

## Beta.5 member usability handoff — 2026-12-04

Branch `feat/beta5-member-beta6-addons` commit `0c8a5f5` replaces the flat `/members` presentation with a responsive account dashboard while preserving all existing authorization services. Local account/email/profile state, library/profile/security/report tasks and read-only local/verified billing records are separated; unauthorized creator/profile actions stay absent and all member-owned strings remain escaped. Focused member/UI/subscription tests and syntax checks pass. Installed disposable MySQL HTTP and Chromium assertions, including four responsive widths and a private screenshot artifact, must still pass in Actions. Real cPanel/VPS/browser acceptance and signed beta.5 packages are not complete; no gate is closed.

---

## Beta.4 guided installer handoff — 2026-12-04

Branch `feat/beta4-admin-installer` commit `bc487d8` turns the existing one-page `/install/` form into a five-step progressively enhanced wizard while retaining one final POST into the unchanged `InstallService`. `InstallInput::safeBrowserValues()` is the only sticky-value source and excludes the license key and both password fields. Local focused input/UI/rendered acceptance and syntax checks pass; Windows cannot satisfy the repository's POSIX private-directory/symlink and PDO/OpenSSL/Fileinfo requirements. The Linux rendered-site workflow now walks all five real HTTP steps and captures a private review screenshot. Full Actions, real cPanel/VPS database persistence, review/merge and signed beta.4 packages remain pending; no gate is closed.

---

## 1.0.0-beta.3 release-preparation handoff — 2026-12-04

Branch `release/beta3-private-staging` advances `VERSION` and the owner-only draft workflow to `1.0.0-beta.3`, adds exact beta.3 release/install/upgrade documents and binds those documents plus `ThemeStarterLayouts` into distribution/release-set checks. It must merge only after the beta.3 feature PR and green exact-main evidence. Dispatch only from the resulting accepted exact main commit; the workflow creates a new commit-qualified unpublished prerelease draft, retrieves and reauthenticates all 16 assets and publishes three private Actions artifacts. Do not overwrite beta.1 or beta.2. This does not provide real hosting or gate acceptance.

---

## Beta.3 builder/theme handoff — 2026-12-04

Branch `feat/beta3-builder-themes` adds `ThemeStarterLayouts` and four image-free professional layouts paired one-to-one with the unchanged built-in theme IDs. The authenticated homepage/page builder renders a responsive starter gallery; browser loading requires replacement confirmation, records undo, pauses autosave and remains an unsaved private draft. Focused design/UI/Chrome tests pass locally. The installed disposable Chromium editor fixture now asserts the four real cards and writes a private screenshot artifact when Actions provides an evidence directory. Full Linux/MySQL/MariaDB Actions, review/merge and real-host acceptance remain pending; the Windows core suite is blocked by its symlink fixture. No gate is closed.

---

## Authorized member-library pagination handoff — 2026-12-04

Branch `feat/member-library-authorized-pagination` adds `MemberLibrary::page()` and strict `/members/library?before=ID` handling. The database scan stays bounded at 5,000 candidates per request, applies `Entitlements::canView()` before retaining any candidate metadata, fetches one extra authorized record to determine whether an older page exists and uses only the final displayed authorized ID as its cursor. `visible()` remains backward compatible. Unit, disposable MySQL/MariaDB and installed HTTP coverage must prove 260 unauthorized rows cannot hide or leak around 30 authorized rows, malformed/array cursors return neutral 422 responses and later gallery/media checks remain independent. Complete full Linux acceptance, PR review, merge, exact-main Actions and beta.2 repackaging before calling this merged or packaged. Gate 8 and all ten gates remain open.

---

## Generic payment-adapter ingress handoff — 2026-12-04

## Read-only S3 backup freshness monitor — 2026-12-04

Branches `feat/s3-backup-monitor` and `feat/s3-backup-monitor-receipt` added installed `check-backup-s3.php`, an atomic owner-only installation-key-authenticated monitor record, and a generic current/absent Admin Site Health check. The current follow-up records strict redacted success/failure state after every eligible attempt: a later failed remote check immediately invalidates an older success, and a later fully verified success restores health. Existing v1 success receipts remain readable. The CLI derives the installed site's opaque prefix, lists and selects the newest strictly named archive, downloads the entire object into an owner-only working directory, repeats archive/site verification and evaluates freshness only from authenticated `created_at`. Missing, corrupt, unreadable, future-dated and stale state fail without provider details. Unit coverage asserts tamper/link/staleness refusal, identity custody, transition behavior and redaction; MinIO exercises real signed list/get success/failure/recovery requests. Real provider credentials, Lite/Pro scheduling, alert receipt, object-lock policy, isolated restore and RPO/RTO evidence remain external; Gate 9 and all ten gates remain open.

---

## Encrypted S3-compatible offsite backup vault — 2026-12-04

Branch `feat/s3-offsite-backup-vault` adds owner-private `backup-remote.php` configuration, path-style AWS Signature V4 request construction, public-HTTPS/DNS-IP-pinned production transport, conditional site-bound remote mutex, streaming multipart upload, mandatory complete-object retrieval/deep verification and verified count retention that preserves corrupt/unreadable objects. `fetch-backup-s3.php` retrieves one exact named object and publishes it locally only after archive/site verification. Site Health is local/redacted. Focused tests use an in-memory adversarial transport, while a separate Actions workflow builds pinned upstream MinIO and exercises actual signed multipart/list/get/delete protocol against a disposable service. This does not select or approve an offsite provider, prove real Lite/Pro scheduling or monitoring, complete an isolated real-host restore, establish RPO/RTO/immutability, or close Gate 9. All ten gates remain open.

---

Branch `feat/generic-billing-adapter-ingress` adds a default-off `/webhooks/billing` canonical HMAC bridge. `SignedBillingEvent` validates exact event schemas and freshness; `BillingAdapterIngress` dispatches only to atomic verified registration/projection methods in the existing purchase/subscription ledgers. The private `payment-adapter.php` readiness check, disabled example, operator contract and package inventory are included. MySQL/MariaDB and installed HTTP tests cover persistence, exact retry, unsafe configuration custody, forged signatures, refund revocation and redaction. The existing one-shot cancellation reservation/reconciliation classes remain the outbound site-owned adapter boundary. This does not choose or emulate an official processor, expose checkout, or close Gate 4; real provider adapter and financial acceptance remain owner/external work.

---

## External bridge diagnostic handoff — 2026-12-04

Branch `feat/external-integration-readiness` adds `ExternalIntegrationHealth` to the existing owner/admin Site Health path. It reports age/identity verification, image scanning and creator-video scanning separately; verifies owner-private regular config custody, strict enabled/provider/HMAC fields and each installed migration; and returns no configured value or absolute path. The installed HTTP fixture must show all three default-off checks and exact callback requirements in both HTML and JSON. Complete focused, MySQL/MariaDB, installed HTTP, package and exact-main Actions before packaging. No provider was contacted and no gate may be closed from a local pass.

---

## Upgrade operator-runtime packaging handoff — 2026-12-04

Branch `codex/upgrade-operator-runtime-allowlist-20261204` corrects the beta.2 upgrade-package gap identified after the durable systemd rollback merge. `SourceUpdatePreflight::runtimePath()` now admits exactly six installed Pro worker paths: processor, lifecycle, alert and deployment commands plus the service/timer templates. `UpgradeArchive` requires them, runtime staging and signed transition logic carry them, and non-allowlisted repository tools remain refused. Regression must prove a predecessor missing the two new beta.2 commands can add and exactly reverse them, while the upgrade contains no build/signing tools. After PR/exact-main acceptance, create and reverify a new unpublished beta.2 draft from the merged commit; do not mutate beta.1 or claim real VPS/upgrade acceptance. Gate 6, Gate 9 and all ten gates remain open.

---

## Durable Pro worker unit rollback handoff — 2026-12-04

Branch `codex/pro-video-systemd-durable-rollback-20261204` extends the root-only creator-video deployment command without changing the unit templates. `update` must create and fsync one fixed root-only prior-unit snapshot under `/var/lib/adult-core`, authenticate its exact three-file inventory, app root, service identity and SHA-256 digests, and refuse to overwrite unresolved custody. `rollback-update` requires recognized units, disabled/inactive supervision and a valid locally quiesced application drain before restoring exact prior bytes; `finalize-update` requires the current reviewed template pair active, the application resumed and the rollback snapshot still valid before retiring it. Verify Bash syntax, static refusal/tamper contract, real `systemd-analyze`, source distribution and exact-head Linux acceptance before merge. No real VPS, forced-crash/power-loss, independent writer quiescence, journal/heartbeat or load evidence exists; Gate 6 and all ten gates remain open.

---

## MFA-bound privileged password recovery handoff — 2026-12-03

Branch `codex/privileged-mfa-password-recovery-20261204` adds m36 and anonymous `/admin/recover` routes for active owner/admin/moderator accounts with pre-enrolled MFA. A neutral request issues a five-minute-cooldown, 30-minute hashed token through the configured fixed HTTPS email origin. Reset requires that link plus TOTP or one unused recovery code; factor consumption, password change, token clearing, `staff_session_epoch` increment and `password_recovered` audit are atomic. Setup, health, signed database contract revision 15, release inventory, loopback SMTP and disposable MySQL/MariaDB tests must pass before merge. No email-only bypass exists. Real provider delivery, no-factor offline owner recovery, real cPanel/VPS browser and accessibility exercises, and independent security acceptance remain external; Gate 8 and all ten gates remain open.

---

## 1.0.0-beta.2 private staging handoff — 2026-12-03

Branch `codex/private-staging-beta2-20261204` advances the current package metadata and required operator documents to beta.2 while leaving the preserved beta.1 draft and exporter untouched. Merge only after the private-release contract and repository acceptance workflows pass on the PR and exact main. Then dispatch `private-staging-release.yml` as the repository owner with that exact main SHA. Success requires an unpublished prerelease draft with 16 uploaded assets, byte-for-byte fetch-back, checksum and detached-signature verification, plus three private finite-retention Actions artifacts for the full ZIP, upgrade ZIP and public verification files. Record the run, release and artifact IDs. Do not publish or deploy; all ten gates remain open until real external acceptance exists.

---

## Privileged password rotation handoff — 2026-12-03

Branch `codex/admin-password-rotation-20261203` generalizes the existing row-locked moderator self-rotation service to every active `admin.access` account. `/admin/security` requires current password, matching new-password confirmation, CSRF and the existing security limiter, then revokes the initiating session. Password-only login, MFA password stage/completion and ordinary privileged requests now bind/check `staff_session_epoch`, invalidating an idle copied browser after the atomic hash/epoch/audit update. Validate focused PHP/Python syntax, direct MySQL/MariaDB old/new hash and audit persistence, installed two-browser HTTP rotation and exact-head Linux Actions before merge. Forgotten-password recovery, owner-approved real-host exercise and independent security review remain external; Gate 8 and all ten gates remain open.

---

## Fail-closed Pro storage profile retirement handoff — 2026-12-03

Branch `codex/pro-storage-profile-retirement-20261203` adds typed-confirmation profile retirement to `/admin/pro-media-storage`. `ProMediaProfileLock` serializes atomic profile publication against trusted video-binding registration; retirement authenticates every retained binding and refuses referenced, malformed, unsafe or changing inventories. It removes only the private local profile record and credentials, never provider objects. Validate focused storage tests, installed Pro/MySQL browser persistence/removal/redaction, release inventory and exact-head Linux Actions before merge. Media migration, provider-side key revocation/retention, real provider/VPS acceptance and independent review remain external; Gate 6 and all ten gates remain open.

---

## Authenticated Pro object-storage diagnostic handoff — 2026-12-03

Branch `codex/next-commercial-blocker-20261203` adds `ProMediaStorage::probe()` and a manager-stepped, CSRF-protected, rate-limited `/admin/pro-media-storage` action. It runs the existing production S3-compatible Signature V4 adapter for a one-byte private range read and returns only bounded negative readiness flags; object keys, bytes, credentials and signed headers are not rendered. Validate focused storage/UI tests, installed Pro/MySQL HTTP persistence and redaction, the release inventory and exact-head Linux Actions before merge. This is diagnostic implementation, not external acceptance: an owner-selected content-permitted provider, endpoint/region/bucket, restricted credentials, known nonempty private staging object, approved host/network and independent provider/load/recovery evidence remain required. Gate 6 and all ten gates remain open.

---

## Pro worker email alert handoff — 2026-12-03

Branch `codex/pro-worker-email-alerts-20261203` adds `CreatorVideoWorkerAlert`, explicit `config/email.php` worker-alert opt-in, warning/recovery messages through the installed transport, MySQL advisory-lock deduplication and persisted `ac_settings` state. The real one-job processor checks retained warnings before a retry and checks again after success/failure; email errors are journaled generically and never change processing outcome. `scripts/check-creator-video-worker-alert.php` provides protected status/dispatch, and `/admin/pro-video-worker` HTML/JSON shows no recipient, SMTP endpoint or credential. Validate focused local PHP/Python syntax, disposable installed Pro/MySQL/HTTP real-SMTP warning/suppression/persistence/recovery, complete release inventory and exact-head Linux Actions before merge. Real provider/DNS/bounce/inbox and VPS failure/restart/load acceptance remain external; Gate 6 and all ten gates remain open.

---

## Signed CSS theme preview handoff — 2026-12-03

Branch `codex/signed-theme-preview-20261203` adds manager-only GET routes `/admin/theme-preview` and `/admin/theme-preview.css`. A disabled or enabled installed theme is previewable only after fresh trusted-signature/all-file verification, exact registry publisher/version matching and current edition/capability/dependency checks. The preview renders the current published home copy when the additive page schema is present and otherwise uses a bounded built-in sample, so a valid upgraded base installation is not blocked before optional page migrations. It shows an explicit private/non-active banner and never calls package state mutation. `Layout` now includes signed theme CSS only for public-site rendering, preventing theme CSS from restyling administrator/member control surfaces. Validate PHP lint/UI/package lifecycle, disposable MySQL/MariaDB authenticated HTTP tamper/nonmutation checks, distribution inventory and exact-head rendered/browser suites. No real cPanel/VPS or independent visual/accessibility/security evidence is claimed; all ten gates remain open.

---

## Drained systemd unit update handoff — 2026-12-03

Branch `codex/pro-video-systemd-update-20261203` adds `--mode=update` to the packaged deployment command. It refuses missing/linked/unrecognized units or wrong root ownership/mode; requires the timer disabled/inactive, service inactive and a valid requested/quiesced application drain; backs up both originals; validates/reloads exact new bytes; restores originals on any failure; retains/reports the root-only recovery directory if rollback is incomplete; and leaves timer enable/start plus application resume to explicit ordered operator steps. Validate Bash syntax, static contract, `systemd-analyze`, distribution and full Ubuntu acceptance. No real host update is claimed, and all ten gates remain open.

---

## Creator-video systemd deployment handoff — 2026-12-03

Branch `codex/pro-video-systemd-deployment-20261203` adds packaged `scripts/deploy-creator-video-systemd.sh` with root-only `plan`, first `install` and exact `verify` modes. It validates canonical paths and identifiers, systemd, fixed PHP/FFmpeg binaries, regular non-writable templates/commands, mode-0700 service-owned storage, service-user read/write boundaries, installed signed Pro license, live DB access and processing schema. Install validates rendered units, refuses existing targets, creates only the two fixed root-owned units, enables/starts the delayed timer and rolls back bounded new targets on failure. Verify compares exact bytes and checks enabled/active/load/lifecycle state. Run Bash syntax, static contract, distribution and full Ubuntu acceptance; do not claim real-host evidence. Existing-unit updates, actual VPS journal/heartbeat, alerting, crash/load drills and independent review remain open, so all ten gates stay open.

---

## Pro creator-video worker diagnostics handoff — 2026-12-03

This branch adds `CreatorVideoWorkerTelemetry` and `CreatorVideoWorkerMonitor`, integrates telemetry around the real one-job FFmpeg processor, and exposes a manager-only Pro `/admin/pro-video-worker` HTML/JSON view. Telemetry is site-key authenticated, canonical-root bound, monotonically sequenced and fail-closed on unsafe bytes; a retained `running` state becomes an interrupted failure on the next cooperating start. The diagnostics summarize recent outcome, consecutive failures, lifetime lock/drain, queued/processing/stale/failed jobs and pending scan/review attempts without identifiers or mutation controls. The systemd template gains bounded failure restart and journald output. Run focused Windows-safe telemetry/UI tests plus authoritative Ubuntu real-FFmpeg/MySQL and complete repository acceptance before merge. This is actionable Gate 6 implementation, not real VPS evidence; all ten gates remain open.

---

## 1.0.0-beta.1 private staging handoff — 2026-12-02

This branch prepares the first matching Adult Core staging beta. It changes the application version to `1.0.0-beta.1`, preserves the already-merged six-SKU generic licensing contract, and adds release/install/upgrade instructions to the authenticated package documentation set. The requested artifacts remain one universal full installation ZIP and one exact runtime-only upgrade ZIP; there is no separate Lite/Pro package.

The package must be built from a clean exact commit and privately signed outside the repository. Windows cannot satisfy the repository's POSIX custody, symlink and ZipArchive release gates, so final artifact construction and verification require the existing hosted Linux workflow or another reviewed Linux release host. No live commerce, deployment or public publication is authorized, and all ten commercial gates remain open.

The first owner-dispatched exact-main attempt, Actions run `46943284154`, created the unpublished draft `v1.0.0-beta.1-private-staging-845356dcba96`. Its full and upgrade archives, detached manifests, signatures, release-set evidence, documentation and checksum inventory all uploaded; all 16 downloaded bytes matched their source files, every aggregate checksum passed, and the complete signed set reverified. The run nevertheless remains **failed** because its final metadata check tried to rediscover the draft through the release-list endpoint, which returned no draft ID. The correction carries the numeric release ID directly from the successful create response, verifies that exact resource and its 16 uploaded assets, and uses a successor commit-qualified draft instead of replacing or reusing the failed draft.

The corrected owner-dispatched run `46947259086` succeeded at source commit `0ec191a5e000bf64c9d8f61022ecfc16412d834b` and preserved the verified 16-asset set in unpublished draft release `466750827`. The `Export preserved 1.0.0-beta.1 release` workflow retrieves that exact draft by numeric release and asset IDs, rechecks names, sizes, aggregate checksums and detached signatures, and uploads the unchanged files as three retained Actions artifacts. Initial export run `47218631193` proved that GitHub denies unpublished-draft reads to an ephemeral workflow token scoped `contents: read`; it failed before download and produced no artifacts. Run `47220070137` reached the draft metadata with the corrected scope but exposed a shell-quote syntax defect before the first asset download; it also produced no artifacts. The download logic now lives in a separately syntax-checked helper, and metadata comparison uses `printf` rather than nested ANSI-C quoting. GitHub requires `contents: write` for draft retrieval, but the workflow issues only GET requests, disables persisted checkout credentials, remains owner-dispatched and has no access to the private signing key or any release-mutation step. It does not rebuild, resign, deploy or publish the release. Record each successful export's run and artifact IDs in the external handoff because Actions retention is finite. This preservation activity closes no commercial gate; the matrix remains 0/10.

Successful export run `47221668985` on merged-main commit `289dbb705b87e0992e834e3ce5cac8d7fdc36f00` reverified every aggregate checksum and the signed release set before uploading: full ZIP artifact `15781352802`, upgrade ZIP artifact `15782118384`, and verification-files artifact `15780703254`. GitHub reports all three expiring at `2027-03-03T22:51:15Z`. A post-download check of the extracted Actions artifacts reproduced full ZIP SHA-256 `b611f62af3bf2472ba9046e1018d6f399fe062f4c09ad9144c229fb173bf2ec7` and upgrade ZIP SHA-256 `0dd01995977b892a4892a7e062e86657d269c61e37d5d16325b93d94438c70cd`, and all 15 entries in `adult-core-1.0.0-beta.1-SHA256SUMS.txt` passed. These are transport records for the existing unpublished beta, not new builds or commercial acceptance evidence; all ten gates remain open.

---

## Authenticated commercial candidate handoff — 2026-12-02

`CommercialCandidateIdentity` now verifies the signed top-level release set and
deterministically emits the exact ordered candidate JSON; reviewers no longer
depend on manually transcribed hashes. `CommercialReleaseCandidate` and
`verify-commercial-release-candidate.php` form the final fail-closed path: they
reauthenticate source/install and upgrade artifact quartets, require a
publisher-signed zero-open technically ready matrix, derive the candidate
internally, and verify all ten private policy-pinned receipt trees. The report
always leaves owner, publication and production authorization false.

The Linux commercial fixture now builds and signs real repository source and
upgrade ZIPs, derives the identity through both class and CLI, binds all ten
adversarial receipt trees to those bytes, accepts the complete combined path,
and rejects altered matrix bytes and a validly signed ten-open matrix. The new
classes and commands are required source-distribution entries. This is test
evidence for linkage and refusal behavior only; no external evidence exists,
so the canonical matrix remains 0/10 accepted and 10 open.

Implementation branch `codex/authenticated-commercial-candidate` is tracked in
PR #232; #231 was superseded after GitHub created no check suite for repeated
pull-request events. Local Windows evidence covers PHP syntax, actionlint,
document/source diff checks
and the fail-closed release matrix. POSIX custody, ZipArchive packaging,
OpenSSL signatures and the integrated generated-artifact fixture require the
authoritative GitHub Linux workflow before merge.

---

## Ten-gate exact-candidate acceptance handoff — 2026-12-02

Branch `codex/commercial-acceptance-set` adds `CommercialAcceptance`, the
offline `verify-commercial-acceptance.php` command and a private evidence
format covering all ten gates. One separately pinned policy authority binds ten
distinct role-specific reviewer keys to the exact candidate JSON hash. Every
reviewer signs the complete ordered criterion set and evidence-file digests;
the verifier requires fresh structured pass claims, independent witnessing,
non-synthetic evidence, bounded external-artifact hashes, POSIX-private exact
inventories and stable single-link reads. Policy, publisher and reviewer keys
cannot coincide, and Gate 10 is distinct from every earlier reviewer.

A valid set reports candidate readiness for explicit owner review while always
reporting owner authorization, publication authorization and production
readiness false. Linux CI fixtures are adversarial verifier tests, not real
commercial evidence. No genuine set was created and the formal matrix remains
0/10 accepted, 10 open. The class, command and documentation are required in
the source distribution and top-level signed documentation inventory.
The first exact-SHA push workflow passed completely, while the duplicate PR
workflow twice stopped advancing inside the pre-existing unbounded synthetic
FFmpeg fixture generator. That setup process now has a 30-second deadline and
forced direct-child termination; the workflow also bounds conditional FFmpeg
package setup and the complete test process so runner failures become terminal
evidence even if PHP child reaping cannot complete. The workflow pins Ubuntu
24.04 rather than following the moving `ubuntu-latest` alias; the observed
Ubuntu 26.04 image lacked FFmpeg and one 68 MB fallback download exceeded the
initial short package deadline.
Feature branches now run the PHP matrix through `pull_request` only; `push` is
restricted to `main`, retaining exact-merged-main evidence without duplicating
the same feature SHA and package installation concurrently.

PR #229 merged at `ae810590fc0118ee862835ac3ee0dc8261cecde8` after its
exact-head PHP workflow passed. The separate exact-main rendered-site workflow
also passed, including Chromium and Firefox HLS playback. Exact-main PHP run
46915186536 passed MariaDB and every step through the new ten-gate verifier,
then its Ubuntu mirror downloaded only part of the 55.6 MB FFmpeg dependency
set before the 600-second install bound. The follow-up CI branch centralizes
the package setup, prefers Ubuntu's primary HTTPS archive over the observed
slow Azure-local endpoint, retains Azure and security fallbacks, and bounds
both update and install. Static FFmpeg 8.1 and 6.0.1 candidates downloaded
quickly but were correctly rejected because the real Firefox fixture refused
their generated HLS while Chromium accepted it; the workflow therefore keeps
the runner-native Ubuntu codec build whose browser behavior is actually under
acceptance. This is CI dependency reliability, not external acceptance
evidence; the matrix remains 0/10.

---

## Crash-resumable candidate-finalization handoff — 2026-12-02

Branch `codex/crash-resumable-candidate-finalization` adds baseline-stage-only
finalization after exact candidate source and every signed DB forward verifier
are reauthenticated. It durably records intent, atomically publishes a private
lease-MACed completion receipt, removes the source journal, records that release,
then removes the migration journal. Maintenance and the lease remain. Marker-first
maintenance exit can resume from the completion receipt if the process dies
between marker and receipt removal. The real MySQL/MariaDB fixture covers all
three boundaries and simulated marker loss. External source/DB/Pro/filesystem
quiescence, power-loss behavior, real-host cutover and independent acceptance
remain false; Gate 9 and all ten commercial gates remain open.

---

## Coordinated migration-bearing source activation handoff — 2026-12-02

Branch `codex/coordinated-migration-source-activation` extends `MigrationActivationJournal` with an authenticated source phase. It must run from the independently verified previous stage and accepts source advancement only from exact `all_forward_verified`. Each invocation reauthenticates both archives/stages and journals, the database identity and applied migration prefix, holds maintenance plus the local request/DB locks, applies or reverses one plan-v3 operation, and verifies the next exact prefix. VERSION remains last.

The candidate endpoint is explicitly “activated under maintenance,” not serving-authorized. Both journals remain, all external quiescence fields remain false, and database rollback is refused until source returns exactly to baseline. The real MySQL/MariaDB fixture covers the complete database-forward → source-forward → source-inverse → database-rollback sequence and rejects the mutable installed/repository coordinator. Windows can lint but lacks the required OpenSSL/ZIP/PDO extensions; exact-head Linux/MySQL/MariaDB CI is authoritative. Gate 9 and all ten gates remain open for power-loss, independent writer/worker/source shutdown, real-host drills, maintenance exit and certification.

---

## Signed complete release-set handoff — 2026-12-02

Branch `codex/signed-release-set-manifest` adds `ReleaseSetManifest`, `scripts/sign-release-set.php` and `scripts/verify-signed-release-set.php`. The deterministic top-level record binds the source/install and runtime-upgrade ZIPs, checksum sidecars, type-specific signed manifests and signatures; the authenticated clean source commit and publisher-key fingerprint; required documentation hashes; and the exact raw `ReleaseMilestones::report()` JSON. Verification authenticates the top-level RSA/SHA-256 signature, then recomputes the record from all supplied evidence.

Matrix validation requires exactly ten ordered, substantive workstream rows and consistent open/readiness totals. The record may expose candidate eligibility only for zero open gates with production readiness true, and it always records owner/publication authorization false. Distribution coverage exercises deterministic repeat signing, altered raw matrix bytes, false readiness, changed manifest and forged signature. Operator commands are in `docs/RELEASE_DISTRIBUTION.md`. This is not gate closure: the current report remains 10 open and production false.

---

## Clean source-commit binding handoff — 2026-12-02

Branch `codex/release-source-commit-binding` makes the real source builder run `git rev-parse --verify HEAD` and require an empty porcelain status including untracked files before any private build directory is created. It writes that exact lowercase commit plus newline as deterministic `SOURCE_COMMIT`, requires it in builder inventory and rechecks it through `SourceArchive`. The signed source manifest exposes the same commit; `verifiedInventory()` requires exact top-level/archive agreement. `verify-release-set.php` now refuses legacy no-commit archives and reports the authenticated commit.

Synthetic historical archive fixtures remain compatible because `SOURCE_COMMIT` is optional at the generic source-verifier layer. Focused tests cover valid binding, malformed marker, an authentically re-signed mismatch, real builder HEAD equality, dirty/untracked refusal and release-set receipt propagation. This does not authenticate the Git host/reviewer, create a top-level candidate authorization manifest or close a gate.

---

## Reproducible archive handoff — 2026-12-02

Branch `codex/reproducible-release-archives` removes archive metadata nondeterminism from both release builders. `build-release.php` first collects and lexically sorts the complete allowlisted inventory; both builders set every entry to stored bytes, mode 0644 and the ZIP floor timestamp before closure and independent inventory verification. The source distribution test rebuilds after changing `README.md`'s filesystem mtime and requires the same ZIP SHA-256; the upgrade suite builds twice from the same authenticated source and requires byte identity. The source mtime is restored in a `finally` block.

This proves deterministic construction in independent processes on the supported Linux CI toolchain. It does not yet provide independent-host rebuild custody, bind artifacts to an authorized commit, sign a top-level release-set manifest, prove live update/rollback or close a commercial gate.

---

## Authenticated upgrade artifact handoff — 2026-12-02

Branch `codex/release-upgrade-distribution` adds `UpgradeArchive` and offline build/sign/verify commands for a second runtime-only distribution artifact. `build-upgrade-release.php` first authenticates the universal source ZIP, copies only the signed runtime allowlist into a new private build, verifies exact subset equality, reauthenticates the source and publishes a checksum/ZIP pair without overwrite. Upgrade signatures use `adult-core-upgrade-v1`, so source and upgrade manifests cannot be confused. `verify-release-set.php` binds both signed artifacts and checksums and deliberately reports production/owner authorization false. `tests/upgrade_distribution_tests.php` covers the real builder/signers, exact subset, exclusions, overwrite, checksum/signature forgery and type confusion in Linux CI.

The full source ZIP now requires `docs/RELEASE_DISTRIBUTION.md` and the candidate documentation set. No offline private key or built artifact is committed. Windows PHP can lint the code but the builders deliberately require POSIX absolute paths, owner-only modes and hard-link publication; exact-head GitHub Linux CI is required before merge. This does not implement live activation, prove rollback, authorize version 1.0 or close a gate.

---

## 2026-12-02 — Killed-parent migration-worker recovery

`MigrationActivationJournal` now publishes a fixed private, fsynced and exact-readback `storage/.source-migration-worker-request` bound to the exact current journal SHA and lease-token MAC. The journaled child independently owns `adult_core_journaled_migration_worker_v1` on its own MySQL connection, so killing the parent cannot make a still-running worker look quiescent. A replacement parent refuses while that mutex is active; after child exit it authenticates and durably removes only the exact orphan request before any signed verifier runs. The marker also blocks application HTTP, Pro job receipts, source-maintenance exit, lease release and overlapping console recovery.

New `begin-forward`/`begin-rollback` actions persist intent without launching candidate code. Intent recovery retries only if the opposite verifier proves the clean starting condition; committed-unverified methods are never rerun, and neither-verifier results remain fail-closed. The real signed MySQL/MariaDB fixture performs separate-process continuation and kills CLI parents while children pause after forward and inverse SQL commits, requiring active-worker refusal, authenticated orphan cleanup, fresh applied/restored verification and exact baseline ledger/table restoration. Run exact-head Linux/MySQL/MariaDB CI before treating this branch as evidence. This does not prove storage power-loss safety, separate UID/network confinement, independent source/DB/Pro-worker quiescence, coordinated source activation, real-host rollback or external acceptance. Gate 9 and all ten gates remain open.

---

## 2026-12-02 — Partial-DDL quarantine and reviewed-repair boundary

Migration recovery now persists `forward_ambiguous_partial_ddl` or `rollback_ambiguous_partial_ddl` when fresh signed forward and rollback verifiers both refuse. No forward, rollback or abort method accepts either quarantine state. `reclassify-ambiguity` runs both signed verifiers and no mutation method, retaining quarantine if neither succeeds and refusing contradictory dual success. Disposable MySQL/MariaDB creates a real partial table state, proves no automatic retry, models external baseline repair and requires verifier-only restoration before journal cancellation.

`docs/PARTIAL_DDL_RECOVERY.md` is the shipped operator procedure: preserve markers/evidence, independently stop every writer, capture provider/database artifacts, rehearse exact repair on an isolated restore, obtain release-owner plus independent database-reviewer approval, then reclassify only after external repair. Repository tests cannot prove those people, controls or a production drill existed. Gate 9 and all ten commercial gates remain open.

---

## 2026-12-02 — Durable signed migration intent journal

`MigrationActivationJournal` and `scripts/source-migration-journal.php` now create, reauthenticate and advance a migration-bearing database receipt only while the exact signed source journal, owned lease/maintenance marker, signed protocol and cooperating provisioning lock agree. Each forward or rollback method is preceded by a token-MACed, atomically replaced and fsynced intent state, followed by a committed-unverified state and a separately launched fresh verification worker. The complete signed candidate stage is sealed read-only, and every child request is bound to the exact journal hash and lease token without loading candidate dependencies into the parent. Real MySQL/MariaDB coverage executes forward and rollback against the signed fixture, reauthenticates the durable applied prefix and accepts cancellation only after exact baseline ledger/table restoration. Any marker object still blocks application HTTP, Pro receipt admission, maintenance exit, lease release and overlapping recovery.

Preparation still loads no candidate class and authorizes no SQL. Only the explicit advancement actions may load the signed candidate in an isolated worker after durable intent, and ledger absence is never treated as proof of no partial DDL. Recovery before a rollback worker starts, independent writer/worker quiescence, power-loss behavior, migration-bearing source activation, real-host drills and owner authorization remain open. See `docs/MIGRATION_ACTIVATION_JOURNAL.md`; Gate 9 and all ten commercial gates remain open.

---

## Gate 6 purchased MP4 production-route handoff — 2026-12-01

Branch `codex/gate6-purchased-mp4-route-20261201` registers the strict `/downloads/{asset}/video.mp4` controller in the real front controller while preserving an empty no-store 404 by default. `PurchaseDeliveryPolicy` accepts only an exact owner-private record selecting one provider namespace; that provider is propagated through entitlements, member-library discovery, gallery authorization and both checks around every verified bounded range. Authorized purchase galleries render only local prepare/cancel/save controls and scripts. The installed Gate 8 Pro fixture now activates the copied site through the same private record, exercises pending/paid/refund/retry/chargeback gallery and exact HTTP range behavior, then removes the record and proves the route/admin billing view close again. The release ZIP requires the policy, controller, range parser, controls/scripts and disabled example while excluding the real activation file.

Local Windows evidence: every PHP file passed syntax lint; the Gate 8 Python fixture compiled; both MP4 JavaScript files passed syntax; focused activation-policy, MP4 assembly/control, advanced, billing-schema, site/member, UI and release-matrix checks passed. The local activation-policy run verified missing-record denial and explicitly deferred POSIX mode/link cases to Linux. This bare Windows PHP has no loaded `openssl`, `zip` or `pdo_mysql` extensions and cannot create the suite's symlinks or represent owner-only directory modes, so aggregate/package/release-security/Pro-storage and disposable SQL/browser results are not claimed locally. Exact-head GitHub Linux/MySQL/MariaDB/Chromium CI must pass before merge. Do not promote any gate: no approved processor adapter or real financial/host/load/Safari/independent evidence exists, so 10/10 remain open.

---

## Gate 10 incident-response runbook handoff — 2026-12-01

Branch `codex/gate10-incident-runbook-20261201` adds `docs/INCIDENT_RESPONSE.md` to the required unified release inventory. The runbook covers severity declaration, trusted out-of-band command, hosting-edge containment, evidence custody/digests, Pro supervisor stop plus application drain, private-media/consent/payment/source/worker/ransomware paths, clean-host recovery, independent reopen criteria, notifications and witnessed exercise records. `ReleaseMilestones` now distinguishes the shipped procedure from missing site-specific contacts, real Lite/Pro drills and independent audits; Gate 10 remains blocked and the checker still returns ten open gates. The same branch bounds browser-process and fixture-server cleanup in `tests/private_hls_browser_acceptance.mjs` after an exact-main rendered run exposed an unbounded teardown wait. Validate lint, release matrix, source inventory/diff, and exact-head Linux/MySQL/MariaDB/browser CI. Windows lacks ext-zip and cannot execute the distribution suite locally.

---

## Gate 7 authenticated guest probe handoff — 2026-12-01

PR #125 adds `ProGuestCapabilityProbe` and `scripts/probe-pro-guest.php` on top of the existing authenticated WebAssembly worker/socket protocol. The CLI requires an absolute installed root, READY state, current signed Pro license and the separate 64-hex protocol key on standard input. It holds the source HTTP lifetime guard and sends two fresh fixed challenges with opposite expected results. The redacted report may set only `authenticated_runtime_verified`; OS isolation, production capability advertisement and production readiness remain false. Synthetic real-socket tests cover success plus missing/unsafe socket refusal. Gate 7 remains open for independently verified VPS confinement, runtime provenance, capability activation policy and trust review.

---

## Gate 1 annual software-license handoff — 2026-12-01

Merged PR #197 adds `SOFTWARE-ADULT-CORE-LITE-YEAR` and `SOFTWARE-ADULT-CORE-PRO-YEAR` to the existing explicit product map while preserving the four prior products and one universal installer. Exhaustive discovery grows from four to six requests; the staging probe uses seven non-retried controls and the offline reviewer requires six fresh v3 reports. Same-edition replacement covers month→year→once→month, and the Pro upgrade accepts an annual key without changing content or install identity. Cajun Web Pro already has generic year-term software enrollment/renewal mechanics; remaining future-product policy, variant/shared-release and atomic plan-switch work belongs there. Gate 1 remains open. Windows cannot execute the repository's Unix permission/symlink fixtures, so full Linux/MySQL/MariaDB hosted acceptance remains required.
---

## Gate 4 installed billing lifecycle handoff — 2026-12-01

Branch `feat/gate4-installed-billing-schema` adds m35 after the current m34 contract. Normal Admin Setup now provisions the existing provider-neutral verified-event, payment-identity, purchase, subscription, cancellation-request and cancellation-dispatch ledgers; site health, signed DB contract revision 14, package inventory, authenticated setup and disposable recovery fixtures require the marker. Installation is default-off and introduces no processor, route, credential, checkout, price, membership or entitlement. Gate 4/all ten gates remain open for an approved adult-content-compatible processor, reviewed adapter, real financial/host exercises, operations and independent acceptance.

Local evidence must include `tests/billing_schema_tests.php` plus affected source-contract suites. This Windows PHP build lacks ext-zip and cannot run the symlink-dependent aggregate suite; disposable MySQL/MariaDB, authenticated HTTP, package/signature and encrypted restore evidence must pass in GitHub CI before merge.

---

## Gate 3 exact-media performer consent scope handoff — 2026-12-01

Branch `feat/gate3-performer-consent-scope` adds m34 after the original verification ledger and current m33 contract. New `performer_consent / verified` claims require the exact owning `content_id` and canonical current retained-media identity digest; revocation remains content-bound without requiring a stale digest. Migration does not bless legacy generic consent: it resets consent/human review and quarantines affected published content/media. Registry replay comparison retains scope atomically. Performer approval, publication, restoration and Entitlements all fail closed on absent/stale scope. Signed DB contract revision 13, setup/health, package inventory, focused tests and disposable fixtures are updated. Gate 3/all ten gates remain open for a contracted independently reviewed provider/official adapter, approved jurisdictional consent/withdrawal/retention policy, verified identity/age flows, real hosts and independent acceptance.

Local evidence: `tests/verification_tests.php`, `tests/performer_consent_scope_tests.php` and related source-contract suites pass. The Windows host cannot run the symlink-dependent aggregate suite and lacks ext-zip; disposable MySQL/MariaDB, HTTP/video and package/signature evidence must pass in GitHub CI before merge.

---

## Gate 5 creator takedown notice/appeal handoff — 2026-12-01

Branch `feat/gate5-creator-notice-appeal` adds m33 notices/appeals after m32. Every retained/rejected creator takedown disposition atomically writes one bounded creator-visible notice; migration backfill uses generic outcome text rather than private historical notes. The owning active creator may submit one appeal. Moderators may uphold; only owner/admin may grant separate renewed review for retained `quarantined / pending` content. That outcome changes no case/content/media/performer/entitlement/delivery state, while rejected content remains ineligible and final restoration retains all independent checks. Setup, health, signed DB contract revision 12, source inventory, focused tests, disposable SQL/browser lifecycle and encrypted recovery are updated. Gate 5/all ten gates remain open pending approved jurisdictional policy, providers, hosts and independent acceptance.

Local evidence: focused non-database creator/media/video suites pass except package/signature suites unavailable on this Windows PHP build because ext-zip is absent. `tests/run.php` remains blocked locally by Windows symlink privilege. Disposable MySQL/MariaDB, authenticated HTTP and encrypted restore evidence must pass in GitHub CI before merge.

---

## Gate 5 creator gallery presentation handoff — 2026-12-01

Branch `feat/gate5-gallery-presentation` adds m32 append-only gallery revisions and items. Active owner/admin may save a complete exact-media-set order, one cover and required accessible descriptions only for a submitted creator plan whose content is a private pending draft or quarantined pending prior publication and has no open/retained takedown. Publication/restoration recheck the latest revision against the locked media set; member detail repeats the comparison and renders escaped metadata in retained order. Setup, health, signed DB contract revision 11, package inventory, focused tests, disposable MySQL/MariaDB lifecycle and encrypted recovery parity are updated. Gate 5/all ten gates remain open for providers, legal policy, hosts and independent acceptance.

Local evidence: all 24 changed PHP files lint, and 23 related non-database boundary suites—including the new focused suite—pass. The Windows host cannot create the symlink fixtures required by `tests/run.php`, and its PHP build lacks OpenSSL/ext-zip; disposable MySQL/MariaDB, package and full workflow evidence must therefore come from GitHub CI before merge.

---

## Gate 5/6 creator-video quarantine restoration handoff — 2026-12-01

PR #198 (`feat/creator-video-quarantine-restoration`) extends prior-publication restoration to registered HLS without merging the safety decisions. Quarantine immediately moves video media to pending and closes approved binding reads. A protected owner/admin queue then reauthenticates the pending binding, fresh clean exact-manifest receipt and every retained output, refuses open/retained creator takedowns and open reports, and approves only the media while its parent stays quarantined. The final restoration action independently reauthenticates that approved video and locks/rechecks the identical registration, terminal job, scan, roster, report/takedown, tier, title, visibility and creator-plan state before `content_restored`. Focused checks pass locally; the real MySQL/FFmpeg scenario now covers publication, quarantine, retained-takedown refusal, renewed review and restoration in CI. All ten gates remain open pending external providers, real VPS/load and cross-browser evidence, legal/security review and commercial owner acceptance.

---

## Gate 5/6 controlled creator-video publication handoff — 2026-12-01

Branch `feat/creator-video-controlled-publication` extends first publication for approved registered HLS media. The protected preflight reauthenticates the approved binding and every exact retained output; the final SQL transaction rechecks the identical media set, m30 registration, terminal job, fresh scan, performer roster, reports, takedowns, tier and submitted creator plan. Real MySQL/FFmpeg coverage publishes the synthetic bound video only after all distinct decisions. The later quarantine gap is addressed by the newer separate restoration increment above. All ten gates remain open pending real provider/VPS and full acceptance evidence.

---

## Gate 5/6 registered creator-video media moderation handoff — 2026-12-01

Branch `feat/creator-video-media-moderation` adds a separate protected human moderation decision after m30 registration. Approval requires current clean scan evidence, complete exact-output verification, unchanged submitted/private state, no open safety report/takedown and an authenticated pending binding. A post-commit binding authentication failure automatically reverts the media to pending. Approval never changes parent content from draft/private/pending, publishes, grants entitlement or selects gallery visibility. Focused and real MySQL/FFmpeg coverage are updated; next is final mixed image/video publication and quarantine restoration policy. All ten gates remain open.

---

## Gate 5/6 pending creator-video registration handoff — 2026-12-01

Branch `feat/creator-video-delivery-registration` adds m30 registration evidence. Only a current fresh-clean m29 result with separate owner approval and unchanged private submitted-draft state can create one pending HLS media row and authenticated local binding. Registration is CLI-only, idempotent and crash-recoverable; approved delivery readers remain closed. It never approves media/content, grants entitlement or publishes. Signed DB contract revision 9, setup/health, source ZIP inventory, focused boundaries and real MySQL/FFmpeg coverage are updated. Next: explicit video moderation/gallery selection and publication without conflating technical registration with approval. All ten gates remain open.

---

## Gate 5/6 creator video scan/review handoff — 2026-12-01

Branch `feat/creator-video-scan-review` adds m29 scan receipts, exact-output re-verification, a disabled-by-default HTTPS/HMAC callback and a separate owner/admin terminal result. Clean or infected scan moves only to `pending_review` (infected cannot be approved), error stays pending scan, and approval requires a fresh exact-manifest clean receipt plus current private submitted-plan state. The terminal result still creates no `ac_media`, binding, entitlement or publication. Signed DB contract revision 8, setup/health, release inventory, focused and real MySQL/FFmpeg coverage are updated. Next: convert only approved results into pending private delivery media with an authenticated binding, without making registration a publication decision. All ten gates remain open.

---

## Gate 5/6 creator video processing-result handoff — 2026-12-01

Branch `feat/creator-video-processing-results` adds m28 `ac_creator_video_job_attempts` and `CreatorVideoProcessor`. The CLI claims one m27 job, retains the Pro worker guard and a private per-job lock, runs real bounded MP4 normalization, thumbnail and HLS generation, then rechecks current input authorization, exact output hashes and every signed HLS object. A canonical site-HMAC manifest is retained as `pending_scan`; the m27 job stays `processing` and no `ac_media` row or delivery/publication state is created. Explicit owner stale recovery requires an idle local lock and a claim older than 30 minutes; partial outputs remain private evidence. Signed DB contract revision 7, setup/health, source inventory, focused tests, real MySQL/FFmpeg CI and encrypted restore coverage are updated. Next: exact video scanner receipts and separate owner review leading to a terminal result, without letting scanner or worker infrastructure publish. All ten gates remain open.

---

## Gate 5/6 private creator video job-claim handoff — 2026-12-01

Merged m27 `ac_creator_video_jobs` and `CreatorVideoJobQueue` provide owner/admin queueing and CLI claims that recheck the submitted creator bridge, private pending content, Pro edition and exact m26 bytes. Claims return a one-time random token while persisting only its digest; token-bound failure and owner-revalidated requeue are capped at three attempts. m28 now stages exact derived outputs as `pending_scan`, but m27 still has no terminal success or `ac_media` creation. All ten gates remain open.

---

## Gate 5/6 private creator video intake handoff — 2026-12-01

Branch work adds m26 `ac_creator_video_inputs`, `PrivateVideoIntakeStorage` and `CreatorVideoIntake`. Pro creators can stage at most five retained MP4 inputs per plan; Lite displays **Pro Version Only**. Intake writes an exclusive owner-only stable copy and exact SHA-256, never `ac_media`. Creator withdrawal and staff rejection retain evidence. Only owner/admin may authorize later processing, after submitted-plan recheck. Setup/site health, signed DB contract revision 5, source ZIP inventory, focused tests, disposable MySQL transitions and encrypted restore are updated. Local Windows PHP lacks ext-zip/MySQL, so signature/distribution and SQL/restore acceptance require CI. Next: implement a claim/receipt worker handoff and derived-asset lifecycle without weakening the existing Pro worker and publication boundaries. No gate closes; all ten remain open.

---

## Quarantined publication restoration and renewed review — 2026-12-01

Branch `feat/quarantined-content-restoration` adds a separate owner/admin-only path for previously published `members`/`paid` content in `quarantined / pending`. Pending images require a current exact-byte clean scan and new `quarantined_image_approved` audit; changed performer evidence requires both independent assertions and `quarantined_performer_approved`. `restoreQuarantinedContent()` locks creator ownership/takedown state before content, refuses open or retained creator cases, open reports, changed title/visibility, inactive/mismatched tiers, unsubmitted creator plans, incomplete rosters, stale/tampered scans and moderator actors, then atomically appends `content_restored`. Private/rejected content stays ineligible. Focused source checks and disposable MySQL/MariaDB integration cover scanner-error and performer-revocation restoration cycles; GitHub CI is required before merging. Gate 5 and all ten gates remain open because external provider/scanner, legal, real-host and independent acceptance are still absent.

---

## Signed scan-bound first publication — 2026-12-01

Branch `feat/scanned-controlled-publication` adds m25 and advances the signed database contract to revision 4. `/webhooks/media-scan` is absent by default and requires a private enabled provider config, verified HTTPS, a fresh canonical HMAC envelope and an exact hash match to the locked private file. `MediaScanRegistry` retains immutable decisions, refuses stale/conflicting events, never auto-approves, expires clean evidence after seven days, and quarantines on new published-content decisions. `content.publish` belongs only to owner/admin, with the live actor role locked inside approval/publication transactions. Separate image and performer approvals plus `publishDraft()` enforce first-publication prerequisites in one transaction; creator plan withdrawal closes mapped delivery before editing reopens, and quarantined/rejected content cannot use this path. Tests cover signing, permissions, source/package contracts, real MySQL/MariaDB state, tampering, publication, withdrawal and infected-result revocation. Gate 5 and all ten gates remain open because no contracted scanner/provider/host/legal acceptance has been supplied.

---

## Creator whole-content takedown case lifecycle — 2026-12-01

Branch `feat/creator-takedown-cases` adds repeatable m24 `ac_creator_takedown_cases`, append-only signed database contract revision 3, and `CreatorTakedownCases`. An active confirmed local creator may open one case for the content mapped to an owned revision-matched plan; the transaction retains the private reason, immediately changes content to `quarantined / pending`, and appends `creator_takedown_requested`. The protected moderator queue can only retain quarantine or reject the content and all media, recording the resolver, note and audit. No transition restores, publishes or physically deletes. Setup, Site Health, unified ZIP inventory, cleanup order, focused checks, disposable MySQL/MariaDB and authenticated HTTP acceptance are updated. This is internal restrictive case handling, not complete legal erasure/retention, notice/appeal, external SLA or release acceptance. Gate 5 and all ten commercial gates remain open.

---

## Private still-image normalization — 2026-12-01

Branch `feat/private-image-normalization` adds `ImageNormalizer` and removes original-upload pass-through from creator and administrator moderation intake. Full GD JPEG/PNG/WebP decode/encode support is mandatory for these forms; output is capped at 8 MiB / 12 megapixels, owner-only, flushed, and revalidated for MIME, dimensions and metadata-free structure before the pending DB row is inserted. Focused CI uses metadata-bearing real images and confirms the private output omits their secret payload. This does not provide antivirus, provider evidence, approval/publication or Gate 5 closure.

---

## Creator pending-image withdrawal — 2026-12-01

`CreatorMediaIntake` now exposes a bounded member-owned pending inventory and transactional withdrawal. `/members/creator` renders a withdrawal form per pending image with CSRF, draft/media IDs and exact plan revision. The backend locks active creator/member/email state, owned plan, mapped private content and media, then changes pending→rejected and appends `creator_image_withdrawn`. It does not delete the private blob, mutate the plan revision, approve content or publish. Real HTTP coverage checks stale/foreign/replay denial, immediate moderator-preview revocation, rejected-row retention and generic audit. Gate 5 remains open for full external verification, media processing, takedown operations, hosted acceptance and independent approval.

---

## Private creator image intake and moderation ownership — 2026-12-01

Branch `feat/creator-private-media-intake` adds m23 `ac_creator_content`, a one-to-one ownership bridge from private creator plans to existing private moderation drafts. `/members/creator` accepts real multipart JPEG/PNG/WebP only for enabled, confirmed, nonsuspended creators and an owned `private` plan at its exact revision. `PrivateMedia` retains uploads outside public storage after structural/metadata inspection; `ac_media` begins `pending`, and the creator-facing page shows counts without media URLs. Moderators use the existing protected detail/preview/reject boundaries. No code path approves or publishes creator intake. Focused tests pass locally; MySQL/MariaDB and HTTP acceptance run in CI. Gate 5 remains open for providers, malware/re-encoding, controlled publication/takedowns, real hosts and independent approval.

---

## Shared purchase/subscription payment identity and CI cleanup — development

Gate 4 now has a single `ac_payment_identities` registry so one `(provider,payment_ref)` cannot independently fund both a purchase and a subscription. Purchase intent and subscription-period registration claim the identity inside their existing transaction; verified lifecycle projection and paid entitlement reads require the exact product claim. Explicit migration backfills unambiguous existing ledgers and stops on conflicts. Tests cover rollback, collision, provider isolation, missing-claim denial and recovery. The authenticated HTTP fixture now drops the registry before the subsequent empty-database restore suite, correcting draft PR #176's MySQL failure. This is internal ledger integrity only: no approved processor, checkout, official signature adapter, real refund/chargeback settlement or production entitlement is claimed.

---

## Bounded database maintenance inventory evidence (development)

Read-only installed migration audits now limit database result sets at the query boundary (maximum plus one for overflow detection), and hash the sorted Adult Core InnoDB table names without disclosing them. Token-owned maintenance compares both migration and table-inventory fingerprints across its two scans; equal-count table substitutions no longer appear identical. Disposable MySQL/MariaDB tests cover a same-count table rename and restored inventory, and verify CLI evidence parity. The source lease parameter is marked sensitive. This is not a full schema digest, transaction drain, or database rollback; all ten release gates remain open.

---

## Fail-closed commercial release authorization (development)

`ReleaseReadiness::productionReady()` explicitly denies authorization until independent external signoff verification is implemented; an accidentally empty checklist cannot approve launch. `scripts/release-check.php` now requires CLI execution, rejects unexpected arguments, and reports an empty checklist as blocked. Regression coverage checks both CLI outputs, unsupported arguments and an isolated empty-checklist fixture. This is a release-control hardening change, not external acceptance or production authorization; all ten workstreams remain open.

---

## Cooperative backup marker entry/exit locks source HTTP and signed Pro receipt writers — 2026-11-22

New `src/Release/BackupMaintenanceAdmission.php` holds exclusive nonblocking `SourceHttpRequestLock` around ready-site backup marker creation and verified removal. It refuses if active dynamic PHP request or signed Pro receipt writer holds a shared lock; creates owner-only `storage/.backup-maintenance` marker with flush/fsync; retains damaged/replaced markers for manual recovery; does not claim Pro worker/DB writer quiescence. `scripts/backup-job.php` now calls `begin()`/`finish()`, still requires operator pause confirmations. Extended `tests/source_http_maintenance_tests.php` covers in-flight denial, Pro receipt intake while marker active, damaged marker and safe finish. ZIP release required inventory now includes the guard. Docs `docs/BACKUP_OPERATIONS.md`. All ten production workstreams remain OPEN.

---

## Source update preflight includes signed DB review — 2026-11-22

`SourceUpdatePreflight::inspect()` now invokes `SignedCandidateDbContract::compare()` on two separately verified old/new signed source ZIPs while verifying the private candidate stage. The normal CLI `scripts/preflight-source-transition.php` emits schema declaration change, appended migration IDs, schema-sensitive paths and manual SQL review flags. Valid signatures do not bypass an absent/invalid DB contract. `tests/signed_runtime_preflight_tests.php` confirms changed app PHP forces review and a separately signed old ZIP missing the contract is refused. Documentation `docs/SIGNED_RUNTIME_TRANSITION.md`. **No live database ledger checked, SQL migration executed, worker quiesced or source activated. Ten production gates still OPEN.**

---

## Shared signed Pro receipt admission / operator maintenance barrier — 2026-11-22

`JobInbox::accept()` holds the same `SourceHttpRequestLock::enter()` shared 0600 persistent flock used by ready dynamic HTTP requests for the complete signed receipt admission and replay path; `SourceUpdateMaintenance::begin/end` already require nonblocking exclusive ownership. `ProJobAdmission::status()` tests the same shared lock so operator contention reports intake closed. `tests/pro_job_maintenance_tests.php` now covers independent PHP process holding operator-exclusive lock, new/duplicate signed receipt refusal, symlink denial and retry after release; `tests/source_http_maintenance_tests.php` tests Pro receipt acceptance before/during/after a real token-owned source marker. `tests/pro_release_tests.php` cleans up the persistent private lock fixture. See `docs/PRO_JOB_MAINTENANCE.md` / `docs/SOURCE_HTTP_MAINTENANCE.md`. **Does not drain executable Pro workers, existing pending jobs, DB writers, static assets or remote nodes; production activation blocked, ten release gates OPEN.**

---

## Signed candidate DB contract, fail-closed declaration review — 2026-11-22

New `src/Database/release-schema-contract.json` ships in one Lite/Pro signed source package. `src/Release/SignedCandidateDbContract.php` requires old + candidate ZIPs with independent valid manifests/signatures trusted by pinned publisher key; checks schema family, monotonic revision, append-only migration declarations, flags changed PHP and schema code (manual DB review), and always reports migration execution/candidate compatibility/activation/production readiness false. `inspectInstalled()` uses `InstalledMigrationLedger` against real SQL edition and validates signed baseline migration IDs. CLI `scripts/review-candidate-schema.php` compares without SQL writes. Unit negative tests `tests/signed_candidate_db_contract_tests.php`; real MySQL/MariaDB `tests/mysql_install.php`. All tests use disposable signed ZIP fixtures and cleanup. See `docs/SIGNED_CANDIDATE_DB_CONTRACT.md`. Not a migration runner; **DB writer drain, Pro workers, live source cutover and rollback remain incomplete; ten release workstreams OPEN**.

---

## Read-only installed SQL migration and edition ledger audit — 2026-11-21

`src/Release/InstalledMigrationLedger.php::inspect()` and `scripts/check-installed-migrations.php` use the installed private DB config for SELECT-only inspection. They require valid signed Lite/Pro installed state, compare current DB `ac_installations` edition, require existing `Schema::verify`, verify bounded `ac_` InnoDB table inventory plus version/date entries in `ac_schema_migrations`, and return counts + canonical ledger SHA-256 without credentials/identities. Real `tests/mysql_install.php` on MySQL and MariaDB checks mismatched edition, malformed migration entry, hash stability and CLI. See `docs/INSTALLED_MIGRATION_LEDGER.md`. **This does not compare a signed candidate's future migration scripts, pause DB writers, execute migrations or certify database rollback**. All ten production release workstreams remain OPEN.

---

## Exact-site encrypted recovery evidence for future source updates — 2026-11-21

`BackupVerifier::verify($archive,$key,$expectedInstalledAppKey)` now optionally verifies a backup's signed random app key in constant time without exposing keys. `SourceBackupEvidence::inspect()` and `scripts/check-update-backup.php` read-only inspect current signed installed Lite/Pro edition, exact `VERSION`, a separate owner-only vault/archive and fully encrypted `.acfull` backup. They fail closed for wrong site/version/edition, unsafe vault, wrong key, corrupt data or pending recovery. CLI gets offline key on STDIN only. Test `tests/source_backup_evidence_tests.php` builds synthetic encrypted backups and tests mismatches, tampering and no installed writes. See `docs/SOURCE_UPDATE_BACKUP_EVIDENCE.md`. **No source activation, certified backup age, independent restore drill, DB writer coordination or production readiness.** Keep ten launch gates OPEN.

---

## Local dynamic HTTP request lifetime draining before source maintenance — 2026-11-21

`SourceHttpRequestLock::enter()` acquires a verified private shared flock before *every* dynamic `public/index.php` route, retained through PHP request lifetime; exclusive source `SourceUpdateMaintenance::{begin,end}` refuses with a nonblocking operator guard if any request is active, and begins marker creation only while exclusive ownership is held. A new dynamic request during exclusive contention returns HTTP 503 before admin/site routing. Persistent zero-byte `storage/.source-http-requests.lock` is owner-only and omitted from portable backups. `tests/source_http_maintenance_tests.php` now tests two shared requests, an independent PHP process, actual front-controller 503 under contention, refusal to publish premature marker, symlink denial and no live content writes. See `docs/SOURCE_HTTP_MAINTENANCE.md`. THIS IS LOCAL HOST ADVISORY FLOCK ONLY, NOT multi-host/distributed worker/DB or static asset protection; no source activation. Ten production gates remain OPEN.

---

## Offline signed Pro job receipt audit (2026-11-21)

`ProJobReceiptAudit::inspect()` and CLI `scripts/audit-pro-job-inbox.php` verify local `storage/pro-jobs` HMAC-sealed records, original job envelope signatures, exact SHA256 filenames, supported schema/states, private modes, no links or rogue/oversized entries, capped at 2000 receipts × 20 KiB. CLI receives signing secret through STDIN only. Report pending/processing/done/failed counts and `no_locally_open_receipts`; always return `external_workers_quiesced=false`, `database_writes_quiesced=false`, `ready_for_activation=false`, even for empty/complete inboxes. See `tests/pro_job_receipt_audit_tests.php`, docs `docs/PRO_JOB_RECEIPT_AUDIT.md`. Maintenance admission and Pro worker gates are still incomplete; ten production gates remain OPEN.

---

## Pro signed job receipt maintenance admission (2026-11-21)

`src/Pro/ProJobAdmission.php` now fail-closes `src/Pro/JobInbox.php::accept()` on the presence of `.source-update-maintenance`, `.backup-maintenance`, `.backup-restore-pending`, `.edition-upgrade-pending` or `.license-update-pending` under private storage, including symlink/directory markers. Admission is checked after signature verification and immediately before creating a receipt, and replays are refused during maintenance. The redacted status always reports `existing_jobs_drained=false`, `pro_worker_quiesced=false`, `production_ready=false` even if intake is open. `tests/pro_job_maintenance_tests.php` runs in CI, see `docs/PRO_JOB_MAINTENANCE.md`. **Do NOT claim this pauses existing Pro workers or DB writes.** Ten production gates OPEN.

---

## Token-bound HTTP front-controller source maintenance — 2026-11-21

`SourceUpdateMaintenance::{begin,status,end}`, `scripts/source-http-maintenance.php`, and new `InstallationGate::SOURCE_UPDATE_MAINTENANCE` provide CLI-only owner-controlled dynamic HTTP 503 maintenance. Requires private `SourceOperationLease` release token on stdin, signed installed READY state and private 0700 `storage/`. `.source-update-maintenance` marker is 0600 and binds token hash/site root; tamper/incomplete/symlinks still block. `public/index.php` serves generic 503 + Retry-After before all dynamic/admin routes. Lease release refuses while marker exists; end only when no higher-priority pending recovery marker. `tests/source_http_maintenance_tests.php` checks real front controller, duplicate/forged token, corrupt/symlink marker, recovery priority, CLI and preservation of license/version. See `docs/SOURCE_HTTP_MAINTENANCE.md`. **Static assets, in-flight requests, external DB scripts and Pro workers NOT blocked; no source activation or production approval. Ten launch gates remain OPEN.**

---

## Source operation coordination lease (2026-11-21)

`SourceOperationLease::{acquire,status,release}` and `scripts/source-operation-lease.php` provide an offline **voluntary operator-only** exclusive lease in a private 0700 directory outside the installed source tree. The first claimant obtains a 64-hex random release token printed once; private receipt stores only SHA-256 token hash, site-root fingerprint and explicit false readiness flags. Status never shows token; release takes token on stdin, verifies it and refuses a changed/stale/incomplete lock. No auto-expiry or unsafe stale-lock cleanup. Tests in `tests/source_operation_lease_tests.php`. **It does NOT stop HTTP requests/DB writes/workers or protect live activation**; ten production gates remain OPEN. See `docs/SOURCE_OPERATION_LEASE.md`.

---

## Independent runtime-only source integrity verification — 2026-11-21

`RuntimeSourceStageVerifier::verify()` and `scripts/verify-runtime-stage.php` reauthenticate the signed unified source ZIP, then require exact approved private staged files (`src/`, `public/`, `VERSION`, `config/editions/`, and the fixed installed Pro worker command/unit allowlist), matching per-file digests, private modes, correct `.ac-runtime-stage-complete.json` and no pending marker. Refuse unexpected `install/`, non-allowlisted scripts/examples, extra PHP, missing/altered files or symlinks. Extended `tests/signed_runtime_preflight_tests.php` covers tamper, receipt forgery, permissions, injected installer, CLI and no live-site changes. The verifier must always report `ready_for_activation=false`, `install_authorized=false`; ten release blockers remain open. See `docs/RUNTIME_SOURCE_STAGING.md`.

---

## Installer-free runtime-only signed source staging — 2026-11-21

`RuntimeSourceStage::prepare()` and `scripts/stage-runtime-source.php` take a complete, independently signed and verified PRIVATE source stage, then copy only `VERSION`, `src/**`, `public/**`, `config/editions/**`, and the fixed installed Pro worker command/unit allowlist into a NEW 0700 private directory, making 0600 files, rehashing all bytes against the trusted signed manifest, leaving an incomplete marker on failure and writing `.ac-runtime-stage-complete.json` on success. Explicitly omit `install/`, themes/modules, general maintainer/test files, and all local customer config/storage. This **cannot** activate a site or make the subset independently runnable. Tests extend `tests/signed_runtime_preflight_tests.php`, see `docs/RUNTIME_SOURCE_STAGING.md`. Keep ten production release blockers OPEN.

---

## Independent old-source rollback material verification — 2026-11-21

`SourceRollbackReadiness::inspect()` and `scripts/check-source-rollback-material.php` reverify installed source against the publisher-signed OLD baseline, check a private staged signed OLD release for exact intact bytes, and separately reverify a private signed NEW candidate. Report `previous_source_stage_verified` but permanently `rollback_implemented=false`, `database_rollback_verified=false`, `ready_for_activation=false` and `license_authorized=false` until independent production implementation and evidence. The enhanced `tests/signed_runtime_preflight_tests.php` tests tampered/incomplete rollback source, mismatched stages and CLI with disposable fixtures. See `docs/SIGNED_ROLLBACK_MATERIAL.md`. Never claim source staging is production backup/restore; all ten release gates remain open.

---

## Signed baseline-to-candidate runtime transition preflight — 2026-11-21

`SourceUpdatePreflight::inspect()` and `scripts/preflight-source-transition.php` verify BOTH independently signed old and new ZIPs, independently verify the private candidate stage, compare installed `src/`, `public/`, `config/editions/`, `VERSION`, and exact installed Pro worker command/unit paths against signed OLD file hashes, and refuse modified/removed code, unsigned PHP, symlinks, collisions, same/older versions and deletions. The future runtime update path explicitly excludes removed `install/`, mutable themes/modules, customer config/storage, tests, developer docs and non-allowlisted tooling. **Read-only; readiness flags stay false** for source activation, rollback, licensing and migrations. See `docs/SIGNED_RUNTIME_TRANSITION.md`; regression `tests/signed_runtime_preflight_tests.php` constructs a real signed old/new one-package distribution. Ten production release gates remain open.

---

## Staged source re-verification before any future source switch — 2026-11-21

`SourceStageVerifier::verify()` and `scripts/verify-source-stage.php` use the independently trusted ZIP signature to recheck an inert staged directory. They require exact signed file inventory and hashes, no extra/missing files, private permissions, valid receipt, no incomplete marker and no symlinks. They do not touch the installed app or authorize deployment. Covered by `tests/private_source_stage_verifier_tests.php` in PHP CI; keep all ten release gates open.

---

## Offline private signed source staging — 2026-11-21

`SourceStage::prepare()` and `scripts/stage-source-release.php` require a trusted signed one-package Lite/Pro ZIP and existing site source root. The output is an inert, previously absent private directory beneath a 0700 parent outside the installed site. Rehash all copied files, protect subfolders/files, leave `.ac-stage-pending` on failure and create `.ac-stage-complete.json` only after all bytes match. Do not touch installed site files, DB, license, secrets or private content. Tests in `tests/private_source_stage_tests.php`, operator details in `docs/PRIVATE_SOURCE_STAGING.md`. No live updates or production approval; ten release gates still open.

---

## Read-only authenticated source update comparison — 2026-11-21

`SourceArchive::verifiedInventory()` authenticates a detached signature and the complete ZIP file inventory once. The new `SourceDelta::preview()` and offline `scripts/preview-source-update.php` examine ONLY signed source-relative paths in an explicitly selected existing application root and refuse unsafe file/directory symlinks. They expose missing/different source files and unchanged counts, never content or customer secrets. There is NO write operation, deletion assessment, database migration, license approval, production update, data transfer, or live-host certification. See `docs/SIGNED_SOURCE_UPDATE_PREVIEW.md`. Keep all ten production launch workstreams blocked.

---
## Offline signed unified source release verification — 2026-11-21

A single Lite/Pro source ZIP can now be signed **offline** with `scripts/sign-source-release.php` and independently verified with `scripts/verify-source-release.php`, using the caller's *separately trusted, pinned* public key. `src/Release/SourceArchive.php` validates all entries by streamed SHA-256 hash, refuses unsafe/duplicate path segments, case-insensitive collisions, private config PHP, storage/secrets, symlinks, unsafe Unix file modes, and oversized ZIP contents. `SignedManifest::verify()` authenticates the detached raw JSON before comparing the complete ZIP inventory. CI tests include a real unified ZIP produced by `scripts/build-release.php` as well as tampered, forged, extra, missing and malicious ZIPs. See `docs/SIGNED_SOURCE_RELEASES.md`.

This is **only offline development-stage source verification**. Never claim an automatic signed update, deployment rollback, live cPanel/VPS acceptance, externally audited signing-key custody, adult-content launch clearance or approved executable add-ons. The ten release workstreams stay open.

---
## Suspended-member profile access and pending-only restoration tests — 2026-11-21

The m22 name is never readable or mutable while the local member is suspended. Direct disposable SQL tests verify both `MemberProfiles::current()` and `save()/clear()` fail for a suspended account, and that a step-up-authorized restoration **only to pending** preserves the member's existing private nickname and revision. Real two-browser HTTP tests confirm the suspended member cannot reach `/members/profile` and a copied pre-suspension cookie cannot regain nickname access even after restoration. Identity/consent/payment and public-media gates remain unchanged.

---

## Member-controlled private display name clearing — 2026-11-21

The m22 member profile page now includes an explicit CSRF-protected **Clear private display name** form only when a name exists, plus an allowlisted `action=save|clear` handler. Clear calls the transactional `MemberProfiles::clear()` and increments revision rather than deleting the row; a stale saved form cannot silently recreate the old name, and the account shows *Not set* while the membership remains pending/active as previously recorded. The member can choose a different nickname later. Browser regression tests cover forbidden `publish`, stale clear, successful clear, UI status, stale-save denial and re-entry. No public nickname, creator verification, payments, protected media, or legal/age/consent record is changed.

---

## Reversible private-name clearing without stale-tab replay — 2026-11-21

The m22 private member profile backend now supports an explicit `clear(memberId,expectedRevision)` transition. It locks the currently active local member and nickname row, refuses absent/stale/unchanged/staff/suspended targets, and writes an **empty private name with incremented revision**, rather than deleting the row and resetting the optimistic version to zero. The member may later choose a new name using the preserved revision; an old browser tab cannot recreate private text after clearing without reloading. No actual legal identity/evidence is deleted, no public profile exists, and merchant/content permissions are unchanged. SQL regressions exercise stale clearing, staff denial and safe re-entry.

---

## m22 private member profiles encrypted backup recovery — 2026-11-21

The existing disposable `.acfull` encrypted full-site backup → empty database → restore test now applies m22 twice, creates and edits a strictly private local member name (revision 2), and verifies the exact name, revision, member ID and migration marker survive restoration byte-for-byte with no new identity/consent, billing or member activation. The backup engine automatically includes `ac_member_profiles` among its normal InnoDB site tables; no secret copying or public media/export is introduced. Actual offsite/live cPanel/VPS restore acceptance remains outstanding.

---

## Real two-session HTTP coverage for private m22 member profile — 2026-11-21

The disposable authenticated browser suite now signs a pending local member into a separate member cookie jar, creates a private name through `/members/profile`, checks CSRF denial, NUL input rejection, monotonic revision=1, escaped HTML in both account and editor, stale revision 422, one-time server-confirmed success notice and no corresponding public page route. The member stays pending with no age/consent/paid approval. Admin → Setup is asserted to report the new schema installed. These tests operate entirely on disposable fixtures under MySQL 8/MariaDB 10.11 and never use real customer accounts. CI must pass before the UI is considered verified.

---

## m22 private member profile UI — 2026-11-21

Added `/members/profile` to the public front controller, but the route is accessible only by a verified currently active local member session. GET displays an HTML-escaped private display-name form and revision; POST requires member CSRF and an exact optimistic revision, then uses the row-locking m22 repository to save only the current member's private nickname. Stale edits and unsafe UTF-8/control characters are refused. A one-use server-side session notice confirms committed saves, never a forgeable URL query. The existing private member account shows the nickname escaped; if m22 is missing it shows a setup-needed note rather than failing unrelated account access. There is no public creator registry, member avatar/media, age/consent or paid entitlement grant. Source and session unit tests have been updated; authenticated HTTP and encrypted recovery parity are next.

---

## m22 private member profile setup — 2026-11-21

Admin → Setup now applies the additive m22 private member display-name schema after m21 member safety, repeats it safely, and lists its exact migration state; owner Site Health reports it independently and fails its local check if missing. Only a signed-in local member may manage the resulting private text after the separate UI route is added. No member identity/consent, payment, public creator or media approval is introduced.

---

## Local private member display names: m22 backend — 2026-11-21

Added repeatable additive `MemberProfileSchema` m22, a site-local `ac_member_profiles` table with a private per-member UTF-8 display name, monotonic revision and last-updated time. `MemberProfiles` reads only current pending/active `role=member` records, allows creation with expected revision 0 and editing with an exact revision match, and locks the member row before the profile in a transaction. Names must be 2–100 UTF-8 bytes on one line; controls, stale edits, unchanged edits, suspended/staff targets and cross-member data are refused. No public nickname directory, creator approval, age/consent, merchant billing or private media entitlement is created. Added unit, repeatable MySQL/MariaDB, disposable cleanup ordering and unified Lite/Pro source ZIP required-file checks. The signed-in member's own `/members/profile` UI, migration setup wiring, HTTP tests and backup parity are follow-up increments. Keep failed/unapplied m22 routes closed until migration.

---

## PHP mail availability included in boolean transport self-check — 2026-11-21

The Site Health member-email configuration result now requires both a validated enabled private config and an available PHP `mail()` function. On hosts where mail() is disabled, merely writing a configuration file cannot produce a green transport status; even a green status does **not** imply delivery or provider acceptance. The check has no side effects or outbound messages, and the unit suite is host-aware (`function_exists('mail')`) so a disabled-mail CI image remains testable. Customer email delivery and DNS/provider reputation checks still require actual host verification.

---

## Server-asserted HTTPS in read-only local Site Health — 2026-11-21

The owner-only Site Health screen and redacted JSON report now include a separate **HTTPS request transport** check based exclusively on PHP's server-provided `HTTPS=on|1` flag, not a client-supplied `X-Forwarded-Proto` header or a forged Host request. Local HTTP loopback CI correctly displays `Needs attention` rather than pretending to have a trusted TLS certificate. The result is only a transport self-check; it cannot prove certificate trust, cPanel/VPS origin routing or external release readiness. Unit and authenticated HTTP regressions enforce this narrow semantics. No direct HTTP routing or persistent session policy is changed.

---

## Disposable PHP mail configuration unit checks — 2026-11-21

`tests/site_member_tests.php` now creates a unique, disposable config directory to exercise the new local health flag: no `email.php` reports false, an enabled PHP mail config with valid sender and HTTPS origin reports true, and invalid sender/insecure origin report false without sending any email or leaking the values. The fixture cleans up its temporary file and directory and never touches installed customer configuration or production deliverability. The actual hosted mail path remains an external acceptance item.

---

## Local email transport configuration in private health checks — 2026-11-21

Admin → Site health and redacted owner JSON now include a boolean `Member email delivery configuration` result. The check validates the existing private optional PHP mail configuration's enabled sender and fixed HTTPS origin, but never sends a message, contacts a provider, or reveals the sender, URL, private files or customer details. Missing, disabled or invalid configuration returns `Needs attention`. Passing a config check does **not** prove mail delivery or adult-member verification. Real authenticated HTTP tests confirm the default disposable test site reports unconfigured without exposing secrets. Live cPanel/VPS delivery must still be tested by an operator.

---

## Authenticated HTTP and moderator-denial tests for private member-email lookup — 2026-11-21

Real disposable MySQL/MariaDB HTTP regressions now exercise the owner-only `/admin/members/find` POST flow: the directory advertises a CSRF-protected POST form; GET is 405; missing CSRF is 403; uppercase exact addresses resolve to the correct local member with no password hashes; unknown addresses return a neutral empty result; NUL input is rejected with 422. A signed-in moderator is independently denied the search route before any lookup. This feature never serializes email in GET URLs, modifies account status, creates age/consent/payment entitlements, or reveals private media. CI must finish before marking the flow verified.

---

## Authenticated private member-email search form — 2026-11-21

An owner/admin can now use **Admin → Members → Find a member by email**. It posts the exact email in a CSRF-protected request to `/admin/members/find`, with no email URL parameter or browser history entry. The route is behind the existing signed-in administrator, role/License/MFA checks; GET returns HTTP 405, and no local member matches are reported as a safe read-only empty result. Results show only escaped member ID, email, locally recorded status and registration time, with an ID-only link to the separate step-up-protected member safety page. The form cannot change accounts, activate membership, certify age/consent, issue paid entitlements or expose adult media. ZIP and SQL backend are unchanged; HTTP and moderator denial tests follow. Real-host release blockers remain open.

---

## Exact POST-ready local member email query — 2026-11-21

`MemberDirectory::byEmail()` adds a prepared, bounded, normalized exact-match query that exposes only local member ID/email/status/registration time, never password hashes, account age/consent details, merchant information, creator content or staff accounts. Input rejects control characters, invalid addresses and overlong strings before SQL; unknown accounts return null. Disposable MySQL/MariaDB regressions cover case normalization, staff exclusion, missing accounts and malicious inputs. Do not expose private emails in GET URLs: a separately authenticated POST-only owner form is the next increment. All existing member security step-ups and adult release gates remain intact.

---

## Responsive keyboard-friendly owner dashboard work tiles — 2026-11-21

The four local read-only work counters now use a responsive grid with 4 desktop, 2 tablet and 1 small-screen columns. Each count is a standard link to a protected local admin list with visible keyboard focus, wrapping for long status labels and no JavaScript, external assets or commercial provider calls. This is solely presentation; no private record or entitlements are embedded in CSS. UI tests assert responsive and focus rules.

---

## Correct all-device HTTP redirect assertion — 2026-11-21

The first independent two-browser session-revocation test passed direct SQL/unit checks but used HTTP 302 in its old-cookie denial assertion. `MemberController::redirect()` intentionally uses HTTP **303 See Other** throughout login/logout/security flows, including on denied stale-session requests. The test now requires the actual 303 response from **both** browser sessions after the atomic generation increment. Production authentication logic is unchanged. Re-run the full MySQL/MariaDB suites before accepting the browser regression.

---

## Owner dashboard read-only work overview — 2026-11-21

The self-hosted owner/admin `/admin` dashboard now displays *actual site-local* counts for pending member accounts, unpublished plain-text website pages, open member safety reports and submitted private creator text plans. `OwnerWorkSummary` uses only fixed aggregate COUNT queries gated by each additive schema marker; missing migrations show **Not configured**, not a misleading zero. The response never selects or reveals emails, password hashes, private creator plan bodies, performer records, payment details or protected media. Every tile links to an existing role-protected management list, but no approval, account activation, adult publishing, subscription grant or SaaS integration has been added. The page prominently states that locally pending members are not independently age-verified. Unit, disposable MySQL/MariaDB, real authenticated HTTP and unified source ZIP checks cover counts, missing data and data minimization. Real external release gates remain unapproved.

---

## Two independent authenticated browsers prove all-device member revocation — 2026-11-21

The real disposable PHP HTTP suite now logs the same pending local member into *two separate cookie jars* after password rotation, then exercises the new `/members/sessions` form. Invalid CSRF and wrong current password leave the other browser authenticated. Successful server-verified all-device revocation redirects, denies both the original and separately issued cookies, displays a one-time server-authoritative success notice on the next login form (which cannot be spoofed with `?signed_out=1`), and accepts the unchanged password for fresh login. The account remains `pending`; no verification provider, payment processor, protected media, owner/admin credential or SaaS tenant is touched. Both MySQL 8 and MariaDB 10.11 CI are required before acceptance.

---

## Protected all-device member sign-out user interface — 2026-11-21

Added Account → Sign out of all devices at the exact `/members/sessions` public front-controller route. A currently authenticated pending/active local member can open a no-store GET form and submit current password plus member CSRF, under the existing rate-limiter. `MemberSessionRevocation::revokeAll()` verifies the session generation under database row locks and commits a server-side revocation before the current browser signs out and redirects to login. A one-time success notice is held in the member session rather than inferred from a forgeable URL query. No password replacement, role change, age/consent certification, merchant charge or adult-content approval is added. Added route dispatch and notice safety tests. Real independently signed-in two-browser HTTP regression is next.

---

## Member-authenticated all-device session revocation backend — 2026-11-21

Added `MemberSessionRevocation::revokeAll()` for a currently signed-in `pending`/`active` local member who re-enters the correct current password. Its transaction locks the member and session generation rows, rechecks the browser's expected generation, increments `ac_member_password_resets.session_generation` exactly once and clears outstanding password recovery and unconfirmed-email tokens. Existing and in-flight old cookies fail the next authenticated generation check even if a browser redirect fails. The member password hash, account status, membership, provider identity/age/consent records and protected media stay untouched. Invalid passwords, staff targets and stale session generations fail closed. Unit, disposable MySQL/MariaDB and unified Lite/Pro distribution checks cover this backend. The authenticated account UI and real separate-browser HTTP tests follow; no SaaS or adult-content release approval is implied.

---

## Installer privacy headers follow namespace imports — 2026-11-21

The installer no-cache/noindex/nosniff directives are placed after its top-level class imports and before all form rendering or session startup. This keeps the installer source layout conventional and ensures the credentials-bearing form receives the headers before output. HTTP/Apache verification remains unchanged.

---

## Installer secrets and CSRF non-cacheable at Apache entrypoint — 2026-11-21

The universal one-ZIP browser installer now emits `Cache-Control: private, no-store, max-age=0`, `X-Robots-Tag: noindex, nofollow` and `X-Content-Type-Options: nosniff` on its credentials/CSRF form, alongside previously hardened administrator and member routes. This prevents the installer screen and any safe error statuses from being cached by browsers and proxies or indexed. The actual disposable Apache 2.4/PHP 8.3 preinstall smoke test checks these response headers; no license key, issuer request, DB write, edition selection or Pro/Lite release gate is altered. Real cPanel/VPS acceptance is still outstanding.

---

## One-time server-authoritative member password rotation notice — 2026-11-21

After successfully committing an own-password rotation and revoking the current member session, the member receives a server-session-backed, one-use success message on the next sign-in form. No user-controlled `?changed=1` query flag can claim a successful change. The message is consumed immediately, does not contain passwords or tokens, and does not change pending/age/payment/media entitlement state. Unit checks validate one-time session semantics; disposable real HTTP verifies the success message appears once and cannot be spoofed by a query parameter. All account and administrator replies remain no-store/noindex.

---

## Exact UI assertion for health JSON export link — 2026-11-21

The new local JSON export's UI source regression now matches the actual HTML label (`Export redacted diagnostics`) rather than an inconsistent capitalization. The export itself remains owner-only, GET-only, noncacheable and noncertifying; MySQL/MariaDB CI rerun required.

---

## Redacted, owner-only local health report export — 2026-11-21

The existing authenticated GET-only `/admin/health` now supports an optional `?format=json` attachment download. The versioned `adult-core-local-health-v1` JSON includes only fixed non-sensitive local check labels, outcomes and requirements plus `production_ready:false` and an explicit no-certification message. It never serializes vendor license keys, registered domains, database paths/credentials, member emails, password hashes or performer evidence. The same owner/admin session, edition and role gates apply; unknown formats return 422, and JSON responses retain no-store/noindex/nosniff. HTML offers an export link, and real authenticated HTTP/source tests assert redaction and fail-closed formatting. This is diagnostic assistance for individually installed sites, not an external audit or proof of production readiness.

---

## Member password route registered in the public front controller — 2026-11-21

The first authenticated browser test found `/members/password` was not in `public/index.php`'s exact member-route dispatch allowlist; the backend and direct SQL/unit tests had passed but the new form returned 404. The front controller now explicitly routes it to the existing HTTPS-guarded MemberController; a source regression checks this dispatch alongside the real HTTP password-rotation flow. No login, independent age/consent, license or protected media authorization rules are changed.

---

## Authenticated member password rotation integration — 2026-11-21

A separate real HTTP member cookie jar now tests `/members/password`: profile link and signed-in access, member-specific CSRF denial, incorrect-current-password denial, same-password rejection, successful own-account credential rotation, current-cookie logout, replay of a copied pre-change cookie, old password rejection, re-login using the new password, and unchanged pending/paid-content-blocked account status. All browser tests operate on one disposable locally registered fixture member and never call an external provider. The site owner browser's CSRF/cookie remains separate. This complements direct MySQL/MariaDB transaction/epoch tests and unified Lite/Pro ZIP source checks; live production compliance remains blocked.

---

## Self-service member password rotation with transactional session invalidation — 2026-11-21

Added a local signed-in member `/members/password` form linked from `/members`, requiring current password, 12–72-byte new password plus confirmation, member CSRF and rate-limited credential verification. `MemberPasswordChange` performs a row-locked transactional update of only the member password hash, increments the same m10 password-recovery `session_generation` used by every member session, revokes old reset/unconfirmed-email tokens and signs out the current browser on success. Old cookies cannot revive even if the redirect is interrupted; the old password fails verification, and reusing an identical password or targeting an administrator/other member is refused. No new schema is needed. Site-local account status, independent age/consent evidence, member tier/merchant entitlements and adult media permissions are unchanged. Added direct unit/MySQL/MariaDB security and unified Lite/Pro source ZIP checks; authenticated HTTP checks follow. Independent production acceptance remains open.

---

## Member safety audit pagination beyond 20 actions — 2026-11-21

The new local owner-only safety review now has a `historyPage()` method and private Older/Back links with a member-ID-scoped, descending numeric audit cursor, 20 actions per page. The underlying `ac_member_status_actions` records are never truncated. Every page requires the current active site manager role and never includes password hashes, identity documents, paid billing or private media. Empty or malformed numeric cursors return 422; an old action link cannot mutate account state. Disposable SQL and browser tests exercise 22 additional real suspend/restore-to-pending transitions on a test-only account, then navigate to the original escaped audit reason. This does not permit self-certified age, payment or media publication, and real offsite retention/host certification remain external blockers.

---

## No-cache/noindex on all administrator endpoints — 2026-11-21

`AdminController::handle()` now sets private `Cache-Control: no-store` and `X-Robots-Tag: noindex, nofollow` before routing **all** administrator endpoints: sign-in, MFA, failed sessions, dashboard, license/upgrade, owner pages, staff, moderation and errors. This closes the remaining common entrypoint cache gap even for routes that do not instantiate the specialized site/moderator controller. Existing secure opaque cookie, CSRF, licensing and permission logic is unchanged. Real disposable authenticated HTTP assertions cover non-cacheable admin login and license forms; production adult-media release gates remain closed.

---

## Real member-cookie invalidation across suspension and restoration — 2026-11-21

An added authenticated HTTP regression runs a separate member browser and signs a disposable pending member into `/members`, copies the opaque member cookie, then has the authenticated site owner suspend the account and restore it only to pending. The member is redirected from `/members` while suspended; a different browser presenting the **pre-suspension cookie after restoration** is still redirected because m21 incremented the server-side session generation. This tests the actual HTTP session invalidation path, not just the database counter, and avoids touching the owner/admin browser's cookie jar. Member tokens remain private; no payment or verification evidence is created. CI approval required.

---

## Member safety browser assertion checks actual forbidden actions — 2026-11-21

The initial m21 HTTP test incorrectly rejected the safety screen's *warning prose* that restoration does not confer age/consent approval. The assertion now looks for actual forbidden `action=activate` or `action=approve` form controls, not protective explanatory text. This leaves all backend and CSRF controls unchanged. MySQL/MariaDB CI rerun required.

---

## m21 member-safety encrypted disaster recovery parity — 2026-11-21

The disposable full-site encrypted `.acfull` backup test now installs m21 after member recovery, performs a local owner suspension and pending-only restore of a confirmed member, records both private actor/reason/status audit rows and the two incremented session generations, then verifies exact parity after an empty-database restore. The existing local creator draft/feedback/plan and member email confirmation snapshots remain intact and no protected media or paid access is granted. Repeating m21 must remain idempotent; live cPanel/VPS offsite restoration and retention obligations still require operator testing and external acceptance.

---

## Authenticated member suspension/pending-only restoration workflow — 2026-11-21

Real disposable browser regressions now exercise owner-only single-account `/admin/members/manage?id=ID`, CSRF and mismatched hidden target rejection, a once-per-30-minute bounded manager-password verification, suspension of a previously pending local member, escaped private reason, rejection of stale status transitions, and restoration **only to pending** with both decisions retained. These tests never create age verification, merchant payment, creator publishing or adult media approvals. Database regressions independently confirm each transition increments the member session generation, denying old cookies after restore. Owner list copy was also clarified. CI verification required before treating acceptance as green.

---

## Restricted local member safety admin screen — 2026-11-21

Added `/admin/members/manage?id=ID` as an owner/admin-only local member security screen, linked from the otherwise read-only Admin → Members listing. It lists only one existing local member's ID/email/status/registration time and 20 private audit entries, with escaped reasons, no-store/noindex and no public record URLs. A manager may suspend pending/active members or restore a suspended account **only to pending**, using POST+CSRF, optimistic expected status and server-side recent manager verification. Existing secure admin sessions remain active for routine edits; after the 30-minute manager window, the site offers a single rate-limited password recheck (`action=verify`), not password input on every change. The service invalidates old member sessions and reset tokens in the same DB transaction. Moderator/anonymous access, owner IDs and any approve/paid/age/content paths remain forbidden. Added route/navigation, setup, ZIP and UI checks; live HTTP suspension/replay and recovery tests are next. Release gates remain blocked.

---

## Revision-restore HTTP fixture uses the current administrator CSRF — 2026-11-21

The new 23-revision browser test reached its oldest saved private version but its restore POST was rejected. The test reused an editor CSRF token captured much earlier, before intervening owner session/security flows; the actual page contains a fresh hidden CSRF value. The fixture now extracts and submits that current token from the older revisions screen rather than relying on an earlier login epoch. The real protected restore still requires CSRF, matching optimistic page revision and draft-only state. If CI fails again, inspect the returned safe error before touching production logic.

---

## Additive member safety audit and revocable local account transitions (m21) — 2026-11-21

Introduced `MemberSafetySchema` m21 as an additive, repeatable append-only site-local audit table requiring existing member, email-confirmation and password-reset generations. `LocalMemberSafety::change()` is a strict active owner/admin operation: a locally registered `role=member` account may be suspended from pending/active or restored from suspended **only to pending**, NEVER to active, age-verified, consent-approved, paid or published. Each transaction locks actor+member, checks expected status, changes only the local account status, increments `ac_member_password_resets.session_generation`, clears any outstanding reset and unconfirmed-email tokens, and writes an escaped, bounded private reason/actor/status audit. Previous member cookies must fail after restoration because their signed-in generation no longer matches; identity/payment/creator/media records are retained. Replay, moderator/owner targets and malformed notes are denied. MySQL/MariaDB direct security regressions, ZIP checks, and SQL fixture cleanup are in place. The owner action UI and HTTP tests follow in the next commit; production merchant/legal/provider gates remain unapproved.

---

## Exact-row history pagination assertion — 2026-11-21

A 23-revision browser test incorrectly checked absence of the free-text substring `History version 1`, which also occurs within versions 10–19. The first m19 pagination build passed its underlying SQL tests but failed this imprecise HTTP assertion on both databases. The assertions now test the exact escaped HTML table cell `<td>History version 1</td>` on the older page, so shared prefixes do not cause a false failure. No user data, schema, publication state or UI functionality is changed. Rerun both CI jobs before accepting this regression.

---

## Empty optional member-ID form field is not an invalid lookup — 2026-11-21

The Admin → Members GET filter form always submits its optional numeric account ID field even when empty. Explicit blank `member_id=` is now interpreted as *no lookup* rather than a 422, preserving normal status-only filtering. Nonempty malformed IDs remain rejected and exact-ID/cursor mixing stays prohibited. Added real HTTP regression for the ordinary empty-input form submission.

---

## Exact numeric local member lookup without exposing emails in URLs — 2026-11-21

The authenticated Admin → Members directory now allows an exact **positive numeric account ID** lookup, optionally combined with an allowlisted local status filter, instead of forcing the owner to page through hundreds of records to find a known account. IDs are prepared SQL parameters, and a lookup cannot be combined with an older-page cursor. Malformed/zero IDs receive 422. The feature deliberately avoids searching by email in GET parameters, so email addresses are not copied into URL history or proxy access logs. Returned fields remain limited to local ID, escaped email/status and date; there are no password hashes, age/consent/provider evidence, billing records, account changes or access grants. Direct MySQL/MariaDB and authenticated browser tests cover precise matches, status mismatch, invalid cursors and no unintended private account disclosure.

---

## Private page revision history remains accessible past 20 saves — 2026-11-21

Added `PageRepository::historyPage()` to page the complete existing, immutable `ac_page_history` metadata 20 revisions at a time with a page-ID-scoped descending numeric revision cursor. The owner page editor now shows Older/Back links and explicit invalid-cursor 422, instead of silently hiding saved versions older than 20. The original `history()` and exact `historyDetail()` APIs remain for compatibility. Preview still escapes prior text, and a CSRF/optimistic-revision checked restore of any earlier snapshot still saves a NEW unpublished draft and never changes URL/menu or automatically publishes. Disposable real SQL/HTTP tests create a separate 23-revision private fixture and recover revision 1 without leaking it to public URLs. No new migration, vendor license, payment, age/consent or media-approval route is required.

---

## Read-only moderation audit history beyond 50 actions — 2026-11-21

Previously the moderator content history view silently returned only 50 newest actions, although the append-only local `ac_moderation_actions` table retains older actions. The new `ModerationRepository::auditTrailPage()` reads 50 bounded private actions per content ID with a prepared numeric keyset cursor. The existing `auditTrail()` method remains for private draft detail compatibility. Moderators can follow Older/Back links without changing a decision, showing evidence keys, exposing public media, granting age/consent or approving content. Forged/malformed cursors are rejected with HTTP 422. MySQL/MariaDB and real authenticated HTTP tests stage 51 synthetic private history notes on a draft and prove oldest note is still accessible. The owner must still independently verify backup retention and applicable legal recordkeeping; this is not a real-host or provider certification.

---

## Complete monitored migrations and local edition consistency — 2026-11-21

The new Site Health screen now monitors all 19 migration markers from Admin → Setup via the actual schema class VERSION constants, avoiding stale copied version strings. It also compares the installed Lite/Pro database edition to the **locally validated and signed-identity-aware** license config without making any vendor request or rendering the key/domain. Mismatched editions, invalid config or missing local markers are `Needs attention`, never green or auto-repaired. Unit and authenticated HTTP tests check wrong/absent editions and visibility. A local Pass still never certifies actual hosts, merchant billing, independent age/consent providers or production security.

---

## Owner-only local Site Health diagnostics — 2026-11-21

The authenticated GET-only `/admin/health` screen lists local signed-install readiness, PHP/extension prerequisites, private writable directory properties, safe public webroot isolation, monitored additive schema markers and local Lite/Pro edition marker. Only local aggregate pass/fail and fixed requirement labels are displayed; no credentials, private filenames, customer records, vendor traffic or protected images. `site.settings.manage` protects it, moderators see 403, and all replies carry no-store/noindex. A Pass is **not** production certification, licensed payment/age/consent authorization or a reason to enable adult media. Unit, real HTTP/role and signed unified source ZIP inclusion checks cover it. Real cPanel/VPS, external providers, Pro video, backup drills and independent release acceptance remain pending.

---

## Non-cacheable member session and private tier pages — 2026-11-21

The member-account controller now sets `Cache-Control: private, no-store, max-age=0` and `X-Robots-Tag: noindex, nofollow` across membership sign-in, registration, email confirmation, recovery/reset and private account views, including errors. This prevents opaque reset/confirmation tokens or account information from being stored by intermediary caches or search indexes. The owner-only tier-label dashboard now sets the same headers, consistent with Pages, Site identity and moderation. Authenticated real HTTP regressions assert the member login and tier catalog are non-cacheable. Public-site publishing, entitlement, age/consent and licensing remain unchanged.

---

## No-store / noindex for private site management and moderation lists — 2026-11-21

SiteAdminController and ModerationController main request handlers now always return `Cache-Control: private, no-store, max-age=0` and `X-Robots-Tag: noindex, nofollow`, including on denied and invalid requests. This prevents private saved page titles, version history, registered-member email listings, pending images, report reasons and performer status summaries from being cached by browsers or intermediary proxies. Existing private draft and binary image preview routes already had their own no-store protections. Real authenticated HTTP tests assert both main administration indexes return no-store; no public site headers, publishing gates, license, payment or identity approval state is changed.

---

## Paginated pending-private-image moderation inventory — 2026-11-21

The authenticated moderator dashboard's pending private image section now uses `pendingDraftImagesPage()` and 50-record numeric-keyset Older/Back navigation, replacing the previous invisible 80-image ceiling. Each listed image must remain pending, linked to an unpublished private, unreviewed draft; the image itself is still served only by the existing authenticated binary preview endpoint with revalidation at access time. Upload and rejection actions remain under moderator role, CSRF, content state and file inspection controls. Disposable real HTTP tests place 51 known safe PNG bytes in test-only private storage, one per synthetic unapproved draft, and verify the oldest image remains reviewable, malformed cursors fail with 422 and no media approval or publishing occurs. This does not add creator uploads, remote storage, provider consent or payment processing.

---

## Pending performer status pagination without self-verification — 2026-11-21

Added `performerQueuePage()` with bounded 50-record numeric-keyset pages to the authenticated moderator dashboard. The old 100-row summary limit no longer silently hides older local performer-roster entries; links expose only numeric record IDs, content IDs and **read-only provider assertion status**. Staff cannot upload identity evidence, mark age/consent verified, self-certify a performer or publish any adult media. A disposal-confirmed HTTP fixture allocates one unverified pending roster entry to each of 51 existing synthetic private drafts, and tests older-page navigation and malformed-cursor denial. MySQL and MariaDB direct tests cover empty page behavior and invalid IDs. Real provider onboarding, record retention compliance and independent legal acceptance are still missing.

---

## Open-first private report queue keyset navigation — 2026-11-21

The local moderation dashboard's report section previously stopped at 100 entries even when many open reports remained. Added a 50-row `reportQueuePage()` ordered by open-first priority bucket then descending numeric report ID, with a strictly validated two-part cursor and Older/Back navigation. It preserves the existing `reportQueue()` API and never grants content access, authorizes performer evidence, alters billing or changes report status by following a link. Existing authenticated `resolveReport` remains the only report disposition action. Disposable SQL and HTTP regressions seed 51 synthetic open reports plus a resolved one, verify priority ordering, access to older reports, and fail-closed malformed cursor handling. Because report status changes can move an item between sort buckets, the UI must be reloaded after decisions; no snapshot guarantee is claimed. Hosted launch compliance and processor/provider acceptance remain unverified.

---

## Moderator content queue keyset navigation — 2026-11-21

The local protected content moderation dashboard previously showed only its newest 100 content records. Added `ModerationRepository::contentQueuePage()` with a strict numeric cursor, 50 records per page and Older/Back links on the authenticated moderator dashboard so private drafts and rejected/quarantined records do not silently vanish from routine review as the site grows. The old `contentQueue()` API remains compatible for existing internal integrations. A disposable HTTP fixture creates 51 additional strictly private, pending, unpublished synthetic drafts; tests prove older records remain reachable, malformed cursors deny with 422 and no public page is accidentally created. None of these controls can approve age/performer evidence, activate billing, publish media or change the single licensed Lite/Pro architecture. Image/performer/report queues still have separate bounded views and require future scalability work.

---

## Local page draft/published filter and read-only directory method enforcement — 2026-11-21

The owner-only Admin → Pages list now optionally filters draft/published text pages, preserving search terms and status across keyset pagination. Unsupported status terms (including misleading 'approved' requests) receive HTTP 422 and cannot signal protected adult-media approval. Both `/admin/pages` and `/admin/members` explicitly refuse POST with HTTP 405 instead of silently treating one as a read. All page changes remain under the authenticated CSRF/revision-checked editor, and private drafts remain invisible to public routes. Disposable real SQL and HTTP regressions cover safe filters, cursor persistence, no public page leakage and method denial. These are local Lite/Pro management conveniences, not a payment or legal verification integration.

---

## Owner-only read-only member directory pagination — 2026-11-21

Admin → Members no longer silently truncates at 100 local accounts. A new `MemberDirectory` class reads 50 rows per page by numeric ID cursor with allowlisted `pending`, `active`, `suspended` filters, and never selects password hashes, age/identity evidence, billing, entitlement or private media. Site-level existing license, MFA, authenticated owner/admin role and CSRF gates remain authoritative. The controller returns no-store/noindex pages and rejects malformed cursors or fictitious 'verified' account filters with 422; `active` remains a *locally recorded* status, not certification. A disposable confirmation-gated HTTP fixture creates 51 non-authorized member accounts to verify older pages, filters and private data exclusion. One Lite/Pro source ZIP requires the new repository. No creator SaaS, self-certification or membership activation is added.

---

## Unsaved, client-only plain-text page editor preview — 2026-11-21

The authenticated Pages editor now displays a small same-screen *unsaved* title/body preview, including when creating a page. An audited static `/assets/page-editor.js` script projects both inputs with `textContent` only, preserving line breaks with a CSS rule; no innerHTML, AJAX, local storage, auto-saving, publication, media endpoint or added third-party dependency is involved. The initial saved text is HTML-escaped server-side, and the preview explicitly states it is not the published website. Real HTTP and UI/source tests cover safe form inclusion, escaped stored drafts, inert JS and source ZIP inclusion. Server-side owner/MFA/CSRF/revision/publication controls remain unchanged.

---

## Design Studio requires page history before editing — 2026-11-21

The homepage visual Design Studio now reports a clear 503 setup-required state until the m19 private page-history migration is installed. The repository already required m19 and rolled back failed editor saves; this adds a pre-editor guard so owners do not unknowingly work in a form that cannot be saved. Existing license, permissions, private image and homepage publish gates are unchanged. The design unit suite asserts the guard is present.

---

## Disposable HTTP fixture timeout stabilization — 2026-11-21

A MariaDB 10.11 run intermittently timed out while the authenticated `/admin/setup` request was applying many additive local migrations, despite earlier and later builds passing the same functionality. The test-only urllib transport deadline is now 12 seconds (previously 4) for actual loopback requests, keeping all response codes, CSRF/MFA, negative tests, deployment locks and content-access checks unchanged. This does not raise public PHP/proxy request limits or certify real cPanel/VPS installs. CI must rerun successfully to accept the updated fixture.

---

## Serialized local membership-tier labels and raw input protection — 2026-11-21

TierCatalog now locks the site's existing installation row with `SELECT ... FOR UPDATE` before either create or rename, serializing the local 50-row limit and case-insensitive name uniqueness check across concurrent administrator sessions. The installation row is not modified and no license or subscription action is introduced. Tier name validation now examines untrimmed bytes so trailing NUL/newline controls cannot be normalized into accepted labels. Unit/source checks and disposable MySQL/MariaDB regressions cover valid labels, malformed controls, duplicate case variants and zero accidental membership grants. The catalog still creates disabled labels only; approved adult payment checkout and provider-authenticated entitlement issuance remain blocked.

---

## Unicode-safe brand monograms after m20 — 2026-11-21

The public site brand emblem and decorative hero monogram now select the first UTF-8 code point of each selected name word, rather than `substr(...,0,1)` splitting accented, CJK or emoji bytes. Existing ASCII brand initials are unchanged; malformed legacy strings use safe fallbacks with escaped output. UI regression examples cover accented Latin, CJK and emoji site names. This is purely a rendering safety fix; licensed domain, site permissions, public media, age/consent and payments are unchanged.

---

## Installer and owner branding validation parity — 2026-11-21

Fresh installs now reject site names containing malformed UTF-8 or C0/DEL control bytes, checking the untrimmed raw value before any issuer request or database creation. This aligns the universal Lite/Pro installer input boundary with m20 owner's local branding editor; both accept 2–120 UTF-8 bytes of single-line public display text. Existing installed legacy values are still displayed escaped for correction rather than silently mutated. Disposable MySQL tests exercise leading/middle/trailing malicious control input and ordinary installer behavior. Neither license issuance nor host installation is claimed to be live-certified.

---

## Encrypted local branding disaster recovery test — 2026-11-21

The disposable full MySQL/MariaDB encrypted `.acfull` backup and empty-database restoration fixture now migrates m20, changes the canonical site name with a revision check, and verifies the exact brand string and revision survive the restore without an issuer request or an account/password change. This covers only the local website name, not the licensed domain. All previously added creator, draft, page history, decorative media and encrypted archive assertions remain. Actual cPanel/VPS restore drills and independent launch acceptance are still required.

---

## Owner Site identity UI, local m20 setup and real browser coverage — 2026-11-21

`/admin/site` now exposes an authenticated owner/admin-only branding editor with CSRF, strict single-line UTF-8 input and a revision token; no re-prompt for the administrator password is needed. Successful changes update the canonical installer's site name in local `ac_settings`, so existing safely escaped public header/title/footer renderers pick up the new value. The Setup screen tracks m20. The moderator role cannot access `/admin/site`, and both URL routing and UI permissions are enforced. Disposable real HTTP regressions verify valid saves, malicious control-byte denial, stale-tab rejection and XSS-safe public branding. This affects neither licensed Lite/Pro installation nor age/consent or payment workflows. Production release blockers remain open.

---

## m20 site-local identity backend — 2026-11-21

Added repeatable `SiteIdentitySchema` for the canonical `ac_settings.site_name` plus a separate local monotonic revision. `SiteIdentity` validates owner-supplied 2–120-byte single-line UTF-8 text before saving, uses a database lock and expected revision, and leaves the vendor domain/license, edition, member state and protected media untouched. Legacy installer branding is preserved and displayed escaped even if it predates new input rules. Repeating setup never resets an owner-changed name. Added unit, disposable SQL and one-package ZIP checks. The authenticated owner UI and real HTTP/backup regressions are the next development step; no live cPanel or VPS acceptance is implied.

---

## Legacy admin page-save form preserves navigation settings — 2026-11-21

An administrator's older browser tab opened before m17 may submit title/body/status without the newer menu fields. The page editor now passes null optional values to the revision-safe repository, preserving existing `show_in_menu` and `nav_position` rather than silently relisting a published unlisted page. Explicit malformed menu settings still fail validation; modern forms continue sending their checked/unchecked values. The real HTTP regression saves an unlisted page with a legacy-style form and verifies its invisible nav link and stored sort order survive. Publishing, protected media, member billing and the Lite/Pro installer are unchanged.

---

## Protected read-only page history preview — 2026-11-21

Owner/admin may now preview a specific saved page revision using a read-only `/admin/page/history?id=…&revision=…` URL. The version is selected by exact page ID and revision under the existing license, session, MFA and owner role checks. Preview renders escaped plain text only, with no private media, forced publication or live theme image; replies are `Cache-Control: private, no-store` and `X-Robots-Tag: noindex, nofollow`. Invalid/missing versions return 404, POST is 405 with valid session CSRF, and logged-out requests redirect before any private text loads. The editor links to previews beside draft-only restore forms; source snapshots remain immutable. SQL and real authenticated HTTP regressions cover these restrictions. This is not a creator publication, merchant billing or legal verification integration.

---

## m19 disposable database teardown ordering — 2026-11-21

The first m19 MariaDB run passed the real installation and upgrade checks but exposed an integration-fixture cleanup error: the new foreign-key-bound `ac_page_history` table was still present when dropping `ac_pages`. Both disposable SQL and authenticated HTTP cleanup lists now drop page history before the parent page table. Production customer database migrations or drop procedures are not changed. Rerun complete MySQL/MariaDB CI before claiming verified success.

---

## Private page revision history with draft-only restore (m19) — 2026-11-21

A repeatable additive m19 schema preserves page title/body, status, slug, menu visibility/order and revision snapshots in a local `ac_page_history` table. Existing installations backfill **only the current known state**; prior overwritten revisions cannot be reconstructed. Every subsequent page create/edit and private page duplication writes the snapshot in the same DB transaction, including Design Studio homepage edits through savepoints; if the snapshot fails the edit rolls back. The owner/admin editor lists at most 20 recent version summaries and permits a CSRF-protected, revision-checked restore of an earlier title/body. **Restoration always creates a new private draft** and never restores an earlier published state, URL slug or menu flag. The owner must separately publish again.

Site setup requires a verified backup before the additive migration; page edit routes stay unavailable until the marker is installed. Signed Lite/Pro source ZIP checks, unit/database, real authenticated HTTP, MySQL/MariaDB and encrypted backup/restore regressions cover version history, stale/replayed restores, private 404 after restore, and local recovery parity. No member entitlement, adult-media publishing, independent age/consent or merchant payment gate is enabled. Actual host rehearsals and independent release acceptance remain outstanding.

---

## Protected homepage route and unique active navigation — 2026-11-21

The site-local page repository now treats `home` as an immutable, reserved slug: the seeded homepage cannot be renamed, another page cannot claim `home`, and an unpublished duplicate cannot reuse it. Version-checked edits to the real homepage title, content, draft/published status and navigation remain supported. The owner editor shows its special slug read-only but the server enforces the restriction independently. Public pages and authenticated draft previews now mark active navigation by the route slug, never by a potentially duplicated title; at most one public-page link receives `aria-current="page"`. Unit, disposable MySQL/MariaDB and authenticated HTTP regressions cover denied mutations and duplicate-title links. Existing one-package Lite/Pro licenses, adult verification and payment release gates are unchanged.

---

## Visual preview of owner-edited homepage information tiles — 2026-11-21

The Design Studio preview now renders the same three safe information tiles as the public homepage, with live input listeners for each heading and description. JavaScript writes only textContent, never innerHTML; strict server-side UTF-8 validation and HTML escaping remain authoritative. No script/template execution or media upload is introduced. Unit checks and authenticated HTTP tests cover all six preview fields.

---

## m18 homepage-card encrypted restore parity — 2026-11-21

The disposable MySQL/MariaDB encrypted backup and fresh-database restore regression now records all six per-site homepage card fields, including safe escaped-text examples and the m18 schema marker. It asserts byte-for-byte value parity after restoring the existing .acfull archive, alongside creator feedback, private assets, license configuration, site pages and menu state. This is only test-environment recovery; real cPanel/VPS restoration and independent launch certification are still required.

---

## Owner-editable homepage information tiles (m18) — 2026-11-21

The existing three public homepage information tiles now use a site-local additive m18 Design Studio migration instead of uneditable promotional copy. Each card has a required bounded UTF-8 heading and body, validated and HTML-escaped by the public renderer. The authenticated Design Studio exposes six fields alongside the existing theme controls, with CSRF and homepage revision checks; a stale homepage save still rolls back all visual settings. Legacy programmatic saves that omit card fields preserve existing values. The original three texts migrate as defaults and one unified Lite/Pro source ZIP requires the schema.

This is non-explicit **public informational text** only, not a content publish button, paid membership grant, age/performer consent assertion or permission to serve private media. Local unit, MySQL/MariaDB, ZIP and HTTP tests cover persistence, validation and escaping. Real hosting and production release certification remain pending.

---

## Bounded local page search across saved drafts — development (2026-11-21)

The owner-only Admin → Pages view now supports literal title/slug search across saved pages, including drafts beyond the first 50 rows. The query is retained during keyset pagination and restricted to 80 valid UTF-8 bytes without control characters. Prepared SQL substring matching does not interpret wildcard characters. Search never changes publishing, private media, license, creator or membership permissions.

Disposable SQL and authenticated HTTP tests cover exact matches, invalid controls, full 51-result pagination and privacy. This is a local site-management feature, not an adult payment or compliance release gate.

---

## Safe per-site page duplication into unpublished drafts — 2026-11-21

Local owners/admins may now copy an existing, saved public-site plain-text page into a new **draft-only** page with a separately supplied lowercase slug. This uses the protected page editor's current session, role and CSRF checks, locks the source row and rejects a stale revision. The copy contains only the original safely escaped title/body, starts with revision 1 and an unlisted menu state, and cannot be publicly accessed until a separate owner publishing action. Copying leaves the original page, menu, protected media, member accounts and creator records unchanged.

Disposable SQL and authenticated HTTP tests check duplicate success, stale source, malformed slug, CSRF and public 404. This does **not** copy media, certify customer content, integrate payments or permit release of adult materials.

---

## Per-feature additive schema status in owner Site setup — 2026-11-21

The authenticated Site setup page now shows each local schema migration separately, including new page revisions and navigation, staff/MFA, creator review and feedback, member/email, design and moderation. A base page table no longer makes later migrations appear installed. GET remains read-only; the existing authenticated CSRF POST is still the only application path. A recorded schema marker is never presented as proof of age/performer consent, adult merchant approval, Pro workers or production security. Disposable HTTP checks verify missing-versus-installed display without running a real hosted update.

---

## Full HTTP regression for page listing beyond 50 — 2026-11-21

The disposable, confirm-gated HTTP fixture now creates 51 additional unpublished pages only after complete local site setup. It verifies a real authenticated owner sees Older pages on the first slice, reaches the original saved pages on the second slice, returns to the first page, and cannot publicly retrieve a fixture draft; forged zero cursors still fail with 422. The owner page view keeps the paging metadata separate from its per-row loop variable, so the Next link cannot be lost after rendering the table. No adult publishing or real hosted services are enabled.

---

## Unified source archive covers page editing migrations — 2026-11-21

The Lite/Pro source ZIP required-file inventory and reopened-archive regression now require PageRepository, PageRevisionSchema and PageNavigationSchema. A developer cannot build a seemingly complete release ZIP if either new additive page migration or the underlying page repository is absent. The archive still contains both edition descriptors, does not package customer secrets, and is not a signed production update or proof of deployment acceptance.

---

## Encrypted recovery regression for m16/m17 page data — 2026-11-21

The disposable MySQL/MariaDB full backup and empty-database restore test now covers the new page revision and navigation migrations. It backs up a published but unlisted page plus a versioned homepage, then checks exact restored row snapshots, migration markers and the distinction between published URLs and visible menu links. Existing creator feedback, media, license, installer and archive-integrity checks remain. This is local CI evidence, not independent real-host disaster recovery or adult-content production certification.

---

## Bounded page-management pagination — development (2026-11-21)

The site owner/admin public-page dashboard now uses 50-row ID keyset pages instead of silently hiding pages beyond a fixed 100-row list. The older-pages link is numeric and bound as a SQL parameter; invalid cursors receive HTTP 422 and never expose public or private content. A return-to-newest link keeps navigation simple. The underlying public website still serves only explicitly published, escaped plain-text pages; hiding a menu link does not unpublish a page. Existing shared-host Lite and VPS Pro software distribution and license selection are unchanged.

Disposable MySQL/MariaDB assertions create 51 additional saved drafts plus the homepage and an existing page, visit both slices and verify no duplicates or omissions. Real HTTP tests deny a malformed cursor. Page-list paging is local administration only, not an adult upload, verification, billing or production-readiness milestone.

---

## Owner-controlled public page navigation — m17 development (2026-11-21)

A repeatable, additive m17 migration adds local per-page menu visibility and a bounded 0–999 sort position. The authenticated Pages editor can hide an individual *published* page's navigation link or order visible links without changing its URL, text, membership access or publication state. Unlisted published pages remain accessible by direct URL—**menu hiding is not privacy**; setting a page to Draft is the way to unpublish it. The Home link remains fixed. Existing pages default to visible, sorted as before when assigned the default order, and sites not yet migrated retain their old published menu until local Site setup runs.

The Design Studio carries forward existing menu flags when saving homepage text and rejects stale page revisions. Both Lite and Pro share the same migration, installer and license key model. SQL and authenticated HTTP tests cover migration idempotency, unlisted/direct-access behavior and listing again. This is public plain-text navigation only; no private media/creator publishing, age/consent certification, merchant billing or production hosting release gate is opened.

---

## Optimistic public page and Design Studio revision protection — development (2026-11-21)

The repeatable additive m16 migration adds a monotonic `ac_pages.revision` integer, including for legacy pages. Owner/admin page edits require the revision displayed when the editor opened; the repository atomically increments it only if it still matches. A stale tab or missing revision cannot overwrite newer text, slug or draft/published status. Visual Design Studio also carries this revision and rolls back theme/image placement changes if the homepage text was edited since the form opened. Both interfaces ask to reload rather than silently lose updates. Install the new revision column via **Admin → Setup** after a verified backup; public pages continue rendering from the existing safe plain-text templates and only published records. Lite/Pro license entitlements, age/performer consent, protected media and payment release gates are unchanged.

Disposable SQL/HTTP regressions verify idempotent upgrades, stale-form denial, unchanged unpublished page privacy, Design Studio rollback and latest-revision success. Real cPanel/VPS, independent adult identity/consent providers, merchant billing and production certification remain incomplete.

---

## Local moderator text-review keyset paging — 2026-11-21

Added `CreatorDraftReview::queuePage(actor, after)` with 50 private text submissions/page, timestamp+ID stable ordering, bounded opaque URL-safe cursors and mandatory fresh role check. `queue()` remains a compatible first-page helper. The moderator `/admin/creator-review` shows a Next link and first-page navigation; malformed cursor produces an explicit 422. Additive m15 migration adds an indexed `(status, updated_at, id)` lookup for supported MySQL/MariaDB. SQL regression seeds 51 submitted plans across two local creators and verifies complete, duplicate-free coverage, invalid cursor denial and no public media. This remains a self-hosted text-review tool, not provider-approved adult content publishing.

---

## Private creator review feedback timeline (m15) — 2026-11-21

- Added repeatable `CreatorFeedbackSchema::migrate()` after m14, installing local `ac_creator_feedback_history` with unique (draft_id,submitted_revision), reviewer ID, decision, private feedback and UTC timestamp. Reviewer `CreatorDraftReview::decide()` now writes the feedback snapshot **inside the same transaction** as the draft decision and numeric event. No approve/publish or vendor-side SaaS.
- `CreatorFeedbackHistory::forMember()` exposes at most 100 latest local review decisions to the **active, email-confirmed owner of the local creator profile**; `forOwner()` permits only a currently active owner/admin with `members.manage` for that site-local creator, including after creator suspension. No moderator route exposes the full private timeline. Both views escape feedback; old feedback survives creator revisions without leaking into the numeric-only event log.
- `/admin/setup` now applies m15 after m14. Member creator page, local owner private plans page and moderator review page **fail closed with setup-required messages** until migration. Source ZIP requires the new classes. Unit, disposable MySQL/MariaDB, real protected HTTP and encrypted backup/restore tests were expanded. Run latest CI before claiming green; actual Lite cPanel/Pro VPS, independent identity/consent and payment integrations still block release.
- On an m14 → m15 upgrade, the current `changes`/`rejected` feedback is backfilled only if the last numeric draft event matches that decision and proves its reviewer; `submitted_revision` is the current draft revision minus one. The unique per-revision index prevents duplicate backfill on retries. Prior overwritten notes and data without a matching provenance event are never fabricated. New decisions are snapshotted atomically.

---

## Local creator encrypted disaster recovery regression — 2026-11-21

- Expanded the existing full `tests/mysql_backup_restore.php` integration fixture: after adding m9 email + m13 creator + m14 review migrations, the source site seeds an owner-provisioned local creator with an archived revised draft, submitted draft, rejected draft, escaped private reviewer feedback and numeric audit history. The unchanged `SiteBackup` implementation already captures all ordinary `ac_` InnoDB tables.
- After the encrypted `.acfull` archive is created, the disposable DB is wiped and restored into an empty target. The test compares the full owner-only creator snapshot, verified inbox flag, additive migration markers and private moderation queue and asserts that none of the creator plans leaked into `ac_content`.
- Full MySQL 8/MariaDB 10.11 CI must pass before claiming recovery acceptance. Real cPanel/VPS restore rehearsals, media files/consent, merchant billing and independent production release still remain incomplete.

---

## Reversible local creator planning archives — 2026-11-21

Added `LocalCreators::changeDraftArchive(memberId,draftId,revision,action)`, allowing only `private → archived → private` on an active local creator's **own** unsent text. It locks creator then draft, requires current revision, retains DB row and 50-plan slot, increments revision, emits numeric-only `archived`/`restored` draft events and creator action records; no public media, age, payment or consent state changes. `ownDrafts` and owner protected draft detail include `archived` status, while submitted/rejected/changes plans cannot be archived.

The member page has CSRF-protected archive/restore forms; archived plans are read-only until restored. SQL/HTTP tests cover denied cross-account archive, CSRF, stale revision, archived edit/submit denial, owner event visibility and retention without publication. External release gates remain incomplete.

---

## Owner-only numeric text-review history and setup guard — 2026-11-21

- `LocalCreators::privatePlansForOwner()` now returns the most recent 100 `ac_creator_draft_events` for the local creator through a foreign-key-bound query. `CreatorAdminController::drafts()` renders a bounded, escaped, no-store/noindex owner-only table with local actor/draft IDs, action and UTC timestamp; review feedback is not duplicated in the action log.
- The owner plan detail now explicitly checks m14 `CreatorReviewSchema::VERSION` and prompts the administrator to apply Site setup before attempting the review-event query. Existing owner/manager role enforcement stays intact and moderator access remains denied.
- Test assertions cover numeric event history (four-event revision/rejection sequence), owner visibility and duplicate-text avoidance. Full independent provider and real-host release acceptance is still open.

---

## Local creator text-plan withdrawal — 2026-11-21

- Added `CreatorDraftReview::withdraw(memberId,draftId,expectedRevision)` for currently `submitted` plans only. It locks the active site-local creator identity and owned draft, verifies matching optimistic revision, returns status to `private`, increments revision, clears obsolete feedback, and logs a numeric `withdrawn` event without deleting review history. Rejected or already-reviewed plans cannot be withdrawn and no owner/moderator can withdraw on behalf of another member through the member route.
- `/members/creator` now offers **Withdraw submitted text plan** and a status message, with existing CSRF and current-account gates. Added disposable MySQL/MariaDB and authenticated HTTP denial/replay/no-publish tests. No SaaS, age/consent certification, publishing or billing workflow was added.

---

## Private local creator text review — 2026-11-21

- Added `src/Creator/CreatorReviewSchema.php` with m14 additive `ac_creator_drafts.review_note` and `ac_creator_draft_events` (numeric actor/draft/action/timestamp only); it runs after the local creator migration in `/admin/setup`. Existing created drafts stay `status='private'`, public ac_content and media tables are unchanged.
- Added `CreatorDraftReview::submit()` and `::decide()`, locking active creator/member and draft rows, requiring the expected revision and only private submission / requested-changes or rejection. A moderator can **never approve** or publish. Notes are bounded, validated, escaped and stored only with the private draft, not the numeric-only event log. Resubmission must follow a saved edited private version.
- New `/admin/creator-review` under the regular role/MFA/CSRF/session gates, accessible to local owner/admin/moderator, with only submitted text in the private queue. `/members/creator` shows creator-only states and feedback, disallows submitted/rejected editing, and uses existing member CSRF. Owner read-only creator detail still shows retained text and review feedback, not a public gallery.
- Disposable MySQL/MariaDB, real HTTP and unit/ZIP regression tests cover status transitions, stale versions, XSS, disallowed review decisions, cross-creator access and no publication. **Check the latest CI after changes**; full release blockers (real age/consent/providers, media scanning, adult payments, host acceptance, independent signoff) remain open.

---

## Local creator name editing — 2026-11-21

Site owner/admin may now rename a local creator's display name (including suspended profiles) using a CSRF-protected, revision-checked `/admin/creators` action and `LocalCreators::rename()`. The operation locks local manager/profile records, audits only numeric IDs/action, and never alters member credentials, draft data, status or legal access. SQL/HTTP tests verify outdated revisions and moderator denial as well as escaped updated labels in the member creator workspace. This is locally controlled self-hosted functionality, not an application or SaaS identity.

---

## Local owner-only read-only creator planning review — 2026-11-21

Added `LocalCreators::privatePlansForOwner()` and authenticated `GET /admin/creators/drafts/ID`, with local `members.manage` role checks, bounded draft list, HTML-escaped titles/summaries, noindex/no-store, and no edit/publish methods. The manager's local creator list now links to private plans, including retained drafts after a creator is suspended. A moderator cannot view these plans, and other creators' member sessions cannot access them. Disposable MySQL and real authenticated HTTP tests check owner, moderator, stale/unknown IDs, method denial and suspended access. Still no SaaS, adult-media publishing, independent age/consent or commercial launch approval.

---

## Owner-managed creator planning — 2026-11-21

- After explicit user correction that Adult_Core is **self-hosted and not SaaS**, added `CreatorSchema` local tables, `LocalCreators` owner-only grant/suspend/restore operations and owner role checks. This is **not** a creator application or vendor authorization. It allows only email-confirmed local members to receive private text-planning tools, leaves the account `role='member'`, and never touches `ac_age_verifications`, `ac_content` or payment.
- `CreatorAdminController` provides `/admin/creators` with numeric-only audit and counts, and `MemberController` provides `/members/creator` with only personal drafts, escaped output, CSRF and optimistic version checks. Suspension denies access immediately but retains drafts. Existing session login (no per-change password) and one Lite/Pro installer remain unchanged.
- Added direct validation, disposable SQL and authenticated browser checks, updated release ZIP required files; verify latest GitHub Actions before calling tests green. Next milestones include locally managed creator uploads only after verified legal provider/consent, malware scanning, secure review/publishing and approved payments. See `docs/LOCAL_CREATORS.md`.

---

## Creator intake course correction — 2026-11-21

The user reiterated **self-hosted, not SaaS**. Two experimental creator-application commits (`813f9a5` and `08c7f8c`) were reverted with `9463c5e` to restore the previously green source tree. Do not build a mandatory platform-wide creator application or vendor-managed creator approval workflow. Any future creator tools are locally controlled by the owner/admin of each individual installed site, without shared creator tenant state, and still require distinct age/performer consent and merchant implementation before production use. The single source package, key-selected Lite/Pro licensing, independent hosting, and existing moderator controls remain intact.

---

## Persistent administrator cookies and session-scoped staff authorization — 2026-11-21

Administrator login now issues an opaque HttpOnly/SameSite=Strict session cookie with a bounded 7-day lifetime (Secure on HTTPS) backed by private PHP session storage; active authentication expires after 24 hours idle or seven days total, whichever comes first. Cookie data is only a random session identifier, **not** a password or an authorization grant beyond the server session. The cookie can survive browser restarts. Logout, account suspension/role checks and moderator epoch revocation continue to gate each request.

Manager-only staff actions no longer require the current password on each create/suspend/restore POST. A fresh password login unlocks a **30-minute sensitive staff window** in server session metadata; after expiry, `/admin/staff` shows a single CSRF-protected manager-password unlock form. After one valid re-verification, managers can perform multiple staff actions during the next 30 minutes without reentering that password. All routine mutations continue to require active authorized DB identity, CSRF and existing server-side role checks. Pro upgrade, MFA disable, other high-risk special operations keep their separate existing protections.

Tests cover cookie expiry/HttpOnly, recreated browser with cookie, idle/absolute expiry, initial and renewed step-up, invalid CSRF/password, no per-action password, and existing moderator credential-rotation/forced-first-login lifecycle. Keep the current MySQL/MariaDB GitHub Actions green before marking acceptance. No plaintext password goes into the cookie.

---

## Credential restoration and staff MFA-readiness tightening — 2026-11-21

- Restoring a suspended moderator now checks the chosen replacement password against the prior password hash, rejects reuse and locks the active manager's DB role row for each privileged transactional mutation. The current account revocation epoch is still rotated.
- `StaffRepository::moderators()` now LEFT JOINs MFA enrollment state **without selecting secrets**; `/admin/staff` shows Enrolled/Not enrolled status. Disposable SQL and real HTTP tests check that new staff begin without an authenticator assertion. The owner still must communicate credentials securely; no email identity verification or production compliance is inferred.
- Confirm the latest two-job MySQL/MariaDB CI run before using this build. External release gates remain open.

---

## Administrator-managed moderator accounts — 2026-11-21

- New `StaffSchema` adds `ac_staff_actions` and `ac_users.staff_session_epoch` via repeatable `/admin/setup` migration. `StaffRepository` permits manager-only create/suspend/restore of **moderator** accounts with private audit; self-password rotation now applies to every active privileged account and requires its current password. There is no manager role grant, account deletion or automatic invitation email.
- New `StaffController` at `/admin/staff` checks `members.manage`, CSRF, password step-up via existing `AdminAccounts`, bounded per-IP attempts, and never echoes credentials. Its sidebar is manager-only; moderators still see only Moderation and Account security. `MfaController::security()` supports a moderator changing their own password and then signs out. 
- Suspension, restoration and self-rotation all increment the epoch; `AdminController::currentAdmin()` denies pre-rotation moderator sessions even after restoration. `AdminSession::beginMfa()` stores the epoch at the password step and `MfaController::challenge()` checks it before consuming a factor, blocking stale MFA after restoration.
- Expanded unit/MySQL 8/MariaDB 10.11/browser integration tests, source ZIP mandatory-class inventory and cleanup; check latest CI on `main` before stating all green. See `docs/STAFF_MODERATION.md`.
- No email identity assertion, external age/performer consent, merchant billing, production creator publishing, actual cPanel/VPS deployment or independent release review has been completed.

---

## Disposable MariaDB 10.11 CI coverage — 2026-11-21

Added `mariadb_compat` to `.github/workflows/php-tests.yml` using the official MariaDB 10.11 service, PHP 8.3 and a temporary port 3307. It runs private media/billing replay, fresh Lite MySQL-style installation, real localhost authenticated HTTP, and encrypted backup/restore suites against a **disposable** MariaDB database. The existing MySQL 8 + Apache container job is unchanged. This may expose SQL incompatibilities; **check both workflow jobs on latest Actions before declaring success**. Actual cPanel and Pro VPS deployment, DNS/TLS, software license issuer acceptance, independent adult-content verification/payment and security release gates remain incomplete.

---

## Moderator private draft detail UI — 2026-11-21

- Added `ModerationRepository::privateDraftDetail(id)` returning bounded summary for only `visibility='private'` unpublished `draft/quarantined/rejected` records: image ID/MIME/review state (never storage keys), performer ID/status/timestamps cues (never evidence documents), and private audited action notes.
- `AdminController` dispatches `/admin/moderation/draft/ID` to `ModerationController::draftPage()` after current account session/MFA/license gates. The new action enforces `content.moderate`, GET-only, no-store/noindex and escaped HTML. Pending preview links are included ONLY for still-pending images on a still-pending private draft, and image bytes are independently guarded by the existing review endpoint.
- The moderation queue now links eligible private records to the detailed review page. Disposable MySQL and real authenticated HTTP tests check administrator + restricted moderator access, invalid IDs, rejected media review-link denial, no storage key leakage and logged-out denial. Verify new CI before claiming green. All external compliance and payment/hosting launch gates remain open.

---

## Moderator sign-in and least privilege — 2026-11-21

- Updated `RolePolicy` so an existing active `moderator` can enter the authenticated admin area but still lacks `admin.dashboard.view` and all site management/edition/license/package permissions. `AdminController` and MFA success route redirect moderators to `/admin/moderation`; `ModerationRepository::requireModerator()` accepts the current active moderator for actual private-only review actions.
- `Layout::admin()` now optionally accepts a server-supplied role and renders only Moderation + Account security for moderator sessions, omitting Pro and billing/site links. `MfaController::security()` allows each authenticated privileged user, including moderator, to manage their own MFA with step-up password/code protection.
- Added role boundary unit/UI checks, disposable MySQL moderator role/draft test, and real HTTP test with **separate admin and moderator cookie jars**, proving cross-role admin controls return 403. Test-only CLI `seed-moderator` does not create production account-management workflows.
- Moderators still cannot approve/publish media, issue paid entitlement, change license or perform actual legal consent verification. No staff invite/provisioning interface yet. Confirm CI on the latest commit before declaring complete.

---

## Privileged account active-state check — 2026-11-21

`AdminAccounts::verifyCredentials()` and `authorizedById()` now query only `status='active'` privileged users. This prevents suspended accounts from logging in or retaining previously established admin sessions; the existing `AdminController::currentAdmin()` revokes the session when its DB-backed identity disappears, and `MfaController` uses the same authorized lookup. `tests/mysql_install.php` checks both login/current authorization, and the real HTTP suite uses disposable CLI-only `suspend-owner`/`reactivate-owner` commands to verify session invalidation and fresh login. Verify the latest CI result before claiming green. Moderator-specific login provisioning/navigation remains unimplemented: `RolePolicy` does not currently grant moderator `admin.access`, and no role widening was performed.

---

## Member-scoped read-only subscription overview — 2026-11-21

- Added `src/Membership/MemberSubscriptionSummary.php` to display only the logged-in member's recorded subscription rows under `/members` after the membership schema migration. The controller obtains the member ID from its protected session, not HTTP input. Rows show tier name, recorded status, dates and inactive/active tier flag, with escaped output and explicit **no verified payment claim**. No billing action is enabled.
- Added direct escaping unit tests, SQL membership scoping tests and a real HTTP synthetic inactive-tier record fixture. The source is required by the unified release ZIP checks. Latest CI result must be verified on the current commit.
- No approved merchant checkout, real invoice/refund, lawful age/consent process, creator publishing, cPanel/VPS acceptance or independent security certification has been completed.

---

## Administrator saved page preview — 2026-11-21

- Added `/admin/page/preview?id=ID` through existing `AdminController` current-user, MFA, HTTPS/loopback, license and site-settings permission gates; `SiteAdminController` accepts GET only, requires an existing saved page and emits private no-store/noindex. The preview uses `Layout::site(..., adminPreview: true)` and an explicit nonlive banner, with existing safe theme and no private image exposure.
- Page list/editor provide preview links for saved IDs, but the public `/p/slug` route still serves only `PageRepository::published()`. Tests exercise draft public 404, escaped HTML, authenticated preview, logged-out refusal and read-only method behavior. Verify latest CI before declaring green.
- Existing Lite/Pro licensing and all independent payment, identity, performer consent, publishing and real hosting release gates remain outstanding.

---

## Private draft editing, single-image rejection and tier label admin — 2026-11-21

- Added `ModerationRepository::renameDraft()` with an expected-title concurrency check, `rejectDraftImage()` for one pending draft image (private bytes retained), and `assignDraftTier()` for future tier references only. Each checks current admin/moderator DB role and locked private/pending status, persists private audit history, and cannot approve/publish.
- `ModerationController` exposes authenticated CSRF-protected POST forms, safely escaped audit-history viewer, and named private-draft selectors. Confirmed HTTP/SQL test coverage includes invalid CSRF, stale state, XSS display, pending preview revocation and unrelated-image preservation.
- Added `src/Membership/TierCatalog.php` + `src/Http/TierController.php` at `/admin/tiers` for owner/admin catalog **label management only**. New labels are explicitly `is_active=0` and lack any activation, pricing, billing or entitlement grant action. Disabled labels can be assigned to drafts without changing `draft/private/pending`; the SQL test proves disabled tiers refuse even a synthetic active membership. Added tier unit tests, live authenticated HTTP controls and release ZIP class inclusion checks.
- Existing one-codebase license-key-selected Lite/Pro contract and every production release gate remain unchanged. CI on the latest commit must be independently verified; genuine CWP merchant/identity providers, public publishing, media antivirus/re-encoding, cPanel/VPS hosting and commercial signoff remain outstanding.

---

## Real Apache container preinstall smoke (not actual cPanel) — 2026-11-21

- `public/.htaccess` now denies unexpected direct PHP/script resources at the Apache layer, including nested `assets/index.php`, while preserving root `public/index.php` and existing rewrite/private-file guards. This prevents accidental public executable files from running even before installation.
- New `tests/apache_preinstall_smoke.py` creates a disposable copy of the source and runs it under official `php:8.3-apache` with `AllowOverride All`, `mod_rewrite` and a host-loopback ephemeral port. It checks installer GET, safe CSS, private path routing and refusal to execute synthetic test-only PHP scripts. The GitHub Actions job includes the test, which requires Docker on the runner. **Check the latest Actions run** before claiming success; the prior parent main was green at [run 44930838879](https://github.com/afterburn25/Adult_Core/actions/runs/44930838879).
- No actual cPanel/VPS, TLS or production Pro worker is claimed; all ten workstreams remain open.

---

## Private member-library keyset scanning — 2026-11-21

`MemberLibrary::visible()` now uses a bounded (5,000 total candidates per request), descending-ID keyset scan in 250-record batches; every result remains subject to `Entitlements::canView()` before returning titles or IDs. A real disposable MySQL fixture adds 260 newer unentitled entries ahead of an older authorized item, then verifies the authorized item remains visible and cleans up the synthetic entries. This corrects the former fixed top-250 cutoff but is not complete member-library pagination/large-site performance acceptance. Pending authentic age/performer consent/payment remain fail-closed. Check CI for the latest commit.

---

## Pro receipt status/timestamp integrity — 2026-11-21

`JobInbox` persists `mac` over the complete receipt using a domain-separated HMAC keyed by the already validated job secret. Existing signed original envelopes remain unchanged; receipt status, `received_at`, payload, envelope signature and their serialized field ordering must match the stored HMAC on idempotent reacceptance. Tampering, missing receipt MACs and legacy unsealed records fail closed; **do not silently delete old receipts or mark jobs completed**, and future worker status transitions require an authenticated atomic update contract. `tests/pro_release_tests.php` adds status/timestamp/missing-seal regressions. Verify the latest GitHub Actions result before claiming green. This does not run FFmpeg or close Pro hosting/streaming release gates.

---

## Metadata audit mode visibility — 2026-11-21

The private-media audit now includes `metadata_scan_enabled` in its text/JSON aggregate report. The default quick scan explicitly reports `false`; an operator using `--metadata` sees `true`. This prevents a zero metadata-rejection count in a **non-metadata** quick scan from being mistaken for verification. The bounded scan still refuses to certify truncated or risky data, and never outputs filenames, keys or private content. Unit/CI acceptance should be checked against the latest commit.

---

## Pro signed job inbox storage-path guard — 2026-11-21

`JobInbox::accept()` now checks the private `storage/` parent as well as `storage/pro-jobs/` for unsafe symlinks before creating a signed receipt. `tests/pro_release_tests.php` verifies a valid signed job cannot be redirected through a linked parent. No media worker, FFmpeg execution or streaming capability has been deployed; production Pro acceptance remains pending. **Verify the CI result on the latest commit.**

---

## Legacy media delivery safety and opt-in metadata audit — 2026-11-21

- `PrivateMedia::safeToServe()`, `DesignImages::safeToServe()` now recheck MIME, size and metadata policy on delivery; protected member media and moderator preview call the former after their independent authorization checks, and Design Studio asset serving calls the latter. Previously accepted unsafe legacy files cannot be served solely due to a positive DB status. The disposable synthetic gallery fixture was updated to a correctly encoded PNG.
- `PrivateMediaAudit::inspect(true)` and `php scripts/audit-private-media.php --metadata [--json]` report read-only aggregate metadata risk and fail nonzero when a file is rejected or 100-file/64-MiB limits truncate the inspection. Default `inspect()` retains existing fast path. No secrets, filenames, identity evidence, private paths or bytes are printed, and no auto-remediation or deletion is performed.
- `tests/mysql_private_media_audit.php` uses only disposable MySQL plus temporary paths and verifies safe images, metadata rejection, privacy-preserving counts, no deletion and scan truncation. **Check CI for the latest commits before calling this green.**
- Real adult-appropriate merchant/identity/consent providers, legal retention, approved publication decisions, video encoding, cPanel and Pro VPS deployment, and independent security/compliance review remain open. No software/payment launch.

---

## Image metadata intake and symlink storage hardening — 2026-11-21

- Added `src/Media/ImageMetadataPolicy.php`: a bounded reject-only PNG/JPEG/WebP container inspector. It refuses common EXIF/GPS/XMP/ICC, PNG text/unknown chunks, JPEG APP1+ and comment markers, WebP EXIF/XMP/animation and unsupported/malformed/trailing structures before uploading to private media. It does not transform or virus scan pixels.
- Integrated pre-move into `PrivateMedia::storeVerifiedImage()` and `DesignImages::inspect()`, covering both pending private draft images and optionally public homepage decorative cutouts. Upload UI explains metadata-free export requirement.
- Added dedicated PHP format tests, real authenticated multipart PNG metadata refusals for both upload routes and source ZIP packaging expectations. Metadata-rejection PHP/HTTP code/test commit `dc19549fb` passed [GitHub Actions 44929628103](https://github.com/afterburn25/Adult_Core/actions/runs/44929628103), and the Design Studio integration commit `48e14d487` passed [GitHub Actions 44929729980](https://github.com/afterburn25/Adult_Core/actions/runs/44929729980).
- Added symlink-parent checks to `PrivateMedia` and `DesignImages` storage access, with no deletion or migration; corresponding CI requires confirmation on the latest commit. **No real hosted environment, adult ID/consent contract, billing processor, approved publication decision or independent certification is complete.** All ten release gates remain open.

---

## Installer pre-issuer public layout refusal — 2026-11-21

`InstallService::install()` now checks the shared `HostInspector::inspect()` `public_docroot` capability before calling `LicenseManager::verifyForInstall()`; it refuses an unsafe public tree even when the domain/docroot path matches, with no network license request or MySQL setup. Edition selection still occurs only after verified Cajun Web Pro issuance; there is no Lite downgrade fallback. The direct HTTP issuer-boundary test now copies bundled routing files and injects an unexpected public `.phtml` file, confirming fail-closed refusal before issuer contact. This is local/CI assurance, not actual Lite cPanel or Pro VPS certification; **check the new CI result**.

---

## Shared installer/public-root layout guard — 2026-11-21

The installer host inspector and operator preflight share `src/Capability/PublicRootSafety.php` for read-only detection of public symlinks, unexpected executable/secret files, copied private application directories, scan-depth truncation and unreadable scans. `HostInspector::inspect()` now grants the already-required `public_docroot` capability only when the declared document root is the source `public/`, the bundled index/router/Apache guards are present and safe, and the public tree scan passes. This keeps the original license-selected Lite/Pro manifest semantics. The disposable installer-MySQL fixture now copies the real public routing files. Added regression checks for a correct docroot containing an unexpected executable, a copied private directory and broken Apache guard. These local checks cannot certify actual cPanel/Apache or VPS behavior, merchant/provider approval or production readiness; **verify CI on the resulting commit**.

---

## Source ZIP audit packaging correction — 2026-11-21

- The **read-only private media audit** was implemented and passed disposable MySQL [run 44895957609](https://github.com/afterburn25/Adult_Core/actions/runs/44895957609). To ship the CLI with the unified Lite/Pro source release, `scripts/build-release.php` and `tests/release_distribution_tests.php` were extended to require `src/Media/PrivateMediaAudit.php` and `scripts/audit-private-media.php`.
- The first release build **failed** because its historical blanket `str_contains($name, 'private')` filter accidentally dropped the safe source filename `audit-private-media.php`. Fixed at [`5c05f06bc`](https://github.com/afterburn25/Adult_Core/commit/5c05f06bc08163ba40c21d82ea4757f856672a85): the builder now excludes actual `private/` directory paths and secret file extensions but retains code filenames containing that word. This is not a customer privacy incident or runtime data change.
- As of this handoff edit, the corrected release ZIP and full CI are **still being verified** (see [run 44896136878](https://github.com/afterburn25/Adult_Core/actions/runs/44896136878)). Do not claim final `main` green until the associated GitHub Actions run completes with `success`.
- All ten production acceptance workstreams remain open. The audit is **read-only** and never authorizes media, deletes legal evidence, or certifies real hosting/merchant/provider approvals.

---

## Private galleries, pending administrator uploads/previews and storage integrity — 2026-11-21

- `src/Membership/MemberLibrary.php` now supports `/members/library/ID` read-only details for currently authorized galleries, showing only approved images and guarded `/media/ID` routes. The library does not leak unapproved titles, storage keys or media records. Missing/unauthorized gallery details respond with a uniform 404. Responsive layout, safety-report links and XSS escaping are tested. Real MySQL exercises draft/consent denial plus pending, cancelled, expired and renewed **synthetic** membership states.
- `src/Moderation/ModerationRepository.php::attachPrivateImage()` and `/admin/moderation` now stage actual HTTP-uploaded JPEG/PNG/WebP into **unpublished private drafts only**, with role/CSRF validation, 8 MiB limit, 8192px edge/32Mpx area bounds, max 40 pending images per draft, locked draft check, append-only audit and best-effort orphan cleanup on DB failure. All inserted `ac_media` records are `pending`, not approved/published.
- The authenticated `/admin/moderation/image/ID` GET-only preview permits an active admin/moderator to view only pending images in still-private unreviewed drafts, with non-cacheable binary headers and no storage key in rendered links. Rejection/quarantine/logout immediately blocks further preview access. Member-facing `/media/ID` independently remains denied for pending drafts, and verified consent revocation quarantines protected album access.
- `tests/mysql_http_auth.py` uses real multipart HTTP and a **disposable** MySQL/temp media fixture to check valid/invalid uploads, CSRF, pending states, role/session gated private preview, draft rejection, logout, binary delivery to properly entitled synthetic member and revocation. A test originally expected 404 after a pending member's media request, but `PrivateMediaController` correctly returns 403 and **revokes the pending session**. The test was reordered to check pending media after the verified test fixture without interrupting the member account lifecycle. Full [run 44895776560](https://github.com/afterburn25/Adult_Core/actions/runs/44895776560) passed on `bc8c9efc7`; later docs builds also passed.
- `src/Media/PrivateMediaAudit.php` and `scripts/audit-private-media.php --json` provide **read-only, aggregate-only** missing/orphan/symlink/invalid-size auditing of private media files and database references. No deletion, keys, evidence or path names in output. New `tests/mysql_private_media_audit.php` passed with disposable MySQL/temp files in [run 44895957609](https://github.com/afterburn25/Adult_Core/actions/runs/44895957609); the release ZIP requires the audit class and operator CLI. Later packaging/docs commits require separate green CI verification.
- Production launch still **blocked**: real CWP four-SKU products/staging payments and license renewal; legal adult identity/performer consent/record retention and actual verification provider; approved adult payment checkout and entitlements; an independently approved scanner and hosted first-publication/restoration acceptance; safe video/Pro streaming, executable add-ons, real shared-host/Pro VPS deployment/recovery and independent security/privacy/legal/accessibility acceptance. Only the **one** license-key-selected Lite/Pro package exists, not two distributions or SaaS.

---

## Ten-workstream follow-up — verification replay and release ZIP integrity — 2026-11-21

- The **one unified Lite/Pro source ZIP** remains license-key-selected. `scripts/build-release.php` now refuses an output destination in the source/public tree, checks that required runtime classes and both edition manifests are included, validates every archive write/closure and emits a SHA-256 checksum sidecar. `tests/release_distribution_tests.php` verifies the ZIP by reopening it, checksums, presence of required source files and exclusion of private customer config/cache/journals. The digest is **not a digital signature**; a trusted signed updater/rollback is still unimplemented.
- `VerificationRegistry::apply()` now treats a provider event ID as idempotent only when subject, claim type, decision, reference hash and timestamp match; conflicting reuse is rejected. Latest decision ordering now spans **all configured providers**, so changing providers cannot replay an older verification over a newer revocation. `tests/mysql_install.php` adds disposable MySQL positive/negative controls, without connecting a real provider.
- `PackageStore::previewUpdate()` and `/admin/packages` provide **read-only** compatibility preview for disabled installed data-only signed packages with the same identity, publisher, module license SKU, newer version and edition/dependencies. This never changes files or registry and cannot be misrepresented as finished update/rollback. Signed update preflight tests passed in [run 44888530913](https://github.com/afterburn25/Adult_Core/actions/runs/44888530913).
- The **entire PHP/HTTP/disposable MySQL and new ZipArchive distribution suite passed** [GitHub Actions run 44888846590](https://github.com/afterburn25/Adult_Core/actions/runs/44888846590) on code/test commit `41429a2aebcd9ce4ab6c51a7e41c1cd4801419af`. Subsequent operator-documentation commits require their own green CI confirmation.
- Ten release workstreams remain open in `ReleaseMilestones` and `ReleaseReadiness`. For owner-controlled tasks, see `docs/WORKSTREAM_ACCEPTANCE.md` and `afterburn25/Cajun_Web#399`. No real CWP pricing/license issuance/processor sandbox, age/identity/consent provider, adult content upload, live Pro video worker, production signed updater, real cPanel/VPS install or independent security/compliance signoff was performed.

---

## Ten workstreams — billing, member library, moderation, Pro receipts, signed ZIP preflight — 2026-11-21

- Work progressed on all ten requested launch tracks where repository-only work was possible. **Real owner-controlled merchant/verification provider accounts and actual shared/VPS hosting were not accessible and were not simulated as complete.** `docs/WORKSTREAM_ACCEPTANCE.md` and `php scripts/release-matrix.php --json` enumerate the exact ten open production release gates, with `ReleaseReadiness::blockers()` now using the same list. The JSON/CLI remains nonzero until independent external acceptance.
- **Billing foundation (#4):** `src/Billing/WebhookInbox.php` now rejects conflicting duplicate provider event IDs (different verified digest or event type), even though exact retries remain idempotent. `tests/mysql_billing_inbox.php` runs real disposable MySQL in CI; no adult-approved payment provider, charges, or subscription activation has been added.
- **Private membership and design (#5/#8):** `src/Membership/MemberLibrary.php`, `/members/library` and the member dashboard link render only titles passing `Entitlements::canView()` (age, email, moderation, consent, tier and payment predicates). Anonymous/pending members see no protected titles; no unverified adult media or upload route is exposed. Real MySQL and HTTP tests verify default denial and escaping.
- **Verification/moderation (#3):** the admin content queue now shows expected/recorded/evidenced performer count and explicitly labels local evidence as **not** independent publication approval. Actual contracted provider and lawful recordkeeping checks are still required.
- **Pro infrastructure (#6):** the job inbox stores the signed original job envelope and refuses same-ID different-payload replays, malformed on-disk jobs and changed signatures. It still only records jobs and never runs FFmpeg or shells.
- **Signed add-ons (#7):** `PackageStore::previewUpdate()` and a CSRF-protected `/admin/packages` form verify a proposed signed ZIP for the same disabled package, trusted publisher, same paid SKU, increasing semantic version, edition/host/dependencies. They **do not** mutate installed files, change the package registry, apply the update or provide rollback. Executable extension runtime remains out of scope.
- **Installer/host/ops (#1/#2/#9):** existing universal key-selected Lite/Pro installer, preflight, private deployment, encrypted backup and restore fixtures were retained. Actual staged four-SKU catalog/renewal/merchant payment, real cPanel/VPS and production disaster-recovery exercises remain open.
- **Release (#10):** existing `release-check.php` and new `release-matrix.php` both deny launch while any of ten workstreams is incomplete. Independent security/legal/age/consent/processor approval is still required. No public adult-content launch or production 1.0 claim.
- **Latest green development/test checkpoint:** signed-update preview UI/test commit `db7cb5f34` passed full [GitHub Actions run 44888530913](https://github.com/afterburn25/Adult_Core/actions/runs/44888530913), and package documentation `589c3dce9` passed [run 44888567380](https://github.com/afterburn25/Adult_Core/actions/runs/44888567380). Later roadmap/agent/handoff documentation commits need separate verification.

---

## Paid add-on activation recovery and admin repair UI — 2026-11-21

- `src/Licensing/ModuleLicenseManager.php` creates `storage/packages/module-licenses/.pending-MODULE_ID` using private 0600 atomic storage **before** updating either module license config or signed cache. Runtime `status()` refuses a positive cached grant while its pending marker exists or is a symlink, so an interrupted write cannot enable the module. An issuer-verified activation retry rewrites both private files and removes the marker **last**. Unexpected storage failure retains the marker. No raw key is stored in the marker.
- `src/Installer/InstallationGate.php::eligibleForBackup()` refuses snapshots while any paid module activation marker exists, and `SiteBackup::safePath()` excludes nested module-license `.pending-*` markers and `.lock` from portable encrypted archives.
- The authenticated `/admin/packages` page now offers **Repair paid module license** for enabled paid modules whose module entitlement is blocked. It submits an ordinary CSRF-protected `enable` action with a freshly entered key, retaining the enabled flag; the module key is never displayed. Disabled paid modules retain their regular Enable/key form. This UI does not authorize cross-edition or incompatible packages.
- `tests/package_tests.php` covers simulated interrupted activation, invalid positive cache, backup refusal/recovery, symlinked marker refusal without issuer request or receipt alteration, reactivation through `PackageStore::changeStatus`, and repair UI HTML rendering without a key leak. `tests/backup_tests.php` asserts nested journals/locks are excluded while regular paid-module receipt files remain included.
- Complete GitHub Actions [run 44886306977](https://github.com/afterburn25/Adult_Core/actions/runs/44886306977) **passed** on code/test commit [`f2e6b73a`](https://github.com/afterburn25/Adult_Core/commit/f2e6b73a4a7396204c87108dd88c4a0e0fcb1595), including the package/backup regression suite, HTTP checks and disposable MySQL. Follow-on documentation commits still require their own verification.
- This is a fail-closed recovery mechanism, **not** a two-file filesystem transaction. Keep issuer keys private; neither a live CWP paid add-on, real customer subscription, actual cPanel/Pro VPS install, nor independent adult/financial/privacy compliance release has been certified. CWP four-SKU and staging/billing tasks remain open at `afterburn25/Cajun_Web#399`.

---

## Paid add-on core-entitlement and private-storage security — 2026-11-21

- `src/Licensing/ModuleLicenseManager.php` now checks that a paid add-on has a **ready signed core installation** and a currently authorized core license, in addition to its own distinct module SKU license. A revoked core, interrupted core license update, incomplete install, interrupted edition upgrade, backup restore, or backup maintenance blocks paid module activation/runtime—even when the module's own signed cache is freshly positive. Local validated core cache and established bounded outage grace are respected, not bypassed.
- The module manager rejects symlinked storage parents, private module-license directories, `.lock` and output files. It checks known-unsafe targets **before sending a module key** to the CWP issuer, preflights config/cache together under lock, then rechecks the storage ancestry before writing.
- `tests/package_tests.php` now builds a signed local core fixture and checks core denial, pending operations, loss of signed marker, file/directory/lock symlinks, refusal before a module issuer request, and preservation of the opposite private file on a rejected update.
- The complete PHP/HTTP/disposable MySQL workflow passed [run 44881459776](https://github.com/afterburn25/Adult_Core/actions/runs/44881459776) on commit `7d4207d03` for the initial core/issuer checks. Later maintenance-state, storage preflight and ancestry-recheck commits require their **own green CI verification**; latest at this checkpoint is `2c44e26ea` ([GitHub Actions](https://github.com/afterburn25/Adult_Core/actions/runs/44881683563)), which was queued at handoff authoring.
- Do **not** claim real paid-module purchase, CWP merchant sandbox testing, production-safe activation or supported live cPanel/VPS hosting. Actual owner-controlled four-SKU catalog, staging licenses, recurring payment acceptance and real hosting checks are still open in `afterburn25/Cajun_Web#399`.

---

## Edition upgrade / license replacement concurrency hardening — 2026-11-21

- **Shared private file locks:** `EditionUpgrade::locked()` now acquires `.edition-upgrade.lock`, then `.license-update.lock`, then `.license-refresh.lock` (nonblocking). The same-edition `LicenseManager::replaceLicense()` and `LicenseUpdateRecovery::rollback()` already hold the last two in that order. This serializes migration/recovery, license replacement and signed-cache refresh writes, and refuses conflicting operations instead of racing private license files.
- Symlinked licensing lock targets now fail closed in `EditionUpgrade`, `LicenseManager` and CLI rollback. `LicenseManager::status()` refuses an unsafe lock even with a fresh cached positive license receipt.
- `tests/upgrade_tests.php` checks that an externally held update or refresh lock prevents edition recovery. `tests/license_update_recovery_tests.php` checks replacement, installed-site runtime and CLI rollback refusal for symlinked shared locks; no private cache or marker is silently bypassed.
- GitHub Actions [run 44875613275](https://github.com/afterburn25/Adult_Core/actions/runs/44875613275) **passed** for code/test commit [`456c83e`](https://github.com/afterburn25/Adult_Core/commit/456c83e471ec023246fe2b9ba2a2a87bd20c3606), covering PHP/unit/licensing/recovery/upgrade, HTTP smoke and disposable MySQL acceptance. Later documentation commits need their own verification.
- This is local/CI concurrency proof, not certification of a live hosting filesystem, actual Pro VPS workers, Cajun Web Pro staging issuance, or sandbox payments. All real licensing and installer acceptance prerequisites remain open.

---

## License recovery final hardening and backup test determinism — 2026-11-21

- `src/Licensing/LicenseUpdateRecovery.php` now refuses a recovery marker readable by group/other users, because its signed snapshot contains the previous customer's license key. A bad mode, symlink, corrupt signature or incompatible edition remains locked for operator investigation and CLI recovery only. Unit tests verify owner-only permissions, unsafe-marker refusal, valid rollback and preservation of a prior **denied** license receipt.
- `tests/http_smoke.py` verifies that `storage/.license-update-pending` blocks public, admin login, package manager and installer routes with HTTP 503. `InstallationGate::eligibleForBackup()` also refuses while pending; the `SiteBackup::safePath()` regression now explicitly excludes the snapshot from portable backups.
- An unrelated intermittent CI failure in `tests/backup_tests.php` occurred because it blindly replaced a random ciphertext character with `0`, which occasionally made **no change**. The test now deterministically flips an actual AES-GCM ciphertext byte and separately modifies a tag byte, verifying both reject on every run. No crypto or archive acceptance policy was weakened.
- Full GitHub Actions [run 44875312976](https://github.com/afterburn25/Adult_Core/actions/runs/44875312976) **passed** on commit [`7782eab`](https://github.com/afterburn25/Adult_Core/commit/7782eabfdb838cf5c874e54c0a3aeff48700a64c), including all new license-rollback tests, deterministic archive-integrity tests, HTTP integration and disposable MySQL.
- **External gates remain open:** real CWP product catalog and non-master staging keys, authorized merchant sandbox payments/renewals, shared-host cPanel setup and Pro VPS installer/agent deployment. Nothing in this change accessed production or a real customer license.

---

## Signed interrupted license replacement recovery — 2026-11-21

- **New CLI-only recovery:** `src/Licensing/LicenseUpdateRecovery.php` and `scripts/recover-license-update.php --rollback`. Same-edition license replacement now takes both `.license-update.lock` and `.license-refresh.lock`, stores a private HMAC-signed snapshot of the previous license identity and cache at `storage/.license-update-pending` **before** rewriting either private file, and unlinks the marker only after both updates finish.
- `InstallationGate::status()` reports `license_update_pending` and blocks the **entire website and admin**, with a console recovery message. A marker also blocks backups via `eligibleForBackup()`, new key-replacement calls and direct `LicenseManager::status()` refresh. Do not delete the marker by hand.
- The server-console rollback requires a valid installed signed edition and untampered snapshot. It restores the prior license config and signed cache, or restores a prior absence of cache, under both locks; malformed snapshots or symlinked targets leave the marker and site locked. It does not contact Cajun Web Pro or grant authority. Restored explicit **denial** remains denied.
- `tests/license_update_recovery_tests.php` exercises a successful replacement, simulated crash after a license-config update, marker lockout, signed rollback, tampering, wrong edition, symlinks, 0600 marker permissions, missing cache, denial-preserving rollback and refusal when no pending update exists. `tests/http_smoke.py` covers public/admin/installer 503 lockout. The new PHP recovery suite is required in `.github/workflows/php-tests.yml`.
- GitHub Actions [run 44875004750](https://github.com/afterburn25/Adult_Core/actions/runs/44875004750) **passed** on commit [`17885e68`](https://github.com/afterburn25/Adult_Core/commit/17885e68d4dff31b385830739af676bc69079240), including the recovery tests, offline CWP licensing, HTTP gate and disposable MySQL suite. Later doc-only commits require their own green CI check.
- This is fail-closed recovery, **not** a fully transactional two-file filesystem update, a live issued key, an actual payment renewal, or a real Lite shared-host/Pro VPS deployment. The Cajun Web Pro catalog, staging/merchant sandbox and real hosting acceptance prerequisites remain open in `afterburn25/Cajun_Web#399`.

---

## License replacement private-target preflight — 2026-11-21

- `LicenseManager::replaceLicense()` now validates both `config/license.php` and `storage/license-cache.json` destinations **under the update lock before writing either**. Existing nonregular, symlinked or unwritable destinations abort without attempting a partial license-key replacement.
- `tests/licensing_tests.php` injects symlinked cache and symlinked license-config paths to ensure replacement is refused and the original counterpart remains unchanged. This specifically guards common failure paths; the two filesystem writes are **not a true atomic transaction**, so an unexpected I/O failure mid-update still requires operator recovery.
- CI [run 44874337290](https://github.com/afterburn25/Adult_Core/actions/runs/44874337290) passed with cache-target regression coverage on commit `04e50a295`. Reconfirm CI on any later commits containing the additional config-target test.
- No live payment, hosted installation, or actual staging license is involved; owner-operated CWP product provisioning and real test environments remain required.

---

## Exhaustive Cajun Web Pro SKU staging audit — 2026-11-20

- The operator-only `scripts/audit-cwp-staging.php` still uses owner-approved, private staging keys and an HTTPS-allowlisted issuer; it never issues licenses or initiates billing.
- `CwpStagingAudit::run()` now makes **five** bounded read-only calls instead of three: the expected product/domain, **all three** other Adult_Core SKU/domain combinations, and the unregistered-domain negative control. A grant tied to a second SKU cannot falsely pass simply because a different competing SKU was the sole negative check.
- `checks.other_products` now reports a separate verdict for each other SKU; `api_calls` is 5. Any transient response for any of the five controls yields `inconclusive` (not `passed`).
- `tests/cwp_staging_audit_tests.php` checks all twelve unexpected second-grant pairs, every per-SKU transport failure, exact call count/order, negative domain, no private key in reports and existing CLI/endpoint protection.
- GitHub Actions [run 44872344387](https://github.com/afterburn25/Adult_Core/actions/runs/44872344387) **passed** on code/test commit [`1e788a8`](https://github.com/afterburn25/Adult_Core/commit/1e788a8db30248c50388d3610e9c4e3c36365f57). Documentation in `docs/CWP_STAGING_PREFLIGHT.md` and `docs/CWP_CATALOG_SETUP.md` has been updated. Because CWP's default per-IP allowance is ten/minute, avoid running this five-call probe concurrently or twice in one minute without accounting for other traffic.
- **Do not infer live acceptance.** The real Cajun Web Pro catalog, non-master staging licenses, merchant sandbox checkout/renewal/cancellation, and cPanel/Pro VPS deployments have still not been exercised or certified.

---

## Installation recovery and runtime Host-validation checkpoint — 2026-11-20

- The installation gate now treats a missing signed completion marker alongside any generated private app-key, database config, license config or license cache as **invalid partial installation**, not a fresh setup. A symlink or directory occupying the marker path is invalid; an app-key or database configuration symlink is also rejected. Normal license-repair entry points remain available when a valid installation marker exists and the license itself is missing.
- Unit tests in `tests/run.php` now cover orphaned private configuration, license cache, symlinked app secrets and unexpected directories at the marker path. `tests/http_smoke.py` verifies that removing the completion marker from an otherwise installed fixture locks all routes with the invalid-state message rather than offering the installer.
- GitHub Actions [run 44872012796](https://github.com/afterburn25/Adult_Core/actions/runs/44872012796) **passed** on code/test commit [`2e677bed`](https://github.com/afterburn25/Adult_Core/commit/2e677bed651559fcf1512c6f9777d43d30d6aaf4). Earlier intermediate commits failed because pre-existing HTTP assertions expected the obsolete “Installer missing” state; those assertions were corrected.
- The installed-site license manager now rejects nonnumeric, missing, zero, overflow and malformed HTTP Host ports instead of ignoring them when the hostname otherwise matches. It retains valid host+port and www/apex behavior. Unit tests cover successful normalized hosts and negative malformed hosts.
- GitHub Actions [run 44872112110](https://github.com/afterburn25/Adult_Core/actions/runs/44872112110) **passed** on runtime-host validation test commit [`e9387e6f`](https://github.com/afterburn25/Adult_Core/commit/e9387e6f332e5d08826c4919df0a2e2aa8c03d86).
- **Release still blocked** by real CWP catalog/merchant sandbox/issued staging keys, live cPanel and VPS installs, and independent security/compliance acceptance. No real customer system or payment authorization was accessed.

---

## Service-level installer input and HTTPS safeguards — 2026-11-20

- Fresh installation now calls `InstallInput::validateForService()` inside `InstallService::install()` after taking the installation lock and checking existing state, **before** any vendor request, capability probe or MySQL creation. This validates normalized password, identity, database host/port/name/user fields even if a caller bypasses the browser form. Browser password-confirmation remains a UI concern; the service receives a single password and an integer port.
- Direct web service calls also enforce HTTPS for non-loopback requests; local loopback fixtures are permitted. The normal browser controller retains its own separate HTTPS, CSRF and rate-limit checks.
- `tests/run.php` exercises accepted normalized service fields and rejects malicious DSN host, invalid database name/port/type, missing or short administrator credentials, and invalid license host.
- `tests/installer_service_http.py` uses an isolated PHP server plus a mock denying issuer to verify unsafe DSN and wrong host are rejected before issuer traffic, a simulated non-local insecure request is denied, and simulated HTTPS or localhost requests reach the denying issuer but never finish installation. The simulated `HTTPS=on` fixture **does not constitute a real TLS test**.
- GitHub Actions [run 44871465911](https://github.com/afterburn25/Adult_Core/actions/runs/44871465911) passed on commit [`58acec8`](https://github.com/afterburn25/Adult_Core/commit/58acec8a54629be95ec30cd9a4bf00a83e501c4a), including real disposable MySQL, HTTP and licensing tests. Confirm the workflow again for any later documentation commit.
- **Still open:** actual CWP four-SKU catalog setup, owner-issued staging keys and merchant-sandbox payment/renewal acceptance, real shared-host and Pro VPS installation tests, and independent security/compliance certification. No production payment or real customer-server claims.

---

## Latest installer licensing/hostname guard checkpoint — 2026-11-20

- The one-package installer still derives Lite/Pro **exclusively** from the Cajun Web Pro product-bound license key, never from the host or a posted edition.
- Browser `install/index.php` and the underlying `InstallService::install()` now independently reject a licensed-domain versus HTTP Host mismatch (including deceptive hostnames and invalid ports) **before** any vendor validation or MySQL schema write. CLI-only disposable integration fixtures have no HTTP host and remain separate.
- `tests/installer_service_http.py` starts a real local PHP HTTP server with a direct service-call fixture and mock-denying issuer. It verifies the wrong hostname is rejected without contacting the issuer or writing private installation state, while a matching hostname reaches the mock issuer but its denial still blocks installation. The test is mandatory in `.github/workflows/php-tests.yml`.
- GitHub Actions [run 44871138011](https://github.com/afterburn25/Adult_Core/actions/runs/44871138011) **passed** on commit [`38966381`](https://github.com/afterburn25/Adult_Core/commit/38966381e9a5a81b2be7a04bffde687a6b789a06), including the direct-service HTTP test, existing browser HTTP tests, disposable MySQL installation checks and licensing contract tests.
- This is **not** a real Cajun Web Pro key, a merchant sandbox, cPanel acceptance, or live Pro VPS certification. Real owner-controlled SKU setup, staging issuance/renewal, and Lite/Pro host deployment remain the unresolved release prerequisites tracked in `afterburn25/Cajun_Web#399`.

---

## Current staging-host HTTPS acceptance — 0.8.12-host-https-audit-dev (2026-11-20)

`src/Capability/DeploymentPreflight.php` remains local-only and the new `scripts/staging-host-audit.py` adds opt-in **remote HTTPS read-only** checks. It rejects private/IP targets and pins a verified public DNS answer; no redirect, response-body read, license key or payment calls. It compares preinstall/installed gate routes, public stylesheet, security headers and 10 private URL paths. `tests/staging_host_audit_tests.py` tests negative URL/DNS controls, invalid responses and a *local PHP HTTP* preinstall fixture (not live HTTPS certification). CI must run this in addition to the existing gates. Owner must still perform real shared-host and Pro VPS staging, Cajun Web Pro licensed activation/renewals and production compliance review. See `docs/STAGING_HOST_HTTP_ACCEPTANCE.md`.

## Latest checkpoint — 0.8.11-host-preflight-dev

Added nonmutating `DeploymentPreflight` and `scripts/deployment-preflight.php`: explicit actual absolute document root, operator-expected Lite/Pro, preinstall vs installed phase, safe text or JSON statuses, unexpected public executable/symlink/private tree guards, authenticated Pro loopback capability and locally signed installed license edition matching. The key still selects edition at installation, not script switches. Added fixture and real local Pro demo handshake/negative token tests; included in CI. No actual host, production Pro worker or CWP paid subscription sandbox was accessed or certified. Read `docs/DEPLOYMENT_PREFLIGHT.md` and test real cPanel/VPS independently. Verify GitHub CI before claiming external acceptance.

## Latest continuation — 0.8.10-cwp-staging-dev

Added `src/Licensing/CwpStagingAudit.php` and CLI `scripts/audit-cwp-staging.php` for an operator-authorized, **read-only** three-check probe against an already-issued staging license. Key is input from a private Unix file outside repo, never argv/output; endpoints constrained to HTTPS Cajun Web Pro domain with opt-in for main host. `tests/cwp_staging_audit_tests.php` is offline, and CI retains existing MySQL tests. This does NOT provision any license product or test actual merchant transactions. See `docs/CWP_STAGING_PREFLIGHT.md`. Next actual gate is owner-controlled staging catalog and merchant sandbox, plus host recovery drills.

## Latest checkpoint — 0.8.9-backup-ops-dev (verified copy + maintenance)

`src/Backup/{BackupVerifier,BackupVault}.php`, `scripts/{verify-backup,ship-backup,backup-job}.php` and `tests/backup_vault_tests.php` extend v0.8.8 encrypted portable recovery. Existing archive format and fresh-empty-target restore semantics stay unchanged. Job must only run after operator actually pauses web/database writes, uploads and Pro workers; `storage/.backup-maintenance` blocks new site/admin HTTP, but not previously admitted PHP requests. Only recognizable older archives that successfully verify are removed after the latest private vault copy is verified. No cloud transfer, hosted cPanel/VPS drills, safe production automated quiescence, CWP real merchant sandbox, age/consent approvals or 1.0 certification is implied. Check GitHub MySQL integration CI before claiming a verified source. Read `docs/BACKUP_OPERATIONS.md`.

---

## Current implementation handoff — 0.8.8-backup-dev (portable encrypted disaster recovery)

`src/Backup/StreamArchive.php` is a versioned AES-256-GCM streaming record envelope with per-archive HKDF, monotonic sequence and authenticated end marker. `src/Backup/SiteBackup.php` strictly whitelists private paths, stores InnoDB schema/rows and private files, authenticates and stages all recoverable files before writing to an EMPTY new database, and leaves `storage/.backup-restore-pending` to lock HTTP on partial DB restore. `scripts/backup-site.php` and `scripts/restore-site.php` are CLI-only and accept a separate offline 32-byte key; target DB config is provided separately and must remain untouched. `install/` remains until manual removal after operator verification. Existing legacy `.acbak` is unchanged. CI must include `tests/backup_tests.php` and `tests/mysql_backup_restore.php` (disposable real MySQL). **Not production ready** until independent shared-host + Pro VPS restore drills, external backups/PITR and security acceptance. Read `docs/PORTABLE_BACKUP_RECOVERY.md`.


---

# Current handoff — Administrator MFA (0.8.7-mfa-dev)

Implementation extends the published 0.8.6.7 subscription HTTP-contract milestone in `afterburn25/Adult_Core`. New `src/Auth/{Totp,AdminMfa,AdminMfaSchema}.php` and `src/Http/MfaController.php` implement optional but enforcement-persistent admin MFA. Login checks `AdminMfa::enabledFor()` only after verifying password and starts a 5-minute challenge session if enabled; login never calls `authenticate()` before a valid second factor. `/admin/security` requires role permission, CSRF and password reauthentication. Rate-limited TOTP/recovery consumption runs in a MySQL row-lock transaction. `/admin/setup` migrates older installs; `Schema::create` creates MFA table for fresh installs. Recovery codes are displayed only once; private key is required to recover encrypted secrets. See `docs/ADMIN_MFA.md` for deployment controls. CI and exact GitHub result must be checked after publishing. Do not claim license billing, backups or production acceptance completed.

---

# 0.8.6.7 continuation — HTTP subscription contract simulation (2026-11-20)

Added `tests/cwp_subscription_contract.py` plus CLI-only fixture `tests/fixtures/cwp_subscription_client.php`, CI step and `docs/SUBSCRIPTION_ACTIVATION_TESTING.md`. Four separate CWP SKU products remain the sole source of edition/term; no new installer, local license minting or payment system. Covers initial paid-through activation, expiry, renewal recovery, confirmed revocation, wrong domain, vendor outages, outage grace expiration and verified domain move via actual PHP licensing classes over loopback HTTP. **Important:** CWP real products, prices, invoice settlement, recurring charges and issuance are still untested and unprovisioned. Do not call this end-to-end *live billing*. Admin warning: swapping a key does not cancel auto-renewal. Keep `install/` physical cleanup requirement; no public adult content or unverified payment activation. Run all CI and check published result before claiming GitHub verification.

## Latest milestone — 0.8.6.6-license-health-dev (2026-11-20)

One installer and the four existing exact Lite/Pro × once/month SKUs remain unchanged. `src/Licensing/LicenseManager.php` allows a privileged forced check while respecting the same signed vendor receipt and fail-closed domain/edition guard. `/admin/license` has two separate CSRF POST actions: `check` revalidates without revealing the key; `replace` keeps the existing same-edition restriction. Only `site.settings.manage` may POST; GET remains protected by dashboard access. Display the issuer's last response separately from effective outage-grace access. Tests: `tests/licensing_tests.php`, `tests/mysql_http_auth.py`, all established CI. Cajun Web Pro catalog pricing, publication, staging issuance and real subscription lifecycle remain unverified, owner-controlled follow-up; follow `docs/CWP_CATALOG_SETUP.md` and Cajun_Web #399. No production billing or adult-content release gates cleared.

## Current handoff — 0.8.6.5-upgrade-dev in-place Lite → Pro (2026-11-20)

**Repository:** `afterburn25/Adult_Core`, branch `main`. Added `src/Licensing/EditionUpgrade.php`, `scripts/recover-edition-upgrade.php`, admin `/admin/upgrade`, maintenance sentinel in `InstallationGate`, operator docs `docs/LITE_TO_PRO_UPGRADE.md`, unit and disposable-MySQL fault-injection tests. **One installer, no second database/software.** Existing signed Lite marker + DB must agree. Pro one-time/month SKU must validate for same domain, and a real Pro agent/capability check is required on production. Step-up password, CSRF, rate limit and explicit external backup acknowledgement protect the browser action. DB edition metadata and private vendor key/cache/HMAC marker change in place, retaining installed_at and all member/page/theme/media records. A private, MAC-authenticated snapshot covers only three metadata files. Crash sentinel blocks all HTTP requests; operator CLI `php scripts/recover-edition-upgrade.php --rollback` restores original Lite metadata if the upgrade is interrupted. If rollback fails, keep the gate locked and restore a separately tested external backup. **Local/disposable CI doubles do not establish real Pro agent, paid subscription or production certification.** Do not advertise video streaming as enabled. Verify entire CI on exact published GitHub commit, then document result.

## Session handoff — edition-bound monthly licensing (2026-11-20)

Version `0.8.6.4-license-dev`: **one installable software**, key-selects Lite/Pro and either one-time or monthly term via Cajun Web Pro's four separate product SKUs. Pro eligibility is independently enforced from verified host capabilities; cross-edition license replacement is blocked until safe migration is implemented. Paid static add-ons may declare signed `license_sku` and require a distinct vendor key before enabling; runtime eligibility rechecks signed entitlement caches. Lite admin displays disabled Pro-only features with **Pro Version Only** and an upgrade link to https://cajunwebpro.com (placeholder). No customer payment or live license issuance was performed. The earlier single SKU is retired for new installs; existing installations require a matching replacement key. Operator must register catalog offerings and test actual monthly billing externally. Details: `docs/CAJUN_WEB_PRO_LICENSING.md`. Release 1.0 still blocked by production compliance, payment, streaming and security gates.

# Handoff — Cajun Web Pro mandatory product licensing (0.8.6.3-license-dev)

- Inspected the **actual** `afterburn25/Cajun_Web` default branch: `site/api/validate.php`, `site/api/handlers/license.php`, `site/app/licenses/service.php`, `site/app/licenses/software_grants.php` and owner licensing documentation. Product-bound POST requires `license_key`, canonical `domain` and exact `product_id`; HTTP200 `authorized:false` is definitive denial, all non-200 replies are inconclusive. `version` is optional and is omitted until `SOFTWARE-ADULT-CORE` is registered and released. The target product was NOT found in source search.
- Added `src/Licensing/CajunWebClient.php`, `LicenseState.php`, `LicenseManager.php`. Browser installer now requires a key/domain, validates remotely before MySQL creation, writes owner-only `config/license.php` and a signed cache **before** the existing signed completion marker. `public/index.php` enforces runtime license before all regular routes, with hourly positive cache, 72h temporary-outage grace and immediate explicit-denial lock. `/admin/login`, `/admin/logout` and authenticated `/admin/license` remain available while locked; authenticated repair validates remotely again and stores state privately.
- Test doubles are **in-process only**: tests/licensing_tests.php, tests/mysql_install.php and tests/mysql_http_fixture.php simulate Cajun Web Pro without a real key or live charge. GitHub CI must verify MySQL/browser integration after publication. Never claim real Cajun Web Pro hosted activation, SKU provisioning or production readiness without external acceptance.
- Next: create `SOFTWARE-ADULT-CORE` as a software-family catalog product in Cajun Web Pro and publish a release; issue staging license and register hostname; verify hosted activation/revocation/timeouts; establish edition-specific licensing terms and version-based update rights.
- Keep `config/license.php` excluded from Git/ZIP, `storage/license-cache.json` excluded by the storage ignore, installation cleanup gate first, and developer suite tests green. Never add a second license generator/database to Adult_Core.

---

# Immediate handoff — 0.8.6.2-design-dev live drag-and-resize (2026-11-20)

Target `afterburn25/Adult_Core`, self-hosted Lite shared hosting / Pro verified VPS (not SaaS). Four built-in themes retained unchanged; **no new themes created**. This change adds `src/Design/CutoutPlacement.php` with validated 0–100 X/Y and 20–100 width, additive migration `m12_cutout_placement_v1`, new controls in `DesignController.php`, live pointer/touch/keyboard manipulation in `public/assets/design-editor.js`, positioned image CSS in `style.css`, persistent repository coordinates and matching public `design.css` output. `Layout::site` nests approved public hero art in a `cutout-positioner`. CSS and JavaScript require no CDN, inline scripts or executable plugin install.

**Deployment:** back up site DB, apply `/admin/setup`; until M12 is present `/admin/design` fails closed with a setup link. Existing M11 and selected cutouts remain private/public subject to original approval controls. No change to public web root or mandatory removal of `install/`.

**Tests:** PHP core/security/UI/design suites, Python HTTP smoke, PHP lint and Node JS syntax. Real MySQL CI integration verifies migration twice, saved X/Y/Width, invalid POST rejection, and public `design.css` values on a disposable database. Chromium interaction tests were run locally using a static fixture with the actual shipping CSS/JS; these test the pointer and slider UX without requiring authentication or MySQL. Record the actual CI outcome and commit SHA after publishing; do not claim CI passed until verified.

**Not implemented:** production member billing/media verification/Pro streaming, MFA, backup/restore certification, automatic background removal or arbitrary page-wide layering. Remain development-only.

---

# 0.8.6.1-design-dev theme-design maintenance

The four original `ThemeCatalog::THEMES` keys remain unchanged: `noir-gold`, `velvet-plum`, `midnight-teal`, `rose-ivory`. The studio has a clearly labelled no-cutout state and editable empty picture slot; it does **not** seed any model photos or change the existing CSS layouts. No schema migration is added. Separate edited concept previews (4 individual PNGs plus original references) are packaged outside the runtime ZIP, since gallery photographs in concept art are illustrative and unverified for public deployment. The runtime currently saves a single global selected hero image. Run `php tests/design_tests.php`, all prior unit/HTTP smoke checks and CI after publishing. See `docs/DESIGN_STUDIO.md`. Production blockers remain unchanged.

**Verified 0.8.6-design-dev CI:** [run 44826489627](https://github.com/afterburn25/Adult_Core/actions/runs/44826489627) passed PHP 8.3 lint/unit/security tests, disposable MySQL installation and authenticated browser checks (including real PNG upload and private/public decorative-image gating) for source commit [`c427cf9`](https://github.com/afterburn25/Adult_Core/commit/c427cf957a132749555cf5f777419b024cf240b6). Apache/cPanel production deployment, real adult verification, payments and streaming are NOT certified.

# Development server routing note

Run `php -S 127.0.0.1:8080 -t public public/router.php` for local tests. PHP's default static handling may return 404 for `/design.css`, so `tests/mysql_http_auth.py` and HTTP smoke tests now use this explicit router. Apache uses `public/.htaccess`; dynamic asset URLs must never bypass `public/index.php`.

# Current handoff — 0.8.6-design-dev Visual Design Studio

Target `afterburn25/Adult_Core`, **self-hosted** Lite (shared hosting) / Pro (verified VPS); **NOT** SaaS. Complete and manually remove top-level `install/` before any route unlocks. Only `public/` is web-exposed.

- Added `src/Design/{ThemeCatalog,DesignSchema,DesignRepository,DesignImages}.php`, `src/Http/DesignController.php`, `public/assets/design-editor.js`, new `public/assets/style.css` layout variants and `/design.css` / `/design/asset/{id}` routes. `/admin/setup` applies the additive `m11_visual_design_v1` migration. Admin `/admin/design` is gated by existing authentication, `site.settings.manage`, HTTPS and CSRF; uploads land in private `storage/design-assets/`.
- Four audited layouts and their palettes, custom validated accent, live homepage title/body plaintext edits, image choice and left/right/size placement. For now only homepage gets inline preview; additional pages use `/admin/page`. Automatic image background removal and drag-and-drop blocks remain future work.
- Public design assets only appear when explicitly public-safe, selected in settings, and home page is published. No real adult content or identity documents may be stored here. This declaration does not replace independent age/consent review. Signed third-party packages still CSS/data-only.
- Run PHP tests, `tests/design_tests.php`, HTTP smoke, disposable-MySQL integration (CI), browser visual review and the entire security suite. Record a **verified** GitHub commit / CI run, never assume a local artifact was pushed.
- Remaining blockers: administrator MFA, independent age/consent provider, adult media approval, approved payments, Pro video, signed updates/complete restore, host and security audit. **Not a production release.** See `docs/DESIGN_STUDIO.md`, `docs/SECURITY.md` and `docs/RELEASE_GATES.md`.

---

**0.8.5-ui-dev CI verification:** GitHub Actions [run 44777593038](https://github.com/afterburn25/Adult_Core/actions/runs/44777593038) passed PHP lint, all local-style UI tests and disposable-MySQL installer/admin/member browser integration checks for source commit [`f886e8684fa8be5c39ea953ff2c1373ea09bd937`](https://github.com/afterburn25/Adult_Core/commit/f886e8684fa8be5c39ea953ff2c1373ea09bd937). Production cPanel/VPS and security/compliance verification remain outstanding.

# Immediate handoff — 0.8.5-ui-dev (premium UI refresh)

**Repository:** afterburn25/Adult_Core; **edition model unchanged:** self-hosted Lite shared hosting and Pro verified VPS, not SaaS. **Status:** Development-only; no real adult media publishing, payment settlement or production Pro video.

**Implemented:** `src/UI/Layout.php` standardizes public, member, guest admin and authenticated admin shells. `src/UI/Dashboard.php` builds admin overview from existing authenticated session and MySQL-sourced metrics. `public/assets/style.css` adds premium dark design tokens, editorial hero/abstract CSS art, sidebar nav, form/editor/table layouts, mobile breakpoints, reduced-motion and focus behavior. `src/Website/PublicSite.php` loads and escapes the configured site name; `src/Http/{AdminController,SiteAdminController,ModerationController,MemberController}.php` delegate rendering to shared layouts. Routes, access gates, CSRF, DB schema and permissions are unchanged.

**Test:** `php tests/ui_tests.php`, all prior PHP/HTTP suites and PHP lint. CI definition includes UI tests; record actual GitHub run after publishing. The screenshots are generated with hard-coded **sample content only**, from production HTML generator methods, outside the web root—not live MySQL or authenticated browser screens.

**Next:** administrator MFA, accessible visual QA with real data on a disposable Apache/cPanel HTTPS deployment, complete publishing/verification and billing/Pro/release blockers. Avoid falsely claiming this UI refresh fulfills production 1.0. Keep manual installer-folder deletion gate and `public/` web root.

---

# Current handoff — 0.8.4-dev

`afterburn25/Adult_Core`: self-hosted Lite/shared + Pro/verified VPS. Not SaaS. This increment builds on 0.8.3-dev email ownership. **MISSING:** certified verification provider, performer consent release, production content uploads, payments, video worker, admin MFA, full restore/updater, cPanel audit.

**New:** `src/Member/{PasswordRecovery,PasswordRecoverySchema}.php`, `/members/recover`, `/members/recover/reset`, `EmailDelivery::sendPasswordReset`, per-user `session_generation` in `ac_member_password_resets`, enforced by `MemberController::member()` AND `PrivateMediaController`. Session generation invalidated on password reset; all pending accounts remain pending. `SiteAdminController::setup` migrates schema. Fixture and disposable MySQL/HTTP tests cover expiry, rate limits, replay, neutral responses, password hash changes, stale sessions. Read `docs/PASSWORD_RECOVERY.md`.

**Deployment:** back up DB; apply `/admin/setup` additive migration on a disposable test site before member routes work. Keep private `config/email.php` outside Git; mail() delivery remains unverified. Required root `install/` folder deletion gate unchanged. No direct public storage. All public adult uploads remain disabled.

**Next:** verify exact GitHub commit CI; test real Apache/cPanel and mail service on approved shared host; implement independent identity-provider integration, administrative MFA and trustworthy consent record review, then checkout and Pro services. Do not label 1.0 ready.

---

# Latest handoff — 0.8.3-dev (2026-11-20)

**Codebase:** `afterburn25/Adult_Core` (independently installed Lite shared hosting / Pro provisioned VPS, not SaaS). **Development only: NOT 1.0.**

- Member email ownership: `src/Member/{MemberEmailSchema,EmailConfirmations,EmailDelivery}.php`, opt-in `config/email.example.php`, browser `/members/email` and `/members/email/confirm`. Form uses GET preview and CSRF-protected POST, SHA-256 token hashes, 30m TTL, 5m resend cooldown, replays rejected. Registration stays pending, neither age nor identity verified. Mail delivery is optional and untested on real hosting.
- Additive migration `m9_member_email_v1` runs under `/admin/setup` after a backup; `Entitlements::canView` now requires email confirmation for members. Existing users without proof remain denied.
- Tests: local PHP/HTTP, `tests/mysql_install.php` email replay/expiry/cooldown, `tests/mysql_http_auth.py` browser confirmation using disposable **test-only** CLI token issuer. Check CI after the GitHub publish and record run result.
- Unchanged non-negotiables: remove `install/` manually to unlock site; protect public web root; signed add-on Lite/Pro compatibility; verification provider disabled by default; no adult content approval/publication; no payment or Pro streaming; `ReleaseReadiness` continues blocking 1.0.
- Next: replace generic verification HMAC scaffold with contracted provider adapter and verified subject binding, secure performer evidence retention and release procedures, admin MFA/recovery, payment onboarding, Pro worker, signed restores/updates and real cPanel/VPS certification.
- Read `docs/EMAIL_CONFIRMATION.md`, `docs/VERIFICATION.md`, `docs/RELEASE_GATES.md`, `docs/ROADMAP.md`, `AGENTS.md` and preceding handoffs below.

---

# Latest handoff — 0.8.2-dev (2026-11-20)

Worktree target: `afterburn25/Adult_Core`, self-hosted Lite/Pro, NOT SaaS. This build must **NOT** be labeled 1.0 or used with real adult media/payments.

Read `docs/VERIFICATION.md`, `docs/BACKUPS_AND_UPDATES.md`, `docs/MODERATION.md`, `docs/RELEASE_GATES.md` before extending these features.

- Added verification webhook scaffold disabled by default (`config/verification.example.php`); signatures use 32+ byte secret, five-minute time window, 24h event recency, idempotent provider-event receipt, same-subject monotonic ordering. `VerificationSchema` must be applied at `/admin/setup`. An actual provider-specific signed adapter and provider approval are NOT present.
- A signed third-party member-age receipt creates/revokes age records but never activates pending members; performer receipts reset status to pending and quarantine formerly published content. m25 later adds separate owner/admin human review and first publication without allowing callbacks to self-approve. `expected_performers=0` denies access when consent is required; pending roster can be declared from admin moderation (1–20 unique records), each still needs independent verification and legal review.
- Added limited private AES-GCM snapshot codec, CLI-only small-database export and signed release manifest verifier. No media backup, full restore, updater or rollback yet.
- Tests: `php tests/run.php`, `php tests/package_tests.php`, `php tests/advanced_tests.php`, `php tests/site_member_tests.php`, `php tests/pro_release_tests.php`, `php tests/moderation_tests.php`, `php tests/verification_tests.php`, `php tests/release_security_tests.php`, `python3 tests/http_smoke.py`; `tests/mysql_install.php` and `tests/mysql_http_auth.py` run only with **disposable** MySQL in GitHub CI. Record actual CI status after publication.
- Non-negotiable: install folder must be manually deleted before any website/admin access; no trusted code autoexec; add-on edition compatibility is fail-closed; do not change `ReleaseReadiness::productionReady()` to bypass unresolved gates.
- NEXT: independently audited provider adapter, binding performer consent to media, member email confirmation and MFA, legal review, real private uploads with safe moderation, approved billing, Pro worker, complete encrypted restore and versioned updates, actual cPanel and VPS tests.

---

# Latest handoff — 0.8.1-dev (2026-11-20)

Repository `afterburn25/Adult_Core` is self-hosted Lite/Pro, NOT SaaS. This continuation adds `/admin/moderation`, `/members/report`, `src/Moderation/{ModerationSchema,ModerationRepository}.php`, a reasoned audit trail, content quarantine/rejection, default-deny open-report entitlement check, and tests. The only supported next step for database upgrades is `/admin/setup` **after a backup**. Re-running it installs the new moderation schema.

**Very important:** no publish/approve endpoint, media upload UI, external age verification, complete performer consent review, adult payment processor, real Pro streaming or signed update/backup exists. Do not launch paid/adult content. `ac_moderation_actions` must be dropped before `ac_content` in disposable test cleanup. `tests/mysql_install.php` and `tests/mysql_http_auth.py` now exercise moderation/reporting in GitHub CI; local PHP environment lacks `pdo_mysql`. Check the latest GitHub CI result before saying these pass.

Next priorities: implement external age/identity and performer-consent verification interfaces; introduce safe evidence capture outside ordinary report notes; email verification and rate limiting for abuse, appeal and takedown processes; member and administrator MFA; then consider restricted-media publishing only after verification and security review. Continue to preserve installation folder cleanup gate and Lite/Pro compatibility. See `docs/MODERATION.md`, `docs/ROADMAP.md`, `docs/RELEASE_GATES.md` and `AGENTS.md`.

---

# CURRENT HANDOFF — v0.8.0-dev / 2026-11-20

**Repository:** `afterburn25/Adult_Core`. **Target:** independently installed Lite (shared hosting) and Pro (verified VPS). **NEVER SaaS.**

The latest changes are from the 0.6–1.0 development request, but **0.9, Pro runtime and production 1.0 are NOT complete**.

## Current additions

- `src/Website/{SiteSchema,PageRepository,PublicSite}.php`, `src/Http/SiteAdminController.php` and admin routes: additive schema, safe published plain-text pages, homepage, signed CSS styling, edit/publish tools.
- `src/Member/{MemberSchema,MemberAccounts,MemberSession}.php` and `src/Http/MemberController.php`: registration/login with rate limiting, separate member sessions and **pending** user status. `/join` is not adult age verification. No activation or paid content routes.
- Repaired `src/Membership/{MembershipSchema,Entitlements}.php` to support additive content/tier tables and default-deny age/moderation/consent checks; `src/Media/PrivateMedia.php`, `/media/{id}` authorization. No public adult media uploads or complete performer verification. Physical assets must stay outside public root.
- `src/Pro/JobInbox.php` safely verifies/stores deduplicated signed job messages, NO FFmpeg execution; `src/Support/ReleaseReadiness.php`, `scripts/release-check.php` intentionally block 1.0 claim.
- Tests: `tests/site_member_tests.php`, `tests/pro_release_tests.php`, expanded `tests/mysql_install.php`, `tests/mysql_http_auth.py`, and `tests/http_smoke.py` plus GitHub CI workflow.
- **Install gate remains mandatory**: valid signed completion state AND physical deletion of top-level `install/` before any site/admin route. All production services remain unverified.

## Tests and limitations

Run `php tests/run.php`, `php tests/package_tests.php`, `php tests/advanced_tests.php`, `php tests/site_member_tests.php`, `php tests/pro_release_tests.php`, `python3 tests/http_smoke.py`, and syntax lint. For real DB tests, use CI or an explicitly disposable MySQL instance; local PHP environment does not have pdo_mysql. CI verification of this snapshot must be recorded **after** run results are checked.

**Next:** Verify new MySQL/browser tests and cPanel, develop full protected upload/moderation/consent workflow, provider-specific age verification and payments, then Pro worker, backup/update/restore and security certification. Never imply the release is ready for customer deployment.

---

## Historical session notes

# Current session handoff — read before editing

**Date:** 2026-11-20  
**Target:** `afterburn25/Adult_Core`  
**Distribution:** self-hosted Lite on shared hosting and Pro on provisioned VPS; **not SaaS**.  
**Status:** M4 partially implemented: signed data-only ZIP package management + admin interface. Real MySQL/cPanel verification remains pending. Nothing has been pushed to GitHub from this session.

## Read first

`AGENTS.md` → `README.md` → `docs/ROADMAP.md` → `docs/DECISIONS.md` → `docs/SECURITY.md` → `docs/TESTING.md`.

## Non-negotiable product decisions

1. One universal browser installer. **Lite** requires PHP/MySQL plus safe hosting checks. **Pro** requires an authenticated provisioned Pro agent/capability probe; do not infer VPS via hostname or `exec()` availability.
2. One common core; add-ons declare edition, core-version, dependencies and capabilities and must be refused when incompatible. M4 now accepts signed **data-only** ZIP add-ons. Full runtime PHP plugins, upgrade lifecycle and theme renderer are not implemented.
3. Installation assets live in deletable **top-level `install/`**, outside the document root. The website and admin stay inaccessible until a valid signed completion marker exists AND the whole folder has been manually deleted.
4. The **only** public document root is `public/`. Keep credentials and private storage above the web root. Public content/memberships remain disabled until compliance and security controls are actually developed.
5. Update roadmap, handoff, changelog and tests after each development session. Never claim a GitHub push without remote confirmation.

## Implemented through M4 (partial)

- M1/M1.1: capability scanning, edition manifests, module compatibility checks and mandatory cleanup state machine.
- M2: browser install form, CSRF/session/rate limiting, strict database validation, initial schema and first `ac_users` administrator, generated private config and signed install marker. Local PHP & HTTP tests pass; actual MySQL install not locally verified.
- **M3:** `src/Database/Connection.php` opens only installer-generated private MySQL config. `src/Auth/AdminAccounts.php` verifies hashed credentials and checks admin role on each request. `src/Auth/RolePolicy.php` denies unknown permissions/roles by default.
- `src/Auth/AdminSession.php` creates private file sessions with 30-minute idle and 12-hour absolute expiry, login session rotation and CSRF token rotation, POST-only logout and cookie removal.
- `src/Auth/LoginRateLimiter.php` locks hashed-IP and hashed-email counters; admin login responses do not disclose whether an email exists. Requires HTTPS outside loopback.
- `src/Http/AdminController.php` handles `/admin/login`, `/admin` (read-only overview), and `/admin/logout`. The front controller applies `InstallationGate` **before** dispatching. GET `/` still serves the intentional development 503.
- `tests/run.php` now covers role/session/throttle; `tests/http_smoke.py` covers install gate and unauthenticated admin/CSRF; opt-in `tests/mysql_install.php` tests real MySQL auth/role revocation. New opt-in `tests/mysql_http_auth.py` covers real HTTP login/logout, session cookie, HTML-escaped site name, via `tests/mysql_http_fixture.php`. GitHub Actions jobs configured but not executed locally.

## Tests last verified here

```text
php tests/run.php                → 62 checks passed
python3 tests/http_smoke.py       → 20 HTTP checks passed
find src install public tests -type f -name '*.php' ... php -l  → all PHP files valid
```

**Local limitation:** PHP 8.4 CLI exists, but `pdo_mysql` and a MySQL server are unavailable. Do NOT call M2/M3 real database or HTTP login integration verified until tests pass on disposable MySQL/cPanel. There is no production login claim.

## Immediate next engineering work

1. Run `php tests/mysql_install.php` and `python3 tests/mysql_http_auth.py` with explicit `AC_TEST_DB_CONFIRM` and disposable MySQL credentials (see `docs/TESTING.md`). Fix any real MySQL/session defects and test on Apache/cPanel with safe web root.
2. Add administrator MFA, account recovery, security logging/alerting and hardened account management after integration. Consider first-admin `owner` migration separately; initial role is `admin` by design.
3. Implement signed add-on uploads/lifecycle (M4) with archive traversal/symlink controls, manifests, dependency/edition enforcement and signature checks. Do not execute untrusted PHP from manifests.
4. Only then implement private galleries, member auth, age and consent workflows, payment integrations and Pro features under the roadmap.

## M4 partial — signed extensions and themes (2026-11-20)

- Implemented `src/Package/PackageVerifier.php`: `PharData` ZIP read without ext-zip, max 8 MiB compressed/16 MiB uncompressed, no symlinks or path traversal, allowlisted static asset types, signed manifest + SHA-256 file hashes with operator-provisioned publisher PEM public keys. No signing private keys are in repository.
- Implemented `src/Package/PackageStore.php`: private staging under `storage/packages/`, serialized and atomic registry updates, default-disabled installed packages, module enable/disable, theme selection, dependency guards, Lite/Pro and current-capability checks, and runtime fail-closed `isRunnable`.
- Implemented `/admin/packages` (GET/POST): admin-authenticated upload/enable/disable UI with existing HTTPS, session, CSRF and installation gates. **Not locally tested with real MySQL authentication and file upload**; requires disposable MySQL/cPanel validation.
- Added `scripts/build-signed-package.php`, `examples/gallery-addon`, `examples/basic-theme`, and `docs/PACKAGES.md`. The offline builder was exercised with a temporary private RSA key; the resulting ZIP verified successfully.
- **No executable PHP/JS plugin support, theme rendering, updates, uninstall, backup/rollback, or safe public content features.** Admin package enablement only updates private registry state. The built-in example manifests in `modules/` remain metadata-only. Never claim functional gallery or video modules.
- Local tests: `php tests/run.php` (62 tests), `php tests/package_tests.php` (29 checks), `python3 tests/http_smoke.py` (23 checks), plus PHP syntax lint.
- Remote `afterburn25/Adult_Core` not updated from this environment; publish local release ZIP manually or after a verified GitHub write connection. Do not claim a push without success.

## Next tasks

1. Run opt-in MySQL installer and admin HTTP tests on disposable database, and test admin `/admin/packages` with actual authenticated cookies and file upload under real Apache/cPanel HTTPS.
2. Extend M4 with versioned package upgrade/rollback/restore, safe module runtime API, public theme renderer, trust store administration and security audit. Do **not** auto-execute user-uploaded PHP.
3. Add recovery/MFA, then M5 membership/content/consent controls; keep `/` disabled until compliance and protected media authorization are implemented.
4. Maintain `AGENTS.md`, `docs/ROADMAP.md`, `docs/SESSION_HANDOFF.md`, `docs/DECISIONS.md`, `docs/CHANGELOG.md`, and `docs/SECURITY.md` each milestone.

## 0.5.0-dev continuation (2026-11-20)

- Added `src/Theme/ThemeAssets.php`, `/theme.css` (installation-gated; only selected signed CSS served), `src/Membership/{MembershipSchema,Entitlements}.php`, `src/Billing/WebhookInbox.php`, `src/Pro/JobEnvelope.php`, and `scripts/build-release.php`.
- The draft membership schema is **not wired into existing installation migrations**: do not apply to a production database until a safe forward migration, restart-safe journal, and disposable MySQL tests are written.
- The webhook verifier is illustrative HMAC only; payment processors require provider-specific signatures, replay windows, state reconciliation and approved accounts before handling real events. The inbox must not directly grant membership.
- The Pro envelope is a protocol proof-of-concept, not a worker. Replay detection, asset lookup, authorized input storage, FFmpeg isolation, and segment authorization all remain undone.
- `scripts/build-release.php` requires PHP ext-zip, may only be used as a developer source archive, and does not create an install-ready signed release.
- Run `php tests/run.php`, `php tests/package_tests.php`, `php tests/advanced_tests.php`, and `python3 tests/http_smoke.py`. Real MySQL/cPanel/Pro coverage remains pending.
- Publish each change to GitHub and record the verified commit hash; do not claim GitHub is synchronized unless all files are confirmed.

## GitHub CI verification — 2026-11-20

GitHub Actions run [44707148841](https://github.com/afterburn25/Adult_Core/actions/runs/44707148841) passed: PHP lint, 62 core tests, 29 package tests, 8 advanced foundation tests, 23 HTTP smoke checks, a real disposable MySQL installation test, and a real MySQL-backed administrator login/logout integration test. This verification runs on GitHub Ubuntu/MySQL; Apache/cPanel, public release packaging, adult compliance workflows, real billing, member media authorization, and Pro streaming remain unverified/incomplete.


## Verified GitHub CI for 0.8.0-dev foundation

- Source commit: [`4fec09071fda8ea517fe84b5f44a4bb348986b1c`](https://github.com/afterburn25/Adult_Core/commit/4fec09071fda8ea517fe84b5f44a4bb348986b1c).
- GitHub Actions: [run 44714670111](https://github.com/afterburn25/Adult_Core/actions/runs/44714670111) **passed** on PHP 8.3 + disposable MySQL. Includes unit checks, signed-package tests, Pro/release tests, HTTP smoke tests, MySQL installer and MySQL-backed admin/page/member browser tests.
- Real Apache/cPanel deployment, actual age/consent/payment integrations, video streaming, and production release gates **remain unverified or unimplemented**.

## Verified CI — 0.8.1-dev moderation (2026-11-20)

GitHub Actions run 44733014757 passed PHP lint, moderation input validation, disposable MySQL installation and authenticated browser tests. Real Apache/cPanel hosting, identity/performer consent verification, payments and production streaming remain unverified.


## Verified GitHub CI — 0.8.4-dev password recovery (2026-11-20)

- Source fix commit: [`e70582930faf914757ec3829c9251c9e54fed262`](https://github.com/afterburn25/Adult_Core/commit/e70582930faf914757ec3829c9251c9e54fed262).
- [GitHub Actions run 44765614968](https://github.com/afterburn25/Adult_Core/actions/runs/44765614968) passed: PHP lint and unit tests, HTTP smoke, disposable MySQL installation/recovery tests and browser session revocation tests.
- The first run caught a browser test-order issue: reset rotates CSRF, so the replay test now uses a newly acquired CSRF token to independently assert that the reset token cannot be reused. This is tested, not a production security audit.
- Real cPanel, email deliverability, identity/age verification, payment processing, Pro streaming, signed restore/update workflow, independent review and production 1.0 remain incomplete.


## Verified GitHub CI — 0.8.6.2 design cutout controls (2026-11-20)

Source commit [`bb06da70cfcfce2e18b012c139a0cf37f37980c0`](https://github.com/afterburn25/Adult_Core/commit/bb06da70cfcfce2e18b012c139a0cf37f37980c0) passed [GitHub Actions run 44830354150](https://github.com/afterburn25/Adult_Core/actions/runs/44830354150) on PHP 8.3 and disposable MySQL. PHP lint and all registered test suites passed, including the new repeat-safe cutout migration, persisted X/Y/Width, invalid POST refusal, and public CSS geometry checked through authenticated HTTP. The local Chromium pointer interaction and mobile fixture also passed. This does not certify Apache/cPanel, actual customer assets, real verification/payment/Pro services or a production 1.0 release.

## Staging licensing evidence custody (development)

The private key reader and offline report reviewer reject multiply linked files, including aliases in otherwise private directories. The key reader compares file identity, size, permissions and timestamps before and after reading and checks the path again. Synthetic CLI and unit regressions cover both original and hard-link aliases and acceptance after removal. This improves local custody only; it does not authenticate issuer evidence or complete the four-SKU live staging and billing acceptance. All ten launch gates remain open.

## Expanded external HTTPS staging controls (development)

The bounded 27-request staging audit now checks direct access to the private installer PHP entrypoint, both edition configuration files, and three private source/backup maintenance state files. The expected preinstall redirect remains limited to `/install/`; installed sites must deny these paths. HTTP 429 is inconclusive rather than a successful denial or a confirmed exposure, while any independent failed control still blocks the audit. Synthetic and local PHP HTTP regression coverage is extended; real TLS cPanel/VPS acceptance remains outstanding. All ten commercial release gates remain open.

## Prepared source journal custody and bounded detached inputs (development)

The prepared source transition journal now reopens and verifies its exact private receipt after flush/fsync before reporting success. The journal CLI reads each detached manifest, signature and trusted key with its own byte limit and stable regular single-link file identity; linked or changed inputs are refused. Regression coverage exercises actual CLI inspection, oversized and hard-linked input refusal, and preservation of a multiply linked prepared receipt. These checks do not implement live activation or database rollback; all ten production workstreams remain open.

## Database-scoped cooperative source maintenance exclusion (development)

Token-owned source maintenance database evidence now shares the existing nonblocking MySQL/MariaDB provisioning advisory mutex with installation, restoration, backup and edition transitions, verifying ownership across both ledger scans and releasing the mutex and local guard on success or failure. Disposable database tests exercise independent-session contention, retained ownership, cleanup after failure and CLI evidence. Independent SQL writers and external Pro workers remain unverified; no live source activation or release authorization. All ten launch gates remain open.

## Original Pro receipt admission validation (development)

All signed receipt audits, including token-owned source maintenance snapshots, now enforce the original signed envelope admission window and size bounds rather than checking those only when selecting pending jobs. Correctly MACed but impossible future/stale-at-admission terminal receipts refuse maintenance evidence; historically valid completed receipts remain auditable. The maintenance owner marker is reverified after the scan, and receipt/lease secrets are marked sensitive. Synthetic regression coverage verifies both audit and queue refusal and maintenance snapshot recovery. No independent worker shutdown or live source activation is certified; all ten release gates remain open.

## Read-only interrupted source transition classification (development)

The trusted offline preflight CLI accepts `--inspect-interruption` instead of `--verify-installed-db`. It authenticates both source archives and the private candidate stage, reconstructs the deterministic VERSION-last plan, and recognizes only an unchanged baseline, a strictly ordered partial prefix, or the full candidate inventory. Missing baseline files, unknown bytes, unsigned paths and out-of-order operations are refused. The inverse review order is descriptive only; the report explicitly denies journal authentication, external writer quiescence, database rollback and activation. Disposable signed integration tests exercise every prefix and negative cases. Run from a trusted separate checkout, not the interrupted site. All ten launch gates remain open.

## 2026-12-01 — Creator-video local supervisor/drain implementation

`src/Creator/CreatorVideoWorkerLifecycle.php` now serializes every shipped creator-video processing and stale-recovery invocation on a stable owner-private lifetime lock. `scripts/creator-video-worker-lifecycle.php` can request a durable fail-closed drain, report a redacted status and resume only after the lock is free and the exact marker remains valid. `examples/pro-worker/` supplies hardened one-job systemd service/timer starting points; `docs/CREATOR_VIDEO_WORKER.md` documents the required stop → drain → inactive/local-quiesced → maintenance → resume sequence. Focused tests cover active work, marker races, idempotence, tamper refusal and CLI schema. Package inventory and CI include the new artifacts.

Release tracking originally distinguished the internal purchased-video primitives from production activation. The route is now registered but default-off behind a private provider-scoped approval record; no approved payment adapter provisions its ledger. Google Drive remains a policy conflict because its current official policy prohibits this adult distribution/CDN use; the owner must choose a content-permitted object store. Actual systemd/VPS evidence, complete worker/DB quiescence, provider activation, security/load/Safari acceptance and all ten commercial gates remain open.

PR #199 merged as `699960cfd6944bd7597d2dc6a7f33b53c044f6d4`. Exact merged main passed PHP/MariaDB/source-package/FFmpeg/MySQL/Chromium/encrypted-restore run `46785316827` and rendered-site run `46785316817`. The earlier source commit `c1d5e614070abc5167f0f5e9bf6897ee2b7682fe` also passed PR run `46782667960`; one prior PR runner was cancelled only after its FFmpeg step stalled, then the rerun succeeded.

## 2026-12-01 — Restricted static-only transition finalization

`SourceTransitionJournal::review('finalize-static-transition', ...)` now completes only the existing narrow signed static executor after all CSS/image/VERSION operations are applied in order and the complete candidate is independently observed. It reauthenticates the old/new archives, both stages, deterministic plan, unchanged application/database contract, owned lease/maintenance marker and exact private receipt. It then removes only the receipt and returns with maintenance retained. Separate operator maintenance end and lease release are required before reopen. Baseline/partial candidates, missing stop acknowledgment, wrong token, executable/schema changes and altered receipts refuse.

`tests/signed_runtime_preflight_tests.php` repeats a complete static transition, rejects premature/unauthorized finalization, finalizes the VERSION-last candidate, ends maintenance/releases the lease and verifies candidate static bytes plus unchanged customer configuration. Local execution requires ext-zip/OpenSSL and therefore awaits GitHub CI in this environment. General executable updates, database migration/rollback, independent serving/DB/worker quiescence, real-host drill and Gate 9 remain open; formal status stays 0/10 closed.

## 2026-12-02 — Replacement-only executable source transition

`ExecutableSourceRollback` and three new journal actions provide a real PHP/JavaScript/config-edition replacement path without executing from a partially changed install. Every executable invocation must load the journal and executor from the independently verified signed baseline stage, reauthenticate both archives/stages and the HMAC plan receipt, hold the existing exclusive cooperating request guard, preserve VERSION last and replace only one existing file through a flushed same-filesystem atomic rename. Additions, removals, database-sensitive source, changed database contracts/migrations, wrong stages/tokens and altered receipts fail closed.

The CLI requires both `--confirm-source-serving-stopped` and `--confirm-manual-database-compatibility-review`. Those are operator acknowledgments only: output explicitly leaves external serving stop, independent database writers, external Pro workers, independent schema compatibility, migrations/DB rollback and production readiness false. The signed integration fixture runs interrupted PHP forward → rollback → complete forward → finalize, refuses the mutable repository runtime as executor and verifies explicit reopen plus untouched customer config. Local Windows lacks ext-zip/OpenSSL, so authoritative Linux CI is required. At this checkpoint Gate 9 remained open for additions/removals, migrations, real host/worker/DB quiescence and recovery certification; 0/10 gates closed.

## 2026-12-02 — Same-topology executable source file lifecycle

Transition plan v2 and the baseline-stage executable journal now represent signed runtime file additions and removals as well as replacements. Forward ordering publishes additions/replacements before removals and commits VERSION last; inverse ordering restores removed baseline bytes before deleting additions. Runtime directory sets must be identical between authenticated releases, removable files must be ordinary single-link mode-0644 files, and candidates introducing or retiring directories fail closed.

The disposable signed fixture covers a mixed add/remove prefix, exact rollback, repeat full transition, finalization and explicit reopen while preserving customer configuration. Reports distinguish `replacement_only_transition: false`, record addition/removal counts and keep `source_filesystem_writers_quiesced: false`. Authoritative Linux CI is still required. Directory lifecycle, migrations/database rollback, independent source/filesystem/DB/worker quiescence, real-host recovery and certification remain open; Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Managed runtime directory lifecycle

Transition plan v3 derives directory creation/retirement from the two authenticated runtime file inventories. Forward execution creates new directories parent-first, applies file additions/replacements/removals, retires empty directories child-first and commits VERSION last; rollback is the exact reverse. Each managed directory is a real, nonlinked mode-0755 directory whose uid/gid matches its safe parent, and live execution requires the source-owner POSIX identity. Interrupted inspection now classifies empty created directories and empty not-yet-retired directories as exact plan prefixes.

The baseline-stage executor, readiness report and disposable rehearsal all carry the same operation list. The signed integration fixture constructs a protocol-owned baseline directory, creates a candidate directory, removes/retires the baseline directory, checks both empty-directory interruption boundaries, rolls all four pre-VERSION operations back, repeats the five-operation transition, finalizes and reopens while preserving customer configuration. Reports expose directory creation/removal counts, set `signed_directory_topology_unchanged: false` and retain `source_filesystem_writers_quiesced: false`. Windows lacks ext-zip, so authoritative Linux CI is required. This does not certify power-loss durability, independent writer/worker drain, migrations/database rollback or real-host recovery; Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Signed migration implementation registry

`SignedMigrationRegistry` reads authenticated `src/Database/release-migration-registry.json` from both releases and binds contract IDs, in order, to immutable path/class/source-SHA/forward-method records. Once a baseline has a registry, the candidate cannot remove it or change any historical entry. A candidate-only migration must additionally bind public-static forward verification, rollback and rollback verification declarations found by tokenizing the exact authenticated PHP. Candidate code is never loaded. Legacy baselines without the registry may bootstrap only through a candidate registry covering the complete declared history; any new ID without it refuses.

The current package records all m23–m35 implementations as historical forward-only entries. Release inventory, signed contract tests, installed MySQL review and runtime preflight now carry registry evidence. This is implementation identity, not semantic or execution evidence: `migration_execution_ready`, `migrations_executed`, database rollback and production readiness remain false. Next work is a disposable real-MySQL/MariaDB forward/verify/rollback/verify rehearsal bound to the same signed plan. Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Authenticated disposable migration behavior rehearsal

`DisposableMigrationRehearsal` reauthenticates the installed baseline, candidate archives, append-only registry and exact candidate implementation before intentionally loading candidate PHP. It refuses without the exact disposable confirmation or a selected database outside the `adultcore_/ac_` CI/test/rehearsal namespace, verifies the real installed ledger, holds the existing database-scoped cooperating provisioning mutex, enforces public-static `(PDO): void` methods and exact candidate ledger transitions, and executes forward/verify followed by reverse rollback/verify. A bounded digest covers every table/view definition, every bounded table row, triggers, routines and events; forward must change it and rollback must restore it exactly.

`tests/mysql_install.php` now creates a synthetic independently signed candidate that adds a real table and ledger record, verifies them, removes both and proves exact state restoration on MySQL 8 and MariaDB 10.11. Wrong confirmation refuses before loading source. The initial implementation loaded candidate dependencies in the maintainer PHP process; the next checkpoint replaces that boundary with isolated workers. This is not linked to live source activation: unrelated SQL writers can ignore the advisory lock, and crash/power-loss recovery, independent quiescence, real-host rollback and production authorization remain false. Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Process-isolated candidate migration dependencies

The trusted `DisposableMigrationRehearsal` parent now stages the complete authenticated candidate `src/` inventory into a private exact-hash tree and never registers its autoloader. Each forward/verify or rollback/verify phase runs through `scripts/internal/run-disposable-migration-protocol.php` in a separate shell-free, time-bounded PHP process. The worker independently checks request and stage custody, registers only the candidate stage autoloader, verifies the migration class origin/signatures and ledger transition, suppresses all candidate output and returns only success/failure. The parent holds the cooperating DB mutex, checks the ledger, re-verifies every stage path/hash/mode around each phase and owns the full database-state inverse decision.

Real MySQL/MariaDB evidence now requires `candidate_dependency_process_isolated: true` and exact stage verification. This prevents candidate classes or dependency versions from colliding with the trusted parent, but the worker still shares the maintainer OS identity and has no certified UID/network/filesystem confinement. Migration-bearing activation, crash/power-loss recovery, independent writer/worker quiescence, real-host rollback and production authorization remain false. Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Recover after isolated forward-worker interruption

After the ordinary signed forward/verify/rollback/verify cycle returns the exact baseline digest, `DisposableMigrationRehearsal` repeats the migration sequence. The final child executes its forward method, confirms the signed ledger transition and deliberately exits with reserved status 75 before `verify_forward`. The parent accepts only that status, confirms the changed database digest and applied ledger while retaining the cooperating lock, then launches fresh authenticated rollback/verify workers in reverse order. The final schema/data/object digest must again equal the original baseline.

MySQL 8 and MariaDB 10.11 now require `worker_process_interruption_recovery_verified: true`, a distinct interrupted-state digest and exact post-interruption restoration while `power_loss_recovery_verified`, `crash_recovery_verified`, source activation and production readiness remain false. This is deterministic process-loss evidence, not host power-loss/storage durability or a production migration journal. Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Harden candidate migration worker authority

Each disposable migration phase now runs non-root through root-owned `/usr/bin/setpriv` with `NoNewPrivs: 1` and empty inheritable, permitted, effective and ambient Linux capability sets. Bounding-set elimination remains false because an already unprivileged process cannot drop a nonempty bounding set without `CAP_SETPCAP`. The complete candidate stage is locked read-only, and the fixed PHP command disables process creation, file mutation, direct socket/cURL functions, dynamic loading, FFI and URL wrappers. After the trusted prelude authenticates the request/stage and opens the selected PDO connection from installed configuration, `open_basedir` permanently narrows to the signed candidate stage before its autoloader is registered. Both the worker and candidate fixture assert the restrictions.

The MySQL/MariaDB report exposes the verified profile as separate true fields and retains `candidate_os_sandbox_verified: false`: the worker still has the maintainer UID and required database network path, and runtime restrictions are not user/mount/network namespaces. Separate-identity/network confinement, power-loss recovery, migration-bearing activation, independent quiescence and production certification remain open. Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Fsynced signed source-transition prefixes

`SourceFilesystemDurability` now makes native `fsync` support a prerequisite for the live signed source protocol. Journal creation/removal, file replacement/addition/removal and managed directory creation/retirement sync their affected directory entries; cross-directory publication syncs installed and private-storage parents; and a temporary file is resynced after its final mode change. The signed Linux fixture requires `source_transition_fsync_barriers_completed: true` for prepare, forward, rollback and finalization while requiring `power_loss_recovery_verified: false`.

This removes the known missing persistence-barrier implementation, not the Gate 9 acceptance requirement. No real host was power-cut or storage-fault injected, no independent filesystem/SQL/Pro writers were proven stopped, and no migration-bearing activation was recovered. Real deployment crash/power-loss drills and independent certification remain required; Gate 9 and all ten commercial gates remain open.

## 2026-12-02 — Fresh verification after forward and rollback worker loss

The internal signed migration worker now has verification-only `verify_forward` and `verify_rollback` phases in addition to its mutating phases. Each verification-only process independently reauthenticates request/stage custody, applies the same non-root/no-new-privileges/capability/PHP/filesystem profile, requires the expected signed ledger state and invokes only the registry-bound verifier. The disposable rehearsal exits one child after forward+ledger commit and another after rollback+ledger removal, then uses fresh children to classify each committed state before requiring the exact bounded database digest to return to baseline on MySQL 8 and MariaDB 10.11.

Reports expose fresh forward and rollback verification-worker evidence separately. The later durable journal now consumes those phases for one-operation advancement, but migration-bearing source activation, unrelated-writer exclusion and host power-loss drills remain absent. Gate 9 and all ten commercial gates remain open.

### Experimental Pro executable guest worker

Gate 7: added a disposable WebAssembly worker with no imports, WASI, guest memory or tables, fixed boolean ABI, fuel and CPU limits, plus synthetic CI. Signed-package authorization and separately isolated Pro deployment remain unimplemented; no web routing or production approval. See docs/PRO_EXTENSION_WASM.md.
## Gate 5 creator evidence-retention handoff — 2026-12-01

Branch `feat/creator-evidence-retention-holds` adds m31 `ac_creator_evidence_holds`, `CreatorEvidenceRetention`, Site setup/health/package inventory and protected moderation controls. Only active owner/admin actors can place or release a hold; one active hold is enforced per creator-owned content record, release retains the original record and both transitions append generic audits. `assessment()` counts local evidence blockers but hard-codes external policy/jurisdiction verification and erasure permission to false. Focused tests plus disposable MySQL/MariaDB and encrypted restore regressions cover idempotency, authority, duplicate refusal, audit and recovery. There is no deletion path or legal policy. Gate 5 and all ten gates remain open.
## Configurable installed SMTP delivery — 2026-12-03

`EmailDelivery` now retains legacy PHP `mail()` support and can select `SmtpTransport`, a bounded dependency-free client supporting AUTH PLAIN/LOGIN, certificate-verified implicit TLS or required STARTTLS, and unencrypted connections only to localhost/loopback MTAs. Fixed configured HTTPS origins still generate confirmation/recovery links; response, command and message sizes plus socket timeouts are bounded, and errors never include credentials. `/admin/email` is owner/admin-only, no-store, credential-redacted and sends a CSRF-protected rate-limited neutral test only to the current administrator address. A real loopback SMTP server verifies authentication, DATA/dot-stuffing, bad-auth and missing-STARTTLS refusal; disposable installed HTTP/MySQL/MariaDB now uses actual SMTP handoff for owner diagnostics, signup and recovery. Owner-selected provider approval/credentials, SPF/DKIM/DMARC, bounces, inbox placement and real Lite/Pro host acceptance remain external. No gate is closed.
## Beta.12 verified Professional Theme onboarding handoff — 2026-12-05

Branch `feat/beta12-theme-marketplace` is rebased on merged main `d0ed03fc1fcf50beb42af8164911b1febfe01795`. It adds a read-only blueprint-derived onboarding projection, freshly verifies each matching installed signed generation before exposing marketplace customization actions, and adds explicit with/without-cutout preview links plus a guided multi-role replacement checklist. The checklist reuses the accepted bounded public-presentation role contract, m40 drafts, Design Image uploads and explicit publication; no query or catalog row can create state, choose arbitrary paths, activate a theme or auto-publish. Qualify with focused PHP checks, disposable MySQL 8/MariaDB 10.11 installed HTTP, authenticated Chromium, distribution tests and independent review. Do not merge before exact-head Actions qualify. Real hosting, signed theme delivery, complete page-component systems, screenshots and beta.12 packaging remain open; all gates stay open.

## Separated theme artwork topology handoff — 2026-12-05

Branch `feat/beta12-theme-art-topology` starts from exact merged main `6d4d4d09b5d56eb4326ba6e0899b16a99af4c004`. It keeps v1 exact and old v2 packages valid while allowing five fixed optional v2 list roles for decorative overlays, lighting overlays, texture overlays, theme decorations and section transitions. Existing gallery-preview and membership-banner roles supply their named categories. Optional layers use the unchanged signed local asset reference, decoded still-image, page membership, transforms, bounded z-order/effects and installed-generation verification paths.

The public renderer and Design Studio accept only blueprint-declared optional roles and layout-side revalidate them. The six source-pack bitmap files were not edited and no final artwork, signature or downloadable package is claimed. Run the v2, Professional Theme, public-presentation, customization, slot-studio, package, release-distribution and upgrade-distribution suites; Windows lacks the PHP extensions for signed package/image lanes, so hosted Linux acceptance remains required. No gate is closed.

## Separated theme artwork and provenance handoff — 2026-12-05

Merged main `2442ee57a1dbab27e9de55ca109b4c252f855c1e` contains the bounded optional-art topology and signed installed-preview contract. Branch `feat/beta12-separated-theme-artwork` rebases on that commit and advances all six unsigned source packs to `1.3.0`. Each payload now contains seven independent images: original hero environment, original transparent demo cutout, people-free section/gallery/membership WebPs, transparent theme decoration and transparent lighting. Removing a cutout leaves every environment and overlay intact.

`ThemeAssetProvenance` validates the signed fixed-path provenance record, exact schema, exact image coverage, source/output SHA-256, bounded generation metadata, transformation allowlist and review state both on ZIP admission and installed-generation verification. The verifier now reconciles every decoded blueprint reference with provenance, so one signed demo cutout cannot be aliased as public-default background/overlay art or otherwise change creator/demo/people-free classification across slots. Causal alias and mismatch regressions cover the boundary. All six packs state `publisher_review_required` and `commercial_approval=false`; this is authenticated self-declaration, not legal approval. Local Windows passes provenance, v2, public presentation, public catalogs/membership/teasers, customization, slot-studio and UI tests; package/image/distribution lanes require hosted Linux because local PHP lacks OpenSSL, ZIP and image-policy extensions. The installed HTTP fixture's legacy-v1 conversion removes v2-only roles from both slots and pages before signing. No signed theme packages, installed screenshots, beta.12 release archives or real-host acceptance exist yet, and no gate is closed.

## Complete installed theme screenshot matrix handoff — 2026-12-05

Branch `feat/beta12-theme-screenshot-matrix` starts from merged main `8627c3ee410ee5b52f9f81d1706f5e8e0f6a119f`. It extends the same disposable installed HTTP/Chromium acceptance rather than adding a mock renderer. Each of the six themes now targets private artifact screenshots for Galleries, Videos, About, Updates, Membership and Contact at 1440, 1200, 820 and 390 pixels, in addition to the existing responsive home demo/removed/replacement, sign-in, member-dashboard and Design Studio evidence. The route checks still require the exact signed section-art and global-layer order, responsive geometry, contrast, safe loading, published catalog/teaser scope and absence of demo/private/remote/price leakage. Non-Midnight About pages intentionally assert and capture the valid no-cutout fallback; Midnight retains the explicitly published replacement. About and Contact remain published only through this matrix and return to private draft during teardown. Hosted exact-head Actions and independent review remain required. These screenshots are synthetic installed evidence, not real cPanel/VPS acceptance, signed theme delivery, beta.12 packaging or a gate closure.

---

## Professional Theme core-version compatibility handoff — 2026-12-05

Branch `fix/theme-core-version-compatibility` starts from exact merged main `c0c67975feb1ce2455c5099e360f40e531b1f192`. `ModuleCompatibility::CORE_VERSION` now equals the shipped `1.0.0-beta.11` `VERSION`, so every unmodified Professional Theme source manifest requiring `0.8.6` passes Lite and Pro compatibility while stable `1.0.0+` remains refused. The core test asserts version equality and all six exact manifests; signed package, private customization, Blueprint v2, MySQL customization and installed-HTTP fixtures no longer rewrite the source minimum to `0.1.0`. Hosted exact-head Actions and independent review remain required. This change does not provide an `adult-core-studio` key, publisher rights approval, signed theme ZIPs, beta.12 install/update packages, real-host acceptance or a gate closure.
