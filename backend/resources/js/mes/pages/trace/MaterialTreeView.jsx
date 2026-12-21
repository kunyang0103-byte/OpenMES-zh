import React, { useId, useState } from 'react';
import { Link, useInRouterContext } from 'react-router-dom';
import { ChevronDown, ChevronRight, Component, Layers3, List, ListTree } from 'lucide-react';
import { AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import { formatDateTime } from '../../lib/format.js';

const tabs = [{ value: 'tree', label: '嵌套 BOM 树', icon: ListTree }, { value: 'flat', label: '平铺清单', icon: List }];
const materialColumns = (canTrace) => [
    { key: 'identifier', label: '物料标识', render: (row) => <span className="mes-mono">{row.identifier ?? '—'}</span>, value: (row) => row.identifier },
    { key: 'name', label: '物料名称' },
    { key: 'component_sn', label: '部件 SN', render: (row) => <ComponentSerial serial={row.component_sn} canTrace={canTrace} />, value: (row) => row.component_sn },
    { key: 'parent', label: '上级 SN' }, { key: 'lot_number', label: '内部批次' }, { key: 'supplier_lot', label: '供应商批次' },
    { key: 'quantity', label: '数量', numeric: true }, { key: 'bound_at', label: '绑定时间', value: (row) => formatDateTime(row.bound_at) },
    { key: 'status', label: '绑定状态', sortable: false, render: (row) => <BindingStatus row={row} /> },
];

function ComponentSerial({ serial, canTrace }) {
    if (!canTrace || !serial) return <span className="mes-mono">{serial || '—'}</span>;
    return <Link className="mes-mono break-all font-semibold text-teal-800 underline"
        to={`/trace?type=serial&q=${encodeURIComponent(serial)}`}>{serial}</Link>;
}

function BindingStatus({ row }) {
    if (row.detached) return <Badge tone="warning">已解绑</Badge>;
    if (row.removed || row.unbound_at) return <Badge tone="warning">已拆下</Badge>;
    return <Badge tone="ok">已绑定</Badge>;
}

function MaterialBranch({ node, canTrace }) {
    const [open, setOpen] = useState(false);
    const id = useId();
    const hasChildren = Boolean(node.children?.length);
    const name = node.name ?? node.material ?? node.identifier;
    return <li className="grid gap-2">
        <div className="rounded-lg border border-[var(--rd-line)] bg-white p-3 transition-colors hover:border-[var(--rd-line-3)]">
            <div className="flex flex-wrap items-center gap-2">
                {hasChildren ? <button type="button" aria-expanded={open} aria-controls={id}
                    className="mes-button mes-button--ghost" onClick={() => setOpen(!open)}>
                    {open ? <ChevronDown size={15} aria-hidden="true" /> : <ChevronRight size={15} aria-hidden="true" />}{name}
                </button> : <span className="flex items-center gap-2 font-semibold"><Component size={15} aria-hidden="true" />{name}</span>}
                <code className="break-all text-sm mes-mono">{node.identifier}</code><BindingStatus row={node} />
            </div>
            <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm mes-muted tabular-nums">
                {node.component_sn && <span>部件 SN <ComponentSerial serial={node.component_sn} canTrace={canTrace} /></span>}
                {node.parent && <span>上级 SN {node.parent}</span>}
                {node.lot_number && <span>内部批次 {node.lot_number}</span>}
                {node.supplier_lot && <span>供应商批次 {node.supplier_lot}</span>}
                <span>数量 {node.quantity ?? '—'}</span>
                {node.bound_at && <span>绑定 <time dateTime={node.bound_at}>{formatDateTime(node.bound_at)}</time></span>}
                {node.unbound_at && <span>拆下 <time dateTime={node.unbound_at}>{formatDateTime(node.unbound_at)}</time></span>}
            </div>
        </div>
        {hasChildren && <div id={id} hidden={!open}>{open && <ul className="ml-4 grid gap-2 border-l-2 border-[var(--rd-brand-100)] pl-3">
            {node.children.map((child) => <MaterialBranch key={child.id} node={child} canTrace={canTrace} />)}
        </ul>}</div>}
    </li>;
}

export default function MaterialTreeView({ tree = [], materials = [], serial, internal = false }) {
    const canTrace = useInRouterContext() && internal;
    const [view, setView] = useState(tree.length || !materials.length ? 'tree' : 'flat');
    const id = useId();

    return <Card title="实际用料与预装追溯" className="grid grid-cols-1 gap-3">
        <AnimatedTabs id={id} label="用料视图" tabs={tabs} value={view} onChange={setView} />
        <div role="tabpanel" id={`${id}-panel-${view}`} aria-labelledby={`${id}-tab-${view}`}>
            {view === 'tree' ? <div className="grid gap-3">
                {serial && <div className="flex items-center gap-2 font-semibold"><Layers3 size={16} aria-hidden="true" /><span className="mes-mono">{serial}</span></div>}
                {tree.length ? <div className="overflow-x-auto">
                    <ul className="grid gap-2">{tree.map((node) => <MaterialBranch key={node.id} node={node} canTrace={canTrace} />)}</ul>
                </div> : <EmptyState title="暂无嵌套用料" description={materials.length ? '切换到「平铺清单」查看已绑定的用料。' : undefined} />}
            </div> : <DataTable label="用料清单" columns={materialColumns(canTrace)} rows={materials} emptyTitle="暂无用料记录" />}
        </div>
    </Card>;
}
