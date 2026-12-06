import React, { useEffect, useRef, useState } from 'react';
import { motion } from 'motion/react';
import { Check, ScanLine, Truck } from 'lucide-react';
import { AnimatedProgressBar, PageTransition, ScanFeedbackBanner } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';

const shipping = `${MES_API}/shipping`;
const shipments = `${shipping}/shipments`;
const statusLabels = { planned: '待装车', loading: '装车中', confirmed: '已发运', cancelled: '已取消' };
const resultLabels = { loaded: '已装车', duplicate: '重复回扫', unknown: '条码未识别', unexpected: '容器不在清单', blocked: '禁止装车', removed: '已卸下' };
const containerLabels = { pallet: '托盘', carton: '纸箱' };
const isOpen = (shipment) => ['planned', 'loading'].includes(shipment?.status);
const errorText = (error) => Object.values(error.details?.errors ?? {}).flat().join(' ') || error.message;
const resultName = (scan) => resultLabels[scan.result] ?? scan.result;
const shipmentLabel = (shipment) => statusLabels[shipment.status] ?? shipment.status;

export default function ShippingPage() {
    const [selection, setSelection] = useState(null);
    const [active, setActive] = useState(null);
    const [activeError, setActiveError] = useState('');
    const [detailVersion, setDetailVersion] = useState(0);
    const [listVersion, setListVersion] = useState(0);
    const [creating, setCreating] = useState(false);
    const [working, setWorking] = useState(false);
    const [receipt, setReceipt] = useState(null);
    const [mobilePanel, setMobilePanel] = useState('manifest');
    const writeLock = useRef(false);
    const detailRequest = useRef(null);

    function refreshList() {
        setListVersion((value) => value + 1);
    }

    function openShipment(id, initial = null) {
        setSelection(id);
        setActive(initial);
        setActiveError('');
        setMobilePanel('loading');
        setDetailVersion((value) => value + 1);
    }

    useEffect(() => {
        if (selection === null) return;
        const controller = new AbortController();
        detailRequest.current = controller;
        api(`${shipments}/${selection}`, { signal: controller.signal }).then(({ data }) => {
            if (!controller.signal.aborted && !writeLock.current) setActive(data);
        }).catch((error) => {
            if (!controller.signal.aborted) setActiveError(errorText(error));
        });
        return () => controller.abort();
    }, [selection, detailVersion]);

    async function mutate(suffix, body, receiptAction = false) {
        if (writeLock.current || creating || !active || !isOpen(active)) return null;
        const current = active;
        detailRequest.current?.abort();
        writeLock.current = true;
        setWorking(true);
        try {
            const { data } = await api(`${shipments}/${current.id}/${suffix}`, { method: 'POST', body });
            if (data.scan) {
                setActive({
                    ...current,
                    status: data.status,
                    totals: data.totals,
                    items: current.items.map((item) => item.id === data.item?.id
                        ? { ...item, ...data.item, loaded_by: item.loaded_by?.id === data.item.loaded_by_id ? item.loaded_by : null }
                        : item),
                    recent_scans: [data.scan, ...(current.recent_scans ?? []).filter((scan) => scan.id !== data.scan.id)].slice(0, 200),
                });
            } else {
                setActive({ ...(data.shipment ?? data), recent_scans: current.recent_scans });
                if (receiptAction) {
                    setReceipt({ shipmentId: current.id, packing: data.packing_list, issue: null, issuePending: Boolean(data.packing_list?.items?.length) });
                }
            }
            refreshList();
            return data;
        } finally {
            writeLock.current = false;
            setWorking(false);
        }
    }

    useEffect(() => {
        if (!receipt?.issuePending) return;
        const controller = new AbortController();
        const sn = receipt.packing.items[0].serial;
        async function readIssue() {
            let issue = null;
            let issuePostedAt = null;
            try {
                const { data } = await api(`${MES_API}/after-sales/unit?serial=${encodeURIComponent(sn)}`, { signal: controller.signal });
                if (data.shipment?.shipment_no === receipt.packing.shipment_no) issue = data.shipment.issue_document_no;
                if (issue) {
                    const query = new URLSearchParams({ type: 'product_issue', q: issue });
                    const stock = await api(`${MES_API}/warehouse/erp/reconciliation?${query}`, { signal: controller.signal });
                    issuePostedAt = stock.data.stock_documents.find((doc) => doc.document_no === issue)?.posted_at;
                }
            } catch {
                // The shipment is already confirmed, even when the operator cannot read its stock document.
            }
            if (!controller.signal.aborted) setReceipt((current) => current.shipmentId === receipt.shipmentId
                ? { ...current, issuePending: false, issue, issuePostedAt, sampleSerial: sn } : current);
        }
        readIssue();
        return () => controller.abort();
    }, [receipt]);

    const pending = working || creating;

    return (
        <PageTransition className="mes-stack mes-numeric">
            <header className="mes-page-heading"><h1>装车与发运</h1></header>
            <div role="group" aria-label="发运步骤" className="mes-button-row xl:hidden">
                <Button variant={mobilePanel === 'manifest' ? 'primary' : 'secondary'} aria-pressed={mobilePanel === 'manifest'}
                    onClick={() => setMobilePanel('manifest')}>发运清单</Button>
                <Button variant={mobilePanel === 'loading' ? 'primary' : 'secondary'} aria-pressed={mobilePanel === 'loading'}
                    onClick={() => setMobilePanel('loading')}>扫码装车</Button>
            </div>
            <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)]">
                <div className={`${mobilePanel === 'manifest' ? 'grid' : 'hidden'} min-w-0 content-start gap-4 xl:grid`}>
                    <DispatchManifest busy={pending} onCreating={setCreating} onCreated={(shipment) => {
                        refreshList();
                        openShipment(shipment.id, shipment);
                    }} />
                    <ShipmentList revision={listVersion} selected={selection} busy={pending} onSelect={(id) => openShipment(id)} onRefresh={refreshList} />
                </div>
                <div className={`${mobilePanel === 'loading' ? 'block' : 'hidden'} min-w-0 xl:block`}>
                    <motion.div key={selection ?? 'empty'} initial={{ opacity: 0, y: 5 }} animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.15 }}>
                        {active ? <LoadingPanel shipment={active} busy={pending} mutate={mutate}
                            focusToken={mobilePanel} receipt={receipt?.shipmentId === active.id ? receipt : null} activeError={activeError}
                            refresh={() => { setActiveError(''); setDetailVersion((value) => value + 1); }} />
                            : <Card title="扫码装车与发运确认">
                                {activeError ? <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => openShipment(selection)}>重试</Button>}>{activeError}</InlineAlert>
                                    : selection === null ? <EmptyState icon={Truck} title="请选择或创建装车单" />
                                        : <p role="status">正在读取装车清单…</p>}
                            </Card>}
                    </motion.div>
                </div>
            </div>
        </PageTransition>
    );
}

function DispatchManifest({ busy, onCreating, onCreated }) {
    const input = useRef(null);
    const scanLock = useRef(false);
    const createLock = useRef(false);
    const attempt = useRef(null);
    const [barcode, setBarcode] = useState('');
    const [scanning, setScanning] = useState(false);
    const [loaded, setLoaded] = useState([]);
    const [chosenOrder, setChosenOrder] = useState('');
    const [lineChoices, setLineChoices] = useState({});
    const [feedback, setFeedback] = useState(null);
    const [createError, setCreateError] = useState('');
    const units = loaded.flatMap((container) => container.rows);
    const orders = commonOrders(units);
    const order = orders.includes(chosenOrder) ? chosenOrder : orders.length === 1 ? orders[0] : '';
    const matches = (row) => row.choices.filter((choice) => choice.order_no === order);
    const selectedLine = (row) => matches(row).some((choice) => choice.line_no === lineChoices[row.serial])
        ? lineChoices[row.serial] : matches(row).length === 1 ? matches(row)[0].line_no : '';
    const rows = units.map((row) => ({ serial: row.serial, line: selectedLine(row) }));
    const demand = new Map();
    for (const row of rows) {
        if (row.line) demand.set(row.line, (demand.get(row.line) ?? 0) + 1);
    }
    const overCapacity = units.some((row) => matches(row).some((choice) => choice.line_no === selectedLine(row) && demand.get(choice.line_no) > Number(choice.remaining_qty)));

    function note(status, message) {
        setFeedback((previous) => ({ status, message, feedbackId: (previous?.feedbackId ?? 0) + 1 }));
    }

    async function scan(event) {
        event.preventDefault();
        const code = barcode.trim();
        if (busy || scanLock.current || !code) return;
        scanLock.current = true;
        setScanning(true);
        setCreateError('');
        setBarcode('');
        try {
            const { data } = await api(`${shipping}/dispatch-scan?barcode=${encodeURIComponent(code)}`);
            const combined = [...units, ...data.rows];
            if (loaded.some((container) => container.identifier === data.identifier)
                || new Set(combined.map((row) => row.serial)).size !== combined.length) {
                note('error', `${data.identifier} 或其整机已在清单中。`);
            } else if (combined.length > 500) {
                note('error', '每张装车单最多包含 500 台整机。');
            } else if (commonOrders(combined).length === 0) {
                note('error', `${data.identifier} 与当前清单没有共同的 ERP 销售单。`);
            } else {
                setLoaded([...loaded, { ...data, scannedCode: code }]);
                note('success', `${data.identifier} 已加入发运清单 · ${data.rows.length} 台`);
            }
        } catch (error) {
            note('error', errorText(error));
        } finally {
            scanLock.current = false;
            setScanning(false);
            requestAnimationFrame(() => input.current?.focus());
        }
    }

    async function create() {
        if (busy || scanning || createLock.current || !order || !rows.length || rows.some((row) => !row.line) || overCapacity) return;
        createLock.current = true;
        onCreating(true);
        setCreateError('');
        try {
            const identity = JSON.stringify([order, rows]);
            if (attempt.current?.identity !== identity) attempt.current = { identity, number: `MES-${newOperationId()}` };
            const { data } = await api(shipments, { method: 'POST', body: { shipment_no: attempt.current.number, sales_order: order, rows } });
            setLoaded([]);
            setChosenOrder('');
            setLineChoices({});
            setFeedback(null);
            attempt.current = null;
            onCreated(data);
        } catch (error) {
            setCreateError(errorText(error));
        } finally {
            createLock.current = false;
            onCreating(false);
        }
    }

    return (
        <Card title="新建受控销售发运清单" className="grid gap-3">
            <form className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end" onSubmit={scan}>
                <Input label="清单扫描" ref={input} scanner value={barcode} onChange={(event) => setBarcode(event.target.value)}
                    placeholder="托盘码 / 箱码 / 成品 SN" maxLength={100} disabled={busy || scanning} required />
                <Button type="submit" variant="secondary" disabled={busy || scanning || !barcode.trim()}>
                    <ScanLine size={18} aria-hidden="true" /> 加入清单
                </Button>
            </form>
            {feedback && <ScanFeedbackBanner {...feedback} />}
            {loaded.length > 0 && <>
                <Select label="ERP 销售单" value={order} disabled={busy || scanning}
                    onChange={(event) => { setChosenOrder(event.target.value); setLineChoices({}); }}
                    options={[{ value: '', label: '选择 ERP 销售单' }, ...orders.map((value) => ({ value, label: value }))]} />
                <ul className="grid gap-2" aria-label="待建单容器">
                    {loaded.map((container) => (
                        <li key={container.identifier} className="grid gap-2 rounded-lg border border-mes-border p-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <strong>{containerLabels[container.unit_type] ?? '容器'} {container.identifier} · {container.rows.length} 台</strong>
                                <Button variant="ghost" disabled={busy || scanning} onClick={() => {
                                    setLoaded(loaded.filter((item) => item.identifier !== container.identifier));
                                    setFeedback(null);
                                    setCreateError('');
                                }}>移除容器</Button>
                            </div>
                            {container.scannedCode !== container.identifier && (
                                <p className="text-sm mes-muted">条码 {container.scannedCode} 已归入{container.unit_type === 'pallet' ? '整托' : '整箱'} {container.identifier}，装车时请回扫容器标签。</p>
                            )}
                            <details open={container.rows.length <= 4 || undefined}>
                                <summary className="cursor-pointer text-sm text-mes-teal-hover">查看成品 SN 与销售行</summary>
                                <ul className="mt-2 grid gap-2">
                                    {container.rows.map((row) => <li key={row.serial}>
                                        <Select label={`销售行 · ${row.serial}`} value={selectedLine(row)} disabled={!order || busy || scanning}
                                            onChange={(event) => setLineChoices({ ...lineChoices, [row.serial]: event.target.value })}
                                            options={[{ value: '', label: '请选择匹配销售行' }, ...matches(row).map((choice) => ({
                                                value: choice.line_no, label: `${choice.line_no} · ${choice.customer_code ?? '客户'} · 余量 ${choice.remaining_qty}`,
                                            }))]} />
                                    </li>)}
                                </ul>
                            </details>
                        </li>
                    ))}
                </ul>
                <p className="text-sm mes-muted">{loaded.length} 个容器 · {units.length} 台整机</p>
            </>}
            {(createError || overCapacity) && <InlineAlert tone="danger">{createError || '所选 ERP 销售行余量不足，请调整分配。'}</InlineAlert>}
            <Button disabled={busy || scanning || !order || !rows.length || rows.some((row) => !row.line) || overCapacity} onClick={create}>创建装车单</Button>
        </Card>
    );
}

function commonOrders(units) {
    if (!units.length) return [];
    return [...new Set(units[0].choices.map((choice) => choice.order_no))]
        .filter((order) => units.every((row) => row.choices.some((choice) => choice.order_no === order)));
}

function ShipmentList({ revision, selected, busy, onSelect, onRefresh }) {
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const [result, setResult] = useState(null);
    const key = `${status}:${page}:${revision}`;
    const current = result?.key === key ? result : null;
    const data = current ?? (result?.status === status && result?.page === page ? result : null);

    useEffect(() => {
        const controller = new AbortController();
        const query = new URLSearchParams({ page, per_page: 15 });
        if (status) query.set('status', status);
        api(`${shipments}?${query}`, { signal: controller.signal }).then((response) => {
            if (!controller.signal.aborted) setResult({ ...response, key, status, page });
        }).catch((error) => {
            if (!controller.signal.aborted) setResult({ error, key, status, page });
        });
        return () => controller.abort();
    }, [key, status, page]);

    return (
        <Card title="装车单列表" actions={<Button variant="secondary" disabled={busy || !current} onClick={onRefresh}>刷新</Button>} className="grid gap-2">
            <Select label="装车单状态" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}
                options={[{ value: '', label: '全部' }, ...Object.entries(statusLabels).map(([value, label]) => ({ value, label }))]} />
            {current?.error && <InlineAlert tone="danger">{errorText(current.error)}</InlineAlert>}
            {!current && <p className="text-sm mes-muted" role="status">正在读取装车单…</p>}
            {current?.data?.length === 0 && <EmptyState title="暂无装车单" />}
            <ul className="grid gap-2">
                {data?.data?.map((row) => (
                    <li key={row.id}>
                        <button type="button" disabled={busy} aria-current={selected === row.id ? 'true' : undefined}
                            className={`flex w-full min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border p-3 text-left hover:border-mes-teal ${selected === row.id ? 'border-mes-teal bg-teal-50' : 'border-mes-border'}`}
                            onClick={() => onSelect(row.id)}>
                            <span className="min-w-0 break-all">
                                <strong className="block">{row.shipment_no}</strong>
                                <span className="text-sm mes-muted">{row.sales_order ?? row.erp_reference ?? '—'}</span>
                            </span>
                            <ShipmentBadge shipment={row} />
                        </button>
                    </li>
                ))}
            </ul>
            {data?.meta?.last_page > 1 && <div className="mes-button-row">
                <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
                <span className="text-sm mes-muted">{page} / {data.meta.last_page} 页</span>
                <Button variant="secondary" disabled={page >= data.meta.last_page} onClick={() => setPage(page + 1)}>下一页</Button>
            </div>}
        </Card>
    );
}

function ShipmentBadge({ shipment }) {
    const tones = { planned: 'info', loading: 'warning', confirmed: 'ok', cancelled: 'neutral' };
    return <Badge tone={tones[shipment.status]}>{shipmentLabel(shipment)}</Badge>;
}

function LoadingPanel({ shipment, busy, mutate, refresh, activeError, receipt, focusToken }) {
    const scanner = useRef(null);
    const [code, setCode] = useState('');
    const [feedback, setFeedback] = useState(null);
    const [cancel, setCancel] = useState(false);
    const [error, setError] = useState('');
    const editable = isOpen(shipment);
    const items = shipment.items ?? [];
    const totals = shipment.totals ?? { loaded: 0, expected: items.length };
    const ready = items.length > 0 && totals.expected === items.length && totals.loaded === totals.expected
        && items.every((item) => Boolean(item.loaded_at));

    useEffect(() => {
        if (editable) requestAnimationFrame(() => scanner.current?.focus());
    }, [editable, focusToken]);

    function note(status, message, id) {
        setFeedback((previous) => ({ status, message, feedbackId: id ?? `local-${(previous?.sequence ?? 0) + 1}`, sequence: (previous?.sequence ?? 0) + 1 }));
    }

    async function write(action, body = {}) {
        setError('');
        try {
            const data = await mutate(action, body, action === 'confirm');
            if (!data) return;
            if (data.scan) {
                const success = ['loaded', 'removed'].includes(data.scan.result);
                note(success ? 'success' : 'error', `${data.scan.scanned_code} · ${resultName(data.scan)}${!success && data.scan.message ? ` · ${data.scan.message}` : ''}`, data.scan.id);
            } else if (action === 'cancel') {
                setCancel(false);
                setFeedback(null);
            } else if (action === 'confirm') {
                setFeedback(null);
            }
        } catch (failure) {
            if (action === 'scan') note('error', errorText(failure));
            else setError(errorText(failure));
        } finally {
            if (action !== 'cancel') requestAnimationFrame(() => scanner.current?.focus());
        }
    }

    return (
        <div className="grid gap-4">
            <Card title="扫码装车与发运确认" actions={<ShipmentBadge shipment={shipment} />} className="grid gap-3">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                        <h3 className="text-lg font-semibold break-all">{shipment.shipment_no}</h3>
                        <p className="text-sm mes-muted">ERP 销售单 {shipment.sales_order ?? shipment.erp_reference ?? '—'}</p>
                    </div>
                    <Button variant="ghost" disabled={busy} onClick={refresh}>刷新装车记录</Button>
                </div>
                <p className="text-sm font-medium">已扫 {totals.loaded} / 总 {totals.expected} 容器</p>
                <AnimatedProgressBar value={totals.loaded} max={totals.expected} label="已扫码装车容器" />
                {activeError && <InlineAlert tone="danger">{activeError}</InlineAlert>}
                {editable && <form className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end" onSubmit={(event) => {
                    event.preventDefault();
                    const value = code.trim();
                    if (busy || !value) return;
                    setCode('');
                    write('scan', { code: value });
                }}>
                    <Input label="物理容器回扫" ref={scanner} scanner value={code} onChange={(event) => setCode(event.target.value)}
                        placeholder="扫描托盘或箱标签，回车确认" maxLength={100} disabled={busy} required />
                    <Button type="submit" disabled={busy || !code.trim()}><ScanLine size={18} aria-hidden="true" /> 回扫码</Button>
                </form>}
                {feedback && <ScanFeedbackBanner {...feedback} />}
                {error && !cancel && <InlineAlert tone="danger">{error}</InlineAlert>}
                {shipment.status === 'confirmed' && <InlineAlert tone="ok" title="装车已确认，发运已过账">
                    <p>确认时间 {shipment.confirmed_at ?? '—'}</p>
                    {receipt?.issuePending && <p>正在查询成品出库单…</p>}
                    {receipt?.issue && <p>成品出库单 {receipt.issue} · SN {receipt.sampleSerial}</p>}
                    {receipt?.issuePostedAt && <p>成品出库过账时间 {receipt.issuePostedAt}</p>}
                    {receipt && !receipt.issuePending && !receipt.issue && <p>当前回执未返回可见的成品出库单号。</p>}
                </InlineAlert>}
                <section aria-label="清单容器">
                    <h3 className="mb-2 font-semibold">清单容器</h3>
                    {items.length === 0 && <p className="text-sm mes-muted">此装车单暂无容器。</p>}
                    <ul className="grid gap-2">
                        {items.map((item) => <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-mes-border p-2">
                            <div className="flex min-w-0 items-center gap-2">
                                <Badge tone={item.loaded_at ? 'ok' : 'neutral'}>{item.loaded_at ? <><Check size={14} aria-hidden="true" />已扫</> : '待扫'}</Badge>
                                <span className="break-all">{containerLabels[item.unit_type] ?? '容器'} {item.identifier} · {item.unit_count ?? 0} 台</span>
                            </div>
                            {editable && item.loaded_at && <Button variant="secondary" disabled={busy} aria-label={`卸下 ${item.identifier}`}
                                onClick={() => write(`items/${item.id}/unload`)}>卸下</Button>}
                        </li>)}
                    </ul>
                </section>
                {editable && <div className="mes-button-row">
                    <Button variant="secondary" disabled={busy} onClick={() => { setError(''); setCancel(true); }}>取消装车</Button>
                    <Button disabled={busy || !ready} onClick={() => write('confirm')}>确认装车并发运过账</Button>
                </div>}
                <ConfirmDialog open={cancel} title="取消当前装车单" onCancel={() => setCancel(false)}
                    onConfirm={() => write('cancel')} confirmLabel="取消装车" busy={busy} destructive>
                    <p>取消装车单 {shipment.shipment_no} 并释放清单容器？</p>
                    {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                </ConfirmDialog>
            </Card>
            <Card title="回扫记录">
                <DataTable label="回扫记录" rows={shipment.recent_scans ?? []} searchable={false} columns={[
                    { key: 'scanned_at', label: '时间' }, { key: 'scanned_code', label: '条码' },
                    { key: 'result', label: '结果', render: (scan) => <Badge tone={['loaded', 'removed'].includes(scan.result) ? 'ok' : 'danger'}>{resultName(scan)}</Badge> },
                    { key: 'message', label: '说明' }, { key: 'user_id', label: '人员 ID', numeric: true },
                ]} />
            </Card>
        </div>
    );
}
