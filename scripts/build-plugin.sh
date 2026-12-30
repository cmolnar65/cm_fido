#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
PLUGIN_SLUG="anything-goes-bbs"
DIST_DIR="${PROJECT_ROOT}/dist"
usage() {
    printf 'Usage: %s [-release MAJOR.MINOR.PATCH]\n' "${0##*/}"
    printf 'Default: dist/anything-goes-bbs-<commit>.zip (adds -dirty for local changes).\n'
    printf 'Release: dist/anything-goes-bbs-<version>.zip\n'
}

channel=development
if ! command -v git >/dev/null 2>&1 ||
    ! commit="$(git -C "${PROJECT_ROOT}" rev-parse --verify HEAD 2>/dev/null)"; then
    printf 'Error: a Git checkout with a commit is required.\n' >&2
    exit 1
fi
revision="${commit:0:12}"
changes="$(git -C "${PROJECT_ROOT}" status --porcelain --untracked-files=all --ignore-submodules=none)"
case "$#" in
    0)
        if [[ -n "${changes}" ]]; then
            revision+="-dirty"
        fi
        ;;
    1)
        if [[ "$1" == '-h' || "$1" == '--help' ]]; then
            usage
            exit 0
        fi
        usage >&2
        exit 2
        ;;
    2)
        if [[ "$1" != '-release' && "$1" != '--release' ]] ||
            [[ ! "$2" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
            usage >&2
            exit 2
        fi
        if [[ -n "${changes}" ]]; then
            printf 'Error: release builds require a clean Git working tree.\n' >&2
            exit 1
        fi
        revision="$2"
        channel=release
        ;;
    *)
        usage >&2
        exit 2
        ;;
esac

OUTPUT_ZIP="${DIST_DIR}/${PLUGIN_SLUG}-${revision}.zip"

if ! command -v zip >/dev/null 2>&1; then
    printf 'Error: the zip utility is required to build the plugin package.\n' >&2
    exit 1
fi
if ! command -v unzip >/dev/null 2>&1; then
    printf 'Error: the unzip utility is required to list the completed package.\n' >&2
    exit 1
fi

if [[ ! -f "${PROJECT_ROOT}/anything-goes-bbs.php" ]]; then
    printf 'Error: anything-goes-bbs.php was not found at the project root.\n' >&2
    exit 1
fi

STAGING_DIR="$(mktemp -d "${TMPDIR:-/tmp}/anything-goes-bbs-build.XXXXXX")"
trap 'rm -rf -- "${STAGING_DIR}"' EXIT
PACKAGE_DIR="${STAGING_DIR}/${PLUGIN_SLUG}"
mkdir -p -- "${PACKAGE_DIR}"
SOURCE_ROOT="${PROJECT_ROOT}"
if [[ "$channel" == release ]]; then
    SOURCE_ROOT="${STAGING_DIR}/source"
    mkdir -p -- "$SOURCE_ROOT"
    git -C "$PROJECT_ROOT" archive --format=tar "$commit" | tar -x -C "$SOURCE_ROOT"
fi

# Copy only known runtime directories and release documentation. This keeps
# developer scripts, test scripts, generated images, Git metadata, and dist
# artifacts out of the release archive by construction. The development-only
# BPQ configuration reference under docs/reference and the handoff/checklist
# under docs/development are intentionally excluded.
cp -- "${SOURCE_ROOT}/anything-goes-bbs.php" "${PACKAGE_DIR}/anything-goes-bbs.php"

copy_runtime_tree() {
    local source_dir="$1"
    local destination_dir="$2"
    local allowed="$3"
    local file relative extension

    [[ -d "${source_dir}" ]] || return 0
    while IFS= read -r -d '' file; do
        relative="${file#"${source_dir}/"}"
        case "${relative}" in
            .*|*/.*)
                continue
                ;;
        esac
        case "/${relative}/" in
            */.git/*|*/tests/*|*/test/*|*/__tests__/*|*/node_modules/*|*/vendor/*|*/dist/*|*/generated_images/*|*/test_script/*|*/scripts/*)
                continue
                ;;
        esac
        case "|${allowed}|" in
            *"|${file##*.}|"*)
                mkdir -p -- "${destination_dir}/$(dirname -- "${relative}")"
                cp -- "${file}" "${destination_dir}/${relative}"
                ;;
        esac
    done < <(find "${source_dir}" -type f -print0)
}

copy_runtime_tree "${SOURCE_ROOT}/includes" "${PACKAGE_DIR}/includes" 'php'
copy_runtime_tree "${SOURCE_ROOT}/assets" "${PACKAGE_DIR}/assets" 'php|css|js|png|jpg|jpeg|gif|webp|svg|ico|woff|woff2|ttf|eot'
cp -- "${SOURCE_ROOT}/assets/leaflet/LICENSE.txt" "${PACKAGE_DIR}/assets/leaflet/LICENSE.txt"
copy_runtime_tree "${SOURCE_ROOT}/languages" "${PACKAGE_DIR}/languages" 'mo|po|json'
copy_runtime_tree "${SOURCE_ROOT}/worker" "${PACKAGE_DIR}/worker" 'php|service|timer|path'
copy_runtime_tree "${SOURCE_ROOT}/doors" "${PACKAGE_DIR}/doors" 'php|css'

for file in README.md readme.txt LICENSE license.txt COPYING; do
    if [[ -f "${SOURCE_ROOT}/${file}" ]]; then
        cp -- "${SOURCE_ROOT}/${file}" "${PACKAGE_DIR}/${file}"
    fi
done

# Development documentation is source-only; keep packaged links pinned to its source revision.
if [[ -f "$PACKAGE_DIR/README.md" ]]; then
    sed -i "s|](docs/|](https://github.com/cmolnar65/cm_fido/blob/${commit}/docs/|g" "$PACKAGE_DIR/README.md"
fi

# Validate literal declarations without loading WordPress or executing plugin PHP.
if [[ "$channel" == release ]]; then
    main="$PACKAGE_DIR/anything-goes-bbs.php"
    header=$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([0-9.]+)[[:space:]]*$/\1/p' "$main")
    internal=$(sed -nE "s/^[[:space:]]*define\\([[:space:]]*'CM_FIDO_VERSION',[[:space:]]*'([0-9.]+)'[[:space:]]*\\);[[:space:]]*$/\\1/p" "$main")
    stable=$(sed -nE 's/^Stable tag:[[:space:]]*([0-9.]+)[[:space:]]*$/\1/p' "$PACKAGE_DIR/readme.txt")
    if [[ "$revision" != "$header" || "$revision" != "$internal" || "$revision" != "$stable" ]]; then
        printf 'Release version mismatch: requested=%s plugin header=%s CM_FIDO_VERSION=%s Stable tag=%s\n' \
            "$revision" "${header:-missing}" "${internal:-missing}" "${stable:-missing}" >&2
        exit 1
    fi
fi

# Include the printable JS8 console reference, not the development documents.
mkdir -p -- "${PACKAGE_DIR}/docs"
cp -- "${SOURCE_ROOT}/docs/Anything_Goes_BBS_JS8_Console_Command_Reference.docx" "${PACKAGE_DIR}/docs/Anything_Goes_BBS_JS8_Console_Command_Reference.docx"

# Identify the exact package even when two installations use the same version label.
build_revision="${commit:0:12}"
if [[ "$channel" == development && -n "$changes" ]]; then
    build_revision+="-dirty"
fi
build_hash=$(cd -- "$PACKAGE_DIR" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum)
# Both systemd watchers use this host-installed helper. Ship its checksum only.
helper_hash=$(sha256sum < "$SOURCE_ROOT/scripts/fido-worker-update-restart.sh")
printf '{"channel":"%s","revision":"%s","id":"%s","restart_helper_sha256":"%s"}\n' \
    "$channel" "$build_revision" "${build_hash%% *}" "${helper_hash%% *}" > "$PACKAGE_DIR/build-info.json"

mkdir -p -- "${DIST_DIR}"
TEMP_ZIP="${STAGING_DIR}/${PLUGIN_SLUG}.zip"
(
    cd -- "${STAGING_DIR}"
    zip -X -q -r "${TEMP_ZIP}" "${PLUGIN_SLUG}"
)
manifest="$STAGING_DIR/entries.txt"
unzip -Z1 "$TEMP_ZIP" > "$manifest"
if grep -Eq '(^|/)check-plugin[.]sh$' "$manifest"; then
    printf 'Error: check-plugin.sh must stay outside the plugin package.\n' >&2
    exit 1
fi
if grep -Eq '(^|/)docs/reference/|(^|/)bpq32\.cfg(\.example)?$' "$manifest"; then
    printf 'Error: the development-only BPQ reference must not be included in the plugin package.\n' >&2
    exit 1
fi
# Fail the build if any future copy step accidentally includes development handoff material.
if grep -Eq '(^|/)docs/development(/|$)|(^|/)Anything_Goes_BBS_(Development_Handoff|.*Test_Checklist)[^/]*[.]docx$' "$manifest"; then
    printf 'Error: development handoff and testing documents must not be included in the plugin package.\n' >&2
    exit 1
fi
mv -f -- "${TEMP_ZIP}" "${OUTPUT_ZIP}"

printf 'Built plugin package: %s\n' "${OUTPUT_ZIP}"
printf 'Included files:\n'
unzip -Z1 "${OUTPUT_ZIP}"
