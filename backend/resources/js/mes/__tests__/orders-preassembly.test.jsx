// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { BrowserRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import CommandPalette from '../components/workbench/CommandPalette.jsx';
import { useWorkbench, WorkbenchProvider } from '../components/workbench/WorkbenchContext.jsx';
import OrdersListPage from '../pages/orders/OrdersListPage.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import PreassemblyPage from '../pages/preassembly/PreassemblyPage.jsx';

const base = '/api/mes/v1';
const order = {
    id: 18, order_no: 'WO-018', status: 'IN_PROGRESS', productType: { id: 2, name: '装配控制器' },
    line: { id: 4, name: '三号线' }, execution_release_id: 92, planned_qty: 3, produced_qty: 1,
};
const units = [
    { id: 101, sn: 'SN-A', psn: 'PSN-A', status: 'in_production' },
    { id: 102, sn: 'SN-B', psn: 'PSN-B', status: 'blocked' },
    { id: 103, sn: 'SN-C', psn: 'PSN-C', status: 'in_production' },
];
const nodes = [
    { number: 10, name: '首站' },
    { number: 20, name: '尺寸检验' },
    { number: 30, name: '电气测试' },
    { number: 40, name: '合流封装' },
];
const edges = [{ from: 10, to: 20 }, { from: 10, to: 30 }, { from: 20, to: 40 }, { from: 30, to: 40 }];
const sheet = {
    id: 'dimension',
    kind: 'inspection_sheet',
    parameters: {
        title: '尺寸过程检验',
        items: [{ id: 'width', label: '实际宽度', type: 'numeric', precision: 6, unit: 'mm',
            min: '123456789012.000001', max: '123456789012.000002', photo_policy: 'none', required: true }],
    },
};

let container;
let root;
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    for (const method of ['showModal', 'close']) {
        if (dialogMethods[method]) Object.defineProperty(HTMLDialogElement.prototype, method, dialogMethods[method]);
        else delete HTMLDialogElement.prototype[method];
    }
    vi.unstubAllGlobals();
});

const json = (data, meta) => Response.json({ ok: true, data, meta });

function traveler(url, inspection) {
    const unit = units.find((row) => String(row.id) === url.searchParams.get('unit_id'));
    const plan = unit?.id === 103 ? [nodes[0], nodes[1], nodes[3]] : nodes;
    const step = url.searchParams.get('step');
    const selected = step ? plan.find((row) => String(row.number) === step) : plan[1];
    if (!selected) return Response.json({ ok: false, message: 'Resource not found.' }, { status: 404 });
    return json({
        order, units, unit: unit ?? null, current: unit ? selected : null,
        route: { steps: plan, revision: 'B', route_version: unit?.id === 103 ? 5 : 4 },
        graph: { nodes: plan, edges }, inspections: inspection ? [inspection] : [],
        steps: plan.map((row) => ({
            number: row.number, release: 92, station_id: 8, station_choices: [8], cycle: row.number === 20 ? 2 : 1,
            state: row.number === 20 ? 'active' : row.number === 30 ? 'ready' : row.number === 10 ? 'completed' : 'waiting',
        })),
    });
}

function OrderCommands() {
    const { commands } = useWorkbench();
    return <CommandPalette items={commands} />;
}

async function mount(path, handle, permissions = ['execution.operate', 'execution.quality', 'execution.fqc'], role = 'operator', badgeAssigned = false, fixtures = {}) {
    window.history.replaceState(null, '', path);
    vi.stubGlobal('fetch', vi.fn(async (request, options = {}) => {
        const url = new URL(request, 'http://localhost');
        if (url.pathname === `${base}/me`) return json({
            user: { id: 7, badge_assigned: badgeAssigned, account_type: fixtures.accountType }, tenant_id: 1, roles: [role], permissions,
        });
        if (!options.method || options.method === 'GET') {
            if (url.pathname === `${base}/orders/18/readiness`) return json(fixtures.readiness ?? { items: [], pending_sign_count: 0 });
            if (/^\/api\/mes\/v1\/orders\/units\/\d+\/shortages$/.test(url.pathname)) return json(fixtures.shortages ?? []);
        }
        return handle(url, options);
    }));
    await act(async () => {
        root.render(<MotionConfig reducedMotion="never"><BrowserRouter basename="/mes"><AuthProvider><ToastProvider>
            <Routes>
                <Route path="/orders" element={<WorkbenchProvider><OrdersListPage /><OrderCommands /></WorkbenchProvider>} />
                <Route path="/planning" element={<h1>生产计划</h1>} />
                <Route path="/orders/:orderId" element={<OrderTravelerPage />} />
                <Route path="/preassembly" element={<PreassemblyPage />} />
            </Routes>
        </ToastProvider></AuthProvider></BrowserRouter></MotionConfig>);
    });
}

function button(name, scope = container) {
    return [...scope.querySelectorAll('button')].find((row) => row.textContent.trim() === name);
}

async function find(get) {
    for (let attempt = 0; attempt < 45; attempt++) {
        const element = get();
        if (element) return element;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`Expected UI element was not rendered. ${container.textContent}`);
}

async function click(name, scope) {
    const target = await find(() => button(name, scope));
    await act(async () => target.click());
}

async function select(element, value) {
    await act(async () => {
        element.value = value;
        element.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

async function type(element, value) {
    await act(async () => {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
        setter.call(element, value);
        element.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

const dialog = () => [...container.querySelectorAll('dialog[open]')].at(-1);

async function submit(fields = {}) {
    const form = (await find(dialog)).querySelector('form');
    for (const [name, value] of Object.entries(fields)) {
        const input = form.elements.namedItem(name);
        if (input.tagName === 'SELECT') await select(input, value);
        else await type(input, value);
    }
    await act(async () => form.requestSubmit());
}

describe('电子流转卡', () => {
    it.each(['approve', 'reject'])('分工序显示齐套情况，一般件单列并可审批待批欠料 %s', async (action) => {
        const writes = [];
        const item = { step_no: 20, step_name: '尺寸检验', material_code: 'PUMP', required_qty: 2, status: 'ready' };
        const pending = { id: 23, step_no: 20, cycle: 2, material_code: 'PUMP', qty_short: 1, status: 'pending', reason: '缺一件' };
        await mount('/mes/orders/18?unit=101&step=20', (url, options) => {
            if (options.method === 'POST') {
                writes.push({ path: url.pathname, body: JSON.parse(options.body), headers: new Headers(options.headers) });
                return json({});
            }
            return traveler(url);
        }, ['execution.supervise', 'view work orders'], 'supervisor', false, {
            readiness: { items: [item], ...(action === 'approve' && { steps: [{ ...item, items: [item] }] }),
                consumables: [{ ...item, material_code: 'TAPE', status: 'warehouse_shortage' }] },
            shortages: [pending, { ...pending, id: 24, status: 'rejected', reject_reason: '已调拨' }],
        });
        await click('齐套诊断');
        for (const text of ['工序 20 · 尺寸检验', '已齐套 1 / 1 项', '一般件齐套情况', 'TAPE', '待主管审批', '已驳回', '已调拨']) {
            expect(container.textContent).toContain(text);
        }
        expect(button('扫码补齐')).toBeUndefined();
        await click(action === 'approve' ? '批准放行' : '驳回');
        const body = action === 'approve' ? {} : { reason: '先盘点' };
        await submit(body);
        expect(writes).toHaveLength(1);
        expect(writes[0]).toMatchObject({ path: `${base}/orders/units/shortages/23/${action}`, body });
        expect(writes[0].headers.has('Idempotency-Key')).toBe(true);
    });


    it.each([
        ['admin', ['execution.operate'], true, 'unit_serial'],
        ['Engineer', ['execution.operate', 'execution.engineer'], false, 'process_serial'],
        ['operator', ['execution.operate'], false, null],
    ])('shows the launch numbering shortcut according to %s permissions', async (role, permissions, labelStep, purpose) => {
        await mount('/mes/orders/18', async (url) => {
            const response = await traveler(url).json();
            if (labelStep) response.data.route.steps[0].actions = [{ kind: 'unit_label_confirm' }];
            return Response.json(response);
        }, permissions, role);
        await click('首站发号/建台');
        const drawer = await find(dialog);
        const link = [...drawer.querySelectorAll('a')].find((node) => node.textContent === '前往配置发号规则');
        if (purpose) {
            expect(link?.getAttribute('href')).toBe(`/mes/settings?tab=lot-sequences&product_id=2&purpose=${purpose}&create=1`);
        } else {
            expect(link).toBeUndefined();
        }
    });

    it('renders a download only for the reports the user may open', async () => {
        await mount('/mes/orders/18?unit=101&step=30&tab=testing', async (url) => {
            const response = await traveler(url).json();
            response.data.test_reports = [{ step: 30, cycle: 1, reports: [
                { id: 1, filename: 'restricted.txt', status: 'recorded', can_download_original: false },
                { id: 2, filename: 'authorized.txt', status: 'recorded', can_download_original: true },
            ] }];
            return Response.json(response);
        }, ['execution.operate']);
        const status = await find(() => [...container.querySelectorAll('span')].find((node) => node.textContent === '仅授权测试/质量可下载原件'));
        expect(status.closest('section').textContent).toContain('restricted.txt');
        expect(status.closest('section').textContent).toContain('报告 #1');
        expect([...container.querySelectorAll('a[download]')].map((link) => link.getAttribute('href'))).toEqual([
            `${base}/orders/testing/reports/2/original`,
        ]);
    });

    it('disables removal for bindings whose operation cannot be changed', async () => {
        await mount('/mes/orders/18?unit=101&step=20&tab=materials', async (url) => {
            if (url.pathname.includes('/trace/')) return json({ materials: [] });
            const response = await traveler(url).json();
            response.data.materials = [
                { id: 1, identifier: 'LOT-LOCKED', quantity: 1, removal_station_id: null },
                { id: 2, identifier: 'LOT-ACTIVE', quantity: 1, removal_station_id: 8 },
            ];
            return Response.json(response);
        }, ['execution.operate']);
        const buttons = await find(() => {
            const matches = [...container.querySelectorAll('button')].filter((row) => row.textContent.trim() === '拆除组件');
            return matches.length === 2 && matches;
        });
        expect(buttons[0].disabled).toBe(true);
        expect(buttons[0].title).toContain('当前状态不允许');
        expect(buttons[1].disabled).toBe(false);
    });

    it('实装批次与序列号：核心件同时有 component_sn 与 lot_number 时优先展示 SN 并同屏展示批号，纯批次件与兜底标识不变', async () => {
        const longLot = 'ERP:SZ1:ZYCL::B088001321::20261105';
        const batchLot = 'ERP:SZ1:BATCH::SEAL::20261105';
        await mount('/mes/orders/18?unit=101&step=20&tab=materials', async (url) => {
            if (url.pathname.includes('/trace/')) {
                return json({
                    materials: [
                        {
                            id: 11, parent: 'SN-A', identifier: 'ACC-FLT-261219-001',
                            component_sn: 'ACC-FLT-261219-001', lot_number: longLot,
                            captured_tracking_type: 'serial', quantity: 1,
                        },
                        {
                            id: 12, parent: 'SN-A', identifier: 'ACC-PUMP-261219-009',
                            component_sn: 'ACC-PUMP-261219-009', lot_number: null,
                            captured_tracking_type: 'serial', quantity: 1,
                        },
                        {
                            id: 13, parent: 'SN-A', identifier: batchLot,
                            component_sn: null, lot_number: batchLot,
                            captured_tracking_type: 'batch', quantity: 4,
                        },
                    ],
                });
            }
            const response = await traveler(url).json();
            response.data.materials = [
                {
                    id: 11, identifier: 'ACC-FLT-261219-001', component_serial_unit_id: 901, material_lot_id: 501,
                    captured_tracking_type: 'serial', quantity: 1, actual_revision: 'R1', removal_station_id: 8,
                    material: { id: 1, code: 'B088001321', name: '过滤器' },
                },
                {
                    id: 12, identifier: 'ACC-PUMP-261219-009', component_serial_unit_id: 902, material_lot_id: null,
                    captured_tracking_type: 'serial', quantity: 1, removal_station_id: 8,
                    material: { id: 2, code: 'PUMP-01', name: '循环泵' },
                },
                {
                    id: 13, identifier: batchLot, component_serial_unit_id: null, material_lot_id: 502,
                    captured_tracking_type: 'batch', quantity: 4, removal_station_id: 8,
                    material: { id: 3, code: 'SEAL-02', name: '密封圈' },
                },
                {
                    id: 14, identifier: 'LOT-FALLBACK-01', component_serial_unit_id: null, material_lot_id: null,
                    quantity: 2, removal_station_id: 8,
                    material: { id: 4, code: 'TAPE-03' },
                },
            ];
            return Response.json(response);
        }, ['execution.operate']);

        const card = await find(() => [...container.querySelectorAll('section.mes-card')]
            .find((el) => el.textContent.includes('实装批次与序列号') && el.textContent.includes('ACC-FLT-261219-001') && el.textContent.includes(longLot)));
        const rows = [...card.querySelectorAll('.border-b')];
        expect(rows).toHaveLength(4);

        // 1. 同时具备 component_sn 和 lot_number 的核心件：优先展示 SN，同行展示批号
        const [coreWithLot, coreOnlySn, pureBatch, fallbackRow] = rows;
        expect(coreWithLot.textContent).toContain('B088001321');
        expect(coreWithLot.textContent).toContain('过滤器');
        expect(coreWithLot.textContent).toContain('核心件 SN');
        expect(coreWithLot.textContent).toContain('SN ACC-FLT-261219-001');
        expect(coreWithLot.textContent).toContain(`批号 ${longLot}`);
        expect(coreWithLot.textContent.indexOf('SN ACC-FLT-261219-001'))
            .toBeLessThan(coreWithLot.textContent.indexOf(`批号 ${longLot}`));
        expect(coreWithLot.textContent).toContain('数量 1');
        expect(coreWithLot.textContent).toContain('版本 R1');
        expect(coreWithLot.querySelector('[title="SN ACC-FLT-261219-001"] .font-mono.truncate')).toBeTruthy();
        expect(coreWithLot.querySelector(`[title="批号 ${longLot}"] .font-mono.truncate`)).toBeTruthy();

        // 2. 仅有 component_sn 的核心件：只展示 SN，不出现冗余批号标签
        expect(coreOnlySn.textContent).toContain('核心件 SN');
        expect(coreOnlySn.textContent).toContain('SN ACC-PUMP-261219-009');
        expect(coreOnlySn.textContent).not.toContain('批号');

        // 3. 仅有 lot_number 的纯批次件：保持批号展示，不标为核心件 SN
        expect(pureBatch.textContent).toContain(batchLot);
        expect(pureBatch.textContent).toContain('数量 4');
        expect(pureBatch.textContent).not.toContain('核心件 SN');
        expect(pureBatch.querySelector(`[title="${batchLot}"] .font-mono.truncate`)).toBeTruthy();

        // 4. 无 trace 命中时兜底展示 row.identifier
        expect(fallbackRow.textContent).toContain('TAPE-03');
        expect(fallbackRow.textContent).toContain('LOT-FALLBACK-01');
        expect(fallbackRow.textContent).toContain('数量 2');
        expect(fallbackRow.textContent).not.toContain('核心件 SN');
    });

    it.each(['claimed', 'awaiting_retest'])('返工 %s 时可绑定批次，重试复用回执，误扫撤销须主动勾选', async (status) => {
        const posts = [];
        await mount('/mes/orders/18?unit=101&step=20&tab=materials', async (url, options) => {
            if (url.pathname.includes('/trace/')) return json({ materials: [] });
            if (options.method === 'POST') {
                posts.push({ path: url.pathname, key: options.headers.get('Idempotency-Key'), body: JSON.parse(options.body) });
                if (posts.length === 1) return Response.json({ message: '请重试' }, { status: 503 });
                return json({});
            }
            const { data } = await traveler(url).json();
            Object.assign(data.steps[1], { state: 'waiting', reinspection: true });
            data.reworks = [{ id: 9, status, target_step: 20, test_step: 30, inspection_hold_id: status === 'claimed' ? 5 : null }];
            data.materials = [{ id: 37, identifier: 'LOT-37', material_lot_id: 7, quantity: 1, removal_station_id: 8 }];
            return json(data);
        });
        await click('绑定组件');
        await submit({ lot: 'LOT-78', quantity: '0.1001' });
        expect(dialog().textContent).toContain('请重试');
        await submit();
        expect(posts[0].path).toBe(`${base}/orders/execution/bind`);
        expect(posts[0].key).toMatch(/^[0-9a-f-]{36}$/i);
        expect(posts[1]).toEqual(posts[0]);
        expect(posts[1].body).not.toHaveProperty('request_key');
        expect(posts[1].body).toMatchObject({ quantity: '0.1001', lot: 'LOT-78', unit_id: 101, step: 20 });
        await click('拆除组件');
        const restore = await find(() => dialog()?.querySelector('[name="restore_quota"]'));
        expect(restore.checked).toBe(false);
        await act(async () => restore.click());
        await submit({ reason: '误扫' });
        expect(posts[2]).toMatchObject({ path: `${base}/orders/execution/remove`,
            body: { station_id: 8, unit_id: 101, component_id: 37, restore_quota: true, reason: '误扫' } });
    });

    it.each([['held', true], ['waiting', false]])('返工工序另有冻结或未获处理权限时禁止绑定，状态 %s', async (state, reinspection) => {
        await mount('/mes/orders/18?unit=101&step=20&tab=materials', async (url) => {
            if (url.pathname.includes('/trace/')) return json({ materials: [] });
            const { data } = await traveler(url).json();
            Object.assign(data.steps[1], { state, reinspection });
            data.reworks = [{ id: 9, status: 'claimed', target_step: 20 }];
            return json(data);
        });
        await find(() => container.textContent.includes('实装批次与序列号'));
        expect(button('绑定组件')).toBeUndefined();
    });

    it.each([
        ['active', true, [8], '恢复 / 接续作业'],
        ['ready', false, [8], '开工'],
        ['ready', false, [8, 9], '认领工位'],
    ])('工序 %s 需要恢复 %s，按工位范围显示正确开工操作', async (state, needs_resume, station_choices, title) => {
        let started;
        await mount('/mes/orders/18?unit=101&step=20', async (url, options) => {
            if (url.pathname.endsWith('/execution/start')) {
                started = JSON.parse(options.body);
                return json({});
            }
            const { data } = await traveler(url).json();
            Object.assign(data.steps[1], { state, needs_resume, timed: needs_resume, station_choices,
                time_run_state: needs_resume ? 'paused' : null });
            return json(data);
        });
        await click(title);
        await submit({ serial: 'SN-A' });
        expect(started).toMatchObject({ unit_id: 101, step: 20, station_id: '8', serial: 'SN-A', time_mode: 'scan' });
    });

    it.each([false, true])('最终 SN 先登记，再回扫确认或取消预留，取消 %s', async (cancel) => {
        const posts = [];
        let pending;
        await mount('/mes/orders/18?unit=101&step=20', async (url, options) => {
            if (options.method === 'POST') {
                const body = JSON.parse(options.body);
                posts.push([url.pathname, body]);
                pending = posts.length === 1 ? body.code : null;
                return json({ pending_rescan: Boolean(pending), serial_no: body.code });
            }
            const { data } = await traveler(url).json();
            data.unit.sn = null;
            data.steps[1].actions = [{ id: 'bind_sn', kind: 'bind_final_sn', parameters: { rescan: true } }];
            data.passes = [{ id: 4, step_no: 20, cycle: 1, production_record: { pending_final_sn: 'OLD' } },
                { id: 6, step_no: 20, cycle: 2, production_record: JSON.stringify({ pending_final_sn: pending }) }];
            return json(data);
        }, ['execution.operate'], '自定义装配员');
        await click('中途绑最终 SN');
        expect((await find(dialog)).querySelector('[name="rescan"]')).toBeNull();
        await submit({ psn: 'PSN-A', code: 'SN-NEW' });
        const path = `${base}/orders/units/101/bind-final-sn`;
        expect(posts[0][0]).toBe(path);
        expect(posts[0][1]).toMatchObject({ code: 'SN-NEW', psn: 'PSN-A', action_id: 'bind_sn', cycle: 2 });
        expect(posts[0][1]).not.toHaveProperty('rescan');
        await click(cancel ? '取消待确认 SN' : '回扫确认最终 SN');
        expect((await find(dialog)).querySelector('[name="code"]')).toBeNull();
        await submit(cancel ? {} : { rescan: 'SN-NEW' });
        if (cancel) {
            expect(posts[1][0]).toBe(`${base}/orders/units/101/label-cancel`);
            expect(posts[1][1]).toMatchObject({ kind: 'cancel_bind_final_sn', step: 20, release: 92, cycle: 2 });
        } else {
            expect(posts[1][0]).toBe(path);
            expect(posts[1][1]).toMatchObject({ code: 'SN-NEW', rescan: 'SN-NEW', action_id: 'bind_sn' });
        }
    });

    it('拆除一个预装件后仍要求复扫在装原件与替换件', async () => {
        let saved;
        await mount('/mes/orders/18?unit=101&step=20', async (url, options) => {
            if (options.method === 'POST') {
                saved = JSON.parse(options.body);
                return json({});
            }
            const { data } = await traveler(url).json();
            data.reworks = [{ id: 12, status: 'awaiting_retest', target_step: 20, test_step: 30, claimed_by: 7 }];
            data.steps[1].reinspection = true;
            data.current.traveler = { stock_feeders: [{ key: 'module', quantity: 2, label: '模块' }] };
            data.passes = [{ id: 6, step_no: 20, cycle: 2, production_record: { stock_feeders: { module: ['PA-U-OLD'] } } }];
            return json(data);
        });
        await click('完工确认');
        await submit({ 'stock-module': 'PA-U-OLD PA-U-NEW' });
        expect(saved.stock_feeders).toEqual({ module: ['PA-U-OLD', 'PA-U-NEW'] });
    });

    it('失效签名需要重签，检验值或备注改动后先保存再允许签认', async () => {
        const mutual = { ...sheet, parameters: { ...sheet.parameters, sign_policy: 'mutual',
            items: [{ id: 'visual', type: 'boolean', label: '外观', required: true }] } };
        const stale = { role_type: 'mutual', action_id: sheet.id };
        const inspection = { step: 20, cycle: 2, sheets: [mutual], items: [],
            signatures: [{ ...stale, signer_name: '旧签名人' }], gate: { stale_signatures: [stale] } };
        let saved;
        await mount('/mes/orders/18?unit=101&step=20', (url, options) => {
            if (url.pathname.endsWith('/inspection/record')) {
                saved = JSON.parse(options.body);
                return json(inspection);
            }
            return traveler(url, inspection);
        });
        const sign = await find(() => button('互检签名（需重签）'));
        expect(sign.disabled).toBe(false);
        expect(container.textContent).not.toContain('旧签名人');
        await click('是 / 合格');
        await type([...container.querySelectorAll('label')].find((row) => row.textContent === '外观备注').control, '无划痕');
        expect(sign.disabled).toBe(true);
        expect(container.textContent).toContain('请先保存检验修改后再签认');
        await click('保存过程检验');
        await submit();
        expect(saved.items).toEqual([{ item_id: 'visual', value: 'true', note: '无划痕' }]);
    });

    it.each(['open', 'sealed'])('仅质量权限可查询 %s 包装工位并移出容器，不能开箱或封箱', async (state) => {
        const path = `${base}/orders/units/101/packaging`;
        const writes = [];
        await mount('/mes/orders/18?unit=101&step=40&tab=packing', async (url, options) => {
            if (options.method === 'POST') {
                writes.push([url.pathname, JSON.parse(options.body)]);
                return json({});
            }
            if (url.pathname === path) return json({ station_id: null, station_choices: [8, 9] });
            const { data } = await traveler(url).json();
            data.route.steps[3].traveler = { pack_to_stock: true };
            Object.assign(data.steps[3], { station_id: null, station_choices: [] });
            data.packing = { state, carton_id: 4, carton: 'C-4', carton_open: state === 'open' };
            data.fqc = { passed: true };
            return json(data);
        }, ['execution.quality'], 'quality');
        const station = await find(() => [...container.querySelectorAll('label')].find((label) => label.textContent === '包装工位')?.control);
        expect(button('开新箱')).toBeUndefined();
        expect(button('封箱')).toBeUndefined();
        expect(button('移出容器').disabled).toBe(true);
        expect(button('移出容器').title).toContain('选择包装工位');
        expect(container.querySelector('a[href$="/packaging/labels/carton/4/pdf"]')).toBeTruthy();
        await select(station, '9');
        await type(container.querySelector('input[name="reason"]'), '质量抽检');
        await click('移出容器');
        expect(writes).toEqual([[`${path}/unpack`, { station_id: 9, reason: '质量抽检' }]]);
    });

    it.each([['execution.device', false], ['execution.ship', true], ['view work orders', true]])('%s 的包装标签按权限展示', async (permission, printable) => {
        await mount('/mes/orders/18?unit=101&step=40&tab=packing', async (url) => {
            const { data } = await traveler(url).json();
            data.packing = { state: 'sealed', carton_id: 7, pallet_id: 8 };
            return json(data);
        }, [permission]);
        const panel = await find(() => container.querySelector('#traveler-panel-packing'));
        expect(panel.textContent).toContain('包装状态');
        expect(panel.textContent.includes('打印标签')).toBe(printable);
        expect(panel.querySelectorAll('a[href*="/packaging/labels/"]')).toHaveLength(printable ? 5 : 0);
        expect(button('移出容器')).toBeUndefined();
    });

    it('已封箱可选择在用托盘上托、作废其他空箱并填写移出原因', async () => {
        const path = `${base}/orders/units/101/packaging`;
        const posts = [];
        await mount('/mes/orders/18?unit=101&step=40&tab=packing', async (url, options) => {
            if (options.method === 'POST') {
                posts.push([url.pathname, JSON.parse(options.body)]);
                return json({});
            }
            if (url.pathname === path) return json({ station_choices: [8], pallets: [{ id: 5, pallet_no: 'P-5', qty: 1 }],
                cartons: [{ id: 6, carton_no: 'C-6', qty: '0' }, { id: 8, carton_no: 'C-8', qty: '1' }] });
            const { data } = await traveler(url).json();
            data.route.steps[3].traveler = { pack_to_stock: true };
            Object.assign(data.steps[3], { station_id: null, station_choices: [] });
            data.packing = { state: 'sealed', carton_id: 4, carton: 'C-4' };
            data.fqc = { passed: true };
            return json(data);
        });
        expect((await find(() => button('本箱上托'))).disabled).toBe(true);
        expect(button('本箱上托').title).toContain('选择在用托盘');
        const pallet = [...container.querySelectorAll('label')].find((label) => label.textContent === '选择在用托盘').control;
        await select(pallet, '5');
        await click('本箱上托');
        await click('作废空箱');
        await type(container.querySelector('input[name="reason"]'), '装箱错误');
        await click('移出容器');
        expect(posts).toEqual([
            [`${path}/cartons/4/pallet`, { station_id: 8, pallet_id: 5 }],
            [`${path}/cartons/6/discard`, { station_id: 8 }],
            [`${path}/unpack`, { station_id: 8, reason: '装箱错误' }],
        ]);
    });

    it('流转卡对建台数量、可放行缺件和检验值分别解释禁用原因', async () => {
        const inspection = { step: 20, cycle: 2, sheets: [sheet], signatures: [], items: [], gate: { ng_items: [], ng_ipqc_items: [] } };
        await mount('/mes/orders/18?unit=101&step=20', async (url) => {
            const { data } = await traveler(url, inspection).json();
            return json({ ...data, launch_capacity: 0, remaining_bom: [] });
        });
        await find(() => button('保存过程检验'));
        for (const [name, hint] of [['首站发号/建台', '已无可建台数量'], ['新增欠料放行', '没有可放行的缺件'], ['保存过程检验', '录入或修改']]) {
            expect(button(name).disabled).toBe(true);
            expect(button(name).title).toContain(hint);
        }
        await type(container.querySelector('input[aria-label="实际宽度"]'), 'abc');
        expect(button('保存过程检验').title).toContain('格式');
        await type(container.querySelector('input[aria-label="实际宽度"]'), '123456789012.000001');
        expect(button('保存过程检验').title).toBe('');
        expect(button('保存过程检验').disabled).toBe(false);
    });

    it('让步后保留原始 NG，按当前门禁决定是否提示冻结', async () => {
        const inspection = { step: 20, cycle: 2, sheets: [sheet], signatures: [],
            items: [{ action_id: 'dimension', item_id: 'width', numeric_value: '1', verdict: 'ng' }],
            gate: { ng_items: [], ng_ipqc_items: [] } };
        await mount('/mes/orders/18?unit=101&step=20', (url) => traveler(url, inspection));
        await find(() => button('保存过程检验'));
        expect(button('NG 冻结')).toBeUndefined();
    });

    it('普通操作员录 NG 后不显示 NG 冻结按钮并提示通知质量员', async () => {
        const inspection = { step: 20, cycle: 2, sheets: [sheet], signatures: [],
            items: [{ action_id: 'dimension', item_id: 'width', numeric_value: '1', verdict: 'ng' }],
            gate: { ng_items: [{ action_id: 'dimension', item_id: 'width' }], ng_ipqc_items: [] } };
        await mount('/mes/orders/18?unit=101&step=20', (url) => traveler(url, inspection), ['execution.operate']);
        await find(() => button('保存过程检验'));
        expect(button('NG 冻结')).toBeUndefined();
        expect(container.textContent).toContain('已记录 NG 检验结果，请通知质量员复判处理');
    });

    it('质量员查看 NG 检验结果时可见 NG 冻结按钮', async () => {
        const inspection = { step: 20, cycle: 2, sheets: [sheet], signatures: [],
            items: [{ action_id: 'dimension', item_id: 'width', numeric_value: '1', verdict: 'ng' }],
            gate: { ng_items: [{ action_id: 'dimension', item_id: 'width' }], ng_ipqc_items: [] } };
        await mount('/mes/orders/18?unit=101&step=20', (url) => traveler(url, inspection), ['execution.quality']);
        await find(() => button('NG 冻结'));
        expect(button('NG 冻结')).toBeTruthy();
    });

    it.each(['active', 'ready'])('已签收返工时，%s 工序只能查看检验记录，不能签名或保存本组作业', async (state) => {
        const inspection = {
            step: 20, cycle: 2, signatures: [],
            sheets: [{ ...sheet, parameters: { ...sheet.parameters, sign_policy: 'both', supervisor_sign: true,
                items: [{ ...sheet.parameters.items[0], ipqc_verify: true, photo_policy: 'optional' }] } }],
            items: [{ action_id: 'dimension', item_id: 'width', numeric_value: '123456789012.000001', verdict: 'ok' }],
        };
        await mount('/mes/orders/18?unit=101&step=20&tab=steps', async (url) => {
            const { data } = await traveler(url, inspection).json();
            Object.assign(data.steps[1], { state, reinspection: true,
                actions: [{ id: 'setting', kind: 'record_field', name: '工位设定' }] });
            data.current.traveler = { stock_feeders: [{ key: 'module', label: '模块', quantity: 2 }] };
            data.reworks = [{ id: 9, status: 'claimed', target_step: 20, test_step: 30 }];
            return json(data);
        }, ['execution.operate', 'execution.quality', 'execution.supervise']);
        await find(() => container.textContent.includes('已签收返工'));
        expect(container.textContent).toContain('在工位终端扫码换件');
        expect(button('完工确认')).toBeUndefined();
        expect(container.textContent).toContain('实际宽度');
        expect(container.querySelector('input[aria-label="实际宽度"]')).toBeNull();
        expect(container.querySelector('input[aria-label="实际宽度 IPQC 复核"]')).toBeNull();
        for (const label of ['保存过程检验', '自检签名', '互检签名', '主管签认', '上传照片', '手机拍照二维码', '保存本组作业记录']) {
            expect(button(label)).toBeUndefined();
        }
    });

    it('saves a station action group through the focused MES JSON endpoint', async () => {
        const saveGroup = vi.fn(() => json({ unit: units[0], result: null }));
        await mount('/mes/orders/18?unit=101&step=20&tab=steps', async (url, options) => {
            if (url.pathname === `${base}/orders/execution/station-actions`) return saveGroup(options);
            const response = await traveler(url).json();
            response.data.steps.find(({ number }) => number === 20).actions = [
                { id: 'setting', kind: 'record_field', name: '工位设定' },
            ];
            return Response.json(response);
        });
        await find(() => button('保存本组作业记录'));
        await click('保存本组作业记录');
        await submit({ 'record-setting': 'SYN-GAUGE' });
        expect(saveGroup).toHaveBeenCalledTimes(1);
        const request = saveGroup.mock.calls[0][0];
        expect(request.method).toBe('POST');
        expect(request.headers.get('Idempotency-Key')).toMatch(/^[0-9a-f-]{36}$/i);
        expect(JSON.parse(request.body)).toEqual({
            unit_id: 101, step: 20, cycle: 2, release: 92, station_id: '8', checks: [], records: { setting: 'SYN-GAUGE' },
        });
    });

    it('preserves tab=testing, step and unrelated query parameters on unit switches and browser Back', async () => {
        await mount('/mes/orders/18?unit=101&step=30&tab=testing&origin=scan', traveler);
        const tab = await find(() => button('测试与报告'));
        expect(tab.getAttribute('aria-selected')).toBe('true');
        const previousLength = window.history.length;

        await select(container.querySelector('select'), '102');
        expect(Object.fromEntries(new URLSearchParams(globalThis.location.search))).toEqual({
            unit: '102', step: '30', tab: 'testing', origin: 'scan',
        });
        expect(window.history.length).toBe(previousLength + 1);
        expect(tab.getAttribute('aria-selected')).toBe('true');
        expect(container.querySelector('[role=tabpanel]').textContent).toContain('工序 30 · 电气测试');

        await act(async () => window.history.back());
        await find(() => new URLSearchParams(globalThis.location.search).get('unit') === '101'
            && container.querySelector('select')?.value === '101');
        expect(globalThis.location.search).toContain('step=30&tab=testing');
    });

    it('switches to the new unit’s active step if a release has retired the prior step', async () => {
        await mount('/mes/orders/18?unit=101&step=30&tab=testing', traveler);
        await select(await find(() => container.querySelector('select')), '103');
        const search = new URLSearchParams(globalThis.location.search);
        expect([search.get('unit'), search.get('step'), search.get('tab')]).toEqual(['103', '20', 'testing']);
        expect(button('测试与报告').getAttribute('aria-selected')).toBe('true');
        expect(container.textContent).toContain('本台没有原工序，已定位到工序 20');
    });

    it('redirects away from a waiting step to the new unit active step on unit switch', async () => {
        await mount('/mes/orders/18?unit=101&step=40&tab=steps', traveler);
        await select(await find(() => container.querySelector('select')), '102');
        const search = new URLSearchParams(globalThis.location.search);
        expect([search.get('unit'), search.get('step'), search.get('tab')]).toEqual(['102', '20', 'steps']);
        expect(container.querySelector('[role=tabpanel]').textContent).toContain('工序 20 · 尺寸检验');
    });

    it('focuses a DAG node in place using history replacement, including a parallel branch and the merge', async () => {
        await mount('/mes/orders/18?unit=101&step=20&tab=steps', traveler);
        const dag = await find(() => container.querySelector('[aria-label="工序流转图"]'));
        expect(dag.textContent).toContain('并行工序');
        expect(dag.textContent).toContain('第 2 轮');
        const merge = [...dag.querySelectorAll('button')].find((row) => row.textContent.includes('合流封装'));
        expect(merge.textContent).toContain('前序 20 / 30');
        const previousLength = window.history.length;
        await act(async () => merge.click());
        expect(new URLSearchParams(globalThis.location.search).get('step')).toBe('40');
        expect(window.history.length).toBe(previousLength);
        expect(merge.getAttribute('aria-pressed')).toBe('true');
        expect(container.querySelector('[role=tabpanel]').textContent).toContain('工序 40 · 合流封装');
    });

    it('posts exact decimal strings, shows the live verdict, and compares a past cycle in read-only cells', async () => {
        const inspection = {
            step: 20, cycle: 2, sheets: [sheet], items: [], evidences: [], signatures: [],
            previous_cycles: [{
                cycle: 1, items: [{ id: 3, action_id: 'dimension', item_id: 'width', numeric_value: '123456789012.000003', verdict: 'ng' }],
                evidences: [], signatures: [],
            }],
        };
        let recorded;
        await mount('/mes/orders/18?unit=101&step=20&tab=steps', (url, options) => {
            if (url.pathname.endsWith('/inspection/record')) {
                recorded = JSON.parse(options.body);
                inspection.items = recorded.items.map((item) => ({ id: 4, action_id: 'dimension', item_id: item.item_id, numeric_value: item.value, verdict: 'ok' }));
                return json(inspection);
            }
            return traveler(url, inspection);
        });
        const input = await find(() => container.querySelector('input[aria-label="实际宽度"]'));
        expect(input.type).toBe('text');
        await type(input, '123456789012.000003');
        expect(input.closest('.rounded-lg').textContent).toContain('NG');
        await type(input, '123456789012.000001');
        expect(input.closest('.rounded-lg').textContent).toContain('OK');
        await click('保存过程检验');
        await submit();
        expect(recorded).toEqual({
            action_id: 'dimension', cycle: 2, release: 92, station_id: '8', step: 20,
            items: [{ item_id: 'width', value: '123456789012.000001' }],
        });
        await select(container.querySelector('select[id^=history]'), '1');
        const table = container.querySelector('table[aria-label="历史轮次对比"]');
        expect(table.textContent).toContain('第 1 轮 · 只读');
        expect(table.textContent).toContain('123456789012.000003');
        expect(table.textContent).toContain('123456789012.000001');
        expect(table.querySelector('input')).toBeNull();
    });

    it.each([
        [false, false, ['session', 'badge', 'password', 'pin']],
        [false, true, ['password', 'pin', 'badge']],
        [true, false, ['session', 'badge', 'password', 'pin']],
        [true, true, ['password', 'pin', 'badge']],
    ])('offers the correct Quality mutual signing methods with badge=%s and reauthentication=%s', async (badged, reauth, methods) => {
        const mutual = { ...sheet, parameters: { ...sheet.parameters, sign_policy: 'mutual', mutual_reauth: reauth } };
        const inspection = { step: 20, cycle: 2, sheets: [mutual], items: [], signatures: [] };
        let signed;
        await mount('/mes/orders/18?unit=101&step=20', (url, options) => {
            if (url.pathname.endsWith('/inspection/sign')) {
                signed = JSON.parse(options.body);
                return json(inspection);
            }
            return traveler(url, inspection);
        }, ['execution.quality'], 'Quality', badged);
        await click('互检签名');
        const form = (await find(dialog)).querySelector('form');
        const method = form.elements.namedItem('quality_method');
        expect([...method.options].map((option) => option.value)).toEqual(methods);
        expect(method.value).toBe(methods[0]);
        if (!reauth) expect(form.elements.namedItem('badge_code')).toBeNull();
        if (!reauth) expect(form.elements.namedItem('quality_credential')).toBeNull();
        await select(method, 'badge');
        expect(form.elements.namedItem('badge_code').required).toBe(true);
        expect(form.elements.namedItem('quality_credential')).toBeNull();
        await select(method, 'pin');
        expect(form.elements.namedItem('badge_code').required).toBe(false);
        expect(form.elements.namedItem('quality_credential').required).toBe(true);
        await select(method, methods[0]);
        if (reauth) expect(form.elements.namedItem('badge_code').required).toBe(false);
        const credentials = reauth ? { quality_credential: 'test-password', ...(!badged && { badge_code: 'OTHER-STAFF' }) } : {};
        await submit(credentials);
        expect(signed).toEqual({
            step: 20, cycle: 2, release: 92, station_id: '8', action_id: sheet.id,
            role: 'mutual', quality_method: methods[0], ...credentials,
        });
    });

    it('流转卡先压缩超大检验照片再提交，保持工序和检验项上下文', async () => {
        const camera = { ...sheet, parameters: { ...sheet.parameters, items: [{ ...sheet.parameters.items[0], photo_policy: 'required' }] } };
        const inspection = { step: 20, cycle: 2, sheets: [camera], items: [], signatures: [], evidences: [] };
        const photo = new File(['原始照片'], 'large.png', { type: 'image/png' });
        Object.defineProperty(photo, 'size', { value: 9 * 1024 * 1024 });
        const bitmap = { width: 4096, height: 2048, close: vi.fn() };
        vi.stubGlobal('createImageBitmap', vi.fn().mockResolvedValue(bitmap));
        // jsdom has no camera picker. Supply the selected File to the form.
        vi.stubGlobal('FormData', class extends FormData {
            constructor(form) {
                super(form);
                if (form?.elements.namedItem('photo')) this.set('photo', photo);
            }
        });
        const context = vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage: vi.fn() });
        const encoder = vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type) => done(new Blob(['jpg'], { type })));
        let uploaded;
        try {
            await mount('/mes/orders/18?unit=101&step=20', (url, options) => {
                if (url.pathname.endsWith('/inspection/evidence')) {
                    uploaded = options.body;
                    return json({});
                }
                return traveler(url, inspection);
            });
            await click('上传照片');
            const form = (await find(dialog)).querySelector('form');
            await act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
            expect(uploaded.get('photo')).toMatchObject({ name: 'large.jpg', type: 'image/jpeg', size: 3 });
            expect(Object.fromEntries(uploaded)).toMatchObject({ action_id: sheet.id, item_id: 'width', step: '20', cycle: '2' });
            expect(bitmap.close).toHaveBeenCalledOnce();
        } finally {
            context.mockRestore();
            encoder.mockRestore();
        }
    });

    async function openPhotoPreview(setIntervalSpy, lifetime = 60_000) {
        const camera = { ...sheet, parameters: { ...sheet.parameters, items: [{ ...sheet.parameters.items[0], photo_policy: 'required' }] } };
        const photo = { action_id: sheet.id, item_id: 'width', id: 1, filename: 'width.jpg', url: '/width.jpg' };
        const inspection = { step: 20, cycle: 2, sheets: [camera], items: [], signatures: [], evidences: [photo] };
        const read = vi.fn((url) => traveler(url, inspection));
        await mount('/mes/orders/18?unit=101&step=20', (url) => {
            if (url.pathname.endsWith('/inspection/mobile-token')) return json({
                upload_url: '/mes/mobile-upload#token=photo', expires_at: new Date(Date.now() + lifetime).toISOString(),
            });
            return read(url);
        });
        await click('手机拍照二维码');
        await find(dialog);
        read.mockClear();
        await submit();
        expect(dialog().textContent).toContain('当前通过本机地址访问');
        expect(dialog().textContent).toContain('手机扫码无法连通本机地址，请改用局域网 IP 或域名打开后再生成二维码。');
        expect(dialog().querySelector('svg[aria-label="手机上传二维码"]')).toBeTruthy();
        const index = setIntervalSpy.mock.calls.findIndex(([, delay]) => delay === 2500);
        expect(index).toBeGreaterThanOrEqual(0);
        const [poll] = setIntervalSpy.mock.calls[index];
        const timer = setIntervalSpy.mock.results[index].value;
        return { inspection, photo, read, poll, timer };
    }

    it('polls every 2500 ms without overlap until a new active photo arrives for this item', async () => {
        const setIntervalSpy = vi.spyOn(globalThis, 'setInterval');
        const clearIntervalSpy = vi.spyOn(globalThis, 'clearInterval');
        try {
            const { inspection, photo, read, poll, timer } = await openPhotoPreview(setIntervalSpy);
            inspection.evidences.push({ ...photo, id: 2, invalidated_at: '2026-01-01' },
                { ...photo, id: 3, item_id: 'length' }, { ...photo, id: 4, action_id: 'other' });
            let complete;
            read.mockImplementationOnce((url) => new Promise((resolve) => { complete = () => resolve(traveler(url, inspection)); }));
            expect(read).not.toHaveBeenCalled();
            await act(async () => poll());
            expect(read).toHaveBeenCalledTimes(1);
            await act(async () => poll());
            expect(read).toHaveBeenCalledTimes(1);
            await act(async () => complete());
            expect(dialog().textContent).not.toContain('照片已收到');
            expect(clearIntervalSpy).not.toHaveBeenCalledWith(timer);
            inspection.evidences.push({ ...photo, id: 5 });
            await act(async () => poll());
            expect(read).toHaveBeenCalledTimes(2);
            expect(dialog().textContent).toContain('照片已收到');
            expect(dialog().querySelector('svg[aria-label="手机上传二维码"]')).toBeNull();
            expect(clearIntervalSpy).toHaveBeenCalledWith(timer);
        } finally {
            clearIntervalSpy.mockRestore();
            setIntervalSpy.mockRestore();
        }
    });

    it('手机照片轮询临时失败后保留二维码并继续接收回执', async () => {
        const interval = vi.spyOn(globalThis, 'setInterval');
        try {
            const { inspection, photo, read, poll } = await openPhotoPreview(interval);
            read.mockRejectedValueOnce(new Error('网络中断'));
            await act(async () => poll());
            expect(dialog().querySelector('svg[aria-label="手机上传二维码"]')).toBeTruthy();
            inspection.evidences.push({ ...photo, id: 2 });
            await act(async () => poll());
            expect(read).toHaveBeenCalledTimes(2);
            expect(dialog().textContent).toContain('照片已收到');
        } finally {
            interval.mockRestore();
        }
    });

    it('stops polling when the mobile grant expires', async () => {
        const baseNow = Date.now();
        const now = vi.spyOn(Date, 'now').mockReturnValue(baseNow);
        const setTimeoutSpy = vi.spyOn(globalThis, 'setTimeout');
        const setIntervalSpy = vi.spyOn(globalThis, 'setInterval');
        const clearIntervalSpy = vi.spyOn(globalThis, 'clearInterval');
        try {
            const { read, poll, timer } = await openPhotoPreview(setIntervalSpy, 3000);
            const [expire] = setTimeoutSpy.mock.calls.find(([, delay]) => delay === 3000);
            await act(async () => poll());
            expect(read).toHaveBeenCalledTimes(1);
            expect(clearIntervalSpy).not.toHaveBeenCalledWith(timer);
            now.mockReturnValue(baseNow + 3500);
            await act(async () => expire());
            expect(dialog().textContent).toContain('二维码已过期');
            expect(clearIntervalSpy).toHaveBeenCalledWith(timer);
            expect(read).toHaveBeenCalledTimes(1);
        } finally {
            clearIntervalSpy.mockRestore();
            setIntervalSpy.mockRestore();
            setTimeoutSpy.mockRestore();
            now.mockRestore();
        }
    });

    it('clears the poll timer on close while retaining the immediate manual refresh', async () => {
        const setIntervalSpy = vi.spyOn(globalThis, 'setInterval');
        const clearIntervalSpy = vi.spyOn(globalThis, 'clearInterval');
        try {
            const { read, timer } = await openPhotoPreview(setIntervalSpy);
            await act(async () => dialog().querySelector('button[aria-label="关闭"]').click());
            expect(read).toHaveBeenCalledTimes(1);
            expect(clearIntervalSpy).toHaveBeenCalledWith(timer);
        } finally {
            clearIntervalSpy.mockRestore();
            setIntervalSpy.mockRestore();
        }
    });

    it('requires a personal FQC challenge before sending the selected PIN and signed checks', async () => {
        const submissions = [];
        let passed = false;
        await mount('/mes/orders/18?unit=101&step=20&tab=quality', async (url, options) => {
            if (url.pathname === `${base}/trace/search`) return json({ history: [] });
            if (options.method === 'POST') {
                submissions.push([url.pathname, JSON.parse(options.body)]);
                if (url.pathname.endsWith('/signature')) return json({
                    challenge: 'frozen-challenge', expires_at: new Date(Date.now() + 120_000).toISOString(), methods: ['pin', 'password'],
                });
                passed = true;
                return json({ receipt: { verified: true } });
            }
            const payload = await traveler(url).json();
            payload.data.route.fqc = ['铭牌确认'];
            payload.data.fqc = { passed, checks: passed ? ['铭牌确认'] : [] };
            return Response.json(payload);
        });
        await click('FQC 终检放行');
        await act(async () => dialog().querySelector('input[type=checkbox]').click());
        await submit();
        expect(dialog().textContent).toMatch(/本人签字核验剩余 (119|120) 秒/);
        await submit({ quality_credential: '1234' });
        expect(submissions).toEqual([
            [`${base}/quality/fqc/signature`, { unit_id: 101, checks: ['铭牌确认'] }],
            [`${base}/quality/fqc`, { unit_id: 101, checks: ['铭牌确认'],
                quality_challenge: 'frozen-challenge', quality_method: 'pin', quality_credential: '1234' }],
        ]);
        await find(() => container.textContent.includes('已签字放行'));
    });
});

describe('办公室工单与预装', () => {
    async function openOrders(permissions, accountType = 'user') {
        await mount('/mes/orders', (url) => {
            if (url.pathname === `${base}/planning/options`) return json({ lines: [order.line] });
            if (url.pathname === `${base}/orders`) return json([order]);
        }, permissions, 'operator', false, { accountType });
        await find(() => container.querySelector('tbody'));
    }

    async function openCommands() {
        await act(async () => {
            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }));
        });
        return find(() => container.querySelector('[aria-label="命令面板"]'));
    }

    it.each(['工具栏', '命令面板'])('有建单和计划页权限时可从%s下达生产工单', async (entry) => {
        await openOrders(['create work orders', 'view work orders']);
        const toolbar = container.querySelector('.ws-topbar');
        const release = button('下达生产工单', toolbar);
        expect(release.classList.contains('mes-button--primary')).toBe(true);
        expect(release.querySelector('svg')).toBeTruthy();
        await click('下达生产工单', entry === '工具栏' ? toolbar : await openCommands());
        await find(() => container.querySelector('h1')?.textContent === '生产计划');
        expect(window.location.pathname).toBe('/mes/planning');
    });

    it.each([
        ['仅可查看工单', ['view work orders']],
        ['可编辑但不可创建工单', ['view work orders', 'edit work orders']],
        ['有建单权限但工位账号不可进入计划页', ['create work orders', 'view work orders'], 'workstation'],
    ])('%s时隐藏下达按钮和命令', async (_, permissions, accountType) => {
        await openOrders(permissions, accountType);
        expect(button('下达生产工单', container.querySelector('.ws-topbar'))).toBeUndefined();
        const palette = await openCommands();
        expect(palette.textContent).toContain('刷新工单列表');
        expect(palette.textContent).not.toContain('下达生产工单');
    });

    it('renders Chinese order states and submits the corresponding status filters', async () => {
        const states = [
            ['PAUSED', '已暂停'], ['BLOCKED', '异常阻塞'], ['CHANGE_HOLD', '变更冻结'], ['REJECTED', '已驳回'],
        ];
        const rows = states.map(([status], index) => ({
            ...order, id: index + 1, order_no: `WO-${index + 1}`, execution_release_id: null, status,
        }));
        const filters = [];
        await mount('/mes/orders', (url) => {
            if (url.pathname === `${base}/planning/options`) return json({ lines: [order.line] });
            const status = url.searchParams.get('status');
            filters.push(status);
            return json(rows.filter((row) => !status || row.status === status));
        }, ['view work orders']);
        const body = await find(() => container.querySelector('tbody'));
        const selectStatus = container.querySelector('option[value="blocked"]').closest('select');
        for (const [status, label] of states) {
            expect(body.textContent).toContain(label);
            expect(body.textContent).not.toContain(status);
            expect(selectStatus.querySelector(`option[value="${status.toLowerCase()}"]`).textContent).toBe(label);
        }
        for (const [status] of states) {
            await select(selectStatus, status.toLowerCase());
            expect(filters.at(-1)).toBe(status);
        }
    });

    it('keeps the previous rows visible while a realtime update is pending', async () => {
        let nudge;
        const channel = {
            listen: (_, handler) => { nudge = handler; },
            on: vi.fn(), off: vi.fn(), stopListening: vi.fn(),
        };
        vi.stubGlobal('Echo', { private: () => channel, leave: vi.fn() });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        let finish;
        const row = { ...order, execution_release_id: null };
        let reads = 0;
        try {
            await mount('/mes/orders', (url) => {
                if (url.pathname === `${base}/planning/options`) return json({ lines: [] });
                if (++reads === 1) return json([row]);
                return new Promise((resolve) => { finish = resolve; });
            }, ['view work orders']);
            const table = await find(() => container.querySelector('table'));
            await act(async () => nudge());
            expect(container.querySelector('table')).toBe(table);
            expect(container.textContent).not.toContain('正在读取工单…');
            await act(async () => finish(json([{ ...row, status: 'BLOCKED' }])));
            expect(table.querySelector('tbody').textContent).toContain('异常阻塞');
        } finally {
            hidden.mockRestore();
        }
    });

    it('lists linked travelers and finds an order by its exact serial number with status and line filters', async () => {
        const listQueries = [];
        await mount('/mes/orders', (url) => {
            if (url.pathname === `${base}/planning/options`) return json({ lines: [order.line] });
            if (url.pathname === `${base}/orders`) {
                listQueries.push(Object.fromEntries(url.searchParams));
                return json(url.searchParams.has('search') ? [] : [{ ...order, held_qty: 1, route_version: 4 }], { last_page: 1 });
            }
            if (url.pathname === `${base}/trace/search`) return json({ unit: { ...units[0], order_id: order.id } });
            return traveler(url);
        });
        const link = await find(() => container.querySelector('a[href="/mes/orders/18"]'));
        expect(link.textContent).toBe('打开电子流转卡');
        await find(() => container.textContent.includes('冻结 1 台') && container.textContent.includes('路线 V4'));
        expect(fetch.mock.calls.some(([url]) => String(url).includes('/traveler'))).toBe(false);
        await click('卡片');
        await select(container.querySelectorAll('select')[0], '4');
        await select(container.querySelectorAll('select')[1], 'in_progress');
        await type(container.querySelector('input[type=search]'), 'SN-A');
        await click('搜索');
        expect(listQueries.at(-1)).toMatchObject({ line_id: '4', status: 'IN_PROGRESS', search: 'SN-A' });
        expect(await find(() => container.querySelector('a[href="/mes/orders/18"]'))).toBeTruthy();
    });

    const stockPath = '/execution/preassembly/semi-finished';
    const box = { id: 201, serial_no: 'BOX/A+01', order_no: 'WO-BOX', work_order_id: 26,
        material: { id: 71, code: 'CTRL', name: '控制箱' }, completed_at: '2026-12-20 08:20:00', lifecycle_status: 'pending', can_store: true };
    const warehouse = { id: 5, code: 'SF-WH', name: '半成品仓' };
    const location = { id: 9, code: 'BIN-SF', name: '预装区', warehouse_id: warehouse.id,
        warehouse_code: warehouse.code, warehouse_name: warehouse.name };
    const stocked = { ...box, lifecycle_status: 'stocked', location, warehouse, lot: { lot_number: 'SF-WO-BOX' },
        document: { document_no: 'MR-001' }, received_at: '2026-12-20 08:30:00' };
    const installed = { ...stocked, id: 202, serial_no: 'BOX-02', lifecycle_status: 'installed',
        parent: { id: 101, serial_no: 'MAIN#01', work_order_id: 18, order_no: 'WO-018' } };
    const ledger = { summary: { pending: 1, stocked: 0, installed: 1 }, can_store: true, locations: [location],
        pending_units: [box], stocked_units: [installed] };

    it('默认打开半成品工作台，按原 SN 追溯并扫码入库，成功后刷新两张台账', async () => {
        const requests = [];
        let received = false;
        await mount('/mes/preassembly', (url, { method, body }) => {
            const path = url.pathname.slice(base.length);
            requests.push([path, body && JSON.parse(body)]);
            if (method === 'POST') {
                received = true;
                return json(stocked);
            }
            return json(received ? { ...ledger, summary: { pending: 0, stocked: 1, installed: 1 },
                pending_units: [], stocked_units: [stocked, installed] } : ledger);
        }, ['execution.operate', 'view work orders']);

        const pending = await find(() => container.querySelector('table[aria-label="待入库半成品"]'));
        expect(container.querySelector('h1').textContent).toBe('半成品与预装工作台');
        expect(container.querySelector('[role="tab"][aria-selected="true"]').textContent).toBe('半成品入库与库存台账');
        expect([...container.querySelectorAll('.ws-stat strong')].map((node) => node.textContent)).toEqual(['1', '0', '1']);
        expect(pending.querySelector('a[href="/mes/trace?type=serial&q=BOX%2FA%2B01"]').textContent).toBe(box.serial_no);
        expect(pending.querySelector('a[href="/mes/orders/26"]').textContent).toBe(box.order_no);
        const table = container.querySelector('table[aria-label="半成品 SN 台账"]');
        expect(table.textContent).toContain('已安装');
        expect(table.querySelector('a[href="/mes/trace?type=serial&q=MAIN%2301"]').textContent).toBe('MAIN#01');
        expect(table.querySelector('a[href="/mes/orders/18"]').textContent).toBe('WO-018');

        await click('扫码入库');
        expect(dialog().textContent).toContain(box.serial_no);
        expect(dialog().textContent).toContain('半成品仓 · SF-WH');
        expect(dialog().querySelector('select, [role=combobox], [name=warehouse_id]')).toBeNull();
        expect(dialog().querySelector('input[name=location_code]').value).toBe('BIN-SF');
        await submit();
        await find(() => container.textContent.includes('暂无待入库半成品'));
        expect(requests).toEqual([[stockPath, undefined], ['/execution/units/201/semi-finished-store', { location_code: 'BIN-SF' }], [stockPath, undefined]]);
        expect([...container.querySelectorAll('.ws-stat strong')].map((node) => node.textContent)).toEqual(['0', '1', '1']);
        const receipt = container.querySelector('table[aria-label="半成品 SN 台账"] tbody tr');
        for (const text of ['BOX/A+01', '已入库', 'SF-WO-BOX', '半成品仓 / BIN-SF', 'MR-001']) expect(receipt.textContent).toContain(text);
        expect(button('扫码入库')).toBeUndefined();
    });

    it('多个半成品仓按扫码或点选的库位自动匹配仓库，只提交库位码', async () => {
        const second = { id: 10, code: 'BIN-B', name: '二号区', warehouse_id: 6, warehouse_name: '半成品二仓', warehouse_code: 'SF-B' };
        const writes = [];
        await mount('/mes/preassembly', (_, { method, body }) => {
            if (method !== 'POST') return json({ ...ledger, locations: [location, second] });
            writes.push(JSON.parse(body));
            return json(stocked);
        });
        await click('扫码入库');
        const modal = dialog();
        const field = modal.querySelector('input[name=location_code]');
        expect(field.value).toBe('');
        expect(modal.querySelector('select, [role=combobox], [name=warehouse_id]')).toBeNull();
        await type(field, ' BIN-SF ');
        expect(modal.textContent).toContain('半成品仓 · SF-WH');
        expect(button('BIN-SF · 预装区 · 半成品仓', modal).getAttribute('aria-pressed')).toBe('true');
        await click('BIN-B · 二号区 · 半成品二仓', modal);
        expect(field.value).toBe('BIN-B');
        expect(modal.textContent).toContain('半成品二仓 · SF-B');
        expect(writes).toEqual([]);
        await submit();
        expect(writes).toEqual([{ location_code: 'BIN-B' }]);
    });

    it('阻止空库位和重复扫码，拒绝时保留入库对话框及明确原因', async () => {
        let resolve;
        const save = vi.fn(() => new Promise((done) => { resolve = done; }));
        await mount('/mes/preassembly?tab=semi_finished', (_, { method }) => method === 'POST' ? save() : json(ledger));
        await click('扫码入库');
        await submit({ location_code: '   ' });
        expect(dialog().textContent).toContain('请扫描或输入半成品库位码。');
        expect(save).not.toHaveBeenCalled();
        await submit({ location_code: 'BIN-OLD' });
        expect(button('正在入库…', dialog()).disabled).toBe(true);
        await act(async () => dialog().querySelector('form').requestSubmit());
        expect(save).toHaveBeenCalledTimes(1);
        const message = '该半成品已在其他库位入库。';
        await act(async () => resolve(Response.json({ message }, { status: 422 })));
        expect(dialog().querySelector('[role=alert]').textContent).toContain(message);
        expect(button('确认入库', dialog()).disabled).toBe(false);
    });

    it('只读角色可独立翻页与查询，切换预装台账保留其他网址参数', async () => {
        const reads = [];
        await mount('/mes/preassembly?source=orders', (url) => {
            if (url.pathname.endsWith('/batches')) return json([]);
            const query = Object.fromEntries(url.searchParams);
            reads.push(query);
            return json({ ...ledger, can_store: false, pagination: {
                pending: { page: Number(query.pending_page), last_page: 2, total: 20 },
                stocked: { page: Number(query.stocked_page), last_page: 3, total: 30 },
            } });
        }, ['execution.quality']);
        await find(() => container.querySelector('table[aria-label="待入库半成品"]'));
        expect(button('扫码入库')).toBeUndefined();
        expect(container.querySelector('table a')).toBeNull();
        for (const label of ['待入库半成品', '半成品 SN 台账']) {
            const section = container.querySelector(`table[aria-label="${label}"]`).closest('section');
            await click('下一页', section);
        }
        expect(reads.at(-1)).toMatchObject({ pending_page: '2', stocked_page: '2' });
        await type(container.querySelector('input[type=search]'), ' BOX/A+01 ');
        await click('查询');
        expect(reads.at(-1)).toMatchObject({ q: 'BOX/A+01', pending_page: '1', stocked_page: '1' });
        await click('预装批次 PA-B-*');
        expect(Object.fromEntries(new URLSearchParams(window.location.search))).toEqual({ source: 'orders', tab: 'batches' });
        expect(container.textContent).toContain('暂无预装批次');
        await click('半成品入库与库存台账');
        expect(new URLSearchParams(window.location.search).get('tab')).toBe('semi_finished');
    });

    it('仅允许已放行单件入库，库位停用后禁用所有扫码操作', async () => {
        let locations = [location];
        await mount('/mes/preassembly', () => json({ ...ledger, locations,
            pending_units: [{ ...box, material: null, serial_no: null, psn: 'PSN-201', can_store: false, reason: '请先完成终检。' },
                { ...box, id: 203 }], stocked_units: [{ ...installed, parent: null }] }), ['execution.operate', 'receiving.receive']);
        await find(() => container.textContent.includes('请先完成终检。'));
        expect(container.textContent).toContain('PSN-201');
        expect(container.textContent).toContain('上级工单不可见');
        expect([...container.querySelectorAll('tbody button')].map((node) => node.disabled)).toEqual([true, false]);
        locations = [];
        await click('刷新');
        await find(() => container.textContent.includes('暂无可用的半成品库位'));
        expect(container.querySelector('a[href="/mes/warehouse/inventory?tab=bins"]').textContent).toBe('库存查询 → 库位管理');
        expect(container.textContent).toContain('创建或启用半成品仓及其非隔离库位');
        expect([...container.querySelectorAll('tbody button')].map((node) => node.disabled)).toEqual([true, true]);
    });

    it('creates, receives, inspects and allocates a preassembly batch using the API fields', async () => {
        const batch = { id: 8, code: 'PA-B-DEMO', item: 'PA-KIT', revision: 'A', revision_id: 41, workstation_id: 8,
            location: 5, work_order_id: 27, quantity: 1, received: 0, available: 0, status: 'open' };
        const requests = [];
        let created = false;
        let parts = [];
        let reservations = [];
        const catalog = { options: [{ option: 'a'.repeat(64), item_code: 'PA-KIT', revision: 'A', station_name: '预装工位' }],
            locations: [{ id: 5, code: 'PA-BIN' }, { id: 6, code: 'PA-HOLD', name: '质量隔离区', is_quarantine: true }] };
        await mount('/mes/preassembly?tab=batches', (url, { method, body }) => {
            const path = url.pathname.slice(base.length);
            if (method === 'POST') {
                requests.push([path, JSON.parse(body)]);
                if (path === '/preassembly/batches') created = true;
                if (path.endsWith('/receive')) {
                    parts = [{ id: 12, code: 'PA-U-DEMO', serial_no: 'BRANCH-SN', label_url: `${base}/preassembly/labels/PA-U-DEMO` }];
                    Object.assign(batch, { status: 'inspection', received: 1 });
                    return json({ batch, part: parts[0] });
                }
                if (path.endsWith('/inspect')) Object.assign(batch, { status: 'released', available: 1 });
                if (path === '/preassembly/allocations') {
                    reservations = [{ id: 16, release_id: 92, step_no: 30, feeder_key: 'preassembly', remaining_qty: 1 }];
                    batch.available = 0;
                }
                return json(batch);
            }
            if (path === '/orders') return json([order]);
            if (path === '/preassembly/catalog') return json({
                ...catalog, demands: url.searchParams.has('target_order') ? [
                    { target_order: 18, release: 92, step: 30, key: 'preassembly', product_revision_id: 41, station: 8, label: '通用件' },
                ] : [],
            });
            if (path === '/preassembly/batches/8') return json({ ...batch, parts, reservations });
            return json(created ? [batch] : [], { last_page: 1 });
        }, ['view work orders', 'create work orders', 'execution.operate', 'execution.quality']);

        await click('新建通用预装批次');
        await find(() => dialog()?.querySelector('option[value="5"]'));
        expect(dialog().querySelector('select[name=location] option[value="6"]')).toBeNull();
        await submit({ option: catalog.options[0].option, location: '5' });
        await click('完工接收入台账');
        await submit({ serial: 'BRANCH-SN' });
        await click('独立质量放行检验');
        await submit({ passed: 'yes', note: '独立检验合格' });
        await click('分配/预留给主工单');
        await type(dialog().querySelector('input'), 'WO-018');
        await click('查找主工单', dialog());
        await select(dialog().querySelector('select'), '18');
        await find(() => dialog()?.querySelector('select[name=demand] option[value="0"]'));
        await submit({ demand: '0', reason: '备料' });
        expect(requests).toEqual([
            ['/preassembly/batches', { option: 'a'.repeat(64), location: '5', quantity: '1', request_id: expect.stringMatching(/^[a-f0-9-]{36}$/) }],
            ['/preassembly/batches/8/receive', { serial: 'BRANCH-SN' }],
            ['/preassembly/batches/8/inspect', { passed: true, note: '独立检验合格' }],
            ['/preassembly/allocations', { batch: 8, quantity: '1', reason: '备料', target_order: 18, release: 92, step: 30, feeder: 'preassembly', request_id: expect.any(String) }],
        ]);
        await click('预装单件 PA-U-*');
        const label = await find(() => container.querySelector('a[href$="/labels/PA-U-DEMO"]'));
        expect(label.target).toBe('_blank');
        await click('工单预留分配');
        await find(() => container.textContent.includes('剩余预留 1 件'));
        expect(container.textContent).toContain('PA-B-DEMO · 预装 · 剩余预留 1 件');
    });

    it('仅有操作权限的拆离抽屉使用当前安装记录和主工单产线工位，无需追溯查询', async () => {
        const batch = { id: 8, code: 'PA-B-8', status: 'released' };
        const part = { id: 12, code: 'PA-U-12', bound_at: '2026-12-03', target_line_id: 4,
            binding: { id: 37, step_no: 20, order_no: 'WO-HOST', serial_no: 'HOST-SN', workstation_id: 9 } };
        const workstations = [{ id: 9, line_id: 4, code: 'WS-9', name: '并入' }, { id: 10, line_id: 5, code: 'WS-10', name: '其他线' }];
        const writes = [];
        await mount('/mes/preassembly?tab=parts', (url, options) => {
            if (options.method === 'POST') {
                writes.push([url.pathname, JSON.parse(options.body)]);
                return json({});
            }
            if (url.pathname.endsWith('/batches/8')) return json({ ...batch, parts: [part], workstations });
            return json([batch]);
        }, ['execution.operate']);
        await click('解绑/拆除（审计留痕）');
        const drawer = await find(dialog);
        expect(drawer.querySelector('[name="binding"]').value).toBe('37');
        expect(drawer.textContent).toContain('WO-HOST · HOST-SN · 工序 20 · WS-9');
        expect(drawer.textContent).not.toContain('其他线');
        expect(drawer.querySelector('[name="serial"]').value).toBe('');
        await submit({ serial: 'HOST-SN', reason: '返工拆件' });
        expect(writes).toEqual([[`${base}/preassembly/bindings/37/detach`, {
            serial: 'HOST-SN', station: '9', code: 'PA-U-12', reason: '返工拆件',
        }]]);
        expect(fetch.mock.calls.some(([url]) => url.includes('/trace/search'))).toBe(false);
    });

    it.each([null, 38])('历史预装单件按已有安装记录编号 %s 决定是否可提交', async (bindingId) => {
        const batch = { id: 7, code: 'PA-B-7', status: 'released' };
        const part = { id: 13, code: 'PA-U-13', bound_at: '2026-12-03', target_line_id: 4, binding_id: bindingId, step_no: 20 };
        await mount('/mes/preassembly?tab=parts', (url) => url.pathname.endsWith('/batches/7')
            ? json({ ...batch, parts: [part], workstations: [{ id: 9, line_id: 4, code: 'WS-9' }] }) : json([batch]), ['execution.operate']);
        await click('解绑/拆除（审计留痕）');
        const drawer = await find(dialog);
        expect(drawer.textContent).toContain(bindingId ? '记录 #38 · 工序 20' : '未找到可操作的安装记录或工位');
        expect(drawer.querySelector('button[type="submit"]').disabled).toBe(!bindingId);
        expect(fetch.mock.calls.some(([url]) => url.includes('/trace/search'))).toBe(false);
    });

    it('工单预留优先显示冻结路线标签，旧记录的默认需求项显示中文', async () => {
        const batch = { id: 8, code: 'PA-B-LABEL', status: 'released' };
        const reservations = [
            { id: 1, step_no: 10, feeder_key: 'install', feeder_label: '水泵并入', remaining_qty: 1 },
            { id: 2, step_no: 20, feeder_key: 'install', feeder_label: null, remaining_qty: 2 },
            { id: 3, step_no: 30, feeder_key: 'mount', remaining_qty: 3 },
        ];
        await mount('/mes/preassembly?tab=allocations', (url) => url.pathname.endsWith('/batches/8')
            ? json({ ...batch, reservations }) : json([batch]));
        await find(() => container.textContent.includes('剩余预留 3 件'));
        expect(container.textContent).toContain('水泵并入 · 剩余预留 1 件');
        expect(container.textContent).toContain('装机 · 剩余预留 2 件');
        expect(container.textContent).toContain('装配 · 剩余预留 3 件');
        expect(container.textContent).not.toMatch(/install|mount/);
    });

    it('预装快捷菜单保留批次、单件与分配卡片的真实标题', async () => {
        const batch = { id: 8, code: 'PA-B-DEMO', item: '配件', quantity: 1, received: 1, available: 0, status: 'released' };
        const detail = { ...batch, parts: [{ id: 12, code: 'PA-U-DEMO' }],
            reservations: [{ id: 16, target_order_no: 'WO-DEMO', step_no: 30, remaining_qty: 1 }] };
        await mount('/mes/preassembly?tab=batches', (url) => url.pathname.endsWith('/batches/8') ? json(detail) : json([batch]),
            ['view work orders', 'create work orders']);

        async function expectHeading(title) {
            const heading = await find(() => container.querySelector('.mes-card[tabindex="0"] h2'));
            expect(heading.textContent).toBe(title);
            expect(heading.textContent).not.toContain('右键或 Shift+F10 打开操作菜单');
        }
        await expectHeading(batch.code);
        await click('预装单件 PA-U-*');
        await expectHeading(detail.parts[0].code);
        await click('工单预留分配');
        await expectHeading('主工单 WO-DEMO · 工序 30');
    });

    it.each(['parts', 'allocations'])('%s 连续输入只发一次请求，取消过期查询且不派发其明细', async (tab) => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        let resolve;
        let signal;
        const queries = [];
        try {
            await mount('/mes/preassembly?tab=' + tab, (url, options) => {
                queries.push(url.searchParams.get('q') ?? url.pathname.split('/').at(-1));
                if (url.searchParams.get('q') === 'AB') {
                    signal = options.signal;
                    return new Promise((done) => { resolve = done; });
                }
                return json([]);
            }, ['view work orders']);
            const input = container.querySelector('input[type=search]');
            await type(input, 'A');
            await type(input, 'AB');
            await act(async () => vi.advanceTimersByTimeAsync(299));
            expect(queries).toEqual(['batches']);
            await act(async () => vi.advanceTimersByTimeAsync(1));
            expect(queries).toEqual(['batches', 'AB']);
            await type(input, 'ABC');
            expect(signal.aborted).toBe(true);
            await act(async () => resolve(json([{ id: 9 }])));
            await act(async () => vi.advanceTimersByTimeAsync(300));
            expect(queries).toEqual(['batches', 'AB', 'ABC']);
        } finally {
            vi.useRealTimers();
        }
    });

    it('只读台账保留列表展开，跨页签保留查询并显示库位码和主工单号', async () => {
        const batch = { id: 8, code: 'PA-B-DEMO', item: '配件', revision: 'A', location_code: 'CAB-B2', work_order_id: 27,
            quantity: 1, received: 1, available: 1, status: 'released' };
        const queries = [];
        let pending;
        const detail = { ...batch, parts: [{ id: 2, code: 'PA-U-DEMO', bound_at: '2026-12-11T12:00:00Z' }],
            reservations: [{ id: 3, target_order_no: 'WO-DEMO', step_no: 5, remaining_qty: 1 }] };
        let first = true;
        await mount('/mes/preassembly?tab=batches', (url) => {
            if (url.pathname.endsWith('/batches/8')) {
                if (!first) return json(detail);
                first = false;
                return new Promise((resolve) => { pending = () => resolve(json(detail)); });
            }
            queries.push(Object.fromEntries(url.searchParams));
            return json([batch], { last_page: 1 });
        }, ['view work orders']);
        await click('预装单件与标签');
        expect(container.textContent).toContain('CAB-B2');
        expect(container.textContent).toContain('正在读取本批次单件');
        expect(container.textContent).not.toContain('正在读取预装台账');
        await act(async () => pending());
        expect(container.textContent).toContain('PA-U-DEMO');
        expect(button('新建通用预装批次')).toBeUndefined();
        expect(button('分配/预留给主工单')).toBeUndefined();
        expect(button('解绑/拆除（审计留痕）')).toBeUndefined();
        await type(container.querySelector('input[type=search]'), 'DEMO');
        await click('预装单件 PA-U-*');
        expect(queries.at(-1)).toMatchObject({ q: 'DEMO', tab: 'parts' });
        await click('工单预留分配');
        expect(queries.at(-1)).toMatchObject({ q: 'DEMO', tab: 'allocations' });
        await find(() => container.textContent.includes('WO-DEMO'));
        expect(button('归还预留至通用库存')).toBeUndefined();
    });

    it.each([['归还预留至通用库存', false], ['调配至另一需求', true]])('submits %s from the selected reservation and reloads the ledger', async (label, allocate) => {
        const batch = { id: 8, code: 'PA-B-DEMO', item: 'PA-KIT', revision: 'A', revision_id: 41, workstation_id: 8,
            location: 5, work_order_id: 27, quantity: 1, received: 1, available: 0, status: 'released' };
        let reservations = [{ id: 16, release_id: 91, step_no: 20, feeder_key: 'old-demand', remaining_qty: 1 }];
        const write = vi.fn((body) => {
            reservations = allocate ? [{ id: 17, release_id: 92, step_no: 30, feeder_key: 'new-demand', remaining_qty: 1 }] : [];
            return json({ batch });
        });
        await mount('/mes/preassembly?tab=batches', (url, { method, body }) => {
            switch (url.pathname.slice(base.length)) {
                case '/preassembly/allocations':
                    expect(method).toBe('POST');
                    return write(JSON.parse(body));
                case '/preassembly/batches/8': return json({ ...batch, reservations });
                case '/preassembly/batches': return json([batch], { last_page: 1 });
                case '/orders': return json([order]);
                case '/preassembly/catalog': return json({ demands: [{ target_order: 18, release: 92, step: 30,
                    key: 'new-demand', product_revision_id: 41, station: 8 }] });
                default: throw new Error(`Unexpected request ${url}`);
            }
        }, ['view work orders', 'create work orders', 'execution.operate', 'execution.quality']);

        await click('工单预留分配');
        await click(label);
        if (allocate) {
            await type(dialog().querySelector('input'), 'WO-018');
            await click('查找主工单', dialog());
            await select(dialog().querySelector('select'), '18');
            await find(() => dialog()?.querySelector('select[name=demand] option[value="0"]'));
        }
        await submit(allocate ? { demand: '0', reason: '改配需求' } : { reason: '归还库存' });
        expect(write).toHaveBeenCalledExactlyOnceWith({ batch: 8, from: 16, quantity: '1',
            reason: allocate ? '改配需求' : '归还库存', request_id: expect.any(String),
            ...(allocate && { target_order: 18, release: 92, step: 30, feeder: 'new-demand' }),
        });
        await find(() => container.textContent.includes(allocate ? 'new-demand' : '暂无匹配记录'));
        expect(container.textContent).not.toContain('old-demand');
    });

    it('renders rich SOP, crew check-in, strict > spec, IPQC verify, supervisor signature, and concession hold clear on traveler', async () => {
        const strictInspection = {
            step: 20, cycle: 2, release: 92,
            items: [{ action_id: 'dimension', item_id: 'width', inspector_role: 'self', numeric_value: '2.00', verdict: 'ok' }],
            ipqc_items: [{ action_id: 'dimension', item_id: 'width', inspector_role: 'ipqc', numeric_value: '2.10', verdict: 'ok' }],
            evidences: [], signatures: [], previous_cycles: [],
            sheets: [{
                id: 'dimension', kind: 'inspection_sheet',
                parameters: {
                    title: '绝缘验证表', sign_policy: 'self', supervisor_sign: true,
                    items: [{ id: 'width', label: '绝缘电阻', type: 'numeric', precision: 2, unit: 'MΩ',
                        min: '2.00', min_inclusive: false, ipqc_verify: true, photo_policy: 'none', required: true }],
                },
            }],
        };
        const posts = [];
        await mount('/mes/orders/18?unit=102&step=20', (url, options) => {
            if (options.method === 'POST') {
                const body = JSON.parse(options.body);
                posts.push([url.pathname.slice(base.length), body]);
                if (url.pathname.endsWith('/holds/clear/signature')) {
                    return json({ challenge: 'ch-hold', expires_at: new Date(Date.now() + 120_000).toISOString(), methods: ['password'] });
                }
                return json({ result: {} });
            }
            if (url.pathname.endsWith('/trace/search')) return json({ history: [] });
            return json({
                order, units, unit: units[1], current: nodes[1],
                route: { steps: nodes, revision: 'B', route_version: 4 },
                graph: { nodes, edges }, inspections: [strictInspection],
                holds: [{ id: 88, kind: 'process_inspection', step_no: 20, inspection_cycle: 2, reason: '耐压微瑕' }],
                steps: nodes.map((row) => ({
                    number: row.number, release: 92, station_id: 8, station_choices: [8], cycle: 2,
                    state: row.number === 20 ? 'active' : 'waiting',
                    min_operators: 2, safety_notes: '双人作业注意高压', ppe: ['绝缘鞋'],
                    tools: [{ name: '耐压仪', spec: '5kV' }], consumables: [{ name: '绝缘胶带', qty_note: '1卷' }],
                    crew_checkins: [],
                })),
            });
        }, ['execution.operate', 'execution.quality', 'execution.supervise']);

        await find(() => container.textContent.includes('双人作业注意高压'));
        expect(container.textContent).toContain('绝缘鞋');
        expect(container.textContent).toContain('限值 > 2.00');
        expect(container.textContent).toContain('IPQC 复核');

        await click('主管签认');
        await find(() => dialog());
        await submit({});
        expect(posts.some(([path, body]) => path.endsWith('/inspection/sign') && body.role === 'supervisor' && body.quality_method === 'session')).toBe(true);

        await click('质量与返工');
        await click('解除冻结');
        const activeDialog = await find(() => dialog());
        await select(activeDialog.querySelector('select[name="disposition"]'), 'concession');
        await submit({ concession_ref: 'CON-2026-08', reason: '技术评审让步接收' });
        await find(() => dialog()?.querySelector('input[name="quality_credential"]'));
        await submit({ quality_credential: 'secret' });
        expect(posts.some(([path, body]) => path === '/quality/holds/clear/signature' && body.disposition === 'concession' && body.concession_ref === 'CON-2026-08')).toBe(true);
        expect(posts.some(([path, body]) => path === '/quality/holds/clear' && body.disposition === 'concession' && body.concession_ref === 'CON-2026-08')).toBe(true);
    });
});
