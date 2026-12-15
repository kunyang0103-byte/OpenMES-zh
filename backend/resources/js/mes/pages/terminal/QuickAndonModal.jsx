import React, { useEffect, useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api as mesApi } from '../../lib/api.js';
import { payload, stationHeaders } from './terminalApi.js';

function message(error) {
    const text = Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message;
    return /\p{Script=Han}/u.test(text) ? text : '无法完成操作，请确认刷卡会话后重试。';
}

function AndonForm({ onClose, stationId, workOrderId, session: initialSession, terminalFetch, onSubmitted }) {
    const [context, setContext] = useState(null);
    const [stopping, setStopping] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [revision, setRevision] = useState(0);
    // Keep the session that loaded the form. A badge change must invalidate its submission.
    const [session] = useState(initialSession);
    const [api] = useState(() => terminalFetch ?? mesApi);
    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        async function load() {
            let headers;
            if (api === mesApi) {
                const currentSession = session ?? payload(await api('/station-terminal/session', { signal, cache: 'no-store' }));
                if (!currentSession.worker?.session_id || currentSession.station?.id !== stationId) throw new Error('请在当前工位重新刷卡。');
                headers = stationHeaders(currentSession);
            }
            const options = payload(await api('/station-terminal/inline/andon/options', { headers, signal, cache: 'no-store' }));
            if (options.station_id !== stationId) throw new Error('工位已变化，请重新确认。');
            if (!signal.aborted) setContext({ headers, options });
        }
        load().catch((err) => { if (!signal.aborted) setError(message(err)); });
        return () => controller.abort();
    }, [stationId, session, api, revision]);

    const options = context?.options;
    const current = options?.active_downtime;
    const orders = options?.work_orders ?? [];
    const canReport = workOrderId ? orders.some((order) => order.id === workOrderId) : orders.length > 0;
    const enabled = stopping ? current || options?.downtime_reasons.length : canReport && options?.issue_types.length;
    async function submit(event) {
        event.preventDefault();
        if (!context || busy || !enabled) return;
        const { headers } = context;
        const body = Object.fromEntries(new FormData(event.currentTarget));
        setBusy(true);
        setError('');
        try {
            let result;
            if (!stopping) {
                if (workOrderId) body.work_order_id = workOrderId;
                result = await api('/station-terminal/inline/andon/issues', { method: 'POST', headers, body });
            } else if (current) {
                result = await api(`/station-terminal/inline/andon/downtime/${current.id}/stop`, { method: 'POST', headers, body });
            } else {
                result = await api('/station-terminal/inline/andon/downtime/start', { method: 'POST', headers, body });
            }
            onSubmitted?.(payload(result));
            onClose();
        } catch (err) {
            setError(message(err));
        } finally {
            setBusy(false);
        }
    }
    return <AnimatedModal open title="工位安灯" onClose={() => !busy && onClose()}>
        <div className="mes-stack">
            <div className="flex gap-2">
                <Button variant={stopping ? 'secondary' : 'primary'} aria-pressed={!stopping} disabled={busy} onClick={() => setStopping(false)}>安灯报障</Button>
                <Button variant={stopping ? 'primary' : 'secondary'} aria-pressed={stopping} disabled={busy} onClick={() => setStopping(true)}>产线停线</Button>
            </div>
            {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => {
                setError('');
                setContext(null);
                setRevision((value) => value + 1);
            }}>重新加载</Button>}>{error}</InlineAlert>}
            {!options && !error && <p role="status">正在读取工位信息…</p>}
            {options && <form key={String(stopping)} className="mes-stack" onSubmit={submit}>
                {!stopping && <>
                    {workOrderId ? <strong>{orders.find((order) => order.id === workOrderId)?.order_no}</strong>
                        : <Select label="工单" name="work_order_id" required>
                            <option value="">请选择工单</option>
                            {orders.map((order) => <option key={order.id} value={order.id}>{order.order_no}</option>)}
                        </Select>}
                    {!canReport && <InlineAlert tone="warning">当前没有可报障工单，请先确认工单。</InlineAlert>}
                    <Select label="问题类型" name="issue_type_id" required>
                        <option value="">{options.issue_types.length ? '请选择问题类型' : '暂无启用的问题类型'}</option>
                        {options.issue_types.map((row) => <option key={row.id} value={row.id}>{row.name}{row.is_blocking ? '（阻断工单）' : ''}</option>)}
                    </Select>
                    <Input label="异常标题" name="title" required maxLength={255} />
                    <Input label="异常描述（选填）" name="description" maxLength={2000} />
                </>}
                {stopping && (current
                    ? <InlineAlert tone="warning">本产线自 {new Date(current.started_at).toLocaleString('zh-CN')} 起停线，请确认已恢复生产。</InlineAlert>
                    : <>
                        <Select label="停机原因" name="downtime_reason_id" required>
                            <option value="">{options.downtime_reasons.length ? '请选择停机原因' : '暂无启用的停机原因'}</option>
                            {options.downtime_reasons.map((row) => <option key={row.id} value={row.id}>{row.name}</option>)}
                        </Select>
                        <Input label="备注（选填）" name="notes" maxLength={1000} />
                    </>)}
                <Button type="submit" disabled={!enabled || busy}>{!stopping ? '提交报障' : current ? '结束停线' : '开始停线'}</Button>
            </form>}
        </div>
    </AnimatedModal>;
}

export default function QuickAndonModal({ open, onClose, stationId, workOrderId, session, terminalFetch, onSubmitted }) {
    if (!open) return null;
    return <AndonForm key={`${stationId}-${workOrderId}-${session?.worker?.session_id}`}
        {...{ onClose, stationId, workOrderId, session, terminalFetch, onSubmitted }} />;
}
