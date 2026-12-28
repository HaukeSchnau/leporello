#!/usr/bin/env bash
# scripts/phpunit.sh [PHPUnit's options]: runs each test class in a PHPUnit of its own, PHPUNIT_JOBS of them at
# the same time (4 unless set), and shows the output of those that fail.
set -euo pipefail
cd "$(dirname "$0")/.."
logs=$(mktemp -d)
trap 'rm -rf "$logs"' EXIT
export logs

one() {
    local class=$1 log start=$SECONDS
    shift
    log=$logs/$(basename "$class" .php).log
    if php vendor/phpunit/phpunit/phpunit --do-not-cache-result "$@" "$class" >"$log" 2>&1; then
        echo "$((SECONDS - start)) s  $class: $(grep -E '^(OK \(|Tests: )' "$log")"
    elif ! grep -q '^No tests executed!' "$log"; then
        echo "FAILED  $class"
        cat "$log"
        return 1
    fi
}
export -f one

# The longest files first: a long class that starts last keeps everyone waiting.
ls -S tests/*Test.php | xargs -P "${PHPUNIT_JOBS:-4}" -I{} bash -c 'one "$@"' _ {} "$@"

# Options that match no test in any class are a mistake.
grep -hoE '^(OK \(|Tests: )[0-9]+' "$logs"/*.log | awk -F'[^0-9]+' '{ sum += $2 } END { print sum " tests"; exit sum == 0 }'
