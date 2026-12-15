import React, { useState } from 'react';
import { Download, Printer, RefreshCw } from 'lucide-react';
import { AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Select from '../../components/ui/Select.jsx';
import { base, ReadStatus, useRead } from './shared.jsx';
import { BalancePanel, CountSheet } from './BalancePanel.jsx';
import { CreateDialog, MovementPanel, SettingsPanel } from './WarehouseForms.jsx';
import { StocktakeDialog, StocktakePanel } from './StocktakePanel.jsx';
import './lineside.css';

const tabs = [
    { value: 'balances', label: '余料统计与账面库存' },
    { value: 'stocktakes', label: '线边盘点单' },
    { value: 'movements', label: '扣账与异动流水' },
    { value: 'settings', label: '产线线边仓设置' },
];
const metrics = [
    ['balance_count', '账面物料', '项'],
    ['high_value_count', '高值物料', '项'],
    ['negative_count', '负库存', '项'],
    ['preassembly_count', '在库预装半成品', '件'],
];

export default function LinesideWarehousePage() {
    const request = useRead('warehouses');
    const [line, setLine] = useState('');
    const [updates, setUpdates] = useState({});
    const warehouses = (request.data?.warehouses ?? []).map((row) => updates[row.id] ?? row);
    const warehouse = warehouses.find((row) => String(row.line_id) === line) ?? warehouses[0];

    return <PageTransition className="mes-stack">
        {warehouse ? <Warehouse key={warehouse.id} warehouse={warehouse}
            canManage={request.data.can_manage} canRecord={request.data.can_record}
            onUpdate={(row) => setUpdates((previous) => ({ ...previous, [row.id]: row }))}
            selector={<Select label="产线" value={warehouse.line_id} onChange={(event) => {
                setLine(event.target.value);
                setUpdates({});
                request.reload();
            }}
                options={warehouses.map((row) => ({ value: row.line_id, label: row.line_name + (row.is_active ? '' : '（已停用）') }))} />}
        /> : <>
            <header className="mes-page-heading"><h1>线边仓</h1></header>
            <ReadStatus request={request} />
            {request.data && <InlineAlert actions={<Button variant="secondary" onClick={request.reload}>刷新</Button>}>
                暂无可访问的产线，请联系主管确认产线分配。
            </InlineAlert>}
        </>}
    </PageTransition>;
}

function Warehouse({ warehouse, canRecord, canManage, selector, onUpdate }) {
    const [tab, setTab] = useState('balances');
    const [filters, setFilters] = useState({});
    const [selected, setSelected] = useState(() => new Set());
    const [dialog, setDialog] = useState(null);
    const [revision, setRevision] = useState(0);
    const lineId = warehouse.line_id;
    const query = new URLSearchParams({ line_id: lineId, ...filters });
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
            <header className="mes-page-heading mes-page-heading--row">
                <div><h1>线边仓</h1><p>{warehouse.code} · {warehouse.name}</p></div>
                {selector}
                <div className="mes-button-row ml-auto justify-end" role="group" aria-label="线边仓操作">
                    <Button disabled={summary.loading} onClick={() => { setTab('balances'); summary.reload(); }}>
                        <RefreshCw size={16} />一键余料统计
                    </Button>
                    {['xlsx', 'csv'].map((format) => <a key={format} className="mes-button mes-button--secondary"
                        download href={`${base}/summary/export?${query}&format=${format}`}>
                        <Download size={16} />导出 {format === 'xlsx' ? 'Excel' : 'CSV'}
                    </a>)}
                    <Button variant="secondary" disabled={!rows.length} onClick={() => window.print()}><Printer size={16} />打印盘点表</Button>
                    {canRecord && <>
                        <Button disabled={!canCreate || !summary.data} onClick={() => setDialog({ kind: 'stocktakes', chosen })}>发起线边盘点</Button>
                        <Button variant="secondary" disabled={!canCreate} onClick={() => setDialog({ kind: 'movements' })}>手工录入/核销</Button>
                    </>}
                </div>
            </header>
            {!warehouse.is_active && <InlineAlert tone="warning">线边仓已停用，暂停手工记账和新建盘点。自动记账和已有盘点仍可继续。</InlineAlert>}
            <section className="mes-kpi-grid" aria-label="余料统计" aria-live="polite">
                {metrics.map(([key, label, unit]) => <Card key={key} className="mes-kpi">
                    <p>{label}（{unit}）</p>
                    <strong className={key === 'negative_count' && summary.data?.kpis[key] > 0 ? 'text-mes-ng' : ''}>
                        {summary.data?.kpis[key] ?? '—'}
                    </strong>
                    <span className="mes-muted text-sm">{key === 'preassembly_count' ? '独立清单' : Object.keys(filters).length ? '当前筛选结果' : '全产线'}</span>
                </Card>)}
            </section>
            <ReadStatus request={summary} />
            <AnimatedTabs id="lineside" label="线边仓模块" tabs={tabs} value={tab} onChange={setTab} />
            <div className="mes-stack min-w-0" role="tabpanel" id={`lineside-panel-${tab}`} aria-labelledby={`lineside-tab-${tab}`}>
                {tab === 'balances' && <BalancePanel summary={summary.data} filters={filters}
                    apply={(next) => { setSelected(new Set()); setFilters(next); summary.reload(); }}
                    selected={selected} setSelected={setSelected} canCreate={canCreate} canManage={canManage} refresh={refresh} />}
                {tab === 'stocktakes' && <StocktakePanel lineId={lineId} revision={revision}
                    open={(id) => setDialog({ kind: 'detail', id })} />}
                {tab === 'movements' && <MovementPanel lineId={lineId} revision={revision} />}
                {tab === 'settings' && <SettingsPanel warehouse={warehouse} canManage={canManage}
                    onUpdate={(row) => { onUpdate(row); refresh(); }} />}
            </div>
        </div>
        {dialog?.kind === 'detail' ? <StocktakeDialog id={dialog.id} initial={dialog.initial} canRecord={canRecord}
            canManage={canManage} close={close} refresh={refresh} /> : dialog && <CreateDialog kind={dialog.kind}
            warehouse={warehouse} chosen={dialog.chosen} project={filters.project_ref} close={close} onCreated={created} />}
        {rows.length > 0 && <CountSheet warehouse={warehouse} rows={rows} filters={filters} />}
    </>;
}
