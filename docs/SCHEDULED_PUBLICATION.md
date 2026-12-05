# Scheduled publication

After applying `m41_content_scheduled_publication_v1`, owners and administrators
with `content.publish` can schedule a private pending draft from **Admin →
Content library**. Restricted moderators can view the calendar but cannot
schedule, cancel, or execute it. Times are entered and stored in UTC.

A schedule is private intent, not approval. Saving or cancelling it never
changes content visibility. When due, the runner calls the same final
`ModerationRepository::publishDraft()` authority used by interactive
publication. It revalidates the active publisher, exact title, membership tier,
current image and video scans, human media and performer review, exact consent
scopes, gallery presentation, reports, takedowns, creator plan, and authenticated
video delivery binding. Any failure leaves the content private and records only
a generic refusal code.

## Lite / cPanel cron

Use the PHP binary and absolute installed path provided by the host. A typical
once-per-minute cPanel cron command is:

```text
/usr/local/bin/php /home/ACCOUNT/adult-core/scripts/publish-scheduled-content.php
```

The command is finite, takes no arguments, claims at most ten due schedules,
and requires an installed READY application with a valid license and m41. No
root access or persistent process is required. If cron is unavailable, an
owner/administrator can use **Process due items now** in the private calendar;
this is an operational fallback, not unattended delivery.

## Pro supervision

A VPS may run the same command from a timer or cron. It is safe to retry:
claims are token-bound, stale processing claims are recoverable after fifteen
minutes, and each execution still performs final publication checks. Operators
must configure their own service monitoring; this milestone does not claim a
real VPS supervisor deployment.

Back up before applying m41. Rollback drops only `ac_content_schedules` and its
migration marker, so pending calendar state is lost. The source/install and
runtime upgrade inventories include the schema, service, runner and CLI. Real
cPanel/VPS execution, independent security review, and commercial acceptance
remain open; no release gate is closed.
