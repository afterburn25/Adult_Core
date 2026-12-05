<?php

declare(strict_types=1);
require dirname(__DIR__) . '/src/Support/Autoload.php';
use AdultCore\Website\PageRepository;
use AdultCore\Website\PageRevisionSchema;
use AdultCore\Website\PageNavigationSchema;
use AdultCore\Website\SiteIdentity;
use AdultCore\Website\SiteIdentitySchema;
use AdultCore\UI\Layout;
use AdultCore\Member\MemberAccounts;
use AdultCore\Member\MemberDirectory;
use AdultCore\Membership\MemberLibrary;
use AdultCore\Member\MemberSession;
use AdultCore\Member\EmailDelivery;
use AdultCore\Member\MemberEmailSchema;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Member\MemberPasswordChange;
use AdultCore\Member\MemberSessionRevocation;
use AdultCore\Member\MemberProfileSchema;
use AdultCore\Member\MemberProfiles;
use AdultCore\Member\PasswordRecoverySchema;
$checks = 0;
function claim(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
PageRepository::validate('home','Hello','Safe plain text','published');claim(true,'Valid home page');
claim(SiteIdentitySchema::VERSION==='m20_local_site_identity_v1',
    'Local brand schema version is separate from vendor licensing');
claim(SiteIdentity::validateName(' Local <Brand> & More ')==='Local <Brand> & More',
    'Local UTF-8 branding accepts punctuation that public renderer escapes');
foreach (['x','  ',str_repeat('X',121),"Invalid\nName","Bad\0Name",'Trailing'."\0"] as $badName) {
    try {
        SiteIdentity::validateName($badName);
        throw new RuntimeException('Invalid local branding accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Invalid local branding accepted.','Unsafe brand denied');
    }
}
claim(PageRevisionSchema::VERSION==='m16_page_revisions_v1','Page revision migration has distinct version');
claim(PageNavigationSchema::VERSION==='m17_page_navigation_v1','Navigation migration has distinct version');
PageRepository::validateNavigation(false,0);
PageRepository::validateNavigation(true,999);
foreach ([-1,1000] as $position) {
    try {
        PageRepository::validateNavigation(true,$position);
        throw new RuntimeException('Out-of-range menu order accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Out-of-range menu order accepted.','Bad menu order rejected');
    }
}
PageRepository::validate('about-us','About us','A','draft');claim(true,'Valid slug');
// Two published pages may share a title. Active navigation must follow the
// route slug, never the title, even on a protected owner preview.
$duplicateTitleMenu=[
    ['slug'=>'one','title'=>'Shared name'],
    ['slug'=>'two','title'=>'Shared name'],
];
$activeNav=Layout::site('Shared name','Safe body',$duplicateTitleMenu,'Local site',false,[],false,'two');
claim(substr_count($activeNav,'aria-current="page"')===1
    && str_contains($activeNav,'href="/p/two" aria-current="page"')
    && !str_contains($activeNav,'href="/p/one" aria-current="page"'),
    'Duplicate titles cannot create two active navigation links');
$unboundNav=Layout::site('Shared name','Safe body',$duplicateTitleMenu,'Local site');
claim(!str_contains($unboundNav,'aria-current="page"'),
    'Title matches alone never mark a public route active');
foreach ([['UPPER','Title','Body','draft'],['bad/slash','Title','Body','draft'],['a','Title','Body','hidden'],['a','','Body','draft'],['a',str_repeat('x',191),'Body','draft'],['a','Title',str_repeat('x',30001),'draft']] as $case) {
    try { PageRepository::validate(...$case); throw new RuntimeException('Invalid page accepted'); }
    catch (RuntimeException $e) { claim($e->getMessage() !== 'Invalid page accepted', 'Page input rejected'); }
}
MemberAccounts::validate('user@example.com','a-long-strong-password');claim(true,'Valid member details');
claim(MemberProfileSchema::VERSION==='m22_private_member_profiles_v1',
    'Member private profile marker is independent of membership entitlements');
claim(MemberProfiles::validateDisplayName(' Private <Pixie> ')==='Private <Pixie>',
    'Private member display name is validated and trimmed');
foreach (['a','  ',str_repeat('X',101),"Bad\nName",'Bad'."\0",'Invalid'."\x7f"] as $badDisplayName) {
    try {
        MemberProfiles::validateDisplayName($badDisplayName);
        throw new RuntimeException('Invalid private member display name accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Invalid private member display name accepted.',
            'Unsafe display names rejected before database changes');
    }
}
$memberDashboard=Layout::memberAccountDashboard(
    'member+<private>@example.test','pending<script>alert(1)</script>',false,true,
    'Private <Pixie>','<section id="local-records">Safe local records</section>','',true,
    'csrf&quot;fixture'
);
claim(str_contains($memberDashboard,'data-member-account-dashboard')
    && str_contains($memberDashboard,'Account at a glance')
    && str_contains($memberDashboard,'What would you like to do?')
    && str_contains($memberDashboard,'Membership and billing'),
    'Member home is a semantic task-oriented dashboard');
claim(str_contains($memberDashboard,'member+&lt;private&gt;@example.test')
    && str_contains($memberDashboard,'pending&lt;script&gt;alert(1)&lt;/script&gt;')
    && str_contains($memberDashboard,'Private &lt;Pixie&gt;')
    && !str_contains($memberDashboard,'<script>alert(1)</script>'),
    'Member dashboard escapes account-owned identity and state');
foreach (['/members/library','/members/notifications','/members/profile','/members/email','/members/password',
    '/members/sessions','/members/creator','/members/report'] as $memberRoute) {
    claim(str_contains($memberDashboard,'href="'.$memberRoute.'"'),
        'Member dashboard exposes authorized task route '.$memberRoute);
}
claim(str_contains($memberDashboard,'Email confirmation does not verify age or grant membership access.')
    && str_contains($memberDashboard,'not age, payment or content approval')
    && str_contains($memberDashboard,'A recorded state never replaces age, consent, moderation or entitlement checks.')
    && str_contains($memberDashboard,'id="local-records"'),
    'Dashboard keeps local account, email, billing and entitlement evidence distinct');
$limitedMemberDashboard=Layout::memberAccountDashboard(
    'member@example.test','active',true,false,null,'<p>No records</p>','',false,str_repeat('a',64)
);
claim(!str_contains($limitedMemberDashboard,'href="/members/profile"')
    && !str_contains($limitedMemberDashboard,'href="/members/creator"')
    && str_contains($limitedMemberDashboard,'Private member profiles require local site setup.'),
    'Unavailable profile and unauthorized creator actions are not offered');
$memberDashboardShell=Layout::member('Member account',$memberDashboard,false,false,true);
claim(str_contains($memberDashboardShell,'class="member-site member-dashboard-page"')
    && str_contains($memberDashboardShell,'member-dashboard-panel')
    && str_contains($memberDashboardShell,'href="#main-content"'),
    'Member dashboard uses the spacious accessible member shell');
$memberDashboardCss=(string)file_get_contents(dirname(__DIR__).'/public/assets/style.css');
claim(str_contains($memberDashboardCss,'.member-action-grid')
    && str_contains($memberDashboardCss,'.member-action-card:focus-visible')
    && str_contains($memberDashboardCss,'@media(max-width:480px)')
    && str_contains($memberDashboardCss,'.member-history-content dl'),
    'Member dashboard supplies keyboard focus and narrow-screen layouts');
$emailHealthRoot=sys_get_temp_dir().'/adult-core-email-check-'.bin2hex(random_bytes(8));
if (!mkdir($emailHealthRoot,0700) || !mkdir($emailHealthRoot.'/config',0700)) {
    throw new RuntimeException('Disposable email health fixture failed.');
}
try {
    claim(!\AdultCore\Support\SiteHealth::memberEmailConfigured($emailHealthRoot),
        'Absent local email transport does not count as configured');
    file_put_contents($emailHealthRoot.'/config/email.php',
        "<?php return ['enabled'=>true,'from'=>'sender@example.test','base_url'=>'https://example.test'];");
    claim(\AdultCore\Support\SiteHealth::memberEmailConfigured($emailHealthRoot)
        ===function_exists('mail'),
        'Configured mail needs host PHP mail function without sending an email');
    file_put_contents($emailHealthRoot.'/config/email.php',
        "<?php return ['enabled'=>true,'from'=>'sender@example.test','base_url'=>'https://example.test','transport'=>'smtp','smtp'=>['host'=>'smtp.example.test','port'=>587,'encryption'=>'starttls','username'=>'fixture','password'=>'fixture-secret','timeout'=>10]];");
    chmod($emailHealthRoot.'/config/email.php',0600);
    claim(\AdultCore\Support\SiteHealth::memberEmailConfigured($emailHealthRoot)
        ===(function_exists('stream_socket_client')&&extension_loaded('openssl')),
        'Configured SMTP health needs socket and OpenSSL runtime without contacting provider');
    $linked=$emailHealthRoot.'/config/email-linked.php';
    if (@link($emailHealthRoot.'/config/email.php',$linked)) {
        claim(!\AdultCore\Support\SiteHealth::memberEmailConfigured($emailHealthRoot),
            'Multiply linked SMTP credential configuration is refused');
        unlink($linked);
    }
    file_put_contents($emailHealthRoot.'/config/email.php',
        "<?php return ['enabled'=>true,'from'=>'invalid-sender','base_url'=>'http://example.test'];");
    claim(!\AdultCore\Support\SiteHealth::memberEmailConfigured($emailHealthRoot),
        'Invalid sender or HTTP-only origin must fail health safely');
} finally {
    @unlink($emailHealthRoot.'/config/email.php');
    @rmdir($emailHealthRoot.'/config');
    @rmdir($emailHealthRoot);
}

$publicRouter=(string)file_get_contents(dirname(__DIR__).'/public/index.php');
claim(str_contains($publicRouter,"'/members/password'")
    && str_contains($publicRouter,"'/members/sessions'")
    && str_contains($publicRouter,"'/members/profile'")
    && str_contains($publicRouter,"'/members/notifications'")
    && str_contains($publicRouter,'MemberController($root,false,$purchaseProvider)')
    && str_contains($publicRouter,'str_starts_with($path,\'/downloads/\')')
    && str_contains($publicRouter,'PrivateDownloadController($root,$purchaseProvider)'),
    'Member password security URL is dispatched through real public site router');
$memberDirectorySource=(string)file_get_contents(dirname(__DIR__).'/src/Member/MemberDirectory.php');
claim(str_contains($memberDirectorySource,"WHERE role='member'")
    && str_contains($memberDirectorySource,'ORDER BY id DESC LIMIT 51')
    && !str_contains($memberDirectorySource,'password_hash')
    && !str_contains($memberDirectorySource,'ac_age_verifications')
    && !str_contains($memberDirectorySource,'ac_memberships'),
    'Read-only member directory returns no credentials or entitlement records');
$emptyLibrary=MemberLibrary::render([]);
claim(str_contains($emptyLibrary,'No content is currently available')
    && str_contains($emptyLibrary,'role="search"')
    && str_contains($emptyLibrary,'for="member-library-query"')
    && str_contains($emptyLibrary,'for="member-library-access"')
    && !str_contains($emptyLibrary,'<img'), 'Unverified member library is neutral, searchable and text-only');
$escapedLibrary=MemberLibrary::render([['id'=>12,'title'=>'<script>secret</script>','visibility'=>'paid']]);
claim(!str_contains($escapedLibrary,'<script>') && str_contains($escapedLibrary,'&lt;script&gt;')
    && str_contains($escapedLibrary,'Paid membership')
    && str_contains($escapedLibrary,'href="/members/library/12"')
    && !str_contains($escapedLibrary,'/media/'),
    'Private library escapes titles and links only to guarded gallery details');
$pagedLibrary=MemberLibrary::render(
    [['id'=>42,'title'=>'Older authorized item','visibility'=>'members']],false,42,true
);
claim(str_contains($pagedLibrary,'href="/members/library?before=42"')
    && str_contains($pagedLibrary,'href="/members/library">Newest approved content</a>')
    && str_contains($pagedLibrary,'aria-label="Private library pages"'),
    'Private library renders bounded older/newest keyset navigation');
$searchedLibrary=MemberLibrary::render(
    [['id'=>42,'title'=>'Private <Match>','visibility'=>'paid']],false,42,true,
    '  Private   <Match>  ','paid'
);
claim(str_contains($searchedLibrary,'value="Private &lt;Match&gt;"')
    && str_contains($searchedLibrary,'Title contains “Private &lt;Match&gt;”')
    && str_contains($searchedLibrary,'value="paid" selected')
    && !str_contains($searchedLibrary,'<Match>'),
    'Private library search state is normalized, escaped and visibly retained');
claim(str_contains($searchedLibrary,
        'href="/members/library?q=Private%20%3CMatch%3E&amp;access=paid&amp;before=42"')
    && str_contains($searchedLibrary,
        'href="/members/library?q=Private%20%3CMatch%3E&amp;access=paid">Newest matching content</a>')
    && str_contains($searchedLibrary,'Older matching content</a>'),
    'Authorized keyset continuation preserves title and access discovery state');
$noSearchMatches=MemberLibrary::render([],false,null,false,'not here','members');
claim(str_contains($noSearchMatches,'No approved content matches this search and access filter')
    && str_contains($noSearchMatches,'href="/members/library">Clear search and filters</a>')
    && !str_contains($noSearchMatches,'before='),
    'Empty discovery results remain neutral and offer a complete reset');
claim(MemberLibrary::searchTerm("  one\t two  ")==='one two'
    && MemberLibrary::searchTerm('  ')===null
    && MemberLibrary::accessFilter(null)==='all'
    && MemberLibrary::accessFilter('purchase',true)==='purchase',
    'Library discovery values have stable normalization and defaults');
foreach ([[['array']], ["bad\nquery"], [str_repeat('x',81)]] as $badSearch) {
    try {
        MemberLibrary::searchTerm($badSearch[0]);
        throw new RuntimeException('Invalid private library search accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Invalid private library search accepted.',
            'Malformed private library search is rejected');
    }
}
foreach (['unknown','purchase'] as $badFilter) {
    try {
        MemberLibrary::accessFilter($badFilter,false);
        throw new RuntimeException('Invalid private library filter accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Invalid private library filter accepted.',
            'Unavailable private library access filter is rejected');
    }
}
$emptyOlderLibrary=MemberLibrary::render([],false,null,true);
claim(str_contains($emptyOlderLibrary,'No older approved content')
    && str_contains($emptyOlderLibrary,'href="/members/library"'),
    'Empty older library pages provide a neutral newest-page return');
try {
    MemberLibrary::render([],false,0);
    throw new RuntimeException('Invalid private library render cursor accepted.');
} catch (RuntimeException $e) {
    if ($e->getMessage()==='Invalid private library render cursor accepted.') throw $e;
}
$detailPage=MemberLibrary::renderDetail([
    'id'=>12,'title'=>'<img src=x onerror=alert(1)>','visibility'=>'paid',
    'media'=>[
        ['id'=>19,'mime_type'=>'image/jpeg'],
        ['id'=>20,'mime_type'=>'text/html'],
        ['id'=>21,'mime_type'=>'image/svg+xml'],
    ],
]);
claim(str_contains($detailPage,'&lt;img src=x onerror=alert(1)&gt;')
    && !str_contains($detailPage,'<img src=x')
    && str_contains($detailPage,'src="/media/19"')
    && !str_contains($detailPage,'/media/20')
    && !str_contains($detailPage,'/media/21')
    && str_contains($detailPage,'/members/report?id=12'),
    'Private gallery escapes metadata and renders only guarded safe image URLs');
claim(str_contains(MemberLibrary::renderDetail([
    'id'=>99,'title'=>'Empty gallery','media'=>[],
]),'no approved images'), 'Approved text-only empty galleries render safely');

$hlsGallery=MemberLibrary::renderDetail([
    'id'=>23,'title'=>'Safe <video>','visibility'=>'members',
    'media'=>[
        ['id'=>30,'mime_type'=>'application/vnd.apple.mpegurl'],
        ['id'=>31,'mime_type'=>'video/mp4'],
        ['id'=>32,'mime_type'=>'text/html'],
        ['id'=>33,'mime_type'=>'image/png'],
    ],
]);
claim(str_contains($hlsGallery,'Safe &lt;video&gt;')
    && str_contains($hlsGallery,'<video controls playsinline preload="none"')
    && str_contains($hlsGallery,'src="/video/30/master.m3u8"')
    && str_contains($hlsGallery,'type="application/vnd.apple.mpegurl"')
    && str_contains($hlsGallery,'src="/media/33"')
    && !str_contains($hlsGallery,'/video/31')
    && !str_contains($hlsGallery,'/video/32')
    && !str_contains($hlsGallery,'autoplay')
    && !str_contains($hlsGallery,'/storage/')
    && str_contains($hlsGallery,'/members/report?id=23'),
    'Native HLS player embeds only trusted numeric authenticated routes without auto-play');
claim(str_contains($publicRouter,"media-src 'self'")
    && !str_contains($publicRouter,"media-src *"),
    'Public-site CSP authorizes only same-origin authenticated media');
try {
    MemberLibrary::renderDetail(['id'=>0,'title'=>'Invalid','media'=>[]]);
    throw new RuntimeException('Invalid gallery accepted');
} catch (RuntimeException $e) {
    claim($e->getMessage()!=='Invalid gallery accepted',
        'Invalid gallery data rejected by renderer');
}
foreach ([['no-email','strong-passphrase'],['user@example.com','short'],['user@example.com',str_repeat('p',73)]] as $case) {
    try { MemberAccounts::validate(...$case); throw new RuntimeException('Bad registration accepted'); }
    catch (RuntimeException $e) { claim($e->getMessage() !== 'Bad registration accepted', 'Invalid registration rejected'); }
}
claim(MemberEmailSchema::VERSION==='m9_member_email_v1','Email schema has a distinct migration version');
claim(PasswordRecoverySchema::VERSION==='m10_member_recovery_v1','Recovery schema migration version');
PasswordRecovery::validatePassword('new-strong-password');claim(true,'Recovery password valid');
claim(MemberSessionRevocation::validateCurrentPassword('long-current-password')
    ==='long-current-password','Member device revocation requires a current password');
foreach ([null,'',str_repeat('x',73)] as $badRevocationPassword) {
    try {
        MemberSessionRevocation::validateCurrentPassword($badRevocationPassword);
        throw new RuntimeException('Bad device revocation password accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Bad device revocation password accepted.',
            'Empty/oversized device revocation passwords are rejected');
    }
}
MemberPasswordChange::validateInput('current-long-password','new-long-password','new-long-password');
claim(true,'Member self-service password fields validated before database writes');
foreach ([
    ['','a-valid-new-password','a-valid-new-password'],
    ['current-long-password','short','short'],
    ['current-long-password','new-long-password','other-long-password'],
    ['current-long-password',str_repeat('x',73),str_repeat('x',73)],
] as $invalidPasswordChange) {
    try {
        MemberPasswordChange::validateInput(...$invalidPasswordChange);
        throw new RuntimeException('Invalid member password change accepted.');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Invalid member password change accepted.',
            'Invalid own-password change is refused');
    }
}
foreach (['short',str_repeat('x',73)] as $bad) {
    try { PasswordRecovery::validatePassword($bad); throw new RuntimeException('Invalid recovery password accepted'); }
    catch (RuntimeException $e) { claim($e->getMessage() !== 'Invalid recovery password accepted','Weak recovery passwords refused'); }
}
EmailDelivery::validateConfig(['enabled'=>true,'base_url'=>'https://example.com','from'=>'accounts@example.com']);
claim(true,'Valid HTTPS email origin');
EmailDelivery::validateConfig([
    'enabled'=>true,'base_url'=>'https://example.com','from'=>'accounts@example.com','transport'=>'smtp',
    'smtp'=>['host'=>'smtp.example.com','port'=>587,'encryption'=>'starttls',
        'username'=>'account','password'=>'private-app-password','timeout'=>10],
]);
claim(EmailDelivery::workerAlerts([
    'enabled'=>true,'base_url'=>'https://example.com','from'=>'accounts@example.com','transport'=>'mail',
    'worker_alerts'=>['enabled'=>true,'minimum_interval_seconds'=>300],
])===['enabled'=>true,'minimum_interval_seconds'=>300],
    'Pro worker email alerts require an explicit bounded opt-in');
foreach ([299,86401] as $interval) {
    try {
        EmailDelivery::validateConfig(['enabled'=>true,'base_url'=>'https://example.com',
            'from'=>'accounts@example.com','worker_alerts'=>[
                'enabled'=>true,'minimum_interval_seconds'=>$interval]]);
        throw new RuntimeException('Unsafe worker alert interval accepted');
    } catch (RuntimeException $error) {
        claim(str_contains($error->getMessage(),'worker alert'),'Worker alert interval is bounded');
    }
}
claim(EmailDelivery::transport([
    'enabled'=>true,'base_url'=>'https://example.com','from'=>'accounts@example.com','transport'=>'smtp',
    'smtp'=>['host'=>'127.0.0.1','port'=>2525,'encryption'=>'none','timeout'=>2],
])==='smtp','Loopback-only local SMTP relay can be selected without remote plaintext');
foreach (['http://example.com','https://example.com/path','https://example.com?param=1','https://user@example.com','https://example.com:8080','https://example.com/'] as $invalid) {
    try { EmailDelivery::validateConfig(['enabled'=>true,'base_url'=>$invalid,'from'=>'accounts@example.com']); throw new RuntimeException('Unsafe email origin accepted'); }
    catch (RuntimeException $e) { claim($e->getMessage() !== 'Unsafe email origin accepted','Unsafe email origin rejected'); }
}
foreach ([
    ['host'=>'smtp.example.com','port'=>25,'encryption'=>'none'],
    ['host'=>'smtp.example.com','port'=>0,'encryption'=>'starttls'],
    ['host'=>'smtp.example.com','port'=>587,'encryption'=>'optional'],
    ['host'=>'smtp.example.com','port'=>587,'encryption'=>'starttls','username'=>'only-user'],
    ['host'=>'bad/host','port'=>587,'encryption'=>'starttls'],
] as $invalidSmtp) {
    try {
        EmailDelivery::validateConfig(['enabled'=>true,'base_url'=>'https://example.com',
            'from'=>'accounts@example.com','transport'=>'smtp','smtp'=>$invalidSmtp]);
        throw new RuntimeException('Unsafe SMTP configuration accepted');
    } catch (RuntimeException $e) {
        claim($e->getMessage()!=='Unsafe SMTP configuration accepted','Unsafe SMTP configuration rejected');
    }
}
// Session tests use an isolated test directory and can run without MySQL.
$root = sys_get_temp_dir().'/ac-member-session-'.bin2hex(random_bytes(5));
mkdir($root);mkdir($root.'/storage');
MemberSession::start($root,false);claim(MemberSession::id()===null,'Anonymous by default');
$csrf=MemberSession::csrf();claim(MemberSession::csrfValid($csrf),'CSRF accepted');
claim(!MemberSession::csrfValid(str_repeat('f',64)),'CSRF rejected');
MemberSession::login(27,3);claim(MemberSession::id()===27,'Member login established');
claim(MemberSession::generation()===3,'Member session generation recorded');
MemberSession::revoke();claim(MemberSession::id()===null,'Member session manually revoked');
MemberSession::markPasswordChanged();
claim(MemberSession::takePasswordChanged(),'Post-rotation notice shown to correct member session');
claim(!MemberSession::takePasswordChanged(),'Rotation success notice is one-time');
MemberSession::markAllDevicesSignedOut();
claim(MemberSession::takeAllDevicesSignedOut(),'Member session revocation notice comes from server state');
claim(!MemberSession::takeAllDevicesSignedOut(),'Member device revocation notice is one-use');
MemberSession::markProfileSaved();
claim(MemberSession::takeProfileSaved(),'Profile confirmation originates in member session');
claim(!MemberSession::takeProfileSaved(),'Private profile confirmation cannot be replayed');
MemberSession::login(27,4);claim(MemberSession::generation()===4,'Member re-login advances generation');
MemberSession::logout();claim(session_status()===PHP_SESSION_NONE,'Session destroyed');
foreach (glob($root.'/storage/member-sessions/*') ?: [] as $f) unlink($f);
rmdir($root.'/storage/member-sessions');rmdir($root.'/storage');rmdir($root);
$localGallery=MemberLibrary::renderDetail(['id'=>23,'title'=>'Synthetic video','media'=>[['id'=>42,'mime_type'=>'application/vnd.apple.mpegurl']]],true);
claim(str_contains($localGallery,'data-private-hls="/video/42/master.m3u8"')
    &&str_contains($localGallery,'Prepare private video')&&!str_contains($localGallery,'<source'),
    'Optional verified player does not fetch a source until member interaction');
claim(\AdultCore\Pro\HlsBrowserRuntime::read('/nonexistent-fixture')===null,
    'Missing optional local browser runtime fails closed');

echo "Passed $checks site/member foundation checks.\n";
