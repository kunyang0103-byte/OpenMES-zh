import React, { useEffect, useId, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Plus } from 'lucide-react';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedDrawer, AnimatedModal, AnimatedNumber, AnimatedProgressBar, AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';
import ErpOrderBadges from '../../components/ErpOrderBadges.jsx';
import ScheduleGanttTab, { displayPlantTime } from './ScheduleGanttTab.jsx';
import CapacityLoadTab from './CapacityLoadTab.jsx';

const planning = `${MES_API}/planning`;
const tabs = [
    { value: 'orders', label: '工单下达' },
    { value: 'schedule', label: '甘特排程' },
    { value: 'capacity', label: '产能负荷' },
];
const labelPrintLimit = 200;
const statuses = {
    ACCEPTED: '待投产', IN_PROGRESS: '在制', DONE: '已完工', BLOCKED: '阻塞',
    PAUSED: '暂停', CHANGE_HOLD: '变更冻结', CANCELLED: '已取消', REJECTED: '已驳回',
};
const orderLink = (id) => `/orders/${id}`;
const voucherLink = (id) => `/warehouse/issues?voucher=${encodeURIComponent(id)}`;
const remainingLaunch = (order) => Number(
    order.launch_capacity
    ?? order.unlaunched_qty
    ?? Math.max(0, Number(order.planned_qty ?? 0) - Number(order.launched_qty ?? 0)),
);
const errorText = (error) => Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;

function VoucherLinks({ vouchers = [] }) {
    return <div className="mes-button-row">{vouchers.map((voucher) => (
        <Link key={voucher.id} to={voucherLink(voucher.id)}><Badge tone="teal">{voucher.voucher_no}</Badge></Link>
    ))}</div>;
}

const parseJobs = (text = '') => [...new Set(text.split(/[\s,，;；、]+/).filter(Boolean))];

function optionalJobs(text) {
    const jobs = parseJobs(text);
    return jobs.length ? { erp_job_nos: jobs } : {};
}

function ErpJobField({ value, onChange, quantity }) {
    const id = useId();
    const count = parseJobs(value).length;
    return <div className="mes-field">
        <label htmlFor={id}>ERP 任务号（可填多个）</label>
        <textarea id={id} className="mes-input" rows={3} value={value} aria-describedby={`${id}-hint`}
            onChange={(event) => onChange(event.target.value)} />
        <span className="mes-muted" id={`${id}-hint`}>支持换行、逗号、顿号、分号或空格分隔。多台工单建议每行填 1 个 ERP 任务号</span>
        <span className="mes-muted" aria-live="polite">已识别 {count} 个 ERP 任务号
            {count > 0 && quantity > 0 && count !== Number(quantity) && `，与计划 ${quantity} 台不一致，请核对后继续。`}
        </span>
    </div>;
}

function ErpBindingModal({ order, onClose, onSaved }) {
    const { toast } = useToast();
    const [project, setProject] = useState(order.erp_project_no ?? '');
    const [jobs, setJobs] = useState((order.erp_job_nos ?? []).join('\n'));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            await api(`${planning}/orders/${order.id}/erp-binding`, { method: 'PATCH', body: {
                erp_project_no: project.trim() || null, erp_job_nos: parseJobs(jobs),
            } });
            toast('工单 ERP 关联已更新', { tone: 'ok' });
            onSaved();
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <AnimatedModal open title={`${order.order_no} · ERP 关联`} onClose={() => { if (!busy) onClose(); }}>
        <form className="mes-form" onSubmit={save}>
            <fieldset className="mes-form" disabled={busy}>
                <Input label="ERP 项目号" placeholder="如：PRJ-2026-001" maxLength={100} value={project} onChange={(event) => setProject(event.target.value)} />
                <ErpJobField value={jobs} quantity={order.planned_qty} onChange={setJobs} />
            </fieldset>
            {error && <InlineAlert tone="danger" title="ERP 关联保存失败">{error}</InlineAlert>}
            <Button type="submit" disabled={busy}>{busy ? '正在保存…' : '保存关联'}</Button>
        </form>
    </AnimatedModal>;
}

function ReadinessPreview({ revisionId, quantity, lineId }) {
    const [result, setResult] = useState(null);
    useEffect(() => {
        setResult(null);
        if (!revisionId || !Number.isInteger(quantity) || quantity < 1 || quantity > 999999) return;
        const controller = new AbortController();
        const timer = setTimeout(async () => {
            const params = new URLSearchParams({ revision_id: revisionId, quantity });
            if (lineId) params.set('line_id', lineId);
            try {
                const { data } = await api(`${planning}/readiness-preview?${params}`, { signal: controller.signal });
                if (!controller.signal.aborted) setResult(data);
            } catch {
                if (!controller.signal.aborted) setResult({ failed: true });
            }
        }, 300);
        return () => { clearTimeout(timer); controller.abort(); };
    }, [revisionId, quantity, lineId]);

    if (!result || result.is_ready) return null;
    if (result.failed) return <InlineAlert tone="info">暂时无法预检物料齐套情况，仍可下达工单。请在下达后核对齐套诊断。</InlineAlert>;
    return <InlineAlert tone="warning" title={`齐套预检发现 ${result.shortage_items_count} 项缺料`}>
        <p>按全厂当前库存估算，扫码安装件缺 {result.binding_shortage_count} 项，一般件缺 {result.consumable_shortage_count} 项。仍可确认下达。</p>
        {result.steps?.map((step) => {
            const missing = step.items.filter((item) => Number(item.shortage_qty) > 0 || item.status === 'warehouse_shortage');
            if (!missing.length) return null;
            return <section key={step.step_no} className="mt-3 grid gap-1">
                <strong>工序 {step.step_no} · {step.step_name || '未命名工序'}</strong>
                {missing.map((item) => <p className="mes-numeric" key={`${step.step_no}:${item.material_id ?? item.material_code}:${item.material_revision ?? ''}:${item.supply_mode}`}>
                    {item.material_code} {item.material_name} {item.material_revision}
                    {' '}· {item.supply_mode === 'factory_consumable' ? '一般件' : '扫码安装件'} · 需求 {item.required_qty}
                    {' '}· 可用 {item.warehouse_available_qty} · 缺 {item.shortage_qty}
                </p>)}
            </section>;
        })}
    </InlineAlert>;
}

function ReleaseForm({ options, onReleased }) {
    const [reference, setReference] = useState('');
    const [revisionId, setRevisionId] = useState('');
    const [lineId, setLineId] = useState('');
    const [quantity, setQuantity] = useState('');
    const [split, setSplit] = useState(false);
    const [allocations, setAllocations] = useState({});
    const [project, setProject] = useState('');
    const [jobs, setJobs] = useState('');
    const [lineJobs, setLineJobs] = useState({});
    const [start, setStart] = useState('');
    const [salesOrder, setSalesOrder] = useState('');
    const [lookup, setLookup] = useState(null);
    const [salesId, setSalesId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const revisions = (options.data?.data?.revisions ?? []).filter((item) => item.bom_status === 'published' && item.line_ids?.length);
    const revision = revisions.find((item) => String(item.id) === revisionId);
    const compatible = (options.data?.data?.lines ?? []).filter((line) => revision?.line_ids.includes(line.id));
    const splits = compatible.map((line) => ({
        line_id: line.id, quantity: Number(allocations[line.id] || 0), ...optionalJobs(lineJobs[line.id]),
    })).filter((entry) => allocations[entry.line_id] || entry.erp_job_nos);
    const total = split ? splits.reduce((sum, entry) => sum + entry.quantity, 0) : Number(quantity);
    const salesLines = lookup?.order === salesOrder.trim() && lookup?.revisionId === revisionId ? lookup.rows : null;
    const selectedSale = salesLines?.find((entry) => String(entry.id) === salesId);
    const over = selectedSale && total > Number(selectedSale.remaining);

    function selectRevision(value) {
        const ids = revisions.find((item) => String(item.id) === value)?.line_ids ?? [];
        setRevisionId(value);
        setLineId(ids.length === 1 ? String(ids[0]) : '');
        setAllocations({});
        setLineJobs({});
        setSplit(false);
        setLookup(null);
        setSalesId('');
    }

    async function findSales() {
        if (!revisionId || !salesOrder.trim() || busy) return;
        const order = salesOrder.trim();
        setBusy(true);
        setError('');
        setLookup(null);
        setSalesId('');
        try {
            const { data } = await api(`${planning}/sales-lines?${new URLSearchParams({ order_no: order, revision_id: revisionId })}`);
            setLookup({ order, revisionId, rows: data });
            if (data.length === 1) setSalesId(String(data[0].id));
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    async function release(event) {
        event.preventDefault();
        if (busy || !canRelease) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${planning}/orders`, { method: 'POST', body: {
                plan_ref: reference.trim(),
                revision_id: Number(revisionId),
                ...(project.trim() && { erp_project_no: project.trim() }),
                ...(split ? { splits } : { line_id: Number(lineId), quantity: total, ...optionalJobs(jobs) }),
                ...(selectedSale && { sales_line_id: selectedSale.id, sales_order: selectedSale.order_no }),
                ...(start && { planned_start_at: start }),
            } });
            onReleased(data);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    const releaseHint = !reference.trim() ? '请填写工单号或计划编号。'
        : !revision ? '请选择已发布的产品版本。'
            : split && (splits.length < 2 || splits.some((entry) => !(entry.quantity > 0))) ? '拆分工单至少需要两条产线，请分别填写计划数量。'
                : !split && (!lineId || !(total > 0)) ? '请选择生产线并填写计划数量。'
                    : salesOrder.trim() && !selectedSale ? '请查询销售行并选择匹配项，或清空销售单号。' : '';
    const canRelease = !releaseHint;

    return <form className="mes-form" onSubmit={release}>
        {options.error && <InlineAlert tone="danger" title="无法读取下达选项">{errorText(options.error)}</InlineAlert>}
        <fieldset className="mes-form" disabled={busy}>
            <Input label="工单号 / 计划编号" value={reference} required maxLength={split ? 96 : 100}
                hint="网络中断后可用相同编号和内容重试。" onChange={(event) => setReference(event.target.value)} />
            <Select label="已发布产品版本" value={revisionId} required onChange={(event) => selectRevision(event.target.value)}>
                <option value="">{options.loading ? '正在读取版本…' : '选择产品版本'}</option>
                {revisions.map((item) => <option key={item.id} value={item.id}>{item.label} · {item.product?.name}</option>)}
            </Select>
            {compatible.length > 1 && <label>
                <input type="checkbox" checked={split} onChange={(event) => setSplit(event.target.checked)} /> 跨线拆分多单
            </label>}
            {split ? <div className="mes-form">
                {compatible.map((line) => <Card key={line.id} className="mes-form" role="group" aria-label={line.name}>
                    <Input label={`${line.code} · ${line.name} 计划数量`} type="number"
                        min="1" max="999999" step="1" value={allocations[line.id] ?? ''}
                        onChange={(event) => setAllocations({ ...allocations, [line.id]: event.target.value })} />
                    <ErpJobField value={lineJobs[line.id] ?? ''} quantity={allocations[line.id]}
                        onChange={(value) => setLineJobs({ ...lineJobs, [line.id]: value })} />
                </Card>)}
                {splits.some((entry) => entry.erp_job_nos && !entry.quantity) &&
                    <InlineAlert tone="warning" title="请为已填写 ERP 任务号的产线补充计划数量。" />}
                <p className="mes-numeric">合计 {total} 台</p>
            </div> : <>
                <Select label="生产线" value={lineId} required onChange={(event) => setLineId(event.target.value)}>
                    <option value="">选择兼容产线</option>
                    {compatible.map((line) => <option key={line.id} value={line.id}>{line.code} · {line.name}</option>)}
                </Select>
                <Input label="计划数量" type="number" min="1" max="999999" step="1" value={quantity} required
                    onChange={(event) => setQuantity(event.target.value)} />
            </>}
            <ReadinessPreview revisionId={revision?.id} quantity={total} lineId={split ? null : lineId} />
            <Input label="计划开始时间（选填）" hint="请按工厂当地时间填写。" type="datetime-local" value={start} onChange={(event) => setStart(event.target.value)} />
            <Card title="ERP 协同关联（可选）" className="mes-form">
                <Input label="ERP 项目号" placeholder="如：PRJ-2026-001" maxLength={100} value={project} onChange={(event) => setProject(event.target.value)} />
                {split ? <p className="mes-muted">请在各产线的计划数量下填写对应的 ERP 任务号。</p>
                    : <ErpJobField value={jobs} quantity={total} onChange={setJobs} />}
            </Card>
            <div className="mes-button-row" style={{ alignItems: 'end' }}>
                <Input label="ERP 销售单号（选填）" value={salesOrder} maxLength={80} onChange={(event) => {
                    setSalesOrder(event.target.value);
                    setLookup(null);
                    setSalesId('');
                }} onKeyDown={(event) => {
                    if (event.key === 'Enter') { event.preventDefault(); findSales(); }
                }} />
                <Button variant="secondary" disabled={!revisionId || !salesOrder.trim()} onClick={findSales}>查询销售行</Button>
            </div>
            {salesLines?.length === 0 && <InlineAlert tone="warning" title="没有匹配该产品版本的销售行">请核对销售单号，或清空单号后下达。</InlineAlert>}
            {salesLines?.length > 0 && <Select label={salesLines.length > 1 ? '请确认销售行' : '匹配销售行'}
                value={salesId} required onChange={(event) => setSalesId(event.target.value)}>
                <option value="">选择销售行</option>
                {salesLines.map((line) => <option key={line.id} value={line.id}>
                    {line.order_no} / {line.line_no} · {line.customer_code} · 余量 {line.remaining} 台
                </option>)}
            </Select>}
            {over && <InlineAlert tone="warning" title="超销售余量提醒">
                销售余量 {selectedSale.remaining} 台，本次计划 {total} 台，仍可下达。
            </InlineAlert>}
        </fieldset>
        {error && <InlineAlert tone="danger" title="操作失败">{error}</InlineAlert>}
        {releaseHint && <p className="mes-muted" role="status">{releaseHint}</p>}
        <Button type="submit" disabled={busy || !canRelease} title={releaseHint || undefined}>{busy ? '处理中…' : '确认下达'}</Button>
    </form>;
}

function AdjustmentForm({ order, action, onSaved }) {
    const [key, setKey] = useState(newOperationId);
    const [reason, setReason] = useState('');
    const [target, setTarget] = useState(String(order.planned_qty - 1));
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const cancel = action === 'cancel';

    async function save(event) {
        event.preventDefault();
        if (busy || !reason.trim()) return;
        setBusy(true);
        setError('');
        try {
            await api(`${planning}/orders/${order.id}/${action}`, { method: 'POST', body: {
                request_key: key, reason: reason.trim(), ...(!cancel && { new_target: Number(target) }),
            } });
            onSaved(cancel ? '工单已取消' : '已更新计划数量');
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={save}>
        <p className="mes-numeric">{order.order_no} · 已上线 {order.launched_qty} / 计划 {order.planned_qty} 台</p>
        {cancel ? <InlineAlert tone="warning" title="工单取消后，未发料的自动发料单将在同一事务中取消。" />
            : <Input label="调整后计划数量" type="number" min={order.launched_qty} max={order.planned_qty - 1} required value={target}
                hint="减至 0 台时，系统取消工单及尚未发料的自动发料单。" disabled={busy} onChange={(event) => { setTarget(event.target.value); setKey(newOperationId()); setError(''); }} />}
        <Input label="变更原因" required maxLength={1500} value={reason} disabled={busy} onChange={(event) => { setReason(event.target.value); setKey(newOperationId()); setError(''); }} />
        {error && <InlineAlert tone="danger" title="计划调整失败">{error}</InlineAlert>}
        <Button type="submit" disabled={busy || !reason.trim()} variant={cancel ? 'danger' : 'primary'}>{cancel ? '确认取消工单' : '确认减量'}</Button>
    </form>;
}

function OrderLabelModal({ order, onClose, refresh }) {
    const initialCapacity = remainingLaunch(order);
    const [quantity, setQuantity] = useState(() => Math.min(500, initialCapacity));
    const [generated, setGenerated] = useState(null);
    const [newCount, setNewCount] = useState(0);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const pending = useRef(false);
    const operation = useRef(null);
    const capacity = Number(generated?.launch_capacity ?? initialCapacity);
    const limit = Math.min(500, capacity);
    const launched = Number(order.launched_qty ?? 0) + newCount;
    const groups = [];
    for (let offset = 0; offset < (generated?.unit_ids?.length ?? 0); offset += labelPrintLimit) {
        groups.push(generated.unit_ids.slice(offset, offset + labelPrintLimit));
    }

    async function generate(event) {
        event.preventDefault();
        if (pending.current) return;
        const count = Number(quantity);
        if (!Number.isInteger(count) || count < 1 || count > limit) {
            setError(`生成台数须为 1 到 ${limit} 之间的整数。`);
            return;
        }
        if (operation.current?.quantity !== count) operation.current = { quantity: count, key: newOperationId() };
        const key = operation.current.key;
        pending.current = true;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${MES_API}/orders/${order.id}/units/batch-launch`, {
                method: 'POST', headers: { 'Idempotency-Key': key }, body: { quantity: count, request_key: key },
            });
            operation.current = null;
            setGenerated(data);
            setNewCount((previous) => previous + data.count);
            setQuantity(Math.min(500, data.launch_capacity));
            refresh();
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            pending.current = false;
            setBusy(false);
        }
    }

    return <AnimatedModal open title={`${order.order_no} · 预生成与打印 SN 标签`} onClose={() => { if (!pending.current) onClose(); }}>
        <div className="mes-stack">
            <p className="mes-numeric">已生成 {launched} / 计划 {order.planned_qty} 台 · 剩余可生成 {capacity} 台</p>
            {order.status === 'ACCEPTED' && launched === 0 && order.can_batch_launch && limit > 0 && (
                <InlineAlert tone="info" title="批量生成 SN 即启动投产">
                    生成整机 SN 后，工单将自动从「待投产」进入「在制」状态，可随即打印标签并流转至首站开工。
                </InlineAlert>
            )}
            {order.can_batch_launch && limit > 0 && <form className="mes-button-row items-end" onSubmit={generate}>
                <Input label="生成台数" name="quantity" type="number" min="1" max={limit} required disabled={busy}
                    value={quantity} onChange={(event) => setQuantity(event.target.value)} />
                <Button type="submit" disabled={busy}>{busy ? '正在生成…' : '批量生成 SN'}</Button>
            </form>}
            {error && <InlineAlert tone="danger" title="批量生成失败">{error}</InlineAlert>}
            {generated && <div className="mes-stack">
                <p>本次已生成 {generated.count} 台</p>
                <ul className="flex max-h-48 flex-wrap gap-1 overflow-y-auto" aria-label="本次生成的编号">
                    {generated.units.map((unit) => <li key={unit.id}><Badge tone="ok">{unit.sn ?? unit.serial_no ?? unit.psn}</Badge></li>)}
                </ul>
                {groups.map((ids, index) => {
                    const suffix = groups.length > 1 ? ` · 第 ${index + 1} 批（${ids.length} 张）` : '';
                    const pdf = groups.length === 1 ? generated.label_pdf_url : `${MES_API}/orders/${order.id}/labels/pdf?unit_ids=${ids.join(',')}`;
                    const zpl = groups.length === 1 ? generated.label_zpl_url : `${MES_API}/orders/${order.id}/labels/zpl?unit_ids=${ids.join(',')}`;
                    return <div className="mes-button-row" key={ids[0]}>
                        <a className="mes-button mes-button--primary" href={pdf} target="_blank" rel="noreferrer">批量打印本次标签 (PDF){suffix}</a>
                        <a className="mes-button mes-button--secondary" href={zpl} target="_blank" rel="noreferrer">下载 ZPL{suffix}</a>
                    </div>;
                })}
            </div>}
            {order.can_print_labels && launched > 0 && <div className="mes-stack border-t border-slate-200 pt-3">
                {launched > labelPrintLimit && <p className="mes-muted">单次最多打印 {labelPrintLimit} 张。标签较多时，请前往流转卡分批勾选。</p>}
                <div className="mes-button-row">
                    <a className="mes-button mes-button--secondary" href={`${MES_API}/orders/${order.id}/labels/pdf?scope=unconfirmed`} target="_blank" rel="noreferrer">打印未贴码标签 (PDF)</a>
                    <a className="mes-button mes-button--secondary" href={`${MES_API}/orders/${order.id}/labels/pdf`} target="_blank" rel="noreferrer">打印全部在制标签 (PDF)</a>
                    <a className="mes-button mes-button--secondary" href={`${MES_API}/orders/${order.id}/labels/zpl`} target="_blank" rel="noreferrer">下载全部在制标签 (ZPL)</a>
                    <Link className="mes-button mes-button--ghost" to={orderLink(order.id)}>前往流转卡勾选打印</Link>
                </div>
            </div>}
        </div>
    </AnimatedModal>;
}

export default function PlanningPage() {
    const { can } = useAuth();
    const [tab, setTab] = useState('orders');
    const [drawer, setDrawer] = useState(false);
    const id = useId();

    return <PageTransition className="mes-stack">
        <header className="mes-page-heading mes-page-heading--row">
            <h1>生产计划</h1>
            {tab === 'orders' && can('create work orders') && <Button onClick={() => setDrawer(true)}><Plus size={18} aria-hidden="true" />下达生产工单</Button>}
        </header>
        <AnimatedTabs id={id} label="生产计划" tabs={tabs} value={tab} onChange={setTab} />
        <section className="mes-stack" role="tabpanel" id={`${id}-panel-${tab}`} aria-labelledby={`${id}-tab-${tab}`}>
            {tab === 'orders' && <OrdersTab drawer={drawer} setDrawer={setDrawer} />}
            {tab === 'schedule' && <ScheduleGanttTab />}
            {tab === 'capacity' && <CapacityLoadTab />}
        </section>
    </PageTransition>;
}

function OrdersTab({ drawer, setDrawer }) {
    const { can } = useAuth();
    const canPlan = can('create work orders');
    const [query, setQuery] = useState('');
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [lineId, setLineId] = useState('');
    const [page, setPage] = useState(1);
    const [adjustment, setAdjustment] = useState(null);
    const [binding, setBinding] = useState(null);
    const [labelModal, setLabelModal] = useState(null);
    const [result, setResult] = useState(null);
    const [notice, setNotice] = useState('');
    const options = usePolledResource(({ signal }) => api(`${planning}/options`, { signal }), { enabled: canPlan || can('edit work orders') || can('view work orders'), intervalMs: 0 });
    const orders = usePolledResource(({ signal }) => {
        const params = new URLSearchParams({ page });
        if (search) params.set('q', search);
        if (status) params.set('status', status);
        if (lineId) params.set('line_id', lineId);
        return api(`${planning}/orders?${params}`, { signal });
    }, { deps: [search, status, lineId, page], intervalMs: 0 });
    const rows = orders.data?.data ?? [];
    const meta = orders.data?.meta;
    const active = (row) => !['DONE', 'CANCELLED', 'REJECTED'].includes(row.status);
    const counts = [
        ['在制工单', rows.filter((row) => active(row) && Number(row.launched_qty) > 0).length],
        ['待投产', rows.filter((row) => active(row) && !Number(row.launched_qty)).length],
        ['已完工', rows.filter((row) => row.status === 'DONE').length],
        ['有冻结异常', rows.filter((row) => Number(row.held_qty) > 0 || row.status === 'CHANGE_HOLD').length],
    ];

    const columns = [
        { key: 'order_no', label: '工单号', render: (row) => <strong>{row.order_no}</strong> },
        { key: 'erp', label: 'ERP 关联', sortable: false, render: (row) => <ErpOrderBadges order={row} compact /> },
        { key: 'product', label: '产品 / 锁定版本', sortable: false, render: (row) => <>{row.product?.code} {row.product?.name}<br /><Badge>{row.revision?.revision_code ?? '—'}</Badge></> },
        { key: 'line', label: '产线', value: (row) => row.line?.code, render: (row) => row.line ? `${row.line.code} · ${row.line.name}` : '—' },
        { key: 'status', label: '状态', render: (row) => <div className="mes-button-row">
            <Badge tone={row.status === 'DONE' ? 'ok' : 'info'}>{statuses[row.status] ?? row.status}</Badge>
            {row.held_qty > 0 && <Badge tone="danger">冻结 {row.held_qty} 台</Badge>}
        </div> },
        { key: 'progress', label: '上线 / 完工 / 计划', sortable: false, numeric: true, render: (row) => <div style={{ minWidth: '8rem' }}>
            <span>{row.launched_qty} / {row.completed_qty} / {row.planned_qty}</span>
            <AnimatedProgressBar label="上线进度" value={Number(row.launched_qty)} max={Number(row.planned_qty)} />
            <AnimatedProgressBar label="完工进度" value={Number(row.completed_qty)} max={Number(row.planned_qty)} />
        </div> },
        { key: 'sales_order', label: '销售行', render: (row) => row.sales_order ? `${row.sales_order}${row.sales_line_no ? ` · 行 ${row.sales_line_no}` : row.sales_line_id ? ` · 行 #${row.sales_line_id}` : ''}` : '—' },
        { key: 'vouchers', label: '自动发料单', sortable: false, render: (row) => row.vouchers?.length ? <VoucherLinks vouchers={row.vouchers} /> : '—' },
        { key: 'planned_start_at', label: '计划开始', render: (row) => <time className="mes-numeric">{displayPlantTime(row.planned_start_at)}</time> },
        { key: 'actions', label: '操作', sortable: false, render: (row) => {
            const canLaunch = row.status === 'ACCEPTED' && Boolean(row.can_batch_launch ?? canPlan) && remainingLaunch(row) > 0;
            const openLaunchModal = () => setLabelModal({ ...row, can_batch_launch: row.can_batch_launch ?? canPlan });
            return <div className="mes-button-row">
                {canLaunch && (
                    <Button variant="primary" title="批量生成整机 SN 并启动投产" onClick={openLaunchModal}>投产 / 发号</Button>
                )}
                <Link className="mes-button mes-button--secondary" to={orderLink(row.id)}>查看流转卡</Link>
                {can('edit work orders') && row.status !== 'CANCELLED' &&
                    <Button variant="secondary" onClick={() => setBinding(row)}>ERP 关联</Button>}
                {!canLaunch && active(row) && (row.can_batch_launch || (row.can_print_labels && Number(row.launched_qty) > 0)) &&
                    <Button variant="secondary" onClick={() => setLabelModal(row)}>SN 标签</Button>}
                {canPlan && active(row) && row.status !== 'CHANGE_HOLD' && row.unlaunched_qty > 0 && <>
                    <Button variant="secondary" onClick={() => setAdjustment({ order: row, action: 'reduce-quantity' })}>减量</Button>
                    {Number(row.launched_qty) === 0 && <Button variant="ghost" onClick={() => setAdjustment({ order: row, action: 'cancel' })}>取消</Button>}
                </>}
            </div>;
        } },
    ];

    return <>
        <section aria-label="本页工单统计">
            <p className="mes-muted" style={{ marginBottom: '.5rem' }}>本页工单统计</p>
            <div className="mes-kpi-grid">
                {counts.map(([label, value]) => <Card key={label} className="mes-kpi" style={{ minHeight: '5.5rem' }}>
                    <p>{label}</p><strong><AnimatedNumber value={value} /></strong>
                </Card>)}
            </div>
        </section>
        {result && <InlineAlert tone="ok" title={`已下达 ${result.orders.length} 张生产工单`}>
            <div className="mes-button-row">{result.orders.map((row) => <Link key={row.id} to={orderLink(row.id)}>{row.order_no}</Link>)}</div>
            <p className="mes-muted">新下达工单处于「待投产」状态，可在下方工单列表点击「投产 / 发号」批量生成整机 SN 并启动投产，或进入流转卡首站发号建台。</p>
            {result.vouchers?.length > 0 && <><p>自动生成的仓库待备料发料单</p><VoucherLinks vouchers={result.vouchers} /></>}
        </InlineAlert>}
        {result?.warning && <InlineAlert tone="warning" title="超销售余量提醒">{result.warning}</InlineAlert>}
        {notice && <InlineAlert tone="ok" title={notice} />}
        <Card title="工单列表">
            <form className="mes-button-row" style={{ alignItems: 'end', marginBottom: '1rem' }} onSubmit={(event) => {
                event.preventDefault();
                const term = query.trim();
                if (term === search && page === 1) orders.refresh();
                setSearch(term);
                setPage(1);
            }}>
                <Input label="搜索工单" type="search" placeholder="搜索工单号、产品、ERP 项目号或任务号" maxLength={120} value={query} onChange={(event) => setQuery(event.target.value)} />
                <Select label="工单状态" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}>
                    <option value="">全部状态</option>
                    {Object.entries(statuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                </Select>
                {options.data?.data?.lines?.length > 0 && <Select label="产线" value={lineId} onChange={(event) => { setLineId(event.target.value); setPage(1); }}>
                    <option value="">全部产线</option>
                    {options.data.data.lines.map((line) => <option key={line.id} value={line.id}>{line.code} · {line.name}</option>)}
                </Select>}
                <Button variant="secondary" type="submit">查询</Button>
            </form>
            {orders.error && <InlineAlert tone="danger" title="无法读取工单" actions={<Button variant="secondary" onClick={orders.refresh}>重试</Button>}>
                {errorText(orders.error)}
            </InlineAlert>}
            <p className="mes-muted" style={{ marginBottom: '.75rem' }}>
                提示：状态为「待投产」的工单，可点击「投产 / 发号」批量生成整机 SN 并转入「在制」，或点击「查看流转卡」在首站发号建台。
            </p>
            <DataTable label="生产工单" rows={rows} columns={columns} loading={orders.loading && !orders.data} searchable={false} />
            {(meta?.last_page > 1 || page > 1) && <div className="mes-button-row mes-numeric" style={{ marginTop: '.75rem' }}>
                <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
                <span>{page} / {meta?.last_page ?? '—'} 页{meta && ` · 共 ${meta.total} 张`}</span>
                <Button variant="secondary" disabled={page >= (meta?.last_page ?? page)} onClick={() => setPage(page + 1)}>下一页</Button>
            </div>}
        </Card>
        <AnimatedDrawer open={drawer} title="下达生产工单" onClose={() => setDrawer(false)}>
            {drawer && <ReleaseForm options={options} onReleased={(data) => {
                setDrawer(false);
                setResult(data);
                setNotice('');
                if (page === 1) orders.refresh();
                else setPage(1);
            }} />}
        </AnimatedDrawer>
        <AnimatedModal open={Boolean(adjustment)} title={adjustment?.action === 'cancel' ? '取消生产工单' : '工单减量'} onClose={() => setAdjustment(null)}>
            {adjustment && <AdjustmentForm {...adjustment} onSaved={(message) => {
                setAdjustment(null);
                setNotice(message);
                orders.refresh();
            }} />}
        </AnimatedModal>
        {binding && <ErpBindingModal order={binding} onClose={() => setBinding(null)} onSaved={() => {
            setBinding(null);
            orders.refresh();
        }} />}
        {labelModal && <OrderLabelModal key={labelModal.id} order={labelModal} onClose={() => setLabelModal(null)} refresh={orders.refresh} />}
    </>;
}
