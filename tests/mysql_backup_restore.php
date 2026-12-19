<?php

declare(strict_types=1);

/** Real disposable MySQL export -> empty database -> restore integration. Never use a customer database. */
require dirname(__DIR__).'/src/Support/Autoload.php';
use AdultCore\Backup\SiteBackup;
use AdultCore\Backup\StreamArchive;
use AdultCore\Backup\BackupVerifier;
use AdultCore\Backup\BackupVault;
use AdultCore\Release\SourceHttpRequestLock;
use AdultCore\Database\Schema;
use AdultCore\Database\Connection;
use AdultCore\Design\DesignImageRetirement;
use AdultCore\Design\DesignImageRetirementJournal;
use AdultCore\Design\DesignImageRetirementJournalSchema;
use AdultCore\Design\DesignImageUsage;
use AdultCore\Design\DesignRepository;
use AdultCore\Installer\InstallService;
use AdultCore\Installer\InstallationGate;
use AdultCore\Licensing\CajunWebClient;
use AdultCore\Website\SiteSchema;
use AdultCore\Website\PageRevisionSchema;
use AdultCore\Website\PageNavigationSchema;
use AdultCore\Website\PageHistorySchema;
use AdultCore\Website\SiteIdentitySchema;
use AdultCore\Website\SiteIdentity;
use AdultCore\Website\PageRepository;
use AdultCore\Website\PublicCatalogs;
use AdultCore\Website\PublicTeasers;
use AdultCore\Member\MemberSchema;
use AdultCore\Member\MemberEmailSchema;
use AdultCore\Member\PasswordRecoverySchema;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Member\MemberSafetySchema;
use AdultCore\Member\MemberProfileSchema;
use AdultCore\Member\MemberProfiles;
use AdultCore\Member\MemberCollectionsSchema;
use AdultCore\Member\ViewingHistorySchema;
use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Theme\ThemeCustomization;
use AdultCore\Theme\ThemeCustomizationSchema;
use AdultCore\Media\ContentScheduleSchema;
use AdultCore\Member\LocalMemberSafety;
use AdultCore\Member\EmailConfirmations;
use AdultCore\Creator\CreatorSchema;
use AdultCore\Creator\CreatorReviewSchema;
use AdultCore\Creator\CreatorFeedbackSchema;
use AdultCore\Creator\CreatorFeedbackHistory;
use AdultCore\Creator\LocalCreators;
use AdultCore\Creator\CreatorDraftReview;
use AdultCore\Creator\CreatorMediaSchema;
use AdultCore\Creator\CreatorTakedownSchema;
use AdultCore\Creator\CreatorTakedownCases;
use AdultCore\Creator\CreatorVideoSchema;
use AdultCore\Creator\CreatorVideoJobSchema;
use AdultCore\Creator\CreatorVideoProcessingSchema;
use AdultCore\Creator\CreatorVideoReviewSchema;
use AdultCore\Creator\CreatorVideoRegistrationSchema;
use AdultCore\Creator\CreatorEvidenceRetentionSchema;
use AdultCore\Creator\CreatorEvidenceRetention;
use AdultCore\Creator\CreatorGalleryPresentationSchema;
use AdultCore\Creator\CreatorGalleryPresentation;
use AdultCore\Creator\CreatorTakedownAppealSchema;
use AdultCore\Creator\CreatorTakedownAppeals;
use AdultCore\Membership\MembershipSchema;
use AdultCore\Moderation\ModerationSchema;
use AdultCore\Moderation\MediaScanSchema;
use AdultCore\Design\DesignSchema;
use AdultCore\Design\HighlightSchema;
use AdultCore\Verification\VerificationSchema;
use AdultCore\Verification\PerformerConsentScopeSchema;
use AdultCore\Verification\PerformerConsentScope;
use AdultCore\Verification\VerificationRegistry;
use AdultCore\Billing\BillingSchema;
use AdultCore\Auth\StaffPasswordRecoverySchema;
use AdultCore\Auth\StaffSchema;

if(getenv('AC_TEST_DB_CONFIRM')!=='YES_THIS_IS_A_DISPOSABLE_DATABASE')throw new RuntimeException('Do not run against a real installation.');
$host=getenv('AC_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('AC_TEST_DB_PORT')?:3306);
$db=getenv('AC_TEST_DB_NAME');$user=getenv('AC_TEST_DB_USER');$pass=getenv('AC_TEST_DB_PASSWORD');
if(!is_string($db)||!is_string($user)||!is_string($pass)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$db))throw new RuntimeException('Missing disposable database connection.');
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
Schema::assertFresh($pdo);
$base=sys_get_temp_dir().'/adult-core-backup-mysql-'.bin2hex(random_bytes(8));mkdir($base,0700);
$src=$base.'/source';$dst=$base.'/restored';$archive=$base.'/recovery.acfull';$vaultDir=$base.'/vault';mkdir($vaultDir,0700);
$backupKey=bin2hex(random_bytes(32));$check=0;
function verifyRecovery(bool $condition,string $msg):void{global $check;if(!$condition)throw new RuntimeException('Backup restore regression: '.$msg);$check++;}
function testRoot(string $root):void{
    mkdir($root,0700);foreach(['config','storage','install','public','config/editions','config/trusted-publishers'] as $dir)mkdir($root.'/'.$dir,0700,true);
    foreach(['lite','pro'] as $ed)copy(dirname(__DIR__).'/config/editions/'.$ed.'.json',$root.'/config/editions/'.$ed.'.json');
    file_put_contents($root.'/VERSION',file_get_contents(dirname(__DIR__).'/VERSION'));
    file_put_contents($root.'/install/index.php','<?php // fixture installer');
    foreach (['index.php','router.php','.htaccess'] as $webFile) {
        copy(dirname(__DIR__) . '/public/' . $webFile, $root . '/public/' . $webFile);
    }
    file_put_contents($root.'/storage/.gitkeep','');
    file_put_contents($root.'/config/trusted-publishers/.gitkeep','');
}
function removeDisposableTables(PDO $pdo):void{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table){
        if(!is_string($table)||!preg_match('/^ac_[a-z0-9_]+$/D',$table))throw new RuntimeException('Unexpected non-test table; refusing cleanup.');
        $pdo->exec('DROP TABLE `'.$table.'`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
function removeTree(string $dir):void{
    if(!is_dir($dir))return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}
    rmdir($dir);
}
try{
    testRoot($src);
    $inputs=['license_key'=>'ABCD-EF12-3456-7890','license_domain'=>'127.0.0.1','db_host'=>$host,'db_port'=>$port,
        'db_name'=>$db,'db_user'=>$user,'db_password'=>$pass,'site_name'=>'Recover Me',
        'admin_email'=>'owner@example.test','admin_password'=>'strong-temporary-passphrase'];
    $client=new CajunWebClient(static function(string $body):array{
        $row=json_decode($body,true,8,JSON_THROW_ON_ERROR);
        return ['status'=>200,'body'=>(($row['product_id']??null)===CajunWebClient::SKU_LITE_ONCE?'{"authorized":true}':'{"authorized":false}')];
    });
    (new InstallService($src,$client))->install($inputs);
    unlink($src.'/install/index.php');rmdir($src.'/install');
    SiteSchema::migrate($pdo);MemberSchema::migrate($pdo);DesignSchema::migrate($pdo);
    SiteIdentitySchema::migrate($pdo);
    SiteIdentitySchema::migrate($pdo);
    $localBrand=new SiteIdentity($pdo);
    verifyRecovery($localBrand->current()===['site_name'=>'Recover Me','revision'=>1],
        'Installer local brand stays intact during repeatable site identity migration');
    $localBrand->rename('Recovered <Local Brand> & More',1);
    $beforeIdentityRecovery=$localBrand->current();
    verifyRecovery($beforeIdentityRecovery===['site_name'=>'Recovered <Local Brand> & More','revision'=>2],
        'Site-local public brand and optimistic revision are part of private site backup');
    PageRevisionSchema::migrate($pdo);
    PageNavigationSchema::migrate($pdo);
    PageHistorySchema::migrate($pdo);
    HighlightSchema::migrate($pdo);
    \AdultCore\Design\VisualLayoutDrafts::migrate($pdo);
    $layoutDrafts=new \AdultCore\Design\VisualLayoutDrafts($pdo);
    $layoutDocument=['version'=>1,'rows'=>[['columns'=>[['width'=>12,'elements'=>[
        ['type'=>'text','text'=>'Private unsaved-to-public layout <draft>','size'=>28,'align'=>'center','font'=>'serif']
    ]]],'gap'=>24,'background'=>'plum','padding'=>20]]];
    $layoutDrafts->save(json_encode($layoutDocument,JSON_THROW_ON_ERROR),1);
    $beforeLayoutRecovery=$layoutDrafts->load();
    verifyRecovery($beforeLayoutRecovery===['revision'=>2,'layout'=>$layoutDocument],
        'Private structured visual draft prepared for encrypted recovery');
    \AdultCore\Design\VisualLayoutPublication::migrate($pdo);
    $publication=new \AdultCore\Design\VisualLayoutPublication($pdo);
    $publication->publish(2);
    $beforePublishedLayoutRecovery=$publication->snapshot();
    $layoutDocument['rows'][0]['columns'][0]['elements'][0]['text']='New private draft after publication';
    $layoutDrafts->save(json_encode($layoutDocument,JSON_THROW_ON_ERROR),2);
    $beforeLayoutRecovery=$layoutDrafts->load();
    verifyRecovery($beforeLayoutRecovery['revision']===3
        && $publication->snapshot()===$beforePublishedLayoutRecovery,
        'Private edits and separate published snapshot are prepared for backup');
    MemberEmailSchema::migrate($pdo);
    PasswordRecoverySchema::migrate($pdo);
    MemberSafetySchema::migrate($pdo);
    MemberSafetySchema::migrate($pdo);
    MemberProfileSchema::migrate($pdo);
    MemberProfileSchema::migrate($pdo);
    CreatorSchema::migrate($pdo);
    // Deliberately leave m14 unapplied until after one m13-era draft is saved.
    // This proves the additive review upgrade preserves existing private data.
    $pdo->prepare("UPDATE ac_pages SET title=?, body=?, status='published' WHERE slug='home'")
        ->execute(['Recovered creator page','Original member content preserved.']);
    // Preserve versioned content and local navigation in a full site archive.
    $pages=new PageRepository($pdo);
    $homeId=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='home'")->fetchColumn();
    $pages->save($homeId,'home','Recovered creator page',
        'Original member content preserved.','published',1,true,15);
    $pages->save(0,'backup-unlisted','Backup unlisted page',
        'Public direct URL with intentionally hidden navigation.','published',
        null,false,7);
    \AdultCore\Design\PageVisualLayouts::migrate($pdo);
    \AdultCore\Design\PageVisualLayouts::migratePublication($pdo);
    $pageLayouts=new \AdultCore\Design\PageVisualLayouts($pdo);
    $layoutPage=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='backup-unlisted'")->fetchColumn();
    $pageLayouts->save($layoutPage,json_encode($layoutDocument,JSON_THROW_ON_ERROR),0);
    $pageLayouts->publish($layoutPage,1);
    $beforePageVisualPublication=$pageLayouts->snapshot($layoutPage);
    $pageDraft=$layoutDocument;
    $pageDraft['rows'][0]['columns'][0]['elements'][0]['text']='Different private page layout after publication';
    $pageLayouts->save($layoutPage,json_encode($pageDraft,JSON_THROW_ON_ERROR),1);
    $beforePageVisualDraft=$pageLayouts->load($layoutPage);
    \AdultCore\Design\VisualLayoutHistory::migrate($pdo);
    $visualHistory=new \AdultCore\Design\VisualLayoutHistory($pdo);
    $historyDraft=$pageDraft;
    $historyDraft['rows'][0]['columns'][0]['elements'][0]['text']='Later draft history test';
    $pageLayouts->save($layoutPage,json_encode($historyDraft,JSON_THROW_ON_ERROR),2);
    $visualHistory->restore($layoutPage,3,2);
    $beforePageVisualDraft=$pageLayouts->load($layoutPage);
    $beforeVisualHistory=$visualHistory->all($layoutPage);

    \AdultCore\Design\VisualSectionLibrary::migrate($pdo);
    $sectionLibrary=new \AdultCore\Design\VisualSectionLibrary($pdo);
    $sectionLibrary->saveFromDraft($layoutPage,4,0,'Saved private section');
    $beforeSectionRecovery=$sectionLibrary->all();
    \AdultCore\Design\GlobalVisualLayouts::migrate($pdo);
    $globalLayouts=new \AdultCore\Design\GlobalVisualLayouts($pdo);
    $globalLayouts->save('header',json_encode($layoutDocument,JSON_THROW_ON_ERROR),1);
    $globalLayouts->publish('header',2);
    $globalLayouts->save('header',json_encode($pageDraft,JSON_THROW_ON_ERROR),2);
    $globalLayouts->save('footer',json_encode($pageDraft,JSON_THROW_ON_ERROR),1);
    \AdultCore\Design\GlobalVisualLayoutHistory::migrate($pdo);
    $globalHistory=new \AdultCore\Design\GlobalVisualLayoutHistory($pdo);
    $globalLayouts->save('header',json_encode($layoutDocument,JSON_THROW_ON_ERROR),3);
    $globalHistory->restore('header',4,3);
    $beforeGlobalHistory=$globalHistory->all('header');
    \AdultCore\Design\VisualNavigation::migrate($pdo);
    $visualNav=new \AdultCore\Design\VisualNavigation($pdo);
    $visualNav->save(json_encode([['page_id'=>$layoutPage,'label'=>'Unlisted fixture']],JSON_THROW_ON_ERROR),1);
    $visualNav->publish(2);
    $visualNav->save('[]',2);
    \AdultCore\Design\VisualPageTemplates::migrate($pdo);
    $pageTemplates=new \AdultCore\Design\VisualPageTemplates($pdo);
    $savedTemplateId=$pageTemplates->saveFromDraft(null,'header',$globalLayouts->load('header')['revision'],'Backup template');
    $beforeTemplate=$pageTemplates->get($savedTemplateId);
    \AdultCore\Design\GlobalTextStyles::migrate($pdo);
    $globalText=new \AdultCore\Design\GlobalTextStyles($pdo);
    $styles=\AdultCore\Design\GlobalTextStyles::defaults();
    $styles['body']['color']='#123456';
    $globalText->save($styles,1);
    $globalText->publish(2);
    $globalText->save(\AdultCore\Design\GlobalTextStyles::defaults(),2);
    $beforeTextStyles=$globalText->load();
    $beforePublishedStyles=$globalText->published();
    \AdultCore\Design\GlobalColors::migrate($pdo);
    $palette=new \AdultCore\Design\GlobalColors($pdo);
    $colors=\AdultCore\Design\GlobalColors::defaults();$colors['primary']='#456789';
    $palette->save($colors,1);$palette->publish(2);$palette->save(\AdultCore\Design\GlobalColors::defaults(),2);
    $beforePalette=$palette->load();$beforePublishedPalette=$palette->published();
    $beforeNavigation=$visualNav->load();
    $beforeNavigationMenu=$visualNav->publishedMenu();

    $beforeGlobalDraft=$globalLayouts->load('header');
    $beforeGlobalPublication=$globalLayouts->snapshot('header');
    $beforeGlobalFooter=$globalLayouts->load('footer');


    $beforePageRecovery=$pdo->query("SELECT id,slug,title,body,status,revision,show_in_menu,nav_position
        FROM ac_pages ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery(count($beforePageRecovery)===2
        && (int)$beforePageRecovery[0]['revision']===2
        && (int)$beforePageRecovery[1]['show_in_menu']===0,
        'Revisioned homepage and intentionally unlisted page prepared for encrypted recovery');
    $beforeHistoryRecovery=$pdo->query('SELECT page_id,revision,slug,title,body,status,
        show_in_menu,nav_position FROM ac_page_history ORDER BY page_id,revision')
        ->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery(count($beforeHistoryRecovery)===3,
        'Owner page revision history includes baseline, new homepage revision and unlisted page');
    $pdo->exec("UPDATE ac_design_settings SET theme_key='velvet-plum' WHERE id=1");
    $pdo->prepare('UPDATE ac_design_settings SET
        highlight_1_title=?,highlight_1_body=? WHERE id=1')
        ->execute(['Recovered <welcome>','Owner-only backup verifies local information card text.']);
    $beforeHighlightRecovery=$pdo->query('SELECT highlight_1_title,highlight_1_body,
        highlight_2_title,highlight_2_body,highlight_3_title,highlight_3_body
        FROM ac_design_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    verifyRecovery(is_array($beforeHighlightRecovery)
        && $beforeHighlightRecovery['highlight_1_title']==='Recovered <welcome>',
        'Customized safe homepage cards included before encrypted backup');
    $pdo->prepare('INSERT INTO ac_users(email,password_hash,role,created_at,status) VALUES(?,?,?,UTC_TIMESTAMP(),?)')
        ->execute(['member@example.test',password_hash('member pass',PASSWORD_DEFAULT),'member','pending']);
    $memberId=(int)$pdo->lastInsertId();
    $ownerId=(int)$pdo->query("SELECT id FROM ac_users WHERE email='owner@example.test' AND role='admin'")->fetchColumn();
    verifyRecovery($memberId>0 && $ownerId>0,'Disposable local owner and member accounts exist');
    $privateProfile=new MemberProfiles($pdo);
    $privateProfile->save($memberId,0,'Saved private <Name>');
    $privateProfile->save($memberId,1,'Recovered <Private Name> & Co');
    $beforeMemberProfile=$pdo->query('SELECT user_id,display_name,revision
        FROM ac_member_profiles ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery(count($beforeMemberProfile)===1
        && $privateProfile->current($memberId)===[
            'display_name'=>'Recovered <Private Name> & Co','revision'=>2],
        'Private revisioned local member profile exists before encrypted backup');
    $emailConfirmation=new EmailConfirmations($pdo);
    verifyRecovery($emailConfirmation->confirm($emailConfirmation->issue($memberId)),
        'Local member email confirmation fixture established');
    $creators=new LocalCreators($pdo);
    $creatorId=$creators->provision($ownerId,'member@example.test','Recoverable <Creator>');
    $archiveDraftId=$creators->saveDraft($memberId,null,null,
        'Original private <plan>','This is local private planning text for an encrypted backup.');
    $legacySelect=$pdo->prepare('SELECT title,status,revision FROM ac_creator_drafts WHERE id=?');
    $legacySelect->execute([$archiveDraftId]);
    $beforeUpgrade=$legacySelect->fetch(PDO::FETCH_ASSOC);
    verifyRecovery(is_array($beforeUpgrade) && $beforeUpgrade['title']==='Original private <plan>'
        && $beforeUpgrade['status']==='private' && (int)$beforeUpgrade['revision']===1,
        'Local creator draft persists under m13 before optional text-review upgrade');
    CreatorReviewSchema::migrate($pdo);
    CreatorReviewSchema::migrate($pdo);
    CreatorFeedbackSchema::migrate($pdo);
    CreatorFeedbackSchema::migrate($pdo);
    $upgradedDraft=$creators->ownDrafts($memberId)[0]??null;
    verifyRecovery(is_array($upgradedDraft)
        && $upgradedDraft['title']===$beforeUpgrade['title']
        && $upgradedDraft['status']==='private'
        && (int)$upgradedDraft['revision']===1
        && (string)$upgradedDraft['review_note']==='',
        'Repeatable m14 review migration preserves prior m13 creator title, state and revision');
    $review=new CreatorDraftReview($pdo);
    $review->submit($memberId,$archiveDraftId,1);
    $review->decide($ownerId,$archiveDraftId,2,'changes',
        'Revise the plan privately and do not upload identity evidence.');
    $creators->saveDraft($memberId,$archiveDraftId,3,
        'Archived revised <plan>','This revised planning text must remain private even after a restore.');
    $creators->changeDraftArchive($memberId,$archiveDraftId,4,'archive');
    $submittedDraftId=$creators->saveDraft($memberId,null,null,
        'Pending local review','This submission remains private while awaiting a local moderator.');
    $review->submit($memberId,$submittedDraftId,1);
    $rejectedDraftId=$creators->saveDraft($memberId,null,null,
        'Rejected local plan','A rejected plan with preserved private feedback and review history.');
    $review->submit($memberId,$rejectedDraftId,1);
    $review->decide($ownerId,$rejectedDraftId,2,'rejected',
        'Rejected <script>example</script> feedback that must remain in private storage.');
    MembershipSchema::migrate($pdo);
    ModerationSchema::migrate($pdo);
    CreatorMediaSchema::migrate($pdo);
    CreatorTakedownSchema::migrate($pdo);
    MediaScanSchema::migrate($pdo);
    CreatorVideoSchema::migrate($pdo);
    CreatorVideoJobSchema::migrate($pdo);
    CreatorVideoProcessingSchema::migrate($pdo);
    CreatorVideoReviewSchema::migrate($pdo);
    CreatorVideoRegistrationSchema::migrate($pdo);
    CreatorEvidenceRetentionSchema::migrate($pdo);
    CreatorGalleryPresentationSchema::migrate($pdo);
    CreatorTakedownAppealSchema::migrate($pdo);
    VerificationSchema::migrate($pdo);
    PerformerConsentScopeSchema::migrate($pdo);
    BillingSchema::migrate($pdo);
    StaffSchema::migrate($pdo);
    StaffPasswordRecoverySchema::migrate($pdo);
    MemberCollectionsSchema::migrate($pdo);
    ViewingHistorySchema::migrate($pdo);
    MemberNotificationSchema::migrate($pdo);
    ThemeCustomizationSchema::migrate($pdo);
    ContentScheduleSchema::migrate($pdo);
    \AdultCore\Design\GlobalNavigationSchema::migrate($pdo);
    \AdultCore\Membership\PublicMembershipSchema::migrate($pdo);
    \AdultCore\Website\PublicTeaserSchema::migrate($pdo);
    \AdultCore\Website\PublicCatalogSchema::migrate($pdo);
    \AdultCore\Website\PageSeoSchema::migrate($pdo);
    $recoveryNavigationSettings=\AdultCore\Design\VisualNavigation::defaultSettings();
    $recoveryNavigationSettings['sticky']=true;
    $visualNav->save(json_encode([['type'=>'external','url'=>'https://support.example.test/recovery','label'=>'Recovered support']],JSON_THROW_ON_ERROR),3,$recoveryNavigationSettings);
    $visualNav->publish(4);
    $visualNav->save('[]',4,\AdultCore\Design\VisualNavigation::defaultSettings());
    $beforeNavigation=$visualNav->load();
    $beforeNavigationMenu=$visualNav->publishedMenu();
    $beforeNavigationPublished=$visualNav->published();
    $beforeNavigationHistory=$visualNav->history();
    $galleryDraftId=$creators->saveDraft($memberId,null,null,
        'Recoverable gallery presentation','Retain this complete private gallery presentation through recovery.');
    $review->submit($memberId,$galleryDraftId,1);
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Recoverable gallery','draft','private','pending',1,1,UTC_TIMESTAMP())");
    $galleryContentId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_member_favorites(user_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$memberId,$galleryContentId]);
    $pdo->prepare("INSERT INTO ac_member_collections(user_id,name,created_at,updated_at)
        VALUES (?,'Recovered private collection',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$memberId]);
    $savedCollectionId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_member_collection_items(collection_id,content_id,created_at)
        VALUES (?,?,UTC_TIMESTAMP())')->execute([$savedCollectionId,$galleryContentId]);
    $pdo->prepare('INSERT INTO ac_member_viewing_preferences(user_id,history_enabled,updated_at)
        VALUES (?,1,UTC_TIMESTAMP())')->execute([$memberId]);
    $pdo->prepare('INSERT INTO ac_member_viewing_history(user_id,content_id,viewed_at)
        VALUES (?,?,UTC_TIMESTAMP())')->execute([$memberId,$galleryContentId]);
    $pdo->prepare('INSERT INTO ac_member_content_events(content_id,event_type,created_at)
        VALUES (?,\'published\',UTC_TIMESTAMP())')->execute([$galleryContentId]);
    $notificationEventId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_member_notification_preferences
        (user_id,new_content_enabled,last_seen_event_id,revision,updated_at)
        VALUES (?,1,?,2,UTC_TIMESTAMP())')->execute([$memberId,$notificationEventId]);
    $themeJson=ThemeCustomization::encode(ThemeCustomization::empty('neon-nights'));
    $pdo->prepare('INSERT INTO ac_theme_customizations
        (theme_id,revision,draft_json,published_revision,published_json,updated_at)
        VALUES (?,2,?,1,?,UTC_TIMESTAMP())')->execute(['neon-nights',$themeJson,$themeJson]);
    $pdo->prepare('INSERT INTO ac_theme_customization_history
        (theme_id,revision,customization_json,saved_at) VALUES (?,1,?,UTC_TIMESTAMP()),(?,2,?,UTC_TIMESTAMP())')
        ->execute(['neon-nights',$themeJson,'neon-nights',$themeJson]);
    $pdo->prepare("INSERT INTO ac_content_schedules
        (content_id,revision,status,scheduled_at,actor_id,expected_title_sha256,visibility,note,claim_token,attempts,last_error,created_at,updated_at,completed_at)
        VALUES (?,1,'scheduled',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY),?,?,'members','Recoverable scheduled publication intent.',NULL,0,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP(),NULL)")
        ->execute([$galleryContentId,$ownerId,hash('sha256','Recoverable gallery')]);
    $beforeMemberSaved=[
        'favorites'=>$pdo->query('SELECT user_id,content_id,created_at FROM ac_member_favorites ORDER BY user_id,content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'collections'=>$pdo->query('SELECT id,user_id,name,created_at,updated_at FROM ac_member_collections ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'items'=>$pdo->query('SELECT collection_id,content_id,created_at FROM ac_member_collection_items ORDER BY collection_id,content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'history_preferences'=>$pdo->query('SELECT user_id,history_enabled,updated_at FROM ac_member_viewing_preferences ORDER BY user_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'history'=>$pdo->query('SELECT user_id,content_id,viewed_at FROM ac_member_viewing_history ORDER BY user_id,content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'notification_preferences'=>$pdo->query('SELECT user_id,new_content_enabled,last_seen_event_id,revision,updated_at FROM ac_member_notification_preferences ORDER BY user_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'notification_events'=>$pdo->query('SELECT id,content_id,event_type,created_at FROM ac_member_content_events ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'theme_customizations'=>$pdo->query('SELECT theme_id,revision,draft_json,published_revision,published_json,updated_at FROM ac_theme_customizations ORDER BY theme_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'theme_customization_history'=>$pdo->query('SELECT theme_id,revision,customization_json,saved_at FROM ac_theme_customization_history ORDER BY theme_id,revision')
            ->fetchAll(PDO::FETCH_ASSOC),
        'content_schedules'=>$pdo->query('SELECT content_id,revision,status,scheduled_at,actor_id,expected_title_sha256,visibility,note,attempts,last_error,created_at,updated_at,completed_at FROM ac_content_schedules ORDER BY content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
    ];
    $pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$galleryDraftId,$galleryContentId]);
    $pdo->prepare("INSERT INTO ac_media (content_id,private_storage_key,mime_type,review_status)
        VALUES (?,?,'image/png','approved'),(?,?,'image/jpeg','pending')")->execute([
            $galleryContentId,bin2hex(random_bytes(20)),$galleryContentId,bin2hex(random_bytes(20)),
        ]);
    $galleryMedia=array_map('intval',$pdo->query("SELECT id FROM ac_media WHERE content_id={$galleryContentId} ORDER BY id")
        ->fetchAll(PDO::FETCH_COLUMN));
    $pdo->prepare("INSERT INTO ac_performer_records
        (content_id,private_record_key,verified_at,review_status)
        VALUES (?,'recoverable-performer-scope',UTC_TIMESTAMP(),'pending')")->execute([$galleryContentId]);
    $scopePerformer=(int)$pdo->lastInsertId();
    $scopeDigest=PerformerConsentScope::digestForContent($pdo,$galleryContentId);
    if(!is_string($scopeDigest)||!(new VerificationRegistry($pdo))->apply('recovery_fixture',[
        'event_id'=>'recovery_consent_scope_0001','claim_type'=>'performer_consent',
        'subject_id'=>$scopePerformer,'decision'=>'verified','reference'=>'recoverable-consent-reference',
        'occurred_at'=>time(),'content_id'=>$galleryContentId,'media_set_sha256'=>$scopeDigest]))
        throw new RuntimeException('Recoverable performer consent scope was not created.');
    $beforeConsentScopes=$pdo->query('SELECT receipt_id,performer_id,content_id,media_set_sha256,created_at
        FROM ac_performer_consent_scopes ORDER BY receipt_id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeVerificationReceipts=$pdo->query("SELECT provider,event_id,claim_type,subject_id,decision,
        reference_sha256,occurred_at,received_at FROM ac_verification_receipts ORDER BY id")
        ->fetchAll(PDO::FETCH_ASSOC);
    (new CreatorGalleryPresentation($pdo))->save($galleryContentId,$ownerId,[
        ['media_id'=>$galleryMedia[1],'position'=>1,'description'=>'Recoverable selected cover scene'],
        ['media_id'=>$galleryMedia[0],'position'=>2,'description'=>'Recoverable second protected scene'],
    ],$galleryMedia[1],'Retain exact gallery order, cover and descriptions through recovery.');
    $beforeGalleryRevisions=$pdo->query("SELECT content_id,revision_number,actor_id,note,created_at
        FROM ac_creator_gallery_revisions WHERE content_id={$galleryContentId} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $beforeGalleryItems=$pdo->query("SELECT i.media_id,i.display_position,i.cover_token,i.description
        FROM ac_creator_gallery_items i JOIN ac_creator_gallery_revisions r ON r.id=i.revision_id
        WHERE r.content_id={$galleryContentId} ORDER BY i.display_position")->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec("INSERT INTO ac_content
        (title,status,visibility,review_status,requires_consent,expected_performers,created_at)
        VALUES ('Recoverable creator takedown','published','members','approved',1,0,UTC_TIMESTAMP())");
    $takedownContentId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO ac_creator_content
        (creator_draft_id,content_id,created_at) VALUES (?,?,UTC_TIMESTAMP())')
        ->execute([$submittedDraftId,$takedownContentId]);
    $takedowns=new CreatorTakedownCases($pdo);
    $takedownCaseId=$takedowns->request($memberId,$submittedDraftId,2,
        'Retain this creator whole-content takedown through encrypted recovery.');
    $takedowns->resolve($takedownCaseId,$ownerId,'retained',
        'Quarantine retained; restoration must not publish or erase this case.',
        'Your request was reviewed and the content remains quarantined with its evidence retained.');
    $takedownAppeals=new CreatorTakedownAppeals($pdo);
    $notice=$takedownAppeals->forMember($memberId)[0]??null;
    if(!is_array($notice))throw new RuntimeException('Recoverable creator takedown notice was not created.');
    $appealId=$takedownAppeals->submit($memberId,(int)$notice['notice_id'],
        'Retain this appeal and its response through encrypted disaster recovery.');
    $takedownAppeals->resolve($appealId,$ownerId,'upheld',
        'The quarantine remains upheld and all evidence stays retained after this site-local response.');
    $evidenceHoldId=(new CreatorEvidenceRetention($pdo))->place($takedownContentId,$ownerId,
        'Retain takedown evidence across encrypted disaster recovery.');
    $beforeTakedownRecovery=$pdo->query('SELECT creator_draft_id,content_id,requester_id,
        status,active_token,reason,resolution_note,resolver_id,created_at,resolved_at
        FROM ac_creator_takedown_cases ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeTakedownNotices=$pdo->query('SELECT case_id,content_id,recipient_id,actor_id,outcome,summary,created_at
        FROM ac_creator_takedown_notices ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeTakedownAppeals=$pdo->query('SELECT notice_id,case_id,content_id,requester_id,status,active_token,
        statement,created_at,resolver_id,resolution_note,resolved_at FROM ac_creator_takedown_appeals ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    $beforeTakedownAudit=$pdo->query("SELECT content_id,actor_id,action,note,created_at
        FROM ac_moderation_actions WHERE content_id={$takedownContentId} ORDER BY id")
        ->fetchAll(PDO::FETCH_ASSOC);
    $beforeEvidenceHolds=$pdo->query('SELECT content_id,placed_by,status,active_token,reason,
        created_at,released_by,release_note,released_at FROM ac_creator_evidence_holds ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    $videoRecoveryBytes="\0\0\0\x18ftypisom".str_repeat('R',256);
    mkdir($src.'/storage/pro-video-work',0700);
    file_put_contents($src.'/storage/pro-video-work/'.str_repeat('a',40).'.mp4',$videoRecoveryBytes);
    chmod($src.'/storage/pro-video-work/'.str_repeat('a',40).'.mp4',0600);
    $pdo->prepare("INSERT INTO ac_creator_video_inputs
        (creator_draft_id,content_id,input_key,input_sha256,input_bytes,status,review_note,reviewer_id,created_at,reviewed_at)
        VALUES (?,?,?,?,?,'authorized',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute([$submittedDraftId,$takedownContentId,str_repeat('a',40),hash('sha256',$videoRecoveryBytes),
            strlen($videoRecoveryBytes),'Authorized only as a retained processing input before recovery.',$ownerId]);
    $videoInputId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_creator_video_jobs
        (video_input_id,input_key,input_sha256,input_bytes,status,attempts,claim_token_sha256,queued_by,
         queued_at,claimed_at,failure_note)
        VALUES (?,?,?,?,'processing',1,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),NULL)")
        ->execute([$videoInputId,str_repeat('a',40),hash('sha256',$videoRecoveryBytes),strlen($videoRecoveryBytes),
            hash('sha256',str_repeat('b',64)),$ownerId]);
    $videoJobId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ac_creator_video_job_attempts
        (job_id,attempt_number,input_sha256,input_bytes,normalized_key,thumbnail_key,hls_bundle_key,status,started_at)
        VALUES (?,?,?,?,?,?,?,'processing',UTC_TIMESTAMP())")
        ->execute([$videoJobId,1,hash('sha256',$videoRecoveryBytes),strlen($videoRecoveryBytes),
            str_repeat('c',40),str_repeat('d',40),str_repeat('e',40)]);
    $beforeVideoRecovery=$pdo->query('SELECT creator_draft_id,content_id,input_key,input_sha256,
        input_bytes,status,review_note,reviewer_id,created_at,reviewed_at
        FROM ac_creator_video_inputs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeVideoJobRecovery=$pdo->query('SELECT video_input_id,input_key,input_sha256,input_bytes,status,
        attempts,claim_token_sha256,queued_by,queued_at,claimed_at,failed_at,failure_note
        FROM ac_creator_video_jobs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeVideoAttemptRecovery=$pdo->query('SELECT job_id,attempt_number,input_sha256,input_bytes,
        normalized_key,thumbnail_key,hls_bundle_key,status,manifest_json,manifest_sha256,manifest_mac,
        started_at,staged_at,failed_at,failure_note FROM ac_creator_video_job_attempts ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery(count($beforeTakedownRecovery)===1
        && $beforeTakedownRecovery[0]['status']==='retained'
        && count($beforeTakedownAudit)===5
        && count($beforeEvidenceHolds)===1
        && $beforeEvidenceHolds[0]['status']==='active'
        && $pdo->query("SELECT status FROM ac_content WHERE id={$takedownContentId}")->fetchColumn()==='quarantined',
        'Retained creator takedown and immediate quarantine exist before encrypted backup');
    $beforeCreatorRecovery=$creators->privatePlansForOwner($ownerId,$creatorId);
    $beforeFeedback=(new CreatorFeedbackHistory($pdo))->forOwner($ownerId,$creatorId);
    verifyRecovery(count($beforeFeedback)===2
        && $beforeFeedback[0]['decision']==='rejected'
        && $beforeFeedback[1]['decision']==='changes',
        'Revision-bound private feedback snapshots exist before encrypted backup');
    verifyRecovery(is_array($beforeCreatorRecovery)
        && count($beforeCreatorRecovery['drafts'])===4
        && count($beforeCreatorRecovery['events'])===7
        && count($review->queue($ownerId))===2,
        'Local creator private text states and numeric review event history seeded');
    $localSafety=new LocalMemberSafety($pdo);
    verifyRecovery($localSafety->change($ownerId,$memberId,'suspend','pending',
        'Private encrypted backup suspension decision')==='suspended',
        'Suspension preserves creator records but revokes member access');
    verifyRecovery($localSafety->change($ownerId,$memberId,'restore_pending','suspended',
        'Restore pending only after private review')==='pending',
        'Restore never activates member, payment, identity or consent flags');
    $beforeMemberAudit=$pdo->query('SELECT member_id,actor_id,old_status,new_status,reason
        FROM ac_member_status_actions ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $beforeMemberGeneration=(new PasswordRecovery($pdo))->generation($memberId);
    verifyRecovery(count($beforeMemberAudit)===2 && $beforeMemberGeneration===2,
        'Member account safety audit and two session invalidations exist before backup');
    mkdir($src.'/storage/design-assets',0700);
    $asset='\x89PNG\r\n\x1a\n'.random_bytes(300000); // binary-safe data preservation, not a public image
    file_put_contents($src.'/storage/design-assets/creator.png',$asset);
    $catalogAsset=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==',true);
    if(!is_string($catalogAsset))throw new RuntimeException('Catalog recovery fixture could not be decoded.');
    $catalogFilename=str_repeat('d',40).'.png';
    file_put_contents($src.'/storage/design-assets/'.$catalogFilename,$catalogAsset);
    $pdo->prepare('INSERT INTO ac_design_assets(filename,mime,byte_size,public_ok,created_at)
        VALUES (?,\'image/png\',?,1,UTC_TIMESTAMP())')->execute([$catalogFilename,strlen($catalogAsset)]);
    $catalogAssetId=(int)$pdo->lastInsertId();
    $catalogs=new PublicCatalogs($src,$pdo);
    $galleryCatalog=[['key'=>'backup-gallery','title'=>'Backup Gallery','category'=>'Editorial',
        'description'=>'A deliberately published gallery description retained through encrypted recovery.',
        'locked'=>false,'entry_action'=>'none','preview_asset_id'=>$catalogAssetId,'preview_asset_sha256'=>null]];
    $videoCatalog=[['key'=>'backup-video','title'=>'Backup Video','category'=>'Studio Notes',
        'description'=>'A deliberately published video description retained through encrypted recovery.',
        'locked'=>true,'entry_action'=>'member_library','preview_asset_id'=>$catalogAssetId,'preview_asset_sha256'=>null]];
    foreach(['galleries'=>$galleryCatalog,'videos'=>$videoCatalog] as $section=>$catalogDraft){
        $catalogs->saveDraft($ownerId,$section,0,$catalogDraft);
        $catalogs->publish($ownerId,$section,1,PublicCatalogs::PUBLISH_CONFIRMATION);
        $catalogDraft[0]['title'].=' Private Draft';
        $catalogDraft[0]['description']='A later private catalog edit that must not replace the published recovery snapshot.';
        $catalogs->saveDraft($ownerId,$section,2,$catalogDraft);
    }
    $beforeCatalogRows=$pdo->query('SELECT section_key,revision,draft_json,published_revision,published_json,published_at
        FROM ac_public_catalogs ORDER BY section_key')->fetchAll(PDO::FETCH_ASSOC);
    $beforeCatalogStates=[];
    foreach(PublicCatalogs::SECTIONS as $section)$beforeCatalogStates[$section]=$catalogs->state($ownerId,$section);
    $catalogRevisions=array_map('intval',array_column($beforeCatalogRows,'revision','section_key'));
    $catalogPublishedRevisions=array_map('intval',array_column($beforeCatalogRows,'published_revision','section_key'));
    verifyRecovery(count($beforeCatalogRows)===2
        &&$catalogRevisions===['galleries'=>3,'videos'=>3]
        &&$catalogPublishedRevisions===['galleries'=>2,'videos'=>2],
        'Both public catalogs retain separate manager drafts, immutable snapshots and exact preview bindings before backup');
    $homePageId=(int)$pdo->query("SELECT id FROM ac_pages WHERE slug='home'")->fetchColumn();
    $pageSeo=new \AdultCore\Website\PageSeo($pdo);
    $seoDraft=['meta_title'=>'Recovered creator home','meta_description'=>'Public search metadata retained through encrypted recovery.',
        'social_title'=>'Recovered creator home','social_description'=>'Public social metadata retained through encrypted recovery.','indexable'=>true];
    $pageSeo->saveDraft($ownerId,$homePageId,0,$seoDraft);
    $pageSeo->publish($ownerId,$homePageId,1,\AdultCore\Website\PageSeo::PUBLISH_CONFIRMATION);
    $seoDraft['social_description']='A later private SEO edit that must remain separate from the published recovery snapshot.';
    $pageSeo->saveDraft($ownerId,$homePageId,2,$seoDraft);
    $beforeSeoState=$pageSeo->state($ownerId,$homePageId);
    $teasers = new PublicTeasers($src, $pdo);
    $teaserItems = [[
        'title' => PublicTeasers::TITLE_OPTIONS[0],
        'summary' => PublicTeasers::SUMMARY_OPTIONS[0],
        'preview_asset_id' => $catalogAssetId,
        'preview_asset_sha256' => null,
    ]];
    $teaserRevision = $teasers->saveDraft($ownerId, 'updates', 0, $teaserItems);
    $teasers->publish($ownerId, 'updates', $teaserRevision, PublicTeasers::PUBLISH_CONFIRMATION);
    $publicPreviews = ['catalog_drafts' => 2, 'catalog_publications' => 2, 'teaser_drafts' => 1, 'teaser_publications' => 1];
    $usage = (new DesignImageUsage($pdo))->inspect($catalogAssetId);
    verifyRecovery($usage['complete'] && array_intersect_key($usage['counts'], $publicPreviews) === $publicPreviews,
        'Installed inventory counts separate retained catalog and teaser drafts and publications');

    // Apply the registered additive schema before exercising retained records.
    DesignImageRetirementJournalSchema::migrate($pdo);
    $retirement = new DesignImageRetirement($pdo, $src);
    try {
        $retirement->retire($catalogAssetId);
        throw new RuntimeException('Retirement unexpectedly accepted a public preview.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'no saved references')) throw $error;
    }
    $journal = new DesignImageRetirementJournal($pdo, $src);
    verifyRecovery($journal->latest($catalogAssetId) === null && !$pdo->inTransaction(),
        'Retirement refuses the public preview without changing its journal');

    $retiredFilename = str_repeat('e', 40) . '.png';
    $retiredPath = '/storage/design-assets/' . $retiredFilename;
    file_put_contents($src . $retiredPath, $catalogAsset);
    chmod($src . $retiredPath, 0600);
    $pdo->prepare("INSERT INTO ac_design_assets (filename,mime,byte_size,public_ok,created_at)
        VALUES (?,'image/png',?,1,UTC_TIMESTAMP())")->execute([$retiredFilename, strlen($catalogAsset)]);
    $retiredId = (int) $pdo->lastInsertId();
    $interruptRetirement = static function (string $operation, string $phase) use ($src, $retiredId, $pdo): void {
        $child = proc_open([
            PHP_BINARY, __DIR__ . '/fixtures/design_image_retirement_interruption.php',
            $src, $operation, $phase, (string) $retiredId,
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (!is_resource($child)) {
            throw new RuntimeException('Could not start retirement interruption fixture.');
        }
        $terminated = false;
        try {
            stream_set_timeout($pipes[1], 15);
            if (fgets($pipes[1]) !== "retirement-commit-boundary\n" || !proc_get_status($child)['running']) {
                throw new RuntimeException('Retirement worker missed the requested commit boundary.');
            }
            $terminated = proc_terminate($child, 9);
            if (!$terminated) {
                throw new RuntimeException('Could not stop retirement worker at the commit boundary.');
            }
        } finally {
            if (!$terminated) proc_terminate($child, 9);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($child);
        }

        // A locking read waits for the terminated worker's database
        // transaction to release the asset row or its missing key range.
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT id FROM ac_design_assets WHERE id=? FOR UPDATE');
            $q->execute([$retiredId]);
            $q->closeCursor();
        } finally {
            $pdo->rollBack();
        }
    };
    $images = new DesignRepository($pdo);
    $originalImage = $images->asset($retiredId);
    $interruptRetirement('retire', 'before');
    verifyRecovery(is_array($originalImage) && $images->asset($retiredId) === $originalImage
        && $journal->latest($retiredId) === null,
        'Interrupted retirement before commit preserves the original active row and leaves no journal entry');
    $interruptRetirement('retire', 'after');
    $committedRetirement = $journal->latest($retiredId);
    verifyRecovery($images->asset($retiredId) === null && $committedRetirement['cycle'] === 1
        && $committedRetirement['restored_at'] === null
        && $retirement->inspectRecovery($retiredId)['status'] === 'retired_bytes_retained',
        'Interrupted retirement after commit preserves the complete unresolved cycle and private bytes');
    $interruptRetirement('restore', 'before');
    verifyRecovery($images->asset($retiredId) === null && $journal->latest($retiredId) === $committedRetirement,
        'Interrupted restoration before commit leaves the original cycle open without reactivating the image');
    $interruptRetirement('restore', 'after');
    $committedRestore = $journal->latest($retiredId);
    verifyRecovery($committedRestore['cycle'] === 1 && $committedRestore['restored_at'] !== null
        && $committedRestore['record'] === $committedRetirement['record']
        && $retirement->inspectRecovery($retiredId)['status'] === 'active_matches_private_record'
        && file_get_contents($src . $retiredPath) === $catalogAsset,
        'Interrupted restoration after commit retains the same private identity and closes only the original cycle');
    $retirement->retire($retiredId);
    $readRetirementRows = static function () use ($pdo, $retiredId): array {
        $q = $pdo->prepare('SELECT cycle,record_json,created_at,restored_at
            FROM ac_design_image_retirements WHERE asset_id=? ORDER BY cycle');
        $q->execute([$retiredId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $beforeRetirementRows = $readRetirementRows();
    verifyRecovery(count($beforeRetirementRows) === 2
        && $beforeRetirementRows[0]['restored_at'] !== null && $beforeRetirementRows[1]['restored_at'] === null,
        'Archive source has one closed cycle and one unresolved retirement');

    mkdir($src.'/storage/private-media');file_put_contents($src.'/storage/private-media/private.dat',random_bytes(320000));
    mkdir($src.'/storage/sessions');file_put_contents($src.'/storage/sessions/session-a','secret cookie');
    file_put_contents($src.'/storage/.admin-login-ip-abc','[123]');
    verifyRecovery((new InstallationGate($src))->status()===InstallationGate::READY,'Source is installed');
    $originalState=file_get_contents($src.'/storage/install-state.json');
    $originalMfaHash=(string)$pdo->query("SELECT password_hash FROM ac_users WHERE email='owner@example.test'")->fetchColumn();
    $manual=new SiteBackup($src);
    $rejectManual=static function(bool $paused,bool $proStopped)use($manual,$archive,$backupKey):void{
        try{
            $manual->createCoordinated($archive,$backupKey,$paused,$proStopped);
            throw new RuntimeException('Unsafe manual backup accepted.');
        }catch(RuntimeException $error){
            if($error->getMessage()==='Unsafe manual backup accepted.')throw $error;
        }
    };
    $rejectManual(false,false);
    verifyRecovery(!file_exists($archive)&&!file_exists($src.'/storage/.backup-maintenance'),
        'Manual backup requires explicit operator writer pause before taking a marker');
    $reader=SourceHttpRequestLock::enter($src);
    try{$rejectManual(true,false);}finally{fclose($reader);}
    verifyRecovery(!file_exists($archive)&&!file_exists($src.'/storage/.backup-maintenance'),
        'Active local request refuses manual backup before marker or archive');
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try{
        $rejectManual(true,true);
        verifyRecovery(!file_exists($archive)&&!file_exists($src.'/storage/.backup-maintenance'),
            'Manual backup refuses mismatched signed/database edition and clears only its own marker');
    }finally{$pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");}
    $appKey=require $src.'/config/app-key.php';
    file_put_contents($src.'/storage/install-state.json',
        \AdultCore\Installer\InstallationState::encode('pro',$appKey));
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try{
        $rejectManual(true,false);
        verifyRecovery(!file_exists($archive)&&!file_exists($src.'/storage/.backup-maintenance'),
            'Signed Pro manual backup requires separate stopped-worker acknowledgment');
    }finally{
        $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
        file_put_contents($src.'/storage/install-state.json',$originalState);
    }
    $dbBusy=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    try {
        $rejectManual(true,false);
        verifyRecovery(!file_exists($archive)&&!file_exists($src.'/storage/.backup-maintenance'),
            'Manual backup refuses a competing SQL maintenance session');
        $dbBusy->assertHeld();
    } finally {$dbBusy->release();}
    $report=$manual->createCoordinated($archive,$backupKey,true,false);
    $stats=array_intersect_key($report,array_flip(['tables','rows','files','file_bytes']));
    verifyRecovery($report['edition']==='lite' && $report['sha256']===hash_file('sha256',$archive),
        'Manual coordinated backup verifies exact-site encrypted archive before returning');
    verifyRecovery((new InstallationGate($src))->status()===InstallationGate::READY
        && !file_exists($src.'/storage/.backup-maintenance'),
        'Manual backup releases only its own temporary maintenance marker');
    verifyRecovery($stats['tables']>=7&&$stats['rows']>=6&&$stats['files']>=6,'Encrypted backup contains schema, rows and private files');
    verifyRecovery(is_file($archive)&&!str_contains((string)file_get_contents($archive),'Original member content preserved.'),'Archive is encrypted');
    $originalArchiveHash=hash_file('sha256',$archive);
    $checkReport=(new BackupVerifier())->verify($archive,$backupKey);
    verifyRecovery($checkReport['sha256']===$originalArchiveHash&&$checkReport['edition']==='lite','Read-only verifier authenticates real MySQL and private media archive');
    verifyRecovery($checkReport['tables']===$stats['tables']&&$checkReport['rows']===$stats['rows']&&$checkReport['files']===$stats['files'],'Read-only semantic counts match the real database backup');
    $vaultCopy=(new BackupVault($src))->ship($archive,$vaultDir,$backupKey,2);
    verifyRecovery(is_file($vaultCopy['archive'])&&$vaultCopy['sha256']===$originalArchiveHash,'Vault contains an identical authenticated encrypted backup');
    verifyRecovery((new BackupVerifier())->verify($vaultCopy['archive'],$backupKey)['file_bytes']===$stats['file_bytes'],'Transferred media blocks reverify with the offline key');
    $compareRecovery=static fn()=>\AdultCore\Release\SourceBackupEvidence::inspect(
        $src,$vaultCopy['archive'],$backupKey,null,$pdo
    );
    $matchingBackup=$compareRecovery();
    mkdir($src.'/src/Support',0700,true);
    file_put_contents($src.'/src/Support/Autoload.php',
        '<?php require '.var_export(dirname(__DIR__).'/src/Support/Autoload.php',true).';');
    $coord=$base.'/coordination';mkdir($coord,0700);
    $lease=\AdultCore\Release\SourceOperationLease::acquire($src,$coord);
    $token=$lease['release_token'];
    $review=static fn(string $provided)=>\AdultCore\Release\SourceBackupEvidence::inspectDuringMaintenance(
        $src,$coord,$provided,$vaultCopy['archive'],$backupKey,86400,$pdo
    );
    $refuse=static function(callable $call,string $label):void{
        $denied=false;try{$call();}catch(RuntimeException){$denied=true;}
        verifyRecovery($denied,$label);
    };
    try{
        $refuse(static fn()=>$review($token),'Owned lease alone cannot authorize maintenance backup review');
        \AdultCore\Release\SourceUpdateMaintenance::begin($src,$coord,$token);
        try{
            $refuse(static fn()=>$review(str_repeat('0',64)),'Wrong maintenance token refused');
            $held=\AdultCore\Database\ProvisioningLock::acquire($pdo);
            try{$refuse(static fn()=>$review($token),'Busy database mutex refuses coordinated backup scan');$held->assertHeld();}
            finally{$held->release();}
            $evidence=$review($token);
            verifyRecovery($evidence['signed_source_maintenance_owner_verified']===true
                &&$evidence['cooperating_database_lock_held_at_scan']===true
                &&$evidence['archived_migration_ledger_matches_at_scan']===true
                &&$evidence['production_ready']===false
                &&$evidence['database_writers_quiesced']===false,
                'Coordinated encrypted backup comparison proves limited maintenance evidence only');
            $held=\AdultCore\Database\ProvisioningLock::acquire($pdo);$held->release();
            verifyRecovery((new InstallationGate($src))->status()===InstallationGate::SOURCE_UPDATE_MAINTENANCE,
                'Read-only review preserves the owned site maintenance marker');
        }finally{\AdultCore\Release\SourceUpdateMaintenance::end($src,$coord,$token);}
    }finally{\AdultCore\Release\SourceOperationLease::release($src,$coord,$token);}

    verifyRecovery($matchingBackup['archived_migration_ledger_matches_at_scan']===true
        &&$matchingBackup['archived_table_inventory_matches_at_scan']===true
        &&$matchingBackup['database_writers_quiesced']===false
        &&$matchingBackup['source_activation_authorized']===false,
        'Real encrypted vault backup matches current migration and table inventories without authorizing updates');
    $pdo->exec("INSERT INTO ac_schema_migrations(version,applied_at) VALUES ('m999_disposable_recovery_test',UTC_TIMESTAMP())");
    try {
        $refused=false;
        try { $compareRecovery(); } catch (RuntimeException $e) {
            $refused=str_contains($e->getMessage(),'differs from installed database');
        }
        verifyRecovery($refused,'Archive predating a migration ledger change is refused');
    } finally {
        $pdo->exec("DELETE FROM ac_schema_migrations WHERE version='m999_disposable_recovery_test'");
    }
    verifyRecovery($compareRecovery()['archived_migration_ledger_matches_at_scan']===true,
        'Restoring disposable migration ledger restores backup evidence');
    try{(new SiteBackup($src))->create(Connection::open($src),$archive,$backupKey);throw new RuntimeException('Archive overwrite accepted');}
    catch(RuntimeException $e){if($e->getMessage()==='Archive overwrite accepted')throw $e;}
    verifyRecovery(is_file($archive)&&hash_file('sha256',$archive)===$originalArchiveHash,'Refused overwrite must preserve original backup byte-for-byte');
    $rejectManual(true,false);
    verifyRecovery(hash_file('sha256',$archive)===$originalArchiveHash
        && !file_exists($src.'/storage/.backup-maintenance'),
        'Coordinated manual backup refuses existing archive without changing site or bytes');
    // Execute the real scheduled CLI against this disposable installed root.
    // Only its autoloader is forwarded to the checked-out source tree.
    mkdir($src.'/scripts',0700);
    copy(dirname(__DIR__).'/scripts/backup-job.php',$src.'/scripts/backup-job.php');
    $scheduledStage=$base.'/scheduled-stage';
    $scheduledVault=$base.'/scheduled-vault';
    mkdir($scheduledStage,0700);mkdir($scheduledVault,0700);
    $runScheduled=static function(bool $paused,bool $proStopped)use(
        $src,$scheduledStage,$scheduledVault,$backupKey
    ):array{
        $env=array_merge(getenv(),[
            'AC_BACKUP_KEY'=>$backupKey,
            'AC_BACKUP_WRITES_PAUSED'=>$paused?'YES':'NO',
            'AC_PRO_JOBS_STOPPED'=>$proStopped?'YES':'NO',
        ]);
        $pipes=[];
        $process=proc_open([PHP_BINARY,$src.'/scripts/backup-job.php',$scheduledStage,$scheduledVault,'2'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        if(!is_resource($process))throw new RuntimeException('Cannot launch disposable scheduled backup CLI.');
        fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);
        $stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
        return [proc_close($process),$stdout,$stderr];
    };
    $rejectScheduled=static function(bool $paused,bool $proStopped)use(
        $runScheduled,$src,$scheduledStage,$scheduledVault
    ):void{
        [$exit,$stdout,$stderr]=$runScheduled($paused,$proStopped);
        verifyRecovery($exit!==0&&!str_contains($stdout,'backup complete')
            &&!(glob($scheduledStage.'/*.acfull')?:[])
            &&!(glob($scheduledVault.'/*.acfull')?:[])
            &&!file_exists($src.'/storage/.backup-maintenance')
            &&!file_exists($src.'/storage/.backup-job.lock'),
            'Refused scheduled backup does not publish archives or leave owned lock');
    };
    $rejectScheduled(false,false);
    $dbBusy=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    try{$rejectScheduled(true,false);$dbBusy->assertHeld();}finally{$dbBusy->release();}
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try{$rejectScheduled(true,true);}
    finally{$pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");}
    file_put_contents($src.'/storage/install-state.json',
        \AdultCore\Installer\InstallationState::encode('pro',$appKey));
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try{$rejectScheduled(true,false);}
    finally{
        $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
        file_put_contents($src.'/storage/install-state.json',$originalState);
    }
    [$scheduledExit,$scheduledOut,$scheduledErr]=$runScheduled(true,false);
    $staged=glob($scheduledStage.'/*.acfull')?:[];
    $shipped=glob($scheduledVault.'/*.acfull')?:[];
    verifyRecovery($scheduledExit===0&&count($staged)===1&&count($shipped)===1
        &&str_contains($scheduledOut,'Encrypted lite backup complete')
        &&!str_contains($scheduledOut,$backupKey)
        &&!str_contains($scheduledOut,$appKey)
        &&!file_exists($src.'/storage/.backup-maintenance')
        &&!file_exists($src.'/storage/.backup-job.lock'),
        'Real scheduled CLI creates and ships one verified backup without leaking credentials');
    $scheduledReport=(new BackupVerifier())->verify($shipped[0],$backupKey,$appKey);
    verifyRecovery($scheduledReport['sha256']===hash_file('sha256',$staged[0])
        &&$scheduledReport['edition']==='lite','Scheduled vault contains the exact installed-site archive');

    copy(dirname(__DIR__).'/scripts/backup-db.php',$src.'/scripts/backup-db.php');
    $snapshot=$base.'/small-db.acbak';
    $runSmall=static function(string $destination,bool $paused,bool $stopped)use($src,$backupKey):array{
        $env=array_merge(getenv(),[
            'AC_BACKUP_KEY'=>$backupKey,'AC_BACKUP_WRITES_PAUSED'=>$paused?'YES':'NO',
            'AC_PRO_JOBS_STOPPED'=>$stopped?'YES':'NO',
        ]);
        $pipes=[];
        $proc=proc_open([PHP_BINARY,$src.'/scripts/backup-db.php',$destination],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);
        if(!is_resource($proc))throw new RuntimeException('Cannot launch disposable small snapshot CLI.');
        fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);
        $stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
        return [proc_close($proc),$stdout,$stderr];
    };
    $rejectSmall=static function(string $destination,bool $paused,bool $stopped)use($runSmall,$src):void{
        [$code,$out,$err]=$runSmall($destination,$paused,$stopped);
        verifyRecovery($code!==0&&!str_contains($out,'written and verified')
            &&!file_exists($destination)&&!file_exists($src.'/storage/.backup-maintenance'),
            'Refused small SQL snapshot leaves no output or owned marker');
    };
    $rejectSmall($snapshot,false,false);
    $dbBusy=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    try{$rejectSmall($snapshot,true,false);$dbBusy->assertHeld();}finally{$dbBusy->release();}
    $rejectSmall($src.'/inside.acbak',true,false);
    $guard=SourceHttpRequestLock::enter($src);
    try{$rejectSmall($snapshot,true,false);}finally{fclose($guard);}
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try{$rejectSmall($snapshot,true,true);}
    finally{$pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");}
    file_put_contents($src.'/storage/install-state.json',
        \AdultCore\Installer\InstallationState::encode('pro',$appKey));
    $pdo->exec("UPDATE ac_installations SET edition='pro' WHERE id=1");
    try{$rejectSmall($snapshot,true,false);}
    finally{
        $pdo->exec("UPDATE ac_installations SET edition='lite' WHERE id=1");
        file_put_contents($src.'/storage/install-state.json',$originalState);
    }
    $pdo->exec('CREATE VIEW ac_snapshot_bad_view AS SELECT id FROM ac_users');
    try{$rejectSmall($snapshot,true,false);}
    finally{$pdo->exec('DROP VIEW ac_snapshot_bad_view');}
    [$snapshotCode,$snapshotOut,$snapshotErr]=$runSmall($snapshot,true,false);
    verifyRecovery($snapshotCode===0&&is_file($snapshot)
        &&(fileperms($snapshot)&0077)===0
        &&str_contains($snapshotOut,'written and verified')
        &&!str_contains($snapshotOut,$backupKey)
        &&!file_exists($src.'/storage/.backup-maintenance'),
        'Small SQL diagnostic CLI produces verified private output and clears own marker');
    $snapshotData=json_decode(\AdultCore\Backup\EncryptedSnapshot::open(
        file_get_contents($snapshot),$backupKey),true,32,JSON_THROW_ON_ERROR);
    verifyRecovery($snapshotData['version']===1
        &&count($snapshotData['tables']['ac_users'])===2
        &&$snapshotData['tables']['ac_installations'][0]['edition']==='lite',
        'Read-only diagnostic contains actual installed SQL rows in unchanged version-one format');
    $smallHash=hash_file('sha256',$snapshot);
    [$overwriteCode]=$runSmall($snapshot,true,false);
    verifyRecovery($overwriteCode!==0&&hash_file('sha256',$snapshot)===$smallHash,
        'Small snapshot refuses overwrite byte-for-byte');

    removeDisposableTables($pdo);Schema::assertFresh($pdo);
    testRoot($dst);
    copy($src.'/config/database.php',$dst.'/config/database.php');
    $recovery=new SiteBackup($dst);
    $held=\AdultCore\Database\ProvisioningLock::acquire($pdo);
    try{
        $blocked=false;
        try{$recovery->restore(Connection::open($dst),$archive,$backupKey);}
        catch(RuntimeException $error){$blocked=str_contains($error->getMessage(),'Another database provisioning operation');}
        verifyRecovery($blocked,'Restore from a different SQL session refuses provisioning contention');
        Schema::assertFresh($pdo);
        verifyRecovery(scandir($dst.'/storage')===['.','..','.gitkeep']
            &&!file_exists($dst.'/config/app-key.php'),'Contending restore does not stage files or publish a marker');
        $held->assertHeld();
    }finally{$held->release();}
    try{$recovery->restore(Connection::open($dst),$archive,bin2hex(random_bytes(32)));throw new RuntimeException('Wrong-key restore accepted');}
    catch(RuntimeException $e){if($e->getMessage()==='Wrong-key restore accepted')throw $e;}
    Schema::assertFresh($pdo);
    verifyRecovery(!file_exists($dst.'/storage/.backup-restore-pending'),'Wrong-key preflight does not write DB or lock target');
    $broken=$base.'/truncated.acfull';$bytes=file_get_contents($archive);
    file_put_contents($broken,substr($bytes,0,-100));
    try{$recovery->restore(Connection::open($dst),$broken,$backupKey);throw new RuntimeException('Truncated restore accepted');}
    catch(RuntimeException $e){if($e->getMessage()==='Truncated restore accepted')throw $e;}
    Schema::assertFresh($pdo);
    verifyRecovery(!file_exists($dst.'/storage/.backup-restore-pending'),'Corrupt preflight refuses before modifying DB');
    $restored=$recovery->restore(Connection::open($dst),$vaultCopy['archive'],$backupKey);
    verifyRecovery($restored===$stats,'Backup and restore counters agree');
    verifyRecovery((int)$pdo->query('SELECT COUNT(*) FROM ac_users')->fetchColumn()===2,'Original owner and member accounts retained');
    $afterMemberProfile=$pdo->query('SELECT user_id,display_name,revision
        FROM ac_member_profiles ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery(MemberProfileSchema::installed($pdo)
        && $afterMemberProfile===$beforeMemberProfile
        && (new MemberProfiles($pdo))->current($memberId)===[
            'display_name'=>'Recovered <Private Name> & Co','revision'=>2],
        'Encrypted full-site restore retains exact m22 private member display name and revision');
    $afterMemberAudit=$pdo->query('SELECT member_id,actor_id,old_status,new_status,reason
        FROM ac_member_status_actions ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery(MemberSafetySchema::installed($pdo)
        && $beforeMemberAudit===$afterMemberAudit
        && (new PasswordRecovery($pdo))->generation($memberId)===$beforeMemberGeneration
        && (new LocalMemberSafety($pdo))->member($ownerId,$memberId)['status']==='pending',
        'Encrypted backup preserves complete member safety audit, pending state and invalidated session epochs');
    verifyRecovery($pdo->query("SELECT title FROM ac_pages WHERE slug='home'")->fetchColumn()==='Recovered creator page','Creator page retained');
    verifyRecovery((new SiteIdentity($pdo))->current()===$beforeIdentityRecovery
        && SiteIdentitySchema::installed($pdo),
        'Encrypted restore retained exact local site name and revision without contacting licensing issuer');
    $afterPageRecovery=$pdo->query("SELECT id,slug,title,body,status,revision,show_in_menu,nav_position
        FROM ac_pages ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery($afterPageRecovery===$beforePageRecovery,
        'Encrypted restore preserves every published page revision and local navigation setting');
    $afterHistoryRecovery=$pdo->query('SELECT page_id,revision,slug,title,body,status,
        show_in_menu,nav_position FROM ac_page_history ORDER BY page_id,revision')
        ->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery($afterHistoryRecovery===$beforeHistoryRecovery
        && PageHistorySchema::installed($pdo),
        'Encrypted restore retains all private page snapshots, version markers and earlier draft text');
    $afterHighlightRecovery=$pdo->query('SELECT highlight_1_title,highlight_1_body,
        highlight_2_title,highlight_2_body,highlight_3_title,highlight_3_body
        FROM ac_design_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    verifyRecovery($afterHighlightRecovery===$beforeHighlightRecovery
        && HighlightSchema::installed($pdo),
        'Encrypted restore preserves customizable homepage card text and migration marker');
    verifyRecovery(\AdultCore\Design\VisualLayoutDrafts::installed($pdo)
        && (new \AdultCore\Design\VisualLayoutDrafts($pdo))->load()===$beforeLayoutRecovery,
        'Encrypted recovery retains the exact private layout document and revision');
    verifyRecovery(\AdultCore\Design\VisualLayoutPublication::installed($pdo)
        && (new \AdultCore\Design\VisualLayoutPublication($pdo))->snapshot()===$beforePublishedLayoutRecovery,
        'Encrypted recovery retains the published snapshot separately from the private draft');
    $restoredPageLayouts=new \AdultCore\Design\PageVisualLayouts($pdo);
    verifyRecovery(\AdultCore\Design\PageVisualLayouts::publicationInstalled($pdo)
        && $restoredPageLayouts->snapshot($layoutPage)===$beforePageVisualPublication
        && $restoredPageLayouts->load($layoutPage)===$beforePageVisualDraft,
        'Individual page private draft and public snapshot survive encrypted recovery separately');
    verifyRecovery(\AdultCore\Design\VisualSectionLibrary::installed($pdo)
        && (new \AdultCore\Design\VisualSectionLibrary($pdo))->all()===$beforeSectionRecovery,
        'Reusable private visual section library survives encrypted recovery');
    verifyRecovery(\AdultCore\Design\VisualLayoutHistory::installed($pdo)
        && (new \AdultCore\Design\VisualLayoutHistory($pdo))->all($layoutPage)===$beforeVisualHistory
        && array_map('intval',array_column($beforeVisualHistory,'revision'))===[4,3,2],
        'Private visual draft revision history survives encrypted recovery');
    verifyRecovery(\AdultCore\Design\GlobalVisualLayoutHistory::installed($pdo)
        &&(new \AdultCore\Design\GlobalVisualLayoutHistory($pdo))->all('header')===$beforeGlobalHistory
        &&array_map('intval',array_column($beforeGlobalHistory,'revision'))===[5,4,3],
        'Private shared-region revision history survives encrypted recovery');
    verifyRecovery(\AdultCore\Design\VisualPageTemplates::installed($pdo)
        &&(new \AdultCore\Design\VisualPageTemplates($pdo))->get($savedTemplateId)===$beforeTemplate,
        'Private full-layout template survives encrypted recovery');
    $restoredPalette=new \AdultCore\Design\GlobalColors($pdo);
    verifyRecovery($restoredPalette->load()===$beforePalette&&$restoredPalette->published()===$beforePublishedPalette,
        'Global palette preserves private and published snapshots after recovery');
    $restoredTextStyles=new \AdultCore\Design\GlobalTextStyles($pdo);
    verifyRecovery($restoredTextStyles->load()===$beforeTextStyles&&$restoredTextStyles->published()===$beforePublishedStyles,
        'Global text styles preserve separate draft and public snapshots after recovery');
    $restoredNavigation=new \AdultCore\Design\VisualNavigation($pdo);
    verifyRecovery(\AdultCore\Design\VisualNavigation::installed($pdo)
        &&\AdultCore\Design\GlobalNavigationSchema::installed($pdo)
        &&\AdultCore\Membership\PublicMembershipSchema::installed($pdo)
        &&\AdultCore\Website\PublicTeaserSchema::installed($pdo)
        &&\AdultCore\Website\PublicCatalogSchema::installed($pdo)
        &&\AdultCore\Website\PageSeoSchema::installed($pdo)
        &&$restoredNavigation->load()===$beforeNavigation
        &&$restoredNavigation->publishedMenu()===$beforeNavigationMenu
        &&$restoredNavigation->published()===$beforeNavigationPublished
        &&$restoredNavigation->history()===$beforeNavigationHistory
        &&($beforeNavigationMenu[0]['external_url']??null)==='https://support.example.test/recovery',
        'Global navigation draft, history, settings and immutable published menu survive encrypted recovery');
    verifyRecovery((new \AdultCore\Website\PageSeo($pdo))->state($ownerId,$homePageId)===$beforeSeoState,
        'Private page SEO draft and immutable published snapshot survive encrypted recovery');
    $afterCatalogRows=$pdo->query('SELECT section_key,revision,draft_json,published_revision,published_json,published_at
        FROM ac_public_catalogs ORDER BY section_key')->fetchAll(PDO::FETCH_ASSOC);
    $restoredCatalogs=new PublicCatalogs($dst,$pdo);$afterCatalogStates=[];
    foreach(PublicCatalogs::SECTIONS as $section)$afterCatalogStates[$section]=$restoredCatalogs->state($ownerId,$section);
    verifyRecovery($afterCatalogRows===$beforeCatalogRows
        &&$afterCatalogStates===$beforeCatalogStates
        &&file_get_contents($dst.'/storage/design-assets/'.$catalogFilename)===$catalogAsset,
        'Both catalog draft and published revisions, JSON and exact preview asset binding survive encrypted recovery');
    $restoredGlobalLayouts=new \AdultCore\Design\GlobalVisualLayouts($pdo);
    verifyRecovery(\AdultCore\Design\GlobalVisualLayouts::installed($pdo)
        &&$restoredGlobalLayouts->load('header')===$beforeGlobalDraft
        &&$restoredGlobalLayouts->snapshot('header')===$beforeGlobalPublication
        &&$restoredGlobalLayouts->load('footer')===$beforeGlobalFooter
        &&$restoredGlobalLayouts->snapshot('footer')===null,
        'Shared header and footer draft and publication snapshots survive encrypted recovery');
    $restoredPages=new PageRepository($pdo);
    verifyRecovery($restoredPages->published('backup-unlisted')!==null
        && !in_array('backup-unlisted',array_column($restoredPages->publishedMenu(),'slug'),true)
        && PageRevisionSchema::installed($pdo)
        && PageNavigationSchema::installed($pdo),
        'Recovered unlisted page remains public by URL but absent from menu with both migration markers');
    verifyRecovery($pdo->query('SELECT theme_key FROM ac_design_settings WHERE id=1')->fetchColumn()==='velvet-plum','Selected theme retained');
    $creatorAfterRecovery=(new LocalCreators($pdo))->privatePlansForOwner($ownerId,$creatorId);
    verifyRecovery($creatorAfterRecovery===$beforeCreatorRecovery,
        'All private local creator drafts, submitted/rejected/archived statuses, feedback and numeric audit are recovered exactly');
    $restoredFeedback=(new CreatorFeedbackHistory($pdo))->forOwner($ownerId,$creatorId);
    verifyRecovery($restoredFeedback===$beforeFeedback,
        'Both historical private review feedback decisions survive encrypted restore exactly');
    verifyRecovery((new EmailConfirmations($pdo))->verified($memberId)
        && (int)$pdo->query("SELECT COUNT(*) FROM ac_schema_migrations WHERE version IN ('m13_local_creator_workspace_v1','m14_creator_text_review_v1','m15_creator_feedback_history_v1','m23_creator_private_media_intake_v1','m24_creator_takedown_cases_v1','m25_signed_media_scan_publication_v1','m26_creator_private_video_intake_v1','m27_creator_video_job_claims_v1','m28_creator_video_processing_results_v1','m29_creator_video_scan_review_v1','m30_creator_video_delivery_registration_v1','m31_creator_evidence_retention_holds_v1','m32_creator_gallery_presentation_v1','m33_creator_takedown_notice_appeal_v1','m34_performer_consent_media_scope_v1','m35_verified_billing_lifecycle_v1','m36_staff_mfa_password_recovery_v1','m37_member_favorites_collections_v1','m38_member_viewing_history_v1','m39_member_onsite_notifications_v1','m40_theme_customization_persistence_v1','m41_content_scheduled_publication_v1','m42_global_navigation_builder_v1','m43_public_membership_snapshot_v1','m44_public_teaser_snapshots_v1','m45_public_catalog_snapshots_v1','m46_public_page_seo_v1','m47_design_image_retirement_journal_v1')")->fetchColumn()===28,
        'Local creator account confirmation and additive planning/media/takedown/scan migration markers survived restore');
    $afterMemberSaved=[
        'favorites'=>$pdo->query('SELECT user_id,content_id,created_at FROM ac_member_favorites ORDER BY user_id,content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'collections'=>$pdo->query('SELECT id,user_id,name,created_at,updated_at FROM ac_member_collections ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'items'=>$pdo->query('SELECT collection_id,content_id,created_at FROM ac_member_collection_items ORDER BY collection_id,content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'history_preferences'=>$pdo->query('SELECT user_id,history_enabled,updated_at FROM ac_member_viewing_preferences ORDER BY user_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'history'=>$pdo->query('SELECT user_id,content_id,viewed_at FROM ac_member_viewing_history ORDER BY user_id,content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'notification_preferences'=>$pdo->query('SELECT user_id,new_content_enabled,last_seen_event_id,revision,updated_at FROM ac_member_notification_preferences ORDER BY user_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'notification_events'=>$pdo->query('SELECT id,content_id,event_type,created_at FROM ac_member_content_events ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'theme_customizations'=>$pdo->query('SELECT theme_id,revision,draft_json,published_revision,published_json,updated_at FROM ac_theme_customizations ORDER BY theme_id')
            ->fetchAll(PDO::FETCH_ASSOC),
        'theme_customization_history'=>$pdo->query('SELECT theme_id,revision,customization_json,saved_at FROM ac_theme_customization_history ORDER BY theme_id,revision')
            ->fetchAll(PDO::FETCH_ASSOC),
        'content_schedules'=>$pdo->query('SELECT content_id,revision,status,scheduled_at,actor_id,expected_title_sha256,visibility,note,attempts,last_error,created_at,updated_at,completed_at FROM ac_content_schedules ORDER BY content_id')
            ->fetchAll(PDO::FETCH_ASSOC),
    ];
    verifyRecovery(MemberCollectionsSchema::installed($pdo)&&ViewingHistorySchema::installed($pdo)
        &&MemberNotificationSchema::installed($pdo)&&ThemeCustomizationSchema::installed($pdo)&&ContentScheduleSchema::installed($pdo)
        &&$afterMemberSaved===$beforeMemberSaved,
        'Private member state and theme customization drafts, history and publication snapshots survive encrypted recovery exactly');
    $restoredQueue=(new CreatorDraftReview($pdo))->queue($ownerId);
    $restoredQueueIds=array_map(static fn(array $row):int=>(int)$row['id'],$restoredQueue);sort($restoredQueueIds);
    $expectedQueueIds=[$submittedDraftId,$galleryDraftId];sort($expectedQueueIds);
    verifyRecovery($restoredQueueIds===$expectedQueueIds,
        'Private creator moderator queue is restored without public publication');
    $afterGalleryRevisions=$pdo->query("SELECT content_id,revision_number,actor_id,note,created_at
        FROM ac_creator_gallery_revisions WHERE content_id={$galleryContentId} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $afterGalleryItems=$pdo->query("SELECT i.media_id,i.display_position,i.cover_token,i.description
        FROM ac_creator_gallery_items i JOIN ac_creator_gallery_revisions r ON r.id=i.revision_id
        WHERE r.content_id={$galleryContentId} ORDER BY i.display_position")->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery($afterGalleryRevisions===$beforeGalleryRevisions
        &&$afterGalleryItems===$beforeGalleryItems
        &&(new CreatorGalleryPresentation($pdo))->requireCurrent($galleryContentId,$galleryMedia)[0]['is_cover']===true,
        'Complete ordered gallery presentation and selected cover survive encrypted recovery exactly');
    $afterConsentScopes=$pdo->query('SELECT receipt_id,performer_id,content_id,media_set_sha256,created_at
        FROM ac_performer_consent_scopes ORDER BY receipt_id')->fetchAll(PDO::FETCH_ASSOC);
    $afterVerificationReceipts=$pdo->query("SELECT provider,event_id,claim_type,subject_id,decision,
        reference_sha256,occurred_at,received_at FROM ac_verification_receipts ORDER BY id")
        ->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery($afterConsentScopes===$beforeConsentScopes
        &&$afterVerificationReceipts===$beforeVerificationReceipts
        &&PerformerConsentScope::performerCovered($pdo,$scopePerformer,$galleryContentId),
        'Exact-media performer consent scope and signed receipt survive encrypted recovery');
    $afterTakedownRecovery=$pdo->query('SELECT creator_draft_id,content_id,requester_id,
        status,active_token,reason,resolution_note,resolver_id,created_at,resolved_at
        FROM ac_creator_takedown_cases ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $afterTakedownNotices=$pdo->query('SELECT case_id,content_id,recipient_id,actor_id,outcome,summary,created_at
        FROM ac_creator_takedown_notices ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $afterTakedownAppeals=$pdo->query('SELECT notice_id,case_id,content_id,requester_id,status,active_token,
        statement,created_at,resolver_id,resolution_note,resolved_at FROM ac_creator_takedown_appeals ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    $afterTakedownAudit=$pdo->query("SELECT content_id,actor_id,action,note,created_at
        FROM ac_moderation_actions WHERE content_id={$takedownContentId} ORDER BY id")
        ->fetchAll(PDO::FETCH_ASSOC);
    $afterEvidenceHolds=$pdo->query('SELECT content_id,placed_by,status,active_token,reason,
        created_at,released_by,release_note,released_at FROM ac_creator_evidence_holds ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery($afterTakedownRecovery===$beforeTakedownRecovery
        && $afterTakedownNotices===$beforeTakedownNotices
        && $afterTakedownAppeals===$beforeTakedownAppeals
        && $afterTakedownAudit===$beforeTakedownAudit
        && $pdo->query("SELECT status FROM ac_content WHERE id={$takedownContentId}")->fetchColumn()==='quarantined'
        && (int)$pdo->query("SELECT COUNT(*) FROM ac_content WHERE status='published'")->fetchColumn()===0,
        'Encrypted restore preserves retained creator takedown, notice, appeal, audit and quarantine without publication');
    verifyRecovery($afterEvidenceHolds===$beforeEvidenceHolds
        && (int)$pdo->query("SELECT COUNT(*) FROM ac_creator_evidence_holds
            WHERE id={$evidenceHoldId} AND status='active' AND active_token=1")->fetchColumn()===1
        && (new CreatorEvidenceRetention($pdo))->assessment($takedownContentId)['erasure_permitted']===false,
        'Encrypted restore preserves the active evidence hold without authorizing erasure');
    $afterVideoRecovery=$pdo->query('SELECT creator_draft_id,content_id,input_key,input_sha256,
        input_bytes,status,review_note,reviewer_id,created_at,reviewed_at
        FROM ac_creator_video_inputs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $afterVideoJobRecovery=$pdo->query('SELECT video_input_id,input_key,input_sha256,input_bytes,status,
        attempts,claim_token_sha256,queued_by,queued_at,claimed_at,failed_at,failure_note
        FROM ac_creator_video_jobs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $afterVideoAttemptRecovery=$pdo->query('SELECT job_id,attempt_number,input_sha256,input_bytes,
        normalized_key,thumbnail_key,hls_bundle_key,status,manifest_json,manifest_sha256,manifest_mac,
        started_at,staged_at,failed_at,failure_note FROM ac_creator_video_job_attempts ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);
    verifyRecovery($afterVideoRecovery===$beforeVideoRecovery
        && $afterVideoJobRecovery===$beforeVideoJobRecovery
        && $afterVideoAttemptRecovery===$beforeVideoAttemptRecovery
        && (int)$pdo->query("SELECT COUNT(*) FROM ac_media WHERE content_id={$takedownContentId}")->fetchColumn()===0
        && hash_file('sha256',$dst.'/storage/pro-video-work/'.str_repeat('a',40).'.mp4')
            ===hash('sha256',$videoRecoveryBytes),
        'Retained authorized video input and processing claim survive encrypted recovery without becoming delivery media');
    verifyRecovery($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()==='lite','Edition retained');
    verifyRecovery($pdo->query("SELECT password_hash FROM ac_users WHERE email='owner@example.test'")->fetchColumn()===$originalMfaHash,'Password hash retained');
    verifyRecovery(file_get_contents($dst.'/storage/design-assets/creator.png')===$asset,'Design images recover byte-identically');
    $recoveredRetirement = new DesignImageRetirement($pdo, $dst);
    DesignImageRetirementJournalSchema::verifyForward($pdo);
    verifyRecovery($readRetirementRows() === $beforeRetirementRows
        && (new DesignRepository($pdo))->asset($retiredId) === null
        && file_get_contents($dst . $retiredPath) === $catalogAsset
        && $recoveredRetirement->inspectRecovery($retiredId)['status'] === 'retired_bytes_retained',
        'Encrypted recovery preserves numbered cycles and exact private bytes without reactivating the retired image');
    try {
        $recoveredRetirement->restore($retiredId, 1);
        throw new RuntimeException('Stale retirement replay unexpectedly succeeded.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'stale or already restored')) throw $error;
    }
    $restoredImage = $recoveredRetirement->restore($retiredId, 2);
    verifyRecovery($restoredImage === ['asset_id' => $retiredId, 'status' => 'restored_private', 'public_ok' => false]
        && $recoveredRetirement->inspectRecovery($retiredId)['status'] === 'active_matches_record',
        'Only the unresolved recovered cycle can restore the original identity with private approval');
    verifyRecovery(hash_file('sha256',$src.'/storage/private-media/private.dat')===hash_file('sha256',$dst.'/storage/private-media/private.dat'),'Private content recovered byte-identically');
    verifyRecovery(file_get_contents($dst.'/storage/install-state.json')===$originalState,'Signed installation state retained');
    verifyRecovery(!is_dir($dst.'/storage/sessions')&&!file_exists($dst.'/storage/.admin-login-ip-abc'),'No sessions or rate counters restored');
    verifyRecovery((new InstallationGate($dst))->status()===InstallationGate::CLEANUP_REQUIRED,'Manual installer deletion still required after restore');
    verifyRecovery(!is_file($dst.'/storage/.backup-restore-pending'),'Recovery marker only clears upon success');
    verifyRecovery(is_file($dst.'/config/database.php'),'Provided target DB config remains intact');
    try{$recovery->restore(Connection::open($dst),$archive,$backupKey);throw new RuntimeException('Restore overwrote existing site');}
    catch(RuntimeException $e){if($e->getMessage()==='Restore overwrote existing site')throw $e;}
    $check++;
    // A second fully authenticated archive can have identical plaintext
    // records but different encrypted bytes. Simulate replacement precisely
    // after restore preflight, before the database row-import pass.
    removeDisposableTables($pdo);Schema::assertFresh($pdo);
    $swapTarget=$base.'/swap-target';testRoot($swapTarget);
    copy($src.'/config/database.php',$swapTarget.'/config/database.php');
    $swapSource=$base.'/swap-source.acfull';
    $swapReplacement=$base.'/swap-replacement.acfull';
    copy($archive,$swapSource);
    chmod($swapSource,0600); // Ensure swap regression reaches authenticated re-read.
    StreamArchive::write($swapReplacement,$backupKey,
        static function(callable $emit)use($archive,$backupKey):void{
            StreamArchive::read($archive,$backupKey,$emit);
        });
    verifyRecovery(hash_file('sha256',$swapSource)!==hash_file('sha256',$swapReplacement),
        'Replacement test uses separately encrypted, individually authenticated archive bytes');
    $swapPdo=new class(
        "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4",$user,$pass,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]
    ) extends PDO {
        public string $source='';
        public string $replacement='';
        public bool $swapped=false;
        public function exec(string $statement): int|false {
            if(!$this->swapped&&$statement==='SET FOREIGN_KEY_CHECKS=0'){
                if(!rename($this->replacement,$this->source))
                    throw new RuntimeException('Unable to substitute disposable archive.');
                $this->swapped=true;
            }
            return parent::exec($statement);
        }
    };
    $swapPdo->source=$swapSource;$swapPdo->replacement=$swapReplacement;
    $refusedSwap=false;
    try{
        (new SiteBackup($swapTarget))->restore($swapPdo,$swapSource,$backupKey);
    }catch(RuntimeException $error){
        $refusedSwap=$error->getMessage()==='Recovery archive changed between preflight and row import.';
    }
    verifyRecovery($swapPdo->swapped&&$refusedSwap,
        'Restore refuses a fully authenticated substitute between preflight and row import');
    verifyRecovery((new InstallationGate($swapTarget))->status()===InstallationGate::BACKUP_RESTORE_PENDING
        &&!file_exists($swapTarget.'/storage/install-state.json')
        &&!file_exists($swapTarget.'/config/app-key.php')
        &&(int)$pdo->query('SELECT COUNT(*) FROM ac_users')->fetchColumn()===0,
        'Changed archive rolls back imported rows, publishes no private files and leaves fail-closed DDL recovery marker');
    echo "Passed $check real MySQL encrypted full-site recovery checks.\n";
}finally{
    removeDisposableTables($pdo);
    removeTree($base);
}
