import React, { useRef, useState } from 'react';
import { Activity, ArrowRight, CircleAlert, ClipboardList, GitBranch, PackageOpen, RefreshCw, ShieldCheck, TriangleAlert, Wrench } from 'lucide-react';
import { Link } from 'react-router-dom';
import { AnimatedNumber, AnimatedProgressBar, PageTransition, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';
import { roleLabel, useAuth } from '../../lib/auth.jsx';
import { canAccessPage, pages } from '../../lib/navigation.js';
import { usePolledResource } from '../../lib/realtime.js';

const indicators = [
    { key: 'active_work_orders_count', label: '在制工单', icon: ClipboardList, tone: 'teal', page: pages.orders },
    { key: 'good_output_today', label: '当日合格产量', icon: Activity, tone: 'ok', page: pages.wallboard },
    { key: 'open_quality_holds_count', label: '冻结异常', icon: CircleAlert, tone: 'danger', page: pages.quality, tab: 'holds', notice: '需要处置的冻结异常' },
    { key: 'urgent_bad_part_cases_count', label: '待紧急处理的坏件', icon: TriangleAlert, tone: 'danger', page: pages.quality, tab: 'bad-parts', notice: '待紧急处理的坏件' },
    { key: 'open_reworks_count', label: '进行中返工', icon: Wrench, tone: 'warning', page: pages.quality, tab: 'holds', notice: '进行中过程返工单' },
    { key: 'pending_material_vouchers_count', label: '待办发料单', icon: PackageOpen, tone: 'warning', page: pages.issues, notice: '待处理的发料单' },
    { key: 'pending_iqc_inspections_count', label: '待来料检验', icon: ShieldCheck, tone: 'teal', page: pages.quality, tab: 'iqc', notice: '待来料检验' },
    { key: 'pending_route_approvals_count', label: '待审核工艺路线', icon: GitBranch, tone: 'teal', page: pages.routes, notice: '待审核的工艺路线' },
];
const workflow = [pages.products, pages.routes, pages.planning, pages.receiving, pages.issues, pages.preassembly, pages.orders, pages.quality, pages.shipping, pages.trace];
const orderStatuses = { PENDING: '待接单', ACCEPTED: '已接单', IN_PROGRESS: '生产中', BLOCKED: '已冻结', PAUSED: '已暂停', CHANGE_HOLD: '变更冻结', DONE: '已完成' };

function LoadingRows() {
    return <div className="grid gap-5 py-3" aria-hidden="true">
        <span className="mes-skeleton" /><span className="mes-skeleton w-full" /><span className="mes-skeleton" />
    </div>;
}

function UrgentNotices({ data, auth, refresh }) {
    const canAuthorize = ['admin', 'supervisor'].includes(auth.role) || auth.can('execution.supervise') || auth.can('execution.quality');
    const canViewSevereHolds = canAccessPage(pages.quality, auth) && canAuthorize;
    const severeCounts = `致命 ${data?.critical_quality_holds_count ?? 0} · 严重 ${data?.major_quality_holds_count ?? 0}`;
    const [expanded, setExpanded] = useState(false);
    const [rejectId, setRejectId] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const last = useRef(null);
    const pending = useRef(false);

    async function decide(row, reason = null) {
        if (!canAuthorize || pending.current) return;
        if (reason === '') return;
        const action = reason === null ? 'approve' : 'reject';
        const key = JSON.stringify([row.id, action, reason]);
        if (last.current?.key !== key) last.current = { key, id: newOperationId() };
        pending.current = true;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await api(`${MES_API}/orders/units/shortages/${row.id}/${action}`, {
                method: 'POST', body: reason === null ? {} : { reason }, headers: { 'Idempotency-Key': last.current.id },
            });
            setRejectId(null);
            setNotice(`${row.material_code} · ${reason === null ? '已批准放行' : '已驳回欠料申请'}`);
            refresh();
        } catch (failure) {
            const firstError = Object.values(failure.details?.errors ?? {}).flat()[0];
            const message = [firstError, failure.message].find((text) => typeof text === 'string' && /\p{Script=Han}/u.test(text));
            setError(message ?? '审批未完成，请刷新总览后核对。');
        } finally {
            pending.current = false;
            setBusy(false);
        }
    }

    if (!data?.severe_quality_holds_count && !data?.pending_shortage_requests_count && !notice && !error) return null;
    return <Card title="紧急通知" className="grid gap-3">
        {Number(data?.severe_quality_holds_count) > 0 && <InlineAlert tone="danger" title="严重或致命质量异常">
            {canViewSevereHolds ? <Link className="font-semibold underline" to="/quality?tab=holds&severity=severe">
                {severeCounts} · 查看活动冻结
            </Link> : severeCounts}
            {canViewSevereHolds && data.severe_quality_holds?.map((row) => <p className="mt-2 break-words" key={row.id}>
                <strong>{row.severity === 'critical' ? '致命' : '严重'}</strong> · {row.order_no} · {row.unit_label ?? '整批'} · 工序 {row.step_no}
                {' '}· {row.defect_code} {row.defect_name} · {row.reason}
            </p>)}
        </InlineAlert>}
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        {Number(data?.pending_shortage_requests_count) > 0 && <InlineAlert tone="warning" title="待批欠料放行申请">
            <Button variant="secondary" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
                {expanded ? '收起申请明细' : '展开申请明细'}（{data.pending_shortage_requests_count}）
            </Button>
            {expanded && data.pending_shortage_requests_count > 10 && <p>显示最新 10 条，审批后自动刷新。</p>}
            {expanded && data.pending_shortage_requests?.map((row) => <article key={row.id} className="mt-3 grid gap-2 border-t pt-2 break-words">
                <strong>{row.order_no} · {row.unit_label ?? row.sn ?? row.psn} · {row.line_name}</strong>
                <p>工序 {row.step_no} · {row.step_name} · {row.material_code} {row.material_name} {row.material_revision}</p>
                <p>{row.kind === 'deferred_sn' ? '待补录 SN' : '欠料'} {row.qty_short} · {row.reason}</p>
                <p>{row.requested_by_name} · {formatDateTime(row.requested_at)}</p>
                <div className="mes-button-row">
                    {canAuthorize && <>
                        <Button disabled={busy} onClick={() => decide(row)}>批准放行</Button>
                        <Button variant="danger" disabled={busy} onClick={() => setRejectId(rejectId === row.id ? null : row.id)}>驳回</Button>
                    </>}
                    {canAccessPage(pages.order, auth) && <Link className="underline" to={`/orders/${row.work_order_id}?unit_id=${row.serial_unit_id}`}>查看流转卡</Link>}
                </div>
                {canAuthorize && rejectId === row.id && <form className="mes-form" onSubmit={(event) => {
                    event.preventDefault();
                    decide(row, event.currentTarget.elements.reason.value.trim());
                }}>
                    <label>驳回原因<input name="reason" className="mes-input" required maxLength={1500} pattern=".*\S.*" /></label>
                    <Button type="submit" variant="danger" disabled={busy}>确认驳回</Button>
                </form>}
            </article>)}
        </InlineAlert>}
    </Card>;
}

export default function HomeOverviewPage() {
    const auth = useAuth();
    const { user, role, org } = auth;
    const overview = usePolledResource(async ({ signal }) => (
        (await api(`${MES_API}/home`, { signal, cache: 'no-store' })).data
    ), { deps: [user?.id, user?.tenant_id], enabled: Boolean(user?.id), intervalMs: 30_000 });
    const data = overview.data;
    const loading = overview.loading && !data;
    const organization = (typeof org === 'string' ? org : org?.name ?? org?.code) ?? (user?.tenant_id ? `组织 #${user.tenant_id}` : '—');
    const stages = workflow.filter((page) => canAccessPage(page, auth));
    const orders = data?.recent_active_work_orders ?? [];
    const metrics = indicators.map((item) => ({
        ...item, to: canAccessPage(item.page, auth) ? item.page.path + (item.tab ? `?tab=${item.tab}` : '') : null,
    }));
    const pending = metrics.filter(({ key, notice }) => notice && Number(data?.[key]) > 0);

    return <PageTransition className="mes-stack">
        <header className="mes-page-heading mes-page-heading--row">
            <div><h1>生产总览</h1><p>{user?.name ?? user?.username ?? '同事'}，欢迎回来</p></div>
            <div className="flex flex-wrap items-center gap-3 tabular-nums"><Badge tone="teal">{roleLabel(role)}</Badge>
                <span className="break-all font-semibold">{organization}</span><time className="mes-muted">{new Date().toLocaleDateString('zh-CN')}</time>
                <Button variant="secondary" disabled={overview.loading} onClick={overview.refresh}>
                    <RefreshCw size={16} aria-hidden="true" />刷新总览
                </Button>
            </div>
        </header>
        {overview.error && <InlineAlert tone="danger" title="生产总览读取失败" actions={<Button variant="secondary" onClick={overview.refresh}>重试</Button>}>{overview.error.message}</InlineAlert>}
        {loading && <span className="sr-only" role="status">正在读取生产总览</span>}
        <UrgentNotices key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} data={data} auth={auth} refresh={overview.refresh} />
        <StaggerList className="mes-kpi-grid mes-home-kpis">
            {metrics.map(({ key, label, icon: Icon, tone, to }) => <StaggerItem key={key}>
                <Card {...(to ? { as: Link, to } : {})} className={`mes-kpi mes-kpi--${tone}`}>
                    <div className="flex w-full items-center justify-between">
                        <Badge tone={tone}><Icon size={18} aria-hidden="true" /></Badge>
                        {to && <ArrowRight className="mes-muted" size={16} aria-hidden="true" />}
                    </div>
                    <p>{label}</p>
                    {loading ? <span className="mes-skeleton" aria-hidden="true" />
                        : <strong>{data ? <AnimatedNumber value={Number(data[key] ?? 0)} /> : '—'}</strong>}
                </Card>
            </StaggerItem>)}
        </StaggerList>
        {stages.length > 0 && <Card title="端到端业务流程" className="grid gap-3">
            <nav aria-label="端到端业务流程"><ol className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,11rem),1fr))] gap-2 rounded-lg bg-[#10283f] p-3">
                {stages.map(({ icon: Icon, path, title }) => <li key={path}>
                    <Link to={path} className="flex h-full min-h-13 items-center gap-2 rounded-md border border-[#345468] bg-[#17374d] px-3 py-2 text-sm font-semibold text-white hover:border-teal-300 hover:bg-[#1c4758]">
                        <Icon size={19} className="shrink-0 text-teal-300" aria-hidden="true" /><span className="min-w-0 flex-1 truncate">{title}</span><ArrowRight size={14} className="shrink-0 text-teal-300" aria-hidden="true" />
                    </Link>
                </li>)}
            </ol></nav>
        </Card>}
        <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,24rem),1fr))] items-start gap-4">
            <Card title="近期在制工单">
                {loading ? <LoadingRows /> : orders.length ? <ul className="divide-y divide-slate-200">
                    {orders.map((order) => <li key={order.id} className="grid gap-2 py-3 tabular-nums">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            {canAccessPage(pages.order, auth) ? <Link className="break-all font-semibold text-teal-800 underline" to={`/orders/${order.id}`}>{order.order_no}</Link> : <strong className="break-all">{order.order_no}</strong>}
                            <Badge tone={order.status === 'BLOCKED' ? 'danger' : order.status === 'IN_PROGRESS' ? 'ok' : 'info'}>{orderStatuses[order.status] ?? order.status}</Badge>
                        </div>
                        <p className="text-sm mes-muted">完成 {order.produced_qty ?? 0} / {order.planned_qty ?? 0}</p>
                        <AnimatedProgressBar label={`${order.order_no} 完成进度`} value={Number(order.produced_qty ?? 0)} max={Number(order.planned_qty ?? 0)} />
                    </li>)}
                </ul> : <EmptyState title={data ? '暂无在制工单' : '工单数据暂不可用'} />}
            </Card>
            <Card title="待办通知">
                {loading ? <LoadingRows /> : pending.length ? <ul className="divide-y divide-slate-200">
                    {pending.map(({ key, notice, to, tone }) => <li className="flex items-center justify-between gap-3 py-3" key={key}>
                        <div className="flex min-w-0 items-center gap-2"><Badge tone={tone} className="tabular-nums">{data[key]}</Badge><span>{notice}</span></div>
                        {to && <Link to={to} className="mes-button mes-button--ghost shrink-0 whitespace-nowrap" aria-label={`查看${notice}`}>查看 <ArrowRight size={16} aria-hidden="true" /></Link>}
                    </li>)}
                </ul> : <EmptyState title={data ? '暂无待办通知' : '通知数据暂不可用'} />}
            </Card>
        </div>
    </PageTransition>;
}
