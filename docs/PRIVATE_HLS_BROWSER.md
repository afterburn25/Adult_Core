# Experimental cross-browser private HLS loader

The production member gallery retains its native HLS player and existing CSP. `public/assets/private-hls-loader.js` is an experimental, standalone HLS.js-compatible loader, not included in production HTML. It restricts every fetch to the exact existing authenticated video route and asset ID, prohibits query strings, URL normalization, redirects and ranges, uses same-origin credentials and no-store, bounds playlists to 16 KiB and segments to 8 MiB, and times out or aborts failed reads. Browser client checks complement, never replace, server authorization of every request. Node regression tests cover allowed and denied URLs, redirect refusal, size bounds and HTTP denial.

Before enabling in member HTML, pin and independently review an exact locally hosted HLS.js distribution (no CDN scripts), exercise the real loader API with synthetic HLS in Chromium and Firefox, validate media source CSP narrowly on the member gallery, and confirm revocation during playback. No third-party runtime has been bundled or approved by this change. Native HLS behavior and current production routes are unchanged.


## Synthetic browser acceptance

The rendered-site CI now installs the exact HLS.js 1.7.4 package in a disposable directory with install scripts disabled, generates eight seconds of synthetic H.264 test patterns with FFmpeg, and hosts a loopback fixture requiring an HttpOnly same-origin cookie on every playlist and segment. Chromium must decode frames and advance playback through the actual restricted loader. The fixture uses a narrow test-only CSP and checks that media requests remain on the one asset path without byte ranges. No npm dependency is included in the installed product. This does not yet verify Firefox, real member entitlement revocation or production CSP integration.
