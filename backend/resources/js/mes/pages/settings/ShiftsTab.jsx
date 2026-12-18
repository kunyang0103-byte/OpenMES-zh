import React, { useId, useState } from 'react';
import { Pencil, Plus, Power, RefreshCw, Search, Trash2 } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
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

const endpoint = `${MES_API}/settings/shifts`;
const days = [1, 2, 3, 4, 5, 6, 7];
const weekday = (day) => `周${'一二三四五六日'[day - 1]}`;
const lineChoice = (line) => ({ value: String(line.id), label: `${line.code} · ${line.name}` });
const message = (text, fallback) => /\p{Script=Han}/u.test(text ?? '') ? text : fallback;

function actionError(error, fallback) {
    const [first] = Object.values(error.details?.errors ?? {}).flat();
    return message(first ?? error.message, fallback);
}

function ShiftEditor({ shift, lineId, lines, canManageGlobal, onClose, onSaved }) {
    const [draft, setDraft] = useState(() => ({
        name: shift?.name ?? '',
        code: shift?.code ?? '',
        line_id: String(shift ? shift.line_id ?? '' : lineId),
        start_time: shift?.start_time ?? '08:00',
        end_time: shift?.end_time ?? '20:00',
        days_of_week: shift?.days_of_week ?? days,
        sort_order: String(shift?.sort_order ?? 0),
        is_active: shift?.is_active ?? true,
    }));
    const [failure, setFailure] = useState(null);
    const [busy, setBusy] = useState(false);
    const lineField = useId();
    const daysField = useId();
    const errors = failure?.details?.errors ?? {};
    function errorFor(field) {
        const key = Object.keys(errors).find((name) => name === field || name.startsWith(`${field}.`));
        return key ? message(errors[key][0], '请检查此字段。') : undefined;
    }

    const choices = lines.map(lineChoice);
    if (shift?.line && !lines.some((line) => line.id === shift.line_id)) {
        choices.push({ value: String(shift.line_id), label: `${shift.line.name}（已停用）` });
    }
    choices.unshift({ value: '', label: canManageGlobal ? '全厂通用' : '请选择产线', disabled: !canManageGlobal });

    function update(key, value) {
        setDraft((current) => ({ ...current, [key]: value }));
    }

    function toggleDay(day) {
        const selected = draft.days_of_week;
        update('days_of_week', selected.includes(day) ? selected.filter((value) => value !== day) : [...selected, day].sort());
    }

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        if (draft.start_time && draft.start_time === draft.end_time) {
            setFailure({ message: '开始时间和结束时间不能相同。' });
            return;
        }
        if (draft.sort_order && (!Number.isInteger(Number(draft.sort_order)) || Number(draft.sort_order) < 0 || Number(draft.sort_order) > 32767)) {
            setFailure({ message: '排序号必须为 0 至 32767 的整数。' });
            return;
        }
        const fields = {
            ...draft,
            name: draft.name.trim(),
            code: draft.code.trim(),
            line_id: draft.line_id ? Number(draft.line_id) : null,
            sort_order: draft.sort_order === '' ? null : Number(draft.sort_order),
        };
        const body = shift ? Object.fromEntries(Object.entries(fields).filter(([key, value]) => (
            key === 'days_of_week' ? value.join() !== shift.days_of_week.join() : value !== shift[key]
        ))) : fields;
        if (shift && !Object.keys(body).length) {
            onClose();
            return;
        }
        setBusy(true);
        setFailure(null);
        try {
            await api(shift ? `${endpoint}/${shift.id}` : endpoint, { method: shift ? 'PATCH' : 'POST', body });
            onSaved(shift ? '班次已更新。' : '班次已创建。');
        } catch (error) {
            setFailure(error);
        } finally {
            setBusy(false);
        }
    }

    return <AnimatedModal open size="lg" title={shift ? '编辑班次' : '新建班次'} onClose={() => { if (!busy) onClose(); }}>
        <form className="mes-stack" noValidate onSubmit={save}>
            {failure && <InlineAlert tone="danger">{errorFor('_') ?? message(failure.message, '保存失败，请检查班次设置。')}</InlineAlert>}
            <fieldset disabled={busy} className="mes-stack">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input label="班次名称" value={draft.name} required maxLength={50} placeholder="如白班、夜班"
                        onChange={(event) => update('name', event.target.value)} error={errorFor('name')} />
                    <Input label="班次编码" value={draft.code} required maxLength={10} placeholder="如 DAY、NIGHT"
                        onChange={(event) => update('code', event.target.value)} error={errorFor('code')} />
                </div>
                <Select label="适用产线" id={lineField} value={draft.line_id} options={choices} required={!canManageGlobal}
                    aria-invalid={Boolean(errorFor('line_id'))} aria-describedby={errorFor('line_id') ? `${lineField}-error` : undefined}
                    onChange={(event) => update('line_id', event.target.value)} />
                {errorFor('line_id') && <span id={`${lineField}-error`} className="mes-field__error">{errorFor('line_id')}</span>}
                {!canManageGlobal && <span className="mes-muted">{choices.length === 1
                    ? '暂无可用产线，请先启用一条产线。' : '请选择本租户的产线，全厂通用班次仅可查看。'}</span>}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input label="开始时间" type="time" required value={draft.start_time}
                        onChange={(event) => update('start_time', event.target.value)} error={errorFor('start_time')} />
                    <Input label="结束时间" type="time" required value={draft.end_time}
                        onChange={(event) => update('end_time', event.target.value)} error={errorFor('end_time')} />
                </div>
                <span className="mes-muted">结束时间早于开始时间时，班次在次日结束。生效星期按开始时间计算。</span>
                <fieldset className="mes-stack" aria-describedby={errorFor('days_of_week') ? daysField : undefined}>
                    <legend>生效星期</legend>
                    <div className="mes-button-row">
                        {days.map((day) => <Button key={day} variant={draft.days_of_week.includes(day) ? 'primary' : 'secondary'}
                            aria-pressed={draft.days_of_week.includes(day)} onClick={() => toggleDay(day)}>{weekday(day)}</Button>)}
                        <Button variant="ghost" onClick={() => update('days_of_week', days.slice(0, 5))}>工作日</Button>
                        <Button variant="ghost" onClick={() => update('days_of_week', days)}>每天</Button>
                    </div>
                    {errorFor('days_of_week') && <span className="mes-field__error" id={daysField}>{errorFor('days_of_week')}</span>}
                </fieldset>
                <div className="grid items-center gap-3 sm:grid-cols-2">
                    <Input label="排序号" type="number" min={0} max={32767} value={draft.sort_order}
                        onChange={(event) => update('sort_order', event.target.value)} error={errorFor('sort_order')} />
                    <label className="mes-button-row">
                        <input type="checkbox" role="switch" checked={draft.is_active} onChange={(event) => update('is_active', event.target.checked)} />
                        启用班次
                    </label>
                </div>
                {errorFor('is_active') && <span className="mes-field__error">{errorFor('is_active')}</span>}
            </fieldset>
            <div className="mes-dialog-actions">
                <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy || (!canManageGlobal && !draft.line_id)}>{busy ? '保存中…' : '保存班次'}</Button>
            </div>
        </form>
    </AnimatedModal>;
}

export default function ShiftsTab() {
    const { user } = useAuth();
    return <ShiftSettings key={`${user?.tenant_id}/${user?.id}`} />;
}

function ShiftSettings() {
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');
    const [line, setLine] = useState('');
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [editor, setEditor] = useState(null);
    const [pendingDelete, setPendingDelete] = useState(null);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');
    const [failure, setFailure] = useState('');
    const params = new URLSearchParams({ page: String(page), per_page: '25' });
    if (query) params.set('q', query);
    if (line === 'global') params.set('scope', 'global');
    else if (line) params.set('line_id', line);
    if (status) params.set('is_active', status);

    const list = usePolledResource(({ signal }) => api(`${endpoint}?${params}`, { signal }), {
        deps: [params.toString()], intervalMs: 0,
    });
    const { data: rows = [], meta } = list.data ?? {};
    const lines = meta?.lines ?? [];
    const canManage = Boolean(meta?.can_manage);

    function clearFeedback() {
        setNotice('');
        setFailure('');
    }

    function saved(text) {
        setEditor(null);
        setPendingDelete(null);
        setNotice(text);
        list.refresh();
    }

    async function changeState(row, remove = false) {
        if (busy) return;
        clearFeedback();
        setBusy(true);
        try {
            const path = `${endpoint}/${row.id}`;
            if (remove) await api(path, { method: 'DELETE' });
            else await api(`${path}/toggle-active`, { method: 'POST' });
            const text = remove ? '班次已删除。' : row.is_active ? '班次已停用。' : '班次已启用。';
            if ((remove || status) && rows.length === 1 && page > 1) {
                setPendingDelete(null);
                setNotice(text);
                setPage(page - 1);
            } else saved(text);
        } catch (error) {
            setFailure(actionError(error, '操作失败，请刷新后重试。'));
        } finally {
            setBusy(false);
        }
    }

    const create = () => { clearFeedback(); setEditor({ lineId: line === 'global' ? '' : line }); };
    const edit = (row) => { clearFeedback(); setEditor({ shift: row }); };
    useWorkbenchCommands([
        canManage && { id: 'settings:shifts:create', group: '班次设置', title: '新建班次', icon: Plus, shortcut: 'n', disabled: busy, run: create },
        { id: 'settings:shifts:refresh', group: '班次设置', title: '刷新班次时段', icon: RefreshCw, shortcut: 'r', run: list.refresh },
    ]);
    const rowMenu = canManage ? (row) => row.editable ? [
        { label: `${row.code} · ${row.name}` },
        { t: '编辑', Icon: Pencil, r: '双击', disabled: busy, onClick: () => edit(row) },
        { t: row.is_active ? '停用' : '启用', Icon: Power, disabled: busy, onClick: () => changeState(row) },
        '-',
        { t: '删除', Icon: Trash2, danger: true, disabled: busy, onClick: () => { clearFeedback(); setPendingDelete(row); } },
    ] : [{ label: `${row.code} · ${row.name}（只读）` }] : undefined;

    const columns = [
        { key: 'code', label: '编码', render: (row) => <span className="mes-mono">{row.code}</span> },
        { key: 'name', label: '名称' },
        { key: 'line', label: '适用产线', value: (row) => row.line?.name ?? (row.line_id ? '产线不可用' : '全厂通用') },
        { key: 'start_time', label: '时段', render: (row) => <span className="whitespace-nowrap tabular-nums">
            {row.start_time} - {row.end_time} {row.is_overnight && <Badge tone="info">次日</Badge>}
        </span> },
        { key: 'days_of_week', label: '生效星期', sortable: false, render: (row) => <div className="flex flex-wrap gap-1">
            {row.days_of_week.map((day) => <Badge key={day}>{weekday(day)}</Badge>)}
        </div> },
        { key: 'sort_order', label: '排序', numeric: true },
        { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
    ];
    if (canManage) columns.push({
        key: 'actions', label: '操作', sortable: false, render: (row) => row.editable ? <div className="flex gap-1">
            <Button variant="secondary" disabled={busy} onClick={() => edit(row)}>编辑</Button>
            <Button variant="secondary" disabled={busy} onClick={() => changeState(row)}>{row.is_active ? '停用' : '启用'}</Button>
            <Button variant="ghost" disabled={busy} onClick={() => { clearFeedback(); setPendingDelete(row); }}>删除</Button>
        </div> : <Badge>只读</Badge>,
    });

    return <div className="mes-stack">
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        {failure && !pendingDelete && <InlineAlert tone="danger">{failure}</InlineAlert>}
        <Card title="班次时段" actions={canManage && <Button disabled={busy} title="新建班次（N）" onClick={create}>
            <Plus size={15} aria-hidden="true" />新建班次</Button>}>
            <div className="mes-stack">
                <div className="flex flex-wrap items-end gap-2">
                    <form className="flex items-end gap-2" onSubmit={(event) => { event.preventDefault(); setQuery(search.trim()); setPage(1); }}>
                        <Input type="search" aria-label="搜索班次" placeholder="搜索班次名称或编码" value={search} maxLength={120}
                            onChange={(event) => setSearch(event.target.value)} />
                        <Button type="submit" variant="secondary"><Search size={14} aria-hidden="true" />搜索</Button>
                    </form>
                    <Select label="产线筛选" value={line} onChange={(event) => { setLine(event.target.value); setPage(1); }}
                        options={[{ value: '', label: '全部产线' }, { value: 'global', label: '全厂通用' }, ...lines.map(lineChoice)]} />
                    <Select label="状态筛选" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}
                        options={[{ value: '', label: '全部状态' }, { value: '1', label: '已启用' }, { value: '0', label: '已停用' }]} />
                    {(query || line || status) && <Button variant="ghost" onClick={() => {
                        setSearch(''); setQuery(''); setLine(''); setStatus(''); setPage(1);
                    }}>查看全部</Button>}
                </div>
                {list.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={list.refresh}>重试</Button>}>
                    {message(list.error.message, '班次加载失败，请重试。')}
                </InlineAlert>}
                <DataTable label="班次时段" columns={columns} rows={rows} loading={list.loading} searchable={false}
                    rowMenu={rowMenu} onRowOpen={canManage ? (row) => { if (row.editable && !busy) edit(row); } : undefined}
                    emptyDescription={query || line || status ? '调整筛选条件，或点击「查看全部」。'
                        : canManage ? '新建班次，定义产线的作业时段和生效星期。' : '请联系管理员配置班次。'} />
                <Pagination meta={meta} onChange={setPage} />
            </div>
        </Card>
        {editor && canManage && <ShiftEditor {...editor} lines={lines} canManageGlobal={meta.can_manage_global}
            onClose={() => setEditor(null)} onSaved={saved} />}
        <ConfirmDialog open={Boolean(pendingDelete)} title="删除班次" confirmLabel="确认删除" destructive busy={busy}
            onCancel={() => { setPendingDelete(null); clearFeedback(); }} onConfirm={() => changeState(pendingDelete, true)}>
            <p>确定删除班次「{pendingDelete?.name}」吗？关联的生产班次记录也会一并删除。</p>
            {failure && <InlineAlert tone="danger">{failure}</InlineAlert>}
        </ConfirmDialog>
    </div>;
}
