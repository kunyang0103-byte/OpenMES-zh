// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import QualityAnalyticsTab from '../pages/quality/QualityAnalyticsTab.jsx';

const overview = '/api/mes/v1/quality/analytics/overview';
const reasons = '/api/mes/v1/quality/scrap-reasons';
const reason = { id: 9, code: 'M01', name: '原料开裂', category: 'material', description: null, sort_order: 0, is_active: true };
const report = {
    lines: [{ id: 7, code: 'L07', name: '总装线' }],
    fpy: {
        fpy_rate: 62.5, total_units: 8, first_pass_units: 5, scrapped_units: 1,
        daily_trend: [{ date: '2026-12-01', total_units: 8, first_pass_units: 5, fpy_rate: 62.5, defective_units: 3, reworked_units: 2, scrapped_units: 1, scrap_qty: 16 }],
    },
    ncr: {
        iqc: { total: 5, inspected: 5, passed: 4, pass_rate: 80, dispositions: { accept: 4, accept_with_deviation: 1, reject: 0 } },
        bad_parts: { total: 3, in_progress: 1, closed: 2, cancelled: 0,
            top_materials: [{ name: 'M-42', count: 2 }], top_reasons: [{ name: '接触不良', count: 3 }] },
        issues_pareto: [{ name: '外观异常', count: 3, pct: 75, cumulative_pct: 75 }],
        overdue_actions_count: 2,
    },
    scrap: { total_qty: 16, total_entries: 3,
        by_reason: [{ name: '毛刺超差', qty: 16, pct: 100, cumulative_pct: 100 }],
        by_category: [{ category: 'machine', qty: 16, pct: 100 }],
        by_line: [{ line_name: '总装线', qty: 16, pct: 100 }] },
};

let root;
let container;
let restoreDialog;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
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
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

async function mount({ readOnly = false, write, data = report } = {}) {
    const onChange = vi.fn();
    const requests = vi.fn(async (url, options) => {
        if (options.method) return write(url, options);
        if (url.startsWith(overview)) return Response.json({ ok: true, data: { ...data, can_manage_reasons: !readOnly } });
        if (url.startsWith(reasons)) return Response.json({ ok: true, data: [reason], meta: { page: 1, last_page: 1, read_only: readOnly } });
        throw new Error('意外的请求');
    });
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(<MotionConfig reducedMotion="never"><QualityAnalyticsTab onChange={onChange} /></MotionConfig>));
    return { requests, onChange };
}

function button(label) {
    return [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
}

async function click(label) {
    const target = button(label);
    expect(target, label).toBeDefined();
    await act(async () => { target.click(); });
}

function field(label) {
    return [...container.querySelectorAll('label')].find((node) => node.textContent.trim() === label)?.control;
}

async function change(label, value) {
    const target = field(label);
    const { set } = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(target), 'value');
    await act(async () => {
        set.call(target, value);
        target.dispatchEvent(new Event(target.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('质量统计分析', () => {
    it('展示四项指标、异常与报废占比、坏件排行和逐日趋势', async () => {
        await mount();
        expect([...container.querySelectorAll('.mes-kpi strong')].map((node) => node.textContent)).toEqual(['62.5%', '80%', '1 / 3', '16']);
        expect(container.querySelector('progress[aria-label="外观异常"]').value).toBe(75);
        expect(container.querySelector('progress[aria-label="毛刺超差"]').value).toBe(100);
        for (const text of ['累计 75%', '接触不良', 'M-42', '机 · 设备', '当前逾期未闭合措施 2 项']) {
            expect(container.textContent).toContain(text);
        }
        const row = container.querySelector('table[aria-label="每日直通与报废趋势"] tbody tr');
        expect([...row.cells].map((cell) => cell.textContent)).toEqual(['2026-12-01', '8', '5', '62.5%', '2', '3', '1', '16']);
    });

    it('更改日期、产线和快捷区间会重新查询，刷新保留筛选', async () => {
        const { requests } = await mount();
        const latest = () => new URL(requests.mock.lastCall[0], location.origin);
        await change('开始日期', '2026-12-01');
        await change('结束日期', '2026-12-08');
        await change('产线', '7');
        expect(latest().pathname).toBe(overview);
        expect(Object.fromEntries(latest().searchParams)).toEqual({ from: '2026-12-01', to: '2026-12-08', line_id: '7' });
        await click('近 7 天');
        const week = latest().searchParams;
        expect(Date.parse(week.get('to')) - Date.parse(week.get('from'))).toBe(6 * 86400000);
        expect(week.get('line_id')).toBe('7');
        await click('本月');
        expect(latest().searchParams.get('from')).toMatch(/-01$/);
        const count = requests.mock.calls.length;
        const path = latest().href;
        await click('刷新');
        expect(requests).toHaveBeenCalledTimes(count + 1);
        expect(latest().href).toBe(path);
    });

    it('创建遇到 422 保留输入，改正后提交并通知工作台', async () => {
        const write = vi.fn().mockResolvedValueOnce(Response.json({ message: '校验失败', errors: { code: ['报废原因编码已存在。'] } }, { status: 422 }))
            .mockResolvedValueOnce(Response.json({ ok: true, data: { id: 12 } }, { status: 201 }));
        const { onChange } = await mount({ write });
        await click('新建报废原因');
        await change('原因编码', 'M01');
        await change('原因名称', '夹具磨损');
        await change('5M 分类', 'machine');
        await click('保存原因');
        expect(container.querySelector('[role="alert"]').textContent).toContain('报废原因编码已存在。');
        expect(field('原因名称').value).toBe('夹具磨损');
        expect(onChange).not.toHaveBeenCalled();
        await change('原因编码', 'M02');
        await click('保存原因');
        const [url, options] = write.mock.lastCall;
        expect(url).toBe(reasons);
        expect(options.method).toBe('POST');
        expect(JSON.parse(options.body)).toEqual({ code: 'M02', name: '夹具磨损', category: 'machine', description: null, sort_order: 0, is_active: true });
        expect(onChange).toHaveBeenCalledOnce();
        expect(container.textContent).toContain('报废原因已保存');
    });

    it('编辑、停用和确认删除使用对应接口，引用冲突显示中文提示', async () => {
        const write = vi.fn(async (url, options) => options.method === 'DELETE'
            ? Response.json({ message: '该报废原因已被报废记录引用，无法删除，请改为停用。' }, { status: 422 })
            : Response.json({ ok: true, data: reason }));
        const { onChange } = await mount({ write });
        await click('编辑');
        await change('原因名称', '原料裂纹');
        await click('保存原因');
        expect(write.mock.lastCall[0]).toBe(`${reasons}/9`);
        expect(write.mock.lastCall[1].method).toBe('PATCH');
        expect(JSON.parse(write.mock.lastCall[1].body).name).toBe('原料裂纹');
        await click('停用');
        expect(write.mock.lastCall[0]).toBe(`${reasons}/9/toggle-active`);
        await click('删除');
        expect(write).toHaveBeenCalledTimes(2);
        await click('确认删除');
        expect(write.mock.lastCall[1].method).toBe('DELETE');
        expect(container.querySelector('[role="alert"]').textContent).toContain('请改为停用');
        expect(onChange).toHaveBeenCalledTimes(2);
    });

    it('确认删除成功后重新加载字典，空分母不会显示成零合格率', async () => {
        const write = vi.fn(async () => Response.json({ ok: true, data: { deleted: true } }));
        const { requests, onChange } = await mount({ write, data: { ...report, fpy: { ...report.fpy, fpy_rate: null } } });
        expect(container.querySelector('.mes-kpi strong').textContent).toBe('—');
        await click('删除');
        await click('确认删除');
        expect(write).toHaveBeenCalledWith(`${reasons}/9`, expect.objectContaining({ method: 'DELETE' }));
        expect(requests.mock.calls.filter(([url, options]) => url.startsWith(reasons) && !options.method)).toHaveLength(2);
        expect(onChange).toHaveBeenCalledOnce();
        expect(container.textContent).toContain('报废原因已删除');
    });

    it('只读账号可以筛选字典，隐藏所有维护入口', async () => {
        const { requests } = await mount({ readOnly: true });
        expect(container.textContent).toContain('只读');
        expect(container.textContent).toContain('料 · 材料');
        expect(container.textContent).toContain('已启用');
        for (const label of ['新建报废原因', '编辑', '停用', '启用', '删除']) expect(button(label)).toBeUndefined();
        await change('分类筛选', 'material');
        await change('状态筛选', '0');
        expect(requests.mock.lastCall[0]).toContain('category=material&is_active=0');
    });
});
