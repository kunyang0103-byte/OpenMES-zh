import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    CheckCircle2, ChevronDown, ChevronRight, CircleSlash, ClipboardCheck, ClipboardList, Eraser, FileBadge, FileCheck2, History, Lock,
    PackageCheck, Printer, RefreshCw, ScanLine, Search, Truck,
} from 'lucide-react';
import { motion } from 'motion/react';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { appPath, localPath, storageKey } from '../../lib/appPath.js';
import { intakeModeLabel } from '../../lib/intakeMode.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedModal, AnimatedTabs, ScanFeedbackBanner } from '../../components/MotionPrimitives.jsx';
import Workbench, { useViewShortcuts, WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';

const warehouse = `${MES_API}/warehouse`;
const receiving = `${warehouse}/receiving`;
const opening = `${warehouse}/opening-stock`;
const LAST_BIN_STORAGE_KEY = storageKey('mes.receiving.lastLocation');

const topTabs = [
    { value: 'intake', label: '扫码收货', icon: ScanLine },
    { value: 'receipts', label: '收货与入库台账', icon: ClipboardList },
    { value: 'opening', label: '期初库存登记', icon: PackageCheck },
];
const receiptTabs = [
    { value: 'all', label: '全部' },
    { value: 'pending_putaway', label: '待上架' },
    { value: 'pending_iqc', label: '待 IQC' },
    { value: 'held', label: '待处理' },
    { value: 'put_away', label: '已上架入库' },
];
const rangeOptions = [
    { value: 'today', label: '今日' },
    { value: '7d', label: '近 7 天' },
    { value: '30d', label: '近 30 天' },
    { value: 'all', label: '全部历史' },
];
const holdLabels = {
    unmatched: '未匹配采购行',
    electronic_mismatch: '电子送货明细不符',
    purchase_unavailable: '采购行不可收',
    short: '实收短缺',
    over: '实收超量',
    no_arrival: '未到货',
    certificate_pending: '待补证书',
    standard_pending: '待发布收货标准',
    approvals_pending: '让步接收待审批',
    release_pending: '待质量放行',
    quality_decision_pending: '待质量判定',
    quarantine: '已隔离',
    reject: '已拒收',
    return_to_supplier: '退回供应商',
    scrap: '已报废',
    rework: '待返工',
};
const openingStates = { pending: '待确认', frozen: '冻结', cleared: '已放行' };
const initialHeader = { supplier_code: '', delivery_no: '', delivery_date: '' };
const emptyRow = {
    delivery_line_no: '', order_no: '', purchase_line_no: '', organization_code: '', material_code: '',
    material_revision: '', expected_qty: '', received_qty: '', supplier_lots: [],
};
const rowKeys = Object.keys(emptyRow);
const errorText = (error) => Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;
const qty = (value) => value == null || value === '' ? '—' : Number(value).toFixed(3);
const dateTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const formStrip = { alignItems: 'end' };
const grid = { display: 'grid', gap: '.75rem', gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 13rem), 1fr))' };
const splitSerials = (text) => text.split(/[\r\n,，]+/).map((item) => item.trim()).filter(Boolean);

function readStoredBin() {
    try {
        return sessionStorage.getItem(LAST_BIN_STORAGE_KEY) ?? '';
    } catch {
        return '';
    }
}

function writeStoredBin(code) {
    try {
        if (code) sessionStorage.setItem(LAST_BIN_STORAGE_KEY, code);
        else sessionStorage.removeItem(LAST_BIN_STORAGE_KEY);
    } catch {
        // Ignore storage errors in restricted environments.
    }
}

function buildAutoDeliveryNo(orderNo) {
    const now = new Date();
    const pad = (value) => String(value).padStart(2, '0');
    const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;
    const cleanOrder = String(orderNo || 'RCV').trim().replace(/[^A-Za-z0-9._-]+/g, '-').replace(/^-+|-+$/g, '') || 'RCV';
    // Distinct drafts (including two desks on the same PO) can share a second.
    return `PO-${cleanOrder.slice(0, 48)}-${stamp}-${newOperationId().slice(-12)}`;
}

function receiptStatusTone(row) {
    if (row.status === 'put_away') return 'ok';
    if (row.status === 'pending_putaway') return 'teal';
    if (row.status === 'pending_iqc') return 'info';
    return 'warning';
}

function receiptStatusLabel(row) {
    if (row.status === 'put_away') return '已上架入库';
    if (row.status === 'pending_putaway') return '待上架';
    if (row.status === 'pending_iqc') return '待 IQC';
    return holdLabels[row.receiving_state] ?? holdLabels[row.intake_hold] ?? '待处理';
}

function ReceiptIntakeMode({ receipt }) {
    if (receipt.intake_mode === undefined && receipt.material?.default_intake_mode === undefined) return null;
    const awaitingMatch = !receipt.purchase_line_id || ['short', 'over', 'no_arrival', 'purchase_unavailable'].includes(receipt.intake_hold);
    const effective = receipt.intake_mode == null && awaitingMatch ? '待确认' : intakeModeLabel(receipt.intake_mode);
    return <div className="mes-muted text-sm">
        {receipt.material?.default_intake_mode !== undefined && <>物料默认质检 {intakeModeLabel(receipt.material.default_intake_mode)} · </>}
        本行生效 {effective}
    </div>;
}

function stageData(row) {
    const clean = Object.fromEntries(rowKeys.map((key) => [key, row[key] ?? emptyRow[key]]));
    return {
        ...clean,
        delivery_line_no: String(clean.delivery_line_no).trim(),
        received_qty: clean.received_qty === '' ? clean.expected_qty : clean.received_qty,
    };
}

function buildChecklistRowFromPo(item, index) {
    const remaining = Number(item.remaining_qty ?? 0);
    const receivable = Boolean(item.receivable) && remaining > 0;
    return {
        ...emptyRow,
        key: `po-${item.id ?? `${item.order_no}-${item.line_no}-${index}`}`,
        source: 'po',
        purchase_line_id: item.id ?? null,
        delivery_line_no: String(item.line_no ?? index + 1),
        order_no: item.order_no ?? '',
        purchase_line_no: String(item.line_no ?? ''),
        organization_code: item.organization_code ?? '',
        material_code: item.material?.code ?? '',
        material_name: item.material?.name ?? '',
        default_intake_mode: item.material?.default_intake_mode,
        unit_of_measure: item.material?.unit_of_measure ?? '',
        material_revision: item.revision ?? '',
        project_no: item.project_no ?? '',
        ordered_qty: item.ordered_qty ?? '',
        remaining_qty: item.remaining_qty ?? '',
        expected_qty: receivable ? String(item.remaining_qty) : '',
        received_qty: '',
        receivable,
        checked: false,
        expanded: false,
    };
}

function buildChecklistRowFromDelivery(item, index) {
    const expected = item.expected_qty != null ? String(item.expected_qty) : '';
    return {
        ...emptyRow,
        key: `del-${item.delivery_line_no ?? index}-${index}`,
        source: 'delivery',
        purchase_line_id: null,
        delivery_line_no: String(item.delivery_line_no ?? index + 1),
        order_no: item.order_no ?? '',
        purchase_line_no: item.purchase_line_no != null ? String(item.purchase_line_no) : '',
        organization_code: item.organization_code ?? '',
        material_code: item.material_code ?? item.material?.code ?? '',
        material_name: item.material_name ?? item.material?.name ?? '',
        default_intake_mode: item.material?.default_intake_mode,
        unit_of_measure: item.unit_of_measure ?? item.material?.unit_of_measure ?? '',
        material_revision: item.material_revision ?? '',
        project_no: item.project_no ?? '',
        ordered_qty: expected,
        remaining_qty: expected,
        expected_qty: expected,
        received_qty: '',
        receivable: true,
        checked: false,
        supplier_lots: Array.isArray(item.supplier_lots) ? item.supplier_lots : [],
        expanded: false,
    };
}

function Pager({ page, meta, onChange }) {
    if (!(meta?.last_page > 1 || page > 1)) return null;
    return <div className="mes-button-row mes-numeric">
        <Button variant="secondary" disabled={page <= 1} onClick={() => onChange(page - 1)}>上一页</Button>
        <span>{page} / {meta?.last_page ?? '—'} 页{meta && ` · 共 ${meta.total} 条`}</span>
        <Button variant="secondary" disabled={page >= (meta?.last_page ?? page)} onClick={() => onChange(page + 1)}>下一页</Button>
    </div>;
}

function RowFields({ row, onChange }) {
    const fields = [
        ['delivery_line_no', '送货行号', 40, true], ['order_no', '采购单号', 80, true],
        ['purchase_line_no', '采购行号', 40], ['organization_code', '采购组织', 40],
        ['material_code', '物料编码', 100, true], ['material_revision', '物料版本', 80],
    ];
    return <>
        <div style={grid}>
            {fields.map(([field, label, limit, required]) => <Input key={field} label={label} required={required} maxLength={limit}
                value={row[field] ?? ''} onChange={(event) => onChange({ ...row, [field]: event.target.value })} />)}
            <Input label="送货数量" type="number" min=".001" step=".001" required value={row.expected_qty ?? ''}
                onChange={(event) => onChange({ ...row, expected_qty: event.target.value })} />
            <Input label="实收数量" type="number" min="0" step=".001" required value={row.received_qty ?? ''}
                onChange={(event) => onChange({ ...row, received_qty: event.target.value })} />
        </div>
        {(row.supplier_lots ?? []).map((lot, index) => <div key={index} className="mes-button-row" style={formStrip}>
            <Input label={`供应商批号 ${index + 1}`} maxLength={100} required value={lot?.reference ?? ''} onChange={(event) => {
                onChange({ ...row, supplier_lots: row.supplier_lots.map((item, i) => i === index ? { ...item, reference: event.target.value } : item) });
            }} />
            <Input label={`批次数量 ${index + 1}`} type="number" min=".001" step=".001" required value={lot?.quantity ?? ''} onChange={(event) => {
                onChange({ ...row, supplier_lots: row.supplier_lots.map((item, i) => i === index ? { ...item, quantity: event.target.value } : item) });
            }} />
            <Button type="button" variant="ghost" onClick={() => onChange({ ...row, supplier_lots: row.supplier_lots.filter((_, i) => i !== index) })}>移除批次</Button>
        </div>)}
        <Button type="button" variant="secondary" disabled={(row.supplier_lots ?? []).length >= 100}
            onClick={() => onChange({ ...row, supplier_lots: [...(row.supplier_lots ?? []), { reference: '', quantity: '' }] })}>添加供应商批次</Button>
    </>;
}

const receiptActions = {
    review: '采购匹配核对',
    close: '短关采购行',
    certificate: '登记证书',
    'refresh-standard': '刷新收货标准',
    standard: '发布收货标准',
    'put-away': '扫码上架',
};

function ReceiptAction({ action, receipt, initialBins = [], onSaved }) {
    const [note, setNote] = useState('');
    const [lineId, setLineId] = useState('');
    const [mode, setMode] = useState('ordinary');
    const canApply = receipt.intake_hold === 'standard_pending';
    const [applyNow, setApplyNow] = useState(canApply);
    const [lot, setLot] = useState('');
    const [bin, setBin] = useState('');
    const [serialInput, setSerialInput] = useState({});
    const [serialFallback, setSerialFallback] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const row = receipt.row ?? {};
    const poLines = usePolledResource(({ signal }) => api(`${receiving}/purchase-lines?${new URLSearchParams({
        supplier_code: receipt.supplier_code, order_no: row.order_no, per_page: 100,
    })}`, { signal }), { intervalMs: 0, enabled: action === 'review' && Boolean(row.order_no) });
    const eligible = (poLines.data?.data ?? []).filter((item) => item.receivable && (!row.material_code || item.material?.code === row.material_code));
    const matchId = lineId || (eligible.length === 1 && !(poLines.data?.meta?.last_page > 1) ? eligible[0].id : '');
    const tracking = receipt.material?.tracking_type;
    const serialized = tracking ? tracking === 'serial' : serialFallback;
    const multiple = (row.supplier_lots?.length ?? 0) > 1;
    const batches = receipt.putaway_batches ?? [];
    const groups = batches.map((_, index) => splitSerials(serialInput[index] ?? ''));
    const binsList = useMemo(() => initialBins.filter((item) => !item.is_quarantine), [initialBins]);
    const lotMatches = lot.trim() === receipt.lot_code;
    const binMatches = binsList.some((item) => item.code === bin.trim());

    useEffect(() => {
        if (action !== 'put-away' || bin || !binsList.length) return;
        const stored = readStoredBin();
        if (stored && binsList.some((item) => item.code === stored)) {
            setBin(stored);
        }
    }, [action, bin, binsList]);

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        setError('');
        let body = {};
        let path = `${receiving}/receipts/${receipt.id}/${action}`;
        if (action === 'review') {
            if (!note.trim() || (!matchId && eligible.length > 1 && receipt.intake_hold !== 'short')) {
                setError('请选择匹配的采购行并填写核对说明。');
                return;
            }
            body = { purchase_review_note: note.trim(), ...(matchId && { purchase_line_id: Number(matchId) }) };
        } else if (action === 'close') {
            if (!note.trim()) { setError('请填写短关原因。'); return; }
            path = `${receiving}/purchase-lines/${receipt.purchase_line_id}/close`;
            body = { close_reason: note.trim() };
        } else if (action === 'certificate') {
            body = { certificate_ref: note.trim() };
        } else if (action === 'standard') {
            path = `${receiving}/purchase-lines/${receipt.purchase_line_id}/standard`;
            body = {
                mode,
                certificate_name: note.trim() || null,
                ...(canApply && applyNow && { receipt_id: receipt.id }),
            };
        } else if (action === 'put-away') {
            if (!lotMatches || !binMatches) {
                setError(!lotMatches ? '批次条码与该收货行不一致。' : '请扫描或选择有效的原料库位。');
                return;
            }
            const all = groups.flat();
            if (serialized && (!groups.length || groups.some((group, index) => group.length !== Number(batches[index].quantity))
                || new Set(all).size !== all.length || all.some((item) => item.length > 100))) {
                setError('每批零件序列号须与放行数量相等，全部序列号须唯一。');
                return;
            }
            body = {
                lot_code: lot.trim(),
                location_code: bin.trim(),
                ...(serialized ? multiple ? { serials_by_lot: groups } : { serials: groups[0] } : {}),
            };
        }
        setBusy(true);
        try {
            const result = await api(path, { method: 'POST', body });
            if (action === 'put-away') {
                writeStoredBin(bin.trim());
            }
            onSaved(action === 'standard'
                ? (canApply && applyNow && result.data?.applied && result.data?.receipt?.intake_hold !== 'standard_pending'
                    ? '收货标准已发布并应用到当前收货行。' : '收货标准已发布，当前收货行状态未变。')
                : `${receiptActions[action]}已完成`);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={save}>
        <p>{receipt.delivery_no} / {receipt.delivery_line_no} · {row.material_code ?? receipt.material?.code ?? '收货明细'}{receipt.material?.name ? `（${receipt.material.name}）` : ''}</p>
        <ReceiptIntakeMode receipt={receipt} />
        {action === 'review' && <>
            {poLines.error && <InlineAlert tone="danger" title="无法查询采购行">{errorText(poLines.error)}</InlineAlert>}
            {eligible.length > 0 && receipt.intake_hold !== 'short' && <Select label="匹配采购行" value={matchId}
                required={eligible.length > 1} onChange={(event) => setLineId(event.target.value)}>
                <option value="">选择采购行</option>
                {eligible.map((line) => <option key={line.id} value={line.id}>{line.order_no} / {line.line_no} · {line.material?.code} · 余量 {line.remaining_qty}</option>)}
            </Select>}
            <Input label="采购核对说明" maxLength={500} required value={note} onChange={(event) => setNote(event.target.value)} />
        </>}
        {action === 'close' && <>
            <InlineAlert tone="warning">将关闭采购单 {row.order_no} 第 {row.purchase_line_no} 行的全部剩余数量，后续不能再收货。已登记的收货记录将保留。</InlineAlert>
            <Input label="短关原因" required maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} />
        </>}
        {action === 'certificate' && <Input label={receipt.certificate_name ? `${receipt.certificate_name}编号或出处` : '证书编号或出处'} required
            maxLength={150} value={note} onChange={(event) => setNote(event.target.value)} />}
        {action === 'standard' && <>
            <Select label="收货标准" value={mode} onChange={(event) => setMode(event.target.value)}>
                <option value="ordinary">普通免检</option><option value="iqc">IQC</option>
            </Select>
            <Input label="必查证书名称（选填）" value={note} maxLength={120} onChange={(event) => setNote(event.target.value)} />
            {canApply ? <label><input type="checkbox" checked={applyNow} onChange={(event) => setApplyNow(event.target.checked)} /> 保存并立即应用到当前收货行</label>
                : <p className="mes-muted">本次发布仅用于后续收货，当前收货行不变。</p>}
        </>}
        {action === 'refresh-standard' && <p>按当前发布的标准重新核对这行收货。</p>}
        {action === 'put-away' && <>
            <div className="mes-button-row" style={formStrip}>
                <div style={{ minWidth: 0, flex: '1 1 min(100%, 14rem)' }}>
                    <Input label="扫描上架批次条码" scanner required maxLength={100} value={lot} hint={`应扫 ${receipt.lot_code}`}
                        onChange={(event) => setLot(event.target.value)} />
                </div>
                <Button type="button" variant="secondary" disabled={!receipt.lot_code || busy}
                    onClick={() => { setLot(receipt.lot_code ?? ''); setError(''); }}>填入本行条码</Button>
            </div>
            <Input label="扫描库位条码" scanner required maxLength={100} list="mes-putaway-bins" value={bin}
                placeholder="输入或选择原料库位编码" onChange={(event) => setBin(event.target.value)} />
            <datalist id="mes-putaway-bins">
                {binsList.map((item) => <option key={item.id ?? item.code} value={item.code}>
                    {item.warehouse?.name ? `${item.name} · ${item.warehouse.name}` : item.name}
                </option>)}
            </datalist>
            {!binsList.length && <InlineAlert tone="warning">暂无有效的原料库位，请先在库存查询中维护库位。</InlineAlert>}
            {!tracking && <label><input type="checkbox" checked={serialFallback} onChange={(event) => setSerialFallback(event.target.checked)} /> 此物料按零件序列号管理</label>}
            {serialized && batches.map((batch, index) => <label key={index} className="mes-field">
                <span>{batch.reference ?? '放行批次'} · 扫描 {batch.quantity} 个零件序列号</span>
                <textarea className="mes-input" rows={3} placeholder="每行一个序列号" required value={serialInput[index] ?? ''}
                    onChange={(event) => setSerialInput({ ...serialInput, [index]: event.target.value })} />
            </label>)}
        </>}
        {error && <InlineAlert tone="danger" title="操作失败">{error}</InlineAlert>}
        <Button type="submit" disabled={busy || (action === 'put-away' && !binsList.length) || (action === 'review' && poLines.loading)}>
            {busy ? '处理中…' : '确认'}
        </Button>
    </form>;
}

function availableReceiptActions(row, can) {
    const review = can('receiving.close') && ['unmatched', 'electronic_mismatch', 'purchase_unavailable', 'short', 'over'].includes(row.intake_hold);
    const actions = [
        [review, 'review'],
        [can('receiving.close') && row.purchase_line_id && !row.purchase_line_closed && !review, 'close'],
        [can('inspections.disposition') && row.intake_hold === 'certificate_pending', 'certificate'],
        [can('execution.quality') && row.intake_hold === 'standard_pending', 'refresh-standard'],
        [can('execution.quality') && row.purchase_line_id && !row.put_away_at, 'standard'],
        [can('receiving.receive') && row.can_put_away, 'put-away'],
    ];
    return actions.filter(([visible]) => visible).map(([, action]) => action);
}

function receiptLabelUrl(row, can) {
    if (!can('receiving.receive')) return null;
    const path = localPath(row.label_url ?? '');
    return /^\/operator\/receiving\/[1-9]\d*\/label$/.test(path) ? appPath(path) : null;
}

const receiptActionIcons = {
    review: ClipboardCheck, close: CircleSlash, certificate: FileBadge, 'refresh-standard': RefreshCw, standard: FileCheck2, 'put-away': PackageCheck,
};

function receiptRowActions(row, can, onOpen) {
    const label = receiptLabelUrl(row, can);
    return <div className="mes-button-row">
        {availableReceiptActions(row, can).map((action) => <Button key={action} variant={action === 'put-away' ? 'primary' : 'secondary'}
            style={{ whiteSpace: 'nowrap' }} onClick={() => onOpen({ action, receipt: row })}>{receiptActions[action]}</Button>)}
        {label && <a className="mes-button mes-button--secondary" style={{ whiteSpace: 'nowrap' }} href={label} target="_blank" rel="noopener noreferrer">打印标签</a>}
    </div>;
}

/** Right-click menu mirroring the row buttons of receiptRowActions (same permissions and handlers). */
function receiptRowMenu(row, can, onOpen) {
    const actions = availableReceiptActions(row, can);
    const items = [{ label: `${row.delivery_no} / ${row.delivery_line_no}` }];
    for (const action of actions) {
        items.push({ t: receiptActions[action], Icon: receiptActionIcons[action], onClick: () => onOpen({ action, receipt: row }) });
    }
    const label = receiptLabelUrl(row, can);
    if (label) {
        if (actions.length) items.push('-');
        items.push({ t: '打印标签', Icon: Printer, onClick: () => window.open(label, '_blank', 'noopener,noreferrer') });
    }
    return items.length > 1 ? items : [];
}

function TodayReceiptsCard({ resource, onActionDone, onViewLedger }) {
    const { can } = useAuth();
    const [modal, setModal] = useState(null);
    const [notice, setNotice] = useState('');

    const rows = resource.data?.data ?? [];
    const summary = resource.data?.meta?.today_summary;
    const bins = resource.data?.meta?.bins ?? [];

    const columns = [
        { key: 'time', label: '时间', sortable: false, render: (row) => <span className="mes-numeric">
            {dateTime(row.put_away_at ?? row.received_at)}
            {row.put_away_at && <><br /><span className="mes-muted">收货 {dateTime(row.received_at)}</span></>}
        </span> },
        { key: 'delivery_no', label: '送货单 / 供应商', render: (row) => <>
            <strong>{row.delivery_no} / {row.delivery_line_no}</strong>
            <br /><span className="mes-muted">{row.supplier_code}</span>
        </> },
        { key: 'material', label: '采购单 / 物料', sortable: false, render: (row) => <>
            {row.row?.order_no ?? '—'}{row.project_no ? ` · 项目 ${row.project_no}` : ''}
            <br />{row.row?.material_code ?? row.material?.code ?? '—'}{row.material?.name ? `（${row.material.name}）` : ''}
            <ReceiptIntakeMode receipt={row} />
        </> },
        { key: 'received_qty', label: '实收', numeric: true, nowrap: true, render: (row) => <span className="whitespace-nowrap">{qty(row.received_qty)} {row.material?.unit_of_measure ?? ''}</span> },
        { key: 'status', label: '状态', render: (row) => <Badge tone={receiptStatusTone(row)} className="whitespace-nowrap">{receiptStatusLabel(row)}</Badge> },
        { key: 'location', label: '库位 / 入库单 / 条码', sortable: false, render: (row) => row.location ? <>
            <strong>{row.location.code}</strong>
            <br /><span className="mes-muted mes-numeric">{row.document_no ?? row.stock_document_no ?? row.lot_code}</span>
        </> : <span className="mes-numeric" style={{ fontSize: '.8rem', wordBreak: 'break-all', display: 'inline-block', maxWidth: '12rem' }}>{row.lot_code ?? '—'}</span> },
        { key: 'actions', label: '操作', sortable: false, render: (row) => receiptRowActions(row, can, setModal) },
    ];

    return <Card title="今日收货与入库记录" actions={<div className="mes-button-row">
        {summary && <Badge tone={summary.put_away_lines > 0 ? 'ok' : 'neutral'}>
            今日收货 {summary.received_lines} 行 · 已入库 {summary.put_away_lines} 行{summary.pending_putaway > 0 ? ` · 待上架 ${summary.pending_putaway}` : ''}
        </Badge>}
        <Button type="button" variant="ghost" onClick={resource.refresh}><RefreshCw size={15} aria-hidden="true" />刷新</Button>
        <Button type="button" variant="secondary" onClick={onViewLedger}><History size={15} aria-hidden="true" />查看完整台账</Button>
    </div>}>
        <div className="mes-form">
            {notice && <InlineAlert tone="ok" title={notice} />}
            {resource.error && <InlineAlert tone="danger" title="无法读取今日收货记录">{errorText(resource.error)}</InlineAlert>}
            <DataTable label="今日收货与入库记录" columns={columns} rows={rows} loading={resource.loading && !resource.data} searchable={false}
                rowMenu={(row) => receiptRowMenu(row, can, setModal)}
                emptyTitle="今日尚无收货记录" emptyDescription="扫描采购单号或电子送货单号开始收货，提交后的记录会显示在这里。" />
        </div>
        <AnimatedModal open={Boolean(modal)} title={receiptActions[modal?.action]} onClose={() => setModal(null)}>
            {modal && <ReceiptAction {...modal} initialBins={bins} onSaved={(message) => {
                setModal(null);
                setNotice(message);
                resource.refresh();
                onActionDone();
            }} />}
        </AnimatedModal>
    </Card>;
}

function PurchaseIntake({ version, onIntake, onViewLedger }) {
    const [docQuery, setDocQuery] = useState('');
    const [header, setHeader] = useState(initialHeader);
    const [defaultLocation, setDefaultLocation] = useState(() => readStoredBin());
    const [bins, setBins] = useState([]);
    const [sourceKind, setSourceKind] = useState('none');
    const [sourceOrderNo, setSourceOrderNo] = useState('');
    const [electronicDeliveries, setElectronicDeliveries] = useState([]);
    const [checklistRows, setChecklistRows] = useState([]);
    const [manualRows, setManualRows] = useState([]);
    const [materialScan, setMaterialScan] = useState('');
    const [filteredKeys, setFilteredKeys] = useState(null);
    const [lastMatchedKey, setLastMatchedKey] = useState(null);
    const [showAdvanced, setShowAdvanced] = useState(false);
    const [manualDraft, setManualDraft] = useState(null);
    const [editingManualKey, setEditingManualKey] = useState(null);
    const [undo, setUndo] = useState(null);
    const [busy, setBusy] = useState(false);
    const [lookingUp, setLookingUp] = useState(false);
    const [feedback, setFeedback] = useState(null);
    const [rowErrors, setRowErrors] = useState({});
    const pendingLookup = useRef(null);
    const submitting = useRef(false);
    const autoDelivery = useRef(null);
    const manualHeader = useRef(initialHeader);
    const materialScannerWrapRef = useRef(null);
    const todayResource = usePolledResource(({ signal }) => api(`${receiving}/receipts?${new URLSearchParams({
        range: 'today', status: 'all', per_page: 15,
    })}`, { signal }), { intervalMs: 0, deps: [version] });

    const availableBins = (bins.length ? bins : (todayResource.data?.meta?.bins ?? [])).filter((item) => !item.is_quarantine);
    const selectedChecklist = useMemo(() => checklistRows.filter((row) => row.checked), [checklistRows]);
    const selectedRows = useMemo(() => [...selectedChecklist, ...manualRows], [selectedChecklist, manualRows]);
    const locked = Boolean(manualRows.length || (sourceKind === 'delivery' && selectedChecklist.length > 0));
    const stagingBusy = busy || lookingUp;

    useEffect(() => () => pendingLookup.current?.abort(), []);

    function focusMaterialScanner() {
        setTimeout(() => {
            const input = materialScannerWrapRef.current?.querySelector('input');
            input?.focus();
            input?.select?.();
        }, 0);
    }

    function notify(status, message) {
        setFeedback({ status, message, feedbackId: newOperationId() });
    }

    function changeDocInput(value) {
        pendingLookup.current?.abort();
        pendingLookup.current = null;
        setLookingUp(false);
        setDocQuery(value);
        // Keep explicit filters, but never carry a scanned supplier or delivery into the next lookup.
        if (!manualRows.length) {
            setHeader(manualHeader.current);
            setUndo(null);
        }
        setChecklistRows([]);
        setElectronicDeliveries([]);
        setSourceKind('none');
        setSourceOrderNo('');
        setMaterialScan('');
        setFilteredKeys(null);
        setLastMatchedKey(null);
        setFeedback(null);
        setRowErrors({});
    }

    function setHeaderField(field, value) {
        pendingLookup.current?.abort();
        pendingLookup.current = null;
        setLookingUp(false);
        manualHeader.current = { ...manualHeader.current, [field]: value };
        setHeader((previous) => ({ ...previous, [field]: value }));
        setFeedback(null);
        setRowErrors({});
        setUndo(null);
    }

    function adoptHeader(incoming) {
        const next = {
            supplier_code: String(incoming?.supplier_code ?? header.supplier_code).trim(),
            delivery_no: String(incoming?.delivery_no ?? header.delivery_no).trim(),
            delivery_date: String(incoming?.delivery_date ?? header.delivery_date).slice(0, 10),
        };
        const matches = next.supplier_code === header.supplier_code.trim()
            && next.delivery_no === header.delivery_no.trim()
            && (!next.delivery_date || next.delivery_date === header.delivery_date);
        if (locked && !matches) {
            throw new Error('当前送货单已锁定。请先清空当前明细，再切换送货单。');
        }
        if (!next.supplier_code || !next.delivery_no) {
            throw new Error('送货单缺少供应商编码或送货单号。');
        }
        if (!locked) {
            if (!matches) setUndo(null);
            setHeader(next);
        }
    }

    function nextLineNumber(reserved = new Set([...checklistRows, ...manualRows].map((row) => String(row.delivery_line_no).trim()))) {
        let number = reserved.size + 1;
        while (reserved.has(String(number))) number++;
        reserved.add(String(number));
        return String(number);
    }

    async function runLookup(load) {
        pendingLookup.current?.abort();
        const controller = new AbortController();
        pendingLookup.current = controller;
        setLookingUp(true);
        setFeedback(null);
        setRowErrors({});
        try {
            await load(controller.signal);
        } catch (failure) {
            if (!controller.signal.aborted) notify('error', errorText(failure));
        } finally {
            if (pendingLookup.current === controller) {
                pendingLookup.current = null;
                setLookingUp(false);
            }
        }
    }

    function applyElectronicDelivery(delivery, signal) {
        if (signal?.aborted) return;
        adoptHeader({
            supplier_code: delivery.supplier_code,
            delivery_no: delivery.delivery_no,
            delivery_date: delivery.delivery_date ?? '',
        });
        const rows = (delivery.rows ?? []).map((item, idx) => buildChecklistRowFromDelivery(item, idx));
        setChecklistRows(rows);
        setSourceKind('delivery');
        setSourceOrderNo(delivery.delivery_no);
        setFilteredKeys(null);
        setLastMatchedKey(null);
        setMaterialScan('');
        if (rows.length) {
            notify('success', `已载入电子送货单 ${delivery.delivery_no}（共 ${rows.length} 行待收），请扫物料条码或勾选行。`);
            focusMaterialScanner();
        } else {
            notify('warning', `电子送货单 ${delivery.delivery_no} 的全部明细均已收货。`);
        }
    }

    async function findDelivery(signal, barcode = '') {
        const params = new URLSearchParams();
        if (barcode) params.set('barcode', barcode);
        if (header.supplier_code.trim()) params.set('supplier_code', header.supplier_code.trim());
        if ((!barcode || locked) && header.delivery_no.trim()) params.set('delivery_no', header.delivery_no.trim());
        let response;
        try {
            response = await api(`${receiving}/delivery?${params}`, { signal });
        } catch (err) {
            if (err?.status === 404 && !signal.aborted && err.name !== 'AbortError') return false;
            throw err;
        }
        if (signal.aborted) return false;
        const { data } = response;
        const recorded = new Set((data.recorded ?? []).map(String));
        const available = (data.rows ?? []).filter((row) => !recorded.has(String(row.delivery_line_no)));
        if (available.length) {
            applyElectronicDelivery({
                supplier_code: data.header?.supplier_code ?? header.supplier_code,
                delivery_no: data.header?.delivery_no ?? header.delivery_no,
                delivery_date: data.header?.delivery_date ?? '',
                rows: available,
            }, signal);
            return true;
        }
        if ((data.rows ?? []).length > 0) {
            adoptHeader(data.header);
            setChecklistRows([]);
            setSourceKind('delivery');
            setSourceOrderNo(data.header?.delivery_no ?? barcode);
            notify('warning', `电子送货单 ${data.header?.delivery_no ?? barcode} 已全部完成收货。`);
            return true;
        }
        return false;
    }

    function stageJsonPayload(code) {
        let parsed;
        try {
            parsed = JSON.parse(code);
        } catch {
            throw new Error('扫码内容不是有效的送货 JSON。');
        }
        const scannedRows = parsed?.rows ?? (Array.isArray(parsed) ? parsed : [parsed?.row ?? parsed]);
        if (!Array.isArray(scannedRows) || !scannedRows.length || scannedRows.some((row) => !row?.order_no || !row?.material_code)) {
            throw new Error('扫码明细缺少采购单号或物料编码。');
        }
        if (scannedRows.some(({ supplier_lots: lots }) => lots != null &&
            (!Array.isArray(lots) || lots.length > 100 || lots.some((lot) => !lot || typeof lot.reference !== 'string')))) {
            throw new Error('请检查供应商批次格式，每行最多 100 个批次。');
        }
        const scannedHeader = parsed.header ?? scannedRows[0].header ?? (Array.isArray(parsed) ? scannedRows[0] : parsed);
        if (scannedRows.some((row) => ['supplier_code', 'delivery_no', 'delivery_date'].some((field) => {
            const value = row.header?.[field] ?? row[field];
            const expected = scannedHeader[field] ?? header[field];
            return value && String(value).trim() !== String(expected).trim();
        }))) {
            throw new Error('扫码明细包含不同的送货单，请按单据分别录入。');
        }
        const reserved = new Set([...checklistRows, ...manualRows].map((row) => String(row.delivery_line_no).trim()));
        for (const row of scannedRows) {
            if (row.delivery_line_no == null) continue;
            const number = String(row.delivery_line_no).trim();
            if (!number || reserved.has(number)) throw new Error('送货行号为空或重复，请核对后重新扫码。');
            reserved.add(number);
        }
        adoptHeader(scannedHeader);
        const added = scannedRows.map((item, idx) => ({
            ...emptyRow,
            ...item,
            key: `manual-${newOperationId()}-${idx}`,
            source: 'manual',
            delivery_line_no: String(item.delivery_line_no ?? nextLineNumber(reserved)),
            received_qty: item.received_qty ?? item.expected_qty ?? '',
            supplier_lots: Array.isArray(item.supplier_lots) ? item.supplier_lots : [],
            checked: true,
            expanded: false,
        }));
        setManualRows((previous) => [...previous, ...added]);
        setSourceKind('json');
        setDocQuery('');
        notify('success', `已读取送货 JSON，加入 ${added.length} 行待提交明细。`);
    }

    function lookupDocument(event) {
        event?.preventDefault();
        const code = docQuery.trim();
        if (!code || busy) return;
        return runLookup(async (signal) => {
            if (code.startsWith('{') || code.startsWith('[')) {
                stageJsonPayload(code);
                return;
            }
            const params = new URLSearchParams({ order_no: code, per_page: 100 });
            if (header.supplier_code.trim()) params.set('supplier_code', header.supplier_code.trim());
            const { data, meta } = await api(`${receiving}/purchase-lines?${params}`, { signal });
            if (signal.aborted) return;

            if (Array.isArray(meta?.bins) && meta.bins.length) {
                setBins(meta.bins);
            }

            if ((data ?? []).length > 0) {
                const rows = data.map((item, idx) => buildChecklistRowFromPo(item, idx));
                const deliveries = (meta?.electronic_deliveries ?? []).filter((item) => (item.rows?.length ?? 0) > 0);
                if (!locked && !header.supplier_code.trim()) {
                    const suppliers = [...new Set(data.map((item) => String(item.supplier_code ?? '').trim()).filter(Boolean))];
                    if (suppliers.length === 1) {
                        setHeader((previous) => ({ ...previous, supplier_code: suppliers[0] }));
                    }
                }
                setChecklistRows(rows);
                setElectronicDeliveries(deliveries);
                setSourceKind('po');
                setSourceOrderNo(code);
                setFilteredKeys(null);
                setLastMatchedKey(null);
                setMaterialScan('');

                const receivableRows = rows.filter((row) => row.receivable);
                if (receivableRows.length === 1 && deliveries.length === 0) {
                    const only = receivableRows[0];
                    setChecklistRows((previous) => previous.map((row) => row.key === only.key
                        ? { ...row, checked: true, received_qty: row.received_qty || row.expected_qty }
                        : row));
                    setLastMatchedKey(only.key);
                    notify('success', `已加载采购单 ${code}（1 行待收），默认填入可收数 ${qty(only.expected_qty)}，可直接确认收货。`);
                } else if (receivableRows.length > 0) {
                    focusMaterialScanner();
                } else {
                    notify('warning', `采购单 ${code} 的全部 ${rows.length} 行均已收齐，可在下方「今日收货与入库记录」查看。`);
                }
                return;
            }

            const foundDelivery = await findDelivery(signal, code);
            if (!foundDelivery && !signal.aborted) {
                notify('error', `未找到采购单或电子送货单「${code}」，请核对单号或使用「异常 / 手工录入」。`);
            }
        });
    }

    function scanMaterial(event) {
        event.preventDefault();
        const code = materialScan.trim();
        const activeRows = checklistRows.filter((row) => row.receivable);
        if (!code || !activeRows.length || busy) return;
        const normalized = code.toLowerCase();
        const matched = activeRows.filter((row) => String(row.material_code ?? '').trim().toLowerCase() === normalized);

        if (matched.length === 1) {
            const target = matched[0];
            const nextQty = target.received_qty !== '' ? target.received_qty : (target.expected_qty || target.remaining_qty);
            setChecklistRows((previous) => previous.map((row) => row.key === target.key
                ? { ...row, checked: true, received_qty: nextQty }
                : row));
            setFilteredKeys(null);
            setLastMatchedKey(target.key);
            setMaterialScan('');
            setRowErrors({});
            notify('success', target.checked
                ? `物料 ${target.material_code} 已在待收清单中（实收 ${qty(target.received_qty)}），如需改数请直接在行内调整。`
                : `已核对 ${target.material_code}${target.material_name ? `（${target.material_name}）` : ''}，实收 ${qty(nextQty)}。`);
            focusMaterialScanner();
            return;
        }

        if (matched.length > 1) {
            setFilteredKeys(matched.map((row) => row.key));
            setMaterialScan('');
            notify('warning', `当前共有 ${matched.length} 行相同物料「${code}」，请在下方列表点击对应行勾选。`);
            focusMaterialScanner();
            return;
        }

        notify('error', `物料编码「${code}」不在当前采购单/送货单待收明细中，请核对实物与单据。`);
        focusMaterialScanner();
    }

    function updateChecklistRow(key, updater) {
        setChecklistRows((previous) => previous.map((row) => row.key === key ? updater(row) : row));
        setRowErrors((previous) => {
            if (!previous[key]) return previous;
            const next = { ...previous };
            delete next[key];
            return next;
        });
        setFeedback(null);
    }

    function updateManualRow(key, updater) {
        setManualRows((previous) => previous.map((row) => row.key === key ? updater(row) : row));
        setRowErrors((previous) => {
            if (!previous[key]) return previous;
            const next = { ...previous };
            delete next[key];
            return next;
        });
        setFeedback(null);
    }

    function checkAllRemaining() {
        setChecklistRows((previous) => previous.map((row) => row.receivable ? {
            ...row,
            checked: true,
            received_qty: row.received_qty !== '' ? row.received_qty : (row.expected_qty || row.remaining_qty),
        } : row));
        setFilteredKeys(null);
        setFeedback(null);
    }

    function uncheckAll() {
        setChecklistRows((previous) => previous.map((row) => ({ ...row, checked: false })));
        setLastMatchedKey(null);
        setFeedback(null);
    }

    function saveManualDraft(event) {
        event.preventDefault();
        const staged = stageData(manualDraft);
        const targetKey = editingManualKey ?? `manual-${newOperationId()}`;
        const conflict = [...checklistRows, ...manualRows].some((row) => row.key !== targetKey && String(row.delivery_line_no) === staged.delivery_line_no);
        if (conflict) {
            notify('error', '当前送货单已有该送货行号，请修改送货行号。');
            return;
        }
        if (editingManualKey) {
            setManualRows((previous) => previous.map((row) => row.key === editingManualKey ? { ...row, ...staged } : row));
        } else {
            setManualRows((previous) => [...previous, { ...staged, key: targetKey, source: 'manual', checked: true, expanded: false }]);
        }
        setManualDraft(null);
        setEditingManualKey(null);
        setFeedback(null);
    }

    function removeManualRow(row, index) {
        setManualRows((previous) => previous.filter((item) => item.key !== row.key));
        setUndo({ row, index });
        setFeedback(null);
    }

    function clearAll(preserveFeedback = false) {
        autoDelivery.current = null;
        manualHeader.current = initialHeader;
        pendingLookup.current?.abort();
        pendingLookup.current = null;
        setLookingUp(false);
        setDocQuery('');
        setHeader(initialHeader);
        setSourceKind('none');
        setSourceOrderNo('');
        setElectronicDeliveries([]);
        setChecklistRows([]);
        setManualRows([]);
        setMaterialScan('');
        setFilteredKeys(null);
        setLastMatchedKey(null);
        setManualDraft(null);
        setEditingManualKey(null);
        setUndo(null);
        setRowErrors({});
        if (!preserveFeedback) setFeedback(null);
    }

    async function submit() {
        if (submitHint || submitting.current) return;
        const supplierCode = header.supplier_code.trim();
        const rows = selectedRows.map(stageData);
        let effectiveDeliveryNo = header.delivery_no.trim();
        if (!effectiveDeliveryNo) {
            // UI-only changes such as expanding a line must not change a retry.
            const draft = JSON.stringify([supplierCode, rows]);
            if (autoDelivery.current?.draft !== draft) {
                autoDelivery.current = { draft, number: buildAutoDeliveryNo(rows[0].order_no) };
            }
            effectiveDeliveryNo = autoDelivery.current.number;
        }
        const locationCode = defaultLocation.trim();
        submitting.current = true;
        setBusy(true);
        setFeedback(null);
        setRowErrors({});
        try {
            const { data } = await api(`${receiving}/intake-delivery`, {
                method: 'POST',
                body: {
                    header: {
                        supplier_code: supplierCode,
                        delivery_no: effectiveDeliveryNo,
                        delivery_date: header.delivery_date || null,
                        ...(locationCode ? { location_code: locationCode } : {}),
                    },
                    rows,
                },
            });
            if (locationCode) writeStoredBin(locationCode);
            const summary = data.summary ?? {};
            const total = summary.total ?? data.receipts?.length ?? selectedRows.length;
            const parts = [];
            if (summary.put_away > 0) parts.push(`已直接入库 ${summary.put_away} 行`);
            if (summary.pending_putaway > 0) parts.push(`待上架 ${summary.pending_putaway} 行`);
            if (summary.pending_iqc > 0) parts.push(`待 IQC ${summary.pending_iqc} 行`);
            if (summary.held > 0) parts.push(`待处理 ${summary.held} 行`);
            clearAll(true);
            notify('success', `已确认收货（送货单号：${effectiveDeliveryNo}），共 ${total} 行${parts.length ? `：${parts.join('、')}` : ''}。`);
            onIntake();
        } catch (failure) {
            const errors = {};
            for (const [key, messages] of Object.entries(failure.details?.errors ?? {})) {
                const index = /^rows\.(\d+)(?:\.|$)/.exec(key)?.[1];
                if (index !== undefined && selectedRows[index]) {
                    (errors[selectedRows[index].key] ??= []).push(...messages);
                }
            }
            setRowErrors(errors);
            const indices = selectedRows.flatMap((row, index) => errors[row.key] ? [index + 1] : []);
            notify('error', indices.length
                ? `整单提交失败，已回滚。请修正第 ${indices.join('、')} 行。`
                : `整单提交未确认，请核对后重试。送货单号：${effectiveDeliveryNo}。${errorText(failure)}`);
        } finally {
            submitting.current = false;
            setBusy(false);
        }
    }

    function submissionBlocker() {
        if (stagingBusy) return busy ? '正在提交收货。' : '请等待查单完成。';
        if (manualDraft) return '请先保存或取消正在编辑的明细。';
        if (!selectedRows.length) return '请先勾选待收明细。';
        if (selectedRows.length > 100) return '每次最多提交 100 行收货明细。';
        if (!header.supplier_code.trim()) return '请先填写供应商编码。';
        for (const row of selectedRows) {
            const prefix = `送货行 ${row.delivery_line_no}：`;
            if (row.received_qty === '' || !Number.isFinite(Number(row.received_qty)) || Number(row.received_qty) < 0) {
                return prefix + '请填写有效的实收数量。';
            }
            if (!row.supplier_lots?.length) continue;
            if (row.supplier_lots.length > 100) return prefix + '每行最多 100 个供应商批次。';
            const references = new Set();
            let total = 0;
            for (const lot of row.supplier_lots) {
                const reference = String(lot?.reference ?? '').trim();
                if (!reference || reference.length > 100 || references.has(reference)) return prefix + '供应商批号不能为空、重复或超过 100 个字符。';
                if (!(Number(lot.quantity) > 0) || !/^\d+(?:\.\d{1,3})?$/.test(String(lot.quantity))) return prefix + '批次数量必须为正数，最多三位小数。';
                references.add(reference);
                total += Math.round(Number(lot.quantity) * 1000);
            }
            if (total !== Math.round(Number(row.received_qty) * 1000)) return prefix + '供应商批次数量合计必须等于实收数量。';
        }
        return '';
    }
    const submitHint = submissionBlocker();
    const visibleChecklist = filteredKeys
        ? checklistRows.filter((row) => filteredKeys.includes(row.key))
        : checklistRows;
    const totalSelectedQty = selectedRows.reduce((sum, row) => sum + (Number(row.received_qty) || 0), 0);
    const hasReceivable = checklistRows.some((row) => row.receivable);

    return <div className="mes-stack">
        <Card title="采购与送货单收货" actions={<div className="mes-button-row">
            {locked && <Badge tone="warning"><Lock size={15} aria-hidden="true" />送货单抬头已锁定</Badge>}
            {(checklistRows.length > 0 || manualRows.length > 0 || docQuery.trim() !== '') && (
                <Button type="button" variant="secondary" disabled={stagingBusy} onClick={() => clearAll(false)}><Eraser size={15} aria-hidden="true" />清空换单</Button>
            )}
            <Button type="button" variant="ghost" onClick={() => setShowAdvanced((v) => !v)}>
                {showAdvanced ? <ChevronDown size={16} aria-hidden="true" /> : <ChevronRight size={16} aria-hidden="true" />}
                异常 / 手工录入
            </Button>
        </div>}>
            <div className="mes-form">
                <form className="mes-button-row" style={formStrip} onSubmit={lookupDocument}>
                    <div style={{ minWidth: 0, flex: '1 1 min(100%, 20rem)' }}>
                        <Input label="采购单号 / 电子送货单号" scanner maxLength={4000}
                            placeholder="扫描或输入采购单号（如 PO-20260001）或电子送货单号（如 SHD-00000001）"
                            value={docQuery} disabled={busy}
                            onChange={(event) => changeDocInput(event.target.value)} />
                    </div>
                    <Button type="submit" style={{ minHeight: 58 }} disabled={!docQuery.trim() || busy} title={!docQuery.trim() ? '请先扫描或输入单号' : undefined}>
                        <ScanLine size={18} aria-hidden="true" />{lookingUp ? '查询中…' : '查单'}
                    </Button>
                </form>

                <div className="items-start [&_input]:h-11" style={grid}>
                    <Input label="供应商编码" placeholder="查单后自动带出，或手工填写" value={header.supplier_code} maxLength={80}
                        disabled={locked || busy} onChange={(event) => setHeaderField('supplier_code', event.target.value)} />
                    <Input label="送货单号" placeholder="载入电子送货单自动带出；留空自动生成" value={header.delivery_no} maxLength={80}
                        disabled={locked || busy} onChange={(event) => setHeaderField('delivery_no', event.target.value)} />
                    <Input label="送货日期" type="date" value={header.delivery_date}
                        disabled={locked || busy} onChange={(event) => setHeaderField('delivery_date', event.target.value)} />
                    <Input label="直接上架库位（选填，一步入库）" list="mes-intake-bins" maxLength={100}
                        placeholder="留空则免检物料进入待上架" value={defaultLocation} disabled={busy}
                        hint="序列号物料即使填写库位，免检或检验放行后仍进入「待上架」，请在「扫码上架」时逐件录入 SN。"
                        onChange={(event) => { setDefaultLocation(event.target.value); writeStoredBin(event.target.value.trim()); }} />
                    <datalist id="mes-intake-bins">
                        {availableBins.map((item) => <option key={item.id ?? item.code} value={item.code}>
                            {item.warehouse?.name ? `${item.name} · ${item.warehouse.name}` : item.name}
                        </option>)}
                    </datalist>
                </div>

                {showAdvanced && <div className="mes-button-row">
                    <Button type="button" variant="secondary" disabled={stagingBusy || selectedRows.length >= 100}
                        onClick={() => {
                            setManualDraft({ ...emptyRow, delivery_line_no: nextLineNumber(), order_no: sourceOrderNo || docQuery.trim() });
                            setEditingManualKey(null);
                        }}>手工录入一行</Button>
                    {header.supplier_code.trim() && header.delivery_no.trim() && (
                        <Button type="button" variant="secondary" disabled={stagingBusy}
                            onClick={() => runLookup(async (signal) => {
                                const found = await findDelivery(signal);
                                if (!found && !signal.aborted) notify('error', '未找到匹配的电子送货单，请核对供应商编码和送货单号。');
                            })}>按抬头查电子送货单</Button>
                    )}
                </div>}
            </div>
        </Card>

        {manualDraft && <Card title={editingManualKey ? '修改手工/扫码明细' : '手工录入收货明细'}>
            <form className="mes-form" onSubmit={saveManualDraft}>
                <RowFields row={manualDraft} onChange={setManualDraft} />
                <div className="mes-button-row">
                    <Button type="submit">{editingManualKey ? '保存明细' : '加入待收清单'}</Button>
                    <Button type="button" variant="secondary" onClick={() => { setManualDraft(null); setEditingManualKey(null); }}>取消</Button>
                </div>
            </form>
        </Card>}

        {(checklistRows.length > 0 || manualRows.length > 0 || feedback || undo) && (
            <Card title={checklistRows.length > 0
                ? `${sourceKind === 'delivery' ? '电子送货单' : '采购单'}待收明细${sourceOrderNo ? ` · ${sourceOrderNo}` : ''}`
                : manualRows.length > 0
                    ? `待提交收货明细（${selectedRows.length}）`
                    : '收货提示'}
            actions={checklistRows.length > 0 && hasReceivable && <div className="mes-button-row">
                <Button type="button" variant="secondary" disabled={busy} onClick={checkAllRemaining}>全选余量</Button>
                {selectedChecklist.length > 0 && <Button type="button" variant="ghost" disabled={busy} onClick={uncheckAll}>取消全选</Button>}
            </div>}>
                <div className="mes-form">
                    {electronicDeliveries.length > 0 && sourceKind === 'po' && (
                        <InlineAlert tone="info" title={`发现已同步的电子送货单（${electronicDeliveries.length} 张）`}
                            actions={<div className="mes-button-row">
                                {electronicDeliveries.map((delivery) => <Button key={`${delivery.supplier_code}:${delivery.delivery_no}`}
                                    type="button" variant="secondary" disabled={busy}
                                    onClick={() => runLookup(async (signal) => applyElectronicDelivery(delivery, signal))}>
                                    载入送货单 {delivery.delivery_no}（{delivery.pending_lines} 行）
                                </Button>)}
                            </div>}>
                            可直接载入供应商提交的电子送货单，再扫物料条码核对收货。
                        </InlineAlert>
                    )}

                    {hasReceivable && <form className="mes-button-row" style={formStrip} onSubmit={scanMaterial}>
                        <div ref={materialScannerWrapRef} style={{ minWidth: 0, flex: '1 1 min(100%, 18rem)' }}>
                            <Input label="扫描物料条码（物料编码）" scanner value={materialScan} disabled={busy}
                                placeholder="拿扫码枪连续扫物料条码，扫中自动勾选并填满可收数"
                                onChange={(event) => { setMaterialScan(event.target.value); setFeedback(null); }} />
                        </div>
                        <Button type="submit" style={{ minHeight: 58 }} disabled={busy || !materialScan.trim()} title={!materialScan.trim() ? '请先扫描物料条码' : undefined}><ScanLine size={18} aria-hidden="true" />匹配物料</Button>
                        {filteredKeys && <Button type="button" variant="ghost" onClick={() => setFilteredKeys(null)}>
                            显示全部（{checklistRows.length}）
                        </Button>}
                    </form>}

                    {feedback && (feedback.status === 'warning'
                        ? <InlineAlert tone="warning" title={feedback.message} />
                        : <ScanFeedbackBanner {...feedback} />)}

                    {checklistRows.length > 0 && <div className="mes-table"><div className="mes-table__scroll">
                        <table aria-label="采购待收明细">
                            <thead><tr>
                                {['选择', '行号 / 项目', '物料编码 / 名称', '订单 / 可收余量', '本次实收数量', '核对与批次'].map((label) => <th key={label} scope="col">{label}</th>)}
                            </tr></thead>
                            <tbody>
                                {visibleChecklist.map((row) => {
                                    const errors = rowErrors[row.key];
                                    const isHighlighted = lastMatchedKey === row.key && row.checked;
                                    const shortOrOver = row.checked && row.received_qty !== '' && row.expected_qty !== ''
                                        ? (Number(row.received_qty) < Number(row.expected_qty) ? '短收'
                                            : Number(row.received_qty) > Number(row.expected_qty) ? '超量' : null)
                                        : null;
                                    return <React.Fragment key={row.key}>
                                        <motion.tr aria-invalid={errors ? true : undefined}
                                            style={errors
                                                ? { backgroundColor: '#fee2e2', color: '#991b1b' }
                                                : isHighlighted
                                                    ? { backgroundColor: '#ecfdf5' }
                                                    : !row.receivable ? { opacity: 0.65 } : undefined}>
                                            <td>
                                                <input type="checkbox" aria-label={`勾选 ${row.material_code} 行 ${row.delivery_line_no}`}
                                                    disabled={!row.receivable || busy} checked={row.checked}
                                                    onChange={(event) => {
                                                        const checked = event.target.checked;
                                                        updateChecklistRow(row.key, (prev) => ({
                                                            ...prev,
                                                            checked,
                                                            received_qty: checked ? (prev.received_qty || prev.expected_qty || prev.remaining_qty) : prev.received_qty,
                                                        }));
                                                    }} />
                                            </td>
                                            <td className="mes-numeric">
                                                <strong>{row.source === 'delivery' ? `送货行 ${row.delivery_line_no}` : `行 ${row.purchase_line_no || row.delivery_line_no}`}</strong>
                                                {row.project_no && <><br /><span className="mes-muted">项目 {row.project_no}</span></>}
                                            </td>
                                            <td>
                                                <strong>{row.material_code}</strong>{row.material_revision ? ` / ${row.material_revision}` : ''}
                                                {row.material_name && <><br /><span className="mes-muted">{row.material_name}</span></>}
                                                {row.default_intake_mode !== undefined && <div className="mes-muted text-sm">
                                                    物料默认质检 {intakeModeLabel(row.default_intake_mode)} · 版本标准优先
                                                </div>}
                                                {errors && <div className="mes-field__error">{errors.join('；')}</div>}
                                            </td>
                                            <td className="mes-table__number">
                                                {row.receivable ? <>
                                                    <span>余 {qty(row.remaining_qty)}</span>
                                                    {row.ordered_qty !== '' && row.ordered_qty !== row.remaining_qty && (
                                                        <><br /><span className="mes-muted">订 {qty(row.ordered_qty)}</span></>
                                                    )}
                                                </> : <Badge tone="ok">已收齐</Badge>}
                                            </td>
                                            <td>
                                                {row.receivable ? <div className="mes-button-row">
                                                    <Input aria-label={`${row.material_code} 行 ${row.delivery_line_no} 实收数量`}
                                                        className="mes-numeric" type="number" min="0" step=".001"
                                                        disabled={busy} value={row.received_qty} style={{ minWidth: '6.5rem', maxWidth: '8.5rem' }}
                                                        onChange={(event) => {
                                                            const next = event.target.value;
                                                            updateChecklistRow(row.key, (prev) => ({
                                                                ...prev,
                                                                received_qty: next,
                                                                checked: next !== '' && Number(next) > 0 ? true : prev.checked,
                                                            }));
                                                        }} />
                                                    {shortOrOver && <Badge tone="warning">{shortOrOver}</Badge>}
                                                </div> : '—'}
                                            </td>
                                            <td>
                                                <div className="mes-button-row">
                                                    {row.checked && <Badge tone="ok"><CheckCircle2 size={14} aria-hidden="true" />已核对</Badge>}
                                                    {row.receivable && <Button type="button" variant="ghost" disabled={busy}
                                                        onClick={() => updateChecklistRow(row.key, (prev) => ({ ...prev, expanded: !prev.expanded }))}>
                                                        {row.expanded ? '收起详情' : `批次/详情${row.supplier_lots?.length ? ` (${row.supplier_lots.length})` : ''}`}
                                                    </Button>}
                                                </div>
                                            </td>
                                        </motion.tr>
                                        {row.expanded && <tr>
                                            <td colSpan={6} style={{ background: '#f8fafc', padding: '1rem' }}>
                                                <RowFields row={row} onChange={(updated) => updateChecklistRow(row.key, () => ({ ...updated, key: row.key, source: row.source, checked: true, expanded: true }))} />
                                            </td>
                                        </tr>}
                                    </React.Fragment>;
                                })}
                            </tbody>
                        </table>
                    </div></div>}

                    {manualRows.length > 0 && <div className="mes-table"><div className="mes-table__scroll">
                        <table aria-label="收货暂存明细">
                            <thead><tr>{['序号', '送货行', '采购单 / 行', '物料 / 版本', '送货数量', '实收数量', '操作'].map((label) => <th key={label} scope="col">{label}</th>)}</tr></thead>
                            <tbody>
                                {manualRows.map((row, index) => {
                                    const errors = rowErrors[row.key];
                                    return <motion.tr key={row.key} aria-invalid={errors ? true : undefined}
                                        style={errors ? { backgroundColor: '#fee2e2', color: '#991b1b' } : undefined}>
                                        <td className="mes-numeric">{index + 1}</td>
                                        <td>{row.delivery_line_no}</td>
                                        <td>{row.order_no} / {row.purchase_line_no || '—'}</td>
                                        <td>{row.material_code} / {row.material_revision || '—'}{errors && <div className="mes-field__error">{errors.join('；')}</div>}</td>
                                        <td className="mes-table__number">{qty(row.expected_qty)}</td>
                                        <td><Input aria-label={`第 ${index + 1} 行实收数量`} className="mes-numeric" type="number" min="0" step=".001"
                                            disabled={stagingBusy} value={row.received_qty} style={{ minWidth: '6rem' }}
                                            onChange={(event) => updateManualRow(row.key, (prev) => ({ ...prev, received_qty: event.target.value }))} /></td>
                                        <td><div className="mes-button-row">
                                            <Button type="button" variant="ghost" disabled={stagingBusy} onClick={() => { setManualDraft(stageData(row)); setEditingManualKey(row.key); }}>编辑</Button>
                                            <Button type="button" variant="ghost" disabled={stagingBusy} onClick={() => removeManualRow(row, index)}>移除</Button>
                                        </div></td>
                                    </motion.tr>;
                                })}
                            </tbody>
                        </table>
                    </div></div>}

                    {undo && <div className="mes-button-row"><span>已移除送货行 {undo.row.delivery_line_no}</span>
                        <Button type="button" variant="secondary" disabled={stagingBusy || [...checklistRows, ...manualRows].some((row) => row.delivery_line_no === undo.row.delivery_line_no)}
                            onClick={() => { setManualRows((prev) => [...prev.slice(0, undo.index), undo.row, ...prev.slice(undo.index)]); setUndo(null); }}>撤销移除</Button>
                    </div>}

                    {(checklistRows.length > 0 || manualRows.length > 0) && (
                        <div className="mes-button-row" style={{ justifyContent: 'space-between', paddingTop: '.25rem' }}>
                            <span className="mes-muted mes-numeric">
                                已勾选 {selectedRows.length} 行 · 合计实收 {qty(totalSelectedQty)} ·{' '}
                                {defaultLocation.trim()
                                    ? `仅非序列号免检物料直接入库至「${defaultLocation.trim()}」。序列号件进入「待上架」后需逐件录入 SN。`
                                    : '未填库位时免检物料提交后进入「待上架」'}
                            </span>
                            {submitHint && <span role="status" className="mes-muted">{submitHint}</span>}
                            <Button type="button" disabled={Boolean(submitHint)} title={submitHint || undefined} onClick={submit}>
                                {busy ? '提交中…' : defaultLocation.trim()
                                    ? `确认收货并入库（${selectedRows.length} 行）`
                                    : `确认收货（${selectedRows.length} 行）`}
                            </Button>
                        </div>
                    )}
                </div>
            </Card>
        )}

        <TodayReceiptsCard resource={todayResource} onActionDone={() => { todayResource.refresh(); onIntake(); }} onViewLedger={onViewLedger} />
    </div>;
}

function ReceiptQueue({ version, onChanged }) {
    const { can } = useAuth();
    const [filter, setFilter] = useState('all');
    const [range, setRange] = useState('today');
    const [page, setPage] = useState(1);
    const [input, setInput] = useState('');
    const [search, setSearch] = useState('');
    const [modal, setModal] = useState(null);
    const [notice, setNotice] = useState('');
    const resource = usePolledResource(({ signal }) => api(`${receiving}/receipts?${new URLSearchParams({
        status: filter,
        range,
        page,
        ...(search && { q: search }),
    })}`, { signal }), { intervalMs: 0, deps: [filter, range, search, page, version] });

    const counts = resource.data?.meta?.counts ?? {};
    const summary = resource.data?.meta?.today_summary;
    const bins = resource.data?.meta?.bins ?? [];
    const tabsWithCounts = receiptTabs.map((tab) => ({
        value: tab.value,
        label: counts[tab.value] !== undefined ? `${tab.label} (${counts[tab.value]})` : tab.label,
    }));

    const columns = [
        { key: 'time', label: '时间', sortable: false, render: (row) => <span className="mes-numeric">
            收货 {dateTime(row.received_at)}
            {row.put_away_at && <><br /><span className="mes-muted">上架 {dateTime(row.put_away_at)}</span></>}
        </span> },
        { key: 'delivery_no', label: '送货单 / 行', render: (row) => <>
            <strong>{row.delivery_no} / {row.delivery_line_no}</strong>
            <br /><span className="mes-muted">{row.supplier_code}</span>
        </> },
        { key: 'material', label: '采购单 / 物料', sortable: false, render: (row) => <>
            {row.row?.order_no ?? '—'}{row.project_no ? ` · 项目 ${row.project_no}` : ''}
            <br />{row.row?.material_code ?? row.material?.code ?? '—'} {row.row?.material_revision ?? ''}
            {row.material?.name ? `（${row.material.name}）` : ''}
            <ReceiptIntakeMode receipt={row} />
        </> },
        { key: 'received_qty', label: '实收', numeric: true, nowrap: true, render: (row) => <span className="whitespace-nowrap">{qty(row.received_qty)} {row.material?.unit_of_measure ?? ''}</span> },
        { key: 'status', label: '状态', render: (row) => <Badge tone={receiptStatusTone(row)} className="whitespace-nowrap">{receiptStatusLabel(row)}</Badge> },
        { key: 'lot_code', label: '库位 / 入库单 / 条码', render: (row) => row.location ? <>
            <strong>{row.location.code}</strong>
            <br /><span className="mes-muted mes-numeric">{row.document_no ?? row.stock_document_no ?? row.lot_code}</span>
        </> : <span className="mes-numeric" style={{ fontSize: '.8rem', wordBreak: 'break-all', display: 'inline-block', maxWidth: '12rem' }}>{row.lot_code ?? '—'}</span> },
        { key: 'actions', label: '操作', sortable: false, render: (row) => receiptRowActions(row, can, setModal) },
    ];

    const kpis = summary ? [
        { key: 'today_received', tone: 'brand', label: '今日收货', value: `${summary.received_lines} 行`, sub: `${summary.received_deliveries} 单 · 数量 ${qty(summary.received_qty)}`, onClick: () => { setRange('today'); setFilter('all'); setPage(1); } },
        { key: 'today_putaway', tone: 'ok', label: '今日已入库', value: `${summary.put_away_lines} 行`, sub: `数量 ${qty(summary.put_away_qty)}`, onClick: () => { setRange('today'); setFilter('put_away'); setPage(1); } },
        { key: 'pending_putaway', tone: 'info', label: '待上架', value: `${summary.pending_putaway} 行`, sub: '免检/放行待入库', onClick: () => { setRange('all'); setFilter('pending_putaway'); setPage(1); } },
        { key: 'pending_iqc', tone: 'warning', label: '待 IQC', value: `${summary.pending_iqc} 行`, sub: '质检判定中', onClick: () => { setRange('all'); setFilter('pending_iqc'); setPage(1); } },
        { key: 'held', tone: 'danger', label: '待处理异常', value: `${summary.held} 行`, sub: '核对/补证/标准', onClick: () => { setRange('all'); setFilter('held'); setPage(1); } },
    ] : [];

    return <div className="mes-stack">
        {kpis.length > 0 && <div className="ws-stat-grid mes-numeric">
            {kpis.map((item) => <WorkbenchStat key={item.key} label={item.label} value={item.value} hint={item.sub} tone={item.tone}
                onClick={() => { setSearch(''); setInput(''); item.onClick(); }} />)}
        </div>}

        <section className="mes-card mes-form">
        <div className="ws-section-h">
            <AnimatedTabs id="receipt-status" tabs={tabsWithCounts} value={filter} label="收货状态"
                onChange={(status) => { setFilter(status); setPage(1); }} />
            <span className="ws-grow" />
            <span className="mes-muted mes-numeric text-xs" role="status">
                {resource.loading && !resource.data ? '正在读取收货记录…' : `共 ${resource.data?.meta?.total ?? resource.data?.data?.length ?? 0} 条`}
            </span>
            <Button type="button" variant="ghost" title="刷新收货台账（R）" onClick={resource.refresh}><RefreshCw size={15} aria-hidden="true" />刷新</Button>
        </div>

        <div className="mes-form" role="tabpanel" id={`receipt-status-panel-${filter}`} aria-labelledby={`receipt-status-tab-${filter}`}>
            <form className="ws-toolbar" role="search" aria-label="查询收货记录" onSubmit={(event) => {
                event.preventDefault();
                const term = input.trim();
                if (term === search && page === 1) resource.refresh();
                setSearch(term);
                setPage(1);
            }}>
                <Select label="日期范围" value={range} onChange={(event) => { setRange(event.target.value); setPage(1); }}>
                    {rangeOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                </Select>
                <div style={{ minWidth: 0, flex: '1 1 min(100%, 16rem)' }}>
                    <Input label="查收货记录" placeholder="送货单、采购单、物料、项目号、供应商或批次" maxLength={120}
                        value={input} onChange={(event) => setInput(event.target.value)} />
                </div>
                <Button variant="secondary" type="submit"><Search size={15} aria-hidden="true" />查询</Button>
            </form>
            {resource.error && <InlineAlert tone="danger" title="无法读取收货记录">{errorText(resource.error)}</InlineAlert>}
            {notice && <InlineAlert tone="ok" title={notice} />}
            <DataTable label="收货记录" columns={columns} rows={resource.data?.data ?? []} loading={resource.loading && !resource.data} searchable={false}
                rowMenu={(row) => receiptRowMenu(row, can, setModal)}
                emptyTitle={search ? '没有匹配的收货记录' : '当前状态下没有收货记录'}
                emptyDescription={range === 'all' ? '切换收货状态或调整查询条件后再试。' : '可将日期范围切换为「全部历史」，或调整收货状态。'} />
            <Pager page={page} meta={resource.data?.meta} onChange={setPage} />
        </div>
        </section>
        <AnimatedModal open={Boolean(modal)} title={receiptActions[modal?.action]} onClose={() => setModal(null)}>
            {modal && <ReceiptAction {...modal} initialBins={bins} onSaved={(message) => {
                setModal(null);
                setNotice(message);
                resource.refresh();
                onChanged();
            }} />}
        </AnimatedModal>
    </div>;
}

const openingDraft = {
    source_reference: '', source_row: '', quality_state: 'pending', material_code: '', location_code: '',
    revision: '', no_revision: false, quantity: '', lot_number: '', original_label: '', serial_labels: '', quality_reference: '', notes: '',
};

function OpeningStock() {
    const { can } = useAuth();
    const [page, setPage] = useState(1);
    const [draft, setDraft] = useState(openingDraft);
    const [review, setReview] = useState(null);
    const [ticket, setTicket] = useState(null);
    const [now, setNow] = useState(Date.now);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [input, setInput] = useState('');
    const [query, setQuery] = useState('');
    const [state, setState] = useState('');
    const resource = usePolledResource(({ signal }) => api(`${opening}?${new URLSearchParams({
        page, ...(query && { q: query }), ...(state && { state }),
    })}`, { signal }), { deps: [page, query, state], intervalMs: 0 });
    const data = resource.data?.data;
    const tracking = data?.materials?.find((item) => item.code === draft.material_code.trim())?.tracking_type;
    const quarantine = data?.bins?.some((item) => item.code === draft.location_code.trim() && item.is_quarantine);
    const seconds = ticket ? Math.max(0, Math.ceil((Date.parse(ticket.expires_at) - now) / 1000)) : 0;

    useEffect(() => {
        if (!ticket) return undefined;
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [ticket]);

    function update(key, value) {
        setDraft({ ...draft, [key]: value });
        setTicket(null);
    }

    async function book(event, confirm = false) {
        event.preventDefault();
        if (busy || (confirm && (!ticket || seconds <= 0))) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            const body = confirm ? { token: ticket.token } : {
                ...Object.fromEntries(Object.entries(draft).filter(([, value]) => value !== '')),
                ...(draft.no_revision && { revision: null }),
                ...(review && { review_id: review.id }),
            };
            const { data: result } = await api(`${opening}/${confirm ? 'confirm' : 'preview'}`, { method: 'POST', body });
            if (confirm) {
                setTicket(null);
                setReview(null);
                setDraft(openingDraft);
                setNotice(result.document_no ? `期初库存已过账，库存单号 ${result.document_no}` : result.stock_document_id ? '期初库存已过账' : '期初盘点已登记');
                if (page === 1) resource.refresh();
                else setPage(1);
            } else {
                setNow(Date.now());
                setTicket(result);
            }
        } catch (failure) {
            if (failure.code === 'STALE_PREVIEW') setTicket(null);
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    const fields = [
        ['source_reference', '盘点来源编号', 100], ['source_row', '来源行号', 80], ['material_code', '物料编码', 100, 'mes-opening-materials'],
        ['location_code', '库位编码', 100, 'mes-opening-bins'], ['revision', '物料版本', 80], ['lot_number', '批号', 100],
        ['original_label', '原始标签', 500], ['quality_reference', '质量依据', 500], ['notes', '备注', 500],
    ];
    const columns = [
        { key: 'source_reference', label: '来源编号 / 行', render: (row) => `${row.source_reference} / ${row.source_row}` },
        { key: 'quality_state', label: '状态', render: (row) => <Badge tone={row.quality_state === 'cleared' ? 'ok' : 'warning'}>{openingStates[row.quality_state]}</Badge> },
        { key: 'quantity', label: '盘点数量', numeric: true, sortable: false, render: (row) => `${qty(row.review_count?.quantity ?? row.initial_count?.quantity)} ${row.review_unit ?? row.initial_unit ?? ''}` },
        { key: 'document_no', label: '库存单号' },
        { key: 'created_at', label: '登记时间', render: (row) => dateTime(row.created_at) },
        { key: 'recorded_by', label: '登记人', sortable: false, render: (row) => row.recorded_by?.name ?? '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => canReview(row) && <Button
            variant="secondary" disabled={busy} onClick={() => startReview(row)}>复核该行</Button> },
    ];

    function canReview(row) {
        return can('inspections.disposition') && row.quality_state !== 'cleared';
    }

    function startReview(row) {
        const initial = row.initial_count ?? {};
        setReview(row);
        setTicket(null);
        setDraft({ ...openingDraft, ...Object.fromEntries(Object.keys(openingDraft).filter((key) => initial[key] != null)
            .map((key) => [key, initial[key]])), source_reference: row.source_reference, source_row: row.source_row, quality_state: 'cleared',
            serial_labels: Array.isArray(initial.serial_labels) ? initial.serial_labels.join('\n') : initial.serial_labels ?? '' });
    }

    function resetDraft() {
        setReview(null);
        setTicket(null);
        setDraft(openingDraft);
    }

    return <div className="grid items-start gap-4 2xl:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
        <Card title={review ? '复核期初库存' : '录入盘点结果'} actions={review
            ? <Badge tone="warning">复核 {review.source_reference} / {review.source_row}</Badge>
            : <Badge tone="neutral">预览后 30 分钟内确认过账</Badge>}>
            <form className="mes-form" onSubmit={book}>
                <fieldset className="mes-form" disabled={busy}>
                    <div style={grid}>
                        {fields.map(([key, label, limit, list]) => <Input key={key} label={label} maxLength={limit} list={list}
                            value={draft[key]} disabled={(Boolean(review) && ['source_reference', 'source_row'].includes(key)) || (key === 'revision' && draft.no_revision)}
                            required={key.startsWith('source_') || (draft.quality_state !== 'pending' && ['material_code', 'location_code', 'original_label', 'quality_reference'].includes(key))}
                            onChange={(event) => update(key, event.target.value)} />)}
                        <Input label="盘点数量" type="number" step=".001" min="0" max="99999999.999" required={draft.quality_state !== 'pending'}
                            value={draft.quantity} onChange={(event) => update('quantity', event.target.value)} />
                        <Select label="质量状态" value={draft.quality_state} onChange={(event) => update('quality_state', event.target.value)}>
                            {Object.entries(openingStates).filter(([key]) => review ? key === 'cleared' : key !== 'cleared' || can('inspections.disposition'))
                                .map(([key, name]) => <option key={key} value={key}>{name}</option>)}
                        </Select>
                    </div>
                    {tracking && <p className="mes-muted">{tracking === 'serial'
                        ? '序列号追踪物料，请逐件填写不重复的零件序列号，数量须与实盘数量一致。'
                        : tracking === 'batch' ? '批次追踪物料，请核对批号和盘点数量。' : '按数量管理，无需录入零件序列号。'}</p>}
                    {quarantine && <InlineAlert tone="warning">所选库位为隔离区，库存不能用于生产发料。</InlineAlert>}
                    <label><input type="checkbox" checked={draft.no_revision} onChange={(event) => update('no_revision', event.target.checked)} /> 物料无版本</label>
                    <label className="mes-field"><span>零件序列号（每行一个）</span><textarea className="mes-input" rows={3} maxLength={10000}
                        value={draft.serial_labels} onChange={(event) => update('serial_labels', event.target.value)} /></label>
                    <datalist id="mes-opening-materials">{data?.materials?.map((item) => <option key={item.id} value={item.code}>{item.name}</option>)}</datalist>
                    <datalist id="mes-opening-bins">{data?.bins?.map((item) => <option key={item.id} value={item.code}>{item.name}{item.is_quarantine && '（隔离区）'}</option>)}</datalist>
                </fieldset>
                {error && <InlineAlert tone="danger" title="操作失败">{error}</InlineAlert>}
                {notice && <InlineAlert tone="ok" title={notice} />}
                <div className="mes-button-row">
                    <Button type="submit" disabled={busy}><FileCheck2 size={15} aria-hidden="true" />预览并生成 30 分钟凭据</Button>
                    {review && <Button variant="secondary" disabled={busy} onClick={resetDraft}>结束复核</Button>}
                </div>
                {ticket && <InlineAlert tone={seconds > 0 ? 'info' : 'warning'} title={seconds > 0 ? '期初库存预览' : '凭据已过期，请重新预览'}>
                    <div className="mes-form">
                        <p className="mes-numeric">
                            {ticket.normalized?.source_reference} / {ticket.normalized?.source_row} · {ticket.material?.code ?? '待定物料'} ·
                            {' '}{ticket.location?.code ?? '待定库位'} · {qty(ticket.normalized?.quantity)} · {openingStates[ticket.normalized?.quality_state]}
                        </p>
                        {seconds > 0 && <p className="mes-numeric">剩余 {Math.floor(seconds / 60)}:{String(seconds % 60).padStart(2, '0')}</p>}
                        <div><Button disabled={busy || seconds <= 0} onClick={(event) => book(event, true)}>确认过账</Button></div>
                    </div>
                </InlineAlert>}
            </form>
        </Card>
        <Card title="最近期初盘点" className="mes-form">
            <form className="ws-toolbar" role="search" aria-label="查询期初盘点" onSubmit={(event) => {
                event.preventDefault();
                if (input.trim() === query && page === 1) resource.refresh();
                setQuery(input.trim());
                setPage(1);
            }}>
                <Input type="search" label="搜索期初盘点" placeholder="来源编号或行号" maxLength={120} value={input} onChange={(event) => setInput(event.target.value)} />
                <Select label="盘点状态" value={state} onChange={(event) => { setState(event.target.value); setPage(1); }}>
                    <option value="">全部状态</option>
                    {Object.entries(openingStates).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
                </Select>
                <Button type="submit" variant="secondary"><Search size={15} aria-hidden="true" />查询</Button>
            </form>
            {resource.error && <InlineAlert tone="danger" title="无法读取盘点记录">{errorText(resource.error)}</InlineAlert>}
            <DataTable label="期初盘点" columns={columns} rows={data?.counts ?? []} searchable={false} loading={resource.loading && !resource.data}
                rowMenu={(row) => canReview(row) ? [
                    { label: `${row.source_reference} / ${row.source_row}` },
                    { t: '复核该行', Icon: ClipboardCheck, r: '双击', disabled: busy, onClick: () => startReview(row) },
                ] : []}
                onRowOpen={(row) => { if (canReview(row) && !busy) startReview(row); }}
                emptyTitle={query || state ? '没有匹配的期初盘点' : '尚未登记期初盘点'}
                emptyDescription={query || state ? '调整搜索条件或盘点状态后再试。' : '在「录入盘点结果」中填写来源编号和行号，预览后确认过账。'} />
            <Pager page={page} meta={resource.data?.meta} onChange={setPage} />
        </Card>
    </div>;
}

export default function ReceivingPage() {
    const { can } = useAuth();
    const [tab, setTab] = useState(can('receiving.receive') ? 'intake' : 'receipts');
    const [openingVisited, setOpeningVisited] = useState(false);
    const [version, setVersion] = useState(0);
    const tabs = useMemo(() => topTabs.filter(({ value }) => (
        value === 'receipts' || can('receiving.receive') || (value === 'opening' && can('inspections.disposition'))
    )), [can]);
    const bumpVersion = () => setVersion((value) => value + 1);

    const selectTab = useCallback((value) => {
        setTab(value);
        if (value === 'opening') setOpeningVisited(true);
    }, []);

    // Keep scan drafts and preview tickets mounted in separate panels while hidden.
    useViewShortcuts(tabs, selectTab);
    useWorkbenchCommands([
        ...tabs.map((item, index) => ({
            id: `receiving:view:${item.value}`, group: '来料接收 · 视图', title: `切换到「${item.label}」`, icon: item.icon,
            hint: item.value === tab ? '当前视图' : undefined, keywords: `${item.label} ${index + 1}`, run: () => selectTab(item.value),
        })),
        { id: 'receiving:refresh', group: '来料接收', title: '刷新收货记录', icon: RefreshCw, shortcut: 'r', run: bumpVersion },
        tab !== 'receipts' && { id: 'receiving:ledger', group: '来料接收', title: '查看收货与入库台账', icon: History, shortcut: 'l', run: () => selectTab('receipts') },
    ]);

    return <Workbench
        icon={Truck}
        tone="sky"
        title="来料接收"
        subtitle={can('receiving.receive') ? '扫码收货 · 上架入库 · 期初库存登记' : '只读 · 收货与入库台账'}
        actions={<AnimatedTabs id="receiving" className="ws-views" tabs={tabs} value={tab} onChange={selectTab} label="来料接收" />}
    >
        {tabs.map(({ value }) => <div key={value} hidden={tab !== value} role="tabpanel" id={`receiving-panel-${value}`} aria-labelledby={`receiving-tab-${value}`}>
            {value === 'intake' && <PurchaseIntake version={version} onIntake={bumpVersion} onViewLedger={() => setTab('receipts')} />}
            {value === 'receipts' && tab === value && <ReceiptQueue version={version} onChanged={bumpVersion} />}
            {value === 'opening' && openingVisited && <OpeningStock />}
        </div>)}
    </Workbench>;
}
