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
- `authorized` means processing input authorization only. m27/m28 may later claim it and create private `pending_scan` outputs, but authorization itself does not approve performers, approve the gallery, grant an entitlement, create delivery media or publish content.

## Database upgrade

After a verified backup, an authenticated owner/admin applies **Admin → Setup**. Additive migration `m26_creator_private_video_intake_v1` requires m25 and creates the retained video-input ledger. Additive m27 creates the bounded worker-claim ledger, m28 adds append-only processing attempts, m29 adds signed scan receipts plus separate owner review, m30 adds crash-recoverable pending delivery registration, and m31 adds creator-content evidence holds without deletion authority. The signed database contract revision is 10.

## Remaining work

m27 implements exact authorized-input queueing and one-time worker claims; m28 retains exact normalized MP4, thumbnail and HLS output as `pending_scan` with stale-claim recovery; m29 binds signed scan evidence and a separate terminal owner result; m30 converts only approved exact results into authenticated pending private media. m31 can hold creator-content evidence but cannot erase it. The next increments must implement approved policy-driven, crash-safe storage disposition, complete thumbnail/gallery operations and real Pro VPS acceptance. Gate 5 and Gate 6 remain open.
