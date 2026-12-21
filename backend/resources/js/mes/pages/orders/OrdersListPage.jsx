import React, { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { AnimatePresence, motion } from 'motion/react';
import {
    ArrowLeftRight, ClipboardCheck, ClipboardList, FileText, Inbox, LayoutGrid, List, PackageCheck, Plus, RefreshCw, Search, Wrench,
} from 'lucide-react';
import { api, MES_API } from '../../lib/api.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { AnimatedDrawer, AnimatedProgressBar, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import ContextMenu, { useContextMenu } from '../../components/workbench/ContextMenu.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { useAuth } from '../../lib/auth.jsx';
import { canAccessPage, pages } from '../../lib/navigation.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';
import { usePolledResource, useRealtimeNudge } from '../../lib/realtime.js';
import { ChangeRequestsPanel } from './WorkOrderControlDrawer.jsx';

const statuses = {
    pending: ['待接单', 'warning'],
    accepted: ['已接单', 'info'],
    in_progress: ['生产中', 'teal'],
    paused: ['已暂停', 'warning'],
    blocked: ['异常阻塞', 'danger'],
    change_hold: ['变更冻结', 'warning'],
    rejected: ['已驳回', 'danger'],
    completed: ['已完工', 'ok'],
    cancelled: ['已取消', 'neutral'],
};
const statusValues = {
    pending: 'PENDING', accepted: 'ACCEPTED', in_progress: 'IN_PROGRESS', paused: 'PAUSED',
    blocked: 'BLOCKED', change_hold: 'CHANGE_HOLD', rejected: 'REJECTED', completed: 'DONE', cancelled: 'CANCELLED',
};
const orderStatus = (value) => value === 'DONE' ? 'completed' : value?.toLowerCase();

function fetchTraveler(orderId, signal) {
    const path = `${MES_API}/orders/${orderId}/traveler`;
    return api(path, { signal });
}

function OrderProgress({ order }) {
    const done = Number(order.produced_qty ?? 0);
    const total = Number(order.planned_qty ?? 0);
    return (
        <div className="mes-numeric grid min-w-28 gap-1.5">
            <span>{done} / {total} 台</span>
            <AnimatedProgressBar value={done} max={total} label={`${order.order_no} 完工进度`} />
        </div>
    );
}

export function OrderStatusBadge({ status }) {
    if (!status) return null;
    const [label, tone] = statuses[orderStatus(status)] ?? [status, 'neutral'];
    return <Badge tone={tone}>{label}</Badge>;
}

function OrderState({ order }) {
    const [label, tone] = statuses[orderStatus(order.status)] ?? [order.status, 'neutral'];
    const held = order.held_qty;
    const version = order.route_version;
    return (
        <div className="mes-numeric flex flex-wrap gap-1.5">
            <Badge tone={tone}>{label}</Badge>
            {held > 0 && <Badge tone="danger">冻结 {held} 台</Badge>}
            {Number(order.open_shortages_count) > 0 &&
                <Badge tone="warning">带欠料 {order.open_shortages_units} 台 / {order.open_shortages_count} 项</Badge>}
            {version != null && <Badge>路线 V{version}</Badge>}
            {!order.execution_release_id && <Badge>路线未下达</Badge>}
        </div>
    );
}

const readinessStates = {
    ready: ['齐套', 'ok'],
    awaiting_line_sign: ['仓库已发待签收', 'warning'],
    awaiting_warehouse_issue: ['待仓库发料', 'info'],
    warehouse_shortage: ['库存短缺', 'danger'],
};
const trackingLabels = { serial: '序列号', batch: '批次', none: '免追溯' };
const readinessColumns = [
    { key: 'step_no', label: '工序' },
    { key: 'material_code', label: '物料 / 版本', render: (item) => <>
        <strong>{item.material_code}</strong>{item.material_revision && ` · ${item.material_revision}`}
        {item.material_name && <p className="mes-muted">{item.material_name}</p>}
    </> },
    { key: 'tracking_type', label: '追溯方式', value: (item) => trackingLabels[item.tracking_type] ?? '—' },
    { key: 'required_qty', label: '需求量', numeric: true },
    { key: 'installed_qty', label: '已安装', numeric: true },
    { key: 'authorized_short_qty', label: '已放行欠料', numeric: true },
    { key: 'signed_available_qty', label: '已签收可用', numeric: true },
    { key: 'issued_unsigned_qty', label: '已发未签收', numeric: true },
    { key: 'warehouse_available_qty', label: '仓库可用', numeric: true },
    { key: 'status', label: '齐套状态', render: (item) => {
        const [label, tone] = readinessStates[item.status] ?? ['待核对', 'neutral'];
        return <Badge tone={tone}>{label}</Badge>;
    } },
];

const consumableColumns = [
    ...readinessColumns.filter(({ key }) => ['step_no', 'material_code', 'required_qty'].includes(key)),
    { key: 'issued_qty', label: '已发料', numeric: true },
    { key: 'signed_qty', label: '已签收', numeric: true },
    ...readinessColumns.filter(({ key }) => ['warehouse_available_qty', 'status'].includes(key)),
];

function readinessGroups(items) {
    const groups = new Map();
    for (const item of items) {
        const key = item.step_no;
        if (!groups.has(key)) groups.set(key, { step_no: key, step_name: item.step_name, items: [] });
        groups.get(key).items.push(item);
    }
    return [...groups.values()].sort((a, b) => a.step_no - b.step_no);
}

export function OrderReadiness({ orderId, collapsible = false, revision = 0 }) {
    const auth = useAuth();
    const [expanded, setExpanded] = useState(!collapsible);
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/orders/${orderId}/readiness`, { signal }), {
        deps: [orderId, revision], intervalMs: 0,
    });
    const data = resource.data?.data;
    const items = data?.items ?? data?.steps?.flatMap((step) => step.items) ?? [];
    const steps = data?.steps?.length ? data.steps : readinessGroups(items);
    const consumables = data?.consumables ?? [];
    const rowKey = (row) => [row.release_id, row.step_no, row.material_id ?? row.material_code, row.material_revision].join(':');
    const pending = items.filter((item) => item.status !== 'ready').length;
    return <div className="mes-form">
        <div className="mes-button-row">
            {collapsible && <Button variant="secondary" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>齐套诊断</Button>}
            {resource.loading && <span role="status">正在核对工单齐套情况…</span>}
            {resource.data && <Badge tone={pending ? 'warning' : 'ok'}>已齐套 {items.length - pending} / {items.length} 项</Badge>}
            {Number(resource.data?.data?.pending_sign_count) > 0 &&
                <Badge tone="warning">待签收 {resource.data.data.pending_sign_count} 笔</Badge>}
            {canAccessPage(pages.issues, auth) && <Link className="mes-button mes-button--secondary" to={`/warehouse/issues?work_order_id=${orderId}`}>查看工单领退料单</Link>}
            <Button variant="ghost" disabled={resource.loading} onClick={resource.refresh}>刷新诊断</Button>
        </div>
        {resource.error && <InlineAlert tone="danger">读取齐套诊断失败，请刷新诊断后重试。</InlineAlert>}
        {expanded && resource.data && <>
            {!steps.length && <p className="mes-muted">本工单无扫码安装件。</p>}
            {steps.map((step) => <Card key={`${step.release_id ?? ''}:${step.step_no}`}
                title={`工序 ${step.step_no} · ${step.step_name || '未命名工序'}`}>
                <DataTable label="工单齐套诊断" rows={step.items} columns={readinessColumns} searchable={false} rowKey={rowKey} />
            </Card>)}
            {consumables.length > 0 && <Card title="一般件齐套情况">
                <DataTable label="一般件齐套诊断" rows={consumables} columns={consumableColumns} searchable={false} rowKey={rowKey} />
            </Card>}
        </>}
    </div>;
}

function orderMenu(order, { navigate, onReadiness }) {
    return [
        { label: order.order_no },
        { t: '打开电子流转卡', Icon: FileText, r: '双击', onClick: () => navigate(`/orders/${order.id}`) },
        order.execution_release_id && { t: '齐套诊断', Icon: ClipboardCheck, onClick: () => onReadiness(order) },
    ].filter(Boolean);
}

function OrderActions({ order, onReadiness }) {
    return <div className="mes-button-row">
        <Link className="mes-button mes-button--secondary whitespace-nowrap" to={`/orders/${order.id}`}>打开电子流转卡</Link>
        {order.execution_release_id && <Button variant="secondary" onClick={() => onReadiness(order)}>齐套诊断</Button>}
    </div>;
}

export default function OrdersListPage() {
    const auth = useAuth();
    return <OrdersWorkspace key={`${auth.user?.tenant_id ?? 'g'}:${auth.user?.id ?? 'anon'}`} auth={auth} />;
}

function OrdersWorkspace({ auth }) {
    const navigate = useNavigate();
    const canViewChanges = canAccessPage(pages.orders, auth);
    const queueOnly = canViewChanges && !canAccessPage(pages.order, auth);
    const [changeDrawerOpen, setChangeDrawerOpen] = useState(false);

    const canIssues = canAccessPage(pages.issues, auth);
    const canPreassembly = canAccessPage(pages.preassembly, auth);
    const canRelease = canAccessPage(pages.planning, auth) && auth.can('create work orders');
    const goToPlanning = () => navigate(pages.planning.path);

    useWorkbenchCommands([
        canRelease && { id: 'orders:release', group: '生产工单', title: '下达生产工单', icon: Plus, run: goToPlanning },
        canViewChanges && { id: 'orders:changes', group: '生产工单', title: '打开变更审批队列', icon: ArrowLeftRight, shortcut: 'c',
            run: () => setChangeDrawerOpen(true) },
        canIssues && { id: 'orders:issues', group: '生产工单', title: '前往领退料签收', icon: PackageCheck, run: () => navigate('/warehouse/issues') },
        canPreassembly && { id: 'orders:preassembly', group: '生产工单', title: `前往${pages.preassembly.title}`, icon: Wrench, run: () => navigate(pages.preassembly.path) },
    ]);

    return (
        <Workbench
            icon={ClipboardList}
            title="生产工单"
            subtitle={queueOnly ? '在制变更审批' : '工单进度、齐套诊断与电子流转卡'}
            actions={<>
                {canViewChanges && <Button variant="secondary" title="变更审批队列（C）" onClick={() => setChangeDrawerOpen(true)}>变更审批队列</Button>}
                {canIssues && <Link className="mes-button mes-button--secondary" to="/warehouse/issues"><PackageCheck size={14} aria-hidden="true" />领退料签收</Link>}
                {canPreassembly && <Link className="mes-button mes-button--secondary" to={pages.preassembly.path}><Wrench size={14} aria-hidden="true" />半成品与预装</Link>}
                {canRelease && <Button onClick={goToPlanning}><Plus size={15} aria-hidden="true" />下达生产工单</Button>}
            </>}
            bodyClassName="mes-numeric"
        >
            {canViewChanges && <AnimatedDrawer open={changeDrawerOpen} title="在制变更审批队列" size="lg" onClose={() => setChangeDrawerOpen(false)}>
                <ChangeRequestsPanel onSelectOrder={queueOnly ? undefined : (id) => {
                    setChangeDrawerOpen(false);
                    navigate(`/orders/${id}`);
                }} />
            </AnimatedDrawer>}
            {queueOnly
                ? <section className="mes-card"><EmptyState title="可查看变更审批队列" description="查看生产工单明细需要工单查看权限。"
                    actions={<Button variant="secondary" onClick={() => setChangeDrawerOpen(true)}><Inbox size={14} aria-hidden="true" />打开审批队列</Button>} /></section>
                : <OrdersList auth={auth} />}
        </Workbench>
    );
}

function OrdersList({ auth }) {
    const navigate = useNavigate();
    const menu = useContextMenu();
    const [draft, setDraft] = useState('');
    const [search, setSearch] = useState('');
    const [line, setLine] = useState('');
    const [status, setStatus] = useState('');
    const [view, setView] = useState('table');
    const [page, setPage] = useState(1);
    const [result, setResult] = useState(null);
    const [lines, setLines] = useState({});
    const [diagnosis, setDiagnosis] = useState(null);
    const [error, setError] = useState('');
    const [retry, setRetry] = useState(0);

    useRealtimeNudge(mesRealtime(auth.user, 'orders'), () => setRetry((v) => v + 1), { enabled: Boolean(auth.user?.id) });

    useEffect(() => {
        if (!auth.user?.id) return;
        const controller = new AbortController();
        api(`${MES_API}/planning/options`, { signal: controller.signal }).then(({ data }) => {
            if (!controller.signal.aborted) setLines((old) => ({
                ...old, ...Object.fromEntries((data.lines ?? []).map((item) => [item.id, item.name ?? item.code])),
            }));
        }).catch(() => {});
        return () => controller.abort();
    }, [auth.user?.id, auth.user?.tenant_id]);

    useEffect(() => {
        if (!auth.user?.id) return;
        const controller = new AbortController();
        const { signal } = controller;
        const query = new URLSearchParams({ page, per_page: 12 });
        if (line) query.set('line_id', line);
        if (status) query.set('status', statusValues[status]);
        if (search) query.set('search', search);
        const queryKey = query.toString();
        setResult((previous) => previous?.queryKey === queryKey ? previous : null);
        setError('');

        const fetchOrders = async () => {
            const serial = search && page === 1
                ? api(`${MES_API}/trace/search?${new URLSearchParams({ type: 'serial', q: search })}`, { signal })
                    .catch(() => null)
                : null;
            const [response, match] = await Promise.all([api(`${MES_API}/orders?${query}`, { signal }), serial]);
            const rows = [...response.data];
            const orderId = match?.data?.unit?.order_id;
            if (orderId && !rows.some((row) => String(row.id) === String(orderId))) {
                const traveler = await fetchTraveler(orderId, signal).catch(() => null);
                const order = traveler?.data?.order;
                if (order && (!line || String(order.line?.id) === line) && (!status || orderStatus(order.status) === status)) {
                    const detail = traveler.data;
                    rows.unshift({ ...order, held_qty: detail.units?.filter((unit) => unit.status === 'blocked').length,
                        route_version: detail.route?.route_version ?? detail.route?.version,
                        open_shortages_count: detail.open_shortages_count, open_shortages_units: detail.open_shortages_units });
                }
            }
            if (signal.aborted) return;
            setLines((old) => ({
                ...old, ...Object.fromEntries(rows.filter((row) => row.line).map((row) => [row.line.id, row.line.name ?? row.line.code])),
            }));
            setResult({ queryKey, rows, lastPage: response.meta?.last_page ?? 1 });
        };
        fetchOrders().catch((failure) => { if (!signal.aborted) setError(failure.message); });
        return () => controller.abort();
    }, [auth.user?.id, auth.user?.tenant_id, line, status, search, page, retry]);

    const product = (row) => row.product_type ?? row.productType;
    const menuFor = (row) => orderMenu(row, { navigate, onReadiness: setDiagnosis });
    const rowProps = (row) => {
        const items = menuFor(row);
        return {
            tabIndex: 0,
            title: '双击打开电子流转卡；右键或 Shift+F10 打开操作菜单',
            onContextMenu: (event) => menu.open(event, items),
            onKeyDown: (event) => { if (event.target === event.currentTarget) menu.keyboard(items)(event); },
            onDoubleClick: (event) => {
                if (!event.target.closest?.('button, a, input, select, textarea, label')) navigate(`/orders/${row.id}`);
            },
        };
    };
    const filtered = Boolean(search || line || status);

    useWorkbenchCommands([
        { id: 'orders:refresh', group: '生产工单', title: '刷新工单列表', icon: RefreshCw, shortcut: 'r', run: () => setRetry((v) => v + 1) },
        { id: 'orders:view-table', group: '生产工单', title: '以表格显示', icon: List, hint: view === 'table' ? '当前' : undefined, run: () => setView('table') },
        { id: 'orders:view-cards', group: '生产工单', title: '以卡片显示', icon: LayoutGrid, hint: view === 'cards' ? '当前' : undefined, run: () => setView('cards') },
    ]);

    function clearFilters() {
        setDraft('');
        setSearch('');
        setLine('');
        setStatus('');
        setPage(1);
    }

    return (
        <>
            <section className="mes-card">
                <form className="ws-toolbar" role="search" onSubmit={(event) => {
                    event.preventDefault();
                    setPage(1);
                    setSearch(draft.trim());
                }}>
                    <Input label="工单、产品或 SN" value={draft} onChange={(event) => {
                        setDraft(event.target.value);
                        if (!event.target.value) { setSearch(''); setPage(1); }
                    }} type="search" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} placeholder="工单号、产品名称或完整 SN / PSN" />
                    <Button type="submit"><Search size={14} aria-hidden="true" />搜索</Button>
                    <Select label="产线" value={line} onChange={(event) => { setLine(event.target.value); setPage(1); }}>
                        <option value="">全部产线</option>
                        {Object.entries(lines).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
                    </Select>
                    <Select label="工单状态" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}>
                        <option value="">全部状态</option>
                        {Object.entries(statuses).map(([key, [label]]) => <option key={key} value={key}>{label}</option>)}
                    </Select>
                    <div className="mes-button-row sm:ml-auto" role="group" aria-label="显示方式">
                        <Button variant="ghost" title="刷新工单列表（R）" aria-label="刷新工单列表" onClick={() => setRetry((v) => v + 1)}><RefreshCw size={14} aria-hidden="true" /></Button>
                        <Button variant={view === 'table' ? 'primary' : 'secondary'} aria-pressed={view === 'table'} onClick={() => setView('table')}><List size={14} aria-hidden="true" />表格</Button>
                        <Button variant={view === 'cards' ? 'primary' : 'secondary'} aria-pressed={view === 'cards'} onClick={() => setView('cards')}><LayoutGrid size={14} aria-hidden="true" />卡片</Button>
                    </div>
                </form>
            </section>
            {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRetry(retry + 1)}>重试</Button>}>{error}</InlineAlert>}
            {!result && !error && <p className="mes-loading" role="status">正在读取工单…</p>}
            {result?.rows.length === 0 && <section className="mes-card"><EmptyState title="未找到工单" description="可以清除筛选，或检查工单号和序列号。"
                actions={filtered ? <Button variant="secondary" onClick={clearFilters}>清除筛选</Button> : undefined} /></section>}
            {result?.rows.length > 0 && (
                <AnimatePresence initial={false} mode="wait">
                    <motion.div key={view} initial={{ opacity: 0 }} animate={{ opacity: 1 }} exit={{ opacity: 0 }} transition={{ duration: 0.14 }}>
                        {view === 'table' ? (
                            <div className="mes-table">
                                <div className="mes-table__scroll">
                                    <table aria-label="生产工单">
                                        <thead><tr>{['工单号', '产品', '产线', '完工进度', '状态', ''].map((label) => <th key={label} scope="col">{label}</th>)}</tr></thead>
                                        <tbody>{result.rows.map((row) => (
                                            <tr key={row.id} {...rowProps(row)}>
                                                <td className="mes-mono font-semibold">{row.order_no}</td>
                                                <td>{product(row)?.name ?? product(row)?.code ?? '—'}</td>
                                                <td>{row.line?.name ?? '—'}</td>
                                                <td><OrderProgress order={row} /></td>
                                                <td><OrderState order={row} /></td>
                                                <td><OrderActions order={row} onReadiness={setDiagnosis} /></td>
                                            </tr>
                                        ))}</tbody>
                                    </table>
                                </div>
                            </div>
                        ) : (
                            <StaggerList className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,17rem),1fr))] gap-4">
                                {result.rows.map((row) => (
                                    <StaggerItem key={row.id}>
                                        <Card title={<span className="mes-mono">{row.order_no}</span>} className="mes-numeric h-full"
                                            onContextMenu={(event) => menu.open(event, menuFor(row))}>
                                            <div className="grid gap-3">
                                                <p>{product(row)?.name ?? product(row)?.code} · {row.line?.name ?? '未分配产线'}</p>
                                                <OrderState order={row} />
                                                <OrderProgress order={row} />
                                                <OrderActions order={row} onReadiness={setDiagnosis} />
                                            </div>
                                        </Card>
                                    </StaggerItem>
                                ))}
                            </StaggerList>
                        )}
                    </motion.div>
                </AnimatePresence>
            )}
            <AnimatedDrawer open={Boolean(diagnosis)} size="xl" title={`齐套诊断 · ${diagnosis?.order_no ?? ''}`} onClose={() => setDiagnosis(null)}>
                {diagnosis && <OrderReadiness orderId={diagnosis.id} />}
            </AnimatedDrawer>
            <ContextMenu {...menu.props} />
            {result && (result.lastPage > 1 || page > 1) && (
                <nav className="mes-button-row mes-numeric justify-end" aria-label="工单分页">
                    <Button variant="secondary" disabled={page === 1} onClick={() => setPage(page - 1)}>上一页</Button>
                    <span>第 {page} 页 / 共 {result.lastPage} 页</span>
                    <Button variant="secondary" disabled={page >= result.lastPage} onClick={() => setPage(page + 1)}>下一页</Button>
                </nav>
            )}
        </>
    );
}
