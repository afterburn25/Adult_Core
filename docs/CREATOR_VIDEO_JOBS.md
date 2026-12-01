# Private creator video job claims

Additive m27 adds a retained Pro-only queue and worker-claim ledger for exact m26 creator MP4 inputs. It is a claim and failure-recovery boundary, not video processing completion.

## Controls

- Only an active owner/admin with `content.publish` may queue an `authorized` input.
- Queue and claim recheck Pro edition, submitted plan, the exact creator-draft/content bridge, private pending content and the current owner-only MP4 hash, byte count and stable file identity.
- One retained job exists per input. Claims are CLI-only, oldest-first and serialized with a database row lock.
- Each claim returns a random 256-bit token once; the database stores only its SHA-256. Only that token may report failure.
- Failed jobs may be explicitly requeued by an owner/admin after all exact-input checks, with no more than three claims total.
- There is intentionally no success transition. m27 cannot create `ac_media`, derived HLS/MP4/JPEG output, scan approval, performer approval, entitlement or publication.

## m28 continuation

`CreatorVideoProcessor` now binds a claim to an append-only processing attempt and exact derived-output manifest, stopping at `pending_scan`. See [CREATOR_VIDEO_PROCESSING.md](CREATOR_VIDEO_PROCESSING.md). The parent job remains processing and cannot be failed/retried after pending-scan evidence is staged.

## Remaining work

Bind exact video scanner receipts and separate owner review to the retained m28 manifest, add a genuine terminal result only after both, connect approved results to private delivery media, define evidence-aware retention cleanup, and obtain real Pro VPS acceptance. Gates 5 and 6 remain open; all ten gates remain open.
