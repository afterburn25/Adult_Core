# Installed verified-billing foundations

## Scope

After a verified backup, **Admin → Setup** applies `m35_verified_billing_lifecycle_v1` after the current performer-consent schema. It provisions the existing provider-neutral verified-event inbox, one-time purchase attempts, subscription contracts and periods, global payment-identity ownership, member cancellation requests, and one-shot cancellation dispatch reservations. The signed database contract advances to revision 14.

Installation is deliberately default-off. It creates no checkout route, processor credentials, membership, purchase, subscription, price, refund, settlement, or entitlement. Browser input cannot call the trusted lifecycle projection methods. The registered `/webhooks/billing` route remains externally unavailable with a 404 while private configuration is absent. An approved provider-specific adapter must independently authenticate official provider signatures and freshness, customer/product identity, original amount/currency, period and reversal semantics before translating an event into the [generic payment-adapter bridge](PAYMENT_ADAPTER.md).

The existing one-shot cancellation reservation and reconciliation classes are the outbound adapter boundary: a reviewed site-owned adapter durably reserves before making one provider request, records acknowledged or uncertain transport, and independently reconciles ambiguity without automatic resubmission. A transport acknowledgement never confirms cancellation or changes access. The full contract is in [PAYMENT_ADAPTER.md](PAYMENT_ADAPTER.md).

The separately registered Pro purchased-MP4 delivery route does not change that rule. It stays empty-404 until an owner-private activation record selects one provider namespace, and it can only read already-authenticated ledger state for a matching member/content pair. The record neither provisions nor verifies a payment. See `PRO_MEDIA_STORAGE.md`.

## Failure and replay boundaries

Provider event IDs are idempotent only when their stored type and exact payload digest match. One provider payment identity may fund only one purchase or subscription contract. Pending events grant nothing; failures, refunds and chargebacks cannot be reversed by a late confirmation. Cancellation dispatch reserves one private idempotency key before transport and ambiguous outcomes require reconciliation rather than an automatic retry.

## Not acceptance

This is installed internal storage and canonical ingress with synthetic CI evidence only. Gate 4 remains open for owner selection of an adult-content-compatible processor, a reviewed official adapter, real checkout and customer authentication, sandbox and authorized production refund/chargeback/settlement exercises, operational reconciliation, real-host acceptance and independent signoff.
