import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    AlertCircle, AlertTriangle, ArrowRight, Box, Check, ChevronDown, ChevronLeft, ChevronRight, ChevronUp,
    GitBranch, HardHat, Hash, Image, Info, Layers, Link2, Lock, MapPin, Maximize2,
    MoreHorizontal, Package, Plus, RotateCcw, ScanLine, Search, Sparkles, Trash2, User,
    Users, X, Zap,
} from 'lucide-react';
import { CaptureModeSelect, LineSignSwitch } from './BomWorkspaceV2.jsx';
import ConsumableCombobox from './ConsumableCombobox.jsx';
import { ContextMenu, PopoverBox, SearchableCombo, rectFromElement } from './RoutePopovers.jsx';
import { ActionPickerModal, InspectionSheetModal, IntegerDraftInput } from './RouteModalsV2.jsx';
import {
    ACTION_CATALOG, ACTION_GROUPS, ACTION_SCENES, CERT_PRESETS, PPE_PRESETS, STEP_CLASSES,
    SUPPLY_MODE_SHORT, TRACKING_META, canAddAction, canRouteFailure, createActionEntry,
    latestActionVersionForKind, materialOptionLabel, orderPinnedActions, resolveActionKind,
    resolveActionMeta, resolvedBomRows, validIssueSteps, validNgTargets, versionsForKind,
} from './routeCatalog.js';
import { connectionProblem, upstreamSteps } from '../routeGraphHelper.js';
import RouteSopMediaSection from '../RouteSopMediaSection.jsx';

const omitEmpty = (obj, key, val) => {
    const empty = val == null || val === '' || (Array.isArray(val) && val.length === 0);
    if (empty) {
        const next = { ...obj };
        delete next[key];
        return next;
    }
    return { ...obj, [key]: val };
};

// Both ends of the path are valid rechecks. Parallel branches must meet both reachability tests.
function cascadeStepIds(edges, stepId, targetId) {
    if (targetId === stepId) return new Set([stepId]);
    const before = upstreamSteps(edges, stepId);
    if (!targetId || !before.has(targetId)) return new Set();
    const reversed = edges.map(({ from, to }) => ({ from: to, to: from }));
    const after = upstreamSteps(reversed, targetId);
    return new Set([targetId, stepId, ...[...before].filter((id) => after.has(id))]);
}

export function cleanFailureRouting(edges, stepId, rule) {
    const ids = rule?.cascade_recheck_step_ids;
    if (!ids?.length) return rule;
    const valid = cascadeStepIds(edges, stepId, rule.mode === 'route_back' ? rule.target_step_id : stepId);
    const retained = ids.filter((id) => valid.has(id));
    return retained.length === ids.length ? rule : omitEmpty(rule, 'cascade_recheck_step_ids', retained);
}

const hasStaffingConfig = (s) => Boolean(
    s && (
        (s.min_operators ?? 1) > 1
        || (s.required_certifications?.length ?? 0) > 0
        || (s.cross_role_stations?.length ?? 0) > 0
        || Boolean(s.role_headcount)
    ),
);

const isActive = (row) => row.is_active == null || Boolean(Number(row.is_active));
const hasId = (rows, id) => rows.some((row) => Number(row.id) === Number(id));
const listIds = (value) => (Array.isArray(value) ? value : value && typeof value === 'object' ? Object.values(value) : []);

function buttonHint(label, reason, title = label) {
    const description = reason ? `${label}（${reason}）` : label;
    return { title: reason ? description : title, 'aria-label': description };
}

function CooperationTask({ task, signer, quantityKey, lineStations, stations, lineCapabilities, capabilities, readOnly, onChange }) {
    const preassembly = !signer;
    const stock = preassembly && Boolean(task.item_code?.trim());
    const label = signer || '预装';
    const stationOptions = stock ? stations : lineStations;
    const capabilityOptions = stock ? capabilities : lineCapabilities;

    function changeCode(item_code) {
        const changes = { item_code };
        if (!item_code.trim()) {
            if (task.station && !hasId(lineStations, task.station)) changes.station = null;
            if (task.capability_id && !hasId(lineCapabilities, task.capability_id)) changes.capability_id = null;
            if (task.station && hasId(lineStations, task.station)) changes.capability_id = null;
        }
        onChange(changes);
    }

    return (
        <div className="rd2-grid-2" style={{ gap: 8 }}>
            <label className="rd2-field">{label}作业名称
                <input className="rd2-input rd2-input-sm" disabled={readOnly} maxLength={100} value={task.label ?? ''}
                    onChange={(e) => onChange({ label: e.target.value })} />
            </label>
            <label className="rd2-field">{label}责任岗位
                <input className="rd2-input rd2-input-sm" disabled={readOnly} maxLength={100} value={task.responsible ?? ''}
                    onChange={(e) => onChange({ responsible: e.target.value })} />
            </label>
            {preassembly && <>
                <label className="rd2-field">预装供料模式
                    <select className="rd2-select rd2-input-sm" disabled={readOnly} value={task.bom_mode ?? 'module'}
                        onChange={(e) => onChange({ bom_mode: e.target.value })}>
                        <option value="module">模块入库</option><option value="expanded">物料展开</option>
                    </select>
                </label>
                <label className="rd2-field">预装件编码
                    <input className="rd2-input rd2-input-sm rd2-mono" disabled={readOnly} maxLength={100} value={task.item_code ?? ''}
                        placeholder="备库预装件请填写" onChange={(e) => changeCode(e.target.value)} />
                </label>
            </>}
            <label className="rd2-field">{label}工位
                <select className="rd2-select rd2-input-sm" disabled={readOnly} value={task.station ?? ''}
                    onChange={(e) => {
                        const station = Number(e.target.value) || null;
                        onChange({ station, ...(!stock && station ? { capability_id: null } : {}) });
                    }}>
                    <option value="">{stock ? '请选择全厂启用工位（必选）' : '请选择工位或工位能力'}</option>
                    {stationOptions.map((st) => <option key={st.id} value={st.id}>{st.code} · {st.name}</option>)}
                </select>
            </label>
            <label className="rd2-field">{label}工位能力
                <select className="rd2-select rd2-input-sm" disabled={readOnly} value={task.capability_id ?? ''}
                    onChange={(e) => {
                        const capability_id = Number(e.target.value) || null;
                        onChange({ capability_id, ...(!stock && capability_id ? { station: null } : {}) });
                    }}>
                    <option value="">{stock ? '可选' : '按具体工位执行'}</option>
                    {capabilityOptions.map((cap) => <option key={cap.id} value={cap.id}>{cap.code} · {cap.name}</option>)}
                </select>
            </label>
            {preassembly && <>
                <label className="rd2-field">预装数量
                    <IntegerDraftInput key={quantityKey} className="rd2-input rd2-input-sm" min={1} max={20} disabled={readOnly}
                        value={task.quantity ?? 1} onChange={(quantity) => onChange({ quantity })} />
                </label>
                <label className="rd2-field">预装件版本
                    <input className="rd2-input rd2-input-sm" disabled={readOnly} maxLength={80} value={task.revision ?? ''}
                        placeholder={stock ? '备库预装件必填' : '可选'} onChange={(e) => onChange({ revision: e.target.value })} />
                </label>
                <label className="rd2-row">
                    <input type="checkbox" disabled={readOnly} checked={Boolean(task.requires_quality)}
                        onChange={(e) => onChange({ requires_quality: e.target.checked })} />预装件需要质检
                </label>
            </>}
        </div>
    );
}

function stdSummary(it) {
    if (it.type === 'numeric') {
        if (it.nominal != null && it.tolerance != null && String(it.nominal) !== '' && String(it.tolerance) !== '') {
            return `${it.nominal} ± ${it.tolerance} ${it.unit ?? ''}`.trim();
        }
        const lo = it.min != null && String(it.min) !== '' ? `${it.min_inclusive === false ? '>' : '≥'}${it.min}` : '';
        const hi = it.max != null && String(it.max) !== '' ? `${it.max_inclusive === false ? '<' : '≤'}${it.max}` : '';
        return `${[lo, hi].filter(Boolean).join(' ~ ')} ${it.unit ?? ''}`.trim() || '数值';
    }
    if (it.type === 'enum') return `合格：${(it.ok_values ?? []).join('、') || '未选'}`;
    if (it.type === 'text') return '文本记录';
    return '合格 / 不合格';
}

function photoBadge(policy) {
    if (policy === 'required') return <span className="rd2-badge rd2-b-amber">必拍</span>;
    if (policy === 'required_on_ng') return <span className="rd2-badge">NG 拍</span>;
    if (policy === 'optional') return <span className="rd2-badge">可选</span>;
    return <span className="rd2-faint">—</span>;
}

function MatAvatar({ track }) {
    const m = TRACKING_META[track] ?? TRACKING_META.none;
    const Icon = track === 'serial' ? ScanLine : track === 'batch' ? Layers : Box;
    return (
        <span className="rd2-mat-av" style={{ background: m.bg, color: m.fg }}>
            <Icon size={14} />
        </span>
    );
}

function TrackBadge({ track }) {
    const m = TRACKING_META[track] ?? TRACKING_META.none;
    return <span className={`rd2-badge ${m.cls}`}>{m.short}</span>;
}

/* ---------- Condition Editor (real graph.conditions) ---------- */
function StepConditionCard({ step, design, readOnly, onCondition }) {
    const options = design?.graph?.options ?? [];
    const condition = (design?.graph?.conditions ?? []).find((c) => c.step_id === step.id);
    if (!options.length && !condition) return null;

    if (!options.length && condition) {
        return (
            <div className="rd2-card">
                <div className="rd2-card-h">
                    <div className="rd2-grow"><h3>适用选配条件</h3><p>原选配项已删除，请移除失效条件</p></div>
                    {!readOnly && <button type="button" className="rd2-btn rd2-btn-danger-ghost rd2-btn-xs" onClick={() => onCondition?.(null)}>移除此条件</button>}
                </div>
            </div>
        );
    }

    const optMap = new Map(options.map((o) => [o.id, o]));
    const isMulti = Boolean(condition?.rules);
    const rules = isMulti
        ? condition.rules
        : condition?.option ? [{ option: condition.option, operator: 'eq', equals: condition.equals }] : [];

    function applyRules(nextRules, nextMatch = condition?.match ?? 'all') {
        const valid = nextRules.filter((r) => r.option && r.equals);
        if (!valid.length) { onCondition?.(null); return; }
        if (valid.length === 1 && (valid[0].operator ?? 'eq') === 'eq' && nextMatch === 'all') {
            onCondition?.({ step_id: step.id, option: valid[0].option, equals: valid[0].equals });
            return;
        }
        onCondition?.({
            step_id: step.id,
            match: nextMatch,
            rules: valid.map((r) => ({ option: r.option, equals: r.equals, operator: r.operator ?? 'eq' })),
        });
    }

    const currentOpt = optMap.get(condition?.option);

    return (
        <div className="rd2-card">
            <div className="rd2-card-h">
                <div className="rd2-grow"><h3>适用选配条件</h3><p>控制本工序在哪些产品选配下生效</p></div>
                {condition && !readOnly && (
                    <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={() => onCondition?.(null)}>清除条件</button>
                )}
            </div>
            <div className="rd2-card-b rd2-stack" style={{ gap: 10 }}>
                {!isMulti && rules.length <= 1 ? (
                    <div className="rd2-grid-2">
                        <div className="rd2-field">
                            <label>适用选配项</label>
                            <select
                                className="rd2-select rd2-input-sm"
                                disabled={readOnly}
                                value={condition?.option ?? ''}
                                onChange={(e) => {
                                    const next = optMap.get(e.target.value);
                                    onCondition?.(next ? { step_id: step.id, option: next.id, equals: next.selected ?? next.values?.[0]?.id ?? '' } : null);
                                }}
                            >
                                <option value="">所有产品配置</option>
                                {options.map((o) => <option key={o.id} value={o.id}>{o.label || o.id}</option>)}
                            </select>
                        </div>
                        {currentOpt && (
                            <div className="rd2-field">
                                <label>适用选配值</label>
                                <div className="rd2-row">
                                    <select
                                        className="rd2-select rd2-input-sm"
                                        disabled={readOnly}
                                        value={condition.equals ?? ''}
                                        onChange={(e) => onCondition?.({ ...condition, equals: e.target.value })}
                                    >
                                        {(currentOpt.values ?? []).map((v) => <option key={v.id} value={v.id}>{v.label || v.id}</option>)}
                                    </select>
                                    {!readOnly && (
                                        <button
                                            type="button"
                                            className="rd2-btn rd2-btn-ghost rd2-btn-xs"
                                            onClick={() => onCondition?.({
                                                step_id: step.id, match: 'all',
                                                rules: [{ option: condition.option, operator: 'eq', equals: condition.equals }],
                                            })}
                                        >多条件</button>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                ) : (
                    <>
                        <div className="rd2-field">
                            <label>条件匹配方式</label>
                            <div className="rd2-seg">
                                {[['all', '全部满足 (AND)'], ['any', '任一满足 (OR)']].map(([v, t]) => (
                                    <button key={v} type="button" disabled={readOnly} {...buttonHint(t, readOnly && '工序条件只读')} className={(condition?.match ?? 'all') === v ? 'on' : ''}
                                        onClick={() => applyRules(rules, v)}>{t}</button>
                                ))}
                            </div>
                        </div>
                        {rules.map((rule, idx) => {
                            const opt = optMap.get(rule.option) ?? options[0];
                            const upd = (ch) => applyRules(rules.map((r, i) => (i === idx ? { ...r, ...ch } : r)));
                            return (
                                <div key={idx} className="rd2-row" style={{ gap: 6 }}>
                                    <select className="rd2-select rd2-input-sm" disabled={readOnly} value={rule.option}
                                        onChange={(e) => {
                                            const nOpt = optMap.get(e.target.value);
                                            upd({ option: e.target.value, equals: nOpt?.selected ?? nOpt?.values?.[0]?.id ?? '' });
                                        }}>
                                        {options.map((o) => <option key={o.id} value={o.id}>{o.label || o.id}</option>)}
                                    </select>
                                    <select className="rd2-select rd2-input-sm" style={{ width: 92 }} disabled={readOnly} value={rule.operator ?? 'eq'}
                                        onChange={(e) => upd({ operator: e.target.value })}>
                                        <option value="eq">等于</option>
                                        <option value="neq">不等于</option>
                                    </select>
                                    <select className="rd2-select rd2-input-sm" disabled={readOnly} value={rule.equals}
                                        onChange={(e) => upd({ equals: e.target.value })}>
                                        {(opt?.values ?? []).map((v) => <option key={v.id} value={v.id}>{v.label || v.id}</option>)}
                                    </select>
                                    {!readOnly && (
                                        <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" {...buttonHint('删除条件')} onClick={() => applyRules(rules.filter((_, i) => i !== idx))}>
                                            <Trash2 size={13} />
                                        </button>
                                    )}
                                </div>
                            );
                        })}
                        {!readOnly && rules.length < 12 && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-ghost rd2-btn-xs"
                                style={{ alignSelf: 'flex-start' }}
                                onClick={() => applyRules([...rules, { option: options[0].id, operator: 'eq', equals: options[0].selected ?? options[0].values?.[0]?.id ?? '' }])}
                            >
                                <Plus size={12} />增加一条规则
                            </button>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}

/* ---------- Main Step Studio Drawer ---------- */
export default function StepStudioDrawer({
    step: propStep,
    revisionId,
    design,
    data,
    issues = [],
    serverProblems = [],
    tab = 'actions',
    readOnly = false,
    canEditQuality = !readOnly,
    canEditEhs = !readOnly,
    canEditTools = !readOnly,
    busy = false,
    onTabChange,
    onClose,
    onSelectStep,
    onChangeStep,
    onRenameStep,
    onCondition,
    onConnectEdge,
    onRemoveEdge,
    onCopyStep,
    onSaveTemplate,
    onRequestDeleteStep,
    onUpdateBom,
    onOpenBomForStep,
    onOverlayChange,
    onToast,
    nameInputRef,
    onResizeWidth,
}) {
    const [selActId, setSelActId] = useState(null);
    const [pickerState, setPickerState] = useState({ open: false, at: null });
    const [inspModalActId, setInspModalActId] = useState(null);
    const [coopPop, setCoopPop] = useState(null); // { actId, anchorRect }
    const [combo, setCombo] = useState(null);
    const [preferredBindingMode, setPreferredBindingMode] = useState('capability');
    const [staffingOpen, setStaffingOpen] = useState(() => hasStaffingConfig(propStep));
    const [menu, setMenu] = useState(null);
    const [codeError, setCodeError] = useState('');
    const [customPpe, setCustomPpe] = useState('');
    const [customCert, setCustomCert] = useState('');
    const [customCross, setCustomCross] = useState('');
    const [dragActIdx, setDragActIdx] = useState(null);
    const [overActIdx, setOverActIdx] = useState(null);
    const [closingStep, setClosingStep] = useState(null);
    const drawerRef = useRef(null);
    const lastStepRef = useRef(null);
    const closeTimerRef = useRef(null);

    useEffect(() => {
        clearTimeout(closeTimerRef.current);
        if (propStep) {
            lastStepRef.current = propStep;
            setClosingStep(null);
        } else if (lastStepRef.current) {
            setClosingStep(lastStepRef.current);
            closeTimerRef.current = setTimeout(() => {
                setClosingStep(null);
                lastStepRef.current = null;
            }, 300);
        }
        return () => clearTimeout(closeTimerRef.current);
    }, [propStep]);

    useEffect(() => {
        onOverlayChange?.(Boolean(pickerState.open || inspModalActId));
        return () => onOverlayChange?.(false);
    }, [pickerState.open, inspModalActId, onOverlayChange]);

    const actionsCatalog = data?.actions ?? [];
    const catalogMap = useMemo(() => new Map(actionsCatalog.map((a) => [a.id, a])), [actionsCatalog]);
    const steps = design?.steps ?? [];
    const edges = design?.graph?.edges ?? [];
    const sortedSteps = useMemo(() => [...steps].sort((a, b) => (a.number ?? 9999) - (b.number ?? 9999)), [steps]);
    const bomRows = useMemo(() => resolvedBomRows(design, data), [design, data]);
    const frozen = useMemo(() => data?.published?.steps?.find((item) => item.id === propStep?.id), [data?.published, propStep?.id]);

    useEffect(() => {
        setCodeError('');
        setCombo(null);
        setPreferredBindingMode(propStep?.station_id && !propStep?.capability_id ? 'station' : 'capability');
        setMenu(null);
        setCoopPop(null);
        setInspModalActId(null);
        if (propStep) {
            setSelActId((prev) => (propStep.actions?.some((a) => a.id === prev) ? prev : propStep.actions?.[0]?.id ?? null));
            setStaffingOpen(hasStaffingConfig(propStep));
        }
    }, [propStep?.id]);

    // Resize drawer left edge drag
    function startResize(e) {
        if (e.button !== 0) return;
        e.preventDefault();
        const sx = e.clientX;
        const w0 = drawerRef.current?.offsetWidth || 720;
        const studio = drawerRef.current?.closest('.rd2-studio');
        studio?.classList.add('resizing');
        const onMove = (ev) => {
            const w = Math.min(Math.max(520, w0 + (sx - ev.clientX)), Math.max(560, window.innerWidth - 340));
            onResizeWidth?.(w);
        };
        const onUp = () => {
            studio?.classList.remove('resizing');
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
        };
        document.addEventListener('mousemove', onMove);
        document.addEventListener('mouseup', onUp);
    }

    const isOpen = Boolean(propStep);
    const step = propStep ?? closingStep;
    const inspAct = step?.actions?.find((a) => a.id === inspModalActId);
    // Keep unsaved inspection changes when a toast or the outer canvas re-renders.
    const inspActParams = useMemo(() => {
        if (!inspAct) return null;
        if (frozen && data?.selected_version !== 0) {
            const published = frozen.actions?.find((a) => a.id === inspAct.id);
            if (published) return published.parameters;
        }
        return { ...(catalogMap.get(inspAct.action_version_id)?.parameters ?? {}), ...(inspAct.parameters ?? {}) };
    }, [inspAct, frozen, data?.selected_version, catalogMap]);

    if (!step) {
        return (
            <>
                <aside ref={drawerRef} className="rd2-drawer rd-inspector" aria-label="工序属性" aria-hidden="true" />
            </>
        );
    }

    const stepIndex = sortedSteps.findIndex((item) => item.id === step.id);
    const waitReason = busy ? '正在处理，请稍候' : '';
    const readOnlyReason = waitReason || (readOnly && '当前工序结构只读');
    const qualityReason = waitReason || (!canEditQuality && '当前质量配置只读');
    const stepById = new Map(steps.map((s) => [s.id, s]));
    const stepBom = bomRows.filter((b) => b.stepId === step.id);
    const bindBom = stepBom.filter((b) => b.mode === 'factory_bind');
    const preIssuedHere = bomRows.filter((b) => b.issueStepId === step.id && b.stepId && b.stepId !== step.id);
    const allowedIssueSteps = validIssueSteps(design, step.id, catalogMap);
    const allowedIssueIds = new Set(allowedIssueSteps.map((s) => s.id));
    const stepIss = issues.filter((it) => it.go?.step === step.id);
    const stepActions = step.actions ?? [];
    const stations = (data?.stations ?? []).filter(isActive);
    const lineStations = design?.line_id ? stations.filter((st) => Number(st.line_id) === Number(design.line_id)) : stations;
    const capabilities = (data?.capabilities ?? []).filter(isActive);
    const lineCapabilities = capabilities.filter((cap) => lineStations.some((st) =>
        (st.capability_ids == null && st.workstation_type_id == null)
        || Number(st.workstation_type_id) === Number(cap.id)
        || listIds(st.capability_ids).some((id) => Number(id) === Number(cap.id))));
    const taskOptions = { lineStations, stations, lineCapabilities, capabilities, readOnly };
    const defaultBinding = hasId(lineStations, step.station_id) ? { station: step.station_id }
        : hasId(lineCapabilities, step.capability_id) ? { capability_id: step.capability_id }
            : { station: lineStations[0]?.id ?? null };
    const currentStation = (data?.stations ?? []).find((st) => Number(st.id) === Number(step.station_id));
    const currentCap = (data?.capabilities ?? []).find((c) => Number(c.id) === Number(step.capability_id));
    const bindingMode = step.capability_id ? 'capability' : step.station_id ? 'station' : preferredBindingMode;
    const bindingDisplay = currentCap ? `能力 · ${currentCap.name}` : currentStation ? `工位 · ${currentStation.name}` : '';
    const linesById = new Map((data?.lines ?? []).map((l) => [Number(l.id), l.name]));

    const isDeviceTest = (action) => resolveActionKind(action, catalogMap) === 'device_test';
    const hasTestReport = (actions) => actions.some((a) => isDeviceTest(a) && a.test_report?.mode);
    const patch = (changes) => onChangeStep?.((curr) => {
        const fields = typeof changes === 'function' ? changes(curr) : changes;
        const next = { ...curr, ...fields };
        if (!readOnly && next.quality_disposition && fields.actions && curr.actions?.some(isDeviceTest) && !hasTestReport(fields.actions)) {
            delete next.quality_disposition;
        }
        return next;
    });
    const patchClean = (key, val) => onChangeStep?.((curr) => omitEmpty(curr, key, val));

    const updateAction = (actId, changes) => patch((curr) => ({
        actions: (curr.actions ?? []).map((a) => (a.id === actId ? { ...a, ...(typeof changes === 'function' ? changes(a) : changes) } : a)),
    }));
    const setActionParam = (actId, key, val) => updateAction(actId, (a) => {
        const ver = catalogMap.get(a.action_version_id);
        return { parameters: { ...(ver?.parameters ?? {}), ...(a.parameters ?? {}), [key]: val } };
    });

    function addActionByKind(kind, at = null) {
        if (readOnly && !(canEditQuality && kind === 'inspection_sheet')) return;
        const why = canAddAction(kind, step, design, actionsCatalog);
        if (why) { onToast?.(why, 'warn'); return; }
        const version = latestActionVersionForKind(actionsCatalog, kind);
        const entry = createActionEntry(kind, version);
        const next = [...stepActions];
        const insertAt = at == null ? next.filter((a) => !ACTION_CATALOG[resolveActionKind(a, catalogMap)]?.pin).length : at;
        next.splice(insertAt, 0, entry);
        const ordered = readOnly ? next : orderPinnedActions(next, catalogMap);
        patch({ actions: ordered });
        setSelActId(entry.id);
        setPickerState({ open: false, at: null });
        onToast?.(`已添加「${resolveActionMeta(kind).name}」`, 'ok', true);
        if (kind === 'inspection_sheet') {
            setTimeout(() => setInspModalActId(entry.id), 120);
        }
    }

    function applyScene(scene) {
        if (readOnly) return;
        const keep = [...stepActions];
        const next = [];
        const skipped = [];
        const tempDesign = { ...design, steps: steps.map((s) => (s.id === step.id ? { ...s, actions: [] } : s)) };
        for (const kind of scene.kinds) {
            const existing = keep.find((a) => resolveActionKind(a, catalogMap) === kind);
            if (existing) {
                next.push(existing);
                continue;
            }
            const why = canAddAction(kind, { ...step, actions: next }, tempDesign, actionsCatalog);
            if (why) {
                skipped.push(resolveActionMeta(kind).name);
                continue;
            }
            const version = latestActionVersionForKind(actionsCatalog, kind);
            if (version) next.push(createActionEntry(kind, version));
            else skipped.push(resolveActionMeta(kind).name);
        }
        const ordered = orderPinnedActions(next, catalogMap);
        patch({ actions: ordered });
        setSelActId(ordered[0]?.id ?? null);
        onToast?.(
            `已套用「${scene.name}」${skipped.length ? `，跳过：${skipped.join('、')}` : ''}`,
            skipped.length ? 'warn' : 'ok',
            true,
        );
    }

    function moveAction(from, to) {
        if (readOnly || to < 0 || to >= stepActions.length || from === to) return;
        const targetKind = resolveActionKind(stepActions[to], catalogMap);
        if (ACTION_CATALOG[targetKind]?.pin) return;
        const next = [...stepActions];
        const [item] = next.splice(from, 1);
        next.splice(to, 0, item);
        patch({ actions: orderPinnedActions(next, catalogMap) });
    }

    function removeAction(actId) {
        const target = stepActions.find((a) => a.id === actId);
        if (readOnly) {
            if (!canEditQuality || !target || resolveActionKind(target, catalogMap) !== 'inspection_sheet') return;
            if (steps.some((s) => s.actions?.some((a) => a.depends_on?.includes(actId)))) {
                onToast?.('其他动作仍依赖此检验表，请先联系工艺工程师调整依赖。', 'warn');
                return;
            }
        }
        const remaining = stepActions.filter((a) => a.id !== actId);
        patch({
            actions: remaining,
            ...(!canRouteFailure(remaining, catalogMap) ? { failure_routing: undefined } : {}),
        });
        if (selActId === actId) setSelActId(remaining[0]?.id ?? null);
        const kind = target ? resolveActionKind(target, catalogMap) : '';
        onToast?.(`已移除「${resolveActionMeta(kind).name}」`, 'ok', true);
    }

    function openStationOrCapPicker(anchorEl, onlyMode = null) {
        if (readOnly) return;
        const items = [];
        if (!onlyMode || onlyMode === 'capability') {
            capabilities.forEach((c) => {
                items.push({
                    v: `cap:${c.id}`,
                    g: '按工位设备能力（多工位并行分流推荐）',
                    main: c.name,
                    sub: c.code || `能力 #${c.id}`,
                    q: `${c.code ?? ''} ${c.name}`,
                    av: <span className="rd2-mat-av" style={{ background: 'var(--rd-teal-50)', color: 'var(--rd-teal-700)' }}><Layers size={14} /></span>,
                });
            });
        }
        if (!onlyMode || onlyMode === 'station') {
            lineStations.forEach((st) => {
                items.push({
                    v: `st:${st.id}`,
                    g: `具体工位 · ${linesById.get(Number(st.line_id)) || '产线工位'}`,
                    main: st.name,
                    sub: st.code || `工位 #${st.id}`,
                    q: `${st.code ?? ''} ${st.name}`,
                    av: <span className="rd2-mat-av" style={{ background: 'var(--rd-surface-3)', color: 'var(--rd-ink-3)' }}><MapPin size={14} /></span>,
                });
            });
        }
        const curVal = step.capability_id ? `cap:${step.capability_id}` : step.station_id ? `st:${step.station_id}` : '';
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: Math.max(340, anchorEl.offsetWidth || 340),
            placeholder: onlyMode === 'station' ? '搜索具体工位名称 / 编码…'
                : onlyMode === 'capability' ? '搜索工位设备能力名称 / 编码…'
                    : '搜索工位或设备能力名称 / 编码…',
            value: curVal,
            items,
            onPick: (v) => {
                const [kind, rawId] = String(v).split(':');
                const num = Number(rawId);
                setPreferredBindingMode(kind === 'cap' ? 'capability' : 'station');
                if (kind === 'cap') patch({ capability_id: num, station_id: null });
                else patch({ station_id: num, capability_id: null });
                onToast?.('已更新作业工位配置');
            },
        });
    }

    function openPreIssuedCombo(anchorEl) {
        if (readOnly) return;
        const candidates = bomRows.filter((b) => {
            if (!b.stepId || b.stepId === step.id || b.mode === 'supplier_provided') return false;
            const originId = b.issueStepId ?? b.stepId;
            return allowedIssueIds.has(originId);
        });
        const items = candidates.map((b) => {
            const originId = b.issueStepId ?? b.stepId;
            const origin = stepById.get(originId);
            const originLabel = origin ? `工序 ${origin.number ?? '—'} · ${origin.name || origin.id}` : originId;
            const modeHint = b.mode === 'factory_consumable' ? '原仅发料 → 改为本工序绑码' : '原已领料 → 延后至本工序绑码';
            return {
                v: b.uid,
                g: originLabel,
                main: b.name,
                sub: `${b.code || '—'} · ×${b.qty || '1'} · ${modeHint}`,
                badge: <TrackBadge track={b.effectiveCaptureMode} />,
                q: `${b.code} ${b.name} ${origin?.number ?? ''} ${origin?.name ?? ''}`,
                av: <MatAvatar track={b.trackingType} />,
            };
        });
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: 400,
            placeholder: '搜索前序工序已领物料（保留前序领料，在本工序绑码）…',
            items,
            emptyText: '前序工序暂未配置可绑定的领料物料，请先在前序工序添加物料',
            onPick: (uid) => {
                const target = candidates.find((b) => b.uid === uid);
                if (!target) return;
                const origin = stepById.get(target.issueStepId ?? target.stepId);
                onUpdateBom?.('adoptPreIssued', { uid, bindStepId: step.id });
                onToast?.(
                    `已选用「${target.name}」在本工序绑码（仍在工序 ${origin?.number ?? target.stepId} 领料出库）`,
                    'ok',
                    true,
                );
            },
        });
    }

    function openIssueStepPicker(anchorEl, row) {
        if (readOnly || !row?.stepId || row.mode === 'supplier_provided') return;
        const candidates = validIssueSteps(design, row.stepId, catalogMap);
        const items = [
            {
                v: '__same__',
                g: '默认',
                main: '在本工序领料（不提前领料）',
                sub: '发料单与绑码都在当前安装工序',
                q: '默认 本工序 取消 清除 不提前',
            },
            ...candidates.map((s) => ({
                v: s.id,
                g: '可选前置领料工序',
                main: `工序 ${s.number ?? '—'} · ${s.name || s.id}`,
                sub: s.responsible ? `发料到 ${s.responsible}，到本工序再绑码` : '前序工序领料出库，到本工序再绑码',
                q: `${s.number ?? ''} ${s.name ?? ''} ${s.id}`,
            })),
        ];
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: 360,
            placeholder: '选择提前领料工序…',
            items,
            onPick: (val) => {
                const nextIssueId = val === '__same__' ? null : val;
                onUpdateBom?.('setIssueStep', { uids: [row.uid], issueStepId: nextIssueId });
                if (nextIssueId) {
                    const src = stepById.get(nextIssueId);
                    onToast?.(`「${row.name}」已设为在工序 ${src?.number ?? nextIssueId} 提前领料`, 'ok', true);
                } else {
                    onToast?.(`「${row.name}」已恢复为在安装工序领料`, 'ok', true);
                }
            },
        });
    }

    function openAddMaterialCombo(anchorEl) {
        if (readOnly) return;
        const items = [];
        const stepMap = new Map(steps.map((s) => [s.id, s]));
        bomRows.filter((b) => !b.stepId).forEach((b) => {
            items.push({
                v: `row:${b.uid}`, g: '未分配工序', main: b.name,
                sub: `${b.code || '—'} · 用量 ${b.qty || '1'}`,
                badge: <TrackBadge track={b.trackingType} />,
                q: `${b.code} ${b.name}`, av: <MatAvatar track={b.trackingType} />,
            });
        });
        bomRows.filter((b) => b.stepId && b.stepId !== step.id).forEach((b) => {
            const other = stepMap.get(b.stepId);
            items.push({
                v: `row:${b.uid}`, g: '其他工序（选中后移到本工序）', main: b.name,
                sub: `${b.code || '—'} · 当前在 ${other?.number ?? ''} ${other?.name ?? b.stepId}`,
                badge: <TrackBadge track={b.trackingType} />,
                q: `${b.code} ${b.name}`, av: <MatAvatar track={b.trackingType} />,
            });
        });
        if (design.source === 'trial') {
            const existingIds = new Set(bomRows.map((b) => b.materialId).filter(Boolean));
            (data?.materials ?? []).filter((m) => !existingIds.has(Number(m.id))).forEach((m) => {
                items.push({
                    v: `mat:${m.id}`, g: 'BOM 外物料（新增到试制 BOM）', main: m.name,
                    sub: materialOptionLabel(m), badge: <TrackBadge track={m.tracking_type ?? 'none'} />,
                    q: `${m.code} ${m.name}`, av: <MatAvatar track={m.tracking_type ?? 'none'} />,
                });
            });
        }
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: Math.max(360, anchorEl.offsetWidth || 360),
            placeholder: '输入物料编码或名称，添加到本工序…',
            items,
            onPick: (val) => {
                if (val.startsWith('row:')) {
                    const uid = val.slice(4);
                    const target = bomRows.find((b) => b.uid === uid);
                    if (target) {
                        onUpdateBom?.('assign', { uids: [uid], stepId: step.id });
                        onToast?.(`已将「${target.name}」分配到工序 ${step.number ?? step.id}`, 'ok', true);
                    }
                } else if (val.startsWith('mat:')) {
                    const matId = Number(val.slice(4));
                    const m = (data?.materials ?? []).find((x) => Number(x.id) === matId);
                    if (m) {
                        onUpdateBom?.('addTrial', { material: m, stepId: step.id });
                        onToast?.(`已新增「${m.name}」并分配到工序 ${step.number ?? step.id}`, 'ok', true);
                    }
                }
            },
        });
    }

    function openConnCombo(anchorEl, dir) {
        if (readOnly) return;
        const items = sortedSteps.filter((x) => x.id !== step.id).map((x) => {
            const edge = dir === 'out' ? { from: step.id, to: x.id } : { from: x.id, to: step.id };
            const why = connectionProblem(steps, edges, edge);
            return {
                v: x.id, g: '', main: `${x.number ?? '—'} · ${x.name || x.id}`,
                sub: why || (x.responsible || '可连接'), dis: Boolean(why),
                q: `${x.number ?? ''} ${x.name ?? ''} ${x.id}`,
                av: <span className="rd2-mat-av rd2-mono" style={{ background: x.stage === 'offline' ? '#eaecf0' : 'var(--rd-ink)', color: x.stage === 'offline' ? '#475467' : '#fff', fontSize: 11, fontWeight: 700 }}>{x.number ?? '—'}</span>,
            };
        });
        setCombo({
            anchorRect: rectFromElement(anchorEl),
            width: 340,
            placeholder: dir === 'out' ? '连到哪道下游工序？' : '从哪道上游工序连过来？',
            items,
            onPick: (targetId) => {
                if (dir === 'out') onConnectEdge?.(step.id, targetId);
                else onConnectEdge?.(targetId, step.id);
            },
        });
    }

    function openActMoreMenu(anchorEl, action) {
        const kind = resolveActionKind(action, catalogMap, frozen);
        const versions = versionsForKind(actionsCatalog, kind);
        setMenu({
            anchorRect: rectFromElement(anchorEl, true),
            items: [
                ...(versions.length > 0 ? [
                    { label: '底层动作版本（高级）' },
                    ...versions.map((v, idx) => ({
                        t: `${v.code} · v${v.version}${idx === 0 ? '（最新）' : ''}`,
                        Icon: Hash,
                        on: Number(action.action_version_id) === Number(v.id),
                        onClick: () => {
                            if (readOnly) return;
                            updateAction(action.id, { action_version_id: v.id });
                            onToast?.(`已切换为 ${v.code} v${v.version}`);
                        },
                    })),
                ] : []),
                ...(kind === 'inspection_sheet' ? ['-', {
                    t: '全屏编辑检验表', Icon: Maximize2,
                    onClick: () => setInspModalActId(action.id),
                }] : []),
                ...(!readOnly ? ['-', {
                    t: '移除动作', Icon: Trash2, danger: true,
                    onClick: () => removeAction(action.id),
                }] : []),
            ],
        });
    }

    function openStepMoreMenu(anchorEl) {
        setMenu({
            anchorRect: rectFromElement(anchorEl, true),
            items: [
                ...(!readOnly ? [
                    { t: '复制此工序', Icon: Layers, onClick: () => onCopyStep?.(step.id) },
                    { t: '保存为工序模板', Icon: Layers, disabled: !stepActions.length || !step.name?.trim(),
                        title: !step.name?.trim() ? '请先填写工序名称' : !stepActions.length ? '请先添加作业动作' : undefined, onClick: () => onSaveTemplate?.(step) },
                    '-',
                    { t: '删除工序', Icon: Trash2, danger: true, r: 'Delete', onClick: () => onRequestDeleteStep?.(step.id) },
                ] : [{ label: (canEditQuality || canEditEhs || canEditTools) ? '协同维护模式（工序结构只读）' : '只读快照模式' }]),
            ],
        });
    }

    const missingBind = !readOnly && bindBom.length > 0 && !stepActions.some((a) => resolveActionKind(a, catalogMap) === 'material_bind');
    const inSteps = edges.filter((e) => e.to === step.id).map((e) => steps.find((s) => s.id === e.from)).filter(Boolean).sort((a, b) => (a.number ?? 0) - (b.number ?? 0));
    const outSteps = edges.filter((e) => e.from === step.id).map((e) => steps.find((s) => s.id === e.to)).filter(Boolean).sort((a, b) => (a.number ?? 0) - (b.number ?? 0));
    const priorNgSteps = validNgTargets(design, step.id, catalogMap);
    const supportsFailure = canRouteFailure(frozen?.actions ?? stepActions, catalogMap);
    const failureRouting = cleanFailureRouting(edges, step.id, step.failure_routing);
    const cascadeIds = cascadeStepIds(edges, step.id, failureRouting?.target_step_id);
    const cascadeSteps = steps.filter(({ id }) => cascadeIds.has(id));
    const tools = step.tools ?? [];
    const consumables = step.consumables ?? [];
    const ppeList = step.ppe ?? [];
    const allPpeChoices = [...new Set([...PPE_PRESETS, ...ppeList])];
    const certList = step.required_certifications ?? [];
    const crossList = step.cross_role_stations ?? [];

    const tabs = [
        ['actions', '作业动作', stepActions.length, stepIss.some((x) => x.go?.tab === 'actions' && x.lv === 'err')],
        ['mats', '本工序物料', stepBom.length, false],
        ['basic', '基础与工位', '', stepIss.some((x) => x.go?.tab === 'basic')],
        ['sop', 'SOP 与工装', (step.sop_media_ids?.length || ''), stepIss.some((x) => x.go?.tab === 'sop')],
    ];

    const coopAction = coopPop ? stepActions.find((a) => a.id === coopPop.actId) : null;

    return (
        <>
            <aside ref={drawerRef} className={`rd2-drawer ${isOpen ? 'open' : ''} rd-inspector`} aria-label="工序属性" aria-hidden={!isOpen}>
                <div className="rd2-dr-resize" onMouseDown={startResize} title="拖动调整面板宽度" />
                <div className="rd2-dr-head">
                    <div className="rd2-dr-row1">
                        <span className="rd2-dr-no">{step.number ?? '—'}</span>
                        <div className="rd2-dr-name">
                            <input
                                ref={nameInputRef}
                                id="rd2-step-name"
                                aria-label="当前工序标题"
                                className="rd2-input rd2-input-ghost"
                                disabled={readOnly}
                                value={step.name ?? ''}
                                placeholder="输入工序名称"
                                onChange={(e) => patch({ name: e.target.value })}
                            />
                        </div>
                        <div className="rd2-dr-nav">
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm" disabled={stepIndex <= 0}
                                {...buttonHint('上一道工序', stepIndex <= 0 && '已是第一道工序', '上一道工序 [')}
                                onClick={() => onSelectStep?.(sortedSteps[stepIndex - 1]?.id)}>
                                <ChevronLeft size={16} />
                            </button>
                            <span className="rd2-faint rd2-mono" style={{ fontSize: 11.5, minWidth: 38, textAlign: 'center' }}>
                                {stepIndex + 1} / {sortedSteps.length}
                            </span>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm" disabled={stepIndex >= sortedSteps.length - 1}
                                {...buttonHint('下一道工序', stepIndex >= sortedSteps.length - 1 && '已是最后一道工序', '下一道工序 ]')}
                                onClick={() => onSelectStep?.(sortedSteps[stepIndex + 1]?.id)}>
                                <ChevronRight size={16} />
                            </button>
                            <div className="rd2-divider-v" />
                            {!readOnly && (
                                <button type="button" className="rd2-btn rd2-btn-danger-ghost rd2-btn-icon rd2-btn-sm"
                                    onClick={() => onRequestDeleteStep?.(step.id)} title="删除工序（Delete）" aria-label="删除工序">
                                    <Trash2 size={15} />
                                </button>
                            )}
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm"
                                onClick={(e) => openStepMoreMenu(e.currentTarget)} title="更多" aria-label="工序更多操作">
                                <MoreHorizontal size={15} />
                            </button>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-sm"
                                disabled={busy} onClick={onClose} {...buttonHint('关闭工序属性', waitReason, '关闭（Esc）')}>
                                <X size={16} />
                            </button>
                        </div>
                    </div>

                    <div className="rd2-dr-meta">
                        <button type="button" className={`rd2-meta-btn ${bindingDisplay ? '' : 'warn'}`} disabled={readOnly}
                            {...buttonHint(bindingDisplay || '选择工位 / 能力', readOnlyReason)}
                            onClick={(e) => openStationOrCapPicker(e.currentTarget)}>
                            <MapPin size={12} />{bindingDisplay || '选择工位 / 能力'}<ChevronDown size={12} />
                        </button>
                        <button type="button" className="rd2-meta-btn" onClick={() => onTabChange?.('basic')}>
                            <User size={12} />{step.responsible || '未设岗位'}
                        </button>
                        <button type="button" className="rd2-meta-btn" onClick={() => onTabChange?.('basic')}>
                            {STEP_CLASSES[step.class ?? 'general'] ?? '一般'}工序
                        </button>
                        <button
                            type="button"
                            className="rd2-meta-btn"
                            disabled={readOnly}
                            {...buttonHint(step.stage === 'offline' ? '线下预装' : '在线工序', readOnlyReason, '点击切换在线 / 线下预装')}
                            onClick={() => patchClean('stage', step.stage === 'offline' ? null : 'offline')}
                        >
                            {step.stage === 'offline' ? '线下预装' : '在线工序'}
                        </button>
                        {failureRouting?.mode === 'route_back' && failureRouting.target_step_id && (
                            <button type="button" className="rd2-meta-btn" style={{ color: '#b42318' }} onClick={() => onTabChange?.('basic')}>
                                <RotateCcw size={12} />NG → {steps.find((s) => s.id === failureRouting.target_step_id)?.number ?? failureRouting.target_step_id}
                            </button>
                        )}
                    </div>

                    <div className="rd2-tabs" role="tablist" aria-label="工序编辑页签">
                        {tabs.map(([k, label, cnt, hasErr]) => (
                            <button
                                key={k}
                                type="button"
                                role="tab"
                                aria-selected={tab === k}
                                className={`rd2-tab ${tab === k ? 'on' : ''}`}
                                onClick={() => onTabChange?.(k)}
                            >
                                {label}
                                {cnt !== '' && <span className="rd2-count">{cnt}</span>}
                                {hasErr && <span className="rd2-tab-dot" title="有待处理的问题" />}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="rd2-dr-body">
                    {serverProblems.length > 0 && (
                        <div style={{ padding: '14px 18px 0' }}>
                            <div className="rd2-callout err" role="alert" style={{ marginBottom: 0 }}>
                                <AlertCircle size={16} style={{ flex: 'none' }} />
                                <div className="rd2-grow">
                                    {serverProblems.map((p, idx) => <div key={idx}>{p}</div>)}
                                </div>
                            </div>
                        </div>
                    )}

                    {/* TAB 1: ACTIONS */}
                    {tab === 'actions' && (
                        <div className="rd2-dr-pad">
                            {!readOnly && (
                                <div className="rd2-scenes">
                                    <span className="rd2-scenes-label"><Sparkles size={13} />一键套用</span>
                                    {ACTION_SCENES.map((sc) => {
                                        const Icon = sc.Icon;
                                        return (
                                            <button
                                                key={sc.key}
                                                type="button"
                                                className="rd2-scene"
                                                title={`${sc.kinds.map((k) => resolveActionMeta(k).name).join(' → ')}（替换当前动作，可撤销）`}
                                                onClick={() => applyScene(sc)}
                                            >
                                                <Icon size={13} />{sc.name}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}

                            {missingBind && (
                                <div className="rd2-callout warn">
                                    <AlertTriangle size={16} />
                                    <div className="rd2-grow">
                                        本工序有 <b>{bindBom.length} 个逐台绑码物料</b>（{bindBom.slice(0, 3).map((b) => b.name).join('、')}{bindBom.length > 3 ? ' 等' : ''}），但没有「物料扫码安装」动作，工人无法扫码装配。
                                    </div>
                                    <button type="button" className="rd2-btn rd2-btn-sm rd2-btn-dark" onClick={() => addActionByKind('material_bind')}>
                                        <Zap size={13} />一键补加
                                    </button>
                                </div>
                            )}

                            <div className="rd2-section-h" style={{ marginTop: 4 }}>
                                <h4>工位执行顺序</h4>
                                <span className="rd2-faint" style={{ fontSize: 11.5 }}>{stepActions.length} 个动作 · 工人按此顺序操作</span>
                                <span className="rd2-grow" />
                                {!readOnly && <span className="rd2-faint" style={{ fontSize: 11.5 }}>拖动左侧序号可调整顺序</span>}
                                {readOnly && canEditQuality && (
                                    <button type="button" className="rd2-btn rd2-btn-outline rd2-btn-xs" onClick={() => addActionByKind('inspection_sheet')}>
                                        <Plus size={12} />添加检验表
                                    </button>
                                )}
                            </div>

                            <div className="rd2-timeline">
                                {stepActions.map((action, idx) => {
                                    const kind = resolveActionKind(action, catalogMap, frozen);
                                    const meta = resolveActionMeta(kind);
                                    const grp = ACTION_GROUPS[meta.g] ?? ACTION_GROUPS.flow;
                                    const Icon = meta.Icon;
                                    const isSel = selActId === action.id;
                                    const isLast = idx === stepActions.length - 1;
                                    const moveDownReason = isLast ? '已是最后一个动作'
                                        : ACTION_CATALOG[resolveActionKind(stepActions[idx + 1], catalogMap)]?.pin ? '下一动作固定在末尾' : '';
                                    const isPinned = Boolean(meta.pin);
                                    const version = catalogMap.get(action.action_version_id);
                                    const params = frozen?.actions?.find((x) => x.id === action.id)?.parameters
                                        ?? { ...(version?.parameters ?? {}), ...(action.parameters ?? {}) };
                                    const [feeder] = action.parallel_preassembly ?? [];
                                    const signers = action.dual_sign ?? [];
                                    const supportsCoop = kind && !['order_preparation', 'unit_label_confirm'].includes(kind);
                                    const testReport = data?.selected_version > 0 ? frozen?.test_report ?? action.test_report : action.test_report;

                                    return (
                                        <div
                                            key={action.id}
                                            className={`rd2-tl-item ${isSel ? 'sel' : ''} ${isPinned ? 'pinned' : ''} ${dragActIdx === idx ? 'rd2-sorting' : ''} ${overActIdx === idx ? 'rd2-sort-over' : ''}`}
                                            draggable={!readOnly && !isPinned}
                                            onDragStart={() => setDragActIdx(idx)}
                                            onDragOver={(e) => {
                                                if (!isPinned) { e.preventDefault(); if (overActIdx !== idx) setOverActIdx(idx); }
                                            }}
                                            onDrop={(e) => {
                                                e.preventDefault();
                                                if (!isPinned && dragActIdx != null && dragActIdx !== idx) moveAction(dragActIdx, idx);
                                                setDragActIdx(null);
                                                setOverActIdx(null);
                                            }}
                                            onDragEnd={() => { setDragActIdx(null); setOverActIdx(null); }}
                                            onClick={() => setSelActId(action.id)}
                                        >
                                            <div className={`rd2-tl-dot ${isPinned || readOnly ? '' : 'rd2-sort-handle'}`} title={isPinned ? '固定在末尾' : '拖动调整顺序'}>
                                                {isPinned ? <Lock size={13} /> : idx + 1}
                                            </div>
                                            <div className="rd2-acard">
                                                <div className="rd2-ac-head">
                                                    <span className={`rd2-ac-ic ${grp.color}`}><Icon size={15} /></span>
                                                    <div className="rd2-ac-title">
                                                        <b>
                                                            {kind === 'inspection_sheet' ? (params.title || meta.name) : (version?.name || meta.name)}
                                                            {kind === 'material_bind' && <span className="rd2-faint" style={{ fontWeight: 500 }}>· {bindBom.length} 个绑码件</span>}
                                                            {kind === 'inspection_sheet' && <span className="rd2-faint" style={{ fontWeight: 500 }}>· {(params.items ?? []).length} 项</span>}
                                                            {isPinned && <span className="rd2-badge">固定末尾</span>}
                                                        </b>
                                                        <p>{meta.worker}</p>
                                                    </div>
                                                    <div className="rd2-ac-tools" onClick={(e) => e.stopPropagation()}>
                                                        {!readOnly && !isPinned && (
                                                            <>
                                                                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" disabled={idx === 0}
                                                                    {...buttonHint('上移动作', idx === 0 && '已是第一个动作', '上移')}
                                                                    onClick={() => moveAction(idx, idx - 1)}>
                                                                    <ChevronUp size={14} />
                                                                </button>
                                                                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs"
                                                                    disabled={Boolean(moveDownReason)} {...buttonHint('下移动作', moveDownReason, '下移')}
                                                                    onClick={() => moveAction(idx, idx + 1)}>
                                                                    <ChevronDown size={14} />
                                                                </button>
                                                            </>
                                                        )}
                                                        {!readOnly && supportsCoop && (
                                                            <button
                                                                type="button"
                                                                className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs"
                                                                title="协作：双签 / 并行预装"
                                                                aria-label="协作设置"
                                                                style={(signers.length || feeder) ? { color: 'var(--rd-indigo)' } : undefined}
                                                                onClick={(e) => {
                                                                    setSelActId(action.id);
                                                                    setCoopPop({ actId: action.id, anchorRect: rectFromElement(e.currentTarget, true) });
                                                                }}
                                                            >
                                                                <Users size={14} />
                                                            </button>
                                                        )}
                                                        <button
                                                            type="button"
                                                            className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs"
                                                            {...buttonHint('更多动作操作', readOnlyReason, '更多')}
                                                            disabled={readOnly}
                                                            onClick={(e) => openActMoreMenu(e.currentTarget, action)}
                                                        >
                                                            <MoreHorizontal size={14} />
                                                        </button>
                                                    </div>
                                                </div>

                                                {/* Action Body */}
                                                <div className="rd2-ac-body" onClick={(e) => e.stopPropagation()}>
                                                    {kind === 'material_bind' && (
                                                        bindBom.length > 0 ? (
                                                            <div className="rd2-mat-chips">
                                                                {bindBom.map((b) => {
                                                                    const issueStep = b.issueStepId ? stepById.get(b.issueStepId) : null;
                                                                    return (
                                                                        <span key={b.uid} className="rd2-mat-chip">
                                                                            <TrackBadge track={b.effectiveCaptureMode} />
                                                                            <span>{b.name}</span>
                                                                            <span className="rd2-mono rd2-faint">×{b.qty || '1'}</span>
                                                                            {issueStep && (
                                                                                readOnly ? (
                                                                                    <span className="rd2-badge rd2-b-amber" style={{ marginLeft: 2 }}>
                                                                                        工序{issueStep.number ?? '—'}领料
                                                                                    </span>
                                                                                ) : (
                                                                                    <button
                                                                                        type="button"
                                                                                        className="rd2-badge rd2-b-amber"
                                                                                        style={{ marginLeft: 2, border: 0, cursor: 'pointer' }}
                                                                                        title={`提前领料：工序 ${issueStep.number ?? '—'} ${issueStep.name || issueStep.id}（点击修改或取消）`}
                                                                                        onClick={(e) => openIssueStepPicker(e.currentTarget, b)}
                                                                                    >
                                                                                        工序{issueStep.number ?? '—'}领料
                                                                                    </button>
                                                                                )
                                                                            )}
                                                                        </span>
                                                                    );
                                                                })}
                                                                {!readOnly && allowedIssueSteps.length > 0 && (
                                                                    <button
                                                                        type="button"
                                                                        className="rd2-btn rd2-btn-soft rd2-btn-xs"
                                                                        onClick={(e) => openPreIssuedCombo(e.currentTarget)}
                                                                    >
                                                                        <Plus size={12} />选用前序已领物料
                                                                    </button>
                                                                )}
                                                                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={() => onTabChange?.('mats')}>
                                                                    管理物料<ArrowRight size={12} />
                                                                </button>
                                                            </div>
                                                        ) : (
                                                            <div className="rd2-row" style={{ fontSize: 12, color: 'var(--rd-amber-700)', flexWrap: 'wrap', gap: 6 }}>
                                                                <Info size={14} />本工序还没有「逐台扫码绑定」的物料
                                                                {!readOnly && allowedIssueSteps.length > 0 && (
                                                                    <button
                                                                        type="button"
                                                                        className="rd2-btn rd2-btn-primary rd2-btn-xs"
                                                                        onClick={(e) => openPreIssuedCombo(e.currentTarget)}
                                                                    >
                                                                        <Plus size={12} />选用前序已领物料
                                                                    </button>
                                                                )}
                                                                <button type="button" className="rd2-btn rd2-btn-soft rd2-btn-xs" onClick={() => onTabChange?.('mats')}>去添加</button>
                                                            </div>
                                                        )
                                                    )}

                                                    {kind === 'inspection_sheet' && (
                                                        <>
                                                            {(params.items ?? []).length > 0 ? (
                                                                <table className="rd2-mini-table">
                                                                    <thead>
                                                                        <tr>
                                                                            <th style={{ width: 28 }}>#</th>
                                                                            <th>检验项</th>
                                                                            <th>判定标准</th>
                                                                            <th style={{ width: 64 }}>拍照</th>
                                                                            <th style={{ width: 56 }}>专检</th>
                                                                        </tr>
                                                                    </thead>
                                                                    <tbody>
                                                                        {(params.items ?? []).slice(0, isSel ? 99 : 4).map((it, k) => (
                                                                            <tr key={it.id ?? k}>
                                                                                <td className="rd2-faint rd2-mono">{k + 1}</td>
                                                                                <td style={{ fontWeight: 600, color: 'var(--rd-ink)' }}>{it.label || '未命名'}</td>
                                                                                <td>{stdSummary(it)}</td>
                                                                                <td>{photoBadge(it.photo_policy)}</td>
                                                                                <td>{it.ipqc_verify ? <span className="rd2-badge rd2-b-teal">IPQC</span> : <span className="rd2-faint">—</span>}</td>
                                                                            </tr>
                                                                        ))}
                                                                        {!isSel && (params.items ?? []).length > 4 && (
                                                                            <tr><td colSpan={5} className="rd2-faint">还有 {(params.items ?? []).length - 4} 项…</td></tr>
                                                                        )}
                                                                    </tbody>
                                                                </table>
                                                            ) : (
                                                                <div className="rd2-faint" style={{ fontSize: 12 }}>
                                                                    {canEditQuality ? '尚未添加检验项，点击「全屏编辑」配置' : '尚未添加检验项'}
                                                                </div>
                                                            )}
                                                            <div className="rd2-row" style={{ marginTop: 8, flexWrap: 'wrap' }}>
                                                                <button type="button" className="rd2-btn rd2-btn-outline rd2-btn-xs" onClick={() => setInspModalActId(action.id)}>
                                                                    <Maximize2 size={12} />{canEditQuality ? '全屏编辑' : '查看检验表'}
                                                                </button>
                                                                {readOnly && canEditQuality && (
                                                                    <button type="button" className="rd2-btn rd2-btn-danger-ghost rd2-btn-xs" onClick={() => removeAction(action.id)}>
                                                                        <Trash2 size={12} />移除检验表
                                                                    </button>
                                                                )}
                                                                <span className="rd2-faint" style={{ fontSize: 11.5 }}>
                                                                    签认：{params.sign_policy === 'both' ? '自检 + 互检' : params.sign_policy === 'self' ? '仅自检' : params.sign_policy === 'mutual' ? '仅互检' : '无'}
                                                                    {params.supervisor_sign ? ' · 主管三级签认' : ''}
                                                                </span>
                                                            </div>
                                                        </>
                                                    )}

                                                    {(kind === 'check_item' || kind === 'record_field') && (
                                                        isSel && !readOnly ? (
                                                            <div className="rd2-field">
                                                                <label>{kind === 'check_item' ? '工人需要确认的内容' : '记录字段名称'}</label>
                                                                <input
                                                                    className="rd2-input rd2-input-sm"
                                                                    maxLength={100}
                                                                    value={params.label ?? ''}
                                                                    placeholder={kind === 'check_item' ? '例如：保护接地端子紧固并划防松线' : '例如：气密测试台编号'}
                                                                    onChange={(e) => setActionParam(action.id, 'label', e.target.value)}
                                                                />
                                                            </div>
                                                        ) : (
                                                            <div style={{ fontSize: 12.5, color: 'var(--rd-ink-2)' }}>
                                                                {kind === 'check_item' ? '确认' : '记录'}「{params.label || '未填写内容'}」
                                                            </div>
                                                        )
                                                    )}

                                                    {(kind === 'instruction' || kind === 'order_preparation') && (
                                                        <div className="rd2-stack" style={{ gap: 8 }}>
                                                            {isSel && !readOnly ? (
                                                                <div className="rd2-field">
                                                                    <label>{kind === 'instruction' ? '作业指导要点' : '工单准备核对内容'}</label>
                                                                    <textarea
                                                                        className="rd2-textarea"
                                                                        rows={3}
                                                                        maxLength={4000}
                                                                        value={params.text ?? ''}
                                                                        placeholder={kind === 'instruction' ? '输入每行作业要点…' : '输入开工前整批核对要点…'}
                                                                        onChange={(e) => setActionParam(action.id, 'text', e.target.value)}
                                                                    />
                                                                </div>
                                                            ) : (
                                                                <div className="rd2-row" style={{ fontSize: 12.5, color: 'var(--rd-ink-2)', flexWrap: 'wrap' }}>
                                                                    <span className="rd2-badge">
                                                                        {(params.text ?? '').split('\n').filter((l) => l.trim()).length} 条要点
                                                                    </span>
                                                                    {kind === 'instruction' && (
                                                                        <>
                                                                            <span className={`rd2-badge ${(step.sop_media_ids?.length) ? '' : 'rd2-b-amber'}`}>
                                                                                <Image size={12} />{(step.sop_media_ids ?? []).length} 张 SOP 图
                                                                            </span>
                                                                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={() => onTabChange?.('sop')}>
                                                                                编辑图片与工装<ArrowRight size={12} />
                                                                            </button>
                                                                        </>
                                                                    )}
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}

                                                    {kind === 'device_test' && (
                                                        <div className="rd2-stack" style={{ gap: 8 }}>
                                                            <div className="rd2-row" style={{ flexWrap: 'wrap' }}>
                                                                <div className="rd2-seg">
                                                                    {[['', '沿用设备结果'], ['device', '设备上报'], ['manual', '获准手录']].map(([v, t]) => (
                                                                        <button
                                                                            key={v}
                                                                            type="button"
                                                                            disabled={readOnly}
                                                                            {...buttonHint(t, readOnlyReason)}
                                                                            className={(testReport?.mode ?? '') === v ? 'on' : ''}
                                                                            onClick={() => {
                                                                                if (!v) updateAction(action.id, { test_report: null });
                                                                                else updateAction(action.id, { test_report: { ...(testReport ?? {}), mode: v, min_reports: testReport?.min_reports ?? 1 } });
                                                                            }}
                                                                        >{t}</button>
                                                                    ))}
                                                                </div>
                                                                {testReport?.mode && (
                                                                    <label className="rd2-row" style={{ fontSize: 12, gap: 6 }}>
                                                                        <span className="rd2-muted">最少报告份数</span>
                                                                        <IntegerDraftInput
                                                                            className="rd2-input rd2-input-sm rd2-mono"
                                                                            style={{ width: 58 }} min={1} max={20} disabled={readOnly}
                                                                            value={testReport.min_reports ?? 1}
                                                                            onChange={(min_reports) => updateAction(action.id, { test_report: { ...testReport, min_reports } })}
                                                                        />
                                                                    </label>
                                                                )}
                                                            </div>
                                                            {testReport?.mode && (
                                                                <>
                                                                    {(testReport.measurements ?? []).length > 0 && (
                                                                        <table className="rd2-mini-table">
                                                                            <thead>
                                                                                <tr><th>测项标识</th><th style={{ width: 70 }}>下限</th><th style={{ width: 70 }}>上限</th><th style={{ width: 64 }}>单位</th>{!readOnly && <th style={{ width: 32 }} />}</tr>
                                                                            </thead>
                                                                            <tbody>
                                                                                {(testReport.measurements ?? []).map((m, mi) => {
                                                                                    const setM = (k, v) => updateAction(action.id, {
                                                                                        test_report: {
                                                                                            ...testReport,
                                                                                            measurements: testReport.measurements.map((x, j) => (j === mi ? { ...x, [k]: v } : x)),
                                                                                        },
                                                                                    });
                                                                                    return (
                                                                                        <tr key={mi}>
                                                                                            <td style={{ padding: 3 }}><input className="rd2-input rd2-input-sm rd2-input-ghost" disabled={readOnly} value={m.id ?? ''} placeholder="如 绝缘电阻" onChange={(e) => setM('id', e.target.value)} /></td>
                                                                                            <td style={{ padding: 3 }}><input className="rd2-input rd2-input-sm rd2-input-ghost rd2-mono" disabled={readOnly} value={m.min ?? ''} placeholder="—" onChange={(e) => setM('min', e.target.value)} /></td>
                                                                                            <td style={{ padding: 3 }}><input className="rd2-input rd2-input-sm rd2-input-ghost rd2-mono" disabled={readOnly} value={m.max ?? ''} placeholder="—" onChange={(e) => setM('max', e.target.value)} /></td>
                                                                                            <td style={{ padding: 3 }}><input className="rd2-input rd2-input-sm rd2-input-ghost" disabled={readOnly} value={m.unit ?? ''} placeholder="单位" onChange={(e) => setM('unit', e.target.value)} /></td>
                                                                                            {!readOnly && (
                                                                                                <td style={{ padding: 3 }}>
                                                                                                    <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" {...buttonHint('删除测项')} onClick={() => updateAction(action.id, {
                                                                                                        test_report: { ...testReport, measurements: testReport.measurements.filter((_, j) => j !== mi) },
                                                                                                    })}><Trash2 size={12} /></button>
                                                                                                </td>
                                                                                            )}
                                                                                        </tr>
                                                                                    );
                                                                                })}
                                                                            </tbody>
                                                                        </table>
                                                                    )}
                                                                    {!readOnly && (testReport.measurements?.length ?? 0) < 50 && (
                                                                        <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" style={{ alignSelf: 'flex-start' }}
                                                                            onClick={() => updateAction(action.id, {
                                                                                test_report: { ...testReport, measurements: [...(testReport.measurements ?? []), { id: '' }] },
                                                                            })}>
                                                                            <Plus size={12} />添加测试测项
                                                                        </button>
                                                                    )}
                                                                </>
                                                            )}
                                                        </div>
                                                    )}

                                                    {kind === 'bind_final_sn' && (
                                                        <div className="rd2-row" style={{ fontSize: 12.5 }}>
                                                            <span className="rd2-muted">铭牌 SN 与整机码自动关联</span>
                                                            <label className="rd2-row" style={{ gap: 6, marginLeft: 8 }}>
                                                                <button type="button" className={`rd2-switch sm ${params.rescan ? 'on' : ''}`} disabled={readOnly}
                                                                    {...buttonHint('要求回扫核对', readOnlyReason)} aria-pressed={Boolean(params.rescan)}
                                                                    onClick={() => setActionParam(action.id, 'rescan', !params.rescan)} />
                                                                <span>要求回扫核对</span>
                                                            </label>
                                                        </div>
                                                    )}

                                                    {kind === 'unit_label_confirm' && (
                                                        <div className="rd2-row" style={{ fontSize: 12.5 }}>
                                                            <span className="rd2-badge rd2-b-green"><Check size={12} />首次打印整机码并回扫建档</span>
                                                        </div>
                                                    )}

                                                    {kind === 'timed_operation' && (
                                                        <div className="rd2-row" style={{ fontSize: 12.5, color: 'var(--rd-ink-2)' }}>
                                                            <span className="rd2-muted">进站扫整机码开始计时并记录操作员</span>
                                                        </div>
                                                    )}

                                                    {kind === 'finish_step' && (
                                                        <div className="rd2-row" style={{ fontSize: 12.5, color: 'var(--rd-ink-2)', flexWrap: 'wrap' }}>
                                                            <span className="rd2-muted">出站前自动校验</span>
                                                            {bindBom.length > 0 && <span className="rd2-badge">绑料 {bindBom.length} 件</span>}
                                                            <span className="rd2-faint">→</span>
                                                            {outSteps.length > 0
                                                                ? outSteps.map((n) => <span key={n.id} className="rd2-badge rd2-b-teal">下道 {n.number ?? n.id} {n.name}</span>)
                                                                : <span className="rd2-badge">路线终点</span>}
                                                        </div>
                                                    )}

                                                    {kind === 'pack_to_stock' && (
                                                        <div className="rd2-row" style={{ fontSize: 12.5, color: 'var(--rd-ink-2)', flexWrap: 'wrap' }}>
                                                            <span className="rd2-badge">整机码</span><Link2 size={12} />
                                                            <span className="rd2-badge">铭牌 SN</span><Link2 size={12} />
                                                            <span className="rd2-badge">外箱码</span>
                                                            <span className="rd2-faint">三码一致后入库</span>
                                                        </div>
                                                    )}

                                                    {/* Cooperation badges + expanded editor if enabled */}
                                                    {(signers.length > 0 || feeder) && (
                                                        <div className="rd2-stack" style={{ marginTop: 10, gap: 8 }}>
                                                            <div className="rd2-coop-tags" style={{ marginTop: 0 }}>
                                                                {signers.length > 0 && <span className="rd2-badge rd2-b-indigo"><Users size={11} />双人签认 ({signers.length})</span>}
                                                                {feeder && <span className="rd2-badge rd2-b-indigo"><GitBranch size={11} />并行预装 · {feeder.label || feeder.item_code || '未命名'}</span>}
                                                            </div>
                                                            {isSel && feeder && (
                                                                <div style={{ padding: 10, borderRadius: 8, background: 'var(--rd-surface-2)', border: '1px solid var(--rd-line)' }}>
                                                                    <div style={{ fontSize: 11.5, fontWeight: 700, color: 'var(--rd-indigo)', marginBottom: 8 }}>并行预装配置</div>
                                                                    <CooperationTask {...taskOptions} task={feeder} quantityKey={`${step.id}:${action.id}`}
                                                                        onChange={(changes) => updateAction(action.id, { parallel_preassembly: [{ ...feeder, ...changes }] })} />
                                                                </div>
                                                            )}
                                                            {isSel && signers.length > 0 && (
                                                                <div style={{ padding: 10, borderRadius: 8, background: 'var(--rd-surface-2)', border: '1px solid var(--rd-line)' }}>
                                                                    <div style={{ fontSize: 11.5, fontWeight: 700, color: 'var(--rd-indigo)', marginBottom: 8 }}>双人签认岗位</div>
                                                                    <div className="rd2-stack">
                                                                        {signers.map((sig, si) => (
                                                                            <CooperationTask key={si} {...taskOptions} task={sig} signer={si === 0 ? '一签' : '二签'}
                                                                                onChange={(changes) => updateAction(action.id, {
                                                                                    dual_sign: signers.map((row, index) => index === si ? { ...row, ...changes } : row),
                                                                                })} />
                                                                        ))}
                                                                    </div>
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>

                                            {!readOnly && !isLast && !isPinned && (
                                                <div className="rd2-tl-insert" onClick={(e) => e.stopPropagation()}>
                                                    <button type="button" title="在此处插入动作" onClick={() => setPickerState({ open: true, at: idx + 1 })}>
                                                        <Plus size={12} />
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>

                            {!readOnly && (
                                <button
                                    type="button"
                                    className="rd2-add-act"
                                    disabled={stepActions.length >= 24}
                                    {...buttonHint('添加动作', stepActions.length >= 24 && '每道工序最多配置 24 个动作')}
                                    onClick={() => setPickerState({ open: true, at: null })}
                                >
                                    <Plus size={15} />添加动作<span className="rd2-faint" style={{ fontWeight: 500 }}>· 12 种动作按用途分类</span>
                                </button>
                            )}
                        </div>
                    )}

                    {/* TAB 2: MATERIALS FOR THIS STEP */}
                    {tab === 'mats' && (
                        <div className="rd2-dr-pad rd2-stack">
                            {!readOnly && (
                                <button type="button" className="rd2-combo-trigger lg" onClick={(e) => openAddMaterialCombo(e.currentTarget)}>
                                    <Search size={15} className="rd2-faint" />
                                    <span className="ph">搜索物料编码或名称，添加到本工序…</span>
                                    <span className="chev"><span className="rd2-kbd">↵</span></span>
                                </button>
                            )}
                            <div className="rd2-row" style={{ gap: 6, flexWrap: 'wrap' }}>
                                <span className="rd2-badge">{stepBom.length} 项物料</span>
                                <span className="rd2-badge rd2-b-sn">{bindBom.length} 逐台绑码</span>
                                <span className="rd2-badge">{stepBom.filter((r) => r.mode === 'factory_consumable').length} 仅发料</span>
                                <span className="rd2-badge">{stepBom.filter((r) => r.mode === 'supplier_provided').length} 供应商随件</span>
                                <span className="rd2-grow" />
                                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={() => onOpenBomForStep?.(step.id)}>
                                    在 BOM 总表中查看<ArrowRight size={12} />
                                </button>
                            </div>
                            {stepBom.length > 0 ? (
                                <div className="rd2-card" style={{ overflow: 'auto' }}>
                                    <table className="rd2-dtable" style={{ minWidth: 0 }}>
                                        <thead>
                                            <tr>
                                                <th style={{ background: 'var(--rd-surface-2)', paddingLeft: 14 }}>物料</th>
                                                <th style={{ background: 'var(--rd-surface-2)' }}>追溯采集</th>
                                                <th style={{ background: 'var(--rd-surface-2)' }}>单台用量</th>
                                                <th style={{ background: 'var(--rd-surface-2)' }}>供料与绑定</th>
                                                <th style={{ background: 'var(--rd-surface-2)' }}>产线签收</th>
                                                {!readOnly && <th style={{ background: 'var(--rd-surface-2)', width: 38 }} />}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {stepBom.map((b) => (
                                                <tr key={b.uid}>
                                                    <td style={{ borderLeft: 0, paddingLeft: 14 }}>
                                                        <div className="rd2-row" style={{ gap: 10 }}>
                                                            <MatAvatar track={b.trackingType} />
                                                            <div style={{ minWidth: 0 }}>
                                                                <b style={{ fontWeight: 600 }}>{b.name}</b>
                                                                <div className="rd2-mono rd2-faint">{b.code || '—'}{b.revision ? ` · ${b.revision}` : ''}</div>
                                                                {b.mode !== 'supplier_provided' && (b.issueStepId || (!readOnly && allowedIssueSteps.length > 0)) && (
                                                                    <div style={{ marginTop: 4 }}>
                                                                        {b.issueStepId ? (
                                                                            <button
                                                                                type="button"
                                                                                disabled={readOnly}
                                                                                {...buttonHint(`提前领料：${stepById.get(b.issueStepId)?.name || b.issueStepId}`, readOnlyReason)}
                                                                                className="rd2-badge rd2-b-amber"
                                                                                style={{ border: 0, cursor: readOnly ? 'default' : 'pointer' }}
                                                                                onClick={(e) => openIssueStepPicker(e.currentTarget, b)}
                                                                            >
                                                                                提前领料：{stepById.get(b.issueStepId)?.number ?? '—'} {stepById.get(b.issueStepId)?.name || b.issueStepId}
                                                                            </button>
                                                                        ) : (
                                                                            <button
                                                                                type="button"
                                                                                className="rd2-btn rd2-btn-ghost rd2-btn-xs"
                                                                                style={{ padding: '0 4px', height: 20, fontSize: 11, color: 'var(--rd-muted)' }}
                                                                                onClick={(e) => openIssueStepPicker(e.currentTarget, b)}
                                                                            >
                                                                                设提前领料
                                                                            </button>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <CaptureModeSelect row={b} readOnly={readOnly} onUpdateBom={onUpdateBom} />
                                                    </td>
                                                    <td>
                                                        {b.source === 'trial' ? (
                                                            <input className="rd2-input rd2-input-sm rd2-qty" disabled={readOnly} value={b.qty}
                                                                onChange={(e) => onUpdateBom?.('patch', { uid: b.uid, changes: { qty: e.target.value } })} />
                                                        ) : (
                                                            <span className="rd2-mono">{b.qty}</span>
                                                        )}
                                                    </td>
                                                    <td>
                                                        <select
                                                            className="rd2-select rd2-input-sm"
                                                            style={{ width: 148 }}
                                                            aria-label={`${b.name} 供料与绑定方式`}
                                                            disabled={readOnly}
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
                                                    {!readOnly && (
                                                        <td style={{ borderRight: 0 }}>
                                                            <button
                                                                type="button"
                                                                className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs"
                                                                title="移出本工序（变为未分配）"
                                                                onClick={() => {
                                                                    onUpdateBom?.('assign', { uids: [b.uid], stepId: null });
                                                                    onToast?.(`「${b.name}」已移出，变为未分配`, 'ok', true);
                                                                }}
                                                            >
                                                                <X size={14} />
                                                            </button>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ) : (
                                <div className="rd2-empty-state rd2-card">
                                    <div className="ic"><Package size={20} /></div>
                                    <b style={{ color: 'var(--rd-ink)' }}>本工序还没有物料</b>
                                    <div style={{ marginTop: 4 }}>用上方搜索框添加，或在「物料分配」总表中批量指派</div>
                                </div>
                            )}
                            {preIssuedHere.length > 0 && (
                                <div className="rd2-card" style={{ padding: 12 }}>
                                    <div className="rd2-row" style={{ gap: 8, marginBottom: 8 }}>
                                        <span className="rd2-badge rd2-b-amber">本工序提前领料 · {preIssuedHere.length} 项</span>
                                        <span className="rd2-faint" style={{ fontSize: 12 }}>发料到本工位，延后到后续工序再绑码（本工序无需绑码动作）</span>
                                    </div>
                                    <div className="rd2-stack" style={{ gap: 6 }}>
                                        {preIssuedHere.map((b) => {
                                            const installStep = stepById.get(b.stepId);
                                            return (
                                                <div key={b.uid} className="rd2-row" style={{ gap: 8, fontSize: 12, padding: '6px 8px', borderRadius: 8, background: 'var(--rd-surface-2)' }}>
                                                    <TrackBadge track={b.effectiveCaptureMode} />
                                                    <b style={{ fontWeight: 600 }}>{b.name}</b>
                                                    <span className="rd2-mono rd2-faint">{b.code || '—'} ×{b.qty || '1'}</span>
                                                    <span className="rd2-grow" />
                                                    <span className="rd2-badge">
                                                        → 工序 {installStep?.number ?? '—'} {installStep?.name || b.stepId} 绑码
                                                    </span>
                                                    {!readOnly && (
                                                        <button
                                                            type="button"
                                                            className="rd2-btn rd2-btn-ghost rd2-btn-xs"
                                                            title="取消提前领料，改回在安装工序领料"
                                                            onClick={() => {
                                                                onUpdateBom?.('setIssueStep', { uids: [b.uid], issueStepId: null });
                                                                onToast?.(`「${b.name}」已改回在工序 ${installStep?.number ?? b.stepId} 领料`, 'ok', true);
                                                            }}
                                                        >
                                                            取消提前领料
                                                        </button>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                            <div className="rd2-callout info" style={{ margin: 0 }}>
                                <Info size={16} />
                                <div className="rd2-grow">「逐台扫码绑定」的物料会自动出现在本工序的<b>物料扫码安装</b>动作中，工人逐件扫码防错。</div>
                            </div>
                        </div>
                    )}

                    {/* TAB 3: BASIC & STATION */}
                    {tab === 'basic' && (
                        <div className="rd2-dr-pad rd2-stack">
                            {/* Flow connections card */}
                            <div className="rd2-card">
                                <div className="rd2-card-h">
                                    <div>
                                        <h3>流程连接</h3>
                                        <p>决定串行 / 并行：连出多条即并行分支，多条连入即汇合</p>
                                    </div>
                                </div>
                                <div className="rd2-card-b rd2-grid-2">
                                    <div className="rd2-field">
                                        <label>上道工序 <span className="rd2-faint" style={{ fontWeight: 500 }}>· {inSteps.length || '起点'}</span></label>
                                        <div className="rd2-row" style={{ flexWrap: 'wrap', gap: 6 }}>
                                            {inSteps.map((x) => (
                                                <span key={x.id} className="rd2-conn-chip">
                                                    <span className="no">{x.number ?? '—'}</span>
                                                    <span>{x.name || x.id}</span>
                                                    {!readOnly && (
                                                        <button type="button" title="断开这条连线" onClick={() => onRemoveEdge?.(x.id, step.id)}>
                                                            <X size={12} />
                                                        </button>
                                                    )}
                                                </span>
                                            ))}
                                            {!readOnly && (
                                                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={(e) => openConnCombo(e.currentTarget, 'in')}>
                                                    <Plus size={12} />连接上道
                                                </button>
                                            )}
                                        </div>
                                        {inSteps.length > 1 && (
                                            <div className="rd2-flow-note mer">
                                                <GitBranch size={14} style={{ flex: 'none', marginTop: 2 }} />
                                                <div className="rd2-grow">
                                                    <b>汇合</b>：
                                                    <select
                                                        className="rd2-select rd2-input-sm"
                                                        style={{ marginTop: 6 }}
                                                        aria-label="前置汇聚方式"
                                                        disabled={readOnly}
                                                        value={step.join_mode ?? 'all'}
                                                        onChange={(e) => patchClean('join_mode', e.target.value === 'all' ? null : e.target.value)}
                                                    >
                                                        <option value="all">以上 {inSteps.length} 道全部完工后开工 (AND)</option>
                                                        <option value="any">任一前置完工即可开工 (OR)</option>
                                                    </select>
                                                </div>
                                            </div>
                                        )}
                                    </div>

                                    <div className="rd2-field">
                                        <label>下道工序 <span className="rd2-faint" style={{ fontWeight: 500 }}>· {outSteps.length || '终点'}</span></label>
                                        <div className="rd2-row" style={{ flexWrap: 'wrap', gap: 6 }}>
                                            {outSteps.map((x) => (
                                                <span key={x.id} className="rd2-conn-chip">
                                                    <span className="no">{x.number ?? '—'}</span>
                                                    <span>{x.name || x.id}</span>
                                                    {!readOnly && (
                                                        <button type="button" title="断开这条连线" onClick={() => onRemoveEdge?.(step.id, x.id)}>
                                                            <X size={12} />
                                                        </button>
                                                    )}
                                                </span>
                                            ))}
                                            {!readOnly && (
                                                <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={(e) => openConnCombo(e.currentTarget, 'out')}>
                                                    <Plus size={12} />连接下道
                                                </button>
                                            )}
                                        </div>
                                        {outSteps.length > 1 && (
                                            <div className="rd2-flow-note par">
                                                <GitBranch size={14} style={{ flex: 'none', marginTop: 2 }} />
                                                <span><b>并行</b>：本工序完工后，{outSteps.length} 道下游工序可同时开工。</span>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </div>

                            {/* Step info card */}
                            <div className="rd2-card">
                                <div className="rd2-card-h">
                                    <div>
                                        <h3>工序信息</h3>
                                        <p>工序号决定排序；修改名称会同步到画布</p>
                                    </div>
                                </div>
                                <div className="rd2-card-b rd2-grid-3">
                                    <div className="rd2-field">
                                        <label htmlFor="rd2-f-no">工序编号</label>
                                        <input id="rd2-f-no" className="rd2-input rd2-mono" type="number" min={1} max={9999} disabled={readOnly}
                                            value={step.number ?? ''} onChange={(e) => patch({ number: e.target.value === '' ? null : Number(e.target.value) })} />
                                        {(!step.number || steps.some((o) => o.id !== step.id && Number(o.number) === Number(step.number))) && !readOnly && (
                                            <span className="rd2-err">请填写唯一的工序编号</span>
                                        )}
                                    </div>
                                    <div className="rd2-field rd2-span-2">
                                        <label htmlFor="rd2-f-name">工序名称</label>
                                        <input id="rd2-f-name" className="rd2-input" maxLength={120} disabled={readOnly}
                                            value={step.name ?? ''} onChange={(e) => patch({ name: e.target.value })} />
                                        {!step.name?.trim() && !readOnly && <span className="rd2-err">请填写工序名称</span>}
                                    </div>
                                    <div className="rd2-field">
                                        <label htmlFor="rd2-f-code">工序代码</label>
                                        <input
                                            id="rd2-f-code"
                                            key={step.id}
                                            className="rd2-input rd2-mono"
                                            maxLength={40}
                                            disabled={readOnly}
                                            defaultValue={step.id}
                                            onBlur={(e) => {
                                                const code = e.target.value.trim();
                                                if (code === step.id) { setCodeError(''); return; }
                                                if (!/^[a-z][a-z0-9_]{0,39}$/.test(code) || steps.some((s) => s.id === code)) {
                                                    setCodeError('须以小写字母开头，仅允许小写字母、数字和下划线且唯一。');
                                                    e.target.value = step.id;
                                                    return;
                                                }
                                                setCodeError('');
                                                onRenameStep?.(code);
                                            }}
                                        />
                                        {codeError && <span className="rd2-err">{codeError}</span>}
                                    </div>
                                    <div className="rd2-field">
                                        <label htmlFor="rd2-f-role">责任岗位</label>
                                        <input id="rd2-f-role" className="rd2-input" maxLength={100} disabled={readOnly} placeholder="如 装配岗"
                                            value={step.responsible ?? ''} onChange={(e) => patch({ responsible: e.target.value })} />
                                        {!step.responsible?.trim() && !readOnly && <span className="rd2-err">请填写责任岗位</span>}
                                    </div>
                                    <div className="rd2-field">
                                        <label htmlFor="rd2-f-class">工序类别</label>
                                        <select id="rd2-f-class" className="rd2-select" disabled={readOnly} value={step.class ?? 'general'}
                                            onChange={(e) => patch({ class: e.target.value })}>
                                            {Object.entries(STEP_CLASSES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                        </select>
                                    </div>

                                    <div className="rd2-field rd2-span-3">
                                        <label>工位绑定方式</label>
                                        <div className="rd2-row" style={{ gap: 10, flexWrap: 'wrap' }}>
                                            <div className="rd2-seg">
                                                <button type="button" disabled={readOnly} className={bindingMode === 'capability' ? 'on' : ''}
                                                    {...buttonHint('按工位设备能力映射', readOnlyReason)}
                                                    onClick={() => { setPreferredBindingMode('capability'); patch({ station_id: null }); }}>按工位设备能力映射</button>
                                                <button type="button" disabled={readOnly} className={bindingMode === 'station' ? 'on' : ''}
                                                    {...buttonHint('指定具体工位', readOnlyReason)}
                                                    onClick={() => { setPreferredBindingMode('station'); patch({ capability_id: null }); }}>指定具体工位</button>
                                            </div>
                                            <button
                                                type="button"
                                                className={`rd2-combo-trigger rd2-grow ${bindingDisplay ? '' : 'empty'}`}
                                                disabled={readOnly}
                                                {...buttonHint(bindingDisplay || '选择工位或设备能力', readOnlyReason)}
                                                onClick={(e) => openStationOrCapPicker(e.currentTarget, bindingMode)}
                                            >
                                                <MapPin size={14} />
                                                <span>{bindingDisplay || (bindingMode === 'station' ? '未选择具体工位 — 点击搜索选择' : '未选择设备能力 — 点击搜索选择')}</span>
                                                <span className="chev"><ChevronDown size={14} /></span>
                                            </button>
                                        </div>
                                        <span className="rd2-hint">产线仅固定单个工位执行时选「指定具体工位」；多个同能力工位并行分流时选「按工位设备能力映射」。</span>
                                    </div>

                                    <div className="rd2-field">
                                        <label>工序类型</label>
                                        <div className="rd2-seg">
                                            {[['online', '在线工序'], ['offline', '线下预装']].map(([v, t]) => (
                                                <button key={v} type="button" disabled={readOnly} className={(step.stage ?? 'online') === v ? 'on' : ''}
                                                    {...buttonHint(t, readOnlyReason)}
                                                    onClick={() => patchClean('stage', v === 'online' ? null : v)}>{t}</button>
                                            ))}
                                        </div>
                                    </div>
                                    <div className="rd2-field rd2-span-2">
                                        <label htmlFor="rd2-f-craft">所需人员小能力（作业技能，可选）</label>
                                        <select id="rd2-f-craft" className="rd2-select" disabled={readOnly} value={step.craft_id ?? ''}
                                            onChange={(e) => patch({ craft_id: e.target.value ? Number(e.target.value) : null })}>
                                            <option value="">不限（产线作业员均可轮岗上机）</option>
                                            {(data?.crafts ?? []).map((c) => <option key={c.id} value={c.id}>{[c.code, c.name].filter(Boolean).join(' · ')}</option>)}
                                        </select>
                                    </div>
                                </div>
                            </div>

                            {/* Quality control card */}
                            <div className="rd2-card">
                                <div className="rd2-card-h">
                                    <div><h3>质量控制</h3><p>IPQC 专检频次与不合格品 NG 返修流向</p></div>
                                </div>
                                <div className="rd2-card-b rd2-stack">
                                    <div className="rd2-grid-2">
                                        <div className="rd2-field">
                                            <label>IPQC 专检频次</label>
                                            <div className="rd2-row" style={{ flexWrap: 'wrap' }}>
                                                <div className="rd2-seg">
                                                    {[[0, '不抽检'], [1, '每台'], [5, '每 5 台']].map(([v, t]) => (
                                                        <button key={v} type="button" disabled={!canEditQuality} className={(step.ipqc_every ?? 0) === v ? 'on' : ''}
                                                            {...buttonHint(t, qualityReason)}
                                                            onClick={() => patch({ ipqc_every: v })}>{t}</button>
                                                    ))}
                                                </div>
                                                <IntegerDraftInput
                                                    key={step.id} className="rd2-input rd2-input-sm rd2-mono"
                                                    style={{ width: 92 }} min={0} max={999999} disabled={!canEditQuality}
                                                    aria-label="IPQC 巡检频率" value={step.ipqc_every ?? 0}
                                                    onChange={(ipqc_every) => patch({ ipqc_every })}
                                                />
                                            </div>
                                            <label className="rd2-row">
                                                <input type="checkbox" disabled={!canEditQuality} checked={Boolean(step.ipqc_daily_first)}
                                                    onChange={(e) => patch({ ipqc_daily_first: e.target.checked })} />
                                                每日首件必检
                                            </label>
                                            <span className="rd2-hint">按工厂自然日判断，同一工单在该工序每天首台须通过 IPQC 才能过站。可单独开启，也可与每 N 台抽检组合。</span>
                                            <span className="rd2-hint">检验表中勾选「专检」的项目由 IPQC 复核</span>
                                        </div>

                                        {supportsFailure && (
                                            <div className="rd2-field">
                                                <label htmlFor="rd2-f-ng-mode">NG 触发后处置路由</label>
                                                <select
                                                    id="rd2-f-ng-mode"
                                                    className="rd2-select"
                                                    disabled={!canEditQuality}
                                                    value={failureRouting?.mode ?? ''}
                                                    onChange={(e) => {
                                                        const mode = e.target.value;
                                                        if (!mode) { patchClean('failure_routing', null); return; }
                                                        patchClean('failure_routing', {
                                                            ...(failureRouting ?? {}),
                                                            mode,
                                                            ...(mode === 'route_back' ? {} : { target_step_id: undefined, cascade_recheck_step_ids: undefined }),
                                                        });
                                                    }}
                                                >
                                                    <option value="">默认（冻结待质量处理）</option>
                                                    <option value="quality_review">进入质量评审冻结</option>
                                                    <option value="direct_recheck">原位复检关闭</option>
                                                    <option value="route_back" disabled={!priorNgSteps.length}>回退到指定前置工序</option>
                                                </select>
                                                {!readOnly && <span className="rd2-hint">也可在画布上拖工序底部红点连到上游工序</span>}
                                            </div>
                                        )}
                                    </div>

                                    {supportsFailure && failureRouting?.mode === 'route_back' && (
                                        <div className="rd2-grid-2">
                                            <div className="rd2-field">
                                                <label htmlFor="rd2-f-ng-target">NG 返修目标工序</label>
                                                <select
                                                    id="rd2-f-ng-target"
                                                    className="rd2-select"
                                                    disabled={!canEditQuality}
                                                    value={failureRouting.target_step_id ?? ''}
                                                    onChange={(e) => {
                                                        const next = omitEmpty(failureRouting, 'target_step_id', e.target.value);
                                                        patchClean('failure_routing', cleanFailureRouting(edges, step.id, next));
                                                    }}
                                                >
                                                    <option value="">请选择目标工序</option>
                                                    {priorNgSteps.map((o) => <option key={o.id} value={o.id}>返回 {o.number ?? '—'} · {o.name || o.id}</option>)}
                                                </select>
                                            </div>
                                            <div className="rd2-field">
                                                <label>联动失效重检工序</label>
                                                <p className="mes-muted text-sm">配置后，质量发起返工默认走「定向重检」，仅作废返工工序、复检工序及此处勾选的必检工序（质量可额外加选，不可取消工艺必检项）；不勾时默认全下游重做。</p>
                                                <div className="rd2-row" style={{ flexWrap: 'wrap', gap: 6 }}>
                                                    {cascadeSteps.map((other) => {
                                                        const list = failureRouting.cascade_recheck_step_ids ?? [];
                                                        const on = list.includes(other.id);
                                                        return (
                                                            <button
                                                                key={other.id}
                                                                type="button"
                                                                disabled={!canEditQuality || (!on && list.length >= 20)}
                                                                {...buttonHint(`联动重检 ${other.name || other.id}`, qualityReason || (!on && list.length >= 20 && '最多选择 20 道工序'))}
                                                                className={`rd2-chip ${on ? 'on' : ''}`}
                                                                onClick={() => {
                                                                    const next = on ? list.filter((id) => id !== other.id) : [...list, other.id];
                                                                    patchClean('failure_routing', omitEmpty(failureRouting, 'cascade_recheck_step_ids', next));
                                                                }}
                                                            >
                                                                {on && <Check size={12} />}{other.number ?? '—'} · {other.name || other.id}
                                                            </button>
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                        </div>
                                    )}

                                    {supportsFailure && failureRouting && (
                                        <label className="rd2-row" style={{ fontSize: 12.5 }}>
                                            <button
                                                type="button"
                                                className={`rd2-switch sm ${failureRouting.allow_concession ? 'on' : ''}`}
                                                disabled={!canEditQuality}
                                                {...buttonHint('允许受控让步放行', qualityReason)} aria-pressed={Boolean(failureRouting.allow_concession)}
                                                onClick={() => patchClean('failure_routing', { ...failureRouting, allow_concession: !failureRouting.allow_concession })}
                                            />
                                            允许主管 / 质量凭证受控让步放行（需写审批单号）
                                        </label>
                                    )}

                                    {(step.quality_disposition || hasTestReport(stepActions)) && (
                                        <div className="rd2-field">
                                            <label htmlFor="rd2-f-retest-mode">设备测试不合格处置</label>
                                            <select id="rd2-f-retest-mode" className="rd2-select" disabled={!canEditQuality}
                                                value={step.quality_disposition?.mode ?? 'quality_review'}
                                                onChange={(e) => patchClean('quality_disposition', e.target.value === 'quality_review'
                                                    ? null : { mode: e.target.value })}>
                                                <option value="quality_review">质量评审</option>
                                                <option value="direct_retest">直接复测</option>
                                                <option value="rework_retest">返工后复测</option>
                                            </select>
                                        </div>
                                    )}
                                    {step.quality_disposition?.mode === 'rework_retest' && (
                                        <div className="rd2-field">
                                            <label htmlFor="rd2-f-rework">返工后复测的返工工序</label>
                                            <select
                                                id="rd2-f-rework"
                                                className="rd2-select"
                                                disabled={!canEditQuality}
                                                value={step.quality_disposition.target_step_id ?? ''}
                                                onChange={(e) => patch({ quality_disposition: { ...step.quality_disposition, target_step_id: e.target.value || null } })}
                                            >
                                                <option value="">请选择返工工序</option>
                                                {priorNgSteps
                                                    .filter((row) => !(row.actions ?? []).some((a) => ['device_test', 'pack_to_stock'].includes(resolveActionKind(a, catalogMap))))
                                                    .map((row) => <option key={row.id} value={row.id}>{row.number ?? '—'} · {row.name || row.id}</option>)}
                                            </select>
                                        </div>
                                    )}
                                </div>
                            </div>

                            {/* Condition editor */}
                            <StepConditionCard step={step} design={design} readOnly={readOnly} onCondition={onCondition} />

                            {/* Safety staffing & certifications */}
                            <div className="rd2-card">
                                <button
                                    type="button"
                                    className="rd2-card-h"
                                    aria-expanded={staffingOpen}
                                    onClick={() => setStaffingOpen((v) => !v)}
                                >
                                    <div className="rd2-grow"><h3>安全定岗与持证门禁</h3><p>双人监护、岗位定编与特种作业持证要求</p></div>
                                    <ChevronDown size={15} className="rd2-faint rd2-card-chev" />
                                </button>
                                {staffingOpen && (
                                <div className="rd2-card-b rd2-stack">
                                    <div className="rd2-grid-2">
                                        <div className="rd2-field">
                                            <label htmlFor="rd2-f-min-op">最少上岗人数（双人监护设为 2）</label>
                                            <IntegerDraftInput key={step.id} id="rd2-f-min-op" className="rd2-input rd2-input-sm" min={1} max={10} disabled={readOnly}
                                                value={step.min_operators ?? 1} onChange={(n) => patchClean('min_operators', n === 1 ? null : n)} />
                                        </div>
                                        <div className="rd2-field">
                                            <label htmlFor="rd2-f-headcount">岗位定编人数（可选）</label>
                                            <input id="rd2-f-headcount" className="rd2-input rd2-input-sm" type="number" min={1} max={50} disabled={readOnly}
                                                value={step.role_headcount ?? ''}
                                                onChange={(e) => {
                                                    const raw = e.target.value;
                                                    const num = raw === '' ? null : Number(raw);
                                                    patchClean('role_headcount', !Number.isFinite(num) || num <= 0 ? null : Math.trunc(num));
                                                }} />
                                        </div>
                                    </div>
                                    <div className="rd2-field">
                                        <label>上岗必持资质证书</label>
                                        <div className="rd2-ppe">
                                            {[...new Set([...CERT_PRESETS, ...certList])].map((cert) => {
                                                const on = certList.includes(cert);
                                                return (
                                                    <button key={cert} type="button" disabled={readOnly} className={on ? 'on' : ''}
                                                        {...buttonHint(cert, readOnlyReason)}
                                                        onClick={() => patchClean('required_certifications', on ? certList.filter((x) => x !== cert) : [...certList, cert])}>
                                                        {on ? <Check size={12} /> : <Plus size={12} />}{cert}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        {!readOnly && (
                                            <div className="rd2-row" style={{ marginTop: 4 }}>
                                                <input className="rd2-input rd2-input-sm" style={{ maxWidth: 220 }} placeholder="自定义证书，回车添加"
                                                    value={customCert} onChange={(e) => setCustomCert(e.target.value)}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter' && customCert.trim()) {
                                                            e.preventDefault();
                                                            if (!certList.includes(customCert.trim())) patchClean('required_certifications', [...certList, customCert.trim()]);
                                                            setCustomCert('');
                                                        }
                                                    }} />
                                            </div>
                                        )}
                                    </div>
                                    <div className="rd2-field">
                                        <label>可交叉顶岗工位（可选）</label>
                                        <div className="rd2-row" style={{ flexWrap: 'wrap', gap: 6 }}>
                                            {crossList.map((c) => (
                                                <span key={c} className="rd2-opt-chip">
                                                    {c}
                                                    {!readOnly && <button type="button" {...buttonHint(`移除跨岗工位 ${c}`)} onClick={() => patchClean('cross_role_stations', crossList.filter((x) => x !== c))}><X size={12} /></button>}
                                                </span>
                                            ))}
                                            {!readOnly && (
                                                <input className="rd2-input rd2-input-sm" style={{ maxWidth: 200 }} placeholder="输入岗位回车添加"
                                                    value={customCross} onChange={(e) => setCustomCross(e.target.value)}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter' && customCross.trim()) {
                                                            e.preventDefault();
                                                            if (!crossList.includes(customCross.trim())) patchClean('cross_role_stations', [...crossList, customCross.trim()]);
                                                            setCustomCross('');
                                                        }
                                                    }} />
                                            )}
                                        </div>
                                    </div>
                                </div>
                                )}
                            </div>
                        </div>
                    )}

                    {/* TAB 4: SOP & TOOLS */}
                    {tab === 'sop' && (
                        <div className="rd2-dr-pad rd2-stack">
                            <div className="rd2-card">
                                <div className="rd2-card-h">
                                    <div><h3>SOP 图片</h3><p>{(step.sop_media_ids ?? []).length} 张 · 工位端作业指导中轮播展示</p></div>
                                </div>
                                <div className="rd2-card-b">
                                    {isOpen && <RouteSopMediaSection
                                        key={step.id}
                                        revisionId={revisionId}
                                        stepId={step.id}
                                        selectedIds={step.sop_media_ids ?? []}
                                        readOnly={readOnly}
                                        onChangeIds={(next) => onChangeStep?.((curr) => omitEmpty(
                                            curr,
                                            'sop_media_ids',
                                            typeof next === 'function' ? next(curr.sop_media_ids ?? []) : next,
                                        ))}
                                    />}
                                </div>
                            </div>

                            <div className="rd2-card">
                                <div className="rd2-card-h"><div><h3>安全与防护</h3></div></div>
                                <div className="rd2-card-b rd2-stack">
                                    <div className="rd2-field">
                                        <label htmlFor="rd2-f-safety">安全注意事项</label>
                                        <textarea id="rd2-f-safety" className="rd2-textarea" rows={3} maxLength={2000} disabled={!canEditEhs}
                                            placeholder="如 高压测试需双人协同，严禁带电触碰端子"
                                            value={step.safety_notes ?? ''} onChange={(e) => patchClean('safety_notes', e.target.value)} />
                                    </div>
                                    <div className="rd2-field">
                                        <label>劳保用品（PPE）</label>
                                        <div className="rd2-ppe">
                                            {allPpeChoices.map((p) => {
                                                const on = ppeList.includes(p);
                                                return (
                                                    <button key={p} type="button" disabled={!canEditEhs} className={on ? 'on' : ''}
                                                        {...buttonHint(p, waitReason || (!canEditEhs && '当前安全防护配置只读'))}
                                                        onClick={() => patchClean('ppe', on ? ppeList.filter((x) => x !== p) : [...ppeList, p])}>
                                                        {on ? <Check size={12} /> : <HardHat size={12} />}{p}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        {canEditEhs && (
                                            <div className="rd2-row" style={{ marginTop: 4 }}>
                                                <input className="rd2-input rd2-input-sm" style={{ maxWidth: 220 }} placeholder="其他防护用品，回车添加"
                                                    value={customPpe} onChange={(e) => setCustomPpe(e.target.value)}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter' && customPpe.trim()) {
                                                            e.preventDefault();
                                                            if (!ppeList.includes(customPpe.trim())) patchClean('ppe', [...ppeList, customPpe.trim()]);
                                                            setCustomPpe('');
                                                        }
                                                    }} />
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </div>

                            <div className="rd2-card">
                                <div className="rd2-card-h">
                                    <div className="rd2-grow"><h3>工装工具</h3></div>
                                    {canEditTools && (
                                        <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={tools.length >= 30}
                                            {...buttonHint('添加工装工具', tools.length >= 30 && '每道工序最多添加 30 项工装工具')}
                                            onClick={() => patchClean('tools', [...tools, { name: '', quantity: 1 }])}>
                                            <Plus size={12} />添加
                                        </button>
                                    )}
                                </div>
                                <div className="rd2-card-b" style={{ padding: 12 }}>
                                    {tools.length === 0 ? (
                                        <div className="rd2-faint" style={{ fontSize: 12.5, padding: '6px 4px' }}>{canEditTools ? '暂无，点击右上角「添加」' : '暂无工装工具'}</div>
                                    ) : (
                                        <table className="rd2-mini-table">
                                            <thead><tr><th>名称</th><th>型号 / 规格</th><th style={{ width: 68 }}>数量</th>{canEditTools && <th style={{ width: 34 }} />}</tr></thead>
                                            <tbody>
                                                {tools.map((t, i) => (
                                                    <tr key={i}>
                                                        <td style={{ padding: '3px 4px' }}><input className="rd2-input rd2-input-sm rd2-input-ghost" disabled={!canEditTools} value={t.name ?? ''} placeholder="工具名称"
                                                            onChange={(e) => patchClean('tools', tools.map((x, idx) => (idx === i ? { ...x, name: e.target.value } : x)))} /></td>
                                                        <td style={{ padding: '3px 4px' }}><input className="rd2-input rd2-input-sm rd2-input-ghost" disabled={!canEditTools} value={t.model ?? ''} placeholder="规格"
                                                            onChange={(e) => patchClean('tools', tools.map((x, idx) => (idx === i ? omitEmpty(x, 'model', e.target.value) : x)))} /></td>
                                                        <td style={{ padding: '3px 4px' }}><IntegerDraftInput key={step.id} className="rd2-input rd2-input-sm rd2-input-ghost rd2-mono"
                                                            min={1} max={999} disabled={!canEditTools} aria-label={`工装数量 ${i + 1}`} value={t.quantity ?? 1}
                                                            onChange={(quantity) => patchClean('tools', tools.map((x, idx) => idx === i ? { ...x, quantity } : x))} /></td>
                                                        {canEditTools && (
                                                            <td><button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" {...buttonHint('删除工装工具')} onClick={() => patchClean('tools', tools.filter((_, idx) => idx !== i))}><Trash2 size={12} /></button></td>
                                                        )}
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    )}
                                </div>
                            </div>

                            <div className="rd2-card">
                                <div className="rd2-card-h">
                                    <div className="rd2-grow">
                                        <h3>辅料清单</h3>
                                        <p>此处仅作工位 SOP 文本指导展示，不触发仓库发料与线边仓扣账；需走领料及完工倒冲的一般件请在「物料分配」或产品主数据「管理 BOM」中配置。</p>
                                    </div>
                                    {!readOnly && (
                                        <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" disabled={consumables.length >= 40}
                                            {...buttonHint('添加辅料', consumables.length >= 40 && '每道工序最多添加 40 项辅料')}
                                            onClick={() => patchClean('consumables', [...consumables, { name: '' }])}>
                                            <Plus size={12} />添加
                                        </button>
                                    )}
                                </div>
                                <div className="rd2-card-b" style={{ padding: 12 }}>
                                    {consumables.length === 0 ? (
                                        <div className="rd2-faint" style={{ fontSize: 12.5, padding: '6px 4px' }}>{readOnly ? '暂无辅料清单' : '暂无，点击右上角「添加」'}</div>
                                    ) : (
                                        <table className="rd2-mini-table">
                                            <thead><tr><th>名称</th><th>物料编码</th><th style={{ width: 92 }}>用量</th>{!readOnly && <th style={{ width: 34 }} />}</tr></thead>
                                            <tbody>
                                                {consumables.map((c, i) => (
                                                    <tr key={i}>
                                                        <td style={{ padding: '3px 4px' }}>
                                                            <ConsumableCombobox
                                                                disabled={readOnly}
                                                                value={c.name ?? ''}
                                                                selectedCode={c.code ?? ''}
                                                                materials={data?.materials ?? []}
                                                                onNameChange={(nextName) => patchClean(
                                                                    'consumables',
                                                                    consumables.map((x, idx) => (idx === i ? { ...x, name: nextName } : x)),
                                                                )}
                                                                onSelectMaterial={(material) => patchClean(
                                                                    'consumables',
                                                                    consumables.map((x, idx) => {
                                                                        if (idx !== i) return x;
                                                                        const { material_id, ...row } = x;
                                                                        return omitEmpty({ ...row, name: material.name ?? '' }, 'code', material.code);
                                                                    }),
                                                                )}
                                                            />
                                                        </td>
                                                        <td style={{ padding: '3px 4px' }}><input className="rd2-input rd2-input-sm rd2-input-ghost rd2-mono" aria-label="辅料物料编码" disabled={readOnly} value={c.code ?? ''} placeholder="可选"
                                                            onChange={(e) => patchClean('consumables', consumables.map((x, idx) => (idx === i ? omitEmpty(x, 'code', e.target.value) : x)))} /></td>
                                                        <td style={{ padding: '3px 4px' }}><input className="rd2-input rd2-input-sm rd2-input-ghost" aria-label="辅料用量" disabled={readOnly} value={c.qty_note ?? ''} placeholder="如 按需"
                                                            onChange={(e) => patchClean('consumables', consumables.map((x, idx) => (idx === i ? omitEmpty(x, 'qty_note', e.target.value) : x)))} /></td>
                                                        {!readOnly && (
                                                            <td><button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon rd2-btn-xs" aria-label="删除辅料" title="删除辅料" onClick={() => patchClean('consumables', consumables.filter((_, idx) => idx !== i))}><Trash2 size={12} /></button></td>
                                                        )}
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            </aside>

            {/* Cooperation popover */}
            {isOpen && coopPop && coopAction && (
                <PopoverBox anchorRect={coopPop.anchorRect} width={300} onClose={() => setCoopPop(null)}>
                    <div style={{ padding: '14px 14px 6px' }}>
                        <b style={{ fontSize: 13 }}>协作设置</b>
                        <div className="rd2-faint" style={{ fontSize: 11.5, marginTop: 2 }}>按需开启双人签认或并行预装</div>
                    </div>
                    <div className="rd2-row" style={{ padding: '10px 14px', alignItems: 'flex-start', gap: 12, borderTop: '1px solid var(--rd-line)' }}>
                        <div className="rd2-grow">
                            <b style={{ fontSize: 12.5 }}>双人签认</b>
                            <div className="rd2-faint" style={{ fontSize: 11.5 }}>操作员完成后，需第二人刷卡确认</div>
                        </div>
                        <button
                            type="button"
                            className={`rd2-switch sm ${(coopAction.dual_sign?.length ?? 0) > 0 ? 'on' : ''}`}
                            aria-label="双人签认" aria-pressed={Boolean(coopAction.dual_sign?.length)}
                            onClick={() => updateAction(coopAction.id, {
                                dual_sign: coopAction.dual_sign?.length ? [] : ['一签', '二签'].map((label) => ({
                                    label, responsible: label, ...defaultBinding,
                                })),
                            })}
                        />
                    </div>
                    <div className="rd2-row" style={{ padding: '10px 14px', alignItems: 'flex-start', gap: 12, borderTop: '1px solid var(--rd-line)' }}>
                        <div className="rd2-grow">
                            <b style={{ fontSize: 12.5 }}>允许并行预装</b>
                            <div className="rd2-faint" style={{ fontSize: 11.5 }}>本动作可在上道工序未完工时提前在预装区执行</div>
                        </div>
                        <button
                            type="button"
                            className={`rd2-switch sm ${(coopAction.parallel_preassembly?.length ?? 0) > 0 ? 'on' : ''}`}
                            aria-label="允许并行预装" aria-pressed={Boolean(coopAction.parallel_preassembly?.length)}
                            onClick={() => updateAction(coopAction.id, {
                                parallel_preassembly: coopAction.parallel_preassembly?.length ? [] : [{ quantity: 1, bom_mode: 'module', ...defaultBinding }],
                            })}
                        />
                    </div>
                </PopoverBox>
            )}

            {/* Searchable combobox */}
            {isOpen && combo && (
                <SearchableCombo
                    anchorRect={combo.anchorRect}
                    width={combo.width}
                    placeholder={combo.placeholder}
                    emptyText={combo.emptyText}
                    value={combo.value}
                    items={combo.items}
                    onPick={combo.onPick}
                    onClose={() => setCombo(null)}
                />
            )}

            {/* Context menu */}
            {isOpen && menu && <ContextMenu anchorRect={menu.anchorRect} items={menu.items} onClose={() => setMenu(null)} />}

            {/* Action Picker Modal */}
            <ActionPickerModal
                open={isOpen && pickerState.open}
                step={step}
                design={design}
                actions={actionsCatalog}
                onPick={(kind) => addActionByKind(kind, pickerState.at)}
                onClose={() => setPickerState({ open: false, at: null })}
            />

            {/* Full-Screen Inspection Sheet Modal */}
            <InspectionSheetModal
                open={isOpen && Boolean(inspModalActId && inspAct)}
                step={step}
                initialValue={inspActParams}
                readOnly={!canEditQuality}
                crafts={data?.crafts ?? []}
                presets={data?.inspection_presets ?? []}
                onSave={(nextSheet) => {
                    if (canEditQuality && inspAct) {
                        updateAction(inspAct.id, { parameters: nextSheet });
                        onToast?.('检验表已更新');
                    }
                }}
                onClose={() => setInspModalActId(null)}
            />
        </>
    );
}
