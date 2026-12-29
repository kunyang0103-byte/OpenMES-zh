import React, { useEffect, useEffectEvent, useRef, useState } from 'react';
import { motion } from 'motion/react';
import {
    Ban, Check, ClipboardList, FolderOpen, PackagePlus, PencilLine, RefreshCw, ScanLine, Send, Trash2, Truck,
} from 'lucide-react';
import { AnimatedProgressBar, ScanFeedbackBanner } from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import ContextMenu, { useContextMenu } from '../../components/workbench/ContextMenu.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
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
import { translateErrorMessage } from '../../lib/errorMessages.js';
import { formatDateTime } from '../../lib/format.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';

const shipping = `${MES_API}/shipping`;
const shipments = `${shipping}/shipments`;
const statusLabels = { planned: '待装车', loading: '装车中', confirmed: '已发运', cancelled: '已取消' };
const resultLabels = { loaded: '已装车', duplicate: '重复回扫', unknown: '条码未识别', unexpected: '容器不在清单', blocked: '禁止装车', removed: '已卸下' };
const containerLabels = { pallet: '托盘', carton: '纸箱' };
const isOpen = (shipment) => ['planned', 'loading'].includes(shipment?.status);
const errorText = (error) => Object.values(error.details?.errors ?? {}).flat().join(' ') || error.message;
const resultName = (scan) => resultLabels[scan.result] ?? scan.result;
const shipmentLabel = (shipment) => statusLabels[shipment.status] ?? shipment.status;
const transportModeLabels = { dedicated: '专车', ltl: '零担', express: '快递', self_pickup: '自提' };
const transportModeOptions = [
    { value: '', label: '未指定' },
    ...Object.entries(transportModeLabels).map(([value, label]) => ({ value, label })),
];
const logisticsFields = [
    { key: 'transport_mode', label: '运输方式' },
    { key: 'carrier', label: '承运商', maxLength: 255 },
    { key: 'vehicle_no', label: '车牌号', maxLength: 64, placeholder: '如：鲁Y 12345' },
    { key: 'driver_name', label: '司机姓名', maxLength: 100 },
    { key: 'driver_phone', label: '司机联系方式', maxLength: 64 },
    { key: 'erp_outbound_no', label: 'ERP 出库单号', maxLength: 128 },
    { key: 'notes', label: '发运备注', maxLength: 2000 },
];

function logisticsValues(shipment = {}) {
    return Object.fromEntries(logisticsFields.map(({ key }) => [key, shipment[key] ?? '']));
}

function LogisticsFields({ logistics, setLogistics, busy }) {
    return <fieldset disabled={busy} className="grid gap-2 rounded-lg border border-mes-border p-3">
        <legend className="px-1 text-sm font-semibold">发运车辆与物流信息（选填）</legend>
        <div className="grid gap-2 sm:grid-cols-2">
            {logisticsFields.map(({ key, ...props }) => {
                const field = { ...props, value: logistics[key], onChange: (event) => setLogistics({ ...logistics, [key]: event.target.value }) };
                return <div key={key} className={key === 'notes' ? 'sm:col-span-2' : undefined}>
                    {key === 'transport_mode' ? <Select {...field} options={transportModeOptions} /> : <Input {...field} />}
                </div>;
            })}
        </div>
    </fieldset>;
}

// Advance only after React commits the preceding result. Each check sees
// the latest manifest, duplicate set, container counts and shipment state.
function useScanQueue(queue, setQueue, process) {
    const running = useRef(false);
    const consume = useEffectEvent(process);
    useEffect(() => {
        if (!queue.length || running.current) return;
        running.current = true;
        consume(queue[0]).finally(() => {
            running.current = false;
            setQueue((current) => current.slice(1));
        });
    }, [queue, setQueue]);
}

export default function ShippingPage() {
    const [selection, setSelection] = useState(null);
    const [active, setActive] = useState(null);
    const [activeError, setActiveError] = useState('');
    const [detailVersion, setDetailVersion] = useState(0);
    const [listVersion, setListVersion] = useState(0);
    const [creating, setCreating] = useState(false);
    const [working, setWorking] = useState(false);
    const [loadQueue, setLoadQueue] = useState([]);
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

    function beginWrite() {
        if (writeLock.current || creating || !active || active.status === 'cancelled') return null;
        detailRequest.current?.abort();
        writeLock.current = true;
        setWorking(true);
        return active;
    }

    function endWrite() {
        writeLock.current = false;
        setWorking(false);
    }

    async function saveLogistics(body) {
        const current = beginWrite();
        if (!current) return null;
        try {
            const { data } = await api(`${shipments}/${current.id}/logistics`, { method: 'PATCH', body });
            setActive({ ...current, ...data, recent_scans: current.recent_scans });
            refreshList();
            return data;
        } finally {
            endWrite();
        }
    }

    async function mutate(suffix, body) {
        if (!isOpen(active)) return null;
        const current = beginWrite();
        if (!current) return null;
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
                setActive({
                    ...(data.shipment ?? data), recent_scans: current.recent_scans,
                    issue_documents: data.issue_documents ?? [],
                });
            }
            refreshList();
            return data;
        } finally {
            endWrite();
        }
    }

    const pending = working || creating || loadQueue.length > 0;

    function refreshAll() {
        refreshList();
        if (selection !== null) {
            setActiveError('');
            setDetailVersion((value) => value + 1);
        }
    }

    useWorkbenchCommands([
        { id: 'shipping:refresh', group: '装车与发运', title: '刷新装车单', icon: RefreshCw, shortcut: 'r', disabled: pending, run: refreshAll },
    ]);

    const subtitle = active
        ? `当前装车单 ${active.shipment_no} · ${shipmentLabel(active)}`
        : '受控销售发运清单 · 扫码装车 · 发运过账';
    const live = pending ? { state: 'busy', label: creating ? '正在建单…' : '正在提交…' }
        : activeError ? { state: 'error', label: '读取失败' } : { state: 'ok', label: '已同步' };

    return (
        <Workbench
            icon={Truck}
            tone="sky"
            title="装车与发运"
            subtitle={subtitle}
            live={live}
            actions={<Button variant="secondary" disabled={pending} onClick={refreshAll} title="刷新装车单（R）">
                <RefreshCw size={14} aria-hidden="true" />刷新
            </Button>}
            bodyClassName="mes-numeric"
        >
            <div role="group" aria-label="发运步骤" className="flex flex-wrap gap-2 xl:hidden">
                <button type="button" className="ws-chip" aria-pressed={mobilePanel === 'manifest'}
                    onClick={() => setMobilePanel('manifest')}><ClipboardList size={14} aria-hidden="true" />发运清单</button>
                <button type="button" className="ws-chip" aria-pressed={mobilePanel === 'loading'}
                    onClick={() => setMobilePanel('loading')}><ScanLine size={14} aria-hidden="true" />扫码装车</button>
            </div>
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-[minmax(0,0.95fr)_minmax(0,1.05fr)]">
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
                        {active ? <LoadingPanel shipment={active} busy={pending} mutate={mutate} saveLogistics={saveLogistics}
                            loadQueue={loadQueue} setLoadQueue={setLoadQueue}
                            focusToken={mobilePanel} activeError={activeError}
                            refresh={() => { setActiveError(''); setDetailVersion((value) => value + 1); }} />
                            : <Card title="扫码装车与发运确认">
                                {activeError ? <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => openShipment(selection)}>重试</Button>}>{activeError}</InlineAlert>
                                    : selection === null ? <EmptyState icon={Truck} title="请选择或创建装车单"
                                        description="在左侧扫描托盘、箱码或成品 SN 建立发运清单，或从装车单列表中选择一张继续装车。" />
                                        : <p role="status">正在读取装车清单…</p>}
                            </Card>}
                    </motion.div>
                </div>
            </div>
        </Workbench>
    );
}

function DispatchManifest({ busy, onCreating, onCreated }) {
    const input = useRef(null);
    const [queue, setQueue] = useState([]);
    const createLock = useRef(false);
    const attempt = useRef(null);
    const [barcode, setBarcode] = useState('');
    const scanning = queue.length > 0;
    const [loaded, setLoaded] = useState([]);
    const [chosenOrder, setChosenOrder] = useState('');
    const [lineChoices, setLineChoices] = useState({});
    const [logistics, setLogistics] = useState(logisticsValues);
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

    const missingLines = rows.filter((row) => !row.line).length;
    const createHint = busy ? '正在提交，请稍候。' : scanning ? '正在核对条码，请稍候。'
        : !rows.length ? '请先扫描托盘、箱码或成品 SN 加入清单。'
            : !order ? '请选择本次发运的 ERP 销售单。'
                : missingLines ? `还有 ${missingLines} 台整机未选择销售行，请展开「查看成品 SN 与销售行」逐台选择。`
                    : overCapacity ? '所选 ERP 销售行余量不足，请调整分配。' : '';

    function note(status, message) {
        setFeedback((previous) => ({ status, message, feedbackId: (previous?.feedbackId ?? 0) + 1 }));
    }

    useWorkbenchCommands([
        { id: 'shipping:manifest-scan', group: '装车与发运', title: '扫描加入发运清单', icon: PackagePlus, shortcut: 'n',
            disabled: busy || scanning, run: () => input.current?.focus() },
        { id: 'shipping:create', group: '装车与发运', title: '创建装车单', icon: Truck, hint: createHint || undefined,
            disabled: Boolean(createHint), run: create },
    ]);

    function scan(event) {
        event.preventDefault();
        const code = input.current.value.trim();
        if (busy || createLock.current || !code) return;
        setCreateError('');
        setBarcode('');
        setQueue((current) => [...current, code]);
    }

    useScanQueue(queue, setQueue, async (code) => {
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
            note('error', `${code} · ${errorText(error)}`);
        } finally {
            requestAnimationFrame(() => input.current?.focus());
        }
    });

    async function create() {
        if (createHint || createLock.current) return;
        createLock.current = true;
        onCreating(true);
        setCreateError('');
        try {
            const logisticsPayload = Object.fromEntries(Object.entries(logistics)
                .map(([key, value]) => [key, value.trim()]).filter(([, value]) => value));
            const identity = JSON.stringify([order, rows, logisticsPayload]);
            if (attempt.current?.identity !== identity) attempt.current = { identity, number: `MES-${newOperationId()}` };
            const { data } = await api(shipments, { method: 'POST', body: {
                shipment_no: attempt.current.number, sales_order: order, rows, ...logisticsPayload,
            } });
            setLoaded([]);
            setChosenOrder('');
            setLineChoices({});
            setLogistics(logisticsValues());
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
        <Card title="新建受控销售发运清单" className="grid gap-3" actions={<span className="mes-muted text-xs">按 N 聚焦扫描</span>}>
            <form className="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_auto] items-end" onSubmit={scan}>
                <Input label="清单扫描" ref={input} scanner value={barcode} onChange={(event) => setBarcode(event.target.value)}
                    placeholder="托盘码 / 箱码 / 成品 SN" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} disabled={busy} required />
                <Button type="submit" className="min-h-[52px]" variant="secondary" disabled={busy || !barcode.trim()}
                    title={busy ? '正在提交，请稍候。' : !barcode.trim() ? '请先输入或扫描托盘码、箱码或成品 SN。' : undefined}>
                    <ScanLine size={15} aria-hidden="true" /> 加入清单
                </Button>
            </form>
            {scanning && <p role="status">正在核对条码，待处理 {queue.length} 条，可继续扫描。</p>}
            {feedback && <ScanFeedbackBanner {...feedback} />}
            {loaded.length > 0 && <>
                <Select label="ERP 销售单" value={order} disabled={busy || scanning}
                    onChange={(event) => { setChosenOrder(event.target.value); setLineChoices({}); }}
                    options={[{ value: '', label: '选择 ERP 销售单' }, ...orders.map((value) => ({ value, label: value }))]} />
                <ul className="grid gap-2" aria-label="待建单容器">
                    {loaded.map((container) => (
                        <li key={container.identifier} className="grid gap-2 rounded-lg border border-mes-border p-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <strong>{containerLabels[container.unit_type] ?? '容器'} <span className="mes-mono">{container.identifier}</span> · {container.rows.length} 台</strong>
                                <Button variant="ghost" disabled={busy || scanning} onClick={() => {
                                    setLoaded(loaded.filter((item) => item.identifier !== container.identifier));
                                    setFeedback(null);
                                    setCreateError('');
                                }}><Trash2 size={14} aria-hidden="true" />移除容器</Button>
                            </div>
                            {container.scannedCode !== container.identifier && (
                                <p className="text-sm mes-muted">条码 {container.scannedCode} 已归入{container.unit_type === 'pallet' ? '整托' : '整箱'} {container.identifier}，装车时请回扫容器标签。</p>
                            )}
                            <details open={container.rows.length <= 4 || undefined}>
                                <summary className="cursor-pointer text-sm text-mes-teal-hover">查看成品 SN 与销售行</summary>
                                <p className="mt-2 text-sm mes-muted">销售行对应 ERP 销售订单明细行，用于校验客户/产品并冲减待发余量；若下拉为空，请核对 ERP 销售订单是否已同步且产品匹配。</p>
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
                <LogisticsFields {...{ logistics, setLogistics, busy }} />
            </>}
            {createError && <InlineAlert tone="danger">{createError}</InlineAlert>}
            {createHint && <p id="shipment-create-hint" role="status" className={overCapacity ? 'text-red-700' : 'mes-muted text-sm'}>{createHint}</p>}
            <Button disabled={Boolean(createHint)} title={createHint || undefined} aria-describedby={createHint ? 'shipment-create-hint' : undefined}
                onClick={create}><Truck size={15} aria-hidden="true" />创建装车单</Button>
        </Card>
    );
}

function commonOrders(units) {
    if (!units.length) return [];
    return [...new Set(units[0].choices.map((choice) => choice.order_no))]
        .filter((order) => units.every((row) => row.choices.some((choice) => choice.order_no === order)));
}

function LogisticsSummary({ row }) {
    const summary = [
        transportModeLabels[row.transport_mode], row.vehicle_no && `车牌 ${row.vehicle_no}`,
        row.driver_name && `司机 ${row.driver_name}`, row.erp_outbound_no && `ERP出库 ${row.erp_outbound_no}`,
    ].filter(Boolean).join(' · ');
    return summary ? <span className="block text-xs mes-muted">{summary}</span> : null;
}

function ShipmentList({ revision, selected, busy, onSelect, onRefresh }) {
    const [status, setStatus] = useState('');
    const [mode, setMode] = useState('');
    const [search, setSearch] = useState('');
    const [term, setTerm] = useState('');
    useEffect(() => {
        if (search.trim() === term) return;
        const timer = setTimeout(() => { setTerm(search.trim()); setPage(1); }, 300);
        return () => clearTimeout(timer);
    }, [search, term]);
    const [page, setPage] = useState(1);
    const [result, setResult] = useState(null);
    const params = new URLSearchParams({ page, per_page: 15 });
    if (status) params.set('status', status);
    if (mode) params.set('transport_mode', mode);
    if (term) params.set('q', term);
    const query = params.toString();
    const key = `${query}:${revision}`;
    const current = result?.key === key ? result : null;
    const data = result?.query === query ? result : null;

    useEffect(() => {
        const controller = new AbortController();
        api(`${shipments}?${query}`, { signal: controller.signal }).then((response) => {
            if (!controller.signal.aborted) setResult({ ...response, key, query });
        }).catch((error) => {
            if (!controller.signal.aborted) setResult({ error, key, query });
        });
        return () => controller.abort();
    }, [key, query]);

    const menu = useContextMenu();
    const filtered = Boolean(status || mode || term);

    return (
        <Card title="装车单列表" actions={<Button variant="secondary" disabled={busy || !current} onClick={onRefresh}>
            <RefreshCw size={14} aria-hidden="true" />刷新
        </Button>} className="grid gap-2">
            <Input type="search" label="搜索发运单 / 车牌 / 司机 / ERP 出库单" value={search} maxLength={120}
                onChange={(event) => setSearch(event.target.value)} />
            <div className="grid gap-2 sm:grid-cols-2">
                <Select label="筛选运输方式" value={mode} onChange={(event) => { setMode(event.target.value); setPage(1); }}
                    options={[{ value: '', label: '全部运输方式' }, ...transportModeOptions.slice(1)]} />
                <Select label="装车单状态" value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}
                    options={[{ value: '', label: '全部' }, ...Object.entries(statusLabels).map(([value, label]) => ({ value, label }))]} />
            </div>
            {current?.error && <InlineAlert tone="danger">{errorText(current.error)}</InlineAlert>}
            {!current && <p className="text-sm mes-muted" role="status">正在读取装车单…</p>}
            {current?.data?.length === 0 && <EmptyState title="暂无装车单"
                description={filtered ? '调整搜索词、运输方式或状态筛选后再试。' : '在上方扫描托盘、箱码或成品 SN 并创建装车单。'}
                actions={filtered ? <Button variant="secondary" onClick={() => { setSearch(''); setTerm(''); setMode(''); setStatus(''); setPage(1); }}>清空筛选</Button> : undefined} />}
            <ul className="grid gap-2">
                {data?.data?.map((row) => {
                    const items = [
                        { label: row.shipment_no },
                        { t: '打开装车单', Icon: FolderOpen, disabled: busy || selected === row.id, onClick: () => onSelect(row.id) },
                        { t: '刷新列表', Icon: RefreshCw, disabled: busy, onClick: onRefresh },
                    ];
                    return <li key={row.id}>
                        <button type="button" disabled={busy} aria-current={selected === row.id ? 'true' : undefined}
                            className={`flex w-full min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border p-3 text-left transition-colors hover:border-mes-teal ${selected === row.id ? 'border-mes-teal bg-teal-50' : 'border-mes-border bg-white'}`}
                            title="右键或 Shift+F10 打开操作菜单"
                            onContextMenu={(event) => menu.open(event, items)} onKeyDown={menu.keyboard(items)}
                            onClick={() => onSelect(row.id)}>
                            <span className="min-w-0 break-all">
                                <strong className="block mes-mono">{row.shipment_no}</strong>
                                <span className="text-sm mes-muted">{row.sales_order ?? row.erp_reference ?? '—'}</span>
                                <LogisticsSummary row={row} />
                            </span>
                            <ShipmentBadge shipment={row} />
                        </button>
                    </li>;
                })}
            </ul>
            <ContextMenu {...menu.props} />
            {data?.meta?.last_page > 1 && <div className="mes-button-row">
                <Button variant="secondary" disabled={page <= 1} title={page <= 1 ? '已是第一页' : undefined} onClick={() => setPage(page - 1)}>上一页</Button>
                <span className="text-sm mes-muted mes-numeric">{page} / {data.meta.last_page} 页</span>
                <Button variant="secondary" disabled={page >= data.meta.last_page} title={page >= data.meta.last_page ? '已是最后一页' : undefined}
                    onClick={() => setPage(page + 1)}>下一页</Button>
            </div>}
        </Card>
    );
}

function ShipmentBadge({ shipment }) {
    const tones = { planned: 'info', loading: 'warning', confirmed: 'ok', cancelled: 'neutral' };
    return <Badge tone={tones[shipment.status]}>{shipmentLabel(shipment)}</Badge>;
}

function ShipmentLogistics({ shipment, busy, saveLogistics }) {
    const [draft, setDraft] = useState(null);
    const [saved, setSaved] = useState(false);
    const [error, setError] = useState('');
    const editable = shipment.status !== 'cancelled';
    const editingLogistics = editable && draft !== null;

    function toggleEdit() {
        setSaved(false);
        setError('');
        setDraft(editingLogistics ? null : logisticsValues(shipment));
    }

    async function save(event) {
        event.preventDefault();
        if (busy || !editingLogistics) return;
        setError('');
        try {
            const body = Object.fromEntries(Object.entries(draft).map(([key, value]) => [key, value.trim() || null]));
            const updated = await saveLogistics(body);
            if (!updated) return;
            setDraft(null);
            setSaved(true);
        } catch (failure) {
            setError(errorText(failure));
        }
    }

    return <Card title="物流与车辆追踪" className="grid gap-3" actions={editable && (
        <Button variant="secondary" aria-expanded={editingLogistics} disabled={busy} onClick={toggleEdit}><PencilLine size={14} aria-hidden="true" />编辑物流信息</Button>
    )}>
        {editingLogistics ? <form className="grid gap-3" onSubmit={save}>
            <LogisticsFields logistics={draft} setLogistics={setDraft} busy={busy} />
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="mes-button-row">
                <Button type="submit" disabled={busy}>保存物流信息</Button>
                <Button variant="secondary" disabled={busy} onClick={toggleEdit}>取消编辑</Button>
            </div>
        </form> : <dl className="grid gap-3 text-sm sm:grid-cols-2">
            {logisticsFields.map(({ key, label }) => <div key={key} className={key === 'notes' ? 'sm:col-span-2' : undefined}>
                <dt className="mes-muted">{label}</dt>
                <dd className="break-words font-medium">{(key === 'transport_mode' ? transportModeLabels[shipment[key]] : shipment[key]) ?? '—'}</dd>
            </div>)}
        </dl>}
        {saved && <InlineAlert tone="ok">物流信息已保存。</InlineAlert>}
    </Card>;
}

function LoadingPanel({ shipment, busy, mutate, saveLogistics, refresh, activeError, focusToken, loadQueue, setLoadQueue }) {
    const scanner = useRef(null);
    const [code, setCode] = useState('');
    const [feedback, setFeedback] = useState(null);
    const [cancel, setCancel] = useState(false);
    const [error, setError] = useState('');
    const editable = isOpen(shipment);
    const scanBlocked = busy && !loadQueue.length;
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

    useWorkbenchCommands([
        editable && { id: 'shipping:load-scan', group: '装车与发运', title: '聚焦装车回扫', icon: ScanLine, shortcut: 's',
            disabled: busy, run: () => scanner.current?.focus() },
        editable && { id: 'shipping:confirm', group: '装车与发运', title: '确认装车并发运过账', icon: Send,
            hint: ready ? undefined : '容器未全部回扫', disabled: busy || !ready, run: () => write('confirm') },
        editable && shipment.can_cancel && { id: 'shipping:cancel', group: '装车与发运', title: '取消装车', icon: Ban,
            disabled: busy, run: () => { setError(''); setCancel(true); } },
    ]);

    useScanQueue(loadQueue, setLoadQueue, async (entry) => {
        if (entry.shipmentId !== shipment.id || !editable) {
            note('error', `${entry.code} · 装车单已变化，请重新核对。`);
            return;
        }
        await write('scan', { code: entry.code });
    });

    async function write(action, body = {}) {
        setError('');
        try {
            const data = await mutate(action, body);
            if (!data) return;
            if (data.scan) {
                const success = ['loaded', 'removed'].includes(data.scan.result);
                note(success ? 'success' : 'error', `${data.scan.scanned_code} · ${resultName(data.scan)}${!success && data.scan.message ? ` · ${translateErrorMessage(data.scan.message)}` : ''}`, data.scan.id);
            } else if (action === 'cancel') {
                setCancel(false);
                setFeedback(null);
            } else if (action === 'confirm') {
                setFeedback(null);
            }
        } catch (failure) {
            if (action === 'scan') note('error', `${body.code} · ${errorText(failure)}`);
            else setError(errorText(failure));
        } finally {
            if (action !== 'cancel') requestAnimationFrame(() => scanner.current?.focus());
        }
    }

    return (
        <div className="grid grid-cols-1 gap-4">
            <Card title="扫码装车与发运确认" actions={<ShipmentBadge shipment={shipment} />} className="grid gap-3">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                        <h3 className="text-lg font-semibold break-all mes-mono">{shipment.shipment_no}</h3>
                        <p className="text-sm mes-muted">ERP 销售单 {shipment.sales_order ?? shipment.erp_reference ?? '—'}</p>
                    </div>
                    <Button variant="ghost" disabled={busy} onClick={refresh}><RefreshCw size={14} aria-hidden="true" />刷新装车记录</Button>
                </div>
                <p className="text-sm font-medium">已扫 {totals.loaded} / 总 {totals.expected} 容器</p>
                <AnimatedProgressBar value={totals.loaded} max={totals.expected} label="已扫码装车容器" />
                {activeError && <InlineAlert tone="danger">{activeError}</InlineAlert>}
                {editable && <form className="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_auto] items-end" onSubmit={(event) => {
                    event.preventDefault();
                    const value = scanner.current.value.trim();
                    if (scanBlocked || !value) return;
                    setCode('');
                    setLoadQueue((current) => [...current, { shipmentId: shipment.id, code: value }]);
                }}>
                    <Input label="物理容器回扫" ref={scanner} scanner value={code} onChange={(event) => setCode(event.target.value)}
                        placeholder="扫描托盘或箱标签，回车确认" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} disabled={scanBlocked} required />
                    <Button type="submit" className="min-h-[52px]" disabled={scanBlocked || !code.trim()}
                        title={scanBlocked ? '正在处理装车单，请稍候再回扫。' : !code.trim() ? '请先输入或扫描装车容器条码。' : '回扫码（按 S 聚焦扫描框）'}>
                        <ScanLine size={15} aria-hidden="true" /> 回扫码
                    </Button>
                </form>}
                {loadQueue.length > 0 && <p role="status">正在回扫，待处理 {loadQueue.length} 条，可继续扫描。</p>}
                {feedback && <ScanFeedbackBanner {...feedback} />}
                {error && !cancel && <InlineAlert tone="danger">{error}</InlineAlert>}
                {shipment.status === 'confirmed' && <InlineAlert tone="ok" title="装车已确认，发运已过账">
                    <p>确认时间 {formatDateTime(shipment.confirmed_at)}</p>
                    {shipment.issue_documents?.map((document) => <div key={document.document_no}>
                        <p>成品出库单 {document.document_no}</p>
                        <p>成品出库过账时间 {formatDateTime(document.posted_at)}</p>
                    </div>)}
                </InlineAlert>}
                <section aria-label="清单容器">
                    <h3 className="mb-2 font-semibold">清单容器</h3>
                    {items.length === 0 && <p className="text-sm mes-muted">此装车单暂无容器。</p>}
                    <ul className="grid gap-2">
                        {items.map((item) => <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-mes-border p-2">
                            <div className="flex min-w-0 items-center gap-2">
                                <Badge className="shrink-0" tone={item.loaded_at ? 'ok' : 'neutral'}>{item.loaded_at ? <><Check size={14} aria-hidden="true" />已扫</> : '待扫'}</Badge>
                                <span className="break-all">{containerLabels[item.unit_type] ?? '容器'} <span className="mes-mono">{item.identifier}</span> · {item.unit_count ?? 0} 台</span>
                            </div>
                            {editable && item.loaded_at && <Button variant="secondary" disabled={busy} aria-label={`卸下 ${item.identifier}`}
                                onClick={() => write(`items/${item.id}/unload`)}>卸下</Button>}
                        </li>)}
                    </ul>
                </section>
                {editable && <div className="mes-button-row">
                    {shipment.can_cancel && <Button variant="secondary" disabled={busy} onClick={() => { setError(''); setCancel(true); }}><Ban size={14} aria-hidden="true" />取消装车</Button>}
                    <Button disabled={busy || !ready} title={busy ? '正在处理装车单，请稍候。' : !ready ? '请先完成全部容器回扫装车。' : undefined}
                        onClick={() => write('confirm')}><Send size={15} aria-hidden="true" />确认装车并发运过账</Button>
                </div>}
                <ConfirmDialog open={cancel} title="取消当前装车单" onCancel={() => setCancel(false)}
                    onConfirm={() => write('cancel')} confirmLabel="取消装车" busy={busy} destructive>
                    <p>取消装车单 {shipment.shipment_no} 并释放清单容器？</p>
                    {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                </ConfirmDialog>
            </Card>
            <ShipmentLogistics key={shipment.id} {...{ shipment, busy, saveLogistics }} />
            <Card title="回扫记录">
                <DataTable label="回扫记录" rows={shipment.recent_scans ?? []} searchable={false} columns={[
                    { key: 'scanned_at', label: '时间', value: (scan) => formatDateTime(scan.scanned_at) }, { key: 'scanned_code', label: '条码', render: (scan) => <span className="mes-mono">{scan.scanned_code}</span>, value: (scan) => scan.scanned_code },
                    { key: 'result', label: '结果', render: (scan) => <Badge tone={['loaded', 'removed'].includes(scan.result) ? 'ok' : 'danger'}>{resultName(scan)}</Badge> },
                    { key: 'message', label: '说明', value: (scan) => translateErrorMessage(scan.message) },
                    { key: 'user_id', label: '操作人', value: (scan) => scan.user?.name ?? scan.user_name ?? (scan.user_id ? `#${scan.user_id}` : '—') },
                ]} emptyTitle="暂无回扫记录" emptyDescription={editable ? '在上方扫描托盘或箱标签开始装车。' : '此装车单没有回扫记录。'} />
            </Card>
        </div>
    );
}
