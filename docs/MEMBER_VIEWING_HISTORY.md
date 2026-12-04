# Optional member viewing history

Adult Core stores no viewing history by default. A signed-in active member may enable it at `/members/history`; the same page provides separate **Clear viewing history** and **Turn off and clear** actions. All mutations require the current member session and CSRF token.

The additive `m38_member_viewing_history_v1` migration is installed through Admin → Setup on both Lite shared hosting and Pro VPS installations. It needs only MySQL/MariaDB and ordinary PHP requests—no worker or scheduled process. The preference and history rows are deleted with the member account. Turning recording off also deletes every retained row in the same database transaction.

History rows contain only the member ID, content ID and last-viewed UTC time. They never copy titles, media paths, storage identities, provider data, performer records or billing evidence. At most 50 rows are retained per member; the browser shows at most 12.

Opening a gallery records it only after the existing member-library detail authorization succeeds. Displaying recent items independently runs the current entitlement, publication, moderation, report, age, email, performer-consent and payment checks before fetching a title, then rechecks authorization before returning it. Revoked or unavailable content produces no title, link, timestamp, ID or count in the member page. A history write failure never grants access and does not prevent an otherwise authorized gallery from loading.

For an installed update, take a verified backup, apply Admin → Setup, then test enable, authorized viewing, clear and disable using a non-production member. This implementation does not provide analytics, administrator surveillance, cross-member history, recommendations or an external tracking integration.
