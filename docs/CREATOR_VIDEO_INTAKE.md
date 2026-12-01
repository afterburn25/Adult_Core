# Private creator video intake

This development increment adds a Pro-only, non-deliverable MP4 intake for creator-owned private plans. It is an input custody and review boundary, not a finished video pipeline or publication feature.

## Boundaries

- Lite shows the feature as **Pro Version Only** and accepts no video upload.
- Pro accepts only an HTTP upload verified by PHP as an uploaded file, at least 12 bytes and at most 256 MiB, with `video/mp4` MIME and an MP4 `ftyp` box.
- The server streams the upload into an exclusive owner-only file under `storage/pro-video-work/`, computing SHA-256 while copying and checking that the source and destination remain stable.
- The raw input is recorded in `ac_creator_video_inputs`; it is never inserted into `ac_media`, has no public/member/moderator byte route, and cannot be selected by gallery or entitlement code.
- A plan retains at most five video inputs, including withdrawn or rejected evidence. This prevents repeated withdrawal from becoming unbounded private storage.
- A creator may withdraw only a pending input. The database record and private bytes remain retained for local audit.
- A moderator may reject a pending input. Only an active owner/admin may authorize later processing, and only after the creator text plan is submitted.
- `authorized` means processing input authorization only. It does not run FFmpeg, create HLS/MP4 delivery assets, approve performers, approve the gallery, grant an entitlement, or publish content.

## Database upgrade

After a verified backup, an authenticated owner/admin applies **Admin → Setup**. Additive migration `m26_creator_private_video_intake_v1` requires m25 and creates the retained video-input ledger. Additive m27 then creates the separate bounded worker-claim ledger. The signed database contract revision is 6.

## Remaining work

m27 now implements exact authorized-input queueing, one-time worker claims and bounded failure/requeue evidence, but deliberately has no success transition. The next video-management increments must implement processing results and interruption/cancellation recovery, scan/evidence binding for derived assets, thumbnail and gallery selection, final publication/re-restoration checks, storage retention, and real Pro VPS acceptance. Gate 5 and Gate 6 remain open.
