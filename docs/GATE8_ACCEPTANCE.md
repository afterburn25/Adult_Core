# Gate 8 — design and member experience acceptance

Status: OPEN. This is the first targeted closure workstream, not a production launch authorization. Complete each criterion on the same candidate revision; do not substitute a synthetic fixture for independently witnessed real-host or provider evidence.

| Criterion / evidence filename | Required acceptance |
|---|---|
| visual_builder_lite_pro.json | On both licensed editions: create/edit pages, drag and resize images, add text/rows/columns, save and reload, preview, publish and restore drafts; mobile editor and Lite feature-disabled behavior. |
| creator_dashboard.json | Local owner/creator role boundaries, draft creation and revision, private review/feedback, no cross-account access and understandable empty/error states. |
| member_tier_and_account.json | Registration, confirmed email, login/recovery/logout, account controls, tier display and correct access-denial states in both editions. |
| real_host_mobile_keyboard_accessibility.json | Actual HTTPS Lite/Pro hosts; mobile and desktop browser viewports, keyboard-only navigation, focus order, contrast, accessible names, manual screen reader review and documented resolved failures. |
| pro_authenticated_cross_browser_playback.json | Actual licensed Pro host, supported Chromium/Firefox/Safari browser matrix, play/seek, authorization rechecks, expiry/revocation, and Lite denial. |
| provider_purchase_refund_access_lifecycle.json | Approved provider staging checkout and verified subscription/purchase, payment failure, renewal, cancellation, refund and chargeback; correct access and revocation. Depends on gates 3, 4 and 6 where applicable. |

## Current development evidence and external handoff

Merged PRs #142–150 provide the signed receipt verifier, authenticated Lite/Pro editor persistence, native image drag/resize, creator/member responsive tests, pinned Pro runtime delivery, installed Chromium and Firefox generated-pattern playback, active Chromium consent withdrawal, and synthetic paid-tier lifecycle. These are CI development results, not an independently witnessed acceptance receipt for a release candidate.

Before signing, the owner must supply two isolated licensed HTTPS staging sites (Lite Apache/cPanel and Pro VPS with authenticated supervised agent), a Safari test device, a reviewer authorized independently of the implementation, and approved provider staging access. No secrets belong in issues or evidence artifacts. Test the exact candidate SHA; record sanitized environment, case outcomes and reviewer findings for each of the six filenames above. Stop on any failed/unavailable case. Do not mark local synthetic subscription records as verified provider payments. Gate 8 cannot close without these prerequisites.

## Evidence receipt

A separately authorized reviewer must sign a JSON document with these fields in this order: schema (adult-core-gate8-acceptance-v1), gate (8), commit (full 40-character candidate Git SHA), reviewed_at_utc (UTC YYYY-MM-DDTHH:MM:SSZ), checks (object with the six criterion IDs above, in table order, without .json). Each check has result (pass) and sha256 (lowercase hash of its private evidence file), in that order. Each evidence file must describe the exact tested build, environment, cases, outcomes and reviewer findings; omit customer data and secrets. Failed or untested criteria cannot be signed as passing.

Store evidence in a separate private directory (0700; individual files 0600, no symlinks or hardlinks). Keep the reviewer private key offline; the independent owner must verify reviewer authority and pin the SHA-256 of the canonical OpenSSL public PEM separately from the record. The expected commit must be independently established, not copied from untrusted evidence.

Run:
```sh
php scripts/verify-gate8-acceptance.php record.json record.sig reviewer.pem PINNED_SHA256 EXPECTED_COMMIT /private/evidence
```

The signature is base64-encoded RSA SHA-256 over the exact JSON bytes (minimum 2048-bit key). The verifier checks the pinned key, exact candidate commit, six passing criterion digests and a review timestamp within 30 days. It reads bounded private evidence bytes and refuses altered, missing or linked evidence. It does not independently inspect test truthfulness, establish reviewer authority, accept a different candidate, update the canonical gate counter or authorize production. Synthetic key and evidence tests exercise the verifier only.

Closure requires all six real criteria plus independent signoff review and release-matrix integration using trusted approval custody. Until then the gate remains open. Gate 10 and production readiness remain separately fail-closed.
