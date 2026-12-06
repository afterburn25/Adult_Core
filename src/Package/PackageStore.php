<?php

declare(strict_types=1);

namespace AdultCore\Package;

use AdultCore\Module\ModuleCompatibility;
use AdultCore\Licensing\CajunWebClient;
use AdultCore\Licensing\ModuleLicenseManager;
use AdultCore\Database\Connection;
use AdultCore\Theme\ThemeCustomizationCompatibility;
use AdultCore\Theme\ThemeCustomizationMutex;
use AdultCore\Theme\ThemePackageBlueprint;
use AdultCore\Theme\ProfessionalThemeCatalog;
use JsonException;
use PDO;
use RuntimeException;
use Throwable;

/** Private, lock-serialized package records; no module or theme code is executed. */
final class PackageStore
{
    private readonly string $directory;
    private readonly PackageVerifier $verifier;
    private readonly ModuleCompatibility $compatibility;
    private readonly ModuleLicenseManager $moduleLicenses;

    public function __construct(
        private readonly string $root,
        private readonly ?CajunWebClient $licenseClient = null,
        private readonly ?PDO $themeCustomizationPdo = null,
    )
    {
        $this->directory = $root . '/storage/packages';
        $this->verifier = new PackageVerifier($root . '/config/trusted-publishers');
        $this->compatibility = new ModuleCompatibility();
        $this->moduleLicenses = new ModuleLicenseManager($root,$licenseClient);
    }

    /** @param list<string> $capabilities */
    public function install(string $incomingZip, string $edition, array $capabilities): array
    {
        return $this->locked(function () use ($incomingZip, $edition, $capabilities): array {
            if (!is_file($incomingZip) || is_link($incomingZip)
                || (filesize($incomingZip) ?: 0) > PackageVerifier::MAX_ARCHIVE_BYTES) {
                throw new RuntimeException('The selected ZIP file is invalid or exceeds the upload limit.');
            }
            $temporaryZip = $this->directory . '/.upload-' . bin2hex(random_bytes(10)) . '.zip';
            if (!copy($incomingZip, $temporaryZip)) {
                throw new RuntimeException('Could not stage the uploaded package.');
            }
            chmod($temporaryZip, 0600);
            try {
                $package = $this->verifier->inspect($temporaryZip);
                $manifest = $package['manifest'];
                self::assertCatalogPublisher($manifest);
                $registry = $this->readRegistry();
                $type = $manifest['type'];
                $id = $manifest['id'];
                $category = $type === 'module' ? 'modules' : 'themes';
                $this->assertCompatible($manifest, $edition, $capabilities, $this->runtimeActiveModules($registry, $edition, $capabilities));
                $destination = $this->directory . '/' . $category . '/' . $id;
                if (isset($registry[$category][$id]) || file_exists($destination) || is_link($destination)) {
                    throw new RuntimeException('A package with this identifier is already installed. Updates are not supported yet.');
                }
                $transitionMutex=null;
                if ($type==='theme') {
                    $pdo=$this->themeCustomizationPdo();
                    $transitionMutex=ThemeCustomizationMutex::acquire($pdo,$id);
                }
                try {
                    if ($type==='theme') {
                        $blueprint=ThemePackageBlueprint::validatePackage($manifest,$package['files']);
                        $this->assertThemeCustomizationCompatible($id,$blueprint,$pdo);
                    }
                    $staged = $this->directory . '/.staging-' . bin2hex(random_bytes(12));
                    self::mkdirPrivate($staged);
                    try {
                        self::writePrivate($staged . '/package.json', $package['raw_manifest']);
                        self::writePrivate($staged . '/package.sig', $package['signature']);
                        self::mkdirPrivate($staged . '/payload');
                        foreach ($package['files'] as $path => $contents) {
                            $target = $staged . '/payload/' . $path;
                            self::mkdirPrivate(dirname($target));
                            self::writePrivate($target, $contents);
                        }
                        // Verify staged bytes against the trusted publisher before publication.
                        $verified = $this->verifier->verifyInstalled($staged);
                        if ($verified['id'] !== $id || $verified['type'] !== $type) {
                            throw new RuntimeException('Staged package identity mismatch.');
                        }
                        self::mkdirPrivate(dirname($destination));
                        if (!rename($staged, $destination)) {
                            throw new RuntimeException('Could not publish the installed package.');
                        }
                        try {
                            $registry[$category][$id] = [
                                'version' => $manifest['version'],
                                'publisher' => $manifest['publisher'],
                                'enabled' => false,
                                'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
                            ];
                            $this->writeRegistry($registry);
                        } catch (Throwable $e) {
                            self::removeDirectory($destination);
                            throw $e;
                        }
                    } finally {
                        if (is_dir($staged)) self::removeDirectory($staged);
                    }
                } finally {
                    if($transitionMutex!==null)$transitionMutex->release();
                }
                return $manifest;
            } finally {
                @unlink($temporaryZip);
            }
        });
    }

    /**
     * Read-only gate for a future signed data-only update workflow.
     * No files or registry entries are rewritten, and no code is executed.
     * Plans are advisory; a later updater MUST revalidate under lock.
     *
     * @param list<string> $capabilities
     * @return array{id:string,type:string,publisher:string,current_version:string,proposed_version:string}
     */
    public function previewUpdate(string $incomingZip, string $edition, array $capabilities): array
    {
        if (!is_file($incomingZip) || is_link($incomingZip)
            || !is_readable($incomingZip) || (filesize($incomingZip) ?: 0) > PackageVerifier::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('The proposed update ZIP is invalid.');
        }
        $candidatePackage = $this->verifier->inspect($incomingZip);
        return $this->readLocked(function()use($candidatePackage,$edition,$capabilities):array{
            $candidate=$candidatePackage['manifest'];$pdo=null;$mutex=null;
            if($candidate['type']==='theme'){
                $pdo=$this->themeCustomizationPdo();
                $mutex=ThemeCustomizationMutex::acquire($pdo,$candidate['id']);
            }
            try{return $this->previewInspectedUpdateLocked($candidatePackage,$edition,$capabilities,$pdo,$mutex);}
            finally{if($mutex!==null)$mutex->release();}
        });
    }

    /**
     * @param array{manifest:array<string,mixed>,files:array<string,string>} $candidatePackage
     * @param list<string> $capabilities
     * @return array{id:string,type:string,publisher:string,current_version:string,proposed_version:string}
     */
    private function previewInspectedUpdateLocked(
        array $candidatePackage,
        string $edition,
        array $capabilities,
        ?PDO $pdo=null,
        ?ThemeCustomizationMutex $mutex=null,
    ):array {
        $candidate = $candidatePackage['manifest'];
        self::assertCatalogPublisher($candidate);
        $type = $candidate['type'];
        $id = $candidate['id'];
        $category = self::category($type);
        $registry = $this->readRegistry();
        $installed = $registry[$category][$id] ?? null;
        if (!is_array($installed)) {
            throw new RuntimeException('Update target is not installed.');
        }
        if (($installed['enabled'] ?? false) === true
            || ($type === 'theme' && ($registry['selected_theme'] ?? null) === $id)) {
            throw new RuntimeException('Disable the installed package before inspecting an update.');
        }
        $current = $this->installedManifest($type, $id);
        self::assertCatalogPublisher($current);
        if ($candidate['publisher'] !== $current['publisher']
            || $candidate['publisher'] !== $installed['publisher']
            || ($candidate['license_sku'] ?? null) !== ($current['license_sku'] ?? null)) {
            throw new RuntimeException('Update must retain the signed publisher and paid-product identity.');
        }
        if (!is_string($installed['version'])
            || $installed['version'] !== $current['version']
            || version_compare($candidate['version'], $current['version'], '<=')) {
            throw new RuntimeException('Update must be a strictly newer signed version.');
        }
        $this->assertCompatible($candidate, $edition, $capabilities,
            $this->runtimeActiveModules($registry, $edition, $capabilities));
        $this->assertDependentVersions($registry,$candidate);
        if ($type === 'theme') {
            if($pdo===null||$mutex===null)throw new RuntimeException('Theme update mutex was not provided.');
            $mutex->assertHeld($pdo,$id);
            $blueprint = ThemePackageBlueprint::validatePackage($candidate, $candidatePackage['files']);
            $this->assertThemeCustomizationCompatible($id,$blueprint,$pdo);
        }
        return [
            'id' => $id, 'type' => $type, 'publisher' => $candidate['publisher'],
            'current_version' => $current['version'],
            'proposed_version' => $candidate['version'],
        ];
    }

    /** Browser upload paths are not necessarily named .zip; inspect a private copy. */
    public function previewUploadedUpdate(string $incomingZip,string $edition,array $capabilities): array
    {
        return $this->locked(function()use($incomingZip,$edition,$capabilities):array{
            if(!is_file($incomingZip)||is_link($incomingZip)||!is_readable($incomingZip)
                ||filesize($incomingZip)>PackageVerifier::MAX_ARCHIVE_BYTES){
                throw new RuntimeException('Invalid update ZIP.');
            }
            $zip=$this->directory.'/.upload-'.bin2hex(random_bytes(12)).'.zip';
            try{
                if(!copy($incomingZip,$zip)||!chmod($zip,0600))throw new RuntimeException('Cannot stage update preview.');
                $candidatePackage=$this->verifier->inspect($zip);$candidate=$candidatePackage['manifest'];
                $pdo=null;$mutex=null;
                if($candidate['type']==='theme'){
                    $pdo=$this->themeCustomizationPdo();
                    $mutex=ThemeCustomizationMutex::acquire($pdo,$candidate['id']);
                }
                try{$plan=$this->previewInspectedUpdateLocked($candidatePackage,$edition,$capabilities,$pdo,$mutex);}
                finally{if($mutex!==null)$mutex->release();}
                $hash=hash_file('sha256',$zip);
                if(!is_string($hash))throw new RuntimeException('Cannot identify preview archive.');
                return $plan+['archive_sha256'=>$hash];
            }finally{@unlink($zip);}
        });
    }

    /**
     * Apply a verified data-only replacement while disabled. Retain one
     * independently signed previous version until explicit rollback.
     * Never execute package code, migrations or network operations.
     */
    public function applyUpdate(string $incomingZip, string $edition, array $capabilities, ?array $expected = null): array
    {
        return $this->locked(function () use ($incomingZip,$edition,$capabilities,$expected): array {
            $zip=$this->directory.'/.upload-'.bin2hex(random_bytes(12)).'.zip';
            if (!is_file($incomingZip)||is_link($incomingZip)||filesize($incomingZip)>PackageVerifier::MAX_ARCHIVE_BYTES
                || !copy($incomingZip,$zip)) throw new RuntimeException('Could not stage update ZIP.');
            chmod($zip,0600);
            try {
                $package=$this->verifier->inspect($zip);
                $type=$package['manifest']['type'];$id=$package['manifest']['id'];
                $pdo=null;$transitionMutex=null;
                if($type==='theme'){
                    $pdo=$this->themeCustomizationPdo();
                    $transitionMutex=ThemeCustomizationMutex::acquire($pdo,$id);
                }
                try {
                    $plan=$this->previewInspectedUpdateLocked($package,$edition,$capabilities,$pdo,$transitionMutex);
                    if($expected!==null && $expected!==($plan+['archive_sha256'=>hash_file('sha256',$zip)])){
                        throw new RuntimeException('The uploaded ZIP or installed package changed since preview. Preview again.');
                    }
                    $category=self::category($type);$registry=$this->readRegistry();
                    $current=$this->directory.'/'.$category.'/'.$id;
                    $rollback=$this->directory.'/.previous-'.$category.'-'.$id;
                    $stage=$this->directory.'/.staging-'.bin2hex(random_bytes(12));
                    $pending=$this->directory.'/.package-update-pending';
                    if(file_exists($rollback)||is_link($rollback)) {
                        throw new RuntimeException('A previous version is retained; resolve its rollback before another update.');
                    }
                    self::mkdirPrivate($stage);
                    try {
                        self::writePrivate($stage.'/package.json',$package['raw_manifest']);
                        self::writePrivate($stage.'/package.sig',$package['signature']);
                        self::mkdirPrivate($stage.'/payload');
                        foreach($package['files'] as $path=>$bytes){
                            self::mkdirPrivate(dirname($stage.'/payload/'.$path));
                            self::writePrivate($stage.'/payload/'.$path,$bytes);
                        }
                        if($this->verifier->verifyInstalled($stage)!==$package['manifest']) {
                            throw new RuntimeException('Staged update identity mismatch.');
                        }
                        $migration=AdminInfoExtension::migrateSettings($this->installedManifest($type,$id),
                            $package['manifest'],hash_file('sha256',$current.'/package.json'),
                            hash('sha256',$package['raw_manifest']),$registry[$category][$id]);
                        // Persistent marker survives a crash; no registry reader or
                        // mutator can use a half-replaced package generation.
                        $this->writeUpdateJournal('apply',$type,$id,$current,$stage,
                            basename($stage),$plan['current_version'],$plan['proposed_version']);
                        if(!rename($current,$rollback)||!rename($stage,$current)) {
                            throw new RuntimeException('Package replacement interrupted; keep recovery files.');
                        }
                        $registry[$category][$id]['version']=$plan['proposed_version'];
                        unset($registry[$category][$id]['admin_info_grant'],$registry[$category][$id]['admin_info_settings'],$registry[$category][$id]['pro_guest_grant']);
                        if($migration!==null)$registry[$category][$id]['admin_info_settings']=$migration;
                        $this->writeRegistry($registry);
                        if(!unlink($pending)) throw new RuntimeException('Package recovery marker retained.');
                        return $plan+['previous_version_retained'=>true,'enabled'=>false];
                    } finally {
                        // Once a marker exists, preserve all recovery material.
                        if(!file_exists($pending)&&!is_link($pending)&&is_dir($stage))self::removeDirectory($stage);
                    }
                } finally {if($transitionMutex!==null)$transitionMutex->release();}
            } finally { @unlink($zip); }
        });
    }

    /**
     * Restore the previous independently signed version while disabled.
     * Requires the same publisher, SKU, current registry identity and
     * compatibility. This is not a generic executable rollback facility.
     */
    public function rollbackUpdate(string $type,string $id,string $edition,array $capabilities,?string $expectedCurrent=null,?string $expectedPrevious=null): void
    {
        $this->locked(function()use($type,$id,$edition,$capabilities,$expectedCurrent,$expectedPrevious):void{
            self::validateId($id);$category=self::category($type);
            $registry=$this->readRegistry();$entry=$registry[$category][$id]??null;
            if(!is_array($entry)||$entry['enabled']||($type==='theme'&&$registry['selected_theme']===$id)){
                throw new RuntimeException('Disable the package before rollback.');
            }
            $transitionMutex=null;
            if($type==='theme'){$pdo=$this->themeCustomizationPdo();$transitionMutex=ThemeCustomizationMutex::acquire($pdo,$id);}
            try {
                $current=$this->directory.'/'.$category.'/'.$id;
                $previous=$this->directory.'/.previous-'.$category.'-'.$id;
                $old=$this->verifier->verifyInstalled($previous);
                $new=$this->installedManifest($type,$id);
                self::assertCatalogPublisher($old);
                self::assertCatalogPublisher($new);
                if($old['id']!==$id||$old['type']!==$type||$old['publisher']!==$new['publisher']
                    ||$new['publisher']!==$entry['publisher']||$new['version']!==$entry['version']
                    ||($old['license_sku']??null)!==($new['license_sku']??null)
                    ||!version_compare($old['version'],$new['version'],'<')){
                    throw new RuntimeException('Previous signed version does not match rollback target.');
                }
                if(($expectedCurrent!==null&&$new['version']!==$expectedCurrent)
                    ||($expectedPrevious!==null&&$old['version']!==$expectedPrevious)){
                    throw new RuntimeException('Rollback versions changed. Reload the package manager.');
                }
                $this->assertCompatible($old,$edition,$capabilities,$this->runtimeActiveModules($registry,$edition,$capabilities));
                $this->assertDependentVersions($registry,$old);
                if ($type === 'theme') {
                    $this->assertThemeCustomizationCompatible(
                        $id,
                        $this->verifier->verifyInstalledTheme($previous)['blueprint'],
                        $pdo,
                    );
                }
                $pending=$this->directory.'/.package-update-pending';
                $retired=$this->directory.'/.retired-'.bin2hex(random_bytes(12));
                $this->writeUpdateJournal('rollback',$type,$id,$current,$previous,
                    basename($retired),$new['version'],$old['version']);
                if(!rename($current,$retired)||!rename($previous,$current)){
                    throw new RuntimeException('Package rollback interrupted; preserve recovery files.');
                }
                $registry[$category][$id]['version']=$old['version'];
                unset($registry[$category][$id]['admin_info_grant'],$registry[$category][$id]['admin_info_settings'],$registry[$category][$id]['pro_guest_grant']);
                $this->writeRegistry($registry);
                if(!unlink($pending))throw new RuntimeException('Package recovery marker retained.');
                self::removeDirectory($retired);
            } finally {if($transitionMutex!==null)$transitionMutex->release();}
        });
    }

    /** @param array<string,mixed> $targetBlueprint */
    private function assertThemeCustomizationCompatible(string $themeId, array $targetBlueprint,?PDO $pdo=null): void
    {
        ThemeCustomizationCompatibility::assertRetained(
            $pdo??$this->themeCustomizationPdo(),
            $themeId,
            $targetBlueprint,
        );
    }

    private function themeCustomizationPdo():PDO
    {return $this->themeCustomizationPdo ?? Connection::open($this->root);}

    private function writeUpdateJournal(string $operation,string $type,string $id,string $fromPath,
        string $toPath,string $slot,string $from,string $to): void
    {
        $fromHash=hash_file('sha256',$fromPath.'/package.json');
        $toHash=hash_file('sha256',$toPath.'/package.json');
        if(!is_string($fromHash)||!is_string($toHash))throw new RuntimeException('Cannot identify signed package generations.');
        $record=['schema'=>'package-transition-v2','operation'=>$operation,'type'=>$type,'id'=>$id,
            'from'=>$from,'to'=>$to,'slot'=>$slot,'from_sha256'=>$fromHash,'to_sha256'=>$toHash];
        self::writePrivate($this->directory.'/.package-update-pending',json_encode($record,JSON_THROW_ON_ERROR)."\n");
    }

    /**
     * Finish a recognized interrupted data-only rename transaction. Never
     * infer a generation from its directory name alone. The private journal
     * is operator-owned metadata, not a publisher signature.
     */
    public function recoverInterruptedUpdate(string $edition,array $capabilities): array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Package recovery is console-only.');
        $guard=\AdultCore\Release\SourceHttpRequestLock::exclusive($this->root);
        try {
            return $this->locked(function()use($edition,$capabilities):array{
                $pending=$this->directory.'/.package-update-pending';
                $bytes=\AdultCore\Release\SourceStageVerifier::inspectPrivateFile($pending,4096,true)['bytes'];
                $j=json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
                if(is_array($j)&&($j['schema']??null)==='package-removal-v1'){
                    return $this->finishRemoval($j);
                }
                if(!is_array($j)||array_keys($j)!==['schema','operation','type','id','from','to','slot','from_sha256','to_sha256']
                    ||count(array_filter($j,'is_string'))!==9||$j['schema']!=='package-transition-v2'
                    ||!in_array($j['operation'],['apply','rollback'],true)
                    ||!preg_match('/^\d+\.\d+\.\d+$/D',$j['from'])
                    ||!preg_match('/^\d+\.\d+\.\d+$/D',$j['to'])
                    ||!preg_match('/^[a-f0-9]{64}$/D',$j['from_sha256'])
                    ||!preg_match('/^[a-f0-9]{64}$/D',$j['to_sha256'])){
                    throw new RuntimeException('Unknown or corrupt package recovery journal.');
                }
                $apply=$j['operation']==='apply';
                if(!preg_match($apply?'/^\.staging-[a-f0-9]{24}$/D':'/^\.retired-[a-f0-9]{24}$/D',$j['slot'])
                    ||!version_compare($j['to'],$j['from'],$apply?'>':'<')){
                    throw new RuntimeException('Invalid package recovery transition.');
                }
                $type=$j['type'];$id=$j['id'];self::validateId($id);$category=self::category($type);
                $transitionMutex=null;
                if($type==='theme'){$pdo=$this->themeCustomizationPdo();$transitionMutex=ThemeCustomizationMutex::acquire($pdo,$id);}
                try {
                $parent=$this->directory.'/'.$category;
                if(is_link($parent)||!is_dir($parent))throw new RuntimeException('Unsafe package category.');
                $current=$parent.'/'.$id;
                $previous=$this->directory.'/.previous-'.$category.'-'.$id;
                $slot=$this->directory.'/'.$j['slot'];
                $destination=$apply?$previous:$slot; // from generation moves here
                $source=$apply?$slot:$previous; // to generation moves from here
                $registry=$this->readRegistry(true);
                $entry=$registry[$category][$id]??null;
                if(!is_array($entry)||$entry['enabled']||($type==='theme'&&$registry['selected_theme']===$id)
                    ||!in_array($entry['version'],[$j['from'],$j['to']],true)){
                    throw new RuntimeException('Registry no longer matches disabled recovery target.');
                }
                $present=static fn(string $p):bool=>file_exists($p)||is_link($p);
                $verify=function(string $path,string $generation)use($j,$entry,$type,$id):array{
                    if(is_link($path)||!is_dir($path))throw new RuntimeException('Unsafe recovery package directory.');
                    $manifest=$this->verifier->verifyInstalled($path);
                    $hash=\AdultCore\Release\SourceStageVerifier::inspectPrivateFile($path.'/package.json',32768)['sha256'];
                    if(!hash_equals($j[$generation.'_sha256'],$hash)||$manifest['id']!==$id
                        ||$manifest['type']!==$type||$manifest['publisher']!==$entry['publisher']
                        ||$manifest['version']!==$j[$generation]){
                        throw new RuntimeException('Signed recovery generation does not match journal.');
                    }
                    return $manifest;
                };
                $hasCurrent=$present($current);$hasDestination=$present($destination);$hasSource=$present($source);
                if($hasCurrent&&!$hasDestination&&$hasSource&&$entry['version']===$j['from']){
                    $old=$verify($current,'from');$new=$verify($source,'to');$phase='before_first_rename';
                }elseif(!$hasCurrent&&$hasDestination&&$hasSource&&$entry['version']===$j['from']){
                    $old=$verify($destination,'from');$new=$verify($source,'to');$phase='between_renames';
                }elseif($hasCurrent&&$hasDestination&&!$hasSource){
                    $old=$verify($destination,'from');$new=$verify($current,'to');$phase='after_second_rename';
                }else{
                    throw new RuntimeException('Ambiguous package recovery files; preserve all material.');
                }
                if(($old['license_sku']??null)!==($new['license_sku']??null)){
                    throw new RuntimeException('Recovery changes paid product identity.');
                }
                    if ($type === 'theme') {
                        $targetPath = $phase === 'after_second_rename' ? $current : $source;
                        $this->assertThemeCustomizationCompatible(
                            $id,
                            $this->verifier->verifyInstalledTheme($targetPath)['blueprint'],
                            $pdo,
                        );
                    }
                    $this->assertCompatible($new,$edition,$capabilities,$this->runtimeActiveModules($registry,$edition,$capabilities));
                    $this->assertDependentVersions($registry,$new);
                    $migration=null;
                    if($apply){
                        if($entry['version']===$j['from']){
                            $migration=AdminInfoExtension::migrateSettings($old,$new,$j['from_sha256'],$j['to_sha256'],$entry);
                        }elseif(isset($entry['admin_info_settings'])){
                            // The registry commit already happened. Validate rather
                            // than remigrate/reset the new generation on retry.
                            AdminInfoExtension::settingsState($new,$j['to_sha256'],$entry);
                            $migration=$entry['admin_info_settings'];
                        }
                    }
                    if($phase==='before_first_rename'&&!rename($current,$destination)){
                        throw new RuntimeException('Recovery first rename failed.');
                    }
                    if($phase!=='after_second_rename'&&!rename($source,$current)){
                        throw new RuntimeException('Recovery second rename failed.');
                    }
                    $verify($current,'to');$verify($destination,'from');
                    $registry[$category][$id]['version']=$j['to'];
                    unset($registry[$category][$id]['admin_info_grant'],$registry[$category][$id]['admin_info_settings'],$registry[$category][$id]['pro_guest_grant']);
                    if($migration!==null)$registry[$category][$id]['admin_info_settings']=$migration;
                    $this->writeRegistry($registry);
                    if(!unlink($pending))throw new RuntimeException('Recovery marker retained.');
                    // Preserve the retired rollback generation for operator review;
                    // do not delete evidence during interrupted recovery.
                    return ['operation'=>$j['operation'],'id'=>$id,'version'=>$j['to'],
                        'recovered_from'=>$phase,'enabled'=>false,'executed_code'=>false];
                } finally {if($transitionMutex!==null)$transitionMutex->release();}
            });
        }finally{fclose($guard);}
    }

    /** Release the rollback slot without deleting the previous signed bytes. */
    public function retirePrevious(string $type,string $id,string $currentVersion,string $previousVersion): void
    {
        $this->locked(function()use($type,$id,$currentVersion,$previousVersion):void{
            $registry=$this->readRegistry();
            $current=$this->disabledGeneration($registry,$type,$id,$currentVersion);
            $category=self::category($type);
            $previous=$this->directory.'/.previous-'.$category.'-'.$id;
            $old=$this->verifier->verifyInstalled($previous);
            if($old['type']!==$type||$old['id']!==$id||$old['publisher']!==$current['publisher']
                ||$old['version']!==$previousVersion||!version_compare($old['version'],$currentVersion,'<')
                ||($old['license_sku']??null)!==($current['license_sku']??null)){
                throw new RuntimeException('Previous package identity changed; reload package manager.');
            }
            $archive=$this->directory.'/.retired-'.bin2hex(random_bytes(12));
            if(file_exists($archive)||is_link($archive)||!rename($previous,$archive)){
                throw new RuntimeException('Could not archive the previous signed package.');
            }
        });
    }


    /**
     * List only retired/removed generations; never include live packages,
     * retained rollback slots, staging trees, or paid license records.
     * An archive is retained indefinitely unless the operator explicitly
     * confirms its exact slot and signed manifest digest.
     */
    public function archivedGenerations(): array
    {
        return $this->locked(function():array {
            $this->readRegistry();
            $items=[];
            foreach (new \FilesystemIterator($this->directory, \FilesystemIterator::SKIP_DOTS) as $entry) {
                $slot=$entry->getFilename();
                if (!preg_match('/^\.(retired|removed|purging)-[a-f0-9]{24}$/D',$slot)) continue;
                if (count($items)>=500) throw new RuntimeException('Archive inventory exceeds bounded review limit.');
                if (str_starts_with($slot,'.purging-')) {
                    $items[]=['slot'=>$slot,'status'=>'interrupted_purge_manual_review'];
                    continue;
                }
                try { $items[]=$this->archiveIdentity($slot)+['status'=>'verified']; }
                catch (RuntimeException) { $items[]=['slot'=>$slot,'status'=>'unverified_retain']; }
            }
            usort($items,static fn(array $a,array $b):int=>strcmp($a['slot'],$b['slot']));
            return $items;
        });
    }

    /**
     * Explicit operator retention action. Only a detached verified generation
     * may be deleted; no active registry or entitlement is changed.
     * If cleanup is interrupted, a .purging directory remains for review.
     */
    public function purgeArchivedGeneration(string $slot,string $manifestSha256): void
    {
        if (PHP_SAPI!=='cli') throw new RuntimeException('Archive purge is CLI-only.');
        if (!preg_match('/^\.(retired|removed)-[a-f0-9]{24}$/D',$slot)
            || !preg_match('/^[a-f0-9]{64}$/D',$manifestSha256)) {
            throw new RuntimeException('Invalid archive purge identity.');
        }
        $guard=\AdultCore\Release\SourceHttpRequestLock::exclusive($this->root);
        try {
            $this->locked(function()use($slot,$manifestSha256):void {
                $this->readRegistry();
                $identity=$this->archiveIdentity($slot);
                if (!hash_equals($identity['manifest_sha256'],$manifestSha256)) {
                    throw new RuntimeException('Archive identity changed; review retention inventory again.');
                }
                $path=$this->directory.'/'.$slot;
                $isolated=$this->directory.'/.purging-'.bin2hex(random_bytes(12));
                if (file_exists($isolated)||is_link($isolated)||!rename($path,$isolated)) {
                    throw new RuntimeException('Cannot isolate detached archive for purge.');
                }
                // Check the exact signed generation again before deleting.
                $verified=$this->archiveIdentity(basename($isolated),true);
                if (!hash_equals($manifestSha256,$verified['manifest_sha256'])) {
                    throw new RuntimeException('Isolated archive changed; retained for manual review.');
                }
                self::removeDirectory($isolated);
                clearstatcache(true,$isolated);
                if (file_exists($isolated)||is_link($isolated)) {
                    throw new RuntimeException('Archive purge incomplete; inspect isolated directory.');
                }
            });
        } finally { fclose($guard); }
    }

    private function archiveIdentity(string $slot,bool $isolated=false): array
    {
        $pattern=$isolated?'/^\.purging-[a-f0-9]{24}$/D':'/^\.(retired|removed)-[a-f0-9]{24}$/D';
        if (!preg_match($pattern,$slot)) throw new RuntimeException('Not a detached archive.');
        $path=$this->directory.'/'.$slot;
        if (!is_dir($path)||is_link($path)) throw new RuntimeException('Unsafe detached archive.');
        $iterator=new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path,\FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $entries=0;$bytes=0;
        foreach ($iterator as $entry) {
            if (++$entries>2000||$entry->isLink()) throw new RuntimeException('Unsafe archive inventory.');
            if ($entry->isDir()) continue;
            if (!$entry->isFile()||$entry->getSize()>PackageVerifier::MAX_ENTRY_BYTES) {
                throw new RuntimeException('Unsafe archive file.');
            }
            $stat=lstat($entry->getPathname());
            if (!is_array($stat)||$stat['nlink']!==1||($stat['mode']&0077)!==0) {
                throw new RuntimeException('Archive files must be private and independently linked.');
            }
            $bytes+=$entry->getSize();
            if ($bytes>20*1024*1024) throw new RuntimeException('Archive exceeds retention review limit.');
        }
        $manifest=$this->verifier->verifyInstalled($path);
        $digest=\AdultCore\Release\SourceStageVerifier::inspectPrivateFile($path.'/package.json',32768)['sha256'];
        return ['slot'=>$slot,'id'=>$manifest['id'],'type'=>$manifest['type'],
            'version'=>$manifest['version'],'publisher'=>$manifest['publisher'],
            'manifest_sha256'=>$digest,'bytes'=>$bytes];
    }

    /** Remove a disabled data-only package from the registry, retaining its bytes. */
    public function removePackage(string $type,string $id,string $version): void
    {
        $this->locked(function()use($type,$id,$version):void{
            self::validateId($id);self::category($type);
            $pdo=null;$transitionMutex=null;
            if($type==='theme'){
                $pdo=$this->themeCustomizationPdo();
                $transitionMutex=ThemeCustomizationMutex::acquire($pdo,$id);
            }
            try{
                $registry=$this->readRegistry();
                $manifest=$this->disabledGeneration($registry,$type,$id,$version);
                $category=self::category($type);
                $previous=$this->directory.'/.previous-'.$category.'-'.$id;
                if(file_exists($previous)||is_link($previous))throw new RuntimeException('Retire or restore the previous version first.');
                $this->assertNoDependents($registry,$type,$id);
                $path=$this->directory.'/'.$category.'/'.$id;
                $hash=hash_file('sha256',$path.'/package.json');
                if(!is_string($hash))throw new RuntimeException('Cannot identify removal generation.');
                $journal=['schema'=>'package-removal-v1','type'=>$type,'id'=>$id,'version'=>$version,
                    'publisher'=>$manifest['publisher'],'sha256'=>$hash,'slot'=>'.removed-'.bin2hex(random_bytes(12))];
                self::writePrivate($this->directory.'/.package-update-pending',json_encode($journal,JSON_THROW_ON_ERROR)."\n");
                $this->finishRemovalHeld($journal,$pdo,$transitionMutex);
            }finally{if($transitionMutex!==null)$transitionMutex->release();}
        });
    }

    private function disabledGeneration(array $registry,string $type,string $id,string $version): array
    {
        self::validateId($id);$category=self::category($type);
        $entry=$registry[$category][$id]??null;
        if(!is_array($entry)||$entry['enabled']||$entry['version']!==$version
            ||($type==='theme'&&$registry['selected_theme']===$id)
            ||is_link($this->directory.'/'.$category)){
            throw new RuntimeException('Disable the package and confirm the current version.');
        }
        $manifest=$this->installedManifest($type,$id);
        if($manifest['version']!==$version||$manifest['publisher']!==$entry['publisher']){
            throw new RuntimeException('Registered package identity differs from signed bytes.');
        }
        return $manifest;
    }

    private function assertNoDependents(array $registry,string $type,string $id): void
    {
        if($type!=='module')return;
        foreach(['module'=>'modules','theme'=>'themes'] as $otherType=>$category){
            foreach($registry[$category] as $otherId=>$entry){
                if($otherType===$type&&$otherId===$id)continue;
                $manifest=$this->installedManifest($otherType,$otherId);
                if($manifest['publisher']!==$entry['publisher']||$manifest['version']!==$entry['version']
                    ||in_array($id,$manifest['dependencies'],true)){
                    throw new RuntimeException('Remove dependent packages first or repair their signed identities.');
                }
            }
        }
    }

    /** Finish only the recognized signed removal; never delete archived data or license receipts. */
    private function finishRemoval(array $j): array
    {
        if(array_keys($j)!==['schema','type','id','version','publisher','sha256','slot']
            ||count(array_filter($j,'is_string'))!==7||$j['schema']!=='package-removal-v1'
            ||!preg_match('/^\.removed-[a-f0-9]{24}$/D',$j['slot'])
            ||!preg_match('/^[a-f0-9]{64}$/D',$j['sha256'])){
            throw new RuntimeException('Invalid removal journal.');
        }
        $type=$j['type'];$id=$j['id'];self::validateId($id);$category=self::category($type);
        $pdo=null;$transitionMutex=null;
        if($type==='theme'){
            $pdo=$this->themeCustomizationPdo();
            $transitionMutex=ThemeCustomizationMutex::acquire($pdo,$id);
        }
        try{return $this->finishRemovalHeld($j,$pdo,$transitionMutex);}
        finally{if($transitionMutex!==null)$transitionMutex->release();}
    }

    /** Finish a validated removal while the package lock and any required theme mutex are held. */
    private function finishRemovalHeld(array $j,?PDO $pdo,?ThemeCustomizationMutex $mutex):array
    {
        $type=$j['type'];$id=$j['id'];self::validateId($id);$category=self::category($type);
        if($type==='theme'){
            if($pdo===null||$mutex===null)throw new RuntimeException('Theme removal mutex was not provided.');
            $mutex->assertHeld($pdo,$id);
        }
        $parent=$this->directory.'/'.$category;
        if(is_link($parent)||!is_dir($parent))throw new RuntimeException('Unsafe package category.');
        $path=$parent.'/'.$id;$archive=$this->directory.'/'.$j['slot'];
        $previous=$this->directory.'/.previous-'.$category.'-'.$id;
        if(file_exists($previous)||is_link($previous))throw new RuntimeException('Unexpected retained rollback slot.');
        $registry=$this->readRegistry(true);
        $entry=$registry[$category][$id]??null;
        if(($entry!==null&&($entry['enabled']||$entry['version']!==$j['version']||$entry['publisher']!==$j['publisher']))
            ||($type==='theme'&&$registry['selected_theme']===$id)){
            throw new RuntimeException('Removal target registry changed.');
        }
        $this->assertNoDependents($registry,$type,$id);
        $live=file_exists($path)||is_link($path);$saved=file_exists($archive)||is_link($archive);
        if($live===$saved||($live&&$entry===null))throw new RuntimeException('Ambiguous removal state.');
        $verifyPath=$live?$path:$archive;
        $manifest=$this->verifier->verifyInstalled($verifyPath);
        $hash=\AdultCore\Release\SourceStageVerifier::inspectPrivateFile($verifyPath.'/package.json',32768)['sha256'];
        if($manifest['id']!==$id||$manifest['type']!==$type||$manifest['version']!==$j['version']
            ||$manifest['publisher']!==$j['publisher']||!hash_equals($j['sha256'],$hash)){
            throw new RuntimeException('Removal generation does not match signed identity.');
        }
        if($live&&!rename($path,$archive))throw new RuntimeException('Could not archive removed package.');
        unset($registry[$category][$id]);
        $this->writeRegistry($registry);
        if(!unlink($this->directory.'/.package-update-pending'))throw new RuntimeException('Removal journal retained.');
        return ['operation'=>'remove','id'=>$id,'version'=>$j['version'],'enabled'=>false,'executed_code'=>false];
    }

    /** @param list<string> $capabilities */
    public function changeStatus(string $type, string $id, bool $enable, string $edition, array $capabilities, ?string $moduleLicenseKey = null): void
    {
        $this->locked(function () use ($type, $id, $enable, $edition, $capabilities, $moduleLicenseKey): void {
            $category = self::category($type);
            self::validateId($id);
            $registry = $this->readRegistry();
            if (!isset($registry[$category][$id])) {
                throw new RuntimeException('Package is not installed.');
            }
            if ($enable) {
                $manifest = $this->installedManifest($type, $id);
                self::assertCatalogPublisher($manifest);
                $this->assertCompatible($manifest, $edition, $capabilities, $this->runtimeActiveModules($registry, $edition, $capabilities));
                if ($type === 'module' && isset($manifest['license_sku'])) {
                    if (is_string($moduleLicenseKey) && trim($moduleLicenseKey) !== '') {
                        $this->moduleLicenses->activate($id, $manifest['license_sku'], $moduleLicenseKey);
                    }
                    if ($this->moduleLicenses->status($id, $manifest['license_sku']) !== 'valid') {
                        throw new RuntimeException('This paid module requires an authorized Cajun Web Pro module license.');
                    }
                }
                if ($type === 'theme') {
                    foreach ($registry['themes'] as &$theme) {
                        $theme['enabled'] = false;
                    }
                    unset($theme);
                    $registry['selected_theme'] = $id;
                }
                $registry[$category][$id]['enabled'] = true;
            } else {
                if ($type === 'module') {
                    foreach ($registry['modules'] as $otherId => $other) {
                        if ($otherId === $id || !$other['enabled']) {
                            continue;
                        }
                        $otherManifest = $this->installedManifest('module', $otherId);
                        if (in_array($id, $otherManifest['dependencies'], true)) {
                            throw new RuntimeException('Deactivate dependent module ' . $otherId . ' first.');
                        }
                    }
                }
                $registry[$category][$id]['enabled'] = false;
                unset($registry[$category][$id]['admin_info_grant'],$registry[$category][$id]['pro_guest_grant']);
                if ($type === 'theme' && $registry['selected_theme'] === $id) {
                    $registry['selected_theme'] = null;
                }
            }
            $this->writeRegistry($registry);
        });
    }

    /** @param list<string> $capabilities
     * @return list<array{id: string, type: string, name: string, version: string, enabled: bool, publisher: string, blocked: list<string>}>
     */
    public function listPackages(string $edition, array $capabilities): array
    {
        $registry = $this->readRegistry();
        $active = $this->runtimeActiveModules($registry, $edition, $capabilities);
        $result = [];
        foreach (['module' => 'modules', 'theme' => 'themes'] as $type => $category) {
            foreach ($registry[$category] as $id => $state) {
                try {
                    $manifest = $this->installedManifest($type, $id);
                    $reasons = array_merge($this->compatibility->blockedReasons($manifest, $edition, $capabilities, $active),
                        $this->dependencyVersionReasons($manifest));
                    $publisherBlock=ProfessionalThemeCatalog::publisherBlockReason(
                        $type,$id,(string)$manifest['publisher'],
                    );
                    if($publisherBlock!==null)$reasons[]=$publisherBlock;
                    if ($type === 'module' && isset($manifest['license_sku'])
                        && $this->moduleLicenses->status($id, $manifest['license_sku']) !== 'valid') {
                        $reasons[] = 'Paid module license is not authorized.';
                    }
                    if (($manifest['version'] ?? null) !== $state['version']) {
                        $reasons[] = 'Registered version does not match the installed package.';
                    }
                    $previousVersion=null;
                    $previousPath=$this->directory.'/.previous-'.$category.'-'.$id;
                    if(!$state['enabled']&&file_exists($previousPath)&&!is_link($previousPath)){
                        try{
                            $prior=$this->verifier->verifyInstalled($previousPath);
                            if($prior['id']===$id&&$prior['type']===$type&&$prior['publisher']===$manifest['publisher']
                                &&$manifest['publisher']===$state['publisher']&&$manifest['version']===$state['version']
                                &&($prior['license_sku']??null)===($manifest['license_sku']??null)
                                &&version_compare($prior['version'],$manifest['version'],'<')){
                                $previousVersion=$prior['version'];
                            }
                        }catch(Throwable){$reasons[]='Retained previous package could not be verified.';}
                    }
                    $infoDigest=null;
                    if($type==='module'&&$state['enabled']&&$state['version']===$manifest['version']
                        &&$state['publisher']===$manifest['publisher']&&AdminInfoExtension::declared($manifest)){
                        $infoDigest=$this->adminInfoDigest($id);
                    }
                    $infoSettings=null;
                    if($infoDigest!==null&&($state['admin_info_grant']??null)===$infoDigest
                        &&$this->runtimeModuleReady($id,$registry,$edition,$capabilities)){
                        $infoSettings=AdminInfoExtension::settingsState($manifest,$infoDigest,$state);
                    }
                    $guest=ProGuestPackage::declared($manifest);
                    $guestDigest=$guest?$this->adminInfoDigest($id):null;
                    $guestApproved=$guest&&$state['enabled']&&$state['version']===$manifest['version']
                        &&$state['publisher']===$manifest['publisher']
                        &&($state['pro_guest_grant']??null)===$guestDigest;
                    $result[] = [
                        'pro_guest'=>$guest,
                        'pro_guest_approved'=>$guestApproved,
                        'pro_guest_available'=>false,
                        'admin_info_settings'=>$infoSettings,
                        'admin_info_digest'=>$infoDigest,
                        'admin_info_allowed'=>$infoDigest!==null&&($state['admin_info_grant']??null)===$infoDigest,
                        'previous_version'=>$previousVersion,
                        'id' => $id, 'type' => $type,
                        'name' => $manifest['name'], 'version' => $state['version'],
                        'enabled' => $state['enabled'], 'publisher' => $state['publisher'], 'blocked' => $reasons,
                        'license_sku' => $manifest['license_sku'] ?? null,
                        'theme_catalog' => $type === 'theme'
                            ? \AdultCore\Theme\ThemePackageMetadata::fromManifest($manifest) : null,
                    ];
                } catch (Throwable) {
                    $result[] = [
                        'id' => $id, 'type' => $type, 'name' => $id, 'version' => $state['version'],
                        'enabled' => false, 'publisher' => $state['publisher'],
                        'blocked' => ['Package signature or file integrity verification failed.'], 'license_sku' => null,
                    ];
                }
            }
        }
        return $result;
    }

    /** A grant is local, explicitly confirmed, and bound to exact signed bytes. */
    public function setAdminInfoGrant(string $id,string $version,string $digest,bool $allow,string $edition,array $capabilities):void
    {
        $this->locked(function()use($id,$version,$digest,$allow,$edition,$capabilities):void{
            self::validateId($id);
            if(!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new RuntimeException('Invalid extension identity.');
            $registry=$this->readRegistry();
            $entry=$registry['modules'][$id]??null;
            if(!is_array($entry)||!$entry['enabled']||$entry['version']!==$version)
                throw new RuntimeException('Enable the current signed module first.');
            $manifest=$this->installedManifest('module',$id);
            $actual=$this->adminInfoDigest($id);
            if($manifest['version']!==$version||$manifest['publisher']!==$entry['publisher']
                ||!AdminInfoExtension::declared($manifest)||!hash_equals($actual,$digest))
                throw new RuntimeException('Extension identity changed; reload package manager.');
            if($allow){
                if(!$this->runtimeModuleReady($id,$registry,$edition,$capabilities))
                    throw new RuntimeException('Extension requirements are not met.');
                $registry['modules'][$id]['admin_info_grant']=$actual;
            }else{
                unset($registry['modules'][$id]['admin_info_grant']);
            }
            $this->writeRegistry($registry);
        });
    }

    /** CLI operator approval binds one exact signed guest generation. */
    public function setProGuestGrant(string $id,string $version,string $digest,bool $allow,array $capabilities,string $host):void
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Guest approval is console-only.');
        $guard=\AdultCore\Release\SourceHttpRequestLock::enter($this->root);
        if(!is_resource($guard))throw new RuntimeException('Installed site required.');
        try {
            $this->locked(function()use($id,$version,$digest,$allow,$capabilities,$host):void{
                self::validateId($id);
                $registry=$this->readRegistry();
                $entry=$registry['modules'][$id]??null;
                $manifest=$this->installedManifest('module',$id);
                $actual=$this->adminInfoDigest($id);
                if(!is_array($entry)||$entry['version']!==$version||$manifest['version']!==$version
                    ||$entry['publisher']!==$manifest['publisher']||!ProGuestPackage::declared($manifest)
                    ||!hash_equals($actual,$digest)){
                    throw new RuntimeException('Guest generation changed; review package identity.');
                }
                if($allow){
                    $this->assertProGuestSite($host);
                    if(!$this->runtimeModuleReady($id,$registry,'pro',$capabilities))
                        throw new RuntimeException('Current compatible enabled Pro guest required.');
                    $registry['modules'][$id]['pro_guest_grant']=$actual;
                }else{
                    unset($registry['modules'][$id]['pro_guest_grant']);
                }
                $this->writeRegistry($registry);
            });
        }finally{fclose($guard);}
    }

    /**
     * Experimental dispatch boundary. Only a trusted core caller may supply
     * the transport and independently detected capabilities; never expose
     * these parameters to HTTP. No production transport is registered yet.
     * Hold the package and local maintenance locks through result verification
     * so a cooperating disable/update cannot overlap the dispatch.
     */
    public function evaluateProGuest(string $id,array $args,array $capabilities,string $host,
        #[\SensitiveParameter] string $key,callable $transport):bool
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Experimental guest dispatch is console-only.');
        $guard=\AdultCore\Release\SourceHttpRequestLock::enter($this->root);
        if(!is_resource($guard))throw new RuntimeException('Installed site required.');
        try {
            return $this->locked(function()use($id,$args,$capabilities,$host,$key,$transport):bool{
                self::validateId($id);
                $this->assertProGuestSite($host);
                $registry=$this->readRegistry();
                if(!$this->runtimeModuleReady($id,$registry,'pro',$capabilities))
                    throw new RuntimeException('Guest is not enabled or compatible.');
                $manifest=$this->installedManifest('module',$id);
                $actual=$this->adminInfoDigest($id);
                if(!ProGuestPackage::declared($manifest)
                    ||($registry['modules'][$id]['pro_guest_grant']??null)!==$actual){
                    throw new RuntimeException('Current signed guest execution approval required.');
                }
                $guest=ProGuestPackage::read($this->directory.'/modules/'.$id,$manifest);
                $request=ProGuestProtocol::request($guest,$args,$key);
                $response=$transport($request);
                if(!is_string($response))throw new RuntimeException('Invalid worker response.');
                $result=ProGuestProtocol::verifyResult($request,$response,$key);
                $this->assertProGuestSite($host);
                if(!$this->runtimeModuleReady($id,$registry,'pro',$capabilities)
                    ||!hash_equals($actual,$this->adminInfoDigest($id))){
                    throw new RuntimeException('Guest authorization changed during dispatch.');
                }
                return $result;
            });
        }finally{fclose($guard);}
    }

    private function assertProGuestSite(string $host):void
    {
        if((new \AdultCore\Installer\InstallationGate($this->root))->status()!==\AdultCore\Installer\InstallationGate::READY)
            throw new RuntimeException('Guest execution requires a ready site.');
        $state=json_decode((string)file_get_contents($this->root.'/storage/install-state.json'),true,8,JSON_THROW_ON_ERROR);
        $license=new \AdultCore\Licensing\LicenseManager($this->root,$this->licenseClient);
        if(($state['edition']??null)!=='pro'||($license->config()['edition']??null)!=='pro'
            ||$license->status($host)!=='valid'){
            throw new RuntimeException('Guest execution requires a valid installed Pro license.');
        }
    }

    /** Save an exact signed schema's complete set of local, nonsecret choices. */
    public function saveAdminInfoSettings(string $id,string $version,string $digest,string $revision,array $values,
        string $edition,array $capabilities):void
    {
        $this->locked(function()use($id,$version,$digest,$revision,$values,$edition,$capabilities):void{
            self::validateId($id);
            $registry=$this->readRegistry();
            $entry=$registry['modules'][$id]??null;
            if(!is_array($entry)||!$entry['enabled']||$entry['version']!==$version
                ||!$this->runtimeModuleReady($id,$registry,$edition,$capabilities)){
                throw new RuntimeException('Current compatible enabled extension required.');
            }
            $manifest=$this->installedManifest('module',$id);
            $actual=$this->adminInfoDigest($id);
            if(!AdminInfoExtension::declared($manifest)||!hash_equals($actual,$digest)
                ||($entry['admin_info_grant']??null)!==$actual){
                throw new RuntimeException('Current approved extension generation required.');
            }
            $state=AdminInfoExtension::settingsState($manifest,$actual,$entry);
            if($state['schema']===[]||!hash_equals($state['revision'],$revision)){
                throw new RuntimeException('Extension settings changed; reload the package manager.');
            }
            $normalized=AdminInfoExtension::settingsValues($state['schema'],$values);
            $registry['modules'][$id]['admin_info_settings']=['manifest_sha256'=>$actual,
                'values'=>$normalized,'revision'=>bin2hex(random_bytes(16))];
            $this->writeRegistry($registry);
        });
    }

    private function adminInfoDigest(string $id):string
    {
        return \AdultCore\Release\SourceStageVerifier::inspectPrivateFile(
            $this->directory.'/modules/'.$id.'/package.json',32768)['sha256'];
    }

    /**
     * Bounded administrative extension hook. The controller is responsible
     * for role/session/CSRF policy; this method independently verifies core
     * authorization, edition, dependencies, and exact signed descriptor bytes.
     */
    public function adminInfoPanels(string $edition,array $capabilities,string $host): array
    {
        if(!is_dir($this->directory)||is_link($this->directory))return [];
        try{
            return $this->locked(function()use($edition,$capabilities,$host):array{
                if((new \AdultCore\Installer\InstallationGate($this->root))->status()!==\AdultCore\Installer\InstallationGate::READY)return [];
                $license=new \AdultCore\Licensing\LicenseManager($this->root,$this->licenseClient);
                if(($license->config()['edition']??null)!==$edition||$license->status($host)!=='valid')return [];
                $registry=$this->readRegistry();
                if(count($registry['modules'])>100)return [];
                $panels=[];
                foreach($registry['modules'] as $id=>$state){
                    if(count($panels)>=20)break;
                    if(!$state['enabled'])continue;
                    try{
                        $manifest=$this->installedManifest('module',$id);
                        if($manifest['publisher']!==$state['publisher']||!AdminInfoExtension::declared($manifest)
                            ||!$this->runtimeModuleReady($id,$registry,$edition,$capabilities)
                            ||($state['admin_info_grant']??null)!==$this->adminInfoDigest($id))continue;
                        $panel=AdminInfoExtension::read($this->directory.'/modules/'.$id,$manifest);
                        $settings=AdminInfoExtension::settingsState($manifest,$state['admin_info_grant'],$state);
                        $panel=AdminInfoExtension::evaluate($panel,$manifest,$settings['values']);
                        $configured=[];
                        foreach($settings['schema'] as $key=>$field)$configured[]=['label'=>$field['label'],'value'=>$settings['values'][$key]];
                        $panels[]=['id'=>$id,'version'=>$manifest['version'],'publisher'=>$manifest['publisher'],'configured'=>$configured]+$panel;
                    }catch(Throwable){continue;}
                }
                return $panels;
            });
        }catch(Throwable){return [];}
    }

    /** Runtime must independently recheck signature, edition and capabilities before using any future extension. */
    public function isRunnable(string $type, string $id, string $edition, array $capabilities): bool
    {
        try {
            $registry = $this->readRegistry();
            $category = self::category($type);
            self::validateId($id);
            if (!($registry[$category][$id]['enabled'] ?? false)) {
                return false;
            }
            if ($type === 'theme' && ($registry['selected_theme'] ?? null) !== $id) {
                return false;
            }
            if ($type === 'module') {
                return $this->runtimeModuleReady($id, $registry, $edition, $capabilities);
            }
            $manifest = $this->installedManifest($type, $id);
            self::assertCatalogPublisher($manifest);
            $state = $registry[$category][$id];
            if ($manifest['publisher'] !== $state['publisher'] || $manifest['version'] !== $state['version']) {
                return false;
            }
            $this->assertCompatible(
                $manifest, $edition, $capabilities,
                $this->runtimeActiveModules($registry, $edition, $capabilities),
            );
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Read-only administrative theme preview gate. Preview never selects or
     * enables a theme, but it applies the same signature, exact-file,
     * publisher, version, edition, capability and dependency checks used by
     * activation. Callers remain responsible for administrator authorization.
     *
     * @param list<string> $capabilities
     */
    public function isPreviewableTheme(string $id, string $edition, array $capabilities): bool
    {
        try {
            self::validateId($id);
            $registry = $this->readRegistry();
            $state = $registry['themes'][$id] ?? null;
            if (!is_array($state)) {
                return false;
            }
            $manifest = $this->installedManifest('theme', $id);
            self::assertCatalogPublisher($manifest);
            if ($manifest['publisher'] !== $state['publisher'] || $manifest['version'] !== $state['version']) {
                return false;
            }
            $this->assertCompatible(
                $manifest, $edition, $capabilities,
                $this->runtimeActiveModules($registry, $edition, $capabilities),
            );
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @param list<string> $capabilities
     * @return null|array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>}
     */
    public function runnableThemeGeneration(string $id, string $edition, array $capabilities): ?array
    {
        return $this->verifiedThemeGeneration($id, $edition, $capabilities, false);
    }

    /** @param list<string> $capabilities
     * @return null|array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>}
     */
    public function previewableThemeGeneration(string $id, string $edition, array $capabilities): ?array
    {
        return $this->verifiedThemeGeneration($id, $edition, $capabilities, true);
    }

    /**
     * Run one private customization mutation against the exact signed theme
     * generation verified while both the package lock and the theme mutex are
     * held, in that order.
     *
     * @param list<string> $capabilities
     * @param callable(array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>},PDO,ThemeCustomizationMutex):mixed $operation
     */
    public function mutatePreviewableThemeCustomization(
        string $id,
        string $edition,
        array $capabilities,
        callable $operation,
    ): mixed {
        return $this->locked(function () use ($id, $edition, $capabilities, $operation): mixed {
            self::validateId($id);
            $pdo=$this->themeCustomizationPdo();
            $mutex=ThemeCustomizationMutex::acquire($pdo,$id);
            try {
                $package=$this->verifiedThemeGenerationLocked($id,$edition,$capabilities,true);
                if ($package===null||$package['blueprint']===[]) {
                    throw new RuntimeException('Choose an installed signed theme with a verified blueprint.');
                }
                return $operation($package,$pdo,$mutex);
            } finally {$mutex->release();}
        });
    }

    /** @param list<string> $capabilities
     * @return null|array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>}
     */
    private function verifiedThemeGeneration(string $id, string $edition, array $capabilities, bool $preview): ?array
    {
        try {
            return $this->readLocked(fn():?array=>$this->verifiedThemeGenerationLocked(
                $id,$edition,$capabilities,$preview,
            ));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<string> $capabilities
     * @return null|array{manifest:array<string,mixed>,blueprint:array<string,mixed>,files:array<string,string>}
     */
    private function verifiedThemeGenerationLocked(string $id,string $edition,array $capabilities,bool $preview):?array
    {
        self::validateId($id);
        $registry=$this->readRegistry();
        $state=$registry['themes'][$id]??null;
        if (!is_array($state)||(!$preview&&(!($state['enabled']??false)
            ||($registry['selected_theme']??null)!==$id))) return null;
        $package=$this->verifier->verifyInstalledTheme($this->directory.'/themes/'.$id);
        $manifest=$package['manifest'];
        self::assertCatalogPublisher($manifest);
        if (($manifest['id']??null)!==$id||$manifest['publisher']!==$state['publisher']
            ||$manifest['version']!==$state['version']) return null;
        $this->assertCompatible(
            $manifest,$edition,$capabilities,
            $this->runtimeActiveModules($registry,$edition,$capabilities),
        );
        return $package;
    }

    /** @param array<string,mixed> $manifest
     * @param list<string> $capabilities
     * @param list<string> $activeModules
     */
    private function assertCompatible(array $manifest, string $edition, array $capabilities, array $activeModules): void
    {
        $this->compatibility->assertInstallable($manifest, $edition, $capabilities, $activeModules);
        $reasons=$this->dependencyVersionReasons($manifest);
        if($reasons!==[])throw new RuntimeException(implode(' ',$reasons));
    }

    /** @param array<string,mixed> $manifest */
    private static function assertCatalogPublisher(array $manifest):void
    {
        $reason=ProfessionalThemeCatalog::publisherBlockReason(
            (string)($manifest['type']??''),(string)($manifest['id']??''),(string)($manifest['publisher']??''),
        );
        if($reason!==null)throw new RuntimeException($reason);
    }

    private function dependencyVersionReasons(array $manifest):array
    {
        $reasons=[];
        foreach(DependencyVersions::requirements($manifest) as $id=>$range){
            try{
                $dependency=$this->installedManifest('module',$id);
                if(DependencyVersions::allows($range,$dependency['version']))continue;
            }catch(Throwable){}
            $reasons[]='Dependency '.$id.' requires version '.$range['min'].' or newer, below '.$range['max_exclusive'].'.';
        }
        return $reasons;
    }

    /** A disabled dependent must not silently be made incompatible by a replacement. */
    private function assertDependentVersions(array $registry,array $candidate):void
    {
        if($candidate['type']!=='module')return;
        foreach(['module'=>'modules','theme'=>'themes'] as $type=>$category){
            foreach($registry[$category] as $id=>$state){
                if($type==='module'&&$id===$candidate['id'])continue;
                $manifest=$this->installedManifest($type,$id);
                if($manifest['version']!==$state['version']||$manifest['publisher']!==$state['publisher']){
                    throw new RuntimeException('Repair inconsistent dependent package identities before replacement.');
                }
                $range=DependencyVersions::requirements($manifest)[$candidate['id']]??null;
                if($range!==null&&!DependencyVersions::allows($range,$candidate['version'])){
                    throw new RuntimeException('Replacement conflicts with installed dependent '.$id.'.');
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function installedManifest(string $type, string $id): array
    {
        $category = self::category($type);
        self::validateId($id);
        $manifest = $this->verifier->verifyInstalled($this->directory . '/' . $category . '/' . $id);
        if ($manifest['type'] !== $type || $manifest['id'] !== $id) {
            throw new RuntimeException('Installed package metadata is inconsistent.');
        }
        return $manifest;
    }

    /** @return array{modules:array<string,array<string,mixed>>,themes:array<string,array<string,mixed>>,selected_theme:?string} */
    private function readRegistry(bool $recovering = false): array
    {
        $pending=$this->directory.'/.package-update-pending';
        if(!$recovering&&(file_exists($pending)||is_link($pending)))throw new RuntimeException('Interrupted package update requires console recovery.');
        $file = $this->directory . '/registry.json';
        if (!is_file($file)) {
            return ['modules' => [], 'themes' => [], 'selected_theme' => null];
        }
        if (is_link($file) || filesize($file) > 262144) {
            throw new RuntimeException('Invalid package registry.');
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Package registry could not be read.');
        }
        if (!is_array($value) || !is_array($value['modules'] ?? null) || !is_array($value['themes'] ?? null)
            || !(is_string($value['selected_theme'] ?? null) || ($value['selected_theme'] ?? null) === null)) {
            throw new RuntimeException('Package registry is malformed.');
        }
        foreach (['modules', 'themes'] as $category) {
            foreach ($value[$category] as $id => $state) {
                self::validateId($id);
                if (!is_array($state) || !is_bool($state['enabled'] ?? null)
                    || !is_string($state['version'] ?? null) || !is_string($state['publisher'] ?? null)
                    || !is_string($state['installed_at'] ?? null)) {
                    throw new RuntimeException('Package registry contains invalid entries.');
                }
            }
        }
        return $value;
    }

    /** @param array<string,mixed> $registry */
    private function writeRegistry(array $registry): void
    {
        $data = json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $temporary = $this->directory . '/.registry-' . bin2hex(random_bytes(8));
        self::writePrivate($temporary, $data . "\n");
        if (!rename($temporary, $this->directory . '/registry.json')) {
            @unlink($temporary);
            throw new RuntimeException('Could not publish package registry.');
        }
    }

    /** Return only enabled modules that are still signed, compatible, and whose dependency tree is valid. */
    private function runtimeActiveModules(array $registry, string $edition, array $capabilities): array
    {
        $active = [];
        foreach ($registry['modules'] as $id => $state) {
            if ($state['enabled'] && $this->runtimeModuleReady($id, $registry, $edition, $capabilities)) {
                $active[] = $id;
            }
        }
        return $active;
    }

    private function runtimeModuleReady(
        string $id, array $registry, string $edition, array $capabilities, array $trail = [],
    ): bool {
        if (!($registry['modules'][$id]['enabled'] ?? false) || in_array($id, $trail, true)) {
            return false;
        }
        try {
            $manifest = $this->installedManifest('module', $id);
            if ($manifest['version'] !== $registry['modules'][$id]['version']
                || $manifest['publisher'] !== $registry['modules'][$id]['publisher']) return false;
            if (isset($manifest['license_sku']) && $this->moduleLicenses->status($id,$manifest['license_sku']) !== 'valid') return false;
            $trail[] = $id;
            foreach ($manifest['dependencies'] as $dependency) {
                if (!$this->runtimeModuleReady($dependency, $registry, $edition, $capabilities, $trail)) {
                    return false;
                }
            }
            return $this->compatibility->blockedReasons(
                $manifest, $edition, $capabilities, $manifest['dependencies'],
            ) === [] && $this->dependencyVersionReasons($manifest)===[];
        } catch (Throwable) {
            return false;
        }
    }

    private function locked(callable $callback): mixed
    {
        if (!is_dir($this->root . '/storage') || is_link($this->root . '/storage')) {
            throw new RuntimeException('Private storage unavailable.');
        }
        self::mkdirPrivate($this->directory);
        $lock = $this->directory . '/.lock';
        if (is_link($lock)) {
            throw new RuntimeException('Package lock is unsafe.');
        }
        $handle = fopen($lock, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Could not lock package storage.');
        }
        try {
            chmod($lock, 0600);
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Package lock unavailable.');
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Prevent a cooperating package replacement/activation from racing verified bytes. */
    private function readLocked(callable $callback): mixed
    {
        if (!is_dir($this->directory) || is_link($this->directory)) {
            throw new RuntimeException('Private package storage unavailable.');
        }
        $lock = $this->directory . '/.lock';
        if (!is_file($lock) || is_link($lock)) {
            throw new RuntimeException('Package lock is unavailable or unsafe.');
        }
        $handle = fopen($lock, 'rb');
        if ($handle === false) throw new RuntimeException('Package lock unavailable.');
        try {
            if (!flock($handle, LOCK_SH)) throw new RuntimeException('Package lock unavailable.');
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function category(string $type): string
    {
        return match ($type) {
            'module' => 'modules',
            'theme' => 'themes',
            default => throw new RuntimeException('Invalid package type.'),
        };
    }

    private static function validateId(string $id): void
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,63}$/D', $id) !== 1) {
            throw new RuntimeException('Invalid package identifier.');
        }
    }

    private static function mkdirPrivate(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Unsafe private directory.');
        }
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Could not create private package directory.');
        }
    }

    private static function writePrivate(string $path, string $data): void
    {
        if (is_link($path) || file_exists($path)) {
            throw new RuntimeException('Package file already exists.');
        }
        if (file_put_contents($path, $data, LOCK_EX) !== strlen($data)) {
            throw new RuntimeException('Could not write package file.');
        }
        chmod($path, 0600);
    }

    private static function removeDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('Refusing to remove symlink directory.');
        }
        if (!is_dir($directory)) {
            return;
        }
        $files = new \FilesystemIterator($directory);
        foreach ($files as $file) {
            if ($file->isLink()) {
                unlink($file->getPathname());
            } elseif ($file->isDir()) {
                self::removeDirectory($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }
}
