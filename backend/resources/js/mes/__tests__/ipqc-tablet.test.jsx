// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { prepareTabletPhoto } from '../components/inspection/photoUpload.js';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import MesShell from '../layouts/MesShell.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import IpqcWorkspace from '../pages/quality/IpqcWorkspace.jsx';

const base = '/api/mes/v1';
const quality = base + '/quality';
const inspection = base + '/orders/units/17/inspection';
const focus = { step: 3, release: 9, cycle: 2, station_id: 8 };
const row = {
    unit_id: 17, sn: '成品-17', psn: '试装-17', order_no: '生产-001', line_name: '装配一线',
    ...focus, step_no: 3, step_name: '装配', queue_state: 'ready_for_ipqc', completed_ipqc: 0, total_ipqc: 2,
    operator_name: '操作员甲', station_name: '装配工位', reinspection: true,
};
const media = { id: 4, caption: '装配图', url: base + '/orders/11/sop-media/4?unit_id=17' };
const reference = { action_id: 'check', item_id: 'width' };
const boolean = { action_id: 'check', item_id: 'surface' };
let container;
let root;
let requests;
let state;
let step;
let respond;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    if (!HTMLDialogElement.prototype.showModal) {
        HTMLDialogElement.prototype.showModal = function showModal() { this.setAttribute('open', ''); };
        HTMLDialogElement.prototype.close = function close() { this.removeAttribute('open'); };
    }
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    requests = [];
    respond = () => undefined;
    state = {
        sheets: [{ id: 'check', parameters: {
            title: '装配检验表', sign_policy: 'mutual', items: [
                { id: 'width', label: '宽度', type: 'numeric', precision: 2, min: '1', max: '3', unit: '毫米',
                    ipqc_verify: true, required: true, photo_policy: 'optional', standard: '按图纸', method: '卡尺' },
                { id: 'surface', label: '表面', type: 'boolean', ipqc_verify: true, photo_policy: 'required_on_ng' },
            ],
        } }],
        items: [
            { ...reference, numeric_value: '2.100000', verdict: 'ok', recorded_by_name: '操作员乙', note: '已校准' },
            { ...boolean, text_value: 'true', verdict: 'ok' },
        ],
        ipqc_items: [], evidences: [], signatures: [],
        gate: { missing_ipqc_items: [reference, boolean], missing_photos: [], ng_items: [], ng_ipqc_items: [] },
    };
    step = { ...row, inspection: state, sop: {
        safety_notes: '注意夹手', instruction: '核对图纸', ppe: ['手套'], tools: [{ name: '卡尺' }],
        consumables: [{ name: '垫片' }], media: [{ ...media, thumb_url: media.url + '&thumb=1' }],
    } };
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const { pathname: path, searchParams: query } = new URL(url, window.location.origin);
        const request = { path, query, method: init.method ?? 'GET',
            body: init.body instanceof FormData ? init.body : init.body && JSON.parse(init.body) };
        requests.push(request);
        const custom = respond(request);
        if (custom) return custom;
        if (path === quality + '/ipqc-queue') return Response.json({
            ok: true, data: [row], lines: [{ id: 7, name: '装配一线' }], counts: { actionable: 1, ready_for_ipqc: 1 },
            meta: { page: 1, total: 1, last_page: 1 },
        });
        let data;
        if (path === base + '/me') data = { id: 1, name: '巡检员', roles: ['quality'], permissions: ['execution.quality'] };
        else if (path === quality + '/defect-codes') data = [{ id: 4, code: 'D-04', name: '裂纹', category: 'appearance', is_active: true }];
        else if (path === base + '/orders/units/17/shortages') data = [];
        else if (path === quality + '/ipqc-lookup' || path === quality + '/ipqc-units/17') data = {
            unit_id: 17, step: 3, mutual_reauth_methods: ['pin'],
            unit: { ...row, id: 17 }, release: 9, order_no: row.order_no, line_name: row.line_name, product: '成品机',
            active_step: step, steps: [row, { step_no: 4, step_name: '复查' }],
        };
        else if (path.startsWith(inspection + '/')) data = {};
        else throw new Error('意外请求 ' + path);
        return Response.json({ ok: true, data });
    }));
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function mount(element = <IpqcWorkspace />) {
    await act(async () => root.render(<MemoryRouter initialEntries={['/quality']}>
        <MotionConfig reducedMotion="never"><AuthProvider><ToastProvider>{element}</ToastProvider></AuthProvider></MotionConfig>
    </MemoryRouter>));
}

const find = (selector) => container.querySelector(selector);
const button = (text) => [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === text);
const width = () => find('input[aria-label="宽度 IPQC 复核"]');
const note = () => find('input[aria-label="宽度复核备注"]');
const writes = () => requests.filter(({ method }) => method !== 'GET');

async function click(node) {
    expect(node).toBeTruthy();
    await act(async () => node.click());
}

async function change(input, value) {
    const select = input.tagName === 'SELECT';
    const prototype = Object.getPrototypeOf(input);
    await act(async () => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event(select ? 'change' : 'input', { bubbles: true }));
    });
}

async function open() {
    await mount();
    await click(find('.ipqc-ticket'));
}

describe('平板过程巡检', () => {
    it('现场抽检可筛选和扫码定位无检验表工序，登记合格或按批次冻结', async () => {
        const records = [
            { id: 10, step_no: 3, cycle: 1, passed: true, inspector_name: '巡检员乙', created_at: '2026-12-06T07:00:00Z', observations: '紧固正常' },
            { id: 11, step_no: 4, cycle: 1, passed: false, inspector_name: '巡检员甲', created_at: '2026-12-06T07:30:00Z', observations: '漏装垫片' },
        ];
        const candidate = { ...row, spot_check_count: 2, product_name: '成品机', has_open_hold: true };
        const field = (label) => [...container.querySelectorAll('label')].find((node) => node.textContent === label)?.control;
        let canCheck = true;
        respond = ({ path, query, body }) => {
            if (path === quality + '/ipqc-spot-units') return Response.json({
                ok: true, data: [candidate], lines: [{ id: 7, name: '装配一线' }], meta: { page: 1, last_page: 1 },
            });
            if (path === quality + '/ipqc') {
                canCheck = body.passed;
                records.unshift({ id: records.length + 10, step_no: body.step, cycle: 2, passed: body.passed, observations: body.notes });
                return Response.json({ ok: true, data: { id: records[0].id } });
            }
            if (path !== quality + '/ipqc-lookup' && path !== quality + '/ipqc-units/17') return;
            const stepNo = Number(query.get('step') ?? 3);
            const steps = [row, { ...row, step_no: 4, step_name: '复查' }];
            const active = steps.find((item) => item.step_no === stepNo);
            return Response.json({ ok: true, data: {
                unit_id: 17, unit: row, step: stepNo, steps, unit_spot_checks: records,
                active_step: { ...active, has_sheets: false, reinspection: false, can_spot_check: canCheck,
                    spot_check_blocker: canCheck ? null : '当前工序暂停抽检', inspection: { sheets: [], gate: {} },
                    spot_checks: records.filter((entry) => entry.step_no === stepNo) },
            } });
        };
        await mount();
        expect(button('待复核队列').getAttribute('aria-pressed')).toBe('true');
        expect(requests.some(({ path }) => path.endsWith('/ipqc-spot-units'))).toBe(false);
        await click(button('现场抽检（不阻塞）'));
        expect(requests.at(-1).path).toBe(quality + '/ipqc-spot-units');
        expect(find('.ipqc-ticket').textContent).toContain('已抽检 2 次');
        expect(find('.ipqc-ticket').textContent).toContain('有活动冻结');
        await change(find('select[aria-label="产线"]'), '7');
        await change(field('筛选整机 SN / PSN / 工单号'), ' 生产-001 ');
        expect(Object.fromEntries(requests.at(-1).query)).toEqual({ line_id: '7', q: '生产-001', page: '1', per_page: '20' });
        await click(find('.ipqc-ticket'));
        expect(requests.at(-1).path).toBe(quality + '/ipqc-units/17');
        expect(Object.fromEntries(requests.at(-1).query)).toEqual({ all_steps: '1' });
        await click(button('4 · 复查'));
        expect(Object.fromEntries(requests.at(-1).query)).toEqual({ step: '4', all_steps: '1' });
        expect(button('查找单台').title).toContain('扫描或输入整机');
        await change(find('.mes-input--scanner'), '试装-17 +号');
        expect(button('查找单台').title).toBe('');
        await click(button('查找单台'));
        const lookup = requests.find(({ path }) => path.endsWith('/ipqc-lookup'));
        expect(Object.fromEntries(lookup.query)).toEqual({ q: '试装-17 +号', all_steps: '1' });
        const panel = find('section[aria-label="现场抽检（不阻塞工序）"]');
        expect(panel.textContent).toContain('本工序未配置结构化过程检验表');
        for (const text of ['抽检合格', '第 1 轮', '巡检员乙', '紧固正常', '本台近期抽检记录', '漏装垫片']) {
            expect(panel.textContent).toContain(text);
        }
        expect(find('.ipqc-sheet, .ipqc-actions')).toBeNull();
        expect(button('提交现场抽检').disabled).toBe(true);
        expect(button('提交现场抽检').title).toContain('填写现场抽检说明');
        await click(button('抽检合格（继续流转）'));
        await change(field('现场抽检说明'), '  实物复查合格  ');
        await click(button('提交现场抽检'));
        expect(writes()[0]).toMatchObject({ method: 'POST', path: quality + '/ipqc', body: {
            unit_id: 17, step: 3, station_id: 8, passed: true, batch_scope: false, notes: '实物复查合格',
        } });
        expect(field('现场抽检说明').value).toBe('');
        expect(container.textContent).toContain('现场抽检合格，已登记。');
        expect(container.textContent).toContain('实物复查合格');
        await click(button('抽检不合格并冻结'));
        expect(field('冻结范围').value).toBe('unit');
        await change(field('缺陷代码（选填）'), '4');
        await change(field('冻结范围'), 'batch');
        await change(field('现场抽检说明'), '  同批存在裂纹  ');
        await click(button('提交现场抽检'));
        expect(writes()).toHaveLength(2);
        expect(writes()[1]).toMatchObject({ method: 'POST', path: quality + '/ipqc', body: {
            unit_id: 17, step: 3, station_id: 8, passed: false, batch_scope: true, notes: '同批存在裂纹', defect_code_id: 4,
        } });
        expect(find('a[href="/quality?tab=holds"]').textContent).toBe('前往冻结与返工');
        expect(container.textContent).toContain('当前工序暂停抽检');
        expect(button('提交现场抽检')).toBeUndefined();
        await click(button('待复核队列'));
        expect(requests.at(-1).path).toBe(quality + '/ipqc-queue');
        expect(find('[aria-label="现场抽检（不阻塞工序）"]')).toBeNull();
    });

    it('有检验表时抽检与复核分别填报，抽检校验失败保留两份草稿', async () => {
        step.can_spot_check = true;
        step.has_sheets = true;
        respond = ({ path }) => path === quality + '/ipqc' && Response.json({ message: '请复查抽检说明' }, { status: 422 });
        await open();
        const panel = find('[aria-label="现场抽检（不阻塞工序）"]');
        expect(panel.closest('.ipqc-sheet')).toBeNull();
        const notes = panel.querySelector('input');
        await change(width(), '2.22');
        await change(notes, '  ');
        expect(button('提交现场抽检').disabled).toBe(true);
        await change(notes, '核对间隙');
        await click(button('提交现场抽检'));
        expect(writes()).toHaveLength(1);
        expect(panel.textContent).toContain('请复查抽检说明');
        expect(notes.value).toBe('核对间隙');
        expect(width().value).toBe('2.22');
        expect(button('保存 IPQC 复核').disabled).toBe(false);
        step.cycle++;
        await click(button('刷新'));
        expect(find('[aria-label="现场抽检（不阻塞工序）"] input').value).toBe('');
    });

    it('按状态与产线筛选，扫码选中工序，切换工序时重新读取', async () => {
        await mount();
        expect(find('a[href="/ipqc"]').textContent).toContain('进入平板全屏巡检');
        expect(find('.ipqc-ticket').textContent).toContain('试装-17');
        expect(find('.ipqc-ticket').textContent).toContain('已复核 0 / 2');
        expect(button('相机扫码')).toBeUndefined();
        await click(button('可立即复核 1'));
        await change(find('select[aria-label="产线"]'), '7');
        const last = requests.at(-1);
        expect(last.path).toBe(quality + '/ipqc-queue');
        expect(Object.fromEntries(last.query)).toMatchObject({ line_id: '7', status: 'ready', page: '1' });
        const scanner = find('.mes-input--scanner');
        await change(scanner, '试装-17 +号');
        await click(button('查找单台'));
        expect(requests.find(({ path }) => path.endsWith('/ipqc-lookup')).query.get('q')).toBe('试装-17 +号');
        expect(requests.find(({ path }) => path.endsWith('/ipqc-lookup')).query.has('all_steps')).toBe(false);
        expect(find('[aria-label="现场抽检（不阻塞工序）"]')).toBeNull();
        expect(width()).toBeTruthy();
        expect(find('.ipqc-ticket').getAttribute('aria-pressed')).toBe('true');
        await click(button('4 · 复查'));
        const detail = requests.findLast(({ path }) => path === quality + '/ipqc-units/17');
        expect(detail.query.get('step')).toBe('4');
        expect(detail.query.has('all_steps')).toBe(false);
        const shortages = requests.find(({ path }) => path === base + '/orders/units/17/shortages');
        expect(shortages.query.get('status')).toBe('open');
    });

    it('自检值只读，保留手填复核值和备注，按工位和轮次保存布尔值与精确小数', async () => {
        vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
        await open();
        expect(container.textContent).not.toContain('按自检合格值填充');
        const strip = find('.ipqc-reference');
        expect(strip.textContent).toContain('2.10 毫米');
        expect(strip.textContent).toContain('已校准');
        expect(strip.textContent).toContain('操作员乙');
        expect(strip.querySelector('input,button')).toBeNull();
        expect(width().value).toBe('');
        expect(width().inputMode).toBe('decimal');
        expect(button('合格 / OK').getAttribute('aria-pressed')).toBe('false');
        expect(button('保存 IPQC 复核').disabled).toBe(true);
        expect(button('保存 IPQC 复核').title).toContain('填写或修改 IPQC 复核值');
        await change(width(), '2.125');
        expect(button('保存 IPQC 复核').disabled).toBe(true);
        expect(button('保存 IPQC 复核').title).toContain('补全有效的复核值');
        await change(width(), '2.20');
        expect(button('保存 IPQC 复核').title).toBe('');
        await change(note(), '  复测两次  ');
        await click(button('不合格 / NG'));
        expect(container.textContent).toContain('请先保存 IPQC 复核，再执行一键 NG 冻结。');
        expect(container.textContent).toContain('缺照 1');
        await act(async () => { await vi.advanceTimersByTimeAsync(15000); });
        expect(requests.filter(({ path }) => path.endsWith('/ipqc-units/17'))).toHaveLength(2);
        await click(button('刷新'));
        expect(width().value).toBe('2.20');
        expect(note().value).toBe('  复测两次  ');
        expect(button('不合格 / NG').getAttribute('aria-pressed')).toBe('true');
        await click(button('保存 IPQC 复核'));
        expect(writes()).toHaveLength(1);
        expect(writes()[0]).toMatchObject({ path: inspection + '/record', method: 'POST', body: {
            ...focus, inspector_role: 'ipqc', action_id: 'check', items: [
                { item_id: 'width', value: '2.20', note: '复测两次' }, { item_id: 'surface', value: false, note: null },
            ],
        } });
        expect(button('保存 IPQC 复核').disabled).toBe(true);
    });

    it('隐藏时暂停轮询，恢复后刷新失败仍保留复核值和抽检备注', async () => {
        vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        step.can_spot_check = true;
        await open();
        await change(width(), '2.21');
        const text = find('[aria-label="现场抽检（不阻塞工序）"] input');
        await change(text, '保留抽检');
        const count = requests.length;
        hidden.mockReturnValue(true);
        await act(async () => vi.advanceTimersByTimeAsync(45_000));
        expect(requests).toHaveLength(count);
        respond = ({ path }) => path.endsWith('/ipqc-units/17') && Response.json({ message: '服务繁忙' }, { status: 503 });
        hidden.mockReturnValue(false);
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        expect(container.textContent).toContain('巡检详情读取失败');
        expect(width().value).toBe('2.21');
        expect(find('[aria-label="现场抽检（不阻塞工序）"] input')).toBe(text);
        expect(text.value).toBe('保留抽检');
    });

    it('15 秒轮询保留已有详情，复核和抽检仍可提交', async () => {
        vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
        step.can_spot_check = true;
        await open();
        await change(width(), '2.21');
        await change(find('[aria-label="现场抽检（不阻塞工序）"] input'), '复查符合要求');
        let finishPoll;
        respond = ({ path }) => path.endsWith('/ipqc-units/17') && new Promise((resolve) => { finishPoll = resolve; });
        await act(async () => { await vi.advanceTimersByTimeAsync(15_000); });
        expect(finishPoll).toBeTypeOf('function');
        expect(width().value).toBe('2.21');
        expect(button('保存 IPQC 复核').disabled).toBe(false);
        expect(button('提交现场抽检').disabled).toBe(false);
        respond = () => undefined;
        await click(button('保存 IPQC 复核'));
        expect(writes()).toHaveLength(1);
        expect(writes()[0].body.items).toEqual([{ item_id: 'width', value: '2.21', note: null }]);
        await act(async () => finishPoll(Response.json({ data: null })));
        expect(find('.ipqc-actions').textContent).toContain('IPQC 复核已保存。');
    });

    it('复核项有醒目标记，回车仅在数值框间跳转，最后聚焦保存且不会自动提交', async () => {
        state.sheets[0].parameters.items.push(
            { id: 'height', type: 'numeric', label: '高度', ipqc_verify: false },
            { id: 'depth', type: 'numeric', label: '深度', ipqc_verify: true },
        );
        for (const item_id of ['height', 'depth']) {
            state.items.push({ action_id: 'check', item_id, numeric_value: '2', verdict: 'ok' });
        }
        await open();
        expect(container.querySelectorAll('.ipqc-item[data-ipqc-verify="true"]')).toHaveLength(3);
        expect(find('.ipqc-item:not([data-ipqc-verify])').textContent).toContain('高度');
        expect(find('.ipqc-reference :is(input, button)')).toBeNull();
        const depth = find('input[aria-label="深度 IPQC 复核"]');
        const enter = async (target, isComposing = false) => act(async () => {
            target.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true, isComposing }));
        });
        await change(width(), '2.23');
        width().focus();
        await enter(width(), true);
        expect(document.activeElement).toBe(width());
        await enter(width());
        expect(document.activeElement).toBe(depth);
        await change(depth, '2');
        await enter(depth);
        expect(document.activeElement).toBe(button('保存 IPQC 复核'));
        expect(writes()).toHaveLength(0);
    });

    it('复核成功后可直接进入下一台可处理设备，跳过同台、待自检和冻结记录', async () => {
        const next = { ...row, unit_id: 20, sn: '成品-20', step_no: 5, queue_state: 'ipqc_ng' };
        respond = ({ path }) => {
            if (path.endsWith('/ipqc-queue')) return Response.json({ data: [
                row, { ...row, step_no: 4 }, { ...row, unit_id: 18, queue_state: 'waiting_self' },
                { ...row, unit_id: 19, queue_state: 'held' }, next,
            ] });
            if (path.endsWith('/ipqc-units/20')) return Response.json({ data: {
                unit: next, active_step: { ...next, inspection: state }, steps: [next],
            } });
        };
        await open();
        expect(button('下一台待检 →')).toBeUndefined();
        await change(width(), '2.26');
        await click(button('保存 IPQC 复核'));
        await click(button('下一台待检 →'));
        expect(requests.at(-1).path).toBe(quality + '/ipqc-units/20');
        expect(requests.at(-1).query.get('step')).toBe('5');
        expect(find('.ipqc-detail .ipqc-serial').textContent).toContain('成品-20');
        expect(button('下一台待检 →')).toBeUndefined();
    });

    it('中途校验失败只重试未保存的表，切换轮次后清空旧草稿', async () => {
        state.sheets.push({ id: 'extra', parameters: { title: '复查表', items: [
            { id: 'memo', type: 'text', label: '外观说明', ipqc_verify: true },
        ] } });
        state.items.push({ action_id: 'extra', item_id: 'memo', text_value: '无损伤', verdict: 'ok' });
        respond = ({ body }) => body?.action_id === 'extra' && Response.json({ message: '复核失败' }, { status: 422 });
        await open();
        await change(width(), '2.12');
        const memo = find('input[aria-label="外观说明 IPQC 复核"]');
        await change(memo, '实物完好');
        await click(button('保存 IPQC 复核'));
        expect(container.textContent).toContain('复核失败');
        expect(memo.value).toBe('实物完好');
        await click(button('保存 IPQC 复核'));
        expect(writes().map(({ body }) => body.action_id)).toEqual(['check', 'extra', 'extra']);
        step.cycle++;
        await click(button('刷新'));
        expect(memo.value).toBe('');
    });

    it('扫码后刷新失败再重试时不回退到旧轮次，也不丢失手填值', async () => {
        await mount();
        await change(find('.mes-input--scanner'), row.sn);
        await click(button('查找单台'));
        step.cycle++;
        await click(button('刷新'));
        await change(width(), '2.35');
        await change(note(), '保留本轮实测');
        respond = ({ path }) => path.endsWith('/ipqc-units/17') && Response.json({ message: '读取失败' }, { status: 503 });
        await click(button('刷新'));
        expect(container.textContent).toContain('巡检详情读取失败');
        respond = () => undefined;
        await click(button('刷新'));
        expect(width().value).toBe('2.35');
        expect(note().value).toBe('保留本轮实测');
    });

    it('安全环境下关闭扫码立即停止视频采集', async () => {
        const stop = vi.fn();
        const detectFrame = vi.fn(async () => []);
        const getUserMedia = vi.fn(async () => ({ getTracks: () => [{ stop }] }));
        vi.stubGlobal('isSecureContext', true);
        vi.stubGlobal('BarcodeDetector', class {
            detect = detectFrame;
        });
        vi.stubGlobal('navigator', { userAgent: navigator.userAgent, mediaDevices: { getUserMedia } });
        vi.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
        await mount();
        await click(button('相机扫码'));
        expect(getUserMedia).toHaveBeenCalledOnce();
        expect(detectFrame).not.toHaveBeenCalled();
        await click(button('关闭扫码'));
        expect(stop).toHaveBeenCalledOnce();
        expect(find('video')).toBeNull();
    });

    it('枚举值需要独立选择，提交时仅包含人工修改的项目', async () => {
        state.sheets[0].parameters.items.push({
            id: 'color', type: 'enum', label: '颜色', options: ['深灰', '浅灰'], ok_values: ['深灰'], ipqc_verify: true,
        });
        state.items.push({ action_id: 'check', item_id: 'color', text_value: '深灰', verdict: 'ok' });
        await open();
        expect(button('深灰').getAttribute('aria-pressed')).toBe('false');
        await click(button('浅灰'));
        await click(button('保存 IPQC 复核'));
        expect(writes()[0].body.items).toEqual([{ item_id: 'color', value: '浅灰', note: null }]);
    });

    it.each([
        ['unavailable', false], ['completed', false], ['ready_for_ipqc', false],
        ['unavailable', undefined], ['completed', undefined],
    ])('工序状态为 %s 且可编辑标记为 %s 时只显示已记录的内容', async (queue_state, editable) => {
        Object.assign(step, { queue_state, editable });
        state.ipqc_items = [{ ...reference, verdict: 'ng', numeric_value: '3.150000', note: '偏宽' }];
        state.gate.ng_ipqc_items = [reference];
        state.evidences = [{ id: 6, ...reference, url: inspection + '/evidence/6' }];
        await open();
        expect(find('.ipqc-sheet').textContent).toContain('3.15 毫米');
        expect(find('.ipqc-sheet').textContent).toContain('偏宽');
        expect(find('.ipqc-sheet input')).toBeNull();
        expect(find('.ipqc-photo img')).toBeTruthy();
        for (const label of ['保存 IPQC 复核', '一键 NG 冻结', '互检签字', '作废照片', '合格 / OK']) {
            expect(button(label)).toBeUndefined();
        }
    });

    it('清空另一项的实测值和备注后只保存仍有修改的项目', async () => {
        await open();
        await click(button('合格 / OK'));
        await change(width(), '2.15');
        await change(note(), '待核对');
        await change(width(), '');
        expect(button('保存 IPQC 复核').disabled).toBe(true);
        await change(note(), '');
        expect(button('保存 IPQC 复核').disabled).toBe(false);
        await click(button('保存 IPQC 复核'));
        expect(writes()[0].body.items).toEqual([{ item_id: 'surface', value: true, note: null }]);
    });

    it('恢复已保存的数值与备注后不再标记为未保存', async () => {
        state.ipqc_items = [{ ...reference, verdict: 'ok', numeric_value: '2.100000', note: '已复测' }];
        await open();
        await change(width(), '2.32');
        await change(note(), '待核对');
        await change(width(), '2.10');
        expect(button('保存 IPQC 复核').disabled).toBe(false);
        await change(note(), '已复测');
        expect(button('保存 IPQC 复核').disabled).toBe(true);
        expect(find('.ipqc-sheet').textContent).not.toContain('未保存');
    });

    it('冻结工序没有工位时，失败项也不能补拍或作废', async () => {
        Object.assign(step, { queue_state: 'held', editable: false, station_id: null, hold: { inspection_failures: [reference] } });
        state.evidences = [{ id: 6, ...reference, url: inspection + '/evidence/6' }];
        await open();
        expect(find('.ipqc-photo img')).toBeTruthy();
        expect(find('input[type="file"]')).toBeNull();
        expect(button('作废照片')).toBeUndefined();
    });

    it('仅需互检的工序显示待签字提示，检验表仅展示有效签名', async () => {
        respond = ({ path }) => path.endsWith('/ipqc-queue') && Response.json({
            data: [{ ...row, total_ipqc: 0, needs_mutual_sign: true }],
        });
        const signed = { action_id: 'check', signed_at: '2026-05-01T08:30:00' };
        state.signatures = [
            { ...signed, role_type: 'self', signer_name: '自检员甲' },
            { ...signed, role_type: 'mutual', signer_name: '互检员乙' },
            { ...signed, role_type: 'supervisor', signer_name: '主管丙', invalidated_at: signed.signed_at },
        ];
        state.gate.stale_signatures = [{ action_id: 'check', role_type: 'mutual' }];
        await open();
        expect(find('.ipqc-ticket').textContent).toContain('待互检签字');
        expect(find('.ipqc-ticket').textContent).not.toContain('已复核 0 / 0');
        expect(find('.ipqc-sheet').textContent).toContain('自检签名 · 自检员甲 · 2026-05-01 08:30:00');
        expect(find('.ipqc-sheet').textContent).not.toContain('互检员乙');
        expect(find('.ipqc-sheet').textContent).not.toContain('主管丙');
        expect(button('互检签字')).toBeTruthy();
    });

    it('等待自检，未认领工位时禁用提交与拍照', async () => {
        state.items[0].verdict = 'pending';
        await open();
        expect(width()).toBeNull();
        expect(container.textContent).toContain('等待工人完成自检后方可复核');
        step.station_id = null;
        await click(button('刷新'));
        expect(container.textContent).toContain('本工序尚未被操作工认领工位');
        expect(find('input[type="file"]')).toBeNull();
        expect(button('保存 IPQC 复核')).toBeUndefined();
    });

    it('直接调用后置相机上传并作废当前照片，保留未保存的复核值', async () => {
        await open();
        await change(width(), '2.25');
        const input = find('input[type="file"]');
        expect(input.getAttribute('capture')).toBe('environment');
        expect(input.accept).toBe('image/*');
        const file = new File(['图片'], '检验.jpg', { type: 'image/jpeg' });
        Object.defineProperty(input, 'files', { value: [file] });
        state.evidences.push({ id: 6, ...reference, original_name: file.name, url: inspection + '/evidence/6' });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        const [upload] = writes();
        expect(upload.path).toBe(inspection + '/evidence');
        expect(upload.method).toBe('POST');
        expect(Object.fromEntries(upload.body)).toMatchObject({
            step: '3', release: '9', cycle: '2', station_id: '8', ...reference,
        });
        expect(upload.body.get('photo').name).toBe(file.name);
        await click(find('.ipqc-photo button'));
        expect(find('.st-lightbox').getAttribute('aria-label')).toBe('检验照片大图');
        expect(find('.st-lightbox img').getAttribute('src')).toBe(inspection + '/evidence/6');
        await click(button('关闭大图'));
        await click(button('作废照片'));
        await change(find('input[name="reason"]'), '照片模糊');
        await click(button('确认作废'));
        expect(writes()[1]).toMatchObject({
            path: inspection + '/evidence/6', method: 'DELETE', body: { ...focus, ...reference, reason: '照片模糊' },
        });
        expect(width().value).toBe('2.25');
    });

    it('按已记录的复核 NG 冻结，仅允许为失败项补拍', async () => {
        state.gate.ng_ipqc_items = [boolean];
        state.ipqc_items = [{ ...boolean, text_value: 'false', verdict: 'ng' }];
        step.queue_state = 'ipqc_ng';
        await open();
        await click(button('一键 NG 冻结'));
        await change(find('select[name="defect_code_id"]'), '4');
        await change(find('textarea[name="reason"]'), '表面有裂纹');
        step.queue_state = 'held';
        step.hold = { reason: '表面有裂纹', inspection_failures: [boolean] };
        await click(button('确认冻结'));
        expect(writes()[0]).toMatchObject({
            path: inspection + '/ng-hold', method: 'POST', body: { ...focus, defect_code_id: 4, reason: '表面有裂纹' },
        });
        expect(container.textContent).toContain('表面有裂纹');
        expect(find('a[href="/quality?tab=holds"]')).toBeTruthy();
        expect(button('保存 IPQC 复核')).toBeUndefined();
        expect(container.querySelectorAll('input[type="file"]')).toHaveLength(1);
        expect(find('input[type="file"]').getAttribute('aria-label')).toContain('表面');
    });

    it.each([false, true])('根据互检策略签字，要求本人核验为 %s', async (reauth) => {
        state.sheets[0].parameters.mutual_reauth = reauth;
        await open();
        expect(button('互检签字').disabled).toBe(true);
        expect(button('互检签字').title).toContain('保存本表的 IPQC 复核');
        state.gate.missing_ipqc_items = [];
        state.ipqc_items = [...state.items];
        await click(button('刷新'));
        expect(button('互检签字').title).toBe('');
        await click(button('互检签字'));
        if (reauth) {
            expect(writes()).toHaveLength(0);
            expect([...find('select[name="quality_method"]').options].map((option) => option.value)).toEqual(['pin']);
            await change(find('input[name="quality_credential"]'), '测试输入');
            await click(button('确认签字'));
        }
        expect(writes()[0]).toMatchObject({
            path: inspection + '/sign', method: 'POST',
            body: { ...focus, role: 'mutual', action_id: 'check', quality_method: reauth ? 'pin' : 'session' },
        });
    });

    it('通过个人会话查看 SOP 缩略图与原图，支持缩放和重试', async () => {
        await open();
        await click(button('查看 SOP 图纸'));
        expect(container.textContent).toContain('注意夹手');
        expect(find('.ipqc-photo img').getAttribute('src')).toBe(media.url + '&thumb=1');
        const before = requests.length;
        await click(find('.ipqc-photo button'));
        expect(find('.st-lightbox').getAttribute('aria-label')).toBe('作业指导大图');
        const original = find('.st-lightbox-canvas img');
        expect(original.getAttribute('src')).toBe(media.url);
        await click(button('放大'));
        expect(original.style.transform).toContain('scale(1.25)');
        await act(async () => original.dispatchEvent(new Event('error')));
        await click(button('原图加载失败，重试'));
        expect(find('.st-lightbox-canvas img').getAttribute('src')).toBe(media.url);
        expect(requests).toHaveLength(before);
    });

    it('平板宽度默认收起侧栏并显示快捷入口', async () => {
        vi.stubGlobal('matchMedia', vi.fn((query) => ({
            matches: query === '(max-width: 1024px)', addListener() {}, removeListener() {},
            addEventListener() {}, removeEventListener() {},
        })));
        await mount(<MesShell />);
        expect(find('.mes-shell--collapsed')).toBeTruthy();
        // The shop-floor screens live in the top bar's 「现场终端」 menu.
        await click(find('.mes-topbar__controls .mes-terminals__trigger'));
        expect(find('.mes-topbar__controls [role="menu"] a[href="/ipqc"]')).toBeTruthy();
        await click(find('button[aria-label="展开侧栏"]'));
        expect(find('.mes-shell--collapsed')).toBeNull();
    });
});

describe('平板照片处理', () => {
    it('拒绝空文件、未知格式与无法压缩的超大照片', async () => {
        vi.stubGlobal('createImageBitmap', undefined);
        await expect(prepareTabletPhoto(null)).rejects.toThrow('请选择');
        await expect(prepareTabletPhoto(new File(['文档'], '说明.pdf'))).rejects.toThrow('格式');
        await expect(prepareTabletPhoto({ name: '原图.jpg', type: 'image/jpeg', size: 8388609 })).rejects.toThrow('8 MB');
    });

    it('等比例缩小相机照片，过大时降低质量重试并释放位图', async () => {
        const bitmap = { width: 4096, height: 2304, close: vi.fn() };
        const drawImage = vi.fn();
        vi.stubGlobal('createImageBitmap', vi.fn(async () => bitmap));
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage });
        const encode = vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type, quality) => {
            done(quality === 0.86 ? { size: 8000000, type } : new Blob(['照片'], { type }));
        });
        const photo = await prepareTabletPhoto(new File(['相机'], '现场.heic', { type: 'image/heic' }));
        expect(drawImage).toHaveBeenCalledWith(bitmap, 0, 0, 2048, 1152);
        expect(encode.mock.calls.map((args) => args[2])).toEqual([0.86, 0.72]);
        expect(photo.name).toBe('现场.jpg');
        expect(photo.type).toBe('image/jpeg');
        expect(bitmap.close).toHaveBeenCalledOnce();
    });
});
