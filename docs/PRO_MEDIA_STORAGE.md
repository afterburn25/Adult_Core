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

The field order above is the current strict format. Never commit, log, display, or include the private profile file in a distribution ZIP. It is deliberately excluded from portable site archives as well; operators must preserve or rotate credentials separately after recovery. Remote object contents are not included in local archives. No actual remote account is connected or verified by this implementation.

## Remaining delivery and purchase work

A future trusted asset registry must bind each approved asset to its server-owned provider profile, opaque object key, verified size and integrity information. The HTTP playback/download controller must independently require a valid live Pro license, current authenticated member and current asset/consent/moderation/age and payment or purchase authorization, and recheck authorization on every request. Signed HLS manifest and exact segment hashes must be verified before delivery. Large MP4 downloads need a protected range-streaming contract and immutable content identity; repeated bounded reads alone do not establish that the whole file is authentic. Payment fulfillment, refund/revocation, expiring download authorization, owner-facing provider configuration, upload/migration and external storage backup/recovery remain unimplemented.

Google Drive is not an implemented adapter. Only integrate services for content and distribution methods their terms actually permit; do not use a provider to evade its restrictions.

The supplied CI tests are disposable local fixtures and a deterministic Signature V4 test vector, not live S3 acceptance. No media publication, customer charge, or production release gate is enabled.

## Administrator configuration

The licensed Pro owner/admin route `/admin/pro-media-storage` lists credential-free profile summaries and allows creation of new S3-compatible profiles using a recent manager password confirmation, CSRF and edition checks. It never connects to the endpoint while saving. Existing profile IDs cannot be modified or removed in this increment. Lite displays the feature disabled; moderators have no management access. Private configuration publication is serialized and atomically replaces the prior JSON; no credential values are rendered back to the browser. Provider testing, rotation, deletion and asset migration remain pending.

## Immutable private video asset bindings

`VideoAssetBinding::register()` is a trusted CLI-only primitive for an existing pending HLS media row. It checks signed Pro installation identity, current Pro SQL edition, a configured provider, a site-authenticated HLS manifest, exact master bytes and the independently supplied normalized MP4 SHA-256 and length (up to 64 MiB). It records the asset and content IDs, provider ID, bundle and download identities, manifest hash and four-MiB chunk hashes in a private site-keyed descriptor. No overwrite, SQL creation, consent or moderation approval occurs. Interrupted temporary files use the already excluded storage-root dot-file namespace. A descriptor may be included in encrypted local backups; remote objects and credentials must be recovered separately.

`readHls()` and `readDownloadChunk()` are internal bounded verified-byte methods for approved media records. Each call rechecks current signed Pro and SQL edition, the asset-to-content/bundle mapping, descriptor authentication and exact selected bytes. HLS manifest identity is pinned and segment hashes are checked on use. The MP4 reader exposes verified chunks within the declared length, not a guarantee of remote object size or immutability beyond that length. Registration checks the trusted digest but does not decode the MP4 or verify all HLS segments upfront. The caller must enforce live license and current independent member/purchase/age/consent/content moderation authorization before each response. No HTTP delivery, payment fulfillment, database migration, publication or permission to bypass provider terms is added. Tests use disposable SQL and synthetic byte fixtures, not live remote storage. This branch depends on the Pro storage implementation.
