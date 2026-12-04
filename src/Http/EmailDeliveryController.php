<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Licensing\LicenseManager;
use AdultCore\Member\EmailDelivery;
use AdultCore\UI\Layout;
use RuntimeException;
use Throwable;

/** Installed, credential-redacted email configuration and delivery diagnostics. */
final class EmailDeliveryController
{
    public function __construct(private readonly string $root) {}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method,array $admin): void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        if (!RolePolicy::allows($admin['role'],'site.settings.manage')) {
            $this->render(403,'Email delivery','<p>Email configuration requires owner/admin permission.</p>',$admin);
            return;
        }
        if (!in_array($method,['GET','POST'],true)) {
            header('Allow: GET, POST');
            $this->render(405,'Email delivery','<p>This route supports GET and POST only.</p>',$admin);
            return;
        }
        $config=null;$invalid=false;$message='';$messageClass='';
        try { $config=EmailDelivery::loadConfig($this->root); } catch (Throwable) { $invalid=true; }
        if ($method==='POST') {
            if (!AdminSession::csrfValid($_POST['csrf']??null)) {
                $this->render(403,'Email delivery','<p>Reload the page and retry the protected test.</p>',$admin);
                return;
            }
            if (!is_array($config) || !EmailDelivery::runtimeAvailable($config)) {
                $this->render(422,'Email delivery','<p>Configure an available private email transport before sending a test.</p>',$admin);
                return;
            }
            try {
                $this->consumeTestAllowance((int)$admin['id']);
                if (!EmailDelivery::sendDiagnostic((string)$admin['email'],$config)) {
                    throw new RuntimeException('Transport did not accept the message.');
                }
                $message='The configured transport accepted a neutral test message for your signed-in administrator address. Inbox delivery and provider approval are not certified.';
                $messageClass=' role="status"';
            } catch (RuntimeException $exception) {
                if ($exception->getMessage()==='Wait before requesting another email delivery test.') {
                    $this->render(429,'Email delivery','<p>Wait at least 60 seconds before requesting another test.</p>',$admin);
                    return;
                }
                $message='The configured transport did not accept the test message. Review the private configuration, provider account and server logs.';
                $messageClass=' role="alert"';
                http_response_code(503);
            } catch (Throwable) {
                $message='The email delivery test is temporarily unavailable.';
                $messageClass=' role="alert"';
                http_response_code(503);
            }
        }
        $configured=is_array($config);
        $available=$configured && EmailDelivery::runtimeAvailable($config);
        $transport=$configured ? EmailDelivery::transport($config) : null;
        $security='Not configured';$auth='Not applicable';
        if ($transport==='smtp') {
            $encryption=(string)$config['smtp']['encryption'];
            $security=match($encryption) {
                'tls'=>'Implicit TLS with certificate verification',
                'starttls'=>'Required STARTTLS with certificate verification',
                default=>'Loopback-only local relay',
            };
            $auth=is_string($config['smtp']['username']??null)?'Configured (credentials hidden)':'No SMTP credentials configured';
        } elseif ($transport==='mail') {
            $security='Local PHP mail() handoff';
        }
        $html='<p class="intro">Configure transactional member email in the private <code>config/email.php</code> file. '
            .'This screen never displays the SMTP host, username, password or recipient history.</p>'
            .($message!==''?'<p'.$messageClass.'>'.self::e($message).'</p>':'')
            .'<section class="panel"><h2>Local transport status</h2><dl>'
            .'<dt>Configuration</dt><dd>'.($invalid?'Invalid':($configured?'Enabled':'Not configured')).'</dd>'
            .'<dt>Runtime</dt><dd>'.($available?'Available for an attempted handoff':'Needs attention').'</dd>'
            .'<dt>Transport</dt><dd>'.self::e(match($transport){'smtp'=>'SMTP','mail'=>'PHP mail()',default=>'None'}).'</dd>'
            .'<dt>Connection protection</dt><dd>'.self::e($security).'</dd>'
            .'<dt>Authentication</dt><dd>'.self::e($auth).'</dd></dl></section>'
            .'<section class="panel"><h2>Delivery test</h2><p>The test is sent only to the email address of the signed-in administrator. '
            .'It contains no member, identity, payment or media data and is limited to one request per minute.</p>';
        if ($available) {
            $html.='<form method="post" action="/admin/email" class="install-form">'
                .'<input type="hidden" name="csrf" value="'.self::e(AdminSession::csrf()).'">'
                .'<button class="install-button" type="submit">Send neutral test message</button></form>';
        } else {
            $html.='<p>Copy <code>config/email.example.php</code> to the private configuration directory and select PHP mail or SMTP. '
                .'Remote SMTP requires implicit TLS or STARTTLS; unencrypted SMTP is refused except to a loopback relay.</p>';
        }
        $html.='</section><section class="notice"><p>A successful handoff proves only that the configured transport accepted this one message. '
            .'It does not prove inbox placement, DNS reputation, provider policy approval, real cPanel compatibility or commercial release acceptance.</p></section>';
        $this->render(http_response_code()>=400?http_response_code():200,'Email delivery',$html,$admin);
    }

    private function consumeTestAllowance(int $adminId): void
    {
        if ($adminId<1 || !is_dir($this->root.'/storage') || is_link($this->root.'/storage')) {
            throw new RuntimeException('Email test limiter unavailable.');
        }
        $path=$this->root.'/storage/.email-delivery-test-'.hash('sha256',(string)$adminId);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Email test limiter unavailable.');
        }
        $handle=@fopen($path,'c+');
        if ($handle===false) throw new RuntimeException('Email test limiter unavailable.');
        try {
            if (!flock($handle,LOCK_EX)) throw new RuntimeException('Email test limiter unavailable.');
            $raw=stream_get_contents($handle);
            $last=is_string($raw) && preg_match('/^\d{1,12}$/D',trim($raw)) ? (int)trim($raw) : 0;
            if ($last>time()-60) throw new RuntimeException('Wait before requesting another email delivery test.');
            rewind($handle);ftruncate($handle,0);
            if (fwrite($handle,(string)time())===false || !fflush($handle)) {
                throw new RuntimeException('Email test limiter unavailable.');
            }
        } finally {
            flock($handle,LOCK_UN);fclose($handle);@chmod($path,0600);
        }
    }

    /** @param array{id:int,email:string,role:string} $admin */
    private function render(int $status,string $title,string $body,array $admin): void
    {
        http_response_code($status);
        $license=(new LicenseManager($this->root))->config();
        $edition=is_array($license)?(string)($license['edition']??'unknown'):'unknown';
        echo Layout::admin($title,'<div class="admin-heading"><div><p class="eyebrow">OPERATIONS</p><h1>Email delivery</h1></div>'
            .'<span class="page-heading-tag">Private configuration</span></div>'.$body,
            '/admin/email',AdminSession::csrf(),$edition,$admin['role']);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
