import React, { useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';

const metrics = [
    ['produced_qty', '产出'], ['scrap_qty', '报废'], ['good_qty', '良品'],
    ['packed_qty', '已包装'], ['wip_open_pallets_qty', '在制未封托'], ['shipped_qty', '已发运'],
];
const columns = [
    { key: 'business_date', label: '营业日' },
    { key: 'shift_name', label: '班次', value: row => row.shift_name ?? row.shift_start },
    { key: 'line_name', label: '产线', value: row => row.line_name ?? '全厂' },
    ...metrics.map(([key, label]) => ({ key, label, numeric: true })),
    { key: 'notes', label: '交接备注' },
    { key: 'confirmed_by', label: '确认人' },
    { key: 'confirmed_at', label: '确认时间' },
];

function errorText(error) {
    const message = Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message;
    return /[\u4e00-\u9fff]/.test(message) ? message : '无法获取或保存交接班信息，请稍后重试。';
}

function Balance({ balance }) {
    const { shift, window, mes_snapshot: snapshot, discrepancies } = balance;
    const time = value => value.slice(0, 16).replace('T', ' ');
    const differences = Object.entries(discrepancies ?? {});
    return <>
        <div>
            <strong>{shift?.name ?? '默认班次'} · 营业日 {window.business_date}</strong>
            <p className="mes-muted">{time(window.start)} 至 {time(window.end)}</p>
        </div>
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
            {metrics.map(([key, label]) => <div className="mes-card" key={key}>
                <dt className="mes-muted">{label}</dt>
                <dd className="text-2xl font-semibold tabular-nums">{balance[key]}</dd>
            </div>)}
        </dl>
        <InlineAlert tone={snapshot.open_bad_parts || snapshot.open_issues ? 'warning' : 'info'} title="现场待交接">
            在制整机 {snapshot.wip_units} 台 · 未闭环坏件 {snapshot.open_bad_parts} 件 · 未闭环安灯 {snapshot.open_issues} 条
        </InlineAlert>
        {differences.length ? differences.map(([key, item]) =>
            <InlineAlert key={key} tone={item.severity}>{item.label} · {item.value}</InlineAlert>
        ) : <p className="mes-muted">本班暂无数量差异。</p>}
    </>;
}

export function ShiftHandoverTab() {
    const { user } = useAuth();
    return <ShiftHandoverPanel user={user} />;
}

export default function ShiftHandoverPanel({ user }) {
    return <ShiftHandover key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} />;
}

function ShiftHandover() {
    const [line, setLine] = useState('');
    const [page, setPage] = useState(1);
    const [notes, setNotes] = useState('');
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState(null);
    const history = usePolledResource(({ signal }) =>
        api(`${MES_API}/shift-handovers?page=${page}&line_id=${line}`, { signal }),
    { deps: [page, line], intervalMs: 0 });
    const preview = usePolledResource(({ signal }) =>
        api(`${MES_API}/shift-handovers/preview?line_id=${line}`, { signal }),
    { deps: [line], intervalMs: 0 });
    const balance = preview.data?.data;
    const meta = history.data?.meta;

    async function confirm(event) {
        event.preventDefault();
        if (!balance || busy || preview.loading || preview.error) return;
        setBusy(true);
        setNotice(null);
        try {
            await api(`${MES_API}/shift-handovers`, {
                method: 'POST', body: { line_id: line ? Number(line) : null, notes: notes.trim() || null, window_start: balance.window.start },
            });
            setNotes('');
            setNotice({ tone: 'ok', message: '交接班已确认，已保存现场快照。' });
            if (page !== 1) setPage(1);
            await Promise.all([preview.refresh(), page === 1 && history.refresh()]);
        } catch (error) {
            setNotice({ tone: 'danger', message: errorText(error) });
        } finally {
            setBusy(false);
        }
    }

    return <div className="grid gap-4">
        <Card title="本班交接" className="grid gap-4">
            <div className="flex flex-wrap items-end gap-3">
                <Select label="交接产线" value={line} disabled={busy} onChange={event => {
                    setLine(event.target.value);
                    setPage(1);
                    setNotes('');
                    setNotice(null);
                }}>
                    <option value="">全厂</option>
                    {(meta?.lines ?? []).map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
                </Select>
                <Button variant="secondary" disabled={busy || preview.loading} onClick={() => {
                    setNotice(null);
                    preview.refresh();
                    history.refresh();
                }}>刷新本班预览</Button>
            </div>
            {preview.loading && <p role="status">正在核算本班数据…</p>}
            {preview.error && <InlineAlert tone="danger">{errorText(preview.error)}</InlineAlert>}
            {balance && !preview.error && <Balance balance={balance} />}
            <form className="grid gap-3" onSubmit={confirm}>
                <label className="mes-field">交接备注
                    <textarea className="mes-input" rows={3} maxLength={2000} value={notes} disabled={busy}
                        placeholder="记录未完成事项和下一班需要跟进的问题" onChange={event => setNotes(event.target.value)} />
                </label>
                {notice && <InlineAlert tone={notice.tone}>{notice.message}</InlineAlert>}
                <div><Button type="submit" disabled={!balance || busy || preview.loading || !!preview.error}>
                    {busy ? '正在确认…' : '确认交接班'}
                </Button></div>
            </form>
        </Card>
        <Card title="历史交接班台账">
            {history.error && <InlineAlert tone="danger">{errorText(history.error)}</InlineAlert>}
            <DataTable label="历史交接班台账" columns={columns} rows={history.data?.data ?? []} loading={history.loading} searchable={false} />
            <Pagination meta={meta} onChange={setPage} />
        </Card>
    </div>;
}
