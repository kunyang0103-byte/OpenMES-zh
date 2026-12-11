---
name: create-verification-skill
description: Step-by-step protocol for turning every new feature or bug fix into machine-verifiable proof across the OpenMES-zh verification pyramid (4-dim BFF/Service tests, TransitionContract / DB constraints / TLA+ specs, API and zh-CN i18n contracts, dual-DB SQLite + PostgreSQL 17 checks, Pint, and reproducible PR/handoff proofs). Use whenever adding a feature, fixing a bug, or hardening an invariant.
---

# Create Verification Proof ("Review Proof, Not Code")

Inspired by Poteto's Verification Pyramid and Cursor's verification-first workflow: **do not ask a reviewer to trust manual inspection of a diff.** Every bug fix or feature must compile its correctness claims into repeatable, automated checks across Layers 1–6 and leave a reproducible machine proof in the PR or worker handoff.

## Core Rule: Red -> Green -> Proof

- **Bug fix:** First encode the failing scenario in an automated test (PHPUnit, Vitest, or Node) and observe it fail before applying the fix, then watch it pass.
- **Feature:** Encode the endpoint, service, state-machine, and UI invariants alongside the implementation so regression is mechanically impossible.
- **Language policy:** OpenMES-zh UI and MES v2 responses/errors are **Simplified Chinese (`zh-CN`)**. Assert Chinese user-facing messages where appropriate — never back-translate MES v2 UI or error strings into English or Polish.

---

## Step-by-Step Protocol

### (a) Encode 4-Dimensional BFF / Service / UI Tests

Every new or modified endpoint, domain service, or UI flow must cover all four dimensions in `backend/tests/` (and `backend/resources/js/` Vitest or `opcua-gateway/index.test.js` where touched):

1. **Dimension 1 — Happy Path & Contract Shape**
   - Assert exact HTTP status (`200` / `201`), `{ ok: true, data, meta? }` envelope for `/api/mes/v1/*`, database persistence, and expected `zh-CN` labels/messages.
   - Reference patterns: `backend/tests/Feature/Api/MesCoreBffTest.php`, `MesEngineeringBffTest.php`, `MesExecutionBffTest.php`, `MesWarehouseBffTest.php`.
2. **Dimension 2 — Validation (`422`) via Form Requests**
   - Reject missing, blank, zero/negative, over-quantity, malformed, or out-of-range fields via a dedicated `FormRequest` (never add inline `$request->validate()` in controllers).
   - Assert dot-notation validation errors (`errors.<field>`).
3. **Dimension 3 — Auth, Role & Tenant / Line Isolation (`401` / `403` / `404`)**
   - Unauthenticated guest receives `401 UNAUTHENTICATED` JSON (even with `Accept: text/html`, no `Location` redirect).
   - Wrong role, missing permission, or after-sales scope violation receives `403 FORBIDDEN`.
   - Cross-tenant or unassigned-line record access returns `404` / `403` per `docs/mes-v2-api-contract.md`.
   - Reference pattern: `backend/tests/Feature/Auth/SecurityAndTenantIsolationMatrixTest.php`.
4. **Dimension 4 — Concurrency, Replay, State Boundary & Edge Invariants**
   - **Idempotency & replay:** Same `Idempotency-Key` replays committed response; different payload with same key returns `409 IDEMPOTENCY_MISMATCH`; replay re-validates current actor/line permissions (`MesExecutionBffShippingTest`).
   - **Stale state & locking:** Test stale in-memory models against concurrent DB updates (`lockForUpdate()` inside `DB::transaction()`), `409 STALE_*` responses, and atomic rejection without partial side effects.
   - **Soft deletes:** Assert `assertSoftDeleted` (not `assertDatabaseMissing`) and verify partial-unique re-creation (`WHERE deleted_at IS NULL`).
   - **Frontend / Satellites:** Add or update Vitest component/state tests (`cd backend && npm test`, e.g. `backend/resources/js/mes/__tests__/`) or gateway tests (`node --test opcua-gateway/index.test.js`).
   - **No placeholders:** Never write `assertTrue(true)` placeholders or unjustified `markTestSkipped` calls.

### (b) Update/Verify TransitionContract, DB Constraints & TLA+ Spec (if Stateful or Concurrent)

Whenever a change introduces or modifies a lifecycle state machine, uniqueness invariant, ledger/conservation rule, DAG relationship, or multi-actor concurrent protocol:

1. **Enum State Machine (`TransitionContract`)**
   - Implement `App\Enums\Contracts\TransitionContract` (`canTransitionTo(self $target): bool`; reference: `App\Enums\WorkOrderStatus`).
   - Write an exhaustive **Cartesian transition matrix test** covering every `(from, to)` pair in `cases()`, plus terminal irreversibility (`REJECTED` / `CANCELLED`) and gated reopen rules (reference: `backend/tests/Feature/WorkOrder/WorkOrderStateMachineInvariantTest.php`).
2. **Database-Level Invariants (PostgreSQL 17 + SQLite compatibility)**
   - Encode status sets, non-negative precision, single-open-record rules, and cycle prevention in migrations (reference: `backend/database/migrations/2026_12_11_010000`–`050000`):
     - `CHECK` constraints (`DB::getDriverName() === 'pgsql'`) for enum status columns and numeric invariants.
     - Partial unique indexes (`WHERE deleted_at IS NULL`, `WHERE resumed_at IS NULL`, `WHERE closed_at IS NULL`, `WHERE unbound_at IS NULL`) enforced across both SQLite and PostgreSQL 17.
     - DB triggers for graph invariants (e.g. `prevent_serial_unit_containment_cycle`) and `collection_sync_seq` monotonicity.
   - Verify DB constraint enforcement directly in PHPUnit (expecting `QueryException` on bypass attempts).
3. **TLA+ Specification (for Stateful / Concurrent Protocols)**
   - If modifying multi-actor state transitions, distributed locking, outbox/sync watermarks, or inventory/rework protocols, update or create the corresponding TLA+ spec and run TLC model checking to prove safety (no illegal transitions, conservation holds, no cycles) and liveness/recovery (no deadlocked states).
   - Record the checked TLA+ module, invariant names, and zero-error TLC result in your proof block.

### (c) Verify API Contract & Chinese (`zh-CN`) i18n Parity

1. **API Contract Parity (`scripts/verify-api-contracts.mjs`)**
   - If adding, renaming, or changing any `/api/mes/v1/*` route, request schema, response shape, or error code, update `docs/mes-v2-api-contract.md` and `backend/routes/mes-api-*.php` in the same change.
   - Run:
     ```bash
     node scripts/verify-api-contracts.mjs
     ```
2. **Chinese-Only (`zh-CN`) i18n Parity (`scripts/verify-zh-i18n.mjs`)**
   - If adding or modifying `__('...')` / `t('...')` keys, update both `backend/lang/zh-CN.json` and `mobile/lang/zh-CN.json` per `.claude/skills/i18n-lang-files/SKILL.md`.
   - Ensure all `lang/*.json` files remain valid strict JSON (no trailing commas, no duplicate keys), without back-translating MES v2 Chinese UI/errors or blocking on untranslated legacy English/Polish keys.
   - Run:
     ```bash
     node scripts/verify-zh-i18n.mjs
     ```
3. **Registry & Sync Checks**
   - New synced columns belong in `backend/app/Sync/ShapeRegistry.php` (and `CollectionBroadcaster` if mapped).
   - New soft-deletable models belong in `App\Support\SoftDeleteRegistry::MODELS`.

### (d) Run Pint, Build Assets & Dual-DB Verification (`SQLite` + `PG17`)

Run these checks **after your final edit** (never report stale pre-edit test results):

```bash
# 1. Code style on modified PHP files (run inside backend/)
cd backend && ./vendor/bin/pint <modified-php-files>
cd backend && ./vendor/bin/pint --test <modified-php-files>

# 2. Build Vite manifest if frontend/Inertia assets or routes changed
cd backend && npm run build

# 3. Unified verification gate (Dual-DB: SQLite full suite + ephemeral PG17 roundtrip & 9 invariant suites)
./scripts/agent-verify.sh --full --pgsql --strict
# Or target PG17 invariants + fast gates only (quicker iteration):
./scripts/agent-verify.sh --pgsql
```

What `./scripts/agent-verify.sh --full --pgsql` proves:
- PHP formatting (`pint` on changed/base PHP files) & `CodebaseInvariantsTest` (`backend/tests/Unit/Architecture/CodebaseInvariantsTest.php`)
- `zh-CN` strictness & `backend/lang/zh-CN.json` <-> `mobile/lang/zh-CN.json` parity (`verify-zh-i18n.mjs`)
- `/api/mes/v1/*` API contract parity (`verify-api-contracts.mjs`)
- OPC UA gateway (`node --test opcua-gateway/index.test.js`) & frontend Vitest (`cd backend && npm test`)
- Full PHPUnit suite on SQLite `:memory:` (100% pass, skipped `<= 3`)
- Ephemeral PostgreSQL 17 migration roundtrip (`migrate:fresh`, `migrate:rollback --step=7`, `migrate`) + 9 PG17 core invariant/dialect suites (100% pass, skipped `<= 2`, executing PG-only checks like `DryRunImportTest` and DB `CHECK`/trigger constraints)

If the change touches UI navigation, operator/terminal/quality/shipping flows, or migrations over seeded state, also run the targeted Playwright E2E spec(s) (`npx playwright test <spec>`) per `.claude/skills/openmes-testing/SKILL.md`.

### (e) Leave a Reproducible Machine Proof in PR / Handoff

Every PR description or worker handoff summary must attach a **Verification Proof** block containing **only directly observed, post-final-edit outputs**:

```markdown
## Verification Proof

- **Static & Contracts:**
  - `cd backend && ./vendor/bin/pint --test <files>` -> PASS
  - `node scripts/verify-zh-i18n.mjs` -> PASS (backend/mobile zh-CN parity OK; legacy JSON valid)
  - `node scripts/verify-api-contracts.mjs` -> PASS
- **Unit & Invariants:**
  - `cd backend && npm test` -> PASS (<N> files, <M> tests)
  - `php -d memory_limit=1G vendor/bin/phpunit --filter=CodebaseInvariantsTest` -> PASS
  - (if applicable) `node --test opcua-gateway/index.test.js` -> PASS (<N> tests)
- **Dual-DB Gate (`./scripts/agent-verify.sh --full --pgsql --json`):**
  - SQLite `:memory:`: PASS (<N> tests, <A> assertions, <S> skipped)
  - PostgreSQL 17: PASS (migration roundtrip green; 9 PG17 suites: <N> tests, <A> assertions, <S> skipped)
- **Stateful / E2E Proofs (when applicable):**
  - TransitionContract / DB constraint test: `<TestClass>::<test_method>` -> PASS
  - TLA+ spec & TLC check (if stateful/concurrent): `<spec>.tla` -> 0 errors
  - Playwright E2E (if UI flow): `npx playwright test <spec>` -> PASS (video/screenshots attached)
- **Unverified / Residual Scope:** <explicitly state any unrun layer, e.g. Playwright E2E skipped without running stack>
```

Never extrapolate counts, omit failures, or claim a check passed if it was skipped or ran before the final edit.
