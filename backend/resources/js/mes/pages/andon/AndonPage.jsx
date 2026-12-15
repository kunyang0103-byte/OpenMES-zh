import React, { useId, useState } from 'react';
import { AnimatedDrawer, AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { usePolledResource } from '../../lib/realtime.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';

const choices = (map) => Object.entries(map).map(([value, label]) => ({ value, label }));
const tabs = choices({ issues: '安灯异常', stops: '停线记录', types: '问题类型', reasons: '停机原因' });
const statuses = { OPEN: '待确认', ACKNOWLEDGED: '已确认', RESOLVED: '已解决', CLOSED: '已关闭' };
const severity = { LOW: '低', MEDIUM: '中', HIGH: '高', CRITICAL: '危急' };
const kinds = { unplanned: '非计划停机', planned: '计划停机', changeover: '换型' };
const actionTypes = { corrective: '纠正', preventive: '预防', containment: '遏制' };
const actionStates = { open: '待开始', in_progress: '进行中', done: '待核验', verified: '已核验' };
const time = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const options = (rows, hint) => [{ value: '', label: hint }, ...rows.map((row) => ({
    value: row.id, label: row.order_no ?? (row.is_blocking ? `${row.name}（阻断工单）` : row.name),
}))];
const fields = (event) => Object.fromEntries(new FormData(event.currentTarget));
const active = (row) => row.is_active;

function failure(error) {
    const message = Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message;
    return /\p{Script=Han}/u.test(message) ? message : '操作失败，请刷新后重试。';
}

function useWrite(onSuccess) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    async function submit(send, message) {
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            await send();
            onSuccess(message);
        } catch (err) {
            setError(failure(err));
        } finally {
            setBusy(false);
        }
    }
    return { busy, error, submit };
}

function Actions({ issue, summary, onClose }) {
    const { id } = issue;
    const actionsPath = `${MES_API}/andon/issues/${id}/actions`;
    const list = usePolledResource(({ signal }) => api(actionsPath, { signal }), { deps: [id] });
    const writable = summary.can_respond && issue.status !== 'CLOSED';
    const { busy, submit, error } = useWrite(() => list.refresh());
    function add(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const body = fields(event);
        submit(async () => {
            await api(actionsPath, { method: 'POST', body });
            form.reset();
        });
    }
    function transition(row) {
        const startPath = `${MES_API}/andon/actions/${row.id}/start`;
        const completePath = `${MES_API}/andon/actions/${row.id}/complete`;
        const verifyPath = `${MES_API}/andon/actions/${row.id}/verify`;
        if (row.status === 'open') {
            return <Button disabled={busy} onClick={() => submit(() => api(startPath, { method: 'POST' }))}>开始</Button>;
        }
        if (row.status === 'in_progress') {
            return <Button disabled={busy} onClick={() => submit(() => api(completePath, { method: 'POST' }))}>完成</Button>;
        }
        if (row.status !== 'done') return null;
        return row.completed_by_id === summary.actor_id
            ? <span className="mes-muted">请由其他人员核验</span>
            : <Button disabled={busy} onClick={() => submit(() => api(verifyPath, { method: 'POST' }))}>核验</Button>;
    }
    return <AnimatedDrawer open title="整改动作 CAPA" onClose={() => !busy && onClose()}>
        <div className="mes-stack">
            <strong>{issue.title}</strong>
            {list.error && <InlineAlert tone="danger">无法加载整改动作，请重试。</InlineAlert>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {list.data?.data.length === 0 && <p className="mes-muted">暂无整改动作</p>}
            {list.data?.data.map((row) => <Card key={row.id} className="mes-stack">
                <div><Badge>{actionTypes[row.type]}</Badge> {row.title} · {actionStates[row.status]}</div>
                {row.due_date && <span>截止日期 {row.due_date.slice(0, 10)}</span>}
                {writable && transition(row)}
            </Card>)}
            {writable && <form className="mes-stack" onSubmit={add}>
                <Select label="整改类别" name="type" options={choices(actionTypes)} />
                <Input label="整改内容" name="title" required maxLength={255} />
                <Input label="截止日期（选填）" name="due_date" type="date" />
                <Button disabled={busy} type="submit">添加整改动作</Button>
            </form>}
        </div>
    </AnimatedDrawer>;
}

function Editor({ dialog, meta, line, entries, onClose, onSaved }) {
    const { kind, row, title } = dialog;
    const [lineId, setLineId] = useState(line);
    const { busy, submit, error } = useWrite(onSaved);
    const type = kind === 'types';
    const stations = (meta.workstations ?? []).filter((station) => String(station.line_id) === lineId);
    const orders = (meta.work_orders ?? []).filter((order) => !line || String(order.line_id) === line);
    function save(event) {
        event.preventDefault();
        const body = fields(event);
        if (kind === 'issues') {
            return submit(() => api(`${MES_API}/andon/issues`, { method: 'POST', body }), '已发起安灯呼叫。');
        }
        if (kind === 'stops') {
            return submit(() => api(`${MES_API}/andon/downtimes/start`, { method: 'POST', body }), '已登记停线。');
        }
        if (kind === 'resolve') {
            const resolvePath = `${MES_API}/andon/issues/${row.id}/resolve`;
            return submit(() => api(resolvePath, { method: 'POST', body }), '异常已解决。');
        }
        const typePath = `${MES_API}/andon/issue-types/${row?.id}`;
        const reasonPath = `${MES_API}/andon/downtime-reasons/${row?.id}`;
        if (kind === 'deleteType') {
            return submit(() => api(typePath, { method: 'DELETE' }), '问题类型已删除。');
        }
        if (kind === 'deleteReason') {
            return submit(() => api(reasonPath, { method: 'DELETE' }), '停机原因已删除。');
        }
        if (type) {
            body.is_blocking = body.is_blocking === 'on';
            return submit(() => row
                ? api(typePath, { method: 'PATCH', body })
                : api(`${MES_API}/andon/issue-types`, { method: 'POST', body }), '问题类型已保存。');
        }
        submit(() => row
            ? api(reasonPath, { method: 'PATCH', body })
            : api(`${MES_API}/andon/downtime-reasons`, { method: 'POST', body }), '停机原因已保存。');
    }
    return <AnimatedModal open title={title} onClose={() => !busy && onClose()}>
        <form onSubmit={save} className="mes-stack">
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {kind === 'issues' && <>
                <Select label="工单" name="work_order_id" required options={options(orders, orders.length ? '请选择工单' : '当前范围内没有在产工单')} />
                <Select label="问题类型" name="issue_type_id" required options={options(entries, '请选择问题类型')} />
                {entries.some((item) => item.is_blocking) && <p className="mes-muted">标记为阻断的问题类型会暂停工单。</p>}
                <Input label="异常标题" name="title" required maxLength={255} />
                <Input label="异常描述（选填）" name="description" maxLength={2000} />
            </>}
            {kind === 'resolve' && <>
                <strong>{row.title}</strong>
                <Input label="解决说明（选填）" name="resolution_notes" maxLength={2000} />
            </>}
            {kind === 'stops' && <>
                <Select label="停线产线" name="line_id" required value={lineId} options={options(meta.lines.filter(active), '请选择产线')}
                    onChange={(e) => setLineId(e.target.value)} />
                <Select key={lineId} label="工位（选填）" name="workstation_id" options={options(stations, '整条产线')} />
                <Select label="停机原因" name="downtime_reason_id" required options={options(entries, '请选择停机原因')} />
                <Input label="备注（选填）" name="notes" maxLength={1000} />
            </>}
            {(type || kind === 'reasons') && <>
                <Input label="编码" name="code" required maxLength={type ? 50 : 30} defaultValue={row?.code} />
                <Input label="名称" name="name" required maxLength={100} defaultValue={row?.name} />
                {type ? <>
                    <Select label="严重程度" name="severity" defaultValue={row?.severity ?? 'MEDIUM'} options={choices(severity)} />
                    <label><input type="checkbox" name="is_blocking" defaultChecked={row?.is_blocking} /> 阻断工单</label>
                </> : <Select label="停机类别" name="kind" defaultValue={row?.kind} options={choices(kinds)} />}
            </>}
            {kind.startsWith('delete') && <p>确认删除“{row.name}”？已被引用的条目可改为停用。</p>}
            <div className="mes-dialog-actions">
                <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy} variant={kind.startsWith('delete') ? 'danger' : 'primary'}>
                    {kind.startsWith('delete') ? '确认删除' : kind === 'resolve' ? '确认解决' : '提交'}
                </Button>
            </div>
        </form>
    </AnimatedModal>;
}

export default function AndonPage({ user, realtime = mesRealtime(user, 'andon') }) {
    return <Andon key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} realtime={realtime} />;
}

function Andon({ realtime }) {
    const id = useId();
    const [tab, setTab] = useState('issues');
    const [line, setLine] = useState('');
    const [status, setStatus] = useState('open');
    const [page, setPage] = useState(1);
    const [dialog, setDialog] = useState(null);
    const [notice, setNotice] = useState('');
    const issues = tab === 'issues';
    const stops = tab === 'stops';
    const type = tab === 'types';
    const operational = issues || stops;
    const title = tabs.find((item) => item.value === tab).label;
    const create = issues ? '发起安灯呼叫' : stops ? '登记停线' : `新增${title}`;
    const overview = usePolledResource(({ signal }) => api(`${MES_API}/andon/summary`, { signal }), { realtime });
    const summary = overview.data?.data ?? {};
    const dictionary = usePolledResource(({ signal }) => issues || type
        ? api(`${MES_API}/andon/issue-types`, { signal })
        : api(`${MES_API}/andon/downtime-reasons`, { signal }), { realtime, deps: [tab] });
    const records = usePolledResource(({ signal }) => {
        const query = new URLSearchParams({ page });
        if (line) query.set('line_id', line);
        if (issues) {
            query.set('status', status);
            return api(`${MES_API}/andon/issues?${query}`, { signal });
        }
        return api(`${MES_API}/andon/downtimes?${query}`, { signal });
    }, { enabled: operational, deps: [tab, line, status, page], realtime });

    const list = operational ? records : dictionary;
    const meta = records.data?.meta ?? {};
    const lines = meta.lines ?? [];
    const entries = (dictionary.data?.data ?? []).filter(active);
    const lineColumn = { key: 'line_id', label: '产线', value: (row) => lines.find((item) => item.id === row.line_id)?.name };
    function refresh() {
        overview.refresh();
        dictionary.refresh();
        if (operational) records.refresh();
    }
    function saved(message) {
        setNotice(message);
        setDialog(null);
        setPage(1);
        refresh();
    }
    const { busy, submit, error } = useWrite(saved);
    function edit(kind, label, row) {
        setNotice('');
        setDialog({ kind, title: label, row });
    }
    function respond(row) {
        const acknowledgePath = `${MES_API}/andon/issues/${row.id}/acknowledge`;
        const closePath = `${MES_API}/andon/issues/${row.id}/close`;
        return <div className="flex flex-wrap gap-2">
            {summary.can_respond && row.status === 'OPEN' && <Button disabled={busy} onClick={() => submit(() =>
                api(acknowledgePath, { method: 'POST' }), '异常已确认。')}>确认</Button>}
            {summary.can_respond && ['OPEN', 'ACKNOWLEDGED'].includes(row.status) &&
                <Button variant="secondary" disabled={busy} onClick={() => edit('resolve', '解决异常', row)}>解决</Button>}
            {summary.can_respond && row.status === 'RESOLVED' && <Button disabled={busy} onClick={() => submit(() =>
                api(closePath, { method: 'POST' }), '异常已关闭。')}>关闭</Button>}
            <Button variant="secondary" onClick={() => edit('actions', '', row)}>整改动作 CAPA</Button>
        </div>;
    }
    function manage(row) {
        const togglePath = type ? `${MES_API}/andon/issue-types/${row.id}/toggle-active`
            : `${MES_API}/andon/downtime-reasons/${row.id}/toggle-active`;
        return <div className="flex flex-wrap gap-2">
            <Button variant="secondary" onClick={() => edit(tab, `编辑${title}`, row)}>编辑</Button>
            <Button variant="secondary" disabled={busy} onClick={() => submit(() =>
                api(togglePath, { method: 'POST' }), '启用状态已更新。')}>
                {row.is_active ? '停用' : '启用'}
            </Button>
            <Button variant="danger" disabled={busy} onClick={() => edit(type ? 'deleteType' : 'deleteReason', `删除${title}`, row)}>删除</Button>
        </div>;
    }
    const columns = issues ? [
        { key: 'title', label: '异常', render: (row) => <div className="max-w-xs break-words">
            <strong>{row.title}</strong><p className="mes-muted">{row.description}</p>{row.resolution_notes && <p>解决说明 · {row.resolution_notes}</p>}
        </div> },
        lineColumn, { key: 'order_no', label: '工单' }, { key: 'type_name', label: '问题类型' },
        { key: 'severity', label: '严重程度', render: (row) => <Badge tone={['HIGH', 'CRITICAL'].includes(row.severity) ? 'danger' : 'neutral'}>{severity[row.severity] ?? '—'}</Badge> },
        { key: 'reported_at', label: '呼叫时间', render: (row) => time(row.reported_at) },
        { key: 'status', label: '状态', value: (row) => statuses[row.status] },
        { key: 'actions', label: '操作', sortable: false, render: respond },
    ] : stops ? [
        lineColumn, { key: 'station_name', label: '工位' }, { key: 'reason_name', label: '停机原因' },
        { key: 'started_at', label: '开始时间', render: (row) => time(row.started_at) },
        { key: 'ended_at', label: '结束时间', render: (row) => row.ended_at ? time(row.ended_at) : <Badge tone="danger">进行中</Badge> },
        { key: 'duration_minutes', label: '时长（分钟）', numeric: true }, { key: 'notes', label: '备注' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => {
            if (row.ended_at || !summary.can_report) return null;
            const stopPath = `${MES_API}/andon/downtimes/${row.id}/stop`;
            return <Button disabled={busy} onClick={() => submit(() =>
                api(stopPath, { method: 'POST' }), '停线已结束。')}>结束停线</Button>;
        } },
    ] : [
        { key: 'code', label: '编码' }, { key: 'name', label: '名称' },
        ...(type ? [
            { key: 'severity', label: '严重程度', value: (row) => severity[row.severity] },
            { key: 'is_blocking', label: '阻断工单', value: (row) => row.is_blocking ? '是' : '否' },
        ] : [{ key: 'kind', label: '类别', value: (row) => kinds[row.kind] }]),
        { key: 'is_active', label: '状态', value: (row) => row.is_active ? '已启用' : '已停用' },
        ...(summary.can_manage ? [{ key: 'actions', label: '操作', sortable: false, render: manage }] : []),
    ];

    return <div className="mes-stack">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h1 className="text-2xl font-bold">安灯与停线</h1>
            <Button variant="secondary" onClick={refresh}>刷新</Button>
        </div>
        <div className="grid gap-3 sm:grid-cols-3">
            {[['未解决安灯', summary.open_issues], ['进行中停线', summary.active_downtimes], ['今日停机（分钟）', summary.today_minutes]]
                .map(([label, count]) => <Card key={label}><p className="mes-muted">{label}</p>
                    <strong className="text-3xl tabular-nums">{count ?? '—'}</strong></Card>)}
        </div>
        <div className="overflow-x-auto">
            <AnimatedTabs id={id} label="安灯管理" tabs={tabs} value={tab} onChange={(value) => {
                setTab(value);
                setPage(1);
                setNotice('');
            }} />
        </div>
        <Card role="tabpanel" id={`${id}-panel-${tab}`} aria-labelledby={`${id}-tab-${tab}`} className="mes-stack">
            <div className="flex flex-wrap items-end gap-3">
                {issues && <Select label="状态筛选" value={status} options={choices({ open: '未解决', resolved: '已解决', closed: '已关闭', all: '全部' })}
                    onChange={(e) => { setStatus(e.target.value); setPage(1); }} />}
                {operational && <Select label="产线筛选" value={line} options={options(lines, '全部产线')}
                    onChange={(e) => { setLine(e.target.value); setPage(1); }} />}
                {(operational ? summary.can_report : summary.can_manage) &&
                    <Button disabled={busy || (operational && (!records.data || !entries.length))} onClick={() => edit(tab, create)}>{create}</Button>}
            </div>
            {(overview.error || dictionary.error || list.error) && <InlineAlert tone="danger">安灯数据加载失败，请刷新重试。</InlineAlert>}
            {operational && dictionary.data && !entries.length && <InlineAlert tone="warning">请先启用{issues ? '问题类型' : '停机原因'}。</InlineAlert>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <DataTable key={tab} columns={columns} rows={list.data?.data ?? []} label={title} searchable={!operational} loading={!list.data && list.loading} />
            {operational && <Pagination meta={meta} onChange={setPage} />}
        </Card>
        {dialog?.kind === 'actions'
            ? <Actions issue={dialog.row} summary={summary} onClose={() => setDialog(null)} />
            : dialog && <Editor dialog={dialog} line={line} meta={meta} entries={entries} onSaved={saved} onClose={() => setDialog(null)} />}
    </div>;
}
