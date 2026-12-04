# Adult Core 1.0.0-beta.3 staging installation

Use only on an owner-controlled staging host with a disposable or independently backed-up database. This beta is not authorized for a production adult membership site.

## Authenticate the download

1. Obtain the full ZIP, checksum, signed manifests, release-set files and staging public key through the private owner channel.
2. Compare the public-key fingerprint with the separately recorded workflow evidence.
3. Verify the complete signed release set from a trusted maintainer checkout.
4. Reject any filename, checksum, signature, source commit, version, inventory, gate matrix or fingerprint mismatch.

## Fresh browser installation

1. Extract `adult-core-1.0.0-beta.3.zip` above the public directory and point the web document root exclusively at `public/`.
2. Confirm `config/`, `src/`, `storage/`, `install/`, `tests/`, `scripts/` and release material are not web-addressable.
3. Use HTTPS and a new staging MySQL 8 or MariaDB 10.11 database.
4. Open the browser installer and provide an owner-authorized Adult Core staging key. The verified key alone selects Lite/Pro and term.
5. Complete database/administrator setup and verify signed installed identity; physically delete top-level `install/` before any normal route can open.
6. Apply additive setup migrations and exercise Site Health, authentication, backup/empty-target restore and the feature routes applicable to the licensed edition.
7. Open the private visual builder, confirm all four starter cards are present, load each on a disposable draft, verify cancel/undo/private-save behavior and confirm no active theme or public page changes until separately selected/saved/published.

Record the exact artifact/commit, host/runtime/database, license contract, persistence result, browser widths, keyboard/contrast observations and every unexpected result. Never place raw keys, credentials, member data or private media in logs or issues.

Do not enable live payments, customer messages, production callbacks or public adult content.
