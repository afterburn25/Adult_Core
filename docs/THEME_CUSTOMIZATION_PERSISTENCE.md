# Private theme customization persistence

This beta.12 milestone adds only the installed database/domain foundation for later Design Studio and public-theme work. It adds no route, editor UI, asset response, public renderer, artwork, theme activation, signature or release package.

## Stored contract

`m40_theme_customization_persistence_v1` creates `ac_theme_customizations` and `ac_theme_customization_history`. Rows are owned by the stable signed-package theme ID rather than a package version or installed generation, so a safe package update does not overwrite site-local choices. The current draft uses an optimistic unsigned revision. A publication operation copies the exact canonical draft JSON into separate `published_revision`/`published_json` columns; later draft edits and history restoration cannot mutate that snapshot.

Customization JSON is inert, bounded data under `adult-core-theme-customization-v1`. It accepts only the eleven roles defined by `ThemePackageBlueprint`, respects each role's single/list cardinality, and stores sparse assignments. A `none` source is accepted as an editing instruction but canonicalizes to assignment omission. Removing or replacing an assignment never deletes local design assets or signed package bytes.

An assignment source is exactly one of:

- `package`, with an asset path already declared for that exact role by the validated signed blueprint;
- `design`, with a positive site-local `ac_design_assets.id`; or
- `none`, which removes the assignment rather than retaining a tombstone.

Each retained assignment has exact desktop/tablet/mobile values for x/y, scale, alignment, visibility and layer. Opacity is bounded to 0–100; brightness and contrast to 0–200. Shadow, glow, outline and soft-fade values are closed enums. Unknown keys, themes, slots, package paths, source forms, transforms and effects fail closed. No HTML, CSS, URL, executable template or remote source is accepted.

Draft saves require the referenced local design assets to exist. Publication additionally requires every design asset to have the existing `public_ok` decorative-use confirmation. This does not create a public delivery route or prove the bytes safe for any future renderer; later milestones must reuse the existing exact-file safety checks and reauthorize publication inputs.

## Installation, recovery and rollback

Authenticated **Admin → Setup** applies m40 after the current design schema and m39 release schema. Site Health reports only whether the generic monitored migration is present. The signed schema contract advances append-only to revision 19, and the signed migration registry binds canonical m40 source plus forward verification, rollback and rollback verification.

Full-site encrypted backup/restore includes both tables through the existing complete-database mechanism. Focused tests cover canonical validation, SQLite-compatible repository SQL when the driver is available, disposable MySQL/MariaDB migration/revision/history/publication behavior, installation rollback/reapply and exact backup recovery. Rollback drops only m40 tables and its marker, so operators must back up first if customization state matters.

All ten commercial gates remain open. CI or disposable database evidence is not real Lite cPanel, Pro VPS, accessibility, independent security, public-theme or release acceptance.
