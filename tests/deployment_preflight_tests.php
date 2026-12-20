<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Autoload.php';

use AdultCore\Capability\DeploymentPreflight;
use AdultCore\Capability\HostInspector;
use AdultCore\Installer\InstallationState;
use AdultCore\Licensing\CajunWebClient;

$checks = 0;
function ensure(bool $pass, string $message): void {
    global $checks;
    if (!$pass) throw new RuntimeException($message);
    $checks++;
}
function row(array $report, string $id): array {
    foreach ($report['checks'] as $r) if ($r['id'] === $id) return $r;
    throw new RuntimeException('Missing report field ' . $id);
}
function removeTree(string $root): void {
    if (!is_dir($root)) return;
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir($root);
}
$source = dirname(__DIR__);
$base = sys_get_temp_dir() . '/adult-deployment-' . bin2hex(random_bytes(6));
mkdir($base, 0700);
try {
    foreach (['public','public/assets','install','config','config/editions','storage'] as $dir) mkdir($base . '/' . $dir, 0700, true);
    foreach (['lite','pro'] as $name) copy($source . '/config/editions/' . $name . '.json', $base . '/config/editions/' . $name . '.json');
    foreach (['index.php','router.php','.htaccess'] as $name) copy($source . '/public/' . $name, $base . '/public/' . $name);
    $tool = new DeploymentPreflight($base);
    $fresh = $tool->inspect($base . '/public', 'lite', 'preinstall');
    ensure($fresh['schema'] === 'adult-core-deployment-preflight-v1', 'Versioned machine report');
    ensure($fresh['expected_edition'] === 'lite', 'Edition label');
    ensure(row($fresh,'installation_gate')['pass'], 'Fresh installation status');
    ensure(row($fresh,'fresh_private_state')['pass'], 'No secrets on fresh setup');
    ensure(row($fresh,'no_public_symlinks_or_executables')['pass'], 'No public executables beyond router');
    ensure(row($fresh,'host_secure_public_document_root')['pass'], 'Exact document root accepted');
    ensure(in_array('public_docroot', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
        'Browser installer host inspector accepts safe bundled public layout');
    ensure(count($fresh['external_verification_required']) >= 5, 'Manual checks persist even on local pass');
    ensure(!isset($fresh['license_key']), 'No key in report');
    ensure(row($tool->inspect($base.'/public','pro','preinstall'),'pro_private_storage_permissions')['pass'],
        'Pro preflight accepts owner-only private storage');
    chmod($base.'/storage',0755);
    clearstatcache(true,$base.'/storage');
    try {
        $proStorage=$tool->inspect($base.'/public','pro','preinstall');
        ensure(!row($proStorage,'pro_private_storage_permissions')['pass']&&$proStorage['result']==='blocked',
            'Pro preflight refuses readable storage before media binding');
        $liteStorage=$tool->inspect($base.'/public','lite','preinstall');
        ensure(row($liteStorage,'host_application_storage_writable')['pass']
            &&!in_array('pro_private_storage_permissions',array_column($liteStorage['checks'],'id'),true),
            'Pro-specific storage check does not change Lite preflight');
    } finally {
        chmod($base.'/storage',0700);
        clearstatcache(true,$base.'/storage');
    }


    foreach (['storage' => 'host_application_storage_writable',
              'config' => 'host_private_configuration_directory_writable'] as $directory => $checkId) {
        $path = $base . '/' . $directory;
        $mode = fileperms($path) & 0777;
        if (!chmod($path, 0777)) {
            throw new RuntimeException('Cannot prepare world-writable private directory fixture.');
        }
        clearstatcache(true, $path);
        try {
            $exposed = $tool->inspect($base . '/public', 'lite', 'preinstall');
            ensure(!row($exposed, $checkId)['pass'],
                'Preinstall refuses world-writable private ' . $directory);
            ensure($exposed['result'] === 'blocked',
                'Unsafe private ' . $directory . ' mode prevents preinstall acceptance');
        } finally {
            if (!chmod($path, $mode)) {
                throw new RuntimeException('Cannot restore private directory mode.');
            }
            clearstatcache(true, $path);
        }
    }

    $wrong = $tool->inspect($base, 'lite', 'preinstall');
    ensure(!row($wrong,'host_secure_public_document_root')['pass'], 'Repository-root docroot is rejected');
    ensure($wrong['result'] === 'blocked', 'Wrong docroot blocks preflight');
    file_put_contents($base . '/public/assets/execute.phtml', '<?php echo 1;');
    $executable = $tool->inspect($base . '/public', 'lite', 'preinstall');
    ensure(!row($executable,'no_public_symlinks_or_executables')['pass'], 'Executable assets rejected');
    ensure(!in_array('public_docroot', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
        'Installer refuses unexpected public executable even with correct document root');
    ensure(str_contains(row($executable,'no_public_symlinks_or_executables')['detail'],'execute.phtml'), 'Unsafe path diagnosed');
    unlink($base . '/public/assets/execute.phtml');
    file_put_contents($base . '/public/assets/.htaccess', 'Require all granted');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'preinstall'),'no_public_symlinks_or_executables')['pass'], 'Nested rewrite overrides rejected');
    unlink($base . '/public/assets/.htaccess');
    file_put_contents($base . '/public/assets/composer.json', '{}');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'preinstall'),'no_public_symlinks_or_executables')['pass'], 'Copied application metadata rejected');
    unlink($base . '/public/assets/composer.json');

    // Ordinary filenames inside a hidden VCS directory are sensitive even
    // though they have no banned extension or leading dot themselves.
    mkdir($base . '/public/assets/.git', 0700);
    file_put_contents($base . '/public/assets/.git/config', "[core]\n");
    $hidden = $tool->inspect($base . '/public', 'lite', 'preinstall');
    ensure(!row($hidden, 'no_public_symlinks_or_executables')['pass'],
        'Nested hidden source metadata directory refused');
    ensure(str_contains(row($hidden, 'no_public_symlinks_or_executables')['detail'], 'assets/.git'),
        'Hidden metadata directory reported without reading contents');
    ensure(!in_array('public_docroot', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
        'Installer refuses hidden source metadata');
    unlink($base . '/public/assets/.git/config');
    rmdir($base . '/public/assets/.git');

    file_put_contents($base . '/public/assets/execute.php83', '<?php echo 1;');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'preinstall'),
        'no_public_symlinks_or_executables')['pass'],
        'Versioned PHP handler suffix refused by layout scanner');
    unlink($base . '/public/assets/execute.php83');

    // Common control-panel TLS certificate challenges remain compatible.
    mkdir($base . '/public/.well-known', 0700);
    mkdir($base . '/public/.well-known/acme-challenge', 0700);
    file_put_contents($base . '/public/.well-known/acme-challenge/challenge-token', 'fixture');
    ensure(row($tool->inspect($base . '/public', 'lite', 'preinstall'),
        'no_public_symlinks_or_executables')['pass'],
        'Normal public certificate challenge files remain allowed');
    unlink($base . '/public/.well-known/acme-challenge/challenge-token');
    rmdir($base . '/public/.well-known/acme-challenge');
    rmdir($base . '/public/.well-known');

    // Empty public storage targets previously passed writable-directory
    // checks and could receive installer secrets after setup began.
    $storageOriginal = $base . '/storage-original';
    $storageExposed = $base . '/public/assets/exposed-storage';
    mkdir($storageExposed, 0700);
    if (!rename($base . '/storage', $storageOriginal)) {
        throw new RuntimeException('Cannot prepare redirected storage fixture.');
    }
    try {
        if (!symlink($storageExposed, $base . '/storage')) {
            throw new RuntimeException('Cannot create redirected storage fixture.');
        }
        $storageReport = $tool->inspect($base . '/public', 'lite', 'preinstall');
        ensure(!row($storageReport, 'host_application_storage_writable')['pass'],
            'Preflight refuses storage redirected into publicly served assets');
        ensure(!in_array('storage_writable', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
            'Browser installer refuses symlinked storage before writing secrets');
    } finally {
        if (is_link($base . '/storage')) unlink($base . '/storage');
        if (!rename($storageOriginal, $base . '/storage')) {
            throw new RuntimeException('Cannot restore storage fixture.');
        }
        rmdir($storageExposed);
    }

    // Even a symlink to a currently private location is an unsafe mutable
    // destination for a database-password or application-key write.
    $configOriginal = $base . '/config-original';
    if (!rename($base . '/config', $configOriginal)) {
        throw new RuntimeException('Cannot prepare redirected config fixture.');
    }
    try {
        if (!symlink($configOriginal, $base . '/config')) {
            throw new RuntimeException('Cannot create redirected config fixture.');
        }
        $configReport = $tool->inspect($base . '/public', 'lite', 'preinstall');
        ensure(!row($configReport, 'host_private_configuration_directory_writable')['pass'],
            'Preflight refuses symlinked private configuration');
        ensure(!in_array('config_writable', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
            'Browser installer refuses symlinked config before writing DB credentials');
    } finally {
        if (is_link($base . '/config')) unlink($base . '/config');
        if (!rename($configOriginal, $base . '/config')) {
            throw new RuntimeException('Cannot restore config fixture.');
        }
    }

    symlink($base . '/config', $base . '/public/config');
    $linked = $tool->inspect($base . '/public', 'lite', 'preinstall');
    ensure(!row($linked,'no_public_symlinks_or_executables')['pass'], 'Symlinked public tree rejected');
    ensure(!row($linked,'private_config')['pass'], 'Private configuration exposure rejected');
    unlink($base . '/public/config');
    mkdir($base . '/public/storage');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'preinstall'),'private_storage')['pass'], 'Plain copied private directory rejected');
    ensure(!in_array('public_docroot', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
        'Installer refuses even an empty private storage directory inside public');
    rmdir($base . '/public/storage');

    file_put_contents($base . '/public/.htaccess', 'Options Indexes');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'preinstall'),'apache_routing_file')['pass'], 'Broken Apache routing rejected');
    ensure(!in_array('public_docroot', (new HostInspector($base))->inspect($base . '/public')['capabilities'], true),
        'Installer refuses broken bundled Apache safety rules');
    copy($source . '/public/.htaccess', $base . '/public/.htaccess');
    $apache=(string)file_get_contents($base . '/public/.htaccess');
    ensure(str_contains($apache,'[F,L,NC]') && str_contains($apache,'<FilesMatch'),
        'Apache distribution refuses unexpected executable scripts directly');
    file_put_contents($base . '/public/.htaccess',str_replace('[F,L,NC]','[L]',$apache));
    ensure(!row($tool->inspect($base . '/public','lite','preinstall'),'apache_routing_file')['pass'],
        'Deployment preflight refuses Apache policy without direct-script denial');
    ensure(!in_array('public_docroot',(new HostInspector($base))->inspect($base . '/public')['capabilities'],true),
        'Browser installer refuses Apache policy missing executable-denial guard');
    file_put_contents($base . '/public/.htaccess',$apache);
    $hiddenRule = 'RewriteRule (^|/)\\.(?!well-known/) - [F,L,NC]';
    ensure(str_contains($apache, $hiddenRule),
        'Shipped Apache policy denies hidden directories except certificate validation');
    file_put_contents($base . '/public/.htaccess', str_replace($hiddenRule, '# removed hidden guard', $apache));
    ensure(!row($tool->inspect($base . '/public','lite','preinstall'),
        'apache_routing_file')['pass'],
        'Deployment preflight refuses missing hidden path denial');
    ensure(!in_array('public_docroot',(new HostInspector($base))->inspect($base . '/public')['capabilities'],true),
        'Installer refuses Apache policy missing hidden path denial');
    file_put_contents($base . '/public/.htaccess',str_replace('php[0-9]*','php[0-9]?', $apache));
    ensure(!row($tool->inspect($base . '/public', 'lite', 'preinstall'),
        'apache_routing_file')['pass'],
        'Deployment preflight requires multi-digit versioned PHP handler denial');
    file_put_contents($base . '/public/.htaccess', $apache);
    file_put_contents($base . '/config/license.php', '<?php return '. var_export([
        'license_key' => 'FAKE-TEST-KEY-0001', 'domain' => 'staging.example.test',
        'sku' => CajunWebClient::SKU_LITE_YEAR,
    ], true) . ';');
    $existing = $tool->inspect($base . '/public', 'lite', 'preinstall');
    ensure(!row($existing,'fresh_private_state')['pass'], 'Preinstall refuses existing license state');
    ensure(!row($existing,'installation_gate')['pass']
        && str_contains(row($existing,'installation_gate')['detail'],'check skipped'),
        'Preinstall skips signed state inspection when private configuration already exists');

    $key = bin2hex(random_bytes(32));
    file_put_contents($base . '/config/app-key.php', '<?php return ' . var_export($key, true) . ';');
    file_put_contents($base . '/config/database.php', '<?php return '.var_export([
        'driver'=>'mysql','database'=>'fake_test_db','username'=>'fake_user',
    ], true).';');
    file_put_contents($base . '/storage/install-state.json', InstallationState::encode('lite', $key));
    file_put_contents($base . '/storage/license-cache.json', '{}');
    $privateFiles=[
        'config/database.php','config/app-key.php','config/license.php',
        'storage/license-cache.json','storage/install-state.json',
    ];
    foreach ($privateFiles as $relative) chmod($base.'/'.$relative,0600);
    rmdir($base . '/install');
    $installed = $tool->inspect($base . '/public', 'lite', 'installed');
    ensure(row($installed,'installation_gate')['pass'], 'Signed, cleaned-up installation recognized');
    ensure(row($installed,'signed_edition_matches')['pass'], 'Locally sealed annual Lite SKU recognized');
    ensure(row($installed,'private_installation_file_permissions')['pass'],
        'Installed fixture has all private generated files owner-only');
    foreach ($privateFiles as $relative) {
        $path=$base.'/'.$relative;
        chmod($path,0644);
        clearstatcache(true,$path);
        $exposed=$tool->inspect($base.'/public','lite','installed');
        ensure(!row($exposed,'private_installation_file_permissions')['pass']
            && $exposed['result']==='blocked',
            'Installed preflight rejects exposed private file '.$relative);
        ensure(!row($exposed,'installation_gate')['pass']
            && str_contains(row($exposed,'installation_gate')['detail'],'check skipped')
            && !row($exposed,'signed_edition_matches')['pass'],
            'Unsafe custody prevents signed installation and license checks for '.$relative);
        ensure(!str_contains(json_encode($exposed,JSON_THROW_ON_ERROR),'FAKE-TEST-KEY'),
            'Private file permission failure does not expose license content');
        chmod($path,0600);
        clearstatcache(true,$path);
    }
    $cachePath=$base.'/storage/license-cache.json';
    $cacheSaved=$base.'/storage/.license-cache-preserved.json';
    rename($cachePath,$cacheSaved);
    try {
        if (!symlink($cacheSaved,$cachePath)) throw new RuntimeException('Cannot prepare linked cache fixture.');
        ensure(!row($tool->inspect($base.'/public','lite','installed'),
            'private_installation_file_permissions')['pass'],
            'Installed preflight refuses symlinked private license cache');
    } finally {
        if (is_link($cachePath)) unlink($cachePath);
        rename($cacheSaved,$cachePath);
    }
    $cacheAlias=$base.'/storage/.license-cache-alias';
    if (!link($cachePath,$cacheAlias)) throw new RuntimeException('Cannot prepare private cache custody fixture.');
    try {
        $linked=$tool->inspect($base.'/public','lite','installed');
        ensure(!row($linked,'private_installation_file_permissions')['pass']
            && !row($linked,'installation_gate')['pass']
            && !row($linked,'signed_edition_matches')['pass'],
            'Installed preflight refuses multiply linked state before signed checks');
    } finally {
        unlink($cacheAlias);
    }
    ensure(row($tool->inspect($base.'/public','lite','installed'),
        'private_installation_file_permissions')['pass'],
        'Restoring private file permissions regains local preflight check');
    ensure(!str_contains(json_encode($installed, JSON_THROW_ON_ERROR),'FAKE-TEST-KEY'), 'License key never emitted in report');
    $mismatch = $tool->inspect($base . '/public', 'pro', 'installed');
    ensure(!row($mismatch,'signed_edition_matches')['pass'], 'Pro expected refuses signed Lite');
    ensure(!row($mismatch,'edition_capabilities')['pass'] || row($mismatch,'signed_edition_matches')['pass'] === false,
        'Pro capability and edition mismatch cannot be masked');
    file_put_contents($base . '/storage/install-state.json', '{"edition":"pro"}');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'installed'),'installation_gate')['pass'], 'Tampered install marker blocked');
    ensure(!row($tool->inspect($base . '/public', 'lite', 'installed'),'signed_edition_matches')['pass'], 'Tampered edition cannot pass');
    foreach ([['lite','unknown'],['enterprise','preinstall'],['lite','installed']] as [$edition,$phase]) {
        if ($edition === 'lite' && $phase === 'installed') continue;
        try { $tool->inspect($base . '/public', $edition, $phase); throw new RuntimeException('Invalid input was accepted'); }
        catch (RuntimeException $error) { ensure($error->getMessage() !== 'Invalid input was accepted','Input guard'); }
    }
    try { $tool->inspect('public','lite','preinstall'); throw new RuntimeException('Relative docroot accepted'); }
    catch (RuntimeException $e) { ensure($e->getMessage() !== 'Relative docroot accepted','Absolute path required'); }
    echo "Passed $checks deployment preflight checks.\n";
} finally { removeTree($base); }
