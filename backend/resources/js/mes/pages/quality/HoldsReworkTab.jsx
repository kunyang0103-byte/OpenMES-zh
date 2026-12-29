import React, { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
    ClipboardPen, ExternalLink, FileWarning, Hammer, RefreshCw, ScanSearch, ShieldCheck, Unlock, Wrench,
} from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedDrawer, AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { ActionDialog, ReworkHistory, ReworkTransfers } from '../orders/OrderTravelerPage.jsx';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';
import { ReworkFields, travelerReworkSteps } from './ReworkScopePicker.jsx';
import SecondaryAuthModal from './SecondaryAuthModal.jsx';
import PreassemblyDisposition, { PreassemblyAction } from './PreassemblyDisposition.jsx';

const reason = { name: 'reason', label: '原因 / 说明', maxLength: 1000 };
const serialField = { name: 'serial', label: '整机 SN / PSN', scanner: true, maxLength: UNIT_IDENTIFIER_MAX_LENGTH };
const clearDispositionField = {
    name: 'disposition',
    label: '处置方式',
    type: 'select',
    required: false,
    defaultValue: '',
    options: [
        { value: '', label: '标准解冻' },
        { value: 'concession', label: '受控让步放行' },
    ],
};
const concessionRefField = {
    name: 'concession_ref',
    label: '让步审批单号',
    maxLength: 200,
};
const holdLabels = { process_inspection: '检验 NG', ipqc: '巡检冻结', test: '测试 NG', fqc: '终检冻结', bad_part: '坏件冻结', rework: '返工冻结' };
const stageLabels = {
    open_rework: '待发起返工', claim_rework: '待认领', repair_rework: '待修复',
    awaiting_reinspection: '待复检', ready_to_clear: '待签字解冻', authorize_retest: '待复核报告',
    other: '待处理', cleared: '已解除',
};
const unitStatuses = {
    shipped: '已发运', scrapped: '已报废', blocked: '已冻结', ready: '待生产', in_progress: '生产中',
    in_production: '生产中', packed: '已包装', active: '生产中', completed: '已完工',
};
const reworkStatuses = { open: '待认领', claimed: '修复中', awaiting_retest: '待复测', closed: '已关闭' };
const travelerPath = (row) => `/orders/${row.order_id}?unit_id=${row.unit_id}`;
const unitLabel = (row) => [row.serial, row.order_no].filter(Boolean).join(' · ');
const materialLabel = (row) => [row.material?.code, row.material?.name].filter(Boolean).join(' ');

function unitAction(context, config) {
    const identity = context.serial ? { serial: context.serial } : context.unit_id ? { unit_id: context.unit_id } : null;
    return {
        ...config,
        subject: [unitLabel(context), config.subject].filter(Boolean).join(' · '),
        fixed: { ...config.fixed, ...identity },
        fields: identity ? config.fields : [serialField, ...config.fields],
    };
}

function openRework(context) {
    return unitAction(context, {
        title: '发起返工', path: `${QUALITY_API}/rework`, fields: [reason], reworkRow: context,
    });
}

function stationField({ station_choices: choices = [], claimed_station_id: claimed }) {
    const options = choices.map(({ id, code, name }) => ({ value: id, label: `${code} · ${name}` }));
    const selected = options.find((option) => option.value === claimed)?.value ?? (options.length === 1 ? options[0].value : '');
    return {
        name: 'station_id', label: '实际工位', type: 'select', defaultValue: selected,
        options: selected ? options : [{ value: '', label: options.length ? '请选择实际工位' : '暂无可选工位' }, ...options],
    };
}

function claimRework(context) {
    return unitAction(context, {
        title: '认领返工', path: `${QUALITY_API}/rework/claim`, fields: [
            stationField(context), { name: 'scanned_unit', label: '回扫本台 SN / PSN', scanner: true, maxLength: UNIT_IDENTIFIER_MAX_LENGTH },
        ],
    });
}

function repairRework(context) {
    return unitAction(context, {
        title: '登记修复', path: `${QUALITY_API}/rework/repair`, fields: [stationField(context), { ...reason, label: '修复与换件说明' }],
    });
}

function authorizeRetest(context, reports) {
    return unitAction(context, {
        title: '授权复测', reworkRow: context, reports, path: `${QUALITY_API}/rework/authorize-retest`, signed: true, fields: [{
            name: 'report_id', label: '失败测试报告', type: 'select', defaultValue: reports[0].id,
            options: reports.map(({ id, step }) => ({ value: id, label: `工序 ${step} · 报告 #${id}`, extra: { step } })),
        }, reason],
    });
}

function clearHold(row, concessionOnly = false) {
    const legacy = row.guidance_stage === undefined;
    const fields = [];
    if (concessionOnly) fields.push(concessionRefField);
    else if (legacy || row.allow_concession) fields.push(clearDispositionField, {
        ...concessionRefField, showWhen: (values) => values.disposition === 'concession',
    });
    return unitAction(row, {
        title: concessionOnly ? '让步放行' : legacy ? '解冻' : '签字解冻',
        subject: `冻结 #${row.id} · ${row.reason}`, path: `${QUALITY_API}/holds/clear`, signed: true,
        fields: [...fields, { ...reason, label: '解冻原因' }],
        fixed: { hold_id: row.id, ...(concessionOnly && { disposition: 'concession' }) },
    });
}

function HoldActions({ row, start, refresh, can }) {
    switch (row.guidance_stage ?? row.stage) {
        case 'open_rework':
            return <div className="mes-button-row">
                <Button onClick={() => start(openRework(row))}>发起返工</Button>
                {row.allow_concession && <Button variant="secondary" onClick={() => start(clearHold(row, true))}>让步放行</Button>}
            </div>;
        case 'claim_rework':
            return can('execution.operate') ? <Button onClick={() => start(claimRework(row))}>认领返工</Button> : <span>等待操作员认领</span>;
        case 'repair_rework':
            return can('execution.operate') ? <Button onClick={() => start(repairRework(row))}>登记修复</Button> : <span>等待操作员登记修复</span>;
        case 'awaiting_reinspection':
            return <div className="mes-button-row">
                {can('view work orders') && <Link className="mes-button mes-button--primary" to={travelerPath(row)}>去工位流转卡</Link>}
                <Button variant="secondary" onClick={refresh}>刷新状态</Button>
            </div>;
        case 'ready_to_clear':
            return <>
                <Button onClick={() => start(clearHold(row))}>签字解冻</Button>
                {row.can_open_rework && <Button variant="secondary" onClick={() => start(openRework(row))}>发起返工</Button>}
            </>;
        case 'authorize_retest':
            return <div className="mes-button-row">
                {row.kind === 'test' && row.failed_report?.id && row.failed_report.step && !row.failed_report.reviewed_at &&
                    <Button onClick={() => start(authorizeRetest(row, [row.failed_report]))}>授权复测</Button>}
                <Button variant="secondary" onClick={() => start(openRework(row))}>发起返工</Button>
            </div>;
        case undefined:
            if (['ipqc', 'process_inspection'].includes(row.kind)) {
                return <Button variant="secondary" onClick={() => start(clearHold(row))}>解冻</Button>;
            }
    }
    return <span className="mes-muted">按原处置流程解除</span>;
}

// Right-click menu for an active hold: mirrors HoldActions (same handlers and permissions).
function holdMenu(row, { start, refresh, can, navigate }) {
    const items = [{ label: `冻结 #${row.id}${row.serial ? ` · ${row.serial}` : ''}` }];
    switch (row.guidance_stage ?? row.stage) {
        case 'open_rework':
            items.push({ t: '发起返工', Icon: Wrench, onClick: () => start(openRework(row)) });
            if (row.allow_concession) items.push({ t: '让步放行', Icon: ShieldCheck, onClick: () => start(clearHold(row, true)) });
            break;
        case 'claim_rework':
            if (can('execution.operate')) items.push({ t: '认领返工', Icon: Hammer, onClick: () => start(claimRework(row)) });
            break;
        case 'repair_rework':
            if (can('execution.operate')) items.push({ t: '登记修复', Icon: ClipboardPen, onClick: () => start(repairRework(row)) });
            break;
        case 'awaiting_reinspection':
            if (can('view work orders')) items.push({ t: '去工位流转卡', Icon: ExternalLink, onClick: () => navigate(travelerPath(row)) });
            items.push({ t: '刷新状态', Icon: RefreshCw, onClick: refresh });
            break;
        case 'ready_to_clear':
            items.push({ t: '签字解冻', Icon: Unlock, onClick: () => start(clearHold(row)) });
            if (row.can_open_rework) items.push({ t: '发起返工', Icon: Wrench, onClick: () => start(openRework(row)) });
            break;
        case 'authorize_retest':
            if (row.kind === 'test' && row.failed_report?.id && row.failed_report.step && !row.failed_report.reviewed_at) {
                items.push({ t: '授权复测', Icon: FileWarning, onClick: () => start(authorizeRetest(row, [row.failed_report])) });
            }
            items.push({ t: '发起返工', Icon: Wrench, onClick: () => start(openRework(row)) });
            break;
        case undefined:
            if (['ipqc', 'process_inspection'].includes(row.kind)) items.push({ t: '解冻', Icon: Unlock, onClick: () => start(clearHold(row)) });
            break;
        default:
    }
    if (row.serial && can('view work orders') && (row.guidance_stage ?? row.stage) !== 'awaiting_reinspection') {
        items.push('-', { t: '查看流转卡', Icon: ExternalLink, onClick: () => navigate(travelerPath(row)) });
    }
    return items.length > 1 ? items : [];
}

const scrapAction = {
    title: '登记整机报废', path: `${QUALITY_API}/scrap`, fields: [
        { name: 'approval_reference', label: '企业报废批准编号', maxLength: 150 },
        { name: 'approved_by_name', label: '企业批准人', maxLength: 100 },
        { name: 'approved_on', label: '批准日期', type: 'date' }, reason,
    ],
};
const replacementAction = { title: 'PMC 授权补投', path: `${QUALITY_API}/scrap/replacement`, fields: [] };

function locationField(bins) {
    const field = { name: 'location', label: '可用物料库位' };
    if (!bins.length) return { ...field, scanner: true, maxLength: 100 };
    return {
        ...field, type: 'select', options: [{ value: '', label: '请选择可用物料库位' }, ...bins.map(({ code, name, warehouse_name }) => ({
            value: code, label: [code, name].filter(Boolean).join(' · ') + (warehouse_name ? `（${warehouse_name}）` : ''),
        }))],
    };
}

function RecoveryDecision({ id, subject, bins, start, release = '质量放行', reject = '质量拒收' }) {
    return <div className="mes-button-row">
        <Button onClick={() => start({
            title: release, path: `${QUALITY_API}/salvage/${id}/release`, signed: true, subject, fields: [locationField(bins), reason],
        })}>{release}</Button>
        <Button variant="danger" onClick={() => start({
            title: reject, path: `${QUALITY_API}/salvage/${id}/reject`, signed: true, subject, fields: [reason],
        })}>{reject}</Button>
    </div>;
}

function PendingRecoveries({ rows, bins, start, loading, userId, canDecide }) {
    return <Card title="待判定拆回件（返工换件 / 报废拆件）">
        <DataTable label="待判定拆回件" rows={rows} rowKey={(row) => row.id ?? row.binding_id}
            loading={loading} searchable={false} columns={[
                { key: 'identifier', label: '拆回件条码' },
                { key: 'order_no', label: '工单号' },
                { key: 'serial_no', label: '整机 SN / PSN', value: (row) => row.serial_no ?? row.psn },
                { key: 'removed_at', label: '拆下时间', render: (row) => formatDateTime(row.removed_at) },
                { key: 'status', label: '状态', render: (row) => row.removed_at
                    ? <Badge tone="warning">待质量判定</Badge> : <Badge tone="info">待拆件</Badge> },
                { key: 'actions', label: '操作', sortable: false, render: (row) => {
                    if (row.preassembly_binding_id) return canDecide
                        ? <PreassemblyAction row={row} disabled={loading} userId={userId}
                            onOpen={() => start({ title: '预装件处置签核', preassembly: row })} />
                        : '请由质量人员签核';
                    if (!row.binding_id) return '预装件无单台绑定记录';
                    if (!row.removed_at) return '请先登记拆件';
                    return <RecoveryDecision id={row.binding_id} bins={bins} start={start}
                        subject={[row.order_no, row.serial_no ?? row.psn, row.identifier].filter(Boolean).join(' · ')}
                        release="质量放行回库" reject="报废拒收" />;
                } },
            ]} />
    </Card>;
}

function RecoveryTable({ materials, bins = [], start, can }) {
    function progress({ recovery, unbound_at }) {
        if (recovery?.decided_at) return recovery.decision === 'released'
            ? <Badge tone="ok">已放行 REC-{recovery.id}</Badge> : <Badge tone="danger">已拒收</Badge>;
        if (recovery?.removed_at) return <Badge tone="warning">待质量判定</Badge>;
        if (recovery?.approved_at) return <Badge tone="info">待拆件</Badge>;
        return <Badge>{unbound_at ? '已拆下' : '待批准'}</Badge>;
    }

    function actions(row) {
        const { id, recovery } = row;
        const subject = [materialLabel(row), row.identifier].filter(Boolean).join(' · ');
        if (!recovery && !row.unbound_at) return <Button onClick={() => start({
            title: '批准拆件回收', path: `${QUALITY_API}/salvage`, subject, fixed: { binding_id: id }, fields: [reason],
        })}>批准拆件回收</Button>;
        if (recovery?.approved_at && !recovery.removed_at && !recovery.decided_at && can('execution.operate')) return <Button onClick={() => start({
            title: '登记拆件', path: `${QUALITY_API}/salvage`, subject, fixed: { binding_id: id },
            fields: [{ name: 'part', label: '回扫拆下件条码', scanner: true, maxLength: 255 }, reason],
        })}>登记拆件</Button>;
        if (recovery?.removed_at && !recovery.decided_at) return <RecoveryDecision {...{ id, bins, subject, start }} />;
        return '—';
    }

    return <DataTable label="报废整机部件" searchable={false} rows={materials} columns={[
        { key: 'identifier', label: '部件条码' },
        { key: 'material', label: '物料', value: materialLabel },
        { key: 'unbound_at', label: '状态', render: (row) => row.unbound_at ? '已拆下' : '仍在装' },
        { key: 'recovery', label: '回收进度', sortable: false, render: progress },
        { key: 'action', label: '操作', sortable: false, render: actions },
    ]} />;
}

const severityLabels = { critical: '致命', major: '严重', minor: '轻微' };

export default function HoldsReworkTab({ onChange = () => {}, can = () => true, userId }) {
    const [params, setParams] = useSearchParams();
    const selectedSeverity = params.get('severity');
    const severity = selectedSeverity === 'severe' || Object.hasOwn(severityLabels, selectedSeverity) ? selectedSeverity : '';
    const [action, setAction] = useState(null);
    const [lotOpen, setLotOpen] = useState(false);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const [serial, setSerial] = useState('');
    const [lookup, setLookup] = useState('');
    const [unitRevision, setUnitRevision] = useState(0);
    const canViewOrders = can('view work orders');
    const navigate = useNavigate();
    const trace = useQualityQuery(canViewOrders && lookup ? `${MES_API}/trace/search?type=serial&q=${encodeURIComponent(lookup)}` : null, unitRevision);
    const unit = trace.data?.unit;
    const traveler = useQualityQuery(unit ? `${MES_API}/orders/${unit.order_id}/traveler?unit_id=${unit.id}` : null, unitRevision);
    const holds = useQualityQuery(`${QUALITY_API}/holds?active=1&page=${page}&per_page=20${severity ? '&severity=' + severity : ''}`, revision);
    const transfers = {
        operators: holds.meta?.rework_operators ?? [], can, userId,
        onDone: (title) => { setNotice(`${title}完成`); refresh(); },
    };
    const detail = traveler.data;
    const loading = trace.loading || traveler.loading;
    const context = {
        serial: unit?.sn ?? unit?.psn ?? (unit && lookup),
        order_no: detail?.order?.order_no ?? unit?.order_no ?? trace.data?.order?.order_no,
        order_id: unit?.order_id, unit_id: unit?.id,
    };
    const scrapped = unit?.status === 'scrapped';
    useWorkbenchCommands([
        { id: 'holds:refresh', group: '冻结与返工', title: '刷新活动冻结', icon: RefreshCw, disabled: holds.loading, run: () => refresh() },
        { id: 'holds:lot', group: '冻结与返工', title: '批次停用与影响范围追查', icon: ScanSearch, shortcut: 'l', run: () => setLotOpen(true) },
    ]);
    const packed = unit?.status === 'packed' || Boolean(trace.data?.packing?.packed_at);
    const unavailable = scrapped || packed || unit?.status === 'shipped';

    function refresh() {
        setRevision((value) => value + 1);
        setUnitRevision((value) => value + 1);
        onChange();
    }

    function complete(result, current) {
        const recovery = result?.decision === 'released' && result.recovered_lot_id ? ` · 回收批次 REC-${result.id}` : '';
        setNotice(`${current.title}完成${recovery}`);
        if (current.path === scrapAction.path && !unit && result?.unit) {
            const selected = result.unit.sn ?? result.unit.psn;
            if (selected) {
                setSerial(selected);
                setLookup(selected);
            }
        }
        setAction(null);
        refresh();
    }

    function startScrap(config) {
        setAction(unitAction(context, { ...config, fixed: unit?.order_id ? { order_id: unit.order_id } : {} }));
    }

    const columns = [
        { key: 'id', label: '冻结号', numeric: true },
        { key: 'serial', label: '整机 / 工单', render: (row) => row.serial
            ? <div className="grid gap-1 mes-numeric">
                {canViewOrders ? <Link className="text-mes-teal-hover underline mes-mono" to={travelerPath(row)}>{row.serial}</Link> : <span className="mes-mono">{row.serial}</span>}
                {row.order_no && <span className="mes-muted mes-mono">{row.order_no}</span>}
            </div>
            : row.card_id ? `单台 · 卡 #${row.card_id}` : `批次 #${row.batch_id}` },
        { key: 'kind', label: '类型与工序', render: (row) => <>
            {holdLabels[row.kind] ?? row.kind}
            {row.step_no != null && ` · 工序 ${row.step_no}${row.step_name ? ' ' + row.step_name : ''}`}
        </> },
        { key: 'reason', label: '冻结原因', render: (row) => <>
            {severityLabels[row.defect_code?.severity] && <Badge tone={row.defect_code.severity === 'critical' ? 'danger' : row.defect_code.severity === 'major' ? 'warning' : 'info'}>
                {severityLabels[row.defect_code.severity]}
            </Badge>}
            {row.defect_code && <Badge tone="danger">{row.defect_code.code} · {row.defect_code.name}</Badge>}
            <p>{row.reason}</p>
        </> },
        { key: 'guidance_stage', label: '当前进度与指引', render: (row) => <>
            <Badge tone={(row.guidance_stage ?? row.stage) === 'ready_to_clear' ? 'ok' : 'warning'}>{stageLabels[row.guidance_stage ?? row.stage] ?? '冻结中'}</Badge>
            {row.guidance_text && <p className="mt-1 text-sm mes-muted whitespace-normal">{row.guidance_text}</p>}
            <ReworkHistory work={row.rework} routeSteps={row.route_steps} />
        </> },
        { key: 'action', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            <HoldActions can={can} row={row} start={setAction} refresh={refresh} />
            <ReworkTransfers work={row.rework} context={row} {...transfers} />
        </div> },
    ];

    return (
        <div className="grid gap-4">
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <Card title="活动冻结" actions={<div className="mes-button-row">
                <Select label="缺陷严重度" value={severity} onChange={(event) => {
                    const next = new URLSearchParams(params);
                    if (event.target.value) next.set('severity', event.target.value);
                    else next.delete('severity');
                    setPage(1);
                    setParams(next);
                }} options={[{ value: '', label: '全部' }, { value: 'severe', label: '严重及致命' },
                    ...Object.entries(severityLabels).map(([value, label]) => ({ value, label }))]} />
                <Button variant="secondary" disabled={holds.loading} onClick={refresh}><RefreshCw size={14} aria-hidden="true" />刷新</Button>
                <Button onClick={() => setLotOpen(true)} title="批次停用与影响范围追查（L）"><ScanSearch size={15} aria-hidden="true" />批次停用与影响范围追查</Button>
            </div>}>
                {holds.error && <InlineAlert tone="danger">{qualityError(holds.error)}</InlineAlert>}
                <DataTable label="活动冻结" columns={columns} rows={holds.data ?? []} loading={holds.loading} searchable={false}
                    rowMenu={(row) => holdMenu(row, { start: setAction, refresh, can, navigate })}
                    emptyTitle={severity ? '当前严重度下没有活动冻结' : '暂无活动冻结'}
                    emptyDescription={severity ? '切换缺陷严重度为「全部」可查看其他冻结。' : '检验 NG、巡检或终检打回产生的冻结会出现在这里。'} />
                <QualityPager meta={holds.meta} onPage={setPage} />
            </Card>
            <PendingRecoveries rows={holds.meta?.pending_recoveries ?? []} bins={holds.meta?.recovery_bins ?? []}
                start={setAction} loading={holds.loading} userId={userId} canDecide={can('execution.quality')} />
            {canViewOrders && <Card title="返工与复测" className="grid gap-3">
                <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                    event.preventDefault();
                    setLookup(serial.trim());
                    setUnitRevision((value) => value + 1);
                }}>
                    <Input label="查询整机 SN / PSN" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} value={serial}
                        onChange={(event) => {
                            setSerial(event.target.value);
                            if (lookup !== event.target.value.trim()) setLookup('');
                        }} />
                    <Button type="submit" variant="secondary" disabled={!serial.trim()}
                        title={!serial.trim() ? '请先扫描或输入整机 SN / PSN。' : undefined}>查看返工记录</Button>
                </form>
                {(trace.error || traveler.error) && <InlineAlert tone="danger">{qualityError(trace.error ?? traveler.error)}</InlineAlert>}
                {loading && <p role="status">正在读取整机记录…</p>}
                {!loading && unit && <div className="text-sm mes-numeric">
                    <Link className="text-mes-teal-hover underline" to={travelerPath(context)}>{unitLabel(context)} · 查看流转卡</Link>
                    <Badge>{unitStatuses[unit.status] ?? '状态未知'}</Badge>
                    {detail && <UnitRework detail={detail} context={context} unavailable={unavailable} start={setAction} transfers={transfers}
                        activeHold={holds.data?.find((row) => row.unit_id === unit.id && row.rework)} />}
                </div>}
            </Card>}
            <Card title="整机报废与拆件回收（REC-*）" className="grid gap-3">
                {!loading && unit && <p className="mes-numeric">{unitLabel(context)}</p>}
                <div className="mes-button-row">
                    <Button variant="secondary" disabled={loading || unavailable} onClick={() => startScrap(scrapAction)}
                        title={loading ? '正在读取整机记录，请稍候。' : scrapped ? '该整机已报废。'
                            : unit?.status === 'shipped' ? '已发运的整机不能登记报废。' : packed ? '请先拆包再登记整机报废。' : undefined}>登记整机报废</Button>
                    {can('create work orders') && <Button variant="secondary" disabled={loading || (unit && !scrapped)}
                        title={loading ? '正在读取整机记录，请稍候。' : unit && !scrapped ? '仅已报废整机可发起补投。' : undefined}
                        onClick={() => startScrap(replacementAction)}>PMC 授权补投</Button>}
                </div>
                {!loading && !holds.loading && scrapped && detail &&
                    <RecoveryTable can={can} materials={detail.materials ?? []} bins={holds.meta?.recovery_bins} start={setAction} />}
            </Card>
            <AnimatedDrawer open={lotOpen} size="lg" title="批次停用与影响范围追查" onClose={() => setLotOpen(false)}>
                {lotOpen && <LotImpact canViewOrders={canViewOrders} onChange={refresh} />}
            </AnimatedDrawer>
            {action?.preassembly ? <PreassemblyDisposition row={action.preassembly} onClose={() => setAction(null)}
                onDone={(result) => complete(result, action)} />
                : action && <QualityAction key={action.title} action={action} onClose={() => setAction(null)} onDone={(result) => complete(result, action)} />}
        </div>
    );
}

function UnitRework({ detail, context, unavailable, start, transfers, activeHold }) {
    const work = detail.reworks?.findLast((row) => !row.closed_at && !['closed', 'cancelled'].includes(row.status));
    const failedReports = (detail.test_reports ?? []).flatMap((group) => (group.reports ?? [])
        .filter((report) => group.step && report.id && report.failure_hold_id && !report.reviewed_at)
        .map((report) => ({ id: report.id, step: group.step })));
    const progress = detail.steps?.find((step) => step.number === work?.target_step);
    const stations = (progress?.station_choices ?? []).map((choice) => typeof choice === 'object'
        ? choice : detail.workstations?.find((station) => station.id === choice)).filter(Boolean);
    const active = (detail.holds ?? []).filter((row) => !row.cleared_at);
    const hold = active.length === 1 && active[0].step_no != null ? active[0] : null;
    const target = {
        ...context, route_steps: travelerReworkSteps(detail), route_edges: detail.graph?.edges,
        ...(hold && { id: hold.id, step_no: hold.step_no, failure_routing: hold.failure_routing }),
        station_choices: stations, claimed_station_id: work?.claimed_station_id ?? progress?.station_id,
    };

    return <>
        <p className="my-2">
            {work ? `返工 #${work.id} · ${reworkStatuses[work.status] ?? '处理中'} · 工序 ${work.target_step} → ${work.test_step}` : '暂无活动返工'}
            {failedReports.length > 0 && ` · 待复核失败报告 ${failedReports.length} 份`}
        </p>
        {hold?.defect_code && <Badge tone="danger">{hold.defect_code.code} · {hold.defect_code.name}</Badge>}
        <ReworkHistory routeSteps={target.route_steps} work={work && activeHold?.rework?.id === work.id ? { ...activeHold.rework, ...work } : work} />
        {!unavailable && <div className="mes-button-row">
            {!work && <Button onClick={() => start(openRework(target))}>发起返工</Button>}
            {!work && failedReports.length > 0 &&
                <Button variant="secondary" onClick={() => start(authorizeRetest(target, failedReports))}>授权复测</Button>}
            {transfers.can('execution.operate') && work?.status === 'open' && <Button onClick={() => start(claimRework(target))}>认领返工</Button>}
            {transfers.can('execution.operate') && work?.status === 'claimed' && <Button onClick={() => start(repairRework(target))}>登记修复</Button>}
            <ReworkTransfers work={work} context={target} {...transfers} />
            {work?.status === 'awaiting_retest' &&
                <Link className="mes-button mes-button--secondary" to={travelerPath(context)}>去工位流转卡</Link>}
        </div>}
    </>;
}

function LotImpact({ onChange, canViewOrders }) {
    const [term, setTerm] = useState('');
    const [lookup, setLookup] = useState(null);
    const [revision, setRevision] = useState(0);
    const [action, setAction] = useState(null);
    const impact = useQualityQuery(lookup?.id ? `${QUALITY_API}/holds/impact?lot_id=${lookup.id}`
        : lookup?.term ? `${QUALITY_API}/holds/impact?lot_number=${encodeURIComponent(lookup.term)}` : null, revision);
    const search = lookup?.term && impact.error?.status === 404;
    const candidates = useQualityQuery(search ? `${QUALITY_API}/holds/impact?q=${encodeURIComponent(lookup.term)}` : null, revision);
    const error = search ? candidates.error : impact.error;
    const stop = impact.data?.active_stop;
    const lot = impact.data?.lot;
    const affected = impact.data?.affected_units ?? [];

    return (
        <div className="grid grid-cols-1 gap-4">
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                event.preventDefault();
                setLookup({ term: term.trim() });
                setRevision((value) => value + 1);
            }}>
                <Input label="物料批次号 / 物料关键词" scanner placeholder="扫描批次号 LOT-... 或输入物料编码搜索"
                    value={term} maxLength={128} onChange={(event) => {
                        setTerm(event.target.value);
                        setLookup(null);
                    }} required />
                <Button type="submit" disabled={!term.trim()}>查询影响范围</Button>
            </form>
            {(impact.loading || candidates.loading) && <p role="status">正在追查在制及已发运整机…</p>}
            {error && <InlineAlert tone="danger">{qualityError(error)}</InlineAlert>}
            {candidates.data && !candidates.loading && <div className="grid gap-2">
                <p className="text-sm mes-muted">{candidates.data.lots.length ? '请选择要追查的物料批次' : '未找到匹配的物料批次，请更换关键词。'}</p>
                {candidates.data.lots.map((item) => <Button key={item.id} variant="secondary" className="w-full justify-start text-left [overflow-wrap:anywhere]" onClick={() => {
                    setTerm(item.lot_number);
                    setLookup({ id: item.id });
                }}>{item.lot_number} · {materialLabel(item)} · {item.is_stopped ? '已停用' : '正常'}</Button>)}
            </div>}
            {lot && <>
                <div className="mes-button-row mes-numeric">
                    <strong>{lot.lot_number}</strong>
                    <Badge tone={stop ? 'danger' : 'neutral'}>{stop ? '已停用' : '未停用'}</Badge>
                    <span className="text-sm mes-muted">已发运 {affected.filter((unit) => unit.status === 'shipped').length} 台 · 共 {affected.length} 台</span>
                </div>
                {impact.data?.truncated && <InlineAlert tone="warning">影响范围超出查询上限，当前仅显示部分整机，请进一步核对后再处置。</InlineAlert>}
                <DataTable label="受影响整机" rows={affected} searchable={false} columns={[
                    { key: 'sn', label: 'SN / PSN', render: (row) => row.sn ?? row.psn },
                    { key: 'order_no', label: '工单', render: (row) => canViewOrders && row.order_id && row.order_no
                        ? <Link className="underline text-mes-teal-hover" to={`/orders/${row.order_id}?unit_id=${row.id}`}>{row.order_no}</Link>
                        : row.order_no ?? '—' },
                    { key: 'status', label: '状态', render: (row) => <Badge tone={row.status === 'shipped' ? 'warning' : 'neutral'}>{unitStatuses[row.status] ?? '状态未知'}</Badge> },
                ]} />
                <Button disabled={impact.loading} variant={stop ? 'secondary' : 'danger'} onClick={() => setAction(stop
                    ? { title: '解冻批次', path: `${QUALITY_API}/holds/clear`, signed: true, subject: lot.lot_number, fields: [reason], fixed: { stop_id: stop.id } }
                    : { title: '停用批次', path: `${QUALITY_API}/holds/lot-stop`, subject: lot.lot_number, fields: [reason], fixed: { lot_id: lot.id } })}>
                    {stop ? '解冻批次' : '停用批次'}
                </Button>
            </>}
            {action && <QualityAction action={action} onClose={() => setAction(null)} onDone={() => {
                setAction(null);
                setRevision((value) => value + 1);
                onChange();
            }} />}
        </div>
    );
}

function QualityAction({ action, onClose, onDone }) {
    const [signing, setSigning] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [values, setValues] = useState(() => Object.fromEntries(action.fields.map((field) => [
        field.name, field.defaultValue ?? '',
    ])));
    const visibleFields = action.fields.filter((field) => !field.showWhen || field.showWhen(values));

    function readBody(form) {
        const body = { ...action.fixed };
        for (const field of visibleFields) {
            const value = form.get(field.name)?.trim();
            if (!value) continue;
            const option = field.options?.find((item) => String(item.value) === value);
            body[field.name] = field.type === 'number' ? Number(value) : option?.value ?? value;
            if (option?.extra) Object.assign(body, option.extra);
        }
        return body;
    }

    const endpoint = action.path;
    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        const body = readBody(new FormData(event.currentTarget));
        if (action.signed) {
            setSigning({ path: endpoint, body });
            return;
        }
        setBusy(true);
        setError('');
        try {
            const { data } = await api(action.path, { method: 'POST', body });
            onDone(data);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    const fields = visibleFields.map(({ showWhen, defaultValue, ...field }) => field.type === 'select'
        ? <Select key={field.name} name={field.name} label={field.label} options={field.options}
            required={field.required !== false} value={values[field.name] ?? ''}
            onChange={(event) => setValues({ ...values, [field.name]: event.target.value })} />
        : <Input key={field.name} required min={field.type === 'number' ? 1 : undefined}
            defaultValue={defaultValue ?? ''} {...field} />);

    // 返工超限既可能在发起时触发，也可能在签署时触发。保留表单，补填原因后重新签署。
    if (endpoint === `${QUALITY_API}/rework` || endpoint === `${QUALITY_API}/rework/authorize-retest`) {
        const row = action.reworkRow;
        const report = action.reports?.find((item) => String(item.id) === String(values.report_id));
        const test = row.route_steps?.find((item) => Number(item.number) === Number(report?.step));
        const target = test?.quality_disposition?.target_step ?? row.quality_disposition?.target_step;
        return <ActionDialog onClose={onClose} onDone={(_, result) => onDone(result)} action={{
            title: action.title, context: action.subject, path: endpoint, reworkTarget: target,
            fields: <>
                {fields.slice(0, -1)}
                <ReworkFields row={row} mode={action.signed ? 'authorize_retest' : 'rework'} report={report} />
                {fields.at(-1)}
            </>,
            body: (_, form) => ({
                ...readBody(form),
                ...(!action.signed && { step: Number(form.get('step')), test_step: Number(form.get('test_step')) }),
            }),
            ...(action.signed && { prepare: `${endpoint}/signature`, prepareLabel: '进入签署', submitLabel: '确认签署' }),
        }} />;
    }

    return <>
        <AnimatedModal open title={action.title} onClose={() => { if (!busy) onClose(); }}>
            <form className="grid gap-3" onSubmit={submit}>
                {action.subject && <p className="rounded-lg border border-mes-border bg-mes-canvas p-3 mes-numeric">{action.subject}</p>}
                {fields}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <Button type="submit" disabled={busy}>{action.signed ? '进入签署' : action.title}</Button>
            </form>
        </AnimatedModal>
        <SecondaryAuthModal open={Boolean(signing)} title={action.title} endpoint={signing?.path} payload={signing?.body}
            summary={<div className="grid gap-1 text-sm">
                {action.subject && <strong className="mes-numeric">{action.subject}</strong>}
                {visibleFields.map((field) => signing?.body[field.name] != null && (
                    <p key={field.name}>{field.label} · {field.options?.find((option) => option.value === signing.body[field.name])?.label ?? signing.body[field.name]}</p>
                ))}
            </div>}
            onClose={() => setSigning(null)} onVerified={onDone} />
    </>;
}
