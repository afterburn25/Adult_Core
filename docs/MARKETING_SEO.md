# Search and social metadata

Adult Core stores per-page search and social metadata as private drafts. An owner or administrator with site-settings permission must save a draft and separately type `PUBLISH PAGE SEO` before those values can appear on the public page. Removing a snapshot preserves the private draft.

The editor is at **Admin → Marketing → Search & social**. It supports a bounded search title, meta description, social title, social description, and an indexing switch. Values are plain text and reject markup, scripts and control characters. There are no fields for a URL, media reference, member record, price or entitlement; those authorities remain outside SEO state.

Canonical, Open Graph and Twitter metadata are emitted by the core layout. All public URLs are constructed as HTTPS URLs from the locally validated Cajun Web Pro license hostname. Adult Core never uses the HTTP `Host` header, forwarded headers, or administrator-supplied URLs as canonical authority.

`/sitemap.xml` contains only currently published CMS pages. A published SEO snapshot with indexing disabled removes its page from the sitemap immediately. CMS drafts, administrator/member routes, private media, video, downloads, webhooks, and query strings are never included. `/robots.txt` advertises that sitemap and advises crawlers not to enter protected route families; normal authorization remains mandatory and does not rely on robots rules.

Without a page-specific SEO snapshot, an already-published CMS page retains compatible safe defaults: its CMS title, licensed-domain canonical URL, normal indexing, and no fabricated description. A corrupt snapshot fails closed to `noindex,nofollow` without taking the page offline.

Migration `m46_public_page_seo_v1` is additive and works identically on Lite and Pro. Back up the site, then apply it through **Admin → Database setup**. Real search-engine processing, marketing performance, accessibility review, independent security review, and real Lite/Pro hosting acceptance remain external requirements; this feature closes no commercial gate.
