<?php

declare(strict_types=1);

namespace AdultCore\Member;

use RuntimeException;

/**
 * Small, dependency-free SMTP client for self-hosted installations.
 *
 * It deliberately supports only the commands Adult Core needs: EHLO,
 * STARTTLS/implicit TLS, AUTH PLAIN or LOGIN, one recipient and one text body.
 * Responses and messages are bounded so a hostile endpoint cannot make a web
 * request consume unbounded memory. Credentials are never included in errors.
 */
final class SmtpTransport
{
    private const MAX_RESPONSE_BYTES = 16384;
    private const MAX_MESSAGE_BYTES = 65536;

    /** @param array<string,mixed> $config */
    public function __construct(private readonly array $config)
    {
        EmailDelivery::validateConfig($config);
        if (($config['transport'] ?? 'mail') !== 'smtp') {
            throw new RuntimeException('SMTP transport is not configured.');
        }
    }

    public function send(string $recipient,string $subject,string $body): bool
    {
        self::email($recipient);
        self::header($subject);
        if (strlen($body) > self::MAX_MESSAGE_BYTES || str_contains($body,"\0")) {
            throw new RuntimeException('Email message is invalid.');
        }
        $from=(string)$this->config['from'];
        $host=(string)$this->config['smtp']['host'];
        $port=(int)$this->config['smtp']['port'];
        $encryption=(string)$this->config['smtp']['encryption'];
        $timeout=(int)($this->config['smtp']['timeout'] ?? 10);
        $remote=self::remote($host,$port,$encryption==='tls'?'tls':'tcp');
        $context=stream_context_create(['ssl'=>[
            'verify_peer'=>true,
            'verify_peer_name'=>true,
            'allow_self_signed'=>false,
            'peer_name'=>$host,
            'SNI_enabled'=>true,
            'disable_compression'=>true,
        ]]);
        $errno=0;$error='';
        $stream=@stream_socket_client($remote,$errno,$error,$timeout,STREAM_CLIENT_CONNECT,$context);
        if (!is_resource($stream)) throw new RuntimeException('SMTP connection failed.');
        stream_set_timeout($stream,$timeout);
        try {
            $this->expect($stream,[220]);
            $capabilities=$this->ehlo($stream);
            if ($encryption==='starttls') {
                if (!isset($capabilities['STARTTLS'])) {
                    throw new RuntimeException('SMTP server does not advertise required STARTTLS.');
                }
                $this->command($stream,'STARTTLS',[220]);
                if (@stream_socket_enable_crypto($stream,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true) {
                    throw new RuntimeException('SMTP TLS negotiation failed.');
                }
                $capabilities=$this->ehlo($stream);
            }
            $this->authenticate($stream,$capabilities);
            $this->command($stream,'MAIL FROM:<'.$from.'>',[250]);
            $this->command($stream,'RCPT TO:<'.$recipient.'>',[250,251]);
            $this->command($stream,'DATA',[354]);
            $message=$this->message($recipient,$subject,$body);
            if (!$this->write($stream,$message."\r\n.\r\n")) {
                throw new RuntimeException('SMTP message write failed.');
            }
            $this->expect($stream,[250]);
            try { $this->command($stream,'QUIT',[221]); } catch (RuntimeException) { /* delivery already accepted */ }
            return true;
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string,string> */
    private function ehlo($stream): array
    {
        $host=(string)parse_url((string)$this->config['base_url'],PHP_URL_HOST);
        $response=$this->command($stream,'EHLO '.$host,[250]);
        $result=[];
        foreach ($response as $line) {
            $value=trim(substr($line,4));
            if ($value==='') continue;
            [$name,$parameters]=array_pad(preg_split('/\s+/', $value,2)?:[],2,'');
            $name=strtoupper($name);
            if (str_starts_with($name,'AUTH=')) {
                $result['AUTH']=trim(substr($name,5).' '.$parameters);
            } else {
                $result[$name]=$parameters;
            }
        }
        return $result;
    }

    /** @param array<string,string> $capabilities */
    private function authenticate($stream,array $capabilities): void
    {
        $smtp=$this->config['smtp'];
        $username=$smtp['username']??null;
        if (!is_string($username)) return;
        $password=(string)$smtp['password'];
        $advertised=strtoupper((string)($capabilities['AUTH']??''));
        $mechanisms=preg_split('/\s+/',trim($advertised))?:[];
        if (in_array('PLAIN',$mechanisms,true)) {
            $token=base64_encode("\0".$username."\0".$password);
            $reply=$this->command($stream,'AUTH PLAIN '.$token,[235,334]);
            if (str_starts_with($reply[0],'334')) {
                $this->command($stream,$token,[235]);
            }
            return;
        }
        if (in_array('LOGIN',$mechanisms,true)) {
            $this->command($stream,'AUTH LOGIN',[334]);
            $this->command($stream,base64_encode($username),[334]);
            $this->command($stream,base64_encode($password),[235]);
            return;
        }
        throw new RuntimeException('SMTP server does not advertise a supported authentication method.');
    }

    private function message(string $recipient,string $subject,string $body): string
    {
        $from=(string)$this->config['from'];
        $domain=(string)parse_url((string)$this->config['base_url'],PHP_URL_HOST);
        $normalized=preg_replace("/\r\n|\r|\n/","\r\n",$body);
        if (!is_string($normalized)) throw new RuntimeException('Email message is invalid.');
        $normalized=preg_replace('/(?m)^\./','..',$normalized);
        if (!is_string($normalized)) throw new RuntimeException('Email message is invalid.');
        $normalized=rtrim($normalized,"\r\n");
        $headers=[
            'Date: '.gmdate('D, d M Y H:i:s').' +0000',
            'Message-ID: <'.bin2hex(random_bytes(16)).'@'.$domain.'>',
            'From: '.$from,
            'To: '.$recipient,
            'Subject: '.$subject,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Auto-Submitted: auto-generated',
        ];
        $message=implode("\r\n",$headers)."\r\n\r\n".$normalized;
        if (strlen($message)>self::MAX_MESSAGE_BYTES) throw new RuntimeException('Email message is too large.');
        return $message;
    }

    /** @return list<string> */
    private function command($stream,string $command,array $codes): array
    {
        if (strlen($command)>4096 || preg_match('/[\r\n]/',$command)) {
            throw new RuntimeException('SMTP command is invalid.');
        }
        if (!$this->write($stream,$command."\r\n")) throw new RuntimeException('SMTP command write failed.');
        return $this->expect($stream,$codes);
    }

    /** @return list<string> */
    private function expect($stream,array $codes): array
    {
        $lines=[];$bytes=0;$expectedCode=null;
        do {
            $line=fgets($stream,2049);
            if (!is_string($line)) throw new RuntimeException('SMTP response was not received.');
            $bytes+=strlen($line);
            if ($bytes>self::MAX_RESPONSE_BYTES || !preg_match('/^(\d{3})([ -])/', $line,$match)) {
                throw new RuntimeException('SMTP response is invalid.');
            }
            $code=(int)$match[1];
            $expectedCode??=$code;
            if ($code!==$expectedCode) throw new RuntimeException('SMTP response is inconsistent.');
            $lines[]=rtrim($line,"\r\n");
            $continuation=$match[2]==='-';
        } while ($continuation);
        $meta=stream_get_meta_data($stream);
        if (($meta['timed_out']??false)===true || !in_array($expectedCode,$codes,true)) {
            throw new RuntimeException('SMTP server refused the request (code '.$expectedCode.').');
        }
        return $lines;
    }

    private function write($stream,string $bytes): bool
    {
        $offset=0;$length=strlen($bytes);
        while ($offset<$length) {
            $written=fwrite($stream,substr($bytes,$offset));
            if (!is_int($written) || $written<1) return false;
            $offset+=$written;
        }
        return true;
    }

    private static function remote(string $host,int $port,string $scheme): string
    {
        $wrapped=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)!==false?'['.$host.']':$host;
        return $scheme.'://'.$wrapped.':'.$port;
    }

    private static function email(string $value): void
    {
        if (strlen($value)>190 || preg_match('/[\r\n\0]/',$value)
            || filter_var($value,FILTER_VALIDATE_EMAIL)===false) {
            throw new RuntimeException('Email address is invalid.');
        }
    }

    private static function header(string $value): void
    {
        if ($value==='' || strlen($value)>190 || preg_match('/[\r\n\0]/',$value)) {
            throw new RuntimeException('Email header is invalid.');
        }
    }
}
