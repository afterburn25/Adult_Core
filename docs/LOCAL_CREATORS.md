## Review queue with more than 50 private submissions — 2026-11-21

The **site-local** moderator text-review queue now uses bounded 50-row keyset pages ordered by submission update timestamp and numeric draft ID. A **Next submitted plans** link appears only when more private plans exist, and the moderator can return to the first page without changing review state. Cursors are bounded, validated, SQL-parameterized and not privileged credentials; the moderator's active local role is checked on **every** page. An additive, repeatable m15 review-queue index supports the same ordering on MySQL 8 and MariaDB 10.11. Invalid cursors fail closed with a 422, never a partial moderation change. This does not create SaaS, creator approvals or any public publishing.

---

## Private review feedback history — m15 (2026-11-21)

On each self-hosted installation, a moderator's request-changes or reject decision now preserves a **private feedback snapshot** identified by the exact submitted text-plan revision, local reviewer ID, decision, note and UTC timestamp. Snapshots are written transactionally with the decision and remain available even after the creator updates or resubmits the plan. They do not duplicate private text in the numeric-only draft action history.

A currently enabled local creator sees the latest 100 feedback decisions for their **own** text plans on `/members/creator`; the local owner/admin sees the latest 100 on the protected read-only `/admin/creators/drafts/{creator_id}` view, including decisions for a suspended profile. Both pages escape text and disable caching/search indexing. The full timeline is **not** visible to moderators through their review queue, other members, or anonymous visitors. The system **never** approves, publishes or licenses a creator through this process.

An owner runs **Admin → Setup** after a backup to apply repeatable `CreatorFeedbackSchema` m15 following m14; history views and review writes fail closed until it is applied. The migration also **preserves one currently visible m14 review note when its exact last numeric event proves the reviewer and decision**. It does not reconstruct earlier overwritten notes or invent a reviewer when no matching event exists. All decisions after m15 use transactional history snapshots. The history is backed up by the encrypted local database backup/recovery workflow; real production drills remain outstanding.

---

## Reversible private plan archives — 2026-11-21

A creator can archive **only an unsent private text plan** from their own authenticated workspace. The owner-installed software retains that plan, its numeric action/audit history, and its slot under the 50-plan per-creator limit; archiving is explicitly **not deletion**. Archived plans stay visible to their owner as read-only records with a **Restore archived text plan** action. Restoration returns an archived plan to private editing without clearing or bypassing any external media, identity, consent, or payment gates.

Both operations require the active site-local creator grant, authenticated member session and CSRF, owned draft ID, expected revision, transactional locks and numeric-only events. A creator cannot archive a rejected, submitted or revision-requested plan, archive someone else's drafts, or skip moderation. The site owner can see the retained status and audit events on the protected local plan-detail page.

---

## Owner-only text-review event history

The owner-only read-only private plans screen now shows the **latest 100 numeric text-review events** for that creator (draft reference, local actor reference, action and UTC timestamp). Feedback and private plan text stay exclusively in their protected draft records, not the event log. Moderators still cannot access this owner-only screen; they see only submitted text in the restricted queue. The owner screen requires the additive text-review migration and fails closed with a setup prompt until it is applied. These are records of local draft workflow actions, not legal content/identity clearance.

---

## Withdrawing a pending text plan — 2026-11-21

Creators can now **Withdraw submitted text plan** while the local moderator has not made a decision. Withdrawal reopens their own plan as a private editable draft and records a numeric-only `withdrawn` event. If a separately reviewed mapped gallery was first-published while the plan remained submitted, the same transaction first changes that gallery to `quarantined / pending`, returns every non-rejected media row to pending review, and appends a generic `creator_plan_withdrawn` moderation audit; delivery therefore closes before editing reopens. The action checks member authentication, CSRF, the active local creator permission, draft ownership, submitted status, and expected revision under locks. It cannot undo requested changes or a rejection, withdraw another creator's work, bypass age/consent checks, restore content, or publish media.

---

# Local creator workspaces — self-hosted only

Adult_Core is **one downloadable, owner-installed application**. Each customer manages their own installation. There is **no central creator network, SaaS signup, vendor-side application or Cajun Web Pro approval of creators**.

## Enable creator planning for a member

After applying the additive Site setup migrations, sign in as the owner or a local administrator and open **Admin → Local creators** (`/admin/creators`). Enter the **existing registered member's email address** (which must already be email-confirmed) and a creator display name. This enables a private planning workspace for that member on **this installation only**. No new login or password is needed; the member uses their existing authenticated account. This local assignment never changes `ac_users.role` or age-verification, consent, paid-entitlement or billing records.

The enabled member opens **Member account → Manage your private creator drafts** (`/members/creator`). They can create or revise a limited number of plain-text private planning drafts using protected forms with CSRF and version checks. An editable private plan may also stage a JPEG, PNG or WebP through the controlled m23 intake. The plan remains in `ac_creator_drafts`; a one-to-one `ac_creator_content` bridge points to a separate `ac_content` record that always begins `draft / private / pending`, and its `ac_media` rows begin pending. The image is decoded, re-encoded and stored outside the public web root. The creator sees counts only—never storage keys or a public/member media URL. Nothing is published or approved by saving a draft or staging an image.

## Stage a private image for moderation

The upload form appears only on the creator's own editable `private` plan and only when PHP has complete GD JPEG/PNG/WebP decode and encode support. Every request requires the authenticated member session, CSRF, exact plan revision, active local creator grant, confirmed email and nonsuspended member state; these conditions and ownership are rechecked under database locks. Input is limited to 8 MiB / 12 megapixels. The original container is never stored: pixels are decoded and re-encoded, then the new owner-only file is rechecked for MIME, dimensions, size and strict metadata-free structure. Suspension immediately closes the workspace and new uploads. A local moderator can inspect or reject the pending media through the existing protected moderation detail and preview routes, but neither the creator intake nor moderator detail has an approval/publish action.

This intake is deliberately incomplete for commercial release. Decode/re-encode normalization is not antivirus or content classification. The workflow does not provide provider-backed age, identity or performer-consent verification, approved malware scanning, safe publication, legally complete takedown/erasure operations or real-host operational acceptance.

### Withdraw a pending image

While an owned image remains pending, the creator workspace shows its numeric record and a **Withdraw pending image** action. Withdrawal requires the current member session, CSRF and exact plan revision and rechecks the active local creator grant and ownership transactionally. It changes that image to rejected, removes moderator preview and any delivery eligibility, and records a generic audit. The private blob is retained; withdrawal is not physical deletion and does not claim to satisfy a future legal erasure or evidence-retention request. Already rejected or otherwise nonpending images cannot be withdrawn again.

### Request whole-content takedown

After a plan has a mapped moderation content record, its active creator can submit a private 10–500-byte whole-content takedown reason. The request requires the current member session, CSRF, confirmed and nonsuspended creator state, owned plan, and exact plan revision. Those conditions are rechecked under locks. m24 retains the case and immediately changes the mapped content to `quarantined / pending` in one transaction; at most one open case may exist for a plan.

The authorized local moderation queue shows the private reason with no-store controls. Its only dispositions are **Retain quarantine** and **Reject content and media**. Both retain the case, resolver, note and moderation audit. Neither restores, publishes nor physically deletes evidence. A creator can see their latest case status and disposition but cannot resolve it. This local safety control does not implement statutory notice, counter-notice/appeal, jurisdiction-specific response deadlines, or a legally reviewed erasure and retention policy.

## Owner suspension and audit

The same local administrator can suspend or restore a creator's private planning workspace. Every status action is checked against the current revision, and suspension immediately denies creator workspace access without deleting saved private drafts or blocking ordinary member sign-in. Owner/admin actions and creator draft edits write numeric-only records to the local `ac_creator_actions` table, avoiding draft content and user emails in the audit.

The owner sees private draft **counts** on the creator-management page. By selecting **View private plans**, a local owner/admin can inspect read-only saved draft titles and descriptions through an authenticated, no-store, noindex URL; suspended creators' retained plans remain available to local owners for incident review. This view cannot publish or modify drafts. One creator cannot read or edit another creator's drafts. No vendor shares this local database or issues a cross-installation account. The role capability is managed in the local MySQL/MariaDB database under an active local owner/admin session and CSRF token, **without requiring the admin password on every change**.

## Submit a private plan for local text review

After creating or revising a private planning draft, the locally enabled creator can choose **Submit text plan for private review**. This sets its *planning* status to `submitted` and blocks further editing while it awaits attention. It remains separate from the public content/media system and is visible to no ordinary subscriber or public guest.

A signed-in **local** owner/admin/moderator uses `/admin/creator-review` to view **submitted text-only plans** and select either **Request changes** or **Reject this text plan**, supplying 10–500 bytes of feedback. There is **no approval/publishing action**. Feedback stays in the creator's private draft row; the associated numeric-only audit records do not contain the private text. The creator sees escaped feedback only in their own private workspace, and the local owner can inspect it in the protected read-only plan view.

A request for changes reopens an **editable** plan, but the creator must save a new private revision before the submit button appears again. Rejected plans remain retained and cannot be edited/resubmitted from the creator account. This text-only triage does not verify the legal age or identity of anyone involved, does not verify performer consent and must not be used to publish or monetize adult content.

The additive `CreatorReviewSchema` migration runs after the local creator schema and requires no central SaaS service. Deploy the updated ZIP, back up the site's DB, and apply **Admin → Setup** to enable text review. The new `ac_creator_draft_events` table has foreign keys and must be included in independent database backups and disposable-test cleanup.

---

## What this does not authorize

The creator workspace alone grants no verification or publishing authority. Email confirmation does not prove legal age, identity, performer rights or consent. A separate m25 moderation path can first-publish an image gallery only after signed exact-byte scan evidence, independent performer assertions, owner/admin human approvals and final transactional rechecks; it cannot invent those external facts or restore quarantined content. A contracted approved scanner, production age/identity/consent providers, video lifecycle, legally reviewed retention/erasure and notice/appeal operations, approved adult-content payment fulfillment, signed upgrades and real cPanel/VPS acceptance **remain separate release blockers**. Do not expose adult media merely because a member has creator planning tools or a pending moderation record.

## Database and tests

`CreatorSchema::migrate()` runs from Admin → Setup after the existing member and email migrations. It adds `ac_creator_profiles`, `ac_creator_drafts` and `ac_creator_actions`; m23 `CreatorMediaSchema` adds `ac_creator_content`; m24 adds retained takedown cases; m25 then adds the signed exact-byte scan ledger used by controlled first publication. None alters software licensing or bundles a remote provider. Both Lite and Pro source ZIPs retain these classes. Run `php tests/local_creator_tests.php`, `php tests/creator_media_tests.php`, `php tests/creator_takedown_tests.php` and `php tests/media_scan_publication_tests.php` for focused controls; disposable `php tests/mysql_install.php` and `python3 tests/mysql_http_auth.py` exercise real database and protected HTTP behavior against MySQL 8 and MariaDB 10.11 in CI. Production release acceptance is still blocked.

## Many local creators

The owner listing is paginated in descending local creator ID order, 50 per page, with an **Older local creators** link when more records exist. Cursor pagination never adds cross-site access or bypasses manager permissions, and prevents older profiles from becoming unmanageable under the per-installation catalog limit.

## Updating a creator's display name

The owner/admin can rename a local creator display label from the same `/admin/creators` listing. The change requires the current local manager role, CSRF token and matching profile revision; concurrent stale edits fail closed. It does not change the member's sign-in email, password, role, age/consent state or any saved private planning draft. There is no password prompt for each routine name change while the administrator's normal secure session remains active.


## Creator workspace dashboard

The member's private workspace shows a five-state plan summary, used slots out of 50, and accessible links for editable, awaiting-review, changes-requested, rejected and archived plans. Filtering uses only the same bounded member-scoped read; no owner or other member data is exposed. Unknown states return 422. All existing revision/CSRF and local assignment safeguards remain. The review feedback history remains available regardless of the plan filter. No publishing, payments or approval capabilities are added.
