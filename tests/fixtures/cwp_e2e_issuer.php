<?php

/** Seed an isolated Cajun Web database using its actual catalog and grant services. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('AC_CWP_E2E') !== 'disposable-local-only' || count($argv) !== 5) {
    throw new RuntimeException('Expected an explicitly disposable loopback issuer fixture.');
}
if (ini_get('allow_url_fopen') || function_exists('curl_init') || function_exists('mail')
    || function_exists('stream_socket_client') || function_exists('fsockopen')) {
    throw new RuntimeException('Issuer mutation fixture requires network and mail functions disabled.');
}
[$script, $action, $root, $sku, $domain] = $argv;
$terms = [
    'SOFTWARE-ADULT-CORE-PRO-MONTH' => 'month', 'SOFTWARE-ADULT-CORE-PRO' => 'once',
    'SOFTWARE-ADULT-CORE-PRO-YEAR' => 'year', 'SOFTWARE-ADULT-CORE-LITE' => 'once',
    'SOFTWARE-ADULT-CORE-LITE-MONTH' => 'month', 'SOFTWARE-ADULT-CORE-LITE-YEAR' => 'year',
    'SOFTWARE-ADULT-CORE-MODULE-E2E' => 'once',
];
$newFamily = $action === 'generic-catalog' && preg_match('/^SOFTWARE-NOVEL-[A-F0-9]{12}$/D', $sku);
$newOffer = $action === 'generic-issue' && preg_match('/^SOFTWARE-NOVEL-[A-F0-9]{12}-(BASE|PLUS)(-MONTH|-YEAR)?$/D', $sku);
$newSubscription = in_array($action, ['generic-order', 'failed-payment', 'cancel', 'cancel-finalize', 'renewal'], true)
    && preg_match('/^SOFTWARE-NOVEL-[A-F0-9]{12}-(BASE|PLUS)-(MONTH|YEAR)$/D', $sku, $newSubscriptionParts);
if ((!isset($terms[$sku]) && !$newFamily && !$newOffer && !$newSubscription) || !preg_match('/^[a-z0-9-]+\.example\.test$/D', $domain)) {
    throw new RuntimeException('Unexpected disposable catalog identity.');
}
umask(0077);
date_default_timezone_set('UTC');
define('CWP_BOOT', true);
// The real settlement service requires its production policy switch even for
// synthetic verified transaction data. This switch exists only in this CLI.
define('CWP_SOFTWARE_PRODUCTION_PAYMENTS', true);
require $root . '/includes/bootstrap.php';
require CWP_CODE_ROOT . '/database/schema/base.php';
require_once CWP_CODE_ROOT . '/app/billing/catalog.php';
require_once CWP_CODE_ROOT . '/app/licenses/software_grants.php';
require_once CWP_CODE_ROOT . '/app/billing/software_subscription_enroll.php';
require_once CWP_CODE_ROOT . '/app/billing/software_subscription_settle.php';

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
        'license_invoice_cutover' => '0', 'invoice_ledger_schema_version' => '1', 'payments_schema_version' => '2',
        'email_mode' => 'disabled'] as $name => $value) {
        save_setting($name, $value);
    }
    query('INSERT INTO ' . table('users') . ' (name,email,password_hash,auth_version,created_at) VALUES (?,?,?,?,?)',
        ['Owner', 'owner@example.test', password_hash($password, PASSWORD_DEFAULT), str_repeat('a', 32), $now]);
    staff_seed_owner(1);
    $clientPassword = password_hash('Disposable Cajun Web customer password', PASSWORD_DEFAULT);
    query('INSERT INTO ' . table('studio_clients') . ' (name,email,password_hash,auth_version,created_at) VALUES (?,?,?,?,?),(?,?,?,?,?)',
        ['Disposable buyer', 'buyer@example.test', $clientPassword, str_repeat('b', 32), $now,
            'Unlicensed fixture customer', 'unlicensed@example.test', $clientPassword, str_repeat('c', 32), $now]);
}

$_SERVER += ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => '127.0.0.1:18091',
    'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET'];
$_SERVER['DOCUMENT_ROOT'] = CWP_ROOT;
start_session();
$_SESSION = ['uid' => 1, 'auth_version' => str_repeat('a', 32), 'login_at' => time(), 'last_activity' => time()];
$term = $newSubscription ? strtolower($newSubscriptionParts[2]) : ($terms[$sku] ?? null);
$addOn = $sku === 'SOFTWARE-ADULT-CORE-MODULE-E2E';

function disposable_capture(int $invoice, string $subscription, string $id, string $submitted, int $cents): array
{
    return ['messages' => ['resultCode' => 'Ok'], 'transaction' => [
        'transId' => $id, 'transactionStatus' => 'settledSuccessfully',
        'authAmount' => number_format($cents / 100, 2, '.', ''), 'submitTimeUTC' => $submitted,
        'subscription' => ['id' => $subscription], 'order' => ['invoiceNumber' => 'CWP-' . $invoice],
    ]];
}

function disposable_subscription_notice(int $invoice, string $subscription, string $event, string $sent,
    string $notificationSuffix = ''): array
{
    $payload = json_encode([
        'eventType' => 'net.authorize.customer.subscription.' . $event,
        'notificationId' => 'fixture-' . $invoice . '-' . $event . $notificationSuffix,
        'eventDate' => $sent,
        'payload' => ['entityName' => 'subscription', 'id' => $subscription],
    ], JSON_THROW_ON_ERROR);
    return [$payload, 'sha512=' . hash_hmac('sha512', $payload, hex2bin(str_repeat('b', 128)))];
}

switch ($action) {
    case 'notification-setup':
        require_once CWP_CODE_ROOT . '/app/billing/attempts.php';
        require_once CWP_CODE_ROOT . '/app/billing/notifications.php';
        attempts_migrate($password);
        notifications_migrate($password);
        payments_save('sandbox', 0, ['api_login_id' => 'sandbox-disposable', 'transaction_key' => 'DisposableOnly00',
            'signature_key' => str_repeat('b', 128), 'public_client_key' => 'disposable-only'], $password);
        $result = ['ready' => notifications_ready()];
        break;
    case 'notification-state':
        require_once CWP_CODE_ROOT . '/app/billing/attempts.php';
        require_once CWP_CODE_ROOT . '/app/billing/notifications.php';
        $receiver = notifications_config();
        $result = ['enabled' => $receiver['enabled'], 'revision' => $receiver['revision'],
            'attempts' => (int)query('SELECT COUNT(*) FROM ' . table('payment_attempts'))->fetchColumn(),
            'notifications' => (int)query('SELECT COUNT(*) FROM ' . table('payment_notifications'))->fetchColumn()];
        break;
    case 'generic-catalog':
    case 'generic-issue':
        require __DIR__ . '/cwp_e2e_generic.php';
        $result = $newFamily ? cwp_e2e_read_new_core($sku) : cwp_e2e_issue_new_core_license($sku, $domain);
        break;
    case 'billing-migration':
        $subscriptions=table('software_subscriptions');
        $orders=table('software_orders');
        $failed=one('SELECT s.id FROM '.$subscriptions.' s JOIN '.$orders.' o ON o.invoice_id=s.invoice_id WHERE o.sku=?', [$sku]);
        $active=one('SELECT s.id FROM '.$subscriptions.' s JOIN '.$orders.' o ON o.invoice_id=s.invoice_id WHERE o.sku=?', ['SOFTWARE-ADULT-CORE-LITE-MONTH']);
        if(!$failed||!$active)throw new RuntimeException('Disposable legacy subscriptions are missing.');
        query('UPDATE '.$subscriptions.' SET status=? WHERE id=?',['payment_failed',$failed['id']]);
        query('UPDATE '.$subscriptions.' SET status=? WHERE id=?',['active',$active['id']]);
        $before=all('SELECT s.id,s.invoice_id,s.status,e.license_id,e.expires_at FROM '.$subscriptions.' s JOIN '.table('software_entitlements').' e ON e.invoice_id=s.invoice_id ORDER BY s.id,e.license_id');
        db()->exec('ALTER TABLE '.$subscriptions.' DROP COLUMN billing_access_hold, DROP COLUMN billing_access_hold_at, '
            .'DROP COLUMN billing_last_payment_at, DROP COLUMN billing_closed_at');
        if(software_commerce_ready())throw new RuntimeException('Unmigrated subscription storage reported ready.');
        software_commerce_prepare($password);
        software_commerce_prepare($password);
        $after=all('SELECT s.id,s.invoice_id,s.status,e.license_id,e.expires_at FROM '.$subscriptions.' s JOIN '.table('software_entitlements').' e ON e.invoice_id=s.invoice_id ORDER BY s.id,e.license_id');
        $failedHold=one('SELECT billing_access_hold,billing_closed_at FROM '.$subscriptions.' WHERE id=?',[$failed['id']]);
        $activeHold=one('SELECT billing_access_hold,billing_closed_at FROM '.$subscriptions.' WHERE id=?',[$active['id']]);
        if(!software_commerce_ready()||$before!==$after||(int)$failedHold['billing_access_hold']!==1||(int)$activeHold['billing_access_hold']!==0
            ||$failedHold['billing_closed_at']!==null||$activeHold['billing_closed_at']!==null){
            throw new RuntimeException('Subscription access migration did not preserve existing licenses and backfill only failures.');
        }
        $result=['migrated'=>true];
        break;
    case 'init':
        software_commerce_prepare($password);
        save_setting('software_gateway_mode', 'production');
        save_setting('software_gateway_production_reviewed', '1');
        payments_save('production', 0, ['api_login_id' => 'disposable-only', 'transaction_key' => 'DisposableOnly00',
            'signature_key' => str_repeat('b', 128), 'public_client_key' => 'disposable-only'], $password);
        $result = ['prepared' => software_commerce_ready()];
        break;
    case 'generic-order':
    case 'issue':
        // Each product scenario begins with its own disposable rate window.
        query('DELETE FROM ' . table('rate_limits'));
        $catalog = ['sku' => $sku, 'title' => $sku, 'family' => 'software',
            'status' => 'draft', 'term' => $term, 'currency' => 'USD', 'amount' => '15.00', 'setup' => '0.00',
            'cost' => '', 'provider_ref' => '', 'summary' => 'Disposable product for cross-project testing',
            'features' => '', 'terms' => 'No real purchase or merchant activity', 'sort_order' => '0'];
        $cents = 1500;
        $revision = 1;
        if ($newSubscription) {
            require_once CWP_CODE_ROOT . '/app/licenses/software_product_model.php';
            $draft = one('SELECT id,title,summary,features,sort_order,amount_cents,revision,status,term FROM '
                . table('catalog_products') . ' WHERE sku=?', [$sku]);
            $release = software_product_model_release_asset($sku);
            if (!$draft || $draft['status'] !== 'draft' || $draft['term'] !== $term || !$release) {
                throw new RuntimeException('Expected the exact reviewed offer and customer-visible release for the new software.');
            }
            $product = (int)$draft['id'];
            $revision = (int)$draft['revision'];
            $cents = (int)$draft['amount_cents'];
            foreach (['title', 'summary', 'features', 'sort_order'] as $field) $catalog[$field] = (string)$draft[$field];
            $catalog['amount'] = number_format($cents / 100, 2, '.', '');
        } else {
            $product = catalog_save(0, 0, $catalog);
        }
        $policyRevision = (int)software_product_policy($product)['revision'];
        if ($policyRevision < 1 || (!$newSubscription && $policyRevision !== 1)) {
            throw new RuntimeException('The issuer did not create its catalog policy.');
        }
        if ($term !== 'once' || $addOn) {
            $catalog['status'] = 'published';
            catalog_save($product, $revision, $catalog);
            $_SESSION['client_id'] = 1;
            $_SESSION['client_auth'] = str_repeat('b', 32);
            $_SESSION['client_last'] = $_SESSION['client_login'] = time();
            $invoice = software_order_place(['id' => 1], $product, $revision + 1, 1, $domain,
                hash('sha256', $sku), !$addOn, $policyRevision);
            if ($addOn) {
                $cents = software_charge_prepare($invoice, 1, hash('sha256', 'fixture-charge:' . $sku));
                $tx = (string)(510000 + $invoice);
                $details = ['messages' => ['resultCode' => 'Ok'], 'transaction' => [
                    'transId' => $tx, 'transactionType' => 'authCaptureTransaction', 'transactionStatus' => 'settledSuccessfully',
                    'authAmount' => '15.00', 'order' => ['invoiceNumber' => 'CWP-' . $invoice],
                ]];
                if ($cents !== 1500 || !software_charge_confirmed($details, $tx, $invoice, $cents)
                    || one('SELECT license_id FROM ' . table('software_entitlements') . ' WHERE invoice_id=?', [$invoice]) !== null) {
                    throw new RuntimeException('Add-on pre-payment boundary did not match the disposable order.');
                }
                software_charge_record_paid($invoice, $tx, $cents);
                $paid = one('SELECT l.license_key,e.expires_at,i.status FROM ' . table('software_entitlements')
                    . ' e JOIN ' . table('website_licenses') . ' l ON l.id=e.license_id JOIN ' . table('studio_invoices')
                    . ' i ON i.id=e.invoice_id WHERE e.invoice_id=? AND l.product_id=?', [$invoice, $sku]);
                if (!$paid || $paid['expires_at'] !== null || $paid['status'] !== 'paid') {
                    throw new RuntimeException('The add-on capture did not fulfill its separate paid grant.');
                }
                $result = ['key' => $paid['license_key']];
                break;
            }
            $months = $term === 'year' ? 12 : 1;
            $gatewayId = (string)(200000 + $invoice);
            query('INSERT INTO ' . table('software_subscriptions') . ' (invoice_id,client_id,interval_months,amount_cents,status,consented_at,created_at) VALUES (?,?,?,?,?,?,?)',
                [$invoice, 1, $months, $cents, 'creating', $now, $now]);
            if (software_subscription_enroll_finalize($invoice, $gatewayId, 'pending_first_payment') !== 'pending_first_payment'
                || one('SELECT license_id FROM ' . table('software_entitlements') . ' WHERE invoice_id=?', [$invoice]) !== null) {
                throw new RuntimeException('Enrollment must not grant access before payment.');
            }
            if ($newSubscription) {
                [$payload, $signature] = disposable_subscription_notice($invoice, $gatewayId, 'failed',
                    '2026-06-29T12:00:00Z', '-first');
                $failure = software_webhook_process($payload, $signature);
                $unpaid = one('SELECT s.status,s.billing_access_hold,i.status AS invoice_status FROM '
                    . table('software_subscriptions') . ' s JOIN ' . table('studio_invoices') . ' i ON i.id=s.invoice_id '
                    . 'WHERE s.invoice_id=?', [$invoice]);
                if ($failure !== 'subscription_payment_failed' || !$unpaid || $unpaid['status'] !== 'payment_failed'
                    || (int)$unpaid['billing_access_hold'] !== 1 || $unpaid['invoice_status'] !== 'issued'
                    || one('SELECT license_id FROM ' . table('software_entitlements') . ' WHERE invoice_id=?', [$invoice]) !== null
                    || one('SELECT id FROM ' . table('software_subscription_receipts') . ' WHERE subscription_invoice_id=?', [$invoice]) !== null) {
                    throw new RuntimeException('A failed first payment must leave the original invoice unpaid and issue no license or receipt.');
                }
            }
            $tx = (string)(310000 + $invoice);
            $details = disposable_capture($invoice, $gatewayId, $tx, '2026-06-30T12:00:00Z', $cents);
            if (software_subscription_settle($details, $tx) !== 'first_payment_recorded') {
                throw new RuntimeException('Synthetic first capture did not settle through the issuer.');
            }
            if ($newSubscription && (software_subscription_settle($details, $tx) !== 'replay'
                || count(all('SELECT license_id FROM ' . table('software_entitlements') . ' WHERE invoice_id=?', [$invoice])) !== 1
                || count(all('SELECT id FROM ' . table('software_subscription_receipts') . ' WHERE subscription_invoice_id=?', [$invoice])) !== 1)) {
                throw new RuntimeException('Retrying the verified first payment must preserve one receipt and one grant.');
            }
            $paid = one('SELECT l.id,l.license_key,e.expires_at,e.max_installations,s.amount_cents,s.interval_months,s.status,s.billing_access_hold,i.status AS invoice_status FROM ' . table('software_entitlements')
                . ' e JOIN ' . table('website_licenses') . ' l ON l.id=e.license_id JOIN ' . table('software_subscriptions')
                . ' s ON s.invoice_id=e.invoice_id JOIN ' . table('studio_invoices')
                . ' i ON i.id=e.invoice_id WHERE e.invoice_id=? AND l.product_id=?', [$invoice, $sku]);
            if (!$paid || (int)$paid['interval_months'] !== $months || $paid['status'] !== 'active'
                || (int)$paid['billing_access_hold'] !== 0 || $paid['invoice_status'] !== 'paid' || $paid['expires_at'] <= $now) {
                throw new RuntimeException('The first recurring capture did not fulfill the exact paid term.');
            }
            $result = ['key' => $paid['license_key']];
            if ($newSubscription) $result += ['license_id' => (int)$paid['id'], 'subscription_id' => $gatewayId,
                'cents' => (int)$paid['amount_cents'], 'seats' => (int)$paid['max_installations']];
            break;
        }
        db()->beginTransaction();
        try {
            $grant = software_grant_create(1, $sku, 'standard', 'Disposable buyer', $domain, null, 1);
            db()->commit();
        } catch (Throwable $error) {
            if (db()->inTransaction()) db()->rollBack();
            throw $error;
        }
        $result = ['key' => $grant['key']];
        break;
    case 'owner-license-id':
        $license = one('SELECT id FROM ' . table('website_licenses') . ' WHERE product_id=? AND customer_id=1', [$sku]);
        if (!$license) throw new RuntimeException('The owner has no license to manage in this scenario.');
        $result = ['id' => (int)$license['id']];
        break;
    case 'deny':
    case 'restore':
        if ($term !== 'once') throw new RuntimeException('Paid recurring products use the billing lifecycle.');
        $id = (int)(one('SELECT id FROM ' . table('website_licenses') . ' WHERE product_id=? AND customer_id=1', [$sku])['id'] ?? 0);
        if ($id < 1) throw new RuntimeException('The issuer grant is missing.');
        $transition = $addOn ? ($action === 'deny' ? 'revoke' : 'restore') : ($action === 'deny' ? 'suspend' : 'resume');
        $state = software_grant_lifecycle_transition($id, $transition, 'Disposable cross-project license lifecycle',
            1, $addOn ? $password : null);
        $result = ['state' => $state['state']];
        break;
    case 'failed-payment':
    case 'failed-payment-replay':
    case 'forged-failure':
    case 'delayed-failure':
    case 'billing-review':
    case 'expire':
    case 'renewal':
    case 'renewal-manually-revoked':
    case 'renewal-wrong-amount':
    case 'delayed-payment':
    case 'cancel':
    case 'cancel-finalize':
    case 'manual-revoke':
    case 'manual-restore':
        if ($term === 'once') throw new RuntimeException('No recurring billing exists for this license.');
        $sub = one('SELECT s.id,s.invoice_id,s.gateway_subscription_id,s.status,s.amount_cents,e.license_id,e.expires_at FROM ' . table('software_subscriptions')
            . ' s JOIN ' . table('software_entitlements') . ' e ON e.invoice_id=s.invoice_id JOIN '
            . table('website_licenses') . ' l ON l.id=e.license_id WHERE l.product_id=? AND s.client_id=1', [$sku]);
        if (!$sub || !$sub['gateway_subscription_id']) throw new RuntimeException('Recurring test subscription is missing.');
        $gatewayId = (string)$sub['gateway_subscription_id'];
        if (in_array($action, ['failed-payment', 'failed-payment-replay', 'forged-failure', 'delayed-failure', 'cancel', 'billing-review'], true)) {
            if ($action === 'cancel') query('DELETE FROM ' . table('rate_limits')); // Begin the cancellation scenario's own window.
            $suffix = match ($action) {'cancel' => 'cancelled', 'billing-review' => 'terminated', default => 'failed'};
            $delayed = $action === 'delayed-failure';
            [$payload, $signature] = disposable_subscription_notice((int)$sub['invoice_id'], $gatewayId, $suffix,
                $delayed ? '2026-07-01T12:30:00.123Z' : '2026-07-02T12:00:00.123Z', $delayed ? '-old' : '');
            if ($action === 'forged-failure') {
                try {
                    software_webhook_process($payload . ' ', $signature);
                } catch (InvalidArgumentException $failure) {
                    if ($failure->getMessage() !== 'Invalid webhook signature.') throw $failure;
                    $retained = one('SELECT status,billing_access_hold FROM ' . table('software_subscriptions') . ' WHERE id=?', [$sub['id']]);
                    if ($retained['status'] !== $sub['status'] || (int)$retained['billing_access_hold'] !== 0) {
                        throw new RuntimeException('A forged payment failure changed the subscription.');
                    }
                    $result = ['state' => 'invalid_signature'];
                    break;
                }
                throw new RuntimeException('A forged payment notification was accepted.');
            }
            $state = software_webhook_process($payload, $signature);
            $retained = one('SELECT expires_at FROM ' . table('software_entitlements') . ' WHERE license_id=?', [$sub['license_id']]);
            if ($retained['expires_at'] !== $sub['expires_at']) throw new RuntimeException('Billing event changed paid-through access.');
            $result = ['state' => $state];
        } elseif ($action === 'cancel-finalize') {
            require_once CWP_CODE_ROOT . '/app/billing/software_subscription_cancel.php';
            $subId = (int)$sub['id'];
            query('UPDATE ' . table('software_subscriptions') . ' SET status=? WHERE id=?', ['cancelling', $subId]);
            $state = software_subscription_cancel_finalize($subId, 1, (int)$sub['invoice_id']);
            $closed = one('SELECT billing_closed_at,billing_access_hold FROM ' . table('software_subscriptions') . ' WHERE id=?', [$subId]);
            if ($state !== 'cancelled' || !$closed || $closed['billing_closed_at'] === null || (int)$closed['billing_access_hold'] !== 0) {
                throw new RuntimeException('Verified finalization must record closure without creating a billing hold.');
            }
            $result = ['state' => $state];
        } elseif ($action === 'manual-revoke' || $action === 'manual-restore') {
            $result = software_grant_lifecycle_transition((int)$sub['license_id'], $action === 'manual-revoke' ? 'revoke' : 'restore',
                'Disposable owner override of the recurring license', 1, $password);
        } elseif ($action === 'expire') {
            // Move the fixture clock boundary without changing subscription or license status.
            $expiry = gmdate('Y-m-d H:i:s', time() - 3600);
            if (query('UPDATE ' . table('software_entitlements') . ' SET expires_at=?,updates_until=? WHERE license_id=?',
                [$expiry, $expiry, $sub['license_id']])->rowCount() !== 1) {
                throw new RuntimeException('The disposable paid-through boundary did not change.');
            }
            $result = ['state' => 'expired'];
        } else {
            query('DELETE FROM ' . table('rate_limits')); // Independent payment recovery phase in disposable CI.
            $invoice = (int)$sub['invoice_id'];
            $delayed = $action === 'delayed-payment';
            $tx = (string)(($delayed ? 420000 : 410000) + $invoice);
            $details = disposable_capture($invoice, $gatewayId, $tx,
                $delayed ? '2026-07-01T12:00:00Z' : '2026-07-03T12:00:00Z', (int)$sub['amount_cents']);
            if ($action === 'renewal-wrong-amount') {
                $details['transaction']['authAmount'] = '14.99';
                try {
                    software_subscription_settle($details, $tx);
                } catch (RuntimeException $failure) {
                    if ($failure->getMessage() !== 'Subscription owner, invoice or payment amount disagrees with gateway.') throw $failure;
                    $result = ['state' => 'wrong_amount'];
                    break;
                }
                throw new RuntimeException('A payment for the wrong amount was accepted.');
            }
            $state = software_subscription_settle($details, $tx);
            $updated = one('SELECT s.status,s.billing_access_hold,e.expires_at,e.updates_until FROM ' . table('software_subscriptions')
                . ' s JOIN ' . table('software_entitlements') . ' e ON e.invoice_id=s.invoice_id WHERE s.id=? AND e.license_id=?',
                [$sub['id'], $sub['license_id']]);
            $manual = $action === 'renewal-manually-revoked';
            $expectedStatus = $manual ? 'review' : ($delayed || in_array($sub['status'], ['cancelled', 'review'], true) ? $sub['status'] : 'active');
            if ($state !== ($manual ? 'renewal_recorded_review' : 'renewal_recorded') || !$updated || $updated['status'] !== $expectedStatus
                || (int)$updated['billing_access_hold'] !== ($delayed ? 1 : 0)
                || $updated['expires_at'] <= $now || $updated['expires_at'] !== $updated['updates_until']
                || software_subscription_settle($details, $tx) !== 'replay') {
                throw new RuntimeException('Renewal or idempotent replay did not preserve and extend the original grant.');
            }
            $result = ['state' => $state];
        }
        break;
    default:
        throw new RuntimeException('Unknown Cajun Web test operation.');
}
echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
