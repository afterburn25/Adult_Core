<?php

declare(strict_types=1);

namespace AdultCore\Licensing;

/** HMAC protected per-product cache. It cannot be reused for the other edition. */
final class LicenseState
{
    public const MAX_BYTES = 4096;
    public const CHECKING = 'checking';
    private const FIELDS = ['schema','sku','fingerprint','verdict','checked_at','last_success','mac'];
    public static function fingerprint(string $key, string $domain, string $sku): string
    {
        return hash('sha256', $sku . "\0" . $domain . "\0" . $key);
    }

    public static function encode(string $key, string $domain, string $appKey, string $verdict, int $checkedAt, int $lastSuccess, string $sku): string
    {
        if (!self::supportsVerdict($sku, $verdict)) {
            throw new \InvalidArgumentException('Invalid licensed product or verdict.');
        }
        $data = [
            'schema' => 1, 'sku' => $sku,
            'fingerprint' => self::fingerprint($key, $domain, $sku),
            'verdict' => $verdict, 'checked_at' => $checkedAt, 'last_success' => $lastSuccess,
        ];
        $canonical = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $data['mac'] = hash_hmac('sha256', $canonical, $appKey);
        return json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private static function supportsVerdict(string $sku, mixed $verdict): bool
    {
        if (CajunWebClient::identity($sku) !== null) {
            return in_array($verdict, ['valid', 'denied', self::CHECKING], true);
        }
        return ModuleLicenseManager::sku($sku) && in_array($verdict, ['valid', 'denied'], true);
    }

    /**
     * Read only a small, regular, single-link cache file. Do not accept a
     * replaced file or bytes read across an in-place write. This is a local
     * custody check, not a substitute for the signed receipt verification.
     */
    public static function read(string $path, int $limit = self::MAX_BYTES, bool $ownerOnly = false): ?string
    {
        clearstatcache(true,$path);
        $before=@lstat($path);
        $safe=static fn($s):bool=>is_array($s)
            && ($s['mode'] & 0170000)===0100000 && $s['nlink']===1
            && $s['size']>0 && $s['size']<=$limit
            && (!$ownerOnly || ($s['mode'] & 0077) === 0);
        if(!$safe($before))return null;
        $fp=@fopen($path,'rb');
        if(!is_resource($fp))return null;
        try{
            $same=static function(array $a,array $b):bool{
                foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
                    if($a[$field]!==$b[$field])return false;
                }
                return true;
            };
            $opened=fstat($fp);
            if(!$safe($opened)||!$same($before,$opened))return null;
            $raw=stream_get_contents($fp,$limit+1);
            $after=fstat($fp);
            clearstatcache(true,$path);
            $current=@lstat($path);
            if(!$safe($after)||!$safe($current)||!$same($opened,$after)||!$same($opened,$current)
                ||!is_string($raw)||strlen($raw)!==$opened['size'])return null;
            return $raw;
        }finally{fclose($fp);}
    }

    /** @return array{verdict:string,checked_at:int,last_success:int}|null */
    public static function decode(string $raw, string $key, string $domain, string $appKey, string $sku, ?int $now = null): ?array
    {
        try {
            if ($raw==='' || strlen($raw)>self::MAX_BYTES) return null;
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($data) || count($data)!==count(self::FIELDS)
                || array_diff(array_keys($data),self::FIELDS)!==[] || ($data['schema'] ?? null) !== 1 || ($data['sku'] ?? null) !== $sku
                || ($data['fingerprint'] ?? null) !== self::fingerprint($key, $domain, $sku)
                || !self::supportsVerdict($sku, $data['verdict'] ?? null)
                || !is_int($data['checked_at'] ?? null) || !is_int($data['last_success'] ?? null)
                || !is_string($data['mac'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['mac'])) return null;
            $canonical = json_encode([
                'schema' => $data['schema'], 'sku' => $data['sku'], 'fingerprint' => $data['fingerprint'],
                'verdict' => $data['verdict'], 'checked_at' => $data['checked_at'],
                'last_success' => $data['last_success'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (!hash_equals(hash_hmac('sha256', $canonical, $appKey), $data['mac'])) return null;
            $now ??= time();
            if ($data['checked_at'] < 0 || $data['checked_at'] > $now + 300
                || $data['last_success'] < 0 || $data['last_success'] > $data['checked_at']
                || ($data['verdict'] !== 'denied' && $data['last_success'] === 0)) return null;
            return ['verdict' => $data['verdict'], 'checked_at' => $data['checked_at'], 'last_success' => $data['last_success']];
        } catch (\Throwable) { return null; }
    }
}
