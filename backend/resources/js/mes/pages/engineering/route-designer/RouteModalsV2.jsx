import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    AlertCircle, AlertTriangle, Check, CheckCircle2, ChevronRight, ChevronUp, ClipboardCheck,
    Eye, GripVertical, Inbox, Info, LayoutGrid, Lock, Package, Plus, RotateCcw, Search,
    Send, ShieldCheck, SlidersHorizontal, Trash2, User, Workflow, Zap,
} from 'lucide-react';
import { newOperationId } from '../../../lib/api.js';
import { verdictFor } from '../../terminal/inspectionState.js';
import { HighlightText, ModalCloseButton, RouteModal } from './RoutePopovers.jsx';
import {
    ACTION_CATALOG, ACTION_GROUPS, TRACKING_META, canAddAction, resolveActionKind, resolvedBomRows,
} from './routeCatalog.js';

/* ---------- 1. Categorized Action Picker Modal ---------- */
export function ActionPickerModal({ open, step, design, actions = [], onPick, onClose }) {
    const [q, setQ] = useState('');
    const [group, setGroup] = useState('all');
    const searchRef = useRef(null);

    useEffect(() => {
        if (open) {
            setQ('');
            setGroup('all');
            setTimeout(() => searchRef.current?.focus(), 20);
        }
    }, [open]);

    if (!open || !step) return null;
    const ql = q.trim().toLowerCase();
    const groups = Object.entries(ACTION_GROUPS).filter(([k]) => group === 'all' || group === k);

    return (
        <RouteModal open={open} onClose={onClose}>
            <div className="rd2-modal-h">
                <div className="rd2-grow">
                    <h3>添加作业动作</h3>
                    <p>按用途选择，每张卡片说明了工人在工位上会做什么</p>
                </div>
                <div className="rd2-input-wrap" style={{ width: 250 }}>
                    <Search size={14} className="rd2-search-ic" />
                    <input
                        ref={searchRef}
                        className="rd2-input"
                        placeholder="搜索动作，如 扫码、测试"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                    />
                </div>
                <ModalCloseButton onClose={onClose} />
            </div>
            <div className="rd2-picker">
                <nav className="rd2-picker-nav">
                    {[['all', '全部动作', null], ...Object.entries(ACTION_GROUPS).map(([k, g]) => [k, g.name, g.sw])].map(([k, label, sw]) => {
                        const count = k === 'all'
                            ? Object.keys(ACTION_CATALOG).length
                            : Object.values(ACTION_CATALOG).filter((a) => a.g === k).length;
                        return (
                            <button key={k} type="button" className={group === k ? 'on' : ''} onClick={() => setGroup(k)}>
                                {sw ? <span className="sw" style={{ background: sw }} /> : <LayoutGrid size={14} />}
                                <span>{label}</span>
                                <span className="rd2-count" style={{ marginLeft: 'auto' }}>{count}</span>
                            </button>
                        );
                    })}
                    <div style={{ margin: '16px 4px 0', padding: 10, borderRadius: 10, background: '#fff', border: '1px solid var(--rd-line)', fontSize: 11.5, color: 'var(--rd-ink-3)' }}>
                        <Info size={12} style={{ display: 'inline', verticalAlign: '-2px', marginRight: 4 }} />
                        已自动选用各类型的最新版本，可在动作卡片「更多」中切换底层版本号。
                    </div>
                </nav>
                <div className="rd2-picker-main">
                    {groups.map(([gk, g]) => {
                        const list = Object.entries(ACTION_CATALOG).filter(([, a]) =>
                            a.g === gk && (!ql || `${a.name} ${a.desc} ${a.worker}`.toLowerCase().includes(ql)),
                        );
                        if (!list.length) return null;
                        return (
                            <div key={gk} className="rd2-pk-group">
                                <h5>
                                    <span className="sw" style={{ width: 8, height: 8, borderRadius: 3, background: g.sw, display: 'inline-block' }} />
                                    {g.name}
                                    <span className="rd2-faint" style={{ fontWeight: 500 }}>· {g.desc}</span>
                                </h5>
                                <div className="rd2-pk-grid">
                                    {list.map(([kind, meta]) => {
                                        const why = canAddAction(kind, step, design, actions);
                                        const Icon = meta.Icon;
                                        return (
                                            <button
                                                key={kind}
                                                type="button"
                                                className="rd2-pk"
                                                disabled={Boolean(why)}
                                                title={why || undefined}
                                                onClick={() => onPick?.(kind)}
                                            >
                                                <span className={`rd2-ac-ic ${g.color}`} style={{ width: 36, height: 36, borderRadius: 10 }}>
                                                    <Icon size={18} />
                                                </span>
                                                <div className="rd2-grow">
                                                    <b><HighlightText text={meta.name} query={q} /></b>
                                                    <p><HighlightText text={meta.desc} query={q} /></p>
                                                    <div className="w">
                                                        <User size={12} style={{ marginTop: 2, color: 'var(--rd-ink-4)', flex: 'none' }} />
                                                        <span><strong style={{ fontWeight: 600 }}>工位：</strong>{meta.worker}</span>
                                                    </div>
                                                    {why ? (
                                                        <div className="rule why-l"><Lock size={12} />{why}</div>
                                                    ) : (
                                                        <div className="rule"><ShieldCheck size={12} />{meta.rule}</div>
                                                    )}
                                                </div>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
        </RouteModal>
    );
}

/* ---------- 2. Full-Screen Inspection Sheet Editor Modal ---------- */
const cleanOpt = (obj, key, val) => {
    const t = typeof val === 'string' ? val.trim() : val;
    if (t === '' || t == null) {
        const next = { ...obj };
        delete next[key];
        return next;
    }
    return { ...obj, [key]: val };
};

const cleanFlag = (obj, key, val, def = false) => {
    if (Boolean(val) === def) {
        const next = { ...obj };
        delete next[key];
        return next;
    }
    return { ...obj, [key]: val };
};

// Invalid and incomplete keystrokes never enter the route or its undo history.
export function IntegerDraftInput({ value, min, max, onChange, ...props }) {
    const [draft, setDraft] = useState(null);
    const invalid = draft !== null && draft !== '';
    return <input {...props} type="number" min={min} max={max} step={1} value={draft ?? value ?? ''}
        aria-invalid={invalid || undefined} title={invalid ? `请输入 ${min} 至 ${max} 之间的整数` : props.title}
        onBlur={(event) => {
            setDraft(null);
            props.onBlur?.(event);
        }}
        onChange={(event) => {
            const { value: raw, valueAsNumber: number } = event.target;
            if (raw === '' || !Number.isInteger(number) || number < min || number > max) {
                setDraft(raw);
                return;
            }
            setDraft(null);
            onChange(number);
        }} />;
}

function commitOptions(item) {
    if (item.optionsText == null) return item;
    const { optionsText, ...rest } = item;
    const options = optionsText.split(/[、,，]/).map((option) => option.trim()).filter(Boolean);
    const accepted = (item.ok_values ?? []).filter((value) => options.includes(value));
    return { ...rest, options, ok_values: accepted.length ? accepted : options.slice(0, 1) };
}

export function InspectionSheetModal({
    open,
    step,
    initialValue,
    readOnly = false,
    crafts = [],
    presets = [],
    onSave,
    onClose,
}) {
    const [sheet, setSheet] = useState(() => structuredClone(initialValue ?? {}));
    const [hi, setHi] = useState(0);
    const [expandedRow, setExpandedRow] = useState(null);
    const [showPreview, setShowPreview] = useState(false);
    const [pendingPreset, setPendingPreset] = useState(null);
    const [dragIdx, setDragIdx] = useState(null);
    const [overIdx, setOverIdx] = useState(null);

    useEffect(() => {
        if (open) {
            setSheet(structuredClone(initialValue ?? { title: '过程检验表', items: [], sign_policy: 'both' }));
            setHi(0);
            setExpandedRow(null);
            setPendingPreset(null);
        }
    }, [open, initialValue]);

    if (!open || !step) return null;
    const items = sheet.items ?? [];

    const patch = (changes) => setSheet((curr) => ({ ...curr, ...changes }));
    const setItem = (idx, nextItem) => patch({ items: items.map((it, i) => (i === idx ? nextItem : it)) });
    const updateItem = (idx, changes) => setItem(idx, { ...items[idx], ...changes });

    function addItem(type) {
        const base = {
            id: 'item_' + newOperationId().replaceAll('-', ''),
            label: type === 'numeric' ? '新数值检验项' : type === 'enum' ? '新选项检验项' : type === 'text' ? '新文本记录项' : '新检验项',
            type,
            required: true,
            photo_policy: 'none',
            ...(type === 'numeric' ? { precision: 6 } : {}),
            ...(type === 'enum' ? { options: ['选项 A', '选项 B'], ok_values: ['选项 A'] } : {}),
        };
        patch({ items: [...items, base] });
        setHi(items.length);
    }

    function moveItem(from, to) {
        if (to < 0 || to >= items.length || from === to) return;
        const next = [...items];
        const [moved] = next.splice(from, 1);
        next.splice(to, 0, moved);
        patch({ items: next });
        setHi(to);
    }

    function applyPreset(preset) {
        if (!preset || readOnly) return;
        if (items.length > 0) setPendingPreset(preset);
        else setSheet(structuredClone(preset.parameters ?? {}));
    }

    const photoLabels = { none: '不拍', optional: '可选', required_on_ng: 'NG 时拍', required: '必须拍' };

    return (
        <RouteModal open={open} size="insp" onClose={onClose}>
            <div className="rd2-modal-h">
                <span className="rd2-ac-ic amber"><ClipboardCheck size={16} /></span>
                <div className="rd2-grow">
                    <input
                        className="rd2-input rd2-input-ghost"
                        style={{ height: 32, fontSize: 16, fontWeight: 700, padding: '0 6px', marginLeft: -6, maxWidth: 440 }}
                        disabled={readOnly}
                        value={sheet.title ?? ''}
                        placeholder="过程检验表标题"
                        onChange={(e) => patch({ title: e.target.value })}
                    />
                    <p>工序 {step.number ?? '—'} · {step.name || step.id} · 拖动行首手柄可调整顺序</p>
                </div>
                {!readOnly && presets.length > 0 && (
                    <select
                        className="rd2-select rd2-input-sm"
                        style={{ width: 200 }}
                        aria-label="载入巡检样板"
                        value=""
                        onChange={(e) => {
                            const found = presets.find((p) => p.id === e.target.value);
                            if (found) applyPreset(found);
                        }}
                    >
                        <option value="">载入巡检样板…</option>
                        {presets.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                    </select>
                )}
                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-sm" onClick={() => setShowPreview((v) => !v)}>
                    <Eye size={14} />{showPreview ? '隐藏预览' : '工位预览'}
                </button>
                <button type="button" className="rd2-btn rd2-btn-outline" onClick={onClose}>
                    {readOnly ? '关闭' : '放弃修改'}
                </button>
                {!readOnly && (
                    <button type="button" className="rd2-btn rd2-btn-primary" onClick={() => {
                        onSave?.({ ...sheet, items: items.map(commitOptions) });
                        onClose?.();
                    }}>
                        <Check size={15} />完成
                    </button>
                )}
            </div>

            <div className="rd2-modal-b" style={{ padding: '18px 20px', background: 'var(--rd-surface-2)' }}>
                {pendingPreset && (
                    <div className="rd2-callout warn">
                        <AlertTriangle size={16} />
                        <div className="rd2-grow">确认用样板「<b>{pendingPreset.name}</b>」覆盖当前检验项与签认策略？</div>
                        <button type="button" className="rd2-btn rd2-btn-outline rd2-btn-xs" onClick={() => setPendingPreset(null)}>取消</button>
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-danger rd2-btn-xs"
                            onClick={() => {
                                setSheet(structuredClone(pendingPreset.parameters ?? {}));
                                setPendingPreset(null);
                            }}
                        >确认覆盖</button>
                    </div>
                )}

                <div className="rd2-section-h">
                    <h4>检验项目</h4>
                    <span className="rd2-faint" style={{ fontSize: 11.5 }}>{items.length} 项</span>
                    <span className="rd2-grow" />
                    {!readOnly && (
                        <>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={items.length >= 100} onClick={() => addItem('numeric')}>
                                <Plus size={12} />数值项
                            </button>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={items.length >= 100} onClick={() => addItem('boolean')}>
                                <Plus size={12} />合格判定
                            </button>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={items.length >= 100} onClick={() => addItem('enum')}>
                                <Plus size={12} />选项
                            </button>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={items.length >= 100} onClick={() => addItem('text')}>
                                <Plus size={12} />文本
                            </button>
                        </>
                    )}
                </div>

                <table className="rd2-itable">
                    <thead>
                        <tr>
                            <th style={{ width: 48 }}>#</th>
                            <th>检验项名称</th>
                            <th style={{ width: 116 }}>类型</th>
                            <th style={{ width: 270 }}>判定标准</th>
                            <th style={{ width: 108 }}>拍照</th>
                            <th style={{ width: 52 }}>专检</th>
                            <th style={{ width: 88 }} />
                        </tr>
                    </thead>
                    <tbody>
                        {items.map((it, idx) => {
                            const isExpanded = expandedRow === it.id;
                            return (
                                <React.Fragment key={it.id ?? idx}>
                                    <tr
                                        className={`${idx === hi ? 'hi' : ''} ${dragIdx === idx ? 'rd2-sorting' : ''} ${overIdx === idx ? 'rd2-sort-over' : ''}`}
                                        draggable={!readOnly}
                                        onDragStart={() => setDragIdx(idx)}
                                        onDragOver={(e) => { e.preventDefault(); if (overIdx !== idx) setOverIdx(idx); }}
                                        onDrop={(e) => {
                                            e.preventDefault();
                                            if (dragIdx != null && dragIdx !== idx) moveItem(dragIdx, idx);
                                            setDragIdx(null);
                                            setOverIdx(null);
                                        }}
                                        onDragEnd={() => { setDragIdx(null); setOverIdx(null); }}
                                        onClick={() => setHi(idx)}
                                    >
                                        <td className="rd2-mono rd2-faint" style={{ whiteSpace: 'nowrap' }}>
                                            {!readOnly && <span className="rd2-sort-handle" title="拖动排序"><GripVertical size={13} /></span>}
                                            {idx + 1}
                                        </td>
                                        <td>
                                            <input
                                                className="rd2-input rd2-input-sm"
                                                disabled={readOnly}
                                                value={it.label ?? ''}
                                                placeholder="输入检验项名称"
                                                onChange={(e) => updateItem(idx, { label: e.target.value })}
                                            />
                                        </td>
                                        <td>
                                            <select
                                                className="rd2-select rd2-input-sm"
                                                disabled={readOnly}
                                                value={it.type ?? 'boolean'}
                                                onChange={(e) => {
                                                    const nextType = e.target.value;
                                                    const { min, max, min_inclusive, max_inclusive, nominal, tolerance, precision, unit, options, ok_values, optionsText, ...base } = it;
                                                    setItem(idx, {
                                                        ...base,
                                                        type: nextType,
                                                        ...(nextType === 'numeric' ? { precision: 6 } : {}),
                                                        ...(nextType === 'enum' ? { options: ['选项 A', '选项 B'], ok_values: ['选项 A'] } : {}),
                                                    });
                                                }}
                                            >
                                                <option value="numeric">数值</option>
                                                <option value="boolean">合格判定</option>
                                                <option value="enum">选项</option>
                                                <option value="text">文本</option>
                                            </select>
                                        </td>
                                        <td>
                                            {it.type === 'numeric' ? (
                                                <div className="rd2-std" style={{ flexWrap: 'wrap' }}>
                                                    <input
                                                        className="rd2-input rd2-input-sm rd2-mono"
                                                        style={{ width: 64 }}
                                                        disabled={readOnly}
                                                        placeholder="下限"
                                                        value={it.min ?? ''}
                                                        onChange={(e) => setItem(idx, cleanOpt(it, 'min', e.target.value))}
                                                    />
                                                    <span className="rd2-faint">~</span>
                                                    <input
                                                        className="rd2-input rd2-input-sm rd2-mono"
                                                        style={{ width: 64 }}
                                                        disabled={readOnly}
                                                        placeholder="上限"
                                                        value={it.max ?? ''}
                                                        onChange={(e) => setItem(idx, cleanOpt(it, 'max', e.target.value))}
                                                    />
                                                    <input
                                                        className="rd2-input rd2-input-sm"
                                                        style={{ width: 64 }}
                                                        disabled={readOnly}
                                                        placeholder="单位"
                                                        value={it.unit ?? ''}
                                                        onChange={(e) => setItem(idx, cleanOpt(it, 'unit', e.target.value))}
                                                    />
                                                    {verdictFor({ ...it, precision: 6 }, it.nominal) === 'ng' && (
                                                        <span role="alert" style={{ color: 'var(--rd-red)', width: '100%' }}>
                                                            标称值超出允许范围，请检查上下限及是否包含边界。
                                                        </span>
                                                    )}
                                                </div>
                                            ) : it.type === 'enum' ? (
                                                <input
                                                    className="rd2-input rd2-input-sm"
                                                    disabled={readOnly}
                                                    placeholder="选项用、分隔，首项默认合格"
                                                    aria-label={`检验项 ${idx + 1} 枚举选项`}
                                                    value={it.optionsText ?? (it.options ?? []).join('、')}
                                                    onChange={(e) => updateItem(idx, { optionsText: e.target.value })}
                                                    onBlur={() => { if (it.optionsText != null) setItem(idx, commitOptions(it)); }}
                                                />
                                            ) : it.type === 'text' ? (
                                                <span className="rd2-faint" style={{ fontSize: 12 }}>仅记录，不判定</span>
                                            ) : (
                                                <span className="rd2-faint" style={{ fontSize: 12 }}>工人点选 合格 / 不合格</span>
                                            )}
                                        </td>
                                        <td>
                                            <select
                                                className="rd2-select rd2-input-sm"
                                                disabled={readOnly}
                                                value={it.photo_policy ?? 'none'}
                                                onChange={(e) => updateItem(idx, { photo_policy: e.target.value })}
                                            >
                                                <option value="none">不拍</option>
                                                <option value="optional">可选</option>
                                                <option value="required_on_ng">NG 时拍</option>
                                                <option value="required">必须拍</option>
                                            </select>
                                        </td>
                                        <td>
                                            <button
                                                type="button"
                                                className={`rd2-switch sm ${it.ipqc_verify ? 'on' : ''}`}
                                                disabled={readOnly}
                                                aria-label={`检验项 ${idx + 1} IPQC专检`}
                                                title={readOnly ? '检验表只读，无法修改专检设置' : '切换专检设置'}
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    setItem(idx, cleanFlag(it, 'ipqc_verify', !it.ipqc_verify, false));
                                                }}
                                            />
                                        </td>
                                        <td>
                                            <div className="rd2-row" style={{ gap: 0 }}>
                                                <button
                                                    type="button"
                                                    className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs"
                                                    title="更多设置（公差 / 标准 / 合格值）"
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        setExpandedRow(isExpanded ? null : it.id);
                                                    }}
                                                >
                                                    <SlidersHorizontal size={13} />
                                                </button>
                                                {!readOnly && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs"
                                                            disabled={idx === 0}
                                                            title={idx === 0 ? '已是首个检验项，无法上移' : '上移'}
                                                            aria-label={`上移检验项 ${idx + 1}`}
                                                            onClick={(e) => { e.stopPropagation(); moveItem(idx, idx - 1); }}
                                                        >
                                                            <ChevronUp size={13} />
                                                        </button>
                                                        <button
                                                            type="button"
                                                            className="rd2-btn rd2-btn-danger-ghost rd2-btn-icon rd2-btn-xs"
                                                            title="删除"
                                                            onClick={(e) => {
                                                                e.stopPropagation();
                                                                patch({ items: items.filter((_, i) => i !== idx) });
                                                            }}
                                                        >
                                                            <Trash2 size={13} />
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                    {isExpanded && (
                                        <tr>
                                            <td colSpan={7} style={{ background: 'var(--rd-surface-2)', padding: 12 }}>
                                                <div className="rd2-stack" style={{ gap: 10 }}>
                                                    {it.type === 'numeric' && (
                                                        <div className="rd2-grid-3">
                                                            <div className="rd2-field">
                                                                <label>标称值（可选）</label>
                                                                <input className="rd2-input rd2-input-sm rd2-mono" disabled={readOnly} value={it.nominal ?? ''}
                                                                    onChange={(e) => setItem(idx, cleanOpt(it, 'nominal', e.target.value))} />
                                                            </div>
                                                            <div className="rd2-field">
                                                                <label>公差 ±（可选）</label>
                                                                <input className="rd2-input rd2-input-sm rd2-mono" disabled={readOnly} value={it.tolerance ?? ''}
                                                                    onChange={(e) => setItem(idx, cleanOpt(it, 'tolerance', e.target.value))} />
                                                            </div>
                                                            <div className="rd2-field">
                                                                <label>小数位数 (0-6)</label>
                                                                <IntegerDraftInput key={`${step.id}:${it.id ?? idx}`} className="rd2-input rd2-input-sm rd2-mono" min={0} max={6} disabled={readOnly}
                                                                    aria-label="小数位数" value={it.precision ?? 6} onChange={(precision) => updateItem(idx, { precision })} />
                                                            </div>
                                                            <label className="rd2-row" style={{ fontSize: 12 }}>
                                                                <input type="checkbox" disabled={readOnly} checked={it.min_inclusive !== false}
                                                                    onChange={(e) => setItem(idx, cleanFlag(it, 'min_inclusive', e.target.checked, true))} />
                                                                含下限 ≥（不勾为 &gt;）
                                                            </label>
                                                            <label className="rd2-row" style={{ fontSize: 12 }}>
                                                                <input type="checkbox" disabled={readOnly} checked={it.max_inclusive !== false}
                                                                    onChange={(e) => setItem(idx, cleanFlag(it, 'max_inclusive', e.target.checked, true))} />
                                                                含上限 ≤（不勾为 &lt;）
                                                            </label>
                                                        </div>
                                                    )}
                                                    {it.type === 'enum' && (
                                                        <div className="rd2-field">
                                                            <label>勾选判为合格的选项（可多选）</label>
                                                            <div className="rd2-row" style={{ flexWrap: 'wrap' }}>
                                                                {(it.options ?? []).filter((o) => String(o ?? '').trim()).map((opt) => {
                                                                    const ok = (it.ok_values ?? []).includes(opt);
                                                                    return (
                                                                        <button
                                                                            key={opt}
                                                                            type="button"
                                                                            disabled={readOnly}
                                                                            className={`rd2-chip ${ok ? 'on' : ''}`}
                                                                            onClick={() => {
                                                                                const next = ok
                                                                                    ? (it.ok_values ?? []).filter((v) => v !== opt)
                                                                                    : [...(it.ok_values ?? []), opt];
                                                                                updateItem(idx, { ok_values: next });
                                                                            }}
                                                                        >
                                                                            {ok && <Check size={12} />}{opt}
                                                                        </button>
                                                                    );
                                                                })}
                                                            </div>
                                                        </div>
                                                    )}
                                                    <div className="rd2-grid-3">
                                                        <div className="rd2-field">
                                                            <label>过程分类</label>
                                                            <input className="rd2-input rd2-input-sm" disabled={readOnly} placeholder="如 电气安规" value={it.category ?? ''}
                                                                onChange={(e) => setItem(idx, cleanOpt(it, 'category', e.target.value))} />
                                                        </div>
                                                        <div className="rd2-field">
                                                            <label>检验方法 / 量具</label>
                                                            <input className="rd2-input rd2-input-sm" disabled={readOnly} placeholder="如 扭矩扳手" value={it.method ?? ''}
                                                                onChange={(e) => setItem(idx, cleanOpt(it, 'method', e.target.value))} />
                                                        </div>
                                                        <div className="rd2-field">
                                                            <label>检验标准描述</label>
                                                            <input className="rd2-input rd2-input-sm" disabled={readOnly} placeholder="如 500V DC > 2MΩ" value={it.standard ?? ''}
                                                                onChange={(e) => setItem(idx, cleanOpt(it, 'standard', e.target.value))} />
                                                        </div>
                                                    </div>
                                                    <label className="rd2-row" style={{ fontSize: 12 }}>
                                                        <input type="checkbox" disabled={readOnly} checked={it.required ?? true}
                                                            onChange={(e) => updateItem(idx, { required: e.target.checked })} />
                                                        该检验项必填
                                                    </label>
                                                </div>
                                            </td>
                                        </tr>
                                    )}
                                </React.Fragment>
                            );
                        })}
                    </tbody>
                </table>

                {!readOnly && (
                    <button type="button" className="rd2-add-act" style={{ marginTop: 4 }} disabled={items.length >= 100} onClick={() => addItem('boolean')}>
                        <Plus size={15} />添加检验项
                    </button>
                )}

                <div className="rd2-section-h" style={{ marginTop: 22 }}><h4>签认策略</h4></div>
                <div className="rd2-card">
                    <div className="rd2-card-b rd2-grid-3">
                        <div className="rd2-field rd2-span-3">
                            <label>整表签认方式</label>
                            <div className="rd2-seg">
                                {[['none', '无签认'], ['self', '仅自检'], ['mutual', '仅互检'], ['both', '自检 + 互检']].map(([v, t]) => (
                                    <button key={v} type="button" disabled={readOnly} className={(sheet.sign_policy ?? 'none') === v ? 'on' : ''}
                                        onClick={() => patch({ sign_policy: v })}>{t}</button>
                                ))}
                            </div>
                        </div>
                        <div className="rd2-field">
                            <label>自检角色</label>
                            <input className="rd2-input rd2-input-sm" disabled={readOnly} value={sheet.self_role ?? ''}
                                onChange={(e) => patch({ self_role: e.target.value })} placeholder="如 操作员" />
                        </div>
                        <div className="rd2-field">
                            <label>互检角色</label>
                            <input className="rd2-input rd2-input-sm" disabled={readOnly || !['mutual', 'both'].includes(sheet.sign_policy)}
                                value={sheet.mutual_role ?? ''} onChange={(e) => patch({ mutual_role: e.target.value })} placeholder="如 班组长 / 质检" />
                        </div>
                        <div className="rd2-field">
                            <label>互检人员小能力（可选）</label>
                            <select className="rd2-select rd2-input-sm" disabled={readOnly} value={sheet.mutual_craft ?? ''}
                                onChange={(e) => patch({ mutual_craft: e.target.value ? Number(e.target.value) : null })}>
                                <option value="">无限制</option>
                                {crafts.map((c) => <option key={c.id} value={c.id}>{[c.code, c.name].filter(Boolean).join(' · ')}</option>)}
                            </select>
                        </div>
                        <div className="rd2-field rd2-span-3">
                            <div className="rd2-row" style={{ gap: 20, flexWrap: 'wrap' }}>
                                <label className="rd2-row" style={{ fontSize: 12.5 }}>
                                    <button type="button" className={`rd2-switch sm ${sheet.mutual_reauth ? 'on' : ''}`} disabled={readOnly}
                                        aria-label="互检身份复核" title={readOnly ? '检验表只读，无法修改互检身份复核' : '切换互检身份复核'}
                                        onClick={() => patch({ mutual_reauth: !sheet.mutual_reauth })} />
                                    个人登录页面互检时需重新刷卡 / 密码认证
                                </label>
                                <label className="rd2-row" style={{ fontSize: 12.5 }}>
                                    <button type="button" className={`rd2-switch sm ${sheet.supervisor_sign ? 'on' : ''}`} disabled={readOnly}
                                        aria-label="主管三级签认" title={readOnly ? '检验表只读，无法修改主管签认' : '切换主管三级签认'}
                                        onClick={() => setSheet((curr) => cleanFlag(curr, 'supervisor_sign', !curr.supervisor_sign, false))} />
                                    需主管三级签认
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                {showPreview && (
                    <div className="rd2-card" style={{ marginTop: 14 }}>
                        <div className="rd2-card-h"><h3>工位端预览 · {sheet.title || '过程检验表'}</h3></div>
                        <div className="rd2-card-b rd2-stack" style={{ gap: 10 }}>
                            {items.map((it, i) => (
                                <div key={it.id ?? i} className="rd2-row" style={{ justifyContent: 'space-between', paddingBottom: 8, borderBottom: '1px solid var(--rd-line)' }}>
                                    <div>
                                        <b>{i + 1}. {it.label || '未命名检验项'}</b>
                                        {it.required !== false && <span style={{ color: 'var(--rd-red)', marginLeft: 4 }}>*</span>}
                                        {it.ipqc_verify && <span className="rd2-badge rd2-b-teal" style={{ marginLeft: 6 }}>IPQC 专检</span>}
                                        {it.photo_policy && it.photo_policy !== 'none' && <span className="rd2-badge rd2-b-amber" style={{ marginLeft: 6 }}>{photoLabels[it.photo_policy]}</span>}
                                    </div>
                                    <span className="rd2-muted" style={{ fontSize: 12 }}>
                                        {it.type === 'numeric' ? `${it.min ?? '—'} ~ ${it.max ?? '—'} ${it.unit ?? ''}` : it.type === 'enum' ? (it.options ?? []).join(' / ') : it.type === 'text' ? '文本录入' : '合格 / 不合格'}
                                    </span>
                                </div>
                            ))}
                            {!items.length && <span className="rd2-faint">暂无检验项</span>}
                        </div>
                    </div>
                )}
            </div>
        </RouteModal>
    );
}

/* ---------- 3. Publish Modal ---------- */
export function PublishModal({
    open,
    design,
    data,
    issues = [],
    dirty = false,
    setupReason = '',
    busy = false,
    onNotesChange,
    onJumpIssue,
    onConfirm,
    onClose,
}) {
    if (!open || !design) return null;
    const errs = issues.filter((i) => i.lv === 'err');
    const warns = issues.filter((i) => i.lv === 'warn');
    const catalogMap = new Map((data?.actions ?? []).map((a) => [a.id, a]));
    const bomCount = resolvedBomRows(design, data).length;
    const inspCount = (design.steps ?? []).reduce((n, s) => n + (s.actions ?? []).reduce((m, a) => {
        if (resolveActionKind(a, catalogMap) !== 'inspection_sheet') return m;
        const p = { ...catalogMap.get(a.action_version_id)?.parameters, ...a.parameters };
        return m + (p.items?.length ?? 0);
    }, 0), 0);
    const nextVersion = (Math.max(0, ...(data?.versions ?? []).map((v) => v.version)) || 0) + 1;
    const blocked = Boolean(setupReason) || errs.length > 0;

    return (
        <RouteModal open={open} size="narrow" busy={busy} onClose={onClose}>
            <div className="rd2-modal-h">
                <span className={`rd2-ac-ic ${blocked ? 'amber' : 'teal'}`} style={{ width: 36, height: 36 }}>
                    {blocked ? <AlertTriangle size={18} /> : <Send size={18} />}
                </span>
                <div className="rd2-grow">
                    <h3>发布为 v{nextVersion} 正式版本</h3>
                    <p>发布后工位将按新版本执行；在制工单继续使用原版本</p>
                </div>
                <ModalCloseButton busy={busy} onClose={onClose} />
            </div>
            <div className="rd2-modal-b" style={{ padding: '16px 20px' }}>
                <div className="rd2-grid-3" style={{ marginBottom: 16 }}>
                    {[['工序', design.steps?.length ?? 0], ['物料', bomCount], ['检验项', inspCount]].map(([k, v]) => (
                        <div key={k} className="rd2-card" style={{ padding: '12px 14px' }}>
                            <div className="rd2-faint" style={{ fontSize: 12 }}>{k}</div>
                            <div style={{ fontSize: 22, fontWeight: 750 }}>{v}</div>
                        </div>
                    ))}
                </div>
                {setupReason ? (
                    <div className="rd2-callout err">
                        <AlertCircle size={16} />
                        <div className="rd2-grow"><b>暂不可发布：</b>{setupReason}</div>
                    </div>
                ) : errs.length > 0 ? (
                    <div className="rd2-callout err">
                        <AlertCircle size={16} />
                        <div className="rd2-grow"><b>还有 {errs.length} 个阻断问题</b>，修复后才能发布。点击下方问题直接定位。</div>
                    </div>
                ) : (
                    <div className="rd2-callout info">
                        <CheckCircle2 size={16} />
                        <div className="rd2-grow">
                            所有阻断检查已通过{warns.length ? `，另有 ${warns.length} 条提醒不影响发布` : ''}。
                            {dirty ? '确认发布时将自动保存当前草稿。' : ''}
                        </div>
                    </div>
                )}
                {issues.map((it, idx) => (
                    <button key={idx} type="button" className="rd2-issue" onClick={() => { onClose?.(); onJumpIssue?.(it); }}>
                        <span className={`ic ${it.lv}`}>{it.lv === 'err' ? <AlertCircle size={14} /> : <AlertTriangle size={14} />}</span>
                        <div className="rd2-grow"><b>{it.t}</b><span>{it.d}</span></div>
                        <ChevronRight size={14} className="rd2-faint" />
                    </button>
                ))}
                {onNotesChange && (
                    <div className="rd2-field" style={{ marginTop: 12 }}>
                        <label htmlFor="rd2-pub-notes">版本说明</label>
                        <textarea
                            id="rd2-pub-notes"
                            className="rd2-textarea"
                            rows={2}
                            maxLength={1500}
                            disabled={busy}
                            placeholder="例如：新增工序 22 补水单元检验表；调整 70 电控接线绑码件"
                            value={design.notes ?? ''}
                            onChange={(e) => onNotesChange(e.target.value)}
                        />
                    </div>
                )}
            </div>
            <div className="rd2-modal-f">
                <span className="rd2-faint" style={{ fontSize: 12, display: 'inline-flex', alignItems: 'center', gap: 5 }}>
                    <Info size={12} />发布不会修改已完工的追溯记录
                </span>
                <span className="rd2-grow" />
                <button type="button" className="rd2-btn rd2-btn-outline" disabled={busy} onClick={onClose}>取消</button>
                <button type="button" className="rd2-btn rd2-btn-primary" disabled={blocked || busy} onClick={onConfirm}>
                    <Send size={14} />{busy ? '发布中…' : dirty ? '保存并发布' : '确认发布'}
                </button>
            </div>
        </RouteModal>
    );
}

/* ---------- 4. Delete Step Impact Modal ---------- */
export function DeleteStepModal({ open, step, design, data, onConfirm, onClose }) {
    useEffect(() => {
        if (!open) return;
        const onKey = (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                onConfirm?.();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [open, onConfirm]);

    if (!open || !step || !design) return null;
    const steps = design.steps ?? [];
    const edges = design.graph?.edges ?? [];
    const stepMap = new Map(steps.map((s) => [s.id, s]));
    const ins = edges.filter((e) => e.to === step.id).map((e) => stepMap.get(e.from)).filter(Boolean);
    const outs = edges.filter((e) => e.from === step.id).map((e) => stepMap.get(e.to)).filter(Boolean);
    const allBom = resolvedBomRows(design, data);
    const mats = allBom.filter((b) => b.stepId === step.id).length;
    const preIssued = allBom.filter((b) => b.issueStepId === step.id && b.stepId && b.stepId !== step.id).length;
    const ngFrom = steps.filter((s) => s.failure_routing?.target_step_id === step.id);

    const row = (Icon, content) => (
        <div className="rd2-row" style={{ alignItems: 'flex-start', gap: 10, padding: '9px 0', borderBottom: '1px solid var(--rd-line)', fontSize: 13 }}>
            <Icon size={15} className="rd2-muted" style={{ marginTop: 2, flex: 'none' }} />
            <span className="rd2-grow">{content}</span>
        </div>
    );

    return (
        <RouteModal open={open} size="delete-sm" onClose={onClose}>
            <div className="rd2-modal-h">
                <span className="rd2-ac-ic" style={{ width: 36, height: 36, background: 'var(--rd-red-50)', color: 'var(--rd-red)' }}>
                    <Trash2 size={18} />
                </span>
                <div className="rd2-grow">
                    <h3>删除工序 {step.number ?? '—'} · {step.name || step.id}？</h3>
                    <p>删除后可随时通过 Ctrl Z 撤销</p>
                </div>
            </div>
            <div className="rd2-modal-b" style={{ padding: '8px 20px 14px' }}>
                {row(Workflow, ins.length && outs.length
                    ? <>上下游将自动接上：<b>{ins.map((i) => outs.map((o) => `${i.number ?? i.id} → ${o.number ?? o.id}`).join('、')).join('、')}</b></>
                    : ins.length || outs.length
                        ? <>将断开 {ins.length + outs.length} 条连线（本工序是{ins.length ? '终点' : '起点'}）</>
                        : '本工序未接入流程')}
                {row(Package, mats ? <><b>{mats} 项物料</b>将转为「未分配」，可在 BOM 分配中重新指派</> : '本工序没有物料')}
                {preIssued > 0 && row(Package, <><b>{preIssued} 项下游物料</b>的提前领料工序将重置为跟随安装工序</>)}
                {row(ClipboardCheck, `${step.actions?.length ?? 0} 个作业动作将一并删除`)}
                {ngFrom.length > 0 && row(RotateCcw, `工序 ${ngFrom.map((x) => x.number ?? x.id).join('、')} 的 NG 返修流向将被清除`)}
            </div>
            <div className="rd2-modal-f">
                <span className="rd2-faint" style={{ fontSize: 12 }}><span className="rd2-kbd">Enter</span> 确认 · <span className="rd2-kbd">Esc</span> 取消</span>
                <span className="rd2-grow" />
                <button type="button" className="rd2-btn rd2-btn-outline" onClick={onClose}>取消</button>
                <button type="button" className="rd2-btn rd2-btn-danger" onClick={onConfirm}>
                    <Trash2 size={14} />确认删除工序
                </button>
            </div>
        </RouteModal>
    );
}

/* ---------- 5. Command Palette (Ctrl+K) ---------- */
export function CommandPaletteModal({
    open,
    design,
    data,
    readOnly,
    onJumpStep,
    onJumpBom,
    onCommand,
    onClose,
}) {
    const [q, setQ] = useState('');
    const [hi, setHi] = useState(0);
    const inputRef = useRef(null);

    useEffect(() => {
        if (open) {
            setQ('');
            setHi(0);
            setTimeout(() => inputRef.current?.focus(), 20);
        }
    }, [open]);

    const items = useMemo(() => {
        if (!design) return [];
        const steps = [...(design.steps ?? [])].sort((a, b) => (a.number ?? 0) - (b.number ?? 0));
        const stepMap = new Map(steps.map((s) => [s.id, s]));
        const bomRows = resolvedBomRows(design, data);
        const list = [
            ...steps.map((s) => ({
                id: `s:${s.id}`, g: '工序',
                main: `${s.number ?? '—'} · ${s.name || '未命名工序'}`,
                sub: s.responsible || s.id,
                q: `${s.number ?? ''} ${s.name ?? ''} ${s.id}`,
                av: <span className="rd2-mat-av rd2-mono" style={{ background: 'var(--rd-ink)', color: '#fff', fontSize: 11, fontWeight: 700 }}>{s.number ?? '—'}</span>,
                run: () => onJumpStep?.(s.id),
            })),
            ...bomRows.map((b) => {
                const tm = TRACKING_META[b.trackingType] ?? TRACKING_META.none;
                return {
                    id: `b:${b.uid}`, g: '物料',
                    main: b.name,
                    sub: `${b.code || '—'} · ${b.stepId ? `工序 ${stepMap.get(b.stepId)?.number ?? b.stepId}` : '未分配'}`,
                    badge: <span className={`rd2-badge ${tm.cls}`}>{tm.short}</span>,
                    q: `${b.code} ${b.name}`,
                    av: <span className="rd2-mat-av" style={{ background: tm.bg, color: tm.fg }}><Package size={14} /></span>,
                    run: () => onJumpBom?.(b.code || b.name),
                };
            }),
            ...(!readOnly ? [
                {
                    id: 'c:add', g: '命令', main: '新增工序', sub: '插入到当前选中工序之后', q: '新增工序 add',
                    av: <span className="rd2-mat-av" style={{ background: 'var(--rd-brand-50)', color: 'var(--rd-brand)' }}><Plus size={14} /></span>,
                    run: () => onCommand?.('add'),
                },
                {
                    id: 'c:layout', g: '命令', main: '自动排布画布', q: '自动排布 layout',
                    av: <span className="rd2-mat-av" style={{ background: 'var(--rd-surface-3)' }}><LayoutGrid size={14} /></span>,
                    run: () => onCommand?.('layout'),
                },
            ] : []),
            {
                id: 'c:un', g: '命令', main: '查看未分配物料', q: '未分配 物料 bom',
                av: <span className="rd2-mat-av" style={{ background: 'var(--rd-amber-50)', color: 'var(--rd-amber)' }}><Inbox size={14} /></span>,
                run: () => onCommand?.('unassigned'),
            },
            {
                id: 'c:sim', g: '命令', main: '校验 / 试运行', q: '校验 试运行 validate simulate',
                av: <span className="rd2-mat-av" style={{ background: 'var(--rd-teal-50)', color: 'var(--rd-teal)' }}><Zap size={14} /></span>,
                run: () => onCommand?.('simulate'),
            },
        ];
        const ql = q.trim().toLowerCase();
        return ql ? list.filter((it) => it.q.toLowerCase().includes(ql)) : list;
    }, [design, data, readOnly, q, onJumpStep, onJumpBom, onCommand]);

    if (!open) return null;
    let lastG = null;

    return (
        <RouteModal open={open} size="palette" onClose={onClose}>
            <div className="rd2-combo-search" style={{ padding: '14px 16px' }}>
                <Search size={16} className="rd2-faint" />
                <input
                    ref={inputRef}
                    style={{ fontSize: 15 }}
                    placeholder="跳转到工序、搜索物料，或输入命令…"
                    value={q}
                    onChange={(e) => { setQ(e.target.value); setHi(0); }}
                    onKeyDown={(e) => {
                        if (e.key === 'ArrowDown') { e.preventDefault(); setHi((p) => Math.min(Math.max(0, items.length - 1), p + 1)); }
                        else if (e.key === 'ArrowUp') { e.preventDefault(); setHi((p) => Math.max(0, p - 1)); }
                        else if (e.key === 'Enter' && items[hi]) { e.preventDefault(); onClose?.(); items[hi].run(); }
                    }}
                />
                <span className="rd2-kbd">Esc</span>
            </div>
            <div className="rd2-combo-list" style={{ maxHeight: 420 }}>
                {items.length === 0 ? (
                    <div className="rd2-empty-state" style={{ padding: 28 }}>没有匹配「{q}」的结果</div>
                ) : items.map((it, idx) => {
                    const showG = it.g !== lastG;
                    if (showG) lastG = it.g;
                    return (
                        <React.Fragment key={it.id}>
                            {showG && <div className="rd2-combo-group">{it.g}</div>}
                            <div
                                className={`rd2-combo-opt ${idx === hi ? 'hi' : ''}`}
                                onMouseMove={() => { if (hi !== idx) setHi(idx); }}
                                onClick={() => { onClose?.(); it.run(); }}
                            >
                                {it.av}
                                <div className="main">
                                    <b><HighlightText text={it.main} query={q} /></b>
                                    {it.sub && <span><HighlightText text={it.sub} query={q} /></span>}
                                </div>
                                {it.badge}
                            </div>
                        </React.Fragment>
                    );
                })}
            </div>
            <div className="rd2-combo-foot">
                <span><span className="rd2-kbd">↑</span><span className="rd2-kbd">↓</span>选择</span>
                <span><span className="rd2-kbd">↵</span>确认</span>
                <span><span className="rd2-kbd">Esc</span>关闭</span>
                <span style={{ marginLeft: 'auto' }}>{items.length} 项</span>
            </div>
        </RouteModal>
    );
}

/* ---------- 6. Shortcuts Modal ---------- */
const SHORTCUT_ROWS = [
    ['拖动空白处', '平移画布'],
    ['空格 + 拖动', '在任意位置平移'],
    ['滚轮', '以鼠标为中心缩放'],
    ['拖工序右侧 ⊕', '连线 / 拉出并行分支'],
    ['Delete', '删除选中的连线 / 工序'],
    ['右键', '工序 / 连线 / 空白处快捷菜单'],
    ['Ctrl 0', '适应画布'],
    ['Ctrl K', '搜索工序 / 物料 / 命令'],
    ['Ctrl S', '保存草稿'],
    ['Ctrl Z / Y', '撤销 / 重做'],
    ['[  ]', '上一道 / 下一道工序'],
    ['Esc', '关闭弹层 / 抽屉'],
    ['/', 'BOM 表中聚焦搜索'],
];

export function ShortcutsModal({ open, onClose }) {
    return (
        <RouteModal open={open} size="shortcuts-sm" onClose={onClose}>
            <div className="rd2-modal-h">
                <div className="rd2-grow"><h3>键盘快捷键</h3></div>
                <ModalCloseButton onClose={onClose} />
            </div>
            <div className="rd2-modal-b" style={{ padding: '10px 20px 18px' }}>
                {SHORTCUT_ROWS.map(([keys, desc]) => (
                    <div key={desc} className="rd2-row" style={{ padding: '9px 0', borderBottom: '1px solid var(--rd-line)' }}>
                        <span className="rd2-grow">{desc}</span>
                        <div className="rd2-row" style={{ gap: 4 }}>
                            {keys.split(' ').filter(Boolean).map((k, idx) => (
                                k === '+' || k === '/'
                                    ? <span key={idx} className="rd2-faint">{k}</span>
                                    : <span key={idx} className="rd2-kbd" style={{ height: 22, minWidth: 24, fontSize: 11.5, padding: '0 6px' }}>{k}</span>
                            ))}
                        </div>
                    </div>
                ))}
            </div>
        </RouteModal>
    );
}
