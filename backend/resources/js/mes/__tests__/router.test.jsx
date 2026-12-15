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

describe('MES navigation', () => {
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

    it('uses the AxisOne Skip lockup and collapsed sidebar mark', async () => {
        await mount('/mes/engineering/products', ['execution.engineer']);
        const logo = await find('.mes-sidebar .mes-brand__full img[alt="AxisOne Skip"]');
        expect(logo.getAttribute('src')).toBe('/logo_open_mes_dark.png');
        expect(container.querySelector('.mes-shell--collapsed')).toBeNull();

        const collapse = await find('button[aria-label="收起侧栏"]');
        await act(async () => collapse.click());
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
        expect(fetch).toHaveBeenCalledTimes(1);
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

    it.each(['/mes/terminal', '/mes/wallboard', '/mes/engineering/routes/12', '/mes/engineering/materials', '/mes/settings', '/mes/andon', '/mes/maintenance', '/mes/connectivity'])('keeps After Sales out of %s with overlapping grants', async (path) => {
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
        ['/mes/andon', 'Operator', 'execution.operate', '安灯与停线'],
        ['/mes/maintenance', 'Engineer', 'execution.engineer', '工装与校准维保'],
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

    it('exposes the approval queue without loading order details for an approval-only account', async () => {
        await mount('/mes/orders', ['approve work order changes'], { role: 'Operator' });
        expect((await find('main .mes-page-heading button')).textContent).toBe('变更审批队列');
        expect(container.querySelector('main form[role="search"]')).toBeNull();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('redirects After Sales from the entry to the real trace page and only shows trace in navigation', async () => {
        await mount('/mes', ['*', 'trace.after-sales'], { role: ['Admin', 'After Sales'] });
        expect((await find('main h1')).textContent).toContain('售后整机出厂追溯');
        expect(window.location.pathname).toBe('/mes/trace');
        expect([...container.querySelectorAll('nav[aria-label="主导航"] a')].map((link) => link.pathname)).toEqual(['/mes/trace']);
    });

    it('uses the server home for a function assigned to the base Operator role', async () => {
        await mount('/mes', [], { fetcher: async (path) => Response.json({ data: path === '/api/mes/v1/me' ? {
            user: { id: 1 }, roles: ['Operator'], permissions: ['execution.ship'], default_home: '/mes/shipping',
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

    it('opens the badge terminal for a paired browser outside the workspace', async () => {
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
    it.each([
        ['password', 'login', '账号或密码错误。', 'wrong-password'],
        ['pin', 'pin', 'PIN 码错误或未启用 PIN 登录。', '012345'],
    ])('displays the Chinese %s error inline and stays at sign-in', async (field, endpoint, message, credential) => {
        const rejected = vi.fn();
        await mount('/mes/login', [], { fetcher: async (path, options) => {
            if (path === '/api/mes/v1/me') return Response.json({ ok: false }, { status: 401 });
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
        expect((await find('input[type="file"]')).getAttribute('capture')).toBe('environment');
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
