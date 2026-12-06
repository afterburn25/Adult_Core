<?php

declare(strict_types=1);

/**
 * Maintainer-only export/verification for the six unsigned Professional Theme
 * signing candidates. This tool never reads a key, creates a signature, or
 * emits an installable package ZIP.
 */

const THEME_CANDIDATE_SET_SCHEMA = 'adult-core-theme-signing-candidate-set-v1';
const THEME_CANDIDATE_VERSION = '1.5.0';
const THEME_CREATOR_ROLES = [
    'hero_cutout_primary', 'hero_cutout_secondary', 'about_cutout', 'callout_cutout',
];

/** @return never */
function candidateSetUsage(): never
{
    fwrite(STDERR, "Usage:\n"
        . "  php scripts/export-theme-signing-candidates.php export output-directory exact-source-commit\n"
        . "  php scripts/export-theme-signing-candidates.php verify output-directory exact-source-commit\n");
    exit(2);
}

/** @return array<string,string> */
function candidateThemeNames(): array
{
    return [
        'midnight-luxury' => 'Midnight Temptation',
        'neon-nights' => 'Neon After Hours',
        'red-velvet' => 'Red Room',
        'pink-obsession' => 'Private Obsession',
        'monochrome' => 'Beautiful Chaos',
        'cyber-afterdark' => 'Velvet Cinema',
    ];
}

function candidateNormalizePath(string $path): string
{
    return rtrim(str_replace('\\', '/', $path), '/');
}

function candidateWriteExclusive(string $path, string $bytes): void
{
    if (file_exists($path) || is_link($path)) {
        throw new RuntimeException('Refusing to overwrite candidate-set output.');
    }
    $handle = @fopen($path, 'xb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Could not create candidate-set output.');
    }
    try {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = fwrite($handle, substr($bytes, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('Could not write complete candidate-set output.');
            }
            $offset += $written;
        }
        if (!fflush($handle)) {
            throw new RuntimeException('Could not flush candidate-set output.');
        }
    } catch (Throwable $error) {
        fclose($handle);
        @unlink($path);
        throw $error;
    }
    fclose($handle);
    if (!chmod($path, 0600)) {
        @unlink($path);
        throw new RuntimeException('Could not protect candidate-set output.');
    }
}

function candidateMakeDirectory(string $path): void
{
    if (file_exists($path) || is_link($path)
        || !mkdir($path, 0700, true) || !chmod($path, 0700)) {
        throw new RuntimeException('Could not create private candidate-set directory.');
    }
}

function candidateRemoveTree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            candidateRemoveTree($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($path);
}

/** @param list<string> $arguments @return list<string> */
function candidateRun(array $arguments, ?string $workingDirectory = null): array
{
    $command = implode(' ', array_map('escapeshellarg', $arguments));
    if ($workingDirectory !== null) {
        $command = 'cd ' . escapeshellarg($workingDirectory) . ' && ' . $command;
    }
    $lines = [];
    $status = 0;
    exec($command . ' 2>&1', $lines, $status);
    if ($status !== 0) {
        throw new RuntimeException('Maintainer command failed: ' . implode("\n", $lines));
    }
    return $lines;
}

function candidateGitValue(string $repository, string $argument): string
{
    $lines = candidateRun(['git', '-C', $repository, 'rev-parse', $argument]);
    $value = trim(implode("\n", $lines));
    if ($value === '') {
        throw new RuntimeException('Git identity is unavailable.');
    }
    return $value;
}

function candidateAssertCleanSource(string $repository, string $expectedCommit): string
{
    if (preg_match('/^[a-f0-9]{40}$/D', $expectedCommit) !== 1) {
        throw new RuntimeException('Expected source commit must be exact lowercase SHA-1 hex.');
    }
    $head = candidateGitValue($repository, 'HEAD');
    if (!hash_equals($expectedCommit, $head)) {
        throw new RuntimeException('Checked-out HEAD differs from the requested source commit.');
    }
    $status = candidateRun([
        'git', '-C', $repository, 'status', '--porcelain=v1', '--untracked-files=all',
    ]);
    if ($status !== []) {
        throw new RuntimeException('Theme candidate export requires an exact clean Git HEAD.');
    }
    $tree = candidateGitValue($repository, 'HEAD^{tree}');
    if (preg_match('/^[a-f0-9]{40}$/D', $tree) !== 1) {
        throw new RuntimeException('Git tree identity is invalid.');
    }
    return $tree;
}

/** @return array<string,mixed> */
function candidateReadJson(string $path, int $depth = 32): array
{
    if (!is_file($path) || is_link($path)) {
        throw new RuntimeException('Candidate JSON input is missing or unsafe.');
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        throw new RuntimeException('Candidate JSON input is unreadable.');
    }
    try {
        $decoded = json_decode($raw, true, $depth, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Candidate JSON input is invalid.');
    }
    if (!is_array($decoded) || array_is_list($decoded)) {
        throw new RuntimeException('Candidate JSON input must be an object.');
    }
    return $decoded;
}

/** @return list<array{path:string,bytes:int,sha256:string}> */
function candidateInventory(string $directory): array
{
    $root = realpath($directory);
    if (!is_string($root) || !is_dir($root) || is_link($directory)) {
        throw new RuntimeException('Candidate directory is unavailable or unsafe.');
    }
    $root = candidateNormalizePath($root) . '/';
    $records = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file->isLink() || !$file->isFile()) {
            throw new RuntimeException('Candidate output contains a link or non-file entry.');
        }
        $real = $file->getRealPath();
        if (!is_string($real)) {
            throw new RuntimeException('Candidate output path could not be resolved.');
        }
        $normalized = candidateNormalizePath($real);
        if (!str_starts_with($normalized, $root)) {
            throw new RuntimeException('Candidate output escapes its directory.');
        }
        $relative = substr($normalized, strlen($root));
        if ($relative === '' || str_contains($relative, '\\')
            || preg_match('/(^|\/)(?:[^\/]*private[^\/]*key[^\/]*|id_rsa|id_ed25519|[^\/]+\.(?:key|pem|p12|pfx|sig))$/iD', $relative) === 1) {
            throw new RuntimeException('Candidate output contains key or signature material.');
        }
        $bytes = file_get_contents($real);
        if (!is_string($bytes)) {
            throw new RuntimeException('Candidate output could not be read completely.');
        }
        if (preg_match('/-----BEGIN [^\r\n]*PRIVATE KEY-----|OPENSSH PRIVATE KEY/D', $bytes) === 1) {
            throw new RuntimeException('Candidate output contains private-key material.');
        }
        $records[] = [
            'path' => $relative,
            'bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
        ];
    }
    usort($records, static fn(array $left, array $right): int => strcmp($left['path'], $right['path']));
    return $records;
}

/** @param list<array{path:string,bytes:int,sha256:string}> $files */
function candidateTreeHash(array $files): string
{
    $canonical = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    return hash('sha256', $canonical);
}

function candidateCreatorCompositionSignature(string $directory): string
{
    $blueprint = candidateReadJson($directory . '/payload/theme.json');
    $slots = $blueprint['slots'] ?? null;
    if (($blueprint['schema'] ?? null) !== 'adult-core-theme-blueprint-v2'
        || !is_array($slots) || !array_is_list($slots)) {
        throw new RuntimeException('Theme candidate creator composition is unavailable.');
    }
    $composition = [];
    foreach ($slots as $slot) {
        if (!is_array($slot) || !in_array($slot['role'] ?? null, THEME_CREATOR_ROLES, true)) {
            continue;
        }
        $role = $slot['role'];
        if (isset($composition[$role]) || ($slot['type'] ?? null) !== 'creator_cutout') {
            throw new RuntimeException('Theme candidate creator composition is ambiguous.');
        }
        $composition[$role] = [
            'layer' => $slot['layer'] ?? null,
            'responsive' => $slot['responsive'] ?? null,
            'effects' => $slot['effects'] ?? null,
        ];
    }
    $ordered = [];
    foreach (THEME_CREATOR_ROLES as $role) {
        if (!isset($composition[$role])) {
            throw new RuntimeException('Theme candidate creator composition is incomplete.');
        }
        $ordered[$role] = $composition[$role];
    }
    return hash('sha256', json_encode($ordered, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/** @return array<string,mixed> */
function candidateThemeRecord(string $directory, string $id, string $displayName): array
{
    $manifest = candidateReadJson($directory . '/package.json');
    $receipt = candidateReadJson($directory . '/candidate.json');
    $files = candidateInventory($directory);
    if (($manifest['id'] ?? null) !== $id
        || ($manifest['name'] ?? null) !== $displayName
        || ($manifest['type'] ?? null) !== 'theme'
        || ($manifest['publisher'] ?? null) !== 'adult-core-studio'
        || ($manifest['version'] ?? null) !== THEME_CANDIDATE_VERSION
        || ($manifest['minimum_core_version'] ?? null) !== '0.8.6'
        || ($manifest['editions'] ?? null) !== ['lite', 'pro']
        || ($manifest['asset_provenance']['review_status'] ?? null) !== 'publisher_review_required'
        || ($manifest['asset_provenance']['commercial_approval'] ?? null) !== false
        || ($receipt['schema'] ?? null) !== 'adult-core-package-candidate-v1'
        || ($receipt['id'] ?? null) !== $id
        || ($receipt['publisher'] ?? null) !== 'adult-core-studio'
        || ($receipt['version'] ?? null) !== THEME_CANDIDATE_VERSION) {
        throw new RuntimeException('Theme candidate identity or fail-closed authority is invalid.');
    }
    $manifestRaw = file_get_contents($directory . '/package.json');
    if (!is_string($manifestRaw)
        || ($receipt['package_json_sha256'] ?? null) !== hash('sha256', $manifestRaw)
        || count($manifest['files'] ?? []) !== 14
        || count($files) !== 16) {
        throw new RuntimeException('Theme candidate inventory or receipt is invalid.');
    }
    return [
        'id' => $id,
        'display_name' => $displayName,
        'publisher' => 'adult-core-studio',
        'version' => THEME_CANDIDATE_VERSION,
        'creator_composition_sha256' => candidateCreatorCompositionSignature($directory),
        'directory' => $id,
        'package_json_sha256' => hash('sha256', $manifestRaw),
        'candidate_json_sha256' => hash_file('sha256', $directory . '/candidate.json'),
        'candidate_tree_sha256' => candidateTreeHash($files),
        'file_count' => count($files),
        'files' => $files,
        'authority' => [
            'signed' => false,
            'installable' => false,
            'publisher_review_required' => true,
            'commercial_approval' => false,
        ],
    ];
}

/** @param list<array<string,mixed>> $themes */
function candidateAssertDistinctCreatorCompositions(array $themes): void
{
    $signatures = array_column($themes, 'creator_composition_sha256');
    if (count($signatures) !== 6 || count(array_unique($signatures)) !== 6) {
        throw new RuntimeException('The six theme creator compositions must be independently responsive.');
    }
}

/** @param list<array<string,mixed>> $themes */
function candidateSetDocument(string $commit, string $tree, array $themes): string
{
    candidateAssertDistinctCreatorCompositions($themes);
    return json_encode([
        'schema' => THEME_CANDIDATE_SET_SCHEMA,
        'source_commit' => $commit,
        'source_tree' => $tree,
        'candidate_count' => 6,
        'authority' => [
            'signed' => false,
            'installable' => false,
            'rights_approved' => false,
            'commercial_approval' => false,
            'production_release_authorized' => false,
            'offline_signature_required' => true,
        ],
        'themes' => $themes,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

function candidateInstructions(string $commit): string
{
    return "Adult Core Professional Theme signing candidates\n"
        . "================================================\n\n"
        . "Exact source commit: {$commit}\n\n"
        . "These six directories are deterministic UNSIGNED, NON-INSTALLABLE signing candidates.\n"
        . "They contain no package.sig, private key, commercial approval, or publication authority.\n"
        . "Verify SHA256SUMS.txt and candidate-set.json before moving the selected candidate to an\n"
        . "authorized offline signer. Complete publisher rights review before signing. Never upload\n"
        . "the private key to GitHub, Adult Core, a release bundle, or an installed website.\n\n"
        . "For one approved candidate, on the offline signer:\n"
        . "  php scripts/build-signed-package.php sign <candidate-directory> <offline-private-key.pem> <detached-package.sig>\n\n"
        . "On a separate assembly host with the independently authenticated publisher public key:\n"
        . "  php scripts/build-signed-package.php assemble <candidate-directory> <detached-package.sig> <trusted-publisher-directory> <output.zip>\n\n"
        . "Assembly must succeed through PackageVerifier before any signed ZIP is distributed.\n";
}

function candidateWriteChecksums(string $output): void
{
    $records = candidateInventory($output);
    $lines = [];
    foreach ($records as $record) {
        if ($record['path'] === 'SHA256SUMS.txt') {
            continue;
        }
        $lines[] = $record['sha256'] . '  ' . $record['path'];
    }
    candidateWriteExclusive($output . '/SHA256SUMS.txt', implode("\n", $lines) . "\n");
}

function candidateExport(string $repository, string $output, string $expectedCommit): void
{
    $parent = realpath(dirname($output));
    $repositoryReal = realpath($repository);
    if (!is_string($parent) || !is_string($repositoryReal)
        || file_exists($output) || is_link($output)) {
        throw new RuntimeException('Candidate-set output destination is unavailable or unsafe.');
    }
    $parentNormalized = candidateNormalizePath($parent) . '/';
    $repositoryNormalized = candidateNormalizePath($repositoryReal) . '/';
    $outputNormalized = $parentNormalized . basename($output) . '/';
    if (str_starts_with($outputNormalized, $repositoryNormalized)) {
        throw new RuntimeException('Candidate-set output must be outside the repository.');
    }
    $tree = candidateAssertCleanSource($repositoryReal, $expectedCommit);
    candidateMakeDirectory($output);
    try {
        $themes = [];
        $builder = $repositoryReal . '/scripts/build-signed-package.php';
        foreach (candidateThemeNames() as $id => $displayName) {
            $source = $repositoryReal . '/themes/' . $id;
            $destination = $output . '/' . $id;
            candidateRun([
                PHP_BINARY,
                $builder,
                'candidate',
                $source . '/manifest.json',
                $source . '/payload',
                $destination,
            ]);
            $themes[] = candidateThemeRecord($destination, $id, $displayName);
        }
        candidateWriteExclusive(
            $output . '/candidate-set.json',
            candidateSetDocument($expectedCommit, $tree, $themes),
        );
        candidateWriteExclusive($output . '/SIGNING-INSTRUCTIONS.txt', candidateInstructions($expectedCommit));
        candidateWriteChecksums($output);
        candidateVerify($output, $expectedCommit);
    } catch (Throwable $error) {
        candidateRemoveTree($output);
        throw $error;
    }
    echo "Exported six unsigned non-installable Professional Theme signing candidates: {$output}\n";
}

function candidateVerify(string $output, string $expectedCommit): void
{
    if (preg_match('/^[a-f0-9]{40}$/D', $expectedCommit) !== 1
        || !is_dir($output) || is_link($output)) {
        throw new RuntimeException('Candidate-set verification input is invalid.');
    }
    $set = candidateReadJson($output . '/candidate-set.json');
    if (($set['schema'] ?? null) !== THEME_CANDIDATE_SET_SCHEMA
        || ($set['source_commit'] ?? null) !== $expectedCommit
        || preg_match('/^[a-f0-9]{40}$/D', (string) ($set['source_tree'] ?? '')) !== 1
        || ($set['candidate_count'] ?? null) !== 6
        || ($set['authority'] ?? null) !== [
            'signed' => false,
            'installable' => false,
            'rights_approved' => false,
            'commercial_approval' => false,
            'production_release_authorized' => false,
            'offline_signature_required' => true,
        ]
        || !is_array($set['themes'] ?? null)
        || !array_is_list($set['themes'])
        || count($set['themes']) !== 6) {
        throw new RuntimeException('Candidate-set identity or fail-closed authority is invalid.');
    }
    candidateAssertDistinctCreatorCompositions($set['themes']);
    $expectedNames = candidateThemeNames();
    foreach ($set['themes'] as $index => $record) {
        $id = array_keys($expectedNames)[$index] ?? null;
        if (!is_string($id) || !is_array($record)) {
            throw new RuntimeException('Candidate-set theme order is invalid.');
        }
        $actual = candidateThemeRecord($output . '/' . $id, $id, $expectedNames[$id]);
        if ($record !== $actual) {
            throw new RuntimeException('Candidate-set theme record differs from exact candidate bytes.');
        }
    }
    $allowedRoot = array_merge(array_keys($expectedNames), [
        'candidate-set.json', 'SIGNING-INSTRUCTIONS.txt', 'SHA256SUMS.txt',
    ]);
    $actualRoot = [];
    foreach (new FilesystemIterator($output) as $entry) {
        if ($entry->isLink()) {
            throw new RuntimeException('Candidate-set root contains a link.');
        }
        $actualRoot[] = $entry->getFilename();
    }
    sort($actualRoot, SORT_STRING);
    sort($allowedRoot, SORT_STRING);
    if ($actualRoot !== $allowedRoot) {
        throw new RuntimeException('Candidate-set root contains unexpected or missing entries.');
    }
    $checksumRaw = file_get_contents($output . '/SHA256SUMS.txt');
    if (!is_string($checksumRaw) || $checksumRaw === '') {
        throw new RuntimeException('Candidate-set checksum inventory is missing.');
    }
    $expectedPaths = [];
    foreach (explode("\n", rtrim($checksumRaw, "\n")) as $line) {
        if (preg_match('/^([a-f0-9]{64})  ([A-Za-z0-9._\/-]+)$/D', $line, $match) !== 1
            || $match[2] === 'SHA256SUMS.txt' || isset($expectedPaths[$match[2]])) {
            throw new RuntimeException('Candidate-set checksum inventory is invalid.');
        }
        $path = $output . '/' . $match[2];
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Candidate-set checksum target is missing or unsafe.');
        }
        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || !hash_equals($match[1], $hash)) {
            throw new RuntimeException('Candidate-set checksum target differs from its inventory.');
        }
        $expectedPaths[$match[2]] = true;
    }
    $inventoryPaths = array_column(candidateInventory($output), 'path');
    $inventoryPaths = array_values(array_filter(
        $inventoryPaths,
        static fn(string $path): bool => $path !== 'SHA256SUMS.txt',
    ));
    sort($inventoryPaths, SORT_STRING);
    $checksumPaths = array_keys($expectedPaths);
    sort($checksumPaths, SORT_STRING);
    if ($inventoryPaths !== $checksumPaths) {
        throw new RuntimeException('Candidate-set checksum inventory is incomplete.');
    }
    echo "Verified six unsigned non-installable Professional Theme signing candidates.\n";
}

if (PHP_SAPI !== 'cli' || count($argv) !== 4) {
    candidateSetUsage();
}

try {
    $operation = $argv[1];
    $repository = dirname(__DIR__);
    if ($operation === 'export') {
        candidateExport($repository, $argv[2], $argv[3]);
    } elseif ($operation === 'verify') {
        candidateVerify($argv[2], $argv[3]);
    } else {
        candidateSetUsage();
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Theme candidate export failed: ' . $error->getMessage() . "\n");
    exit(1);
}
