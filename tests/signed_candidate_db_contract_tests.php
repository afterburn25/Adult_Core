<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Release\SignedCandidateDbContract;
use AdultCore\Release\SignedMigrationRegistry;
use AdultCore\Release\SourceArchive;

if(!class_exists(ZipArchive::class)){
    throw new RuntimeException('Signed DB contract tests require ext-zip.');
}
$passed=0;
$check=static function(bool $ok,string $name)use(&$passed):void{
    if(!$ok)throw new RuntimeException('Signed DB contract review: '.$name);
    ++$passed;
};
$reject=static function(callable $fn,string $name)use($check):void{
    try{$fn();}catch(RuntimeException){$check(true,$name);return;}
    $check(false,$name);
};
$cleanup=static function(string $path)use(&$cleanup):void{
    if(is_file($path)||is_link($path)){unlink($path);return;}
    if(!is_dir($path))return;
    foreach(scandir($path)?:[] as $entry)
        if($entry!=='.'&&$entry!=='..')$cleanup($path.'/'.$entry);
    rmdir($path);
};
$repo=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/ac-signed-db-review-'.bin2hex(random_bytes(8));
mkdir($tmp,0700);
try{
    $keys=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,
        'private_key_bits'=>2048]);
    if($keys===false)throw new RuntimeException('Cannot create disposable signing key.');
    $pub=openssl_pkey_get_details($keys)['key'];
    $sign=static function(string $raw)use($keys):string{
        if(!openssl_sign($raw,$sig,$keys,OPENSSL_ALGO_SHA256))
            throw new RuntimeException('Cannot sign disposable release.');
        return base64_encode($sig);
    };
    $contract=static function(int $revision,array $migrations=[]):string{
        return json_encode(['format'=>'adult-core-db-contract-v1',
            'family'=>'adult-core-mysql','revision'=>$revision,
            'declared_migrations'=>$migrations],
            JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    };
    $migrationSource="<?php\n\ndeclare(strict_types=1);\n\nnamespace AdultCore\\Fixture;\n\nfinal class AddArchiveMigration\n{\n    public static function migrate(\\PDO \$pdo): void {}\n    public static function verifyForward(\\PDO \$pdo): void {}\n    public static function rollback(\\PDO \$pdo): void {}\n    public static function verifyRollback(\\PDO \$pdo): void {}\n}\n";
    $registry=static function(string $id,string $source) : string {
        return json_encode([
            'format'=>'adult-core-migration-registry-v1',
            'migrations'=>[[
                'id'=>$id,
                'path'=>'src/Fixture/AddArchiveMigration.php',
                'class'=>'AdultCore\\Fixture\\AddArchiveMigration',
                'sha256'=>hash('sha256',$source),
                'forward'=>'migrate',
                'verify_forward'=>'verifyForward',
                'rollback'=>'rollback',
                'verify_rollback'=>'verifyRollback',
            ]],
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    };
    $baseFiles=[
        'VERSION'=>"0.8.12-dev\n",
        'public/index.php'=>'<?php echo "fixture";',
        'public/.htaccess'=>'Options -Indexes',
        'install/index.php'=>'<?php echo "fixture installer";',
        'config/editions/lite.json'=>'{"edition":"lite"}',
        'config/editions/pro.json'=>'{"edition":"pro"}',
        'src/Support/Autoload.php'=>'<?php // autoload fixture',
        SignedCandidateDbContract::CONTRACT_PATH=>$contract(1),
        'public/assets/fixture.css'=>'body{padding:0}',
    ];
    $newFiles=$baseFiles;
    $newFiles['VERSION']="0.8.13-dev\n";
    $newFiles['public/assets/fixture.css']='body{padding:1px}';
    $writeZip=static function(string $path,array $contents):void{
        $zip=new ZipArchive();
        if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)
            throw new RuntimeException('Cannot create source archive.');
        foreach($contents as $name=>$contentsText){
            if(!$zip->addFromString($name,$contentsText))
                throw new RuntimeException('Cannot create archive entry.');
            $zip->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100644<<16);
        }
        $zip->close();
    };
    $oldZip=$tmp.'/baseline.zip';$newZip=$tmp.'/candidate.zip';
    $writeZip($oldZip,$baseFiles);
    $writeZip($newZip,$newFiles);
    $oldManifest=SourceArchive::manifestJson($oldZip);
    $oldSignature=$sign($oldManifest);
    $newManifest=SourceArchive::manifestJson($newZip);
    $newSignature=$sign($newManifest);
    $inspect=static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$newManifest,$newSignature,$pub
    );
    $plan=$inspect();
    $check($plan['both_source_archives_authenticated']===true
        &&$plan['baseline_version']==='0.8.12-dev'
        &&$plan['candidate_version']==='0.8.13-dev'
        &&$plan['declared_database_contract_changed']===false
        &&$plan['manual_database_compatibility_review_required']===false,
        'Signed CSS-only candidate preserves unchanged declared schema');
    $check($plan['source_activation_authorized']===false
        &&$plan['candidate_schema_compatibility_verified']===false
        &&$plan['migrations_executed']===false
        &&$plan['production_ready']===false,
        'Even CSS-only changes never become automatic database clearance');

    $cliInputs=[$oldZip,$tmp.'/old.manifest.json',$tmp.'/old.sig',
        $newZip,$tmp.'/new.manifest.json',$tmp.'/new.sig',$tmp.'/publisher.pem'];
    foreach([$tmp.'/old.manifest.json'=>$oldManifest,$tmp.'/old.sig'=>$oldSignature,
        $tmp.'/new.manifest.json'=>$newManifest,$tmp.'/new.sig'=>$newSignature,
        $tmp.'/publisher.pem'=>$pub] as $path=>$bytes)file_put_contents($path,$bytes);
    $cmd=implode(' ',array_map('escapeshellarg',
        array_merge([PHP_BINARY,$repo.'/scripts/review-candidate-schema.php'],$cliInputs)));
    $output=[];exec($cmd.' 2>&1',$output,$exit);
    $check($exit===0&&str_contains(implode("\n",$output),
        '"candidate_schema_compatibility_verified": false'),
        'Redacted CLI requires separately signed source inputs and denies readiness');

    $modified=$newFiles;
    $modified['src/Website/PageRepository.php']='<?php // new SQL-risk content';
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $report=SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub);
    $check($report['manual_database_compatibility_review_required']===true
        &&$report['db_sensitive_source_changes']===[]
        &&$report['changed_php_application_files_count']===1,
        'Any new PHP application code requires manual SQL compatibility review');

    // Public and installer PHP can execute SQL without a src/ change.
    foreach (['public/index.php', 'public/router.php', 'install/index.php'] as $entry) {
        $modified=$newFiles;
        $modified[$entry]='<?php // changed entry point';
        $writeZip($newZip,$modified);
        $signed=SourceArchive::manifestJson($newZip);
        $report=SignedCandidateDbContract::compare(
            $oldZip,$oldManifest,$oldSignature,
            $newZip,$signed,$sign($signed),$pub);
        $check($report['manual_database_compatibility_review_required']===true
            &&$report['changed_php_application_files_count']===1
            &&$report['source_activation_authorized']===false,
            'Changed or added entry point requires manual review: '.$entry);
    }

    $oldWithRouter=$baseFiles;
    $oldWithRouter['public/router.php']='<?php // old router';
    $writeZip($oldZip,$oldWithRouter);
    $oldRouterManifest=SourceArchive::manifestJson($oldZip);
    $writeZip($newZip,$newFiles);
    $signed=SourceArchive::manifestJson($newZip);
    $report=SignedCandidateDbContract::compare(
        $oldZip,$oldRouterManifest,$sign($oldRouterManifest),
        $newZip,$signed,$sign($signed),$pub);
    $check($report['manual_database_compatibility_review_required']===true
        &&$report['changed_php_application_files_count']===1,
        'Removing a public PHP router requires manual review');
    $writeZip($oldZip,$baseFiles);

    $modified=$newFiles;
    $modified['public/.htaccess']="Options -Indexes\nRewriteEngine On";
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $report=SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub);
    $check($report['manual_database_compatibility_review_required']===true
        &&in_array('public/.htaccess',$report['db_sensitive_source_changes'],true)
        &&$report['changed_php_application_files_count']===0,
        'Changed public routing configuration requires manual review');

    $modified=$newFiles;
    $modified['src/Website/PageSchema.php']='<?php // schema DDL may change';
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $report=SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub);
    $check(in_array('src/Website/PageSchema.php',
        $report['db_sensitive_source_changes'],true)
        &&$report['manual_database_compatibility_review_required']===true,
        'Signed new Schema.php implementation is surfaced for review');

    $modified=$newFiles;
    $modified[SignedCandidateDbContract::CONTRACT_PATH]=$contract(2,['add_archive_2026']);
    $modified['src/Fixture/AddArchiveMigration.php']=$migrationSource;
    $modified[SignedMigrationRegistry::REGISTRY_PATH]=$registry('add_archive_2026',$migrationSource);
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $report=SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub);
    $check($report['declared_database_contract_changed']===true
        &&$report['new_declared_migrations']===['add_archive_2026']
        &&$report['candidate_schema_revision']===2
        &&$report['migration_registry_authenticated']===true
        &&$report['migration_registry_bootstrapped']===true
        &&$report['candidate_migration_methods_verified']===true
        &&$report['candidate_migration_rollback_declared']===true
        &&$report['migration_execution_ready']===false
        &&$report['source_activation_authorized']===false,
        'New publisher-declared migration binds immutable forward and rollback methods without executing');

    $registryBaseline=$baseFiles;
    $registryBaseline[SignedCandidateDbContract::CONTRACT_PATH]=$contract(2,['add_archive_2026']);
    $registryBaseline['src/Fixture/AddArchiveMigration.php']=$migrationSource;
    $registryBaseline[SignedMigrationRegistry::REGISTRY_PATH]=$registry('add_archive_2026',$migrationSource);
    $registryCandidate=$registryBaseline;
    $registryCandidate['VERSION']="0.8.13-dev\n";
    $changedMigrationSource=$migrationSource."// forbidden historical rewrite\n";
    $registryCandidate['src/Fixture/AddArchiveMigration.php']=$changedMigrationSource;
    $registryCandidate[SignedMigrationRegistry::REGISTRY_PATH]=$registry(
        'add_archive_2026',$changedMigrationSource
    );
    $writeZip($oldZip,$registryBaseline);
    $writeZip($newZip,$registryCandidate);
    $registryOldManifest=SourceArchive::manifestJson($oldZip);
    $registryNewManifest=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$registryOldManifest,$sign($registryOldManifest),
        $newZip,$registryNewManifest,$sign($registryNewManifest),$pub),
        'Candidate cannot rewrite authenticated historical migration implementation bytes');
    $writeZip($oldZip,$baseFiles);
    $oldManifest=SourceArchive::manifestJson($oldZip);
    $oldSignature=$sign($oldManifest);

    $modified=$newFiles;
    $modified[SignedCandidateDbContract::CONTRACT_PATH]=$contract(2,['unbound_migration']);
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub),
        'New migration ID without signed implementation registry is refused');

    $modified['src/Fixture/AddArchiveMigration.php']=$migrationSource;
    $modified[SignedMigrationRegistry::REGISTRY_PATH]=$registry('unbound_migration',$migrationSource);
    $decoded=json_decode($modified[SignedMigrationRegistry::REGISTRY_PATH],true,16,JSON_THROW_ON_ERROR);
    $decoded['migrations'][0]['sha256']=str_repeat('0',64);
    $modified[SignedMigrationRegistry::REGISTRY_PATH]=json_encode(
        $decoded,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub),
        'Migration registry digest must match authenticated implementation source');

    $modified[SignedMigrationRegistry::REGISTRY_PATH]=$registry('unbound_migration',$migrationSource);
    $decoded=json_decode($modified[SignedMigrationRegistry::REGISTRY_PATH],true,16,JSON_THROW_ON_ERROR);
    $decoded['migrations'][0]['verify_rollback']=null;
    $modified[SignedMigrationRegistry::REGISTRY_PATH]=json_encode(
        $decoded,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub),
        'Candidate migration without rollback postcondition verifier is refused');

    $modified=$newFiles;
    $modified[SignedCandidateDbContract::CONTRACT_PATH]=$contract(1,['unexpected_new_migration']);
    $modified['src/Fixture/AddArchiveMigration.php']=$migrationSource;
    $modified[SignedMigrationRegistry::REGISTRY_PATH]=$registry('unexpected_new_migration',$migrationSource);
    $writeZip($newZip,$modified);
    $signed=SourceArchive::manifestJson($newZip);
    $report=SignedCandidateDbContract::compare(
        $oldZip,$oldManifest,$oldSignature,
        $newZip,$signed,$sign($signed),$pub);
    $check($report['declared_database_contract_changed']===true
        &&$report['manual_database_compatibility_review_required']===true,
        'Even an unbumped schema revision cannot conceal a new migration ID');

    // Test append-only migration history against an independently signed
    // baseline which already declares a prior version.
    $oldWithHistory=$baseFiles;
    $oldWithHistory[SignedCandidateDbContract::CONTRACT_PATH]=$contract(3,['start_2025']);
    $writeZip($oldZip,$oldWithHistory);
    $oldHistory=SourceArchive::manifestJson($oldZip);
    $oldHistorySignature=$sign($oldHistory);
    $modified=$newFiles;
    $modified[SignedCandidateDbContract::CONTRACT_PATH]=$contract(4,['rewritten_2025']);
    $writeZip($newZip,$modified);
    $nextHistory=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldHistory,$oldHistorySignature,
        $newZip,$nextHistory,$sign($nextHistory),$pub),
        'Signed candidate cannot rewrite an earlier declared migration ID');

    $modified[SignedCandidateDbContract::CONTRACT_PATH]=$contract(2,['start_2025']);
    $writeZip($newZip,$modified);
    $nextHistory=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldHistory,$oldHistorySignature,
        $newZip,$nextHistory,$sign($nextHistory),$pub),
        'Signed candidate cannot reduce the schema contract revision');

    $modified[SignedCandidateDbContract::CONTRACT_PATH]=$contract(4,['start_2025','start_2025']);
    $writeZip($newZip,$modified);
    $nextHistory=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldHistory,$oldHistorySignature,
        $newZip,$nextHistory,$sign($nextHistory),$pub),
        'Duplicate declared migration IDs refused');

    $modified=$newFiles;
    unset($modified[SignedCandidateDbContract::CONTRACT_PATH]);
    $writeZip($newZip,$modified);
    $nextManifest=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldHistory,$oldHistorySignature,
        $newZip,$nextManifest,$sign($nextManifest),$pub),
        'Missing signed candidate schema contract fails closed');

    $modified=$newFiles;
    $modified[SignedCandidateDbContract::CONTRACT_PATH]='{"format":"untrusted"}';
    $writeZip($newZip,$modified);
    $nextManifest=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,$oldHistory,$oldHistorySignature,
        $newZip,$nextManifest,$sign($nextManifest),$pub),
        'Unknown schema contract format refused');

    // Restore signed baseline and candidate and then alter one ZIP entry
    // WITHOUT updating the detached signed manifest.
    $writeZip($oldZip,$baseFiles);
    $writeZip($newZip,$newFiles);
    $original=SourceArchive::manifestJson($newZip);
    $sigOriginal=$sign($original);
    $tampered=$newFiles;
    $tampered[SignedCandidateDbContract::CONTRACT_PATH]=$contract(99,['evil_sql']);
    $writeZip($newZip,$tampered);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,SourceArchive::manifestJson($oldZip),$sign(SourceArchive::manifestJson($oldZip)),
        $newZip,$original,$sigOriginal,$pub),
        'Modified candidate ZIP contract rejected even with valid original detached signature');
    $writeZip($newZip,$newFiles);
    $signed=SourceArchive::manifestJson($newZip);
    $reject(static fn()=>SignedCandidateDbContract::compare(
        $oldZip,SourceArchive::manifestJson($oldZip),$sign(SourceArchive::manifestJson($oldZip)),
        $newZip,$signed,base64_encode(random_bytes(256)),$pub),
        'Forged candidate publisher signature refused');

    $realContract=json_decode((string)file_get_contents(
        $repo.'/src/Database/release-schema-contract.json'),true,16,JSON_THROW_ON_ERROR);
    $check($realContract===json_decode($contract(26,[
            'm23_creator_private_media_intake_v1',
            'm24_creator_takedown_cases_v1',
            'm25_signed_media_scan_publication_v1',
            'm26_creator_private_video_intake_v1',
            'm27_creator_video_job_claims_v1',
            'm28_creator_video_processing_results_v1',
            'm29_creator_video_scan_review_v1',
            'm30_creator_video_delivery_registration_v1',
            'm31_creator_evidence_retention_holds_v1',
            'm32_creator_gallery_presentation_v1',
            'm33_creator_takedown_notice_appeal_v1',
            'm34_performer_consent_media_scope_v1',
            'm35_verified_billing_lifecycle_v1',
            'm36_staff_mfa_password_recovery_v1',
            'm37_member_favorites_collections_v1',
            'm38_member_viewing_history_v1',
            'm39_member_onsite_notifications_v1',
            'm40_theme_customization_persistence_v1',
            'm41_content_scheduled_publication_v1',
            'm42_global_navigation_builder_v1',
            'm43_public_membership_snapshot_v1',
            'm44_public_teaser_snapshots_v1',
            'm45_public_catalog_snapshots_v1',
            'm46_public_page_seo_v1',
            'm47_design_image_retirement_journal_v1',
        ]),true),
        'Tests did not modify real source schema contract');
    $realRegistry=json_decode((string)file_get_contents(
        $repo.'/'.SignedMigrationRegistry::REGISTRY_PATH),true,16,JSON_THROW_ON_ERROR);
    $check(($realRegistry['format']??null)==='adult-core-migration-registry-v1'
        &&array_column($realRegistry['migrations']??[],'id')===$realContract['declared_migrations']
        &&array_reduce($realRegistry['migrations']??[],static fn(bool $valid,array $entry):bool=>
            $valid&&is_file($repo.'/'.$entry['path'])
            &&hash_equals($entry['sha256'],hash('sha256',str_replace(
                "\r\n","\n",(string)file_get_contents($repo.'/'.$entry['path'])
            )))
            &&$entry['forward']==='migrate',true),
        'Shipped migration registry order and immutable source hashes match contract');
    echo "Passed {$passed} signed database migration contract review tests.\n";
}finally{
    $cleanup($tmp);
}
