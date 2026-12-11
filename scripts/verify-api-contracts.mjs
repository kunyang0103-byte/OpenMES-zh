#!/usr/bin/env node
/**
 * Verifies API contracts across:
 *   1. `backend/resources/js/mes/` (MES v2 web frontend + station terminal callers)
 *   2. `mobile/api/*.ts` (Expo React Native API clients)
 * against authoritative Laravel routes from `php artisan route:list --json`.
 *
 * Usage (from repo root):
 *   node scripts/verify-api-contracts.mjs
 */

import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const SCRIPT_DIR = dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = resolve(SCRIPT_DIR, '..');
const BACKEND_DIR = resolve(REPO_ROOT, 'backend');
const MES_DIR = resolve(BACKEND_DIR, 'resources/js/mes');
const MOBILE_API_DIR = resolve(REPO_ROOT, 'mobile/api');
const TYPESCRIPT_PATH = resolve(BACKEND_DIR, 'node_modules/typescript/lib/typescript.js');

if (!existsSync(TYPESCRIPT_PATH)) {
    console.error(`Missing TypeScript parser at ${relative(REPO_ROOT, TYPESCRIPT_PATH)}. Run npm install in backend/.`);
    process.exit(1);
}

const require = createRequire(import.meta.url);
const ts = require(TYPESCRIPT_PATH);

const PARAM_SENTINEL = '__PARAM__';

/**
 * Explicit, endpoint-scoped allowlist for mobile API callers whose Laravel routes
 * do not exist in core `route:list --json` (when optional modules are disabled):
 *   - Retired packaging scan/EAN routes (`backend/routes/api.php:954`)
 *   - Module-boundary-extracted routes (`de11ed82` / `CommunityWithoutModulesTest`)
 *   - Optional Subiekt commercial ERP connector routes
 *
 * Active core endpoints in mixed files (`packaging.ts` pallets and
 * label-templates, `employeeActivities.ts`, `ops.ts`, `orgStructure.ts`,
 * `woExtras.ts`) are NOT exempted and remain strictly verified.
 */
const MOBILE_NON_CORE_ALLOWLIST = [
    // Retired in core (2026_05_23_234500_remove_packaging_from_modules_enabled, api.php:954)
    { file: 'packaging.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/packaging\/eans$/, reason: 'retired packaging EAN API (api.php:954)' },
    { file: 'packaging.ts', methods: ['DELETE'], pattern: /^\/api\/v1\/packaging\/eans\/__PARAM__$/, reason: 'retired packaging EAN API (api.php:954)' },
    { file: 'packaging.ts', methods: ['POST'], pattern: /^\/api\/v1\/packaging\/scan$/, reason: 'retired packaging scan API (api.php:954)' },
    { file: 'packaging.ts', methods: ['GET'], pattern: /^\/api\/v1\/packaging\/items$/, reason: 'retired packaging items API (api.php:954)' },
    { file: 'packaging.ts', methods: ['GET'], pattern: /^\/api\/v1\/packaging\/stats$/, reason: 'retired packaging stats API (api.php:954)' },
    { file: 'packaging.ts', methods: ['GET'], pattern: /^\/api\/v1\/packaging\/scan-logs$/, reason: 'retired packaging scan-logs API (api.php:954)' },

    // Extended plant administration & workforce modules extracted in commit de11ed82
    { file: 'areas.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/areas$/, reason: 'module boundary (de11ed82: ISA-95 structure)' },
    { file: 'areas.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/areas\/__PARAM__$/, reason: 'module boundary (de11ed82: ISA-95 structure)' },
    { file: 'sites.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/sites$/, reason: 'module boundary (de11ed82: ISA-95 structure)' },
    { file: 'sites.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/sites\/__PARAM__$/, reason: 'module boundary (de11ed82: ISA-95 structure)' },
    { file: 'orgStructure.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/factories$/, reason: 'module boundary (de11ed82: org structure)' },
    { file: 'orgStructure.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/factories\/__PARAM__$/, reason: 'module boundary (de11ed82: org structure)' },
    { file: 'orgStructure.ts', methods: ['POST'], pattern: /^\/api\/v1\/factories\/__PARAM__\/toggle-active$/, reason: 'module boundary (de11ed82: org structure)' },
    { file: 'orgStructure.ts', methods: ['GET'], pattern: /^\/api\/v1\/divisions$/, reason: 'module boundary (de11ed82: org structure)' },
    { file: 'orgStructure.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/factories\/__PARAM__\/divisions$/, reason: 'module boundary (de11ed82: org structure)' },
    { file: 'orgStructure.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/divisions\/__PARAM__$/, reason: 'module boundary (de11ed82: org structure)' },
    { file: 'orgStructure.ts', methods: ['POST'], pattern: /^\/api\/v1\/divisions\/__PARAM__\/toggle-active$/, reason: 'module boundary (de11ed82: org structure)' },

    { file: 'hr.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/(?:skills|wage-groups|crews|workers)$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'hr.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/(?:skills|wage-groups|crews|workers)\/__PARAM__$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'hr.ts', methods: ['POST'], pattern: /^\/api\/v1\/(?:wage-groups|crews)\/__PARAM__\/toggle-active$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'hr.ts', methods: ['GET'], pattern: /^\/api\/v1\/crews\/__PARAM__\/workers$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'hr.ts', methods: ['POST'], pattern: /^\/api\/v1\/workers\/__PARAM__\/skills$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'personnel.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/personnel-classes$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'personnel.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/personnel-classes\/__PARAM__$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'crewBreakWindows.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/crew-break-windows$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'crewBreakWindows.ts', methods: ['DELETE'], pattern: /^\/api\/v1\/crew-break-windows\/__PARAM__$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'workerAbsences.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/worker-absences$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'workerAbsences.ts', methods: ['DELETE'], pattern: /^\/api\/v1\/worker-absences\/__PARAM__$/, reason: 'module boundary (de11ed82: workforce)' },
    { file: 'employeeActivities.ts', methods: ['GET'], pattern: /^\/api\/v1\/workers\/__PARAM__\/(?:day-plan|month-plan)$/, reason: 'module boundary (de11ed82: workforce)' },

    { file: 'ops.ts', methods: ['GET', 'POST'], pattern: /^\/api\/v1\/anomaly-reasons$/, reason: 'module boundary (de11ed82 / CommunityWithoutModulesTest)' },
    { file: 'ops.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/anomaly-reasons\/__PARAM__$/, reason: 'module boundary (de11ed82 / CommunityWithoutModulesTest)' },
    { file: 'woExtras.ts', methods: ['GET'], pattern: /^\/api\/v1\/production-anomalies$/, reason: 'module boundary (de11ed82 / CommunityWithoutModulesTest)' },
    { file: 'woExtras.ts', methods: ['GET', 'PATCH', 'DELETE'], pattern: /^\/api\/v1\/production-anomalies\/__PARAM__$/, reason: 'module boundary (de11ed82 / CommunityWithoutModulesTest)' },
    { file: 'woExtras.ts', methods: ['POST'], pattern: /^\/api\/v1\/production-anomalies\/__PARAM__\/process$/, reason: 'module boundary (de11ed82 / CommunityWithoutModulesTest)' },
    { file: 'woExtras.ts', methods: ['POST'], pattern: /^\/api\/v1\/work-orders\/__PARAM__\/production-anomalies$/, reason: 'module boundary (de11ed82 / CommunityWithoutModulesTest)' },

    // Optional Subiekt commercial ERP module
    { file: 'subiekt.ts', methods: ['GET'], pattern: /^\/api\/v1\/subiekt\/(?:status|products|contractors|warehouses|stock)$/, reason: 'optional Subiekt ERP module' },
    { file: 'subiekt.ts', methods: ['POST'], pattern: /^\/api\/v1\/subiekt\/(?:connect|sync)$/, reason: 'optional Subiekt ERP module' },
];

function matchAllowlist(fileName, method, normalizedPath) {
    return MOBILE_NON_CORE_ALLOWLIST.find(
        (entry) => entry.file === fileName
            && entry.methods.includes(method)
            && entry.pattern.test(normalizedPath),
    );
}

function loadLaravelRoutes() {
    const raw = execFileSync('php', ['artisan', 'route:list', '--json'], {
        cwd: BACKEND_DIR,
        env: {
            ...process.env,
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: ':memory:',
        },
        maxBuffer: 25 * 1024 * 1024,
    }).toString('utf8');

    const routes = JSON.parse(raw);
    return routes
        .filter((r) => r.uri !== '{mesEntry}')
        .map((r) => ({
            uri: '/' + r.uri.replace(/^\/+/, ''),
            methods: new Set(r.method.split('|').map((m) => m.toUpperCase())),
            regex: compileLaravelUri(r.uri),
        }));
}

function compileLaravelUri(uri) {
    const normalized = '/' + uri.replace(/^\/+/, '');
    if (normalized === '/') return /^\/$/;
    const segments = normalized.split('/').slice(1);
    let pattern = '^';
    for (const seg of segments) {
        if (/^\{[^}]+\?\}$/.test(seg)) {
            pattern += '(?:/[^/]+)?';
        } else if (/^\{[^}]+\}$/.test(seg)) {
            pattern += '/[^/]+';
        } else {
            pattern += '/' + seg.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }
    }
    pattern += '$';
    return new RegExp(pattern);
}

function verifyAgainstRoutes(compiledRoutes, method, rawPath) {
    let clean = rawPath.split('?')[0];
    if (clean.length > 1 && clean.endsWith('/')) {
        clean = clean.replace(/\/+$/, '');
    }
    const matched = compiledRoutes.filter((r) => r.regex.test(clean));
    if (matched.length === 0) {
        return { ok: false, reason: 'no_route', availableMethods: [] };
    }
    const upper = method.toUpperCase();
    if (!matched.some((r) => r.methods.has(upper))) {
        const availableMethods = [...new Set(matched.flatMap((r) => [...r.methods]))].sort();
        return { ok: false, reason: 'method_mismatch', availableMethods };
    }
    return { ok: true, matchedUri: matched[0].uri };
}

function walkFiles(dir, predicate) {
    const out = [];
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        if (entry.name === '__tests__' || entry.name === 'node_modules') continue;
        const full = join(dir, entry.name);
        if (entry.isDirectory()) {
            out.push(...walkFiles(full, predicate));
        } else if (predicate(entry.name)) {
            out.push(full);
        }
    }
    return out.sort();
}

function parseSource(filePath) {
    const text = readFileSync(filePath, 'utf8');
    const kind = filePath.endsWith('.tsx')
        ? ts.ScriptKind.TSX
        : filePath.endsWith('.ts')
            ? ts.ScriptKind.TS
            : filePath.endsWith('.jsx')
                ? ts.ScriptKind.JSX
                : ts.ScriptKind.JS;
    return ts.createSourceFile(filePath, text, ts.ScriptTarget.Latest, true, kind);
}

function getLineNumber(sf, node) {
    return sf.getLineAndCharacterOfPosition(node.getStart(sf)).line + 1;
}

function getObjectProp(objLit, propName) {
    if (!objLit || !ts.isObjectLiteralExpression(objLit)) return undefined;
    for (const prop of objLit.properties) {
        if (ts.isPropertyAssignment(prop)) {
            const name = ts.isIdentifier(prop.name) || ts.isStringLiteral(prop.name) ? prop.name.text : null;
            if (name === propName) return prop.initializer;
        } else if (ts.isShorthandPropertyAssignment(prop) && prop.name.text === propName) {
            return prop.name;
        }
    }
    return undefined;
}

function cleanEvaluatedUrl(raw) {
    if (!raw) return null;
    let url = raw;
    if (url.startsWith(PARAM_SENTINEL + '/')) {
        url = url.slice(PARAM_SENTINEL.length);
    }
    const qIdx = url.indexOf('?');
    if (qIdx !== -1) {
        url = url.slice(0, qIdx);
    }
    return url;
}

function dedupeStrings(items) {
    return [...new Set(items)];
}

function dedupeStringsOrObjs(items) {
    const seenStr = new Set();
    const out = [];
    for (const item of items) {
        if (typeof item === 'string') {
            if (!seenStr.has(item)) {
                seenStr.add(item);
                out.push(item);
            }
        } else {
            out.push(item);
        }
    }
    return out;
}

// ── Mobile API Contract Verification ────────────────────────────────────────

function verifyMobileApis(compiledRoutes) {
    const files = walkFiles(MOBILE_API_DIR, (name) => name.endsWith('.ts'));
    const checked = [];
    const allowlisted = [];
    const errors = [];

    for (const filePath of files) {
        const fileName = relative(MOBILE_API_DIR, filePath);
        if (fileName === 'client.ts') continue;
        const sf = parseSource(filePath);

        const typeUnions = new Map();
        const fileVars = new Map();

        function collectDeclarations(node) {
            if (ts.isTypeAliasDeclaration(node)) {
                const values = [];
                function pull(typeNode) {
                    if (ts.isLiteralTypeNode(typeNode) && ts.isStringLiteral(typeNode.literal)) {
                        values.push(typeNode.literal.text);
                    } else if (ts.isUnionTypeNode(typeNode)) {
                        typeNode.types.forEach(pull);
                    } else if (
                        ts.isTypeReferenceNode(typeNode)
                        && ts.isIdentifier(typeNode.typeName)
                        && typeUnions.has(typeNode.typeName.text)
                    ) {
                        values.push(...typeUnions.get(typeNode.typeName.text));
                    }
                }
                pull(node.type);
                if (values.length > 0) typeUnions.set(node.name.text, values);
            }
            if (ts.isVariableDeclaration(node) && ts.isIdentifier(node.name) && node.initializer) {
                if (!fileVars.has(node.name.text)) fileVars.set(node.name.text, []);
                fileVars.get(node.name.text).push(node.initializer);
            }
            ts.forEachChild(node, collectDeclarations);
        }
        collectDeclarations(sf);

        function paramTypesInScope(callNode) {
            const map = new Map();
            let cur = callNode;
            while (cur) {
                if (ts.isFunctionLike(cur)) {
                    for (const param of cur.parameters) {
                        if (
                            ts.isIdentifier(param.name)
                            && param.type
                            && ts.isTypeReferenceNode(param.type)
                            && ts.isIdentifier(param.type.typeName)
                        ) {
                            const unionVals = typeUnions.get(param.type.typeName.text);
                            if (unionVals) map.set(param.name.text, unionVals);
                        }
                    }
                }
                cur = cur.parent;
            }
            return map;
        }

        function evalMobileExpr(node, paramTypes, visited = new Set()) {
            if (!node) return [PARAM_SENTINEL];
            if (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) return [node.text];
            if (ts.isParenthesizedExpression(node)) return evalMobileExpr(node.expression, paramTypes, visited);
            if (ts.isConditionalExpression(node)) {
                return [
                    ...evalMobileExpr(node.whenTrue, paramTypes, visited),
                    ...evalMobileExpr(node.whenFalse, paramTypes, visited),
                ];
            }
            if (ts.isBinaryExpression(node) && node.operatorToken.kind === ts.SyntaxKind.PlusToken) {
                const left = evalMobileExpr(node.left, paramTypes, visited);
                const right = evalMobileExpr(node.right, paramTypes, visited);
                const out = [];
                for (const l of left) for (const r of right) out.push(l + r);
                return out;
            }
            if (ts.isTemplateExpression(node)) {
                let acc = [node.head.text];
                for (const span of node.templateSpans) {
                    const vals = evalMobileExpr(span.expression, paramTypes, visited);
                    const next = [];
                    for (const a of acc) {
                        for (const v of vals) next.push(a + v + span.literal.text);
                    }
                    acc = next;
                }
                return acc;
            }
            if (ts.isIdentifier(node)) {
                if (paramTypes.has(node.text)) return paramTypes.get(node.text);
                if (fileVars.has(node.text) && !visited.has(node.text)) {
                    const nextVisited = new Set(visited);
                    nextVisited.add(node.text);
                    const out = [];
                    for (const init of fileVars.get(node.text)) {
                        out.push(...evalMobileExpr(init, paramTypes, nextVisited));
                    }
                    if (out.length > 0) return dedupeStrings(out);
                }
            }
            return [PARAM_SENTINEL];
        }

        const seenUrlBuilderNodes = new Set();

        function visit(node) {
            if (ts.isCallExpression(node) && ts.isPropertyAccessExpression(node.expression)) {
                const obj = node.expression.expression;
                const prop = node.expression.name.text;
                if (ts.isIdentifier(obj) && obj.text === 'api' && ['get', 'post', 'put', 'patch', 'delete'].includes(prop)) {
                    const method = prop.toUpperCase();
                    const arg0 = node.arguments[0];
                    seenUrlBuilderNodes.add(arg0);
                    const pTypes = paramTypesInScope(node);
                    const urls = dedupeStrings(evalMobileExpr(arg0, pTypes));

                    for (const raw of urls) {
                        const clean = cleanEvaluatedUrl(raw);
                        if (!clean || !clean.startsWith('/')) {
                            errors.push(`${relative(REPO_ROOT, filePath)}:${getLineNumber(sf, node)} unresolved URL in api.${prop}(): ${raw}`);
                            continue;
                        }
                        const res = verifyAgainstRoutes(compiledRoutes, method, clean);
                        if (res.ok) {
                            checked.push({ file: fileName, method, path: clean, matchedUri: res.matchedUri });
                        } else {
                            const allowed = matchAllowlist(fileName, method, clean);
                            if (allowed) {
                                allowlisted.push({ file: fileName, method, path: clean, reason: allowed.reason });
                            } else {
                                errors.push(
                                    `${relative(REPO_ROOT, filePath)}:${getLineNumber(sf, node)} ${method} ${clean} -> ${res.reason}`
                                    + (res.availableMethods.length ? ` (registered: ${res.availableMethods.join('|')})` : ''),
                                );
                            }
                        }
                    }
                }
            }

            if (
                (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node) || ts.isTemplateExpression(node))
                && !seenUrlBuilderNodes.has(node)
                && !ts.isCallExpression(node.parent)
            ) {
                const pTypes = paramTypesInScope(node);
                const candidates = evalMobileExpr(node, pTypes);
                for (const raw of candidates) {
                    const clean = cleanEvaluatedUrl(raw);
                    if (clean && /^\/api\/(?!collections\/)/.test(clean) && clean.length > 5) {
                        const res = verifyAgainstRoutes(compiledRoutes, 'GET', clean);
                        if (res.ok) {
                            checked.push({ file: fileName, method: 'GET', path: clean, matchedUri: res.matchedUri });
                        } else {
                            const allowed = matchAllowlist(fileName, 'GET', clean);
                            if (allowed) {
                                allowlisted.push({ file: fileName, method: 'GET', path: clean, reason: allowed.reason });
                            } else {
                                errors.push(
                                    `${relative(REPO_ROOT, filePath)}:${getLineNumber(sf, node)} URL ${clean} -> ${res.reason}`
                                    + (res.availableMethods.length ? ` (registered: ${res.availableMethods.join('|')})` : ''),
                                );
                            }
                        }
                    }
                }
            }

            ts.forEachChild(node, visit);
        }

        visit(sf);
    }

    return { filesScanned: files.length - 1, checked, allowlisted, errors };
}

// ── Backend MES v2 Frontend Verification ────────────────────────────────────

function verifyMesFrontend(compiledRoutes) {
    const files = walkFiles(MES_DIR, (name) => name.endsWith('.js') || name.endsWith('.jsx'));
    const checked = [];
    const errors = [];

    const SHARED_CONSTS = {
        MES_API: ['/api/mes/v1'],
        ENGINEERING_API: ['/api/mes/v1/engineering'],
        QUALITY_API: ['/api/mes/v1/quality'],
        stationRoot: ['/station-terminal'],
        inlineRoot: ['/station-terminal/inline'],
    };

    const parsedFiles = files.map((filePath) => ({
        filePath,
        relPath: relative(REPO_ROOT, filePath),
        sf: parseSource(filePath),
    }));

    const fileIndices = new Map();
    const crossFileJsxProps = new Map();

    function indexFile(fileEntry) {
        const { sf } = fileEntry;
        const scopes = new Map();
        const fnDefs = new Map();
        const fileLevelFns = new Map(); // fnName -> fnNode[] (for prop callbacks like `mutate` passed to child JSX components)
        const allCalls = new Map();
        const jsxProps = new Map();
        const objectFieldValues = new Map();
        const objectLiterals = [];

        function enclosingScope(node) {
            let cur = node;
            while (cur) {
                if (ts.isSourceFile(cur) || ts.isFunctionLike(cur)) return cur;
                cur = cur.parent;
            }
            return sf;
        }

        function ensureScope(s) {
            if (!scopes.has(s)) scopes.set(s, { vars: new Map() });
            if (!fnDefs.has(s)) fnDefs.set(s, new Map());
            return scopes.get(s);
        }

        function scan(node) {
            const sc = enclosingScope(node);
            const entry = ensureScope(sc);

            if (ts.isFunctionDeclaration(node) && node.name) {
                const parentScope = enclosingScope(node.parent);
                ensureScope(parentScope);
                fnDefs.get(parentScope).set(node.name.text, node);
                if (!fileLevelFns.has(node.name.text)) fileLevelFns.set(node.name.text, []);
                fileLevelFns.get(node.name.text).push(node);
            }
            if (ts.isVariableDeclaration(node) && ts.isIdentifier(node.name) && node.initializer) {
                const name = node.name.text;
                if (ts.isArrowFunction(node.initializer) || ts.isFunctionExpression(node.initializer)) {
                    fnDefs.get(sc).set(name, node.initializer);
                    if (!fileLevelFns.has(name)) fileLevelFns.set(name, []);
                    fileLevelFns.get(name).push(node.initializer);
                } else {
                    if (!entry.vars.has(name)) entry.vars.set(name, []);
                    entry.vars.get(name).push(node.initializer);
                }
            }
            if (
                ts.isBinaryExpression(node)
                && node.operatorToken.kind === ts.SyntaxKind.EqualsToken
                && ts.isIdentifier(node.left)
            ) {
                const name = node.left.text;
                if (!entry.vars.has(name)) entry.vars.set(name, []);
                entry.vars.get(name).push(node.right);
            }
            if (ts.isCallExpression(node) && ts.isIdentifier(node.expression)) {
                const fn = node.expression.text;
                if (!allCalls.has(fn)) allCalls.set(fn, []);
                allCalls.get(fn).push(node);
            }
            if (ts.isJsxOpeningElement(node) || ts.isJsxSelfClosingElement(node)) {
                const tag = node.tagName.getText(sf);
                if (/^[A-Z]/.test(tag)) {
                    if (!jsxProps.has(tag)) jsxProps.set(tag, []);
                    const attrMap = new Map();
                    for (const attr of node.attributes.properties) {
                        if (ts.isJsxAttribute(attr) && ts.isIdentifier(attr.name) && attr.initializer) {
                            const valNode = ts.isStringLiteral(attr.initializer)
                                ? attr.initializer
                                : ts.isJsxExpression(attr.initializer)
                                    ? attr.initializer.expression
                                    : null;
                            if (valNode) attrMap.set(attr.name.text, valNode);
                        } else if (ts.isJsxSpreadAttribute(attr) && ts.isObjectLiteralExpression(attr.expression)) {
                            for (const prop of attr.expression.properties) {
                                if (ts.isPropertyAssignment(prop) && (ts.isIdentifier(prop.name) || ts.isStringLiteral(prop.name))) {
                                    attrMap.set(prop.name.text, prop.initializer);
                                } else if (ts.isShorthandPropertyAssignment(prop)) {
                                    attrMap.set(prop.name.text, prop.name);
                                }
                            }
                        }
                    }
                    jsxProps.get(tag).push({ node, attrMap });
                }
            }
            if (ts.isObjectLiteralExpression(node)) {
                objectLiterals.push(node);
                for (const prop of node.properties) {
                    if (ts.isPropertyAssignment(prop) && (ts.isIdentifier(prop.name) || ts.isStringLiteral(prop.name))) {
                        const key = prop.name.text;
                        if (!objectFieldValues.has(key)) objectFieldValues.set(key, []);
                        objectFieldValues.get(key).push(prop.initializer);
                    } else if (ts.isShorthandPropertyAssignment(prop)) {
                        const key = prop.name.text;
                        if (!objectFieldValues.has(key)) objectFieldValues.set(key, []);
                        objectFieldValues.get(key).push(prop.name);
                    }
                }
            }

            ts.forEachChild(node, scan);
        }

        scan(sf);
        return { scopes, fnDefs, fileLevelFns, allCalls, jsxProps, objectFieldValues, objectLiterals, enclosingScope };
    }

    for (const fe of parsedFiles) {
        const idx = indexFile(fe);
        fileIndices.set(fe.filePath, idx);

        for (const [tag, renders] of idx.jsxProps.entries()) {
            if (!crossFileJsxProps.has(tag)) crossFileJsxProps.set(tag, []);
            for (const r of renders) crossFileJsxProps.get(tag).push({ ...fe, idx, render: r });
        }
    }

    function makeEvaluator(fileEntry, idx) {
        const { sf } = fileEntry;

        function lookupVar(name, fromNode) {
            let cur = fromNode;
            while (cur) {
                if (ts.isSourceFile(cur) || ts.isFunctionLike(cur)) {
                    const sc = idx.scopes.get(cur);
                    if (sc?.vars.has(name)) return { scope: cur, exprs: sc.vars.get(name) };
                }
                cur = cur.parent;
            }
            return null;
        }

        function lookupFn(name, fromNode) {
            let cur = fromNode;
            while (cur) {
                if (ts.isSourceFile(cur) || ts.isFunctionLike(cur)) {
                    const defs = idx.fnDefs.get(cur);
                    if (defs?.has(name)) return defs.get(name);
                }
                cur = cur.parent;
            }
            const fileFns = idx.fileLevelFns.get(name);
            return fileFns?.length === 1 ? fileFns[0] : null;
        }

        function extractParamBindings(fnNode, argValues) {
            const paramMap = new Map();
            fnNode.parameters.forEach((param, i) => {
                let val = argValues[i];
                if (val === undefined && param.initializer) {
                    val = evalToValues(param.initializer, new Map(), paramMap);
                }
                if (val === undefined) return;
                if (ts.isIdentifier(param.name)) {
                    paramMap.set(param.name.text, val);
                } else if (ts.isObjectBindingPattern(param.name)) {
                    for (const elem of param.name.elements) {
                        const propKey = (elem.propertyName ?? elem.name).getText(sf);
                        const targetName = elem.name.getText(sf);
                        if (val instanceof Map && val.has(propKey)) {
                            paramMap.set(targetName, val.get(propKey));
                        }
                    }
                }
            });
            return paramMap;
        }

        function collectConds(node, paramMap, seen = new Set(), out = new Set()) {
            if (!node) return out;
            if (ts.isConditionalExpression(node)) {
                out.add(node.condition.getText(sf));
            }
            if (ts.isIdentifier(node) && !seen.has(node.text)) {
                seen.add(node.text);
                if (!paramMap.has(node.text)) {
                    const b = lookupVar(node.text, node);
                    if (b) {
                        for (const expr of b.exprs) collectConds(expr, paramMap, seen, out);
                    }
                }
            }
            ts.forEachChild(node, (child) => collectConds(child, paramMap, seen, out));
            return out;
        }

        function evalToValues(node, condState = new Map(), paramMap = new Map(), visited = new Set(), scopeVarsOverride = null) {
            if (!node) return [PARAM_SENTINEL];
            if (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) return [node.text];
            if (node.kind === ts.SyntaxKind.NullKeyword || node.kind === ts.SyntaxKind.UndefinedKeyword) return [];
            if (node.kind === ts.SyntaxKind.TrueKeyword) return [true];
            if (node.kind === ts.SyntaxKind.FalseKeyword) return [false];
            if (ts.isParenthesizedExpression(node)) {
                return evalToValues(node.expression, condState, paramMap, visited, scopeVarsOverride);
            }
            if (ts.isObjectLiteralExpression(node) || ts.isArrowFunction(node) || ts.isFunctionExpression(node)) {
                return [node];
            }
            if (ts.isConditionalExpression(node)) {
                const ck = node.condition.getText(sf);
                if (condState.has(ck)) {
                    const branch = condState.get(ck) ? node.whenTrue : node.whenFalse;
                    return evalToValues(branch, condState, paramMap, visited, scopeVarsOverride);
                }
                if (ts.isIdentifier(node.condition) && paramMap.has(node.condition.text)) {
                    const boolVals = paramMap.get(node.condition.text).filter((v) => typeof v === 'boolean');
                    if (boolVals.length === 1) {
                        const branch = boolVals[0] ? node.whenTrue : node.whenFalse;
                        return evalToValues(branch, condState, paramMap, visited, scopeVarsOverride);
                    }
                }
                return [
                    ...evalToValues(node.whenTrue, condState, paramMap, visited, scopeVarsOverride),
                    ...evalToValues(node.whenFalse, condState, paramMap, visited, scopeVarsOverride),
                ];
            }
            if (ts.isBinaryExpression(node)) {
                if (node.operatorToken.kind === ts.SyntaxKind.PlusToken) {
                    const left = evalToValues(node.left, condState, paramMap, visited, scopeVarsOverride);
                    const right = evalToValues(node.right, condState, paramMap, visited, scopeVarsOverride);
                    const out = [];
                    for (const l of left) {
                        for (const r of right) {
                            if (typeof l === 'string' && typeof r === 'string') out.push(l + r);
                        }
                    }
                    return out.length > 0 ? out : [PARAM_SENTINEL];
                }
                if (node.operatorToken.kind === ts.SyntaxKind.AmpersandAmpersandToken) {
                    return evalToValues(node.right, condState, paramMap, visited, scopeVarsOverride);
                }
                if (node.operatorToken.kind === ts.SyntaxKind.QuestionQuestionToken) {
                    return [
                        ...evalToValues(node.left, condState, paramMap, visited, scopeVarsOverride),
                        ...evalToValues(node.right, condState, paramMap, visited, scopeVarsOverride),
                    ];
                }
            }
            if (ts.isTemplateExpression(node)) {
                let acc = [node.head.text];
                for (const span of node.templateSpans) {
                    const vals = evalToValues(span.expression, condState, paramMap, visited, scopeVarsOverride)
                        .filter((v) => typeof v === 'string');
                    const choices = vals.length > 0 ? vals : [PARAM_SENTINEL];
                    const next = [];
                    for (const a of acc) {
                        for (const v of choices) next.push(a + v + span.literal.text);
                    }
                    acc = next;
                }
                return acc;
            }
            if (ts.isElementAccessExpression(node)) {
                const targetVals = evalToValues(node.expression, condState, paramMap, visited, scopeVarsOverride);
                const out = [];
                for (const target of targetVals) {
                    if (target && typeof target === 'object' && ts.isObjectLiteralExpression(target)) {
                        for (const prop of target.properties) {
                            if (ts.isPropertyAssignment(prop)) {
                                out.push(...evalToValues(prop.initializer, condState, paramMap, visited, scopeVarsOverride));
                            }
                        }
                    }
                }
                return out.length > 0 ? out : [PARAM_SENTINEL];
            }
            if (ts.isPropertyAccessExpression(node)) {
                const propName = node.name.text;
                const fullText = node.getText(sf);
                if (paramMap.has(fullText)) return paramMap.get(fullText);

                const objVals = evalToValues(node.expression, condState, paramMap, visited, scopeVarsOverride);
                const out = [];
                for (const val of objVals) {
                    if (val && typeof val === 'object' && ts.isObjectLiteralExpression(val)) {
                        const init = getObjectProp(val, propName);
                        if (init) out.push(...evalToValues(init, condState, paramMap, visited, scopeVarsOverride));
                    } else if (val instanceof Map && val.has(propName)) {
                        out.push(...val.get(propName));
                    }
                }
                if (out.length > 0) return out;

                if (
                    ts.isIdentifier(node.expression)
                    && ['action', 'adjustment', 'modal', 'task', 'editor', 'credential', 'row', 'confirmation', 'entry'].includes(node.expression.text)
                    && ['path', 'prepare', 'method', 'action', 'kind', 'endpoint'].includes(propName)
                ) {
                    const propExprs = idx.objectFieldValues.get(propName) ?? [];
                    const collected = [];
                    for (const expr of propExprs) {
                        if (ts.isStringLiteral(expr) || ts.isNoSubstitutionTemplateLiteral(expr) || ts.isTemplateExpression(expr)) {
                            collected.push(...evalToValues(expr, condState, paramMap, visited, scopeVarsOverride));
                        }
                    }
                    if (collected.length > 0) return dedupeStrings(collected);
                }
                return [PARAM_SENTINEL];
            }
            if (ts.isCallExpression(node) && ts.isIdentifier(node.expression)) {
                const fn = lookupFn(node.expression.text, node);
                if (fn && fn.body && !visited.has('fn:' + node.expression.text)) {
                    const nextVisited = new Set(visited);
                    nextVisited.add('fn:' + node.expression.text);
                    const argValues = node.arguments.map((arg) => evalToValues(arg, condState, paramMap, nextVisited, scopeVarsOverride));
                    const localParams = extractParamBindings(fn, argValues);
                    const retExpr = ts.isArrowFunction(fn) && !ts.isBlock(fn.body)
                        ? fn.body
                        : findReturnExpr(fn.body);
                    if (retExpr) {
                        return evalToValues(retExpr, condState, localParams, nextVisited, scopeVarsOverride);
                    }
                }
            }
            if (ts.isIdentifier(node)) {
                const name = node.text;
                if (scopeVarsOverride?.has(name)) {
                    return scopeVarsOverride.get(name);
                }
                if (paramMap.has(name)) return paramMap.get(name);
                if (SHARED_CONSTS[name]) return SHARED_CONSTS[name];
                const b = lookupVar(name, node);
                if (b && !visited.has(name + '@' + b.scope.pos)) {
                    const nextVisited = new Set(visited);
                    nextVisited.add(name + '@' + b.scope.pos);
                    const out = [];
                    for (const expr of b.exprs) {
                        out.push(...evalToValues(expr, condState, paramMap, nextVisited, scopeVarsOverride));
                    }
                    return dedupeStringsOrObjs(out);
                }
            }
            return [PARAM_SENTINEL];
        }

        function findReturnExpr(block) {
            if (!block || !ts.isBlock(block)) return null;
            for (const stmt of block.statements) {
                if (ts.isReturnStatement(stmt) && stmt.expression) return stmt.expression;
            }
            return null;
        }

        function evalStrings(node, condState, paramMap, visited, scopeVarsOverride) {
            return evalToValues(node, condState, paramMap, visited, scopeVarsOverride)
                .filter((v) => typeof v === 'string');
        }

        return {
            evalToValues,
            evalStrings,
            collectConds,
            lookupVar,
            lookupFn,
            extractParamBindings,
        };
    }

    const checkedKeys = new Set();

    function recordCheck(relPath, line, method, rawUrl) {
        const clean = cleanEvaluatedUrl(rawUrl);
        if (!clean || !clean.startsWith('/')) {
            errors.push(`${relPath}:${line} unresolved MES API URL (${method}): ${rawUrl}`);
            return;
        }
        const key = `${relPath}:${line}:${method}:${clean}`;
        if (checkedKeys.has(key)) return;
        checkedKeys.add(key);

        const res = verifyAgainstRoutes(compiledRoutes, method, clean);
        if (res.ok) {
            checked.push({ file: relPath, line, method, path: clean, matchedUri: res.matchedUri });
        } else {
            errors.push(
                `${relPath}:${line} ${method} ${clean} -> ${res.reason}`
                + (res.availableMethods.length ? ` (registered: ${res.availableMethods.join('|')})` : ''),
            );
        }
    }

    function expandCondAssignments(condKeys) {
        let list = [new Map()];
        for (const ck of condKeys) {
            const next = [];
            for (const m of list) {
                const t = new Map(m);
                t.set(ck, true);
                next.push(t);
                const f = new Map(m);
                f.set(ck, false);
                next.push(f);
            }
            list = next;
        }
        return list;
    }

    const EXPORTED_WRAPPERS = new Map([
        ['stationWrite', (ev, callNode, relPath, sf, paramMap, localVars) => {
            const pathArg = callNode.arguments[1];
            const methodArg = callNode.arguments[3];
            const conds = [
                ...ev.collectConds(pathArg, paramMap),
                ...(methodArg ? [...ev.collectConds(methodArg, paramMap)] : []),
            ].slice(0, 4);
            for (const cs of expandCondAssignments(conds)) {
                const paths = ev.evalStrings(pathArg, cs, paramMap, new Set(), localVars);
                const methods = methodArg ? ev.evalStrings(methodArg, cs, paramMap, new Set(), localVars) : ['POST'];
                for (const p of paths) {
                    for (const m of methods) {
                        const meth = m === PARAM_SENTINEL ? 'POST' : m.toUpperCase();
                        recordCheck(relPath, getLineNumber(sf, callNode), meth, '/station-terminal' + p);
                    }
                }
            }
        }],
        ['materialSignRead', (ev, callNode, relPath, sf, paramMap, localVars) => {
            const pathArg = callNode.arguments[1];
            if (!pathArg) return;
            const conds = [...ev.collectConds(pathArg, paramMap)].slice(0, 4);
            for (const cs of expandCondAssignments(conds)) {
                for (const p of ev.evalStrings(pathArg, cs, paramMap, new Set(), localVars)) {
                    if (p && p !== PARAM_SENTINEL) recordCheck(relPath, getLineNumber(sf, callNode), 'GET', '/station-terminal/material-sign' + p);
                }
            }
        }],
        ['materialSignWrite', (ev, callNode, relPath, sf, paramMap, localVars) => {
            const pathArg = callNode.arguments[1];
            if (!pathArg) return;
            const conds = [...ev.collectConds(pathArg, paramMap)].slice(0, 4);
            for (const cs of expandCondAssignments(conds)) {
                for (const p of ev.evalStrings(pathArg, cs, paramMap, new Set(), localVars)) {
                    if (p && p !== PARAM_SENTINEL) recordCheck(relPath, getLineNumber(sf, callNode), 'POST', '/station-terminal/material-sign' + p);
                }
            }
        }],
        ['useEngineeringData', (ev, callNode, relPath, sf, paramMap, localVars) => {
            const pathArg = callNode.arguments[0];
            if (!pathArg) return;
            for (const p of ev.evalStrings(pathArg, new Map(), paramMap, new Set(), localVars)) {
                if (p && p !== PARAM_SENTINEL) recordCheck(relPath, getLineNumber(sf, callNode), 'GET', '/api/mes/v1/engineering' + p);
            }
        }],
        ['useQualityQuery', (ev, callNode, relPath, sf, paramMap, localVars) => {
            const pathArg = callNode.arguments[0];
            if (!pathArg) return;
            for (const p of ev.evalStrings(pathArg, new Map(), paramMap, new Set(), localVars)) {
                if (p && p !== PARAM_SENTINEL) recordCheck(relPath, getLineNumber(sf, callNode), 'GET', p);
            }
        }],
        ['useStationDocument', (ev, callNode, relPath, sf, paramMap, localVars) => {
            const pathArg = callNode.arguments[0];
            if (!pathArg) return;
            for (const p of ev.evalStrings(pathArg, new Map(), paramMap, new Set(), localVars)) {
                if (p && p.startsWith('/')) recordCheck(relPath, getLineNumber(sf, callNode), 'GET', p);
            }
        }],
        ['request', (ev, callNode, relPath, sf, paramMap, localVars) => {
            // TerminalPanel / InspectionSheetPanel / InlineTestPanel / QuickBadPartModal / TerminalJob receive `request` wrapping `/station-terminal/inline${path}`
            if (!relPath.includes('pages/terminal/') || ev.lookupFn('request', callNode)) return;
            const pathArg = callNode.arguments[0];
            const methodArg = callNode.arguments[2];
            if (!pathArg) return;
            const conds = [
                ...ev.collectConds(pathArg, paramMap),
                ...(methodArg ? [...ev.collectConds(methodArg, paramMap)] : []),
            ].slice(0, 4);
            for (const cs of expandCondAssignments(conds)) {
                const paths = ev.evalStrings(pathArg, cs, paramMap, new Set(), localVars);
                const methods = methodArg ? ev.evalStrings(methodArg, cs, paramMap, new Set(), localVars) : ['POST'];
                for (const p of paths) {
                    if (!p || p === PARAM_SENTINEL || !p.startsWith('/')) continue;
                    for (const m of methods) {
                        const meth = m === PARAM_SENTINEL ? 'POST' : m.toUpperCase();
                        recordCheck(relPath, getLineNumber(sf, callNode), meth, '/station-terminal/inline' + p);
                    }
                }
            }
        }],
    ]);

    function resolveEndpointProp(usage, ev, endpointExpr) {
        if (endpointExpr.getText(usage.sf) === 'signing?.endpoint') {
            const out = [];
            for (const obj of usage.idx.objectLiterals) {
                const signedProp = getObjectProp(obj, 'signed');
                if (!signedProp || signedProp.kind !== ts.SyntaxKind.TrueKeyword) continue;
                const pExpr = getObjectProp(obj, 'path');
                if (!pExpr) continue;
                if (ts.isArrowFunction(pExpr) && !ts.isBlock(pExpr.body)) {
                    for (const v of ev.evalStrings(pExpr.body, new Map(), new Map())) {
                        if (v.startsWith('/')) out.push('/api/mes/v1/quality' + v);
                    }
                } else {
                    for (const v of ev.evalStrings(pExpr, new Map(), new Map())) {
                        if (v.startsWith('/')) out.push('/api/mes/v1/quality' + v);
                    }
                }
            }
            return dedupeStrings(out);
        }
        return ev.evalStrings(endpointExpr, new Map(), new Map());
    }

    for (const usage of crossFileJsxProps.get('SecondaryAuthModal') ?? []) {
        const endpointExpr = usage.render.attrMap.get('endpoint');
        if (!endpointExpr) continue;
        const ev = makeEvaluator(usage, usage.idx);
        const endpoints = resolveEndpointProp(usage, ev, endpointExpr);
        for (const ep of endpoints) {
            if (!ep || ep === PARAM_SENTINEL || !ep.startsWith('/')) continue;
            const line = getLineNumber(usage.sf, usage.render.node);
            recordCheck(usage.relPath, line, 'POST', `${ep}/signature`);
            recordCheck(usage.relPath, line, 'POST', ep);
        }
    }

    for (const usage of crossFileJsxProps.get('RouteSimulateModal') ?? []) {
        const endpointExpr = usage.render.attrMap.get('endpoint');
        if (!endpointExpr) continue;
        const ev = makeEvaluator(usage, usage.idx);
        const endpoints = ev.evalStrings(endpointExpr, new Map(), new Map());
        for (const ep of endpoints) {
            if (!ep || ep === PARAM_SENTINEL || !ep.startsWith('/')) continue;
            const line = getLineNumber(usage.sf, usage.render.node);
            recordCheck(usage.relPath, line, 'POST', `${ep}/validate`);
            recordCheck(usage.relPath, line, 'POST', `${ep}/simulate`);
        }
    }

    for (const fe of parsedFiles) {
        if (fe.relPath.endsWith('lib/api.js')) continue;
        if (fe.relPath.endsWith('SecondaryAuthModal.jsx') || fe.relPath.endsWith('RouteSimulateModal.jsx')) continue;

        const idx = fileIndices.get(fe.filePath);
        const ev = makeEvaluator(fe, idx);

        // Identify ALL local helper functions/components inside this file that are called by other functions/JSX in this file.
        const helperFns = new Set();
        const helperComponentNames = new Set();
        for (const [, defs] of idx.fnDefs.entries()) {
            for (const [fnName, fnNode] of defs.entries()) {
                const calls = idx.allCalls.get(fnName) ?? [];
                const renders = idx.jsxProps.get(fnName) ?? [];
                const isDefault = ts.getModifiers(fnNode)?.some((m) => m.kind === ts.SyntaxKind.DefaultKeyword);
                if (!isDefault && (calls.length > 0 || renders.length > 0)) {
                    helperFns.add(fnNode);
                    if (/^[A-Z]/.test(fnName) && renders.length > 0) {
                        helperComponentNames.add(fnName);
                    }
                }
            }
        }
        // In terminalApi.js, exported helpers are verified via their call sites across mes/.
        if (fe.relPath.endsWith('terminalApi.js')) {
            for (const helperName of ['stationWrite', 'materialSignRead', 'materialSignWrite']) {
                const def = idx.fnDefs.get(fe.sf)?.get(helperName);
                if (def) helperFns.add(def);
            }
        }

        function extractReceivingActions(sf) {
            const found = [];
            function walk(n) {
                if (
                    ts.isVariableDeclaration(n)
                    && ts.isIdentifier(n.name)
                    && n.name.text === 'receiptActions'
                    && n.initializer
                    && ts.isObjectLiteralExpression(n.initializer)
                ) {
                    for (const prop of n.initializer.properties) {
                        if (ts.isPropertyAssignment(prop) && (ts.isIdentifier(prop.name) || ts.isStringLiteral(prop.name))) {
                            found.push(prop.name.text);
                        }
                    }
                }
                ts.forEachChild(n, walk);
            }
            walk(sf);
            return found;
        }

        function evalWithFallback(expr, propName) {
            const vals = expr ? ev.evalToValues(expr, new Map(), new Map()) : [PARAM_SENTINEL];
            const onlyStrings = vals.filter((v) => typeof v === 'string');
            if (onlyStrings.length > 0 && !(onlyStrings.length === 1 && onlyStrings[0] === PARAM_SENTINEL)) {
                return vals;
            }
            const fallback = [];
            for (const candidate of idx.objectFieldValues.get(propName) ?? []) {
                if (ts.isStringLiteral(candidate) || ts.isNoSubstitutionTemplateLiteral(candidate)) {
                    fallback.push(candidate.text);
                } else if (ts.isIdentifier(candidate) && candidate.text === propName) {
                    // Shorthand `{ action }` or `{ kind }`
                } else if (ts.isTemplateExpression(candidate)) {
                    fallback.push(...ev.evalStrings(candidate, new Map(), new Map()));
                }
            }
            if (propName === 'action' && fe.relPath.endsWith('ReceivingPage.jsx')) {
                fallback.push(...extractReceivingActions(fe.sf));
            }
            return fallback.length > 0 ? dedupeStrings(fallback) : vals;
        }

        function inferComponentParamMap(fnNode) {
            const pMap = new Map();
            const fnName = ts.isFunctionDeclaration(fnNode) && fnNode.name ? fnNode.name.text : null;

            if (fnName && idx.jsxProps.has(fnName)) {
                for (const render of idx.jsxProps.get(fnName)) {
                    for (const [propName, expr] of render.attrMap.entries()) {
                        const vals = evalWithFallback(expr, propName);
                        const existing = pMap.get(propName) ?? [];
                        pMap.set(propName, dedupeStringsOrObjs([...existing, ...vals]));
                    }
                }
            }

            // Also resolve destructured props for JSX spread renders like `<AdjustmentForm {...adjustment} />`, `<ActionForm {...task} />`, `<ReceiptActionForm {...modal} />`.
            for (const param of fnNode.parameters) {
                if (ts.isObjectBindingPattern(param.name)) {
                    for (const elem of param.name.elements) {
                        const propKey = (elem.propertyName ?? elem.name).getText(fe.sf);
                        const targetName = elem.name.getText(fe.sf);
                        if (!pMap.has(targetName) && ['action', 'kind', 'endpoint', 'path', 'suffix', 'mode'].includes(propKey)) {
                            const vals = evalWithFallback(null, propKey);
                            if (vals.length > 0 && !(vals.length === 1 && vals[0] === PARAM_SENTINEL)) {
                                pMap.set(targetName, vals);
                            }
                        }
                    }
                }
            }
            return pMap;
        }

        function evalConditionPredicate(condNode, discName, discValue) {
            if (!condNode) return null;
            if (ts.isParenthesizedExpression(condNode)) return evalConditionPredicate(condNode.expression, discName, discValue);
            if (ts.isIdentifier(condNode) && condNode.text === discName) return Boolean(discValue);
            if (ts.isBinaryExpression(condNode)) {
                if (
                    condNode.operatorToken.kind === ts.SyntaxKind.EqualsEqualsEqualsToken
                    || condNode.operatorToken.kind === ts.SyntaxKind.EqualsEqualsToken
                ) {
                    if (ts.isIdentifier(condNode.left) && condNode.left.text === discName && ts.isStringLiteral(condNode.right)) {
                        return discValue === condNode.right.text;
                    }
                    if (ts.isIdentifier(condNode.right) && condNode.right.text === discName && ts.isStringLiteral(condNode.left)) {
                        return discValue === condNode.left.text;
                    }
                }
                if (condNode.operatorToken.kind === ts.SyntaxKind.BarBarToken) {
                    const l = evalConditionPredicate(condNode.left, discName, discValue);
                    const r = evalConditionPredicate(condNode.right, discName, discValue);
                    if (l === true || r === true) return true;
                    if (l === false && r === false) return false;
                    return null;
                }
                if (condNode.operatorToken.kind === ts.SyntaxKind.AmpersandAmpersandToken) {
                    const l = evalConditionPredicate(condNode.left, discName, discValue);
                    const r = evalConditionPredicate(condNode.right, discName, discValue);
                    if (l === false || r === false) return false;
                    if (l === true && r === true) return true;
                    return null;
                }
            }
            if (
                ts.isCallExpression(condNode)
                && ts.isPropertyAccessExpression(condNode.expression)
                && condNode.expression.name.text === 'includes'
                && ts.isArrayLiteralExpression(condNode.expression.expression)
                && condNode.arguments.length === 1
                && ts.isIdentifier(condNode.arguments[0])
                && condNode.arguments[0].text === discName
            ) {
                const items = condNode.expression.expression.elements
                    .filter((e) => ts.isStringLiteral(e))
                    .map((e) => e.text);
                return items.includes(discValue);
            }
            return null;
        }

        const invokedCallbacks = new Set();

        function evaluateResolvedHelperCall(fnNode, callExprNode, callerParamMap, callerLocalVars, depth) {
            const hasKindPaths = callExprNode.arguments.some((a) => a.getText(fe.sf).includes('paths[kind]'));
            if (hasKindPaths && (fe.relPath.endsWith('LinesWorkstationsPage.jsx') || fe.relPath.endsWith('ProductsPage.jsx'))) {
                evaluateKindPathsCall(fnNode, callExprNode, callerParamMap, callerLocalVars, depth);
                return;
            }
            const conds = [];
            for (const arg of callExprNode.arguments) {
                for (const ck of ev.collectConds(arg, callerParamMap)) conds.push(ck);
            }
            const uniqueConds = dedupeStrings(conds).slice(0, 4);
            for (const cs of expandCondAssignments(uniqueConds)) {
                const argValues = callExprNode.arguments.map((arg) =>
                    ev.evalToValues(arg, cs, callerParamMap, new Set(), callerLocalVars),
                );
                if (callExprNode.arguments.length > 0 && argValues[0].length === 0) {
                    continue;
                }
                const nextParams = ev.extractParamBindings(fnNode, argValues);
                executeStatementsForCall(fnNode.body, nextParams, depth + 1);
            }
        }

        function inspectActionSpecObject(objNode, paramMap, localVars, line) {
            if (!objNode || !ts.isObjectLiteralExpression(objNode)) return;
            const pathExprs = [];
            const methodExprs = [];
            const prepareExprs = [];

            function collectProps(literalNode, ownerParams, ownerLocals) {
                for (const prop of literalNode.properties) {
                    if (ts.isPropertyAssignment(prop) && (ts.isIdentifier(prop.name) || ts.isStringLiteral(prop.name))) {
                        const k = prop.name.text;
                        if (k === 'path') pathExprs.push({ expr: prop.initializer, params: ownerParams, locals: ownerLocals });
                        else if (k === 'method') methodExprs.push({ expr: prop.initializer, params: ownerParams, locals: ownerLocals });
                        else if (k === 'prepare') prepareExprs.push({ expr: prop.initializer, params: ownerParams, locals: ownerLocals });
                    } else if (ts.isShorthandPropertyAssignment(prop)) {
                        const k = prop.name.text;
                        if (k === 'path') pathExprs.push({ expr: prop.name, params: ownerParams, locals: ownerLocals });
                        else if (k === 'method') methodExprs.push({ expr: prop.name, params: ownerParams, locals: ownerLocals });
                        else if (k === 'prepare') prepareExprs.push({ expr: prop.name, params: ownerParams, locals: ownerLocals });
                    } else if (ts.isSpreadAssignment(prop)) {
                        const spreadVals = ev.evalToValues(prop.expression, new Map(), ownerParams, new Set(), ownerLocals);
                        for (const sv of spreadVals) {
                            if (sv && typeof sv === 'object' && ts.isObjectLiteralExpression(sv)) {
                                collectProps(sv, ownerParams, ownerLocals);
                            }
                        }
                    }
                }
            }

            collectProps(objNode, paramMap, localVars);
            const finalPath = pathExprs.at(-1);
            if (!finalPath) return;
            const finalMethod = methodExprs.at(-1);
            const finalPrepare = prepareExprs.at(-1);

            const pathConds = [...ev.collectConds(finalPath.expr, finalPath.params)].slice(0, 3);
            const methodConds = finalMethod ? [...ev.collectConds(finalMethod.expr, finalMethod.params)].slice(0, 2) : [];
            const allConds = dedupeStrings([...pathConds, ...methodConds]).slice(0, 4);

            for (const cs of expandCondAssignments(allConds)) {
                const paths = ev.evalStrings(finalPath.expr, cs, finalPath.params, new Set(), finalPath.locals);
                const methods = finalMethod
                    ? ev.evalStrings(finalMethod.expr, cs, finalMethod.params, new Set(), finalMethod.locals)
                    : ['POST'];
                for (const rawU of paths) {
                    const clean = cleanEvaluatedUrl(rawU);
                    if (!clean || clean === PARAM_SENTINEL || !clean.startsWith('/api/mes/v1/')) continue;
                    for (const m of methods) {
                        const meth = m === PARAM_SENTINEL ? 'POST' : m.toUpperCase();
                        recordCheck(fe.relPath, line, meth, clean);
                    }
                }
            }

            if (finalPrepare) {
                const prepVals = ev.evalStrings(finalPrepare.expr, new Map(), finalPrepare.params, new Set(), finalPrepare.locals);
                for (const rawP of prepVals) {
                    const clean = cleanEvaluatedUrl(rawP);
                    if (clean && clean !== PARAM_SENTINEL && clean.startsWith('/api/mes/v1/')) {
                        recordCheck(fe.relPath, line, 'POST', clean);
                    }
                }
            }
        }

        function evaluateKindPathsCall(fnNode, callExprNode, callerParamMap, callerLocalVars, depth) {
            const pathsBinding = ev.lookupVar('paths', callExprNode);
            if (!pathsBinding || !ts.isObjectLiteralExpression(pathsBinding.exprs[0])) {
                const argValues = callExprNode.arguments.map((arg) =>
                    ev.evalToValues(arg, new Map(), callerParamMap, new Set(), callerLocalVars),
                );
                executeStatementsForCall(fnNode.body, ev.extractParamBindings(fnNode, argValues), depth + 1);
                return;
            }
            // In ProductsPage `const { kind, row, productPath: parent } = editor;`, resolve `parent` from `productPath`.
            const enrichedCallerLocal = new Map(callerLocalVars);
            const productPathBinding = ev.lookupVar('productPath', callExprNode);
            if (productPathBinding) {
                enrichedCallerLocal.set(
                    'parent',
                    productPathBinding.exprs.flatMap((e) => ev.evalStrings(e, new Map(), callerParamMap)),
                );
            }
            const pathsObj = pathsBinding.exprs[0];
            for (const prop of pathsObj.properties) {
                if (!ts.isPropertyAssignment(prop)) continue;
                const kindKey = prop.name.text;
                const conds = [...ev.collectConds(prop.initializer, callerParamMap)];
                if (conds.length === 0) {
                    const cs = new Map([['row', false], ['editing', false]]);
                    const pathVals = ev.evalStrings(prop.initializer, cs, callerParamMap, new Set(), enrichedCallerLocal);
                    const methodVals = callExprNode.arguments[1]
                        ? ev.evalStrings(callExprNode.arguments[1], cs, callerParamMap, new Set(), enrichedCallerLocal)
                        : ['POST'];
                    const argValues = callExprNode.arguments.map((arg, i) => (
                        i === 0 ? pathVals : i === 1 ? methodVals : ev.evalToValues(arg, cs, callerParamMap, new Set(), enrichedCallerLocal)
                    ));
                    executeStatementsForCall(fnNode.body, ev.extractParamBindings(fnNode, argValues), depth + 1);
                } else {
                    for (const cs of expandCondAssignments(conds.slice(0, 3))) {
                        if (cs.has('row')) cs.set('editing', cs.get('row'));
                        if (kindKey === 'association') {
                            const hasTpl = cs.get('row?.process_template_id') ?? false;
                            cs.set("row && (kind !== 'association' || row.process_template_id)", hasTpl);
                            cs.set('editing', hasTpl);
                        } else if (cs.has('row')) {
                            cs.set("row && (kind !== 'association' || row.process_template_id)", cs.get('row'));
                        }
                        const pathVals = ev.evalStrings(prop.initializer, cs, callerParamMap, new Set(), enrichedCallerLocal);
                        const methodVals = callExprNode.arguments[1]
                            ? ev.evalStrings(callExprNode.arguments[1], cs, callerParamMap, new Set(), enrichedCallerLocal)
                            : ['POST'];
                        const argValues = callExprNode.arguments.map((arg, i) => (
                            i === 0 ? pathVals : i === 1 ? methodVals : ev.evalToValues(arg, cs, callerParamMap, new Set(), enrichedCallerLocal)
                        ));
                        executeStatementsForCall(fnNode.body, ev.extractParamBindings(fnNode, argValues), depth + 1);
                    }
                }
            }
        }

        function executeStatementsForCall(bodyNode, paramMap, depth = 0) {
            if (!bodyNode || depth > 6) return;

            const discCandidates = ['kind', 'action', 'mode', 'endpoint'];
            let discName = null;
            let discValues = null;

            const bodyText = bodyNode.getText(fe.sf);
            for (const candidate of discCandidates) {
                let vals = paramMap.get(candidate);
                if (!vals && candidate === 'kind' && (paramMap.has('task') || paramMap.has('action') || bodyText.includes('const { kind'))) {
                    vals = evalWithFallback(null, 'kind');
                    if ((!vals || vals.length === 0 || (vals.length === 1 && vals[0] === PARAM_SENTINEL)) && fe.relPath.endsWith('MaterialVouchersPage.jsx')) {
                        const cmdBinding = ev.lookupVar('commands', fe.sf);
                        if (cmdBinding && ts.isObjectLiteralExpression(cmdBinding.exprs[0])) {
                            vals = cmdBinding.exprs[0].properties
                                .filter((p) => ts.isPropertyAssignment(p) && (ts.isIdentifier(p.name) || ts.isStringLiteral(p.name)))
                                .map((p) => p.name.text);
                        }
                    }
                }
                if (!vals && candidate === 'action' && (paramMap.has('entry') || bodyText.includes('const { action'))) {
                    vals = evalWithFallback(null, 'action');
                    if (fe.relPath.endsWith('MaterialVouchersPage.jsx')) {
                        // ScanForm's `const { action } = entry` receives `'issue'` | `'receive'` from `setScan` / `scan?.action === 'issue'`
                        const issueCheck = bodyText.includes("action === 'issue'") ? ['issue', 'receive'] : null;
                        if (issueCheck) vals = issueCheck;
                    }
                }
                if (vals && vals.length > 1 && vals.every((v) => typeof v === 'string' && v !== PARAM_SENTINEL) && bodyText.includes(candidate)) {
                    discName = candidate;
                    discValues = vals;
                    break;
                }
            }

            const runs = discName
                ? discValues.map((val) => ({ discName, discValue: val }))
                : [{ discName: null, discValue: null }];

            for (const run of runs) {
                const localVars = new Map();
                if (run.discName) localVars.set(run.discName, [run.discValue]);

                function evalWithLocal(expr, cs = new Map()) {
                    return ev.evalStrings(expr, cs, paramMap, new Set(), localVars);
                }

                function evalCondWithLocal(condNode) {
                    if (!run.discName) return null;
                    if (ts.isIdentifier(condNode) && localVars.has(condNode.text)) {
                        const v = localVars.get(condNode.text);
                        if (v.length === 1 && typeof v[0] === 'boolean') return v[0];
                    }
                    const direct = evalConditionPredicate(condNode, run.discName, run.discValue);
                    if (direct !== null) return direct;
                    const b = ev.lookupVar(condNode.getText(fe.sf), condNode);
                    if (b && b.exprs.length === 1) {
                        return evalConditionPredicate(b.exprs[0], run.discName, run.discValue);
                    }
                    return null;
                }

                function walkStmt(node) {
                    // Never descend directly into nested named helper declarations/functions.
                    if (ts.isFunctionDeclaration(node) && helperFns.has(node)) {
                        return;
                    }
                    if (ts.isVariableStatement(node)) {
                        for (const decl of node.declarationList.declarations) {
                            if (ts.isIdentifier(decl.name) && decl.initializer) {
                                if (
                                    (ts.isArrowFunction(decl.initializer) || ts.isFunctionExpression(decl.initializer))
                                    && helperFns.has(decl.initializer)
                                ) {
                                    continue;
                                }
                                if (/^(path|endpoint|url|itemPath|suffix|unitPath)$/.test(decl.name.text)) {
                                    localVars.set(decl.name.text, evalWithLocal(decl.initializer));
                                } else {
                                    walkExprCalls(decl.initializer);
                                }
                            } else if (decl.initializer) {
                                walkExprCalls(decl.initializer);
                            }
                        }
                        return;
                    }
                    if (ts.isExpressionStatement(node)) {
                        if (
                            ts.isBinaryExpression(node.expression)
                            && node.expression.operatorToken.kind === ts.SyntaxKind.EqualsToken
                            && ts.isIdentifier(node.expression.left)
                            && /^(path|endpoint|url|itemPath|suffix)$/.test(node.expression.left.text)
                        ) {
                            localVars.set(node.expression.left.text, evalWithLocal(node.expression.right));
                            return;
                        }
                        walkExprCalls(node.expression);
                        return;
                    }
                    if (ts.isIfStatement(node)) {
                        walkExprCalls(node.expression);
                        const condVal = evalCondWithLocal(node.expression);
                        if (condVal === true) {
                            walkStmt(node.thenStatement);
                        } else if (condVal === false) {
                            if (node.elseStatement) walkStmt(node.elseStatement);
                        } else {
                            const saved = new Map(localVars);
                            walkStmt(node.thenStatement);
                            const thenVars = new Map(localVars);
                            localVars.clear();
                            for (const [k, v] of saved) localVars.set(k, v);
                            if (node.elseStatement) walkStmt(node.elseStatement);
                            for (const [k, v] of thenVars) {
                                const prev = localVars.get(k) ?? [];
                                localVars.set(k, dedupeStrings([...prev, ...v]));
                            }
                        }
                        return;
                    }
                    if (ts.isBlock(node)) {
                        for (const stmt of node.statements) walkStmt(stmt);
                        return;
                    }
                    if (ts.isTryStatement(node)) {
                        walkStmt(node.tryBlock);
                        if (node.catchClause) walkStmt(node.catchClause.block);
                        if (node.finallyBlock) walkStmt(node.finallyBlock);
                        return;
                    }
                    if (ts.isReturnStatement(node) && node.expression) {
                        walkExprCalls(node.expression);
                        return;
                    }
                    if (ts.isExpression(node)) {
                        walkExprCalls(node);
                        return;
                    }
                    ts.forEachChild(node, walkStmt);
                }

                function walkExprCalls(exprNode) {
                    if (!exprNode) return;
                    if (ts.isFunctionDeclaration(exprNode) && helperFns.has(exprNode)) return;
                    if ((ts.isArrowFunction(exprNode) || ts.isFunctionExpression(exprNode)) && helperFns.has(exprNode)) return;

                    if (ts.isCallExpression(exprNode) && ts.isIdentifier(exprNode.expression)) {
                        const fnName = exprNode.expression.text;
                        if (fnName === 'api' || fnName === 'fetch') {
                            const arg0 = exprNode.arguments[0];
                            if (arg0 && arg0.getText(fe.sf).startsWith('url.pathname')) return;
                            const opts = exprNode.arguments[1];
                            const methodExpr = getObjectProp(opts, 'method');
                            const conds = [
                                ...ev.collectConds(arg0, paramMap),
                                ...(methodExpr ? [...ev.collectConds(methodExpr, paramMap)] : []),
                            ].slice(0, 4);

                            // Special handling for correlated `plan.id && !publish` in IqcTab PlanEditor
                            if (fe.relPath.endsWith('IqcTab.jsx') && arg0?.getText(fe.sf) === 'endpoint' && methodExpr?.getText(fe.sf).includes('publish')) {
                                for (const planId of [true, false]) {
                                    for (const pub of (planId ? [true, false] : [false])) {
                                        const cs = new Map([
                                            ['plan.id', planId],
                                            ['publish', pub],
                                            ['plan.id && !publish', planId && !pub],
                                        ]);
                                        const epPrefix = paramMap.get('path')?.[0] ?? '/api/mes/v1/quality/iqc/plans';
                                        const url = planId ? `${epPrefix}/${PARAM_SENTINEL}${pub ? '/publish' : ''}` : epPrefix;
                                        const meth = planId && !pub ? 'PUT' : 'POST';
                                        recordCheck(fe.relPath, getLineNumber(fe.sf, exprNode), meth, url);
                                    }
                                }
                                return;
                            }

                            // Special handling for OrderTravelerPage `post(action.path, ...)` / `post(action.prepare, ...)`
                            if (fe.relPath.endsWith('OrderTravelerPage.jsx') && arg0 && ts.isIdentifier(arg0) && arg0.text === 'path') {
                                verifyOrderTravelerActions(fe, idx, ev, exprNode);
                                return;
                            }

                            // Special handling for HoldsReworkTab `api(endpoint, { method: 'POST', body })`
                            if (fe.relPath.endsWith('HoldsReworkTab.jsx') && arg0 && ts.isIdentifier(arg0) && arg0.text === 'endpoint') {
                                verifyHoldsReworkActions(fe, idx, ev, exprNode);
                                return;
                            }

                            for (const cs of expandCondAssignments(conds)) {
                                const urls = evalWithLocal(arg0, cs);
                                const methods = methodExpr ? evalWithLocal(methodExpr, cs) : ['GET'];
                                for (const u of urls) {
                                    for (const m of methods) {
                                        const meth = m === PARAM_SENTINEL ? 'GET' : m.toUpperCase();
                                        recordCheck(fe.relPath, getLineNumber(fe.sf, exprNode), meth, u);
                                    }
                                }
                            }
                            return;
                        }

                        if (EXPORTED_WRAPPERS.has(fnName)) {
                            const lookupTarget = ev.lookupFn(fnName, exprNode);
                            if (fnName !== 'request' || !lookupTarget) {
                                EXPORTED_WRAPPERS.get(fnName)(ev, exprNode, fe.relPath, fe.sf, paramMap, localVars);
                                for (const arg of exprNode.arguments) walkExprCalls(arg);
                                return;
                            }
                        }

                        if (fe.relPath.endsWith('OrderTravelerPage.jsx') && fnName === 'setAction' && exprNode.arguments[0]) {
                            const actionArg = exprNode.arguments[0];
                            if (ts.isObjectLiteralExpression(actionArg)) {
                                inspectActionSpecObject(actionArg, paramMap, localVars, getLineNumber(fe.sf, exprNode));
                            } else if (ts.isCallExpression(actionArg) && ts.isIdentifier(actionArg.expression)) {
                                const builderFn = ev.lookupFn(actionArg.expression.text, actionArg);
                                if (builderFn && builderFn.body) {
                                    const retExpr = ts.isArrowFunction(builderFn) && !ts.isBlock(builderFn.body)
                                        ? (ts.isParenthesizedExpression(builderFn.body) ? builderFn.body.expression : builderFn.body)
                                        : null;
                                    if (retExpr && ts.isObjectLiteralExpression(retExpr)) {
                                        const argVals = actionArg.arguments.map((a) =>
                                            ev.evalToValues(a, new Map(), paramMap, new Set(), localVars),
                                        );
                                        const builderParams = ev.extractParamBindings(builderFn, argVals);
                                        inspectActionSpecObject(retExpr, builderParams, new Map(), getLineNumber(fe.sf, actionArg));
                                    }
                                }
                            }
                            for (const arg of exprNode.arguments) walkExprCalls(arg);
                            return;
                        }

                        // Invoke bound callback parameter (e.g. `operation()` inside `run(action, operation)`)
                        const cbParamVals = paramMap.get(fnName);
                        if (cbParamVals?.some((v) => v && typeof v === 'object' && (ts.isArrowFunction(v) || ts.isFunctionExpression(v)))) {
                            for (const cbNode of cbParamVals) {
                                if (cbNode && typeof cbNode === 'object' && (ts.isArrowFunction(cbNode) || ts.isFunctionExpression(cbNode))) {
                                    invokedCallbacks.add(cbNode);
                                    const cbArgs = exprNode.arguments.map((a) =>
                                        ev.evalToValues(a, new Map(), paramMap, new Set(), localVars),
                                    );
                                    const cbParams = ev.extractParamBindings(cbNode, cbArgs);
                                    executeStatementsForCall(cbNode.body, cbParams, depth + 1);
                                }
                            }
                            return;
                        }

                        const localFn = ev.lookupFn(fnName, exprNode);
                        if (localFn && localFn.body && helperFns.has(localFn)) {
                            // Special handling for ProductsPage `write(confirmation.path, confirmation.method, ...)` — resolved via `ask(path, method, ...)` calls
                            if (
                                fe.relPath.endsWith('ProductsPage.jsx')
                                && fnName === 'write'
                                && exprNode.arguments[0]?.getText(fe.sf) === 'confirmation.path'
                            ) {
                                for (const askCall of idx.allCalls.get('ask') ?? []) {
                                    evaluateResolvedHelperCall(localFn, askCall, paramMap, localVars, depth);
                                }
                                return;
                            }
                            evaluateResolvedHelperCall(localFn, exprNode, paramMap, localVars, depth);
                            for (const arg of exprNode.arguments) {
                                if (!invokedCallbacks.has(arg)) walkExprCalls(arg);
                            }
                            return;
                        }
                    }
                    ts.forEachChild(exprNode, walkExprCalls);
                }

                if (ts.isArrowFunction(bodyNode) || ts.isFunctionExpression(bodyNode)) {
                    executeStatementsForCall(bodyNode.body, paramMap, depth + 1);
                } else if (ts.isBlock(bodyNode)) {
                    for (const stmt of bodyNode.statements) walkStmt(stmt);
                } else {
                    walkExprCalls(bodyNode);
                }
            }
        }

        function verifyOrderTravelerActions(fileEntry, fileIdx, evaluator, callExprNode) {
            const line = getLineNumber(fileEntry.sf, callExprNode);
            for (const obj of fileIdx.objectLiterals) {
                const pathExpr = getObjectProp(obj, 'path');
                if (!pathExpr) continue;
                const methodExpr = getObjectProp(obj, 'method');
                const pathText = pathExpr.getText(fileEntry.sf);
                // Skip generic helper wrappers inside OrderTravelerPage (evaluated via their concrete callers)
                if (['action.path', 'action.prepare', 'path'].includes(pathText)) continue;
                // Only inspect action descriptor objects with concrete order/quality/warehouse paths
                const urls = evaluator.evalStrings(pathExpr, new Map(), new Map());
                const methods = methodExpr ? evaluator.evalStrings(methodExpr, new Map(), new Map()) : ['POST'];
                for (const rawU of urls) {
                    const clean = cleanEvaluatedUrl(rawU);
                    if (!clean || clean === PARAM_SENTINEL || !clean.startsWith('/api/mes/v1/')) continue;
                    // Skip unexpanded command template literals when literal command calls are handled separately
                    if (clean.endsWith('/' + PARAM_SENTINEL) && (pathText.includes('${command}') || pathText.includes('${kind}') || pathText.includes('${suffix}'))) continue;
                    for (const m of methods) {
                        recordCheck(fileEntry.relPath, line, m.toUpperCase(), clean);
                    }
                }
            }
        }

        function verifyHoldsReworkActions(fileEntry, fileIdx, evaluator, callExprNode) {
            const line = getLineNumber(fileEntry.sf, callExprNode);
            for (const obj of fileIdx.objectLiterals) {
                const signedProp = getObjectProp(obj, 'signed');
                if (signedProp && signedProp.kind === ts.SyntaxKind.TrueKeyword) continue; // Handled via SecondaryAuthModal
                const pathExpr = getObjectProp(obj, 'path');
                if (!pathExpr) continue;
                const vals = evaluator.evalStrings(pathExpr, new Map(), new Map());
                for (const v of vals) {
                    if (v && v.startsWith('/')) {
                        recordCheck(fileEntry.relPath, line, 'POST', '/api/mes/v1/quality' + v);
                    }
                }
            }
        }

        function visitEntryPoints(node) {
            if (ts.isFunctionDeclaration(node) || ts.isArrowFunction(node) || ts.isFunctionExpression(node)) {
                if (helperFns.has(node)) {
                    const name = ts.isFunctionDeclaration(node) && node.name ? node.name.text : null;
                    if (name && helperComponentNames.has(name)) {
                        const pMap = inferComponentParamMap(node);
                        executeStatementsForCall(node.body, pMap, 0);
                    }
                    return;
                }
                const pMap = inferComponentParamMap(node);
                executeStatementsForCall(node.body, pMap, 0);
                return;
            }
            ts.forEachChild(node, visitEntryPoints);
        }

        visitEntryPoints(fe.sf);
    }

    return { filesScanned: files.length, checked, errors };
}

function main() {
    console.log('Loading Laravel routes via `php artisan route:list --json`...');
    const compiledRoutes = loadLaravelRoutes();
    console.log(`Loaded ${compiledRoutes.length} Laravel routes.`);

    const mesResult = verifyMesFrontend(compiledRoutes);
    const mobileResult = verifyMobileApis(compiledRoutes);

    const allErrors = [...mesResult.errors, ...mobileResult.errors];

    console.log('\nAPI Contract Verification Summary:');
    console.log(`  - backend/resources/js/mes/: ${mesResult.filesScanned} files scanned, ${mesResult.checked.length} verified endpoint calls, ${mesResult.errors.length} mismatches`);
    console.log(`  - mobile/api/*.ts:           ${mobileResult.filesScanned} files scanned, ${mobileResult.checked.length} verified endpoint calls, ${mobileResult.allowlisted.length} allowlisted non-core/retired calls, ${mobileResult.errors.length} mismatches`);

    if (mobileResult.allowlisted.length > 0) {
        const byReason = new Map();
        for (const item of mobileResult.allowlisted) {
            const key = `${item.file} (${item.reason})`;
            byReason.set(key, (byReason.get(key) ?? 0) + 1);
        }
        console.log('  - Documented mobile allowlist breakdown:');
        for (const [desc, count] of [...byReason.entries()].sort()) {
            console.log(`      * ${desc}: ${count} call(s)`);
        }
    }

    if (allErrors.length > 0) {
        console.error(`\nFAILED (${allErrors.length} API contract error(s)):`);
        for (const err of allErrors) {
            console.error(`  [ERROR] ${err}`);
        }
        process.exit(1);
    }

    console.log('\nPASS: All active MES v2 and mobile API contracts match registered Laravel routes & HTTP methods.');
}

main();
