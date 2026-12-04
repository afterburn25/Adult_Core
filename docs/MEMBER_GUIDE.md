# Member guide

Adult Core member behavior is site-operated and self-hosted. The site owner, not Adult Core, supplies the service terms, privacy notice, age/identity process, payment provider, support contact, content policy and legal notices.

Members create an account, confirm control of their email address, and sign in through the site. Email confirmation does not prove age or identity. Where the site requires verified age/identity or performer consent, access remains unavailable until the independently verified evidence and human review are current.

Available pages and galleries depend on the member's active tier, subscription or exact purchase, the site's valid license, current moderation state, performer consent, and media integrity. A previously visible item may fail closed after cancellation, expiry, refund/chargeback, consent withdrawal, report, takedown, quarantine, scan change, license loss or session revocation.

The private library can search by title and filter by access type. These controls operate only over content currently authorized for the signed-in account; they do not reveal unavailable titles, identifiers or catalog totals. Search and filter state remains in the URL when moving to older matching results, so links can be revisited while the underlying authorization remains valid. Opening a gallery or media URL always performs a fresh authorization check.

Viewing history is off by default. A signed-in member can enable it, clear it, or turn it off and erase it at `/members/history`. It contains only currently authorized recent galleries; an authorization change hides a retained row without revealing its former title, ID or timestamp. See [Optional member viewing history](MEMBER_VIEWING_HISTORY.md).

Purchased MP4 delivery, when independently activated on Pro, uses same-origin bounded range requests and does not expose provider URLs or storage keys. Browser download controls do not promise permanent offline access and can stop after authorization changes. HLS and image access are also rechecked by the server; possession of a prior URL is not entitlement.

Members can change passwords and revoke sessions through the implemented account controls. Password recovery and email-confirmation tokens are short-lived private credentials. Report suspected account compromise or content concerns through the site owner's published support/safety channel. Do not send identity documents, payment data or sensitive evidence to an address unless the site's approved procedure explicitly requires and protects it.
