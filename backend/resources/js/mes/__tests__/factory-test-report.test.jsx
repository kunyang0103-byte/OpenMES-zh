// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import FqcQueueTab from '../pages/quality/FqcQueueTab.jsx';
import TracePage from '../pages/trace/TracePage.jsx';

const api = '/api/mes/v1';
const sn = 'SN/08+甲&2';
const unit = { id: 9, sn, psn: 'PSN-008', order_id: 1, status: 'completed' };
const reports = () => [...document.querySelectorAll('a[href*="/factory-test-report?"]')];
const internalUrl = `${api}/trace/factory-test-report?q=SN%2F08%2B%E7%94%B2%262`;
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
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function mount(path, data, { afterSales = false, canView = true } = {}) {
    const permissions = [...(canView ? ['view work orders'] : []), ...(afterSales ? ['trace.after-sales'] : [])];
    const ok = (value) => Response.json({ ok: true, data: value });
    const requests = vi.fn(async (request) => {
        const url = new URL(request, location.origin);
        if (url.pathname === `${api}/me`) return ok({
            user: { id: 1 }, roles: afterSales ? ['After Sales'] : ['Operator'], permissions,
        });
        if (url.pathname.endsWith('/readiness')) return ok({ items: [], pending_sign_count: 0 });
        if (url.pathname.endsWith('/shortages')) return ok([]);
        return ok(data);
    });
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(
        <MotionConfig reducedMotion="never"><MemoryRouter initialEntries={[path]}><AuthProvider><ToastProvider>
            <Routes>
                <Route path="/trace" element={<TracePage />} />
                <Route path="/orders/:orderId" element={<OrderTravelerPage />} />
                <Route path="/quality" element={<FqcQueueTab can={(permission) => permissions.includes(permission)} />} />
            </Routes>
        </ToastProvider></AuthProvider></MemoryRouter></MotionConfig>,
    ));
    expect(requests.mock.calls.some(([url]) => String(url).includes('/factory-test-report'))).toBe(false);
}

describe('出厂测试报告 PDF', () => {
    it('从内部别名查询结果按实际 SN 导出，与工单链接并列', async () => {
        await mount('/trace?q=ALIAS-01', { type: 'serial', unit });
        expect(container.textContent).toContain('打开生产工单');
        expect(reports()).toHaveLength(1);
        expect(reports()[0].textContent).toBe('导出出厂测试报告 (PDF)');
        expect(reports()[0].getAttribute('href')).toBe(internalUrl);
    });

    it('未绑定 SN 的内部单台使用 PSN', async () => {
        await mount('/trace?q=PSN-008', { type: 'serial', unit: { ...unit, sn: null } });
        expect(reports()[0].getAttribute('href')).toBe(`${api}/trace/factory-test-report?q=PSN-008`);
    });

    it('工单汇总中没有单台报告入口', async () => {
        await mount('/trace?q=WO-1', { type: 'work_order', order: { id: 1, order_no: 'WO-1' }, units: [unit] });
        expect(container.textContent).toContain('打开生产工单');
        expect(reports()).toHaveLength(0);
    });

    it.each([true, false])('售后抬头和随货单据均按 SN 下载，装箱单可用状态为 %s', async (available) => {
        await mount('/trace?view=after-sales&serial=SN-8', {
            serial: sn, packing_list_available: available, shipped_at: '2026-12-15T04:30:00Z',
        }, { afterSales: true });
        expect(reports()).toHaveLength(2);
        for (const link of reports()) {
            expect(link.textContent).toBe('下载出厂测试报告 PDF');
            expect(link.getAttribute('href')).toBe(`${api}/after-sales/factory-test-report?serial=SN%2F08%2B%E7%94%B2%262`);
            expect(link.rel).toContain('noopener');
        }
        expect(container.textContent.includes('下载出厂装箱单 PDF')).toBe(available);
        expect(container.querySelector('a[href*="/trace/factory-test-report"]')).toBeNull();
    });

    it.each([true, false])('待终检列表按工单权限预览，只提供已绑定 SN 的报告，权限为 %s', async (canView) => {
        await mount('/quality', [
            { unit_id: 9, card_id: 3, work_order_id: 1, order_no: 'WO-1', sn },
            { unit_id: 10, card_id: 4, work_order_id: 1, order_no: 'WO-1', sn: null },
        ], { canView });
        expect(container.textContent).toContain('签署 FQC 放行');
        expect(reports()).toHaveLength(canView ? 1 : 0);
        if (canView) expect(reports()[0].getAttribute('href')).toBe(`${internalUrl}&disposition=inline`);
    });

    it('工单流转卡按当前单台下载', async () => {
        const step = { number: 1, name: '装配', actions: [], state: 'done', cycle: 1 };
        await mount('/orders/1?unit_id=9', {
            order: { id: 1, order_no: 'WO-1', status: 'IN_PROGRESS' }, units: [unit], unit,
            steps: [step], current: step, route: { steps: [step] }, graph: { nodes: [step], edges: [] },
        });
        expect(reports()).toHaveLength(1);
        expect(reports()[0].getAttribute('href')).toBe(internalUrl);
    });
});
