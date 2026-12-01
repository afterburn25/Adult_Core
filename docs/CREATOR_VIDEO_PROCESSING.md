# Private creator video processing results

Additive m28 connects an m27 one-time claim to the existing bounded local Pro FFmpeg primitives. It retains every processing attempt and exact derived-output manifest, but deliberately stops at `pending_scan`.

## Processing boundary

- `scripts/process-creator-video.php --once` claims at most one oldest queued input and retains the Pro worker lifetime guard for the complete operation.
- The handler produces a normalized H.264/AAC-or-silent MP4, a JPEG thumbnail and a two-rendition signed HLS VOD bundle under owner-only `storage/pro-video-work`.
- Input authorization and exact bytes are rechecked before claim and again before result staging. The normalized MP4, thumbnail, HLS integrity manifest and every signed HLS object are re-read and verified.
- A site-keyed canonical manifest binds the job, attempt, raw input, exact hashes and bytes, dimensions, duration, audio state, HLS inventory and rendition report. The database retains its JSON, SHA-256 and HMAC.
- Every attempt has fresh output keys and is append-only. Failed or interrupted outputs remain private and unregistered; a retry cannot overwrite them.
- A private per-job nonblocking lock prevents cooperating local processors and stale recovery from acting at the same time. An active owner/admin may explicitly recover a locally abandoned claim only after 30 minutes.

## Explicit non-capabilities

`pending_scan` is not job success. m28 does not insert `ac_media`, accept a scanner decision, expose a review preview, approve the video, bind storage delivery, grant an entitlement, publish content, delete failed evidence or prove a production VPS worker. The parent m27 job remains `processing` until later scanner and separate owner-review work supplies a genuine terminal transition.

Gates 5 and 6 remain open, and all ten commercial gates remain open.
