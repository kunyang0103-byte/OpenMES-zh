import axios from 'axios';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

const prefix = 'openmes.station-operation:';
const changes = 'openmes:station-operation';
const draftLifetime = 30 * 60 * 1000;
const memory = new Map();

const expired = (entry) => Boolean(entry && Date.now() - entry.updated > draftLifetime);

function read(key) {
    let entry;
    try {
        entry = JSON.parse(sessionStorage.getItem(key)) ?? memory.get(key);
    } catch {
        entry = memory.get(key);
    }
    if (expired(entry) && Object.keys(entry.draft).length) {
        if (!entry.operation) {
            write(key, null, false);
            return null;
        }
        entry.draft = {};
        write(key, entry, false);
    }
    return entry;
}

function write(key, entry, notify = true) {
    memory.delete(key);
    try {
        if (entry) sessionStorage.setItem(key, JSON.stringify(entry));
        else sessionStorage.removeItem(key);
    } catch {
        if (entry) memory.set(key, entry);
        else memory.delete(key);
    }
    if (notify) window.dispatchEvent(new Event(changes));
}

function useScope(group) {
    const user = usePage().props.auth?.user;
    const actor = user ? `${user.tenant_id ?? 0}:${user.id}` : null;
    return { actor, scope: actor && group ? `${prefix}${actor}:${group}:` : null };
}

function uuid() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

async function receipt(actor, operation, url, payload) {
    const options = { headers: { Accept: 'application/json', 'X-MES-Actor': actor }, timeout: 15000 };
    const { data } = url
        ? await axios.post(url, payload, { ...options, headers: { ...options.headers, 'Idempotency-Key': operation } })
        : await axios.get(`/operator/execution/operations/${operation}`, options);
    if (data?.operation !== operation || !['unknown', 'recorded'].includes(data.status)) {
        throw new Error('收据不可用，请核对登录状态。');
    }
    return data;
}

function safeValue(value) {
    if (typeof value === 'string' || typeof value === 'boolean' || typeof value === 'number' || value === null) {
        return true;
    }
    return value && (Array.isArray(value) || Object.getPrototypeOf(value) === Object.prototype)
        && Object.values(value).every(safeValue);
}

/** The caller must explicitly list the safe draft fields. Auth proofs and files are never recoverable. */
export function useStationOperation({ group, context, title, initial, recover = [] }) {
    const { actor, scope } = useScope(group);
    const key = scope ? scope + JSON.stringify(context) : null;
    const [local, setLocal] = useState(null);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState({});
    const [, rerender] = useState(0);
    const active = useRef(false);
    const saved = key ? read(key) : null;
    const data = { ...initial, ...(local?.key === key ? local.data : {}), ...saved?.draft };

    useEffect(() => {
        if (!key) return;
        const change = () => rerender((n) => n + 1);
        window.addEventListener(changes, change);
        return () => window.removeEventListener(changes, change);
    }, [key]);

    function saveDraft(values, operation = null) {
        const draft = Object.fromEntries(recover
            .filter((field) => safeValue(values[field])
                && (operation || JSON.stringify(values[field]) !== JSON.stringify(initial[field])))
            .map((field) => [field, values[field]]));
        write(key, operation || Object.keys(draft).length ? { draft, operation, title, updated: Date.now() } : null);
    }

    function setData(field, value) {
        if (active.current || saved?.redirect) return;
        const next = typeof field === 'string' ? { ...data, [field]: value } : { ...initial, ...field };
        // Until the receipt is known, keep the original recoverable input on this operation.
        if (saved?.operation) {
            for (const name of recover) next[name] = data[name];
        }
        const transient = Object.fromEntries(Object.entries(next).filter(([name]) => !recover.includes(name)));
        setLocal({ key, data: transient });
        if (!saved?.operation) saveDraft(next);
    }

    function reset() {
        if (!saved?.operation) write(key, null);
        setLocal(null);
        setErrors({});
    }

    async function submit(url, payloadFor, onSuccess) {
        const current = read(key);
        if (active.current || current?.redirect) return;
        active.current = true;
        setProcessing(true);
        setErrors({});
        const operation = current?.operation || uuid();
        if (!current?.operation) saveDraft(data, operation);
        try {
            if (!navigator.onLine) return;
            // A timed out request may have committed. Look up the existing operation first.
            let result = current?.operation ? await receipt(actor, operation) : null;
            if (result?.status !== 'recorded' && expired(current)) {
                setErrors({ execution: '暂存内容已过期，请先核对原操作记录。' });
                return;
            }
            if (result?.status !== 'recorded') result = await receipt(actor, operation, url, payloadFor(data, operation));
            if (result.status !== 'recorded') return;
            write(key, null);
            setLocal(null);
            const retained = onSuccess?.(data);
            if (retained) saveDraft(retained);
            router.visit(result.redirect, { preserveScroll: true });
        } catch (error) {
            const response = error.response;
            if ([400, 403, 404, 422].includes(response?.status)) {
                saveDraft(data);
                setErrors(response.data?.errors ?? { execution: response.data?.message || '提交失败，请核对当前作业权限与状态。' });
            } else if (response?.status === 409) {
                setErrors({ execution: response.data?.message || '当前表单已变化，请先核对原操作的服务器收据。' });
            }
        } finally {
            active.current = false;
            setProcessing(false);
        }
    }

    return {
        data, setData, reset, errors, processing, submit,
        hasDraft: Boolean(saved && Object.keys(saved.draft).length),
        pending: Boolean(saved?.operation && !saved.redirect),
        recorded: Boolean(saved?.redirect),
        expired: expired(saved),
    };
}

function entries(scope) {
    if (!scope) return [];
    let keys = Array.from(memory.keys());
    try {
        keys = [...new Set([...keys, ...Object.keys(sessionStorage)])];
    } catch { /* in-memory fallback */ }
    return keys.filter((key) => key.startsWith(scope)).flatMap((key) => {
        const entry = read(key);
        return entry?.operation ? [{ ...entry, key, expired: expired(entry) }] : [];
    });
}

export function useStationReceipts(group) {
    const { actor, scope } = useScope(group);
    const [attempts, setAttempts] = useState({});
    const [, rerender] = useState(0);

    async function check() {
        if (!navigator.onLine) return;
        for (const { key, operation, redirect } of entries(scope)) {
            if (redirect) continue;
            try {
                const result = await receipt(actor, operation);
                const current = read(key);
                if (current?.operation !== operation) continue;
                if (result.status === 'recorded') {
                    write(key, { ...current, draft: {}, redirect: result.redirect });
                } else {
                    setAttempts((old) => ({ ...old, [operation]: 'unknown' }));
                }
            } catch (error) {
                setAttempts((old) => ({
                    ...old,
                    [operation]: error.response?.status === 409 ? 'actor-changed' : 'unavailable',
                }));
            }
        }
    }

    useEffect(() => {
        const change = () => rerender((n) => n + 1);
        window.addEventListener(changes, change);
        window.addEventListener('online', check);
        window.addEventListener('offline', change);
        check();
        return () => {
            window.removeEventListener(changes, change);
            window.removeEventListener('online', check);
            window.removeEventListener('offline', change);
        };
    }, [scope]);

    return { pending: entries(scope), attempts, check, clear: (key) => write(key, null) };
}
