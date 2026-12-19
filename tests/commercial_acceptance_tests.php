<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\CommercialCandidateIdentity;
use AdultCore\Support\CommercialAcceptance;
use AdultCore\Support\ReleaseReadiness;
use AdultCore\Support\ReleaseMilestones;

if (DIRECTORY_SEPARATOR !== '/') {
    echo "Commercial acceptance custody tests require POSIX permission semantics; skipped on this host.\n";
    exit(0);
}

$base = sys_get_temp_dir() . '/ac-commercial-acceptance-' . bin2hex(random_bytes(12));
$inputs = $base . '/inputs';
$acceptance = $base . '/acceptance';
foreach ([$base, $inputs, $acceptance] as $directory) {
    if (!mkdir($directory, 0700) || !chmod($directory, 0700)) {
        throw new RuntimeException('Cannot create private commercial acceptance fixture.');
    }
}

$write = static function (string $path, string $bytes): void {
    if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes) || !chmod($path, 0600)) {
        throw new RuntimeException('Cannot write private commercial acceptance fixture.');
    }
};
$key = static function (): array {
    $private = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'private_key_bits' => 2048,
    ]);
    $details = $private === false ? false : openssl_pkey_get_details($private);
    if ($private === false || !is_array($details) || !is_string($details['key'] ?? null)) {
        throw new RuntimeException('Cannot create acceptance test key.');
    }
    return [$private, $details['key'], hash('sha256', $details['key'])];
};
$sign = static function (string $bytes, OpenSSLAsymmetricKey $private): string {
    if (!openssl_sign($bytes, $signature, $private, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Cannot sign commercial acceptance fixture.');
    }
    return base64_encode($signature);
};
$json = static fn(array $data): string => json_encode(
    $data,
    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
);
$reject = static function (callable $operation): void {
    try {
        $operation();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException('Invalid commercial acceptance fixture was accepted.');
};
$run = static function (array $arguments, ?array &$lines = null): int {
    $command = implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($command, $output, $code);
    $lines = $output;
    return $code;
};
$removeTree = static function (string $path) use (&$removeTree): void {
    if (!file_exists($path) && !is_link($path)) return;
    if (is_file($path) || is_link($path)) {
        if (!unlink($path)) throw new RuntimeException('Cannot remove fixture file.');
        return;
    }
    foreach (scandir($path) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') $removeTree($path . '/' . $name);
    }
    if (!rmdir($path)) throw new RuntimeException('Cannot remove fixture directory.');
};

try {
    [$policyPrivate, $policyPublic, $policyPin] = $key();
    [$publisherPrivate, $publisherPublic, $publisherPin] = $key();
    $reviewers = [];
    for ($gate = 1; $gate <= 10; ++$gate) {
        [$private, $public, $pin] = $key();
        $reviewers[$gate] = ['private' => $private, 'public' => $public, 'pin' => $pin];
    }
    if ($publisherPublic === '' || !openssl_pkey_export($publisherPrivate, $publisherPrivatePem)) {
        throw new RuntimeException('Invalid publisher fixture.');
    }

    $root = dirname(__DIR__);
    $publisherPrivatePath = $inputs . '/publisher-private.pem';
    $publisherPublicPath = $inputs . '/publisher-public.pem';
    $sourceZip = $inputs . '/adult-core-source.zip';
    $sourceManifestPath = $inputs . '/source.manifest.json';
    $sourceSignaturePath = $inputs . '/source.manifest.sig';
    $upgradeZip = $inputs . '/adult-core-upgrade.zip';
    $upgradeManifestPath = $inputs . '/upgrade.manifest.json';
    $upgradeSignaturePath = $inputs . '/upgrade.manifest.sig';
    $matrixPath = $inputs . '/accepted-release-matrix.json';
    $setManifestPath = $inputs . '/release-set.json';
    $setSignaturePath = $inputs . '/release-set.sig';
    $write($publisherPrivatePath, $publisherPrivatePem);
    $write($publisherPublicPath, $publisherPublic);

    $execute = static function (array $arguments, string $label) use ($run): void {
        $lines = [];
        if ($run($arguments, $lines) !== 0) {
            throw new RuntimeException($label . ' failed: ' . implode("\n", $lines));
        }
    };
    $execute([PHP_BINARY, $root . '/scripts/build-release.php', $sourceZip],
        'Commercial source fixture build');
    $execute([
        PHP_BINARY, $root . '/scripts/sign-source-release.php',
        $sourceZip, $publisherPrivatePath, $sourceManifestPath, $sourceSignaturePath,
    ], 'Commercial source fixture signing');
    $execute([
        PHP_BINARY, $root . '/scripts/build-upgrade-release.php',
        $sourceZip, $sourceManifestPath, $sourceSignaturePath,
        $publisherPublicPath, $upgradeZip,
    ], 'Commercial upgrade fixture build');
    $execute([
        PHP_BINARY, $root . '/scripts/sign-upgrade-release.php',
        $upgradeZip, $publisherPrivatePath, $upgradeManifestPath, $upgradeSignaturePath,
    ], 'Commercial upgrade fixture signing');

    $readyMatrix = ReleaseMilestones::report();
    $readyMatrix['production_ready'] = true;
    $readyMatrix['open_count'] = 0;
    foreach ($readyMatrix['workstreams'] as &$workstream) {
        $workstream['status'] = 'accepted';
        $workstream['remaining'] = 'No remaining acceptance work in this test-only fixture.';
        $workstream['needs_external'] = false;
    }
    unset($workstream);
    $write($matrixPath, $json($readyMatrix) . "\n");
    $execute([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $sourceZip, $sourceZip . '.sha256', $sourceManifestPath, $sourceSignaturePath,
        $upgradeZip, $upgradeZip . '.sha256', $upgradeManifestPath, $upgradeSignaturePath,
        $matrixPath, $publisherPublicPath, $publisherPrivatePath,
        $setManifestPath, $setSignaturePath,
    ], 'Commercial release-set fixture signing');

    $releaseInput = static function (string $path): string {
        $bytes = file_get_contents($path);
        if (!is_string($bytes)) throw new RuntimeException('Cannot read commercial release fixture.');
        return $bytes;
    };
    $derived = CommercialCandidateIdentity::verifyAndDerive(
        $releaseInput($setManifestPath),
        $releaseInput($setSignaturePath),
        $publisherPublic,
        $sourceZip,
        $releaseInput($sourceZip . '.sha256'),
        $releaseInput($sourceManifestPath),
        $releaseInput($sourceSignaturePath),
        $upgradeZip,
        $releaseInput($upgradeZip . '.sha256'),
        $releaseInput($upgradeManifestPath),
        $releaseInput($upgradeSignaturePath),
        $releaseInput($matrixPath)
    );
    $candidate = $derived['candidate'];
    $candidateJson = $derived['candidate_json'];
    if ($candidate['source_zip_sha256'] !== hash_file('sha256', $sourceZip)
        || $candidate['upgrade_zip_sha256'] !== hash_file('sha256', $upgradeZip)
        || $candidate['source_manifest_sha256'] !== hash('sha256', $releaseInput($sourceManifestPath))
        || $candidate['upgrade_manifest_sha256'] !== hash('sha256', $releaseInput($upgradeManifestPath))
        || $candidate['publisher_public_key_sha256'] !== $publisherPin) {
        throw new RuntimeException('Derived commercial candidate does not match signed artifacts.');
    }
    $deriveLines = [];
    if ($run([
        PHP_BINARY, $root . '/scripts/derive-commercial-candidate.php',
        $sourceZip, $sourceZip . '.sha256', $sourceManifestPath, $sourceSignaturePath,
        $upgradeZip, $upgradeZip . '.sha256', $upgradeManifestPath, $upgradeSignaturePath,
        $matrixPath, $publisherPublicPath, $setManifestPath, $setSignaturePath,
    ], $deriveLines) !== 0 || implode("\n", $deriveLines) . "\n" !== $candidateJson) {
        throw new RuntimeException('Commercial candidate derivation CLI is not exact or deterministic.');
    }

    $now = time();
    $performedAt = gmdate('Y-m-d\TH:i:s\Z', $now - 3600);
    $reviewedAt = gmdate('Y-m-d\TH:i:s\Z', $now - 1800);
    $issuedAt = gmdate('Y-m-d\TH:i:s\Z', $now - 7200);
    $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + 14 * 86400);
    $candidateHash = hash('sha256', $candidateJson);
    $gates = [];
    for ($gate = 1; $gate <= 10; ++$gate) {
        $gates[] = [
            'gate' => $gate,
            'reviewer_role' => CommercialAcceptance::ROLES[$gate],
            'reviewer_key_sha256' => $reviewers[$gate]['pin'],
        ];
    }
    $policy = [
        'schema' => 'adult-core-commercial-acceptance-policy-v1',
        'candidate_sha256' => $candidateHash,
        'issued_at_utc' => $issuedAt,
        'expires_at_utc' => $expiresAt,
        'gates' => $gates,
    ];
    $policyJson = $json($policy);
    $policySignature = $sign($policyJson, $policyPrivate);

    $records = [];
    foreach (CommercialAcceptance::CRITERIA as $gate => $criteria) {
        $gateDirectory = $acceptance . '/' . sprintf('gate-%02d', $gate);
        $evidenceDirectory = $gateDirectory . '/evidence';
        if (!mkdir($gateDirectory, 0700) || !chmod($gateDirectory, 0700)
            || !mkdir($evidenceDirectory, 0700) || !chmod($evidenceDirectory, 0700)) {
            throw new RuntimeException('Cannot create gate acceptance fixture.');
        }
        $checks = [];
        foreach ($criteria as $criterion) {
            $evidence = [
                'schema' => 'adult-core-commercial-evidence-v1',
                'gate' => $gate,
                'criterion' => $criterion,
                'candidate_sha256' => $candidateHash,
                'performed_at_utc' => $performedAt,
                'environment' => 'Fixture representing an independently controlled real-host review.',
                'outcome' => 'pass',
                'independently_witnessed' => true,
                'synthetic' => false,
                'secrets_included' => false,
                'artifacts' => [[
                    'label' => 'private-evidence-bundle',
                    'sha256' => hash('sha256', $gate . ':' . $criterion),
                ]],
                'findings' => 'Test-only signed claim. This fixture does not constitute commercial evidence.',
            ];
            $bytes = $json($evidence);
            $write($evidenceDirectory . '/' . $criterion . '.json', $bytes);
            $checks[$criterion] = ['result' => 'pass', 'sha256' => hash('sha256', $bytes)];
        }
        $record = [
            'schema' => 'adult-core-commercial-gate-acceptance-v1',
            'gate' => $gate,
            'candidate_sha256' => $candidateHash,
            'reviewed_at_utc' => $reviewedAt,
            'reviewer_role' => CommercialAcceptance::ROLES[$gate],
            'checks' => $checks,
        ];
        $recordJson = $json($record);
        $records[$gate] = $record;
        $write($gateDirectory . '/acceptance.json', $recordJson);
        $write($gateDirectory . '/acceptance.sig', $sign($recordJson, $reviewers[$gate]['private']));
        $write($gateDirectory . '/reviewer.pem', $reviewers[$gate]['public']);
    }

    foreach ([
        'candidate.json' => $candidateJson,
        'policy.json' => $policyJson,
        'policy.sig' => $policySignature,
        'policy-authority.pem' => $policyPublic,
    ] as $name => $bytes) {
        $write($inputs . '/' . $name, $bytes);
    }

    $verify = static fn(
        ?string $candidateArg = null,
        ?string $policyArg = null,
        ?string $signatureArg = null,
        ?string $pinArg = null
    ): array => CommercialAcceptance::verify(
        $candidateArg ?? $candidateJson,
        $policyArg ?? $policyJson,
        $signatureArg ?? $policySignature,
        $policyPublic,
        $pinArg ?? $policyPin,
        $acceptance,
        $now
    );

    $report = $verify();
    if ($report['accepted_gate_count'] !== 10 || $report['open_gate_count'] !== 0
        || $report['all_gate_receipts_verified'] !== true
        || $report['candidate_ready_for_owner_authorization'] !== true
        || $report['owner_authorized'] !== false
        || $report['publication_authorized'] !== false
        || $report['production_ready'] !== false
        || count($report['gates']) !== 10
        || ReleaseReadiness::productionReady()) {
        throw new RuntimeException('Verified receipts crossed an authorization boundary.');
    }

    $reject(static fn() => $verify(pinArg: str_repeat('0', 64)));
    $reject(static fn() => $verify(signatureArg: base64_encode(str_repeat('x', 256))));
    $changedCandidate = $candidate;
    $changedCandidate['source_commit'] = str_repeat('b', 40);
    $reject(static fn() => $verify(candidateArg: $json($changedCandidate)));
    $publisherIsPolicy = $candidate;
    $publisherIsPolicy['publisher_public_key_sha256'] = $policyPin;
    $reject(static fn() => $verify(candidateArg: $json($publisherIsPolicy)));

    $publisherIsGate10 = $candidate;
    $publisherIsGate10['publisher_public_key_sha256'] = $reviewers[10]['pin'];
    $publisherIsGate10Json = $json($publisherIsGate10);
    $publisherIsGate10Policy = $policy;
    $publisherIsGate10Policy['candidate_sha256'] = hash('sha256', $publisherIsGate10Json);
    $publisherIsGate10PolicyJson = $json($publisherIsGate10Policy);
    $reject(static fn() => $verify(
        candidateArg: $publisherIsGate10Json,
        policyArg: $publisherIsGate10PolicyJson,
        signatureArg: $sign($publisherIsGate10PolicyJson, $policyPrivate)
    ));

    $expiredPolicy = $policy;
    $expiredPolicy['expires_at_utc'] = gmdate('Y-m-d\TH:i:s\Z', $now - 1);
    $expiredPolicyJson = $json($expiredPolicy);
    $reject(static fn() => $verify(
        policyArg: $expiredPolicyJson,
        signatureArg: $sign($expiredPolicyJson, $policyPrivate)
    ));

    $extra = $acceptance . '/unexpected';
    $write($extra, 'not allowed');
    $reject(static fn() => $verify());
    unlink($extra);

    $movedGate = $base . '/gate-01-saved';
    if (!rename($acceptance . '/gate-01', $movedGate)) throw new RuntimeException('Cannot move fixture gate.');
    try {
        $reject(static fn() => $verify());
    } finally {
        if (!rename($movedGate, $acceptance . '/gate-01')) throw new RuntimeException('Cannot restore fixture gate.');
    }

    $criterion = CommercialAcceptance::CRITERIA[1][0];
    $evidencePath = $acceptance . '/gate-01/evidence/' . $criterion . '.json';
    $originalEvidence = file_get_contents($evidencePath);
    if (!is_string($originalEvidence)) throw new RuntimeException('Cannot read fixture evidence.');
    $write($evidencePath, $originalEvidence . ' ');
    $reject(static fn() => $verify());
    $write($evidencePath, $originalEvidence);

    $extraEvidence = $acceptance . '/gate-01/evidence/unexpected.json';
    $write($extraEvidence, '{}');
    $reject(static fn() => $verify());
    unlink($extraEvidence);

    if (!chmod($evidencePath, 0644)) throw new RuntimeException('Cannot weaken fixture mode.');
    $reject(static fn() => $verify());
    if (!chmod($evidencePath, 0600)) throw new RuntimeException('Cannot restore fixture mode.');

    $originalRecordJson = file_get_contents($acceptance . '/gate-01/acceptance.json');
    $originalRecordSignature = file_get_contents($acceptance . '/gate-01/acceptance.sig');
    if (!is_string($originalRecordJson) || !is_string($originalRecordSignature)) {
        throw new RuntimeException('Cannot preserve signed record fixture.');
    }
    foreach (['synthetic', 'witness', 'outcome'] as $case) {
        $badEvidence = json_decode($originalEvidence, true, 12, JSON_THROW_ON_ERROR);
        if ($case === 'synthetic') $badEvidence['synthetic'] = true;
        if ($case === 'witness') $badEvidence['independently_witnessed'] = false;
        if ($case === 'outcome') $badEvidence['outcome'] = 'fail';
        $badEvidenceJson = $json($badEvidence);
        $write($evidencePath, $badEvidenceJson);
        $badRecord = $records[1];
        $badRecord['checks'][$criterion]['sha256'] = hash('sha256', $badEvidenceJson);
        $badRecordJson = $json($badRecord);
        $write($acceptance . '/gate-01/acceptance.json', $badRecordJson);
        $write(
            $acceptance . '/gate-01/acceptance.sig',
            $sign($badRecordJson, $reviewers[1]['private'])
        );
        $reject(static fn() => $verify());
    }
    $write($evidencePath, $originalEvidence);
    $write($acceptance . '/gate-01/acceptance.json', $originalRecordJson);
    $write($acceptance . '/gate-01/acceptance.sig', $originalRecordSignature);

    $duplicatePolicy = $policy;
    $duplicatePolicy['gates'][1]['reviewer_key_sha256'] = $reviewers[1]['pin'];
    $duplicatePolicyJson = $json($duplicatePolicy);
    $reject(static fn() => $verify(
        policyArg: $duplicatePolicyJson,
        signatureArg: $sign($duplicatePolicyJson, $policyPrivate)
    ));

    $policyAsReviewer = $policy;
    $policyAsReviewer['gates'][0]['reviewer_key_sha256'] = $policyPin;
    $policyAsReviewerJson = $json($policyAsReviewer);
    $reject(static fn() => $verify(
        policyArg: $policyAsReviewerJson,
        signatureArg: $sign($policyAsReviewerJson, $policyPrivate)
    ));

    $staleRecord = $records[2];
    $staleRecord['reviewed_at_utc'] = gmdate('Y-m-d\TH:i:s\Z', $now - 31 * 86400);
    $staleRecordJson = $json($staleRecord);
    $gate2Record = $acceptance . '/gate-02/acceptance.json';
    $gate2Signature = $acceptance . '/gate-02/acceptance.sig';
    $write($gate2Record, $staleRecordJson);
    $write($gate2Signature, $sign($staleRecordJson, $reviewers[2]['private']));
    $reject(static fn() => $verify());
    $restoredRecordJson = $json($records[2]);
    $write($gate2Record, $restoredRecordJson);
    $write($gate2Signature, $sign($restoredRecordJson, $reviewers[2]['private']));

    foreach ([3 => 'future', 4 => 'role', 5 => 'candidate'] as $gate => $case) {
        $badRecord = $records[$gate];
        if ($case === 'future') $badRecord['reviewed_at_utc'] = gmdate('Y-m-d\TH:i:s\Z', $now + 60);
        if ($case === 'role') $badRecord['reviewer_role'] = CommercialAcceptance::ROLES[3];
        if ($case === 'candidate') $badRecord['candidate_sha256'] = str_repeat('0', 64);
        $badRecordJson = $json($badRecord);
        $recordPath = $acceptance . '/' . sprintf('gate-%02d', $gate) . '/acceptance.json';
        $signaturePath = $acceptance . '/' . sprintf('gate-%02d', $gate) . '/acceptance.sig';
        $write($recordPath, $badRecordJson);
        $write($signaturePath, $sign($badRecordJson, $reviewers[$gate]['private']));
        $reject(static fn() => $verify());
        $restoredRecordJson = $json($records[$gate]);
        $write($recordPath, $restoredRecordJson);
        $write($signaturePath, $sign($restoredRecordJson, $reviewers[$gate]['private']));
    }

    $hardlink = $base . '/hardlink-evidence';
    if (!link($evidencePath, $hardlink)) throw new RuntimeException('Cannot create hardlink fixture.');
    try {
        $reject(static fn() => $verify());
    } finally {
        unlink($hardlink);
    }

    $command = implode(' ', array_map('escapeshellarg', [
        PHP_BINARY,
        dirname(__DIR__) . '/scripts/verify-commercial-acceptance.php',
        $inputs . '/candidate.json',
        $inputs . '/policy.json',
        $inputs . '/policy.sig',
        $inputs . '/policy-authority.pem',
        $policyPin,
        $acceptance,
    ]));
    $output = [];
    $exit = 0;
    exec($command . ' 2>&1', $output, $exit);
    $printed = implode("\n", $output);
    if ($exit !== 0 || !str_contains($printed, '"accepted_gate_count": 10')
        || !str_contains($printed, '"owner_authorized": false')
        || !str_contains($printed, '"publication_authorized": false')
        || !str_contains($printed, '"production_ready": false')) {
        throw new RuntimeException('Commercial acceptance CLI rejected valid fixture or crossed authorization boundary.');
    }

    $single = $base . '/individual';
    $gateDirectory = $acceptance . '/gate-01';
    if (!mkdir($single, 0700) || !chmod($single, 0700)
        || !rename($gateDirectory, $single . '/gate-01')) {
        throw new RuntimeException('Cannot isolate individual commercial receipt.');
    }
    try {
        $verifyGate = static fn(int $gate, ?string $pin = null): array => CommercialAcceptance::verifyGate(
            $gate, $candidateJson, $policyJson, $policySignature, $policyPublic,
            $pin ?? $policyPin, $single, $now
        );
        $singleReport = $verifyGate(1);
        if ($singleReport['schema'] !== 'adult-core-commercial-gate-receipt-verification-v1'
            || $singleReport['candidate_sha256'] !== $report['candidate_sha256']
            || $singleReport['receipt'] !== $report['gates'][0]
            || $singleReport['all_gate_receipts_verified'] !== false
            || $singleReport['candidate_ready_for_owner_authorization'] !== false
            || $singleReport['owner_authorized'] !== false
            || $singleReport['publication_authorized'] !== false
            || $singleReport['production_ready'] !== false
            || isset($singleReport['accepted_gate_count'])) {
            throw new RuntimeException('Individual receipt report changed scope or acceptance authority.');
        }
        $reject(static fn() => $verifyGate(1, str_repeat('0', 64)));
        $reject(static fn() => $verifyGate(2));
        $reject(static fn() => $verifyGate(10));

        $arguments = [
            PHP_BINARY, dirname(__DIR__) . '/scripts/verify-commercial-acceptance.php',
            $inputs . '/candidate.json', $inputs . '/policy.json', $inputs . '/policy.sig',
            $inputs . '/policy-authority.pem', $policyPin, $single,
        ];
        if ($run([...$arguments, '--gate=1'], $singleOutput) !== 0
            || !str_contains(implode("\n", $singleOutput), '"signed_acceptance_verified": true')
            || $run($arguments) !== 1
            || $run([...$arguments, '--gate=10']) !== 64) {
            throw new RuntimeException('Receipt CLI did not distinguish individual and complete-set verification.');
        }

        $evidenceFile = $single . '/gate-01/evidence/' . CommercialAcceptance::CRITERIA[1][0] . '.json';
        $evidenceBytes = file_get_contents($evidenceFile);
        if (!is_string($evidenceBytes)) {
            throw new RuntimeException('Cannot read individual gate evidence fixture.');
        }
        $write($evidenceFile, $evidenceBytes . "\n");
        try {
            $reject(static fn() => $verifyGate(1));
        } finally {
            $write($evidenceFile, $evidenceBytes);
        }
    } finally {
        if (!rename($single . '/gate-01', $gateDirectory)) {
            throw new RuntimeException('Cannot return individual receipt fixture.');
        }
    }

    $integratedArguments = static fn(
        string $matrix,
        string $setManifest,
        string $setSignature
    ): array => [
        PHP_BINARY,
        $root . '/scripts/verify-commercial-release-candidate.php',
        $sourceZip, $sourceZip . '.sha256', $sourceManifestPath, $sourceSignaturePath,
        $upgradeZip, $upgradeZip . '.sha256', $upgradeManifestPath, $upgradeSignaturePath,
        $matrix, $publisherPublicPath, $setManifest, $setSignature,
        $inputs . '/policy.json', $inputs . '/policy.sig',
        $inputs . '/policy-authority.pem', $policyPin, $acceptance,
    ];
    $integratedLines = [];
    if ($run(
        $integratedArguments($matrixPath, $setManifestPath, $setSignaturePath),
        $integratedLines
    ) !== 0) {
        throw new RuntimeException('Integrated commercial release candidate CLI rejected valid fixture.');
    }
    $integratedOutput = implode("\n", $integratedLines);
    if (!str_contains($integratedOutput, '"release_set_verified": true')
        || !str_contains($integratedOutput, '"release_matrix_open_gate_count": 0')
        || !str_contains($integratedOutput, '"commercial_acceptance_set_verified": true')
        || !str_contains($integratedOutput, '"accepted_gate_count": 10')
        || !str_contains($integratedOutput, '"owner_authorized": false')
        || !str_contains($integratedOutput, '"publication_authorized": false')
        || !str_contains($integratedOutput, '"production_ready": false')) {
        throw new RuntimeException('Integrated commercial verification crossed an authorization boundary.');
    }

    $tamperedMatrixPath = $inputs . '/tampered-release-matrix.json';
    $write($tamperedMatrixPath, $releaseInput($matrixPath) . ' ');
    if ($run($integratedArguments(
        $tamperedMatrixPath,
        $setManifestPath,
        $setSignaturePath
    )) === 0) {
        throw new RuntimeException('Integrated commercial verification accepted altered matrix bytes.');
    }

    $openMatrixPath = $inputs . '/open-release-matrix.json';
    $openSetManifestPath = $inputs . '/open-release-set.json';
    $openSetSignaturePath = $inputs . '/open-release-set.sig';
    $write($openMatrixPath, $json(ReleaseMilestones::report()) . "\n");
    $execute([
        PHP_BINARY, $root . '/scripts/sign-release-set.php',
        $sourceZip, $sourceZip . '.sha256', $sourceManifestPath, $sourceSignaturePath,
        $upgradeZip, $upgradeZip . '.sha256', $upgradeManifestPath, $upgradeSignaturePath,
        $openMatrixPath, $publisherPublicPath, $publisherPrivatePath,
        $openSetManifestPath, $openSetSignaturePath,
    ], 'Open commercial release-set fixture signing');
    if ($run($integratedArguments(
        $openMatrixPath,
        $openSetManifestPath,
        $openSetSignaturePath
    )) === 0) {
        throw new RuntimeException('Integrated commercial verification accepted a ten-open signed matrix.');
    }

    echo "Commercial ten-gate acceptance trust, custody, evidence and authorization-boundary checks passed.\n";
} finally {
    $removeTree($base);
}
