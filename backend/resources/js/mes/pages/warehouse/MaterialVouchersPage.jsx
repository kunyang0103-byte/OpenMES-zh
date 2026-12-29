import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
    ArrowDown, ArrowUp, ChevronDown, ClipboardList, ExternalLink, FileText, PackageMinus, Plus, Printer, RefreshCw, ScanLine, Search, X,
} from 'lucide-react';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedDrawer, AnimatedModal, AnimatedProgressBar, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import ContextMenu, { useContextMenu } from '../../components/workbench/ContextMenu.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import ErpOrderBadges from '../../components/ErpOrderBadges.jsx';
import LotSerialSupplementModal from './LotSerialSupplementModal.jsx';
import OutboundPrintPromptModal from './OutboundPrintPromptModal.jsx';
import VoucherErpSyncModal, { VoucherErpHistoryModal, VoucherMissingSerialModal } from './VoucherErpSyncModal.jsx';

const warehouse = `${MES_API}/warehouse`;
const vouchers = `${warehouse}/vouchers`;
const statuses = [
    ['all', '全部'], ['urgent', '紧急补发'], ['requested', '待备料'], ['picking', '拣料中'],
    ['issued', '待产线签收'], ['partial_received', '部分签收'], ['discrepancy', '差异待核'], ['received', '已签收'], ['closed', '已关闭'], ['cancelled', '已取消'],
];
const statusLabels = Object.fromEntries(statuses);
const types = { auto_on_release: '下达自动', production_request: '生产领料', emergency_reissue: '紧急补发' };
const detailTabs = [
    { value: 'differences', label: '差异补签/核销' }, { value: 'returns', label: '产线退料' },
    { value: 'extra', label: '超领申请与审批' }, { value: 'substitutes', label: '替代料登记与质量确认' },
];
const substituteStatuses = { active: '生效', pending_quality: '待质量确认', inactive: '待生效', expired: '过期', revoked: '已撤销' };
const stepStages = { offline: '离线预装', online: '在线' };
const syncLabels = {
    pending: ['warning', '待 ERP 同步'], posted: ['ok', 'ERP 已入账'],
    discrepancy: ['danger', 'ERP 有差异'], not_required: ['neutral', '无需同步'],
};
const commands = {
    erp: '登记 ERP 凭证号', close: '关闭发料单', cancel: '取消发料单', supplement: '差异补签', 'write-off': '差异核销',
    return: '产线退料', extra: '发起超领申请', approve: '审批超领申请', substitute: '登记替代料',
    quality: '质量确认替代料', revoke: '撤销替代料批准',
};
const scannerQty = (value) => Number(value ?? 0).toFixed(4).replace(/0$/, '');
const formatQty = (value) => value == null || value === '' ? '—' : String(value).replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1');
const round = (value) => Math.round(value * 10000) / 10000;
const netIssued = (line) => round(Number(line.qty_issued ?? 0) - Number(line.qty_written_off ?? 0) - Number(line.qty_returned ?? 0));
const pendingIssue = (line) => round(Number(line.qty_requested) - netIssued(line));
const overIssued = (line) => line.over_issued_qty !== undefined
    ? Number(line.over_issued_qty)
    : Math.max(0, round(netIssued(line) - Number(line.qty_requested)));
const returnBlocked = (row) => row.returnable_qty !== undefined && Number(row.returnable_qty) <= 0;
const normalizeLot = (value) => String(value ?? '').replace(/\s+/g, '').toUpperCase();
const dateTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const errorText = (error) => {
    const message = Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;
    return /\p{Script=Han}/u.test(message) ? message : '操作未完成，请核对发料单状态和物料数量后重试。';
};
const orderLink = (id) => `/orders/${id}`;
const isOtherIssuer = (row, user) => row.issued_by == null || String(row.issued_by) !== String(user?.id);
const canSign = (row, user) => row.can_sign !== false && !row.auto_signed && !row.signed_at && isOtherIssuer(row, user);
const primaryLot = (line, lot) => lot.material_id === line.material_id && (lot.revision ?? null) === (line.material_revision ?? null);
const splitSerials = (text) => text.split(/\r?\n/).map((sn) => sn.trim()).filter(Boolean);
const needsSerialCheck = (line, lot) => {
    if (line.is_consumable || (line.supply_mode ?? 'factory_bind') !== 'factory_bind') return false;
    const effectiveLineMode = line.capture_mode ?? line.tracking_type;
    if (!lot || lot.material_id == null || Number(lot.material_id) === Number(line.material_id)) {
        return (effectiveLineMode ?? lot?.tracking_type) === 'serial';
    }
    return lot.tracking_type === 'serial';
};
const unitCount = (value) => Math.max(1, Math.floor(Number(value) || 1));
const batchEligible = (line) => pendingIssue(line) > 0 && Number(line.per_unit_qty) > 0;
const batchQuantity = (line, sets) => String(Math.min(pendingIssue(line), round(sets * Number(line.per_unit_qty))));
const transferShortage = (row) => row.signed_at ? round(Number(row.quantity) - Number(row.received_qty ?? row.quantity)
    - Number(row.supplemented_qty ?? 0) - Number(row.written_off_qty ?? 0)) : 0;
const transferRemaining = (row) => row.signed_at ? round(Number(row.received_qty ?? row.quantity) + Number(row.supplemented_qty ?? 0)
    - Number(row.returned_qty ?? 0)) : 0;

function Status({ value }) {
    const tone = ['discrepancy', 'cancelled'].includes(value) ? 'danger' : ['closed', 'received'].includes(value) ? 'ok' : 'info';
    return <Badge tone={tone}>{statusLabels[value] ?? '状态未知'}</Badge>;
}

function crossLine(station, voucherLineId) {
    return voucherLineId != null && station.line?.id != null && String(station.line.id) !== String(voucherLineId) && station.line.name;
}

function stationText(workstations = [], voucherLineId = null) {
    const labels = workstations.map((station) => {
        const name = station.name || station.code;
        return name && (crossLine(station, voucherLineId) ? `${station.line.name} / ${name}` : name);
    });
    return [...new Set(labels.filter(Boolean))].join('、');
}

function StepDestination({ line, voucherLine }) {
    const stations = stationText(line.workstations, voucherLine?.id);
    const location = stations || line.step_location;
    const stage = stepStages[line.step_stage];
    const deliveryStepNo = line.delivery_step_no ?? line.issue_step_no ?? line.step_no;
    const splitBind = line.issue_step_no != null && line.step_no != null && Number(line.issue_step_no) !== Number(line.step_no);
    return <div title={deliveryStepNo != null ? `工序编号 ${deliveryStepNo}` : undefined}>
        {line.step_name || location ? <>
            <strong>{line.step_name || location}</strong>{stage && <> <Badge tone={line.step_stage === 'offline' ? 'teal' : 'neutral'}>{stage}</Badge></>}
        </> : <span>工序 {deliveryStepNo ?? '—'}</span>}
        {line.step_name && location ? <div className="mes-muted">{stations ? `工位：${stations}` : location}</div>
            : !location && line.step_responsible && <div className="mes-muted">岗位：{line.step_responsible}</div>}
        {splitBind && <div className="mes-muted">供工序 {line.step_no}{line.install_step_name ? ` ${line.install_step_name}` : ''} 安装/绑码</div>}
    </div>;
}

function destinationShort(line, voucherLine) {
    const location = stationText(line.workstations, voucherLine?.id) || line.step_location;
    if (line.step_name && location && line.step_name !== location) return `${line.step_name}（${location}）`;
    return line.step_name || location || `工序 ${line.step_no ?? '—'}`;
}

function destinationSummary(line, voucherLine) {
    const stations = stationText(line.workstations, voucherLine?.id);
    const stage = stepStages[line.step_stage];
    const step = line.step_name && (stage ? `${line.step_name}（${stage}）` : line.step_name);
    const lineName = voucherLine?.name;
    const prefix = `${lineName} · `;
    const location = stations || (lineName && line.step_location?.startsWith(prefix)
        ? line.step_location.slice(prefix.length) : line.step_location);
    const otherLine = line.workstations?.some((station) => crossLine(station, voucherLine?.id));
    const summary = [otherLine ? null : lineName, step, location !== line.step_name ? location : null];
    return [...new Set(summary.filter(Boolean))].join(' · ') || `工序 ${line.step_no ?? '—'}`;
}

function destinationSortValue(line, voucherLine) {
    return [line.step_name, stationText(line.workstations, voucherLine?.id) || line.step_location, line.step_no].join(' ');
}

function ProductionRequest({ onCreated }) {
    const [input, setInput] = useState('');
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState(null);
    const [amounts, setAmounts] = useState({});
    const [priority, setPriority] = useState('normal');
    const [notes, setNotes] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const orders = usePolledResource(({ signal }) => api(`${MES_API}/planning/orders?${new URLSearchParams({
        page, active_only: 'true', ...(query && { q: query }),
    })}`, { signal }), { deps: [query, page], intervalMs: 0 });
    const orderChoices = (orders.data?.data ?? []).filter((order) => order.release_id && ['ACCEPTED', 'IN_PROGRESS'].includes(order.status));
    const route = usePolledResource(({ signal }) => api(`${MES_API}/orders/${selected.id}/traveler`, { signal }), {
        intervalMs: 0, enabled: Boolean(selected), deps: [selected?.id],
    });
    const traveler = route.data?.data;
    const stale = traveler?.order && ((traveler.order.execution_release_id != null && traveler.order.execution_release_id !== selected?.release_id)
        || (traveler.order.status && !['ACCEPTED', 'IN_PROGRESS'].includes(traveler.order.status)));
    const plan = !stale && traveler?.route;
    const bom = (plan?.direct_bom ?? plan?.bom ?? []).filter((row) => row.supply_mode !== 'supplier_provided');
    const voucherLine = traveler?.order?.line;
    function quantities(item) {
        const perUnit = item.per_unit_qty ?? item.qty;
        const units = traveler?.order?.planned_qty ?? selected.planned_qty;
        const planned = item.planned_qty ?? (perUnit != null && units != null ? round(Number(units) * Number(perUnit)) : null);
        const issued = item.issued_qty ?? selected.issued_materials?.find((entry) =>
            entry.material_id === item.id && (entry.material_revision ?? null) === (item.revision ?? null)
            && (entry.step_no ?? null) === (item.step ?? null))?.issued_qty ?? 0;
        return [perUnit, planned, issued].map(formatQty).join(' / ');
    }
    const stationsById = new Map((route.data?.data?.workstations ?? []).map((station) => [String(station.id), station]));
    const destinations = new Map((plan?.steps ?? []).map((step) => [String(step.number), {
        step_no: step.number,
        step_name: step.name?.trim(),
        step_stage: step.stage,
        step_responsible: step.traveler?.responsible?.trim(),
        workstations: (step.stations ?? [step.station]).map((id) => stationsById.get(String(id))).filter(Boolean),
    }]));
    const lines = bom.flatMap((item, index) => Number(amounts[index]) > 0 ? [{
        material_id: item.id, material_revision: item.revision ?? null, step_no: item.step, quantity: amounts[index],
    }] : []);

    async function submit(event) {
        event.preventDefault();
        if (busy || !selected || !lines.length || lines.length > 100 || stale) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(vouchers, { method: 'POST', body: {
                source: 'production_request', work_order_id: selected.id, release_id: selected.release_id,
                priority, notes: notes.trim() || null, lines,
            } });
            onCreated(data);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <div className="mes-form">
        <form className="mes-button-row" style={{ alignItems: 'end' }} onSubmit={(event) => {
            event.preventDefault(); setQuery(input.trim()); setPage(1);
        }}>
            <Input label="查找已下达工单" placeholder="工单号或产品" maxLength={120} value={input} onChange={(event) => setInput(event.target.value)} />
            <Button type="submit" variant="secondary">查询</Button>
        </form>
        {orders.error && <InlineAlert tone="danger" title="无法读取工单">{errorText(orders.error)}</InlineAlert>}
        {!orders.loading && !orders.error && !orderChoices.length && <p className="mes-muted">本页没有可领料工单。</p>}
        <Select label="领料工单" value={selected?.id ?? ''} disabled={busy} onChange={(event) => {
            setSelected(orderChoices.find((order) => String(order.id) === event.target.value) ?? null);
            setAmounts({});
        }}>
            <option value="">选择工单</option>
            {selected && !orderChoices.some((order) => order.id === selected.id) && <option value={selected.id}>{selected.order_no}</option>}
            {orderChoices.map((order) => <option key={order.id} value={order.id}>{order.order_no} · {order.product?.code}</option>)}
        </Select>
        {(orders.data?.meta?.last_page > 1 || page > 1) && <div className="mes-button-row mes-numeric">
            <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
            <span>第 {page} 页</span><Button variant="secondary" disabled={page >= (orders.data?.meta?.last_page ?? page)} onClick={() => setPage(page + 1)}>下一页</Button>
        </div>}
        {stale && <InlineAlert tone="warning">工单状态或锁版已变更，请重新查询并选择工单。</InlineAlert>}
        {route.error && <InlineAlert tone="danger" title="无法读取工单锁定 BOM">{errorText(route.error)}</InlineAlert>}
        {selected && route.loading && <p role="status">正在读取锁定 BOM…</p>}
        {selected && plan && !bom.length && <p className="mes-muted">这张工单没有需要领料的锁定 BOM 行。</p>}
        {selected && bom.length > 0 && <form className="mes-form" onSubmit={submit}>
            <fieldset className="mes-form" disabled={busy}>
                <div className="mes-table"><div className="mes-table__scroll" style={{ maxHeight: '36vh' }}>
                    <table aria-label="锁定 BOM">
                        <thead><tr><th scope="col">发料工序 / 工位</th><th scope="col">物料 / 版本</th><th scope="col">单台用量 / 计划用量 / 已发数量</th><th scope="col">请领数量</th></tr></thead>
                        <tbody>{bom.map((item, index) => {
                            const deliveryStepNo = item.issue_step ?? item.step;
                            const dest = destinations.get(String(deliveryStepNo)) ?? { step_no: deliveryStepNo };
                            const installStep = destinations.get(String(item.step));
                            return <tr key={`${item.id}-${item.step}-${item.revision ?? ''}`}>
                            <td><StepDestination line={{
                                ...dest,
                                step_no: item.step,
                                issue_step_no: item.issue_step ?? null,
                                delivery_step_no: deliveryStepNo,
                                install_step_name: installStep?.step_name ?? null,
                            }} voucherLine={voucherLine} /></td>
                            <td>{item.code} {item.name}<br />{item.revision ?? '无版本'}{' '}
                                {item.supply_mode === 'factory_consumable'
                                    ? <Badge tone="neutral">一般件 · 免绑码</Badge>
                                    : <Badge tone="teal">核心件 · 需绑码</Badge>}
                            </td>
                            <td className="mes-table__number">{quantities(item)}</td>
                            <td><Input aria-label={`${item.code} 工序 ${item.step} 请领数量`} type="number" min="0.0001" max="999999999999.9999"
                                step="0.0001" value={amounts[index] ?? ''} onChange={(event) => setAmounts({ ...amounts, [index]: event.target.value })} /></td>
                        </tr>;
                        })}</tbody>
                    </table>
                </div></div>
                <Select label="领料优先级" value={priority} onChange={(event) => setPriority(event.target.value)}>
                    <option value="normal">普通</option><option value="urgent">紧急</option>
                </Select>
                <Input label="领料备注（选填）" maxLength={1500} value={notes} onChange={(event) => setNotes(event.target.value)} />
            </fieldset>
            {error && <InlineAlert tone="danger" title="领料单创建失败">{error}</InlineAlert>}
            <Button type="submit" disabled={busy || !lines.length || lines.length > 100}
                title={!lines.length ? '请先填写请领数量' : lines.length > 100 ? '每次最多请领 100 行' : undefined}>确认发起领料</Button>
        </form>}
    </div>;
}

function serialRequirement(amount, freeCount, text = '', deficitCount = 0) {
    const quantity = Number(amount);
    const free = Number(freeCount ?? 0);
    const deficit = Number(deficitCount ?? 0);
    const signedBalance = free - deficit;
    const missingSerials = Number.isInteger(quantity) && quantity >= 1 ? Math.max(0, quantity - signedBalance) : null;
    return { quantity, free, deficit, missingSerials, entered: missingSerials > 0 ? splitSerials(text) : [] };
}

function serialError({ missingSerials, entered }) {
    if (missingSerials === null) return '序列号物料发料数量须为正整数。';
    if (missingSerials > 500) return '每行最多补录 500 个零件 SN，请分次发料。';
    if (entered.length !== missingSerials) return `请补录 ${missingSerials} 个零件 SN，当前已录 ${entered.length} 个。`;
    if (new Set(entered).size !== entered.length) return '零件序列号不能重复。';
    if (entered.some((sn) => [...sn].length > 100)) return '每个零件序列号不能超过 100 个字符。';
    return '';
}

function IssueSerials({ requirement, value, onChange, compact = false }) {
    const { quantity, free, deficit, missingSerials, entered } = requirement;
    if (missingSerials === null) {
        return quantity > 0 && <InlineAlert tone="warning">序列号物料发料数量须为正整数。</InlineAlert>;
    }
    if (missingSerials === 0) {
        return compact ? <Badge tone="ok">已录 SN</Badge>
            : <small className="mes-muted">该批次已登记可用零件 SN（可用 {free} 个），本次发料无需补录。</small>;
    }
    return <>
        {!compact && <InlineAlert tone="warning">该核心件批次缺少零件序列号，发料须补录 {missingSerials} 个 SN</InlineAlert>}
        {deficit > 0 && <small className="mes-muted">其中 {deficit} 个 SN 用于补齐此前发料的缺口。</small>}
        <label className="mes-field">
            <span>{compact ? `需补录 ${missingSerials} 个零件 SN（每行一个，已录 ${entered.length} / ${missingSerials}）`
                : `补录零件序列号（需 ${missingSerials} 个，每行一个，已录 ${entered.length} / ${missingSerials}）`}</span>
            <textarea className="mes-input" rows={compact ? 2 : 4} required value={value} onChange={(event) => onChange(event.target.value)} />
        </label>
    </>;
}

function SupplementButton({ line, lot, quantity, onSupplement }) {
    if (!lot || !needsSerialCheck(line, lot)) return null;
    // A downgraded lot only accepts SN entry as part of the frozen voucher issue.
    if (lot.tracking_type != null && lot.tracking_type !== 'serial') return null;
    if (!(Number(lot.serial_deficit) > 0 || Number(lot.free_serial_count) < Math.max(1, Number(quantity || 1)))) return null;
    return <Button variant="secondary" onClick={() => onSupplement(lot.id)}>去补录本批零件 SN</Button>;
}

function ScanForm({ entry, voucher, onSaved, approvalNames, onSupplement }) {
    const { user } = useAuth();
    const [reference] = useState(newOperationId);
    const [lot, setLot] = useState('');
    const [amount, setAmount] = useState('');
    const [serialText, setSerialText] = useState('');
    const [unitSets, setUnitSets] = useState('1');
    const [clamped, setClamped] = useState(false);
    const [approval, setApproval] = useState('');
    const [reason, setReason] = useState('');
    const [transferId, setTransferId] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const { action } = entry;
    const line = voucher.lines.find((row) => row.id === entry.line.id) ?? entry.line;
    const issuing = action === 'issue';
    const available = line.available_lots ?? [];
    const normalizedInput = normalizeLot(lot);
    const candidates = normalizedInput ? available.filter((row) => normalizeLot(row.lot_number) === normalizedInput) : [];
    const selectedLot = candidates.length === 1 ? candidates[0] : candidates.find((row) => row.lot_number === lot.trim());
    const requirement = issuing && selectedLot && needsSerialCheck(line, selectedLot)
        ? serialRequirement(amount, selectedLot.free_serial_count, serialText, selectedLot.serial_deficit) : null;
    const approvals = selectedLot?.substitute_approval_ids ?? [];
    const primary = selectedLot && primaryLot(line, selectedLot);
    const allLineTransfers = line.execution_transfers ?? [];
    const transfers = allLineTransfers.filter((row) => canSign(row, user));
    const matching = normalizedInput ? transfers.filter((row) => normalizeLot(row.lot) === normalizedInput) : [];
    const transfer = matching.length === 1 ? matching[0] : matching.find((row) => String(row.id) === transferId);
    const mismatchHint = lot.trim() && (issuing ? !selectedLot : !matching.length) ? (
        lot.includes('·') || /\s/.test(lot.trim())
            ? '请只保留批次号本体（· 符号前面的部分），不要把后面的数量一起复制或带入空格。'
            : issuing ? '请核对物料、版本及批次放行状态，或直接选择上方可发料批次。'
                : allLineTransfers.some((row) => normalizeLot(row.lot) === normalizedInput && row.signed_at)
                ? '该批次在本行已完成签收，如需补签差异请到下方「差异补签/核销」页签操作。'
                : allLineTransfers.some((row) => normalizeLot(row.lot) === normalizedInput && !row.signed_at && !isOtherIssuer(row, user))
                    ? '该批次由当前登录账号发料，系统要求由另一位产线签收人员扫码签收。'
                    : '未在本行待签收发料记录中匹配到此批次号，请核对是否属于其他物料行或发料单。'
    ) : '';
    const short = transfer && amount !== '' && Number(amount) < Number(transfer.quantity);
    const remaining = Math.max(0, pendingIssue(line));
    const perUnit = Number(line.per_unit_qty ?? 0);
    const maximumIssue = selectedLot ? primary && !approval
        ? Math.min(Number(selectedLot.quantity_available), remaining) : selectedLot.quantity_available : undefined;
    const showQuickFill = issuing && perUnit > 0 && remaining > perUnit && voucher.voucher_type !== 'emergency_reissue' && (!selectedLot || (primary && !approval));
    const singleUnitFill = selectedLot && maximumIssue !== undefined ? Math.min(perUnit, maximumIssue) : perUnit;
    const fullFill = maximumIssue ?? remaining;

    function fill(value) {
        setAmount(String(Math.min(value, fullFill)));
        setClamped(value > fullFill);
        setError('');
    }

    function applyUnitSets() {
        const sets = unitCount(unitSets);
        setUnitSets(String(sets));
        fill(round(sets * perUnit));
    }

    function changeLot(value, pickedTransfer = null) {
        if (value.trim() !== lot.trim()) setSerialText('');
        setLot(value);
        setClamped(false);
        setApproval('');
        setError('');
        if (pickedTransfer) {
            setTransferId(String(pickedTransfer.id));
            setAmount(String(Number(pickedTransfer.quantity)));
            return;
        }
        setTransferId('');
        if (!issuing) {
            const nextNorm = normalizeLot(value);
            const nextMatches = nextNorm ? transfers.filter((row) => normalizeLot(row.lot) === nextNorm) : [];
            if (nextMatches.length === 1) {
                setAmount(String(Number(nextMatches[0].quantity)));
            }
        }
    }

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        if ((issuing && (!selectedLot || (!primary && !approval))) || (!issuing && !transfer)) {
            setError(issuing ? '请扫描可用批次，并在使用替代料时选择批准记录。' : '请扫描本行待签收批次，并确认发料记录。');
            return;
        }
        const problem = requirement && serialError(requirement);
        if (problem) {
            setError(problem);
            return;
        }
        const entered = requirement?.entered ?? [];
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${vouchers}/${voucher.id}/lines/${line.id}/${action}`, {
                method: 'POST',
                body: issuing ? {
                    lot: selectedLot.lot_number, quantity: amount, reference, ...(approval && { substitute_approval_id: Number(approval) }),
                    ...(entered.length > 0 && { serials: entered }),
                } : { lot: transfer.lot, quantity: amount, transfer_id: transfer.id, ...(short && { discrepancy_reason: reason.trim() }) },
            });
            onSaved(issuing ? '仓库发料已登记' : '产线签收已登记', data);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={submit}>
        <div className="mes-button-row"><strong>{line.material_code} · {line.material_revision ?? '无版本'}</strong>
            <Badge tone={issuing ? 'teal' : 'info'}>{issuing ? '仓库发料员' : '产线签收员'}</Badge>
        </div>
        <p className="mes-muted">发料去向：{destinationSummary(line, voucher.line)}</p>
        {issuing && line.requires_line_sign === false && <InlineAlert tone="info">该物料已设为免产线签收，仓库确认发料后将自动签收并可供产线直接投用。</InlineAlert>}
        {!issuing && <p className="mes-muted">请由与发料人不同的产线人员扫码并核对实收数量。</p>}
        <fieldset className="mes-form" disabled={busy}>
            {issuing && <div className={available.length ? 'mes-button-row' : 'mes-form'} aria-label="可发料批次">
                {available.map((row) => <Button key={row.id} variant={selectedLot === row ? 'primary' : 'secondary'} onClick={() => changeLot(row.lot_number)}>
                    <span className="mes-numeric">{row.lot_number}{row.warehouse_code ? ` · ${row.warehouse_code}` : ''} · {scannerQty(row.quantity_available)}</span>
                    {needsSerialCheck(line, row) && <span>{row.free_serial_count > 0 ? `已录 SN ${row.free_serial_count}` : '缺 SN'}</span>}
                </Button>)}
                {!available.length && <InlineAlert tone="warning" title="当前没有可用的放行批次">所有启用原料/混合仓暂无可用放行批次；若刚完成来料收货，请先确认已完成 IQC 放行与上架。</InlineAlert>}
            </div>}
            {!issuing && <div className="mes-button-row" aria-label="待签收批次">
                {transfers.map((row) => <Button key={row.id} variant={transfer?.id === row.id ? 'primary' : 'secondary'} onClick={() => changeLot(row.lot, row)}>
                    <span className="mes-numeric">{row.lot} · {formatQty(row.quantity)}</span>
                </Button>)}
                {!transfers.length && <p className="mes-muted">当前没有可由您签收的待签发料记录。</p>}
            </div>}
            <Input label="扫描批次条码" scanner required maxLength={100} value={lot} onChange={(event) => changeLot(event.target.value)}
                onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); event.currentTarget.form?.elements.namedItem('scan-quantity')?.focus(); } }} />
            {mismatchHint && <InlineAlert tone="warning" title={issuing ? '未匹配到本行可发料批次' : '未匹配到本行待签收批次'}>{mismatchHint}</InlineAlert>}
            {issuing && approvals.length > 0 && <Select label="替代料批准" required={!primary} value={approval}
                onChange={(event) => setApproval(event.target.value)}>
                <option value="">{primary ? '按锁定原料发料' : '请选择已批准的替代料'}</option>
                {approvals.map((id) => <option key={id} value={id}>{approvalNames[id] ?? '替代料批准信息待刷新'}</option>)}
            </Select>}
            {!issuing && matching.length > 1 && <Select label="本次签收的发料记录" required value={transferId} onChange={(event) => {
                const chosen = matching.find((row) => String(row.id) === event.target.value);
                setTransferId(event.target.value);
                if (chosen) setAmount(String(Number(chosen.quantity)));
            }}>
                <option value="">选择发料记录</option>
                {matching.map((row) => <option key={row.id} value={row.id}>{row.reference ?? `#${row.id}`} · 发 {formatQty(row.quantity)}</option>)}
            </Select>}
            {!issuing && transfer && <p className="mes-numeric">仓库实发 {formatQty(transfer.quantity)} {line.uom}</p>}
            {showQuickFill && <div className="mes-button-row" aria-label="快捷填入发料数量">
                <Button variant="secondary" onClick={() => fill(singleUnitFill)}>按 1 台发料（{formatQty(singleUnitFill)}）</Button>
                <Button variant="secondary" onClick={() => fill(fullFill)}>按剩余全发（{formatQty(fullFill)}）</Button>
                <Input aria-label="发料台套数" type="number" min="1" step="1" value={unitSets} style={{ width: '6rem' }}
                    onChange={(event) => { setUnitSets(event.target.value); setClamped(false); }} />
                <Button variant="secondary" onClick={applyUnitSets}>按 N 台套填入</Button>
                {clamped && <small role="status" className="mes-muted">（已按当前上限 {formatQty(fullFill)} 填入）</small>}
            </div>}
            <Input label={issuing ? '本次发料数量' : '实点签收数量'} name="scan-quantity" type="number" required min={issuing ? '0.0001' : '0'} step="0.0001"
                max={issuing ? maximumIssue : transfer?.quantity} value={amount} onChange={(event) => { setAmount(event.target.value); setClamped(false); setError(''); }} />
            {requirement && <IssueSerials requirement={requirement} value={serialText} onChange={(value) => { setSerialText(value); setError(''); }} />}
            {issuing && <SupplementButton line={line} lot={selectedLot} quantity={amount} onSupplement={onSupplement} />}
            {short && <InlineAlert tone="warning" title="实收短缺">
                <span className="mes-numeric">发 {formatQty(transfer.quantity)} / 实收 {formatQty(amount)} / 差异 {formatQty(round(Number(transfer.quantity) - Number(amount)))}</span>
            </InlineAlert>}
            {short && <Input label="差异原因" required maxLength={1500} value={reason} onChange={(event) => setReason(event.target.value)} />}
        </fieldset>
        {error && <InlineAlert tone="danger" title={issuing ? '发料失败' : '签收失败'}>{error}</InlineAlert>}
        <Button type="submit" disabled={busy || (issuing ? !selectedLot || (!primary && !approval) : !transfer)}
            title={busy ? '处理中' : issuing ? !selectedLot ? '请先扫描或选择可用批次' : !primary && !approval ? '请选择替代料批准' : undefined
                : !transfer ? '请先核对待签收批次' : undefined}>{issuing ? '确认仓库发料' : '确认产线签收'}</Button>
    </form>;
}

function batchDraft(lines, sets, previous = {}, reset = false) {
    const remaining = new Map();
    return Object.fromEntries(lines.map((line) => {
        const prior = previous[line.id];
        const lots = line.available_lots ?? [];
        const manualQty = !reset && prior?.manualQty;
        const quantity = manualQty ? prior.quantity : batchQuantity(line, sets);
        const available = (item) => remaining.get(item.lot_number) ?? Number(item.quantity_available);
        const chosen = prior?.manualLot ? lots.find((item) => item.lot_number === prior.lot)
            : lots.find((item) => primaryLot(line, item) && available(item) >= Number(quantity)) ?? lots[0];
        const lot = chosen?.lot_number ?? '';
        const checked = prior?.checked ?? Boolean(lot && Number(quantity) > 0);
        if (checked && chosen) remaining.set(lot, round(available(chosen) - Number(quantity)));
        return [line.id, {
            checked, quantity, manualQty, lot, manualLot: prior?.manualLot,
            approval: lot === prior?.lot ? prior.approval : '',
            serialText: lot === prior?.lot ? prior.serialText : '',
        }];
    }));
}

function availableSets({ line, lots, lot, entry, primary }) {
    // 每行只发一个批次。未锁定批次时，只比较原料批次，替代料不能按原料用量直接折算。
    const stock = entry.manualLot || !primary ? Number(lot.quantity_available) : lots.reduce((largest, item) =>
        primaryLot(line, item) ? Math.max(largest, Number(item.quantity_available)) : largest, 0);
    const perUnit = Math.round(Number(line.per_unit_qty) * 10000);
    return perUnit > 0 ? Math.round(Math.min(pendingIssue(line), stock) * 10000) / perUnit : 0;
}

function BatchIssueForm({ voucher, onSaved, onSupplement, approvalNames }) {
    const lines = voucher.lines.filter(batchEligible);
    const [batchRef] = useState(newOperationId);
    const [unitSets, setUnitSets] = useState('1');
    const [draft, setDraft] = useState(() => batchDraft(lines, 1));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const remainingBalance = new Map();
    const remainingStock = new Map();
    const rows = lines.map((line) => {
        const entry = draft[line.id] ?? { checked: false, lot: '', quantity: batchQuantity(line, unitCount(unitSets)), approval: '', serialText: '' };
        const lots = line.available_lots ?? [];
        const lot = lots.find((item) => item.lot_number === entry.lot);
        const primary = lot && primaryLot(line, lot);
        const approvals = lot?.substitute_approval_ids ?? [];
        const checked = Boolean(entry.checked && lot);
        const available = lot ? remainingStock.get(lot.lot_number) ?? Number(lot.quantity_available) : 0;
        const shortage = checked && available < Number(entry.quantity);
        if (checked) remainingStock.set(lot.lot_number, Math.max(0, round(available - Number(entry.quantity))));
        let requirement = null;
        if (checked && needsSerialCheck(line, lot)) {
            // 按提交顺序分配可用 SN，同批次的历史缺口只由首个勾选行补齐。
            const balance = remainingBalance.get(lot.lot_number) ?? (Number(lot.free_serial_count ?? 0) - Number(lot.serial_deficit ?? 0));
            requirement = serialRequirement(entry.quantity, Math.max(0, balance), entry.serialText, Math.max(0, -balance));
            if (requirement.missingSerials !== null) {
                remainingBalance.set(lot.lot_number, Math.max(0, balance - requirement.quantity));
            }
        }
        return { line, entry, lots, lot, primary, approvals, checked, available, shortage, requirement };
    });
    const selected = rows.filter((row) => row.checked && Number(row.entry.quantity) > 0);
    const shared = new Map();
    for (const { line, lot } of selected) {
        const group = shared.get(lot.lot_number) ?? { stock: Number(lot.quantity_available), perUnit: 0, count: 0 };
        group.perUnit = round(group.perUnit + Number(line.per_unit_qty));
        group.count++;
        shared.set(lot.lot_number, group);
    }
    const sharedLimits = [...shared.values()].filter((group) => group.count > 1).map((group) => round(group.stock / group.perUnit));
    const maxSets = selected.length ? Math.min(...selected.map(availableSets), ...sharedLimits) : 0;
    const batchHint = !selected.length ? '请先勾选有可用批次的物料行' : selected.length > 100 ? '每次最多发放 100 行'
        : selected.some((row) => row.shortage) ? '勾选行的合计数量超过批次库存，请调整批次或数量'
            : selected.some((row) => !row.primary && !row.approvals.some((id) => String(id) === row.entry.approval)) ? '请选择有效的替代料批准' : '';

    function edit(id, patch) {
        setDraft((current) => ({ ...current, [id]: { ...current[id], ...patch } }));
        setError('');
    }

    function recalculate(value, reset = false) {
        setUnitSets(value);
        setDraft((current) => batchDraft(lines, unitCount(value), current, reset));
        setError('');
    }

    async function submit(event) {
        event.preventDefault();
        if (busy || batchHint) return;
        const items = [];
        const seen = new Set();
        for (const { line, entry, requirement } of selected) {
            const entered = requirement?.entered ?? [];
            const problem = requirement && serialError(requirement);
            if (problem || entered.some((sn) => seen.has(sn))) {
                setError(`第 ${line.line_no} 行（${line.material_code}）：${problem || '零件序列号与其他行重复。'}`);
                return;
            }
            entered.forEach((sn) => seen.add(sn));
            items.push({
                line_id: line.id, lot: entry.lot, quantity: entry.quantity,
                substitute_approval_id: entry.approval ? Number(entry.approval) : null,
                ...(entered.length > 0 && { serials: entered }),
            });
        }
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${vouchers}/${voucher.id}/batch-issue`, {
                method: 'POST', body: { reference: batchRef, items },
            });
            onSaved('批量发料已登记', data);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={submit}>
        <fieldset className="mes-form" disabled={busy}>
            <Input label="发料台套数" aria-label="发料台套数" type="number" min="1" step="1" required value={unitSets}
                onChange={(event) => recalculate(event.target.value)} />
            <div className="mes-button-row">
                <Button variant="secondary" onClick={() => recalculate('1')}>1 台套</Button>
                <Button variant="secondary" disabled={maxSets < 1} title={maxSets < 1 ? '勾选行的库存不足一套' : undefined}
                    onClick={() => recalculate(String(Math.floor(maxSets)))}>剩余可配台套</Button>
                <Button variant="secondary" onClick={() => recalculate(String(unitCount(unitSets)), true)}>按当前台套数重算用量</Button>
            </div>
            <p className="mes-muted">仅发放勾选的物料。修改台套数会保留手工用量，重算会覆盖手工用量。请逐行核对实物批次和数量。</p>
            {selected.length > 100 && <InlineAlert tone="warning">每次最多发放 100 行，已选 {selected.length} 行，请分批发料。</InlineAlert>}
            {rows.map(({ line, entry, lots, lot, primary, approvals, checked, available, shortage, requirement }) => (
                <section key={line.id} className="mes-form mes-batch-line">
                    <div className="mes-button-row">
                        <label><input type="checkbox" disabled={!lot || !(Number(entry.quantity) > 0)} checked={checked}
                            onChange={(event) => edit(line.id, { checked: event.target.checked })} /> {line.material_code} {line.material_name}</label>
                        <Badge tone={line.requires_line_sign === false ? 'neutral' : 'teal'}>{line.requires_line_sign === false ? '自动签收' : '需签收'}</Badge>
                    </div>
                    <StepDestination line={line} voucherLine={voucher.line} />
                    <div className="mes-button-row">
                        <span>单台 {formatQty(line.per_unit_qty)} · 待发 {formatQty(pendingIssue(line))} {line.uom}</span>
                        {!lot && <Badge tone="warning">{lots.length ? '请重新选择批次' : '暂无可用批次'}</Badge>}
                        {shortage && <Badge tone="warning">批次库存不足，仅余 {formatQty(available)} {line.uom}</Badge>}
                    </div>
                    {!lots.length && <InlineAlert tone="warning">所有启用原料/混合仓暂无可用放行批次；若刚完成来料收货，请先确认已完成 IQC 放行与上架。</InlineAlert>}
                    <Select label="发料批次" disabled={!lots.length} value={lot ? entry.lot : ''}
                        onChange={(event) => edit(line.id, { ...entry, lot: event.target.value, manualLot: true, approval: '', serialText: '' })}>
                        {!lot && <option value="" disabled>请选择批次</option>}
                        {lots.map((item) => <option key={item.lot_number} value={item.lot_number}>
                            {item.lot_number}{item.warehouse_code ? ` · ${item.warehouse_code}` : ''} · 可用 {formatQty(item.quantity_available)}{primaryLot(line, item) ? '' : ' · 替代料'}
                        </option>)}
                    </Select>
                    {lot && !primary && <Select label="替代料批准" required={checked} disabled={!checked} value={entry.approval}
                        onChange={(event) => edit(line.id, { approval: event.target.value })}>
                        <option value="">请选择已批准的替代料</option>
                        {approvals.map((id) => <option key={id} value={id}>{approvalNames[id] ?? '替代料批准信息待刷新'}</option>)}
                    </Select>}
                    <Input label="本次发料数量" type="number" min="0.0001" step="0.0001" required={checked} disabled={!checked}
                        hint={lot && !primary ? '请按批准的折算比例核对替代料实际发料数量。' : undefined}
                        max={primary ? Math.min(pendingIssue(line), available) : available}
                        value={entry.quantity} onChange={(event) => edit(line.id, { quantity: event.target.value, manualQty: true })} />
                    {requirement && <IssueSerials compact requirement={requirement} value={entry.serialText}
                        onChange={(serialText) => edit(line.id, { serialText })} />}
                    <SupplementButton line={line} lot={lot} quantity={entry.quantity} onSupplement={onSupplement} />
                </section>
            ))}
        </fieldset>
        {error && <InlineAlert tone="danger" title="批量发料失败">{error}</InlineAlert>}
        {batchHint && <p className="mes-muted" role="status">{batchHint}</p>}
        <Button type="submit" disabled={busy || Boolean(batchHint)} title={batchHint || undefined}>确认批量发料</Button>
    </form>;
}

function VoucherAction({ voucher, task, onSaved }) {
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [values, setValues] = useState(() => ({
        reference: task.transfer ? newOperationId() : '',
        quantity: task.kind === 'return' ? task.transfer.returnable_qty ?? '' : task.transfer ? String(transferShortage(task.transfer)) : '',
        erp_voucher_no: voucher.erp_voucher_no ?? '', erp_sync_status: voucher.erp_sync_status ?? 'posted', erp_notes: voucher.erp_notes ?? '',
        scope: 'order', requires_quality: true, lineId: String(voucher.lines.find((line) => task.kind !== 'substitute' || line.step_no != null)?.id ?? ''),
    }));
    const { kind, transfer, approval, extra, side } = task;
    const selectedLine = voucher.lines.find((line) => String(line.id) === values.lineId);
    const adjust = ['supplement', 'write-off', 'return'].includes(kind);
    const useValue = (key) => ({
        value: values[key] ?? '', onChange: (event) => setValues({ ...values, [key]: event.target.value }),
    });
    const field = (key, label, props = {}) => <Input label={label} {...props} {...useValue(key)} />;
    const materialChoice = <Select label="锁定物料行" required {...useValue('lineId')}>
        <option value="">选择物料</option>
        {voucher.lines.map((line) => <option key={line.id} value={line.id} disabled={kind === 'substitute' && line.step_no == null}>
            {line.material_code} / {line.material_revision ?? '无版本'} · {destinationShort(line, voucher.line)}
        </option>)}
    </Select>;

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        setError('');
        let path = `${vouchers}/${voucher.id}/${kind}`;
        let body;
        const reason = values.reason?.trim();
        const order = { work_order_id: voucher.work_order_id };
        if (adjust) {
            if (values.lot?.trim() !== transfer.lot) { setError('扫描批次与原发料不一致。'); return; }
            body = { lot: values.lot.trim(), quantity: values.quantity, reason, reference: values.reference.trim() };
            path = `${warehouse}/transfers/${transfer.id}/${kind}`;
            if (kind === 'return') {
                path = `${warehouse}/returns`;
                Object.assign(body, { transfer_id: transfer.id, voucher_id: voucher.id });
            }
        } else if (kind === 'erp') {
            path = `${vouchers}/${voucher.id}/erp-voucher`;
            body = { erp_voucher_no: values.erp_voucher_no.trim() || null, erp_sync_status: values.erp_sync_status, erp_notes: values.erp_notes.trim() || null };
        } else if (kind === 'close') {
            body = { exception_reason: reason || null };
        } else if (kind === 'cancel') {
            body = { reason };
        } else if (kind === 'extra') {
            if (!selectedLine) return;
            path = `${warehouse}/extra-requests`;
            body = { ...order, material_id: selectedLine.material_id, material_revision: selectedLine.material_revision, quantity: values.quantity, reason };
        } else if (kind === 'approve') {
            path = `${warehouse}/extra-requests/${extra.id}/approve`;
            body = { side };
        } else if (kind === 'substitute') {
            if (selectedLine?.step_no == null) { setError('请选择已指定工序的物料行。'); return; }
            path = `${warehouse}/substitutes`;
            body = {
                ...order, release_id: voucher.release_id, scope: values.scope,
                bom_line: { step: selectedLine.step_no, material_id: selectedLine.material_id, revision: selectedLine.material_revision },
                actual_material_code: values.actual_material_code?.trim(), actual_revision: values.actual_revision?.trim() || null,
                primary_quantity: values.primary_quantity, actual_quantity: values.actual_quantity,
                valid_from: values.valid_from, valid_until: values.valid_until || null,
                engineering_reference: values.engineering_reference?.trim(), requires_quality: values.requires_quality, reason,
            };
        } else {
            path = `${warehouse}/substitutes/${approval.id}/${kind === 'quality' ? 'confirm-quality' : 'revoke'}`;
            body = kind === 'quality' ? { ...order, quality_reference: values.quality_reference?.trim() } : { ...order, reason };
        }
        setBusy(true);
        try {
            const { data } = await api(path, { method: 'POST', body });
            onSaved(`${commands[kind]}已登记`, data.lines ? data : null);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={submit}>
        <fieldset className="mes-form" disabled={busy}>
            {adjust && <>
                <p className="mes-numeric">原发料批次 {transfer.lot} · 发料 {formatQty(transfer.quantity)}</p>
                {field('lot', '扫描原发料批次', { required: true, scanner: true, maxLength: 100 })}
                {field('quantity', kind === 'return' ? '退料数量' : '处理数量', {
                    required: true, type: 'number', min: '0.0001', step: '0.0001',
                    max: kind === 'return' ? transfer.returnable_qty ?? transferRemaining(transfer) : transferShortage(transfer),
                })}
            </>}
            {kind === 'erp' && <>
                <Select label="凭证状态" {...useValue('erp_sync_status')}>
                    <option value="posted">已登记</option><option value="pending">待登记</option>
                    <option value="discrepancy">ERP 差异</option><option value="not_required">无需凭证</option>
                </Select>
                {field('erp_voucher_no', 'ERP 凭证号', { required: values.erp_sync_status === 'posted', maxLength: 128 })}
                {field('erp_notes', 'ERP 备注', { maxLength: 1500 })}
            </>}
            {kind === 'close' && <>
                <p>{voucher.voucher_no} · 差异处理完成后可关闭。紧急补发核销后放弃补发时，请登记理由。</p>
                {field('reason', '例外关闭原因（选填）', { maxLength: 1500 })}
            </>}
            {kind === 'cancel' && <InlineAlert tone="warning" title={`取消未发料的单据 ${voucher.voucher_no}`} />}
            {kind === 'extra' && <>{materialChoice}{field('quantity', '超领数量', { required: true, type: 'number', min: '0.0001', step: '0.0001' })}</>}
            {kind === 'approve' && <p>以{side === 'engineering' ? '工艺' : '质量'}身份审批 #{extra.id}，数量 {formatQty(extra.quantity)}。申请原因：{extra.reason}</p>}
            {kind === 'substitute' && <>
                {materialChoice}
                <Select label="批准范围" {...useValue('scope')}><option value="order">仅本工单</option><option value="long">同版本长期有效</option></Select>
                {field('actual_material_code', '替代物料编码', { required: true, maxLength: 100 })}
                {field('actual_revision', '替代物料版本', { maxLength: 80 })}
                {field('primary_quantity', '原料折算量', { required: true, type: 'number', min: '0.0001', step: '0.0001' })}
                {field('actual_quantity', '替代料用量', { required: true, type: 'number', min: '0.0001', step: '0.0001' })}
                {field('valid_from', '生效日期', { required: true, type: 'date' })}
                {field('valid_until', '失效日期', { required: values.scope === 'order', type: 'date', min: values.valid_from })}
                {field('engineering_reference', '工艺批准依据', { required: true, maxLength: 150 })}
                <label><input type="checkbox" checked={values.requires_quality} onChange={(event) => setValues({ ...values, requires_quality: event.target.checked })} /> 需要质量确认</label>
            </>}
            {(kind === 'quality' || kind === 'revoke') && <p>{approval.label}</p>}
            {kind === 'quality' && field('quality_reference', '质量确认依据', { required: true, maxLength: 150 })}
            {(adjust || ['cancel', 'extra', 'substitute', 'revoke'].includes(kind)) && field('reason', '原因', { required: true, maxLength: 1500 })}
        </fieldset>
        {error && <InlineAlert tone="danger" title="操作失败">{error}</InlineAlert>}
        <Button variant={kind === 'cancel' ? 'danger' : 'primary'} type="submit" disabled={busy}>{busy ? '处理中…' : '确认'}</Button>
    </form>;
}

const supplyLabels = { factory_bind: '主材扫码绑定', factory_consumable: '工厂领料辅料', supplier_provided: '供应商随件' };
const prepModes = { summary: '整单汇总（推荐）', by_job: '按 ERP 任务号展开', by_workstation: '按工位分组（备料发料）' };

function LineSignBadge({ line }) {
    return <Badge tone={line.requires_line_sign === false ? 'neutral' : 'teal'}>
        {line.requires_line_sign === false ? '发料自动签收' : '需产线签收'}
    </Badge>;
}

function renderSuggestedLots(row) {
    if (!row.suggested_lots?.length) return <span className="mes-muted">—</span>;
    return <div className="mes-prep-lots" aria-label="推荐批次与库位">
        {row.suggested_lots.map((lot, index) => {
            const hasLocation = Boolean(lot.warehouse_code || lot.bin_code);
            return <div className="mes-prep-lot" key={`${lot.lot_number}-${lot.warehouse_code ?? ''}-${lot.bin_code ?? ''}-${index}`}>
                <div className="mes-prep-lot__row">
                    <span className="mes-prep-lot__tag mes-prep-lot__tag--batch">批次</span>
                    <code className="mes-prep-lot__val">{lot.lot_number}</code>
                    <span className="mes-prep-lot__qty mes-numeric" title="可用库存数量">× {formatQty(lot.quantity_available)}</span>
                </div>
                {hasLocation && <div className="mes-prep-lot__row mes-prep-lot__row--loc">
                    <span className="mes-prep-lot__tag mes-prep-lot__tag--loc">库位</span>
                    <span className="mes-prep-lot__loc">
                        {lot.warehouse_code && <code className="mes-prep-lot__wh">{lot.warehouse_code}</code>}
                        {lot.warehouse_code && lot.bin_code && <span className="mes-prep-lot__sep" aria-hidden="true">›</span>}
                        {lot.bin_code && <code className="mes-prep-lot__bin">{lot.bin_code}</code>}
                    </span>
                </div>}
            </div>;
        })}
    </div>;
}

function prepColumn(column) {
    return {
        ...column, sortable: false,
        render: column.render ?? (column.numeric ? (row) => formatQty(row[column.key]) : undefined),
    };
}

function WorkstationPrepList({ data }) {
    const { groups, summary, voucher, work_order: order } = data;
    const columns = [
        { key: 'material_code', label: '物料编码' },
        {
            key: 'material_name',
            label: '物料名称',
            render: (row) => <div className="mes-prep-wrap">
                {row.material_name ?? '—'}
                {row.issue_step_no != null && Number(row.issue_step_no) !== Number(row.step_no) && (
                    <div className="mes-muted">供工序 {row.step_no}{row.install_step_name ? ` ${row.install_step_name}` : ''} 绑码</div>
                )}
            </div>,
        },
        { key: 'material_revision', label: '版本' },
        { key: 'requires_line_sign', label: '签收方式', render: (line) => <LineSignBadge line={line} /> },
        { key: 'per_unit_qty', label: '单台用量', numeric: true },
        { key: 'qty_requested', label: '应备数', numeric: true },
        { key: 'qty_issued', label: '已发', numeric: true },
        { key: 'qty_pending_issue', label: '待备', numeric: true },
        { key: 'suggested_lots', label: '推荐批次/库位', render: renderSuggestedLots },
        { key: 'uom', label: '单位' },
    ].map(prepColumn);

    return <div className="mes-form mes-prep-list">
        <p>工单 {order.order_no} · 发料单 {voucher.voucher_no}</p>
        <div className="mes-button-row mes-numeric">
            <Badge>物料项数 {summary.total_items}</Badge>
            <Badge>应备总数 {formatQty(summary.total_requested)}</Badge>
            <Badge tone="teal">已发数量 {formatQty(summary.total_issued)}</Badge>
            <Badge tone="info">待备数量 {formatQty(summary.total_pending_issue)}</Badge>
        </div>
        {!groups.length && <EmptyState title="暂无按工位分组的备料明细" />}
        {groups.map((group) => {
            const name = group.workstation_label || group.step_name || '未指定工位';
            return <section className="mes-prep-group" key={`${group.step_no}:${name}`}>
                <header className="mes-button-row">
                    <h3>{name}</h3>
                    <span>工序号 {group.step_no ?? '—'}{group.step_name && group.step_name !== name && ` · ${group.step_name}`}</span>
                    <Badge>阶段：{stepStages[group.step_stage] ?? '未指定'}</Badge>
                </header>
                <DataTable label={`${name}备料明细`} searchable={false} columns={columns} rows={group.items} rowKey={(row) => row.line_id} />
                <div className="mes-prep-group__sign">发料人签字：________    产线/工位接收确认：________</div>
            </section>;
        })}
    </div>;
}

function PrepList({ data }) {
    if (data.mode === 'by_workstation' && Array.isArray(data.groups)) return <WorkstationPrepList data={data} />;
    const { items, summary, work_order: order, split_applied: split } = data;
    const columns = [
        { key: 'erp_project_no', label: 'ERP 项目号', render: () => order.erp_project_no || '—' },
        { key: 'erp_job_no', label: 'ERP 任务号', render: (row) => row.erp_job_no || order.erp_job_nos?.join('、') || '整单汇总' },
        { key: 'material_code', label: '物料编码' },
        {
            key: 'material_name',
            label: '物料名称',
            render: (row) => <div className="mes-prep-wrap">
                {row.material_name ?? '—'}
                {row.issue_step_no != null && Number(row.issue_step_no) !== Number(row.step_no) && (
                    <div className="mes-muted">供工序 {row.step_no}{row.install_step_name ? ` ${row.install_step_name}` : ''} 绑码</div>
                )}
            </div>,
        },
        { key: 'material_revision', label: '版本' },
        { key: 'supply_mode', label: '供料属性', render: (row) => supplyLabels[row.supply_mode] ?? '—' },
        { key: 'uom', label: '单位' },
        { key: 'qty_requested', label: split ? '每任务应备数' : '应备总数', numeric: true, render: (row) => formatQty(row.per_job_qty ?? row.qty_requested) },
        { key: 'qty_issued', label: split ? '整单已发数量' : '已发数量', numeric: true },
        { key: 'qty_pending_issue', label: split ? '整单待备数量' : '待备数量', numeric: true },
        { key: 'warehouse_available_qty', label: 'ERP 参考可用量', numeric: true },
        { key: 'suggested_lots', label: '推荐批次/库位', render: renderSuggestedLots },
        { key: 'step_nos', label: '涉及工序', render: (row) => row.step_nos?.join('、') || '—' },
    ];

    return <div className="mes-form mes-prep-list">
        <p>工单 {order.order_no} · 发料单 {data.voucher.voucher_no} · {split ? '按 ERP 任务号展开' : '整单汇总'}</p>
        <div className="mes-button-row mes-numeric">
            <Badge>物料项数 {summary.total_items}</Badge>
            <Badge>应备总数 {formatQty(summary.total_requested)}</Badge>
            <Badge tone="teal">已发数量 {formatQty(summary.total_issued)}</Badge>
            <Badge tone="info">待备数量 {formatQty(summary.total_pending_issue)}</Badge>
        </div>
        {data.split_notice && <InlineAlert tone="info">{data.split_notice}</InlineAlert>}
        {split && <InlineAlert tone="info">每任务应备数按任务均分。已发、待备和参考可用量按物料显示，请勿跨任务重复相加。</InlineAlert>}
        <DataTable label="ERP 备料明细" searchable={false} columns={columns.map(prepColumn)}
            rows={items} rowKey={(row) => JSON.stringify([row.erp_job_no, row.material_id, row.material_code, row.material_name,
                row.material_revision, row.uom, row.supply_mode, row.is_consumable])} />
    </div>;
}

function ErpPrepListModal({ voucher, onClose, initialMode = 'summary' }) {
    const [mode, setMode] = useState(initialMode);
    useEffect(() => setMode(initialMode), [initialMode]);
    const title = mode === 'by_workstation' ? '按工位分组备料与发料单' : '导出 ERP 备料清单';
    const [printing, setPrinting] = useState(false);
    const preview = usePolledResource(({ signal }) => api(`${vouchers}/${voucher.id}/prep-list?mode=${mode}`, { signal }),
        { deps: [voucher.id, mode], intervalMs: 0 });
    const data = !preview.error && preview.data?.data;

    // 打印样式会隐藏所有弹窗，打印时把同一份清单放到普通文档流，允许跨页。
    useEffect(() => {
        const before = () => flushSync(() => setPrinting(true));
        const after = () => setPrinting(false);
        window.addEventListener('beforeprint', before);
        window.addEventListener('afterprint', after);
        return () => {
            window.removeEventListener('beforeprint', before);
            window.removeEventListener('afterprint', after);
        };
    }, []);

    return <>
        <AnimatedModal open size="xl" title={title} onClose={onClose}>
            <div className="mes-form">
                <div className="mes-button-row" role="group" aria-label="备料清单模式">
                    {Object.entries(prepModes).map(([key, label]) => <Button key={key} aria-pressed={mode === key}
                        variant={mode === key ? 'primary' : 'secondary'} onClick={() => setMode(key)}>{label}</Button>)}
                </div>
                {preview.loading && <p role="status">正在读取备料清单…</p>}
                {preview.error && <InlineAlert tone="danger" title="无法读取备料清单"
                    actions={<Button variant="secondary" onClick={preview.refresh}>重试</Button>}>
                    {preview.error.status === 403 ? '当前账号没有查看备料清单的权限。' : errorText(preview.error)}
                </InlineAlert>}
                {data && <>
                    <PrepList data={data} />
                    <div className="mes-button-row">
                        <a className="mes-button mes-button--primary" href={`${vouchers}/${voucher.id}/prep-list/export?format=xlsx&mode=${mode}`} download>下载 Excel (.xlsx)</a>
                        <a className="mes-button mes-button--secondary" href={`${vouchers}/${voucher.id}/prep-list/export?format=csv&mode=${mode}`} download>下载 CSV</a>
                        <a className="mes-button mes-button--secondary" href={`${vouchers}/${voucher.id}/prep-list/export?format=pdf&mode=${mode}`} download>导出 PDF</a>
                        <Button variant="secondary" onClick={() => window.print()}>打印备料单</Button>
                    </div>
                </>}
            </div>
        </AnimatedModal>
        {printing && data && <section className="mes-prep-paper"><h2>{title}</h2><PrepList data={data} /></section>}
    </>;
}

function VoucherMenu({ label, items }) {
    const [open, setOpen] = useState(false);
    const root = useRef(null);
    const trigger = useRef(null);
    const menu = useRef(null);
    const menuId = useId();

    useLayoutEffect(() => {
        if (!open) return;
        function align() {
            const { left, right } = trigger.current.getBoundingClientRect();
            const width = menu.current.offsetWidth || 260;
            const alignLeft = right - width < 8;
            // On a wrapped row even the left-aligned menu can reach beyond the opposite edge.
            menu.current.style.left = alignLeft ? `${Math.min(0, window.innerWidth - left - width - 8)}px` : 'auto';
            menu.current.style.right = alignLeft ? 'auto' : '0px';
        }
        align();
        window.addEventListener('resize', align);
        return () => window.removeEventListener('resize', align);
    }, [open]);

    useEffect(() => {
        if (!open) return;
        const dismiss = (event) => {
            if (!root.current?.contains(event.target)) setOpen(false);
        };
        const escape = (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                setOpen(false);
                trigger.current?.focus();
            }
        };
        root.current.querySelector('[role="menuitem"]:not(:disabled)')?.focus();
        document.addEventListener('pointerdown', dismiss);
        document.addEventListener('click', dismiss);
        document.addEventListener('focusin', dismiss);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('pointerdown', dismiss);
            document.removeEventListener('click', dismiss);
            document.removeEventListener('focusin', dismiss);
            document.removeEventListener('keydown', escape);
        };
    }, [open]);

    function navigate(event) {
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const options = [...event.currentTarget.querySelectorAll('button:not(:disabled)')];
        const next = options.indexOf(document.activeElement) + (event.key === 'ArrowUp' ? -1 : 1);
        const index = event.key === 'Home' ? 0 : event.key === 'End' ? options.length - 1 : (next + options.length) % options.length;
        options[index]?.focus();
    }

    return <div ref={root} className="mes-voucher-menu">
        <Button ref={trigger} variant="secondary" aria-haspopup="menu" aria-controls={open ? menuId : undefined}
            aria-expanded={open} onClick={() => setOpen(!open)} onKeyDown={(event) => {
                if (event.key === 'ArrowDown') { event.preventDefault(); setOpen(true); }
            }}>{label}<ChevronDown size={15} aria-hidden="true" /></Button>
        {open && <div ref={menu} className="ws-pop ws-menu" role="menu" id={menuId} aria-label={label} onKeyDown={navigate}>
            {items.filter(Boolean).map(({ text, icon: Icon, disabled, title, run, danger, count }) => <button type="button"
                key={text} role="menuitem" className={`ws-menu-item${danger ? ' danger' : ''}`}
                disabled={disabled} title={title} onClick={() => { setOpen(false); trigger.current?.focus(); run(); }}>
                {Icon && <Icon size={15} aria-hidden="true" />}{text}
                {count > 0 && <Badge tone="info">{count}</Badge>}
            </button>)}
        </div>}
    </div>;
}

function VoucherDetail({ voucher, refresh, onUpdated, onPrint }) {
    const { can, hasAny, user } = useAuth();
    const canExportPrep = hasAny(['tab:warehouse', 'warehouse.issue', 'receiving.receive', 'create work orders', 'edit work orders', 'execution.material_sign']);
    const receive = can('receiving.receive');
    const operate = can('execution.operate');
    const materialSign = can('execution.material_sign');
    const canCancel = receive || ((operate || materialSign) && voucher.voucher_type !== 'auto_on_release');
    const engineer = can('execution.engineer');
    const quality = can('execution.quality');
    const canRequestExtra = operate || materialSign;
    const canReview = engineer || quality;
    const [tab, setTab] = useState('differences');
    const [scan, setScan] = useState(null);
    const [task, setTask] = useState(null);
    const [showPrep, setShowPrep] = useState(null);
    const [batchOpen, setBatchOpen] = useState(false);
    const [supplementLotId, setSupplementLotId] = useState(null);
    const [erpDialog, setErpDialog] = useState(null);
    const [lastBatchId, setLastBatchId] = useState(null);
    const [missingLots, setMissingLots] = useState([]);
    const batches = voucher.erp_sync_batches ?? [];
    const activeBatches = batches.filter((batch) => !batch.rolled_back_at);
    const lastBatch = activeBatches.find((batch) => batch.id === lastBatchId);
    const showHistory = (batch) => setErpDialog({ kind: 'history', batch });
    const sync = syncLabels[voucher.erp_sync_status];
    const [notice, setNotice] = useState('');
    const [checkedIds, setCheckedIds] = useState([]);
    const [signing, setSigning] = useState(false);
    const [signError, setSignError] = useState('');
    const [extraPage, setExtraPage] = useState(1);
    const [subPage, setSubPage] = useState(1);
    const cancelled = voucher.status === 'cancelled';
    const closed = cancelled || voucher.status === 'closed';
    const lines = voucher.lines ?? [];
    const canBatchIssue = receive && !closed && voucher.voucher_type !== 'emergency_reissue' && lines.some(batchEligible);
    const transfers = voucher.execution_transfers ?? lines.flatMap((line) => line.execution_transfers ?? []);
    const anyIssued = transfers.length > 0 || lines.some((line) => Number(line.qty_issued) > 0);
    const pendingIds = (line) => closed || line.requires_line_sign === false ? []
        : (line.execution_transfers ?? []).filter((row) => canSign(row, user)).map((row) => row.id);
    const signable = lines.flatMap(pendingIds);
    const canBatchSign = materialSign && !closed && signable.length > 0;
    const selected = signable.filter((id) => checkedIds.includes(id));
    const extras = usePolledResource(({ signal }) => api(`${warehouse}/extra-requests?${new URLSearchParams({
        work_order_id: voucher.work_order_id, page: extraPage,
    })}`, { signal }), { deps: [voucher.work_order_id, extraPage], intervalMs: 0, enabled: tab === 'extra' });
    const substitutes = usePolledResource(({ signal }) => api(`${warehouse}/substitutes?${new URLSearchParams({
        work_order_id: voucher.work_order_id, ...(voucher.release_id && { release_id: voucher.release_id }), include_inactive: 'true', page: subPage,
    })}`, { signal }), { deps: [voucher.work_order_id, voucher.release_id, subPage], intervalMs: 0, enabled: tab === 'substitutes' || (!voucher.approval_names && (scan?.action === 'issue' || batchOpen)) });
    const approvalNames = voucher.approval_names ?? Object.fromEntries((substitutes.data?.data ?? []).map((item) => [item.id, item.label]));
    const action = (kind, props = {}) => setTask({ kind, ...props });

    function saved(message, data) {
        setErpDialog(null);
        setLastBatchId(null);
        setMissingLots([]);
        setScan(null);
        setBatchOpen(false);
        setTask(null);
        setCheckedIds([]);
        setSignError('');
        setNotice(message);
        if (Array.isArray(data?.last_issued_transfer_ids)) onPrint(data);
        if (data) onUpdated(data);
        refresh();
        extras.refresh();
        substitutes.refresh();
    }

    function synced(data) {
        saved(data.sync_batch.mode === 'reconcile' ? 'ERP 凭证已关联，未重复发料' : 'ERP 发料已同步到本单', data);
        setLastBatchId(data.sync_batch.id);
        setMissingLots(data.missing_serial_lots ?? []);
        if (data.missing_serial_lots?.length) setErpDialog({ kind: 'missing' });
    }

    function checkTransfers(ids, checked) {
        setCheckedIds(checked ? [...new Set([...selected, ...ids])] : selected.filter((id) => !ids.includes(id)));
    }

    async function batchReceive(all) {
        if (signing || !(all ? signable : selected).length) return;
        setSigning(true);
        setSignError('');
        setNotice('');
        try {
            const { data } = await api(`${vouchers}/${voucher.id}/batch-receive`, {
                method: 'POST', body: all ? { mode: 'all' } : { transfer_ids: selected },
            });
            const { signed_count: count, skipped = [] } = data.batch_result;
            const reasons = [...new Set(skipped.map((row) => row.reason))].join('、');
            saved(`已足量签收 ${count} 个批次${skipped.length ? `，跳过 ${skipped.length} 个批次（${reasons}）` : ''}`, data);
        } catch (failure) {
            setSignError(errorText(failure));
            refresh();
        } finally {
            setSigning(false);
        }
    }

    const hasStep = lines.some((line) => line.step_no != null);
    const lineColumns = [
        { key: 'line_no', label: '行号', numeric: true, nowrap: true, render: (line) => {
            const ids = pendingIds(line);
            return <>{materialSign && !closed && <input type="checkbox" className="mes-voucher-screen"
                aria-label={`勾选第 ${line.line_no} 行可签批次`} disabled={signing || !ids.length}
                checked={ids.length > 0 && ids.every((id) => selected.includes(id))}
                ref={(node) => { if (node) node.indeterminate = !node.checked && ids.some((id) => selected.includes(id)); }}
                onChange={(event) => checkTransfers(ids, event.target.checked)} />} {line.line_no}</>;
        } },
        { key: 'material', label: '物料 / 版本', value: (line) => line.material_code, render: (line) => <><strong>{line.material_code} {line.material_name}</strong>
            <br />{line.material_revision ?? '无版本'} <LineSignBadge line={line} />{' '}
            {line.is_consumable || line.supply_mode === 'factory_consumable' ? <Badge tone="neutral">一般件 · 免绑码</Badge>
                : needsSerialCheck(line) ? <Badge tone="teal">核心件 · 需绑 SN</Badge>
                    : line.supply_mode === 'factory_bind' && <Badge tone="info">需工位绑码</Badge>}
        </> },
        { key: 'destination', label: '发料工序 / 工位', value: (line) => destinationSortValue(line, voucher.line),
            render: (line) => <StepDestination line={line} voucherLine={voucher.line} /> },
        { key: 'progress', label: '请领 / 已发 / 已签 / 差异', sortable: false, numeric: true, render: (line) => <div>
            <span>{formatQty(line.qty_requested)} / {formatQty(line.qty_issued)} / {formatQty(line.qty_received)} / </span>
            <span className="whitespace-nowrap"><strong style={Number(line.qty_discrepancy) > 0 ? { color: '#991b1b' } : undefined}>{formatQty(line.qty_discrepancy)}</strong> {line.uom}</span>
            {Number(line.per_unit_qty) > 0 && Number(voucher.work_order?.planned_qty) > 1 && voucher.voucher_type !== 'emergency_reissue' &&
                <div className="mes-muted">单台 {formatQty(line.per_unit_qty)} {line.uom}</div>}
            {(Number(line.qty_written_off) > 0 || Number(line.qty_returned) > 0) &&
                <div>已核销 {formatQty(line.qty_written_off)} · 已退 {formatQty(line.qty_returned)} · 待发 {formatQty(Math.max(0, pendingIssue(line)))}</div>}
            {overIssued(line) > 0 && <div><Badge tone="warning">减量超发 {formatQty(overIssued(line))} {line.uom}（请退料）</Badge></div>}
            <AnimatedProgressBar label="发料进度" value={netIssued(line)} max={Number(line.qty_requested)} />
            <AnimatedProgressBar label="签收进度" value={Number(line.qty_received)} max={Number(line.qty_requested)} />
            {Number(line.qty_discrepancy) > 0 && line.discrepancy_reason && <div className="mes-field__error">
                {line.discrepancy_reason === 'Received quantity is below the issued quantity.' ? '实收数量少于发料数量。' : line.discrepancy_reason}
            </div>}
        </div> },
        { key: 'transfers', label: '实发批次', sortable: false, render: (line) => (line.execution_transfers ?? []).map((row) => (
            <div className="mes-numeric" key={row.id}>
                {materialSign && !closed && line.execution_transfers.length > 1 && !row.signed_at &&
                    <input className="mes-voucher-screen" type="checkbox" aria-label={`勾选批次 ${row.lot}（记录 ${row.id}）`}
                        disabled={signing || !pendingIds(line).includes(row.id)} checked={selected.includes(row.id)}
                        onChange={(event) => checkTransfers([row.id], event.target.checked)} />}
                {row.lot} · {formatQty(row.quantity)}
                {materialSign && !row.signed_at && row.blocked_reason && isOtherIssuer(row, user) &&
                    <div className="mes-muted">{row.blocked_reason}</div>}
                {row.auto_signed && <Badge tone="ok">自动签收</Badge>}
                {row.issued_source === 'erp' && <div className="mes-button-row">
                    <Badge tone="info">ERP 自动同步</Badge>
                    {row.erp_job_no && <span>ERP 任务 {row.erp_job_no}</span>}
                    {row.erp_transaction_id && <span>ERP 流水号 {row.erp_transaction_id}</span>}
                </div>}
            </div>
        )) },
        { key: 'actions', label: '扫码', sortable: false, render: (line) => <div className="mes-button-row">
            {receive && !closed && pendingIssue(line) > 0 &&
                <Button variant="secondary" onClick={() => setScan({ action: 'issue', line })}><ScanLine size={16} aria-hidden="true" />仓库扫码发料</Button>}
            {materialSign && !closed && (line.execution_transfers ?? []).some((row) => !row.signed_at && !row.auto_signed && !isOtherIssuer(row, user))
                && <small className="mes-muted">本人发料不能自签，请由另一位产线人员签收。</small>}
            {materialSign && pendingIds(line).length > 0 &&
                <Button variant="secondary" disabled={signing} onClick={() => setScan({ action: 'receive', line })}>产线扫码核量签收</Button>}
        </div> },
    ];
    const transferColumns = [
        { key: 'reference', label: '原发料凭据', render: (row) => row.reference ?? `#${row.id}` },
        { key: 'lot', label: '批次' },
        { key: 'quantity', label: '原发数量', numeric: true, nowrap: true, render: (row) => formatQty(row.quantity) },
        { key: 'balance', label: tab === 'differences' ? '待核差异' : '净签收数量', sortable: false, numeric: true, nowrap: true,
            render: (row) => formatQty(tab === 'differences' ? transferShortage(row) : transferRemaining(row)) },
        ...(tab === 'returns' ? [{ key: 'returnable_qty', label: '可退数量', numeric: true, nowrap: true,
            render: (row) => row.returnable_qty === undefined ? '—' : formatQty(row.returnable_qty) }] : []),
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            {tab === 'differences' && materialSign && !closed && isOtherIssuer(row, user) &&
                <Button variant="secondary" onClick={() => action('supplement', { transfer: row })}>补签</Button>}
            {tab === 'differences' && receive && !closed && <Button className="whitespace-nowrap" variant="secondary" onClick={() => action('write-off', { transfer: row })}>核销</Button>}
            {tab === 'returns' && receive && <>
                <Button variant="secondary" disabled={returnBlocked(row)} title={returnBlocked(row) ? '该批次暂无可退数量' : undefined} onClick={() => action('return', { transfer: row })}>登记退料</Button>
                {returnBlocked(row) && <small className="mes-muted">已被在制整机投用或占用，请先撤销误绑或完结在制</small>}
            </>}
        </div> },
    ];
    const extraColumns = [
        { key: 'id', label: '申请编号' },
        { key: 'material_id', label: '物料', render: (row) => [row.material_code ?? lines.find((line) => line.material_id === row.material_id)?.material_code, row.material_name].filter(Boolean).join(' ') || '物料信息缺失' },
        { key: 'quantity', label: '申请数量', numeric: true, render: (row) => formatQty(row.quantity) },
        { key: 'reason', label: '原因' },
        { key: 'status', label: '审批', render: (row) => <div className="mes-button-row">
            <Badge tone={row.status === 'approved' ? 'ok' : 'warning'}>{row.status === 'approved' ? '已批准' : '待审批'}</Badge>
            {engineer && !row.engineering_by && <Button variant="secondary" onClick={() => action('approve', { extra: row, side: 'engineering' })}>工艺审批</Button>}
            {quality && !row.quality_by && <Button variant="secondary" onClick={() => action('approve', { extra: row, side: 'quality' })}>质量审批</Button>}
        </div> },
    ];
    const substituteColumns = [
        { key: 'label', label: '批准范围和折算' },
        { key: 'valid_until', label: '有效期', render: (row) => `${row.valid_from} 至 ${row.valid_until ?? '长期'}` },
        { key: 'status', label: '状态', render: (row) => <Badge tone={row.status === 'active' ? 'ok' : 'warning'}>{substituteStatuses[row.status] ?? '状态未知'}</Badge> },
        ...(canReview ? [{ key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            {quality && row.status === 'pending_quality' && <Button variant="secondary" onClick={() => action('quality', { approval: row })}>质量确认</Button>}
            {!row.revoked_at && <Button variant="secondary" onClick={() => action('revoke', { approval: row })}>撤销</Button>}
        </div> }] : []),
    ];
    const workflow = tab === 'extra' ? extras : substitutes;
    const page = tab === 'extra' ? extraPage : subPage;
    const setPage = tab === 'extra' ? setExtraPage : setSubPage;

    function phaseActor(phase) {
        const name = voucher[`${phase}_by_name`] ?? (phase === 'received' ? voucher.signed_by_name : null);
        if (name) return name;
        if (phase === 'issued' && !voucher.issued_by && (voucher.issued_at || transfers.some((t) => t.issued_source === 'erp'))) return 'ERP 自动发料';
        return '—';
    }

    const prepOpen = showPrep && !cancelled && canExportPrep;
    return <Card className={`mes-voucher-document ${prepOpen ? 'mes-print-prep' : 'mes-print-voucher'}`}>
        <div className="mes-form">
            <header className="mes-page-heading mes-page-heading--row">
                <div>
                    <h2 style={{ fontSize: '1.125rem', fontWeight: 700 }}>发料单 <span className="mes-mono break-all">{voucher.voucher_no}</span></h2>
                    <div className="mes-button-row" style={{ marginTop: '.5rem' }}>
                        <Badge tone="teal">{types[voucher.voucher_type] ?? '其他发料单'}</Badge>
                        <Badge tone={voucher.priority === 'urgent' ? 'danger' : 'neutral'}>{voucher.priority === 'urgent' ? '紧急' : '普通'}</Badge>
                        <Status value={voucher.status} />
                    </div>
                </div>
                <div className="mes-button-row mes-voucher-screen">
                    {canBatchSign && <>
                        <Button variant="primary" onClick={() => batchReceive(true)} disabled={signing} title="按实发数量签收全部可签批次">一键整单签收</Button>
                        {selected.length > 0 && <Button variant="secondary" disabled={signing || selected.length > 500}
                            onClick={() => batchReceive(false)}>批量签收已选（{selected.length}）</Button>}
                    </>}
                    {canBatchIssue && <Button variant={canBatchSign ? 'secondary' : 'primary'}
                        onClick={() => setBatchOpen(true)}><ScanLine size={15} aria-hidden="true" />按 N 台套批量发料</Button>}
                    {receive && !closed && <Button variant={canBatchSign || canBatchIssue ? 'secondary' : 'primary'}
                        onClick={() => setErpDialog({ kind: 'sync' })}><RefreshCw size={15} aria-hidden="true" />同步 ERP 已发料</Button>}
                    {!cancelled && canExportPrep ? <VoucherMenu label="打印 / 导出" items={[
                        { text: '打印出库单 (PDF)', icon: Printer, disabled: !anyIssued,
                            title: anyIssued ? '预览或下载整张发料单的出库记录' : '请先完成发料',
                            run: () => onPrint({ ...voucher, last_issued_transfer_ids: undefined }) },
                        { text: '导出 / 打印备料清单', icon: FileText, run: () => setShowPrep('summary') },
                        { text: '按工位打印备料单', icon: ClipboardList, run: () => setShowPrep('by_workstation') },
                        { text: '打印发料单（网页）', icon: Printer, run: () => window.print() },
                    ]} /> : <Button variant="secondary" onClick={() => window.print()}><Printer size={15} aria-hidden="true" />打印发料单（网页）</Button>}
                    {(receive || canCancel) && <VoucherMenu label="更多" items={[
                        receive && batches.length > 0 && { text: 'ERP 同步记录 / 挂错回退', count: activeBatches.length, run: () => showHistory() },
                        receive && !cancelled && { text: '登记 ERP 凭证号（手工）', run: () => action('erp') },
                        receive && { text: '关闭发料单', disabled: closed || !anyIssued, run: () => action('close'),
                            title: closed ? '单据已关闭或取消' : !anyIssued ? '请先完成发料' : undefined },
                        canCancel && { text: '取消发料单', disabled: anyIssued || closed, danger: true, run: () => action('cancel'),
                            title: closed ? '单据已关闭或取消' : anyIssued ? '已有发料记录，不能取消' : undefined },
                    ]} />}
                </div>
            </header>
            {materialSign && <div className="mes-muted mes-voucher-screen">
                {signable.length ? `可签 ${signable.length} 个批次，整单和勾选签收均按实发数量入账。有短缺请先逐批核量。` : '暂无可签收批次。'}
                {selected.length > 500 && '每次最多勾选 500 个批次。'}
            </div>}
            {signError && <InlineAlert tone="danger" title="批量签收未完成">{signError}</InlineAlert>}
            {notice && <div className="mes-voucher-screen"><InlineAlert tone="ok" title={notice}
                actions={lastBatch && receive && <div className="mes-button-row">
                    <Button variant="secondary" onClick={() => showHistory(lastBatch)}>挂错了？一键回退</Button>
                    {missingLots.length > 0 && <Button variant="secondary" onClick={() => setErpDialog({ kind: 'missing' })}>查看缺 SN 批次（{missingLots.length} 批）</Button>}
                </div>} /></div>}
            <div className="mes-button-row">
                <Link to={orderLink(voucher.work_order_id)}>工单 {voucher.work_order?.order_no ?? `#${voucher.work_order_id}`}</Link>
                {voucher.line?.name && <Badge>产线 {voucher.line.name}</Badge>}
                {voucher.warehouse
                    ? <Badge tone="teal">参考仓 {voucher.warehouse.code} · {voucher.warehouse.name}（优先参考，支持跨仓发料）</Badge>
                    : <Badge>不限仓库（全厂原料仓共享）</Badge>}
                {(voucher.bad_part_case || voucher.bad_part_case_id) && <Badge tone="warning">坏件单 {voucher.bad_part_case?.case_no ?? `#${voucher.bad_part_case_id}`}</Badge>}
                <ErpOrderBadges order={voucher.work_order} />
                {sync && <Badge tone={sync[0]}>{sync[1]}</Badge>}
                {voucher.erp_voucher_no && <Badge>ERP 凭证 {voucher.erp_voucher_no}</Badge>}
                {receive && !lastBatch && activeBatches.some((item) => item.can_rollback) &&
                    <Button className="mes-voucher-screen" variant="ghost" onClick={() => showHistory()}>查看 ERP 同步记录与回退</Button>}
            </div>
            {voucher.erp_notes && <p>ERP 备注：{voucher.erp_notes}</p>}
            <div className="mes-button-row mes-numeric">
                {['requested', 'issued', 'received'].map((phase, index) => <Badge key={phase}>
                    {['请领', '发料', '签收'][index]} {phaseActor(phase)} · {dateTime(voucher[`${phase}_at`])}
                </Badge>)}
            </div>
            {voucher.notes && <p>{voucher.notes}</p>}
            {voucher.cancelled_reason && <p>取消原因：{voucher.cancelled_reason}</p>}
            <DataTable label="发料单明细" columns={lineColumns} rows={lines} searchable={false} />
            {voucher.stock_documents?.length > 0 && <div className="mes-button-row">
                <strong>库存单据</strong>{voucher.stock_documents.map((doc) => <Badge key={doc.id}>{doc.document_no}</Badge>)}
            </div>}
            <div className="mes-form mes-voucher-screen">
                <AnimatedTabs id="voucher-actions" tabs={detailTabs} value={tab} onChange={setTab} label="发料单后续业务" />
                <div className="mes-form" role="tabpanel" id={`voucher-actions-panel-${tab}`} aria-labelledby={`voucher-actions-tab-${tab}`}>
                    {(tab === 'differences' || tab === 'returns') && <DataTable
                        columns={transferColumns} rows={transfers.filter((row) => (tab === 'differences' ? transferShortage(row) : transferRemaining(row)) > 0)}
                        searchable={false} label={tab === 'differences' ? '待核差异' : '可登记退料批次'} />}
                    {(tab === 'extra' || tab === 'substitutes') && <>
                        <div className="mes-button-row">
                            {tab === 'extra' && canRequestExtra && !cancelled && (!closed || voucher.work_order?.status === 'IN_PROGRESS') && <Button onClick={() => action('extra')}>申请超领</Button>}
                            {tab === 'substitutes' && engineer && <Button disabled={!hasStep} title={!hasStep ? '没有指定工序的物料行，无法登记替代料' : undefined} onClick={() => action('substitute')}>登记替代料</Button>}
                            {!canReview && (tab === 'substitutes' || !canRequestExtra) && <Badge>只读</Badge>}
                        </div>
                        {workflow.error && <InlineAlert tone="danger" title="无法读取记录">{errorText(workflow.error)}</InlineAlert>}
                        <DataTable columns={tab === 'extra' ? extraColumns : substituteColumns} rows={workflow.data?.data ?? []}
                            label={tab === 'extra' ? '超领申请' : '替代料批准'} searchable={false} loading={workflow.loading && !workflow.data} />
                        {(workflow.data?.meta?.last_page > 1 || page > 1) && <div className="mes-button-row">
                            <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
                            <span className="mes-numeric">第 {page} 页</span>
                            <Button variant="secondary" disabled={page >= (workflow.data?.meta?.last_page ?? page)} onClick={() => setPage(page + 1)}>下一页</Button>
                        </div>}
                    </>}
                </div>
            </div>
        </div>
        {prepOpen && <ErpPrepListModal voucher={voucher} initialMode={showPrep} onClose={() => setShowPrep(null)} />}
        {receive && erpDialog?.kind === 'sync' && <VoucherErpSyncModal voucher={voucher} onClose={() => setErpDialog(null)}
            onManual={() => { setErpDialog(null); action('erp'); }} onSaved={synced} />}
        {receive && erpDialog?.kind === 'history' && <VoucherErpHistoryModal voucher={voucher} initialBatch={erpDialog.batch}
            onClose={() => setErpDialog(null)} refresh={refresh} onSaved={(data) => saved('回退成功，ERP 发料凭据可重新认领', data)} />}
        {receive && erpDialog?.kind === 'missing' && <VoucherMissingSerialModal lots={missingLots} onChange={setMissingLots}
            refresh={refresh} onClose={() => setErpDialog(null)} />}
        <AnimatedDrawer open={batchOpen && canBatchIssue} size="lg" onClose={() => setBatchOpen(false)} title="按台套批量扫码发料">
            {batchOpen && canBatchIssue && <BatchIssueForm voucher={voucher} approvalNames={approvalNames} onSaved={saved} onSupplement={setSupplementLotId} />}
        </AnimatedDrawer>
        <AnimatedDrawer open={Boolean(scan)} size="lg" onClose={() => setScan(null)} title={scan?.action === 'issue' ? '仓库扫码发料' : '产线扫码核量签收'}>
            {scan && <ScanForm entry={scan} voucher={voucher} onSaved={saved} approvalNames={approvalNames} onSupplement={setSupplementLotId} />}
        </AnimatedDrawer>
        <LotSerialSupplementModal open={Boolean(supplementLotId)} lotId={supplementLotId}
            onClose={() => { setSupplementLotId(null); refresh(); }} />
        <AnimatedModal open={Boolean(task)} onClose={() => setTask(null)} title={commands[task?.kind]}>
            {task && <VoucherAction voucher={voucher} task={task} onSaved={saved} />}
        </AnimatedModal>
    </Card>;
}

const queueStyles = `
.mes-voucher-layout { min-width: 0; }
.mes-voucher-layout > .ws-rail { width: 100%; }
.mes-voucher-rail-tools { display: grid; gap: .5rem; padding: 0 .75rem .625rem; border-bottom: 1px solid var(--rd-line); }
.mes-voucher-status { display: flex; flex-wrap: wrap; gap: .3rem; min-width: 0; }
.mes-voucher-status .ws-chip { min-height: 24px; padding: 0 .55rem; font-size: 12px; }
.mes-voucher-search { display: flex; align-items: center; gap: .375rem; min-width: 0; }
.mes-voucher-search .mes-field { flex: 1; min-width: 0; }
.mes-voucher-queue { display: grid; grid-template-columns: minmax(0, 1fr); grid-auto-rows: max-content; align-content: start; gap: .375rem; padding-top: .25rem; }
.mes-voucher-queue .mes-button { width: 100%; min-width: 0; height: auto; min-height: 0; padding: .55rem .65rem; display: grid; grid-template-columns: minmax(0, 1fr); align-content: start; justify-items: start; gap: .25rem; text-align: left; overflow-wrap: anywhere; font-weight: 500; }
.mes-voucher-queue .mes-button--secondary { background: #fff; border-color: var(--rd-line); box-shadow: none; }
.mes-voucher-queue .mes-button--secondary:hover:not(:disabled) { border-color: var(--rd-line-3); background: var(--rd-surface-3); }
.mes-voucher-queue .mes-button--primary { background: var(--rd-brand-50); border-color: var(--rd-brand); color: var(--rd-brand-700); box-shadow: 0 0 0 3px var(--rd-brand-ring); }
.mes-voucher-queue .mes-button > span { color: var(--rd-ink-3); font-size: 12px; }
.mes-voucher-pager { display: flex; align-items: center; justify-content: space-between; gap: .375rem; padding: .5rem .75rem; border-top: 1px solid var(--rd-line); font-size: 12px; }
.mes-voucher-document { min-width: 0; overflow-wrap: anywhere; }
.mes-voucher-menu { position: relative; }
.mes-voucher-menu .ws-menu { position: absolute; top: calc(100% + .3rem); width: max-content; min-width: min(13.5rem, 100vw - 2rem); max-width: calc(100vw - 2rem); }
.mes-erp-candidates { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); gap: .5rem; max-height: 14rem; overflow: auto; padding: .2rem; }
.mes-erp-candidates .mes-button { flex-wrap: wrap; justify-content: flex-start; white-space: normal; overflow-wrap: anywhere; height: auto; padding: .65rem; }
.mes-erp-candidates .mes-button[aria-pressed="true"] { border-color: var(--rd-brand); background: var(--rd-brand-50); color: var(--rd-brand-700); }
.mes-voucher-detail { display: grid; grid-template-columns: minmax(0, 1fr); align-content: start; gap: 1rem; min-height: 35rem; min-width: 0; padding: 1rem 1.25rem 2.5rem; }
.mes-voucher-document .mes-form, .mes-voucher-document .mes-page-heading > *, .mes-voucher-queue .mes-button > * { min-width: 0; max-width: 100%; }
.mes-voucher-queue .mes-button, .mes-voucher-document .break-all { white-space: normal; word-break: break-all; }
.mes-voucher-document table[aria-label="发料单明细"] { width: 100%; table-layout: fixed; min-width: 39rem; }
.mes-voucher-document table[aria-label="发料单明细"] :is(th,td) { padding: .45rem .35rem; font-size: .875rem; white-space: normal; overflow-wrap: anywhere; }
.mes-voucher-document table[aria-label="发料单明细"] th button { white-space: normal; gap: .15rem; }
.mes-voucher-document table[aria-label="发料单明细"] th:first-child { width: 3.7rem; }
.mes-voucher-document table[aria-label="发料单明细"] th:nth-child(2) { width: 22%; }
.mes-voucher-document table[aria-label="发料单明细"] th:nth-child(4) { width: 23%; }
.mes-voucher-document table[aria-label="发料单明细"] th:last-child { width: 8.7rem; }
.mes-voucher-document table[aria-label="发料单明细"] :is(.mes-badge,.mes-button) { white-space: normal; padding-inline: .35rem; max-width: 100%; }
.mes-voucher-document table[aria-label="发料单明细"] .mes-button { width: 100%; font-size: .875rem; gap: .2rem; }
.mes-batch-line { min-width: 0; padding: .85rem; border: 1px solid #d3e0ea; border-radius: .65rem; gap: .6rem; overflow-wrap: anywhere; }
.mes-batch-line label { cursor: pointer; }
.mes-batch-line input[type="checkbox"] { width: 1.1rem; height: 1.1rem; vertical-align: middle; }
.mes-prep-paper { display: none; }
.mes-prep-list { min-width: 0; }
.mes-prep-group { min-width: 0; }
.mes-prep-group header { margin-bottom: .6rem; font-weight: 650; }
.mes-prep-group__sign { display: none; }
.mes-prep-list th, .mes-prep-list td { white-space: nowrap; padding-inline: .6rem; }
.mes-prep-list .mes-prep-wrap { white-space: normal; min-width: 10rem; max-width: 18rem; overflow-wrap: anywhere; }
.mes-prep-list .mes-prep-lots { display: grid; gap: .375rem; min-width: 18rem; max-width: 28rem; white-space: normal; }
.mes-prep-lot {
    display: grid;
    gap: .25rem;
    padding: .35rem .5rem;
    border: 1px solid var(--rd-line);
    border-radius: 8px;
    background: var(--rd-surface-2);
}
.mes-prep-lot__row { display: flex; align-items: baseline; gap: .4rem; min-width: 0; }
.mes-prep-lot__row--loc { padding-top: .2rem; border-top: 1px dashed var(--rd-line); }
.mes-prep-lot__tag {
    flex: none;
    display: inline-flex;
    align-items: center;
    padding: 0 .35rem;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.5;
}
.mes-prep-lot__tag--batch { background: var(--rd-indigo-50); color: var(--rd-indigo-700); }
.mes-prep-lot__tag--loc { background: var(--rd-brand-50); color: var(--rd-brand-700); }
.mes-prep-lot__val, .mes-prep-lot__wh, .mes-prep-lot__bin {
    font-family: var(--rd-mono);
    font-size: 11.5px;
    overflow-wrap: anywhere;
}
.mes-prep-lot__val { flex: 1; min-width: 0; font-weight: 650; color: var(--rd-ink); }
.mes-prep-lot__loc { display: flex; flex-wrap: wrap; align-items: baseline; gap: .2rem .3rem; flex: 1; min-width: 0; }
.mes-prep-lot__wh { color: var(--rd-ink-3); }
.mes-prep-lot__sep { color: var(--rd-ink-4); font-weight: 700; }
.mes-prep-lot__bin { color: var(--rd-ink); font-weight: 600; }
.mes-prep-lot__qty {
    flex: none;
    margin-left: auto;
    padding: .05rem .4rem;
    border-radius: 999px;
    background: var(--rd-brand-100);
    color: var(--rd-brand-700);
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
}
@media (max-width: 1250px) {
    .mes-voucher-layout { grid-template-columns: minmax(0, 1fr); }
    .mes-voucher-layout > .ws-rail { position: static; max-height: 24rem; border-right: 0; border-bottom: 1px solid var(--rd-line); }
}
@media print {
    .mes-vouchers > .ws-topbar, .mes-vouchers > .ws-banners { display: none !important; }
    .mes-vouchers .mes-voucher-detail { padding: 0; }
    .mes-vouchers .mes-voucher-screen, .mes-print-voucher th:last-child, .mes-print-voucher td:last-child { display: none !important; }
    .mes-vouchers .mes-voucher-layout { display: block; }
    .mes-voucher-detail { min-height: 0; }
    .mes-vouchers .mes-voucher-document { border: 0; padding: 0; }
    .mes-print-voucher tr { break-inside: avoid; }
    html:has(.mes-overlay[open]):has(.mes-print-prep), html:has(.mes-print-prep) { overflow: visible !important; height: auto !important; }
    .mes-print-prep { break-inside: auto; }
    .mes-print-prep > .mes-form { display: none; }
    .mes-prep-paper, .mes-prep-list { display: block; }
    .mes-prep-list table { table-layout: fixed; }
    .mes-prep-list tr { break-inside: avoid; }
    .mes-prep-list th, .mes-prep-list td { white-space: normal; padding: 2pt; font-size: 8pt; height: auto; }
    .mes-prep-list .mes-prep-wrap { min-width: 0; }
    .mes-prep-list .mes-prep-lots { min-width: 0; max-width: none; gap: 3pt; }
    .mes-prep-lot { background: transparent; border: 0; border-bottom: .5pt dashed #cbd5e1; border-radius: 0; padding: 2pt 0; gap: 1.5pt; break-inside: avoid; }
    .mes-prep-lot:last-child { border-bottom: 0; }
    .mes-prep-lot__row { gap: 3pt; }
    .mes-prep-lot__row--loc { padding-top: 1pt; border-top: 0; }
    .mes-prep-lot__tag { font-size: 7pt; padding: 0 2pt; border: .5pt solid #94a3b8; background: transparent; color: #334155; }
    .mes-prep-lot__val, .mes-prep-lot__wh, .mes-prep-lot__bin { font-size: 7.5pt; }
    .mes-prep-lot__qty { font-size: 7.5pt; padding: 0 3pt; border: .5pt solid #475569; background: transparent; color: #0f172a; }
    .mes-prep-group { break-inside: avoid; margin-top: 12pt; }
    .mes-prep-group header { break-after: avoid; }
    .mes-prep-group .mes-badge { font-size: 8pt; padding: 0; white-space: normal; }
    .mes-prep-group__sign { display: block; white-space: pre-wrap; margin-block: 14pt; break-before: avoid; }
}
`;

export default function MaterialVouchersPage() {
    const { can } = useAuth();
    const canRequest = can('view work orders') && (can('execution.operate') || can('execution.material_sign'));
    const [params, setParams] = useSearchParams();
    const activeLink = params.get('voucher') ?? '';
    const workOrderId = params.get('work_order_id') ?? '';
    const voucherNumber = /^ISS-[A-Z0-9-]+$/i.test(activeLink) ? activeLink : '';
    const [filter, setFilter] = useState('all');
    const [input, setInput] = useState('');
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [create, setCreate] = useState(false);
    const [created, setCreated] = useState('');
    const [initialId, setInitialId] = useState('');
    const [localDetail, setLocalDetail] = useState(null);
    const [printVoucher, setPrintVoucher] = useState(null);
    const list = usePolledResource(({ signal }) => api(`${vouchers}?${new URLSearchParams({
        page, ...(query && { q: query }), ...(workOrderId && { work_order_id: workOrderId }),
        ...(filter === 'urgent' ? { priority: 'urgent' } : filter !== 'all' ? { status: filter } : {}),
    })}`, { signal }), { deps: [filter, query, workOrderId, page], intervalMs: 20_000 });
    const lookup = usePolledResource(({ signal }) => api(`${vouchers}?${new URLSearchParams({ voucher_no: voucherNumber })}`, { signal }), {
        deps: [voucherNumber], intervalMs: 0, enabled: Boolean(voucherNumber),
    });
    const rows = list.data?.data?.vouchers ?? [];
    // Keep an automatic selection across polls only while it belongs to this queue.
    const queueId = rows.find((row) => row.id === initialId)?.id ?? rows[0]?.id;
    const selectedId = !activeLink ? queueId : /^[1-9]\d*$/.test(activeLink) ? activeLink
        : lookup.data?.data?.vouchers?.find((row) => row.voucher_no === voucherNumber)?.id;
    const detail = usePolledResource(({ signal }) => api(`${vouchers}/${encodeURIComponent(selectedId)}`, { signal }), {
        enabled: Boolean(selectedId), deps: [String(selectedId ?? '')], intervalMs: 20_000,
    });
    const shown = String(localDetail?.id) === String(selectedId) ? localDetail : detail.data?.data;
    useEffect(() => {
        setInitialId('');
    }, [workOrderId]);
    useEffect(() => {
        if (!activeLink && !list.loading) setInitialId(queueId ?? '');
    }, [activeLink, list.loading, queueId]);
    useEffect(() => {
        if (detail.data?.data) setLocalDetail((current) => current?.id === detail.data.data.id ? null : current);
    }, [detail.data]);
    const counts = list.data?.data?.counts;
    const queueTabs = statuses.map(([value, label]) => ({
        value, label, count: counts ? value === 'all'
            ? statuses.slice(2).filter(([key]) => key !== 'cancelled').reduce((total, [key]) => total + Number(counts[key] ?? 0), 0)
            : counts[value] ?? 0 : '—',
    }));
    const navigate = useNavigate();
    const menu = useContextMenu();
    const selectedIndex = rows.findIndex((row) => String(row.id) === String(selectedId));
    const lastPage = list.data?.meta?.last_page;

    function select(id) {
        setParams((previous) => {
            const next = new URLSearchParams(previous);
            next.set('voucher', String(id));
            return next;
        }, { replace: true });
    }

    function step(offset) {
        const next = rows[selectedIndex < 0 ? 0 : selectedIndex + offset];
        if (next) select(next.id);
    }

    function resetQueue({ clearWorkOrder = false } = {}) {
        setPage(1);
        setInitialId('');
        setLocalDetail(null);
        if (!params.has('voucher') && !clearWorkOrder) return;
        const next = new URLSearchParams(params);
        next.delete('voucher');
        if (clearWorkOrder) next.delete('work_order_id');
        setParams(next, { replace: true });
    }

    function changeFilter(value) {
        setFilter(value);
        resetQueue();
    }

    useWorkbenchCommands([
        canRequest && { id: 'voucher:create', group: '领退料单', title: '生产发起领料单', icon: Plus, shortcut: 'n', run: () => setCreate(true) },
        { id: 'voucher:refresh', group: '领退料单', title: '刷新发料队列', icon: RefreshCw, shortcut: 'r', run: () => { list.refresh(); if (selectedId) detail.refresh(); } },
        { id: 'voucher:next', group: '领退料单', title: '下一张发料单', icon: ArrowDown, shortcut: 'j', disabled: selectedIndex >= rows.length - 1, run: () => step(1) },
        { id: 'voucher:prev', group: '领退料单', title: '上一张发料单', icon: ArrowUp, shortcut: 'k', disabled: selectedIndex <= 0, run: () => step(-1) },
        shown && { id: 'voucher:print', group: '领退料单', title: '打印发料单', icon: Printer, shortcut: 'p', run: () => window.print() },
        ...statuses.map(([value, label]) => ({
            id: `voucher:filter:${value}`, group: '领退料单 · 队列状态', title: `只看「${label}」`, icon: ClipboardList,
            hint: value === filter ? '当前筛选' : undefined, run: () => changeFilter(value),
        })),
    ]);

    function queueMenu(row) {
        return [
            { label: row.voucher_no },
            { t: '打开发料单', Icon: FileText, disabled: String(selectedId) === String(row.id), onClick: () => select(row.id) },
            row.work_order_id && { t: `查看工单 ${row.work_order?.order_no ?? `#${row.work_order_id}`}`, Icon: ExternalLink, onClick: () => navigate(orderLink(row.work_order_id)) },
        ].filter(Boolean);
    }

    const total = list.data?.meta?.total ?? rows.length;

    return <Workbench
        className="mes-vouchers"
        icon={PackageMinus}
        tone="sky"
        title="领退料单"
        subtitle={workOrderId ? `工单 #${workOrderId} 的发料单 · 共 ${total} 张` : `仓库发料、产线签收、退料与超领 · 共 ${total} 张`}
        layout="flush"
        live={list.error ? { state: 'error', label: '队列读取失败' }
            : list.loading || detail.loading ? { state: 'busy', label: '正在同步…' } : { state: 'ok', label: '每 20 秒同步' }}
        actions={canRequest && <Button onClick={() => setCreate(true)} title="生产发起领料单（N）"><Plus size={15} aria-hidden="true" />生产发起领料单</Button>}
        banners={created && <div className="mes-voucher-screen"><InlineAlert tone="ok" title={`已创建领料单 ${created}`} /></div>}
    >
        <style>{queueStyles}</style>
        <div className="ws-split mes-voucher-layout">
            <aside className="ws-rail mes-voucher-screen" aria-label="发料队列">
                <div className="ws-rail-h">
                    <h2>发料队列</h2>
                    <p className="mes-numeric">{list.loading && !list.data ? '正在读取…' : `本页 ${rows.length} 张 · 共 ${total} 张`}</p>
                </div>
                <div className="mes-voucher-rail-tools">
                    <form className="mes-voucher-search" role="search" aria-label="查询发料单" onSubmit={(event) => {
                        event.preventDefault();
                        if (query === input.trim() && page === 1) list.refresh();
                        setQuery(input.trim());
                        resetQueue();
                    }}>
                        <Input aria-label="搜索发料单" placeholder="单号、工单、物料或 ERP 项目/任务号" value={input} maxLength={120} onChange={(event) => setInput(event.target.value)} />
                        <Button type="submit" variant="secondary" title="查询"><Search size={14} aria-hidden="true" />查询</Button>
                    </form>
                    <div className="mes-voucher-status" role="group" aria-label="发料单队列状态">
                        {queueTabs.map((item) => <button key={item.value} type="button" className="ws-chip" aria-pressed={filter === item.value}
                            onClick={() => changeFilter(item.value)}>{item.label} <span className="mes-count mes-numeric">{item.count}</span></button>)}
                    </div>
                    {workOrderId && <div className="mes-button-row">
                        <Badge tone="info">工单 #{workOrderId}</Badge>
                        <Button variant="ghost" onClick={() => resetQueue({ clearWorkOrder: true })}>
                            <X size={14} aria-hidden="true" />清除工单筛选
                        </Button>
                    </div>}
                </div>
                <div className="ws-rail-list">
                    {list.error && <InlineAlert tone="danger" title="队列读取失败" actions={<Button variant="secondary" onClick={list.refresh}>重试</Button>}>
                        {errorText(list.error)}
                    </InlineAlert>}
                    <div className="mes-voucher-queue" aria-busy={list.loading && !list.data}>
                        {rows.map((row) => <Button variant={String(selectedId) === String(row.id) ? 'primary' : 'secondary'} key={row.id} onClick={() => select(row.id)}
                            aria-current={String(selectedId) === String(row.id) ? 'true' : undefined}
                            title="右键或 Shift+F10 打开操作菜单"
                            onContextMenu={(event) => menu.open(event, queueMenu(row))} onKeyDown={menu.keyboard(queueMenu(row))}>
                            <strong className="mes-mono break-all">{row.voucher_no}</strong>
                            <span>{row.work_order?.order_no ?? '—'} · {types[row.voucher_type]}</span>
                            <span className="mes-button-row"><Status value={row.status} />{row.priority === 'urgent' && <Badge tone="danger">紧急</Badge>}</span>
                        </Button>)}
                        {list.loading && !list.data && <p role="status">正在读取队列…</p>}
                        {!list.loading && !rows.length && <EmptyState title="当前队列无单据"
                            description={query || filter !== 'all' || workOrderId ? '切换队列状态或清空查询条件后再试。' : canRequest ? '可生产发起领料单，或等待工单下达自动生成。' : '工单下达后会自动生成发料单。'} />}
                    </div>
                </div>
                {(lastPage > 1 || page > 1) && <div className="mes-voucher-pager mes-numeric">
                    <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
                    <span>{page} / {lastPage ?? '—'}</span>
                    <Button variant="secondary" disabled={page >= (lastPage ?? page)} onClick={() => setPage(page + 1)}>下一页</Button>
                </div>}
            </aside>
            <div className="mes-voucher-detail">
                {(detail.error || lookup.error) && <InlineAlert tone="danger" title="无法读取发料单">{errorText(detail.error ?? lookup.error)}</InlineAlert>}
                {shown ? <VoucherDetail key={shown.id} voucher={shown} onUpdated={setLocalDetail} onPrint={setPrintVoucher} refresh={async () => {
                    await Promise.all([detail.refresh(), list.refresh()]);
                }} /> : <Card><EmptyState title={detail.loading || lookup.loading || (list.loading && !selectedId) ? '正在读取发料单…'
                    : activeLink ? '未找到指定发料单' : '选择一张发料单'}
                    description={activeLink && !detail.loading && !lookup.loading ? '单号可能已变更，或不在当前账号可见范围内；可在左侧队列中查找。' : undefined} /></Card>}
            </div>
        </div>
        <ContextMenu {...menu.props} />
        {printVoucher && <OutboundPrintPromptModal voucher={printVoucher} onClose={() => setPrintVoucher(null)} />}
        <AnimatedModal open={create && canRequest} size="lg" title="生产发起领料单" onClose={() => setCreate(false)}>
            {create && canRequest && <ProductionRequest onCreated={(data) => {
                setCreate(false);
                setCreated(data.voucher_no);
                setLocalDetail(data);
                setFilter('all');
                setPage(1);
                select(data.id);
                list.refresh();
            }} />}
        </AnimatedModal>
    </Workbench>;
}
