import { flushSync } from 'react-dom';
import React, { useEffect, useState } from 'react';
import {
    ClipboardCheck, Download, History, Layers, PenLine, Plus, Printer, RefreshCw, Settings2,
} from 'lucide-react';
import Workbench, { Divider } from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Select from '../../components/ui/Select.jsx';
import { base, ReadStatus, useRead } from './shared.jsx';
import { BalancePanel, CountSheet } from './BalancePanel.jsx';
import { CreateDialog, MovementPanel, SettingsPanel, WarehouseCreateDialog } from './WarehouseForms.jsx';
import { StocktakeDialog, StocktakePanel } from './StocktakePanel.jsx';
import './lineside.css';

const tabs = [
    { value: 'balances', label: '余料统计与账面库存', icon: Layers },
    { value: 'stocktakes', label: '线边盘点单', icon: ClipboardCheck },
    { value: 'movements', label: '扣账与异动流水', icon: History },
    { value: 'settings', label: '线边仓设置', icon: Settings2 },
];
const metrics = [
    ['balance_count', '账面物料', '项', 'brand'],
    ['high_value_count', '高值物料', '项', 'warning'],
    ['negative_count', '负库存', '项', 'danger'],
    ['preassembly_count', '在库预装半成品', '件', 'info'],
];

export default function LinesideWarehousePage() {
    const request = useRead('warehouses');
    const [selectedId, setSelectedId] = useState('');
    const [updates, setUpdates] = useState({});
    const [creatingWarehouse, setCreatingWarehouse] = useState(false);
    useEffect(() => {
        setUpdates({});
    }, [request.data]);
    const warehouses = (request.data?.warehouses ?? []).map((row) => updates[row.id] ?? row);
    const lines = request.data?.lines ?? [];
    const warehouse = warehouses.find((row) => String(row.id) === selectedId) ?? warehouses[0];
    const canManage = Boolean(request.data?.can_manage);

    return <>
        {warehouse ? <Warehouse key={warehouse.id} warehouse={warehouse}
            lines={lines} warehouses={warehouses}
            canManage={canManage} canRecord={request.data.can_record}
            onCreateWarehouse={() => setCreatingWarehouse(true)}
            onUpdate={(row) => {
                setUpdates((previous) => ({ ...previous, [row.id]: row }));
                request.reload();
            }}
            selector={<Select aria-label="线边仓" title="切换线边仓" wrapperClassName="lineside-selector" value={warehouse.id} onChange={(event) => {
                setSelectedId(event.target.value);
                setUpdates({});
            }}
                options={warehouses.map((row) => ({
                    value: row.id,
                    label: `${row.name}${row.line_name ? `（${row.line_name}）` : ''}${row.is_active ? '' : '（已停用）'}`,
                }))} />}
        /> : <Workbench icon={Layers} tone="violet" title="线边仓" subtitle="线边余料、盘点与扣账流水"
            actions={canManage && <Button onClick={() => setCreatingWarehouse(true)}><Plus size={15} aria-hidden="true" />新建线边仓</Button>}>
            <ReadStatus request={request} />
            {request.data && <InlineAlert actions={<Button variant="secondary" onClick={request.reload}>刷新</Button>}>
                暂无可访问的产线或线边仓，请联系主管确认产线分配。
            </InlineAlert>}
        </Workbench>}
        {creatingWarehouse && <WarehouseCreateDialog lines={lines} warehouses={warehouses}
            close={() => setCreatingWarehouse(false)}
            onCreated={(created) => {
                setCreatingWarehouse(false);
                setSelectedId(String(created.id));
                setUpdates({});
                request.reload();
            }} />}
    </>;
}

function Warehouse({ warehouse, lines, warehouses, canRecord, canManage, selector, onUpdate, onCreateWarehouse }) {
    const [tab, setTab] = useState('balances');
    const [filters, setFilters] = useState({});
    const [selected, setSelected] = useState(() => new Set());
    const [dialog, setDialog] = useState(null);
    const [revision, setRevision] = useState(0);
    const warehouseId = warehouse.id;
    const query = new URLSearchParams({ lineside_warehouse_id: warehouseId, ...filters });
    const summary = useRead('summary', query.toString(), revision, true);
    const rows = summary.data?.balances ?? [];
    const [printing, setPrinting] = useState(false);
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
    const printSheet = () => {
        flushSync(() => setPrinting(true));
        try { window.print(); } finally { setPrinting(false); }
    };
    const chosen = rows.filter((row) => selected.has(row.id));
    const refresh = () => setRevision((previous) => previous + 1);
    const close = () => setDialog(null);
    const canCreate = canRecord && warehouse.is_active;

    function created(data) {
        refresh();
        if (dialog.kind === 'stocktakes') {
            setSelected(new Set());
            setTab('stocktakes');
            setDialog({ kind: 'detail', initial: data, id: data.id });
        } else {
            setTab('movements');
            close();
        }
    }

    const canStocktake = canCreate && Boolean(summary.data);
    const stocktakeHint = !canCreate ? '该仓已停用' : !summary.data ? '请先读取库存' : undefined;
    const startStocktake = () => setDialog({ kind: 'stocktakes', chosen });
    const recount = () => { setTab('balances'); summary.reload(); };

    useWorkbenchCommands([
        { id: 'lineside:recount', group: '线边仓', title: '一键余料统计', icon: RefreshCw, shortcut: 'r', disabled: summary.loading, run: recount },
        canRecord && { id: 'lineside:stocktake', group: '线边仓', title: chosen.length ? `发起线边盘点（已选 ${chosen.length} 项）` : '发起线边盘点',
            icon: ClipboardCheck, shortcut: 'n', disabled: !canStocktake, run: startStocktake },
        canRecord && { id: 'lineside:movement', group: '线边仓', title: '手工录入/核销', icon: PenLine, shortcut: 'm', disabled: !canCreate,
            run: () => setDialog({ kind: 'movements' }) },
        { id: 'lineside:print', group: '线边仓', title: '打印盘点表', icon: Printer, shortcut: 'p', disabled: !rows.length, run: printSheet },
        ...['xlsx', 'csv'].map((format) => ({
            id: `lineside:export:${format}`, group: '线边仓', title: `导出 ${format === 'xlsx' ? 'Excel' : 'CSV'}`, icon: Download,
            run: () => {
                // Same download as the toolbar links: a transient anchor keeps the page in place.
                const link = document.createElement('a');
                link.href = `${base}/summary/export?${query}&format=${format}`;
                link.download = '';
                link.click();
            },
        })),
        canManage && { id: 'lineside:create-warehouse', group: '线边仓', title: '新建线边仓', icon: Plus, run: onCreateWarehouse },
    ]);

    return <>
        <Workbench stackViews
            className="lineside-screen"
            icon={Layers}
            tone="violet"
            title="线边仓"
            subtitle={`${warehouse.code} · ${warehouse.name}${warehouse.line_name ? ` · ${warehouse.line_name}` : ''}${warehouse.is_active ? '' : ' · 已停用'}`}
            views={tabs}
            view={tab}
            onViewChange={setTab}
            viewsId="lineside"
            viewsLabel="线边仓模块"
            live={summary.error ? { state: 'error', label: '读取失败' }
                : summary.loading || summary.refreshing ? { state: 'busy', label: '正在统计…' } : { state: 'ok', label: '每 30 秒同步' }}
            actions={<>
                {selector}
                {(canRecord || canManage) && <Divider />}
                {canRecord && <Button disabled={!canStocktake} title={stocktakeHint ?? '发起线边盘点（N）'} onClick={startStocktake}>
                    <ClipboardCheck size={15} aria-hidden="true" />发起线边盘点
                </Button>}
                {canManage && <Button variant="secondary" onClick={onCreateWarehouse}><Plus size={15} aria-hidden="true" />新建线边仓</Button>}
            </>}
            banners={!warehouse.is_active && <InlineAlert tone="warning">线边仓已停用，暂停手工记账和新建盘点。自动记账和已有盘点仍可继续。</InlineAlert>}
            bodyClassName="min-w-0"
        >
            <div className="ws-toolbar lineside-actions" role="group" aria-label="线边仓操作">
                <Button disabled={summary.loading} title="一键余料统计（R）" onClick={recount}>
                    <RefreshCw size={15} aria-hidden="true" />一键余料统计
                </Button>
                {['xlsx', 'csv'].map((format) => <a key={format} className="mes-button mes-button--secondary"
                    download href={`${base}/summary/export?${query}&format=${format}`}>
                    <Download size={15} aria-hidden="true" />导出 {format === 'xlsx' ? 'Excel' : 'CSV'}
                </a>)}
                <Button variant="secondary" disabled={!rows.length} title={!rows.length ? '暂无可打印的库存行' : '打印盘点表（P）'} onClick={printSheet}><Printer size={15} aria-hidden="true" />打印盘点表</Button>
                {canRecord && <Button variant="secondary" disabled={!canCreate} title={canCreate ? '手工录入/核销（M）' : undefined} onClick={() => setDialog({ kind: 'movements' })}>
                    <PenLine size={15} aria-hidden="true" />手工录入/核销
                </Button>}
            </div>
            <section className="ws-stat-grid mes-numeric" aria-label="余料统计" aria-live="polite">
                {metrics.map(([key, label, unit, tone]) => {
                    const value = summary.data?.kpis[key];
                    return <div key={key} className={`ws-stat${key !== 'negative_count' || value > 0 ? ` ws-stat--${tone}` : ''}`}>
                        <span>{label}（{unit}）</span>
                        <strong className={key === 'negative_count' && value > 0 ? 'text-mes-ng' : ''}>{value ?? '—'}</strong>
                        <small>{key === 'preassembly_count' ? '独立清单' : Object.keys(filters).length ? '当前筛选结果' : '当前线边仓'}</small>
                    </div>;
                })}
            </section>
            <ReadStatus request={summary} />
            {tab === 'balances' && <BalancePanel summary={summary.data} filters={filters}
                apply={(next) => { setSelected(new Set()); setFilters(next); summary.reload(); }}
                selected={selected} setSelected={setSelected} canCreate={canCreate} canManage={canManage} refresh={refresh}
                onStocktake={canStocktake ? startStocktake : undefined} />}
            {tab === 'stocktakes' && <StocktakePanel warehouseId={warehouseId} revision={revision}
                open={(id) => setDialog({ kind: 'detail', id })} />}
            {tab === 'movements' && <MovementPanel warehouseId={warehouseId} revision={revision} />}
            {tab === 'settings' && <SettingsPanel warehouse={warehouse} lines={lines} warehouses={warehouses}
                canManage={canManage} onUpdate={(row) => { onUpdate(row); refresh(); }} />}
        </Workbench>
        {dialog?.kind === 'detail' ? <StocktakeDialog id={dialog.id} initial={dialog.initial} canRecord={canRecord}
            canManage={canManage} close={close} refresh={refresh} /> : dialog && <CreateDialog kind={dialog.kind}
            warehouse={warehouse} materials={rows} chosen={dialog.chosen} project={filters.project_ref} close={close} onCreated={created} />}
        {printing && rows.length > 0 && <CountSheet warehouse={warehouse} rows={rows} filters={filters} />}
    </>;
}
