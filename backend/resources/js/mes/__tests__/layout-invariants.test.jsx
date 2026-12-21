// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { URL as NodeURL } from 'node:url';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { createMemoryRouter, MemoryRouter, RouterProvider } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AnimatedNumber, AnimatedTabs, ScanFeedbackBanner } from '../components/MotionPrimitives.jsx';
import { EngineeringDocumentsPanel } from '../components/EngineeringDocumentsPanel.jsx';
import ConfirmDialog from '../components/ui/ConfirmDialog.jsx';
import DataTable from '../components/ui/DataTable.jsx';
import Input from '../components/ui/Input.jsx';
import Select from '../components/ui/Select.jsx';
import { ToastProvider, useToast } from '../components/ui/ToastProvider.jsx';
import MesShell from '../layouts/MesShell.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import { formatDateTime, formatQty } from '../lib/format.js';
import { usePolledResource } from '../lib/realtime.js';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';

const css = readFileSync(new NodeURL('../mes.css', import.meta.url), 'utf8');
const routeDesignerCss = readFileSync(new NodeURL('../pages/engineering/route-designer/route-designer.css', import.meta.url), 'utf8');

function cssRulesFrom(source) {
    const sheet = document.createElement('style');
    sheet.textContent = source;
    document.head.append(sheet);
    const rules = [...sheet.sheet.cssRules];
    sheet.remove();
    return rules;
}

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
    it('keeps the topbar on one row and the toast fallback above the immersive wallboard', () => {
        const rules = layerRules('components');
        const bar = styleFor(rules, '.mes-topbar');
        expect(bar.getPropertyValue('position')).toBe('sticky');
        expect(bar.getPropertyValue('top')).toBe('0');
        expect(bar.getPropertyValue('flex-wrap')).not.toBe('wrap');
        expect(styleFor(rules, '.mes-shortcut > .mes-button').getPropertyValue('min-width')).toBe('44px');
        expect(Number(styleFor(rules, '.mes-toasts').getPropertyValue('z-index')))
            .toBeGreaterThan(Number(styleFor(rules, '.mes-wallboard--immersive').getPropertyValue('z-index')));
        const topbarZ = Number(styleFor(rules, '.mes-topbar').getPropertyValue('z-index'));
        const routeRules = cssRulesFrom(routeDesignerCss);
        expect(topbarZ).toBeGreaterThan(Number(styleFor(rules, '.ws-topbar').getPropertyValue('z-index')));
        expect(topbarZ).toBeGreaterThan(Number(styleFor(routeRules, '.rd2-topbar').getPropertyValue('z-index')));
        expect(topbarZ).toBeGreaterThan(Number(styleFor(routeRules, '.rd2-banners').getPropertyValue('z-index')));
        expect(topbarZ).toBeGreaterThan(Number(styleFor(routeRules, '.rd2-drawer').getPropertyValue('z-index')));
        expect(Number(styleFor(rules, '.mes-toasts').getPropertyValue('z-index'))).toBeGreaterThan(topbarZ);
        expect(Number(styleFor(rules, '.ws-palette-overlay').getPropertyValue('z-index'))).toBeGreaterThan(topbarZ);
        expect(Number(styleFor(routeRules, '.rd2-overlay').getPropertyValue('z-index'))).toBeGreaterThan(topbarZ);
        expect(Number(styleFor(routeRules, '.rd2-pop').getPropertyValue('z-index'))).toBeGreaterThan(topbarZ);
        const mobile = rules.find((entry) => entry.conditionText?.includes('760px') || entry.media?.mediaText?.includes('760px'));
        expect(styleFor(mobile.cssRules, '.mes-topbar').getPropertyValue('min-height')).toBe('56px');
    });

    it('keeps local plant dates and SQL wall times while converting UTC instants to local time', () => {
        expect(formatDateTime('2026-12-03')).toBe('2026-12-03 00:00:00');
        expect(formatDateTime('2026-12-03 23:15:02')).toBe('2026-12-03 23:15:02');
        expect(formatDateTime('2026-12-03T23:15:02Z')).toBe(formatDateTime(new Date(Date.UTC(2026, 11, 3, 23, 15, 2))));
        expect(formatDateTime('无日期')).toBe('无日期');
        expect(formatQty('1200.3400')).toBe('1200.34');
        expect(formatQty(-1.234567)).toBe('-1.2346');
        expect(formatQty(1.238, 2)).toBe('1.24');
        expect(formatQty('0.00000')).toBe('0');
        expect(formatQty(null)).toBe('—');
    });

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
        vi.useRealTimers();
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

    it('compares decimal quantities and signed strings, keeps dotted identifiers in natural order, and skips rendered objects', async () => {
        const columns = [
            { key: 'number', label: '编号' }, { key: 'qty', label: '数量', numeric: true },
            { key: 'details', label: '工位', render: (row) => row.details.name },
        ];
        const rows = ['-2', '-10', '1.2', '1.10'].map((number, id) => ({ id, number, qty: number, details: { name: '装配' } }));
        await act(async () => root.render(<DataTable columns={columns} />));
        expect(container.textContent).toContain('暂无记录');
        await act(async () => root.render(<DataTable columns={columns} rows={rows} />));
        const buttons = container.querySelectorAll('th button');
        expect(buttons).toHaveLength(2);
        const labels = () => [...container.querySelectorAll('tbody tr td:first-child')].map((node) => node.textContent);
        await act(async () => buttons[0].click());
        expect(labels()).toEqual(['-10', '-2', '1.2', '1.10']);
        await act(async () => buttons[1].click());
        expect(labels()).toEqual(['-10', '-2', '1.10', '1.2']);
        const search = container.querySelector('input');
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(search, 'object');
            search.dispatchEvent(new Event('input', { bubbles: true }));
        });
        expect(container.querySelector('.mes-empty button').textContent).toBe('清空搜索');
        await act(async () => container.querySelector('.mes-empty button').click());
        expect(search.value).toBe('');
        expect(labels()).toHaveLength(4);
    });

    it('keeps hints, errors and external descriptions attached to inputs and selects', async () => {
        const props = { label: '工位', hint: '选择产线', error: '尚未排产', wrapperClassName: 'station-field', 'aria-describedby': 'context' };
        await act(async () => root.render(<><Input {...props} /><Select {...props} /></>));
        for (const control of container.querySelectorAll('input, select')) {
            const [external, hint, error] = control.getAttribute('aria-describedby').split(' ');
            expect(external).toBe('context');
            expect(document.getElementById(hint).textContent).toBe(props.hint);
            expect(document.getElementById(error).textContent).toBe(props.error);
            expect(control.closest('.station-field')).toBeTruthy();
        }
    });

    it('reformats unchanged numbers, hides NaN and keeps unmatched tabs reachable', async () => {
        await act(async () => root.render(<AnimatedNumber value={5} />));
        await act(async () => root.render(<AnimatedNumber value={5} format={(n) => `${n} 台`} />));
        expect(container.textContent).toBe('5 台');
        await act(async () => root.render(<AnimatedNumber value={NaN} />));
        expect(container.textContent).toBe('—');
        await act(async () => root.render(<AnimatedTabs value="missing" tabs={[{ value: 'a', label: '甲' }, { value: 'b', label: '乙' }]} />));
        expect([...container.querySelectorAll('[role="tab"]')].map((node) => node.tabIndex)).toEqual([0, -1]);
    });

    it('focuses Cancel, ignores a drag off the panel and blocks dismissal while busy', async () => {
        const cancel = vi.fn();
        const render = (busy) => act(async () => root.render(
            <ConfirmDialog open title="确认发料" onCancel={cancel} busy={busy}>继续发料吗？</ConfirmDialog>,
        ));
        await render(false);
        const dialog = container.querySelector('dialog[role="alertdialog"]');
        expect(document.activeElement).toBe(dialog.querySelector('.mes-dialog-actions button'));
        const press = (target) => target.dispatchEvent(new Event('pointerdown', { bubbles: true }));
        await act(async () => { press(dialog.querySelector('section')); dialog.click(); });
        expect(cancel).not.toHaveBeenCalled();
        await act(async () => { press(dialog); dialog.click(); });
        expect(cancel).toHaveBeenCalledTimes(1);
        await render(true);
        expect(dialog.querySelector('button[aria-label="关闭"]').disabled).toBe(true);
        await act(async () => { press(dialog); dialog.click(); dialog.dispatchEvent(new Event('cancel', { cancelable: true })); });
        expect(cancel).toHaveBeenCalledTimes(1);
    });

    it('releases the mobile dialog after query and path changes even if the exit animation stalls', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        vi.stubGlobal('innerWidth', 390);
        const router = createMemoryRouter([{
            path: '*',
            element: <AuthProvider enabled={false}><ToastProvider><MesShell /></ToastProvider></AuthProvider>,
        }], { initialEntries: ['/orders'] });
        await act(async () => root.render(<RouterProvider router={router} />));
        const menu = container.querySelector('[aria-label="打开主导航"]');
        for (const target of ['/orders?q=CDU', '/planning?q=CDU']) {
            await act(async () => menu.click());
            const drawer = container.querySelector('dialog.mes-mobile-nav[open]');
            expect(drawer).toBeTruthy();
            drawer.close ??= () => { drawer.open = false; };
            await act(async () => { await router.navigate(target); });
            expect(menu.getAttribute('aria-expanded')).toBe('false');
            await act(async () => vi.advanceTimersByTime(220));
            expect(container.querySelector('dialog.mes-mobile-nav[open]')).toBeNull();
        }
        router.dispose();
    });

    it('raises a manual popover above dialogs, keeps four messages and gives danger alerts 6.5 seconds', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        function Notices() {
            const { toast } = useToast();
            return <button onClick={() => {
                for (let i = 1; i <= 4; i++) toast(`记录${i}`);
                toast('保存失败', { tone: 'danger' });
            }}>通知</button>;
        }
        await act(async () => root.render(<ToastProvider><Notices /><dialog open /></ToastProvider>));
        const stack = container.querySelector('.mes-toasts[popover="manual"]');
        stack.showPopover = vi.fn();
        stack.hidePopover = vi.fn();
        await act(async () => container.querySelector('button').click());
        expect(stack.showPopover).toHaveBeenCalled();
        expect(stack.children).toHaveLength(4);
        expect(stack.textContent).not.toContain('记录1');
        expect(stack.querySelector('button svg').getAttribute('aria-hidden')).toBe('true');
        const dialog = container.querySelector('dialog');
        await act(async () => dialog.dispatchEvent(new Event('toggle')));
        expect(stack.showPopover).toHaveBeenCalledTimes(2);
        await act(async () => vi.advanceTimersByTime(6499));
        expect(stack.textContent).toBe('保存失败');
        stack.hidePopover.mockClear();
        await act(async () => vi.advanceTimersByTime(1));
        expect(stack.children).toHaveLength(0);
        expect(stack.hidePopover).toHaveBeenCalled();
        stack.showPopover.mockClear();
        dialog.removeAttribute('open');
        dialog.setAttribute('open', '');
        dialog.dispatchEvent(new Event('toggle'));
        document.dispatchEvent(new Event('fullscreenchange'));
        await Promise.resolve();
        expect(stack.showPopover).not.toHaveBeenCalled();
    });

    it('弹窗打开时和打开期间再次收到通知时，都先隐藏再显示通知层', async () => {
        function Notices() {
            const { toast } = useToast();
            return <button onClick={() => toast('已保存', { durationMs: 0 })}>通知</button>;
        }
        await act(async () => root.render(<ToastProvider><Notices /><dialog /></ToastProvider>));
        const stack = container.querySelector('.mes-toasts');
        const notify = container.querySelector('button');
        const dialog = container.querySelector('dialog');
        const calls = [];
        stack.hidePopover = () => calls.push('hide');
        stack.showPopover = () => calls.push('show');
        await act(async () => notify.click());
        expect(calls).toEqual(['hide', 'show']);

        calls.length = 0;
        dialog.setAttribute('open', '');
        await Promise.resolve();
        expect(calls).toEqual(['hide', 'show']);

        calls.length = 0;
        await act(async () => notify.click());
        expect(stack.children).toHaveLength(2);
        expect(calls).toEqual(['hide', 'show']);
    });

    it('resumes the polling schedule without a visibility fetch and only reloads on Reverb reconnection', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        const handlers = new Map();
        const channel = {
            listen: vi.fn(), stopListening: vi.fn(), on: (name, listener) => handlers.set(name, listener), off: vi.fn(),
        };
        const realtime = { channel: 'orders', event: '.changed', echo: { private: () => channel, leave: vi.fn() } };
        const read = vi.fn().mockResolvedValue('ok');
        function Orders() {
            usePolledResource(read, { realtime, intervalMs: 1000, refreshOnVisible: false });
            return null;
        }
        await act(async () => root.render(<Orders />));
        const subscribed = handlers.get('pusher:subscription_succeeded');
        await act(async () => subscribed());
        expect(read).toHaveBeenCalledTimes(1);
        hidden.mockReturnValue(true);
        document.dispatchEvent(new Event('visibilitychange'));
        await act(async () => vi.advanceTimersByTime(2000));
        hidden.mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));
        expect(read).toHaveBeenCalledTimes(1);
        await act(async () => vi.advanceTimersByTime(1000));
        expect(read).toHaveBeenCalledTimes(2);
        await act(async () => subscribed());
        expect(read).toHaveBeenCalledTimes(3);
    });

    it('preserves file conflicts, retries the preview and dismisses it from the backdrop', async () => {
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        const doc = { id: 42, original_filename: '测试.pdf', package_type: 'pdf', lifecycle_status: 'released' };
        vi.stubGlobal('fetch', vi.fn(async (path) => path.endsWith('/download')
            ? Response.json({ message: '图纸版本已更新。' }, { status: 409 }) : Response.json({ data: [doc] })));
        await act(async () => root.render(<AuthProvider enabled={false}>
            <EngineeringDocumentsPanel entityType="material" entityId={7} />
        </AuthProvider>));
        const button = (label) => [...container.querySelectorAll('button')].find((node) => node.textContent === label);
        await act(async () => button('预览').click());
        const dialog = container.querySelector('dialog');
        expect(dialog.textContent).toContain('图纸版本已更新。');
        await act(async () => button('重试加载').click());
        expect(fetch.mock.calls.filter(([path]) => path.endsWith('/download'))).toHaveLength(2);
        await act(async () => dialog.click());
        expect(container.querySelector('dialog')).toBeNull();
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
