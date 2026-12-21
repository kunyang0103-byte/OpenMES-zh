// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import SettingsPage from '../pages/settings/SettingsPage.jsx';
import InventoryErpPage, { ErpSyncControls } from '../pages/warehouse/InventoryErpPage.jsx';

const base = '/api/mes/v1';
const serialPath = `${base}/warehouse/lots/31/serials`;
const warehouse = `${base}/warehouse/erp`;
const settings = `${base}/settings/erp-sync`;
const lot = {
    lot_id: 31, lot_number: 'LOT-31', material_code: 'PUMP', material_name: '冷却水泵', work_order_nos: ['WO-12'],
    quantity_received: 0, outstanding_binding: 3, available_registered: 1, registered_count: 1,
    serial_deficit: 2, missing_count: 2, supplementable_count: 2, can_supplement: true, sources: ['material_dispatch'],
};
const run = { id: 42, trigger: 'manual', status: 'succeeded', source_scope: 'material_dispatch', summary: {} };
const overview = {
    configured: true, configured_feeds: { unified: false, inventory: false, material_dispatch: true },
    available_scopes: ['all', 'material_dispatch'], recent_runs: [run],
};
const ok = (data) => Response.json({ ok: true, data });
let container;
let root;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    sessionStorage.clear();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function SessionReady({ children }) {
    return useAuth().status === 'authenticated' ? children : null;
}

function button(label) {
    return [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
}

async function click(label) {
    await act(async () => button(label).click());
}

async function closeDialog() {
    const dialog = [...container.querySelectorAll('dialog[open]:not([inert])')].at(-1);
    await act(async () => dialog.querySelector('[aria-label="关闭"]').click());
}

async function supplement(serial) {
    const text = container.querySelector('textarea[name="serials"]');
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set.call(text, serial);
        text.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await click('确认补录');
}

async function mount({ settingsPage = false, receiver = false, failRefresh = false } = {}) {
    const Page = settingsPage ? SettingsPage : InventoryErpPage;
    const page = settingsPage ? '/settings?tab=erp' : '/warehouse/inventory';
    const status = settingsPage ? `${settings}/status` : `${warehouse}/reconciliation`;
    const detail = settingsPage ? `${settings}/jobs/42` : `${warehouse}/sync-runs/42`;
    const trigger = settingsPage ? `${settings}/trigger` : `${warehouse}/sync`;
    const roles = receiver ? [] : [settingsPage ? 'Admin' : 'Warehouse Manager'];
    const requests = [];
    let current = { ...lot };
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const path = new URL(url, window.location.href).pathname;
        const method = options.method ?? 'GET';
        const body = options.body && JSON.parse(options.body);
        requests.push({ method, path, body });
        if (path === `${base}/me`) return ok({ id: 7, tenant_id: 12, roles, permissions: receiver ? ['receiving.receive'] : [] });
        if (path === `${base}/warehouse/inventory/materials`) return ok([]);
        if (path === status) return ok(settingsPage ? { ...overview, sources: {} } : {
            erp_sync: { ...overview, sources: [{ source: 'inventory', condition: 'missing' }, { source: 'material_dispatch', condition: 'current' }] },
            stock_documents: [],
        });
        if (path === serialPath) {
            if (method === 'POST') {
                const count = body.serials.length;
                current = { ...current, registered_count: current.registered_count + count,
                    available_registered: current.available_registered + count, serial_deficit: current.serial_deficit - count,
                    missing_count: current.missing_count - count, supplementable_count: current.supplementable_count - count };
            }
            return ok({ ...current, serials: [], created_serials: body?.serials });
        }
        if (path === detail && failRefresh) {
            failRefresh = false;
            return Response.json({ message: '读取失败' }, { status: 503 });
        }
        if (path === trigger || path === detail) return ok({ ...run, missing_serial_lots: current.missing_count > 0 ? [current] : [] });
        throw new Error(`未预期请求 ${path}`);
    }));
    await act(async () => root.render(<MotionConfig reducedMotion="never"><MemoryRouter initialEntries={[page]}>
        <AuthProvider><SessionReady><Page /></SessionReady></AuthProvider>
    </MemoryRouter></MotionConfig>));
    if (!settingsPage) await click('ERP 同步与凭证对账');
    return { requests, status, detail, trigger };
}

it.each([false, true])('仅接通发料时自动选中，完成后直接补录并刷新清单和页面（系统设置 %s）', async (settingsPage) => {
    const { requests, status, detail, trigger } = await mount({ settingsPage });
    const scope = [...container.querySelectorAll('label')].find((label) => label.textContent === '同步范围').control;
    expect(scope.value).toBe('material_dispatch');
    expect(scope.querySelector('[value="inventory"]').disabled).toBe(true);
    expect(container.textContent).toContain('ERP 发料单已接通');
    expect(container.textContent).not.toContain('ERP 快照可能不是最新数据');
    await click(settingsPage ? '立即同步 ERP' : '立即只读同步');
    expect(requests.find((r) => r.path === trigger)).toMatchObject({ method: 'POST', body: { source: 'material_dispatch' } });
    const dialog = container.querySelector('dialog[open]');
    expect(dialog.textContent).toContain('共发现 1 个批次 缺少零件 SN 码，合计缺 2 个');
    for (const label of ['PUMP', '冷却水泵', 'LOT-31', 'WO-12', '1 / 1', '补录零件 SN']) expect(dialog.textContent).toContain(label);
    await click('补录零件 SN');
    expect(requests.at(-1)).toMatchObject({ method: 'GET', path: serialPath });
    await supplement('PART-2');
    expect(dialog.querySelector('table[aria-label="缺 SN 批次清单"]').textContent).toContain('缺 1 个');
    await supplement('PART-3');
    await closeDialog();
    expect(dialog.textContent).toContain('已全部补齐');
    expect(dialog.querySelector('tbody').textContent).toContain('已补齐');
    expect(button('查看缺 SN 清单（1 批）')).toBeUndefined();
    expect(requests.filter((r) => r.path === detail)).toHaveLength(2);
    expect(requests.filter((r) => r.path === status)).toHaveLength(4);
    expect(requests.filter((r) => r.path === serialPath && r.method === 'POST').map((r) => r.body.serials)).toEqual([['PART-2'], ['PART-3']]);
});

it('同步结果可以重开清单，随后从历史明细直接补录', async () => {
    const { requests, detail } = await mount();
    await click('立即只读同步');
    await closeDialog();
    await click('查看缺 SN 清单（1 批）');
    expect(requests.at(-1).path).toBe(detail);
    expect(container.querySelector('dialog[open]').textContent).toContain('LOT-31');
    await closeDialog();
    await click('查看明细');
    expect(container.querySelector('dialog[open] h2').textContent).toBe('ERP 只读同步明细');
    await click('补录零件 SN');
    await supplement('PART-2,PART-3');
    await closeDialog();
    expect(container.textContent).toContain('已全部补齐');
    expect(button('查看缺 SN 清单（1 批）')).toBeUndefined();
});

it('收货员从历史记录补录，无权触发新的同步', async () => {
    await mount({ receiver: true });
    expect(button('立即只读同步')).toBeUndefined();
    await click('查看明细');
    await click('补录零件 SN');
    expect(container.textContent).toContain('补录 / 打印 SN');
});

it('保存后的刷新失败可重试，不误报已补齐', async () => {
    await mount({ failRefresh: true });
    await click('立即只读同步');
    await click('补录零件 SN');
    await supplement('PART-2,PART-3');
    await closeDialog();
    expect(container.textContent).toContain('缺 SN 清单刷新失败');
    expect(container.textContent).not.toContain('已全部补齐');
    expect(button('补录零件 SN').disabled).toBe(true);
    await click('重新读取');
    expect(container.textContent).toContain('已全部补齐');
});

it('空清单不弹窗，部分成功时汇总多批次，显式只读时隐藏补录操作', async () => {
    const trigger = vi.fn()
        .mockResolvedValueOnce({ data: { ...run, missing_serial_lots: [] } })
        .mockResolvedValueOnce({ data: { ...run, status: 'partial', missing_serial_lots: [
            lot, { ...lot, lot_id: 32, lot_number: 'LOT-32', missing_count: 4 },
        ] } });
    await act(async () => root.render(<MotionConfig reducedMotion="never">
        <ErpSyncControls sync={overview} canSupplement={false} trigger={trigger} buttonLabel="立即只读同步" />
    </MotionConfig>));
    await click('立即只读同步');
    expect(container.querySelector('dialog[open]')).toBeNull();
    await click('立即只读同步');
    expect(container.textContent).toContain('共发现 2 个批次 缺少零件 SN 码，合计缺 6 个');
    expect(container.textContent).toContain('无补录权限');
    expect(button('补录零件 SN')).toBeUndefined();
});
