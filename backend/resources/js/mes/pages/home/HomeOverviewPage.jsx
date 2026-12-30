import React, { useRef, useState } from 'react';
import {
    Activity, ArrowRight, CheckCircle2, CircleAlert, ClipboardList, GitBranch, LayoutDashboard, PackageOpen, RefreshCw, ShieldCheck,
    TriangleAlert, Wrench,
} from 'lucide-react';
import { Link, useNavigate } from 'react-router-dom';
import { AnimatedNumber, AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Workbench, { WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';
import { roleLabel, useAuth } from '../../lib/auth.jsx';
import { canAccessPage, pages } from '../../lib/navigation.js';
import { usePlantDate } from '../../../lib/usePlantDate';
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

const qualityTabPermissions = {
    holds: ['execution.quality'],
    iqc: ['execution.quality', 'inspections.perform', 'inspections.disposition'],
    'bad-parts': ['execution.quality', 'execution.operate', 'execution.supervise', 'receiving.receive'],
    fqc: ['execution.fqc'],
};

function indicatorTarget({ page, tab }, auth) {
    if (!canAccessPage(page, auth)) return null;
    if (page === pages.orders && !canAccessPage(pages.order, auth)) return null;
    if (page === pages.quality && !auth.hasAny(qualityTabPermissions[tab] ?? [])) return null;
    return page.path + (tab ? `?tab=${tab}` : '');
}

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
    const navigate = useNavigate();
    const { user, role, org } = auth;
    const today = usePlantDate();
    const overview = usePolledResource(async ({ signal }) => (
        (await api(`${MES_API}/home`, { signal, cache: 'no-store' })).data
    ), { deps: [user?.id, user?.tenant_id, today], enabled: Boolean(user?.id), intervalMs: 30_000 });
    const data = overview.data;
    const loading = overview.loading && !data;
    const organization = (typeof org === 'string' ? org : org?.name ?? org?.code) || (user?.tenant_id ? `组织 #${user.tenant_id}` : '默认组织');
    const stages = workflow.filter((page) => canAccessPage(page, auth));
    const orders = data?.recent_active_work_orders ?? [];
    const metrics = indicators.map((item) => ({ ...item, to: indicatorTarget(item, auth) }));
    const pending = metrics.filter(({ key, notice }) => notice && Number(data?.[key]) > 0);

    const issueTone = { danger: 'err', warning: 'warn', ok: 'ok' };
    const refreshing = overview.loading && Boolean(data);
    const live = overview.error ? { state: 'error', label: '读取失败' }
        : overview.loading ? { state: 'busy', label: '正在刷新…' } : { state: 'ok', label: '每 30 秒自动刷新' };

    useWorkbenchCommands([
        { id: 'home:refresh', group: '生产总览', title: '刷新总览', icon: RefreshCw, shortcut: 'r', disabled: overview.loading, run: overview.refresh },
        ...pending.filter(({ to }) => to).map(({ key, notice, to, icon }) => ({
            id: `home:pending:${key}`, group: '生产总览 · 待办通知', title: `查看${notice}`, hint: String(data?.[key] ?? ''),
            icon, run: () => navigate(to),
        })),
    ]);

    return <Workbench
        icon={LayoutDashboard}
        title="生产总览"
        subtitle={<>
            <span>{user?.name ?? user?.username ?? '同事'}，欢迎回来</span>
            <span aria-hidden="true">·</span>
            <span className="break-all font-semibold">{organization}</span>
            <span aria-hidden="true">·</span>
            <time className="tabular-nums" dateTime={today}>{today}</time>
        </>}
        live={live}
        actions={<>
            <Badge tone="teal">{roleLabel(role)}</Badge>
            <Button variant="secondary" disabled={overview.loading} onClick={overview.refresh} title="刷新总览（R）">
                <RefreshCw size={15} aria-hidden="true" className={refreshing ? 'animate-spin' : undefined} />刷新总览
            </Button>
        </>}
        banners={overview.error ? <InlineAlert tone="danger" title="生产总览读取失败" actions={<Button variant="secondary" onClick={overview.refresh}>重试</Button>}>{overview.error.message}</InlineAlert> : null}
        bodyClassName="tabular-nums"
    >
        {loading && <span className="sr-only" role="status">正在读取生产总览</span>}
        <UrgentNotices key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} data={data} auth={auth} refresh={overview.refresh} />
        <div className="ws-stat-grid">
            {metrics.map(({ key, label, icon: Icon, tone, to }) => (
                <WorkbenchStat
                    key={key}
                    to={to ?? undefined}
                    tone={tone === 'teal' ? 'brand' : tone}
                    label={<span className="flex items-center justify-between gap-2">
                        <span className="flex min-w-0 items-center gap-1.5"><Icon size={14} aria-hidden="true" /><span className="truncate">{label}</span></span>
                        {to && <ArrowRight size={14} aria-hidden="true" />}
                    </span>}
                    value={loading ? <span className="mes-skeleton" aria-hidden="true" />
                        : data ? <AnimatedNumber value={Number(data[key] ?? 0)} /> : '—'}
                />
            ))}
        </div>
        <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_20rem]">
            <Card title="待办通知" actions={pending.length ? <Badge tone="warning">{pending.length} 类</Badge> : null}>
                {loading ? <LoadingRows /> : pending.length ? <ul className="grid gap-0.5">
                    {pending.map(({ key, notice, to, tone, icon: Icon }) => {
                        const body = <>
                            <span className={`ic ${issueTone[tone] ?? ''}`.trim()}><Icon size={15} aria-hidden="true" /></span>
                            <div className="min-w-0 flex-1"><b>{notice}</b><span>{data[key]} 项待处理{to ? ' · 查看' : ''}</span></div>
                            {to && <ArrowRight size={15} className="mes-muted mt-1 shrink-0" aria-hidden="true" />}
                        </>;
                        return <li key={key}>
                            {to ? <Link to={to} className="ws-issue" aria-label={`查看${notice}`}>{body}</Link>
                                : <div className="ws-issue">{body}</div>}
                        </li>;
                    })}
                </ul> : <EmptyState icon={CheckCircle2} title={data ? '暂无待办通知' : '通知数据暂不可用'}
                    description={data ? '冻结异常、坏件、发料与检验等待办都已处理完毕。' : '请稍后刷新总览。'} />}
            </Card>
            <Card title="近期在制工单">
                {loading ? <LoadingRows /> : orders.length ? <ul className="divide-y divide-slate-200">
                    {orders.map((order) => <li key={order.id} className="grid gap-2 py-3 tabular-nums">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            {canAccessPage(pages.order, auth) ? <Link className="mes-mono break-all font-semibold text-teal-800 underline" to={`/orders/${order.id}`}>{order.order_no}</Link> : <strong className="mes-mono break-all">{order.order_no}</strong>}
                            <Badge tone={order.status === 'BLOCKED' ? 'danger' : order.status === 'IN_PROGRESS' ? 'ok' : 'info'}>{orderStatuses[order.status] ?? order.status}</Badge>
                        </div>
                        <p className="text-sm mes-muted">完成 {order.produced_qty ?? 0} / {order.planned_qty ?? 0}</p>
                        <AnimatedProgressBar label={`${order.order_no} 完成进度`} value={Number(order.produced_qty ?? 0)} max={Number(order.planned_qty ?? 0)} />
                    </li>)}
                </ul> : <EmptyState title={data ? '暂无在制工单' : '工单数据暂不可用'}
                    description={data ? '下达并投产工单后，这里会显示最近的在制进度。' : '请稍后刷新总览。'} />}
            </Card>
            {stages.length > 0 && <Card title="端到端业务流程">
                <nav aria-label="端到端业务流程"><ol className="grid gap-0.5">
                    {stages.map(({ icon: Icon, path, title }, index) => <li key={path} className="flex items-center gap-1">
                        <span className="w-6 shrink-0 text-right font-mono text-[11px] font-bold text-[var(--rd-ink-4)]" aria-hidden="true">{String(index + 1).padStart(2, '0')}</span>
                        <Link to={path} className="ws-rail-item">
                            <Icon size={15} className="shrink-0" aria-hidden="true" /><span className="nm">{title}</span><ArrowRight size={13} className="shrink-0 opacity-60" aria-hidden="true" />
                        </Link>
                    </li>)}
                </ol></nav>
            </Card>}
        </div>
    </Workbench>;
}
