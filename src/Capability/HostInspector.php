<?php

declare(strict_types=1);

namespace AdultCore\Capability;

use AdultCore\Licensing\CajunWebClient;

final class HostInspector
{
    public const LICENSE_HTTPS = 'license_https';

    public function __construct(private readonly string $root, private readonly ProAgentClient $proAgent = new ProAgentClient())
    {
    }

    /** Pro media custody requires a real, owner-only, writable storage root. */
    public static function privateProStorageReady(string $root): bool
    {
        $storage = $root.'/storage';
        clearstatcache(true, $storage);
        $info = @lstat($storage);
        $canonical = realpath($storage);
        $public = realpath($root.'/public');
        return is_array($info) && ($info['mode'] & 0170000) === 0040000
            && ($info['mode'] & 0077) === 0 && ($info['mode'] & 0700) === 0700
            && $canonical !== false && $public !== false
            && $canonical !== $public && !str_starts_with($canonical,$public.'/')
            && is_writable($storage);
    }

    /**
     * @return array{capabilities: list<string>, checks: list<array{name: string, pass: bool, detail: string}>}
     */
    public function inspect(?string $documentRoot): array
    {
        $capabilities = [];
        $checks = [];
        $check = static function (string $id, string $name, bool $passes, string $detail) use (&$capabilities, &$checks): void {
            $checks[] = ['name' => $name, 'pass' => $passes, 'detail' => $detail];
            if ($passes) {
                $capabilities[] = $id;
            }
        };

        $check('php_83', 'PHP 8.3 or newer', PHP_VERSION_ID >= 80300, 'Detected PHP ' . PHP_VERSION);
        $check('pdo_mysql', 'PDO MySQL driver', extension_loaded('pdo_mysql'), 'Required to connect to MySQL/MariaDB.');
        $check('json', 'JSON extension', extension_loaded('json'), 'Required for manifests and configuration.');
        $check('openssl', 'OpenSSL extension', extension_loaded('openssl'), 'Required for secure cryptographic operations.');
        $licenseTransport = CajunWebClient::httpsTransport();
        $check(self::LICENSE_HTTPS, 'License issuer HTTPS transport', $licenseTransport !== null, match ($licenseTransport) {
            'stream' => 'PHP HTTPS streams are available. Issuer reachability is checked when the license is submitted.',
            'curl' => 'PHP cURL is available. Issuer reachability is checked when the license is submitted.',
            default => 'Enable PHP HTTPS streams (allow_url_fopen and OpenSSL) or PHP cURL with HTTPS support.',
        });
        $check('fileinfo', 'Fileinfo extension', extension_loaded('fileinfo'), 'Required for media-type checks.');
        $check('sessions', 'PHP session extension', extension_loaded('session'), 'Required for the browser installer and user sessions.');
        $check('image_normalization', 'GD JPEG/PNG/WebP image normalization',
            \AdultCore\Media\PrivateMedia::normalizationAvailable(),
            'Optional for private still-image intake; uploads stay disabled when complete decode/re-encode support is absent.');
        $check('phar_zip', 'PHP Phar ZIP archive support', class_exists(\PharData::class) && extension_loaded('phar'), 'Optional for installing signed add-on/theme ZIPs; does not block the core installation.');

        // Writable is not sufficient: a symlinked private directory can route
        // installer-generated secrets into publicly served assets or an
        // unexpected shared location. Fail closed before any license call.
        $expectedDocroot = realpath($this->root . '/public');
        $insidePublic = static fn(string $path): bool => $expectedDocroot !== false
            && ($path === $expectedDocroot || str_starts_with($path, $expectedDocroot . '/'));

        $storage = realpath($this->root . '/storage');
        $storageMode = $storage === false ? false : @fileperms($storage);
        $safeStorage = $storage !== false && !is_link($this->root . '/storage')
            && is_dir($storage) && is_writable($storage) && !$insidePublic($storage)
            && is_int($storageMode) && ($storageMode & 0002) === 0;
        $check('storage_writable', 'Application storage writable', $safeStorage,
            'The storage/ directory must be real, writable, outside public/, not symlinked and not world-writable.');

        $config = realpath($this->root . '/config');
        $configMode = $config === false ? false : @fileperms($config);
        $safeConfig = $config !== false && !is_link($this->root . '/config')
            && is_dir($config) && is_writable($config) && !$insidePublic($config)
            && is_int($configMode) && ($configMode & 0002) === 0;
        $check('config_writable', 'Private configuration directory writable', $safeConfig,
            'The config/ directory must be real, writable, outside public/, not symlinked and not world-writable.');

        $actualDocroot = $documentRoot === null ? false : realpath($documentRoot);
        $public = $this->root . '/public';
        $apache = $public . '/.htaccess';
        $rules = is_file($apache) && !is_link($apache) ? @file_get_contents($apache) : false;
        $safeDocroot = $expectedDocroot !== false && $actualDocroot !== false && $expectedDocroot === $actualDocroot
            && PublicRootSafety::unsafePaths($public) === []
            && is_file($public . '/index.php') && !is_link($public . '/index.php')
            && is_file($public . '/router.php') && !is_link($public . '/router.php')
            && is_string($rules) && str_contains($rules, 'RewriteEngine On')
            && str_contains($rules, 'Options -Indexes')
            && str_contains($rules, '[F,L,NC]')
            && str_contains($rules, 'RewriteRule (^|/)\\.(?!well-known/) - [F,L,NC]')
            && str_contains($rules, 'php[0-9]*')
            && str_contains($rules, '<FilesMatch "^(?!index\\.php$)');
        $check('public_docroot', 'Secure public document root', $safeDocroot,
            'The domain document root must be the bundled public/ directory with safe routing files and no private trees, unexpected scripts or symlinks.');

        $agentCapabilities = $this->proAgent->detectCapabilities($this->root);
        foreach ($agentCapabilities as $cap) {
            $capabilities[] = $cap;
        }
        $checks[] = [
            'name' => 'Verified Pro background service',
            'pass' => in_array('pro_agent', $agentCapabilities, true),
            'detail' => in_array('pro_agent', $agentCapabilities, true)
                ? 'Authenticated local Pro agent is responding.'
                : 'Optional: requires an authenticated service on this VPS.',
        ];

        return ['capabilities' => array_values(array_unique($capabilities)), 'checks' => $checks];
    }
}
