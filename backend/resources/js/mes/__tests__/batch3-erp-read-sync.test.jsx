// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import InventoryErpPage, { ErpSnapshotStatus } from '../pages/warehouse/InventoryErpPage.jsx';
import SettingsPage from '../pages/settings/SettingsPage.jsx';

const base = '/api/mes/v1';
const warehouse = `${base}/warehouse/erp`;
const settings = `${base}/settings/erp-sync`;
const stamp = '2026-12-14T08:00:00+08:00';
const domains = ['inventory', 'receiving', 'material_dispatch', 'finished_outbound', 'purchase', 'bom', 'sales'];
const labels = ['原材料库存', '来料入库', 'ERP 领发料', '成品出库', '采购订单', 'BOM 清单', '销售订单'];
const run = { id: 42, started_at: stamp, trigger: 'schedule', source_scope: 'all', status: 'partial', duration_ms: 123 };
const detail = {
    ...run, error_message: '有一条库存记录未导入。',
    summary: {
        inventory: { imported: 12, updated: 3, skipped: 2, errors: 1 },
        sales: { imported: 4, updated: 0, skipped: 0, errors: 0 },
    },
    error_samples: [
        { domain: 'inventory', row: 9, ref: 'PI/2026/0001', message: '批次对应的库位不存在。' },
        { domain: 'inventory', row: 10, ref: 'WO-2026/01', message: '/example/trace' },
    ],
};
const sync = {
    configured: true, auto_sync_enabled: true, interval_minutes: 5, max_age_hours: 24, last_success_at: stamp,
    sources: domains.map((source) => ({ source, snapshot_at: stamp, condition: 'current' })), recent_runs: [run],
};
const settingsSync = {
    ...sync, sources: Object.fromEntries(domains.map((domain) => [domain, { snapshot_at: stamp, condition: 'fresh' }])),
};
const ok = (data) => Response.json({ ok: true, data });
let container;
let root;
let restoreDialog;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const prototype = HTMLDialogElement.prototype;
    const methods = Object.fromEntries(['showModal', 'close'].map((name) => [name, Object.getOwnPropertyDescriptor(prototype, name)]));
    Object.defineProperties(prototype, {
        showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
        close: { configurable: true, value() { this.removeAttribute('open'); } },
    });
    restoreDialog = () => Object.entries(methods).forEach(([name, descriptor]) => {
        if (descriptor) Object.defineProperty(prototype, name, descriptor);
        else delete prototype[name];
    });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restoreDialog();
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

async function mount(Page, status, { roles = ['Warehouse Manager'], permissions = [], trigger } = {}) {
    const requests = [];
    const path = Page === SettingsPage ? '/settings?tab=erp' : '/warehouse/inventory';
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const { pathname } = new URL(url, window.location.href);
        const method = options.method ?? 'GET';
        requests.push({ method, pathname, ...(options.body && {
            body: JSON.parse(options.body), idempotencyKey: options.headers.get('Idempotency-Key'),
        }) });
        if (pathname === `${base}/me`) return ok({ id: 7, tenant_id: 12, name: '同步测试员', roles, permissions });
        if (pathname === `${base}/warehouse/inventory/materials`) return ok([]);
        if (pathname === `${warehouse}/reconciliation`) return ok({ erp_sync: status, stock_documents: [] });
        if (pathname === `${settings}/status`) return ok(status);
        if (pathname === `${warehouse}/sync` || pathname === `${settings}/trigger`) return trigger();
        if (pathname === `${warehouse}/sync-runs/42` || pathname === `${settings}/jobs/42`) return ok(detail);
        throw new Error(`未预期的请求 ${method} ${pathname}`);
    }));
    await act(async () => root.render(<MotionConfig reducedMotion="never"><MemoryRouter initialEntries={[path]}>
        <AuthProvider><SessionReady><Page /></SessionReady></AuthProvider>
    </MemoryRouter></MotionConfig>));
    if (Page === InventoryErpPage) await click('ERP 同步与凭证对账');
    return requests;
}

function expectRecentRun() {
    const table = container.querySelector('table[aria-label="最近 ERP 只读同步记录"]');
    expect([...table.querySelectorAll('tbody td')].slice(1).map((cell) => cell.textContent))
        .toEqual(['定时轮询', '全部域', '部分成功', '123 ms', '查看明细']);
}

async function expectDetail(requests, pathname, title) {
    await click('查看明细');
    expect(requests.at(-1)).toEqual({ method: 'GET', pathname });
    const dialog = container.querySelector('dialog[open]');
    expect(dialog.querySelector('h2').textContent).toBe(title);
    expect(dialog.textContent).toContain('有一条库存记录未导入。');
    expect([...dialog.querySelectorAll('tbody tr')].map((row) => [...row.cells].map((cell) => cell.textContent))).toEqual([
        ['原材料库存', '12', '3', '2', '1'], ['销售订单', '4', '0', '0', '0'],
    ]);
    expect(dialog.textContent).toContain('原材料库存 · 第 9 行 · PI/2026/0001 · 批次对应的库位不存在。');
    expect(dialog.textContent).toContain('原材料库存 · 第 10 行 · WO-2026/01 · 错误详情已隐藏');
    expect(dialog.textContent).not.toContain('/example/trace');
}

describe('仓库 ERP 只读同步', () => {
    it('同步服务返回配置项名称时仅提示联系管理员', async () => {
        await mount(InventoryErpPage, { ...sync, last_error: '请配置 MES_ERP_INVENTORY_READ_URL' });
        expect(container.textContent).toContain('请联系管理员检查 ERP 只读数据源配置');
        expect(container.textContent).not.toContain('MES_ERP_');
    });

    it('仓库主管按范围同步库存，刷新对账数据并按需查看部分成功的明细', async () => {
        const requests = await mount(InventoryErpPage, sync, { trigger: () => ok({ ...detail, source_scope: 'inventory' }) });
        expect(requests.map(({ pathname }) => pathname)).toEqual([
            `${base}/me`, `${base}/warehouse/inventory/materials`, `${warehouse}/reconciliation`,
        ]);
        expect([...container.querySelectorAll('.mes-kpi-grid strong')].map((node) => node.textContent)).toEqual(labels);
        expect(container.textContent).toContain('只读自动轮询 · 每 5 分钟');
        expectRecentRun();
        const scope = [...container.querySelectorAll('label')].find((label) => label.textContent === '同步范围').control;
        expect([...scope.options].map((option) => option.value)).toEqual(['all', ...domains]);
        await act(async () => {
            scope.value = 'inventory';
            scope.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await click('立即只读同步');
        expect(requests.slice(3)).toEqual([
            { method: 'POST', pathname: `${warehouse}/sync`, body: { source: 'inventory' }, idempotencyKey: null },
            { method: 'GET', pathname: `${warehouse}/reconciliation` },
        ]);
        expect(container.querySelector('.mes-alert--warning').textContent).toContain('原材料库存 · 部分成功');
        await expectDetail(requests, `${warehouse}/sync-runs/42`, 'ERP 只读同步明细');
    });

    it('仅有收货权限时可看状态，不能触发同步', async () => {
        await mount(InventoryErpPage, sync, { roles: [], permissions: ['receiving.receive'] });
        expect(container.textContent).toContain('只读自动轮询');
        expect(button('立即只读同步')).toBeUndefined();
        expect(container.querySelector('select')).toBeNull();
    });

    it('未配置接口时提示仓库主管并禁用同步', async () => {
        const requests = await mount(InventoryErpPage, { ...sync, configured: false });
        expect(container.textContent).toContain('未配置只读接口');
        expect(container.textContent).not.toContain('同步正常');
        expect(container.textContent).toContain('请联系系统管理员配置只读拉取地址后再同步。');
        expect(button('立即只读同步').disabled).toBe(true);
        await click('立即只读同步');
        expect(requests).toHaveLength(3);
    });

    it('兼容只含快照列表的旧响应，独立渲染时不请求接口', async () => {
        const fetcher = vi.fn();
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<MotionConfig reducedMotion="never">
            <ErpSnapshotStatus sync={{ sources: [{ source: 'purchase', condition: 'stale', snapshot_at: stamp }] }} />
        </MotionConfig>));
        expect(container.textContent).toContain('快照已过期');
        expect(container.textContent).not.toContain('轮询');
        expect(button('立即只读同步')).toBeUndefined();
        expect(fetcher).not.toHaveBeenCalled();
    });

    it('提示范围校验错误和失败原因，隐藏接口返回的连接信息', async () => {
        const trigger = vi.fn()
            .mockImplementationOnce(() => Response.json({ code: 'VALIDATION_FAILED', errors: { source: ['请选择有效的同步范围。'] } }, { status: 422 }))
            .mockImplementationOnce(() => ok({ ...run, status: 'failed', error_message: '无法读取库存快照。' }));
        await mount(InventoryErpPage, { ...sync, auto_sync_enabled: false, last_error: '异常 /example/trace' }, { trigger });
        expect(container.textContent).toContain('只读同步（自动轮询已停用）');
        expect(container.textContent).toContain('错误详情已隐藏');
        expect(container.textContent).not.toContain('同步正常');
        expect(container.textContent).not.toContain('/example/trace');
        await click('立即只读同步');
        expect(container.querySelector('[role="alert"]').textContent).toContain('请选择有效的同步范围。');
        await click('立即只读同步');
        expect(container.querySelector('[role="alert"]').textContent).toContain('无法读取库存快照。');
    });
});

describe('系统设置中的 ERP 同步', () => {
    it('管理员看到七个域，处理并发冲突后重试成功，再查看历史错误明细', async () => {
        let complete;
        const trigger = vi.fn()
            .mockImplementationOnce(() => Response.json({ ok: false, code: 'STATE_CONFLICT', message: '已有同步任务正在执行。' }, { status: 409 }))
            .mockImplementationOnce(() => new Promise((resolve) => { complete = resolve; }));
        const requests = await mount(SettingsPage, { ...settingsSync, last_error: '上次拉取超时。' }, { roles: ['Admin'], trigger });
        expect(requests.map(({ pathname }) => pathname)).toEqual([`${base}/me`, `${settings}/status`]);
        expect(container.textContent).toContain('仅只读拉取（不写回 ERP）');
        expect(container.textContent).toContain('自动轮询每 5 分钟');
        expect(container.querySelector('.mes-alert--warning').textContent).toContain('上次拉取超时。');
        expect([...container.querySelectorAll('li strong')].map((node) => node.textContent))
            .toEqual(labels.map((label) => label === 'BOM 清单' ? '物料清单 BOM' : label));
        expectRecentRun();
        await click('立即同步 ERP');
        expect(container.querySelector('[role="alert"]').textContent).toContain('已有同步任务正在执行。');
        await click('立即同步 ERP');
        expect(button('同步中…').disabled).toBe(true);
        await click('同步中…');
        expect(trigger).toHaveBeenCalledTimes(2);
        await act(async () => complete(ok({ ...run, id: 43, trigger: 'manual', status: 'succeeded' })));
        const post = { method: 'POST', pathname: `${settings}/trigger`, body: { source: 'all' }, idempotencyKey: null };
        expect(requests.slice(2)).toEqual([post, post, { method: 'GET', pathname: `${settings}/status` }]);
        expect(container.querySelector('[role="alert"]')).toBeNull();
        expect(container.querySelector('.mes-alert--ok').textContent).toContain('同步成功');
        await expectDetail(requests, `${settings}/jobs/42`, 'ERP 同步任务明细');
    });

    it('旧版数据缺少部分来源时仍显示所有卡片，未配置时禁止提交', async () => {
        await mount(SettingsPage, { configured: false, max_age_hours: 24, sources: { purchase: { condition: 'stale' } } }, { roles: ['Admin'] });
        expect(container.querySelectorAll('li strong')).toHaveLength(7);
        expect(container.textContent).toContain('已过期');
        expect(container.textContent).toContain('未知');
        expect(button('立即同步 ERP').disabled).toBe(true);
        expect(button('查看明细')).toBeUndefined();
    });
});
