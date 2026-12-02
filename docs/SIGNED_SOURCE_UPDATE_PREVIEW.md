# Read-only source update preview (development)

A maintainer can compare a separately authenticated source release ZIP with the **application source root** of an existing self-hosted Adult_Core installation. The result is a diagnostic only: no files are extracted, replaced or deleted, and no database, license, payment, member, session, media or configuration data is modified.

```sh
php scripts/preview-source-update.php \
  /private/releases/adult-core.zip \
  /private/releases/adult-core.manifest.json \
  /private/releases/adult-core.manifest.sig \
  /trusted/keys/approved-source-public.pem \
  /srv/Adult_Core --json
```

The tool first validates the detached SHA-256 signature with a separately trusted public key and authenticates **every** candidate ZIP file. Only then does it compare source paths against the existing application root, refusing any installed directory or file symlink it would otherwise traverse. It reports candidate source files that are unchanged, missing (`would_add`), or different (`would_replace`). Only signed source paths appear in its output; unlisted customer files are not inspected.

**This is not a production updater or complete update plan.** It does not assess deletions, compatibility, required migrations, rollback, backups, real license authorization, downgrade policy, active PHP workers, live hosting or compliance. Never treat a green preview as permission to deploy. All ten production release workstreams remain open.

Regression: `php tests/signed_source_update_preview_tests.php` runs with a real generated unified ZIP, synthetic signing keys and disposable source fixtures. Requires PHP 8.3+, OpenSSL and ext-zip.


### Exact-byte rehearsal mutation boundary

Forward and inverse rehearsal operations now use one private-root-only mutation primitive. It requires the exact signed predecessor digest for replacements and removals, verifies bounded signed source bytes and fsynced exclusive temporary files before publication, uses exclusive links for additions and atomic rename for replacements, and refuses private config, traversal, aliases and installed-like roots. Disposable tests exercise refusal without source mutation, forward/reverse byte equality and cleanup. This is a prerequisite for a future maintenance-owned live rollback executor, not authorization to modify an installed website. Independent path writers, crash durability and live-host permissions still need dedicated verification.


### Restricted static-source rollback execution

An operator can explicitly request `rollback-static-step` using the existing journal CLI arguments plus `--confirm-static-serving-stopped`. The action authenticates the prepared receipt and both signed releases and stages under owned maintenance. It refuses any application/database-contract change, PHP, JavaScript, config, nonstatic source, or added directory; only flat CSS/image assets and VERSION are eligible. Each invocation reverses exactly the last observed signed operation, verifies the resulting prefix, and retains the receipt and maintenance. Restore the full baseline before verified journal cancellation. The external static-serving pause is an operator acknowledgment, not an independently verified fact. This narrow recovery executor does not implement general PHP rollback, database rollback, full crash-durability certification or activation. Disposable installed-root tests cover all three inverse steps and refusal of executable transitions.


### Restricted forward static-source execution

Under the same prepared journal and owned maintenance, `forward-static-step` with `--confirm-static-serving-stopped` applies only the next exact signed static operation. The allowlist is unchanged: flat CSS/image assets and VERSION, no removed paths, executable changes or database contract changes. Additions use exclusive publication, replacements use a verified temporary file and atomic rename, and VERSION remains last. Each step revalidates the signed prefix and preserves the journal and maintenance marker. The operator can reverse an incomplete sequence using the existing rollback steps. Static-serving stop is an operator acknowledgment, not independent host evidence. Tests exercise actual forward and inverse operations on a disposable installed root.

After every signed operation is applied and VERSION is last, `finalize-static-transition --confirm-static-serving-stopped` independently reconstructs the signed plan, verifies the complete candidate runtime, rechecks the unchanged application/database contract, owned maintenance marker and exact prepared receipt, then removes only that receipt. Maintenance and the source-operation lease remain active; the operator must separately run the ordinary maintenance end and lease release commands. Baseline/partial/executable candidates, wrong leases and missing stop acknowledgment refuse finalization. The report keeps database migration/rollback, external serving-stop evidence and production readiness false. This provides a narrow static-only cutover, not a general updater, database migration system or real-host certification.
