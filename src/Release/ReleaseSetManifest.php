<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/**
 * Authenticated top-level identity for one source/install + upgrade set.
 * It records readiness evidence but can never grant owner/publication approval.
 */
final class ReleaseSetManifest
{
    private const DOCUMENTS = [
        'README.md',
        'docs/INSTALLATION_LIFECYCLE.md',
        'docs/hosting.md',
        'docs/CONFIGURATION_REFERENCE.md',
        'docs/SYSTEM_REQUIREMENTS.md',
        'docs/LITE_PRO_COMPARISON.md',
        'docs/CAJUN_WEB_PRO_LICENSING.md',
        'docs/CWP_CATALOG_SETUP.md',
        'docs/ADMIN_GUIDE.md',
        'docs/PRIVILEGED_PASSWORD_RECOVERY.md',
        'docs/EXTERNAL_INTEGRATION_READINESS.md',
        'docs/PAYMENT_ADAPTER.md',
        'docs/MEMBER_GUIDE.md',
        'docs/BACKUP_OPERATIONS.md',
        'docs/PORTABLE_BACKUP_RECOVERY.md',
        'docs/PARTIAL_DDL_RECOVERY.md',
        'docs/INCIDENT_RESPONSE.md',
        'docs/RELEASE_DISTRIBUTION.md',
        'docs/SIGNED_SOURCE_RELEASES.md',
        'docs/TESTING.md',
        'docs/VISUAL_LAYOUT_BUILDER.md',
        'docs/PROFESSIONAL_THEMES.md',
        'docs/ADVANCED_CONTENT_MANAGEMENT.md',
        'docs/RELEASE_NOTES_1.0_RC.md',
        'docs/RELEASE_NOTES_1.0.0-BETA.12.md',
        'docs/STAGING_INSTALL_1.0.0-BETA.12.md',
        'docs/STAGING_UPGRADE_1.0.0-BETA.12.md',
        'docs/CHANGELOG.md',
        'docs/RELEASE_GATES.md',
        'docs/WORKSTREAM_ACCEPTANCE.md',
        'docs/COMMERCIAL_ACCEPTANCE_SET.md',
    ];

    public static function create(
        string $sourceZip,
        string $sourceChecksum,
        string $sourceManifest,
        string $sourceSignature,
        string $upgradeZip,
        string $upgradeChecksum,
        string $upgradeManifest,
        string $upgradeSignature,
        string $releaseMatrixJson,
        string $trustedPublicKeyPem
    ): string {
        $sourceHash = self::artifactHash($sourceZip, 'source');
        $upgradeHash = self::artifactHash($upgradeZip, 'upgrade');
        self::checksum($sourceChecksum, $sourceHash, basename($sourceZip));
        self::checksum($upgradeChecksum, $upgradeHash, basename($upgradeZip));

        $source = SourceArchive::verifiedInventory(
            $sourceZip, $sourceManifest, $sourceSignature, $trustedPublicKeyPem
        );
        $upgrade = UpgradeArchive::verifiedInventory(
            $upgradeZip, $upgradeManifest, $upgradeSignature, $trustedPublicKeyPem
        );
        UpgradeArchive::assertExactSourceSubset($source, $upgrade);
        $commit = $source['source_commit'] ?? null;
        if (!is_string($commit) || !preg_match('/^[a-f0-9]{40}$/D', $commit)) {
            throw new RuntimeException('Release set lacks an authenticated source commit.');
        }
        $matrix = self::matrix($releaseMatrixJson);
        $files = [];
        foreach ($source['files'] as $record) {
            $files[$record['path']] = $record['sha256'];
        }
        $documents = [];
        foreach (self::DOCUMENTS as $path) {
            if (!isset($files[$path])) {
                throw new RuntimeException('Release set lacks required signed documentation.');
            }
            $documents[] = ['path' => $path, 'sha256' => $files[$path]];
        }
        $eligible = $matrix['production_ready'] === true && $matrix['open_count'] === 0;
        $document = [
            'format' => 'adult-core-release-set-v1',
            'version' => $source['version'],
            'source_commit' => $commit,
            'publisher_public_key_sha256' => self::publicKeyFingerprint($trustedPublicKeyPem),
            'artifacts' => [
                'source_install' => self::artifact(
                    $sourceZip, $sourceHash, $sourceChecksum,
                    $sourceManifest, $sourceSignature, 'adult-core-release-v1'
                ),
                'runtime_upgrade' => self::artifact(
                    $upgradeZip, $upgradeHash, $upgradeChecksum,
                    $upgradeManifest, $upgradeSignature, 'adult-core-upgrade-v1'
                ),
            ],
            'documentation' => $documents,
            'gate_evidence' => [
                'schema' => 'adult-core-release-workstreams-v1',
                'sha256' => hash('sha256', $releaseMatrixJson),
                'open_gate_count' => $matrix['open_count'],
                'production_ready' => $matrix['production_ready'],
            ],
            'authorization' => [
                'candidate_ready_for_owner_authorization' => $eligible,
                'owner_authorized' => false,
                'publication_authorized' => false,
            ],
        ];
        return json_encode(
            $document,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /** @return array<string,mixed> */
    public static function verify(
        string $signedSetJson,
        string $setSignatureBase64,
        string $trustedPublicKeyPem,
        string $sourceZip,
        string $sourceChecksum,
        string $sourceManifest,
        string $sourceSignature,
        string $upgradeZip,
        string $upgradeChecksum,
        string $upgradeManifest,
        string $upgradeSignature,
        string $releaseMatrixJson
    ): array {
        self::verifySignature($signedSetJson, $setSignatureBase64, $trustedPublicKeyPem);
        $expected = self::create(
            $sourceZip, $sourceChecksum, $sourceManifest, $sourceSignature,
            $upgradeZip, $upgradeChecksum, $upgradeManifest, $upgradeSignature,
            $releaseMatrixJson, $trustedPublicKeyPem
        );
        if (!hash_equals($expected, $signedSetJson)) {
            throw new RuntimeException('Signed release-set manifest does not match supplied evidence.');
        }
        $data = json_decode($expected, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Release-set manifest is invalid.');
        return $data;
    }

    private static function verifySignature(
        string $json, string $signatureBase64, string $publicKeyPem
    ): void {
        if (strlen($json) < 1 || strlen($json) > 262144
            || strlen($signatureBase64) < 1 || strlen($signatureBase64) > 8192
            || strlen($publicKeyPem) < 1 || strlen($publicKeyPem) > 8192) {
            throw new RuntimeException('Invalid signed release-set manifest.');
        }
        $signature = base64_decode(trim($signatureBase64), true);
        $key = openssl_pkey_get_public($publicKeyPem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (!is_string($signature) || !is_array($details)
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || ($details['bits'] ?? 0) < 2048
            || openssl_verify($json, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Untrusted release-set manifest.');
        }
    }

    /** @return array{filename:string,sha256:string,checksum_sha256:string,signed_manifest_sha256:string,signature_sha256:string,manifest_format:string} */
    private static function artifact(
        string $zip,
        string $hash,
        string $checksum,
        string $manifest,
        string $signature,
        string $format
    ): array {
        $filename = basename($zip);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.zip$/D', $filename)) {
            throw new RuntimeException('Release artifact filename is unsafe.');
        }
        return [
            'filename' => $filename,
            'sha256' => $hash,
            'checksum_sha256' => hash('sha256', $checksum),
            'signed_manifest_sha256' => hash('sha256', $manifest),
            'signature_sha256' => hash('sha256', $signature),
            'manifest_format' => $format,
        ];
    }

    private static function artifactHash(string $path, string $label): string
    {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Release ' . $label . ' ZIP is missing or unsafe.');
        }
        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new RuntimeException('Release ' . $label . ' ZIP could not be hashed.');
        }
        return $hash;
    }

    private static function publicKeyFingerprint(string $pem): string
    {
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if (!is_array($details) || !is_string($details['key'] ?? null)
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || ($details['bits'] ?? 0) < 2048) {
            throw new RuntimeException('Release-set publisher key is invalid.');
        }
        return hash('sha256', $details['key']);
    }

    private static function checksum(string $bytes, string $hash, string $filename): void
    {
        if ($bytes !== $hash . '  ' . $filename . "\n") {
            throw new RuntimeException('Release-set checksum is invalid.');
        }
    }

    /** @return array{production_ready:bool,open_count:int} */
    private static function matrix(string $json): array
    {
        if (strlen($json) < 1 || strlen($json) > 262144) {
            throw new RuntimeException('Release gate evidence has an invalid size.');
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Release gate evidence is invalid.');
        }
        if (!is_array($data)
            || ($data['schema'] ?? null) !== 'adult-core-release-workstreams-v1'
            || !is_bool($data['production_ready'] ?? null)
            || !is_int($data['open_count'] ?? null)
            || $data['open_count'] < 0 || $data['open_count'] > 10
            || !is_array($data['workstreams'] ?? null)
            || !array_is_list($data['workstreams'])
            || count($data['workstreams']) !== 10) {
            throw new RuntimeException('Release gate evidence is invalid.');
        }
        $open = 0;
        foreach ($data['workstreams'] as $index => $item) {
            if (!is_array($item) || ($item['id'] ?? null) !== $index + 1
                || !is_string($item['name'] ?? null) || trim($item['name']) === ''
                || !is_string($item['status'] ?? null)
                || !in_array($item['status'], [
                    'accepted', 'external_acceptance_pending', 'incomplete', 'blocked',
                ], true)
                || !is_string($item['implemented'] ?? null)
                || trim($item['implemented']) === ''
                || !is_string($item['remaining'] ?? null)
                || trim($item['remaining']) === ''
                || !is_bool($item['needs_external'] ?? null)) {
                throw new RuntimeException('Release gate evidence workstream is invalid.');
            }
            if ($item['status'] === 'accepted' && $item['needs_external'] === true) {
                throw new RuntimeException('Accepted release gate still needs external evidence.');
            }
            if ($item['status'] !== 'accepted') ++$open;
        }
        if ($open !== $data['open_count']
            || ($data['production_ready'] === true && $open !== 0)) {
            throw new RuntimeException('Release gate evidence readiness is inconsistent.');
        }
        return [
            'production_ready' => $data['production_ready'],
            'open_count' => $data['open_count'],
        ];
    }
}
