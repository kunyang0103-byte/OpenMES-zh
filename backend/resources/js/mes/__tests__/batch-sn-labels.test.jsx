// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import PlanningPage from '../pages/planning/PlanningPage.jsx';

const api = '/api/mes/v1';
const orderPath = `${api}/orders/18`;
const launchPath = `${orderPath}/units/batch-launch`;
const order = { id: 18, order_no: '装配工单-18', planned_qty: 5, status: 'ACCEPTED', execution_release_id: 92 };
const station = { id: 8, name: '贴标工位甲', code: 'WS-A' };
const secondStation = { id: 9, name: '贴标工位乙', code: 'WS-B' };
const step = { id: 'label', number: 2, name: '贴标开站', station: 8, stations: [8, 9], actions: [{ kind: 'unit_label_confirm' }] };
const preparation = {
    id: 'fixture', name: '核对工装', text: '核对工装是否齐套。', current: true, performed_at: null,
    step: { id: 'prep', number: 1, station: 8, stations: [8, 9] },
};
const existing = [
    { id: 101, sn: '设备-101', status: 'in_production', label_confirmed: false },
    { id: 102, sn: '设备-102', status: 'blocked', label_confirmed: true },
    { id: 103, sn: '设备-103', status: 'completed', label_confirmed: true },
];
const created = [
    { id: 104, sn: '设备-104', status: 'in_production', label_confirmed: false },
    { id: 105, sn: '设备-105', status: 'in_production', label_confirmed: false },
];

const json = (data, status = 200) => Response.json({ ok: true, data }, { status });
const batchResult = {
    count: 2, units: created, unit_ids: [104, 105], launch_capacity: 0,
    label_pdf_url: `${orderPath}/labels/pdf?unit_ids=104,105`,
    label_zpl_url: `${orderPath}/labels/zpl?unit_ids=104,105`,
};

let container;
let root;
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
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
    vi.unstubAllGlobals();
});

async function mount(path, handle) {
    vi.stubGlobal('fetch', vi.fn(async (request, options = {}) => {
        const url = new URL(request, location.origin);
        if (url.pathname === `${api}/me`) {
            return json({ user: { id: 7 }, tenant_id: 1, roles: ['operator'], permissions: ['execution.operate', 'create work orders'] });
        }
        if (!options.method || options.method === 'GET') {
            if (url.pathname === `${orderPath}/readiness`) return json({ items: [], pending_sign_count: 0 });
            if (/^\/api\/mes\/v1\/orders\/units\/\d+\/shortages$/.test(url.pathname)) return json([]);
        }
        return handle(url, options);
    }));
    await act(async () => {
        root.render(<MotionConfig reducedMotion="never"><MemoryRouter initialEntries={[path]}><AuthProvider><ToastProvider>
            <Routes>
                <Route path="/orders/:orderId" element={<OrderTravelerPage />} />
                <Route path="/planning" element={<PlanningPage />} />
            </Routes>
        </ToastProvider></AuthProvider></MemoryRouter></MotionConfig>);
    });
}

async function find(read) {
    for (let attempt = 0; attempt < 70; attempt++) {
        const value = read();
        if (value) return value;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`未找到预期界面元素。当前内容：${container.textContent}`);
}

const button = (label, scope = container) => [...scope.querySelectorAll('button')].find((item) => item.textContent.trim() === label);
const link = (label, scope) => [...scope.querySelectorAll('a')].find((item) => item.textContent.trim() === label);
const modal = (title) => [...container.querySelectorAll('dialog[open]')].find((item) => item.querySelector('h2')?.textContent === title);

async function click(label, scope) {
    const target = await find(() => button(label, scope));
    expect(target.disabled).toBe(false);
    await act(async () => target.click());
}

function traveler(url, { units = existing, preparations = [], capacity = 2 } = {}) {
    const unit = units.find((row) => String(row.id) === url.searchParams.get('unit_id')) ?? null;
    return json({
        order, units, unit, current: unit ? step : null,
        route: { steps: [step] }, graph: { nodes: [step], edges: [] },
        steps: unit ? [{ ...step, release: 92, cycle: 1, state: 'ready', station_choices: [8, 9], actions: [] }] : [],
        workstations: [station, secondStation], preparations, launch_capacity: capacity, requires_label: true,
        can_batch_launch: true, can_print_labels: true, has_label_template: true,
    });
}

describe('批量发号与标签打印', () => {
    it('千台工单只挂载一页设备和标签，翻页搜索保留勾选', async () => {
        const units = Array.from({ length: 1051 }, (_, index) => ({
            id: index + 1, sn: '设备-' + (index + 1), status: 'in_production', label_confirmed: false,
        }));
        await mount('/orders/18', (url) => traveler(url, { units }));
        const search = await find(() => container.querySelector('[aria-label="搜索工单设备"]'));
        expect(search.closest('.grid').querySelectorAll('select option')).toHaveLength(50);
        await click('批量打印标签');
        const print = await find(() => container.querySelector('ul[aria-label="设备标签"]')?.closest('dialog'));
        const boxes = () => print.querySelectorAll('input[type="checkbox"]');
        expect(boxes()).toHaveLength(50);
        await act(async () => boxes()[0].click());
        await click('下一页', print);
        expect(print.textContent).toContain('设备-51');
        await act(async () => boxes()[0].click());
        const query = print.querySelector('[aria-label="搜索标签设备"]');
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(query, '1051');
            query.dispatchEvent(new Event('input', { bubbles: true }));
        });
        expect(boxes()).toHaveLength(1);
        expect(print.textContent).toContain('已选 2 台');
        await act(async () => boxes()[0].click());
        expect(link('批量打印标签 (PDF)', print).href).toContain('unit_ids=1,51,1051');
        await click('全选在制', print);
        expect(print.textContent).toContain('已选 1051 台');
    });

    it('从流转卡提交指定编号，查看生成结果并筛选批量打印', async () => {
        let units = existing;
        const writes = [];
        await mount('/orders/18', (url, options) => {
            if (url.pathname === `${orderPath}/traveler`) return traveler(url, { units, capacity: units === existing ? 2 : 0 });
            if (url.pathname === launchPath) {
                writes.push({ method: options.method, key: options.headers.get('Idempotency-Key'), body: JSON.parse(options.body) });
                units = [...existing, ...created];
                return json(batchResult, 201);
            }
            throw new Error(`意外请求：${url.pathname}`);
        });
        await click('批量生成 SN');
        const drawer = await find(() => modal('批量生成 SN'));
        const form = drawer.querySelector('form');
        expect(form.elements.quantity.value).toBe('2');
        form.elements.serials.value = '设备-104';
        await act(async () => form.requestSubmit());
        expect(drawer.textContent).toContain('清单有 1 个编号');
        expect(writes).toHaveLength(0);
        form.elements.serials.value = ' 设备-104\n\n设备-105 ';
        form.elements.station_id.value = '9';
        await act(async () => form.requestSubmit());
        const result = await find(() => modal('批量生成结果'));
        expect(writes).toEqual([{
            method: 'POST', key: expect.stringMatching(/^[a-f0-9-]{36}$/i),
            body: { quantity: 2, serials: ['设备-104', '设备-105'], station_id: 9, request_key: writes[0].key },
        }]);
        expect(result.textContent).toContain('已生成 2 台');
        expect(result.querySelector('textarea').value).toBe('设备-104\n设备-105');
        expect(link('批量打印本次 SN 标签 (PDF)', result).getAttribute('href')).toBe(batchResult.label_pdf_url);
        expect(link('下载 ZPL 批量标签', result).getAttribute('href')).toBe(batchResult.label_zpl_url);
        await act(async () => result.querySelector('[aria-label="关闭"]').click());
        await click('批量打印标签');
        const print = await find(() => modal('批量打印标签'));
        const rows = [...print.querySelectorAll('li')];
        expect(rows.find((row) => row.textContent.includes('设备-103')).querySelector('input').disabled).toBe(true);
        await click('全选未贴码', print);
        expect(link('批量打印标签 (PDF)', print).getAttribute('href')).toBe(`${orderPath}/labels/pdf?unit_ids=101,104,105`);
        expect(link('下载 ZPL 批量标签', print).getAttribute('href')).toBe(`${orderPath}/labels/zpl?unit_ids=101,104,105`);
        await click('全选在制', print);
        expect(link('批量打印标签 (PDF)', print).getAttribute('href')).toContain('unit_ids=101,102,104,105');
        await click('清空选择', print);
        expect(link('批量打印标签 (PDF)', print)).toBeUndefined();
    });

    it('选择准备工位并确认当前工单准备项', async () => {
        let checklist = [preparation];
        const writes = [];
        await mount('/orders/18', (url, options) => {
            if (url.pathname === `${orderPath}/traveler`) return traveler(url, { preparations: checklist });
            if (url.pathname === `${orderPath}/preparations`) {
                writes.push({ method: options.method, body: JSON.parse(options.body) });
                checklist = [{ ...preparation, current: false, performed_at: '2026-12-11T09:00:00+08:00', person: '王师傅', workstation: station.name }];
                return json({ preparations: checklist });
            }
            throw new Error(`意外请求：${url.pathname}`);
        });
        expect(await find(() => container.textContent.includes('贴码前工单准备'))).toBe(true);
        await click('确认准备完成');
        const drawer = await find(() => modal('确认工单准备'));
        const form = drawer.querySelector('form');
        form.elements.station_id.value = '8';
        await act(async () => form.requestSubmit());
        expect(writes).toEqual([{ method: 'POST', body: { release_id: 92, action_id: 'fixture', station_id: 8 } }]);
        expect(await find(() => container.textContent.includes('王师傅'))).toBe(true);
        expect(container.textContent).toContain('已完成');
        expect(button('确认准备完成')).toBeUndefined();
    });

    it('在生产计划内快捷生成编号并提供三种打印入口', async () => {
        let launched = 3;
        let reads = 0;
        const requests = [];
        await mount('/planning', (url, options) => {
            if (url.pathname === `${api}/planning/readiness-preview`) return json({ is_ready: true, steps: [] });
            if (url.pathname === `${api}/planning/options`) return json({ lines: [], revisions: [] });
            if (url.pathname === `${api}/planning/orders`) {
                reads++;
                return json([{ ...order, launched_qty: launched, completed_qty: 0, launch_capacity: 5 - launched,
                    can_batch_launch: true, can_print_labels: true }]);
            }
            if (url.pathname === launchPath) {
                requests.push({ method: options.method, body: JSON.parse(options.body), key: options.headers.get('Idempotency-Key') });
                if (requests.length === 1) return Response.json({ message: '暂未收到发号结果。' }, { status: 503 });
                launched = 5;
                return json(batchResult, 201);
            }
            throw new Error(`意外请求：${url.pathname}`);
        });
        expect([...container.querySelectorAll('button')].some(node => node.textContent === 'SN 标签')).toBe(false);
        await click('投产 / 发号');
        const dialog = await find(() => modal('装配工单-18 · 预生成与打印 SN 标签'));
        expect(dialog.querySelector('input[name="quantity"]').value).toBe('2');
        await click('批量生成 SN', dialog);
        expect(await find(() => dialog.textContent.includes('暂未收到发号结果'))).toBe(true);
        await click('批量生成 SN', dialog);
        expect(await find(() => dialog.textContent.includes('设备-104'))).toBe(true);
        expect(requests).toHaveLength(2);
        expect(requests[0]).toEqual({ method: 'POST', body: { quantity: 2, request_key: requests[0].key }, key: expect.stringMatching(/^[a-f0-9-]{36}$/i) });
        expect(requests[1]).toEqual(requests[0]);
        expect(reads).toBeGreaterThan(1);
        expect(link('批量打印本次标签 (PDF)', dialog).getAttribute('href')).toBe(batchResult.label_pdf_url);
        expect(link('下载 ZPL', dialog).getAttribute('href')).toBe(batchResult.label_zpl_url);
        expect(link('打印未贴码标签 (PDF)', dialog).getAttribute('href')).toBe(`${orderPath}/labels/pdf?scope=unconfirmed`);
        expect(link('打印全部在制标签 (PDF)', dialog).getAttribute('href')).toBe(`${orderPath}/labels/pdf`);
        expect(link('下载全部在制标签 (ZPL)', dialog).getAttribute('href')).toBe(`${orderPath}/labels/zpl`);
        expect(link('前往流转卡勾选打印', dialog).getAttribute('href')).toBe('/orders/18');
    });
});
