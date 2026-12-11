import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it } from 'vitest';

import { applyTheme, colors, currentTheme } from '@openmes/ui/src/tokens/index.ts';

const HERE = dirname(fileURLToPath(import.meta.url));
const BACKEND_ROOT = resolve(HERE, '../../..');
const REPO_ROOT = resolve(BACKEND_ROOT, '..');
const APP_CSS_PATH = resolve(BACKEND_ROOT, 'resources/css/app.css');
const TOKENS_TS_PATH = resolve(REPO_ROOT, 'packages/ui/src/tokens/index.ts');

// Tokens intentionally present only in @openmes/ui (legacy mobile alias or
// React Native-only styling tokens without CSS var counterparts in app.css).
const UI_ONLY_TOKENS = new Set(['selectedRow', 'scrim', 'focusRing']);

function stripCssComments(css) {
    return css.replace(/\/\*[\s\S]*?\*\//g, '');
}

function stripJsComments(source) {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/^\s*\/\/.*$/gm, '');
}

function extractBraceBlock(source, headerRegex) {
    const match = headerRegex.exec(source);
    if (!match) {
        throw new Error(`Could not find block matching ${headerRegex}`);
    }
    let index = match.index + match[0].length;
    let depth = 1;
    const start = index;
    while (index < source.length && depth > 0) {
        if (source[index] === '{') depth++;
        else if (source[index] === '}') depth--;
        index++;
    }
    if (depth !== 0) {
        throw new Error(`Unbalanced braces for block ${headerRegex}`);
    }
    return source.slice(start, index - 1);
}

function parseOmCssVars(block) {
    const vars = {};
    for (const match of block.matchAll(/(--om-[a-z0-9-]+)\s*:\s*([^;]+);/gi)) {
        vars[match[1]] = match[2].trim();
    }
    return vars;
}

function parseThemeColorMappings(themeBlock) {
    const mappings = {};
    for (const match of themeBlock.matchAll(/(--color-om-[a-z0-9-]+)\s*:\s*var\(\s*(--om-[a-z0-9-]+)\s*\)\s*;/gi)) {
        mappings[match[2]] = match[1];
    }
    return mappings;
}

function parseTsPalette(source, constName) {
    const block = extractBraceBlock(
        source,
        new RegExp(`const\\s+${constName}(?:\\s*:[^=]+)?\\s*=\\s*\\{`),
    );
    const palette = {};
    for (const match of block.matchAll(/([a-zA-Z0-9_]+)\s*:\s*'([^']+)'/g)) {
        palette[match[1]] = match[2];
    }
    return palette;
}

function cssVarToTokenKey(cssVar) {
    return cssVar
        .replace(/^--om-/, '')
        .replace(/-([a-z0-9])/g, (_, ch) => ch.toUpperCase());
}

function normalizeColor(value) {
    return String(value ?? '').trim().toLowerCase().replace(/\s+/g, '');
}

describe('UI design tokens parity (app.css <-> @openmes/ui)', () => {
    const originalTheme = currentTheme();
    const css = stripCssComments(readFileSync(APP_CSS_PATH, 'utf8'));
    const tsSource = stripJsComments(readFileSync(TOKENS_TS_PATH, 'utf8'));

    const rootVars = parseOmCssVars(extractBraceBlock(css, /:root\s*\{/));
    const darkVars = parseOmCssVars(extractBraceBlock(css, /html\.dark\s*\{/));
    const themeMappings = parseThemeColorMappings(extractBraceBlock(css, /@theme\s+inline\s*\{/));
    const lightTokens = parseTsPalette(tsSource, 'LIGHT');
    const darkTokens = parseTsPalette(tsSource, 'DARK');

    afterEach(() => {
        applyTheme(originalTheme);
    });

    it('declares matching --om-* keys across :root, html.dark, and @theme inline in app.css', () => {
        const rootKeys = Object.keys(rootVars).sort();
        const darkKeys = Object.keys(darkVars).sort();
        const themeKeys = Object.keys(themeMappings).sort();

        expect(rootKeys.length).toBeGreaterThan(0);
        expect(darkKeys).toEqual(rootKeys);
        expect(themeKeys).toEqual(rootKeys);

        for (const cssVar of rootKeys) {
            expect(themeMappings[cssVar]).toBe(cssVar.replace(/^--om-/, '--color-om-'));
        }
    });

    it('keeps every --om-* CSS custom property in sync with LIGHT and DARK tokens in packages/ui', () => {
        const lightKeys = Object.keys(lightTokens).sort();
        const darkKeys = Object.keys(darkTokens).sort();
        expect(darkKeys).toEqual(lightKeys);

        for (const [cssVar, lightCssValue] of Object.entries(rootVars)) {
            const tokenKey = cssVarToTokenKey(cssVar);
            expect(lightTokens, `Missing LIGHT.${tokenKey} for ${cssVar}`).toHaveProperty(tokenKey);
            expect(darkTokens, `Missing DARK.${tokenKey} for ${cssVar}`).toHaveProperty(tokenKey);

            expect(
                normalizeColor(lightTokens[tokenKey]),
                `Light mismatch for ${cssVar} / LIGHT.${tokenKey}`,
            ).toBe(normalizeColor(lightCssValue));

            expect(
                normalizeColor(darkTokens[tokenKey]),
                `Dark mismatch for ${cssVar} / DARK.${tokenKey}`,
            ).toBe(normalizeColor(darkVars[cssVar]));
        }

        const expectedTokenKeys = new Set(Object.keys(rootVars).map(cssVarToTokenKey));
        const extraKeys = lightKeys.filter((k) => !expectedTokenKeys.has(k) && !UI_ONLY_TOKENS.has(k));
        expect(extraKeys, 'Unexpected palette tokens missing from app.css').toEqual([]);

        expect(normalizeColor(lightTokens.selectedRow)).toBe(normalizeColor(lightTokens.selected));
        expect(normalizeColor(darkTokens.selectedRow)).toBe(normalizeColor(darkTokens.selected));
    });

    it('updates runtime colors via applyTheme() to match app.css light and dark palettes', () => {
        applyTheme('light');
        expect(currentTheme()).toBe('light');
        for (const [cssVar, cssVal] of Object.entries(rootVars)) {
            const tokenKey = cssVarToTokenKey(cssVar);
            expect(normalizeColor(colors[tokenKey])).toBe(normalizeColor(cssVal));
        }

        applyTheme('dark');
        expect(currentTheme()).toBe('dark');
        for (const [cssVar, cssVal] of Object.entries(darkVars)) {
            const tokenKey = cssVarToTokenKey(cssVar);
            expect(normalizeColor(colors[tokenKey])).toBe(normalizeColor(cssVal));
        }
    });
});
