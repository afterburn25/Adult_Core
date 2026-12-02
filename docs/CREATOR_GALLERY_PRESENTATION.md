# Creator gallery presentation revisions

This is an internal Gate 5 development boundary, not production acceptance. It does not approve a media record, verify a performer, publish or restore content, grant member access, or establish legal/provider acceptance.

## Schema and setup

After a verified backup, an authenticated owner/admin applies **Admin → Setup**. Additive migration `m32_creator_gallery_presentation_v1` requires m31 and creates:

- `ac_creator_gallery_revisions`: append-only content revision, actor, private change reason and timestamp;
- `ac_creator_gallery_items`: the complete exact media set for that revision, with one unique position per item, one selected cover and a required accessible description.

m32 introduced signed database contract revision 11; the current append-only contract is revision 14 after m35. No prior migration is rewritten.

## Owner workflow

The protected moderation page lists creator-owned private drafts and quarantined prior publications. Only an active owner/admin with `content.publish` may save a revision. The server locks and rechecks the submitted creator plan, active/retained takedowns, content state and complete retained media set. A revision is rejected unless it contains every media record exactly once, positions are contiguous from 1 through the item count, exactly one media record is the cover, and every item has a 3–240 byte UTF-8 accessible description.

Saving appends history and a generic private moderation audit. It cannot alter media review state or content publication state. Published content cannot be edited through this path; quarantined content remains unavailable until the distinct restoration transaction succeeds.

## Publication and member delivery

First publication and restoration already lock the exact gallery media set. For creator-owned content, both transactions now also require the latest presentation revision to match that set exactly. Adding or removing a media record makes the revision stale and blocks publication/restoration until an owner appends a complete replacement revision.

The authorized member detail read repeats that comparison. Stale or malformed creator presentation metadata returns the same unavailable result rather than falling back to database ID order. Valid items render in the retained order with escaped descriptions and an explicit cover cue; every media byte/playlist request still reauthorizes entitlement and safety state independently.

## Evidence and limits

Focused source tests cover the schema/UI/rendering contract. Disposable MySQL/MariaDB acceptance covers authorization, exact-set and stale-revision refusal, retained revisions, publication enforcement and encrypted recovery parity. These are synthetic internal controls. Gate 5 still requires contracted scanner and age/identity/consent providers, approved legal retention/notice/appeal handling, real-host acceptance and independent signoff. All ten commercial gates remain open.
