# Hosting requirements for Lite and Pro

## Lite / shared hosting

1. Put the application **above** the domain's public document root (example `~/Adult_Core/`) and set the domain root to `~/Adult_Core/public/`. Hosting that cannot safely configure this is **not supported**.
2. Use PHP 8.3+ with `pdo_mysql`, `json`, `openssl`, `fileinfo`, `session`. PHP GD with PNG/WebP decode support is additionally required before installing a signed theme package that contains blueprint artwork; hosts without it fail that package closed while legacy CSS-only themes remain usable. The installer must be able to create private files in `storage/` and `config/`.
3. Set up an HTTPS certificate; installer credential submissions and administrator routes require HTTPS. **The only installer HTTP exception** is the loopback-bound PHP built-in development server (`php -S 127.0.0.1:PORT`) addressed with literal `localhost`/`127.0.0.1` Host. A public hostname proxied to `127.0.0.1` does **not** qualify. The **installer, administrator and member credential routes, private member media delivery and signed verification webhook** all enforce this same strict transport policy. The application ignores client-supplied `X-Forwarded-Proto`, `Forwarded`, and arbitrary `HTTPS` request headers as proof of TLS; a trusted TLS-terminating proxy must explicitly set the PHP `HTTPS=on` server variable via its web-server configuration before credential submission is allowed. Validate the end-user connection is really HTTPS, including at the proxy edge. Configure and test private PHP session storage under `storage/sessions/` with a writable owner-only directory.
4. Create a fresh empty MySQL/MariaDB database and a DB user with CREATE/INSERT/SELECT privileges plus other schema permissions as needed, using cPanel's MySQL interface.
5. Visit `/install/`, inspect Lite/Pro selection, enter DB+admin settings, and finish. On success the site shows a cleanup-required page.
6. **Manually delete the entire top-level `install/` directory** using the hosting File Manager/SSH. No web-accessible removal action is provided.
7. After cleanup, the M3 administrator sign-in form lives at `/admin/login`; the read-only dashboard is at `/admin`. The public website `/` is still an HTTP 503 placeholder. **Do not use this development version for a public adult website**. Real MySQL/cPanel HTTPS acceptance tests are still pending.

## Pro / VPS

Pro requires all Lite features **plus** a verified local Pro agent/persistent process. `scripts/pro-agent-demo.py` is demonstration-only and does not provide production video/transcoding/streaming services. A real production Pro service and secure provisioning are M7.

## Troubleshooting

- **Installer says PDO MySQL missing:** enable `pdo_mysql` for your PHP version with your hosting provider.
- **Document root check fails:** ensure your virtual host points to the literal `public/` directory rather than the repo root or another symlinked directory.
- **Existing Adult Core tables:** installer never overwrites prior data. Recover manually with a fresh empty DB or a trusted backup.
- **Unsafe installation mutex:** the private `storage/.installation.lock` must be an ordinary locally owned file, not a symlink or hard link into another file. The installer checks its file identity before and after taking its lock and refuses a redirected mutex *before* making a licensing request. Investigate any unexpected lock alias instead of removing an active lock blindly; do not run competing installations.
- **Site locked after installation:** this is by design. Delete the entire top-level `install/` folder, not only the installer index file.
- **Installed-site credential permission audit:** run `php scripts/deployment-preflight.php --document-root=/absolute/path/Adult_Core/public --expected-edition=lite --phase=installed --json=1` (substitute `pro` only for a verified Pro installation). The `private_installation_file_permissions` check requires regular, readable **0600 owner-only** `config/database.php`, `config/app-key.php`, `config/license.php`, `storage/license-cache.json`, and `storage/install-state.json`. Missing files, world/group-readable files and symlinks block local preflight. The audit only displays relative filenames, never keys or database credentials. Passing local checks does not certify your actual cPanel/VPS file isolation, HTTPS or backups.
- **Invalid installation state:** restore trustworthy matching marker/app key/database config; don't hand-create an unsigned marker.
- **Private secret publication:** the final atomic writer independently rejects symlinked or world-writable destination directories, verifies its temporary file inode and owner-only permissions before publishing, and refuses a directory that changes while the secret is being written. Do not use 0777 on `config/` or `storage/` to workaround permissions. Use proper site-account ownership and a nonpublic document root.
- **Shared hosting PHP cron, payments and media:** upcoming milestones. Verify the host allows the planned adult content before deployment.

## M4 package-upload hosting support

The Lite edition does not require the optional `ext-zip` module; the M4 ZIP importer uses `PharData`, so `ext-phar`/ZIP archive support must be available **only to use package uploads**. The admin file-upload limit is 8 MiB and is also constrained by the host's `upload_max_filesize` and `post_max_size`. Install trusted publisher **public** PEM keys in private `config/trusted-publishers/` using cPanel File Manager (or an approved secure method), never in `public/`. Never install the signing private key on a site host. FTP/cPanel setups must preserve the `public/` document-root isolation and mandatory deletion of `install/`. Real Apache/cPanel authenticated upload tests remain pending.
