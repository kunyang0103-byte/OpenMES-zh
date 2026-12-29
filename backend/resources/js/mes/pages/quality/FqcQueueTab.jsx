import React, { useEffect, useId, useState } from 'react';
import { BadgeCheck, ChevronDown, ChevronRight, PackageCheck, RefreshCw, Search, Truck } from 'lucide-react';
import { Link } from 'react-router-dom';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import ContextMenu, { useContextMenu } from '../../components/workbench/ContextMenu.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import { formatDateTime } from '../../lib/format.js';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { formatNumericSpec } from '../terminal/InspectionInput.jsx';
import { itemKey, itemValue, roleName } from '../terminal/inspectionState.js';
import SopLightboxModal from '../terminal/SopLightboxModal.jsx';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';
import { isPackingStep, readRecheckFields, ReworkFields, ReworkScopeBadge } from './ReworkScopePicker.jsx';
import SecondaryAuthModal from './SecondaryAuthModal.jsx';
import './ipqc.css';

const travelerPath = (row) => `/orders/${row.work_order_id}?unit_id=${row.unit_id}`;
const holdKinds = { process_inspection: '过程检验冻结', ipqc: 'IPQC 冻结', test: '测试冻结', fqc: '终检打回' };
const testSources = { device: '设备采集', manual: '人工录入', legacy: '历史导入', device_report: '设备报告', approved_manual_report: '已审核人工报告' };
const reworkStatuses = { open: '待认领', claimed: '返工中', awaiting_retest: '待复测', closed: '已关闭', superseded: '已替代' };
const badPartStatuses = {
    registered: '已登记', quarantined: '已隔离', reissue_requested: '待补发', reissued: '已补发',
    reinstalled: '已复装', closed: '已关闭', cancelled: '已取消',
};

const dispositions = { scrapped: '报废', returned_to_supplier: '退回供应商', reinspected_ok: '复检合格回库' };

function ReportPreview({ sn }) {
    if (!sn) return null;
    return <a className="mes-button mes-button--secondary" target="_blank" rel="noopener"
        href={`${MES_API}/trace/factory-test-report?${new URLSearchParams({ q: sn, disposition: 'inline' })}`}>
        出厂测试报告 PDF
    </a>;
}

export default function FqcQueueTab({ onChange = () => {}, can = () => true }) {
    const canViewOrders = can('view work orders');
    const [status, setStatus] = useState('all');
    const [term, setTerm] = useState('');
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState(null);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [receipt, setReceipt] = useState(null);
    useEffect(() => {
        if (term.trim() === search) return;
        const timer = setTimeout(() => { setSearch(term.trim()); setPage(1); }, 300);
        return () => clearTimeout(timer);
    }, [term, search]);
    const params = new URLSearchParams({ page, per_page: 12, status });
    if (search) params.set('q', search);
    const queue = useQualityQuery(`${QUALITY_API}/fqc-queue?${params}`, revision);
    const rows = (queue.data ?? []).filter((row) => !queue.loading || row.unit_id !== receipt?.unitId);

    function record(result, semiFinished) {
        const orderId = selected.work_order_id ?? selected.order_id ?? result?.unit?.order_id ?? result?.work_order_id ?? result?.order_id ?? selected.detail?.order?.id;
        const unitId = selected.unit_id ?? result?.unit?.id ?? result?.unit_id;
        setReceipt({ ...result, sn: selected.sn, unitId, orderId, semiFinished });
        setSelected(null);
        setRevision((value) => value + 1);
        onChange();
    }

    const menu = useContextMenu();
    const refresh = () => setRevision((value) => value + 1);
    useWorkbenchCommands([
        { id: 'fqc:refresh', group: 'FQC 终检放行', title: '刷新待放行产品', icon: RefreshCw, disabled: queue.loading, run: refresh },
        ...[['all', '全部'], ['ready', '可放行'], ['shortage_blocked', '欠料拦截中']].map(([value, label]) => ({
            id: `fqc:status:${value}`, group: 'FQC 终检放行', title: `筛选：${label}`, icon: BadgeCheck,
            hint: value === status ? '当前筛选' : undefined, run: () => { setPage(1); setStatus(value); },
        })),
    ]);
    const rowMenu = (row) => [
        { label: `${row.sn ?? '整机'} · ${row.order_no ?? ''}` },
        { t: row.fqc_blocked_by_shortage ? '查看欠料与证据' : '签署 FQC 放行', Icon: BadgeCheck, r: '双击', onClick: () => setSelected(row) },
    ];

    const packingPath = canViewOrders && receipt?.orderId
        ? `/orders/${receipt.orderId}?${new URLSearchParams({
            ...(receipt.unitId != null ? { unit_id: String(receipt.unitId) } : {}),
            tab: 'packing',
        })}`
        : null;

    return (
        <div className="grid gap-4">
            {receipt?.rejected && <InlineAlert tone="ok">{receipt.semiFinished ? '半成品' : '整机'} {receipt.sn} 已打回返工。</InlineAlert>}
            {receipt?.receipt?.verified && <Card title="FQC 放行签名回执" actions={<Badge tone="ok">签名已验证</Badge>}>
                <div className="grid gap-3">
                    <dl className="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm mes-numeric">
                        <dt>{receipt.semiFinished ? '半成品' : '成品'} SN</dt><dd>{receipt.sn}</dd>
                        <dt>签名编号</dt><dd className="break-all">{receipt.receipt.id}</dd>
                        <dt>核验方式</dt><dd>{receipt.signature?.method === 'pin' ? 'PIN' : '密码'}</dd>
                        <dt>核验时间</dt><dd>{formatDateTime(receipt.receipt.verified_at)}</dd>
                    </dl>
                    <InlineAlert tone="info" title="后续流程指引">
                        {receipt.semiFinished
                            ? '半成品已通过终检。完成剩余工序后，请扫描半成品仓库位码办理半成品入库。'
                            : 'FQC 已放行，下一步请前往工单流转卡「包装与入库」完成装箱入库，再至「发运管理」扫码装车。'}
                    </InlineAlert>
                    <div className="mes-button-row">
                        {packingPath && (
                            <Link className="mes-button mes-button--primary" to={packingPath}>
                                <PackageCheck size={14} aria-hidden="true" />{receipt.semiFinished ? '前往流转卡办理半成品入库' : '前往流转卡「包装与入库」'}
                            </Link>
                        )}
                        {!receipt.semiFinished && can('execution.ship') && <Link className={`mes-button ${packingPath ? 'mes-button--secondary' : 'mes-button--primary'}`} to="/shipping">
                            <Truck size={14} aria-hidden="true" />前往发运管理
                        </Link>}
                        {canViewOrders && <ReportPreview sn={receipt.sn} />}
                    </div>
                </div>
            </Card>}
            <Card title="待 FQC 放行" actions={<Button variant="secondary" disabled={queue.loading} onClick={refresh}>
                <RefreshCw size={14} aria-hidden="true" />刷新
            </Button>}>
                <div className="ws-toolbar">
                    <div className="mes-button-row" role="group" aria-label="终检放行状态">
                        {[['all', '全部'], ['ready', '可放行'], ['shortage_blocked', '欠料拦截中']].map(([value, label]) =>
                            <button key={value} type="button" className="ws-chip" aria-pressed={value === status}
                                onClick={() => { setPage(1); setStatus(value); }}>
                                {label}{queue.meta?.counts && `（${queue.meta.counts[value]}）`}
                            </button>)}
                    </div>
                    <div className="min-w-60 flex-1">
                        <Input type="search" label="搜索 SN / PSN / 工单号" maxLength={120} value={term} onChange={(event) => setTerm(event.target.value)} />
                    </div>
                </div>
                {queue.loading && <p role="status">正在读取待放行产品…</p>}
                {queue.error && <InlineAlert tone="danger">{qualityError(queue.error)}</InlineAlert>}
                {!queue.loading && !queue.error && !rows.length && <EmptyState icon={Search} title="暂无待放行整机或半成品"
                    description={search || status !== 'all' ? '调整状态筛选或搜索条件后再试。' : '需要终检的产品完成生产工序后会进入 FQC 终检队列。'}
                    actions={search || status !== 'all' ? <Button variant="secondary" onClick={() => { setTerm(''); setSearch(''); setStatus('all'); setPage(1); }}>清空筛选</Button> : undefined} />}
                {rows.length > 0 && <div className="mes-table">
                    <div className="mes-table__scroll">
                        <table aria-label="待 FQC 放行">
                            <thead><tr>{['工单', '产品 SN', '产品 / 版本', '已通过工序', '操作'].map((label) => <th key={label} scope="col">{label}</th>)}</tr></thead>
                            <tbody>{rows.map((row) => <QueueRow key={row.card_id} row={row} canViewOrders={canViewOrders} onSelect={setSelected}
                                selected={selected?.unit_id === row.unit_id} menu={menu} items={rowMenu(row)} />)}</tbody>
                        </table>
                    </div>
                </div>}
                <ContextMenu {...menu.props} />
                <QualityPager meta={queue.meta} onPage={setPage} />
            </Card>
            <AnimatedDrawer open={Boolean(selected)} title="FQC 放行检查" size="xl" onClose={() => setSelected(null)}>
                {selected && <FqcEvidence key={selected.unit_id} row={selected} canViewOrders={canViewOrders} onVerified={record} />}
            </AnimatedDrawer>
        </div>
    );
}

function FqcEvidence({ row, canViewOrders, onVerified }) {
    // Older queue responses omit summaries. Only users with work-order access can use that read path.
    const path = canViewOrders && row.order_no === undefined
        ? `${MES_API}/orders/${row.work_order_id}/traveler?unit_id=${row.unit_id}`
        : `${QUALITY_API}/fqc-queue?unit_id=${row.unit_id}`;
    const focus = useQualityQuery(path);
    if (focus.error) return <InlineAlert tone="danger">{qualityError(focus.error)}</InlineAlert>;
    if (!focus.data) return <p role="status">正在读取终检证据…</p>;
    return <FqcChecklist row={{ ...row, detail: focus.data }} canViewOrders={canViewOrders} onVerified={onVerified} />;
}

function QueueRow({ row, onSelect, canViewOrders, selected, menu, items }) {
    return (
        <tr className="mes-numeric" aria-selected={Boolean(selected)} tabIndex={0} title="右键或 Shift+F10 打开操作菜单"
            onContextMenu={(event) => menu.open(event, items)}
            onKeyDown={(event) => { if (event.target === event.currentTarget) menu.keyboard(items)(event); }}
            onDoubleClick={(event) => { if (!event.target.closest?.('a, button')) onSelect(row); }}>
            <td>{canViewOrders ? <Link className="underline text-mes-teal-hover mes-mono" to={travelerPath(row)}>{row.order_no ?? '查看工单'}</Link> : <span className="mes-mono">{row.order_no}</span>}</td>
            <td>
                <span className="mes-mono">{row.sn}</span>
                {row.end_mode === 'semi_finished' && <Badge tone="info">半成品</Badge>}
                {row.fqc_blocked_by_shortage && <div>
                    <Badge tone="danger">欠料拦截中（{row.open_shortages_count} 项）</Badge>
                    {Array.isArray(row.open_shortages_summary) && row.open_shortages_summary.map((item) =>
                        <p key={item.id}>{item.material_code} · 剩余 {item.remaining_qty}</p>)}
                </div>}
                {Number(row.historical_shortages_count) > 0 && <Badge tone="ok">曾欠料已补齐（{row.historical_shortages_count} 条）</Badge>}
            </td>
            <td>{row.product_name ?? row.product_code ?? '—'} / {row.revision ?? '—'}</td>
            <td>{row.completed_steps ?? '—'} / {row.total_steps ?? '—'}</td>
            <td><div className="mes-button-row">
                <Button variant="secondary" onClick={() => onSelect(row)}>{row.fqc_blocked_by_shortage ? '查看欠料与证据' : '签署 FQC 放行'}</Button>
                {canViewOrders && <ReportPreview sn={row.sn} />}
            </div></td>
        </tr>
    );
}

function OverviewPanel({ title, summary, initiallyOpen = false, children }) {
    const [open, setOpen] = useState(initiallyOpen);
    return <div className="rounded-lg border border-mes-border">
        <button type="button" className="flex min-h-11 w-full flex-wrap items-center gap-2 px-3 py-2 text-left font-semibold"
            aria-expanded={open} onClick={() => setOpen(!open)}>
            {open ? <ChevronDown size={16} aria-hidden="true" /> : <ChevronRight size={16} aria-hidden="true" />}{title}
            {summary && <span className="ml-auto text-xs mes-muted">{summary}</span>}
        </button>
        {open && <div className="grid gap-3 border-t border-mes-border p-3">{children}</div>}
    </div>;
}

function InspectionResult({ label, item, record }) {
    const value = itemValue(item, record);
    const verdict = record?.verdict;
    const display = typeof value === 'boolean' ? (value ? '合格 / OK' : '不合格 / NG')
        : item.type === 'numeric' ? displayInspectionDecimal(value, item.precision) : value;
    return <div className="flex flex-wrap items-center gap-2">
        <span className="mes-muted">{label}</span>
        <strong>{display === '' || display == null ? '—' : [display, item.unit].filter(Boolean).join(' ')}</strong>
        <Badge tone={verdict === 'ok' ? 'ok' : verdict === 'ng' ? 'danger' : 'neutral'}>
            {verdict === 'ok' ? '合格' : verdict === 'ng' ? '不合格' : '待检'}
        </Badge>
        {record?.recorded_by_name && <span>{record.recorded_by_name}</span>}
        {record?.note && <span className="mes-muted">{record.note}</span>}
    </div>;
}

function InspectionCycle({ sheets, cycle, setLightbox }) {
    const byItem = (rows) => new Map((rows ?? []).map((row) => [itemKey(row.action_id, row.item_id), row]));
    const self = byItem(cycle.items);
    const reviews = byItem(cycle.ipqc_items);
    const galleryItems = (cycle.evidences ?? []).map((photo) => ({
        ...photo, url: appPath(photo.url), caption: photo.original_name || photo.filename || '检验照片',
    }));

    return <>
        {sheets.map((sheet) => <div key={sheet.id} className="grid gap-2">
            <h5 className="font-medium">{sheet.parameters?.title || sheet.name}</h5>
            {(sheet.parameters?.items ?? []).map((item) => {
                const key = itemKey(sheet.id, item.id);
                const spec = item.type === 'numeric' ? formatNumericSpec(item) : [item.standard, item.method].filter(Boolean).join(' · ');
                return <div key={key} className="grid gap-2 rounded-md bg-slate-50 p-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                    <div><strong>{item.label}</strong>{spec && <p className="mes-muted">{spec}</p>}</div>
                    <div className="grid gap-1">
                        <InspectionResult label="自检" item={item} record={self.get(key)} />
                        {reviews.has(key) && <InspectionResult label="IPQC 复核" item={item} record={reviews.get(key)} />}
                    </div>
                </div>;
            })}
        </div>)}
        {galleryItems.length > 0 && <div className="mes-button-row">
            {galleryItems.map((photo, index) => <button type="button" key={photo.id ?? photo.url}
                onClick={() => setLightbox({ items: galleryItems, index })}>
                <img src={photo.url} alt={photo.caption} loading="lazy" className="h-20 w-24 rounded object-cover" />
                {photo.invalidated_at && <Badge tone="warning">已失效</Badge>}
            </button>)}
        </div>}
    </>;
}

const inspectionRows = (inspection) => [...(inspection.items ?? []), ...(inspection.ipqc_items ?? [])];
const countNg = (items) => items.filter((item) => item.verdict === 'ng').length;

function InspectionStep({ number, step, routeStep, inspection, checks, setLightbox }) {
    const name = routeStep?.name ?? step?.name ?? '未命名工序';
    const cycle = inspection.cycle ?? step?.cycle;
    const ng = countNg(inspectionRows(inspection));
    const signatures = (inspection.signatures ?? []).filter((sign) => !sign.invalidated_at
        && !inspection.gate?.stale_signatures?.some((ref) => ref.action_id === sign.action_id && ref.role_type === sign.role_type));
    const history = inspection.previous_cycles ?? [];
    return <article className="grid gap-2 border-b border-mes-border pb-3 last:border-0 last:pb-0">
        <header className="mes-button-row">
            <h4 className="font-semibold">工序 {number} · {name}</h4>
            {cycle != null && <Badge>第 {cycle} 轮</Badge>}
            {ng > 0 && <Badge tone="danger">NG {ng}</Badge>}
            {signatures.map((sign) => <Badge key={sign.id ?? itemKey(sign.action_id, sign.role_type)} tone="ok">
                {roleName(sign.role_type)} · {sign.signer_name || '姓名未提供'} · {formatDateTime(sign.signed_at)}
            </Badge>)}
        </header>
        <InspectionCycle sheets={inspection.sheets ?? []} cycle={inspection} setLightbox={setLightbox} />
        {checks.map((check) => <p key={check.id} className="flex flex-wrap items-center gap-2">
            <Badge tone={check.passed ? 'ok' : 'danger'}>{check.passed ? '抽检合格' : '抽检不合格'}</Badge>
            第 {check.cycle} 轮 · {check.inspector_name || '巡检员'} · {formatDateTime(check.created_at)} {check.observations}
        </p>)}
        {history.length > 0 && <OverviewPanel title={`查看历史轮次（${history.length} 轮）`}>
            {history.map((previous) => <div key={previous.cycle} className="grid gap-2">
                <strong>第 {previous.cycle} 轮</strong>
                <InspectionCycle sheets={previous.sheets ?? inspection.sheets ?? []} cycle={previous} setLightbox={setLightbox} />
            </div>)}
        </OverviewPanel>}
    </article>;
}

function ShortageHistory({ rows, blocked }) {
    const statuses = { pending: '待主管审批', open: '待补齐', resolved: '已补齐', cancelled: '已撤销', rejected: '已驳回' };
    const events = [['requested', '申请'], ['authorized', '放行'], ['resolved', '补齐'], ['cancelled', '撤销'], ['rejected', '驳回']];
    return <OverviewPanel title="欠料放行与补齐记录" summary={`${rows.length} 条`} initiallyOpen={blocked}>
        {!rows.length && <p className="mes-muted">暂无欠料记录</p>}
        {rows.map((row) => <article key={row.id} className="grid gap-1 border-b border-mes-border pb-2">
            <header className="mes-button-row">
                <Badge tone={row.status === 'open' ? 'danger' : row.status === 'resolved' ? 'ok' : 'neutral'}>
                    {statuses[row.status] ?? '待核对'}
                </Badge>
                <strong>工序 {row.step_no} · {row.step_name} · 第 {row.cycle} 轮</strong>
            </header>
            <p>{row.material_code} {row.material_name} {row.material_revision} · {row.kind === 'deferred_sn' ? '待补录 SN' : '欠料'} {row.qty_short}
                {' '}· 已补齐 {row.qty_resolved}{row.status === 'open' && ` · 剩余 ${row.remaining_qty}`}</p>
            <p>{row.reason}</p>
            {events.map(([event, label]) => row[event + '_at'] && <p className="mes-muted" key={event}>
                {label} · {row[event + '_by_name'] ?? '姓名未提供'} · {formatDateTime(row[event + '_at'])}
            </p>)}
            {row.cancel_reason && <p>撤销原因 · {row.cancel_reason}</p>}
            {row.reject_reason && <p>驳回原因 · {row.reject_reason}</p>}
        </article>)}
    </OverviewPanel>;
}

function QualityOverview({ detail, routeSteps, workSteps, blocked }) {
    const [lightbox, setLightbox] = useState(null);
    const inspections = detail.inspections ?? [];
    const spotChecks = detail.ipqc_records ?? [];
    const materials = detail.materials ?? [];
    const tests = detail.tests ?? [];
    const holds = detail.holds ?? [];
    const reworks = detail.reworks ?? [];
    const cases = detail.bad_part_cases ?? [];
    const activeMaterials = materials.filter((row) => !row.unbound_at).length;
    const exceptions = holds.length + reworks.length + cases.length;
    const results = inspections.flatMap(inspectionRows);
    const photos = inspections.flatMap((row) => row.evidences ?? []).filter((photo) => !photo.invalidated_at);
    const steps = new Map((detail.steps ?? []).map((step) => [Number(step.number), step]));
    const groups = new Map(inspections.map((row) => [Number(row.step ?? row.step_no), { inspection: row, checks: [] }]));
    for (const check of spotChecks) {
        const number = Number(check.step_no ?? check.step);
        if (!groups.has(number)) groups.set(number, { inspection: {}, checks: [] });
        groups.get(number).checks.push(check);
    }
    const metrics = [
        ['已完成工序', `${workSteps.filter((step) => step.state === 'completed').length} / ${workSteps.length}`],
        ['检验项', results.length], ['NG', countNg(results)], ['让步放行', holds.filter((hold) => hold.disposition_type === 'concession').length],
        ['现场抽检', spotChecks.length], ['检验照片', photos.length], ['关键物料', activeMaterials], ['测试', tests.length], ['异常记录', exceptions],
    ];

    return <section aria-label="过程质量一屏总览" className="mes-numeric grid min-w-0 gap-2 break-words text-sm">
        <h3 className="text-base font-semibold">过程质量一屏总览</h3>
        <dl className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,6rem),1fr))] gap-2">
            {metrics.map(([label, value]) => <div key={label} className="rounded-md bg-slate-50 p-2 text-center">
                <dt className="text-xs mes-muted">{label}</dt><dd className="font-semibold">{value}</dd>
            </div>)}
        </dl>
        <ShortageHistory rows={detail.shortages ?? []} blocked={blocked} />
        {groups.size ? <OverviewPanel title="各工序过程检验、照片与巡检" initiallyOpen>
            {[...groups].sort(([a], [b]) => a - b).map(([number, group]) => <InspectionStep key={number} number={number}
                step={steps.get(number)} routeStep={routeSteps.get(number)} {...group} setLightbox={setLightbox} />)}
        </OverviewPanel> : <p className="mes-muted">暂无过程检验或现场抽检记录</p>}
        <OverviewPanel title="关键物料绑定与台架测试" summary={`关键物料 ${activeMaterials} · 测试 ${tests.length}`}>
            {!materials.length && !tests.length && <p className="mes-muted">暂无物料绑定或台架测试记录</p>}
            {materials.map((row) => <p key={row.id}>
                <strong>{row.material?.code} {row.material?.name}</strong> · {row.identifier} · 数量 {row.quantity} · 绑定于 {formatDateTime(row.bound_at)}
                {row.unbound_at && <Badge tone="warning">已解绑</Badge>}
            </p>)}
            {tests.map((test) => <p key={test.id}>
                工序 {test.step_no} · 第 {test.cycle} 轮 · {test.run_key} · {testSources[test.source] ?? test.source} {' '}
                <Badge tone={test.verdict === 'pass' ? 'ok' : test.verdict === 'fail' ? 'danger' : 'neutral'}>
                    {{ pass: '合格', fail: '不合格', rework: '返工' }[test.verdict] ?? '待判定'}
                </Badge>
                {' '}{formatDateTime(test.tested_at)} {test.reason}
            </p>)}
        </OverviewPanel>
        {exceptions ? <OverviewPanel title="异常、让步、返工与坏件记录" initiallyOpen>
            {holds.map((hold) => <div key={hold.id}>
                <strong>{holdKinds[hold.kind] ?? '质量冻结'}{hold.step_no != null && ` · 工序 ${hold.step_no}`}</strong> {hold.reason}
                {hold.disposition_type === 'concession' && <Badge tone="warning">让步放行 {hold.concession_ref ?? ''}</Badge>}
                {(hold.cleared_at || hold.clear_reason) && <p className="mes-muted">解冻于 {formatDateTime(hold.cleared_at)} · {hold.clear_reason}</p>}
            </div>)}
            {reworks.map((row) => <p key={row.id}>
                <strong>工序 {row.target_step} → 复测 {row.test_step}</strong> <Badge>{reworkStatuses[row.status] ?? '状态未知'}</Badge>
                {' '}<ReworkScopeBadge work={row} routeSteps={workSteps} />
                {' '}{row.reason} {row.repair_notes}
            </p>)}
            {cases.map((row) => <p key={row.id}>
                <strong>{row.case_no}</strong> <Badge>{badPartStatuses[row.status] ?? '状态未知'}</Badge> {row.defect_reason} {dispositions[row.quarantine_disposition] ?? row.disposition}
            </p>)}
        </OverviewPanel> : <div><Badge tone="ok">无异常、返工或坏件记录</Badge></div>}
        {lightbox && <div className="ipqc">
            <SopLightboxModal open items={lightbox.items} index={lightbox.index} sessionId={null} title="检验照片大图"
                onSelect={(index) => setLightbox({ ...lightbox, index })} onClose={() => setLightbox(null)} />
        </div>}
    </section>;
}

function FqcChecklist({ row, onVerified, canViewOrders }) {
    const [checked, setChecked] = useState([]);
    const [signing, setSigning] = useState(null);
    const selectId = useId();
    const checks = row.detail.route?.fqc ?? [];
    const semiFinished = (row.detail.route?.end_mode ?? row.end_mode) === 'semi_finished';
    const product = semiFinished ? '半成品' : '成品';
    const workstations = row.detail.workstations ?? [];
    const stationMap = new Map(workstations.map((stationRow) => [stationRow.id, stationRow]));
    const routeSteps = new Map((row.detail.route?.steps ?? []).map((step) => [Number(step.number), step]));
    const workSteps = (row.detail.steps ?? []).filter((step) => !isPackingStep(step) && !isPackingStep(routeSteps.get(Number(step.number))));
    const finalStep = workSteps.at(-1);
    const targets = workSteps.filter((step) => step.state === 'completed' || step.completed)
        .map((step) => ({ ...routeSteps.get(Number(step.number)), ...step, completed: true }));
    const stations = finalStep?.station_choices ?? [];
    const [station, setStation] = useState('');
    const [showReject, setShowReject] = useState(false);
    const blocked = Boolean(row.detail.fqc_blocked_by_shortage ?? row.fqc_blocked_by_shortage)
        || Number(row.detail.open_shortages_count ?? row.open_shortages_count) > 0
        || Boolean(row.detail.shortages?.some((item) => item.status === 'open'));
    const [rejecting, setRejecting] = useState(false);
    const [limitWarning, setLimitWarning] = useState('');
    const [error, setError] = useState('');

    async function reject(event) {
        event.preventDefault();
        if (blocked || rejecting || signing) return;
        const form = new FormData(event.currentTarget);
        const override = form.get('max_rework_override_reason')?.trim();
        if (!form.get('target_step') || (limitWarning && !override)) return;
        setRejecting(true);
        setError('');
        try {
            await api(`${QUALITY_API}/fqc/reject`, { method: 'POST', body: {
                unit_id: row.unit_id, target_step: Number(form.get('target_step')), reason: form.get('reason').trim(),
                ...readRecheckFields(form),
                ...(override && { max_rework_override_reason: override }),
            } });
            onVerified({ rejected: true }, semiFinished);
        } catch (failure) {
            if (failure.status === 422 && (failure.code ?? failure.details?.code) === 'MAX_REWORK_LIMIT_REACHED') {
                setLimitWarning(failure.details?.errors?.max_rework_override_reason?.[0] || '请填写超限返工原因后重新提交。');
                return;
            }
            const message = qualityError(failure);
            setError(/\p{Script=Han}/u.test(message) ? message : '打回失败，请核对工序和终检状态后重试。');
        } finally {
            setRejecting(false);
        }
    }

    const stationLabel = (id) => {
        const info = stationMap.get(Number(id));
        return info ? `${info.code} · ${info.name}` : `工位 #${id}`;
    };

    return (
        <div className="grid gap-4">
            {blocked && <InlineAlert tone="danger" title="欠料拦截中">
                本台仍有未关闭的欠料记录。请先在工位扫码补齐，再刷新终检队列。补齐前无法签署放行或打回返工。
            </InlineAlert>}
            <p className="mes-numeric">工单 {row.detail.order?.order_no ?? row.work_order_id} · SN {row.sn}</p>
            {canViewOrders && <Link className="text-mes-teal-hover underline" to={travelerPath(row)}>查看{semiFinished ? product : '整机'}流转卡</Link>}
            <QualityOverview detail={row.detail} routeSteps={routeSteps} workSteps={workSteps} blocked={blocked} />
            <fieldset className="grid gap-2" disabled={blocked}>
                <legend className="mb-2 font-semibold">逐项确认{product}检验要求</legend>
                {!checks.length && <p className="text-sm mes-muted">此版本没有额外的终检勾选项。</p>}
                {checks.map((item) => (
                    <label key={item} className="flex min-h-11 items-center gap-3 rounded-lg border border-mes-border p-2">
                        <input type="checkbox" checked={checked.includes(item)} onChange={(event) => {
                            setChecked(event.target.checked ? [...checked, item] : checked.filter((value) => value !== item));
                        }} />
                        {item}
                    </label>
                ))}
            </fieldset>
            {stations.length > 0 && <Select id={selectId} disabled={blocked} label="终检工位（可选）" value={station} onChange={(event) => setStation(event.target.value)}
                options={[{ value: '', label: '无需指定工位（独立 FQC 放行）' }, ...stations.map((id) => ({ value: id, label: stationLabel(id) }))]} />}
            <Button disabled={blocked || rejecting || checked.length !== checks.length}
                title={blocked ? '请先补齐欠料并刷新终检队列。' : rejecting ? '正在打回返工，请稍候。'
                    : checked.length !== checks.length ? '请先逐项勾选全部终检要求。' : undefined}
                onClick={() => setSigning({ unit_id: row.unit_id, checks: checked, ...(station ? { station_id: Number(station) } : {}) })}>
                确认清单并进入签署
            </Button>
            <div className="rounded-lg border border-mes-border p-3">
                <Button variant="secondary" disabled={blocked} aria-expanded={showReject} onClick={() => setShowReject(!showReject)}>FQC 不合格 / 打回返工</Button>
                <div hidden={!showReject}>
                {targets.length ? <form className="mt-3 grid gap-3" onSubmit={reject}>
                    <ReworkFields mode="fqc" disabled={blocked || rejecting || Boolean(signing)}
                        row={{ route_steps: targets, route_edges: row.detail.route?.edges ?? row.detail.graph?.edges }} />
                    <Input name="reason" label="打回原因" required pattern=".*\S.*" maxLength={1500} />
                    {limitWarning && <>
                        <InlineAlert tone="warning" title="已达到返工次数上限">{limitWarning}</InlineAlert>
                        <Input name="max_rework_override_reason" label="超限返工原因" required pattern=".*\S.*" maxLength={1500} />
                    </>}
                    {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                    <Button type="submit" variant="danger" disabled={blocked || rejecting || Boolean(signing)}>确认打回返工</Button>
                </form> : <p className="mes-muted">暂无可返工的已完成工序。</p>}
                </div>
            </div>
            <SecondaryAuthModal open={Boolean(signing)} title="签署 FQC 放行" endpoint={`${QUALITY_API}/fqc`} payload={signing}
                summary={<div><p className="mes-numeric">{product} SN <strong>{row.sn}</strong></p><p>已确认 {checked.length} 项终检要求</p></div>}
                onClose={() => setSigning(null)} onVerified={(result) => onVerified(result, semiFinished)} />
        </div>
    );
}
