<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Release\SourceArchive;

if (!class_exists(ZipArchive::class)) {
    throw new RuntimeException('Offline signed-source tests require ext-zip.');
}
$checks = 0;
$check = static function (bool $value, string $message) use (&$checks): void {
    if (!$value) throw new RuntimeException('Signed source test: ' . $message);
    ++$checks;
};
$reject = static function (callable $action, string $message) use ($check): void {
    try {
        $action();
    } catch (RuntimeException) {
        $check(true, $message);
        return;
    }
    $check(false, $message);
};
$dir = sys_get_temp_dir() . '/ac-source-sign-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) throw new RuntimeException('Cannot prepare test directory.');
$zipPath = $dir . '/source.zip';
$required = [
    'VERSION' => "0.8.12-host-https-audit-dev\n",
    'public/index.php' => '<?php echo "safe";',
    'public/.htaccess' => 'Options -Indexes',
    'install/index.php' => '<?php echo "installer";',
    'config/editions/lite.json' => '{"id":"lite"}',
    'config/editions/pro.json' => '{"id":"pro"}',
    'src/Support/Autoload.php' => '<?php',
];
$makeZip = static function (array $entries) use ($zipPath): void {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot build test source ZIP.');
    }
    foreach ($entries as $path => $data) {
        if (!$zip->addFromString($path, $data)) throw new RuntimeException('Cannot add test entry.');
        $index = $zip->locateName($path);
        if ($index === false || !$zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
            throw new RuntimeException('Cannot normalize test ZIP entry mode.');
        }
    }
    $zip->close();
};
$keys = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
if ($keys === false) throw new RuntimeException('Cannot create test signing key.');
$details = openssl_pkey_get_details($keys);
$public = $details['key'];
$sign = static function (string $json) use ($keys): string {
    if (!openssl_sign($json, $signature, $keys, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Cannot sign test manifest.');
    }
    return base64_encode($signature);
};
try {
    $makeZip($required);
    $json = SourceArchive::manifestJson($zipPath);
    $signature = $sign($json);
    $check(SourceArchive::verify($zipPath, $json, $signature, $public) === '0.8.12-host-https-audit-dev',
        'Trusted signature verifies every file of a complete Lite/Pro source ZIP');
    $check(count(json_decode($json, true, 12, JSON_THROW_ON_ERROR)['files']) === count($required),
        'Manifest includes the complete archive, not just selected files');
    $boundCommit = str_repeat('a', 40);
    $makeZip($required + ['SOURCE_COMMIT' => $boundCommit . "\n"]);
    $boundJson = SourceArchive::manifestJson($zipPath);
    $boundData = json_decode($boundJson, true, 12, JSON_THROW_ON_ERROR);
    $check(($boundData['source_commit'] ?? null) === $boundCommit
        && SourceArchive::verifiedInventory(
            $zipPath, $boundJson, $sign($boundJson), $public
        )['source_commit'] === $boundCommit,
        'Signed source manifest binds an optional exact Git commit marker');
    $wrongCommit = $boundData;
    $wrongCommit['source_commit'] = str_repeat('b', 40);
    $wrongCommitJson = json_encode(
        $wrongCommit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ) . "\n";
    $reject(static fn() => SourceArchive::verify(
        $zipPath, $wrongCommitJson, $sign($wrongCommitJson), $public
    ), 'Authentically signed but mismatched source commit rejected');
    $makeZip($required + ['SOURCE_COMMIT' => "not-a-commit\n"]);
    $reject(static fn() => SourceArchive::inventory($zipPath),
        'Malformed source commit marker rejected');
    $makeZip($required);
    $reject(static fn() => SourceArchive::verify($zipPath, $json . ' ', $signature, $public),
        'Changed signed manifest bytes rejected');
    $reject(static fn() => SourceArchive::verify($zipPath, $json, base64_encode(random_bytes(256)), $public),
        'Forged detached signature rejected');
    $makeZip($required + ['public/extra.txt' => 'unlisted']);
    $reject(static fn() => SourceArchive::verify($zipPath, $json, $signature, $public),
        'Added archive file rejected despite valid signed original contents');
    $changed = $required;
    $changed['public/index.php'] = '<?php echo "tampered";';
    $makeZip($changed);
    $reject(static fn() => SourceArchive::verify($zipPath, $json, $signature, $public),
        'Modified PHP content rejected');
    $changed = $required;
    $changed['VERSION'] = "0.8.13-dev\n";
    $makeZip($changed);
    $reject(static fn() => SourceArchive::verify($zipPath, $json, $signature, $public),
        'Mismatched release version rejected');
    $changed = $required;
    unset($changed['public/.htaccess']);
    $makeZip($changed);
    $reject(static fn() => SourceArchive::inventory($zipPath),
        'Missing public webserver safety file rejected');
    foreach ([
        '../config/app-key.php',
        'config/app-key.php',
        'config/email.php',
        'storage/license-cache.json',
        'public/./index.php',
        'public/../index.php',
        'public/index.php/',
        'src/Support/private/file.php',
        // A signed publisher ZIP must not ship an exposed VCS tree or
        // unexpected executable handler into a future public document root.
        'public/assets/.svn/entries',
        'public/assets/.hg/hgrc',
        'public/assets/run.php83',
        'public/assets/run.pht',
        'public/assets/run.phps',
        'public/assets/.hidden/config',
        'public/.well-known/acme-challenge/customer-token',
        'public/config/credentials.json',
        'public/assets/database.json',
        'public/assets/composer.json',
    ] as $path) {
        $makeZip($required + [$path => 'bad']);
        $reject(static fn() => SourceArchive::inventory($zipPath), 'Dangerous ZIP entry rejected: ' . $path);
    }
    $makeZip($required + ['public/assets/oversized.css' => str_repeat('Z', SourceArchive::MAX_ENTRY_BYTES + 1)]);
    $reject(static fn() => SourceArchive::inventory($zipPath),
        'Compression cannot bypass the maximum unpacked file size');
    $makeZip($required + ['PUBLIC/INDEX.PHP' => 'collision']);
    $reject(static fn() => SourceArchive::inventory($zipPath),
        'Case-insensitive duplicate entry rejected');
    // Detect conflicts in directory components, not just complete names.
    foreach ([
        ['public/assets' => 'file', 'public/assets/site.css' => 'child'],
        ['public/assets/site.css' => 'child', 'public/assets' => 'file'],
        ['public/Assets/one.css' => 'one', 'public/assets/two.css' => 'two'],
        ['PUBLIC/other.css' => 'case conflict'],
        ['config/editions' => 'file conflicts with existing directory'],
    ] as $conflicts) {
        $makeZip($required + $conflicts);
        $reject(static fn() => SourceArchive::inventory($zipPath),
            'ZIP rejects conflicting parent components');
        $manifest = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        foreach ($conflicts as $path => $bytes) {
            $manifest['files'][] = ['path'=>$path,'sha256'=>hash('sha256',$bytes)];
        }
        $conflictingJson = json_encode($manifest, JSON_THROW_ON_ERROR);
        $reject(static fn() => \AdultCore\Release\SignedManifest::verify($conflictingJson,$sign($conflictingJson),$public),
            'Detached signature alone cannot authorize conflicting manifest paths');
    }
    $makeZip($required + ['public/assets/one.css'=>'one','public/assets/two.css'=>'two']);
    $good = SourceArchive::manifestJson($zipPath);
    $check(SourceArchive::verify($zipPath,$good,$sign($good),$public)==='0.8.12-host-https-audit-dev',
        'Ordinary shared directory prefixes remain valid');
    $makeZip($required);
    $zip = new ZipArchive();
    $zip->open($zipPath);
    $index = $zip->locateName('public/index.php');
    $zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, 0120777 << 16);
    $zip->close();
    $reject(static fn() => SourceArchive::inventory($zipPath),
        'Unix symlink file type rejected');
    $makeZip($required);
    $zip = new ZipArchive();
    $zip->open($zipPath);
    $index = $zip->locateName('public/index.php');
    $zip->setExternalAttributesIndex($index, ZipArchive::OPSYS_UNIX, 0104755 << 16);
    $zip->close();
    $reject(static fn() => SourceArchive::inventory($zipPath),
        'Unix setuid file permission rejected');
    $makeZip($required);
    $privatePath = $dir . '/private.pem';
    $publicPath = $dir . '/trusted-public.pem';
    openssl_pkey_export($keys, $privateText);
    file_put_contents($privatePath, $privateText);
    chmod($privatePath,0600);
    file_put_contents($publicPath, $public);
    $manifestPath = $dir . '/source.manifest.json';
    $signaturePath = $dir . '/source.manifest.sig';
    $run = static function (array $args) use ($dir): int {
        $cmd = implode(' ', array_map('escapeshellarg', array_merge([PHP_BINARY], $args)));
        exec($cmd . ' 2>&1', $ignored, $code);
        return $code;
    };
    $root = dirname(__DIR__);
    $signer=$root.'/scripts/sign-source-release.php';
    chmod($privatePath,0644);
    $check($run([$signer,$zipPath,$privatePath,$manifestPath,$signaturePath])!==0
        && !file_exists($manifestPath) && !file_exists($signaturePath),
        'Nonprivate signing key refused before creating artifacts');
    chmod($privatePath,0600);
    $badKey=$dir.'/invalid-key.pem';
    file_put_contents($badKey,str_repeat('x',16385));chmod($badKey,0600);
    $check($run([$signer,$zipPath,$badKey,$manifestPath,$signaturePath])!==0
        && !file_exists($manifestPath) && !file_exists($signaturePath),
        'Oversized signing key refused');
    $weak=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>1024]);
    if($weak!==false){
        openssl_pkey_export($weak,$weakText);
        file_put_contents($badKey,$weakText);chmod($badKey,0600);
        $check($run([$signer,$zipPath,$badKey,$manifestPath,$signaturePath])!==0
            && !file_exists($manifestPath) && !file_exists($signaturePath),
            'Weak RSA signing key refused');
        if(openssl_sign($json,$weakSignature,$weak,OPENSSL_ALGO_SHA256)){
            $weakPublic=openssl_pkey_get_details($weak)['key'];
            $reject(static fn()=>SourceArchive::verify($zipPath,$json,base64_encode($weakSignature),$weakPublic),
                'Verifier refuses valid signature from undersized RSA key');
        }
    }
    $check($run([$root . '/scripts/sign-source-release.php',
        $zipPath, $privatePath, $manifestPath, $signaturePath]) === 0,
        'Offline signer generates new detached manifest and signature');
    $check($run([$root . '/scripts/verify-source-release.php',
        $zipPath, $manifestPath, $signaturePath, $publicPath]) === 0,
        'Offline CLI verifier accepts authentic source archive');
    $check($run([$root . '/scripts/sign-source-release.php',
        $zipPath, $privatePath, $manifestPath, $signaturePath]) !== 0,
        'Signer refuses overwriting an existing detached signature');
    file_put_contents($publicPath, openssl_pkey_get_details(
        openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048])
    )['key']);
    $check($run([$root . '/scripts/verify-source-release.php',
        $zipPath, $manifestPath, $signaturePath, $publicPath]) !== 0,
        'Untrusted public key cannot verify source archive');
    // Verify the real distribution builder produces a signable, complete
    // one-ZIP Lite/Pro artifact, not merely our small synthetic fixture.
    $fullZip = $dir . '/complete-source.zip';
    $buildCmd = escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg($root . '/scripts/build-release.php') . ' '
        . escapeshellarg($fullZip) . ' 2>&1';
    exec($buildCmd, $buildLines, $buildCode);
    $check($buildCode === 0 && is_file($fullZip), 'Complete source ZIP builds successfully');
    $fullInventory = SourceArchive::inventory($fullZip);
    $check(count($fullInventory['files']) > 150
        && $fullInventory['version'] === trim((string) file_get_contents($root . '/VERSION'))
        && is_string($fullInventory['source_commit'])
        && preg_match('/^[a-f0-9]{40}$/D', $fullInventory['source_commit']) === 1,
        'Real source ZIP has project version, exact commit and complete file inventory');
    $fullManifest = SourceArchive::manifestJson($fullZip);
    $check(SourceArchive::verify($fullZip, $fullManifest, $sign($fullManifest), $public)
        === $fullInventory['version'],
        'Detached signature authenticates all files from the actual distribution builder');
    $check(SourceArchive::MAX_UNPACKED_BYTES >= SourceArchive::MAX_ENTRY_BYTES,
        'Bounded streaming ZIP inventory limits remain defined');
    echo "Passed {$checks} signed source archive verification checks.\n";
} finally {
    foreach (glob($dir . '/*') ?: [] as $path) {
        if (is_file($path)) unlink($path);
    }
    rmdir($dir);
}
