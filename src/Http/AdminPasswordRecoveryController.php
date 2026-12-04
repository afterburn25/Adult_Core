<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\LoginRateLimiter;
use AdultCore\Auth\StaffPasswordRecovery;
use AdultCore\Auth\StaffPasswordRecoverySchema;
use AdultCore\Database\Connection;
use AdultCore\Member\EmailDelivery;
use AdultCore\UI\Layout;
use RuntimeException;
use Throwable;

/** Anonymous, non-enumerating recovery that requires email possession plus existing MFA. */
final class AdminPasswordRecoveryController
{
    public function __construct(private readonly string $root) {}

    public function handle(string $path,string $method):void
    {
        if (!in_array($method,['GET','POST'],true)) {
            header('Allow: GET, POST');http_response_code(405);return;
        }
        try {
            $pdo=Connection::open($this->root);
            if (!StaffPasswordRecoverySchema::installed($pdo)) {
                $this->view(503,'Recovery setup required',
                    '<p>The server owner must sign in and apply the latest additive Site setup migration before privileged recovery is available.</p>');
                return;
            }
            if ($path==='/admin/recover') $this->request($method,new StaffPasswordRecovery($pdo,$this->root));
            else $this->reset($method,new StaffPasswordRecovery($pdo,$this->root));
        } catch (Throwable) {
            $this->view(503,'Recovery unavailable','<p>Privileged recovery is temporarily unavailable. Contact the server owner through a separately verified channel.</p>');
        }
    }

    private function request(string $method,StaffPasswordRecovery $recovery):void
    {
        $notice='';
        if ($method==='POST') {
            if (!AdminSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload the recovery form and try again.</p>');return;
            }
            $candidate=$_POST['email']??null;
            $key=is_string($candidate)?$candidate:'invalid';
            try {
                (new LoginRateLimiter($this->root.'/storage','admin-recovery'))->consume(
                    (string)($_SERVER['REMOTE_ADDR']??'unknown'),$key
                );
                $issued=is_string($candidate)?$recovery->issueForEmail($candidate):null;
                if ($issued!==null) {
                    $delivered=false;
                    try {
                        $config=EmailDelivery::loadConfig($this->root);
                        $delivered=$config!==null
                            && EmailDelivery::sendAdminPasswordReset($issued['email'],$issued['token'],$config);
                    } catch (Throwable) {
                        $delivered=false;
                    }
                    if (!$delivered) $recovery->revokeUndelivered($issued['token']);
                }
            } catch (Throwable) {
                // Deliberately indistinguishable: account, MFA, rate-limit and
                // transport state are private on an anonymous route.
            }
            $notice='<p role="status">If that address belongs to an active privileged account with pre-enrolled MFA and email delivery is available, a one-time link has been sent. The link and an authenticator or unused recovery code are both required.</p>';
        }
        $this->view(200,'Administrator password recovery',
            '<div class="admin-login"><p class="eyebrow">PRIVATE ADMINISTRATION</p><h1>Recover administrator access</h1>'
            .'<p class="intro">Email alone cannot reset a privileged credential. Recovery works only for an active owner, administrator or moderator that enrolled MFA before losing the password.</p>'
            .$notice.'<section class="panel"><form method="post" action="/admin/recover" class="install-form" autocomplete="off">'
            .'<input type="hidden" name="csrf" value="'.self::e(AdminSession::csrf()).'">'
            .'<label for="recovery-email">Privileged account email</label><input id="recovery-email" name="email" type="email" maxlength="190" required autocomplete="username">'
            .'<button class="install-button" type="submit">Request recovery link</button></form>'
            .'<p class="muted">If MFA was never enrolled, or both the authenticator and recovery codes are lost, stop here and use the server-owner offline recovery procedure. No email-only bypass exists.</p></section>'
            .'<p><a href="/admin/login">Back to administrator sign in</a></p></div>');
    }

    private function reset(string $method,StaffPasswordRecovery $recovery):void
    {
        $token=$method==='GET'?($_GET['token']??null):($_POST['token']??null);
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D',$token)!==1) {
            $this->view(400,'Administrator password recovery','<p>The recovery link is invalid or expired.</p><p><a href="/admin/recover">Request another link</a></p>');
            return;
        }
        $error='';
        if ($method==='POST') {
            if (!AdminSession::csrfValid($_POST['csrf']??null)) {
                $this->view(403,'Invalid token','<p>Reload the recovery link and try again.</p>');return;
            }
            try {
                (new LoginRateLimiter($this->root.'/storage','admin-recovery'))->consume(
                    (string)($_SERVER['REMOTE_ADDR']??'unknown'),'token-'.hash('sha256',$token)
                );
                $factor=$_POST['factor']??null;$password=$_POST['new_password']??null;
                $confirmation=$_POST['confirm_password']??null;
                if (!is_string($factor)||!is_string($password)||!is_string($confirmation)) {
                    throw new RuntimeException('Invalid administrator recovery fields.');
                }
                if ($recovery->reset($token,$factor,$password,$confirmation)) {
                    AdminSession::revoke();
                    header('Location: /admin/login?password_recovered=1',true,303);return;
                }
                $error='The recovery link or MFA proof is invalid or expired.';
            } catch (RuntimeException $e) {
                $allowed=[
                    'New administrator passwords must match.',
                    'Use a staff password between 16 and 72 bytes without control characters.',
                    'Choose a new password different from the current administrator password.',
                    'Too many login attempts. Please try again later.',
                ];
                $error=in_array($e->getMessage(),$allowed,true)
                    ?$e->getMessage():'The recovery link or MFA proof is invalid or expired.';
            } catch (Throwable) {
                $error='Administrator password recovery could not be completed.';
            }
            http_response_code(422);
        }
        $this->view($error===''?200:422,'Reset administrator password',
            '<div class="admin-login"><p class="eyebrow">TWO-PROOF RECOVERY</p><h1>Reset administrator password</h1>'
            .'<p class="intro">Complete the emailed link with a current authenticator code or one unused MFA recovery code. Success revokes every privileged browser session.</p>'
            .($error===''?'':'<p class="alert-error" role="alert">'.self::e($error).'</p>')
            .'<section class="panel"><form method="post" action="/admin/recover/reset" class="install-form" autocomplete="off">'
            .'<input type="hidden" name="csrf" value="'.self::e(AdminSession::csrf()).'">'
            .'<input type="hidden" name="token" value="'.self::e($token).'">'
            .'<label for="recovery-factor">Authenticator or unused recovery code</label><input id="recovery-factor" name="factor" maxlength="64" required autocomplete="one-time-code">'
            .'<label for="recovery-password">New password (16–72 bytes)</label><input id="recovery-password" name="new_password" type="password" minlength="16" maxlength="72" required autocomplete="new-password">'
            .'<label for="recovery-confirm">Confirm new password</label><input id="recovery-confirm" name="confirm_password" type="password" minlength="16" maxlength="72" required autocomplete="new-password">'
            .'<button class="install-button" type="submit">Reset password and revoke sessions</button></form></section></div>');
    }

    private function view(int $status,string $title,string $html):void
    {
        http_response_code($status);
        echo Layout::guest($title,$html);
    }

    private static function e(string $value):string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
