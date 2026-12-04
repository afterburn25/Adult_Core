# Generic payment-provider adapter bridge

Adult Core ships a real, default-off internal ingress for an independently reviewed provider-specific adapter. It is not a card form, processor SDK, merchant account or provider certification. The adapter remains responsible for the official processor API, hosted checkout/customer authentication, signature verification, event freshness, customer/product mapping, tax and amount validation, refund/chargeback semantics, cancellation transport and settlement reconciliation.

## Private activation

Only after the owner selects an adult-content-compatible processor and the official adapter is reviewed:

1. Keep `config/` outside `public/`, as a real owner-only directory (`0700` on Linux).
2. Copy `config/payment-adapter.example.php` to `config/payment-adapter.php`.
3. Set `provider` to the fixed adapter namespace matching `^[a-z][a-z0-9_-]{2,39}$`.
4. Generate 32–64 random bytes, encode them as 64–128 lowercase hexadecimal characters and set `hmac_secret_hex`. Use this only between the reviewed adapter and Adult Core.
5. Set `enabled` to boolean `true`, set the file to owner-only mode `0600`, and never commit it or place it in browser forms, logs or acceptance evidence.
6. Back up the database, apply **Admin → Setup**, and review the redacted **Admin → Site health** result.

The installed route is `POST /webhooks/billing` over verified HTTPS with `Content-Type: application/json`, a body no larger than 16 KiB, `X-AC-Timestamp: <Unix seconds>` and `X-AC-Signature: sha256=<64 lowercase hexadecimal characters>`. The signature is HMAC-SHA256 over `timestamp + '.' + exact_raw_body` using the decoded secret. The envelope timestamp must be within five minutes; `occurred_at` must be no more than one day old or five minutes in the future.

The endpoint returns `202` for a newly committed event and `200` with `duplicate: true` only for an exact authenticated retry. Missing configuration is `404`. Malformed or forged input is a redacted `401`; an authenticated conflicting, out-of-order or ledger-inconsistent event is a redacted `409`; unavailable database/schema processing is `503` with `Retry-After: 60`. The adapter may retry `503`, but must repair or reconcile `409` before resubmitting. No response exposes the provider namespace, member, content, price, reference, signature check or database state.

## Canonical events

Every object has `event_id`, `type` and integer `occurred_at`. References are 1–190 allowlisted characters, IDs are positive integers, `amount_minor` is the immutable original amount in minor units, and `currency` is a three-letter uppercase code. Subscription timestamps are exact UTC `YYYY-MM-DD HH:MM:SS` values with a positive period no longer than 366 days.

| Event type | Additional exact fields | Effect |
|---|---|---|
| `purchase.registered` | `order_ref`, `payment_ref`, `member_id`, `content_id`, `amount_minor`, `currency` | Atomically records the adapter event, payment identity and a pending purchase. Grants nothing. |
| `payment.confirmed`, `payment.failed`, `payment.refunded`, `payment.chargeback` | Same purchase fields | Atomically records and projects the exact registered purchase. Failure/refund/chargeback cannot be undone by a late confirmation. |
| `subscription.registered` | `subscription_ref`, `member_id`, `tier_id`, `amount_minor`, `currency` | Records an open contract without a paid period. |
| `subscription.period.registered` | `subscription_ref`, `payment_ref`, `starts_at`, `expires_at`, `amount_minor`, `currency` | Records a non-overlapping pending invoice period. |
| `subscription.payment.confirmed`, `.failed`, `.refunded`, `.chargeback` | Same period fields | Projects only the exact registered period and original contract amount/currency. |
| `subscription.nonrenewing` | `subscription_ref`, `payment_ref`, `starts_at`, `expires_at` | Schedules end-of-term cancellation only against an already paid exact final period. |
| `subscription.canceled` | `subscription_ref` | Applies terminal immediate cancellation. |

Registration events must arrive before their lifecycle events. The adapter must retry an out-of-order event only after its prerequisite is durably accepted. A provider event ID is idempotent only when its type and exact raw-body SHA-256 match. One provider payment identity cannot fund multiple purchases, periods or product kinds.

## Example registration

```json
{
  "event_id": "provider-event-20261204-001",
  "type": "purchase.registered",
  "order_ref": "provider-order-001",
  "payment_ref": "provider-payment-001",
  "member_id": 17,
  "content_id": 42,
  "amount_minor": 2499,
  "currency": "USD",
  "occurred_at": 1796360000
}
```

The provider-specific adapter must obtain local member/content/tier mappings through a separately reviewed checkout design; it must never trust those identifiers from the customer browser or raw provider metadata without server-side binding.

## Cancellation transport and reconciliation

The member cancellation form records a request; it never calls a processor or changes access. A reviewed site-owned adapter uses the installed application classes, not a browser route:

1. `CancellationReconciliation($pdo, true)->unresolved($provider)` returns a bounded queue containing local contract IDs and redacted dispatch status only.
2. For `not_dispatched`, `CancellationDispatch($pdo, true)->reserve($contractId, $provider)` durably reserves the request before transport and returns the private provider subscription reference plus a new 64-character idempotency key.
3. The adapter sends exactly one official provider cancellation request using that key, then calls `complete()` once with acknowledged or uncertain transport status. A crash, timeout or ambiguous response is never automatically retried.
4. Reserved, acknowledged and uncertain rows must be reconciled by independently querying the provider using `CancellationReconciliation::identity()`. The adapter submits the verified result as `subscription.nonrenewing` or `subscription.canceled`; a transport acknowledgement alone cannot change the local contract or entitlements.

These APIs are default-off and require an idle exception-mode application PDO connection. Provider references and dispatch keys are private adapter material: never return them to a customer browser, include them in routine logs, or place them in support evidence. Lite integrations must execute on demand or through ordinary host scheduling; no persistent process is required. Pro may use a supervised adapter worker, but worker deployment and recovery need separate real-VPS acceptance.

## Commercial acceptance still required

Before enabling real payments, retain evidence for an owner-approved processor and content policy, official adapter review, hosted checkout authentication, valid/invalid signature and replay exercises, one-time and recurring sandbox payments, renewal, cancellation, refund, partial refund policy, chargeback, failed payment, settlement and reconciliation, real-host behavior, privacy/security review and independent signoff. Synthetic repository events prove only the installed bridge and database invariants. Gate 4 remains open.
