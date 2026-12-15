import React from 'react';
import { Activity, ArrowRight, CircleAlert, ClipboardList, PackageOpen, ShieldCheck, Wrench } from 'lucide-react';
import { Link } from 'react-router-dom';
import { AnimatedNumber, AnimatedProgressBar, PageTransition, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { api, MES_API } from '../../lib/api.js';
import { roleLabel, useAuth } from '../../lib/auth.jsx';
import { pages } from '../../lib/navigation.js';
import { usePolledResource } from '../../lib/realtime.js';

const indicators = [
    ['active_work_orders_count', '在制工单', ClipboardList, 'info'],
    ['good_output_today', '当日合格产量', Activity, 'teal'],
    ['pending_material_vouchers_count', '待办发料单', PackageOpen, 'warning'],
    ['urgent_bad_part_cases_count', '进行中坏件', Wrench, 'warning', '待紧急处理'],
    ['open_reworks_count', '进行中返工', Wrench, 'info'],
    ['open_quality_holds_count', '冻结异常', CircleAlert, 'danger'],
    ['pending_iqc_inspections_count', '待 IQC', ShieldCheck, 'info'],
];
const workflow = [pages.products, pages.routes, pages.planning, pages.receiving, pages.issues, pages.preassembly, pages.orders, pages.quality, pages.shipping, pages.trace];
const orderStatuses = { PENDING: '待接单', ACCEPTED: '已接单', IN_PROGRESS: '生产中', BLOCKED: '已冻结', PAUSED: '已暂停', CHANGE_HOLD: '变更冻结', DONE: '已完成' };
const notifications = [
    ['open_quality_holds_count', '需要处置的冻结异常', pages.quality, 'danger'],
    ['open_reworks_count', '进行中过程返工单', pages.quality, 'warning'],
    ['urgent_bad_part_cases_count', '待紧急处理的坏件', pages.issues, 'warning'],
    ['pending_material_vouchers_count', '待处理的发料单', pages.issues, 'info'],
    ['pending_iqc_inspections_count', '待进料检验', pages.quality, 'info'],
    ['pending_route_approvals_count', '待审核的工艺路线', pages.routes, 'warning'],
];

export default function HomeOverviewPage() {
    const { user, role, org, hasAny } = useAuth();
    const overview = usePolledResource(async ({ signal }) => (
        (await api(`${MES_API}/home`, { signal, cache: 'no-store' })).data
    ), { deps: [user?.id, user?.tenant_id], enabled: Boolean(user?.id), intervalMs: 30_000 });
    const data = overview.data;
    const organization = user?.tenant_name ?? (typeof org === 'string' ? org : org?.name) ?? (user?.tenant_id ? `组织 #${user.tenant_id}` : '—');
    const stages = workflow.filter((page) => hasAny(page.permissions));
    const orders = data?.recent_active_work_orders ?? [];
    const pending = notifications.filter(([key]) => Number(data?.[key]) > 0);

    return <PageTransition className="mes-stack">
        <header className="mes-page-heading mes-page-heading--row">
            <div><h1>生产总览</h1><p>{user?.name ?? user?.username ?? '同事'}，欢迎回来</p></div>
            <div className="flex flex-wrap items-center gap-3 tabular-nums"><Badge tone="teal">{roleLabel(role)}</Badge>
                <span className="font-semibold">{organization}</span><time className="mes-muted">{new Date().toLocaleDateString('zh-CN')}</time>
            </div>
        </header>
        {overview.error && <InlineAlert tone="danger" title="生产总览读取失败" actions={<Button variant="secondary" onClick={overview.refresh}>重试</Button>}>{overview.error.message}</InlineAlert>}
        {overview.loading && !data && <span className="sr-only" role="status">正在读取生产总览</span>}
        <StaggerList className="mes-kpi-grid">
            {indicators.map(([key, label, Icon, tone, scope]) => <StaggerItem key={key}>
                <Card className="mes-kpi border-t-2 border-t-teal-600"><Badge tone={tone}><Icon size={18} aria-hidden="true" /></Badge>
                    <p>{label}</p><strong>{data ? <AnimatedNumber value={Number(data[key] ?? 0)} /> : '—'}</strong>{scope && <small className="mes-muted">{scope}</small>}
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
                {orders.length ? <ul className="divide-y divide-slate-200">
                    {orders.map((order) => <li key={order.id} className="grid gap-2 py-3 tabular-nums">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            {hasAny(pages.order.permissions) ? <Link className="break-all font-semibold text-teal-800 underline" to={`/orders/${order.id}`}>{order.order_no}</Link> : <strong className="break-all">{order.order_no}</strong>}
                            <Badge tone={order.status === 'IN_PROGRESS' ? 'ok' : 'info'}>{orderStatuses[order.status] ?? order.status}</Badge>
                        </div>
                        <p className="text-sm mes-muted">完成 {order.produced_qty ?? 0} / {order.planned_qty ?? 0}</p>
                        <AnimatedProgressBar label={`${order.order_no} 完成进度`} value={Number(order.produced_qty ?? 0)} max={Number(order.planned_qty ?? 0)} />
                    </li>)}
                </ul> : <EmptyState title={data ? '暂无在制工单' : overview.loading ? '正在加载…' : '工单数据暂不可用'} />}
            </Card>
            <Card title="紧急通知">
                {pending.length ? <ul className="divide-y divide-slate-200">
                    {pending.map(([key, label, page, tone]) => <li className="flex items-center justify-between gap-3 py-3" key={key}>
                        <div className="flex min-w-0 items-center gap-2"><Badge tone={tone} className="tabular-nums">{data[key]}</Badge><span>{label}</span></div>
                        {hasAny(page.permissions) && <Link to={page.path} className="mes-button mes-button--ghost shrink-0 whitespace-nowrap" aria-label={`查看${label}`}>查看 <ArrowRight size={16} /></Link>}
                    </li>)}
                </ul> : <EmptyState title={data ? '暂无紧急通知' : overview.loading ? '正在加载…' : '通知数据暂不可用'} />}
            </Card>
        </div>
    </PageTransition>;
}
