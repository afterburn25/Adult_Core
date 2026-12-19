<?php

declare(strict_types=1);

namespace AdultCore\Support;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

/**
 * Verifies a private, signed ten-gate commercial acceptance set for one exact
 * artifact candidate. Cryptographic validity does not establish that a claim
 * is truthful or that a signer has authority; the policy key fingerprint must
 * be established through an independent trust ceremony.
 */
final class CommercialAcceptance
{
    private const TRUST_LIMITATION = 'Cryptographic verification does not establish evidence truth or signer authority; independently establish the policy-key pin and reviewer authority.';

    public const ROLES = [
        1 => 'licensing_reviewer',
        2 => 'deployment_reviewer',
        3 => 'identity_consent_reviewer',
        4 => 'payments_reviewer',
        5 => 'content_safety_legal_reviewer',
        6 => 'video_infrastructure_reviewer',
        7 => 'extension_security_reviewer',
        8 => 'ux_accessibility_reviewer',
        9 => 'recovery_operations_reviewer',
        10 => 'independent_release_certifier',
    ];

    public const CRITERIA = [
        1 => [
            'cwp_six_product_catalog_terms',
            'real_license_positive_negative_controls',
            'monthly_annual_lifecycle',
            'core_upgrade_revocation',
            'paid_addon_lifecycle',
        ],
        2 => [
            'lite_cpanel_install_upgrade_restore',
            'pro_vps_install_upgrade_restore',
            'tls_proxy_and_private_path_security',
            'edition_capability_and_disabled_features',
        ],
        3 => [
            'approved_age_identity_provider',
            'member_age_identity_lifecycle',
            'performer_consent_withdrawal_retention',
            'real_host_records_audit',
        ],
        4 => [
            'approved_adult_payment_processor',
            'subscription_checkout_renewal_failure_cancel',
            'purchase_refund_chargeback_access',
            'settlement_reconciliation',
        ],
        5 => [
            'contracted_malware_scanner',
            'creator_upload_gallery_publication',
            'moderation_takedown_notice_appeal',
            'legal_retention_erasure_operations',
            'provider_aware_crash_safe_disposition',
        ],
        6 => [
            'production_vps_supervisor_drain',
            'content_permitted_media_storage',
            'cross_browser_hls_and_download',
            'streaming_download_load_monitoring',
            'worker_database_quiescence',
            'ffmpeg_provider_security_review',
        ],
        7 => [
            'data_addon_lifecycle',
            'pro_guest_confinement',
            'license_edition_host_compatibility',
            'signed_core_update_rollback',
            'extension_security_review',
        ],
        8 => [
            'visual_builder_lite_pro',
            'creator_dashboard',
            'member_tier_and_account',
            'real_host_mobile_keyboard_accessibility',
            'pro_authenticated_cross_browser_playback',
            'provider_purchase_refund_access_lifecycle',
        ],
        9 => [
            'offsite_encrypted_backup_retention',
            'lite_cpanel_disaster_restore',
            'pro_vps_disaster_restore',
            'migration_cutover_rollback',
            'power_loss_fault_injection',
            'independent_writer_worker_quiescence',
            'monitoring_and_operational_rollback',
        ],
        10 => [
            'independent_security_audit',
            'privacy_and_compliance_audit',
            'accessibility_audit',
            'performance_and_load_acceptance',
            'incident_response_exercise',
            'documentation_and_support_review',
            'prior_nine_gate_receipts',
        ],
    ];

    /** @return array<string,mixed> */
    public static function verify(
        string $candidateJson,
        string $policyJson,
        string $policySignature,
        string $policyPublicKey,
        string $trustedPolicyKeyFingerprint,
        string $acceptanceDirectory,
        ?int $now = null
    ): array {
        [$candidate, $candidateHash, $policy, $now] = self::authenticateInputs(
            $candidateJson, $policyJson, $policySignature, $policyPublicKey,
            $trustedPolicyKeyFingerprint, $now
        );
        $root = self::privateDirectory($acceptanceDirectory, 'acceptance set');
        $expectedGates = [];
        for ($gate = 1; $gate <= 10; ++$gate) {
            $expectedGates[] = sprintf('gate-%02d', $gate);
        }
        self::exactDirectoryEntries($root, $expectedGates, 'acceptance set');

        $gateReports = [];
        foreach ($policy['gates'] as $index => $gatePolicy) {
            $gateReports[] = self::gate(
                $root,
                $index + 1,
                $gatePolicy,
                $candidateHash,
                $policy['issued_at_utc'],
                $policy['expires_at_utc'],
                $now
            );
        }

        return [
            'schema' => 'adult-core-commercial-acceptance-set-verification-v1',
            'candidate_sha256' => $candidateHash,
            'candidate' => $candidate,
            'policy' => [
                'trusted_key_sha256' => $trustedPolicyKeyFingerprint,
                'issued_at_utc' => $policy['issued_at_utc'],
                'expires_at_utc' => $policy['expires_at_utc'],
            ],
            'gates' => $gateReports,
            'accepted_gate_count' => 10,
            'open_gate_count' => 0,
            'all_gate_receipts_verified' => true,
            'candidate_ready_for_owner_authorization' => true,
            'owner_authorized' => false,
            'publication_authorized' => false,
            'production_ready' => false,
            'trust_limitation' => self::TRUST_LIMITATION,
        ];
    }

    /** @return array<string,mixed> */
    public static function verifyGate(
        int $gate,
        string $candidateJson,
        string $policyJson,
        string $policySignature,
        string $policyPublicKey,
        string $trustedPolicyKeyFingerprint,
        string $acceptanceDirectory,
        ?int $now = null
    ): array {
        if ($gate < 1 || $gate > 9) {
            throw new RuntimeException('Individual receipt verification supports gates 1 through 9.');
        }
        [$candidate, $candidateHash, $policy, $now] = self::authenticateInputs(
            $candidateJson, $policyJson, $policySignature, $policyPublicKey,
            $trustedPolicyKeyFingerprint, $now
        );
        $root = self::privateDirectory($acceptanceDirectory, 'acceptance set');
        $receipt = self::gate(
            $root, $gate, $policy['gates'][$gate - 1], $candidateHash,
            $policy['issued_at_utc'], $policy['expires_at_utc'], $now
        );
        return [
            'schema' => 'adult-core-commercial-gate-receipt-verification-v1',
            'candidate_sha256' => $candidateHash,
            'candidate' => $candidate,
            'receipt' => $receipt,
            'all_gate_receipts_verified' => false,
            'candidate_ready_for_owner_authorization' => false,
            'owner_authorized' => false,
            'publication_authorized' => false,
            'production_ready' => false,
            'trust_limitation' => self::TRUST_LIMITATION,
        ];
    }

    /** @return array{array<string,mixed>,string,array<string,mixed>,int} */
    private static function authenticateInputs(
        string $candidateJson,
        string $policyJson,
        string $policySignature,
        string $policyPublicKey,
        string $trustedPolicyKeyFingerprint,
        ?int $now
    ): array {
        $now ??= time();
        if ($now < 1 || strlen($candidateJson) < 1 || strlen($candidateJson) > 16384
            || strlen($policyJson) < 1 || strlen($policyJson) > 65536
            || strlen($policySignature) < 1 || strlen($policySignature) > 8192
            || strlen($policyPublicKey) < 1 || strlen($policyPublicKey) > 8192
            || !self::isHash($trustedPolicyKeyFingerprint)) {
            throw new RuntimeException('Invalid commercial acceptance input.');
        }

        $candidate = self::candidate($candidateJson);
        $candidateHash = hash('sha256', $candidateJson);
        $policyKey = self::publicKey(
            $policyPublicKey,
            $trustedPolicyKeyFingerprint,
            'Acceptance policy key'
        );
        if (hash_equals($candidate['publisher_public_key_sha256'], $trustedPolicyKeyFingerprint)) {
            throw new RuntimeException('Acceptance policy authority must be independent of the publisher key.');
        }
        self::signature($policyJson, $policySignature, $policyKey, 'Acceptance policy');
        $policy = self::policy($policyJson, $candidateHash, $now);

        $reviewerFingerprints = [];
        foreach ($policy['gates'] as $index => $gatePolicy) {
            $gate = $index + 1;
            if (!is_array($gatePolicy) || array_keys($gatePolicy) !== [
                'gate', 'reviewer_role', 'reviewer_key_sha256',
            ] || $gatePolicy['gate'] !== $gate
                || $gatePolicy['reviewer_role'] !== self::ROLES[$gate]
                || !is_string($gatePolicy['reviewer_key_sha256'])
                || !self::isHash($gatePolicy['reviewer_key_sha256'])) {
                throw new RuntimeException('Acceptance policy gate trust is invalid.');
            }
            $fingerprint = $gatePolicy['reviewer_key_sha256'];
            if (isset($reviewerFingerprints[$fingerprint])) {
                throw new RuntimeException('Each commercial gate requires a distinct reviewer key.');
            }
            if (hash_equals($fingerprint, $trustedPolicyKeyFingerprint)
                || hash_equals($fingerprint, $candidate['publisher_public_key_sha256'])) {
                throw new RuntimeException('Reviewer keys must be independent of policy and publisher keys.');
            }
            $reviewerFingerprints[$fingerprint] = true;
        }

        return [$candidate, $candidateHash, $policy, $now];
    }

    /** @return array<string,mixed> */
    private static function candidate(string $json): array
    {
        $data = self::decode($json, 8, 'candidate identity');
        if (array_keys($data) !== [
            'schema', 'version', 'source_commit', 'source_zip_sha256',
            'upgrade_zip_sha256', 'source_manifest_sha256',
            'upgrade_manifest_sha256', 'publisher_public_key_sha256',
        ] || $data['schema'] !== 'adult-core-candidate-identity-v1'
            || !is_string($data['version'])
            || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/D', $data['version'])
            || !is_string($data['source_commit'])
            || !preg_match('/^[a-f0-9]{40}$/D', $data['source_commit'])) {
            throw new RuntimeException('Commercial candidate identity is invalid.');
        }
        foreach ([
            'source_zip_sha256', 'upgrade_zip_sha256', 'source_manifest_sha256',
            'upgrade_manifest_sha256', 'publisher_public_key_sha256',
        ] as $field) {
            if (!is_string($data[$field]) || !self::isHash($data[$field])) {
                throw new RuntimeException('Commercial candidate identity is invalid.');
            }
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private static function policy(string $json, string $candidateHash, int $now): array
    {
        $data = self::decode($json, 12, 'acceptance policy');
        if (array_keys($data) !== [
            'schema', 'candidate_sha256', 'issued_at_utc', 'expires_at_utc', 'gates',
        ] || $data['schema'] !== 'adult-core-commercial-acceptance-policy-v1'
            || $data['candidate_sha256'] !== $candidateHash
            || !is_string($data['issued_at_utc'])
            || !is_string($data['expires_at_utc'])
            || !is_array($data['gates']) || !array_is_list($data['gates'])
            || count($data['gates']) !== 10) {
            throw new RuntimeException('Commercial acceptance policy is invalid.');
        }
        $issued = self::timestamp($data['issued_at_utc'], 'policy issue time');
        $expires = self::timestamp($data['expires_at_utc'], 'policy expiry time');
        if ($issued > $now || $expires <= $now || $expires <= $issued
            || $expires - $issued > 366 * 86400) {
            throw new RuntimeException('Commercial acceptance policy is not currently valid.');
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private static function gate(
        string $root,
        int $gate,
        array $gatePolicy,
        string $candidateHash,
        string $policyIssuedAt,
        string $policyExpiresAt,
        int $now
    ): array {
        $directory = self::privateDirectory(
            $root . '/' . sprintf('gate-%02d', $gate),
            'gate acceptance'
        );
        self::exactDirectoryEntries(
            $directory,
            ['acceptance.json', 'acceptance.sig', 'evidence', 'reviewer.pem'],
            'gate acceptance'
        );
        $evidenceDirectory = self::privateDirectory($directory . '/evidence', 'gate evidence');
        $recordJson = self::readPrivateFile($directory . '/acceptance.json', 65536);
        $recordSignature = self::readPrivateFile($directory . '/acceptance.sig', 8192);
        $reviewerPem = self::readPrivateFile($directory . '/reviewer.pem', 8192);
        $reviewerKey = self::publicKey(
            $reviewerPem,
            $gatePolicy['reviewer_key_sha256'],
            'Gate reviewer key'
        );
        self::signature($recordJson, $recordSignature, $reviewerKey, 'Gate acceptance');
        $record = self::decode($recordJson, 12, 'gate acceptance record');
        $criteria = self::CRITERIA[$gate];
        if (array_keys($record) !== [
            'schema', 'gate', 'candidate_sha256', 'reviewed_at_utc',
            'reviewer_role', 'checks',
        ] || $record['schema'] !== 'adult-core-commercial-gate-acceptance-v1'
            || $record['gate'] !== $gate
            || $record['candidate_sha256'] !== $candidateHash
            || !is_string($record['reviewed_at_utc'])
            || $record['reviewer_role'] !== self::ROLES[$gate]
            || !is_array($record['checks'])
            || array_keys($record['checks']) !== $criteria) {
            throw new RuntimeException('Gate acceptance record is invalid.');
        }
        $reviewed = self::timestamp($record['reviewed_at_utc'], 'gate review time');
        $policyIssued = self::timestamp($policyIssuedAt, 'policy issue time');
        $policyExpires = self::timestamp($policyExpiresAt, 'policy expiry time');
        if ($reviewed < $policyIssued || $reviewed >= $policyExpires
            || $reviewed > $now || $now - $reviewed > 30 * 86400) {
            throw new RuntimeException('Gate acceptance record is stale or outside policy validity.');
        }

        $expectedEvidence = [];
        foreach ($criteria as $criterion) {
            $expectedEvidence[] = $criterion . '.json';
        }
        self::exactDirectoryEntries($evidenceDirectory, $expectedEvidence, 'gate evidence');
        foreach ($criteria as $criterion) {
            $check = $record['checks'][$criterion];
            if (!is_array($check) || array_keys($check) !== ['result', 'sha256']
                || $check['result'] !== 'pass' || !is_string($check['sha256'])
                || !self::isHash($check['sha256'])) {
                throw new RuntimeException('Gate acceptance criterion is not passing.');
            }
            $evidenceJson = self::readPrivateFile(
                $evidenceDirectory . '/' . $criterion . '.json',
                1048576
            );
            if (!hash_equals($check['sha256'], hash('sha256', $evidenceJson))) {
                throw new RuntimeException('Gate evidence digest does not match its signed acceptance record.');
            }
            self::evidence(
                $evidenceJson,
                $gate,
                $criterion,
                $candidateHash,
                $policyIssued,
                $policyExpires,
                $reviewed,
                $now
            );
        }

        return [
            'gate' => $gate,
            'reviewer_role' => self::ROLES[$gate],
            'reviewer_key_sha256' => $gatePolicy['reviewer_key_sha256'],
            'reviewed_at_utc' => $record['reviewed_at_utc'],
            'acceptance_record_sha256' => hash('sha256', $recordJson),
            'criteria_verified' => $criteria,
            'signed_acceptance_verified' => true,
        ];
    }

    private static function evidence(
        string $json,
        int $gate,
        string $criterion,
        string $candidateHash,
        int $policyIssued,
        int $policyExpires,
        int $reviewed,
        int $now
    ): void {
        $data = self::decode($json, 12, 'commercial evidence');
        if (array_keys($data) !== [
            'schema', 'gate', 'criterion', 'candidate_sha256', 'performed_at_utc',
            'environment', 'outcome', 'independently_witnessed', 'synthetic',
            'secrets_included', 'artifacts', 'findings',
        ] || $data['schema'] !== 'adult-core-commercial-evidence-v1'
            || $data['gate'] !== $gate || $data['criterion'] !== $criterion
            || $data['candidate_sha256'] !== $candidateHash
            || !is_string($data['performed_at_utc'])
            || !self::boundedText($data['environment'] ?? null, 512)
            || $data['outcome'] !== 'pass'
            || $data['independently_witnessed'] !== true
            || $data['synthetic'] !== false
            || $data['secrets_included'] !== false
            || !is_array($data['artifacts']) || !array_is_list($data['artifacts'])
            || count($data['artifacts']) < 1 || count($data['artifacts']) > 32
            || !self::boundedText($data['findings'] ?? null, 4096)) {
            throw new RuntimeException('Commercial evidence claim is invalid or not independently passing.');
        }
        $performed = self::timestamp($data['performed_at_utc'], 'evidence performance time');
        if ($performed < $policyIssued || $performed >= $policyExpires
            || $performed > $reviewed || $performed > $now
            || $now - $performed > 90 * 86400) {
            throw new RuntimeException('Commercial evidence is stale or outside the acceptance window.');
        }
        $labels = [];
        foreach ($data['artifacts'] as $artifact) {
            if (!is_array($artifact) || array_keys($artifact) !== ['label', 'sha256']
                || !is_string($artifact['label'])
                || !preg_match('/^[a-z0-9][a-z0-9._-]{0,79}$/D', $artifact['label'])
                || !is_string($artifact['sha256']) || !self::isHash($artifact['sha256'])
                || isset($labels[$artifact['label']])) {
                throw new RuntimeException('Commercial evidence artifact reference is invalid.');
            }
            $labels[$artifact['label']] = true;
        }
    }

    /** @return array<string,mixed> */
    private static function decode(string $json, int $depth, string $label): array
    {
        try {
            $data = json_decode($json, true, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid ' . $label . ' JSON.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Invalid ' . $label . ' JSON.');
        }
        return $data;
    }

    /** @return \OpenSSLAsymmetricKey */
    private static function publicKey(string $pem, string $fingerprint, string $label): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || ($details['bits'] ?? 0) < 2048 || !is_string($details['key'] ?? null)
            || !hash_equals($fingerprint, hash('sha256', $details['key']))) {
            throw new RuntimeException($label . ' is invalid or not independently pinned.');
        }
        return $key;
    }

    private static function signature(
        string $bytes,
        string $signatureBase64,
        \OpenSSLAsymmetricKey $key,
        string $label
    ): void {
        $signature = base64_decode(trim($signatureBase64), true);
        if (!is_string($signature)
            || openssl_verify($bytes, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException($label . ' signature is invalid.');
        }
    }

    private static function timestamp(string $value, string $label): int
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) {
            throw new RuntimeException('Invalid ' . $label . '.');
        }
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s\Z',
            $value,
            new DateTimeZone('UTC')
        );
        if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new RuntimeException('Invalid ' . $label . '.');
        }
        return $date->getTimestamp();
    }

    private static function boundedText(mixed $value, int $limit): bool
    {
        return is_string($value) && strlen($value) >= 1 && strlen($value) <= $limit
            && trim($value) === $value && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }

    private static function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function privateDirectory(string $path, string $label): string
    {
        clearstatcache(true, $path);
        $meta = @lstat($path);
        $real = realpath($path);
        if (!is_array($meta) || ($meta['mode'] & 0170000) !== 0040000
            || is_link($path) || $real === false || $real === DIRECTORY_SEPARATOR
            || ($meta['mode'] & 0077) !== 0) {
            throw new RuntimeException(ucfirst($label) . ' directory must be private and local.');
        }
        return str_replace('\\', '/', $real);
    }

    /** @param list<string> $expected */
    private static function exactDirectoryEntries(string $directory, array $expected, string $label): void
    {
        $actual = array_values(array_filter(
            scandir($directory) ?: [],
            static fn(string $name): bool => $name !== '.' && $name !== '..'
        ));
        sort($actual, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new RuntimeException(ucfirst($label) . ' directory inventory is not exact.');
        }
    }

    private static function readPrivateFile(string $path, int $limit): string
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || $before['nlink'] !== 1 || ($before['mode'] & 0077) !== 0
            || $before['size'] < 1 || $before['size'] > $limit || is_link($path)) {
            throw new RuntimeException('Commercial acceptance file is missing, linked, insecure or oversized.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Commercial acceptance file cannot be read.');
        }
        try {
            $opened = fstat($handle);
            $bytes = stream_get_contents($handle, $limit + 1);
            $after = fstat($handle);
            clearstatcache(true, $path);
            $named = @lstat($path);
            foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
                if (!is_array($opened) || !is_array($after) || !is_array($named)
                    || $before[$field] !== $opened[$field]
                    || $opened[$field] !== $after[$field]
                    || $after[$field] !== $named[$field]) {
                    throw new RuntimeException('Commercial acceptance file changed during read.');
                }
            }
            if (!is_string($bytes) || strlen($bytes) !== $before['size']) {
                throw new RuntimeException('Commercial acceptance file length is invalid.');
            }
            return $bytes;
        } finally {
            fclose($handle);
        }
    }
}
