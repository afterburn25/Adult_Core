# Creator takedown notices and appeals

This is an internal Gate 5 site-local workflow, not an approved statutory notice, counter-notice, erasure or jurisdictional policy. It never restores or publishes content, approves media, deletes evidence, or certifies a legal outcome.

## Schema and upgrade

After a verified backup, an authenticated owner/admin applies **Admin → Setup**. Additive migration `m33_creator_takedown_notice_appeal_v1` requires m32 and creates:

- `ac_creator_takedown_notices`: exactly one retained creator-visible notice for each resolved creator takedown case;
- `ac_creator_takedown_appeals`: at most one retained appeal for each notice/case, with an open or terminal response state.

Existing resolved cases receive a generic notice derived only from their retained disposition. Private historical resolution notes are not copied into creator-visible text. m33 introduced contract revision 12; the current append-only contract is revision 13 after m34. No earlier migration is rewritten.

## Notice and appeal lifecycle

A moderator can resolve an open creator-requested takedown only as `retained` or `rejected`. The same transaction now records a bounded creator-visible notice. The owning active local creator can submit one bounded appeal through the private workspace. Ownership, confirmed email, local creator grant, case, notice and restrictive content state are locked and rechecked.

An active moderator may uphold an appeal. Only an active owner/admin with `content.publish` may record `review_granted`, and only for a retained case whose content remains `quarantined / pending`. A review grant does not change the case, content, media, performer, entitlement or delivery state. It only removes that retained case as a blocker for later, separately authorized renewed media/performer review and the existing final restoration transaction. Open appeals and upheld retained cases continue to block that path. Rejected content cannot enter renewed review through this workflow.

Every transition is append-retained and audited. Creator and moderation pages are private, no-store, CSRF-protected, bounded and HTML-escaped. Encrypted recovery includes the case, notice, appeal and audit history.

## Remaining acceptance

The implementation supplies a concrete local notice/appeal operation, but it does not define jurisdictional deadlines, statutory language, service/delivery proof, external complainant handling, provider disposition, lawful erasure, or retention schedules. Gate 5 still requires approved legal policy, contracted scanner and verification providers, real-host exercises, independent review and owner acceptance. All ten commercial gates remain open.
