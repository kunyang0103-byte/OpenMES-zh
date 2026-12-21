import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    Box, Check, ChevronDown, Copy, Download, GripVertical, Inbox, Info, Layers,
    MoreHorizontal, Plus, ScanLine, Search, Sparkles, Trash2, Users, Workflow, X,
} from 'lucide-react';
import { ContextMenu, HighlightText, SearchableCombo, rectFromElement } from './RoutePopovers.jsx';
import { CAPTURE_MODE_LABELS, SUPPLY_MODE_SHORT, TRACKING_META, TRACKING_RANK, materialOptionLabel, resolvedBomRows, validIssueSteps } from './routeCatalog.js';

function MatAvatar({ track }) {
    const m = TRACKING_META[track] ?? TRACKING_META.none;
    const Icon = track === 'serial' ? ScanLine : track === 'batch' ? Layers : Box;
    return <span className="rd2-mat-av" style={{ background: m.bg, color: m.fg }}><Icon size={14} /></span>;
}

function TrackBadge({ track }) {
    const m = TRACKING_META[track] ?? TRACKING_META.none;
    return <span className={`rd2-badge ${m.cls}`}>{m.short}</span>;
}

export function LineSignSwitch({ row, readOnly, onUpdateBom }) {
    if (row.mode === 'supplier_provided') return <span className="rd2-faint">—</span>;
    return (
        <button
            type="button"
            className={`rd2-switch sm ${row.sign ? 'on' : ''}`}
            disabled={readOnly || row.signRequired}
            title={row.signRequired ? '自制半成品按 SN 绑码前必须完成产线签收，不能关闭。' : undefined}
            aria-label={`${row.name} 产线签收`}
            aria-pressed={row.sign}
            onClick={() => onUpdateBom?.('patch', { uid: row.uid, changes: { requires_line_sign: row.sign ? false : undefined } })}
        />
    );
}

export function CaptureModeSelect({ row, readOnly, onUpdateBom }) {
    const { materialTrackingType, captureMode } = row;
    const rank = TRACKING_RANK[materialTrackingType] ?? 0;
    const label = CAPTURE_MODE_LABELS[materialTrackingType] ?? '不采集';
    const invalid = !row.published && TRACKING_RANK[captureMode] > rank;
    const canUpgrade = !readOnly && Boolean(row.materialId);
    const requestUpgrade = (toType) => onUpdateBom?.('requestUpgrade', {
        uid: row.uid,
        materialId: row.materialId,
        code: row.code,
        name: row.name,
        fromType: materialTrackingType,
        toType,
    });
    return (
        <div className="rd2-stack" style={{ gap: 4, width: 210, alignItems: 'flex-start' }}>
            <select
                className="rd2-select rd2-input-sm"
                aria-label={`${row.name} 追溯采集`}
                aria-invalid={invalid}
                disabled={readOnly}
                value={captureMode ?? ''}
                onChange={(event) => {
                    const nextMode = event.target.value;
                    if (nextMode && (TRACKING_RANK[nextMode] ?? 0) > rank && canUpgrade) {
                        requestUpgrade(nextMode);
                        return;
                    }
                    onUpdateBom?.('patch', { uid: row.uid, changes: { capture_mode: nextMode || undefined } });
                }}
            >
                <option value="">跟随物料（当前：{label}）</option>
                <option value="serial" disabled={TRACKING_RANK.serial > rank && !canUpgrade}>
                    {TRACKING_RANK.serial > rank ? '序列号 (SN) · 升主数据' : '序列号 (SN)'}
                </option>
                <option value="batch" disabled={TRACKING_RANK.batch > rank && !canUpgrade}>
                    {TRACKING_RANK.batch > rank ? '批次 · 升主数据' : '批次'}
                </option>
                <option value="none">不采集</option>
            </select>
            <span className={`rd2-badge ${TRACKING_META[materialTrackingType]?.cls ?? 'rd2-b-none'}`}>
                物料：{rank === 0 ? '免追溯' : label}
            </span>
            {invalid && (
                <div className="rd2-stack" style={{ gap: 4, alignItems: 'flex-start' }}>
                    <small style={{ color: 'var(--rd-amber-700)' }}>已超过物料主数据等级，发布前请调整或升级物料主数据</small>
                    {canUpgrade && (
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-soft rd2-btn-xs"
                            onClick={() => requestUpgrade(captureMode)}
                        >就地升级物料主数据</button>
                    )}
                </div>
            )}
        </div>
    );
}

export default function BomWorkspaceV2({
    design,
    data,
    readOnly = false,
    dirty = false,
    scope = 'all',
    searchQuery = '',
    onScopeChange,
    onSearchChange,
    onUpdateBom,
    onAutoClassify,
    onImportTemplate,
    onSyncTemplate,
    onToast,
    searchInputRef,
}) {
    const [trackFilter, setTrackFilter] = useState('all');
    const [supplyFilter, setSupplyFilter] = useState('all');
    const [selected, setSelected] = useState(() => new Set());
    const [dropTarget, setDropTarget] = useState(null);
    const [flashIds, setFlashIds] = useState(() => new Set());
    const [combo, setCombo] = useState(null);
    const [menu, setMenu] = useState(null);
    const localSearchRef = useRef(null);
    const effectiveSearchRef = searchInputRef ?? localSearchRef;

    const rows = useMemo(() => resolvedBomRows(design, data), [design, data]);
    const steps = useMemo(
        () => [...(design?.steps ?? [])].sort((a, b) => (a.number ?? 9999) - (b.number ?? 9999)),
        [design?.steps],
    );
    const stepById = useMemo(() => new Map(steps.map((s) => [s.id, s])), [steps]);

    // Clear stale selections when rows change
    useEffect(() => {
        const valid = new Set(rows.map((r) => r.uid));
        setSelected((prev) => {
            const next = new Set([...prev].filter((id) => valid.has(id)));
            return next.size === prev.size ? prev : next;
        });
    }, [rows]);

    // Esc clears selection in BOM view
    useEffect(() => {
        function onKey(e) {
            if (e.key === 'Escape' && selected.size > 0 && !combo && !menu) {
                setSelected(new Set());
            }
        }
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [selected.size, combo, menu]);

    const filtered = useMemo(() => {
        const ql = searchQuery.trim().toLowerCase();
        return rows.filter((b) => {
            if (scope === 'unassigned' && b.stepId) return false;
            if (scope !== 'all' && scope !== 'unassigned' && b.stepId !== scope) return false;
            if (trackFilter !== 'all' && b.trackingType !== trackFilter) return false;
            if (supplyFilter !== 'all' && b.mode !== supplyFilter) return false;
            if (ql && !`${b.code} ${b.name} ${b.revision}`.toLowerCase().includes(ql)) return false;
            return true;
        });
    }, [rows, scope, trackFilter, supplyFilter, searchQuery]);

    const total = rows.length;
    const unassignedCount = rows.filter((r) => !r.stepId).length;
    const pct = total ? Math.round(((total - unassignedCount) / total) * 100) : 100;
    const scopeTitle = scope === 'all'
        ? '全部物料'
        : scope === 'unassigned'
            ? '未分配工序'
            : `${stepById.get(scope)?.number ?? '—'} · ${stepById.get(scope)?.name || scope}`;
    const trackCount = (t) => rows.filter((b) => t === 'all' || b.trackingType === t).length;
    const allSel = filtered.length > 0 && filtered.every((r) => selected.has(r.uid));
    const someSel = filtered.some((r) => selected.has(r.uid));
    const signRows = rows.filter((r) => selected.has(r.uid) && !r.signRequired && r.mode !== 'supplier_provided');

    function batchSign(on) {
        const uids = signRows.filter((row) => row.sign !== on).map((row) => row.uid);
        if (!uids.length) return;
        onUpdateBom?.('batchSign', { uids, on });
        const skipped = selected.size - uids.length;
        setSelected(new Set());
        onToast?.(`已${on ? '开启' : '关闭'} ${uids.length} 项的产线签收${skipped ? `，${skipped} 项未变更` : ''}`, 'ok', true);
    }

    function flash(uids) {
        setFlashIds(new Set(uids));
        setTimeout(() => setFlashIds(new Set()), 1200);
    }

    function assignRows(uids, stepId) {
        if (readOnly || !uids.length) return;
        onUpdateBom?.('assign', { uids, stepId });
        setSelected(new Set());
        flash(uids);
        const s = stepId ? stepById.get(stepId) : null;
        onToast?.(
            s ? `已将 ${uids.length} 项物料指派到工序 ${s.number ?? s.id} ${s.name}` : `已将 ${uids.length} 项设为未分配`,
            'ok',
            true,
        );
    }

    function openStepPicker(anchorEl, uids, dir = 'down') {
        if (readOnly || !uids.length) return;
        const cur = uids.length === 1 ? rows.find((r) => r.uid === uids[0])?.stepId ?? '' : undefined;
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: 340,
            dir,
            placeholder: '搜索工序号或名称',
            value: cur,
            items: [
                {
                    v: '', g: '', main: '未分配', sub: '移出工序', q: '未分配',
                    av: <span className="rd2-mat-av" style={{ background: 'var(--rd-amber-50)', color: 'var(--rd-amber-700)' }}><Inbox size={14} /></span>,
                },
                ...steps.map((s) => ({
                    v: s.id,
                    g: '安装工序',
                    main: `${s.number ?? '—'} · ${s.name || s.id}`,
                    sub: `${s.responsible || '未设岗位'} · 已有 ${rows.filter((r) => r.stepId === s.id).length} 项物料`,
                    q: `${s.number ?? ''} ${s.name ?? ''} ${s.id}`,
                    av: <span className="rd2-mat-av rd2-mono" style={{ background: s.stage === 'offline' ? '#eaecf0' : 'var(--rd-ink)', color: s.stage === 'offline' ? '#475467' : '#fff', fontSize: 11, fontWeight: 700 }}>{s.number ?? '—'}</span>,
                })),
            ],
            onPick: (v) => assignRows(uids, v || null),
        });
    }

    function openAddTrialCombo(anchorEl) {
        if (readOnly || design.source !== 'trial') return;
        const items = (data?.materials ?? []).map((m) => {
            const inBom = rows.find((r) => r.materialId === Number(m.id));
            return {
                v: m.id,
                g: '物料主数据',
                main: m.name,
                sub: `${materialOptionLabel(m)}${inBom ? ` · 已在 BOM（${inBom.stepId ? `工序 ${stepById.get(inBom.stepId)?.number ?? ''}` : '未分配'}）` : ''}`,
                badge: <TrackBadge track={m.tracking_type ?? 'none'} />,
                q: `${m.code} ${m.name}`,
                av: <MatAvatar track={m.tracking_type ?? 'none'} />,
            };
        });
        setCombo({
            anchorRect: rectFromElement(anchorEl, true),
            width: 420,
            placeholder: '搜索要加入 BOM 的物料编码或名称…',
            items,
            onPick: (matId) => {
                const m = (data?.materials ?? []).find((x) => Number(x.id) === Number(matId));
                if (!m) return;
                const targetStep = scope !== 'all' && scope !== 'unassigned' ? scope : null;
                onUpdateBom?.('addTrial', { material: m, stepId: targetStep });
                onToast?.(`已添加「${m.name}」`, 'ok', true);
            },
        });
    }

    function openChangeMaterialCombo(anchorEl, row) {
        if (readOnly || row.source !== 'trial') return;
        const items = (data?.materials ?? []).map((m) => {
            const other = rows.find((r) => r.materialId === Number(m.id) && r.uid !== row.uid);
            return {
                v: m.id,
                g: '更换物料',
                main: m.name,
                sub: `${materialOptionLabel(m)}${other ? ` · 已在 BOM（${other.stepId ? `工序 ${stepById.get(other.stepId)?.number ?? ''}` : '未分配'}）` : ''}`,
                badge: <TrackBadge track={m.tracking_type ?? 'none'} />,
                q: `${m.code} ${m.name}`,
                av: <MatAvatar track={m.tracking_type ?? 'none'} />,
            };
        });
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: 420,
            placeholder: '搜索物料编码或名称…',
            value: row.materialId ?? '',
            items,
            onPick: (matId) => {
                const m = (data?.materials ?? []).find((x) => Number(x.id) === Number(matId));
                if (!m) return;
                onUpdateBom?.('changeMaterial', { uid: row.uid, material: m });
                onToast?.(`已更换为「${m.name}」`, 'ok', true);
            },
        });
    }

    function openIssueStepPicker(anchorEl, row) {
        if (readOnly || !row?.stepId || row.mode === 'supplier_provided') return;
        const catalogMap = new Map((data?.actions ?? []).map((a) => [a.id, a]));
        const candidates = validIssueSteps(design, row.stepId, catalogMap);
        const items = [
            {
                v: '__same__',
                g: '默认',
                main: '同安装工序领料（不提前领料）',
                sub: '发料单与绑码在同一工序',
                q: '默认 同安装工序 取消 清除',
            },
            ...candidates.map((s) => ({
                v: s.id,
                g: '可选前置领料工序',
                main: `工序 ${s.number ?? '—'} · ${s.name || s.id}`,
                sub: s.responsible ? `发料到 ${s.responsible}，安装工序再绑码` : '前序工序领料出库',
                q: `${s.number ?? ''} ${s.name ?? ''} ${s.id}`,
            })),
        ];
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: 340,
            placeholder: '选择提前领料工序…',
            items,
            onPick: (val) => {
                const nextIssueId = val === '__same__' ? null : val;
                onUpdateBom?.('setIssueStep', { uids: [row.uid], issueStepId: nextIssueId });
                if (nextIssueId) {
                    const src = stepById.get(nextIssueId);
                    onToast?.(`「${row.name}」已设为在工序 ${src?.number ?? nextIssueId} 提前领料`, 'ok', true);
                } else {
                    onToast?.(`「${row.name}」已恢复为同安装工序领料`, 'ok', true);
                }
            },
        });
    }

    function openRowMenu(anchorEl, row) {
        setMenu({
            anchorRect: rectFromElement(anchorEl, true),
            items: [
                ...(row.source === 'trial' ? [{
                    t: '复制此行', Icon: Copy,
                    onClick: () => { onUpdateBom?.('duplicate', { uid: row.uid }); onToast?.('已复制物料行'); },
                }] : []),
                {
                    t: row.issueStepId ? '修改提前领料工序…' : '设置提前领料工序…',
                    Icon: Workflow,
                    disabled: !row.stepId || row.mode === 'supplier_provided',
                    onClick: () => openIssueStepPicker(anchorEl, row),
                },
                { t: '设为未分配', Icon: Inbox, disabled: !row.stepId, onClick: () => assignRows([row.uid], null) },
                ...(row.source === 'trial' ? ['-', {
                    t: '删除', Icon: Trash2, danger: true,
                    onClick: () => {
                        onUpdateBom?.('delete', { uids: [row.uid] });
                        onToast?.('已删除物料行', 'ok', true);
                    },
                }] : []),
            ],
        });
    }

    function openBatchSupplyMenu(anchorEl) {
        setMenu({
            anchorRect: rectFromElement(anchorEl),
            dir: 'up',
            items: Object.entries(SUPPLY_MODE_SHORT).map(([mode, label]) => ({
                t: label,
                onClick: () => {
                    const uids = [...selected];
                    onUpdateBom?.('batchSupply', { uids, mode });
                    setSelected(new Set());
                    onToast?.(`已将 ${uids.length} 项设为「${label}」`, 'ok', true);
                },
            })),
        });
    }

    const railItem = (key, iconEl, name, count, countCls = '') => {
        const droppable = !readOnly && key !== 'all';
        return (
            <button
                key={key}
                type="button"
                className={`rd2-rail-item ${scope === key ? 'on' : ''} ${dropTarget === key ? 'drop' : ''}`}
                onClick={() => { onScopeChange?.(key); setSelected(new Set()); }}
                onDragOver={droppable ? (e) => { e.preventDefault(); if (dropTarget !== key) setDropTarget(key); } : undefined}
                onDragLeave={droppable ? () => { if (dropTarget === key) setDropTarget(null); } : undefined}
                onDrop={droppable ? (e) => {
                    e.preventDefault();
                    setDropTarget(null);
                    try {
                        const uids = JSON.parse(e.dataTransfer.getData('text/plain') || '[]');
                        if (uids.length) assignRows(uids, key === 'unassigned' ? null : key);
                    } catch { /* ignore */ }
                } : undefined}
            >
                {iconEl}
                <span className="nm">{name}</span>
                <span className={`rd2-count ${countCls}`}>{count}</span>
            </button>
        );
    };

    const showImportTemplate = !readOnly && design.source === 'trial' && (data?.template_bom?.length ?? 0) > 0 && rows.length === 0;

    return (
        <div className="rd2-bom">
            {/* Left Rail */}
            <aside className="rd2-rail" aria-label="按工序筛选 BOM">
                <div className="rd2-rail-h">
                    <h2>BOM 物料分配</h2>
                    <div className="rd2-muted" style={{ fontSize: 12, marginTop: 2 }}>
                        {total} 项 · {design.source === 'erp' ? 'ERP 已发布 BOM' : '试制 BOM'}
                    </div>
                    <div className="rd2-progress">
                        <div className="bar"><i style={{ width: `${pct}%` }} /></div>
                        <div className="txt">
                            <span>已分配 {total - unassignedCount} / {total}</span>
                            <b style={{ color: unassignedCount ? 'var(--rd-amber-700)' : 'var(--rd-green)' }}>{pct}%</b>
                        </div>
                    </div>
                </div>
                <div className="rd2-rail-list">
                    {railItem('all', <Box size={14} />, '全部物料', total)}
                    {railItem('unassigned', <Inbox size={14} />, '未分配工序', unassignedCount, unassignedCount ? 'warn' : '')}
                    <div className="rd2-rail-sec">按安装工序 · 可拖拽物料到此</div>
                    {steps.map((s) => railItem(
                        s.id,
                        <span className="no">{s.number ?? '—'}</span>,
                        s.name || s.id,
                        rows.filter((r) => r.stepId === s.id).length,
                    ))}
                </div>
                <div className="rd2-rail-tip">
                    <Info size={14} style={{ flex: 'none', marginTop: 1 }} />
                    <span>勾选多行后拖到左侧工序，或用底部批量栏一次指派。</span>
                </div>
            </aside>

            {/* Right Main */}
            <div className="rd2-bom-main">
                <div className="rd2-bom-top">
                    <div className="r1">
                        <h2>{scopeTitle}</h2>
                        <span className="rd2-count">{filtered.length}</span>
                        <span className="rd2-grow" />
                        {showImportTemplate && (
                            <button type="button" className="rd2-btn rd2-btn-soft rd2-btn-sm" onClick={onImportTemplate}>
                                <Download size={14} />从模板 BOM 导入明细
                            </button>
                        )}
                        {!readOnly && rows.length > 0 && (
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-sm" onClick={onAutoClassify}>
                                <Sparkles size={14} />按物料属性一键归类
                            </button>
                        )}
                        {!readOnly && rows.length > 0 && data?.template?.id && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-ghost rd2-btn-sm"
                                disabled={dirty || !onSyncTemplate}
                                title={dirty ? '请先保存草稿后再同步到模板 BOM' : !onSyncTemplate ? '请等待草稿刷新或解决版本冲突' : undefined}
                                onClick={onSyncTemplate}
                            >
                                <Copy size={14} />同步到模板 BOM
                            </button>
                        )}
                        {!readOnly && design.source === 'trial' && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-outline rd2-btn-sm"
                                disabled={rows.length >= 500}
                                onClick={(e) => openAddTrialCombo(e.currentTarget)}
                            >
                                <Plus size={14} />添加物料
                            </button>
                        )}
                    </div>
                    <div className="r2">
                        <div className="rd2-input-wrap" style={{ width: 300 }}>
                            <Search size={14} className="rd2-search-ic" />
                            <input
                                ref={effectiveSearchRef}
                                className="rd2-input"
                                placeholder="搜索编码、名称或版本"
                                value={searchQuery}
                                onChange={(e) => onSearchChange?.(e.target.value)}
                            />
                            <span className="rd2-kbd">/</span>
                        </div>
                        <div className="rd2-divider-v" />
                        {[['all', '全部'], ['serial', '序列号 SN'], ['batch', '批次'], ['none', '一般件']].map(([k, label]) => (
                            <button key={k} type="button" className={`rd2-chip ${trackFilter === k ? 'on' : ''}`} onClick={() => setTrackFilter(k)}>
                                {label}<span className="rd2-count">{trackCount(k)}</span>
                            </button>
                        ))}
                        <span className="rd2-grow" />
                        <select
                            className="rd2-select rd2-input-sm"
                            style={{ width: 168 }}
                            aria-label="筛选供料方式"
                            value={supplyFilter}
                            onChange={(e) => setSupplyFilter(e.target.value)}
                        >
                            <option value="all">全部供料方式</option>
                            {Object.entries(SUPPLY_MODE_SHORT).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </select>
                    </div>
                </div>

                <div className="rd2-table-wrap">
                    {filtered.length === 0 ? (
                        <div className="rd2-empty-state">
                            <div className="ic"><Search size={20} /></div>
                            <b style={{ color: 'var(--rd-ink)' }}>
                                {rows.length === 0 ? (design.source === 'erp' ? '此产品版本暂无 ERP BOM 快照' : '尚未添加试制 BOM 物料') : '没有匹配的物料'}
                            </b>
                            <div style={{ marginTop: 4 }}>
                                {rows.length === 0
                                    ? (design.source === 'trial' ? '点击右上角「添加物料」或从模板 BOM 导入' : '从 ERP 同步 BOM 快照后即可在此分配安装工序')
                                    : '试试更换关键词或清除筛选'}
                            </div>
                            {rows.length > 0 && (
                                <button
                                    type="button"
                                    className="rd2-btn rd2-btn-outline rd2-btn-sm"
                                    style={{ marginTop: 12 }}
                                    onClick={() => { onSearchChange?.(''); setTrackFilter('all'); setSupplyFilter('all'); onScopeChange?.('all'); }}
                                >
                                    清除全部筛选
                                </button>
                            )}
                        </div>
                    ) : (
                        <table className="rd2-dtable" aria-label="BOM 物料分配表">
                            <thead>
                                <tr>
                                    <th style={{ width: 34 }}>
                                        {!readOnly && (
                                            <button
                                                type="button"
                                                aria-label="全选当前列表"
                                                className={`rd2-ck ${allSel ? 'on' : someSel ? 'mid' : ''}`}
                                                onClick={() => {
                                                    setSelected((prev) => {
                                                        const next = new Set(prev);
                                                        filtered.forEach((r) => (allSel ? next.delete(r.uid) : next.add(r.uid)));
                                                        return next;
                                                    });
                                                }}
                                            >
                                                {allSel && <Check size={11} />}
                                            </button>
                                        )}
                                    </th>
                                    <th style={{ width: 18 }} />
                                    <th>物料</th>
                                    <th>追溯采集</th>
                                    <th style={{ width: 82 }}>版本</th>
                                    <th style={{ textAlign: 'right', width: 112 }}>单台用量</th>
                                    <th style={{ width: 172 }}>供料与绑定方式</th>
                                    <th style={{ width: 72 }}>产线签收</th>
                                    <th style={{ width: 230 }}>安装工序</th>
                                    <th style={{ width: 38 }} />
                                </tr>
                            </thead>
                            <tbody>
                                {filtered.map((b) => {
                                    const step = b.stepId ? stepById.get(b.stepId) : null;
                                    const isSel = selected.has(b.uid);
                                    const badDecimals = b.source === 'trial' && /\.\d{3}\d*[1-9]/.test(String(b.qty));
                                    return (
                                        <tr
                                            key={b.uid}
                                            className={`${isSel ? 'sel' : ''} ${flashIds.has(b.uid) ? 'flash' : ''}`}
                                            draggable={!readOnly}
                                            onDragStart={(e) => {
                                                const ids = selected.has(b.uid) ? [...selected] : [b.uid];
                                                e.dataTransfer.setData('text/plain', JSON.stringify(ids));
                                                e.dataTransfer.effectAllowed = 'move';
                                            }}
                                        >
                                            <td>
                                                {!readOnly && (
                                                    <button
                                                        type="button"
                                                        aria-label={`选择 ${b.name}`}
                                                        className={`rd2-ck ${isSel ? 'on' : ''}`}
                                                        onClick={() => {
                                                            setSelected((prev) => {
                                                                const next = new Set(prev);
                                                                if (next.has(b.uid)) next.delete(b.uid);
                                                                else next.add(b.uid);
                                                                return next;
                                                            });
                                                        }}
                                                    >
                                                        {isSel && <Check size={11} />}
                                                    </button>
                                                )}
                                            </td>
                                            <td>{!readOnly && <span className="rd2-drag-h" title="拖动到左侧工序指派"><GripVertical size={14} /></span>}</td>
                                            <td>
                                                <div
                                                    className={`rd2-mat-cell ${b.source === 'trial' && !readOnly ? 'clickable' : ''}`}
                                                    title={b.source === 'trial' && !readOnly ? '点击更换物料' : undefined}
                                                    onClick={(e) => {
                                                        if (b.source === 'trial' && !readOnly) openChangeMaterialCombo(e.currentTarget, b);
                                                    }}
                                                >
                                                    <MatAvatar track={b.trackingType} />
                                                    <div className="t">
                                                        <b>
                                                            <HighlightText text={b.name} query={searchQuery} />
                                                            {b.inactive && <span className="rd2-badge rd2-b-red" style={{ marginLeft: 6 }}>已停用</span>}
                                                        </b>
                                                        <span>
                                                            <HighlightText text={b.code || '—'} query={searchQuery} />
                                                            {b.preset && ` · 模板预设：${SUPPLY_MODE_SHORT[b.preset] ?? b.preset}`}
                                                        </span>
                                                    </div>
                                                    {b.manufactured && <span className="rd2-badge rd2-b-teal">自制半成品</span>}
                                                </div>
                                            </td>
                                            <td>
                                                <CaptureModeSelect row={b} readOnly={readOnly} onUpdateBom={onUpdateBom} />
                                            </td>
                                            <td>
                                                {b.source === 'trial' ? (
                                                    <input
                                                        className="rd2-input rd2-input-sm rd2-input-ghost rd2-mono"
                                                        style={{ width: 64 }}
                                                        disabled={readOnly}
                                                        maxLength={80}
                                                        aria-label={`${b.name} 物料版本`}
                                                        placeholder="—"
                                                        value={b.revision}
                                                        onChange={(e) => onUpdateBom?.('patch', { uid: b.uid, changes: { revision: e.target.value } })}
                                                    />
                                                ) : (
                                                    <span className="rd2-mono rd2-muted">{b.revision || '—'}</span>
                                                )}
                                            </td>
                                            <td style={{ textAlign: 'right' }}>
                                                {b.source === 'trial' ? (
                                                    <div className="rd2-stack" style={{ gap: 2, alignItems: 'flex-end' }}>
                                                        <input
                                                            className="rd2-input rd2-input-sm rd2-qty"
                                                            disabled={readOnly}
                                                            inputMode="decimal"
                                                            aria-label={`${b.name} 单台用量`}
                                                            value={b.qty}
                                                            onChange={(e) => onUpdateBom?.('patch', { uid: b.uid, changes: { qty: e.target.value } })}
                                                        />
                                                        {b.mode === 'supplier_provided' && (
                                                            <input
                                                                className="rd2-input rd2-input-sm rd2-qty"
                                                                disabled={readOnly}
                                                                inputMode="decimal"
                                                                placeholder="随件量"
                                                                title="供应商随件用量"
                                                                value={b.supplierQty}
                                                                onChange={(e) => onUpdateBom?.('patch', { uid: b.uid, changes: { supplier_qty: e.target.value } })}
                                                            />
                                                        )}
                                                        {badDecimals && <span style={{ fontSize: 10.5, color: 'var(--rd-amber-700)' }}>最多 3 位小数</span>}
                                                    </div>
                                                ) : (
                                                    <span className="rd2-mono">{b.qty}</span>
                                                )}
                                            </td>
                                            <td>
                                                <select
                                                    className="rd2-select rd2-input-sm"
                                                    style={{ width: 156 }}
                                                    disabled={readOnly}
                                                    aria-label={`${b.name} 供料与绑定方式`}
                                                    value={b.mode}
                                                    onChange={(e) => {
                                                        const nextMode = e.target.value;
                                                        onUpdateBom?.('patch', {
                                                            uid: b.uid,
                                                            changes: nextMode === 'supplier_provided'
                                                                ? { supply_mode: nextMode, requires_line_sign: undefined, ...(b.source === 'trial' ? { qty: b.qty || '0', supplier_qty: b.supplierQty || '1' } : {}) }
                                                                : { supply_mode: nextMode, supplier_qty: undefined },
                                                        });
                                                    }}
                                                >
                                                    {Object.entries(SUPPLY_MODE_SHORT).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                                </select>
                                            </td>
                                            <td>
                                                <LineSignSwitch row={b} readOnly={readOnly} onUpdateBom={onUpdateBom} />
                                            </td>
                                            <td>
                                                <button
                                                    type="button"
                                                    disabled={readOnly}
                                                    className={`rd2-pill-select ${step ? '' : 'empty'}`}
                                                    onClick={(e) => openStepPicker(e.currentTarget, [b.uid])}
                                                >
                                                    {step ? (
                                                        <>
                                                            <span className="no">{step.number ?? '—'}</span>
                                                            <span className="nm">{step.name || step.id}</span>
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Inbox size={12} />
                                                            <span className="nm">未分配 · 选择工序</span>
                                                        </>
                                                    )}
                                                    <span className="chev"><ChevronDown size={12} /></span>
                                                </button>
                                                {b.issueStepId && b.issueStepId !== b.stepId && (
                                                    <div style={{ marginTop: 4 }}>
                                                        <button
                                                            type="button"
                                                            disabled={readOnly}
                                                            className="rd2-badge rd2-b-amber"
                                                            style={{ border: 0, cursor: readOnly ? 'default' : 'pointer' }}
                                                            onClick={(e) => openIssueStepPicker(e.currentTarget, b)}
                                                        >
                                                            ↳ 提前领料：{stepById.get(b.issueStepId)?.number ?? '—'} {stepById.get(b.issueStepId)?.name || b.issueStepId}
                                                        </button>
                                                    </div>
                                                )}
                                            </td>
                                            <td>
                                                {!readOnly && (
                                                    <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" aria-label={`更多操作 ${b.name}`}
                                                        onClick={(e) => openRowMenu(e.currentTarget, b)}>
                                                        <MoreHorizontal size={14} />
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    )}
                </div>

                {/* Floating Dark Batch Bar */}
                {!readOnly && (
                    <div className={`rd2-batchbar ${selected.size > 0 ? 'on' : ''}`}>
                        <span className="sel-n">已选 {selected.size} 项</span>
                        <button type="button" className="rd2-btn rd2-btn-sm primary" onClick={(e) => openStepPicker(e.currentTarget, [...selected], 'up')}>
                            <Workflow size={14} />指派工序
                        </button>
                        <button type="button" className="rd2-btn rd2-btn-sm" onClick={(e) => openBatchSupplyMenu(e.currentTarget)}>
                            <ScanLine size={14} />供料方式
                        </button>
                        <button type="button" className="rd2-btn rd2-btn-sm" disabled={!signRows.some((r) => !r.sign)} onClick={() => batchSign(true)}>
                            <Users size={14} />开启签收
                        </button>
                        <button type="button" className="rd2-btn rd2-btn-sm" disabled={!signRows.some((r) => r.sign)} onClick={() => batchSign(false)}>
                            关闭签收
                        </button>
                        {design.source === 'trial' && (
                            <button type="button" className="rd2-btn rd2-btn-sm" style={{ color: '#fda29b' }} onClick={() => {
                                const uids = [...selected];
                                onUpdateBom?.('delete', { uids });
                                setSelected(new Set());
                                onToast?.(`已删除 ${uids.length} 项物料`, 'ok', true);
                            }}>
                                <Trash2 size={14} />删除
                            </button>
                        )}
                        <button type="button" className="rd2-btn rd2-btn-sm rd2-btn-icon" title="取消选择（Esc）" onClick={() => setSelected(new Set())}>
                            <X size={14} />
                        </button>
                    </div>
                )}
            </div>

            {combo && (
                <SearchableCombo
                    anchorRect={combo.anchorRect}
                    width={combo.width}
                    dir={combo.dir}
                    placeholder={combo.placeholder}
                    value={combo.value}
                    items={combo.items}
                    onPick={combo.onPick}
                    onClose={() => setCombo(null)}
                />
            )}
            {menu && <ContextMenu anchorRect={menu.anchorRect} dir={menu.dir} items={menu.items} onClose={() => setMenu(null)} />}
        </div>
    );
}
