<?php

declare(strict_types=1);

namespace AdultCore\Licensing;

use InvalidArgumentException;

/** Cajun Web Pro's product-bound API; Adult_Core never issues or charges licenses. */
final class CajunWebClient
{
    public const ENDPOINT = 'https://cajunwebpro.com/api/validate.php';
    public const SKU_LITE_ONCE = 'SOFTWARE-ADULT-CORE-LITE';
    public const SKU_LITE_MONTH = 'SOFTWARE-ADULT-CORE-LITE-MONTH';
    public const SKU_LITE_YEAR = 'SOFTWARE-ADULT-CORE-LITE-YEAR';
    public const SKU_PRO_ONCE = 'SOFTWARE-ADULT-CORE-PRO';
    public const SKU_PRO_MONTH = 'SOFTWARE-ADULT-CORE-PRO-MONTH';
    public const SKU_PRO_YEAR = 'SOFTWARE-ADULT-CORE-PRO-YEAR';
    // All six entries represent *one* installer; no edition selection is trusted from the browser.
    private const PRODUCT_MAP = [
        self::SKU_LITE_ONCE => ['edition' => 'lite', 'term' => 'once'],
        self::SKU_LITE_MONTH => ['edition' => 'lite', 'term' => 'month'],
        self::SKU_LITE_YEAR => ['edition' => 'lite', 'term' => 'year'],
        self::SKU_PRO_ONCE => ['edition' => 'pro', 'term' => 'once'],
        self::SKU_PRO_MONTH => ['edition' => 'pro', 'term' => 'month'],
        self::SKU_PRO_YEAR => ['edition' => 'pro', 'term' => 'year'],
    ];
    public function __construct(private readonly ?\Closure $transport = null) {}

    public static function products(): array { return self::PRODUCT_MAP; }

    public static function identity(string $sku): ?array { return self::PRODUCT_MAP[$sku] ?? null; }

    public static function domain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        if (str_starts_with($domain, 'www.')) $domain = substr($domain, 4);
        if (strlen($domain) < 4 || strlen($domain) > 253 || !str_contains($domain, '.')
            || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $domain)) {
            throw new InvalidArgumentException('Enter a valid licensed hostname (without scheme, path or port).');
        }
        return $domain;
    }

    public static function key(#[\SensitiveParameter] string $key): string
    {
        $key = strtoupper(trim($key));
        if (strlen($key) < 8 || strlen($key) > 255 || preg_match('/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/D', $key) !== 1) {
            throw new InvalidArgumentException('Enter a valid Cajun Web Pro license key.');
        }
        return $key;
    }

    /** @return 'valid'|'denied'|'transient' */
    public function validate(#[\SensitiveParameter] string $key, string $domain, string $sku): string
    {
        $key = self::key($key);
        $domain = self::domain($domain);
        if (!isset(self::PRODUCT_MAP[$sku]) && !ModuleLicenseManager::sku($sku)) {
            throw new InvalidArgumentException('Unknown or unsupported Cajun Web Pro product SKU.');
        }
        // Development version strings are not sent: Cajun Web Pro requires a registered published version.
        $payload = json_encode(['license_key' => $key, 'domain' => $domain, 'product_id' => $sku], JSON_THROW_ON_ERROR);
        try {
            $response = $this->transport !== null ? ($this->transport)($payload) : $this->request($payload);
            if (!is_array($response) || !is_int($response['status'] ?? null)
                || !is_string($response['body'] ?? null) || strlen($response['body']) > 4096) return 'transient';
            if ($response['status'] !== 200) return 'transient';
            $json = json_decode($response['body'], true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($json)) return 'transient';
            // The issuer's successful response has no error. Contradictory
            // success/error payloads must not authorize a new installation.
            if (($json['authorized'] ?? null) === true) {
                if (array_key_exists('error', $json) && $json['error'] !== null) return 'transient';
                return 'valid';
            }
            if (($json['authorized'] ?? null) === false) return 'denied';
        } catch (\Throwable) { /* Don't convert networking/transient failure to revocation. */ }
        return 'transient';
    }

    /** @return array{edition:string,term:string,sku:string}|null */
    public function resolve(#[\SensitiveParameter] string $key, string $domain): ?array
    {
        // API is product-bound, not a discovery endpoint. Maximum six attempts per initial key;
        // never guess from host type or an untrusted edition field.
        $valid = null;
        $transient = false;
        foreach (self::PRODUCT_MAP as $sku => $product) {
            $answer = $this->validate($key, $domain, $sku);
            if ($answer === 'valid') {
                if ($valid !== null) throw new \RuntimeException('License was authorized for multiple products. Contact Cajun Web Pro.');
                $valid = ['edition' => $product['edition'], 'term' => $product['term'], 'sku' => $sku];
            } elseif ($answer === 'transient') $transient = true;
        }
        // Product discovery is exhaustive: a successful reply for one SKU does
        // not prove uniqueness if another SKU could not be checked. Never
        // write installation state until all six responses are conclusive.
        if ($transient) throw new \RuntimeException('Cajun Web Pro validation is temporarily unavailable. Installation was not started.');
        return $valid;
    }

    /** @return array{status:int,body:string} */
    private function request(#[\SensitiveParameter] string $body): array
    {
        return self::postToEndpoint(self::ENDPOINT, $body);
    }

    /** Report the locally available HTTPS transport without contacting the issuer. */
    public static function httpsTransport(): ?string
    {
        if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
            && in_array('https', stream_get_wrappers(), true)
            && is_callable('fopen')) {
            return 'stream';
        }
        foreach (['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_close', 'curl_version'] as $function) {
            if (!is_callable($function)) {
                return null;
            }
        }
        return in_array('https', curl_version()['protocols'] ?? [], true) ? 'curl' : null;
    }

    /** Shared bounded HTTPS transport used by production and the opted-in staging probe. */
    public static function postToEndpoint(string $endpoint, #[\SensitiveParameter] string $body): array
    {
        // Neither production nor the operator CLI may send a key to an arbitrary host.
        $endpoint = CwpStagingAudit::endpoint($endpoint, true);
        if (strlen($body) > 4096) throw new InvalidArgumentException('Licensing payload too large.');
        $transport = self::httpsTransport();
        if ($transport === null) {
            throw new \RuntimeException('License validation service unavailable.');
        }
        if ($transport === 'curl') {
            return self::postWithCurl($endpoint, $body);
        }
        $context = stream_context_create([
            'http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\nConnection: close\r\n",
                'content' => $body, 'timeout' => 4, 'ignore_errors' => true,
                'follow_location' => 0, 'max_redirects' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ]);
        $handle = @fopen($endpoint, 'rb', false, $context);
        if (!is_resource($handle)) throw new \RuntimeException('License validation service unavailable.');
        try {
            $headers = stream_get_meta_data($handle)['wrapper_data'] ?? [];
            $statusLine = is_array($headers) ? ($headers[0] ?? '') : '';
            if (!is_string($statusLine) || !preg_match('#^HTTP/\S+\s+(\d{3})\b#', $statusLine, $match)) {
                throw new \RuntimeException('Invalid licensing response.');
            }
            $result = stream_get_contents($handle, 4097);
            if (!is_string($result)) throw new \RuntimeException('Invalid licensing payload.');
            return ['status' => (int) $match[1], 'body' => $result];
        } finally { fclose($handle); }
    }

    /** @return array{status:int,body:string} */
    private static function postWithCurl(string $endpoint, #[\SensitiveParameter] string $body): array
    {
        $failure = 'License validation service unavailable.';
        $curl = curl_init($endpoint);
        if ($curl === false) {
            throw new \RuntimeException($failure);
        }

        $result = '';
        try {
            $configured = curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Connection: close'],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_PROXY => '',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$result): int {
                    $length = strlen($chunk);
                    if (strlen($result) + $length > 4096) {
                        return 0;
                    }
                    $result .= $chunk;
                    return $length;
                },
            ]);
            if (!$configured || curl_exec($curl) === false) {
                throw new \RuntimeException($failure);
            }
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status < 100 || $status > 599) {
                throw new \RuntimeException($failure);
            }
            return ['status' => $status, 'body' => $result];
        } finally {
            curl_close($curl);
        }
    }
}
