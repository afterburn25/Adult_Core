<?php

declare(strict_types=1);

namespace AdultCore\Media;

use AdultCore\Auth\RolePolicy;
use AdultCore\Moderation\ModerationRepository;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/** Private schedule state. It never publishes directly or weakens final evidence checks. */
final class ContentSchedules
{
    private const MAX_ATTEMPTS=5;
    private readonly Closure $clock;

    public function __construct(private readonly PDO $pdo,?Closure $clock=null)
    {$this->clock=$clock??static fn():DateTimeImmutable=>new DateTimeImmutable('now',new DateTimeZone('UTC'));}

    public static function parseScheduledAt(mixed $value,?DateTimeImmutable $now=null):string
    {
        if(!is_string($value)||preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$value)!==1)
            throw new RuntimeException('Choose a valid UTC publication time.');
        $zone=new DateTimeZone('UTC');
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,$zone);
        $errors=DateTimeImmutable::getLastErrors();
        if(!$date||($errors!==false&&($errors['warning_count']>0||$errors['error_count']>0))
            ||$date->format('Y-m-d\TH:i')!==$value)
            throw new RuntimeException('Choose a valid UTC publication time.');
        $now=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone);
        if($date<$now->modify('+5 minutes')||$date>$now->modify('+366 days'))
            throw new RuntimeException('Schedule publication between five minutes and one year from now.');
        return $date->format('Y-m-d H:i:00');
    }

    public function schedule(int $contentId,int $actorId,int $expectedRevision,string $expectedTitle,
        string $visibility,string $note,string $scheduledAt):int
    {
        if($contentId<1||$actorId<1||$expectedRevision<0||!in_array($visibility,['members','paid'],true)
            ||preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/D',$scheduledAt)!==1)
            throw new RuntimeException('Invalid scheduled publication request.');
        $canonical=self::parseScheduledAt(str_replace(' ','T',substr($scheduledAt,0,16)),($this->clock)());
        if($canonical!==$scheduledAt)throw new RuntimeException('Invalid scheduled publication request.');
        $expectedTitle=ModerationRepository::validateTitle($expectedTitle);
        $note=ModerationRepository::validateNote($note);
        $this->pdo->beginTransaction();
        try{
            $this->requirePublisher($actorId);
            $q=$this->pdo->prepare('SELECT title,status,visibility,review_status,tier_id FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([$contentId]);$content=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($content)||$content['status']!=='draft'||$content['visibility']!=='private'
                ||$content['review_status']!=='pending'||!hash_equals((string)$content['title'],$expectedTitle))
                throw new RuntimeException('Private draft changed or cannot be scheduled.');
            $tier=$content['tier_id']===null?null:(int)$content['tier_id'];
            if(($visibility==='members'&&$tier!==null)||($visibility==='paid'&&$tier===null))
                throw new RuntimeException('Scheduled visibility does not match the draft tier.');
            $q=$this->pdo->prepare('SELECT revision,status FROM ac_content_schedules WHERE content_id=? FOR UPDATE');
            $q->execute([$contentId]);$existing=$q->fetch(PDO::FETCH_ASSOC);
            if($existing===false){
                if($expectedRevision!==0)throw new RuntimeException('Publication schedule changed; reload the content library.');
                $revision=1;
                $q=$this->pdo->prepare("INSERT INTO ac_content_schedules
                    (content_id,revision,status,scheduled_at,actor_id,expected_title_sha256,visibility,note,claim_token,attempts,last_error,created_at,updated_at,completed_at)
                    VALUES (?,?,'scheduled',?,?,?,?,?,NULL,0,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP(),NULL)");
                $q->execute([$contentId,$revision,$scheduledAt,$actorId,hash('sha256',$expectedTitle),$visibility,$note]);
            }else{
                if((int)$existing['revision']!==$expectedRevision
                    ||!in_array($existing['status'],['scheduled','failed','cancelled'],true))
                    throw new RuntimeException('Publication schedule changed; reload the content library.');
                $revision=$expectedRevision+1;
                $q=$this->pdo->prepare("UPDATE ac_content_schedules SET revision=?,status='scheduled',scheduled_at=?,actor_id=?,
                    expected_title_sha256=?,visibility=?,note=?,claim_token=NULL,attempts=0,last_error=NULL,
                    updated_at=UTC_TIMESTAMP(),completed_at=NULL WHERE content_id=? AND revision=?");
                $q->execute([$revision,$scheduledAt,$actorId,hash('sha256',$expectedTitle),$visibility,$note,$contentId,$expectedRevision]);
                if($q->rowCount()!==1)throw new RuntimeException('Publication schedule changed; reload the content library.');
            }
            $this->audit($contentId,$actorId,'content_scheduled','Future publication scheduled; all approvals will be revalidated when due.');
            $this->pdo->commit();return $revision;
        }catch(Throwable $e){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($e instanceof \PDOException&&$e->getCode()==='23000')
                throw new RuntimeException('Publication schedule changed; reload the content library.');
            throw $e;
        }
    }

    public function cancel(int $contentId,int $actorId,int $expectedRevision):void
    {
        if($contentId<1||$actorId<1||$expectedRevision<1)throw new RuntimeException('Invalid schedule cancellation.');
        $this->pdo->beginTransaction();
        try{
            $this->requirePublisher($actorId);
            $q=$this->pdo->prepare("UPDATE ac_content_schedules SET revision=revision+1,status='cancelled',claim_token=NULL,
                last_error=NULL,updated_at=UTC_TIMESTAMP(),completed_at=UTC_TIMESTAMP()
                WHERE content_id=? AND revision=? AND status IN ('scheduled','failed')");
            $q->execute([$contentId,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Publication schedule changed; reload the content library.');
            $this->audit($contentId,$actorId,'content_schedule_cancelled','Future publication schedule cancelled; content state was unchanged.');
            $this->pdo->commit();
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** @return list<array<string,mixed>> */
    public function calendar():array
    {
        $q=$this->pdo->query("SELECT s.content_id,s.revision,s.status,s.scheduled_at,s.visibility,s.attempts,s.last_error,
            s.updated_at,c.title,c.status AS content_status,c.visibility AS content_visibility
            FROM ac_content_schedules s JOIN ac_content c ON c.id=s.content_id
            WHERE (s.status IN ('scheduled','processing','failed')
                OR (s.status='published' AND s.completed_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY))
            ORDER BY CASE s.status WHEN 'processing' THEN 0 WHEN 'failed' THEN 1 WHEN 'scheduled' THEN 2 ELSE 3 END,
                s.scheduled_at ASC,s.content_id ASC LIMIT 100");
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param callable(array<string,mixed>,string):void $publisher
     * @return array{claimed:int,published:int,failed:int,reconciled:int}
     */
    public function runDue(callable $publisher,int $limit=10):array
    {
        if($limit<1||$limit>10)throw new RuntimeException('Invalid scheduled publication batch size.');
        $summary=['claimed'=>0,'published'=>0,'failed'=>0,'reconciled'=>0];
        for($i=0;$i<$limit;$i++){
            $token=bin2hex(random_bytes(32));$job=$this->claim($token);
            if($job===null)break;
            ++$summary['claimed'];
            try{
                $title=$this->currentTitle((int)$job['content_id']);
                if(!hash_equals((string)$job['expected_title_sha256'],hash('sha256',$title)))
                    throw new RuntimeException('content_changed');
                if($this->completeIfPublished($job,$token,$title)){++$summary['reconciled'];continue;}
                $publisher($job,$title);
                if(!$this->completeIfPublished($job,$token,$title))throw new RuntimeException('publication_not_committed');
                ++$summary['published'];
            }catch(Throwable){$this->fail((int)$job['content_id'],$token,'publication_refused');++$summary['failed'];}
        }
        return $summary;
    }

    /** @return array<string,mixed>|null */
    private function claim(string $token):?array
    {
        $this->pdo->beginTransaction();
        try{
            $this->pdo->exec("UPDATE ac_content_schedules SET status='failed',claim_token=NULL,last_error='worker_interrupted',
                updated_at=UTC_TIMESTAMP() WHERE status='processing' AND attempts>=5
                AND updated_at<UTC_TIMESTAMP()-INTERVAL 15 MINUTE");
            $q=$this->pdo->query("SELECT * FROM ac_content_schedules WHERE attempts<5 AND
                ((status='scheduled' AND scheduled_at<=UTC_TIMESTAMP()) OR
                 (status='processing' AND updated_at<UTC_TIMESTAMP()-INTERVAL 15 MINUTE))
                ORDER BY scheduled_at ASC,content_id ASC LIMIT 1 FOR UPDATE");
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)){$this->pdo->commit();return null;}
            $q=$this->pdo->prepare("UPDATE ac_content_schedules SET status='processing',claim_token=?,attempts=attempts+1,
                last_error=NULL,updated_at=UTC_TIMESTAMP() WHERE content_id=?");
            $q->execute([$token,(int)$row['content_id']]);
            $row['attempts']=(int)$row['attempts']+1;$this->pdo->commit();return $row;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function currentTitle(int $contentId):string
    {
        $q=$this->pdo->prepare('SELECT title FROM ac_content WHERE id=?');$q->execute([$contentId]);$title=$q->fetchColumn();
        if(!is_string($title))throw new RuntimeException('content_missing');return $title;
    }

    /** @param array<string,mixed> $job */
    private function completeIfPublished(array $job,string $token,string $title):bool
    {
        $this->pdo->beginTransaction();
        try{
            $q=$this->pdo->prepare('SELECT status,visibility,title FROM ac_content WHERE id=? FOR UPDATE');
            $q->execute([(int)$job['content_id']]);$content=$q->fetch(PDO::FETCH_ASSOC);
            $published=is_array($content)&&$content['status']==='published'
                &&$content['visibility']===$job['visibility']&&hash_equals((string)$content['title'],$title);
            if($published){
                $q=$this->pdo->prepare("UPDATE ac_content_schedules SET status='published',claim_token=NULL,last_error=NULL,
                    updated_at=UTC_TIMESTAMP(),completed_at=UTC_TIMESTAMP()
                    WHERE content_id=? AND status='processing' AND claim_token=?");
                $q->execute([(int)$job['content_id'],$token]);
                if($q->rowCount()!==1)throw new RuntimeException('schedule_claim_changed');
            }
            $this->pdo->commit();return $published;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    private function fail(int $contentId,string $token,string $code):void
    {
        if(!in_array($code,['publication_refused','worker_interrupted'],true))$code='publication_refused';
        $q=$this->pdo->prepare("UPDATE ac_content_schedules SET status='failed',claim_token=NULL,last_error=?,
            updated_at=UTC_TIMESTAMP(),completed_at=NULL WHERE content_id=? AND status='processing' AND claim_token=?");
        $q->execute([$code,$contentId,$token]);
    }

    private function requirePublisher(int $actorId):void
    {
        $q=$this->pdo->prepare("SELECT role FROM ac_users WHERE id=? AND status='active' LIMIT 1 FOR UPDATE");
        $q->execute([$actorId]);
        if(!RolePolicy::allows((string)$q->fetchColumn(),'content.publish'))
            throw new RuntimeException('Owner or administrator publication permission required.');
    }
    private function audit(int $contentId,int $actorId,string $action,string $note):void
    {$q=$this->pdo->prepare('INSERT INTO ac_moderation_actions(content_id,report_id,actor_id,action,note,created_at) VALUES (?,NULL,?,?,?,UTC_TIMESTAMP())');$q->execute([$contentId,$actorId,$action,$note]);}
}
