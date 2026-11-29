<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Licensing\CajunWebClient;
use AdultCore\Licensing\CwpStagingAudit;

$checks = 0;
$assert = static function (string $label, bool $condition) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('Staging audit test failed: ' . $label);
};
$reject = static function (string $label, Closure $fn) use ($assert): void {
    try { $fn(); $assert($label, false); }
    catch (InvalidArgumentException) { $assert($label, true); }
};

$assert('Staging path allowed', CwpStagingAudit::endpoint('https://staging.cajunwebpro.com/api/validate.php') === 'https://staging.cajunwebpro.com/api/validate.php');
$assert('Nested approved subdomain allowed', CwpStagingAudit::endpoint('https://audit.staging.cajunwebpro.com:443/api/validate.php') === 'https://audit.staging.cajunwebpro.com/api/validate.php');
$reject('Primary domain opt-in required', static fn() => CwpStagingAudit::endpoint('https://cajunwebpro.com/api/validate.php'));
$assert('Explicit primary domain approved', CwpStagingAudit::endpoint('https://cajunwebpro.com/api/validate.php', true) === CajunWebClient::ENDPOINT);
foreach ([
    'http://staging.cajunwebpro.com/api/validate.php',
    'https://staging.cajunwebpro.com.evil.example/api/validate.php',
    'https://cajunwebpro.com@evil.example/api/validate.php',
    'https://evil.example@staging.cajunwebpro.com/api/validate.php',
    'https://staging.cajunwebpro.com:8443/api/validate.php',
    'https://staging.cajunwebpro.com/api/validate.php?secret=123',
    'https://staging.cajunwebpro.com/api/validate.php#fragment',
    'https://staging.cajunwebpro.com/api/validate.php/extra',
    'https://127.0.0.1/api/validate.php',
    'https://staging.cajunwebpro.com\\@evil.example/api/validate.php',
    'https://staging.cajunwebpro.com/api/%76alidate.php',
    "https://staging.cajunwebpro.com/api/validate.php\n",
    'https://staging..cajunwebpro.com/api/validate.php',
] as $bad) {
    $reject('Untrusted or malformed endpoint refused ' . substr($bad, 0, 24), static fn() => CwpStagingAudit::endpoint($bad, true));
}

foreach ([
    [CajunWebClient::class, 'key', 0],
    [CajunWebClient::class, 'validate', 0],
    [CajunWebClient::class, 'resolve', 0],
    [CajunWebClient::class, 'request', 0],
    [CajunWebClient::class, 'postToEndpoint', 1],
    [CwpStagingAudit::class, 'run', 1],
] as [$class, $method, $index]) {
    $parameter = (new ReflectionMethod($class, $method))->getParameters()[$index];
    $assert('Sensitive licensing argument redacted: '.$method, count($parameter->getAttributes(SensitiveParameter::class))===1);
}

$outside = sys_get_temp_dir() . '/ac-staging-audit-' . bin2hex(random_bytes(8));
if (!mkdir($outside, 0700)) throw new RuntimeException('Could not prepare audit test fixture.');
$keyPath = $outside . '/key';
$key = 'SYNTHETIC-KEY-ONLY-1234';
try {
    file_put_contents($keyPath, $key . "\n");
    chmod($keyPath, 0600);
    $assert('Private key read from outside source checkout', CwpStagingAudit::readKey($keyPath, dirname(__DIR__)) === $key);
    chmod($outside, 0755);
    clearstatcache(true, $outside);
    $reject('Key in publicly traversable directory refused',
        static fn() => CwpStagingAudit::readKey($keyPath, dirname(__DIR__)));
    chmod($outside, 0700);
    clearstatcache(true, $outside);
    $assert('Restored private vault allows key audit',
        CwpStagingAudit::readKey($keyPath, dirname(__DIR__)) === $key);
    chmod($keyPath, 0644);
    $reject('World-readable license key refused', static fn() => CwpStagingAudit::readKey($keyPath, dirname(__DIR__)));
    chmod($keyPath, 0600);
    $alias = $outside . '/alias';
    symlink($keyPath, $alias);
    $reject('License key symlink refused', static fn() => CwpStagingAudit::readKey($alias, dirname(__DIR__)));
    unlink($alias);
    if (!link($keyPath, $alias)) throw new RuntimeException('Could not create key hard-link fixture.');
    try {
        $reject('Multiply linked license key refused', static fn() => CwpStagingAudit::readKey($keyPath, dirname(__DIR__)));
        $reject('Hard-linked key alias refused', static fn() => CwpStagingAudit::readKey($alias, dirname(__DIR__)));
    } finally { unlink($alias); }
    $assert('Single-link key accepted after alias removal', CwpStagingAudit::readKey($keyPath, dirname(__DIR__)) === $key);
    file_put_contents($keyPath, "FIRST-KEY\nSECOND-KEY\n");
    $reject('Multiple keys refused', static fn() => CwpStagingAudit::readKey($keyPath, dirname(__DIR__)));
    $reject('Directory rejected', static fn() => CwpStagingAudit::readKey($outside, dirname(__DIR__)));
    $reject('Source-local key rejected', static fn() => CwpStagingAudit::readKey(__FILE__, dirname(__DIR__)));
    file_put_contents($keyPath, str_repeat('A', 1100));
    $reject('Oversize key refused', static fn() => CwpStagingAudit::readKey($keyPath, dirname(__DIR__)));
    file_put_contents($keyPath, "$key\n");

    $sku = CajunWebClient::SKU_LITE_MONTH;
    $domain = 'creator.example';
    $calls = [];
    $transport = static function (string $request) use (&$calls, $sku, $domain, $key): array {
        $in = json_decode($request, true, 8, JSON_THROW_ON_ERROR);
        $calls[] = $in;
        $allowed = $in['license_key'] === $key && $in['product_id'] === $sku && $in['domain'] === $domain;
        return ['status' => 200, 'body' => json_encode(['authorized' => $allowed], JSON_THROW_ON_ERROR)];
    };
    $report = CwpStagingAudit::run(new CajunWebClient($transport), $key, $domain, $sku);
    $assert('Matching product authorizes', $report['outcome'] === 'passed');
    $assert('Edition comes from product', $report['edition'] === 'lite');
    $assert('Monthly term is preserved', $report['term'] === 'month');
    $assert('Exactly five read-only validation calls', count($calls) === 5 && $report['api_calls'] === 5);
    $assert('Correct product first', $calls[0]['product_id'] === $sku && $calls[0]['domain'] === $domain);
    $otherSkus = array_values(array_filter(array_keys(CajunWebClient::products()), static fn(string $other): bool => $other !== $sku));
    $assert('All three other product checks are separately denied',
        array_keys($report['checks']['other_products']) === $otherSkus
        && count(array_filter($report['checks']['other_products'], static fn(string $answer): bool => $answer === 'denied')) === 3
        && array_column(array_slice($calls, 1, 3), 'product_id') === $otherSkus);
    $assert('Unregistered domain denied', $report['checks']['unregistered_domain'] === 'denied'
        && $calls[4]['domain'] === CwpStagingAudit::NEGATIVE_DOMAIN
        && $calls[4]['product_id'] === $sku);
    $assert('Report never includes the private key', !str_contains(json_encode($report, JSON_THROW_ON_ERROR), $key));
    $assert('Report carries a bounded canonical UTC timestamp',
        preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/D', $report['checked_at'])===1
        && abs((new DateTimeImmutable($report['checked_at']))->getTimestamp()-time())<=5);

    $reports=[];
    foreach (array_keys(CajunWebClient::products()) as $product) {
        $client=new CajunWebClient(static function(string $request) use ($domain,$product): array {
            $in=json_decode($request,true,8,JSON_THROW_ON_ERROR);
            return ['status'=>200,'body'=>json_encode(['authorized'=>$in['product_id']===$product&&$in['domain']===$domain],JSON_THROW_ON_ERROR)];
        });
        $reports[]=CwpStagingAudit::run($client,$key,$domain,$product);
    }
    $summary=CwpStagingAudit::summarizeReports($reports);
    $assert('All four supplied report checks pass without certifying issuer or billing',
        $summary['all_reported_checks_passed'] && $summary['all_reports_recent']
        && $summary['schema']==='cwp-staging-report-review-v2'
        && !$summary['issuer_time_authenticated'] && !$summary['issuer_evidence_authenticated']
        && !$summary['billing_lifecycle_verified'] && !$summary['production_ready']);
    $noTimestamp=$reports[0];unset($noTimestamp['checked_at']);
    $reject('Legacy report without UTC timestamp refused', static fn()=>CwpStagingAudit::summarizeReports([$noTimestamp]));
    foreach ([
        'two-day-old report'=>gmdate('Y-m-d\\TH:i:s\\Z',time()-172800),
        'future timestamp'=>gmdate('Y-m-d\\TH:i:s\\Z',time()+3600),
        'malformed calendar date'=>'2026-02-30T12:00:00Z',
        'explicit timezone offset'=>gmdate('Y-m-d\\TH:i:s+00:00'),
        'lowercase UTC marker'=>strtolower(gmdate('Y-m-d\\TH:i:s\\Z')),
    ] as $label=>$stamp) {
        $bad=$reports[0];$bad['checked_at']=$stamp;
        $reject('Staging review refuses '.$label,
            static fn()=>CwpStagingAudit::summarizeReports([$bad]));
    }
    $recent=$reports[0];$recent['checked_at']=gmdate('Y-m-d\\TH:i:s\\Z',time()-3600);
    $assert('Previously issued report within one-day policy remains structurally reviewable',
        CwpStagingAudit::summarizeReports([$recent])['products'][$recent['sku']]==='passed');
    $assert('Missing product report blocks completeness', !CwpStagingAudit::summarizeReports(array_slice($reports,0,3))['all_reported_checks_passed']);
    $reject('Duplicate report rejected', static fn()=>CwpStagingAudit::summarizeReports([$reports[0],$reports[0]]));
    $invalid=$reports[0];$invalid['edition']='invalid';
    $reject('Contradictory identity refused', static fn()=>CwpStagingAudit::summarizeReports([$invalid]));
    $invalid=$reports[0];$invalid['checks']['unregistered_domain']='valid';
    $reject('Contradictory outcome refused', static fn()=>CwpStagingAudit::summarizeReports([$invalid]));
    $invalid['outcome']='failed';
    $assert('Confirmed failure preserved in offline review', CwpStagingAudit::summarizeReports([$invalid])['products'][$invalid['sku']]==='failed');
    $invalid=$reports[0];$invalid['checks']['other_products']=[];
    $reject('Missing competing controls refused', static fn()=>CwpStagingAudit::summarizeReports([$invalid]));
    $invalid=$reports[0];$invalid['checks']['unregistered_domain']='transient';$invalid['outcome']='inconclusive';
    $assert('Inconclusive report cannot pass', !CwpStagingAudit::summarizeReports([$invalid,...array_slice($reports,1)])['all_reported_checks_passed']);

    // Exercise the shipped offline CLI, including exit codes and output
    // redaction. Every file is generated locally; no issuer is contacted.
    $reportPaths=[];
    foreach ($reports as $index=>$fixtureReport) {
        $path=$outside.'/report-'.$index.'.json';
        file_put_contents($path,json_encode($fixtureReport,JSON_THROW_ON_ERROR));
        chmod($path,0600);
        $reportPaths[]=$path;
    }
    $badReport=$outside.'/bad-report.json';
    $linkedReport=$outside.'/linked-report.json';
    $review=static function(array $paths):array {
        $command=escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/scripts/review-cwp-staging-reports.php');
        foreach($paths as $path)$command.=' '.escapeshellarg($path);
        $lines=[];$exit=0;
        exec($command.' 2>&1',$lines,$exit);
        return [$exit,implode("\n",$lines)];
    };
    try {
        [$exit,$output]=$review($reportPaths);
        $assert('Complete CLI report review exits zero', $exit===0 && json_decode($output,true,8,JSON_THROW_ON_ERROR)===$summary);
        chmod($reportPaths[0],0644);
        [$exit,$output]=$review($reportPaths);
        $assert('World-readable staging report refused', $exit===64);
        chmod($reportPaths[0],0600);
        chmod($outside,0755);
        clearstatcache(true,$outside);
        [$exit,$output]=$review($reportPaths);
        $assert('Report in publicly traversable directory refused', $exit===64);
        chmod($outside,0700);
        clearstatcache(true,$outside);
        [$exit,$output]=$review($reportPaths);
        $assert('Restored private report permissions regain review', $exit===0);
        $oldReport=$reports[0];
        $oldReport['checked_at']=gmdate('Y-m-d\\TH:i:s\\Z',time()-172800);
        file_put_contents($badReport,json_encode($oldReport,JSON_THROW_ON_ERROR));
        chmod($badReport,0600);
        [$exit,$output]=$review([$badReport,...array_slice($reportPaths,1)]);
        $assert('CLI refuses stale supplied report before declaring four-SKU pass',
            $exit===64 && !str_contains($output,$key));
        [$exit,$output]=$review(array_slice($reportPaths,0,3));
        $assert('Missing product exits one', $exit===1 && json_decode($output,true,8,JSON_THROW_ON_ERROR)['all_reported_checks_passed']===false);
        [$exit,$output]=$review([]);
        $assert('No reports returns all products missing', $exit===1 && count(array_filter(json_decode($output,true,8,JSON_THROW_ON_ERROR)['products'],static fn($v)=>$v==='missing'))===4);
        [$exit,$output]=$review([$reportPaths[0],$reportPaths[0]]);
        $assert('Duplicate report exits 64', $exit===64);
        [$exit,$output]=$review([...$reportPaths,$reportPaths[0]]);
        $assert('More than four report files refused', $exit===64);
        file_put_contents($badReport,'invalid JSON '.$key);
        [$exit,$output]=$review([$badReport]);
        $assert('Malformed JSON refused without echoing input', $exit===64 && !str_contains($output,$key));
        file_put_contents($badReport,str_repeat('x',16385));
        [$exit,$output]=$review([$badReport]);
        $assert('Oversize report refused', $exit===64);
        file_put_contents($badReport,json_encode($invalid,JSON_THROW_ON_ERROR));
        [$exit,$output]=$review([$badReport,...array_slice($reportPaths,1)]);
        $assert('Inconclusive result exits one', $exit===1 && json_decode($output,true,8,JSON_THROW_ON_ERROR)['products'][$invalid['sku']]==='inconclusive');
        if (!link($reportPaths[0], $linkedReport)) throw new RuntimeException('Could not create report hard-link fixture.');
        try {
            [$exit,$output]=$review($reportPaths);
            $assert('Multiply linked staging report refused', $exit===64);
            [$exit,$output]=$review([$linkedReport]);
            $assert('Hard-linked report alias refused', $exit===64);
        } finally { unlink($linkedReport); }
        [$exit,$output]=$review($reportPaths);
        $assert('Single-link reports accepted after alias removal', $exit===0);
        symlink($reportPaths[0],$linkedReport);
        [$exit,$output]=$review([$linkedReport]);
        $assert('Linked report refused', $exit===64);
        [$exit,$output]=$review([$outside.'/missing.json']);
        $assert('Missing report file refused', $exit===64);
    } finally {
        foreach([...$reportPaths,$badReport,$linkedReport] as $path)if(is_file($path)||is_link($path))unlink($path);
    }

    // If any *one* of the three competing SKUs is incorrectly authorized,
    // the audit must fail rather than misreport a valid single-product grant.
    foreach (array_keys(CajunWebClient::products()) as $expectedSku) {
        foreach (array_keys(CajunWebClient::products()) as $unexpectedSku) {
            if ($unexpectedSku === $expectedSku) continue;
            $overbroad = new CajunWebClient(static function (string $request) use ($expectedSku, $unexpectedSku, $domain): array {
                $in = json_decode($request, true, 8, JSON_THROW_ON_ERROR);
                $authorized = $in['domain'] === $domain
                    && in_array($in['product_id'], [$expectedSku, $unexpectedSku], true);
                return ['status' => 200, 'body' => json_encode(['authorized' => $authorized], JSON_THROW_ON_ERROR)];
            });
            $result = CwpStagingAudit::run($overbroad, $key, $domain, $expectedSku);
            $assert('Cross-product grant never passes '.$expectedSku.' / '.$unexpectedSku,
                $result['outcome'] === 'failed'
                && $result['checks']['other_products'][$unexpectedSku] === 'valid');
        }
    }
    // A transient answer for any individual competing SKU is inconclusive,
    // not equivalent to a definitive denial.
    foreach (array_keys(CajunWebClient::products()) as $uncertainSku) {
        $uncertain = new CajunWebClient(static function (string $request) use ($sku, $domain, $uncertainSku): array {
            $in = json_decode($request, true, 8, JSON_THROW_ON_ERROR);
            if ($in['product_id'] === $uncertainSku && $in['domain'] === $domain) {
                return ['status' => 503, 'body' => '{}'];
            }
            return ['status' => 200, 'body' => json_encode([
                'authorized' => $in['product_id'] === $sku && $in['domain'] === $domain,
            ], JSON_THROW_ON_ERROR)];
        });
        $result = CwpStagingAudit::run($uncertain, $key, $domain, $sku);
        $assert('Staging control outage is inconclusive '.$uncertainSku, $result['outcome'] === 'inconclusive');
    }

    // Definitive failures must not be hidden behind unrelated outages.
    foreach (['positive_denied', 'cross_product_granted', 'negative_domain_granted'] as $fault) {
        $mixed = new CajunWebClient(static function (string $request) use ($sku, $domain, $fault): array {
            $in = json_decode($request, true, 8, JSON_THROW_ON_ERROR);
            if ($in['domain'] === CwpStagingAudit::NEGATIVE_DOMAIN) {
                return ['status'=>200, 'body'=>json_encode(['authorized'=>$fault==='negative_domain_granted'], JSON_THROW_ON_ERROR)];
            }
            if ($in['product_id'] === $sku) {
                return ['status'=>200, 'body'=>json_encode(['authorized'=>$fault!=='positive_denied'], JSON_THROW_ON_ERROR)];
            }
            if ($fault==='cross_product_granted' && $in['product_id']===CajunWebClient::SKU_PRO_MONTH) {
                return ['status'=>200, 'body'=>'{"authorized":true}'];
            }
            return ['status'=>503, 'body'=>'{}'];
        });
        $result = CwpStagingAudit::run($mixed, $key, $domain, $sku);
        $assert('Confirmed failure takes precedence over outage: '.$fault, $result['outcome']==='failed');
        $assert('Mixed verdict still records all five controls: '.$fault, $result['api_calls']===5);
    }

    $allTrue = new CajunWebClient(static fn(string $request): array => ['status'=>200, 'body'=>'{"authorized":true}']);
    $assert('Master/overbroad grants fail negative controls', CwpStagingAudit::run($allTrue, $key, $domain, $sku)['outcome'] === 'failed');
    $allFalse = new CajunWebClient(static fn(string $request): array => ['status'=>200, 'body'=>'{"authorized":false}']);
    $assert('Unlicensed product is not accepted', CwpStagingAudit::run($allFalse, $key, $domain, $sku)['outcome'] === 'failed');
    foreach ([429, 503, 400, 302] as $status) {
        $client = new CajunWebClient(static fn(string $request): array => ['status'=>$status, 'body'=>'{"authorized":false}']);
        $assert("Issuer $status is inconclusive", CwpStagingAudit::run($client, $key, $domain, $sku)['outcome'] === 'inconclusive');
    }
    $malformed = new CajunWebClient(static fn(string $request): array => ['status'=>200, 'body'=>'{"authorized":"no"}']);
    $assert('Non-boolean verdict is inconclusive', CwpStagingAudit::run($malformed, $key, $domain, $sku)['outcome'] === 'inconclusive');
    $reject('Unregistered product rejected before contacting authority', static fn() => CwpStagingAudit::run($allTrue, $key, $domain, 'NOT-A-REAL-SKU'));
    $reject('Negative test domain cannot be used as licensed domain', static fn() => CwpStagingAudit::run($allTrue, $key, CwpStagingAudit::NEGATIVE_DOMAIN, $sku));
    $reject('Invalid domain rejected before contacting authority', static fn() => CwpStagingAudit::run($allTrue, $key, 'http://domain.example', $sku));
    // CLI refuses to probe without explicit confirmation and without reading a license key from argv.
    $cli = dirname(__DIR__) . '/scripts/audit-cwp-staging.php';
    $cmd = 'php ' . escapeshellarg($cli) . ' --sku=' . escapeshellarg($sku) . ' --key-file=' . escapeshellarg($keyPath) . ' --domain=' . escapeshellarg($domain);
    exec($cmd . ' 2>&1', $output, $exit);
    $assert('CLI requires explicit operator confirmation', $exit === 64);
    $assert('CLI never outputs the license key', !str_contains(implode("\n", $output), $key));
    $cmd .= ' --confirm-readonly --endpoint=' . escapeshellarg('https://bad.example/api/validate.php');
    exec($cmd . ' 2>&1', $output2, $exit2);
    $assert('CLI refuses untrusted HTTPS endpoint', $exit2 === 64);
    $assert('CLI never sends key to or prints untrusted endpoint', !str_contains(implode("\n", $output2), $key));
} finally {
    @unlink($keyPath);
    @rmdir($outside);
}

echo "Passed $checks read-only Cajun Web Pro staging audit checks.\n";
