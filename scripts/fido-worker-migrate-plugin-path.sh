#!/usr/bin/env bash
set -euo pipefail

usage() {
    echo "Usage: bash scripts/fido-worker-migrate-plugin-path.sh WORDPRESS_ROOT [--apply]"
    echo "Preview installed Fido service and SSH paths. With --apply, back up and rewrite matching /etc files."
    echo "This script does not change WordPress activation or start or stop services."
}

if [[ ${1-} == -h || ${1-} == --help ]]; then
    usage
    exit
fi
if (( $# < 1 || $# > 2 )) || [[ ${2-} != '' && ${2-} != --apply ]]; then
    usage >&2
    exit 2
fi

wp_root=${1%/}
plugin_base=$wp_root/wp-content/plugins
new_dir=$plugin_base/anything-goes-bbs
apply=${2-}
if [[ ! $wp_root =~ ^/[A-Za-z0-9_./-]+$ || ! -f $wp_root/wp-load.php ||
      ! -f $new_dir/anything-goes-bbs.php ]]; then
    echo "Provide the WordPress root and install Anything Goes BBS inactive first." >&2
    exit 2
fi
if [[ $apply == --apply ]] && (( EUID != 0 )); then
    echo "Run with sudo to apply the path migration." >&2
    exit 1
fi

units=(
    cm-fido-aprs-is.service cm-fido-axip.service cm-fido-binkp.service
    cm-fido-isp.service cm-fido-isp.timer cm-fido-js8.service cm-fido-kiss.service
    cm-fido-mail.service cm-fido-nntp.service cm-fido-pop.service cm-fido-smtp.service
    cm-fido-ssh.service cm-fido-telnet.service cm-fido-vara.service
)
declare -A seen=()
files=()
for unit in "${units[@]}"; do
    if ! paths=$(systemctl show --property=FragmentPath --property=DropInPaths --value "$unit"); then
        echo "Cannot inspect systemd unit $unit." >&2
        exit 1
    fi
    while IFS= read -r line; do
        read -r -a entries <<< "$line"
        for path in "${entries[@]}"; do
            if [[ -z ${seen["$path"]+seen} ]]; then
                seen["$path"]=1
                files+=("$path")
            fi
        done
    done <<< "$paths"
done
if [[ -f /etc/cm-fido-ssh/sshd_config ]]; then
    files+=(/etc/cm-fido-ssh/sshd_config)
fi

matches=()
manual=()
for path in "${files[@]}"; do
    if [[ ! -f $path || ! -r $path ]]; then
        printf 'Cannot read systemd configuration file: %s\n' "$path" >&2
        exit 1
    fi
    if grep -qF -e "$plugin_base/cm-fido/" -e "$plugin_base/cm_fido/" -- "$path"; then
        if [[ $path == /etc/* && ! -L $path ]] && [[ $(realpath -- "$path") == "$path" ]]; then
            matches+=("$path")
        else
            manual+=("$path")
        fi
    fi
done

if (( ${#matches[@]} )); then
    printf 'Paths to update:\n'
    printf '  %s\n' "${matches[@]}"
fi
if (( ${#manual[@]} )); then
    printf 'Update these files manually or use a systemd override before applying:\n' >&2
    printf '  %s\n' "${manual[@]}" >&2
    exit 1
fi
if (( ! ${#matches[@]} )); then
    echo "No legacy plugin paths found in the inspected systemd and SSH files."
    exit
fi
if [[ $apply != --apply ]]; then
    echo "Preview only. No files changed."
    exit
fi

backup=$(mktemp -d /var/backups/anything-goes-bbs-paths.XXXXXX)
for path in "${matches[@]}"; do
    cp --archive --parents -- "$path" "$backup"
done
printf 'Original configuration saved in %s\n' "$backup"

# The validated root contains no sed delimiters or replacement metacharacters.
base_pattern=${plugin_base//./\\.}
staged=
trap 'if [[ -n $staged ]]; then rm -f -- "$staged"; fi' EXIT
for path in "${matches[@]}"; do
    staged=$(mktemp -- "${path}.anything-goes-bbs.XXXXXX")
    cp --preserve=all -- "$path" "$staged"
    sed -e "s|$base_pattern/cm-fido/|$new_dir/|g" \
        -e "s|$base_pattern/cm_fido/|$new_dir/|g" -- "$path" > "$staged"
    mv -- "$staged" "$path"
    staged=
done

echo "Paths updated. Run systemctl daemon-reload and verify the effective service paths before starting workers."
