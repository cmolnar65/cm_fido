#!/usr/bin/env bash

export SYSTEMD_COLORS=0

printf '%s\n' 'System uptime'
uptime -p
printf '\n%s\n' 'Disk space'
df -h -l

printf '\n%s\n' 'Fido service and timer status'
if ! units=$(systemctl list-unit-files 'cm-fido-*.service' 'cm-fido-*.timer' --no-pager --no-legend); then
    printf '%s\n' 'Local systemd status is unavailable.' >&2
    exit 1
fi

result=0
found=0
while read -r unit _; do
    if [[ $unit =~ ^cm-fido-[a-z0-9-]+\.(service|timer)$ ]]; then
        found=1
        printf '\n%s\n' "$unit"
        systemctl show --no-pager --no-ask-password \
            -p UnitFileState -p ActiveState -p SubState -p Result -p MainPID \
            -p ExecMainStartTimestamp -p NRestarts -- "$unit" || result=1
    fi
done <<< "$units"
if (( ! found )); then
    printf '%s\n' 'No Fido services or timers found.'
fi

printf '\n%s\n' 'Fido timer schedule'
systemctl list-timers --all 'cm-fido-*.timer' --no-pager || result=1
exit "$result"
