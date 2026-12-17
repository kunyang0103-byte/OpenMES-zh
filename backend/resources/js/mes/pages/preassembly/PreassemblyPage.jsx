import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { AnimatePresence, motion } from 'motion/react';
import { Plus, Printer } from 'lucide-react';
import { useAuth } from '../../lib/auth.jsx';
import { formatDateTime } from '../../lib/format.js';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { AnimatedDrawer, AnimatedProgressBar, AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';

const base = `${MES_API}/preassembly`;
const tabs = [
    { value: 'batches', label: '预装批次' },
    { value: 'parts', label: '预装单件 PA-U-*' },
    { value: 'allocations', label: '工单预留分配' },
];
const states = { open: ['接收中', 'teal'], inspection: ['待质量放行', 'warning'], released: ['已放行', 'ok'], rejected: ['检验拒收', 'danger'] };
const actions = {
    create: '新建通用预装批次', receive: '完工接收入台账', inspect: '独立质量放行检验',
    allocate: '分配/预留给主工单', release: '归还预留至通用库存', detach: '解绑/拆除（审计留痕）',
};

function BatchActions({ batch, open, allowed }) {
    return (
        <div className="mes-button-row">
            {allowed.receive && batch.status === 'open' && <Button variant="secondary" onClick={() => open({ kind: 'receive', batch })}>{actions.receive}</Button>}
            {allowed.inspect && batch.status === 'inspection' && <Button variant="secondary" onClick={() => open({ kind: 'inspect', batch })}>{actions.inspect}</Button>}
            {allowed.allocate && batch.status === 'released' && Number(batch.available) > 0 && <Button variant="secondary" onClick={() => open({ kind: 'allocate', batch })}>{actions.allocate}</Button>}
        </div>
    );
}

function PartActions({ part, batch, open, allowed }) {
    return (
        <div className="mes-button-row">
            {allowed.detach && part.bound_at && !part.detached_at && <Button variant="secondary" onClick={() => open({ kind: 'detach', batch, part })}>{actions.detach}</Button>}
            <a className="mes-button mes-button--secondary" href={part.label_url ?? `${base}/labels/${encodeURIComponent(part.code)}`} target="_blank" rel="noreferrer">
                <Printer size={16} />打印预装 SVG 标签
            </a>
        </div>
    );
}

function BatchForm({ action, onDone, setBusy }) {
    const { kind, batch, part, reservation } = action;
    const [catalog, setCatalog] = useState(null);
    const [lookup, setLookup] = useState(null);
    const [orders, setOrders] = useState([]);
    const [order, setOrder] = useState('');
    const [orderNo, setOrderNo] = useState('');
    const [demands, setDemands] = useState([]);
    const [reading, setReading] = useState(false);
    const [error, setError] = useState('');
    const [pending, setPending] = useState(false);
    const submission = useRef(null);
    const request = useRef(null);
    const lookupRequest = useRef(null);
    const lookupBusy = useRef(false);
    const mutationBusy = useRef(false);

    useEffect(() => {
        const controller = new AbortController();
        const path = kind === 'create' ? `${base}/catalog` : kind === 'detach'
            ? `${MES_API}/trace/search?${new URLSearchParams({ type: 'preassembly', q: part.code })}` : null;
        if (path) api(path, { signal: controller.signal }).then(({ data }) => {
            if (!controller.signal.aborted) (kind === 'create' ? setCatalog : setLookup)(data);
        }).catch((failure) => { if (!controller.signal.aborted) setError(failure.message); });
        return () => {
            controller.abort();
            request.current?.abort();
            lookupRequest.current?.abort();
        };
    }, [kind, part]);

    async function findOrder() {
        if (lookupBusy.current || mutationBusy.current || !orderNo.trim()) return;
        lookupBusy.current = true;
        setError('');
        setReading(true);
        setOrder('');
        setOrders([]);
        setDemands([]);
        const controller = new AbortController();
        request.current = controller;
        try {
            const { data } = await api(`${MES_API}/orders?${new URLSearchParams({ search: orderNo.trim(), per_page: 25 })}`, { signal: controller.signal });
            if (!controller.signal.aborted) setOrders(data.filter((row) => row.execution_release_id && row.id !== batch.work_order_id));
        } catch (failure) {
            if (!controller.signal.aborted) setError(failure.message);
        } finally {
            lookupBusy.current = false;
            if (!controller.signal.aborted) setReading(false);
        }
    }

    async function selectOrder(id) {
        lookupRequest.current?.abort();
        setOrder(id);
        setDemands([]);
        setError('');
        setReading(Boolean(id));
        if (!id) return;
        const controller = new AbortController();
        lookupRequest.current = controller;
        try {
            const { data } = await api(`${base}/catalog?target_order=${id}`, { signal: controller.signal });
            if (controller.signal.aborted) return;
            setDemands((data.demands ?? []).filter((row) => (
                String(row.product_revision_id ?? batch.revision_id) === String(batch.revision_id)
                && String(row.station ?? batch.workstation_id) === String(batch.workstation_id)
            )));
        } catch (failure) {
            if (!controller.signal.aborted) setError(failure.message);
        } finally {
            if (!controller.signal.aborted) setReading(false);
        }
    }

    async function submit(event) {
        event.preventDefault();
        if (mutationBusy.current || reading) return;
        const form = new FormData(event.currentTarget);
        const fields = Object.fromEntries(form);
        let path = `${base}/batches/${batch?.id}/${kind}`;
        let body = fields;
        if (kind === 'create') path = `${base}/batches`;
        if (kind === 'inspect') body = { ...fields, passed: fields.passed === 'yes' };
        if (kind === 'detach') {
            path = `${base}/bindings/${fields.binding}/detach`;
            body = { serial: fields.serial, code: part.code, station: fields.station, reason: fields.reason };
        }
        if (kind === 'allocate' || kind === 'release') {
            path = `${base}/allocations`;
            body = { batch: batch.id, quantity: fields.quantity, reason: fields.reason };
            if (reservation) body.from = reservation.id;
            if (kind === 'allocate') {
                const demand = demands[fields.demand];
                if (!demand) return;
                Object.assign(body, { target_order: demand.target_order, release: demand.release, step: demand.step, feeder: demand.key });
            }
        }
        if (['create', 'allocate', 'release'].includes(kind)) {
            const payload = JSON.stringify(body);
            if (submission.current?.payload !== payload) submission.current = { payload, id: newOperationId() };
            body.request_id = submission.current.id;
        }
        mutationBusy.current = true;
        setPending(true);
        setBusy(true);
        setError('');
        try {
            const { data } = await api(path, { method: 'POST', body });
            onDone(data);
        } catch (failure) {
            setError(failure.message);
        } finally {
            mutationBusy.current = false;
            setPending(false);
            setBusy(false);
        }
    }

    const bindings = (lookup?.bindings ?? []).filter((row) => !row.detached_at);
    const stations = (batch?.workstations ?? []).filter((row) =>
        part?.target_line_id != null && String(row.line_id) === String(part.target_line_id));
    const blocked = (kind === 'create' && (!catalog?.options?.length || !catalog?.locations?.length))
        || (kind === 'allocate' && !demands.length) || (kind === 'detach' && (!bindings.length || !stations.length));
    return (
        <form className="mes-form mes-numeric" onSubmit={submit}>
            {batch && <p className="mes-muted break-all">{batch.code} · {batch.item} {batch.revision}</p>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <fieldset className="mes-form" disabled={pending}>
                {kind === 'create' && (
                    <>
                        <Select label="预装件、版本及支线" name="option" required defaultValue="">
                            <option value="" disabled>{catalog ? '请选择预装件' : '正在读取预装目录…'}</option>
                            {(catalog?.options ?? []).map((row) => <option key={row.option} value={row.option}>{row.item_code} · {row.revision} · {row.station_name}</option>)}
                        </Select>
                        <Select label="交接库位" name="location" required defaultValue="">
                            <option value="" disabled>请选择库位</option>
                            {(catalog?.locations ?? []).map((row) => <option key={row.id} value={row.id}>{row.code} {row.name}</option>)}
                        </Select>
                        {catalog && blocked && <InlineAlert tone="warning">请确认已有预装工艺和启用的交接库位。</InlineAlert>}
                    </>
                )}
                {kind === 'receive' && <Input autoFocus label="完工 SN / PSN" name="serial" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} scanner required />}
                {kind === 'inspect' && (
                    <>
                        <Select label="检验结论" name="passed" defaultValue="" required>
                            <option value="" disabled>请选择结论</option><option value="yes">合格放行</option><option value="no">不合格拒收</option>
                        </Select>
                        <Input label="检验记录" name="note" maxLength={1500} required />
                    </>
                )}
                {kind === 'allocate' && (
                    <>
                        <Input label="主工单号" value={orderNo} onChange={(event) => setOrderNo(event.target.value)} maxLength={120} />
                        <Button variant="secondary" disabled={reading || !orderNo.trim()} onClick={findOrder}>查找主工单</Button>
                        <Select label="主工单" value={order} onChange={(event) => selectOrder(event.target.value)} required>
                            <option value="">请选择已下达工单</option>
                            {orders.map((row) => <option key={row.id} value={row.id}>{row.order_no}</option>)}
                        </Select>
                        <Select key={order} label="主工单工序及预装需求" name="demand" defaultValue="" required>
                            <option value="" disabled>{reading ? '正在查询…' : '请选择需求'}</option>
                            {demands.map((row, index) => <option key={`${row.step}-${row.key}`} value={index}>工序 {row.step} · {row.label ?? row.key}</option>)}
                        </Select>
                        {order && !reading && !demands.length && <InlineAlert tone="warning">该工单没有与本批次匹配的预装需求。</InlineAlert>}
                    </>
                )}
                {kind === 'detach' && (
                    <>
                        <p>预装单件 <strong>{part.code}</strong></p>
                        <Select label="实际安装记录" name="binding" defaultValue="" required>
                            <option value="" disabled>{lookup ? '请选择安装记录' : '正在查询安装记录…'}</option>
                            {bindings.map((row) => <option key={row.id} value={row.id}>记录 #{row.id} · 工序 {row.step_no}</option>)}
                        </Select>
                        <Input label="主机 SN / PSN" name="serial" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
                        <Select label="拆除工位" name="station" defaultValue={stations.length === 1 ? stations[0].id : ''} required>
                            <option value="" disabled>请选择返工工位</option>
                            {stations.map((row) => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
                        </Select>
                        {lookup && blocked && <InlineAlert tone="warning">未找到可操作的安装记录或工位，请核对主工单产线权限。</InlineAlert>}
                    </>
                )}
                {['create', 'allocate', 'release'].includes(kind) && (
                    <Input label={kind === 'create' ? '批次数量' : '调配数量'} name="quantity" type="number" min="1"
                        max={kind === 'create' ? 9999 : reservation?.remaining_qty ?? batch.available} defaultValue="1" required />
                )}
                {['allocate', 'release', 'detach'].includes(kind) && <Input label="作业原因" name="reason" maxLength={kind === 'detach' ? 1000 : 1500} required />}
                <Button type="submit" disabled={pending || blocked || reading}>{pending ? '正在提交…' : actions[kind]}</Button>
            </fieldset>
        </form>
    );
}

export default function PreassemblyPage() {
    const { toast } = useToast();
    const { can } = useAuth();
    const plan = can('view work orders') && ['create work orders', 'edit work orders', 'execution.supervise'].some(can);
    const allowed = {
        create: plan && can('create work orders'), allocate: plan, release: plan,
        receive: can('execution.operate'), inspect: can('execution.quality'), detach: can('execution.operate'),
    };
    const [tab, setTab] = useState('batches');
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [refresh, setRefresh] = useState(0);
    const [result, setResult] = useState(null);
    const [error, setError] = useState('');
    const [action, setAction] = useState(null);
    const [busy, setBusy] = useState(false);
    const [expanded, setExpanded] = useState(null);
    const searchText = search.trim();

    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        setResult(null);
        setError('');
        const query = new URLSearchParams({ page, per_page: 12 });
        if (status) query.set('status', status);
        if (searchText) {
            query.set('q', searchText);
            query.set('tab', tab);
        }

        async function load() {
            const response = await api(`${base}/batches?${query}`, { signal });
            const rows = await Promise.all(response.data.map(async (batch) => {
                if (tab === 'batches') return batch;
                const { data } = await api(`${base}/batches/${batch.id}`, { signal });
                return data;
            }));
            if (!signal.aborted) setResult({ rows, lastPage: response.meta?.last_page ?? 1 });
        }

        load().catch((failure) => { if (!signal.aborted) setError(failure.message); });
        return () => controller.abort();
    }, [page, status, tab, searchText, refresh]);

    const active = tab === 'batches' && result?.rows.find((batch) => batch.id === expanded);
    useEffect(() => {
        if (!active || active.parts) return;
        const controller = new AbortController();
        const { signal } = controller;
        setError('');
        api(`${base}/batches/${active.id}`, { signal }).then(({ data }) => {
            if (!signal.aborted) setResult((previous) => previous && {
                ...previous, rows: previous.rows.map((row) => row.id === active.id ? { ...data, parts: data.parts ?? [] } : row),
            });
        }).catch((failure) => { if (!signal.aborted) setError(failure.message); });
        return () => controller.abort();
    }, [active]);

    const matches = (...values) => !searchText || values.some((value) => String(value ?? '').toLowerCase().includes(searchText.toLowerCase()));
    const parts = result?.rows.flatMap((batch) => (batch.parts ?? []).filter((part) => matches(part.code, part.serial_no, part.psn, batch.code)).map((part) => ({ part, batch }))) ?? [];
    const reservations = result?.rows.flatMap((batch) => (batch.reservations ?? [])
        .filter((row) => matches(row.target_order_no, row.release_id, row.feeder_key, batch.code)).map((row) => ({ row, batch }))) ?? [];

    function finish(data) {
        toast(action.kind === 'receive' && data?.part?.code ? `已入台账 · ${data.part.code}` : `${actions[action.kind]}已完成`, { tone: 'ok' });
        setAction(null);
        setRefresh((value) => value + 1);
        if (action.kind === 'create') {
            setTab('batches');
            setSearch('');
            setStatus('');
            setPage(1);
        }
    }

    return (
        <PageTransition className="mes-stack">
            <header className="mes-page-heading mes-page-heading--row">
                <h1>预装作业</h1>
                {allowed.create && <Button onClick={() => setAction({ kind: 'create' })}><Plus size={18} />新建通用预装批次</Button>}
            </header>
            <Card className="grid grid-cols-1 gap-4">
                <AnimatedTabs id="preassembly" label="预装台账" tabs={tabs} value={tab} onChange={(value) => {
                    setTab(value);
                    setExpanded(null);
                    setPage(1);
                }} />
                <div className="flex flex-wrap gap-3">
                    <Input label={tab === 'batches' ? '搜索批次号' : tab === 'parts' ? '搜索 PA-U / SN / PSN' : '搜索批次、主工单号或需求项'} type="search" value={search} maxLength={tab === 'parts' ? UNIT_IDENTIFIER_MAX_LENGTH : 120}
                        onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                    <Select label="批次状态" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}>
                        <option value="">全部状态</option>
                        {Object.entries(states).map(([key, [label]]) => <option key={key} value={key}>{label}</option>)}
                    </Select>
                </div>
            </Card>
            {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRefresh(refresh + 1)}>重试</Button>}>{error}</InlineAlert>}
            {!result && !error && <p role="status" className="mes-loading">正在读取预装台账…</p>}
            <AnimatePresence initial={false} mode="wait">
                <motion.div key={tab} id={`preassembly-panel-${tab}`} role="tabpanel" aria-labelledby={`preassembly-tab-${tab}`}
                    className="mes-stack mes-numeric" initial={{ opacity: 0 }} animate={{ opacity: 1 }} exit={{ opacity: 0 }} transition={{ duration: 0.15 }}>
                    {tab === 'batches' && result?.rows.map((batch) => {
                        const [label, tone] = states[batch.status] ?? [batch.status, 'neutral'];
                        return (
                            <Card key={batch.id} title={batch.code} actions={<Badge tone={tone}>{label}</Badge>}>
                                <div className="grid gap-3">
                                    <p>{batch.item} · 版本 {batch.revision} · 库位 {batch.location_code || '未设置'}</p>
                                    <p>已接收 {batch.received} / {batch.quantity} 件 · 可分配 {batch.available} 件</p>
                                    <AnimatedProgressBar value={Number(batch.received)} max={Number(batch.quantity)} label="入台账进度" />
                                    {batch.inspection_note && <p>检验记录 · {batch.inspection_note}</p>}
                                    <BatchActions batch={batch} open={setAction} allowed={allowed} />
                                    <div className="mes-button-row">
                                        <Link className="mes-button mes-button--ghost" to={`/orders/${batch.work_order_id}`}>支线工单</Link>
                                        <Button variant="ghost" aria-expanded={expanded === batch.id} onClick={() => setExpanded(expanded === batch.id ? null : batch.id)}>预装单件与标签</Button>
                                    </div>
                                    {expanded === batch.id && !batch.parts && !error && <p role="status">正在读取本批次单件…</p>}
                                    {expanded === batch.id && batch.parts && (batch.parts.length ? batch.parts.map((part) => (
                                        <div key={part.id} className="grid gap-2 border-t border-slate-200 py-2">
                                            <strong>{part.code}</strong><PartActions part={part} batch={batch} open={setAction} allowed={allowed} />
                                        </div>
                                    )) : <p className="mes-muted">本批次暂无接收单件。</p>)}
                                </div>
                            </Card>
                        );
                    })}
                    {tab === 'parts' && parts.map(({ part, batch }) => (
                        <Card key={part.id} title={part.code} actions={<Badge tone={part.detached_at ? 'warning' : part.bound_at ? 'teal' : 'neutral'}>{part.detached_at ? '已拆除' : part.bound_at ? '已绑定' : '未绑定'}</Badge>}>
                            <p className="mb-3">{batch.code} · 来源 {part.serial_no ?? part.psn ?? '—'} · 接收 {formatDateTime(part.recorded_at)}</p>
                            <PartActions part={part} batch={batch} open={setAction} allowed={allowed} />
                        </Card>
                    ))}
                    {tab === 'allocations' && reservations.map(({ row: reservation, batch }) => (
                        <Card key={reservation.id} title={`主工单 ${reservation.target_order_no ?? '未标明'} · 工序 ${reservation.step_no}`}>
                            <p className="mb-3">{batch.code} · {reservation.feeder_key} · 剩余预留 {reservation.remaining_qty} 件</p>
                            {allowed.allocate && reservation.remaining_qty > 0 && <div className="mes-button-row">
                                <Button variant="secondary" onClick={() => setAction({ kind: 'allocate', batch, reservation })}>调配至另一需求</Button>
                                <Button variant="secondary" onClick={() => setAction({ kind: 'release', batch, reservation })}>{actions.release}</Button>
                            </div>}
                        </Card>
                    ))}
                    {result && !(tab === 'batches' ? result.rows.length : tab === 'parts' ? parts.length : reservations.length) && <EmptyState title="暂无匹配记录" />}
                </motion.div>
            </AnimatePresence>
            {result && (result.lastPage > 1 || page > 1) && (
                <nav className="mes-button-row mes-numeric justify-end" aria-label="预装分页">
                    <Button variant="secondary" disabled={page === 1} onClick={() => setPage(page - 1)}>上一页</Button>
                    <span>第 {page} 页 / 共 {result.lastPage} 页</span>
                    <Button variant="secondary" disabled={page >= result.lastPage} onClick={() => setPage(page + 1)}>下一页</Button>
                </nav>
            )}
            <AnimatedDrawer open={Boolean(action && allowed[action.kind])} title={actions[action?.kind]} onClose={() => { if (!busy) setAction(null); }}>
                {action && allowed[action.kind] && <BatchForm action={action} setBusy={setBusy} onDone={finish} />}
            </AnimatedDrawer>
        </PageTransition>
    );
}
