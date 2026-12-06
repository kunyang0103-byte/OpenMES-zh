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

async function mount(path, permissions, { authenticated = true, role = 'engineer' } = {}) {
    window.history.replaceState(null, '', path);
    vi.stubGlobal('fetch', vi.fn(async () => (
        authenticated ? Response.json({
            ok: true,
            data: { user: { id: 1, name: '测试用户' }, roles: [role], permissions, tenant_id: 12 },
        }) : Response.json({ ok: false }, { status: 401 })
    )));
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
});
