import React, { useState } from 'react';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { formatDateTime } from '../../lib/format.js';
import { categories, filtersFrom, manualTypes, Material, options, ReadStatus, scopes, useRead, useWrite } from './shared.jsx';

const movementTypes = {
    ...manualTypes, receive_transfer: '签收', receive_supplement: '补签', consumable_backflush: '完工倒冲',
    component_bind: '绑定耗用', bind_restore: '恢复额度', return_to_warehouse: '退料', stocktake_adjust: '盘点调平',
};
const columns = [
    { key: 'occurred_at', label: '异动时间', render: (row) => formatDateTime(row.occurred_at) },
    { key: 'material_code', label: '物料 / 版本', render: (row) => <Material row={row} /> },
    { key: 'category', label: '类别', render: (row) => categories[row.category] },
    { key: 'movement_type', label: '异动类型', render: (row) => movementTypes[row.movement_type] ?? '其他' },
    { key: 'quantity_delta', label: '异动数量', numeric: true, render: (row) => <strong className={Number(row.quantity_delta) < 0 ? 'text-mes-ng' : 'text-mes-teal-hover'}>
        {Number(row.quantity_delta) > 0 ? '+' : ''}{row.quantity_delta}
    </strong> },
    { key: 'balance_after', label: '变动后余额', numeric: true },
    { key: 'uom', label: '单位' },
    { key: 'reference', label: '关联单号' },
    { key: 'project_ref', label: '项目号' },
    { key: 'work_order_id', label: '工单编号' },
    { key: 'serial_unit_id', label: '单件编号' },
    { key: 'reason', label: '原因' },
    { key: 'performed_by', label: '操作人', render: (row) => row.performed_by?.name ?? row.performed_by?.id ?? row.performed_by ?? '系统' },
];

export function MovementPanel({ lineId, revision }) {
    const [filters, setFilters] = useState({});
    const [page, setPage] = useState(1);
    const request = useRead('movements', new URLSearchParams({ line_id: lineId, ...filters, page }).toString(), revision);
    return <Card title="异动记录" className="mes-form">
        <form className="flex flex-wrap items-end gap-3" onSubmit={(event) => {
            event.preventDefault();
            setFilters(filtersFrom(event.currentTarget));
            setPage(1);
            request.reload();
        }}>
            <Select name="movement_type" label="异动类型" options={[{ value: '', label: '全部类型' }, ...options(movementTypes)]} />
            <Input name="project_ref" label="项目号" type="search" maxLength={100} />
            <Button type="submit">查询流水</Button>
        </form>
        <ReadStatus request={request} />
        {request.data && <DataTable rows={request.data} columns={columns} searchable={false} label="异动记录" />}
        <Pagination meta={request.meta} onChange={setPage} />
    </Card>;
}

export function SettingsPanel({ warehouse, canManage, onUpdate }) {
    const { write, busy, error } = useWrite();
    function submit(event) {
        event.preventDefault();
        if (!canManage) return;
        const form = new FormData(event.currentTarget);
        write('configure', {
            name: form.get('name').trim(), high_value_threshold: form.get('high_value_threshold'),
            is_active: form.has('is_active'), notes: form.get('notes').trim() || null,
        }, '线边仓设置已保存。', onUpdate, warehouse.id);
    }
    return <Card title={warehouse.line_name + ' · ' + warehouse.code}>
        <form onSubmit={submit} className="mes-form max-w-2xl">
            {!canManage && <InlineAlert>当前账号可查看设置，修改请联系主管。</InlineAlert>}
            <fieldset className="mes-form" disabled={busy || !canManage}>
                <Input label="线边仓名称" name="name" defaultValue={warehouse.name} required maxLength={160} />
                <Input label="高值单价阈值" type="number" name="high_value_threshold" min="0" step="0.0001"
                    defaultValue={warehouse.high_value_threshold} required hint="手工指定的高值标记优先于自动判定。" />
                <Input label="备注" name="notes" defaultValue={warehouse.notes ?? ''} maxLength={2000} />
                <label className="mes-button-row"><input name="is_active" type="checkbox" defaultChecked={warehouse.is_active} />启用线边仓</label>
                <p className="mes-muted">停用后禁止手工记账和新建盘点，自动记账继续执行。</p>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                {canManage && <Button type="submit">保存设置</Button>}
            </fieldset>
        </form>
    </Card>;
}

export function CreateDialog({ kind, warehouse, chosen, project, close, onCreated }) {
    const { write, busy, error } = useWrite();
    const stocktake = kind === 'stocktakes';
    const [scope, setScope] = useState(chosen?.length ? 'selected' : 'full');

    function submit(event) {
        event.preventDefault();
        const fields = { line_id: warehouse.line_id, ...filtersFrom(event.currentTarget) };
        if (stocktake && scope === 'selected') fields.balance_ids = chosen.map((row) => row.id);
        write(kind, fields, stocktake ? '线边盘点单已创建。' : '手工流水已记账。', onCreated);
    }

    return <AnimatedDrawer open title={stocktake ? '发起线边盘点' : '手工录入/核销'} onClose={() => { if (!busy) close(); }}>
        <form onSubmit={submit}>
            <fieldset disabled={busy} className="mes-form">
                <strong>{warehouse.line_name} · {warehouse.name}</strong>
                {stocktake ? <>
                    <Select name="scope" label="盘点范围" value={scope} onChange={(event) => setScope(event.target.value)}
                        options={options(scopes).map((item) => ({ ...item, disabled: item.value === 'selected' && !chosen.length }))} />
                    {scope === 'selected'
                        ? <p>已选 {chosen.length} 项 · {chosen.map((row) => row.material_code).join('、')}</p>
                        : <InlineAlert>按所选范围建单。若只盘点筛选出的物料，请先在账面库存勾选物料，再选择“已选物料”。</InlineAlert>}
                    <Input label="盘点备注" name="notes" maxLength={2000} />
                </> : <>
                    <Select name="movement_type" label="记账类型" options={options(manualTypes)} />
                    <Input name="material_code" label="物料编码" required pattern=".*\S.*" maxLength={128} />
                    <Select name="category" label="物料类别" options={options(categories)} />
                    <Input name="material_revision" label="物料版本" maxLength={64} />
                    <Input name="quantity" label="数量" type="number" min="0.0001" step="0.0001" required
                        hint="填写正数，最多四位小数。手工耗用和报废核销不得超过现存量。" />
                    <Input name="reason" label="记账原因" required pattern=".*\S.*" maxLength={2000} />
                </>}
                <Input name="project_ref" label="项目号" maxLength={100} defaultValue={stocktake ? project : ''}
                    hint={stocktake ? '填写后只纳入该项目有流水的物料，盘点数量仍为整条产线共用余额。' : undefined} />
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <div className="mes-button-row">
                    <Button variant="secondary" onClick={close}>返回</Button>
                    <Button type="submit">{stocktake ? '创建盘点单' : '确认记账'}</Button>
                </div>
            </fieldset>
        </form>
    </AnimatedDrawer>;
}
