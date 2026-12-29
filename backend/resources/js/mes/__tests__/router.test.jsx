// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import MesRouter from '../router.jsx';

let root;
let container;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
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

async function mount(path, permissions, { authenticated = true, role = 'engineer', fetcher } = {}) {
    window.history.replaceState(null, '', path);
    vi.stubGlobal('fetch', vi.fn(fetcher ?? (async () => (
        authenticated ? Response.json({
            ok: true,
            data: { user: { id: 1, name: '测试用户' }, roles: [role].flat(), permissions, tenant_id: 12 },
        }) : Response.json({ ok: false }, { status: 401 })
    ))));
    await act(async () => root.render(<MotionConfig reducedMotion="never"><MesRouter /></MotionConfig>));
}

async function find(selector) {
    for (let index = 0; index < 200; index++) {
        const element = container.querySelector(selector);
        if (element) return element;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`Element ${selector} was not rendered.`);
}

async function keyHandled(target, key, options = {}) {
    const event = new KeyboardEvent('keydown', { bubbles: true, cancelable: true, key, ...options });
    await act(async () => { target.dispatchEvent(event); });
    return event.defaultPrevented;
}

describe('MES navigation', () => {
    it('登录后接口返回 401 时保留路径、参数和片段并回到登录页', async () => {
        await mount('/mes/orders?page=2#queue', [], { fetcher: async (path) => {
            if (path.endsWith('/me')) return Response.json({ data: {
                user: { id: 2 }, roles: ['operator'], permissions: ['view work orders'],
            } });
            if (path.includes('/orders?')) return Response.json({}, { status: 401 });
            return Response.json({ data: { lines: [] } });
        } });
        await find('.mes-login');
        expect(location.pathname).toBe('/mes/login');
        expect(window.history.state.usr.from).toBe('/orders?page=2#queue');
        expect(container.textContent).toContain('登录已过期');
        expect(fetch.mock.calls.filter(([path]) => path.endsWith('/me'))).toHaveLength(1);
    });

    it('已绑定工位允许非操作员退出个人账号，退出前不读取作业数据', async () => {
        let personal = true;
        const station = { id: 4, name: '总装', code: 'S4' };
        await mount('/mes/terminal', [], { fetcher: async (path) => {
            if (path.endsWith('/me')) return Response.json({ data: {
                user: { id: 2 }, roles: ['engineer'], permissions: ['execution.engineer'], tenant_id: 8,
            } });
            if (path.endsWith('/auth/logout')) {
                personal = false;
                return Response.json({ data: null, meta: { csrf_token: crypto.randomUUID() } });
            }
            return Response.json({ station, revision: 3, personal_login: personal, worker: null });
        } });
        const exit = await find('.st-gate button');
        expect(exit.textContent).toBe('退出个人登录');
        expect(container.querySelector('.st-station')).toBeNull();
        await act(async () => exit.click());
        await find('.st-station');
        expect(personal).toBe(false);
        expect(location.pathname).toBe('/mes/terminal');
        expect(fetch.mock.calls.some(([path]) => path.includes('/station-terminal/work'))).toBe(false);
    });

    it('keeps IME, editing and modal keystrokes out of desktop shortcuts', async () => {
        await mount('/mes/engineering/materials', [], { fetcher: async (path) => Response.json({ data: path === '/api/mes/v1/me'
            ? { user: { id: 1 }, permissions: ['execution.engineer', 'execution.supervise'] }
            : [] }) });
        const search = await find('main input[type="search"]');
        const main = container.querySelector('main');
        const alt2 = { altKey: true, code: 'Digit2' };
        expect(await keyHandled(search, '2', alt2)).toBe(false);
        expect(await keyHandled(main, '2', { ...alt2, isComposing: true })).toBe(false);
        expect(await keyHandled(main, '/', { repeat: true })).toBe(false);
        expect(await keyHandled(main, 'N', { shiftKey: true })).toBe(false);
        expect(await keyHandled(main, 'k', { ctrlKey: true, keyCode: 229 })).toBe(false);
        expect(await keyHandled(main, '/')).toBe(true);
        const palette = await find('.ws-palette [role="combobox"]');
        expect(container.querySelector('.mes-sidebar').textContent).toContain('生产总览');
        expect(container.querySelector('.ws-palette-list').textContent).toContain('生产总览');
        expect(await keyHandled(palette, 'Enter', { isComposing: true })).toBe(false);
        expect(await keyHandled(palette, 'Escape', { keyCode: 229 })).toBe(false);
        expect(await keyHandled(main, '2', alt2)).toBe(false);
        expect(await keyHandled(main, '?')).toBe(false);
        expect(await keyHandled(main, 'Escape', { isComposing: true })).toBe(false);
        expect(await keyHandled(main, 'Escape')).toBe(true);
        expect(await keyHandled(main, '/', { shiftKey: true })).toBe(true);
        const shortcuts = await find('dialog[open] .ws-shortcuts');
        expect(await keyHandled(shortcuts, 'k', { metaKey: true })).toBe(false);
        expect(await keyHandled(shortcuts, '2', alt2)).toBe(false);
        expect(container.querySelector('main [role="tab"][aria-selected="true"]').textContent).toBe('物料目录');
    });

    it.each(['execution.engineer', 'execution.quality', 'tab:materials'])('在工艺与主数据下直接打开物料主数据（%s）', async (grant) => {
        await mount('/mes/engineering/materials', [], { fetcher: async (path) => Response.json({ data: path === '/api/mes/v1/me'
            ? { user: { id: 1, account_type: 'user' }, permissions: [grant] }
            : [] }) });
        expect((await find('main h1')).textContent).toBe('物料主数据');
        const link = await find('.mes-sidebar a[href="/mes/engineering/materials"][aria-current="page"]');
        expect(link.textContent).toBe('物料主数据');
        expect(link.closest('.mes-nav-group').querySelector('button').title).toBe('工艺与主数据');
        expect((await find('main [role="tab"][aria-selected="true"]')).textContent).toBe('物料目录');
        expect(fetch.mock.calls.some(([path]) => path.startsWith('/api/mes/v1/engineering/materials?'))).toBe(true);
    });

    it.each([['user', 'tab:production'], ['workstation', '*']])('无物料读取权限的 %s 不显示入口也不发起目录请求', async (account_type, grant) => {
        await mount('/mes/engineering/materials', [], { fetcher: async () => Response.json({
            data: { user: { id: 1, account_type }, permissions: [grant] },
        }) });
        expect((await find('main .mes-alert')).textContent).toContain('无权访问');
        expect(container.querySelector('nav a[href="/mes/engineering/materials"]')).toBeNull();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('仅有组织架构权限时直接进入能力字典，隐藏产线并只请求字典', async () => {
        await mount('/mes', [], { fetcher: async (path) => Response.json({ data: path.endsWith('/me') ? {
            user: { id: 1 }, roles: ['Custom'], permissions: ['tab:structure'], default_home: '/mes/engineering/lines',
        } : [{ id: 7, name: '装配工位', code: 'ASSY', scope: 'tenant', is_active: true }] }) });
        const row = await find('main table[aria-label="工位能力字典"] tbody tr[tabindex]');
        expect(row.textContent).toContain('装配工位');
        expect(location.pathname).toBe('/mes/engineering/lines');
        expect([...container.querySelectorAll('main [role="tab"]')].map((tab) => tab.textContent)).toEqual(['工位能力字典']);
        expect(container.querySelector('main [role="tab"][aria-selected="true"]')).toBeTruthy();
        expect(container.querySelector('main [aria-label="产线目录"]')).toBeNull();
        expect(container.querySelector('main button[title="新建能力（N）"]').disabled).toBe(false);
        expect(fetch.mock.calls.map(([path]) => path.split('?')[0])).toEqual(['/api/mes/v1/me', '/api/mes/v1/engineering/capabilities']);
        await keyHandled(container.querySelector('main'), 'k', { ctrlKey: true });
        const palette = await find('.ws-palette-list');
        expect(palette.textContent).toContain('新建能力');
        expect(palette.textContent).not.toContain('新建产线');
    });

    it.each(['execution.operate', 'execution.material_sign', 'execution.supervise', 'view work orders',
        'create work orders', 'edit work orders', 'manage system settings'])('opens the lineside warehouse for %s', async (grant) => {
        await mount('/mes/lineside', [], { fetcher: async (path) => Response.json({ data: path === '/api/mes/v1/me'
            ? { user: { id: 1, account_type: 'user' }, permissions: [grant] }
            : { warehouses: [] } }) });
        expect((await find('main h1')).textContent).toBe('线边仓');
        const link = await find('.mes-sidebar a[href="/mes/lineside"][aria-current="page"]');
        expect(link.closest('.mes-nav-group').querySelector('button').title).toBe('现场执行');
        expect(fetch.mock.calls.map(([path]) => path)).toContain('/api/mes/v1/lineside/warehouses');
    });

    it.each([['workstation', '*'], ['user', 'execution.engineer']])('blocks lineside requests for %s with %s', async (account_type, grant) => {
        await mount('/mes/lineside', [], { fetcher: async () => Response.json({
            data: { user: { id: 1, account_type }, permissions: [grant] },
        }) });
        expect((await find('main .mes-alert')).textContent).toContain('无权访问');
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(container.querySelector('nav a[href="/mes/lineside"]')).toBeNull();
    });

    it('uses the dark AxisOne Skip lockup on the ink sidebar and the collapsed sidebar mark', async () => {
        await mount('/mes/engineering/products', ['execution.engineer']);
        const logo = await find('.mes-sidebar .mes-brand__full img[alt="AxisOne Skip"]');
        expect(logo.getAttribute('src')).toBe('/logo_open_mes_dark.png');
        expect(container.querySelector('.mes-shell--collapsed')).toBeNull();

        const collapse = await find('button[aria-label="收起侧栏"]');
        expect(collapse.title).toBe('收起侧栏');
        await act(async () => collapse.click());
        expect(collapse.title).toBe('展开侧栏');
        expect(collapse.textContent).toBe('展开侧栏');
        const mark = await find('.mes-shell--collapsed .mes-sidebar .mes-brand__mark img[alt="AxisOne Skip"]');
        expect(mark.getAttribute('src')).toBe('/logo_open_mes_mark.png');
    });

    it('toggles a sidebar group without changing the URL or remounting the page', async () => {
        const path = '/mes/engineering/products?q=bolt';
        await mount(path, ['execution.engineer']);
        const group = await find('button[title="工艺与主数据"]');
        const groups = container.querySelectorAll('.mes-nav-group__toggle');
        expect([...groups].map((button) => button.textContent)).toEqual(['工艺与主数据', '计划与物料']);
        const page = await find('main h1');
        const activeLinks = container.querySelectorAll('nav[aria-label="主导航"] a[aria-current="page"]');
        expect(activeLinks).toHaveLength(1);
        const controlled = document.getElementById(group.getAttribute('aria-controls'));

        expect(group.getAttribute('aria-expanded')).toBe('true');
        await act(async () => { group.click(); });
        expect(group.getAttribute('aria-expanded')).toBe('false');
        expect(controlled.hidden).toBe(true);
        expect(window.location.pathname + window.location.search).toBe(path);
        expect(container.querySelector('main h1')).toBe(page);

        await act(async () => { group.click(); });
        expect(group.getAttribute('aria-expanded')).toBe('true');
        expect(controlled.hidden).toBe(false);
        expect(window.location.pathname + window.location.search).toBe(path);
        expect(container.querySelector('main h1')).toBe(page);
    });

    it('shows an inline permission denial for a direct route and keeps the requested URL', async () => {
        const path = '/mes/shipping';
        await mount(path, ['execution.engineer']);
        const denial = await find('main .mes-alert');
        expect(denial.textContent).toContain('无权访问');
        expect(denial.textContent).toContain('发运管理');
        expect(window.location.pathname).toBe(path);
        expect(container.querySelector('nav[aria-label="主导航"] a[href="/mes/shipping"]')).toBeNull();
    });

    it('sends a guest to login once and preserves the requested path', async () => {
        await mount('/mes/orders/123?tab=inspection', [], { authenticated: false });
        expect((await find('h1')).textContent).toBe('登录生产工作台');
        expect(window.location.pathname).toBe('/mes/login');
        expect(window.history.state.usr.from).toBe('/orders/123?tab=inspection');
        expect(fetch.mock.calls.map(([path]) => path)).toEqual(['/api/mes/v1/me', '/api/mes/v1/csrf-token']);
    });

    it.each([
        [401, '/mes/shipping?tab=loading#order'], [409, '/mes/shipping'], [409, '/mes/unknown'],
    ])('clears the previous route when explicit logout completes with %i at %s', async (status, source) => {
        await mount(source, [], { fetcher: async (path) => {
            if (path.endsWith('/me')) return Response.json({ data: { user: { id: 1 }, permissions: [] } });
            if (path.endsWith('/csrf-token')) return Response.json({ data: { pin_enabled: false } });
            return Response.json({ code: 'session_changed' }, { status });
        } });
        const logout = await find('button[aria-label="退出登录"]');
        await act(async () => logout.click());
        await find('input[name="password"]');
        expect(window.location.pathname).toBe('/mes/login');
        expect(window.history.state?.usr?.from).toBeUndefined();
        expect(fetch.mock.calls.filter(([path]) => path.endsWith('/logout'))).toHaveLength(1);
        expect(container.querySelector('[role="alert"]')).toBeNull();
    });

    it.each(['/mes/terminal', '/mes/ipqc', '/mes/wallboard'])('offers a return path outside the shell on %s', async (path) => {
        await mount(path, ['execution.engineer']);
        const link = await find('.mes-standalone-message .mes-alert a');
        expect(link.textContent).toBe('返回工作台');
        expect(link.pathname).toBe('/mes/engineering/products');
        expect(container.querySelector('.mes-shell')).toBeNull();
        expect(document.title).toBe('访问受限');
    });

    it('uses the signed-in heading on an unknown workspace path and updates the browser title', async () => {
        await mount('/mes/unknown', []);
        expect((await find('main .mes-page-heading h1')).textContent).toBe('页面不存在');
        expect(document.title).toContain('页面不存在');
        expect(container.querySelector('main a').textContent).toBe('返回工作台');
    });

    it('waits for /me before resolving an unknown path and enforces a password change', async () => {
        let resolveSession;
        const session = new Promise((resolve) => { resolveSession = resolve; });
        await mount('/mes/unknown', [], { fetcher: () => session });
        expect(container.querySelector('h1')).toBeNull();
        expect(container.querySelector('[role="status"]')).toBeTruthy();
        await act(async () => resolveSession(Response.json({ data: { user: { id: 2 }, force_password_change: true } })));
        expect((await find('h1')).textContent).toBe('更改初始密码');
        expect(window.location.pathname).toBe('/mes/login');
        expect(container.querySelector('a[href="/mes/terminal"]')).toBeNull();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('closes the branded mobile drawer on a desktop resize', async () => {
        vi.stubGlobal('innerWidth', 390);
        await mount('/mes/unknown', ['execution.quality']);
        const menu = await find('[aria-label="打开主导航"]');
        await act(async () => menu.click());
        await find('dialog.mes-mobile-nav[open] .mes-brand');
        expect(container.querySelector('.mes-mobile-nav a[href="/mes/ipqc"]')).toBeTruthy();
        vi.stubGlobal('innerWidth', 1100);
        await act(async () => window.dispatchEvent(new Event('resize')));
        expect(menu.getAttribute('aria-expanded')).toBe('false');
    });

    it.each(['Admin', 'Supervisor'])('shows role-based links and reloads scoped overview data for %s', async (role) => {
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        let resolveOverview;
        const resource = new Promise((resolve) => { resolveOverview = resolve; });
        const data = {
            recent_active_work_orders: [{ id: 18, order_no: 'WO-18', status: 'BLOCKED' }],
            open_quality_holds_count: 1, urgent_bad_part_cases_count: 2, pending_iqc_inspections_count: 3,
            pending_material_vouchers_count: 4,
        };
        const home = vi.fn().mockReturnValueOnce(resource).mockImplementation(async () => Response.json({ data }));
        await mount('/mes', [], { fetcher: async (path) => path.endsWith('/me') ? Response.json({ data: {
            user: { id: 2, name: '主管', tenant_name: '装配厂' }, tenant_id: 1, organization: '旧名称', roles: [role], permissions: ['view work orders'],
        } }) : home(path) });
        await find('.ws-stat-grid .mes-skeleton');
        expect(container.querySelector('.mes-org').textContent).toBe('装配厂');
        expect(container.querySelector('main .mes-empty')).toBeNull();
        expect(document.title).toContain('生产总览');
        await act(async () => resolveOverview(Response.json({ data })));
        expect((await find('main a[href="/mes/orders/18"]')).textContent).toBe('WO-18');
        expect(container.querySelector('main li .mes-badge--danger').textContent).toBe('已冻结');
        expect(container.querySelectorAll('.ws-stat-grid .ws-stat')).toHaveLength(8);
        expect(container.querySelector('nav[aria-label="端到端业务流程"] a[href="/mes/orders"]')).toBeTruthy();
        expect(container.querySelector('main a[href^="/mes/quality?tab="]')).toBeNull();
        expect(container.querySelectorAll('main li div.ws-issue')).toHaveLength(4);
        expect(container.querySelector('main a[href="/mes/warehouse/issues"]')).toBeNull();
        const refresh = container.querySelector('main .ws-tb-right button');
        await act(async () => refresh.click());
        expect(home).toHaveBeenCalledTimes(2);
        expect(home).toHaveBeenCalledWith('/api/mes/v1/home');
    });

    it.each([
        [['execution.quality'], ['holds', 'bad-parts', 'iqc']],
        [['execution.supervise'], ['bad-parts']],
        [['inspections.perform'], ['iqc']],
        [['receiving.receive', 'inspections.disposition'], ['bad-parts', 'iqc']],
    ])('总览的质量指标、待办和命令按实际页签权限过滤 %j', async (permissions, allowed) => {
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        await mount('/mes', [], { fetcher: async (path) => Response.json({ data: path.endsWith('/me') ? {
            user: { id: 2 }, roles: ['Supervisor'], permissions,
        } : { open_quality_holds_count: 1, urgent_bad_part_cases_count: 2, open_reworks_count: 3, pending_iqc_inspections_count: 4 } }) });
        await find('main .ws-issue');
        await keyHandled(container.querySelector('main'), 'k', { ctrlKey: true });
        const palette = await find('.ws-palette-list');
        for (const [tab, labels] of [
            ['holds', ['需要处置的冻结异常', '进行中过程返工单']],
            ['bad-parts', ['待紧急处理的坏件']],
            ['iqc', ['待来料检验']],
        ]) {
            const target = `a[href="/mes/quality?tab=${tab}"]`;
            const count = allowed.includes(tab) ? labels.length : 0;
            expect(container.querySelectorAll(`.ws-stat-grid ${target}`)).toHaveLength(count);
            expect(container.querySelectorAll(`main ul ${target}`)).toHaveLength(count);
            for (const label of labels) {
                expect(container.querySelector('main').textContent).toContain(label);
                expect(palette.textContent.includes(`查看${label}`)).toBe(allowed.includes(tab));
            }
        }
    });

    it.each([['Supervisor', []], ['Custom', ['execution.supervise']]])('无质量处置权限的 %s 可从紧急通知进入严重冻结摘要', async (role, permissions) => {
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        await mount('/mes', [], { fetcher: async (path) => Response.json({ data: path.endsWith('/me') ? {
            user: { id: 2 }, roles: [role], permissions,
        } : { open_quality_holds_count: 2, severe_quality_holds_count: 1, major_quality_holds_count: 1 } }) });
        const severe = await find('main a[href="/mes/quality?tab=holds&severity=severe"]');
        expect(container.querySelector('main a[href="/mes/quality?tab=holds"]')).toBeNull();
        await act(async () => severe.click());
        expect((await find('main [role="tab"][aria-selected="true"]')).textContent).toBe('严重及致命异常');
        expect(container.querySelector('main').textContent).not.toContain('访问受限');
        expect(fetch.mock.calls.map(([path]) => path)).toEqual(['/api/mes/v1/me', '/api/mes/v1/home', '/api/mes/v1/home']);
    });

    it('uses the dark lockup and mark on the login side and the light lockup on mobile', async () => {
        await mount('/mes/login', [], { authenticated: false });
        const dark = await find('.mes-login__side .mes-brand__logo[alt="AxisOne Skip"]');
        const light = await find('.mes-login__mobile-brand .mes-brand__logo[alt="AxisOne Skip"]');
        const mark = await find('.mes-login__side .mes-login__side-emblem[alt=""][aria-hidden="true"]');
        expect(dark.getAttribute('src')).toBe('/logo_open_mes_dark.png');
        expect(light.getAttribute('src')).toBe('/logo_open_mes.png');
        expect(mark.getAttribute('src')).toBe('/logo_open_mes_mark.png');
    });

    it('keeps an unauthorized trace lookup in its explicitly requested view', async () => {
        const path = '/mes/trace?view=internal&serial=SN-123';
        await mount(path, ['trace.after-sales'], { role: 'after-sales' });
        expect((await find('main .mes-alert')).textContent).toContain('内部追溯');
        expect(container.querySelector('main .mes-alert a')).toBeNull();
        expect(window.location.pathname + window.location.search).toBe(path);
        expect(container.querySelector('main h2')).toBeNull();
    });

    it.each(['/mes/orders', '/mes/orders/123'])('shows a generic denied breadcrumb on %s for After Sales', async (path) => {
        await mount(path, ['*', 'trace.after-sales'], { role: ['Admin', 'After Sales'] });
        expect((await find('main .mes-alert')).textContent).toContain('无权访问');
        const breadcrumb = container.querySelector('.mes-breadcrumb');
        expect(breadcrumb.textContent).toBe('访问受限');
        expect(container.querySelector('main h1').textContent).toBe('访问受限');
        expect(document.title).toBe('访问受限');
        expect(breadcrumb.textContent).not.toContain('生产工单');
        expect(breadcrumb.querySelector('a')).toBeNull();
    });

    it.each(['/mes/terminal', '/mes/wallboard', '/mes/engineering/routes/12', '/mes/engineering/materials', '/mes/settings', '/mes/maintenance', '/mes/connectivity'])('keeps After Sales out of %s with overlapping grants', async (path) => {
        await mount(path, ['*', 'trace.after-sales'], { role: ['Admin', 'After Sales'] });
        expect((await find('.mes-alert')).textContent).toContain('无权访问');
        expect(window.location.pathname).toBe(path);
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it.each(['Admin', 'Supervisor'])('opens connectivity for %s without explicit permissions', async (role) => {
        await mount('/mes/connectivity', [], { fetcher: async (url) => {
            if (url === '/api/mes/v1/me') return Response.json({ data: { user: { id: 1 }, roles: [role], permissions: [] } });
            if (url === '/api/mes/v1/connectivity/options') return Response.json({ data: { can_manage: role === 'Admin' } });
            return Response.json({ data: [], meta: { page: 1, last_page: 1 } });
        } });
        expect((await find('main h1')).textContent).toBe('工业设备联网');
        expect((await find('main [role="tab"][aria-selected="true"]')).textContent).toBe(role === 'Admin' ? '设备连接配置' : '设备计数器');
        expect(container.querySelector('nav[aria-label="主导航"] a[href="/mes/connectivity"][aria-current="page"]')).toBeTruthy();
    });

    it.each([
        ['/mes/maintenance', 'Engineer', 'execution.engineer', '工装与维保'],
    ])('opens %s with the corresponding permission', async (path, role, permission, heading) => {
        const permissions = [permission];
        await mount(path, permissions, { fetcher: async (url) => {
            if (url === '/api/mes/v1/me') return Response.json({ data: { user: { id: 1 }, roles: [role], permissions } });
            return Response.json({ data: [], meta: { page: 1, last_page: 1 } });
        } });
        expect((await find('main h1')).textContent).toBe(heading);
        expect(container.querySelector(`nav[aria-label="主导航"] a[href="${path}"][aria-current="page"]`)).toBeTruthy();
    });

    it.each([['Supervisor', []], ['Operator', ['execution.supervise']]])('allows %s to open analytics without quality operation grants', async (role, permissions) => {
        await mount('/mes/quality?tab=analytics', permissions, { fetcher: async (url) => {
            if (url === '/api/mes/v1/me') return Response.json({ data: { user: { id: 1 }, roles: [role], permissions } });
            return Response.json({ data: url.includes('/analytics/overview') ? null : [] });
        } });
        expect((await find('[role="tab"][aria-selected="true"]')).textContent).toBe('质量统计与报废');
        expect(container.querySelector('[aria-label="质量总览"]')).toBeNull();
    });

    it.each(['approve work order changes', 'create work orders', 'edit work orders', 'execution.supervise'])(
        '仅授予 %s 时工单页只开放变更队列，不请求工单和预装', async (permission) => {
            await mount('/mes/orders', [permission], { role: 'Operator' });
            expect((await find('main .ws-tb-right button')).textContent).toBe('变更审批队列');
            expect(container.querySelector('main form[role="search"]')).toBeNull();
            expect(container.querySelector('a[href="/mes/preassembly"]')).toBeNull();
            expect(fetch).toHaveBeenCalledTimes(1);
        },
    );

    it.each(['/mes/orders/18', '/mes/preassembly'])('只有建单权限时拒绝直接进入 %s，不请求业务数据', async (path) => {
        await mount(path, ['create work orders'], { role: 'Custom' });
        expect((await find('main .mes-alert')).textContent).toContain('无权访问');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it.each(['Tester', 'Warehouse Manager', 'Custom'])('%s 持工单查看权限时可加载列表和工单详情链接', async (role) => {
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        await mount(role === 'Tester' ? '/mes' : '/mes/orders', [], { fetcher: async (path) => {
            if (path.endsWith('/me')) return Response.json({ data: {
                user: { id: 2 }, roles: [role], permissions: ['view work orders'], default_home: '/mes/orders',
            } });
            return Response.json({ data: path.endsWith('/planning/options') ? { lines: [] }
                : [{ id: 18, order_no: 'WO-18', status: 'IN_PROGRESS', execution_release_id: 3, planned_qty: 1, produced_qty: 0 }] });
        } });
        expect((await find('main a[href="/mes/orders/18"]')).textContent).toBe('打开电子流转卡');
        expect(fetch.mock.calls.filter(([path]) => path.startsWith('/api/mes/v1/orders?'))).toHaveLength(1);
    });

    it.each(['/mes', '/mes/shipping', '/mes/settings'])('无业务权限时从服务端默认页 %s 安全进入个人设置', async (default_home) => {
        await mount('/mes', [], { fetcher: async (path) => Response.json({ data: path.endsWith('/me')
            ? { user: { id: 3 }, roles: ['Custom'], permissions: [], default_home } : {} }) });
        expect((await find('main [role="tab"][aria-selected="true"]')).textContent).toBe('账号安全');
        expect(location.pathname).toBe('/mes/settings');
        expect(container.querySelector('main').textContent).not.toContain('访问受限');
        expect(fetch.mock.calls.some(([path]) => path.endsWith('/home'))).toBe(false);
    });

    it('无权访问工作台时返回按钮可进入个人设置', async () => {
        await mount('/mes/shipping', [], { role: 'Custom' });
        const link = await find('main .mes-alert a');
        expect(link.pathname).toBe('/mes/settings');
        await act(async () => link.click());
        expect((await find('main [role="tab"][aria-selected="true"]')).textContent).toBe('账号安全');
        expect(location.pathname).toBe('/mes/settings');
    });

    it('redirects After Sales from the entry to the real trace page and only shows trace in navigation', async () => {
        await mount('/mes', ['*', 'trace.after-sales'], { role: ['Admin', 'After Sales'] });
        expect((await find('main h1')).textContent).toContain('售后整机出厂追溯');
        expect(window.location.pathname).toBe('/mes/trace');
        expect([...container.querySelectorAll('nav[aria-label="主导航"] a')].map((link) => link.pathname)).toEqual(['/mes/trace']);
    });

    it.each(['Operator', 'Custom'])('uses the server home for an assigned %s role', async (role) => {
        await mount('/mes', [], { fetcher: async (path) => Response.json({ data: path === '/api/mes/v1/me' ? {
            user: { id: 1 }, roles: [role], permissions: ['execution.ship', 'execution.supervise'], default_home: '/mes/shipping',
        } : [] }) });
        expect((await find('main h1')).textContent).toBe('装车与发运');
        expect(window.location.pathname).toBe('/mes/shipping');
    });

    it.each([['Supervisor', []], ['Operator', ['execution.supervise']]])('opens supervisor settings for %s and defaults to shift-time', async (role, permissions) => {
        await mount('/mes/settings', permissions, { fetcher: async (path) => {
            if (path === '/api/mes/v1/me') return Response.json({ data: { user: { id: 1 }, roles: [role], permissions } });
            expect(path).toBe('/api/mes/v1/wallboard');
            return Response.json({ data: { lines: [] } });
        } });
        expect((await find('[role="tab"][aria-selected="true"]')).textContent).toBe('班报与工时补正');
        expect([...container.querySelectorAll('[role="tab"]')].map((tab) => tab.textContent)).toEqual(['车间工人与工牌', '班次设置', '班报与工时补正', '交接班记录', '账号安全']);
        expect(container.querySelector('nav[aria-label="主导航"] a[href="/mes/settings"]')).toBeTruthy();
    });

    it.each(['qualifications', 'certifications'])('opens the certificate subtab for a supervisor at the legacy %s deep link', async (tab) => {
        const path = `/mes/settings?tab=${tab}`;
        await mount(path, [], { fetcher: async (url) => {
            if (url === '/api/mes/v1/me') return Response.json({ data: { user: { id: 1 }, roles: ['Supervisor'], permissions: [] } });
            expect(['/api/mes/v1/settings/certifications', '/api/mes/v1/settings/people']).toContain(url);
            return Response.json({ data: [] });
        } });
        expect((await find('[role="tablist"][aria-label="设置模块"] [aria-selected="true"]')).textContent).toBe('车间工人与工牌');
        expect((await find('[role="tabpanel"] [role="tab"][aria-selected="true"]')).textContent).toBe('特种资质证书');
        expect(fetch.mock.calls.map(([url]) => url).sort()).toEqual([
            '/api/mes/v1/me', '/api/mes/v1/settings/certifications', '/api/mes/v1/settings/people',
        ]);
        expect(window.location.pathname + window.location.search).toBe(path);
    });

    it('opens the paired badge terminal without intercepting scanner keys as workspace shortcuts', async () => {
        await mount('/mes/terminal', [], { fetcher: async (path) => {
            if (path === '/api/mes/v1/me') return Response.json({ ok: false }, { status: 401 });
            expect(path).toBe('/station-terminal/session');
            return Response.json({ station: { id: 1, name: '工位一' }, revision: 0, worker: null });
        } });
        expect((await find('main h1')).textContent).toContain('工位一');
        const mark = await find('.st-brand img[alt="AxisOne Skip"]');
        expect(mark.getAttribute('src')).toBe('/logo_open_mes_mark.png');
        expect(container.querySelector('.mes-shell')).toBeNull();
        expect(window.location.pathname).toBe('/mes/terminal');
        const main = container.querySelector('main');
        expect(await keyHandled(main, '/')).toBe(false);
        expect(await keyHandled(main, '?')).toBe(false);
        expect(await keyHandled(main, 'k', { ctrlKey: true })).toBe(false);
    });

    it.each([true, false])('uses the fresh document token for the first bound terminal badge scan (valid=%s)', async (valid) => {
        const meta = document.createElement('meta');
        meta.name = 'csrf-token';
        meta.content = 'bound-guest-token';
        document.head.append(meta);
        try {
            const station = { id: 1, name: '绑定工位' };
            const state = { station, revision: 1, worker: null, personal_login: false };
            const scans = vi.fn();
            await mount('/mes/terminal', [], { fetcher: async (path, options) => {
                if (path === '/api/mes/v1/me') return Response.json({ ok: false }, { status: 401 });
                if (path === '/station-terminal/session') return Response.json(state);
                expect(path).toBe('/station-terminal/badge');
                scans(options.headers.get('X-CSRF-TOKEN'), JSON.parse(options.body));
                if (!valid) return Response.json({ message: '工牌无效或无权在此工位作业。' }, { status: 403 });
                return Response.json({ ...state, status: 'entered' });
            } });
            expect((await find('main h1')).textContent).toContain('绑定工位');
            const scan = await find('#st-scan');
            const code = valid ? 'ACTIVE-BADGE' : 'REVOKED-BADGE';
            scan.value = code;
            await act(async () => scan.form.requestSubmit());
            expect(scans).toHaveBeenCalledExactlyOnceWith('bound-guest-token', { code, intent: 'enter', revision: 1 });
            if (!valid) expect(container.textContent).toContain('工牌无效或无权在此工位作业。');
            expect(window.location.pathname).toBe('/mes/terminal');
        } finally {
            meta.remove();
        }
    });
});

describe('MES credential errors', () => {
    it('respects disabled PIN, toggles password visibility and refreshes an already authenticated session', async () => {
        let loggedIn = false;
        const body = vi.fn();
        await mount('/mes/login', [], { fetcher: async (path, options) => {
            if (path.endsWith('/me')) return loggedIn
                ? Response.json({ data: { user: { id: 1 }, roles: ['Admin'], permissions: [] } })
                : Response.json({}, { status: 401 });
            if (path.endsWith('/csrf-token')) return Response.json({ data: { pin_enabled: false } });
            if (path.endsWith('/auth/login')) {
                loggedIn = true;
                body(JSON.parse(options.body));
                return Response.json({ code: 'STATE_CONFLICT' }, { status: 409 });
            }
            return Response.json({ data: {} });
        } });
        const password = await find('input[name="password"]');
        expect(container.querySelector('[role="tablist"]')).toBeNull();
        await act(async () => container.querySelector('[aria-label="显示密码"]').click());
        expect(password.type).toBe('text');
        await act(async () => container.querySelector('[aria-label="隐藏密码"]').click());
        expect(password.type).toBe('password');
        await act(async () => {
            const username = password.form.elements.username;
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(username, 'demo');
            username.dispatchEvent(new Event('input', { bubbles: true }));
            password.value = 'example';
            password.form.elements.remember.click();
        });
        await act(async () => password.form.requestSubmit());
        expect(body).toHaveBeenCalledExactlyOnceWith({ username: 'demo', password: 'example', remember: true });
        expect((await find('main h1')).textContent).toBe('生产总览');
        expect(fetch.mock.calls.filter(([path]) => path.endsWith('/me'))).toHaveLength(2);
    });

    it.each([
        ['password', 'login', '账号或密码错误。', 'wrong-password'],
        ['pin', 'pin', 'PIN 码错误或未启用 PIN 登录。', '012345'],
    ])('displays the Chinese %s error inline and stays at sign-in', async (field, endpoint, message, credential) => {
        const rejected = vi.fn();
        await mount('/mes/login', [], { fetcher: async (path, options) => {
            if (path === '/api/mes/v1/me') return Response.json({ ok: false }, { status: 401 });
            if (path === '/api/mes/v1/csrf-token') return Response.json({ data: { csrf_token: 'fresh' } });
            expect(path).toBe(`/api/mes/v1/auth/${endpoint}`);
            rejected(JSON.parse(options.body));
            return Response.json({ ok: false, code: 'UNAUTHENTICATED', message }, { status: 401 });
        } });
        if (field === 'pin') {
            const tab = [...(await find('[role="tablist"]')).querySelectorAll('button')].find((button) => button.textContent === 'PIN 登录');
            await act(async () => tab.click());
        }
        const input = await find(`input[name="${field}"]`);
        await act(async () => {
            const username = input.form.elements.username;
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(username, 'demo');
            username.dispatchEvent(new Event('input', { bubbles: true }));
            input.value = credential;
        });
        await act(async () => input.form.requestSubmit());
        expect(rejected).toHaveBeenCalledExactlyOnceWith({ username: 'demo', [field]: credential });
        expect((await find('[role="alert"]')).textContent).toContain(message);
        expect(window.location.pathname).toBe('/mes/login');
    });
});

describe('MES forced password change', () => {
    it('submits the contract field names and displays validation errors on their inputs', async () => {
        await mount('/mes/login', [], { fetcher: async (path) => {
            if (path === '/api/mes/v1/me') {
                return Response.json({
                    data: { user: { id: 1 }, tenant_id: null, force_password_change: true },
                });
            }
            return Response.json({
                errors: { new_password: ['密码不符合规则。'], new_password_confirmation: ['请重新确认新密码。'] },
            }, { status: 422 });
        } });
        const form = await find('form:has([name="new_password"])');
        form.elements.current_password.value = 'current-secret';
        form.elements.new_password.value = 'new-secret';
        form.elements.new_password_confirmation.value = 'different-secret';
        await act(async () => { form.requestSubmit(); });
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(form.textContent).toContain('两次输入的新密码不一致。');

        form.elements.new_password_confirmation.value = 'new-secret';
        await act(async () => { form.requestSubmit(); });
        const [path, { body, method }] = fetch.mock.calls[1];
        expect(path).toBe('/api/mes/v1/auth/change-password');
        expect(method).toBe('POST');
        expect(JSON.parse(body)).toEqual({
            current_password: 'current-secret',
            new_password: 'new-secret',
            new_password_confirmation: 'new-secret',
        });
        const description = (field) => document.getElementById(form.elements[field].getAttribute('aria-describedby')).textContent;
        expect(description('new_password')).toBe('密码不符合规则。');
        expect(description('new_password_confirmation')).toBe('请重新确认新密码。');
    });
});

describe('MES mobile upload grant', () => {
    it('clears the fragment before requesting upload metadata', async () => {
        await mount('/mes/mobile-upload#token=fragment-grant', [], { fetcher: async (path, options) => {
            expect(window.location.pathname + window.location.hash).toBe('/mes/mobile-upload');
            expect(path).toBe('/api/mes/v1/mobile-upload/info');
            expect(options.headers['X-Inspection-Token']).toBe('fragment-grant');
            expect(options.credentials).toBe('omit');
            return Response.json({ data: { item_label: '接线照片', remaining_uploads: 5 } });
        } });
        const fileInput = await find('input[type="file"]');
        expect(fileInput.getAttribute('capture')).toBe('environment');
        expect(fileInput.getAttribute('accept')).toBe('image/jpeg,image/png,image/webp,image/heic,image/heif');
        expect(container.querySelector('.mes-shell')).toBeNull();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it.each(['/mes/mobile-upload/path-grant', '/mes/mobile-upload/path-grant#token=fragment-grant', '/mes/mobile-photo#token=old-grant'])(
        'rejects the obsolete grant URL %s',
        async (path) => {
            await mount(path, [], { authenticated: false });
            expect((await find('h1')).textContent).toBe('页面不存在');
            expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/api/mes/v1/me']);
        },
    );
});
