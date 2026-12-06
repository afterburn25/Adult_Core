# Private theme customization persistence

This beta.12 work includes the installed database/domain foundation, private administrator slot editor and a bounded public consumer for the immutable publication snapshot. The public consumer covers seven marketing pages plus the signed legal/safety page, signed logical package assets and exact-role `public_ok` local design images. Fixed privacy, terms, support, legal-safety and report-content aliases reuse that policy role. It adds no artwork package, signing authority or release package.

## Private Design Studio integration

`/admin/design/theme-slots` requires the existing `site.settings.manage` authority, authenticated session/MFA gate, CSRF on every mutation, and no-store/noindex/CSP response boundary. It enumerates only freshly verified installed signed blueprints. Background/environment roles and creator-cutout roles are presented separately, while an inert layer panel shows current per-device layer values.

Source replacement changes only `source` and preserves the selected assignment's responsive transforms/effects. Creator previews provide pointer move/resize handles for the selected desktop, tablet or mobile breakpoint; the adjacent bounded number fields remain the keyboard-accessible and server-authoritative controls. Removal submits `none`, which the domain canonicalizes to omission; it cannot unlink uploaded or package bytes. The browser's bounded undo/redo stack and preview-without-cutouts toggle affect only unsaved private editor state. Server validation remains authoritative.

The marketplace's **Replace Creator Images** action opens a separate five-step batch workflow over the same domain and repository. A private server session holds at most eight uploaded asset IDs plus inert candidate JSON for 30 minutes. Batch upload, role assignment, responsive adjustment and preview never save m40; only final confirmation performs one optimistic draft save using the revision captured at start. The wizard accepts no background role or caller path, strips demo package references, and never publishes, activates or deletes anything.

The creator replacement upload accepts transparent PNG/WebP, reuses `DesignImages` byte/dimension/metadata/private-storage controls, then additionally decodes the image through `ThemeImagePolicy` to require actual alpha. Package previews are resolved from fixed logical keys, and local previews reuse the authenticated design-asset route. Publication continues to require `public_ok` for every referenced local asset and copies only a saved revision.

Every m40 mutation now enters through `PackageStore` under the package lock and then the database/theme mutex. The exact signed installed generation and blueprint are reverified after both locks are held; guarded repository methods refuse a released mutex, a different PDO connection or another theme ID. Package install, update, rollback, recovery and removal use the same order, so an update cannot commit between blueprint verification and a Studio save. Removal intentionally leaves the stable-ID rows and history intact. Reinstall validates all retained documents against its signed target blueprint before creating install staging or registry state, preserving compatible rows and refusing incompatible roles.

## Stored contract

`m40_theme_customization_persistence_v1` creates `ac_theme_customizations` and `ac_theme_customization_history`. Rows are owned by the stable signed-package theme ID rather than a package version or installed generation, so a safe package update does not overwrite site-local choices. The current draft uses an optimistic unsigned revision. A publication operation copies the exact canonical draft JSON into separate `published_revision`/`published_json` columns; later draft edits and history restoration cannot mutate that snapshot.

Customization JSON is inert, bounded data under `adult-core-theme-customization-v1`. It accepts only the eleven roles defined by `ThemePackageBlueprint`, respects each role's single/list cardinality, and stores sparse assignments. A `none` source is accepted as an editing instruction but canonicalizes to assignment omission. Removing or replacing an assignment never deletes local design assets or signed package bytes.

An assignment source is exactly one of:

- `package`, with an asset path already declared for that exact role by the validated signed blueprint;
- `design`, with a positive site-local `ac_design_assets.id`; or
- `none`, which removes the assignment rather than retaining a tombstone.

Each retained assignment has exact desktop/tablet/mobile values for x/y, scale, alignment, visibility and layer. Opacity is bounded to 0–100; brightness and contrast to 0–200. Shadow, glow, outline and soft-fade values are closed enums. Unknown keys, themes, slots, package paths, source forms, transforms and effects fail closed. No HTML, CSS, URL, executable template or remote source is accepted.

Draft saves require the referenced local design assets to exist. Publication additionally requires every design asset to have the existing `public_ok` decorative-use confirmation. The public exact-role delivery route reauthorizes the active signed generation, immutable assignment and current flag on every request, then reuses the existing filename/MIME/size/metadata checks against private disk. Package sources must resolve through the exact role's non-demo public catalog. Draft references alone never authorize delivery.

The public scene consumes page-specific backgrounds even without a customization snapshot, preserving environment art when creator images are absent. It consumes cutouts only from an explicit publication. Dynamic placement CSS contains bounded numeric values only; effect enums select fixed core styles. Sign-in and authenticated member shells remain core-owned. A freshly verified stable ID may select fixed core palette/name/family chrome, but publisher theme CSS, artwork, labels, customization and markup never enter those surfaces.

## Installation, recovery and rollback

Authenticated **Admin → Setup** applies m40 after the current design schema and m39 release schema. Site Health reports only whether the generic monitored migration is present. The signed schema contract advances append-only to revision 19, and the signed migration registry binds canonical m40 source plus forward verification, rollback and rollback verification.

Full-site encrypted backup/restore includes both tables through the existing complete-database mechanism. Focused tests cover canonical validation, SQLite-compatible repository SQL when the driver is available, disposable MySQL/MariaDB migration/revision/history/publication behavior, installation rollback/reapply and exact backup recovery. Rollback drops only m40 tables and its marker, so operators must back up first if customization state matters.

All ten commercial gates remain open. The six stable IDs now have distinct core-owned component/page systems and installed responsive fixtures, but CI or disposable database evidence is not real Lite cPanel, Pro VPS, accessibility, independent security or release acceptance. Dynamic gallery/video data integration, owner-host validation, signed theme distribution and beta.12 packaging remain future work.
