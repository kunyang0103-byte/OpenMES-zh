import React, { useState } from 'react';
import { CalendarRange, Pencil, Plus, Power, RefreshCw, Trash2 } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';

const categories = { material: '料 · 材料', machine: '机 · 设备', method: '法 · 方法', man: '人 · 人员', environment: '环 · 环境' };
const categoryOptions = Object.entries(categories).map(([value, label]) => ({ value, label }));
const defaultReasonNames = {
    'Material Defect': '来料缺陷',
    'Material Shortage': '物料短缺',
    'Tool / Equipment Failure': '工装/设备故障',
    'Quality Issue': '质量异常',
    'Process Clarification Required': '工艺待确认',
    'Safety Concern': '安全隐患',
    'Measurement / Dimension Error': '尺寸/测量偏差',
    'Operator Assistance Required': '需要作业协助',
    'Inbound Quality — Inspection Failed': '来料检验不合格',
    'Inbound Quality - Inspection Failed': '来料检验不合格',
    'In-process Quality — Control Failed': '过程质控不合格',
    'In-process Quality - Control Failed': '过程质控不合格',
    'Other Issue': '其他异常',
    'Dimension out of spec': '尺寸超差',
    'Surface defect': '外观缺陷',
    'Wrong material': '错料',
    'Machine malfunction': '设备故障',
    'Operator error': '操作失误',
    'Quality Issue / Rework': '质量问题/返工',
    'Machine Breakdown': '设备故障停机',
    'Changeover / Setup': '换型/调试',
    'No Material Available': '待料停机',
    'No Operator Available': '缺员停机',
    'Planned Maintenance': '计划保养',
    'Scheduled Break': '计划休息',
    'Cleaning / Sanitation': '清洁/整理',
    'Waiting for Approval': '等待审批',
    Other: '其他',
};
const localizeReasonName = (name) => {
    if (typeof name !== 'string') return name;
    const trimmed = name.trim();
    return Object.hasOwn(defaultReasonNames, trimmed) ? defaultReasonNames[trimmed] : name;
};
const percent = (value) => value == null ? '—' : `${value}%`;
const trendColumns = [
    { key: 'date', label: '日期', nowrap: true },
    { key: 'total_units', label: '完成台数', numeric: true },
    { key: 'first_pass_units', label: '一次通过', numeric: true },
    { key: 'fpy_rate', label: '直通率', numeric: true, render: (row) => percent(row.fpy_rate) },
    { key: 'reworked_units', label: '返工台数', numeric: true },
    { key: 'defective_units', label: '未直通台数', numeric: true },
    { key: 'scrapped_units', label: '报废台数', numeric: true },
    { key: 'scrap_qty', label: '报废登记量', numeric: true },
];

function dateRange(days) {
    const today = new Date();
    const start = new Date(today);
    start.setDate(days ? today.getDate() - days + 1 : 1);
    return { from: formatDateTime(start).slice(0, 10), to: formatDateTime(today).slice(0, 10) };
}

function Ranking({ title, rows, total, cumulative = false, label = (row) => row.name }) {
    return <section className="min-w-0">
        <h3 className="mb-3 font-semibold">{title}</h3>
        {!rows.length && <p className="mes-muted">区间内暂无记录</p>}
        <ol className="grid gap-3">
            {rows.map((row, index) => {
                const pct = row.pct ?? (total ? Math.round(row.count / total * 1000) / 10 : 0);
                return <li key={row.scrap_reason_id ?? row.issue_type_id ?? index}>
                    <div className="flex flex-wrap justify-between gap-x-3 text-sm">
                        <span className="break-all">{label(row)}</span>
                        <span className="mes-numeric">{row.qty ?? row.count} · {percent(pct)}
                            {cumulative && <span className="mes-muted"> · 累计 {percent(row.cumulative_pct)}</span>}
                        </span>
                    </div>
                    <progress className="h-2 w-full accent-teal-600" aria-label={label(row)} value={pct} max={100} />
                </li>;
            })}
        </ol>
    </section>;
}

function Report({ data }) {
    const { fpy, ncr, scrap } = data;
    const { iqc, bad_parts: cases } = ncr;
    const validCases = cases.total - cases.cancelled;
    const metrics = [
        ['一次直通率（FPY）', percent(fpy.fpy_rate), `一次通过 ${fpy.first_pass_units} / 完成 ${fpy.total_units} 台`, 'brand'],
        ['IQC 来料合格率', percent(iqc.pass_rate), `合格 ${iqc.passed} / 已检 ${iqc.inspected} 批 · 全厂`, 'info'],
        ['坏件闭环（进行中 / 总计）', `${cases.in_progress} / ${cases.total}`, `已关闭 ${cases.closed} · 已取消 ${cases.cancelled}`,
            cases.in_progress ? 'warning' : 'ok'],
        ['区间报废总量', scrap.total_qty, `工单登记 ${scrap.total_entries} 笔 · 整机报废 ${fpy.scrapped_units} 台`,
            Number(scrap.total_qty) > 0 ? 'danger' : 'ok'],
    ];
    return <>
        <div className="ws-stat-grid">
            {metrics.map(([title, value, hint, tone]) => <div key={title} className={`ws-stat ws-stat--${tone} mes-kpi`}>
                <span>{title}</span>
                <strong className="mes-numeric">{value}</strong>
                <small>{hint}</small>
            </div>)}
        </div>
        <Card title="质量异常与坏件排行" actions={<Badge tone={ncr.overdue_actions_count ? 'warning' : 'ok'}>
            当前逾期未闭合措施 {ncr.overdue_actions_count} 项
        </Badge>}>
            <div className="grid gap-6 lg:grid-cols-3">
                <Ranking title="异常类型帕累托" rows={ncr.issues_pareto} cumulative label={(row) => localizeReasonName(row.name)} />
                <Ranking title="高发物料前五" rows={cases.top_materials} total={validCases} />
                <Ranking title="故障原因前五" rows={cases.top_reasons} total={validCases} label={(row) => localizeReasonName(row.name)} />
            </div>
            <p className="mes-muted mt-4">坏件排行排除已取消案例。来料按全厂开检批次统计，共 {iqc.total} 批，
                {Object.entries({ accept: '接收', accept_with_deviation: '让步接收', reject: '拒收', rework: '返工',
                    scrap: '报废', quarantine: '隔离', return_to_supplier: '退回供应商', pending: '待处置' })
                    .map(([key, label]) => `${label} ${iqc.dispositions[key] ?? 0} 批`).join('，')}。</p>
        </Card>
        <Card title="报废原因与分布">
            <div className="grid gap-6 lg:grid-cols-3">
                <Ranking title="报废原因帕累托" rows={scrap.by_reason} cumulative label={(row) => localizeReasonName(row.name)} />
                <Ranking title="5M 分类分布" rows={scrap.by_category} label={(row) => categories[row.category] ?? '未分类'} />
                <Ranking title="产线报废量" rows={scrap.by_line} label={(row) => row.line_name} />
            </div>
        </Card>
        <Card title="每日直通与报废趋势">
            <p className="mes-muted mb-3">整机按报废决定、终检或完工日期逐台统计。报废登记量按工单登记日期汇总，两者分别计量。</p>
            <DataTable label="每日直通与报废趋势" columns={trendColumns} rows={fpy.daily_trend} rowKey={(row) => row.date} searchable={false} />
        </Card>
    </>;
}

const blankReason = { code: '', name: '', category: 'material', description: '', sort_order: 0, is_active: true };

function ReasonEditor({ draft, setDraft, busy, onSave }) {
    const field = (key) => ({
        value: draft[key] ?? '',
        onChange: (event) => setDraft({ ...draft, [key]: event.target.value }),
    });
    return <form onSubmit={onSave} className="mes-stack">
        <h3 className="font-semibold">{draft.id ? '编辑报废原因' : '新建报废原因'}</h3>
        <fieldset disabled={busy} className="grid gap-3 md:grid-cols-3">
            <Input label="原因编码" {...field('code')} required maxLength={20} />
            <Input label="原因名称" {...field('name')} required maxLength={255} />
            <Select label="5M 分类" {...field('category')} options={categoryOptions} />
            <Input label="说明" {...field('description')} maxLength={2000} />
            <Input label="排序号" {...field('sort_order')} type="number" required min={0} max={32767} />
            <label className="mes-button-row">
                <input type="checkbox" checked={draft.is_active} onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} />
                启用此原因
            </label>
        </fieldset>
        <div className="mes-button-row">
            <Button type="submit" disabled={busy}>{busy ? '保存中…' : '保存原因'}</Button>
            <Button variant="secondary" disabled={busy} onClick={() => setDraft(null)}>取消</Button>
        </div>
    </form>;
}

function ReasonDictionary({ onSaved }) {
    const [filters, setFilters] = useState({ q: '', category: '', is_active: '' });
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [draft, setDraft] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState(null);
    const params = new URLSearchParams({ page, per_page: 20 });
    Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
    const list = useQualityQuery(`${QUALITY_API}/scrap-reasons?${params}`, revision);
    const editable = list.meta?.can_manage_reasons === true && !list.meta.read_only;
    const rows = list.data ?? [];

    function filter(key, value) {
        setFilters({ ...filters, [key]: value });
        setPage(1);
    }

    function edit(row) {
        setDraft(row);
        setFeedback(null);
    }

    async function write(action, row) {
        if (busy) return;
        const reasonPath = `${QUALITY_API}/scrap-reasons/${row.id}`;
        setBusy(true);
        setFeedback(null);
        try {
            if (action === 'delete') {
                await api(reasonPath, { method: 'DELETE' });
            } else if (action === 'toggle') {
                const togglePath = `${reasonPath}/toggle-active`;
                await api(togglePath, { method: 'POST' });
            } else {
                const body = { code: row.code.trim(), name: row.name.trim(), category: row.category,
                    description: row.description?.trim() || null, sort_order: Number(row.sort_order), is_active: row.is_active };
                if (row.id) await api(reasonPath, { method: 'PATCH', body });
                else await api(`${QUALITY_API}/scrap-reasons`, { method: 'POST', body });
            }
            setDraft(null);
            setFeedback({ tone: 'ok', message: action === 'delete' ? '报废原因已删除。' : '报废原因已保存。' });
            if (action === 'delete' && page > 1 && rows.length === 1) setPage(page - 1);
            setRevision((value) => value + 1);
            onSaved();
        } catch (error) {
            setFeedback({ tone: 'danger', message: qualityError(error) });
        } finally {
            setDeleting(null);
            setBusy(false);
        }
    }

    const columns = [
        { key: 'code', label: '编码', render: (row) => <span className="mes-mono">{row.code}</span>, value: (row) => row.code },
        { key: 'name', label: '原因名称', value: (row) => localizeReasonName(row.name) },
        { key: 'category', label: '5M 分类', render: (row) => <Badge tone="info">{categories[row.category] ?? '未分类'}</Badge> },
        { key: 'description', label: '说明' },
        { key: 'sort_order', label: '排序号', numeric: true },
        { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
    ];
    useWorkbenchCommands([
        editable && { id: 'scrap-reason:create', group: '报废原因字典', title: '新建报废原因', icon: Plus, shortcut: 'n',
            disabled: busy || !!draft, run: () => edit(blankReason) },
    ]);
    const rowMenu = editable ? (row) => [
        { label: `${row.code} · ${localizeReasonName(row.name)}` },
        { t: '编辑', Icon: Pencil, r: '双击', disabled: busy || !!draft, onClick: () => edit(row) },
        { t: row.is_active ? '停用' : '启用', Icon: Power, disabled: busy || !!draft, onClick: () => write('toggle', row) },
        '-',
        { t: '删除', Icon: Trash2, danger: true, disabled: busy || !!draft, onClick: () => setDeleting(row) },
    ] : undefined;
    if (editable) columns.push({ key: 'actions', label: '操作', sortable: false, render: (row) =>
        <div className="mes-button-row">
            <Button variant="secondary" disabled={busy || !!draft} onClick={() => edit(row)}>编辑</Button>
            <Button variant="secondary" disabled={busy || !!draft} onClick={() => write('toggle', row)}>{row.is_active ? '停用' : '启用'}</Button>
            <Button variant="danger" disabled={busy || !!draft} onClick={() => setDeleting(row)}>删除</Button>
        </div> });

    return <Card title="报废原因字典" className="mes-stack" actions={editable
        ? <Button disabled={busy || !!draft} title="新建报废原因（N）" onClick={() => edit(blankReason)}><Plus size={15} aria-hidden="true" />新建报废原因</Button>
        : list.meta?.read_only && <Badge>只读</Badge>}>
        {feedback && <InlineAlert tone={feedback.tone}>{feedback.message}</InlineAlert>}
        {editable && draft && <ReasonEditor draft={draft} setDraft={edit} busy={busy}
            onSave={(event) => { event.preventDefault(); write('save', draft); }} />}
        <fieldset className="grid gap-3 md:grid-cols-3" disabled={busy || !!draft}>
            <Input label="搜索报废原因" type="search" placeholder="编码或名称" value={filters.q} maxLength={120}
                onChange={(event) => filter('q', event.target.value)} />
            <Select label="分类筛选" options={[{ value: '', label: '全部分类' }, ...categoryOptions]}
                value={filters.category} onChange={(event) => filter('category', event.target.value)} />
            <Select label="状态筛选" value={filters.is_active} onChange={(event) => filter('is_active', event.target.value)}
                options={[{ value: '', label: '全部状态' }, { value: '1', label: '已启用' }, { value: '0', label: '已停用' }]} />
        </fieldset>
        {list.error ? <InlineAlert tone="danger" actions={<Button onClick={() => setRevision(revision + 1)}>重试</Button>}>
            {qualityError(list.error)}
        </InlineAlert> : <DataTable label="报废原因字典" columns={columns} rows={rows} loading={list.loading} searchable={false}
            rowMenu={rowMenu} onRowOpen={editable ? (row) => { if (!busy && !draft) edit(row); } : undefined}
            emptyTitle="没有符合条件的报废原因"
            emptyDescription={editable ? '调整筛选条件，或新建一条报废原因。' : '调整筛选条件后再试。'} />}
        {!busy && !draft && <QualityPager meta={list.meta} onPage={setPage} />}
        {editable && deleting && <ConfirmDialog open title="删除报废原因" confirmLabel="确认删除" busy={busy} destructive
            onCancel={() => setDeleting(null)} onConfirm={() => write('delete', deleting)}>
            确认删除“{localizeReasonName(deleting.name)}”（{deleting.code}）吗？已被引用的原因只能停用。
        </ConfirmDialog>}
    </Card>;
}

export default function QualityAnalyticsTab({ onChange }) {
    const [range, setRange] = useState(() => dateRange(30));
    const [line, setLine] = useState('');
    const [revision, setRevision] = useState(0);
    const params = new URLSearchParams(range);
    if (line) params.set('line_id', line);
    const report = useQualityQuery(`${QUALITY_API}/analytics/overview?${params}`, revision);
    const refresh = () => setRevision((value) => value + 1);
    const lines = report.data?.lines ?? [];
    useWorkbenchCommands([
        { id: 'quality-analytics:refresh', group: '质量统计与报废', title: '刷新质量统计', icon: RefreshCw, disabled: report.loading, run: refresh },
        ...[7, 30, 0].map((days) => ({
            id: `quality-analytics:range:${days}`, group: '质量统计与报废', title: `统计区间：${days ? `近 ${days} 天` : '本月'}`,
            icon: CalendarRange, run: () => setRange(dateRange(days)),
        })),
    ]);
    return <div className="mes-stack">
        <Card className="mes-stack" title="质量统计分析" actions={<Button variant="secondary" onClick={refresh} disabled={report.loading}>
            <RefreshCw size={14} aria-hidden="true" />刷新
        </Button>}>
            <div className="grid gap-3 md:grid-cols-3">
                <Input label="开始日期" type="date" required value={range.from} onChange={(event) => setRange({ ...range, from: event.target.value })} />
                <Input label="结束日期" type="date" required value={range.to} onChange={(event) => setRange({ ...range, to: event.target.value })} />
                <Select label="产线" value={line} onChange={(event) => setLine(event.target.value)}>
                    <option value="">全部产线</option>
                    {line && !lines.length && <option value={line}>已选产线 #{line}</option>}
                    {lines.map((item) => <option key={item.id} value={item.id}>{item.code} · {item.name}</option>)}
                </Select>
            </div>
            <div className="flex flex-wrap items-center gap-2" role="group" aria-label="快捷日期范围">
                <CalendarRange size={15} className="mes-muted" aria-hidden="true" />
                {[7, 30, 0].map((days) => {
                    const preset = dateRange(days);
                    return <button type="button" key={days} className="ws-chip"
                        aria-pressed={preset.from === range.from && preset.to === range.to}
                        onClick={() => setRange(preset)}>
                        {days ? `近 ${days} 天` : '本月'}
                    </button>;
                })}
            </div>
        </Card>
        {report.loading && <p role="status">正在读取质量统计…</p>}
        {report.error && <InlineAlert tone="danger">{qualityError(report.error)}</InlineAlert>}
        {report.data && <Report data={report.data} />}
        <ReasonDictionary onSaved={() => { refresh(); onChange?.(); }} />
    </div>;
}
