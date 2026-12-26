#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
SOURCE_DIR="${PROJECT_ROOT}/native/axip"
OUTPUT_DIR="${OUTPUT_DIR:-${PROJECT_ROOT}/dist}"
BUILD_TYPE="${BUILD_TYPE:-Release}"
BUILD_JOBS="${BUILD_JOBS:-$(getconf _NPROCESSORS_ONLN 2>/dev/null || printf '2')}"

usage() {
    cat <<'USAGE'
Usage:
  PACKAGE_VERSION=VERSION ./scripts/build-axip-deb.sh

The script requires a clean cm_fido checkout on develop, fast-forwards it
from origin/develop, builds native/axip with CMake, and writes a Debian
package to dist/.
USAGE
}

if [[ "${1:-}" == '-h' || "${1:-}" == '--help' ]]; then
    usage
    exit 0
fi
if [[ "$#" -ne 0 ]]; then
    usage >&2
    exit 2
fi

if [[ -z "${PACKAGE_VERSION:-}" ]]; then
    echo "Set PACKAGE_VERSION to an explicit Debian package version." >&2
    echo "Example: PACKAGE_VERSION=0.1.0+git202612261530.gabcdef123456 $0" >&2
    exit 2
fi
if [[ ! "${PACKAGE_VERSION}" =~ ^[0-9][A-Za-z0-9.+~-]*$ ]]; then
    echo "Invalid PACKAGE_VERSION: ${PACKAGE_VERSION}" >&2
    exit 2
fi
if [[ ! "${BUILD_JOBS}" =~ ^[1-9][0-9]*$ ]]; then
    echo "BUILD_JOBS must be a positive integer." >&2
    exit 2
fi

for tool in git cmake cpack dpkg dpkg-deb; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "Required tool not found: $tool" >&2
        exit 2
    fi
done

branch="$(git -C "${PROJECT_ROOT}" branch --show-current)"
if [[ "$branch" != "develop" ]]; then
    echo "Build must run from the develop branch; current branch is '${branch:-detached}'." >&2
    exit 1
fi
if [[ -n "$(git -C "${PROJECT_ROOT}" status --porcelain --untracked-files=all)" ]]; then
    echo "Refusing to update Git because the checkout has tracked or untracked changes." >&2
    echo "Commit or move those changes, then run this script again." >&2
    exit 1
fi

git -C "${PROJECT_ROOT}" pull --ff-only origin develop

if [[ ! -f "${SOURCE_DIR}/CMakeLists.txt" ]]; then
    echo "Native AX/IP CMake project is not present yet:" >&2
    echo "  ${SOURCE_DIR}/CMakeLists.txt" >&2
    echo "The packaging scaffold is ready; add the C++ worker and CMake/CPack project before building a .deb." >&2
    exit 1
fi

for tool in cmake cpack; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        echo "Required tool not found after Git update: $tool" >&2
        exit 2
    fi
done

installed_version="$(dpkg-query -W -f='${Version}' cm-fido-axip-worker 2>/dev/null || true)"
if [[ -n "$installed_version" ]] && ! dpkg --compare-versions "${PACKAGE_VERSION}" gt "$installed_version"; then
    echo "Refusing package version regression: requested ${PACKAGE_VERSION}, installed ${installed_version}." >&2
    exit 1
fi

mkdir -p -- "${OUTPUT_DIR}"
while IFS= read -r -d '' existing; do
    existing_version="$(dpkg-deb -f "$existing" Version 2>/dev/null || true)"
    if [[ -n "$existing_version" ]] && ! dpkg --compare-versions "${PACKAGE_VERSION}" gt "$existing_version"; then
        echo "Refusing non-increasing package version: requested ${PACKAGE_VERSION}, existing ${existing_version} in ${existing}." >&2
        exit 1
    fi
done < <(find "${OUTPUT_DIR}" -maxdepth 1 -type f -name 'cm-fido-axip-worker_*.deb' -print0)

build_dir="$(mktemp -d "${TMPDIR:-/tmp}/cm-fido-axip-build.XXXXXX")"
package_dir="$(mktemp -d "${TMPDIR:-/tmp}/cm-fido-axip-deb.XXXXXX")"
cleanup() {
    rm -rf -- "${build_dir}" "${package_dir}"
}
trap cleanup EXIT

cmake -S "${SOURCE_DIR}" -B "${build_dir}" \
    -DCMAKE_BUILD_TYPE="${BUILD_TYPE}" \
    -DCM_FIDO_AXIP_PACKAGE_VERSION="${PACKAGE_VERSION}"
cmake --build "${build_dir}" --parallel "${BUILD_JOBS}"
cpack --config "${build_dir}/CPackConfig.cmake" -G DEB -B "${package_dir}"

package="$(find "${package_dir}" -maxdepth 1 -type f -name 'cm-fido-axip-worker_*.deb' -print -quit)"
if [[ -z "$package" ]]; then
    echo "CPack did not produce a cm-fido-axip-worker Debian package." >&2
    exit 1
fi
package_name="$(dpkg-deb -f "$package" Package)"
package_version="$(dpkg-deb -f "$package" Version)"
package_arch="$(dpkg-deb -f "$package" Architecture)"
if [[ "$package_name" != "cm-fido-axip-worker" || "$package_version" != "${PACKAGE_VERSION}" || -z "$package_arch" ]]; then
    echo "Unexpected Debian metadata in ${package}: package='${package_name}' version='${package_version}' arch='${package_arch}'." >&2
    exit 1
fi

output_package="${OUTPUT_DIR}/$(basename -- "$package")"
mv -f -- "$package" "$output_package"
printf 'Built Debian package: %s\n' "$output_package"
printf 'Package: %s\nVersion: %s\nArchitecture: %s\n' "$package_name" "$package_version" "$package_arch"
