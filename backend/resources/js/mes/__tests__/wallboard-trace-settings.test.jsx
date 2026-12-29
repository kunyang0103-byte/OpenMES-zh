// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AnimatedDrawer } from '../components/MotionPrimitives.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import * as navigation from '../lib/navigation.js';
import HomeOverviewPage from '../pages/home/HomeOverviewPage.jsx';
import SettingsPage from '../pages/settings/SettingsPage.jsx';
import ShiftTimeReportTab from '../pages/settings/ShiftTimeReportTab.jsx';
import TracePage from '../pages/trace/TracePage.jsx';
import JsonImportModal from '../pages/wallboard/JsonImportModal.jsx';
import StaffingDrawer from '../pages/wallboard/StaffingDrawer.jsx';
import WallboardPage from '../pages/wallboard/WallboardPage.jsx';

const date = '2026-12-06';
const stamp = `${date}T17:26:00+08:00`;
const apiRoot = '/api/mes/v1';
const line = { id: 7, name: '整机装配', code: 'L07' };
const shift = { id: 3, name: '白班', start: `${date}T08:00:00+08:00`, end: `${date}T20:00:00+08:00` };
const staffing = { line_id: 7, shift_id: 3, business_date: date, planned_headcount: 12, actual_headcount: 10, crew_multiplier: 3, target_output: 500, notes: '', version: 528021321 };
const lineSnapshot = {
    line, shift, staffing, status: 'running', planned_headcount: 12, actual_headcount: 10, crew_multiplier: 3,
    evaluated_units: 40, first_pass_units: 39, planned_output: 500, good_output_today: 380, wip_units_count: 54,
    open_holds: 2, ng_or_held_count: 3, active_stations_count: 4, total_stations_count: 6,
    recorded_man_hours: 21, crew_adjusted_man_hours: 63, active_work_orders: [{ id: 1, order_no: 'WO-8801' }],
    bottlenecks: [{ work_order_id: 1, step_no: 2, name: '主板扭矩', waiting_units: 5, open_units: 2, held_units: 1, longest_elapsed_seconds: 720 }],
};
const board = { business_date: date, as_of: stamp, lines: [lineSnapshot] };
const ok = (data, meta) => Response.json({ ok: true, data, meta });
const terminalPath = `${apiRoot}/settings/terminals`;
const usersPath = `${apiRoot}/settings/users`;
const userCraftsPath = `${apiRoot}/settings/user-crafts`;
const craftsPath = `${apiRoot}/settings/crafts`;
const workersPath = `${apiRoot}/settings/workers`;
const rolesPath = `${apiRoot}/settings/roles?per_page=100`;
const workbenchListPath = `${usersPath}?page=1&per_page=25&access_mode=workbench`;
const roles = ['Admin', 'Supervisor', 'After Sales', 'Operator', 'Tester', 'Warehouse Manager'].map((name, index) => ({ id: index + 1, name }));
const wiring = { id: 52, name: '电气接线', description: null, user_count: 1 };
const testing = { id: 53, name: '耐压测试', description: '成品检验', user_count: 0 };
const worker = {
    user_id: 12, name: '终检员工', username: 'G012', employee_code: 'G012', workbench_login_enabled: false,
    badge_assigned: true, badge_eligible: true, can_operate_station: true, can_material_sign: false, can_countersign: true,
    lines: [line], line_ids: [line.id], craft_ids: [], crafts: [],
    certifications: [{ id: 1, cert_name: '电工证', cert_no: 'E-001', valid_until: '2029-12-31' }],
};
const roster = (items = [worker], canManage = true) => ({ items, lines: [line], crafts: [wiring, testing], can_manage_workers: canManage });
const station = { id: 6, name: '终检', code: 'ST-6', line_id: 7, execution_capacity: 3 };
const terminals = [
    { id: 31, label: 'ST-6-PC1', active_worker: { id: 12, name: '在岗员工' }, expires_at: stamp },
    { id: 42, label: 'ST-6-PC2', active_worker: null, expires_at: '2026-12-29T08:00:00+08:00' },
];

function terminalRoster(browserId = null, bindings = terminals) {
    return {
        lines: [line], workers: [],
        this_browser_terminal_id: browserId, this_browser_station: browserId === null ? null : station.id,
        stations: [{
            station, bound: bindings.length > 0, bound_count: bindings.length,
            terminals: bindings.map((terminal) => ({ ...terminal, is_this_browser: terminal.id === browserId })),
        }],
    };
}

let container;
let root;
let restoreProperties;

function setProperty(object, property, descriptor) {
    const previous = Object.getOwnPropertyDescriptor(object, property);
    Object.defineProperty(object, property, { configurable: true, ...descriptor });
    restoreProperties.push(() => {
        if (previous) Object.defineProperty(object, property, previous);
        else delete object[property];
    });
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    restoreProperties = [];
    setProperty(HTMLDialogElement.prototype, 'showModal', { value() { this.setAttribute('open', ''); } });
    setProperty(HTMLDialogElement.prototype, 'close', { value() { this.removeAttribute('open'); } });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restoreProperties.reverse().forEach((restore) => restore());
    vi.restoreAllMocks();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

function TestLocation() {
    const location = useLocation();
    return <output aria-label="路由">{location.pathname}{location.search}</output>;
}

describe('发号规则设置', () => {
    const endpoint = `${apiRoot}/settings/lot-sequences`;
    const product = { id: 2, code: 'CDU125', name: '控制器', is_active: true };
    const options = {
        products: [product],
        pattern_tokens: [
            { token: 'year2', label: '两位年份', example: '26' },
            { token: 'month', label: '两位月份', example: '12' },
            { token: 'seq', label: '流水号', example: '0001' },
            { token: 'product', label: '产品型号编码', example: 'PT-01' },
            { token: 'project', label: '工单 ERP 项目号', example: 'PRJ-01' },
        ],
        purposes: { unit_serial: '成品序列号（SN）', process_serial: '过程序列号（PSN）', lot: '生产批次号（LOT）', material_serial: '原料核心件序列号（MSN）' },
        reset_periods: { none: '不重置', monthly: '按月重置' },
    };
    const drawer = () => container.querySelector('dialog[open]');

    it('预览项目号只用于预览，原料发号不展示产品或项目变量', async () => {
        vi.useFakeTimers();
        const previews = [];
        let saved;
        await mount(<SettingsPage />, (url, request) => {
            if (url === `${endpoint}/options`) return ok(options);
            if (url === `${endpoint}/preview`) {
                const input = JSON.parse(request.body);
                previews.push(input);
                return ok({ preview: `${input.project_code?.toUpperCase()}-0001` });
            }
            if (url === endpoint) saved = JSON.parse(request.body);
            return ok([]);
        }, { path: '/settings?tab=lot-sequences&purpose=unit_serial&create=1', roles: ['Admin'], permissions: [] });
        await change(field('规则名称', drawer()), '项目规则');
        await change(field('编码模板', drawer()), '[project]-[seq]');
        expect(field('预览项目号', drawer()).value).toBe('PRJ-01');
        await act(() => vi.advanceTimersByTimeAsync(250));
        expect(previews.at(-1).project_code).toBe('PRJ-01');
        await change(field('预览项目号', drawer()), ' p-02 ');
        await act(() => vi.advanceTimersByTimeAsync(250));
        expect(previews.at(-1).project_code).toBe('p-02');
        expect(drawer().textContent).toContain('P-02-0001');
        await change(field('发号类型', drawer()), 'material_serial');
        expect(drawer().textContent).not.toContain('预览项目号');
        const labels = [...drawer().querySelectorAll('button')].map((element) => element.textContent);
        expect(labels).not.toContain('[product]');
        expect(labels).not.toContain('[project]');
        await change(field('发号类型', drawer()), 'unit_serial');
        await click('保存规则', drawer());
        expect(saved.pattern).toBe('[project]-[seq]');
        expect(saved).not.toHaveProperty('project_code');
    });

    it('honors an Admin deep link, previews adjacent tokens, and creates the rule without re-opening the drawer', async () => {
        vi.useFakeTimers();
        const listPath = `${endpoint}?page=1&per_page=25&purpose=unit_serial&scope=product&product_type_id=2`;
        let rows = [];
        const requests = await mount(<SettingsPage />, (url, request) => {
            if (url === `${endpoint}/options`) return ok(options);
            if (url === listPath || url === `${endpoint}?page=1&per_page=25`) return ok(rows);
            if (url === `${endpoint}/preview`) {
                expect(request.method).toBe('POST');
                expect(JSON.parse(request.body)).toEqual({
                    pattern: 'CDU125-[year2][month]-[seq]', prefix: null, suffix: null, year_prefix: false, pad_size: 4, next_number: 1, product_type_id: 2,
                });
                return ok({ preview: 'CDU125-2612-0001' });
            }
            if (url.endsWith('/settings/terminals')) return ok({ stations: [], workers: [], lines: [] });
            expect(url).toBe(endpoint);
            expect(request.method).toBe('POST');
            const body = JSON.parse(request.body);
            expect(body).toEqual({
                name: '控制器成品规则', product_type_id: 2, purpose: 'unit_serial', pattern: 'CDU125-[year2][month]-[seq]', prefix: '',
                suffix: null, year_prefix: false, pad_size: 4, next_number: 1, reset_period: 'none',
            });
            rows = [{ id: 40, ...body, product_type: product, mode: 'pattern', next_preview: 'CDU125-2612-0001' }];
            return ok(rows[0]);
        }, { path: '/settings?tab=lot-sequences&product_id=2&purpose=unit_serial&create=1', roles: ['Admin'], permissions: [] });

        expect(container.querySelector('[role="tab"][aria-selected="true"]').textContent).toBe('发号规则');
        expect(field('适用产品筛选').value).toBe('2');
        expect(field('适用产品', drawer()).value).toBe('2');
        expect(field('发号类型', drawer()).value).toBe('unit_serial');
        await change(field('规则名称', drawer()), '控制器成品规则');
        const input = field('编码模板', drawer());
        await change(input, 'CDU125--[seq]');
        input.setSelectionRange(7, 7);
        await click('[year2]', drawer());
        await click('[month]', drawer());
        input.setSelectionRange(input.value.length - 5, input.value.length);
        await click('[seq]', drawer());
        expect(input.value).toBe('CDU125-[year2][month]-[seq]');
        await act(() => vi.advanceTimersByTimeAsync(249));
        expect(requests.mock.calls.filter(([url]) => url.endsWith('/preview'))).toHaveLength(0);
        await act(() => vi.advanceTimersByTimeAsync(1));
        expect(drawer().textContent).toContain('下一发号预览：CDU125-2612-0001');
        await click('保存规则', drawer());
        expect(drawer()).toBeNull();
        expect(container.querySelector('table[aria-label="发号规则"]').textContent).toContain('控制器成品规则');
        expect(requests.mock.calls.filter(([url]) => url === listPath)).toHaveLength(2);
        await click('工位终端');
        expect(container.querySelector('output[aria-label="路由"]').textContent).toBe('/settings?tab=terminals');
        await click('发号规则');
        expect(drawer()).toBeNull();
        expect(container.querySelector('output[aria-label="路由"]').textContent).toBe('/settings?tab=lot-sequences');
        expect(container.querySelector('table[aria-label="发号规则"]').textContent).toContain('控制器成品规则');
    });

    it('opens by default for an Engineer, preserves a rejected draft, and removes the rule after confirmation', async () => {
        let rows = [{
            id: 40, name: '控制器成品规则', product_type_id: 2, product_type: { ...product, is_active: false },
            purpose: 'unit_serial', mode: 'pattern', pattern: '[product]-[seq]', prefix: '', suffix: null,
            pad_size: 4, next_number: 1, year_prefix: false, reset_period: 'none', next_preview: 'CDU125-0001',
        }];
        let attempts = 0;
        const requests = await mount(<SettingsPage />, (url, request) => {
            if (url === `${endpoint}/options`) return ok({ ...options, products: [] });
            if (url.startsWith(`${endpoint}?`)) return ok(rows);
            if (url.endsWith('/preview')) return ok({ preview: 'KEEP-0001' });
            expect(url).toBe(`${endpoint}/40`);
            if (request.method === 'PATCH') {
                const body = JSON.parse(request.body);
                expect(body).toEqual({ pattern: null, prefix: 'KEEP' });
                if (++attempts === 1) {
                    return Response.json({ ok: false, message: '提交有误。', errors: { prefix: ['前缀暂不可用，请重试。'] } }, { status: 422 });
                }
                rows = [{ ...rows[0], ...body, mode: 'simple', next_preview: 'KEEP-0001' }];
                return ok(rows[0]);
            }
            expect(request.method).toBe('DELETE');
            rows = [];
            return ok({ id: 40, deleted: true });
        }, { path: '/settings', roles: ['Engineer'], permissions: ['execution.engineer'] });

        expect(container.querySelector('[role="tab"][aria-selected="true"]').textContent).toBe('发号规则');
        expect(container.textContent).toContain('已停用');
        await click('编辑');
        expect(field('适用产品', drawer()).value).toBe('2');
        await click('简单前缀模式', drawer());
        await change(field('前缀', drawer()), 'KEEP');
        await click('保存规则', drawer());
        expect(drawer().textContent).toContain('前缀暂不可用，请重试。');
        expect(field('前缀', drawer()).value).toBe('KEEP');
        await click('保存规则', drawer());
        expect(container.querySelector('table[aria-label="发号规则"]').textContent).toContain('KEEP-0001');
        await click('删除');
        expect(drawer().textContent).toContain('确定删除规则「控制器成品规则」吗？');
        await click('删除', drawer());
        expect(container.querySelector('table[aria-label="发号规则"]').textContent).not.toContain('控制器成品规则');
        expect(container.textContent).toContain('发号规则已删除。');
        expect(requests.mock.calls.filter(([url]) => url.startsWith(`${endpoint}?`))).toHaveLength(3);
    });
});

async function mount(children, fetcher, { path = '/wallboard', roles = ['Supervisor'], permissions = ['execution.supervise'], user = {} } = {}) {
    const requests = vi.fn(async (url, options) => {
        if (url === `${apiRoot}/me`) return ok({ user: { id: 4, tenant_id: 9, name: '测试主管', ...user }, roles, permissions });
        return fetcher(String(url), options);
    });
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(<MotionConfig reducedMotion="never"><MemoryRouter initialEntries={[path]}>
        <AuthProvider>{children}<TestLocation /></AuthProvider>
    </MemoryRouter></MotionConfig>));
    return requests;
}

function mountAdminSettings(fetcher, path = '/settings') {
    return mount(<SettingsPage />, fetcher, { path, roles: ['Admin'], permissions: ['manage system settings'] });
}

function mountWorkers(fetcher, canManage = true) {
    container.classList.add('mes-shell');
    const path = '/settings?tab=workers';
    return canManage ? mountAdminSettings(fetcher, path) : mount(<SettingsPage />, fetcher, { path });
}

function isRosterRead(url, options) {
    return !options.method && url.split('?')[0] === workersPath;
}

async function toggle(label, scope) {
    await act(async () => field(label, scope).click());
}

function settingsDialog(title) {
    const found = [...container.querySelectorAll('dialog[open]')].find((element) => element.querySelector('h2')?.textContent === title);
    expect(found, `dialog ${title}`).toBeDefined();
    return found;
}

function button(label, scope = container) {
    const found = [...scope.querySelectorAll('button')].find((element) => element.textContent.trim() === label || element.getAttribute('aria-label') === label);
    expect(found, `button ${label}`).toBeDefined();
    return found;
}

function field(label, scope = container) {
    const found = [...scope.querySelectorAll('label')].find((element) => element.textContent.trim() === label)?.control
        ?? scope.querySelector(`input[aria-label="${label}"]`);
    expect(found, `field ${label}`).toBeTruthy();
    return found;
}

async function click(label, scope) {
    await act(async () => { button(label, scope).click(); });
}

async function change(element, value) {
    const { set } = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value');
    await act(async () => {
        set.call(element, value);
        element.dispatchEvent(new Event(element.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('工作台班报与人员设置', () => {
    it('按工时段填入本地时间和工序执行记录，支持改为设备时段及重置', async () => {
        const started_at = new Date(2026, 11, 6, 8, 7, 12).toISOString();
        const ended_at = new Date(2026, 11, 6, 10, 59, 59).toISOString();
        const segment = { id: 301, pass_id: 702, serial_no: 'SN-1', psn: 'PSN-1', user_id: 11, started_at, ended_at };
        const scroll = vi.fn();
        setProperty(HTMLElement.prototype, 'scrollIntoView', { value: scroll });
        await mount(<ShiftTimeReportTab />, (url) => url.endsWith('/wallboard') ? ok(board) : ok({
            line, shifts: [{ shift, segments: [segment, { ...segment, id: 302, serial_no: null, user_id: null }] }],
        }));
        const table = container.querySelector('table[aria-label="扫码工时段"]');
        expect(table.textContent).toContain('工序执行记录 ID');
        expect(table.textContent).toContain('702');
        await click('发起补正', table.rows[1]);
        const form = field('补正原因').form;
        expect(Object.fromEntries(new FormData(form))).toEqual({
            serial: 'SN-1', pass_id: '702', segment_id: '301', user_id: '11', kind: 'person',
            started_at: '2026-12-06T08:07', ended_at: '2026-12-06T10:59', reason: '',
        });
        expect(document.activeElement).toBe(field('补正原因'));
        expect(scroll).toHaveBeenCalledWith(expect.objectContaining({ behavior: 'smooth' }));
        await change(field('补正原因'), '现场复核');
        await click('发起补正', table.rows[2]);
        expect(Object.fromEntries(new FormData(form))).toMatchObject({ serial: 'PSN-1', segment_id: '302', kind: 'equipment', reason: '' });
        expect(form.elements.user_id).toBeUndefined();
        await change(field('整机序列号'), 'SN-2');
        expect(form.elements.serial.value).toBe('SN-2');
        await click('重置表单');
        expect(form.elements.serial.value).toBe('');
        expect(form.elements.kind.value).toBe('person');
    });

    it('仅警告缺签收人的活跃产线，并分别提交签名 PIN 和清除请求', async () => {
        const writes = [];
        await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok({
                ...roster([{ ...worker, has_pin: writes.length === 1 }]),
                lines: [{ ...line, material_signer_count: 0 }, { id: 8, name: '已配置', material_signer_count: 1 },
                    { id: 9, name: '停用线', material_signer_count: 0, is_active: false }],
            });
            if (url === workersPath + '/12' && options.method === 'PATCH') writes.push(JSON.parse(options.body));
            return ok({});
        });
        const warning = container.querySelector('.mes-alert--warning');
        expect(warning.textContent).toContain('整机装配');
        expect(warning.textContent).toContain('产线物料签收');
        expect(warning.textContent).not.toMatch(/已配置|停用线/);
        expect(container.querySelector('tbody').textContent).toContain('未设 PIN');
        await click('权限与工牌');
        let editor = settingsDialog('权限与工牌 · 终检员工');
        expect(editor.textContent).toContain('未设签名 PIN');
        const pin = editor.querySelector('[name="pin"]');
        await change(pin, '12a4');
        expect(pin.checkValidity()).toBe(false);
        await change(pin, '0123');
        await click('保存工人资料', editor);
        expect(container.querySelector('tbody').textContent).toContain('已设签名 PIN');
        await click('权限与工牌');
        editor = settingsDialog('权限与工牌 · 终检员工');
        await change(editor.querySelector('[name="pin"]'), '5678');
        await toggle('清除签名 PIN', editor);
        expect(editor.querySelector('[name="pin"]').disabled).toBe(true);
        await click('保存工人资料', editor);
        expect(writes).toEqual([{ pin: '0123' }, { clear_pin: true }]);
    });

    it.each([false, true])('保留签名 PIN 的前导零，批量模式为 %s', async (batch) => {
        const writes = [];
        await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster([]));
            writes.push([url, JSON.parse(options.body)]);
            return ok({ created_count: 1 });
        });
        const title = batch ? '批量录入工人' : '录入工人';
        await click(title);
        const editor = settingsDialog(title);
        await toggle('L07 · 整机装配', editor);
        const prefix = batch ? '第 1 行 ' : '';
        await change(field(prefix + '工号', editor), 'G0101');
        await change(field(prefix + '姓名', editor), '赵师傅');
        const key = batch ? 'default_pin' : 'pin';
        await change(editor.querySelector(`[name="${key}"]`), '01234567');
        await click(batch ? '确认批量录入' : '保存工人', editor);
        expect(writes).toEqual([[workersPath + (batch ? '/batch' : ''), expect.objectContaining({ [key]: '01234567' })]]);
    });

    it('工艺工程师可独立维护特殊技能库，不开放工人名册', async () => {
        const requests = await mount(<SettingsPage />, () => ok({ items: [wiring] }), {
            path: '/settings?tab=crafts', roles: ['Operator'], permissions: ['execution.engineer'],
        });
        expect(button('特殊技能库').getAttribute('aria-selected')).toBe('true');
        expect(container.textContent).toContain('电气接线');
        expect(container.textContent).not.toContain('车间工人与工牌');
        expect(requests.mock.calls.map(([url]) => url)).toEqual([apiRoot + '/me', craftsPath]);
    });

    it('列表及编辑框显示已生效的角色权限，未分配产线时提醒业务账号', async () => {
        const profile = { id: 12, name: '张师傅', username: 'zhang', account_type: 'user', roles: [roles[3]], line_ids: [],
            workbench_permissions: ['warehouse.issue'], effective_permissions: ['warehouse.issue', 'view work orders'] };
        await mountAdminSettings((url) => {
            if (url === rolesPath) return ok(roles);
            if (url === terminalPath) return ok(terminalRoster());
            return ok(url === workbenchListPath ? [profile] : profile);
        }, '/settings?tab=users');
        const table = container.querySelector('table[aria-label="租户用户"]');
        expect(table.textContent).toContain('最终有效权限（含角色继承）');
        expect(table.textContent).toContain('查看工单');
        await click('编辑', table);
        const editor = settingsDialog('编辑用户');
        const effective = editor.querySelector('[aria-label="最终有效权限（含角色继承）"]');
        expect(effective.textContent).toContain('查看工单');
        expect(effective.textContent).toContain('物料发放');
        expect(field('查看工单', editor).checked).toBe(false);
        const warning = '未分配产线将导致工单、流转卡或大屏列表为空';
        expect(editor.textContent).toContain(warning);
        await toggle('L07 · 整机装配', editor);
        expect(editor.textContent).not.toContain(warning);
        await toggle('L07 · 整机装配', editor);
        await click('系统管理员', editor);
        expect(editor.textContent).not.toContain(warning);
        await click('售后追溯', editor);
        expect(editor.textContent).not.toContain(warning);
    });
});

describe('生产电视大屏与出勤', () => {
    it('polls only the selected line every 15 seconds and suspends polling while paused or hidden', async () => {
        vi.useFakeTimers();
        const requests = await mount(<WallboardPage />, () => ok({ ...board, as_of: new Date().toISOString() }));
        const mark = container.querySelector('.mes-tv__title .mes-tv__brand[alt="AxisOne Skip"]');
        expect(mark?.getAttribute('src')).toBe('/logo_open_mes_mark.png');
        const reads = () => requests.mock.calls.filter(([url]) => url.startsWith(`${apiRoot}/wallboard`)).length;
        const advance = (ms) => act(() => vi.advanceTimersByTimeAsync(ms));
        await change(field('产线'), '7');
        const first = container.querySelector('time').dateTime;
        expect(reads()).toBe(2);
        await advance(14_999);
        expect(reads()).toBe(2);
        await advance(1);
        expect(reads()).toBe(3);
        expect(container.querySelector('time').dateTime).not.toBe(first);

        await click('暂停轮询');
        expect(reads()).toBe(3);
        const clock = container.querySelector('.mes-tv__clock');
        const pausedAt = clock.textContent;
        expect(pausedAt).toMatch(/^\d{2}:\d{2}:\d{2}$/);
        await advance(30_000);
        expect(clock.textContent).not.toBe(pausedAt);
        expect(reads()).toBe(3);
        await click('手动刷新');
        expect(reads()).toBe(5);

        await click('恢复轮询');
        const resumedReads = reads();
        await advance(15_000);
        expect(reads()).toBe(resumedReads + 1);
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        await advance(30_000);
        expect(reads()).toBe(resumedReads + 1);
    });

    it.each([null, undefined, '无记录'])('卡点时长为 %s 时显示 0 分，无冻结或异常时不报警', async (longest_elapsed_seconds) => {
        await mount(<WallboardPage />, () => ok({ ...board, lines: [{
            ...lineSnapshot, open_holds: 0, ng_or_held_count: 0,
            bottlenecks: [{ ...lineSnapshot.bottlenecks[0], longest_elapsed_seconds }],
        }] }));
        const step = container.querySelector('.mes-tv__step');
        expect(step.textContent).toContain('最长 0 分');
        expect(step.textContent).not.toContain('NaN 分');
        expect(container.querySelector('.mes-tv__tile[data-alert="true"]')).toBeNull();
    });

    it('renders the dark TV KPIs and changes native fullscreen without navigating', async () => {
        let fullscreenElement = null;
        setProperty(document, 'fullscreenElement', { get: () => fullscreenElement });
        const enter = vi.fn(async () => {
            fullscreenElement = document.documentElement;
            document.dispatchEvent(new Event('fullscreenchange'));
        });
        const exit = vi.fn(async () => {
            fullscreenElement = null;
            document.dispatchEvent(new Event('fullscreenchange'));
        });
        setProperty(document.documentElement, 'requestFullscreen', { value: enter });
        setProperty(document, 'exitFullscreen', { value: exit });
        const requests = await mount(<WallboardPage />, () => ok(board));
        const wall = container.querySelector('main');
        expect(wall.dataset.theme).toBe('dark');
        expect(wall.textContent).toContain('当日合格产量');
        expect(wall.querySelector('[aria-label="380"]')).toBeTruthy();
        expect(wall.querySelector('[aria-label="97.5%"]')).toBeTruthy();
        expect(wall.textContent).toContain('实到 10 / 应到 12 人 · 工时系数 ×3.000');
        expect(wall.textContent).toContain('最长 12 分');
        expect(wall.querySelector('.mes-tv__tile[data-alert="true"] p').textContent).toBe('当前冻结/异常');
        expect(wall.querySelector('a[href="/"]').textContent).toBe('返回工作台');
        await click('深色 TV 大屏');
        expect(wall.dataset.theme).toBe('light');
        await click('进入全屏');
        expect(enter).toHaveBeenCalledOnce();
        expect(wall.dataset.fullscreen).toBe('true');
        expect(wall.querySelector('.mes-tv__controls')).toBeNull();
        const header = wall.querySelector('.mes-tv__header');
        await click('暂停', header);
        expect(header.textContent).toContain('轮询已暂停');
        await click('恢复', header);
        await click('退出全屏', header);
        expect(exit).toHaveBeenCalledOnce();
        expect(wall.dataset.fullscreen).toBe('false');
        expect(wall.querySelector('.mes-tv__controls')).toBeTruthy();
        expect(container.querySelector('main')).toBe(wall);
        expect(container.querySelector('output').textContent).toBe('/wallboard');
        expect(requests.mock.calls.map(([url]) => url)).toEqual([`${apiRoot}/me`, `${apiRoot}/wallboard`]);
    });

    it('previews valid and invalid rows, then commits a fresh all-valid preview', async () => {
        const token = '423254fe-ba3d-49c2-987c-97ed30aa8aaa';
        const imported = vi.fn();
        const entry = { line_code: 'L07', shift_code: 'D', headcount: 10, crew_multiplier: 3 };
        const requests = await mount(<JsonImportModal open onClose={vi.fn()} onImported={imported} />, (url, options) => {
            if (url.endsWith('/import-preview')) {
                const bad = JSON.parse(options.body).行.length > 1;
                const rows = [{ row: 1, action: 'insert', entry, errors: {} }];
                if (bad) rows.push({ row: 2, action: 'error', entry: null, errors: { actual_headcount: ['实到人数不能小于 0。'] } });
                return ok({ can_import: !bad, token: bad ? null : token, rows });
            }
            expect(url).toBe(`${apiRoot}/wallboard/staffing/import`);
            return ok({ inserted: 1, updated: 0, unchanged: 0, rows: [] });
        });
        const template = { 模板: 'execution_shift_staffing', 版本: 1, 行: [{ 产线编码: 'L07' }, { 产线编码: 'L07', headcount: -1 }] };
        await change(field('粘贴 JSON'), JSON.stringify(template));
        await click('预览校验');
        expect(container.querySelector('.mes-badge--ok').textContent).toContain('有效');
        expect(container.querySelector('.mes-badge--danger').textContent).toBe('错误');
        expect(container.textContent).toContain('实到人数不能小于 0。');
        expect(button('确认原子导入').disabled).toBe(true);
        await change(field('粘贴 JSON'), JSON.stringify({ ...template, 行: template.行.slice(0, 1) }));
        await click('预览校验');
        await click('确认原子导入');
        const [, options] = requests.mock.calls.find(([url]) => url.endsWith('/staffing/import'));
        expect(options.method).toBe('POST');
        expect(JSON.parse(options.body)).toEqual({ token });
        expect(options.headers.get('Idempotency-Key')).toMatch(/^[a-f0-9-]{36}$/);
        expect(imported).toHaveBeenCalledWith(expect.objectContaining({ inserted: 1 }));
        expect(container.textContent).toContain('导入完成');
    });

    it('uses the displayed staffing version and an idempotency key, then reloads a conflict before saving', async () => {
        const saved = vi.fn();
        const latest = { ...staffing, version: 528021322, actual_headcount: 9 };
        let conflict = false;
        const requests = await mount(<StaffingDrawer open businessDate={date} lines={[line]} onClose={vi.fn()} onSaved={saved} />, (url, options) => {
            if (url.includes('/wallboard?')) return ok({ ...board, lines: [{ ...lineSnapshot, staffing: conflict ? latest : staffing }] });
            expect(url).toBe(`${apiRoot}/wallboard/staffing`);
            if (!conflict) {
                conflict = true;
                return Response.json({ code: 'STATE_CONFLICT', message: 'Reload before saving.' }, { status: 409 });
            }
            return ok(latest);
        });
        expect(field('工时系数').value).toBe('3.000');
        await change(field('实到人数'), '11');
        await click('保存出勤');
        expect(container.textContent).toContain('出勤记录已更新');
        expect(button('保存出勤').disabled).toBe(true);
        await click('重新载入出勤记录');
        expect(field('实到人数').value).toBe('9');
        await click('保存出勤');
        const writes = requests.mock.calls.filter(([url]) => url.endsWith('/staffing')).map(([, options]) => options);
        expect(writes.map(({ body }) => JSON.parse(body))).toEqual([
            expect.objectContaining({ line_id: 7, shift_id: 3, business_date: date, version: staffing.version, actual_headcount: 11, crew_multiplier: '3.000' }),
            expect.objectContaining({ version: latest.version, actual_headcount: 9 }),
        ]);
        const keys = writes.map(({ headers }) => headers.get('Idempotency-Key'));
        expect(keys[0]).toMatch(/^[a-f0-9-]{36}$/);
        expect(writes[0].headers.get('X-Idempotency-Key')).toBe(keys[0]);
        expect(keys[0]).not.toBe(keys[1]);
        expect(saved).toHaveBeenCalledWith(latest);
    });
});

describe('整机追溯', () => {
    const unit = { id: 41, sn: 'SN-041', status: 'shipped', order_id: 12 };
    const lot = { id: 8, lot_number: 'LOT/08', material_id: 7, material_code: 'GLUE', material_name: '密封胶', tracking_type: 'batch', supplier_lot_no: 'SUP-08' };
    const issue = {
        transfer_id: 91, work_order_id: 12, order_no: 'WO-12', product_code: 'P01', product_name: '补水单元',
        step_no: 3, voucher_no: 'V-091', supply_mode: 'factory_consumable', qty_issued: 10, qty_received: 9,
        signed_by_name: '产线签收员', issued_by_name: '仓库发料员', signed_at: stamp, unit_count: 1,
    };
    const batch = {
        ...issue, material_code: lot.material_code, material_name: lot.material_name, lot_number: lot.lot_number,
        supplier_lot: lot.supplier_lot_no, net_qty: 8.5, uom: '千克',
    };
    const component = { identifier: 'PUMP-7', material_code: 'PUMP', material_name: '循环泵', lot_number: 'LOT-07', supplier_lot: 'SUP-07' };
    const table = (name) => container.querySelector(`table[aria-label="${name}"]`);
    const tab = (label) => [...container.querySelectorAll('[role="tab"]')].find((el) => el.textContent.startsWith(label));
    const factsOf = (scope) => Object.fromEntries([...scope.querySelectorAll('dt')].map((term) => [term.textContent, term.nextElementSibling.textContent]));

    async function openTab(label) {
        expect(tab(label), label).toBeDefined();
        await act(async () => tab(label).click());
        expect(tab(label).getAttribute('aria-selected')).toBe('true');
    }

    it.each([true, false])('工单签收批次独立于实际用料，内部视图才提供批次链接、发料单与签收人，内部视图为 %s', async (internal) => {
        const common = {
            materials: [{ id: 3, name: '循环泵', identifier: 'PUMP-7', quantity: 1 }],
            order_consumable_batches: [batch],
        };
        const requests = await mount(<TracePage />, (url) => {
            if (internal) {
                expect(url).toBe(`${apiRoot}/trace/search?q=SN-041&type=serial`);
                return ok({ ...common, type: 'serial', unit });
            }
            expect(url).toBe(`${apiRoot}/after-sales/unit?serial=SN-041`);
            return ok({ ...common, serial: unit.sn, shipped_at: stamp });
        }, internal ? {
            path: '/trace?view=internal&q=SN-041&type=unit', permissions: ['view work orders'],
        } : {
            path: '/trace?view=after-sales&serial=SN-041', roles: ['After Sales'], permissions: ['trace.after-sales'],
        });
        const title = '本工单已签收一般物料批次（工单级参考）';
        await openTab('平铺明细表');
        expect(table('用料清单').textContent).toContain('PUMP-7');
        expect(table('用料清单').textContent).not.toContain('密封胶');
        if (internal) {
            expect(table(title)).toBeNull();
            expect(container.textContent).not.toContain('密封胶');
            expect(tab('工单级一般料参考').querySelector('.mes-count').textContent).toBe('1');
            await openTab('工单级一般料参考');
            expect(table('用料清单')).toBeNull();
        } else {
            expect(tab('工单级一般料参考')).toBeUndefined();
        }
        const batches = table(title);
        expect(container.textContent).toContain('不在工位逐台绑码');
        for (const text of ['GLUE', '密封胶', 'LOT/08', 'SUP-08', '9 / 8.5 千克', '签收时间']) {
            expect(batches.textContent).toContain(text);
        }
        if (internal) {
            expect(batches.querySelector('a').getAttribute('href')).toBe('/trace?view=internal&q=LOT%2F08&type=lot');
            expect(batches.textContent).toContain('V-091');
            expect(batches.textContent).toContain('产线签收员');
            await change(field('搜索' + title), '其他物料');
            expect(batches.textContent).not.toContain('密封胶');
            await change(field('搜索' + title), 'LOT/08');
            expect(batches.textContent).toContain('密封胶');
            await openTab('核心件与半成品树');
            expect(table(title)).toBeNull();
        } else {
            expect(batches.querySelector('a')).toBeNull();
            for (const text of ['发料单号', '签收人', 'V-091', '仓库发料员', '产线签收员']) expect(container.textContent).not.toContain(text);
            expect(requests.mock.calls.some(([url]) => url.includes('/trace/search'))).toBe(false);
        }
    });

    it.each([
        ['received', '已来料'], ['quarantine', '待检/隔离'], ['expired', '已过期'], ['rejected', '已拒收'],
    ])('批次状态 %s 显示规范中文文案', async (status, label) => {
        await mount(<TracePage />, () => ok({ type: 'lot', lot: { ...lot, status } }), {
            path: '/trace?q=LOT%2F08&type=lot', permissions: ['view work orders'],
        });
        expect(container.textContent).toContain('批次状态' + label);
    });

    it('批次发料流向按供料方式的中文徽标排序和搜索', async () => {
        const modes = ['factory_bind', 'factory_consumable', 'supplier_provided'];
        const labels = ['核心件 · 需绑 SN', '一般件 · 免绑码', '供应商随件 · 免发料'];
        await mount(<TracePage />, () => ok({
            type: 'lot', lot, order_issues: modes.map((mode, i) => ({ ...issue, transfer_id: i + 1, supply_mode: mode })),
        }), { path: '/trace?q=LOT%2F08&type=lot', permissions: ['view work orders'] });
        const title = '发料与产线签收流向（工单级）';
        const issues = table(title);
        const badges = () => [...issues.querySelectorAll('tbody .mes-badge')].map((badge) => badge.textContent);
        expect(badges()).toEqual(labels);
        await click('供料方式', issues);
        const collator = new Intl.Collator('zh-CN', { numeric: true, sensitivity: 'base' });
        expect(badges()).toEqual([...labels].sort(collator.compare));
        await change(field('搜索' + title), '免绑码');
        expect(badges()).toEqual(['一般件 · 免绑码']);
    });

    it('一般件批次显示工单发料流向和参考整机，可沿整机链接继续追溯', async () => {
        await mount(<TracePage />, (url) => {
            if (url === `${apiRoot}/trace/search?q=SN-041&type=serial`) return ok({ type: 'serial', unit, order_consumable_batches: [] });
            expect(url).toBe(`${apiRoot}/trace/search?q=LOT%2F08&type=lot`);
            return ok({
                type: 'lot', lot, where_used: [], order_units: [{ ...unit, order_no: issue.order_no }],
                order_issues: [issue, { ...issue, transfer_id: 92, signed_at: null, signed_by_name: null, qty_received: 0 }],
            });
        }, { path: '/trace?q=LOT%2F08&type=lot', permissions: ['view work orders'] });
        expect(container.textContent).toContain('物料编码GLUE');
        expect(container.textContent).toContain('物料名称密封胶');
        expect(container.textContent).toContain('物料当前追溯方式批次');
        const issues = table('发料与产线签收流向（工单级）');
        expect(issues.querySelector('a[href="/orders/12"]').textContent).toBe('WO-12');
        for (const text of ['补水单元', 'V-091', '一般件 · 免绑码', '产线签收员', '待签收', '工单整机数']) expect(issues.textContent).toContain(text);
        expect(container.textContent).toContain('单台绑定整机（精确绑码）');
        expect(container.textContent).toContain('无法据此确认单台整机的实际用料');
        const related = table('发料工单关联整机（批次级参考）');
        expect(related.querySelector('a[href="/orders/12"]').textContent).toBe('WO-12');
        const serial = related.querySelector('a[href="/trace?view=internal&q=SN-041&type=serial"]');
        expect(serial.textContent).toBe(unit.sn);
        await act(async () => serial.click());
        expect(field('标识类型').value).toBe('serial');
        expect(field('追溯标识').value).toBe(unit.sn);
        expect(tab('物料追溯').getAttribute('aria-selected')).toBe('true');
        expect(tab('工单级一般料参考')).toBeUndefined();
        expect(container.textContent).not.toContain('工单级参考');
    });

    it('自动识别核心件批次后保留精确绑定标识和整机链接', async () => {
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=LOT-07`);
            return ok({
                type: 'lot', lot: { ...lot, lot_number: 'LOT-07', material_name: '循环泵', material_code: 'PUMP', tracking_type: 'serial' },
                order_issues: [{ ...issue, supply_mode: 'factory_bind' }], order_units: [],
                where_used: [{ binding_id: 17, identifier: 'PUMP-7', unit, quantity: 1, bound_at: stamp, unbound_at: null }],
            });
        }, { path: '/trace?q=LOT-07', permissions: ['view work orders'] });
        expect(table('发料与产线签收流向（工单级）').textContent).toContain('核心件 · 需绑 SN');
        const exact = table('单台绑定整机（精确绑码）');
        expect(exact.textContent).toContain('绑定标识 / 零件 SN');
        expect(exact.textContent).toContain('PUMP-7');
        expect(exact.querySelector('a[href="/trace?view=internal&q=SN-041&type=serial"]').textContent).toBe(unit.sn);
        expect(container.textContent).not.toContain('发料工单关联整机');
    });

    it.each(['component_sn', 'component', 'part_sn'])('关键件反查展示拆下与重新装配记录，兼容查询类型 %s', async (type) => {
        const binding = { unit, order_no: 'WO-12', quantity: 1, step_no: 3, workstation_name: '泵组安装', bound_at: stamp };
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=PUMP-7&type=component_sn`);
            return ok({ type: 'component_sn', component: { ...component, status: 'bound', captured_tracking_type: 'serial', tracking_type: 'batch' }, bindings: [
                { ...binding, binding_id: 7, removed: true, unbound_at: stamp },
                { ...binding, binding_id: 8, removed: false, unbound_at: null },
            ] });
        }, { path: `/trace?q=PUMP-7&type=${type}`, permissions: ['view work orders'] });
        expect(field('标识类型').value).toBe('component_sn');
        expect(field('标识类型').selectedOptions[0].textContent).toBe('关键件 SN');
        expect(field('追溯标识').placeholder).toBe('扫描或输入整机 SN / 关键件 SN / 批次号 / 工单号');
        expect(container.textContent).toContain('关键件 SN 反查');
        expect(container.textContent).toContain('当前状态已绑定');
        expect(container.textContent).toContain('采集追溯方式序列号 (SN)');
        expect(container.textContent).toContain('SUP-07');
        expect(container.querySelector('a[href="/trace?view=internal&q=LOT-07&type=lot"]').textContent).toBe('LOT-07');
        const history = table('装配整机去向记录');
        const rows = history.querySelectorAll('tbody tr');
        expect(rows).toHaveLength(2);
        expect(rows[0].textContent).toContain('已拆下');
        expect(rows[1].textContent).toContain('已绑定');
        expect(rows[1].textContent).toContain('泵组安装');
        expect(rows[1].querySelector('a[href="/orders/12"]').textContent).toBe('WO-12');
        expect(rows[1].querySelector('a[href="/trace?view=internal&q=SN-041&type=serial"]').textContent).toBe(unit.sn);
    });

    it('自动识别已来料未绑定的关键件，展示登记状态与空记录说明', async () => {
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=PUMP-7`);
            return ok({ type: 'component_sn', component: { ...component, status: 'received_unbound', tracking_type: 'serial' }, bindings: [] });
        }, { path: '/trace?q=PUMP-7', permissions: ['view work orders'] });
        expect(container.textContent).toContain('已来料未绑定');
        expect(container.textContent).toContain('物料当前追溯方式序列号 (SN)');
        expect(container.textContent).toContain('该关键件已完成来料登记，尚未绑定至任何整机。');
        expect(table('装配整机去向记录')).toBeNull();
        expect(container.querySelector('a[href^="/orders/"]')).toBeNull();
    });

    it('无生产工单的外购件可从内部序列号查询切换到关键件反查', async () => {
        const requests = await mount(<TracePage />, (url) => {
            if (url === `${apiRoot}/trace/search?q=PUMP-7&type=serial`) return Response.json({ code: 'NOT_FOUND' }, { status: 404 });
            expect(url).toBe(`${apiRoot}/trace/search?q=PUMP-7&type=component_sn`);
            return ok({ type: 'component_sn', component: { ...component, status: 'received_unbound', tracking_type: 'serial' }, bindings: [] });
        }, { path: '/trace?type=serial&q=PUMP-7', permissions: ['view work orders'] });
        await act(async () => container.querySelector('a[href="/trace?type=component_sn&q=PUMP-7"]').click());
        expect(field('标识类型').value).toBe('component_sn');
        expect(container.textContent).toContain('已来料未绑定');
        expect(requests.mock.calls.some(([url]) => url.includes('/after-sales/'))).toBe(false);
    });

    it('同一关键件再次查询返回 404 时清除上次拆下记录，不转查售后接口', async () => {
        let visible = true;
        const requests = await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=PUMP-7&type=component_sn`);
            if (!visible) return Response.json({ code: 'NOT_FOUND' }, { status: 404 });
            return ok({ type: 'component_sn', component: { ...component, status: 'unbound' }, bindings: [
                { binding_id: 7, unit, order_no: 'WO-12', removed: true, unbound_at: stamp, quantity: 1 },
            ] });
        }, { path: '/trace', permissions: ['view work orders', 'trace.after-sales'] });
        await change(field('标识类型'), 'component_sn');
        await change(field('追溯标识'), 'PUMP-7');
        await click('查询');
        expect(container.textContent).toContain('当前状态已拆下');
        expect(table('装配整机去向记录').textContent).toContain('WO-12');
        visible = false;
        await click('查询');
        expect(container.textContent).toContain('未找到匹配的追溯记录。');
        expect(container.textContent).not.toContain('WO-12');
        expect(table('装配整机去向记录')).toBeNull();
        expect(requests.mock.calls.some(([url]) => url.includes('/after-sales/'))).toBe(false);
    });

    it.each([
        ['内部整机序列号', '发运与物流追踪', '/trace?q=SN-88&type=serial', '/trace/search?q=SN-88&type=serial'],
        ['售后出厂序列号', '发运与随货单据', '/trace?view=after-sales&serial=SN-88', '/after-sales/unit?serial=SN-88'],
    ])('%s 追溯可查看发运单、车辆、司机和物流信息', async (_, title, path, endpoint) => {
        const shipment = {
            shipment_no: 'SHIP-88', status: 'confirmed', sales_order_ref: 'SO-88', sales_order_line: '20',
            customer_name: '示例客户', confirmed_at: stamp, issue_document_no: 'PI-88', erp_outbound_no: 'ERP-88',
            transport_mode: 'dedicated', carrier: '示例物流', vehicle_no: '鲁Y 12345', driver_name: '张师傅',
            driver_phone: '000-1234567', notes: '到货前联系',
        };
        const internal = endpoint.startsWith('/trace/');
        await mount(<TracePage />, (url) => {
            expect(url).toBe(apiRoot + endpoint);
            return ok(internal ? { type: 'serial', unit: { id: 88, sn: 'SN-88' }, shipment }
                : { serial: 'SN-88', shipped_at: stamp, shipment });
        }, { path, roles: internal ? ['Supervisor'] : ['After Sales'], permissions: internal ? ['view work orders'] : ['trace.after-sales'] });
        const card = [...container.querySelectorAll('h2')].find((node) => node.textContent === title).closest('section');
        const facts = factsOf(card);
        expect(facts).toMatchObject({
            发运单号: 'SHIP-88', 'ERP 出库单号': 'ERP-88', 运输方式: '专车', 承运商: '示例物流', 车牌号: '鲁Y 12345',
            司机姓名: '张师傅', 司机联系方式: '000-1234567', 发运备注: '到货前联系', 'MES 出库单号': 'PI-88',
            销售行号: '20', 客户: '示例客户',
        });
        if (internal) {
            expect(facts).toMatchObject({ 发运状态: '已发运', 'ERP 销售单号': 'SO-88' });
            expect(facts).not.toHaveProperty('目的地');
        }
    });

    it('keeps an after-sales user on SN lookup even with an internal URL and permission', async () => {
        const requests = await mount(<TracePage />, () => { throw new Error('unexpected request'); }, {
            path: '/trace?view=internal&q=WO-12&type=work_order', user: { is_after_sales: true },
            permissions: ['trace.after-sales', 'view work orders'],
        });
        expect(container.querySelector('h1').textContent).toBe('售后整机出厂追溯（只读）');
        expect(container.querySelector('[role="tablist"]')).toBeNull();
        expect(field('出厂 SN').value).toBe('');
        expect(requests).toHaveBeenCalledTimes(1);
    });

    it('expands nested materials and opens original inspection photos in the lightbox', async () => {
        const serial = 'SN-001/现场';
        const child = { id: 2, name: '连接器', identifier: 'CN01', component_sn: 'COMP-2', lot_number: 'L-33', supplier_lot: 'S-55', quantity: 2, bound_at: stamp, detached: true };
        const parent = { id: 'preassembly-1', name: '预装模组', identifier: 'PM05', component_sn: 'COMP-1', quantity: 1, children: [child] };
        setProperty(URL, 'createObjectURL', { value: vi.fn(() => 'blob:inspection-7') });
        const revoke = vi.fn();
        setProperty(URL, 'revokeObjectURL', { value: revoke });
        const requests = await mount(<TracePage />, (url) => {
            if (url.includes('/after-sales/unit?')) return ok({
                serial, product: '样机', order: 'WO-001', shipped_at: stamp, material_tree: [parent], materials: [parent, child],
                packing_list_available: true, process_inspections: { fqc_at: stamp, fqc_by_name: '终检员',
                    inspection_results: [{ id: 1, step_no: 3, cycle: 2, item_label: '主板扭矩', numeric_value: '1.200', spec_min: 1, spec_max: 1.5, unit: 'Nm', verdict: 'ok' }],
                    inspection_evidences: [{ id: 7, step_no: 3, cycle: 2, original_name: '扭矩原图.jpg', mime_type: 'image/jpeg' }],
                },
            });
            expect(url).toBe(`${apiRoot}/after-sales/inspection-evidence/7?${new URLSearchParams({ serial })}`);
            return new Response(new Uint8Array([255, 216, 255]), { headers: { 'Content-Type': 'application/octet-stream' } });
        }, { path: '/trace', roles: ['After Sales'], permissions: ['trace.after-sales'] });
        await change(field('出厂 SN'), serial);
        await click('查询');
        expect(container.textContent).toContain('已发运');
        expect(container.textContent).toContain('1.2 Nm');
        expect(container.textContent).toContain('连接器');
        expect(container.textContent).toContain('已解绑');
        expect(container.querySelector('a[href^="/trace?"]')).toBeNull();
        expect(button('预装模组').getAttribute('aria-expanded')).toBe('true');
        await click('预装模组');
        expect(container.textContent).not.toContain('连接器');
        await click('预装模组');
        expect(container.textContent).toContain('连接器');
        await openTab('平铺明细表');
        expect(container.textContent).toContain('S-55');
        expect(container.querySelector('a[href^="/trace?"]')).toBeNull();
        await click('查看原图 扭矩原图.jpg');
        const lightbox = container.querySelector('dialog[open]');
        expect(lightbox.querySelector('img').getAttribute('src')).toBe('blob:inspection-7');
        await click('放大原图', lightbox);
        expect(lightbox.querySelector('img').style.width).toBe('200%');
        expect(requests.mock.calls.some(([url]) => url.includes('/trace/search'))).toBe(false);
        expect(container.querySelector(`a[href^="${apiRoot}/after-sales/packing-list?"]`)).toBeTruthy();
        await act(async () => root.render(null));
        expect(revoke).toHaveBeenCalledWith('blob:inspection-7');
    });

    it.each([false, true])('shows standalone bad-part cases with linked rework present: %s', async (hasRework) => {
        const linked = { id: 7, case_no: 'BP-LINKED', status: 'closed', rework_id: 4, disposition: '隔离区 QUAR-01 · 换件复检关闭' };
        const standalone = {
            id: 8, case_no: 'BP-STANDALONE', status: 'closed', rework_id: null,
            defect_reason: '接插件损坏', disposition: '换件复检关闭', closed_at: stamp,
        };
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/after-sales/unit?serial=SN-BAD-PART`);
            return ok({
                serial: 'SN-BAD-PART', shipped_at: stamp,
                reworks: hasRework ? [{ id: 4, target_step: 2, status: 'closed', bad_part_cases: [linked] }] : [],
                bad_part_cases: hasRework ? [linked, standalone] : [standalone],
            });
        }, { path: '/trace', roles: ['After Sales'], permissions: ['trace.after-sales'] });
        await change(field('出厂 SN'), 'SN-BAD-PART');
        await click('查询');
        expect(container.textContent).toContain('坏件 BP-STANDALONE');
        expect(container.textContent).toContain('接插件损坏');
        expect(container.textContent).toContain('处置 换件复检关闭');
        expect(container.textContent).not.toContain('处置 —');
        if (hasRework) expect(container.textContent).toContain('处置 隔离区 QUAR-01 · 换件复检关闭');
        expect(container.textContent).not.toContain('暂无返工或坏件记录');
        expect(container.textContent.match(/BP-LINKED/g) ?? []).toHaveLength(hasRework ? 1 : 0);
    });

    it('内部追溯展示箱托、测试、IPQC 次数和隔离实物处置，未终检时不显示放行', async () => {
        await mount(<TracePage />, () => ok({
            type: 'serial', unit: { id: 7, sn: 'SN-21', psn: 'PSN-21', order_id: 12, order_no: 'WO-12', product_kind: 'finished' },
            aliases: ['SN-21', 'PSN-21', 'OLD-21'],
            packing: { pallet: 'PL-21', carton: 'CT-21', packed_at: stamp, fg_bin_code: 'BIN-21', receipt_document_no: 'RCPT-21' },
            process_inspections: { ipqc_items: [{ id: 1, step_no: 1, cycle: 1 }], ipqc: [{ id: 2, step_no: 1, cycle: 1, passed: true }] },
            tests: [{ id: 9, source: 'device', verdict: 'pass', tested_at: stamp, evidence: '/after-sales/test' }],
            reworks: [{ id: 8, target_step: 3, reason: '修复压痕' }],
            bad_part_cases: [{ id: 2, case_no: 'BP-12', quarantine_disposition: 'returned_to_supplier', disposition: '待处置' }],
        }), { path: '/trace?q=SN-21&type=serial', permissions: ['view work orders'] });
        expect(container.textContent).toContain('成品整机');
        expect(factsOf(container)).toMatchObject({
            过程序列号: 'PSN-21', 序列号别名: 'OLD-21', 生产工单: 'WO-12', 箱码: 'CT-21', 成品库位: 'BIN-21', 'MES 入库单号': 'RCPT-21',
        });
        for (const [label, count] of [['物料追溯', 0], ['过程检验与原图', 1], ['测试报告', 1], ['返工与坏件', 2], ['生产履历', 0]]) {
            expect(tab(label).querySelector('.mes-count').textContent).toBe(String(count));
        }
        expect(container.querySelector('a[href*="type=pallet"]').textContent).toBe('PL-21');
        expect(tab('物料追溯').getAttribute('aria-selected')).toBe('true');
        expect(container.textContent).not.toContain('设备自动上报');
        await openTab('过程检验与原图');
        expect(container.textContent).toContain('IPQC 1 项 / 1 次');
        expect(container.textContent).not.toContain('FQC 放行');
        await openTab('测试报告');
        expect(container.textContent).toContain('设备自动上报');
        expect(container.textContent).not.toContain('下载原件');
        await openTab('返工与坏件');
        expect(container.textContent).toContain('修复压痕');
        expect(container.textContent).toContain('退回供应商');
        expect(container.textContent).not.toContain('待处置');
    });

    it('半成品单件档案显示入库和装机去向，可跳回整机并隐藏未发生的物流字段', async () => {
        await mount(<TracePage />, (url) => {
            if (url === `${apiRoot}/trace/search?q=SN-041&type=serial`) return ok({ type: 'serial', unit });
            expect(url).toBe(`${apiRoot}/trace/search?q=BOX-17&type=serial`);
            return ok({
                type: 'serial', aliases: ['BOX-17'],
                unit: { id: 17, sn: 'BOX-17', psn: 'BOX-17', status: 'completed', order_id: 9, order_no: 'WO-BOX',
                    product_kind: 'semi_finished', product_code: 'P-BOX', product_name: '电控箱', revision_code: 'R2' },
                semi_finished_stock: { warehouse_code: 'SF-WH', warehouse_name: '预装仓', bin_code: 'SF-B01', bin_name: '缓存区',
                    lot_number: 'LOT/17', document_no: 'RCPT-17', received_at: `${date} 17:26:00` },
                installed_in: { unit_id: unit.id, serial_no: unit.sn, work_order_id: unit.order_id, order_no: 'WO-12', step_no: 50, bound_at: stamp },
                packing: { carton: null, pallet: null, packed_at: null, fg_bin_code: null, receipt_document_no: null, shipped_at: null },
            });
        }, { path: '/trace?q=BOX-17&type=serial', permissions: ['view work orders'] });
        expect(container.textContent).toContain('半成品总成');
        const facts = factsOf(container);
        expect(facts).toMatchObject({
            序列号: 'BOX-17', 产品: 'P-BOX · 电控箱 · R2', 状态: '已完工', 生产工单: 'WO-BOX',
            半成品仓: '预装仓', 半成品库位: 'SF-B01', 入库批次: 'LOT/17', 入库单号: 'RCPT-17', 入库时间: expect.stringContaining(date),
            已装入整机: expect.stringMatching(/SN-041.*WO-12.*工序 50/),
        });
        for (const key of ['过程序列号', '序列号别名', '箱码', '托盘码', '装箱时间', '成品库位', 'MES 入库单号', '发运时间']) {
            expect(facts).not.toHaveProperty(key);
        }
        expect(container.querySelector('dd a[href="/orders/9"]').textContent).toBe('WO-BOX');
        expect(container.querySelector('dd a[href="/orders/12"]').textContent).toBe('WO-12');
        expect(container.querySelector('a[href="/trace?view=internal&q=LOT%2F17&type=lot"]').textContent).toBe('LOT/17');
        await act(async () => container.querySelector('a[href="/trace?view=internal&q=SN-041&type=serial"]').click());
        expect(field('追溯标识').value).toBe(unit.sn);
        expect(container.textContent).toContain('成品整机');
        expect(container.textContent).not.toContain('已装入整机');
    });

    it('用料树与平铺表区分自制半成品和外购件的 SN 链接，支持沿原始 SN 下钻', async () => {
        const serial = 'BOX/A+1#2';
        const child = { id: 4, parent: serial, name: '接触器', material: 'K-4', identifier: 'K-4-001', component_sn: 'K-4-001',
            is_subassembly: false, quantity: '2.5000', uom: '米', lot_number: 'LOT/08', bound_at: stamp };
        const box = { id: 3, parent: 'MAIN-1', name: '控制箱', material: 'BOX', identifier: serial, component_sn: serial,
            is_subassembly: true, step_no: 50, step_name: '电控安装', child_order_no: 'WO-CTRL', quantity: '1.0000', uom: '件' };
        const link = `/trace?type=serial&q=${encodeURIComponent(serial)}`;
        const componentLink = '/trace?type=component_sn&q=K-4-001';
        const requests = await mount(<TracePage />, (url) => {
            if (url === `${apiRoot}/trace/search?q=MAIN-1&type=serial`) {
                return ok({ type: 'serial', unit: { id: 1, sn: 'MAIN-1' }, material_tree: [{ ...box, children: [child] }], materials: [box, child] });
            }
            if (url === `${apiRoot}/trace/search?q=K-4-001&type=component_sn`) {
                return ok({ type: 'component_sn', component: { identifier: child.component_sn, status: 'bound' }, bindings: [] });
            }
            expect(url).toBe(`${apiRoot}/trace/search?q=${encodeURIComponent(serial)}&type=serial`);
            return ok({ type: 'serial', unit: { id: 2, sn: serial, order_id: 9, order_no: 'WO-BOX' }, material_tree: [child] });
        }, { path: '/trace?type=serial&q=MAIN-1', permissions: ['view work orders'] });
        expect(tab('核心件与半成品树').getAttribute('aria-selected')).toBe('true');
        expect(container.textContent).toMatch(/自制半成品 1 件.*外购核心件 1 件.*工单级一般料 0 批/);
        expect(container.querySelector(`a[href="${link}"]`)?.textContent).toBe(serial);
        expect(container.querySelector(`a[href="${componentLink}"]`)?.textContent).toBe(child.component_sn);
        expect(container.querySelector('a[href*="type=lot"]').textContent).toBe('LOT/08');
        expect(container.textContent).toContain('WO-CTRL');
        expect(container.textContent).toContain('半成品总成');
        expect(container.textContent).toMatch(/2\.5\s*米/);
        expect(container.textContent).not.toMatch(/1\.0000|2\.5000|上级 SN|部件 SN/);
        await openTab('平铺明细表');
        const flat = table('用料清单');
        expect(flat.querySelector(`a[href="${componentLink}"]`).textContent).toBe(child.component_sn);
        expect(flat.textContent).toContain('电控安装');
        expect(flat.textContent).toContain('接触器');
        expect(flat.textContent).toContain('2.5');
        expect(flat.textContent).not.toMatch(/1\.0000|2\.5000/);
        const flatLink = flat.querySelector(`a[href="${link}"]`);
        expect(flatLink?.textContent).toBe(serial);
        await act(async () => flatLink.click());
        expect(field('追溯标识').value).toBe(serial);
        expect(container.textContent).toContain('WO-BOX');
        expect(container.textContent).not.toContain('MAIN-1');
        await act(async () => container.querySelector(`a[href="${componentLink}"]`).click());
        expect(field('标识类型').value).toBe('component_sn');
        expect(container.textContent).toContain('关键件 SN 反查');
        expect(requests.mock.calls.some(([url]) => url.includes('K-4-001&type=serial'))).toBe(false);
        expect(requests.mock.calls.some(([url]) => url.includes('/after-sales/'))).toBe(false);
    });

    it('保留无权下钻的总成 SN 文本，显式标为外购的嵌套件始终走部件反查', async () => {
        const restricted = { id: 10, name: '预装柜', component_sn: 'SUB-10', is_subassembly: true, child_order_no: null };
        const purchased = { id: 11, name: '泵', component_sn: 'EXT-11', is_subassembly: false, children: [{ id: 12, name: '密封圈' }] };
        await mount(<TracePage />, () => ok({ type: 'serial', unit: { id: 8, sn: 'MAIN-8' }, material_tree: [restricted, purchased] }),
            { path: '/trace?q=MAIN-8&type=serial', permissions: ['view work orders'] });
        for (const label of ['核心件与半成品树', '平铺明细表']) {
            await openTab(label);
            expect(container.textContent).toContain('SUB-10');
            expect(container.querySelector('a[href*="SUB-10"]')).toBeNull();
            expect(container.querySelector('a[href="/trace?type=component_sn&q=EXT-11"]')).not.toBeNull();
        }
    });

    it('按安装工序排序，默认展开旧式嵌套用料，搜索时保留匹配子件的上级总成', async () => {
        const child = { id: 21, identifier: 'LOT-21', name: '密封件', quantity: '0.1234' };
        const module = { id: 20, name: '装配模组', identifier: 'PART-20', step_no: 20, step_name: '装配准备', children: [child] };
        const pipe = { id: 22, name: '管路总成', material: 'PIPE', component_sn: 'PIPE-22', step_no: 3, step_name: '安装管路',
            is_subassembly: true, child_consumable_count: 2, children: [] };
        const cable = { id: 23, name: '电缆', identifier: 'LOT-23', removed: true };
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=SN-21&type=serial`);
            return ok({ type: 'serial', unit: { id: 7, sn: 'SN-21' }, materials: [module, pipe, cable, child],
                material_tree: [module, cable, pipe] });
        }, { path: '/trace?q=SN-21&type=serial', permissions: ['view work orders'] });
        const groups = table('核心件与半成品树').querySelectorAll('th[scope="rowgroup"]');
        expect([...groups].map((heading) => heading.textContent)).toEqual(['工序 3 · 安装管路', '工序 20 · 装配准备', '未分工序']);
        expect(container.textContent).toContain('密封件');
        expect(container.textContent).toContain('已拆下');
        expect(container.textContent).toContain('含 2 批工单级耗材');
        expect(container.querySelector('a[href="/trace?type=serial&q=PIPE-22"]').textContent).toBe('PIPE-22');
        await click('折叠全部');
        expect(container.textContent).not.toContain('密封件');
        await click('展开全部');
        expect(container.textContent).toContain('密封件');
        await change(field('搜索物料树'), 'lot-21');
        expect(container.textContent).toContain('装配模组');
        expect(container.textContent).toContain('密封件');
        expect(container.textContent).not.toContain('管路总成');
        await openTab('平铺明细表');
        expect(table('用料清单').textContent).toContain('LOT-21');
        expect(table('用料清单').textContent).toContain('0.1234');
    });

    it('searches with internal query parameters and links the result to its order', async () => {
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=WO-12&type=work_order`);
            return ok({ type: 'work_order', order: { id: 12, order_no: 'WO-12', status: 'IN_PROGRESS' }, units: [] });
        }, { path: '/trace?q=WO-12&type=work_order', permissions: ['view work orders'] });
        expect(container.querySelector('h1').textContent).toBe('产品追溯');
        expect(container.querySelector('[role="tablist"]')).toBeNull();
        expect(container.querySelector('a[href="/orders/12"]').textContent).toBe('打开生产工单');
    });

    it('renders strict bounds, ipqc_items, supervisor signature, and concession release records on trace', async () => {
        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/after-sales/unit?serial=SN-CONC`);
            return ok({
                serial: 'SN-CONC', shipped_at: stamp,
                process_inspections: {
                    inspection_results: [{ id: 1, step_no: 2, cycle: 1, item_label: '绝缘电阻', numeric_value: '2.50',
                        spec_min: 2, spec_min_inclusive: false, unit: 'MΩ', category: '安规', standard_text: 'GB4793', verdict: 'ok' }],
                    ipqc_items: [{ id: 2, step_no: 2, cycle: 1, item_label: '绝缘电阻', numeric_value: '2.60',
                        spec_min: 2, spec_min_inclusive: false, unit: 'MΩ', verdict: 'ok' }],
                    inspection_signatures: [{ id: 3, step_no: 2, cycle: 1, role_type: 'supervisor', signer_name: '张主管', signed_at: stamp }],
                    concessions: [{ id: 4, step_no: 2, concession_ref: 'CON-99', approver_name: '李质量', cleared_at: stamp, clear_reason: '工程特采' }],
                },
            });
        }, { path: '/trace', roles: ['After Sales'], permissions: ['trace.after-sales'] });
        await change(field('出厂 SN'), 'SN-CONC');
        await click('查询');
        expect(container.textContent).toContain('>2');
        expect(container.textContent).toContain('IPQC 专检复核记录');
        expect(container.textContent).toContain('主管');
        expect(container.textContent).toContain('受控让步放行记录');
        expect(container.textContent).toContain('让步 CON-99');
    });

    it('生产履历默认仅看关键节点，支持分类查看绑料、检验工时和全部事件的中文摘要', async () => {
        const history = [
            ['step_finished', '工序 20 · 电控安装'],
            ['component_bound', 'SW · 开关（SW-9）'],
            ['semi_finished_stock_received', '入库单 RCPT-17 · 库位 SF-B01'],
            ['process_inspection_recorded', '过程检验合格'],
            ['production_time_finish', '完成本班作业'],
            ['component_unbound', '撤销 SW-9'],
        ].map(([event, summary], id) => ({ id, summary, processed_at: stamp, parameters: { event, restore_quota: event === 'component_unbound' } }));
        await mount(<TracePage />, () => ok({ type: 'serial', unit, history }), {
            path: '/trace?q=SN-041&type=serial', permissions: ['view work orders'],
        });
        expect(table('生产过程')).toBeNull();
        await openTab('生产履历');
        expect(tab('生产履历').querySelector('.mes-count').textContent).toBe('6');
        const summaries = () => [...table('生产过程').querySelectorAll('tbody tr')].map((row) => row.cells[2].textContent);
        expect(button('关键节点').getAttribute('aria-pressed')).toBe('true');
        expect(summaries()).toEqual([history[0].summary, history[2].summary]);
        await click('绑料记录');
        expect(summaries()).toEqual([history[1].summary, history[5].summary]);
        expect(table('生产过程').textContent).toContain('撤销误绑');
        await click('检验与工时');
        expect(summaries()).toEqual([history[3].summary, history[4].summary]);
        await click('全部事件');
        expect(summaries()).toEqual(history.map((row) => row.summary));
    });

    it('内部序列号追溯时间线将全部高频与扩展事件键渲染为规范中文', async () => {
        const eventCases = [
            ['started', '单台投产'],
            ['unit_label_prepared', '标签准备'],
            ['unit_label_confirmed', '标签回扫确认'],
            ['unit_label_reprint_authorized', '授权补打标签'],
            ['label_applied', '实物贴标'],
            ['process_serial_rebound', '重绑过程序列号'],
            ['subassembly_registered', '部装件登记'],
            ['unit_step_completed', '工序完工'],
            ['production_time_start', '开始计时'],
            ['production_time_resume', '恢复计时'],
            ['production_time_join', '加入计时'],
            ['production_time_takeover', '接班续计'],
            ['production_time_finish', '完工停计'],
            ['production_time_leave', '离岗停计'],
            ['production_time_interrupted', '异常中断计时'],
            ['production_time_auto_paused_idle', '空闲自动暂停计时'],
            ['production_time_paused', '暂停计时'],
            ['production_time_correction_requested', '发起工时补正'],
            ['production_time_correction_future', '工时补正'],
            ['production_time_future_action', '工时记录'],
            ['blocked', '质量冻结'],
            ['unblocked', '解除冻结'],
            ['scrapped', '整机报废'],
            ['station_action_recorded', '工位动作登记'],
            ['terminal_label_reprint', '终端补打标签'],
            ['terminal_ownership_transferred', '终端作业交接'],
            ['terminal_secondary_signed', '终端次签确认'],
            ['terminal_exception_opened', '终端异常上报'],
            ['terminal_exception_resolved', '终端异常关闭'],
            ['station_cosigned', '工位会签确认'],
            ['preassembly_completed', '预装工序完工'],
            ['stock_preassembly_received', '预装件入库'],
            ['stock_preassembly_bound', '绑定预装件'],
            ['stock_preassembly_removed', '拆下预装件'],
            ['unit_shortage_authorized', '授权缺料放行'],
            ['unit_shortage_resolved', '缺料补齐关闭'],
            ['unit_shortage_cancelled', '撤销缺料授权'],
            ['unit_shortage_secondary_signed', '缺料授权次签'],
            ['bad_part_quarantined', '坏件扫码隔离'],
            ['bad_part_disposed', '坏件处置完成'],
            ['serial_rework_open', '发起返工'],
            ['rework_reopened', '重开返工'],
            ['rework_handover', '返工交接'],
            ['rework_reassigned', '返工改派'],
            ['rework_claim_released', '释放返工签收'],
            ['concession_released', '受控让步放行'],
            ['process_inspection_hold_cleared', '解除过程检验冻结'],
            ['ipqc_hold_cleared', '解除 IPQC 冻结'],
            ['process_inspection_release_reopened', '重开检验放行'],
            ['inspection_self_reauthenticated', '自检身份复核'],
            ['test_task_opened', '创建测试任务'],
            ['test_task_started_at_instrument', '仪器开始测试'],
            ['test_report_attached', '关联测试报告'],
            ['test_report_reviewed', '测试报告复核'],
            ['test_retest_authorized', '授权复测'],
            ['enterprise_scrap_decision_recorded', '登记报废审批'],
            ['replacement_authorized', '批准补投替代'],
            ['replacement_launched', '补投单台上线'],
            ['finished_receipt_reversed', '成品入库冲销'],
            ['semi_finished_stock_received', '半成品入库'],
            ['semi_finished_receipt_reversed', '半成品入库冲销'],
            ['completed_record_corrected', '完工记录更正'],
            ['issue_routed', '异常分派处理'],
            ['issue_escalated', '异常升级处理'],
            ['recovery_disposition', '拆件回收处置'],
            ['engineering_disposition_confirmed', '工程变更处置确认'],
            ['engineering_change_migrated', '工程变更迁移至新版本'],
            ['engineering_change_custom', '工程变更处置'],
        ];
        const history = eventCases.map(([event], index) => ({
            id: index + 1,
            processed_at: stamp,
            parameters: { event },
            workstation: { name: '总装 01' },
            operator: { name: '王师傅' },
            result: 'ok',
        }));

        await mount(<TracePage />, (url) => {
            expect(url).toBe(`${apiRoot}/trace/search?q=SN-EVENTS&type=serial`);
            return ok({ type: 'serial', unit: { id: 99, sn: 'SN-EVENTS', status: 'in_production' }, history });
        }, { path: '/trace?q=SN-EVENTS&type=serial', permissions: ['view work orders'] });

        await openTab('生产履历');
        await click('全部事件');
        const rows = [...table('生产过程').querySelectorAll('tbody tr')];
        expect(rows).toHaveLength(eventCases.length);
        eventCases.forEach(([eventKey, expectedLabel], index) => {
            const eventCell = rows[index].cells[1].textContent;
            expect(eventCell, eventKey).toBe(expectedLabel);
            expect(eventCell).not.toBe(eventKey);
        });
    });
});

describe('系统设置与总览', () => {
    it.each([undefined, 'lg', 'xl'])('applies the requested drawer width while preserving its drawer behavior (%s)', async (size) => {
        await act(async () => root.render(<MotionConfig reducedMotion="never">
            <AnimatedDrawer open title="编辑" size={size} onClose={() => {}}>内容</AnimatedDrawer>
        </MotionConfig>));
        const drawer = settingsDialog('编辑');
        expect(drawer.classList.contains('mes-overlay--drawer')).toBe(true);
        const panel = drawer.querySelector('.mes-overlay__panel');
        expect(panel.classList.contains('mes-overlay__panel--lg')).toBe(size === 'lg');
        expect(panel.classList.contains('mes-overlay__panel--xl')).toBe(size === 'xl');
    });

    it('shows recorded and crew-adjusted shift hours and only allows independent approvals', async () => {
        const approve = vi.fn();
        const requests = await mount(<ShiftTimeReportTab />, (url, options) => {
            if (url === `${apiRoot}/wallboard`) return ok(board);
            if (url.endsWith('/approve')) {
                approve(url, options.method, JSON.parse(options.body));
                return ok({ id: 3, state: 'approved' });
            }
            expect(url).toBe(`${apiRoot}/reports/shift-time?line_id=7&business_date=${date}`);
            return ok({ line, recorded_man_hours: 7.25, crew_adjusted_man_hours: 21.75,
                shifts: [{ shift, crew_multiplier: 3, recorded_man_hours: 7.25, crew_adjusted_man_hours: 21.75, segments: [] }],
                pending_corrections: [{ id: 1, requested_by: 4, user_id: 8 }, { id: 2, requested_by: 5, user_id: 4 },
                    ...(!approve.mock.calls.length ? [{ id: 3, requested_by: 5, user_id: 8 }] : [])],
            });
        }, { path: '/settings' });
        expect(container.textContent).toContain('记录工时（扫码人）');
        expect(container.textContent).toContain('折算班组人时（× 定编系数）');
        expect(container.textContent).toContain('7.25 h');
        expect(container.textContent).toContain('21.75 h');
        expect(container.textContent).toContain('3.000');
        expect([...container.querySelectorAll('button')].filter((item) => item.textContent === '审核通过')).toHaveLength(1);
        await click('审核通过');
        await change(field('审批备注（选填）'), '已核对工位记录');
        await click('通过补正');
        expect(approve).toHaveBeenCalledExactlyOnceWith(`${apiRoot}/reports/shift-time/corrections/3/approve`, 'POST', { note: '已核对工位记录' });
        expect(requests.mock.calls.filter(([url]) => url.includes('shift-time?'))).toHaveLength(2);
        expect(container.textContent).not.toContain('审核通过');
    });

    it.each([
        { browserId: null, action: '绑定当前浏览器为此工位', replace: false, initialLabel: '', label: 'ST-6-PC3' },
        { browserId: 31, action: '替换本机绑定', replace: true, initialLabel: 'ST-6-PC1', label: 'ST-6-PC1-NEW' },
    ])('binds the terminals with replace=$replace and opens the returned terminal route', async ({ browserId, action, replace, initialLabel, label }) => {
        const open = vi.spyOn(navigation, 'openBoundTerminal').mockImplementation(() => {});
        const requests = await mountAdminSettings((url) => {
            if (url === terminalPath) return ok(terminalRoster(browserId));
            expect(url).toBe(`${terminalPath}/6/bind`);
            return ok({ terminal_url: '/mes/terminal', station });
        });

        await click(action);
        const dialog = container.querySelector('dialog[open]');
        expect(dialog.textContent).toContain('退出管理员账号');
        const name = field('终端名称/编号（可选，如 125-01-PC1）', dialog);
        expect(name.value).toBe(initialLabel);
        await change(name, `  ${label}  `);
        await click('绑定并进入终端', dialog);

        const binds = requests.mock.calls.filter(([url]) => url === `${terminalPath}/6/bind`);
        expect(binds).toHaveLength(1);
        expect(binds[0][1].method).toBe('POST');
        expect(JSON.parse(binds[0][1].body)).toEqual({ replace, label });
        expect(open).toHaveBeenCalledOnce();
        expect(requests.mock.calls.filter(([url]) => url.endsWith('/me'))).toHaveLength(1);
    });

    it('shows each terminal’s worker, expiry and browser state, then unbinds only the selected terminal', async () => {
        let bindings = terminals;
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster(31, bindings));
            expect([options.method, url]).toEqual(['DELETE', `${terminalPath}/bindings/42`]);
            bindings = bindings.filter(({ id }) => id !== 42);
            return ok({ id: 42 });
        });
        const modules = container.querySelector('[role="tablist"][aria-label="设置模块"]');
        expect([...modules.querySelectorAll('[role="tab"]')].map((tab) => tab.textContent)).toEqual([
            '工位终端', '车间工人与工牌', '工作台账号与权限', '班次设置', '班报与工时补正', '交接班记录', '标签模板', '发号规则',
            '计量单位别名', 'ERP 同步状态', 'Webhook 回调', 'API 密钥', '审计日志', '回收站', '账号安全',
        ]);
        expect(button('工位终端', modules).getAttribute('aria-selected')).toBe('true');
        expect(container.querySelector('[role="tabpanel"]').textContent).not.toContain('工牌名册');
        const table = container.querySelector('table[aria-label="工位终端"]');
        const terminalEntry = (label) => [...table.querySelectorAll('strong')]
            .find((item) => item.textContent === label)?.parentElement;
        const current = terminalEntry('ST-6-PC1');
        const other = terminalEntry('ST-6-PC2');
        const expiry = (value) => `到期 ${new Date(value).toLocaleString('zh-CN', { hour12: false })}`;
        expect(table.textContent).toContain('2 / 3 台');
        expect(current.textContent).toContain('当前浏览器');
        expect(current.textContent).toContain('在岗员工');
        expect(current.textContent).toContain(expiry(terminals[0].expires_at));
        expect(other.textContent).not.toContain('当前浏览器');
        expect(other.textContent).toContain('未上岗');
        expect(other.textContent).toContain(expiry(terminals[1].expires_at));

        await click('解绑', other);
        const dialog = container.querySelector('dialog[open]');
        expect(dialog.textContent).toContain('ST-6-PC2');
        await click('确认', dialog);

        expect(requests.mock.calls.filter(([, options]) => options.method === 'DELETE').map(([url]) => url))
            .toEqual([`${terminalPath}/bindings/42`]);
        expect(table.textContent).toContain('1 / 3 台');
        expect(terminalEntry('ST-6-PC1').textContent).toContain('当前浏览器');
        expect(terminalEntry('ST-6-PC2')).toBeUndefined();
    });

    it('registers a badge worker using only an employee number, name and production line', async () => {
        const save = vi.fn(() => ok(worker));
        const requests = await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster(save.mock.calls.length ? [worker] : []));
            if (url === workersPath && options.method === 'POST') return save(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        expect(button('工人名册').getAttribute('aria-selected')).toBe('true');
        expect(container.textContent).toContain('本产线普通工位默认放行');
        expect(container.textContent).not.toContain('能力包');
        await click('录入工人');
        const editor = settingsDialog('录入工人');
        expect(editor.querySelector('.mes-overlay__panel--lg')).toBeTruthy();
        expect(editor.querySelector('[name="password"],[type="email"]')).toBeNull();
        expect(editor.querySelector('[name="pin"][type="password"]').required).toBe(false);
        expect(editor.textContent).not.toContain('角色');
        expect(field('录入后立即启用工牌', editor).checked).toBe(true);
        expect(field('工位作业（含互检签核）', editor).checked).toBe(true);
        await change(field('工号', editor), worker.employee_code);
        await change(field('姓名', editor), worker.name);
        await toggle('L07 · 整机装配', editor);
        await click('保存工人', editor);
        expect(save).toHaveBeenCalledExactlyOnceWith({
            employee_code: worker.employee_code, name: worker.name, line_ids: [line.id], craft_ids: [],
            issue_badge: true, can_operate_station: true, can_material_sign: false,
        });
        const row = container.querySelector('table[aria-label="工人名册"] tbody');
        for (const text of ['G012', '终检员工', '整机装配', '已生效', '互检签核', '电工证', '2029-12-31']) expect(row.textContent).toContain(text);
        expect(requests.mock.calls.some(([url]) => url.includes('capability-packs'))).toBe(false);
    });

    it('filters the roster by worker, line, craft and badge status, then clears the selection and filters', async () => {
        const requests = await mountWorkers(() => ok(roster()));
        await toggle('选择工人 终检员工（G012）');
        expect(container.querySelector(':scope > .ws-batchbar').textContent).toContain('已选 1 人');
        await change(field('产线'), String(line.id));
        expect(container.textContent).not.toContain('已选 1 人');
        await change(field('特殊技能'), String(wiring.id));
        await change(field('工牌状态'), 'assigned');
        await change(field('搜索姓名或工号'), '  G012  ');
        await click('搜索');
        const [url] = requests.mock.lastCall;
        expect(Object.fromEntries(new URL(url, 'http://localhost').searchParams)).toEqual({
            q: 'G012', line_id: String(line.id), craft_id: String(wiring.id), badge_status: 'assigned',
        });
        await click('清除筛选');
        expect(requests.mock.lastCall[0]).toBe(workersPath);
        expect(field('搜索姓名或工号').value).toBe('');
    });

    it.each(['paste', 'file'])('previews a worker %s import, maps row errors and retries edited rows', async (source) => {
        const submit = vi.fn((body) => body.workers[1].badge_code === 'USED'
            ? Response.json({ errors: { 'workers.1.badge_code': ['该工牌码已被使用。'] } }, { status: 422 })
            : ok({ created_count: 2 }));
        await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster());
            if (url === `${workersPath}/batch` && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        await click('批量录入工人');
        const editor = settingsDialog('批量录入工人');
        expect(editor.querySelector('.mes-overlay__panel--xl')).toBeTruthy();
        await toggle('L07 · 整机装配', editor);
        await toggle(wiring.name, editor);
        await click('Excel / CSV 粘贴与上传', editor);
        const template = editor.querySelector('a[download="车间工人批量录入模板.csv"]');
        expect(decodeURIComponent(template.href)).toContain('工号,姓名,工牌码（留空默认同工号）,特殊技能（可选，顿号分隔）');
        if (source === 'paste') {
            await change(field('粘贴 Excel 或 CSV 内容', editor), '工号\t姓名\t工牌码\t特殊技能\nG101\t张三\t\t\nG102\t李四\tUSED\t耐压测试、 电气接线');
            await click('解析到可编辑表格', editor);
        } else {
            const csv = '\uFEFF工号,姓名,工牌码,特殊技能\r\nG101,张三,,\r\nG102,"李,四",USED,耐压测试、 电气接线';
            const file = new File([csv], 'workers.csv', { type: 'text/csv' });
            Object.defineProperty(file, 'text', { value: async () => csv });
            const upload = field('上传 CSV 文件', editor);
            Object.defineProperty(upload, 'files', { value: [file] });
            await act(async () => upload.dispatchEvent(new Event('change', { bubbles: true })));
        }
        expect(submit).not.toHaveBeenCalled();
        expect(field('第 2 行 姓名', editor).value).toBe(source === 'paste' ? '李四' : '李,四');
        await click('确认批量录入', editor);
        expect(editor.textContent).toContain('第 2 行 工牌码：该工牌码已被使用。');
        await change(field('第 2 行 自定义工牌码', editor), 'NEW102');
        await click('确认批量录入', editor);
        expect(submit).toHaveBeenCalledTimes(2);
        expect(submit.mock.lastCall[0]).toEqual({
            line_ids: [line.id], craft_ids: [wiring.id], issue_badge: true, can_operate_station: true, can_material_sign: false,
            workers: [
                { employee_code: 'G101', name: '张三' },
                { employee_code: 'G102', name: source === 'paste' ? '李四' : '李,四', badge_code: 'NEW102', craft_ids: [testing.id, wiring.id] },
            ],
        });
        expect(container.textContent).toContain('已批量录入 2 名工人');
    });

    it('previews full-width comma separated workers and keeps the last row editable', async () => {
        await mountWorkers(() => ok(roster()));
        await click('批量录入工人');
        const editor = settingsDialog('批量录入工人');
        await click('Excel / CSV 粘贴与上传', editor);
        await change(field('粘贴 Excel 或 CSV 内容', editor), '工号，姓名，工牌码，特殊技能\nG101，"张，三"，，耐压测试\nG102，李四，，');
        await click('解析到可编辑表格', editor);
        expect(field('第 1 行 工号', editor).value).toBe('G101');
        expect(field('第 1 行 姓名', editor).value).toBe('张，三');
        expect(field('第 1 行 特殊技能', editor).value).toBe('耐压测试');
        expect(field('第 2 行 姓名', editor).value).toBe('李四');
        await click('删除第 1 行', editor);
        expect(field('第 1 行 工号', editor).value).toBe('G102');
        expect(button('删除第 1 行', editor).disabled).toBe(true);
    });

    it('shows assigned inactive lines and saves their removal from a worker', async () => {
        const retired = { id: 8, code: 'L08', name: '旧装配线' };
        const employee = { ...worker, lines: [line, retired], line_ids: [line.id, retired.id, 9] };
        const save = vi.fn(() => ok(worker));
        await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster([employee]));
            if (url === `${workersPath}/${worker.user_id}` && options.method === 'PATCH') return save(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        await click('权限与工牌');
        const editor = settingsDialog('权限与工牌 · 终检员工');
        for (const label of ['L08 · 旧装配线（未启用）', '产线 #9（未启用）']) {
            expect(field(label, editor).checked).toBe(true);
            await toggle(label, editor);
        }
        expect(field('L07 · 整机装配', editor).checked).toBe(true);
        await click('保存工人资料', editor);
        expect(save).toHaveBeenCalledExactlyOnceWith({ line_ids: [line.id] });
    });

    it('saves worker changes, manages badge replacement and revocation, and enables workbench login', async () => {
        let employee = { ...worker };
        const badgePath = `${apiRoot}/settings/badges/${worker.user_id}`;
        const detailPath = `${workersPath}/${worker.user_id}`;
        const requests = await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster([employee]));
            if (url === detailPath && options.method === 'PATCH') {
                employee = { ...employee, ...JSON.parse(options.body), crafts: [testing] };
                return ok(employee);
            }
            if (url === badgePath) {
                employee = { ...employee, badge_assigned: options.method !== 'DELETE' };
                return ok(options.body && JSON.parse(options.body).generate ? { issued_code: 'GENERATED-012' } : {});
            }
            if (url === `${detailPath}/enable-workbench` && options.method === 'POST') {
                employee = { ...employee, workbench_login_enabled: true };
                return ok(employee);
            }
            throw new Error(`Unexpected request ${url}`);
        });
        await click('权限与工牌');
        let editor = settingsDialog('权限与工牌 · 终检员工');
        await change(field('姓名', editor), '张晓');
        await toggle('产线物料签收', editor);
        await toggle(testing.name, editor);
        await click('保存工人资料', editor);
        const writes = (path) => requests.mock.calls.filter(([url]) => url === path).map(([, { method, body }]) =>
            [method, body && JSON.parse(body)]);
        expect(writes(detailPath)).toEqual([['PATCH', {
            name: '张晓', craft_ids: [testing.id], can_material_sign: true,
        }]]);
        const table = container.querySelector('table[aria-label="工人名册"]');
        expect(table.textContent).toContain(testing.name);
        await click('权限与工牌', table);
        editor = settingsDialog('权限与工牌 · 张晓');
        expect(editor.querySelector('.mes-overlay__panel--lg')).toBeTruthy();
        expect(field(testing.name, editor).checked).toBe(true);
        for (const action of ['按工号重绑', '自定义/扫码重绑工牌码', '生成随机工牌码']) {
            await click(action, editor);
            const confirmation = settingsDialog(action);
            if (action === '自定义/扫码重绑工牌码') await change(field('新工牌码', confirmation), 'REISSUED-012');
            await click('确认', confirmation);
        }
        const issued = settingsDialog('已生成工牌码');
        expect(field('新工牌码', issued).value).toBe('GENERATED-012');
        const writeText = vi.fn().mockResolvedValue(undefined);
        setProperty(navigator, 'clipboard', { value: { writeText } });
        await click('复制工牌码', issued);
        expect(writeText).toHaveBeenCalledExactlyOnceWith('GENERATED-012');
        await click('关闭', issued);
        await click('吊销工牌', editor);
        await click('确认', settingsDialog('吊销工牌'));
        expect(writes(badgePath)).toEqual([
            ['POST', { badge_code: worker.employee_code }], ['POST', { badge_code: 'REISSUED-012' }],
            ['POST', { generate: true }], ['DELETE', undefined],
        ]);
        expect(table.textContent).toContain('未发牌');
        await act(async () => editor.querySelector('summary').click());
        expect(field('初始密码', editor).maxLength).toBe(512);
        await change(field('初始密码', editor), 'initial-password');
        expect(field('首次登录时修改密码', editor).checked).toBe(true);
        await click('开通工作台密码登录', editor);
        expect(writes(`${detailPath}/enable-workbench`)).toEqual([['POST', { password: 'initial-password', force_password_change: true }]]);
        expect(table.textContent).toContain('兼工作台');
        expect(container.textContent).toContain('继续配置后台菜单权限');
        await click('权限与工牌', table);
        const upgraded = settingsDialog('权限与工牌 · 张晓');
        expect(upgraded.textContent).not.toContain('开通工作台密码登录');
        expect(upgraded.querySelector('input[readonly][value="GENERATED-012"]')).toBeNull();
    });

    it('allows supervisors to edit only skills on an individual worker', async () => {
        let employee = worker;
        const save = vi.fn((body) => {
            employee = { ...worker, craft_ids: body.craft_ids, crafts: [wiring] };
            return ok(employee);
        });
        const requests = await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster([employee], false));
            if (url === `${userCraftsPath}/12` && options.method === 'PUT') return save(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        }, false);
        expect(container.textContent).not.toContain('录入工人');
        await click('配置特殊技能');
        const editor = settingsDialog('配置特殊技能 · 终检员工');
        for (const text of ['整机装配', '已生效']) expect(editor.textContent).toContain(text);
        for (const text of ['吊销工牌', '开通工作台密码登录', '保存工人资料']) expect(editor.textContent).not.toContain(text);
        expect(editor.querySelector('[name="name"],[name="password"],[name="employee_code"]')).toBeNull();
        await toggle(wiring.name, editor);
        await click('保存特殊技能', editor);
        expect(save).toHaveBeenCalledExactlyOnceWith({ craft_ids: [wiring.id] });
        expect(container.querySelector('table[aria-label="工人名册"]').textContent).toContain(wiring.name);
        expect(requests.mock.calls.filter(([, { method }]) => method).map(([url]) => url)).toEqual([`${userCraftsPath}/12`]);
    });

    it.each([
        [false, '批量配置特殊技能', wiring.name, 'craft_ids', wiring.id],
        [true, '批量配置特殊技能', wiring.name, 'craft_ids', wiring.id],
        [true, '批量调整所属产线', 'L07 · 整机装配', 'line_ids', line.id],
    ])('submits all three batch modes with the selected workers (admin=%s, action=%s)', async (admin, action, label, key, id) => {
        const path = admin ? `${workersPath}/batch-update` : `${userCraftsPath}/batch`;
        const save = vi.fn(() => ok({ updated_count: 2 }));
        const colleague = { ...worker, user_id: 13, name: '张三', employee_code: 'G013' };
        await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster([worker, colleague], admin));
            if (url === path && options.method === 'POST') return save(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        }, admin);
        for (const mode of ['add', 'remove', 'replace']) {
            await toggle('选择工人 终检员工（G012）');
            await toggle('选择工人 张三（G013）');
            const batchBar = container.querySelector(':scope > .ws-batchbar');
            expect(batchBar.textContent).toContain('已选 2 人');
            if (!admin) expect(batchBar.textContent).not.toContain('批量调整所属产线');
            await click(action, batchBar);
            const editor = settingsDialog(action);
            await change(field('操作模式', editor), mode);
            await toggle(label, editor);
            await click('确认批量更新', editor);
            expect(container.textContent).not.toContain('已选 2 人');
        }
        const modeKey = admin ? (key === 'line_ids' ? 'line_mode' : 'craft_mode') : 'mode';
        expect(save.mock.calls.map(([body]) => body)).toEqual(['add', 'remove', 'replace'].map((mode) =>
            ({ user_ids: [12, 13], [modeKey]: mode, [key]: [id] })));
    });

    it('loads the common skill presets from the empty catalog for a supervisor', async () => {
        let items = [];
        const requests = await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster([], false));
            if (url === craftsPath) return ok({ items });
            if (url === `${craftsPath}/presets` && options.method === 'POST') {
                items = ['电装接线', '氩弧焊', '气密氦检', '耐压测试'].map((name, id) => ({ id, name, user_count: 0 }));
                return ok({ created: items, skipped: [], items });
            }
            throw new Error(`Unexpected request ${url}`);
        }, false);
        await click('特殊技能库');
        await click('一键载入常用车间特殊技能');
        expect(requests.mock.calls.filter(([url]) => url === `${craftsPath}/presets`)).toHaveLength(1);
        const table = container.querySelector('table[aria-label="特殊技能库"]');
        expect([...table.querySelectorAll('tbody tr')].map((row) => row.cells[0].textContent)).toEqual(['电装接线', '氩弧焊', '气密氦检', '耐压测试']);
        expect(container.textContent).not.toContain('一键载入常用车间特殊技能');
    });

    it('clears a failed craft edit when the dialog closes', async () => {
        await mountWorkers((url, options) => {
            if (isRosterRead(url, options)) return ok(roster());
            if (url === craftsPath && !options.method) return ok({ items: [wiring] });
            if (url === `${craftsPath}/${wiring.id}` && options.method === 'PATCH') {
                return Response.json({ errors: { name: ['该技能名称已存在。'] } }, { status: 422 });
            }
            throw new Error(`Unexpected request ${url}`);
        });
        await click('特殊技能库');
        const card = container.querySelector('table[aria-label="特殊技能库"]').closest('section');
        await click('编辑', card);
        const editor = settingsDialog('编辑特殊技能');
        await click('保存特殊技能', editor);
        expect(editor.textContent).toContain('该技能名称已存在。');
        await click('关闭', editor);
        expect(card.querySelector(':scope > [role="alert"]')).toBeNull();
    });

    it('creates, edits and deletes dictionary entries and explains why a referenced entry cannot be deleted', async () => {
        let rows = [wiring];
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url.startsWith(workersPath)) return ok(roster());
            if (url === craftsPath && !options.method) return ok({ items: rows });
            if (url === craftsPath && options.method === 'POST') {
                rows = [...rows, { id: 55, user_count: 0, pack_count: 0, ...JSON.parse(options.body) }];
                return ok(rows[1]);
            }
            if (url === `${craftsPath}/55` && options.method === 'PATCH') {
                rows = [wiring, { ...rows[1], ...JSON.parse(options.body) }];
                return ok(rows[1]);
            }
            if (url === `${craftsPath}/52` && options.method === 'DELETE') {
                return Response.json({ message: '无法删除。', errors: { craft: ['该特殊技能仍关联员工。'] } }, { status: 422 });
            }
            if (url === `${craftsPath}/55` && options.method === 'DELETE') {
                rows = [wiring];
                return ok({ id: 55 });
            }
            throw new Error(`Unexpected request ${url}`);
        });
        await click('车间工人与工牌');
        await click('特殊技能库');
        const table = container.querySelector('table[aria-label="特殊技能库"]');
        const craftRow = (name) => [...table.querySelectorAll('tbody tr')].find((row) => row.cells[0]?.textContent === name);
        await click('新增特殊技能');
        const create = settingsDialog('新增特殊技能');
        await change(field('名称', create), '新技能');
        await click('保存特殊技能', create);
        await click('编辑', craftRow('新技能'));
        const edit = settingsDialog('编辑特殊技能');
        expect(field('名称', edit).value).toBe('新技能');
        await change(field('名称', edit), '焊接');
        await change(field('适用说明', edit), '手工焊接');
        await click('保存特殊技能', edit);
        expect(craftRow('焊接').textContent).toContain('手工焊接');

        await click('删除', craftRow(wiring.name));
        await click('确认', settingsDialog('删除特殊技能'));
        expect(settingsDialog('删除特殊技能').textContent).toContain('该特殊技能仍关联员工。');
        await click('取消', settingsDialog('删除特殊技能'));
        expect(table.closest('section').querySelector(':scope > [role="alert"]')).toBeNull();
        await click('删除', craftRow('焊接'));
        await click('确认', settingsDialog('删除特殊技能'));
        expect(craftRow('焊接')).toBeUndefined();
        expect(craftRow(wiring.name)).toBeDefined();
        const writes = requests.mock.calls.filter(([url, options]) => url.startsWith(craftsPath) && options.method);
        expect(writes.map(([url, { method, body }]) => [url, method, body && JSON.parse(body)])).toEqual([
            [craftsPath, 'POST', { name: '新技能', description: null }],
            [`${craftsPath}/55`, 'PATCH', { name: '焊接', description: '手工焊接' }],
            [`${craftsPath}/52`, 'DELETE', undefined],
            [`${craftsPath}/55`, 'DELETE', undefined],
        ]);
    });

    it.each([
        ['姓名\t登录账号\t邮箱\t密码\n陈晓\tchen\t\t', null],
        ['姓名，登录账号，邮箱，密码\n陈晓，chen，，', null],
        ['"陈晓,chen', '引号未闭合'],
        [Array.from({ length: 201 }, (_, index) => `陈晓,chen${index}`).join('\n'), '请录入 1 至 200 行待注册用户。'],
    ])('validates batch import separators and input bounds', async (pasted, error) => {
        await mountAdminSettings((url) => {
            if (url === terminalPath) return ok(terminalRoster());
            return ok([]);
        });
        await click('工作台账号与权限');
        await click('批量注册');
        const drawer = container.querySelector('dialog[open]');
        await click('文本粘贴 / CSV 导入', drawer);
        await change(field('粘贴 Excel 或 CSV 内容', drawer), pasted);
        await click('解析到待注册列表', drawer);
        if (error) {
            expect(drawer.textContent).toContain(error);
        } else {
            expect(field('第 1 行 姓名', drawer).value).toBe('陈晓');
            expect(field('第 1 行 登录账号', drawer).value).toBe('chen');
        }
    });

    it('requests the selected account view and displays the returned roles in Chinese', async () => {
        const requests = await mountAdminSettings((url) => {
            const view = new URL(url, 'http://localhost').searchParams.get('access_mode');
            return ok([{ id: 12, name: view === 'workstation' ? '终检工位' : '陈晓', username: 'A12', line_ids: [], roles }]);
        }, '/settings?tab=users');
        const table = container.querySelector('table[aria-label="租户用户"]');
        expect(table.textContent).toContain('系统管理员、产线主管、售后追溯、现场操作员、测试员、仓库主管');
        for (const { name } of roles) expect(table.textContent).not.toContain(name);
        expect(button('工作台账号').getAttribute('aria-pressed')).toBe('true');
        await click('工位账号');
        expect(table.textContent).toContain('终检工位');
        await click('全部账号');
        expect(requests.mock.calls.filter(([url]) => url.startsWith(usersPath)).map(([url]) =>
            new URL(url, 'http://localhost').searchParams.get('access_mode'))).toEqual(['workbench', 'workstation', 'all']);
    });

    it('switches all nine job presets, then saves a manually adjusted single account', async () => {
        const save = vi.fn(() => ok({ id: 12 }));
        const requests = await mountAdminSettings((url, options) => {
            if (url === rolesPath) return ok(roles);
            if (url === terminalPath) return ok(terminalRoster());
            if (url === workbenchListPath) return ok([]);
            if (url === usersPath && options.method === 'POST') return save(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        }, '/settings?tab=users');
        await click('新增用户');
        const editor = settingsDialog('新增用户');
        expect(editor.querySelector('.mes-overlay__panel--lg')).toBeTruthy();
        expect(editor.classList.contains('mes-overlay--drawer')).toBe(false);
        expect(editor.textContent).not.toContain('能力包');
        for (const { name } of roles) expect(editor.textContent).not.toContain(name);
        const modules = '[aria-label="工作台模块权限"]';
        expect([...editor.querySelectorAll(`${modules} legend`)].map((element) => element.textContent)).toEqual([
            '工艺与主数据', '工艺步骤协同', '计划与工单', '仓库与物料', '质量与检验', '生产监督与发运', '现场刷卡兼职',
        ]);
        for (const [preset, role, permissions] of [
            ['工艺工程师', '现场操作员', ['工艺路线与工程审批', '查看工单']],
            ['工艺协同 · 质量', '现场操作员', ['质量维护（检验项、拍照、抽检频次、NG 流向）']],
            ['工艺协同 · 安环', '现场操作员', ['安环维护（PPE、安全注意事项）']],
            ['工艺协同 · 班长', '现场操作员', ['班长维护（工装工具清单）']],
            ['PMC 计划员', '现场操作员', ['创建工单', '编辑工单', '查看工单']],
            ['仓库 / 收货员', '现场操作员', ['收货登记', '收货结单', '仓库工作台', '物料发放', '库存管理']],
            ['过程质量 / IQC', '现场操作员', ['过程质量审批', '执行检验', '检验处置']],
            ['终检放行（FQC）', '现场操作员', ['成品终检放行']],
            ['生产主管', '产线主管', ['生产监督']],
            ['发运员', '现场操作员', ['库存管理', '成品发运']],
            ['系统管理员', '系统管理员', []],
            ['售后追溯', '售后追溯', []],
        ]) {
            await click(preset, editor);
            expect(button(preset, editor).getAttribute('aria-pressed')).toBe('true');
            expect(editor.querySelectorAll('button[aria-pressed="true"]')).toHaveLength(1);
            expect(field(role, editor).checked).toBe(true);
            expect([...editor.querySelectorAll(`${modules} input:checked`)].map((input) => input.labels[0].textContent)).toEqual(permissions);
        }
        expect(editor.querySelector(modules)).toBeNull();
        await click('仓库 / 收货员', editor);
        await toggle('库存管理', editor);
        await toggle('产线物料签收', editor);
        expect(editor.textContent).toContain('未发牌');
        await change(field('姓名', editor), '陈晓');
        await change(field('登录账号', editor), 'chen');
        await change(field('初始密码', editor), 'initial-password');
        await click('保存用户', editor);
        expect(save).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
            role_ids: [4], workbench_permissions: ['receiving.receive', 'receiving.close', 'tab:warehouse', 'warehouse.issue', 'execution.material_sign'],
        }));
        expect(requests.mock.calls.some(([url]) => url.includes('capability-packs'))).toBe(false);
    });

    it('allows clearing an existing user email and reloads the user with a null email', async () => {
        let user = {
            id: 12, name: '终检员工', username: 'worker12', email: 'worker12@example.com', account_type: 'user',
            roles: [roles[3]], line_ids: [line.id], workbench_permissions: ['view work orders'], force_password_change: false,
            craft_ids: [], crafts: [],
        };
        const save = vi.fn((options) => {
            user = { ...user, ...JSON.parse(options.body) };
            return ok(user);
        });
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === workbenchListPath) return ok([user]);
            if (url === rolesPath) return ok(roles);
            if (url === `${usersPath}/12`) return options.method === 'PATCH' ? save(options) : ok(user);
            throw new Error(`Unexpected request ${url}`);
        });

        await click('工作台账号与权限');
        await click('编辑');
        const editor = settingsDialog('编辑用户');
        expect(field('现场操作员', editor).checked).toBe(true);
        expect(field('查看工单', editor).checked).toBe(true);
        await toggle('编辑工单', editor);
        const email = field('邮箱（可选）', editor);
        expect(email.value).toBe('worker12@example.com');
        expect(email.required).toBe(false);
        await change(email, '');
        await click('保存用户');

        expect(save).toHaveBeenCalledOnce();
        const patch = JSON.parse(save.mock.calls[0][0].body);
        expect(patch).toMatchObject({ username: 'worker12', email: null, role_ids: [4], workbench_permissions: ['view work orders', 'edit work orders'] });
        expect(patch).not.toHaveProperty('password');
        const row = container.querySelector('table[aria-label="租户用户"] tbody tr');
        expect(row.textContent).toContain('worker12');
        expect(row.cells[3].textContent).toBe('—');
    });

    it('requires an initial password to enable a badge-only account and allows turning login off again', async () => {
        let profile = { id: worker.user_id, name: worker.name, username: worker.username, roles: [roles[3]],
            account_type: 'user', line_ids: [line.id], workbench_login_enabled: false };
        const save = vi.fn((body) => {
            profile = { ...profile, workbench_login_enabled: body.workbench_login_enabled };
            return ok(profile);
        });
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === rolesPath) return ok(roles);
            if (url === workbenchListPath) return ok([]);
            if (url.startsWith(`${usersPath}?`) && url.endsWith('access_mode=all')) return ok([profile]);
            if (url === `${usersPath}/${profile.id}`) return options.method === 'PATCH' ? save(JSON.parse(options.body)) : ok(profile);
            throw new Error(`Unexpected request ${url}`);
        }, '/settings?tab=users');
        await click('全部账号');
        await click('编辑');
        let editor = settingsDialog('编辑用户');
        expect(editor.textContent).toContain('当前状态：仅工牌');
        expect(field('允许密码登录工作台', editor).checked).toBe(false);
        expect(editor.querySelector('[name="password"]')).toBeNull();
        await toggle('允许密码登录工作台', editor);
        const password = field('初始密码', editor);
        expect(password.required).toBe(true);
        await click('保存用户', editor);
        expect(save).not.toHaveBeenCalled();
        await change(password, 'initial-password');
        await click('保存用户', editor);
        expect(save).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ workbench_login_enabled: true, password: 'initial-password' }));

        await click('编辑');
        editor = settingsDialog('编辑用户');
        expect(editor.textContent).toContain('当前状态：已开通密码登录');
        expect(field('允许密码登录工作台', editor).checked).toBe(true);
        await toggle('允许密码登录工作台', editor);
        await click('保存用户', editor);
        expect(save).toHaveBeenCalledTimes(2);
        expect(save.mock.lastCall[0].workbench_login_enabled).toBe(false);
        expect(save.mock.lastCall[0]).not.toHaveProperty('password');
    });

    it('keeps the current administrator’s workbench login enabled', async () => {
        const self = { id: 4, name: '管理员', username: 'admin', account_type: 'user',
            roles: [roles[0]], line_ids: [], workbench_login_enabled: true };
        await mountAdminSettings((url) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === rolesPath) return ok(roles);
            if (url === workbenchListPath) return ok([self]);
            if (url === `${usersPath}/${self.id}`) return ok(self);
            throw new Error(`Unexpected request ${url}`);
        }, '/settings?tab=users');
        await click('编辑');
        const editor = settingsDialog('编辑用户');
        const control = field('允许密码登录工作台', editor);
        expect(control.checked).toBe(true);
        expect(control.disabled).toBe(true);
        expect(document.getElementById(control.getAttribute('aria-describedby')).textContent).toContain('不能关闭自己的工作台登录');
    });

    it('registers manually entered rows and maps validation errors to row numbers across blank rows', async () => {
        const submit = vi.fn((body) => body.users[1].username === 'taken'
            ? Response.json({ message: '验证失败', errors: { 'users.1.username': ['此登录账号已被使用。'] } }, { status: 422 })
            : ok({ created_count: 2, users: [] }));
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === workbenchListPath) return ok([]);
            if (url === rolesPath) return ok(roles);
            if (url === `${usersPath}/batch` && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        await click('工作台账号与权限');
        await click('批量注册');
        const drawer = container.querySelector('dialog[open]');
        expect(button('逐行录入', drawer).getAttribute('aria-pressed')).toBe('true');
        await change(field('统一初始密码', drawer), 'shared-password');
        expect(drawer.querySelector('.mes-overlay__panel--xl')).toBeTruthy();
        await click('PMC 计划员', drawer);
        await act(async () => field('L07 · 整机装配', drawer).click());
        await change(field('第 1 行 姓名', drawer), '张三');
        await change(field('第 1 行 登录账号', drawer), 'zhang3');
        await change(field('第 3 行 姓名', drawer), '李四');
        await change(field('第 3 行 登录账号', drawer), 'taken');
        await change(field('第 3 行 独立密码（可选）', drawer), 'own-password');
        await click('注册用户', drawer);

        expect(submit).toHaveBeenCalledExactlyOnceWith({
            default_password: 'shared-password', account_type: 'user', force_password_change: true,
            line_ids: [line.id], role_ids: [4], workbench_permissions: ['create work orders', 'edit work orders', 'view work orders'],
            users: [
                { name: '张三', username: 'zhang3', email: null, password: null },
                { name: '李四', username: 'taken', email: null, password: 'own-password' },
            ],
        });
        expect(drawer.textContent).toContain('第 3 行 登录账号：此登录账号已被使用。');
        expect(field('第 1 行 登录账号', drawer).value).toBe('zhang3');

        await change(field('第 3 行 登录账号', drawer), 'li4');
        await click('注册用户', drawer);

        expect(submit).toHaveBeenCalledTimes(2);
        expect(submit.mock.calls[1][0].users[1].username).toBe('li4');
        expect(container.textContent).toContain('已成功批量注册 2 个用户。');
        expect(requests.mock.calls.filter(([url]) => url.startsWith(`${usersPath}?`))).toHaveLength(2);
    });

    it('imports a CSV file into editable rows before registering the parsed users', async () => {
        const submit = vi.fn(() => ok({ created_count: 2, users: [] }));
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === workbenchListPath) return ok([]);
            if (url === rolesPath) return ok([]);
            if (url === `${usersPath}/batch` && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        await click('工作台账号与权限');
        await click('批量注册');
        const drawer = container.querySelector('dialog[open]');
        await click('文本粘贴 / CSV 导入', drawer);
        expect(button('注册用户', drawer).disabled).toBe(true);

        const csv = '\uFEFF姓名,登录账号,邮箱,密码\r\n"陈,小明",chen,chen@example.com,\r\n林晓,lin,,\r\n';
        const file = new File([csv], 'users.csv', { type: 'text/csv' });
        Object.defineProperty(file, 'text', { value: async () => csv });
        const upload = field('上传 CSV 文件', drawer);
        Object.defineProperty(upload, 'files', { value: [file] });
        await act(async () => upload.dispatchEvent(new Event('change', { bubbles: true })));
        expect(submit).not.toHaveBeenCalled();
        expect(button('逐行录入', drawer).getAttribute('aria-pressed')).toBe('true');
        expect(field('第 1 行 姓名', drawer).value).toBe('陈,小明');
        expect(field('第 2 行 邮箱（可选）', drawer).value).toBe('');

        await change(field('第 2 行 登录账号', drawer), 'linxiao');
        await change(field('统一初始密码', drawer), 'shared-password');
        await click('注册用户', drawer);
        expect(submit).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
            users: [
                { name: '陈,小明', username: 'chen', email: 'chen@example.com', password: null },
                { name: '林晓', username: 'linxiao', email: null, password: null },
            ],
        }));
    });

    it.each([false, true])('omits personal capability fields when creating workstation accounts (batch=%s)', async (batch) => {
        const submit = vi.fn(() => ok(batch ? { created_count: 1, users: [] } : { id: 15 }));
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === workbenchListPath) return ok([]);
            if (url === rolesPath) return ok(roles);
            if (url === (batch ? `${usersPath}/batch` : usersPath) && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });

        await click('工作台账号与权限');
        await click(batch ? '批量注册' : '新增用户');
        const drawer = settingsDialog(batch ? '批量注册用户' : '新增用户');
        await click('仓库 / 收货员', drawer);
        await change(field('账号类型', drawer), 'workstation');
        await change(field('固定工位', drawer), String(station.id));
        await change(field(batch ? '第 1 行 姓名' : '姓名', drawer), '终检工位');
        await change(field(batch ? '第 1 行 登录账号' : '登录账号', drawer), 'station06');
        await change(field(batch ? '统一初始密码' : '初始密码', drawer), 'initial-password');
        await click(batch ? '注册用户' : '保存用户', drawer);

        expect(submit).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ account_type: 'workstation', workstation_id: station.id }));
        const [body] = submit.mock.calls[0];
        expect(body).not.toHaveProperty('workbench_permissions');
        expect(body).not.toHaveProperty('execution_grants');
        expect(body).not.toHaveProperty('craft_ids');
        if (batch) {
            expect(body.users[0]).not.toHaveProperty('capability_pack_ids');
            expect(body.users[0]).not.toHaveProperty('craft_ids');
        }
    });

    it('sets, changes and disables a tester’s PIN using their current password', async () => {
        const pinWrites = vi.fn();
        const requests = await mount(<SettingsPage />, (url, options) => {
            if (url === `${apiRoot}/settings/two-factor`) {
                return ok({ enabled: false, confirmed_at: null, recovery_codes_remaining: 0, pending_setup: false });
            }
            if (url !== `${apiRoot}/settings/account-pin`) throw new Error(`Unexpected request ${url}`);
            if (options.method !== 'PUT') return ok({ has_pin: false, pin_login_enabled: true });
            const request = JSON.parse(options.body);
            pinWrites(request);
            return ok({ has_pin: request.pin !== null, pin_login_enabled: true });
        }, { path: '/settings', roles: ['Tester'], permissions: ['execution.device'] });

        expect(requests.mock.calls.map(([url]) => url)).toEqual(expect.arrayContaining([
            `${apiRoot}/settings/account-pin`, `${apiRoot}/settings/two-factor`,
        ]));
        expect(button('开启双因素认证')).toBeTruthy();
        const password = field('确认当前密码');
        const pin = field('新 PIN 码（4–8 位数字）');
        expect(pin.pattern).toBe('[0-9]{4,8}');
        await change(password, 'current-password');
        await change(pin, '0123');
        await click('设置 PIN 码');
        expect(container.textContent).toContain('个人 PIN 登录码已保存。');
        expect(pin.value).toBe('');
        await change(password, 'current-password');
        await change(pin, '87654321');
        await click('更改 PIN 码');
        await change(password, 'current-password');
        await click('停用个人 PIN');
        expect(container.textContent).toContain('个人 PIN 登录码已停用。');
        expect(pinWrites.mock.calls).toEqual([
            [{ current_password: 'current-password', pin: '0123' }],
            [{ current_password: 'current-password', pin: '87654321' }],
            [{ current_password: 'current-password', pin: null }],
        ]);
    });

    it.each(['approve', 'reject'])('紧急通知展示致命冻结并可审批欠料申请 %s', async (action) => {
        const writes = [];
        await mount(<HomeOverviewPage />, (url, options = {}) => {
            if (url === `${apiRoot}/home`) return ok({
                severe_quality_holds_count: 1, critical_quality_holds_count: 1, major_quality_holds_count: 0,
                severe_quality_holds: [{ id: 2, order_no: 'WO-2', severity: 'critical', defect_name: '绝缘不良' }],
                pending_shortage_requests_count: 1, pending_shortage_requests: [{ id: 7, order_no: 'WO-7',
                    material_code: 'PUMP', requested_by_name: '小张', reason: '来料途中', step_no: 1, qty_short: 1 }],
            });
            writes.push({ url, method: options.method, body: JSON.parse(options.body), headers: new Headers(options.headers) });
            return ok({});
        }, { path: '/' });
        expect(container.textContent).toContain('绝缘不良');
        expect(container.querySelector('a[href="/quality?tab=holds&severity=severe"]')).toBeTruthy();
        await click('展开申请明细（1）');
        expect(container.textContent).toContain('来料途中');
        if (action === 'reject') {
            await click('驳回');
            await change(field('驳回原因'), '请先调拨');
            await click('确认驳回');
        } else {
            const approve = button('批准放行');
            await act(async () => {
                approve.click();
                approve.click();
            });
        }
        expect(writes).toHaveLength(1);
        expect(writes[0]).toMatchObject({ url: `${apiRoot}/orders/units/shortages/7/${action}`, method: 'POST',
            body: action === 'reject' ? { reason: '请先调拨' } : {} });
        expect(writes[0].headers.has('Idempotency-Key')).toBe(true);
    });

    it('仅有系统设置权限时展示严重冻结计数，隐藏质量链接和欠料审批操作', async () => {
        await mount(<HomeOverviewPage />, () => ok({
            severe_quality_holds_count: 3, critical_quality_holds_count: 1, major_quality_holds_count: 2,
            pending_shortage_requests_count: 1,
            pending_shortage_requests: [{ id: 7, order_no: 'WO-7', reason: '来料途中', step_no: 1, qty_short: 1 }],
        }), { path: '/', roles: [], permissions: ['manage system settings'] });
        expect(container.textContent).toContain('致命 1 · 严重 2');
        expect(container.querySelector('a[href="/quality?tab=holds&severity=severe"]')).toBeNull();
        await click('展开申请明细（1）');
        expect(container.textContent).toContain('来料途中');
        expect(container.textContent).not.toContain('批准放行');
        expect(container.textContent).not.toContain('驳回');
        expect(container.querySelector('form input[name="reason"]')).toBeNull();
    });

    it('欠料审批失败优先提示字段错误，允许重试并对非中文错误显示兜底提示', async () => {
        const failures = [
            { message: '审批数据无效', errors: { shortage: ['欠料数量已变化。'] } },
            { message: '该欠料申请已处理。' },
            { message: 'Unexpected response' },
        ];
        await mount(<HomeOverviewPage />, (url) => {
            if (url === `${apiRoot}/home`) return ok({
                pending_shortage_requests_count: 1, pending_shortage_requests: [{ id: 7, material_code: 'PUMP' }],
            });
            return Response.json(failures.shift(), { status: 422 });
        }, { path: '/', roles: [], permissions: ['manage system settings', 'execution.quality'] });
        await click('展开申请明细（1）');
        for (const message of ['欠料数量已变化。', '该欠料申请已处理。', '审批未完成，请刷新总览后核对。']) {
            await click('批准放行');
            expect(container.textContent).toContain(message);
        }
    });

    it('loads the home overview and links directly to a permitted workflow stage', async () => {
        await mount(<HomeOverviewPage />, (url) => {
            expect(url).toBe(`${apiRoot}/home`);
            return ok({ active_work_orders_count: 2, good_output_today: 420, pending_material_vouchers_count: 3,
                urgent_bad_part_cases_count: 1, open_quality_holds_count: 2, pending_iqc_inspections_count: 4,
                recent_active_work_orders: [{ id: 88, order_no: 'WO-88', status: 'IN_PROGRESS', planned_qty: 50, produced_qty: 31 }],
            });
        }, { path: '/', permissions: ['execution.supervise', 'view work orders'], user: { tenant_name: '一号工厂' } });
        expect(container.textContent).toContain('一号工厂');
        expect(container.querySelector('[aria-label="420"]')).toBeTruthy();
        expect(container.querySelector('nav a[href="/orders"]').textContent).toBe('生产工单');
        expect(container.querySelector('a[href="/orders/88"]').textContent).toBe('WO-88');
    });

    it('manages employee certifications on SettingsPage without issuing /settings/users calls', async () => {
        let rows = [{ id: 1, user_id: 9, cert_code: 'electrician', cert_name: '电工证', cert_no: 'E-001', valid_until: '2028-12-31' }];
        const requests = await mount(<SettingsPage />, (url, options = {}) => {
            if (url.endsWith('/wallboard')) return ok(board);
            if (url.endsWith('/reports/shift-time?line_id=7&business_date=' + date)) return ok({ line, recorded_man_hours: 0, crew_adjusted_man_hours: 0, shifts: [], pending_corrections: [] });
            if (url.startsWith(workersPath)) return ok(roster([worker], false));
            if (url.endsWith('/settings/people')) return ok([{ id: 12, name: worker.name, username: worker.username }]);
            if (url.endsWith('/settings/certifications') && (!options.method || options.method === 'GET')) return ok(rows);
            if (url.endsWith('/settings/certifications') && options.method === 'POST') {
                const payload = JSON.parse(options.body);
                rows = [...rows, { id: 2, ...payload }];
                return ok(rows[1]);
            }
            if (url.endsWith('/settings/certifications/1') && options.method === 'DELETE') {
                rows = rows.filter((row) => row.id !== 1);
                return ok({ id: 1 });
            }
            throw new Error(`Unexpected request ${url}`);
        }, { path: '/settings', roles: ['Supervisor'], permissions: ['execution.supervise'] });

        await click('车间工人与工牌');
        await click('特种资质证书');
        expect(container.textContent).toContain('electrician');
        await change(field('员工'), '12');
        await click('填入：电工证（electrician）');
        expect(field('资质代码').value).toBe('electrician');
        expect(field('资质名称').value).toBe('电工证');
        await change(field('资质代码'), 'welder');
        await change(field('资质名称'), '焊工证');
        await change(field('有效期至'), '2029-01-01');
        await click('保存资质证书');
        expect(container.textContent).toContain('welder');
        expect(container.textContent).toContain('资质证书已保存。');
        await click('删除');
        await click('确认');
        expect(container.textContent).not.toContain('E-001');
        expect(requests.mock.calls.some(([url]) => url.includes('/settings/users'))).toBe(false);
    });
});
