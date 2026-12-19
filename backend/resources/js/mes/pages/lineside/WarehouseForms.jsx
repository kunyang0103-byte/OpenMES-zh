import React, { useEffect, useState } from 'react';
import { RotateCcw, Search } from 'lucide-react';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { formatDateTime } from '../../lib/format.js';
import { categories, filtersFrom, formatQty, manualTypes, Material, options, ReadStatus, scopes, useRead, useWrite } from './shared.jsx';

const movementTypes = {
    ...manualTypes, receive_transfer: '签收', receive_supplement: '补签', consumable_backflush: '完工倒冲',
    component_bind: '绑定耗用', bind_restore: '恢复额度', return_to_warehouse: '退料', stocktake_adjust: '盘点调平',
    bad_part_quarantine: '坏件隔离',
};
const scopeChoices = [
    { value: 'workshop', label: '全车间共用（所有未单独指定的产线共享同一台账）' },
    { value: 'lines', label: '指定产线共用' },
];
const columns = [
    { key: 'occurred_at', label: '异动时间', render: (row) => formatDateTime(row.occurred_at) },
    { key: 'material_code', label: '物料 / 版本', render: (row) => <Material row={row} /> },
    { key: 'category', label: '类别', render: (row) => categories[row.category] },
    { key: 'movement_type', label: '异动类型', render: (row) => movementTypes[row.movement_type] ?? '其他' },
    { key: 'quantity_delta', label: '异动数量', numeric: true, render: (row) => <strong className={Number(row.quantity_delta) < 0 ? 'text-mes-ng' : 'text-mes-teal-hover'}>
        {Number(row.quantity_delta) > 0 ? '+' : ''}{formatQty(row.quantity_delta)}
    </strong> },
    { key: 'balance_after', label: '变动后余额', numeric: true, render: (row) => formatQty(row.balance_after) },
    { key: 'uom', label: '单位' },
    { key: 'line_name', label: '来源产线', render: (row) => row.line_name ?? '—' },
    { key: 'reference', label: '关联单号' },
    { key: 'project_ref', label: '项目号' },
    { key: 'work_order_no', label: '工单编号' },
    { key: 'serial_no', label: '单件编号' },
    { key: 'reason', label: '原因' },
    { key: 'performed_by_name', label: '操作人', render: (row) => row.performed_by_name ?? row.performed_by?.name ?? (row.performed_by == null ? '系统' : '—') },
];

export function MovementPanel({ warehouseId, revision }) {
    const [filters, setFilters] = useState({});
    const [page, setPage] = useState(1);
    const request = useRead('movements', new URLSearchParams({ lineside_warehouse_id: warehouseId, ...filters, page }).toString(), revision);
    return <Card title="异动记录" className="mes-form">
        <form className="ws-toolbar" role="search" aria-label="查询异动流水" onSubmit={(event) => {
            event.preventDefault();
            setFilters(filtersFrom(event.currentTarget));
            setPage(1);
            request.reload();
        }}>
            <Select name="movement_type" label="异动类型" options={[{ value: '', label: '全部类型' }, ...options(movementTypes)]} />
            <Input name="project_ref" label="项目号" type="search" maxLength={100} />
            <Button type="submit"><Search size={15} aria-hidden="true" />查询流水</Button>
            <Button variant="secondary" onClick={(event) => {
                event.currentTarget.form.reset();
                setFilters({});
                setPage(1);
                request.reload();
            }}><RotateCcw size={15} aria-hidden="true" />重置</Button>
        </form>
        <ReadStatus request={request} />
        {request.data && <DataTable rows={request.data} columns={columns} searchable={false} label="异动记录"
            emptyTitle={Object.keys(filters).length ? '没有符合条件的异动流水' : '暂无异动流水'}
            emptyDescription={Object.keys(filters).length ? '调整异动类型或项目号后再试。' : '产线签收、工位扣账、退料和手工记账都会在这里留下流水。'} />}
        <Pagination meta={request.meta} onChange={setPage} />
    </Card>;
}

function ScopeConfigFields({ scope, setScope, selectedLines, setSelectedLines, detachOtherLines, setDetachOtherLines, lines, warehouses, currentWarehouseId, showDetach }) {
    const ownerById = Object.fromEntries(warehouses.map((row) => [String(row.id), row]));

    return <>
        <Select label="适用范围" name="scope" value={scope} onChange={(event) => setScope(event.target.value)} options={scopeChoices} />
        {scope === 'workshop' ? <>
            {showDetach && <label className="mes-button-row">
                <input name="detach_other_lines" type="checkbox" checked={detachOtherLines}
                    onChange={(event) => setDetachOtherLines(event.target.checked)} />
                同时将其他产线合并到本全车间共用仓（空单线仓自动归档，有历史结存的旧仓保留台账）
            </label>}
        </> : <fieldset className="min-w-0 rounded-lg border border-slate-200 p-3">
            <legend className="px-1 text-sm font-semibold">关联产线</legend>
            {lines.length ? <div className="grid grid-cols-1 content-start auto-rows-max max-h-48 gap-1 overflow-auto">
                {lines.map((line) => {
                    const checked = selectedLines.includes(line.id);
                    const owner = line.lineside_warehouse_id != null && String(line.lineside_warehouse_id) !== String(currentWarehouseId ?? '')
                        ? ownerById[String(line.lineside_warehouse_id)] : null;
                    return <label key={line.id} className="flex min-h-9 items-center gap-2 rounded-md px-2 text-sm hover:bg-slate-50">
                        <input type="checkbox" checked={checked} onChange={(event) => setSelectedLines(
                            event.target.checked ? [...selectedLines, line.id] : selectedLines.filter((id) => id !== line.id),
                        )} />
                        <span>{line.code ? `${line.code} · ${line.name}` : line.name}</span>
                        {owner && <span className="mes-muted">（当前归属：{owner.name}，勾选将迁入本仓）</span>}
                    </label>;
                })}
            </div> : <p className="mes-muted text-sm">暂无可选产线</p>}
        </fieldset>}
    </>;
}

export function SettingsPanel({ warehouse, lines = [], warehouses = [], canManage, onUpdate }) {
    const { write, busy, error } = useWrite();
    const initialScope = warehouse.scope ?? 'lines';
    const initialLines = warehouse.line_ids ?? (warehouse.line_id ? [warehouse.line_id] : []);
    const initialLinesKey = [...initialLines].sort((a, b) => a - b).join(',');
    const [scope, setScope] = useState(initialScope);
    const [selectedLines, setSelectedLines] = useState(initialLines);
    const [detachOtherLines, setDetachOtherLines] = useState(initialScope !== 'workshop');

    useEffect(() => {
        setScope(initialScope);
        setSelectedLines(initialLines);
        setDetachOtherLines(initialScope !== 'workshop');
    }, [warehouse.id, initialScope, initialLinesKey]);

    const hasOtherBound = warehouses.some((row) => row.id !== warehouse.id && (row.line_ids?.length || row.line_id));
    const hasOtherWorkshop = warehouses.some((row) => row.id !== warehouse.id && row.scope === 'workshop');
    const currentLinesKey = [...selectedLines].sort((a, b) => a - b).join(',');
    const topologyChanged = scope !== initialScope
        || (scope === 'lines' && currentLinesKey !== initialLinesKey)
        || (scope === 'workshop' && hasOtherBound && detachOtherLines);
    const emptyLinesBlocked = scope === 'lines' && selectedLines.length === 0 && (scope !== initialScope || initialLines.length > 0);
    const duplicateWorkshopBlocked = scope === 'workshop' && hasOtherWorkshop;

    function submit(event) {
        event.preventDefault();
        if (!canManage) return;
        const form = new FormData(event.currentTarget);
        const payload = {
            name: form.get('name').trim(),
            high_value_threshold: form.get('high_value_threshold'),
            is_active: form.has('is_active'),
            notes: form.get('notes').trim() || null,
        };
        if (topologyChanged) {
            if (scope === 'workshop') {
                payload.scope = 'workshop';
                payload.detach_other_lines = hasOtherBound ? detachOtherLines : false;
            } else {
                payload.scope = 'lines';
                payload.line_ids = selectedLines;
            }
        }
        write('configure', payload, '线边仓设置已保存。', onUpdate, warehouse.id);
    }

    const title = [warehouse.line_name || '未绑定产线', warehouse.code].filter(Boolean).join(' · ');
    return <Card title={title}>
        <form onSubmit={submit} className="mes-form max-w-2xl">
            {!canManage && <InlineAlert>当前账号可查看设置，修改请联系主管。</InlineAlert>}
            <fieldset className="mes-form" disabled={busy || !canManage}>
                <Input label="线边仓名称" name="name" defaultValue={warehouse.name} required maxLength={160} />
                {(lines.length > 0 || warehouse.scope != null || scope === 'workshop') && <ScopeConfigFields
                    scope={scope} setScope={setScope}
                    selectedLines={selectedLines} setSelectedLines={setSelectedLines}
                    detachOtherLines={detachOtherLines} setDetachOtherLines={setDetachOtherLines}
                    lines={lines} warehouses={warehouses} currentWarehouseId={warehouse.id}
                    showDetach={hasOtherBound} />}
                {emptyLinesBlocked && <p className="mes-field__error">请至少选择一条关联产线后再保存。</p>}
                {duplicateWorkshopBlocked && <InlineAlert tone="warning">当前组织已存在其他全车间共用线边仓，请先调整原共用仓适用范围。</InlineAlert>}
                <Input label="高值单价阈值" type="number" name="high_value_threshold" min="0" step="0.0001"
                    defaultValue={warehouse.high_value_threshold} required hint="手工指定的高值标记优先于自动判定。" />
                <Input label="备注" name="notes" defaultValue={warehouse.notes ?? ''} maxLength={2000} />
                <label className="mes-button-row"><input name="is_active" type="checkbox" defaultChecked={warehouse.is_active} />启用线边仓</label>
                <p className="mes-muted">停用后禁止手工记账和新建盘点，自动记账继续执行。</p>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                {canManage && <Button type="submit" disabled={emptyLinesBlocked || duplicateWorkshopBlocked} title={emptyLinesBlocked ? '请至少选择一条产线' : undefined}>保存设置</Button>}
            </fieldset>
        </form>
    </Card>;
}

export function WarehouseCreateDialog({ lines = [], warehouses = [], close, onCreated }) {
    const { write, busy, error } = useWrite();
    const hasWorkshop = warehouses.some((row) => row.scope === 'workshop');
    const [scope, setScope] = useState(hasWorkshop ? 'lines' : 'workshop');
    const [selectedLines, setSelectedLines] = useState([]);
    const [detachOtherLines, setDetachOtherLines] = useState(true);
    const hasOtherBound = warehouses.some((row) => row.line_ids?.length || row.line_id);

    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const code = form.get('code').trim();
        const payload = {
            ...(code && { code }),
            name: form.get('name').trim(),
            scope,
            high_value_threshold: form.get('high_value_threshold'),
            is_active: form.has('is_active'),
            notes: form.get('notes').trim() || null,
            ...(scope === 'workshop' ? { detach_other_lines: hasOtherBound ? detachOtherLines : false } : { line_ids: selectedLines }),
        };
        write('createWarehouse', payload, '线边仓已创建。', onCreated);
    }

    return <AnimatedDrawer open title="新建线边仓" onClose={() => { if (!busy) close(); }}>
        <form onSubmit={submit}>
            <fieldset disabled={busy} className="mes-form">
                <Input label="线边仓编码（选填）" name="code" maxLength={64} hint="留空将自动生成唯一编码。" />
                <Input label="线边仓名称" name="name" required maxLength={160} placeholder={scope === 'workshop' ? '如：车间共用线边仓' : '如：总装共用线边仓'} />
                <ScopeConfigFields
                    scope={scope} setScope={setScope}
                    selectedLines={selectedLines} setSelectedLines={setSelectedLines}
                    detachOtherLines={detachOtherLines} setDetachOtherLines={setDetachOtherLines}
                    lines={lines} warehouses={warehouses} currentWarehouseId={null}
                    showDetach={hasOtherBound} />
                {scope === 'lines' && !selectedLines.length && <p className="mes-field__error">请至少选择一条关联产线后再创建。</p>}
                {scope === 'workshop' && hasWorkshop && <InlineAlert tone="warning">当前组织已存在全车间共用线边仓，如需调整请直接编辑原共用仓。</InlineAlert>}
                <Input label="高值单价阈值" type="number" name="high_value_threshold" min="0" step="0.0001" defaultValue="500" required />
                <Input label="备注" name="notes" maxLength={2000} />
                <label className="mes-button-row"><input name="is_active" type="checkbox" defaultChecked />启用线边仓</label>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <div className="mes-button-row">
                    <Button variant="secondary" onClick={close}>取消</Button>
                    <Button type="submit" title={scope === 'lines' && !selectedLines.length ? '请至少选择一条产线' : undefined} disabled={(scope === 'lines' && selectedLines.length === 0) || (scope === 'workshop' && hasWorkshop)}>创建线边仓</Button>
                </div>
            </fieldset>
        </form>
    </AnimatedDrawer>;
}

export function CreateDialog({ kind, warehouse, materials = [], chosen, project, close, onCreated }) {
    const { write, busy, error } = useWrite();
    const stocktake = kind === 'stocktakes';
    const [scope, setScope] = useState(chosen?.length ? 'selected' : 'full');

    function submit(event) {
        event.preventDefault();
        const fields = { lineside_warehouse_id: warehouse.id, ...filtersFrom(event.currentTarget) };
        if (stocktake && scope === 'selected') fields.balance_ids = chosen.map((row) => row.id);
        write(kind, fields, stocktake ? '线边盘点单已创建。' : '手工流水已记账。', onCreated);
    }

    return <AnimatedDrawer open title={stocktake ? '发起线边盘点' : '手工录入/核销'} onClose={() => { if (!busy) close(); }}>
        <form onSubmit={submit}>
            <fieldset disabled={busy} className="mes-form">
                <strong>{[warehouse.line_name, warehouse.name].filter(Boolean).join(' · ')}</strong>
                {stocktake ? <>
                    <Select name="scope" label="盘点范围" value={scope} onChange={(event) => setScope(event.target.value)}
                        options={options(scopes).map((item) => ({ ...item, disabled: item.value === 'selected' && !chosen.length }))} />
                    {scope === 'selected'
                        ? <p>已选 {chosen.length} 项 · {chosen.map((row) => row.material_code).join('、')}</p>
                        : <InlineAlert>按所选范围建单。若只盘点筛选出的物料，请先在账面库存勾选物料，再选择“已选物料”。</InlineAlert>}
                    <Input label="盘点备注" name="notes" maxLength={2000} />
                </> : <>
                    <Select name="movement_type" label="记账类型" options={options(manualTypes)} />
                    <Input name="material_code" label="物料编码" list="lineside-materials" required pattern=".*\S.*" maxLength={128}
                        hint="可从当前库存中选择，也可直接输入物料编码。" />
                    <datalist id="lineside-materials">
                        {[...new Map(materials.map((item) => [item.material_code, item.material_name]))].map(([code, name]) =>
                            <option key={code} value={code}>{name}</option>)}
                    </datalist>
                    <Select name="category" label="物料类别" options={options(categories)} />
                    <Input name="material_revision" label="物料版本" maxLength={64} />
                    <Input name="quantity" label="数量" type="number" min="0.0001" step="0.0001" required
                        hint="填写正数，最多四位小数。手工耗用和报废核销不得超过现存量。" />
                    <Input name="reason" label="记账原因" required pattern=".*\S.*" maxLength={2000} />
                </>}
                <Input name="project_ref" label="项目号" maxLength={100} defaultValue={stocktake ? project : ''}
                    hint={stocktake ? '填写后只纳入该项目有流水的物料，盘点数量仍为当前线边仓共用余额。' : undefined} />
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <div className="mes-button-row">
                    <Button variant="secondary" onClick={close}>返回</Button>
                    <Button type="submit">{stocktake ? '创建盘点单' : '确认记账'}</Button>
                </div>
            </fieldset>
        </form>
    </AnimatedDrawer>;
}
