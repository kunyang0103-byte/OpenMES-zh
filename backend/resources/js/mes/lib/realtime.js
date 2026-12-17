import { useCallback, useEffect, useEffectEvent, useMemo, useRef, useState } from 'react';
import { createSharedChannels } from '../../lib/sharedChannels.js';

const sharedChannels = new WeakMap();

async function listenForUpdates({ channel, event, echo }, refresh) {
    const connection = echo ?? window.Echo ?? (await import('../../lib/echo.js')).echo;
    if (!sharedChannels.has(connection)) sharedChannels.set(connection, createSharedChannels(connection));
    // The initial snapshot is already loading. Only resubscriptions need a catch-up read.
    let subscribed = false;
    return sharedChannels.get(connection).join(channel, event, refresh, () => {
        if (subscribed) refresh();
        subscribed = true;
    });
}

export function useRealtimeNudge(realtime, onUpdate, { enabled = true } = {}) {
    const { channel, event, echo } = realtime ?? {};
    const update = useEffectEvent(onUpdate);

    useEffect(() => {
        if (!enabled || !channel || !event) return;
        let active = true;
        let release;
        listenForUpdates({ channel, event, echo }, () => {
            if (active && !document.hidden) update();
        }).then((unsubscribe) => {
            if (active) release = unsubscribe;
            else unsubscribe();
        }).catch(() => {
            // Reverb is optional. Polling and manual refresh remain available.
        });
        return () => {
            active = false;
            release?.();
        };
    }, [enabled, channel, event, echo]);
}

/**
 * @param {(options: {signal: AbortSignal}) => Promise<unknown>} fetcher
 * @param {{intervalMs?: number, enabled?: boolean, refreshOnVisible?: boolean, deps?: unknown[],
 *   realtime?: {channel: string, event: string, echo?: object}}} options
 * Use deps to identify the resource, for example [orderId]. Reverb updates
 * trigger a fetch while polling remains active as a fallback.
 */
export function usePolledResource(fetcher, {
    intervalMs = 15_000, enabled = true, refreshOnVisible = true, deps = [], realtime,
} = {}) {
    const fetchResource = useEffectEvent(fetcher);
    const pollingInterval = useEffectEvent(() => intervalMs);
    const shouldRefreshOnVisible = useEffectEvent(() => refreshOnVisible);
    const resource = useMemo(() => ({}), deps);
    const [state, setState] = useState(null);
    const refreshRef = useRef(null);
    const scheduleRef = useRef(null);
    const refresh = useCallback(() => refreshRef.current?.(), []);

    useEffect(() => {
        if (!enabled) return;
        let active = true;
        let pollingTimer;
        let pending;

        const pause = () => {
            clearTimeout(pollingTimer);
            pending?.abort();
            pending = null;
        };

        const load = async () => {
            if (!active || document.hidden) return;
            pause();
            const controller = new AbortController();
            pending = controller;
            setState((previous) => ({
                resource, data: previous?.resource === resource ? previous.data : undefined,
                error: null, loading: true,
            }));

            try {
                const data = await fetchResource({ signal: controller.signal });
                if (!controller.signal.aborted) setState({ resource, data, error: null, loading: false });
            } catch (error) {
                if (!controller.signal.aborted) {
                    setState((previous) => ({ ...previous, resource, error, loading: false }));
                }
            } finally {
                if (pending === controller) {
                    pending = null;
                    schedule();
                }
            }
        };

        const schedule = () => {
            clearTimeout(pollingTimer);
            const delay = pollingInterval();
            if (delay > 0 && !pending && !document.hidden) pollingTimer = setTimeout(load, delay);
        };

        const onVisibilityChange = () => {
            if (document.hidden) pause();
            else if (shouldRefreshOnVisible()) load();
            else schedule();
        };

        refreshRef.current = load;
        scheduleRef.current = schedule;
        document.addEventListener('visibilitychange', onVisibilityChange);
        load();

        return () => {
            active = false;
            refreshRef.current = null;
            scheduleRef.current = null;
            pause();
            document.removeEventListener('visibilitychange', onVisibilityChange);
        };
    }, [resource, enabled, realtime?.channel, realtime?.event, realtime?.echo]);

    useRealtimeNudge(realtime, refresh, { enabled });

    useEffect(() => {
        scheduleRef.current?.();
    }, [intervalMs]);

    return {
        ...(enabled && state?.resource === resource ? state : { data: undefined, error: null, loading: enabled }),
        refresh,
    };
}
