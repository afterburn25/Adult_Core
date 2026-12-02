# Performer consent exact-media scope — Gate 3 development

This is a provider-neutral, fail-closed internal contract. It does not identify a performer, prove legal consent, select a jurisdictional policy or approve a verification vendor.

## Migration

After a verified backup, **Admin → Setup** applies `m34_performer_consent_media_scope_v1` after m33 and the original verification ledger. It creates `ac_performer_consent_scopes`, introduced signed database contract revision 13 and deliberately does not bless legacy generic consent assertions. The current append-only contract is revision 14 after m35. Existing consent timestamps are cleared, human performer approvals return to pending, and affected published content plus retained media are quarantined/pending until independently asserted scope and all separate review steps are renewed.

## Signed contract

A `performer_consent / verified` assertion must include the existing six fields plus:

- `content_id`: the exact content record already owning the performer record;
- `media_set_sha256`: the lower-case SHA-256 returned by `PerformerConsentScope::digestForContent()`.

The digest is domain-separated and canonical over the content ID and every retained media row in ascending ID order. Each row contributes its ID, validated MIME type and a SHA-256 of its private storage identity. Storage identities are never stored in the verification receipt or exposed to members. Existing exact-byte scanner, video-manifest and delivery-integrity checks remain separate mandatory controls; a scope digest is not malware or byte-safety evidence.

A consent revocation must still identify `content_id`, but does not require a media digest that may already be stale. This ensures withdrawal remains available after media changes. A provider event ID is idempotent only when the signed subject, decision, content, scope, reference and time all match.

## Fail-closed use

The provider registry accepts a grant only when the performer belongs to the asserted content and the signed digest equals the current retained set. Recording new consent resets human approval and quarantines published delivery as before. Owner/admin performer approval, first publication, quarantine restoration and every member entitlement check independently require the latest verified consent scope to match the current set. Adding, removing or replacing a retained media identity therefore closes delivery until a new provider assertion and later human/final decisions occur.

The included HMAC endpoint remains disabled by default and is Adult Core's internal adapter boundary, not a vendor protocol. Commercial Gate 3 remains open for a contracted independently reviewed provider, official signature adapter, verified member age/identity flows, lawful consent/withdrawal and retention policy, real-host exercises and independent acceptance.
