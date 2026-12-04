# Signed media scanning and controlled first publication

This is a fail-closed integration contract, not an included antivirus service. Gate 5 remains open until the owner contracts an appropriate scanner, the adapter and engine/definition policy are independently reviewed, and the complete flow passes real-host acceptance.

## Apply the schema

Back up the site, then run **Admin → Setup**. Additive m25 creates the immutable `ac_media_scan_receipts` ledger after m24. Existing pending media is not grandfathered, approved, or published.

## Configure a contracted adapter

Copy `config/media-scan.example.php` to the private `config/media-scan.php` only after the provider and adapter are approved. Keep the HMAC secret outside `public/`, restrict filesystem permissions, require verified HTTPS, and never commit it. The endpoint remains disabled when the file is absent, linked, malformed, or has `enabled` set to false.

Follow [EXTERNAL_INTEGRATION_READINESS.md](EXTERNAL_INTEGRATION_READINESS.md) for exact private configuration, Linux custody, schema and the redacted **Admin → Site health** check. Local readiness does not certify the scanner or close Gate 5.

The adapter posts JSON (maximum 8 KiB) to `/webhooks/media-scan` with `X-AC-Timestamp` and `X-AC-Signature: sha256=<hex>`. The signature covers `timestamp + '.' + exact_raw_body`. The canonical payload has exactly these fields:

```json
{
  "event_id": "provider_event_123",
  "media_id": 42,
  "decision": "clean",
  "object_sha256": "64-lowercase-hex",
  "reference": "provider-job-reference",
  "engine": "Reviewed Engine",
  "engine_version": "1.2.3",
  "definitions_at": 1796160000,
  "occurred_at": 1796160060
}
```

Allowed decisions are `clean`, `infected`, and `error`. Events must be recent, definitions no older than seven days, and provider event IDs are idempotent only when every retained field is identical. A later event governs across configured providers; stale or conflicting events are refused. Only a hash of the private provider reference is stored. A clean receipt is eligible for approval, publication, restoration and delivery for at most seven days; after either the scan or its definitions ages beyond that limit, those paths fail closed. A new decision against published content invalidates its approval and quarantines it; delivery cannot resume until the separate renewed-review workflow below succeeds.

Before accepting a receipt, Adult Core locks the parent content and media record, locates the owner-only file, and requires its current SHA-256 to match the signed `object_sha256`. A clean decision returns an asset to pending human review; it never sets `approved`. An infected decision rejects the asset and quarantines non-rejected content. Any new decision invalidates prior publication approval as applicable.

## Human review and first publication

Only an active `owner` or `admin` has `content.publish`. A `moderator` can inspect, quarantine, reject, and triage reports but cannot approve scanner evidence, approve performer evidence, or publish.

The moderation screen permits owner/admin image approval only when the latest signed decision is clean and still matches the exact safe-to-serve file. Performer approval requires both independently asserted age and consent fields. These approvals are separately audited and do not publish content.

First publication is one transaction and succeeds only when all of these remain true under locks:

- content is still `draft / private / pending`, with the expected title;
- a creator-owned plan, when present, is submitted for moderation;
- no safety report or creator takedown case is open;
- the gallery contains 1–40 image records, every one human-approved, allowlisted, safe to serve, and matched to its latest clean scan;
- the declared performer count is 1–20 and exactly matches complete, human-approved age-and-consent records;
- member visibility has no tier, or paid visibility references a currently active tier;
- the actor is still an active owner/admin.

On success the content becomes `published / approved` with `members` or `paid` visibility, and `content_published` is appended to the private moderation audit. Member delivery continues to recheck account, email, age, performer consent, reports, moderation, entitlement, file type, private storage, latest clean scan decision and exact SHA-256 on every request. A same-type safe image substituted after publication is denied until separately scanned and reviewed again.

A creator-owned plan remains withdrawable while no text-review decision has been made. If withdrawal follows first publication, it atomically quarantines the mapped gallery, returns non-rejected media to pending review, and audits `creator_plan_withdrawn` before reopening the text plan for editing. The first-publication path cannot restore that content; the plan must be resubmitted and the separate restoration path must pass.

## Renewed review and restoration

Only content that was already published and still retains `members` or `paid` visibility can enter restoration. Private drafts and rejected content have no restoration transition. A scanner result, verification result, report closure or takedown disposition never restores delivery automatically.

While delivery is quarantined:

- every pending image is available only through the authenticated no-store moderator preview and needs a latest, fresh, exact-byte `clean` result;
- an active owner/admin must record a new image approval; moderators cannot;
- a performer record invalidated by new or revoked evidence remains pending until both independent assertions are present and an owner/admin records a new approval;
- an open **or retained** creator takedown blocks renewed approvals and restoration. A retained disposition means retain quarantine;
- report closure merely removes an open-report blocker; it is not a restoration decision.

The final `restoreQuarantinedContent()` transaction locks creator ownership and takedown state before the content and evidence rows. It requires the expected unchanged title and visibility, a still-submitted mapped creator plan, no open report, no open/retained creator takedown, an active matching paid tier when applicable, 1–40 currently clean and renewed-approved images, and an exact complete approved performer roster. It then changes only `quarantined / pending` to `published / approved` and appends `content_restored`. Delivery reuses all normal per-request entitlement, scan and exact-byte checks.

## Deliberate boundaries

This path does not restore rejected or never-published private content, publish videos, collect identity documents, certify the scanner, satisfy jurisdictional recordkeeping, or implement notice/counter-notice and appeal. A scanner callback cannot override human review, and local human review cannot invent provider evidence. Do not create a self-issued HMAC adapter and call it independent scanning.

Run `php tests/media_scan_publication_tests.php` for focused contract checks. Disposable MySQL/MariaDB integration additionally exercises idempotency, conflicting events, exact-byte tampering, role denial, performer completeness, first publication, scanner-error restoration, performer-revocation restoration, audit, and immediate delivery revocation after a later infected decision.
