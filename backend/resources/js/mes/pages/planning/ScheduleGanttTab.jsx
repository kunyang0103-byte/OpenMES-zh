import React, { useState } from 'react';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';
import { AnimatedDrawer, AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';

const views = { daily: '日视图', weekly: '周视图', monthly: '月视图' };
const statuses = {
    PENDING: ['待接单', 'neutral'], ACCEPTED: ['待投产', 'info'], IN_PROGRESS: ['在制', 'teal'],
    BLOCKED: ['阻塞', 'danger'], PAUSED: ['暂停', 'warning'], CHANGE_HOLD: ['变更冻结', 'warning'],
};
const hour = 3600000;
const day = 24 * hour;
// Use the plant's wall clock for both the grid and datetime-local controls.
const clock = value => Date.parse(`${value.slice(0, 16)}Z`);
const stamp = time => new Date(time).toISOString().slice(0, 16);
export const displayPlantTime = value => value?.slice(0, 16).replace('T', ' ') || '未排定';
const errorText = error => Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;

function windowOf(order, fallback) {
    const start = order.planned_start_at || `${order.due_date || fallback}T08:00`;
    const end = order.planned_end_at || (order.end_date && `${order.end_date}T17:00`);
    return [clock(start), end && clock(end) > clock(start) ? clock(end) : clock(start) + 8 * hour];
}

function OrderLabel({ order }) {
    const [label, tone] = statuses[order.status] ?? ['待确认', 'neutral'];
    return <span className="mes-button-row">
        <strong>{order.order_no}</strong> {order.product_name || '未指定产品'} · {Number(order.planned_qty)} 台
        <Badge tone={tone}>{label}</Badge>
        {order.has_material_shortage && <Badge tone="danger">缺料</Badge>}
        {order.execution_release_id != null && <Badge tone="info">已锁版</Badge>}
    </span>;
}

function OrderEditor({ edit, lines, onClose, onSaved }) {
    const { order, resize } = edit;
    const locked = order.execution_release_id != null;
    const [form, setForm] = useState({
        line_id: edit.lineId ?? order.line_id ?? lines[0]?.id ?? '',
        planned_start_at: stamp(edit.start), planned_end_at: stamp(edit.end),
        priority: Math.max(1, Math.min(5, order.priority || 1)),
    });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);

    function field(key) {
        return { value: form[key], onChange: event => {
            setConflict(false);
            setError('');
            setForm({ ...form, [key]: event.target.value });
        } };
    }

    async function save(force) {
        if (busy) return;
        if (form.planned_end_at <= form.planned_start_at) {
            setError('结束时间必须晚于开始时间。');
            return;
        }
        setBusy(true);
        setError('');
        setConflict(false);
        const body = {
            planned_start_at: form.planned_start_at, planned_end_at: form.planned_end_at,
            ...(order.end_date && { end_date: null, end_shift_number: null }),
            ...(force && { force_conflict: true }),
        };
        try {
            if (resize) {
                await api(`${MES_API}/planning/schedule/orders/${order.id}/resize`, { method: 'PATCH', body });
            } else {
                await api(`${MES_API}/planning/schedule/orders/${order.id}`, {
                    method: 'PATCH', body: { ...body, line_id: Number(form.line_id), priority: Number(form.priority) },
                });
            }
            onSaved();
        } catch (failure) {
            setError(errorText(failure));
            setConflict(failure.status === 409 && failure.details?.conflict === true);
        } finally {
            setBusy(false);
        }
    }

    return <AnimatedModal open title={`${order.order_no} · ${resize ? '调整时长' : '调整排程'}`} onClose={() => !busy && onClose()}>
        <form className="mes-form" onSubmit={event => { event.preventDefault(); save(false); }}>
            <fieldset className="mes-form" disabled={busy}>
                <Select label="排程产线" required disabled={locked || resize} {...field('line_id')}>
                    {lines.map(line => <option value={line.id} key={line.id}>{line.name}</option>)}
                </Select>
                {locked && <p className="mes-muted">该工单已锁版下达，仅可调整本产线时段。跨产线请到工单控制发起在制变更申请。</p>}
                <Input label="开始时间" type="datetime-local" required {...field('planned_start_at')} />
                <Input label="结束时间" type="datetime-local" required {...field('planned_end_at')} />
                {!resize && <Select label="优先级" {...field('priority')}>
                    {[1, 2, 3, 4, 5].map(n => <option key={n} value={n}>{n} 级</option>)}
                </Select>}
            </fieldset>
            {error && <InlineAlert tone={conflict ? 'warning' : 'danger'} title={conflict ? '时段冲突' : '无法保存排程'}>{error}</InlineAlert>}
            <div className="mes-button-row">
                {conflict ? <Button variant="danger" disabled={busy} onClick={() => save(true)}>强制排入</Button>
                    : <Button type="submit" disabled={busy || !form.line_id}>{busy ? '正在保存…' : '保存排程'}</Button>}
                <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
            </div>
        </form>
    </AnimatedModal>;
}

function Changes({ lines, canEdit, onClose, onSaved }) {
    const history = usePolledResource(({ signal }) => api(`${MES_API}/planning/schedule/changes`, { signal }));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [conflictId, setConflictId] = useState(null);
    const rows = history.data?.data ?? [];
    // History is newest first. A later undo can restore an earlier snapshot.
    const latest = new Map();
    const orderKey = log => log.work_order_id ?? log.order_no;
    for (const log of rows) {
        if (!latest.has(orderKey(log))) latest.set(orderKey(log), log.after);
    }
    const superseded = log => log.superseded || log.can_undo === false || Object.entries(log.after).some(
        ([key, value]) => JSON.stringify(latest.get(orderKey(log))?.[key]) !== JSON.stringify(value),
    );
    function summary(snapshot) {
        const name = lines.find(line => line.id === snapshot.line_id)?.name ?? '未分配产线';
        const start = displayPlantTime(snapshot.planned_start_at || snapshot.due_date);
        const end = displayPlantTime(snapshot.planned_end_at || snapshot.end_date);
        return `${name} · ${start} 至 ${end} · 优先级 ${snapshot.priority ?? '—'} · 附加时段 ${snapshot.placements?.length ?? 0} 个`;
    }

    async function undo(id) {
        if (busy) return;
        setBusy(true);
        setError('');
        setConflictId(null);
        try {
            await api(`${MES_API}/planning/schedule/changes/${id}/undo`, {
                method: 'POST', body: conflictId === id ? { force_conflict: true } : {},
            });
            onSaved();
            history.refresh();
        } catch (failure) {
            if (failure.status === 409 && failure.details?.conflict) setConflictId(id);
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <AnimatedDrawer open title="变更记录" onClose={() => !busy && onClose()}>
        <div className="mes-form">
            {(error || history.error) && <InlineAlert tone="danger" title="变更记录提示">{error || errorText(history.error)}</InlineAlert>}
            {!rows.length && !history.error && <p>{history.loading ? '正在读取记录…' : '暂无排程变更。'}</p>}
            {rows.map(log => <Card key={log.id} title={log.order_no}>
                <p className="mes-muted">{displayPlantTime(log.created_at)} · {log.user || '系统'} · {log.action === 'undo' ? '撤销' : '调整排程'}</p>
                <p>变更前　{summary(log.before)}</p>
                <p>变更后　{summary(log.after)}</p>
                {log.undone_at ? <Badge>已撤销</Badge> : canEdit && <Button variant="secondary" disabled={busy || superseded(log)}
                    title={superseded(log) ? '已有更新的排程变更，无法直接撤销此记录。' : undefined}
                    onClick={() => undo(log.id)}>{conflictId === log.id ? '确认强制撤销' : '撤销'}</Button>}
            </Card>)}
        </div>
    </AnimatedDrawer>;
}

function Timeline({ board, openEditor }) {
    const { toast } = useToast();
    const from = clock(`${board.range_start}T00:00`);
    const to = clock(`${board.range_end}T00:00`) + day;
    const daily = board.view_mode === 'daily';
    const step = daily ? 2 * hour : day;
    const ticks = Array.from({ length: (to - from) / step }, (_, i) => stamp(from + i * step));
    const grid = { display: 'grid', gridTemplateColumns: '21rem minmax(0, 1fr)', alignItems: 'stretch' };
    const labelStyle = { position: 'sticky', left: 0, zIndex: 1, background: 'white', padding: '.5rem', borderRight: '1px solid var(--color-mes-border)', borderBottom: '1px solid #e2e8f0' };
    const percent = time => `${(time - from) * 100 / (to - from)}%`;
    const grouped = new Map(board.lines.map(line => [line.id, []]));
    function place(id, start, end, data) {
        if (end > from && start < to) grouped.get(id)?.push({ start, end, ...data });
    }
    for (const order of board.work_orders) {
        if (order.planned_start_at || order.due_date) place(order.line_id, ...windowOf(order), { order });
        for (const segment of order.placements ?? []) {
            place(segment.line_id, clock(`${segment.due_date}T00:00`), clock(`${segment.end_date || segment.due_date}T00:00`) + day, { order, segment });
        }
    }
    for (const event of board.maintenance_events) {
        place(event.line_id, clock(event.scheduled_at), clock(event.scheduled_end_at), { event });
    }

    function drop(event, line) {
        event.preventDefault();
        const order = board.work_orders.find(item => String(item.id) === event.dataTransfer.getData('text/plain'));
        if (!order || !board.can_edit) return;
        if (order.execution_release_id != null && line.id !== order.line_id) {
            toast('该工单已锁版，不能跨产线拖动。请到工单控制发起在制变更申请。', { tone: 'warning' });
            return;
        }
        const rect = event.currentTarget.getBoundingClientRect();
        const snap = daily ? hour / 4 : hour;
        const start = from + Math.floor((event.clientX - rect.left) / rect.width * (to - from) / snap) * snap;
        const [a, b] = windowOf(order, board.range_start);
        openEditor({ order, lineId: line.id, start, end: start + b - a });
    }

    return <div className="mes-table mes-table__scroll" aria-label="产线排程时间轴">
        <div style={{ minWidth: 336 + ticks.length * (daily ? 72 : 94) }}>
            <div style={{ ...grid, position: 'sticky', top: 0, background: '#edf2f7', zIndex: 3 }}>
                <strong style={{ ...labelStyle, background: '#edf2f7' }}>工单与维保窗口</strong>
                <div style={{ display: 'grid', gridTemplateColumns: `repeat(${ticks.length}, 1fr)` }}>
                    {ticks.map(tick => <span key={tick} style={{ padding: '.6rem', borderLeft: '1px solid #cbd5e1' }}>
                        {daily ? tick.slice(11) : tick.slice(5, 10)}
                    </span>)}
                </div>
            </div>
            {board.lines.map(line => {
                const items = grouped.get(line.id).sort((a, b) => a.start - b.start);
                return <section key={line.id}>
                    <div style={{ ...grid, background: '#f1f5f9' }}>
                        <strong style={{ ...labelStyle, background: '#f1f5f9' }}>{line.name} · {items.length} 项</strong>
                        <div onDragOver={e => e.preventDefault()} onDrop={e => drop(e, line)} style={{ padding: '.5rem' }}>
                            {!items.length && <span className="mes-muted">本周期暂无排程</span>}
                        </div>
                    </div>
                    {items.map(({ order, event, segment, start, end }, index) => {
                        const editable = order && !segment && board.can_edit;
                        const approximate = order && !segment && (!order.planned_start_at || !order.planned_end_at);
                        const title = `${approximate ? '参考时段 · ' : ''}${displayPlantTime(stamp(start))} 至 ${displayPlantTime(stamp(end))}`;
                        const color = event ? '#d97706' : segment ? '#64748b' : '#0f766e';
                        return <div key={index} style={grid}>
                            <div style={labelStyle}>
                                {event ? <Badge tone="warning">维保 · {event.title}</Badge> : <OrderLabel order={order} />}
                                <small className="mes-muted">{segment ? '附加时段' : title}</small>
                                {editable && <div className="mes-button-row">
                                    <Button variant="ghost" onClick={() => openEditor({ order, start, end })}>调整排程</Button>
                                    <Button variant="ghost" onClick={() => openEditor({ order, start, end, resize: true })}>调整时长</Button>
                                </div>}
                            </div>
                            <div onDragOver={e => e.preventDefault()} onDrop={e => drop(e, line)}
                                style={{ position: 'relative', borderBottom: '1px solid #e2e8f0',
                                    background: `linear-gradient(to right, #e2e8f0 1px, transparent 1px) 0 0 / ${100 / ticks.length}% 100%` }}>
                                <button type="button" disabled={!editable} draggable={Boolean(editable)}
                                    onDragStart={e => e.dataTransfer.setData('text/plain', String(order.id))}
                                    onClick={() => openEditor({ order, start, end })} title={title}
                                    aria-label={`${event?.title ?? order.order_no} ${title}`}
                                    style={{ position: 'absolute', top: '50%', transform: 'translateY(-50%)', left: percent(Math.max(from, start)),
                                        width: percent(from + Math.min(end, to) - Math.max(start, from)), minWidth: 3,
                                        borderRadius: 6, background: color, color: 'white', height: 36,
                                        whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis', cursor: editable ? 'grab' : 'default' }}>
                                    {event?.title ?? order.order_no}
                                </button>
                            </div>
                        </div>;
                    })}
                </section>;
            })}
        </div>
    </div>;
}

function ScheduleBoard({ user }) {
    const { toast } = useToast();
    const [mode, setMode] = useState('weekly');
    const [start, setStart] = useState('');
    const [lineId, setLineId] = useState('');
    const [edit, setEdit] = useState(null);
    const [changes, setChanges] = useState(false);
    const query = new URLSearchParams({ view_mode: mode, ...(start && { start_date: start }), ...(lineId && { line_id: lineId }) });
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/planning/schedule?${query}`, { signal }), {
        deps: [mode, start, lineId], realtime: mesRealtime(user, 'orders'),
    });
    const board = resource.data?.data;
    const lines = board?.all_lines ?? [];
    const saved = () => {
        toast(changes ? '已撤销排程变更' : '已保存排程', { tone: 'ok' });
        setEdit(null);
        resource.refresh();
    };

    return <div className="mes-stack" style={{ minWidth: 0 }}>
        <Card title="甘特排程" actions={<Button variant="secondary" disabled={!board} onClick={() => setChanges(true)}>变更记录</Button>}>
            <div className="mes-form">
                <div className="mes-button-row">
                    {Object.entries(views).map(([key, label]) => <Button key={key} variant={mode === key ? 'primary' : 'secondary'}
                        aria-pressed={mode === key} onClick={() => setMode(key)}>{label}</Button>)}
                    <Button variant="secondary" disabled={!board} onClick={() => setStart(board.nav_prev)}>上一周期</Button>
                    <Button variant="secondary" onClick={() => start ? setStart('') : resource.refresh()}>今天</Button>
                    <Button variant="secondary" disabled={!board} onClick={() => setStart(board.nav_next)}>下一周期</Button>
                    <div className="flex items-center gap-2">
                        <label htmlFor="schedule-line-filter">产线筛选</label>
                        <Select id="schedule-line-filter" value={lineId} onChange={e => setLineId(e.target.value)}>
                            <option value="">全部产线</option>
                            {lines.map(line => <option key={line.id} value={line.id}>{line.name}</option>)}
                        </Select>
                    </div>
                </div>
                {resource.error && <InlineAlert tone="danger" title="排程读取失败">{errorText(resource.error)}</InlineAlert>}
                {!board && resource.loading && <p>正在读取排程…</p>}
                {board && <>
                    <div className="mes-button-row">
                        <strong>{board.range_start} 至 {board.range_end}</strong>
                        {board.shifts.map(shift => <Badge key={shift.id}>{shift.name} {shift.start_time.slice(0, 5)}–{shift.end_time.slice(0, 5)}</Badge>)}
                    </div>
                    {board.can_edit && <p className="mes-muted">点击或拖动工单条可调整排程，时间以工厂当地时间为准。</p>}
                    {board.lines.length ? <Timeline board={board} openEditor={setEdit} /> : <p>暂无可访问的有效产线，请联系管理员分配产线。</p>}
                </>}
            </div>
        </Card>
        {board && <Card title={`待排产工单池（${board.backlog_orders.length}）`}>
            {!board.backlog_orders.length && <p className="mes-muted">当前范围没有待排产的工单。</p>}
            {board.backlog_orders.map(order => <div className="mes-button-row justify-between border-b border-slate-200 py-3 last:border-0" key={order.id}>
                <OrderLabel order={order} />
                {board.can_edit && <Button variant="secondary" disabled={!lines.length} onClick={() => {
                    const [a, b] = windowOf(order, board.range_start);
                    setEdit({ order, start: a, end: b, lineId: order.line_id ?? (lineId || lines[0]?.id) });
                }}>排入排程</Button>}
            </div>)}
        </Card>}
        {edit && board?.can_edit && <OrderEditor edit={edit} lines={lines} onClose={() => setEdit(null)} onSaved={saved} />}
        {changes && <Changes lines={lines} canEdit={board?.can_edit} onClose={() => setChanges(false)} onSaved={saved} />}
    </div>;
}

export default function ScheduleGanttTab() {
    const { user } = useAuth();
    return <ScheduleBoard key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} user={user} />;
}
