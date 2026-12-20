<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminAccounts;
use AdultCore\Auth\AdminMfa;
use AdultCore\Auth\AdminSession;
use AdultCore\Auth\LoginRateLimiter;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use AdultCore\Capability\HostInspector;
use AdultCore\Package\PackageStore;
use AdultCore\Package\PackageCatalog;
use AdultCore\Theme\ProfessionalThemeCatalog;
use AdultCore\Theme\ThemeCreatorOnboarding;
use AdultCore\Theme\ThemePackageMetadata;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Licensing\EditionUpgrade;
use AdultCore\UI\Layout;
use AdultCore\UI\Dashboard;
use AdultCore\Support\OwnerWorkSummary;
use AdultCore\Support\AdminSetupGuide;
use AdultCore\Website\PublicSite;
use PDO;
use Throwable;

/** M3 secure login and read-only admin dashboard, routed only after InstallationGate::READY. */
final class AdminController
{
    public function __construct(private readonly string $root,private readonly bool $enableBillingOperations=false)
    {
    }

    /**
     * Authenticate the owner on the requested public URL, then render the
     * private editor over that page. Ordinary public requests never enter this
     * method and therefore remain free of administrator session state.
     */
    public function handleLiveEditor(string $path,string $method):void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!InstallInput::secureRequest($_SERVER)) {
            $this->error(403,'HTTPS required','Live page editing requires HTTPS.');return;
        }
        $https=in_array(strtolower((string)($_SERVER['HTTPS']??'')),['on','1'],true);
        try {AdminSession::start($this->root,$https);}
        catch (Throwable) {
            $this->error(503,'Session storage unavailable','Private session storage could not be initialized.');return;
        }
        $admin=$this->currentAdmin();
        if ($admin===null) {$this->redirect('/admin/login',302);return;}
        if (!RolePolicy::allows($admin['role'],'site.settings.manage')) {
            $this->error(403,'Access denied','You are not permitted to edit the website.');return;
        }
        // Live editor fetches only same-origin, authenticated Design Image metadata/uploads.
        // Keep the stricter default CSP on ordinary public pages and denied requests.
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; media-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
        (new PublicSite($this->root))->handleEditor($path,$method,$admin);
    }

    /** @param resource|null $requestLock */
    public function handle(string $path, string $method, $requestLock = null): void
    {
        // Every administrator route, including login, MFA, licensing and
        // denied/error pages, can contain session-bound CSRF tokens or
        // sensitive private site metadata. Never cache these responses.
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
        // A public reverse proxy may contact PHP from 127.0.0.1 over
        // plaintext. Never treat REMOTE_ADDR or forwarded-proto headers as
        // proof the browser used HTTPS; share the installer's strict gate.
        if (!InstallInput::secureRequest($_SERVER)) {
            $this->error(403, 'HTTPS required', 'Administrator access requires HTTPS.');
            return;
        }
        try {
            AdminSession::start($this->root, $https);
        } catch (Throwable) {
            $this->error(503, 'Session storage unavailable', 'Private session storage could not be initialized.');
            return;
        }

        if ($path === '/admin/login') {
            if ($method !== 'GET' && $method !== 'POST') {
                $this->methodNotAllowed('GET, POST');
                return;
            }
            $this->login($method);
            return;
        }

        if ($path==='/admin/recover' || $path==='/admin/recover/reset') {
            (new AdminPasswordRecoveryController($this->root))->handle($path,$method);
            return;
        }

        // This route accepts only short-lived password-verified challenge sessions.
        if ($path === '/admin/mfa') {
            (new MfaController($this->root))->challenge($method);
            return;
        }

        if ($path === '/admin/logout') {
            if ($method !== 'POST') {
                $this->methodNotAllowed('POST');
                return;
            }
            if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
                $this->error(403, 'Invalid security token', 'Your session token is invalid.');
                return;
            }
            AdminSession::logout();
            $this->redirect('/admin/login');
            return;
        }

        $admin = $this->currentAdmin();
        if ($admin === null) {
            $this->redirect('/admin/login', 302);
            return;
        }
        if ($admin['role']==='moderator' && $path!=='/admin/security') {
            try {
                if ((new AdminAccounts(Connection::open($this->root)))
                    ->mustChangeStaffPassword($admin['id'])) {
                    $this->redirect('/admin/security?password_required=1',302);
                    return;
                }
            } catch (Throwable) {
                $this->error(503,'Account security unavailable',
                    'Unable to verify the moderator credential state.');
                return;
            }
        }
        if ($path === '/admin/security') {
            (new MfaController($this->root))->security($method, $admin);
            return;
        }
        // License repair remains available to a signed-in administrator even
        // when the rest of the site is blocked by the licensing gate.
        if ($path === '/admin/license') {
            $this->licensePage($method, $admin);
            return;
        }
        if ($path === '/admin/upgrade') {
            $this->upgradePage($method, $admin, $requestLock);
            return;
        }
        if ($path === '/admin' && $admin['role'] === 'moderator') {
            if ($method!=='GET') { $this->methodNotAllowed('GET'); return; }
            $this->redirect('/admin/moderation',302);
            return;
        }
        if (str_starts_with($path, '/admin/design/theme-slots')) {
            (new ThemeSlotStudioController($this->root))->handle($path, $method, $admin);
            return;
        }
        if ($path === DesignImageRecoveryController::PATH) {
            (new DesignImageRecoveryController($this->root))->handle($method, $admin);
            return;
        }
        if ($path === '/admin/design' || $path === '/admin/design/upload' || $path==='/admin/design/assets' || $path==='/admin/design/live.css' || str_starts_with($path, '/admin/design/asset/')) {
            (new DesignController($this->root))->handle($path, $method, $admin);
            return;
        }
        if (str_starts_with($path, '/admin/moderation/image/')) {
            (new ModerationController($this->root))->previewImage($path, $method, $admin);
            return;
        }
        if (str_starts_with($path,'/admin/moderation/draft/')) {
            (new ModerationController($this->root))->draftPage($path,$method,$admin);
            return;
        }
        if (str_starts_with($path,'/admin/creators/drafts/')) {
            (new CreatorAdminController($this->root))->drafts($path,$method,$admin);
            return;
        }
        if ($path === '/admin/creators') {
            (new CreatorAdminController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/staff') {
            (new StaffController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/billing') {
            if (!$this->enableBillingOperations) {
                $this->error(404,'Not found','Page not found.');return;
            }
            if (!in_array($admin['role'],['owner','admin'],true)) {
                $this->error(403,'Access denied','Billing operations require a site administrator.');return;
            }
            if ($method!=='GET') {$this->methodNotAllowed('GET');return;}
            try{
                $summary=(new \AdultCore\Billing\BillingOperationsSummary(Connection::open($this->root),true))->forOwner((int)$admin['id']);
                if($summary===null){$this->error(503,'Billing unavailable','Billing records are unavailable.');return;}
                $this->page('Billing operations',\AdultCore\Billing\BillingOperationsSummary::render($summary,true));
            }catch(Throwable){$this->error(503,'Billing unavailable','Billing records are unavailable.');}
            return;
        }
        if ($path === '/admin/tiers') {
            (new TierController($this->root))->handle($method, $admin);
            return;
        }
        if ($path === '/admin/public-teasers') {
            (new PublicTeaserController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/public-catalogs') {
            (new PublicCatalogController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/marketing/seo') {
            (new PageSeoController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/members/manage') {
            (new MemberSafetyController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/pro-media-storage') {
            (new ProMediaStorageController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/pro-video-worker') {
            (new ProVideoWorkerController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/health') {
            (new HealthController($this->root))->handle($method, $admin);
            return;
        }
        if ($path === '/admin/email') {
            (new EmailDeliveryController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/creator-review') {
            (new CreatorReviewController($this->root))->handle($method,$admin);
            return;
        }
        if ($path === '/admin/moderation') {
            (new ModerationController($this->root))->handle($method, $admin);
            return;
        }
        if ($path === '/admin/content') {
            (new AdminContentLibraryController($this->root))->handle($method,$admin);
            return;
        }
        if (in_array($path, ['/admin/setup', '/admin/pages', '/admin/page', '/admin/page/preview', '/admin/page/history', '/admin/site', '/admin/members', '/admin/members/find'], true)) {
            (new SiteAdminController($this->root))->handle($path, $method, $admin);
            return;
        }
        if ($path === '/admin/packages') {
            $this->packages($method, $admin);
            return;
        }
        if ($path === '/admin/packages/configure') {
            $this->packageConfiguration($method, $admin);
            return;
        }
        if (in_array($path, ['/admin/theme-preview', '/admin/theme-preview.css',
            '/admin/theme-catalog-preview', '/admin/theme-catalog-preview.css'], true)
            || str_starts_with($path, '/admin/theme-preview-asset/')
            || str_starts_with($path, '/admin/theme-preview-image/')) {
            (new ThemePreviewController($this->root))->handle($path, $method, $admin);
            return;
        }
        if ($path !== '/admin') {
            $this->error(404, 'Page not found', 'This administrator route does not exist.');
            return;
        }
        if ($method !== 'GET') {
            $this->methodNotAllowed('GET');
            return;
        }
        if (!RolePolicy::allows($admin['role'], 'admin.dashboard.view')) {
            $this->error(403, 'Access denied', 'You are not permitted to view this dashboard.');
            return;
        }
        try {
            $pdo = Connection::open($this->root);
            $siteName = (string) ($pdo->query("SELECT setting_value FROM ac_settings WHERE setting_key = 'site_name'")->fetchColumn() ?: 'Adult Core');
            $edition = (string) ($pdo->query('SELECT edition FROM ac_installations WHERE id = 1')->fetchColumn() ?: 'unknown');
            $members = (int) $pdo->query('SELECT COUNT(*) FROM ac_users')->fetchColumn();
            $work=(new OwnerWorkSummary($pdo))->read();
            $guide=(new AdminSetupGuide($pdo,$this->root))->read((int)$admin['id']);
            $this->page('Dashboard', Dashboard::render($siteName,$edition,$members,$admin,$work,$guide));
        } catch (Throwable) {
            $this->error(503, 'Database unavailable', 'Administrator dashboard could not load. Please check database connectivity.');
        }
    }

    /** Only an existing admin can repair or replace the private license key. */
    private function licensePage(string $method, array $admin): void
    {
        if (!RolePolicy::allows($admin['role'], 'admin.dashboard.view')) {
            $this->error(403, 'Access denied', 'Administrator permission is required.');
            return;
        }
        if (!in_array($method, ['GET', 'POST'], true)) {
            $this->methodNotAllowed('GET, POST');
            return;
        }
        $manager = new LicenseManager($this->root);
        $error = null;
        $checked = null;
        $issuerVerdict = null;
        if ($method === 'POST') {
            if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
                $this->error(403, 'Invalid security token', 'Reload the licensing form and try again.');
                return;
            }
            // Reading a dashboard must not authorize entitlement mutations.
            if (!RolePolicy::allows($admin['role'], 'site.settings.manage')) {
                $this->error(403, 'Access denied', 'Site management permission is required.');
                return;
            }
            try {
                $action = $_POST['license_action'] ?? 'replace';
                if (!is_string($action) || !in_array($action, ['replace', 'check'], true)) {
                    throw new \InvalidArgumentException('Choose a valid license action.');
                }
                // Limit both manual checks and license guesses. CWP also limits API calls by IP.
                (new \AdultCore\Installer\InstallRateLimiter($this->root . '/storage'))->consume(
                    'license:' . (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
                );
                if ($action === 'check') {
                    $checked = $manager->status(null, true);
                    $issuerVerdict = $manager->lastAuthorityResponse();
                } else {
                    $key = $_POST['license_key'] ?? null;
                    $domain = $_POST['license_domain'] ?? null;
                    if (!is_string($key) || !is_string($domain)) {
                        throw new \InvalidArgumentException('Enter your key and registered domain.');
                    }
                    $manager->replaceLicense($key, $domain);
                    $this->redirect('/admin/license?updated=1');
                    return;
                }
            } catch (\InvalidArgumentException | \RuntimeException $exception) {
                $error = $exception->getMessage();
                http_response_code(422);
            } catch (Throwable) {
                $error = 'License validation is temporarily unavailable. Try again later.';
                http_response_code(503);
            }
        }
        $saved = $manager->config();
        $state = $checked ?? $manager->recordedStatus();
        $domain = $saved['domain'] ?? '';
        $content = '<p class="eyebrow">CAJUN WEB PRO · PRODUCT LICENSING</p><h1>Adult_Core license</h1>'
            . '<p class="intro">Activation is required to install and use Adult_Core. Licenses are issued and administered by Cajun Web Pro. '
            . 'Your key is stored privately and never displayed in this workspace.</p>'
            . '<section class="panel"><p><strong>License status:</strong> '
            . self::escape($state === 'refresh_required' ? 'Cached approval needs a fresh check.' : $state) . '</p>'
            . ($checked === null ? '' : '<p role="status" class="muted"><strong>Fresh validation:</strong> ' . self::escape(match ($issuerVerdict) {
                'valid' => 'Cajun Web Pro confirmed this license is active.',
                'denied' => 'Cajun Web Pro rejected this license; access is disabled.',
                'transient' => 'Cajun Web Pro could not be reached. Any remaining access is temporary signed outage grace, not a new approval.',
                default => 'No new issuer verdict was obtained. Check the registered domain or try again.',
            }) . '</p>')
            . '<p><strong>Licensed edition:</strong> ' . self::escape(strtoupper((string)($saved['edition'] ?? 'Unknown'))) . '</p>'
            . '<p><strong>Billing term:</strong> ' . self::escape(match ($saved['term'] ?? '') {
                'month' => 'Monthly subscription',
                'year' => 'Annual subscription',
                'once' => 'One-time',
                default => 'Unconfigured',
            }) . '</p>'
            . (in_array(($saved['term'] ?? ''), ['month', 'year'], true)
                ? '<p class="muted"><strong>Subscription billing:</strong> Renewals, the paid-through date, cancellation and failed-payment recovery are managed exclusively by Cajun Web Pro. This application receives only an authorized/denied verdict; it does not know your next charge date.</p>'
                : '')
            . '<p><strong>Product SKU:</strong> ' . self::escape((string)($saved['sku'] ?? 'not configured')) . '</p>'
. '<p><strong>Registered hostname:</strong> ' . self::escape($domain === '' ? 'not configured' : $domain) . '</p>'
            . '<p class="muted">This page reads the saved license receipt. Check license now contacts Cajun Web Pro without displaying your key.</p>'
            . '<form method="post" action="/admin/license"><input type="hidden" name="csrf" value="' . self::escape(AdminSession::csrf()) . '">'
            . '<input type="hidden" name="license_action" value="check"><button type="submit" class="btn btn-outline">Check license now</button></form>'
            . '</section>'
            . ($error !== null ? '<div class="alert-error" role="alert">' . self::escape($error) . '</div>' : '')
            . '<section class="panel"><h2>Activate or replace license</h2><form method="post" action="/admin/license" class="install-form" autocomplete="off">'
            . '<input type="hidden" name="csrf" value="' . self::escape(AdminSession::csrf()) . '">'
            . '<input type="hidden" name="license_action" value="replace">'
            . '<label for="license-key">License key</label><input id="license-key" name="license_key" type="password" required autocomplete="off" maxlength="255">'
            . '<label for="license-domain">Registered domain</label><input id="license-domain" name="license_domain" required maxlength="253" value="' . self::escape($domain) . '">'
            . '<button type="submit" class="install-button">Validate and save license</button></form>'
            . '<p class="muted">Replacing a key here cannot change Lite into Pro. To preserve your existing website, use the <a href="/admin/upgrade">verified Lite-to-Pro upgrade</a> with a purchased Pro license. <strong>Replacing or changing the installed key does not cancel an existing monthly or annual subscription or stop recurring charges.</strong> Manage billing and cancellation directly at <a href="https://cajunwebpro.com" target="_blank" rel="noopener noreferrer">Cajun Web Pro</a> (temporary link to the main site).</p></section>';
        $this->page('License activation', $content);
    }

    /** Same-installation edition change, never a fresh installer or new database. */
    /** @param resource|null $requestLock */
    private function upgradePage(string $method, array $admin, $requestLock): void
    {
        if (!RolePolicy::allows($admin['role'], 'site.settings.manage')) {
            $this->error(403, 'Access denied', 'Administrator settings permission is required.');
            return;
        }
        if (!in_array($method, ['GET','POST'], true)) {
            $this->methodNotAllowed('GET, POST');
            return;
        }
        $manager = new LicenseManager($this->root);
        $licensed = $manager->config();
        $upgrade = new EditionUpgrade($this->root);
        $error = null;
        if ($method === 'POST') {
            if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
                $this->error(403, 'Invalid security token', 'Reload the upgrade form and try again.');
                return;
            }
            try {
                if ($licensed === null || $licensed['edition'] !== 'lite') {
                    throw new \RuntimeException('This installation is not licensed as Lite.');
                }
                if (($_POST['backup_confirm'] ?? null) !== '1'
                    || ($_POST['upgrade_confirm'] ?? null) !== 'UPGRADE') {
                    throw new \RuntimeException('Confirm your offline backup and the upgrade action before continuing.');
                }
                $candidate = $_POST['pro_license_key'] ?? null;
                $password = $_POST['admin_password'] ?? null;
                if (!is_string($candidate) || !is_string($password) || strlen($password) > 72) {
                    throw new \InvalidArgumentException('Provide the Pro license key and current administrator password.');
                }
                (new \AdultCore\Installer\InstallRateLimiter($this->root . '/storage'))->consume(
                    'edition:' . (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
                );
                if (!$upgrade->upgrade($candidate, $licensed['domain'], $requestLock,
                    function () use ($admin, $password): void {
                        $identity = (new AdminAccounts(Connection::open($this->root)))
                            ->verifyCredentials($admin['email'], $password);
                        if ($identity === null || $identity['id'] !== $admin['id']
                            || !RolePolicy::allows($identity['role'], 'site.settings.manage')) {
                            throw new \RuntimeException('Administrator password verification failed.');
                        }
                    })) {
                    // The shared request lock may no longer be held. Return
                    // without consulting other site state or rendering admin data.
                    http_response_code(409);
                    header('Retry-After: 30');
                    echo '<main><h1>Edition upgrade is busy</h1>'
                        . '<p>Wait for current requests to finish, then reopen <a href="/admin/upgrade">the upgrade page</a>.</p></main>';
                    return;
                }
                $this->redirect('/admin/license?upgraded=1');
                return;
            } catch (\InvalidArgumentException | \RuntimeException $exception) {
                // Vendor keys, passwords and external transport failures must not be echoed.
                $error = $exception->getMessage();
                http_response_code(422);
            } catch (Throwable) {
                $error = 'Edition upgrade unavailable. No license key was displayed.';
                http_response_code(503);
            }
        }
        $missing=[];
        try { $missing = $upgrade->prerequisites(); }
        catch (Throwable) { $missing = ['Host capability inspection unavailable']; }
        $pro = ($licensed['edition'] ?? null) === 'pro';
        $content = '<p class="eyebrow">EDITION MANAGEMENT</p><h1>Upgrade Lite to Pro</h1>'
            . '<p class="intro">Keep this installation and its database, pages, members, designs, and uploads. '
            . 'Your Pro license determines the upgraded edition; upgrading does not issue a license or charge a payment.</p>'
            . '<section class="panel"><h2>Upgrade readiness</h2>'
            . '<p><strong>Current edition:</strong> ' . self::escape(strtoupper((string)($licensed['edition'] ?? 'Unknown'))) . '</p>'
            . '<p><strong>Registered domain:</strong> ' . self::escape((string)($licensed['domain'] ?? 'Unavailable')) . '</p>'
            . '<p><strong>Pro hosting requirements:</strong> ' . ($missing === [] ? 'Verified by this host check.'
                : 'Not ready — ' . self::escape(implode(', ', $missing))) . '</p>'
            . '<p class="muted">A real Pro agent and persistent process support are required. No automatic downgrade or host transfer occurs.</p></section>'
            . ($error !== null ? '<div class="alert-error" role="alert">' . self::escape($error) . '</div>' : '')
            . ($pro ? '<section class="panel"><h2>Already upgraded</h2><p>The current edition is Pro. No migration is needed.</p></section>'
                : '<section class="panel"><h2>Activate a purchased Pro license</h2>'
                . '<p>Before upgrading, take and test a full off-server backup of your files and database. Allow a maintenance window. '
                . 'Pro subscriptions are issued and renewed by Cajun Web Pro.</p>'
                . '<form method="post" action="/admin/upgrade" class="install-form" autocomplete="off">'
                . '<input type="hidden" name="csrf" value="' . self::escape(AdminSession::csrf()) . '">'
                . '<label for="pro-key">New Pro license key</label><input id="pro-key" type="password" name="pro_license_key" required maxlength="255" autocomplete="off">'
                . '<label for="upgrade-password">Current administrator password</label><input id="upgrade-password" type="password" name="admin_password" required maxlength="72" autocomplete="current-password">'
                . '<label><input type="checkbox" name="backup_confirm" value="1" required> I have a verified off-server backup of the existing installation.</label>'
                . '<label for="upgrade-confirm">Type UPGRADE to confirm</label><input id="upgrade-confirm" name="upgrade_confirm" required maxlength="7" autocomplete="off">'
                . '<button class="install-button" type="submit"' . ($missing !== [] ? ' disabled' : '') . '>Verify license and upgrade this installation</button>'
                . '</form><p class="muted">Get a Pro license at <a href="https://cajunwebpro.com" target="_blank" rel="noopener noreferrer">Cajun Web Pro</a> '
                . '(purchase-page placeholder). The site will fail closed if an interrupted upgrade requires CLI recovery.</p></section>');
        $this->page('Upgrade to Pro', $content);
    }

    private function login(string $method): void
    {
        $admin = $this->currentAdmin();
        if ($admin !== null) {
            $this->redirect((new LicenseManager($this->root))->status() === 'valid'
                ? ($admin['role']==='moderator'
                    ? ((new AdminAccounts(Connection::open($this->root)))
                        ->mustChangeStaffPassword($admin['id'])
                        ? '/admin/security?password_required=1' : '/admin/moderation')
                    : '/admin') : '/admin/license');
            return;
        }
        if (AdminSession::pendingMfaId() !== null) {
            $this->redirect('/admin/mfa', 302);
            return;
        }
        $error = null;
        if ($method === 'POST') {
            if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
                $this->error(403, 'Invalid security token', 'Reload the login form and try again.');
                return;
            }
            $email = $_POST['email'] ?? null;
            $password = $_POST['password'] ?? null;
            if (!is_string($email) || strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || !is_string($password) || strlen($password) > 72 || strlen($password) === 0) {
                $error = 'Invalid email or password.';
            } else {
                try {
                    (new LoginRateLimiter($this->root . '/storage'))->consume(
                        (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $email,
                    );
                    $pdo = Connection::open($this->root);
                    $account = (new AdminAccounts($pdo))->verifyCredentials($email, $password);
                    if ($account === null) {
                        $error = 'Invalid email or password.';
                    } else {
                        if ((new AdminMfa($pdo, $this->root))->enabledFor($account['id'])) {
                            AdminSession::beginMfa($account['id'],
                                (new AdminAccounts($pdo))->staffSessionEpoch($account['id']));
                            $this->redirect('/admin/mfa');
                            return;
                        }
                        AdminSession::authenticate($account['id']);
                        AdminSession::bindStaffEpoch((new AdminAccounts($pdo))->staffSessionEpoch($account['id']));
                        $this->redirect((new LicenseManager($this->root))->status() === 'valid'
                            ? ($account['role']==='moderator'
                                ? ((new AdminAccounts($pdo))->mustChangeStaffPassword($account['id'])
                                    ? '/admin/security?password_required=1' : '/admin/moderation')
                                : '/admin') : '/admin/license');
                        return;
                    }
                } catch (\RuntimeException $e) {
                    $error = $e->getMessage() === 'Too many login attempts. Please try again later.'
                        ? 'Too many login attempts. Please try again later.'
                        : 'Login is temporarily unavailable. Please try again later.';
                } catch (Throwable) {
                    $error = 'Login is temporarily unavailable. Please try again later.';
                }
            }
            http_response_code(401);
        }
        $csrf = AdminSession::csrf();
        $alert = $error === null ? '' : '<div class="alert-error" role="alert">' . self::escape($error) . '</div>';
        $content = '<div class="admin-login"><p class="eyebrow">PRIVATE ADMINISTRATION</p><h1>Sign in</h1>'
            . '<p class="intro">Use the administrator account created during installation.</p>'
            . ((($_GET['password_recovered'] ?? '')==='1')
                ? '<p role="status">Password recovered. Sign in with the new credential; all earlier privileged sessions were revoked.</p>' : '')
            . $alert . '<section class="panel"><form method="post" action="/admin/login" class="install-form">'
            . '<input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
            . '<label for="admin-email">Email address</label><input id="admin-email" name="email" type="email" autocomplete="username" required maxlength="190">'
            . '<label for="admin-password">Password</label><input id="admin-password" name="password" type="password" autocomplete="current-password" required maxlength="72">'
            . '<button class="install-button" type="submit">Sign in</button></form>'
            . '<p><a href="/admin/recover">Forgot your administrator password?</a></p></section></div>';
        $this->page('Administrator login', $content);
    }

    /** @return array{id:int,email:string,role:string}|null */
    private function currentAdmin(): ?array
    {
        $id = AdminSession::authenticatedId();
        if ($id === null) {
            return null;
        }
        try {
            $pdo = Connection::open($this->root);
            $accounts=new AdminAccounts($pdo);
            $admin = $accounts->authorizedById($id);
            if ($admin!==null && AdminSession::staffEpoch()!==$accounts->staffSessionEpoch($id)) {
                AdminSession::revoke();
                return null;
            }
            if ($admin !== null && (new AdminMfa($pdo, $this->root))->enabledFor($id)
                && !AdminSession::mfaVerified()) {
                AdminSession::revoke();
                return null;
            }
        } catch (Throwable) {
            // Database failures must never produce an authenticated response.
            return null;
        }
        if ($admin === null) {
            AdminSession::revoke();
        }
        return $admin;
    }

    /** @param array{id:int,email:string,role:string} $admin */
    private static function dashboardContent(string $siteName, string $edition, int $members, array $admin): string
    {
        return Dashboard::render($siteName, $edition, $members, $admin);
    }

    /** @param array{id:int,email:string,role:string} $admin */
    private function packages(string $method, array $admin): void
    {
        if (!RolePolicy::allows($admin['role'], 'modules.manage')) {
            $this->error(403, 'Access denied', 'You are not permitted to manage extensions.');
            return;
        }
        if (!in_array($method, ['GET', 'POST'], true)) {
            $this->methodNotAllowed('GET, POST');
            return;
        }
        $error = null;
        $success = (($_GET['result'] ?? '') === 'saved') ? 'Package action completed successfully.' : null;
        $preview=null;
        try {
            $installedState = json_decode((string) file_get_contents($this->root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
            $edition = $installedState['edition'] ?? null;
            if (!in_array($edition, ['lite', 'pro'], true)) {
                throw new \RuntimeException('Installed edition could not be verified.');
            }
            $host = new HostInspector($this->root);
            $detected = $host->inspect($_SERVER['DOCUMENT_ROOT'] ?? null);
            $capabilities = $detected['capabilities'];
            $store = new PackageStore($this->root);
            if ($method === 'POST') {
                if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
                    $this->error(403, 'Invalid security token', 'Reload the package manager and try again.');
                    return;
                }
                try {
                    $action = $_POST['action'] ?? null;
                    if(in_array($action,['apply_update','rollback_update','retire_previous','remove_package','admin_info_grant','admin_info_settings'],true)){
                        if(($_POST['confirm_change']??null)!=='1'){
                            throw new \RuntimeException('Confirm the package version change before continuing.');
                        }
                        if(!AdminSession::managerVerifiedRecently()){
                            throw new \RuntimeException('Sign out and sign in again to confirm this package version change.');
                        }
                    }
                    if ($action === 'install' || $action === 'preview_update' || $action === 'apply_update') {
                        $file = $_FILES['package'] ?? null;
                        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
                            || !is_string($file['tmp_name'] ?? null)
                            || !is_uploaded_file($file['tmp_name'])) {
                            throw new \RuntimeException('Choose a ZIP package within the upload limit.');
                        }
                        if ($action === 'install') {
                            $store->install($file['tmp_name'], $edition, $capabilities);
                        } elseif($action==='apply_update'){
                            $expected=[];
                            foreach(['id','type','publisher','current_version','proposed_version','archive_sha256'] as $field){
                                if(!is_string($_POST[$field]??null)||strlen($_POST[$field])>120){
                                    throw new \RuntimeException('Preview the signed update before applying.');
                                }
                                $expected[$field]=$_POST[$field];
                            }
                            $store->applyUpdate($file['tmp_name'],$edition,$capabilities,$expected);
                        } else {
                            $plan = $store->previewUploadedUpdate($file['tmp_name'], $edition, $capabilities);
                            $preview=$plan;
                            $success = 'Signed update preflight only: '
                                . $plan['type'] . ' ' . $plan['id'] . ' '
                                . $plan['current_version'] . ' → ' . $plan['proposed_version']
                                . '. Nothing was installed or changed.';
                        }
                    } elseif($action==='admin_info_settings'){
                        foreach(['id','current_version','manifest_sha256','settings_revision'] as $field){
                            if(!is_string($_POST[$field]??null)||strlen($_POST[$field])>120)throw new \RuntimeException('Invalid extension configuration identity.');
                        }
                        if(!is_array($_POST['settings']??null)||count($_POST['settings'])>4)throw new \RuntimeException('Invalid extension configuration.');
                        $store->saveAdminInfoSettings($_POST['id'],$_POST['current_version'],$_POST['manifest_sha256'],
                            $_POST['settings_revision'],$_POST['settings'],$edition,$capabilities);
                    } elseif($action==='admin_info_grant'){
                        foreach(['id','current_version','manifest_sha256','allow'] as $field){
                            if(!is_string($_POST[$field]??null)||strlen($_POST[$field])>120)throw new \RuntimeException('Invalid extension permission.');
                        }
                        if(!in_array($_POST['allow'],['0','1'],true))throw new \RuntimeException('Invalid extension permission action.');
                        $store->setAdminInfoGrant($_POST['id'],$_POST['current_version'],$_POST['manifest_sha256'],
                            $_POST['allow']==='1',$edition,$capabilities);
                    } elseif($action==='retire_previous'||$action==='remove_package'){
                        $fields=$action==='retire_previous'?['type','id','current_version','previous_version']:['type','id','current_version'];
                        foreach($fields as $field){
                            if(!is_string($_POST[$field]??null)||strlen($_POST[$field])>120)throw new \RuntimeException('Invalid package identity.');
                        }
                        if($action==='retire_previous'){
                            $store->retirePrevious($_POST['type'],$_POST['id'],$_POST['current_version'],$_POST['previous_version']);
                        }else{
                            $store->removePackage($_POST['type'],$_POST['id'],$_POST['current_version']);
                        }
                    } elseif($action==='rollback_update'){
                        foreach(['type','id','current_version','previous_version'] as $field){
                            if(!is_string($_POST[$field]??null)||strlen($_POST[$field])>120){
                                throw new \RuntimeException('Invalid rollback identity.');
                            }
                        }
                        $store->rollbackUpdate($_POST['type'],$_POST['id'],$edition,$capabilities,
                            $_POST['current_version'],$_POST['previous_version']);
                    } elseif ($action === 'enable' || $action === 'disable') {
                        $type = $_POST['type'] ?? null;
                        $id = $_POST['id'] ?? null;
                        if (!is_string($type) || !is_string($id)) {
                            throw new \RuntimeException('Invalid package action.');
                        }
                        $store->changeStatus($type, $id, $action === 'enable', $edition, $capabilities, is_string($_POST['module_license_key'] ?? null) ? $_POST['module_license_key'] : null);
                    } else {
                        throw new \RuntimeException('Invalid package action.');
                    }
                    if ($action === 'admin_info_settings'
                        && is_string($_POST['configuration_return'] ?? null)
                        && hash_equals($_POST['id'], $_POST['configuration_return'])) {
                        $this->redirect('/admin/packages/configure?id=' . rawurlencode($_POST['id']));
                        return;
                    }
                    if ($action !== 'preview_update') {
                        $this->redirect('/admin/packages?result=saved');
                        return;
                    }
                } catch (\RuntimeException $e) {
                    $error = $e->getMessage();
                    http_response_code(422);
                } catch (Throwable) {
                    $error = 'Package action could not be completed. Check the server requirements.';
                    http_response_code(422);
                }
            }
            $packages = $store->listPackages($edition, $capabilities);
            $filters = PackageCatalog::filters($_GET);
            $summary = PackageCatalog::summary($packages);
            $visiblePackages = PackageCatalog::filter($packages, $filters);
            $this->page('Add-ons and themes', self::packagesContent($edition, $visiblePackages, $error, $success, $preview,
                $store->adminInfoPanels($edition,$capabilities,(string)($_SERVER['HTTP_HOST']??'')), $filters, $summary,
                self::themeMarketplace($store,$packages,$edition,$capabilities)));
        } catch (Throwable) {
            $this->error(503, 'Package manager unavailable', 'Could not access the private package store.');
        }
    }

    /**
     * Dedicated visual workspace for the existing signed enum-only extension
     * settings. Provider credentials and arbitrary package input never enter
     * this browser route.
     *
     * @param array{id:int,email:string,role:string} $admin
     */
    private function packageConfiguration(string $method, array $admin): void
    {
        if (!RolePolicy::allows($admin['role'], 'modules.manage')) {
            $this->error(403, 'Access denied', 'You are not permitted to configure extensions.');
            return;
        }
        if ($method !== 'GET') {
            $this->methodNotAllowed('GET');
            return;
        }
        $id = $_GET['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) {
            $this->error(422, 'Invalid add-on', 'Choose a configurable add-on from the package manager.');
            return;
        }
        try {
            $installedState = json_decode((string) file_get_contents($this->root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
            $edition = $installedState['edition'] ?? null;
            if (!in_array($edition, ['lite', 'pro'], true)) {
                throw new \RuntimeException('Installed edition could not be verified.');
            }
            $capabilities = (new HostInspector($this->root))
                ->inspect($_SERVER['DOCUMENT_ROOT'] ?? null)['capabilities'];
            $package = null;
            foreach ((new PackageStore($this->root))->listPackages($edition, $capabilities) as $candidate) {
                if (($candidate['type'] ?? null) === 'module' && ($candidate['id'] ?? null) === $id) {
                    $package = $candidate;
                    break;
                }
            }
            if (!is_array($package)
                || PackageCatalog::configurationState($package) === 'none'
                || !is_string($package['admin_info_digest'] ?? null)) {
                $this->error(404, 'Configuration unavailable', 'This signed add-on has no approved local configuration workspace.');
                return;
            }
            $this->page('Configure ' . (string)$package['name'],
                self::packageConfigurationContent($edition, $package));
        } catch (Throwable) {
            $this->error(503, 'Configuration unavailable', 'Could not verify the private package configuration state.');
        }
    }

    /** @param list<array{id:string,type:string,name:string,version:string,enabled:bool,publisher:string,blocked:list<string>}> $packages */
    private static function packagesContent(string $edition, array $packages, ?string $error, ?string $success, ?array $preview=null,
        array $panels=[], array $filters=['q'=>'','type'=>'all','status'=>'all'],
        array $summary=['installed'=>0,'active'=>0,'attention'=>0,'themes'=>0,'configurable'=>0,'setup'=>0,'configured'=>0],
        array $professionalThemes=[]): string
    {
        $csrf = self::escape(AdminSession::csrf());
        $notice = $error === null ? '' : '<div class="alert-error" role="alert">' . self::escape($error) . '</div>';
        if ($success !== null) {
            $notice .= '<div class="panel">' . self::escape($success) . '</div>';
        }
        $out = '<div class="admin-heading"><div><p class="eyebrow">ADMINISTRATION</p><h1>Add-ons and themes</h1>'
            . '<p class="muted">' . self::escape(strtoupper($edition)) . ' edition · Publisher-signed packages</p></div>'
            . '<a class="button-secondary" href="/admin">Dashboard</a></div>' . $notice
            . '<nav class="package-jump-links" aria-label="Package manager sections"><a href="#professional-themes">Professional themes</a><a href="#package-catalog">Installed</a>'
            . '<a href="#package-install">Install</a><a href="#package-update">Updates</a><a href="#package-capabilities">Capabilities</a></nav>'
            . '<section class="package-summary" aria-label="Package overview">'
            . self::packageMetric('Installed', (int)$summary['installed'], 'Signed packages in this site')
            . self::packageMetric('Active', (int)$summary['active'], 'Enabled with no current blocker')
            . self::packageMetric('Needs attention', (int)$summary['attention'], 'Compatibility or license blocker')
            . self::packageMetric('Themes', (int)$summary['themes'], 'Installed visual theme packages')
            . self::packageMetric('Setup required', (int)$summary['setup'], 'Approved add-ons still using signed defaults')
            . self::packageMetric('Configured', (int)$summary['configured'], 'Explicit local choices saved')
            . '</section>'
            . self::professionalThemesContent($professionalThemes)
            . '<section class="panel" id="package-capabilities"><h2>Executable extensions</h2><p class="muted">Pro Version Only · '.($edition==='lite'?'Upgrade required.':'Experimental worker; production isolation verification required.').'</p>'
            . '<p>Executable modules are not available for browser activation. Existing bounded information extensions remain supported.</p>'
            . '<button class="button-secondary" type="button" disabled>Executable worker unavailable</button></section>'
            . '<section class="panel" id="package-install"><h2>Install signed ZIP</h2><p>Before uploading, configure a trusted publisher public key '
            . 'in the private config/trusted-publishers directory. Uploaded packages are not executed automatically.</p>'
            . '<form method="post" action="/admin/packages" enctype="multipart/form-data" class="install-form">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="action" value="install">'
            . '<label for="extension-upload">Package ZIP (max 8 MiB)</label>'
            . '<input id="extension-upload" type="file" name="package" accept=".zip,application/zip" required>'
            . '<button class="install-button" type="submit">Verify and install</button></form></section>'
            . '<section class="panel" id="package-update"><h2>Check signed update compatibility</h2>'
            . '<p>This checks a newer signed data-only ZIP against a disabled installed package. '
            . 'It does not apply, replace or execute the update.</p>'
            . '<form method="post" action="/admin/packages" enctype="multipart/form-data" class="install-form">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="action" value="preview_update">'
            . '<label for="package-update-preview">Signed update ZIP (max 8 MiB)</label>'
            . '<input id="package-update-preview" type="file" name="package" accept=".zip,application/zip" required>'
            . '<button class="button-secondary" type="submit">Check compatibility without installing</button></form></section>'
            ;
        if($preview!==null){
            $out.='<section class="panel"><h2>Apply verified data-only update</h2><p>Re-select the exact previewed ZIP. The previous signed version is retained. The package stays disabled. Compatible local choices may carry forward only when explicitly declared in the signed update; other choices reset. Panel permission always resets.</p>'
                .'<form method="post" action="/admin/packages" enctype="multipart/form-data" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="apply_update">';
            foreach(['id','type','publisher','current_version','proposed_version','archive_sha256'] as $field){
                $out.='<input type="hidden" name="'.$field.'" value="'.self::escape($preview[$field]).'">';
            }
            $out.='<label for="package-update-apply">Same signed update ZIP</label>'
                .'<input id="package-update-apply" type="file" name="package" accept=".zip,application/zip" required>'
                .'<label><input type="checkbox" name="confirm_change" value="1" required> Confirm verified version replacement</label>'
                .'<button class="button-secondary" type="submit">Apply update</button></form></section>';
        }
        $out.='<section class="panel packages-list" id="package-catalog"><div class="package-catalog-heading"><div><h2>Installed packages</h2>'
            .'<p class="muted">Find signed modules, themes, blockers, and available local configuration.</p></div>'
            .'<span class="pill pill-neutral">'.count($packages).' shown</span></div>'
            .'<form method="get" action="/admin/packages" class="package-filters" aria-label="Filter installed packages">'
            .'<label for="package-search">Search<span class="sr-only"> installed packages</span></label>'
            .'<input id="package-search" type="search" name="q" maxlength="80" value="'.self::escape($filters['q']).'" placeholder="Name, ID, publisher, version">'
            .'<label for="package-type">Type</label><select id="package-type" name="type">'
            .self::packageOptions(['all'=>'All types','module'=>'Modules','theme'=>'Themes'],$filters['type']).'</select>'
            .'<label for="package-status">Status</label><select id="package-status" name="status">'
            .self::packageOptions(['all'=>'All statuses','enabled'=>'Enabled','disabled'=>'Disabled','attention'=>'Needs attention',
                'configurable'=>'Configurable','setup'=>'Setup required','configured'=>'Configured'],$filters['status']).'</select>'
            .'<button class="button-secondary" type="submit">Apply filters</button><a href="/admin/packages#package-catalog">Clear</a></form>';
        if ($packages === []) {
            $hasFilters=$filters['q']!==''||$filters['type']!=='all'||$filters['status']!=='all';
            $out .= '<div class="package-empty"><h3>'.($hasFilters?'No matching packages':'No packages installed yet').'</h3><p>'
                .($hasFilters?'Change or clear the current filters to see other installed packages.':'The example manifests in modules/ are demonstrations, not installed extensions.')
                .'</p></div>';
        }
        foreach ($packages as $package) {
            $status = $package['enabled'] ? 'Enabled' : 'Disabled';
            $settings=$package['admin_info_settings']??null;
            $configurationState=PackageCatalog::configurationState($package);
            $configurable=$configurationState!=='none';
            $out .= '<article class="module package-card"><div class="module-head"><div><strong>' . self::escape($package['name']) . '</strong>'
                . '<small class="package-kind">'.self::escape(ucfirst($package['type'])).'</small></div><div class="package-badges">'
                . ($package['blocked']!==[]?'<span class="pill pill-warning">Needs attention</span>':'')
                . ($configurationState==='setup'?'<span class="pill pill-warning">Setup required</span>':'')
                . ($configurationState==='configured'?'<span class="pill pill-yes">Configured</span>':'')
                . '<span class="pill ' . ($package['enabled'] ? 'pill-yes' : 'pill-no') . '">' . $status . '</span></div></div>'
                . '<small>' . self::escape($package['type']) . ' · ' . self::escape($package['id'])
                . ' · v' . self::escape($package['version']) . ' · ' . self::escape($package['publisher']) . '</small>';
            if(($package['pro_guest']??false)===true){
                $out.='<p class="muted">Pro executable guest · '.(($package['pro_guest_approved']??false)?'Exact generation approved by operator':'No current execution approval').'. Production execution unavailable.</p>';
            }
            foreach ($package['blocked'] as $reason) {
                $out .= '<p class="muted">Unavailable: ' . self::escape($reason) . '</p>';
            }
            if ($package['type'] === 'theme' && $package['blocked'] === []) {
                $out .= '<p><a class="button-secondary" href="/admin/theme-preview?id=' . rawurlencode($package['id'])
                    . '">Preview signed theme without activating</a></p>';
            }
            $out .= '<form method="post" action="/admin/packages" class="package-action">'
                . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="type" value="' . self::escape($package['type']) . '">'
                . '<input type="hidden" name="id" value="' . self::escape($package['id']) . '">'
                . '<input type="hidden" name="action" value="' . ($package['enabled'] ? 'disable' : 'enable') . '">'
                . (!$package['enabled'] && is_string($package['license_sku'] ?? null)
                    ? '<label for="package-license-' . self::escape($package['id']) . '">Module license key (' . self::escape($package['license_sku']) . ')</label>'
                        . '<input type="password" id="package-license-' . self::escape($package['id']) . '" name="module_license_key" autocomplete="off" placeholder="Enter paid module key">' : '')
                . '<button class="button-secondary" type="submit"'
                . (!$package['enabled'] && array_filter($package['blocked'], static fn(string $reason):bool => $reason !== 'Paid module license is not authorized.') !== [] ? ' disabled' : '') . '>'
                . ($package['enabled'] ? 'Disable' : 'Enable') . '</button></form>';
            if(!$package['enabled']&&is_string($package['previous_version']??null)){
                $out.='<form method="post" action="/admin/packages" class="package-action">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="rollback_update">';
                foreach(['type'=>$package['type'],'id'=>$package['id'],'current_version'=>$package['version'],'previous_version'=>$package['previous_version']] as $field=>$value){
                    $out.='<input type="hidden" name="'.$field.'" value="'.self::escape($value).'">';
                }
                $out.='<label><input type="checkbox" name="confirm_change" value="1" required> Confirm restore of v'.self::escape($package['previous_version']).'</label>'
                    .'<button class="button-secondary" type="submit">Restore previous signed version</button></form>';
            }
            if(!$package['enabled']){
                $actions=is_string($package['previous_version']??null)?['retire_previous'=>'Archive previous version (ends rollback availability)']:['remove_package'=>'Remove package (retain private archive)'];
                foreach($actions as $action=>$label){
                    $out.='<form method="post" action="/admin/packages" class="package-action">'
                        .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="'.$action.'">';
                    $fields=['type'=>$package['type'],'id'=>$package['id'],'current_version'=>$package['version']];
                    if($action==='retire_previous')$fields['previous_version']=$package['previous_version'];
                    foreach($fields as $field=>$value)$out.='<input type="hidden" name="'.$field.'" value="'.self::escape($value).'">';
                    $out.='<label><input type="checkbox" name="confirm_change" value="1" required> Confirm package change; this does not cancel billing.</label>'
                        .'<button class="button-secondary" type="submit">'.self::escape($label).'</button></form>';
                }
            }
            if(is_string($package['admin_info_digest']??null)){
                $allowed=$package['admin_info_allowed']===true;
                $out.='<form method="post" action="/admin/packages" class="package-action">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="admin_info_grant">';
                foreach(['id'=>$package['id'],'current_version'=>$package['version'],'manifest_sha256'=>$package['admin_info_digest'],'allow'=>$allowed?'0':'1'] as $field=>$value){
                    $out.='<input type="hidden" name="'.$field.'" value="'.self::escape($value).'">';
                }
                $out.='<p>Administrative information panel: '.($allowed?'Allowed':'Not allowed').'. Approval applies only to this signed generation.</p>'
                    .'<label><input type="checkbox" name="confirm_change" value="1" required> Confirm panel permission change</label>'
                    .'<button class="button-secondary" type="submit">'.($allowed?'Revoke panel permission':'Allow information panel').'</button></form>';
            }
            if($configurable){
                $out.='<p class="package-action"><a class="button-secondary" href="/admin/packages/configure?id='.
                    rawurlencode((string)$package['id']).'">'.($configurationState==='configured'?'Review configuration':'Configure add-on').'</a></p>';
            }
            // A paid module may remain marked enabled after a crash during
            // a two-file license activation. Its runtime is fail-closed, but
            // operators still need a CSRF-protected way to submit a newly
            // verified key without first changing the package enable flag.
            if ($package['enabled'] && is_string($package['license_sku'] ?? null)
                && in_array('Paid module license is not authorized.', $package['blocked'], true)) {
                $out .= '<form method="post" action="/admin/packages" class="package-action">'
                    . '<input type="hidden" name="csrf" value="' . $csrf . '">'
                    . '<input type="hidden" name="type" value="module">'
                    . '<input type="hidden" name="id" value="' . self::escape($package['id']) . '">'
                    . '<input type="hidden" name="action" value="enable">'
                    . '<label for="repair-module-' . self::escape($package['id']) . '">Revalidate paid module key</label>'
                    . '<input type="password" id="repair-module-' . self::escape($package['id'])
                    . '" name="module_license_key" autocomplete="off" required placeholder="Enter authorized add-on key">'
                    . '<button class="button-secondary" type="submit">Repair paid module license</button></form>';
            }
            $out .= '</article>';
        }
        $out.='</section>';
        foreach($panels as $panel){
            $out.='<section class="panel"><p class="muted">Publisher-supplied information · '
                .self::escape($panel['id']).' · v'.self::escape($panel['version']).' · '.self::escape($panel['publisher'])
                .'</p><h2>'.self::escape($panel['title']).'</h2><dl>';
            foreach($panel['items'] as $item)$out.='<dt>'.self::escape($item['label']).'</dt><dd>'.self::escape($item['value']).'</dd>';
            $out.='</dl>';
            if(($panel['configured']??[])!==[]){
                $out.='<h3>Administrator-selected settings</h3><dl>';
                foreach($panel['configured'] as $item)$out.='<dt>'.self::escape($item['label']).'</dt><dd>'.self::escape($item['value']).'</dd>';
                $out.='</dl>';
            }
            $out.='</section>';
        }
        return $out.'<section class="notice"><p>Signed administrative information panels are supported. No uploaded PHP or JavaScript is executed. '
            .'Verified signed CSS themes can be privately previewed and rendered on the public site; general executable extensions remain unavailable.</p></section>';
    }

    /** @param list<array<string,mixed>> $themes */
    private static function professionalThemesContent(array $themes): string
    {
        $out = '<section class="panel theme-marketplace" id="professional-themes"><div class="package-catalog-heading"><div>'
            . '<p class="eyebrow">PROFESSIONAL THEMES</p><h2>Choose a visual direction</h2>'
            . '<p class="muted">Six responsive branded directions. Catalog previews are not installed themes; creator-image tools require a freshly verified publisher-signed package.</p>'
            . '</div><span class="pill pill-neutral">' . count($themes) . ' directions</span></div>'
            . '<div class="theme-market-grid">';
        foreach ($themes as $theme) {
            $id = (string)($theme['id'] ?? '');
            $state = (string)($theme['state'] ?? 'available');
            $access = (string)($theme['access'] ?? 'free');
            $customizable = ($theme['customizable'] ?? false) === true;
            $previewImages = ($theme['preview_images'] ?? false) === true;
            $stateLabel = match ($state) {
                'active' => 'Active', 'installed' => 'Installed', 'attention' => 'Needs attention',
                'update_available' => 'Update available', default => 'Source pack',
            };
            $out .= '<article class="theme-market-card theme-market-' . self::escape($id) . '">';
            if ($previewImages) {
                $base = '/admin/theme-preview-image/';
                $query = '?id=' . rawurlencode($id);
                $name = self::escape((string)$theme['name']);
                $out .= '<figure class="theme-market-previews theme-market-preview-images">'
                    .'<picture><source media="(min-width: 920px)" srcset="'.$base.'desktop'.$query.'">'
                    .'<source media="(min-width: 560px)" srcset="'.$base.'tablet'.$query.'">'
                    .'<img src="'.$base.'mobile'.$query.'" alt="Responsive installed preview of '.$name.'" loading="lazy" decoding="async"></picture>'
                    .'<a class="theme-market-background-preview" href="'.$base.'backgrounds-only'.$query.'" target="_blank" rel="noopener" aria-label="Open '.$name.' backgrounds-only preview">'
                    .'<img src="'.$base.'backgrounds-only'.$query.'" alt="" loading="lazy" decoding="async"><span>Backgrounds only</span></a>'
                    .'<figcaption>Verified signed desktop, tablet and mobile previews</figcaption></figure>'
                    .'<nav class="theme-market-preview-links" aria-label="Review exact signed preview bitmaps for '.$name.'">'
                    .'<a href="'.$base.'desktop'.$query.'" target="_blank" rel="noopener">Desktop</a>'
                    .'<a href="'.$base.'tablet'.$query.'" target="_blank" rel="noopener">Tablet</a>'
                    .'<a href="'.$base.'mobile'.$query.'" target="_blank" rel="noopener">Mobile</a>'
                    .'<a href="'.$base.'backgrounds-only'.$query.'" target="_blank" rel="noopener">Backgrounds only</a></nav>';
            } else {
                $out .= '<div class="theme-market-previews" aria-label="Responsive design direction for ' . self::escape((string)$theme['name']) . '">'
                    . '<div class="theme-market-desktop"><i></i><span></span><span></span><b></b></div>'
                    . '<div class="theme-market-mobile"><i></i><span></span><b></b></div></div>';
            }
            $out .= '<div class="theme-market-card-head"><div><h3>' . self::escape((string)$theme['name']) . '</h3>'
                . '<small>v' . self::escape((string)$theme['version']) . ' · Core ' . self::escape((string)$theme['minimum_core_version']) . '+ · Lite / Pro</small></div>'
                . '<div class="package-badges"><span class="pill ' . ($access === 'premium' ? 'pill-warning' : 'pill-yes') . '">'
                . self::escape(ucfirst($access)) . '</span><span class="pill pill-neutral">' . self::escape($stateLabel) . '</span></div></div>'
                . '<p>' . self::escape((string)$theme['description']) . '</p>'
                . '<dl class="theme-market-verification"><dt>Signed package</dt><dd>'
                . ($customizable?'Verified installed generation':($state==='available'?'Not installed':'Unavailable or needs attention'))
                . '</dd><dt>Host compatibility</dt><dd>'.(($theme['compatible']??false)?'Compatible with installed '.strtoupper((string)($theme['edition']??'')).' edition':'Not compatible with this edition')
                . '</dd><dt>Creator-image onboarding</dt><dd>'.($customizable?((int)($theme['creator_slot_count']??0)).' verified blueprint slots':'Install or repair the matching signed blueprint first').'</dd></dl><ul>';
            foreach (($theme['features'] ?? []) as $feature) {
                $out .= '<li>' . self::escape((string)$feature) . '</li>';
            }
            $out .= '</ul><p class="theme-market-layout"><strong>Desktop:</strong> '
                . self::escape(str_replace('-', ' ', (string)$theme['desktop_layout'])) . ' · <strong>Mobile:</strong> '
                . self::escape(str_replace('-', ' ', (string)$theme['mobile_layout'])) . '</p>'
                . '<div class="theme-market-actions"><a class="button-secondary" href="/admin/theme-catalog-preview?id=' . rawurlencode($id) . '">Preview desktop / mobile</a>'
                . ($customizable
                    ? '<a href="/admin/design/theme-slots?theme='.rawurlencode($id).'&amp;onboarding=creator-images&amp;preview_cutouts=with">Preview with creator cutouts</a>'
                        .'<a href="/admin/design/theme-slots?theme='.rawurlencode($id).'&amp;onboarding=creator-images&amp;preview_cutouts=without">Preview backgrounds only</a>'
                        .'<a class="install-button" href="/admin/design/theme-slots/creator-wizard?theme='.rawurlencode($id).'">Replace Creator Images</a>'
                    : ($state === 'available'
                    ? '<a href="#package-install">Install a publisher-signed ZIP</a>'
                    : '<a href="#package-catalog">Open signed activation &amp; rollback controls</a>'))
                . '</div></article>';
        }
        return $out . '</div><div class="notice"><strong>Customization safety:</strong> Theme activation selects the freshly verified bounded public presentation. Only a separately confirmed immutable customization snapshot can add creator images to its fixed roles; private drafts and demo cutouts never render publicly. Saved Design Studio text, layouts, navigation, palettes and private assets remain in their existing records. Updates retain one signed rollback generation; rollback stays disabled until explicitly reactivated.</div></section>';
    }

    /** @param list<array<string,mixed>> $packages @param list<string> $capabilities @return list<array<string,mixed>> */
    private static function themeMarketplace(PackageStore $store,array $packages,string $edition,array $capabilities):array
    {
        $themes=ProfessionalThemeCatalog::marketplace($packages,$edition);
        foreach ($themes as &$theme) {
            $theme['edition']=$edition;$theme['customizable']=false;$theme['creator_slot_count']=0;$theme['preview_images']=false;
            if (($theme['compatible']??false)!==true||($theme['state']??null)==='attention') continue;
            $verified=$store->previewableThemeGeneration((string)$theme['id'],$edition,$capabilities);
            if ($verified===null) continue;
            try {
                $metadata=ThemePackageMetadata::fromManifest($verified['manifest']);
                $theme['preview_images']=isset($metadata['previews'])&&is_array($metadata['previews']);
            } catch (Throwable) {
                $theme['preview_images']=false;
            }
            if ($verified['blueprint']===[]) continue;
            $progress=ThemeCreatorOnboarding::progress($verified['blueprint']);
            $theme['customizable']=true;$theme['creator_slot_count']=$progress['total'];
        }
        unset($theme);
        return $themes;
    }

    /** @param array<string,mixed> $package */
    private static function packageConfigurationContent(string $edition, array $package): string
    {
        $settings=$package['admin_info_settings'];
        $state=PackageCatalog::configurationState($package);
        $csrf=self::escape(AdminSession::csrf());
        $id=self::escape((string)$package['id']);
        $html='<div class="admin-heading"><div><p class="eyebrow">ADD-ON CONFIGURATION</p><h1>'.
            self::escape((string)$package['name']).'</h1><p class="muted">'.self::escape(strtoupper($edition)).
            ' edition · '.self::escape((string)$package['publisher']).' · v'.self::escape((string)$package['version']).
            '</p></div><a class="button-secondary" href="/admin/packages#package-catalog">Back to add-ons</a></div>';
        if($state==='configured'){
            $html.='<div class="panel" role="status"><strong>Current configuration is saved.</strong> The choices are bound to this exact signed add-on generation.</div>';
        }
        $html.='<section class="package-config-steps" aria-label="Configuration progress">'
            .self::configurationStep('1','Signed generation','Verified publisher, version and manifest identity','complete')
            .self::configurationStep('2','Local choices',$state==='configured'?'Explicit choices saved':'Signed defaults active until you save','current')
            .self::configurationStep('3','Runtime checks','Edition, license and dependencies rechecked whenever used','complete')
            .'</section>'
            .'<section class="panel package-config-workspace"><div><p class="eyebrow">SAFE LOCAL SETTINGS</p><h2>Choose add-on behavior</h2>'
            .'<p>Only publisher-declared choices are accepted. This screen cannot store passwords, API keys, payment settings, URLs, scripts or free-form commands.</p></div>'
            .'<form method="post" action="/admin/packages" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'">'
            .'<input type="hidden" name="action" value="admin_info_settings">'
            .'<input type="hidden" name="configuration_return" value="'.$id.'">';
        foreach([
            'id'=>$package['id'],
            'current_version'=>$package['version'],
            'manifest_sha256'=>$package['admin_info_digest'],
            'settings_revision'=>$settings['revision'],
        ] as $field=>$value){
            $html.='<input type="hidden" name="'.$field.'" value="'.self::escape((string)$value).'">';
        }
        foreach($settings['schema'] as $key=>$field){
            $control='extension-setting-'.$package['id'].'-'.$key;
            $html.='<label for="'.self::escape($control).'">'.self::escape((string)$field['label']).'</label>'
                .'<select id="'.self::escape($control).'" name="settings['.self::escape((string)$key).']">';
            foreach($field['choices'] as $choice){
                $html.='<option value="'.self::escape((string)$choice).'"'
                    .($choice===$settings['values'][$key]?' selected':'').'>'.self::escape((string)$choice).'</option>';
            }
            $html.='</select>';
        }
        $html.='<label class="package-config-confirm"><input type="checkbox" name="confirm_change" value="1" required> '
            .'Confirm these nonsecret choices for the current signed generation</label>'
            .'<button class="install-button" type="submit">Save add-on configuration</button></form></section>'
            .'<section class="notice"><h2>Security boundary</h2><p>Configuration remains private and local. Updating, rolling back, disabling or replacing the signed generation rechecks or clears these choices according to its signed migration contract. No provider is contacted and no commercial acceptance gate is closed.</p></section>';
        return $html;
    }

    private static function configurationStep(string $number,string $label,string $detail,string $state):string
    {
        return '<article class="package-config-step package-config-step-'.self::escape($state).'"><span>'.
            self::escape($number).'</span><div><strong>'.self::escape($label).'</strong><small>'.
            self::escape($detail).'</small></div></article>';
    }

    private static function packageMetric(string $label, int $value, string $detail): string
    {
        return '<article class="package-metric"><span>'.self::escape($label).'</span><strong>'.$value.'</strong><small>'
            .self::escape($detail).'</small></article>';
    }

    /** @param array<string,string> $options */
    private static function packageOptions(array $options, string $selected): string
    {
        $html='';
        foreach($options as $value=>$label){
            $html.='<option value="'.self::escape($value).'"'.($value===$selected?' selected':'').'>'.self::escape($label).'</option>';
        }
        return $html;
    }

    private function error(int $status, string $heading, string $message): void
    {
        http_response_code($status);
        $this->page($heading, '<section class="notice"><h1>' . self::escape($heading) . '</h1><p>' . self::escape($message) . '</p></section>');
    }

    private function methodNotAllowed(string $allowed): void
    {
        header('Allow: ' . $allowed);
        $this->error(405, 'Method not allowed', 'This request method is not supported.');
    }

    private function redirect(string $path, int $code = 303): void
    {
        header('Location: ' . $path, true, $code);
    }

    private function page(string $title, string $content): void
    {
        // Guest/error pages must never assume an authenticated administrator.
        if (AdminSession::authenticatedId() === null) {
            echo Layout::guest($title, $content);
            return;
        }
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/admin'), PHP_URL_PATH);
        echo Layout::admin($title, $content, is_string($path) ? $path : '/admin', AdminSession::csrf(), (new LicenseManager($this->root))->config()['edition'] ?? 'unknown');
    }

    private static function escape(string $input): string
    {
        return htmlspecialchars($input, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
