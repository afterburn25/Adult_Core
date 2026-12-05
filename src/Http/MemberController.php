<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\LoginRateLimiter;
use AdultCore\Creator\CreatorSchema;
use AdultCore\Creator\CreatorDraftReview;
use AdultCore\Creator\CreatorReviewSchema;
use AdultCore\Creator\CreatorFeedbackSchema;
use AdultCore\Creator\CreatorFeedbackHistory;
use AdultCore\Creator\CreatorMediaIntake;
use AdultCore\Creator\CreatorMediaSchema;
use AdultCore\Creator\CreatorTakedownCases;
use AdultCore\Creator\CreatorTakedownSchema;
use AdultCore\Creator\CreatorTakedownAppeals;
use AdultCore\Creator\CreatorTakedownAppealSchema;
use AdultCore\Creator\CreatorVideoIntake;
use AdultCore\Creator\CreatorVideoSchema;
use AdultCore\Creator\PrivateVideoIntakeStorage;
use AdultCore\Creator\LocalCreators;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallInput;
use AdultCore\Member\MemberAccounts;
use AdultCore\Member\MemberSchema;
use AdultCore\Member\MemberEmailSchema;
use AdultCore\Member\PasswordRecovery;
use AdultCore\Member\MemberPasswordChange;
use AdultCore\Member\MemberSessionRevocation;
use AdultCore\Member\MemberProfileSchema;
use AdultCore\Member\MemberProfiles;
use AdultCore\Member\MemberNotificationSchema;
use AdultCore\Member\MemberNotifications;
use AdultCore\Member\PasswordRecoverySchema;
use AdultCore\Member\EmailConfirmations;
use AdultCore\Member\EmailDelivery;
use AdultCore\Member\MemberSession;
use AdultCore\Member\MemberCollectionsSchema;
use AdultCore\Member\ViewingHistory;
use AdultCore\Member\ViewingHistorySchema;
use AdultCore\Moderation\ModerationRepository;
use AdultCore\Moderation\ModerationSchema;
use AdultCore\Media\PrivateMedia;
use AdultCore\Membership\MemberLibrary;
use AdultCore\Membership\MemberSavedContent;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Pro\PrivateVideoAccess;
use AdultCore\Pro\VideoAssetBinding;
use AdultCore\Membership\MembershipSchema;
use AdultCore\Membership\MemberSubscriptionSummary;
use AdultCore\UI\Layout;
use AdultCore\Theme\ThemePublicPresentation;
use PDO;
use RuntimeException;
use Throwable;

/** Registration and private account shell. Content is NEVER unlocked based on signup alone. */
final class MemberController
{
    private ?PDO $themePdo = null;

    public function __construct(
        private readonly string $root,
        private readonly bool $enableVerifiedBilling=false,
        private readonly ?string $verifiedPurchaseProvider=null
    ) {}

    public function handle(string $path, string $method): void
    {
        // Login, reset and email-confirmation forms can carry opaque tokens;
        // no member route may be cached by browsers or shared proxies.
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $https = in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on','1'], true);
        // Public-host requests proxied from loopback are not local HTTP
        // development. Never accept untrusted forwarded TLS headers.
        if (!InstallInput::secureRequest($_SERVER)) { $this->view(403,'HTTPS required','<p>Membership accounts require HTTPS.</p>'); return; }
        try {
            MemberSession::start($this->root, $https);
            $pdo = Connection::open($this->root);
            $this->themePdo = $pdo;
            $migration = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $migration->execute([MemberSchema::VERSION]);
            if ((int)$migration->fetchColumn() !== 1) {
                $this->view(503,'Not ready','<p>Membership registration is not enabled yet.</p>'); return;
            }
            $emailMigration = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $emailMigration->execute([MemberEmailSchema::VERSION]);
            if ((int)$emailMigration->fetchColumn() !== 1) {
                $this->view(503,'Setup required','<p>Apply the latest additive database migrations from the admin dashboard.</p>'); return;
            }
            $recoveryMigration = $pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
            $recoveryMigration->execute([PasswordRecoverySchema::VERSION]);
            if ((int)$recoveryMigration->fetchColumn() !== 1) {
                $this->view(503,'Setup required','<p>Apply the latest member security migration from /admin/setup.</p>'); return;
            }
            $accounts = new MemberAccounts($pdo);
            if ($path === '/members/subscriptions/cancel') {
                if (!$this->enableVerifiedBilling) { $this->view(404,'Not found','<p>Page not found.</p>'); return; }
                if ($method!=='POST') { $this->denyMethod('POST'); return; }
                $member=$this->member($accounts);
                if ($member===null) { $this->redirect('/members/login'); return; }
                if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                    $this->view(403,'Invalid token','<p>Reload your account and retry.</p>'); return;
                }
                $contract=$_POST['contract']??null;$generation=MemberSession::generation();
                if(!is_string($contract)||preg_match('/^[1-9][0-9]{0,17}$/D',$contract)!==1||$generation===null
                    ||!(new \AdultCore\Billing\SubscriptionCancellationRequests($pdo,true))->request((int)$member['id'],$generation,(int)$contract)){
                    $this->view(404,'Request unavailable','<p>Unable to submit this request.</p>');return;
                }
                $this->redirect('/members');return;
            }
            if ($path === '/members/recover' || $path === '/members/recover/reset') {
                $this->recovery($pdo, $path, $method);
                return;
            }
            if ($path === '/members/email/confirm') {
                if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
                $token = $method==='GET' ? ($_GET['token']??null) : ($_POST['token']??null);
                if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D',$token)!==1) {
                    $this->view(400,'Email confirmation','<p>Invalid or expired confirmation link.</p>'); return;
                }
                if ($method==='GET') {
                    // Email scanners and browser link previews must NEVER consume the token.
                    $this->view(200,'Confirm email address','<p>To confirm ownership of this email address, press Confirm. This does not verify your age or unlock content.</p>'
                        .'<form method="post" action="/members/email/confirm" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                        .'<input type="hidden" name="token" value="'.self::e($token).'">'
                        .'<button class="install-button" type="submit">Confirm email address</button></form>');
                    return;
                }
                if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                    $this->view(403,'Invalid token','<p>Reload the confirmation link and retry.</p>'); return;
                }
                $ok=(new EmailConfirmations($pdo))->confirm($token);
                $this->view($ok?200:400,'Email confirmation', $ok
                    ? '<p>Your email address is confirmed. This does not verify age or grant membership access.</p><p><a href="/members/login">Sign in</a></p>'
                    : '<p>Invalid or expired confirmation link. Sign in to request another link.</p>');
                return;
            }
            if ($path === '/members/email') {
                $this->emailConfirmation($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/logout') {
                if ($method !== 'POST') { $this->denyMethod('POST'); return; }
                if (!MemberSession::csrfValid($_POST['csrf'] ?? null)) { $this->view(403,'Invalid token','<p>Reload and retry.</p>'); return; }
                MemberSession::logout(); $this->redirect('/'); return;
            }
            if ($path === '/members/password') {
                $this->changePassword($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/sessions') {
                $this->revokeDevices($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/hls-runtime.js') {
                if ($method!=='GET') {header('Allow: GET');http_response_code(405);return;}
                $member=$this->member($accounts);
                $manager=new LicenseManager($this->root);
                $license=$manager->config();
                $runtime=$member!==null&&($license['edition']??null)==='pro'
                    &&$manager->status()==='valid'
                    ?\AdultCore\Pro\HlsBrowserRuntime::read($this->root):null;
                if($runtime===null){http_response_code(404);return;}
                header('Content-Type: application/javascript; charset=UTF-8');
                header('Cross-Origin-Resource-Policy: same-origin');
                header('Content-Length: '.strlen($runtime));
                echo $runtime;return;
            }
            if ($path === '/members/profile') {
                $this->profile($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/notifications') {
                $this->notifications($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/creator') {
                $this->creatorWorkspace($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/report') {
                $this->report($pdo, $method, $accounts);
                return;
            }
            if ($path === '/members/saved') {
                $this->savedContent($pdo,$method,$accounts);
                return;
            }
            if ($path === '/members/history') {
                $this->viewingHistory($pdo,$method,$accounts);
                return;
            }
            if (str_starts_with($path, '/members/library/')) {
                if ($method !== 'GET') { $this->denyMethod('GET'); return; }
                if (preg_match('#^/members/library/([1-9][0-9]{0,17})$#D', $path, $match) !== 1) {
                    $this->view(404,'Not found','<p>Gallery unavailable.</p>'); return;
                }
                $member=$this->member($accounts);
                if ($member===null) { $this->redirect('/members/login'); return; }
                // Never advertise a video for Lite, an unsigned Pro
                // installation, an unbound asset or an ineligible member.
                // The HLS HTTP route performs fresh checks on EVERY segment.
                $videoEligible=null;
                $licensed=(new LicenseManager($this->root))->config();
                $purchasesEnabled=$this->verifiedPurchaseProvider!==null
                    &&($licensed['edition']??null)==='pro';
                if (($licensed['edition']??null)==='pro') {
                    $generation=MemberSession::generation();
                    if (is_int($generation)) {
                        $memberId=(int)$member['id'];
                        $videoAccess=new PrivateVideoAccess($pdo,$purchasesEnabled,false,
                            $this->verifiedPurchaseProvider);
                        $bindings=new VideoAssetBinding($this->root,$pdo);
                        $videoEligible=static fn(int $assetId):bool =>
                            $videoAccess->authorize($memberId,$generation,$assetId)!==null
                            && $bindings->hasApprovedBinding($assetId);
                    }
                }
                $gallery=(new MemberLibrary($pdo,$purchasesEnabled,false,
                    $this->verifiedPurchaseProvider))->detail((int)$member['id'],(int)$match[1],$videoEligible);
                if ($gallery===null) {
                    // An unauthorized, unapproved or missing item is the
                    // same external response: no gallery metadata disclosure.
                    $this->view(404,'Not found','<p>Gallery unavailable.</p>'); return;
                }
                // Recording is best-effort and occurs only after the complete
                // library authorization path has returned an approved detail.
                // A history outage must never block the authorized gallery.
                try {
                    (new ViewingHistory($pdo,$purchasesEnabled,false,$this->verifiedPurchaseProvider))
                        ->recordAuthorizedView((int)$member['id'],(int)$gallery['id']);
                } catch (Throwable) {
                }
                $hasVideo=false;
                foreach($gallery['media'] as $asset)if($asset['mime_type']==='application/vnd.apple.mpegurl')$hasVideo=true;
                $purchased=($gallery['visibility']??null)==='purchase';
                $localPlayer=$hasVideo&&!$purchased&&($licensed['edition']??null)==='pro'
                    &&\AdultCore\Pro\HlsBrowserRuntime::read($this->root)!==null;
                $privateDownloads=$hasVideo&&$purchased&&$purchasesEnabled;
                $galleryHtml=MemberLibrary::renderDetail($gallery,$localPlayer,$purchasesEnabled);
                if (MemberCollectionsSchema::installed($pdo)) {
                    $saved=new MemberSavedContent($pdo,$purchasesEnabled,false,$this->verifiedPurchaseProvider);
                    $controls=$saved->controls((int)$member['id'],[$gallery]);
                    $galleryHtml.=MemberSavedContent::renderControls((int)$gallery['id'],
                        isset($controls['favorites'][(int)$gallery['id']]),$controls['collections'],
                        MemberSession::csrf(),'detail');
                }
                if($localPlayer||$privateDownloads){
                    // Only an authorized gallery loads its same-origin player
                    // or bounded purchased-download controls.
                    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; media-src 'self' blob:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
                    echo Layout::member('Private gallery',$galleryHtml,$localPlayer,$privateDownloads,false,$this->memberTheme());
                }else{
                    $this->view(200,'Private gallery',$galleryHtml);
                }
                return;
            }
            if ($path === '/members/library') {
                if ($method !== 'GET') { $this->denyMethod('GET'); return; }
                $member = $this->member($accounts);
                if ($member === null) { $this->redirect('/members/login'); return; }
                $beforeRaw=$_GET['before'] ?? null;
                if ($beforeRaw !== null && (!is_string($beforeRaw)
                    || preg_match('/^[1-9][0-9]{0,17}$/D',$beforeRaw)!==1)) {
                    $this->view(422,'Invalid library link',
                        '<p>The private-library page link is invalid. <a href="/members/library">Return to the newest approved content</a>.</p>');
                    return;
                }
                $before=is_string($beforeRaw)?(int)$beforeRaw:null;
                $licensed=(new LicenseManager($this->root))->config();
                $purchasesEnabled=$this->verifiedPurchaseProvider!==null
                    &&($licensed['edition']??null)==='pro';
                try{
                    $search=MemberLibrary::searchTerm($_GET['q']??null);
                    $access=MemberLibrary::accessFilter($_GET['access']??null,$purchasesEnabled);
                }catch(RuntimeException){
                    $this->view(422,'Invalid library search',
                        '<p>The private-library search is invalid. <a href="/members/library">Return to your approved content</a>.</p>');
                    return;
                }
                $library = (new MemberLibrary($pdo,$purchasesEnabled,false,
                    $this->verifiedPurchaseProvider))->page((int)$member['id'],$before,24,$search,$access);
                $savedControls=null;
                if (MemberCollectionsSchema::installed($pdo)) {
                    $savedControls=(new MemberSavedContent($pdo,$purchasesEnabled,false,
                        $this->verifiedPurchaseProvider))->controls((int)$member['id'],$library['items']);
                    $savedControls['csrf']=MemberSession::csrf();
                }
                $this->view(200, 'Private member library',
                    '<p>Only approved content authorized for your account appears here. '
                    . 'Unverified or unpublished content is never listed.</p>'
                    . MemberLibrary::render($library['items'],$purchasesEnabled,$library['next'],$before!==null,$search,$access,$savedControls)
                    . '<p><a href="/members/saved">View favorites and collections</a></p>'
                    . '<p><a href="/members/history">Viewing history and privacy</a></p>'
                    . '<p><a href="/members">Back to your account</a></p>',true);
                return;
            }
            if ($path === '/members') {
                if ($method !== 'GET') { $this->denyMethod('GET'); return; }
                $member = $this->member($accounts);
                if ($member === null) { $this->redirect('/members/login'); return; }
                $confirmed = (new EmailConfirmations($pdo))->verified((int)$member['id']);
                $profileText=MemberProfileSchema::installed($pdo)
                    ? (new MemberProfiles($pdo))->current((int)$member['id'])
                    : null;
                $subscriptionSchema=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
                $subscriptionSchema->execute([MembershipSchema::VERSION]);
                $subscriptionView=(int)$subscriptionSchema->fetchColumn()===1
                    ? MemberSubscriptionSummary::render((new MemberSubscriptionSummary($pdo))->forMember((int)$member['id']))
                    : '<p>Membership records have not been configured by the website administrator.</p>';
                $verifiedBillingView=$this->enableVerifiedBilling
                        ? \AdultCore\Membership\VerifiedSubscriptionSummary::render(
                            (new \AdultCore\Membership\VerifiedSubscriptionSummary($pdo,true))->forMember((int)$member['id']),null,true)
                            . \AdultCore\Billing\SubscriptionCancellationRequests::render(
                                (new \AdultCore\Billing\SubscriptionCancellationRequests($pdo,true))->forMember((int)$member['id']),MemberSession::csrf(),true)
                        : '';
                $this->view(200,'Member account',Layout::memberAccountDashboard(
                    (string)$member['email'],(string)$member['status'],$confirmed,
                    MemberProfileSchema::installed($pdo),
                    is_array($profileText)?(string)($profileText['display_name']??''):null,
                    $subscriptionView,$verifiedBillingView,
                    $this->creatorAccess($pdo,(int)$member['id']),MemberSession::csrf()
                ),true);
                return;
            }
            if (!in_array($path, ['/join','/members/login'], true)) { $this->view(404,'Not found','<p>Page not found.</p>'); return; }
            if (!in_array($method, ['GET','POST'], true)) { $this->denyMethod('GET, POST'); return; }
            if ($this->member($accounts) !== null) { $this->redirect('/members'); return; }
            $this->form($path, $method, $accounts);
        } catch (Throwable) {
            $this->view(503,'Temporarily unavailable','<p>The member service is not available.</p>');
        }
    }

    private function savedContent(PDO $pdo,string $method,MemberAccounts $accounts):void
    {
        if (!in_array($method,['GET','POST'],true)) {$this->denyMethod('GET, POST');return;}
        $member=$this->member($accounts);
        if ($member===null) {$this->redirect('/members/login');return;}
        if (!MemberCollectionsSchema::installed($pdo)) {
            $this->view(503,'Saved content setup required',
                '<p>Back up the database, then apply the latest additive migration from the administrator setup page.</p>');
            return;
        }
        $licensed=(new LicenseManager($this->root))->config();
        $purchasesEnabled=$this->verifiedPurchaseProvider!==null&&($licensed['edition']??null)==='pro';
        $saved=new MemberSavedContent($pdo,$purchasesEnabled,false,$this->verifiedPurchaseProvider);
        $memberId=(int)$member['id'];
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload your saved-content page and retry.</p>');return;
            }
            $action=$_POST['action']??null;
            if (!is_string($action)) {$this->view(422,'Invalid saved-content request','<p>Reload and retry.</p>');return;}
            $contentId=self::positiveId($_POST['content_id']??null);
            $collectionId=self::positiveId($_POST['collection_id']??null);
            try {
                $ok=match($action){
                    'favorite'=>$contentId!==null&&$saved->setFavorite($memberId,$contentId,true),
                    'unfavorite'=>$contentId!==null&&$saved->setFavorite($memberId,$contentId,false),
                    'create_collection'=>$saved->createCollection($memberId,$_POST['name']??null)>0,
                    'rename_collection'=>$collectionId!==null&&$saved->renameCollection($memberId,$collectionId,$_POST['name']??null),
                    'delete_collection'=>$collectionId!==null&&$saved->deleteCollection($memberId,$collectionId),
                    'add_collection'=>$collectionId!==null&&$contentId!==null
                        &&$saved->setCollectionItem($memberId,$collectionId,$contentId,true),
                    'remove_collection'=>$collectionId!==null&&$contentId!==null
                        &&$saved->setCollectionItem($memberId,$collectionId,$contentId,false),
                    default=>false,
                };
            } catch (RuntimeException $e) {
                $allowed=['You can keep up to 20 saved collections.','Choose a different collection name.',
                    'Collection names must be valid single-line text.','Collection names must be 2–80 UTF-8 bytes.',
                    'A collection can hold up to 200 saved items.'];
                $this->view(422,'Unable to save',
                    '<p>'.self::e(in_array($e->getMessage(),$allowed,true)?$e->getMessage():'The saved-content request is invalid.').'</p>');
                return;
            }
            if (!$ok) {
                // Missing, unowned and newly unauthorized references are
                // deliberately indistinguishable and expose no metadata.
                $this->view(404,'Saved item unavailable','<p>The saved-content request is unavailable.</p>');return;
            }
            $return=$_POST['return']??null;
            if ($return==='detail'&&$contentId!==null) {$this->redirect('/members/library/'.$contentId);return;}
            if ($return==='library') {$this->redirect('/members/library');return;}
            $this->redirect('/members/saved?result=updated');return;
        }
        $notice=($_GET['result']??null)==='updated'?'Your private saved-content list was updated.':null;
        $this->view(200,'Favorites and collections',MemberSavedContent::renderPage(
            $saved->page($memberId),MemberSession::csrf(),$notice
        ),true);
    }

    private function viewingHistory(PDO $pdo,string $method,MemberAccounts $accounts):void
    {
        if(!in_array($method,['GET','POST'],true)){$this->denyMethod('GET, POST');return;}
        $member=$this->member($accounts);
        if($member===null){$this->redirect('/members/login');return;}
        if(!ViewingHistorySchema::installed($pdo)){
            $this->view(503,'Setup required','<p>Ask the site owner to apply the viewing-history migration.</p>');return;
        }
        $licensed=(new LicenseManager($this->root))->config();
        $purchasesEnabled=$this->verifiedPurchaseProvider!==null&&($licensed['edition']??null)==='pro';
        $history=new ViewingHistory($pdo,$purchasesEnabled,false,$this->verifiedPurchaseProvider);
        $notice=null;
        if($method==='POST'){
            if(!MemberSession::csrfValid($_POST['csrf']??null)){
                $this->view(403,'Invalid token','<p>Reload your viewing-history controls and retry.</p>');return;
            }
            $action=$_POST['action']??null;
            if(!is_string($action)||!in_array($action,['enable','clear','disable'],true)){
                $this->view(422,'Invalid privacy action','<p>Reload your viewing-history controls and retry.</p>');return;
            }
            if($action==='enable'){$history->setEnabled((int)$member['id'],true);$notice='Viewing history is now on.';}
            elseif($action==='clear'){$history->clear((int)$member['id']);$notice='Viewing history was cleared.';}
            else{$history->setEnabled((int)$member['id'],false);$notice='Viewing history is off and all saved history was cleared.';}
        }
        $enabled=$history->enabled((int)$member['id']);
        $this->view(200,'Viewing history',ViewingHistory::render(
            $enabled,$history->recentAuthorized((int)$member['id']),MemberSession::csrf(),$notice
        ),true);
    }

    /**
     * A password change is security-sensitive, unlike routine member edits.
     * Require current credentials and expire every previous session. Never
     * change the member's local status, age, consent or subscription flags.
     */
    private function changePassword(PDO $pdo,string $method,MemberAccounts $accounts): void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        $error='';
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload your password form.</p>');
                return;
            }
            try {
                (new LoginRateLimiter($this->root.'/storage','member-recovery'))
                    ->consume((string)($_SERVER['REMOTE_ADDR']??'unknown'),$member['email']);
                (new MemberPasswordChange($pdo))->change((int)$member['id'],
                    $_POST['current_password']??null,$_POST['new_password']??null,
                    $_POST['confirm_password']??null);
                MemberSession::revoke();
                MemberSession::markPasswordChanged();
                $this->redirect('/members/login');
                return;
            } catch (RuntimeException $e) {
                $allowed=[
                    'Current member password is incorrect.',
                    'Choose a different member password.',
                    'New member passwords must match.',
                    'Password must be between 12 and 72 bytes.',
                    'Invalid member password fields.',
                    'Too many login attempts. Please try again later.',
                ];
                $error=in_array($e->getMessage(),$allowed,true)
                    ? $e->getMessage():'Unable to change member password.';
            } catch (Throwable) {
                $error='Unable to change member password.';
            }
        }
        $html='<p class="intro">Change the password for your own local account. '
            .'Every previously signed-in member session and pending reset token is revoked after a successful change. '
            .'Your local pending/active status does not change and this never enables adult media.</p>';
        if ($error!=='') $html.='<p role="alert" class="alert-error">'.self::e($error).'</p>';
        $html.='<section class="panel"><h2>Change your password</h2>'
            .'<form method="post" action="/members/password" class="install-form" autocomplete="off">'
            .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
            .'<label>Current password<input name="current_password" type="password" required maxlength="72" autocomplete="current-password"></label>'
            .'<label>New password<input name="new_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label>'
            .'<label>Confirm new password<input name="confirm_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label>'
            .'<button class="install-button" type="submit">Change password and sign out</button>'
            .'</form></section><p><a href="/members">Back to your account</a></p>';
        $this->view($error!==''?422:200,'Member password security',$html);
    }

    /**
     * Current-password authenticated device-wide session revocation;
     * membership and independent age/payment evidence remain untouched.
     */
    private function revokeDevices(PDO $pdo,string $method,MemberAccounts $accounts): void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        $generation=MemberSession::generation();
        if (!is_int($generation)) { $this->redirect('/members/login'); return; }
        $error='';
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload your device security form.</p>');
                return;
            }
            try {
                (new LoginRateLimiter($this->root.'/storage','member-recovery'))
                    ->consume((string)($_SERVER['REMOTE_ADDR']??'unknown'),$member['email']);
                (new MemberSessionRevocation($pdo))->revokeAll(
                    (int)$member['id'],$generation,$_POST['current_password']??null);
                MemberSession::revoke();
                MemberSession::markAllDevicesSignedOut();
                $this->redirect('/members/login');
                return;
            } catch (RuntimeException $e) {
                $allowed=[
                    'Current member password is required.',
                    'Current member password is incorrect.',
                    'Member session changed; please sign in again.',
                    'Too many login attempts. Please try again later.',
                ];
                $error=in_array($e->getMessage(),$allowed,true)
                    ? $e->getMessage():'Unable to sign out all devices.';
            } catch (Throwable) {
                $error='Unable to sign out all devices.';
            }
        }
        $html='<p class="intro">Sign out every browser and device currently using this local member account. '
            .'This requires your current password and also signs out this browser. '
            .'Your password stays the same. Outstanding reset and unconfirmed-email links are revoked. '
            .'Your pending/active member status, payment and age/consent evidence are not changed.</p>';
        if ($error!=='') $html.='<p role="alert" class="alert-error">'.self::e($error).'</p>';
        $html.='<section class="panel"><h2>Sign out of all devices</h2>'
            .'<form method="post" action="/members/sessions" class="install-form" autocomplete="off">'
            .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
            .'<label>Current password<input name="current_password" type="password" required maxlength="72" autocomplete="current-password"></label>'
            .'<button class="install-button" type="submit">Sign out all member sessions</button>'
            .'</form></section><p><a href="/members">Back to your account</a></p>';
        $this->view($error!==''?422:200,'Device security',$html);
    }

    /**
     * Current local member only: ID always comes from verified MemberSession.
     * Neither the display name nor its edit route can publish media/creator info.
     */
    private function profile(PDO $pdo,string $method,MemberAccounts $accounts): void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        if (!MemberProfileSchema::installed($pdo)) {
            $this->view(503,'Profile setup required',
                '<p>Ask this site owner to apply the additive private member profile migration.</p>');
            return;
        }
        $repo=new MemberProfiles($pdo);
        $error='';
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload your private member profile.</p>');
                return;
            }
            $rawRevision=$_POST['revision']??null;
            $revision=is_string($rawRevision) && preg_match('/^(0|[1-9][0-9]{0,8})$/D',$rawRevision)===1
                ? (int)$rawRevision : -1;
            try {
                if ($revision<0) throw new RuntimeException('Invalid member profile revision.');
                $action=$_POST['action']??'save';
                if ($action==='save') {
                    $repo->save((int)$member['id'],$revision,$_POST['display_name']??null);
                } elseif ($action==='clear') {
                    $repo->clear((int)$member['id'],$revision);
                } else {
                    throw new RuntimeException('Invalid private profile action.');
                }
                MemberSession::markProfileSaved();
                $this->redirect('/members/profile');
                return;
            } catch (RuntimeException $e) {
                $allowed=[
                    'Invalid member profile revision.',
                    'Member profile changed; reload before saving.',
                    'Display name is unchanged.',
                    'Use a single-line display name of 2–100 UTF-8 bytes.',
                    'Invalid private profile action.',
                    'Private display name is already empty.',
                ];
                $error=in_array($e->getMessage(),$allowed,true)
                    ? $e->getMessage():'Private member profile change unavailable.';
            } catch (Throwable) {
                $error='Private member profile change unavailable.';
            }
        }
        $saved=$repo->current((int)$member['id']);
        $html='<p class="intro">This optional display name is private to your account on this '
            .'independently hosted website. It is not a public creator profile and does '
            .'not certify age/consent or change membership payments.</p>';
        if ($method==='GET' && MemberSession::takeProfileSaved()) {
            $html.='<p role="status">Your private display name was saved.</p>';
        }
        if ($error!=='') $html.='<p class="alert-error" role="alert">'.self::e($error).'</p>';
        $html.='<section class="panel"><h2>Private display name</h2>'
            .'<form method="post" action="/members/profile" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
            .'<input type="hidden" name="revision" value="'.(int)($saved['revision']??0).'">'
            .'<label for="private-display-name">Display name (2–100 UTF-8 bytes)</label>'
            .'<input id="private-display-name" name="display_name" maxlength="100" required '
            .'value="'.self::e($saved['display_name']??'').'">'
            .'<button class="install-button" type="submit">Save private display name</button>'
            .'</form>';
        if ($saved!==null && $saved['display_name']!=='') {
            $html.='<form method="post" action="/members/profile" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                .'<input type="hidden" name="action" value="clear">'
                .'<input type="hidden" name="revision" value="'.(int)$saved['revision'].'">'
                .'<p>Remove this optional name from your account. '
                .'The revision stays protected against stale edits.</p>'
                .'<button class="button-secondary" type="submit">Clear private display name</button>'
                .'</form>';
        }
        $html.='</section><p><a href="/members">Back to your account</a></p>';
        $this->view($error!==''?422:200,'Private member profile',$html);
    }

    private function creatorAccess(PDO $pdo,int $memberId): bool
    {
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorSchema::VERSION]);
        return (int)$q->fetchColumn()===1
            && (new LocalCreators($pdo))->activeForMember($memberId)!==null;
    }

    /**
     * Private planning and pending image intake on this customer's website.
     * A creator has to be enabled by the local site owner; there is no
     * self-application, creator approval or publication endpoint.
     */
    private function creatorWorkspace(PDO $pdo,string $method,MemberAccounts $accounts): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([CreatorSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) {
            $this->view(503,'Creator workspace setup required',
                '<p>Contact this website\'s owner to complete local creator setup.</p>');
            return;
        }
        $reviewSchema=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $reviewSchema->execute([CreatorReviewSchema::VERSION]);
        if ((int)$reviewSchema->fetchColumn()!==1) {
            $this->view(503,'Creator draft review setup required',
                '<p>Ask the site owner to apply the creator review migration.</p>');
            return;
        }
        $feedbackSchema=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $feedbackSchema->execute([CreatorFeedbackSchema::VERSION]);
        if ((int)$feedbackSchema->fetchColumn()!==1) {
            $this->view(503,'Creator feedback history setup required',
                '<p>Ask your site owner to apply the private feedback history migration.</p>');
            return;
        }
        if (!CreatorMediaSchema::installed($pdo)) {
            $this->view(503,'Creator media setup required',
                '<p>Ask your site owner to apply the private creator media migration.</p>');
            return;
        }
        if (!CreatorTakedownSchema::installed($pdo)) {
            $this->view(503,'Creator takedown setup required',
                '<p>Ask your site owner to apply the retained creator takedown migration.</p>');
            return;
        }
        if (!CreatorTakedownAppealSchema::installed($pdo)) {
            $this->view(503,'Creator appeal setup required',
                '<p>Ask your site owner to apply the creator takedown notice and appeal migration.</p>');
            return;
        }
        if (!CreatorVideoSchema::installed($pdo)) {
            $this->view(503,'Creator video setup required',
                '<p>Ask your site owner to apply the private creator video intake migration.</p>');
            return;
        }
        $creators=new LocalCreators($pdo);
        $mediaIntake=new CreatorMediaIntake($pdo);
        $videoIntake=new CreatorVideoIntake($pdo);
        $takedowns=new CreatorTakedownCases($pdo);
        $appeals=new CreatorTakedownAppeals($pdo);
        $profile=$creators->activeForMember((int)$member['id']);
        if ($profile===null) {
            $this->view(403,'Creator workspace unavailable',
                '<p>Private creator workspace access is managed by this website\'s owner. '
                .'No creator application or shared-platform membership is required.</p>');
            return;
        }
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload your private creator workspace.</p>');
                return;
            }
            try {
                $action=$_POST['action']??null;
                if ($action==='request_takedown') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$id || !$version || !is_string($_POST['reason']??null)) {
                        throw new RuntimeException('Invalid creator takedown request.');
                    }
                    $takedowns->request((int)$member['id'],(int)$id,(int)$version,$_POST['reason']);
                    $this->redirect('/members/creator?result=takedown_requested');
                    return;
                }
                if ($action==='submit_takedown_appeal') {
                    $noticeId=filter_var($_POST['notice_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$noticeId || !is_string($_POST['statement']??null)) {
                        throw new RuntimeException('Invalid creator takedown appeal.');
                    }
                    $appeals->submit((int)$member['id'],(int)$noticeId,$_POST['statement']);
                    $this->redirect('/members/creator?result=appeal_submitted');
                    return;
                }
                if ($action==='withdraw_image') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $mediaId=filter_var($_POST['media_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$id || !$mediaId || !$version) {
                        throw new RuntimeException('Invalid private creator image withdrawal.');
                    }
                    $mediaIntake->withdrawImage((int)$member['id'],(int)$id,
                        (int)$mediaId,(int)$version);
                    $this->redirect('/members/creator?result=image_withdrawn');
                    return;
                }
                if ($action==='withdraw_video') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $videoId=filter_var($_POST['video_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$id || !$videoId || !$version) {
                        throw new RuntimeException('Invalid private creator video withdrawal.');
                    }
                    $videoIntake->withdraw((int)$member['id'],(int)$id,(int)$videoId,(int)$version);
                    $this->redirect('/members/creator?result=video_withdrawn');
                    return;
                }
                if ($action==='upload_image') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $upload=$_FILES['creator_image']??null;
                    if (!$id || !$version || !is_array($upload)
                        || ($upload['error']??null)!==UPLOAD_ERR_OK
                        || !is_string($upload['tmp_name']??null)
                        || !is_uploaded_file($upload['tmp_name'])) {
                        throw new RuntimeException('Choose an uploaded JPEG, PNG or WebP image.');
                    }
                    $mediaIntake->attachImage((int)$member['id'],(int)$id,(int)$version,
                        $upload['tmp_name'],true,new PrivateMedia($this->root));
                    $this->redirect('/members/creator?result=image_staged');
                    return;
                }
                if ($action==='upload_video') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $upload=$_FILES['creator_video']??null;
                    if (!$id || !$version || !is_array($upload)
                        || ($upload['error']??null)!==UPLOAD_ERR_OK
                        || !is_string($upload['tmp_name']??null)
                        || !is_uploaded_file($upload['tmp_name'])) {
                        throw new RuntimeException('Choose an MP4 video within the 256 MiB intake limit.');
                    }
                    $videoIntake->attach((int)$member['id'],(int)$id,(int)$version,
                        $upload['tmp_name'],true,new PrivateVideoIntakeStorage($this->root));
                    $this->redirect('/members/creator?result=video_staged');
                    return;
                }
                if ($action==='archive_draft' || $action==='restore_draft') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$id || !$version) throw new RuntimeException('Invalid private draft revision.');
                    $creators->changeDraftArchive((int)$member['id'],(int)$id,(int)$version,
                        $action==='archive_draft'?'archive':'restore');
                    $this->redirect('/members/creator?result=archived');
                    return;
                }
                if ($action==='withdraw_review') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$id || !$version) throw new RuntimeException('Invalid private draft revision.');
                    (new CreatorDraftReview($pdo))->withdraw((int)$member['id'],(int)$id,(int)$version);
                    $this->redirect('/members/creator?result=withdrawn');
                    return;
                }
                if ($action==='submit_review') {
                    $id=filter_var($_POST['draft_id']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    $version=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                        ['options'=>['min_range'=>1]]);
                    if (!$id || !$version) throw new RuntimeException('Invalid private draft revision.');
                    (new CreatorDraftReview($pdo))->submit((int)$member['id'],(int)$id,(int)$version);
                    $this->redirect('/members/creator?result=submitted');
                    return;
                }
                if ($action!=='save_draft'
                    || !is_string($_POST['title']??null)
                    || !is_string($_POST['summary']??null)) {
                    throw new RuntimeException('Invalid private draft input.');
                }
                $rawId=$_POST['draft_id']??null;
                $rawRevision=$_POST['revision']??null;
                if (!is_string($rawId) || !is_string($rawRevision)) {
                    throw new RuntimeException('Invalid private draft revision.');
                }
                $draftId=$rawId===''?null:filter_var($rawId,FILTER_VALIDATE_INT,
                    ['options'=>['min_range'=>1]]);
                $revision=$rawRevision===''?null:filter_var($rawRevision,FILTER_VALIDATE_INT,
                    ['options'=>['min_range'=>1]]);
                if ($draftId===false || $revision===false) {
                    throw new RuntimeException('Invalid private draft revision.');
                }
                $creators->saveDraft((int)$member['id'],$draftId,$revision,
                    $_POST['title'],$_POST['summary']);
                $this->redirect('/members/creator?result=saved');
                return;
            } catch (RuntimeException $e) {
                $allowed=[
                    'Invalid private draft input.','Invalid private draft revision.',
                    'Use a private draft title of 2–190 bytes without control characters.',
                    'Describe the private draft in 10–1200 bytes without private evidence.',
                    'Creator workspace unavailable.','Private draft not found.',
                    'Draft changed; reload your workspace.','Private draft limit reached.',
                    'Invalid creator review request.','Only editable private plans can be submitted.',
                    'Only undecided submitted plans can be withdrawn.',
                    'Invalid private draft archive action.',
                    'Only unsent private plans can be archived or restored.',
                    'Choose an uploaded JPEG, PNG or WebP image.',
                    'Invalid private creator image upload.',
                    'Only editable private plans accept media.',
                    'Creator media draft is no longer accepting uploads.',
                    'Creator media draft is no longer accepting withdrawals.',
                    'Invalid private creator image withdrawal.',
                    'Pending private creator image not found.',
                    'Private creator image limit reached.','Image type not allowed.',
                    'Invalid or oversized image upload.','Image type or dimensions not allowed.',
                    'Secure image normalization is unavailable on this host.',
                    'Image dimensions exceed the safe normalization limit.',
                    'Image could not be decoded for safe normalization.',
                    'Normalized private image failed verification.','Private storage unavailable.',
                    'Pro creator video intake is unavailable.',
                    'Invalid private creator video upload.',
                    'Choose an MP4 video within the 256 MiB intake limit.',
                    'Private Pro video storage unavailable.',
                    'Private video upload could not be read.',
                    'Private video upload changed before intake.',
                    'Private video key generation failed.','Private video upload read failed.',
                    'Private video upload write failed.',
                    'Private video upload failed stable-file verification.',
                    'Only editable private plans accept video inputs.',
                    'Private creator video limit reached.',
                    'Invalid private creator video withdrawal.',
                    'Pending private creator video not found.',
                    'Invalid creator takedown request.',
                    'Explain the takedown request in 10–500 bytes.',
                    'A takedown request is already open for this content.',
                    'No creator content exists for this plan.',
                    'Creator content is already rejected.',
                    'Creator content cannot accept a takedown request.',
                    'Invalid creator takedown appeal.',
                    'Explain the appeal in 10–1000 bytes.',
                    'Appealable creator takedown notice not found.',
                    'Creator takedown notice is no longer appealable.',
                    'This creator takedown notice already has an appeal.',
                ];
                $message=in_array($e->getMessage(),$allowed,true)
                    ? $e->getMessage():'Could not save your private draft.';
                $this->view(422,'Private draft not saved','<p role="alert">'.self::e($message)
                    .'</p><p><a href="/members/creator">Return to workspace</a></p>');
                return;
            }
        }
        $html='<p class="intro">Welcome to your private creator workspace on THIS independently '
            .'hosted website. Planning drafts and image intake remain private to your account '
            .'and the local moderation team. Uploaded JPEG, PNG or WebP images are stored outside '
            .'the public web root as pending evidence. No upload approves performers, publishes '
            .'content, grants paid access or substitutes for independent age/consent verification.</p>';
        if (($_GET['result']??'')==='saved') {
            $html.='<p role="status">Private planning draft saved. Nothing was published.</p>';
        }
        if (($_GET['result']??'')==='submitted') {
            $html.='<p role="status">Your text plan was submitted for private local review. Nothing was published.</p>';
        }
        if (($_GET['result']??'')==='withdrawn') {
            $html.='<p role="status">Your text plan was withdrawn before review and is editable again. '
                .'If it had mapped published content, delivery was quarantined for re-review first.</p>';
        }
        if (($_GET['result']??'')==='archived') {
            $html.='<p role="status">Your private draft archive state was saved. '
                .'Plans and numeric audit history are retained.</p>';
        }
        if (($_GET['result']??'')==='image_staged') {
            $html.='<p role="status">Image normalized and stored privately for local moderation. '
                .'Nothing was approved or published.</p>';
        }
        if (($_GET['result']??'')==='image_withdrawn') {
            $html.='<p role="status">Pending image withdrawn from review. '
                .'The private evidence record was retained; nothing was published.</p>';
        }
        if (($_GET['result']??'')==='video_staged') {
            $html.='<p role="status">MP4 stored as a private Pro processing input. '
                .'No playable media, processing authorization or publication was created.</p>';
        }
        if (($_GET['result']??'')==='video_withdrawn') {
            $html.='<p role="status">Pending video input withdrawn. The private bytes and audit record '
                .'were retained; no processing or publication occurred.</p>';
        }
        if (($_GET['result']??'')==='takedown_requested') {
            $html.='<p role="status">Whole-content takedown requested. Delivery was blocked immediately '
                .'and a retained case was opened for local moderator disposition.</p>';
        }
        if (($_GET['result']??'')==='appeal_submitted') {
            $html.='<p role="status">Your site-local appeal was retained for review. '
                .'Delivery remains blocked and no evidence was deleted or restored.</p>';
        }
        $filter=$_GET['state']??'all';
        $labels=['all'=>'All plans','private'=>'Editable drafts','submitted'=>'Awaiting review',
            'changes'=>'Changes requested','rejected'=>'Rejected plans','archived'=>'Archived plans'];
        if(!is_string($filter)||!array_key_exists($filter,$labels)){
            $this->view(422,'Invalid workspace filter','<p><a href="/members/creator">Return to all private plans</a></p>');
            return;
        }
        // Derive counts and filters from the same bounded member-scoped read.
        $drafts=$creators->ownDrafts((int)$member['id']);
        $mediaSummaries=$mediaIntake->summaries((int)$member['id']);
        $pendingMedia=$mediaIntake->pendingItems((int)$member['id']);
        $videoItems=$videoIntake->itemsForMember((int)$member['id']);
        $takedownCases=$takedowns->forMember((int)$member['id']);
        $appealNotices=$appeals->forMember((int)$member['id']);
        $latestTakedown=[];
        foreach ($takedownCases as $case) {
            $draftId=(int)$case['creator_draft_id'];
            if (!isset($latestTakedown[$draftId])) $latestTakedown[$draftId]=$case;
        }
        $counts=array_fill_keys(array_keys($labels),0);
        foreach($drafts as $draft){
            if(isset($counts[$draft['status']])&&$draft['status']!=='all'){
                ++$counts[$draft['status']];
                ++$counts['all'];
            }
        }
        $html.='<section class="panel"><h2>Workspace overview</h2>'
            .'<p>'.(int)$counts['all'].' of 50 private plan slots used. Archived plans retain their slots.</p>'
            .'<nav aria-label="Filter private plans">';
        foreach($labels as $state=>$label){
            $href=$state==='all'?'/members/creator':'/members/creator?state='.$state;
            $html.='<p><a href="'.$href.'"'.($filter===$state?' aria-current="page"':'').'>'
                .self::e($label).' ('.$counts[$state].')</a></p>';
        }
        $html.='</nav></section>';
        $html.='<section class="panel"><h2>'.self::e((string)$profile['display_name'])
            .' — private draft planning</h2>'
            .'<form method="post" action="/members/creator" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
            .'<input type="hidden" name="action" value="save_draft">'
            .'<input type="hidden" name="draft_id" value="">'
            .'<input type="hidden" name="revision" value="">'
            .'<label>Draft title<input name="title" maxlength="190" minlength="2" required></label>'
            .'<label>Private draft description (10–1200 bytes; no identity or consent documents)'
            .'<textarea name="summary" minlength="10" maxlength="1200" rows="4" required></textarea></label>'
            .'<button class="install-button">Save private draft</button></form></section>'
            .'<section class="panel"><h2>Your saved private drafts</h2>';
        if($filter!=='all'){
            $drafts=array_values(array_filter($drafts,static fn(array $draft):bool=>$draft['status']===$filter));
        }
        if ($drafts===[]) {
            $html.=$filter==='all'?'<p>No private planning drafts yet.</p>':'<p>No private plans match this filter.</p>';
        }
        foreach ($drafts as $draft) {
            $status=(string)$draft['status'];
            $editable=in_array($status,['private','changes'],true);
            $html.='<article class="panel"><h3>'.self::e((string)$draft['title']).'</h3>'
                .'<p>Status: '.self::e($status).' (always unpublished).</p>';
            $media=$mediaSummaries[(int)$draft['id']]??null;
            if (is_array($media)) {
                $html.='<p>Private media moderation record #'.(int)$media['content_id']
                    .' · '.(int)$media['pending'].' pending · '.(int)$media['rejected'].' rejected'
                    .' · Content state: '.self::e((string)$media['status']).' / '
                    .self::e((string)$media['review_status']).'.</p>';
            }
            $takedown=$latestTakedown[(int)$draft['id']]??null;
            if (is_array($takedown)) {
                $html.='<p>Latest retained takedown case #'.(int)$takedown['id']
                    .' · '.self::e((string)$takedown['status'])
                    .' · Opened '.self::e((string)$takedown['created_at']).' UTC.</p>';
            }
            if (is_array($media)
                && in_array($media['status'],['draft','published'],true)
                && (!is_array($takedown) || $takedown['status']!=='open')) {
                $html.='<form method="post" action="/members/creator" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                    .'<input type="hidden" name="action" value="request_takedown">'
                    .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                    .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                    .'<label>Whole-content takedown reason (10–500 bytes; do not include identity documents)'
                    .'<textarea name="reason" minlength="10" maxlength="500" rows="3" required></textarea></label>'
                    .'<p class="muted">Submitting blocks delivery immediately and retains a private case '
                    .'and evidence for local moderation. It does not delete files, publish content, or complete '
                    .'a legal erasure process.</p>'
                    .'<button class="button-secondary">Request immediate whole-content takedown</button></form>';
            }
            foreach ($pendingMedia[(int)$draft['id']]??[] as $pendingImage) {
                $html.='<form method="post" action="/members/creator" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                    .'<input type="hidden" name="action" value="withdraw_image">'
                    .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                    .'<input type="hidden" name="media_id" value="'.(int)$pendingImage['media_id'].'">'
                    .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                    .'<p>Pending image #'.(int)$pendingImage['media_id'].' ('
                    .self::e((string)$pendingImage['mime_type']).'). Withdrawal prevents review '
                    .'or delivery but retains the private evidence record for audit.</p>'
                    .'<button class="button-secondary">Withdraw pending image</button></form>';
            }
            foreach ($videoItems[(int)$draft['id']]??[] as $video) {
                $html.='<p>Private video input #'.(int)$video['id'].' · '
                    .number_format(((int)$video['bytes'])/1048576,1).' MiB · '
                    .self::e((string)$video['status']).'. This raw input has no delivery route.</p>';
                if ($video['status']==='pending') {
                    $html.='<form method="post" action="/members/creator" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                        .'<input type="hidden" name="action" value="withdraw_video">'
                        .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                        .'<input type="hidden" name="video_id" value="'.(int)$video['id'].'">'
                        .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                        .'<button class="button-secondary">Withdraw pending video input</button></form>';
                }
            }
            $mediaAccepting=$status==='private'
                && (!is_array($media)
                    || ($media['status']==='draft' && $media['review_status']==='pending'));
            if ($mediaAccepting && PrivateMedia::normalizationAvailable()) {
                $html.='<form method="post" action="/members/creator" enctype="multipart/form-data" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                    .'<input type="hidden" name="action" value="upload_image">'
                    .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                    .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                    .'<label>Pending private image<input type="file" name="creator_image" '
                    .'accept="image/jpeg,image/png,image/webp" required></label>'
                    .'<p class="muted">Maximum 8 MiB / 12 megapixels. The server fully decodes and re-encodes '
                    .'the image before private storage, removing metadata and trailing payloads. This is not antivirus. '
                    .'The moderation team can review or reject it, but cannot publish it from this intake.</p>'
                    .'<button class="button-secondary">Normalize and store privately for moderation</button></form>';
            } elseif ($mediaAccepting) {
                $html.='<p role="status">Private image intake is unavailable because this PHP runtime lacks full GD JPEG/PNG/WebP normalization support.</p>';
            }
            if ($mediaAccepting && $videoIntake->proAvailable()) {
                $html.='<form method="post" action="/members/creator" enctype="multipart/form-data" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                    .'<input type="hidden" name="action" value="upload_video">'
                    .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                    .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                    .'<label>Private Pro MP4 input<input type="file" name="creator_video" accept="video/mp4" required></label>'
                    .'<p class="muted">Maximum 256 MiB and five retained inputs per plan. The raw file stays '
                    .'outside the public root and cannot play. Staff review only authorizes a later bounded worker; '
                    .'it does not approve performers or publish content.</p>'
                    .'<button class="button-secondary">Store private video input for review</button></form>';
            } elseif ($mediaAccepting) {
                $html.='<p class="muted"><strong>Pro Version Only:</strong> private creator video intake is disabled '
                    .'on this Lite installation. Image and text planning remain available.</p>';
            }
            if ((string)($draft['review_note']??'')!=='') {
                $html.='<p>Private moderator feedback: '.nl2br(self::e((string)$draft['review_note'])).'</p>';
            }
            if ($editable) {
                $html.='<form method="post" action="/members/creator" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                    .'<input type="hidden" name="action" value="save_draft">'
                    .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                    .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                    .'<label>Title<input name="title" maxlength="190" minlength="2" required value="'
                    .self::e((string)$draft['title']).'"></label>'
                    .'<label>Private description<textarea name="summary" rows="4" minlength="10" maxlength="1200" required>'
                    .self::e((string)$draft['summary']).'</textarea></label>'
                    .'<button class="button-secondary">Save private changes</button></form>';
                if ($status==='private') {
                    $html.='<form method="post" action="/members/creator" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                        .'<input type="hidden" name="action" value="submit_review">'
                        .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                        .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                        .'<button class="button-secondary">Submit text plan for private review</button></form>'
                        .'<form method="post" action="/members/creator" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                        .'<input type="hidden" name="action" value="archive_draft">'
                        .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                        .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                        .'<button class="button-secondary">Archive unsent private plan</button></form>';
                } else {
                    $html.='<p>Save the revised plan before resubmitting it.</p>';
                }
            } else {
                $html.='<p>'.nl2br(self::e((string)$draft['summary'])).'</p>';
                if ($status==='submitted') {
                    $html.='<p>This text plan is awaiting a local moderator; editing is locked.</p>'
                        .'<form method="post" action="/members/creator" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                        .'<input type="hidden" name="action" value="withdraw_review">'
                        .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                        .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                        .'<button class="button-secondary">Withdraw submitted text plan</button></form>';
                } elseif ($status==='rejected') {
                    $html.='<p>This text plan was rejected. The saved evidence remains private.</p>';
                } elseif ($status==='archived') {
                    $html.='<p>This unsent plan is archived, not deleted. '
                        .'It remains private and counts toward your draft limit.</p>'
                        .'<form method="post" action="/members/creator" class="install-form">'
                        .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                        .'<input type="hidden" name="action" value="restore_draft">'
                        .'<input type="hidden" name="draft_id" value="'.(int)$draft['id'].'">'
                        .'<input type="hidden" name="revision" value="'.(int)$draft['revision'].'">'
                        .'<button class="button-secondary">Restore archived text plan</button></form>';
                }
            }
            $html.='</article>';
        }
        $html.='</section><section class="panel"><h2>Creator takedown notices and appeals</h2>'
            .'<p>Each resolved whole-content takedown has one retained creator-visible notice. You may submit '
            .'one site-local appeal. An appeal never restores or publishes content, erases evidence, or replaces '
            .'an approved jurisdictional/legal process.</p>';
        if($appealNotices===[])$html.='<p>No resolved takedown notices are available.</p>';
        foreach($appealNotices as $notice){
            $html.='<article class="panel"><h3>Notice #'.(int)$notice['notice_id']
                .' · case #'.(int)$notice['case_id'].'</h3><p>Outcome: '
                .self::e((string)$notice['outcome']).' · '
                .self::e((string)$notice['notice_created_at']).' UTC</p><p>'
                .nl2br(self::e((string)$notice['summary'])).'</p>';
            if($notice['appeal_id']===null){
                $html.='<form method="post" action="/members/creator" class="install-form">'
                    .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                    .'<input type="hidden" name="action" value="submit_takedown_appeal">'
                    .'<input type="hidden" name="notice_id" value="'.(int)$notice['notice_id'].'">'
                    .'<label>Appeal statement (10–1000 bytes; do not attach identity documents)'
                    .'<textarea name="statement" minlength="10" maxlength="1000" rows="4" required></textarea></label>'
                    .'<button class="button-secondary">Submit one retained appeal</button></form>';
            }else{
                $html.='<p>Appeal #'.(int)$notice['appeal_id'].' · '
                    .self::e((string)$notice['appeal_status']).' · '
                    .self::e((string)$notice['appeal_created_at']).' UTC</p><p>'
                    .nl2br(self::e((string)$notice['statement'])).'</p>';
                if((string)($notice['resolution_note']??'')!==''){
                    $html.='<p>Appeal response: '.nl2br(self::e((string)$notice['resolution_note']))
                        .'</p><p class="muted">A review grant only removes the retained-case block on a later, '
                        .'separately authorized renewed review; it does not restore content.</p>';
                }
            }
            $html.='</article>';
        }
        $html.='</section><section class="panel"><h2>Your private review feedback history</h2>'
            .'<p>Latest 100 local decisions, retained after you edit, withdraw, or resubmit '
            .'your private planning text. No public content is approved here.</p>';
        $history=(new CreatorFeedbackHistory($pdo))->forMember((int)$member['id']);
        if ($history===[]) $html.='<p>No private review feedback recorded.</p>';
        foreach ($history as $entry) {
            $html.='<article class="panel"><h3>Draft #'.(int)$entry['draft_id']
                .' — '.self::e((string)$entry['decision']).'</h3>'
                .'<p>Submitted revision #'.(int)$entry['submitted_revision']
                .' · Reviewed '.self::e((string)$entry['reviewed_at']).' UTC</p>'
                .'<p>'.nl2br(self::e((string)$entry['feedback'])).'</p></article>';
        }
        $html.='</section><p><a href="/members">Back to member account</a></p>';
        $this->view(200,'Private creator workspace',$html);
    }

    /** Password recovery is available without a login and never activates memberships. */
    private function recovery(PDO $pdo, string $path, string $method): void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $service = new PasswordRecovery($pdo);
        $formToken = MemberSession::csrf();
        if ($path === '/members/recover') {
            if ($method==='POST') {
                if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                    $this->view(403,'Invalid token','<p>Reload the form and try again.</p>'); return;
                }
                $candidate=$_POST['email']??null;
                if (!is_string($candidate) || strlen($candidate)>190 || filter_var($candidate,FILTER_VALIDATE_EMAIL)===false) {
                    $this->view(422,'Invalid email','<p>Enter a valid email address.</p>'); return;
                }
                try {
                    (new LoginRateLimiter($this->root.'/storage','member-recovery'))->consume(
                        (string)($_SERVER['REMOTE_ADDR']??'unknown'),$candidate);
                    $cfg=EmailDelivery::loadConfig($this->root);
                    if ($cfg!==null) {
                        $message=$service->issueForEmail($candidate);
                        if ($message!==null) EmailDelivery::sendPasswordReset($message['email'],$message['token'],$cfg);
                    }
                } catch (Throwable) {
                    // Deliberately neutral: no account-disclosure, mail provider, or cooldown information.
                }
                $this->view(200,'Recovery requested','<p>If the address belongs to an eligible, confirmed account and email delivery is available, a reset link will be sent.</p>');
                return;
            }
            $this->view(200,'Reset your password','<p>Enter the email address on your account. Only confirmed addresses can receive recovery links.</p>'
                .'<section class="panel"><form method="post" action="/members/recover" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.self::e($formToken).'">'
                .'<label for="recovery-email">Email</label><input id="recovery-email" name="email" type="email" autocomplete="email" maxlength="190" required>'
                .'<button class="install-button">Request reset link</button></form></section>');
            return;
        }
        $token=$method==='GET'?($_GET['token']??null):($_POST['token']??null);
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) {
            $this->view(400,'Invalid reset link','<p>This reset link is invalid or expired.</p>'); return;
        }
        if ($method==='GET') {
            // Email link scanners may fetch GET requests; NEVER consume a reset token on GET.
            $this->view(200,'Choose a new password','<p>Choose a new password for this account. Resetting a password will not verify your age or enable access.</p>'
                .'<section class="panel"><form method="post" action="/members/recover/reset" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.self::e($formToken).'">'
                .'<input type="hidden" name="token" value="'.self::e($token).'">'
                .'<label for="new-password">New password</label><input id="new-password" type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required>'
                .'<label for="repeat-password">Repeat new password</label><input id="repeat-password" type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" required>'
                .'<button class="install-button">Change password</button></form></section>');
            return;
        }
        if (!MemberSession::csrfValid($_POST['csrf']??null)) {
            $this->view(403,'Invalid token','<p>Reload the reset link and try again.</p>'); return;
        }
        $password=$_POST['password']??null;
        $repeat=$_POST['confirm_password']??null;
        if (!is_string($password) || !is_string($repeat) || !hash_equals($password,$repeat)) {
            $this->view(422,'Password mismatch','<p>Passwords must match.</p>'); return;
        }
        try {
            if (!$service->reset($token,$password)) {
                $this->view(400,'Reset link expired','<p>Invalid or expired reset link. Request another if needed.</p>'); return;
            }
            // Immediately discard any already authenticated session in this browser.
            MemberSession::revoke();
            $this->view(200,'Password changed','<p>Your password has been changed. Existing member sessions have been invalidated. <a href="/members/login">Sign in again</a>.</p>');
        } catch (RuntimeException) {
            $this->view(422,'Password reset unavailable','<p>Choose a password of 12–72 bytes and retry.</p>');
        } catch (Throwable) {
            $this->view(503,'Password reset unavailable','<p>The reset could not be completed. Please try again later.</p>');
        }
    }

    private function report(PDO $pdo, string $method, MemberAccounts $accounts): void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        $q=$pdo->prepare('SELECT COUNT(*) FROM ac_schema_migrations WHERE version=?');
        $q->execute([ModerationSchema::VERSION]);
        if ((int)$q->fetchColumn()!==1) { $this->view(503,'Reporting unavailable','<p>Reporting is not yet set up.</p>'); return; }
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) { $this->view(403,'Invalid token','<p>Reload and retry.</p>'); return; }
            $id=filter_var($_POST['content_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $reason=$_POST['reason']??null;
            if ($id===false || !is_string($reason)) { $this->view(422,'Invalid report','<p>Enter a valid content ID and reason.</p>'); return; }
            try {
                (new ModerationRepository($pdo))->submitReport((int)$member['id'],(int)$id,$reason);
                $this->redirect('/members/report?result=received');
            } catch (\PDOException) {
                $this->view(503,'Reporting unavailable','<p>The report could not be saved. Please try again later.</p>');
            } catch (\RuntimeException $e) {
                $this->view(422,'Invalid report','<p>'.self::e($e->getMessage()).'</p>');
            }
            return;
        }
        $prefill=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $html='<p class="intro">Report suspected nonconsensual, underage, privacy-invasive or otherwise unsafe material. Reports immediately quarantine the referenced content pending review. Never include identification documents or other sensitive personal data in this form.</p>';
        if (($_GET['result']??'')==='received') $html.='<p role="status">Your report has been received if the content ID exists. Thank you.</p>';
        $html.='<section class="panel"><form method="post" action="/members/report" class="install-form">'
            .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
            .'<label for="report-id">Content ID</label><input id="report-id" name="content_id" type="number" min="1" required value="'.($prefill!==false?(int)$prefill:'').'">'
            .'<label for="report-reason">Reason (10–1000 characters)</label><textarea id="report-reason" name="reason" required minlength="10" maxlength="1000" rows="5"></textarea>'
            .'<button class="install-button" type="submit">Submit safety report</button></form></section>';
        $this->view(200,'Report content', $html);
    }

    private function notifications(PDO $pdo,string $method,MemberAccounts $accounts):void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        if (!MemberNotificationSchema::installed($pdo)) {
            $this->view(503,'Notification setup required',
                '<p>Ask the website administrator to apply the latest additive site setup.</p>');
            return;
        }
        $licensed=(new LicenseManager($this->root))->config();
        $purchasesEnabled=$this->verifiedPurchaseProvider!==null
            &&($licensed['edition']??null)==='pro';
        $service=new MemberNotifications($pdo,$purchasesEnabled,false,$this->verifiedPurchaseProvider);
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload notification settings and retry.</p>'); return;
            }
            $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>0]]);
            $action=$_POST['action']??null;
            if (!is_int($revision) || !is_string($action)) {
                $this->view(422,'Invalid notification request','<p>Reload notification settings and retry.</p>'); return;
            }
            try {
                if ($action==='save') {
                    $enabled=($_POST['new_content']??null)==='1';
                    $service->save((int)$member['id'],$revision,$enabled);
                } elseif ($action==='mark_read') {
                    $service->markAllRead((int)$member['id'],$revision);
                } else {
                    throw new RuntimeException('Invalid notification action.');
                }
                $this->redirect('/members/notifications');
            } catch (RuntimeException $error) {
                $message=in_array($error->getMessage(),[
                    'Notification preferences changed; reload before saving.',
                    'Notification preferences changed; reload before continuing.',
                ],true)?$error->getMessage():'The notification request was refused.';
                $this->view(422,'Notification request refused','<p>'.self::e($message).'</p>');
            }
            return;
        }
        $preference=$service->preference((int)$member['id']);
        $items=$service->unread((int)$member['id']);
        $this->view(200,'Notification preferences',
            MemberNotifications::render($preference,$items,MemberSession::csrf()),true);
    }

    private function emailConfirmation(PDO $pdo, string $method, MemberAccounts $accounts): void
    {
        if (!in_array($method,['GET','POST'],true)) { $this->denyMethod('GET, POST'); return; }
        $member=$this->member($accounts);
        if ($member===null) { $this->redirect('/members/login'); return; }
        $service=new EmailConfirmations($pdo);
        $confirmed=$service->verified((int)$member['id']);
        $message='';
        $configured=false;
        try {
            $cfg=EmailDelivery::loadConfig($this->root);
            $configured=is_array($cfg) && EmailDelivery::runtimeAvailable($cfg);
        }
        catch (Throwable) { $cfg=null; }
        if ($method==='POST') {
            if (!MemberSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload and retry.</p>'); return;
            }
            if ($confirmed) { $message='This address has already been confirmed.'; }
            elseif (!$configured) { $message='Email delivery is not configured by the website administrator.'; }
            else {
                try {
                    $token=$service->issue((int)$member['id']);
                    $sent=EmailDelivery::send((string)$member['email'],$token,$cfg);
                    $message=$sent?'Confirmation email requested. Check your inbox.':'Delivery failed. Contact the website administrator.';
                } catch (\RuntimeException $e) {
                    $message=$e->getMessage()==='Please wait before requesting another confirmation.'
                        ? $e->getMessage() : 'Could not request a confirmation link.';
                } catch (Throwable) { $message='Email confirmation is temporarily unavailable.'; }
            }
        }
        $html='<p class="intro">Email confirmation proves inbox ownership only. It does not verify age, identity, performer consent, or payment eligibility.</p>'
            .'<p>Address: '.self::e((string)$member['email']).'</p>'
            .'<p>Status: <strong>'.($confirmed?'Confirmed':'Not confirmed').'</strong></p>';
        if ($message!=='') $html.='<p role="status">'.self::e($message).'</p>';
        if (!$confirmed && $configured) {
            $html.='<form method="post" action="/members/email" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.self::e(MemberSession::csrf()).'">'
                .'<button class="install-button" type="submit">Send confirmation email</button></form>';
        } elseif (!$confirmed) $html.='<p>Email delivery is not yet configured for this website.</p>';
        $html.='<p><a href="/members">Return to member account</a></p>';
        $this->view(200,'Email confirmation',$html);
    }

    private function form(string $path, string $method, MemberAccounts $accounts): void
    {
        $register = $path === '/join'; $error = null;
        if ($method === 'POST') {
            if (!MemberSession::csrfValid($_POST['csrf'] ?? null)) { $this->view(403,'Invalid token','<p>Reload and try again.</p>'); return; }
            $email=$_POST['email']??null; $password=$_POST['password']??null;
            if (!is_string($email)||!is_string($password)) { $error='Invalid email or password.'; }
            else {
                try {
                    // File-based throttling is intentionally shared with auth; rate-limited signups.
                    (new LoginRateLimiter($this->root . '/storage', 'member'))->consume((string)($_SERVER['REMOTE_ADDR']??'unknown'), $email);
                    if ($register) {
                        $newMemberId=$accounts->register($email,$password);
                        try {
                            $mailCfg=EmailDelivery::loadConfig($this->root);
                            if ($mailCfg!==null) {
                                $token=(new EmailConfirmations(Connection::open($this->root)))->issue($newMemberId);
                                EmailDelivery::send(strtolower(trim($email)),$token,$mailCfg);
                            }
                        } catch (Throwable) {
                            // Registration is still pending. Never disclose transport or token details publicly.
                        }
                        $this->view(200,'Registration received','<p>Your account is pending review. Registration alone never grants access to adult content. <a href="/members/login">Sign in</a>.</p>');
                        return;
                    }
                    $member = $accounts->verify($email, $password);
                    if ($member !== null) { MemberSession::login($member['id'],(new PasswordRecovery(Connection::open($this->root)))->generation($member['id'])); $this->redirect('/members'); return; }
                    $error='Invalid email or password.';
                } catch (Throwable) { $error=$register ? 'Registration unavailable or email already in use.' : 'Invalid credentials or temporarily unavailable.'; }
            }
            http_response_code(400);
        }
        $title=$register?'Create a member account':'Member sign in';
        // Only the SERVER session can set this one-use notice after a
        // successful committed rotation. A query parameter cannot forge it.
        $changedNotice=(!$register && $method==='GET' && MemberSession::takePasswordChanged());
        $devicesNotice=(!$register && $method==='GET' && MemberSession::takeAllDevicesSignedOut());
        $html=($changedNotice
            ? '<p role="status">Your member password was updated. Sign in with the new password.</p>':'')
            . ($devicesNotice
                ? '<p role="status">All existing member sessions were signed out. Your password was not changed.</p>':'')
            . ($error ? '<div class="alert-error" role="alert">'.self::e($error).'</div>':'')
            . '<p class="intro">' . ($register
                ? 'Registration is for adults only. This development version creates a pending account; it does not provide age verification or paid content access.'
                : 'Sign in to view your account status. Private content is not enabled.') . '</p>'
            . '<section class="panel"><form method="post" action="'.$path.'" class="install-form">'
            . '<input type="hidden" name="csrf" value="'.MemberSession::csrf().'">'
            . '<label for="email">Email</label><input id="email" type="email" name="email" required maxlength="190" autocomplete="email">'
            . '<label for="password">Password</label><input id="password" type="password" name="password" required minlength="'.($register?'12':'1').'" maxlength="72" autocomplete="'.($register?'new-password':'current-password').'">'
            . '<button class="install-button">'.($register?'Register':'Sign in').'</button></form></section>'
            . '<p><a href="'.($register?'/members/login':'/join').'">'.($register?'Already registered? Sign in':'Create an account').'</a></p>'
            . ($register?'':'<p><a href="/members/recover">Forgot your password?</a></p>');
        $this->view(http_response_code()===400?400:200,$title,$html);
    }

    /** @return array{id:int,email:string,status:string}|null */
    private function member(MemberAccounts $accounts): ?array
    {
        $id=MemberSession::id();
        if ($id === null) return null;
        $member=$accounts->byId($id);
        if ($member===null || MemberSession::generation() !== (new PasswordRecovery(Connection::open($this->root)))->generation($id)) {
            MemberSession::revoke();
            return null;
        }
        return $member;
    }

    private function view(int $status, string $title, string $content, bool $spacious=false): void
    {
        http_response_code($status);
        echo Layout::member($title, $content, false, false, $spacious, $this->memberTheme());
    }

    /** @return null|array{theme_id:string,theme:array<string,string>} */
    private function memberTheme(): ?array
    {
        if ($this->themePdo === null) return null;
        try {
            return (new ThemePublicPresentation($this->root, $this->themePdo))->credentialIdentity();
        } catch (Throwable) {
            return null;
        }
    }

    private function denyMethod(string $allowed): void { header('Allow: '.$allowed);$this->view(405,'Method not allowed','<p>Unsupported method.</p>'); }
    private function redirect(string $path): void {header('Location: '.$path,true,303);}
    private static function positiveId(mixed $value):?int
    {
        return is_string($value)&&preg_match('/^[1-9][0-9]{0,17}$/D',$value)===1?(int)$value:null;
    }
    private static function e(string $v): string {return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
