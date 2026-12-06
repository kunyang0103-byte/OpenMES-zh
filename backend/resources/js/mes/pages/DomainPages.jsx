import React from 'react';
import { useParams, useSearchParams } from 'react-router-dom';
import { useAuth } from '../lib/auth.jsx';
import { pages, tracePermissions } from '../lib/navigation.js';
import { AnimatedTabs, PageTransition } from '../components/MotionPrimitives.jsx';
import AccessDenied from '../components/ui/AccessDenied.jsx';
import Card from '../components/ui/Card.jsx';
import EmptyState from '../components/ui/EmptyState.jsx';
import InlineAlert from '../components/ui/InlineAlert.jsx';

const traceViews = [
    { value: 'internal', label: '内部追溯' },
    { value: 'after-sales', label: '售后追溯' },
];

/** @param {{page: import('../lib/navigation.js').MesPage, description: string, reference?: string}} props */
function DomainPage({ page, description, reference }) {
    return (
        <PageTransition className="mes-stack">
            <header className="mes-page-heading">
                <h1>{page.title}</h1>
                {reference && <p className="mes-numeric">{reference}</p>}
            </header>
            <Card>
                <EmptyState icon={page.icon} title="功能待接入" description={description} />
            </Card>
        </PageTransition>
    );
}

export function ProductsPage() {
    return <DomainPage page={pages.products} description="查询产品、版本和物料清单。" />;
}

export function RoutesPage() {
    const { revisionId } = useParams();
    return <DomainPage page={pages.routes} description="编制、评审和发布工艺路线。" reference={revisionId && `版本 ${revisionId}`} />;
}

export function LinesPage() {
    return <DomainPage page={pages.lines} description="维护产线、工位与作业资质。" />;
}

export function PlanningPage() {
    return <DomainPage page={pages.planning} description="下达生产计划并调整未上线数量。" />;
}

export function ReceivingPage() {
    return <DomainPage page={pages.receiving} description="登记到货批次，跟踪送检与上架。" />;
}

export function IssuesPage() {
    return <DomainPage page={pages.issues} description="跟踪生产领料、发料、签收和退料。" />;
}

export function InventoryPage() {
    return <DomainPage page={pages.inventory} description="按库位、物料和批次查询库存。" />;
}

export function OrdersPage() {
    return <DomainPage page={pages.orders} description="查看生产工单与车间执行进度。" />;
}

export function OrderPage() {
    const { orderId } = useParams();
    return <DomainPage page={pages.order} description="查看单台设备的工序、物料及生产记录。" reference={`工单 ${orderId}`} />;
}

export function PreassemblyPage() {
    return <DomainPage page={pages.preassembly} description="管理预装批次、检验和主线分配。" />;
}

export function QualityPage() {
    return <DomainPage page={pages.quality} description="处理来料检验、过程异常、冻结与终检。" />;
}

export function ShippingPage() {
    return <DomainPage page={pages.shipping} description="按销售单核对装箱、装车和发运记录。" />;
}

export function TracePage() {
    const { hasAny, role } = useAuth();
    const [params, setParams] = useSearchParams();
    const allowed = traceViews.filter(({ value }) => hasAny(tracePermissions[value]));
    const requested = params.get('view') ?? (role === 'after-sales' ? 'after-sales' : allowed[0]?.value);
    const view = traceViews.find(({ value }) => value === requested);
    const hasView = view && allowed.includes(view);

    function select(value) {
        const next = new URLSearchParams(params);
        next.set('view', value);
        setParams(next);
    }

    return (
        <PageTransition className="mes-stack">
            <header className="mes-page-heading"><h1>{pages.trace.title}</h1></header>
            {allowed.length > 1 && <AnimatedTabs tabs={allowed} value={view?.value} label="追溯范围" id="mes-trace" onChange={select} />}
            {!view && <InlineAlert tone="warning" title="找不到请求的追溯范围">请选择内部追溯或售后追溯。</InlineAlert>}
            {view && !hasView && <AccessDenied title={view.label} />}
            {hasView && <Card
                title={view.label}
                id={`mes-trace-panel-${view.value}`}
                role={allowed.length > 1 ? 'tabpanel' : undefined}
                aria-labelledby={allowed.length > 1 ? `mes-trace-tab-${view.value}` : undefined}
            >
                <EmptyState
                    icon={pages.trace.icon}
                    title="功能待接入"
                    description={view.value === 'after-sales' ? '按已发运设备的最终序列号查询售后记录。' : '按序列号查询生产和检验记录。'}
                />
            </Card>}
        </PageTransition>
    );
}

export function SettingsPage() {
    return <DomainPage page={pages.settings} description="管理账号权限、组织与系统配置。" />;
}
