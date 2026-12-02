<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Creator\CreatorTakedownCases;
use AdultCore\Creator\CreatorTakedownSchema;
use AdultCore\Creator\CreatorTakedownAppeals;
use AdultCore\Verification\PerformerConsentScope;
use AdultCore\Creator\CreatorTakedownAppealSchema;
use AdultCore\Creator\CreatorVideoIntake;
use AdultCore\Creator\CreatorVideoSchema;
use AdultCore\Creator\CreatorVideoJobSchema;
use AdultCore\Creator\CreatorVideoProcessingSchema;
use AdultCore\Creator\CreatorVideoReview;
use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Creator\CreatorVideoRegistrationSchema;
use AdultCore\Creator\CreatorVideoModeration;
use AdultCore\Creator\CreatorVideoJobQueue;
use AdultCore\Creator\CreatorEvidenceRetention;
use AdultCore\Creator\CreatorEvidenceRetentionSchema;
use AdultCore\Creator\CreatorGalleryPresentation;
use AdultCore\Creator\CreatorGalleryPresentationSchema;
use AdultCore\Moderation\ModerationRepository;
use AdultCore\Moderation\ModerationSchema;
use AdultCore\Moderation\MediaScanRegistry;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Media\PrivateMedia;
use AdultCore\Membership\TierCatalog;
use AdultCore\UI\Layout;
use PDO;
use RuntimeException;
use Throwable;

/** Moderation plus owner/admin-only scan-bound first publication. */
final class ModerationController
{
    private string $currentRole='admin';

    public function __construct(private readonly string $root) {}

    /**
     * Binary preview is strictly for the authenticated moderation team.
     * Public/member media paths cannot use this endpoint or bypass review.
     *
     * @param array{id:int,email:string,role:string} $admin
     */
    public function previewImage(string $path, string $method, array $admin): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        if (!RolePolicy::allows($admin['role'], 'content.moderate')) {
            http_response_code(403); return;
        }
        if ($method !== 'GET') {
            header('Allow: GET'); http_response_code(405); return;
        }
        if (preg_match('#^/admin/moderation/image/([1-9][0-9]{0,17})$#D',$path,$match)!==1) {
            http_response_code(404); return;
        }
        try {
            $pdo=Connection::open($this->root);
            $q=$pdo->prepare("SELECT m.private_storage_key,m.mime_type
                FROM ac_media m JOIN ac_content c ON c.id=m.content_id
                WHERE m.id=? AND m.review_status='pending'
                    AND ((c.status='draft' AND c.visibility='private')
                        OR (c.status='quarantined' AND c.visibility IN ('members','paid')))
                    AND c.review_status='pending' LIMIT 1");
            $q->execute([(int)$match[1]]);
            $asset=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($asset) || !is_string($asset['mime_type']??null)
                || !PrivateMedia::validMime($asset['mime_type'])) {
                http_response_code(404); return;
            }
            $file=(new PrivateMedia($this->root))->locate((string)$asset['private_storage_key']);
            if ($file===null || !PrivateMedia::safeToServe($file['path'], (string)$asset['mime_type'], $file['bytes'])) {
                http_response_code(404); return;
            }
            header('Content-Type: '.$asset['mime_type']);
            header('Content-Length: '.$file['bytes']);
            header('Content-Disposition: inline; filename="private-review-image"');
            readfile($file['path']);
        } catch (Throwable) {
            http_response_code(503);
        }
    }

    /**
     * GET-only moderator detail for unpublished PRIVATE draft content.
     * Rejected and quarantined drafts may be inspected but never previewed
     * through an image URL unless every existing preview guard still passes.
     *
     * @param array{id:int,email:string,role:string} $admin
     */
    public function draftPage(string $path,string $method,array $admin): void
    {
        $this->currentRole=$admin['role'];
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!RolePolicy::allows($admin['role'],'content.moderate')) {
            $this->render(403,'Access denied','<p>Moderation permission required.</p>');
            return;
        }
        if ($method!=='GET') {
            header('Allow: GET');
            $this->render(405,'Method not allowed','<p>Draft review is read-only.</p>');
            return;
        }
        if (preg_match('#^/admin/moderation/draft/([1-9][0-9]{0,17})$#D',$path,$match)!==1) {
            $this->render(404,'Not found','<p>Private draft unavailable.</p>');
            return;
        }
        try {
            $pdo=Connection::open($this->root);
            $record=(new ModerationRepository($pdo))
                ->privateDraftDetail((int)$match[1]);
            if ($record===null) {
                $this->render(404,'Not found','<p>Private draft unavailable.</p>');
                return;
            }
            $content=$record['content'];
            $id=(int)$content['id'];
            $state=(string)$content['status'];
            $review=(string)$content['review_status'];
            $allowPreview=$state==='draft' && $review==='pending';
            $html='<p class="intro">This review screen is private to authorized moderators. '
                .'It cannot approve, publish, restore or delete any content.</p>'
                .'<section class="panel"><h2>'.self::e((string)$content['title']).'</h2>'
                .'<p><strong>Draft #'.$id.'</strong> · '
                .self::e($state).' / '.self::e($review)
                .' · Private only</p>'
                .'<p>Expected performers: '.(int)$content['expected_performers']
                .' · Future tier ID: '.($content['tier_id']===null?'Not assigned':(int)$content['tier_id'])
                .'</p></section><section class="panel"><h2>Private image review</h2>'
                .'<p>Pending image previews are non-cacheable and require separate authorization. '
                .'A rejected image or quarantined draft cannot be previewed.</p><ul>';
            foreach ($record['images'] as $media) {
                $mediaId=(int)$media['id'];
                $stateLabel=self::e((string)$media['review_status']);
                $scanFresh=MediaScanRegistry::receiptFresh([
                    'decision'=>$media['scan_decision']??null,
                    'definitions_at'=>$media['scan_definitions_at']??null,
                    'occurred_at'=>$media['scan_occurred_at']??null,
                ]);
                $html.='<li>Image #'.$mediaId.' · '.self::e((string)$media['mime_type'])
                    .' · '.$stateLabel.' · Scan: '
                    .self::e($media['scan_decision']===null?'none':(string)$media['scan_decision'])
                    .($media['scan_decision']==='clean' && !$scanFresh?' (expired)':'');
                if ($allowPreview && $media['review_status']==='pending') {
                    $html.=' · <a href="/admin/moderation/image/'.$mediaId
                        .'" target="_blank" rel="noopener noreferrer">Inspect privately</a>';
                }
                $html.='</li>';
            }
            $html.='</ul></section><section class="panel"><h2>Performer evidence status</h2>'
                .'<p>These are review-state indicators only, never proof of independent consent.</p><ul>';
            foreach ($record['performers'] as $performer) {
                $scopeCurrent=PerformerConsentScope::performerCovered(
                    $pdo,(int)$performer['id'],(int)$record['content']['id']);
                $html.='<li>Record #'.(int)$performer['id'].' · '
                    .self::e((string)$performer['review_status'])
                    .' · Identity: '.($performer['verified_at']===null?'Pending':'Assertion recorded')
                    .' · Consent: '.($performer['consent_at']===null?'Pending':'Assertion recorded')
                    .' · Media scope: '.($scopeCurrent?'Current':'Missing or stale')
                    .'</li>';
            }
            $html.='</ul></section><section class="panel"><h2>Private decision history</h2>'
                .'<ul>';
            foreach ($record['history'] as $action) {
                $html.='<li>'.self::e((string)$action['action'])
                    .' · '.self::e((string)$action['created_at'])
                    .' · '.self::e((string)$action['note']).'</li>';
            }
            $html.='</ul></section><p><a href="/admin/moderation">Back to moderation queue</a></p>';
            $this->render(200,'Private draft review',$html);
        } catch (Throwable) {
            $this->render(503,'Review unavailable','<p>Private draft review could not be loaded.</p>');
        }
    }

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method, array $admin): void
    {
        // Private content titles, reports and performer status cannot be
        // stored by browser caches or shared proxies, even on an error path.
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $this->currentRole=$admin['role'];
        if (!RolePolicy::allows($admin['role'], 'content.moderate')) {
            $this->render(403,'Access denied','<p>Moderation permission required.</p>'); return;
        }
        if (!in_array($method,['GET','POST'],true)) {
            header('Allow: GET, POST'); $this->render(405,'Method not allowed','<p>Unsupported method.</p>'); return;
        }
        if ($method==='POST' && !AdminSession::csrfValid($_POST['csrf']??null)) {
            $this->render(403,'Invalid token','<p>Reload the page to continue.</p>'); return;
        }
        try {
            $pdo=Connection::open($this->root);
            $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $q->execute([ModerationSchema::VERSION]);
            if ((int)$q->fetchColumn()!==1) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply additive database migrations</a> before using moderation.</p>');return;
            }
            if (!MediaScanSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply signed media scan and controlled publication migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorVideoSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply private creator video intake migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorVideoJobSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply private creator video worker-claim migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorVideoProcessingSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply private creator video processing-result migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorVideoReviewSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply signed creator video scan and owner-review migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorVideoRegistrationSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply pending creator video registration migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorEvidenceRetentionSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply creator evidence-retention migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorGalleryPresentationSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply creator gallery-presentation migrations</a> before using moderation.</p>');return;
            }
            if (!CreatorTakedownAppealSchema::installed($pdo)) {
                $this->render(503,'Schema update required','<p><a href="/admin/setup">Apply creator takedown notice and appeal migrations</a> before using moderation.</p>');return;
            }
            $repo=new ModerationRepository($pdo);
            $videos=new CreatorVideoIntake($pdo);
            $videoJobs=new CreatorVideoJobQueue($pdo);
            $videoReview=new CreatorVideoReview($this->root,$pdo);
            $videoModeration=new CreatorVideoModeration($this->root,$pdo);
            $retention=new CreatorEvidenceRetention($pdo);
            $presentations=new CreatorGalleryPresentation($pdo);
            $takedowns=CreatorTakedownSchema::installed($pdo)
                ? new CreatorTakedownCases($pdo):null;
            $appeals=new CreatorTakedownAppeals($pdo);
            if ($method==='POST') {
                $action=$_POST['action']??null;
                if (!is_string($action)) throw new RuntimeException('Unknown moderation action.');
                if ($action==='resolve_creator_takedown') {
                    if ($takedowns===null) {
                        throw new RuntimeException('Creator takedown schema update required.');
                    }
                    $takedowns->resolve(
                        self::positiveId($_POST['case_id']??null),$admin['id'],
                        self::safeString($_POST['decision']??null),
                        self::safeString($_POST['note']??null),
                        self::safeString($_POST['notice']??null)
                    );
                } elseif ($action==='resolve_creator_takedown_appeal') {
                    $appeals->resolve(
                        self::positiveId($_POST['appeal_id']??null),$admin['id'],
                        self::safeString($_POST['decision']??null),
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='place_creator_evidence_hold') {
                    $retention->place(
                        self::positiveId($_POST['content_id']??null),$admin['id'],
                        self::safeString($_POST['reason']??null)
                    );
                } elseif ($action==='release_creator_evidence_hold') {
                    $retention->release(
                        self::positiveId($_POST['hold_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='save_creator_gallery_presentation') {
                    $presentations->save(
                        self::positiveId($_POST['content_id']??null),$admin['id'],
                        self::galleryItems($_POST['position']??null,$_POST['description']??null),
                        self::positiveId($_POST['cover_media_id']??null),
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='review_creator_video') {
                    $videos->review(
                        self::positiveId($_POST['video_id']??null),$admin['id'],
                        self::safeString($_POST['decision']??null),
                        self::safeString($_POST['note']??null),
                        new \AdultCore\Creator\PrivateVideoIntakeStorage($this->root)
                    );
                } elseif ($action==='queue_creator_video') {
                    $videoJobs->queue(
                        self::positiveId($_POST['video_id']??null),$admin['id'],
                        new \AdultCore\Creator\PrivateVideoIntakeStorage($this->root)
                    );
                } elseif ($action==='review_creator_video_result') {
                    $videoReview->review(
                        self::positiveId($_POST['job_id']??null),$admin['id'],
                        self::safeString($_POST['decision']??null),
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='review_registered_creator_video') {
                    $videoModeration->review(
                        self::positiveId($_POST['media_id']??null),$admin['id'],
                        self::safeString($_POST['decision']??null),
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='approve_quarantined_creator_video') {
                    $videoModeration->approveQuarantined(
                        self::positiveId($_POST['media_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='new_draft') {
                    if (!is_string($_POST['title']??null)) throw new RuntimeException('Title is required.');
                    $repo->createDraft($_POST['title'], $admin['id']);
                } elseif ($action==='rename_draft') {
                    $repo->renameDraft(
                        self::positiveId($_POST['content_id']??null), $admin['id'],
                        self::safeString($_POST['expected_title']??null),
                        self::safeString($_POST['title']??null)
                    );
                } elseif ($action==='assign_draft_tier') {
                    $repo->assignDraftTier(
                        self::positiveId($_POST['content_id']??null),$admin['id'],
                        self::optionalId($_POST['expected_tier_id']??null),
                        self::optionalId($_POST['tier_id']??null)
                    );
                } elseif ($action==='reject_draft_image') {
                    $repo->rejectDraftImage(
                        self::positiveId($_POST['media_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='approve_draft_image') {
                    $repo->approveDraftImage(
                        self::positiveId($_POST['media_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null),new PrivateMedia($this->root)
                    );
                } elseif ($action==='approve_quarantined_image') {
                    $repo->approveQuarantinedImage(
                        self::positiveId($_POST['media_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null),new PrivateMedia($this->root)
                    );
                } elseif ($action==='approve_performer') {
                    $repo->approvePerformerRecord(
                        self::positiveId($_POST['performer_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='approve_quarantined_performer') {
                    $repo->approveQuarantinedPerformerRecord(
                        self::positiveId($_POST['performer_id']??null),$admin['id'],
                        self::safeString($_POST['note']??null)
                    );
                } elseif ($action==='publish_draft') {
                    $repo->publishDraft(
                        self::positiveId($_POST['content_id']??null),$admin['id'],
                        self::safeString($_POST['expected_title']??null),
                        self::safeString($_POST['visibility']??null),
                        self::safeString($_POST['note']??null),new PrivateMedia($this->root),
                        static fn(int $mediaId):bool=>$videoModeration->publicationEligible($mediaId)
                    );
                } elseif ($action==='restore_quarantined_content') {
                    $repo->restoreQuarantinedContent(
                        self::positiveId($_POST['content_id']??null),$admin['id'],
                        self::safeString($_POST['expected_title']??null),
                        self::safeString($_POST['expected_visibility']??null),
                        self::safeString($_POST['note']??null),new PrivateMedia($this->root),
                        static fn(int $mediaId):bool=>$videoModeration->restorationEligible($mediaId)
                    );
                } elseif ($action==='declare_performers') {
                    $repo->declarePerformers(self::positiveId($_POST['content_id']??null),$admin['id'],self::positiveId($_POST['performer_count']??null));
                } elseif ($action==='upload_draft_image') {
                    $upload=$_FILES['draft_image']??null;
                    if (!is_array($upload) || ($upload['error']??null)!==UPLOAD_ERR_OK
                        || !is_string($upload['tmp_name']??null)
                        || !is_uploaded_file($upload['tmp_name'])) {
                        throw new RuntimeException('Choose an uploaded JPEG, PNG or WebP image.');
                    }
                    $repo->attachPrivateImage(
                        self::positiveId($_POST['content_id']??null),
                        $admin['id'], $upload['tmp_name'], true, new PrivateMedia($this->root)
                    );
                } elseif (in_array($action,['quarantine','reject'],true)) {
                    $repo->moderateContent(self::positiveId($_POST['content_id']??null),$admin['id'],$action,self::safeString($_POST['note']??null));
                } elseif (in_array($action,['resolved','dismissed'],true)) {
                    $repo->resolveReport(self::positiveId($_POST['report_id']??null),$admin['id'],$action,self::safeString($_POST['note']??null));
                } else {
                    throw new RuntimeException('Unknown moderation action.');
                }
                header('Location: /admin/moderation?result=saved',true,303); return;
            }
            $this->render(200,'Content moderation',$this->dashboard($repo,$pdo,$takedowns,$appeals,$videos,$videoJobs,$videoReview,$videoModeration,$retention,$presentations));
        } catch (RuntimeException $e) {
            $allowed=['Unknown moderation action.','Invalid record ID.','Invalid review details.','Unsupported review action.','Content not found.','Report not open.','Unsupported report resolution.','Administrator privileges required.','Title is required.','Use a title between 1 and 190 bytes.','Enter a review explanation between 10 and 500 bytes.',
                'Choose an uploaded JPEG, PNG or WebP image.','Invalid private draft image upload.',
                'Only private, unreviewed drafts accept images.','Private draft image limit reached.',
                'Invalid or oversized image upload.','Image type not allowed.','Image type or dimensions not allowed.',
                'Secure image normalization is unavailable on this host.',
                'Image dimensions exceed the safe normalization limit.',
                'Image could not be decoded for safe normalization.',
                'Normalized private image failed verification.',
                'Private storage unavailable.','Only private, unreviewed drafts can be edited.',
                'Draft changed; reload the moderation queue before editing.','Draft title is unchanged.',
                'Pending private draft image not found.','Invalid draft tier assignment.',
                'Only private, unreviewed drafts can receive a tier.',
                'Rejected content cannot return to quarantine.',
                'Draft tier changed; reload the moderation queue.',
                'Draft tier assignment is unchanged.','Choose an existing membership tier.',
                'Invalid moderation queue cursor.','Invalid private report queue cursor.',
                'Invalid performer summary cursor.','Invalid pending image queue cursor.',
                'Invalid audit history cursor.'];
            $allowed=array_merge($allowed,[
                'A current signed clean scan for the exact private image is required.',
                'An open creator takedown blocks approval.',
                'Invalid performer record.','Pending performer record not found.',
                'Complete pending performer evidence is required.',
                'Performer consent does not cover the current media set.',
                'Owner or administrator publication permission required.',
                'Invalid controlled publication request.',
                'Private draft changed or is not eligible for first publication.',
                'Publication visibility does not match the draft tier.',
                'An active paid tier is required for publication.',
                'Open safety reports block publication.',
                'An open creator takedown blocks publication.',
                'Creator content ownership is unavailable.',
                'Creator content must be submitted before gallery presentation.',
                'Creator content must be submitted for moderation before publication.',
                'A controlled gallery requires 1–40 reviewed images.',
                'Every gallery image requires current scan and human approval.',
                'Every gallery video requires current scan, binding and human approval.',
                'A complete declared performer roster is required.',
                'Every declared performer requires verified, consented human approval.',
                'Every declared performer consent must cover the current media set.',
                'Pending quarantined image not found.',
                'Pending quarantined performer record not found.',
                'Complete pending quarantined performer evidence is required.',
                'Invalid controlled restoration request.',
                'Quarantined publication changed or is not eligible for restoration.',
                'Creator content must be submitted for moderation before restoration.',
                'Restoration visibility does not match the content tier.',
                'An active paid tier is required for restoration.',
                'Open safety reports block restoration.',
                'Every quarantined image requires current scan and renewed human approval.',
                'Every declared performer requires renewed verified, consented human approval.',
                'Every renewed performer consent must cover the current media set.',
                'An active or retained creator takedown blocks restoration.',
                'Invalid restoration image queue cursor.',
                'Invalid private video review.',
                'Enter a video review explanation between 10 and 500 bytes.',
                'Video processing authorization permission required.',
                'Pending private creator video not found.',
                'Submit the creator plan before authorizing video processing.',
                'Exact private video input is unavailable for processing authorization.',
                'Invalid private video queue cursor.',
                'Invalid creator video queue request.',
                'Video processing queue permission required.',
                'Authorized private creator video is not queueable.',
                'Exact authorized creator video input is unavailable.',
                'Creator video input already has an open job.',
                'Creator video retry limit reached.',
                'Creator video job snapshot does not match the authorized input.',
                'Invalid creator video owner review.',
                'Creator video owner review permission required.',
                'Creator video review result not found.',
                'Creator video result is not awaiting owner review.',
                'A current signed scan for the exact video manifest is required.',
                'A current signed clean scan for the exact video manifest is required.',
                'Creator video manifest identity changed.',
                'Creator video manifest is invalid.',
                'Creator video manifest authentication failed.',
                'Creator video manifest database authentication changed.',
                'Creator video authorization or exact output manifest changed.',
                'Creator video result changed during owner review.',
                'Creator video job changed during owner review.',
                'Invalid creator video media review.',
                'Authenticated pending creator video binding required.',
                'Creator video media review permission required.',
                'Registered pending creator video media is unavailable.',
                'An open creator takedown blocks video media review.',
                'Open safety reports block video media review.',
                'Current clean exact-manifest video evidence required.',
                'Creator video media changed during review.',
                'Creator video binding changed during media approval.',
            ]);
            $allowed=array_merge($allowed,[
                'Creator takedown schema update required.',
                'Invalid creator takedown resolution.',
                'Explain the takedown resolution in 10–500 bytes.',
                'Open creator takedown case not found.',
                'Rejected creator content cannot return to quarantine.',
                'Creator takedown moderation permission required.',
                'Invalid creator takedown queue cursor.',
                'Invalid resolved creator takedown queue cursor.',
                'Invalid creator takedown appeal resolution.',
                'Explain the appeal resolution in 10–1000 bytes.',
                'Open creator takedown appeal not found.',
                'Resolved creator takedown case not found.',
                'Only retained quarantined content can enter renewed review.',
                'Owner or administrator appeal review permission required.',
                'Creator takedown appeal moderation permission required.',
                'Invalid creator takedown appeal queue cursor.',
                'Explain the creator-visible notice in 10–1000 bytes.',
                'Invalid creator evidence hold.',
                'Invalid creator evidence hold release.',
                'Explain the evidence hold in 10–500 bytes.',
                'Explain the hold release in 10–500 bytes.',
                'Creator content not found.',
                'Creator evidence is already on hold.',
                'Active creator evidence hold not found.',
                'Owner or administrator retention permission required.',
                'Invalid creator gallery presentation.',
                'Invalid creator gallery presentation item.',
                'Explain the gallery presentation change in 10–500 bytes.',
                'A creator gallery presentation requires 1–40 media items.',
                'Every gallery item requires a 3–240 byte accessible description.',
                'Gallery positions must be unique and contiguous.',
                'Choose exactly one cover from the complete gallery.',
                'Owner or administrator gallery presentation permission required.',
                'Creator content ownership is unavailable.',
                'An active or retained creator takedown blocks gallery presentation.',
                'Only a private draft or quarantined publication can change gallery presentation.',
                'Gallery presentation must include every retained media record exactly once.',
                'Creator gallery presentation is incomplete or stale.',
            ]);
            $message=in_array($e->getMessage(),$allowed,true)?$e->getMessage():'Could not complete the review action.';
            $this->render(422,'Moderation error','<p>'.self::e($message).'</p><p><a href="/admin/moderation">Return to moderation</a>.</p>');
        } catch (Throwable) {
            $this->render(503,'Moderation unavailable','<p>Database unavailable. No review action was confirmed.</p>');
        }
    }

    private static function positiveId(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) throw new RuntimeException('Invalid record ID.');
        $v=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($v===false) throw new RuntimeException('Invalid record ID.');
        return $v;
    }

    /** Empty fields deliberately mean "no required tier" for private drafts. */
    private static function optionalId(mixed $value): ?int
    {
        if ($value===null || $value==='') return null;
        return self::positiveId($value);
    }

    private static function safeString(mixed $value): string
    {
        if (!is_string($value)) throw new RuntimeException('Invalid review details.');
        return $value;
    }

    /** @return list<array{media_id:int,position:int,description:string}> */
    private static function galleryItems(mixed $positions,mixed $descriptions):array
    {
        if(!is_array($positions)||!is_array($descriptions)||$positions===[]
            ||array_keys($positions)!==array_keys($descriptions))
            throw new RuntimeException('Invalid creator gallery presentation item.');
        $items=[];
        foreach($positions as $rawMediaId=>$rawPosition){
            $mediaId=filter_var($rawMediaId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $position=filter_var($rawPosition,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>40]]);
            $description=$descriptions[$rawMediaId]??null;
            if(!is_int($mediaId)||!is_int($position)||!is_string($description))
                throw new RuntimeException('Invalid creator gallery presentation item.');
            $items[]=['media_id'=>$mediaId,'position'=>$position,'description'=>$description];
        }
        return $items;
    }

    private function dashboard(
        ModerationRepository $repo,
        PDO $pdo,
        ?CreatorTakedownCases $takedowns,
        CreatorTakedownAppeals $appeals,
        CreatorVideoIntake $videos,
        CreatorVideoJobQueue $videoJobs,
        CreatorVideoReview $videoReview,
        CreatorVideoModeration $videoModeration,
        CreatorEvidenceRetention $retention,
        CreatorGalleryPresentation $presentations,
    ): string
    {
        $tiers=(new TierCatalog($pdo))->all();
        $csrf=self::e(AdminSession::csrf(), (new \AdultCore\Licensing\LicenseManager($this->root))->config()['edition'] ?? 'unknown');
        $rawCursor=$_GET['before_content']??null;
        $before=$rawCursor===null?null:(is_string($rawCursor)
            ? filter_var($rawCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
        if ($before===false) {
            throw new RuntimeException('Invalid moderation queue cursor.');
        }
        $contentPage=$repo->contentQueuePage($before);
        $queue=$contentPage['items'];
        $draftOptions='<option value="">Choose an unpublished draft</option>';
        $rosterOptions='<option value="">Choose a draft without a roster</option>';
        foreach ($queue as $draft) {
            if ($draft['status']!=='draft' || $draft['visibility']!=='private'
                || $draft['review_status']!=='pending') continue;
            $option='<option value="'.(int)$draft['id'].'">'
                .'#'.(int)$draft['id'].' — '.self::e((string)$draft['title']).'</option>';
            $draftOptions.=$option;
            if ((int)$draft['expected_performers']===0) $rosterOptions.=$option;
        }
        $html='<p class="intro">Private content can reach first publication only after exact-byte signed clean scans, independent performer assertions, a complete retained gallery presentation, separate owner/admin human approvals, and a final transactional recheck. Scanner callbacks never approve or publish; quarantined publications use a separate re-review and restoration decision.</p>';
        if (($_GET['result']??'')==='saved') $html.='<p role="status">Moderation action recorded.</p>';
        $html.='<section class="panel"><h2>Creator evidence-retention holds</h2>'
            .'<p>An active hold is an explicit local instruction to retain all related evidence. Releasing a hold keeps its history and does not authorize erasure; external policy and jurisdictional review remain mandatory.</p>'
            .'<table class="page-table"><thead><tr><th>Content</th><th>Current hold</th><th>Owner/admin action</th></tr></thead><tbody>';
        foreach($retention->reviewPage() as $item){
            $html.='<tr><td>#'.(int)$item['content_id'].' — '.self::e((string)$item['title'])
                .'<br>'.self::e((string)$item['content_status']).' / '.self::e((string)$item['review_status']).'</td><td>';
            if($item['hold_id']!==null){
                $html.='Active #'.(int)$item['hold_id'].'<br>'.self::e((string)$item['reason'])
                    .'<br>'.self::e((string)$item['created_at']).' UTC</td><td>';
                if(RolePolicy::allows($this->currentRole,'content.publish')){
                    $html.='<form method="post" action="/admin/moderation" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                        .'<input type="hidden" name="action" value="release_creator_evidence_hold">'
                        .'<input type="hidden" name="hold_id" value="'.(int)$item['hold_id'].'">'
                        .'<label>Release reason<input name="note" minlength="10" maxlength="500" required></label>'
                        .'<button class="button-secondary">Release hold only</button></form>';
                }else{$html.='<span>Owner/admin permission required</span>';}
            }else{
                $html.='No active local hold</td><td>';
                if(RolePolicy::allows($this->currentRole,'content.publish')){
                    $html.='<form method="post" action="/admin/moderation" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                        .'<input type="hidden" name="action" value="place_creator_evidence_hold">'
                        .'<input type="hidden" name="content_id" value="'.(int)$item['content_id'].'">'
                        .'<label>Hold reason<input name="reason" minlength="10" maxlength="500" required></label>'
                        .'<button class="button-secondary">Place evidence hold</button></form>';
                }else{$html.='<span>Owner/admin permission required</span>';}
            }
            $html.='</td></tr>';
        }
        $html.='</tbody></table></section>';
        $html.='<section class="panel"><h2>Creator gallery presentation</h2>'
            .'<p>Every retained media record must receive one unique position, an accessible description and exactly one cover selection. Saving appends a revision; it never approves media or publishes/restores content. Publication and member delivery fail closed if the latest revision no longer matches the exact gallery.</p>';
        foreach($presentations->reviewPage() as $gallery){
            $contentId=(int)$gallery['content_id'];$media=$gallery['media'];
            $html.='<section class="subpanel"><h3>#'.$contentId.' — '.self::e((string)$gallery['title']).'</h3>'
                .'<p>'.self::e((string)$gallery['status']).' / '.self::e((string)$gallery['review_status'])
                .' · Latest presentation revision: '.($gallery['revision_number']===null?'none':(int)$gallery['revision_number']).'</p>';
            if(!is_array($media)||$media===[]){
                $html.='<p>No retained media records are available for presentation.</p></section>';continue;
            }
            if(!RolePolicy::allows($this->currentRole,'content.publish')){
                $html.='<p>Owner/admin permission required to save presentation metadata.</p></section>';continue;
            }
            $latest=[];
            foreach($gallery['latest_items'] as $item)$latest[(int)$item['media_id']]=$item;
            $html.='<form method="post" action="/admin/moderation" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="save_creator_gallery_presentation">'
                .'<input type="hidden" name="content_id" value="'.$contentId.'"><ol>';
            foreach($media as $index=>$asset){
                $mediaId=(int)$asset['id'];$saved=$latest[$mediaId]??null;
                $position=is_array($saved)?(int)$saved['display_position']:$index+1;
                $description=is_array($saved)?(string)$saved['description']:'';
                $cover=is_array($saved)?(int)$saved['cover_token']===1:($gallery['revision_number']===null&&$index===0);
                $html.='<li><strong>Media #'.$mediaId.'</strong> · '.self::e((string)$asset['mime_type'])
                    .' · '.self::e((string)$asset['review_status'])
                    .'<label>Position<input type="number" name="position['.$mediaId.']" min="1" max="'.count($media).'" value="'.$position.'" required></label>'
                    .'<label>Accessible description<input name="description['.$mediaId.']" minlength="3" maxlength="240" value="'.self::e($description).'" required></label>'
                    .'<label><input type="radio" name="cover_media_id" value="'.$mediaId.'"'.($cover?' checked':'').' required> Use as cover</label></li>';
            }
            $html.='</ol><label>Revision reason<input name="note" minlength="10" maxlength="500" required></label>'
                .'<button class="button-secondary">Append complete presentation revision</button></form></section>';
        }
        $html.='</section>';
        $rawVideoCursor=$_GET['video_before']??null;
        $videoBefore=$rawVideoCursor===null?null:(is_string($rawVideoCursor)
            ? filter_var($rawVideoCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
        if ($videoBefore===false) throw new RuntimeException('Invalid private video queue cursor.');
        $videoPage=$videos->pendingPage($videoBefore);
        $html.='<section class="panel"><h2>Pending private Pro video inputs</h2>'
            .'<p>Raw MP4s have no HTTP delivery route and are not media assets. Rejection retains evidence. '
            .'Owner/admin authorization only permits a later bounded processing worker after plan submission; '
            .'it never approves performers or publishes content.</p><table class="page-table"><thead><tr>'
            .'<th>Input</th><th>Plan/content</th><th>Exact input</th><th>Review</th></tr></thead><tbody>';
        foreach ($videoPage['items'] as $video) {
            $html.='<tr><td>#'.(int)$video['id'].'<br>'.self::e((string)$video['created_at']).' UTC</td>'
                .'<td>Plan #'.(int)$video['creator_draft_id'].' — '.self::e((string)$video['title'])
                .'<br>Content #'.(int)$video['content_id'].' · '.self::e((string)$video['plan_status']).'</td>'
                .'<td>'.number_format(((int)$video['input_bytes'])/1048576,1).' MiB<br>SHA-256 '
                .self::e(substr((string)$video['input_sha256'],0,16)).'…</td><td>'
                .'<form method="post" action="/admin/moderation" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="review_creator_video">'
                .'<input type="hidden" name="video_id" value="'.(int)$video['id'].'">'
                .'<label>Decision<select name="decision"><option value="rejected">Reject and retain</option>';
            if ($video['plan_status']==='submitted' && RolePolicy::allows($this->currentRole,'content.publish')) {
                $html.='<option value="authorized">Authorize later private processing</option>';
            }
            $html.='</select></label><label>Review reason<input name="note" minlength="10" maxlength="500" required></label>'
                .'<button class="button-secondary">Record video review</button></form></td></tr>';
        }
        $html.='</tbody></table>';
        if ($videoPage['next']!==null) {
            $html.='<p><a href="/admin/moderation?video_before='.(int)$videoPage['next'].'">Older pending videos</a></p>';
        }
        if ($videoBefore!==null) $html.='<p><a href="/admin/moderation">Back to newest pending videos</a></p>';
        if ($videoPage['items']===[]) $html.='<p>No private video inputs await review.</p>';
        $html.='</section>';
        $jobPage=$videoJobs->queueablePage();
        $html.='<section class="panel"><h2>Authorized private Pro video jobs</h2>'
            .'<p>Queueing rechecks the exact retained input and permits only a console worker claim. '
            .'It does not create a derived asset, approve media or publish content.</p>'
            .'<table class="page-table"><thead><tr><th>Input</th><th>Plan/content</th><th>Claim state</th><th>Queue</th></tr></thead><tbody>';
        foreach($jobPage['items'] as $video){
            $attempts=(int)($video['attempts']??0);$status=(string)($video['job_status']??'not queued');
            $attemptState=$video['attempt_status']===null?'':(' / '.(string)$video['attempt_status']);
            $html.='<tr><td>#'.(int)$video['id'].'<br>'.number_format(((int)$video['input_bytes'])/1048576,1).' MiB</td>'
                .'<td>Plan #'.(int)$video['creator_draft_id'].' — '.self::e((string)$video['title'])
                .'<br>Content #'.(int)$video['content_id'].'</td><td>'.self::e($status.$attemptState).' · '.$attempts.'/3 claims</td><td>';
            if(RolePolicy::allows($this->currentRole,'content.publish')
                &&in_array($status,['not queued','failed'],true)&&$attempts<3){
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="queue_creator_video">'
                    .'<input type="hidden" name="video_id" value="'.(int)$video['id'].'">'
                    .'<button class="button-secondary">Queue exact private input</button></form>';
            }else{$html.='<span>Owner action unavailable</span>';}
            $html.='</td></tr>';
        }
        $html.='</tbody></table>'.($jobPage['items']===[]?'<p>No authorized video input is queueable.</p>':'').'</section>';
        $resultPage=$videoReview->pendingPage();
        $html.='<section class="panel"><h2>Processed private Pro video review</h2>'
            .'<p>A contracted scanner must sign the exact retained output manifest before an owner/admin decision is available. '
            .'Neither scan nor review creates delivery media or publishes the gallery.</p>'
            .'<table class="page-table"><thead><tr><th>Job</th><th>Plan/content</th><th>Evidence state</th><th>Owner review</th></tr></thead><tbody>';
        foreach($resultPage['items'] as $result){
            $receiptState=[
                'decision'=>$result['scan_decision']??null,
                'definitions_at'=>$result['definitions_at']??null,
                'occurred_at'=>$result['occurred_at']??null,
            ];
            $fresh=CreatorVideoReview::receiptFresh($receiptState);
            $current=CreatorVideoReview::receiptCurrent($receiptState);
            $html.='<tr><td>#'.(int)$result['job_id'].' · attempt '.(int)$result['attempts'].'</td>'
                .'<td>Plan #'.(int)$result['creator_draft_id'].' — '.self::e((string)$result['title'])
                .'<br>Content #'.(int)$result['content_id'].'</td><td>'.self::e((string)$result['status'])
                .' · Scan '.self::e($result['scan_decision']===null?'none':(string)$result['scan_decision'])
                .($result['scan_decision']==='clean'&&!$fresh?' (expired)':'').'</td><td>';
            if($current&&$result['status']==='pending_review'&&RolePolicy::allows($this->currentRole,'content.publish')){
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="review_creator_video_result">'
                    .'<input type="hidden" name="job_id" value="'.(int)$result['job_id'].'">'
                    .'<label>Decision<select name="decision"><option value="rejected">Reject and retain</option>'
                    .($fresh?'<option value="approved">Approve terminal processing result</option>':'').'</select></label>'
                    .'<label>Separate owner review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<button class="button-secondary">Record terminal result</button></form>';
            }else{$html.='<span>Awaiting current exact-manifest scan</span>';}
            $html.='</td></tr>';
        }
        $html.='</tbody></table>'.($resultPage['items']===[]?'<p>No processed video result awaits evidence or review.</p>':'').'</section>';
        $registeredPage=$videoModeration->pendingPage();
        $html.='<section class="panel"><h2>Registered pending creator-video media</h2>'
            .'<p>Registration authenticated private delivery bytes but did not approve media. A separate owner/admin '
            .'approval requires the current clean exact-manifest evidence again. Approval still leaves the parent gallery private and unpublished.</p>'
            .'<table class="page-table"><thead><tr><th>Media</th><th>Plan/content</th><th>Evidence</th><th>Media review</th></tr></thead><tbody>';
        foreach($registeredPage['items'] as $result){
            $receipt=['decision'=>$result['scan_decision']??null,'definitions_at'=>$result['definitions_at']??null,
                'occurred_at'=>$result['occurred_at']??null];
            $fresh=CreatorVideoReview::receiptFresh($receipt);
            $html.='<tr><td>#'.(int)$result['media_id'].' · Job #'.(int)$result['job_id']
                .' attempt '.(int)$result['attempt_number'].'</td><td>Plan #'.(int)$result['creator_draft_id'].' — '
                .self::e((string)$result['title']).'<br>Content #'.(int)$result['content_id'].'</td><td>Scan '
                .self::e((string)$result['scan_decision']).($fresh?' · current':' · expired').'</td><td>'
                .'<form method="post" action="/admin/moderation" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="review_registered_creator_video">'
                .'<input type="hidden" name="media_id" value="'.(int)$result['media_id'].'">'
                .'<label>Decision<select name="decision"><option value="rejected">Reject and retain evidence</option>';
            if($fresh&&RolePolicy::allows($this->currentRole,'content.publish'))
                $html.='<option value="approved">Approve media only</option>';
            $html.='</select></label><label>Separate media-review reason<input name="note" minlength="10" maxlength="500" required></label>'
                .'<button class="button-secondary">Record video media review</button></form></td></tr>';
        }
        $html.='</tbody></table>'.($registeredPage['items']===[]?'<p>No registered video media awaits separate review.</p>':'').'</section>';
        $restorationVideos=$videoModeration->pendingRestorationPage();
        $html.='<section class="panel"><h2>Quarantined creator-video re-review</h2>'
            .'<p>A previous publication was quarantined and delivery remains closed. Renewed video approval reauthenticates '
            .'the exact registered HLS bundle and current clean evidence, but cannot restore the parent content. Final restoration is a later owner/admin decision.</p>'
            .'<table class="page-table"><thead><tr><th>Media</th><th>Plan/content</th><th>Evidence</th><th>Renewed review</th></tr></thead><tbody>';
        foreach($restorationVideos['items'] as $result){
            $receipt=['decision'=>$result['scan_decision']??null,'definitions_at'=>$result['definitions_at']??null,
                'occurred_at'=>$result['occurred_at']??null];
            $fresh=CreatorVideoReview::receiptFresh($receipt);
            $html.='<tr><td>#'.(int)$result['media_id'].' · Job #'.(int)$result['job_id']
                .' attempt '.(int)$result['attempt_number'].'</td><td>Plan #'.(int)$result['creator_draft_id'].' — '
                .self::e((string)$result['title']).'<br>Content #'.(int)$result['content_id'].' · '
                .self::e((string)$result['visibility']).'</td><td>Scan '
                .self::e((string)$result['scan_decision']).($fresh?' · current':' · expired').'</td><td>';
            if($fresh&&RolePolicy::allows($this->currentRole,'content.publish')){
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="approve_quarantined_creator_video">'
                    .'<input type="hidden" name="media_id" value="'.(int)$result['media_id'].'">'
                    .'<label>Renewed video-review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<button class="button-secondary">Approve video for later restoration</button></form>';
            }else{$html.='<span class="muted">Current clean evidence and owner/admin approval required</span>';}
            $html.='</td></tr>';
        }
        $html.='</tbody></table>'.($restorationVideos['items']===[]?'<p>No quarantined video media awaits renewed review.</p>':'').'</section>';
        if ($takedowns===null) {
            $html.='<section class="panel"><h2>Creator takedown cases</h2>'
                .'<p>Apply the additive creator takedown migration in Site setup before using this queue.</p></section>';
        } else {
            $rawTakedownCursor=$_GET['takedown_before']??null;
            $takedownBefore=$rawTakedownCursor===null?null:(is_string($rawTakedownCursor)
                ? filter_var($rawTakedownCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
            if ($takedownBefore===false) {
                throw new RuntimeException('Invalid creator takedown queue cursor.');
            }
            $takedownPage=$takedowns->openQueuePage($takedownBefore);
            $html.='<section class="panel"><h2>Open creator whole-content takedowns</h2>'
                .'<p>Creator ownership was rechecked when each request immediately quarantined its content. '
                .'Disposition may only retain quarantine or reject the content; it cannot restore, publish, or delete evidence.</p>'
                .'<table class="page-table"><thead><tr><th>Case</th><th>Plan/content</th>'
                .'<th>Private reason</th><th>Disposition</th></tr></thead><tbody>';
            foreach ($takedownPage['items'] as $case) {
                $caseId=(int)$case['id'];
                $html.='<tr><td>#'.$caseId.'<br>'.self::e((string)$case['created_at']).' UTC</td>'
                    .'<td>Plan #'.(int)$case['creator_draft_id'].' — '
                    .self::e((string)$case['title']).'<br>Content #'.(int)$case['content_id']
                    .' · '.self::e((string)$case['content_status']).' / '
                    .self::e((string)$case['review_status']).'</td>'
                    .'<td>'.nl2br(self::e((string)$case['reason'])).'</td><td>'
                    .'<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="resolve_creator_takedown">'
                    .'<input type="hidden" name="case_id" value="'.$caseId.'">'
                    .'<label>Restrictive outcome<select name="decision">'
                    .'<option value="retained">Retain quarantine</option>'
                    .'<option value="rejected">Reject content and media</option></select></label>'
                    .'<label>Disposition reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<label>Creator-visible notice (10–1000 bytes; do not include private evidence)'
                    .'<textarea name="notice" minlength="10" maxlength="1000" rows="3" required></textarea></label>'
                    .'<button class="button-secondary">Record restrictive disposition</button></form></td></tr>';
            }
            $html.='</tbody></table>';
            if ($takedownPage['next']!==null) {
                $html.='<p><a href="/admin/moderation?takedown_before='.(int)$takedownPage['next']
                    .'">Older open creator takedowns</a></p>';
            }
            if ($takedownBefore!==null) {
                $html.='<p><a href="/admin/moderation">Back to newest creator takedowns</a></p>';
            }
            if ($takedownPage['items']===[]) $html.='<p>No open creator takedown cases.</p>';
            $rawResolvedCursor=$_GET['takedown_resolved_before']??null;
            $resolvedBefore=$rawResolvedCursor===null?null:(is_string($rawResolvedCursor)
                ? filter_var($rawResolvedCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
            if ($resolvedBefore===false) {
                throw new RuntimeException('Invalid resolved creator takedown queue cursor.');
            }
            $resolvedPage=$takedowns->resolvedQueuePage($resolvedBefore);
            $html.='<h3>Resolved creator takedowns</h3>'
                .'<p class="muted">Retained private reasons and dispositions remain reviewable; '
                .'this history cannot restore, publish or delete evidence.</p>'
                .'<table class="page-table"><thead><tr><th>Case</th><th>Plan/content</th>'
                .'<th>Private reason</th><th>Disposition</th></tr></thead><tbody>';
            foreach ($resolvedPage['items'] as $case) {
                $html.='<tr><td>#'.(int)$case['id'].'<br>'
                    .self::e((string)$case['resolved_at']).' UTC</td>'
                    .'<td>Plan #'.(int)$case['creator_draft_id'].' — '
                    .self::e((string)$case['title']).'<br>Content #'.(int)$case['content_id']
                    .' · '.self::e((string)$case['content_status']).' / '
                    .self::e((string)$case['review_status']).'</td>'
                    .'<td>'.nl2br(self::e((string)$case['reason'])).'</td>'
                    .'<td>'.self::e((string)$case['status']).' by actor #'
                    .(int)$case['resolver_id'].'<br>'
                    .nl2br(self::e((string)$case['resolution_note'])).'</td></tr>';
            }
            $html.='</tbody></table>';
            if ($resolvedPage['next']!==null) {
                $html.='<p><a href="/admin/moderation?takedown_resolved_before='.(int)$resolvedPage['next']
                    .'">Older resolved creator takedowns</a></p>';
            }
            if ($resolvedBefore!==null) {
                $html.='<p><a href="/admin/moderation">Back to newest resolved creator takedowns</a></p>';
            }
            if ($resolvedPage['items']===[]) $html.='<p>No resolved creator takedown cases.</p>';
            $html.='</section>';
        }
        $rawAppealCursor=$_GET['appeal_before']??null;
        $appealBefore=$rawAppealCursor===null?null:(is_string($rawAppealCursor)
            ?filter_var($rawAppealCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false);
        if($appealBefore===false)throw new RuntimeException('Invalid creator takedown appeal queue cursor.');
        $appealPage=$appeals->openQueuePage($appealBefore);
        $html.='<section class="panel"><h2>Open creator takedown appeals</h2>'
            .'<p>Appeals retain the original notice, creator statement and response. Upholding changes nothing. '
            .'Only an owner/admin may grant a separate renewed review for retained quarantined content; that grant '
            .'does not approve media, restore delivery, erase evidence or certify a legal outcome.</p>'
            .'<table class="page-table"><thead><tr><th>Appeal</th><th>Notice and content</th>'
            .'<th>Creator statement</th><th>Response</th></tr></thead><tbody>';
        foreach($appealPage['items'] as $appeal){
            $canGrant=$appeal['outcome']==='retained'&&$appeal['content_status']==='quarantined'
                &&$appeal['review_status']==='pending'&&RolePolicy::allows($this->currentRole,'content.publish');
            $html.='<tr><td>#'.(int)$appeal['id'].'<br>'.self::e((string)$appeal['created_at']).' UTC</td>'
                .'<td>Case #'.(int)$appeal['case_id'].' · Notice #'.(int)$appeal['notice_id']
                .' · '.self::e((string)$appeal['outcome']).'<br>Content #'.(int)$appeal['content_id']
                .' · '.self::e((string)$appeal['content_status']).' / '.self::e((string)$appeal['review_status'])
                .'<br>'.nl2br(self::e((string)$appeal['summary'])).'</td><td>'
                .nl2br(self::e((string)$appeal['statement'])).'</td><td>'
                .'<form method="post" action="/admin/moderation" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="resolve_creator_takedown_appeal">'
                .'<input type="hidden" name="appeal_id" value="'.(int)$appeal['id'].'">'
                .'<label>Outcome<select name="decision"><option value="upheld">Uphold restrictive disposition</option>'
                .($canGrant?'<option value="review_granted">Grant separate renewed review</option>':'')
                .'</select></label><label>Creator-visible response (10–1000 bytes)'
                .'<textarea name="note" minlength="10" maxlength="1000" rows="3" required></textarea></label>'
                .'<button class="button-secondary">Record appeal response</button></form></td></tr>';
        }
        $html.='</tbody></table>';
        if($appealPage['next']!==null)$html.='<p><a href="/admin/moderation?appeal_before='.(int)$appealPage['next']
            .'">Older open appeals</a></p>';
        if($appealBefore!==null)$html.='<p><a href="/admin/moderation">Back to newest appeals</a></p>';
        if($appealPage['items']===[])$html.='<p>No creator takedown appeal awaits review.</p>';
        $rawAppealResolved=$_GET['appeal_resolved_before']??null;
        $appealResolvedBefore=$rawAppealResolved===null?null:(is_string($rawAppealResolved)
            ?filter_var($rawAppealResolved,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false);
        if($appealResolvedBefore===false)throw new RuntimeException('Invalid creator takedown appeal queue cursor.');
        $appealResolved=$appeals->resolvedQueuePage($appealResolvedBefore);
        $html.='<h3>Resolved creator takedown appeals</h3><table class="page-table">'
            .'<thead><tr><th>Appeal</th><th>Content</th><th>Outcome</th><th>Response</th></tr></thead><tbody>';
        foreach($appealResolved['items'] as $appeal){
            $html.='<tr><td>#'.(int)$appeal['id'].'<br>'.self::e((string)$appeal['resolved_at']).' UTC</td>'
                .'<td>Case #'.(int)$appeal['case_id'].' · Content #'.(int)$appeal['content_id'].'<br>'
                .self::e((string)$appeal['title']).'</td><td>'.self::e((string)$appeal['status'])
                .' by actor #'.(int)$appeal['resolver_id'].'</td><td>'
                .nl2br(self::e((string)$appeal['resolution_note'])).'</td></tr>';
        }
        $html.='</tbody></table>';
        if($appealResolved['next']!==null)$html.='<p><a href="/admin/moderation?appeal_resolved_before='.(int)$appealResolved['next']
            .'">Older resolved appeals</a></p>';
        if($appealResolvedBefore!==null)$html.='<p><a href="/admin/moderation">Back to newest resolved appeals</a></p>';
        if($appealResolved['items']===[])$html.='<p>No creator takedown appeal has been resolved.</p>';
        $html.='</section>';
        $html.='<section class="panel"><h2>Create private content draft</h2><form method="post" action="/admin/moderation" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="new_draft">'
            .'<label for="content-title">Draft title</label><input id="content-title" name="title" maxlength="190" required>'
            .'<button class="install-button">Create unpublished draft</button></form></section>';
        $html.='<section class="panel"><h2>Stage a private draft image</h2>'
            .'<p>JPEG, PNG or WebP uploads (up to 8 MiB / 12 megapixels) are fully decoded and re-encoded '
            .'before private storage, removing embedded metadata and trailing payloads. Normalization is not antivirus '
            .'or performer verification and never approves or publishes a gallery.</p>';
        if (PrivateMedia::normalizationAvailable()) {
            $html.='<form method="post" action="/admin/moderation" enctype="multipart/form-data" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="upload_draft_image">'
                .'<label for="draft-image-content">Unpublished draft</label>'
                .'<select id="draft-image-content" name="content_id" required>'.$draftOptions.'</select>'
                .'<label>Private image<input type="file" name="draft_image" accept="image/jpeg,image/png,image/webp" required></label>'
                .'<button class="button-secondary" type="submit">Normalize and store privately for review</button></form>';
        } else {
            $html.='<p role="status">Private image intake is unavailable because this PHP runtime lacks full GD JPEG/PNG/WebP normalization support.</p>';
        }
        $html.='</section>';
        $html.='<section class="panel"><h2>Content queue</h2><p class="muted">Draft names can be edited only while unpublished and pending review. Concurrent edits are refused until the queue is reloaded.</p><table class="page-table"><thead><tr><th>ID</th><th>Title</th><th>Status</th><th>Performer evidence</th><th>Pending images</th><th>Open reports</th><th>Review action</th><th>Draft title</th><th>Future tier</th></tr></thead><tbody>';
        foreach ($queue as $item) {
            $id=(int)$item['id'];
            $html.='<tr><td>'.$id.'</td><td>'.self::e((string)$item['title']).'</td><td>'.self::e((string)$item['status']).' / '.self::e((string)$item['review_status']).'</td>'
                .'<td>'.self::e(self::evidenceSummary($item)).'</td><td>'
                .(int)($item['pending_images']??0).' pending / '
                .(int)($item['approved_images']??0).' approved</td><td>'.(int)$item['open_reports'].'</td><td>';
            if ($item['status']==='rejected') {
                $html.='<span class="muted">Rejected; cannot return to quarantine.</span>';
            } else {
                $html.='<form method="post" action="/admin/moderation">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="content_id" value="'.$id.'">'
                    .'<label>Decision<select name="action"><option value="quarantine">Quarantine</option><option value="reject">Reject</option></select></label>'
                    .'<label>Reason<input name="note" required minlength="10" maxlength="500" placeholder="Reason for review decision"></label>'
                    .'<button class="button-secondary">Record decision</button></form>';
            }
            if ($item['status']==='draft' && $item['visibility']==='private'
                && $item['review_status']==='pending'
                && RolePolicy::allows($this->currentRole,'content.publish')) {
                $publicationVisibility=$item['tier_id']===null?'members':'paid';
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="publish_draft">'
                    .'<input type="hidden" name="content_id" value="'.$id.'">'
                    .'<input type="hidden" name="expected_title" value="'.self::e((string)$item['title']).'">'
                    .'<input type="hidden" name="visibility" value="'.$publicationVisibility.'">'
                    .'<label>Publication review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<label><input type="checkbox" required> Confirm every current scan, performer approval, report and takedown state must pass again.</label>'
                    .'<button class="install-button">Publish to authorized '.$publicationVisibility.' library</button></form>';
            }
            if ($item['status']==='quarantined'
                && in_array($item['visibility'],['members','paid'],true)
                && $item['review_status']==='pending'
                && RolePolicy::allows($this->currentRole,'content.publish')) {
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="restore_quarantined_content">'
                    .'<input type="hidden" name="content_id" value="'.$id.'">'
                    .'<input type="hidden" name="expected_title" value="'.self::e((string)$item['title']).'">'
                    .'<input type="hidden" name="expected_visibility" value="'.self::e((string)$item['visibility']).'">'
                    .'<label>Restoration review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<label><input type="checkbox" required> Confirm scans, renewed human approvals, performer evidence, reports, creator submission, takedowns and tier state must all pass again.</label>'
                    .'<button class="install-button">Restore authorized '.self::e((string)$item['visibility']).' delivery</button></form>';
            }
            $html.='</td><td>';
            if ($item['status']==='draft' && $item['visibility']==='private'
                && $item['review_status']==='pending') {
                $html.='<form method="post" action="/admin/moderation">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="rename_draft">'
                    .'<input type="hidden" name="content_id" value="'.$id.'">'
                    .'<input type="hidden" name="expected_title" value="'.self::e((string)$item['title']).'">'
                    .'<label>Edit title<input name="title" value="'.self::e((string)$item['title']).'" maxlength="190" required></label>'
                    .'<button class="button-secondary">Save private title</button></form>';
            } else {
                $html.='<span class="muted">Not editable</span>';
            }
            $html.='<p><a href="/admin/moderation?audit_content='.$id.'">View audit history</a></p>';
            if ($item['visibility']==='private'
                && in_array($item['status'],['draft','quarantined','rejected'],true)) {
                $html.='<p><a href="/admin/moderation/draft/'.$id.'">Open private draft review</a></p>';
            }
            $html.='</td><td>';
            if ($item['status']==='draft' && $item['visibility']==='private'
                && $item['review_status']==='pending') {
                $priorTier=$item['tier_id']===null?'':(string)(int)$item['tier_id'];
                $html.='<form method="post" action="/admin/moderation">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="assign_draft_tier">'
                    .'<input type="hidden" name="content_id" value="'.$id.'">'
                    .'<input type="hidden" name="expected_tier_id" value="'.$priorTier.'">'
                    .'<label>Future required tier<select name="tier_id">'
                    .'<option value="">No tier assigned</option>';
                foreach ($tiers as $tier) {
                    $tid=(int)$tier['id'];
                    $html.='<option value="'.$tid.'"'.($priorTier===(string)$tid?' selected':'').'>'
                        .self::e($tier['name'])
                        .($tier['is_active']===1?'':' (staging only; disabled for access)').'</option>';
                }
                $html.='</select></label><button class="button-secondary">Save future tier</button></form>'
                    .'<small>Staging only — no access granted</small>';
            } else {
                $html.='<span class="muted">Unavailable</span>';
            }
            $html.='</td></tr>';
        }
        $html.='</tbody></table>';
        if ($contentPage['next']!==null) {
            $html.='<p><a href="/admin/moderation?before_content='
                .(int)$contentPage['next'].'">Older content records</a></p>';
        }
        if ($before!==null) {
            $html.='<p><a href="/admin/moderation">Back to newest content records</a></p>';
        }
        if ($queue===[]) $html.='<p>No content records on this page.</p>';
        $html.='</section>';
        $rawImageCursor=$_GET['image_before']??null;
        $imageBefore=$rawImageCursor===null?null:(is_string($rawImageCursor)
            ? filter_var($rawImageCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
        if ($imageBefore===false) throw new RuntimeException('Invalid pending image queue cursor.');
        $images=$repo->pendingDraftImagesPage($imageBefore);
        $html.='<section class="panel"><h2>Pending private draft images</h2>'
            .'<p>Previews require moderator sign-in. A contracted scanner callback is matched to the exact current bytes, then an owner/admin must review separately. Neither step publishes the gallery.</p><ul>';
        foreach ($images['items'] as $image) {
            $id=(int)$image['id'];
            $scanFresh=MediaScanRegistry::receiptFresh([
                'decision'=>$image['scan_decision']??null,
                'definitions_at'=>$image['scan_definitions_at']??null,
                'occurred_at'=>$image['scan_occurred_at']??null,
            ]);
            $html.='<li>Draft #'.(int)$image['content_id'].' — '
                .self::e((string)$image['title']).' ('.self::e((string)$image['mime_type']).') '
                .'<a href="/admin/moderation/image/'.$id.'" target="_blank" rel="noopener noreferrer">'
                .'Review pending image #'.$id.'</a> · Latest scan: '
                .self::e($image['scan_decision']===null?'none':(string)$image['scan_decision'])
                .($image['scan_decision']==='clean' && !$scanFresh?' (expired)':'')
                .'<form method="post" action="/admin/moderation" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                .'<input type="hidden" name="action" value="reject_draft_image">'
                .'<input type="hidden" name="media_id" value="'.$id.'">'
                .'<label>Rejection reason<input name="note" minlength="10" maxlength="500" required'
                .' placeholder="Reason image cannot be accepted"></label>'
                .'<button class="button-secondary">Reject this pending image</button></form>';
            if ($scanFresh && RolePolicy::allows($this->currentRole,'content.publish')) {
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="approve_draft_image">'
                    .'<input type="hidden" name="media_id" value="'.$id.'">'
                    .'<label>Human review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<button class="button-secondary">Approve currently scanned image</button></form>';
            }
            $html.='</li>';
        }
        $html.='</ul>';
        if ($images['next']!==null) {
            $html.='<p><a href="/admin/moderation?image_before='
                .(int)$images['next'].'">Older pending images</a></p>';
        }
        if ($imageBefore!==null) {
            $html.='<p><a href="/admin/moderation">Back to newest pending images</a></p>';
        }
        if ($images['items']===[]) $html.='<p>No pending private images on this page.</p>';
        $html.='</section>';
        $rawRestorationCursor=$_GET['restoration_image_before']??null;
        $restorationBefore=$rawRestorationCursor===null?null:(is_string($rawRestorationCursor)
            ? filter_var($rawRestorationCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
        if ($restorationBefore===false) throw new RuntimeException('Invalid restoration image queue cursor.');
        $restorationImages=$repo->pendingRestorationImagesPage($restorationBefore);
        $html.='<section class="panel"><h2>Quarantined publication image re-review</h2>'
            .'<p>These images belonged to previously published galleries whose delivery is now closed. A fresh exact-byte clean scan plus a new owner/admin approval is required; approval alone never restores delivery.</p><ul>';
        foreach ($restorationImages['items'] as $image) {
            $id=(int)$image['id'];
            $scanFresh=MediaScanRegistry::receiptFresh([
                'decision'=>$image['scan_decision']??null,
                'definitions_at'=>$image['scan_definitions_at']??null,
                'occurred_at'=>$image['scan_occurred_at']??null,
            ]);
            $html.='<li>Quarantined content #'.(int)$image['content_id'].' — '
                .self::e((string)$image['title']).' ('.self::e((string)$image['visibility']).') '
                .'<a href="/admin/moderation/image/'.$id.'" target="_blank" rel="noopener noreferrer">'
                .'Inspect image #'.$id.'</a> · Latest scan: '
                .self::e($image['scan_decision']===null?'none':(string)$image['scan_decision'])
                .($image['scan_decision']==='clean' && !$scanFresh?' (expired)':'');
            if ($scanFresh && RolePolicy::allows($this->currentRole,'content.publish')) {
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="approve_quarantined_image">'
                    .'<input type="hidden" name="media_id" value="'.$id.'">'
                    .'<label>Renewed human review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<button class="button-secondary">Approve quarantined exact image</button></form>';
            }
            $html.='</li>';
        }
        $html.='</ul>';
        if ($restorationImages['next']!==null) {
            $html.='<p><a href="/admin/moderation?restoration_image_before='
                .(int)$restorationImages['next'].'">Older quarantined images</a></p>';
        }
        if ($restorationBefore!==null) {
            $html.='<p><a href="/admin/moderation">Back to newest quarantined images</a></p>';
        }
        if ($restorationImages['items']===[]) $html.='<p>No quarantined images await renewed review.</p>';
        $html.='</section>';
        $html.='<section class="panel"><h2>Declare performer roster (draft only)</h2><p>Enter the number of people depicted in the draft. This does not verify anyone or permit publication. Each record receives a private numeric reference for the contracted verification provider.</p>'
            .'<form method="post" action="/admin/moderation" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="declare_performers">'
            .'<label for="roster-draft">Draft without a roster</label>'
            .'<select id="roster-draft" name="content_id" required>'.$rosterOptions.'</select>'
            .'<label>Number of performers<input name="performer_count" type="number" min="1" max="20" required></label>'
            .'<button class="button-secondary">Create pending records</button></form></section>';
        $rawPerformerCursor=$_GET['performer_before']??null;
        $performerBefore=$rawPerformerCursor===null?null:(is_string($rawPerformerCursor)
            ? filter_var($rawPerformerCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
        if ($performerBefore===false) throw new RuntimeException('Invalid performer summary cursor.');
        $performers=$repo->performerQueuePage($performerBefore);
        $html.='<section class="panel"><h2>Performer verification records</h2>'
            .'<p class="muted">Provider assertions cannot self-approve. Owner/admin review is available only after both age and consent assertions exist; no document upload or local consent override is provided.</p>'
            .'<table class="page-table"><thead><tr><th>Record ID</th><th>Content ID</th><th>Identity</th><th>Consent</th><th>Review</th><th>Human approval</th></tr></thead><tbody>';
        foreach ($performers['items'] as $record) {
            $performerId=(int)$record['id'];
            $scopeCurrent=PerformerConsentScope::performerCovered($pdo,$performerId,(int)$record['content_id']);
            $html.='<tr><td>'.$performerId.'</td><td>'.(int)$record['content_id'].'</td><td>'.($record['verified_at']===null?'Pending':'Assertion received').'</td><td>'.($record['consent_at']===null?'Pending':'Assertion received').' · '.($scopeCurrent?'Scope current':'Scope missing/stale').'</td><td>'.self::e((string)$record['review_status']).'</td><td>';
            if ($record['review_status']==='pending' && $record['verified_at']!==null
                && $record['consent_at']!==null
                && $scopeCurrent
                && RolePolicy::allows($this->currentRole,'content.publish')) {
                $performerAction=$record['content_status']==='quarantined'
                    && in_array($record['content_visibility'],['members','paid'],true)
                    && $record['content_review_status']==='pending'
                    ? 'approve_quarantined_performer'
                    : ($record['content_status']==='draft'
                        && $record['content_visibility']==='private'
                        && $record['content_review_status']==='pending'
                        ? 'approve_performer':null);
                if ($performerAction!==null) {
                $html.='<form method="post" action="/admin/moderation" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="'.$performerAction.'">'
                    .'<input type="hidden" name="performer_id" value="'.$performerId.'">'
                    .'<label>Evidence review reason<input name="note" minlength="10" maxlength="500" required></label>'
                    .'<button class="button-secondary">Approve evidence record</button></form>';
                } else {
                    $html.='<span class="muted">Not eligible</span>';
                }
            } else {
                $html.='<span class="muted">Not eligible</span>';
            }
            $html.='</td></tr>';
        }
        $html.='</tbody></table>';
        if ($performers['next']!==null) {
            $html.='<p><a href="/admin/moderation?performer_before='
                .(int)$performers['next'].'">Older performer records</a></p>';
        }
        if ($performerBefore!==null) {
            $html.='<p><a href="/admin/moderation">Back to newest performer records</a></p>';
        }
        if ($performers['items']===[]) $html.='<p>No performer summary records on this page.</p>';
        $html.='</section>';
        $rawReportCursor=$_GET['report_after']??null;
        if ($rawReportCursor!==null && !is_string($rawReportCursor)) {
            throw new RuntimeException('Invalid private report queue cursor.');
        }
        $reports=$repo->reportQueuePage($rawReportCursor);
        $html.='<section class="panel"><h2>Reports</h2>'
            .'<p class="muted">Open reports appear first, including on older pages. '
            .'Closing a report cannot publish or restore content.</p>'
            .'<table class="page-table"><thead><tr><th>Report</th><th>Content</th><th>Reason</th><th>Status</th><th>Disposition</th></tr></thead><tbody>';
        foreach ($reports['items'] as $item) {
            $id=(int)$item['id'];
            $html.='<tr><td>'.$id.'</td><td>'.(int)$item['content_id'].' — '.self::e((string)$item['title']).'</td><td>'.self::e((string)$item['reason']).'</td><td>'.self::e((string)$item['status']).'</td><td>';
            if ($item['status']==='open') {
                $html.='<form method="post" action="/admin/moderation"><input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="report_id" value="'.$id.'"><label>Decision<select name="action"><option value="resolved">Resolved</option><option value="dismissed">Dismissed</option></select></label>'
                    .'<label>Reason<input name="note" required minlength="10" maxlength="500"></label><button class="button-secondary">Close report</button></form>';
            } else { $html.='Closed'; }
            $html.='</td></tr>';
        }
        $html.='</tbody></table>';
        if ($reports['next']!==null) {
            $html.='<p><a href="/admin/moderation?report_after='
                .rawurlencode($reports['next']).'">Older reports</a></p>';
        }
        if ($rawReportCursor!==null) {
            $html.='<p><a href="/admin/moderation">Back to newest reports</a></p>';
        }
        if ($reports['items']===[]) $html.='<p>No reports on this page.</p>';
        $html.='</section>';
        $auditId=filter_var($_GET['audit_content']??null,FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]);
        if ($auditId!==false && $auditId!==null) {
            $rawAuditCursor=$_GET['audit_before']??null;
            $auditBefore=$rawAuditCursor===null?null:(is_string($rawAuditCursor)
                ? filter_var($rawAuditCursor,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false);
            if ($auditBefore===false) {
                throw new RuntimeException('Invalid audit history cursor.');
            }
            $audit=$repo->auditTrailPage((int)$auditId,$auditBefore);
            $html.='<section class="panel"><h2>Private moderation history for content #'.(int)$auditId.'</h2>'
                .'<p class="muted">Up to 50 recorded actions per page; older actions remain preserved. '
                .'This private timeline cannot approve or publish content.</p>'
                .'<table class="page-table"><thead><tr><th>Action</th><th>Actor</th><th>Reason or outcome</th><th>Time (UTC)</th></tr></thead><tbody>';
            foreach ($audit['items'] as $event) {
                $html.='<tr><td>'.self::e((string)$event['action']).'</td>'
                    .'<td>'.(int)$event['actor_id'].'</td>'
                    .'<td>'.self::e((string)$event['note']).'</td>'
                    .'<td>'.self::e((string)$event['created_at']).'</td></tr>';
            }
            $html.='</tbody></table>';
            if ($audit['next']!==null) {
                $html.='<p><a href="/admin/moderation?audit_content='.(int)$auditId
                    .'&amp;audit_before='.(int)$audit['next'].'">Older audit actions</a></p>';
            }
            if ($auditBefore!==null) {
                $html.='<p><a href="/admin/moderation?audit_content='.(int)$auditId
                    .'">Back to newest audit actions</a></p>';
            }
            if ($audit['items']===[]) {
                $html.='<p>No recorded moderation actions on this page.</p>';
            }
            $html.='<p><a href="/admin/moderation">Close history</a></p></section>';
        }
        $html.='<p class="muted">Human review and publication actions are appended to the private audit table. Scanner and verification callbacks use separate immutable receipt ledgers. Raw identity documents are never accepted by this page.</p>';
        return $html;
    }

    /** Evidence status only: never an automated approval or publishing decision. */
    private static function evidenceSummary(array $item): string
    {
        $expected=(int)($item['expected_performers']??0);
        $recorded=(int)($item['recorded_performers']??0);
        $evidenced=(int)($item['evidenced_performers']??0);
        if ($expected < 1) return 'Roster not declared';
        if ($recorded !== $expected) {
            return sprintf('Roster incomplete (%d of %d records)', $recorded, $expected);
        }
        if ($evidenced < $expected) {
            return sprintf('Pending evidence (%d of %d reviewed)', $evidenced, $expected);
        }
        return sprintf('Provider assertions and human review complete (%d of %d)', $evidenced, $expected);
    }

    private function render(int $code,string $title,string $body): void
    {
        http_response_code($code);
        echo Layout::admin($title,
            '<div class="admin-heading page-heading"><div><p class="eyebrow">TRUST &amp; SAFETY</p><h1>'
            . self::e($title) . '</h1></div><span class="page-heading-tag">Restricted workflow</span></div>' . $body,
            '/admin/moderation', AdminSession::csrf(), (new \AdultCore\Licensing\LicenseManager($this->root))->config()['edition'] ?? 'unknown',
            $this->currentRole);
    }

    private static function e(string $v):string {return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
