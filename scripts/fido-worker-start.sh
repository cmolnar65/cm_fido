#!/usr/bin/env bash
set -euo pipefail

systemctl=(systemctl)
if ((EUID != 0)); then
    systemctl=(sudo systemctl)
fi

unit_files=$("${systemctl[@]}" list-unit-files --no-legend --no-pager \
    'cm-fido-*.service' 'cm-fido-*.timer')
mapfile -t services < <(awk '$1 ~ /\.service$/ {print $1}' <<< "$unit_files")
mapfile -t timers < <(awk '$1 ~ /\.timer$/ {print $1}' <<< "$unit_files")

if ((${#services[@]} + ${#timers[@]} == 0)); then
    echo 'No installed CM-Fido worker services or timers found.' >&2
    exit 1
fi

isp_scheduled=false
for unit in "${timers[@]}"; do
    if [[ "$unit" == cm-fido-isp.timer ]]; then
        isp_scheduled=true
    fi
done

result=0
for unit in "${services[@]}" "${timers[@]}"; do
    if [[ "$unit" == cm-fido-isp.service && "$isp_scheduled" == true ]]; then
        printf '%-36s %s\n' "$unit" 'scheduled by cm-fido-isp.timer'
        continue
    fi

    if "${systemctl[@]}" start "$unit"; then
        state=$("${systemctl[@]}" show "$unit" --property=ActiveState --value) || state=unknown
        printf '%-36s %s\n' "$unit" "$state"
        [[ "$state" == active ]] || result=1
    else
        printf '%-36s %s\n' "$unit" 'FAILED to start' >&2
        result=1
    fi
done
exit "$result"
