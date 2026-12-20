<?php

/** Seed an isolated Cajun Web database using its actual catalog and grant services. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('AC_CWP_E2E') !== 'disposable-local-only' || count($argv) !== 5) {
    throw new RuntimeException('Expected an explicitly disposable loopback issuer fixture.');
}
[$script, $action, $root, $sku, $domain] = $argv;
$terms = [
    'SOFTWARE-ADULT-CORE-PRO-MONTH' => 'month', 'SOFTWARE-ADULT-CORE-PRO' => 'once',
    'SOFTWARE-ADULT-CORE-PRO-YEAR' => 'year', 'SOFTWARE-ADULT-CORE-LITE' => 'once',
    'SOFTWARE-ADULT-CORE-LITE-MONTH' => 'month', 'SOFTWARE-ADULT-CORE-LITE-YEAR' => 'year',
];
if (!isset($terms[$sku]) || !preg_match('/^[a-z0-9-]+\.example\.test$/D', $domain)) {
    throw new RuntimeException('Unexpected disposable catalog identity.');
}
umask(0077);
date_default_timezone_set('UTC');
define('CWP_BOOT', true);
require $root . '/includes/bootstrap.php';
require CWP_CODE_ROOT . '/database/schema/base.php';
require_once CWP_CODE_ROOT . '/app/billing/catalog.php';
require_once CWP_CODE_ROOT . '/app/licenses/software_grants.php';

$expectedDb = ['host' => '127.0.0.1', 'port' => 33306, 'name' => 'cwp_core_e2e',
    'user' => 'cwp_e2e', 'pass' => 'disposable-cwp-only', 'prefix' => 'issuer_'];
$GLOBALS['cwp_config'] = require $root . '/config.php';
if (config()['db'] !== $expectedDb || config()['site_url'] !== 'http://127.0.0.1:18091') {
    throw new RuntimeException('Refusing a non-fixture issuer configuration.');
}

$password = 'Disposable Cajun Web owner password';
$now = gmdate('Y-m-d H:i:s');
if ($action === 'init') {
    if (one('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() LIMIT 1') !== null) {
        throw new RuntimeException('Issuer fixture database must start empty.');
    }
    foreach (schema_statements($expectedDb['prefix']) as $sql) db()->exec($sql);
    foreach (default_settings() as $name => $value) save_setting($name, $value);
    foreach (['studio_schema_version' => '2', 'catalog_schema_version' => '1', 'license_schema_version' => '3',
        'license_invoice_cutover' => '0', 'invoice_ledger_schema_version' => '1'] as $name => $value) {
        save_setting($name, $value);
    }
    query('INSERT INTO ' . table('users') . ' (name,email,password_hash,auth_version,created_at) VALUES (?,?,?,?,?)',
        ['Owner', 'owner@example.test', password_hash($password, PASSWORD_DEFAULT), str_repeat('a', 32), $now]);
    staff_seed_owner(1);
    query('INSERT INTO ' . table('studio_clients') . ' (name,email,password_hash,auth_version,created_at) VALUES (?,?,?,?,?)',
        ['Disposable buyer', 'buyer@example.test', 'disabled', str_repeat('b', 32), $now]);
}

$_SERVER += ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => '127.0.0.1:18091',
    'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET'];
start_session();
$_SESSION = ['uid' => 1, 'auth_version' => str_repeat('a', 32), 'login_at' => time(), 'last_activity' => time()];
$term = $terms[$sku];
$paidThrough = $term === 'once' ? null : gmdate('Y-m-d H:i:s', time() + ($term === 'year' ? 365 : 30) * 86400);

switch ($action) {
    case 'init':
        software_commerce_prepare($password);
        $result = ['prepared' => software_commerce_ready()];
        break;
    case 'issue':
        // Each product scenario begins with its own disposable rate window.
        query('DELETE FROM ' . table('rate_limits'));
        $product = catalog_save(0, 0, ['sku' => $sku, 'title' => $sku, 'family' => 'software',
            'status' => 'draft', 'term' => $term, 'currency' => 'USD', 'amount' => '', 'setup' => '0.00',
            'cost' => '', 'provider_ref' => '', 'summary' => '', 'features' => '', 'terms' => '', 'sort_order' => '0']);
        if ((int)software_product_policy($product)['revision'] !== 1) {
            throw new RuntimeException('The issuer did not create its catalog policy.');
        }
        db()->beginTransaction();
        try {
            $grant = software_grant_create(1, $sku, $term === 'once' ? 'standard' : 'temporary',
                'Disposable buyer', $domain, $paidThrough, 1);
            db()->commit();
        } catch (Throwable $error) {
            if (db()->inTransaction()) db()->rollBack();
            throw $error;
        }
        $result = ['key' => $grant['key']];
        break;
    case 'deny':
    case 'restore':
        $id = (int)(one('SELECT id FROM ' . table('website_licenses') . ' WHERE product_id=? AND customer_id=1', [$sku])['id'] ?? 0);
        if ($id < 1) throw new RuntimeException('The issuer grant is missing.');
        if ($term === 'once') {
            $state = software_grant_lifecycle_transition($id, $action === 'deny' ? 'suspend' : 'resume',
                'Disposable cross-project license lifecycle', 1);
            $result = ['state' => $state['state']];
        } else {
            // Move the time boundary on the seeded grant. The real validator decides eligibility.
            // This fixture does not simulate settlement or claim a merchant renewal.
            $expiry = $action === 'deny' ? gmdate('Y-m-d H:i:s', time() - 3600) : $paidThrough;
            if (query('UPDATE ' . table('software_entitlements') . ' SET expires_at=? WHERE license_id=?', [$expiry, $id])->rowCount() !== 1) {
                throw new RuntimeException('The disposable paid-through boundary did not change.');
            }
            $result = ['state' => $action === 'deny' ? 'expired' : 'active'];
        }
        break;
    default:
        throw new RuntimeException('Unknown Cajun Web test operation.');
}
echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
