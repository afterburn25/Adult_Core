<?php

declare(strict_types=1);

namespace AdultCore\Release;

use RuntimeException;

/** Derives one canonical commercial candidate identity from authenticated release-set evidence. */
final class CommercialCandidateIdentity
{
    /** @return array{release_set:array<string,mixed>,candidate:array<string,string>,candidate_json:string} */
    public static function verifyAndDerive(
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
        $set = ReleaseSetManifest::verify(
            $signedSetJson,
            $setSignatureBase64,
            $trustedPublicKeyPem,
            $sourceZip,
            $sourceChecksum,
            $sourceManifest,
            $sourceSignature,
            $upgradeZip,
            $upgradeChecksum,
            $upgradeManifest,
            $upgradeSignature,
            $releaseMatrixJson
        );
        $source = $set['artifacts']['source_install'] ?? null;
        $upgrade = $set['artifacts']['runtime_upgrade'] ?? null;
        if (($set['format'] ?? null) !== 'adult-core-release-set-v1'
            || !is_string($set['version'] ?? null)
            || !preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/D', $set['version'])
            || !is_string($set['source_commit'] ?? null)
            || !preg_match('/^[a-f0-9]{40}$/D', $set['source_commit'])
            || !self::hash($set['publisher_public_key_sha256'] ?? null)
            || !is_array($source) || !is_array($upgrade)
            || !self::hash($source['sha256'] ?? null)
            || !self::hash($source['signed_manifest_sha256'] ?? null)
            || !self::hash($upgrade['sha256'] ?? null)
            || !self::hash($upgrade['signed_manifest_sha256'] ?? null)) {
            throw new RuntimeException('Authenticated release set cannot identify a commercial candidate.');
        }
        $candidate = [
            'schema' => 'adult-core-candidate-identity-v1',
            'version' => $set['version'],
            'source_commit' => $set['source_commit'],
            'source_zip_sha256' => $source['sha256'],
            'upgrade_zip_sha256' => $upgrade['sha256'],
            'source_manifest_sha256' => $source['signed_manifest_sha256'],
            'upgrade_manifest_sha256' => $upgrade['signed_manifest_sha256'],
            'publisher_public_key_sha256' => $set['publisher_public_key_sha256'],
        ];
        $json = json_encode(
            $candidate,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
        return ['release_set' => $set, 'candidate' => $candidate, 'candidate_json' => $json];
    }

    private static function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
}
