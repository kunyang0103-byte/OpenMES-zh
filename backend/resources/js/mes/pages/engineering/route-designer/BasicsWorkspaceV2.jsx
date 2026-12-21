import React, { useState } from 'react';
import { Box, GripVertical, Plus, Trash2, X } from 'lucide-react';
import { newOperationId } from '../../../lib/api.js';
import { hasErpBom, mapConditionRules } from '../routeGraphHelper.js';

const keyRegex = /^[a-z][a-z0-9_]{0,39}$/;
const copyId = (prefix) => prefix + newOperationId().replaceAll('-', '');

export default function BasicsWorkspaceV2({
    design,
    data,
    readOnly = false,
    onUpdate,
    onConfirm,
}) {
    const [newFqc, setNewFqc] = useState('');
    const [dragFqcIdx, setDragFqcIdx] = useState(null);
    const [overFqcIdx, setOverFqcIdx] = useState(null);

    if (!design) return null;
    const erpOnly = hasErpBom(data);
    const fqcList = design.fqc ?? [];
    const graph = design.graph ?? { options: [], conditions: [], edges: [], positions: {}, version: 1 };
    const options = graph.options ?? [];

    const update = (changes) => onUpdate?.((curr) => ({ ...curr, ...changes }));
    const updateGraph = (nextGraph) => update({ graph: nextGraph });

    function moveFqc(from, to) {
        if (readOnly || from === to || to < 0 || to >= fqcList.length) return;
        const next = [...fqcList];
        const [item] = next.splice(from, 1);
        next.splice(to, 0, item);
        update({ fqc: next });
    }

    function addFqc() {
        if (readOnly || !newFqc.trim() || fqcList.length >= 30) return;
        update({ fqc: [...fqcList, newFqc.trim()] });
        setNewFqc('');
    }

    const replaceOption = (index, nextOpt, transform = (rule) => rule) => updateGraph({
        ...graph,
        options: options.map((opt, i) => (i === index ? nextOpt : opt)),
        conditions: mapConditionRules(graph.conditions ?? [], transform),
    });

    const uniqueId = (val, entries, curId) => keyRegex.test(val) && entries.every((e) => e.id === curId || e.id !== val);
    function renameCode(event, entries, oldId, apply) {
        const nextId = event.target.value.trim();
        if (nextId !== oldId && uniqueId(nextId, entries, oldId)) apply(nextId);
        else event.target.value = oldId;
    }

    return (
        <div className="rd2-basics">
            <div className="rd2-basics-inner">
                <div className="rd2-page-h">
                    <div className="rd2-grow">
                        <h2>路线基础与终检</h2>
                        <p>路线级信息，对所有工序生效</p>
                    </div>
                </div>

                <div className="rd2-basics-grid">
                    {/* Left Column */}
                    <div className="rd2-stack">
                        <div className="rd2-card">
                            <div className="rd2-card-h">
                                <div><h3>路线信息</h3><p>将打印在 SOP 作业指导书页眉</p></div>
                            </div>
                            <div className="rd2-card-b rd2-grid-2">
                                <div className="rd2-field rd2-span-2">
                                    <label htmlFor="rd2-b-title">路线名称</label>
                                    <input id="rd2-b-title" className="rd2-input" maxLength={120} disabled={readOnly}
                                        value={design.title ?? ''} onChange={(e) => update({ title: e.target.value })} />
                                </div>
                                <div className="rd2-field">
                                    <label htmlFor="rd2-b-doc">SOP 文件编号</label>
                                    <input id="rd2-b-doc" className="rd2-input rd2-mono" maxLength={80} disabled={readOnly}
                                        placeholder="如 SOP-CDU-001" value={design.doc_code ?? ''} onChange={(e) => update({ doc_code: e.target.value })} />
                                </div>
                                <div className="rd2-field">
                                    <label htmlFor="rd2-b-rev">文件版次</label>
                                    <input id="rd2-b-rev" className="rd2-input rd2-mono" maxLength={40} disabled={readOnly}
                                        placeholder="如 A1" value={design.doc_revision ?? ''} onChange={(e) => update({ doc_revision: e.target.value })} />
                                </div>
                                <div className="rd2-field rd2-span-2">
                                    <label>适用产品与版本</label>
                                    <div className="rd2-combo-trigger" style={{ cursor: 'default', background: 'var(--rd-surface-2)' }}>
                                        <Box size={14} className="rd2-muted" />
                                        <span>{data?.product?.name || '—'}</span>
                                        <span className="rd2-mono rd2-faint">{data?.product?.code} · {data?.revision?.revision_code}</span>
                                    </div>
                                </div>
                                <div className="rd2-field">
                                    <label htmlFor="rd2-b-line">默认产线</label>
                                    <select id="rd2-b-line" className="rd2-select" disabled={readOnly} value={design.line_id ?? ''}
                                        onChange={(e) => update({ line_id: e.target.value ? Number(e.target.value) : null })}>
                                        <option value="">不限定产线</option>
                                        {(data?.lines ?? []).map((l) => <option key={l.id} value={l.id}>{[l.code, l.name].filter(Boolean).join(' · ')}</option>)}
                                    </select>
                                </div>
                                <div className="rd2-field">
                                    <label htmlFor="rd2-b-end">路线终点模式</label>
                                    <select id="rd2-b-end" className="rd2-select" disabled={readOnly} value={design.end_mode ?? 'standard'}
                                        onChange={(e) => update({ end_mode: e.target.value === 'standard' ? undefined : e.target.value })}>
                                        <option value="standard">成品入库放行（默认 FQC）</option>
                                        <option value="semi_finished">半成品 / 子总成完工出站</option>
                                    </select>
                                </div>
                                <div className="rd2-field">
                                    <label htmlFor="rd2-b-source">BOM 来源</label>
                                    <select
                                        id="rd2-b-source"
                                        className="rd2-select"
                                        disabled={readOnly}
                                        value={design.source ?? 'trial'}
                                        onChange={(e) => {
                                            const source = e.target.value;
                                            if (source === design.source || (source === 'trial' && erpOnly)) return;
                                            const action = () => update({
                                                source,
                                                bom: source === 'erp'
                                                    ? (data?.erp_rows ?? []).map((row) => ({
                                                        key: row.key,
                                                        step_id: null,
                                                        ...(row.template_supply_mode ? { supply_mode: row.template_supply_mode } : {}),
                                                    }))
                                                    : [],
                                            });
                                            if (design.bom?.length) {
                                                onConfirm?.({
                                                    title: '切换 BOM 来源？',
                                                    message: '切换后将重置当前工序的物料映射。',
                                                    label: '确认切换',
                                                    destructive: true,
                                                    action,
                                                });
                                            } else {
                                                action();
                                            }
                                        }}
                                    >
                                        <option value="erp">ERP 已发布 BOM</option>
                                        <option value="trial" disabled={erpOnly}>试制 BOM</option>
                                    </select>
                                    {erpOnly && <span className="rd2-hint">此版本已关联 ERP BOM，试制请使用独立产品版本。</span>}
                                </div>
                                {design.source === 'trial' ? (
                                    <div className="rd2-field">
                                        <label htmlFor="rd2-b-tref">试制参考号</label>
                                        <input id="rd2-b-tref" className="rd2-input rd2-mono" maxLength={120} disabled={readOnly}
                                            value={design.trial_ref ?? ''} onChange={(e) => update({ trial_ref: e.target.value })} />
                                    </div>
                                ) : <div />}
                                <div className="rd2-field rd2-span-2">
                                    <label htmlFor="rd2-b-notes">备注</label>
                                    <textarea id="rd2-b-notes" className="rd2-textarea" rows={2} maxLength={1500} disabled={readOnly}
                                        value={design.notes ?? ''} onChange={(e) => update({ notes: e.target.value })} />
                                </div>
                            </div>
                        </div>

                        <div className="rd2-card">
                            <div className="rd2-card-h">
                                <div><h3>通用工艺标准</h3><p>在每道工序的作业指导中置顶展示</p></div>
                            </div>
                            <div className="rd2-card-b">
                                <textarea
                                    aria-label="整机通用作业与检验标准"
                                    className="rd2-textarea"
                                    rows={6}
                                    maxLength={6000}
                                    disabled={readOnly}
                                    placeholder="1. 整机外表面无划伤、无磕碰，防松标记线清晰完整。"
                                    value={design.general_standards ?? ''}
                                    onChange={(e) => update({ general_standards: e.target.value })}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Right Column */}
                    <div className="rd2-stack">
                        <div className="rd2-card">
                            <div className="rd2-card-h">
                                <div className="rd2-grow">
                                    <h3>FQC 终检清单</h3>
                                    <p>{design.end_mode === 'semi_finished'
                                        ? '清单为空时，半成品完工后可直接入库。添加终检项后，须通过终检才能入库。含包装入库工序的路线必须设置终检项。'
                                        : '出厂前在终检工位逐项确认 · 拖动行首手柄可排序'}</p>
                                </div>
                                <span className="rd2-count brand">{fqcList.length}</span>
                            </div>
                            <div className="rd2-card-b">
                                {fqcList.map((text, idx) => (
                                    <div
                                        key={idx}
                                        className={`rd2-fqc-item ${dragFqcIdx === idx ? 'rd2-sorting' : ''} ${overFqcIdx === idx ? 'rd2-sort-over' : ''}`}
                                        draggable={!readOnly}
                                        onDragStart={() => setDragFqcIdx(idx)}
                                        onDragOver={(e) => { e.preventDefault(); if (overFqcIdx !== idx) setOverFqcIdx(idx); }}
                                        onDrop={(e) => {
                                            e.preventDefault();
                                            if (dragFqcIdx != null && dragFqcIdx !== idx) moveFqc(dragFqcIdx, idx);
                                            setDragFqcIdx(null);
                                            setOverFqcIdx(null);
                                        }}
                                        onDragEnd={() => { setDragFqcIdx(null); setOverFqcIdx(null); }}
                                    >
                                        {!readOnly && <span className="rd2-sort-handle" title="按住拖动排序"><GripVertical size={14} /></span>}
                                        <span className="n">{idx + 1}</span>
                                        <input
                                            aria-label={`终检项目 ${idx + 1}`}
                                            disabled={readOnly}
                                            maxLength={200}
                                            value={text ?? ''}
                                            onChange={(e) => update({ fqc: fqcList.map((v, i) => (i === idx ? e.target.value : v)) })}
                                        />
                                        {!readOnly && (
                                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" title="删除终检项"
                                                onClick={() => update({ fqc: fqcList.filter((_, i) => i !== idx) })}>
                                                <Trash2 size={13} />
                                            </button>
                                        )}
                                    </div>
                                ))}
                                {!readOnly && fqcList.length < 30 && (
                                    <div className="rd2-input-wrap" style={{ marginTop: 4 }}>
                                        <Plus size={14} className="rd2-search-ic" />
                                        <input
                                            className="rd2-input"
                                            maxLength={200}
                                            placeholder="输入新的终检项，回车添加"
                                            value={newFqc}
                                            onChange={(e) => setNewFqc(e.target.value)}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    addFqc();
                                                }
                                            }}
                                        />
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className="rd2-card">
                            <div className="rd2-card-h">
                                <div className="rd2-grow"><h3>产品选配项</h3><p>不同选配可在工位与工艺流程中触发条件分支</p></div>
                                {!readOnly && (
                                    <button
                                        type="button"
                                        className="rd2-btn rd2-btn-soft rd2-btn-xs"
                                        disabled={options.length >= 12}
                                        onClick={() => updateGraph({
                                            ...graph,
                                            options: [...options, {
                                                id: copyId('opt_'),
                                                label: '',
                                                selected: 'yes',
                                                values: [{ id: 'yes', label: '启用' }, { id: 'no', label: '关闭' }],
                                            }],
                                        })}
                                    >
                                        <Plus size={12} />添加选配项
                                    </button>
                                )}
                            </div>
                            <div className="rd2-card-b rd2-stack" style={{ gap: 12 }}>
                                {options.length === 0 && (
                                    <div className="rd2-faint" style={{ fontSize: 12.5 }}>暂无产品选配项，点击右上角「添加选配项」创建。</div>
                                )}
                                {options.map((opt, idx) => {
                                    const values = opt.values ?? [];
                                    const change = (ch, transform) => replaceOption(idx, { ...opt, ...ch }, transform);
                                    return (
                                        <div key={opt.id} className="rd2-opt-card rd2-stack" style={{ gap: 10 }}>
                                            <div className="rd2-grid-2" style={{ gap: 10 }}>
                                                <div className="rd2-field">
                                                    <label htmlFor={`rd2-opt-lbl-${opt.id}`}>选配项名称</label>
                                                    <input id={`rd2-opt-lbl-${opt.id}`} className="rd2-input rd2-input-sm" disabled={readOnly} maxLength={100} placeholder="如 一次侧法兰"
                                                        value={opt.label ?? ''} onChange={(e) => change({ label: e.target.value })} />
                                                </div>
                                                <div className="rd2-field">
                                                    <label htmlFor={`rd2-opt-id-${opt.id}`}>选配项代码</label>
                                                    <input id={`rd2-opt-id-${opt.id}`} className="rd2-input rd2-input-sm rd2-mono" disabled={readOnly} maxLength={40}
                                                        key={opt.id} defaultValue={opt.id}
                                                        onBlur={(e) => renameCode(e, options, opt.id, (id) =>
                                                            change({ id }, (rule) => (rule.option === opt.id ? { ...rule, option: id } : rule)))} />
                                                </div>
                                            </div>
                                            <div className="rd2-stack" style={{ gap: 6 }}>
                                                <span className="rd2-label">选配值</span>
                                                {values.map((v, vi) => (
                                                    <div key={v.id} className="rd2-row" style={{ gap: 6 }}>
                                                        <input className="rd2-input rd2-input-sm" disabled={readOnly} maxLength={100} placeholder={`选配值 ${vi + 1}`}
                                                            aria-label={`选配值 ${vi + 1}`}
                                                            value={v.label ?? ''} onChange={(e) => change({
                                                                values: values.map((entry, i) => (i === vi ? { ...entry, label: e.target.value } : entry)),
                                                            })} />
                                                        <input className="rd2-input rd2-input-sm rd2-mono" style={{ width: 120 }} disabled={readOnly} maxLength={40}
                                                            aria-label="选配值代码"
                                                            key={v.id} defaultValue={v.id}
                                                            onBlur={(e) => renameCode(e, values, v.id, (id) => change({
                                                                values: values.map((entry, i) => (i === vi ? { ...entry, id } : entry)),
                                                                selected: opt.selected === v.id ? id : opt.selected,
                                                            }, (rule) => (rule.option === opt.id && rule.equals === v.id ? { ...rule, equals: id } : rule)))} />
                                                        {!readOnly && (
                                                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" title="删除选配值"
                                                                disabled={values.length < 2}
                                                                onClick={() => {
                                                                    const remaining = values.filter((entry) => entry.id !== v.id);
                                                                    change(
                                                                        { values: remaining, selected: opt.selected === v.id ? remaining[0]?.id : opt.selected },
                                                                        (rule) => (rule.option === opt.id && rule.equals === v.id ? null : rule),
                                                                    );
                                                                }}>
                                                                <X size={13} />
                                                            </button>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                            <div className="rd2-row" style={{ justifyContent: 'space-between', flexWrap: 'wrap' }}>
                                                <div className="rd2-row" style={{ gap: 8 }}>
                                                    <span className="rd2-faint" style={{ fontSize: 12 }}>默认：</span>
                                                    <select className="rd2-select rd2-input-sm" style={{ width: 132 }} disabled={readOnly} aria-label="默认选配值"
                                                        value={opt.selected ?? ''} onChange={(e) => change({ selected: e.target.value })}>
                                                        {values.map((v) => <option key={v.id} value={v.id}>{v.label || v.id}</option>)}
                                                    </select>
                                                    {!readOnly && (
                                                        <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={values.length >= 12}
                                                            onClick={() => {
                                                                const id = copyId('value_');
                                                                change({ values: [...values, { id, label: '' }], selected: opt.selected ?? id });
                                                            }}>
                                                            <Plus size={12} />加值
                                                        </button>
                                                    )}
                                                </div>
                                                {!readOnly && (
                                                    <button
                                                        type="button"
                                                        className="rd2-btn rd2-btn-danger-ghost rd2-btn-xs"
                                                        onClick={() => updateGraph({
                                                            ...graph,
                                                            options: options.filter((entry) => entry.id !== opt.id),
                                                            conditions: mapConditionRules(graph.conditions ?? [], (rule) => (rule.option === opt.id ? null : rule)),
                                                        })}
                                                    >
                                                        <Trash2 size={12} />删除选配项
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
