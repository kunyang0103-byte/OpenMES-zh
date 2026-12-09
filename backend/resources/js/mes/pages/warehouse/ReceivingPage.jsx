import React, { useEffect, useRef, useState } from 'react';
import { Lock, ScanLine } from 'lucide-react';
import { motion } from 'motion/react';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedModal, AnimatedTabs, PageTransition, ScanFeedbackBanner } from '../../components/MotionPrimitives.jsx';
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
const topTabs = [
    { value: 'intake', label: '采购扫码收货' }, { value: 'receipts', label: '待核与扫码上架' }, { value: 'opening', label: '期初库存登记' },
];
const receiptTabs = [
    { value: 'pending_putaway', label: '待上架' }, { value: 'pending_iqc', label: '待 IQC' },
    { value: 'held', label: '待采购核对' }, { value: 'put_away', label: '已上架' },
];
const holdLabels = {
    unmatched: '未匹配采购行', electronic_mismatch: '电子送货明细不符', purchase_unavailable: '采购行不可收',
    short: '实收短缺', over: '实收超量', no_arrival: '未到货',
    certificate_pending: '待补证书', standard_pending: '待发布收货标准',
};
const openingStates = { pending: '待确认', frozen: '冻结', cleared: '已放行' };
const initialHeader = { supplier_code: '', delivery_no: '', delivery_date: '' };
const emptyRow = {
    delivery_line_no: '', order_no: '', purchase_line_no: '', organization_code: '', material_code: '',
    material_revision: '', expected_qty: '', received_qty: '', supplier_lots: [],
};
const rowKeys = Object.keys(emptyRow);
const errorText = (error) => Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;
const qty = (value) => value == null ? '—' : Number(value).toFixed(3);
const dateTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const formStrip = { alignItems: 'end' };
const grid = { display: 'grid', gap: '.75rem', gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 13rem), 1fr))' };
const splitSerials = (text) => text.split(/[\r\n,，]+/).map((item) => item.trim()).filter(Boolean);

function Pager({ page, meta, onChange }) {
    if (!(meta?.last_page > 1 || page > 1)) return null;
    return <div className="mes-button-row mes-numeric">
        <Button variant="secondary" disabled={page <= 1} onClick={() => onChange(page - 1)}>上一页</Button>
        <span>{page} / {meta?.last_page ?? '—'} 页{meta && ` · 共 ${meta.total} 条`}</span>
        <Button variant="secondary" disabled={page >= (meta?.last_page ?? page)} onClick={() => onChange(page + 1)}>下一页</Button>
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

function RowFields({ row, onChange }) {
    const fields = [
        ['delivery_line_no', '送货行号', 40, true], ['order_no', '采购单号', 80, true],
        ['purchase_line_no', '采购行号', 40], ['organization_code', '采购组织', 40],
        ['material_code', '物料编码', 100, true], ['material_revision', '物料版本', 80],
    ];
    return <>
        <div style={grid}>
            {fields.map(([field, label, limit, required]) => <Input key={field} label={label} required={required} maxLength={limit}
                value={row[field]} onChange={(event) => onChange({ ...row, [field]: event.target.value })} />)}
            <Input label="送货数量" type="number" min=".001" step=".001" required value={row.expected_qty}
                onChange={(event) => onChange({ ...row, expected_qty: event.target.value })} />
            <Input label="实收数量" type="number" min="0" step=".001" required value={row.received_qty}
                onChange={(event) => onChange({ ...row, received_qty: event.target.value })} />
        </div>
        {row.supplier_lots.map((lot, index) => <div key={index} className="mes-button-row" style={formStrip}>
            <Input label={`供应商批号 ${index + 1}`} maxLength={100} required value={lot.reference} onChange={(event) => {
                onChange({ ...row, supplier_lots: row.supplier_lots.map((item, i) => i === index ? { ...item, reference: event.target.value } : item) });
            }} />
            <Input label={`批次数量 ${index + 1}`} type="number" min=".001" step=".001" required value={lot.quantity} onChange={(event) => {
                onChange({ ...row, supplier_lots: row.supplier_lots.map((item, i) => i === index ? { ...item, quantity: event.target.value } : item) });
            }} />
            <Button variant="ghost" onClick={() => onChange({ ...row, supplier_lots: row.supplier_lots.filter((_, i) => i !== index) })}>移除批次</Button>
        </div>)}
        <Button variant="secondary" disabled={row.supplier_lots.length >= 100}
            onClick={() => onChange({ ...row, supplier_lots: [...row.supplier_lots, { reference: '', quantity: '' }] })}>添加供应商批次</Button>
    </>;
}

function PurchaseIntake({ onIntake }) {
    const [header, setHeader] = useState(initialHeader);
    const [scan, setScan] = useState('');
    const [po, setPo] = useState('');
    const [rows, setRows] = useState([]);
    const [draft, setDraft] = useState(null);
    const [editing, setEditing] = useState(null);
    const [undo, setUndo] = useState(null);
    const [candidates, setCandidates] = useState(null);
    const [busy, setBusy] = useState(false);
    const [lookingUp, setLookingUp] = useState(false);
    const pendingLookup = useRef(null);
    const [feedback, setFeedback] = useState(null);
    const locked = Boolean(draft || rows.length);
    const hasHeader = Boolean(header.supplier_code.trim() && header.delivery_no.trim());
    const stagingBusy = busy || lookingUp;

    useEffect(() => () => pendingLookup.current?.abort(), []);

    function notify(status, message, errors = {}) {
        setFeedback({ status, message, errors, feedbackId: newOperationId() });
    }

    function changeLookupInput(update) {
        pendingLookup.current?.abort();
        pendingLookup.current = null;
        setLookingUp(false);
        update();
        setCandidates(null);
        setFeedback(null);
    }

    function setHeaderField(field, value) {
        changeLookupInput(() => setHeader({ ...header, [field]: value }));
        setUndo(null);
    }

    function adoptHeader(incoming) {
        const next = {
            supplier_code: String(incoming?.supplier_code ?? header.supplier_code).trim(),
            delivery_no: String(incoming?.delivery_no ?? header.delivery_no).trim(),
            delivery_date: String(incoming?.delivery_date ?? header.delivery_date).slice(0, 10),
        };
        const matches = next.supplier_code === header.supplier_code.trim() && next.delivery_no === header.delivery_no.trim()
            && (!next.delivery_date || next.delivery_date === header.delivery_date);
        if (locked && !matches) throw new Error('当前送货单已锁定。请先清空暂存，再切换送货单。');
        if (!next.supplier_code || !next.delivery_no) throw new Error('请先填写供应商编码和送货单号。');
        if (!locked) {
            if (!matches) setUndo(null);
            setHeader(next);
        }
    }

    function nextLineNumber() {
        let number = rows.length + 1;
        while (rows.some((row) => row.delivery_line_no === String(number))) number++;
        return String(number);
    }

    function chooseCandidate(item, kind) {
        const row = kind === 'po' ? {
            ...emptyRow, delivery_line_no: nextLineNumber(), order_no: item.order_no, purchase_line_no: item.line_no,
            organization_code: item.organization_code, material_code: item.material?.code, material_revision: item.revision,
            expected_qty: Number(item.remaining_qty) > 0 ? item.remaining_qty : '',
        } : item;
        setDraft(stageData(row));
        setEditing(null);
        setFeedback(null);
    }

    async function findDelivery(signal, barcode = '') {
        const params = new URLSearchParams();
        if (barcode) params.set('barcode', barcode);
        if (header.supplier_code.trim()) params.set('supplier_code', header.supplier_code.trim());
        if ((!barcode || locked) && header.delivery_no.trim()) params.set('delivery_no', header.delivery_no.trim());
        const { data } = await api(`${receiving}/delivery?${params}`, { signal });
        if (signal.aborted) return;
        const available = (data.rows ?? []).filter((row) => !(data.recorded ?? []).map(String).includes(String(row.delivery_line_no)));
        if (available.length) adoptHeader(data.header);
        setCandidates({ kind: 'delivery', rows: available });
    }

    async function runLookup(load) {
        pendingLookup.current?.abort();
        const controller = new AbortController();
        pendingLookup.current = controller;
        setLookingUp(true);
        setFeedback(null);
        setCandidates(null);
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

    function scanDelivery(event) {
        event.preventDefault();
        const code = scan.trim();
        if (!code || busy || draft) return;
        return runLookup(async (signal) => {
            if (code.startsWith('{') || code.startsWith('[')) {
                let data;
                try { data = JSON.parse(code); } catch { throw new Error('扫码内容不是有效的送货 JSON。'); }
                const scannedRows = data?.rows ?? (Array.isArray(data) ? data : [data?.row ?? data]);
                if (!Array.isArray(scannedRows) || !scannedRows.length || scannedRows.some((row) => !row?.order_no || !row?.material_code)) {
                    throw new Error('扫码明细缺少采购单号或物料编码。');
                }
                const scannedHeader = data.header ?? scannedRows[0].header ?? (Array.isArray(data) ? scannedRows[0] : data);
                if (scannedRows.some((row) => ['supplier_code', 'delivery_no', 'delivery_date'].some((field) => {
                    const value = row.header?.[field] ?? row[field];
                    const expected = scannedHeader[field] ?? header[field];
                    return value && String(value).trim() !== String(expected).trim();
                }))) throw new Error('扫码明细包含不同的送货单，请按单据分别录入。');
                adoptHeader(scannedHeader);
                if (scannedRows.length === 1) chooseCandidate({ ...scannedRows[0], delivery_line_no: scannedRows[0].delivery_line_no ?? nextLineNumber() }, 'delivery');
                else setCandidates({ kind: 'delivery', rows: scannedRows });
            } else {
                await findDelivery(signal, code);
            }
            if (!signal.aborted) setScan('');
        });
    }

    function lookup(kind) {
        return runLookup(async (signal) => {
            if (kind === 'delivery') {
                await findDelivery(signal);
            } else {
                const params = new URLSearchParams({ supplier_code: header.supplier_code.trim(), order_no: po.trim(), per_page: 100 });
                const { data, meta } = await api(`${receiving}/purchase-lines?${params}`, { signal });
                if (signal.aborted) return;
                const matches = data.filter((item) => item.receivable);
                if (matches.length === 1 && !(meta?.last_page > 1)) chooseCandidate(matches[0], 'po');
                else setCandidates({ kind, rows: matches, truncated: meta?.last_page > 1 });
            }
        });
    }

    function saveDraft(event) {
        event.preventDefault();
        const value = stageData(draft);
        if (rows.some((row) => row.id !== editing && row.delivery_line_no === value.delivery_line_no)) {
            notify('error', '当前送货单已有该行号，请核对送货明细。');
            return;
        }
        setRows(editing ? rows.map((row) => row.id === editing ? { ...value, id: editing } : row)
            : [...rows, { ...value, id: newOperationId() }]);
        setDraft(null);
        setEditing(null);
        setFeedback(null);
    }

    function clear() {
        setRows([]);
        setDraft(null);
        setEditing(null);
        setUndo(null);
        setCandidates(null);
        setFeedback(null);
        setScan('');
        setPo('');
        setHeader(initialHeader);
    }

    function remove(row, index) {
        setRows(rows.filter((item) => item.id !== row.id));
        setUndo({ row, index });
        setFeedback(null);
    }

    async function submit() {
        if (!rows.length || draft || stagingBusy) return;
        setBusy(true);
        setFeedback(null);
        try {
            const { data } = await api(`${receiving}/intake-delivery`, { method: 'POST', body: {
                header: { supplier_code: header.supplier_code.trim(), delivery_no: header.delivery_no.trim(), delivery_date: header.delivery_date || null },
                rows: rows.map((row) => stageData(row)),
            } });
            clear();
            notify('success', `整单已提交，共 ${data.receipts.length} 行。`);
            onIntake();
        } catch (failure) {
            const errors = {};
            for (const [key, messages] of Object.entries(failure.details?.errors ?? {})) {
                const index = /^rows\.(\d+)(?:\.|$)/.exec(key)?.[1];
                if (index !== undefined && rows[index]) (errors[rows[index].id] ??= []).push(...messages);
            }
            const indices = rows.flatMap((row, index) => errors[row.id] ? [index + 1] : []);
            notify('error', indices.length ? `整单提交失败，已回滚。请修正第 ${indices.join('、')} 行。` : `整单提交未确认，请核对后重试。${errorText(failure)}`, errors);
        } finally {
            setBusy(false);
        }
    }

    return <div className="mes-stack">
        <Card title="纸质送货单" actions={locked && <Badge tone="warning"><Lock size={15} aria-hidden="true" />送货单抬头已锁定</Badge>}>
            <div className="mes-form">
                <div style={grid}>
                    <Input label="供应商编码" value={header.supplier_code} maxLength={80} disabled={locked || busy}
                        onChange={(event) => setHeaderField('supplier_code', event.target.value)} />
                    <Input label="送货单号" value={header.delivery_no} maxLength={80} disabled={locked || busy}
                        onChange={(event) => setHeaderField('delivery_no', event.target.value)} />
                    <Input label="送货日期" type="date" value={header.delivery_date} disabled={locked || busy}
                        onChange={(event) => setHeaderField('delivery_date', event.target.value)} />
                </div>
                {locked && <div><Button variant="secondary" disabled={stagingBusy} onClick={clear}>清空暂存换单</Button></div>}
                <form className="mes-button-row" style={formStrip} onSubmit={scanDelivery}>
                    <Input label="扫描条码或送货 JSON" scanner value={scan} disabled={busy || Boolean(draft)}
                        onChange={(event) => changeLookupInput(() => setScan(event.target.value))} />
                    <Button type="submit" disabled={busy || Boolean(draft) || !scan.trim()}><ScanLine size={18} aria-hidden="true" />读取扫码</Button>
                    <Button variant="secondary" disabled={!hasHeader || busy || Boolean(draft)} onClick={() => lookup('delivery')}>查电子送货行</Button>
                </form>
                <form className="mes-button-row" style={formStrip} onSubmit={(event) => { event.preventDefault(); if (hasHeader && po.trim() && !busy && !draft) lookup('po'); }}>
                    <Input label="采购单号查询" maxLength={80} value={po} disabled={busy || Boolean(draft)}
                        onChange={(event) => changeLookupInput(() => setPo(event.target.value))} />
                    <Button type="submit" variant="secondary" disabled={!hasHeader || !po.trim() || busy || Boolean(draft)}>查采购行</Button>
                    <Button variant="secondary" disabled={!hasHeader || stagingBusy || Boolean(draft) || rows.length >= 100}
                        onClick={() => chooseCandidate({ ...emptyRow, delivery_line_no: nextLineNumber(), order_no: po.trim() }, 'delivery')}>手工录入一行</Button>
                </form>
            </div>
        </Card>
        {candidates && !draft && <Card title={candidates.kind === 'po' ? '选择采购行' : '选择电子送货行'}>
            {candidates.truncated && <InlineAlert tone="warning" title="候选超过 100 行，请核对采购行号后再选择。" />}
            {!candidates.rows.length && <p className="mes-muted">没有可暂存的行。</p>}
            <div className="mes-button-row">{candidates.rows.map((row, index) => <Button
                key={row.id ?? `${row.delivery_line_no}-${index}`} variant="secondary" disabled={busy || rows.length >= 100}
                onClick={() => chooseCandidate(row, candidates.kind)}>
                {row.order_no} / {row.line_no ?? row.purchase_line_no ?? row.delivery_line_no} · {row.material?.code ?? row.material_code}
                {' · '}{qty(row.remaining_qty ?? row.expected_qty)}
            </Button>)}</div>
        </Card>}
        {draft && <Card title={editing ? '修改暂存明细' : '核对待暂存明细'}>
            <form className="mes-form" onSubmit={saveDraft}>
                <RowFields row={draft} onChange={setDraft} />
                <div className="mes-button-row">
                    <Button type="submit">{editing ? '保存明细' : '暂存该行'}</Button>
                    <Button variant="secondary" onClick={() => { setDraft(null); setEditing(null); }}>放弃编辑</Button>
                </div>
            </form>
        </Card>}
        <Card title={`暂存明细（${rows.length}）`}>
            <div className="mes-form">
                {feedback && <ScanFeedbackBanner {...feedback} />}
                <div className="mes-table"><div className="mes-table__scroll">
                    <table aria-label="收货暂存明细">
                        <thead><tr>{['序号', '送货行', '采购单 / 行', '物料 / 版本', '送货数量', '实收数量', '操作'].map((label) => <th key={label} scope="col">{label}</th>)}</tr></thead>
                        <tbody>
                            {rows.map((row, index) => {
                                const errors = feedback?.errors[row.id];
                                return <motion.tr key={row.id} aria-invalid={errors ? true : undefined}
                                    style={errors ? { backgroundColor: '#fee2e2', color: '#991b1b' } : undefined}>
                                    <td className="mes-numeric">{index + 1}</td><td>{row.delivery_line_no}</td><td>{row.order_no} / {row.purchase_line_no || '—'}</td>
                                    <td>{row.material_code} / {row.material_revision || '—'}{errors && <div className="mes-field__error">{errors.join('；')}</div>}</td>
                                    <td className="mes-table__number">{qty(row.expected_qty)}</td>
                                    <td><Input aria-label={`第 ${index + 1} 行实收数量`} className="mes-numeric" type="number" min="0" step=".001"
                                        disabled={stagingBusy || Boolean(draft)} value={row.received_qty} style={{ minWidth: '6rem' }} onChange={(event) => {
                                            setRows(rows.map((item) => item.id === row.id ? { ...item, received_qty: event.target.value } : item));
                                            setFeedback(null);
                                        }} /></td>
                                    <td><div className="mes-button-row">
                                        <Button variant="ghost" disabled={stagingBusy || Boolean(draft)} onClick={() => { setDraft(stageData(row)); setEditing(row.id); }}>编辑</Button>
                                        <Button variant="ghost" disabled={stagingBusy || Boolean(draft)} onClick={() => remove(row, index)}>移除</Button>
                                    </div></td>
                                </motion.tr>;
                            })}
                            {!rows.length && <tr><td colSpan={7} className="mes-muted">还没有暂存明细。</td></tr>}
                        </tbody>
                    </table>
                </div></div>
                {undo && <div className="mes-button-row"><span>已移除送货行 {undo.row.delivery_line_no}</span>
                    <Button variant="secondary" disabled={stagingBusy || Boolean(draft) || rows.some((row) => row.delivery_line_no === undo.row.delivery_line_no)}
                        onClick={() => { setRows([...rows.slice(0, undo.index), undo.row, ...rows.slice(undo.index)]); setUndo(null); }}>撤销移除</Button>
                </div>}
                <div><Button disabled={!rows.length || stagingBusy || Boolean(draft) || rows.some((row) => row.received_qty === '')}
                    onClick={submit}>{busy ? '处理中…' : '整单原子提交'}</Button></div>
            </div>
        </Card>
    </div>;
}

const receiptActions = {
    review: '采购匹配核对', certificate: '登记证书', 'refresh-standard': '刷新收货标准', standard: '发布收货标准', 'put-away': '扫码上架',
};

function ReceiptAction({ action, receipt, onSaved }) {
    const [note, setNote] = useState('');
    const [lineId, setLineId] = useState('');
    const [mode, setMode] = useState('ordinary');
    const [lot, setLot] = useState('');
    const [bin, setBin] = useState('');
    const [serialInput, setSerialInput] = useState({});
    const [serialFallback, setSerialFallback] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const row = receipt.row ?? {};
    const refs = usePolledResource(({ signal }) => api(opening, { signal }), { intervalMs: 0, enabled: action === 'put-away' });
    const poLines = usePolledResource(({ signal }) => api(`${receiving}/purchase-lines?${new URLSearchParams({
        supplier_code: receipt.supplier_code, order_no: row.order_no, per_page: 100,
    })}`, { signal }), { intervalMs: 0, enabled: action === 'review' && Boolean(row.order_no) });
    const eligible = (poLines.data?.data ?? []).filter((item) => item.receivable && (!row.material_code || item.material?.code === row.material_code));
    const matchId = lineId || (eligible.length === 1 && !(poLines.data?.meta?.last_page > 1) ? eligible[0].id : '');
    const materials = refs.data?.data?.materials ?? [];
    const material = materials.find((item) => item.code === row.material_code);
    const serialized = material ? material.tracking_type === 'serial' : serialFallback;
    const multiple = (row.supplier_lots?.length ?? 0) > 1;
    const batches = receipt.putaway_batches ?? [];
    const groups = batches.map((_, index) => splitSerials(serialInput[index] ?? ''));
    const lotMatches = lot.trim() === receipt.lot_code;
    const binMatches = (refs.data?.data?.bins ?? []).some((item) => item.code === bin.trim());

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
        } else if (action === 'certificate') {
            body = { certificate_ref: note.trim() };
        } else if (action === 'standard') {
            path = `${receiving}/purchase-lines/${receipt.purchase_line_id}/standard`;
            body = { mode, certificate_name: note.trim() || null };
        } else if (action === 'put-away') {
            if (!lotMatches || !binMatches) {
                setError(!lotMatches ? '批次条码与该收货行不一致。' : '请扫描有效的原料库位。');
                return;
            }
            const all = groups.flat();
            if (serialized && (!groups.length || groups.some((group, index) => group.length !== Number(batches[index].quantity))
                || new Set(all).size !== all.length || all.some((item) => item.length > 100))) {
                setError('每批零件序列号须与放行数量相等，全部序列号须唯一。');
                return;
            }
            body = { lot_code: lot.trim(), location_code: bin.trim(),
                ...(serialized ? multiple ? { serials_by_lot: groups } : { serials: groups[0] } : {}) };
        }
        setBusy(true);
        try {
            await api(path, { method: 'POST', body });
            onSaved(action === 'standard' ? '收货标准已发布，可刷新收货行应用新标准。' : `${receiptActions[action]}已完成`);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={save}>
        <p>{receipt.delivery_no} / {receipt.delivery_line_no} · {row.material_code ?? '收货明细'}</p>
        {action === 'review' && <>
            {poLines.error && <InlineAlert tone="danger" title="无法查询采购行">{errorText(poLines.error)}</InlineAlert>}
            {eligible.length > 0 && receipt.intake_hold !== 'short' && <Select label="匹配采购行" value={matchId}
                required={eligible.length > 1} onChange={(event) => setLineId(event.target.value)}>
                <option value="">选择采购行</option>
                {eligible.map((line) => <option key={line.id} value={line.id}>{line.order_no} / {line.line_no} · {line.material?.code} · 余量 {line.remaining_qty}</option>)}
            </Select>}
            <Input label="采购核对说明" maxLength={500} required value={note} onChange={(event) => setNote(event.target.value)} />
        </>}
        {action === 'certificate' && <Input label={receipt.certificate_name ? `${receipt.certificate_name}编号或出处` : '证书编号或出处'} required
            maxLength={150} value={note} onChange={(event) => setNote(event.target.value)} />}
        {action === 'standard' && <>
            <Select label="收货标准" value={mode} onChange={(event) => setMode(event.target.value)}>
                <option value="ordinary">普通免检</option><option value="iqc">IQC</option>
            </Select>
            <Input label="必查证书名称（选填）" value={note} maxLength={120} onChange={(event) => setNote(event.target.value)} />
        </>}
        {action === 'refresh-standard' && <p>按当前发布的标准重新核对这行收货。</p>}
        {action === 'put-away' && <>
            <Input label="扫描上架批次条码" scanner required maxLength={100} value={lot} hint={`应扫 ${receipt.lot_code}`}
                onChange={(event) => setLot(event.target.value)} />
            <Input label="扫描库位条码" scanner required maxLength={100} list="mes-putaway-bins" value={bin}
                onChange={(event) => setBin(event.target.value)} />
            <datalist id="mes-putaway-bins">{refs.data?.data?.bins?.map((item) => <option key={item.id} value={item.code}>{item.name}</option>)}</datalist>
            {refs.error && <InlineAlert tone="danger" title="无法读取有效库位" actions={<Button variant="secondary" onClick={refs.refresh}>重试</Button>}>{errorText(refs.error)}</InlineAlert>}
            {refs.data && !material && <label><input type="checkbox" checked={serialFallback} onChange={(event) => setSerialFallback(event.target.checked)} /> 此物料按零件序列号管理</label>}
            {serialized && batches.map((batch, index) => <label key={index} className="mes-field">
                <span>{batch.reference ?? '放行批次'} · 扫描 {batch.quantity} 个零件序列号</span>
                <textarea className="mes-input" rows={3} placeholder="每行一个序列号" required value={serialInput[index] ?? ''}
                    onChange={(event) => setSerialInput({ ...serialInput, [index]: event.target.value })} />
            </label>)}
        </>}
        {error && <InlineAlert tone="danger" title="操作失败">{error}</InlineAlert>}
        <Button type="submit" disabled={busy || (action === 'put-away' && !refs.data) || (action === 'review' && poLines.loading)}>
            {busy ? '处理中…' : '确认'}
        </Button>
    </form>;
}

function ReceiptQueue({ version }) {
    const { can } = useAuth();
    const [filter, setFilter] = useState('pending_putaway');
    const [page, setPage] = useState(1);
    const [input, setInput] = useState('');
    const [search, setSearch] = useState('');
    const [modal, setModal] = useState(null);
    const [notice, setNotice] = useState('');
    const resource = usePolledResource(({ signal }) => api(`${receiving}/receipts?${new URLSearchParams({
        status: filter, page, ...(search && { q: search }),
    })}`, { signal }), { intervalMs: 0, deps: [filter, search, page, version] });
    const columns = [
        { key: 'delivery_no', label: '送货单 / 行', render: (row) => <strong>{row.delivery_no} / {row.delivery_line_no}</strong> },
        { key: 'supplier_code', label: '供应商' },
        { key: 'material', label: '采购单 / 物料', sortable: false, render: (row) => <>{row.row?.order_no ?? '—'}<br />{row.row?.material_code} {row.row?.material_revision}</> },
        { key: 'received_qty', label: '实收', numeric: true, render: (row) => qty(row.received_qty) },
        { key: 'status', label: '状态', render: (row) => <Badge tone={row.status === 'held' ? 'warning' : 'teal'}>
            {holdLabels[row.intake_hold] ?? receiptTabs.find((entry) => entry.value === row.status)?.label ?? '待核'}
        </Badge> },
        { key: 'lot_code', label: '上架条码' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => {
            const review = can('receiving.close') && ['unmatched', 'electronic_mismatch', 'purchase_unavailable', 'short', 'over'].includes(row.intake_hold);
            const label = /^\/operator\/receiving\/[1-9]\d*\/label$/.test(row.label_url ?? '');
            const actions = [
                [review, 'review'],
                [can('inspections.disposition') && row.intake_hold === 'certificate_pending', 'certificate'],
                [can('execution.quality') && row.intake_hold === 'standard_pending', 'refresh-standard'],
                [can('execution.quality') && row.purchase_line_id && !row.put_away_at, 'standard'],
                [can('receiving.receive') && row.can_put_away, 'put-away'],
            ];
            return <div className="mes-button-row">
                {actions.filter(([visible]) => visible).map(([, action]) => <Button key={action} variant={action === 'put-away' ? 'primary' : 'secondary'}
                    onClick={() => setModal({ action, receipt: row })}>{receiptActions[action]}</Button>)}
                {label && <a className="mes-button mes-button--secondary" href={row.label_url} target="_blank" rel="noopener noreferrer">打印标签</a>}
            </div>;
        } },
    ];

    return <div className="mes-form">
        <AnimatedTabs id="receipt-status" tabs={receiptTabs} value={filter} label="收货状态" onChange={(status) => { setFilter(status); setPage(1); }} />
        <div className="mes-form" role="tabpanel" id={`receipt-status-panel-${filter}`} aria-labelledby={`receipt-status-tab-${filter}`}>
            <form className="mes-button-row" style={formStrip} onSubmit={(event) => {
                event.preventDefault();
                const term = input.trim();
                if (term === search && page === 1) resource.refresh();
                setSearch(term);
                setPage(1);
            }}>
                <Input label="查收货记录" placeholder="送货单、供应商或批次" maxLength={120} value={input} onChange={(event) => setInput(event.target.value)} />
                <Button variant="secondary" type="submit">查询</Button>
            </form>
            {resource.error && <InlineAlert tone="danger" title="无法读取收货记录">{errorText(resource.error)}</InlineAlert>}
            {notice && <InlineAlert tone="ok" title={notice} />}
            <DataTable label="收货记录" columns={columns} rows={resource.data?.data ?? []} loading={resource.loading && !resource.data} searchable={false} />
            <Pager page={page} meta={resource.data?.meta} onChange={setPage} />
        </div>
        <AnimatedModal open={Boolean(modal)} title={receiptActions[modal?.action]} onClose={() => setModal(null)}>
            {modal && <ReceiptAction {...modal} onSaved={(message) => {
                setModal(null); setNotice(message); resource.refresh();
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
    const resource = usePolledResource(({ signal }) => api(`${opening}?${new URLSearchParams({ page })}`, { signal }), { deps: [page], intervalMs: 0 });
    const data = resource.data?.data;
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
                setNotice(result.stock_document_id ? `期初库存已过账，库存单 #${result.stock_document_id}` : '期初盘点已登记');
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
        { key: 'stock_document_id', label: '库存单 ID' },
        { key: 'created_at', label: '登记时间', render: (row) => dateTime(row.created_at) },
        { key: 'recorded_by', label: '登记人', sortable: false, render: (row) => row.recorded_by?.name ?? '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => can('inspections.disposition') && row.quality_state !== 'cleared' && <Button
            variant="secondary" disabled={busy} onClick={() => {
                const initial = row.initial_count ?? {};
                setReview(row);
                setTicket(null);
                setDraft({ ...openingDraft, ...Object.fromEntries(Object.keys(openingDraft).filter((key) => initial[key] != null)
                    .map((key) => [key, initial[key]])), source_reference: row.source_reference, source_row: row.source_row, quality_state: 'cleared',
                    serial_labels: Array.isArray(initial.serial_labels) ? initial.serial_labels.join('\n') : initial.serial_labels ?? '' });
            }}>复核该行</Button> },
    ];

    return <div className="mes-stack">
        <Card title={review ? '复核期初库存' : '录入盘点结果'}>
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
                    <label><input type="checkbox" checked={draft.no_revision} onChange={(event) => update('no_revision', event.target.checked)} /> 物料无版本</label>
                    <label className="mes-field"><span>零件序列号（每行一个）</span><textarea className="mes-input" rows={3} maxLength={10000}
                        value={draft.serial_labels} onChange={(event) => update('serial_labels', event.target.value)} /></label>
                    <datalist id="mes-opening-materials">{data?.materials?.map((item) => <option key={item.id} value={item.code}>{item.name}</option>)}</datalist>
                    <datalist id="mes-opening-bins">{data?.bins?.map((item) => <option key={item.id} value={item.code}>{item.name}</option>)}</datalist>
                </fieldset>
                {error && <InlineAlert tone="danger" title="操作失败">{error}</InlineAlert>}
                {notice && <InlineAlert tone="ok" title={notice} />}
                <div className="mes-button-row">
                    <Button type="submit" disabled={busy}>预览并生成 30 分钟凭据</Button>
                    {review && <Button variant="secondary" disabled={busy} onClick={() => { setReview(null); setTicket(null); setDraft(openingDraft); }}>结束复核</Button>}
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
        <Card title="最近期初盘点">
            {resource.error && <InlineAlert tone="danger" title="无法读取盘点记录">{errorText(resource.error)}</InlineAlert>}
            <DataTable label="期初盘点" columns={columns} rows={data?.counts ?? []} searchable={false} loading={resource.loading && !resource.data} />
            <Pager page={page} meta={resource.data?.meta} onChange={setPage} />
        </Card>
    </div>;
}

export default function ReceivingPage() {
    const { can } = useAuth();
    const [tab, setTab] = useState(can('receiving.receive') ? 'intake' : 'receipts');
    const [openingVisited, setOpeningVisited] = useState(false);
    const [version, setVersion] = useState(0);
    const tabs = topTabs.filter(({ value }) => value === 'receipts' || can('receiving.receive') || (value === 'opening' && can('inspections.disposition')));
    return <PageTransition className="mes-stack">
        <header className="mes-page-heading"><h1>来料接收</h1></header>
        <AnimatedTabs id="receiving" tabs={tabs} value={tab} onChange={(value) => {
            setTab(value);
            if (value === 'opening') setOpeningVisited(true);
        }} label="来料接收" />
        {tabs.map(({ value }) => <div key={value} hidden={tab !== value} role="tabpanel" id={`receiving-panel-${value}`} aria-labelledby={`receiving-tab-${value}`}>
            {value === 'intake' && <PurchaseIntake onIntake={() => setVersion((value) => value + 1)} />}
            {value === 'receipts' && tab === value && <ReceiptQueue version={version} />}
            {value === 'opening' && openingVisited && <OpeningStock />}
        </div>)}
    </PageTransition>;
}
