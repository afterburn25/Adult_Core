<?php

/** Entered only after the issuer fixture verifies its disposable database and CLI. */
declare(strict_types=1);

require_once CWP_CODE_ROOT . '/app/licenses/software_onboarding.php';
require_once CWP_CODE_ROOT . '/app/licenses/software_license_wizard.php';

function cwp_e2e_create_new_core(string $familySku, string $password): array
{
    $name = 'Novel ' . substr($familySku, strlen('SOFTWARE-NOVEL-'));
    software_product_model_prepare($password);
    software_onboarding_prepare();
    $wizard = software_onboarding_wizard_seed();
    $wizard['completed_step'] = 3;
    $wizard['name'] = $name;
    $wizard['description'] = 'A new independently developed software family for disposable issuer tests.';
    $wizard['editions'] = [];
    foreach (['Base', 'Plus'] as $index => $editionName) {
        $editionKey = 'edition-' . ($index + 1);
        $rules = software_onboarding_wizard_rule_defaults();
        $rules['max_installations'] = $index + 1;
        $wizard['editions'][] = ['key' => $editionKey, 'name' => $editionName,
            'description' => 'Disposable ' . $editionName . ' edition', 'rules' => $rules];
        foreach (['once' => 4900, 'month' => 900, 'year' => 9000] as $term => $amount) {
            $wizard['offers'][] = ['edition_key' => $editionKey, 'billing_term' => $term,
                'amount_cents' => $amount, 'trial_days' => 0];
        }
    }
    $wizard['release'] = ['version' => '1.0.0', 'release_notes' => 'Initial disposable package',
        'installation_instructions' => 'Use the registered hostname and product code.', 'upgrade_enabled' => false];
    $wizard = software_onboarding_wizard_store($wizard);
    $package = config()['storage'] . '/new-core-fixture.zip';
    $zip = new ZipArchive();
    if ($zip->open($package, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create the disposable universal archive.');
    }
    try {
        $zip->addFromString('cajunwebpro.json', json_encode(['title' => $name, 'version' => '1.0.0'], JSON_THROW_ON_ERROR));
        $zip->addFromString('README.txt', 'Disposable fixture package');
    } finally {
        $zip->close();
    }
    try {
        $staged = software_onboarding_stage($package, 'new-core-fixture.zip', false, 0, $wizard);
    } finally {
        unlink($package);
    }
    $wizard['completed_step'] = 4;
    $wizard['request_key'] = $staged['request_key'];
    $wizard = software_onboarding_wizard_store($wizard);
    $identity = $_SESSION['software_product_wizard_identity'];
    $metadata = $staged['metadata'];
    $metadata['package_role'] = 'full';
    $metadata['counterpart_request_key'] = null;
    $metadata['draft_key'] = $identity['request_key'];
    $metadata['draft_revision'] = $identity['revision'];
    $metadata['draft_document_hash'] = $identity['document_hash'];
    query('UPDATE ' . table('software_upload_requests') . ' SET metadata=? WHERE id=?',
        [json_encode($metadata, JSON_THROW_ON_ERROR), (int)$staged['id']]);
    $binding = software_onboarding_wizard_form_binding($wizard);
    $review = software_onboarding_wizard_bound_draft([
        'wizard_draft_key' => $binding['draft_key'], 'wizard_draft_revision' => (string)$binding['revision'],
        'wizard_document_hash' => $binding['document_hash'], 'wizard_form_token' => $binding['form_token'],
    ]);
    if ($review['request_key'] !== $staged['request_key'] || !software_onboarding_wizard_post_recovery_allowed()) {
        throw new RuntimeException('New-product review did not bind its uploaded package.');
    }
    $created = software_onboarding_finish($staged['request_key'], []);
    $replay = software_onboarding_finish($staged['request_key'], []);
    $group = software_product_model_group_record((int)$created['group_id']);
    if ($created['variant_count'] !== 6 || count($created['asset_ids']) !== 1 || count($group['editions']) !== 2
        || count($group['packages']) !== 1 || count($group['releases']) !== 1 || !$replay['reused']
        || $replay['group_id'] !== $created['group_id'] || $replay['release_id'] !== $created['release_id']) {
        throw new RuntimeException('New-product creation did not retain six offers and a single reusable package.');
    }
    $offers = [];
    foreach ($group['editions'] as $edition) {
        foreach ($edition['offers'] as $offer) $offers[] = $offer['sku'];
    }
    return ['offers' => $offers, 'packages' => count($group['packages']), 'release_id' => (int)$created['release_id']];
}

function cwp_e2e_issue_new_core_license(string $sku, string $domain): array
{
    query('DELETE FROM ' . table('rate_limits')); // Start the independent product scenario's test rate window.
    $selected = software_license_wizard_selected_for_product(software_license_wizard_current_catalog($sku), $sku);
    $term = $selected['product']['term'];
    $rules = $selected['product']['rules'];
    if (!is_array($rules) || $rules['domain_mode'] !== 'required') throw new RuntimeException('New offer lost its edition policy.');
    $kind = $term === 'once' ? 'standard' : 'temporary';
    $expiry = $term === 'once' ? null : gmdate('Y-m-d H:i:s', time() + ($term === 'year' ? 365 : 30) * 86400);
    $review = software_grant_manual_review(1, $sku, $kind, 'Disposable buyer', $domain, $expiry);
    if ($review['product']['sku'] !== $sku || $review['product']['billing_term'] !== $term
        || $review['edition_rules']['max_installations'] !== $rules['max_installations']) {
        throw new RuntimeException('Issuer review did not retain the exact generic offer policy.');
    }
    db()->beginTransaction();
    try {
        $grant = software_grant_create(1, $sku, $kind, $review['license']['licensee'], $domain, $expiry, 1,
            editionRules: $rules);
        db()->commit();
    } catch (Throwable $error) {
        if (db()->inTransaction()) db()->rollBack();
        throw $error;
    }
    $stored = one('SELECT expires_at,max_installations,invoice_id FROM ' . table('software_entitlements')
        . ' WHERE license_id=?', [$grant['id']]);
    if (!$stored || $stored['expires_at'] !== $review['license']['expires_at']
        || (int)$stored['max_installations'] !== $rules['max_installations'] || $stored['invoice_id'] !== null) {
        throw new RuntimeException('New grant did not persist its reviewed manual terms.');
    }
    return ['key' => $grant['key'], 'term' => $term, 'seats' => (int)$stored['max_installations']];
}
