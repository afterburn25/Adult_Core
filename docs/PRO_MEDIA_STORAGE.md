# Pro-only private video storage (development)

The single Adult_Core installer and source ZIP remain unchanged in edition selection. External media storage, video streaming and purchased-video download capabilities are Pro-only. Lite must not load remote credentials or dispatch Pro storage operations; its admin navigation shows the features disabled. Existing Lite images and other existing features are unaffected.

## Implemented foundation

- `ProMediaStorage` is a per-installation registry for up to 32 server-owned providers (including local storage). Every read obtains the shared maintenance guard and checks the signed Pro installation identity before calling a provider.
- `LocalMediaObjectStore` reads exact ranges from owner-private `storage/pro-video-work`.
- `S3MediaObjectStore` is a read-only S3-compatible adapter. It signs bounded GET byte-range requests using Signature V4, validates TLS, pins a globally routable IPv4 endpoint, forbids redirects/proxies, and rejects oversized, partial, or mismatched responses. It supports private path-style buckets with static restricted credentials and requires PHP cURL for remote access. No upload, public object URL, anonymous access, bucket listing or browser-supplied endpoint is allowed. IPv6-only and private-network endpoints, temporary-session credentials, and other storage protocols are not supported yet.
- Each request is limited to 8 MiB; exact range reads are not themselves authorization or cryptographic content verification.

## Private operator configuration

A signed Pro installation may optionally load `config/pro-media-storage.json` using `ProMediaStorage::fromPrivateConfig()`. If absent, only the local provider is registered. Create the file privately with mode 0600, outside the public document root. This example uses placeholder values only; replace them with a provider that permits the site's specific content and restricted read-only bucket credentials.

```json
{
  "schema": "adult-core-pro-storage-v1",
  "providers": {
    "primary-video": {
      "type": "s3",
      "host": "objects.example.com",
      "region": "us-east-1",
      "bucket": "private-video",
      "access_key": "REPLACE_ME",
      "secret_key": "REPLACE_WITH_PRIVATE_KEY"
    }
  }
}
```

The field order above is the current strict format. Never commit, log, display, or include the private profile file in a distribution ZIP. It is deliberately excluded from portable site archives as well; operators must preserve or rotate credentials separately after recovery. Remote object contents are not included in local archives. Adult Core does not bundle or pre-approve a remote account. After the owner supplies a profile and a known private object, the administrator diagnostic described below can perform one real bounded authenticated read; that result is not provider-policy or production acceptance.

## Bound Pro video assets (internal development foundation)

The Pro-only `VideoAssetBinding` now attaches an **existing pending HLS media database row** to a server-owned private storage profile and independently verified media bytes. A trusted **CLI-only** provisioning call verifies the site-key-authenticated HLS manifest, approved master playlist bytes, and the *full* normalized MP4 download digest before writing an immutable owner-only, site-MACed binding descriptor under `storage/pro-video-bindings/`. The row stays pending; this does not approve a performer, consent record or member purchase.

When an independently authorized caller later requests HLS or downloads, the internal reader checks current signed Pro installation and maintenance state, the media row is still approved and mapped to the same content/bundle, the binding MAC is intact, the chosen provider is configured, and the exact HLS file or 4 MiB download chunk SHA-256 matches trusted metadata. The binding is rejected if symlinked, hardlinked or altered. No provider URL, credentials or private storage key is returned to a browser.

**A private binding alone does not authorize playback or downloads.** Authenticated Pro HLS playback uses the guarded route described below. The purchased-MP4 route is registered but default-off behind a separate owner-private provider-scoped activation record and still has no approved provider adapter. Callers independently reauthorize current member session, entitlement, age/consent requirements, live license and media approval *before every delivery*, and production must verify that external workers and DB writers are quiesced during maintenance. Run `php tests/mysql_pro_video_asset_binding.php` only on the disposable CI MySQL/MariaDB instance with explicit environment confirmation.

## Internal licensed member-HLS delivery boundary

The internal `PrivateVideoDelivery::deliverHls($path, $memberId, $sessionGeneration, $emit)` now composes the current signed Pro installation, **currently valid** Cajun Web Pro site license, a strict canonical HLS URL grammar, current active member/password-session generation, confirmed email ownership, current age verification, published approved gallery, exact expected approved performer-consent records, absence of open abuse reports, and applicable membership-tier entitlement. It reads the exact server-bound HLS bytes through `VideoAssetBinding`, checks matching MIME and all object hashes, then repeats license/member/consent/entitlement checks after the potentially remote fetch and **before** invoking the trusted emitter.

The cooperative local source/Pro-worker maintenance lock stays held through the trusted emitter, rather than being released between authorization and byte delivery. The caller must supply the member ID and session generation from its already authenticated `MemberSession`; neither may come from URL, client form data or browser headers. The emitter is trusted server code, not a browser-supplied callback. All negative conditions throw before emitting any bytes.

**This is the internal authorization/emission primitive behind the protected HLS controller.** It does not grant a public or shareable media URL, authorize purchased MP4 downloads, contract an age provider, process customer payments, or supply a browser player. The real disposable MySQL/MariaDB suite exercises valid synthetic membership/consent and refusal after revoked age, consent, reports, session epoch and signed license, as well as local maintenance-lock custody. These synthetic approvals do not constitute real regulatory compliance or production access.

## Protected HLS HTTP playback

The Pro application routes `GET /video/{asset_id}/master.m3u8`, `GET /video/{asset_id}/low/index.m3u8`, `GET /video/{asset_id}/high/index.m3u8`, and registered low/high transport stream segments through `PrivateVideoController`. Every request uses the *server-controlled member session cookie*, fresh current Pro license, member status/password session generation, email ownership, current age evidence, matching published and approved gallery, complete approved performer consent, absence of open reports, tier entitlement where required and verified private provider bytes. Playlist-relative segment paths remain on the same origin. No bearer/share URL or client-supplied member ID exists.

Only `GET` is supported: HEAD returns 405, HTTP byte ranges return 400, invalid filenames/paths or missing authorization return an empty 404. Responses declare no-store, same-origin resource policy, `nosniff`, fixed allowlisted HLS/transport MIME, an inline disposition and exact byte length; no provider URL or signing credentials are exposed. The application retains the cooperative local source-maintenance lock until the exact bytes are emitted. These routes do **not** enable Lite or previously unapproved content, and they are not a way to bypass independent real age/performer verification. ## Native member-gallery playback

The existing licensed member gallery now renders `<video controls playsinline preload="none">` for a video only when the current site is signed Pro, the current signed-in member passes `PrivateVideoAccess` for that asset, and the asset has a private authenticated approved binding. Lite installations and missing/revoked/hardlinked video bindings remain image-only. The player source includes **only** `/video/{numeric-id}/master.m3u8`; each playlist and transport segment is separately authorized by the HLS HTTP route, and no provider object URL or storage key is embedded in HTML. The global CSP permits `media-src 'self'` while still excluding external playback hosts.

This is **native HLS playback only** (Safari/iOS and browsers with native HLS support). Desktop/Android browsers without native HLS support need a separately vetted self-hosted player; no third-party CDN scripts or autoplay have been added. The gallery does not promise compatible playback on every browser, individual pay-per-view rights, MP4 downloads, real age-provider certification or live-host acceptance.



## Default-off purchased MP4 development boundary

`PurchaseLifecycle`, the provider-scoped entitlement policy, `PrivateVideoDelivery::deliverPurchasedRange()`, `DownloadRangeRequest` and `PrivateDownloadController` form a synthetic buyer-scoped contract. The production front controller registers only `GET /downloads/{asset_id}/video.mp4`; without a valid activation record it returns an empty no-store 404. The disposable MySQL suite proves that only a matching confirmed one-time purchase in the selected provider namespace can read a bounded verified MP4 range and that provider mismatch, refund/chargeback, session, age, performer consent, reports, moderation, binding or byte changes revoke access before emission. The browser helper assembles only bounded same-origin ranges, verifies the complete SHA-256 before a separate explicit save and cancels on authorization loss.

Activation requires owner-private `config/purchase-delivery.json` with exact canonical field order and mode 0600 under a configuration directory that is not group/world writable. Use `config/purchase-delivery.example.json` only as the disabled template. The enabled record names the independently reviewed provider namespace, the SHA-256 of the separately retained approval record and its UTC activation time. It contains no processor secret and cannot create a purchase or authenticate an event. Missing, linked, public, malformed or changing files fail closed. Do not commit the real record; it is ignored and excluded from release ZIPs.

No approved processor checkout/webhook adapter provisions the ledger, and no request parameter can select or activate a provider. Production still needs provider-authenticated payment/refund events, independent review of the adapter and activation record, real-host range/load/browser tests and an owner-approved download policy. Neither membership tiers, a local activation file nor a signed media descriptor prove a pay-per-view purchase.

## Remaining delivery and purchase work

Browser playback UX, owner-selected provider acceptance, externally supervised worker/drain acceptance, payment fulfillment, expiring download policy, upload/migration and external storage backup/recovery remain incomplete.

Google Drive is intentionally not an adapter. On 2026-12-01 the current official Drive abuse policy still prohibited distributing sexually explicit material, and the same policy said Drive must not replace a content distribution network. Adult Core cannot use Drive for this product without violating those terms. Gate 6 therefore requires an owner-selected, contractually content-permitted object store and real acceptance evidence rather than a Drive implementation. Official policy: https://support.google.com/docs/answer/148505?hl=en

The supplied CI tests are disposable local fixtures and a deterministic Signature V4 test vector, not live S3 acceptance. The production diagnostic makes a real request only when an owner invokes it with an actual configured profile and existing object key. No media publication, customer charge, or production release gate is enabled.

## Administrator configuration

The licensed Pro owner/admin route `/admin/pro-media-storage` lists credential-free profile summaries and allows creation of new S3-compatible profiles using a recent manager password confirmation, CSRF and edition checks. It never connects to the endpoint while saving. Existing profile IDs cannot be reassigned. Lite displays the feature disabled; moderators have no management access. Private configuration publication is serialized and atomically replaces the prior JSON; no credential values are rendered back to the browser. Asset migration remains pending. Credential replacement is available for existing S3 profiles after manager confirmation. The provider ID, host, region and bucket remain unchanged; both replacement keys must pass the existing configuration validation. Invalid replacement leaves the prior file intact.

Each configured S3 profile has a **Run one-byte connectivity test** form after recent manager verification. Enter the exact key of a known nonempty private MP4, JPEG or HLS object already present in that bucket. The server rate-limits the action and uses the normal production adapter to make an authenticated Signature V4 range request for byte zero over verified HTTPS. It rejects redirects, proxies, private/reserved endpoint addresses, invalid response ranges and unexpected sizes; the object key and returned byte are discarded and never rendered. A successful message proves only that this configured endpoint accepted that exact authenticated one-byte read at that moment. It does not approve the provider's content policy, verify upload/delete/list access, inspect the complete object, measure streaming/load behavior, test backup/recovery or establish production readiness.

An unused remote profile can be retired only after recent manager verification, CSRF validation, rate limiting and typing its exact profile ID. Profile publication takes an exclusive lock while trusted video-binding registration holds the shared side through descriptor publication. Retirement authenticates every retained video-binding descriptor and refuses the operation if the selected profile is referenced or if the inventory is malformed, unsafe or changing. A successful retirement atomically removes only the local profile record and stored credentials. It never connects to the provider, migrates media, revokes provider-side keys or deletes remote objects; complete any separately reviewed retention/migration process before retiring the profile.

### Credential rotation and handling

Create replacement restricted credentials with the storage provider first. From Admin → External media storage, confirm the manager password if requested, select the existing profile's replacement form, and enter both new keys. Save only over trusted HTTPS. The form never displays old credentials. Saving is atomic and does not contact the provider, test the new credentials, revoke the previous keys or update provider instances already loaded into memory. Restart any long-lived processes using those instances, run the one-byte diagnostic against a known private object, complete the provider's independent acceptance procedure and only then revoke the previous keys. Retain the previous keys securely until that verification succeeds; if necessary, replace both keys again to recover. Do not log signed request headers or include private credentials in backups or diagnostic reports. Provider debug dumps redact keys and provider serialization is refused; this is defense in depth, not a guarantee against arbitrary process-memory inspection.

## Verified exact-range reads

`ProMediaStorage::readVerified()` checks the exact returned bytes against a lowercase SHA-256 digest obtained from authenticated server-side metadata. It retains the existing Pro edition, maintenance, key and range checks and rejects same-length corrupt data. Never trust client-supplied hashes or use this primitive as proof of purchase, consent, or authorization. A trusted asset inventory and independent per-request authorization remain prerequisites to HTTP delivery. Use storage providers that explicitly permit the intended content and distribution.
