<?php

/** Entered only after the issuer fixture verifies its disposable database and CLI. */
declare(strict_types=1);

require_once CWP_CODE_ROOT . '/app/licenses/software_product_model.php';
require_once CWP_CODE_ROOT . '/app/licenses/software_license_wizard.php';

function cwp_e2e_read_new_core(string $familySku): array
{
    $product = one('SELECT id FROM ' . table('catalog_products') . ' WHERE sku=?', [$familySku . '-BASE']);
    $binding = $product ? software_product_model_for_product((int)$product['id']) : null;
    $group = $binding['group'] ?? null;
    if (!$group || $group['status'] !== 'draft' || $group['visibility'] !== 'private'
        || count($group['editions']) !== 2 || count($group['packages']) !== 1 || count($group['releases']) !== 1
        || $group['packages'][0]['is_published'] || $group['releases'][0]['status'] !== 'draft') {
        throw new RuntimeException('The owner wizard did not retain its two editions and single private package.');
    }
    $offers = [];
    foreach ($group['editions'] as $edition) {
        foreach ($edition['offers'] as $offer) {
            if ($offer['catalog_status'] !== 'draft') {
                throw new RuntimeException('Registration published a catalog offer before approval.');
            }
            $offers[] = $offer['sku'];
        }
    }
    return ['offers' => $offers, 'packages' => count($group['packages']), 'release_id' => $group['releases'][0]['id'],
        'asset_id' => $group['packages'][0]['asset_id']];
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
