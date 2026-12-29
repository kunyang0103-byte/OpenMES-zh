import React, { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
    ArrowLeftRight, Layers, Link2, PackageCheck, PackageOpen, Plus, Printer, RefreshCw, ScanLine, ShieldCheck, Tag, Undo2, Unlink, Wrench,
} from 'lucide-react';
import { useAuth } from '../../lib/auth.jsx';
import { formatDateTime } from '../../lib/format.js';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import { pages } from '../../lib/navigation.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { AnimatedDrawer, AnimatedProgressBar, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import ContextMenu, { useContextMenu } from '../../components/workbench/ContextMenu.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';
import SemiFinishedLedger from './SemiFinishedLedger.jsx';

const base = `${MES_API}/preassembly`;
const tabs = [
    { value: 'semi_finished', label: '半成品入库与库存台账', icon: PackageCheck },
    { value: 'batches', label: '预装批次 PA-B-*', icon: Layers },
    { value: 'parts', label: '预装单件 PA-U-*', icon: Tag },
    { value: 'allocations', label: '工单预留分配', icon: Link2 },
];
const states = { open: ['接收中', 'teal'], inspection: ['待质量放行', 'warning'], released: ['已放行', 'ok'], rejected: ['检验拒收', 'danger'] };
const feederLabels = new Map([['install', '装机'], ['preassembly', '预装'], ['mount', '装配']]);

function feederLabel({ feeder_label, feeder_key }) {
    const label = feeder_label?.trim();
    const key = label || feeder_key?.trim();
    return feederLabels.get(key?.toLowerCase()) || label || (key ? `预装需求（${key}）` : '预装需求');
}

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

function partLabelUrl(part) {
    return appPath(part.label_url ?? `${base}/labels/${encodeURIComponent(part.code)}`);
}

function PartActions({ part, batch, open, allowed }) {
    return (
        <div className="mes-button-row">
            {allowed.detach && part.bound_at && !part.detached_at && <Button variant="secondary" onClick={() => open({ kind: 'detach', batch, part })}>{actions.detach}</Button>}
            <a className="mes-button mes-button--secondary" href={partLabelUrl(part)} target="_blank" rel="noreferrer">
                <Printer size={14} aria-hidden="true" />打印预装 SVG 标签
            </a>
        </div>
    );
}

function BatchForm({ action, onDone, setBusy }) {
    const { kind, batch, part, reservation } = action;
    const [catalog, setCatalog] = useState(null);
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
        if (kind === 'create') api(`${base}/catalog`, { signal: controller.signal }).then(({ data }) => {
            if (!controller.signal.aborted) setCatalog(data);
        }).catch((failure) => { if (!controller.signal.aborted) setError(failure.message); });
        return () => {
            controller.abort();
            request.current?.abort();
            lookupRequest.current?.abort();
        };
    }, [kind]);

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
        if (mutationBusy.current || reading || (kind === 'detach' && blocked)) return;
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

    const binding = part?.binding ?? {};
    const bindingId = binding.id ?? part?.binding_id;
    const stepNo = binding.step_no ?? part?.step_no;
    const stations = (batch?.workstations ?? []).filter((row) =>
        part?.target_line_id != null && String(row.line_id) === String(part.target_line_id));
    const installedAt = stations.find((row) => String(row.id) === String(binding?.workstation_id));
    const locations = (catalog?.locations ?? []).filter((row) => !row.is_quarantine);
    const blocked = (kind === 'create' && (!catalog?.options?.length || !locations.length))
        || (kind === 'allocate' && !demands.length) || (kind === 'detach' && (!bindingId || !stations.length));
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
                            {locations.map((row) => <option key={row.id} value={row.id}>{row.code} {row.name}</option>)}
                        </Select>
                        {catalog && blocked && <InlineAlert tone="warning">请确认已有预装工艺和已启用的非隔离交接库位。</InlineAlert>}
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
                        <Select label="实际安装记录" name="binding" defaultValue={bindingId ?? ''} required>
                            {bindingId ? <option value={bindingId}>{[
                                `记录 #${bindingId}`, binding.order_no, binding.serial_no || binding.psn,
                                stepNo && `工序 ${stepNo}`, installedAt?.code,
                            ].filter(Boolean).join(' · ')}</option> : <option value="">暂无可用安装记录</option>}
                        </Select>
                        <Input label="主机 SN / PSN" name="serial" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
                        <Select label="拆除工位" name="station" defaultValue={stations.length === 1 ? stations[0].id : ''} required>
                            <option value="" disabled>请选择返工工位</option>
                            {stations.map((row) => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
                        </Select>
                        {blocked && <InlineAlert tone="warning">未找到可操作的安装记录或工位，请刷新批次并核对主工单产线权限。</InlineAlert>}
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
    const [params, setParams] = useSearchParams();
    const tab = tabs.find((item) => item.value === params.get('tab'))?.value ?? 'semi_finished';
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
    const lastSearch = useRef(searchText);

    useEffect(() => {
        if (tab === 'semi_finished') return;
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
            if (signal.aborted) return;
            const rows = await Promise.all(response.data.map(async (batch) => {
                if (tab === 'batches') return batch;
                const { data } = await api(`${base}/batches/${batch.id}`, { signal });
                return data;
            }));
            if (!signal.aborted) setResult({ rows, lastPage: response.meta?.last_page ?? 1 });
        }

        const run = () => load().catch((failure) => { if (!signal.aborted) setError(failure.message); });
        let timer;
        const changed = lastSearch.current !== searchText;
        lastSearch.current = searchText;
        if (changed && (tab === 'parts' || tab === 'allocations')) timer = setTimeout(run, 300);
        else run();
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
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
            selectTab('batches');
            setSearch('');
            setStatus('');
        }
    }

    const navigate = useNavigate();
    const menu = useContextMenu();
    const reload = () => setRefresh((value) => value + 1);

    function selectTab(value) {
        const next = new URLSearchParams(params);
        next.set('tab', value);
        setParams(next, { replace: true });
        setExpanded(null);
        setPage(1);
    }

    useWorkbenchCommands([
        allowed.create && { id: 'preassembly:create', group: pages.preassembly.title, title: actions.create, icon: Plus, shortcut: 'n',
            run: () => setAction({ kind: 'create' }) },
        { id: 'preassembly:refresh', group: pages.preassembly.title, title: tab === 'semi_finished' ? '刷新半成品台账' : '刷新预装台账',
            icon: RefreshCw, shortcut: 'r', run: reload },
    ]);

    function batchMenu(batch) {
        return [
            { label: batch.code },
            allowed.receive && batch.status === 'open' && { t: actions.receive, Icon: ScanLine, onClick: () => setAction({ kind: 'receive', batch }) },
            allowed.inspect && batch.status === 'inspection' && { t: actions.inspect, Icon: ShieldCheck, onClick: () => setAction({ kind: 'inspect', batch }) },
            allowed.allocate && batch.status === 'released' && Number(batch.available) > 0
                && { t: actions.allocate, Icon: Link2, onClick: () => setAction({ kind: 'allocate', batch }) },
            { t: expanded === batch.id ? '收起预装单件' : '预装单件与标签', Icon: PackageOpen, r: '双击',
                onClick: () => setExpanded(expanded === batch.id ? null : batch.id) },
            '-',
            { t: '打开支线工单', Icon: Wrench, onClick: () => navigate(`/orders/${batch.work_order_id}`) },
        ].filter(Boolean);
    }

    function reservationMenu(reservation, batch) {
        if (!allowed.allocate || !(reservation.remaining_qty > 0)) return [];
        return [
            { label: `主工单 ${reservation.target_order_no ?? '未标明'} · 工序 ${reservation.step_no}` },
            { t: '调配至另一需求', Icon: ArrowLeftRight, onClick: () => setAction({ kind: 'allocate', batch, reservation }) },
            { t: actions.release, Icon: Undo2, onClick: () => setAction({ kind: 'release', batch, reservation }) },
        ];
    }

    function partMenu(part, batch) {
        return [
            { label: part.code },
            allowed.detach && part.bound_at && !part.detached_at && { t: actions.detach, Icon: Unlink, danger: true, onClick: () => setAction({ kind: 'detach', batch, part }) },
            { t: '打印预装 SVG 标签', Icon: Printer, onClick: () => window.open(partLabelUrl(part), '_blank', 'noreferrer') },
        ].filter(Boolean);
    }

    const contextProps = (items) => ({
        tabIndex: 0,
        onContextMenu: (event) => menu.open(event, items),
        onKeyDown: (event) => { if (event.target === event.currentTarget) menu.keyboard(items)(event); },
    });
    const total = tab === 'batches' ? result?.rows.length : tab === 'parts' ? parts.length : reservations.length;
    const filtered = Boolean(searchText || status);

    const content = tab === 'semi_finished' ? <SemiFinishedLedger refresh={refresh} reload={reload} /> : (
        <>
            <section className="mes-card">
                <div className="ws-toolbar">
                    <Input label={tab === 'batches' ? '搜索批次号' : tab === 'parts' ? '搜索 PA-U / SN / PSN' : '搜索批次、主工单号或需求项'} type="search" value={search} maxLength={tab === 'parts' ? UNIT_IDENTIFIER_MAX_LENGTH : 120}
                        onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                    <Select label="批次状态" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}>
                        <option value="">全部状态</option>
                        {Object.entries(states).map(([key, [label]]) => <option key={key} value={key}>{label}</option>)}
                    </Select>
                    <div className="mes-button-row sm:ml-auto">
                        {result && <span className="mes-muted text-xs">本页 {total} 条</span>}
                        <Button variant="ghost" title="刷新预装台账（R）" aria-label="刷新预装台账" onClick={reload}><RefreshCw size={14} aria-hidden="true" /></Button>
                    </div>
                </div>
            </section>
            {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRefresh(refresh + 1)}>重试</Button>}>{error}</InlineAlert>}
            {!result && !error && <p role="status" className="mes-loading">正在读取预装台账…</p>}
            {result && total > 0 && (
                <StaggerList className="mes-stack">
                    {tab === 'batches' && result.rows.map((batch) => {
                        const [label, tone] = states[batch.status] ?? [batch.status, 'neutral'];
                        return (
                            <StaggerItem key={batch.id}>
                                <Card title={<span className="mes-mono">{batch.code}</span>} actions={<Badge tone={tone}>{label}</Badge>}
                                    {...contextProps(batchMenu(batch))}
                                    onDoubleClick={(event) => {
                                        if (!event.target.closest?.('button, a, input, select, textarea, label')) setExpanded(expanded === batch.id ? null : batch.id);
                                    }}>
                                    <div className="grid gap-3">
                                        <p>{batch.item} · 版本 {batch.revision} · 库位 {batch.location_code || '未设置'}</p>
                                        <p>已接收 {batch.received} / {batch.quantity} 件 · 可分配 {batch.available} 件</p>
                                        <AnimatedProgressBar value={Number(batch.received)} max={Number(batch.quantity)} label="入台账进度" />
                                        {batch.inspection_note && <p>检验记录 · {batch.inspection_note}</p>}
                                        <BatchActions batch={batch} open={setAction} allowed={allowed} />
                                        <div className="mes-button-row">
                                            <Link className="mes-button mes-button--ghost" to={`/orders/${batch.work_order_id}`}><Wrench size={14} aria-hidden="true" />支线工单</Link>
                                            <Button variant="ghost" aria-expanded={expanded === batch.id} onClick={() => setExpanded(expanded === batch.id ? null : batch.id)}><PackageOpen size={14} aria-hidden="true" />预装单件与标签</Button>
                                        </div>
                                        {expanded === batch.id && !batch.parts && !error && <p role="status">正在读取本批次单件…</p>}
                                        {expanded === batch.id && batch.parts && (batch.parts.length ? batch.parts.map((part) => (
                                            <div key={part.id} className="grid gap-2 border-t border-[var(--rd-line)] py-2">
                                                <strong className="mes-mono">{part.code}</strong><PartActions part={part} batch={batch} open={setAction} allowed={allowed} />
                                            </div>
                                        )) : <p className="mes-muted">本批次暂无接收单件。</p>)}
                                    </div>
                                </Card>
                            </StaggerItem>
                        );
                    })}
                    {tab === 'parts' && parts.map(({ part, batch }) => (
                        <StaggerItem key={part.id}>
                            <Card title={<span className="mes-mono">{part.code}</span>} {...contextProps(partMenu(part, batch))}
                                actions={<Badge tone={part.detached_at ? 'warning' : part.bound_at ? 'teal' : 'neutral'}>{part.detached_at ? '已拆除' : part.bound_at ? '已绑定' : '未绑定'}</Badge>}>
                                <p className="mb-3"><span className="mes-mono">{batch.code}</span> · 来源 <span className="mes-mono">{part.serial_no ?? part.psn ?? '—'}</span> · 接收 {formatDateTime(part.recorded_at)}</p>
                                <PartActions part={part} batch={batch} open={setAction} allowed={allowed} />
                            </Card>
                        </StaggerItem>
                    ))}
                    {tab === 'allocations' && reservations.map(({ row: reservation, batch }) => {
                        const items = reservationMenu(reservation, batch);
                        return (
                            <StaggerItem key={reservation.id}>
                                <Card title={`主工单 ${reservation.target_order_no ?? '未标明'} · 工序 ${reservation.step_no}`} {...(items.length ? contextProps(items) : {})}>
                                    <p className="mb-3"><span className="mes-mono">{batch.code}</span> · {feederLabel(reservation)} · 剩余预留 {reservation.remaining_qty} 件</p>
                                    {allowed.allocate && reservation.remaining_qty > 0 && <div className="mes-button-row">
                                        <Button variant="secondary" onClick={() => setAction({ kind: 'allocate', batch, reservation })}><ArrowLeftRight size={14} aria-hidden="true" />调配至另一需求</Button>
                                        <Button variant="secondary" onClick={() => setAction({ kind: 'release', batch, reservation })}><Undo2 size={14} aria-hidden="true" />{actions.release}</Button>
                                    </div>}
                                </Card>
                            </StaggerItem>
                        );
                    })}
                </StaggerList>
            )}
            {result && !total && (
                <section className="mes-card">
                    <EmptyState title="暂无匹配记录"
                        description={filtered ? '调整搜索或状态筛选后再试。' : tab === 'batches' ? (allowed.create ? '新建一个通用预装批次开始预装。' : '暂无预装批次。') : '先在预装批次中完工接收或分配预留。'}
                        actions={filtered ? <Button variant="secondary" onClick={() => { setSearch(''); setStatus(''); setPage(1); }}>清除筛选</Button>
                            : tab === 'batches' && allowed.create ? <Button onClick={() => setAction({ kind: 'create' })}><Plus size={14} aria-hidden="true" />新建批次</Button> : undefined} />
                </section>
            )}
            {result && (result.lastPage > 1 || page > 1) && (
                <nav className="mes-button-row mes-numeric justify-end" aria-label="预装分页">
                    <Button variant="secondary" disabled={page === 1} onClick={() => setPage(page - 1)}>上一页</Button>
                    <span>第 {page} 页 / 共 {result.lastPage} 页</span>
                    <Button variant="secondary" disabled={page >= result.lastPage} onClick={() => setPage(page + 1)}>下一页</Button>
                </nav>
            )}
            <ContextMenu {...menu.props} />
        </>
    );

    return (
        <Workbench
            icon={Wrench}
            tone="amber"
            title={pages.preassembly.title}
            subtitle="半成品按原 SN 入库与领用，预装件按批次接收与分配"
            views={tabs}
            view={tab}
            viewsId="preassembly"
            viewsLabel="半成品与预装台账"
            onViewChange={selectTab}
            live={busy ? { state: 'busy', label: '正在提交…' } : undefined}
            actions={allowed.create && (
                <Button title="新建通用预装批次（N）" onClick={() => setAction({ kind: 'create' })}><Plus size={15} aria-hidden="true" />新建通用预装批次</Button>
            )}
            bodyClassName="mes-numeric"
        >
            {content}
            <AnimatedDrawer open={Boolean(action && allowed[action.kind])} title={actions[action?.kind]} onClose={() => { if (!busy) setAction(null); }}>
                {action && allowed[action.kind] && <BatchForm action={action} setBusy={setBusy} onDone={finish} />}
            </AnimatedDrawer>
        </Workbench>
    );
}
