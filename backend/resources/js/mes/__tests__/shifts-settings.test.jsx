// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ShiftsTab from '../pages/settings/ShiftsTab.jsx';

vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ user: { id: 4, tenant_id: null } }) }));

const api = '/api/mes/v1/settings/shifts';
const line = { id: 7, code: 'L07', name: '整机装配' };
const shift = {
    id: 9, name: '夜班', code: 'NIGHT', start_time: '20:00', end_time: '08:00', is_overnight: true,
    days_of_week: [1, 3, 7], line_id: line.id, line, scope: 'line', is_active: true, sort_order: 1, editable: true,
};

let container;
let root;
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

async function mount({ rows = [shift], meta, write } = {}) {
    const requests = vi.fn(async (url, options) => {
        if (options.method) return write?.(url, options) ?? Response.json({ ok: true, data: {} });
        return Response.json({
            ok: true, data: rows,
            meta: { page: 1, per_page: 25, total: rows.length, last_page: 1, lines: [line], can_manage: true, can_manage_global: true, ...meta },
        });
    });
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(<MotionConfig reducedMotion="never"><ShiftsTab /></MotionConfig>));
    return requests;
}

function button(name, scope = container) {
    return [...scope.querySelectorAll('button')].find((element) => element.textContent.trim() === name);
}

async function click(name, scope) {
    const target = button(name, scope);
    expect(target, name).toBeDefined();
    await act(async () => { target.click(); });
}

function field(name) {
    return [...container.querySelectorAll('label')].find((label) => label.textContent.trim() === name)?.control
        ?? container.querySelector(`input[aria-label="${name}"]`);
}

async function change(name, value) {
    const element = field(name);
    const { set } = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value');
    await act(async () => {
        set.call(element, value);
        element.dispatchEvent(new Event(element.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('班次时段设置', () => {
    it('显示跨午夜时间、生效星期、产线和状态，并按名称、产线和状态筛选', async () => {
        const requests = await mount();
        const row = container.querySelector('tbody tr');
        for (const text of ['NIGHT', '夜班', '整机装配', '20:00 - 08:00', '次日', '周一', '周三', '周日', '已启用']) {
            expect(row.textContent).toContain(text);
        }
        await change('搜索班次', 'NIGHT');
        await click('搜索');
        await change('产线筛选', '7');
        await change('状态筛选', '0');
        expect(requests.mock.lastCall[0]).toBe(`${api}?page=1&per_page=25&q=NIGHT&line_id=7&is_active=0`);
        await change('产线筛选', 'global');
        expect(requests.mock.lastCall[0]).toContain('scope=global&is_active=0');
        await click('查看全部');
        expect(requests.mock.lastCall[0]).toBe(`${api}?page=1&per_page=25`);
    });

    it('用工作日和单日按钮新建班次，保存期间防止重复提交', async () => {
        let finish;
        const write = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        await mount({ write });
        await click('新建班次');
        await change('班次名称', '白班');
        await change('班次编码', 'DAY');
        await change('适用产线', '7');
        await change('开始时间', '09:00');
        await change('结束时间', '18:00');
        await change('排序号', '2');
        await click('工作日');
        expect(button('周日').getAttribute('aria-pressed')).toBe('false');
        await click('周六');
        await click('保存班次');
        expect(button('保存中…').disabled).toBe(true);
        await click('保存中…');
        expect(write).toHaveBeenCalledTimes(1);
        const [url, request] = write.mock.calls[0];
        expect(url).toBe(api);
        expect(request.method).toBe('POST');
        expect(JSON.parse(request.body)).toEqual({
            name: '白班', code: 'DAY', line_id: 7, start_time: '09:00', end_time: '18:00',
            days_of_week: [1, 2, 3, 4, 5, 6], sort_order: 2, is_active: true,
        });
        await act(async () => { finish(Response.json({ ok: true, data: {} }, { status: 201 })); });
        expect(container.querySelector('dialog[open]')).toBeNull();
        expect(container.textContent).toContain('班次已创建。');
    });

    it('编辑仅提交修改字段，时间重叠时保留输入并在开始时间旁显示错误', async () => {
        const overlap = '该时段与同一范围内已启用的班次时间重叠，请调整起止时间。';
        const write = vi.fn(() => Response.json({
            ok: false, message: '请检查班次设置。', errors: { start_time: [overlap] },
        }, { status: 422 }));
        await mount({ write });
        await click('编辑');
        await change('开始时间', '19:30');
        await click('保存班次');
        expect(write).toHaveBeenCalledWith(`${api}/9`, expect.objectContaining({ method: 'PATCH', body: JSON.stringify({ start_time: '19:30' }) }));
        const start = field('开始时间');
        expect(start.value).toBe('19:30');
        expect(start.getAttribute('aria-invalid')).toBe('true');
        expect(document.getElementById(start.getAttribute('aria-describedby')).textContent).toBe(overlap);
        expect(button('保存班次').disabled).toBe(false);
    });

    it('停用和重新启用后刷新状态，删除前必须确认', async () => {
        const rows = [{ ...shift }];
        const write = vi.fn((url, options) => {
            if (options.method === 'DELETE') rows.pop();
            else rows[0].is_active = !rows[0].is_active;
        });
        await mount({ rows, write });
        await click('停用');
        expect(write).toHaveBeenCalledWith(`${api}/9/toggle-active`, expect.objectContaining({ method: 'POST' }));
        expect(container.querySelector('tbody').textContent).toContain('已停用');
        await click('启用');
        expect(container.querySelector('tbody').textContent).toContain('已启用');
        await click('删除');
        expect(write).toHaveBeenCalledTimes(2);
        const dialog = container.querySelector('dialog[open]');
        expect(dialog.textContent).toContain('夜班');
        await click('确认删除', dialog);
        expect(write).toHaveBeenLastCalledWith(`${api}/9`, expect.objectContaining({ method: 'DELETE' }));
        expect(container.querySelector('tbody').textContent).toContain('暂无记录');
    });

    it('重新启用冲突时展示具体原因，保留停用状态', async () => {
        const overlap = '该时段与同一范围内已启用的班次时间重叠，请调整起止时间。';
        await mount({
            rows: [{ ...shift, is_active: false }],
            write: () => Response.json({ ok: false, errors: { start_time: [overlap] } }, { status: 422 }),
        });
        await click('启用');
        expect(container.querySelector('[role="alert"]').textContent).toContain(overlap);
        expect(button('启用').disabled).toBe(false);
        expect(container.querySelector('tbody').textContent).toContain('已停用');
    });

    it('主管只读时隐藏全部写操作', async () => {
        await mount({ meta: { can_manage: false, can_manage_global: false } });
        expect(container.querySelector('tbody').textContent).toContain('夜班');
        for (const label of ['新建班次', '编辑', '启用', '停用', '删除']) expect(button(label)).toBeUndefined();
    });

    it('租户管理员可查看全厂班次，创建时必须指定产线', async () => {
        await mount({
            rows: [{ ...shift, scope: 'global', line: null, line_id: null, editable: false }],
            meta: { can_manage_global: false },
        });
        expect(container.querySelector('tbody').textContent).toContain('全厂通用');
        expect(button('编辑')).toBeUndefined();
        expect(button('删除')).toBeUndefined();
        await click('新建班次');
        expect(field('适用产线').textContent).not.toContain('全厂通用');
        expect(button('保存班次').disabled).toBe(true);
        await change('适用产线', '7');
        expect(button('保存班次').disabled).toBe(false);
    });
});
