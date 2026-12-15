// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { URL as NodeURL } from 'node:url';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ScanFeedbackBanner } from '../components/MotionPrimitives.jsx';
import DataTable from '../components/ui/DataTable.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';

const css = readFileSync(new NodeURL('../mes.css', import.meta.url), 'utf8');

function styleFor(rules, selector) {
    const rule = [...rules].find((entry) => entry.selectorText === selector);
    expect(rule, selector).toBeDefined();
    return rule.style;
}

// jsdom understands the rules inside a layer but does not parse @layer itself.
function layerRules(name) {
    const layer = css.match(new RegExp(`^@layer ${name}\\s*\\{([\\s\\S]*?)^\\}`, 'm'));
    expect(layer, `@layer ${name}`).toBeTruthy();
    const sheet = document.createElement('style');
    sheet.textContent = layer[1];
    document.head.append(sheet);
    const rules = [...sheet.sheet.cssRules];
    sheet.remove();
    return rules;
}

describe('MES layout defaults', () => {
    it('keeps fieldsets and single-column grids shrinkable below the utilities layer', () => {
        expect(styleFor(layerRules('base'), 'fieldset').getPropertyValue('min-inline-size')).toBe('0');
        const rules = layerRules('components');
        for (const selector of ['.mes-stack', '.mes-form', '.mes-field']) {
            const grid = styleFor(rules, selector);
            expect(grid.getPropertyValue('grid-template-columns')).toBe('minmax(0, 1fr)');
            expect(grid.getPropertyValue('min-width')).toBe('0');
        }
    });

    it('pins only column headers and keeps labels and actions on one line', () => {
        const rules = layerRules('components');
        const header = styleFor(rules, '.mes-table thead th');
        expect(header.getPropertyValue('position')).toBe('sticky');
        expect(header.getPropertyValue('top')).toBe('0');
        expect(header.getPropertyValue('white-space')).toBe('nowrap');
        expect(css).not.toMatch(/\.mes-table\s+th\s*\{[^}]*position:\s*sticky/);
        expect(styleFor(rules, '.mes-table td .mes-badge, .mes-table td .mes-button').getPropertyValue('white-space')).toBe('nowrap');
    });

    it('keeps the overlay header visible while only the body scrolls', () => {
        const rules = layerRules('components');
        const panel = styleFor(rules, '.mes-overlay__panel');
        expect(panel.getPropertyValue('display')).toBe('flex');
        expect(panel.getPropertyValue('flex-direction')).toBe('column');
        expect(panel.getPropertyValue('overflow')).toBe('hidden');
        expect(styleFor(rules, '.mes-overlay__header').getPropertyValue('flex-shrink')).toBe('0');
        const body = styleFor(rules, '.mes-overlay__body');
        expect(body.getPropertyValue('min-height')).toBe('0');
        expect(body.getPropertyValue('overflow')).toBe('auto');
    });
});

describe('MES layout markup', () => {
    let container;
    let root;

    beforeEach(() => {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        container = document.createElement('div');
        document.body.append(container);
        root = createRoot(container);
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('applies nowrap and numeric alignment to both headers and values by column', async () => {
        const columns = [
            { key: 'quantity', label: '数量', nowrap: true, numeric: true },
            { key: 'name', label: '名称' },
        ];
        await act(async () => root.render(<DataTable columns={columns} rows={[{ id: 1, quantity: 8, name: '循环泵' }]} />));
        for (const tag of ['th', 'td']) {
            const [quantity, name] = container.querySelectorAll(tag);
            expect(quantity.classList.contains('whitespace-nowrap')).toBe(true);
            expect(quantity.classList.contains('mes-table__number')).toBe(true);
            expect(name.classList.contains('whitespace-nowrap')).toBe(false);
        }
    });

    it('places scanner feedback inside the wrapping alert content', async () => {
        const message = '无法识别物料条码 ' + 'A'.repeat(100);
        await act(async () => root.render(<ScanFeedbackBanner status="error" message={message} />));
        expect(container.querySelector('[role="alert"] .mes-alert__content').textContent).toBe(message);
    });

    it('sizes voucher queue rows to their contents and keeps button contents inline', async () => {
        const voucher = { id: 1, voucher_no: 'ISS-01', voucher_type: 'production_request', status: 'requested', priority: 'urgent' };
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        vi.stubGlobal('fetch', async (path) => Response.json({
            ok: true, data: path.includes('/vouchers?') ? { vouchers: [voucher] } : null,
        }));
        await act(async () => root.render(
            <MemoryRouter><AuthProvider enabled={false}><MaterialVouchersPage /></AuthProvider></MemoryRouter>,
        ));
        const queue = styleFor(container.querySelector('style').sheet.cssRules, '.mes-voucher-queue');
        expect(queue.getPropertyValue('grid-template-columns')).toBe('minmax(0, 1fr)');
        expect(queue.getPropertyValue('grid-auto-rows')).toBe('max-content');
        const button = container.querySelector('.mes-voucher-queue button');
        expect(button.textContent).toContain(voucher.voucher_no);
        expect(button.querySelector('span.mes-button-row').textContent).toContain('紧急');
        expect(button.querySelector('div')).toBeNull();
    });
});
