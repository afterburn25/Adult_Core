<?php

declare(strict_types=1);

$root=dirname(__DIR__);
$script=(string)file_get_contents($root.'/scripts/deploy-creator-video-systemd.sh');
$service=(string)file_get_contents($root.'/examples/pro-worker/adult-core-creator-video.service');
$timer=(string)file_get_contents($root.'/examples/pro-worker/adult-core-creator-video.timer');
$check=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};

$check(str_starts_with($script,"#!/usr/bin/env bash\nset -Eeuo pipefail")
    &&str_contains($script,'PATH=/usr/sbin:/usr/bin:/sbin:/bin')
    &&str_contains($script,'[ "${EUID:-$(id -u)}" -eq 0 ]')
    &&str_contains($script,'CANONICAL_ROOT=$(realpath -e -- "$APP_ROOT")'),
    'Deployment command must use strict execution, a fixed tool path, root authority and a canonical application root.');
$check(str_contains($script,'Pro storage must be owner-only mode 0700')
    &&str_contains($script,"stat -c '%u:%g:%a'")
    &&str_contains($script,'/usr/bin/test ! -w "$APP_ROOT/src"')
    &&str_contains($script,'/usr/bin/test ! -w "$APP_ROOT/examples/pro-worker"')
    &&str_contains($script,'/usr/bin/test ! -w "$required_file"')
    &&str_contains($script,'/usr/bin/ffmpeg /usr/bin/ffprobe'),
    'Deployment must validate private ownership, immutable source and fixed FFmpeg binaries.');
$check(str_contains($script,'InstallationGate::READY')
    &&str_contains($script,'LicenseManager($r)')
    &&str_contains($script,'CreatorVideoProcessingSchema::installed($p)'),
    'Deployment must prove installed Pro license, database access and processing schema as the service user.');
$check(str_contains($script,'systemd-analyze verify')
    &&str_contains($script,'cmp -s -- "$expected" "$target"')
    &&str_contains($script,'systemctl is-enabled --quiet')
    &&str_contains($script,'systemctl is-active --quiet')
    &&str_contains($script,'creator-video-worker-lifecycle.php'),
    'Deployment verification must check exact units, systemd activation and the application lifecycle.');
$check(str_contains($script,'refusing to replace existing unit')
    &&str_contains($script,'systemctl disable --now')
    &&!str_contains($script,'eval ')&&!str_contains($script,'curl ')&&!str_contains($script,'wget '),
    'First install must refuse overwrite, roll back bounded targets and avoid dynamic or network execution.');
$check(str_contains($script,'--mode=plan|install|update|verify')
    &&str_contains($script,'refusing to replace an unrecognized unit')
    &&str_contains($script,'[ "$timer_enabled" = disabled ]')
    &&str_contains($script,'[ "$service_state" = inactive ]')
    &&str_contains($script,'($d["drain_marker_valid"]??false)!==true')
    &&str_contains($script,'($d["local_worker_quiesced"]??false)!==true'),
    'Managed update must require recognized units, disabled supervision and authenticated local drain quiescence.');
$check(str_contains($script,'cp --preserve=mode,ownership,timestamps')
    &&str_contains($script,'[ "$UPDATE_SUCCEEDED" -eq 0 ]')
    &&str_contains($script,'unit rollback was incomplete')
    &&str_contains($script,'original root-only files are retained')
    &&str_contains($script,"'worker_reactivation_required=true'"),
    'Managed update must retain originals for interruption rollback and leave reactivation explicit.');
$check(substr_count($service,'# Managed-By: Adult-Core creator-video systemd deployment v1')===1
    &&str_contains($service,'Restart=on-failure')&&str_contains($service,'StartLimitBurst=3')
    &&str_contains($service,'ProtectSystem=strict')&&str_contains($service,'ReadWritePaths=/srv/adult-core/storage'),
    'Managed service template must retain restart throttling and filesystem hardening.');
$check(substr_count($timer,'# Managed-By: Adult-Core creator-video systemd deployment v1')===1
    &&str_contains($timer,'OnActiveSec=2min')&&!str_contains($timer,'OnBootSec=')
    &&str_contains($timer,'OnUnitInactiveSec=30s')&&str_contains($timer,'Persistent=no'),
    'Managed timer must delay first activation and retain nonpersistent bounded polling.');
$check(str_contains($script,"'production_ready=false'")
    &&str_contains($script,"'external_acceptance_required=true'")
    &&!str_contains($script,'production_ready=true'),
    'Local systemd verification must never claim production or external acceptance.');

echo "Passed creator-video systemd deployment safety, verification and non-certification checks.\n";
