import React, { lazy, Suspense, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import {
    BadgeCheck, ChartColumn, ClipboardCheck, ExternalLink, PackageSearch, PackageX, RefreshCw, Route, ShieldCheck,
    Snowflake, Tags, TriangleAlert,
} from 'lucide-react';
import Workbench, { WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { mesRealtime } from '../../lib/realtimeChannels.js';
import { useRealtimeNudge } from '../../lib/realtime.js';

const tabs = [
    { value: 'ipqc', label: '过程检测（IPQC）', icon: ClipboardCheck, kpi: 'pending_ipqc', countLabel: '待 IPQC 复核', Component: lazy(() => import('./IpqcTab.jsx')) },
    { value: 'bad-parts', label: '坏件闭环', icon: PackageX, kpi: 'active_bad_parts', countLabel: '进行中坏件闭环', Component: lazy(() => import('./BadPartClosedLoopTab.jsx')) },
    { value: 'fqc', label: 'FQC 终检放行', icon: BadgeCheck, kpi: 'pending_fqc', countLabel: '待 FQC 放行', Component: lazy(() => import('./FqcQueueTab.jsx')) },
    { value: 'holds', label: '冻结与返工', icon: Snowflake, kpi: 'open_holds', countLabel: '冻结中', Component: lazy(() => import('./HoldsReworkTab.jsx')) },
    { value: 'defect-codes', label: '缺陷代码库', icon: Tags, Component: lazy(() => import('./DefectCodesTab.jsx')) },
    { value: 'iqc', label: 'IQC 来料检验', icon: PackageSearch, kpi: 'pending_iqc', countLabel: '待 IQC 检验', Component: lazy(() => import('./IqcTab.jsx')) },
    { value: 'routes', label: '工艺路线签核', icon: Route, kpi: 'route_approvals', countLabel: '待工艺路线签核', Component: RouteReviewTab },
    { value: 'analytics', label: '质量统计与报废', icon: ChartColumn, Component: lazy(() => import('./QualityAnalyticsTab.jsx')) },
];

export const QUALITY_API = `${MES_API}/quality`;
const ROUTES_API = `${MES_API}/engineering/routes`;

export function useQualityQuery(path, revision = 0, initialData) {
    const [result, setResult] = useState(null);
    useEffect(() => {
        if (!path) return;
        if (initialData) {
            setResult({ path, revision, data: initialData });
            return;
        }
        const controller = new AbortController();
        api(path, { signal: controller.signal }).then((response) => {
            if (!controller.signal.aborted) setResult({ path, revision, ...response });
        }).catch((error) => {
            if (!controller.signal.aborted) setResult({ path, revision, error });
        });
        return () => controller.abort();
    }, [path, revision, initialData]);

    if (!path) return {};
    if (initialData) return { data: initialData };
    if (result?.path === path && result.revision === revision) return result;
    return { loading: true, ...(result?.path === path && {
        data: result.data, meta: result.meta, lines: result.lines, counts: result.counts,
    }) };
}

export function qualityError(error) {
    return Object.values(error.details?.errors ?? {}).flat().join(' ') || error.message;
}

export function QualityPager({ meta, onPage }) {
    if (!meta || meta.last_page < 2) return null;
    return (
        <nav className="mes-button-row mt-3 mes-numeric" aria-label="列表分页">
            <Button variant="secondary" disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}>上一页</Button>
            <span className="mes-muted">{meta.page} / {meta.last_page} 页 · 共 {meta.total} 条</span>
            <Button variant="secondary" disabled={meta.page >= meta.last_page} onClick={() => onPage(meta.page + 1)}>下一页</Button>
        </nav>
    );
}

// Supervisors without inspection rights can follow the alert without fetching the quality team's work queue.
function SevereHoldSummary() {
    const [revision, setRevision] = useState(0);
    const overview = useQualityQuery(`${MES_API}/home`, revision);
    const rows = overview.data?.severe_quality_holds ?? [];
    return <Card title="严重及致命质量异常" actions={<Button variant="secondary" disabled={overview.loading}
        onClick={() => setRevision((value) => value + 1)}><RefreshCw size={14} aria-hidden="true" />刷新</Button>}>
        {overview.loading && <p role="status">正在读取异常记录…</p>}
        {overview.error && <InlineAlert tone="danger">{qualityError(overview.error)}</InlineAlert>}
        {overview.data && <p>共 {overview.data.severe_quality_holds_count} 条，显示最新 {rows.length} 条。请联系质量人员处理冻结。</p>}
        {rows.map((row) => <article className="grid gap-2 border-b py-3" key={row.id}>
            <strong><Badge tone={row.severity === 'critical' ? 'danger' : 'warning'}>{row.severity === 'critical' ? '致命' : '严重'}</Badge>
                {' '}<span className="mes-mono">{row.order_no}</span> · {row.unit_label ?? '整批'} · 工序 {row.step_no}</strong>
            <p>{row.defect_code} {row.defect_name} · {row.reason}</p>
        </article>)}
    </Card>;
}

export default function QualityPage() {
    const { user, role, can, hasAny } = useAuth();
    const [params, setParams] = useSearchParams();
    const [revision, setRevision] = useState(0);
    const refresh = () => setRevision((value) => value + 1);
    const canSummary = hasAny(['execution.quality', 'execution.fqc']);
    const summary = useQualityQuery(canSummary ? `${QUALITY_API}/summary` : null, revision);
    const available = tabs.filter(({ value }) => ({
        ipqc: can('execution.quality'),
        'bad-parts': hasAny(['execution.quality', 'execution.operate', 'execution.supervise', 'receiving.receive']),
        fqc: can('execution.fqc'),
        holds: can('execution.quality'),
        'defect-codes': can('execution.quality') || can('execution.supervise') || role === 'admin',
        iqc: hasAny(['execution.quality', 'inspections.perform', 'inspections.disposition']),
        routes: can('execution.quality'),
        analytics: role === 'admin' || role === 'supervisor'
            || hasAny(['execution.quality', 'execution.fqc', 'execution.supervise', 'inspections.perform', 'inspections.disposition']),
    })[value]);
    const requested = params.get('tab');
    if (requested === 'holds' && params.get('severity') === 'severe' && !can('execution.quality')
        && (can('execution.supervise') || ['admin', 'supervisor'].includes(role))) {
        available.push({ value: 'holds', label: '严重及致命异常', icon: TriangleAlert, Component: SevereHoldSummary });
    }
    const selected = requested === null ? available[0] : available.find(({ value }) => value === requested);

    useEffect(() => {
        if (!canSummary) return;
        const timer = setInterval(() => setRevision((value) => value + 1), 30_000);
        return () => clearInterval(timer);
    }, [canSummary]);

    useRealtimeNudge(canSummary ? mesRealtime(user, 'quality') : undefined, refresh, { enabled: canSummary });

    function select(value) {
        setParams((current) => {
            const next = new URLSearchParams(current);
            next.set('tab', value);
            return next;
        });
    }

    useWorkbenchCommands([
        canSummary && { id: 'quality:refresh', group: '质量工作台', title: '刷新质量总览', icon: RefreshCw, shortcut: 'r',
            disabled: summary.loading, run: refresh },
    ]);

    const subtitle = selected
        ? `${available.length} 个工作项 · 检验、放行、冻结与质量分析`
        : '检验、放行、冻结与质量分析';
    const actions = canSummary && (
        <Button variant="secondary" disabled={summary.loading} onClick={refresh} title="刷新总览（R）">
            <RefreshCw size={14} aria-hidden="true" />刷新总览
        </Button>
    );
    const live = canSummary ? summary.error ? { state: 'error', label: '总览读取失败' }
        : summary.loading ? { state: 'busy', label: '正在同步…' } : { state: 'ok', label: '实时同步' } : undefined;
    const banners = summary.error && <InlineAlert tone="danger" title="质量总览读取失败">{qualityError(summary.error)}</InlineAlert>;
    const overview = canSummary && (
        <div className="ws-stat-grid mes-numeric" aria-label="质量总览" aria-busy={summary.loading}>
            {available.filter((item) => item.kpi).map(({ value, kpi, countLabel }) => (
                <WorkbenchStat key={value} label={<>{countLabel}{' '}</>} value={summary.data?.[kpi] ?? '—'}
                    tone={value === 'holds' && summary.data?.[kpi] ? 'warning' : 'info'}
                    onClick={selected?.value === value ? undefined : () => select(value)} />
            ))}
            {can('execution.fqc') && Number(summary.data?.shortage_blocked_fqc) > 0 && (
                <WorkbenchStat label={<>欠料拦截中{' '}</>} value={summary.data.shortage_blocked_fqc} tone="warning"
                    onClick={selected?.value === 'fqc' ? undefined : () => select('fqc')} />
            )}
            {available.some((item) => item.value === 'holds') && (
                <WorkbenchStat label={<>进行中返工{' '}</>} value={summary.data?.rework_queue ?? '—'}
                    tone={summary.data?.rework_queue ? 'warning' : 'info'}
                    onClick={selected?.value === 'holds' ? undefined : () => select('holds')} />
            )}
        </div>
    );

    if (!selected) {
        return (
            <Workbench icon={ShieldCheck} tone="violet" title="质量工作台" subtitle={subtitle} actions={actions} live={live} banners={banners}>
                {overview}
                {requested !== null && available.length ? (
                    <section className="mes-card grid gap-3">
                        <InlineAlert tone="warning" title="访问受限">当前账号无法访问所选质量工作项。</InlineAlert>
                        <p className="mes-muted text-sm">可切换到以下有权访问的工作项：</p>
                        <div className="mes-button-row">
                            {available.map(({ value, label, icon: Icon }) => (
                                <Button key={value} variant="secondary" onClick={() => select(value)}>
                                    {Icon && <Icon size={14} aria-hidden="true" />}{label}
                                </Button>
                            ))}
                        </div>
                    </section>
                ) : requested !== null
                    ? <InlineAlert tone="warning" title="访问受限">当前账号无法访问所选质量工作项。</InlineAlert>
                    : <section className="mes-card"><EmptyState title="当前账号没有可用的质量工作项" description="请联系管理员开通质量检验、终检放行或质量统计权限。" /></section>}
            </Workbench>
        );
    }

    return (
        <Workbench
            icon={ShieldCheck}
            tone="violet"
            title="质量工作台"
            subtitle={subtitle}
            views={available}
            view={selected.value}
            onViewChange={select}
            viewsId="quality"
            viewsLabel="质量工作台"
            live={live}
            actions={actions}
            banners={banners}
            bodyClassName="mes-numeric"
        >
            {overview}
            <Suspense fallback={<p role="status" className="mes-loading">正在加载…</p>}>
                <selected.Component onChange={refresh} can={can} userId={user?.id} />
            </Suspense>
        </Workbench>
    );
}

function RouteReviewTab({ onChange }) {
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const routes = useQualityQuery(`${ROUTES_API}?quality_review_status=pending&page=${page}&per_page=20`, revision);
    const pending = routes.data?.filter((row) => row.quality_review_status === 'pending') ?? [];

    return (
        <Card title="待签核工艺路线" className="grid gap-3" actions={
            <Button variant="secondary" disabled={routes.loading} onClick={() => setRevision((value) => value + 1)}>
                <RefreshCw size={14} aria-hidden="true" />刷新
            </Button>
        }>
            {routes.loading && <p role="status">正在读取工艺路线…</p>}
            {routes.error && <InlineAlert tone="danger">{qualityError(routes.error)}</InlineAlert>}
            {!routes.loading && !routes.error && !pending.length && <EmptyState title="本页暂无待签核草稿"
                description="工艺工程师提交受控草稿后会出现在这里；也可以翻页查看其他草稿。" />}
            {pending.map((row) => <RouteReview key={row.id} row={row} revision={revision} onApproved={() => {
                setRevision((value) => value + 1);
                onChange();
            }} />)}
            <QualityPager meta={routes.meta} onPage={setPage} />
        </Card>
    );
}

function RouteReview({ row, revision, onApproved }) {
    const path = `${ROUTES_API}/${row.id}`;
    const approvalPath = `${path}/approve`;
    const route = useQualityQuery(path, revision);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const info = route.data?.inspection;
    const frozen = info?.frozen;
    const author = row.draft_author_name ?? route.data?.draft?.edited_by_name ?? route.data?.draft?.edited_by;

    async function approve() {
        if (busy || !info?.may_approve) return;
        setBusy(true);
        setError('');
        try {
            await api(approvalPath, { method: 'POST', body: { token: route.data.draft_token, fingerprint: info.fingerprint } });
            setConfirm(false);
            onApproved();
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <article className="grid gap-2 rounded-lg border border-mes-border p-4">
            <h3 className="font-semibold"><span className="mes-mono">{row.product.code}</span> · {row.product.name} / {row.revision_code}</h3>
            {route.loading && <p role="status">正在读取受控内容…</p>}
            {route.error && <InlineAlert tone="danger">{qualityError(route.error)}</InlineAlert>}
            <p className="text-sm mes-muted">编制人 {author ?? '接口未提供'}</p>
            {info?.fingerprint && <p className="text-sm">SHA-256 <code className="break-all">{info.fingerprint}</code></p>}
            {frozen && <div className="text-sm mes-muted">
                <p>受控内容 · {frozen.steps.length} 道工序 · {frozen.bom.length} 项物料 · {frozen.fqc?.length ?? 0} 项终检</p>
                {frozen.steps.filter((step) => step.test_report || step.quality_disposition).map((step) => (
                    <p key={step.number}>工序 {step.number} · {step.name} {step.test_report && '· 测试报告'} {step.quality_disposition && '· 质量处置'}</p>
                ))}
            </div>}
            {info?.valid && !info.may_approve && <p className="text-sm mes-muted">需具备质量签核权限的用户确认通过。</p>}
            <div className="mes-button-row">
                <Link className="mes-button mes-button--secondary" to={`/engineering/routes/${row.id}`}><ExternalLink size={14} aria-hidden="true" />打开画布查看</Link>
                <Button disabled={!info?.may_approve || !route.data?.draft_token || route.loading} onClick={() => { setError(''); setConfirm(true); }}><ShieldCheck size={14} aria-hidden="true" />质量签核通过</Button>
            </div>
            <ConfirmDialog open={confirm} title="确认工艺路线签核" onCancel={() => setConfirm(false)} onConfirm={approve}
                confirmLabel="质量签核通过" busy={busy}>
                <p>{row.product.code} / {row.revision_code}</p>
                <code className="break-all text-sm">{info?.fingerprint}</code>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </ConfirmDialog>
        </article>
    );
}
