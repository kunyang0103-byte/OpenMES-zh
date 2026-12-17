// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';

const vouchers = '/api/mes/v1/warehouse/vouchers';
const json = (data) => Response.json({ ok: true, data });
const lot = {
    id: 11, material_id: 8, revision: 'A', lot_number: 'LOT-SN', quantity_available: 8,
    tracking_type: 'serial', registered_serial_count: 0, free_serial_count: 0,
};
const line = {
    id: 31, line_no: 1, material_id: 8, material_code: 'PUMP', material_name: '水泵', material_revision: 'A',
    tracking_type: 'serial', supply_mode: 'factory_bind', is_consumable: false, requires_line_sign: true,
    step_no: 1, per_unit_qty: '2.0000', qty_requested: '4.0000', qty_issued: '0.0000', uom: '件',
    available_lots: [lot], execution_transfers: [],
};
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;
let writes;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    writes = [];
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

function Ready() {
    return useAuth().status === 'authenticated' ? <MaterialVouchersPage /> : null;
}

async function mount(lines = [line], approvalNames) {
    const voucher = {
        id: 21, voucher_no: 'ISS-21', status: 'requested', voucher_type: 'auto_on_release', work_order_id: 12,
        work_order: { id: 12, order_no: 'WO-12', planned_qty: 2 }, lines, approval_names: approvalNames,
    };
    vi.stubGlobal('fetch', async (url, options) => {
        const { pathname } = new URL(url, location.origin);
        if (pathname === '/api/mes/v1/me') return json({ id: 7, tenant_id: 1, permissions: ['receiving.receive'], roles: [] });
        if (pathname === vouchers) return json({ vouchers: [voucher], counts: {} });
        if (pathname === vouchers + '/21') return json(voucher);
        if (pathname === '/api/mes/v1/warehouse/substitutes') return json([]);
        if (options.method === 'POST') {
            writes.push({ path: pathname, body: JSON.parse(options.body) });
            return json(voucher);
        }
        throw new Error(`未预期的请求 ${pathname}`);
    });
    await act(async () => root.render(
        <MotionConfig reducedMotion="never"><MemoryRouter initialEntries={['/warehouse/issues?voucher=21']}>
            <AuthProvider><ToastProvider><Ready /></ToastProvider></AuthProvider>
        </MemoryRouter></MotionConfig>,
    ));
}

const dialog = () => container.querySelector('dialog[open]');
const lotButtons = () => dialog().querySelectorAll('[aria-label="可发料批次"] button');
const quantity = () => dialog().querySelector('[name="scan-quantity"]');

async function click(target) {
    const node = typeof target === 'string'
        ? [...container.querySelectorAll('button')].find((button) => button.textContent.trim() === target) : target;
    expect(node?.disabled).toBe(false);
    await act(async () => node.click());
}

async function change(node, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
        node.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

describe('仓库发料时补录零件序列号', () => {
    it.each([
        [null, 8, 'serial', true],
        ['batch', null, 'serial', false],
        ['serial', 9, null, false],
    ])('旧单据和替代批次只按实际适用的追溯要求提示补码 %s / %s / %s', async (mode, materialId, tracking, required) => {
        const selected = { ...lot, material_id: materialId, tracking_type: tracking, substitute_approval_ids: [251] };
        await mount([{ ...line, tracking_type: mode, capture_mode: null, available_lots: [selected] }], { 251: '替代批准' });
        await click('仓库扫码发料');
        expect(lotButtons()[0].textContent.includes('缺 SN')).toBe(required);
    });

    it.each(['batch', 'none'])('本料按工单的 %s 采集方式发料，不占用同批次的序列号', async (capture_mode) => {
        await mount([{ ...line, capture_mode }]);
        await click('仓库扫码发料');
        expect(lotButtons()[0].textContent).not.toContain('缺 SN');
        await click(lotButtons()[0]);
        await change(quantity(), '1');
        expect(dialog().querySelector('textarea')).toBeNull();
        await click('确认仓库发料');
        expect(writes[0].body).not.toHaveProperty('serials');
    });

    it('本料主数据降级后仍按发料单快照要求补录序列号', async () => {
        await mount([{ ...line, capture_mode: 'serial', available_lots: [{ ...lot, tracking_type: 'batch' }] }]);
        await click('仓库扫码发料');
        expect(lotButtons()[0].textContent).toContain('缺 SN');
        await click(lotButtons()[0]);
        await change(quantity(), '1');
        expect(dialog().querySelector('textarea').required).toBe(true);
        expect(dialog().textContent).not.toContain('去补录本批零件 SN');
    });

    it('批准替代料按实际批次的追溯方式补录序列号', async () => {
        const replacement = { ...lot, material_id: 9, substitute_approval_ids: [251] };
        await mount([{ ...line, capture_mode: 'batch', tracking_type: 'batch', available_lots: [replacement] }], { 251: '替代批准' });
        await click('仓库扫码发料');
        expect(lotButtons()[0].textContent).toContain('缺 SN');
        await click(lotButtons()[0]);
        await change(quantity(), '1');
        expect(dialog().querySelector('textarea').required).toBe(true);
    });

    it('批量发料读取单据全部可用替代批准名称，不受列表分页限制', async () => {
        const replacement = { ...lot, material_id: 9, substitute_approval_ids: [251] };
        await mount([{ ...line, available_lots: [replacement] }], { 251: '工序 1 · 水泵替代批准' });
        await click('按 N 台套批量发料');
        expect(dialog().querySelector('option[value="251"]').textContent).toBe('工序 1 · 水泵替代批准');
        expect(dialog().textContent).not.toContain('批准 #251');
        expect(dialog().querySelector('button[type="submit"]').disabled).toBe(true);
    });

    it('同一批次按勾选顺序抵减可用库存，取消首行后释放数量', async () => {
        const shared = { ...lot, quantity_available: 3, free_serial_count: 3 };
        await mount([31, 32].map((id, index) => ({ ...line, id, line_no: index + 1, available_lots: [shared] })));
        await click('按 N 台套批量发料');
        const [first, second] = dialog().querySelectorAll('.mes-batch-line');
        const confirm = dialog().querySelector('button[type="submit"]');
        expect(second.querySelector('input[type="number"]').max).toBe('1');
        expect(second.textContent).toContain('批次库存不足，仅余 1 件');
        expect(confirm.disabled).toBe(true);
        expect(confirm.title).toContain('合计数量超过批次库存');
        await click(first.querySelector('input[type="checkbox"]'));
        expect(second.querySelector('input[type="number"]').max).toBe('3');
        expect(confirm.disabled).toBe(false);
        expect(writes).toHaveLength(0);
    });

    it('上架已登记的可用序列号足够时无需补录，提交时省略序列号', async () => {
        await mount([{ ...line, available_lots: [{ ...lot, registered_serial_count: 4, free_serial_count: 2 }] }]);
        await click('仓库扫码发料');
        expect(lotButtons()[0].textContent).toContain('已录 SN 2');
        await click(lotButtons()[0]);
        await change(quantity(), '2');
        expect(dialog().textContent).toContain('该批次已登记可用零件 SN（可用 2 个），本次发料无需补录。');
        expect(dialog().querySelector('textarea')).toBeNull();
        await click('确认仓库发料');
        expect(writes).toEqual([{ path: vouchers + '/21/lines/31/issue', body: {
            lot: 'LOT-SN', quantity: '2', reference: expect.any(String),
        } }]);
    });

    it('校验整数、缺口、重复和长度，切换批次清空已录内容，按行提交去空白后的序列号', async () => {
        await mount([{ ...line, available_lots: [lot, { ...lot, id: 12, lot_number: 'LOT-2' }] }]);
        await click('仓库扫码发料');
        expect(lotButtons()[0].textContent).toContain('缺 SN');
        await click(lotButtons()[0]);
        await change(quantity(), '1.5');
        expect(dialog().textContent).toContain('序列号物料发料数量须为正整数。');
        await click('确认仓库发料');
        await change(quantity(), '2');
        expect(dialog().textContent).toContain('发料须补录 2 个 SN');
        const field = () => dialog().querySelector('textarea');
        expect(field().required).toBe(true);
        await change(field(), 'SN-A');
        expect(dialog().textContent).toContain('已录 1 / 2');
        await click('确认仓库发料');
        expect(dialog().textContent).toContain('请补录 2 个零件 SN');
        await change(field(), 'SN-A\n SN-A ');
        await click('确认仓库发料');
        expect(dialog().textContent).toContain('零件序列号不能重复。');
        await change(field(), 'SN-A\n' + 'X'.repeat(101));
        await click('确认仓库发料');
        expect(dialog().textContent).toContain('不能超过 100 个字符');
        expect(writes).toHaveLength(0);
        await click(lotButtons()[1]);
        expect(field().value).toBe('');
        await change(field(), ' SN-B \r\n\n SN-C ');
        await click('确认仓库发料');
        expect(writes).toEqual([{ path: vouchers + '/21/lines/31/issue', body: {
            lot: 'LOT-2', quantity: '2', reference: expect.any(String), serials: ['SN-B', 'SN-C'],
        } }]);
    });

    it('单行发料 1 件时同步补齐此前缺少的 2 个序列号', async () => {
        await mount([{ ...line, available_lots: [{ ...lot, free_serial_count: 0, serial_deficit: 2 }] }]);
        await click('仓库扫码发料');
        await click(lotButtons()[0]);
        await change(quantity(), '1');
        expect(dialog().textContent).toContain('发料须补录 3 个 SN');
        expect(dialog().textContent).toContain('其中 2 个 SN 用于补齐此前发料的缺口');
        const field = dialog().querySelector('textarea');
        await change(field, 'NEW-1');
        await click('确认仓库发料');
        expect(writes).toHaveLength(0);
        await change(field, 'OLD-1\nOLD-2\nNEW-1');
        await click('确认仓库发料');
        expect(writes[0].body).toMatchObject({ quantity: '1', serials: ['OLD-1', 'OLD-2', 'NEW-1'] });
    });

    it('同批次的历史缺口只由首个勾选行补齐，后续行仅补录本行数量', async () => {
        const shared = { ...line, per_unit_qty: '1.0000', available_lots: [{ ...lot, free_serial_count: 0, serial_deficit: 2 }] };
        await mount([shared, { ...shared, id: 32, line_no: 2, step_no: 2 }]);
        await click('按 N 台套批量发料');
        const [first, second] = dialog().querySelectorAll('.mes-batch-line');
        expect(first.textContent).toContain('需补录 3 个零件 SN');
        expect(second.textContent).toContain('需补录 1 个零件 SN');
        const toggle = first.querySelector('input[type="checkbox"]');
        await click(toggle);
        expect(second.textContent).toContain('需补录 3 个零件 SN');
        await click(toggle);
        expect(second.textContent).toContain('需补录 1 个零件 SN');
        await change(first.querySelector('textarea'), 'OLD-1\nOLD-2\nNEW-1');
        await change(second.querySelector('textarea'), 'NEW-2');
        await click('确认批量发料');
        expect(writes[0].body.items).toEqual([
            { line_id: 31, lot: 'LOT-SN', quantity: '1', substitute_approval_id: null, serials: ['OLD-1', 'OLD-2', 'NEW-1'] },
            { line_id: 32, lot: 'LOT-SN', quantity: '1', substitute_approval_id: null, serials: ['NEW-2'] },
        ]);
    });

    it('批量发料逐行校验并提交缺失序列号，辅料无需补录', async () => {
        const consumable = { ...line, id: 32, line_no: 2, supply_mode: 'factory_consumable', is_consumable: true };
        await mount([line, consumable]);
        await click('按 N 台套批量发料');
        expect(dialog().querySelectorAll('textarea')).toHaveLength(1);
        const field = dialog().querySelector('textarea');
        expect(field.required).toBe(true);
        await change(field, 'S1');
        await click('确认批量发料');
        expect(writes).toHaveLength(0);
        expect(dialog().textContent).toContain('第 1 行（PUMP）');
        await change(field, 'S1\n S2');
        await click('确认批量发料');
        expect(writes).toEqual([{ path: vouchers + '/21/batch-issue', body: { reference: expect.any(String), items: [
            { line_id: 31, lot: 'LOT-SN', quantity: '2', substitute_approval_id: null, serials: ['S1', 'S2'] },
            { line_id: 32, lot: 'LOT-SN', quantity: '2', substitute_approval_id: null },
        ] } }]);
    });

    it('同批次按勾选顺序分配可用序列号，取消勾选后归还额度且不提交隐藏内容', async () => {
        const shared = { ...line, available_lots: [{ ...lot, registered_serial_count: 5, free_serial_count: 3 }] };
        await mount([shared, { ...shared, id: 32, line_no: 2, step_no: 2 }]);
        await click('按 N 台套批量发料');
        const [first, second] = dialog().querySelectorAll('.mes-batch-line');
        expect(first.textContent).toContain('已录 SN');
        expect(first.querySelector('textarea')).toBeNull();
        expect(second.textContent).toContain('需补录 1 个零件 SN');
        await change(second.querySelector('textarea'), 'S3');
        await click(first.querySelector('input[type="checkbox"]'));
        expect(second.textContent).toContain('已录 SN');
        expect(second.querySelector('textarea')).toBeNull();
        await click('确认批量发料');
        expect(writes[0].body.items).toEqual([{ line_id: 32, lot: 'LOT-SN', quantity: '2', substitute_approval_id: null }]);
    });
});
