#!/usr/bin/env bash
set -euo pipefail

systemctl=(systemctl)
if ((EUID != 0)); then
    systemctl=(sudo systemctl)
fi

units=$("${systemctl[@]}" list-units --all --plain --no-legend --no-pager \
    'cm-fido-*.timer' 'cm-fido-*.service')
mapfile -t timers < <(awk '$1 ~ /\.timer$/ {print $1}' <<< "$units")
mapfile -t services < <(awk '$1 ~ /\.service$/ {print $1}' <<< "$units")

if ((${#timers[@]} + ${#services[@]} == 0)); then
    echo 'No loaded CM-Fido worker services or timers found.'
    exit 0
fi

result=0
if ((${#timers[@]})); then
    "${systemctl[@]}" stop "${timers[@]}" || result=1
fi
if ((${#services[@]})); then
    "${systemctl[@]}" stop "${services[@]}" || result=1
fi

for unit in "${timers[@]}" "${services[@]}"; do
    state=$("${systemctl[@]}" show "$unit" --property=ActiveState --value) || state=unknown
    printf '%-36s %s\n' "$unit" "$state"
    [[ "$state" == inactive ]] || result=1
done
exit "$result"
