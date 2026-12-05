# Membership promotion planning drafts

Adult Core can retain private, provider-neutral promotion campaign drafts for an existing configured paid membership plan. This workspace helps an owner or administrator plan:

- a bounded promotion code and internal description;
- a percentage or fixed-amount discount;
- UTC start and end dates;
- a total planned redemption cap; and
- one planned use per member.

Open **Membership tiers** and choose **Create promotion draft**. A paid monthly, annual or fixed-duration plan draft must already exist. Fixed discounts must use that plan's currency and remain below its configured price.

## Safety boundary

Every saved promotion has `state=disabled` and `checkout_effect=none`. The application has no promotion activation, redemption or public-code route. Saving a draft does not:

- change the configured plan price;
- activate a tier or checkout;
- create or renew a membership;
- record or confirm a payment;
- reserve a provider redemption; or
- grant an entitlement.

The private database record is planning input for a future approved provider adapter. That adapter must independently enforce the current schedule, exact plan and currency, provider redemption uniqueness, payment state, refund/chargeback state, member eligibility and all content authorization rules. These drafts are not proof of processor or commercial acceptance.

## Hosting and upgrades

Promotion drafts use the existing `ac_settings` table and therefore require no schema migration or background worker. They are compatible with Lite shared hosting and Pro VPS installations. The runtime class is included in both clean-install and upgrade packages, and the retained private settings are covered by the existing encrypted backup/restore inventory.
