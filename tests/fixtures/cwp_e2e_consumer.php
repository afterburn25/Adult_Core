<?php

/** Drive the installed Adult Core through a test-only HTTP transport bound to loopback. */
declare(strict_types=1);

use AdultCore\Installer\InstallationGate;
use AdultCore\Installer\InstallationState;
use AdultCore\Installer\InstallService;
use AdultCore\Installer\AtomicFile;
use AdultCore\Licensing\CajunWebClient;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Licensing\LicenseState;
use AdultCore\Licensing\ModuleLicenseManager;

if (PHP_SAPI !== 'cli' || getenv('AC_CWP_E2E') !== 'disposable-local-only' || count($argv) !== 6) {
    throw new RuntimeException('Expected a disposable Adult Core consumer fixture.');
}
[$script, $action, $site, $database, $sku, $domain] = $argv;
if (!preg_match('/^adult_cwp_e2e_[1-6]$/D', $database) || !preg_match('/^[a-z0-9-]+\.example\.test$/D', $domain)) {
    throw new RuntimeException('Unexpected test database or licensed domain.');
}
require $site . '/src/Support/Autoload.php';
// Nested core checks in ModuleLicenseManager may read only the fresh fixture
// receipt. Disable the production HTTPS transport in this test process.
if (in_array('https', stream_get_wrappers(), true)) stream_wrapper_unregister('https');

$requests = [];
$issuer = new CajunWebClient(static function (string $payload) use (&$requests): array {
    $request = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
    $options = stream_context_create(['http' => [
        'method' => 'POST', 'content' => $payload, 'timeout' => 5,
        'header' => "Content-Type: application/json\r\nConnection: close\r\n",
        'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $stream = @fopen('http://127.0.0.1:18091/api/validate.php', 'rb', false, $options);
    $status = 0;
    $body = '';
    if (is_resource($stream)) {
        try {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            if (preg_match('#^HTTP/\S+\s+(\d{3})\b#', $headers[0] ?? '', $match)) $status = (int)$match[1];
            $body = stream_get_contents($stream, 4097) ?: '';
        } finally {
            fclose($stream);
        }
    }
    $decoded = json_decode($body, true);
    $requests[] = ['sku' => $request['product_id'], 'domain' => $request['domain'],
        'http' => $status, 'authorized' => $decoded['authorized'] ?? null];
    return ['status' => $status, 'body' => $body];
});

$key = trim((string)stream_get_contents(STDIN, 256));
$manager = new LicenseManager($site, $issuer);
try {
    switch ($action) {
        case 'install':
            (new InstallService($site, $issuer))->install([
                'license_key' => $key, 'license_domain' => $domain,
                'db_host' => '127.0.0.1', 'db_port' => 33306, 'db_name' => $database,
                'db_user' => 'adult_e2e', 'db_password' => 'disposable-adult-only',
                'site_name' => 'Disposable cross-project license fixture',
                'admin_email' => 'owner@example.test', 'admin_password' => 'Disposable Adult Core owner password',
            ]);
            $license = $manager->config();
            $pdo = new PDO('mysql:host=127.0.0.1;port=33306;dbname=' . $database, 'adult_e2e', 'disposable-adult-only');
            $raw = file_get_contents($site . '/storage/install-state.json');
            $appKey = require $site . '/config/app-key.php';
            $result = ['edition' => $license['edition'] ?? null, 'term' => $license['term'] ?? null,
                'sku' => $license['sku'] ?? null,
                'signed_edition' => InstallationState::valid($raw, $appKey) ? json_decode($raw, true)['edition'] : null,
                'sql_edition' => $pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn(),
                'pending_cleanup' => (new InstallationGate($site))->status() === InstallationGate::CLEANUP_REQUIRED];
            break;
        case 'force':
            $result = ['state' => $manager->status($domain, true), 'verdict' => $manager->lastAuthorityResponse()];
            break;
        case 'wrong-domain':
            $result = ['state' => $issuer->validate($key, 'unregistered.example.test', $sku)];
            break;
        case 'probe':
            $result = ['state' => $issuer->validate($key, $domain, $sku)];
            break;
        case 'addon-activate':
        case 'addon-reject':
        case 'addon-status':
        case 'addon-refresh':
            if ($sku !== 'SOFTWARE-ADULT-CORE-MODULE-E2E') throw new RuntimeException('Unknown fixture add-on.');
            $modules = new ModuleLicenseManager($site, $issuer);
            $id = 'e2e-addon';
            if ($action === 'addon-reject') {
                try {
                    $modules->activate($id, $sku, $key);
                } catch (RuntimeException $failure) {
                    if ($failure->getMessage() !== 'Cajun Web Pro did not authorize this module license.') throw $failure;
                    $result = ['state' => 'denied'];
                    break;
                }
                throw new RuntimeException('Core key unexpectedly activated the paid add-on.');
            }
            if ($action === 'addon-activate') $modules->activate($id, $sku, $key);
            if ($action === 'addon-refresh') {
                // Move the authenticated fixture receipt's check time so the normal status path revalidates it.
                $directory = $site . '/storage/packages/module-licenses';
                $lock = fopen($directory . '/.lock', 'rb');
                if (!is_resource($lock)) throw new RuntimeException('Cannot open the private add-on fixture lock.');
                try {
                    if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot acquire the private add-on fixture lock.');
                    $path = $directory . '/' . $id . '.json';
                    $appKey = require $site . '/config/app-key.php';
                    $raw = LicenseState::read($path, LicenseState::MAX_BYTES, true);
                    $receipt = $raw === null ? null : LicenseState::decode($raw, $key, $domain, $appKey, $sku);
                    if ($receipt === null) throw new RuntimeException('Add-on fixture receipt is not authentic.');
                    $age = time() - LicenseManager::REFRESH_SECONDS - 5;
                    AtomicFile::replace($path, LicenseState::encode($key, $domain, $appKey, $receipt['verdict'],
                        $age, min($age, $receipt['last_success']), $sku));
                } finally {
                    fclose($lock);
                }
            }
            $result = ['state' => $modules->status($id, $sku)];
            break;
        default:
            throw new RuntimeException('Unknown Adult Core test operation.');
    }
    echo json_encode(['result' => $result, 'requests' => $requests], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $failure) {
    // Installer/transport diagnostics use fixed messages. Never print arguments, keys, or response bodies.
    $safeMessages = ['Unsafe web document root or public file layout', 'Cajun Web Pro validation is temporarily unavailable',
        'valid, but this server lacks required capabilities', 'Installation state verification failed',
        'Secure configuration target unavailable', 'Add-on fixture receipt is not authentic', 'private add-on fixture lock'];
    foreach ($safeMessages as $message) {
        if (str_contains($failure->getMessage(), $message)) fwrite(STDERR, $message . "\n");
    }
    echo json_encode(['failed' => $failure::class, 'requests' => $requests], JSON_THROW_ON_ERROR), "\n";
    exit(1);
}
