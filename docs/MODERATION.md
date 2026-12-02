## Creator takedown notices and appeals — 2026-12-01

After m33, every retained/rejected creator takedown disposition atomically creates one bounded creator-visible notice. The owning active creator may submit one private appeal. Moderators may uphold an appeal; only owner/admin may grant a separate renewed review, and only for a retained case whose content is still `quarantined / pending`. The grant changes no case, content, media, performer, entitlement or delivery state. It only stops that retained case from blocking later renewed review; final restoration remains a distinct owner/admin transaction with all current safeguards. Rejected content cannot use the path. All text is retained, bounded, private, escaped and audited. This is not approved legal notice/counter-notice, erasure, deadline or service policy. See `docs/CREATOR_TAKEDOWN_APPEALS.md`.

---

## Creator gallery presentation — 2026-12-01

After m32, the protected moderation dashboard lets only active owner/admin users append a complete presentation revision for submitted creator-owned private drafts or quarantined prior publications. Every retained media record must appear once with a unique contiguous position, one cover and a bounded accessible description. The save does not approve anything. First publication/restoration and member detail refuse a missing or stale latest revision; authorized rendering follows the retained order and escapes descriptions. See `docs/CREATOR_GALLERY_PRESENTATION.md`. External provider, legal and hosted acceptance remain open.

---

## Quarantined publication re-review and restoration — 2026-12-01

A gallery that was already published to `members` or `paid` visibility may be restored from quarantine only by an active owner/admin. Pending images appear in a separate private re-review queue and require a current exact-byte clean scan plus a renewed human decision. Registered HLS appears in its own queue and requires an authenticated pending binding, a fresh clean exact-manifest receipt and complete output re-verification; renewed approval still leaves the parent quarantined. Changed performer assertions likewise return to pending and require both assertions plus renewed human review. The final restoration action reauthenticates approved video bindings and rechecks the complete gallery and roster, registrations/terminal video jobs/scans, open reports, creator-plan submission, active or retained creator takedowns, tier state, expected title/visibility and actor permission under locks. Report closure, scanner callbacks, processing review and verification callbacks never restore. Rejected/private content and moderators are ineligible. This is not a legal appeal or externally accepted operation; Gate 5 remains open.

---

## Signed scanner evidence and controlled first publication — 2026-12-01

After m25 is applied, `/webhooks/media-scan` can accept a contracted adapter's recent signed `clean`, `infected`, or `error` result only when the asserted SHA-256 matches the exact current private file. The callback cannot approve or publish. An active owner/admin must separately approve a currently clean image and separately approve each performer record after both independent age and consent assertions exist. Moderators retain quarantine/rejection/report permissions but do not have `content.publish`.

First publication is limited to a still-private draft and rechecks the expected title, creator submission when mapped, 1–40 current clean and human-approved image or registered HLS assets, an exact complete performer roster, active tier rules, open reports, open creator takedowns, and current actor permission in one transaction. Quarantined or rejected content cannot use this path. A later infected scan or moderation decision quarantines published content immediately. See `docs/MEDIA_SCAN_AND_PUBLICATION.md`. A distinct prior-publication restoration flow now requires renewed image/video/performer review. No approved scanner is bundled, and legal and hosted acceptance remain open.

---

## Creator whole-content takedown cases — 2026-12-01

After m24 is applied, an active local creator may request takedown only for the `ac_content` record mapped to an owned, exact-revision plan. The request retains a private 10–500-byte reason and immediately changes delivery state to `quarantined / pending` in the same transaction. The database permits only one open case per plan. The authenticated moderator queue offers only **Retain quarantine** and **Reject content and media**. Both retain the case, disposition and audit; neither restores, publishes nor deletes evidence.

Rejection is monotonic in application code: the ordinary moderator quarantine action and member-report path cannot move rejected content or media back to pending/quarantined state. A case whose content was separately rejected must be resolved as rejected, never retained back to quarantine. This is a local safety control, not a complete legal erasure/retention, notice/counter-notice, appeal, jurisdictional deadline or external response-SLA system. Gate 5 remains open.

---

## Private draft image uploads — 2026-11-21

An authenticated `owner` or `admin` with content moderation permission can now use `/admin/moderation` to select an **existing unpublished, unreviewed, private draft** and upload a JPEG, PNG or WebP image (maximum 8 MiB, or a lower PHP hosting upload limit). This uses real HTTP upload validation, binary signature/image inspection, an unguessable key, and `storage/private-media` outside `public/` with private filesystem permissions. The content is locked during the operation, only up to 40 images per draft are permitted, and the new `ac_media` record is **always pending**. The action is audited. If a database write fails after moving a file, the service attempts to remove the unreferenced private blob. No public URL or identity/performer evidence is accepted by this form.

The moderator queue shows the pending image count and **moderator-only preview links**, without filenames or private storage keys. `/admin/moderation/image/MEDIA_ID` checks the active administrator session, current moderation role and GET method, and streams only pending image records attached to still-unpublished private drafts with `no-store` and `nosniff` headers. The preview becomes unavailable after a draft is quarantined/rejected; logging out also blocks access. These links are never emitted to members or the public site.

Uploaded images are **not published or approved**; even a logged-in member cannot view them through `/members/library`, `/members/library/ID` or the guarded `/media/ID` endpoint. A real independent verification, review/approval, media sanitization and publication workflow remains necessary. Do not use this as a production adult-content ingestion pipeline: scanning, EXIF/geolocation metadata removal, moderation appeal/review, performer legal recordkeeping and provider/merchant contracts are outstanding.

The disposable real-HTTP test uploads a test PNG through a multipart form, rejects invalid CSRF and non-images, checks the admin pending count and verifies that anonymous/unverified members cannot fetch the private image. The separate disposable gallery test creates a controlled, synthetic approved record for regression testing and then revokes consent; it is **not** the moderation UI and cannot be used as genuine verification or live publishing.

---

## 0.8.2-dev addition: pending performer roster

The admin moderation form may declare the number of depicted performers on an unreviewed draft and creates one pending record per performer. It does not authorize any content or collect identifying documents. Declaring a roster is one-time; corrections require a new review workflow. The private content entitlement engine now rejects `expected_performers=0` or any mismatch between expected count and complete approved records. Performer identity/consent callbacks do not mark records approved. See `docs/VERIFICATION.md`.

# Content safety, report triage and scan-bound first publication

## Current capabilities

- An authenticated administrator opens `/admin/setup` to apply the idempotent `ModerationSchema` migration **after** member and private-content tables. Back up databases before applying DDL; shared-host MySQL DDL does not roll back.
- Authorized staff open `/admin/moderation` to create private drafts, review queues and reports, quarantine/reject content, and close/dismiss reports. Every mutation requires POST + admin CSRF and current server-side permission. Only active owners/admins may approve scan/performer evidence or invoke controlled first publication; moderators cannot. Actions are appended to `ac_moderation_actions` with actor, reason and time.
- Logged-in members (including pending users) open `/members/report` or `/members/report?id=N` to report a content ID. Requires a valid CSRF token and a 10–1000-byte reason. At most one report per member per content per 24 hours, serialized by row locking. A report atomically quarantines non-rejected content and resets its associated media review states to `pending`; a request targeting already rejected content is a neutral no-op and cannot revive it.
- The entitlement policy additionally denies all access whenever a report is open. Closing a report does **not** automatically restore quarantined or rejected content; the implemented first-publication path accepts only a never-published private draft.
- User-provided report reasons appear only in the authenticated admin queue, HTML escaped. Never put real ID documents or unredacted identity/performer evidence in report reasons; no upload endpoint for those materials exists.

## Deliberate limitations / security review

- Scan-bound image/video/performer approval, first publication and renewed restoration review are implemented only for active owner/admin actors after m25–m30. They require independent assertion/scan evidence and cannot manufacture it. Restoration applies only to prior member/paid publications; rejected/private content remains ineligible. Registered HLS is supported through exact signed processing evidence, but there is no claim of legal recordkeeping, production provider acceptance or real VPS certification.
- Any pending account can report a content ID; this makes it easier to surface urgent safety issues but can be abused to quarantine content. Production needs email confirmation, signup/report abuse detection, trusted moderation escalation, appeal workflows, record retention and incident response.
- `report_id`/`content_id` values are not sensitive, but repeated missing IDs receive a generic success response to minimize enumeration. Secure uploaded evidence should eventually be stored with strong access and retention controls, never exposed in the admin HTML or logs.
- A closed report remains in the database; admin decisions are append-only. No deletion, automated moderation, account reinstatement, bundled independent verification/scanner provider, or external provenance certification is available.
- This is an engineering prototype for use with disposable test accounts/content only. **Do not deploy for public adult-content use.**

## Tests

`php tests/moderation_tests.php`, `php tests/creator_takedown_tests.php` and `php tests/media_scan_publication_tests.php` perform local validation, signed-envelope and permission checks. Disposable MySQL integration in `tests/mysql_install.php` checks migration idempotency, exact-byte scan replay/conflict/tampering, owner/admin versus moderator authority, performer completeness, first publication, infected-result quarantine, takedowns, reports and audits. Browser integration in `tests/mysql_http_auth.py` covers CSRF, escaped reasons, refusal of takedown restoration, retained disposition and protected queues. Local environments without `pdo_mysql` still require GitHub MySQL/MariaDB CI before database integration is considered passed.
## Creator evidence-retention holds — 2026-12-01

After m31, the moderation dashboard lists up to 100 recent creator-owned content records and any current evidence hold. Only an active owner/admin can place or release a hold. Database constraints permit one active hold per content record; release keeps the full original reason, actor and timestamps, records a separate release reason/actor/timestamp, and appends moderation audit. Moderators may view but cannot change holds.

The separate read-only assessment inventories active holds, open reports, open/retained takedowns, media, performer records and retained video inputs. It always reports external policy and jurisdiction review as unverified and erasure as unauthorized. No file or database delete path exists. This is an operational safety boundary, not legal advice, a retention schedule, notice/counter-notice, appeal, or completed erasure workflow. Gate 5 remains open.
