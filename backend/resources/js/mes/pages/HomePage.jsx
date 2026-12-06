import React from 'react';
import { ArrowRight, CircleAlert, LockKeyhole, PackageOpen, PlayCircle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { AnimatedNumber, PageTransition, StaggerItem, StaggerList } from '../components/MotionPrimitives.jsx';
import Badge from '../components/ui/Badge.jsx';
import Card from '../components/ui/Card.jsx';
import { api, MES_API } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import { pages } from '../lib/navigation.js';
import { usePolledResource } from '../lib/realtime.js';

const indicators = [
    { title: '在制工单', icon: PlayCircle, tone: 'info', page: pages.orders, endpoint: '/planning/work-orders?status=IN_PROGRESS' },
    { title: '待发料单', icon: PackageOpen, tone: 'teal', page: pages.issues, endpoint: '/warehouse/vouchers?status=requested', format: (row) => row.reference ?? `领料单 #${row.id}` },
    { title: '待审工艺', icon: CircleAlert, tone: 'warning', page: pages.routes, endpoint: '/quality/route-approvals?state=pending', format: (row) => row.revision?.revision_code ?? '待审工艺路线' },
    { title: '质量冻结', icon: LockKeyhole, tone: 'danger', page: pages.quality, endpoint: '/quality/holds?active=1', format: (row) => row.reason ?? `冻结 #${row.id}` },
];
const workflow = [pages.products, pages.planning, pages.issues, pages.orders, pages.quality, pages.shipping];

function OverviewTile({ indicator, snapshot, loading }) {
    const { title, icon: Icon, tone } = indicator;
    return (
        <Card className="mes-kpi">
            <Badge tone={tone}><Icon size={18} aria-hidden="true" /></Badge>
            <p>{title}</p>
            <strong>{Number.isFinite(snapshot?.meta?.total) ? <AnimatedNumber value={snapshot.meta.total} /> : '—'}</strong>
            {!snapshot && <small className="mes-muted">{loading ? '正在加载' : '数据暂不可用'}</small>}
        </Card>
    );
}

export default function HomePage() {
    const { hasAny, user } = useAuth();
    const visible = indicators.filter(({ page }) => hasAny(page.permissions));
    const scope = visible.map(({ endpoint }) => endpoint).join('|');
    const visibleWorkflow = workflow.filter(({ permissions }) => hasAny(permissions));
    const snapshot = usePolledResource(async ({ signal }) => {
        const responses = await Promise.allSettled(visible.map(({ endpoint }) => (
            api(`${MES_API}${endpoint}&per_page=3`, { signal, cache: 'no-store' })
        )));
        return Object.fromEntries(visible.map(({ endpoint }, index) => [endpoint, responses[index].value]));
    }, { deps: [user?.id, scope], enabled: visible.length > 0, intervalMs: 30_000 });
    const pendingLists = visible.filter(({ format }) => format);

    return (
        <PageTransition className="mes-stack">
            <header className="mes-page-heading">
                <h1>生产总览</h1>
                <p>查看在制工单与待处理事项。</p>
            </header>
            <StaggerList className="mes-kpi-grid">
                {visible.map((indicator) => (
                    <StaggerItem key={indicator.endpoint}>
                        <OverviewTile indicator={indicator} snapshot={snapshot.data?.[indicator.endpoint]} loading={snapshot.loading} />
                    </StaggerItem>
                ))}
            </StaggerList>
            {pendingLists.length > 0 && <Card title="待处理事项">
                <div className="mes-overview-list">
                    {pendingLists.map(({ title, endpoint, format, page, tone }) => {
                        const data = snapshot.data?.[endpoint]?.data;
                        return (
                            <section key={endpoint}>
                                <h3><Badge tone={tone}>{title}</Badge></h3>
                                {data?.length > 0 ? <ul>{data.map((row) => <li key={row.id ?? row.revision?.id}>{format(row)}</li>)}</ul> : (
                                    <p className="mes-muted">{data ? '暂无待处理记录' : snapshot.loading ? '正在加载…' : '数据暂不可用'}</p>
                                )}
                                <Link to={page.path} className="mes-button mes-button--ghost">查看{title}<ArrowRight size={16} aria-hidden="true" /></Link>
                            </section>
                        );
                    })}
                </div>
            </Card>}
            {visibleWorkflow.length > 0 && <Card title="生产流程">
                <ol className="mes-workflow">
                    {visibleWorkflow.map((page) => {
                        const Icon = page.icon;
                        return <li key={page.path}><Link to={page.path}><Icon size={21} aria-hidden="true" />{page.title}</Link></li>;
                    })}
                </ol>
            </Card>}
        </PageTransition>
    );
}
