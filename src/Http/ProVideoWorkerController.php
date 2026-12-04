<?php

declare(strict_types=1);

namespace AdultCore\Http;

use AdultCore\Auth\AdminSession;
use AdultCore\Auth\RolePolicy;
use AdultCore\Creator\CreatorVideoWorkerAlert;
use AdultCore\Creator\CreatorVideoWorkerMonitor;
use AdultCore\Database\Connection;
use AdultCore\Licensing\LicenseManager;
use AdultCore\UI\Layout;
use Throwable;

/** Manager-only, read-only local Pro worker diagnostics. */
final class ProVideoWorkerController
{
    public function __construct(private readonly string $root){}

    /** @param array{id:int,email:string,role:string} $admin */
    public function handle(string $method,array $admin):void
    {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        $config=(new LicenseManager($this->root))->config();
        $edition=is_array($config)?(string)($config['edition']??'unknown'):'unknown';
        if(!RolePolicy::allows($admin['role'],'site.settings.manage')||$edition!=='pro'){
            $this->render(403,$edition,$admin['role'],'<p>Video worker diagnostics require a Pro license and manager permission.</p>');return;
        }
        if($method!=='GET'){
            header('Allow: GET');$this->render(405,$edition,$admin['role'],'<p>Worker diagnostics are read-only.</p>');return;
        }
        $format=$_GET['format']??'html';
        if(!is_string($format)||!in_array($format,['html','json'],true)){
            $this->render(422,$edition,$admin['role'],'<p>Choose the standard page or redacted JSON export.</p>');return;
        }
        try{
            $pdo=Connection::open($this->root);
            if($pdo->query('SELECT edition FROM ac_installations WHERE id=1')->fetchColumn()!=='pro'){
                $this->render(403,$edition,$admin['role'],'<p>Installation edition does not match the Pro license.</p>');return;
            }
            $report=(new CreatorVideoWorkerMonitor($this->root,$pdo))->report();
            $report['alert_delivery']=(new CreatorVideoWorkerAlert($this->root,$pdo))->status();
            if($format==='json'){
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="adult-core-pro-video-worker-diagnostics.json"');
                header('X-Content-Type-Options: nosniff');
                echo json_encode($report,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);return;
            }
            $yes=static fn(bool $value):string=>$value?'Yes':'No';
            $age=$report['telemetry_age_seconds'];
            $html='<p class="intro">Local heartbeat, drain and bounded queue diagnostics for the shipped Pro creator-video worker. '
                .'This page never starts, stops, retries or drains work.</p>'
                .'<p role="status"><strong>Local diagnostic state: '.self::e((string)$report['diagnostic_state']).'</strong>. '
                .($report['manual_attention_required']?'Review the supervisor journal and retained private job evidence.':'No local diagnostic warning is currently asserted.').'</p>'
                .'<section class="panel"><h2>Worker observation</h2><table class="page-table"><tbody>'
                .self::row('Recent local invocation',$yes((bool)$report['recent_local_invocation']))
                .self::row('Last outcome',(string)$report['last_outcome'])
                .self::row('Last observation age',$age===null?'Not observed':(int)$age.' seconds')
                .self::row('Last successful invocation',is_string($report['last_success_at'])?$report['last_success_at']:'Not observed')
                .self::row('Last failed invocation',is_string($report['last_failure_at'])?$report['last_failure_at']:'Not observed')
                .self::row('Consecutive failures',(string)(int)$report['consecutive_failures'])
                .self::row('Worker currently holding local lock',$yes((bool)$report['local_worker_running']))
                .self::row('Drain requested',$yes((bool)$report['drain_requested']))
                .self::row('Local drain quiesced',$yes((bool)$report['local_worker_quiesced']))
                .'</tbody></table></section>'
                .'<section class="panel"><h2>Retained queue</h2><table class="page-table"><tbody>'
                .self::row('Queued jobs',(string)(int)$report['queued_jobs'])
                .self::row('Claimed processing jobs',(string)(int)$report['processing_jobs'])
                .self::row('Stale processing jobs',(string)(int)$report['stale_processing_jobs'])
                .self::row('Failed jobs',(string)(int)$report['failed_jobs'])
                .self::row('Attempts pending scan',(string)(int)$report['pending_scan_attempts'])
                .self::row('Attempts pending owner review',(string)(int)$report['pending_review_attempts'])
                .'</tbody></table></section>'
                .'<section class="panel"><h2>Email alerts</h2><table class="page-table"><tbody>'
                .self::row('Configured',$yes((bool)$report['alert_delivery']['configured']))
                .self::row('Transport locally available',$yes((bool)$report['alert_delivery']['runtime_available']))
                .self::row('Persisted state valid',$yes((bool)$report['alert_delivery']['state_valid']))
                .self::row('Warning currently retained',$yes((bool)$report['alert_delivery']['warning_active']))
                .self::row('Last transport result',(string)$report['alert_delivery']['last_result'])
                .self::row('Last delivery attempt',is_string($report['alert_delivery']['last_attempt_at'])
                    ?$report['alert_delivery']['last_attempt_at']:'Not attempted')
                .self::row('Last accepted warning',is_string($report['alert_delivery']['last_accepted_at'])
                    ?$report['alert_delivery']['last_accepted_at']:'Not accepted')
                .self::row('Last accepted recovery',is_string($report['alert_delivery']['last_recovery_at'])
                    ?$report['alert_delivery']['last_recovery_at']:'Not accepted')
                .'</tbody></table><p class="muted">Recipients and transport credentials are never displayed. '
                .'Accepted means only that the configured local transport accepted the message; it does not prove provider or inbox delivery.</p></section>'
                .'<p><a href="/admin/pro-video-worker?format=json" download="adult-core-pro-video-worker-diagnostics.json">Export redacted worker diagnostics (JSON)</a> · '
                .'<a href="/admin/health">Review site health</a></p>'
                .'<p class="muted">A recent heartbeat proves only that one cooperating local command ran. It does not prove systemd supervision, '
                .'external-worker or database-writer quiescence, monitored content-permitted hosting, load capacity, independent review or production readiness.</p>';
            $this->render(200,$edition,$admin['role'],$html);
        }catch(Throwable){
            $this->render(503,$edition,$admin['role'],'<p>Worker diagnostics are unavailable. Inspect private storage, database migrations and the supervisor journal.</p>');
        }
    }

    private function render(int $status,string $edition,string $role,string $html):void
    {
        http_response_code($status);
        echo Layout::admin('Video worker diagnostics',
            '<div class="admin-heading"><div><p class="eyebrow">PRO OPERATIONS</p><h1>Video worker diagnostics</h1></div>'
            .'<span class="page-heading-tag">Local read-only status</span></div>'.$html,
            '/admin/pro-video-worker',AdminSession::csrf(),$edition,$role);
    }

    private static function row(string $name,string $value):string
    {
        return '<tr><th scope="row">'.self::e($name).'</th><td>'.self::e($value).'</td></tr>';
    }

    private static function e(string $value):string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}
