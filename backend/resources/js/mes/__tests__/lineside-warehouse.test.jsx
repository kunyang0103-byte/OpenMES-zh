// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import LinesideWarehousePage from '../pages/lineside/LinesideWarehousePage.jsx';

const json = (data, meta) => Response.json({ ok: true, data, meta });
const failure = (status, message) => Response.json({ ok: false, message }, { status });
const warehouse = { id: 11, scope: 'lines', line_id: 3, line_ids: [3], line_name: '总装线', code: 'LS-3', name: '总装仓', high_value_threshold: '500', is_active: true };
const lines = [{ id: 3, code: 'L3', name: '总装线', lineside_warehouse_id: 11 }];
const access = { warehouses: [warehouse], lines, can_record: true, can_manage: true };
const balance = {
    id: 41, material_code: 'M-01', material_name: '密封胶', category: 'consumable', uom: '瓶',
    on_hand_qty: '-1', unit_price: 550, is_high_value: true, is_high_value_override: null,
};
const summary = {
    balances: [balance],
    preassemblies: [{ batch_code: 'B-7', part_code: 'PA-1', psn: 'SN-9', status: 'released' }],
    kpis: { balance_count: 1, high_value_count: 1, negative_count: 1, preassembly_count: 1 },
};
const line = { ...balance, id: 77, balance_id: balance.id, book_qty: '-1', counted_qty: null, disposition: 'carry_forward' };
const draft = { id: 62, stocktake_no: 'ST-62', scope: 'selected', status: 'draft', lines: [line] };
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;
let requests;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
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
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

async function mount(handler = () => null, permissions = access) {
    vi.stubGlobal('fetch', async (url, { method = 'GET', body, signal }) => {
        const { pathname, searchParams } = new URL(url, location.origin);
        const path = pathname.replace(/^\/api\/mes\/v1\/lineside\//, '');
        const request = { path, method, signal, body: body && JSON.parse(body), query: Object.fromEntries(searchParams) };
        requests.push(request);
        const response = handler(request);
        if (response) return response;
        if (method === 'GET') {
            if (path === 'warehouses') return json(permissions);
            if (path === 'summary') return json(summary);
            if (path === 'stocktakes') return json([draft]);
            if (path === 'stocktakes/62') return json(draft);
            if (path === 'movements') return json([]);
        }
        throw new Error('未预期的请求 ' + path);
    });
    await act(async () => root.render(<MotionConfig reducedMotion="never">
        <ToastProvider><LinesideWarehousePage /></ToastProvider>
    </MotionConfig>));
}

const get = (selector) => container.querySelector(selector);
const button = (label) => [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
const writes = () => requests.filter(({ method }) => method !== 'GET');

async function click(target) {
    const node = typeof target === 'string' ? button(target) : target;
    expect(node?.disabled).toBe(false);
    await act(async () => node.click());
}

async function change(selector, value) {
    const node = get(selector);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
        node.dispatchEvent(new Event(node instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
    });
}

function inspectPrintSheet(inspect) {
    expect(get('.lineside-print')).toBeNull();
    act(() => window.dispatchEvent(new Event('beforeprint')));
    inspect(get('.lineside-print'));
    act(() => window.dispatchEvent(new Event('afterprint')));
    expect(get('.lineside-print')).toBeNull();
}

describe('线边仓', () => {
    it('隐藏时不轮询，暂时断网保留上次数据，失去权限后清除', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        let status = null;
        await mount(({ path }) => path === 'summary' && status && failure(status, '读取失败'));
        inspectPrintSheet((sheet) => expect(sheet.textContent).toContain('密封胶'));
        const count = requests.length;
        hidden.mockReturnValue(true);
        document.dispatchEvent(new Event('visibilitychange'));
        await act(async () => vi.advanceTimersByTimeAsync(60_000));
        expect(requests).toHaveLength(count);
        status = 503;
        hidden.mockReturnValue(false);
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        inspectPrintSheet((sheet) => expect(sheet.textContent).toContain('密封胶'));
        expect(container.textContent).toContain('上次读取的库存');
        status = 403;
        await click('重试');
        inspectPrintSheet((sheet) => expect(sheet).toBeNull());
    });

    it('keeps inaccessible data out of the screen and print sheet until a successful retry', async () => {
        let denied = true;
        await mount(({ path }) => path === 'summary' && denied && failure(404, '产线不可用'));
        expect(get('[role="alert"]').textContent).toContain('产线不可用');
        inspectPrintSheet((sheet) => expect(sheet).toBeNull());
        expect(button('打印盘点表').disabled).toBe(true);
        denied = false;
        await click('重试');
        inspectPrintSheet((sheet) => expect(sheet.textContent).toContain('密封胶'));
        expect(get('[role="alert"]')).toBeNull();
    });

    it('keeps the summary, downloads and blank count sheet scoped to applied filters', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => {
            expect(get('.lineside-print').textContent).toContain('甲&乙');
            expect(get('.lineside-print').textContent).not.toContain('SN-9');
            const cells = [...container.querySelectorAll('.lineside-print tbody td')];
            expect(cells.length).toBeGreaterThanOrEqual(3);
            expect(cells.slice(-3).every((cell) => !cell.textContent)).toBe(true);
        });
        await mount();
        expect([...container.querySelectorAll('.ws-stat strong')].map((node) => node.textContent)).toEqual(['1', '1', '1', '1']);
        expect(get('table[aria-label="在库预装半成品明细"]').textContent).toContain('SN-9');
        await change('[name="q"]', ' 密封 ');
        await change('[name="category"]', 'consumable');
        await change('[name="project_ref"]', '甲&乙');
        await change('[name="high_value"]', '0');
        await click('筛选');
        await click('一键余料统计');
        const filters = { lineside_warehouse_id: '11', category: 'consumable', q: '密封', project_ref: '甲&乙', high_value: '0' };
        expect(requests.filter((row) => row.path === 'summary')).toHaveLength(3);
        expect(requests.at(-1).query).toEqual(filters);
        for (const format of ['xlsx', 'csv']) {
            const url = new URL(get(`a[download][href*="format=${format}"]`).href);
            expect(url.pathname).toBe('/api/mes/v1/lineside/summary/export');
            expect(Object.fromEntries(url.searchParams)).toEqual({ ...filters, format });
        }
        await click('打印盘点表');
        expect(print).toHaveBeenCalledOnce();
        expect(get('.lineside-print')).toBeNull();
        await click('重置');
        expect(requests.at(-1).query).toEqual({ lineside_warehouse_id: '11' });
    });

    it('ignores a late summary even if the transport does not honor cancellation', async () => {
        let finish;
        const late = new Promise((resolve) => { finish = resolve; });
        await mount(({ path, query }) => path === 'summary' && query.lineside_warehouse_id === '11' && late, {
            ...access, warehouses: [warehouse, { ...warehouse, id: 12, line_id: 4, line_ids: [4], line_name: '二线', name: '二仓' }],
        });
        const old = requests.at(-1);
        await change('header select', '12');
        expect(old.signal.aborted).toBe(true);
        expect(requests.at(-1).query.lineside_warehouse_id).toBe('12');
        await act(async () => finish(json({ ...summary, balances: [{ ...balance, material_code: '旧料' }] })));
        expect(container.textContent).not.toContain('旧料');
        inspectPrintSheet((sheet) => expect(sheet.textContent).toContain('二线'));
        expect(get('a[download]').href).toContain('lineside_warehouse_id=12');
    });

    it('keeps read-only views available and hides write actions', async () => {
        await mount(undefined, { ...access, can_manage: false, can_record: false });
        expect(button('发起线边盘点')).toBeUndefined();
        expect(button('手工录入/核销')).toBeUndefined();
        expect(button('新建线边仓')).toBeUndefined();
        expect(get('[aria-label="M-01 高值标记"]')).toBeNull();
        await click('线边仓设置');
        expect(get('fieldset').disabled).toBe(true);
        expect(button('保存设置')).toBeUndefined();
        await click('线边盘点单');
        await click('ST-62');
        expect(get('dialog').textContent).toContain('密封胶');
        expect(get('dialog input')).toBeNull();
        expect(button('取消盘点')).toBeUndefined();
        expect(button('确认盘点')).toBeUndefined();
        expect(writes()).toHaveLength(0);
    });

    it('patches explicit high-value overrides and resets to automatic, then disables new work', async () => {
        let override = null;
        let current = warehouse;
        await mount(({ path, body }) => {
            if (path === 'warehouses') return json({ ...access, warehouses: [current] });
            if (path === 'summary') return json({ ...summary, balances: [{ ...balance, is_high_value_override: override }] });
            if (path === 'balances/41/high-value') {
                override = body.is_high_value_override;
                return json(body);
            }
            if (path === 'warehouses/11') {
                current = { ...current, ...body };
                return json(current);
            }
        });
        for (const value of ['false', 'true', '']) await change('[aria-label="M-01 高值标记"]', value);
        expect(writes().map(({ method, body }) => [method, body.is_high_value_override]))
            .toEqual([['PATCH', false], ['PATCH', true], ['PATCH', null]]);
        await click('线边仓设置');
        await change('[name="high_value_threshold"]', '899.5');
        await click(get('[name="is_active"]'));
        await click('保存设置');
        expect(writes().at(-1)).toMatchObject({
            method: 'PATCH',
            path: 'warehouses/11',
            body: { is_active: false, high_value_threshold: '899.5' },
        });
        expect(writes().at(-1).body).not.toHaveProperty('scope');
        expect(writes().at(-1).body).not.toHaveProperty('line_ids');
        expect(get('[role="tab"][aria-selected="true"]').textContent).toBe('线边仓设置');
        await click('余料统计与账面库存');
        expect(button('发起线边盘点').disabled).toBe(true);
        expect(button('手工录入/核销').disabled).toBe(true);
        expect(container.textContent).toContain('自动记账');
    });

    it('preserves manual movement keys across retries, rotates on edits and paginates filtered history', async () => {
        await mount(({ method, path, query }) => {
            if (method === 'POST') return writes().length < 3 ? failure(422, '现存量不足') : json({ id: 71 });
            if (path === 'movements') return json([{ ...balance, line_name: '总装一线', movement_type: 'manual_consume', quantity_delta: '-1.0000',
                work_order_no: 'WO-42', serial_no: 'UNIT-7', performed_by_name: '王师傅' }],
                { page: Number(query.page), last_page: 2, total: 55 });
        });
        await click('手工录入/核销');
        expect(get('dialog [name="material_code"]').list.options[0].value).toBe('M-01');
        await change('dialog [name="movement_type"]', 'manual_consume');
        await change('dialog [name="material_code"]', 'M-01');
        await change('dialog [name="quantity"]', '2.1234');
        await change('dialog [name="reason"]', '换型');
        await click('确认记账');
        expect(get('dialog [role="alert"]').textContent).toContain('现存量不足');
        await click('确认记账');
        await change('dialog [name="quantity"]', '1');
        await click('确认记账');
        const [a, b, c] = writes();
        expect(a.body).toEqual({ lineside_warehouse_id: 11, material_code: 'M-01', category: 'consumable', movement_type: 'manual_consume',
            quantity: '2.1234', reason: '换型', idempotency_key: expect.any(String) });
        expect(b.body).toEqual(a.body);
        expect(c.body.idempotency_key).not.toBe(a.body.idempotency_key);
        const table = get('table[aria-label="异动记录"]');
        for (const text of ['手工耗用', 'WO-42', 'UNIT-7', '王师傅']) expect(table.textContent).toContain(text);
        expect(table.textContent).not.toContain('-1.0000');
        expect(get('table[aria-label="异动记录"]').textContent).toContain('总装一线');
        await change('[name="movement_type"]', 'manual_consume');
        await change('[name="project_ref"]', '项目甲');
        await click('查询流水');
        await click('下一页');
        expect(requests.at(-1).query).toEqual({ lineside_warehouse_id: '11', project_ref: '项目甲', movement_type: 'manual_consume', page: '2' });
        await click('重置');
        expect(requests.at(-1).query).toEqual({ lineside_warehouse_id: '11', page: '1' });
        expect(get('[name="project_ref"]').value).toBe('');
    });

    it('creates selected stocktakes idempotently, saves by line ID and requires a full count before confirmation', async () => {
        const second = { ...line, id: 78, balance_id: 42, material_code: 'M-02' };
        const detail = { ...draft, count_version: 0, lines: [line, second] };
        await mount(({ method, path, body }) => {
            if (path === 'summary') return json({ ...summary, balances: [balance, { ...balance, id: 42, material_code: 'M-02' }] });
            if (method !== 'POST') return;
            if (path === 'stocktakes') return writes().length === 1 ? failure(503, '请重试') : json(detail);
            if (path.endsWith('/counts')) {
                detail.count_version++;
                detail.lines = detail.lines.map((row) => ({ ...row, ...body.lines.find((entry) => entry.id === row.id) }));
                return json(detail);
            }
            if (path.endsWith('/confirm')) return json({ ...detail, status: 'confirmed' });
        });
        await click(get('[aria-label="全选当前结果"]'));
        await click('发起线边盘点');
        await click('创建盘点单');
        await click('创建盘点单');
        expect(writes()[0].body).toEqual({ lineside_warehouse_id: 11, scope: 'selected', balance_ids: [41, 42], request_id: expect.any(String) });
        expect(writes()[1].body).toEqual(writes()[0].body);
        await change('[aria-label="M-01 实盘量"]', '0');
        await click('保存实盘量');
        expect(writes().at(-1)).toMatchObject({ path: 'stocktakes/62/counts', body: { lines: [{ id: 77, counted_qty: '0' }] } });
        expect(button('确认盘点').disabled).toBe(true);
        await change('[aria-label="M-02 实盘量"]', '4.125');
        expect(button('确认盘点').title).toContain('先保存实盘量');
        expect(get('dialog').textContent).toContain('已修改 1 项');
        await change('[aria-label="M-02 处置"]', 'scrap_writeoff');
        await click('保存实盘量');
        expect(writes().at(-1).body.lines).toEqual([{ id: 78, counted_qty: '4.125', disposition: 'scrap_writeoff', notes: '' }]);
        await click('确认盘点');
        expect(get('dialog').textContent).toContain('全额核销至零');
        await click('确认调账');
        expect(writes().at(-1)).toMatchObject({ path: 'stocktakes/62/confirm', body: { count_version: 2 } });
        expect(get('dialog').textContent).toContain('已确认');
        expect(button('保存实盘量')).toBeUndefined();
    });

    it('surfaces stale book conflicts and allows cancelling with a reason', async () => {
        await mount(({ path, body }) => {
            if (path === 'stocktakes/62') return json({ ...draft, lines: [{ ...line, counted_qty: 0 }] });
            if (path.endsWith('/confirm')) return failure(409, '账面已变更');
            if (path.endsWith('/cancel')) return json({ ...draft, status: 'cancelled', cancel_reason: body.reason });
        });
        await click('线边盘点单');
        await change('[aria-label="盘点状态"]', 'draft');
        expect(requests.at(-1).query.status).toBe('draft');
        await click('ST-62');
        await click('确认盘点');
        await click('确认调账');
        expect(get('dialog [role="alert"]').textContent).toContain('账面已变更');
        const reads = () => requests.filter(({ path }) => path === 'stocktakes/62').length;
        const previous = reads();
        await click('刷新盘点单');
        expect(reads()).toBe(previous + 1);
        expect(button('刷新盘点单')).toBeUndefined();
        await click('取消盘点');
        await click('确认取消盘点');
        expect(writes()).toHaveLength(1);
        await change('[name="reason"]', '重新盘点');
        await click('确认取消盘点');
        expect(writes().at(-1)).toMatchObject({ path: 'stocktakes/62/cancel', body: { reason: '重新盘点' } });
        expect(get('dialog').textContent).toContain('已取消');
        expect(button('取消盘点')).toBeUndefined();
    });

    it('allows a recorder to continue an existing draft while disabled without confirming it', async () => {
        await mount(undefined, { ...access, can_manage: false, warehouses: [{ ...warehouse, is_active: false }] });
        expect(button('发起线边盘点').disabled).toBe(true);
        await click('线边盘点单');
        await click('ST-62');
        expect(button('确认盘点')).toBeUndefined();
        expect(button('取消盘点')).toBeTruthy();
        await change('[aria-label="M-01 实盘量"]', '1.00001');
        await click('保存实盘量');
        expect(writes()).toHaveLength(0);
    });

    it('supports switching to workshop-wide sharing and creating a multi-line shared warehouse', async () => {
        const line2 = { id: 4, code: 'L4', name: '二线', lineside_warehouse_id: 12 };
        const secondWh = { id: 12, scope: 'lines', line_id: 4, line_ids: [4], line_name: '二线', code: 'LS-4', name: '二仓', high_value_threshold: '500', is_active: true };
        let directory = { ...access, warehouses: [warehouse, secondWh], lines: [lines[0], line2] };
        await mount(({ method, path, body }) => {
            if (path === 'warehouses' && method === 'GET') return json(directory);
            if (path === 'warehouses' && method === 'POST') {
                const created = { id: 15, scope: body.scope, line_id: null, line_ids: body.line_ids ?? [], line_name: '总装线、二线', code: body.code || 'LS-G-1', name: body.name, high_value_threshold: body.high_value_threshold, is_active: body.is_active };
                directory = { ...directory, warehouses: [...directory.warehouses, created] };
                return json(created);
            }
            if (path === 'warehouses/11' && method === 'PATCH') {
                const updated = { ...warehouse, ...body, line_id: null, line_ids: [], line_name: '全车间共用（2 条产线）' };
                directory = { ...directory, warehouses: [updated] };
                return json(updated);
            }
        });

        await click('线边仓设置');
        await change('[name="scope"]', 'workshop');
        await click('保存设置');
        expect(writes().at(-1)).toMatchObject({
            method: 'PATCH',
            path: 'warehouses/11',
            body: { scope: 'workshop', detach_other_lines: true },
        });

        await click('新建线边仓');
        await change('dialog [name="scope"]', 'lines');
        await change('dialog [name="name"]', '一二线共用仓');
        const boxes = [...container.querySelectorAll('dialog fieldset fieldset input[type="checkbox"]')];
        await click(boxes[0]);
        await click(boxes[1]);
        await click('创建线边仓');
        expect(writes().at(-1)).toMatchObject({
            method: 'POST',
            path: 'warehouses',
            body: { name: '一二线共用仓', scope: 'lines', line_ids: [3, 4] },
        });
    });

    it('defaults detach_other_lines to false on existing workshop warehouse and allows editing detached history ledgers', async () => {
        const workshopWh = { id: 10, scope: 'workshop', line_id: null, line_ids: [], line_name: '全车间共用（1 条产线）', code: 'LS-SHOP', name: '全车间仓', high_value_threshold: '500', is_active: true };
        const historyWh = { id: 13, scope: 'lines', line_id: null, line_ids: [], line_name: '历史台账（未绑定产线）', code: 'LS-OLD', name: '历史旧仓', high_value_threshold: '500', is_active: true, has_history: true };
        const dedicated = { id: 12, scope: 'lines', line_id: 4, line_ids: [4], line_name: '二线', code: 'LS-4', name: '二仓', high_value_threshold: '500', is_active: true };
        const dir = { ...access, warehouses: [workshopWh, dedicated, historyWh], lines: [{ id: 3, code: 'L3', name: '总装线', lineside_warehouse_id: 10 }, { id: 4, code: 'L4', name: '二线', lineside_warehouse_id: 12 }] };
        await mount(({ method, path, body }) => {
            if (path === 'warehouses' && method === 'GET') return json(dir);
            if (path.startsWith('warehouses/') && method === 'PATCH') {
                const id = Number(path.split('/')[1]);
                return json({ ...dir.warehouses.find((row) => row.id === id), ...body });
            }
        });

        await click('线边仓设置');
        expect(get('[name="detach_other_lines"]').checked).toBe(false);
        await change('[name="name"]', '全车间仓改名');
        await click('保存设置');
        expect(writes().at(-1).body).toEqual({ name: '全车间仓改名', high_value_threshold: '500', is_active: true, notes: null });
        expect(get('[role="tab"][aria-selected="true"]').textContent).toBe('线边仓设置');

        await change('header select', '13');
        await click('线边仓设置');
        expect(button('保存设置').disabled).toBe(false);
        await change('[name="name"]', '历史旧仓已归档');
        await click('保存设置');
        expect(writes().at(-1)).toMatchObject({
            method: 'PATCH',
            path: 'warehouses/13',
            body: { name: '历史旧仓已归档', is_active: true },
        });
        expect(writes().at(-1).body).not.toHaveProperty('line_ids');
    });

    it('shows actionable receipt and backflush guidance when book balances are empty', async () => {
        await mount(({ path }) => path === 'summary' && json({
            ...summary,
            balances: [],
            kpis: { balance_count: 0, high_value_count: 0, negative_count: 0, preassembly_count: 1 },
        }));
        expect(get('table[aria-label="账面库存"]')).toBeNull();
        expect(container.textContent).toContain('暂无匹配的线边仓账面库存。线边仓仅在「仓库发料并完成产线/工位物料签收」后入账，随后在工位扫码绑料或一般件完工过站时自动倒冲扣减；请确认是否已完成签收，或调整筛选条件。');
    });
});
