# Private on-site member notifications

Adult Core can show an authenticated member a private list of newly published or restored content that the account can view now. This beta.12 increment is intentionally limited to the installed website. It does not send email, push notifications or provider requests, and it creates no public or cross-member activity feed.

## Member behavior

The preference at `/members/notifications` is off by default. Enabling it records the current event cursor, so only later publication or restoration events are candidates. A member can turn notices off, turn them on again from the then-current cursor, or mark all current notices read. Every mutation requires the member session CSRF token and the current optimistic revision.

Marking all read advances through every current event, including events the account cannot access. This is deliberate: receiving an entitlement later must not resurrect old private site activity.

## Privacy and authorization

The event table stores only a content identifier, the controlled `published` or `restored` type and the event time. It does not copy a title, creator name, storage key, provider reference, media path or member recipient list.

The feed first requires an authenticated local member with notifications enabled. For every candidate it then evaluates the same current entitlement policy used by the private library before returning the title, visibility label or link. Content that is no longer published and approved, has an open report, lacks required verification, or is outside the account's current membership or purchase entitlement is omitted without exposing its title or identifier. Opening the resulting library link performs the normal independent authorization check again.

## Installation and upgrade

Authenticated **Admin → Setup** applies additive migration `m39_member_onsite_notifications_v1` after the preceding beta.12 member migrations. It creates `ac_member_content_events` and `ac_member_notification_preferences` with complete forward verification and rollback verification. Site Health reports the migration generically. Existing members remain opted out and no historical events are backfilled.

The customer installation and authenticated runtime upgrade inventories include the schema and service through the existing `src/**` package boundary. Database persistence, rollback and installed HTTP/browser behavior must pass disposable MySQL 8 and MariaDB 10.11 Actions before merge. A future beta.12 candidate must also pass predecessor upgrade acceptance before packaging.

## Acceptance boundary

Local focused tests are implementation evidence only. Commercial completion still requires merge-qualified exact-head Actions, signed install and upgrade packages, real Lite cPanel and Pro VPS installation/upgrade persistence, manual cross-browser and accessibility review, and independent security/privacy review. No external notification provider is configured or claimed. All ten commercial gates remain open.
