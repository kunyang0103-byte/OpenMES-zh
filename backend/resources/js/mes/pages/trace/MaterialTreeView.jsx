import React, { useId, useState } from 'react';
import { Link, useInRouterContext } from 'react-router-dom';
import { ChevronDown, ChevronRight, CornerDownRight, Layers3, List, ListTree } from 'lucide-react';
import { AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import Input from '../../components/ui/Input.jsx';
import { formatDateTime, formatQty } from '../../lib/format.js';
import { OrderConsumableBatches, TraceLink } from './TraceLinks.jsx';

const isAssembly = (node) => Boolean(node.is_subassembly || node.children?.length);
const stepLabel = ({ step_no, step_name }) => step_no == null && !step_name ? '未分工序'
    : [step_no != null && `工序 ${step_no}`, step_name].filter(Boolean).join(' · ');
const quantity = (row) => row.quantity == null ? '—' : [formatQty(row.quantity), row.uom].filter(Boolean).join(' ');
const serialNumber = (row) => row.component_sn || row.component_serial || (row.captured_tracking_type === 'serial' && row.identifier);

function Identifier({ row, canTrace }) {
    const serial = serialNumber(row);
    const subassembly = row.is_subassembly ?? Boolean(row.children?.length);
    const type = subassembly ? 'serial' : 'component_sn';
    const visible = !(row.is_subassembly && row.child_order_no === null);
    return <span className="mes-mono break-all">
        {canTrace && visible && serial ? <Link className="font-semibold text-teal-800 underline"
            to={`/trace?type=${type}&q=${encodeURIComponent(serial)}`}>{serial}</Link> : serial || row.identifier || '—'}
        {serial && row.identifier && ![serial, row.lot_number, row.material].includes(row.identifier) &&
            <span className="mes-muted block text-xs">{row.identifier}</span>}
    </span>;
}

function Lot({ row, canTrace }) {
    return <span className="mes-mono break-all">
        {canTrace ? <TraceLink type="lot" value={row.lot_number} /> : row.lot_number || '—'}
        {row.supplier_lot && <span className="mes-muted block text-xs">供应商批次 {row.supplier_lot}</span>}
    </span>;
}

function BindingStatus({ row }) {
    if (row.detached) return <Badge tone="warning">已解绑</Badge>;
    if (row.removed || row.unbound_at) return <Badge tone="warning">已拆下</Badge>;
    return <Badge tone="ok">已绑定</Badge>;
}

function BindingTime({ row }) {
    return <span className="whitespace-nowrap tabular-nums">
        {formatDateTime(row.bound_at)}
        {row.unbound_at && <span className="mes-muted block text-xs">拆下 {formatDateTime(row.unbound_at)}</span>}
    </span>;
}

const materialColumns = (canTrace) => [
    { key: 'source', label: '层级 / 来源', value: (row) => [
        `第 ${row.level} 层`, row.level > 1 && row.parent, row.child_order_no,
    ].filter(Boolean).join(' · ') },
    { key: 'step_no', label: '安装工序', value: stepLabel },
    { key: 'material', label: '物料编码' },
    { key: 'name', label: '物料名称' },
    { key: 'identifier', label: '追溯标识 / SN', value: (row) => [row.identifier, serialNumber(row)].filter(Boolean).join(' '),
        render: (row) => <Identifier row={row} canTrace={canTrace} /> },
    { key: 'lot_number', label: '内部批次', value: (row) => [row.lot_number, row.supplier_lot].filter(Boolean).join(' '),
        render: (row) => <Lot row={row} canTrace={canTrace} /> },
    { key: 'quantity', label: '数量', numeric: true, render: quantity },
    { key: 'bound_at', label: '绑定时间', value: (row) => formatDateTime(row.bound_at), render: (row) => <BindingTime row={row} /> },
    { key: 'status', label: '状态', sortable: false, render: (row) => <BindingStatus row={row} /> },
];

// The API's flat list is breadth-first. Match binding IDs to retain that order and add the tree depth.
function flatMaterials(tree, materials) {
    const rows = new Map(materials.map((row) => [row.id, { ...row, level: 1 }]));
    function visit(nodes, level, parent) {
        for (const node of nodes) {
            rows.set(node.id, { ...rows.get(node.id), ...node, level, parent: node.parent ?? parent });
            if (node.children?.length) visit(node.children, level + 1, serialNumber(node) || node.identifier);
        }
    }
    visit(tree, 1);
    return [...rows.values()];
}

function filterNodes(nodes, term) {
    if (!term) return nodes;
    return nodes.flatMap((node) => {
        const values = [node.material, node.name, node.identifier, node.component_sn, node.component_serial,
            node.child_order_no, node.lot_number, node.supplier_lot, stepLabel(node)];
        if (values.some((value) => value && String(value).toLowerCase().includes(term))) return [node];
        const children = filterNodes(node.children ?? [], term);
        return children.length ? [{ ...node, children }] : [];
    });
}

function groupByStep(nodes) {
    const groups = new Map();
    for (const node of nodes) {
        const label = stepLabel(node);
        if (!groups.has(label)) groups.set(label, { label, order: node.step_no ?? Infinity, rows: [] });
        groups.get(label).rows.push(node);
    }
    for (const group of groups.values()) group.rows.sort((a, b) => Number(isAssembly(b)) - Number(isAssembly(a)));
    return [...groups.values()].sort((a, b) => a.order - b.order);
}

function MaterialBranch({ node, depth = 0, canTrace, collapsed, toggle }) {
    const assembly = isAssembly(node);
    const expandable = Boolean(node.children?.length);
    const open = expandable && !collapsed.has(node.id);
    const name = node.name || node.material || '未命名物料';
    return <>
        <tr className={assembly ? 'bg-teal-50/70' : undefined}>
            <td className="min-w-48 [overflow-wrap:anywhere]">
                <div style={{ paddingInlineStart: `${depth * 1.25}rem` }}>
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        {depth > 0 && <CornerDownRight size={14} className="mes-muted" aria-hidden="true" />}
                        {expandable ? <button type="button" aria-expanded={open} onClick={() => toggle(node.id)}
                            className="inline-flex min-h-8 items-center gap-1 text-left font-semibold text-teal-900 hover:underline">
                            {open ? <ChevronDown size={16} aria-hidden="true" /> : <ChevronRight size={16} aria-hidden="true" />}
                            {name}
                        </button> : <strong>{name}</strong>}
                        {assembly && <Badge tone="teal">半成品总成</Badge>}
                        {node.material && node.name && <span className="mes-mono mes-muted">{node.material}</span>}
                    </div>
                    {node.child_order_no && <span className="mes-muted block text-xs">来源工单 {node.child_order_no}</span>}
                    {assembly && !expandable && node.child_consumable_count > 0 && <span className="mes-muted block text-xs">
                        含 {node.child_consumable_count} 批工单级耗材{canTrace && serialNumber(node) ? '，点击 SN 查看' : ''}
                    </span>}
                </div>
            </td>
            <td><Identifier row={node} canTrace={canTrace} /></td>
            <td><Lot row={node} canTrace={canTrace} /></td>
            <td className="mes-table__number whitespace-nowrap">{quantity(node)}</td>
            <td><BindingTime row={node} /></td>
            <td><BindingStatus row={node} /></td>
        </tr>
        {open && node.children.map((child) => <MaterialBranch key={child.id} node={child} depth={depth + 1}
            canTrace={canTrace} collapsed={collapsed} toggle={toggle} />)}
    </>;
}

export default function MaterialTreeView({ tree = [], materials = [], internal = false, consumableBatches = [] }) {
    const canTrace = useInRouterContext() && internal;
    const [view, setView] = useState('tree');
    const [query, setQuery] = useState('');
    const [collapsed, setCollapsed] = useState(new Set());
    const id = useId();
    const tabs = [
        { value: 'tree', label: '核心件与半成品树', icon: ListTree },
        { value: 'flat', label: '平铺明细表', icon: List },
    ];
    if (consumableBatches.length) tabs.push({ value: 'consumables', label: '工单级一般料参考', icon: Layers3,
        count: consumableBatches.length, countLabel: `${consumableBatches.length} 批` });

    const roots = tree.length ? tree : materials;
    const rows = flatMaterials(roots, materials);
    const assemblies = rows.filter(isAssembly);
    const expandable = assemblies.filter((node) => node.children?.length);
    const groups = groupByStep(filterNodes(roots, query.trim().toLowerCase()));

    function toggle(key) {
        const next = new Set(collapsed);
        if (next.has(key)) next.delete(key);
        else next.add(key);
        setCollapsed(next);
    }

    return <Card title="实际用料与预装追溯" className="grid grid-cols-1 gap-3">
        <AnimatedTabs id={id} label="用料视图" tabs={tabs} value={view} onChange={setView} />
        <div role="tabpanel" id={`${id}-panel-${view}`} aria-labelledby={`${id}-tab-${view}`}>
            {view === 'tree' && <div className="grid grid-cols-1 gap-3">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="mr-auto text-sm tabular-nums">
                        自制半成品 {assemblies.length} 件 · 外购核心件 {rows.length - assemblies.length} 件
                        {(internal || consumableBatches.length > 0) && ` · 工单级一般料 ${consumableBatches.length} 批`}
                    </span>
                    <Input type="search" aria-label="搜索物料树" placeholder="搜索物料、SN、批次或工序" value={query}
                        onChange={(event) => { setQuery(event.target.value); setCollapsed(new Set()); }} />
                    {expandable.length > 0 && <Button variant="secondary"
                        onClick={() => setCollapsed(new Set(collapsed.size ? [] : expandable.map((node) => node.id)))}>
                        {collapsed.size ? '展开全部' : '折叠全部'}
                    </Button>}
                </div>
                {groups.length ? <div className="mes-table">
                    <div className="mes-table__scroll">
                        <table aria-label="核心件与半成品树">
                            <thead><tr>
                                <th scope="col">物料名称 / 编码</th><th scope="col">追溯标识 / SN</th><th scope="col">内部批次</th>
                                <th scope="col" className="mes-table__number">数量</th><th scope="col">绑定时间</th><th scope="col">状态</th>
                            </tr></thead>
                            {groups.map((group) => <tbody key={group.label}>
                                <tr className="bg-slate-100"><th scope="rowgroup" colSpan={6}>{group.label}</th></tr>
                                {group.rows.map((node) => <MaterialBranch key={node.id} node={node}
                                    canTrace={canTrace} collapsed={collapsed} toggle={toggle} />)}
                            </tbody>)}
                        </table>
                    </div>
                </div> : <EmptyState title={roots.length ? '未找到匹配的物料' : '暂无用料记录'}
                    description={roots.length ? '请更换关键词或清空搜索。' : undefined} />}
            </div>}
            {view === 'flat' && <DataTable label="用料清单" columns={materialColumns(canTrace)} rows={rows} emptyTitle="暂无用料记录" />}
            {view === 'consumables' && <OrderConsumableBatches batches={consumableBatches} internal={canTrace} />}
        </div>
    </Card>;
}
