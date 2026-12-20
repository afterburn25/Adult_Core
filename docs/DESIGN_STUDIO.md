## True live page editor workspace — beta.14

Open a published site route with the explicit `edit=1` query while signed in as an owner or administrator with `site.settings.manage`:

- `/?edit=1` edits the homepage visual-layout draft.
- `/p/<published-slug>?edit=1` edits that stable page's visual-layout draft.

The public route itself remains the canvas. Adult Core renders the active signed theme and private draft into the same core-owned page composition, then adds a fixed editing overlay. The left workspace contains Pages, Components, Sections, Layers, Images, Themes, Templates and Global styles. Published pages switch directly between authenticated `edit=1` routes; draft-only pages return to their private Pages record. Images exposes the authenticated Design Image inventory for layout widgets and links the freshly verified active theme to its existing signed-slot workspace and Replace Creator Images wizard.

The current structural slice can add one-, two- or three-column sections; reorder, duplicate and delete sections; change bounded gap, padding and background values; split, merge, reorder and balance adjacent columns; and add, drag, reorder, duplicate or delete every native `VisualLayout` component. Nested container children appear in Layers. Text remains editable directly on the page, while the right inspector exposes bounded contextual row/column/component actions. These operations share undo/redo and update the real canvas immediately. They do not create a second layout format.

The Themes panel now lists and selects actual rendered `data-theme-role` background and creator layers. Its contextual inspector can choose only a verified signed package key or an existing Design Image, restore the signed default, adjust the existing desktop/tablet/mobile position, scale, alignment, visibility and layer values, and apply the existing fixed opacity/brightness/contrast/shadow/glow/outline/soft-edge vocabulary. Transparent PNG/WebP is required for creator replacement choices. Preview-without-cutouts hides only creator layers. Demo cutouts remain non-authoritative previews and cannot be transformed until replaced. Theme undo/redo is bounded client state; **Save theme imagery draft** posts through the existing m40 controller and does not publish.

Use **Manage saved sections** or **Manage saved templates** to rename a shared library item. In Templates, download a portable JSON copy and import it into another installation under a new name. Portable copies omit installation-local Design Images. Import creates a library item and leaves the current draft unchanged. Apply the imported template explicitly to the desired draft, then add local artwork.

Open **Portable site design bundle** in Templates to download published layouts, colors and typography. To import the bundle on another installation, choose the JSON file and confirm replacing the saved color and typography drafts. Import adds layouts to the private template library and returns to the same editor. Review and apply the layouts and publish the styles separately when ready.

Open **Brand style recipes** in Styles to replace the saved private palette and typography drafts together. After confirming, review the result on the current page or shared region. Publish each draft separately when ready.

Open **Starter page layouts** in Templates to load an image-free layout into the current private page canvas. Confirm the replacement and use Undo to return to the previous layout. Saving the draft and publishing remain separate, and enabled autosave can save the replacement as a private draft.

The completion audit in `LIVE_EDITOR_COMPLETION_AUDIT.md` tracks the remaining work on media usage, layers, cross-authority history, page management and installed qualification.

The entry point is not a public preview token. `public/index.php` invokes the administrator HTTPS/session gate before `PublicSite::handleEditor()` may load `VisualLayoutDrafts`, `PageVisualLayouts`, private theme customization or `/admin/design/asset/` images. Expired/revoked/MFA-invalid sessions and roles without `site.settings.manage` fail before draft access. Editor responses are `private, no-store`, `noindex,nofollow`, same-origin CSP documents. Mutation remains a POST to `/admin/design?live=1` with the existing CSRF token, stable server page identity, optimistic draft revision and validator. Saving never publishes. Publishing is a separate confirmed action against the saved revision and retains every public-safe image check.

Ordinary public requests never start an administrator session, never load the private draft and never include editor markup or JavaScript. Unpublished CMS pages have no public live-editor route and stay in the authenticated structural/page editors. Signed theme components and independently owned catalog/teaser/tier projections remain governed by their owning editors; the live visual-layout editor does not duplicate those publication authorities.

Focused checks: `php tests/design_tests.php`, `node tests/live_page_editor_browser.mjs`, `php tests/theme_slot_studio_tests.php`, the disposable installed HTTP suite and authenticated Chromium `editor` mode. Browser evidence includes Components, desktop, closed mobile, mobile workspace and mobile Properties captures when `AC_BROWSER_ARTIFACT_DIR` is set. This is implementation evidence, not real-host, manual accessibility/security, owner visual-approval or commercial-gate acceptance.

---

## Contextual background artwork inspector — beta.13

Selecting a declared background/environment layer in the Professional Theme canvas now opens a dedicated **Scene source** inspector. It shows the effective preview and lets an administrator choose the verified signed theme default, another declared signed package image, or an existing Design Studio image. These controls mirror the hidden canonical m40 form fields; the server still validates the exact signed role, source and local bytes on save. Source changes participate in the existing bounded undo/redo history.

Choosing **Use theme default** removes only the private override. The verified people-free environment remains visible, while creator cutouts and decorative overlays are untouched. No package or Design Image byte is deleted. New backgrounds upload through the existing `/admin/design` private image form and must still satisfy metadata, rights declaration and public-safe checks before an explicitly published customization may use them.

The contextual inspector adds no schema, package grammar, URL/path field or code execution. Without JavaScript, **All canonical image-slot controls** retain the complete equivalent workflow. Installed CI remains synthetic; real hosting, manual accessibility/security review, authorized artwork rights/signing and all commercial gates remain open.

---

## Specialized Professional Theme page layers — beta.12

Blueprint v2 page-specialization components appear as read-only signed layer nodes. Galleries and Video collection nodes open the existing Public Catalog fragment; Updates opens Public Teasers; Membership links to tier publication; Social links link to the navigation builder. Biography and Support/contact continue to use the existing page editor. The page canvas remains a read-only rendering of explicit published snapshots. Private draft saves do not change it; exact typed publication/removal may update the returned canvas.

This is not a second editor or persistence model. Every contextual form remains a POST to `/admin/public-catalogs` or `/admin/public-teasers` with the owning controller's manager permission, CSRF, optimistic draft/publication revisions, fixed safe vocabulary and approved-image checks. The only return contract is `return_context=theme-studio` plus a validated stable theme ID and the allowlisted section, producing one exact same-origin 303. Caller URLs and referrers are not accepted. Layer nodes link to their full owning editor when JavaScript is unavailable.

The inspector is core markup and core CSS outside the signed package canvas. No admin route is iframed; CSP and `X-Frame-Options` are unchanged. Package blueprints, m40 theme customization, package art and package CSS gain no teaser field or mutation authority. Installed HTTP proves draft isolation and publish/remove propagation; Chromium exercises all six themes at desktop/mobile. Real hosting, accessibility, independent security and beta.12 packaging remain open, and no gate is closed.

---

## Safe shared-shell previews — beta.12

The Professional Theme page picker now includes **Sign in / member access** and **Global footer** as read-only private canvases. They close a Studio navigation gap without expanding the signed theme page-role vocabulary or giving a package access to credential or site-wide safety surfaces.

The Sign in canvas is an inert core-owned sample: it has no form action, enabled password control, credential name, secret, package stylesheet, theme artwork, creator cutout or customization state. Its stable theme identity is derived only after fresh installed-generation verification. The Global footer canvas renders the existing private `GlobalVisualLayouts` footer draft through the existing structured-layout validator and exact referenced Design Studio image IDs. Those images retain the manager-only `/admin/design/asset/{id}` route and `private, no-store` response policy. Fixed 18+, Privacy, Terms, Support and Report content links remain core-owned.

Both canvases require `site.settings.manage`, use a same-origin iframe sandbox without scripts or forms, and send `Cache-Control: private, no-store`, `Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'self'; form-action 'none'; frame-ancestors 'self'`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: no-referrer`. Their layer panels are informational and link to the existing owning editors; they cannot save or publish theme-slot state. Public marketing pages continue through the unchanged closed `ThemePublicPresentation::PAGE_ROLES` map.

Focused checks: `php tests/theme_slot_studio_tests.php`, `php tests/theme_public_presentation_tests.php`, and the installed HTTP/Chromium fixture. The browser matrix captures Sign In and Global footer Studio canvases at desktop and mobile for all six installed Professional Themes. These artifacts are CI evidence, not accessibility, independent-security or real-host acceptance; no commercial gate is closed.

---

## Professional Theme three-pane image workspace — beta.12

`/admin/design/theme-slots` now renders a professional installed workspace around the existing private signed-slot editor:

- the left Structure region links Pages, Sections, Themes and Templates and provides interactive Layers and Image Slots views;
- the center private canvas renders the selected Home, Galleries, Videos, About, Updates, Membership, Contact or Legal/safety page through the same core-owned v1/v2 composition renderer used by the public site, with click selection plus creator move/resize handles;
- the right contextual inspector edits the selected layer's current desktop/tablet/mobile placement and its bounded effect presets;
- the top bar switches device mode and provides undo, redo, a private full-page preview, cutout-free preview, history, help, draft save, exit and a link to the separately confirmed publication form.

Replace, eligible-list duplicate, show/hide, remove, bring-forward and send-backward are unsaved editing actions. A layer-panel drag swaps the two existing bounded layer values only at the selected breakpoint; the panel states desktop/tablet/mobile visibility explicitly. Locked layers cannot be dragged or used as a reorder destination. Duplicate is offered only for a role whose freshly verified signed Blueprint cardinality is `list`. They update the same canonical form controls used without JavaScript. Server-side role, CSRF, signed-generation, optimistic revision, structured decode and asset-byte checks remain authoritative. Removing a cutout never deletes its file or the independent background assignment. Publishing is not a top-bar shortcut: it still requires the saved revision, public-safe local assets and the explicit confirmation in the publication section.

An administrator may give an assigned layer a private 80-byte display name and set an editing lock. These two optional values are inert editor metadata inside the existing canonical m40 customization document: they do not rename the signed role, change public text, grant authorization or replace server validation. A lock prevents accidental Studio pointer, inspector and quick-action edits; it is not a security boundary. Rename, lock/unlock and layer reorder participate in the existing bounded client undo/redo history and persist with the private draft. No database migration is required.

The canvas is a same-origin authenticated, no-store document. It never uses `srcdoc`, publisher markup, publisher JavaScript, remote URLs or package-controlled editor code. The page/component tree is read-only; its links open the existing Pages, Visual layout, Navigation, Membership tier-name, Public catalog or Public teaser editors so their independent drafts and publication confirmations are not duplicated. Galleries and Videos use the same published m45 catalog projection as their public routes; Updates uses the published m44 teaser projection. Only declared background and creator-cutout children update the existing m40 canonical controls.

**Preview page** hides the sidebars and expands this private page canvas. It is not the anonymous live website: page copy is read-only, links inside the canvas are inert, private theme changes remain unsaved until **Save draft**, and publication still requires the separate confirmation below the workspace. Version-one signed blueprints use the fixed neutral core composition and closed page-role map.

Signed theme-default backgrounds remain visible when no background override is assigned. Demo creator cutouts are visibly marked preview-only and cannot be selected, dragged, resized or styled until the owner explicitly assigns signed package artwork or uploads a replacement; saving never turns a demo placement into a hidden draft override.

---

## Professional theme image slots — beta.12 private editor

Marketplace links can open the workspace with `onboarding=creator-images` and an optional closed preview mode, `preview_cutouts=with|without`. The guide derives its checklist from the freshly verified blueprint, reports whether each creator role is empty, demo preview, signed package art or an uploaded replacement, and can preselect a declared upload role. Query parameters never create slots, identify package paths or mutate state.

The guide is only an entry layer over existing safe services. Uploads remain private until explicitly marked public-safe, draft saving remains optimistic, and publication remains a separate confirmed repository action. Demo cutouts are never public defaults and preview mode does not change saved state.

After applying `m40_theme_customization_persistence_v1`, authorized administrators can open **Design Studio → Theme image slots** (`/admin/design/theme-slots`) for any installed signed theme with a freshly verified `ThemePackageBlueprint`. The workspace groups background/environment slots separately from creator-cutout slots and exposes only the blueprint's fixed role/cardinality vocabulary.

Each assigned source is either signed package artwork or an existing private Design Studio image. Desktop, tablet and mobile position, scale, focal alignment, visibility and layer values are independent; a breakpoint selector drives pointer move/resize handles in each creator preview while labeled numeric fields provide the same keyboard-accessible values. Canvas movement snaps to a fixed set of percentage anchors with visible alignment guides and X/Y spacing feedback; holding Alt bypasses snapping. Opacity, brightness, contrast, shadow, glow, outline and soft-fade remain bounded domain values. Replacing a source preserves those controls. Removing a source omits only the assignment—it does not delete signed package bytes, an uploaded image, or any background slot.

Rotation, freeform crop/masks, arbitrary effects, arbitrary layers and package-provided editor code remain intentionally unsupported. Adding rotation would require a separately reviewed signed schema and public-renderer contract; this Studio layer does not smuggle it into private metadata or CSS.

The **Replace Creator Images** form accepts actual transparent PNG/WebP only, reusing Design Studio metadata limits and private storage. Uploading creates a private asset and places it in the selected creator slot for review; the administrator must still save the optimistic draft. The public-use checkbox is only an operator declaration for non-explicit rights-cleared decorative imagery. It is not performer/age/consent verification. Do not upload explicit media or identity documents here.

The private editor provides a layer summary, client-only undo/redo, and a preview-without-cutouts toggle. Draft history restoration creates a new revision. Publishing copies the saved draft to m40's immutable customization snapshot and requires every local image to be `public_ok`; it does not activate a theme or publish a page. The accepted bounded public presentation consumes only that immutable snapshot and the same fixed role contract. Without JavaScript, the server-rendered forms still replace/remove, save, restore and publish safely. Package previews and uploaded-image previews remain authenticated, no-store responses.

Focused checks: `php tests/theme_slot_studio_tests.php`, `php tests/theme_customization_tests.php`, then the disposable MySQL/MariaDB installed HTTP/Chromium suite. Real Lite/Pro hosting, accessibility, independent security, signed artwork packages, complete page-component systems and beta.12 signing/release remain open.

## Live drag-and-resize controls — 0.8.6.2-design-dev

The four trusted theme IDs are still exactly `noir-gold`, `velvet-plum`, `midnight-teal`, `rose-ivory`. No additional theme/duplicate is created. Their distinct CSS backgrounds and color palettes remain available.

1. **Back up your site database**, then run authenticated `/admin/setup` to apply additive `m12_cutout_placement_v1`; this adds `cutout_x`, `cutout_y`, `cutout_width` to `ac_design_settings` without dropping current settings or assets. Re-running the setup is safe; a partial MySQL ALTER can be resumed. Existing selected images are mapped from the previous Small/Medium/Large setting once.
2. Open `/admin/design`; choose an already uploaded hero cutout (transparent PNG or WebP recommended). If none is selected, the theme background remains untouched.
3. Drag the photo itself or the visible **Move ✥** handle across the live preview; pull the **↘** lower-corner handle to resize. Both work with pointer/mouse and touch. The handles accept arrow keys (Shift+arrow = ten percentage points); the labeled X, Y and Width range sliders provide keyboard-accessible fine control and live percentage readouts. Choose **Center and reset size** to restore X=50%, Y=50%, Width=80%.
4. Select a different built-in theme or color palette and the preview updates without resetting those slider values. Click **Save design changes** to commit the new geometry and homepage plaintext; this does not change the homepage draft/published status. Stored placement uses validated integer percentages (X/Y 0–100; Width 20–100). Placing a cutout near an edge can deliberately crop it inside its image frame.
5. The public `/design.css` endpoint emits the same validated X/Y/Width values as CSS custom properties; the public hero uses the matching `cutout-positioner` markup. A photo is only served publicly if it is the currently selected approved decorative asset **and** the homepage is independently published. Private preview images are never exposed by the public route.

Limitations: movement is within the hero picture region rather than an arbitrary page-wide freeform canvas; X/Y/Width are shared with the active homepage theme, not independent unsaved drafts for every theme. Background-removal automation, multiple layering, z-index management, crop masks, and undo history are not available. The included preview screenshot uses synthetic art, not a real creator photo. This is still a development build; age/consent, billing, Pro streaming and certification remain blocked.

# Visual Design Studio — 0.8.6-design-dev

**Development feature, not a production adult-content publishing workflow.** The visual studio supports **trusted built-in layouts** and private decorative photo assets. It does not execute third-party uploaded HTML/JS/PHP or treat an upload as verified adult content.

## Getting started

1. Back up a disposable test database and sign in as an authorized administrator.
2. Visit `/admin/setup`, click **Apply additive migrations** to add `m11_visual_design_v1`. This creates `ac_design_settings` and `ac_design_assets`; the previous page/member data is not reset.
3. Visit `/admin/design`. Pick a theme, accent color, placement and size. Click the large headline or paragraph in the preview to edit text directly. The plain-text inputs on the left remain usable without JavaScript. Click **Save design changes** to persist design + homepage copy as one transaction.
4. Visit `/admin/pages` to publish or unpublish the **home** page separately. Design Studio **never** silently publishes a draft homepage.
5. In **Upload photos & cutouts**, choose a local file (PNG, WebP, or JPEG, maximum 5 MiB and 4096 pixels). To use a background-removed cutout, upload your already-transparent PNG or WebP. This build **does not automatically remove backgrounds** or strip metadata. Prepare the image with an offline editor first and export only what you intend to publish.
6. New images default to **private preview**. The optional public-use confirmation checkbox is only for **non-explicit, rights-cleared decorative imagery**; selecting that box is an operator declaration, **not** independent age/performer consent verification. Uploaded images remain physically private under `storage/design-assets/`. To appear on the public home page, an image must be explicitly declared public-safe, selected in the saved design, and the homepage must be published.

## Themes, palettes and layouts

| Preset ID | Name | Distinct layout | Default accent |
|---|---|---|---|
| `noir-gold` | Noir Atelier | Dark luxury / editorial split hero | Gold `#d9ae75` |
| `velvet-plum` | Velvet Club | Centered headline with media beneath | Pink `#f19ad0` |
| `midnight-teal` | Midnight Studio | Cool cinematic / image-first reversed hero | Teal `#6ce0d3` |
| `rose-ivory` | Rose Editorial | Light magazine composition | Rose `#b76b80` |

The administrator can choose any hexadecimal six-digit accent color; all dynamic CSS values pass a strict color allowlist before entering the `/design.css` stylesheet. Uploaded **signed** external packages are still CSS/data-only: they cannot supply executable templates. The fixed built-in themes are audited PHP/CSS layouts. Template selection is a separate capability from signed package selection.

## Security and limitations

- Full website and administrator installation gate remains mandatory. All admin design routes require a current authenticated administrator with `site.settings.manage` permission and HTTPS except local development loopback. All POST changes require existing CSRF checks.
- Custom text is **plain text** and always escaped on public output. The browser's `contenteditable` preview submits only text through the normal form; no arbitrary HTML or scripts are stored. No inline style or arbitrary style attribute is accepted from the form.
- Assets are `getimagesize`/`finfo` checked, limited in bytes and dimensions, randomly named, saved with restrictive file permissions outside `public/`, and accessed through checked routes. `/admin/design/asset/{id}` is authenticated; `/design/asset/{id}` only serves the asset currently selected by the site when it is explicitly public-safe AND the home page is published. Other assets get 404.
- A background-removed cutout still needs a rights-cleared source. **Do not upload real adult performances or identity/consent documents to Design Studio.** Use a separate independently verified media publishing process once completed and legally reviewed.
- The current inline preview edits the **homepage headline and body**; inner pages remain editable via `/admin/page` (not yet visual inline editing). Drag-to-position, section/block reordering, background-removal service, layered image editor, per-page theme overrides, theme history and signed rollback are **not implemented**.
- Existing selected signed CSS themes can override base look; combining custom CSS with presets requires testing. Changes are not a substitute for the remaining production age/consent, payment, MFA, and hosting-certification gates.

**Local PHP dev server:** run `php -S 127.0.0.1:8080 -t public public/router.php` instead of launching with only `-t public`; the router is necessary for dynamic `.css` and image endpoints on the PHP development server. Apache uses `public/.htaccess` rewriting.

## Test commands

```sh
php tests/design_tests.php
php tests/ui_tests.php
python3 tests/http_smoke.py
# Only on explicitly disposable MySQL (see docs/TESTING.md):
php tests/mysql_install.php
python3 tests/mysql_http_auth.py
```

The production image source still lives exclusively under the operator's install; documentation/examples never include customer photos or private signing secrets.

## 0.8.6.1-design-dev — Keep four presets, leave hero cutouts empty (2026-11-20)

- Retain the **four existing** built-in theme keys (Noir Atelier, Velvet Club, Midnight Studio, Rose Editorial) unchanged. No duplicate themes, new module IDs, or database changes.
- The Design Studio's empty-image option is now labelled **No cutout — keep theme background**. Its preview shows **Add your cutout photo** and retains the selected layout and palette; selecting an uploaded photo replaces only the empty slot. Theme switching does not inject any example model.
- The selected hero image remains optional and can be cleared without losing the background styling; the public site uses theme-native abstract decor if no image is selected. The current implementation saves one site-wide selected hero image, **not four separately saved hero images**.
- Four revised, standalone design **concept previews** with empty hero areas are packaged separately. They retain the backdrop scenes and gallery thumbnail examples. These screenshots are concept art, **not installed PHP theme assets or production-cleared photographs**, and the thumbnail models are not imported automatically into customer sites. Actual live themes use audited CSS layouts/backgrounds.
- User-provided transparent PNG/WebP remains private on upload and requires existing public-safe confirmation, selection, and a published home page before public delivery. Adults-only media requires independent identity/consent approval and is not accepted as public Design Studio imagery.
