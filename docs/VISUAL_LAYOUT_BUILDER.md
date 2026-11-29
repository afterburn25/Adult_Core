# Visual Layout Builder

This shared Lite/Pro feature provides a structured homepage editor. It is independent of the legacy theme, private member media, licensing and payment workflows.

## Setup and editing

1. Back up the installed site. Open **Site setup** and apply the additive visual draft and publication migrations. They are repeatable and do not publish any content.
2. Open **Design Studio**. Add a row with one to six columns, or insert an editable starter section.
3. Add text, design-library images, dividers and spacers. Click text to edit it. Use the move handle, arrow buttons or destination selector to reorder elements. Split, merge, resize and duplicate columns and rows without changing the existing published layout.
4. Set backgrounds, padding, spacing, text sizes, font families, weights, colors and alignment. Images can be resized and aligned. Text may use semantic heading roles.
5. Use Desktop, Tablet or Phone and Clean preview to inspect the draft. The previews simulate content widths; they are not full browser emulation.
6. Choose **Save private draft**. Changes are saved with a revision check, so a stale tab cannot silently overwrite another administrator's changes.

## Publication

The publication panel is separate from the editor. It publishes only the most recently saved draft, not changes that are still in the browser.

- Confirm that the saved text and images are suitable for public use. Only the decorative design-library assets explicitly approved for public use can be published.
- Select **Publish saved layout**. The underlying homepage must also be published in Pages.
- Subsequent draft saves do not modify the published snapshot. Repeat publication to replace it.
- Select **Remove published layout** to restore the original theme, hero and information cards without deleting the draft. The page's published status is not changed.
- Public decorative image delivery checks the published homepage, snapshot reference and current public-use flag. Existing file metadata and storage validation remain in effect. The editor does not authorize access to private member media.

## Scope and validation

The initial builder is homepage-only. The shared site header/footer, title and navigation remain managed by existing controls. The bounded data format supports 30 rows, six columns per row, 20 elements per column, 200 elements total and 128 KiB of JSON. No executable templates, arbitrary HTML/CSS or external image URLs are accepted. Previous version-one drafts remain compatible with optional appearance fields.

Regression coverage includes layout validation, safe rendering, repeatable SQL migrations, stale writes, publication isolation, decorative asset revocation and encrypted backup/restore of draft and published revisions. Browser-level interaction testing and production deployment verification remain separate release gates.
