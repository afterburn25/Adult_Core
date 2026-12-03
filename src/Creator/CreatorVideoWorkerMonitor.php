<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use PDO;
use Throwable;

/** Redacted local queue/heartbeat diagnostics; never a supervisor certification. */
final class CreatorVideoWorkerMonitor
{
    private const RECENT_SECONDS=180;
    private const STALE_SECONDS=1800;

    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /** @return array<string,mixed> */
    public function report():array
    {
        $edition=$this->pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn();
        $jobSchema=CreatorVideoJobSchema::installed($this->pdo);
        $processingSchema=$jobSchema&&CreatorVideoProcessingSchema::installed($this->pdo);
        $telemetry=null;$telemetryValid=true;
        try{$telemetry=CreatorVideoWorkerTelemetry::inspect($this->root);}
        catch(Throwable){$telemetryValid=false;}
        $lifecycle=null;$lifecycleAvailable=true;
        try{$lifecycle=CreatorVideoWorkerLifecycle::status($this->root);}
        catch(Throwable){$lifecycleAvailable=false;}
        $queue=$this->queue($jobSchema,$processingSchema);
        $observed=is_array($telemetry)
            ?($telemetry['state']==='running'?$telemetry['last_started_at']:$telemetry['last_finished_at']):null;
        $age=self::age($observed);
        $recent=$telemetryValid&&is_array($telemetry)&&$age!==null&&$age<=self::RECENT_SECONDS;
        $state=self::state($edition,$jobSchema,$processingSchema,$telemetry,$telemetryValid,
            $lifecycle,$lifecycleAvailable,$recent,$queue);
        $attention=in_array($state,['unsafe','never_observed','stale','interrupted','failed','queue_attention'],true);
        return [
            'schema'=>'adult-core-pro-video-worker-diagnostics-v1',
            'edition'=>is_string($edition)?$edition:'unknown',
            'job_schema_installed'=>$jobSchema,
            'processing_schema_installed'=>$processingSchema,
            'diagnostic_state'=>$state,
            'manual_attention_required'=>$attention,
            'telemetry_present'=>is_array($telemetry),
            'telemetry_valid'=>$telemetryValid,
            'telemetry_state'=>is_array($telemetry)?$telemetry['state']:'unavailable',
            'last_outcome'=>is_array($telemetry)?$telemetry['last_outcome']:'none',
            'last_observed_at'=>$observed,
            'last_success_at'=>is_array($telemetry)?$telemetry['last_success_at']:null,
            'last_failure_at'=>is_array($telemetry)?$telemetry['last_failure_at']:null,
            'telemetry_age_seconds'=>$age,
            'recent_local_invocation'=>$recent,
            'consecutive_failures'=>is_array($telemetry)?$telemetry['consecutive_failures']:0,
            'local_worker_running'=>(bool)($lifecycle['local_worker_running']??false),
            'drain_requested'=>(bool)($lifecycle['drain_requested']??false),
            'drain_marker_valid'=>(bool)($lifecycle['drain_marker_valid']??false),
            'local_worker_quiesced'=>(bool)($lifecycle['local_worker_quiesced']??false),
            ...$queue,
            'supervisor_verified'=>false,
            'external_workers_quiesced'=>false,
            'database_writes_quiesced'=>false,
            'production_ready'=>false,
        ];
    }

    /** @return array<string,int|bool|null> */
    private function queue(bool $jobSchema,bool $processingSchema):array
    {
        $result=['queue_available'=>false,'total_jobs'=>0,'queued_jobs'=>0,'processing_jobs'=>0,
            'stale_processing_jobs'=>0,'failed_jobs'=>0,'oldest_queued_age_seconds'=>null,
            'processing_attempts'=>0,'pending_scan_attempts'=>0,'pending_review_attempts'=>0,
            'failed_attempts'=>0];
        if(!$jobSchema)return $result;
        $attemptJoin=$processingSchema
            ?' LEFT JOIN ac_creator_video_job_attempts a ON a.job_id=j.id AND a.attempt_number=j.attempts':'';
        $activeAttempt=$processingSchema?" AND (a.status IS NULL OR a.status='processing')":'';
        $row=$this->pdo->query("SELECT COUNT(*) AS total_jobs,
            COALESCE(SUM(j.status='queued'),0) AS queued_jobs,
            COALESCE(SUM(j.status='processing'),0) AS processing_jobs,
            COALESCE(SUM(j.status='processing'{$activeAttempt}
                AND j.claimed_at<UTC_TIMESTAMP()-INTERVAL ".self::STALE_SECONDS." SECOND),0) AS stale_processing_jobs,
            COALESCE(SUM(j.status='failed'),0) AS failed_jobs,
            MIN(CASE WHEN j.status='queued' THEN j.queued_at ELSE NULL END) AS oldest_queued_at
            FROM ac_creator_video_jobs j{$attemptJoin}")
            ->fetch(PDO::FETCH_ASSOC);
        if(!is_array($row))return $result;
        $result['queue_available']=true;
        foreach(['total_jobs','queued_jobs','processing_jobs','stale_processing_jobs','failed_jobs'] as $field)
            $result[$field]=(int)$row[$field];
        $result['oldest_queued_age_seconds']=self::age(is_string($row['oldest_queued_at'])
            ?$row['oldest_queued_at'].' UTC':null);
        if(!$processingSchema)return $result;
        $attempts=$this->pdo->query("SELECT
            COALESCE(SUM(status='processing'),0) AS processing_attempts,
            COALESCE(SUM(status='pending_scan'),0) AS pending_scan_attempts,
            COALESCE(SUM(status='pending_review'),0) AS pending_review_attempts,
            COALESCE(SUM(status='failed'),0) AS failed_attempts
            FROM ac_creator_video_job_attempts")->fetch(PDO::FETCH_ASSOC);
        if(is_array($attempts))foreach(['processing_attempts','pending_scan_attempts','pending_review_attempts','failed_attempts'] as $field)
            $result[$field]=(int)$attempts[$field];
        return $result;
    }

    /** @param null|array<string,mixed> $telemetry @param null|array<string,mixed> $lifecycle @param array<string,mixed> $queue */
    private static function state(mixed $edition,bool $jobSchema,bool $processingSchema,?array $telemetry,
        bool $telemetryValid,?array $lifecycle,bool $lifecycleAvailable,bool $recent,array $queue):string
    {
        if($edition!=='pro')return 'disabled';
        if(!$jobSchema||!$processingSchema)return 'schema_pending';
        if(!$telemetryValid||!$lifecycleAvailable||!is_array($lifecycle)
            ||(($lifecycle['drain_requested']??false)&&!($lifecycle['drain_marker_valid']??false)))return 'unsafe';
        if($lifecycle['drain_requested']??false)
            return ($lifecycle['local_worker_quiesced']??false)?'drained':'draining';
        if($lifecycle['local_worker_running']??false)return 'running';
        if(!is_array($telemetry))return 'never_observed';
        if($telemetry['state']==='running')return 'interrupted';
        if(!$recent)return 'stale';
        if($telemetry['state']==='failed'||$telemetry['consecutive_failures']>0)return 'failed';
        if(($queue['stale_processing_jobs']??0)>0||($queue['failed_jobs']??0)>0)return 'queue_attention';
        return 'idle_recent';
    }

    private static function age(mixed $timestamp):?int
    {
        if(!is_string($timestamp)||$timestamp==='')return null;
        $unix=strtotime($timestamp);
        if($unix===false)return null;
        $age=time()-$unix;
        return $age<0?0:min($age,315360000);
    }
}
