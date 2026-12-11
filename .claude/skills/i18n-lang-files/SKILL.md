---
name: i18n-lang-files
description: Managing Chinese-only (zh-CN) UI copy and translation catalogs across backend/lang/zh-CN.json and mobile/lang/zh-CN.json. Use when adding shared UI strings, resolving merge conflicts in lang JSON files, or verifying zh-CN strictness and backend/mobile parity via scripts/verify-zh-i18n.mjs.
---

# Translation Files (`zh-CN` Policy & Parity)

OpenMES-zh defaults to Simplified Chinese (`zh-CN`) across both backend (`config('app.locale') = 'zh-CN'`) and mobile (`mobile/lib/i18n.ts`).

## Language Policy: Chinese-Only (`zh-CN`) Reality

- **MES v2 SPA & BFF (`backend/resources/js/mes/**`, `backend/app/Http/Controllers/Api/Mes/**`)**: UI labels, buttons, statuses, and domain/validation error messages are authored directly in **Simplified Chinese (`zh-CN`)**. **Never** back-translate MES v2 Chinese UI or errors into English or Polish.
- **Shared translation catalog (`backend/lang/zh-CN.json` <-> `mobile/lang/zh-CN.json`)**: Used by Laravel `__()` (legacy Inertia/Blade views and shared domain errors) and Expo mobile `i18next` `t()`. Framework strings live in `backend/lang/zh-CN/{auth,pagination,passwords,validation}.php`.
- **Legacy locale files (`en.json`, `pl.json`, `de.json`, `tr.json`, `vi.json`)**: When present, keep them valid strict JSON (parseable, no trailing commas), **without** blocking PRs or verification gates on untranslated legacy English or Polish keys.

## Trailing commas are not an option

The first instinct on seeing JSON merge conflicts is "make every line end with a comma so the last line is never special". **That cannot work.** These are strict `.json` files read by `json_decode` / `JSON.parse`; a trailing comma before `}` is a syntax error that silently breaks the translation catalog at runtime. Do not add trailing commas, and do not convert these files to `.jsonc` or `.php` arrays.

## Why every merge conflicts

New keys are commonly appended at the end of the file, so concurrent branches touch the same final line whose comma changes.

Two ways to reduce conflicts:

1. **Append new keys in one contiguous block at the end.** This keeps conflicts confined to a single hunk that `resolve-lang-conflict.py` resolves deterministically.
2. **Sort files alphabetically only as a deliberate team-wide step**, since a full-file reorder conflicts with every branch currently in flight.

## Resolving a conflict

Never hand-edit `<<<<<<<` markers, and never take a plain text-level "union of both sides". A text union gets two cases wrong:

- a key **deliberately deleted** on one side is silently resurrected by the other side still having it,
- a key **added on both sides** ends up duplicated, and `json_decode` / `JSON.parse` keeps only the last occurrence — silently dropping the other translation.

Use the three-stage JSON merge helper for `backend/lang/*.json`:

```bash
# From the repository root while conflicted: pass explicit file paths to avoid legacy en/pl checks
python3 .claude/skills/i18n-lang-files/resolve-lang-conflict.py --check backend/lang/zh-CN.json
python3 .claude/skills/i18n-lang-files/resolve-lang-conflict.py backend/lang/zh-CN.json
git add backend/lang/zh-CN.json
```

`resolve-lang-conflict.py` merges git's `base`/`ours`/`theirs` stages per key, catches duplicate keys, preserves intentional deletions, and refuses to guess when both sides modified the same key differently. (Note: running it with no arguments while both `en.json` and `pl.json` are conflicted triggers its legacy `en`/`pl` parity check — pass `backend/lang/zh-CN.json` explicitly and rely on `scripts/verify-zh-i18n.mjs` as the authoritative `zh-CN` gate.)

After updating `backend/lang/zh-CN.json`, sync `mobile/lang/zh-CN.json` so every backend `zh-CN` key and translation is reflected in mobile, keeping any mobile-specific keys intact.

## Adding or updating a string

- **MES v2 React SPA / BFF endpoints:** Write clear, idiomatic Simplified Chinese (`zh-CN`) directly. Do not introduce English/Polish fallback strings for MES v2 UI or error responses.
- **Shared `__()` / `t()` catalog strings:**
  - Check whether the key already exists (`grep -n '"Your key"' backend/lang/zh-CN.json`) before adding near-duplicates.
  - Preserve `:name` placeholders (e.g. `"Cancel work order :order?": "确定取消工单 :order 吗？"`).
  - Update **both** `backend/lang/zh-CN.json` and `mobile/lang/zh-CN.json` in the same change.
- **Optional modules:** Ship module-owned strings inside the module's own namespace (`lang/<locale>/messages.php` or `modules/<Name>/lang/*.json`) rather than core `zh-CN.json`.

## Verifying

Run the automated Layer 3 verification script (also invoked by `./scripts/agent-verify.sh`):

```bash
node scripts/verify-zh-i18n.mjs
```

Quick manual inspection for strict JSON, duplicate keys, and `backend/lang/zh-CN.json` <-> `mobile/lang/zh-CN.json` parity:

```bash
python3 - <<'PY'
import glob, json
from collections import Counter

for path in sorted(glob.glob('backend/lang/*.json') + glob.glob('mobile/lang/*.json')):
    pairs = json.loads(open(path, encoding='utf-8').read(), object_pairs_hook=list)
    dupes = [k for k, c in Counter(k for k, _ in pairs).items() if c > 1]
    assert not dupes, f'{path} has duplicate keys: {dupes[:5]}'

b_zh = json.load(open('backend/lang/zh-CN.json', encoding='utf-8'))
m_zh = json.load(open('mobile/lang/zh-CN.json', encoding='utf-8'))
missing_in_mobile = sorted(set(b_zh) - set(m_zh))
mismatched = sorted(k for k in set(b_zh) & set(m_zh) if b_zh[k] != m_zh[k])
print('backend zh-CN:', len(b_zh), '| mobile zh-CN:', len(m_zh))
print('missing in mobile:', len(missing_in_mobile), missing_in_mobile[:10])
print('value mismatches:', len(mismatched), mismatched[:10])
PY
```

All `lang/*.json` files must parse cleanly with zero duplicate keys, and `backend/lang/zh-CN.json` keys/values must align with `mobile/lang/zh-CN.json` without blocking on untranslated legacy keys in `en.json` or `pl.json`.
