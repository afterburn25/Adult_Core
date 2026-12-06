# Explicit public gallery and video catalogs

`m45_public_catalog_snapshots_v1` adds two independent manager-authored snapshots for the published `galleries` and `videos` CMS routes. Apply it from **Site setup** after taking a database backup. It is request-time only and supports Lite MySQL/MariaDB hosting without a worker.

The private draft and immutable published copy contain only a unique public key, bounded public title, normalized category, bounded safe description, a locked/public indicator, one fixed core destination (`none`, member sign-in, or the protected member library), and an optional approved Design Studio image ID plus its publication-time SHA-256. They contain no private content/media IDs, storage/provider keys, media URLs, prices, benefits, entitlements, or private counts. The repository never queries private content, media, membership, billing, or moderation tables.

Owners and administrators with site-settings permission manage `/admin/public-catalogs`. Every mutation requires the administrator session, CSRF, the current optimistic revision, and exact typed confirmation for publish or unpublish. Publishing a snapshot does not publish its CMS page. Removing a snapshot retains the private draft.

The Professional Theme Studio renders these same core-owned forms contextually on Galleries and Videos. Its canvas reads the same immutable m45 public projection as the installed public route; it no longer presents the superseded teaser projection for those pages. A draft save returns only to the validated theme/section Studio route and leaves both canvas and public output byte-identical. Explicit publish/remove uses the existing typed confirmation and may then change both surfaces. The full `/admin/public-catalogs?section=...` editor remains the no-JavaScript fallback, and no admin route is framed.

Public filters operate only on the immutable snapshot. Category, search, page and page size are bounded; ordering is snapshot order; the response deliberately exposes previous/next state but no total count. Missing, malformed, draft, revoked, or unapproved state renders a truthful empty catalog.

Preview images are delivered only by `/public-catalog-asset/{section}/{public-key}/{asset-id}` while the CMS page, exact snapshot binding, approved asset row, retained digest, metadata and opened bytes all remain coherent. The shared one-open-handle exact-byte streamer prevents pathname replacement between authorization and delivery.

Video entries do not carry a player/media token or direct URL. The only optional actions are fixed core links to sign-in or `/members/library`; that protected controller performs its existing session, entitlement, moderation, consent, HLS and download authorization independently. This catalog does not create a preview player or a second streaming authority.

Verification requires the PHP contract suite, disposable MySQL/MariaDB lifecycle tests, installed HTTP acceptance, and installed Chromium checks at 1440, 820 and 390 pixels for plain, v1 and all six v2 profiles. This is implementation evidence, not licensed artwork, real-host, provider, accessibility, independent security, release-package, or commercial gate acceptance.
