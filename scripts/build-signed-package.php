<?php

declare(strict_types=1);

/**
 * Maintainer-only offline package delivery tool. Never expose as a web endpoint.
 *
 * Candidate validation is deliberately non-authoritative. Only `assemble`, with
 * an independently provisioned trusted-publisher directory and a detached
 * external signature, can emit an installable ZIP.
 */
require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Package\PackageVerifier;

const PACKAGE_ZIP_EPOCH = 315532800; // 1980-01-01T00:00:00Z, the ZIP timestamp floor.

function packageUsage(): never
{
    fwrite(STDERR, "Usage:\n"
        . "  php scripts/build-signed-package.php candidate manifest.json payload-directory candidate-directory\n"
        . "  php scripts/build-signed-package.php sign candidate-directory private-key.pem package.sig\n"
        . "  php scripts/build-signed-package.php assemble candidate-directory package.sig trusted-publisher-directory output.zip\n");
    exit(2);
}

function packageWritePrivate(string $path, string $bytes): void
{
    if (file_exists($path) || is_link($path)) {
        throw new RuntimeException('Refusing to overwrite package delivery output.');
    }
    $handle = @fopen($path, 'xb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Could not create private package delivery output.');
    }
    try {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($handle, substr($bytes, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('Could not write complete package delivery output.');
            }
            $offset += $written;
        }
        if (!fflush($handle)) {
            throw new RuntimeException('Could not flush package delivery output.');
        }
    } catch (Throwable $e) {
        fclose($handle);
        @unlink($path);
        throw $e;
    }
    fclose($handle);
    if (!chmod($path, 0600)) {
        @unlink($path);
        throw new RuntimeException('Could not protect package delivery output.');
    }
}

function packageMkdirPrivate(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        return;
    }
    if (file_exists($path) || is_link($path) || !mkdir($path, 0700, true) || !chmod($path, 0700)) {
        throw new RuntimeException('Could not create private package delivery directory.');
    }
}

function packageRemovePrivateTree(string $directory): void
{
    if (!is_dir($directory) || is_link($directory)) {
        return;
    }
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            packageRemovePrivateTree($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($directory);
}

/** @return array<string,string> */
function packageReadPayload(string $payloadDirectory): array
{
    $root = realpath($payloadDirectory);
    if (!is_string($root) || !is_dir($root) || is_link($payloadDirectory)) {
        throw new RuntimeException('Payload directory is unavailable or unsafe.');
    }
    $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
    $files = [];
    $total = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($payloadDirectory, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file->isLink() || !$file->isFile()) {
            throw new RuntimeException('Payload contains an unsupported link or non-file entry.');
        }
        $real = $file->getRealPath();
        if (!is_string($real)) {
            throw new RuntimeException('Could not resolve payload file.');
        }
        $real = str_replace('\\', '/', $real);
        if (!str_starts_with($real, $root)) {
            throw new RuntimeException('Payload file escapes its source directory.');
        }
        $relative = substr($real, strlen($root));
        $size = $file->getSize();
        if ($size < 0 || $size > PackageVerifier::MAX_ENTRY_BYTES) {
            throw new RuntimeException('Payload contains an oversized file.');
        }
        $total += $size;
        if ($total > PackageVerifier::MAX_TOTAL_BYTES) {
            throw new RuntimeException('Payload exceeds the uncompressed package limit.');
        }
        $contents = file_get_contents($file->getPathname());
        if (!is_string($contents) || strlen($contents) !== $size) {
            throw new RuntimeException('Could not read complete payload file.');
        }
        $files[$relative] = $contents;
    }
    ksort($files, SORT_STRING);
    return $files;
}

/** @param array<string,string> $files */
function packageWriteCandidateFiles(string $candidateDirectory, array $files): void
{
    packageMkdirPrivate($candidateDirectory . '/payload');
    foreach ($files as $relative => $bytes) {
        $destination = $candidateDirectory . '/payload/' . $relative;
        packageMkdirPrivate(dirname($destination));
        packageWritePrivate($destination, $bytes);
    }
}

/** @return array{manifest:array<string,mixed>,raw:string,files:array<string,string>} */
function packageLoadCandidate(string $candidateDirectory): array
{
    if (!is_dir($candidateDirectory) || is_link($candidateDirectory)
        || !is_file($candidateDirectory . '/package.json') || is_link($candidateDirectory . '/package.json')
        || !is_file($candidateDirectory . '/candidate.json') || is_link($candidateDirectory . '/candidate.json')) {
        throw new RuntimeException('Candidate directory is unavailable or unsafe.');
    }
    $raw = file_get_contents($candidateDirectory . '/package.json');
    $receiptRaw = file_get_contents($candidateDirectory . '/candidate.json');
    if (!is_string($raw) || !is_string($receiptRaw)) {
        throw new RuntimeException('Could not read candidate metadata.');
    }
    try {
        $receipt = json_decode($receiptRaw, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Candidate receipt contains invalid JSON.');
    }
    if (!is_array($receipt) || count($receipt) !== 5
        || ($receipt['schema'] ?? null) !== 'adult-core-package-candidate-v1'
        || !is_string($receipt['id'] ?? null) || !is_string($receipt['publisher'] ?? null)
        || !is_string($receipt['version'] ?? null)
        || !is_string($receipt['package_json_sha256'] ?? null)
        || !hash_equals($receipt['package_json_sha256'], hash('sha256', $raw))) {
        throw new RuntimeException('Candidate receipt does not identify the exact manifest bytes.');
    }
    $files = packageReadPayload($candidateDirectory . '/payload');
    $manifest = (new PackageVerifier(''))->validateUnsignedCandidate($raw, $files);
    if ($receipt['id'] !== $manifest['id'] || $receipt['publisher'] !== $manifest['publisher']
        || $receipt['version'] !== $manifest['version']) {
        throw new RuntimeException('Candidate receipt identity differs from its manifest.');
    }
    return ['manifest' => $manifest, 'raw' => $raw, 'files' => $files];
}

function packageBuildCandidate(string $manifestPath, string $payloadDirectory, string $candidateDirectory): void
{
    if (!is_file($manifestPath) || is_link($manifestPath) || !is_readable($manifestPath)
        || file_exists($candidateDirectory) || is_link($candidateDirectory)) {
        throw new RuntimeException('Candidate inputs or destination are unavailable or unsafe.');
    }
    $manifestRaw = file_get_contents($manifestPath);
    if (!is_string($manifestRaw)) {
        throw new RuntimeException('Could not read source manifest.');
    }
    try {
        $manifest = json_decode($manifestRaw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Source manifest contains invalid JSON.');
    }
    if (!is_array($manifest) || array_is_list($manifest)) {
        throw new RuntimeException('Source manifest must be a JSON object.');
    }
    $files = packageReadPayload($payloadDirectory);
    $manifest['files'] = [];
    foreach ($files as $path => $bytes) {
        $manifest['files'][] = ['path' => $path, 'sha256' => hash('sha256', $bytes)];
    }
    $raw = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    (new PackageVerifier(''))->validateUnsignedCandidate($raw, $files);
    $receipt = json_encode([
        'schema' => 'adult-core-package-candidate-v1',
        'id' => $manifest['id'],
        'publisher' => $manifest['publisher'],
        'version' => $manifest['version'],
        'package_json_sha256' => hash('sha256', $raw),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    packageMkdirPrivate($candidateDirectory);
    try {
        packageWritePrivate($candidateDirectory . '/package.json', $raw);
        packageWritePrivate($candidateDirectory . '/candidate.json', $receipt);
        packageWriteCandidateFiles($candidateDirectory, $files);
        packageLoadCandidate($candidateDirectory);
    } catch (Throwable $e) {
        packageRemovePrivateTree($candidateDirectory);
        throw $e;
    }
    echo "Created unsigned non-installable candidate: {$candidateDirectory}\n";
}

function packageSignCandidate(string $candidateDirectory, string $privateKeyPath, string $signaturePath): void
{
    $candidate = packageLoadCandidate($candidateDirectory);
    if (!is_file($privateKeyPath) || is_link($privateKeyPath) || !is_readable($privateKeyPath)
        || file_exists($signaturePath) || is_link($signaturePath)) {
        throw new RuntimeException('Signing input or signature destination is unavailable or unsafe.');
    }
    $keyBytes = file_get_contents($privateKeyPath);
    $private = is_string($keyBytes) ? openssl_pkey_get_private($keyBytes) : false;
    if ($private === false || !openssl_sign($candidate['raw'], $signature, $private, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign the exact candidate manifest bytes.');
    }
    $details = openssl_pkey_get_details($private);
    if (!is_array($details) || !is_string($details['key'] ?? null)
        || openssl_verify($candidate['raw'], $signature, $details['key'], OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('Detached candidate signature could not be verified.');
    }
    packageWritePrivate($signaturePath, base64_encode($signature) . "\n");
    echo "Created detached package signature: {$signaturePath}\n";
}

/** @param array<string,string> $entries */
function packageWriteDeterministicZip(string $path, array $entries): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('Deterministic package assembly requires PHP ext-zip.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Could not open private package archive.');
    }
    try {
        ksort($entries, SORT_STRING);
        foreach ($entries as $name => $bytes) {
            if (!$zip->addFromString($name, $bytes)) {
                throw new RuntimeException('Could not add package archive entry.');
            }
            $index = $zip->locateName($name);
            if ($index === false
                || !$zip->setCompressionIndex($index, ZipArchive::CM_STORE)
                || !$zip->setMtimeIndex($index, PACKAGE_ZIP_EPOCH)
                || !$zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
                throw new RuntimeException('Could not normalize package archive metadata.');
            }
        }
    } finally {
        if (!$zip->close()) {
            @unlink($path);
            throw new RuntimeException('Could not finalize package archive.');
        }
    }
}

function packageAssemble(
    string $candidateDirectory,
    string $signaturePath,
    string $trustedPublisherDirectory,
    string $output,
): void {
    if (!str_ends_with(strtolower($output), '.zip') || file_exists($output) || is_link($output)
        || !is_dir($trustedPublisherDirectory) || is_link($trustedPublisherDirectory)
        || !is_file($signaturePath) || is_link($signaturePath) || !is_readable($signaturePath)) {
        throw new RuntimeException('Assembly inputs or output destination are unavailable or unsafe.');
    }
    $outputParent = dirname($output);
    if (!is_dir($outputParent) || is_link($outputParent)) {
        throw new RuntimeException('Package output parent is unavailable or unsafe.');
    }
    $candidate = packageLoadCandidate($candidateDirectory);
    $signature = file_get_contents($signaturePath);
    if (!is_string($signature) || strlen($signature) > 2048) {
        throw new RuntimeException('Detached package signature is unreadable or oversized.');
    }
    $verifier = new PackageVerifier($trustedPublisherDirectory);
    if ($verifier->verifyManifest($candidate['raw'], $signature) !== $candidate['manifest']) {
        throw new RuntimeException('Trusted signature identity differs from the candidate.');
    }
    $work = $outputParent . '/.ac-package-build-' . bin2hex(random_bytes(12));
    packageMkdirPrivate($work);
    $temporaryZip = $work . '/package.zip';
    try {
        $entries = ['package.json' => $candidate['raw'], 'package.sig' => $signature];
        foreach ($candidate['files'] as $path => $bytes) {
            $entries['payload/' . $path] = $bytes;
        }
        packageWriteDeterministicZip($temporaryZip, $entries);
        $size = filesize($temporaryZip);
        if (!is_int($size) || $size > PackageVerifier::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Package exceeds the compressed upload limit.');
        }
        // Installation authority is exercised only after the completed ZIP is
        // closed and reopened through the real trusted verifier.
        $verified = $verifier->inspect($temporaryZip);
        if ($verified['manifest'] !== $candidate['manifest']
            || !hash_equals($verified['raw_manifest'], $candidate['raw'])
            || !hash_equals($verified['signature'], $signature)
            || $verified['files'] !== $candidate['files']) {
            throw new RuntimeException('Final package differs from its trusted signed candidate.');
        }
        if (!link($temporaryZip, $output)) {
            throw new RuntimeException('Could not exclusively publish completed package ZIP.');
        }
    } finally {
        packageRemovePrivateTree($work);
    }
    $hash = hash_file('sha256', $output);
    if (!is_string($hash)) {
        @unlink($output);
        throw new RuntimeException('Could not hash completed package ZIP.');
    }
    echo "Created verified deterministic package: {$output}\nSHA-256: {$hash}\n";
}

if (PHP_SAPI !== 'cli' || count($argv) < 2) {
    packageUsage();
}

try {
    $operation = $argv[1];
    if ($operation === 'candidate' && count($argv) === 5) {
        packageBuildCandidate($argv[2], $argv[3], $argv[4]);
    } elseif ($operation === 'sign' && count($argv) === 5) {
        packageSignCandidate($argv[2], $argv[3], $argv[4]);
    } elseif ($operation === 'assemble' && count($argv) === 6) {
        packageAssemble($argv[2], $argv[3], $argv[4], $argv[5]);
    } else {
        packageUsage();
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Package delivery failed: " . $e->getMessage() . "\n");
    exit(1);
}
