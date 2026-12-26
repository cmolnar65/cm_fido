#!/usr/bin/env bash
set -euo pipefail

# Run against disposable WordPress only. Database regressions modify test data.
# Use scripts/check-plugin.sh && bash scripts/build-plugin.sh to gate packaging.
: "${CM_FIDO_TEST_WP_ROOT:?Set this to a disposable WordPress test site}"
[[ -f "$CM_FIDO_TEST_WP_ROOT/wp-load.php" ]] || { echo "Missing wp-load.php"; exit 2; }
CM_FIDO_TEST_WP_ROOT="$(realpath "$CM_FIDO_TEST_WP_ROOT")"
export CM_FIDO_TEST_WP_ROOT

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
[[ -f scripts/build-plugin.sh && -d test_script ]] || exit 2
echo "Checking $(git branch --show-current) at $(git rev-parse --short HEAD)"
for cmd in php node python3 timeout; do
    command -v "$cmd" >/dev/null || { echo "Missing $cmd"; exit 2; }
done
node -e "require('playwright')"
logs=$(mktemp -d /tmp/cm-fido-check.XXXXXX)
echo "Logs in $logs"

git ls-files -z --cached --others --exclude-standard -- '*.php' > "$logs/files"
[[ -s "$logs/files" ]] || exit 2
lint=0
failed=0
while IFS= read -r -d '' file; do
    ((++lint))
    if ! php -l "$file" >> "$logs/lint.log" 2>&1; then
        echo "FAIL lint $file"
        ((++failed))
    fi
done < "$logs/files"
echo "PHP lint checked $lint files, $failed failed"
((failed == 0)) || exit 1

shopt -s nullglob
tests=(test_script/*regression.*)
((${#tests[@]})) || { echo "No regression scripts found"; exit 2; }
echo "Found ${#tests[@]} regression scripts"
tests+=(test_script/{js8_band_map_logic.cjs,menu_browser_mock.cjs,kiss_loopback.py})
for file in "${tests[@]}"; do
    case "$file" in
        *.php) runner=php ;;
        *.js|*.cjs) runner=node ;;
        *.py) runner=python3 ;;
        *) echo "Unknown test type $file"; exit 2 ;;
    esac
    log="$logs/${file##*/}.log"
    if timeout -k 10s 180s "$runner" "$file" > "$log" 2>&1 &&
       ! grep -Eiq '^[[:space:]]*(SKIP(PED)?|FAIL(ED)?)(:|[[:space:]]|$)' "$log"; then
        echo "PASS $file"
    else
        echo "FAILED, SKIPPED OR TIMED OUT $file"
        tail -n 15 "$log"
        ((++failed))
    fi
done

echo "Test scripts run: ${#tests[@]}"
echo "Passed: $((${#tests[@]} - failed))"
echo "Failed or skipped: $failed"
echo "Logs in $logs"
((failed == 0)) || exit 1
echo "All checks passed."
