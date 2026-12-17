// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import SettingsPage from '../pages/settings/SettingsPage.jsx';
import { CertificationsSettings } from '../pages/settings/CapabilitiesSettings.jsx';
import ShiftTimeReportTab from '../pages/settings/ShiftTimeReportTab.jsx';
import WallboardPage from '../pages/wallboard/WallboardPage.jsx';
import BatchUserEditor from '../pages/settings/BatchUserEditor.jsx';
import ShiftsTab from '../pages/settings/ShiftsTab.jsx';

const auth = vi.hoisted(() => ({}));
vi.mock('../lib/auth.jsx', async (original) => ({ ...await original(), useAuth: () => auth }));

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
    Object.assign(auth, { user: { id: 4, tenant_id: null }, role: 'admin', can: () => true });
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
    vi.useRealTimers();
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

const ok = (data, meta) => Response.json({ ok: true, data, meta });
const board = { business_date: '2026-12-17', lines: [{ line, shift }] };

async function show(component, path = '/') {
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}><MotionConfig reducedMotion="always">
        <ToastProvider>{component}</ToastProvider>
    </MotionConfig></MemoryRouter>));
}

describe('班次时段设置', () => {
    it('拒绝零时长和超出双库范围的排序号', async () => {
        const write = vi.fn();
        await mount({ write });
        await click('编辑');
        expect(field('排序号').max).toBe('32767');
        await change('结束时间', '20:00');
        await click('保存班次');
        expect(container.textContent).toContain('开始时间和结束时间不能相同');
        await change('结束时间', '08:00');
        await change('排序号', '32768');
        await click('保存班次');
        expect(container.textContent).toContain('排序号必须为 0 至 32767');
        expect(write).not.toHaveBeenCalled();
    });

    it('按工厂营业日标识过期证书，编辑保留人员、代码和证书编号', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-16T16:01:00Z'));
        const cert = { id: 21, user_id: 5, user_name: '赵工', cert_code: 'ELEC', cert_name: '电工证', cert_no: 'E-7', valid_until: '2026-12-16' };
        const writes = [];
        vi.stubGlobal('fetch', vi.fn(async (url, options) => {
            if (url.endsWith('/people')) return ok([{ id: 5, name: '赵工', username: 'Z5' }]);
            if (options.method === 'POST') { writes.push(JSON.parse(options.body)); return ok({}); }
            return ok([cert, { ...cert, id: 22, cert_code: 'WELD', valid_until: '2026-12-17' }], { factory_date: '2026-12-17' });
        }));
        await show(<CertificationsSettings />);
        expect(container.querySelector('tbody tr').textContent).toContain('已过期');
        expect(container.querySelector('tbody tr:last-child').textContent).toContain('有效');
        await click('编辑/续期');
        expect(field('员工').value).toBe('5');
        expect(field('资质代码').disabled).toBe(true);
        expect(field('证书编号（可选）').value).toBe('E-7');
        await change('有效期至', '2027-12-16');
        await click('保存资质证书');
        expect(writes).toEqual([{ user_id: 5, cert_code: 'ELEC', cert_name: '电工证', cert_no: 'E-7', valid_until: '2027-12-16' }]);
        await click('状态');
        const first = container.querySelector('tbody tr').textContent;
        await click('状态');
        expect(container.querySelector('tbody tr').textContent).not.toBe(first);
    });

    it('审计日志翻译对象、动作和字段，扩展类型也不泄漏类名', async () => {
        const rows = [
            { id: 1, entity_type: 'App\\Models\\StationTerminal', action: 'terminal_bound',
                changes: [{ field: 'workstation_id', before: 3, after: 4 }] },
            { id: 2, entity_type: 'App\\Models\\StationBadge', action: 'badge_assigned' },
            { id: 3, entity_type: 'App\\Models\\LinesideWarehouse', action: 'created' },
            { id: 4, entity_type: 'App\\Models\\NewType', action: 'custom_action' },
        ];
        vi.stubGlobal('fetch', vi.fn(async () => ok(rows)));
        await show(<SettingsPage />, '/settings?tab=audit');
        const audit = container.querySelector('table[aria-label="审计日志"]').textContent;
        for (const text of ['工位终端', '绑定工位终端', '工位编号', '发放工牌', '线边仓', '其他业务对象']) expect(audit).toContain(text);
        expect(audit).not.toMatch(/App|badge_assigned|workstation_id|terminal_bound|custom_action/);
    });

    it('系统配置权限可打开有服务端授权的管理页，不开放管理员专属账号接口', async () => {
        Object.assign(auth, { role: 'custom', can: (key) => key === 'manage system settings' });
        vi.stubGlobal('fetch', vi.fn(async () => ok([], { lines: [] })));
        await show(<SettingsPage />, '/settings?tab=shifts');
        const tabs = container.querySelector('[aria-label="设置模块"]').textContent;
        for (const text of ['班次设置', 'Webhook 回调', 'API 密钥', '标签模板', '回收站']) expect(tabs).toContain(text);
        expect(tabs).not.toContain('工作台账号与权限');
    });

    it('切换组织或用户时清除 PIN 状态、成功提示和未提交的输入', async () => {
        vi.stubGlobal('fetch', vi.fn(async (path, init) => path.endsWith('/account-pin')
            ? ok({ has_pin: init.method === 'PUT', pin_login_enabled: true }) : ok({ enabled: false })));
        await show(<SettingsPage />, '/settings?tab=security');
        await change('确认当前密码', 'fixture');
        await change('新 PIN 码（4–8 位数字）', '0123');
        await click('设置 PIN 码');
        expect(container.textContent).toContain('个人 PIN 登录码已保存');
        for (const actor of [{ id: 4, tenant_id: 2 }, { id: 7, tenant_id: 2 }]) {
            await change('新 PIN 码（4–8 位数字）', '4567');
            auth.user = actor;
            await show(<SettingsPage />, '/settings?tab=security');
            expect(container.textContent).toContain('个人 PIN 未设置');
            expect(container.textContent).not.toContain('个人 PIN 登录码已保存');
            expect(field('新 PIN 码（4–8 位数字）').value).toBe('');
        }
    });

    it('仅轮询筛选结果，暂停不读取，手动刷新两份数据并提示未排班', async () => {
        vi.useFakeTimers();
        const requests = vi.fn(async (path) => ok(path.includes('shift=') ? { ...board, lines: [] } : board));
        vi.stubGlobal('fetch', requests);
        await show(<WallboardPage />);
        await change('产线', '7');
        expect(requests).toHaveBeenCalledTimes(2);
        await act(async () => vi.advanceTimersByTimeAsync(15000));
        expect(requests).toHaveBeenCalledTimes(3);
        expect(requests.mock.lastCall[0]).toContain('line_id=7');
        await click('暂停轮询');
        await act(async () => vi.advanceTimersByTimeAsync(30000));
        expect(requests).toHaveBeenCalledTimes(3);
        await click('手动刷新');
        expect(requests).toHaveBeenCalledTimes(5);
        expect(requests.mock.calls.slice(-2).map(([path]) => path)).toEqual(['/api/mes/v1/wallboard', '/api/mes/v1/wallboard?line_id=7']);
        await change('班次', '白班');
        expect(container.textContent).toContain('未安排“白班”');
        expect(container.querySelector('[role="alert"]')).toBeNull();
    });

    it('按当前版本保存出勤，提示成功并刷新产线目录和筛选结果', async () => {
        const snapshot = { ...board, lines: [{ line, shift, staffing: { crew_multiplier: 3, version: 4 } }] };
        const fetcher = vi.fn(async (path, init) => init.method === 'PUT' ? ok({ version: 5 }) : ok(snapshot));
        vi.stubGlobal('fetch', fetcher);
        await show(<WallboardPage />);
        await change('产线', '7');
        await click('班组出勤填报');
        expect(field('工时系数').value).toBe('3.000');
        await change('工时系数', '2.5');
        await click('保存出勤');
        const [, save] = fetcher.mock.calls.find(([, options]) => options.method === 'PUT');
        expect(JSON.parse(save.body)).toMatchObject({ line_id: 7, shift_id: 9, crew_multiplier: '2.500', version: 4 });
        expect(save.headers.get('Idempotency-Key')).toBeTruthy();
        expect(container.textContent).toContain('班组出勤已保存。');
        expect(fetcher.mock.calls.slice(-2).map(([path]) => path)).toEqual(['/api/mes/v1/wallboard', '/api/mes/v1/wallboard?line_id=7']);
    });

    it('班报下载链接与已应用的产线、生产日期和班次一致', async () => {
        const directory = { ...board, lines: [...board.lines, { line: { ...line, id: 8 } }] };
        vi.stubGlobal('fetch', vi.fn(async (path) => ok(path.endsWith('/wallboard') ? directory : { line, shifts: [] })));
        await show(<ShiftTimeReportTab />);
        const links = () => [...container.querySelectorAll('a[download]')];
        expect(links().map((item) => item.textContent.trim())).toEqual(['导出 Excel', '导出 CSV']);
        await change('班次', ' 夜班 & 组装 ');
        const path = '/api/mes/v1/reports/shift-time/export?';
        expect(links()[0].getAttribute('href')).toBe(path + 'line_id=7&business_date=2026-12-17&format=xlsx');
        await click('应用班次');
        await change('产线', '8');
        await change('生产日期', '2026-12-18');
        await change('班次', '早班');
        for (const [index, format] of ['xlsx', 'csv'].entries()) {
            const params = new URLSearchParams({ line_id: 8, business_date: '2026-12-18', shift: '夜班 & 组装', format });
            expect(links()[index].getAttribute('href')).toBe(path + params);
        }
    });

    it('缺少可用产线或生产日期时不提供下载地址', async () => {
        for (const directory of [{ ...board, lines: [] }, { ...board, business_date: null }]) {
            vi.stubGlobal('fetch', vi.fn(async () => ok(directory)));
            await show(<ShiftTimeReportTab key={directory.lines.length} />);
            expect(container.querySelectorAll('a[download][aria-disabled="true"]:not([href])')).toHaveLength(2);
        }
    });

    it('独立主管须填写驳回原因，校验错误可直接修改重试，切换租户重置表单', async () => {
        const pending = { id: 21, user_id: 7, requested_by: 8, user_name: '李工', requested_by_name: '王工',
            workstation_code: 'WS-01', work_order_no: 'WO-2', serial_no: 'SN-2', reason: '漏记' };
        const writes = [];
        vi.stubGlobal('fetch', vi.fn(async (path, options) => {
            if (path.endsWith('/wallboard')) return ok(board);
            if (options.method === 'POST') {
                writes.push([path, JSON.parse(options.body)]);
                if (writes.length === 1) return Response.json({ errors: { note: ['原因不够具体'] } }, { status: 422 });
                return ok({});
            }
            const night = { id: shift.id, name: shift.name, start: '2026-12-17T20:00:00+08:00', end: '2026-12-18T08:00:00+08:00' };
            return ok({ line, shifts: [{ shift: night, segments: [{ id: 9, user_id: 7 }] }],
                pending_corrections: writes.length === 2 ? [] : [pending, { ...pending, id: 22, requested_by: 4 }] });
        }));
        await show(<ShiftTimeReportTab />);
        for (const label of ['李工', '王工', 'WS-01', 'WO-2', 'SN-2']) expect(container.textContent).toContain(label);
        expect([...container.querySelectorAll('button')].filter((item) => item.textContent === '驳回')).toHaveLength(1);
        await click('驳回');
        await click('确认驳回');
        expect(container.textContent).toContain('请填写驳回原因');
        expect(writes).toHaveLength(0);
        await change('驳回原因', '待核实');
        await click('确认驳回');
        expect(container.textContent).toContain('原因不够具体');
        await change('驳回原因', '  与交接记录不一致  ');
        await click('确认驳回');
        expect(writes.at(-1)).toEqual(['/api/mes/v1/reports/shift-time/corrections/21/reject', { note: '与交接记录不一致' }]);
        expect(button('驳回')).toBeUndefined();
        await change('补正原因', '暂存');
        auth.user = { id: 4, tenant_id: 3 };
        auth.can = (key) => key === 'execution.operate';
        await show(<ShiftTimeReportTab />);
        expect(field('补正原因').value).toBe('');
        expect(button('发起补正')).toBeUndefined();
    });

    it('上传 CSV 自动解析并清理空白，提交失败后在底部展示行号', async () => {
        const requests = vi.fn(async () => Response.json({ errors: { 'users.0.username': ['账号已存在'] } }, { status: 422 }));
        vi.stubGlobal('fetch', requests);
        await show(<BatchUserEditor roles={[]} catalog={{ lines: [], stations: [] }} />);
        await change('统一初始密码', ' initial ');
        await click('文本粘贴 / CSV 导入');
        const input = field('上传 CSV 文件');
        Object.defineProperty(input, 'files', { value: [{ text: async () => ' 姓名 ,登录账号,邮箱,密码\n 李工 , user1 , , sample ' }] });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        expect(field('第 1 行 姓名').value).toBe('李工');
        await click('注册用户');
        expect(JSON.parse(requests.mock.lastCall[1].body)).toMatchObject({
            default_password: 'initial', users: [{ name: '李工', username: 'user1', email: null, password: 'sample' }],
        });
        expect(button('注册用户').previousElementSibling.textContent).toContain('第 1 行 登录账号：账号已存在');
    });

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
