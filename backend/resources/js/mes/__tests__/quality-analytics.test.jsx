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

async function mount({ readOnly = false, write, data = report, overviewError = false } = {}) {
    const onChange = vi.fn();
    const requests = vi.fn(async (url, options) => {
        if (options.method) return write(url, options);
        if (url.startsWith(overview) && overviewError) return Response.json({ message: '统计暂不可用' }, { status: 503 });
        if (url.startsWith(overview)) return Response.json({ ok: true, data: { ...data, can_manage_reasons: !readOnly } });
        if (url.startsWith(reasons)) return Response.json({ ok: true, data: [reason], meta: { page: 1, last_page: 1, read_only: readOnly, can_manage_reasons: !readOnly } });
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

    it('统计接口异常时仍按字典权限维护原因并保留草稿', async () => {
        await mount({ overviewError: true });
        await click('新建报废原因');
        await change('原因名称', '端子变形');
        expect(field('原因名称').value).toBe('端子变形');
        expect(button('保存原因')).toBeDefined();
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

    it('将默认英文问题类型与报废/停机原因映射为中文展示，且不影响编辑表单原值', async () => {
        const seededReasons = [
            { id: 1, code: 'DIM-OOS', name: 'Dimension out of spec', category: 'method', description: null, sort_order: 0, is_active: true },
            { id: 2, code: 'SURF-DEF', name: 'Surface defect', category: 'material', description: null, sort_order: 1, is_active: true },
            { id: 3, code: 'WRONG-MAT', name: 'Wrong material', category: 'material', description: null, sort_order: 2, is_active: true },
            { id: 4, code: 'MACH-FAIL', name: 'Machine malfunction', category: 'machine', description: null, sort_order: 3, is_active: true },
            { id: 5, code: 'OP-ERR', name: 'Operator error', category: 'man', description: null, sort_order: 4, is_active: true },
        ];
        const englishReport = {
            ...report,
            ncr: {
                ...report.ncr,
                issues_pareto: [
                    { issue_type_id: 1, name: 'Material Defect', count: 5, pct: 20, cumulative_pct: 20 },
                    { issue_type_id: 2, name: 'Material Shortage', count: 4, pct: 16, cumulative_pct: 36 },
                    { issue_type_id: 3, name: 'Tool / Equipment Failure', count: 3, pct: 12, cumulative_pct: 48 },
                    { issue_type_id: 4, name: 'Quality Issue', count: 2, pct: 8, cumulative_pct: 56 },
                    { issue_type_id: 5, name: 'Process Clarification Required', count: 2, pct: 8, cumulative_pct: 64 },
                    { issue_type_id: 6, name: 'Safety Concern', count: 2, pct: 8, cumulative_pct: 72 },
                    { issue_type_id: 7, name: 'Measurement / Dimension Error', count: 2, pct: 8, cumulative_pct: 80 },
                    { issue_type_id: 8, name: 'Operator Assistance Required', count: 2, pct: 8, cumulative_pct: 88 },
                    { issue_type_id: 9, name: 'Inbound Quality — Inspection Failed', count: 1, pct: 4, cumulative_pct: 92 },
                    { issue_type_id: 10, name: 'In-process Quality — Control Failed', count: 1, pct: 4, cumulative_pct: 96 },
                    { issue_type_id: 11, name: 'Other Issue', count: 1, pct: 4, cumulative_pct: 100 },
                ],
                bad_parts: {
                    ...report.ncr.bad_parts,
                    top_reasons: [{ name: 'Quality Issue / Rework', count: 3 }],
                },
            },
            scrap: {
                ...report.scrap,
                by_reason: [
                    { scrap_reason_id: 1, name: 'Dimension out of spec', qty: 6, pct: 37.5, cumulative_pct: 37.5 },
                    { scrap_reason_id: 2, name: 'Surface defect', qty: 4, pct: 25, cumulative_pct: 62.5 },
                    { scrap_reason_id: 3, name: 'Wrong material', qty: 3, pct: 18.8, cumulative_pct: 81.3 },
                    { scrap_reason_id: 4, name: 'Machine malfunction', qty: 2, pct: 12.5, cumulative_pct: 93.8 },
                    { scrap_reason_id: 5, name: 'Operator error', qty: 1, pct: 6.2, cumulative_pct: 100 },
                ],
            },
        };
        const requests = vi.fn(async (url) => {
            if (url.startsWith(overview)) return Response.json({ ok: true, data: { ...englishReport, can_manage_reasons: true } });
            if (url.startsWith(reasons)) return Response.json({ ok: true, data: seededReasons, meta: { page: 1, last_page: 1, read_only: false, can_manage_reasons: true } });
            throw new Error('意外的请求');
        });
        vi.stubGlobal('fetch', requests);
        await act(async () => root.render(<MotionConfig reducedMotion="never"><QualityAnalyticsTab /></MotionConfig>));

        const expectedLabels = [
            '来料缺陷', '物料短缺', '工装/设备故障', '质量异常', '工艺待确认', '安全隐患',
            '尺寸/测量偏差', '需要作业协助', '来料检验不合格', '过程质控不合格', '其他异常',
            '质量问题/返工', '尺寸超差', '外观缺陷', '错料', '设备故障', '操作失误',
        ];
        for (const label of expectedLabels) {
            expect(container.querySelector(`progress[aria-label="${label}"]`), label).toBeTruthy();
        }
        const dictTable = container.querySelector('table[aria-label="报废原因字典"]');
        expect([...dictTable.querySelectorAll('tbody tr')].map((row) => row.cells[1].textContent)).toEqual([
            '尺寸超差', '外观缺陷', '错料', '设备故障', '操作失误',
        ]);
        expect(dictTable.textContent).not.toContain('Dimension out of spec');

        await act(async () => { dictTable.querySelector('tbody tr button').click(); });
        expect(field('原因名称').value).toBe('Dimension out of spec');
    });
});
