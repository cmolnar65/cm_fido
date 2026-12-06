#!/bin/sh
set -eu

if [ "$(id -u)" != 0 ] || [ "$#" -gt 1 ]; then
    echo "Usage: sudo sh worker/setup-cm-fido-ssh.sh [authorized-keys-file]" >&2
    exit 1
fi

worker_dir=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)
case "$worker_dir" in
    *[!A-Za-z0-9_/.-]*) echo "The installed plugin path must use only letters, digits, underscores, dots, slashes, and hyphens." >&2; exit 1 ;;
esac
if ! systemctl cat cm-fido-telnet.service >/dev/null 2>&1; then
    echo "Install and configure cm-fido-telnet.service first." >&2
    exit 1
fi
for command in /usr/bin/php /usr/sbin/sshd /usr/bin/ssh-keygen; do
    if [ ! -x "$command" ]; then
        echo "Required executable is missing: $command" >&2
        exit 1
    fi
done

worker_user=$(systemctl show -p User --value cm-fido-telnet.service)
if [ -z "$worker_user" ] || [ "$(id -u "$worker_user")" = 0 ]; then
    echo "Set cm-fido-telnet.service to run as an unprivileged user." >&2
    exit 1
fi
ssh_port=$(runuser -u "$worker_user" -- /usr/bin/php "$worker_dir/cm-fido-telnet-worker.php" \
    --ssh-port --wp-path="${WP_ROOT:-"$worker_dir/../../../.."}" --server-name="${WP_SERVER_NAME:-localhost}")
case "$ssh_port" in
    ''|*[!0-9]*) echo "Could not read the Port 2 SSHPRT setting." >&2; exit 1 ;;
esac

config_dir=/etc/cm-fido-ssh
account=cm-fido-terminal
if [ "$#" = 1 ]; then
    /usr/bin/ssh-keygen -l -f "$1" >/dev/null
elif [ ! -s "$config_dir/authorized_keys" ]; then
    echo "Supply an SSH public key file for the first installation." >&2
    exit 1
fi

if [ -e /nonexistent ] || [ -L /nonexistent ]; then
    echo "The terminal account requires /nonexistent to be absent." >&2
    exit 1
fi
if ! getent group "$account" >/dev/null; then
    groupadd --system "$account"
fi
if ! id "$account" >/dev/null 2>&1; then
    useradd --system --gid "$account" --home-dir /nonexistent --no-create-home --shell /bin/sh "$account"
elif [ "$(id -gn "$account")" != "$account" ] || [ "$(id -u "$account")" = 0 ] ||
    [ "$(getent passwd "$account" | cut -d: -f6)" != /nonexistent ] || [ -e /nonexistent ]; then
    echo "The existing $account account must use its dedicated primary group and have no home directory." >&2
    exit 1
fi

install -d -m 0755 "$config_dir"
if [ "$#" = 1 ]; then
    install -o root -g root -m 0644 -- "$1" "$config_dir/authorized_keys"
fi
if [ ! -s "$config_dir/host_ed25519" ]; then
    /usr/bin/ssh-keygen -q -t ed25519 -N '' -f "$config_dir/host_ed25519"
fi
install -d -m 0755 /run/sshd
temporary=$(mktemp "$config_dir/sshd_config.XXXXXX")
trap 'rm -f "$temporary"' EXIT HUP INT TERM
cat > "$temporary" <<EOF
Port $ssh_port
HostKey $config_dir/host_ed25519
AuthorizedKeysFile $config_dir/authorized_keys
AllowUsers $account
AuthenticationMethods publickey
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
PermitUserEnvironment CM_FIDO_PACKET_USER_ID
PermitUserRC no
UsePAM yes
DisableForwarding yes
MaxSessions 1
ForceCommand /usr/bin/php $worker_dir/cm-fido-ssh-terminal.php
EOF
/usr/sbin/sshd -t -f "$temporary"
install -o root -g root -m 0644 "$temporary" "$config_dir/sshd_config"

drop_in=/etc/systemd/system/cm-fido-telnet.service.d
install -d -m 0755 "$drop_in"
cat > "$drop_in/ssh-bridge.conf" <<'EOF'
[Service]
RuntimeDirectory=cm-fido-terminal
RuntimeDirectoryMode=0755
SupplementaryGroups=cm-fido-terminal
Environment=CM_FIDO_SSH_SOCKET=/run/cm-fido-terminal/terminal.sock
EOF
install -o root -g root -m 0644 "$worker_dir/cm-fido-ssh.service" /etc/systemd/system/cm-fido-ssh.service
systemctl daemon-reload
systemctl restart cm-fido-telnet.service
systemctl enable cm-fido-ssh.service
systemctl restart cm-fido-ssh.service
echo "Packet SSH configured on port $ssh_port for $account."
