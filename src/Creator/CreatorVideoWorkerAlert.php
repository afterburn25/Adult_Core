<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Member\EmailDelivery;
use PDO;
use RuntimeException;
use Throwable;

/** Cooldown-bound, database-persisted email alerts for local Pro worker warnings. */
final class CreatorVideoWorkerAlert
{
    private const SETTING='pro_video_worker_alert_v1';
    private const SCHEMA='adult-core-pro-video-worker-alert-v1';

    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /** @return array<string,mixed> */
    public function dispatch(?int $now=null):array
    {
        $now??=time();
        if($now<1)throw new RuntimeException('Invalid worker alert time.');
        $config=EmailDelivery::loadConfig($this->root);
        $alerts=is_array($config)?EmailDelivery::workerAlerts($config):[
            'enabled'=>false,'minimum_interval_seconds'=>21600];
        $base=['schema'=>self::SCHEMA,'configured'=>$alerts['enabled'],'attempted'=>false,
            'accepted'=>false,'kind'=>'none','diagnostic_state'=>'unavailable','suppressed'=>false];
        if(!$alerts['enabled']||!is_array($config))return $base;
        if(!EmailDelivery::runtimeAvailable($config))return [...$base,'kind'=>'transport_unavailable'];
        $database=$this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if(!is_string($database)||$database==='')throw new RuntimeException('Worker alert database is unavailable.');
        $lock='adult_core_worker_alert_'.substr(hash('sha256',$database),0,24);
        $q=$this->pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
        if((int)$q->fetchColumn()!==1)return [...$base,'kind'=>'busy','suppressed'=>true];
        try{
            $report=(new CreatorVideoWorkerMonitor($this->root,$this->pdo))->report();
            $base['diagnostic_state']=(string)$report['diagnostic_state'];
            if($report['edition']!=='pro')return [...$base,'kind'=>'not_pro'];
            $state=$this->loadState();
            $attention=(bool)$report['manual_attention_required'];
            if(!$attention){
                if(!$state['active'])return [...$base,'kind'=>'healthy'];
                if($state['last_result']!=='accepted'){
                    $state['active']=false;$state['fingerprint']=null;
                    $state['diagnostic_state']=(string)$report['diagnostic_state'];
                    $this->saveState($state);
                    return [...$base,'kind'=>'healthy_after_unaccepted_warning'];
                }
                return $this->deliver($base,$state,$report,$config,true,$now);
            }
            $fingerprint=self::fingerprint($report);
            $last=self::unix($state['last_attempt_at']);
            $unchanged=$state['active']&&is_string($state['fingerprint'])
                &&hash_equals($state['fingerprint'],$fingerprint);
            if($unchanged&&$last!==null&&$now-$last<$alerts['minimum_interval_seconds']){
                return [...$base,'kind'=>'warning','suppressed'=>true];
            }
            $state['active']=true;$state['fingerprint']=$fingerprint;
            return $this->deliver($base,$state,$report,$config,false,$now);
        }finally{
            try{$release=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lock]);}
            catch(Throwable){/* The connection closing also releases the advisory lock. */}
        }
    }

    /** @return array<string,mixed> */
    public function status():array
    {
        $configured=false;$runtime=false;$valid=true;
        try{
            $config=EmailDelivery::loadConfig($this->root);
            if(is_array($config)){
                $configured=EmailDelivery::workerAlerts($config)['enabled'];
                $runtime=EmailDelivery::runtimeAvailable($config);
            }
            $state=$this->loadState();
        }catch(Throwable){$valid=false;$state=self::emptyState();}
        return [
            'schema'=>self::SCHEMA,
            'configured'=>$configured,
            'runtime_available'=>$runtime,
            'state_valid'=>$valid,
            'warning_active'=>$state['active'],
            'diagnostic_state'=>$state['diagnostic_state'],
            'last_attempt_at'=>$state['last_attempt_at'],
            'last_accepted_at'=>$state['last_accepted_at'],
            'last_recovery_at'=>$state['last_recovery_at'],
            'last_result'=>$state['last_result'],
            'delivery_failures'=>$state['delivery_failures'],
            'provider_delivery_verified'=>false,
            'inbox_delivery_verified'=>false,
        ];
    }

    /** @param array<string,mixed> $base @param array<string,mixed> $state @param array<string,mixed> $report @param array<string,mixed> $config @return array<string,mixed> */
    private function deliver(array $base,array $state,array $report,array $config,bool $recovery,int $now):array
    {
        $recipients=$this->pdo->query("SELECT email FROM ac_users
            WHERE status='active' AND role IN ('owner','admin') ORDER BY id ASC LIMIT 10")
            ->fetchAll(PDO::FETCH_COLUMN);
        $accepted=is_array($recipients)&&count($recipients)>0;$attempted=0;
        foreach(is_array($recipients)?$recipients:[] as $recipient){
            if(!is_string($recipient)){$accepted=false;continue;}
            ++$attempted;
            try{if(!EmailDelivery::sendWorkerAlert($recipient,$report,$recovery,$config))$accepted=false;}
            catch(Throwable){$accepted=false;}
        }
        if($attempted===0)$accepted=false;
        $timestamp=gmdate('Y-m-d\TH:i:s\Z',$now);
        $state['diagnostic_state']=(string)$report['diagnostic_state'];
        $state['last_attempt_at']=$timestamp;
        $state['last_result']=$accepted?'accepted':'failed';
        if($accepted){
            $state['delivery_failures']=0;
            if($recovery){$state['active']=false;$state['fingerprint']=null;$state['last_recovery_at']=$timestamp;}
            else{$state['active']=true;$state['last_accepted_at']=$timestamp;}
        }else{
            $state['delivery_failures']=min(1000000,$state['delivery_failures']+1);
        }
        $this->saveState($state);
        return [...$base,'attempted'=>true,'accepted'=>$accepted,
            'kind'=>$recovery?'recovery':'warning','suppressed'=>false];
    }

    /** @return array<string,mixed> */
    private function loadState():array
    {
        $q=$this->pdo->prepare('SELECT setting_value FROM ac_settings WHERE setting_key=? LIMIT 1');
        $q->execute([self::SETTING]);$raw=$q->fetchColumn();
        if($raw===false)return self::emptyState();
        if(!is_string($raw)||strlen($raw)<2||strlen($raw)>4096)
            throw new RuntimeException('Worker alert state is invalid.');
        try{$state=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
        catch(\JsonException $error){throw new RuntimeException('Worker alert state is malformed.',0,$error);}
        if(!is_array($state)||array_is_list($state)||array_keys($state)!==array_keys(self::emptyState())
            ||$state['schema']!==self::SCHEMA||!is_bool($state['active'])
            ||(!is_null($state['fingerprint'])&&(!is_string($state['fingerprint'])
                ||preg_match('/^[a-f0-9]{64}$/D',$state['fingerprint'])!==1))
            ||!is_string($state['diagnostic_state'])||strlen($state['diagnostic_state'])>40
            ||!self::timestamp($state['last_attempt_at'])||!self::timestamp($state['last_accepted_at'])
            ||!self::timestamp($state['last_recovery_at'])
            ||!in_array($state['last_result'],['none','accepted','failed'],true)
            ||!is_int($state['delivery_failures'])||$state['delivery_failures']<0
            ||$state['delivery_failures']>1000000)
            throw new RuntimeException('Worker alert state failed validation.');
        return $state;
    }

    /** @param array<string,mixed> $state */
    private function saveState(array $state):void
    {
        $raw=json_encode($state,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if(strlen($raw)>4096)throw new RuntimeException('Worker alert state is too large.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('INSERT INTO ac_settings (setting_key,setting_value) VALUES (?,?)
                ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
            $q->execute([self::SETTING,$raw]);$this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    /** @return array<string,mixed> */
    private static function emptyState():array
    {
        return ['schema'=>self::SCHEMA,'active'=>false,'fingerprint'=>null,
            'diagnostic_state'=>'none','last_attempt_at'=>null,'last_accepted_at'=>null,
            'last_recovery_at'=>null,'last_result'=>'none','delivery_failures'=>0];
    }

    /** @param array<string,mixed> $report */
    private static function fingerprint(array $report):string
    {
        $fields=[];
        foreach(['diagnostic_state','consecutive_failures','stale_processing_jobs','failed_jobs'] as $field)
            $fields[$field]=$report[$field]??null;
        return hash('sha256',json_encode($fields,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    private static function timestamp(mixed $value):bool
    {
        return $value===null||(is_string($value)
            &&preg_match('/^20[0-9]{2}-[01][0-9]-[0-3][0-9]T[0-2][0-9]:[0-5][0-9]:[0-5][0-9]Z$/D',$value)===1
            &&strtotime($value)!==false);
    }

    private static function unix(mixed $value):?int
    {
        if(!is_string($value))return null;$unix=strtotime($value);return $unix===false?null:$unix;
    }
}
