// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import AndonPage from '../pages/andon/AndonPage.jsx';
import QuickAndonModal from '../pages/terminal/QuickAndonModal.jsx';
import WallboardAndonBanner from '../pages/wallboard/WallboardAndonBanner.jsx';

const base = '/api/mes/v1/andon';
const inline = '/station-terminal/inline/andon';
const line = { id: 7, name: '装配一线', is_active: true };
const order = { id: 8, order_no: 'WO-008', line_id: 7 };
const station = { id: 9, line_id: 7, name: '压装工位' };
const type = { id: 4, name: '装配异常', is_active: true, severity: 'HIGH' };
const reason = { id: 5, name: '设备故障', is_active: true, kind: 'unplanned' };
const meta = { page: 1, last_page: 1, lines: [line], work_orders: [order], workstations: [station] };
const result = (data) => Response.json({ ok: true, data, meta });

let container;
let root;
let restore;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const prototype = HTMLDialogElement.prototype;
    const prior = Object.getOwnPropertyDescriptors(prototype);
    Object.defineProperties(prototype, {
        showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
        close: { configurable: true, value() { this.removeAttribute('open'); } },
    });
    restore = () => {
        for (const key of ['showModal', 'close']) {
            if (prior[key]) Object.defineProperty(prototype, key, prior[key]);
            else delete prototype[key];
        }
    };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    restore();
    container.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function render(element) {
    await act(async () => root.render(<MotionConfig reducedMotion="never">{element}</MotionConfig>));
}

async function click(label) {
    const button = [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
    expect(button, label).toBeDefined();
    expect(button.disabled).toBe(false);
    await act(async () => button.click());
}

async function fill(name, value) {
    const field = container.querySelector(`dialog [name="${name}"]`);
    const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set;
    await act(async () => {
        setter.call(field, value);
        field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

async function mount(canManage = true) {
    const writes = [];
    let issue;
    let stop;
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const path = url.split('?')[0].slice(base.length);
        if (init.method) {
            const body = JSON.parse(init.body ?? '{}');
            writes.push([path, body]);
            if (path === '/issues') issue = { ...body, id: 12, status: 'OPEN', severity: 'HIGH', line_id: 7 };
            if (path === '/issues/12/acknowledge') issue.status = 'ACKNOWLEDGED';
            if (path === '/issues/12/resolve') issue.status = 'RESOLVED';
            if (path === '/downtimes/start') stop = { id: 13, line_id: 7, reason_name: reason.name, duration_minutes: 11 };
            if (path === '/downtimes/13/stop') stop.ended_at = '2026-01-02T03:04:00Z';
            return result({});
        }
        if (path === '/summary') return result({ can_respond: true, can_report: true, can_manage: canManage, today_minutes: 35 });
        if (path === '/issue-types') return result([type]);
        if (path === '/downtime-reasons') return result([reason]);
        if (path === '/issues') return result(issue ? [issue] : []);
        if (path === '/downtimes') return result(stop ? [stop] : []);
        throw new Error('未预期的请求');
    }));
    await render(<AndonPage />);
    return writes;
}

describe('安灯与停线工作台', () => {
    it('展示四个页签、概览和只读字典', async () => {
        await mount(false);
        expect([...container.querySelectorAll('[role="tab"]')].map((item) => item.textContent))
            .toEqual(['安灯异常', '停线记录', '问题类型', '停机原因']);
        expect(container.textContent).toContain('35');
        await click('问题类型');
        expect(container.textContent).toContain(type.name);
        expect(container.textContent).not.toContain('新增问题类型');
        await click('停机原因');
        expect(container.textContent).toContain(reason.name);
        expect(container.textContent).not.toContain('删除');
    });

    it('发起呼叫、确认并提交解决说明', async () => {
        const writes = await mount();
        await click('发起安灯呼叫');
        await fill('work_order_id', '8');
        await fill('issue_type_id', '4');
        await fill('title', '压装偏位');
        await click('提交');
        expect(container.textContent).toContain('压装偏位');
        await click('确认');
        expect(container.textContent).toContain('已确认');
        await click('解决');
        await fill('resolution_notes', '已调整');
        await click('确认解决');
        expect(writes).toEqual([
            ['/issues', expect.objectContaining({ title: '压装偏位', work_order_id: '8', issue_type_id: '4' })],
            ['/issues/12/acknowledge', {}], ['/issues/12/resolve', { resolution_notes: '已调整' }],
        ]);
    });

    it('按产线选择工位并结束进行中的停线', async () => {
        const writes = await mount();
        await click('停线记录');
        await click('登记停线');
        await fill('line_id', '7');
        await fill('workstation_id', '9');
        await fill('downtime_reason_id', '5');
        await click('提交');
        expect(container.querySelector('tbody').textContent).toContain('11');
        await click('结束停线');
        expect(writes).toEqual([
            ['/downtimes/start', expect.objectContaining({ line_id: '7', workstation_id: '9', downtime_reason_id: '5' })],
            ['/downtimes/13/stop', {}],
        ]);
        expect(container.textContent).not.toContain('结束停线');
    });
});

describe('工位与看板', () => {
    it('使用传入的刷卡请求报障、停线和恢复，不提交可篡改的工位信息', async () => {
        let current = null;
        const terminalFetch = vi.fn(async (path) => path === inline + '/options' ? { data: {
            station_id: 9, work_orders: [order], issue_types: [type], downtime_reasons: [reason], active_downtime: current,
        } } : { data: { id: 19 } });
        const props = { open: true, stationId: 9, workOrderId: 8, terminalFetch, onSubmitted: vi.fn(), onClose: vi.fn() };
        await render(<QuickAndonModal {...props} />);
        await fill('issue_type_id', '4');
        await fill('title', '压装异常');
        await click('提交报障');
        expect(terminalFetch.mock.lastCall[0]).toBe(inline + '/issues');
        expect(terminalFetch.mock.lastCall[1].body).toEqual({ work_order_id: 8, issue_type_id: '4', title: '压装异常', description: '' });
        await render(null);
        await render(<QuickAndonModal {...props} />);
        await click('产线停线');
        await fill('downtime_reason_id', '5');
        await click('开始停线');
        expect(terminalFetch.mock.lastCall[0]).toBe(inline + '/downtime/start');
        expect(terminalFetch.mock.lastCall[1].body).toEqual({ downtime_reason_id: '5', notes: '' });
        current = { id: 19, started_at: '2026-01-02T02:04:00Z' };
        await render(null);
        await render(<QuickAndonModal {...props} />);
        await click('产线停线');
        await click('结束停线');
        expect(terminalFetch.mock.lastCall[0]).toBe(inline + '/downtime/19/stop');
        expect(props.onSubmitted).toHaveBeenCalledTimes(3);
        expect(props.onClose).toHaveBeenCalledTimes(3);
    });

    it('只在存在未解决高危异常或进行中停线时显示大屏告警', async () => {
        const request = vi.fn().mockResolvedValueOnce(result({ urgent_issues: 2, active_downtimes: 0 }))
            .mockResolvedValueOnce(result({ urgent_issues: 0, active_downtimes: 3 }))
            .mockResolvedValueOnce(result({ urgent_issues: 0, active_downtimes: 0, open_issues: 1 }));
        vi.stubGlobal('fetch', request);
        await render(<WallboardAndonBanner refreshKey={1} />);
        expect(container.querySelector('[role="alert"]').textContent).toContain('未解决高危异常 2 起');
        await render(<WallboardAndonBanner refreshKey={2} />);
        expect(container.textContent).toContain('进行中停线 3 起');
        await render(<WallboardAndonBanner refreshKey={3} />);
        expect(container.textContent).toBe('');
    });
});
