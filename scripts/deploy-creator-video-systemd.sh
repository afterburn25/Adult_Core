#!/usr/bin/env bash
set -Eeuo pipefail
IFS=$'\n\t'
PATH=/usr/sbin:/usr/bin:/sbin:/bin
export PATH
umask 077

SERVICE_NAME=adult-core-creator-video.service
TIMER_NAME=adult-core-creator-video.timer
UNIT_DIR=/etc/systemd/system
ROLLBACK_PARENT=/var/lib/adult-core
ROLLBACK_DIR=$ROLLBACK_PARENT/creator-video-systemd-rollback-v1
MODE=
APP_ROOT=
SERVICE_USER=
SERVICE_GROUP=

usage() {
    printf '%s\n' 'Usage: sudo bash scripts/deploy-creator-video-systemd.sh --mode=plan|install|update|rollback-update|finalize-update|verify --app-root=/absolute/adult-core --service-user=NAME --service-group=NAME' >&2
    exit 64
}

for argument in "$@"; do
    case "$argument" in
        --mode=*) [ -z "$MODE" ] || usage; MODE=${argument#--mode=} ;;
        --app-root=*) [ -z "$APP_ROOT" ] || usage; APP_ROOT=${argument#--app-root=} ;;
        --service-user=*) [ -z "$SERVICE_USER" ] || usage; SERVICE_USER=${argument#--service-user=} ;;
        --service-group=*) [ -z "$SERVICE_GROUP" ] || usage; SERVICE_GROUP=${argument#--service-group=} ;;
        *) usage ;;
    esac
done

[ "$MODE" = plan ] || [ "$MODE" = install ] || [ "$MODE" = update ] || [ "$MODE" = rollback-update ] || [ "$MODE" = finalize-update ] || [ "$MODE" = verify ] || usage
[ "${EUID:-$(id -u)}" -eq 0 ] || { printf '%s\n' 'BLOCKED: run this host deployment command as root.' >&2; exit 2; }
[[ "$APP_ROOT" =~ ^/[A-Za-z0-9._/-]+$ ]] || { printf '%s\n' 'BLOCKED: app root must be an absolute Linux path without spaces or shell metacharacters.' >&2; exit 2; }
[[ "$SERVICE_USER" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || { printf '%s\n' 'BLOCKED: invalid service user.' >&2; exit 2; }
[[ "$SERVICE_GROUP" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || { printf '%s\n' 'BLOCKED: invalid service group.' >&2; exit 2; }

for command_name in realpath mktemp install sed cmp cp mv find systemctl systemd-analyze id getent runuser stat chmod grep cut cat rm rmdir sha256sum sync wc; do
    command -v "$command_name" >/dev/null 2>&1 || { printf 'BLOCKED: required host command is missing: %s\n' "$command_name" >&2; exit 2; }
done
[ -d /run/systemd/system ] || { printf '%s\n' 'BLOCKED: systemd is not the active init system.' >&2; exit 2; }
[ ! -L "$APP_ROOT" ] || { printf '%s\n' 'BLOCKED: app root must not be a symbolic link.' >&2; exit 2; }
CANONICAL_ROOT=$(realpath -e -- "$APP_ROOT") || { printf '%s\n' 'BLOCKED: app root does not exist.' >&2; exit 2; }
[ "$CANONICAL_ROOT" = "$APP_ROOT" ] && [ "$APP_ROOT" != / ] || { printf '%s\n' 'BLOCKED: supply the exact canonical non-root application path.' >&2; exit 2; }

SERVICE_TEMPLATE=$APP_ROOT/examples/pro-worker/$SERVICE_NAME
TIMER_TEMPLATE=$APP_ROOT/examples/pro-worker/$TIMER_NAME
PROCESSOR=$APP_ROOT/scripts/process-creator-video.php
LIFECYCLE=$APP_ROOT/scripts/creator-video-worker-lifecycle.php
for required_file in "$SERVICE_TEMPLATE" "$TIMER_TEMPLATE" "$PROCESSOR" "$LIFECYCLE" "$APP_ROOT/src/Support/Autoload.php"; do
    [ -f "$required_file" ] && [ ! -L "$required_file" ] || { printf 'BLOCKED: required regular application file is unsafe or absent: %s\n' "$required_file" >&2; exit 2; }
    file_mode=$(stat -c '%a' -- "$required_file")
    [ $(( 8#$file_mode & 8#022 )) -eq 0 ] || { printf 'BLOCKED: application file is group/other writable: %s\n' "$required_file" >&2; exit 2; }
done

SERVICE_UID=$(id -u "$SERVICE_USER") || { printf '%s\n' 'BLOCKED: service user does not exist.' >&2; exit 2; }
SERVICE_GID=$(getent group "$SERVICE_GROUP" | /usr/bin/cut -d: -f3) || { printf '%s\n' 'BLOCKED: service group does not exist.' >&2; exit 2; }
[ -n "$SERVICE_GID" ] || { printf '%s\n' 'BLOCKED: service group does not exist.' >&2; exit 2; }
STORAGE=$APP_ROOT/storage
[ -d "$STORAGE" ] && [ ! -L "$STORAGE" ] || { printf '%s\n' 'BLOCKED: storage must be a real directory.' >&2; exit 2; }
[ "$(stat -c '%a' -- "$STORAGE")" = 700 ] || { printf '%s\n' 'BLOCKED: Pro storage must be owner-only mode 0700.' >&2; exit 2; }
[ "$(stat -c '%u' -- "$STORAGE")" = "$SERVICE_UID" ] && [ "$(stat -c '%g' -- "$STORAGE")" = "$SERVICE_GID" ] || {
    printf '%s\n' 'BLOCKED: Pro storage ownership must match the configured service user and group.' >&2; exit 2;
}
runuser -u "$SERVICE_USER" -- /usr/bin/test -r "$PROCESSOR" || { printf '%s\n' 'BLOCKED: service user cannot read the processor.' >&2; exit 2; }
runuser -u "$SERVICE_USER" -- /usr/bin/test -w "$STORAGE" || { printf '%s\n' 'BLOCKED: service user cannot write private storage.' >&2; exit 2; }
runuser -u "$SERVICE_USER" -- /usr/bin/test ! -w "$APP_ROOT/src" || { printf '%s\n' 'BLOCKED: service user must not be able to modify application source.' >&2; exit 2; }
runuser -u "$SERVICE_USER" -- /usr/bin/test ! -w "$APP_ROOT/scripts" || { printf '%s\n' 'BLOCKED: service user must not be able to modify application commands.' >&2; exit 2; }
runuser -u "$SERVICE_USER" -- /usr/bin/test ! -w "$APP_ROOT/examples/pro-worker" || { printf '%s\n' 'BLOCKED: service user must not be able to modify systemd templates.' >&2; exit 2; }
for required_file in "$SERVICE_TEMPLATE" "$TIMER_TEMPLATE" "$PROCESSOR" "$LIFECYCLE" "$APP_ROOT/src/Support/Autoload.php"; do
    runuser -u "$SERVICE_USER" -- /usr/bin/test ! -w "$required_file" || { printf 'BLOCKED: service user must not be able to modify trusted application file: %s\n' "$required_file" >&2; exit 2; }
done
for binary in /usr/bin/php /usr/bin/ffmpeg /usr/bin/ffprobe; do
    canonical_binary=$(realpath -e -- "$binary") || { printf 'BLOCKED: required fixed worker binary is unavailable: %s\n' "$binary" >&2; exit 2; }
    [ -f "$canonical_binary" ] && [ -x "$canonical_binary" ] || { printf 'BLOCKED: required fixed worker binary is unavailable: %s\n' "$binary" >&2; exit 2; }
    binary_mode=$(stat -c '%a' -- "$canonical_binary")
    [ $(( 8#$binary_mode & 8#022 )) -eq 0 ] || { printf 'BLOCKED: worker binary is group/other writable: %s\n' "$binary" >&2; exit 2; }
done

READINESS='require $argv[1]."/src/Support/Autoload.php"; $r=$argv[1]; if((new AdultCore\Installer\InstallationGate($r))->status()!==AdultCore\Installer\InstallationGate::READY)exit(2); $l=(new AdultCore\Licensing\LicenseManager($r))->config(); if(!is_array($l)||($l["edition"]??null)!=="pro")exit(3); $p=AdultCore\Database\Connection::open($r); if(!AdultCore\Creator\CreatorVideoProcessingSchema::installed($p))exit(4);'
runuser -u "$SERVICE_USER" -- /usr/bin/php -d display_errors=0 -r "$READINESS" "$APP_ROOT" >/dev/null 2>&1 || {
    printf '%s\n' 'BLOCKED: installed Pro license, database access, or creator-video processing schema is not ready.' >&2; exit 2;
}

TEMP_DIR=$(mktemp -d /tmp/adult-core-video-systemd.XXXXXXXX)
RENDERED_SERVICE=$TEMP_DIR/$SERVICE_NAME
RENDERED_TIMER=$TEMP_DIR/$TIMER_NAME
BACKUP_SERVICE=$TEMP_DIR/original-$SERVICE_NAME
BACKUP_TIMER=$TEMP_DIR/original-$TIMER_NAME
ROLLBACK_SERVICE=$ROLLBACK_DIR/$SERVICE_NAME
ROLLBACK_TIMER=$ROLLBACK_DIR/$TIMER_NAME
ROLLBACK_METADATA=$ROLLBACK_DIR/metadata
SERVICE_INSTALLED=0
TIMER_INSTALLED=0
INSTALL_SUCCEEDED=0
UPDATE_STARTED=0
UPDATE_SUCCEEDED=0
cleanup() {
    code=$?
    set +e
    retain_temp=0
    if [ "$INSTALL_SUCCEEDED" -eq 0 ] && { [ "$SERVICE_INSTALLED" -eq 1 ] || [ "$TIMER_INSTALLED" -eq 1 ]; }; then
        [ "$TIMER_INSTALLED" -eq 0 ] || systemctl disable --now "$TIMER_NAME" >/dev/null 2>&1
        [ "$TIMER_INSTALLED" -eq 0 ] || rm -f -- "$UNIT_DIR/$TIMER_NAME"
        [ "$SERVICE_INSTALLED" -eq 0 ] || rm -f -- "$UNIT_DIR/$SERVICE_NAME"
        systemctl daemon-reload >/dev/null 2>&1
    fi
    if [ "$UPDATE_STARTED" -eq 1 ] && [ "$UPDATE_SUCCEEDED" -eq 0 ]; then
        rollback_ok=1
        install -o root -g root -m 0644 "$BACKUP_SERVICE" "$UNIT_DIR/$SERVICE_NAME" || rollback_ok=0
        install -o root -g root -m 0644 "$BACKUP_TIMER" "$UNIT_DIR/$TIMER_NAME" || rollback_ok=0
        systemctl daemon-reload >/dev/null 2>&1 || rollback_ok=0
        cmp -s -- "$BACKUP_SERVICE" "$UNIT_DIR/$SERVICE_NAME" || rollback_ok=0
        cmp -s -- "$BACKUP_TIMER" "$UNIT_DIR/$TIMER_NAME" || rollback_ok=0
        if [ "$rollback_ok" -eq 0 ]; then
            retain_temp=1
            printf 'CRITICAL: unit rollback was incomplete; original root-only files are retained at %s\n' "$TEMP_DIR" >&2
        fi
        if [ -d "$ROLLBACK_DIR" ] && [ ! -L "$ROLLBACK_DIR" ]; then
            printf 'RECOVERY: the durable pre-update unit snapshot remains at %s; keep supervision stopped and use --mode=rollback-update after review.\n' "$ROLLBACK_DIR" >&2
        fi
    fi
    if [ "$retain_temp" -eq 0 ]; then
        rm -f -- "$RENDERED_SERVICE" "$RENDERED_TIMER" "$BACKUP_SERVICE" "$BACKUP_TIMER"
        rmdir -- "$TEMP_DIR" >/dev/null 2>&1
    fi
    exit "$code"
}
trap cleanup EXIT

[ -d "$UNIT_DIR" ] && [ ! -L "$UNIT_DIR" ] && [ "$(stat -c '%u:%g' -- "$UNIT_DIR")" = 0:0 ] || {
    printf '%s\n' 'BLOCKED: systemd unit directory is unsafe.' >&2; exit 2;
}
unit_dir_mode=$(stat -c '%a' -- "$UNIT_DIR")
[ $(( 8#$unit_dir_mode & 8#022 )) -eq 0 ] || { printf '%s\n' 'BLOCKED: systemd unit directory is group/other writable.' >&2; exit 2; }

sed -e "s#/srv/adult-core#$APP_ROOT#g" -e "s/^User=adult-core$/User=$SERVICE_USER/" -e "s/^Group=adult-core$/Group=$SERVICE_GROUP/" "$SERVICE_TEMPLATE" > "$RENDERED_SERVICE"
sed -e "s#/srv/adult-core#$APP_ROOT#g" "$TIMER_TEMPLATE" > "$RENDERED_TIMER"
chmod 0600 "$RENDERED_SERVICE" "$RENDERED_TIMER"
grep -Fqx '# Managed-By: Adult-Core creator-video systemd deployment v1' "$RENDERED_SERVICE"
grep -Fqx '# Managed-By: Adult-Core creator-video systemd deployment v1' "$RENDERED_TIMER"
systemd-analyze verify "$RENDERED_SERVICE" "$RENDERED_TIMER"

verify_unit_files_against() {
    expected_service=$1
    expected_timer=$2
    for unit in "$SERVICE_NAME" "$TIMER_NAME"; do
        target=$UNIT_DIR/$unit
        if [ "$unit" = "$SERVICE_NAME" ]; then
            expected=$expected_service
        else
            expected=$expected_timer
        fi
        [ -f "$target" ] && [ ! -L "$target" ] || { printf 'BLOCKED: installed unit is absent or unsafe: %s\n' "$target" >&2; return 1; }
        [ "$(stat -c '%u:%g:%a' -- "$target")" = 0:0:644 ] || { printf 'BLOCKED: installed unit ownership or mode changed: %s\n' "$target" >&2; return 1; }
        cmp -s -- "$expected" "$target" || { printf 'BLOCKED: installed unit differs from the required reviewed bytes: %s\n' "$target" >&2; return 1; }
    done
    systemd-analyze verify "$UNIT_DIR/$SERVICE_NAME" "$UNIT_DIR/$TIMER_NAME"
}

verify_unit_files() {
    verify_unit_files_against "$RENDERED_SERVICE" "$RENDERED_TIMER"
}

validate_managed_unit_pair() {
    for unit in "$SERVICE_NAME" "$TIMER_NAME"; do
        target=$UNIT_DIR/$unit
        [ -f "$target" ] && [ ! -L "$target" ] || { printf 'BLOCKED: managed operation requires a regular installed unit: %s\n' "$target" >&2; return 1; }
        [ "$(stat -c '%u:%g:%a' -- "$target")" = 0:0:644 ] || { printf 'BLOCKED: managed operation requires root-owned mode-0644 unit: %s\n' "$target" >&2; return 1; }
        grep -Fqx '# Managed-By: Adult-Core creator-video systemd deployment v1' "$target" || { printf 'BLOCKED: refusing to replace an unrecognized unit: %s\n' "$target" >&2; return 1; }
    done
}

require_disabled_drained() {
    timer_enabled=$(systemctl is-enabled "$TIMER_NAME" 2>/dev/null || true)
    timer_state=$(systemctl is-active "$TIMER_NAME" 2>/dev/null || true)
    service_state=$(systemctl is-active "$SERVICE_NAME" 2>/dev/null || true)
    [ "$timer_enabled" = disabled ] && [ "$timer_state" = inactive ] && [ "$service_state" = inactive ] || {
        printf '%s\n' 'BLOCKED: disable and stop the timer, and require the service to be inactive before changing managed units.' >&2; return 1;
    }
    drain_status=$(runuser -u "$SERVICE_USER" -- /usr/bin/php "$LIFECYCLE" --status) || {
        printf '%s\n' 'BLOCKED: application drain status is unsafe or not locally quiescent.' >&2; return 1;
    }
    printf '%s' "$drain_status" | /usr/bin/php -r '$d=json_decode(stream_get_contents(STDIN),true); if(!is_array($d)||($d["drain_requested"]??false)!==true||($d["drain_marker_valid"]??false)!==true||($d["local_worker_running"]??true)!==false||($d["local_worker_quiesced"]??false)!==true)exit(1);' || {
        printf '%s\n' 'BLOCKED: a valid requested and locally quiesced application drain is required.' >&2; return 1;
    }
}

validate_rollback_snapshot() {
    [ -d "$ROLLBACK_PARENT" ] && [ ! -L "$ROLLBACK_PARENT" ] && [ "$(stat -c '%u:%g:%a' -- "$ROLLBACK_PARENT")" = 0:0:700 ] || {
        printf 'BLOCKED: rollback parent is absent or unsafe: %s\n' "$ROLLBACK_PARENT" >&2; return 1;
    }
    [ -d "$ROLLBACK_DIR" ] && [ ! -L "$ROLLBACK_DIR" ] && [ "$(stat -c '%u:%g:%a' -- "$ROLLBACK_DIR")" = 0:0:700 ] || {
        printf 'BLOCKED: durable unit rollback snapshot is absent or unsafe: %s\n' "$ROLLBACK_DIR" >&2; return 1;
    }
    [ "$(find "$ROLLBACK_DIR" -mindepth 1 -maxdepth 1 -printf '.' | wc -c)" -eq 3 ] || {
        printf '%s\n' 'BLOCKED: durable unit rollback snapshot has an unexpected inventory.' >&2; return 1;
    }
    for snapshot_file in "$ROLLBACK_SERVICE" "$ROLLBACK_TIMER" "$ROLLBACK_METADATA"; do
        [ -f "$snapshot_file" ] && [ ! -L "$snapshot_file" ] && [ "$(stat -c '%u:%g:%a' -- "$snapshot_file")" = 0:0:600 ] || {
            printf 'BLOCKED: durable rollback file is absent or unsafe: %s\n' "$snapshot_file" >&2; return 1;
        }
    done
    [ "$(wc -l < "$ROLLBACK_METADATA")" -eq 7 ] || { printf '%s\n' 'BLOCKED: durable rollback metadata length is invalid.' >&2; return 1; }
    grep -Fqx 'schema=adult-core-creator-video-systemd-rollback-v1' "$ROLLBACK_METADATA"
    grep -Fqx "app_root=$APP_ROOT" "$ROLLBACK_METADATA"
    grep -Fqx "service_user=$SERVICE_USER" "$ROLLBACK_METADATA"
    grep -Fqx "service_group=$SERVICE_GROUP" "$ROLLBACK_METADATA"
    grep -Fqx 'created_from_current_units=true' "$ROLLBACK_METADATA"
    snapshot_service_hash=$(sha256sum "$ROLLBACK_SERVICE"); snapshot_service_hash=${snapshot_service_hash%% *}
    snapshot_timer_hash=$(sha256sum "$ROLLBACK_TIMER"); snapshot_timer_hash=${snapshot_timer_hash%% *}
    grep -Fqx "service_sha256=$snapshot_service_hash" "$ROLLBACK_METADATA"
    grep -Fqx "timer_sha256=$snapshot_timer_hash" "$ROLLBACK_METADATA"
    grep -Fqx '# Managed-By: Adult-Core creator-video systemd deployment v1' "$ROLLBACK_SERVICE"
    grep -Fqx '# Managed-By: Adult-Core creator-video systemd deployment v1' "$ROLLBACK_TIMER"
    systemd-analyze verify "$ROLLBACK_SERVICE" "$ROLLBACK_TIMER"
}

create_rollback_snapshot() {
    [ ! -e "$ROLLBACK_DIR" ] && [ ! -L "$ROLLBACK_DIR" ] || {
        printf 'BLOCKED: unresolved durable unit rollback state already exists: %s\n' "$ROLLBACK_DIR" >&2; return 1;
    }
    [ -d /var/lib ] && [ ! -L /var/lib ] && [ "$(stat -c '%u:%g' -- /var/lib)" = 0:0 ] || {
        printf '%s\n' 'BLOCKED: /var/lib is unsafe for durable unit rollback custody.' >&2; return 1;
    }
    var_lib_mode=$(stat -c '%a' -- /var/lib)
    [ $(( 8#$var_lib_mode & 8#022 )) -eq 0 ] || {
        printf '%s\n' 'BLOCKED: /var/lib must not be group/other writable.' >&2; return 1;
    }
    if [ -e "$ROLLBACK_PARENT" ] || [ -L "$ROLLBACK_PARENT" ]; then
        [ -d "$ROLLBACK_PARENT" ] && [ ! -L "$ROLLBACK_PARENT" ] && [ "$(stat -c '%u:%g:%a' -- "$ROLLBACK_PARENT")" = 0:0:700 ] || {
            printf 'BLOCKED: rollback parent is unsafe: %s\n' "$ROLLBACK_PARENT" >&2; return 1;
        }
    else
        install -d -o root -g root -m 0700 "$ROLLBACK_PARENT"
    fi
    install -d -o root -g root -m 0700 "$ROLLBACK_DIR"
    install -o root -g root -m 0600 "$UNIT_DIR/$SERVICE_NAME" "$ROLLBACK_SERVICE"
    install -o root -g root -m 0600 "$UNIT_DIR/$TIMER_NAME" "$ROLLBACK_TIMER"
    snapshot_service_hash=$(sha256sum "$ROLLBACK_SERVICE"); snapshot_service_hash=${snapshot_service_hash%% *}
    snapshot_timer_hash=$(sha256sum "$ROLLBACK_TIMER"); snapshot_timer_hash=${snapshot_timer_hash%% *}
    printf '%s\n' \
        'schema=adult-core-creator-video-systemd-rollback-v1' \
        "app_root=$APP_ROOT" \
        "service_user=$SERVICE_USER" \
        "service_group=$SERVICE_GROUP" \
        "service_sha256=$snapshot_service_hash" \
        "timer_sha256=$snapshot_timer_hash" \
        'created_from_current_units=true' > "$ROLLBACK_METADATA"
    chmod 0600 "$ROLLBACK_METADATA"
    sync -f "$ROLLBACK_SERVICE"
    sync -f "$ROLLBACK_TIMER"
    sync -f "$ROLLBACK_METADATA"
    sync -f "$ROLLBACK_DIR"
    sync -f "$ROLLBACK_PARENT"
    sync -f /var/lib
    validate_rollback_snapshot
}

retire_rollback_snapshot() {
    retired_snapshot=$TEMP_DIR/retired-rollback-snapshot
    [ ! -e "$retired_snapshot" ] && [ ! -L "$retired_snapshot" ]
    if ! mv -- "$ROLLBACK_DIR" "$retired_snapshot"; then
        printf 'CRITICAL: durable rollback custody could not be retired from %s.\n' "$ROLLBACK_DIR" >&2
        return 1
    fi
    if ! sync -f "$ROLLBACK_PARENT" \
        || ! rm -f -- "$retired_snapshot/$SERVICE_NAME" "$retired_snapshot/$TIMER_NAME" "$retired_snapshot/metadata" \
        || ! rmdir -- "$retired_snapshot"; then
        printf 'CRITICAL: retired rollback material requires root review at %s.\n' "$retired_snapshot" >&2
        return 1
    fi
}

verify_installed() {
    verify_unit_files
    systemctl is-enabled --quiet "$TIMER_NAME" || { printf '%s\n' 'BLOCKED: creator-video timer is not enabled.' >&2; return 1; }
    systemctl is-active --quiet "$TIMER_NAME" || { printf '%s\n' 'BLOCKED: creator-video timer is not active.' >&2; return 1; }
    [ "$(systemctl show "$SERVICE_NAME" --property=LoadState --value)" = loaded ] || { printf '%s\n' 'BLOCKED: creator-video service is not loaded.' >&2; return 1; }
    [ "$(systemctl show "$TIMER_NAME" --property=LoadState --value)" = loaded ] || { printf '%s\n' 'BLOCKED: creator-video timer is not loaded.' >&2; return 1; }
    runuser -u "$SERVICE_USER" -- /usr/bin/php "$LIFECYCLE" --status >/dev/null || { printf '%s\n' 'BLOCKED: application worker lifecycle status is unsafe or not quiescent during a requested drain.' >&2; return 1; }
}

if [ "$MODE" = plan ]; then
    printf '%s\n' 'PLAN ONLY — no host state changed.' "--- $SERVICE_NAME ---"
    /usr/bin/cat "$RENDERED_SERVICE"
    printf '%s\n' "--- $TIMER_NAME ---"
    /usr/bin/cat "$RENDERED_TIMER"
    printf '%s\n' 'production_ready=false' 'external_acceptance_required=true'
    exit 0
fi

if [ "$MODE" = verify ]; then
    verify_installed
    if [ -e "$ROLLBACK_DIR" ] || [ -L "$ROLLBACK_DIR" ]; then
        validate_rollback_snapshot
        rollback_snapshot_pending=true
    else
        rollback_snapshot_pending=false
    fi
    printf '%s\n' 'local_systemd_configuration_verified=true' "rollback_snapshot_pending=$rollback_snapshot_pending" \
        'production_ready=false' 'external_acceptance_required=true'
    exit 0
fi

if [ "$MODE" = finalize-update ]; then
    validate_rollback_snapshot
    verify_installed
    drain_status=$(runuser -u "$SERVICE_USER" -- /usr/bin/php "$LIFECYCLE" --status) || {
        printf '%s\n' 'BLOCKED: application lifecycle status is unsafe.' >&2; exit 2;
    }
    printf '%s' "$drain_status" | /usr/bin/php -r '$d=json_decode(stream_get_contents(STDIN),true); if(!is_array($d)||($d["drain_requested"]??true)!==false||($d["drain_marker_valid"]??true)!==false)exit(1);' || {
        printf '%s\n' 'BLOCKED: resume the application and require the drain marker to be absent before finalizing the unit update.' >&2; exit 2;
    }
    retire_rollback_snapshot
    printf '%s\n' 'The active reviewed unit update is finalized and its prior-unit rollback snapshot is retired.' \
        'local_systemd_configuration_verified=true' 'production_ready=false' 'external_acceptance_required=true'
    exit 0
fi

if [ "$MODE" = rollback-update ]; then
    validate_managed_unit_pair
    require_disabled_drained
    validate_rollback_snapshot
    if cmp -s -- "$ROLLBACK_SERVICE" "$UNIT_DIR/$SERVICE_NAME" && cmp -s -- "$ROLLBACK_TIMER" "$UNIT_DIR/$TIMER_NAME"; then
        retire_rollback_snapshot
        printf '%s\n' 'The prior managed unit bytes were already installed; the verified durable rollback snapshot is retired.' \
            'worker_reactivation_required=true' 'production_ready=false' 'external_acceptance_required=true'
        exit 0
    fi
    cp --preserve=mode,ownership,timestamps -- "$UNIT_DIR/$SERVICE_NAME" "$BACKUP_SERVICE"
    cp --preserve=mode,ownership,timestamps -- "$UNIT_DIR/$TIMER_NAME" "$BACKUP_TIMER"
    UPDATE_STARTED=1
    install -o root -g root -m 0644 "$ROLLBACK_SERVICE" "$UNIT_DIR/$SERVICE_NAME"
    install -o root -g root -m 0644 "$ROLLBACK_TIMER" "$UNIT_DIR/$TIMER_NAME"
    systemctl daemon-reload
    verify_unit_files_against "$ROLLBACK_SERVICE" "$ROLLBACK_TIMER"
    [ "$(systemctl show "$SERVICE_NAME" --property=LoadState --value)" = loaded ] || { printf '%s\n' 'BLOCKED: restored creator-video service is not loaded.' >&2; exit 2; }
    [ "$(systemctl show "$TIMER_NAME" --property=LoadState --value)" = loaded ] || { printf '%s\n' 'BLOCKED: restored creator-video timer is not loaded.' >&2; exit 2; }
    [ "$(systemctl is-enabled "$TIMER_NAME" 2>/dev/null || true)" = disabled ] || { printf '%s\n' 'BLOCKED: restored creator-video timer unexpectedly became enabled.' >&2; exit 2; }
    [ "$(systemctl is-active "$TIMER_NAME" 2>/dev/null || true)" = inactive ] || { printf '%s\n' 'BLOCKED: restored creator-video timer unexpectedly became active.' >&2; exit 2; }
    [ "$(systemctl is-active "$SERVICE_NAME" 2>/dev/null || true)" = inactive ] || { printf '%s\n' 'BLOCKED: restored creator-video service unexpectedly became active.' >&2; exit 2; }
    UPDATE_SUCCEEDED=1
    retire_rollback_snapshot
    printf '%s\n' 'The exact prior managed unit bytes were restored from durable rollback custody.' \
        'The timer remains disabled and the application drain remains requested.' \
        'Enable/start and verify the restored timer while still drained; resume the application only after that succeeds.' \
        'local_systemd_rollback_verified=true' 'worker_reactivation_required=true' \
        'production_ready=false' 'external_acceptance_required=true'
    exit 0
fi

if [ "$MODE" = update ]; then
    validate_managed_unit_pair
    require_disabled_drained
    create_rollback_snapshot
    cp --preserve=mode,ownership,timestamps -- "$UNIT_DIR/$SERVICE_NAME" "$BACKUP_SERVICE"
    cp --preserve=mode,ownership,timestamps -- "$UNIT_DIR/$TIMER_NAME" "$BACKUP_TIMER"
    UPDATE_STARTED=1
    install -o root -g root -m 0644 "$RENDERED_SERVICE" "$UNIT_DIR/$SERVICE_NAME"
    install -o root -g root -m 0644 "$RENDERED_TIMER" "$UNIT_DIR/$TIMER_NAME"
    systemctl daemon-reload
    verify_unit_files
    [ "$(systemctl show "$SERVICE_NAME" --property=LoadState --value)" = loaded ] || { printf '%s\n' 'BLOCKED: updated creator-video service is not loaded.' >&2; exit 2; }
    [ "$(systemctl show "$TIMER_NAME" --property=LoadState --value)" = loaded ] || { printf '%s\n' 'BLOCKED: updated creator-video timer is not loaded.' >&2; exit 2; }
    [ "$(systemctl is-enabled "$TIMER_NAME" 2>/dev/null || true)" = disabled ] || { printf '%s\n' 'BLOCKED: updated creator-video timer unexpectedly became enabled.' >&2; exit 2; }
    [ "$(systemctl is-active "$TIMER_NAME" 2>/dev/null || true)" = inactive ] || { printf '%s\n' 'BLOCKED: updated creator-video timer unexpectedly became active.' >&2; exit 2; }
    [ "$(systemctl is-active "$SERVICE_NAME" 2>/dev/null || true)" = inactive ] || { printf '%s\n' 'BLOCKED: updated creator-video service unexpectedly became active.' >&2; exit 2; }
    UPDATE_SUCCEEDED=1
    printf '%s\n' 'Managed units updated while disabled and locally drained.' \
        "The exact prior units remain in root-only durable rollback custody at $ROLLBACK_DIR." \
        'The timer remains disabled and the application drain remains requested.' \
        'Enable/start and verify the timer while still drained; resume the application only after that succeeds.' \
        'After journal/heartbeat review, use --mode=finalize-update to retire rollback custody; use --mode=rollback-update while disabled and drained to restore it.' \
        'local_systemd_configuration_verified=true' 'worker_reactivation_required=true' \
        'production_ready=false' 'external_acceptance_required=true'
    exit 0
fi

[ ! -e "$ROLLBACK_DIR" ] && [ ! -L "$ROLLBACK_DIR" ] || {
    printf 'BLOCKED: first installation cannot continue over durable unit rollback state: %s\n' "$ROLLBACK_DIR" >&2; exit 2;
}
for target in "$UNIT_DIR/$SERVICE_NAME" "$UNIT_DIR/$TIMER_NAME"; do
    [ ! -e "$target" ] && [ ! -L "$target" ] || {
        printf 'BLOCKED: refusing to replace existing unit; drain and review it manually first: %s\n' "$target" >&2; exit 2;
    }
done
install -o root -g root -m 0644 "$RENDERED_SERVICE" "$UNIT_DIR/$SERVICE_NAME"
SERVICE_INSTALLED=1
install -o root -g root -m 0644 "$RENDERED_TIMER" "$UNIT_DIR/$TIMER_NAME"
TIMER_INSTALLED=1
systemctl daemon-reload
systemctl enable "$TIMER_NAME"
systemctl start "$TIMER_NAME"
verify_installed
INSTALL_SUCCEEDED=1
printf '%s\n' 'Creator-video timer installed, enabled and active. The first poll is delayed for two minutes.' \
    'Review Admin -> Video processing and the journal after the first invocation.' \
    'local_systemd_configuration_verified=true' 'production_ready=false' 'external_acceptance_required=true'
