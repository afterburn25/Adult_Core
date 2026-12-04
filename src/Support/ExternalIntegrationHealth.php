<?php

declare(strict_types=1);

namespace AdultCore\Support;

use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Billing\BillingSchema;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Verification\VerificationSchema;

/**
 * Redacted local readiness checks for provider bridges.
 *
 * These checks never contact a provider and never return a configured provider
 * ID, secret, private path or assertion payload. A passing result establishes
 * local callback readiness only, not provider approval or commercial acceptance.
 */
final class ExternalIntegrationHealth
{
    /**
     * @param array<string,bool> $installedMigrations
     * @return list<array{name:string,pass:bool,detail:string}>
     */
    public static function checks(string $root,array $installedMigrations,string $edition):array
    {
        $definitions=[
            [
                'name'=>'Independent age/identity verification bridge',
                'config'=>'verification.php',
                'migration'=>VerificationSchema::VERSION,
                'callback'=>'POST /webhooks/verification',
                'pro_only'=>false,
            ],
            [
                'name'=>'Private image malware-scanner bridge',
                'config'=>'media-scan.php',
                'migration'=>MediaScanSchema::VERSION,
                'callback'=>'POST /webhooks/media-scan',
                'pro_only'=>false,
            ],
            [
                'name'=>'Private creator-video scanner bridge',
                'config'=>'creator-video-scan.php',
                'migration'=>CreatorVideoReviewSchema::VERSION,
                'callback'=>'POST /webhooks/creator-video-scan',
                'pro_only'=>true,
            ],
            [
                'name'=>'Member payment adapter bridge',
                'config'=>'payment-adapter.php',
                'migration'=>BillingSchema::VERSION,
                'callback'=>'POST /webhooks/billing',
                'pro_only'=>false,
            ],
        ];
        $checks=[];
        foreach($definitions as $definition){
            $state=self::configurationState($root.'/config/'.$definition['config']);
            $schemaReady=isset($installedMigrations[$definition['migration']]);
            $requirement=$definition['callback'].' over HTTPS with application/json, '
                .'X-AC-Timestamp and X-AC-Signature; contracted adapter and independent acceptance remain required.';
            if($definition['pro_only']&&$edition==='lite'&&$state==='missing'){
                $checks[]=[
                    'name'=>$definition['name'],
                    'pass'=>true,
                    'detail'=>'Not applicable to the installed Lite edition. Pro activation requires '.$requirement,
                ];
                continue;
            }
            $pass=in_array($edition,['lite','pro'],true)&&$state==='ready'&&$schemaReady;
            $detail=match($state){
                'missing'=>'Not configured. Private owner-only configuration is required. '.$requirement,
                'unsafe'=>'Private configuration is unsafe, malformed, disabled or unreadable. '.$requirement,
                default=>$schemaReady
                    ? 'Local configuration and schema are ready. '.$requirement
                    : 'Local configuration is valid, but its additive schema migration is pending. '.$requirement,
            };
            $checks[]=['name'=>$definition['name'],'pass'=>$pass,'detail'=>$detail];
        }
        return $checks;
    }

    private static function configurationState(string $path):string
    {
        clearstatcache(true,$path);
        if(!file_exists($path)&&!is_link($path))return 'missing';
        $parent=dirname($path);
        $parentInfo=@lstat($parent);
        $before=@lstat($path);
        if(is_link($parent)||is_link($path)||!is_readable($path)
            ||!is_array($parentInfo)||($parentInfo['mode']&0170000)!==0040000
            ||!is_array($before)||($before['mode']&0170000)!==0100000
            ||($before['nlink']??0)!==1){
            return 'unsafe';
        }
        // The installed targets are Linux/Apache and Linux/VPS. Refuse group
        // or other access there; Windows development ACLs do not map to POSIX
        // mode bits and are therefore covered by Linux CI/host acceptance.
        if(DIRECTORY_SEPARATOR==='/'
            &&((($parentInfo['mode']&0077)!==0)||(($before['mode']&0077)!==0))){
            return 'unsafe';
        }
        try{
            $config=(static function(string $privateFile):mixed{return require $privateFile;})($path);
        }catch(\Throwable){
            return 'unsafe';
        }
        clearstatcache(true,$path);
        $after=@lstat($path);
        if(!is_array($after))return 'unsafe';
        foreach(['dev','ino','mode','nlink','size','mtime','ctime'] as $field){
            if(($before[$field]??null)!==($after[$field]??null))return 'unsafe';
        }
        return is_array($config)
            &&($config['enabled']??false)===true
            &&is_string($config['provider']??null)
            &&preg_match('/^[a-z][a-z0-9_-]{2,39}$/D',$config['provider'])===1
            &&is_string($config['hmac_secret_hex']??null)
            &&preg_match('/^[a-f0-9]{64,128}$/D',$config['hmac_secret_hex'])===1
                ?'ready':'unsafe';
    }
}
