---
name: maintain-verification-skill
description: Periodic anti-drift maintenance protocol for the OpenMES-zh verification pyramid. Audits CLAUDE.md and .claude/skills/ against actual repo paths, counts, and commands, checks and tightens CodebaseInvariantsTest ratchet baselines, enforces skipped <= 3 and zero assertTrue(true) placeholders, and verifies zh-CN i18n, API contracts, and PostgreSQL 17 migration roundtrips stay green.
---

# Maintain Verification System (Anti-Drift Protocol)

Verification harnesses decay silently: test counts change, docs keep stale branch names or paths, ratchet ceilings stay too loose after refactors, and skipped or placeholder tests sneak back in. Run this maintenance audit after multi-worker waves, major feature merges, release prep, or any edit to `CLAUDE.md` / `.claude/skills/*`.

---

## Step 1 — Audit `CLAUDE.md` & `.claude/skills/` Against Reality

Confirm that every documented path, command, branch rule, and count matches the live repository:

```bash
# 1. Verify documented verification entry points exist
ls -la scripts/agent-verify.sh scripts/verify-zh-i18n.mjs scripts/verify-api-contracts.mjs

# 2. Verify actual Playwright E2E spec count (must match openmes-testing SKILL.md)
find tests/e2e -name '*.spec.ts' | sort && find tests/e2e -name '*.spec.ts' | wc -l

# 3. Verify actual Vitest test file & test counts
cd backend && npm test

# 4. Verify opcua-gateway tests
node --test opcua-gateway/index.test.js

# 5. Check governance docs for stale branch/excuse drift or internal company leakage
grep -rnE "targets? develop|from develop|assertSee.*fail" CLAUDE.md .claude/skills/ --exclude-dir=maintain-verification-skill || echo "clean"
```

Checklist:
- [ ] `CLAUDE.md` targets `main` (not `develop`) and contains **zero** internal company domains, paths, or credentials.
- [ ] `CLAUDE.md` and `.claude/skills/openmes-testing/SKILL.md` contain **zero** legacy `assertSee` failure excuses — 100% pass rate is required.
- [ ] E2E spec counts in `.claude/skills/openmes-testing/SKILL.md` (currently **36** `.spec.ts` files) and `references/coverage-map.md` match `find tests/e2e -name '*.spec.ts'`.
- [ ] Every script, Composer/npm command, Artisan command, and directory path cited in `CLAUDE.md` and `.claude/skills/*/SKILL.md` exists and executes cleanly.

---

## Step 2 — Check & Tighten Ratchet Baselines

Ratchets move in **one direction only: downward**. Never raise a ceiling to accommodate new tech debt; whenever cleanup reduces an offender count, lower the baseline in `CodebaseInvariantsTest` immediately.

### 2.1 `CodebaseInvariantsTest` (Static & Architectural Ratchets)

Run `backend/tests/Unit/Architecture/CodebaseInvariantsTest.php` directly:

```bash
cd backend && php -d memory_limit=1G vendor/bin/phpunit tests/Unit/Architecture/CodebaseInvariantsTest.php
```

Current ratchet constants in `CodebaseInvariantsTest`:
- `INLINE_VALIDATION_MAX_FILES = 102`
- `INLINE_VALIDATION_MAX_OCCURRENCES = 216`

Inspect inline controller validation count (to see if the Form Request ratchet can be tightened):

```bash
grep -rnE '\$request->validate\s*\(|Validator::make\s*\(|\$this->validate\s*\(' backend/app/Http/Controllers/ | wc -l
```

If controllers were converted to `FormRequest` classes since the last audit, update `INLINE_VALIDATION_MAX_FILES` and `INLINE_VALIDATION_MAX_OCCURRENCES` inside `backend/tests/Unit/Architecture/CodebaseInvariantsTest.php` down to the new observed counts. Also verify all 5 invariant tests pass (`env()` ban in `app/`, `SoftDeletesWithAudit` <-> `SoftDeleteRegistry::MODELS` parity, `ShapeRegistry` <-> `CollectionBroadcaster` parity, zero `dangerouslySetInnerHTML` in production JS, and inline-validation ratchet).

### 2.2 Skipped Tests Ceiling (`<= 3` on SQLite, `<= 2` on PG17)

Audit all `markTestSkipped` call sites:

```bash
grep -rn "markTestSkipped" backend/tests/
```

Expected baseline in a bare-core repository checkout:
- **SQLite (`:memory:`):** at most **3 skipped tests** (`DryRunImportTest` PostgreSQL transaction-abort test + 2 `worker_skills` optional-module tests in `SettingsConfigurationImportTest`; `RequiresNoModules` and `DockerComposeAppKeyTest` only skip if an optional module is installed or `docker-compose.yml` is absent).
- **PostgreSQL 17:** at most **2 skipped tests** (`DryRunImportTest` executes on PG17, leaving only the 2 optional-module tests).

Action on drift: if skipped tests exceed `3` on SQLite (or `2` on PG17), either make the test runnable without skipping or remove/fix the broken environment assumption.

### 2.3 Zero `assertTrue(true)` Placeholders (`0`)

Audit all placeholder assertions:

```bash
grep -rn "assertTrue(true)" backend/tests/
```

Target baseline: **0 `assertTrue(true)` placeholders**.
- Replace `ExampleTest` or silent `catch (...) { $this->assertTrue(true); }` blocks with `$this->expectException(...)` or explicit assertions on side effects, response codes, or DB state.
- If a test only documents a guard that cannot be exercised, either construct a minimal harness that exercises it or delete the dead test rather than keeping a no-op assertion.

---

## Step 3 — Verify Chinese-Only (`zh-CN`) i18n & API Contracts

```bash
# Enforce zh-CN strictness and backend/mobile zh-CN.json parity (legacy JSON valid)
node scripts/verify-zh-i18n.mjs

# Enforce /api/mes/v1/* routes <-> controller <-> docs/mes-v2-api-contract.md parity
node scripts/verify-api-contracts.mjs
```

Checklist:
- [ ] `backend/lang/zh-CN.json` and `mobile/lang/zh-CN.json` parse strictly (no trailing commas, no duplicate keys) and maintain key parity.
- [ ] Legacy locale JSON files (`en.json`, `pl.json`, `de.json`, `tr.json`, `vi.json`) parse cleanly as valid JSON without blocking on untranslated legacy English/Polish keys.
- [ ] No MES v2 Chinese UI or error messages have been back-translated into English or Polish.
- [ ] `docs/mes-v2-api-contract.md` and `backend/routes/mes-api-*.php` have zero undocumented or orphaned endpoints.

---

## Step 4 — Verify Dual-DB & PG17 Migration Roundtrip

Run the full unified harness with both SQLite and PostgreSQL 17 enabled:

```bash
./scripts/agent-verify.sh --full --pgsql --strict
```

Verify that all of the following succeed after the final edit:
1. `./vendor/bin/pint --test` clean on changed PHP files (`backend/pint.json` valid).
2. `verify-zh-i18n.mjs` and `verify-api-contracts.mjs` green.
3. `CodebaseInvariantsTest` green (ratchets respected).
4. `opcua-gateway` tests and Vitest (`cd backend && npm test`) 100% PASS.
5. SQLite full PHPUnit suite 100% PASS with skipped `<= 3`.
6. Ephemeral PostgreSQL 17 migration roundtrip (`migrate:fresh` -> `migrate:rollback --step=7` -> `migrate`) exits `0` with `0` pending migrations, and PG17 invariant/dialect suites 100% PASS with skipped `<= 2`.

---

## Step 5 — Maintenance Sign-Off Record

When closing a maintenance pass, record the observed baseline snapshot:

- `verify-zh-i18n.mjs`: PASS (`backend/lang/zh-CN.json` keys: `<N>`, `mobile/lang/zh-CN.json` keys: `<M>`)
- `verify-api-contracts.mjs`: PASS
- `CodebaseInvariantsTest`: PASS (inline-validate ratchet ceiling: `<K>`, `assertTrue(true)` count: `<0>`, `markTestSkipped` hits: `<S>`)
- `Vitest`: PASS (`<F>` files, `<T>` tests)
- `PHPUnit (SQLite)`: PASS (`<T>` tests, `<A>` assertions, `<S>` skipped <= 3)
- `PHPUnit (PG17 + migration roundtrip)`: PASS (`<T>` tests, `<A>` assertions, `<S>` skipped <= 2)
- Governance files synced: list any updates applied to `CLAUDE.md` or `.claude/skills/*`.
