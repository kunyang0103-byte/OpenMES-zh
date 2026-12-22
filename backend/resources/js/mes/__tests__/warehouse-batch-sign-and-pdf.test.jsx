// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';

const base = '/api/mes/v1/warehouse/vouchers';
const detail = base + '/21';
const json = (data) => Response.json({ ok: true, data });
const lot = { id: 5, lot_number: 'LOT-NEW', revision: 'A', material_id: 10, quantity_available: 8 };
const line = {
    id: 31, line_no: 1, material_id: 10, material_code: 'MAT-A', material_name: '密封圈', material_revision: 'A',
    requires_line_sign: true, per_unit_qty: '1.0000', step_no: 1, uom: '件',
    qty_requested: '4.0000', qty_issued: '2.0000', qty_received: '0.0000', available_lots: [lot],
    execution_transfers: [
        { id: 41, lot: 'LOT-A', quantity: 1, issued_by: 8, can_sign: true },
        { id: 42, lot: 'LOT-B', quantity: 1, issued_by: null, issued_source: 'erp', can_sign: true },
    ],
};
const blocked = {
    ...line, id: 32, line_no: 2, material_code: 'MAT-B', qty_issued: 4,
    execution_transfers: [{ id: 43, lot: 'LOT-STOP', quantity: 4, issued_by: 9, can_sign: false, blocked_reason: '批次已停用' }],
};
const voucher = {
    id: 21, voucher_no: 'ISS-DEMO-21', voucher_type: 'auto_on_release', status: 'picking', work_order_id: 13,
    work_order: { id: 13, order_no: 'WO-DEMO', planned_qty: 4 }, lines: [line, blocked], approval_names: {},
    execution_transfers: [...line.execution_transfers, ...blocked.execution_transfers],
};
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;
let writes;
let reads;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    writes = [];
    reads = [];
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

async function mount(permissions, save, current = voucher) {
    vi.stubGlobal('fetch', async (url, options) => {
        const path = new URL(url, location.origin).pathname;
        if (path === '/api/mes/v1/me') return json({ id: 7, tenant_id: 1, permissions, roles: [] });
        if (options.method === 'POST') {
            const body = JSON.parse(options.body);
            writes.push({ path, body });
            return save(body);
        }
        reads.push(path);
        if (path === base) return json({ vouchers: [current], counts: {} });
        if (path === detail) return json(current);
        throw new Error('未预期的请求 ' + path);
    });
    await act(async () => root.render(
        <MotionConfig reducedMotion="always"><MemoryRouter initialEntries={['/warehouse/issues?voucher=21']}>
            <AuthProvider><ToastProvider><Ready /></ToastProvider></AuthProvider>
        </MemoryRouter></MotionConfig>,
    ));
}

function button(name) {
    return [...container.querySelectorAll('button')].find((el) => el.textContent.trim() === name);
}

async function click(target) {
    const node = typeof target === 'string' ? button(target) : target;
    expect(node?.disabled).toBe(false);
    await act(async () => node.click());
}

describe('发料单签收与出库单', () => {
    it('勾选整行后可取消单个批次，跳过受阻行并刷新详情和队列', async () => {
        await mount(['execution.material_sign'], () => json({ ...voucher, batch_result: { signed_count: 1, skipped: [] } }));
        expect(button('批量签收已选（0）')).toBeUndefined();
        expect(button('产线扫码核量签收')).toBeDefined();
        expect(container.querySelector('[aria-label="勾选第 2 行可签批次"]').disabled).toBe(true);
        expect(container.textContent).toContain('批次已停用');
        const row = container.querySelector('[aria-label="勾选第 1 行可签批次"]');
        await click(row);
        expect(button('批量签收已选（2）').disabled).toBe(false);
        await click(container.querySelector('[aria-label^="勾选批次 LOT-A"]'));
        expect(row.indeterminate).toBe(true);
        await click('批量签收已选（1）');
        expect(writes).toEqual([{ path: detail + '/batch-receive', body: { transfer_ids: [42] } }]);
        expect(reads.filter((path) => path === detail)).toHaveLength(2);
        expect(reads.filter((path) => path === base)).toHaveLength(2);
        expect(container.textContent).toContain('已足量签收 1 个批次');
        expect(row.checked).toBe(false);
    });

    it('整单足量签收展示跳过明细，失败时不显示成功', async () => {
        await mount(['execution.material_sign'], () => writes.length === 1
            ? Response.json({ errors: { execution: ['待签记录已变更'] } }, { status: 422 })
            : json({ ...voucher, batch_result: { signed_count: 2, skipped: [{ transfer_id: 43, reason: '已冻结' }] } }));
        await click('一键整单签收');
        expect(container.textContent).toContain('待签记录已变更');
        expect(container.textContent).not.toContain('已足量签收');
        await click('一键整单签收');
        expect(writes[1]).toEqual({ path: detail + '/batch-receive', body: { mode: 'all' } });
        expect(container.textContent).toContain('已足量签收 2 个批次，跳过 1 个批次（已冻结）');
    });

    it('本人发料或已自动签收时隐藏整单签收并提示', async () => {
        await mount(['execution.material_sign'], null, { ...voucher, lines: [{ ...line, execution_transfers: [
            { id: 41, issued_by: 7 }, { id: 42, auto_signed: true },
        ] }] });
        expect(button('一键整单签收')).toBeUndefined();
        expect(button('产线扫码核量签收')).toBeUndefined();
        expect(container.textContent).toContain('暂无可签收批次');
    });

    it('重复提交发料凭据仅提示整单补打，避免把历史批次当作本次出库', async () => {
        await mount(['receiving.receive'], () => json({ ...voucher, last_issued_transfer_ids: [] }));
        await click('按 N 台套批量发料');
        await click('确认批量发料');
        expect(container.textContent).toContain('本次没有新增出库记录');
        expect(button('仅本次出库')).toBeUndefined();
        expect(container.querySelector('iframe').getAttribute('src')).toBe(detail + '/outbound-pdf?disposition=inline');
    });

    it.each([false, true])('发料保存后自动预览本次出库，支持直接打印、切换范围和整单补打，批量发料 %s', async (batch) => {
        await mount(['receiving.receive'], () => json({
            ...voucher, last_issued_transfer_ids: [44],
            execution_transfers: [...voucher.execution_transfers, { id: 44, lot: 'LOT-NEW', quantity: 1 }],
        }));
        expect(button('一键整单签收')).toBeUndefined();
        expect(container.querySelector('iframe')).toBeNull();
        if (batch) {
            await click('按 N 台套批量发料');
            await click('确认批量发料');
        } else {
            await click('仓库扫码发料');
            await click('LOT-NEW · 8.000');
            await click('按 1 台发料（1）');
            await click('确认仓库发料');
        }
        expect(writes[0].path).toBe(detail + (batch ? '/batch-issue' : '/lines/31/issue'));
        const frame = container.querySelector('iframe[title="出库单 PDF 预览"]');
        const pdf = detail + '/outbound-pdf?';
        expect(frame.getAttribute('src')).toBe(pdf + 'transfer_ids=44&disposition=inline');
        const modal = frame.closest('dialog');
        expect(modal.textContent).toContain('本次出库共 1 笔');
        expect(modal.querySelector('a[download]').getAttribute('href')).toBe(pdf + 'transfer_ids=44&disposition=attachment');
        expect(modal.querySelector('a[target="_blank"]').rel).toBe('noopener noreferrer');
        const print = vi.fn();
        frame.contentWindow.print = print;
        await act(async () => frame.dispatchEvent(new Event('load')));
        await click('立即打印出库单');
        expect(print).toHaveBeenCalledOnce();
        await click('整张发料单');
        expect(modal.querySelector('a[download]').getAttribute('href')).toBe(pdf + 'disposition=attachment');
        await click('稍后打印');
        expect(container.querySelector('iframe')).toBeNull();
        expect(button('打印出库单 (PDF)')).toBeUndefined();
        await click('打印 / 导出');
        await click('打印出库单 (PDF)');
        expect(container.querySelector('iframe').getAttribute('src')).toBe(pdf + 'disposition=inline');
        expect(button('仅本次出库')).toBeUndefined();
    });
});
