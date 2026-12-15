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

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('mesRealtimeChannel', () => {
    it('uses the tenant or standalone segment for the supported private channels', () => {
        expect(MES_REALTIME_EVENT).toBe('.mes.updated');
        expect(Object.isFrozen(MES_REALTIME_TOPICS)).toBe(true);
        expect(MES_REALTIME_TOPICS).toEqual(['wallboard', 'orders', 'quality', 'andon', 'maintenance', 'terminal']);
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
            expect(fetcher).toHaveBeenCalledTimes(3);
            expect(latest).toHaveBeenCalledTimes(1);
        } finally {
            await act(async () => root.unmount());
        }
        expect(handlers.size).toBe(0);
        expect(echo.leave).toHaveBeenCalledExactlyOnceWith(wallboard.channel);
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
