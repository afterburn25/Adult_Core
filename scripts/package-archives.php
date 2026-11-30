<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Installer\InstallationGate;
use AdultCore\Package\PackageStore;

if (PHP_SAPI !== 'cli') exit(64);
if (!(count($argv)===3&&$argv[2]==='list')
    && !(count($argv)===6&&$argv[2]==='purge'&&$argv[5]==='--confirm-permanent-purge')) {
    fwrite(STDERR,"Usage: php scripts/package-archives.php installed-root list | purge slot manifest-sha256 --confirm-permanent-purge\n");
    exit(64);
}
try {
    $root=realpath($argv[1]);
    if ($root===false||$root==='/'||is_link($argv[1])
        ||(new InstallationGate($root))->status()!==InstallationGate::READY) {
        throw new RuntimeException('A complete installed site is required.');
    }
    $store=new PackageStore($root);
    if ($argv[2]==='list') {
        echo json_encode($store->archivedGenerations(),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
    } else {
        $store->purgeArchivedGeneration($argv[3],$argv[4]);
        echo "Detached generation purged. No active package or license changed.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR,"Package archive operation refused: ".$e->getMessage()."\n");
    exit(1);
}
