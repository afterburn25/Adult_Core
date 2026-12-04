# Independent verification adapter — 0.8.2-dev (NOT production verification)

This is a **protocol scaffold**, not a configured age-verification vendor and not legal compliance by itself. No provider is bundled. The `/webhooks/verification` endpoint is **disabled by default** until `config/verification.php` exists, has a verified adapter configuration, and `enabled` is explicitly true. Never use a self-issued HMAC secret as a substitute for an approved independent provider.

## Provider requirements before enabling

- Contract with a provider whose API and jurisdictional coverage meets the site's requirements. Obtain written specifications and validate the provider's genuine signature format, adult-age rules, performer identification, consent and revocation semantics, retention, and response times. The current HMAC envelope is *Adult Core's own proposed transport*, not any vendor's official webhook format.
- Build and review a vendor-specific adapter that converts authenticated provider results into the six-field internal claim format below. The provider must issue the results; a website operator must **not** be able to self-issue a successful verification event. Never log the raw provider body, documents, legal names or biometric identifiers.
- Store the adapter secret only in `config/verification.php` outside `public/`, owned by the PHP user, with restricted permissions. Use HTTPS and rotate shared keys through a coordinated maintenance window. `config/verification.example.php` is intentionally disabled.
- Follow [EXTERNAL_INTEGRATION_READINESS.md](EXTERNAL_INTEGRATION_READINESS.md) for the exact private file format, Linux custody, migration and redacted **Admin → Site health** check. A passing local check is not provider acceptance.

## Internal signed claim contract

POST JSON (max 8 KiB) to `/webhooks/verification`, with `X-AC-Timestamp: <Unix seconds>` and `X-AC-Signature: sha256=<64-lowercase-hex>`. Signature: HMAC-SHA256(secret bytes, `timestamp + '.' + exact_raw_body`). Timestamp must be within 5 minutes of server time.

```json
{
  "event_id": "provider_event_123456",
  "claim_type": "member_age",
  "subject_id": 123,
  "decision": "verified",
  "reference": "opaque-provider-ref-123456",
  "occurred_at": 1795100000
}
```

- `claim_type`: `member_age`, `performer_age`, or `performer_consent`.
- `subject_id`: an existing member ID or an existing **individual performer record ID**, not a content ID. The site admin may declare a private roster in `/admin/moderation`. After m25, an owner/admin may separately mark a record reviewed only when both provider assertions exist; the operator cannot create those assertions through the moderation UI.
- `decision`: `verified` or `revoked`; use revocations to immediately remove prior assertions and re-quarantine affected media.
- `occurred_at`: provider event UNIX time, no more than one day old or five minutes in the future. Events are applied only if newer than the last event for that subject and claim type; duplicate event IDs are idempotent. Provider reference is stored as SHA-256 only.

For `performer_consent / verified`, the signed JSON additionally requires `content_id` and `media_set_sha256`; for `performer_consent / revoked`, it additionally requires `content_id` only. See [PERFORMER_CONSENT_SCOPE.md](PERFORMER_CONSENT_SCOPE.md). Member-age and performer-age claims reject these extra scope fields.

**Do not send real identity documents in webhooks or HTTP logs.** m34 binds an independently asserted performer consent decision to the current retained media identities, but it does not establish vendor authenticity or legal sufficiency. A contracted adapter must ensure the actual provider reviewed that exact scope and authorization for every depicted person.

## Fail-closed semantics

`VerificationSchema` adds `ac_verification_receipts` and `ac_content.expected_performers` via additive `/admin/setup` migration. An unknown expected performer count (0) or mismatch with fully approved performer records **denies protected media access**. New roster records begin pending. Verification callbacks do **not** activate members, approve content, approve performer records, or publish media. m25 adds a separate owner/admin human-review step and fail-closed first-publication transaction; neither can manufacture missing provider assertions.

Age assertion revocation removes the prior `ac_age_verifications` row; performer assertion changes reset record review status to `pending`, invalidate media review, and quarantine already published content. m34 additionally requires a current exact-media consent scope during human approval, publication, restoration and every delivery authorization. Moderation reports remain independent blockers. The m25 first-publication flow consumes these assertions only after separate review; real adult deployment still requires contracted providers, legal review and external acceptance.

## Tests

`php tests/verification_tests.php` exercises signature/timestamp/body validation. The disposable MySQL integration in `tests/mysql_install.php` checks replay prevention, stale-event rejection, age revocation, performer consent revocation, and incomplete-roster denial. CI is required for the MySQL tests; the local environment has no `pdo_mysql`.
