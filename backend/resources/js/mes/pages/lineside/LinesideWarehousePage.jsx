import React, { useEffect, useState } from 'react';
import { Download, Plus, Printer, RefreshCw } from 'lucide-react';
import { AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Select from '../../components/ui/Select.jsx';
import { base, ReadStatus, useRead } from './shared.jsx';
import { BalancePanel, CountSheet } from './BalancePanel.jsx';
import { CreateDialog, MovementPanel, SettingsPanel, WarehouseCreateDialog } from './WarehouseForms.jsx';
import { StocktakeDialog, StocktakePanel } from './StocktakePanel.jsx';
import './lineside.css';

const tabs = [
    { value: 'balances', label: '余料统计与账面库存' },
    { value: 'stocktakes', label: '线边盘点单' },
    { value: 'movements', label: '扣账与异动流水' },
    { value: 'settings', label: '线边仓设置' },
];
const metrics = [
    ['balance_count', '账面物料', '项'],
    ['high_value_count', '高值物料', '项'],
    ['negative_count', '负库存', '项'],
    ['preassembly_count', '在库预装半成品', '件'],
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

    return <PageTransition className="mes-stack">
        {warehouse ? <Warehouse key={warehouse.id} warehouse={warehouse}
            lines={lines} warehouses={warehouses}
            canManage={canManage} canRecord={request.data.can_record}
            onCreateWarehouse={() => setCreatingWarehouse(true)}
            onUpdate={(row) => {
                setUpdates((previous) => ({ ...previous, [row.id]: row }));
                request.reload();
            }}
            selector={<Select label="线边仓" value={warehouse.id} onChange={(event) => {
                setSelectedId(event.target.value);
                setUpdates({});
            }}
                options={warehouses.map((row) => ({
                    value: row.id,
                    label: `${row.name}${row.line_name ? `（${row.line_name}）` : ''}${row.is_active ? '' : '（已停用）'}`,
                }))} />}
        /> : <>
            <header className="mes-page-heading mes-page-heading--row">
                <h1>线边仓</h1>
                {canManage && <Button onClick={() => setCreatingWarehouse(true)}><Plus size={16} />新建线边仓</Button>}
            </header>
            <ReadStatus request={request} />
            {request.data && <InlineAlert actions={<Button variant="secondary" onClick={request.reload}>刷新</Button>}>
                暂无可访问的产线或线边仓，请联系主管确认产线分配。
            </InlineAlert>}
        </>}
        {creatingWarehouse && <WarehouseCreateDialog lines={lines} warehouses={warehouses}
            close={() => setCreatingWarehouse(false)}
            onCreated={(created) => {
                setCreatingWarehouse(false);
                setSelectedId(String(created.id));
                setUpdates({});
                request.reload();
            }} />}
    </PageTransition>;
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

    return <>
        <div className="mes-stack lineside-screen min-w-0">
            <header className="mes-page-heading grid gap-3">
                <div className="mes-page-heading--row">
                    <div>
                        <h1>线边仓</h1>
                        <p>{warehouse.code} · {warehouse.name}{warehouse.line_name ? ` · ${warehouse.line_name}` : ''}</p>
                    </div>
                    {selector}
                </div>
                <div className="mes-button-row lineside-actions" role="group" aria-label="线边仓操作">
                    <Button disabled={summary.loading} onClick={() => { setTab('balances'); summary.reload(); }}>
                        <RefreshCw size={16} />一键余料统计
                    </Button>
                    {['xlsx', 'csv'].map((format) => <a key={format} className="mes-button mes-button--secondary"
                        download href={`${base}/summary/export?${query}&format=${format}`}>
                        <Download size={16} />导出 {format === 'xlsx' ? 'Excel' : 'CSV'}
                    </a>)}
                    <Button variant="secondary" disabled={!rows.length} title={!rows.length ? '暂无可打印的库存行' : undefined} onClick={() => window.print()}><Printer size={16} />打印盘点表</Button>
                    {canRecord && <>
                        <Button disabled={!canCreate || !summary.data} title={!canCreate ? '该仓已停用' : !summary.data ? '请先读取库存' : undefined} onClick={() => setDialog({ kind: 'stocktakes', chosen })}>发起线边盘点</Button>
                        <Button variant="secondary" disabled={!canCreate} onClick={() => setDialog({ kind: 'movements' })}>手工录入/核销</Button>
                    </>}
                    {canManage && <Button variant="secondary" onClick={onCreateWarehouse}><Plus size={16} />新建线边仓</Button>}
                </div>
            </header>
            {!warehouse.is_active && <InlineAlert tone="warning">线边仓已停用，暂停手工记账和新建盘点。自动记账和已有盘点仍可继续。</InlineAlert>}
            <section className="mes-kpi-grid" aria-label="余料统计" aria-live="polite">
                {metrics.map(([key, label, unit]) => <Card key={key} className="mes-kpi">
                    <p>{label}（{unit}）</p>
                    <strong className={key === 'negative_count' && summary.data?.kpis[key] > 0 ? 'text-mes-ng' : ''}>
                        {summary.data?.kpis[key] ?? '—'}
                    </strong>
                    <span className="mes-muted text-sm">{key === 'preassembly_count' ? '独立清单' : Object.keys(filters).length ? '当前筛选结果' : '当前线边仓'}</span>
                </Card>)}
            </section>
            <ReadStatus request={summary} />
            <AnimatedTabs id="lineside" label="线边仓模块" tabs={tabs} value={tab} onChange={setTab} />
            <div className="mes-stack min-w-0" role="tabpanel" id={`lineside-panel-${tab}`} aria-labelledby={`lineside-tab-${tab}`}>
                {tab === 'balances' && <BalancePanel summary={summary.data} filters={filters}
                    apply={(next) => { setSelected(new Set()); setFilters(next); summary.reload(); }}
                    selected={selected} setSelected={setSelected} canCreate={canCreate} canManage={canManage} refresh={refresh} />}
                {tab === 'stocktakes' && <StocktakePanel warehouseId={warehouseId} revision={revision}
                    open={(id) => setDialog({ kind: 'detail', id })} />}
                {tab === 'movements' && <MovementPanel warehouseId={warehouseId} revision={revision} />}
                {tab === 'settings' && <SettingsPanel warehouse={warehouse} lines={lines} warehouses={warehouses}
                    canManage={canManage} onUpdate={(row) => { onUpdate(row); refresh(); }} />}
            </div>
        </div>
        {dialog?.kind === 'detail' ? <StocktakeDialog id={dialog.id} initial={dialog.initial} canRecord={canRecord}
            canManage={canManage} close={close} refresh={refresh} /> : dialog && <CreateDialog kind={dialog.kind}
            warehouse={warehouse} materials={rows} chosen={dialog.chosen} project={filters.project_ref} close={close} onCreated={created} />}
        {rows.length > 0 && <CountSheet warehouse={warehouse} rows={rows} filters={filters} />}
    </>;
}
