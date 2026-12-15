import React, { useId, useState } from 'react';
import { ChevronDown, ChevronRight, Component, Layers3 } from 'lucide-react';
import { AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import { formatDateTime } from '../../lib/format.js';

const tabs = [{ value: 'tree', label: '嵌套 BOM 树' }, { value: 'flat', label: '平铺清单' }];
const columns = [
    { key: 'identifier', label: '物料标识' }, { key: 'name', label: '物料名称' }, { key: 'component_sn', label: '部件 SN' },
    { key: 'parent', label: '上级 SN' }, { key: 'lot_number', label: '内部批次' }, { key: 'supplier_lot', label: '供应商批次' },
    { key: 'quantity', label: '数量', numeric: true }, { key: 'bound_at', label: '绑定时间', value: (row) => formatDateTime(row.bound_at) },
    { key: 'status', label: '绑定状态', sortable: false, render: (row) => <BindingStatus row={row} /> },
];

function BindingStatus({ row }) {
    if (row.detached) return <Badge tone="warning">已解绑</Badge>;
    if (row.removed || row.unbound_at) return <Badge tone="warning">已拆下</Badge>;
    return <Badge tone="ok">已绑定</Badge>;
}

function MaterialBranch({ node }) {
    const [open, setOpen] = useState(false);
    const id = useId();
    const hasChildren = Boolean(node.children?.length);
    const name = node.name ?? node.material ?? node.identifier;
    return <li className="grid gap-2">
        <div className="rounded-md border border-slate-200 p-3">
            <div className="flex flex-wrap items-center gap-2">
                {hasChildren ? <button type="button" aria-expanded={open} aria-controls={id}
                    className="mes-button mes-button--ghost" onClick={() => setOpen(!open)}>
                    {open ? <ChevronDown size={17} /> : <ChevronRight size={17} />}{name}
                </button> : <span className="flex items-center gap-2 font-semibold"><Component size={17} />{name}</span>}
                <code className="break-all text-sm">{node.identifier}</code><BindingStatus row={node} />
            </div>
            <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm mes-muted tabular-nums">
                {node.component_sn && <span>部件 SN {node.component_sn}</span>}
                {node.parent && <span>上级 SN {node.parent}</span>}
                {node.lot_number && <span>内部批次 {node.lot_number}</span>}
                {node.supplier_lot && <span>供应商批次 {node.supplier_lot}</span>}
                <span>数量 {node.quantity ?? '—'}</span>
                {node.bound_at && <span>绑定 <time dateTime={node.bound_at}>{formatDateTime(node.bound_at)}</time></span>}
                {node.unbound_at && <span>拆下 <time dateTime={node.unbound_at}>{formatDateTime(node.unbound_at)}</time></span>}
            </div>
        </div>
        {hasChildren && <div id={id} hidden={!open}>{open && <ul className="ml-4 grid gap-2 border-l-2 border-teal-200 pl-3">
            {node.children.map((child) => <MaterialBranch key={child.id} node={child} />)}
        </ul>}</div>}
    </li>;
}

export default function MaterialTreeView({ tree = [], materials = [], serial }) {
    const [view, setView] = useState(tree.length || !materials.length ? 'tree' : 'flat');
    const id = useId();

    return <Card title="实际用料与预装追溯" className="grid grid-cols-1 gap-3">
        <AnimatedTabs id={id} label="用料视图" tabs={tabs} value={view} onChange={setView} />
        <div role="tabpanel" id={`${id}-panel-${view}`} aria-labelledby={`${id}-tab-${view}`}>
            {view === 'tree' ? <div className="grid gap-3">
                {serial && <div className="flex items-center gap-2 font-semibold"><Layers3 size={18} />{serial}</div>}
                {tree.length ? <div className="overflow-x-auto">
                    <ul className="grid gap-2">{tree.map((node) => <MaterialBranch key={node.id} node={node} />)}</ul>
                </div> : <EmptyState title="暂无嵌套用料" />}
            </div> : <DataTable label="用料清单" columns={columns} rows={materials} />}
        </div>
    </Card>;
}
