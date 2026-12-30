// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import MesRouter from '../router.jsx';
import { api, MES_API, setApiSession, updateCsrfToken } from '../lib/api.js';
import { APP_PREFIX, appPath, localPath, storageKey } from '../lib/appPath.js';

vi.hoisted(() => window.history.replaceState(null, '', '/app-test/mes/mes/orders/123?tab=inspection'));

afterEach(() => {
    document.cookie = 'XSRF-TOKEN=; Path=/app-test/mes/; Max-Age=0';
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    setApiSession();
});

it('读取最新的网关加密令牌，保留登录请求的路径隔离', async () => {
    const value = crypto.randomUUID() + '=';
    document.cookie = 'XSRF-TOKEN=' + encodeURIComponent(value) + '; Path=/app-test/mes/';
    updateCsrfToken(crypto.randomUUID());
    const latest = crypto.randomUUID() + '=';
    document.cookie = 'XSRF-TOKEN=' + encodeURIComponent(latest) + '; Path=/app-test/mes/';
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(Response.json({ ok: true })));
    await api(MES_API + '/auth/login', { method: 'POST', body: {} });
    const headers = fetch.mock.calls[0][1].headers;
    expect(headers.get('X-XSRF-TOKEN')).toBe(latest);
    expect(headers.has('X-CSRF-TOKEN')).toBe(false);
});

it('网关令牌轮换后，另一标签页变更了账号时拒绝发送原写入', async () => {
    setApiSession({ user: { id: 7 }, tenant_id: 1 });
    updateCsrfToken(crypto.randomUUID());
    document.cookie = 'XSRF-TOKEN=' + crypto.randomUUID() + '; Path=/app-test/mes/';
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(Response.json({ data: { user: { id: 8 }, tenant_id: 1 } })));
    await expect(api(MES_API + '/operation', { method: 'POST', body: {} })).rejects.toMatchObject({ status: 409 });
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([MES_API + '/me']);
});

it('keeps real routes, the login screen and both guest requests on the test mount', async () => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('fetch', vi.fn(async (path) => path.endsWith('/me')
        ? Response.json({ ok: false }, { status: 401 })
        : Response.json({ data: { pin_enabled: false } })));
    const node = document.createElement('div');
    document.body.append(node);
    const root = createRoot(node);
    try {
        await act(async () => root.render(<MesRouter />));
        await vi.waitFor(async () => {
            await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
            expect(node.querySelector('h1')?.textContent).toBe('登录生产工作台');
        }, { timeout: 4000 });
        expect(window.location.pathname).toBe('/app-test/mes/mes/login');
        expect(window.history.state.usr.from).toBe('/orders/123?tab=inspection');
        expect(node.querySelector('.mes-login__side-emblem').getAttribute('src')).toBe('/app-test/mes/logo_open_mes_mark.png');
        expect(fetch.mock.calls.map(([path]) => path)).toEqual([
            '/app-test/mes/api/mes/v1/me', '/app-test/mes/api/mes/v1/csrf-token',
        ]);
    } finally {
        await act(async () => root.unmount());
        node.remove();
    }
});

it('retries a guest login after a 419 without dropping or doubling the proxy path', async () => {
    setApiSession(null);
    const refreshed = crypto.randomUUID();
    const fetcher = vi.fn()
        .mockResolvedValueOnce(Response.json({}, { status: 419 }))
        .mockResolvedValueOnce(Response.json({ data: { csrf_token: refreshed } }, { headers: { 'X-CSRF-TOKEN': crypto.randomUUID() } }))
        .mockResolvedValueOnce(Response.json({}, { status: 401 }))
        .mockResolvedValueOnce(Response.json({ ok: true }));
    vi.stubGlobal('fetch', fetcher);
    await api('/api/mes/v1/auth/login', { method: 'POST', body: {} });
    expect(fetcher.mock.calls.map(([path]) => path)).toEqual([
        '/app-test/mes/api/mes/v1/auth/login', '/app-test/mes/api/mes/v1/csrf-token',
        '/app-test/mes/api/mes/v1/me', '/app-test/mes/api/mes/v1/auth/login',
    ]);
    expect(fetcher.mock.calls[3][1].headers.get('X-CSRF-TOKEN')).toBe(refreshed);
});

it('网关覆盖注销响应头时，下一次工牌请求使用 Laravel 元数据中的令牌', async () => {
    const guest = crypto.randomUUID();
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce(Response.json({ data: null, meta: { csrf_token: guest } }, { headers: { 'X-CSRF-TOKEN': crypto.randomUUID() } }))
        .mockResolvedValueOnce(Response.json({ ok: true })));
    await api(MES_API + '/auth/logout', { method: 'POST', body: {} });
    await api('/station-terminal/badge', { method: 'POST', body: {} });
    expect(fetch.mock.calls[1][0]).toBe('/app-test/mes/station-terminal/badge');
    expect(fetch.mock.calls[1][1].headers.get('X-CSRF-TOKEN')).toBe(guest);
});

it('keeps station routes under the mount without turning them into a personal write retry', async () => {
    const actor = { user: { id: 1 }, tenant_id: 4 };
    setApiSession(actor);
    const fetcher = vi.fn()
        .mockResolvedValueOnce(Response.json({}, { status: 419 }))
        .mockResolvedValueOnce(Response.json({ data: { csrf_token: crypto.randomUUID() } }));
    vi.stubGlobal('fetch', fetcher);
    await expect(api('/station-terminal/badge', { method: 'POST', body: {} })).rejects.toMatchObject({ status: 409 });
    expect(fetcher.mock.calls.map(([path]) => path)).toEqual([
        '/app-test/mes/station-terminal/badge', '/app-test/mes/api/mes/v1/csrf-token',
    ]);
});

it('keeps signed queries intact, isolates storage and leaves external URLs untouched', () => {
    expect(APP_PREFIX).toBe('/app-test/mes');
    expect(MES_API).toBe('/app-test/mes/api/mes/v1');
    const path = '/mes/mobile-upload?name=A%2BB#fragment';
    expect(appPath(appPath(path))).toBe('/app-test/mes' + path);
    expect(localPath(appPath(path))).toBe(path);
    expect(localPath('/app/mes/mes')).toBe('/app/mes/mes');
    expect(appPath('https://example.invalid/mes')).toBe('https://example.invalid/mes');
    expect(appPath('blob:example')).toBe('blob:example');
    expect(storageKey('queue')).toBe('/app-test/mes:queue');
});

it.each(['//other.invalid/path', '/\t/other.invalid/path', '/../../api/other', '/app-test/mes/%2e%2e/other', 'https://other.invalid/'])(
    'rejects an API address that escapes the mount (%s)', async (path) => {
        vi.stubGlobal('fetch', vi.fn());
        await expect(api(path)).rejects.toMatchObject({ code: 'invalid_path' });
        expect(fetch).not.toHaveBeenCalled();
    },
);

it.each([
    ['/app/mes/mes', '/app/mes'],
    ['/app/mes/mes/terminal', '/app/mes'],
    ['/app-test/mes/mes/login', '/app-test/mes'],
    ['/mes/engineering/products', ''],
    ['/app-test/mes/mes-other', ''],
])('uses the path of the loaded document at %s', async (path, prefix) => {
    window.history.replaceState(null, '', path);
    vi.resetModules();
    const mod = await import('../lib/appPath.js');
    expect(mod.APP_PREFIX).toBe(prefix);
    expect(mod.appPath('/mes')).toBe(prefix + '/mes');
    expect(mod.appPath('/api/mes/v1/me')).toBe(prefix + '/api/mes/v1/me');
    if (!prefix) expect(mod.storageKey('queue')).toBe('queue');
});

it('只在实际浏览器路径匹配时接受服务器给出的标准代理前缀', async () => {
    const meta = document.createElement('meta');
    meta.name = 'mes-prefix';
    meta.content = '/factory/desk';
    document.head.append(meta);
    try {
        for (const [path, mount] of [['/factory/desk/mes/orders', '/factory/desk'], ['/mes/orders', '']]) {
            window.history.replaceState(null, '', path);
            vi.resetModules();
            const mod = await import('../lib/appPath.js');
            expect(mod.appPath('/api/collections/items')).toBe(mount + '/api/collections/items');
        }
    } finally {
        meta.remove();
    }
});
