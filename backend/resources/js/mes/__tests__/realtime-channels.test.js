// @vitest-environment jsdom
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { usePolledResource, useRealtimeNudge } from '../lib/realtime.js';
import {
    MES_REALTIME_EVENT, MES_REALTIME_TOPICS, mesRealtime, mesRealtimeChannel,
} from '../lib/realtimeChannels.js';

const user = { id: 1, tenant_id: 7 };
const wallboard = { channel: 'mes.tenant.7.wallboard', event: '.mes.updated' };

function mockVisibility(initiallyHidden) {
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(initiallyHidden);
    return (value) => act(async () => {
        hidden.mockReturnValue(value);
        document.dispatchEvent(new Event('visibilitychange'));
    });
}

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('mesRealtimeChannel', () => {
    it('uses the tenant or standalone segment for the supported private channels', () => {
        expect(MES_REALTIME_EVENT).toBe('.mes.updated');
        expect(Object.isFrozen(MES_REALTIME_TOPICS)).toBe(true);
        expect(MES_REALTIME_TOPICS).toEqual(['wallboard', 'orders', 'quality', 'maintenance', 'terminal']);
        expect(mesRealtimeChannel(user, 'wallboard')).toEqual(wallboard);
        expect(mesRealtimeChannel({ id: 2, tenant_id: null }, 'orders')).toEqual({
            channel: 'mes.tenant.g.orders', event: '.mes.updated',
        });
    });

    it.each([
        [null, 'wallboard'],
        [{}, 'wallboard'],
        [{ ...user, is_after_sales: true }, 'orders'],
        [{ ...user, account_type: 'workstation' }, 'terminal'],
        [user, 'unknown'],
    ])('rejects ineligible users or topics even when forced (%j, %s)', (actor, topic) => {
        expect(mesRealtimeChannel(actor, topic)).toBeNull();
        expect(mesRealtime(actor, topic, { echo: {}, force: true })).toBeUndefined();
    });
});

describe('mesRealtime', () => {
    it('avoids a real Echo client in tests and allows an explicit override', () => {
        vi.stubGlobal('Echo', undefined);
        expect(mesRealtime(user, 'wallboard')).toBeUndefined();
        expect(mesRealtime(user, 'wallboard', { echo: {} })).toEqual({ ...wallboard, echo: {} });
        expect(mesRealtime({ ...user, realtime_enabled: false }, 'wallboard', { force: true })).toEqual(wallboard);
    });

    it('honors the server switch for window.Echo while allowing injected Echo or force', () => {
        const disabled = { ...user, realtime_enabled: false };
        const echo = {};
        const injected = {};
        vi.stubGlobal('Echo', echo);
        expect(mesRealtime(user, 'wallboard').echo).toBe(echo);
        expect(mesRealtime(disabled, 'wallboard')).toBeUndefined();
        expect(mesRealtime(disabled, 'wallboard', { force: true }).echo).toBe(echo);
        expect(mesRealtime(disabled, 'wallboard', { echo: injected }).echo).toBe(injected);
    });

    it('shares one channel until the last polling or nudge subscriber leaves', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        const handlers = new Set();
        const channel = {
            listen: (_, handler) => handlers.add(handler),
            stopListening: (_, handler) => handlers.delete(handler),
            on: vi.fn(), off: vi.fn(),
        };
        const echo = { private: vi.fn(() => channel), leave: vi.fn() };
        const realtime = mesRealtime(user, 'wallboard', { echo });
        const fetcher = vi.fn().mockResolvedValue(null);
        const first = vi.fn();
        const latest = vi.fn();
        function Nudge({ onUpdate }) {
            useRealtimeNudge(realtime, onUpdate);
            return null;
        }
        function Board({ onUpdate }) {
            usePolledResource(fetcher, { realtime, intervalMs: 0 });
            return onUpdate ? createElement(Nudge, { onUpdate }) : null;
        }

        const root = createRoot(document.createElement('div'));
        const publish = () => act(async () => handlers.forEach((handler) => handler()));
        try {
            await act(async () => root.render(createElement(Board, { onUpdate: first })));
            await act(async () => root.render(createElement(Board, { onUpdate: latest })));
            expect(handlers.size).toBe(2);
            expect(echo.private).toHaveBeenCalledTimes(2);
            hidden.mockReturnValue(true);
            await publish();
            expect(fetcher).toHaveBeenCalledTimes(1);
            expect(latest).not.toHaveBeenCalled();
            hidden.mockReturnValue(false);
            await publish();
            expect(first).not.toHaveBeenCalled();
            expect(latest).toHaveBeenCalledTimes(1);
            expect(fetcher).toHaveBeenCalledTimes(2);

            await act(async () => root.render(createElement(Board)));
            expect(handlers.size).toBe(1);
            expect(echo.leave).not.toHaveBeenCalled();
            await publish();
            expect(fetcher).toHaveBeenCalledTimes(2);
            await act(async () => vi.advanceTimersByTimeAsync(400));
            expect(fetcher).toHaveBeenCalledTimes(3);
            expect(latest).toHaveBeenCalledTimes(1);
        } finally {
            await act(async () => root.unmount());
        }
        expect(handlers.size).toBe(0);
        expect(echo.leave).toHaveBeenCalledExactlyOnceWith(wallboard.channel);
    });

    it('关闭轮询和可见刷新时仍补回中断的首屏请求，忽略迟到响应', async () => {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        const setHidden = mockVisibility(false);
        const container = document.createElement('div');
        const root = createRoot(container);
        let finish;
        const fetcher = vi.fn().mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }))
            .mockResolvedValue('已恢复');
        function Resource() {
            const { data, loading, refresh } = usePolledResource(fetcher, { intervalMs: 0, refreshOnVisible: false });
            return createElement('button', { onClick: () => refresh() }, loading ? '读取中' : data);
        }
        try {
            await act(async () => root.render(createElement(Resource)));
            expect(container.textContent).toBe('读取中');
            await setHidden(true);
            expect(fetcher.mock.calls[0][0].signal.aborted).toBe(true);
            await setHidden(false);
            expect(container.textContent).toBe('已恢复');
            await act(async () => finish('旧数据'));
            await setHidden(true);
            await setHidden(false);
            expect(fetcher).toHaveBeenCalledTimes(2);
            expect(container.textContent).toBe('已恢复');
            fetcher.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
            await act(async () => container.querySelector('button').click());
            expect(container.textContent).toBe('读取中');
            await setHidden(true);
            await setHidden(false);
            await act(async () => finish('已取消的刷新'));
            expect(fetcher.mock.calls[2][0].signal.aborted).toBe(true);
            expect(fetcher).toHaveBeenCalledTimes(3);
            expect(container.textContent).toBe('已恢复');
        } finally {
            await act(async () => root.unmount());
        }
    });

    it('后台挂载或切换资源后首次可见时加载，已完成的资源不重复刷新', async () => {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        const setHidden = mockVisibility(true);
        const container = document.createElement('div');
        const root = createRoot(container);
        const fetcher = vi.fn(async (id) => id);
        function Resource({ id }) {
            const { data, loading } = usePolledResource(() => fetcher(id), {
                deps: [id], intervalMs: 0, refreshOnVisible: false,
            });
            return loading ? '读取中' : data;
        }
        try {
            await act(async () => root.render(createElement(Resource, { id: '甲' })));
            expect(fetcher).not.toHaveBeenCalled();
            await setHidden(false);
            expect(container.textContent).toBe('甲');
            await setHidden(true);
            await act(async () => root.render(createElement(Resource, { id: '乙' })));
            expect(container.textContent).toBe('读取中');
            expect(fetcher).toHaveBeenCalledTimes(1);
            await setHidden(false);
            expect(container.textContent).toBe('乙');
            await setHidden(true);
            await setHidden(false);
            expect(fetcher.mock.calls).toEqual([['甲'], ['乙']]);
        } finally {
            await act(async () => root.unmount());
        }
    });

    it('高频广播保留慢请求，合并补拉并在隐藏时停止', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        let emit;
        const channel = { listen: (_, handler) => { emit = handler; }, on: vi.fn(), off: vi.fn(), stopListening: vi.fn() };
        const echo = { private: () => channel, leave: vi.fn() };
        let resolve;
        const fetcher = vi.fn(() => new Promise((done) => { resolve = done; }));
        const container = document.createElement('div');
        const root = createRoot(container);
        function Resource() {
            return usePolledResource(fetcher, { realtime: mesRealtime(user, 'orders', { echo }) }).data ?? null;
        }
        const burst = () => { for (let i = 0; i < 100; i++) emit(); };
        try {
            await act(async () => root.render(createElement(Resource)));
            await act(async () => { burst(); await vi.advanceTimersByTimeAsync(2000); burst(); });
            expect(fetcher).toHaveBeenCalledTimes(1);
            expect(fetcher.mock.calls[0][0].signal.aborted).toBe(false);
            await act(async () => resolve('已读'));
            expect(container.textContent).toBe('已读');
            expect(fetcher).toHaveBeenCalledTimes(2);
            await act(async () => { burst(); resolve('已更新'); });
            await act(async () => vi.advanceTimersByTimeAsync(399));
            expect(fetcher).toHaveBeenCalledTimes(2);
            await act(async () => vi.advanceTimersByTimeAsync(1));
            expect(fetcher).toHaveBeenCalledTimes(3);
            hidden.mockReturnValue(true);
            await act(async () => {
                document.dispatchEvent(new Event('visibilitychange'));
                burst();
                await vi.advanceTimersByTimeAsync(30_000);
            });
            expect(fetcher).toHaveBeenCalledTimes(3);
            expect(fetcher.mock.calls[2][0].signal.aborted).toBe(true);
        } finally {
            await act(async () => root.unmount());
        }
    });

    it('refreshes the polled wallboard on a nudge and releases the private channel on unmount', async () => {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        const handlers = new Map();
        const channel = {
            listen: (event, handler) => handlers.set(event, handler),
            stopListening: (event) => handlers.delete(event),
            on: vi.fn(),
            off: vi.fn(),
        };
        const echo = { private: vi.fn(() => channel), leave: vi.fn() };
        const fetcher = vi.fn().mockResolvedValueOnce('first').mockResolvedValueOnce('second');
        function Wallboard() {
            const { data } = usePolledResource(fetcher, {
                realtime: mesRealtime(user, 'wallboard', { echo }), intervalMs: 0,
            });
            return data ?? null;
        }

        const container = document.createElement('div');
        const root = createRoot(container);
        try {
            await act(async () => root.render(createElement(Wallboard)));
            expect(fetcher).toHaveBeenCalledTimes(1);
            expect(container.textContent).toBe('first');
            expect(echo.private).toHaveBeenCalledWith('mes.tenant.7.wallboard');

            await act(async () => handlers.get('.mes.updated')({ topic: 'wallboard' }));
            expect(fetcher).toHaveBeenCalledTimes(2);
            expect(container.textContent).toBe('second');
        } finally {
            await act(async () => root.unmount());
        }
        expect(handlers.has('.mes.updated')).toBe(false);
        expect(echo.leave).toHaveBeenCalledExactlyOnceWith('mes.tenant.7.wallboard');
    });
});
