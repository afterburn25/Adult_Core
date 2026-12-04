# Privileged password recovery

Adult Core supports forgotten-password recovery for active owners, administrators, and moderators only when the account enrolled authenticator MFA before the password was lost. Email possession alone is never enough.

## Install and configure

1. Make a verified off-server database backup.
2. Sign in as an owner or administrator and apply **Admin → Setup**. Migration `m36_staff_mfa_password_recovery_v1` creates the private hashed-token ledger.
3. Configure `config/email.php` with an HTTPS `base_url` and either host PHP mail or certificate-verified authenticated SMTP as described in the email configuration guide.
4. Each privileged operator must enroll MFA under **Admin → Account security** and retain the one-use recovery codes offline.

The route is `/admin/recover`. A request always returns a neutral response. For an eligible account, the server stores only a SHA-256 token digest, applies a five-minute resend cooldown, and sends a link that expires after 30 minutes. A delivery failure clears the newly issued token.

## Security boundary

The reset form requires both the emailed link and either a current six-digit authenticator code or one unused MFA recovery code. The database consumes the MFA proof, changes the password hash, clears the temporary-password flag, increments `staff_session_epoch`, clears the recovery token, and writes a private `password_recovered` audit in one transaction. Failure rolls back one-use-factor consumption and credential changes. Success invalidates all privileged browser sessions and pending MFA challenges.

The flow does not change account role or status, disable MFA, reveal whether an account exists, or create an email-only bypass. Accounts without pre-enrolled MFA cannot use it.

## Offline owner procedure

If the operator lost the password and every MFA factor, stop using the web recovery form. A server owner must use a separately reviewed offline credential-recovery procedure with a verified backup, database maintenance window, independent identity verification, forced session revocation, and retained audit evidence. This repository does not yet certify that real-host procedure.

## Acceptance limits

Local loopback SMTP, unit checks, disposable MySQL/MariaDB persistence, installed HTTP behavior, package inventory, and signed migration rehearsals are implementation evidence only. Commercial Gate 8 remains open until the exact candidate is exercised on approved cPanel and VPS staging hosts with real provider delivery, inbox placement, DNS authentication, browser/session review, backup and recovery drills, accessibility testing, and independent security acceptance.
