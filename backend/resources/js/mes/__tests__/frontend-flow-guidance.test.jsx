// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import PlanningPage from '../pages/planning/PlanningPage.jsx';
import FqcQueueTab from '../pages/quality/FqcQueueTab.jsx';
import { TerminalPage } from '../pages/terminal/TerminalPage.jsx';

const API = '/api/mes/v1';
const QUALITY = `${API}/quality`;
const json = (data, status = 200) => Response.json({ ok: true, data }, { status });

let container;
let root;
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    localStorage.clear();
    sessionStorage.clear();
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
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function find(read) {
    for (let attempt = 0; attempt < 60; attempt++) {
        const value = read();
        if (value) return value;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`未找到预期界面元素。当前内容：${container.textContent}`);
}

const button = (label, scope = container) => [...scope.querySelectorAll('button')]
    .find((node) => node.textContent.trim() === label);

const link = (label, scope = container) => [...scope.querySelectorAll('a')]
    .find((node) => node.textContent.trim() === label);

async function click(label, scope = container) {
    const target = await find(() => button(label, scope));
    expect(target.disabled).toBe(false);
    await act(async () => target.click());
}

async function fill(label, value, scope = container) {
    const labelNode = await find(() => [...scope.querySelectorAll('label')].find((node) => node.textContent.trim() === label));
    const input = labelNode.control ?? (labelNode.htmlFor ? document.getElementById(labelNode.htmlFor) : labelNode.querySelector('input'));
    const proto = Object.getPrototypeOf(input);
    await act(async () => {
        Object.getOwnPropertyDescriptor(proto, 'value').set.call(input, value);
        input.dispatchEvent(new Event(input instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
    });
    return input;
}

function SessionReady({ enabled, children }) {
    const { status } = useAuth();
    return !enabled || status === 'authenticated' ? children : null;
}

async function renderApp(element, { path = '/', permissions = ['create work orders', 'execution.operate', 'execution.fqc'], authEnabled = true } = {}, handler) {
    vi.stubGlobal('fetch', vi.fn(async (request, options = {}) => {
        const url = new URL(request, location.origin);
        if (authEnabled && url.pathname === `${API}/me`) {
            return json({ id: 7, name: '流程测试员', tenant_id: 1, roles: ['operator'], permissions });
        }
        const response = await handler(url, options);
        if (!response) throw new Error(`未预期的请求：${options.method ?? 'GET'} ${url.pathname}${url.search}`);
        return response;
    }));
    await act(async () => {
        root.render(
            <MotionConfig reducedMotion="always">
                <MemoryRouter initialEntries={[path]}>
                    <AuthProvider enabled={authEnabled}>
                        <ToastProvider><SessionReady enabled={authEnabled}>{element}</SessionReady></ToastProvider>
                    </AuthProvider>
                </MemoryRouter>
            </MotionConfig>,
        );
    });
}

describe('#12a 生产计划页投产显性入口', () => {
    it('待投产工单通过「投产 / 发号」打开批量发号弹窗，在制工单保留「SN 标签」，两者均可查看流转卡', async () => {
        const launchedRequests = [];
        const acceptedOrder = {
            id: 31, order_no: 'WO-ACCEPT-31', status: 'ACCEPTED',
            planned_qty: 4, launched_qty: 0, completed_qty: 0, unlaunched_qty: 4, launch_capacity: 4,
            can_batch_launch: true, can_print_labels: true,
            product: { code: 'CDU', name: '冷却机组' }, revision: { revision_code: 'A' }, line: { id: 1, code: 'L1', name: '总装一线' },
        };
        const inProgressOrder = {
            ...acceptedOrder, id: 32, order_no: 'WO-WIP-32', status: 'IN_PROGRESS',
            launched_qty: 2, unlaunched_qty: 2, launch_capacity: 2,
        };
        const readOnlyAcceptedOrder = {
            ...acceptedOrder, id: 33, order_no: 'WO-RO-33', status: 'ACCEPTED',
            can_batch_launch: false, can_print_labels: false,
        };

        await renderApp(<PlanningPage />, { path: '/planning' }, (url, options) => {
            if (url.pathname === `${API}/planning/readiness-preview`) return json({ is_ready: true, steps: [] });
            if (url.pathname === `${API}/planning/options`) return json({ lines: [], revisions: [] });
            if (url.pathname === `${API}/planning/orders`) return json([acceptedOrder, inProgressOrder, readOnlyAcceptedOrder]);
            if (url.pathname === `${API}/orders/31/units/batch-launch` && options.method === 'POST') {
                launchedRequests.push(JSON.parse(options.body));
                return json({
                    count: 4,
                    units: [{ id: 201, sn: 'SN-201' }],
                    unit_ids: [201],
                    launch_capacity: 0,
                    label_pdf_url: `${API}/orders/31/labels/pdf?unit_ids=201`,
                    label_zpl_url: `${API}/orders/31/labels/zpl?unit_ids=201`,
                }, 201);
            }
        });

        const rows = await find(() => {
            const list = [...container.querySelectorAll('table[aria-label="生产工单"] tbody tr')];
            return list.length === 3 ? list : null;
        });

        const [acceptedRow, wipRow, roRow] = rows;
        expect(button('投产 / 发号', acceptedRow)).toBeTruthy();
        expect(button('SN 标签', acceptedRow)).toBeUndefined();
        expect(link('查看流转卡', acceptedRow)?.getAttribute('href')).toBe('/orders/31');

        expect(button('投产 / 发号', wipRow)).toBeUndefined();
        expect(button('SN 标签', wipRow)).toBeTruthy();
        expect(link('查看流转卡', wipRow)?.getAttribute('href')).toBe('/orders/32');

        expect(button('投产 / 发号', roRow)).toBeUndefined();
        expect(button('SN 标签', roRow)).toBeUndefined();

        await click('投产 / 发号', acceptedRow);
        const dialog = await find(() => container.querySelector('dialog[open]'));
        expect(dialog.querySelector('h2')?.textContent).toBe('WO-ACCEPT-31 · 预生成与打印 SN 标签');
        expect(dialog.textContent).toContain('批量生成 SN 即启动投产');
        expect(dialog.querySelector('input[name="quantity"]')?.value).toBe('4');

        await click('批量生成 SN', dialog);
        expect(await find(() => dialog.textContent.includes('SN-201'))).toBe(true);
        expect(launchedRequests).toHaveLength(1);
        expect(launchedRequests[0]).toMatchObject({ quantity: 4 });
    });
});

describe('#12b FQC 放行后去向直达引导', () => {
    it('FQC 放行回执卡片展示清晰后续流向并直达工单流转卡「包装与入库」页签', async () => {
        let released = false;
        await renderApp(<FqcQueueTab />, { path: '/quality?tab=fqc', authEnabled: false }, (url, options) => {
            if (url.pathname === `${QUALITY}/fqc-queue`) {
                return json(released ? [] : [{ card_id: 5, unit_id: 88, sn: 'SN-FQC-88', work_order_id: 19 }]);
            }
            if (url.pathname === `${API}/orders/19/traveler`) {
                return json({
                    order: { id: 19, order_no: 'WO-19', product_type: { code: 'CDU', name: '冷却机组' } },
                    route: { revision: 'A', fqc: ['外观铭牌确认'], steps: [{ number: 1, name: '装配' }] },
                    steps: [{ number: 1, state: 'completed' }],
                });
            }
            if (url.pathname === `${QUALITY}/fqc/signature` && options.method === 'POST') {
                return json({ challenge: 'ch-fqc', expires_at: new Date(Date.now() + 120_000).toISOString(), methods: ['pin'] });
            }
            if (url.pathname === `${QUALITY}/fqc` && options.method === 'POST') {
                released = true;
                return json({
                    receipt: { verified: true, id: 'RCPT-88', verified_at: '2026-12-16T08:00:00Z' },
                    signature: { method: 'pin' },
                });
            }
        });

        const signBtn = await find(() => {
            const node = button('签署 FQC 放行');
            return node && !node.disabled ? node : null;
        });
        await act(async () => signBtn.click());
        const drawer = await find(() => container.querySelector('dialog[open]'));
        await act(async () => drawer.querySelector('input[type="checkbox"]').click());
        await click('确认清单并进入签署', drawer);

        const pinInput = await fill('个人PIN', '1234');
        await act(async () => pinInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));

        await find(() => container.textContent.includes('FQC 放行签名回执'));
        expect(container.textContent).toContain('FQC 已放行，下一步请前往工单流转卡「包装与入库」完成装箱入库，再至「发运管理」扫码装车。');
        expect(link('前往流转卡「包装与入库」')?.getAttribute('href')).toBe('/orders/19?unit_id=88&tab=packing');
        expect(link('前往发运管理')?.getAttribute('href')).toBe('/shipping');
    });

    it('FQC 放行回执无工单 ID 时不渲染损坏链接，提供发运管理入口', async () => {
        let released = false;
        await renderApp(<FqcQueueTab />, { path: '/quality?tab=fqc', authEnabled: false }, (url, options) => {
            if (url.pathname === `${QUALITY}/fqc-queue`) {
                return json(released ? [] : [{ card_id: 6, unit_id: 89, sn: 'SN-FQC-89', work_order_id: null }]);
            }
            if (url.pathname === `${API}/orders/null/traveler`) {
                return json({
                    order: { order_no: 'WO-NA' },
                    route: { revision: 'A', fqc: [], steps: [] },
                    steps: [],
                });
            }
            if (url.pathname === `${QUALITY}/fqc/signature` && options.method === 'POST') {
                return json({ challenge: 'ch-fqc-2', expires_at: new Date(Date.now() + 120_000).toISOString(), methods: ['pin'] });
            }
            if (url.pathname === `${QUALITY}/fqc` && options.method === 'POST') {
                released = true;
                return json({
                    receipt: { verified: true, id: 'RCPT-89', verified_at: '2026-12-16T08:05:00Z' },
                    signature: { method: 'pin' },
                });
            }
        });

        const signBtn = await find(() => {
            const node = button('签署 FQC 放行');
            return node && !node.disabled ? node : null;
        });
        await act(async () => signBtn.click());
        const drawer = await find(() => container.querySelector('dialog[open]'));
        await click('确认清单并进入签署', drawer);
        const pinInput = await fill('个人PIN', '1234');
        await act(async () => pinInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));

        await find(() => container.textContent.includes('FQC 放行签名回执'));
        expect(link('前往流转卡「包装与入库」')).toBeUndefined();
        expect(link('前往发运管理')?.getAttribute('href')).toBe('/shipping');
    });

    it('流转卡 FQC 已放行且未包装入库时提供一键切换至「包装与入库」页签；已入库时转为提示前往发运', async () => {
        let putaway = null;
        const unit = { id: 101, sn: 'SN-101', status: 'in_production', fqc_at: '2026-12-16T08:00:00Z' };
        const step = { number: 1, name: '装配' };

        await renderApp(
            <Routes><Route path="/orders/:orderId" element={<OrderTravelerPage />} /></Routes>,
            { path: '/orders/19?unit_id=101&tab=quality' },
            (url) => {
                if (url.pathname === `${API}/orders/19/readiness`) return json({ items: [], pending_sign_count: 0 });
                if (url.pathname === `${API}/orders/units/101/shortages`) return json([]);
                if (url.pathname === `${API}/trace/search`) return json({ history: [] });
                if (url.pathname === `${API}/orders/19/traveler`) {
                    return json({
                        order: { id: 19, order_no: 'WO-19', status: 'IN_PROGRESS', execution_release_id: 50 },
                        units: [unit],
                        unit,
                        current: step,
                        route: { steps: [step], fqc: ['外观确认'] },
                        graph: { nodes: [step], edges: [] },
                        steps: [{ ...step, release: 50, cycle: 1, state: 'completed', station_choices: [1], actions: [] }],
                        workstations: [{ id: 1, code: 'WS-1', name: '包装工位' }],
                        fqc: { passed: true, at: '2026-12-16T08:00:00Z', by_name: '张终检', checks: ['外观确认'] },
                        packing: { state: 'unassigned' },
                        putaway,
                    });
                }
            },
        );

        await find(() => container.textContent.includes('已签字放行'));
        expect(container.textContent).toContain('下一步请前往「包装与入库」完成装箱入库');
        await click('前往包装与入库');
        await find(() => container.querySelector('#traveler-panel-packing'));
        expect(container.textContent).toContain('包装状态');
        expect(container.textContent).toContain('成品入库');

        // 模拟已完成成品入库后重新挂载质量页签
        putaway = { bin_code: 'FG-01', document_no: 'IN-2026-001', posted_at: '2026-12-16T08:30:00Z' };
        await act(async () => root.unmount());
        root = createRoot(container);
        await renderApp(
            <Routes><Route path="/orders/:orderId" element={<OrderTravelerPage />} /></Routes>,
            { path: '/orders/19?unit_id=101&tab=quality' },
            (url) => {
                if (url.pathname === `${API}/orders/19/readiness`) return json({ items: [], pending_sign_count: 0 });
                if (url.pathname === `${API}/orders/units/101/shortages`) return json([]);
                if (url.pathname === `${API}/trace/search`) return json({ history: [] });
                if (url.pathname === `${API}/orders/19/traveler`) {
                    return json({
                        order: { id: 19, order_no: 'WO-19', status: 'IN_PROGRESS', execution_release_id: 50 },
                        units: [unit],
                        unit,
                        current: step,
                        route: { steps: [step], fqc: ['外观确认'] },
                        graph: { nodes: [step], edges: [] },
                        steps: [{ ...step, release: 50, cycle: 1, state: 'completed', station_choices: [1], actions: [] }],
                        workstations: [{ id: 1, code: 'WS-1', name: '包装工位' }],
                        fqc: { passed: true, at: '2026-12-16T08:00:00Z', by_name: '张终检', checks: ['外观确认'] },
                        packing: { state: 'sealed' },
                        putaway,
                    });
                }
            },
        );

        await find(() => container.textContent.includes('已签字放行'));
        expect(button('前往包装与入库')).toBeUndefined();
        expect(link('前往发运管理')?.getAttribute('href')).toBe('/shipping');
    });
});

describe('#11 固定工位终端「物料签收 vs 物料绑定」职责区分引导', () => {
    it('同时提供顶部签收按钮提示、签收弹窗头部说明与工位物料绑定副标题', async () => {
        const session = {
            station: { id: 3, code: 'S03', name: '总装工位', line_id: 1, line_name: '组装一线' },
            worker: { id: 12, user_id: 4, name: '王师傅', session_id: 'op-sess', expires_at: '2099-01-01T00:00:00Z', can_operate: true, can_material_sign: false },
            pending_material_sign_count: 2,
            revision: 7,
            personal_login: false,
        };
        const job = {
            unit: 7, order_id: 20, order_no: 'WO-20', serial: 'SN-1234', step: 2, step_name: '核心件装配',
            cycle: 1, release: 41, mode: 'work', mine: true, presented: true,
            next: { kind: 'material' },
            materials: [{ id: 11, code: 'PUMP', name: '循环泵', revision: 'A', tracking_type: 'serial', installed: 0, required: 1 }],
        };

        await renderApp(<TerminalPage />, { path: '/terminal', authEnabled: false }, (url) => {
            if (url.pathname === '/station-terminal/session') return Response.json(session);
            if (url.pathname === '/station-terminal/work') return Response.json({ job });
            if (url.pathname === '/station-terminal/inline/defect-codes') return json([]);
            if (url.pathname === '/station-terminal/inline/bad-parts/options') return json({ installed_components: [], signed_lots: [] });
        });

        const checklist = await find(() => container.querySelector('section[aria-label="物料绑定"]'));
        expect(checklist.textContent).toContain('当前整机逐台装机扫码追溯（与右上角整单「物料签收」区分）');

        const signBtn = await find(() => [...container.querySelectorAll('button')].find((el) => el.textContent.includes('物料签收')));
        expect(signBtn.getAttribute('title')).toBe('仓库→产线整单收料（区别于本站单台装机绑码）');

        await act(async () => signBtn.click());
        const modal = await find(() => container.querySelector('dialog[open]'));
        expect(modal.textContent).toContain('物料签收仅确认「仓库 → 产线」整单收料入线边；装机时仍需在工位「物料绑定」中逐台扫码绑定到具体整机 SN。');
    });
});
