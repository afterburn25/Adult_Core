# Advanced content management

`/admin/content` is an authenticated, GET-only operations library for owners,
administrators and restricted moderators with `content.moderate`. It searches
and organizes the installed content ledger without becoming another source of
publication, approval, entitlement or storage truth.

## Included beta.10 increment

- Bounded title search and canonical lifecycle, human-review, media-type and
  site/creator-source filters.
- Descending-ID keyset continuation with at most 24 records per page.
- Generic counts for retained image/video records, current latest clean-scan
  decisions, media review, performer review, reports and takedown records.
- Creator gallery presentation revision visibility and generic private video
  processing/registration state.
- Responsive owner/moderator navigation and private installed browser evidence.

The page never selects or renders `private_storage_key`, creator input/output
keys, provider references, evidence documents, manifests, paths, credentials or
media bytes. It is not a member/public index. Anonymous requests retain the
normal administrator-login redirect; every response is private and `no-store`.

## Authority boundary

The only form uses GET. The workspace cannot create, rename, bulk-edit, approve,
publish, restore, schedule or delete content. Its review links enter the
existing moderation routes, which independently repeat role, CSRF, scan,
performer-consent, report, takedown, tier and publication checks. A displayed
scan count or gallery revision is operational context, never a readiness or
publication assertion.

Lite and Pro use the same database projection. Lite therefore needs no daemon;
it displays only retained generic processing state. Pro does not reveal worker
paths, object-store profiles or storage keys. Actual FFmpeg, storage and delivery
diagnostics remain in their separately guarded Pro workspaces.

## Deferred beta.10 work

Categories/tags, collections, scheduled publication/content calendars and bulk
metadata mutation are not implemented by this increment. Scheduling requires a
durable executor that revalidates every current scan, exact media manifest,
performer consent scope, human approval, report/takedown state, tier and actor
permission at execution time. Those capabilities require separate additive
migration, rollback, installed upgrade and recovery review; a UI placeholder
must not simulate them.

Disposable MySQL/MariaDB installed HTTP acceptance proves role/anonymous
boundaries, combined filtering, persistence-backed results, malformed-input
refusal and secret redaction. Authenticated Chromium checks 320 px and 1280 px,
labels, overflow, bounded cards, read-only controls and a private screenshot.
This evidence is not real cPanel/VPS, independent accessibility/security review
or commercial acceptance. All ten gates remain open.
