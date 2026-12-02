# Creator evidence-retention holds

This is a fail-closed local hold ledger, not a retention schedule or legal erasure system. Gate 5 remains open until applicable policy is approved, jurisdictional obligations are independently reviewed, notice/appeal operations exist, and provider-aware disposition is tested on real hosts.

## Apply m31

After a verified backup, an authenticated owner/admin applies **Admin → Setup**. `m31_creator_evidence_retention_holds_v1` requires m30 and creates `ac_creator_evidence_holds`. m31 introduced signed database contract revision 10; the current append-only contract is revision 12 after m33.

## Operational boundary

The moderation dashboard allows an active owner/admin—not a moderator—to place one current hold on a creator-owned content record. The service locks current actor authority and creator ownership, refuses a duplicate current hold, retains a 10–500 byte reason and appends `creator_evidence_hold_placed`.

Release changes the existing hold to `released`, clears only its uniqueness token, retains its original reason and records a separate actor, reason and timestamp. It appends `creator_evidence_hold_released`. Release does not delete or authorize deletion.

`CreatorEvidenceRetention::assessment()` performs a bounded read-only inventory of active holds, open reports, open/retained takedowns, media, performer records and raw creator-video inputs. It always returns:

- `external_retention_policy_verified: false`
- `jurisdictional_review_verified: false`
- `erasure_permitted: false`

No method unlinks storage or deletes database records. Future disposition work must preserve active holds, authenticate exact objects, coordinate all database/storage writers, survive interruption, retain a non-sensitive tombstone where legally appropriate, and be independently accepted against approved policy.
