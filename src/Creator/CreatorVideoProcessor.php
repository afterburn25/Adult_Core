<?php

declare(strict_types=1);

namespace AdultCore\Creator;

use AdultCore\Pro\PrivateHlsIntegrity;
use AdultCore\Pro\PrivateVideoHls;
use AdultCore\Pro\PrivateVideoThumbnail;
use AdultCore\Pro\PrivateVideoTranscode;
use AdultCore\Pro\ProWorkerExecutionGuard;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Local Pro FFmpeg orchestration for one claimed creator-video input.
 * A retained pending_scan attempt is NOT a successful job, approved media,
 * delivery authorization or publication decision.
 */
final class CreatorVideoProcessor
{
    private const MAX_MANIFEST_BYTES=32768;
    private const STALE_AFTER_SECONDS=1800;

    public function __construct(
        private readonly string $root,
        private readonly PDO $pdo,
        private readonly CreatorVideoJobQueue $queue,
    ){}

    /** @return null|array{job_id:int,attempt:int,status:string} */
    public function processNext():?array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Creator video processing is console-only.');
        // Existing runtime-upgrade installations already invoke this class
        // through the stable CLI wrapper, so alert dispatch belongs here.
        if(CreatorVideoWorkerTelemetry::inspect($this->root)!==null)$this->dispatchAlert('preflight');
        try{$result=$this->processNextLocked();}
        catch(Throwable $error){$this->dispatchAlert('warning');throw $error;}
        $this->dispatchAlert('settlement');
        return $result;
    }

    /** @return null|array{job_id:int,attempt:int,status:string} */
    private function processNextLocked():?array
    {
        $worker=CreatorVideoWorkerLifecycle::begin($this->root);
        $lifetime=null;$claim=null;$attempt=null;$jobLock=null;$telemetryStarted=false;$telemetrySettled=false;$outputsStaged=false;
        try{
            CreatorVideoWorkerTelemetry::start($this->root);$telemetryStarted=true;
            $lifetime=ProWorkerExecutionGuard::enter($this->root);
            $storage=new PrivateVideoIntakeStorage($this->root);
            $claim=$this->queue->claimNext($storage);
            if($claim===null){CreatorVideoWorkerTelemetry::finish($this->root,'idle');$telemetrySettled=true;return null;}
            $jobLock=$this->jobLock($claim['job_id']);
            $attempt=$this->reserve($claim);
            $normalized=(new PrivateVideoTranscode($this->root))->render(
                $claim['input_key'],$attempt['normalized_key']);
            $thumbnail=(new PrivateVideoThumbnail($this->root))->render(
                $attempt['normalized_key'],$attempt['thumbnail_key']);
            $hls=(new PrivateVideoHls($this->root))->render(
                $attempt['normalized_key'],$attempt['hls_bundle_key']);
            $manifest=$this->manifest($claim,$attempt,$normalized,$thumbnail,$hls);
            $this->stagePendingScan($claim,$attempt,$manifest,$storage);$outputsStaged=true;
            CreatorVideoWorkerTelemetry::finish($this->root,'processed');$telemetrySettled=true;
            return ['job_id'=>$claim['job_id'],'attempt'=>$attempt['attempt_number'],'status'=>'pending_scan'];
        }catch(Throwable $error){
            if(is_array($claim)&&!$outputsStaged){
                try{$this->recordFailure($claim,$attempt);}
                catch(Throwable){/* Preserve the original processing failure. */}
            }
            if($telemetryStarted&&!$telemetrySettled){
                try{CreatorVideoWorkerTelemetry::finish($this->root,'failed');}
                catch(Throwable){/* Preserve the original processing failure. */}
            }
            throw $error;
        }finally{
            if(is_resource($jobLock))fclose($jobLock);
            if(is_resource($lifetime))fclose($lifetime);
            fclose($worker);
        }
    }

    private function dispatchAlert(string $phase):void
    {
        try{(new CreatorVideoWorkerAlert($this->root,$this->pdo))->dispatch();}
        catch(Throwable){error_log('Pro video worker alert '.$phase.' was unavailable; inspect private diagnostics.');}
    }

    /** Owner-triggered recovery of a locally abandoned cooperating attempt. */
    public function recoverStale(int $jobId,int $actorId):void
    {
        if(PHP_SAPI!=='cli'||$jobId<1||$actorId<1)
            throw new RuntimeException('Invalid stale creator video recovery request.');
        $worker=CreatorVideoWorkerLifecycle::begin($this->root);
        $lifetime=null;$lock=null;
        $attempt=null;
        try{
            $lifetime=ProWorkerExecutionGuard::enter($this->root);
            $lock=$this->jobLock($jobId);
            $this->pdo->beginTransaction();
            $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' FOR UPDATE");
            $q->execute([$actorId]);$role=$q->fetchColumn();
            if(!is_string($role)||!\AdultCore\Auth\RolePolicy::allows($role,'content.publish'))
                throw new RuntimeException('Video processing recovery permission required.');
            $q=$this->pdo->prepare("SELECT j.id,j.video_input_id,j.attempts,j.claimed_at,a.id AS attempt_id,
                    a.normalized_key,a.thumbnail_key,a.hls_bundle_key,a.status AS attempt_status,v.content_id
                FROM ac_creator_video_jobs j
                JOIN ac_creator_video_job_attempts a ON a.job_id=j.id AND a.attempt_number=j.attempts
                JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
                WHERE j.id=? AND j.status='processing' FOR UPDATE");
            $q->execute([$jobId]);$attempt=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($attempt)||$attempt['attempt_status']!=='processing'
                ||!is_string($attempt['claimed_at'])||strtotime($attempt['claimed_at'].' UTC')===false
                ||strtotime($attempt['claimed_at'].' UTC')>time()-self::STALE_AFTER_SECONDS)
                throw new RuntimeException('Creator video attempt is not recoverable as stale.');
            $note='Owner recovered an abandoned local processing claim after the bounded stale interval.';
            $q=$this->pdo->prepare("UPDATE ac_creator_video_job_attempts SET status='failed',failed_at=UTC_TIMESTAMP(),failure_note=?
                WHERE id=? AND status='processing'");
            $q->execute([$note,(int)$attempt['attempt_id']]);
            $q=$this->pdo->prepare("UPDATE ac_creator_video_jobs SET status='failed',failed_at=UTC_TIMESTAMP(),failure_note=?
                WHERE id=? AND status='processing'");
            $q->execute([$note,$jobId]);
            if($q->rowCount()!==1)throw new RuntimeException('Stale creator video recovery changed.');
            $this->audit((int)$attempt['content_id'],$actorId,'creator_video_processing_recovered',$note);
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
        finally{if(is_resource($lock))fclose($lock);if(is_resource($lifetime))fclose($lifetime);fclose($worker);}
        // Any partial exact-key outputs remain private and unregistered for a
        // later evidence-aware cleanup pass. Recovery never guesses at file
        // ownership or recursively deletes a path that may still be changing.
    }

    /** @param array<string,mixed> $claim @return array<string,mixed> */
    private function reserve(array $claim):array
    {
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT attempts,claim_token_sha256,input_sha256,input_bytes
                FROM ac_creator_video_jobs WHERE id=? AND status='processing' FOR UPDATE");
            $q->execute([$claim['job_id']]);$job=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($job)||!hash_equals((string)$job['claim_token_sha256'],hash('sha256',$claim['claim_token']))
                ||(int)$job['attempts']<1||(int)$job['attempts']>3
                ||!hash_equals((string)$job['input_sha256'],$claim['input_sha256'])
                ||(int)$job['input_bytes']!==$claim['input_bytes'])
                throw new RuntimeException('Creator video processing claim changed before reservation.');
            $keys=[];$reserved=false;
            for($try=0;$try<5;$try++){
                $keys=[bin2hex(random_bytes(20)),bin2hex(random_bytes(20)),bin2hex(random_bytes(20))];
                $raw=$this->pdo->prepare('SELECT COUNT(*) FROM ac_creator_video_inputs WHERE input_key=?');
                $raw->execute([$keys[0]]);
                if(count(array_unique([...$keys,$claim['input_key']]))===4
                    &&(int)$raw->fetchColumn()===0&&$this->targetsAbsent($keys)){$reserved=true;break;}
            }
            if(!$reserved)throw new RuntimeException('Creator video output key reservation failed.');
            $q=$this->pdo->prepare("INSERT INTO ac_creator_video_job_attempts
                (job_id,attempt_number,input_sha256,input_bytes,normalized_key,thumbnail_key,hls_bundle_key,status,started_at)
                VALUES (?,?,?,?,?,?,?,'processing',UTC_TIMESTAMP())");
            $q->execute([$claim['job_id'],(int)$job['attempts'],$claim['input_sha256'],$claim['input_bytes'],...$keys]);
            $id=(int)$this->pdo->lastInsertId();
            $this->pdo->commit();
            return ['id'=>$id,'attempt_number'=>(int)$job['attempts'],'normalized_key'=>$keys[0],
                'thumbnail_key'=>$keys[1],'hls_bundle_key'=>$keys[2]];
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    /** @param array<string,mixed> $claim @param array<string,mixed> $attempt */
    private function manifest(array $claim,array $attempt,array $normalized,array $thumbnail,array $hls):array
    {
        $dir=$this->workspace();
        $normalizedPath=$dir.'/'.$attempt['normalized_key'].'.mp4';
        $thumbnailPath=$dir.'/'.$attempt['thumbnail_key'].'.jpg';
        $manifestPath=$dir.'/'.$attempt['hls_bundle_key'].'.hls/integrity.json';
        $appKey=$this->appKey();
        $hlsRaw=$this->readPrivate($manifestPath,self::MAX_MANIFEST_BYTES,null);
        $inventory=PrivateHlsIntegrity::verifyManifest($hlsRaw,$attempt['hls_bundle_key'],$appKey);
        $segments=$inventory['segments_per_rendition'];
        $bundleBytes=strlen($hlsRaw);
        foreach($inventory['files'] as $file)$bundleBytes+=(int)$file['bytes'];
        $durationMs=(int)round((float)$normalized['duration_seconds']*1000);
        $hlsDurationMs=(int)round((float)$hls['duration_seconds']*1000);
        if($bundleBytes!==(int)$hls['bytes']||abs($durationMs-$hlsDurationMs)>500)
            throw new RuntimeException('Creator video HLS result does not match normalized output.');
        $record=['schema'=>'adult-core-creator-video-processing-manifest-v1',
            'job_id'=>$claim['job_id'],'attempt'=>$attempt['attempt_number'],
            'input'=>['key'=>$claim['input_key'],'sha256'=>$claim['input_sha256'],'bytes'=>$claim['input_bytes']],
            'normalized'=>['key'=>$attempt['normalized_key'],'sha256'=>$this->hashPrivate($normalizedPath,(int)$normalized['bytes']),
                'bytes'=>(int)$normalized['bytes'],'width'=>(int)$normalized['width'],'height'=>(int)$normalized['height'],
                'duration_ms'=>$durationMs,'has_audio'=>(bool)$normalized['has_audio']],
            'thumbnail'=>['key'=>$attempt['thumbnail_key'],'sha256'=>$this->hashPrivate($thumbnailPath,(int)$thumbnail['bytes']),
                'bytes'=>(int)$thumbnail['bytes'],'width'=>(int)$thumbnail['width'],'height'=>(int)$thumbnail['height']],
            'hls'=>['bundle_key'=>$attempt['hls_bundle_key'],'manifest_sha256'=>hash('sha256',$hlsRaw),
                'manifest_bytes'=>strlen($hlsRaw),'bundle_bytes'=>$bundleBytes,
                'duration_ms'=>$hlsDurationMs,
                'segments_per_rendition'=>$segments,'renditions'=>$hls['renditions']],
        ];
        $record['mac']=$this->mac($record,$appKey);
        return $record;
    }

    /** @param array<string,mixed> $claim @param array<string,mixed> $attempt @param array<string,mixed> $manifest */
    private function stagePendingScan(array $claim,array $attempt,array $manifest,PrivateVideoIntakeStorage $storage):void
    {
        $raw=self::encode($manifest);
        if(strlen($raw)>self::MAX_MANIFEST_BYTES)throw new RuntimeException('Creator video output manifest exceeds limit.');
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT j.claim_token_sha256,j.status,j.attempts,j.input_key,j.input_sha256,j.input_bytes,
                    v.content_id,v.status AS input_status,d.status AS plan_status,c.status AS content_status,
                    c.visibility,c.review_status
                FROM ac_creator_video_jobs j
                JOIN ac_creator_video_inputs v ON v.id=j.video_input_id
                JOIN ac_creator_drafts d ON d.id=v.creator_draft_id
                JOIN ac_creator_content x ON x.creator_draft_id=v.creator_draft_id AND x.content_id=v.content_id
                JOIN ac_content c ON c.id=v.content_id
                WHERE j.id=? FOR UPDATE");
            $q->execute([$claim['job_id']]);$job=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($job)||$job['status']!=='processing'||(int)$job['attempts']!==$attempt['attempt_number']
                ||!hash_equals((string)$job['claim_token_sha256'],hash('sha256',$claim['claim_token']))
                ||$job['input_status']!=='authorized'||$job['plan_status']!=='submitted'
                ||$job['content_status']!=='draft'||$job['visibility']!=='private'||$job['review_status']!=='pending'
                ||!hash_equals((string)$job['input_key'],$claim['input_key'])
                ||!hash_equals((string)$job['input_sha256'],$claim['input_sha256'])
                ||(int)$job['input_bytes']!==$claim['input_bytes']
                ||!$storage->matches($claim['input_key'],$claim['input_bytes'],$claim['input_sha256']))
                throw new RuntimeException('Creator video authorization changed before output staging.');
            $this->verifyManifestOutputs($manifest);
            $q=$this->pdo->prepare("UPDATE ac_creator_video_job_attempts SET status='pending_scan',manifest_json=?,
                    manifest_sha256=?,manifest_mac=?,staged_at=UTC_TIMESTAMP()
                WHERE id=? AND job_id=? AND attempt_number=? AND status='processing'");
            $q->execute([$raw,hash('sha256',$raw),$manifest['mac'],$attempt['id'],$claim['job_id'],$attempt['attempt_number']]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video attempt changed before staging.');
            $this->audit((int)$job['content_id'],$this->queuedBy($claim['job_id']),
                'creator_video_outputs_staged',
                'Exact private derived outputs were retained pending scanner and separate owner review; no media registration, approval or publication occurred.');
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
    }

    /** @param array<string,mixed> $claim @param null|array<string,mixed> $attempt */
    private function recordFailure(array $claim,?array $attempt):void
    {
        $note='Private video processing failed before a reviewable exact-output manifest was retained.';
        if($attempt===null){$this->queue->fail($claim['job_id'],$claim['claim_token'],$note);return;}
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare("SELECT claim_token_sha256,status FROM ac_creator_video_jobs WHERE id=? FOR UPDATE");
            $q->execute([$claim['job_id']]);$job=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($job)||$job['status']!=='processing'
                ||!hash_equals((string)$job['claim_token_sha256'],hash('sha256',$claim['claim_token'])))
                throw new RuntimeException('Creator video failure claim changed.');
            $q=$this->pdo->prepare("UPDATE ac_creator_video_job_attempts SET status='failed',failed_at=UTC_TIMESTAMP(),failure_note=?
                WHERE id=? AND status='processing'");
            $q->execute([$note,$attempt['id']]);
            $q=$this->pdo->prepare("UPDATE ac_creator_video_jobs SET status='failed',failed_at=UTC_TIMESTAMP(),failure_note=?
                WHERE id=? AND status='processing'");
            $q->execute([$note,$claim['job_id']]);
            if($q->rowCount()!==1)throw new RuntimeException('Creator video failure state changed.');
            $this->pdo->commit();
        }catch(Throwable $error){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $error;}
        // Failed attempt outputs are retained private and unregistered. Their
        // exact reserved keys remain in the attempt ledger; a retry always
        // receives new keys and therefore cannot overwrite them.
    }

    /** @param array<string,mixed> $manifest */
    private function verifyManifestOutputs(array $manifest):void
    {
        $mac=$manifest['mac']??null;$unsigned=array_slice($manifest,0,-1,true);
        if(!is_string($mac)||!hash_equals($mac,$this->mac($unsigned,$this->appKey())))
            throw new RuntimeException('Creator video output manifest authentication failed.');
        $dir=$this->workspace();
        $n=$manifest['normalized'];$t=$manifest['thumbnail'];$h=$manifest['hls'];
        if(!hash_equals($n['sha256'],$this->hashPrivate($dir.'/'.$n['key'].'.mp4',$n['bytes']))
            ||!hash_equals($t['sha256'],$this->hashPrivate($dir.'/'.$t['key'].'.jpg',$t['bytes'])))
            throw new RuntimeException('Creator video derived output changed before staging.');
        $raw=$this->readPrivate($dir.'/'.$h['bundle_key'].'.hls/integrity.json',$h['manifest_bytes'],$h['manifest_bytes']);
        if(!hash_equals($h['manifest_sha256'],hash('sha256',$raw)))
            throw new RuntimeException('Creator video HLS manifest changed before staging.');
        $inventory=PrivateHlsIntegrity::verifyManifest($raw,$h['bundle_key'],$this->appKey());
        $bundleBytes=strlen($raw);
        foreach($inventory['files'] as $relative=>$file){
            PrivateHlsIntegrity::read($this->root,$h['bundle_key'],$relative,$this->appKey());
            $bundleBytes+=(int)$file['bytes'];
        }
        if($bundleBytes!==$h['bundle_bytes']||$inventory['segments_per_rendition']!==$h['segments_per_rendition'])
            throw new RuntimeException('Creator video HLS inventory changed before staging.');
    }

    /** @return resource */
    private function jobLock(int $jobId)
    {
        $path=$this->root.'/storage/.creator-video-job-'.$jobId.'.lock';
        if(is_link($path)||(file_exists($path)&&!is_file($path)))throw new RuntimeException('Unsafe creator video job lock.');
        $mask=umask(0077);try{$fp=@fopen($path,'c+b');}finally{umask($mask);}
        if(!is_resource($fp))throw new RuntimeException('Cannot open creator video job lock.');
        clearstatcache(true,$path);$named=@lstat($path);$opened=fstat($fp);
        if(!is_array($named)||!is_array($opened)||($named['mode']&0170000)!==0100000
            ||($opened['mode']&0170000)!==0100000||$named['dev']!==$opened['dev']||$named['ino']!==$opened['ino']
            ||$named['nlink']!==1||$opened['nlink']!==1||!chmod($path,0600)||!flock($fp,LOCK_EX|LOCK_NB)){
            fclose($fp);throw new RuntimeException('Creator video job lock is unsafe or already active.');
        }
        return $fp;
    }

    private function workspace():string
    {
        $dir=$this->root.'/storage/pro-video-work';clearstatcache(true,$dir);$s=@lstat($dir);
        if(!is_array($s)||($s['mode']&0170000)!==0040000||($s['mode']&0077)!==0)
            throw new RuntimeException('Private creator video workspace unavailable.');
        return $dir;
    }

    private function readPrivate(string $path,int $limit,?int $expected):string
    {
        if($limit<1||$limit>self::MAX_MANIFEST_BYTES||($expected!==null&&($expected<1||$expected>$limit)))
            throw new RuntimeException('Invalid private manifest size.');
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0||$s['nlink']!==1
            ||$s['size']<1||$s['size']>$limit||($expected!==null&&$s['size']!==$expected))
            throw new RuntimeException('Unsafe private manifest file.');
        $fp=@fopen($path,'rb');if(!is_resource($fp))throw new RuntimeException('Private manifest read failed.');
        try{
            $opened=fstat($fp);$raw=stream_get_contents($fp,$limit+1);$after=fstat($fp);clearstatcache(true,$path);$current=@lstat($path);
            if(!is_array($opened)||!is_array($after)||!is_array($current)||!is_string($raw)
                ||strlen($raw)!==$opened['size']||$opened['dev']!==$s['dev']||$opened['ino']!==$s['ino'])
                throw new RuntimeException('Private manifest read failed.');
            foreach(['dev','ino','size','mtime','ctime','mode','nlink'] as $field)
                if($opened[$field]!==$after[$field]||$opened[$field]!==$current[$field])
                    throw new RuntimeException('Private manifest changed during read.');
            return $raw;
        }finally{fclose($fp);}
    }

    private function hashPrivate(string $path,int $expected):string
    {
        if($expected<1||$expected>268435456)throw new RuntimeException('Invalid private output size.');
        clearstatcache(true,$path);$s=@lstat($path);
        if(!is_array($s)||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0||$s['nlink']!==1||$s['size']!==$expected)
            throw new RuntimeException('Unsafe private output file.');
        $fp=@fopen($path,'rb');if(!is_resource($fp))throw new RuntimeException('Private output hash failed.');
        try{
            $opened=fstat($fp);$hash=hash_init('sha256');$read=0;
            if(!is_array($opened)||$opened['dev']!==$s['dev']||$opened['ino']!==$s['ino'])
                throw new RuntimeException('Private output changed before hashing.');
            while(!feof($fp)){$chunk=fread($fp,1048576);if(!is_string($chunk)||($chunk===''&&!feof($fp)))
                throw new RuntimeException('Private output hash failed.');if($chunk==='')break;$read+=strlen($chunk);hash_update($hash,$chunk);}
            $after=fstat($fp);clearstatcache(true,$path);$current=@lstat($path);
            if(!is_array($after)||!is_array($current)||$read!==$expected)
                throw new RuntimeException('Private output hash failed.');
            foreach(['dev','ino','size','mtime','ctime','mode','nlink'] as $field)
                if($opened[$field]!==$after[$field]||$opened[$field]!==$current[$field])
                    throw new RuntimeException('Private output changed during hashing.');
            return hash_final($hash);
        }finally{fclose($fp);}
    }

    /** @param array{0:string,1:string,2:string} $keys */
    private function targetsAbsent(array $keys):bool
    {
        $dir=$this->workspace();
        foreach([$dir.'/'.$keys[0].'.mp4',$dir.'/'.$keys[1].'.jpg',$dir.'/'.$keys[2].'.hls'] as $path)
            if(file_exists($path)||is_link($path))return false;
        return true;
    }

    private function appKey():string
    {
        $key=require $this->root.'/config/app-key.php';
        if(!is_string($key)||preg_match('/^[a-f0-9]{64}$/D',$key)!==1)throw new RuntimeException('Creator video site key unavailable.');
        return $key;
    }

    private function queuedBy(int $jobId):int
    {
        $q=$this->pdo->prepare('SELECT queued_by FROM ac_creator_video_jobs WHERE id=?');$q->execute([$jobId]);
        return (int)$q->fetchColumn();
    }

    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {
        $q=$this->pdo->prepare('INSERT INTO ac_moderation_actions
            (content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');
        $q->execute([$contentId,$actorId,$action,$note]);
    }

    private static function encode(array $record):string{return json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
    private function mac(array $record,string $key):string{return hash_hmac('sha256',"adult-core-creator-video-processing-manifest-v1\n".self::encode($record),hex2bin($key));}
}
