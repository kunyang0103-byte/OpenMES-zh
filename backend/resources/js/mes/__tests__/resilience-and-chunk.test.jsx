// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import MesErrorBoundary, { handlePreloadError, recoverChunk } from '../components/MesErrorBoundary.jsx';
import { api } from '../lib/api.js';

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    sessionStorage.clear();
    document.head.replaceChildren();
});

it('离线不刷新、不消耗重载次数，恢复连接后仅自动刷新一次', () => {
    const online = vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false);
    const reload = vi.fn();
    const error = new TypeError('error loading dynamically imported module');
    const event = new Event('vite:preloadError', { cancelable: true });
    recoverChunk(error, reload);
    handlePreloadError(event, reload);
    expect(event.defaultPrevented).toBe(false);
    expect(sessionStorage.length).toBe(0);
    expect(reload).not.toHaveBeenCalled();
    online.mockReturnValue(true);
    recoverChunk(error, reload);
    handlePreloadError(event, reload);
    expect(reload).toHaveBeenCalledOnce();
    expect(event.defaultPrevented).toBe(false);
});

it('Vite 预加载事件和组件异常共用重载保护，普通异常不触发刷新', () => {
    const reload = vi.fn();
    const event = new Event('vite:preloadError', { cancelable: true });
    recoverChunk(new Error('普通组件错误'), reload);
    expect(reload).not.toHaveBeenCalled();
    handlePreloadError(event, reload);
    expect(event.defaultPrevented).toBe(true);
    recoverChunk(new Error('Loading chunk 11 failed'), reload);
    expect(reload).toHaveBeenCalledOnce();
});

it('断网分包失败保留中文重试卡片，不向操作员显示内部地址', async () => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false);
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const node = document.createElement('div');
    const root = createRoot(node);
    function Missing() { throw new Error('error loading dynamically imported module: obsolete.js'); }
    try {
        await act(async () => root.render(<MesErrorBoundary><Missing /></MesErrorBoundary>));
        expect(node.querySelector('[role="alert"]').textContent).toContain('网络暂时断开，请恢复网络后点击重试');
        expect(node.textContent).not.toContain('obsolete.js');
        expect(node.querySelector('a')).toBeNull();
        await act(async () => node.querySelector('button').click());
        expect(node.querySelector('button').textContent).toBe('重试');
        expect(sessionStorage.length).toBe(0);
    } finally {
        await act(async () => root.unmount());
    }
});

it.each([['等待响应', undefined, 20_000], ['读取响应体', 125, 125]])(
    '%s 超时会终止底层请求并返回可重试的网络错误', async (_, timeoutMs, deadline) => {
        vi.useFakeTimers();
        const stalled = new Promise(() => {});
        const response = Response.json({});
        vi.spyOn(response, 'json').mockReturnValue(stalled);
        vi.stubGlobal('fetch', vi.fn(async () => timeoutMs ? response : stalled));
        const external = new AbortController();
        const promise = api('/station-terminal/badge', { method: 'POST', signal: external.signal, timeoutMs });
        const rejected = expect(promise).rejects.toMatchObject({
            name: 'ApiError', code: 'network_error', message: expect.stringContaining('请求超时'),
        });
        const request = fetch.mock.calls[0][1];
        expect(request).not.toHaveProperty('timeoutMs');
        await vi.advanceTimersByTimeAsync(deadline - 1);
        expect(request.signal.aborted).toBe(false);
        await vi.advanceTimersByTimeAsync(1);
        await rejected;
        expect(request.signal.aborted).toBe(true);
        expect(external.signal.aborted).toBe(false);
        expect(vi.getTimerCount()).toBe(0);
    },
);

it.each([0, 30_000])('超时设置为 %i 时保留外部取消语义，不重发写操作', async (timeoutMs) => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
    const external = new AbortController();
    const pending = api('/station-terminal/scan', { method: 'POST', timeoutMs, signal: external.signal });
    const rejected = expect(pending).rejects.toMatchObject({ name: 'AbortError' });
    await vi.advanceTimersByTimeAsync(timeoutMs === 0 ? 90_000 : 1);
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(false);
    external.abort();
    await rejected;
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
    expect(fetch).toHaveBeenCalledOnce();
    expect(vi.getTimerCount()).toBe(0);
});

it('成功和业务错误都会释放计时器，旧浏览器无需 AbortSignal.any', async () => {
    vi.useFakeTimers();
    const external = new AbortController();
    vi.stubGlobal('AbortSignal', class {});
    vi.stubGlobal('fetch', vi.fn()
        .mockResolvedValueOnce(Response.json({ ok: true }))
        .mockResolvedValueOnce(Response.json({ code: 'FORBIDDEN' }, { status: 403 }))
        .mockImplementationOnce(() => new Promise(() => {})));
    const options = { signal: external.signal };
    await expect(api('/api/mes/v1/me', options)).resolves.toEqual({ ok: true });
    await expect(api('/api/mes/v1/me', options)).rejects.toMatchObject({ status: 403, code: 'FORBIDDEN' });
    expect(vi.getTimerCount()).toBe(0);
    const pending = api('/api/mes/v1/me', options);
    external.abort();
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' });
    expect(fetch.mock.calls[2][1].signal.aborted).toBe(true);
    expect(vi.getTimerCount()).toBe(0);
});

it('同一构建使用页面运行时公钥和当前 Inertia 挂载路径', async () => {
    const key = crypto.randomUUID();
    const prior = location.pathname;
    document.head.innerHTML = '<meta name="mes-prefix" content="/factory"><meta name="reverb-key">';
    document.querySelector('meta[name="reverb-key"]').content = key;
    window.history.replaceState(null, '', '/factory/admin/orders');
    vi.doMock('laravel-echo', () => ({ default: class {
        constructor(options) { this.options = options; }
    } }));
    vi.doMock('pusher-js', () => ({ default: class {} }));
    try {
        const { echo } = await import('../../lib/echo.js');
        expect(echo.options).toMatchObject({ key, wsPath: '/factory', authEndpoint: '/factory/broadcasting/auth' });
    } finally {
        vi.doUnmock('laravel-echo');
        vi.doUnmock('pusher-js');
        delete window.Pusher;
        window.history.replaceState(null, '', prior);
    }
});
