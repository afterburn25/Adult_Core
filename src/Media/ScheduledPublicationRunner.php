<?php

declare(strict_types=1);

namespace AdultCore\Media;

use AdultCore\Creator\CreatorVideoModeration;
use AdultCore\Moderation\ModerationRepository;
use PDO;

/** Invokes the existing final publication authority for claimed due schedules. */
final class ScheduledPublicationRunner
{
    public function __construct(private readonly string $root,private readonly PDO $pdo){}

    /** @return array{claimed:int,published:int,failed:int,reconciled:int} */
    public function run(int $limit=10):array
    {
        $repo=new ModerationRepository($this->pdo);
        $videos=new CreatorVideoModeration($this->root,$this->pdo);
        return (new ContentSchedules($this->pdo))->runDue(
            function(array $job,string $title)use($repo,$videos):void{
                $repo->publishDraft((int)$job['content_id'],(int)$job['actor_id'],$title,
                    (string)$job['visibility'],(string)$job['note'],new PrivateMedia($this->root),
                    static fn(int $mediaId):bool=>$videos->publicationEligible($mediaId));
            },$limit
        );
    }
}
