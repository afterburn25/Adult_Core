# Preserved beta.7 to beta.11 installed-upgrade acceptance

This acceptance path is deliberately separate from package creation. It downloads the existing unpublished beta.7 and beta.11 draft assets by immutable release and asset IDs, checks every recorded size and SHA-256 digest, verifies both aggregate checksum inventories, and independently verifies both detached signed release sets before any package PHP is executed. It never rebuilds, signs, edits or republishes either release.

The authenticated identities are:

- beta.7 draft release `469574322`, source commit `fa00b32dbb0dc1ac1064d265d97622191f39c1d0`, full ZIP SHA-256 `9aa613f9d632c55c0f128214872089af615d5cd7ed04b9a193dc76e142a09b0f`;
- beta.11 draft release `469747742`, source commit `8a8d4b3e0a231824c90fcc787c160a8a78a65fc2`, runtime-upgrade ZIP SHA-256 `1743af7e3d54126bd98b129e67b4aaa28744e64c1c6f74a73351f5117f07cc65`;
- shared staging public-key SHA-256 `8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db`.

The workflow extracts the already verified beta.7 full package, performs a Lite installation against disposable MySQL with a synthetic product-bound issuer, removes the browser installer, and applies the beta.7 additive schema through the real authenticated `/admin/setup` HTTP route and its CSRF boundary. It records a persistence digest over the installed edition, migration ledger, users, settings and hashes of private installation files.

Before mutation, the current signed transition controls independently verify the beta.7 installed runtime, the beta.7 rollback stage, the beta.11 candidate stage, the unchanged signed database contract and the exact beta.11 upgrade/source-subset relationship. The normal forward operation primitive then consumes bytes extracted from the verified beta.11 upgrade ZIP on this disposable, stopped-server installation. `VERSION` remains the last operation. A fresh interruption inspection must classify the result as the complete signed candidate.

Afterward, loopback HTTP and hosted Chromium verify administrator login/dashboard access, preserved administrator session and credentials, anonymous redirect, moderator denial for dashboard/settings, the beta.11 membership-planning route, database/private-file persistence and the absence of a recreated installer. Uploaded evidence contains only redacted JSON identities/results and a dashboard screenshot; it contains no license key, database credential, app key, private signing key, cookies or package archives.

## Run and limits

The full workflow is manual, owner-gated and main-only because GitHub requires `contents: write` for its ephemeral token to read unpublished draft-release assets. The helper performs GET requests only. Run `.github/workflows/beta11-installed-upgrade-acceptance.yml` from a reviewed commit after that workflow exists on the default branch.

This is hosted Linux, disposable MySQL, loopback HTTP, synthetic licensing and Chromium evidence. It does not prove Apache/cPanel compatibility, a Pro VPS, worker/FFmpeg quiescence, external provider behavior, production power-loss safety, database rollback or a production source cutover. The rollback check proves retained authenticated beta.7 material plus a disposable exact-byte forward/inverse rehearsal only. `rollback_implemented`, `ready_for_activation`, `production_host_verified` and `production_ready` remain false, and both signed matrices retain all ten open commercial gates.
