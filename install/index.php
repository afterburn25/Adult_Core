<?php

declare(strict_types=1);

// Included ONLY by public/index.php while InstallationGate::SETUP_REQUIRED.
use AdultCore\Capability\HostInspector;
use AdultCore\Database\Schema;
use AdultCore\Edition\EditionSelector;
use AdultCore\Installer\InstallationGate;
use AdultCore\Installer\InstallInput;
use AdultCore\Installer\InstallRateLimiter;
use AdultCore\Installer\InstallService;
use AdultCore\Module\ModuleCompatibility;
use AdultCore\Support\ManifestLoader;

// This credential-bearing installer must not be cached or indexed.
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

function html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$root = dirname(__DIR__);
$host = new HostInspector($root);
$report = $host->inspect($_SERVER['DOCUMENT_ROOT'] ?? null);
$choice = (new EditionSelector($root . '/config/editions'))->select($report['capabilities']);
$licenseTransportReady = in_array(HostInspector::LICENSE_HTTPS, $report['capabilities'], true);
$edition = $choice['missing_lite'] === [] && $licenseTransportReady ? 'lite' : null; // Host readiness only.
$modules = [];
$compatibility = new ModuleCompatibility();
foreach (glob($root . '/modules/*/module.json') ?: [] as $manifestPath) {
    try {
        $module = ManifestLoader::load($manifestPath);
        $module['reasons'] = $compatibility->blockedReasons($module, 'lite', $report['capabilities']);
        $modules[] = $module;
    } catch (Throwable) {
        $modules[] = ['id' => basename(dirname($manifestPath)), 'name' => 'Invalid module', 'reasons' => ['Manifest is invalid.']];
    }
}

$remote = $_SERVER['REMOTE_ADDR'] ?? '';
$https = isset($_SERVER['HTTPS']) && in_array(strtolower((string) $_SERVER['HTTPS']), ['on', '1'], true);
$secureRequest = InstallInput::secureRequest($_SERVER);
// The signed source archive deliberately excludes runtime storage. Only
// offer creation when that is the sole missing requirement on a fresh site.
$storage = $root . '/storage';
$canPrepareStorage = $secureRequest && $licenseTransportReady
    && $choice['missing_lite'] === ['storage_writable']
    && !is_link($storage) && !file_exists($storage)
    && (new InstallationGate($root))->status() === InstallationGate::SETUP_REQUIRED;
$errorMessage = null;
$success = false;
$defaultDomain = (string) (parse_url('http://' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST) ?: '');
$formValues = InstallInput::safeBrowserValues($_POST, $defaultDomain);

if (!extension_loaded('session')) {
    $errorMessage = 'PHP sessions are required for the installer.';
} else {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('adultcore_install');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $https,
        'samesite' => 'Strict',
        'path' => '/install/',
    ]);
    if (!session_start()) {
        $errorMessage = 'Cannot initialize installer session.';
    } else {
        if (!is_string($_SESSION['csrf'] ?? null)) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $submittedToken = $_POST['csrf'] ?? null;
            if (!$secureRequest) {
                $errorMessage = 'HTTPS is required to submit database and administrator credentials.';
            } elseif (!is_string($submittedToken) || !hash_equals($_SESSION['csrf'], $submittedToken)) {
                $errorMessage = 'Installer session expired or security token invalid. Reload and try again.';
            } elseif (array_key_exists('prepare_storage', $_POST)) {
                // Only create a fixed, absent sibling of public/. Never follow,
                // repair, remove or change permissions on an existing path.
                if (!$canPrepareStorage || $_POST['prepare_storage'] !== '1'
                    || count($_POST) !== 2 || $_FILES !== []) {
                    $errorMessage = 'Storage preparation is unavailable. Reload the installer to review the host checks.';
                } else {
                    $created = @mkdir($storage, 0700);
                    clearstatcache(true, $storage);
                    $info = @lstat($storage);
                    if ($created && is_array($info) && ($info['mode'] & 0170000) === 0040000
                        && ($info['mode'] & 07777) === 0700
                        && realpath($storage) === $storage && is_writable($storage)) {
                        unset($_SESSION['csrf']);
                        header('Location: /install/', true, 303);
                        exit;
                    }
                    $errorMessage = 'Could not create private storage. In your hosting file manager, create storage next to public with owner-only permissions (0700).';
                }
            } elseif ($edition === null) {
                $errorMessage = 'The server does not meet the Lite requirements.';
            } else {
                try {
                    (new InstallRateLimiter($root . '/storage'))->consume(is_string($remote) ? $remote : 'unknown');
                    $input = InstallInput::validate($_POST);
                    InstallInput::assertRequestHost($input['license_domain'], (string) ($_SERVER['HTTP_HOST'] ?? ''));
                    (new InstallService($root))->install($input);
                    unset($_SESSION['csrf']);
                    session_destroy();
                    $success = true;
                    header('Location: /install/', true, 303);
                    exit;
                } catch (InvalidArgumentException $exception) {
                    $errorMessage = $exception->getMessage();
                } catch (RuntimeException $exception) {
                    // Safe, constant errors for known operator actions; no secrets.
                    $message = $exception->getMessage();
                    if (str_starts_with($message, 'Too many installation attempts')
                        || $message === Schema::DATABASE_NOT_EMPTY
                        || str_starts_with($message, 'Installation already running')
                        || str_starts_with($message, 'Installation files already exist')) {
                        $errorMessage = $message;
                    } elseif (str_contains($message, 'Cajun Web Pro') || str_contains($message, 'License not authorized') || str_contains($message, 'capabilities:')) {
                        $errorMessage = $message;
                    } else {
                        $errorMessage = 'Installation failed. Review database access, empty schema and server permissions.';
                    }
                    (new InstallService($root))->audit('install_failed_' . basename(str_replace('\\', '/', get_class($exception))), $edition);
                } catch (Throwable $exception) {
                    // Do not expose PDO exception text (could include host, username or SQL).
                    $errorMessage = 'Installation failed. Check the database credentials, permissions and PHP PDO MySQL support.';
                    (new InstallService($root))->audit('install_failed_' . basename(str_replace('\\', '/', get_class($exception))), $edition);
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Adult Core | Installation Wizard</title>
    <link rel="stylesheet" href="/assets/style.css">
    <script src="/assets/install-wizard.js" defer></script>
</head>
<body>
<div class="shell">
    <header class="topbar"><div class="mark">AC</div><span>Adult Core</span><span class="version">Milestone 2 · Installation Wizard</span></header>
    <main>
        <p class="eyebrow">SELF-HOSTED · ONE CORE · TWO EDITIONS</p>
        <h1>Install Adult Core</h1>
        <p class="intro">Your Cajun Web Pro license key selects Lite or Pro; we verify that this server meets its requirements before creating a fresh MySQL database. The website and admin remain locked until you delete the <code>install/</code> folder after setup.</p>
        <section class="edition">
            <div>
                <div class="muted small">LICENSE-SELECTED EDITION · HOST CAPABILITY CHECK</div>
                <h2><?= $edition === null ? 'Installation blocked' : 'Lite hosting requirements passed' ?></h2>
                <p><?= $edition === null ? 'Resolve the failed server requirements below.' : 'Your license key determines which edition is installed. Pro keys additionally require a verified Pro agent and background worker capability.' ?></p>
            </div>
            <div class="pill <?= $edition === null ? 'pill-no' : 'pill-yes' ?>"><?= $edition === null ? 'BLOCKED' : 'ELIGIBLE' ?></div>
        </section>
        <?php if ($errorMessage !== null): ?>
            <section class="alert-error" role="alert"><strong>Installation not completed</strong><p><?= html($errorMessage) ?></p></section>
        <?php endif; ?>
        <div class="columns">
            <section class="panel">
                <h2>1. Server requirements</h2>
                <p class="muted">Determined by capabilities, not hosting company or server name.</p>
                <div class="checklist">
                    <?php foreach ($report['checks'] as $check): ?>
                        <div class="check"><span class="symbol <?= $check['pass'] ? 'good' : 'bad' ?>"><?= $check['pass'] ? '✓' : '×' ?></span><div><strong><?= html($check['name']) ?></strong><small><?= html($check['detail']) ?></small></div></div>
                    <?php endforeach; ?>
                    <div class="check"><span class="symbol <?= $secureRequest ? 'good' : 'bad' ?>"><?= $secureRequest ? '✓' : '×' ?></span><div><strong>Secure installation connection</strong><small>HTTPS required for real domains (HTTP only on loopback PHP development server).</small></div></div>
                </div>
            </section>
            <section class="panel install-workspace">
                <h2>2. Guided website setup</h2>
                <p class="muted">Five short steps prepare a fresh installation. Your entries stay on this server and are submitted only when you confirm the review.</p>
                <?php if ($edition !== null && $secureRequest && $errorMessage !== 'Cannot initialize installer session.'): ?>
                    <form method="post" action="/install/" autocomplete="off" class="install-form install-wizard" data-install-wizard>
                        <input type="hidden" name="csrf" value="<?= html((string) ($_SESSION['csrf'] ?? '')) ?>">
                        <ol class="install-progress" aria-label="Installation progress">
                            <?php foreach (['License', 'Website', 'Database', 'Administrator', 'Review'] as $index => $label): ?>
                                <li><button type="button" data-install-step-tab="<?= $index ?>" <?= $index === 0 ? 'aria-current="step"' : '' ?>><span><?= $index + 1 ?></span><?= html($label) ?></button></li>
                            <?php endforeach; ?>
                        </ol>

                        <fieldset class="install-step" data-install-step="0">
                            <legend><span>Step 1 of 5</span> Activate your license</legend>
                            <p class="muted">Enter the Cajun Web Pro key issued for this hostname. The verified key selects Lite or Pro and its billing term automatically.</p>
                            <details class="install-help"><summary>Where do I find these details?</summary><p>Copy the Adult_Core key and registered domain from your Cajun Web Pro software customer portal. Enter only the hostname, without <code>https://</code>, a port, or a path.</p></details>
                            <label for="license_key">Adult_Core license key</label>
                            <input id="license_key" name="license_key" type="password" minlength="8" maxlength="255" required autocomplete="off" spellcheck="false" placeholder="Enter your Cajun Web Pro license key">
                            <label for="license_domain">Registered license domain</label>
                            <input id="license_domain" name="license_domain" type="text" required maxlength="253" spellcheck="false" autocomplete="url" value="<?= html($formValues['license_domain']) ?>" placeholder="example.com" data-review-label="License domain">
                            <div class="install-step-actions"><span></span><button class="button-secondary" type="button" data-install-next>Continue to website</button></div>
                        </fieldset>

                        <fieldset class="install-step" data-install-step="1">
                            <legend><span>Step 2 of 5</span> Name your website</legend>
                            <p class="muted">This name appears in the public site and administrator workspace. You can change it later.</p>
                            <label for="site_name">Website name</label>
                            <input id="site_name" name="site_name" type="text" minlength="2" maxlength="120" required value="<?= html($formValues['site_name']) ?>" placeholder="My Private Membership Site" data-review-label="Website">
                            <div class="install-step-actions"><button class="button-secondary" type="button" data-install-prev>Back</button><button class="button-secondary" type="button" data-install-next>Continue to database</button></div>
                        </fieldset>

                        <fieldset class="install-step" data-install-step="2">
                            <legend><span>Step 3 of 5</span> Connect a fresh database</legend>
                            <p class="muted">Create an empty MySQL or MariaDB database and a user with access to it in your hosting control panel before continuing.</p>
                            <details class="install-help"><summary>Shared hosting and cPanel guidance</summary><p>In cPanel, open MySQL Databases, create the database and user, then add the user to the database with all privileges. Hosting providers often prefix both names with your account name. The database host is usually <code>localhost</code>.</p></details>
                            <div class="form-grid"><div><label for="db_host">Database host</label><input id="db_host" name="db_host" type="text" maxlength="253" value="<?= html($formValues['db_host']) ?>" required data-review-label="Database host"></div><div><label for="db_port">Port</label><input id="db_port" name="db_port" type="number" min="1" max="65535" value="<?= html($formValues['db_port']) ?>" required data-review-label="Database port"></div></div>
                            <label for="db_name">Database name</label><input id="db_name" name="db_name" type="text" maxlength="64" required value="<?= html($formValues['db_name']) ?>" placeholder="cpanel_dbname" data-review-label="Database name">
                            <label for="db_user">Database username</label><input id="db_user" name="db_user" type="text" maxlength="128" required value="<?= html($formValues['db_user']) ?>" placeholder="cpanel_dbuser" data-review-label="Database user">
                            <label for="db_password">Database password</label><input id="db_password" name="db_password" type="password" maxlength="1024" required autocomplete="new-password">
                            <p class="muted form-note">Passwords are never displayed in the review or repopulated after an error.</p>
                            <div class="install-step-actions"><button class="button-secondary" type="button" data-install-prev>Back</button><button class="button-secondary" type="button" data-install-next>Continue to administrator</button></div>
                        </fieldset>

                        <fieldset class="install-step" data-install-step="3">
                            <legend><span>Step 4 of 5</span> Create the administrator</legend>
                            <p class="muted">Use an email address you control and a unique password of 12–72 characters.</p>
                            <details class="install-help"><summary>Administrator security checklist</summary><p>Use a password manager to generate a unique password. After setup, sign in through <code>/admin</code> and complete the available account security settings before inviting staff.</p></details>
                            <label for="admin_email">Administrator email</label><input id="admin_email" name="admin_email" type="email" maxlength="190" required value="<?= html($formValues['admin_email']) ?>" data-review-label="Administrator">
                            <label for="admin_password">Administrator password (12–72 characters)</label><input id="admin_password" name="admin_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password">
                            <label for="admin_password_confirm">Confirm administrator password</label><input id="admin_password_confirm" name="admin_password_confirm" type="password" minlength="12" maxlength="72" required autocomplete="new-password">
                            <div class="install-step-actions"><button class="button-secondary" type="button" data-install-prev>Back</button><button class="button-secondary" type="button" data-install-next>Review installation</button></div>
                        </fieldset>

                        <fieldset class="install-step" data-install-step="4">
                            <legend><span>Step 5 of 5</span> Review and install</legend>
                            <p class="muted">Confirm the non-secret settings below. License and database credentials are validated only after you start installation.</p>
                            <dl class="install-review" data-install-review>
                                <?php foreach (['license_domain' => 'License domain', 'site_name' => 'Website', 'db_host' => 'Database host', 'db_port' => 'Database port', 'db_name' => 'Database name', 'db_user' => 'Database user', 'admin_email' => 'Administrator'] as $field => $label): ?>
                                    <div><dt><?= html($label) ?></dt><dd data-review-value="<?= html($field) ?>"><?= html($formValues[$field] !== '' ? $formValues[$field] : 'Not entered') ?></dd></div>
                                <?php endforeach; ?>
                                <div><dt>Secrets</dt><dd>Provided securely · never displayed</dd></div>
                            </dl>
                            <div class="install-confirmation"><strong>What happens next</strong><p>Adult Core verifies the license and host, connects to the empty database, runs migrations, creates the administrator, and writes signed installation state. It never overwrites an existing Adult Core database.</p></div>
                            <div class="install-step-actions"><button class="button-secondary" type="button" data-install-prev>Back</button><button class="install-button" type="submit">Validate license and install</button></div>
                            <p class="muted form-note">After success, delete the <code>install/</code> directory using File Manager or SSH. Until then, the website and admin stay safely locked.</p>
                        </fieldset>
                    </form>
                <?php elseif ($canPrepareStorage && session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['csrf'])): ?>
                    <form method="post" action="/install/" class="install-form" data-prepare-storage>
                        <input type="hidden" name="csrf" value="<?= html((string) $_SESSION['csrf']) ?>">
                        <input type="hidden" name="prepare_storage" value="1">
                        <h3>Prepare private storage</h3>
                        <p>Adult Core needs a private <code>storage/</code> folder next to <code>public/</code> for installation records and protected files.</p>
                        <button class="install-button" type="submit">Create private storage</button>
                        <p class="muted">If your host restricts folder creation, use File Manager to create this folder with permissions 0700, then reload this page.</p>
                    </form>
                <?php else: ?>
                    <p class="muted">Installation is disabled until server and HTTPS requirements pass.</p>
                <?php endif; ?>
            </section>
        </div>
        <section class="notice">
            <h2>3. Add-on compatibility preview</h2>
            <div class="columns">
                <?php foreach ($modules as $module): ?>
                    <?php $allowed = $module['reasons'] === []; ?>
                    <div class="module"><div class="module-head"><strong><?= html((string) ($module['name'] ?? 'Unknown')) ?></strong><span class="pill <?= $allowed ? 'pill-yes' : 'pill-no' ?>"><?= $allowed ? 'COMPATIBLE' : 'BLOCKED' ?></span></div>
                        <?php if (!$allowed): ?><ul><?php foreach ($module['reasons'] as $reason): ?><li><?= html($reason) ?></li><?php endforeach; ?></ul><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <p>Compatibility preview below assumes Lite; the licensed edition and verified host capabilities are enforced during setup. This is a development build, not a live membership website. A working site/admin runtime and production payment/content moderation features are still to come.</p>
        </section>
    </main>
    <footer>Adult Core · Milestone 2 · Installation code outside the public document root</footer>
</div>
</body>
</html>
