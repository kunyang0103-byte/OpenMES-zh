import React, { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
    Boxes, ClipboardCheck, Cpu, ExternalLink, Layers, MapPin, Pencil, Plus, Printer, RefreshCw, Search, ShieldAlert, Warehouse,
} from 'lucide-react';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedDrawer, AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import ErpMissingSerialModal, { ErpMissingSerialList } from './ErpMissingSerialModal.jsx';
import LotSerialSupplementModal from './LotSerialSupplementModal.jsx';

const warehouseApi = `${MES_API}/warehouse`;
const inventoryTabs = [
    { value: 'materials', label: '原料批次库存', icon: Boxes },
    { value: 'semi_finished', label: '半成品库存', icon: Layers },
    { value: 'finished', label: '成品整机库存', icon: Cpu },
    { value: 'bins', label: '库位管理', icon: MapPin }, { value: 'erp', label: 'ERP 同步与凭证对账', icon: RefreshCw },
];
const materialStates = {
    released: '可用', received: '待核', quarantine: '隔离冻结', quarantined: '隔离冻结', held: '质量冻结',
    consumed: '已用完', expired: '已过期', rejected: '已拒收',
};
const warehouseKinds = { raw_material: '原料库位', semi_finished: '半成品库位', finished_goods: '成品库位', mixed: '混合库位' };
export const snapshotNames = {
    inventory: '原材料库存',
    receiving: '来料入库',
    material_dispatch: 'ERP 领发料',
    finished_outbound: '成品出库',
    purchase: '采购订单',
    bom: 'BOM 清单',
    sales: '销售订单',
};
const syncScopes = { all: '全部域（仅只读拉取）', ...snapshotNames };
const feedNames = { unified: '统一快照', inventory: '原材料库存', receiving: '来料入库', material_dispatch: 'ERP 发料单', finished_outbound: '成品出库' };
const hasMissingSerials = (run) => Array.isArray(run?.missing_serial_lots) && run.missing_serial_lots.length > 0;
const availableScope = (sync, scope) => !Array.isArray(sync.available_scopes) || sync.available_scopes.includes(scope);
const syncTriggers = { schedule: '定时轮询', manual: '手动触发', cli: '命令行' };
const runStatuses = {
    running: ['执行中', 'warning'], succeeded: ['同步成功', 'ok'],
    partial: ['部分成功', 'warning'], failed: ['同步失败', 'danger'],
};
const scopeLabel = (scope) => snapshotNames[scope] ?? (scope === 'all' ? '全部域' : scope);
const runStatus = (status) => runStatuses[status] ?? ['状态未知', 'neutral'];
const snapshotConditions = { current: '正常', stale: '快照已过期', missing: '未收到快照', unavailable: '同步失败' };
const documentTypes = { material_issue: '原料出库', material_receipt: '原料入库', product_receipt: '成品入库', product_issue: '成品出库' };
const qty = (value) => value == null ? '—' : Number(value).toFixed(3);
const dateTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const errorText = (error) => syncMessage(Object.values(error.details?.errors ?? {}).flat().join('；') || error.message);

function useInventoryList(path, filters = {}) {
    const [input, setInput] = useState('');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const params = new URLSearchParams({ page, ...filters, ...(search && { q: search }) }).toString();
    const resource = usePolledResource(({ signal }) => api(`${warehouseApi}/${path}?${params}`, { signal }), { deps: [path, params], intervalMs: 0 });
    return {
        ...resource, input, setInput, page, setPage,
        search(event) {
            event.preventDefault();
            const term = input.trim();
            if (term === search && page === 1) resource.refresh();
            setSearch(term);
            setPage(1);
        },
    };
}

function FilterForm({ resource, label, placeholder, children }) {
    return <form className="ws-toolbar" role="search" aria-label={`${label}表单`} onSubmit={resource.search}>
        <Input label={label} value={resource.input} placeholder={placeholder} type="search" maxLength={120} onChange={(event) => resource.setInput(event.target.value)} />
        {children}
        <Button variant="secondary" type="submit"><Search size={15} aria-hidden="true" />查询</Button>
    </form>;
}

/** Section header of one inventory view: title, live record count and refresh (R) wired into ⌘K. */
function ViewHeader({ resource, title, description, actions }) {
    const total = resource.data?.meta?.total;
    useWorkbenchCommands([
        { id: 'inventory:refresh', group: '库存查询', title: `刷新${title}`, icon: RefreshCw, shortcut: 'r', run: resource.refresh },
    ]);
    return <div className="ws-section-h">
        <div className="ws-grow">
            <h2>{title}</h2>
            <p className="mes-numeric">{resource.loading && !resource.data ? '正在读取…' : total != null ? `共 ${total} 条 · ${description}` : description}</p>
        </div>
        <Button variant="ghost" title={`刷新${title}（R）`} onClick={resource.refresh}><RefreshCw size={15} aria-hidden="true" />刷新</Button>
        {actions}
    </div>;
}

function TableResult({ resource, rows, columns, label, rowMenu, onRowOpen, emptyTitle, emptyDescription }) {
    const meta = resource.data?.meta;
    const page = resource.page;
    return <>
        {resource.error && <InlineAlert tone="danger" title={`无法读取${label}`} actions={<Button variant="secondary" onClick={resource.refresh}>重试</Button>}>
            {errorText(resource.error)}
        </InlineAlert>}
        <DataTable label={label} rows={rows ?? []} columns={columns} loading={resource.loading && !resource.data} searchable={false}
            rowMenu={rowMenu} onRowOpen={onRowOpen} emptyTitle={emptyTitle} emptyDescription={emptyDescription} />
        {(meta?.last_page > 1 || page > 1) && <div className="mes-button-row mes-numeric">
            <Button variant="secondary" disabled={page <= 1} title={page <= 1 ? '已是第一页' : undefined} onClick={() => resource.setPage(page - 1)}>上一页</Button>
            <span>{page} / {meta?.last_page ?? '—'} 页{meta && ` · 共 ${meta.total} 条`}</span>
            <Button variant="secondary" disabled={page >= (meta?.last_page ?? page)}
                title={meta?.last_page == null ? '正在读取分页信息' : page >= meta.last_page ? '已是最后一页' : undefined} onClick={() => resource.setPage(page + 1)}>下一页</Button>
        </div>}
    </>;
}

function SemiFinishedSerials({ lot, canTrace }) {
    const units = lot.semi_finished_units ?? [];
    if (!units.length) return '暂无在库 SN';
    const outstanding = Number(lot.serial_pool?.outstanding_binding);
    return <div className="grid max-w-sm gap-1">
        {outstanding > 0 && <small className="mes-muted">已发待装 {outstanding} 件，以下为候选 SN，装配扫码后确定。</small>}
        <div className="mes-button-row max-h-28 overflow-y-auto">
            {units.map((unit) => canTrace
                ? <Link key={unit.id} className="break-all font-semibold text-teal-800 underline"
                    to={`/trace?type=serial&q=${encodeURIComponent(unit.serial_no)}`}>{unit.serial_no}</Link>
                : <span key={unit.id} className="mes-mono break-all">{unit.serial_no}</span>)}
        </div>
    </div>;
}

function MaterialInventory({ canSupplement = false, semiFinished = false, canTrace = false }) {
    const [status, setStatus] = useState('');
    const [lotId, setLotId] = useState(null);
    const title = semiFinished ? '半成品库存' : '原料批次库存';
    const resource = useInventoryList('inventory/materials', {
        ...(semiFinished && { scope: 'semi_finished' }), ...(status && { status }),
    });
    const columns = [
        { key: 'lot_number', label: '批次号', render: (row) => <strong>{row.lot_number}</strong> },
        { key: 'material', label: '物料 / 版本', value: (row) => row.material?.code, render: (row) => <>{row.material?.code} {row.material?.name}<br />{row.revision ?? '—'}</> },
        !semiFinished && { key: 'supplier_lot_no', label: '供应商批号' },
        { key: 'bin', label: '仓库 / 库位', sortable: false, render: (row) => <>{row.warehouse?.code ?? '—'} / {row.bin?.code ?? '—'}{row.bin?.is_quarantine && '（隔离区）'}</> },
        { key: 'quantity_available', label: '批次可用量', numeric: true, render: (row) => `${qty(row.quantity_available)} ${row.unit_of_measure ?? ''}` },
        !semiFinished && { key: 'on_hand_qty', label: '在库量', numeric: true, render: (row) => qty(row.on_hand_qty) },
        !semiFinished && { key: 'expiry_date', label: '有效期至', render: (row) => <span className="mes-numeric">{row.expiry_date?.slice(0, 10) ?? '—'}</span> },
        { key: 'status', label: '状态', render: (row) => <Badge tone={row.is_held || row.status === 'quarantine' ? 'danger' : row.status === 'released' ? 'ok' : 'warning'}>
            {materialStates[row.is_held ? 'held' : row.status] ?? row.status}
        </Badge> },
        semiFinished && { key: 'semi_finished_units', label: '在库半成品 SN', sortable: false,
            render: (row) => <SemiFinishedSerials lot={row} canTrace={canTrace} /> },
        !semiFinished && { key: 'serial_pool', label: '零件 SN', sortable: false, render: (row) => row.material?.tracking_type === 'serial'
            ? <div className="mes-button-row">
                {Number(row.serial_pool?.serial_deficit) > 0
                    ? <Badge tone="warning">缺 {row.serial_pool.serial_deficit} 个 SN</Badge>
                    : <Badge tone="teal">SN 已录 {row.serial_pool?.available_registered ?? 0}</Badge>}
                {canSupplement && <Button variant="secondary" onClick={() => setLotId(row.id)}>补录 / 打印 SN</Button>}
            </div> : '—' },
    ].filter(Boolean);

    const serialLot = (row) => row.material?.tracking_type === 'serial';
    return <section className="mes-card mes-form">
        <ViewHeader resource={resource} title={title} description={semiFinished
            ? canTrace ? '点击在库半成品 SN 查看生产履历与物料追溯' : '半成品批次、库位与在库 SN'
            : '批次可用量、在库量、有效期与零件 SN 登记'} />
        <FilterForm resource={resource} label={semiFinished ? '搜索半成品批次' : '搜索原料批次'} placeholder={semiFinished ? '批号、物料编码或名称' : '批号、供应商批号或物料'}>
            <Select label="批次状态" value={status} onChange={(event) => { setStatus(event.target.value); resource.setPage(1); }}>
                <option value="">库存批次</option><option value="released">可用</option><option value="received">待核</option>
                <option value="quarantined">隔离冻结</option><option value="held">质量冻结</option>
                <option value="consumed">已用完</option><option value="expired">已过期</option><option value="rejected">已拒收</option>
            </Select>
        </FilterForm>
        <TableResult resource={resource} rows={resource.data?.data} columns={columns} label={title}
            rowMenu={canSupplement ? (row) => serialLot(row) ? [
                { label: `${row.lot_number} · ${row.material?.code ?? ''}` },
                { t: '补录 / 打印 SN', Icon: Printer, r: '双击', onClick: () => setLotId(row.id) },
            ] : [] : undefined}
            onRowOpen={canSupplement ? (row) => { if (serialLot(row)) setLotId(row.id); } : undefined}
            emptyTitle={resource.input || status ? `没有符合条件的${semiFinished ? '半成品' : '原料'}批次` : semiFinished ? '暂无半成品库存' : '暂无库存批次'}
            emptyDescription={resource.input || status ? '调整搜索词或批次状态后再试。' : semiFinished ? '半成品完工扫码入库后，批次会出现在这里。' : '来料收货并上架后，批次会出现在这里。'} />
        {canSupplement && <LotSerialSupplementModal open={Boolean(lotId)} lotId={lotId} onClose={() => setLotId(null)} onSaved={resource.refresh} />}
    </section>;
}

function FinishedGoods() {
    const { role, can } = useAuth();
    const canTrace = role !== 'after_sales' && can('view work orders');
    const reportUrl = (serial) => `${MES_API}/trace/factory-test-report?${new URLSearchParams({ q: serial }).toString()}`;
    const resource = useInventoryList('inventory/finished-goods');
    const columns = [
        { key: 'serial', label: '整机 SN', render: (row) => <strong className="mes-numeric">{row.serial}</strong> },
        { key: 'order_no', label: '工单', render: (row) => <Link to={`/orders/${row.work_order_id}`}>{row.order_no}</Link> },
        { key: 'bin_code', label: '成品库位' },
        { key: 'package_status', label: '包装状态', render: (row) => <Badge tone={row.package_status === 'packed' ? 'ok' : 'warning'}>{row.package_status === 'packed' ? '已包装' : '待包装'}</Badge> },
        { key: 'fqc_at', label: 'FQC 时间', render: (row) => <span className="mes-numeric">{dateTime(row.fqc_at)}</span> },
        { key: 'document_no', label: '入库单号', render: (row) => <span className="mes-numeric">{row.document_no ?? '—'}</span> },
        ...(canTrace ? [{
            key: 'report', label: '出厂测试报告', sortable: false,
            render: (row) => row.serial ? <a className="mes-link whitespace-nowrap" href={reportUrl(row.serial)} download>导出 PDF</a> : '—',
        }] : []),
    ];
    const navigate = useNavigate();
    return <section className="mes-card mes-form">
        <ViewHeader resource={resource} title="成品整机库存" description="FQC 合格入库的整机 SN 与包装状态" />
        <FilterForm resource={resource} label="搜索成品" placeholder="整机 SN、工单号或库位" />
        <TableResult resource={resource} rows={resource.data?.data} columns={columns} label="成品整机库存"
            rowMenu={(row) => row.work_order_id ? [
                { label: row.serial },
                { t: `查看工单 ${row.order_no ?? ''}`.trim(), Icon: ExternalLink, r: '双击', onClick: () => navigate(`/orders/${row.work_order_id}`) },
                ...(canTrace && row.serial ? [{ t: '导出出厂测试报告 (PDF)', Icon: Printer, onClick: () => { window.location.assign(reportUrl(row.serial)); } }] : []),
            ] : []}
            onRowOpen={(row) => { if (row.work_order_id) navigate(`/orders/${row.work_order_id}`); }}
            emptyTitle={resource.input ? '没有匹配的成品' : '暂无成品库存'}
            emptyDescription={resource.input ? '换个整机 SN、工单号或库位再试。' : 'FQC 合格并入库的整机会显示在这里。'} />
    </section>;
}

function WarehouseForm({ warehouses, onSaved }) {
    const [kind, setKind] = useState('semi_finished');
    const [code, setCode] = useState('');
    const [name, setName] = useState('');
    const [isDefault, setIsDefault] = useState(false);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const previousDefault = warehouses.find((item) => item.kind === kind && item.is_default);
    const disabled = busy || !code.trim() || !name.trim();

    async function save(event) {
        event.preventDefault();
        if (disabled) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${warehouseApi}/warehouses`, {
                method: 'POST', body: { kind, code: code.trim(), name: name.trim(), is_default: isDefault },
            });
            onSaved('仓库已创建，可继续新建库位。', data.id);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={save}>
        <Select label="仓库类型" required value={kind} onChange={(event) => setKind(event.target.value)}>
            <option value="semi_finished">半成品仓</option><option value="raw_material">原料仓</option>
            <option value="finished_goods">成品仓</option><option value="mixed">混合仓</option>
        </Select>
        <Input label="仓库编码" required maxLength={50} value={code} onChange={(event) => setCode(event.target.value)} />
        <Input label="仓库名称" required maxLength={255} value={name} onChange={(event) => setName(event.target.value)} />
        <label><input type="checkbox" checked={isDefault} onChange={(event) => setIsDefault(event.target.checked)} /> 设为该类型默认仓库</label>
        {isDefault && previousDefault && <p className="mes-muted">保存后将替换当前默认仓库「{previousDefault.code} · {previousDefault.name}」。</p>}
        {error && <InlineAlert tone="danger" title="创建仓库失败">{error}</InlineAlert>}
        <Button type="submit" disabled={disabled} title={busy ? '正在保存仓库' : disabled ? '请填写仓库编码和名称' : undefined}>{busy ? '保存中…' : '保存仓库'}</Button>
    </form>;
}

function BinForm({ bin, warehouses, defaultWarehouseId, onSaved }) {
    const [code, setCode] = useState(bin?.code ?? '');
    const [name, setName] = useState(bin?.name ?? '');
    const [warehouseId, setWarehouseId] = useState(bin?.warehouse_id ?? defaultWarehouseId);
    const [active, setActive] = useState(bin?.is_active ?? true);
    const [quarantine, setQuarantine] = useState(bin?.is_quarantine ?? false);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const allowsQuarantine = (id) => ['raw_material', 'mixed'].includes(
        bin?.warehouse?.kind ?? warehouses.find((item) => String(item.id) === String(id))?.kind,
    );
    const canQuarantine = allowsQuarantine(warehouseId);
    const saveHint = busy ? '正在保存库位' : !bin && !warehouseId ? '请先选择所属仓库'
        : !code.trim() || !name.trim() ? '请填写库位编码和名称' : undefined;

    async function save(event) {
        event.preventDefault();
        if (busy || !code.trim() || !name.trim()) return;
        setBusy(true);
        setError('');
        try {
            await api(`${warehouseApi}/bins${bin ? `/${bin.id}` : ''}`, {
                method: bin ? 'PUT' : 'POST',
                body: { code: code.trim(), name: name.trim(), is_active: active, is_quarantine: canQuarantine && quarantine,
                    ...(!bin && { warehouse_id: Number(warehouseId) }) },
            });
            onSaved(bin ? '库位已更新' : '库位已创建');
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={save}>
        {bin ? <Input label="所属仓库" readOnly value={bin.warehouse ? `${bin.warehouse.code} · ${bin.warehouse.name}` : `#${bin.warehouse_id}`}
            hint="所属仓库创建后不可变更。" />
            : <Select label="所属仓库" required value={warehouseId} onChange={(event) => {
                setWarehouseId(event.target.value);
                if (!allowsQuarantine(event.target.value)) setQuarantine(false);
            }}>
                <option value="">{warehouses.length ? '请选择仓库' : '暂无仓库'}</option>
                {warehouses.map((item) => <option key={item.id} value={item.id}>{item.code} · {item.name}</option>)}
            </Select>}
        <Input label="库位编码" required maxLength={128} value={code} onChange={(event) => setCode(event.target.value)} />
        <Input label="库位名称" required maxLength={160} value={name} onChange={(event) => setName(event.target.value)} />
        <label><input type="checkbox" checked={active} onChange={(event) => setActive(event.target.checked)} /> 启用库位</label>
        {canQuarantine && <label><input type="checkbox" checked={quarantine} onChange={(event) => setQuarantine(event.target.checked)} /> 待处理隔离区</label>}
        {error && <InlineAlert tone="danger" title="保存库位失败">{error}</InlineAlert>}
        <Button type="submit" disabled={Boolean(saveHint)} title={saveHint}>{busy ? '保存中…' : '保存库位'}</Button>
    </form>;
}

function WarehouseBins({ canManage }) {
    const [status, setStatus] = useState('true');
    const [drawer, setDrawer] = useState(null);
    const [notice, setNotice] = useState('');
    const [warehouseId, setWarehouseId] = useState('');
    const resource = useInventoryList('bins', { is_active: status, ...(warehouseId && { warehouse_id: warehouseId }) });
    const rows = resource.data?.data ?? [];
    const warehouses = resource.data?.meta?.warehouses ?? [];
    function saved(message, newWarehouseId) {
        setDrawer(null);
        setNotice(message);
        if (newWarehouseId) {
            setWarehouseId(String(newWarehouseId));
            resource.setPage(1);
        } else {
            resource.refresh();
        }
    }
    const columns = [
        { key: 'warehouse', label: '仓库', value: (row) => row.warehouse?.code, render: (row) => row.warehouse ? `${row.warehouse.code} · ${row.warehouse.name}` : `#${row.warehouse_id}` },
        { key: 'code', label: '库位编码', render: (row) => <strong>{row.code}</strong> },
        { key: 'name', label: '库位名称', render: (row) => <>{row.name}{row.is_quarantine && '（隔离区）'}</> },
        { key: 'type', label: '库位类型', render: (row) => row.is_quarantine || row.type === 'quarantine'
            ? <Badge tone="danger"><ShieldAlert size={16} aria-hidden="true" />待处理隔离区</Badge> : warehouseKinds[row.type] ?? '普通库位' },
        { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
        ...(canManage ? [{ key: 'actions', label: '操作', sortable: false, render: (row) => <Button variant="secondary" onClick={() => setDrawer({ bin: row })}>编辑库位</Button> }] : []),
    ];

    useWorkbenchCommands([
        canManage && { id: 'inventory:warehouse:create', group: '库存查询', title: '新建仓库', icon: Warehouse, run: () => setDrawer({ warehouse: true }) },
        canManage && { id: 'inventory:bin:create', group: '库存查询', title: '新建库位', icon: Plus, shortcut: 'n', run: () => setDrawer({ bin: null }) },
    ]);

    return <section className="mes-card mes-form">
        <ViewHeader resource={resource} title="库位管理" description="仓库库位、隔离区与启用状态"
            actions={canManage && <>
                <Button variant="secondary" onClick={() => setDrawer({ warehouse: true })}><Warehouse size={15} aria-hidden="true" />新建仓库</Button>
                <Button title="新建库位（N）" onClick={() => setDrawer({ bin: null })}><Plus size={15} aria-hidden="true" />新建库位</Button>
            </>} />
        <div>
            <FilterForm resource={resource} label="搜索库位" placeholder="编码或名称">
                <Select label="筛选仓库" value={warehouseId} onChange={(event) => { setWarehouseId(event.target.value); resource.setPage(1); }}>
                    <option value="">全部仓库</option>
                    {warehouses.map((row) => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
                </Select>
                <Select label="库位启用状态" value={status} onChange={(event) => { setStatus(event.target.value); resource.setPage(1); }}>
                    <option value="true">已启用</option><option value="false">已停用</option>
                </Select>
            </FilterForm>
        </div>
        {notice && <InlineAlert tone="ok" title={notice} />}
        <TableResult resource={resource} rows={rows} columns={columns} label="库位"
            rowMenu={canManage ? (row) => [
                { label: `${row.code} · ${row.name}` },
                { t: '编辑库位', Icon: Pencil, r: '双击', onClick: () => setDrawer({ bin: row }) },
            ] : undefined}
            onRowOpen={canManage ? (row) => setDrawer({ bin: row }) : undefined}
            emptyTitle={resource.input || warehouseId ? '没有符合条件的库位' : status === 'true' ? '暂无启用的库位' : '暂无停用的库位'}
            emptyDescription={canManage ? warehouses.length ? '调整筛选条件，或新建一个库位。' : '请先新建仓库，再为仓库创建库位。' : '调整筛选条件后再试。'} />
        <AnimatedDrawer open={Boolean(drawer)} title={drawer?.warehouse ? '新建仓库' : drawer?.bin ? '编辑库位' : '新建库位'} onClose={() => setDrawer(null)}>
            {drawer?.warehouse ? <WarehouseForm warehouses={warehouses} onSaved={saved} />
                : drawer && <BinForm bin={drawer.bin} warehouses={warehouses} defaultWarehouseId={warehouseId} onSaved={saved} />}
        </AnimatedDrawer>
    </section>;
}

// Keep connection details out of the UI even if an upstream error escapes server-side masking.
function syncMessage(value, fallback = '错误详情已隐藏，请联系系统管理员。') {
    if (typeof value !== 'string' || !value.trim()) return fallback;
    if (/MES_ERP_|\.env\b/i.test(value)) return '请联系管理员检查 ERP 只读数据源配置。';
    const address = /:\/\/|(?:^|[\s([{:：])[\\/][\w.-]+[\\/]|(?:[\w-]+\.)+[a-z]{2,}\b|\b(?:\d{1,3}\.){3}\d{1,3}\b/i;
    const credential = /authorization|bearer\s|(?:token|secret|password|api[_-]?key)\s*[:=]/i;
    return address.test(value) || credential.test(value) ? fallback : value.trim();
}

function RunBadge({ status }) {
    const [label, tone] = runStatus(status);
    return <Badge tone={tone}>{label}</Badge>;
}

const summaryColumns = [
    { key: 'domain', label: '同步范围', value: (row) => scopeLabel(row.domain) },
    { key: 'imported', label: '导入', numeric: true }, { key: 'updated', label: '更新', numeric: true },
    { key: 'skipped', label: '跳过', numeric: true }, { key: 'errors', label: '错误', numeric: true },
];

function RunDetail({ run, serialProps }) {
    const rows = Object.entries(run.summary ?? {}).map(([domain, counts]) => ({ domain, ...counts }));
    return <div className="mes-form">
        <div className="mes-button-row">
            <time>{dateTime(run.started_at)}</time>
            <span>{scopeLabel(run.source_scope)}</span>
            <RunBadge status={run.status} />
        </div>
        {run.error_message && <InlineAlert tone={run.status === 'failed' ? 'danger' : 'warning'}>{syncMessage(run.error_message)}</InlineAlert>}
        <DataTable label="各域同步统计" searchable={false} rows={rows} columns={summaryColumns} rowKey={(row) => row.domain} />
        {serialProps && <ErpMissingSerialList {...serialProps} />}
        {Array.isArray(run.error_samples) && run.error_samples.length > 0 && <section className="grid gap-2">
            <h3>错误示例</h3>
            <ul className="grid gap-2 break-words">{run.error_samples.map(({ domain, row, ref, message }, index) => <li key={index}>
                <strong>{scopeLabel(domain)}</strong>{row != null && ` · 第 ${row} 行`}
                {ref && ` · ${syncMessage(ref, '编号已隐藏')}`} · {syncMessage(message)}
            </li>)}</ul>
        </section>}
    </div>;
}

export function ErpSyncControls({ sync, trigger, disabled, buttonLabel, buttonVariant, onSynced, loadRun, detailTitle, canSupplement }) {
    const [selection, setSelection] = useState('');
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState(null);
    const [pendingRun, setPendingRun] = useState(null);
    const [dialog, setDialog] = useState(null);
    const [detailError, setDetailError] = useState('');
    const scopes = Object.keys(snapshotNames).filter((value) => availableScope(sync, value));
    const defaultScope = scopes.length === 1 || !availableScope(sync, 'all') ? scopes[0] : 'all';
    const source = selection && availableScope(sync, selection) ? selection : defaultScope;
    const pendingHint = busy ? '正在同步 ERP，请等待本次同步完成' : pendingRun != null ? '正在读取同步明细，请稍候' : undefined;
    const syncHint = pendingHint ?? (disabled ? '尚未配置 ERP 只读同步，请先配置数据源'
        : !source ? '暂无可用的同步范围，请检查 ERP 只读通道配置' : undefined);
    const blocked = Boolean(syncHint);

    function updateRun(data) {
        setDialog((active) => active?.run.id === data.id ? { ...active, run: data } : active);
        setNotice((previous) => previous?.run?.id === data.id ? { ...previous, run: data } : previous);
    }

    const serialProps = dialog?.showSerials && { run: dialog.run, canSupplement, loadRun, onSynced, onRunChange: updateRun };

    async function triggerSync() {
        if (!trigger || blocked) return;
        setBusy(true);
        setNotice(null);
        setDetailError('');
        try {
            const { data } = await trigger(source);
            const [label, tone] = runStatus(data.status);
            setNotice({ tone, title: `${scopeLabel(source)} · ${label}`, message: data.error_message && syncMessage(data.error_message), run: data });
            if (hasMissingSerials(data)) setDialog({ run: data, showSerials: true, mode: 'missing' });
            onSynced?.();
        } catch (failure) {
            setNotice({
                tone: 'danger', title: failure.status === 409 ? '同步请求冲突，请稍后重试' : '无法启动 ERP 同步',
                message: syncMessage(errorText(failure)),
            });
        } finally {
            setBusy(false);
        }
    }

    async function openRunDetail(runId, mode = 'detail') {
        if (pendingRun != null || busy) return;
        setPendingRun(runId);
        setDetailError('');
        try {
            const { data } = await loadRun(runId);
            setNotice((previous) => previous?.run?.id === data.id ? { ...previous, run: data } : previous);
            setDialog({ run: data, showSerials: hasMissingSerials(data), mode });
        } catch (failure) {
            setDetailError(syncMessage(errorText(failure)));
        } finally {
            setPendingRun(null);
        }
    }

    const columns = [
        { key: 'started_at', label: '开始时间', render: (row) => dateTime(row.started_at) },
        { key: 'trigger', label: '触发方式', value: (row) => syncTriggers[row.trigger] ?? '未知' },
        { key: 'source_scope', label: '同步范围', value: (row) => scopeLabel(row.source_scope) },
        { key: 'status', label: '状态', render: (row) => <RunBadge status={row.status} /> },
        { key: 'duration_ms', label: '耗时', numeric: true, render: (row) => row.duration_ms != null ? `${row.duration_ms} ms` : '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <Button variant="secondary" disabled={Boolean(pendingHint)} title={pendingHint}
            onClick={() => openRunDetail(row.id)}>{pendingRun === row.id ? '读取中…' : '查看明细'}</Button> },
    ];

    return <>
        {sync.configured_feeds && Object.values(sync.configured_feeds).some(Boolean) && <div className="mes-button-row" aria-label="ERP 只读通道">
            {Object.entries(feedNames).map(([key, name]) => sync.configured_feeds[key]
                ? <Badge key={key} tone="ok">{name}已接通</Badge> : null)}
        </div>}
        {sync.last_error && <InlineAlert tone="warning" title="最近一次同步错误">{syncMessage(sync.last_error)}</InlineAlert>}
        {trigger && <div className="mes-button-row" style={{ alignItems: 'end' }}>
            <Select label="同步范围" value={source ?? 'all'} disabled={blocked} onChange={(event) => setSelection(event.target.value)}>
                {Object.entries(syncScopes).map(([value, label]) => <option key={value} value={value} disabled={!availableScope(sync, value)}>
                    {value === 'all' && scopes.length < Object.keys(snapshotNames).length ? '全部已接通范围（只读）' : label}
                    {!availableScope(sync, value) && '（未配置）'}
                </option>)}
            </Select>
            <Button variant={buttonVariant} disabled={blocked} title={syncHint} onClick={triggerSync}>{busy ? '同步中…' : buttonLabel}</Button>
        </div>}
        {notice && <InlineAlert tone={notice.tone} title={notice.title} actions={hasMissingSerials(notice.run) &&
            <Button variant="secondary" disabled={Boolean(pendingHint)} title={pendingHint} onClick={() => openRunDetail(notice.run.id, 'missing')}>
                查看缺 SN 清单（{notice.run.missing_serial_lots.length} 批）
            </Button>}>{notice.message}</InlineAlert>}
        {detailError && <InlineAlert tone="danger" title="无法读取同步明细">{detailError}</InlineAlert>}
        {Array.isArray(sync.recent_runs) && sync.recent_runs.length > 0 && <>
            <h3>最近 ERP 只读同步记录</h3>
            <DataTable label="最近 ERP 只读同步记录" searchable={false} rows={sync.recent_runs} columns={columns} />
        </>}
        <AnimatedModal open={dialog?.mode === 'detail'} size={serialProps ? 'xl' : 'lg'} title={detailTitle} onClose={() => setDialog(null)}>
            {dialog?.mode === 'detail' && <RunDetail run={dialog.run} serialProps={serialProps} />}
        </AnimatedModal>
        {dialog?.mode === 'missing' && (serialProps
            ? <ErpMissingSerialModal {...serialProps} onClose={() => setDialog(null)} />
            : <AnimatedModal open title="ERP 同步缺 SN 提醒" onClose={() => setDialog(null)}>
                <InlineAlert tone="ok">本次 ERP 同步已无待补录的零件 SN。</InlineAlert>
            </AnimatedModal>)}
    </>;
}

export function ErpSnapshotStatus({ sync, canManage = false, onSynced }) {
    const sources = sync.sources ?? [];
    const outdated = sources.some((source) => availableScope(sync, source.source) && source.condition !== 'current');
    const warning = outdated || sync.configured === false || Boolean(sync.last_error || sync.failed_at);

    function triggerSync(source) {
        return api(`${warehouseApi}/erp/sync`, { method: 'POST', body: { source } });
    }

    return <Card title="ERP 快照时效" actions={<Badge tone={warning ? 'warning' : 'ok'}>{warning ? '需要核对' : '同步正常'}</Badge>}>
        <div className="mes-form">
            {sync.configured !== undefined && <div className="mes-button-row">
                {sync.configured === false ? <>
                    <Badge tone="warning">未配置只读接口</Badge>
                    <span className="mes-muted">请联系系统管理员配置只读拉取地址后再同步。</span>
                </> : sync.auto_sync_enabled
                    ? <Badge tone="ok">只读自动轮询 · 每 {sync.interval_minutes ?? 5} 分钟</Badge>
                    : <Badge tone="neutral">只读同步（自动轮询已停用）</Badge>}
            </div>}
            {outdated && <InlineAlert tone="warning" title="ERP 快照可能不是最新数据">请核对各项快照的时间与状态。</InlineAlert>}
            <div className="mes-button-row mes-numeric">
                <span>上次同步成功 {dateTime(sync.last_success_at)}</span>
                {sync.failed_at && <Badge tone="danger">同步失败 {dateTime(sync.failed_at)}</Badge>}
            </div>
            <div className="mes-kpi-grid">
                {sources.map((source) => <div key={source.source} className="mes-form" style={{ gap: '.35rem' }}>
                    <strong>{snapshotNames[source.source] ?? source.source}</strong>
                    {availableScope(sync, source.source)
                        ? <Badge tone={source.condition === 'current' ? 'ok' : 'warning'}>{snapshotConditions[source.condition] ?? source.condition}</Badge>
                        : <Badge tone="neutral">未配置</Badge>}
                    <span className="mes-numeric">{dateTime(source.snapshot_at)}</span>
                </div>)}
            </div>
            <ErpSyncControls sync={sync} trigger={canManage ? triggerSync : undefined} disabled={sync.configured === false} canSupplement={canManage || undefined}
                buttonLabel="立即只读同步" buttonVariant="secondary" onSynced={onSynced} detailTitle="ERP 只读同步明细"
                loadRun={(runId) => api(`${warehouseApi}/erp/sync-runs/${runId}`)} />
        </div>
    </Card>;
}

const hasErpReceipt = (row) => Boolean(row.erp_synced_at) || row.erp_status === 'acknowledged';
const hasManualEvidence = (row) => row.manual_reconciled ?? Boolean(row.manual_reconcile);
const manualReference = (row) => row.manual_erp_reference ?? row.manual_reconcile?.erp_reference;

function reconciliationStatus(row) {
    if (hasErpReceipt(row)) return ['ERP 已自动同步', 'ok'];
    if (hasManualEvidence(row)) return ['人工已记凭证', 'info'];
    return ['待 ERP 回执', 'warning'];
}

function ReconcileForm({ document, onSaved }) {
    const [reference, setReference] = useState(manualReference(document) ?? document.erp_reference ?? '');
    const [notes, setNotes] = useState(document.manual_reconcile?.erp_notes ?? '');
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    async function save(event) {
        event.preventDefault();
        if (!reference.trim() || busy) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${warehouseApi}/erp/stock-documents/${document.id}/reconcile`, {
                method: 'POST', body: { erp_reference: reference.trim(), erp_notes: notes.trim() || null },
            });
            onSaved(data);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form className="mes-form" onSubmit={save}>
        <strong className="mes-numeric">{document.document_no}</strong>
        <InlineAlert tone="info" title="登记人工对账依据">正式 ERP 回执到达后才会更新库存单据的导出状态。</InlineAlert>
        <Input label="ERP 对账凭证号" required maxLength={128} value={reference} readOnly={hasManualEvidence(document)}
            onChange={(event) => setReference(event.target.value)} />
        <Input label="对账备注" maxLength={1500} value={notes} onChange={(event) => setNotes(event.target.value)} />
        {error && <InlineAlert tone="danger" title="对账登记失败">{error}</InlineAlert>}
        <Button type="submit" disabled={busy || !reference.trim()} title={busy ? '正在保存对账记录' : !reference.trim() ? '请填写人工对账依据' : undefined}>
            {busy ? '保存中…' : '保存人工对账'}
        </Button>
    </form>;
}

function ErpReconciliation({ canManage = false }) {
    const [unsynced, setUnsynced] = useState(false);
    const [selected, setSelected] = useState(null);
    const [saved, setSaved] = useState(null);
    const resource = useInventoryList('erp/reconciliation', unsynced ? { unsynced_only: 'true' } : {});
    const data = resource.data?.data;
    const columns = [
        { key: 'document_no', label: '已过账库存单据', render: (row) => <strong className="mes-numeric">{row.document_no}</strong> },
        { key: 'type', label: '单据类型', render: (row) => documentTypes[row.type] ?? row.type },
        { key: 'work_order', label: '关联单据', sortable: false, render: (row) => <div className="mes-button-row">
            {row.work_order && <Link to={`/orders/${row.work_order.id}`}>{row.work_order.order_no}</Link>}
            {row.voucher && <Link to={`/warehouse/issues?voucher=${encodeURIComponent(row.voucher.id)}`}>{row.voucher.voucher_no}</Link>}
        </div> },
        { key: 'posted_at', label: '过账时间', render: (row) => <time className="mes-numeric">{dateTime(row.posted_at)}</time> },
        { key: 'erp_status', label: '对账状态', value: (row) => reconciliationStatus(row)[0], render: (row) => {
            const [label, tone] = reconciliationStatus(row);
            const manualOnly = hasManualEvidence(row) && !hasErpReceipt(row);
            return <div>
                <Badge tone={tone}>{label}</Badge>
                {manualOnly && <p className="mes-muted">仍待 ERP 回执</p>}
                {row.erp_reference && <p className="mes-numeric">{manualOnly && '原单参考号 '}{row.erp_reference}</p>}
                {row.erp_synced_at && <time className="mes-numeric">{dateTime(row.erp_synced_at)}</time>}
            </div>;
        } },
        { key: 'manual_reconcile', label: '人工对账依据', sortable: false, render: (row) => hasManualEvidence(row) ? <>
            <strong className="mes-numeric">{manualReference(row)}</strong>
            {row.manual_reconcile?.erp_notes && <p>{row.manual_reconcile.erp_notes}</p>}
            <p className="mes-muted mes-numeric">
                {dateTime(row.manual_reconciled_at ?? row.manual_reconcile?.recorded_at)}
                {row.reconciled_by_name && ` · ${row.reconciled_by_name}`}
            </p>
        </> : '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => !hasErpReceipt(row) &&
            <Button variant="secondary" onClick={() => setSelected(row)}>{hasManualEvidence(row) ? '编辑对账备注' : '人工对账'}</Button> },
    ];

    const navigate = useNavigate();
    function reconcileMenu(row) {
        const items = [{ label: row.document_no }];
        if (!hasErpReceipt(row)) {
            items.push({ t: hasManualEvidence(row) ? '编辑对账备注' : '人工对账', Icon: ClipboardCheck, r: '双击', onClick: () => setSelected(row) });
        }
        if (row.work_order || row.voucher) items.push('-');
        if (row.work_order) items.push({ t: `查看工单 ${row.work_order.order_no}`, Icon: ExternalLink, onClick: () => navigate(`/orders/${row.work_order.id}`) });
        if (row.voucher) items.push({ t: `查看发料单 ${row.voucher.voucher_no}`, Icon: ExternalLink, onClick: () => navigate(`/warehouse/issues?voucher=${encodeURIComponent(row.voucher.id)}`) });
        return items.length > 1 ? items : [];
    }

    return <div className="mes-stack">
        {data?.erp_sync && <ErpSnapshotStatus sync={data.erp_sync} canManage={canManage} onSynced={resource.refresh} />}
        <section className="mes-card mes-form">
        <ViewHeader resource={resource} title="库存单据对账" description="已过账库存单据的 ERP 回执与人工对账依据" />
        <FilterForm resource={resource} label="搜索库存凭证" placeholder="库存单号或 ERP 凭证号">
            <label style={{ alignSelf: 'center' }}><input type="checkbox" checked={unsynced} onChange={(event) => {
                setUnsynced(event.target.checked); resource.setPage(1);
            }} /> 仅看未回执</label>
        </FilterForm>
        {saved && <InlineAlert tone="ok" title={`已登记 ${saved.document_no} 的人工对账依据`} />}
        <TableResult resource={resource} rows={data?.stock_documents} columns={columns} label="库存单据对账"
            rowMenu={reconcileMenu} onRowOpen={(row) => { if (!hasErpReceipt(row)) setSelected(row); }}
            emptyTitle={unsynced ? '没有待回执的库存单据' : '暂无已过账库存单据'}
            emptyDescription={unsynced ? '所有库存单据均已收到 ERP 回执或登记人工对账。' : '仓库过账后的库存单据会在这里等待 ERP 回执。'} />
        </section>
        <AnimatedModal open={Boolean(selected)} title="人工对账" onClose={() => setSelected(null)}>
            {selected && <ReconcileForm document={selected} onSaved={(result) => {
                setSelected(null); setSaved(result); resource.refresh();
            }} />}
        </AnimatedModal>
    </div>;
}

export default function InventoryErpPage() {
    const { can, role, user } = useAuth();
    const roles = (user?.roles ?? []).map((item) => String(item?.key ?? item?.slug ?? item?.name ?? item).toLowerCase().replace(/[\s_]+/g, '-'));
    const canManage = can('*') || role === 'admin' || role === 'warehouse-manager'
        || roles.includes('admin') || roles.includes('warehouse-manager');
    const [params, setParams] = useSearchParams();
    const tabs = inventoryTabs.filter((item) => item.value !== 'erp' || canManage || can('receiving.receive'));
    const tab = tabs.find((item) => item.value === params.get('tab'))?.value ?? 'materials';

    function setTab(value) {
        const next = new URLSearchParams(params);
        if (value === 'materials') next.delete('tab');
        else next.set('tab', value);
        setParams(next, { replace: true });
    }

    return <Workbench
        icon={Warehouse}
        tone="sky"
        title="库存查询"
        subtitle={tabs.some((item) => item.value === 'erp') ? '原料、半成品、成品整机、库位与 ERP 凭证对账' : '原料、半成品、成品整机与库位'}
        views={tabs}
        view={tab}
        onViewChange={setTab}
        viewsId="inventory"
        viewsLabel="库存与 ERP"
        bodyClassName="mes-numeric"
    >
        {tab === 'materials' && <MaterialInventory canSupplement={canManage || can('receiving.receive')} />}
        {tab === 'semi_finished' && <MaterialInventory semiFinished canTrace={can('view work orders')} />}
        {tab === 'finished' && <FinishedGoods />}
        {tab === 'bins' && <WarehouseBins canManage={canManage} />}
        {tab === 'erp' && <ErpReconciliation canManage={canManage} />}
    </Workbench>;
}
