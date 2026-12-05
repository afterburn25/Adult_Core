# Public membership tier-name snapshot

Adult Core can show an explicitly published list of tier names on a published Membership page. This is presentation only. It does not publish prices, benefits, member or content counts, checkout state, payment claims, entitlements, or private media.

## Install or upgrade

Back up the site, then open **Admin → Site setup** and apply additive migration `m43_public_membership_snapshot_v1`. It creates one small MySQL/MariaDB snapshot record and requires no worker, cron job, root access, or source edit. The migration is included in full-install and authenticated upgrade packages.

## Manager workflow

1. Configure tier labels through **Admin → Membership tiers**. Only existing active tier records are eligible; a new label remains inactive.
2. Under **Explicit public snapshot**, select and order eligible labels, then save the private draft. Saving does not change the website.
3. Type `PUBLISH MEMBERSHIP NAMES` exactly to copy the saved names and order into the public snapshot.
4. Publish the core Membership page separately. A draft or missing page remains a 404 even when a name snapshot exists.
5. Type `UNPUBLISH MEMBERSHIP NAMES` exactly to remove the public names. The private draft and tier records remain.

Publication uses authenticated site-settings authority, CSRF protection, and an optimistic revision. A later private rename does not silently rewrite published text; republish to change it. If a snapshotted tier is deactivated or removed, it disappears immediately. If none remain eligible, the public component shows a truthful empty state.

## Security boundary

The public renderer is core-owned in both plain pages and signed Theme Blueprint v2 pages. Theme packages cannot choose the data source or inject names, markup, prices, links, styles, or purchase claims. Names use the existing bounded tier-label rules and are HTML escaped. Anonymous and member GET/HEAD requests are read-only. The component never authorizes content or establishes age, payment, consent, or membership status.

Disposable MySQL/MariaDB, installed HTTP, and Chromium checks are implementation evidence only. They do not establish processor approval, real-host acceptance, a published release, or a commercial gate closure.
