#!/usr/bin/env bash
set -euo pipefail

# Only this root-installed list can be restarted by the WordPress notification.
units=(
    cm-fido-aprs-is.service cm-fido-axip.service cm-fido-binkp.service
    cm-fido-js8.service cm-fido-kiss.service cm-fido-mail.service
    cm-fido-nntp.service cm-fido-telnet.service cm-fido-vara.service
)
running=()
for unit in "${units[@]}"; do
    if systemctl is-active --quiet "$unit"; then
        running+=("$unit")
    fi
done
if ((${#running[@]})); then
    printf 'Plugin replacement: restarting %s\n' "${running[*]}"
    systemctl try-restart "${running[@]}"
else
    echo 'Plugin replacement: no running PHP workers.'
fi
