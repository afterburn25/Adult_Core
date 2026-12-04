# Administrator guide

This guide describes the current candidate behavior. It does not authorize a live adult-content service.

## First access

Complete the browser installer only on the licensed HTTPS hostname and correct `public/` document root. After the success record is written, physically delete the entire top-level `install/` directory. The site remains locked while that directory exists. Sign in at `/admin/login` with the administrator created during installation and enroll the required MFA flow before operational use.

## Routine administration

- Use the dashboard and site-health report to review installation, licensing, capabilities and blocked release conditions.
- Manage pages and Design Studio layouts as drafts. Publishing is a separate CSRF-, role-, revision- and confirmation-guarded action; restoring history always creates a new draft.
- Manage members, tiers and creator accounts without treating email confirmation as age or identity verification.
- Keep creator media private until exact-byte normalization, contracted scan evidence, performer age/consent assertions, human review, presentation, moderation and publication checks all pass.
- Treat quarantine, report handling, takedown disposition, appeal review, renewed media review and restoration as separate decisions. None automatically republishes content.
- Enable signed themes/modules only from approved publishers and only when edition, version, dependency, entitlement and capability checks pass.
- On Pro, review **Video processing** for authenticated local worker heartbeat, failure, drain, queue and redacted email-alert diagnostics. Worker alerting is explicit opt-in in private `config/email.php`; transport acceptance is not provider/inbox proof. Reconcile every warning with the private service journal and retained job evidence because a recent local invocation or accepted email is not proof of systemd supervision or production readiness.

## Operations

Retain encrypted offsite backups and exercise a fresh-host restore before release. Follow the source-maintenance, Pro-worker drain, migration journal and partial-DDL procedures; never delete or hand-edit recovery markers. Verify both detached signatures and checksums before evaluating a source/upgrade set. Incident response requires hosting-edge containment and independent reopen approval, not only application maintenance mode.

Provider integrations remain default-off. Do not enable payments, identity/age/consent verification, scanning, email, storage, downloads or video delivery until the selected provider contract permits the content and the exact adapter has real sandbox/host evidence. Consult `docs/RELEASE_GATES.md` before any launch decision.
