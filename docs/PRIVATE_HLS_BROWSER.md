# Experimental cross-browser private HLS loader

The production member gallery retains its native HLS player and existing CSP. `public/assets/private-hls-loader.js` is an experimental, standalone HLS.js-compatible loader, not included in production HTML. It restricts every fetch to the exact existing authenticated video route and asset ID, prohibits query strings, URL normalization, redirects and ranges, uses same-origin credentials and no-store, bounds playlists to 16 KiB and segments to 8 MiB, and times out or aborts failed reads. Browser client checks complement, never replace, server authorization of every request. Node regression tests cover allowed and denied URLs, redirect refusal, size bounds and HTTP denial.

Before enabling in member HTML, pin and independently review an exact locally hosted HLS.js distribution (no CDN scripts), exercise the real loader API with synthetic HLS in Chromium and Firefox, validate media source CSP narrowly on the member gallery, and confirm revocation during playback. No third-party runtime has been bundled or approved by this change. Native HLS behavior and current production routes are unchanged.


## Synthetic browser acceptance

The rendered-site CI now installs the exact HLS.js 1.7.4 package in a disposable directory with install scripts disabled, generates eight seconds of synthetic H.264 test patterns with FFmpeg, and hosts a loopback fixture requiring an HttpOnly same-origin cookie on every playlist and segment. Chromium must decode frames and advance playback through the actual restricted loader. The fixture uses a narrow test-only CSP and checks that media requests remain on the one asset path without byte ranges. No npm dependency is included in the installed product. This does not yet verify Firefox, real member entitlement revocation or production CSP integration.

HLS.js 1.7.4 supplies a zero/zero range sentinel for whole segments. The loader accepts only absent/zero range fields, never sends Range headers, delivers complete validated segment bytes to the progress callback and preserves successful stats when destroyed. A scoped denial event allows the fixture to stop and clear playback immediately after a subsequent segment denial. The synthetic revocation run serves one segment and then refuses further segments. This cannot erase bytes previously delivered to a browser or substitute for actual server-side entitlement enforcement.


Chromium decoded the synthetic video on the corrected whole-segment adapter in CI run 46346084965. That run failed during temporary browser profile deletion (ENOTEMPTY), before the revocation run. The fixture now shuts down its dedicated browser process group before retrying temporary profile cleanup. Firefox uses the same cookie-gated loopback fixture and separate headless profile; both normal playback and subsequent segment denial must pass. Browser results remain synthetic and do not certify actual production deployment.


## Reusable player component

The Chromium and Firefox normal/revocation acceptance step passed at commit ccd56b34 (run 46346315920). The new local `private-hls-player.js` component centralizes the exact-version MSE engine setup, per-asset denial handling, terminal error shutdown and pagehide cleanup. It removes media sources and destroys the engine on denial; no external or native fallback is attempted after a denial. It does not call play automatically. The existing synthetic browser fixture now tests this reusable component rather than duplicating player logic. Production pages do not load it yet; signed distribution provenance, a narrow gallery CSP and real-host acceptance still need verification.


## Upstream runtime custody

The next browser acceptance build uses the HLS.js v1.7.4 GitHub release asset `release.zip` (7,767,145 bytes; SHA-256 `933978ce8ec55b80216c2447b22d5c22c388a086612b88ee8382b3f70bd80165`), as published by the upstream release API. The upstream build workflow archives `dist/`. `scripts/verify-hls-runtime.py` verifies the entire downloaded archive before reading only `dist/hls.light.min.js`, with bounded bytes and exclusive private output outside the application tree. CI tests tampered archive refusal, reports the exact derived runtime SHA-256, and runs both browsers using those verified bytes. The digest pins a reviewed upstream release asset identity; it is not an independent security audit or a signed publisher attestation. No runtime is deployed into public/ or fetched by customer browsers.


## Optional member integration

A Pro operator can opt into the staged local MSE player by independently reviewing the pinned runtime and provisioning the exact verified bytes as `storage/hls-runtime/hls.light.min.js` (directory 0700, file 0600, single link). Absence or integrity mismatch leaves the existing native HLS presentation unchanged. The PHP reader verifies the tested 388933-byte file and SHA-256 `482cccb3a224554f64d8c2cf0d335dba4a3819bdb726afbfddfe15de4c277d82` before returning bytes; only authenticated licensed Pro members can fetch the script through the front controller. The member HTML also pins SRI. Only an entitled gallery with a verified runtime gets the narrow MSE CSP and explicit prepare button. No source requests occur until member interaction. No change to server authorization of segments. This is an opt-in integration candidate, not a production deployment certificate; real host/browser acceptance remains outstanding.


## Runtime custody acceptance

CI now exercises the PHP reader with the actual pinned upstream bytes and tests wrong permissions, symlinks, hardlinks, same-length tampering, oversized files, exact restoration and SRI rendering. The real installed Lite HTTP fixture verifies an authenticated member cannot obtain runtime script bytes or use a POST activation action, and that ordinary member pages do not load it. The script endpoint explicitly rechecks the current core license independently of front-controller admission. These tests do not establish real Pro host acceptance; a fully installed Pro browser fixture and deployment checks remain required.


## Actual member gallery browser acceptance

The browser fixture renders the real PHP member layout and authorized synthetic video card, including the exact runtime SRI, production bootstrap and stylesheet. Both browsers check responsive geometry, 44px preparation targets, accessible control/status relationships and keyboard focus. The loopback server refuses any video requests before an explicit preparation boundary. Normal decoding and subsequent segment denial still use synthetic media; the fixture does not represent a deployed Pro host or substitute for real entitlement acceptance.
