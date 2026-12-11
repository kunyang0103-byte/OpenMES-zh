// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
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
const packsPath = `${apiRoot}/settings/capability-packs`;
const activePacksPath = `${packsPath}?active_only=1`;
const operatorRole = { id: 4, name: '操作员' };
const wiring = { id: 52, name: '电气接线', description: null, user_count: 1, pack_count: 1 };
const testing = { id: 53, name: '测试', description: '成品检验', user_count: 0, pack_count: 1 };
const optical = { id: 54, name: 'AOI', description: null, user_count: 0, pack_count: 0 };
const capabilityCrafts = [wiring, testing, optical];
const assemblyPack = {
    id: 62, name: '装配岗位', description: '装配人员模板', is_active: true, role_ids: [operatorRole.id], role_names: [operatorRole.name],
    execution_grants: ['execution.operate'], craft_ids: [wiring.id, testing.id], crafts: [wiring, testing],
};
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
        ],
        purposes: { unit_serial: '成品序列号（SN）', process_serial: '过程序列号（PSN）', lot: '生产批次号（LOT）' },
        reset_periods: { none: '不重置', monthly: '按月重置' },
    };
    const drawer = () => container.querySelector('dialog[open]');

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
        await click('工位终端与工牌');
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

function mountAdminSettings(fetcher) {
    return mount(<SettingsPage />, fetcher, { path: '/settings', roles: ['Admin'], permissions: ['manage system settings'] });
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

describe('生产电视大屏与出勤', () => {
    it('polls both snapshots every 15 seconds and suspends polling while paused or hidden', async () => {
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
        expect(reads()).toBe(4);
        expect(container.querySelector('time').dateTime).not.toBe(first);

        await click('暂停轮询');
        expect(reads()).toBe(4);
        await advance(30_000);
        expect(reads()).toBe(4);
        await click('手动刷新');
        expect(reads()).toBe(5);

        await click('恢复轮询');
        const resumedReads = reads();
        await advance(15_000);
        expect(reads()).toBe(resumedReads + 2);
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        await advance(30_000);
        expect(reads()).toBe(resumedReads + 2);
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
        const requests = await mount(<WallboardPage />, (url) => {
            expect(url).toBe(`${apiRoot}/wallboard`);
            return ok(board);
        });
        const wall = container.querySelector('main');
        expect(wall.dataset.theme).toBe('dark');
        expect(wall.textContent).toContain('当日合格产量');
        expect(wall.querySelector('[aria-label="380"]')).toBeTruthy();
        expect(wall.querySelector('[aria-label="97.5%"]')).toBeTruthy();
        expect(wall.textContent).toContain('实到 10 / 应到 12 人 · 定编 ×3.000');
        expect(wall.textContent).toContain('最长 12 分');
        expect(wall.querySelector('a[href="/"]').textContent).toBe('返回工作台');
        await click('深色 TV 大屏');
        expect(wall.dataset.theme).toBe('light');
        await click('进入全屏');
        expect(enter).toHaveBeenCalledOnce();
        expect(wall.dataset.fullscreen).toBe('true');
        await click('退出全屏');
        expect(exit).toHaveBeenCalledOnce();
        expect(wall.dataset.fullscreen).toBe('false');
        expect(container.querySelector('main')).toBe(wall);
        expect(container.querySelector('output').textContent).toBe('/wallboard');
        expect(requests.mock.calls.filter(([url]) => url === `${apiRoot}/wallboard`)).toHaveLength(1);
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
        expect(field('定编系数').value).toBe('3.000');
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
        expect(container.textContent).not.toContain('连接器');
        await click('预装模组');
        expect(container.textContent).toContain('连接器');
        expect(container.textContent).toContain('已解绑');
        await click('预装模组');
        expect(container.textContent).not.toContain('连接器');
        await click('平铺清单');
        expect(container.textContent).toContain('S-55');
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
});

describe('系统设置与总览', () => {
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

    it('filters employees, updates individual skills, and supports all three batch modes', async () => {
        let member = { user_id: 12, user_name: '终检员工', username: 'worker12', line_ids: [line.id], lines: [line], craft_ids: [], crafts: [] };
        const inactive = { ...assemblyPack, id: 63, name: '停用模板', is_active: false };
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === userCraftsPath || url.startsWith(`${userCraftsPath}?`)) {
                return ok({ items: [member], users: [], lines: [line], crafts: capabilityCrafts, packs: [assemblyPack, inactive] });
            }
            if (url === `${userCraftsPath}/12` && options.method === 'PUT') {
                const { craft_ids } = JSON.parse(options.body);
                member = { ...member, craft_ids, crafts: capabilityCrafts.filter(({ id }) => craft_ids.includes(id)) };
                return ok(member);
            }
            if (url === `${userCraftsPath}/batch` && options.method === 'POST') return ok({ updated_count: 1, items: [] });
            throw new Error(`Unexpected request ${url}`);
        });

        await click('小能力与能力包');
        expect(button('员工小能力').getAttribute('aria-selected')).toBe('true');
        expect(container.textContent).toContain('普通工位按员工所属产线默认放行');
        await change(field('产线'), '7');
        await change(field('小能力'), '52');
        await change(field('搜索姓名/账号'), '  worker12  ');
        await click('搜索');
        expect(requests.mock.calls.map(([url]) => url)).toContain(`${userCraftsPath}?line_id=7&craft_id=52&q=worker12`);
        await click('清除筛选');

        await click('配置小能力');
        const editor = settingsDialog('配置小能力 · 终检员工');
        await act(async () => field(wiring.name, editor).click());
        await click('保存小能力', editor);
        const roster = container.querySelector('table[aria-label="员工小能力"]');
        expect(roster.querySelector('tbody').textContent).toContain(wiring.name);
        const individual = requests.mock.calls.find(([url]) => url === `${userCraftsPath}/12`);
        expect([individual[1].method, JSON.parse(individual[1].body)]).toEqual(['PUT', { craft_ids: [wiring.id] }]);

        for (const mode of ['add', 'replace', 'remove']) {
            await act(async () => field('选择员工 终检员工（worker12）', roster).click());
            expect(container.textContent).toContain('已选 1 人');
            const batch = button('批量更新小能力').closest('form');
            expect(batch.textContent).not.toContain(inactive.name);
            await change(field('操作模式', batch), mode);
            await act(async () => field(assemblyPack.name, batch).click());
            await act(async () => field(optical.name, batch).click());
            await click('批量更新小能力', batch);
        }

        expect(requests.mock.calls.filter(([url]) => url === `${userCraftsPath}/batch`).map(([, options]) => JSON.parse(options.body)))
            .toEqual(['add', 'replace', 'remove'].map((mode) => ({ user_ids: [12], mode, craft_ids: [optical.id], capability_pack_ids: [assemblyPack.id] })));
        expect(container.textContent).toContain('员工小能力已批量更新。');
        expect(container.textContent).toContain('已选 0 人');
    });

    it('creates, edits and deletes dictionary entries and explains why a referenced entry cannot be deleted', async () => {
        let rows = [wiring];
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === userCraftsPath) return ok({ items: [], crafts: rows });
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
                return Response.json({ message: '无法删除。', errors: { craft: ['该小能力仍关联员工和能力包。'] } }, { status: 422 });
            }
            if (url === `${craftsPath}/55` && options.method === 'DELETE') {
                rows = [wiring];
                return ok({ id: 55 });
            }
            throw new Error(`Unexpected request ${url}`);
        });
        await click('小能力与能力包');
        await click('小能力字典');
        const table = container.querySelector('table[aria-label="小能力字典"]');
        const craftRow = (name) => [...table.querySelectorAll('tbody tr')].find((row) => row.cells[0]?.textContent === name);
        await click('新增小能力');
        const create = settingsDialog('新增小能力');
        await change(field('名称', create), '新技能');
        await click('保存小能力', create);
        await click('编辑', craftRow('新技能'));
        const edit = settingsDialog('编辑小能力');
        expect(field('名称', edit).value).toBe('新技能');
        await change(field('名称', edit), '焊接');
        await change(field('说明（可选）', edit), '手工焊接');
        await click('保存小能力', edit);
        expect(craftRow('焊接').textContent).toContain('手工焊接');

        await click('删除', craftRow(wiring.name));
        await click('确认', settingsDialog('删除小能力'));
        expect(settingsDialog('删除小能力').textContent).toContain('该小能力仍关联员工和能力包。');
        await click('取消', settingsDialog('删除小能力'));
        await click('删除', craftRow('焊接'));
        await click('确认', settingsDialog('删除小能力'));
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

    it('manages capability packs as Admin, excluding Admin role and displaying field errors', async () => {
        let items = [];
        const save = vi.fn((body) => {
            if (body.name === '重名') return Response.json({ message: '提交的数据无效。', errors: { name: ['该岗位能力包名称已存在。'] } }, { status: 422 });
            items = [{ ...body, id: 76, role_names: [operatorRole.name], crafts: [wiring] }];
            return ok(items[0]);
        });
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === userCraftsPath) return ok({ items: [] });
            if (url === packsPath && !options.method) return ok({ items, roles: [{ id: 1, name: 'Admin' }, operatorRole], crafts: [wiring] });
            if ((url === packsPath && options.method === 'POST') || (url === `${packsPath}/76` && options.method === 'PATCH')) {
                return save(JSON.parse(options.body));
            }
            if (url === `${packsPath}/76` && options.method === 'DELETE') {
                items = [];
                return ok({ id: 76 });
            }
            throw new Error(`Unexpected request ${url}`);
        });
        await click('小能力与能力包');
        await click('岗位能力包');
        await click('新增岗位能力包');
        const create = settingsDialog('新增岗位能力包');
        expect([...create.querySelectorAll('label')].map((label) => label.textContent.trim())).not.toContain('Admin');
        await change(field('名称', create), '重名');
        await act(async () => field(operatorRole.name, create).click());
        await act(async () => field('逐台生产作业', create).click());
        await act(async () => field(wiring.name, create).click());
        await click('保存岗位能力包', create);
        expect(create.textContent).toContain('该岗位能力包名称已存在。');
        await change(field('名称', create), '装配班组');
        await click('保存岗位能力包', create);

        const table = container.querySelector('table[aria-label="岗位能力包"]');
        expect(table.querySelector('tbody').textContent).toContain('装配班组');
        await click('编辑', table);
        const edit = settingsDialog('编辑岗位能力包');
        expect(field('逐台生产作业', edit).checked).toBe(true);
        await change(field('说明（可选）', edit), '旧班组模板');
        await act(async () => field('启用状态', edit).click());
        await click('保存岗位能力包', edit);
        expect(table.querySelector('tbody').textContent).toContain('停用');
        await click('删除', table);
        await click('确认', settingsDialog('删除岗位能力包'));

        expect(save.mock.calls.slice(1)).toEqual([
            [{ name: '装配班组', description: null, is_active: true, role_ids: [4], execution_grants: ['execution.operate'], craft_ids: [52] }],
            [{ name: '装配班组', description: '旧班组模板', is_active: false, role_ids: [4], execution_grants: ['execution.operate'], craft_ids: [52] }],
        ]);
        expect(requests.mock.calls.filter(([url, options]) => url.startsWith(packsPath) && options.method).map(([url, options]) => [url, options.method]))
            .toEqual([[packsPath, 'POST'], [packsPath, 'POST'], [`${packsPath}/76`, 'PATCH'], [`${packsPath}/76`, 'DELETE']]);
        expect(table.querySelector('tbody').textContent).not.toContain('装配班组');
    });

    it('allows supervisors to read capability packs without Admin controls', async () => {
        await mount(<SettingsPage />, (url) => {
            if (url === userCraftsPath) return ok({ items: [] });
            expect(url).toBe(packsPath);
            return ok({ items: [assemblyPack], roles: [operatorRole], crafts: capabilityCrafts });
        }, { path: '/settings?tab=qualifications' });
        await click('岗位能力包');
        const table = container.querySelector('table[aria-label="岗位能力包"]');
        expect(table.textContent).toContain(assemblyPack.name);
        expect(table.querySelector('tbody button')).toBeNull();
        expect(container.textContent).not.toContain('新增岗位能力包');
    });

    it.each([
        ['姓名\t登录账号\t邮箱\t密码\n陈晓\tchen\t\t', null],
        ['姓名，登录账号，邮箱，密码\n陈晓，chen，，', null],
        ['"陈晓,chen', '引号未闭合'],
        [Array.from({ length: 201 }, (_, index) => `陈晓,chen${index}`).join('\n'), '请录入 1 至 200 行待注册用户。'],
    ])('validates batch import separators and input bounds', async (pasted, error) => {
        await mountAdminSettings((url) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === activePacksPath) return ok({ items: [], roles: [], crafts: [] });
            return ok([]);
        });
        await click('用户与权限');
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

    it('allows clearing an existing user email and reloads the user with a null email', async () => {
        let user = {
            id: 12, name: '终检员工', username: 'worker12', email: 'worker12@example.com', account_type: 'user',
            roles: [], line_ids: [line.id], execution_grants: [], force_password_change: false,
            craft_ids: [], crafts: [],
        };
        const save = vi.fn((options) => {
            user = { ...user, ...JSON.parse(options.body) };
            return ok(user);
        });
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === `${usersPath}?page=1&per_page=25`) return ok([user]);
            if (url === `${apiRoot}/settings/roles?per_page=100`) return ok([]);
            if (url === activePacksPath) return ok({ items: [], crafts: [] });
            if (url === `${usersPath}/12`) return options.method === 'PATCH' ? save(options) : ok(user);
            throw new Error(`Unexpected request ${url}`);
        });

        await click('用户与权限');
        await click('编辑');
        const email = field('邮箱（可选）', container.querySelector('dialog[open]'));
        expect(email.value).toBe('worker12@example.com');
        expect(email.required).toBe(false);
        await change(email, '');
        await click('保存用户');

        expect(save).toHaveBeenCalledOnce();
        expect(JSON.parse(save.mock.calls[0][0].body)).toMatchObject({ username: 'worker12', email: null });
        const row = container.querySelector('table[aria-label="租户用户"] tbody tr');
        expect(row.textContent).toContain('worker12');
        expect(row.cells[3].textContent).toBe('—');
    });

    it('applies a capability pack on user creation and saves explicitly edited permissions and crafts', async () => {
        let user;
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === `${usersPath}?page=1&per_page=25`) return ok(user ? [user] : []);
            if (url === `${apiRoot}/settings/roles?per_page=100`) return ok([operatorRole]);
            if (url === activePacksPath) return ok({ items: [assemblyPack], crafts: capabilityCrafts });
            if (url === `${usersPath}/12` && !options.method) return ok(user);
            if ((url === usersPath && options.method === 'POST') || (url === `${usersPath}/12` && options.method === 'PATCH')) {
                const body = JSON.parse(options.body);
                user = {
                    id: 12, ...body, roles: [operatorRole].filter(({ id }) => body.role_ids.includes(id)),
                    crafts: capabilityCrafts.filter(({ id }) => body.craft_ids.includes(id)),
                };
                return ok(user);
            }
            throw new Error(`Unexpected request ${url}`);
        });

        await click('用户与权限');
        await click('新增用户');
        const create = settingsDialog('新增用户');
        await change(field('姓名', create), '陈晓');
        await change(field('登录账号', create), 'chen');
        await change(field('初始密码', create), 'initial-password');
        await act(async () => field(assemblyPack.name, create).click());
        await click('一键套用岗位能力包', create);
        expect(field(operatorRole.name, create).checked).toBe(true);
        expect(field('逐台生产作业', create).checked).toBe(true);
        expect(field(wiring.name, create).checked).toBe(true);
        expect(field(testing.name, create).checked).toBe(true);
        await act(async () => field(testing.name, create).click());
        await click('保存用户', create);

        const roster = container.querySelector('table[aria-label="租户用户"]');
        expect(roster.querySelector('tbody').textContent).toContain(wiring.name);
        await click('编辑', roster);
        const edit = settingsDialog('编辑用户');
        expect(field(wiring.name, edit).checked).toBe(true);
        expect(field(testing.name, edit).checked).toBe(false);
        await act(async () => field(wiring.name, edit).click());
        await click('保存用户', edit);
        await click('新增用户');
        expect(field(operatorRole.name, settingsDialog('新增用户')).checked).toBe(false);

        const saves = requests.mock.calls.filter(([url, options]) => url.startsWith(usersPath) && options.method);
        expect(saves.map(([url, options]) => [url, options.method])).toEqual([[usersPath, 'POST'], [`${usersPath}/12`, 'PATCH']]);
        const [createBody, editBody] = saves.map(([, options]) => JSON.parse(options.body));
        expect(createBody).toMatchObject({ role_ids: [operatorRole.id], execution_grants: ['execution.operate'], craft_ids: [wiring.id] });
        expect(editBody.craft_ids).toEqual([]);
        expect(createBody).not.toHaveProperty('capability_pack_ids');
        expect(editBody).not.toHaveProperty('capability_pack_ids');
    });

    it('registers manually entered rows and maps validation errors to row numbers across blank rows', async () => {
        const submit = vi.fn((body) => body.users[1].username === 'taken'
            ? Response.json({ message: '验证失败', errors: { 'users.1.username': ['此登录账号已被使用。'] } }, { status: 422 })
            : ok({ created_count: 2, users: [] }));
        const requests = await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === `${usersPath}?page=1&per_page=25`) return ok([]);
            if (url === `${apiRoot}/settings/roles?per_page=100`) return ok([{ id: 4, name: '操作员' }]);
            if (url === activePacksPath) return ok({ items: [], crafts: [] });
            if (url === `${usersPath}/batch` && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        await click('用户与权限');
        await click('批量注册');
        const drawer = container.querySelector('dialog[open]');
        expect(button('逐行录入', drawer).getAttribute('aria-pressed')).toBe('true');
        await change(field('统一初始密码', drawer), 'shared-password');
        await act(async () => field('操作员', drawer).click());
        await act(async () => field('L07 · 整机装配', drawer).click());
        await change(field('第 1 行 姓名', drawer), '张三');
        await change(field('第 1 行 登录账号', drawer), 'zhang3');
        await change(field('第 3 行 姓名', drawer), '李四');
        await change(field('第 3 行 登录账号', drawer), 'taken');
        await change(field('第 3 行 独立密码（可选）', drawer), 'own-password');
        await click('注册用户', drawer);

        expect(submit).toHaveBeenCalledExactlyOnceWith({
            default_password: 'shared-password', account_type: 'user', force_password_change: true,
            line_ids: [line.id], role_ids: [4], execution_grants: [],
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
            if (url === `${usersPath}?page=1&per_page=25`) return ok([]);
            if (url === `${apiRoot}/settings/roles?per_page=100`) return ok([]);
            if (url === activePacksPath) return ok({ items: [], crafts: [] });
            if (url === `${usersPath}/batch` && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });
        await click('用户与权限');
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
        await click('解析到待注册列表', drawer);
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

    it('applies batch pack defaults and resolves mixed CSV separators with row-specific overrides', async () => {
        const submit = vi.fn(() => ok({ created_count: 2, users: [] }));
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === `${usersPath}?page=1&per_page=25`) return ok([]);
            if (url === `${apiRoot}/settings/roles?per_page=100`) return ok([operatorRole]);
            if (url === activePacksPath) return ok({ items: [assemblyPack], crafts: capabilityCrafts });
            if (url === `${usersPath}/batch` && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });

        await click('用户与权限');
        await click('批量注册');
        const drawer = settingsDialog('批量注册用户');
        await act(async () => field(assemblyPack.name, drawer).click());
        await click('一键套用岗位能力包', drawer);
        expect(field(operatorRole.name, drawer).checked).toBe(true);
        expect(field('逐台生产作业', drawer).checked).toBe(true);
        expect(field(testing.name, drawer).checked).toBe(true);
        await act(async () => field(testing.name, drawer).click());

        await click('文本粘贴 / CSV 导入', drawer);
        const paste = field('粘贴 Excel 或 CSV 内容', drawer);
        const header = '姓名,登录账号,邮箱,密码,小能力';
        await change(paste, `${header}\n陈晓,chen,,,电气接线、测试; aoi；电气接线\n林晓,lin,,,未知技能`);
        await click('解析到待注册列表', drawer);
        expect(drawer.querySelector('[role="alert"]').textContent).toContain('第 2 行 小能力：未找到「未知技能」。');
        expect(button('注册用户', drawer).disabled).toBe(true);
        expect(submit).not.toHaveBeenCalled();

        await change(paste, `${header}\n陈晓,chen,,,电气接线、测试; aoi；电气接线\n林晓,lin,,`);
        await click('解析到待注册列表', drawer);
        expect(field('第 1 行 小能力（可选）', drawer).value).toBe('电气接线、测试; aoi；电气接线');
        expect(field('第 2 行 小能力（可选）', drawer).value).toBe('');
        await change(field('统一初始密码', drawer), 'shared-password');
        await click('注册用户', drawer);
        expect(submit).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
            role_ids: [operatorRole.id], execution_grants: ['execution.operate'], craft_ids: [wiring.id],
            users: [
                { name: '陈晓', username: 'chen', email: null, password: null, craft_ids: [wiring.id, testing.id, optical.id] },
                { name: '林晓', username: 'lin', email: null, password: null },
            ],
        }));
        expect(submit.mock.calls[0][0]).not.toHaveProperty('capability_pack_ids');
    });

    it.each([false, true])('omits personal capability fields when creating workstation accounts (batch=%s)', async (batch) => {
        const submit = vi.fn(() => ok(batch ? { created_count: 1, users: [] } : { id: 15 }));
        await mountAdminSettings((url, options) => {
            if (url === terminalPath) return ok(terminalRoster());
            if (url === `${usersPath}?page=1&per_page=25`) return ok([]);
            if (url === `${apiRoot}/settings/roles?per_page=100`) return ok([operatorRole]);
            if (url === activePacksPath) return ok({ items: [assemblyPack], crafts: capabilityCrafts });
            if (url === (batch ? `${usersPath}/batch` : usersPath) && options.method === 'POST') return submit(JSON.parse(options.body));
            throw new Error(`Unexpected request ${url}`);
        });

        await click('用户与权限');
        await click(batch ? '批量注册' : '新增用户');
        const drawer = settingsDialog(batch ? '批量注册用户' : '新增用户');
        await act(async () => field(assemblyPack.name, drawer).click());
        await click('一键套用岗位能力包', drawer);
        await change(field('账号类型', drawer), 'workstation');
        await change(field('固定工位', drawer), String(station.id));
        await change(field(batch ? '第 1 行 姓名' : '姓名', drawer), '终检工位');
        await change(field(batch ? '第 1 行 登录账号' : '登录账号', drawer), 'station06');
        await change(field(batch ? '统一初始密码' : '初始密码', drawer), 'initial-password');
        await click(batch ? '注册用户' : '保存用户', drawer);

        expect(submit).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ account_type: 'workstation', workstation_id: station.id }));
        const [body] = submit.mock.calls[0];
        expect(body).not.toHaveProperty('capability_pack_ids');
        expect(body).not.toHaveProperty('craft_ids');
        if (batch) {
            expect(body.users[0]).not.toHaveProperty('capability_pack_ids');
            expect(body.users[0]).not.toHaveProperty('craft_ids');
        }
    });

    it('sets, changes and disables a tester’s PIN using their current password', async () => {
        const pinWrites = vi.fn();
        await mount(<SettingsPage />, (url, options) => {
            expect(url).toBe(`${apiRoot}/settings/account-pin`);
            if (options.method !== 'PUT') return ok({ has_pin: false, pin_login_enabled: true });
            const request = JSON.parse(options.body);
            pinWrites(request);
            return ok({ has_pin: request.pin !== null, pin_login_enabled: true });
        }, { path: '/settings', roles: ['Tester'], permissions: ['execution.device'] });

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

    it('loads the home overview and links directly to a permitted workflow stage', async () => {
        await mount(<HomeOverviewPage />, (url) => {
            expect(url).toBe(`${apiRoot}/home`);
            return ok({ active_work_orders_count: 2, good_output_today: 420, pending_material_vouchers_count: 3,
                urgent_bad_part_cases_count: 1, open_quality_holds_count: 2, pending_iqc_inspections_count: 4,
                recent_active_work_orders: [{ id: 88, order_no: 'WO-88', status: 'IN_PROGRESS', planned_qty: 50, produced_qty: 31 }],
            });
        }, { path: '/', user: { tenant_name: '一号工厂' } });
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

        await click('人员资质证书');
        expect(container.textContent).toContain('electrician');
        await change(field('员工用户 ID'), '12');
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
