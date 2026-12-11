#!/usr/bin/env bash
set -euo pipefail

# OpenMES verification harness for local agents and developers.
# Modes:
#   --fast   Pint (changed PHP) + zh-CN i18n + API contracts + opcua-gateway + Vitest (default)
#   --full   --fast + Vite build + full SQLite PHPUnit suite
#   --pgsql  --fast + Vite build + ephemeral PG17 migration roundtrip & invariant suites
# Options:
#   --json   Output machine-readable JSON summary to stdout
#   --strict Fail if sibling verification scripts (verify-zh-i18n/verify-api-contracts) are missing
#   --base   Git ref for Pint diff when working tree has no dirty PHP files
#   -h|--help

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"

RUN_FAST=1
RUN_FULL=0
RUN_PGSQL=0
JSON_MODE=0
STRICT_MODE=0
BASE_REF=""

if [ "${CI:-}" = "true" ]; then
    STRICT_MODE=1
fi

usage() {
    cat <<'EOF'
Usage: bash scripts/agent-verify.sh [options]

Options:
  --fast         Run fast gates: Pint (changed PHP), zh-CN i18n, API contracts,
                 opcua-gateway tests, and backend Vitest (default)
  --full         Include Vite build and full SQLite PHPUnit suite
  --pgsql        Include Vite build, ephemeral PG17 migration roundtrip
                 (fresh + rollback --step=7 + migrate), and PG invariant suites
  --json         Emit pure JSON summary on stdout (progress sent to stderr)
  --strict       Fail instead of skipping if scripts/verify-*.mjs are absent
  --base <ref>   Optional git ref for Pint diff if working tree has no dirty PHP
  -h, --help     Show this help message
EOF
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --fast)
            RUN_FAST=1
            ;;
        --full)
            RUN_FAST=1
            RUN_FULL=1
            ;;
        --pgsql)
            RUN_FAST=1
            RUN_PGSQL=1
            ;;
        --json)
            JSON_MODE=1
            ;;
        --strict)
            STRICT_MODE=1
            ;;
        --base)
            shift
            if [ "$#" -eq 0 ]; then
                echo "Error: --base requires a git ref argument." >&2
                exit 2
            fi
            BASE_REF="$1"
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "Error: unknown option '$1'" >&2
            usage >&2
            exit 2
            ;;
    esac
    shift
done

WORK_TMP="$(mktemp -d "${TMPDIR:-/tmp}/openmes-agent-verify.XXXXXX")"
PG_DATA_DIR=""
PG_BIN_DIR=""

cleanup() {
    if [ -n "$PG_DATA_DIR" ] && [ -n "$PG_BIN_DIR" ] && [ -x "$PG_BIN_DIR/pg_ctl" ]; then
        "$PG_BIN_DIR/pg_ctl" -D "$PG_DATA_DIR" -m immediate stop >/dev/null 2>&1 || true
    fi
    rm -rf "$WORK_TMP"
}
trap cleanup EXIT INT TERM

RECORDS_FILE="$WORK_TMP/checks.tsv"
: > "$RECORDS_FILE"

PASSED_COUNT=0
FAILED_COUNT=0
SKIPPED_COUNT=0
VITE_BUILT=0

now_ms() {
    if command -v python3 >/dev/null 2>&1; then
        python3 -c 'import time; print(time.monotonic_ns() // 1_000_000)'
    else
        node -e 'process.stdout.write(String(Date.now()))'
    fi
}

calc_elapsed_ms() {
    local start_ms="$1"
    local end_ms="$2"
    if [ "$end_ms" -ge "$start_ms" ]; then
        printf '%d' $((end_ms - start_ms))
    else
        printf '0'
    fi
}

log_human() {
    if [ "$JSON_MODE" -eq 0 ]; then
        printf '%s\n' "$*"
    else
        printf '%s\n' "$*" >&2
    fi
}

sanitize_tsv_field() {
    printf '%s' "$1" | tr '\t\r\n' '   '
}

record_check() {
    local name="$1"
    local status="$2"
    local duration_ms="$3"
    local detail="$4"
    local log_tail="${5:-}"

    case "$status" in
        passed) PASSED_COUNT=$((PASSED_COUNT + 1)) ;;
        failed) FAILED_COUNT=$((FAILED_COUNT + 1)) ;;
        skipped) SKIPPED_COUNT=$((SKIPPED_COUNT + 1)) ;;
    esac

    printf '%s\t%s\t%s\t%s\t%s\n' \
        "$(sanitize_tsv_field "$name")" \
        "$(sanitize_tsv_field "$status")" \
        "$(sanitize_tsv_field "$duration_ms")" \
        "$(sanitize_tsv_field "$detail")" \
        "$(sanitize_tsv_field "$log_tail")" >> "$RECORDS_FILE"
}

run_check() {
    local name="$1"
    local description="$2"
    shift 2

    local log_file="$WORK_TMP/${name}.log"
    local start_ms end_ms elapsed_ms rc

    log_human "==> [${name}] ${description}"
    start_ms="$(now_ms)"

    set +e
    "$@" >"$log_file" 2>&1
    rc=$?
    set -e

    end_ms="$(now_ms)"
    elapsed_ms="$(calc_elapsed_ms "$start_ms" "$end_ms")"

    if [ "$rc" -eq 0 ]; then
        log_human "    PASS (${elapsed_ms}ms) - ${description}"
        record_check "$name" "passed" "$elapsed_ms" "$description" ""
        return 0
    fi

    local tail_snippet
    tail_snippet="$(tail -n 25 "$log_file" 2>/dev/null || true)"
    log_human "    FAIL (${elapsed_ms}ms, exit ${rc}) - ${description}"
    if [ "$JSON_MODE" -eq 0 ] && [ -n "$tail_snippet" ]; then
        printf '%s\n' "$tail_snippet" | sed 's/^/      | /'
    fi
    record_check "$name" "failed" "$elapsed_ms" "$description (exit ${rc})" "$log_file"
    return 1
}

run_optional_node_script() {
    local name="$1"
    local rel_script="$2"
    local description="$3"
    local abs_script="$ROOT/$rel_script"

    if [ -f "$abs_script" ]; then
        run_check "$name" "$description" bash -c "cd $(printf '%q' "$ROOT") && node $(printf '%q' "$rel_script")" || true
        return 0
    fi

    if [ "$STRICT_MODE" -eq 1 ]; then
        log_human "==> [${name}] ${description}"
        log_human "    FAIL - missing required script ${rel_script}"
        record_check "$name" "failed" "0" "Missing required script: ${rel_script}" ""
        return 0
    fi

    log_human "==> [${name}] ${description}"
    log_human "    SKIP - ${rel_script} not present yet"
    record_check "$name" "skipped" "0" "${rel_script} not present yet (pass --strict to fail)" ""
}

check_pint() {
    local log_file="$WORK_TMP/pint.log"
    local start_ms end_ms elapsed_ms rc
    start_ms="$(now_ms)"

    if [ ! -f "$ROOT/backend/pint.json" ]; then
        record_check "pint" "failed" "0" "backend/pint.json not found" ""
        log_human "==> [pint] FAIL - backend/pint.json not found"
        return 0
    fi

    if ! (cd "$ROOT/backend" && php -r 'json_decode(file_get_contents("pint.json"), true, 512, JSON_THROW_ON_ERROR);') >"$log_file" 2>&1; then
        end_ms="$(now_ms)"
        elapsed_ms="$(calc_elapsed_ms "$start_ms" "$end_ms")"
        log_human "==> [pint] FAIL (${elapsed_ms}ms) - invalid backend/pint.json"
        record_check "pint" "failed" "$elapsed_ms" "Invalid backend/pint.json" "$log_file"
        return 0
    fi

    mapfile -t CHANGED_PHP < <(
        {
            git -C "$ROOT" diff --name-only --diff-filter=ACMR -- 'backend/*.php' 2>/dev/null || true
            git -C "$ROOT" diff --cached --name-only --diff-filter=ACMR -- 'backend/*.php' 2>/dev/null || true
            git -C "$ROOT" ls-files --others --exclude-standard -- 'backend/*.php' 2>/dev/null || true
        } | sed 's|^backend/||' | sort -u
    )

    if [ "${#CHANGED_PHP[@]}" -eq 0 ] && [ -n "$BASE_REF" ]; then
        mapfile -t CHANGED_PHP < <(
            git -C "$ROOT" diff --name-only --diff-filter=ACMR "${BASE_REF}...HEAD" -- 'backend/*.php' 2>/dev/null \
                | sed 's|^backend/||' | sort -u || true
        )
    fi

    local EXISTING_PHP=()
    for rel in "${CHANGED_PHP[@]}"; do
        [ -n "$rel" ] || continue
        if [ -f "$ROOT/backend/$rel" ]; then
            EXISTING_PHP+=("$rel")
        fi
    done

    if [ "${#EXISTING_PHP[@]}" -eq 0 ]; then
        end_ms="$(now_ms)"
        elapsed_ms="$(calc_elapsed_ms "$start_ms" "$end_ms")"
        log_human "==> [pint] PASS (${elapsed_ms}ms) - 0 changed PHP files (backend/pint.json valid)"
        record_check "pint" "passed" "$elapsed_ms" "0 changed PHP files; backend/pint.json valid" ""
        return 0
    fi

    log_human "==> [pint] Pint style check on ${#EXISTING_PHP[@]} changed PHP file(s)"
    set +e
    (cd "$ROOT/backend" && php -d memory_limit=512M vendor/bin/pint --test "${EXISTING_PHP[@]}") >"$log_file" 2>&1
    rc=$?
    set -e

    end_ms="$(now_ms)"
    elapsed_ms="$(calc_elapsed_ms "$start_ms" "$end_ms")"
    if [ "$rc" -eq 0 ]; then
        log_human "    PASS (${elapsed_ms}ms) - ${#EXISTING_PHP[@]} changed PHP file(s) conform to backend/pint.json"
        record_check "pint" "passed" "$elapsed_ms" "Checked ${#EXISTING_PHP[@]} changed PHP file(s)" ""
    else
        local err_tail
        err_tail="$(tail -n 25 "$log_file" 2>/dev/null || true)"
        log_human "    FAIL (${elapsed_ms}ms, exit ${rc}) - Pint style violations"
        if [ "$JSON_MODE" -eq 0 ] && [ -n "$err_tail" ]; then
            printf '%s\n' "$err_tail" | sed 's/^/      | /'
        fi
        record_check "pint" "failed" "$elapsed_ms" "Pint failed on ${#EXISTING_PHP[@]} changed PHP file(s)" "$log_file"
    fi
}

ensure_vite_build() {
    if [ "$VITE_BUILT" -eq 1 ]; then
        return 0
    fi
    if run_check "vite_build" "Build backend Vite assets (npm run build)" bash -c "cd $(printf '%q' "$ROOT/backend") && npm run build"; then
        VITE_BUILT=1
        return 0
    fi
    return 1
}

find_pg17_bin_dir() {
    if [ -x "/usr/lib/postgresql/17/bin/initdb" ] && [ -x "/usr/lib/postgresql/17/bin/pg_ctl" ]; then
        printf '/usr/lib/postgresql/17/bin'
        return 0
    fi
    if command -v initdb >/dev/null 2>&1 && command -v pg_ctl >/dev/null 2>&1; then
        local initdb_path
        initdb_path="$(command -v initdb)"
        if "$initdb_path" --version 2>/dev/null | grep -qE ' 17\.'; then
            dirname "$initdb_path"
            return 0
        fi
    fi
    return 1
}

run_pgsql_checks() {
    if ! php -m 2>/dev/null | grep -qi '^pdo_pgsql$'; then
        log_human "==> [pgsql17_migrations] FAIL - PHP pdo_pgsql extension not loaded"
        record_check "pgsql17_migrations" "failed" "0" "PHP pdo_pgsql extension not loaded" ""
        record_check "pgsql17_invariants" "skipped" "0" "Skipped because pdo_pgsql extension is missing" ""
        return 0
    fi

    if ! PG_BIN_DIR="$(find_pg17_bin_dir)"; then
        log_human "==> [pgsql17_migrations] FAIL - PostgreSQL 17 binaries (initdb/pg_ctl) not found"
        record_check "pgsql17_migrations" "failed" "0" "PostgreSQL 17 binaries not found" ""
        record_check "pgsql17_invariants" "skipped" "0" "Skipped because PostgreSQL 17 binaries are missing" ""
        return 0
    fi

    if [ "$(id -u)" -eq 0 ]; then
        log_human "==> [pgsql17_migrations] FAIL - ephemeral initdb cannot run as root"
        record_check "pgsql17_migrations" "failed" "0" "Ephemeral initdb cannot run as root user" ""
        record_check "pgsql17_invariants" "skipped" "0" "Skipped because ephemeral PostgreSQL 17 failed to initialize" ""
        return 0
    fi

    if ! ensure_vite_build; then
        record_check "pgsql17_migrations" "skipped" "0" "Skipped because vite_build failed" ""
        record_check "pgsql17_invariants" "skipped" "0" "Skipped because vite_build failed" ""
        return 0
    fi

    PG_DATA_DIR="$WORK_TMP/pgdata"
    local pg_sock_dir="$WORK_TMP/pgsock"
    local pg_log="$WORK_TMP/pg.log"
    local pg_port
    mkdir -p "$PG_DATA_DIR" "$pg_sock_dir"
    pg_port="$(node -e 'const net=require("net");const s=net.createServer();s.listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close();});')"

    local pg_boot_log="$WORK_TMP/pg_boot.log"
    if ! {
        "$PG_BIN_DIR/initdb" -D "$PG_DATA_DIR" -U openmes --auth=trust -E UTF8 --locale=C.UTF-8
        "$PG_BIN_DIR/pg_ctl" -D "$PG_DATA_DIR" -l "$pg_log" -o "-p $pg_port -k $pg_sock_dir -c listen_addresses=127.0.0.1" start
        "$PG_BIN_DIR/createdb" -h 127.0.0.1 -p "$pg_port" -U openmes openmes_test
    } >"$pg_boot_log" 2>&1; then
        cat "$pg_log" >>"$pg_boot_log" 2>/dev/null || true
        log_human "==> [pgsql17_migrations] FAIL - could not start ephemeral PostgreSQL 17"
        record_check "pgsql17_migrations" "failed" "0" "Could not start ephemeral PostgreSQL 17" "$pg_boot_log"
        record_check "pgsql17_invariants" "skipped" "0" "Skipped because ephemeral PostgreSQL 17 failed to start" ""
        return 0
    fi

    export APP_ENV=testing
    export DB_CONNECTION=pgsql
    export DB_HOST=127.0.0.1
    export DB_PORT="$pg_port"
    export DB_DATABASE=openmes_test
    export DB_USERNAME=openmes
    export DB_PASSWORD=""
    export REVERB_APP_ID="${REVERB_APP_ID:-openmes}"
    export REVERB_APP_KEY="${REVERB_APP_KEY:-openmeskey}"
    export REVERB_APP_SECRET="${REVERB_APP_SECRET:-openmessecret}"
    export REVERB_HOST="${REVERB_HOST:-reverb}"

    if run_check "pgsql17_migrations" "PG17 migration roundtrip (migrate:fresh + rollback --step=7 + migrate)" bash -c "
        set -euo pipefail
        cd $(printf '%q' "$ROOT/backend")
        php artisan config:clear >/dev/null
        php artisan migrate:fresh --force --env=testing
        php artisan migrate:rollback --step=7 --force --env=testing
        php artisan migrate --force --env=testing
    "; then
        run_check "pgsql17_invariants" "PG17 core invariant & dialect PHPUnit suites (9 suites)" bash -c "
            set -euo pipefail
            cd $(printf '%q' "$ROOT/backend")
            php -d memory_limit=1G vendor/bin/phpunit \
                tests/Feature/Runtime/RuntimeAndDialectHardeningTest.php \
                tests/Feature/Import/DryRunImportTest.php \
                tests/Feature/WorkOrder/WorkOrderStateMachineInvariantTest.php \
                tests/Feature/Warehouse/InventoryConservationInvariantTest.php \
                tests/Feature/Traceability/LotLifecycleAndDagInvariantTest.php \
                tests/Feature/Production/ExecutionQualityPalletGateTest.php \
                tests/Feature/Schedule/FiniteScheduleLinearizationTest.php \
                tests/Feature/Sync/SyncAndOutboxProtocolTest.php \
                tests/Feature/Auth/SecurityAndTenantIsolationMatrixTest.php \
                --stop-on-failure --no-progress
        " || true
    else
        record_check "pgsql17_invariants" "skipped" "0" "Skipped because pgsql17_migrations failed" ""
    fi
}

SUITE_START_MS="$(now_ms)"

if [ "$RUN_FAST" -eq 1 ]; then
    check_pint
    run_optional_node_script "zh_i18n" "scripts/verify-zh-i18n.mjs" "Verify zh-CN translation strictness & parity"
    run_optional_node_script "api_contracts" "scripts/verify-api-contracts.mjs" "Verify backend/frontend/mobile API contracts"
    run_check "opcua_gateway" "Run OPC UA gateway tests (node --test index.test.js)" bash -c "cd $(printf '%q' "$ROOT/opcua-gateway") && npm test" || true
    run_check "vitest" "Run backend Vitest suite (npm test)" bash -c "cd $(printf '%q' "$ROOT/backend") && npm test" || true
fi

if [ "$RUN_FULL" -eq 1 ]; then
    if ensure_vite_build; then
        run_check "phpunit_sqlite" "Run full SQLite PHPUnit suite (--stop-on-failure)" bash -c "
            set -euo pipefail
            cd $(printf '%q' "$ROOT/backend")
            export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=':memory:'
            export REVERB_APP_ID=openmes REVERB_APP_KEY=openmeskey REVERB_APP_SECRET=openmessecret REVERB_HOST=reverb
            php artisan config:clear >/dev/null
            php -d memory_limit=1G vendor/bin/phpunit --stop-on-failure --no-progress
        " || true
    else
        record_check "phpunit_sqlite" "skipped" "0" "Skipped because vite_build failed" ""
    fi
fi

if [ "$RUN_PGSQL" -eq 1 ]; then
    run_pgsql_checks
fi

SUITE_END_MS="$(now_ms)"
SUITE_DURATION_MS="$(calc_elapsed_ms "$SUITE_START_MS" "$SUITE_END_MS")"

MODE_LABEL="fast"
if [ "$RUN_FULL" -eq 1 ] && [ "$RUN_PGSQL" -eq 1 ]; then
    MODE_LABEL="full+pgsql"
elif [ "$RUN_FULL" -eq 1 ]; then
    MODE_LABEL="full"
elif [ "$RUN_PGSQL" -eq 1 ]; then
    MODE_LABEL="fast+pgsql"
fi

OVERALL_STATUS="pass"
if [ "$FAILED_COUNT" -gt 0 ]; then
    OVERALL_STATUS="fail"
fi

if [ "$JSON_MODE" -eq 1 ]; then
    node -e '
        const fs = require("node:fs");
        const lines = fs.readFileSync(process.argv[1], "utf8").split("\n").filter(Boolean);
        const checks = lines.map((line) => {
            const [name, status, durationMs, detail, logPath] = line.split("\t");
            const item = {
                name,
                status,
                duration_ms: Number(durationMs || 0),
                detail: detail || "",
            };
            if (logPath && fs.existsSync(logPath)) {
                const raw = fs.readFileSync(logPath, "utf8").trimEnd();
                if (raw) {
                    item.error_tail = raw.split("\n").slice(-25).join("\n");
                }
            }
            return item;
        });
        const payload = {
            status: process.argv[2],
            mode: process.argv[3],
            duration_ms: Number(process.argv[4] || 0),
            summary: {
                passed: Number(process.argv[5] || 0),
                failed: Number(process.argv[6] || 0),
                skipped: Number(process.argv[7] || 0),
                total: checks.length,
            },
            checks,
        };
        process.stdout.write(JSON.stringify(payload, null, 2) + "\n");
    ' "$RECORDS_FILE" "$OVERALL_STATUS" "$MODE_LABEL" "$SUITE_DURATION_MS" "$PASSED_COUNT" "$FAILED_COUNT" "$SKIPPED_COUNT"
else
    printf '\n'
    printf 'OpenMES Verification Summary (%s, %sms)\n' "$MODE_LABEL" "$SUITE_DURATION_MS"
    printf '%s\n' '============================================================'
    while IFS=$'\t' read -r name status duration_ms detail _log; do
        [ -n "$name" ] || continue
        printf '  [%-7s] %-20s %6sms  %s\n' "${status^^}" "$name" "$duration_ms" "$detail"
    done < "$RECORDS_FILE"
    printf '%s\n' '------------------------------------------------------------'
    printf '  Passed: %d | Failed: %d | Skipped: %d | Status: %s\n' \
        "$PASSED_COUNT" "$FAILED_COUNT" "$SKIPPED_COUNT" "${OVERALL_STATUS^^}"
fi

if [ "$FAILED_COUNT" -gt 0 ]; then
    exit 1
fi
exit 0
