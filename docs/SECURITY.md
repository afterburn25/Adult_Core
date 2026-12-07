## Authenticated live page editor boundary — 2026-12-07

`edit=1` is a UI selector, never an authorization token. The front controller routes it through `AdminController::handleLiveEditor()`, which requires secure transport, private session storage, a current authorized database account, matching staff-session revocation epoch, required MFA state and `site.settings.manage`. Only then can the public page controller load a private visual-layout or theme customization draft. The response is private/no-store/noindex and private image bytes remain on `/admin/design/asset/<id>`.

The ordinary public path does not start an administrator session and reads only explicit immutable publication snapshots. Live-editor save/publish forms POST to the existing administrator controller with CSRF and optimistic revision checks. Browser-supplied selection coordinates are never persisted as authority; the saved canonical JSON is decoded by `VisualLayout`, and publication independently rechecks every referenced asset's public-safe state. Unpublished pages have no public live-editor route. The editor does not grant theme packages, catalog records, teaser records, membership data or page copy a new mutation path.

---

## Contextual Public Teaser inspector boundary — 2026-12-05

The authenticated Studio may display the existing Public Teaser form fragment only for the closed Galleries, Videos and Updates sections. Rendering adds no authority: POST remains on `/admin/public-teasers` with manager authorization, CSRF, optimistic revisions, fixed vocabulary, approved exact-byte image binding and typed publication/removal. The contextual return accepts only one enum and strict stable theme ID, then constructs a same-origin route from the validated section; no URL or referrer is trusted. Private drafts cannot enter public/canvas rendering, which reads only the explicit snapshot. Admin routes remain unframed and package CSS, artwork, blueprints and m40 cannot control the inspector. Real-host and independent-security acceptance remain open.

---

## Public Professional Theme rendering boundary — 2026-12-05

The public theme scene is server-owned markup over a freshly verified selected blueprint and, optionally, an immutable published customization snapshot. Package assets must resolve through the exact signed role's non-demo public logical catalog. Local cutouts use `/theme-public-asset/<role>/<id>` and are served only while the active theme, exact published role assignment and current `public_ok` row all agree; the existing filename/MIME/size/metadata checks still apply. Dynamic CSS contains only normalized bounded numbers, while visual effect enums map to fixed core presets. Sign-in and authenticated member shells never consume this renderer or publisher CSS.

---

## Signed theme blueprint boundary — 2026-12-04

An opted-in theme blueprint is authenticated by the existing publisher signature and exact file hashes, then revalidated from installed bytes whenever package eligibility is checked. Referenced images additionally require matching file extension, `fileinfo` MIME, decoded MIME, bounded dimensions and a successful GD decode; cutout PNG/WebP images must contain at least one decoded pixel with nonzero transparency. Backgrounds accept PNG/JPEG/WebP. Runtime holds the exact freshly hashed bytes in memory and maps only fixed logical slot keys, so a request never supplies or opens a filesystem path. Public delivery is GET/HEAD with bounded revalidation caching, exact type/length and `nosniff`; administrator preview reuses package-manager authorization and is no-store. Existing CSS-only and explicit empty-contract packages resolve no image keys.

The six repository blueprints are restricted asset-empty scaffolds, not functional themes or publication authority. This boundary does not implement asset MIME/alpha inspection, public serving, upload normalization, draft/version persistence, authorization, rendering or installed-host acceptance; those remain separate fail-closed milestones.

---

## MFA-bound privileged password recovery boundary — 2026-12-03

`/admin/recover` issues a short-lived hashed token only for active privileged accounts with a pre-existing MFA row and always returns a neutral response. The emailed link is insufficient: reset requires a current TOTP or one unused recovery code. Under row locks, factor consumption, password-hash replacement, recovery-token removal, private audit and `staff_session_epoch` revocation commit together or roll back together. The flow cannot change role/status or disable MFA. Real provider delivery, no-factor offline owner recovery, real-host accessibility/browser review and independent security acceptance remain open.

---

## Provider-scoped purchased MP4 security boundary — 2026-12-01

The registered `/downloads/{asset}/video.mp4` route is default-off. `PurchaseDeliveryPolicy` accepts only a regular owner-private activation file under a non-writable configuration directory, with canonical fields, a bounded provider identifier, approval-record digest and strict UTC timestamp; all read, identity, permission or format uncertainty returns no provider. The selected provider is server-owned and constrains the paid-purchase predicate. The controller permits only canonical numeric asset paths and one explicit bounded GET byte range; HEAD, absent/suffix/multiple/conditional/out-of-object requests expose no bytes, digest, size or disposition. Each range holds the Pro execution guard and rechecks signed license, member session generation, email/age/performer consent, publication/moderation/report state, provider-scoped paid status and exact authenticated binding before and after the verified read.

The local browser assembler allows only same-origin fixed paths, caps the complete object at 64 MiB, verifies consistent total/digest across ranges and hashes the completed blob before enabling a separate explicit save action. It persists no token, provider URL, partial bytes or object URL beyond the bounded control lifecycle. A local activation record can neither authenticate processor evidence nor substitute for adapter, host, browser/load or independent security acceptance; all commercial gates remain open.

---

## Incident-response trust boundary — 2026-12-01

The shipped runbook requires complete hosting-edge isolation for suspected disclosure or source compromise; Adult Core's local source-maintenance marker blocks cooperating dynamic PHP but not static files, copied private trees, object-store URLs, remote nodes or independent services. Pro containment requires both supervisor shutdown and the bounded local worker drain, and neither certifies database/remote-worker quiescence. Preserve unexplained markers and original evidence, use protected copies, rebuild on a clean host, rotate affected credentials from a trusted environment and reconcile consent/moderation/payment/license state before separate reopen decisions. `docs/INCIDENT_RESPONSE.md` contains no site contacts or secrets and is not proof of an exercised response. Real Lite/Pro drills and independent security/privacy/compliance review remain open.

---

## Authenticated Pro guest probe boundary — 2026-12-01

The guest probe is CLI-only, requires a READY site and current signed Pro license, reads a distinct 64-hex protocol key from standard input and holds the normal source-request lifetime guard. Two fresh MAC-authenticated fixed modules with different expected results prevent a single hard-coded response from qualifying. The report contains no key, response, module or path data and catches transport/runtime failure as an unavailable result. A successful result proves only authenticated protocol reachability. It does not attest the socket owner, worker UID, filesystem/network isolation, runtime provenance, customer-package safety or production capability; all those claims remain false pending independent VPS review.

---

## Six-SKU annual licensing security boundary — 2026-12-01

Annual support adds two exact product identities; it does not add payment handling to Adult_Core. Exhaustive install-time resolution must receive conclusive answers for all six products and reject ambiguity, transient competitors, wrong domain, expired paid-through state and cross-edition replacement. Existing signed key/SKU/domain receipts remain unchanged. An annual key receives the same hourly validation, explicit-denial behavior and bounded outage grace as monthly and one-time keys. Replacing an installed key cannot cancel the old subscription, and simulator/staging-report success is not gateway, merchant or production evidence. Real monthly/annual failure, cancellation, restoration and plan-switch acceptance remain Gate 1 blockers.
---

## Creator takedown notice and appeal boundary — 2026-12-01

m33 atomically binds one creator-visible notice to each resolved takedown and permits one appeal only from the confirmed, active local creator who owns the case. Member and moderation actions recheck authorization under locks, use CSRF-protected private no-store pages, bound text to 10–1000 bytes and escape rendering. Moderators cannot grant renewed review; owner/admin may do so only for retained `quarantined / pending` content. The outcome never changes delivery or evidence state, rejected content stays closed, and later restoration retains every independent safety check. Existing private resolution notes are not copied into backfilled notices. This is internal control evidence, not approved jurisdictional/legal or host acceptance.

## Creator gallery presentation boundary — 2026-12-01

m32 presentation writes require an active owner/admin, CSRF-protected moderation route, submitted creator plan, no active/retained takedown, eligible private/quarantined state and an exact locked 1–40 media set. Positions, cover and UTF-8 descriptions are bounded and unique; revisions are append-only and audited. Publication/restoration and member reads fail closed on mismatch, and renderer output escapes descriptions. The presentation decision cannot approve media/content or bypass entitlement and per-byte authorization. This is local implementation evidence, not provider/legal/host security acceptance.

---

## Creator video scan/review boundary — 2026-12-01

The m29 callback is absent/disabled by default, accepts only verified HTTPS and an 8 KiB HMAC assertion window, hashes rather than stores provider references, and rejects stale/conflicting events. Receipt admission and owner approval each reauthenticate the site-HMAC manifest, normalized/thumbnail hashes and every HLS inventory object. Only owner/admin `content.publish` permission can record terminal approval, and current Pro/private/submitted state is rechecked under database locks. This is local protocol evidence, not approval of a real scanner contract, codec sandboxing, legal content review, delivery registration or production VPS security.

---

## Creator video processing-result boundary — 2026-12-01

The local m28 processor holds the signed Pro lifetime guard plus a private per-job nonblocking lock, uses fixed FFmpeg argument vectors, generates fresh random output keys and rechecks exact raw and derived bytes before retaining a site-HMAC manifest. Every HLS object is authenticated against the signed bundle inventory. Stale recovery is CLI-only, owner/admin-authorized, requires the same idle job lock and a claim older than 30 minutes. Interrupted outputs remain owner-only and unregistered. This is cooperative local-host containment, not an OS sandbox, malware verdict, approved worker service, remote-node drain or production VPS certification; no result is deliverable or published.

---

## Creator video claim-token boundary — 2026-12-01

Only active owner/admin actors may queue, and both queue and claim revalidate the exact private MP4 plus current database ownership and authorization state. Claims are console-only and return a random 256-bit token once; only its SHA-256 is retained, comparisons are constant-time, and retries stop after three claims. There is no success or publication transition, so a leaked/forged worker result cannot manufacture approved media through m27. This is not process sandboxing or production worker security acceptance.

---

## Raw creator video custody boundary — 2026-12-01

Pro MP4 intake requires `is_uploaded_file`, strict size/MIME/`ftyp` checks, an exclusive owner-only destination, streaming SHA-256, stable source/destination identity checks and a retained database record. Raw input keys and paths are never rendered and there is no HTTP route for their bytes. The input is not `ac_media`; review authorization is not publication. This reduces accidental exposure but does not sandbox codecs, scan video, certify FFmpeg, validate every container structure, establish retention law, or replace real VPS/security acceptance.

---

## Quarantined publication restoration boundary — 2026-12-01

No external callback or report resolution can restore delivery. Only active owner/admin actors may renew human approval for current exact-byte clean images and complete performer assertions, then request a separate atomic restoration of previously published member/paid content. The transaction rejects private/rejected records, changed title/visibility, open reports, open or retained creator takedowns, unsubmitted creator plans, inactive tiers, stale/tampered scans and incomplete evidence. Moderation previews remain authenticated, private and no-store. This is defense-in-depth state control, not provider, legal or production security certification.

---

## Read-only licensing staging diagnostic (0.8.10)

No customer license key appears on a command line, HTTP page, program output or CI fixture. Operator-supplied files must be private and outside the checkout. The audit permits only HTTPS Cajun Web Pro API endpoints; redirect/foreign hosts are refused, production host requires explicit secondary opt-in, and only three product/domain validation requests are made. This is a diagnostic, not proof of subscription renewal or financial settlement. Do not run on live customer accounts without owner authorization.

## 0.8.9 backup vault and scheduled-job controls

Cryptographically verified archives remain sensitive, encrypted containers. A read-only inspector checks authenticated record order, row encoding, media hashes and the signed installation state without printing recovered secrets. Vault shipping uses private staging, postcopy validation and byte identity; only older verified, expected-name archives can be pruned after a new copy is durable. A site maintenance marker causes 503 on public/admin routes and survives hard crashes, but is **not** a database/filesystem transaction or guarantee that earlier requests and Pro workers have stopped. Production use requires independently arranged write quiescence, offsite replication, key escrow, alerting and recovery drills; do not keep keys under `public/`, in Git or in crontab. See `docs/BACKUP_OPERATIONS.md`.

---

## Encrypted recovery hardening — 0.8.8-backup-dev

CLI-only `.acfull` backup uses an **independent offline AES-256-GCM key**, authenticated sequenced streaming records, mandatory final record, file hashes, and strict source/destination path policy. Encrypted archives include sensitive user data, license keys and MFA secrets; store offline under controlled retention and never expose via `public/`. Restore is deliberately destructive only to a fresh, empty dedicated DB/target; MySQL DDL cannot be rolled back, so a pending marker blocks every HTTP route after an interrupted import. Preserve the marker until the failed target is wiped and rebuilt; never delete it to bypass the safety gate. See `docs/PORTABLE_BACKUP_RECOVERY.md`.


---

## 0.8.6.6 administrator license health check

Only an existing authenticated administrator with `site.settings.manage` may submit the CSRF-protected `/admin/license` recheck or replacement form. Both use an IP-based limiter; no license key is echoed or logged. Manual forced revalidation bypasses the one-hour client cache, but keeps the domain check, per-installation nonblocking refresh lock, HMAC-signed receipt, direct issuer denial, and bounded signed last-positive outage grace. Inconclusive vendor 429/5xx/TLS failures never become explicit `denied`. No external payment account or key is created by a check. Live issuer/catalog acceptance and independent security review remain open.

## Edition transition safety — 0.8.6.5-upgrade-dev

`/admin/upgrade` is HTTPS-only, owner/admin settings permission required, CSRF-protected and rate-limited. Reenter the **current** administrator password and acknowledge an independently verified off-site backup. A Pro key must validate with Cajun Web Pro for the same canonical hostname and exact Pro SKU, and the host must pass the independently verified Pro-agent check. No request value can set the edition directly. Backup files for private license/marker metadata are stored above the web root with restricted permissions and authenticated hashes; none contain member database dumps or media. The `storage/.edition-upgrade-pending` sentinel makes `InstallationGate` deny every HTTP request after an interrupted transition; CLI rollback validates backup integrity and restores Lite. Never delete the sentinel manually; restore a trusted full backup if recovery fails. No encryption at rest guarantee is implied by a private file. Production host certification, realistic backup/restore exercise, concurrent-request shutdown and independent security review remain outstanding.

## Security decisions — edition-bound monthly licensing (2026-11-20)

Version `0.8.6.4-license-dev`: **one installable software**, key-selects Lite/Pro and either one-time or monthly term via Cajun Web Pro's four separate product SKUs. Pro eligibility is independently enforced from verified host capabilities; cross-edition license replacement is blocked until safe migration is implemented. Paid static add-ons may declare signed `license_sku` and require a distinct vendor key before enabling; runtime eligibility rechecks signed entitlement caches. Lite admin displays disabled Pro-only features with **Pro Version Only** and an upgrade link to https://cajunwebpro.com (placeholder). No customer payment or live license issuance was performed. The earlier single SKU is retired for new installs; existing installations require a matching replacement key. Operator must register catalog offerings and test actual monthly billing externally. Details: `docs/CAJUN_WEB_PRO_LICENSING.md`. Release 1.0 still blocked by production compliance, payment, streaming and security gates.

## Licensing trust boundary (0.8.6.3-license-dev)

Cajun Web Pro's HTTPS licensing API is the only authorization authority. Its 200/boolean verdict is distinct from temporary 429, input and 5xx/network failures; fresh installs always require a positive verdict. A signed cache binds the product SKU, key fingerprint and domain to the private application secret. HTTP runtime blocks when unlicensed, explicitly revoked, wrong-domain or beyond 72 hours since the last authoritative success; no background worker may rely solely on a UI label. The administrator recovery route is reachable while the frontend is locked but remains protected by revalidated role, HTTPS, CSRF and rate limiting; it cannot generate keys. The private license credential is never rendered and belongs above the web root. This is licensing enforcement, **not** a verification, content-safety, billing or production-certification control. See `docs/CAJUN_WEB_PRO_LICENSING.md`.

## 0.8.6.2 design cutout safety

New `CutoutPlacement::validate()` rejects arrays, negatives, decimals, noncanonical numeric strings, values outside 0–100 X/Y and 20–100 image width, and CSS code; coordinates are emitted into the public stylesheet as integers with `%` only. Data writes remain behind admin role and CSRF checks. The additive migration is explicitly applied through `/admin/setup`, and the editor refuses to run on old schema rather than silently discarding coordinates. Public decorative image serving remains restricted to a current selected asset with `public_ok=1` and a published homepage; drag preview cannot approve an upload or publish a draft. The visual editor does not make adult media or unverified performer content safe for publication.

The document-wide Page layers navigator and contextual inspector operate only on the existing bounded visual-layout JSON. They add no HTML, CSS, JavaScript or template execution input and do not create a publication endpoint. Selection is transient browser state; visibility and structural operations enter the same private undoable draft, server validation, revision check and explicit publication boundary as the full editor. Responsive visibility is presentation-only, not access control.

## 0.8.6-design-dev: public site illustration vs protected adult media

Visual Design Studio accepts only small verified PNG/WebP/JPEG uploads under an admin-authenticated POST form. Assets use private randomized filenames outside `public/`, 0700 storage and 0600 files. A public decorative asset must be explicitly marked rights-cleared/non-explicit, selected in the saved layout and attached to a **published** homepage; the separate public route refuses all others. Admin preview is session/role gated. Personal/exif metadata stripping is not automatic; remove identifying metadata before upload. No raw adult performance or verification evidence should be uploaded to this feature. The unimplemented adult media upload and identity/consent workflow remain blocked. CSS templates are trusted fixed layouts and user text is escaped. `script-src 'self'` permits only the local static design-editor enhancement, not inline/third-party JS; scripts in uploaded images/packages are not served as executable code.

## 0.8.5-ui-dev visual refresh security scope

- UI markup has a shared escaped layout and uses plain HTML/CSS, with no remote scripts, remote fonts or tracking calls.
- The backend sidebar is **presentation**, not an authorization mechanism. `AdminController` still enforces installed-state, authenticated-account and role checks, and all mutating forms retain CSRF tokens and POST-only actions.
- Public nav slugs are whitelist-validated and titles/site names are escaped. CMS content continues to be escaped plain text; this is not an HTML theme/template execution engine.
- The dashboard shows real account count/edition and clearly states what does **not** work. CSS screenshots use illustrative data and do not constitute real host or security verification.
- Missing MFA, provider-reviewed age/consent and paid-media publishing remain security/release blockers.

## 0.8.4-dev member password recovery security

- Recovery is member-only, with email confirmation prerequisite, one-use SHA-256-digested tokens, 30-minute expiry, five-minute cooldown and separate per-IP/account throttle. Unknown and known addresses receive the same request response.
- Token consumption requires CSRF-protected POST; GET is a non-consuming preview. Password changes invalidate all active member sessions on their next request via a database `session_generation`, checked even on `/media/` binary delivery.
- Reset never modifies membership status or grants adult-age/identity, media moderation, consent or paid privileges. Privileged recovery is a separate MFA-bound flow requiring both email possession and a pre-enrolled authenticator/recovery factor; email alone cannot reset an administrator. Production SMTP delivery and real-host administrative security acceptance remain outstanding.


## Member email ownership (0.8.3-dev)

`ac_member_email_confirmations` stores only SHA-256 token hashes, never the plaintext link secret. Token TTL is 30 minutes, resend cooldown 5 minutes, and consuming POST requires a member-session CSRF token. A GET from an email scanner is side-effect free. Email sender address and HTTPS base URL come from a private site-operator config, not the Host header. Private content is denied if member email ownership is not confirmed. This is **not adult age/identity verification**. The native PHP mail transport and mail deliverability have NOT been tested in production.
## m25 signed scanner and first-publication security boundary

- `/webhooks/media-scan` is disabled by default, HTTPS-only, payload-bounded, HMAC-authenticated and configured only through ignored private `config/media-scan.php`. It stores a hashed provider reference, not the raw scanner payload.
- A receipt is accepted only when its signed SHA-256 matches the locked current private file. Latest-event ordering spans providers; duplicate event IDs must be byte-semantically identical, and stale engine definitions are refused.
- Scanner evidence never sets `approved`. Owner/admin human review is separate; moderators and members lack `content.publish`. First publication rechecks exact bytes, safe image structure, all performer evidence, reports, takedowns, creator submission, tiers and role under database locks. Every protected image response re-hashes the file against the latest clean receipt, so post-publication replacement fails closed.
- An infected decision rejects the asset and quarantines published content. There is deliberately no automatic restore. This does not certify an engine or adapter, replace provider/legal review, or close Gate 5.

## 0.8.2-dev notes — proof of age, consent and release security

- New `SignedAssertion` requires HMAC with five-minute freshness, limited canonical claims, 24h event recency and replay/out-of-order protection. The generic contract is **not a certified provider integration**; enabling requires a contracted provider and a reviewed, private adapter. No raw ID documents or biometrics are collected.
- `expected_performers=0` or mismatch denies access; pending roster records are not sufficient to authorize content. Consent receipt changes re-quarantine published assets and reset approval state.
- Provider callbacks remain behind the universal installation gate. `config/verification.php` is ignored by Git and must never be web exposed. No generic admin self-certification route exists.
- AES-GCM snapshot tooling is small DB-only and CLI-only; no restore, media backup, offsite rotation or disaster recovery. Signed manifest verification is not an updater. 1.0 remains blocked.

## 0.8.1-dev moderation change (test use only)

Content reports can now be submitted by logged-in members with CSRF protection. All reported items are quarantined and associated media approval is reset. Reviewers can quarantine/reject and close a report with a reason, but cannot approve or publish media; append-only database audit log records who acted. The content access policy also denies while an open report exists. Real evidence and age/consent provider integrations remain absent. Pending accounts may abuse reporting to cause quarantine; production requires email verification, report throttling, investigations/appeals and an emergency removal protocol. Sensitive evidence must not be uploaded in free-text reports. Details: `docs/MODERATION.md`.

# Current security status — 0.8.1-dev

**Do not enable adult uploads or paid subscriptions.** All new members remain `pending` and cannot self-verify age. `/media/{id}` requires an active member, an independent age-verification record, approved media and content review, consent evidence when needed, and entitlements. The approval of *every* performer is NOT proven merely by checking one approved consent record; production publishing must establish completeness before any real adult content. Admin preview and moderation UI are unfinished.

Current CSS themes are signed assets, not executable templates. Private image keys are random opaque identifiers and stored outside the web root, with allowlisted media types. No multipart upload route is enabled for adult media.

Remaining critical gaps: email verification, external age/identity verification integration, performer identification/consent auditing, payment approval/refunds/reconciliation, moderation/takedowns, MFA and account recovery, real cPanel/Pro testing, update rollback and encrypted backup restore. See `docs/RELEASE_GATES.md`.

---

# Security notes (M4 development build)

**Not production-ready.** Do not permit real adult-content uploads, membership access or payments yet. The PHP/MySQL auth feature has only local no-database unit/smoke coverage; a disposable MySQL/HTTP CI integration suite is configured but not verified from this environment.

## Access control and authenticated routes

- Every dynamic route runs through `public/index.php` and `InstallationGate` first. `install/` must be manually removed after a signed, verified installation; deleting it prematurely never grants access.
- Admin login: `GET/POST /admin/login`; dashboard: `GET /admin`; logout: `POST /admin/logout`. The public `/` remains an intentional HTTP 503 until membership/content/compliance layers are implemented.
- Administrator permissions are explicit and deny by default in `src/Auth/RolePolicy.php`. First installer account has role `admin` and may use the initial dashboard. `moderator` and `member` **cannot log into the administrator console**.
- A session-stored user ID is *not* sufficient authorization: every protected request re-queries the user by ID from MySQL and verifies the current role. A deleted or demoted admin loses access. All database errors fail closed.
- CSRF tokens are stored server-side and required for login and logout POSTs. Login rotates the session ID and CSRF. Logout destroys session state and its cookie. No GET sign-out endpoint exists.
- PHP sessions use a private `storage/sessions/` directory (outside public web root), HttpOnly, SameSite=Strict, strict-mode, cookie-only sessions; Secure on HTTPS. Administrator access refuses non-HTTPS except loopback development requests. No proxy forwarding headers are trusted automatically.
- Sessions expire after 30 minutes idle or 12 hours absolute. Logged-in users are redirected away from the login form. Credentials are checked against installer-created password hashes, not stored as plaintext.
- Login attempts are counted with file locks by hashed account and IP (15 per IP and 8 per account within 15 minutes), with generic incorrect-credentials responses. This is a foundation only: add distributed abuse prevention, 2FA and monitoring before production.
- Sensitive database and app-key configuration must remain above the web root. No database details are printed on errors, and templates use HTML escaping for dynamic site and user strings.

## Known gaps

- No verified browser-based full install+login test against an actual shared-host Apache/cPanel environment yet. The opt-in MySQL HTTP CI test runs after local source changes are published and CI becomes available.
- No administrator password reset, MFA, account verification, email delivery, or audit viewing interface.
- No fine-grained, database-managed permissions/user-management UI yet; current role policy is static and explicit. Admin dashboard is informational and read-only.
- No content access enforcement, age/identity verification, performer consent records, moderation, payment compliance, storage protection, live video delivery, or production Pro agent yet.
- PHP session/file throttling assumes one server and a secure per-site filesystem. Future multi-node Pro setups need centralized session/rate-limit storage.
- Hosting configuration must guarantee that **only** `public/` is web-exposed; a host unable to provide that boundary is incompatible with this packaging.

## Security test cases

Run `php tests/run.php` and `python3 tests/http_smoke.py`. See `docs/TESTING.md` for opt-in disposable MySQL tests covering wrong credentials, role revocation, password verification, HTTP login/logout and HTML escaping. Never aim tests at a real customer database.

## M4 add-on and theme security

- `/admin/packages` requires installer cleanup, verified admin role, HTTPS and CSRF; no direct unauthenticated upload endpoint.
- Signed ZIP manifests must verify with explicitly provisioned `config/trusted-publishers/<publisher>.pem` public keys. Never place a **private** signing key in the repository or on the public web host. No web-based trust-on-first-use.
- Maintainer candidate validation is intentionally unsigned and non-authoritative; `PackageStore` never calls it. Trusted assembly requires an out-of-band publisher allowlist key and reopens the normalized completed ZIP through the same authoritative `PackageVerifier::inspect()` used by installation. CI keys are ephemeral and cannot authorize commercial packages.
- Data-only asset file types, path traversal/symlink/unsigned-entry rejection, 8 MiB archive and 16 MiB total uncompressed size limits, private staging, and re-verification after write protect the package store.
- Activation remains gated on installed edition, current host capabilities and healthy enabled dependencies. Theme artwork delivery calls `PackageStore::isRunnable` (or the manager-only preview equivalent), then independently re-verifies the installed generation and serves only inert decoded image bytes addressed by logical key. Signed demo creator references are excluded from the public catalog and receive `demo-` logical keys only in authenticated manager preview; a demo background or public-default demo is invalid. No uploaded package code is executed.
- Risk: the admin package screen has not yet had authenticated upload tests against MySQL/cPanel; trust-store replacement and safe update/rollback need further design. Malicious CSS can contain third-party resource URLs and should not be rendered until a future strict theme asset pipeline exists.

The six release-bound Professional Theme IDs additionally require publisher name `adult-core-studio`. This closes a product-identity gap in which another configured trusted publisher could otherwise claim an ID that selects core-owned branded composition and credential chrome. The pin is enforced independently of signature trust at install and every use/transition gate. It deliberately does not prevent disable, archive, removal or interrupted recovery of a legacy mismatch, and it does not affect third-party themes with other IDs.

## Design Studio Sign In and shared-footer preview boundary

`signin` and `global_footer` are authenticated read-only Studio canvases, not signed theme pages. They are intentionally absent from `ThemePublicPresentation::PAGE_ROLES`. Sign In uses fixed inert core markup after fresh installed-generation verification and contains no form, enabled credential control, field name, secret, package CSS, package artwork, creator cutout or customization data. The shared footer reads the existing private `GlobalVisualLayouts` footer draft and renders only its validated structure plus exact referenced Design Studio image IDs through the existing manager-authorized `/admin/design/asset/{id}` route.

Both canvas documents are private/no-store, same-origin framed, `nosniff`, `no-referrer`, and constrained by a no-default/no-form CSP. The iframe sandbox permits same-origin inspection for the core Studio device controller but does not permit scripts or forms. The owning editors retain all save and publication authority; shell layer entries are links, and m40 mutations still accept only the closed public theme page enum.
