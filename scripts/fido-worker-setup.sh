#!/usr/bin/env bash
set -euo pipefail

usage() {
    cat <<'EOF'
Usage: sudo bash scripts/fido-worker-setup.sh [--wp-root PATH] [--plugin-dir PATH]
                                             [--server-name HOST] [--web-group GROUP] [--aprs-is] [--isp] [--install-only] [--watcher-only]

Defaults: /var/www/cmolnar.com, its wp-content/plugins/anything-goes-bbs directory, and cmolnar.com.
The update watcher uses www-data by default. Set --web-group to the WordPress PHP writer's group.
--install-only installs units without starting them.
--watcher-only updates the restart watchers without changing or starting any radio workers.
Save APRS settings in WordPress before passing --aprs-is.
Mail listeners use /etc/cm-fido/mail.env. Pass --isp to start the ISP timer for the WordPress ISP Mail card.
EOF
}

wp_root=/var/www/cmolnar.com
plugin_dir=
server_name=cmolnar.com
web_group=www-data
aprs_is=0
isp=0
install_only=0
watcher_only=0
while (($#)); do
    case "$1" in
        --wp-root|--plugin-dir|--server-name|--web-group)
            if (($# < 2)) || [[ -z "$2" || "$2" == --* ]]; then
                usage >&2
                exit 2
            fi
            case "$1" in
                --wp-root) wp_root=$2 ;;
                --plugin-dir) plugin_dir=$2 ;;
                --server-name) server_name=$2 ;;
                --web-group) web_group=$2 ;;
            esac
            shift 2
            ;;
        --aprs-is) aprs_is=1; shift ;;
        --isp) isp=1; shift ;;
        --install-only) install_only=1; shift ;;
        --watcher-only) watcher_only=1; shift ;;
        -h|--help) usage; exit ;;
        *) usage >&2; exit 2 ;;
    esac
done

if ((EUID != 0)); then
    echo 'Run this setup script with sudo.' >&2
    exit 1
fi
wp_root=${wp_root%/}
plugin_dir=${plugin_dir:-"$wp_root/wp-content/plugins/anything-goes-bbs"}
plugin_dir=${plugin_dir%/}
if [[ ! "$wp_root" =~ ^/[A-Za-z0-9_./-]+$ || ! "$plugin_dir" =~ ^/[A-Za-z0-9_./-]+$ ||
      ! "$server_name" =~ ^[A-Za-z0-9.-]+$ || ! -f "$wp_root/wp-load.php" ]]; then
    echo 'Provide an absolute WordPress path containing wp-load.php, a plugin path, and a valid server name.' >&2
    exit 1
fi
unit_dir=/etc/systemd/system
if ((!watcher_only)); then
    services=(cm-fido-aprs-is cm-fido-mail cm-fido-isp)
    for name in "${services[@]}"; do
        if [[ ! -r "$plugin_dir/worker/$name.service" || ! -r "$plugin_dir/worker/$name-worker.php" ]]; then
            echo "Deploy a current plugin build to $plugin_dir before running setup. Missing files for $name." >&2
            exit 1
        fi
    done
    if [[ ! -r "$plugin_dir/worker/cm-fido-isp.timer" || ! -x /usr/bin/php ]]; then
        echo 'The deployed ISP timer template and /usr/bin/php are required.' >&2
        exit 1
    fi

    if ! /usr/bin/php -r 'exit(PHP_VERSION_ID >= 80000 ? 0 : 1);'; then
        echo 'Anything Goes BBS workers require PHP CLI 8.0 or newer.' >&2
        exit 1
    fi

    for unit in cm-fido-aprs-is.service cm-fido-mail.service cm-fido-isp.service cm-fido-isp.timer; do
        if [[ ! -e "$unit_dir/$unit" && ! -L "$unit_dir/$unit" ]]; then
            install -m 0644 "$plugin_dir/worker/$unit" "$unit_dir/$unit"
        elif [[ "$unit" == cm-fido-isp.service && ! -L "$unit_dir/$unit" ]] &&
            cmp -s "$unit_dir/$unit" <(sed 's|^EnvironmentFile=-/etc/cm-fido/isp-mail.env$|EnvironmentFile=/etc/cm-fido/isp-mail.env|' "$plugin_dir/worker/$unit"); then
            # Upgrade only the unchanged old template. Keep customized units and drop-ins.
            install -m 0644 "$plugin_dir/worker/$unit" "$unit_dir/$unit"
        else
            echo "Keeping $unit_dir/$unit"
        fi
    done
    for name in "${services[@]}"; do
        drop_in="$unit_dir/$name.service.d"
        install -d -m 0755 "$drop_in"
        cat > "$drop_in/10-fido-worker-paths.conf" <<EOF
[Service]
Environment=WP_ROOT=$wp_root
Environment=WP_SERVER_NAME=$server_name
ExecStart=
ExecStart=/usr/bin/php $plugin_dir/worker/$name-worker.php
EOF
        chmod 0644 "$drop_in/10-fido-worker-paths.conf"
    done
fi

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
watch_dir=/var/lib/cm-fido-worker-update
if ! getent group "$web_group" >/dev/null || [[ -L "$watch_dir" ]]; then
    echo 'Provide a valid WordPress group and a non-symlink watcher directory.' >&2
    exit 1
fi
install -d -o root -g root -m 0755 "$watch_dir" /usr/local/libexec
for marker in request manual-request; do
    request="$watch_dir/$marker"
    if [[ -L "$request" || ( -e "$request" && ! -f "$request" ) ]]; then
        echo "Invalid worker watcher marker: $request" >&2
        exit 1
    fi
    if [[ ! -e "$request" ]]; then
        install -o root -g "$web_group" -m 0660 /dev/null "$request"
    else
        chown root:"$web_group" "$request"
        chmod 0660 "$request"
    fi
done
install -o root -g root -m 0755 "$script_dir/fido-worker-update-restart.sh" /usr/local/libexec/cm-fido-worker-update-restart
for unit in cm-fido-worker-update.path cm-fido-worker-update.service cm-fido-worker-manual.path cm-fido-worker-manual.service; do
    install -o root -g root -m 0644 "$script_dir/../worker/$unit" "$unit_dir/$unit"
done
systemctl daemon-reload
if ((install_only)); then
    echo 'Units installed. Start them after configuring WordPress and the environment files.'
    exit
fi

systemctl enable --now cm-fido-worker-update.path cm-fido-worker-manual.path
if ((watcher_only)); then
    exit
fi

# Read only setting names and values needed to decide which units to start.
# systemd reads the files itself, including any credentials.
configured() {
    [[ -r "$1" ]] && grep -Eq "^[[:space:]]*($2)[[:space:]]*=[[:space:]]*($3)[[:space:]]*$" "$1"
}

has_value() {
    configured "$1" "$2" '[^[:space:]#].*' &&
        ! configured "$1" "$2" "[\"'][[:space:]]*[\"']"
}

result=0
enable_and_restart() {
    if ! systemctl enable "$1" || ! systemctl restart "$1"; then
        result=1
    fi
}
if ((aprs_is)); then
    enable_and_restart cm-fido-aprs-is.service
fi
mail_env=/etc/cm-fido/mail.env
if configured "$mail_env" 'POP3S_PORT|SMTPS_PORT' "[1-9][0-9]*|\"[1-9][0-9]*\"|'[1-9][0-9]*'" &&
    has_value "$mail_env" MAIL_TLS_CERT && has_value "$mail_env" MAIL_TLS_KEY; then
    enable_and_restart cm-fido-mail.service
else
    echo 'POP3S/SMTP setup needs a listener port and TLS paths in /etc/cm-fido/mail.env. Mail unit installed.'
fi

isp_env=/etc/cm-fido/isp-mail.env
isp_configured=0
isp_incomplete=0
for direction in POP SMTP; do
    if ! has_value "$isp_env" "ISP_${direction}_HOST"; then
        continue
    fi
    identity=RECIPIENT
    [[ "$direction" == POP ]] || identity=FROM
    if has_value "$isp_env" "ISP_${direction}_USER" && has_value "$isp_env" "ISP_${direction}_PASSWORD" &&
        has_value "$isp_env" "ISP_${direction}_${identity}"; then
        isp_configured=1
    else
        isp_incomplete=1
        echo "ISP $direction is missing required settings in $isp_env."
    fi
done
if ((isp || (isp_configured && !isp_incomplete))); then
    enable_and_restart cm-fido-isp.timer
else
    echo 'ISP units installed. Configure the ISP Mail card in WordPress and start cm-fido-isp.timer when ready.'
fi
for unit in cm-fido-axip.service cm-fido-kiss.service; do
    if systemctl is-active --quiet "$unit" || systemctl is-enabled --quiet "$unit"; then
        systemctl restart "$unit" || result=1
    fi
done
for unit in cm-fido-aprs-is.service cm-fido-mail.service cm-fido-isp.timer cm-fido-axip.service cm-fido-kiss.service; do
    state=$(systemctl show "$unit" -p ActiveState --value) || state=unknown
    printf '%s  %s\n' "$unit" "$state"
done
exit "$result"
