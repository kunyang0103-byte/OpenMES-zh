import React, { useId, useState } from 'react';
import {
    AlertTriangle, CalendarClock, CheckCircle2, CircleSlash, ClipboardList, Pencil, Play, Plus, Power, RefreshCw, Ruler, Trash2, Wrench,
} from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';

const tabs = [
    { value: 'tools', label: '工装与计量仪器', icon: Ruler },
    { value: 'schedules', label: '校准与维保计划', icon: CalendarClock },
    { value: 'events', label: '维保工单', icon: ClipboardList },
];
const names = { tools: '工装或仪器', schedules: '维保计划', events: '维保工单' };
const toolStates = { available: '可用', in_use: '使用中', maintenance: '维保中', retired: '已退役' };
const calibration = { overdue: '已超期', due_soon: '即将到期', ok: '正常', unscheduled: '未设' };
const eventStates = { pending: '待执行', in_progress: '执行中', completed: '已完工', cancelled: '已取消' };
const kinds = { planned: '定期保养', corrective: '临时维修', inspection: '检查与校准' };
const units = { daily: '天', weekly: '周', monthly: '个月', quarterly: '季度', annually: '年', by_hours: '小时' };
const tones = { available: 'ok', in_use: 'info', maintenance: 'warning', overdue: 'danger', due_soon: 'warning',
    ok: 'ok', pending: 'warning', in_progress: 'info', completed: 'ok' };
const choices = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
function refs(items = [], blank = '未选择', currentId, currentName) {
    const options = items.map(({ id, code, name }) => ({ value: id, label: code ? `${code} · ${name}` : name }));
    if (currentId != null && !options.some(({ value }) => String(value) === String(currentId))) {
        options.push({ value: currentId, label: `${currentName || '原记录 #' + currentId}（已停用或删除）` });
    }
    return [{ value: '', label: blank }, ...options];
}
const dateTime = (value) => value?.slice(0, 16).replace('T', ' ') || '未排期';
const targets = (row) => [
    row.tool_id && (row.tool_name ?? '原工装已删除'),
    row.line_id && (row.line_name ?? '原产线已删除'),
    row.workstation_id && (row.workstation_name ?? '原工位已删除'),
].filter(Boolean).join(' / ');

function failureText(error) {
    const [first] = Object.values(error.details?.errors ?? {}).flat();
    const text = first ?? error.message;
    return /\p{Script=Han}/u.test(text ?? '') ? text : '操作失败，请刷新后重试。';
}

function itemPath(tab, row) {
    return tab === 'tools' ? `${MES_API}/maintenance/tools/${row.id}`
        : tab === 'schedules' ? `${MES_API}/maintenance/schedules/${row.id}`
            : `${MES_API}/maintenance/events/${row.id}`;
}

function save(tab, row, body) {
    if (row.id) {
        const path = itemPath(tab, row);
        return api(path, { method: 'PATCH', body });
    }
    if (tab === 'tools') {
        return api(`${MES_API}/maintenance/tools`, { method: 'POST', body });
    }
    if (tab === 'schedules') {
        return api(`${MES_API}/maintenance/schedules`, { method: 'POST', body });
    }
    return api(`${MES_API}/maintenance/events`, { method: 'POST', body });
}

function remove(tab, row) {
    const path = itemPath(tab, row);
    return api(path, { method: 'DELETE' });
}

function ToolFields({ row, options }) {
    return <>
        <Input label="编码" name="code" required maxLength={50} defaultValue={row.code} />
        <Input label="名称" name="name" required maxLength={255} defaultValue={row.name} />
        <Select label="工位类型" name="workstation_type_id" required={options.requires_type}
            defaultValue={row.workstation_type_id ?? ''} options={refs(options.workstation_types, options.requires_type ? '请选择专属工位类型' : '不关联', row.workstation_type_id, row.workstation_type_name)} />
        <Select label="工装状态" name="status" defaultValue={row.status ?? 'available'} options={choices(toolStates)} />
        <Input label="下次校准日期" type="date" name="next_service_at" defaultValue={row.next_service_at ?? ''} />
        {options.requires_type && !options.workstation_types?.length && <InlineAlert tone="warning">请先创建本组织专属工位类型。</InlineAlert>}
    </>;
}

function WorkFields({ row, options, schedule }) {
    return <>
        <Input label={schedule ? '计划名称' : '工单标题'} name={schedule ? 'name' : 'title'} required maxLength={255}
            defaultValue={schedule ? row.name : row.title} />
        <Select label="维保类型" name="event_type" defaultValue={row.event_type ?? (schedule ? 'planned' : 'corrective')} options={choices(kinds)} />
        <fieldset className="grid gap-3 sm:col-span-2 sm:grid-cols-3">
            <legend className="mes-muted mb-2">维保对象（至少选择一项）</legend>
            <Select label="工装或仪器" name="tool_id" defaultValue={row.tool_id ?? ''} options={refs(options.tools, '未选择', row.tool_id, row.tool_name)} />
            <Select label="产线" name="line_id" defaultValue={row.line_id ?? ''} options={refs(options.lines, '未选择', row.line_id, row.line_name)} />
            <Select label="工位" name="workstation_id" defaultValue={row.workstation_id ?? ''} options={refs(options.workstations, '未选择', row.workstation_id, row.workstation_name)} />
        </fieldset>
        <Select label="负责人" name="assigned_to_id" defaultValue={row.assigned_to_id ?? ''} options={refs(options.users, '待分配', row.assigned_to_id, row.assigned_to_name)} />
        {schedule ? <>
            <Input label="下次到期时间" type="datetime-local" step="1" name="next_due_at" required defaultValue={row.next_due_at} />
            <Input label="周期间隔" type="number" name="interval_value" required min={1} max={3650} defaultValue={row.interval_value ?? 1} />
            <Select label="周期单位" name="frequency" defaultValue={row.frequency ?? 'monthly'} options={choices(units)} />
            <Input label="提前生成天数" type="number" name="lead_time_days" required min={0} max={90} defaultValue={row.lead_time_days ?? 0} />
            <label className="inline-flex items-center gap-2 self-end py-2"><input className="size-4 accent-teal-700" type="checkbox" name="is_active" defaultChecked={row.is_active ?? true} />启用计划</label>
        </> : <Input label="计划执行时间" type="datetime-local" step="1" name="scheduled_at" required defaultValue={row.scheduled_at ?? ''} />}
    </>;
}

function Editor({ tab, row, options, complete, busy, error, onClose, run }) {
    function submit(event) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const body = {};
        for (const [key, value] of data.entries()) {
            const number = key.endsWith('_id') || ['interval_value', 'lead_time_days', 'actual_cost'].includes(key);
            body[key] = value.trim() === '' ? null : number ? Number(value) : value.trim();
        }
        if (complete) {
            if (!body.next_service_at) delete body.next_service_at;
            const completePath = `${MES_API}/maintenance/events/${row.id}/complete`;
            run(() => api(completePath, { method: 'POST', body }), '已登记完工。');
        } else {
            if (tab === 'schedules') body.is_active = data.has('is_active');
            // Keep an open editor from undoing a concurrent calibration or schedule advance.
            if (row.id) {
                for (const key of Object.keys(body)) {
                    const saved = row[key] ?? null;
                    if (saved === body[key] || (['next_due_at', 'scheduled_at'].includes(key) && saved === `${body[key]}:00`)) {
                        delete body[key];
                    }
                }
                if (!Object.keys(body).length) return onClose();
            }
            run(() => save(tab, row, body), `${names[tab]}已保存。`);
        }
    }

    return <AnimatedModal open size="lg" title={complete ? '完工登记' : `${row.id ? '编辑' : '新建'}${names[tab]}`} onClose={onClose}>
        <form className="mes-stack" onSubmit={submit}>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <fieldset className="grid gap-3 sm:grid-cols-2" disabled={busy}>
                {complete ? <>
                    <strong className="sm:col-span-2">{row.title} · {targets(row)}</strong>
                    <label className="mes-field sm:col-span-2">处理说明
                        <textarea className="mes-input" name="resolution_notes" maxLength={2000} rows={3} />
                    </label>
                    <Input label="实际费用" hint={row.currency} type="number" name="actual_cost" min={0} max="9999999999.99" step="0.01" />
                    {row.tool_id && <Input label="下次校准日期" name="next_service_at" type="date" hint="留空保留原日期" />}
                </> : <>
                    {tab === 'tools' ? <ToolFields row={row} options={options} />
                        : <WorkFields row={row} options={options} schedule={tab === 'schedules'} />}
                    <label className="mes-field sm:col-span-2">说明
                        <textarea className="mes-input" name="description" maxLength={2000} rows={3} defaultValue={row.description ?? ''} />
                    </label>
                </>}
            </fieldset>
            <div className="mes-dialog-actions">
                <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy}>{complete ? '确认完工' : '保存'}</Button>
            </div>
        </form>
    </AnimatedModal>;
}

const targetColumn = { key: 'target', label: '维保对象', value: targets };
const ownerColumn = { key: 'assigned_to_name', label: '负责人', value: (row) => row.assigned_to_name ?? '待分配' };
const kindColumn = { key: 'event_type', label: '维保类型', value: (row) => kinds[row.event_type] };
function stateColumn(key, label, labels) {
    return { key, label, value: (row) => labels[row[key]],
        render: (row) => <Badge tone={tones[row[key]]}>{labels[row[key]]}</Badge> };
}

const columns = {
    tools: [
        { key: 'code', label: '编码' }, { key: 'name', label: '名称' }, { key: 'workstation_type_name', label: '工位类型' },
        stateColumn('status', '状态', toolStates),
        { key: 'next_service_at', label: '下次校准/保养' },
        { key: 'calibration_status', label: '校准状态',
            value: (row) => row.status === 'retired' ? '无需校准' : calibration[row.calibration_status],
            render: (row) => row.status === 'retired' ? <Badge>无需校准</Badge>
                : <Badge tone={tones[row.calibration_status]}>{calibration[row.calibration_status]}</Badge> },
    ],
    schedules: [
        { key: 'name', label: '计划名称' }, targetColumn, kindColumn,
        { key: 'frequency', label: '周期', value: (row) => `每 ${row.interval_value} ${units[row.frequency]}` },
        { key: 'next_due_at', label: '下次到期时间', value: (row) => dateTime(row.next_due_at) },
        ownerColumn, { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
    ],
    events: [
        { key: 'title', label: '工单标题' }, targetColumn, kindColumn,
        { key: 'scheduled_at', label: '计划执行时间', value: (row) => dateTime(row.scheduled_at) },
        ownerColumn, stateColumn('status', '状态', eventStates),
        { key: 'resolution_notes', label: '处理说明' },
        { key: 'actual_cost', label: '实际费用', render: (row) => row.actual_cost == null ? '—'
            : row.currency ? `${row.actual_cost} ${row.currency}` : String(row.actual_cost) },
    ],
};

export default function MaintenancePage({ realtime }) {
    const { user } = useAuth();
    return <Maintenance key={`${user?.tenant_id}/${user?.id}`} realtime={realtime === undefined ? mesRealtime(user, 'maintenance') : realtime} />;
}

function Maintenance({ realtime }) {
    const id = useId();
    const [tab, setTab] = useState('tools');
    const [page, setPage] = useState(1);
    const [filter, setFilter] = useState('');
    const [query, setQuery] = useState('');
    const [dialog, setDialog] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const params = new URLSearchParams({ page: String(page) });
    if (tab === 'events' && filter) params.set('status', filter);
    if (query.trim()) params.set('q', query.trim());
    const options = usePolledResource(({ signal }) => api(`${MES_API}/maintenance/options`, { signal }), { intervalMs: 0 });
    const alerts = usePolledResource(({ signal }) => api(`${MES_API}/maintenance/calibration-alerts`, { signal }), { realtime, intervalMs: 60000 });
    const filtered = tab === 'tools' && Boolean(filter);
    const list = usePolledResource(({ signal }) => {
        if (tab === 'tools') return api(`${MES_API}/maintenance/tools?${params}`, { signal });
        if (tab === 'schedules') return api(`${MES_API}/maintenance/schedules?${params}`, { signal });
        return api(`${MES_API}/maintenance/events?${params}`, { signal });
    }, { realtime, enabled: !filtered, deps: [tab, params.toString()], intervalMs: 30000 });
    const config = options.data?.data ?? {};
    const counts = alerts.data?.data;
    const rows = filtered ? (counts?.alerts ?? []).filter((row) => row.calibration_status === filter
        && [row.code, row.name].some((text) => text?.toLowerCase().includes(query.trim().toLowerCase()))) : list.data?.data ?? [];
    const failure = options.error || alerts.error || list.error;
    const title = tabs.find((item) => item.value === tab).label;

    function select(value, status = '') {
        if (busy) return;
        if (value !== tab) setQuery('');
        setTab(value);
        setFilter(status);
        setPage(1);
        setNotice('');
        setError('');
    }

    function open(action, row = {}) {
        if (busy) return;
        setError('');
        setNotice('');
        setDialog(action ? { action, row } : null);
    }

    function refresh() {
        options.refresh();
        alerts.refresh();
        list.refresh();
    }

    async function run(write, success) {
        if (busy) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            const result = await write();
            setDialog(null);
            setNotice(success ?? `已生成 ${result.data.generated_count} 张维保工单。`);
            if (page > 1 && rows.length === 1 && dialog?.action === 'delete') setPage(page - 1);
            refresh();
        } catch (reason) {
            setError(failureText(reason));
        } finally {
            setBusy(false);
        }
    }

    function toggleSchedule(row) {
        const togglePath = `${MES_API}/maintenance/schedules/${row.id}/toggle-active`;
        run(() => api(togglePath, { method: 'POST' }), row.is_active ? '计划已停用。' : '计划已启用。');
    }

    function startEvent(row) {
        const startPath = `${MES_API}/maintenance/events/${row.id}/start`;
        run(() => api(startPath, { method: 'POST' }), '工单已开始执行。');
    }

    function generate() {
        run(() => api(`${MES_API}/maintenance/schedules/generate`, { method: 'POST' }));
    }

    function actions(row) {
        const pending = row.status === 'pending';
        const running = row.status === 'in_progress';
        return <div className="mes-button-row">
            {tab === 'schedules' && <Button variant="secondary" disabled={busy} onClick={() => toggleSchedule(row)}>{row.is_active ? '停用' : '启用'}</Button>}
            {tab === 'events' && <>
                {pending && <Button disabled={busy} onClick={() => startEvent(row)}>开始执行</Button>}
                {running && <Button disabled={busy} onClick={() => open('complete', row)}>完工登记</Button>}
                {(pending || running) && <Button variant="secondary" disabled={busy} onClick={() => open('cancel', row)}>取消工单</Button>}
            </>}
            {(tab !== 'events' || pending) && <Button variant="secondary" disabled={busy} onClick={() => open('edit', row)}>编辑</Button>}
            {!running && <Button variant="danger" disabled={busy} onClick={() => open('delete', row)}>删除</Button>}
        </div>;
    }

    function rowMenu(row) {
        const pending = row.status === 'pending';
        const running = row.status === 'in_progress';
        return [
            { label: row.code ? `${row.code} · ${row.name}` : (row.name ?? row.title) },
            tab === 'schedules' && { t: row.is_active ? '停用计划' : '启用计划', Icon: Power, disabled: busy, onClick: () => toggleSchedule(row) },
            tab === 'events' && pending && { t: '开始执行', Icon: Play, disabled: busy, onClick: () => startEvent(row) },
            tab === 'events' && running && { t: '完工登记', Icon: CheckCircle2, disabled: busy, onClick: () => open('complete', row) },
            (tab !== 'events' || pending) && { t: '编辑', Icon: Pencil, r: '双击', disabled: busy, onClick: () => open('edit', row) },
            tab === 'events' && (pending || running) && '-',
            tab === 'events' && (pending || running) && { t: '取消工单', Icon: CircleSlash, danger: true, disabled: busy, onClick: () => open('cancel', row) },
            !running && '-',
            !running && { t: '删除', Icon: Trash2, danger: true, disabled: busy, onClick: () => open('delete', row) },
        ].filter(Boolean);
    }

    useWorkbenchCommands([
        config.can_manage && { id: 'maintenance:create', group: '工装与维保', title: `新建${names[tab]}`, icon: Plus, shortcut: 'n',
            disabled: busy, run: () => open('edit') },
        config.can_manage && tab === 'schedules' && { id: 'maintenance:generate', group: '工装与维保', title: '立即生成到期工单', icon: CalendarClock,
            shortcut: 'g', disabled: busy, run: generate },
        counts && { id: 'maintenance:overdue', group: '工装与维保', title: `查看已超期工装（${counts.overdue_count} 台）`, icon: AlertTriangle,
            disabled: busy, run: () => select('tools', 'overdue') },
        counts && { id: 'maintenance:due-soon', group: '工装与维保', title: `查看 7 天内到期工装（${counts.due_soon_count} 台）`, icon: CalendarClock,
            disabled: busy, run: () => select('tools', 'due_soon') },
        { id: 'maintenance:refresh', group: '工装与维保', title: '刷新维保数据', icon: RefreshCw, shortcut: 'r', disabled: busy, run: refresh },
    ]);

    const tableColumns = config.can_manage ? [...columns[tab], { key: 'actions', label: '操作', sortable: false, render: actions }] : columns[tab];
    const cancel = dialog?.action === 'cancel';
    const cancelPath = cancel ? `${MES_API}/maintenance/events/${dialog.row.id}/cancel` : null;
    const loading = filtered ? alerts.loading : list.loading;
    const total = filtered ? rows.length : list.data?.meta?.total ?? rows.length;
    const searching = Boolean(query.trim()) || (tab === 'events' && Boolean(filter));
    const live = busy ? { state: 'busy', label: '正在保存…' }
        : failure ? { state: 'error', label: '读取失败' }
            : loading ? { state: 'busy', label: '正在同步…' } : { state: 'ok', label: '已同步' };
    const views = tabs.map((item) => item.value === 'tools' && counts?.overdue_count
        ? { ...item, title: `${counts.overdue_count} 台工装校准已超期` } : item);

    return <Workbench
        icon={Wrench}
        tone="amber"
        title="工装与维保"
        subtitle={config.can_manage === false ? '只读 · 工装台账、校准计划与维保工单' : '工装台账、校准计划与维保工单'}
        views={views}
        view={tab}
        onViewChange={(value) => select(value)}
        viewsId={id}
        viewsLabel="维保模块"
        live={live}
        actions={<Button variant="secondary" onClick={refresh} disabled={busy} title="刷新（R）"><RefreshCw size={14} aria-hidden="true" />刷新</Button>}
        banners={(failure || counts || notice || (error && !dialog)) ? <>
            {failure && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={refresh}>重试</Button>}>{failureText(failure)}</InlineAlert>}
            {counts && <InlineAlert title="计量与校准到期提醒" tone={counts.overdue_count || counts.due_soon_count ? 'warning' : 'ok'}>
                <div className="mt-1 flex flex-wrap items-center gap-2">
                    <button type="button" className="ws-chip" aria-pressed={filtered && filter === 'overdue'} onClick={() => select('tools', 'overdue')}>已超期 {counts.overdue_count} 台</button>
                    <button type="button" className="ws-chip" aria-pressed={filtered && filter === 'due_soon'} onClick={() => select('tools', 'due_soon')}>7 天内到期 {counts.due_soon_count} 台</button>
                    {filtered && <Button variant="ghost" onClick={() => select('tools')}>查看全部工装</Button>}
                </div>
            </InlineAlert>}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            {error && !dialog && <InlineAlert tone="danger">{error}</InlineAlert>}
        </> : null}
    >
        <Card title={filtered ? `${title} · ${calibration[filter]}` : title}
            actions={config.can_manage && <div className="mes-button-row">
                {tab === 'schedules' && <Button variant="secondary" disabled={busy} onClick={generate} title="立即生成到期工单（G）">
                    <CalendarClock size={14} aria-hidden="true" />立即生成到期工单
                </Button>}
                <Button disabled={busy} onClick={() => open('edit')} title={`新建${names[tab]}（N）`}><Plus size={15} aria-hidden="true" />新建{names[tab]}</Button>
            </div>}>
            <div className="mes-stack">
                <div className="ws-toolbar" role="search" aria-label={'筛选' + title}>
                    <div className="min-w-56 flex-1 sm:max-w-md">
                        <Input label={'搜索' + title} type="search" name="q" maxLength={120} value={query} disabled={busy}
                            placeholder={{ tools: '输入编码或名称', schedules: '输入计划名称', events: '输入工单标题' }[tab]}
                            onChange={(event) => { setQuery(event.target.value); setPage(1); }} />
                    </div>
                    {tab === 'events' && <div className="min-w-44">
                        <Select label="工单状态" disabled={busy} value={filter} onChange={(event) => select(tab, event.target.value)}
                            options={[{ value: '', label: '全部状态' }, ...choices(eventStates)]} />
                    </div>}
                    <span className="mes-muted ml-auto self-center text-sm" role="status">{loading && !rows.length ? '正在加载…' : `共 ${total} 条${names[tab]}`}</span>
                </div>
                <DataTable key={tab} label={title} columns={tableColumns} rows={rows} searchable={false}
                    loading={!rows.length && loading}
                    rowMenu={config.can_manage ? rowMenu : undefined}
                    onRowOpen={config.can_manage ? (row) => { if (!busy && (tab !== 'events' || row.status === 'pending')) open('edit', row); } : undefined}
                    emptyTitle={filtered ? `没有${calibration[filter]}的工装` : searching ? `没有符合条件的${names[tab]}` : `暂无${names[tab]}`}
                    emptyDescription={filtered ? '可点击「查看全部工装」回到完整台账。'
                        : searching ? '调整搜索关键词或状态筛选后再试。'
                            : config.can_manage ? `点击「新建${names[tab]}」开始登记。` : '当前没有可查看的记录。'} />
                {!filtered && <Pagination meta={list.data?.meta} onChange={setPage} />}
            </div>
        </Card>
        {dialog && config.can_manage && (cancel || dialog.action === 'delete'
            ? <ConfirmDialog open destructive title={cancel ? '取消工单' : `删除${names[tab]}`} busy={busy}
                confirmLabel={cancel ? '确认取消' : '确认删除'} onCancel={() => open(null)}
                onConfirm={() => cancel ? run(
                    () => api(cancelPath, { method: 'POST' }), '工单已取消。',
                ) : run(() => remove(tab, dialog.row), `${names[tab]}已删除。`)}>
                <p>确定{cancel ? '取消工单' : '删除'}「{dialog.row.name ?? dialog.row.title}」吗？</p>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </ConfirmDialog>
            : <Editor tab={tab} row={dialog.row} options={config} complete={dialog.action === 'complete'}
                busy={busy} error={error} onClose={() => open(null)} run={run} />)}
    </Workbench>;
}
