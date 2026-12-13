#!/bin/bash
#
# CI entry point: lint the live source tree (src/ only), run the offline
# regression tests (tools-port/test-*.php, no server needed), and
# smoke-test a server boot in an isolated data/plugins directory.
#
# Environment:
#   PHP_BIN            PHP binary to use (default: php from PATH).
#                      Point this at bin/php/php for the bundled runtime.
#   CI_SMOKE_TIMEOUT   Seconds to wait for the smoke server (default: 120).
#   CI_SKIP_SMOKE      Set to 1 to skip the server boot smoke test
#                      (lint + offline tests still run).
#   CI_SKIP_TESTS      Set to 1 to skip the offline regression tests.
#
# Notes:
#   - Only src/ is live code; the former src.bak/, src.bak-shim/ and
#     pm5/ reference trees were removed on 2026-12-12.
#   - The smoke server runs with --data/--plugins pointing at a fresh
#     temporary directory (both options are supported by
#     src/pocketmine/PocketMine.php), so it never touches the repo's
#     worlds/, plugins/ or server.properties, and a phar left over from a
#     previous run can never produce a false pass.

set -u

cd "$(dirname "$0")/.." || exit 1

PHP_BIN="${PHP_BIN:-php}"
SMOKE_TIMEOUT="${CI_SMOKE_TIMEOUT:-120}"

if ! command -v "$PHP_BIN" >/dev/null 2>&1; then
    echo "[ci] ERROR: PHP binary not found: $PHP_BIN" >&2
    echo "[ci] Set PHP_BIN to a PHP 8 binary, e.g. PHP_BIN=bin/php/php bash tests/ci.sh" >&2
    exit 1
fi

echo "[ci] Using PHP: $PHP_BIN"
"$PHP_BIN" -v | head -n 1

# ---------------------------------------------------------------- lint ----
echo "[ci] Linting src/ ..."
lint_count=0
lint_fail=0
while IFS= read -r -d '' file; do
    lint_count=$((lint_count + 1))
    if ! output="$("$PHP_BIN" -l "$file" 2>&1)"; then
        echo "$output"
        lint_fail=$((lint_fail + 1))
    fi
done < <(find src -name '*.php' -print0 | sort -z)

if [ "$lint_count" -eq 0 ]; then
    echo "[ci] ERROR: no PHP files found under src/ (wrong working directory?)" >&2
    exit 1
fi
if [ "$lint_fail" -ne 0 ]; then
    echo "[ci] Lint FAILED: $lint_fail of $lint_count files have syntax errors." >&2
    exit 1
fi
echo "[ci] Lint OK: $lint_count files."

# ------------------------------------------------------- offline tests ----
# Regression tests that need only stock PHP (no server, no network).
# Each must exit non-zero on failure. Keep this list in sync with
# .github/workflows/ci.yml and tools-port/README.md.
OFFLINE_TESTS=(
    tools-port/test-java-codec.php
    tools-port/test-java-framing-audit.php
    tools-port/test-java-chunk-single-value.php
    tools-port/test-java-entity-map.php
    tools-port/test-known-bugs.php
    tools-port/test-persistence.php
    tools-port/test-world-backup.php
    tools-port/test-async-pool.php
    tools-port/test-forms-api.php
    tools-port/test-java-command-sender.php
    tools-port/test-network-malformed.php
    tools-port/test-villager-trades.php
    tools-port/test-console-stdin.php
    tools-port/test-config-corrupt.php
    tools-port/test-bughunt-world.php
    tools-port/test-protocol-bughunt.php
    tools-port/test-deep-audit-core.php
    tools-port/test-deep-audit-craft.php
    tools-port/test-deep-audit-entities.php
    tools-port/test-deep-audit-dimensions.php
)

test_pass=0
test_fail=0
failed_tests=""
if [ "${CI_SKIP_TESTS:-0}" = "1" ]; then
    echo "[ci] CI_SKIP_TESTS=1, skipping offline regression tests."
else
    echo "[ci] Running offline regression tests ..."
    for test_file in "${OFFLINE_TESTS[@]}"; do
        echo "[ci] --- $test_file"
        if "$PHP_BIN" "$test_file"; then
            test_pass=$((test_pass + 1))
        else
            echo "[ci] FAILED: $test_file (exit $?)" >&2
            test_fail=$((test_fail + 1))
            failed_tests="$failed_tests $test_file"
        fi
    done
    echo "[ci] Offline tests: $test_pass passed, $test_fail failed (of ${#OFFLINE_TESTS[@]})."
    if [ "$test_fail" -ne 0 ]; then
        echo "[ci] SUMMARY: lint OK ($lint_count files), offline tests FAILED:$failed_tests" >&2
        exit 1
    fi
fi

if [ "${CI_SKIP_SMOKE:-0}" = "1" ]; then
    echo "[ci] CI_SKIP_SMOKE=1, skipping server smoke test."
    echo "[ci] SUMMARY: lint OK ($lint_count files), offline tests $test_pass passed / $test_fail failed, smoke skipped."
    exit 0
fi

# --------------------------------------------------------------- smoke ----
echo "[ci] Smoke-testing server boot (timeout ${SMOKE_TIMEOUT}s) ..."

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/genisys-ci.XXXXXX")" || exit 1
cleanup() {
    rm -rf "$TMP_DIR"
}
trap cleanup EXIT

mkdir -p "$TMP_DIR/data" "$TMP_DIR/plugins"
printf 'version\nms\nstop\n' > "$TMP_DIR/input.txt"

# Run in the background with a portable watchdog (no GNU timeout(1)
# dependency, so this also works on macOS). PocketMine.php resolves its
# code path from the current working directory, so stay in the repo root
# and isolate all writable state via --data/--plugins.
# -d phar.readonly=0: the `ms` command packages a phar; stock PHP
# defaults phar.readonly=On, which silently blocks packaging.
"$PHP_BIN" -d phar.readonly=0 src/pocketmine/PocketMine.php --no-wizard \
    --data="$TMP_DIR/data" --plugins="$TMP_DIR/plugins" \
    < "$TMP_DIR/input.txt" > "$TMP_DIR/server.log" 2>&1 &
server_pid=$!

timed_out=0
elapsed=0
while kill -0 "$server_pid" 2>/dev/null; do
    if [ "$elapsed" -ge "$SMOKE_TIMEOUT" ]; then
        timed_out=1
        echo "[ci] Server did not exit within ${SMOKE_TIMEOUT}s, terminating..." >&2
        kill -TERM "$server_pid" 2>/dev/null
        # Short grace period, then force-kill.
        grace=0
        while kill -0 "$server_pid" 2>/dev/null && [ "$grace" -lt 5 ]; do
            sleep 1
            grace=$((grace + 1))
        done
        kill -KILL "$server_pid" 2>/dev/null
        break
    fi
    sleep 1
    elapsed=$((elapsed + 1))
done

wait "$server_pid"
server_status=$?

# Show the server output, minus the noisy per-command registration lines.
grep -v "\[Genisys\] Adding " "$TMP_DIR/server.log" || true

if [ "$timed_out" -ne 0 ]; then
    echo "[ci] Smoke FAILED: server timed out after ${SMOKE_TIMEOUT}s." >&2
    exit 1
fi
if [ "$server_status" -ne 0 ]; then
    echo "[ci] Smoke FAILED: server exited with status $server_status." >&2
    exit 1
fi

# The `ms` command packages the server phar into
# <plugins>/Genisys/<name>_<version>.phar. The plugins dir is a fresh
# temp dir, so any phar found here was produced by this run.
phar_found=0
for phar in "$TMP_DIR"/plugins/Genisys/*.phar; do
    if [ -f "$phar" ]; then
        phar_found=1
        echo "[ci] Phar produced: $(basename "$phar")"
    fi
done
if [ "$phar_found" -ne 1 ]; then
    echo "[ci] Smoke FAILED: server exited 0 but produced no phar in isolated plugins dir." >&2
    echo "[ci] (Boot may have succeeded while packaging failed; see log above.)" >&2
    exit 1
fi

# Boot health assertions: reached Done, Java listener up, no crash lines.
if ! grep -q "Done (" "$TMP_DIR/server.log"; then
    echo "[ci] Smoke FAILED: server never reached Done (see log above)." >&2
    exit 1
fi
if ! grep -q "Java Edition (1.19.2) listener enabled" "$TMP_DIR/server.log"; then
    echo "[ci] Smoke FAILED: Java listener did not start (see log above)." >&2
    exit 1
fi
if grep -qE "\[(CRITICAL|EMERGENCY)\]" "$TMP_DIR/server.log"; then
    echo "[ci] Smoke FAILED: CRITICAL/EMERGENCY lines in boot log:" >&2
    grep -E "\[(CRITICAL|EMERGENCY)\]" "$TMP_DIR/server.log" >&2
    exit 1
fi

# Corrupt-config resilience: a broken pocketmine.yml must not stop the
# boot; the original is backed up (*.broken-*) and defaults are used.
echo "[ci] Smoke-testing corrupt pocketmine.yml recovery ..."
printf 'this is not a config map at all\n' > "$TMP_DIR/data/pocketmine.yml"
printf 'stop\n' > "$TMP_DIR/input2.txt"
# -d phar.readonly=0: the `ms` command packages a phar; stock PHP
# defaults phar.readonly=On, which silently blocks packaging.
"$PHP_BIN" -d phar.readonly=0 src/pocketmine/PocketMine.php --no-wizard \
    --data="$TMP_DIR/data" --plugins="$TMP_DIR/plugins" \
    < "$TMP_DIR/input2.txt" > "$TMP_DIR/server2.log" 2>&1 &
server_pid=$!
elapsed=0
while kill -0 "$server_pid" 2>/dev/null; do
    if [ "$elapsed" -ge "$SMOKE_TIMEOUT" ]; then
        kill -KILL "$server_pid" 2>/dev/null
        echo "[ci] Smoke FAILED: corrupt-config boot timed out." >&2
        exit 1
    fi
    sleep 1
    elapsed=$((elapsed + 1))
done
wait "$server_pid"
if [ "$?" -ne 0 ] || ! grep -q "Done (" "$TMP_DIR/server2.log"; then
    echo "[ci] Smoke FAILED: server did not boot with corrupt pocketmine.yml." >&2
    tail -n 30 "$TMP_DIR/server2.log" >&2
    exit 1
fi
backup_found=0
for backup in "$TMP_DIR"/data/pocketmine.yml.broken-*; do
    [ -f "$backup" ] && backup_found=1
done
if [ "$backup_found" -ne 1 ]; then
    echo "[ci] Smoke FAILED: corrupt pocketmine.yml was not backed up." >&2
    exit 1
fi
echo "[ci] Corrupt-config recovery OK (backup created, defaults used)."

echo "[ci] Smoke OK: server booted, packaged and stopped cleanly."
echo "[ci] SUMMARY: lint OK ($lint_count files), offline tests $test_pass passed / $test_fail failed, smoke OK."
exit 0
