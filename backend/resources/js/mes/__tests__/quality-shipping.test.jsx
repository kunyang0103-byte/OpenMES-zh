// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import BadPartClosedLoopTab from '../pages/quality/BadPartClosedLoopTab.jsx';
import FqcQueueTab from '../pages/quality/FqcQueueTab.jsx';
import HoldsReworkTab from '../pages/quality/HoldsReworkTab.jsx';
import IqcTab from '../pages/quality/IqcTab.jsx';
import QualityPage from '../pages/quality/QualityPage.jsx';
import SecondaryAuthModal from '../pages/quality/SecondaryAuthModal.jsx';
import ShippingPage from '../pages/shipping/ShippingPage.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import { translateErrorMessage } from '../lib/errorMessages.js';
import { formatDateTime } from '../lib/format.js';

let root;
let container;
let requests;
const base = '/api/mes/v1';
const quality = `${base}/quality`;
const shipping = `${base}/shipping`;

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
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function mockApi(respond) {
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const request = {
            path: new URL(url, 'https://mes.test').pathname,
            query: new URL(url, 'https://mes.test').searchParams,
            method: init.method ?? 'GET',
            body: init.body instanceof FormData ? init.body : init.body == null ? null : JSON.parse(init.body),
        };
        requests.push(request);
        const response = respond(request);
        if (response instanceof Response) return response;
        return Response.json({ ok: true, data: response });
    }));
}

async function mount(element, path = '/') {
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}><MotionConfig reducedMotion="never">{element}</MotionConfig></MemoryRouter>));
}

function button(text) {
    return [...container.querySelectorAll('button')].find((element) => element.textContent.trim() === text);
}

function field(label) {
    const element = [...container.querySelectorAll('label')].find((node) => node.textContent.trim() === label);
    return element && document.getElementById(element.htmlFor);
}

async function change(input, value) {
    const prototype = input.tagName === 'SELECT' ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
    await act(async () => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

async function click(element) {
    expect(element).toBeTruthy();
    await act(async () => element.click());
}

async function submit(input) {
    expect(input?.form).toBeTruthy();
    await act(async () => input.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
}

async function fillAndSubmit(label, value) {
    const input = field(label);
    await change(input, value);
    await submit(input);
}

function signatureChallenge() {
    return { challenge: 'ch-1', expires_at: new Date(Date.now() + 60_000).toISOString(), methods: ['pin'] };
}

async function waitFor(find) {
    for (let attempts = 0; attempts < 150; attempts++) {
        const value = find();
        if (value) return value;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`找不到预期界面。当前内容 ${container.textContent}`);
}

describe('质量工作台', () => {
    it.each([
        [['Supervisor'], [], 'routes', '质量统计与报废'],
        [[], ['execution.engineer'], 'ipqc', null],
        [[], ['inspections.perform'], 'routes', 'IQC 来料检验'],
    ])('角色 %j 和权限 %j 不能通过深链接触发隐藏工作项请求', async (roles, permissions, tab, visible) => {
        mockApi(() => ({ id: 8, roles, permissions }));
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=' + tab);
        await waitFor(() => container.textContent.includes('访问受限'));
        if (visible) expect(button(visible)).toBeDefined();
        expect(container.querySelector('[aria-label="质量总览"]')).toBeNull();
        expect(requests.map(({ path }) => path)).toEqual([base + '/me']);
    });

    it('纯主管从紧急通知只读取已授权的严重异常摘要，不请求质量操作队列', async () => {
        mockApi(({ path }) => {
            if (path === base + '/me') return { id: 8, roles: ['Supervisor'], permissions: [] };
            if (path === base + '/home') return { severe_quality_holds_count: 1,
                severe_quality_holds: [{ id: 9, order_no: 'WO-9', severity: 'major', reason: '漏装垫圈' }] };
            throw new Error('意外请求 ' + path);
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=holds&severity=severe');
        await waitFor(() => container.textContent.includes('漏装垫圈'));
        expect(button('签字解冻')).toBeUndefined();
        expect(requests.map(({ path }) => path)).toEqual([base + '/me', base + '/home']);
    });

    it('高频广播只合并补读一次总览，失败保留上次统计，后台不轮询', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        let emit;
        const channel = { listen: (_, cb) => { emit = cb; }, on: vi.fn(), off: vi.fn(), stopListening: vi.fn() };
        vi.stubGlobal('Echo', { private: () => channel, leave: vi.fn() });
        let finish;
        const signals = [];
        vi.stubGlobal('fetch', vi.fn(async (path, options) => {
            if (path.endsWith('/me')) return Response.json({ data: { id: 9, permissions: ['execution.quality'] } });
            if (path.endsWith('/summary')) {
                signals.push(options.signal);
                if (signals.length === 1) return new Promise((resolve) => { finish = resolve; });
                return Response.json({ message: '暂时无法读取' }, { status: 503 });
            }
            return Response.json({ data: [] });
        }));
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=routes');
        await act(async () => {
            for (let i = 0; i < 50; i++) emit();
            await vi.advanceTimersByTimeAsync(800);
        });
        expect(signals).toHaveLength(1);
        expect(signals[0].aborted).toBe(false);
        await act(async () => finish(Response.json({ data: { route_approvals: 7 } })));
        expect(signals).toHaveLength(2);
        expect(container.textContent).toContain('待工艺路线签核 7');
        expect(container.textContent).toContain('质量总览读取失败');
        hidden.mockReturnValue(true);
        await act(async () => {
            document.dispatchEvent(new Event('visibilitychange'));
            await vi.advanceTimersByTimeAsync(60_000);
        });
        expect(signals).toHaveLength(2);
    });

    it('质量签核只查询待签核路线，隐藏终检计数', async () => {
        mockApi(({ path }) => {
            if (path === base + '/me') return { id: 9, roles: [], permissions: ['execution.quality'] };
            if (path === quality + '/summary') return { pending_fqc: 31, route_approvals: 2 };
            return [];
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=routes');
        await waitFor(() => container.textContent.includes('本页暂无待签核草稿'));
        expect(requests.find(({ path }) => path === base + '/engineering/routes').query.get('quality_review_status')).toBe('pending');
        expect(container.textContent).not.toContain('待 FQC 放行');
        expect(container.textContent).toContain('待工艺路线签核 2');
    });

    it('具备质量权限的草稿编制人可签核当前版本', async () => {
        const routes = base + '/engineering/routes';
        let approved = false;
        mockApi(({ path }) => {
            if (path === base + '/me') return { id: 9, roles: [], permissions: ['execution.quality'] };
            if (path === quality + '/summary') return { route_approvals: approved ? 0 : 1 };
            if (path === routes) return approved ? [] : [{ id: 7, quality_review_status: 'pending',
                product: { code: 'A', name: '整机' }, revision_code: 'R1', draft_author_name: '质量员' }];
            if (path === routes + '/7') return { draft_token: 'v0', draft: { edited_by: 9 },
                inspection: { valid: true, fingerprint: 'current', may_approve: true } };
            if (path === routes + '/7/approve') approved = true;
            return {};
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=routes');
        await waitFor(() => button('质量签核通过')?.disabled === false);
        expect(container.textContent).not.toContain('独立质检员');
        await click(button('质量签核通过'));
        await click(await waitFor(() => [...document.querySelectorAll('dialog button')].find((b) => b.textContent.trim() === '质量签核通过')));
        await waitFor(() => container.textContent.includes('本页暂无待签核草稿'));
        expect(requests.find(({ path }) => path === routes + '/7/approve')).toMatchObject({
            method: 'POST', body: { token: 'v0', fingerprint: 'current' },
        });
    });

    it('独立终检员可读欠料拦截证据和补齐历史，无法签署、打回或跳转工单', async () => {
        const queue = quality + '/fqc-queue';
        const row = { card_id: 9, unit_id: 8, sn: 'FG-8', order_no: 'WO-8', work_order_id: 8, total_steps: 1, completed_steps: 1,
            fqc_blocked_by_shortage: true, open_shortages_count: 1, historical_shortages_count: 1 };
        mockApi(({ path, query }) => {
            if (path === base + '/me') return { id: 15, roles: [], permissions: ['execution.fqc'] };
            if (path === quality + '/summary') return { pending_fqc: 0, shortage_blocked_fqc: 1 };
            if (path === queue && !query.has('unit_id')) return [row];
            if (path === queue) return { ...row, order: { order_no: 'WO-8' }, route: { fqc: [] },
                steps: [{ number: 1, state: 'completed' }], shortages: [
                    { id: 3, status: 'open', material_code: 'PUMP', reason: '等调拨', remaining_qty: 1 },
                    { id: 2, status: 'resolved', material_code: 'SEAL', resolved_at: '2026-12-16T08:00:00Z', resolved_by_name: '张师傅' },
                ] };
            throw new Error('意外请求 ' + path);
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality');
        const view = await waitFor(() => button('查看欠料与证据'));
        expect(container.textContent).toContain('欠料拦截中 1');
        expect(container.textContent).toContain('欠料拦截中（1 项）');
        expect(container.textContent).toContain('曾欠料已补齐（1 条）');
        expect(button('签署 FQC 放行')).toBeUndefined();
        await click(view);
        expect((await waitFor(() => button('确认清单并进入签署'))).disabled).toBe(true);
        expect(button('确认清单并进入签署').title).toContain('补齐欠料');
        expect(button('FQC 不合格 / 打回返工').disabled).toBe(true);
        for (const text of ['欠料放行与补齐记录', '等调拨', '张师傅', '补齐前无法签署']) expect(container.textContent).toContain(text);
        expect(container.querySelector('dialog details, dialog summary, a[href^="/orders/"]')).toBeNull();
    });

    it('独立 FQC 只读取整机摘要，选择后才加载证据并签署，无需流转卡权限', async () => {
        const queue = quality + '/fqc-queue';
        const rows = [1, 2, 3].map((id) => ({ card_id: id, unit_id: id, sn: 'FG-' + id, order_no: 'WO-' + id,
            work_order_id: id, total_steps: 3, completed_steps: 3, revision: 'B', product_name: '电机' }));
        mockApi(({ path, query }) => {
            if (path === base + '/me') return { id: 15, roles: [], permissions: ['execution.fqc'] };
            if (path === quality + '/summary') return { pending_fqc: 3, route_approvals: 7 };
            if (path === queue && !query.has('unit_id')) return rows;
            if (path === queue) return { order: { order_no: 'WO-1' }, route: { fqc: ['外观'] }, steps: [{ number: 1, state: 'completed' }],
                bad_part_cases: [{ id: 31, case_no: 'BP01', status: 'closed', quarantine_disposition: 'reinspected_ok' }] };
            if (path === quality + '/fqc/signature') return signatureChallenge();
            if (path === quality + '/fqc') return {};
            throw new Error('意外请求 ' + path);
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality');
        await waitFor(() => button('签署 FQC 放行'));
        expect(container.textContent).toContain('电机 / B');
        expect(container.textContent).not.toContain('待工艺路线签核');
        expect(requests.filter(({ path }) => path === queue)).toHaveLength(1);
        expect(requests.find(({ path }) => path === queue).query.get('status')).toBe('all');
        await click(button('签署 FQC 放行'));
        await waitFor(() => button('确认清单并进入签署'));
        expect(button('确认清单并进入签署').title).toContain('勾选全部终检要求');
        expect(requests.filter(({ query }) => query.has('unit_id')).map(({ query }) => query.get('unit_id'))).toEqual(['1']);
        expect(container.textContent).toContain('复检合格回库');
        expect(container.querySelector('[name="target_step"]').value).toBe('');
        expect(container.querySelector('a[href^="/orders/"]')).toBeNull();
        await click(container.querySelector('input[type="checkbox"]'));
        await click(button('确认清单并进入签署'));
        await change(await waitFor(() => container.querySelector('input[type="password"]')), '1234');
        await click(button('确认签署'));
        expect(requests.find(({ path }) => path === quality + '/fqc').body).toMatchObject({ unit_id: 1, checks: ['外观'] });
        expect(requests.some(({ path }) => path.includes('/traveler'))).toBe(false);
    });

    it('在 FQC 深链接保留访问受限提示并允许切换到有权访问的工作项', async () => {
        mockApi(({ path }) => {
            if (path === `${base}/me`) return { id: 5, permissions: ['execution.quality'], roles: [] };
            if (path === `${quality}/summary`) return {};
            if (path === `${quality}/bad-parts`) return [];
            throw new Error(`意外请求 ${path}`);
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=fqc');
        await waitFor(() => container.textContent.includes('访问受限'));
        expect(container.querySelector('[role="tabpanel"]')).toBeNull();
        expect(requests.some(({ path }) => path === `${quality}/bad-parts` || path.endsWith('/fqc-queue'))).toBe(false);
        await click(button('坏件闭环'));
        await waitFor(() => container.querySelector('[role="tabpanel"]'));
        expect(container.textContent).not.toContain('访问受限');
    });

    it('仅有车间主管权限时可进入坏件闭环作废单据', async () => {
        mockApi(({ path }) => {
            if (path === `${base}/me`) return { id: 6, permissions: ['execution.supervise'], roles: [] };
            if (path === `${quality}/bad-parts`) return [{ id: 9, case_no: 'BP-009', status: 'registered' }];
            throw new Error(`意外请求 ${path}`);
        });
        await mount(<AuthProvider><QualityPage /></AuthProvider>, '/quality?tab=bad-parts');
        await waitFor(() => button('作废坏件单'));
        expect(button('+ 登记坏件')).toBeUndefined();
        expect(button('复检关闭')).toBeUndefined();
    });

    it('质量账号登记原装件并确认隔离，工位可由案件的工序自动确定', async () => {
        const path = `${quality}/bad-parts`;
        let row;
        const can = (permission) => permission === 'execution.quality';
        mockApi(({ path: requested, method, body, query }) => {
            if (requested === path && method === 'GET') return row ? [row] : [];
            if (requested === `${path}/options`) return {
                work_orders: [{ id: 3, order_no: 'WO-03' }],
                units: query.get('work_order_id') === '3' ? [{ id: 15, serial_no: 'SN-15' }] : [],
                installed_components: query.get('unit_id') === '15' ? [{ id: 28, identifier: 'P-28' }] : [],
                defect_codes: [{ id: 4, code: 'D-04', name: '裂纹', category: 'appearance' }],
            };
            if (requested === path && method === 'POST') {
                expect(body).toMatchObject({ work_order_id: '3', unit_id: '15', component_id: '28', defect_code_id: '4', defect_reason: '裂纹' });
                expect(body.station_id).toBeUndefined();
                return row = { id: 7, case_no: 'BP-007', status: 'registered', serial_unit_id: 15 };
            }
            if (requested === `${path}/7/quarantine-scan`) {
                expect(body).toEqual({ bin_code: 'QUAR-01' });
                return row = { ...row, status: 'quarantined' };
            }
            throw new Error(`意外请求 ${requested}`);
        });
        await mount(<BadPartClosedLoopTab can={can} />);
        await click(button('+ 登记坏件'));
        await change(field('工单'), '3');
        await change(field('在制整机'), '15');
        await change(field('原装件'), '28');
        await change(field('缺陷代码'), '4');
        await change(field('缺陷描述'), '裂纹');
        await submit(field('缺陷描述'));
        await change(await waitFor(() => field('待处理隔离库位')), 'QUAR-01');
        await submit(field('待处理隔离库位'));
        expect(container.querySelector('ol [aria-current="step"]').textContent).toContain('发起紧急补发单');
    });

    it.each(['registered', 'quarantined', 'reissue_requested'])('坏件处于 %s 时允许填写原因作废', async (status) => {
        const path = `${quality}/bad-parts`;
        let row = { id: 9, case_no: 'BP-009', status };
        mockApi(({ path: requested }) => {
            if (requested === path) return [row];
            if (requested === `${path}/9/cancel`) return row = { ...row, status: 'cancelled' };
        });
        await mount(<BadPartClosedLoopTab />);
        await click(button('作废坏件单'));
        expect(field('作废原因').required).toBe(true);
        await change(field('作废原因'), '  重复登记  ');
        await click(button('确认作废'));
        expect(requests.filter(({ method }) => method === 'POST')).toMatchObject([
            { path: `${path}/9/cancel`, body: { reason: '重复登记' } },
        ]);
        expect(button('作废坏件单')).toBeUndefined();
    });

    it('复装后无可用巡检工序时，保留凭据录入并隐藏 IPQC 复检表单', async () => {
        mockApi(() => [{ id: 8, case_no: 'BP-008', status: 'reinstalled', serial_unit_id: 11, step_no: 3,
            close_ipqc_step_no: null, eligible_close_evidences: [] }]);
        await mount(<BadPartClosedLoopTab />);
        await waitFor(() => field('记录 ID'));
        expect(field('IPQC 复检说明')).toBeFalsy();
        expect(button('登记 IPQC 复检合格')).toBeUndefined();
    });

    it('复用已装批次，按返工复检工序登记 IPQC，再选择合格依据关闭', async () => {
        const path = `${quality}/bad-parts`;
        let row = { id: 8, case_no: 'BP-008', status: 'reissued', serial_unit_id: 11, step_no: 3,
            candidate_replacement_bindings: [{ id: 51, identifier: 'LOT-51', quantity: '0.0012' }] };
        mockApi(({ path: requested }) => {
            if (requested === path) return [row];
            if (requested === `${path}/8/reinstall`) return row = { ...row, status: 'reinstalled', close_ipqc_step_no: 5, eligible_close_evidences: [] };
            if (requested === `${quality}/ipqc`) {
                row = { ...row, eligible_close_evidences: [
                    { type: 'reinspection_id', id: 6, label: '本轮巡检合格' },
                    { type: 'verified_pass_id', id: 18, label: '工序完工合格' },
                ] };
                return { id: 6 };
            }
            if (requested === `${path}/8/close`) return row = { ...row, status: 'closed' };
        });
        await mount(<BadPartClosedLoopTab />);
        expect(button('作废坏件单')).toBeUndefined();
        const binding = container.querySelector('input[name="replacement_binding_ids"]');
        expect(field('本批数量').step).toBe('0.0001');
        await click(binding);
        expect(field('新件条码 / 批号')).toBeFalsy();
        await change(field('复装说明'), '已回扫');
        await click(button('复装绑定新件'));
        expect(field('记录 ID')).toBeTruthy();
        await change(field('IPQC 复检说明'), '密封性合格');
        await click(button('登记 IPQC 复检合格'));
        const select = await waitFor(() => container.querySelector('select[name="evidence"]'));
        expect(select.value).toBe('reinspection_id:6');
        expect(field('记录 ID')).toBeFalsy();
        await change(select, 'verified_pass_id:18');
        await click(button('复检关闭'));
        expect(requests.filter(({ method }) => method === 'POST').map(({ path, body }) => [path, body])).toEqual([
            [`${path}/8/reinstall`, { replacement_source_mode: 'emergency_voucher', replacement_binding_ids: [51], repair_notes: '已回扫' }],
            [`${quality}/ipqc`, { unit_id: 11, step: 5, passed: true, notes: '密封性合格' }],
            [`${path}/8/close`, { verified_pass_id: 18 }],
        ]);
        expect(button('复检关闭')).toBeUndefined();
    });

    it('终检一屏核对过程检验、历史照片、物料测试和异常记录后仍可打回返工', async () => {
        const timestamp = '2026-12-06T10:05:00Z';
        const ref = { action_id: 'measure', item_id: 'gap' };
        const photoUrl = `${base}/orders/units/12/inspection/evidence/5`;
        const traveler = {
            route: { fqc: ['核对铭牌'], steps: [{ number: 1, name: '装配' }, { number: 2, name: '调试' }] },
            steps: [{ number: 1, state: 'completed' }, { number: 2, state: 'completed' }],
            inspections: [{
                step: 1, cycle: 2,
                sheets: [{ id: 'measure', parameters: { title: '装配检验表', items: [
                    { id: 'gap', label: '间隙', type: 'numeric', min: '1', max: '3', precision: 2, unit: '毫米' },
                    { id: 'surface', label: '表面', type: 'boolean', standard: '无划痕', method: '目测' },
                ] } }],
                items: [
                    { ...ref, numeric_value: '2.100000', verdict: 'ok', recorded_by_name: '操作员甲', note: '已校准' },
                    { action_id: 'measure', item_id: 'surface', text_value: 'true', verdict: 'ok' },
                ],
                ipqc_items: [{ ...ref, numeric_value: '3.250000', verdict: 'ng', recorded_by_name: '复核员乙', note: '偏宽' }],
                signatures: [
                    { id: 1, role_type: 'self', signer_name: '签字人甲', signed_at: timestamp },
                    { id: 2, role_type: 'mutual', signer_name: '旧签字人', invalidated_at: timestamp },
                ],
                evidences: [{ ...ref, id: 5, original_name: '间隙.jpg', url: photoUrl }],
                previous_cycles: [{ cycle: 1, items: [{ ...ref, numeric_value: '3.550000', verdict: 'ng' }],
                    evidences: [{ id: 4, filename: '历史.jpg', url: `${base}/orders/units/12/inspection/evidence/4`, invalidated_at: timestamp }] }],
            }],
            ipqc_records: [{ id: 6, step_no: 2, cycle: 1, passed: true, inspector_name: '巡检员丙', observations: '空载正常', created_at: timestamp }],
            materials: [
                { id: 8, material: { code: 'M-1', name: '定位环' }, identifier: 'LOT-1', quantity: 2, bound_at: timestamp },
                { id: 9, identifier: 'LOT-2', unbound_at: timestamp },
            ],
            tests: [{ id: 3, step_no: 2, cycle: 1, source: 'device', run_key: 'RUN-3', verdict: 'pass', tested_at: timestamp }],
            holds: [{ id: 7, kind: 'process_inspection', step_no: 1, reason: '间隙偏大', disposition_type: 'concession',
                concession_ref: 'CON-1', clear_reason: '已批准', cleared_at: timestamp }],
            reworks: [{ id: 10, target_step: 1, test_step: 2, status: 'closed', reason: '零件磨损', repair_notes: '已更换' }],
            bad_part_cases: [{ id: 11, case_no: 'BP-11', status: 'quarantined', defect_reason: '划伤', disposition: '送检' }],
        };
        let rejected = false;
        mockApi(({ path }) => {
            if (path === `${quality}/fqc-queue`) return rejected ? [] : [{ card_id: 3, unit_id: 12, sn: 'SN-12', work_order_id: 7 }];
            if (path === `${base}/orders/7/traveler`) return traveler;
            if (path === `${quality}/fqc/reject`) {
                rejected = true;
                return { rework_id: 11 };
            }
            throw new Error(`意外请求 ${path}`);
        });
        await mount(<FqcQueueTab />);
        await click(await waitFor(() => !button('签署 FQC 放行')?.disabled && button('签署 FQC 放行')));
        expect(container.querySelector('dialog[open] a[href="/orders/7?unit_id=12"]').textContent).toBe('查看整机流转卡');
        const overview = container.querySelector('section[aria-label="过程质量一屏总览"]');
        expect(overview.querySelector('details, summary')).toBeNull();
        expect(Object.fromEntries([...overview.querySelectorAll('dt')].map((term) => [term.textContent, term.nextElementSibling.textContent])))
            .toMatchObject({ 已完成工序: '2 / 2', 检验项: '3', NG: '1', 让步放行: '1', 现场抽检: '1', 检验照片: '1', 关键物料: '1', 测试: '1', 异常记录: '3' });
        for (const text of ['工序 1 · 装配', '间隙', '1.00–3.00 毫米', '2.10 毫米', '合格 / OK', '无划痕 · 目测', '操作员甲', '已校准',
            'IPQC 复核', '3.25 毫米', '不合格', '复核员乙', '偏宽', '签字人甲', formatDateTime(timestamp), '工序 2 · 调试',
            '抽检合格', '巡检员丙', '空载正常', '过程检验冻结', '让步放行 CON-1', '已批准', '工序 1 → 复测 2', '已更换', 'BP-11', '已隔离', '划伤', '送检']) {
            expect(overview.textContent).toContain(text);
        }
        expect(overview.textContent).not.toContain('旧签字人');
        await click(overview.querySelector('img[alt="间隙.jpg"]'));
        expect(container.querySelector('dialog[open][aria-label="检验照片大图"] img').getAttribute('src')).toBe(photoUrl);
        await click(button('关闭大图'));
        expect(overview.textContent).not.toContain('3.55 毫米');
        await click(button('查看历史轮次（1 轮）'));
        expect(overview.textContent).toContain('3.55 毫米');
        expect(overview.querySelector('img[alt="历史.jpg"]').parentElement.textContent).toContain('已失效');
        expect(overview.textContent).not.toContain('LOT-1');
        await click([...overview.querySelectorAll('button')].find((node) => node.textContent.includes('关键物料绑定与台架测试')));
        for (const text of ['定位环', 'LOT-1', '已解绑', 'RUN-3', '合格']) expect(overview.textContent).toContain(text);
        const reject = button('FQC 不合格 / 打回返工');
        expect(reject.textContent).toBe('FQC 不合格 / 打回返工');
        await click(reject);
        expect(field('返工工序').value).toBe('');
        await change(field('返工工序'), '1');
        await change(field('打回原因'), '整机铭牌不符');
        await click(button('确认打回返工'));
        expect(requests.find(({ method }) => method === 'POST')).toMatchObject({
            path: `${quality}/fqc/reject`, body: { unit_id: 12, target_step: 1, reason: '整机铭牌不符', recheck_scope: 'full_downstream' },
        });
    });

    it('终检打回只列出已完成的非包装工序，提交后关闭抽屉并刷新队列', async () => {
        const onChange = vi.fn();
        let rejected = false;
        mockApi(({ path }) => {
            if (path === `${quality}/fqc-queue`) return rejected ? [] : [{ card_id: 3, unit_id: 12, sn: 'SN-12', work_order_id: 7 }];
            if (path === `${base}/orders/7/traveler`) return {
                route: { fqc: ['核对铭牌'], steps: [{ number: 1, name: '装配' }, { number: 2 }, { number: 3, traveler: { pack_to_stock: true } }] },
                steps: [{ number: 1, state: 'completed' }, { number: 2, state: 'waiting' }, { number: 3, state: 'completed' }],
            };
            if (path === `${quality}/fqc/reject`) {
                rejected = true;
                return { rework_id: 5 };
            }
        });
        await mount(<FqcQueueTab onChange={onChange} />);
        await click(await waitFor(() => !button('签署 FQC 放行')?.disabled && button('签署 FQC 放行')));
        await click(button('FQC 不合格 / 打回返工'));
        expect([...field('返工工序').options].map((option) => option.value)).toEqual(['', '1']);
        await change(field('返工工序'), '1');
        expect(button('确认清单并进入签署').disabled).toBe(true);
        await change(field('打回原因'), '铭牌不符');
        await click(button('确认打回返工'));
        expect(requests.filter(({ method }) => method === 'POST')).toMatchObject([
            { path: `${quality}/fqc/reject`, body: { unit_id: 12, target_step: 1, reason: '铭牌不符', recheck_scope: 'full_downstream' } },
        ]);
        expect(onChange).toHaveBeenCalledTimes(1);
        await waitFor(() => !container.querySelector('dialog[open]'));
        expect(container.textContent).toContain('暂无待放行整机');
    });

    it('提交两个补发批次和安装工位后显示复检关闭操作', async () => {
        const path = `${quality}/bad-parts`;
        let row = { id: 8, case_no: 'BP-008', status: 'reissued', serial_unit_id: 11 };
        mockApi(({ path: requested, body }) => {
            if (requested === path) return [row];
            if (requested === `${path}/8/reinstall`) {
                expect(body).toEqual({ station_id: 3, replacement_source_mode: 'emergency_voucher', replacements: [
                    { replacement_identifier: 'LOT-A', quantity: '1' },
                    { replacement_identifier: 'LOT-B', quantity: '1' },
                ] });
                return row = { ...row, status: 'reinstalled', replacement_binding_ids: [41, 42] };
            }
            throw new Error(`意外请求 ${requested}`);
        });
        await mount(<BadPartClosedLoopTab />);
        await click(button('添加批次'));
        await change(field('安装工位 ID（留空使用本台工序认领工位）'), '3');
        await change(container.querySelector('[name="part-0"]'), 'LOT-A');
        await change(container.querySelector('[name="part-1"]'), 'LOT-B');
        await change(container.querySelector('[name="qty-0"]'), '1');
        await change(container.querySelector('[name="qty-1"]'), '1');
        await submit(container.querySelector('[name="part-0"]'));
        expect(button('复检关闭')).toBeTruthy();
    });

    it('自动填入唯一隔离库位，刷新后可扫码或改选其他库位并提交', async () => {
        const path = `${quality}/bad-parts`;
        let row = { id: 7, case_no: 'BP-007', status: 'registered' };
        const bins = [{ id: 1, code: 'Q-01', name: '待处理区', warehouse_code: 'RAW', warehouse_name: '原料仓' }];
        mockApi(({ path: requested, method, body }) => {
            if (requested === path && method === 'GET') {
                return Response.json({ ok: true, data: [row], meta: { last_page: 1, quarantine_bins: bins } });
            }
            if (requested === `${path}/7/quarantine-scan` && method === 'POST') {
                return row = { ...row, status: 'quarantined', quarantine_bin_code: body.bin_code };
            }
            throw new Error(`意外请求 ${method} ${requested}`);
        });
        await mount(<BadPartClosedLoopTab />);
        const picker = field('选择隔离库位');
        const scanner = field('待处理隔离库位');
        expect(picker.value).toBe('Q-01');
        expect(scanner.value).toBe('Q-01');
        await change(scanner, '');
        expect(scanner.value).toBe('');
        expect(picker.value).toBe('');
        await change(scanner, '  Q-01  ');
        expect(picker.value).toBe('Q-01');
        await change(picker, '');
        expect(scanner.value).toBe('');
        expect(picker.value).toBe('');
        await change(scanner, '   ');
        expect(scanner.checkValidity()).toBe(false);

        bins.push({ id: 2, code: 'Q-02', name: '待检区', warehouse_code: 'MIX', warehouse_name: '混合仓' });
        await click(button('刷新'));
        expect([...picker.options].map((option) => option.textContent)).toEqual([
            '请选择隔离库位', 'Q-01 · 待处理区 · 原料仓', 'Q-02 · 待检区 · 混合仓',
        ]);
        await change(scanner, 'Q-03');
        expect(scanner.value).toBe('Q-03');
        expect(picker.value).toBe('');
        await change(scanner, 'Q-01');
        expect(picker.value).toBe('Q-01');
        await change(picker, 'Q-02');
        expect(scanner.value).toBe('Q-02');
        await click(button('确认隔离入库'));
        expect(requests.filter(({ method }) => method === 'POST').map(({ path, body }) => [path, body])).toEqual([
            [`${path}/7/quarantine-scan`, { bin_code: 'Q-02' }],
        ]);
        expect(field('选择隔离库位')).toBeUndefined();
    });

    it('开箱坏件先显示补发入口，先报废仍可补发，撤销补发单并刷新后可再申请', async () => {
        const path = `${quality}/bad-parts`;
        const reissue = '发起紧急补发单（已处置待补料）';
        let row = { id: 7, case_no: 'BP-007', serial_unit_id: null, status: 'quarantined',
            quarantine_scanned_at: '2026-01-03T08:00:00Z', emergency_voucher_id: null };
        mockApi(({ path: requested, method, body }) => {
            if (requested === path && method === 'GET') return [row];
            if (requested === `${path}/7/dispose`) {
                return row = { ...row, status: 'closed', quarantine_disposition: body.disposition };
            }
            if (requested === `${path}/7/emergency-reissue`) {
                row = { ...row, status: 'reissue_requested', emergency_voucher_id: 30 };
                return { case: row, voucher: { id: 30, voucher_no: 'V-030' } };
            }
            throw new Error(`意外请求 ${method} ${requested}`);
        });
        await mount(<BadPartClosedLoopTab />);
        const actions = button('发起紧急补发单').compareDocumentPosition(button('确认隔离处置'));
        expect(actions & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        await change(field('隔离处置方式'), 'scrapped');
        await click(button('确认隔离处置'));
        expect(button('确认隔离处置')).toBeUndefined();
        expect(button(reissue).disabled).toBe(false);
        await click(button(reissue));
        expect(requests.filter(({ method }) => method === 'POST').map(({ path }) => path)).toEqual([
            `${path}/7/dispose`, `${path}/7/emergency-reissue`,
        ]);
        expect(container.querySelector('a[href="/warehouse/issues?voucher=30"]').textContent).toContain('V-030');
        expect(button(reissue)).toBeUndefined();
        expect(button('作废坏件单')).toBeUndefined();

        row = { ...row, status: 'closed', emergency_voucher_id: null };
        await click(button('刷新'));
        expect(container.querySelector('a[href="/warehouse/issues?voucher=30"]')).toBeNull();
        expect(button(reissue).disabled).toBe(false);
    });

    it('显示六步流程，隔离扫码成功后发起紧急补发', async () => {
        const path = `${quality}/bad-parts`;
        let row = { id: 7, case_no: 'BP-007', status: 'registered', serial_unit_id: 15, quantity: '2', defect_reason: '接口破损' };
        mockApi(({ path: requested, method, body }) => {
            if (requested === path && method === 'GET') return [row];
            if (requested === `${path}/7/quarantine-scan`) {
                expect(body).toEqual({ bin_code: 'Q-02' });
                row = { ...row, status: 'quarantined', quarantine_bin_code: body.bin_code };
                return row;
            }
            if (requested === `${path}/7/emergency-reissue`) {
                expect(body).toEqual({});
                row = { ...row, status: 'reissue_requested', emergency_voucher_id: 30 };
                return { case: row, voucher: { id: 30, voucher_no: 'V-030' } };
            }
            throw new Error(`意外请求 ${method} ${requested}`);
        });
        await mount(<BadPartClosedLoopTab />);
        const pipeline = container.querySelector('ol[aria-label="坏件闭环六步流程"]');
        expect([...pipeline.children].map((step) => step.querySelector('span:last-child').textContent)).toEqual([
            '坏件登记', '扫待处理隔离库位', '发起紧急补发单', '仓库发料/产线签收', '复装绑定新件', '复检关闭',
        ]);
        expect(pipeline.querySelector('[aria-current="step"]').textContent).toContain('扫待处理隔离库位');

        expect(field('选择隔离库位')).toBeUndefined();
        expect(container.textContent).toContain('当前组织尚未启用物料隔离库位，请先在仓储库位中配置。');
        await change(field('待处理隔离库位'), '  Q-02  ');
        await submit(field('待处理隔离库位'));
        expect(pipeline.querySelector('[aria-current="step"]').textContent).toContain('发起紧急补发单');
        await click(button('发起紧急补发单'));
        expect(pipeline.querySelector('[aria-current="step"]').textContent).toContain('仓库发料/产线签收');
        expect(container.querySelector('a[href="/warehouse/issues?voucher=30"]').textContent).toContain('V-030');
        expect(requests.filter((request) => request.method === 'POST').map((request) => request.path)).toEqual([
            `${path}/7/quarantine-scan`, `${path}/7/emergency-reissue`,
        ]);
    });

    it('走完 120 秒倒计时，过期拦截后重新获取挑战并提交个人凭据', async () => {
        vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
        vi.setSystemTime(new Date('2026-12-06T10:00:00Z'));
        const endpoint = `${quality}/fqc`;
        const payload = { unit_id: 22, checks: ['核对铭牌'] };
        const onVerified = vi.fn();
        let challenges = 0;
        let submitted = 0;
        mockApi(({ path, body }) => {
            if (path === `${endpoint}/signature`) {
                expect(body).toEqual(payload);
                return { challenge: `challenge-${++challenges}`, expires_at: new Date(Date.now() + 120_000).toISOString(), methods: ['password', 'pin'] };
            }
            if (path === endpoint) {
                submitted++;
                expect(body).toMatchObject({ ...payload, quality_challenge: 'challenge-2' });
                if (submitted === 1) {
                    expect(body).toMatchObject({ quality_method: 'password', quality_credential: 'wrong' });
                    return Response.json({ message: '验证失败', errors: { quality_credential: ['个人凭据核验未通过。'] } }, { status: 422 });
                }
                expect(body).toMatchObject({ quality_method: 'pin', quality_credential: '1234' });
                return { receipt: { verified: true, id: 'signed' } };
            }
            throw new Error(`意外请求 ${path}`);
        });

        await mount(<SecondaryAuthModal open title="终检放行" summary="SN FQC-22 · 核对铭牌" endpoint={endpoint}
            payload={payload} onClose={vi.fn()} onVerified={onVerified} />);
        const timer = () => container.querySelector('[role="timer"]').textContent;
        expect(timer()).toBe('剩余 120 秒');
        await change(field('个人密码'), 'wrong');
        await act(async () => vi.advanceTimersByTime(1_000));
        expect(timer()).toBe('剩余 119 秒');
        await act(async () => vi.advanceTimersByTime(119_000));
        expect(timer()).toBe('挑战已过期');
        expect(button('确认签署').disabled).toBe(true);
        expect(button('确认签署').title).toContain('重新获取签字挑战');
        await submit(field('个人密码'));
        expect(submitted).toBe(0);

        await click(button('重新获取挑战'));
        expect(timer()).toBe('剩余 120 秒');
        await change(field('个人密码'), 'wrong');
        await submit(field('个人密码'));
        expect(container.textContent).toContain('个人凭据核验未通过。');
        expect(container.textContent).toContain('SN FQC-22 · 核对铭牌');
        expect(challenges).toBe(2);
        await click(button('PIN'));
        await change(field('个人PIN'), '1234');
        await submit(field('个人PIN'));
        expect(onVerified).toHaveBeenCalledWith({ receipt: { verified: true, id: 'signed' } });
        expect(submitted).toBe(2);
    });

    it.each([
        ['仅上限', '', '0'], ['仅下限', '-1.5', ''], ['双限', '0', '0'], ['不限', '', ''],
    ])('新建和编辑 IQC 测量项目保留%s，空值传 null', async (_, min, max) => {
        const path = quality + '/iqc/plans';
        mockApi(({ method, body }) => method === 'GET' ? [] : { ...body, id: 81, version: 1 });
        await mount(<IqcTab />);
        await click(button('来料检验方案'));
        await click(await waitFor(() => button('新建方案')));
        await change(field('方案名称'), '来料尺寸');
        await click(button('添加项目'));
        await change(field('检验项目'), '偏差');
        await change(field('下限'), min);
        await change(field('上限'), max);
        await click(button('保存草稿'));
        const limits = { spec_min: min || null, spec_max: max || null };
        expect(requests.find(({ method }) => method === 'POST')).toMatchObject({
            path, body: { criteria: [{ name: '偏差', type: 'measurement', ...limits }] },
        });
        expect(field('下限').value).toBe(min);
        expect(field('上限').value).toBe(max);
        await change(field('检验项目'), '尺寸偏差');
        await click(button('保存草稿'));
        expect(requests.find(({ method }) => method === 'PUT')).toMatchObject({
            path: path + '/81', body: { criteria: [{ name: '尺寸偏差', ...limits }] },
        });
    });

    it('IQC 上限低于下限时显示项目序号并拦截保存，清空下限后允许仅上限', async () => {
        const path = quality + '/iqc/plans';
        const plan = { id: 81, name: '来料尺寸', criteria: [{ name: '尺寸', type: 'measurement', spec_min: '0', spec_max: '1' }] };
        mockApi(({ path: url, method, body }) => method === 'GET' ? (url === path ? [plan] : []) : { ...plan, ...body });
        await mount(<IqcTab />);
        await click(button('来料检验方案'));
        await click(await waitFor(() => button('编辑项目')));
        await change(field('上限'), '-1');
        await click(button('保存草稿'));
        expect(container.textContent).toContain('第 1 个检验项上限不能小于下限。');
        expect(requests.some(({ method }) => method === 'PUT')).toBe(false);
        await change(field('下限'), '');
        await click(button('保存草稿'));
        expect(requests.find(({ method }) => method === 'PUT').body.criteria[0]).toMatchObject({ spec_min: null, spec_max: '-1' });
    });

    it('根据闭区间规格和布尔检验值即时判定 OK / NG', async () => {
        const path = `${quality}/iqc`;
        const row = { id: 4, status: 'pending', lot_number: 'LOT-4', quantity_received: 20, material: { code: 'M-1', name: '安装片' } };
        const diameter = { id: 8, criterion_name: '孔径', criterion_type: 'measurement', required: true, unit: 'mm', spec_min: '4.0', spec_max: '6.0', is_passed: null };
        const surface = { id: 9, criterion_name: '外观', criterion_type: 'visual', required: true, is_passed: null };
        mockApi(({ path: requested, method, body }) => {
            if (requested === path) return [row];
            if (requested === `${path}/4`) return { ...row, results: [diameter, surface] };
            if (method === 'PATCH' && requested === `${path}/4/results/8`) {
                expect(body).toEqual({ value_numeric: 4 });
                return { ...diameter, is_passed: true, value_numeric: '4.0000' };
            }
            if (method === 'PATCH' && requested === `${path}/4/results/9`) {
                expect(body).toEqual({ value_boolean: false });
                return { ...surface, is_passed: false, value_boolean: false };
            }
            throw new Error(`意外请求 ${method} ${requested}`);
        });
        await mount(<IqcTab />);
        await click(button('打开检验'));
        const measure = field('孔径 实测值');
        const visual = field('外观 判定');
        expect(button('完成检验').disabled).toBe(true);
        expect(measure.form.textContent).toContain('规格 4.0 ～ 6.0 mm');
        await change(measure, '6.1');
        expect(measure.form.textContent).toContain('NG 不合格');
        await change(measure, '4');
        expect(measure.form.textContent).toContain('OK 合格');
        await submit(measure);
        await change(visual, 'false');
        expect(visual.form.textContent).toContain('NG 不合格');
        expect(button('完成检验').disabled).toBe(true);
        await submit(visual);
        expect(button('完成检验').disabled).toBe(false);
    });

    it('只有检验执行权限时可查看结果，没有处置和供应商退货入口', async () => {
        const row = { id: 4, status: 'fail', lot_number: 'LOT-R', results: [] };
        mockApi(({ path }) => path.endsWith('/iqc') ? [row] : row);
        await mount(<IqcTab can={(permission) => permission === 'inspections.perform'} />);
        await click(button('打开检验'));
        expect(button('提交处置')).toBeUndefined();
        expect(button('登记实物退货')).toBeUndefined();
        expect(button('来料检验方案')).toBeUndefined();
        expect(requests.some(({ path }) => path.endsWith('/receiving/receipts'))).toBe(false);
    });

    it('质量单一权限看得到返工阶段，不能执行操作员或 PMC 动作', async () => {
        mockApi(() => ['claim_rework', 'repair_rework'].map((guidance_stage, index) => ({
            id: index + 1, kind: 'ipqc', guidance_stage, serial: 'FG-' + index, order_id: 1, unit_id: index + 1,
        })));
        await mount(<HoldsReworkTab can={(permission) => permission === 'execution.quality'} />);
        for (const label of ['认领返工', '登记修复', '登记拆件', 'PMC 授权补投', '查看返工记录']) expect(button(label)).toBeUndefined();
        expect(container.textContent).toContain('等待操作员认领');
        expect(container.textContent).toContain('等待操作员登记修复');
        expect(requests.map(({ path }) => path)).toEqual([quality + '/holds']);
    });

    it('仅有过程质量权限也可上传 SIP 抽样照片和提交隔离处置', async () => {
        const path = `${quality}/iqc`;
        let row = { id: 4, status: 'pending', lot_number: 'LOT-SIP', results: [{ id: 8, required: true, is_passed: true,
            criterion_name: '外观', criterion_type: 'visual', value_boolean: true }],
        sample: { id: 9, required_qty: 2, accept_count: 0, reject_count: 1, photo_required: true } };
        vi.stubGlobal('URL', class extends URL {
            static createObjectURL() { return 'blob:http://localhost/sip'; }
            static revokeObjectURL() {}
        });
        mockApi(({ path: requested, body }) => {
            if (requested === path) return [row];
            if (requested === `${path}/4`) return row;
            if (requested === `${path}/4/sampling`) {
                expect(body.get('sampled_qty')).toBe('2');
                expect(body.get('photo').name).toBe('sample.png');
                return row.sample = { ...row.sample, recorded_at: '2026-12-10', sampled_qty: 2, defective_qty: 1, photo: { url: 'photo', sha256: 'abc123' } };
            }
            if (requested === `${path}/4/complete`) return row = { ...row, status: 'fail' };
            if (requested === `${path}/4/disposition`) {
                expect(body.disposition).toBe('quarantine');
                return row = { ...row, disposition: 'quarantine' };
            }
            if (requested.endsWith('/receiving/receipts')) return [];
            throw new Error(`意外请求 ${requested}`);
        });
        await mount(<IqcTab can={(permission) => permission === 'execution.quality'} />);
        await click(button('打开检验'));
        await change(field('不良数'), '1');
        await change(field('不良类别'), '外观');
        const photo = field('抽样照片');
        await act(async () => {
            Object.defineProperty(photo, 'files', { value: [new File(['test'], 'sample.png', { type: 'image/png' })] });
            photo.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await submit(photo);
        expect(container.querySelector('img[alt="已上传抽样照片"]').getAttribute('src')).toBe(path + '/4/sampling/photo?v=abc123');
        await click(button('完成检验'));
        await change(field('检验处置'), 'quarantine');
        await submit(field('检验处置'));
        expect(requests.some(({ path }) => path === `${quality}/iqc/4/disposition`)).toBe(true);
    });

    it.each(['process_inspection', 'ipqc'])('%s 标准解冻省略让步参数，受控让步须提交审批单号', async (kind) => {
        const holds = [{ id: 19, card_id: 7, kind, step_no: 10, reason: '压降临界值' }];
        let sentPayload = null;
        mockApi(({ path, body }) => {
            if (path === `${quality}/holds`) return holds;
            if (path === `${quality}/holds/clear/signature`) {
                sentPayload = body;
                return signatureChallenge();
            }
            return {};
        });
        await mount(<HoldsReworkTab />);
        await waitFor(() => button('解冻'));
        await click(button('解冻'));
        const modal = container.querySelector('dialog[open]');
        const select = modal.querySelector('select[name="disposition"]');
        expect(select).toBeTruthy();
        await change(field('整机 SN / PSN'), 'SN-CDU-19');
        await change(field('解冻原因'), '复核合格');
        await submit(field('解冻原因'));
        expect(sentPayload).toEqual({ hold_id: 19, serial: 'SN-CDU-19', reason: '复核合格' });
        await fillAndSubmit('个人PIN', '1234');

        await click(button('解冻'));
        const modal2 = container.querySelector('dialog[open]');
        await change(modal2.querySelector('select[name="disposition"]'), 'concession');
        await waitFor(() => field('让步审批单号'));
        await change(field('整机 SN / PSN'), 'SN-CDU-19');
        await change(field('让步审批单号'), 'MRB-2026-09');
        await change(field('解冻原因'), '研发签批让步');
        await submit(field('解冻原因'));
        expect(sentPayload).toEqual({
            hold_id: 19, serial: 'SN-CDU-19', disposition: 'concession', concession_ref: 'MRB-2026-09', reason: '研发签批让步',
        });
    });

    it('按冻结指引返工、认领、修复、复检后签字解冻，仅认领时需要回扫整机', async () => {
        const station = { id: 18, code: 'W18', name: '装配工位' };
        const hold = {
            id: 19, kind: 'process_inspection', step_no: 10, step_name: '装配', reason: '压降超差',
            order_id: 7, order_no: 'WO-07', unit_id: 12, serial: 'SN-12',
            route_steps: [{ number: 5, name: '准备' }, { number: 10, name: '装配' }],
            guidance_text: '请先处理压降超差', station_choices: [station],
        };
        let stage = 'open_rework';
        mockApi(({ path }) => {
            if (path === `${quality}/holds`) return [{ ...hold, guidance_stage: stage }];
            if (path === `${quality}/rework`) stage = 'claim_rework';
            if (path === `${quality}/rework/claim`) {
                stage = 'repair_rework';
                hold.station_choices = [{ id: 11, code: 'W11', name: '备用工位' }, station];
                hold.claimed_station_id = station.id;
            }
            if (path === `${quality}/rework/repair`) stage = 'awaiting_reinspection';
            if (path === `${quality}/holds/clear/signature`) return signatureChallenge();
            if (path === `${quality}/holds/clear`) stage = 'cleared';
            return {};
        });
        await mount(<HoldsReworkTab />);
        expect(container.querySelector('a[href="/orders/7?unit_id=12"]').textContent).toBe('SN-12');
        expect(container.textContent).toContain('检验 NG · 工序 10 装配');
        expect(container.textContent).toContain(hold.guidance_text);
        expect(button('解冻')).toBeUndefined();
        expect(button('让步放行')).toBeUndefined();
        expect(button('授权复测')).toBeUndefined();
        await click(button('发起返工'));
        expect(container.querySelector('dialog[open]').textContent).toContain('SN-12 · WO-07');
        expect(field('整机 SN / PSN')).toBeFalsy();
        for (const label of ['返工工序', '复测工序']) {
            expect(field(label).tagName).toBe('SELECT');
            expect(field(label).value).toBe('10');
            expect(field(label).selectedOptions[0].textContent).toBe('工序 10 · 装配');
        }
        await fillAndSubmit('原因 / 说明', '更换密封件');

        await click(button('认领返工'));
        expect(field('整机 SN / PSN')).toBeFalsy();
        expect(field('实际工位 ID')).toBeFalsy();
        expect(field('实际工位').tagName).toBe('SELECT');
        expect(field('实际工位').value).toBe('18');
        expect(field('实际工位').selectedOptions[0].textContent).toBe('W18 · 装配工位');
        await fillAndSubmit('回扫本台 SN / PSN', 'PSN-12');

        await click(button('登记修复'));
        expect(field('回扫本台 SN / PSN')).toBeFalsy();
        expect(field('整机 SN / PSN')).toBeFalsy();
        expect(field('实际工位').value).toBe('18');
        await fillAndSubmit('修复与换件说明', '已更换密封圈');

        expect(container.querySelector('a.mes-button').getAttribute('href')).toBe('/orders/7?unit_id=12');
        expect(container.textContent).toContain('去工位流转卡');
        expect(button('签字解冻')).toBeUndefined();
        expect(button('解冻')).toBeUndefined();
        expect(button('授权复测')).toBeUndefined();
        stage = 'ready_to_clear';
        await click(button('刷新状态'));
        await click(button('签字解冻'));
        expect(field('处置方式')).toBeFalsy();
        expect(field('整机 SN / PSN')).toBeFalsy();
        await fillAndSubmit('解冻原因', '复检通过');
        await fillAndSubmit('个人PIN', '1234');
        const clear = { hold_id: 19, serial: 'SN-12', reason: '复检通过' };
        expect(requests.filter(({ method }) => method === 'POST')).toMatchObject([
            { path: `${quality}/rework`, body: { serial: 'SN-12', step: 10, test_step: 10, reason: '更换密封件', recheck_scope: 'full_downstream' } },
            { path: `${quality}/rework/claim`, body: { serial: 'SN-12', station_id: 18, scanned_unit: 'PSN-12' } },
            { path: `${quality}/rework/repair`, body: { serial: 'SN-12', station_id: 18, reason: '已更换密封圈' } },
            { path: `${quality}/holds/clear/signature`, body: clear },
            { path: `${quality}/holds/clear`, body: { ...clear, quality_challenge: 'ch-1' } },
        ]);
    });

    it('待返工时让步放行锁定处置方式，带入本台条码及审批单号', async () => {
        mockApi(({ path }) => path === `${quality}/holds` ? [{
            id: 23, kind: 'ipqc', step_no: 5, serial: 'PSN-12', order_id: 7, unit_id: 12,
            guidance_stage: 'open_rework', allow_concession: true,
        }] : signatureChallenge());
        await mount(<HoldsReworkTab />);
        expect(button('解冻')).toBeUndefined();
        await click(button('让步放行'));
        expect(field('处置方式')).toBeFalsy();
        expect(field('整机 SN / PSN')).toBeFalsy();
        expect(field('让步审批单号').required).toBe(true);
        await change(field('让步审批单号'), 'MRB-23');
        await fillAndSubmit('解冻原因', '已获批准');
        expect(requests.at(-1).body).toEqual({
            hold_id: 23, serial: 'PSN-12', reason: '已获批准', disposition: 'concession', concession_ref: 'MRB-23',
        });
    });

    it('仅对有待复核失败报告的测试冻结开放授权复测，并带入报告对应工序', async () => {
        const hold = { id: 24, kind: 'test', guidance_stage: 'authorize_retest', order_id: 7, unit_id: 12, serial: 'SN-12', step_no: 8 };
        const report = { id: 41, step: 8 };
        mockApi(({ path }) => path === `${quality}/holds` ? [
            { ...hold, id: 21, kind: 'process_inspection', guidance_stage: 'open_rework' },
            { ...hold, id: 22, failed_report: null },
            { ...hold, id: 23, failed_report: { ...report, reviewed_at: '2026-12-01' } },
            { ...hold, failed_report: report },
        ] : signatureChallenge());
        await mount(<HoldsReworkTab />);
        const rows = [...container.querySelectorAll('table[aria-label="活动冻结"] tbody tr')];
        expect(rows.map((row) => row.textContent.includes('授权复测'))).toEqual([false, false, false, true]);
        await click(button('授权复测'));
        expect(field('整机 SN / PSN')).toBeFalsy();
        expect(field('失败测试工序号')).toBeFalsy();
        expect(field('失败测试报告 ID')).toBeFalsy();
        expect(field('失败测试报告').selectedOptions[0].textContent).toBe('工序 8 · 报告 #41');
        await fillAndSubmit('原因 / 说明', '复核测试条件');
        expect(requests.at(-1)).toMatchObject({
            path: `${quality}/rework/authorize-retest/signature`,
            body: { serial: 'SN-12', step: 8, report_id: 41, reason: '复核测试条件' },
        });
    });

    it('按查到的整机状态展示下一步操作，切换失败报告时一起切换工序', async () => {
        let work = { id: 30, status: 'open', target_step: 1, test_step: 2 };
        mockApi(({ path }) => {
            if (path === `${quality}/holds`) return [];
            if (path === `${base}/trace/search`) return { unit: { id: 12, psn: 'PSN-12', order_id: 7, status: 'blocked' } };
            if (path === `${base}/orders/7/traveler`) return {
                order: { order_no: 'WO-07' }, reworks: work ? [work] : [],
                steps: [{ number: 1, station_choices: [18] }], workstations: [{ id: 18, code: 'W18', name: '装配' }],
                test_reports: [
                    { step: 2, reports: [{ id: 32, failure_hold_id: 7 }, { id: 33, failure_hold_id: 8, reviewed_at: '2026-12-01' }] },
                    { step: 4, reports: [{ id: 65, failure_hold_id: 9 }, { id: 66, failure_hold_id: null }] },
                ],
            };
            if (path === `${quality}/rework/claim`) work = { ...work, status: 'claimed' };
            if (path.endsWith('/signature')) return signatureChallenge();
            return {};
        });
        await mount(<HoldsReworkTab />);
        await fillAndSubmit('查询整机 SN / PSN', 'PSN-12');
        expect(button('发起返工')).toBeUndefined();
        expect(button('授权复测')).toBeUndefined();
        await click(button('认领返工'));
        expect(field('实际工位').selectedOptions[0].textContent).toBe('W18 · 装配');
        await fillAndSubmit('回扫本台 SN / PSN', 'PSN-12');
        expect(button('登记修复')).toBeTruthy();
        expect(button('认领返工')).toBeUndefined();
        work = null;
        await change(field('查询整机 SN / PSN'), 'PSN-13');
        expect(button('登记修复')).toBeUndefined();
        await change(field('查询整机 SN / PSN'), 'PSN-12');
        await click(button('查看返工记录'));
        await click(button('授权复测'));
        expect([...field('失败测试报告').options].map((option) => option.value)).toEqual(['32', '65']);
        await change(field('失败测试报告'), '65');
        await fillAndSubmit('原因 / 说明', '确认复测');
        expect(requests.at(-1).body).toEqual({ serial: 'PSN-12', step: 4, report_id: 65, reason: '确认复测' });
    });

    it('从整机报废、补投到部件回收放行，全程使用当前工单、绑定和库位', async () => {
        let unit = { id: 12, order_id: 7, sn: 'SN-12', status: 'in_production' };
        let recovery = null;
        const bins = [{ code: 'A-01', name: '可用区', warehouse_name: '原料仓' }];
        mockApi(({ path, body }) => {
            if (path === `${quality}/holds`) return Response.json({ ok: true, data: [], meta: { last_page: 1, recovery_bins: bins } });
            if (path === `${base}/trace/search`) return { unit };
            if (path === `${base}/orders/7/traveler`) return {
                order: { order_no: 'WO-07' }, materials: [
                    { id: 51, identifier: 'PART-51', material: { code: 'M-1', name: '阀体' }, recovery, unbound_at: recovery?.removed_at },
                    { id: 52, identifier: 'PART-52', unbound_at: '2026-12-01' },
                ],
            };
            if (path === `${quality}/scrap`) {
                unit = { ...unit, status: 'scrapped' };
                return { unit, order_id: unit.order_id };
            }
            if (path === `${quality}/salvage`) {
                recovery = body.part ? { ...recovery, removed_at: '2026-12-02' } : { id: 81, approved_at: '2026-12-01' };
                return recovery;
            }
            if (path.endsWith('/signature')) return signatureChallenge();
            if (path === `${quality}/salvage/51/release`) {
                recovery = { ...recovery, decided_at: '2026-12-03', decision: 'released', recovered_lot_id: 3 };
                return recovery;
            }
            return {};
        });
        await mount(<HoldsReworkTab />);
        expect(button('批准拆件回收')).toBeUndefined();
        expect(button('登记拆件')).toBeUndefined();
        expect(button('查看返工记录').title).toContain('扫描或输入整机');
        await fillAndSubmit('查询整机 SN / PSN', 'SN-12');
        expect(button('PMC 授权补投').disabled).toBe(true);
        await click(button('登记整机报废'));
        expect(field('工单 ID')).toBeFalsy();
        expect(field('整机 SN / PSN')).toBeFalsy();
        expect(container.querySelector('dialog[open]').textContent).toContain('SN-12 · WO-07');
        await change(field('企业报废批准编号'), 'SCR-07');
        await change(field('企业批准人'), '审批员');
        await change(field('批准日期'), '2026-12-01');
        await fillAndSubmit('原因 / 说明', '整机损坏');
        expect(button('登记整机报废').disabled).toBe(true);
        expect(button('登记整机报废').title).toContain('已报废');
        expect(button('发起返工')).toBeUndefined();
        await click(button('PMC 授权补投'));
        expect(field('工单 ID')).toBeFalsy();
        expect(field('整机 SN / PSN')).toBeFalsy();
        await click(container.querySelector('dialog[open] button[type="submit"]'));

        const table = container.querySelector('table[aria-label="报废整机部件"]');
        expect(table.querySelectorAll('tbody button')).toHaveLength(1);
        await click(button('批准拆件回收'));
        expect(field('部件绑定 ID')).toBeFalsy();
        await fillAndSubmit('原因 / 说明', '允许拆件');
        await click(button('登记拆件'));
        expect(container.querySelector('dialog[open]').textContent).toContain('M-1 阀体 · PART-51');
        expect(field('部件绑定 ID')).toBeFalsy();
        await change(field('回扫拆下件条码'), 'PART-51');
        await fillAndSubmit('原因 / 说明', '拆件完成');
        expect(button('质量拒收')).toBeTruthy();
        await click(button('质量放行'));
        expect(field('部件绑定 ID')).toBeFalsy();
        expect(field('可用物料库位').tagName).toBe('SELECT');
        await change(field('可用物料库位'), 'A-01');
        expect(field('可用物料库位').selectedOptions[0].textContent).toBe('A-01 · 可用区（原料仓）');
        await fillAndSubmit('原因 / 说明', '检验合格');
        await fillAndSubmit('个人PIN', '1234');
        expect(container.textContent).toContain('已放行 REC-81');
        expect(button('质量放行')).toBeUndefined();
        expect(button('质量拒收')).toBeUndefined();
        expect(requests.filter(({ method }) => method === 'POST')).toMatchObject([
            { path: `${quality}/scrap`, body: { serial: 'SN-12', order_id: 7, approval_reference: 'SCR-07' } },
            { path: `${quality}/scrap/replacement`, body: { serial: 'SN-12', order_id: 7 } },
            { path: `${quality}/salvage`, body: { binding_id: 51, reason: '允许拆件' } },
            { path: `${quality}/salvage`, body: { binding_id: 51, part: 'PART-51', reason: '拆件完成' } },
            { path: `${quality}/salvage/51/release/signature`, body: { location: 'A-01', reason: '检验合格' } },
            { path: `${quality}/salvage/51/release`, body: { location: 'A-01', quality_challenge: 'ch-1' } },
        ]);
    });

    it('无候选库位时可扫库位，选择质量拒收后无需库位且不再开放操作', async () => {
        const recovery = { id: 81, removed_at: '2026-12-02' };
        mockApi(({ path }) => {
            if (path === `${quality}/holds`) return [];
            if (path === `${base}/trace/search`) return { unit: { id: 12, order_id: 7, sn: 'SN-12', status: 'scrapped' } };
            if (path === `${base}/orders/7/traveler`) return { materials: [{ id: 51, identifier: 'PART-51', unbound_at: recovery.removed_at, recovery }] };
            if (path === `${quality}/salvage/51/reject/signature`) return signatureChallenge();
            if (path === `${quality}/salvage/51/reject`) {
                recovery.decision = 'rejected';
                recovery.decided_at = '2026-12-03';
            }
            return recovery;
        });
        await mount(<HoldsReworkTab />);
        await fillAndSubmit('查询整机 SN / PSN', 'SN-12');
        await click(button('质量放行'));
        expect(field('可用物料库位').classList.contains('mes-input--scanner')).toBe(true);
        await click(container.querySelector('dialog[open] button[aria-label="关闭"]'));
        await click(button('质量拒收'));
        expect(field('可用物料库位')).toBeFalsy();
        await fillAndSubmit('原因 / 说明', '阀体开裂');
        expect(requests.at(-1).body).toEqual({ reason: '阀体开裂' });
        await fillAndSubmit('个人PIN', '1234');
        expect(container.textContent).toContain('已拒收');
        expect(button('质量放行')).toBeUndefined();
        expect(button('质量拒收')).toBeUndefined();
    });

    it('未查询整机时补投只需扫描整机条码，由服务端解析工单', async () => {
        mockApi(({ path }) => path === `${quality}/holds` ? [] : {});
        await mount(<HoldsReworkTab />);
        await click(button('PMC 授权补投'));
        expect(field('工单 ID')).toBeFalsy();
        await fillAndSubmit('整机 SN / PSN', 'PSN-012');
        expect(requests.find(({ method }) => method === 'POST').body).toEqual({ serial: 'PSN-012' });
    });

    it('追查批次先精确查询，仅在未找到时检索候选物料，按所选批次加载影响范围', async () => {
        const label = '物料批次号 / 物料关键词';
        const path = `${quality}/holds/impact`;
        const lots = [
            { id: 7, lot_number: 'LOT-7', material: { code: 'M-1', name: '阀体' }, is_stopped: false },
            { id: 8, lot_number: 'LOT-8', material: { code: 'M-1', name: '阀体' }, is_stopped: true },
        ];
        mockApi(({ path: requested, query }) => {
            if (requested === `${quality}/holds`) return [];
            if (requested !== path) throw new Error(`意外请求 ${requested}`);
            if (query.get('lot_number') === 'LOT-7') return { lot: lots[0], affected_units: [] };
            if (query.get('lot_number') === '阀体 + 1') return Response.json({ message: '未找到批次' }, { status: 404 });
            if (query.has('q')) return { lots };
            if (query.get('lot_id') === '8') return { lot: lots[1], active_stop: { id: 3 }, truncated: true, affected_units: [{ id: 12, sn: 'SN-12', status: 'shipped', order_id: 77, order_no: 'WO-77' }] };
            return Response.json({ message: '无权访问' }, { status: 403 });
        });
        await mount(<HoldsReworkTab />);
        await click(button('批次停用与影响范围追查'));
        expect(field('物料批次 ID')).toBeFalsy();
        expect(field(label).type).toBe('text');
        expect(field(label).placeholder).toBe('扫描批次号 LOT-... 或输入物料编码搜索');
        await fillAndSubmit(label, 'LOT-7');
        expect(button('停用批次')).toBeTruthy();
        await fillAndSubmit(label, '阀体 + 1');
        expect(button('LOT-7 · M-1 阀体 · 正常')).toBeTruthy();
        await click(button('LOT-8 · M-1 阀体 · 已停用'));
        expect(container.textContent).toContain('SN-12');
        expect(button('解冻批次')).toBeTruthy();
        expect(container.textContent).toContain('当前仅显示部分整机');
        expect(container.querySelector('a[href="/orders/77?unit_id=12"]').textContent).toBe('WO-77');
        await fillAndSubmit(label, 'LOT-9');
        expect(container.textContent).toContain('无权访问');
        expect(button('解冻批次')).toBeUndefined();
        expect(requests.filter((request) => request.path === path).map(({ query }) => Object.fromEntries(query))).toEqual([
            { lot_number: 'LOT-7' }, { lot_number: '阀体 + 1' }, { q: '阀体 + 1' }, { lot_id: '8' }, { lot_number: 'LOT-9' },
        ]);
    });
});

describe('同屏装车与发运', () => {
    it('清单扫码与物理回扫同帧连续提交时按顺序处理，队列清空前不能发运', async () => {
        const path = `${shipping}/shipments`;
        const ids = ['BOX-1', 'BOX-2'];
        const shipment = {
            id: 6, shipment_no: 'SHIP-6', status: 'planned', totals: { expected: 2, loaded: 0 },
            items: ids.map((identifier, id) => ({ id: id + 1, unit_type: 'carton', identifier, unit_count: 1 })),
        };
        const manifest = [];
        const scanned = [];
        let finish;
        vi.stubGlobal('fetch', vi.fn(async (url, options) => {
            const { pathname, searchParams } = new URL(url, location.origin);
            const ok = (data) => Response.json({ data });
            if (pathname.endsWith('/dispatch-scan')) {
                const identifier = searchParams.get('barcode');
                manifest.push(identifier);
                return ok({ identifier, unit_type: 'carton', rows: [
                    { serial: 'SN-' + identifier, choices: [{ order_no: 'SO-1', line_no: '1', remaining_qty: 3 }] },
                ] });
            }
            if (pathname === path && !options.method) return ok([]);
            if (pathname === path) {
                const body = JSON.parse(options.body);
                expect(body.rows.map((row) => row.serial)).toEqual(['SN-BOX-1', 'SN-BOX-2']);
                return ok(shipment);
            }
            if (pathname.endsWith('/scan')) {
                const { code } = JSON.parse(options.body);
                scanned.push(code);
                const id = scanned.length;
                if (id === 1) await new Promise((resolve) => { finish = resolve; });
                return ok({ status: 'loading', totals: { loaded: id, expected: 2 },
                    scan: { id, scanned_code: code, result: 'loaded' },
                    item: { id, loaded_at: '2026-01-03T08:00:00Z' } });
            }
            return ok(shipment);
        }));
        async function burst(label) {
            const input = field(label);
            await act(async () => {
                for (const code of ids) {
                    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, code);
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                    input.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                }
            });
        }
        await mount(<ShippingPage />);
        expect(button('加入清单').title).toContain('输入或扫描');
        expect(button('创建装车单').title).toContain('加入清单');
        await burst('清单扫描');
        expect(manifest).toEqual(ids);
        await click(button('创建装车单'));
        expect(button('确认装车并发运过账').title).toContain('完成全部容器回扫装车');
        await burst('物理容器回扫');
        expect(scanned).toEqual(ids.slice(0, 1));
        expect(field('物理容器回扫').disabled).toBe(false);
        expect(button('确认装车并发运过账').disabled).toBe(true);
        await act(async () => finish());
        expect(scanned).toEqual(ids);
        expect(container.textContent).toContain('已扫 2 / 总 2 容器');
        expect(button('确认装车并发运过账').disabled).toBe(false);
        expect(button('确认装车并发运过账').title).toBe('');
    });

    it.each([
        ['Pallet P-12 carries 2 held unit(s).', '托盘 P-12 有 2 台处于冻结状态。'],
        ['CT-9 loaded.', 'CT-9 已装车。'],
        ['CT-9 is not on this shipment.', 'CT-9 不在本发运单上。'],
        ['The correction was already rejected.', '该更正申请已被驳回。'],
        ['Provide a single list of staffing rows.', '请将所有人员配置明细合并为一个列表提交。'],
        ['This idempotency key was used for different input.', '该幂等标识已用于其他提交内容，请刷新后重试。'],
    ])('历史记录及接口消息中文化 %s', (source, result) => {
        expect(translateErrorMessage(source)).toBe(result);
    });

    it('重试建单时只在物流内容变化后更新单号，未填写的选填项不提交', async () => {
        const path = `${shipping}/shipments`;
        mockApi(({ path: requested, method }) => {
            if (requested === `${shipping}/dispatch-scan`) return {
                unit_type: 'carton', identifier: 'BOX-7',
                rows: [{ serial: 'SN-7', choices: [{ order_no: 'SO-7', line_no: '10', remaining_qty: 1 }] }],
            };
            if (requested === path && method === 'GET') return [];
            if (requested === path && method === 'POST') return Response.json({ message: '请稍后重试' }, { status: 503 });
            throw new Error(`意外请求 ${method} ${requested}`);
        });
        await mount(<ShippingPage />);
        await fillAndSubmit('清单扫描', 'BOX-7');
        await click(button('创建装车单'));
        await change(field('发运备注'), '  ');
        await click(button('创建装车单'));
        await change(field('发运备注'), '  交接时清点  ');
        await click(button('创建装车单'));
        const payloads = requests.filter(({ method }) => method === 'POST').map(({ body }) => body);
        expect(payloads[0]).toEqual({ shipment_no: expect.stringMatching(/^MES-/), sales_order: 'SO-7', rows: [{ serial: 'SN-7', line: '10' }] });
        expect(payloads[1]).toEqual(payloads[0]);
        expect(payloads[2].shipment_no).not.toBe(payloads[0].shipment_no);
        expect(payloads[2].notes).toBe('交接时清点');
    });

    it('切换至已取消装车单会清除编辑中的物流草稿并隐藏编辑入口', async () => {
        const path = `${shipping}/shipments`;
        const rows = [
            { id: 1, shipment_no: 'SHIP-1', status: 'planned', driver_name: '司机甲' },
            { id: 2, shipment_no: 'SHIP-2', status: 'cancelled', driver_name: '司机乙' },
        ];
        mockApi(({ path: requested }) => requested === path ? rows : rows.find(({ id }) => requested === `${path}/${id}`));
        await mount(<ShippingPage />);
        const openShipment = (number) => click([...container.querySelectorAll('button')].find((node) => node.textContent.includes(number)));
        await openShipment('SHIP-1');
        await click(button('编辑物流信息'));
        await change(field('司机姓名'), '未提交的司机');
        await openShipment('SHIP-2');
        expect(button('编辑物流信息')).toBeUndefined();
        expect(field('司机姓名')).toBeFalsy();
        expect(container.querySelector('dd')?.closest('dl').textContent).toContain('司机乙');
        await openShipment('SHIP-1');
        await click(button('编辑物流信息'));
        expect(field('司机姓名').value).toBe('司机甲');
        await click(button('取消编辑'));
        expect(requests.every(({ method }) => method === 'GET')).toBe(true);
    });

    it('建单填写物流，发运确认后仍可编辑、清空字段和按车牌搜索，并保留回扫与出库记录', async () => {
        const path = `${shipping}/shipments`;
        const logistics = {
            transport_mode: 'dedicated', carrier: '示例物流', vehicle_no: '鲁Y 12345', driver_name: '张师傅',
            driver_phone: '000-1234567', erp_outbound_no: 'ERP-01', notes: '轻放',
        };
        const timestamp = '2026-12-06T10:01:01Z';
        let shipment;
        let rejectEdit = true;
        mockApi(({ path: requested, method, body }) => {
            if (requested === `${shipping}/dispatch-scan`) return {
                unit_type: 'carton', identifier: 'BOX-8',
                rows: [{ serial: 'SN-8', choices: [{ order_no: 'SO-8', line_no: '10', remaining_qty: 1 }] }],
            };
            if (requested === path && method === 'GET') return shipment ? [shipment] : [];
            if (requested === path && method === 'POST') {
                shipment = { ...body, id: 8, status: 'planned', totals: { expected: 1, loaded: 0 },
                    items: [{ id: 4, identifier: 'BOX-8', unit_type: 'carton', unit_count: 1 }] };
                return shipment;
            }
            if (requested === `${path}/8`) return { ...shipment, recent_scans: [] };
            if (requested === `${path}/8/scan`) {
                const item = { ...shipment.items[0], loaded_at: timestamp };
                shipment = { ...shipment, items: [item], status: 'loading', totals: { expected: 1, loaded: 1 } };
                return { status: shipment.status, totals: shipment.totals, item,
                    scan: { id: 5, scanned_code: body.code, scanned_at: timestamp, result: 'loaded' } };
            }
            if (requested === `${path}/8/confirm`) {
                shipment = { ...shipment, status: 'confirmed', confirmed_at: timestamp };
                return { shipment, issue_documents: [{ document_no: 'PI-8', posted_at: timestamp }] };
            }
            if (requested === `${path}/8/logistics` && method === 'PATCH') {
                if (rejectEdit) return Response.json({ message: '请核对车牌号' }, { status: 422 });
                shipment = { ...shipment, ...body };
                return shipment;
            }
            throw new Error(`意外请求 ${method} ${requested}`);
        });
        await mount(<ShippingPage />);
        await fillAndSubmit('清单扫描', 'BOX-8');
        const labels = ['运输方式', '承运商', '车牌号', '司机姓名', '司机联系方式', 'ERP 出库单号', '发运备注'];
        for (const [index, value] of Object.values(logistics).entries()) {
            await change(field(labels[index]), index === 0 ? value : ` ${value} `);
        }
        await click(button('创建装车单'));
        expect(requests.find((request) => request.path === path && request.method === 'POST').body).toEqual({
            shipment_no: expect.stringMatching(/^MES-/), sales_order: 'SO-8', rows: [{ serial: 'SN-8', line: '10' }], ...logistics,
        });
        await fillAndSubmit('物理容器回扫', 'BOX-8');
        await click(button('确认装车并发运过账'));
        expect(container.textContent).toContain('装车已确认，发运已过账');
        expect(container.textContent).toContain('专车 · 车牌 鲁Y 12345 · 司机 张师傅 · ERP出库 ERP-01');
        await click(button('编辑物流信息'));
        expect(labels.map((label) => field(label).value)).toEqual(Object.values(logistics));
        await change(field('车牌号'), '  鲁Y 67890  ');
        await change(field('发运备注'), '  ');
        await click(button('保存物流信息'));
        expect(container.textContent).toContain('请核对车牌号');
        rejectEdit = false;
        await click(button('保存物流信息'));
        expect(requests.filter(({ method }) => method === 'PATCH').at(-1)).toMatchObject({
            path: `${path}/8/logistics`, body: { ...logistics, vehicle_no: '鲁Y 67890', notes: null },
        });
        expect(container.textContent).toContain('物流信息已保存。');
        expect(container.textContent).toContain('成品出库单 PI-8');
        expect(container.querySelector('table[aria-label="回扫记录"]').textContent).toContain('BOX-8');
        const search = field('搜索发运单 / 车牌 / 司机 / ERP 出库单');
        expect(requests.filter((request) => request.path === path).some(({ query }) => query.has('q'))).toBe(false);
        vi.useFakeTimers();
        await change(search, ' 鲁Y ');
        await change(search, ' 鲁Y 67890 ');
        expect(requests.filter((request) => request.path === path).some(({ query }) => query.has('q'))).toBe(false);
        await act(async () => vi.advanceTimersByTimeAsync(310));
        expect(requests.at(-1).path).toBe(path);
        expect(requests.at(-1).query.get('q')).toBe('鲁Y 67890');
        expect(container.textContent).toContain('专车 · 车牌 鲁Y 67890');
        await change(field('筛选运输方式'), 'dedicated');
        expect(requests.at(-1).query.get('transport_mode')).toBe('dedicated');
        await change(search, '');
        await act(async () => vi.advanceTimersByTimeAsync(310));
        expect(requests.at(-1).query.has('q')).toBe(false);
    });

    it('从创建清单到回扫装车，只在所有容器均回扫后允许发运过账', async () => {
        const path = `${shipping}/shipments`;
        let shipment;
        let scanId = 0;
        const scans = [];
        mockApi(({ path: requested, query, body, method }) => {
            if (requested === `${shipping}/dispatch-scan`) {
                const first = query.get('barcode') === 'BOX-001';
                return {
                    unit_type: first ? 'pallet' : 'carton', identifier: first ? 'PAL-001' : 'BOX-002',
                    rows: [{ serial: first ? 'SN-1' : 'SN-2', choices: [{ order_no: 'SO-1', line_no: '10', customer_code: 'CUSTOMER', remaining_qty: 4 }] }],
                };
            }
            if (requested === path && method === 'GET') return shipment ? [shipment] : [];
            if (requested === path && method === 'POST') {
                expect(body).toMatchObject({ sales_order: 'SO-1', rows: [{ serial: 'SN-1', line: '10' }, { serial: 'SN-2', line: '10' }] });
                shipment = { id: 31, shipment_no: 'SHIP-31', sales_order: 'SO-1', status: 'planned', totals: { expected: 2, loaded: 0, missing: 2 },
                    items: [{ id: 1, identifier: 'PAL-001', unit_type: 'pallet', loaded_at: null, unit_count: 1 },
                        { id: 2, identifier: 'BOX-002', unit_type: 'carton', loaded_at: null, unit_count: 1 }] };
                return shipment;
            }
            if (requested === `${path}/31`) return { ...shipment, recent_scans: scans };
            if (requested === `${path}/31/scan`) {
                const item = shipment.items.find((row) => row.identifier === body.code);
                const duplicate = Boolean(item.loaded_at);
                const timestamp = '2026-12-06T10:00:30Z';
                const scan = { id: ++scanId, scanned_code: body.code, result: duplicate ? 'duplicate' : 'loaded', scanned_at: timestamp, user_id: 1 };
                const scanned = { ...item, loaded_at: timestamp, loaded_by_id: 1 };
                scans.unshift(scan);
                const items = shipment.items.map((row) => row.id === scanned.id ? scanned : row);
                const count = items.filter((row) => row.loaded_at).length;
                shipment = { ...shipment, items, status: 'loading', totals: { expected: 2, loaded: count, missing: 2 - count } };
                return { scan, item: scanned, status: shipment.status, totals: shipment.totals };
            }
            if (requested === `${path}/31/confirm`) {
                expect(shipment.totals.missing).toBe(0);
                const issue_documents = [{ document_no: 'PI-81', posted_at: '2026-12-06T10:01:01Z' }];
                shipment = { ...shipment, status: 'confirmed', confirmed_at: '2026-12-06T10:01:00Z', issue_documents };
                return { shipment, issue_documents, packing_list: { shipment_no: 'SHIP-31', items: [{ serial: 'SN-1' }, { serial: 'SN-2' }] } };
            }
            throw new Error(`意外请求 ${method} ${requested}`);
        });

        await mount(<ShippingPage />);
        const dispatch = field('清单扫描');
        await change(dispatch, 'BOX-001');
        await submit(dispatch);
        expect(container.textContent).toContain('已归入整托 PAL-001');
        expect(container.textContent).toContain('销售行 · SN-1');
        await change(dispatch, 'BOX-002');
        await submit(dispatch);
        await click(button('创建装车单'));
        const physical = await waitFor(() => field('物理容器回扫'));
        const confirm = button('确认装车并发运过账');
        expect(confirm.disabled).toBe(true);
        await change(physical, 'PAL-001');
        await submit(physical);
        expect(confirm.disabled).toBe(true);
        expect(container.textContent).toContain('已扫 1 / 总 2 容器');
        await change(physical, 'PAL-001');
        await submit(physical);
        expect(container.querySelector('[role="alert"]').textContent).toContain('重复回扫');
        expect(confirm.disabled).toBe(true);
        await change(physical, 'BOX-002');
        await submit(physical);
        expect(confirm.disabled).toBe(false);
        await click(confirm);
        expect(container.textContent).toContain('装车已确认，发运已过账');
        expect(container.textContent).toContain('成品出库单 PI-81');
        expect(container.textContent).toContain(`成品出库过账时间 ${formatDateTime('2026-12-06T10:01:01Z')}`);
        expect(container.textContent).toContain(`确认时间 ${formatDateTime('2026-12-06T10:01:00Z')}`);
        expect(field('物理容器回扫')).toBeFalsy();
        expect(requests.filter((request) => request.path === `${path}/31/confirm`)).toHaveLength(1);
        expect(requests.some((request) => request.path.includes('/after-sales/') || request.path.includes('/erp/'))).toBe(false);
    });
});
