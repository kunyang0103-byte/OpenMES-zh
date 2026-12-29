import React, { useEffect, useRef, useState } from 'react';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useToast } from '../../components/ui/ToastProvider.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';

export const base = `${MES_API}/lineside`;
export const formatQty = (value) => value == null ? '—' : String(value).replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1');
export const categories = { consumable: '辅料', semi_finished: '半成品', main_material: '主料' };
export const manualTypes = { opening_balance: '期初录入', manual_consume: '手工耗用', scrap_writeoff: '报废核销' };
export const scopes = { full: '全仓', high_value: '高值物料', consumable: '辅料', semi_finished: '半成品', selected: '已选物料' };
export const options = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
export const filtersFrom = (form) => Object.fromEntries([...new FormData(form)]
    .map(([key, value]) => [key, value.trim()]).filter(([, value]) => value !== ''));

const reads = {
    warehouses: (_, options) => api(`${base}/warehouses`, options),
    summary: (query, options) => api(`${base}/summary?${query}`, options),
    movements: (query, options) => api(`${base}/movements?${query}`, options),
    stocktakes: (query, options) => api(`${base}/stocktakes?${query}`, options),
    detail: (id, options) => api(`${base}/stocktakes/${id}`, options),
};

const commands = {
    createWarehouse: (_, body, signal) => api(`${base}/warehouses`, { method: 'POST', body, signal }),
    configure: (id, body, signal) => api(`${base}/warehouses/${id}`, { method: 'PATCH', body, signal }),
    highValue: (id, body, signal) => api(`${base}/balances/${id}/high-value`, { method: 'PATCH', body, signal }),
    movements: (_, body, signal) => api(`${base}/movements`, { method: 'POST', body, signal }),
    stocktakes: (_, body, signal) => api(`${base}/stocktakes`, { method: 'POST', body, signal }),
    counts: (id, body, signal) => api(`${base}/stocktakes/${id}/counts`, { method: 'POST', body, signal }),
    confirm: (id, body, signal) => api(`${base}/stocktakes/${id}/confirm`, { method: 'POST', body, signal }),
    cancel: (id, body, signal) => api(`${base}/stocktakes/${id}/cancel`, { method: 'POST', body, signal }),
};

export function useRead(resource, parameter = '', revision = 0, poll = false) {
    const [attempt, setAttempt] = useState(0);
    const [result, setResult] = useState(null);
    const baseKey = JSON.stringify([resource, parameter]);
    const key = JSON.stringify([resource, parameter, revision, attempt]);
    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        let timer;
        let pending = false;
        async function load() {
            if (pending || (poll && document.hidden)) return;
            clearTimeout(timer);
            pending = true;
            try {
                const response = await reads[resource](parameter, { signal, cache: 'no-store' });
                if (!signal.aborted) setResult({ ...response, baseKey, key });
            } catch (error) {
                if (!signal.aborted) setResult((previous) => ({
                    ...(previous?.baseKey === baseKey && ![401, 403, 404].includes(error.status) ? previous : {}),
                    error: error.message, baseKey, key,
                }));
            } finally {
                pending = false;
            }
            if (poll && !signal.aborted && !document.hidden) timer = setTimeout(load, 30_000);
        }
        const onVisibility = () => document.hidden ? clearTimeout(timer) : load();
        if (poll) document.addEventListener('visibilitychange', onVisibility);
        load();
        return () => {
            if (poll) document.removeEventListener('visibilitychange', onVisibility);
            clearTimeout(timer);
            controller.abort();
        };
    }, [baseKey, key, resource, parameter, poll]);

    const current = result?.baseKey === baseKey ? result : { loading: true };
    return { ...current, refreshing: Boolean(result?.baseKey === baseKey && result?.key !== key), reload: () => setAttempt((n) => n + 1) };
}

export function ReadStatus({ request }) {
    if (request.error) return <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={request.reload}>重试</Button>}>
        {request.data && '刷新失败，当前显示上次读取的库存。'}{request.error}
    </InlineAlert>;
    if (request.loading) return <p className="mes-loading" role="status">正在读取线边仓数据…</p>;
    return null;
}

export function useWrite() {
    const { toast } = useToast();
    const active = useRef(null);
    const retry = useRef(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);
    useEffect(() => () => active.current?.abort(), []);

    async function write(command, fields, message, done, id) {
        if (active.current) return;
        const body = { ...fields };
        if (command === 'movements' || command === 'stocktakes') {
            const payload = JSON.stringify([command, fields]);
            if (retry.current?.payload !== payload) retry.current = { payload, id: newOperationId() };
            body[command === 'movements' ? 'idempotency_key' : 'request_id'] = retry.current.id;
        }
        active.current = new AbortController();
        const { signal } = active.current;
        setBusy(true);
        setConflict(false);
        setError('');
        try {
            const { data } = await commands[command](id, body, signal);
            if (signal.aborted) return;
            retry.current = null;
            toast(message, { tone: 'ok' });
            done(data);
        } catch (failure) {
            if (signal.aborted) return;
            const errors = failure.details?.errors ?? failure.details?.error?.errors;
            const detail = errors && Object.values(errors).flat().join(' ');
            setConflict(failure.status === 409);
            setError(detail || failure.message);
        } finally {
            active.current = null;
            if (!signal.aborted) setBusy(false);
        }
    }
    return { write, busy, error, conflict, clearError: () => { setError(''); setConflict(false); } };
}

export function Material({ row }) {
    return <div className="min-w-24 [overflow-wrap:anywhere]">
        <strong>{row.material_code}</strong>{row.material_revision && ` · ${row.material_revision}`}
        <div className="mes-muted">{row.material_name}</div>
    </div>;
}
