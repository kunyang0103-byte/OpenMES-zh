import { useCallback, useEffect, useEffectEvent, useMemo, useRef, useState } from 'react';
import { createSharedChannels } from '../../lib/sharedChannels.js';

const sharedChannels = new WeakMap();

async function listenForUpdates({ channel, event, echo }, refresh) {
    const connection = echo ?? window.Echo ?? (await import('../../lib/echo.js')).echo;
    if (!sharedChannels.has(connection)) sharedChannels.set(connection, createSharedChannels(connection));
    return sharedChannels.get(connection).join(channel, event, refresh, refresh);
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
    const { channel, event, echo } = realtime ?? {};

    useEffect(() => {
        if (!enabled) return;
        let active = true;
        let pollingTimer;
        let pending;
        let release;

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
        };

        refreshRef.current = load;
        scheduleRef.current = schedule;
        document.addEventListener('visibilitychange', onVisibilityChange);
        load();
        if (channel && event) {
            listenForUpdates({ channel, event, echo }, load).then((unsubscribe) => {
                if (active) release = unsubscribe;
                else unsubscribe();
            }).catch(() => {
                // The polling loop also covers deployments without Reverb.
            });
        }

        return () => {
            active = false;
            refreshRef.current = null;
            scheduleRef.current = null;
            pause();
            release?.();
            document.removeEventListener('visibilitychange', onVisibilityChange);
        };
    }, [resource, enabled, channel, event, echo]);

    useEffect(() => {
        scheduleRef.current?.();
    }, [intervalMs]);

    return {
        ...(enabled && state?.resource === resource ? state : { data: undefined, error: null, loading: enabled }),
        refresh,
    };
}
