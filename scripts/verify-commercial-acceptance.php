<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Support\CommercialAcceptance;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$gate = null;
if (count($argv) === 8 && preg_match('/^--gate=([1-9])$/D', $argv[7], $match) === 1) {
    $gate = (int) $match[1];
} elseif (count($argv) !== 7) {
    fwrite(
        STDERR,
        "Usage: php scripts/verify-commercial-acceptance.php candidate.json policy.json policy.sig policy-authority.pem pinned-policy-key-sha256 acceptance-directory [--gate=1..9]\n"
    );
    exit(64);
}

try {
    $read = static function (string $path, int $limit): string {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || $before['nlink'] !== 1 || ($before['mode'] & 0077) !== 0
            || $before['size'] < 1 || $before['size'] > $limit || is_link($path)) {
            throw new RuntimeException('Commercial acceptance input is unsafe.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Commercial acceptance input cannot be read.');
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
                    throw new RuntimeException('Commercial acceptance input changed during read.');
                }
            }
            if (!is_string($bytes) || strlen($bytes) !== $before['size']) {
                throw new RuntimeException('Commercial acceptance input length is invalid.');
            }
            return $bytes;
        } finally {
            fclose($handle);
        }
    };

    $inputs = [
        $read($argv[1], 16384),
        $read($argv[2], 65536),
        $read($argv[3], 8192),
        $read($argv[4], 8192),
        $argv[5],
        $argv[6]
    ];
    $report = $gate === null
        ? CommercialAcceptance::verify(...$inputs)
        : CommercialAcceptance::verifyGate($gate, ...$inputs);
    echo json_encode(
        $report,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ), "\n";
    fwrite(
        STDERR,
        $gate === null
            ? "All ten signed receipts verified against the supplied trust anchor. Owner and publication authorization remain false.\n"
            : "Gate {$gate} receipt verified against the supplied trust anchor. Complete-set and release authorization remain pending.\n"
    );
} catch (Throwable) {
    fwrite(STDERR, "Commercial acceptance set refused.\n");
    exit(1);
}
