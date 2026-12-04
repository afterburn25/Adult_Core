# Private creator video processing results

Additive m28 connects an m27 one-time claim to the existing bounded local Pro FFmpeg primitives. It retains every processing attempt and exact derived-output manifest, but deliberately stops at `pending_scan`.

## m29 signed scan and owner result

- `/webhooks/creator-video-scan` is absent/disabled until private `config/creator-video-scan.php` explicitly names a contracted adapter and secret. It requires verified HTTPS, a bounded JSON body, a five-minute HMAC envelope and exact event/manifest identity.
- [EXTERNAL_INTEGRATION_READINESS.md](EXTERNAL_INTEGRATION_READINESS.md) defines the exact private configuration, Linux custody, schema and redacted **Admin → Site health** check. A local pass does not certify a scanner or Pro host.
- The append-only receipt stores a hashed provider reference and rejects conflicting or stale events. Admission reauthenticates the m28 site-HMAC manifest, normalized MP4, thumbnail and every HLS object.
- `clean` and `infected` advance only to `pending_review`; `error` remains `pending_scan`. An infected result cannot be owner-approved, while rejection still requires a separate owner/admin decision and retains evidence.
- A current owner/admin must separately act through the protected moderation page. Approval requires a fresh latest clean receipt, current Pro submitted-plan/private-draft state and another complete output verification.
- The resulting `approved` or `rejected` status is terminal processing evidence only. m29 does not create `ac_media`, bind delivery, approve the gallery or publish.
- After m30 is installed, an owner/admin may run `php scripts/register-creator-video.php --job-id JOB_ID --actor-id OWNER_ID`. It re-verifies the current clean scan, separate owner approval, submitted private draft and every exact output, then creates only a pending HLS media row plus an authenticated private local binding.
- m30 registration is idempotent and crash-recoverable. A retained descriptor is authenticated against the still-pending media mapping before a retry completes. Approved delivery readers remain closed until the later separate media approval and parent publication decisions both succeed.
- The protected moderation queue adds another distinct decision for registered video media. Approval rechecks the fresh clean scan, exact output manifest, private submitted-plan state, open reports/takedowns and authenticated pending binding. It changes only that media row to approved; the parent content stays `draft` / `private` / `pending` and cannot be delivered.
- Final first publication now accepts approved registered HLS media. A protected preflight reauthenticates the approved binding and every exact output, then the existing publication transaction rechecks the same media registration, terminal job, fresh clean scan, complete approved performer roster, reports, takedowns, tier and submitted creator plan before changing the parent to controlled members/paid publication.
- Later quarantine immediately returns the video media to pending, closing approved binding reads. A distinct owner/admin re-review requires the authenticated pending binding, current clean exact-manifest receipt, complete output verification and clear report/takedown state, but leaves the parent quarantined. Only the final restoration transaction reauthenticates the approved binding and repeats the registration/job/scan plus existing roster/report/takedown/tier/title/visibility checks before reopening the prior publication.

## Processing boundary

- `scripts/process-creator-video.php --once` claims at most one oldest queued input and retains the Pro worker lifetime guard for the complete operation.
- The handler produces a normalized H.264/AAC-or-silent MP4, a JPEG thumbnail and a two-rendition signed HLS VOD bundle under owner-only `storage/pro-video-work`.
- Input authorization and exact bytes are rechecked before claim and again before result staging. The normalized MP4, thumbnail, HLS integrity manifest and every signed HLS object are re-read and verified.
- A site-keyed canonical manifest binds the job, attempt, raw input, exact hashes and bytes, dimensions, duration, audio state, HLS inventory and rendition report. The database retains its JSON, SHA-256 and HMAC.
- Every attempt has fresh output keys and is append-only. Failed or interrupted outputs remain private and unregistered; a retry cannot overwrite them.
- A private per-job nonblocking lock prevents cooperating local processors and stale recovery from acting at the same time. An active owner/admin may explicitly recover a locally abandoned claim only after 30 minutes.

## Explicit non-capabilities

`pending_scan` is not job success. m29 supplies exact scanner receipts and a separate terminal processing review, but m29 alone does not insert `ac_media`, expose a member delivery route, approve the gallery, bind storage delivery, grant an entitlement, publish content, delete failed evidence or prove a production VPS worker. Later stages implement distinct local registration, media review, publication and quarantine restoration, but none certifies a contracted scanner, real VPS worker, monitored hosting, Safari compatibility, purchased-video policy or commercial acceptance.

Gates 5 and 6 remain open, and all ten commercial gates remain open.
