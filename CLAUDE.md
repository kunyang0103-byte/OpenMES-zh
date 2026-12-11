# OpenMES-zh — AI Assistant Guidelines

Project conventions for AI coding assistants (Claude Code, Codex, Copilot, Cursor, …).
Human-oriented docs live in [`docs/`](docs/index.md); contributor workflow in [`docs/CONTRIBUTING.md`](docs/CONTRIBUTING.md); OpenMES v2 SPA/BFF spec in [`docs/mes-v2-api-contract.md`](docs/mes-v2-api-contract.md).

## Stack

- **Backend:** Laravel 12 (`backend/`), PostgreSQL 17 (SQLite `:memory:` fast local test default; PG17 parity verified via `--pgsql` & CI), Octane/RoadRunner in Docker.
- **Frontend:** React 19 + Inertia.js (`backend/resources/js/Pages/`) and OpenMES v2 SPA (`backend/resources/js/mes/` at `/mes/*` with React Router 7 + Motion, served by `/api/mes/v1/*` JSON BFF), Tailwind CSS v4, Vite, Vitest.
- **Live sync:** Laravel Reverb (Pusher-protocol WebSockets) + TanStack DB (`backend/resources/js/lib/realtimeCollection.js`) — read-path sync; writes go through Laravel controllers.
- **Satellites & Infra:** Expo mobile app (`mobile/`, sharing `zh-CN.json`), OPC UA gateway (`opcua-gateway/`), desktop shell (`desktop/`), `docker-compose.yml` (postgres, backend, reverb, caddy + optional daemons).

## Commands

```bash
# Unified verification harness (Layer 6 — preferred pre-handoff gate)
./scripts/agent-verify.sh               # --fast (default): Pint, zh-CN i18n, API contracts, opcua-gateway, Vitest
./scripts/agent-verify.sh --full        # adds Vite build + full SQLite PHPUnit suite
./scripts/agent-verify.sh --pgsql       # adds Vite build + ephemeral PG17 migration roundtrip + 9 PG17 invariant suites
./scripts/agent-verify.sh --full --pgsql # full dual-DB verification (flags: --json, --strict, --base <ref>)

# Targeted Layer 3–5 checks (from repo root)
node scripts/verify-zh-i18n.mjs         # zh-CN strictness + backend/mobile zh-CN parity
node scripts/verify-api-contracts.mjs   # /api/mes/v1/* routes <-> docs/mes-v2-api-contract.md
node --test opcua-gateway/index.test.js # OPC UA gateway unit/outbox tests
npx playwright test                     # 36 E2E specs (see .claude/skills/openmes-testing/)

# Backend & Frontend (run inside backend/)
composer install                        # sync vendor & enable .githooks/pre-commit
./vendor/bin/pint <files>               # PSR/Laravel style (add --test to check without editing)
npm ci && npm run build                 # Vite manifest (required by Inertia feature tests)
npm test                                # Vitest suite (backend/resources/js/)
php -d memory_limit=1G vendor/bin/phpunit --stop-on-failure
php -d memory_limit=1G vendor/bin/phpunit --filter=CodebaseInvariantsTest
composer audit                          # security advisories

# Full stack
docker compose up -d
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d
```

## Governance by Poteto's Principle (Layers 1–6 Automated vs Layer 7 Judgment)

Following Poteto's Principle ("Review Proof, Not Code"), rules enforced deterministically by Layers 1–6 are **not** manually policed here — trust the gates and fix any failure they raise. Focus Layer 7 review and agent reasoning on domain correctness, concurrency, and UX tradeoffs.

| Layer | Enforced Automatically (Do Not Hand-Lint) | Verified By |
|---|---|---|
| **L1 DB & Schema** | Status `CHECK` constraints, partial unique indexes (`WHERE deleted_at IS NULL`, single open stop/rework, active parent component), recursive containment cycle trigger, `collection_sync_seq`, outbox/idempotency keys | PG17 migrations (`backend/database/migrations/`), PG17 CI |
| **L2 State & Locking** | `TransitionContract` state graphs (`App\Enums\Contracts\TransitionContract`), `SoftDeletesWithAudit` + `SoftDeleteRegistry::MODELS`, pessimistic row locks (`lockForUpdate()`) inside transactions | PHPUnit state-machine & invariant suites |
| **L3 Style & Contracts** | Code style, no `env()` in `app/`, no `dangerouslySetInnerHTML`, `SoftDeleteRegistry` & `ShapeRegistry` parity, Form Request ratchet (`CodebaseInvariantsTest`), `zh-CN` strictness & parity, `/api/mes/v1/*` contract parity | `./vendor/bin/pint`, `CodebaseInvariantsTest`, `verify-zh-i18n.mjs`, `verify-api-contracts.mjs` |
| **L4 Unit & 4-Dim Suites** | Frontend component/lib behavior, gateway outbox/backoff, backend 4-dim endpoint & service tests (happy path, 422, 401/403/404 tenant/line scope, concurrency/replay edges) | `cd backend && npm test`, `php artisan test`, `node --test opcua-gateway/index.test.js` |
| **L5 Dual-DB Parity** | SQLite vs PG17 query compatibility, `migrate:fresh` -> `rollback --step=7` -> `migrate` roundtrip, PG17 `CHECK`/trigger & transaction-abort behavior | `./scripts/agent-verify.sh --full --pgsql`, PG17 CI |
| **L6 Proof & E2E** | Unified pre-handoff run (`--fast` / `--full` / `--pgsql` / `--json`), `.githooks/pre-commit`, Playwright browser flows | `./scripts/agent-verify.sh`, `npx playwright test` |

### What Belongs in Layer 7 (Human & Agent Judgment)

1. **Domain invariants & conservation laws** — material/inventory conservation (`affects_global`), lot usability & expiry rules, scrap/rework/bad-part closed loops, traceability DAG integrity, separation of duties (self vs mutual vs quality signatures).
2. **State-machine & concurrency design** — choosing reversible vs irreversible terminal states, lock acquisition ordering to prevent deadlocks, idempotency payload digest scope, TLA+ modeling for stateful/concurrent protocols.
3. **Shop-floor UX & operator ergonomics** — MES v2 Five Zero-Jump Laws (`docs/mes-v2-api-contract.md`), actionable empty/disabled states (never silent blank tables), clear Simplified Chinese (`zh-CN`) operator feedback, Toast vs Flash vs `InlineAlert` choice.
4. **Scope, licensing & security boundaries** — dependency justification (prefer built-in Laravel/React), AGPL-3.0 compliance, zero secrets or internal company domains/paths in tracked files.

See [`.claude/skills/create-verification-skill/SKILL.md`](.claude/skills/create-verification-skill/SKILL.md) and [`.claude/skills/maintain-verification-skill/SKILL.md`](.claude/skills/maintain-verification-skill/SKILL.md) for creating and maintaining machine-verifiable proofs.

## Project Rules & Conventions

1. **Chinese-only UI (`zh-CN`) + clean code identifiers** — OpenMES-zh defaults to `zh-CN`. All UI copy, MES v2 screens, validation errors, labels, and seeded display text are **Simplified Chinese (`zh-CN`)**. Do **not** back-translate MES v2 Chinese UI or error messages into English or Polish. Code identifiers (PHP classes/methods/variables, DB columns, JSON keys, routes, enum values, commit prefixes) stay clean ASCII/English.
2. **Chinese i18n parity `[L3: verify-zh-i18n.mjs]`** — shared `__('...')` / `t('...')` catalog keys live in `backend/lang/zh-CN.json` and `mobile/lang/zh-CN.json` (plus `backend/lang/zh-CN/*.php`). Both `zh-CN.json` files must be strict JSON (no trailing commas, no duplicate keys) and maintain key parity. Legacy `en.json`/`pl.json`/`de.json`/`tr.json`/`vi.json` must remain valid JSON if present, without blocking on untranslated legacy keys. Resolve conflicts with [`.claude/skills/i18n-lang-files/SKILL.md`](.claude/skills/i18n-lang-files/SKILL.md), never hand-editing `<<<<<<<` markers.
3. **Form Requests for validation `[L3: CodebaseInvariantsTest ratchet]`** — never add new inline `$request->validate()` in controllers. Frontend validation is UX only; the backend Form Request is authoritative.
4. **Never rename migration filenames after merge `[L5: PG17 roundtrip]`** — the filename is the migration's identity; add a new migration to adjust schema.
5. **4-dimensional tests & 100% pass requirement `[L4/L5]`** — every new or changed endpoint/service must test: (a) happy path, (b) 422 validation, (c) auth/role/tenant/line isolation (401/403/404), (d) concurrency/idempotency/state-boundary edge cases. Use factories and `RefreshDatabase`. **All tests in PHPUnit, Vitest, and CI must pass 100%** — do not excuse or ignore failures.
6. **Cross-DB query safety `[L5]`** — Eloquent/Query Builder parameter binding only (no raw SQL with user input). Use cross-DB helpers (`whereContains`, `whereJsonTextContains`) instead of Postgres-only `ILIKE` so SQLite and PG17 behave identically.
7. **Soft deletes on every new CRUD entity `[L1/L3]`** — use `App\Models\Concerns\SoftDeletesWithAudit`, register in `App\Support\SoftDeleteRegistry::MODELS`, add `$table->softDeletes()` + nullable `deleted_by_id` FK (`nullOnDelete`), make unique indexes partial (`WHERE deleted_at IS NULL`), mirror cascades in `softDeleteCascades()`, and assert deletes with `assertSoftDeleted`.
8. **No new dependencies without justification & AGPL-3.0 `[L7]`** — prefer built-in Laravel/React capabilities; new packages must be latest stable, actively maintained, and license-compatible.

## Synced collections (live data)

- Collections are declared server-side in `backend/app/Sync/ShapeRegistry.php` (table + column allowlist + optional WHERE) and mapped in `CollectionBroadcaster`. The browser never queries Postgres directly.
- Initial snapshot comes from `GET /api/collections/{name}` (`CollectionController`); live deltas arrive via `CollectionChanged` broadcasts on private channels (`backend/routes/channels.php`) over Laravel Reverb into TanStack DB (`backend/resources/js/lib/realtimeCollection.js`).
- Adding a column to a synced table? Add it to the collection's `columns` allowlist too, or the UI will never see it.
- Frontend hooks (`lib/useSyncedShape.js`): `useLiveShape(name)` and `useSyncedShape(name)` return `{ data, isLoading }`; hot app-wide collections are shared via `LiveShapesProvider`. New pages use Sanctum SPA cookie auth, not tokens.

## Frontend conventions

- Legacy Inertia pages live in `backend/resources/js/Pages/...`; OpenMES v2 SPA pages live in `backend/resources/js/mes/...`. Do not add new Blade pages.
- Inertia CRUD uses `ResourceTable` + `ResourceForm`; custom forms only when those do not fit.
- `dangerouslySetInnerHTML` is banned `[L3: CodebaseInvariantsTest]`.
- **Write feedback `[L7 UX judgment]`**:
  - **Redirecting → Flash**: `->with('success'|'error'|'warning'|'info', …)` (rendered by `FlashToasts`).
  - **Staying on page (`fetch` / synced collection) → `useToast()`** (`@openmes/ui`; `Snackbar` on native). Never trigger `useToast()` across an Inertia navigation (the layout remounts and drops it).
  - **Scoped to one form/section → `InlineAlert`** (field-level 422s are printed by `ResourceForm`).

## Workflow

- **Branch from `main`; PRs target `main`.**
- **Pre-commit hook** (`.githooks/pre-commit`, enabled by `composer install`) runs Vitest + PHPUnit and blocks commits touching `modules/` or `backend/modules/`. Bypass once only in emergencies (`SKIP_TESTS=1 git commit`); `./scripts/agent-verify.sh --full --pgsql` and CI still gate integration.
- **Multi-agent parallel execution**: For multi-module or multi-slice tasks, actively spawn parallel subagents with non-overlapping file ownership (or parallel read-only subagents for research and Layer 7 review), then reconcile and run the verification gate from the main thread — see [`AGENTS.md`](AGENTS.md).
- Update `CHANGELOG.md` under `[Unreleased]` for user-visible changes.
- Versioning: PATCH = fixes/UI, MINOR = new feature, MAJOR = breaking change. Commits: imperative conventional prefixes (`feat:`, `fix:`, `i18n:`, `chore:`).

## Gotchas

- `php artisan test` / `phpunit` needs a Vite manifest for Inertia feature tests — run `cd backend && npm run build` first if you see `ViteException`.
- `TrustProxies(at: '*')` in `bootstrap/app.php` is required for HTTPS behind Caddy — do not remove it.
- Modules under `modules/` are deprecated in favor of core (enforced by `.githooks/pre-commit`).
