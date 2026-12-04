# Member email confirmation — 0.8.3-dev

This feature establishes **inbox ownership**, not legal adult age, identity, performer consent, payment eligibility, or permission to view content. All new accounts remain `pending`. Registration and email confirmation cannot activate an account. An age assertion cannot bypass the email confirmation prerequisite.

## Deployment

1. Back up the database, then sign in to `/admin/setup` and apply the additive migrations. This creates `ac_member_email_confirmations` and migration `m9_member_email_v1`.
2. Optional outgoing email: copy `config/email.example.php` to private `config/email.php`; set `enabled=true`, a fixed HTTPS `base_url` (origin only, no path/query, no trailing slash), a validated `from` address, and `transport` to `mail` or `smtp`. Never derive a link from the incoming Host header. Keep the configured file out of source control, outside the public web root, and owner-readable only.
3. For host-managed PHP delivery, use `transport => 'mail'` and confirm PHP `mail()` is available. For SMTP, provide the server hostname, integer port, `starttls` (normally 587) or implicit `tls` (normally 465), provider username/password, and a 1–30 second timeout. Remote plaintext SMTP is refused. `none` is accepted only for `localhost`, `127.0.0.1`, or `::1` when the server has a trusted local MTA relay. TLS certificate and hostname verification cannot be disabled by configuration.
4. Sign in as an owner/admin and open **Admin → Email delivery**. The page reports only transport type, protection and credential-presence status; it never renders the SMTP endpoint, username or password. Its CSRF-protected diagnostic sends a neutral message only to the signed-in administrator address and is limited to one attempt per minute. “Accepted” means only that the configured transport accepted the message; it does not certify inbox placement or provider approval.
5. Members can view `/members/email` and request a new link when delivery is enabled; successful signup attempts to email a link when configured. A new request invalidates the previous link and is limited to once every five minutes per member.
6. Confirmation links last 30 minutes. GET only presents a form; CSRF-protected POST consumes the token. Only a SHA-256 hash is stored. Expiration, replay, invalid tokens, revoked members, and unknown users fail closed.

## Security and limitations

- Disable or omit private `config/email.php` to keep sending disabled. A member cannot confirm an email without access to a delivery provider or approved administrative remediation. Do not fake confirmations or use the CLI fixture against real member databases.
- The site has not been accepted on real shared hosting or against an owner-selected transactional provider. SMTP socket/TLS availability, credentials, provider content policy, SPF/DKIM/DMARC, sending reputation, bounces and inbox placement remain site-specific external acceptance. Never send passwords, adult media, identity documents, or performer consent documents through this module.
- The repository's test-only CLI token issuer, `tests/mysql_http_fixture.php issue-email`, requires an explicitly disposable database confirmation and is not a public route.
- `Entitlements` now refuses member private content when `ac_member_email_confirmations.confirmed_at` is absent, even if age verification and entitlements are otherwise present. Existing active accounts must use the email flow; do not introduce a silent bypass.
- Users should never have to upload government identification to confirm an email address. Adult age/identity is a separate provider-dependent workflow requiring appropriate legal and privacy review.

## Verification

`php tests/site_member_tests.php`, `python3 tests/smtp_delivery_integration.py`, and other local suites can run without MySQL. The SMTP integration opens a real loopback socket, authenticates, transfers three bounded messages, verifies dot-stuffing and rejects bad credentials/missing required STARTTLS; it never contacts an external provider. `php tests/mysql_install.php` verifies one-use, cooldown, and expiration with disposable MySQL. `python3 tests/mysql_http_auth.py` uses the installed HTTP application plus a loopback SMTP server for owner diagnostics, signup confirmation and password recovery on ephemeral MySQL/MariaDB. External provider and real-host delivery remain unverified.
