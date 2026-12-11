#!/usr/bin/env node
/**
 * Verifies Chinese (zh-CN) i18n strictness and parity across backend and mobile:
 *  1. Strict JSON syntax & zero duplicate keys in zh-CN.json, en.json, and pl.json.
 *  2. Non-empty string values in backend/lang/zh-CN.json and mobile/lang/zh-CN.json.
 *  3. Exact :placeholder and {placeholder} / {{placeholder}} parity between keys and values.
 *  4. 100% key coverage of en.json in zh-CN.json (mobile and backend) and value parity
 *     across shared keys between backend/lang/zh-CN.json and mobile/lang/zh-CN.json.
 */

import { existsSync, readFileSync } from 'node:fs';
import { dirname, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const SCRIPT_DIR = dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = resolve(SCRIPT_DIR, '..');

const REQUIRED_ZH_FILES = [
    resolve(REPO_ROOT, 'backend/lang/zh-CN.json'),
    resolve(REPO_ROOT, 'mobile/lang/zh-CN.json'),
];

const REFERENCE_JSON_FILES = [
    resolve(REPO_ROOT, 'backend/lang/en.json'),
    resolve(REPO_ROOT, 'backend/lang/pl.json'),
    resolve(REPO_ROOT, 'mobile/lang/en.json'),
    resolve(REPO_ROOT, 'mobile/lang/pl.json'),
];

/**
 * Recursive-descent JSON scanner that detects duplicate object keys at any depth
 * (unlike native JSON.parse(), which silently keeps the last key).
 */
function findDuplicateJsonKeys(raw) {
    let i = 0;
    let line = 1;
    const len = raw.length;
    const duplicates = [];

    function advance(count = 1) {
        for (let step = 0; step < count && i < len; step++) {
            if (raw[i] === '\n') line++;
            i++;
        }
    }

    function skipWhitespace() {
        while (i < len && (raw[i] === ' ' || raw[i] === '\t' || raw[i] === '\r' || raw[i] === '\n')) {
            advance();
        }
    }

    function parseString() {
        if (raw[i] !== '"') {
            throw new Error(`Expected '"' at line ${line}`);
        }
        advance();
        let value = '';
        while (i < len) {
            const ch = raw[i];
            if (ch === '"') {
                advance();
                return value;
            }
            if (ch === '\\') {
                advance();
                const esc = raw[i];
                if (esc === undefined) throw new Error(`Unterminated escape at line ${line}`);
                if (esc === 'u') {
                    const hex = raw.slice(i + 1, i + 5);
                    if (!/^[0-9a-fA-F]{4}$/.test(hex)) {
                        throw new Error(`Invalid unicode escape at line ${line}`);
                    }
                    value += String.fromCharCode(parseInt(hex, 16));
                    advance(5);
                } else {
                    const escapes = { '"': '"', '\\': '\\', '/': '/', b: '\b', f: '\f', n: '\n', r: '\r', t: '\t' };
                    if (!(esc in escapes)) {
                        throw new Error(`Invalid escape \\${esc} at line ${line}`);
                    }
                    value += escapes[esc];
                    advance();
                }
            } else {
                value += ch;
                advance();
            }
        }
        throw new Error(`Unterminated string ending near line ${line}`);
    }

    function parseValue(pathPrefix) {
        skipWhitespace();
        const ch = raw[i];
        if (ch === '{') {
            advance();
            skipWhitespace();
            const seen = new Set();
            if (raw[i] === '}') {
                advance();
                return;
            }
            while (i < len) {
                skipWhitespace();
                const keyLine = line;
                const key = parseString();
                if (seen.has(key)) {
                    duplicates.push({ key, line: keyLine, path: pathPrefix || '<root>' });
                }
                seen.add(key);
                skipWhitespace();
                if (raw[i] !== ':') {
                    throw new Error(`Expected ':' after key "${key}" at line ${line}`);
                }
                advance();
                parseValue(pathPrefix ? `${pathPrefix}.${key}` : key);
                skipWhitespace();
                if (raw[i] === ',') {
                    advance();
                    continue;
                }
                if (raw[i] === '}') {
                    advance();
                    return;
                }
                throw new Error(`Expected ',' or '}' at line ${line}`);
            }
            throw new Error(`Unterminated object at line ${line}`);
        }

        if (ch === '[') {
            advance();
            skipWhitespace();
            if (raw[i] === ']') {
                advance();
                return;
            }
            let idx = 0;
            while (i < len) {
                parseValue(`${pathPrefix}[${idx}]`);
                idx++;
                skipWhitespace();
                if (raw[i] === ',') {
                    advance();
                    continue;
                }
                if (raw[i] === ']') {
                    advance();
                    return;
                }
                throw new Error(`Expected ',' or ']' at line ${line}`);
            }
            throw new Error(`Unterminated array at line ${line}`);
        }

        if (ch === '"') {
            parseString();
            return;
        }

        const rest = raw.slice(i);
        const literalMatch = /^(?:true|false|null|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)/.exec(rest);
        if (!literalMatch) {
            throw new Error(`Unexpected token at line ${line}`);
        }
        advance(literalMatch[0].length);
    }

    parseValue('');
    skipWhitespace();
    if (i !== len) {
        throw new Error(`Unexpected trailing content at line ${line}`);
    }
    return duplicates;
}

function validateJsonFile(filePath, { required }) {
    const rel = relative(REPO_ROOT, filePath);
    if (!existsSync(filePath)) {
        if (required) {
            return { ok: false, rel, errors: [`Missing required file: ${rel}`], data: null };
        }
        return { ok: true, rel, skipped: true, errors: [], data: null };
    }

    const raw = readFileSync(filePath, 'utf8');
    const errors = [];

    let data;
    try {
        data = JSON.parse(raw);
    } catch (error) {
        return { ok: false, rel, errors: [`Invalid JSON syntax in ${rel}: ${error.message}`], data: null };
    }

    if (!data || typeof data !== 'object' || Array.isArray(data)) {
        return { ok: false, rel, errors: [`Top-level JSON value in ${rel} must be a plain object`], data: null };
    }

    try {
        const duplicates = findDuplicateJsonKeys(raw);
        for (const dup of duplicates) {
            errors.push(`Duplicate JSON key in ${rel} at line ${dup.line} (${dup.path}): ${JSON.stringify(dup.key)}`);
        }
    } catch (error) {
        errors.push(`JSON structural scan failed in ${rel}: ${error.message}`);
    }

    return { ok: errors.length === 0, rel, errors, data };
}

function extractPlaceholders(text) {
    // Strip URLs/emails so schemes/ports (https://, mailto:...) do not look like :placeholders.
    const sanitized = text
        .replace(/\b(?:https?|wss?|ftp):\/\/[^\s)"]+/gi, ' ')
        .replace(/\bmailto:[^\s)"]+/gi, ' ');

    const colons = [...sanitized.matchAll(/(?<![a-zA-Z0-9_]):([a-zA-Z][a-zA-Z0-9_]*)/g)]
        .map((m) => m[1]);
    // Match {name} or {{name}} (starting with letter/underscore so regex quantifiers like {4} are ignored).
    const braces = [...sanitized.matchAll(/\{\{?([a-zA-Z_][a-zA-Z0-9_]*)\}?\}/g)]
        .map((m) => m[0]);

    return {
        colons: [...new Set(colons)].sort(),
        braces: [...new Set(braces)].sort(),
    };
}

function sameList(a, b) {
    return a.length === b.length && a.every((item, index) => item === b[index]);
}

function checkZhContent(rel, dict) {
    const errors = [];
    let placeholderChecked = 0;

    for (const [key, value] of Object.entries(dict)) {
        if (typeof value !== 'string' || value.trim().length === 0) {
            errors.push(`Empty or non-string value in ${rel} for key ${JSON.stringify(key)}`);
            continue;
        }

        const keyPlaceholders = extractPlaceholders(key);
        const valPlaceholders = extractPlaceholders(value);
        if (keyPlaceholders.colons.length || keyPlaceholders.braces.length || valPlaceholders.colons.length || valPlaceholders.braces.length) {
            placeholderChecked++;
        }

        if (!sameList(keyPlaceholders.colons, valPlaceholders.colons)) {
            errors.push(
                `Colon placeholder mismatch in ${rel} for ${JSON.stringify(key)} -> ${JSON.stringify(value)} `
                + `(expected [${keyPlaceholders.colons.join(', ')}], got [${valPlaceholders.colons.join(', ')}])`,
            );
        }

        if (!sameList(keyPlaceholders.braces, valPlaceholders.braces)) {
            errors.push(
                `Brace placeholder mismatch in ${rel} for ${JSON.stringify(key)} -> ${JSON.stringify(value)} `
                + `(expected [${keyPlaceholders.braces.join(', ')}], got [${valPlaceholders.braces.join(', ')}])`,
            );
        }
    }

    return { errors, placeholderChecked };
}

function main() {
    const allErrors = [];
    const results = new Map();

    for (const filePath of REQUIRED_ZH_FILES) {
        const res = validateJsonFile(filePath, { required: true });
        results.set(res.rel, res);
        allErrors.push(...res.errors);
    }

    for (const filePath of REFERENCE_JSON_FILES) {
        const res = validateJsonFile(filePath, { required: false });
        results.set(res.rel, res);
        allErrors.push(...res.errors);
    }

    const backendZh = results.get('backend/lang/zh-CN.json');
    const mobileZh = results.get('mobile/lang/zh-CN.json');
    const backendEn = results.get('backend/lang/en.json');
    const mobileEn = results.get('mobile/lang/en.json');

    let backendPlaceholders = 0;
    let mobilePlaceholders = 0;

    if (backendZh?.data) {
        const check = checkZhContent('backend/lang/zh-CN.json', backendZh.data);
        backendPlaceholders = check.placeholderChecked;
        allErrors.push(...check.errors);
    }

    if (mobileZh?.data) {
        const check = checkZhContent('mobile/lang/zh-CN.json', mobileZh.data);
        mobilePlaceholders = check.placeholderChecked;
        allErrors.push(...check.errors);
    }

    let mobileMissingFromEn = 0;
    if (mobileEn?.data && mobileZh?.data) {
        const missing = Object.keys(mobileEn.data).filter((key) => !(key in mobileZh.data));
        mobileMissingFromEn = missing.length;
        for (const key of missing.slice(0, 25)) {
            allErrors.push(`Missing mobile/lang/zh-CN.json key from mobile/lang/en.json: ${JSON.stringify(key)}`);
        }
        if (missing.length > 25) {
            allErrors.push(`... and ${missing.length - 25} more missing keys in mobile/lang/zh-CN.json`);
        }
    }

    let backendMissingFromEn = 0;
    if (backendEn?.data && backendZh?.data) {
        const missing = Object.keys(backendEn.data).filter((key) => !(key in backendZh.data));
        backendMissingFromEn = missing.length;
        for (const key of missing.slice(0, 25)) {
            allErrors.push(`Missing backend/lang/zh-CN.json key from backend/lang/en.json: ${JSON.stringify(key)}`);
        }
        if (missing.length > 25) {
            allErrors.push(`... and ${missing.length - 25} more missing keys in backend/lang/zh-CN.json`);
        }
    }

    let sharedKeyMismatches = 0;
    let sharedKeysCount = 0;
    if (backendZh?.data && mobileZh?.data) {
        for (const [key, backendVal] of Object.entries(backendZh.data)) {
            if (key in mobileZh.data) {
                sharedKeysCount++;
                if (mobileZh.data[key] !== backendVal) {
                    sharedKeyMismatches++;
                    if (sharedKeyMismatches <= 25) {
                        allErrors.push(
                            `Shared zh-CN translation divergence for ${JSON.stringify(key)}: `
                            + `backend=${JSON.stringify(backendVal)} vs mobile=${JSON.stringify(mobileZh.data[key])}`,
                        );
                    }
                }
            }
        }
        if (sharedKeyMismatches > 25) {
            allErrors.push(`... and ${sharedKeyMismatches - 25} more shared zh-CN divergences`);
        }
    }

    console.log('zh-CN i18n verification summary:');
    for (const res of results.values()) {
        if (res.skipped) {
            console.log(`  - ${res.rel}: skipped (not present)`);
        } else if (res.data) {
            console.log(`  - ${res.rel}: ${Object.keys(res.data).length} keys, valid JSON, 0 duplicates`);
        } else {
            console.log(`  - ${res.rel}: FAILED`);
        }
    }
    console.log(`  - Placeholder entries checked: backend=${backendPlaceholders}, mobile=${mobilePlaceholders}`);
    console.log(`  - en.json coverage: backend missing=${backendMissingFromEn}, mobile missing=${mobileMissingFromEn}`);
    console.log(`  - Shared zh-CN parity: ${sharedKeysCount} shared keys, ${sharedKeyMismatches} divergences`);

    if (allErrors.length > 0) {
        console.error(`\nFAILED (${allErrors.length} error(s)):`);
        for (const err of allErrors) {
            console.error(`  [ERROR] ${err}`);
        }
        process.exit(1);
    }

    console.log('\nPASS: All zh-CN strictness, placeholder, and parity checks passed.');
}

main();
