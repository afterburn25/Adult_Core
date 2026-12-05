# Administrator guide

## Install and personalize a Professional Theme

Open **Add-ons & themes → Professional Themes**. A catalog card offers creator-image tools only when the matching publisher-signed generation is installed, compatible with this edition and freshly verified with a complete blueprint. Use **Preview with creator cutouts** or **Preview backgrounds only**, then choose **Replace Creator Images**. The five-step wizard uploads up to eight transparent PNG/WebP files, assigns only declared public creator slots, adjusts desktop/tablet/mobile transforms, previews all breakpoints and saves one private draft at final confirmation. Steps 1–4 do not change the draft. Publication remains a separate confirmation for non-explicit, rights-cleared, public-safe images; activation and page publication are separate too.

This guide describes the current candidate behavior. It does not authorize a live adult-content service.

## First access

Complete the browser installer only on the licensed HTTPS hostname and correct `public/` document root. After the success record is written, physically delete the entire top-level `install/` directory. The site remains locked while that directory exists. Sign in at `/admin/login` with the administrator created during installation and enroll the required MFA flow before operational use.

Apply the latest additive migrations in **Admin → Setup** after a verified backup. If a privileged operator later forgets the password, `/admin/recover` works only when MFA was already enrolled: the 30-minute emailed link and an authenticator or unused recovery code are both required. Success revokes every privileged browser session. See [Privileged password recovery](PRIVILEGED_PASSWORD_RECOVERY.md). If all MFA factors are lost, use the separately reviewed offline server-owner procedure; there is no email-only reset.

The dashboard's **Finish the essentials** guide is read-only. Its five statuses come from the installed database, the signed-in administrator's MFA row, the published homepage row, staged tier labels, and the owner-private email configuration. A Ready label means only that narrow local condition exists. It does not certify hosting, provider delivery, adult age/consent checks, payments, publication safety, or production readiness. Use the linked administrator screen to review each condition before relying on it.

## Routine administration

- Use the dashboard and site-health report to review installation, licensing, capabilities and blocked release conditions.
- The sidebar groups tools by task. The information marker beside each desktop link supplies a short contextual description; keyboard and assistive-technology users receive the same description through the link itself. Route permissions remain authoritative even when a link is visible.
- In **Site health**, review each external bridge independently. Configure verification and scanners only through owner-private server files described in [External integration readiness](EXTERNAL_INTEGRATION_READINESS.md); the screen is read-only and a local pass is not provider approval.
- Configure the [generic payment-adapter bridge](PAYMENT_ADAPTER.md) only after processor selection and official adapter review. A green local check means only that private ingress configuration and billing schema are ready; it does not mean checkout, refunds, settlement or merchant acceptance passed.
- Manage pages and Design Studio layouts as drafts. Publishing is a separate CSRF-, role-, revision- and confirmation-guarded action; restoring history always creates a new draft.
- Manage members, tiers and creator accounts without treating email confirmation as age or identity verification.
- Keep creator media private until exact-byte normalization, contracted scan evidence, performer age/consent assertions, human review, presentation, moderation and publication checks all pass.
- Use **Content library** for bounded private search and generic operational status. Owners/administrators may retain, reschedule or cancel private UTC publication intent and manually process due items; restricted moderators remain read-only. Scheduling is not approval and every due attempt returns to the authoritative moderation workflow for complete current revalidation. The page deliberately omits private storage/provider/evidence metadata. See [Advanced content management](ADVANCED_CONTENT_MANAGEMENT.md) and [Scheduled publication](SCHEDULED_PUBLICATION.md).
- Treat quarantine, report handling, takedown disposition, appeal review, renewed media review and restoration as separate decisions. None automatically republishes content.
- Enable signed themes/modules only from approved publishers and only when edition, version, dependency, entitlement and capability checks pass. Approved information add-ons with signed local choices use **Add-ons & themes → Configure add-on**; the workspace accepts only declared nonsecret choices and never provider credentials.
- On Pro, review **Video processing** for authenticated local worker heartbeat, failure, drain, queue and redacted email-alert diagnostics. Worker alerting is explicit opt-in in private `config/email.php`; transport acceptance is not provider/inbox proof. Reconcile every warning with the private service journal and retained job evidence because a recent local invocation or accepted email is not proof of systemd supervision or production readiness.

## Operations

Retain encrypted offsite backups and exercise a fresh-host restore before release. The optional [S3-compatible remote vault](REMOTE_BACKUP_VAULT.md) performs a verified upload/download round trip but still requires an approved provider, monitoring and an independent restore drill. Follow the source-maintenance, Pro-worker drain, migration journal and partial-DDL procedures; never delete or hand-edit recovery markers. Verify both detached signatures and checksums before evaluating a source/upgrade set. Incident response requires hosting-edge containment and independent reopen approval, not only application maintenance mode.

Provider integrations remain default-off. Do not enable payments, identity/age/consent verification, scanning, email, storage, downloads or video delivery until the selected provider contract permits the content and the exact adapter has real sandbox/host evidence. Consult `docs/RELEASE_GATES.md` before any launch decision.
