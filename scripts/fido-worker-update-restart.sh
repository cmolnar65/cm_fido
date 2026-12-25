#!/usr/bin/env bash
set -euo pipefail

# Serialize update and manual batches so their systemd jobs cannot overlap.
exec 9>/var/lib/cm-fido-worker-update/.restart-lock
flock -x 9

# Only this root-installed list can be restarted by the WordPress notification.
units=(
    cm-fido-aprs-is.service cm-fido-axip.service cm-fido-binkp.service cm-fido-convers.service
    cm-fido-js8.service cm-fido-kiss.service cm-fido-mail.service
    cm-fido-nntp.service cm-fido-telnet.service cm-fido-vara.service
)
if [[ "${1:-}" == manual ]]; then
    directory=/var/lib/cm-fido-worker-update
    # Read one bounded request. The directory is root-owned and the web user can
    # only write the existing marker, not replace it with a symlink.
    exec 3<"$directory/manual-request"
    flock -s 3
    IFS= read -r -n 1024 request <&3 || [[ -n "$request" ]]
    flock -u 3
    [[ ${#request} -lt 1024 ]] || exit 2
    read -r -a fields <<< "$request"
    id=${fields[0]:-}
    [[ "$id" =~ ^[0-9a-f]{32}$ && ${#fields[@]} -gt 1 ]] || exit 2
    if [[ -f "$directory/manual-result" ]]; then
        read -r previous _ < "$directory/manual-result"
        [[ "$previous" != "$id" ]] || exit 0
    fi
    selected=()
    for unit in "${fields[@]:1}"; do
        allowed=0
        for candidate in "${units[@]}"; do
            if [[ "$unit" == "$candidate" ]]; then
                allowed=1
                break
            fi
        done
        ((allowed)) || exit 2
        [[ ! " ${selected[*]} " =~ " $unit " ]] || exit 2
        selected+=("$unit")
    done
    printf 'Packet Report restart %s: %s\n' "$id" "${selected[*]}"
    outcome=success
    systemctl try-restart "${selected[@]}" || outcome=failed
    result=$(mktemp "$directory/.manual-result.XXXXXX")
    printf '%s %s %s\n' "$id" "$(date +%s)" "$outcome" > "$result"
    chmod 0644 "$result"
    mv -f -- "$result" "$directory/manual-result"
    [[ "$outcome" == success ]]
    exit
fi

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
