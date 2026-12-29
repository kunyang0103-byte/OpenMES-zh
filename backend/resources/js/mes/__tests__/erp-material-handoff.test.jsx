// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import { canAccessRoute, pages } from '../lib/navigation.js';
import PlanningPage from '../pages/planning/PlanningPage.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';
import MaterialSignDesk from '../pages/terminal/MaterialSignDesk.jsx';
import TerminalPage from '../pages/terminal/TerminalPage.jsx';

let container;
let root;
let requests;
let restoreDialog;
const json = (data) => Response.json({ ok: true, data });
const ordersPath = '/api/mes/v1/planning/orders';
const previewPath = '/api/mes/v1/planning/readiness-preview?';
const orderNoPreviewPath = '/api/mes/v1/planning/order-no-preview';
const vouchersPath = '/api/mes/v1/warehouse/vouchers';
const scanPath = '/station-terminal/material-sign/scan';
const project = 'PRJ-DEMO-01';
const jobs = ['JOB-DEMO-001', 'JOB-DEMO-002', 'JOB-DEMO-003'];
const jobsLabel = 'ERP 任务号（可填多个）';
const order = {
    id: 11, order_no: 'WO-DEMO-01', planned_qty: 3, launched_qty: 0, completed_qty: 0,
    status: 'ACCEPTED', erp_project_no: project, erp_job_nos: jobs,
};
const transfer = {
    id: 41, lot: 'LOT-DEMO-01', quantity: 4, issued_source: 'erp', issued_by: null, signed_at: null,
    erp_job_no: jobs[0], erp_transaction_id: 'TX-DEMO-01',
};
const line = {
    id: 31, material_code: 'RAW-01', material_name: '密封圈', material_revision: 'A', uom: '件',
    qty_requested: 6, qty_issued: 4, qty_received: 0, execution_transfers: [transfer],
};
const voucher = {
    id: 21, voucher_no: 'ISS-DEMO-01', voucher_type: 'auto_on_release', status: 'issued',
    work_order_id: order.id, work_order: order, erp_sync_status: 'posted', lines: [line],
    erp_voucher_no: 'ERP-DEMO-01', erp_notes: '已出库',
};

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const proto = HTMLDialogElement.prototype;
    const methods = ['showModal', 'close'].map((key) => [key, Object.getOwnPropertyDescriptor(proto, key)]);
    Object.defineProperties(proto, {
        showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
        close: { configurable: true, value() { this.removeAttribute('open'); } },
    });
    restoreDialog = () => methods.forEach(([key, descriptor]) => {
        if (descriptor) Object.defineProperty(proto, key, descriptor);
        else delete proto[key];
    });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    requests = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restoreDialog();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function Ready({ children }) {
    return useAuth().status === 'authenticated' ? children : null;
}

async function mount(element, permissions, handler, path = '/') {
    vi.stubGlobal('fetch', async (url, options) => {
        const { pathname, search } = new URL(url, location.origin);
        if (pathname === '/api/mes/v1/me') return json({ id: 7, tenant_id: 1, permissions, roles: [] });
        const request = { path: pathname + search, method: options.method ?? 'GET', body: options.body && JSON.parse(options.body) };
        if (pathname.startsWith('/station-terminal/')) request.headers = options.headers;
        requests.push(request);
        const response = handler(request);
        if (!response) throw new Error(`未预期的请求 ${request.method} ${request.path}`);
        return response;
    });
    const render = (page) => act(async () => root.render(
        <MotionConfig reducedMotion="never"><MemoryRouter initialEntries={[path]}><AuthProvider><Ready>
            <ToastProvider>{page}</ToastProvider>
        </Ready></AuthProvider></MemoryRouter></MotionConfig>,
    ));
    await render(element);
    return render;
}

function button(name, scope = container) {
    return [...scope.querySelectorAll('button')].find((node) => node.textContent.trim() === name);
}

async function click(name, scope) {
    const target = button(name, scope);
    expect(target?.disabled, name).toBe(false);
    await act(async () => target.click());
}

function field(label, scope = container) {
    return [...scope.querySelectorAll('label')].find((node) => node.textContent.trim() === label)?.control;
}

async function change(label, value, scope) {
    const node = field(label, scope);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
        node.dispatchEvent(new Event(node instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
    });
}

function planning({ path, method }, split = false) {
    if (path.startsWith(previewPath)) {
        return split ? Response.json({ message: '暂时无法估算' }, { status: 422 }) : json({ is_ready: true, steps: [] });
    }
    if (path === '/api/mes/v1/planning/options') return json({
        lines: [{ id: 1, code: 'A', name: '一线' }, { id: 2, code: 'B', name: '二线' }],
        revisions: [{ id: 8, label: '演示版本', bom_status: 'published', line_ids: split ? [1, 2] : [1] }],
    });
    if (path === ordersPath && method === 'POST') return json({ orders: [order] });
    if (path === ordersPath + '?page=1') return json([order]);
    if (path === ordersPath + '/11/erp-binding') return json(order);
}

describe('计划排产与 ERP 关联', () => {
    it('流转卡只读展示项目号和全部任务号', async () => {
        await mount(<Routes><Route path="/orders/:orderId" element={<OrderTravelerPage />} /></Routes>,
            ['view work orders'], ({ path }) => {
                if (path === '/api/mes/v1/orders/11/readiness') return json({ items: [], pending_sign_count: 0 });
                if (path === '/api/mes/v1/orders/11/traveler') return json({
                    order, units: [], steps: [], route: { steps: [] }, graph: { nodes: [], edges: [] }, workstations: [],
                });
            }, '/orders/11');
        expect(container.textContent).toContain('ERP 项目号 PRJ-DEMO-01');
        jobs.forEach((job) => expect(container.textContent).toContain(`ERP 任务号 ${job}`));
        expect(button('ERP 关联')).toBeUndefined();
    });

    it('下达时按首次出现顺序去重，数量不符时仍可提交，编辑时回填任务号并刷新列表', async () => {
        await mount(<PlanningPage />, ['create work orders', 'edit work orders'], planning);
        expect(container.querySelector('tbody').textContent).toContain('等 3 个');
        expect(container.querySelector('tbody').textContent).not.toContain(jobs[2]);
        await click('下达生产工单');
        await change('工单号 / 计划编号', order.order_no);
        await change('已发布产品版本', '8');
        await change('计划数量', '4');
        await change('ERP 项目号', ` ${project} `);
        await change(jobsLabel, `${jobs[0]}，${jobs[1]}\n${jobs[0]}, ${jobs[2]}；`);
        expect(container.textContent).toContain('已识别 3 个 ERP 任务号');
        expect(container.textContent).toContain('与计划 4 台不一致');
        await click('确认下达');
        expect(requests).toContainEqual({ method: 'POST', path: ordersPath, body: {
            plan_ref: order.order_no, revision_id: 8, line_id: 1, quantity: 4, erp_project_no: project, erp_job_nos: jobs,
        } });

        await click('ERP 关联');
        const modal = container.querySelector('dialog[open]:not(.mes-overlay--drawer)');
        expect(field('ERP 项目号', modal).value).toBe(project);
        expect(field(jobsLabel, modal).value).toBe(jobs.join('\n'));
        await change('ERP 项目号', 'PRJ-DEMO-02', modal);
        await change(jobsLabel, `${jobs[0]} ${jobs[0]};${jobs[1]}`, modal);
        const beforeSave = requests.length;
        await click('保存关联', modal);
        // 下达抽屉退出动画期间，延迟的齐套和工单号预检可能与保存请求交错。
        expect(requests.slice(beforeSave).filter(({ path, method }) => method !== 'GET'
            || (!path.startsWith(previewPath) && path.split('?')[0] !== orderNoPreviewPath))).toEqual([
            { method: 'PATCH', path: ordersPath + '/11/erp-binding',
                body: { erp_project_no: 'PRJ-DEMO-02', erp_job_nos: jobs.slice(0, 2) } },
            { method: 'GET', path: ordersPath + '?page=1' },
        ]);
        expect(container.textContent).toContain('工单 ERP 关联已更新');
    });

    it('下达时将从备料清单粘贴的顿号分隔文本拆为两个 ERP 任务号', async () => {
        await mount(<PlanningPage />, ['create work orders'], planning);
        await click('下达生产工单');
        await change('工单号 / 计划编号', order.order_no);
        await change('已发布产品版本', '8');
        await change('计划数量', '2');
        await change(jobsLabel, 'JOB-DEMO-01、JOB-DEMO-02');
        expect(container.textContent).toContain('已识别 2 个 ERP 任务号');
        await click('确认下达');
        expect(requests.find(({ method, path }) => method === 'POST' && path === ordersPath)?.body.erp_job_nos)
            .toEqual(['JOB-DEMO-01', 'JOB-DEMO-02']);
    });

    it('跨线下达只发送各子线有效任务号，空项目号和空任务清单省略', async () => {
        await mount(<PlanningPage />, ['create work orders'], (request) => planning(request, true));
        expect(button('ERP 关联')).toBeUndefined();
        await click('下达生产工单');
        await change('工单号 / 计划编号', order.order_no);
        await change('已发布产品版本', '8');
        await change(jobsLabel, jobs[2]);
        await act(async () => field('跨线拆分多单').click());
        await change('B · 二线 计划数量', '1');
        await change(jobsLabel, jobs.slice(0, 2).join('\n'), container.querySelector('[aria-label="一线"]'));
        expect(container.textContent).toContain('请为已填写 ERP 任务号的产线补充计划数量');
        expect(button('确认下达').disabled).toBe(true);
        await change('A · 一线 计划数量', '2');
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 350)); });
        const preview = requests.filter(({ path }) => path.startsWith(previewPath)).at(-1);
        expect(Object.fromEntries(new URL(preview.path, location.origin).searchParams)).toEqual({ revision_id: '8', quantity: '3' });
        expect(container.textContent).toContain('暂时无法预检物料齐套情况，仍可下达工单');
        await change(jobsLabel, '，； ', container.querySelector('[aria-label="二线"]'));
        await click('确认下达');
        expect(requests.find(({ method }) => method === 'POST').body).toEqual({
            plan_ref: order.order_no, revision_id: 8,
            splits: [{ line_id: 1, quantity: 2, erp_job_nos: jobs.slice(0, 2) }, { line_id: 2, quantity: 1 }],
        });
    });
});

function warehouse({ path }, current = voucher) {
    if (path === vouchersPath + '?page=1') return json({ vouchers: [current], counts: {} });
    if (path === vouchersPath + '/21') return json(current);
}

describe('发料与签收', () => {
    const prepPath = vouchersPath + '/21/prep-list';
    const item = {
        material_id: 5, material_code: line.material_code, material_name: line.material_name, material_revision: 'A',
        supply_mode: 'factory_bind', uom: '件', qty_requested: '6.0000', qty_issued: '4.0000', qty_pending_issue: '2.0000',
        warehouse_available_qty: '8.0000', step_nos: [10, 20],
        suggested_lots: [{ lot_number: transfer.lot, warehouse_code: 'WH-DEMO', bin_code: 'BIN-DEMO', quantity_available: '8.0000' }],
    };
    const prep = {
        voucher, work_order: order, items: [item], split_applied: false,
        summary: { total_items: 1, total_requested: '6.0000', total_issued: '4.0000', total_pending_issue: '2.0000' },
    };

    it.each(['create work orders', 'edit work orders', 'tab:warehouse', 'warehouse.issue', 'receiving.receive', 'execution.material_sign'])(
        '仅有 %s 权限可进入发料单并打开备料清单', async (permission) => {
            expect(canAccessRoute(pages.issues, { hasAny: (permissions) => permissions.includes(permission) }, '?voucher=21')).toBe(true);
            await mount(<MaterialVouchersPage />, [permission], (request) =>
                request.path === prepPath + '?mode=summary' ? json(prep) : warehouse(request), '/warehouse/issues?voucher=21');
            await click('打印 / 导出');
            await click('导出 / 打印备料清单');
            expect(requests.at(-1)).toMatchObject({ method: 'GET', path: prepPath + '?mode=summary' });
            expect(container.querySelectorAll('dialog[open] a[download]')).toHaveLength(3);
        },
    );

    it.each(['execution.operate', 'execution.engineer', 'execution.quality'])(
        '仅有 %s 权限可查看发料单但不显示备料导出', async (permission) => {
            await mount(<MaterialVouchersPage />, [permission], warehouse);
            expect(button('打印 / 导出')).toBeUndefined();
            expect(button('打印发料单（网页）')).toBeDefined();
            expect(button('导出 / 打印备料清单')).toBeUndefined();
        },
    );

    it('仅有发料时间且无发料人和批次时，发料阶段显示 ERP 自动发料', async () => {
        await mount(<MaterialVouchersPage />, ['receiving.receive'], (request) =>
            warehouse(request, { ...voucher, issued_at: '2026-01-01', lines: [] }));
        expect(container.textContent).toContain('发料 ERP 自动发料');
    });

    it.each([['陈师傅', '陈师傅'], [null, '—']])('手工发料人姓名为 %s 时隐藏内部编号', async (name, label) => {
        await mount(<MaterialVouchersPage />, ['receiving.receive'], (request) =>
            warehouse(request, { ...voucher, issued_at: '2026-01-01', issued_by: 8, issued_by_name: name, lines: [] }));
        expect(container.textContent).toContain(`发料 ${label}`);
        expect(container.textContent).not.toContain('发料 #8');
        expect(container.textContent).not.toContain('ERP 自动发料');
    });

    it('展示 ERP 关联及入账凭证，汇总和按任务展开使用对应的预览与下载地址', async () => {
        let paper;
        const print = vi.spyOn(window, 'print').mockImplementation(() => {
            window.dispatchEvent(new Event('beforeprint'));
            paper = container.querySelector('.mes-prep-paper')?.textContent;
            window.dispatchEvent(new Event('afterprint'));
        });
        await mount(<MaterialVouchersPage />, ['receiving.receive'], (request) => {
            if (request.path === prepPath + '?mode=summary') return json(prep);
            if (request.path === prepPath + '?mode=by_job') return json({
                ...prep, split_applied: true, items: jobs.map((job) => ({ ...item, erp_job_no: job, per_job_qty: '2.000' })),
            });
            return warehouse(request);
        });
        expect(container.querySelector('[aria-label="搜索发料单"]').placeholder).toBe('单号、工单、物料或 ERP 项目/任务号');
        for (const text of ['ERP 项目号 PRJ-DEMO-01', 'ERP 任务号 JOB-DEMO-003', 'ERP 已入账', 'ERP 凭证 ERP-DEMO-01', '已出库']) {
            expect(container.textContent).toContain(text);
        }
        await click('打印 / 导出');
        await click('导出 / 打印备料清单');
        const modal = container.querySelector('dialog[open]');
        const checkMode = (mode) => {
            expect(requests.at(-1)).toMatchObject({ method: 'GET', path: prepPath + '?mode=' + mode });
            expect([...modal.querySelectorAll('a[download]')].map((a) => a.getAttribute('href'))).toEqual([
                prepPath + '/export?format=xlsx&mode=' + mode, prepPath + '/export?format=csv&mode=' + mode,
                prepPath + '/export?format=pdf&mode=' + mode,
            ]);
        };
        checkMode('summary');
        expect(modal.querySelectorAll('tbody tr')).toHaveLength(1);
        for (const text of ['物料项数 1', '应备总数 6', '已发数量 4', '待备数量 2',
            jobs.join('、'), 'RAW-01', '主材扫码绑定', '批次', 'LOT-DEMO-01', '库位', 'WH-DEMO', 'BIN-DEMO', '× 8', '10、20']) {
            expect(modal.textContent).toContain(text);
        }
        const lotBlock = modal.querySelector('.mes-prep-lot');
        expect(lotBlock?.querySelector('.mes-prep-lot__val')?.textContent).toBe('LOT-DEMO-01');
        expect(lotBlock?.querySelector('.mes-prep-lot__wh')?.textContent).toBe('WH-DEMO');
        expect(lotBlock?.querySelector('.mes-prep-lot__bin')?.textContent).toBe('BIN-DEMO');
        expect(lotBlock?.querySelector('.mes-prep-lot__qty')?.textContent).toBe('× 8');
        await click('按 ERP 任务号展开', modal);
        checkMode('by_job');
        expect([...modal.querySelectorAll('tbody tr')].map((row) => row.cells[1].textContent)).toEqual(jobs);
        expect(modal.querySelector('tbody tr').cells[7].textContent).toBe('2');
        expect(modal.textContent).toContain('请勿跨任务重复相加');
        await click('打印备料单', modal);
        expect(print).toHaveBeenCalledOnce();
        expect(paper).toContain('每任务应备数');
        expect(paper).toContain('RAW-01');
        expect(container.querySelector('.mes-prep-paper')).toBeNull();
        await click('整单汇总（推荐）', modal);
        checkMode('summary');
    });

    it('备料清单读取失败不提供下载，重试成功后恢复', async () => {
        let failed = false;
        await mount(<MaterialVouchersPage />, ['receiving.receive'], (request) => {
            if (request.path !== prepPath + '?mode=summary') return warehouse(request);
            if (failed) return json(prep);
            failed = true;
            return Response.json({ message: '当前无法读取备料明细' }, { status: 500 });
        });
        await click('打印 / 导出');
        await click('导出 / 打印备料清单');
        const modal = container.querySelector('dialog[open]');
        expect(modal.textContent).toContain('当前无法读取备料明细');
        expect(modal.querySelector('a[download]')).toBeNull();
        await click('重试', modal);
        expect(modal.querySelectorAll('a[download]')).toHaveLength(3);
    });

    it('切换模式后忽略迟到的响应，无法均分时保留汇总与原因', async () => {
        let finishSummary;
        await mount(<MaterialVouchersPage />, ['receiving.receive'], (request) => {
            if (request.path === prepPath + '?mode=summary') return new Promise((resolve) => { finishSummary = resolve; });
            if (request.path === prepPath + '?mode=by_job') return json({ ...prep, split_notice: '用量不可均分，已按整单汇总输出。' });
            return warehouse(request);
        });
        await click('打印 / 导出');
        await click('导出 / 打印备料清单');
        await click('按 ERP 任务号展开');
        await act(async () => finishSummary(json(prep)));
        const modal = container.querySelector('dialog[open]');
        expect(modal.textContent).toContain('用量不可均分，已按整单汇总输出。');
        expect(modal.querySelectorAll('tbody tr')).toHaveLength(1);
        expect(modal.querySelector('tbody').textContent).toContain(jobs.join('、'));
    });

    it('自动发料无发料人时可以扫码核量，手工自发与已签批次继续排除', async () => {
        const transfers = [transfer, { ...transfer, id: 42, issued_by: '7', issued_source: 'manual', lot: 'LOT-DEMO-02' },
            { ...transfer, id: 43, lot: 'LOT-DEMO-03', signed_at: '2026-01-01' }];
        await mount(<MaterialVouchersPage />, ['execution.material_sign'], (request) =>
            warehouse(request, { ...voucher, lines: [{ ...line, execution_transfers: transfers }] }));
        expect(container.textContent).toContain('发料 ERP 自动发料');
        expect(container.textContent).toContain('ERP 自动同步');
        expect(container.textContent).toContain('ERP 流水号 TX-DEMO-01');
        await click('产线扫码核量签收');
        const drawer = container.querySelector('dialog[open]');
        expect(drawer.textContent).not.toContain('LOT-DEMO-02');
        expect(drawer.textContent).not.toContain('LOT-DEMO-03');
        await change('扫描批次条码', transfer.lot, drawer);
        expect(field('实点签收数量', drawer).value).toBe('4');
        expect(button('确认产线签收', drawer).disabled).toBe(false);
    });

    it('已取消的发料单不提供备料导出或签收操作', async () => {
        await mount(<MaterialVouchersPage />, ['execution.material_sign'], (request) =>
            warehouse(request, { ...voucher, status: 'cancelled' }));
        expect(container.textContent).toContain('已取消');
        expect(button('打印 / 导出')).toBeUndefined();
        expect(button('打印发料单（网页）')).toBeDefined();
        expect(button('导出 / 打印备料清单')).toBeUndefined();
        expect(button('产线扫码核量签收')).toBeUndefined();
    });

    it('固定工位快签后可按任务号消歧，实收不足时提交差异原因', async () => {
        const session = { worker: { name: '签收员', can_material_sign: true, session_id: 'demo' } };
        const pending = {
            ...transfer, transfer_id: transfer.id, voucher_no: voucher.voucher_no, order_no: order.order_no,
            lot_number: transfer.lot, can_sign: true, material_code: line.material_code, uom: '件',
        };
        const next = { ...pending, transfer_id: 42, lot_number: 'LOT-DEMO-02', erp_job_no: jobs[1] };
        const queue = (items) => ({ vouchers: items.length ? [{ id: 21, voucher_no: voucher.voucher_no, items }] : [] });
        await mount(<MaterialSignDesk session={session} />, [], ({ path, body }) => {
            if (path === '/station-terminal/material-sign/queue') return Response.json(queue([pending, next]));
            if (path !== scanPath) return;
            if (body.mode === 'quick') return Response.json({ status: 'signed', message: '快签完成', queue: queue([next]) });
            if (!body.transfer_id) return Response.json({ status: 'choose_transfer', candidates: [next, { ...next, transfer_id: 43, erp_job_no: jobs[2] }] });
            if (!body.quantity) return Response.json({ status: 'verify_required', transfer: next });
            return Response.json({ status: 'signed', message: '差异签收完成', discrepancy: true, queue: queue([]) });
        });
        const first = container.querySelector('.st-materials li');
        expect(button('切换他人刷卡签收')).toBeUndefined();
        expect(first.textContent).toContain('ERP 自动同步');
        expect(first.textContent).toContain('发料人 ERP 自动发料');
        expect(first.textContent).toContain('ERP 任务 JOB-DEMO-001');
        const scanner = '扫描物料批次条码或发料单号（ISS-…）';
        await change(scanner, pending.lot_number);
        await click('确认');
        expect(requests.at(-1)).toMatchObject({ path: scanPath, method: 'POST', body: { mode: 'quick', code: pending.lot_number } });
        expect(container.textContent).toContain('快签完成');
        await click('实收有差异 / 核量签收');
        await change(scanner, next.lot_number);
        await click('确认');
        const candidate = [...container.querySelectorAll('.st-sign-panel button')].find((node) => node.textContent.includes(jobs[1]));
        expect(candidate.textContent).toContain('ERP 自动同步');
        await act(async () => candidate.click());
        expect(container.querySelector('.st-sign-panel').textContent).toContain('ERP 任务 JOB-DEMO-002');
        await change('实点签收数量', '3');
        await change('差异原因', '实物少一件');
        await click('确认核量签收');
        expect(requests.at(-1)).toMatchObject({ path: scanPath, method: 'POST', body: {
            mode: 'verify', code: next.lot_number, transfer_id: 42, quantity: '3', discrepancy_reason: '实物少一件',
        } });
        expect(container.textContent).toContain('差异签收完成');
        expect(container.querySelector('.st-materials')).toBeNull();
    });
});

describe('兼岗操作员的临时物料签收', () => {
    const session = {
        station: { id: 1, code: 'ST-DEMO', name: '演示工位' }, revision: 1, personal_login: false,
        worker: { name: '操作员甲', session_id: 'session-demo-a', can_operate: true, can_material_sign: true },
    };
    const authorizePath = '/station-terminal/material-sign/authorize';
    const queuePath = '/station-terminal/material-sign/queue';
    const badge = '扫描物料签收员工牌';
    const scanner = '扫描物料批次条码或发料单号（ISS-…）';
    const fallback = '改用当前在岗操作员（操作员甲）直接签收';
    const delegated = {
        signer: { name: '签收员乙' }, token: 'demo-delegation', expires_at: '2099-01-01T00:00:00Z',
        vouchers: [{ id: 21, voucher_no: voucher.voucher_no, order_no: order.order_no, pending_count: 1, items: [{
            transfer_id: transfer.id, lot_number: transfer.lot, quantity: 4, can_sign: true, material_code: line.material_code,
        }] }],
    };

    async function authorize() {
        await change(badge, 'BADGE-DEMO');
        await click('核验工牌并进入签收');
    }

    it('工位占用提示优先打开刷卡弹窗，关闭后从顶部打开仍默认本人签收', async () => {
        await mount(<TerminalPage />, [], ({ path }) => {
            if (path === '/station-terminal/session') return Response.json(session);
            if (path === '/station-terminal/work') return Response.json({ job: null });
            if (path === '/station-terminal/badge') return Response.json({
                code: 'STATION_OCCUPIED_USE_MATERIAL_SIGN', message: '当前工位有装配员在岗。',
            }, { status: 409 });
            if (path === queuePath) return Response.json({ vouchers: [] });
        });
        await change('请扫描设备 SN 码', 'BADGE-DEMO');
        await click('确认');
        await click('打开「物料签收」临时刷卡弹窗');
        expect(field(badge).value).toBe('');
        expect(requests.some(({ path }) => path.startsWith('/station-terminal/material-sign/'))).toBe(false);
        await click('取消', container.querySelector('dialog[open]'));
        await click('物料签收');
        expect(container.textContent).toContain('签收人 · 操作员甲');
        expect(button('切换他人刷卡签收')).toBeDefined();
        expect(requests.filter(({ path }) => path === '/station-terminal/badge')).toHaveLength(1);
    });

    it('优先刷卡时可由专员核验并签收，切回本人保留工位会话并清除授权、筛选及核量草稿', async () => {
        await mount(<MaterialSignDesk variant="modal" session={session} preferDelegation />, [], ({ path }) => {
            if (path === authorizePath) return Response.json(delegated);
            if (path === queuePath) return Response.json({ vouchers: [] });
            if (path === scanPath) return Response.json({ status: 'signed', message: '签收成功' });
        });
        expect(requests).toHaveLength(0);
        expect(button(fallback)).toBeDefined();
        await authorize();
        expect(container.textContent).toContain('签收人 · 签收员乙');
        expect(requests[0].body).toEqual({ badge_code: 'BADGE-DEMO' });
        await change(scanner, transfer.lot);
        await click('确认');
        expect(container.textContent).toContain('签收成功');
        await act(async () => container.querySelector('.st-sign-voucher-btn').click());
        await click('实收有差异 / 核量签收');
        await click('核量');
        await change('实点签收数量', '3');
        await change('差异原因', '演示差异');
        await change(scanner, 'LOT-DEMO-DRAFT');
        await click('切回本人（操作员甲）');
        expect(container.textContent).toContain('签收人 · 操作员甲');
        expect(container.textContent).not.toContain('签收员乙');
        expect(container.textContent).not.toContain(voucher.voucher_no);
        expect(field('差异原因')).toBeUndefined();
        expect(field(scanner).value).toBe('');
        await change(scanner, 'LOT-DEMO-02');
        await click('确认');
        expect(requests.at(-1).body).toMatchObject({ mode: 'quick', code: 'LOT-DEMO-02' });
        expect(requests.at(-1).body).not.toHaveProperty('voucher_id');
        expect(requests.map(({ path, headers }) => [path, headers.get('X-Station-Session'), headers.get('X-Material-Sign-Token')])).toEqual([
            [authorizePath, session.worker.session_id, null],
            [scanPath, session.worker.session_id, delegated.token],
            [queuePath, session.worker.session_id, null],
            [scanPath, session.worker.session_id, null],
        ]);
    });

    it('普通入口可切换他人刷卡，忽略本人队列的迟到响应和已放弃的刷卡结果', async () => {
        let finishQueue;
        let finishBadge;
        await mount(<MaterialSignDesk variant="modal" session={session} preferDelegation={false} />, [], ({ path }) => {
            if (path === queuePath && !finishQueue) return new Promise((resolve) => { finishQueue = resolve; });
            if (path === queuePath) return Response.json({ vouchers: [] });
            if (path === authorizePath && !finishBadge) return new Promise((resolve) => { finishBadge = resolve; });
            if (path === authorizePath) return Response.json(delegated);
        });
        expect(container.textContent).toContain('签收人 · 操作员甲');
        await click('切换他人刷卡签收');
        await authorize();
        expect(field(badge).value).toBe('');
        await click(fallback);
        await act(async () => finishBadge(Response.json(delegated)));
        expect(container.textContent).toContain('签收人 · 操作员甲');
        await click('切换他人刷卡签收');
        expect(field(badge).value).toBe('');
        await authorize();
        await act(async () => finishQueue(Response.json({ vouchers: [{ id: 99, voucher_no: 'ISS-DEMO-OLD' }] })));
        expect(container.textContent).toContain('签收人 · 签收员乙');
        expect(container.textContent).toContain(voucher.voucher_no);
        expect(container.textContent).not.toContain('ISS-DEMO-OLD');
    });

    it('无直接签收权限时不能切回本人，工牌核验失败后清空凭据', async () => {
        const operator = { ...session, worker: { ...session.worker, can_material_sign: false } };
        await mount(<MaterialSignDesk variant="modal" session={operator} />, [], ({ path }) => {
            if (path !== authorizePath) return;
            if (requests.length === 1) return Response.json({ message: '工牌无效' }, { status: 403 });
            return Response.json(delegated);
        });
        expect(button(fallback)).toBeUndefined();
        await authorize();
        expect(container.textContent).toContain('工牌无效');
        expect(field(badge).value).toBe('');
        await authorize();
        expect(container.textContent).toContain('签收人 · 签收员乙');
        expect(button('切回本人（操作员甲）')).toBeUndefined();
        expect(container.textContent).not.toContain('工牌无效');
    });

    it('临时授权到期后需重新刷卡，不沿用兼岗人员的直接签收权限', async () => {
        await mount(<MaterialSignDesk variant="modal" session={session} preferDelegation />, [], ({ path }) => {
            if (path === authorizePath) return Response.json({ ...delegated, expires_at: '2000-01-01T00:00:00Z' });
        });
        await authorize();
        expect(container.textContent).toContain('临时签收授权已过期');
        expect(field(badge).value).toBe('');
        expect(field(scanner)).toBeUndefined();
        expect(requests).toHaveLength(1);
    });

    it('签收请求在途或结果待确认时不能切换签收人，重试沿用原签收人和操作编号', async () => {
        let finish;
        await mount(<MaterialSignDesk variant="modal" session={session} preferDelegation />, [], ({ path }) => {
            if (path === authorizePath) return Response.json(delegated);
            if (path === scanPath && !finish) return new Promise((resolve) => { finish = resolve; });
            if (path === scanPath) return Response.json({ status: 'signed', message: '签收成功' });
        });
        await authorize();
        await change(scanner, transfer.lot);
        await click('确认');
        const switchBack = '切回本人（操作员甲）';
        expect(button(switchBack).disabled).toBe(true);
        await act(async () => finish(Response.json({ message: '暂未收到结果' }, { status: 503 })));
        expect(button(switchBack).disabled).toBe(true);
        await click('重试原请求');
        expect(requests[1].body.operation).toBeTruthy();
        expect(requests[2].body).toEqual(requests[1].body);
        expect(requests[2].headers.get('X-Material-Sign-Token')).toBe(delegated.token);
        expect(button(switchBack).disabled).toBe(false);
    });

    it('工位会话变化后丢弃未完成的刷卡，入口偏好变化时用新会话读取本人队列', async () => {
        let finish;
        const render = await mount(<MaterialSignDesk variant="modal" session={session} preferDelegation />, [], ({ path }) => {
            if (path === authorizePath) return new Promise((resolve) => { finish = resolve; });
            if (path === queuePath) return Response.json({ vouchers: [] });
        });
        await authorize();
        const next = { ...session, worker: { ...session.worker, name: '操作员丙', session_id: 'session-demo-c' } };
        await render(<MaterialSignDesk variant="modal" session={next} preferDelegation />);
        await act(async () => finish(Response.json(delegated)));
        expect(field(badge).value).toBe('');
        expect(container.textContent).not.toContain('签收员乙');
        await render(<MaterialSignDesk variant="modal" session={next} preferDelegation={false} />);
        expect(container.textContent).toContain('签收人 · 操作员丙');
        expect(requests.at(-1).path).toBe(queuePath);
        expect(requests.at(-1).headers.get('X-Station-Session')).toBe(next.worker.session_id);
        expect(requests.at(-1).headers.has('X-Material-Sign-Token')).toBe(false);
    });

    it.each([queuePath, scanPath])('%s 返回授权失效时重新要求刷卡，不自动以本人身份签收', async (endpoint) => {
        await mount(<MaterialSignDesk variant="modal" session={session} preferDelegation />, [], ({ path }) => {
            if (path === authorizePath) return Response.json(delegated);
            if (path === endpoint) return Response.json({
                code: 'MATERIAL_SIGN_AUTH_REQUIRED', message: '授权已失效，请重新刷卡。',
            }, { status: 401 });
        });
        await authorize();
        if (endpoint === queuePath) await click('刷新队列');
        else {
            await change(scanner, transfer.lot);
            await click('确认');
        }
        expect(requests).toHaveLength(2);
        expect(requests.at(-1).headers.get('X-Material-Sign-Token')).toBe(delegated.token);
        expect(container.textContent).toContain('授权已失效，请重新刷卡。');
        expect(field(badge).value).toBe('');
        expect(button(fallback)).toBeDefined();
        expect(field(scanner)).toBeUndefined();
    });
});
