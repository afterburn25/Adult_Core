# Explicit public teaser snapshots

Adult Core keeps public Galleries, Videos, and Updates teasers separate from private creator content. The public website never derives titles, media, counts, pricing, membership, entitlements, or access claims from private records.

An owner or administrator with site-settings permission opens **Admin → Public teasers**, chooses a route, saves a private ordered draft, and types `PUBLISH PUBLIC TEASERS` to create that route's immutable public snapshot. Publishing a teaser does not publish its CMS page. `UNPUBLISH PUBLIC TEASERS` removes only the public snapshot and retains the private draft.

The Professional Theme Studio exposes the same owning forms contextually when its selected page is Galleries, Videos or Updates. Selecting the core component swaps only the core-owned right inspector; the canvas remains the published snapshot. Forms still submit to `/admin/public-teasers` and retain the same manager, CSRF, optimistic revision, fixed-copy and typed-confirmation checks. A private save returns to the exact validated theme/section Studio route without changing the public route or canvas. No arbitrary return URL is accepted, and the full editor remains available as the no-JavaScript fallback.

Each snapshot item contains only:

- a title chosen from the fixed core safe vocabulary;
- a summary chosen from the fixed core safe vocabulary; and
- optionally, the ID and retained SHA-256 of a Design Studio image already marked public-safe.

Free-form public claims are not accepted. The fixed vocabulary contains no pricing, counts, purchase/checkout language, membership-only language, or entitlement/access claims. Optional preview bytes are served only while the referenced Design Studio asset remains approved, its retained SHA-256 and database metadata match the exact local file, and the corresponding CMS page remains published. Public HTML performs only a byte-free publication/approval lookup; the selected image endpoint opens one regular-file handle, validates its size, MIME, dimensions, metadata policy and SHA-256, rewinds, and streams that same handle without reopening the path. Deapproval, same-size byte substitution, path replacement, missing files, malformed publication tuples, unsupported routes, and unpublished pages fail closed.

Schema migration `m44_public_teaser_snapshots_v1` is additive and Lite-safe. It uses three singleton rows and request-time PHP/MySQL reads; no worker or root access is required. Back up the database before applying the upgrade through **Admin → Database setup**.

Theme packages cannot choose the data source or inject teaser fields into signed Blueprint v1/v2 grammar. Core renders the same escaped component in plain, v1, and v2 pages. An absent snapshot produces a truthful empty state.
