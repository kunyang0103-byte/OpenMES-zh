import React, { useRef, useState } from 'react';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';
import { usePolledResource } from '../../lib/realtime.js';

const orderStates = {
    PENDING: '待接单', ACCEPTED: '已接单', IN_PROGRESS: '生产中', PAUSED: '已暂停', BLOCKED: '异常阻塞',
    CHANGE_HOLD: '变更冻结', DONE: '已完工', CANCELLED: '已取消', REJECTED: '已驳回',
};
const stopTypes = {
    OPERATIONAL: '运营/产线暂停', MATERIAL_SHORTAGE: '物料短缺', MACHINE_FAILURE: '设备故障',
    QUALITY_HOLD: '质量冻结', ENGINEERING_CHANGE: '工程变更', OTHER: '其他原因',
};
const changeTypes = { CHANGE: '工程/计划变更', CANCEL: '取消工单' };
const effectivePoints = [
    { value: 'next_batch', code: 'NEXT_BATCH', label: '从下一批次生效' },
    { value: 'remaining', code: 'REMAINING_QUANTITY', label: '对剩余数量生效' },
    { value: 'immediate', code: 'IMMEDIATE', label: '立即生效' },
];
function typeLabel(types, value, label) {
    return types[value] ?? (/[\u4e00-\u9fff]/.test(label) ? label : '其他');
}
const statuses = { SUBMITTED: '待审批', APPROVED: '已通过', DRAFT: '草稿', REJECTED: '已驳回', APPLIED: '已生效', CANCELLED: '已撤回' };
const fields = {
    planned_qty: '计划数量', due_date: '交期', line_id: '产线编号', product_revision_id: '产品版本编号',
    bom_template_ids: '物料清单模板编号', description: '说明', production_notes: '生产备注',
};

function errorText(error) {
    const message = Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message;
    return /[\u4e00-\u9fff]/.test(message) ? message : '工单操作失败，请刷新后重试。';
}

function useWrite(refresh, onChanged) {
    const [busy, setBusy] = useState(false);
    const submitting = useRef(false);
    const [notice, setNotice] = useState(null);

    async function run(action, success) {
        if (submitting.current) return;
        submitting.current = true;
        setBusy(true);
        setNotice(null);
        try {
            const result = await action();
            success?.();
            setNotice({ tone: 'ok', message: result.message ?? '操作成功。' });
            await refresh();
            onChanged?.();
        } catch (error) {
            setNotice({ tone: 'danger', message: errorText(error) });
        } finally {
            submitting.current = false;
            setBusy(false);
        }
    }

    return { busy, run, notice, clear: () => setNotice(null) };
}

function Feedback({ resource, write }) {
    return <>
        {write.notice && <InlineAlert tone={write.notice.tone}>{write.notice.message}</InlineAlert>}
        {resource.error && <InlineAlert tone="danger">{errorText(resource.error)}</InlineAlert>}
        {resource.loading && <p role="status">正在读取工单信息…</p>}
    </>;
}

function ChangeRow({ change, write, onSelectOrder, order, permissions }) {
    const [effective, setEffective] = useState(null);
    const point = effectivePoints.find((item) => [item.code, item.value].includes(effective ?? change.effective_from)) ?? effectivePoints[0];
    const [rejecting, setRejecting] = useState(false);
    const [reason, setReason] = useState('');
    const { id, status, is_requester: mine } = change;
    const can = {
        edit: change.can?.edit && (!permissions || permissions.edit),
        approve: change.can?.approve && (!permissions || permissions.approve),
    };
    const { run, busy } = write;
    const review = status === 'SUBMITTED' && can.approve && !mine;
    const active = ['DRAFT', 'SUBMITTED', 'APPROVED'].includes(status);
    const proposal = Object.entries(change.proposed ?? {}).filter(([key]) => fields[key]);
    const cancellation = change.type === 'CANCEL';
    const applying = status === 'APPROVED' && can.approve;
    const mustStop = !cancellation && order?.status === 'IN_PROGRESS';

    return <article className="mes-card grid gap-2">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <strong>{change.code} · {change.title}</strong>
            <Badge>{statuses[status] ?? '状态未知'}</Badge>
        </div>
        {onSelectOrder && <div><Button variant="secondary" onClick={() => onSelectOrder(change.work_order_id)}>
            查看工单 {change.order_no}
        </Button></div>}
        <p>{typeLabel(changeTypes, change.type, change.type_label)} · {change.reason}</p>
        {cancellation && <InlineAlert tone="warning">本申请将取消工单或未上线的生产范围，请核对后操作。</InlineAlert>}
        <dl className="grid gap-1">
            {proposal.map(([key, value]) => <div key={key} className="flex flex-wrap gap-2">
                <dt className="mes-muted">{fields[key]}</dt>
                <dd>{Array.isArray(value) ? value.join('、') || '清空' : value ?? '清空'}</dd>
            </div>)}
        </dl>
        {change.rejection_reason && <p>驳回原因 · {change.rejection_reason}</p>}
        {applying && !cancellation && <Select label="变更生效时点" name="effective_from" options={effectivePoints}
            hint={mustStop ? '请先暂停生产，再应用变更。' : '有执行或消耗记录的批次不能立即变更。'}
            value={point.value} disabled={busy} onChange={(event) => setEffective(event.target.value)} />}
        {status === 'SUBMITTED' && mine && <p className="mes-muted">请由其他有权限人员审批此申请。</p>}
        <div className="flex flex-wrap gap-2">
            {status === 'DRAFT' && can.edit && <Button disabled={busy} onClick={() => run(() =>
                api(`${MES_API}/work-orders/change-requests/${id}/submit`, { method: 'POST' }))}>提交审批</Button>}
            {review && <>
                <Button disabled={busy} onClick={() => run(() =>
                    api(`${MES_API}/work-orders/change-requests/${id}/approve`, { method: 'POST' }))}>审批通过</Button>
                <Button variant="secondary" disabled={busy} onClick={() => setRejecting(!rejecting)}>{rejecting ? '取消驳回' : '驳回'}</Button>
            </>}
            {applying && <Button variant={cancellation ? 'danger' : 'primary'} disabled={busy || mustStop}
                onClick={() => run(() => api(`${MES_API}/work-orders/change-requests/${id}/apply`, {
                    method: 'POST', body: cancellation ? undefined : { effective_from: point.code },
                }))}>
                应用生效
            </Button>}
            {active && can.edit && <Button variant="secondary" disabled={busy} onClick={() => run(() =>
                api(`${MES_API}/work-orders/change-requests/${id}/cancel`, { method: 'POST' }))}>撤回</Button>}
        </div>
        {review && rejecting && <form className="grid gap-2" onSubmit={event => {
            event.preventDefault();
            run(() => api(`${MES_API}/work-orders/change-requests/${id}/reject`, { method: 'POST', body: { reason: reason.trim() } }));
        }}>
            <Input label="驳回原因" required value={reason} maxLength={5000} onChange={event => setReason(event.target.value)} />
            <Button type="submit" variant="danger" disabled={busy || !reason.trim()}>确认驳回</Button>
        </form>}
    </article>;
}

export function ChangeRequestsPanel({ onSelectOrder }) {
    const [status, setStatus] = useState('SUBMITTED');
    const [page, setPage] = useState(1);
    const resource = usePolledResource(({ signal }) =>
        api(`${MES_API}/work-orders/change-requests?status=${status}&page=${page}`, { signal }),
    { deps: [page, status], intervalMs: 0 });
    const write = useWrite(resource.refresh);
    const rows = resource.data?.data ?? [];
    const meta = resource.data?.meta;

    return <Card title="工单变更审批" className="grid gap-3">
        <div className="flex flex-wrap items-end gap-2">
            <Select label="变更单状态" value={status} disabled={write.busy} onChange={event => {
                write.clear();
                setStatus(event.target.value);
                setPage(1);
            }}>
                <option value="">全部状态</option>
                {Object.entries(statuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </Select>
            <Button variant="secondary" onClick={resource.refresh} disabled={resource.loading || write.busy}>刷新队列</Button>
        </div>
        <Feedback resource={resource} write={write} />
        {!resource.loading && !resource.error && !rows.length && <p className="mes-muted">当前筛选条件下暂无变更单。</p>}
        {rows.map(change => <ChangeRow key={change.id} change={change} write={write} onSelectOrder={onSelectOrder} />)}
        <Pagination meta={meta} onChange={setPage} />
    </Card>;
}

function StopForm({ order, options, write }) {
    const held = ['PAUSED', 'CHANGE_HOLD', 'BLOCKED'].includes(order.status);
    if (!held && order.status !== 'IN_PROGRESS') return null;

    function submit(event) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        if (held) {
            const body = { notes: data.get('notes').trim() || null };
            write.run(() => api(`${MES_API}/work-orders/${order.id}/resume`, { method: 'POST', body }));
        } else {
            const body = { type: data.get('type'), reason: data.get('reason').trim(), requires_change: data.has('requires_change') };
            write.run(() => api(`${MES_API}/work-orders/${order.id}/stop`, { method: 'POST', body }));
        }
    }

    return <form className="grid gap-3" onSubmit={submit}>
        {held ? <Input label="恢复备注" name="notes" maxLength={2000} /> : <>
            <Select label="暂停类型" name="type" options={options.stop_types.map((item) => ({
                ...item, label: typeLabel(stopTypes, item.value, item.label),
            }))} required />
            <Input label="暂停原因" name="reason" maxLength={2000} required />
            <label className="flex items-center gap-2">
                <input type="checkbox" name="requires_change" />需要变更审批，应用变更后才能恢复
            </label>
        </>}
        <Button type="submit" disabled={write.busy}>{held ? '恢复生产' : '暂停工单'}</Button>
    </form>;
}

function ChangeForm({ order, options, write }) {
    const [error, setError] = useState('');
    function create(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        const proposed = {};
        for (const field of ['planned_qty', 'line_id', 'product_revision_id']) {
            if (data.get(field)) proposed[field] = Number(data.get(field));
        }
        for (const field of ['due_date', 'description', 'production_notes']) {
            const value = data.get(field)?.trim();
            if (value) proposed[field] = value;
        }
        if (!Object.keys(proposed).length) {
            setError('请至少填写一项拟变更内容。');
            return;
        }
        setError('');
        const body = { type: data.get('type'), title: data.get('title').trim(), reason: data.get('reason').trim(), proposed };
        write.run(() => api(`${MES_API}/work-orders/${order.id}/change-requests`, { method: 'POST', body }), () => form.reset());
    }

    const locked = !!order.execution_release_id;
    return <Card title="发起变更单">
        <form className="grid gap-3" onSubmit={create}>
            <Select label="变更类型" name="type" options={options.change_types.map(item => item.value === 'CANCEL'
                ? { ...item, label: '取消工单（由外部系统发起）', disabled: true }
                : { ...item, label: typeLabel(changeTypes, item.value, item.label) })} />
            <Input label="变更标题" name="title" maxLength={255} required />
            <Input label="变更原因" name="reason" maxLength={5000} required />
            <Input label="拟变更说明" name="description" maxLength={5000} />
            <Input label="拟变更生产备注" name="production_notes" maxLength={5000} />
            {locked && <InlineAlert>工单已锁版。如需调整数量、产线或版本，请使用计划与授权或逐台工程变更。</InlineAlert>}
            <div className="grid gap-3 sm:grid-cols-2">
                <Input type="date" label="拟变更交期" name="due_date" />
                <Input type="number" label="拟变更数量" name="planned_qty" min="0.01" max="99999999.99" step="0.01" disabled={locked} />
                <Select label="拟变更产线" name="line_id" disabled={locked}>
                    <option value="">保持原产线</option>
                    {options.lines.map(line => <option key={line.id} value={line.id}>{line.name}</option>)}
                </Select>
                <Select label="拟变更版本" name="product_revision_id" disabled={locked}>
                    <option value="">保持原版本</option>
                    {options.product_revisions.map(item => <option key={item.id} value={item.id}>{item.revision_code}</option>)}
                </Select>
            </div>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <Button type="submit" disabled={write.busy}>发起变更单</Button>
        </form>
    </Card>;
}

function Control({ id, onChanged }) {
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/work-orders/${id}/control`, { signal }),
        { deps: [id], intervalMs: 0 });
    const write = useWrite(resource.refresh, onChanged);
    const data = resource.data?.data;
    const order = data?.work_order;
    const stop = data?.active_stop;

    return <div className="grid gap-4">
        <Feedback resource={resource} write={write} />
        {resource.error && <Button variant="secondary" onClick={resource.refresh}>重新加载</Button>}
        {order && <>
            <Card title={<span className="mes-mono">{order.order_no}</span>} actions={<Badge>{orderStates[order.status] ?? '状态未知'}</Badge>} className="grid gap-3">
                <p className="mes-muted">已生产 {order.produced_qty} / 计划 {order.planned_qty} · 版本 {order.snapshot_version ?? '—'}</p>
                {stop && <InlineAlert tone="warning" title={typeLabel(stopTypes, stop.type, stop.type_label)}>
                    {stop.reason} · 已暂停 {stop.duration_minutes} 分钟
                    {stop.requires_change && <p>请先审批并应用变更单，再恢复生产。</p>}
                </InlineAlert>}
                {data.can?.edit && <StopForm key={order.status} order={order} options={data.form_options} write={write} />}
            </Card>
            {data.can?.edit && !['CANCELLED', 'DONE', 'REJECTED'].includes(order.status)
                && <ChangeForm order={order} options={data.form_options} write={write} />}
            <h3 className="font-semibold">关联变更单 · {data.change_requests.length}</h3>
            {!data.change_requests.length && <p className="mes-muted">本工单尚无变更记录。</p>}
            {data.change_requests.map(change => <ChangeRow key={change.id} change={change} order={order} permissions={data.can} write={write} />)}
            {!!data.stops.length && <details>
                <summary>暂停记录 · {data.stops.length}</summary>
                {data.stops.map(item => <p key={item.id} className="my-2">
                    {formatDateTime(item.stopped_at)} · {typeLabel(stopTypes, item.type, item.type_label)} · {item.reason} · {item.duration_minutes} 分钟
                    {item.resumed_at ? '（已结束）' : '（暂停中）'} {item.resume_notes}
                </p>)}
            </details>}
        </>}
    </div>;
}

export default function WorkOrderControlDrawer({ open, workOrderId, onClose, onChanged }) {
    return <AnimatedDrawer open={open} title="工单暂停与变更" size="lg" onClose={onClose}>
        {open && workOrderId && <Control key={workOrderId} id={workOrderId} onChanged={onChanged} />}
    </AnimatedDrawer>;
}
