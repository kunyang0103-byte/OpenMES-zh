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
    for (let index = 0; index < 40; index++) {
        const element = container.querySelector(selector);
        if (element) return element;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`Element ${selector} was not rendered.`);
}

describe('MES navigation', () => {
    it('toggles a sidebar group without changing the URL or remounting the page', async () => {
        const path = '/mes/engineering/products?q=bolt';
        await mount(path, ['execution.engineer']);
        const group = await find('button[title="工艺与主数据"]');
        const groups = container.querySelectorAll('.mes-nav-group__toggle');
        expect([...groups].map((button) => button.textContent)).toEqual(['工艺与主数据']);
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
        expect(breadcrumb.textContent).not.toContain('生产工单');
        expect(breadcrumb.querySelector('a')).toBeNull();
    });

    it.each(['/mes/terminal', '/mes/wallboard', '/mes/engineering/routes/12', '/mes/settings'])('keeps After Sales out of %s with overlapping grants', async (path) => {
        await mount(path, ['*', 'trace.after-sales'], { role: ['Admin', 'After Sales'] });
        expect((await find('.mes-alert')).textContent).toContain('无权访问');
        expect(window.location.pathname).toBe(path);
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

    it('opens the badge terminal for a paired browser outside the workspace', async () => {
        await mount('/mes/terminal', [], { fetcher: async (path) => {
            if (path === '/api/mes/v1/me') return Response.json({ ok: false }, { status: 401 });
            expect(path).toBe('/station-terminal/session');
            return Response.json({ station: { id: 1, name: '工位一' }, revision: 0, worker: null });
        } });
        expect((await find('main h1')).textContent).toContain('工位一');
        expect(container.querySelector('.mes-shell')).toBeNull();
        expect(window.location.pathname).toBe('/mes/terminal');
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
