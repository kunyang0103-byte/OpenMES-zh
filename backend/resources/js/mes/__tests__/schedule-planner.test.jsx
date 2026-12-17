// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ScheduleGanttTab from '../pages/planning/ScheduleGanttTab.jsx';
import CapacityLoadTab from '../pages/planning/CapacityLoadTab.jsx';

const toast = vi.hoisted(() => vi.fn());
const session = vi.hoisted(() => ({ user: null }));
vi.mock('../lib/auth.jsx', () => ({ useAuth: () => session }));
vi.mock('../components/ui/ToastProvider.jsx', () => ({ useToast: () => ({ toast }) }));
vi.mock('../components/MotionPrimitives.jsx', () => ({
    AnimatedDrawer: ({ open, children }) => open ? children : null,
    AnimatedModal: ({ open, children }) => open ? children : null,
}));

const base = '/api/mes/v1/planning';
const date = '2026-12-14';
const line = { id: 7, name: '总装一线' };
const order = {
    id: 11, order_no: 'WO-011', product_name: '泵体', planned_qty: 18, status: 'ACCEPTED',
    planned_start_at: '2026-12-14T08:00:00+08:00', planned_end_at: '2026-12-14T11:00:00+08:00',
    priority: 2, line_id: 7, has_material_shortage: true, execution_release_id: 4,
};
const range = { range_start: date, range_end: '2026-12-20', nav_prev: '2026-12-07', nav_next: '2026-12-21' };
const board = {
    ...range, view_mode: 'weekly', lines: [line], all_lines: [line, { id: 8, name: '总装二线' }], can_edit: true,
    work_orders: [order], shifts: [{ id: 1, name: '日班', start_time: '08:00:00', end_time: '16:00:00' }],
    backlog_orders: [{ id: 12, order_no: 'WO-012', status: 'PENDING', product_name: '缸体', planned_qty: 4 }],
    maintenance_events: [{ title: '设备点检', line_id: 7, scheduled_at: '2026-12-14T14:00:00+08:00', scheduled_end_at: '2026-12-14T15:00:00+08:00' }],
};
const success = data => Response.json({ ok: true, data });
let container;
let root;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    toast.mockClear();
    session.user = { id: 1, tenant_id: 2 };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

async function mount(component, handler) {
    const requests = vi.fn(async (url, options) => handler(url, options.method, options.body && JSON.parse(options.body)));
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(<MemoryRouter>{component}</MemoryRouter>));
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

function field(label) {
    return [...container.querySelectorAll('label')].find(node => node.textContent.trim() === label)?.control;
}

async function fill(label, value) {
    const control = field(label);
    const { set } = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(control), 'value');
    await act(async () => {
        set.call(control, value);
        control.dispatchEvent(new Event(control.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('甘特排程', () => {
    it('固定表头与行标签对齐，锁版工单跨产线拖放时提示原因并保留原排程', async () => {
        const requests = await mount(<ScheduleGanttTab />, () => success({ ...board, lines: board.all_lines }));
        expect(field('产线筛选').options).toHaveLength(3);
        const labels = [...container.querySelectorAll('strong')];
        const header = labels.find(node => node.textContent === '工单与维保窗口');
        expect(header.style.background).toBe(header.parentElement.style.background);
        const target = labels.find(node => node.textContent.startsWith('总装二线 ·'));
        expect(target.style.position).toBe('sticky');
        expect(target.getAttribute('style')).toContain('border-right');
        const drop = new Event('drop', { bubbles: true, cancelable: true });
        Object.defineProperty(drop, 'dataTransfer', { value: { getData: () => String(order.id) } });
        await act(async () => target.nextElementSibling.dispatchEvent(drop));
        expect(toast).toHaveBeenCalledWith(expect.stringContaining('不能跨产线拖动'), { tone: 'warning' });
        expect(requests).toHaveBeenCalledTimes(1);
    });

    it('同一工单后续时间变更覆盖旧记录后禁止直接撤销旧记录', async () => {
        await mount(<ScheduleGanttTab />, url => url.endsWith('/changes') ? success([
            { id: 2, order_no: order.order_no, before: order, after: { ...order, planned_end_at: '2026-12-14T12:00:00+08:00' } },
            { id: 1, order_no: order.order_no, before: order, after: order },
        ]) : success(board));
        await click('变更记录');
        const actions = [...container.querySelectorAll('button')].filter(node => node.textContent === '撤销');
        expect(actions.map(node => node.disabled)).toEqual([false, true]);
        expect(actions[1].title).toContain('已有更新的排程变更');
    });

    it('展示工单池、锁版和维保，修改时间仅在冲突确认后强制排入', async () => {
        const writes = [];
        await mount(<ScheduleGanttTab />, (url, method, body) => {
            if (!method) return success(board);
            writes.push({ url, method, body });
            if (body.force_conflict) return success({});
            return Response.json({ ok: false, conflict: true, code: 'SCHEDULE_CONFLICT', message: '工单时段重叠' }, { status: 409 });
        });
        for (const text of ['总装一线', 'WO-011', '泵体', '待排产工单池', 'WO-012', '缺料', '已锁版', '设备点检', '日班']) {
            expect(container.textContent).toContain(text);
        }
        await click('调整排程');
        expect(field('排程产线').disabled).toBe(true);
        expect(field('开始时间').value).toBe('2026-12-14T08:00');
        await fill('结束时间', '2026-12-14T12:30');
        await fill('优先级', '5');
        await click('保存排程');
        expect(container.textContent).toContain('工单时段重叠');
        expect(writes).toHaveLength(1);
        await click('强制排入');
        const body = { line_id: 7, priority: 5, planned_start_at: '2026-12-14T08:00', planned_end_at: '2026-12-14T12:30' };
        expect(writes).toEqual([
            { url: `${base}/schedule/orders/11`, method: 'PATCH', body },
            { url: `${base}/schedule/orders/11`, method: 'PATCH', body: { ...body, force_conflict: true } },
        ]);
        expect(field('结束时间')).toBeUndefined();
    });

    it('待排工单可选产线，调整时长单独提交，切换租户清空编辑状态', async () => {
        const writes = [];
        await mount(<ScheduleGanttTab />, (url, method, body) => {
            if (!method) return success(board);
            writes.push({ url, body });
            return success({});
        });
        await click('排入排程');
        await fill('排程产线', '8');
        await click('保存排程');
        expect(writes[0].url).toBe(`${base}/schedule/orders/12`);
        expect(writes[0].body.line_id).toBe(8);
        await click('调整时长');
        await fill('结束时间', '2026-12-14T15:00');
        await click('保存排程');
        expect(writes[1]).toEqual({ url: `${base}/schedule/orders/11/resize`,
            body: { planned_start_at: '2026-12-14T08:00', planned_end_at: '2026-12-14T15:00' } });
        await click('排入排程');
        toast.mockClear();
    session.user = { id: 1, tenant_id: null };
        await act(async () => root.render(<MemoryRouter><ScheduleGanttTab /></MemoryRouter>));
        expect(field('排程产线')).toBeUndefined();
    });

    it('变更抽屉对比时段，并在撤销后重新读取历史', async () => {
        let undone = false;
        await mount(<ScheduleGanttTab />, (url, method) => {
            if (url === `${base}/schedule/changes`) return success([{
                id: 28, order_no: order.order_no, user: '调度员', before: order,
                after: { ...order, planned_end_at: '2026-12-14T17:30:00+08:00' }, undone_at: undone ? date : null,
            }]);
            if (method === 'POST' && url === `${base}/schedule/changes/28/undo`) {
                undone = true;
                return success({});
            }
            return success(board);
        });
        await click('变更记录');
        expect(container.textContent).toContain('变更前');
        expect(container.textContent).toContain('变更后');
        expect(container.textContent).toContain('17:30');
        await click('撤销');
        expect(undone).toBe(true);
        expect(container.textContent).toContain('已撤销');
        expect(button('撤销')).toBeUndefined();
    });
});

describe('产能负荷', () => {
    it('展示热力矩阵、单元格明细、流转卡入口和周工位负荷', async () => {
        const requests = await mount(<CapacityLoadTab />, url => {
            if (url.includes('/cell-orders?')) return success({ orders: [{ ...order, hours: 9 }] });
            const station = url.includes('axis=workstation');
            const week = url.includes('granularity=week');
            return success({ ...range, grid: {
                buckets: [{ key: date, start: date, end: date, label: week ? '第 51 周 (12-14)' : '12-14 周一' }],
                resources: [{ id: 7, name: station ? '装配工位' : line.name, cells: {
                    [date]: { planned_h: station ? 8 : 9, available_h: 8, load_pct: station ? 100 : 113, unestimated_count: station ? 0 : 1 },
                } }],
            } });
        });
        expect(container.textContent).toContain('113% · 超载');
        expect(container.textContent).toContain('9 / 8 h');
        expect(container.textContent).toContain('1 张工单未估算工时');
        await act(async () => container.querySelector('td button').click());
        expect(requests.mock.calls.at(-1)[0]).toBe(`${base}/capacity/cell-orders?line_id=7&start=${date}&end=${date}`);
        expect(container.textContent).toContain('WO-011');
        expect(container.querySelector('a').getAttribute('href')).toBe('/orders/11');
        toast.mockClear();
    session.user = { id: 9, tenant_id: 2 };
        await act(async () => root.render(<MemoryRouter><CapacityLoadTab /></MemoryRouter>));
        expect(container.querySelector('a')).toBeNull();
        await click('按周');
        expect(container.textContent).toContain('第 51 周');
        await click('工位负荷');
        expect(container.textContent).toContain('装配工位');
        expect(container.textContent).toContain('100% · 满载');
        expect(container.querySelector('td button')).toBeNull();
        await click('下一周期');
        expect(requests.mock.calls.at(-1)[0]).toBe(`${base}/capacity?axis=workstation&granularity=week&start_date=2026-12-21`);
    });
});
