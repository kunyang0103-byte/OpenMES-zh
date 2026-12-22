// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';
import TerminalPage from '../pages/terminal/TerminalPage.jsx';

const json = (data) => Response.json({ ok: true, data });
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;
let requests;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    requests = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    for (const method of ['showModal', 'close']) {
        if (dialogMethods[method]) Object.defineProperty(HTMLDialogElement.prototype, method, dialogMethods[method]);
        else delete HTMLDialogElement.prototype[method];
    }
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function Ready({ children }) {
    return useAuth().status === 'authenticated' ? children : null;
}

async function mount(element, path, permissions, handler) {
    vi.stubGlobal('fetch', async (url, options) => {
        const { pathname, search } = new URL(url, location.origin);
        if (pathname === '/api/mes/v1/me') return json({ id: 7, tenant_id: 1, permissions, roles: [] });
        const request = {
            path: pathname + search, pathname, method: options.method ?? 'GET',
            body: options.body && JSON.parse(options.body), headers: options.headers,
        };
        requests.push(request);
        const response = handler(request);
        if (!response) throw new Error(`未预期的请求 ${request.method} ${request.path}`);
        return response;
    });
    await act(async () => root.render(<MotionConfig reducedMotion="never">
        <MemoryRouter initialEntries={[path]}>
            <AuthProvider enabled={Boolean(permissions)}>
                {permissions ? <Ready><ToastProvider>{element}</ToastProvider></Ready> : element}
            </AuthProvider>
        </MemoryRouter>
    </MotionConfig>));
}

const dialog = () => container.querySelector('dialog[open]');
const button = (name, scope = container) => [...scope.querySelectorAll('button')].find((node) => node.textContent.trim() === name);
const field = (name, scope = container) => [...scope.querySelectorAll('label')].find((node) => node.textContent.trim() === name)?.control;
const writes = () => requests.filter(({ method }) => method !== 'GET');

async function click(name, scope) {
    const node = typeof name === 'string' ? button(name, scope) : name;
    expect(node?.disabled).toBe(false);
    await act(async () => node.click());
}

async function change(node, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
        node.dispatchEvent(new Event(node instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
    });
}

describe('工艺路线物料签收', () => {
    it.each(['trial', 'erp'])('%s 默认需要双人签收，关闭写入 false，恢复及切换为供应商随件时省略字段', async (source) => {
        const row = source === 'erp' ? { key: 'erp-1' } : { id: 8, qty: '2' };
        const design = { source, title: '装配工艺', bom: [{ ...row, step_id: 'install' }],
            steps: [{ id: 'install', name: '安装', number: 10, actions: [] }], fqc: [] };
        const path = '/engineering/routes/34';
        await mount(<Routes><Route path="/engineering/routes/:revisionId" element={<RouteDesignerPage />} /></Routes>,
            path, ['execution.engineer'], (request) => {
                if (request.path === '/api/mes/v1' + path) return json({
                    revision: { id: 34 }, product: {}, selected_version: 0, design, draft: { token: 'initial', design },
                    erp_rows: [{ key: 'erp-1', code: 'M01', qty: 2 }], materials: [{ id: 8, code: 'M01' }],
                });
                if (request.method === 'PUT' && request.path.endsWith('/34/draft')) {
                    const { token: previous_token, request_id, design } = request.body;
                    const token = String(writes().length);
                    return json({ save: { request_id, previous_token, token }, draft: { token, design } });
                }
            });
        await click(container.querySelector('.rd2-nav button:nth-child(2)'));
        const toggle = () => container.querySelector('button[aria-label$="产线签收"]');
        const supply = () => container.querySelector('select[aria-label$="供料与绑定方式"]');
        expect(toggle().classList.contains('on')).toBe(true);
        await click(toggle());
        expect(toggle().classList.contains('on')).toBe(false);
        await click('保存草稿');
        expect(writes()[0].body.design.bom[0]).toEqual({ ...row, step_id: 'install', requires_line_sign: false });
        await click(toggle());
        await click('保存草稿');
        expect(writes()[1].body.design.bom[0]).not.toHaveProperty('requires_line_sign');
        await click(toggle());
        await change(supply(), 'supplier_provided');
        expect(toggle()).toBeNull();
        await click('保存草稿');
        expect(writes()[2].body.design.bom[0]).not.toHaveProperty('requires_line_sign');
        await change(supply(), 'factory_bind');
        expect(toggle().classList.contains('on')).toBe(true);
    });
});

const vouchers = '/api/mes/v1/warehouse/vouchers';
const material = {
    id: 31, line_no: 1, material_id: 8, material_code: 'M01', material_name: '密封圈', material_revision: 'A', uom: '件',
    step_no: 10, step_name: '预装', step_stage: 'offline', per_unit_qty: '2.0000', requires_line_sign: false,
    qty_requested: '12.0000', qty_issued: '2.0000', qty_received: '2.0000',
    execution_transfers: [{ id: 41, lot: 'LOT-1', quantity: 2, issued_by: 8, auto_signed: true, signed_at: '2026-12-01' }],
    available_lots: [
        { id: 1, material_id: 8, revision: 'A', lot_number: 'LOT-1', quantity_available: 1 },
        { id: 2, material_id: 8, revision: 'A', lot_number: 'LOT-2', quantity_available: 8 },
    ],
};
const voucher = {
    id: 21, voucher_no: 'ISS-21', status: 'picking', voucher_type: 'auto_on_release', work_order_id: 11,
    work_order: { id: 11, order_no: 'WO-11', planned_qty: 6 }, lines: [material],
};

function mountVoucher(current = voucher, handle, permissions = ['receiving.receive', 'execution.material_sign']) {
    return mount(<MaterialVouchersPage />, '/warehouse/issues?voucher=21', permissions, (request) => {
        if (request.path === vouchers + '?page=1') return json({ vouchers: [current], counts: {} });
        if (request.path === vouchers + '/21') return json(current);
        if (request.pathname === '/api/mes/v1/warehouse/substitutes') return json([]);
        return handle?.(request);
    });
}

describe('按台套发料与按工位备料', () => {
    it('自动签收的批次不再提供签收入口，单行按台套填入受库存和剩余数量限制', async () => {
        await mountVoucher();
        const detail = container.querySelector('table[aria-label="发料单明细"]');
        expect(detail.textContent).toContain('发料自动签收');
        expect(detail.querySelector('.mes-badge--ok').textContent).toBe('自动签收');
        expect(button('产线扫码核量签收')).toBeUndefined();
        await click('仓库扫码发料');
        const drawer = dialog();
        expect(drawer.textContent).toContain('仓库确认发料后将自动签收');
        const sets = drawer.querySelector('[aria-label="发料台套数"]');
        const quantity = field('本次发料数量', drawer);
        expect(sets.value).toBe('1');
        await change(sets, '3');
        await click('按 N 台套填入', drawer);
        expect(quantity.value).toBe('6');
        await change(sets, '7');
        await click('按 N 台套填入', drawer);
        expect(quantity.value).toBe('10');
        await click('LOT-2 · 8.000', drawer);
        await click('按 N 台套填入', drawer);
        expect(quantity.value).toBe('8');
        expect(drawer.textContent).toContain('已按当前上限 8 填入');
        await click('按 1 台发料（2）', drawer);
        expect(drawer.textContent).not.toContain('已按当前上限');
    });

    it('批量发料保留手工用量，重算并排除缺货行，失败后用同一凭据重试', async () => {
        const second = { ...material, id: 32, line_no: 2, material_code: 'M02', material_id: 9, requires_line_sign: true,
            per_unit_qty: '0.1251', execution_transfers: [],
            available_lots: [{ id: 3, material_id: 9, revision: 'A', lot_number: 'LOT-3', quantity_available: 5 }] };
        const empty = { ...second, id: 33, line_no: 3, material_code: 'M03', available_lots: [] };
        const current = { ...voucher, lines: [material, second, empty] };
        await mountVoucher(current, ({ path, method }) => {
            if (path !== vouchers + '/21/batch-issue' || method !== 'POST') return;
            if (writes().length === 1) return Response.json({ errors: { execution: ['第 2 行库存已变动'] } }, { status: 422 });
            return json(current);
        });
        await click('按 N 台套批量发料');
        const drawer = dialog();
        const [first, next, missing] = drawer.querySelectorAll('.mes-batch-line');
        expect(field('发料批次', first).value).toBe('LOT-2');
        expect(missing.querySelector('input[type="checkbox"]').disabled).toBe(true);
        expect(missing.textContent).toContain('暂无可用批次');
        await click('剩余可配台套', drawer);
        expect(field('发料台套数', drawer).value).toBe('4');
        await change(field('本次发料数量', first), '1');
        await change(field('发料台套数', drawer), '3');
        expect(field('本次发料数量', first).value).toBe('1');
        expect(field('本次发料数量', next).value).toBe('0.3753');
        await click('按当前台套数重算用量', drawer);
        expect(field('本次发料数量', first).value).toBe('6');
        await change(field('发料批次', first), 'LOT-1');
        expect(first.textContent).toContain('批次库存不足');
        await change(field('发料批次', first), 'LOT-2');
        await click('确认批量发料', drawer);
        expect(drawer.textContent).toContain('第 2 行库存已变动');
        expect(writes()[0].body).toEqual({ reference: expect.any(String), items: [
            { line_id: 31, lot: 'LOT-2', quantity: '6', substitute_approval_id: null },
            { line_id: 32, lot: 'LOT-3', quantity: '0.3753', substitute_approval_id: null },
        ] });
        await click('确认批量发料', drawer);
        expect(writes()[1].body).toEqual(writes()[0].body);
        expect(container.textContent).toContain('批量发料已登记');
    });

    it('替代料需选批准记录，仅提交已勾选的行', async () => {
        const other = { ...material, id: 32, line_no: 2, material_code: 'M02', execution_transfers: [],
            available_lots: [{ id: 3, lot_number: 'LOT-3', material_id: 9, quantity_available: 3, substitute_approval_ids: [17] }] };
        await mountVoucher({ ...voucher, lines: [material, other] }, () => json(voucher));
        await click('按 N 台套批量发料');
        const [first, second] = dialog().querySelectorAll('.mes-batch-line');
        await click(first.querySelector('input[type="checkbox"]'));
        await change(field('替代料批准', second), '17');
        await click('确认批量发料');
        expect(writes()[0].body.items).toEqual([{ line_id: 32, lot: 'LOT-3', quantity: '2', substitute_approval_id: 17 }]);
    });

    it.each([
        [{ status: 'cancelled' }, ['receiving.receive']],
        [{ status: 'closed' }, ['receiving.receive']],
        [{ voucher_type: 'emergency_reissue' }, ['receiving.receive']],
        [{}, ['execution.material_sign']],
    ])('不符合批量发料条件时隐藏按钮 %j %j', async (changes, permissions) => {
        await mountVoucher({ ...voucher, ...changes }, null, permissions);
        expect(button('按 N 台套批量发料')).toBeUndefined();
        if (changes.status === 'cancelled') {
            expect(button('打印 / 导出')).toBeUndefined();
            expect(button('打印发料单（网页）')).toBeDefined();
        } else await click('打印 / 导出');
        expect(Boolean(button('按工位打印备料单'))).toBe(changes.status !== 'cancelled');
    });

    it('按工位预览和下载使用相同模式，打印时逐组列出签字栏', async () => {
        const path = vouchers + '/21/prep-list';
        const item = { ...material, line_id: 31, qty_pending_issue: '10.0000',
            suggested_lots: [
                { lot_number: 'ERP:SZ1:ZYCL::B058001208::20261019', warehouse_code: 'ERP:SZ1:ZYCL', bin_code: 'ZYCL/3SC-J3-10.1091W26101', quantity_available: 9 },
                { lot_number: 'LOT-2', warehouse_code: 'WH01', bin_code: 'A02', quantity_available: 8 },
            ] };
        const groups = [
            { step_no: 10, step_name: '预装', step_stage: 'offline', workstation_label: '一线 · 预装台', items: [item] },
            { step_no: 20, step_name: '总装', step_stage: 'online', items: [{ ...item, line_id: 32, requires_line_sign: true }] },
        ];
        const prep = { voucher, work_order: voucher.work_order, mode: 'by_workstation', groups, items: groups.flatMap((group) => group.items),
            summary: { total_items: 2, total_requested: '24.0000', total_issued: '4.0000', total_pending_issue: '20.0000' } };
        let paper;
        vi.spyOn(window, 'print').mockImplementation(() => {
            window.dispatchEvent(new Event('beforeprint'));
            paper = container.querySelector('.mes-prep-paper')?.cloneNode(true);
            window.dispatchEvent(new Event('afterprint'));
        });
        await mountVoucher(voucher, (request) => request.path === path + '?mode=by_workstation' && json(prep));
        await click('打印 / 导出');
        await click('按工位打印备料单');
        expect(requests.at(-1).path).toBe(path + '?mode=by_workstation');
        const modal = dialog();
        expect(button('按工位分组（备料发料）', modal).getAttribute('aria-pressed')).toBe('true');
        expect(modal.querySelectorAll('.mes-prep-group')).toHaveLength(2);
        for (const label of ['物料项数 2', '一线 · 预装台', '总装', '离线预装', '在线', '发料自动签收', '需产线签收', '批次', '库位', 'LOT-2', 'WH01', 'A02']) {
            expect(modal.textContent).toContain(label);
        }
        const firstGroupLots = modal.querySelectorAll('.mes-prep-group')[0].querySelectorAll('.mes-prep-lot');
        expect(firstGroupLots).toHaveLength(2);
        expect(firstGroupLots[0].querySelector('.mes-prep-lot__val').textContent).toBe('ERP:SZ1:ZYCL::B058001208::20261019');
        expect(firstGroupLots[0].querySelector('.mes-prep-lot__wh').textContent).toBe('ERP:SZ1:ZYCL');
        expect(firstGroupLots[0].querySelector('.mes-prep-lot__bin').textContent).toBe('ZYCL/3SC-J3-10.1091W26101');
        expect(firstGroupLots[0].querySelector('.mes-prep-lot__qty').textContent).toBe('× 9');
        expect(firstGroupLots[1].querySelector('.mes-prep-lot__val').textContent).toBe('LOT-2');
        expect(firstGroupLots[1].querySelector('.mes-prep-lot__wh').textContent).toBe('WH01');
        expect(firstGroupLots[1].querySelector('.mes-prep-lot__bin').textContent).toBe('A02');
        expect(firstGroupLots[1].querySelector('.mes-prep-lot__qty').textContent).toBe('× 8');
        expect([...modal.querySelectorAll('a[download]')].map((link) => link.getAttribute('href'))).toEqual([
            path + '/export?format=xlsx&mode=by_workstation', path + '/export?format=csv&mode=by_workstation',
            path + '/export?format=pdf&mode=by_workstation',
        ]);
        await click('打印备料单', modal);
        expect(paper.querySelector('h2').textContent).toBe('按工位分组备料与发料单');
        expect(paper.querySelectorAll('.mes-prep-group__sign')).toHaveLength(2);
        expect(paper.textContent).toContain('产线/工位接收确认');
        expect(container.querySelector('.mes-prep-paper')).toBeNull();
    });

    it('显示发料单参考仓及跨仓批次来源仓库编码', async () => {
        const crossMaterial = {
            ...material,
            available_lots: [
                { id: 1, material_id: 8, revision: 'A', lot_number: 'LOT-PRI', warehouse_id: 5, warehouse_code: 'WH-A', quantity_available: 4 },
                { id: 2, material_id: 8, revision: 'A', lot_number: 'LOT-CROSS', warehouse_id: 6, warehouse_code: 'WH-B', quantity_available: 6 },
            ],
        };
        await mountVoucher({ ...voucher, warehouse_id: 5, warehouse: { id: 5, code: 'WH-A', name: '主原料仓' }, lines: [crossMaterial] });
        expect(container.textContent).toContain('参考仓 WH-A · 主原料仓（优先参考，支持跨仓发料）');
        await click('仓库扫码发料');
        expect(dialog().textContent).toContain('LOT-CROSS · WH-B · 6.000');
        await click('按 N 台套批量发料');
        expect(dialog().textContent).toContain('LOT-CROSS · WH-B · 可用 6');
    });

    it('发料单未绑定默认参考仓时显示全厂原料仓共享', async () => {
        await mountVoucher({ ...voucher, warehouse_id: null, warehouse: null, lines: [material] });
        expect(container.textContent).toContain('不限仓库（全厂原料仓共享）');
    });
});

const session = {
    station: { id: 3, code: 'S03', name: '预装工位', line_name: '装配一线' }, revision: 19, personal_login: false,
    worker: { id: 12, user_id: 4, name: '王师傅', session_id: 'station-demo', expires_at: '2099-01-01T00:00:00Z' },
};
const focus = { unit: 7, step: 10, cycle: 2, release: 41 };
const job = {
    ...focus, order_id: 11, order_no: 'WO-11', serial: 'SN-07', step_name: '预装', mode: 'work', mine: true, presented: true,
    next: { kind: 'finish', name: '完成装配' }, time_clock: { id: 1, state: 'active', participating: true }, active_exception: null,
};
const exceptions = '/station-terminal/exceptions';

function mountStation(current, firstErrorStatus) {
    let desk = { job: current, station_exceptions: [] };
    return mount(<TerminalPage />, '/terminal', null, ({ pathname, method, body }) => {
        if (pathname === '/station-terminal/session') return Response.json(session);
        if (pathname === '/station-terminal/work') return Response.json(desk);
        if (method !== 'POST') return;
        if (pathname === exceptions) {
            if (firstErrorStatus && writes().length === 1) return Response.json({
                errors: { description: ['请补充异常说明'] },
            }, { status: firstErrorStatus });
            const exception = {
                id: 82, category: body.category, description: body.description, paused_clock: body.pause_clock,
                serial_no: current?.serial, unit_code_input: body.unit_code_input, started_at: '2026-12-14T09:00:00+08:00',
            };
            const paused = current && body.pause_clock;
            desk = {
                job: paused ? { ...current, mine: false, time_clock: { ...current.time_clock, state: 'paused' }, active_exception: exception } : current,
                station_exceptions: [exception],
            };
            return Response.json({ ...desk, status: 'exception_opened', exception, clock_paused: Boolean(paused), message: '已登记工位异常。' });
        }
        if (pathname === exceptions + '/82/resolve') {
            const exception = { ...desk.station_exceptions[0], status: 'resolved' };
            desk = { job: current, station_exceptions: [] };
            return Response.json({ ...desk, status: 'exception_resolved', exception, clock_resumed: body.resume_clock, message: '工位异常已解除。' });
        }
    });
}

describe('固定工位异常与计时', () => {
    it('按本台工序和轮次登记缺料，核对暂停提示后从作业区解除并恢复计时', async () => {
        await mountStation(job);
        expect(requests.map(({ pathname }) => pathname)).toEqual(['/station-terminal/session', '/station-terminal/work']);
        await click('异常 / 停工');
        expect(dialog().textContent).toContain('当前设备：SN-07 · 工序 预装');
        expect(field('同时暂停当前设备工时计时').checked).toBe(true);
        expect(button('提交异常并登记').disabled).toBe(true);
        await change(dialog().querySelector('[name="category"]'), 'material_shortage');
        await change(field('异常说明'), '  密封圈缺料  ');
        await click('提交异常并登记');
        expect(writes()[0]).toMatchObject({ path: exceptions, method: 'POST' });
        expect(writes()[0].headers.get('X-Station-Session')).toBe(session.worker.session_id);
        expect(writes()[0].body).toEqual({
            category: 'material_shortage', description: '密封圈缺料', pause_clock: true, ...focus, operation: expect.any(String),
        });
        expect(button('异常停工中 (1)')).toBeTruthy();
        const banner = container.querySelector('.st-exception-banner');
        for (const text of ['缺料 / 待料', 'SN-07', '密封圈缺料', '工时已暂停', '恢复作业 / 解除异常']) expect(banner.textContent).toContain(text);
        expect(container.textContent).toContain('当前设备作业计时已暂停');
        expect(container.textContent).not.toContain('请回扫本台实物 SN 核对或接手作业。');
        await click('解除异常并恢复计时');
        expect(dialog().textContent).toContain('密封圈缺料');
        expect(dialog().textContent).toContain('开始时间');
        expect(field('解除后自动恢复本台工时计时').checked).toBe(true);
        await change(dialog().querySelector('[name="resolution_note"]'), '已补齐物料');
        await click('确认解除异常');
        expect(writes()[1]).toMatchObject({ path: exceptions + '/82/resolve', method: 'POST' });
        expect(writes()[1].body).toEqual({ resolution_note: '已补齐物料', resume_clock: true, operation: expect.any(String) });
        expect(writes()[1].body.operation).not.toBe(writes()[0].body.operation);
        expect(container.querySelector('.st-exception-banner')).toBeNull();
        expect(container.textContent).not.toContain('当前设备作业计时已暂停');
        expect(container.textContent).toContain('工位异常已解除。');
    });

    it('无设备时可手录条码，登记与解除均不携带设备焦点或操作计时', async () => {
        await mountStation(null);
        expect(requests.map(({ pathname }) => pathname)).toEqual(['/station-terminal/session', '/station-terminal/work']);
        expect(container.querySelector('.st-empty--scan')).toBeTruthy();
        await click('异常 / 停工');
        expect(dialog().querySelector('[name="pause_clock"]')).toBeNull();
        await change(dialog().querySelector('[name="unit_code_input"]'), '  SN-08  ');
        await change(field('异常说明'), '条码污损');
        await click('提交异常并登记');
        expect(writes()[0].body).toEqual({ category: 'barcode_unreadable', description: '条码污损',
            unit_code_input: 'SN-08', pause_clock: false, operation: expect.any(String) });
        expect(container.querySelector('.st-exception-banner').textContent).toContain('SN-08');
        expect(container.textContent).not.toContain('工时已暂停');
        await click('恢复作业 / 解除异常');
        expect(dialog().textContent).toContain('条码无法识别 / 污损');
        expect(dialog().textContent).toContain('SN-08');
        expect(dialog().querySelector('[name="resume_clock"]')).toBeNull();
        await click('确认解除异常');
        expect(writes()[1].body).toEqual({ resolution_note: '', resume_clock: false, operation: expect.any(String) });
        expect(container.querySelector('.st-exception-banner')).toBeNull();
        expect(container.querySelector('.st-empty--scan')).toBeTruthy();
    });

    it('保留校验失败的异常说明，允许选择不暂停计时', async () => {
        await mountStation(job, 422);
        await click('异常 / 停工');
        await click(field('同时暂停当前设备工时计时'));
        const description = field('异常说明');
        await change(description, '等待确认');
        await click('提交异常并登记');
        expect(dialog().textContent).toContain('请补充异常说明');
        expect(description.value).toBe('等待确认');
        await change(description, '条码污损，等待重印');
        await click('提交异常并登记');
        expect(writes()[1].body).toMatchObject({ pause_clock: false, ...focus });
        expect(container.textContent).not.toContain('工时已暂停');
    });

    it('结果不确定时在弹窗内沿用原操作编号重试，成功后关闭弹窗', async () => {
        await mountStation(job, 503);
        await click('异常 / 停工');
        await change(field('异常说明'), '条码污损');
        await click('提交异常并登记');
        expect(button('提交异常并登记').disabled).toBe(true);
        await click('重试原请求', dialog());
        expect(writes()[1].body).toEqual(writes()[0].body);
        expect(dialog()).toBeNull();
        expect(container.querySelectorAll('.st-exception-item')).toHaveLength(1);
    });
});
