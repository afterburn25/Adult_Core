# Lite and Pro comparison

Both editions come from the same signed source ZIP and use the same browser installer. The verified Cajun Web Pro license selects the permitted edition and billing term; host naming, a browser field, or an archive name cannot grant Pro.

| Area | Lite | Pro |
|---|---|---|
| Intended host | Compatible shared hosting | Controlled VPS |
| Core membership, pages, tiers, moderation and image galleries | Included when the corresponding release gates and provider policies are satisfied | Included |
| Creator still-image workflow | Available only when the complete private image-normalization capability is present | Available |
| Private video processing, HLS and purchased MP4 delivery | Visible as **Pro Version Only**, never silently enabled | Requires verified agent, supervised workers, FFmpeg, private storage and approved delivery/payment providers |
| Persistent background jobs | Not required for the Lite core | Required for enabled Pro workflows |
| Encrypted S3-compatible backup transfer/retrieval/freshness monitor | Optional CLI/host-scheduler operation; no persistent process | Same commands, normally scheduled under reviewed VPS operations |
| Executable add-on guest capability | Unavailable | Remains disabled until the signed module, entitlement, local grant and independently confined Pro guest all verify |
| Upgrade artifact | Same authenticated runtime-only ZIP | Same authenticated runtime-only ZIP |
| License loss | Fails closed; does not grant features | Pro routes and admissions fail closed; no automatic Lite data conversion is implied |

Edition eligibility is not production acceptance. Lite still requires a real shared-host installation/restore exercise. Pro additionally requires real VPS worker, storage, video, load, monitoring and isolation evidence. See `docs/hosting.md`, `docs/CAJUN_WEB_PRO_LICENSING.md`, and `docs/RELEASE_GATES.md`.
