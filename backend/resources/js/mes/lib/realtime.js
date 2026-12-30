import { useCallback, useEffect, useEffectEvent, useMemo, useRef, useState } from 'react';
import { createSharedChannels } from '../../lib/sharedChannels.js';

const sharedChannels = new WeakMap();

async function listenForUpdates({ channel, event, echo }, refresh) {
    const connection = echo ?? window.Echo ?? (await import('../../lib/echo.js')).echo;
    if (!connection || connection.options?.broadcaster === 'null') return () => {};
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
    const nudge = useCallback(() => refreshRef.current?.(true), []);

    useEffect(() => {
        if (!enabled) return;
        let active = true;
        let pollingTimer;
        let pending;
        let completed = false;
        let queued = false;
        let nudgeTimer;
        let nextNudge = 0;
        let failures = 0;
        let retryAt = 0;
        let denied = false;

        const pause = () => {
            clearTimeout(pollingTimer);
            clearTimeout(nudgeTimer);
            nudgeTimer = null;
            queued = false;
            if (active && pending && completed) {
                setState((previous) => previous?.resource === resource ? { ...previous, loading: false } : previous);
            }
            pending?.abort();
            pending = null;
        };

        const load = async (realtimeUpdate = false, manual = false) => {
            if (!active || document.hidden || (denied && !manual)) return;
            if (!manual && Date.now() < retryAt) {
                if (!realtimeUpdate) schedule();
                return;
            }
            if (pending) {
                queued = true;
                return;
            }
            // Leading + trailing throttle. Never extend the deadline on a
            // busy channel, or a continuous stream could starve refreshes.
            const delay = nextNudge - Date.now();
            if (realtimeUpdate && delay > 0) {
                nudgeTimer ??= setTimeout(() => {
                    nudgeTimer = null;
                    load(true);
                }, delay);
                return;
            }
            if (realtimeUpdate) nextNudge = Date.now() + 400;
            clearTimeout(nudgeTimer);
            nudgeTimer = null;
            clearTimeout(pollingTimer);
            const controller = new AbortController();
            pending = controller;
            setState((previous) => ({
                resource, data: previous?.resource === resource ? previous.data : undefined,
                error: null, loading: true,
            }));

            try {
                const data = await fetchResource({ signal: controller.signal });
                if (!controller.signal.aborted) {
                    completed = true;
                    denied = false;
                    failures = retryAt = 0;
                    setState({ resource, data, error: null, loading: false });
                }
            } catch (error) {
                if (!controller.signal.aborted) {
                    denied = [401, 403].includes(error.status);
                    if (!error.status || error.status >= 500) {
                        failures = Math.min(6, failures + 1);
                        retryAt = Date.now() + Math.min(60_000, (pollingInterval() || 1000) * 2 ** failures);
                    } else {
                        failures = retryAt = 0;
                    }
                    setState((previous) => ({
                        resource, error, loading: false,
                        data: [401, 403, 404].includes(error.status) ? undefined : previous?.data,
                    }));
                }
            } finally {
                if (pending === controller) {
                    pending = null;
                    if (queued && !denied && !failures) {
                        queued = false;
                        load(true);
                    } else {
                        queued = false;
                        schedule();
                    }
                }
            }
        };

        const schedule = () => {
            clearTimeout(pollingTimer);
            const delay = pollingInterval();
            if (!denied && delay > 0 && !pending && !document.hidden) {
                pollingTimer = setTimeout(load, Math.max(delay, retryAt - Date.now()));
            }
        };

        const onVisibilityChange = () => {
            if (document.hidden) pause();
            else if (!completed || shouldRefreshOnVisible()) load();
            else schedule();
        };

        refreshRef.current = (nudge = false) => load(nudge, !nudge);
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

    useRealtimeNudge(realtime, nudge, { enabled });

    useEffect(() => {
        scheduleRef.current?.();
    }, [intervalMs]);

    return {
        ...(enabled && state?.resource === resource ? state : { data: undefined, error: null, loading: enabled }),
        refresh, nudge,
    };
}
