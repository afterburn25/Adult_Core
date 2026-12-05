# Signed Theme Blueprint v2

Theme Blueprint v2 is a backward-compatible, signed, data-only page-composition contract. It lets a verified theme package arrange a bounded set of core-rendered sections without supplying templates, HTML, JavaScript, PHP, CSS declarations, copy, prices, media URLs or remote resources.

This is an implementation contract, not a claim that six production v2 theme packages have been signed or distributed. The six bundled publisher-source themes declare v2 at version `1.2.0`, but they become installable package authority only after an authorized offline signer creates independently delivered ZIPs whose manifest, blueprint and asset hashes agree.

## Signed declaration and document

The package manifest opts in with exactly:

```json
{
  "theme_blueprint": {
    "schema": "theme-blueprint-v2",
    "path": "theme.json",
    "asset_mode": "packaged"
  }
}
```

`theme.json` keeps the exact top-level keys `schema`, `pages` and `slots`. Its schema is `adult-core-theme-blueprint-v2`. The existing eleven slot records and decoded-image rules are unchanged. The declaration and document schema must match; a v1 declaration cannot authenticate a v2 document or the reverse.

Package signature verification, per-file SHA-256 records, installed-generation verification and active-generation rechecks are unchanged. V2 adds no alternate asset, code or provenance path.

## Page contract

V2 retains the ten exact page IDs from v1:

- Public composition: `home`, `galleries`, `videos`, `about`, `updates`, `membership`, `contact`, `legal_safety`.
- Protected core shells: `signin`, `member_dashboard`.

`privacy`, `terms`, `support`, `legal-safety` and `report-content` remain core route aliases for the one signed `legal_safety` profile. They do not create additional publisher routes.

Every v2 page has exactly `id`, `layout`, `profile`, `sections` and `slots`. Existing layout and slot-role checks remain in force. Public pages contain two to six sections, start with `hero`, and contain one `owner-content`. Legal/safety also contains `safety-links`. Protected sign-in and member-dashboard records must use profile `protected` and an empty section list; theme packages cannot compose credential or authenticated account markup.

Page profiles are closed, page-specific enums:

| Page | Profiles |
| --- | --- |
| Home | `showcase`, `editorial` |
| Galleries | `catalog`, `masonry` |
| Videos | `streaming`, `cinema` |
| About | `profile`, `editorial` |
| Updates | `journal`, `feed` |
| Membership | `access`, `comparison` |
| Contact | `support`, `direct` |
| Legal/safety | `policy`, `safety` |
| Sign-in / member dashboard | `protected` only |

## Section contract

Every section contains exactly:

```json
{
  "id": "lead",
  "component": "hero",
  "variant": "split",
  "asset_key": "hero_background",
  "text_tokens": ["page_eyebrow", "page_title", "theme_name"],
  "actions": ["join", "signin"]
}
```

- `id` is a bounded local identifier, unique within the page.
- `component` selects one core renderer: `hero`, `owner-content`, `highlights`, `callout` or `safety-links`. Components are page-allowlisted and cannot repeat.
- `variant` selects only a fixed core style for that component. It is not a CSS string.
- `asset_key` is either `null` or an existing v1 signed slot role assigned to that page. It is never a path or URL. Actual bytes still resolve through the verified logical asset catalog and exact-role public delivery boundaries.
- `text_tokens` name server-owned or owner-published content sources. They never contain package copy. Allowed tokens are component-specific: `page_eyebrow`, `page_title`, `page_body`, `site_name`, `theme_name`, `content_heading`, `published_highlights`, and `safety_summary`.
- `actions` select fixed core route IDs only: `join`, `signin`, `report`, `privacy`, `terms`, `support`, `galleries`, `videos`, `about`, `updates`, or `contact`. Packages cannot supply labels, query strings or destinations.

Hero variants are `split`, `centered`, `cinematic`, and `collage`; owner-content variants are `panel`, `editorial`, `timeline`, and `cards`; highlight variants are `grid`, `rail`, and `strip`; callout variants are `banner`, `poster`, and `ticket`; safety-link variants are `compact` and `stacked`.

## Rendering and safety behavior

The server revalidates the v2 presentation vocabulary when composing the public page and again inside the layout boundary. Caller-supplied composition arrays are ignored. Markup and fixed routes come only from `Layout`; styling comes only from the shipped core stylesheet.

Owner page title/body and existing structured page output remain the content authority and are escaped through the existing renderer. V2 does not fabricate membership prices, plans, galleries, videos or private media links.

The existing signed image-slot rules are unchanged:

- Demo creator cutouts require actual transparency, remain `demo=true` and `public_default=false`, and never enter the public asset catalog automatically.
- A section that selects a background role continues to resolve its signed `public_default` environment asset even when no creator cutout is assigned.
- Local creator replacements require the existing explicit public-safe publication snapshot and exact-role delivery reauthorization.

For v2, a section's non-null `asset_key` also selects the placement boundary. The server resolves that role only from the verified package public-default catalog or the immutable published customization, then emits the resulting image inside that exact core-owned section. If two signed sections select the same role, the core renderer may repeat the same authorized layer in both bounded containers; no new asset authority is created. Roles retained only for v1 compatibility and not selected by a v2 section are not rendered. The only page-level v2 overlays are a closed core-owned set of creator-cutout roles on Home, Videos and Updates; the role must still be assigned to that signed page, explicitly published and public-safe, while package demo cutouts remain excluded. This keeps independently replaceable creator layers without letting an unused background or publisher-selected role escape into the global scene.

The placement wrapper and responsive containment rules live in shipped `public/assets/theme-public-components.css`. Its fixed core tokens provide a high-opacity dark surface for five dark themes and a light surface for Private Obsession's dark typography; packages cannot change those contrast surfaces. First/hero section images are explicitly eager/high-priority, while below-fold section images are lazy with asynchronous decode. Packages still cannot supply CSS or URLs. A missing, demo-only, revoked, unpublished or hash-invalid assignment simply leaves the section artwork-free; owner content and the rest of the theme remain usable. V1 retains its existing global scene markup without v2 section wrappers.

## V1 compatibility

`theme-blueprint-v1` and `adult-core-theme-blueprint-v1` remain accepted unchanged. V1 pages continue through the existing fixed core composition and emit a v1 presentation identity. No migration or database rewrite is required because blueprint bytes remain inside the independently verified installed package generation.

An update from v1 to v2 is an ordinary newly signed package generation: the manifest, `theme.json`, file hashes and signature must all agree. Rollback retains the existing signed-generation behavior.

## Hosting and acceptance status

V2 has focused rejection tests and a disposable signed HTTP/DB/Chromium fixture that publishes real inner pages and checks exact section-role maps, runtime `public_ok` revocation, lazy loading and worst-case light/dark artwork contrast across all six themes at desktop, tablet and mobile widths. That evidence does not replace real Apache/cPanel or VPS acceptance, publisher signing, independent accessibility/cross-browser review or beta.12 release packaging. All commercial gates remain open.
