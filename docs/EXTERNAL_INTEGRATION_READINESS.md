# External verification and scanner bridge readiness

Adult Core ships fail-closed internal callback contracts, not provider services. Site Health covers age/identity, image scanning, creator-video scanning and member billing. A green local bridge check means only that the private configuration and installed schema are ready to receive an adapter callback. It does not prove that a provider is contracted, approved, reachable or independently accepted, and it closes no commercial release gate.

## Private server configuration

Complete these steps on the installed server only after selecting and reviewing a provider-specific adapter:

1. Keep the project `config/` directory outside the Apache document root and owned by the PHP account. On Linux, use mode `0700` for the directory. Do not use a symlink.
2. Copy only the applicable disabled example:
   - `config/verification.example.php` to `config/verification.php` for age, identity and performer assertions;
   - `config/media-scan.example.php` to `config/media-scan.php` for private image scanning;
   - `config/creator-video-scan.example.php` to `config/creator-video-scan.php` for Pro creator-video output scanning.
   - `config/payment-adapter.example.php` to `config/payment-adapter.php` for the generic member-billing ingress described in `docs/PAYMENT_ADAPTER.md`.
3. Set `provider` to a stable lowercase adapter ID matching `^[a-z][a-z0-9_-]{2,39}$`.
4. Generate 32–64 random bytes with a cryptographically secure generator, encode them as 64–128 lowercase hexadecimal characters, and set `hmac_secret_hex`. Use a distinct secret for each bridge.
5. Set `enabled` to boolean `true`, make each file owner-only mode `0600` on Linux, and never commit it, place it under `public/`, paste it into the browser, or include it in support evidence.
6. Back up the database and apply pending additive migrations from **Admin → Setup**. Then review **Admin → Site health**. The redacted JSON export contains no configured provider ID, secret or absolute private path.

Rotate a secret only in a coordinated maintenance window with the external adapter. A missing, linked, unreadable, group/other-accessible, malformed or disabled file fails the local readiness check.

## Callback contract

Each adapter must send `POST` over verified HTTPS with `Content-Type: application/json`, an exact body no larger than 8 KiB, `X-AC-Timestamp: <Unix seconds>` and `X-AC-Signature: sha256=<64 lowercase hexadecimal characters>`. The signature is HMAC-SHA256 over `timestamp + '.' + exact_raw_body` using the decoded bridge secret, and the timestamp must be within five minutes of server time.

| Bridge | Callback | Required schema | Detailed payload contract |
|---|---|---|---|
| Independent age/identity verification | `/webhooks/verification` | `m8_verification_receipts_v1` | `docs/VERIFICATION.md` |
| Private image malware scanning | `/webhooks/media-scan` | `m25_signed_media_scan_publication_v1` | `docs/MEDIA_SCAN_AND_PUBLICATION.md` |
| Private creator-video scanning | `/webhooks/creator-video-scan` | `m29_creator_video_scan_review_v1` | `docs/CREATOR_VIDEO_PROCESSING.md` |
| Member payment adapter | `/webhooks/billing` | `m35_verified_billing_lifecycle_v1` | `docs/PAYMENT_ADAPTER.md` |

The creator-video bridge is Pro-only; an absent creator-video configuration is reported as not applicable on an installed Lite edition while still showing the Pro callback requirement. The adapter must authenticate the upstream provider before translating its result into this internal contract. Never let an operator self-issue a successful provider assertion. Real staging acceptance must retain provider-side request/event evidence without copying identity documents, biometrics, media bytes or secrets into release evidence.

## Acceptance still required

Before commercial use, record the contracted provider and approved policy, exercise valid/invalid/replay/revocation or infected/error paths on an approved staging host, verify database persistence and fail-closed delivery, complete legal/security/privacy review, and obtain the required independent acceptance. Local diagnostics and repository tests are not substitutes for those steps.
