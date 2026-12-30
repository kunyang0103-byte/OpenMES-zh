// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import WorkOrderControlDrawer, { ChangeRequestsPanel } from '../pages/orders/WorkOrderControlDrawer.jsx';
import ShiftHandoverTab from '../pages/wallboard/ShiftHandoverTab.jsx';

vi.mock('../components/MotionPrimitives.jsx', () => ({
    AnimatedDrawer: ({ open, children }) => open ? children : null,
}));

const orders = '/api/mes/v1/work-orders';
const changes = `${orders}/change-requests`;
const handovers = '/api/mes/v1/shift-handovers';
const line = { id: 7, name: '装配一线' };
const can = { edit: true, approve: true };
const draft = {
    id: 42, code: 'CR/2026/0042', work_order_id: 5, order_no: 'WO-005', title: '增加计划',
    reason: '客户追加', type: 'CHANGE', type_label: 'Change', proposed: { planned_qty: 25 }, status: 'DRAFT', can,
};
const success = (data, meta) => Response.json({ ok: true, data, meta });
const failure = message => Response.json({ ok: false, errors: { control: [message] } }, { status: 422 });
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

async function mount(component, handler) {
    const requests = vi.fn(async (url, options) => handler(url, options.method, options.body && JSON.parse(options.body)));
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(component));
    return requests;
}

function button(label) {
    return [...container.querySelectorAll('button')].find(node => node.textContent.trim() === label);
}

async function click(label) {
    const target = button(label);
    expect(target, label).toBeDefined();
    await act(async () => target.click());
}

async function fill(label, value) {
    const input = [...container.querySelectorAll('label')].find(node => node.textContent.trim() === label)?.control;
    expect(input, label).toBeTruthy();
    const { set } = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value');
    await act(async () => {
        set.call(input, value);
        input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

function control(status, change) {
    const stop = status === 'IN_PROGRESS' ? null : {
        id: 12, stopped_at: '2026-06-10T08:00:00+08:00', type: 'OPERATIONAL', type_label: 'Operational stop', duration_minutes: 10,
        requires_change: status === 'CHANGE_HOLD', reason: '等待审批',
    };
    return success({
        can, work_order: { id: 5, order_no: 'WO-005', status, planned_qty: 20, produced_qty: 3 },
        active_stop: stop, stops: stop ? [stop] : [], change_requests: change ? [change] : [],
        form_options: {
            stop_types: ['OPERATIONAL', 'MATERIAL_SHORTAGE', 'MACHINE_FAILURE', 'QUALITY_HOLD', 'ENGINEERING_CHANGE', 'OTHER']
                .map(value => ({ value, label: value === 'OPERATIONAL' ? 'Operational stop' : value })),
            change_types: [{ value: 'CHANGE', label: 'Change' }, { value: 'CANCEL', label: 'Cancel' }],
            lines: [line], product_revisions: [{ id: 9, revision_code: 'R2' }],
        },
    });
}

describe('工单控制与交接班', () => {
    it('暂停、拦截冻结恢复并展示服务端原因，变更生效后可恢复', async () => {
        const changed = vi.fn();
        const writes = [];
        let status = 'IN_PROGRESS';
        let applied = false;
        await mount(<WorkOrderControlDrawer open workOrderId={5} onChanged={changed} />, (url, method, body) => {
            if (!method) return control(status, applied ? { ...draft, status: 'APPLIED' } : null);
            writes.push([url, body]);
            if (url.endsWith('/stop')) status = 'CHANGE_HOLD';
            if (url.endsWith('/resume')) {
                if (!applied) return failure('请先审批并应用变更单再恢复生产。');
                status = 'IN_PROGRESS';
            }
            return success({});
        });
        for (const label of ['运营/产线暂停', '物料短缺', '设备故障', '质量冻结', '工程变更', '其他原因', '工程/计划变更', '取消工单']) {
            expect(container.textContent).toContain(label);
        }
        expect(container.textContent).not.toMatch(/Operational stop|Change|Cancel|MACHINE_FAILURE/);
        await fill('暂停原因', '等待审批');
        await act(async () => container.querySelector('[name="requires_change"]').click());
        await click('暂停工单');
        expect(writes[0]).toEqual([`${orders}/5/stop`, { type: 'OPERATIONAL', reason: '等待审批', requires_change: true }]);
        expect(container.textContent).toContain('变更冻结');
        expect(container.textContent).not.toContain('Operational stop');
        await fill('恢复备注', '复核完成');
        await click('恢复生产');
        expect(container.querySelector('[role="alert"]').textContent).toContain('请先审批并应用变更单再恢复生产。');
        expect(changed).toHaveBeenCalledTimes(1);
        applied = true;
        await click('恢复生产');
        expect(writes[2]).toEqual([`${orders}/5/resume`, { notes: '复核完成' }]);
        expect(button('暂停工单')).toBeDefined();
        expect(changed).toHaveBeenCalledTimes(2);
    });

    it('同帧重复提交只发送一次，失败后释放互斥锁', async () => {
        const submit = vi.fn(() => failure('请核对后重试。'));
        await mount(<WorkOrderControlDrawer open workOrderId={5} />, (_, method) =>
            method ? submit() : control('IN_PROGRESS'));
        await fill('暂停原因', '等待确认');
        const form = button('暂停工单').closest('form');
        const send = () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await act(async () => {
            send();
            send();
        });
        expect(submit).toHaveBeenCalledOnce();
        expect(container.textContent).toContain('请核对后重试。');
        await act(async () => { send(); });
        expect(submit).toHaveBeenCalledTimes(2);
    });

    it('提交明确的变更字段并按草稿、待审批、已通过、已生效切换操作', async () => {
        let change;
        const writes = [];
        await mount(<WorkOrderControlDrawer open workOrderId={5} />, (url, method, body) => {
            if (!method) return control('PAUSED', change);
            writes.push([url, body]);
            const statuses = ['DRAFT', 'SUBMITTED', 'APPROVED', 'APPLIED'];
            change = { ...draft, status: statuses[writes.length - 1] };
            return success(change);
        });
        await fill('变更标题', '增加计划');
        await fill('变更原因', '客户追加');
        await click('发起变更单');
        expect(container.textContent).toContain('请至少填写一项拟变更内容');
        await fill('拟变更说明', '追加订单');
        await fill('拟变更生产备注', '优先装配');
        await fill('拟变更交期', '2027-05-12');
        await fill('拟变更数量', '25');
        await fill('拟变更产线', '7');
        await fill('拟变更版本', '9');
        await click('发起变更单');
        expect(writes[0]).toEqual([`${orders}/5/change-requests`, {
            title: '增加计划', reason: '客户追加', type: 'CHANGE',
            proposed: { description: '追加订单', production_notes: '优先装配', due_date: '2027-05-12', planned_qty: 25, line_id: 7, product_revision_id: 9 },
        }]);
        await click('提交审批');
        await click('审批通过');
        expect(container.textContent).not.toContain('Change');
        await fill('变更生效时点', 'remaining');
        await click('应用生效');
        expect(writes.at(-1)[1]).toEqual({ effective_from: 'REMAINING_QUANTITY' });
        expect(writes.slice(1).map(([url]) => url)).toEqual([`${changes}/42/submit`, `${changes}/42/approve`, `${changes}/42/apply`]);
        expect(button('应用生效')).toBeUndefined();
        expect(container.textContent).toContain('已生效');
    });

    it('只读工单禁止暂停、发起变更和审批，关闭时不请求控制接口', async () => {
        const requests = await mount(<WorkOrderControlDrawer open={false} workOrderId={5} />, () => control('IN_PROGRESS'));
        expect(requests).not.toHaveBeenCalled();
        await mount(<WorkOrderControlDrawer open workOrderId={5} />, async () => {
            const { data } = await control('IN_PROGRESS', { ...draft, status: 'APPROVED' }).json();
            return success({ ...data, can: { edit: false, approve: false } });
        });
        expect(container.textContent).toContain('WO-005');
        for (const label of ['暂停工单', '发起变更单', '应用生效', '撤回']) expect(button(label)).toBeUndefined();
    });

    it('队列按状态筛选，禁止自批，支持跳转工单和填写驳回原因', async () => {
        const select = vi.fn();
        let mine = true;
        const writes = [];
        const requests = await mount(<ChangeRequestsPanel onSelectOrder={select} />, (url, method, body) => {
            if (method) {
                writes.push([url, body]);
                return success({});
            }
            return success([{ ...draft, status: new URL(url, location.origin).searchParams.get('status'), is_requester: mine }]);
        });
        expect(requests.mock.calls[0][0]).toBe(`${changes}?status=SUBMITTED&page=1`);
        expect(button('审批通过')).toBeUndefined();
        expect(button('驳回')).toBeUndefined();
        await click('查看工单 WO-005');
        expect(select).toHaveBeenCalledWith(5);
        await fill('变更单状态', 'APPROVED');
        await click('应用生效');
        mine = false;
        await fill('变更单状态', 'SUBMITTED');
        await click('驳回');
        await fill('驳回原因', '数量不符');
        await click('确认驳回');
        expect(writes).toEqual([[`${changes}/42/apply`, { effective_from: 'NEXT_BATCH' }], [`${changes}/42/reject`, { reason: '数量不符' }]]);
    });

    it('按产线预览当班差异与现场余额，确认后刷新台账并提示重复提交', async () => {
        const rows = [];
        const writes = [];
        const window = { business_date: '2026-06-10', start: '2026-06-10T06:00:00+08:00', end: '2026-06-10T18:00:00+08:00' };
        const requests = await mount(<ShiftHandoverTab />, (url, method, body) => {
            if (method) {
                writes.push([url, body]);
                if (rows.length) return failure('该班次本营业日已提交过交接班记录。');
                rows.push({ id: 44, notes: body.notes, line_name: line.name, confirmed_by: '张班长', shift_name: '白班' });
                return success(rows[0]);
            }
            if (url.includes('/preview')) return success({
                shift: { name: '白班' }, window, produced_qty: 30, good_qty: 29, scrap_qty: 1, packed_qty: 25,
                wip_open_pallets_qty: 2, shipped_qty: 12, mes_snapshot: { wip_units: 9, open_bad_parts: 2, open_issues: 1 },
                discrepancies: { unpacked: { label: '良品尚未包装', value: 4, severity: 'warning' } },
            });
            return success(rows, { lines: [line], last_page: 1 });
        });
        expect(container.textContent).toContain('良品尚未包装');
        expect(container.textContent).toContain('在制整机 9 台');
        await fill('交接产线', '7');
        await click('刷新本班预览');
        expect(requests.mock.calls.filter(([url]) => url === `${handovers}/preview?line_id=7`)).toHaveLength(2);
        await fill('交接备注', '复核包装');
        await click('确认交接班');
        expect(writes[0]).toEqual([handovers, { line_id: 7, notes: '复核包装', window_start: window.start }]);
        expect(container.querySelector('tbody').textContent).toContain('张班长');
        expect(container.querySelector('tbody').textContent).toContain('复核包装');
        await click('确认交接班');
        expect(container.querySelector('[role="alert"]').textContent).toContain('该班次本营业日已提交过交接班记录。');
    });
});
