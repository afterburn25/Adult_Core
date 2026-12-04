<?php

declare(strict_types=1);

namespace AdultCore\Member;

use RuntimeException;

/** Opt-in PHP mail or authenticated SMTP delivery for independently hosted sites. */
final class EmailDelivery
{
    public static function loadConfig(string $root): ?array
    {
        $path=$root.'/config/email.php';
        if (!is_file($path) || is_link($path)) return null;
        $before=@lstat($path);
        if (!is_array($before) || ($before['nlink']??0)!==1
            || ($before['size']??0)<1 || ($before['size']??0)>32768) {
            throw new RuntimeException('Private email configuration is unsafe.');
        }
        $config=require $path;
        clearstatcache(true,$path);
        $after=@lstat($path);
        foreach (['dev','ino','size','mtime','ctime','nlink'] as $field) {
            if (!is_array($after) || ($after[$field]??null)!==($before[$field]??null)) {
                throw new RuntimeException('Private email configuration changed while loading.');
            }
        }
        if (!is_array($config) || ($config['enabled']??false)!==true) return null;
        self::validateConfig($config);
        if (($config['transport']??'mail')==='smtp'
            && is_string($config['smtp']['username']??null)
            && DIRECTORY_SEPARATOR==='/' && ((int)@fileperms($path)&0077)!==0) {
            throw new RuntimeException('Authenticated SMTP configuration must be owner-readable only.');
        }
        return $config;
    }

    /** Validates a fixed HTTPS origin and bounded private transport settings. */
    public static function validateConfig(array $config): void
    {
        $from=$config['from']??null;
        $base=$config['base_url']??null;
        if (!is_string($from) || filter_var($from,FILTER_VALIDATE_EMAIL)===false
            || strlen($from)>190 || preg_match('/[\r\n]/',$from)
            || !is_string($base) || strlen($base)>255 || preg_match('/[\r\n]/',$base)) {
            throw new RuntimeException('Invalid email delivery configuration.');
        }
        $parts=parse_url($base);
        if (!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https'
            || !is_string($parts['host']??null) || !filter_var('https://'.$parts['host'],FILTER_VALIDATE_URL)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['port']) || isset($parts['path']) || rtrim($base,'/')!==$base) {
            throw new RuntimeException('Email base URL must be an HTTPS origin without a path.');
        }
        $transport=$config['transport']??'mail';
        if (!is_string($transport) || !in_array($transport,['mail','smtp'],true)) {
            throw new RuntimeException('Unsupported email transport.');
        }
        $alerts=$config['worker_alerts']??['enabled'=>false,'minimum_interval_seconds'=>21600];
        if (!is_array($alerts) || !is_bool($alerts['enabled']??null)
            || !is_int($alerts['minimum_interval_seconds']??null)
            || $alerts['minimum_interval_seconds']<300
            || $alerts['minimum_interval_seconds']>86400) {
            throw new RuntimeException('Invalid Pro worker alert configuration.');
        }
        if ($transport==='mail') return;
        $smtp=$config['smtp']??null;
        if (!is_array($smtp)) throw new RuntimeException('SMTP configuration is missing.');
        $host=$smtp['host']??null;$port=$smtp['port']??null;
        $encryption=$smtp['encryption']??null;$timeout=$smtp['timeout']??10;
        if (!is_string($host) || !self::validHost($host)
            || !is_int($port) || $port<1 || $port>65535
            || !is_string($encryption) || !in_array($encryption,['tls','starttls','none'],true)
            || !is_int($timeout) || $timeout<1 || $timeout>30) {
            throw new RuntimeException('Invalid SMTP endpoint configuration.');
        }
        if ($encryption==='none' && !self::loopbackHost($host)) {
            throw new RuntimeException('Unencrypted SMTP is allowed only for a local loopback relay.');
        }
        $username=$smtp['username']??null;$password=$smtp['password']??null;
        if (($username===null)!==($password===null)) {
            throw new RuntimeException('SMTP username and password must be configured together.');
        }
        if ($username!==null && (!is_string($username) || $username==='' || strlen($username)>190
            || preg_match('/[\x00-\x1f\x7f]/',$username)
            || !is_string($password) || $password==='' || strlen($password)>1024
            || preg_match('/[\r\n\0]/',$password))) {
            throw new RuntimeException('Invalid SMTP authentication configuration.');
        }
    }

    /** @param array<string,mixed> $config */
    public static function transport(array $config): string
    {
        self::validateConfig($config);
        return (string)($config['transport']??'mail');
    }

    /** @return array{enabled:bool,minimum_interval_seconds:int} */
    public static function workerAlerts(array $config): array
    {
        self::validateConfig($config);
        $alerts=$config['worker_alerts']??['enabled'=>false,'minimum_interval_seconds'=>21600];
        return [
            'enabled'=>(bool)$alerts['enabled'],
            'minimum_interval_seconds'=>(int)$alerts['minimum_interval_seconds'],
        ];
    }

    /** A local readiness predicate. It does not connect or certify delivery. */
    public static function runtimeAvailable(array $config): bool
    {
        try {
            $transport=self::transport($config);
            return $transport==='mail'
                ? function_exists('mail')
                : function_exists('stream_socket_client') && extension_loaded('openssl');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Neutral account recovery message; no passwords or adult-site branding. */
    public static function sendPasswordReset(string $recipient, string $token, array $config): bool
    {
        self::validateConfig($config);
        if (filter_var($recipient,FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/',$recipient)
            || !preg_match('/^[a-f0-9]{64}$/D',$token)) throw new RuntimeException('Invalid email delivery request.');
        $url=$config['base_url'].'/members/recover/reset?token='.$token;
        return self::deliver($recipient,'Account password reset',
            "You requested a password reset. Open the following one-time link:\n\n".$url
            ."\n\nThe link expires after 30 minutes. If you did not request it, ignore this message.\n",$config);
    }

    /** Privileged reset still requires the account's pre-enrolled MFA proof. */
    public static function sendAdminPasswordReset(string $recipient,string $token,array $config):bool
    {
        self::validateConfig($config);
        if (filter_var($recipient,FILTER_VALIDATE_EMAIL)===false || preg_match('/[\r\n]/',$recipient)
            || !preg_match('/^[a-f0-9]{64}$/D',$token)) throw new RuntimeException('Invalid email delivery request.');
        $url=$config['base_url'].'/admin/recover/reset?token='.$token;
        return self::deliver($recipient,'Administrator password recovery',
            "A privileged password recovery was requested. Open this one-time link:\n\n".$url
            ."\n\nThe link expires after 30 minutes and cannot reset the password without the account's existing authenticator or an unused MFA recovery code. If you did not request it, ignore this message.\n",$config);
    }

    public static function send(string $recipient, string $token, array $config): bool
    {
        self::validateConfig($config);
        if (filter_var($recipient,FILTER_VALIDATE_EMAIL)===false || preg_match('/[\r\n]/',$recipient)
            || !preg_match('/^[a-f0-9]{64}$/D',$token)) throw new RuntimeException('Invalid email delivery request.');
        $url=$config['base_url'].'/members/email/confirm?token='.$token;
        // The message uses deliberately neutral copy to protect account privacy.
        return self::deliver($recipient,'Confirm your account',
            "Confirm ownership of this email address using this one-time link:\n\n".$url
            ."\n\nThe link expires after 30 minutes. If you did not request it, ignore this message.\n",$config);
    }

    /** Sends only to the signed-in administrator selected by the controller. */
    public static function sendDiagnostic(string $recipient,array $config): bool
    {
        self::validateConfig($config);
        return self::deliver($recipient,'Adult Core email delivery test',
            "This neutral message was requested from the installed Adult Core administrator email diagnostics.\n\n"
            ."Transport acceptance does not guarantee inbox delivery or provider approval.\n",$config);
    }

    /**
     * Redacted Pro worker warning/recovery. No job, media, member or credential
     * identity is permitted into this automated message.
     */
    public static function sendWorkerAlert(string $recipient,array $report,bool $recovered,array $config): bool
    {
        self::validateConfig($config);
        $state=$report['diagnostic_state']??null;
        $failures=$report['consecutive_failures']??null;
        $stale=$report['stale_processing_jobs']??null;
        $failed=$report['failed_jobs']??null;
        if (!is_string($state) || !in_array($state,[
            'unsafe','never_observed','stale','interrupted','failed','queue_attention','idle_recent',
            'running','drained','draining','schema_pending','disabled'
        ],true) || !is_int($failures) || $failures<0 || $failures>1000000
            || !is_int($stale) || $stale<0 || $stale>1000000
            || !is_int($failed) || $failed<0 || $failed>1000000) {
            throw new RuntimeException('Invalid Pro worker alert report.');
        }
        $subject=$recovered?'Adult Core Pro video worker recovered':'Adult Core Pro video worker needs attention';
        $body=$recovered
            ?"The installed Pro video worker no longer reports the previously alerted local warning.\n\n"
            :"The installed Pro video worker reports a local warning that requires administrator review.\n\n";
        $body.="Diagnostic state: {$state}\n"
            ."Consecutive worker failures: {$failures}\n"
            ."Stale processing jobs: {$stale}\n"
            ."Retained failed jobs: {$failed}\n\n"
            ."Review the private administrator diagnostics and supervisor journal:\n"
            .$config['base_url']."/admin/pro-video-worker\n\n"
            ."Transport acceptance does not certify inbox delivery, supervisor operation, host safety or production readiness.\n";
        return self::deliver($recipient,$subject,$body,$config);
    }

    private static function deliver(string $recipient,string $subject,string $body,array $config): bool
    {
        self::validateConfig($config);
        if (filter_var($recipient,FILTER_VALIDATE_EMAIL)===false || preg_match('/[\r\n]/',$recipient)) {
            throw new RuntimeException('Invalid email delivery request.');
        }
        if (($config['transport']??'mail')==='smtp') {
            return (new SmtpTransport($config))->send($recipient,$subject,$body);
        }
        if (!function_exists('mail')) throw new RuntimeException('PHP mail transport is unavailable.');
        $headers=['From: '.$config['from'],'Content-Type: text/plain; charset=UTF-8','Auto-Submitted: auto-generated'];
        return mail($recipient,$subject,$body,implode("\r\n",$headers));
    }

    private static function validHost(string $host): bool
    {
        if ($host==='' || strlen($host)>253 || preg_match('/[\x00-\x20\x7f]/',$host)) return false;
        if (filter_var($host,FILTER_VALIDATE_IP)!==false) return true;
        if (preg_match('/[\/:@\[\]]/',$host)) return false;
        return filter_var('https://'.$host,FILTER_VALIDATE_URL)!==false
            && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i',$host)===1;
    }

    private static function loopbackHost(string $host): bool
    {
        return in_array(strtolower($host),['localhost','127.0.0.1','::1'],true);
    }
}
