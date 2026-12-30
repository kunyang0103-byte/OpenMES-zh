import React, { useEffect, useId, useRef, useState } from 'react';
import {
    Download, Factory, ImageOff, PackageCheck, RefreshCw, ScanBarcode, Search, ShieldCheck, ZoomIn,
} from 'lucide-react';
import { Link, useSearchParams } from 'react-router-dom';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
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
import { api, MES_API } from '../../lib/api.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { useAuth } from '../../lib/auth.jsx';
import { formatDateTime } from '../../lib/format.js';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { tracePermissions } from '../../lib/navigation.js';
import { usePolledResource } from '../../lib/realtime.js';
import MaterialTreeView from './MaterialTreeView.jsx';
import { OrderConsumableBatches, signedAtColumn, TraceLink } from './TraceLinks.jsx';

const tabs = [
    { value: 'internal', label: '内部全链路追溯', icon: Factory },
    { value: 'after-sales', label: '售后出厂 SN 视图', icon: ShieldCheck },
];
const types = [
    { value: '', label: '自动识别' }, { value: 'serial', label: '序列号' },
    { value: 'component_sn', label: '关键件 SN' }, { value: 'lot', label: '物料批次' },
    { value: 'work_order', label: '生产工单' }, { value: 'pallet', label: '托盘' }, { value: 'preassembly', label: '预装件' },
];
const dateTime = formatDateTime;
const typeAliases = { wo: 'work_order', order: 'work_order', unit: 'serial', component: 'component_sn', part_sn: 'component_sn' };
const trackingTypes = { serial: '序列号 (SN)', batch: '批次', none: '无需追溯' };
const componentStatuses = { bound: '已绑定', unbound: '已拆下', received_unbound: '已来料未绑定' };
const transportModeLabels = { dedicated: '专车', ltl: '零担', express: '快递', self_pickup: '自提' };
const shipmentStatuses = { planned: '待装车', loading: '装车中', confirmed: '已发运', cancelled: '已取消' };
const fileUrl = (route, serial) => `${MES_API}/after-sales/${route}?${new URLSearchParams({ serial })}`;
const reworkStatuses = { open: '待认领', claimed: '返工中', awaiting_retest: '待复测', closed: '已关闭' };
const badPartStatuses = {
    registered: '已登记', quarantined: '已入待处理区', reissue_requested: '待紧急补发',
    reissued: '已补发待复装', reinstalled: '已复装待复检', closed: '已关闭', cancelled: '已取消',
};
const unitStatuses = {
    pending: '待投产', in_production: '在制中', completed: '已完工', shipped: '已发运',
    blocked: '质量冻结', scrapped: '已报废', rework: '返工中',
};
const orderStatuses = {
    ACCEPTED: '已接收', IN_PROGRESS: '生产中', PAUSED: '已暂停', DONE: '已完工', CANCELLED: '已取消',
    planned: '计划中', released: '已下达', in_progress: '生产中', completed: '已完工', closed: '已关闭', cancelled: '已取消',
};
const lotStatuses = {
    received: '已来料', quarantine: '待检/隔离', expired: '已过期', rejected: '已拒收',
    available: '可用', quarantined: '待检/隔离', consumed: '已消耗', stopped: '已停用',
    blocked: '已冻结', released: '已放行', pending: '待检',
};
const palletStatuses = {
    open: '组托中', closed: '已封托', shipped: '已发运', pending: '待检', released: '已放行', quarantined: '已隔离',
};
const historyEvents = {
    // 投产、发号与标签
    unit_launched: '单台投产',
    started: '单台投产',
    issued: '发号登记',
    unit_started: '工序开工',
    unit_label_prepared: '标签准备',
    unit_label_confirmed: '标签回扫确认',
    unit_label_reprint_authorized: '授权补打标签',
    label_confirmed: '标签确认',
    label_reprinted: '补打标签',
    label_applied: '实物贴标',
    process_serial_rebound: '重绑过程序列号',
    subassembly_registered: '部装件登记',
    final_sn_prepared: '预绑最终序列号',
    final_sn_bound: '绑定最终序列号',
    final_sn_cancelled: '取消预绑序列号',
    final_sn_preparation_cancelled: '取消预绑序列号',

    // 工位作业、终端与协作
    station_claimed: '认领工位',
    station_returned: '退回工位',
    step_finished: '工序完工',
    unit_step_completed: '工序完工',
    station_action_recorded: '工位动作登记',
    station_cosigned: '工位会签确认',
    terminal_label_reprint: '终端补打标签',
    terminal_ownership_transferred: '终端作业交接',
    terminal_secondary_signed: '终端次签确认',
    terminal_exception_opened: '终端异常上报',
    terminal_exception_resolved: '终端异常关闭',
    crew_checked_in: '协作签到',
    crew_checked_out: '协作签退',

    // 生产计时与工时补正
    production_time_start: '开始计时',
    production_time_resume: '恢复计时',
    production_time_join: '加入计时',
    production_time_takeover: '接班续计',
    production_time_finish: '完工停计',
    production_time_leave: '离岗停计',
    production_time_paused: '暂停计时',
    production_time_pause: '暂停计时',
    production_time_handoff: '交班停计',
    production_time_returned: '退回停计',
    production_time_interrupted: '异常中断计时',
    production_time_auto_paused_idle: '空闲自动暂停计时',
    production_time_correction_requested: '发起工时补正',
    production_time_correction_approved: '工时补正通过',
    production_time_correction_rejected: '工时补正驳回',

    // 物料、预装、缺料与坏件
    material_bound: '物料绑定',
    material_unbound: '物料解绑',
    component_bound: '绑定组件',
    component_unbound: '拆除组件',
    preassembly_completed: '预装工序完工',
    stock_preassembly_received: '预装件入库',
    stock_preassembly_bound: '绑定预装件',
    stock_preassembly_removed: '拆下预装件',
    unit_shortage_authorized: '授权缺料放行',
    unit_shortage_resolved: '缺料补齐关闭',
    unit_shortage_cancelled: '撤销缺料授权',
    unit_shortage_secondary_signed: '缺料授权次签',
    bad_part_registered: '坏件登记',
    bad_part_quarantined: '坏件扫码隔离',
    bad_part_disposed: '坏件处置完成',
    bad_part_reinstalled: '复装新件',
    bad_part_closed: '坏件闭环',
    bad_part_cancelled: '作废坏件单',

    // 过程检验、质量冻结、返工与终检
    process_inspection_recorded: '过程检验录入',
    inspection_items_recorded: '过程检验录入',
    process_inspection_signed: '过程检验签核',
    inspection_signed: '过程检验签核',
    inspection_self_reauthenticated: '自检身份复核',
    inspection_evidence_added: '上传检验照片',
    inspection_evidence_invalidated: '作废检验照片',
    process_inspection_hold: '过程检验 NG 冻结',
    process_inspection_hold_cleared: '解除过程检验冻结',
    ipqc: 'IPQC 巡检',
    ipqc_hold_cleared: '解除 IPQC 冻结',
    process_inspection_release_reopened: '重开检验放行',
    concession_released: '受控让步放行',
    blocked: '质量冻结',
    unblocked: '解除冻结',
    hold_cleared: '解除冻结',
    scrapped: '整机报废',
    serial_rework_open: '发起返工',
    rework_opened: '创建返工',
    rework_claim: '认领返工',
    rework_repair: '登记返工处理',
    rework_complete: '完成返工处理',
    rework_closed: '关闭返工',
    rework_reopened: '重开返工',
    rework_handover: '返工交接',
    rework_reassigned: '返工改派',
    rework_claim_released: '释放返工签收',
    fqc_signed: 'FQC 终检放行',
    fqc_rejected: '终检打回返工',

    // 台架与仪器测试
    test: '台架测试',
    test_task_opened: '创建测试任务',
    test_task_started_at_instrument: '仪器开始测试',
    test_task_interrupted: '测试任务中断',
    unused_test_task_voided: '作废未开测任务',
    test_report_attached: '关联测试报告',
    test_report_reviewed: '测试报告复核',
    test_retest_authorized: '授权复测',

    // 称重、包装、出入库与发运
    weight_check: '称重复核',
    packed: '装箱完成',
    palletised: '装托完成',
    unpacked: '移出容器',
    finished_stock_received: '成品入库',
    finished_receipt_reversed: '成品入库冲销',
    semi_finished_stock_received: '半成品入库',
    semi_finished_receipt_reversed: '半成品入库冲销',
    shipped: '发运出库',

    // 报废补投、异常处置、更正与工程变更
    enterprise_scrap_decision_recorded: '登记报废审批',
    replacement_authorized: '批准补投替代',
    replacement_launched: '补投单台上线',
    completed_record_corrected: '完工记录更正',
    issue_routed: '异常分派处理',
    issue_escalated: '异常升级处理',
    recovery_disposition: '拆件回收处置',
    engineering_disposition_confirmed: '工程变更处置确认',
    engineering_change_migrated: '工程变更迁移至新版本',
    engineering_change_held: '工程变更冻结待处置',
    engineering_change_retained: '工程变更保留原版本',
};
const translateStatus = (map, value) => (value ? (map[value] ?? map[String(value).toLowerCase()] ?? value) : '—');
function historyEventLabel(eventKey) {
    if (!eventKey) return '—';
    const key = String(eventKey).trim();
    const normalized = key.toLowerCase();
    if (Object.hasOwn(historyEvents, normalized)) return historyEvents[normalized];
    if (normalized.startsWith('production_time_correction_')) return '工时补正';
    if (normalized.startsWith('production_time_')) return '工时记录';
    if (normalized.startsWith('engineering_change_')) return '工程变更处置';
    return key;
}

function displayValue(value) {
    if (value == null || value === '') return '—';
    if (React.isValidElement(value)) return value;
    if (typeof value === 'boolean') return value ? '是' : '否';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

function Facts({ fields, compact = false }) {
    return <dl className={`grid grid-cols-[repeat(auto-fit,minmax(min(100%,11rem),1fr))] tabular-nums ${compact ? 'gap-2 text-sm' : 'gap-3'}`}>
        {fields.map(([label, value]) => <div key={label} className={`min-w-0 rounded-md bg-slate-50 ${compact ? 'px-3 py-2' : 'p-3'}`}>
            <dt className={`mes-muted ${compact ? 'text-xs' : 'text-sm'}`}>{label}</dt>
            <dd className="mt-1 break-words font-semibold">{displayValue(value)}</dd>
        </div>)}
    </dl>;
}

function Verdict({ value }) {
    const normalized = String(value ?? '').toLowerCase();
    if (value === true || ['ok', 'pass', 'passed', '1', 'true'].includes(normalized)) return <Badge tone="ok">OK</Badge>;
    if (value === false || ['ng', 'fail', 'failed', '0', 'false'].includes(normalized)) return <Badge tone="danger">NG</Badge>;
    return <Badge>{displayValue(value)}</Badge>;
}

function OrderLink({ id, children }) {
    return id ? <Link to={`/orders/${id}`} className="font-semibold text-teal-800 underline">{children ?? '查看工单'}</Link> : <>{children ?? '—'}</>;
}

function logisticsFacts(shipment) {
    return [
        ['ERP 出库单号', shipment.erp_outbound_no], ['运输方式', transportModeLabels[shipment.transport_mode] ?? shipment.transport_mode],
        ['承运商', shipment.carrier], ['车牌号', shipment.vehicle_no], ['司机姓名', shipment.driver_name],
        ['司机联系方式', shipment.driver_phone], ['发运备注', shipment.notes],
    ];
}

const serialNumber = (unit) => unit.sn ?? unit.serial_no ?? unit.psn;

function FactoryReportLink({ serial, afterSales = false }) {
    if (!serial) return null;
    const href = afterSales ? fileUrl('factory-test-report', serial)
        : `${MES_API}/trace/factory-test-report?${new URLSearchParams({ q: serial })}`;
    return <a className="mes-button mes-button--secondary" href={href} target="_blank" rel="noopener">
        <Download size={15} aria-hidden="true" />{afterSales ? '下载出厂测试报告 PDF' : '导出出厂测试报告 (PDF)'}
    </a>;
}
const bindingRow = (binding) => ({ ...binding.unit, order_no: binding.order_no ?? binding.unit.order_no, binding });
const unitColumns = (serialLabel = '序列号', statusLabel = '状态') => [
    { key: 'sn', label: serialLabel, value: serialNumber, render: (row) => <TraceLink type="serial" value={serialNumber(row)} /> },
    { key: 'status', label: statusLabel, value: (row) => translateStatus(unitStatuses, row.status) },
    { key: 'order_id', label: '生产工单', value: (row) => row.order_no, render: (row) => (
        <OrderLink id={row.order_id}>{row.order_no}</OrderLink>
    ) },
];
const bindingTimes = [
    { key: 'bound_at', label: '绑定时间', value: (row) => dateTime(row.binding.bound_at) },
    { key: 'unbound_at', label: '解绑时间', value: (row) => dateTime(row.binding.unbound_at) },
];
const issueModes = {
    factory_bind: { label: '核心件 · 需绑 SN', tone: 'teal' },
    factory_consumable: { label: '一般件 · 免绑码', tone: 'neutral' },
    supplier_provided: { label: '供应商随件 · 免发料', tone: 'info' },
};
const issueMode = (row) => issueModes[row.supply_mode] ?? issueModes.factory_bind;

function LotUsage({ result }) {
    const issues = result.order_issues ?? [];
    const bindings = (result.where_used ?? []).map(bindingRow);
    const issueColumns = [
        { key: 'order_no', label: '生产工单', render: (row) => <OrderLink id={row.work_order_id}>{row.order_no}</OrderLink> },
        { key: 'product', label: '产品', value: (row) => [row.product_code, row.product_name].filter(Boolean).join(' · ') || '—' },
        { key: 'voucher_no', label: '发料单号' },
        { key: 'step_no', label: '工序', numeric: true },
        { key: 'supply_mode', label: '供料方式', value: (row) => issueMode(row).label, render: (row) => {
            const { tone, label } = issueMode(row);
            return <Badge tone={tone}>{label}</Badge>;
        } },
        { key: 'qty_issued', label: '实发量', numeric: true },
        { key: 'qty_received', label: '实收量', numeric: true },
        { key: 'signed_by_name', label: '签收人' },
        signedAtColumn,
        { key: 'unit_count', label: '工单整机数', numeric: true },
    ];
    const exactColumns = [
        ...unitColumns(),
        { key: 'identifier', label: '绑定标识 / 零件 SN', value: (row) => row.binding.identifier },
        { key: 'quantity', label: '绑定数量', numeric: true, value: (row) => row.binding.quantity },
        ...bindingTimes,
    ];
    return <>
        <Card title="发料与产线签收流向（工单级）">
            <DataTable label="发料与产线签收流向（工单级）" columns={issueColumns} rows={issues} rowKey={(row) => row.transfer_id} />
        </Card>
        <Card title="单台绑定整机（精确绑码）">
            {!bindings.length && issues.some((row) => row.supply_mode === 'factory_consumable')
                ? <InlineAlert>一般件按工单发料，免逐台绑码。可根据产线签收记录追溯相关工单，无法据此确认单台整机的实际用料。</InlineAlert>
                : <DataTable label="单台绑定整机（精确绑码）" columns={exactColumns} rows={bindings} rowKey={(row) => row.binding.binding_id} />}
        </Card>
        {result.order_units?.length > 0 && <Card title="发料工单关联整机（批次级参考）">
            <DataTable label="发料工单关联整机（批次级参考）" columns={unitColumns()} rows={result.order_units} />
        </Card>}
    </>;
}

function ComponentResult({ component, bindings = [] }) {
    const columns = [
        ...unitColumns('整机 SN', '整机状态'),
        { key: 'step_no', label: '安装工序', numeric: true, value: (row) => row.binding.step_no },
        { key: 'workstation_name', label: '安装工位', value: (row) => row.binding.workstation_name },
        { key: 'quantity', label: '数量', numeric: true, value: (row) => row.binding.quantity },
        ...bindingTimes,
        { key: 'removed', label: '绑定状态', value: (row) => row.binding.removed ? '已拆下' : '已绑定', render: (row) => (
            row.binding.removed ? <Badge tone="neutral">已拆下</Badge> : <Badge tone="teal">已绑定</Badge>
        ) },
    ];
    return <div className="mes-stack">
        <Card title={component.identifier} actions={<Badge tone="teal">关键件 SN 反查</Badge>}>
            <Facts fields={[
                ['零件 SN', component.identifier], ['物料编码', component.material_code], ['物料名称', component.material_name],
                ['内部批次', <TraceLink type="lot" value={component.lot_number} />], ['供应商批次', component.supplier_lot],
                [component.status === 'received_unbound' ? '物料当前追溯方式' : '采集追溯方式',
                    trackingTypes[component.captured_tracking_type ?? component.tracking_type]],
                ['当前状态', componentStatuses[component.status]],
            ]} />
        </Card>
        <Card title="装配整机去向记录">
            {bindings.length
                ? <DataTable label="装配整机去向记录" columns={columns} rows={bindings.map(bindingRow)} rowKey={(row) => row.binding.binding_id} />
                : <EmptyState title="该关键件已完成来料登记，尚未绑定至任何整机。" />}
        </Card>
    </div>;
}

const milestoneEvents = new Set([
    'unit_launched', 'started', 'issued', 'unit_started', 'process_serial_rebound', 'subassembly_registered',
    'step_finished', 'unit_step_completed', 'preassembly_completed', 'stock_preassembly_received',
    'finished_stock_received', 'finished_receipt_reversed', 'semi_finished_stock_received', 'semi_finished_receipt_reversed',
    'packed', 'palletised', 'unpacked', 'shipped', 'terminal_label_reprint', 'replacement_launched',
    'blocked', 'unblocked', 'hold_cleared', 'scrapped', 'process_inspection_hold', 'process_inspection_hold_cleared',
    'process_inspection_release_reopened', 'ipqc_hold_cleared', 'concession_released', 'serial_rework_open',
]);
const bindingEvents = new Set([
    'material_bound', 'material_unbound', 'component_bound', 'component_unbound', 'stock_preassembly_bound', 'stock_preassembly_removed',
]);
const historyFilters = [
    { label: '关键节点', matches: (key) => milestoneEvents.has(key) || /^(unit_label|label|final_sn|fqc|bad_part|rework)_/.test(key) },
    { label: '绑料记录', matches: (key) => bindingEvents.has(key) },
    { label: '检验与工时', matches: (key) => /^(production_time|crew|inspection|process_inspection|ipqc|fqc|test|unused_test)(_|$)/.test(key) },
    { label: '全部事件' },
];
const historyColumns = [
    { key: 'processed_at', label: '作业时间', value: (row) => dateTime(row.processed_at) },
    { key: 'step', label: '工序 / 事件', value: (row) => {
        if (row.parameters?.event === 'component_unbound' && row.parameters.restore_quota) return '撤销误绑';
        return row.parameters?.event ? historyEventLabel(row.parameters.event) : row.batch_step?.name;
    } },
    { key: 'summary', label: '摘要', value: (row) => row.summary ?? (row.parameters?.event ? row.batch_step?.name : null) },
    { key: 'workstation', label: '工位', value: (row) => row.workstation?.name },
    { key: 'operator', label: '操作人', value: (row) => row.operator?.name },
    { key: 'result', label: '结果', render: (row) => <Verdict value={row.result} /> },
];

function ProductionHistory({ history }) {
    const [filter, setFilter] = useState(historyFilters[0]);
    const rows = filter.matches ? history.filter((row) => filter.matches(String(row.parameters?.event ?? '').trim().toLowerCase())) : history;
    return <Card title="生产履历" className="grid grid-cols-1 gap-3">
        <div className="flex flex-wrap gap-2" role="group" aria-label="履历事件类别">
            {historyFilters.map((option) => <button key={option.label} className="ws-chip" type="button" aria-pressed={option === filter}
                onClick={() => setFilter(option)}>{option.label}</button>)}
        </div>
        <DataTable label="生产过程" columns={historyColumns} rows={rows} emptyTitle="暂无此类事件"
            emptyDescription={filter.matches && history.length ? '切换到「全部事件」查看完整生产履历。' : undefined} />
    </Card>;
}

const unitStatusTones = { completed: 'ok', shipped: 'ok', blocked: 'danger', scrapped: 'danger', rework: 'warning', in_production: 'info' };
const populated = ([, value]) => value != null && value !== '';

function UnitHeader({ result }) {
    const { unit, packing, shipment, semi_finished_stock: stock, installed_in: parent } = result;
    const serial = serialNumber(unit);
    const aliases = [...new Set(result.aliases ?? [])].filter((value) => value && ![serial, unit.psn, unit.serial_no].includes(value));
    const product = [unit.product_code, unit.product_name, unit.revision_code].filter(Boolean).join(' · ');
    const pallet = packing?.pallet ?? shipment?.pallet_code;
    const shipped = packing?.shipped_at ?? shipment?.confirmed_at;
    const semiFinished = unit.product_kind === 'semi_finished';
    const shipmentFields = shipment ? [
        ['发运单号', shipment.shipment_no], ['发运状态', shipment.status && translateStatus(shipmentStatuses, shipment.status)],
        ['ERP 销售单号', shipment.sales_order_ref ?? shipment.erp_reference], ['销售行号', shipment.sales_order_line],
        ['客户', shipment.customer_name], ['目的地', shipment.destination], ...logisticsFacts(shipment),
        ['MES 出库单号', shipment.issue_document_no],
        ['发运确认时间', shipment.confirmed_at && shipment.confirmed_at !== shipped ? dateTime(shipment.confirmed_at) : null],
    ].filter(populated) : [];

    return <>
        <Card title={<span className="mes-mono text-base">{serial}</span>}
            actions={<div className="mes-button-row">
                <Badge tone={semiFinished ? 'indigo' : 'teal'}>{semiFinished ? '半成品总成' : '成品整机'}</Badge>
                {unit.order_id && <OrderLink id={unit.order_id}>打开生产工单</OrderLink>}
                {serial && <FactoryReportLink serial={serial} />}
            </div>}>
            <Facts compact fields={[
                ['序列号', serial], ['产品', product || '未登记'],
                ['状态', <Badge tone={unitStatusTones[unit.status]}>{translateStatus(unitStatuses, unit.status)}</Badge>],
                ['生产工单', <OrderLink id={unit.order_id}>{unit.order_no}</OrderLink>],
                ['过程序列号', unit.psn !== serial ? unit.psn : null], ['序列号别名', aliases.join(' · ')],
                ...(stock ? [
                    ['半成品仓', stock.warehouse_name ?? stock.warehouse_code], ['半成品库位', stock.bin_code],
                    ['入库批次', stock.lot_number && <TraceLink type="lot" value={stock.lot_number} />],
                    ['入库单号', stock.document_no], ['入库时间', stock.received_at && dateTime(stock.received_at)],
                ] : []),
                ['已装入整机', parent && <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <TraceLink type="serial" value={parent.serial_no} />
                    <OrderLink id={parent.work_order_id}>{parent.order_no}</OrderLink>
                    {parent.step_no != null && <span>工序 {parent.step_no}</span>}
                </span>],
                ['箱码', packing?.carton ?? shipment?.carton_code], ['托盘码', pallet && <TraceLink type="pallet" value={pallet} />],
                ['装箱时间', packing?.packed_at && dateTime(packing.packed_at)], ['成品库位', packing?.fg_bin_code ?? shipment?.fg_bin_code],
                ['MES 入库单号', packing?.receipt_document_no ?? shipment?.receipt_document_no],
                ['成品入库时间', packing?.posted_at && dateTime(packing.posted_at)], ['发运时间', shipped && dateTime(shipped)],
            ].filter(populated)} />
        </Card>
        {shipmentFields.length > 0 && <Card title="发运与物流追踪"><Facts compact fields={shipmentFields} /></Card>}
    </>;
}

function UnitResult({ result }) {
    const [section, setSection] = useState('materials');
    const id = useId();
    const serial = serialNumber(result.unit);
    const materials = result.materials ?? [];
    const tree = result.material_tree ?? [];
    const batches = result.order_consumable_batches ?? [];
    const process = result.process_inspections ?? {};
    const tests = result.tests ?? [];
    const reworks = result.reworks ?? [];
    const cases = result.bad_part_cases ?? [];
    const history = result.history ?? [];
    const groups = traceGroups(process);
    const inspections = groups.length + (process.concessions?.length ?? 0) + Number(Boolean(process.fqc_at));
    const caseCount = new Set([...cases, ...reworks.flatMap(reworkCases)].map(caseKey)).size;
    const sections = [
        { value: 'materials', label: '物料追溯', count: (materials.length || tree.length) + batches.length, title: '绑定明细与工单级一般料批次合计' },
        { value: 'inspections', label: '过程检验与原图', count: inspections, title: '工序循环、让步放行与终检记录合计' },
        { value: 'tests', label: '测试报告', count: tests.length },
        { value: 'reworks', label: '返工与坏件', count: reworks.length + caseCount },
        { value: 'history', label: '生产履历', count: history.length },
    ];

    return <div className="mes-stack">
        <UnitHeader result={result} />
        <AnimatedTabs id={id} label="单件追溯详情" tabs={sections} value={section} onChange={setSection} />
        <div role="tabpanel" id={`${id}-panel-${section}`} aria-labelledby={`${id}-tab-${section}`}>
            {section === 'materials' && <MaterialTreeView serial={serial} materials={materials} tree={tree} consumableBatches={batches} internal />}
            {section === 'inspections' && <ProcessInspections process={process} groups={groups} serial={serial} internal />}
            {section === 'tests' && <TestReports tests={tests} serial={serial} internal />}
            {section === 'reworks' && <ReworkHistory rows={reworks} badPartCases={cases} />}
            {section === 'history' && <ProductionHistory history={history} />}
        </div>
    </div>;
}

function InternalResult({ result }) {
    const { type, unit, order, lot, pallet, part } = result;
    if (type === 'component_sn') return <ComponentResult component={result.component} bindings={result.bindings} />;
    if (unit) return <UnitResult result={result} />;
    const bindingColumns = [
        { key: 'serial_no', label: '绑定整机', render: (row) => <TraceLink type="serial" value={serialNumber(row)} /> },
        { key: 'order_no', label: '生产工单', render: (row) => <OrderLink id={row.order_id}>{row.order_no}</OrderLink> },
        { key: 'step_no', label: '工序', numeric: true },
        { key: 'bound_at', label: '绑定时间', value: (row) => dateTime(row.bound_at) },
        { key: 'detached_at', label: '解绑时间', value: (row) => dateTime(row.detached_at) },
    ];

    return <div className="mes-stack">
        <Card title={order?.order_no ?? lot?.lot_number ?? pallet?.pallet_no ?? part?.code}
            actions={order?.id ? <OrderLink id={order.id}>打开生产工单</OrderLink> : null}>
            {order && <Facts fields={[['工单号', order.order_no], ['状态', translateStatus(orderStatuses, order.status)], ['产线', [order.line_code, order.line_name].filter(Boolean).join(' · ')]]} />}
            {lot && <Facts fields={[
                ['物料编码', lot.material_code], ['物料名称', lot.material_name], ['物料当前追溯方式', trackingTypes[lot.tracking_type]],
                ['供应商批次', lot.supplier_lot_no], ['批次状态', translateStatus(lotStatuses, lot.status)],
                ['停用状态', result.active_stop ? '当前停用' : '—'],
            ]} />}
            {pallet && <Facts fields={[['托盘号', pallet.pallet_no], ['状态', translateStatus(palletStatuses, pallet.status)]]} />}
            {part && <Facts fields={[
                ['预装批次', part.batch_code], ['来源整机', <TraceLink type="serial" value={serialNumber(part)} />],
                ['来源工单', <OrderLink id={part.order_id}>{part.order_no}</OrderLink>], ['记录时间', dateTime(part.recorded_at)],
            ]} />}
        </Card>
        {type === 'lot' && <LotUsage result={result} />}
        {['work_order', 'pallet'].includes(type) && <Card title="关联整机"><DataTable label="关联整机" columns={unitColumns()} rows={result.units ?? []} /></Card>}
        {type === 'preassembly' && <Card title="预装绑定记录"><DataTable label="预装绑定记录" columns={bindingColumns} rows={result.bindings ?? []} /></Card>}
    </div>;
}

const imageTypes = new Set(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/avif']);

function InspectionPhoto({ photo, serial, internal = false, onOpen }) {
    const [url, setUrl] = useState('');
    const [error, setError] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const name = photo.original_name || `检验原图 ${photo.id}`;

    useEffect(() => {
        const controller = new AbortController();
        let objectUrl;
        async function load() {
            try {
                const targetUrl = internal
                    ? `${MES_API}/trace/inspection-evidence/${photo.id}`
                    : fileUrl(`inspection-evidence/${photo.id}`, serial);
                const response = await fetch(targetUrl, {
                    credentials: 'same-origin', redirect: 'error', signal: controller.signal, cache: 'no-store',
                });
                if (!response.ok) throw new Error('无法读取原图');
                const bytes = await response.arrayBuffer();
                if (controller.signal.aborted) return;
                // The authorized endpoint returns attachment bytes with application/octet-stream.
                const type = imageTypes.has(photo.mime_type) ? photo.mime_type : 'image/jpeg';
                objectUrl = URL.createObjectURL(new Blob([bytes], { type }));
                setUrl(objectUrl);
            } catch {
                if (!controller.signal.aborted) setError(true);
            }
        }
        load();
        return () => {
            controller.abort();
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [photo.id, photo.mime_type, serial, internal, attempt]);

    if (error) return <div className="grid gap-1 rounded-md border border-slate-200 p-2 text-sm">
        <span><ImageOff size={16} className="inline" /> {name} · 原图暂不可用</span>
        <Button variant="secondary" onClick={() => { setError(false); setUrl(''); setAttempt(attempt + 1); }}>重试原图</Button>
    </div>;
    return <button type="button" className="group grid gap-1 overflow-hidden rounded-md border border-slate-200 bg-slate-50 p-2 text-left"
        aria-label={`查看原图 ${name}`} disabled={!url} onClick={() => onOpen({ url, name })}>
        {url ? <img src={url} alt={name} className="aspect-[4/3] w-full rounded object-cover" onError={() => setError(true)} /> : <span className="grid aspect-[4/3] place-items-center mes-muted">加载原图…</span>}
        <span className="flex items-center gap-1 break-all text-sm"><ZoomIn size={15} className="shrink-0" />{name}</span>
        {photo.invalidated_at && <Badge tone="warning">已失效</Badge>}
    </button>;
}

function formatTraceSpec(row) {
    const min = displayInspectionDecimal(row.spec_min, row.precision);
    const max = displayInspectionDecimal(row.spec_max, row.precision);
    const minPrefix = min != null && row.spec_min_inclusive === false ? '>' : '≥';
    const maxPrefix = max != null && row.spec_max_inclusive === false ? '<' : '≤';
    if (min == null && max == null) return '—';
    return `${min != null ? `${minPrefix}${min}` : '—'} / ${max != null ? `${maxPrefix}${max}` : '—'}`;
}

const inspectionColumns = [
    { key: 'item_label', label: '检验项', render: (row) => <>
        <span>{row.item_label ?? row.item_id}</span>
        {(row.category || row.standard_text || row.method_tool) && (
            <small className="block text-xs mes-muted">
                {[row.category, row.standard_text, row.method_tool].filter(Boolean).join(' · ')}
            </small>
        )}
    </> },
    { key: 'value', label: '记录值', numeric: true, render: (row) => {
        const value = displayInspectionDecimal(row.numeric_value, row.precision) ?? row.text_value;
        const answer = row.item_type === 'boolean' && ['false', 'true', '0', '1'].includes(String(value).toLowerCase())
            ? ['true', '1'].includes(String(value).toLowerCase()) : value;
        return `${displayValue(answer)}${row.unit ? ` ${row.unit}` : ''}`;
    } },
    { key: 'spec', label: '规格下限 / 上限', numeric: true, render: (row) => formatTraceSpec(row) },
    { key: 'verdict', label: '判定', render: (row) => <Verdict value={row.verdict} /> },
    { key: 'recorded_at', label: '记录时间', value: (row) => dateTime(row.recorded_at) },
    { key: 'note', label: '备注', render: (row) => <>{row.note ?? '—'} {row.invalidated_at && <Badge tone="warning">已失效</Badge>}</> },
];

function traceGroups(process) {
    const groups = new Map();
    for (const [key, rows] of Object.entries({ passes: process.passes, results: process.inspection_results,
        ipqcItems: process.ipqc_items, photos: process.inspection_evidences, signatures: process.inspection_signatures, ipqc: process.ipqc })) {
        for (const row of rows ?? []) {
            const id = `${row.step_no}:${row.cycle}`;
            if (!groups.has(id)) groups.set(id, { id, step: row.step_no, cycle: row.cycle, passes: [], results: [], ipqcItems: [], photos: [], signatures: [], ipqc: [] });
            groups.get(id)[key].push(row);
        }
    }
    return [...groups.values()].sort((a, b) => a.step - b.step || a.cycle - b.cycle);
}

function CheckAnswers({ checks }) {
    if (Array.isArray(checks)) {
        if (!checks.length) return null;
        return <ul className="flex flex-wrap gap-2 text-sm">
            {checks.map((item, idx) => <li key={idx} className="rounded bg-slate-100 px-2 py-1">
                ✓ {displayValue(item?.label ?? item?.name ?? item)}
            </li>)}
        </ul>;
    }
    const entries = Object.entries(checks ?? {});
    if (!entries.length) return null;
    return <dl className="flex flex-wrap gap-2 text-sm">
        {entries.map(([key, value]) => <div key={key} className="rounded bg-slate-100 px-2 py-1">
            <dt className="inline font-medium">{value?.label ?? value?.name ?? key} </dt><dd className="inline">{displayValue(value?.value ?? value?.answer ?? value)}</dd>
        </div>)}
    </dl>;
}

function ProcessInspections({ process, serial, internal = false, groups = traceGroups(process) }) {
    const concessions = process.concessions ?? [];
    const [expanded, setExpanded] = useState(() => groups.find((group) => group.photos.length)?.id ?? groups[0]?.id);
    const [photo, setPhoto] = useState(null);
    const [zoomed, setZoomed] = useState(false);
    const id = useId();

    return <Card title="过程检验与原图画廊" className="grid gap-3">
        {!groups.length && !concessions.length && !process.fqc_at && <EmptyState title="暂无过程检验记录" />}
        {groups.map((group) => {
            const open = expanded === group.id;
            const panel = `${id}-step-${group.id}`;
            return <section key={group.id} className="rounded-md border border-slate-200">
                <h3><button type="button" className="flex w-full min-h-11 min-w-0 flex-wrap items-center justify-between gap-2 px-3 py-2 text-left font-semibold tabular-nums [overflow-wrap:anywhere]"
                    aria-expanded={open} aria-controls={panel} onClick={() => setExpanded(open ? null : group.id)}>
                    <span>工序 {group.step ?? '—'} · 循环 {group.cycle ?? '—'}</span><span className="text-sm mes-muted">{group.results.length} 项检验 · IPQC {group.ipqcItems.length} 项 / {group.ipqc.length} 次 · {group.photos.length} 张原图 {open ? '▾' : '▸'}</span>
                </button></h3>
                <div id={panel} hidden={!open}>{open && <div className="grid gap-3 border-t border-slate-200 p-3">
                    {group.passes.map((pass, index) => <div key={pass.id ?? index} className="grid gap-1 text-sm">
                        <p>开工 {pass.started_by_name ?? '—'} · {dateTime(pass.started_at)}　完工 {pass.finished_by_name ?? '—'} · {dateTime(pass.finished_at)} {pass.invalidated_at && <Badge tone="warning">已失效</Badge>}</p>
                        <CheckAnswers checks={pass.checks} />
                    </div>)}
                    {group.results.length > 0 && <DataTable label="过程检验项" searchable={false} columns={inspectionColumns} rows={group.results} />}
                    {group.ipqcItems.length > 0 && <div className="grid gap-2">
                        <strong className="text-sm">IPQC 专检复核记录</strong>
                        <DataTable label="IPQC 专检复核" searchable={false} columns={inspectionColumns} rows={group.ipqcItems} />
                    </div>}
                    {group.signatures.map((sign) => <p key={sign.id} className="text-sm"><Badge tone="info">{{ self: '自检', mutual: '互检', supervisor: '主管' }[sign.role_type] ?? sign.role_label ?? sign.role_type}</Badge> {sign.signer_name ?? '—'} · {dateTime(sign.signed_at)} {sign.invalidated_at && <Badge tone="warning">已失效</Badge>}</p>)}
                    {group.ipqc.map((entry) => <p key={entry.id} className="text-sm">IPQC <Verdict value={entry.passed} /> {entry.inspector_name ?? '—'} · {dateTime(entry.created_at)} {entry.observations}</p>)}
                    {group.photos.length > 0 && <div className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,8rem),1fr))] gap-2">
                        {group.photos.map((item) => <InspectionPhoto key={item.id} photo={item} serial={serial} internal={internal} onOpen={(selection) => { setZoomed(false); setPhoto(selection); }} />)}
                    </div>}
                </div>}</div>
            </section>;
        })}
        {concessions.length > 0 && <div className="grid gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm">
            <strong>受控让步放行记录</strong>
            {concessions.map((item) => (
                <p key={item.id}>
                    <Badge tone="warning">让步 {item.concession_ref ?? '—'}</Badge> 工序 {item.step_no ?? '—'} · 批准人 {item.approver_name ?? '—'} · {dateTime(item.cleared_at)}{item.clear_reason ? ` · ${item.clear_reason}` : ''}
                </p>
            ))}
        </div>}
        {process.fqc_at && <div className="grid gap-2 rounded-md bg-slate-50 p-3"><p><strong>FQC 放行</strong> · {process.fqc_by_name ?? '—'} · {dateTime(process.fqc_at)}</p><CheckAnswers checks={process.fqc_results} /></div>}
        <AnimatedModal open={Boolean(photo)} title={photo?.name} onClose={() => setPhoto(null)}>
            {photo && <div className="mes-trace-photo grid gap-2">
                <style>{'.mes-overlay__panel:has(.mes-trace-photo){width:min(100%,72rem)}'}</style>
                <Button variant="secondary" aria-pressed={zoomed} onClick={() => setZoomed(!zoomed)}><ZoomIn size={16} />{zoomed ? '适合窗口' : '放大原图'}</Button>
                <div className="max-h-[70vh] overflow-auto rounded bg-slate-100"><img src={photo.url} alt={photo.name}
                    style={zoomed ? { width: '200%', maxWidth: 'none' } : { width: '100%', maxHeight: '65vh', objectFit: 'contain' }} /></div>
            </div>}
        </AnimatedModal>
    </Card>;
}

const measurementColumns = [
    { key: 'id', label: '测项', value: (row) => row.name ?? row.id },
    { key: 'value', label: '测量值', numeric: true, value: (row) => row.value }, { key: 'unit', label: '单位' },
    { key: 'min', label: '下限', numeric: true, value: (row) => row.min ?? row.spec_min },
    { key: 'max', label: '上限', numeric: true, value: (row) => row.max ?? row.spec_max },
    { key: 'verdict', label: '判定', render: (row) => <Verdict value={row.verdict ?? row.passed} /> },
];

const testSources = {
    device: '设备自动上报', device_report: '设备测试报告', manual: '人工录入', approved_manual_report: '人工报告已审核',
    simulation: '模拟测试', legacy: '历史记录',
};
const quarantineDispositions = { scrapped: '报废', returned_to_supplier: '退回供应商', reinspected_ok: '复检合格回库' };

function TestReports({ tests, serial, internal = false }) {
    return <Card title="测试报告与原件" className="grid gap-3">
        {!tests.length && <EmptyState title="暂无测试报告" />}
        {tests.map((test) => <section key={test.id} className="grid gap-2 rounded-md border border-slate-200 p-3">
            <header className="flex flex-wrap items-center justify-between gap-2 tabular-nums">
                <h3 className="font-semibold">{test.run_key ?? '测试报告'} · 循环 {test.cycle ?? '—'} <Verdict value={test.verdict} /></h3>
                {!internal && test.evidence && <a className="mes-button mes-button--secondary" href={fileUrl(`evidence/${test.id}`, serial)} target="_blank" rel="noopener"><Download size={16} />下载原件</a>}
            </header>
            <p className="text-sm mes-muted">工序 {test.step_no ?? '—'} · 来源 {testSources[test.source] ?? '—'} · {dateTime(test.tested_at)}{test.filename && ` · ${test.filename}`}</p>
            {(test.sha256 ?? test.evidence_sha256) && <code className="w-fit max-w-full break-all rounded bg-slate-100 px-2 py-1 text-xs">SHA-256 {test.sha256 ?? test.evidence_sha256}</code>}
            {test.measurements?.length > 0 && <DataTable label="测试测量值" columns={measurementColumns}
                rows={test.measurements.map((row, index) => ({ ...row, tableKey: index }))} searchable={false} rowKey={(row) => row.tableKey} />}
        </section>)}
    </Card>;
}

function defectReasons(value) {
    if (!value) return [];
    if (Array.isArray(value)) return value;
    if (typeof value === 'string') {
        try { const parsed = JSON.parse(value); if (Array.isArray(parsed)) return parsed; }
        catch { /* The legacy field may contain a plain-text reason. */ }
    }
    return [value];
}

function reworkCases(row) {
    return row.bad_part_cases?.length ? row.bad_part_cases : row.bad_part_case ? [row.bad_part_case] : [];
}

function BadPartCase({ item }) {
    return <div className="rounded border-l-4 border-amber-400 bg-amber-50 p-2">
        <strong>坏件 {item.case_no ?? '未编号'}</strong> <Badge tone="warning">{badPartStatuses[item.status] ?? '状态未知'}</Badge>
        <p className="text-sm">缺陷 {defectReasons(item.defect_reason ?? item.reason).map(displayValue).join('、') || '—'}　处置 {quarantineDispositions[item.quarantine_disposition] ?? item.disposition ?? '—'}　关闭 {dateTime(item.closed_at)}</p>
    </div>;
}

const caseKey = (item) => item.case_no ?? item.id;

function ReworkHistory({ rows, badPartCases }) {
    const linked = new Set(rows.flatMap(reworkCases).map(caseKey));
    const standalone = badPartCases.filter((item) => !linked.has(caseKey(item)));

    return <Card title="返工与坏件记录" className="grid gap-3">
        {!rows.length && !standalone.length && <EmptyState title="暂无返工或坏件记录" />}
        {rows.map((row) => <section key={row.id} className="grid gap-2 rounded-md border border-slate-200 p-3">
            <h3 className="font-semibold">返工工序 {row.target_step ?? '—'} · 复测工序 {row.test_step ?? '—'} <Badge>{reworkStatuses[row.status] ?? '状态未知'}</Badge></h3>
            <Facts fields={[
                ['开启时间', dateTime(row.created_at ?? row.opened_at)], ['修复时间', dateTime(row.repaired_at)], ['关闭时间', dateTime(row.closed_at)],
                ['处理人员', row.actor_name ?? row.claimed_by_name ?? row.opened_by_name], ['返工原因', row.reason], ['修复备注', row.repair_notes],
            ]} />
            {reworkCases(row).map((item, index) => <BadPartCase item={item} key={`${item.id}:${index}`} />)}
        </section>)}
        {standalone.map((item) => <BadPartCase item={item} key={caseKey(item)} />)}
    </Card>;
}

function ShippedDossier({ data }) {
    const process = data.process_inspections ?? {};
    const shipment = data.shipment ?? {};
    const serial = data.serial;
    return <div className="mes-stack">
        <Card className="border-t-4 border-t-teal-600" title={<span className="flex items-center gap-2"><PackageCheck size={21} />{serial}</span>} actions={<div className="mes-button-row">
            <Badge tone="ok">已发运</Badge>
            <FactoryReportLink serial={serial} afterSales />
        </div>}>
            <Facts fields={[
                ['产品', data.product], ['版本', data.product_revision ?? data.revision_code ?? data.revision], ['生产工单', data.order],
                ['发运时间', dateTime(data.shipped_at)],
                ...(process.fqc_at ? [['FQC 签署', process.fqc_by_name], ['FQC 签署时间', dateTime(process.fqc_at)]] : []),
            ]} />
        </Card>
        <MaterialTreeView serial={serial} tree={data.material_tree ?? []} materials={data.materials ?? []} />
        <OrderConsumableBatches batches={data.order_consumable_batches} />
        <ProcessInspections process={process} serial={serial} />
        <TestReports tests={data.tests ?? []} serial={serial} />
        <ReworkHistory rows={data.reworks ?? []} badPartCases={data.bad_part_cases ?? []} />
        <Card title="发运与随货单据" actions={<div className="mes-button-row">
            {(data.packing_list_available ?? shipment.packing_list_available) && (
                <a className="mes-button mes-button--secondary" href={fileUrl('packing-list', serial)} target="_blank" rel="noopener"><Download size={15} aria-hidden="true" />下载出厂装箱单 PDF</a>
            )}
            <FactoryReportLink serial={serial} afterSales />
        </div>}>
            <Facts fields={[
                ['发运单号', shipment.shipment_no], ['ERP 参考号', shipment.erp_reference], ['发运确认时间', dateTime(shipment.confirmed_at)],
                ['客户', shipment.customer_name], ['销售单号', shipment.sales_order_ref], ['销售行号', shipment.sales_order_line],
                ...logisticsFacts(shipment),
                ['MES 入库单号', shipment.receipt_document_no], ['MES 出库单号', shipment.issue_document_no], ['成品库位', shipment.fg_bin_code],
                ['箱码', shipment.carton_code ?? data.packing?.carton], ['托盘码', shipment.pallet_code ?? data.packing?.pallet],
            ]} />
        </Card>
    </div>;
}

function SearchForm({ internal, term, type, onSearch, busy }) {
    const [input, setInput] = useState(term);
    const [searchType, setSearchType] = useState(type);
    const field = useRef(null);
    useWorkbenchCommands([
        { id: 'trace:focus', group: '产品追溯', title: internal ? '聚焦追溯标识输入框' : '聚焦出厂 SN 输入框', icon: Search, shortcut: 's',
            run: () => { field.current?.focus(); field.current?.select?.(); } },
    ]);
    return <Card>
        <form className="flex flex-wrap items-end gap-3" onSubmit={(event) => { event.preventDefault(); if (input.trim()) onSearch(input.trim(), searchType); }}>
            {internal && <Select label="标识类型" options={types} value={searchType} onChange={(event) => setSearchType(event.target.value)} />}
            <div className="min-w-52 flex-1"><Input ref={field} scanner label={internal ? '追溯标识' : '出厂 SN'} maxLength={internal ? 255 : UNIT_IDENTIFIER_MAX_LENGTH} required autoComplete="off"
                value={input} onChange={(event) => setInput(event.target.value)} placeholder={internal ? '扫描或输入整机 SN / 关键件 SN / 批次号 / 工单号' : '扫描或输入整机出厂 SN'} /></div>
            <Button type="submit" disabled={busy} title="查询（按 S 聚焦输入框）"><Search size={15} aria-hidden="true" />{busy ? '查询中…' : '查询'}</Button>
        </form>
    </Card>;
}

export default function TracePage() {
    const { user, hasAny } = useAuth();
    const internalAllowed = hasAny(tracePermissions.internal);
    const showTabs = internalAllowed && hasAny(tracePermissions['after-sales']);
    const [params, setParams] = useSearchParams();
    const internal = internalAllowed && params.get('view') !== 'after-sales';
    const view = internal ? 'internal' : 'after-sales';
    const term = (params.get(internal ? 'q' : 'serial') ?? '').trim();
    const rawType = params.get('type') ?? '';
    const type = internal ? (typeAliases[rawType] ?? rawType) : '';
    const id = useId();
    const lookup = usePolledResource(async ({ signal }) => {
        const query = new URLSearchParams(internal ? { q: term } : { serial: term });
        if (internal && type) query.set('type', type);
        const endpoint = internal ? 'trace/search' : 'after-sales/unit';
        return (await api(`${MES_API}/${endpoint}?${query}`, { signal, cache: 'no-store' })).data;
    }, { enabled: Boolean(user?.id && term), deps: [user?.id, view, term, type], intervalMs: 0 });

    function search(nextTerm, nextType) {
        if (nextTerm === term && nextType === type) { lookup.refresh(); return; }
        const query = new URLSearchParams({ view, [internal ? 'q' : 'serial']: nextTerm });
        if (internal && nextType) query.set('type', nextType);
        setParams(query);
    }

    useWorkbenchCommands([
        term && { id: 'trace:refresh', group: '产品追溯', title: `重新查询 ${term}`, icon: RefreshCw, shortcut: 'r',
            disabled: lookup.loading, run: lookup.refresh },
    ]);

    const title = internalAllowed ? '产品追溯' : '售后整机出厂追溯（只读）';
    const subtitle = term
        ? `${internal ? '追溯标识' : '出厂 SN'} ${term}${internal && type ? ` · ${types.find((item) => item.value === type)?.label ?? type}` : ''}`
        : internal ? '整机 SN · 关键件 SN · 物料批次 · 生产工单 · 托盘 · 预装件' : '扫描整机出厂 SN 查看出厂档案';
    const live = !term || lookup.error?.status === 404 ? undefined
        : lookup.loading ? { state: 'busy', label: '查询中…' }
            : lookup.error ? { state: 'error', label: '查询失败' } : { state: 'ok', label: '已加载' };

    const result = lookup.data;
    const shown = result?.limit ?? result?.units?.length ?? result?.matches?.length
        ?? result?.bindings?.length ?? result?.where_used?.length;
    const body = <>
        <SearchForm key={`${view}:${term}:${type}`} internal={internal} term={term} type={type} onSearch={search} busy={lookup.loading} />
        {result?.truncated && !lookup.loading && !lookup.error && <InlineAlert tone="warning">
            {shown ? `仅展示前 ${shown} 条匹配记录，请缩小检索条件。` : '仅展示部分匹配记录，请缩小检索条件。'}
        </InlineAlert>}
        {lookup.error && <InlineAlert tone={lookup.error.status === 404 ? 'info' : 'danger'}>
            {lookup.error.status === 404 ? (internal ? '未找到匹配的追溯记录。' : '未找到可查询的已发运整机。') : lookup.error.message}
            {internal && type === 'serial' && lookup.error.status === 404 && (
                <Link className="underline" to={`/trace?type=component_sn&q=${encodeURIComponent(term)}`}>按关键件 SN 查询</Link>
            )}
        </InlineAlert>}
        {!term && <section className="mes-card"><EmptyState icon={ScanBarcode}
            title={internal ? '扫描或输入追溯标识开始查询' : '扫描或输入整机出厂 SN 开始查询'}
            description={internal ? '支持整机 SN / PSN、关键件 SN、物料批次、生产工单、托盘码与预装件，可在「标识类型」中指定。'
                : '仅可查询已发运整机的出厂档案：用料、检验、测试、返工与随货单据。'} /></section>}
        {lookup.data && !lookup.loading && !lookup.error && (internal
            ? <InternalResult key={`${term}:${type}`} result={lookup.data} />
            : <ShippedDossier key={term} data={lookup.data} />)}
    </>;

    return <Workbench
        icon={ScanBarcode}
        tone="indigo"
        title={title}
        subtitle={subtitle}
        live={live}
        actions={term ? <Button variant="secondary" disabled={lookup.loading} onClick={lookup.refresh} title="重新查询（R）">
            <RefreshCw size={14} aria-hidden="true" />重新查询
        </Button> : undefined}
        layout="default"
        {...(showTabs ? {
            views: tabs, view, viewsId: id, viewsLabel: '追溯门户',
            onViewChange: (next) => { if (next !== view) setParams({ view: next }); },
        } : {})}
    >
        {body}
    </Workbench>;
}
