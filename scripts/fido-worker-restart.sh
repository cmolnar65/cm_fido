#!/usr/bin/env bash
set -euo pipefail

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
systemctl=(systemctl)
if ((EUID != 0)); then
    systemctl=(sudo systemctl)
fi

shopt -s nullglob
templates=("$script_dir"/../worker/cm-fido-*.service)
if ((${#templates[@]} == 0)); then
    echo "No CM-Fido service templates found. Run this script from the repository." >&2
    exit 1
fi

units=()
for template in "${templates[@]}"; do
    unit=${template##*/}
    case "$unit" in
        cm-fido-aprs-is.service|cm-fido-mail.service|cm-fido-convers.service)
            if ! "${systemctl[@]}" is-active --quiet "$unit" && ! "${systemctl[@]}" is-enabled --quiet "$unit"; then
                continue
            fi
            ;;
        cm-fido-isp.service)
            # The timer owns the oneshot worker's schedule.
            unit=cm-fido-isp.timer
            if ! "${systemctl[@]}" is-active --quiet "$unit" && ! "${systemctl[@]}" is-enabled --quiet "$unit"; then
                continue
            fi
            ;;
    esac
    if ! load_state=$("${systemctl[@]}" show "$unit" -p LoadState --value); then
        if [[ "$load_state" != "not-found" ]]; then
            echo "Could not check $unit." >&2
            exit 1
        fi
    fi
    case "$load_state" in
        loaded) units+=("$unit") ;;
        not-found) ;;
        *) echo "Skipping $unit (LoadState=$load_state)." >&2 ;;
    esac
done

if ((${#units[@]} == 0)); then
    echo "No loaded CM-Fido worker services found." >&2
    exit 1
fi

restart_status=0
"${systemctl[@]}" restart "${units[@]}" || restart_status=$?
status_status=0
"${systemctl[@]}" status --no-pager -l "${units[@]}" || status_status=$?
if ((restart_status != 0)); then
    exit "$restart_status"
fi
exit "$status_status"
