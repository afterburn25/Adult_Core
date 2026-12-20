<?php

declare(strict_types=1);

$repository = dirname(__DIR__);
$exporter = $repository . '/scripts/export-theme-signing-candidates.php';
$temporary = sys_get_temp_dir() . '/adult-core-theme-candidate-export-' . bin2hex(random_bytes(8));
$checks = 0;

function candidateExportCheck(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('Theme candidate export test failed: ' . $label);
    }
    ++$checks;
}

/** @param list<string> $arguments @param list<string>|null $output */
function candidateExportRun(array $arguments, ?array &$output = null): int
{
    $lines = [];
    $status = 0;
    exec(implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $lines, $status);
    $output = $lines;
    return $status;
}

function candidateExportRemoveTree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            candidateExportRemoveTree($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($path);
}

/** @return array<string,string> */
function candidateExportHashes(string $root): array
{
    $realRoot = realpath($root);
    if (!is_string($realRoot)) {
        throw new RuntimeException('Could not resolve candidate export test root.');
    }
    $realRoot = rtrim(str_replace('\\', '/', $realRoot), '/') . '/';
    $hashes = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file->isLink() || !$file->isFile()) {
            throw new RuntimeException('Candidate export test found unsafe output.');
        }
        $real = $file->getRealPath();
        if (!is_string($real)) {
            throw new RuntimeException('Candidate export test could not resolve output.');
        }
        $relative = substr(str_replace('\\', '/', $real), strlen($realRoot));
        $hash = hash_file('sha256', $real);
        if (!is_string($hash)) {
            throw new RuntimeException('Candidate export test could not hash output.');
        }
        $hashes[$relative] = $hash;
    }
    ksort($hashes, SORT_STRING);
    return $hashes;
}

$headOutput = [];
candidateExportCheck(candidateExportRun([
    'git', '-C', $repository, 'rev-parse', 'HEAD',
], $headOutput) === 0, 'current Git HEAD is readable');
$head = trim(implode("\n", $headOutput));
candidateExportCheck(preg_match('/^[a-f0-9]{40}$/D', $head) === 1, 'current Git HEAD is exact');
candidateExportCheck(candidateExportRun([
    'bash', '-c', '[[ "$1" =~ ^[0-9a-f]{40}$ ]]', 'sha-guard', $head,
], $output) === 0, 'workflow Bash guard accepts one exact 40-hex SHA');
candidateExportCheck(candidateExportRun([
    'bash', '-c', '[[ "$1" =~ ^[0-9a-f]{40}$ ]]', 'sha-guard', substr($head, 0, 39),
], $output) !== 0, 'workflow Bash guard rejects a 39-hex SHA');

mkdir($temporary, 0700);
try {
    $first = $temporary . '/first';
    $second = $temporary . '/second';
    candidateExportCheck(candidateExportRun([
        PHP_BINARY, $exporter, 'export', $first, $head,
    ], $output) === 0, 'first exact candidate set exports: ' . implode("\n", $output));
    candidateExportCheck(candidateExportRun([
        PHP_BINARY, $exporter, 'export', $second, $head,
    ], $output) === 0, 'second exact candidate set exports: ' . implode("\n", $output));
    candidateExportCheck(candidateExportRun([
        PHP_BINARY, $exporter, 'verify', $first, $head,
    ], $output) === 0, 'candidate set independently verifies: ' . implode("\n", $output));

    $firstHashes = candidateExportHashes($first);
    $secondHashes = candidateExportHashes($second);
    candidateExportCheck($firstHashes === $secondHashes,
        'two complete candidate exports are byte-for-byte deterministic');
    candidateExportCheck(count($firstHashes) === 105,
        'export contains exactly 102 candidate files and three set records');

    $setRaw = file_get_contents($first . '/candidate-set.json');
    $set = is_string($setRaw)
        ? json_decode($setRaw, true, 64, JSON_THROW_ON_ERROR) : null;
    $expectedNames = [
        'midnight-luxury' => 'Midnight Temptation',
        'neon-nights' => 'Neon After Hours',
        'red-velvet' => 'Red Room',
        'pink-obsession' => 'Private Obsession',
        'monochrome' => 'Beautiful Chaos',
        'cyber-afterdark' => 'Velvet Cinema',
    ];
    candidateExportCheck(is_array($set)
        && ($set['schema'] ?? null) === 'adult-core-theme-signing-candidate-set-v1'
        && ($set['source_commit'] ?? null) === $head
        && preg_match('/^[a-f0-9]{40}$/D', (string) ($set['source_tree'] ?? '')) === 1
        && ($set['candidate_count'] ?? null) === 6
        && ($set['authority'] ?? null) === [
            'signed' => false,
            'installable' => false,
            'rights_approved' => false,
            'commercial_approval' => false,
            'production_release_authorized' => false,
            'offline_signature_required' => true,
        ], 'set identity and non-authority are explicit');

    $themeIds = [];
    foreach ($set['themes'] ?? [] as $theme) {
        if (!is_array($theme)) {
            continue;
        }
        $themeIds[] = $theme['id'] ?? null;
        $id = $theme['id'] ?? '';
        candidateExportCheck(is_string($id) && isset($expectedNames[$id])
            && ($theme['display_name'] ?? null) === $expectedNames[$id]
            && ($theme['publisher'] ?? null) === 'adult-core-studio'
            && ($theme['version'] ?? null) === '1.7.0'
            && preg_match('/^[a-f0-9]{64}$/D', (string) ($theme['creator_composition_sha256'] ?? '')) === 1
            && ($theme['file_count'] ?? null) === 17
            && count($theme['files'] ?? []) === 17
            && ($theme['authority'] ?? null) === [
                'signed' => false,
                'installable' => false,
                'publisher_review_required' => true,
                'commercial_approval' => false,
            ], 'exact candidate identity and authority for ' . $id);
    }
    candidateExportCheck($themeIds === array_keys($expectedNames),
        'all six theme candidates retain deterministic catalog order');
    candidateExportCheck(count(array_unique(array_column($set['themes'] ?? [], 'creator_composition_sha256'))) === 6,
        'all six candidate records bind distinct responsive creator compositions');

    $unsafe = [];
    foreach (array_keys($firstHashes) as $path) {
        if (preg_match('/(?:^|\/)(?:package\.sig|[^\/]+\.(?:sig|pem|key|p12|pfx))$/iD', $path) === 1) {
            $unsafe[] = $path;
        }
    }
    candidateExportCheck($unsafe === [], 'no key or signature filename enters the handoff');
    candidateExportCheck(!str_contains((string) file_get_contents($first . '/SIGNING-INSTRUCTIONS.txt'),
        '-----BEGIN PRIVATE KEY-----'), 'instructions contain no private-key material');

    $workflow = file_get_contents($repository . '/.github/workflows/export-theme-signing-candidates.yml');
    $coreVersion = trim((string) file_get_contents($repository . '/VERSION'));
    candidateExportCheck(is_string($workflow)
        && str_contains($workflow, 'permissions:' . "\n" . '  contents: read')
        && str_contains($workflow, "github.ref == 'refs/heads/main'")
        && str_contains($workflow, 'github.actor == github.repository_owner')
        && str_contains($workflow, 'github.triggering_actor == github.repository_owner')
        && str_contains($workflow, 'inputs.exact_main_commit == github.sha')
        && str_contains($workflow, 'test "$(cat VERSION)" = \'' . $coreVersion . '\'')
        && str_contains($workflow, '[[ ! "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]')
        && str_contains($workflow, 'find "$first" -type f | wc -l)" -eq 105')
        && str_contains($workflow, '-----BEGIN .*PRIVATE KEY-----|OPENSSH PRIVATE KEY')
        && str_contains($workflow, 'actions/checkout@11d5960a326750d5838078e36cf38b85af677262')
        && str_contains($workflow, 'shivammathur/setup-php@d52fc211a0436f8839a587b3b5b8efddab4744ea')
        && str_contains($workflow, 'actions/upload-artifact@ea165f8d65b6e75b540449e92b4886f43607fa02')
        && str_contains($workflow, 'retention-days: 30')
        && !str_contains($workflow, 'contents: write')
        && !str_contains($workflow, 'secrets.')
        && !str_contains($workflow, ' build-signed-package.php sign ')
        && !str_contains($workflow, ' build-signed-package.php assemble ')
        && !str_contains($workflow, 'gh release'),
        'manual workflow is owner/main/exact-head/read-only/keyless and action-pinned');

    $instructions = $second . '/SIGNING-INSTRUCTIONS.txt';
    file_put_contents($instructions, (string) file_get_contents($instructions)
        . "\n-----BEGIN ACME-DSA PRIVATE KEY-----\n");
    $sums = $second . '/SHA256SUMS.txt';
    $sumRaw = (string) file_get_contents($sums);
    $sumRaw = preg_replace(
        '/^[a-f0-9]{64}  SIGNING-INSTRUCTIONS\.txt$/m',
        hash_file('sha256', $instructions) . '  SIGNING-INSTRUCTIONS.txt',
        $sumRaw,
    );
    file_put_contents($sums, $sumRaw);
    candidateExportCheck(candidateExportRun([
        PHP_BINARY, $exporter, 'verify', $second, $head,
    ], $output) !== 0, 'candidate verification rejects a custom hyphenated private-key boundary');

    $tamper = $first . '/midnight-luxury/payload/assets/theme.css';
    file_put_contents($tamper, (string) file_get_contents($tamper) . "\n/* tamper */\n");
    candidateExportCheck(candidateExportRun([
        PHP_BINARY, $exporter, 'verify', $first, $head,
    ], $output) !== 0, 'candidate verification rejects changed payload bytes');

    echo "Passed {$checks} Professional Theme candidate export checks.\n";
} finally {
    candidateExportRemoveTree($temporary);
}
