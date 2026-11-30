<?php
declare(strict_types=1);

namespace AdultCore\Support;

use RuntimeException;

/**
 * Offline Gate 8 acceptance evidence verifier. A caller must independently
 * establish reviewer identity, authority and the expected release revision.
 * No private key, site credentials, customer data or production permission.
 */
final class Gate8Acceptance
{
    public const CRITERIA = [
        'visual_builder_lite_pro',
        'creator_dashboard',
        'member_tier_and_account',
        'real_host_mobile_keyboard_accessibility',
        'pro_authenticated_cross_browser_playback',
        'provider_purchase_refund_access_lifecycle',
    ];

    public static function verify(
        string $json, string $signature, string $publicKey,
        string $trustedKeyFingerprint, string $expectedCommit,
        string $evidenceDirectory, ?int $now = null
    ): array {
        $now ??= time();
        if (strlen($json)>16384 || strlen($signature)>8192 || strlen($publicKey)>8192
            || !preg_match('/^[a-f0-9]{40}$/D',$expectedCommit)
            || !preg_match('/^[a-f0-9]{64}$/D',$trustedKeyFingerprint)) {
            throw new RuntimeException('Invalid acceptance input.');
        }
        $key=openssl_pkey_get_public($publicKey);
        if ($key===false) throw new RuntimeException('Invalid reviewer key.');
        $details=openssl_pkey_get_details($key);
        if (!is_array($details) || $details['type']!==OPENSSL_KEYTYPE_RSA
            || $details['bits']<2048
            || !hash_equals($trustedKeyFingerprint,hash('sha256',$details['key']))) {
            throw new RuntimeException('Reviewer key does not match independently pinned fingerprint.');
        }
        $sig=base64_decode(trim($signature),true);
        if ($sig===false || openssl_verify($json,$sig,$key,OPENSSL_ALGO_SHA256)!==1) {
            throw new RuntimeException('Acceptance signature invalid.');
        }
        $record=json_decode($json,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($record) || array_keys($record)!==[
            'schema','gate','commit','reviewed_at_utc','checks'
        ] || $record['schema']!=='adult-core-gate8-acceptance-v1'
            || $record['gate']!==8 || $record['commit']!==$expectedCommit
            || !is_string($record['reviewed_at_utc'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$record['reviewed_at_utc'])
            || !is_array($record['checks']) || array_keys($record['checks'])!==self::CRITERIA) {
            throw new RuntimeException('Acceptance record does not match release or required criteria.');
        }
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$record['reviewed_at_utc'],new \DateTimeZone('UTC'));
        if ($date===false || $date->format('Y-m-d\TH:i:s\Z')!==$record['reviewed_at_utc']
            || $date->getTimestamp()>$now || $now-$date->getTimestamp()>30*86400) {
            throw new RuntimeException('Acceptance record is stale or future-dated.');
        }
        $dir=realpath($evidenceDirectory);
        if ($dir===false || $dir==='/' || is_link($evidenceDirectory) || !is_dir($dir)
            || (fileperms($dir)&0077)!==0) throw new RuntimeException('Acceptance evidence must be private.');
        foreach (self::CRITERIA as $id) {
            $check=$record['checks'][$id];
            if (!is_array($check) || array_keys($check)!==['result','sha256']
                || $check['result']!=='pass' || !is_string($check['sha256'])
                || !preg_match('/^[a-f0-9]{64}$/D',$check['sha256'])) {
                throw new RuntimeException('Missing passing acceptance criterion.');
            }
            $path=$dir.'/'.$id.'.json';
            $file=\AdultCore\Release\SourceStageVerifier::inspectPrivateFile($path,1048576);
            if ($file['size']===0 || !hash_equals($check['sha256'],$file['sha256'])) {
                throw new RuntimeException('Acceptance evidence digest mismatch.');
            }
        }
        return [
            'schema'=>'adult-core-gate8-verification-v1','gate'=>8,
            'commit'=>$expectedCommit,'reviewed_at_utc'=>$record['reviewed_at_utc'],
            'criteria_verified'=>self::CRITERIA,'signed_acceptance_verified'=>true,
            'reviewer_authority_requires_independent_confirmation'=>true,
            'production_ready'=>false,
        ];
    }
}
