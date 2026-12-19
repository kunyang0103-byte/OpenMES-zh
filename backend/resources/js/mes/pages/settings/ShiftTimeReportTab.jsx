import React, { useId, useImperativeHandle, useRef, useState } from 'react';
import { Check, Clock3, Download, FilePenLine, Filter, RefreshCw, X } from 'lucide-react';
import { WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { validationMessage } from './CapabilitiesSettings.jsx';

const endpoint = `${MES_API}/reports/shift-time`;
const recordedLabel = '记录工时（扫码人）';
const adjustedLabel = '折算班组人时（× 定编系数）';
const hours = (value) => `${Number(value ?? 0).toFixed(2)} h`;
const localTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const shiftColumns = [
    { key: 'name', label: '班次', value: (row) => row.shift.name },
    { key: 'start', label: '开班', value: (row) => localTime(row.shift.start) },
    { key: 'end', label: '收班', value: (row) => localTime(row.shift.end) },
    { key: 'recorded_man_hours', label: recordedLabel, numeric: true, render: (row) => hours(row.recorded_man_hours) },
    { key: 'crew_multiplier', label: '定编系数', numeric: true, render: (row) => Number(row.crew_multiplier ?? 1).toFixed(3) },
    { key: 'crew_adjusted_man_hours', label: adjustedLabel, numeric: true, render: (row) => hours(row.crew_adjusted_man_hours) },
    { key: 'completed_units', label: '完工数量', numeric: true }, { key: 'pending', label: '待处理', numeric: true },
];
const segmentColumns = [
    { key: 'id', label: '工时段 ID', numeric: true }, { key: 'pass_id', label: '工序执行记录 ID', numeric: true },
    { key: 'order_no', label: '工单', render: (row) => <span className="mes-mono">{row.order_no}</span> },
    { key: 'serial_no', label: '序列号', value: (row) => row.serial_no ?? row.psn, render: (row) => <span className="mes-mono">{row.serial_no ?? row.psn}</span> },
    { key: 'step', label: '工序', numeric: true, value: (row) => row.step_no ?? row.step },
    { key: 'workstation_code', label: '工位' },
    { key: 'user_name', label: '扫码人', value: (row) => row.user_id == null ? '设备时段' : row.user_name ?? '—' },
    { key: 'started_at', label: '开始', value: (row) => localTime(row.started_at) }, { key: 'ended_at', label: '结束', value: (row) => localTime(row.ended_at) },
];

const emptyCorrection = { serial: '', pass_id: '', segment_id: '', user_id: '', kind: 'person', started_at: '', ended_at: '', reason: '' };

function localMinute(value) {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}

function CorrectionForm({ ref, onSaved, canReview, busy, setBusy }) {
    const [fields, setFields] = useState(emptyCorrection);
    const [notice, setNotice] = useState(null);
    const reasonId = useId();
    const reason = useRef(null);
    const field = (name) => ({ name, value: fields[name], onChange: (event) => setFields({ ...fields, [name]: event.target.value }) });

    useImperativeHandle(ref, () => ({
        prefill(row) {
            setNotice(null);
            setFields({
                serial: row.serial_no ?? row.psn ?? '', pass_id: String(row.pass_id ?? ''), segment_id: String(row.id ?? ''),
                user_id: row.user_id != null ? String(row.user_id) : '', kind: row.user_id != null ? 'person' : 'equipment',
                started_at: localMinute(row.started_at), ended_at: localMinute(row.ended_at), reason: '',
            });
            reason.current.form.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
            reason.current.focus({ preventScroll: true });
        },
    }), []);

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        const startedAt = new Date(fields.started_at);
        const endedAt = new Date(fields.ended_at);
        if (!(endedAt > startedAt)) { setNotice({ tone: 'danger', text: '结束时间须晚于开始时间。' }); return; }
        const body = {
            serial: fields.serial.trim(), pass_id: Number(fields.pass_id), kind: fields.kind,
            started_at: startedAt.toISOString(), ended_at: endedAt.toISOString(), reason: fields.reason.trim(),
        };
        if (!body.serial || !body.reason) { setNotice({ tone: 'danger', text: '请填写序列号和补正原因。' }); return; }
        if (fields.segment_id) body.segment_id = Number(fields.segment_id);
        if (fields.kind === 'person' && canReview && fields.user_id) body.user_id = Number(fields.user_id);
        setBusy(true);
        setNotice(null);
        try {
            await api(`${endpoint}/corrections`, { method: 'POST', body });
            setFields(emptyCorrection);
            setNotice({ tone: 'ok', text: '工时补正已提交，等待其他主管审批。' });
            onSaved();
        } catch (error) { setNotice({ tone: 'danger', text: validationMessage(error) }); }
        finally { setBusy(false); }
    }

    return <Card title="提交工时补正">
        <form onSubmit={submit} className="grid gap-3">
            <fieldset disabled={busy} className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,13rem),1fr))] gap-3">
                <Input label="整机序列号" autoComplete="off" required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} {...field('serial')} />
                <Input label="工序执行记录 ID" {...field('pass_id')} type="number" min="1" required />
                <Select label="工时类别" {...field('kind')}>
                    <option value="person">人员工时</option><option value="equipment">设备时段</option>
                </Select>
                <Input label="原工时段 ID（选填）" {...field('segment_id')} type="number" min="1" />
                {fields.kind === 'person' && canReview && <Input label="扫码人 ID（选填）" {...field('user_id')} type="number" min="1" />}
                <Input label="补正开始时间" {...field('started_at')} type="datetime-local" required />
                <Input label="补正结束时间" {...field('ended_at')} type="datetime-local" required />
                <div className="mes-field col-span-full"><label htmlFor={reasonId}>补正原因</label><textarea ref={reason} id={reasonId} {...field('reason')} className="mes-input" rows={2} maxLength={1000} required /></div>
            </fieldset>
            {notice && <InlineAlert tone={notice.tone}>{notice.text}</InlineAlert>}
            <div className="mes-button-row">
                <Button type="submit" disabled={busy}><FilePenLine size={15} aria-hidden="true" />{busy ? '正在提交…' : '提交补正'}</Button>
                <Button variant="secondary" disabled={busy} onClick={() => { setFields(emptyCorrection); setNotice(null); }}>重置表单</Button>
            </div>
        </form>
    </Card>;
}

function PendingCorrections({ rows, user, canReview, refresh }) {
    const [review, setReview] = useState(null);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const noteId = useId();
    const rejecting = review?.decision === 'reject';
    const reviewable = (row) => canReview && ![row.requested_by, row.user_id].some((id) => String(id) === String(user?.id));
    const rowMenu = (row) => [
        { label: `补正单 #${row.id}` },
        ...(reviewable(row) ? [
            { t: '审核通过', Icon: Check, onClick: () => openReview(row, 'approve') },
            { t: '驳回', Icon: X, danger: true, onClick: () => openReview(row, 'reject') },
        ] : [{ t: '待其他主管审批', disabled: true, onClick: () => {} }]),
    ];
    function openReview(row, decision) {
        setError('');
        setNote('');
        setReview({ ...row, decision });
    }
    const columns = [
        { key: 'id', label: '补正单号', numeric: true }, { key: 'requested_by_name', label: '申请人' },
        { key: 'work_order_no', label: '工单' }, { key: 'serial_no', label: '序列号' }, { key: 'workstation_code', label: '工位' },
        { key: 'user_name', label: '扫码人', value: (row) => row.user_id == null ? '设备时段' : row.user_name ?? '—' }, { key: 'reason', label: '申请原因' },
        { key: 'started_at', label: '开始', value: (row) => localTime(row.started_at) }, { key: 'ended_at', label: '结束', value: (row) => localTime(row.ended_at) },
        { key: 'review', label: '审批', sortable: false, render: (row) => {
            return reviewable(row) ? <div className="mes-button-row">
                <Button variant="secondary" onClick={() => openReview(row, 'approve')}>审核通过</Button>
                <Button variant="danger" onClick={() => openReview(row, 'reject')}>驳回</Button>
            </div> : <Badge tone="warning">待其他主管审批</Badge>;
        } },
    ];

    async function decide() {
        if (!review || busy) return;
        if (rejecting && !note.trim()) { setError('请填写驳回原因。'); return; }
        setBusy(true);
        setError('');
        try {
            const body = note.trim() ? { note: note.trim() } : {};
            if (rejecting) await api(`${endpoint}/corrections/${review.id}/reject`, { method: 'POST', body });
            else await api(`${endpoint}/corrections/${review.id}/approve`, { method: 'POST', body });
            setReview(null);
            refresh();
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); }
    }

    return <Card title="待审批工时补正">
        <DataTable label="待审批工时补正" columns={columns} rows={rows} searchable={false} rowMenu={rowMenu}
            emptyTitle="暂无待审批补正" emptyDescription="操作员或主管提交的工时补正会在这里等待独立审批。" />
        <ConfirmDialog open={Boolean(review)} title={rejecting ? '驳回工时补正' : '确认工时补正'} onCancel={() => setReview(null)}
            onConfirm={decide} busy={busy} destructive={rejecting} confirmLabel={rejecting ? '确认驳回' : '通过补正'}>
            <div className="grid gap-3">
                <p>补正单 #{review?.id} · {review?.reason}</p>
                <div className="mes-field"><label htmlFor={noteId}>{rejecting ? '驳回原因' : '审批备注（选填）'}</label><textarea required={rejecting} className="mes-input" id={noteId} maxLength={1000} rows={2} value={note} onChange={(event) => setNote(event.target.value)} disabled={busy} /></div>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </div>
        </ConfirmDialog>
    </Card>;
}

export default function ShiftTimeReportTab() {
    const { user, can } = useAuth();
    return <ShiftTimeReport key={`${user?.tenant_id}:${user?.id}`} user={user} can={can} />;
}

function ShiftTimeReport({ user, can }) {
    const [date, setDate] = useState('');
    const [selectedLine, setSelectedLine] = useState('');
    const [shift, setShift] = useState('');
    const [shiftInput, setShiftInput] = useState('');
    const shiftId = useId();
    const board = usePolledResource(async ({ signal }) => (await api(`${MES_API}/wallboard`, { signal, cache: 'no-store' })).data,
        { deps: [user?.id, user?.tenant_id], enabled: Boolean(user?.id), intervalMs: 0 });
    const lines = board.data?.lines?.map((row) => row.line) ?? user?.assigned_lines ?? [];
    const lineId = selectedLine || lines[0]?.id || '';
    const businessDate = date || board.data?.business_date || '';
    const query = new URLSearchParams({ line_id: lineId, business_date: businessDate });
    if (shift) query.set('shift', shift);
    const canQuery = Boolean(lineId && businessDate);
    const report = usePolledResource(async ({ signal }) => {
        return (await api(`${endpoint}?${query}`, { signal, cache: 'no-store' })).data;
    }, { deps: [user?.id, user?.tenant_id, lineId, businessDate, shift], enabled: canQuery, intervalMs: 0 });
    const data = report.data;
    const canReview = can('execution.supervise');
    const canCorrect = Boolean(lineId && (canReview || can('execution.operate')));
    const correction = useRef(null);
    const [submitting, setSubmitting] = useState(false);
    const correctable = (row) => canCorrect && (canReview || row.user_id == null || String(row.user_id) === String(user.id));
    const prefill = (row) => { if (!submitting) correction.current?.prefill(row); };
    useWorkbenchCommands([
        { id: 'settings:shift-time:refresh', group: '班报与工时补正', title: '刷新班报', icon: RefreshCw, shortcut: 'r',
            disabled: !canQuery, run: report.refresh },
    ]);
    const columns = canCorrect ? [...segmentColumns, {
        key: 'correct', label: '操作', sortable: false, render: (row) =>
            correctable(row)
                ? <Button variant="secondary" disabled={submitting} onClick={() => correction.current.prefill(row)}>发起补正</Button>
                : '—',
    }] : segmentColumns;
    const shiftOptions = [...new Set(['白班', '夜班', ...(board.data?.lines ?? []).map((row) => row.shift?.name), ...(data?.shifts ?? []).map((row) => row.shift.name)].filter(Boolean))];
    const segments = data?.shifts?.flatMap((row) => row.segments ?? []) ?? [];

    return <div className="mes-stack">
        <Card title="班报与工时补正">
            <form className="flex flex-wrap items-end gap-3" onSubmit={(event) => { event.preventDefault(); setShift(shiftInput.trim()); }}>
                <Select label="产线" value={lineId} onChange={(event) => setSelectedLine(event.target.value)}>
                    {!lines.length && <option value="">暂无可用产线</option>}
                    {lines.map(({ id, code, name }) => <option key={id} value={id}>{code} · {name}</option>)}
                </Select>
                <Input label="生产日期" type="date" value={businessDate} onChange={(event) => setDate(event.target.value)} />
                <Input label="班次" list={shiftId} maxLength={64} placeholder="全部班次" value={shiftInput} onChange={(event) => setShiftInput(event.target.value)} />
                <datalist id={shiftId}>{shiftOptions.map((name) => <option key={name} value={name} />)}</datalist>
                <Button type="submit" variant="secondary"><Filter size={14} aria-hidden="true" />应用班次</Button>
                <Button variant="secondary" title="刷新班报（R）" disabled={!canQuery} onClick={report.refresh}>
                    <RefreshCw size={14} aria-hidden="true" />刷新班报</Button>
                {['xlsx', 'csv'].map((format) => <a key={format} className="mes-button mes-button--secondary aria-disabled:opacity-50"
                    download aria-disabled={!canQuery} href={canQuery ? `${endpoint}/export?${query}&format=${format}` : undefined}>
                    <Download size={14} aria-hidden="true" />{format === 'xlsx' ? '导出 Excel' : '导出 CSV'}
                </a>)}
            </form>
        </Card>
        {board.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={board.refresh}>重试</Button>}>{validationMessage(board.error)}</InlineAlert>}
        {report.error && <InlineAlert tone="danger">{validationMessage(report.error)}</InlineAlert>}
        {(report.loading || board.loading) && !data && <p role="status">正在读取班报…</p>}
        {data && <>
            <div className="ws-stat-grid tabular-nums">
                <WorkbenchStat label={recordedLabel} value={hours(data.recorded_man_hours)} hint="按扫码人实际记录的工时段累计" />
                <WorkbenchStat label={adjustedLabel} value={hours(data.crew_adjusted_man_hours)} tone="ok" hint="记录工时乘以班组定编系数" />
            </div>
            <Card title={`${data.line?.name ?? '产线'}班次汇总`}><DataTable label="班次汇总" columns={shiftColumns} rows={data.shifts ?? []} searchable={false} rowKey={({ shift: row }) => row.start} /></Card>
            {segments.length > 0 && <Card title="扫码工时段" actions={<Clock3 size={16} aria-hidden="true" />}><DataTable label="扫码工时段" columns={columns} rows={segments}
                rowMenu={canCorrect ? (row) => [{ label: `工时段 #${row.id}` },
                    { t: '发起补正', Icon: FilePenLine, r: '双击', disabled: submitting || !correctable(row), onClick: () => prefill(row) }] : undefined}
                onRowOpen={canCorrect ? (row) => { if (correctable(row)) prefill(row); } : undefined} /></Card>}
            <PendingCorrections rows={data.pending_corrections ?? []} user={user} canReview={canReview} refresh={report.refresh} />
        </>}
        {canCorrect && <CorrectionForm ref={correction} onSaved={report.refresh} canReview={canReview} busy={submitting} setBusy={setSubmitting} />}
    </div>;
}
