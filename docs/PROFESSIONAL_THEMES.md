# Professional Themes and Marketplace — beta.9 development

## Beta.12 blueprint and safe-artwork boundary increments

Each of the six source manifests now explicitly declares a signed `payload/theme.json` v1 blueprint. The contract fixes all required page IDs, background/cutout slot roles, singular versus list-valued assets, desktop/tablet/mobile transforms, z-order and bounded effects. `PackageVerifier` validates it both from the uploaded ZIP and from installed bytes during normal signed-generation rechecks. A CSS-only theme that does not declare the blueprint remains compatible; a theme cannot smuggle an undeclared blueprint or refer to a URL, executable template or unsigned asset.

Artwork-bearing packages now also pass strict decoded MIME/dimension checks, with actual transparency required for creator cutouts. The active runtime exposes only fixed logical keys from a freshly reverified installed generation at `/theme-asset/<logical-key>`; manager preview uses `/admin/theme-preview-asset/<logical-key>?id=<package-id>`. Neither route accepts a package path. These six checked-in blueprints deliberately remain `contract-only-empty`, contain no artwork and therefore resolve no route content. They must not be sold, signed or described as completed themes on that basis. A later packaged-artwork milestone must change the mode to `packaged`, supply independently signed people-free backgrounds, and keep creator cutouts optional/removable. No renderer, Design Studio persistence/UI or release package is part of this increment.

The separate [private theme customization persistence](THEME_CUSTOMIZATION_PERSISTENCE.md) increment now supplies m40 draft/history/publication storage against this vocabulary. It still supplies no editor UI, asset route, renderer, artwork, activation, signature or release package.

This increment adds six responsive, image-free theme directions to the authenticated **Add-ons and themes** workspace:

| Package ID | Direction | Access label | Desktop layout | Mobile layout | Compatibility |
|---|---|---|---|---|---|
| `midnight-luxury` | Midnight Luxury | Premium | Editorial split | Stacked editorial | Lite / Pro, core 0.8.6+ |
| `neon-nights` | Neon Nights | Free | Neon stage | Stacked stage | Lite / Pro, core 0.8.6+ |
| `red-velvet` | Red Velvet | Premium | Cinema panel | Stacked panel | Lite / Pro, core 0.8.6+ |
| `pink-obsession` | Pink Obsession | Free | Playful grid | Stacked cards | Lite / Pro, core 0.8.6+ |
| `monochrome` | Monochrome | Free | Gallery grid | Stacked gallery | Lite / Pro, core 0.8.6+ |
| `cyber-afterdark` | Cyber Afterdark | Premium | Asymmetric console | Stacked console | Lite / Pro, core 0.8.6+ |

The cards and full-page desktop/mobile previews are release-bound discovery material. They do not install, purchase, select or activate anything. The source packs contain CSS and JSON only; they contain no model photography, external fonts, trackers, templates, PHP or JavaScript. An exact runtime preview copy lives under `src/Theme/catalog/` because authenticated runtime upgrades intentionally do not replace top-level publisher source-pack directories; regression tests require both copies to remain byte-identical.

## Build and install a real signed theme

The repository contains unsigned publisher source under `themes/<package-id>/`. A maintainer with the separately controlled `adult-core-studio` private key can create a package offline:

```sh
php scripts/build-signed-package.php \
  themes/midnight-luxury/manifest.json \
  themes/midnight-luxury/payload \
  /secure/offline/adult-core-studio-private.pem \
  /secure/output/midnight-luxury-1.0.0.zip
```

Never put that private key in this repository, a release ZIP, GitHub Actions, or the installed site. The site owner installs only the corresponding public key as `config/trusted-publishers/adult-core-studio.pem`, then uploads the signed ZIP through `/admin/packages`. A freshly installed theme remains disabled. Preview its exact verified bytes, then use the existing CSRF-protected package action to activate it.

No pre-signed theme packages or publisher public key are committed in this development increment. Consequently, a catalog preview is not proof that a separately delivered ZIP was signed, purchased or installed. The Free/Premium badge is descriptive catalog metadata only. Adult Core does not implement a theme checkout, payment grant or download service here; premium distribution and entitlement remain owner/provider dependencies.

## Activation, update and rollback

- Activation re-verifies publisher trust, every signed byte, edition, core version, capabilities and dependencies. Selecting one theme disables the prior theme in the private package registry.
- Theme selection changes only signed CSS state. Existing Design Studio text, private/public layout snapshots, navigation, color/typography records and decorative asset records remain in their current database/storage locations.
- A signed update requires the current theme to be disabled and must retain ID, publisher and product identity. The previous signed generation is retained privately.
- **Restore previous signed version** verifies both generations and restores the older bytes while leaving the theme disabled. The administrator must explicitly preview and activate it again.
- A source-pack catalog card never bypasses these package operations. A package with a colliding ID but another publisher is shown as needing attention.

## CSS and metadata security

Optional signed `theme_catalog` metadata has an exact bounded schema: description, Free/Premium label, one audited desktop layout ID, one audited mobile layout ID, four colors and two-to-four short feature labels. Unknown fields—including remote image fields—are refused.

Theme CSS must include `payload/assets/theme.css`. Admission and installed-byte verification reject invalid UTF-8, control bytes, `@import`, every `url(...)` fetch, `expression(...)`, `javascript:`, `behavior:`, `-moz-binding` and embedded style tags. This intentionally prevents remote photos, fonts, tracking pixels and legacy CSS execution. It is still CSS presentation, not a sandbox for executable extensions.

## Acceptance and remaining gaps

Run:

```sh
php tests/professional_theme_tests.php
php tests/package_tests.php
php tests/ui_tests.php
python3 tests/mysql_http_auth.py  # disposable MySQL/MariaDB fixture only
```

The installed browser fixture verifies all six cards, distinct desktop/mobile miniatures, a full catalog preview at desktop and 390 px, exact installed signed-theme preview and screenshot artifacts. Real cPanel/VPS theme installation, cross-browser/accessibility review, offline publisher signing, premium distribution/entitlement, independent security review and a packaged beta.9 candidate remain separate acceptance work. No commercial gate is closed.
