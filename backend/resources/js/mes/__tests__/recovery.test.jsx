// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, expect, it, vi } from 'vitest';
import MesErrorBoundary, { recoverChunk } from '../components/MesErrorBoundary.jsx';
import { storageKey } from '../lib/appPath.js';
import { readStoredSidebarWidth, writeStoredSidebarWidth } from '../pages/engineering/sidebarResize.js';
import { scaledDecimal } from '../pages/terminal/inspectionState.js';
import { realtimeCollection } from '../../lib/realtimeCollection.js';

vi.hoisted(() => window.history.replaceState(null, '', '/app-test/mes/mes/orders'));
vi.mock('../../lib/echo.js', () => ({ echo: null }));

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    sessionStorage.clear();
    localStorage.clear();
});

it('渲染异常时提供刷新和当前环境的首页，不泄露底层异常', async () => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(console, 'error').mockImplementation(() => {});
    const container = document.createElement('div');
    const root = createRoot(container);
    function Broken() { throw new Error('内部诊断细节'); }
    try {
        await act(async () => root.render(<MesErrorBoundary><Broken /></MesErrorBoundary>));
        expect(container.querySelector('[role="alert"]').textContent).toContain('页面显示异常');
        expect(container.querySelector('button').textContent).toBe('刷新页面');
        expect(container.querySelector('a').getAttribute('href')).toBe('/app-test/mes/mes');
        expect(container.textContent).not.toContain('内部诊断细节');
        expect(sessionStorage.length).toBe(0);
    } finally {
        await act(async () => root.unmount());
    }
});

it.each(['Failed to fetch dynamically imported module', 'ChunkLoadError', 'Importing a module script failed'])(
    '分包漂移仅在当前挂载点每 30 秒自动刷新一次（%s）', (message) => {
        vi.useFakeTimers();
        const reload = vi.fn();
        const error = new Error(message);
        recoverChunk(error, reload);
        vi.advanceTimersByTime(29_999);
        recoverChunk(error, reload);
        expect(reload).toHaveBeenCalledOnce();
        expect(sessionStorage.key(0)).toBe('/app-test/mes:chunk-reload');
        vi.advanceTimersByTime(1);
        recoverChunk(error, reload);
        expect(reload).toHaveBeenCalledTimes(2);
        vi.advanceTimersByTime(30_000);
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error(); });
        recoverChunk(error, reload);
        expect(reload).toHaveBeenCalledTimes(2);
    },
);

it('侧栏宽度按环境保存，定点数忽略扫码首尾空格并保留精度限制', () => {
    localStorage.setItem('rail', '299');
    writeStoredSidebarWidth(341, 'rail');
    expect(readStoredSidebarWidth('rail')).toBe(341);
    expect(localStorage.getItem(storageKey('rail'))).toBe('341');
    expect(localStorage.getItem('rail')).toBe('299');
    expect(scaledDecimal('  -2.15\r\n', 2)).toBe(-2150000n);
    expect(scaledDecimal(' 2.150 ', 2)).toBeNull();
    expect(scaledDecimal('  ', 2)).toBeNull();
});

it.each(['disabled', 'offline', 'failed-auth'])('集合快照使用当前前缀，低频回退在隐藏与卸载时停止（%s）', async (mode) => {
    vi.useFakeTimers();
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const channel = { listen: vi.fn(), on: vi.fn(), stopListening: vi.fn() };
    const pusher = {
        connection: { state: mode === 'offline' ? 'unavailable' : 'connected' },
        channel: () => ({ subscribed: mode !== 'failed-auth' }),
    };
    const echo = mode === 'disabled' ? null : { private: () => channel, leave: vi.fn(), connector: { pusher } };
    let reads = 0;
    const fetcher = vi.fn(async () => Response.json({ channel: 'col.g.items', rows: [{ id: 1, version: ++reads }], watermarkSeq: reads }));
    const collection = realtimeCollection('items', undefined, { echo, fetch: fetcher, fallbackMs: 60_000 });
    const sub = collection.subscribeChanges(() => {});
    try {
        await vi.advanceTimersByTimeAsync(59_999);
        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(fetcher.mock.calls[0][0]).toBe('/app-test/mes/api/collections/items');
        await vi.advanceTimersByTimeAsync(1);
        expect(collection.get(1).version).toBe(2);
        hidden.mockReturnValue(true);
        await vi.advanceTimersByTimeAsync(60_000);
        expect(fetcher).toHaveBeenCalledTimes(2);
        hidden.mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(1);
        expect(collection.get(1).version).toBe(3);
        if (echo) {
            pusher.connection.state = 'connected';
            pusher.channel = () => ({ subscribed: true });
            await vi.advanceTimersByTimeAsync(60_000);
            expect(fetcher).toHaveBeenCalledTimes(3);
        }
    } finally {
        sub.unsubscribe();
        await collection.cleanup();
    }
    await vi.advanceTimersByTimeAsync(120_000);
    expect(fetcher).toHaveBeenCalledTimes(3);
});
