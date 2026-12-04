<?php
declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\AdminAccounts;
use AdultCore\Auth\RolePolicy;
use AdultCore\Database\Connection;
use AdultCore\Installer\InstallRateLimiter;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Pro\MediaStore\ProMediaStorage;
use AdultCore\UI\Layout;
use Throwable;

final class ProMediaStorageController
{
    public function __construct(private readonly string $root){}

    public function handle(string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $edition=(new LicenseManager($this->root))->config()['edition']??'unknown';
        if(!RolePolicy::allows($admin['role'],'site.settings.manage')||$edition!=='pro'){
            $this->render(403,$edition,'<p>External media storage requires a Pro license and manager permission.</p>');return;
        }
        if(!in_array($method,['GET','POST'],true)){
            header('Allow: GET, POST');$this->render(405,$edition,'<p>Method not allowed.</p>');return;
        }
        if($method==='POST'&&!AdminSession::csrfValid($_POST['csrf']??null)){
            $this->render(403,$edition,'<p>Invalid session security token.</p>');return;
        }
        try{
            $pdo=Connection::open($this->root);
            if($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro'){
                $this->render(403,$edition,'<p>Installation edition does not match the license.</p>');return;
            }
            // Also checks signed installation identity and maintenance before
            // opening any credential file.
            $profiles=ProMediaStorage::profiles($this->root);
            if($method==='POST'){
                $action=$_POST['action']??null;
                if($action==='verify'){
                    $password=$_POST['manager_password']??null;
                    if(!is_string($password)||$password===''||strlen($password)>72)
                        throw new \RuntimeException('Invalid password confirmation.');
                    (new InstallRateLimiter($this->root.'/storage'))->consume(
                        'pro-media-stepup:'.(string)($_SERVER['REMOTE_ADDR']??'unknown'));
                    $verified=(new AdminAccounts($pdo))->verifyCredentials($admin['email'],$password);
                    if($verified===null||(int)$verified['id']!==$admin['id']
                        ||!RolePolicy::allows($verified['role'],'site.settings.manage'))
                        throw new \RuntimeException('Password confirmation failed.');
                    AdminSession::markManagerVerified();
                }elseif($action==='add'&&AdminSession::managerVerifiedRecently()){
                    $id=$_POST['profile_id']??null;
                    if(!is_string($id))throw new \RuntimeException('Invalid profile.');
                    $profile=['type'=>'s3'];
                    foreach(['host','region','bucket','access_key','secret_key'] as $field){
                        if(!is_string($_POST[$field]??null))throw new \RuntimeException('Invalid profile.');
                        $profile[$field]=$_POST[$field];
                    }
                    ProMediaStorage::addProfile($this->root,$id,$profile);
                }elseif($action==='rotate'&&AdminSession::managerVerifiedRecently()){
                    foreach(['profile_id','access_key','secret_key'] as $field){
                        if(!is_string($_POST[$field]??null))throw new \RuntimeException('Invalid rotation.');
                    }
                    ProMediaStorage::rotateCredentials($this->root,$_POST['profile_id'],$_POST['access_key'],$_POST['secret_key']);
                }elseif($action==='probe'&&AdminSession::managerVerifiedRecently()){
                    $profile=$_POST['profile_id']??null;$key=$_POST['object_key']??null;
                    if(!is_string($profile)||!is_string($key)||strlen($key)>128)
                        throw new \RuntimeException('Invalid connectivity probe.');
                    (new InstallRateLimiter($this->root.'/storage'))->consume(
                        'pro-media-probe:'.(string)($_SERVER['REMOTE_ADDR']??'unknown'));
                    $report=ProMediaStorage::fromPrivateConfig($this->root)->probe($profile,$key);
                    if(($report['authenticated_range_accepted']??false)!==true)
                        throw new \RuntimeException('Connectivity probe was not accepted.');
                    header('Location: /admin/pro-media-storage?result=probe-accepted',true,303);return;
                }elseif($action==='remove'&&AdminSession::managerVerifiedRecently()){
                    $profile=$_POST['profile_id']??null;$confirmation=$_POST['retire_confirmation']??null;
                    if(!is_string($profile)||!is_string($confirmation)||!hash_equals($profile,$confirmation))
                        throw new \RuntimeException('Invalid storage profile retirement confirmation.');
                    (new InstallRateLimiter($this->root.'/storage'))->consume(
                        'pro-media-remove:'.(string)($_SERVER['REMOTE_ADDR']??'unknown'));
                    ProMediaStorage::removeProfile($this->root,$profile);
                    header('Location: /admin/pro-media-storage?result=profile-retired',true,303);return;
                }else throw new \RuntimeException('Unsupported or unauthorized action.');
                header('Location: /admin/pro-media-storage',true,303);return;
            }
            $e=static fn(string $s):string=>Layout::escape($s);
            $csrf=$e(AdminSession::csrf());
            $html='<p>Private per-site provider profiles. Configuration and a bounded authenticated read diagnostic only; upload, streaming and purchase are not enabled here.</p>';
            if(($_GET['result']??null)==='probe-accepted'){
                $html.='<p role="status">The configured remote profile accepted one authenticated private byte-range read over verified HTTPS. This does not verify provider policy, upload, the complete object, delivery load, backup, or production readiness.</p>';
            }elseif(($_GET['result']??null)==='profile-retired'){
                $html.='<p role="status">The unused remote profile and its stored credentials were retired. No remote object was changed or deleted.</p>';
            }
            $html.='<section class="panel"><h2>Configured profiles</h2><table class="page-table"><thead><tr><th>ID</th><th>Type</th><th>Endpoint</th><th>Bucket</th></tr></thead><tbody>';
            foreach($profiles as $p){
                $html.='<tr><td>'.$e($p['id']).'</td><td>'.$e($p['type']).'</td><td>'.$e($p['host']).'</td><td>'.$e($p['bucket']).'</td></tr>';
            }
            $html.='</tbody></table><p>Existing profile IDs cannot be changed or removed. Credentials are never displayed.</p></section>';
            if(!AdminSession::managerVerifiedRecently()){
                $html.='<section class="panel"><h2>Confirm manager password</h2><form method="post" action="/admin/pro-media-storage">'
                    .'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="verify">'
                    .'<label>Manager password<input type="password" name="manager_password" required maxlength="72" autocomplete="current-password"></label>'
                    .'<button type="submit">Confirm for 30 minutes</button></form></section>';
            }else{
                $html.='<section class="panel"><h2>Add S3-compatible provider</h2><p>Use a permitted provider and restricted read-only credentials. Remote connectivity is not yet verified.</p>'
                    .'<form method="post" action="/admin/pro-media-storage"><input type="hidden" name="csrf" value="'.$csrf.'">'
                    .'<input type="hidden" name="action" value="add">';
                foreach(['profile_id'=>['Profile ID',40],'host'=>['HTTPS hostname (no scheme or path)',253],
                    'region'=>['Region',40],'bucket'=>['Private bucket',63],'access_key'=>['Access key',128],
                    'secret_key'=>['Secret key',256]] as $name=>[$label,$max]){
                    $html.='<label>'.$label.'<input name="'.$name.'" type="'
                        .(in_array($name,['access_key','secret_key'],true)?'password':'text')
                        .'" maxlength="'.$max.'" required autocomplete="off"></label>';
                }
                $html.='<button type="submit">Save new private profile</button></form></section>';
                foreach($profiles as $p){
                    if($p['type']!=='s3')continue;
                    $html.='<section class="panel"><h2>Test authenticated read: '.$e($p['id']).'</h2>'
                        .'<p>Enter a known nonempty private object key already present in this bucket. The server reads and discards exactly one byte; the key and bytes are never rendered.</p>'
                        .'<form method="post" action="/admin/pro-media-storage">'
                        .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                        .'<input type="hidden" name="action" value="probe">'
                        .'<input type="hidden" name="profile_id" value="'.$e($p['id']).'">'
                        .'<label>Existing private object key<input type="password" name="object_key" maxlength="128" required autocomplete="off"></label>'
                        .'<button type="submit">Run one-byte connectivity test</button></form></section>';
                    $html.='<section class="panel"><h2>Rotate credentials: '.$e($p['id']).'</h2>'
                        .'<p>Enter replacement restricted credentials. Endpoint and bucket stay unchanged. Saving does not verify connectivity; retain the previous credentials securely until validation.</p>'
                        .'<form method="post" action="/admin/pro-media-storage">'
                        .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                        .'<input type="hidden" name="action" value="rotate">'
                        .'<input type="hidden" name="profile_id" value="'.$e($p['id']).'">'
                        .'<label>New access key<input type="password" name="access_key" maxlength="128" required autocomplete="off"></label>'
                        .'<label>New secret key<input type="password" name="secret_key" maxlength="256" required autocomplete="off"></label>'
                        .'<button type="submit">Replace credentials</button></form></section>';
                    $html.='<section class="panel"><h2>Retire unused profile: '.$e($p['id']).'</h2>'
                        .'<p>This removes only the local profile and credentials. It refuses any profile referenced by an authenticated retained video binding and never deletes remote objects.</p>'
                        .'<form method="post" action="/admin/pro-media-storage">'
                        .'<input type="hidden" name="csrf" value="'.$csrf.'">'
                        .'<input type="hidden" name="action" value="remove">'
                        .'<input type="hidden" name="profile_id" value="'.$e($p['id']).'">'
                        .'<label>Type '.$e($p['id']).' to confirm<input name="retire_confirmation" maxlength="40" required autocomplete="off"></label>'
                        .'<button type="submit">Retire unused profile</button></form></section>';
                }
            }
            $this->render(200,$edition,$html);
        }catch(Throwable){
            // Provider credentials and rejected input never appear in HTML.
            $this->render(422,$edition,'<p>Storage configuration could not be verified or saved. Check the profile and try again.</p><p><a href="/admin/pro-media-storage">Return to configuration</a></p>');
        }
    }

    private function render(int $status,string $edition,string $html):void
    {
        http_response_code($status);
        echo Layout::admin('External media storage','<h1>External media storage</h1>'.$html,
            '/admin/pro-media-storage',AdminSession::csrf(),$edition);
    }
}
