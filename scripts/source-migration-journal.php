<?php

declare(strict_types=1);

/** CLI-only durable intent journal for a signed migration-bearing transition. */
require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Database\Connection;
use AdultCore\Release\MigrationActivationJournal;

$management = ['prepare', 'inspect', 'cancel'];
$advancement = [
    'begin-forward', 'forward-one', 'recover-forward', 'abort-forward',
    'begin-rollback', 'rollback-one', 'recover-rollback',
    'reclassify-ambiguity',
];
$sourceInspection = ['inspect-source'];
$sourceMutation = ['forward-source-one', 'rollback-source-one'];
$sourceFinalization = [
    'begin-candidate-finalization',
    'release-candidate-source-receipt',
    'finalize-candidate',
];
$action = $argv[1] ?? null;
if (PHP_SAPI !== 'cli'
    || (!in_array($action, $management, true)
        && !in_array($action, $advancement, true)
        && !in_array($action, $sourceInspection, true)
        && !in_array($action, $sourceMutation, true)
        && !in_array($action, $sourceFinalization, true))
    || (in_array($action, array_merge($management, $sourceInspection), true)
        ? count($argv) !== 13
        : (in_array($action, $advancement, true)
            ? count($argv) !== 15
            : (in_array($action, $sourceMutation, true)
                ? count($argv) !== 16 : count($argv) !== 17)))) {
    fwrite(STDERR, "Usage: php scripts/source-migration-journal.php prepare|inspect|cancel installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem < /private/lease-token\n");
    fwrite(STDERR, "   or: php scripts/source-migration-journal.php begin-forward|forward-one|recover-forward|abort-forward|begin-rollback|rollback-one|recover-rollback|reclassify-ambiguity installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED < /private/lease-token\n");
    fwrite(STDERR, "   or: php previous-stage/scripts/source-migration-journal.php inspect-source installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem < /private/lease-token\n");
    fwrite(STDERR, "   or: php previous-stage/scripts/source-migration-journal.php forward-source-one|rollback-source-one installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED I_ACKNOWLEDGE_PRO_WORKERS_STOPPED < /private/lease-token\n");
    fwrite(STDERR, "   or: php previous-stage/scripts/source-migration-journal.php begin-candidate-finalization|release-candidate-source-receipt|finalize-candidate installed-root coordination-root previous-stage candidate-stage previous.zip previous.manifest.json previous.sig candidate.zip candidate.manifest.json candidate.sig trusted-public.pem I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED I_ACKNOWLEDGE_PRO_WORKERS_STOPPED I_CONFIRM_EXACT_CANDIDATE_FINALIZATION < /private/lease-token\n");
    exit(64);
}

try {
    [, $action, $root, $coordination, $previousStage, $candidateStage,
        $baselineZip, $baselineManifestPath, $baselineSignaturePath,
        $candidateZip, $candidateManifestPath, $candidateSignaturePath,
        $trustedKeyPath] = $argv;
    $read = static function (string $path, int $limit): string {
        $safe = static fn($metadata): bool => is_array($metadata)
            && ($metadata['mode'] & 0170000) === 0100000
            && ($metadata['mode'] & 0077) === 0
            && $metadata['nlink'] === 1 && $metadata['size'] >= 1
            && $metadata['size'] <= $limit;
        $same = static function (array $left, array $right): bool {
            foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
                if ($left[$field] !== $right[$field]) return false;
            }
            return true;
        };
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$safe($before)) {
            throw new RuntimeException('Signed migration journal input is missing, linked, nonprivate or oversized.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot open signed migration journal input.');
        }
        try {
            $opened = fstat($handle);
            if (!$safe($opened) || !$same($before, $opened)) {
                throw new RuntimeException('Signed migration journal input changed before reading.');
            }
            $bytes = stream_get_contents($handle, $limit + 1);
            $after = fstat($handle);
            clearstatcache(true, $path);
            $named = @lstat($path);
            if (!$safe($after) || !$safe($named) || !$same($opened, $after)
                || !$same($opened, $named) || !is_string($bytes)
                || strlen($bytes) !== $opened['size']) {
                throw new RuntimeException('Signed migration journal input changed during reading.');
            }
            return $bytes;
        } finally {
            fclose($handle);
        }
    };
    $baselineManifest = $read($baselineManifestPath, 262144);
    $baselineSignature = $read($baselineSignaturePath, 8192);
    $candidateManifest = $read($candidateManifestPath, 262144);
    $candidateSignature = $read($candidateSignaturePath, 8192);
    $trustedKey = $read($trustedKeyPath, 8192);
    $raw = stream_get_contents(STDIN, 66);
    if (!is_string($raw) || !feof(STDIN)
        || preg_match('/^([a-f0-9]{64})\n?$/D', $raw, $match) !== 1) {
        throw new RuntimeException('Lease token required via STDIN.');
    }
    if (in_array($action, $sourceFinalization, true)) {
        $report = MigrationActivationJournal::finalizeCandidate(
            $action, $root, $coordination, $match[1], Connection::open($root),
            $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature, $trustedKey,
            ($argv[13] ?? null) === 'I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED',
            ($argv[14] ?? null) === 'I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED',
            ($argv[15] ?? null) === 'I_ACKNOWLEDGE_PRO_WORKERS_STOPPED',
            ($argv[16] ?? null) === 'I_CONFIRM_EXACT_CANDIDATE_FINALIZATION'
        );
    } elseif (in_array($action, array_merge($sourceInspection, $sourceMutation), true)) {
        $report = MigrationActivationJournal::coordinateSource(
            $action, $root, $coordination, $match[1], Connection::open($root),
            $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature, $trustedKey,
            ($argv[13] ?? null) === 'I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED',
            ($argv[14] ?? null) === 'I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED',
            ($argv[15] ?? null) === 'I_ACKNOWLEDGE_PRO_WORKERS_STOPPED'
        );
    } elseif (in_array($action, $advancement, true)) {
        $report = MigrationActivationJournal::advance(
            $action, $root, $coordination, $match[1], Connection::open($root),
            $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature, $trustedKey,
            ($argv[13] ?? null) === 'I_ACKNOWLEDGE_SOURCE_SERVING_STOPPED',
            ($argv[14] ?? null) === 'I_ACKNOWLEDGE_DATABASE_WRITERS_STOPPED'
        );
    } else {
        $report = MigrationActivationJournal::manage(
            $action, $root, $coordination, $match[1], Connection::open($root),
            $previousStage, $candidateStage,
            $baselineZip, $baselineManifest, $baselineSignature,
            $candidateZip, $candidateManifest, $candidateSignature, $trustedKey
        );
    }
    echo json_encode(
        $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ), "\n";
    fwrite(STDERR, $action === 'cancel'
        ? "Clean migration intent cancelled; source maintenance and source journal remain active.\n"
        : (in_array($action, $sourceFinalization, true)
            ? "Exact candidate finalization boundary advanced under retained maintenance; the completion handoff remains and serving is not authorized.\n"
        : (in_array($action, $sourceMutation, true)
            ? "Signed source boundary authenticated and advanced when needed under maintenance; both journals remain active and serving is not authorized.\n"
            : (in_array($action, $sourceInspection, true)
                ? "Signed source prefix inspected; both journals and maintenance remain active.\n"
        : (in_array($action, $advancement, true)
            ? "One durable migration boundary advanced; maintenance and both journals remain active, and source activation is not authorized.\n"
            : "Durable migration intent only; no candidate PHP or SQL executed and no source activation authorized.\n")))));
} catch (Throwable $error) {
    fwrite(STDERR, 'Source migration journal REFUSED: '.$error->getMessage()."\n");
    exit(1);
}
