# Separated Theme Artwork Topology

Theme Blueprint v2 packages may add a bounded set of independent artwork slots without changing the eleven-slot v1/v2 base contract. The optional role names are fixed by the core:

- `decorative_overlays`
- `lighting_overlays`
- `texture_overlays`
- `theme_decorations`
- `section_transitions`

Each optional role is a list slot with the existing strict `background` image policy, responsive transforms, bounded layer ordering and effect enums. Existing `hero_background`, `section_backgrounds`, `gallery_preview_backgrounds`, `membership_banner_backgrounds`, `gallery_banner_background`, `membership_banner_background` and `footer_background_optional` roles continue to provide environment, gallery-placeholder and membership-banner art. Creator cutouts remain separate typed slots.

Optional roles are valid only in v2. V1 still requires exactly its original eleven roles. A v2 package must still include every base role and may include each optional role at most once. Pages must explicitly list every optional role they use; an unlisted layer is not rendered.

Artwork references remain signed package-local paths under `assets/`. Admission decodes every referenced still image, enforces MIME/extension agreement, dimensions, byte and aggregate pixel budgets, and rejects unknown fields, duplicate paths, remote URLs, traversal, animation, markup, CSS and executable data. Installed delivery continues through the normal freshly verified generation, exact file inventory, signature and per-file hash checks.

The Design Studio exposes declared optional roles as separate theme-artwork layers. Owners may replace them with eligible local design images, position and scale them per breakpoint, control their bounded layer order and effects, or remove an override to recover the signed package default. Replacing or removing a layer never mutates the signed environment image.

Theme update, rollback and interrupted-transition recovery decode every retained m40 private draft, immutable publication snapshot and history revision against the target generation before any rename journal is created or completed. A selected-database-and-theme-scoped MySQL/MariaDB advisory mutex is shared by save, restore, publish, unpublish and package-transition compatibility/commit, closing the mutation/rename race without colliding with an unrelated database on shared hosting. Process ownership tracking refuses the database server's same-session re-entrant named-lock behavior and exception-safe release clears both server and process ownership. A target that removes a retained role fails closed. Owners must first remove or explicitly migrate every affected retained revision; compatible generations preserve the bytes unchanged.

The renderer accepts optional roles only through an opaque capability created after fresh verification of the selected installed generation. It binds the exact signed manifest/signature digest, theme ID, generation ID, page ID and canonical complete-blueprint projection. Public composition accepts that capability rather than an ordinary blueprint array. The visible page projection must exactly equal its authorized projection; adding a role to both caller-visible lists or replaying authorization from another generation does not grant it.

This contract provides topology only. It does not claim that repository source packs contain production artwork or that an unsigned source pack is installable. Package authors must supply and sign rights-cleared image bytes separately.
