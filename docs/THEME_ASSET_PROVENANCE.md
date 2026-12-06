# Theme asset provenance

Adult Core theme packages may opt into `adult-core-theme-asset-provenance-v1` by declaring the fixed payload file `assets/provenance.json`. The declaration and record are authenticated by the normal publisher signature and exact package file inventory.

The record binds every packaged PNG, JPEG and WebP image exactly once to:

- its package-relative path and SHA-256 digest;
- its source artifact identifier and source SHA-256 digest;
- a repository-baseline, deterministic repository-composite or OpenAI image-generation source type;
- generation date, built-in generation mode and retained prompt when generated;
- an allowlisted conversion recipe;
- people-free, creator-cutout and demo flags; and
- one package-wide rights-review state.

Admission and every installed-generation verification recompute the packaged byte digest. Missing, duplicate, unknown, tampered or uncovered image entries fail closed. Creator-cutout records must remain demo-only and separate from people-free environment/overlay art. Every decoded blueprint reference is also reconciled with these flags: a path cannot be reclassified across slots, and preview-only creator imagery cannot be aliased into a public-default background or overlay.

## Approval boundary

Provenance authenticates what the publisher stated; it is not an independent legal opinion or license grant. `publisher_review_required` requires `commercial_approval=false` for the package and every asset. The six bundled publisher-source themes deliberately use that state until the publisher completes rights review outside the repository.

Changing the state to `publisher_approved` requires all of the following outside this implementation:

1. verify the source and permitted commercial use of every exact source artifact;
2. verify any required model, property, trademark and synthetic-media disclosures;
3. approve the exact transformed bytes and recorded prompts;
4. regenerate the provenance file and package manifest;
5. sign with an authorized key held outside the repository; and
6. complete independent package, installed-browser and real-host acceptance.

The provenance state does not activate, publish or make a theme commercially complete. It does not authorize a production release, live adult content, payments or a commercial-gate closure.

## Bundled source-pack topology

Each version 1.6.0 source pack contains separate exact-byte assets for:

- hero environment;
- general section environment;
- gallery-preview environment;
- membership environment;
- transparent theme decoration;
- transparent lighting/glow overlay; and
- transparent demo creator cutout;
- desktop, tablet and mobile private demo preview composites; and
- a people-free backgrounds-only preview.

The new opaque environments use `ffmpeg-libwebp-q84`. Transparent decorations and lighting use `ffmpeg-libwebp-q82-alpha`. The original generated PNGs remain outside the repository as source artifacts; only the bounded WebP derivatives are included in the publisher source packs. This keeps each complete payload under the 8 MiB signed-package upload limit while preserving independent responsive layers.

Preview records use `repository_composite` plus `ffmpeg-theme-preview-v1`. Their `source_sha256` binds the documented v1 recipe identity, dimensions, layout parameters and exact retained input hashes; the output SHA-256 separately binds the delivered bytes. Creator-bearing variants must be `demo=true`, `people_free=false`, and remain reachable only through manager-authenticated no-store routes. `backgrounds-only.webp` must be `demo=false` and `people_free=true`. None of these records changes the package-wide approval state.
