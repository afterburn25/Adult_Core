# Configuration reference

Adult Core creates site-private configuration during the guarded browser installation. Do not copy example values into production or commit generated files.

## Generated site-private files

- `config/app-key.php` — installation secret used to authenticate local state. Owner-only; never rotate by editing it in place.
- `config/database.php` — database connection material. Owner-only and outside the document root.
- `config/license.php` and `storage/license-cache.json` — verified Cajun Web Pro license identity/cache. Never ship either in a release archive.
- `storage/install-state.json` — authenticated installation identity. It is not a user-editable completion switch.

The installation gate rejects missing, altered, redirected, weak-permission, or inconsistent private state. Recovery must use the documented backup/restore procedure rather than reconstructing these files manually.

## Optional provider activation

The repository includes only non-secret examples:

- `config/media-scan.example.php`
- `config/creator-video-scan.example.php`
- `config/purchase-delivery.example.json`

An example is a schema aid, not an approved provider adapter or credential. The corresponding feature remains fail-closed until the real owner-private activation record has exact permissions, the adapter authenticates provider evidence, and its acceptance gate is complete. Do not put API secrets, webhook secrets, signing keys, storage credentials, personal data, or license keys in the signed source tree.

## Web server and PHP

Set the sole document root to `public/`. Keep `install/`, `src/`, `config/`, and `storage/` outside it. The installer must be reached through the documented host mapping and the entire top-level `install/` directory must be physically deleted after completion. Preserve HTTPS origin checks, `public/.htaccess`, PHP session security, and owner-only private directory permissions.

## Edition and packages

Do not edit `config/editions/lite.json` or `config/editions/pro.json`; they are publisher-owned signed runtime source. The license selects the edition. Signed themes/modules have their own publisher allowlist and compatibility declarations. Package enablement does not override edition, license, entitlement, dependency, capability, or local-grant checks.

See the feature-specific documents for media scan, creator video, payment delivery, Pro media storage, licensing, backups and source maintenance. No browser-accessible configuration route may turn development fixtures into production providers.
