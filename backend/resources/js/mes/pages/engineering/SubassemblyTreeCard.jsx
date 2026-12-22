import React, { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    AlertTriangle, ArrowUpRight, Boxes, ChevronDown, ChevronRight, ChevronsDownUp, ChevronsUpDown,
    GitBranch, Layers, Link2, Package, Workflow,
} from 'lucide-react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { formatQty } from '../../lib/format.js';
import { SupplyModeBadge } from './BomCsvImportModal.jsx';
import { ActiveBadge, EngineeringError, TrackingBadge } from './MaterialsDrawer.jsx';

const routeStatusConfig = {
    published: { tone: 'ok', label: (v) => `工艺路线 V${v}` },
    draft: { tone: 'warning', label: () => '工艺路线草稿' },
    none: { tone: 'neutral', label: () => '未配置路线' },
};

const revisionLifecycleLabels = {
    released: '已发布',
    draft: '草稿',
    obsolete: '已作废',
};

function formatRevisionOptionLabel(rev) {
    const routeLabel = rev.route_status === 'published' && rev.published_route_version != null
        ? `工艺路线 V${rev.published_route_version}`
        : rev.route_status === 'draft'
            ? '工艺路线草稿'
            : '未配置路线';
    const lifecycleLabel = revisionLifecycleLabels[rev.lifecycle_status] ?? rev.lifecycle_status;
    return lifecycleLabel ? `${rev.code} · ${routeLabel}（${lifecycleLabel}）` : `${rev.code} · ${routeLabel}`;
}

function collectExpandableKeys(nodes) {
    const keys = [];
    function visit(list) {
        for (const node of list) {
            if (node.children?.length) {
                keys.push(node.key);
                visit(node.children);
            }
        }
    }
    visit(nodes);
    return keys;
}

function RouteStatusBadge({ status, version }) {
    const entry = routeStatusConfig[status] ?? routeStatusConfig.none;
    return (
        <Badge tone={entry.tone}>
            <Workflow size={11} aria-hidden="true" />
            {entry.label(version)}
        </Badge>
    );
}

function SubassemblyNode({ node, collapsed, onToggle, onSelectProduct }) {
    const hasChildren = Boolean(node.children?.length);
    const expanded = hasChildren && !collapsed.has(node.key);
    const navigable = Boolean(node.product_id && onSelectProduct);
    const stepText = node.step_labels?.length
        ? node.step_labels.join('、')
        : (node.step_summary || (node.step_number != null || node.step_name
            ? [node.step_number != null && `工序 ${node.step_number}`, node.step_name].filter(Boolean).join(' · ')
            : null));
    const unit = node.unit_of_measure || 'pcs';
    const qtyText = `${formatQty(node.quantity_per_unit)} ${unit}`;
    const showCumulative = node.depth > 1
        && node.cumulative_quantity != null
        && Number(node.cumulative_quantity) !== Number(node.quantity_per_unit);

    return (
        <li className="mes-sub-tree__item">
            <div className={`mes-sub-tree__node${navigable ? ' mes-sub-tree__node--navigable' : ''}${node.cycle_detected ? ' mes-sub-tree__node--cycle' : ''}`}>
                <div className="mes-sub-tree__row">
                    <div className="mes-sub-tree__lead">
                        {hasChildren ? (
                            <button
                                type="button"
                                className="mes-sub-tree__toggle"
                                aria-expanded={expanded}
                                aria-label={expanded ? `收起 ${node.name} 下级半成品` : `展开 ${node.name} 下级半成品`}
                                onClick={() => onToggle(node.key)}
                            >
                                {expanded ? <ChevronDown size={15} aria-hidden="true" /> : <ChevronRight size={15} aria-hidden="true" />}
                            </button>
                        ) : (
                            <span className="mes-sub-tree__leaf-dot" aria-hidden="true" />
                        )}
                        {navigable ? (
                            <button
                                type="button"
                                className="mes-sub-tree__identity"
                                title="点击查看该半成品"
                                onClick={() => onSelectProduct(node.product_id)}
                            >
                                <span className="mes-sub-tree__name">{node.name}</span>
                                <span className="mes-mono mes-sub-tree__code">{node.code}</span>
                                <ArrowUpRight size={14} className="mes-sub-tree__jump" aria-hidden="true" />
                            </button>
                        ) : (
                            <span className="mes-sub-tree__identity mes-sub-tree__identity--static">
                                <span className="mes-sub-tree__name">{node.name}</span>
                                <span className="mes-mono mes-sub-tree__code">{node.code}</span>
                            </span>
                        )}
                        <Badge tone="info">{node.product_kind === 'finished' ? '成品子件' : '半成品'}</Badge>
                        {!node.is_active && <ActiveBadge active={false} />}
                        {node.cycle_detected && (
                            <Badge tone="warning">
                                <AlertTriangle size={11} aria-hidden="true" />
                                循环引用已拦截
                            </Badge>
                        )}
                    </div>
                    <div className="mes-sub-tree__qty-group">
                        <span className="mes-sub-tree__qty" title={node.step_labels?.length > 1 ? `已汇总 ${node.step_labels.length} 道工序的单台父级用量` : '单台父级所需用量'}>
                            单台 <strong>{qtyText}</strong>
                        </span>
                        {showCumulative && (
                            <span className="mes-sub-tree__qty mes-sub-tree__qty--total" title="折合单台根成品的累计用量">
                                整机合计 <strong>{formatQty(node.cumulative_quantity)} {unit}</strong>
                            </span>
                        )}
                        {Number(node.scrap_percentage) > 0 && (
                            <span className="mes-sub-tree__scrap">损耗 {formatQty(node.scrap_percentage)}%</span>
                        )}
                    </div>
                </div>
                <div className="mes-sub-tree__meta">
                    {node.source_label && (
                        <span className="mes-sub-tree__meta-chip">
                            <Layers size={12} aria-hidden="true" />
                            {node.source_label}
                        </span>
                    )}
                    {stepText && (
                        <span className="mes-sub-tree__meta-chip" title={stepText}>
                            <GitBranch size={12} aria-hidden="true" />
                            {stepText}
                        </span>
                    )}
                    {node.tracking_type && <TrackingBadge type={node.tracking_type} />}
                    {node.supply_mode && <SupplyModeBadge mode={node.supply_mode} trackingType={node.tracking_type} />}
                    {node.product_id && (
                        <RouteStatusBadge status={node.route_status} version={node.published_route_version} />
                    )}
                    {node.latest_revision_code && (
                        <span className="mes-sub-tree__meta-chip mes-mono">
                            版本 {node.latest_revision_code}
                        </span>
                    )}
                    {!node.product_id && (
                        <span className="mes-sub-tree__meta-chip">未建半成品产品档案</span>
                    )}
                </div>
            </div>
            {expanded && (
                <ul className="mes-sub-tree__branch" role="group" aria-label={`${node.name} 的下级半成品`}>
                    {node.children.map((child) => (
                        <SubassemblyNode
                            key={child.key}
                            node={child}
                            collapsed={collapsed}
                            onToggle={onToggle}
                            onSelectProduct={onSelectProduct}
                        />
                    ))}
                </ul>
            )}
        </li>
    );
}

export default function SubassemblyTreeCard({
    product,
    treeState,
    revisions = [],
    canReadRoute = false,
    requestedRevisionId = null,
    onSelectProduct,
    onSelectRevision,
    onRetry,
}) {
    const [collapsed, setCollapsed] = useState(() => new Set());
    const data = treeState?.data ?? null;
    const children = data?.children ?? [];
    const usedInParents = data?.used_in_parents ?? [];
    const selectedRevision = data?.selected_revision ?? null;
    const availableRevisions = data?.available_revisions ?? [];
    const summary = data?.summary ?? { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false };
    const isSemiFinished = product?.product_kind === 'semi_finished';

    useEffect(() => {
        setCollapsed(new Set());
    }, [product?.id, selectedRevision?.id]);

    const expandableKeys = useMemo(() => collectExpandableKeys(children), [children]);
    const allCollapsed = expandableKeys.length > 0 && expandableKeys.every((key) => collapsed.has(key));

    function toggleNode(key) {
        setCollapsed((previous) => {
            const next = new Set(previous);
            if (next.has(key)) next.delete(key);
            else next.add(key);
            return next;
        });
    }

    function expandAll() {
        setCollapsed(new Set());
    }

    function collapseAll() {
        setCollapsed(new Set(expandableKeys));
    }

    const showTreeCard = !isSemiFinished
        || children.length > 0
        || availableRevisions.length > 1
        || Boolean(selectedRevision && !selectedRevision.is_default)
        || Boolean(treeState?.error);
    const showParentCard = isSemiFinished && usedInParents.length > 0;

    if (!showTreeCard && !showParentCard) {
        return null;
    }

    const sourceRevisionCode = data?.root?.source_revision_code ?? selectedRevision?.code ?? data?.root?.latest_revision_code ?? null;
    const sourceRouteVersion = data?.root?.source_route_version ?? data?.root?.published_route_version ?? null;
    const sourceRouteIsDraft = Boolean(data?.root?.source_route_is_draft)
        || (data?.root?.route_status === 'draft' && sourceRouteVersion === null);
    const targetRevisionId = selectedRevision?.id ?? data?.root?.latest_revision_id ?? revisions[0]?.id ?? null;
    const selectValue = requestedRevisionId ?? selectedRevision?.id ?? '';

    const headerActions = (
        <div className="mes-button-row">
            {availableRevisions.length > 1 && onSelectRevision && (
                <div className="mes-select mes-sub-tree__rev-select-wrap">
                    <select
                        aria-label="切换产品版本"
                        aria-busy={Boolean(treeState?.loading)}
                        className="mes-input mes-sub-tree__rev-select"
                        value={selectValue}
                        onChange={(event) => onSelectRevision(event.target.value ? Number(event.target.value) : null)}
                    >
                        {availableRevisions.map((rev) => (
                            <option key={rev.id} value={rev.id}>
                                {formatRevisionOptionLabel(rev)}
                            </option>
                        ))}
                    </select>
                    <ChevronDown size={14} aria-hidden="true" />
                </div>
            )}
            {treeState?.loading && data && (
                <span className="mes-muted text-xs" role="status">正在切换版本…</span>
            )}
            {children.length > 0 && (
                <span className="mes-muted text-xs">
                    直接 {summary.direct_count} · 总计 {summary.total_count} · {summary.max_depth} 层
                </span>
            )}
            {expandableKeys.length > 0 && (
                <>
                    <Button variant="ghost" disabled={collapsed.size === 0} onClick={expandAll}>
                        <ChevronsUpDown size={14} aria-hidden="true" />
                        全部展开
                    </Button>
                    <Button variant="ghost" disabled={allCollapsed} onClick={collapseAll}>
                        <ChevronsDownUp size={14} aria-hidden="true" />
                        全部收起
                    </Button>
                </>
            )}
        </div>
    );

    return (
        <>
            {showTreeCard && (
                <Card
                    title={isSemiFinished ? '下级半成品结构树' : '关联半成品结构树'}
                    actions={headerActions}
                >
                    <EngineeringError error={treeState?.error} title="读取关联半成品结构树" onRetry={onRetry ?? treeState?.reload} />
                    {treeState?.loading && !data && (
                        <p className="mes-muted text-sm" role="status">正在加载关联半成品结构树…</p>
                    )}
                    {summary.has_cycle && (
                        <InlineAlert tone="warning" title="检测到工艺路线循环引用">
                            部分半成品存在循环引用，已在树结构中自动拦截以防递归死循环，请核查对应工艺路线的物料分配或并行预装配置。
                        </InlineAlert>
                    )}
                    {data && children.length > 0 && (
                        <div className="mes-sub-tree" aria-label="关联半成品结构树" aria-busy={Boolean(treeState?.loading)}>
                            <div className="mes-sub-tree__root">
                                <span className="mes-sub-tree__root-icon" aria-hidden="true">
                                    {isSemiFinished ? <Package size={16} /> : <Boxes size={16} />}
                                </span>
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <strong className="text-sm text-[var(--rd-ink)]">{data.root?.name ?? product.name}</strong>
                                        <span className="mes-mono mes-muted">{data.root?.code ?? product.code}</span>
                                        <Badge tone={isSemiFinished ? 'info' : 'teal'}>
                                            {isSemiFinished ? '半成品' : '成品'}
                                        </Badge>
                                        <RouteStatusBadge
                                            status={data.root?.route_status}
                                            version={data.root?.published_route_version}
                                        />
                                    </div>
                                    <p className="mes-sub-tree__source-line mes-muted mt-1 text-xs">
                                        {sourceRevisionCode && sourceRouteIsDraft ? (
                                            <>
                                                <Badge tone="warning">草稿</Badge>
                                                <span>数据来源：版本 {sourceRevisionCode} · 工艺路线草稿</span>
                                            </>
                                        ) : sourceRevisionCode && sourceRouteVersion != null && sourceRouteVersion > 0 ? (
                                            <span>数据来源：版本 {sourceRevisionCode} · 工艺路线 V{sourceRouteVersion}</span>
                                        ) : (
                                            <span>点击任意半成品节点可直接切换查看其产品主数据与工艺路线</span>
                                        )}
                                    </p>
                                </div>
                            </div>
                            <ul className="mes-sub-tree__branch mes-sub-tree__branch--root" role="tree" aria-label="半成品子节点列表">
                                {children.map((node) => (
                                    <SubassemblyNode
                                        key={node.key}
                                        node={node}
                                        collapsed={collapsed}
                                        onToggle={toggleNode}
                                        onSelectProduct={onSelectProduct}
                                    />
                                ))}
                            </ul>
                        </div>
                    )}
                    {data && children.length === 0 && !treeState?.error && (
                        <EmptyState
                            icon={Layers}
                            title="暂未关联半成品"
                            description={targetRevisionId
                                ? '在工艺路线设计器的物料分配中添加自制半成品或配置并行预装后，此处将自动展示关联半成品树。'
                                : '在工艺路线设计器的物料分配中添加自制半成品或配置并行预装后，此处将自动展示关联半成品树。请先在下方「产品版本」中新建产品版本。'}
                            actions={targetRevisionId && canReadRoute && (
                                <Link
                                    className="mes-button mes-button--secondary"
                                    to={`/engineering/routes/${targetRevisionId}`}
                                >
                                    前往设计工艺路线
                                </Link>
                            )}
                        />
                    )}
                </Card>
            )}
            {showParentCard && (
                <Card
                    title="所属上级成品"
                    actions={<span className="mes-muted text-xs">被 {usedInParents.length} 个上级产品引用</span>}
                >
                    <ul className="mes-sub-parents" aria-label="所属上级成品列表">
                        {usedInParents.map((parent) => (
                            <li key={`${parent.product_id}:${parent.source_label}`}>
                                <button
                                    type="button"
                                    className="mes-sub-parent-chip"
                                    title={`点击查看上级${parent.product_kind === 'semi_finished' ? '半成品' : '成品'} ${parent.name}`}
                                    onClick={() => onSelectProduct?.(parent.product_id)}
                                >
                                    <Link2 size={14} className="shrink-0 text-[var(--rd-brand)]" aria-hidden="true" />
                                    <span className="font-semibold text-[var(--rd-ink)]">{parent.name}</span>
                                    <span className="mes-mono mes-muted">{parent.code}</span>
                                    <Badge tone={parent.product_kind === 'semi_finished' ? 'info' : 'teal'}>
                                        {parent.product_kind === 'semi_finished' ? '半成品' : '成品'}
                                    </Badge>
                                    <span className="mes-muted text-xs">
                                        单台 {formatQty(parent.quantity_per_unit)} {parent.unit_of_measure || 'pcs'}
                                    </span>
                                    {parent.source_label && <span className="mes-muted text-xs">· {parent.source_label}</span>}
                                    <ArrowUpRight size={13} className="mes-sub-parent-chip__arrow" aria-hidden="true" />
                                </button>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
        </>
    );
}
