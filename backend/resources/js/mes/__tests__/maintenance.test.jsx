// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import MaintenancePage from '../pages/maintenance/MaintenancePage.jsx';

vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ user: { id: 1, tenant_id: 2 } }) }));

const base = '/api/mes/v1/maintenance';
const type = { id: 9, code: 'MEASURE', name: '计量工位' };
const tool = {
    id: 4, name: '数显卡尺', code: 'CAL-04', status: 'available', calibration_status: 'overdue',
    workstation_type_id: type.id, workstation_type_name: type.name, next_service_at: '2026-03-12',
};
const soon = { ...tool, id: 5, name: '千分尺', code: 'CAL-05', calibration_status: 'due_soon', next_service_at: '2026-03-18' };
const plan = {
    id: 7, name: '定期校准', event_type: 'inspection', tool_id: tool.id, tool_name: tool.name, is_active: true,
    frequency: 'monthly', interval_value: 3, lead_time_days: 5, next_due_at: '2026-04-01T08:00:00',
};
const job = {
    id: 12, title: '量具检查', event_type: 'inspection', tool_id: tool.id, tool_name: tool.name,
    scheduled_at: '2026-03-15T09:30:00', status: 'pending', currency: 'CNY',
};

let root;
let container;
let restoreDialog;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const prototype = HTMLDialogElement.prototype;
    const previous = Object.getOwnPropertyDescriptors(prototype);
    Object.defineProperties(prototype, {
        showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
        close: { configurable: true, value() { this.removeAttribute('open'); } },
    });
    restoreDialog = () => {
        for (const key of ['showModal', 'close']) {
            if (previous[key]) Object.defineProperty(prototype, key, previous[key]);
            else delete prototype[key];
        }
    };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restoreDialog();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function mount({ canManage = true, write, historical = false, paged = false } = {}) {
    const writes = [];
    let event = { ...job, ...(historical && {
        tool_id: 51, tool_name: null, assigned_to_id: 74, assigned_to_name: '原负责人', line_id: 61, workstation_id: 71,
    }) };
    const fetcher = vi.fn(async (url, options) => {
        const path = url.slice(base.length).split('?')[0];
        if (options.method) {
            writes.push([path, options.method, options.body ? JSON.parse(options.body) : null]);
            if (write) return write();
            if (path === '/events/12/start') event = { ...event, status: 'in_progress' };
            if (path === '/events/12/complete') event = { ...event, status: 'completed' };
            return Response.json({ ok: true, data: { generated_count: 2 } });
        }
        const data = {
            '/options': { can_manage: canManage, requires_type: true, workstation_types: [type], tools: [tool, soon] },
            '/calibration-alerts': { overdue_count: 1, due_soon_count: 1, alerts: [tool, soon] },
            '/tools': [tool, soon],
            '/schedules': [plan],
            '/events': [event],
        };
        const page = Number(new URL(url, location.origin).searchParams.get('page'));
        const meta = paged ? { page, last_page: 2, total: 26 } : undefined;
        return Response.json({ ok: true, data: data[path], meta });
    });
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(<MotionConfig reducedMotion="never"><MaintenancePage /></MotionConfig>));
    return { writes, fetcher };
}

function button(name) {
    return [...container.querySelectorAll('button')].find((element) => element.textContent.trim() === name);
}

async function click(name) {
    const element = button(name);
    expect(element, name).toBeDefined();
    await act(async () => { element.click(); });
}

async function change(name, value) {
    const field = container.querySelector(`[name="${name}"]`);
    expect(field, name).toBeTruthy();
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
        field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('工装与维保', () => {
    it('三个页签均按关键词搜索，切换页签重置搜索框', async () => {
        const { fetcher } = await mount();
        expect(container.querySelector('header.mes-page-heading--row h1').textContent).toBe('工装与维保');
        for (const [tab, path] of [['工装与计量仪器', '/tools'], ['校准与维保计划', '/schedules'], ['维保工单', '/events']]) {
            await click(tab);
            expect(container.querySelector('[name="q"]').value).toBe('');
            await change('q', '校准');
            expect(fetcher.mock.calls.some(([url]) => url.includes(path + '?page=1&q=' + encodeURIComponent('校准')))).toBe(true);
        }
    });

    it('编辑历史工单保留已停用或删除的对象与负责人，修改说明不回退筛选分页', async () => {
        const { writes } = await mount({ historical: true, paged: true });
        await click('维保工单');
        const status = container.querySelector('select');
        await act(async () => {
            status.value = 'pending';
            status.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await click('下一页');
        await click('编辑');
        const form = container.querySelector('dialog form');
        for (const [field, id] of Object.entries({ tool_id: 51, assigned_to_id: 74, line_id: 61, workstation_id: 71 })) {
            expect(form.elements[field].value).toBe(String(id));
        }
        expect(form.elements.description.tagName).toBe('TEXTAREA');
        await change('description', '检查历史设备');
        await click('保存');
        expect(writes[0]).toEqual(['/events/12', 'PATCH', { description: '检查历史设备' }]);
        expect(container.textContent).toContain('第 2 / 2 页');
        await click('删除');
        await click('确认删除');
        expect(container.textContent).toContain('第 1 / 2 页');
    });

    it('按提醒类型筛选全量工装，切换页签后仍可回到台账', async () => {
        await mount();
        expect(container.querySelectorAll('[role="tab"]')).toHaveLength(3);
        expect(container.textContent).toContain('计量与校准到期提醒');
        expect(container.querySelector('tbody').textContent).toContain('计量工位');
        await click('已超期 1 台');
        expect(container.querySelector('tbody').textContent).toContain(tool.name);
        expect(container.querySelector('tbody').textContent).not.toContain(soon.name);
        await click('7 天内到期 1 台');
        expect(container.querySelector('tbody').textContent).toContain(soon.name);
        await click('查看全部工装');
        expect(container.querySelectorAll('tbody tr')).toHaveLength(2);
        await click('校准与维保计划');
        expect(container.querySelector('tbody').textContent).toContain('每 3 个月');
        await click('维保工单');
        expect(container.querySelector('tbody').textContent).toContain(job.title);
        await click('工装与计量仪器');
        expect(container.querySelector('tbody').textContent).toContain(tool.code);
    });

    it('新建、编辑工装，删除前需要确认', async () => {
        const { writes } = await mount();
        await click('新建工装或仪器');
        await change('code', 'CAL-09');
        await change('name', '百分表');
        await change('workstation_type_id', '9');
        await change('next_service_at', '2027-03-04');
        await click('保存');
        expect(writes[0]).toEqual(['/tools', 'POST', expect.objectContaining({
            code: 'CAL-09', name: '百分表', workstation_type_id: 9, next_service_at: '2027-03-04', status: 'available',
        })]);
        await click('编辑');
        expect(container.querySelector('[name="next_service_at"]').value).toBe(tool.next_service_at);
        await change('name', '游标卡尺');
        await click('保存');
        expect(writes[1]).toEqual(['/tools/4', 'PATCH', { name: '游标卡尺' }]);
        await click('删除');
        expect(writes).toHaveLength(2);
        await click('确认删除');
        expect(writes[2]).toEqual(['/tools/4', 'DELETE', null]);
    });

    it('停用计划并显示生成数量', async () => {
        const { writes } = await mount();
        await click('校准与维保计划');
        await click('停用');
        await click('立即生成到期工单');
        expect(writes).toEqual([['/schedules/7/toggle-active', 'POST', null], ['/schedules/generate', 'POST', null]]);
        expect(container.textContent).toContain('已生成 2 张维保工单');
    });

    it('为仪器创建周期计划和临时工单，取消工单前需要确认', async () => {
        const { writes } = await mount();
        await click('校准与维保计划');
        await click('新建维保计划');
        await change('name', '季度校准');
        await change('tool_id', '4');
        await change('frequency', 'quarterly');
        await change('next_due_at', '2027-03-01T10:00');
        await click('保存');
        expect(writes[0]).toEqual(['/schedules', 'POST', expect.objectContaining({
            tool_id: 4, frequency: 'quarterly', interval_value: 1, lead_time_days: 0, is_active: true,
        })]);
        await click('维保工单');
        await click('新建维保工单');
        await change('title', '更换量爪');
        await change('tool_id', '4');
        await change('scheduled_at', '2027-02-03T11:00');
        await click('保存');
        expect(writes[1]).toEqual(['/events', 'POST', expect.objectContaining({
            tool_id: 4, title: '更换量爪', event_type: 'corrective',
        })]);
        await click('取消工单');
        expect(writes).toHaveLength(2);
        await click('确认取消');
        expect(writes[2]).toEqual(['/events/12/cancel', 'POST', null]);
    });

    it('按状态筛选，开始工单并登记处理说明、费用与下次校准日期', async () => {
        const { writes, fetcher } = await mount();
        await click('维保工单');
        const select = container.querySelector('select');
        await act(async () => {
            select.value = 'pending';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(fetcher.mock.calls.some(([url]) => url.includes('/events?page=1&status=pending'))).toBe(true);
        await act(async () => {
            select.value = '';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await click('开始执行');
        expect(writes[0]).toEqual(['/events/12/start', 'POST', null]);
        await click('完工登记');
        await change('resolution_notes', '已重新校准');
        await change('actual_cost', '35.50');
        await change('next_service_at', '2027-01-02');
        await click('确认完工');
        expect(writes[1]).toEqual(['/events/12/complete', 'POST', {
            resolution_notes: '已重新校准', actual_cost: 35.5, next_service_at: '2027-01-02',
        }]);
        expect(container.querySelector('tbody').textContent).toContain('已完工');
        expect(button('取消工单')).toBeUndefined();
    });

    it('在弹窗显示 422 字段错误并保留草稿', async () => {
        await mount({ write: () => Response.json({ ok: false, errors: { code: ['工装或仪器编码已存在，请使用其他编码。'] } }, { status: 422 }) });
        await click('编辑');
        await change('code', 'CAL-05');
        await click('保存');
        expect(container.querySelector('dialog [role="alert"]').textContent).toContain('编码已存在');
        expect(container.querySelector('[name="code"]').value).toBe('CAL-05');
    });

    it('只读质检可查看到期信息但不能修改记录', async () => {
        await mount({ canManage: false });
        await click('已超期 1 台');
        expect(button('新建工装或仪器')).toBeUndefined();
        expect(button('编辑')).toBeUndefined();
        await click('校准与维保计划');
        expect(button('立即生成到期工单')).toBeUndefined();
        await click('维保工单');
        expect(button('开始执行')).toBeUndefined();
    });
});
