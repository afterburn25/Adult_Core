# Member favorites and saved collections

This beta.12 increment adds private organization to the authenticated member library. A member can favorite currently authorized content, create up to 20 named collections, and save up to 200 references in each collection. The controls use ordinary server-rendered forms and work without JavaScript on Lite shared hosting and Pro VPS installations.

## Install or upgrade

Back up the installed database, sign in as an authorized administrator, and use **Admin → Setup**. The append-only `m37_member_favorites_collections_v1` migration creates three InnoDB tables and is included in signed database contract revision 16. Existing content, memberships, media, moderation and billing records are not rewritten.

Members then use **Account → Favorites and collections** or the save controls in **Private library**. Collection names are private to the owning local member account.

## Security and privacy boundaries

- The saved tables contain only member/content references, member-owned collection labels and timestamps. They never copy titles, media paths, provider evidence, payment data or entitlement decisions.
- Every favorite or collection addition requires a fresh `Entitlements::canView()` decision. Every saved-page response rechecks entitlement before selecting a title and rechecks again before returning it.
- A moderation complaint, consent change, membership expiry, payment revocation or account suspension immediately removes the content ID and title from the saved page. The private reference may remain so it can reappear after legitimate access is restored; unauthorized reference counts are not shown.
- Collection reads, edits and deletes are scoped by the member ID from the server session. Browser-supplied member IDs are never accepted. Missing, unowned and unauthorized targets use the same metadata-free response.
- All changes are authenticated POST requests with member CSRF validation. Anonymous requests redirect to member sign-in. No saved action publishes content, grants access, changes moderation, creates a charge or changes consent.

The installed browser and disposable database suites are acceptance fixtures only. Real cPanel/VPS installation, independent accessibility/security review, external provider acceptance and every commercial release gate remain open.
