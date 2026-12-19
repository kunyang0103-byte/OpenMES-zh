import React from 'react';
import { ClipboardCheck, Filter, RotateCcw, ShieldCheck, ShieldOff, SquareCheck, Wand2 } from 'lucide-react';
import BatchBar from '../../components/workbench/BatchBar.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { formatDateTime } from '../../lib/format.js';
import { categories, filtersFrom, formatQty, Material, options, useWrite } from './shared.jsx';

const preassemblyStates = {
    open: '接收中', inspection: '待质量放行', released: '已放行', rejected: '检验拒收',
    available: '可用', reserved: '已预留', in_stock: '在库', completed: '已完工', pending: '待处理',
};
const preassemblyColumns = [
    { key: 'batch_code', label: '预装批次' },
    { key: 'part_code', label: '预装件编码' },
    { key: 'psn', label: '单件序列号' },
    { key: 'order_no', label: '工单号' },
    { key: 'status', label: '状态', render: (row) => preassemblyStates[row.status] ?? '在库' },
    { key: 'recorded_at', label: '登记时间', render: (row) => formatDateTime(row.recorded_at) },
];

export function BalancePanel({ summary, filters, apply, selected, setSelected, canCreate, canManage, refresh, onStocktake }) {
    const { busy, write, error } = useWrite();
    const rows = summary?.balances ?? [];
    const all = rows.length > 0 && rows.every((row) => selected.has(row.id));
    const columns = [
        ...(canCreate ? [{
            key: 'select', sortable: false,
            label: <input type="checkbox" aria-label="全选当前结果" checked={all} disabled={!rows.length}
                onChange={() => setSelected(new Set(all ? [] : rows.map((row) => row.id)))} />,
            render: (row) => <input type="checkbox" aria-label={`选择 ${row.material_code}`} checked={selected.has(row.id)}
                onChange={(event) => {
                    const next = new Set(selected);
                    if (event.target.checked) next.add(row.id);
                    else next.delete(row.id);
                    setSelected(next);
                }} />,
        }] : []),
        { key: 'material_code', label: '物料 / 版本', render: (row) => <Material row={row} /> },
        { key: 'category', label: '类别', render: (row) => categories[row.category] },
        { key: 'on_hand_qty', label: '账面库存', numeric: true, render: (row) => <strong className={Number(row.on_hand_qty) < 0 ? 'text-mes-ng' : ''}>{formatQty(row.on_hand_qty)}</strong> },
        { key: 'uom', label: '单位' },
        { key: 'unit_price', label: '单价', numeric: true, render: (row) => formatQty(row.unit_price) },
        { key: 'is_high_value', label: '高值判定', render: (row) => <div className="grid gap-1 min-w-[8.5rem]">
            <Badge tone={row.is_high_value ? 'warning' : 'neutral'}>{row.is_high_value ? '高值' : '普通'} · {row.is_high_value_override == null ? '自动' : '手动'}</Badge>
            {canManage && <Select className="min-w-[8.5rem]" aria-label={`${row.material_code} 高值标记`} disabled={busy}
                value={String(row.is_high_value_override ?? '')} onChange={(event) => {
                    const value = event.target.value;
                    write('highValue', { is_high_value_override: value === '' ? null : value === 'true' },
                        '高值标记已更新。', refresh, row.id);
                }}>
                <option value="">按阈值自动</option><option value="true">指定高值</option><option value="false">指定普通</option>
            </Select>}
        </div> },
        { key: 'total_received_qty', label: '累计签收', numeric: true, render: (row) => formatQty(row.total_received_qty) },
        { key: 'total_consumed_qty', label: '累计耗用', numeric: true, render: (row) => formatQty(row.total_consumed_qty) },
        { key: 'total_returned_qty', label: '累计退料', numeric: true, render: (row) => formatQty(row.total_returned_qty) },
        { key: 'total_adjusted_qty', label: '累计调整', numeric: true, render: (row) => formatQty(row.total_adjusted_qty) },
        { key: 'last_project_ref', label: '最近项目' },
        { key: 'last_movement_at', label: '最近异动', render: (row) => formatDateTime(row.last_movement_at) },
    ];

    function toggle(row) {
        const next = new Set(selected);
        if (next.has(row.id)) next.delete(row.id);
        else next.add(row.id);
        setSelected(next);
    }

    function setHighValue(row, override) {
        write('highValue', { is_high_value_override: override }, '高值标记已更新。', refresh, row.id);
    }

    // Mirrors the row checkbox and the high-value Select (same permissions and writes).
    const rowMenu = canCreate || canManage ? (row) => {
        const items = [{ label: `${row.material_code}${row.material_revision ? ` · ${row.material_revision}` : ''}` }];
        if (canCreate) items.push({ t: selected.has(row.id) ? '取消选择' : '选择该物料', Icon: SquareCheck, r: '双击', onClick: () => toggle(row) });
        if (canManage) {
            const current = row.is_high_value_override ?? null;
            if (canCreate) items.push('-');
            items.push(
                { t: '指定高值', Icon: ShieldCheck, disabled: busy || current === true, onClick: () => setHighValue(row, true) },
                { t: '指定普通', Icon: ShieldOff, disabled: busy || current === false, onClick: () => setHighValue(row, false) },
                { t: '按阈值自动', Icon: Wand2, disabled: busy || current === null, onClick: () => setHighValue(row, null) },
            );
        }
        return items;
    } : undefined;
    return <>
        <Card title="账面库存" className="min-w-0 mes-form" actions={summary && <span className="mes-muted mes-numeric text-xs" role="status">
            {rows.length} 项{selected.size > 0 ? ` · 已勾选 ${selected.size}` : ''}
        </span>}>
            <form className="ws-toolbar" role="search" aria-label="筛选账面库存" onSubmit={(event) => { event.preventDefault(); apply(filtersFrom(event.currentTarget)); }}>
                <Input name="q" label="物料编码或名称" defaultValue={filters.q} type="search" maxLength={128} />
                <Select label="物料类别" name="category" defaultValue={filters.category ?? ''} options={[{ value: '', label: '全部类别' }, ...options(categories)]} />
                <Input name="project_ref" label="项目号" placeholder="精确匹配" defaultValue={filters.project_ref} maxLength={100} />
                <Select label="高值筛选" name="high_value" defaultValue={filters.high_value ?? ''}>
                    <option value="">全部物料</option><option value="1">仅高值</option><option value="0">仅普通</option>
                </Select>
                <Button type="submit"><Filter size={15} aria-hidden="true" />筛选</Button>
                <Button variant="secondary" onClick={(event) => {
                    for (const field of event.currentTarget.form.elements) if (field.name) field.value = '';
                    apply({});
                }}><RotateCcw size={15} aria-hidden="true" />重置</Button>
            </form>
            <p className="mes-muted text-sm">项目号匹配曾发生该项目流水的物料，余额为当前线边仓共用总量。统计、导出与打印使用已应用的筛选条件。</p>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {summary && (rows.length ? <DataTable columns={columns}
                rows={rows} searchable={false} label="账面库存" rowMenu={rowMenu}
                onRowOpen={canCreate ? toggle : undefined} isRowSelected={canCreate ? (row) => selected.has(row.id) : undefined} /> : <InlineAlert>暂无匹配的线边仓账面库存。线边仓仅在「仓库发料并完成产线/工位物料签收」后入账，随后在工位扫码绑料或一般件完工过站时自动倒冲扣减；请确认是否已完成签收，或调整筛选条件。</InlineAlert>)}
        </Card>
        {summary && <Card title="在库预装半成品明细" className="min-w-0 mes-form">
            <p className="mes-muted">预装件独立列示，不计入账面库存。</p>
            <DataTable rows={summary.preassemblies} columns={preassemblyColumns} searchable={false}
                label="在库预装半成品明细" rowKey={(row) => JSON.stringify([row.batch_code, row.part_code, row.psn])}
                emptyTitle="暂无在库预装半成品" emptyDescription="离线预装完成并入线边仓的半成品会在这里单独列示。" />
        </Card>}
        {canCreate && <BatchBar count={rows.filter((row) => selected.has(row.id)).length} label="项物料" ariaLabel="已选物料操作"
            onClear={() => setSelected(new Set())}>
            <Button variant="primary" disabled={!onStocktake} onClick={onStocktake}><ClipboardCheck size={15} aria-hidden="true" />盘点已选物料</Button>
        </BatchBar>}
    </>;
}

export function CountSheet({ warehouse, rows, filters }) {
    return <section className="lineside-print">
        <h1>项目收尾盘点表</h1>
        <p>{[warehouse.line_name, `${warehouse.name}（${warehouse.code}）`].filter(Boolean).join(' · ')}　项目号 {filters.project_ref || '________'}　日期 __________</p>
        <p>物料范围　{filters.q || '全部编码'} · {categories[filters.category] || '全部类别'} · {({ 1: '高值', 0: '普通' })[filters.high_value] || '全部价值'}　共 {rows.length} 项</p>
        <table>
            <thead><tr>{['序号', '物料编码', '物料名称', '版本', '类别', '单位', '账面量', '实盘量', '差异', '处置及备注'].map((label) => <th key={label}>{label}</th>)}</tr></thead>
            <tbody>{rows.map((row, index) => <tr key={row.id}>
                <td>{index + 1}</td><td>{row.material_code}</td><td>{row.material_name}{row.is_high_value && '（高值）'}</td>
                <td>{row.material_revision}</td><td>{categories[row.category]}</td><td>{row.uom}</td><td>{formatQty(row.on_hand_qty)}</td>
                <td /><td /><td />
            </tr>)}</tbody>
        </table>
        <p>盘点人 ______________　复核人 ______________　主管 ______________</p>
    </section>;
}
