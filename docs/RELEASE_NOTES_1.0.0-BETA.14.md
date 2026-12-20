# Adult Core 1.0.0-beta.14 private staging notes

This proposed candidate combines the licensing and installer qualification changes with the Design Studio stack through PR #399. Build it only from the independently reviewed exact main commit. The private staging workflow reserves one beta.14 identity, derives the runtime upgrade from the matching universal install package, signs the release evidence, and verifies the draft assets byte for byte. Preserve the earlier beta.13 package and its evidence.

## What to exercise

- Use a staging grant from Cajun Web Pro to exercise installer eligibility, exact hostname and product matching, and compatible Lite and Pro capabilities. Use the six catalog products across the one-time, monthly, and annual terms.
- Check Lite on actual shared cPanel and Pro on an actual VPS. Verify the web document root, HTTPS routing, private configuration permissions, and supervised Pro agent startup. The staging-host audit and local deployment preflight cover different parts of this check.
- On a disposable clone of the preserved beta.13 installation, rehearse the authenticated runtime upgrade, migrations through m47, encrypted backup and restore, and recovery before opening access to staging.
- Exercise the six Professional Themes, authenticated member and administrator journeys, protected media, and Studio publication and rollback. Keep visual rights, accessibility, security and production hosting evidence with the exact candidate.

## Package pair

- `adult-core-1.0.0-beta.14.zip` is the universal Lite and Pro install package.
- `adult-core-1.0.0-beta.14-upgrade.zip` is the corresponding runtime-only upgrade package.

Use the [staging installation guide](STAGING_INSTALL_1.0.0-BETA.14.md) and [beta.13 upgrade guide](STAGING_UPGRADE_1.0.0-BETA.14.md). All ten commercial gates remain open. The proposed private staging build grants no authorization for live payments, production deployment, or public release.
