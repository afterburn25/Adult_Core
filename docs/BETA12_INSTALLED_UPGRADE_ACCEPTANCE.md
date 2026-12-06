# Preserved beta.11 to beta.12 installed-upgrade acceptance

This acceptance path is deliberately separate from package creation. It downloads the existing unpublished beta.11 and beta.12 draft assets by immutable release and asset IDs, checks every recorded size and SHA-256 digest, verifies both aggregate checksum inventories, and independently verifies both detached signed release sets before any package PHP is executed. It never rebuilds, signs, edits or republishes either release.

The authenticated identities are:

- beta.11 draft release `469747742`, source commit `8a8d4b3e0a231824c90fcc787c160a8a78a65fc2`, full ZIP SHA-256 `8d3197068e189cafca12ba45fb5af81f8ab2308a12a64b434d35191707b8d5a7`;
- beta.12 draft release `470975868`, source commit `53bd8e247f6dbb6efc241de3f95fd4a580b1fe0b`, runtime-upgrade ZIP SHA-256 `c78d081ca1e4858cde842442852927a8fa8129579e574b42bea311e11ca17b70`;
- shared staging public-key SHA-256 `8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db`.

The workflow extracts the already verified beta.11 full package, performs a Lite installation against disposable MySQL with a synthetic product-bound issuer, removes the browser installer, and applies the beta.11 additive schema through the real authenticated `/admin/setup` HTTP route and its CSRF boundary. It records a persistence digest over the installed edition, migration ledger, users, settings and hashes of private installation files.

Before mutation, the current signed transition controls independently verify the beta.11 installed runtime, the beta.11 rollback stage, the beta.12 candidate stage, the unchanged signed database contract and the exact beta.12 upgrade/source-subset relationship. The normal forward operation primitive then consumes bytes extracted from the verified beta.12 upgrade ZIP on this disposable, stopped-server installation. `VERSION` remains the last operation. A fresh interruption inspection must classify the result as the complete signed candidate.

After the exact source cutover proves the installed database and private configuration unchanged, the preserved administrator session applies the beta.12 additive schema through the real CSRF-protected `/admin/setup` route. The disposable fixture then creates one CI-only RSA key in memory, writes only its public half into the disposable installation, signs the exact Midnight Temptation source-pack bytes shipped inside beta.12, and installs that synthetic package through the real `PackageStore`. The private key is never serialized and the temporary package stays outside the evidence directory. Loopback HTTP then verifies the Midnight Temptation replaceable creator-image workspace, preserved administrator and moderator identities, private configuration, anonymous redirect, moderator denial for dashboard/settings and the absence of a recreated installer. Hosted Chromium verifies the upgraded administrator login and dashboard. Uploaded evidence contains only redacted JSON identities/results and a dashboard screenshot; it contains no license key, database credential, app key, private signing key, cookies or package archives.

If a PHP fixture action fails, the Python harness reports only the first bounded PHP fatal/parse headline, strips the source path and redacts secret-like assignments. It never echoes the invoked arguments, environment, captured standard output or a full exception trace.

## Run and limits

The full workflow is manual, owner-gated and main-only because GitHub requires `contents: write` for its ephemeral token to read unpublished draft-release assets. The helper performs GET requests only. Run `.github/workflows/beta12-installed-upgrade-acceptance.yml` from a reviewed commit after that workflow exists on the default branch.

This is hosted Linux, disposable MySQL, loopback HTTP, synthetic licensing, an ephemeral test theme publisher and Chromium evidence. The ephemeral signature grants no production publisher identity, artwork approval or commercial authorization. It does not prove Apache/cPanel compatibility, a Pro VPS, worker/FFmpeg quiescence, external provider behavior, production power-loss safety, database rollback or a production source cutover. The rollback check proves retained authenticated beta.11 material plus a disposable exact-byte forward/inverse rehearsal only. `rollback_implemented`, `ready_for_activation`, `production_host_verified` and `production_ready` remain false, and both signed matrices retain all ten open commercial gates.
