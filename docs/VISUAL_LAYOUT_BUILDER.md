# Visual Layout Builder

This shared Lite/Pro feature provides a structured homepage and individual CMS page editor. It is independent of the legacy theme, private member media, licensing and payment workflows.

## Setup and editing

1. Back up the installed site. Open **Site setup** and apply the additive visual draft and publication migrations. They are repeatable and do not publish any content.
2. Open **Design Studio** for the homepage, or use **Visual editor** beside an existing page in **Pages**. Add a row with one to six columns, or insert an editable starter section.
3. Add text, design-library images, dividers and spacers. Click text to edit it. Use the move handle, arrow buttons or destination selector to reorder elements. Split, merge, resize and duplicate columns and rows without changing the existing published layout.
4. Set backgrounds, padding, spacing, text sizes, font families, weights, colors and alignment. Images can be resized and aligned. Text may use semantic heading roles.
5. Use Desktop, Tablet or Phone and Clean preview to inspect the draft. The previews simulate content widths; they are not full browser emulation.
6. Choose **Save private draft**. Changes are saved with a revision check, so a stale tab cannot silently overwrite another administrator's changes.

## Reusable sections and workspace

- The editor is arranged as **Components**, the live **Canvas**, and **Layers & properties**. Use the two panel controls in the preview toolbar to collapse either side independently. Panel choices are temporary editing preferences and do not alter the private layout or published site. Clean preview hides both panels; returning to editing restores the previous choices.
- Save the page draft before copying a row to the private section library. Choose the saved row and a name, then select **Save reusable section**.
- Insert a saved section into any page from the builder toolbar. Choose **Insert position** to place the copy before an existing row or at the end of the layout. Position choices follow the current private draft and insertion is undoable. Each inserted section is an independent editable copy; removing the library entry does not delete inserted copies.
- Use **Expand editor** for a larger editing workspace; Escape restores the normal view.
- Drag the palette's text, image, spacer or divider into a column to insert it at that position. Column add buttons remain available for keyboard and touch users.
- The library shows used capacity (50 named sections maximum, 16 KiB per saved section). Rename or duplicate an entry without changing any previously inserted copy. Stale renames are rejected, and section-management actions require a saved canvas with no autosave in progress. Its data is included in the encrypted database recovery tests.

## Buttons, galleries and row movement

- Add a **Button** widget for a local page or membership destination. Change its label, alignment and solid/outline style. Supported destinations include /, /join, /members/login, /members, /members/library and /p/your-page. External URLs, scripts and administrator paths are not accepted.
- Select an uploaded decorative image and add a **Gallery** widget. Add up to eight images, reorder them, set alternative text, and adjust the grid from one to four columns. Each image must exist locally and must be explicitly approved before public publication; revoked images are not served.
- The layout-wide image limit is 200 image references, including images inside galleries.
- Drag a row's **Move row** handle onto another row's toolbar to reorder entire sections, or use the arrow controls.

## Autosave and revision history

- Enable **Automatically save private drafts after editing** to save after 1.5 seconds of inactivity. Autosave is opt-in for the open editor and never publishes changes.
- If a session or revision conflict prevents saving, autosave stops and preserves the current browser document. Resolve the conflict before continuing. Reloading can discard unsaved changes.
- After an automatic save, reload to refresh the publication, section-copy and history forms. Their old revision controls are deliberately not rebound.
- The history migration preserves the current draft and retains up to 30 subsequent saved revisions per page. Restore an earlier revision as a new private draft; the published snapshot is unchanged.
- History is scoped to stable CMS page IDs and removed when its page is deleted. Draft history is included in encrypted database backup and recovery testing.

## Publication

The publication panel is separate from the editor. It publishes only the most recently saved draft, not changes that are still in the browser.

- Confirm that the saved text and images are suitable for public use. Only the decorative design-library assets explicitly approved for public use can be published.
- Select **Publish saved layout**. The underlying page must also be published in Pages. Each page has its own independent draft and publication snapshot.
- Subsequent draft saves do not modify the published snapshot. Repeat publication to replace it.
- Select **Remove published layout** to restore the original page presentation without deleting the draft. For the homepage, this includes the original hero and information cards. The page's published status is not changed.
- Public decorative image delivery checks the published homepage, snapshot reference and current public-use flag. Existing file metadata and storage validation remain in effect. The editor does not authorize access to private member media.

## Scope and validation

The builder supports the homepage and existing CMS pages. Each non-home page is keyed by its stable page ID, so renaming its slug does not lose its draft. Removing that page deletes its layout. Shared decorative header and footer layouts are editable independently. Built-in site identity, title, navigation, account links and footer attribution remain managed by existing controls. Non-home public images use page-scoped delivery URLs and cannot be authorized by another page's draft. The bounded data format supports 30 rows, six columns per row, 20 elements per column, 200 elements total and 128 KiB of JSON. No executable templates, arbitrary HTML/CSS or external image URLs are accepted. Previous version-one drafts remain compatible with optional appearance fields.

Regression coverage includes layout validation, safe rendering, repeatable SQL migrations, stale writes, publication isolation, decorative asset revocation and encrypted backup/restore of draft and published revisions. A separate Chromium smoke workflow exercises the editor using a synthetic local fixture. Run it from a checkout with Node.js and Chromium using `CHROMIUM_BIN=chromium node tests/visual_layout_browser.mjs`. This is not a replacement for full authenticated browser, touch-device and production deployment verification.

### Custom colors and row background images

- Choose a custom six-digit RGB color for a row or text element with the native color picker. Reset returns to the selected preset.
- Select a library image, then choose **Use selected image as background** on a row. Choose cover or contain and adjust opacity from 0 to 100 percent. Removing the background does not delete the media asset.
- Public background images use the same published-snapshot authorization as gallery images; revoked assets are not served. Custom colors are emitted through a same-origin stylesheet from the published snapshot only, without arbitrary CSS or inline styles.

### Responsive styling and image placement

- Set independent text sizes and image widths for tablet (761–1024 CSS pixels) and phone (760 CSS pixels or less). Unset overrides inherit the desktop size, or the tablet override on phones. Reset a device override to restore inheritance.
- Use the row's vertical alignment and phone column order controls to change presentation. Desktop and tablet column order remains unchanged. Reverse phone order changes visual presentation only; screen readers retain document order.
- Rotate images from -180 to +180 degrees, adjust horizontal and vertical offsets within 48 pixels, select layer 0–5, and round corners up to 48 pixels. Drag the image position handle to adjust the offsets with a pointer; sliders provide keyboard access. The clean preview shows the resulting placement.
- Placement remains relative to the structured row, not an unrestricted absolute-position canvas. Images are clipped at row boundaries. A higher layer can overlap other row content, so check the preview before publishing.

### Shared header and footer

Apply the shared header/footer migration in Site setup. Open **Shared header** or **Shared footer** from the visual builder. Each region has an independent private draft, opt-in autosave and an explicit publication snapshot. Publishing a region displays its custom content on published public CMS pages alongside the original navigation or footer attribution. Removing the published region restores the original shell without discarding the draft.

Shared regions support the existing element palette, responsive controls, and saving and inserting reusable sections. Each shared region retains its own latest 30 private draft revisions after applying the shared history migration. Restoring an earlier revision creates a new private draft without changing either published region. Shared image delivery is scoped to the exact published region and the asset's current public approval. Encrypted recovery coverage includes both regions and their separate draft/publication states. Member account screens and administration retain their original shells.

### Custom navigation

Apply the custom navigation migration in Site setup, then open **Custom navigation** in Design Studio. Add existing published, menu-visible pages, reorder links by dragging or arrow buttons, and optionally replace their display labels. Blank labels use the current page title. Save a private menu, then explicitly publish the saved revision. Restore default navigation to return to the existing CMS menu without deleting the custom draft.

The custom menu stores stable page IDs, not external URLs. Renaming a page preserves the link, and hidden, unpublished or deleted pages are omitted from the live menu. Home, sign-in and membership access remain in the built-in header. Up to 30 custom links are supported; the candidate selector displays up to 100 eligible pages. Each link can be assigned to an existing top-level page as its dropdown parent. One nested level is supported; a parent cannot become a child while it has children. Removing a parent from the editor promotes its children to top-level links. Hidden, draft or deleted parents suppress their whole public dropdown; hidden children are omitted individually. The live menu uses native disclosure controls with keyboard and touch support, and automatically opens the dropdown containing the current page.

### Nested content containers

Add a **Container** from the element palette or column controls to group up to 12 widgets within a column. Choose a vertical stack or a horizontal row, and set its background, padding and spacing. Horizontal groups stack on phone screens. Use the existing controls to add, edit, duplicate, reorder or move widgets into and out of a container. **Ungroup container** preserves its children in the parent column if the column has enough room.

Containers support one nested level; a container cannot contain another container. Child widgets count toward the existing 200-widget and 200-image document limits, including nested gallery images. Public image authorization and custom text color rendering traverse the nested widgets. Existing layouts need no data migration.

### Device visibility and responsive row spacing

Each row, column and widget (including a container's children) has **Show on desktop**, **Show on tablet**, and **Show on phone** controls. Uncheck a device to hide that content at its corresponding viewport size. The editing canvas always retains the controls; clean preview shows only the selected device's visible content. Desktop begins at 1025 CSS pixels, tablet spans 761–1024 pixels, and phone ends at 760 pixels.

Rows also support separate tablet and phone gap and padding overrides (0–64 pixels). Phone inherits the tablet override if there is no phone override; otherwise the base row spacing is used. Reset a device override to restore inheritance. Hidden columns retain their stored grid widths, while visible columns share the available space.

Visibility is presentation only. It is not an access-control mechanism: hidden text remains in published HTML and decorative image references still require public approval before publication. Do not use device visibility to conceal sensitive information.

### Free-position canvas

Add a content container and choose **Free** as its direction. Set the canvas height from 160 to 800 pixels, then use the move and resize handles in the canvas or the individual widget's X, Y, width and layer controls. Positions and widths are percentages of the container, and layers range from 0 to 5. Use the alignment controls to align a widget left, center, right or top, stretch it to the full width, or move it to the highest or lowest layer. These controls are available in the full widget editor and in direct desktop/tablet canvas editing. Each change is undoable; widgets sharing a layer may still overlap. Focus **Nudge with arrow keys** and use the arrow keys to move one percentage point, or hold Shift to move five. Position stays within the same horizontal and vertical bounds, focus remains on the nudge control, and a boundary no-op does not create another history entry. The editor clamps horizontal placement so a widget's box stays within the canvas width; vertical placement is capped at 90% of its height.

Expand **Align or space multiple widgets** and select at least two widgets in the same free-position container. Align their edges or centers to the canvas, space them horizontally across its width when their combined widths fit, or distribute their vertical top anchors from 0–90%. Vertical anchor spacing does not account for content height; inspect overlap. Selected widgets are outlined on the canvas, with a live selected count in the group controls. Selection is temporary and clears after an edit. Match all selected widgets to the smallest or largest selected width using the corresponding group action. Widening shifts widgets left only as needed to keep them within the canvas. Move the selected group left, right, up or down by up to five percentage points. Every selected widget receives the same displacement, clamped by the nearest group boundary, so their relative positions are retained. Each group operation is a single undoable change. Direct canvas mode offers only currently visible widgets.

In the full free-position widget editor or direct desktop/tablet canvas, choose **Snap pointer movement to grid** to show 5% or 10% guides and snap pointer moves and resizes. Hold Alt during a drag to temporarily bypass snapping. Canvas boundaries take priority over grid increments. The preference is shared across free stages in the current editor session, is not saved in the layout, and never appears in clean preview or published pages. Existing widget positions are unchanged until moved or resized. Enable **Snap to nearby widgets** to align horizontal edges or centers and vertical top anchors within two percentage points of another widget in the same free container. Temporary guide lines indicate the match during a pointer move. The nearby-widget snap is evaluated after grid snapping, respects boundaries, and is bypassed with Alt. These guides are editor-only and do not account for widget content height.

Expand **Canvas layers** to inspect the stack from front to back. Select a widget to outline it without altering the draft, and choose its layer (0–5) from the list. Widgets on equal layers are listed in reverse document order. Layer changes are undoable. The panel is available in the full editor and desktop/tablet direct canvas and excludes device-hidden widgets in direct mode. Selection is an editor-only aid, not published metadata. Use **Lock pointer movement** to temporarily disable a widget's drag and resize handles. The lock affects pointer geometry only: explicit alignment, layer, group, structural and full widget controls still work. It is not saved or published, and undo/redo or reloading clears locks for restored widget objects.

Choose **Canvas zoom** (50–200%) in direct editing or clean preview to magnify or shrink the workspace without changing layout geometry. The selected device width is retained within the available viewport, pointer movements use the scaled bounding rectangle, and zoom is a temporary editor preference. Return to 100% for ordinary sizing. Zoom is inactive in the full widget editor. **Show canvas rulers** adds noninteractive percentage markings to both axes of free-position stages, independently of grid snapping. Rulers are temporary and never shown in clean preview or published pages.

Free placement applies on desktop and tablet. On phones, the same widgets return to a vertical stack in document order. Free mode permits deliberate overlap and clips overflowing content, so check the clean preview before publishing. Container gap and padding are not used in free mode. Returning to a normal container layout preserves the saved widget coordinates for later use. The existing 12-widget container limit, overall layout limits and decorative image authorization remain unchanged.

### Full-layout templates and portable exchange

Apply the private page-template migration in Site setup. The **Full-layout template library** below the visual editor stores up to 30 named layouts. Save an entire previously saved homepage, page, header or footer draft, including its local image references. Apply a template to any editable region after confirming replacement of the current saved draft. Applying uses the current revision check and normal private history; it never publishes. Deleting a library entry does not remove any applied copy. The library shows used and available capacity. Use **Duplicate template** to make a named independent copy, including local image references, or expand **Rename saved templates** to rename an entry without changing its layout. A rename from a stale browser form is rejected if another session changed the name. Neither operation changes a page draft or published layout. Save any unsaved canvas changes before renaming, duplicating, deleting or importing templates; these forms are blocked while a draft is dirty or autosaving.

**Export portable JSON** downloads a data-only layout, omitting image, gallery and carousel widgets and row background image references. This prevents an imported numeric asset ID from resolving to an unrelated image on another installation. The remaining structure, text, styles, responsive settings, placement and local links are preserved. Review any private text and page links before sharing. Choose the exported JSON file or paste its contents into **Import portable template** to create a private library entry. Files are read locally, with a 128 KiB byte limit and strict UTF-8/JSON validation before loading into the editable field. Server-side validation remains authoritative. Import rejects local image IDs, invalid layout fields and oversized data. Add the destination site's own images after applying the template.

This is layout-only exchange, not a complete website migration. Media binaries, accounts, memberships, settings, navigation and published state are not exported. Local templates are covered by encrypted database backup and recovery.

### Private front-end workspace

Sign in as an owner or administrator, then append `?edit=1` to the URL of a published homepage or CMS page, or choose **Edit in site theme** in the visual builder. The public route redirects to the existing protected Design Studio route; it does not read private drafts or start an admin session. If signed out, sign in first and revisit the edit URL. The protected workspace displays the selected site's theme, public navigation, published header/footer and the private layout editor in the main content area. Normal public pages never include the editor.

Draft saves, autosaves, template actions, revision restore and explicit publication continue to use the existing permission, CSRF and revision checks. Successful form submissions retain front-end mode. Use **Clean preview** to inspect the draft, **View live page** to see the public version, or **Design Studio** to return to administration. The workspace is private, non-cacheable and not indexable. Shared header/footer and navigation editing still take place in Design Studio. This is an authenticated themed editing workspace, not an inline overlay on anonymous public pages.

### Direct canvas editing

Choose **Edit on canvas** to edit visible text directly in the rendered layout, including text inside containers. Dashed outlines identify editable text; click to edit plain text in place. Device selection still controls visibility, and undo, redo, draft save and opt-in autosave continue to work. Exit canvas editing to return to full widget controls. Clean preview remains read-only. Select an image by clicking it or focusing it and pressing Enter or Space. Move or resize with its pointer handles, or use the selected image inspector for width, rotation, horizontal/vertical offsets and layer. Width edits affect the selected device; move offsets, rotation and layer remain shared across devices. Replace a selected image with an existing design-library image; its previous alternative text is cleared so it can be described again in the full widget controls. Image placement remains bounded to ±48 pixels and width to 10–100%. Free-container widgets support direct desktop/tablet pointer movement and width resizing using their dedicated handles. These are separate from image appearance offsets and structural move handles. Phone mode retains its stacked layout; galleries and other detailed widget settings still use the full controls.

Revision-bound publication, restore and template/section actions refuse to proceed while local edits are unsaved or an autosave is running. After successful autosave, reload the editor to refresh the server-rendered revision controls before using them. This avoids silently applying an earlier draft or interrupting a save.

### Page layers and contextual properties

Use **Page layers** to navigate the complete document hierarchy of rows, columns, widgets and nested container widgets. Selecting an entry outlines the same object on the full editor or direct canvas and opens a compact contextual inspector. The inspector can change desktop, tablet and phone visibility, move supported layers, duplicate rows or widgets, delete supported layers, and focus the selected object on the canvas. These operations use the normal builder undo/redo history and layout limits.

The navigator is an editing aid and is omitted from Clean preview and all public rendering. Selection is temporary browser state; it is not saved as layout metadata. Changes made from the inspector remain in the private browser draft until **Save private draft**, and publication still requires the separate **Publish saved layout** action. Device visibility remains presentation-only and must never be used to conceal sensitive information.

### Keyboard layout history

While focus is inside the editing workspace, press **Ctrl/Cmd+Z** to undo a layout change, or **Ctrl/Cmd+Shift+Z** or **Ctrl/Cmd+Y** to redo it. The toolbar buttons remain available. Text fields, editable text, selection controls, clean preview and other admin forms retain their normal keyboard behavior. Shortcuts use the same private draft history and autosave rules as the toolbar; they do not publish changes.

### Rearranging widgets on the canvas

In **Edit on canvas**, use the Move handle to drag a widget to a drop zone before another visible widget or to the end of a visible column or container. You can also use the arrow buttons to change the stored order or select another visible destination from the widget's Move to menu. Drag a widget from the palette to a drop zone to insert it without leaving canvas mode. Free-position containers accept structural drops at the end of their widget order; use their separate pointer handles or full controls to edit absolute canvas coordinates.

The layout retains its existing widget and nesting limits. A container cannot be moved into itself or another container. Hidden widgets remain in the saved document; editing their order may require switching devices or returning to the full widget controls. Structural edits affect the shared layout across devices, not a separate device-specific document. Clean preview never shows editing handles or drop zones. Use **Duplicate widget** on the canvas to make an independent copy next to the original. **Copy widget** stores a private, in-memory copy of the entire widget (including its styles and children); choose **Paste widget** at any permitted drop zone. Free-position containers have a separate **Paste into free canvas** button that appends the copy to the stored order; existing placement settings are preserved, so check for overlap. Full widget controls also support copying, pasting after another widget, or pasting at the end of a column. The clipboard is scoped to the current editor and is lost on reload. Copying does not change the draft; duplication and pasting are undoable and enforce nesting, image, widget and byte limits. All changes remain private until saved and explicitly published.

### Accordion and callout widgets

Add **Accordion** or **Callout** from the palette or the column's add-widget controls. An accordion contains one to eight independently expandable question/answer items, with plain, outlined or filled styling. Edit titles and answers, reorder or remove entries, and choose which ones start expanded. The live page uses native HTML disclosure controls and needs no JavaScript for expansion. Preview toggling does not change the saved initial state.

Callouts display a title and body with a selectable background and alignment. Both widgets use escaped plain text, permit up to 120 UTF-8 bytes for titles and 2,000 bytes for each body, and work inside existing containers, responsive visibility controls and portable templates. They require no new database migration. Content is edited using the full widget controls; canvas mode supports insertion and movement.

### Tabs and image carousel

Use **Tabs** to organize one to eight titled plain-text panels. Choose a plain, outlined or filled style. Visitors can switch panels using the tab buttons, arrow keys, Home or End. Without JavaScript, all panels remain readable. Preview navigation does not alter the saved layout.

Use **Carousel** to display one to eight local design images with manual previous/next controls and a keyboard-focusable horizontal scroll track. Choose contain or cover fitting and a height of 160–640 pixels in 20-pixel increments; phone rendering caps the slide height at 360 pixels. There is no autoplay. Every slide must meet existing public decorative image authorization; disallowed slides are omitted, and portable templates omit carousels to prevent foreign image-ID references. No additional database migration is needed.

### Visual effects and motion

Open **Row effects** or **Widget effects** in the full editing controls. Choose an entrance animation (none, fade, rise or zoom), duration of 200–800 milliseconds in 200 ms increments, delay of 0–300 milliseconds in 100 ms increments, shadow (none, soft, deep or glow), and hover effect (none, lift or grow). Reset removes the entire optional effect configuration. The clean preview and published layout use the same fixed style classes.

Entrance effects run once on rendering, not on scroll. Hover motion is limited to fine pointers with hover support. Reduced-motion preferences disable entrance and hover animation. Inline editing intentionally suppresses effects to keep controls stable. Content remains readable without animation, and effects do not change permissions, image approvals or visibility rules. No schema migration is required.

### Typography and reusable text styles

Text widgets support line-height multipliers from 1.0 to 2.2, letter spacing from -2 to 8 pixels, italic styling, uppercase/lowercase/capitalized display, underline and strike-through. The underlying text retains its original case. Editorial, modern, body and caption presets apply coordinated font and typography settings without replacing text or links.

Use **Copy text style** and **Paste text style** to reuse a widget's font, size, alignment, color, responsive sizes and typography within the current editor session. **Apply style to all matching text roles** asks for confirmation and copies the same style to other text widgets of the same semantic role in the current layout, including nested widgets. It is a single undoable draft change. These are copied settings, not live site-wide linked styles; the clipboard is not persisted after reload. No additional database migration is required.

### Site-wide linked text styles

After applying the additive global text styles migration, open **Global text styles** from Design Studio. Body, Heading and Caption each have a font family, weight, color (inherit or a six-digit hex color), and line-height multiplier. Save a private revision, then explicitly publish the saved revision to update all linked widgets on published layouts.

Choose **Linked global text style** in a text widget to link to one of these roles. The editor previews the published settings. Linked styles override only family, weight, color and line height; size, responsive sizes, alignment, decoration and other local settings remain independent. Choose Local to return to the previously saved local typography. Existing unlinked text is unaffected. Portable templates retain role links and therefore use the destination site's published style settings. Before a custom global style set is published, fixed built-in defaults apply. The encrypted backup includes separate private and published style snapshots.

### Site-wide linked color palette

Apply the additive global color migration and open **Global colors** from Design Studio. Set the five shared color roles: Primary, Secondary, Surface, Text and Accent. Save the private palette and explicitly publish its saved revision. Existing unlinked designs remain unchanged.

Use **Linked background color** on a row or **Linked text color** on a text widget to select a role. Selecting Local removes the link and restores the local settings. Linked row backgrounds override custom background colors but do not remove background images. Linked text colors override the local color and the color from a linked global text style. The editor previews published colors; private palette revisions are not delivered through public CSS. Templates retain role links and use the destination site's palette. Check foreground/background contrast before publishing. Encrypted backups retain both draft and published palettes.

### Coordinated brand style recipes

Open **Brand style recipes** from the visual builder, global colors or global typography. Four trusted recipes pair one-to-one with the existing Noir Atelier, Velvet Club, Midnight Studio and Rose Editorial themes. Each card previews the coordinated surface, foreground, accent and typography direction without adding another theme ID or loading external fonts, scripts or images.

Confirm **Replace both private style drafts** to copy the selected palette and typography into the existing global color and text-style drafts in one transaction. Both draft revisions must still match; a stale page changes neither draft. Applying a recipe does not switch the active theme, change a page layout, publish either style set or alter their existing published snapshots. Review and customize colors and typography on their existing editor pages, then publish each saved revision separately when ready.

Only rows and text widgets explicitly linked to global roles use the result. Local widget styles remain unchanged. Recipe values pass the same bounded color, font, weight and line-height validation as manually entered global styles. No database migration is required.

### Advanced row backgrounds

Use the Advanced background controls to enable a two-color linear gradient and choose one of eight directions in 45-degree increments. A gradient is drawn above the solid or linked palette background and behind any authorized background image. Adjust the image's horizontal and vertical focal point from 0–100% in 5% increments, or reset to center. Enable an optional independent color overlay with 0–100% opacity to improve foreground contrast. The overlay is decorative and cannot intercept clicks.

The same settings appear in clean preview and published layouts. The public stylesheet generates rules from validated published snapshots only; private draft gradients and overlays stay private. Image references still require public approval. Portable layouts preserve gradients and overlays but omit local image references and focal points. No database migration is needed.

### Membership navigation and benefits

Add **Member links** to display a title, descriptive text and selected account navigation actions: registration/access, sign-in, account, library and account recovery. Choose the background and alignment. The preview shows inert buttons; published links go only to existing local member routes. This widget does not authenticate visitors, activate memberships, change age verification, collect payments or expose private media.

Add **Benefits** for one to eight editable plain-text informational items with plain, checkmark or outlined styles. Verify the published descriptions against the site's actual membership terms. These are editorial descriptions, not dynamically priced membership plans or entitlement assertions. Both widgets work with the existing layout controls, portable templates and publication workflow without another database migration.

### Portable site design bundles

Open **Site design bundle** in Design Studio to export a versioned JSON package containing up to 30 currently published visual layouts (including shared header/footer), plus the published global color palette and typography. The one-megabyte limit is enforced; oversized bundles are rejected instead of silently truncated. Unpublished layouts and style drafts are omitted. Local image references and binaries are removed, and no account, credential, membership, payment or private-media records are included.

Import the JSON in the destination studio by choosing the exported JSON file or pasting its text. The file is read locally into the editable text field; selecting a file does not send it to the server. Empty, oversized, malformed or invalid UTF-8 files are refused without discarding existing text. Review the text and confirm again after changes. The server still performs full bundle validation. After explicit confirmation, import creates private full-layout templates and replaces the saved private palette and typography drafts in one transaction. The template library must have sufficient free slots, and both style revisions must still match. Apply each template to the desired destination page or shared region, add appropriate local images, review links, then explicitly publish the desired layouts and styles. Import does not create CMS pages, restore navigation, or publish anything automatically. This is portable design exchange, not a complete installation backup or migration. Use the existing encrypted backup/recovery workflow for installation recovery.
