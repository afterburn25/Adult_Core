<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Support\CommercialAcceptance;
use AdultCore\Support\ReleaseReadiness;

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
    [, $publisherPublic, $publisherPin] = $key();
    $reviewers = [];
    for ($gate = 1; $gate <= 10; ++$gate) {
        [$private, $public, $pin] = $key();
        $reviewers[$gate] = ['private' => $private, 'public' => $public, 'pin' => $pin];
    }
    if ($publisherPublic === '') throw new RuntimeException('Invalid publisher fixture.');

    $now = time();
    $performedAt = gmdate('Y-m-d\TH:i:s\Z', $now - 3600);
    $reviewedAt = gmdate('Y-m-d\TH:i:s\Z', $now - 1800);
    $issuedAt = gmdate('Y-m-d\TH:i:s\Z', $now - 7200);
    $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + 14 * 86400);
    $candidate = [
        'schema' => 'adult-core-candidate-identity-v1',
        'version' => '1.0.0-rc.1',
        'source_commit' => str_repeat('a', 40),
        'source_zip_sha256' => hash('sha256', 'source-zip'),
        'upgrade_zip_sha256' => hash('sha256', 'upgrade-zip'),
        'source_manifest_sha256' => hash('sha256', 'source-manifest'),
        'upgrade_manifest_sha256' => hash('sha256', 'upgrade-manifest'),
        'publisher_public_key_sha256' => $publisherPin,
    ];
    $candidateJson = $json($candidate);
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

    echo "Commercial ten-gate acceptance trust, custody, evidence and authorization-boundary checks passed.\n";
} finally {
    $removeTree($base);
}
