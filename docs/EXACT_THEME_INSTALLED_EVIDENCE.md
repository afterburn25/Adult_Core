# Exact Professional Theme installed evidence

The `exact_theme_installed_evidence` GitHub Actions job exercises the six exact
Professional Theme source packs as installed packages. It does not replace the
publisher-signing, rights-review, real-hosting, accessibility, security or
release-package acceptance gates.

## What the job proves

For each source pack in `themes/`, the job:

1. computes the exact source manifest and payload-tree identities;
2. exports a signing candidate with `scripts/build-signed-package.php`;
3. signs and assembles that unchanged candidate with one job-local ephemeral
   RSA key;
4. installs the resulting ZIP through the authenticated `/admin/packages`
   multipart HTTP route;
5. verifies the installed signed generation and payload inventory against the
   source pack;
6. activates the installed theme through authenticated HTTP; and
7. captures the public route and authenticated Design Studio presentation in
   hosted Chromium.

The browser matrix covers six themes, ten baseline page states and three
viewports. The nine public/core states are Home, Galleries, Videos, About,
Updates, Membership, Contact, Privacy and Sign In. Design Studio is the tenth
state. Desktop is 1440×1100, tablet is 820×1180 and mobile is 390×844. A second
installed lifecycle matrix publishes a first transparent fixture cutout,
removes it and publishes a byte-distinct replacement for every theme at
desktop and mobile sizes. Together these matrices produce 216 PNG captures.

Public theme captures explicitly prove the installed environment artwork works
without a creator cutout. The Sign In capture is core-owned and contains no
theme package artwork. Design Studio captures use only the package's
preview-only non-explicit demo cutouts and verify the background/creator layer
separation. The lifecycle captures use real private Design Studio uploads,
optimistic draft saves and immutable snapshot publication. They prove the
installed public background remains intact with the first creator, after safe
removal and with a replacement. Each assigned capture records the exact fixture
asset SHA-256; removal records no creator digest. Anonymous HTTP checks also
prove both fresh uploads are 404 before assignment and that the previously
published asset returns to 404 after removal and replacement. Every lifecycle
save derives the retained hero-background source, responsive geometry, layer
and effects from that exact installed signed blueprint. The Studio reload must
return those exact canonical fields and Chromium must observe the corresponding
source and computed desktop/mobile geometry in every lifecycle state.

## Artifact contract

The uploaded artifact is named
`adult-core-exact-theme-installed-evidence-<commit>` and contains:

- `adult-core-exact-theme-installed-evidence.json`;
- exactly 216 deterministic PNG files referenced by that JSON manifest.

Each manifest theme record binds the theme ID, display name, source version,
publisher, source-manifest SHA-256, source payload-tree SHA-256, signing
candidate receipt SHA-256, assembled manifest SHA-256, ephemeral signature
SHA-256, installed generation ID, exact ZIP SHA-256 and ZIP byte size. Each
capture binds the theme generation, route, page state, viewport, creator-cutout
state, assigned creator-asset SHA-256 when applicable, screenshot path,
screenshot SHA-256 and byte size.

The schema, ordering and identity derivation are deterministic for one captured
run. The manifest is not expected to be byte-identical across runs: every job
creates a fresh randomized test signature, and browser PNG encoders may vary
across hosted Chromium builds. The source and installed byte bindings make
those per-run differences explicit rather than treating them as publisher
reproducibility.

The evidence validator refuses unlisted screenshots and refuses `.zip`,
`.pem`, `.key` or `.sig` files in the artifact directory. The assembled ZIP,
private key and detached signature remain inside a private temporary directory
and are destroyed after the run.

## Authority limits

The CI signature proves only that the package verifier and installed
application consumed one internally consistent, unchanged candidate. The key
is generated for that job, its public key is trusted only by the disposable
fixture and no private key is uploaded. This is not an Adult Core publisher
signature and does not authorize customer distribution.

The source packs retain `publisher_review_required` and
`commercial_approval=false`. The evidence manifest records production signing,
rights approval, real cPanel/VPS hosting and commercial completion as false and
records zero closed commercial gates.

The generated ellipse fixtures are non-explicit transport/alpha test data, not
the rights-cleared adult-lingerie creator cutouts required for product visual
approval. Owner comparison against the approved references and that artwork
dependency remain external acceptance requirements.

## Local contract checks

The manifest topology and artifact-exclusion rules do not require MySQL or a
browser:

```bash
python3 tests/exact_theme_evidence_tests.py
python3 -m py_compile tests/exact_theme_install_acceptance.py tests/exact_theme_evidence_tests.py
node --check tests/exact_theme_install_browser.mjs
```

The full installed run is intentionally destructive to its selected database
and therefore requires the existing exact disposable-database confirmation:

```bash
export AC_TEST_DB_CONFIRM=YES_THIS_IS_A_DISPOSABLE_DATABASE
export AC_TEST_DB_HOST=127.0.0.1
export AC_TEST_DB_NAME=adultcore_ci
export AC_TEST_DB_USER=adultcore
export AC_TEST_DB_PASSWORD=adultcorepass
export CHROMIUM_BIN=/path/to/chromium
export AC_THEME_EVIDENCE_DIR=/absolute/artifact/directory
python3 tests/exact_theme_install_acceptance.py
```

The disposable PHP server raises only its HTTP transport limits so the exact
multi-megabyte source packs can traverse the upload route. Package verification
keeps its ordinary archive, manifest, inventory, decoded-image and signature
limits.
