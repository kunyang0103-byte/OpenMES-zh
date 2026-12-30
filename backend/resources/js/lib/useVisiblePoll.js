import { useCallback, useEffect, useRef, useState } from 'react';
import { apiGet } from './http';

export const LOGIN_EXPIRED = '登录已过期，请刷新重新登录';

export function checkResponse(response) {
    if (!response.ok) throw Object.assign(new Error('刷新失败'), { status: response.status });
    return response;
}

export async function pollJson(url, signal, headers) {
    const response = await apiGet(url, { signal, headers, cache: 'no-store' });
    const data = await checkResponse(response).json();
    signal.throwIfAborted();
    return data;
}

// One request per resource, including push and manual refreshes. A change of
// target supersedes the old read. Repeated nudges coalesce into one trailing read.
export function useVisiblePoll(read, intervalMs, { enabled = true, immediate = false, resource, onError } = {}) {
    const latest = useRef();
    latest.current = { read, onError };
    const handle = useRef(null);
    const [expired, setExpired] = useState(false);
    const expire = useCallback(() => {
        handle.current?.stop();
        setExpired(true);
    }, []);
    const refresh = useCallback(() => handle.current?.load(), []);
    const replace = useCallback(() => handle.current?.load(true), []);
    const cancel = useCallback(() => handle.current?.cancel(), []);

    useEffect(() => {
        if (!enabled || expired) return;
        let stopped = false;
        let timer;
        let inFlight;
        let queued = false;
        let failures = 0;
        let retryAt = 0;

        function pause() {
            clearTimeout(timer);
            queued = false;
            inFlight?.abort();
            inFlight = null;
        }
        function schedule(delay = intervalMs) {
            clearTimeout(timer);
            if (delay > 0 && !stopped && !document.hidden) timer = setTimeout(load, delay);
        }
        async function load(supersede = false) {
            if (stopped || document.hidden) return;
            if (supersede) pause();
            else if (inFlight) {
                queued = true;
                return;
            } else if (retryAt > Date.now()) {
                schedule(retryAt - Date.now());
                return;
            }
            clearTimeout(timer);
            const controller = new AbortController();
            inFlight = controller;
            try {
                await latest.current.read(controller.signal);
                if (controller.signal.aborted) return;
                failures = retryAt = 0;
            } catch (error) {
                if (controller.signal.aborted) return;
                if ([401, 419].includes(error.status)) {
                    expire();
                    return;
                }
                latest.current.onError?.(error);
                if (!error.status || error.status >= 500) {
                    failures = Math.min(6, failures + 1);
                    retryAt = Date.now() + Math.min(60_000, (intervalMs || 1000) * 2 ** failures);
                }
            } finally {
                if (inFlight === controller) {
                    inFlight = null;
                    if (queued) {
                        queued = false;
                        load();
                    } else if (intervalMs > 0) schedule(Math.max(intervalMs, retryAt - Date.now()));
                }
            }
        }
        function visibility() {
            if (document.hidden) pause();
            else load();
        }
        function stop() {
            stopped = true;
            pause();
            document.removeEventListener('visibilitychange', visibility);
        }
        handle.current = { load, stop, cancel() { pause(); schedule(); } };
        document.addEventListener('visibilitychange', visibility);
        if (immediate) load();
        else schedule();
        return () => {
            stop();
            handle.current = null;
        };
    }, [enabled, expired, immediate, intervalMs, resource, expire]);

    return { refresh, replace, cancel, expire, expired };
}
