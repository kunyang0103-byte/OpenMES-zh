import { useEffect, useState } from 'react';
import { fetchDocument } from './terminalApi.js';

const cache = new Map();
const pending = new Map();
const subscribers = new Map();
const limit = 48;

function discard(key) {
    const src = cache.get(key);
    if (src) URL.revokeObjectURL(src);
    cache.delete(key);
}

function evictOldest() {
    const unused = [...cache.keys()].find((key) => !subscribers.get(key)?.size);
    const key = unused ?? cache.keys().next().value;
    discard(key);
    for (const reset of subscribers.get(key) ?? []) reset({ src: null, loading: false, error: null });
}

function clear(prefix) {
    for (const [key, entry] of pending) {
        if (key.startsWith(prefix)) {
            entry.controller.abort();
            pending.delete(key);
        }
    }
    for (const key of cache.keys()) if (key.startsWith(prefix)) discard(key);
    for (const [key, listeners] of subscribers) {
        if (key.startsWith(prefix)) for (const reset of listeners) reset({ error: true });
    }
}

export function clearSessionCache(sessionId) {
    if (sessionId) clear(sessionId + '|');
}

export function clearAllSopCache() {
    clear('');
}

function load(key, path, sessionId) {
    if (cache.has(key)) {
        const src = cache.get(key);
        cache.delete(key);
        cache.set(key, src);
        return Promise.resolve(src);
    }
    if (pending.has(key)) return pending.get(key).promise;
    const controller = new AbortController();
    const promise = fetchDocument(path, sessionId, controller.signal, 'image').then((blob) => {
        if (controller.signal.aborted) return null;
        const src = URL.createObjectURL(blob);
        cache.set(key, src);
        if (cache.size > limit) evictOldest();
        return src;
    }).catch((error) => {
        if (!controller.signal.aborted && [401, 403, 409].includes(error.status)) clearSessionCache(sessionId);
        throw error;
    }).finally(() => {
        if (pending.get(key)?.controller === controller) pending.delete(key);
    });
    pending.set(key, { controller, promise });
    return promise;
}

export function useSopImage(url, sessionId, release, { thumb = false, enabled = true } = {}) {
    const [state, setState] = useState(null);
    const [attempt, setAttempt] = useState(0);
    let path = null;
    if (enabled && sessionId && url) {
        try {
            const parsed = new URL(url, window.location.origin);
            if (parsed.origin === window.location.origin && ['http:', 'https:'].includes(parsed.protocol)) {
                if (thumb) parsed.searchParams.set('thumb', '1');
                path = parsed.pathname + parsed.search;
            }
        } catch { /* 无效地址不发起请求 */ }
    }
    const key = path && `${sessionId}|${release}|${path}`;
    useEffect(() => {
        if (!key) return;
        let active = true;
        const reset = (next) => {
            active = false;
            setState(next ? { key, ...next } : null);
            if (!next) setAttempt((value) => value + 1);
        };
        const listeners = subscribers.get(key) ?? new Set();
        subscribers.set(key, listeners);
        listeners.add(reset);
        load(key, path, sessionId).then((src) => {
            if (active && src) setState({ key, src });
        }).catch(() => {
            if (active) setState({ key, error: true });
        });
        return () => {
            active = false;
            listeners.delete(reset);
            if (!listeners.size) subscribers.delete(key);
        };
    }, [key, path, sessionId, attempt]);

    const current = state?.key === key ? state : null;
    const src = current ? current.src : cache.get(key);
    return {
        src,
        loading: Boolean(key && !current && !src),
        error: enabled && (!key || current?.error),
        onError: () => setState({ key, error: true }),
        retry: () => {
            discard(key);
            for (const reset of subscribers.get(key) ?? []) reset(null);
        },
    };
}

// Markdown images use the browser directly, without station credentials.
export function useSopPhoto(item, sessionId, release, thumb = false) {
    const controlled = useSopImage(item?.url, sessionId, release, { thumb, enabled: Boolean(item && !item.markdown) });
    const [failed, setFailed] = useState(null);
    if (!item?.markdown) return controlled;
    return {
        src: item.url, error: failed === item.url,
        onError: () => setFailed(item.url), retry: () => setFailed(null),
    };
}
