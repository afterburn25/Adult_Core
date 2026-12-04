# System requirements

These are the current code and test targets, not a host certification list. Run `php scripts/deployment-preflight.php` on each intended host and retain the report with the exact signed candidate evidence.

## Lite

- PHP 8.3 or newer with PDO MySQL, JSON, OpenSSL, fileinfo, and sessions.
- MySQL 8.0 or MariaDB 10.11 with InnoDB. CI exercises both; the actual hosting plan still requires acceptance.
- Apache-compatible hosting able to set the document root to `public/`, keep `config/`, `storage/`, `src/`, and `install/` outside it, and honor the shipped `public/.htaccess` protections.
- HTTPS at the origin. Forwarded browser headers do not satisfy installer TLS checks.
- A writable private `config/` and `storage/` owned by the site account, without group/world-writable parent directories or symlink redirection.
- GD with JPEG, PNG, and WebP support for creator image intake. Without the complete normalizer capability, uploads remain unavailable rather than passing original bytes through.
- ZIP/Phar support is needed for the applicable signed-package and maintainer workflows. A pre-extracted core install must not depend on Composer, shell access, or root access.
- Optional S3-compatible encrypted offsite transfer requires PHP cURL/OpenSSL, outbound certificate-verified HTTPS and host cron or an equivalent scheduler. It remains on-demand CLI work and requires no persistent Lite process or root access.

## Pro

Pro requires every Lite requirement plus a controlled VPS environment with the verified Adult Core Pro agent, persistent supervised worker processes, FFmpeg, private media storage, and the capabilities declared by each enabled Pro feature. The shipped systemd files are review templates, not a certified deployment. Real Pro acceptance must demonstrate worker identity/confinement, restart/drain behavior, monitoring, resource limits, storage/provider authorization, and load on the exact candidate.

## Browser and operational targets

Current automated development evidence covers Chromium and Firefox paths. Safari, mobile/touch, keyboard-only, screen-reader, real device, and production CDN/proxy behavior remain acceptance work. Email can use host PHP `mail()` or outbound SMTP sockets with OpenSSL and a certificate-valid implicit-TLS/STARTTLS provider; unencrypted remote SMTP is refused. Email delivery, identity/age/consent verification, media scanning, payments, licensing, object storage, and video delivery require separately approved providers and site-specific credentials; none are bundled.

The installer must be physically removed after successful installation. Until top-level `install/` is deleted, public and administrative routes remain locked. Never place the repository root under the public document root.
