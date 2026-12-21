// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import TerminalJob from '../pages/terminal/TerminalJob.jsx';
import TerminalReworkPanel from '../pages/terminal/TerminalReworkPanel.jsx';
import { StationFeedback } from '../pages/terminal/TerminalUI.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import FqcQueueTab from '../pages/quality/FqcQueueTab.jsx';
import HoldsReworkTab from '../pages/quality/HoldsReworkTab.jsx';
import IpqcReworkVerifyPanel from '../pages/quality/IpqcReworkVerifyPanel.jsx';
import ReworkScopePicker, {
    computeReworkCandidates, defaultRecheckState, RecheckSignatureSummary, ReworkFields, ReworkScopeBadge,
} from '../pages/quality/ReworkScopePicker.jsx';

const routing = { mode: 'route_back', target_step: 20, cascade_recheck_steps: [40, 50] };
const steps = [10, 20, 30, 40, 50].map((number) => ({
    number, name: '装配' + number, completed: number !== 50, ...(number === 50 && { failure_routing: routing }),
}));
const edges = steps.slice(1).map(({ number }, i) => ({ from: steps[i].number, to: number }));
const hold = {
    id: 7, order_id: 3, unit_id: 9, serial: 'SN-9', kind: 'ipqc', reason: '外观异常', guidance_stage: 'open_rework',
    step_no: 50, route_steps: steps, route_edges: edges, failure_routing: routing,
};
const offer = { mode: 'rework_retest', test_step: 50, target_step: 20, report_id: 15, failure_routing: routing, can_sign: true };
const defaults = { routeSteps: steps, targetStep: 20, testStep: 50, failureRouting: routing };
const methods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;
let posts;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    posts = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    for (const name of ['showModal', 'close']) {
        if (methods[name]) Object.defineProperty(HTMLDialogElement.prototype, name, methods[name]);
        else delete HTMLDialogElement.prototype[name];
    }
    vi.unstubAllGlobals();
});

const find = (selector) => container.querySelector(selector);
const checkbox = (n) => [...container.querySelectorAll('input[type="checkbox"]')]
    .find((field) => field.closest('label').textContent.includes('工序 ' + n));

async function click(item) {
    const element = typeof item === 'string' ? [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === item) : item;
    expect(element?.disabled, String(item)).toBe(false);
    await act(async () => element.click());
}

async function fill(field, value) {
    expect(field).toBeTruthy();
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
        field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

async function submit(field, value) {
    await fill(field, value);
    await act(async () => field.form.requestSubmit());
}

async function mount(element, signed = false, { authorization = offer, holds, current = steps[0], overLimit = false } = {}) {
    const row = signed ? { ...hold, kind: 'test', guidance_stage: 'authorize_retest',
        quality_disposition: authorization, failed_report: { id: authorization.report_id, step: authorization.test_step } } : hold;
    const awaitingFqc = holds?.length === 0;
    const unit = { id: 9, sn: 'SN-9', status: awaitingFqc ? 'awaiting_fqc' : 'blocked' };
    const order = { id: 3, order_no: 'WO-3', status: 'IN_PROGRESS', execution_release_id: 4, planned_qty: 1, produced_qty: 0 };
    const data = {
        order, unit, units: [unit], current, holds: holds ?? [row], route: { steps }, graph: { nodes: steps, edges },
        quality_disposition_offers: signed ? [authorization] : [],
        steps: steps.map((s) => ({ ...s, cycle: 1, release: 4, completed: s.completed || awaitingFqc,
            state: s.completed || awaitingFqc ? 'completed' : 'held' })),
    };
    vi.stubGlobal('fetch', vi.fn(async (request, init = {}) => {
        const url = new URL(request, location.origin);
        const path = url.pathname.replace('/api/mes/v1', '');
        const json = (payload) => Response.json({ ok: true, data: payload });
        if (init.method === 'POST') {
            posts.push([path, JSON.parse(init.body)]);
            if (overLimit && posts.length === 1) return Response.json({
                code: 'MAX_REWORK_LIMIT_REACHED', message: '已达到返工次数上限',
                errors: { max_rework_override_reason: ['请填写超限返工原因。'] },
            }, { status: 422 });
            return json(path.endsWith('/signature')
                ? { challenge: 'scope', expires_at: new Date(Date.now() + 120000).toISOString(), methods: ['password'] }
                : { id: 12 });
        }
        if (path === '/me') return json({ user: { id: 1 }, roles: ['operator'], permissions: ['execution.quality', 'view work orders'] });
        if (path === '/quality/holds') return json(data.holds);
        if (path === '/quality/fqc-queue') {
            if (!url.searchParams.has('unit_id')) return json([{ order_no: 'WO-3', card_id: 2, work_order_id: 3, unit_id: 9, sn: 'SN-9' }]);
            const completed = steps.map((s) => ({ ...s, state: 'completed', completed: true, is_packing: s.number === 50,
                traveler: { pack_to_stock: s.number === 50 } }));
            return json({ order, route: { edges, steps: completed }, steps: completed });
        }
        if (path === '/orders/3/traveler') return json(data);
        if (path === '/trace/search') return json({ history: [] });
        return json([]);
    }));
    await act(async () => root.render(<MemoryRouter initialEntries={[`/orders/3?unit=9&step=${current.number}&tab=quality`]}>
        <AuthProvider><ToastProvider><Routes>
            <Route path="/orders/:orderId" element={element} />
        </Routes></ToastProvider></AuthProvider>
    </MemoryRouter>));
}

function Picker(props) {
    const [scope, setScope] = useState('targeted');
    const [selectedSteps, setSelectedSteps] = useState([]);
    return <ReworkScopePicker {...defaults} {...props} scope={scope} onScopeChange={setScope}
        selectedSteps={selectedSteps} onSelectedStepsChange={setSelectedSteps} />;
}

describe('重检工序范围', () => {
    it('线性与图路线只列出两端之间的可达工序，终检排除未完成及包装工序', () => {
        expect(computeReworkCandidates(defaults)).toEqual([30, 40]);
        expect(computeReworkCandidates({ ...defaults, edges: [] })).toEqual([]);
        expect(computeReworkCandidates({ ...defaults, mode: 'fqc', edges: [] })).toEqual([]);
        const branch = [{ from: 20, to: 30 }, { from: 20, to: 40 }, { from: 40, to: 50 }, { from: 10, to: 50 }];
        expect(computeReworkCandidates({ ...defaults, edges: branch })).toEqual([40]);
        expect(computeReworkCandidates({ ...defaults, mode: 'fqc', edges: branch,
            routeSteps: steps.map((s) => ({ ...s, is_packing: s.number === 40 })) })).toEqual([30]);
        expect(defaultRecheckState({ ...defaults, candidates: [30, 40] })).toEqual({ scope: 'targeted', selectedSteps: [40] });
        expect(defaultRecheckState({ ...defaults, candidates: [30, 40], failureRouting: null }))
            .toEqual({ scope: 'full_downstream', selectedSteps: [] });
    });

    it('锁定工艺必检，支持加选、批量重置和全下游重做', async () => {
        await mount(<Picker />);
        expect(checkbox(40).disabled).toBe(true);
        expect(checkbox(40).checked).toBe(true);
        expect(container.textContent).toContain('工艺必检');
        expect(container.textContent).toContain('跳过中间 1 道已完工工序');
        await click(checkbox(30));
        expect(container.textContent).toContain('工序 20 · 装配20 → 工序 30 · 装配30 → 工序 40 · 装配40 → 工序 50 · 装配50');
        await click('仅保留必检');
        expect(checkbox(30).checked).toBe(false);
        await click('全选候选工序');
        expect(checkbox(30).checked).toBe(true);
        await click(find('[value="full_downstream"]'));
        expect(checkbox(30)).toBeUndefined();
    });

    it('工序号递减的图路线在候选、重做清单、返工记录和签署摘要中均保持工艺顺序', async () => {
        const routeSteps = [60, 30, 20].map((number) => ({ number, name: '装配' + number, completed: true }));
        const graph = { routeSteps, edges: [{ from: 60, to: 30 }, { from: 30, to: 20 }], targetStep: 60, testStep: 20 };
        expect(computeReworkCandidates(graph)).toEqual([30]);
        await mount(<>
            <Picker {...graph} failureRouting={null} />
            <div id="history"><ReworkScopeBadge routeSteps={routeSteps} work={{ recheck_scope: 'targeted', recheck_steps: [60, 30, 20] }} /></div>
            <div id="summary"><RecheckSignatureSummary target={60} body={{ recheck_scope: 'targeted', step: 20, recheck_steps: [30] }} /></div>
        </>);
        await click(checkbox(30));
        expect(find('fieldset').textContent).toContain('工序 60 · 装配60 → 工序 30 · 装配30 → 工序 20 · 装配20');
        for (const selector of ['#history', '#summary']) {
            expect(find(selector).textContent).toContain('工序 60 → 工序 30 → 工序 20');
        }
    });

    it('超限补填原因后按照原定向选择重试', async () => {
        await mount(<HoldsReworkTab />, false, { overLimit: true });
        await click('发起返工');
        await click(checkbox(30));
        await submit(find('[name="reason"]'), '更换密封圈');
        const body = { serial: 'SN-9', step: 20, test_step: 50, reason: '更换密封圈', recheck_scope: 'targeted', recheck_steps: [30, 40] };
        expect(posts).toEqual([['/quality/rework', body]]);
        expect(find('input[type="radio"][value="targeted"]').checked).toBe(true);
        expect(checkbox(30).checked).toBe(true);
        expect(checkbox(40).disabled).toBe(true);
        await submit(find('[name="max_rework_override_reason"]'), '主管批准再次检验');
        expect(posts[1]).toEqual(['/quality/rework', { ...body, max_rework_override_reason: '主管批准再次检验' }]);
    });

    it('从工艺预设切换到全下游时不提交此前的勾选项', async () => {
        await mount(<HoldsReworkTab />);
        await click('发起返工');
        await click(checkbox(30));
        await click(find('input[type="radio"][value="full_downstream"]'));
        await submit(find('[name="reason"]'), '全量复查');
        expect(posts).toEqual([['/quality/rework', { serial: 'SN-9', step: 20, test_step: 50, reason: '全量复查',
            recheck_scope: 'full_downstream' }]]);
    });

    it('工位显示冻结工艺顺序及跳过提示', async () => {
        const rework = { recheck_scope: 'targeted', recheck_step_labels: ['工序 60 · 装配', '工序 20 · 气密试验'] };
        await mount(<StationFeedback.Provider value={{ session: null }}>
            <TerminalReworkPanel job={{ mode: 'rework_open', rework }} binding={{ materials: [] }} />
        </StationFeedback.Provider>);
        expect(container.textContent).toContain('工序 60 · 装配 → 工序 20 · 气密试验');
        expect(container.textContent).toContain('未选的已完工工序自动跳过');
    });

    it.each(['work', 'start'])('工位在等待复测的常规作业阶段也显示定向重检路径（%s）', async (mode) => {
        const rework = { status: 'awaiting_retest', recheck_scope: 'targeted', recheck_step_labels: ['工序 60 · 装配', '工序 20 · 气密试验'] };
        const job = { unit: 9, serial: 'SN-9', step: 60, step_name: '装配', mode, mine: true, next: { kind: 'wait' },
            ...(mode === 'work' ? { rework } : rework) };
        await mount(<TerminalJob job={job} worker={{ session_id: 'test' }} materials={[]} packing={{ enabled: false }} />);
        const workArea = find('[aria-label="本站作业"]');
        expect(workArea.textContent).toContain('定向重检');
        expect(workArea.textContent).toContain('工序 60 · 装配 → 工序 20 · 气密试验');
        expect(workArea.textContent).toContain('未选的已完工工序自动跳过');
    });

    it('原地复检只重做本工序', async () => {
        await mount(<Picker targetStep={50} />);
        expect(container.textContent).toContain('当前为原地复检/复测，仅重做本工序，不涉及中间工序。');
    });

    it('工艺锁定原地复检时同时固定两端工序并准确提示', async () => {
        const direct = { mode: 'direct_recheck', target_step: 50, cascade_recheck_steps: [50] };
        await mount(<ReworkFields row={{ ...hold, route_steps: [{ number: 50, failure_routing: direct }], failure_routing: direct }} />);
        expect(find('[name="step"]').disabled).toBe(true);
        expect(find('[name="test_step"]').disabled).toBe(true);
        expect(container.textContent).toContain('工艺已锁定原地复检 工序 50');
    });

    it.each([
        ['冻结列表', HoldsReworkTab, '发起返工', { serial: 'SN-9' }],
        ['巡检平板', IpqcReworkVerifyPanel, '发起返工', { unit_id: 9 }],
        ['流转卡', OrderTravelerPage, '开返工单', { unit_id: 9 }],
    ])('%s 按工艺预选并提交加选项', async (_, Page, open, identity) => {
        await mount(<Page />);
        await click(open);
        expect(find('[name="step"]').value).toBe('20');
        expect(find('[name="step"]').disabled).toBe(true);
        expect(checkbox(40).disabled).toBe(true);
        await click(checkbox(30));
        await submit(find('[name="reason"]'), '返修密封件');
        expect(posts).toEqual([['/quality/rework', { ...identity, step: 20, test_step: 50, reason: '返修密封件',
            recheck_scope: 'targeted', recheck_steps: [30, 40] }]]);
    });

    it.each([
        ['冻结列表', HoldsReworkTab, { serial: 'SN-9' }],
        ['巡检平板', IpqcReworkVerifyPanel, { unit_id: 9 }],
        ['流转卡', OrderTravelerPage, { unit_id: 9 }],
    ])('%s 签名前后提交完全相同的复测范围', async (_, Page, identity) => {
        await mount(<Page />, true);
        await click('授权复测');
        await click(checkbox(30));
        await submit(find('[name="reason"]'), '已核实');
        const path = '/quality/rework/authorize-retest';
        const body = { ...identity, step: 50, report_id: 15, reason: '已核实', recheck_scope: 'targeted', recheck_steps: [30, 40] };
        expect(posts).toEqual([[path + '/signature', body]]);
        expect(container.textContent).toContain('工序 20 → 工序 30 → 工序 40 → 工序 50');
        await submit(find('input[type="password"]'), '模拟签署');
        expect(posts[1]).toEqual([path, { ...body, quality_method: 'password', quality_credential: '模拟签署', quality_challenge: 'scope' }]);
    });

    it('直接复测隐藏范围，签署前后均省略重检字段，授权原因不能全为空格', async () => {
        await mount(<OrderTravelerPage />, true, { authorization: { ...offer, mode: 'direct_retest', target_step: 50 } });
        await click('授权复测');
        expect(find('[name="recheck_scope"]')).toBeNull();
        expect(find('[aria-label="定向指定重检范围"]')).toBeNull();
        const reason = find('[name="reason"]');
        await fill(reason, '   ');
        expect(reason.checkValidity()).toBe(false);
        await submit(reason, '确认直接复测');
        const path = '/quality/rework/authorize-retest';
        const body = { unit_id: 9, step: 50, report_id: 15, reason: '确认直接复测' };
        expect(posts).toEqual([[path + '/signature', body]]);
        await submit(find('input[type="password"]'), '模拟签署');
        expect(posts[1]).toEqual([path, { ...body, quality_method: 'password', quality_credential: '模拟签署', quality_challenge: 'scope' }]);
    });

    it('巡检平板全下游授权按失败报告展示返工目标，签署两步均省略工序清单', async () => {
        const reportHold = { ...hold, kind: 'test', guidance_stage: 'authorize_retest', failed_report: { id: 15, step: 50 },
            quality_disposition: { ...offer, target_step: 10 },
            route_steps: steps.map((s) => s.number === 50 ? { ...s, quality_disposition: offer } : s) };
        await mount(<IpqcReworkVerifyPanel />, true, { holds: [reportHold] });
        await click('授权复测');
        await click(checkbox(30));
        await click(find('input[type="radio"][value="full_downstream"]'));
        await submit(find('[name="reason"]'), '全部重做');
        const path = '/quality/rework/authorize-retest';
        const body = { unit_id: 9, step: 50, report_id: 15, reason: '全部重做', recheck_scope: 'full_downstream' };
        expect(posts).toEqual([[path + '/signature', body]]);
        expect(container.textContent).toContain('返工工序 20 · 全下游重做');
        await submit(find('input[type="password"]'), '模拟签署');
        expect(posts[1]).toEqual([path, { ...body, quality_method: 'password', quality_credential: '模拟签署', quality_challenge: 'scope' }]);
    });

    it('待终检流转卡没有冻结时，当前浏览的工序和它的回退规则均不会锁住表单', async () => {
        await mount(<OrderTravelerPage />, false, { holds: [], current: steps.at(-1) });
        await click('开返工单');
        const target = find('select[name="step"]');
        const test = find('select[name="test_step"]');
        expect(target.disabled).toBe(false);
        expect(test.disabled).toBe(false);
        await fill(test, '50');
        expect(target.disabled).toBe(false);
        expect(test.disabled).toBe(false);
        expect(container.textContent).not.toContain('工艺已锁定');
        await fill(target, '30');
        await fill(test, '40');
        await click(find('input[type="radio"][value="targeted"]'));
        await submit(find('[name="reason"]'), '终检复查');
        expect(posts).toEqual([['/quality/rework', { unit_id: 9, step: 30, test_step: 40, reason: '终检复查',
            recheck_scope: 'targeted', recheck_steps: [] }]]);
    });

    it('流转卡存在并行测试和巡检冻结时保留独立返工入口，不固定到任一冻结', async () => {
        await mount(<OrderTravelerPage />, true, { holds: [{ ...hold, kind: 'test' }, { ...hold, id: 8, step_no: 40 }] });
        expect(container.textContent).toContain('授权复测');
        await click('开返工单');
        expect(find('select[name="step"]').disabled).toBe(false);
        expect(find('select[name="test_step"]').disabled).toBe(false);
        expect(container.textContent).not.toContain('工艺已锁定');
    });

    it.each([true, false])('终检退回只提交选定的下游工序，是否加选 %s', async (add) => {
        await mount(<FqcQueueTab />);
        await click('签署 FQC 放行');
        await click('FQC 不合格 / 打回返工');
        expect(find('[name="target_step"] option[value="50"]')).toBeNull();
        expect(find('input[type="radio"][value="full_downstream"]').checked).toBe(true);
        const targeted = find('input[type="radio"][value="targeted"]');
        await click(targeted);
        await fill(find('[name="target_step"]'), '20');
        expect(targeted.checked).toBe(true);
        expect(checkbox(50)).toBeUndefined();
        expect(container.textContent).toContain('仅重做返工工序');
        await click(checkbox(40));
        await fill(find('[name="target_step"]'), '30');
        expect(targeted.checked).toBe(true);
        expect(checkbox(40).checked).toBe(true);
        await fill(find('[name="target_step"]'), '40');
        expect(targeted.checked).toBe(true);
        expect(find('[name="recheck_steps"]')).toBeNull();
        await fill(find('[name="target_step"]'), '20');
        expect(targeted.checked).toBe(true);
        expect(checkbox(40).checked).toBe(false);
        if (add) await click(checkbox(40));
        await submit(find('[name="reason"]'), '返修');
        expect(posts).toEqual([['/quality/fqc/reject', {
            unit_id: 9, target_step: 20, reason: '返修', recheck_scope: 'targeted', recheck_steps: add ? [40] : [],
        }]]);
    });
});
