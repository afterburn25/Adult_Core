<?php

declare(strict_types=1);

namespace AdultCore\Licensing;

use InvalidArgumentException;

/** Read-only acceptance probe for an already-issued staging license; never performs commerce. */
final class CwpStagingAudit
{
    public const NEGATIVE_DOMAIN = 'unregistered-audit-domain.invalid';
    public const REPORT_MAX_AGE_SECONDS = 86400;
    public const REPORT_FUTURE_SKEW_SECONDS = 60;

    public static function endpoint(string $url, bool $allowPrimary = false): string
    {
        if ($url === '' || strlen($url) > 512 || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('A trusted Cajun Web Pro HTTPS endpoint is required.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || !is_string($parts['host'] ?? null)
            || ($parts['path'] ?? '') !== '/api/validate.php'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new InvalidArgumentException('Use an HTTPS Cajun Web Pro /api/validate.php endpoint without credentials, ports or query parameters.');
        }
        $host = strtolower($parts['host']);
        if ($host === 'cajunwebpro.com') {
            if (!$allowPrimary) throw new InvalidArgumentException('The primary Cajun Web Pro host requires explicit operator approval.');
        } elseif (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+cajunwebpro\.com$/D', $host)) {
            throw new InvalidArgumentException('Only cajunwebpro.com and its HTTPS subdomains are allowed.');
        }
        return 'https://' . $host . '/api/validate.php';
    }

    /**
     * Review exactly one report per product, offline. Supplied reports are
     * untrusted records, not signed evidence of a real issuer interaction.
     */
    public static function summarizeReports(array $reports): array
    {
        $products=CajunWebClient::products();
        $productCount=count($products);
        $expectedCalls=$productCount+1;
        if (count($reports)>$productCount || !array_is_list($reports)) {
            throw new InvalidArgumentException('Supply no more than one distinct audit report per recognized product.');
        }
        $bySku=[];
        foreach ($reports as $report) {
            if (!is_array($report) || count($report)!==7
                || !is_string($report['sku']??null)
                || !isset($products[$report['sku']])
                || isset($bySku[$report['sku']])
                || ($report['api_calls']??null)!==$expectedCalls) {
                throw new InvalidArgumentException('Malformed or duplicate audit report.');
            }
            // Locally generated timestamps cannot authenticate the issuer,
            // but an old or future-dated snapshot must never be treated as
            // current staging acceptance evidence.
            $stamp=$report['checked_at']??null;
            $utc=is_string($stamp) && strlen($stamp)===20
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $stamp, new \DateTimeZone('UTC'))
                : false;
            if ($utc===false || $utc->format('Y-m-d\\TH:i:s\\Z')!==$stamp) {
                throw new InvalidArgumentException('Audit report UTC timestamp is missing or malformed.');
            }
            $age=time()-$utc->getTimestamp();
            if ($age < -self::REPORT_FUTURE_SKEW_SECONDS || $age > self::REPORT_MAX_AGE_SECONDS) {
                throw new InvalidArgumentException('Staging report is stale or from an invalid future time.');
            }
            $sku=$report['sku'];
            $identity=$products[$sku];
            if (($report['edition']??null)!==$identity['edition'] || ($report['term']??null)!==$identity['term']
                || !is_array($report['checks']??null) || count($report['checks'])!==3) {
                throw new InvalidArgumentException('Invalid product identity or checks.');
            }
            $checks=$report['checks'];
            $other=$checks['other_products']??null;
            $expectedOther=array_diff_key($products,[$sku=>true]);
            if (!is_array($other) || count($other)!==($productCount-1) || array_diff_key($other,$expectedOther)!==[]
                || array_diff_key($expectedOther,$other)!==[]) {
                throw new InvalidArgumentException('Missing or invalid competing SKU controls.');
            }
            $positive=$checks['correct_product_domain']??null;
            $negative=$checks['unregistered_domain']??null;
            $answers=[$positive,$negative,...array_values($other)];
            foreach ($answers as $answer) {
                if (!in_array($answer,['valid','denied','transient'],true)) {
                    throw new InvalidArgumentException('Invalid audit verdict.');
                }
            }
            $failure=$positive==='denied'||$negative==='valid'||in_array('valid',$other,true);
            $outcome=$failure?'failed':(in_array('transient',$answers,true)?'inconclusive':'passed');
            if (($report['outcome']??null)!==$outcome) throw new InvalidArgumentException('Contradictory audit outcome.');
            $bySku[$sku]=$outcome;
        }
        $outcomes=[];
        foreach ($products as $sku=>$identity) $outcomes[$sku]=$bySku[$sku]??'missing';
        return [
            'schema'=>'cwp-staging-report-review-v3',
            'products'=>$outcomes,
            'all_reports_recent'=>count($bySku)===$productCount,
            'issuer_time_authenticated'=>false,
            'all_reported_checks_passed'=>count($bySku)===$productCount&&!in_array('failed',$outcomes,true)&&!in_array('inconclusive',$outcomes,true),
            'issuer_evidence_authenticated'=>false,
            'billing_lifecycle_verified'=>false,
            'production_ready'=>false,
        ];
    }

    /** Keys are supplied via a private file outside the checkout, never argv or environment. */
    public static function readKey(string $file, string $sourceRoot): string
    {
        if ($file === '' || is_link($file) || !is_file($file) || !is_readable($file)) {
            throw new InvalidArgumentException('Supply a readable, regular private license-key file.');
        }
        $real = realpath($file);
        $source = realpath($sourceRoot);
        if ($real === false || $source === false || str_starts_with($real, rtrim($source, '/') . '/')) {
            throw new InvalidArgumentException('The key file must be outside the Adult_Core checkout.');
        }
        // A 0600 file placed in a publicly traversable or symlinked
        // directory is not an acceptable operator key vault.
        $parent = dirname($file);
        $parentMode = @fileperms($parent);
        if (is_link($parent) || !is_dir($parent)
            || !is_int($parentMode) || ($parentMode & 0077) !== 0) {
            throw new InvalidArgumentException('The staging key directory must be private (chmod 700), not a symlink.');
        }
        clearstatcache(true, $real);
        $before = @lstat($real);
        $safe = static fn($s): bool => is_array($s)
            && ($s['mode'] & 0170000) === 0100000 && ($s['mode'] & 0077) === 0
            && $s['nlink'] === 1
            && $s['size'] >= 8 && $s['size'] <= 1024;
        if (!$safe($before)) {
            throw new InvalidArgumentException('The key file must be private (chmod 600) and contain only one key.');
        }
        $handle = @fopen($real, 'rb');
        if (!is_resource($handle)) throw new InvalidArgumentException('The private key file could not be opened.');
        try {
            $opened = fstat($handle);
            $same = static function (array $a, array $b): bool {
                foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
                    if ($a[$field] !== $b[$field]) return false;
                }
                return true;
            };
            if (!$safe($opened) || !$same($before, $opened)) {
                throw new InvalidArgumentException('The private key file changed before opening.');
            }
            $raw = stream_get_contents($handle, 1025);
            $after = fstat($handle);
            clearstatcache(true, $real);
            $current = @lstat($real);
            if (!$safe($after) || !$safe($current)
                || !$same($opened, $after) || !$same($opened, $current)
                || !is_string($raw) || strlen($raw) !== $opened['size']) {
                throw new InvalidArgumentException('The private key file changed while reading.');
            }
        } finally { fclose($handle); }
        if (!is_string($raw) || str_contains(trim($raw), "\n") || str_contains(trim($raw), "\r")) {
            throw new InvalidArgumentException('The private key file contains invalid data.');
        }
        return CajunWebClient::key(trim($raw));
    }

    /**
     * Seven bounded read-only validations, never a card charge or customer mutation.
     * Caller must ensure the negative domain is not independently licensed.
     * @return array{outcome:string,sku:string,edition:string,term:string,checked_at:string,checks:array<string,mixed>,api_calls:int}
     */
    public static function run(CajunWebClient $client, #[\SensitiveParameter] string $key, string $domain, string $sku): array
    {
        $identity = CajunWebClient::identity($sku);
        if ($identity === null) throw new InvalidArgumentException('Choose one of the six Adult_Core license products.');
        $domain = CajunWebClient::domain($domain);
        if ($domain === self::NEGATIVE_DOMAIN) throw new InvalidArgumentException('The requested domain must not be the negative-test domain.');
        $key = CajunWebClient::key($key);
        // A single negative cross-product check is insufficient: the key
        // might also be granted one of the other Lite/Pro products.
        // Check all six exact SKUs and the independent domain-negative control.
        // Seven bounded calls fit the issuer's ten-per-minute/IP default limit
        // when operators avoid concurrent or repeated audit invocations.
        $checks = ['correct_product_domain' => $client->validate($key, $domain, $sku)];
        $otherProducts = [];
        foreach (CajunWebClient::products() as $otherSku => $_identity) {
            if ($otherSku === $sku) continue;
            $otherProducts[$otherSku] = $client->validate($key, $domain, $otherSku);
        }
        $checks['other_products'] = $otherProducts;
        $checks['unregistered_domain'] = $client->validate($key, self::NEGATIVE_DOMAIN, $sku);
        $results = [$checks['correct_product_domain'], ...array_values($otherProducts), $checks['unregistered_domain']];
        // A confirmed unsafe grant or explicit denial remains a failure,
        // even when a different control times out. An outage cannot conceal
        // definitive evidence of incorrect product/domain binding.
        $confirmedFailure = $checks['correct_product_domain'] === 'denied'
            || in_array('valid', $otherProducts, true)
            || $checks['unregistered_domain'] === 'valid';
        $outcome = $confirmedFailure ? 'failed'
            : (in_array('transient', $results, true) ? 'inconclusive' : 'passed');
        return [
            'outcome' => $outcome, 'sku' => $sku, 'edition' => $identity['edition'],
            'term' => $identity['term'], 'checked_at' => gmdate('Y-m-d\\TH:i:s\\Z'),
            'checks' => $checks, 'api_calls' => count($results),
        ];
    }
}
