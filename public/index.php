<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Installer\InstallationGate;
use AdultCore\Http\AdminController;
use AdultCore\Release\SourceHttpRequestLock;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; media-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$root = dirname(__DIR__);
$gate = new InstallationGate($root);
// The installer and invalid/recovery states retain their existing access
// behavior. Only a READY installed site may enter source maintenance, so
// acquire the lifetime reader lock only for READY dynamic requests.
$initialState = $gate->status();
if ($initialState === InstallationGate::READY) {
    try {
        $activeHttpRequestLock = SourceHttpRequestLock::enter($root);
    } catch (\RuntimeException) {
        http_response_code(503);
        header('Retry-After: 30');
        $heading = 'Source maintenance in progress';
        $message = 'The website is temporarily unavailable while its server operator prepares maintenance. Please try again shortly.';
        require $root . '/src/Installer/LockedScreen.php';
        exit;
    }
}
// Reevaluate after acquiring the shared lock: maintenance might have begun
// between the initial READY check and request-lock acquisition.
$state = $gate->status();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rtrim($path, '/') : '/';
$path = $path === '' ? '/' : $path;

if ($state === InstallationGate::SETUP_REQUIRED) {
    if ($path === '/install') {
        // The install directory is not web-exposed. Only the front controller
        // may include the installer page, and only before completion.
        require $root . '/install/index.php';
        exit;
    }
    header('Location: /install/', true, 302);
    exit;
}

// This gate is evaluated BEFORE any application/admin route, including /install.
if ($state !== InstallationGate::READY) {
    http_response_code(503);
    header('Retry-After: '.(in_array($state, [InstallationGate::BACKUP_MAINTENANCE, InstallationGate::SOURCE_UPDATE_MAINTENANCE], true) ? '300' : '3600'));
    $messages = [
        InstallationGate::CLEANUP_REQUIRED => [
            'Installation cleanup required',
            'Installation has been marked complete, but the install/ directory still exists. Delete the entire install/ directory from the project root using your hosting File Manager or SSH. The site and /admin remain locked until it is gone.',
        ],
        InstallationGate::INSTALLER_MISSING => [
            'Installer missing',
            'Installation is not complete and install/ is missing. Restore the install/ directory from the matching release package. The site and /admin remain locked.',
        ],
        InstallationGate::SOURCE_UPDATE_MAINTENANCE => [
            'Source update maintenance',
            'The independently hosted website is temporarily unavailable while a server operator performs source maintenance. Existing customer data remains private. Contact the operator if maintenance persists.',
        ],
        InstallationGate::BACKUP_MAINTENANCE => [
            'Backup maintenance',
            'The website is temporarily unavailable while an administrator creates a secure backup. Try again after maintenance is complete.',
        ],
        InstallationGate::EDITION_UPGRADE_PENDING => [
            'Edition upgrade recovery required',
            'A Lite-to-Pro upgrade was interrupted. The website is locked to protect existing data. Use SSH or the hosting terminal to run php scripts/recover-edition-upgrade.php --rollback, then review the verified Lite installation before retrying.',
        ],
        InstallationGate::LICENSE_UPDATE_PENDING => [
            'License update recovery required',
            'A license replacement was interrupted. All website and administrator access is locked until an operator runs php scripts/recover-license-update.php --rollback from the server terminal and reviews the restored license.',
        ],
        InstallationGate::INVALID_STATE => [
            'Installation state invalid',
            'Installation state or private configuration is missing, unsigned or invalid. Access remains locked. Restore a trusted backup and do not delete files to bypass installation.',
        ],
    ];
    [$heading, $message] = $messages[$state] ?? ['Unavailable', 'The site is not ready.'];
    require $root . '/src/Installer/LockedScreen.php';
    exit;
}

if ($path === '/install') {
    http_response_code(404);
    $heading = 'Installer removed';
    $message = 'The installer is no longer available.';
    require $root . '/src/Installer/LockedScreen.php';
    exit;
}

// Cajun Web Pro is the single license authority for Adult_Core. An installed
// site with a missing, revoked, wrong-domain or stale-unverified license stays
// inaccessible. Sign-in and recovery have their own authorization checks and
// must not trigger an issuer request before those checks run.
if (!in_array($path, ['/admin/login', '/admin/logout', '/admin/mfa', '/admin/recover', '/admin/recover/reset', '/admin/license', '/admin/upgrade'], true)
    && (new \AdultCore\Licensing\LicenseManager($root))->status() !== 'valid') {
    http_response_code(503);
    header('Retry-After: 1800');
    $heading = 'Adult_Core license authorization required';
    $message = 'The Cajun Web Pro license for this installation is missing, deactivated, registered for another hostname, or could not be validated within the permitted temporary-outage window. All site and workspace features stay locked. A site administrator can sign in and update the license at /admin/license.';
    require $root . '/src/Installer/LockedScreen.php';
    exit;
}

// Preview artwork is public only while both its CMS page and the explicit
// owner-published teaser snapshot still reference the approved design asset.
if (in_array($path,['/sitemap.xml','/robots.txt'],true)) {
    (new \AdultCore\Http\PublicDiscoveryController($root))->handle(
        $path,(string)($_SERVER['REQUEST_METHOD']??'GET')
    );
    exit;
}

if (str_starts_with($path,'/public-teaser-asset/')) {
    (new \AdultCore\Http\PublicTeaserAssetController($root))->handle(
        $path,(string)($_SERVER['REQUEST_METHOD']??'GET')
    );
    exit;
}

// Catalog preview artwork is public only while the exact page, immutable
// snapshot entry, approved design row and retained bytes remain coherent.
if (str_starts_with($path,'/public-catalog-asset/')) {
    (new \AdultCore\Http\PublicCatalogAssetController($root))->handle(
        $path,(string)($_SERVER['REQUEST_METHOD']??'GET')
    );
    exit;
}

// Shared decorative assets are independently authorized for their global region.
if (preg_match('#^/design/global-asset/(header|footer)/([1-9][0-9]{0,17})$#D', $path, $globalAssetMatch)===1) {
    if (!in_array(($_SERVER['REQUEST_METHOD']??'GET'),['GET','HEAD'],true)) {
        header('Allow: GET, HEAD'); http_response_code(405); exit;
    }
    try {
        $pdo=\AdultCore\Database\Connection::open($root);
        $asset=(new \AdultCore\Design\GlobalVisualLayouts($pdo))->publicAsset($globalAssetMatch[1],(int)$globalAssetMatch[2]);
        if ($asset===null) { http_response_code(404); exit; }
        (new \AdultCore\Design\DesignImages($root,$pdo))->serve($asset);
    } catch (Throwable) { http_response_code(503); }
    exit;
}

// Page-scoped decorative assets are available only while the exact page and layout are published.
if (preg_match('#^/design/page-asset/([1-9][0-9]{0,17})/([1-9][0-9]{0,17})$#D', $path, $pageAssetMatch)===1) {
    if (!in_array(($_SERVER['REQUEST_METHOD']??'GET'),['GET','HEAD'],true)) {
        header('Allow: GET, HEAD'); http_response_code(405); exit;
    }
    try {
        $pdo=\AdultCore\Database\Connection::open($root);
        $asset=(new \AdultCore\Design\PageVisualLayouts($pdo))->publicAsset((int)$pageAssetMatch[1],(int)$pageAssetMatch[2]);
        if ($asset===null) { http_response_code(404); exit; }
        (new \AdultCore\Design\DesignImages($root,$pdo))->serve($asset);
    } catch (Throwable) { http_response_code(503); }
    exit;
}

// Built-in layout palette and explicitly public-safe decorative assets only.
if ($path === '/design.css' || preg_match('#^/design/asset/([1-9][0-9]{0,18})$#D', $path, $designMatch) === 1) {
    if (!in_array(($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET','HEAD'], true)) {
        header('Allow: GET, HEAD'); http_response_code(405); exit;
    }
    try {
        $pdo = \AdultCore\Database\Connection::open($root);
        $q = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([\AdultCore\Design\DesignSchema::VERSION]);
        if ((int)$q->fetchColumn() === 0) { http_response_code(404); exit; }
        $repo = new \AdultCore\Design\DesignRepository($pdo);
        if ($path === '/design.css') {
            $current = $repo->current();
            $accent = (string)($current['accent_color'] ?? '#d9ae75');
            if (preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) !== 1) { http_response_code(404); exit; }
            $placement = \AdultCore\Design\CutoutPlacement::defaults();
            try {
                $placement = \AdultCore\Design\CutoutPlacement::validate(
                    (string)($current['cutout_x'] ?? ''),
                    (string)($current['cutout_y'] ?? ''),
                    (string)($current['cutout_width'] ?? '')
                );
            } catch (RuntimeException) { /* Retain safe defaults if an older record is malformed. */ }
            header('Content-Type: text/css; charset=UTF-8');
            header('Cache-Control: no-store');
            echo '.public-site{--design-accent:' . $accent
                . ';--cutout-x:' . $placement['cutout_x'] . '%'
                . ';--cutout-y:' . $placement['cutout_y'] . '%'
                . ';--cutout-width:' . $placement['cutout_width'] . '%}';
            // Custom colors come from the currently published snapshot only.
            $snapshot=null;
            if (array_key_exists('layout_page',$_GET)) {
                $raw=$_GET['layout_page'];
                $pageId=is_string($raw)?filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
                if (is_int($pageId)) $snapshot=(new \AdultCore\Design\PageVisualLayouts($pdo))->snapshot($pageId);
            } elseif ((new \AdultCore\Website\PageRepository($pdo))->published('home')!==null) {
                $snapshot=(new \AdultCore\Design\VisualLayoutPublication($pdo))->snapshot();
            }
            if ($snapshot!==null) echo "\n".\AdultCore\Design\VisualLayoutRenderer::colorsCss($snapshot['layout']);
            $global=new \AdultCore\Design\GlobalVisualLayouts($pdo);
            foreach (\AdultCore\Design\GlobalVisualLayouts::REGIONS as $region) {
                $shared=$global->snapshot($region);
                if ($shared!==null) echo "\n".\AdultCore\Design\VisualLayoutRenderer::colorsCss($shared['layout']);
            }
            echo "\n".\AdultCore\Design\GlobalTextStyles::css((new \AdultCore\Design\GlobalTextStyles($pdo))->published());
            echo "\n".\AdultCore\Design\GlobalColors::css((new \AdultCore\Design\GlobalColors($pdo))->published());
        } else {
            $asset = $repo->publicAsset((int)$designMatch[1]);
            if ($asset === null) { http_response_code(404); exit; }
            (new \AdultCore\Design\DesignImages($root,$pdo))->serve($asset);
        }
    } catch (Throwable) { http_response_code(503); }
    exit;
}

// Active themes expose only fixed logical artwork keys resolved from a freshly
// reverified signed blueprint. Callers never supply package paths.
if (str_starts_with($path, '/theme-asset/')) {
    (new \AdultCore\Http\ThemeAssetController($root))->handle(
        $path, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    exit;
}

// Published local creator cutouts are delivered only when the exact signed
// slot role, active theme and immutable publication snapshot still authorize
// the public-safe design asset. No caller path or package filename is used.
if (str_starts_with($path, '/theme-public-asset/')) {
    (new \AdultCore\Http\ThemePublicAssetController($root))->handle(
        $path, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    exit;
}

// Placement values are normalized bounded data from the signed blueprint or
// immutable publication snapshot. Publisher CSS never enters credential UI.
if ($path === '/theme-public.css') {
    (new \AdultCore\Http\ThemePublicStyleController($root))->handle(
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    exit;
}

// Active themes expose only signed CSS and signed logical artwork assets;
// every other package file stays private.
if ($path === '/theme.css') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit;
    }
    try {
        $installed = json_decode((string) file_get_contents($root . '/storage/install-state.json'), true, 8, JSON_THROW_ON_ERROR);
        $edition = $installed['edition'] ?? null;
        if (!in_array($edition, ['lite', 'pro'], true)) {
            throw new RuntimeException('Unknown edition.');
        }
        $capabilities = (new \AdultCore\Capability\HostInspector($root))->inspect($_SERVER['DOCUMENT_ROOT'] ?? null)['capabilities'];
        $css = (new \AdultCore\Theme\ThemeAssets($root))->css($edition, $capabilities);
        if ($css === null) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: text/css; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $css;
    } catch (Throwable) {
        http_response_code(503);
    }
    exit;
}

// All administrator routes are served through a single authenticated controller.
// The cleanup/installation gate above is never bypassed.
if ($path === '/admin' || str_starts_with($path, '/admin/')) {
    $purchaseProvider=\AdultCore\Billing\PurchaseDeliveryPolicy::approvedProvider($root);
    (new AdminController($root,$purchaseProvider!==null))->handle(
        $path,(string)($_SERVER['REQUEST_METHOD']??'GET'),$activeHttpRequestLock ?? null
    );
    exit;
}

// Provider assertions never bypass the installation gate and are disabled by default.
if ($path === '/webhooks/verification') {
    (new \AdultCore\Http\VerificationWebhookController($root))->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}

// Exact-byte malware scan decisions are disabled until a private contracted
// scanner adapter is configured. They never approve or publish media alone.
if ($path === '/webhooks/media-scan') {
    (new \AdultCore\Http\MediaScanWebhookController($root))->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}
if ($path === '/webhooks/creator-video-scan') {
    (new \AdultCore\Http\CreatorVideoScanWebhookController($root))->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}
// A provider-specific adapter may submit canonical billing events only after
// independently authenticating the processor. No browser checkout is exposed.
if ($path === '/webhooks/billing') {
    (new \AdultCore\Http\BillingWebhookController($root))->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}

// This same-origin purchased MP4 route is registered but default-off. It is
// externally indistinguishable from absence unless an owner-private record
// selects one independently approved provider namespace. Every byte range is
// still session, purchase, age, consent, moderation, binding and license gated.
if (str_starts_with($path,'/downloads/')) {
    $purchaseProvider=\AdultCore\Billing\PurchaseDeliveryPolicy::approvedProvider($root);
    (new \AdultCore\Http\PrivateDownloadController($root,$purchaseProvider))->handle(
        $path,(string)($_SERVER['REQUEST_METHOD']??'GET')
    );
    exit;
}

// Licensed Pro HLS requests require a fresh member session, verified
// performer/age/entitlement policy and authenticated private video bytes.
// This is not a shareable media URL; each segment is checked independently.
if (str_starts_with($path, '/video/')) {
    (new \AdultCore\Http\PrivateVideoController($root))->handle($path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}

// Authorized image delivery only; no direct public storage URLs.
if (str_starts_with($path, '/media/')) {
    (new \AdultCore\Http\PrivateMediaController($root))->handle($path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}

// Public member entry points are session-isolated from administrator login.
if (in_array($path, ['/join', '/members', '/members/library', '/members/saved', '/members/history', '/members/notifications', '/members/login', '/members/logout', '/members/report', '/members/creator', '/members/email', '/members/email/confirm', '/members/recover', '/members/recover/reset', '/members/password', '/members/sessions', '/members/profile', '/members/hls-runtime.js'], true)
    || str_starts_with($path, '/members/library/')) {
    $purchaseProvider=\AdultCore\Billing\PurchaseDeliveryPolicy::approvedProvider($root);
    (new \AdultCore\Http\MemberController($root,false,$purchaseProvider))->handle(
        $path,(string)($_SERVER['REQUEST_METHOD']??'GET')
    );
    exit;
}

// Only published plain-text pages are public; private video routes require per-segment authorization.
if ($path === '/' || str_starts_with($path, '/p/')) {
    // The explicit edit query is authenticated before PublicSite may read any
    // private draft. The browser remains on the actual public page URL.
    if (($_GET['edit']??null)==='1') {
        $purchaseProvider=\AdultCore\Billing\PurchaseDeliveryPolicy::approvedProvider($root);
        (new AdminController($root,$purchaseProvider!==null))->handleLiveEditor(
            $path,(string)($_SERVER['REQUEST_METHOD']??'GET')
        );
        exit;
    }
    (new \AdultCore\Website\PublicSite($root))->handle($path, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    exit;
}

http_response_code(404);
$heading = 'Page not found';
$message = 'This route is not available.';
require $root . '/src/Installer/LockedScreen.php';
