<?php

declare(strict_types=1);

namespace AdultCore\Release;

use AdultCore\Support\CommercialAcceptance;
use RuntimeException;

/** Verifies artifacts, the signed zero-open matrix, and all private commercial receipts together. */
final class CommercialReleaseCandidate
{
    /** @return array<string,mixed> */
    public static function verify(
        string $signedSetJson,
        string $setSignatureBase64,
        string $publisherPublicKeyPem,
        string $sourceZip,
        string $sourceChecksum,
        string $sourceManifest,
        string $sourceSignature,
        string $upgradeZip,
        string $upgradeChecksum,
        string $upgradeManifest,
        string $upgradeSignature,
        string $releaseMatrixJson,
        string $policyJson,
        string $policySignature,
        string $policyPublicKey,
        string $trustedPolicyKeyFingerprint,
        string $acceptanceDirectory,
        ?int $now = null
    ): array {
        $derived = CommercialCandidateIdentity::verifyAndDerive(
            $signedSetJson,
            $setSignatureBase64,
            $publisherPublicKeyPem,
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
        $set = $derived['release_set'];
        $gateEvidence = $set['gate_evidence'] ?? null;
        $authorization = $set['authorization'] ?? null;
        if (!is_array($gateEvidence) || !is_array($authorization)
            || ($gateEvidence['open_gate_count'] ?? null) !== 0
            || ($gateEvidence['production_ready'] ?? null) !== true
            || ($authorization['candidate_ready_for_owner_authorization'] ?? null) !== true
            || ($authorization['owner_authorized'] ?? null) !== false
            || ($authorization['publication_authorized'] ?? null) !== false) {
            throw new RuntimeException('Signed release-set matrix is not complete for commercial review.');
        }
        $acceptance = CommercialAcceptance::verify(
            $derived['candidate_json'],
            $policyJson,
            $policySignature,
            $policyPublicKey,
            $trustedPolicyKeyFingerprint,
            $acceptanceDirectory,
            $now
        );
        if (($acceptance['candidate_sha256'] ?? null)
                !== hash('sha256', $derived['candidate_json'])
            || ($acceptance['accepted_gate_count'] ?? null) !== 10
            || ($acceptance['open_gate_count'] ?? null) !== 0
            || ($acceptance['all_gate_receipts_verified'] ?? null) !== true
            || ($acceptance['candidate_ready_for_owner_authorization'] ?? null) !== true
            || ($acceptance['owner_authorized'] ?? null) !== false
            || ($acceptance['publication_authorized'] ?? null) !== false
            || ($acceptance['production_ready'] ?? null) !== false) {
            throw new RuntimeException('Commercial receipt verification is incomplete or inconsistent.');
        }
        return [
            'schema' => 'adult-core-commercial-release-candidate-verification-v1',
            'version' => $derived['candidate']['version'],
            'source_commit' => $derived['candidate']['source_commit'],
            'release_set_sha256' => hash('sha256', $signedSetJson),
            'release_matrix_sha256' => $gateEvidence['sha256'],
            'candidate_sha256' => $acceptance['candidate_sha256'],
            'candidate' => $derived['candidate'],
            'release_set_verified' => true,
            'release_matrix_open_gate_count' => 0,
            'commercial_acceptance_set_verified' => true,
            'gates' => $acceptance['gates'],
            'accepted_gate_count' => 10,
            'open_gate_count' => 0,
            'candidate_ready_for_owner_authorization' => true,
            'owner_authorized' => false,
            'publication_authorized' => false,
            'production_ready' => false,
            'trust_limitation' => $acceptance['trust_limitation'],
        ];
    }
}
