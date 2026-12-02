# Installed verified-billing foundations

## Scope

After a verified backup, **Admin → Setup** applies `m35_verified_billing_lifecycle_v1` after the current performer-consent schema. It provisions the existing provider-neutral verified-event inbox, one-time purchase attempts, subscription contracts and periods, global payment-identity ownership, member cancellation requests, and one-shot cancellation dispatch reservations. The signed database contract advances to revision 14.

Installation is deliberately default-off. It creates no checkout route, processor credentials, webhook endpoint, membership, purchase, subscription, price, refund, settlement, or entitlement. Browser input cannot call the trusted lifecycle projection methods. An approved adapter must independently authenticate provider signatures and freshness, customer/product identity, original amount/currency, period and reversal semantics before recording an event.

The separately registered Pro purchased-MP4 delivery route does not change that rule. It stays empty-404 until an owner-private activation record selects one provider namespace, and it can only read already-authenticated ledger state for a matching member/content pair. The record neither provisions nor verifies a payment. See `PRO_MEDIA_STORAGE.md`.

## Failure and replay boundaries

Provider event IDs are idempotent only when their stored type and exact payload digest match. One provider payment identity may fund only one purchase or subscription contract. Pending events grant nothing; failures, refunds and chargebacks cannot be reversed by a late confirmation. Cancellation dispatch reserves one private idempotency key before transport and ambiguous outcomes require reconciliation rather than an automatic retry.

## Not acceptance

This is installed internal storage and synthetic CI evidence only. Gate 4 remains open for owner selection of an adult-content-compatible processor, a reviewed official adapter, real checkout and customer authentication, sandbox and production refund/chargeback/settlement exercises, operational reconciliation, real-host acceptance and independent signoff.
