// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import PlanningPage from '../pages/planning/PlanningPage.jsx';
import LotSequencesTab from '../pages/settings/LotSequencesTab.jsx';

const ok = (data) => Response.json({ ok: true, data });
const numberLabel = '工单号 / 计划编号';
const auto = (preview) => ok({ configured: true, preview, rule_name: '默认工单规则', scope: 'global', requires_project: false });
const options = {
    lines: [{ id: 1, code: 'A', name: '一线' }, { id: 2, code: 'B', name: '二线' }],
    revisions: [
        { id: 12, label: '产品甲 / A', line_ids: [1], bom_status: 'published' },
        { id: 13, label: '产品乙 / B', line_ids: [1, 2], bom_status: 'published' },
    ],
};
let root;
let container;

beforeEach(() => {
    vi.useFakeTimers();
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
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function Ready({ children }) {
    return useAuth().status === 'authenticated' ? children : null;
}

async function mount(page, handle) {
    vi.stubGlobal('fetch', async (path, request) => {
        const url = new URL(path, location.origin);
        if (url.pathname === '/api/mes/v1/me') return ok({ id: 1, tenant_id: 1, permissions: ['create work orders'], roles: ['Admin'] });
        return handle(url, request);
    });
    await act(async () => root.render(<MotionConfig reducedMotion="never">
        <MemoryRouter><AuthProvider><Ready>{page}</Ready></AuthProvider></MemoryRouter>
    </MotionConfig>));
}

const field = (label) => [...container.querySelectorAll('label')].find((item) => item.textContent.trim() === label)?.control;
const button = (label) => [...container.querySelectorAll('button')].find((item) => item.textContent.trim() === label);
const advance = (ms = 250) => act(() => vi.advanceTimersByTimeAsync(ms));

async function change(label, value) {
    const input = field(label);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value').set.call(input, value);
        input.dispatchEvent(new Event(input instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
    });
}

async function click(label) {
    const target = button(label) ?? field(label);
    expect(target?.disabled, label).toBe(false);
    await act(async () => target.click());
}

async function openForm(preview, submit = () => ok({ orders: [] })) {
    const previews = [];
    const orders = [];
    await mount(<PlanningPage />, (url, request) => {
        if (url.pathname.endsWith('/planning/options')) return ok(options);
        if (url.pathname.endsWith('/planning/readiness-preview')) return ok({ is_ready: true });
        if (url.pathname.endsWith('/planning/order-no-preview')) {
            const params = Object.fromEntries(url.searchParams);
            previews.push({ params, signal: request.signal });
            return preview(params);
        }
        if (url.pathname.endsWith('/planning/orders')) {
            if (request.method !== 'POST') return ok([]);
            orders.push(JSON.parse(request.body));
            return submit(orders.length);
        }
        throw new Error(url.pathname);
    });
    await click('下达生产工单');
    await advance(0);
    return { previews, orders };
}

describe('生产工单号', () => {
    it('打开抽屉预览全局编号，防抖后使用产品和项目编号，丢弃迟到的响应', async () => {
        let resolveOld;
        const { previews } = await openForm(({ revision_id, erp_project_no }) => {
            if (!revision_id) return auto('WO-0001');
            if (revision_id === '12') return new Promise((resolve) => { resolveOld = resolve; });
            return auto(`B-${erp_project_no}-0002`);
        });
        expect(previews[0].params).toEqual({});
        expect(field(numberLabel).value).toBe('WO-0001');
        expect(container.textContent).toContain('按规则自动生成，可手工修改');
        await change('已发布产品版本', '12');
        await advance();
        await change('已发布产品版本', '13');
        await change('ERP 项目号', 'P');
        await change('ERP 项目号', ' P2 ');
        await advance(249);
        expect(previews).toHaveLength(2);
        expect(previews[1].signal.aborted).toBe(true);
        await advance(1);
        expect(previews.at(-1).params).toEqual({ revision_id: '13', erp_project_no: 'P2' });
        expect(field(numberLabel).value).toBe('B-P2-0002');
        await act(async () => resolveOld(auto('STALE')));
        expect(field(numberLabel).value).toBe('B-P2-0002');
    });

    it('跨线拆分预览跟随手改与恢复，网络重试复用 UUID，提交不绑定预览号', async () => {
        const { orders } = await openForm(() => auto('WO-0001'), (attempt) => {
            if (attempt === 1) throw new Error('连接中断');
            return ok({ orders: [{ id: 1, order_no: 'WO-0002-01' }, { id: 2, order_no: 'WO-0002-02' }] });
        });
        await change('已发布产品版本', '13');
        await advance();
        await click('跨线拆分多单');
        await change('A · 一线 计划数量', '2');
        await change('B · 二线 计划数量', '3');
        expect(container.textContent).toContain('WO-0001-01、WO-0001-02');
        await change(numberLabel, 'MY-PLAN');
        expect(container.textContent).toContain('MY-PLAN-01、MY-PLAN-02');
        await click('恢复自动编号');
        expect(field(numberLabel).value).toBe('WO-0001');
        await click('确认下达');
        expect(container.textContent).toContain('操作失败');
        await click('确认下达');
        expect(orders).toHaveLength(2);
        expect(orders[0]).toEqual({
            auto_generate_order_no: true, request_key: expect.stringMatching(/^[a-f\d]{8}-(?:[a-f\d]{4}-){3}[a-f\d]{12}$/i),
            revision_id: 13, splits: [{ line_id: 1, quantity: 2 }, { line_id: 2, quantity: 3 }],
        });
        expect(orders[1]).toEqual(orders[0]);
        expect(container.textContent).toContain('WO-0002-01');

        await click('下达生产工单');
        await change('已发布产品版本', '12');
        await change('计划数量', '1');
        await advance();
        await click('确认下达');
        expect(orders[2].request_key).toBeTruthy();
        expect(orders[2].request_key).not.toBe(orders[0].request_key);
    });

    it('缺少项目号时提示补填，手工编辑后切换版本和项目不会覆写手填值', async () => {
        const message = '该工单编码规则包含项目号变量 [project]，请先填写 ERP 项目号。';
        const { orders } = await openForm(({ erp_project_no }) => erp_project_no ? auto('P1-0001') : ok({
            configured: true, rule_name: '项目规则', preview: null, requires_project: true, project_error: message,
        }));
        expect(container.textContent).toContain(message);
        expect(field('ERP 项目号').required).toBe(true);
        expect(button('确认下达').disabled).toBe(true);
        await change(numberLabel, ' CUSTOM ');
        expect(field('ERP 项目号').required).toBe(false);
        await change('已发布产品版本', '12');
        await change('ERP 项目号', 'P1');
        await change('计划数量', '4');
        await advance();
        expect(container.textContent).toContain('手工指定');
        expect(field(numberLabel).value).toBe(' CUSTOM ');
        await click('确认下达');
        expect(orders).toEqual([{ plan_ref: 'CUSTOM', auto_generate_order_no: false, revision_id: 12, line_id: 1, quantity: 4, erp_project_no: 'P1' }]);
    });

    it('无规则时回退为必填手工编号', async () => {
        const { orders } = await openForm(() => ok({ configured: false, preview: null }));
        await change('已发布产品版本', '12');
        await change('计划数量', '1');
        await advance();
        expect(container.textContent).toContain('未配置工单发号规则，可手工输入或在系统设置中配置');
        expect(field(numberLabel).required).toBe(true);
        expect(button('确认下达').disabled).toBe(true);
        await change(numberLabel, 'FALLBACK');
        expect(button('恢复自动编号')).toBeUndefined();
        await click('确认下达');
        expect(orders[0]).toEqual({ plan_ref: 'FALLBACK', auto_generate_order_no: false, revision_id: 12, line_id: 1, quantity: 1 });
    });

    it('预览接口恢复时保留请求期间手工填写的编号', async () => {
        let failed = true;
        await openForm(() => {
            if (failed) throw new Error('预览超时');
            return auto('RECOVERED-01');
        });
        expect(container.textContent).toContain('暂时无法预览工单号');
        await change(numberLabel, 'KEEP');
        failed = false;
        await click('重试预览');
        await advance(0);
        expect(field(numberLabel).value).toBe('KEEP');
        await click('恢复自动编号');
        expect(field(numberLabel).value).toBe('RECOVERED-01');
    });

    it('设置页可为产品保存工单规则，预览项目号只参与预览', async () => {
        let preview;
        let saved;
        await mount(<LotSequencesTab />, (url, request) => {
            if (url.pathname.endsWith('/options')) return ok({
                products: [{ id: 2, code: 'P2', name: '产品乙' }],
                pattern_tokens: ['product', 'project', 'seq'].map((token) => ({ token, label: token, example: '' })),
            });
            if (url.pathname.endsWith('/preview')) {
                preview = JSON.parse(request.body);
                return ok({ preview: 'P2-PRJ-01-0001' });
            }
            if (request.method === 'POST') saved = JSON.parse(request.body);
            return ok(saved ? [{ id: 1, ...saved, mode: 'pattern' }] : []);
        });
        expect(container.textContent).toContain('生产工单号（WO）');
        await click('新建发号规则');
        await change('发号类型', 'work_order');
        await change('适用产品', '2');
        await change('规则名称', '工单规则');
        await change('编码模板', '--[seq]');
        field('编码模板').setSelectionRange(0, 0);
        await click('[product]');
        field('编码模板').setSelectionRange(10, 10);
        await click('[project]');
        await advance();
        expect(preview).toMatchObject({ purpose: 'work_order', product_type_id: 2, pattern: '[product]-[project]-[seq]', project_code: 'PRJ-01' });
        expect(container.textContent).toContain('P2-PRJ-01-0001');
        await click('保存规则');
        expect(saved).toMatchObject({ purpose: 'work_order', product_type_id: 2, pattern: '[product]-[project]-[seq]' });
        expect(saved).not.toHaveProperty('project_code');
        expect(container.textContent).toContain('工单号 WO');
    });
});
