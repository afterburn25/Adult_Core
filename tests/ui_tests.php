<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\UI\Layout;
use AdultCore\UI\Dashboard;

$checks = 0;
function uiCheck(bool $truth, string $name): void {
    global $checks;
    if (!$truth) throw new RuntimeException('UI check failed: ' . $name);
    $checks++;
}

$sample = Layout::site('Welcome <unsafe>', 'Friendly & respectful <script>alert(1)</script>', [
    ['slug' => 'about', 'title' => 'About & values'],
    ['slug' => '../admin', 'title' => 'Evil'],
    ['slug' => 'home', 'title' => 'Home'],
], 'A & B Studio', true);
uiCheck(str_contains($sample, '<main id="main-content"'), 'Accessible main region');
uiCheck(str_contains($sample, 'href="#main-content"'), 'Keyboard skip-link');
uiCheck(str_contains($sample, 'A &amp; B Studio'), 'Site name escaped');
uiCheck(str_contains($sample, '&lt;unsafe&gt;'), 'Page title escaped');
uiCheck(str_contains($sample, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'Body HTML escaped');
uiCheck(!str_contains($sample, '<script>alert(1)</script>'), 'No content script injection');
uiCheck(str_contains($sample, '/p/about'), 'Published menu link included');
uiCheck(!str_contains($sample, '../admin'), 'Invalid slug refused');
uiCheck(str_contains($sample, 'aria-current="page"'), 'Navigation current page indicated');
uiCheck(str_contains($sample, 'class="site-highlights"'), 'Homepage editorial feature blocks');
uiCheck(str_contains($sample, '<span>✧</span>S'), 'Website identity drives the decorative monogram');
$unicodeBrand=Layout::site('Welcome','Plain text',[],'Élan 高原',true);
uiCheck(str_contains($unicodeBrand,'É<span>✧</span>高')
    && str_contains($unicodeBrand,'<span>É高</span>')
    && !str_contains($unicodeBrand,'�'),
    'UTF-8 accented and non-Latin branding initials remain intact');
$emojiBrand=Layout::site('Welcome','Plain text',[],'🌺 Maison',true);
uiCheck(str_contains($emojiBrand,'🌺<span>✧</span>M')
    && !str_contains($emojiBrand,'�'),
    'Multibyte website branding never splits emoji bytes');
uiCheck(str_contains($sample, 'href="/theme.css"'), 'Signed CSS theme hook preserved');
$adminWithoutTheme=Layout::admin('Control','<p>Safe</p>');
$memberWithoutTheme=Layout::member('Members','<p>Safe</p>');
uiCheck(!str_contains($adminWithoutTheme,'href="/theme.css"')
    && !str_contains($memberWithoutTheme,'href="/theme.css"'),
    'Public signed theme CSS cannot restyle administrator or member control surfaces');

$secondary = Layout::site('About', 'Information', [], 'Example', false);
uiCheck(!str_contains($secondary, 'class="site-highlights"'), 'No duplicate homepage features on inner pages');
uiCheck(str_contains($secondary, 'site-container'), 'Responsive site container');
uiCheck(!str_contains($secondary, 'ADMIN PREVIEW'), 'Public renderer has no administrative preview banner');
$privatePreview=Layout::site('Draft <private>', 'Only moderators can read this <script>unsafe()</script>',
    [], 'Demo', false, [], true);
uiCheck(str_contains($privatePreview,'ADMIN PREVIEW — SAVED PAGE'),
    'Admin-saved page previews are visibly identified as nonpublic');
$themePreview=Layout::site('Theme','Preview',[],'Demo',true,[],true,null,null,
    '/admin/theme-preview.css?id=safe-theme','/admin/packages','PRIVATE SIGNED THEME PREVIEW — NOT ACTIVE');
uiCheck(str_contains($themePreview,'href="/admin/theme-preview.css?id=safe-theme"')
    && str_contains($themePreview,'PRIVATE SIGNED THEME PREVIEW — NOT ACTIVE')
    && str_contains($themePreview,'href="/admin/packages"'),
    'Signed theme preview uses isolated CSS and an explicit non-activation banner');
uiCheck(str_contains($privatePreview,'Draft &lt;private&gt;')
    && str_contains($privatePreview,'&lt;script&gt;unsafe()&lt;/script&gt;')
    && !str_contains($privatePreview,'<script>unsafe()</script>'),
    'Private preview renders escaped page copy with production layout');

uiCheck(\AdultCore\Support\SiteHealth::httpsIndicator('on')
    && \AdultCore\Support\SiteHealth::httpsIndicator('ON')
    && \AdultCore\Support\SiteHealth::httpsIndicator('1')
    && !\AdultCore\Support\SiteHealth::httpsIndicator('off')
    && !\AdultCore\Support\SiteHealth::httpsIndicator('https')
    && !\AdultCore\Support\SiteHealth::httpsIndicator(null),
    'Local HTTPS diagnostic does not trust an unvalidated proxy header');
uiCheck(!\AdultCore\Support\SiteHealth::allLocalChecksPass([])
    && \AdultCore\Support\SiteHealth::allLocalChecksPass([['pass'=>true],['pass'=>true]])
    && !\AdultCore\Support\SiteHealth::allLocalChecksPass([['pass'=>'true']])
    && !\AdultCore\Support\SiteHealth::allLocalChecksPass([['pass'=>true],['pass'=>false]]),
    'Local health aggregation must fail closed on empty, malformed or failed checks');
$integrationRoot=sys_get_temp_dir().'/adult-core-integration-health-'.bin2hex(random_bytes(6));
mkdir($integrationRoot,0700);
mkdir($integrationRoot.'/config',0700);
$integrationMigrations=[
    \AdultCore\Verification\VerificationSchema::VERSION=>true,
    \AdultCore\Moderation\MediaScanSchema::VERSION=>true,
    \AdultCore\Creator\CreatorVideoReviewSchema::VERSION=>true,
    \AdultCore\Billing\BillingSchema::VERSION=>true,
];
$missingIntegrations=\AdultCore\Support\ExternalIntegrationHealth::checks(
    $integrationRoot,$integrationMigrations,'pro');
uiCheck(count($missingIntegrations)===4
    &&array_reduce($missingIntegrations,
        static fn(bool $carry,array $item):bool=>$carry&&$item['pass']===false
            &&str_contains($item['detail'],'Not configured')
            &&str_contains($item['detail'],'contracted adapter and independent acceptance remain required.'),true),
    'External bridge readiness reports every absent private provider configuration without acceptance claims');
$privateSecret=str_repeat('ab',32);
$privateProvider='private_provider_fixture';
foreach(['verification.php','media-scan.php','creator-video-scan.php','payment-adapter.php'] as $privateConfig){
    file_put_contents($integrationRoot.'/config/'.$privateConfig,
        "<?php return ['enabled'=>true,'provider'=>'$privateProvider','hmac_secret_hex'=>'$privateSecret'];");
    chmod($integrationRoot.'/config/'.$privateConfig,0600);
}
$configuredIntegrations=\AdultCore\Support\ExternalIntegrationHealth::checks(
    $integrationRoot,$integrationMigrations,'pro');
$redactedIntegrations=json_encode($configuredIntegrations,JSON_THROW_ON_ERROR);
uiCheck(array_reduce($configuredIntegrations,
        static fn(bool $carry,array $item):bool=>$carry&&$item['pass']===true
            &&str_contains($item['detail'],'Local configuration and schema are ready.')
            &&str_contains($item['detail'],'X-AC-Timestamp and X-AC-Signature'),true)
    &&!str_contains($redactedIntegrations,$privateSecret)
    &&!str_contains($redactedIntegrations,$privateProvider)
    &&!str_contains($redactedIntegrations,$integrationRoot),
    'Ready external bridge diagnostics expose callback requirements but redact credentials, provider and paths');
if(DIRECTORY_SEPARATOR==='/'){
    chmod($integrationRoot.'/config',0755);
    $publicDirectoryIntegrations=\AdultCore\Support\ExternalIntegrationHealth::checks(
        $integrationRoot,$integrationMigrations,'pro');
    uiCheck(array_reduce($publicDirectoryIntegrations,
            static fn(bool $carry,array $item):bool=>$carry&&$item['pass']===false,true),
        'External bridge readiness rejects provider secrets beneath a non-owner-only config directory');
    chmod($integrationRoot.'/config',0700);
}
$schemaPending=$integrationMigrations;
unset($schemaPending[\AdultCore\Moderation\MediaScanSchema::VERSION]);
$pendingIntegrations=\AdultCore\Support\ExternalIntegrationHealth::checks($integrationRoot,$schemaPending,'pro');
uiCheck($pendingIntegrations[0]['pass']===true
    &&$pendingIntegrations[1]['pass']===false
    &&str_contains($pendingIntegrations[1]['detail'],'schema migration is pending')
    &&$pendingIntegrations[2]['pass']===true,
    'External bridge readiness fails only the locally missing integration schema');
file_put_contents($integrationRoot.'/config/verification.php',
    "<?php return ['enabled'=>true,'provider'=>'INVALID PROVIDER','hmac_secret_hex'=>'$privateSecret'];");
chmod($integrationRoot.'/config/verification.php',0600);
$unsafeIntegrations=\AdultCore\Support\ExternalIntegrationHealth::checks(
    $integrationRoot,$integrationMigrations,'pro');
uiCheck($unsafeIntegrations[0]['pass']===false
    &&str_contains($unsafeIntegrations[0]['detail'],'unsafe, malformed, disabled or unreadable'),
    'External bridge readiness rejects a malformed private provider configuration');
unlink($integrationRoot.'/config/creator-video-scan.php');
$liteIntegrations=\AdultCore\Support\ExternalIntegrationHealth::checks(
    $integrationRoot,$integrationMigrations,'lite');
uiCheck($liteIntegrations[2]['pass']===true
    &&str_contains($liteIntegrations[2]['detail'],'Not applicable to the installed Lite edition')
    &&str_contains($liteIntegrations[2]['detail'],'Pro activation requires POST /webhooks/creator-video-scan'),
    'Lite health identifies the absent Pro-only scanner bridge as not applicable without hiding Pro requirements');
$remoteSecret='remote-backup-secret-fixture-1234567890';
$remoteConfig=['enabled'=>true,'host'=>'s3.example.com','region'=>'us-east-1','bucket'=>'private-backups',
    'prefix'=>'adult-core','access_key'=>'REMOTEACCESS123','secret_key'=>$remoteSecret,
    'retain'=>7,'timeout_seconds'=>3600];
file_put_contents($integrationRoot.'/config/backup-remote.php',
    "<?php return ".var_export($remoteConfig,true).";\n");
chmod($integrationRoot.'/config/backup-remote.php',0600);
$loadedRemote=\AdultCore\Backup\RemoteBackupConfig::load($integrationRoot);
uiCheck(is_array($loadedRemote)&&$loadedRemote['bucket']==='private-backups'
    &&\AdultCore\Backup\RemoteBackupConfig::ready($integrationRoot)===(function_exists('curl_init')&&extension_loaded('openssl')),
    'Remote backup readiness validates owner-private configuration and required local runtime only');
$remoteDebug=print_r(new \AdultCore\Backup\S3BackupClient($remoteConfig,new class implements \AdultCore\Backup\S3BackupTransport{
    public function send(array $request,?string $body=null,?array $upload=null,mixed $download=null,int $maxResponse=1048576):array{return ['status'=>500,'headers'=>[],'body'=>'','bytes'=>0];}
}),true);
uiCheck(!str_contains($remoteDebug,$remoteSecret)&&str_contains($remoteDebug,'[redacted]'),
    'Remote backup client diagnostics redact static credentials');
unlink($integrationRoot.'/config/backup-remote.php');
foreach(['verification.php','media-scan.php','creator-video-scan.php','payment-adapter.php'] as $privateConfig){
    if(file_exists($integrationRoot.'/config/'.$privateConfig))unlink($integrationRoot.'/config/'.$privateConfig);
}
rmdir($integrationRoot.'/config');
rmdir($integrationRoot);
$healthController=(string)file_get_contents(dirname(__DIR__).'/src/Http/HealthController.php');
uiCheck(str_contains($healthController,'adult-core-local-health-v1')
    && str_contains($healthController,"'production_ready'=>false")
    && str_contains($healthController,'Content-Disposition: attachment')
    && str_contains($healthController,'Export redacted diagnostics'),
    'Owner local health export is explicitly noncertifying and data-only');
$emailController=(string)file_get_contents(dirname(__DIR__).'/src/Http/EmailDeliveryController.php');
uiCheck(str_contains($emailController,'/admin/email')
    && str_contains($emailController,'signed-in administrator address')
    && str_contains($emailController,'credentials hidden')
    && str_contains($emailController,'one request per minute')
    && !str_contains($emailController,"['password']"),
    'Installed email diagnostics are owner-address-only, bounded and credential-redacted');
uiCheck(\AdultCore\Support\SiteHealth::editionMatches('lite',['edition'=>'lite'])
    && \AdultCore\Support\SiteHealth::editionMatches('pro',['edition'=>'pro'])
    && !\AdultCore\Support\SiteHealth::editionMatches('lite',['edition'=>'pro'])
    && !\AdultCore\Support\SiteHealth::editionMatches('pro',null)
    && !\AdultCore\Support\SiteHealth::editionMatches('unknown',['edition'=>'unknown']),
    'Site Health never treats mismatched or absent local paid edition as consistent');
$memberSafetyController=(string)file_get_contents(dirname(__DIR__).'/src/Http/MemberSafetyController.php');
uiCheck(str_contains($memberSafetyController,'AdminSession::managerVerifiedRecently')
    && str_contains($memberSafetyController,'AdminSession::csrfValid')
    && str_contains($memberSafetyController,'markManagerVerified')
    && str_contains($memberSafetyController,'LocalMemberSafety')
    && !str_contains($memberSafetyController,"'approve'")
    && !str_contains($memberSafetyController,"'activate'"),
    'Local member safety requires CSRF, bounded password step-up and never approves adult media');
$defaultDashboard=Dashboard::render('Site <x>','lite',8,
    ['id'=>1,'email'=>'admin@example.test','role'=>'admin']);
uiCheck(str_contains($defaultDashboard,'Local work overview')
    && str_contains($defaultDashboard,'Not configured'),
    'Owner work summary never claims missing migrated records are zero');
$filledDashboard=Dashboard::render('Sample','lite',11,
    ['id'=>1,'email'=>'admin@example.test','role'=>'admin'],
    ['pending_members'=>5,'draft_pages'=>7,'open_reports'=>2,'submitted_plans'=>4],
    ['completed'=>2,'total'=>5,'steps'=>[
        ['title'=>'Review database setup','description'=>'Latest schema recorded.','url'=>'/admin/setup','action'=>'Review setup','complete'=>true],
        ['title'=>'Protect your administrator account','description'=>'Enroll MFA.','url'=>'/admin/security','action'=>'Set up MFA','complete'=>false],
        ['title'=>'Prepare the public homepage','description'=>'Homepage published.','url'=>'/admin/pages','action'=>'Manage pages','complete'=>true],
        ['title'=>'Stage membership labels','description'=>'Create a tier.','url'=>'/admin/tiers','action'=>'Create a tier','complete'=>false],
        ['title'=>'Configure account email','description'=>'Configure email.','url'=>'/admin/email','action'=>'Configure email','complete'=>false],
    ]]);
uiCheck(str_contains($filledDashboard,'>5</strong><span>Pending local members')
    && str_contains($filledDashboard,'>7</strong><span>Unpublished website drafts')
    && str_contains($filledDashboard,'>2</strong><span>Open safety reports')
    && str_contains($filledDashboard,'>4</strong><span>Submitted private text plans')
    && str_contains($filledDashboard,'A pending member account is not independently age-verified'),
    'Real local counts stay read-only and cannot imply verified adult privileges');
uiCheck(str_contains($filledDashboard,'data-admin-setup-guide')
    && str_contains($filledDashboard,'2 of 5 ready')
    && str_contains($filledDashboard,'aria-valuenow="40"')
    && str_contains($filledDashboard,'Latest schema recorded.')
    && str_contains($filledDashboard,'href="/admin/security"')
    && !str_contains($filledDashboard,'payment approved'),
    'Guided setup renders only bounded local state and existing administrator routes');
$unsafeGuide=Dashboard::render('Sample','lite',1,
    ['id'=>1,'email'=>'admin@example.test','role'=>'admin'],[],
    ['completed'=>1,'total'=>1,'steps'=>[[
        'title'=>'Unsafe','description'=>'Unsafe','url'=>'https://example.test','action'=>'Leave','complete'=>true,
    ]]]);
uiCheck(!str_contains($unsafeGuide,'data-admin-setup-guide') && !str_contains($unsafeGuide,'https://example.test'),
    'Guided setup refuses external or malformed action data');
$admin = Layout::admin('Dashboard', $defaultDashboard,
    '/admin', str_repeat('a', 64));
uiCheck(str_contains($admin, 'class="admin-sidebar"'), 'Sidebar layout');
uiCheck(str_contains($admin, 'aria-label="Administrator sections"'), 'Named admin navigation');
uiCheck(str_contains($admin,'>START HERE</div>')
    && str_contains($admin,'>WEBSITE</div>')
    && str_contains($admin,'>PEOPLE &amp; ACCESS</div>')
    && str_contains($admin,'>SAFETY</div>')
    && str_contains($admin,'>OPERATIONS</div>'),
    'Administrator routes are grouped by task');
uiCheck(str_contains($admin,'aria-describedby="admin-nav-description-admin-pages"')
    && str_contains($admin,'title="Draft, preview, and explicitly publish website pages."')
    && str_contains($admin,'id="admin-nav-description-admin-pages"'),
    'Administrator navigation provides keyboard and screen-reader contextual help');
uiCheck(str_contains($admin, 'aria-current="page"'), 'Active admin route');
uiCheck(str_contains($admin, 'action="/admin/logout"'), 'POST logout preserved');
uiCheck(str_contains($admin, 'name="csrf"'), 'Logout CSRF remains present');
uiCheck(str_contains($admin, 'Site &lt;x&gt;'), 'Admin site name escaped');
uiCheck(!str_contains($admin, 'Site <x>'), 'No admin site injection');
uiCheck(str_contains($admin, 'admin@example.test'), 'Real admin label');
uiCheck(str_contains($admin, '>8</h3>'), 'Real account total rendered');
uiCheck(str_contains($admin, 'payments, independent adult verification'), 'Not production-ready note visible');
uiCheck(str_contains($admin, 'href="/admin/moderation"'), 'Moderation navigation');
uiCheck(str_contains($admin, 'href="/admin/health"')
    && str_contains($admin,'href="/admin/email"'),
    'Owner sidebar links to local and email delivery diagnostics');
$moderator=Layout::admin('Moderation','<p>Safe</p>','/admin/moderation',str_repeat('a',64),'lite','moderator');
uiCheck(str_contains($moderator,'href="/admin/moderation"')
    && str_contains($moderator,'href="/admin/security"')
    && str_contains($moderator,'action="/admin/logout"'),
    'Restricted moderator workspace retains permitted review, MFA and logout');
uiCheck(!str_contains($moderator,'href="/admin/creators"')
    && !str_contains($moderator,'href="/admin/staff"')
    && !str_contains($moderator,'href="/admin/tiers"')
    && !str_contains($moderator,'href="/admin/license"')
    && !str_contains($moderator,'href="/admin/packages"')
    && !str_contains($moderator,'href="/admin/setup"')
    && !str_contains($moderator,'href="/admin/health"')
    && !str_contains($moderator,'href="/admin/email"')
    && !str_contains($moderator,'href="/admin/upgrade"'),
    'Moderator sidebar hides privileged business, license and site settings');
uiCheck(!str_contains($moderator,'PRO FEATURES')
    && !str_contains($moderator,'Buy Pro license'),
    'Moderator does not receive privileged edition controls');

$liteStorage=Layout::admin('Dashboard','<p>Safe</p>','/admin',str_repeat('a',64),'lite','owner');
$proStorage=Layout::admin('Dashboard','<p>Safe</p>','/admin',str_repeat('a',64),'pro','owner');
foreach(['External media storage','Purchased video downloads'] as $label){
    uiCheck(str_contains($liteStorage,'<span>'.$label.'</span><small>Pro Version Only</small>')
        &&($label==='External media storage'?str_contains($proStorage,'href="/admin/pro-media-storage"'):str_contains($proStorage,'<span>'.$label.'</span><small>In development</small>'))
        &&!str_contains($moderator,$label),'Pro media feature visible but disabled on Lite; no premature Pro route or moderator access');
}
uiCheck(str_contains($liteStorage,'<span>Video processing</span><small>Pro Version Only</small>')
    &&str_contains($proStorage,'href="/admin/pro-video-worker"')
    &&!str_contains($moderator,'Video processing'),
    'Pro worker diagnostics are installed for Pro, visible-disabled on Lite and hidden from moderators');
$workerController=(string)file_get_contents(dirname(__DIR__).'/src/Http/ProVideoWorkerController.php');
$workerMonitor=(string)file_get_contents(dirname(__DIR__).'/src/Creator/CreatorVideoWorkerMonitor.php');
uiCheck(str_contains($workerMonitor,'adult-core-pro-video-worker-diagnostics-v1')
    &&str_contains($workerMonitor,"'production_ready'=>false")
    &&str_contains($workerController,'Content-Disposition: attachment')
    &&str_contains($workerController,'supervision')
    &&str_contains($workerController,'production readiness'),
    'Pro worker diagnostics are redacted, exportable and explicitly noncertifying');
$themePreviewController=(string)file_get_contents(dirname(__DIR__).'/src/Http/ThemePreviewController.php');
uiCheck(str_contains($themePreviewController,"RolePolicy::allows(\$admin['role'], 'modules.manage')")
    && str_contains($themePreviewController,"\$method !== 'GET'")
    && str_contains($themePreviewController,'previewCss($id, $edition, $capabilities)')
    && str_contains($themePreviewController,'PRIVATE SIGNED THEME PREVIEW — NOT ACTIVE'),
    'Theme preview is manager-authorized, GET-only, freshly verified and explicitly non-activating');
$empty = Layout::admin('Packages', '<p>Content</p>', '/admin/packages', null);
uiCheck(!str_contains($empty, 'action="/admin/logout"'), 'No logout action without valid CSRF');
uiCheck(str_contains($empty, 'href="/admin/packages" aria-current="page"'), 'Packages highlighted');

$guest = Layout::guest('Sign in <unsafe>', '<p>Content</p>');
uiCheck(str_contains($guest, 'Sign in &lt;unsafe&gt;'), 'Guest title escaped');
uiCheck(!str_contains($guest, 'class="admin-sidebar"'), 'Guest view never shows authenticated nav');

$member = Layout::member('Join', '<p>Existing member form</p>');
uiCheck(str_contains($member, 'Existing member form'), 'Member form inserted');
uiCheck(str_contains($member, 'class="auth-panel"'), 'Unified member form styling');

$pageEditorJs=(string)file_get_contents(dirname(__DIR__).'/public/assets/page-editor.js');
uiCheck(str_contains($pageEditorJs,'titlePreview.textContent = titleField.value;')
    && str_contains($pageEditorJs,'bodyPreview.textContent = bodyField.value;')
    && !str_contains($pageEditorJs,'innerHTML')
    && !str_contains($pageEditorJs,'fetch(')
    && !str_contains($pageEditorJs,'localStorage'),
    'Unsaved page preview is script-free text projection with no automatic network or storage writes');
$css = file_get_contents(dirname(__DIR__) . '/public/assets/style.css');
uiCheck(str_contains((string)$css,'.page-live-preview')
    && str_contains((string)$css,'white-space:pre-wrap'),
    'Page editor preview preserves whitespace without unescaped HTML');
uiCheck(is_string($css) && str_contains($css, 'prefers-reduced-motion'), 'Reduced-motion preferences respected');
uiCheck(is_string($css) && str_contains($css, '@media(max-width:480px)'), 'Small-screen responsive grid');
uiCheck(str_contains((string)$css,'.owner-work-grid')
    && str_contains((string)$css,'.owner-work-item:focus-visible')
    && str_contains((string)$css,'@media(max-width:900px)')
    && str_contains((string)$css,'@media(max-width:480px)'),
    'Owner work overview is accessible and responsive on shared-host mobile screens');
uiCheck(str_contains((string)$css,'.setup-guide-list')
    && str_contains((string)$css,'.setup-guide-progress')
    && str_contains((string)$css,'.admin-nav-group')
    && str_contains((string)$css,'.admin-nav-help'),
    'Guided setup and organized navigation have responsive accessible styling');
uiCheck(is_string($css) && !str_contains($css, '@import'), 'No external stylesheet import');

$liteNav=\AdultCore\UI\Layout::admin('Dashboard','<p>Welcome</p>','/admin',null,'lite');
uiCheck(str_contains($liteNav,'Pro Version Only')&&str_contains($liteNav,'aria-disabled="true"'),'Lite admin displays disabled Pro-only controls');
uiCheck(str_contains($liteNav,'href="https://cajunwebpro.com"'),'Lite admin upgrade links to placeholder owner website');
uiCheck(str_contains($liteNav,'href="/admin/upgrade"'),'Lite admin offers an in-place edition upgrade workflow');
$proNav=\AdultCore\UI\Layout::admin('Dashboard','<p>Welcome</p>','/admin',null,'pro');
uiCheck(str_contains($proNav,'In development')&&!str_contains($proNav,'Pro Version Only'),'Pro admin shows not-yet-implemented features without upgrade pitch');
echo "Passed $checks UI design-system checks.\n";
