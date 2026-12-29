import React, { useCallback, useEffect, useMemo, useReducer, useRef, useState } from 'react';
import {
    AlertCircle, AlertTriangle, ArrowLeft, CheckCircle2, ChevronRight, ClipboardCheck, Command,
    FileSpreadsheet, FolderKanban, GitBranch, Info, Layers, Library, MoreHorizontal, Package,
    Plus, RefreshCw, Save, Search, Send, ShieldCheck, Trash2, Workflow, Zap,
} from 'lucide-react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { AnimatedDrawer, AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import { EngineeringDocumentsPanel } from '../../components/EngineeringDocumentsPanel.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import ExcelImportModal from './ExcelImportModal.jsx';
import { EngineeringError, SaveActions, useEngineeringMutation } from './MaterialsDrawer.jsx';
import { TrackingReview, useTrackingReview } from './MaterialMasterTabs.jsx';
import RouteSimulateModal from './RouteSimulateModal.jsx';
import StandardActionsDrawer from './StandardActionsDrawer.jsx';
import { useDebouncedSearch } from './useDebouncedSearch.js';
import {
    connectionProblem, edgeKey, normalizeDesign,
    renameStepReferences, reusableStep, routeErrors, sanitizeDesignForSave, sanitizeStepForSave,
} from './routeGraphHelper.js';
import './route-designer/route-designer.css';
import {
    ACTION_CATALOG, CAPTURE_MODE_LABELS, computeRouteIssues, createActionEntry, defaultSupplyMode,
    latestActionVersionForKind, orderPinnedActions, resolveActionKind, resolvedBomRows, validIssueSteps,
} from './route-designer/routeCatalog.js';
import {
    ContextMenu, OverlayRootContext, PopoverBox, rectFromElement,
} from './route-designer/RoutePopovers.jsx';
import RouteCanvasV2, { COL_GAP, layoutRouteV2 } from './route-designer/RouteCanvasV2.jsx';
import StepStudioDrawer, { cleanFailureRouting } from './route-designer/StepStudioDrawer.jsx';
import BomWorkspaceV2 from './route-designer/BomWorkspaceV2.jsx';
import BasicsWorkspaceV2 from './route-designer/BasicsWorkspaceV2.jsx';
import {
    CommandPaletteModal, DeleteStepModal, PublishModal, ShortcutsModal,
} from './route-designer/RouteModalsV2.jsx';

const routesPath = '/engineering/routes';
const engineeringApi = MES_API + '/engineering';
const routeEndpoint = MES_API + routesPath;

function trialRevision(material, revision) {
    return revision ?? (material?.is_manufactured ? material.producing_revision : null) ?? undefined;
}

function RouteTrackingUpgradeModal({ target, onClose, onUpgraded }) {
    const mutation = useEngineeringMutation();
    const review = useTrackingReview({
        materialId: target?.materialId,
        tracking: target?.toType,
        error: mutation.error,
    });
    const fromLabel = CAPTURE_MODE_LABELS[target.fromType] ?? '不采集';
    const toLabel = CAPTURE_MODE_LABELS[target.toType] ?? target.toType;

    function submit(event) {
        event.preventDefault();
        if (review.disabled || mutation.busy) return;
        const fields = new FormData(event.currentTarget);
        const reason = String(fields.get('tracking_reason') ?? '').trim();
        mutation.run(async () => {
            const { data: material } = await api(`${engineeringApi}/materials/${target.materialId}`, {
                method: 'PATCH',
                body: {
                    tracking_type: target.toType,
                    tracking_reason: reason,
                    confirm_impact: fields.has('confirm_impact'),
                },
            });
            onUpgraded(target, material);
        });
    }

    return (
        <AnimatedModal open busy={mutation.busy} title="提升物料追溯方式" onClose={onClose}>
            <form className="mes-form" onSubmit={submit}>
                <EngineeringError error={mutation.error} title="提升物料追溯方式失败" />
                <fieldset className="mes-form" disabled={mutation.busy}>
                    <p>{target.code ? `${target.code} · ` : ''}{target.name}</p>
                    <strong>{fromLabel} → {toLabel}</strong>
                    <p className="mes-muted text-sm">
                        按「{toLabel}」采集需同步升级物料主数据；仅对后续收货与新下达工单生效，不会改变已下达工单和历史产品记录。
                    </p>
                    <TrackingReview key={`${target.materialId}:${target.toType}`} review={review} />
                </fieldset>
                <SaveActions
                    busy={mutation.busy}
                    onCancel={onClose}
                    label="确认升级并应用"
                    disabled={review.disabled}
                    disabledTitle="请先完成追溯方式变更影响检查"
                />
            </form>
        </AnimatedModal>
    );
}
const routeErrorMessages = {
    STALE_DRAFT: '草稿已经变更，请刷新后重新操作。',
    STALE_FINGERPRINT: '待审核路线已变更，请刷新状态后重新核对。',
    FORBIDDEN: '您没有执行此工艺路线操作的权限。',
    network_error: '网络连接失败，请重试。',
};
const fieldErrorText = ({ stepLabel, message }) => (stepLabel ? stepLabel + '：' + message : message);

function routeErrorText(failure, mappedErrors = []) {
    if (mappedErrors.length > 0) {
        const first = fieldErrorText(mappedErrors[0]);
        return mappedErrors.length > 1 ? `${first}（共 ${mappedErrors.length} 项校验未通过，详见校验清单）` : first;
    }
    const rawErrors = failure.details?.errors ?? failure.details?.error?.errors ?? {};
    const localized = [...Object.values(rawErrors).flat(), failure.details?.message, failure.details?.error?.message]
        .find((message) => typeof message === 'string' && /[\u3400-\u9fff]/.test(message));
    return localized ?? routeErrorMessages[failure.code]
        ?? (/[\u3400-\u9fff]/.test(failure.message ?? '') ? failure.message : '工艺路线操作失败，请核对当前状态后重试。');
}

const copyId = (prefix) => prefix + newOperationId().replaceAll('-', '');
const emptyHistory = { past: [], present: { design: null, pendingTemplateSync: false }, future: [] };

function freeStepNumber(steps, from = 0, to = null) {
    const used = new Set((steps ?? []).map((s) => Number(s.number)).filter(Boolean));
    let n = to != null ? Math.floor((from + to) / 2) : from + 10;
    if (n <= from) n = from + 1;
    if (n > 9999) n = 1;
    while (used.has(n) && n < 9999) n++;
    if (used.has(n)) {
        n = 1;
        while (used.has(n)) n++;
    }
    return n;
}

function bridgeEdgesOnDelete(edges, sid) {
    const ins = edges.filter((e) => e.to === sid).map((e) => e.from);
    const outs = edges.filter((e) => e.from === sid).map((e) => e.to);
    const kept = edges.filter((e) => e.from !== sid && e.to !== sid);
    const reaches = (a, b) => {
        const seen = new Set([a]);
        const q = [a];
        while (q.length) {
            const cur = q.shift();
            if (cur === b) return true;
            for (const e of kept) {
                if (e.from === cur && !seen.has(e.to)) {
                    seen.add(e.to);
                    q.push(e.to);
                }
            }
        }
        return false;
    };
    const next = [...kept];
    for (const i of ins) {
        for (const o of outs) {
            if (i !== o && !reaches(i, o) && !next.some((e) => e.from === i && e.to === o)) {
                next.push({ from: i, to: o });
            }
        }
    }
    return next;
}

function RoutesIndex() {
    const navigate = useNavigate();
    const [page, setPage] = useState(1);
    const { input, setInput, query } = useDebouncedSearch(setPage);
    const [response, setResponse] = useState(null);
    const [error, setError] = useState('');
    const [retry, setRetry] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setResponse(null);
        setError('');
        api(routeEndpoint + '?' + new URLSearchParams({ q: query, page }), { signal: controller.signal })
            .then((result) => { if (!controller.signal.aborted) setResponse(result); })
            .catch((failure) => { if (!controller.signal.aborted) setError(failure.message); });
        return () => controller.abort();
    }, [page, query, retry]);

    const rows = response?.data ?? [];
    const lastPage = response?.meta?.last_page ?? 1;
    const total = response?.meta?.total ?? rows.length;
    const openRoute = (row) => navigate(routesPath + '/' + row.id);

    useWorkbenchCommands([
        { id: 'routes:refresh', group: '工艺路线', title: '刷新产品版本列表', icon: RefreshCw, shortcut: 'r', run: () => setRetry((value) => value + 1) },
        page > 1 && { id: 'routes:prev', group: '工艺路线', title: '上一页', icon: ArrowLeft, run: () => setPage(page - 1) },
        page < lastPage && { id: 'routes:next', group: '工艺路线', title: '下一页', icon: ChevronRight, run: () => setPage(page + 1) },
        ...rows.slice(0, 20).map((row) => ({
            id: 'routes:open:' + row.id, group: '工艺路线 · 打开设计器', title: row.product.code + ' ' + row.revision_code + ' · ' + row.product.name,
            icon: GitBranch, keywords: row.product.name + ' ' + row.product.code + ' ' + row.revision_code, run: () => openRoute(row),
        })),
    ]);

    const rowMenu = (row) => [
        { label: row.product.code + ' · ' + row.revision_code },
        { t: '打开设计器', Icon: GitBranch, r: '双击', onClick: () => openRoute(row) },
    ];

    const columns = [
        { key: 'product', label: '产品', sortable: false, render: (row) => (
            <div className="min-w-36"><strong>{row.product.name}</strong><small className="rd-code mes-mono">{row.product.code}</small></div>
        ) },
        { key: 'revision_code', label: '产品版本', sortable: false, render: (row) => <span className="mes-mono">{row.revision_code}</span> },
        { key: 'published', label: '最新发布', sortable: false, render: (row) => (row.published ? <span className="rd-pill">v{row.published.version}</span> : '—') },
        { key: 'has_draft', label: '草稿', sortable: false, render: (row) => (row.has_draft ? <span className="rd-pill rd-pill--teal">v0 草稿中</span> : '—') },
        { key: 'template', label: '工艺模板', sortable: false, render: (row) => row.template?.name ?? '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => (
            <Link className="mes-button mes-button--secondary" to={routesPath + '/' + row.id}>
                <GitBranch size={16} />打开设计器
            </Link>
        ) },
    ];

    return (
        <Workbench
            icon={GitBranch}
            tone="indigo"
            title="工艺路线"
            subtitle="按已发布的产品版本编制工艺路线、分配 BOM 物料并发布版本快照。"
            live={error ? { state: 'error', label: '读取失败' } : !response ? { state: 'busy', label: '正在加载…' } : { state: 'ok', label: '已同步' }}
            actions={(
                <Button variant="secondary" onClick={() => setRetry(retry + 1)} title="刷新列表（R）">
                    <RefreshCw size={14} aria-hidden="true" />刷新
                </Button>
            )}
        >
            <section className="mes-card rd-fields">
                <div className="ws-toolbar">
                    <form className="rd-search ws-grow" role="search" aria-label="搜索工艺路线" onSubmit={(event) => event.preventDefault()}>
                        <Input label="搜索产品或版本" placeholder="产品编码、产品名称或版本号" value={input} maxLength={120}
                            onChange={(event) => setInput(event.target.value)} />
                    </form>
                    <span className="mes-muted text-sm" role="status">
                        {error ? '读取失败' : !response ? '正在加载已发布的产品版本…' : '共 ' + total + ' 个产品版本 · 双击或右键打开设计器'}
                    </span>
                </div>
                {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRetry(retry + 1)}>重试</Button>}>{error}</InlineAlert>}
            </section>
            {(response || !error) && (
                <section className="mes-card rd-fields">
                    <DataTable label="已发布产品版本" columns={columns} rows={rows} loading={!response && !error} searchable={false}
                        rowMenu={rowMenu} onRowOpen={openRoute}
                        emptyTitle="没有匹配的产品版本。"
                        emptyDescription={query ? '换个关键词，或清空搜索查看全部产品版本。' : '请先在产品主数据中发布产品版本，再回到这里编制工艺路线。'}
                        emptyActions={query ? <Button variant="secondary" onClick={() => setInput('')}>清空搜索</Button>
                            : <Link className="mes-button mes-button--secondary" to="/engineering/products">前往产品主数据</Link>} />
                    {lastPage > 1 && (
                        <nav aria-label="记录分页" className="mes-button-row justify-end">
                            <span className="mes-muted">第 {page} 页，共 {lastPage} 页</span>
                            <Button variant="secondary" disabled={page <= 1} title={page <= 1 ? '已是第一页' : '上一页'}
                                aria-label="上一页" onClick={() => setPage(page - 1)}>上一页</Button>
                            <Button variant="secondary" disabled={page >= lastPage} title={page >= lastPage ? '已是最后一页' : '下一页'}
                                aria-label="下一页" onClick={() => setPage(page + 1)}>下一页</Button>
                        </nav>
                    )}
                </section>
            )}
        </Workbench>
    );
}

// The canvas synthesizes a graph, BOM defaults and empty actions for older drafts.
// Only send edits over the original payload, so viewing those defaults never changes structure.
function collaborationDesign(original, design, quality, ehs, tools) {
    const fields = [
        ...(quality ? ['ipqc_every', 'ipqc_daily_first', 'failure_routing', 'quality_disposition', 'actions'] : []),
        ...(ehs ? ['ppe', 'safety_notes'] : []),
        ...(tools ? ['tools'] : []),
    ];
    const initial = normalizeDesign(original);
    return {
        ...original,
        steps: original.steps.map((step, i) => {
            const result = { ...step };
            for (const key of fields) {
                const value = design.steps[i][key];
                if (JSON.stringify(initial.steps[i][key]) === JSON.stringify(value)) continue;
                if (value === undefined) delete result[key];
                else result[key] = value;
            }
            return result;
        }),
    };
}

function pruneCascadeRechecks(design) {
    if (!design?.steps?.some((step) => step.failure_routing?.cascade_recheck_step_ids?.length)) return design;
    const steps = design.steps.map((step) => {
        const rule = cleanFailureRouting(design.graph.edges, step.id, step.failure_routing);
        return rule === step.failure_routing ? step : { ...step, failure_routing: rule };
    });
    return { ...design, steps };
}

function RouteEditor({ revisionId }) {
    const endpoint = routeEndpoint + '/' + encodeURIComponent(revisionId);
    const navigate = useNavigate();
    const { role, can, status } = useAuth();
    const authPending = status === 'loading';
    const engineer = can('execution.engineer');
    const quality = can('execution.route.edit_quality');
    const canCleanDraftRef = useRef(false);
    canCleanDraftRef.current = engineer || quality;
    const canManageDocuments = role === 'admin' || role === 'supervisor' || engineer || can('manage engineering documents');
    const canViewDocuments = canManageDocuments || can('execution.quality') || can('view engineering documents') || can('view work orders');

    const [data, setData] = useState(null);
    const [pendingView, setPendingView] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [history, setHistory] = useState(emptyHistory);
    const [baseline, setBaseline] = useState('');
    const [savedAt, setSavedAt] = useState('');

    // V2 Studio UI state
    const [activeView, setActiveView] = useState('flow'); // 'flow' | 'bom' | 'basics'
    const [selectedStepId, setSelectedStepId] = useState(null);
    const [drawerTab, setDrawerTab] = useState('actions');
    const [drawerWidth, setDrawerWidth] = useState(null);
    const [selectedEdge, setSelectedEdge] = useState(null);
    const [focus, setFocus] = useState(null);
    const [bomScope, setBomScope] = useState('all');
    const [bomQuery, setBomQuery] = useState('');

    // Popovers, Modals, Notifications
    const [loadError, setLoadError] = useState('');
    const [errors, setErrors] = useState([]);
    const [, bumpReview] = useReducer((v) => v + 1, 0);
    const [conflict, setConflict] = useState(false);
    const [saving, setSaving] = useState(null);
    const [command, setCommand] = useState('');
    const [confirmation, setConfirmation] = useState(null);
    const [issuesAnchor, setIssuesAnchor] = useState(null);
    const [moreAnchor, setMoreAnchor] = useState(null);
    const [publishOpen, setPublishOpen] = useState(false);
    const [deleteStepId, setDeleteStepId] = useState(null);
    const [paletteOpen, setPaletteOpen] = useState(false);
    const [shortcutsOpen, setShortcutsOpen] = useState(false);
    const [drawerOverlayOpen, setDrawerOverlayOpen] = useState(false);
    const [showActions, setShowActions] = useState(false);
    const [showDocs, setShowDocs] = useState(false);
    const [simulate, setSimulate] = useState(false);
    const [excelOpen, setExcelOpen] = useState(false);
    const [blueprintOpen, setBlueprintOpen] = useState(false);
    const [blueprintError, setBlueprintError] = useState('');
    const [blueprints, setBlueprints] = useState([]);
    const [blueprintId, setBlueprintId] = useState('');
    const [upgradeTarget, setUpgradeTarget] = useState(null);
    const [toasts, setToasts] = useState([]);

    const lastSave = useRef(null);
    const savingPromiseRef = useRef(null);
    const viewRequest = useRef(null);
    const editRevisionRef = useRef(0);
    const overlayRootRef = useRef(null);
    const canvasActionsRef = useRef(null);
    const stepNameInputRef = useRef(null);
    const bomSearchRef = useRef(null);
    const validateBtnRef = useRef(null);
    const toastUidRef = useRef(0);
    const toastTimersRef = useRef(new Map());

    const { design, pendingTemplateSync } = history.present;
    const bomRows = useMemo(() => resolvedBomRows(design, data), [design, data]);
    const serialized = JSON.stringify(design);
    const dirty = Boolean(design && (serialized !== baseline || pendingTemplateSync));
    const draft = data?.selected_version === 0 && Boolean(data.draft);
    const canEditStructure = engineer && draft;
    const ehs = can('execution.route.edit_ehs');
    const tools = can('execution.route.edit_tools');
    const canEditQuality = (engineer || quality) && draft;
    const canEditEhs = (engineer || ehs) && draft;
    const canEditTools = (engineer || tools) && draft;
    const canSaveDraft = draft && (canEditStructure || canEditQuality || canEditEhs || canEditTools);
    const readOnly = !canEditStructure;
    const scopes = [quality && '质量字段', ehs && '安环字段', tools && '工装工具'].filter(Boolean);
    const original = data?.draft?.design ?? data?.design;
    const requestDesign = useMemo(() => {
        if (!engineer && canSaveDraft && original?.steps && design) {
            return collaborationDesign(original, quality ? pruneCascadeRechecks(design) : design, quality, ehs, tools);
        }
        const snapshot = sanitizeDesignForSave(pruneCascadeRechecks(design));
        // 旧草稿可能保留免签标记。ERP 指派顺序与 BOM 显示顺序可能不同，按原指派对象匹配。
        const exempt = new Set(bomRows.filter((row) => row.signRequired && row.entry.requires_line_sign === false).map((row) => row.entry));
        if (exempt.size && design?.bom) design.bom.forEach((entry, index) => {
            if (exempt.has(entry) && snapshot?.bom?.[index]) delete snapshot.bom[index].requires_line_sign;
        });
        return snapshot;
    }, [design, bomRows, original, engineer, canSaveDraft, quality, ehs, tools]);
    const token = data?.draft_token ?? data?.draft?.token;
    const busy = Boolean(command || pendingView);

    const dismissToast = useCallback((id) => {
        const entry = toastTimersRef.current.get(id);
        if (entry) {
            clearTimeout(entry.leave);
            clearTimeout(entry.remove);
            toastTimersRef.current.delete(id);
        }
        setToasts((prev) => prev.filter((t) => t.id !== id));
    }, []);

    const pushToast = useCallback((msg, kind = 'ok', withUndo = false) => {
        const id = ++toastUidRef.current;
        const holdMs = withUndo ? 4200 : (kind === 'err' || kind === 'warn') ? 3000 : 2000;
        setToasts((prev) => {
            const evicted = prev.length >= 2 ? prev.slice(0, prev.length - 1) : [];
            evicted.forEach((old) => {
                const entry = toastTimersRef.current.get(old.id);
                if (entry) {
                    clearTimeout(entry.leave);
                    clearTimeout(entry.remove);
                    toastTimersRef.current.delete(old.id);
                }
            });
            return [...prev.slice(-1), { id, msg, kind, withUndo, leaving: false }];
        });
        const leave = setTimeout(() => {
            setToasts((prev) => prev.map((t) => (t.id === id ? { ...t, leaving: true } : t)));
        }, holdMs);
        const remove = setTimeout(() => {
            toastTimersRef.current.delete(id);
            setToasts((prev) => prev.filter((t) => t.id !== id));
        }, holdMs + 200);
        toastTimersRef.current.set(id, { leave, remove });
    }, []);

    useEffect(() => () => {
        toastTimersRef.current.forEach(({ leave, remove }) => {
            clearTimeout(leave);
            clearTimeout(remove);
        });
        toastTimersRef.current.clear();
    }, []);

    const setInspectionErrors = useCallback((list) => {
        setErrors(list);
        if (list.length > 0) bumpReview();
    }, []);

    const load = useCallback(async (version, currentDraftToken) => {
        viewRequest.current?.abort();
        const controller = new AbortController();
        viewRequest.current = controller;
        const revision = editRevisionRef.current;
        const refresh = currentDraftToken != null;
        const stale = () => controller.signal.aborted || (refresh && revision !== editRevisionRef.current);
        setRefreshing(refresh);
        setPendingView(!refresh);
        setLoadError('');
        try {
            const { data: view } = await api(endpoint + (version == null ? '' : '?version=' + version), { signal: controller.signal });
            if (stale()) return;
            const definition = view.design ?? (view.selected_version > 0 ? view.published ?? view.inspection?.frozen : null);
            const normalized = definition ? normalizeDesign(definition) : null;
            const cleanDraft = view.selected_version === 0 && canCleanDraftRef.current;
            const next = cleanDraft ? pruneCascadeRechecks(normalized) : normalized;
            if (currentDraftToken && view.selected_version === 0 && (view.draft_token ?? view.draft?.token) === currentDraftToken) {
                setData(view);
                setInspectionErrors(next ? routeErrors(view.inspection?.errors, next) : []);
                setConflict(false);
                return;
            }
            lastSave.current = null;
            savingPromiseRef.current = null;
            setSaving(null);
            setHistory({ ...emptyHistory, present: { design: next, pendingTemplateSync: false } });
            // normalizeDesign also drops unknown IDs. Let editors save either repair without an unrelated edit.
            const repaired = cleanDraft && definition?.steps?.some((step, index) =>
                (step.failure_routing?.cascade_recheck_step_ids?.length ?? 0)
                    > (next.steps[index].failure_routing?.cascade_recheck_step_ids?.length ?? 0));
            setBaseline(repaired ? '' : JSON.stringify(next));
            setData(view);
            setSelectedStepId(null);
            setSelectedEdge(null);
            setFocus({});
            setInspectionErrors(next ? routeErrors(view.inspection?.errors, next) : []);
            setConflict(false);
        } catch (failure) {
            if (!stale()) {
                const msg = routeErrorText(failure);
                if (refresh) pushToast(msg, 'err');
                else setLoadError(msg);
            }
        } finally {
            if (!controller.signal.aborted) {
                setPendingView(false);
                setRefreshing(false);
            }
        }
    }, [endpoint, setInspectionErrors, pushToast]);

    useEffect(() => {
        // The first response needs the editor's permission to repair stale draft references.
        if (authPending) return;
        load();
        return () => {
            viewRequest.current?.abort();
            lastSave.current = null;
        };
    }, [authPending, load]);

    const overlayOpen = Boolean(
        confirmation || blueprintOpen || Boolean(upgradeTarget) || showActions || showDocs || simulate || excelOpen
        || publishOpen || deleteStepId || paletteOpen || shortcutsOpen || drawerOverlayOpen,
    );
    const canRefresh = draft && !dirty && !busy && !refreshing && !saving && !overlayOpen;
    const refreshDraft = useCallback(() => {
        if (canRefresh) load(undefined, token);
    }, [canRefresh, load, token]);

    useEffect(() => {
        if (!canRefresh) return;
        window.addEventListener('focus', refreshDraft);
        return () => window.removeEventListener('focus', refreshDraft);
    }, [canRefresh, refreshDraft]);

    const update = useCallback((transform, meta) => {
        if (busy || !canSaveDraft || (readOnly && !meta?.stepEdit)) return;
        editRevisionRef.current++;
        setHistory(({ past, present, future }) => {
            // Change the graph and its dependent NG paths in one undoable edit.
            const transformed = transform(present.design);
            const nextDesign = canEditQuality ? pruneCascadeRechecks(transformed) : transformed;
            const next = {
                design: nextDesign,
                pendingTemplateSync: meta?.syncTemplateBom ?? (present.pendingTemplateSync && nextDesign.source === present.design.source),
            };
            if (JSON.stringify(next) === JSON.stringify(present)) return { past, present, future };
            return { past: [...past.slice(-59), present], present: next, future: [] };
        });
        setErrors([]);
    }, [readOnly, busy, canSaveDraft, canEditQuality]);

    const travel = useCallback((forward) => {
        if (!canSaveDraft || busy) return;
        const canMove = forward ? history.future.length > 0 : history.past.length > 0;
        if (!canMove) return;
        editRevisionRef.current++;
        setHistory(({ past, present, future }) => {
            if (forward && future.length) return { past: [...past, present], present: future[0], future: future.slice(1) };
            if (!forward && past.length) return { past: past.slice(0, -1), present: past.at(-1), future: [present, ...future] };
            return { past, present, future };
        });
        setSelectedEdge(null);
        setErrors([]);
        pushToast(forward ? '已重做上一步' : '已撤销上一步', 'ok');
    }, [canSaveDraft, busy, history.future.length, history.past.length, pushToast]);

    useEffect(() => {
        if (!dirty) return;
        function beforeUnload(event) {
            event.preventDefault();
            event.returnValue = '';
        }
        globalThis.addEventListener('beforeunload', beforeUnload);
        return () => globalThis.removeEventListener('beforeunload', beforeUnload);
    }, [dirty]);

    function guard(next) {
        if (dirty) setConfirmation({ title: '放弃未保存修改？', message: '继续后将清除当前画布中的未保存修改。', label: '放弃并继续', action: next });
        else next();
    }

    function reportFailure(failure, snapshot = design, contextStepId = null, { openIssuesOnError = true } = {}) {
        if (failure.code === 'STALE_DRAFT') {
            setConflict(true);
            pushToast(routeErrorMessages.STALE_DRAFT, 'err');
            return;
        }
        const mapped = snapshot ? routeErrors(failure.details?.errors, snapshot, contextStepId) : [];
        setErrors(mapped);
        if (mapped.length > 0) bumpReview();
        pushToast(routeErrorText(failure, mapped), 'err');
        if (openIssuesOnError && mapped.length > 0 && !contextStepId && validateBtnRef.current) {
            setIssuesAnchor(rectFromElement(validateBtnRef.current, true));
        }
    }

    const save = useCallback(() => {
        const previous = savingPromiseRef.current;
        if (!canSaveDraft || busy || conflict || !dirty || !token || previous?.serialized === serialized) return;
        const syncTemplateBom = canEditStructure && pendingTemplateSync && !previous?.syncQueued;
        const pending = { serialized, syncQueued: syncTemplateBom || previous?.syncQueued };
        savingPromiseRef.current = pending;
        setSaving(serialized);
        pending.promise = (previous?.promise ?? Promise.resolve(token))
            .then((nextToken) => nextToken && persistDraft(nextToken, syncTemplateBom))
            .finally(() => {
                if (savingPromiseRef.current === pending) {
                    savingPromiseRef.current = null;
                    setSaving(null);
                }
            });
    }, [canSaveDraft, canEditStructure, busy, conflict, dirty, token, serialized, pendingTemplateSync, requestDesign]);

    async function persistDraft(draftToken, syncTemplateBom, { silent = false, openIssuesOnError = true } = {}) {
        const requestId = newOperationId();
        const snapshot = requestDesign;
        lastSave.current = requestId;
        try {
            let result;
            try {
                ({ data: result } = await api(endpoint + '/draft', {
                    method: 'PUT',
                    body: { token: draftToken, request_id: requestId, design: snapshot, ...(syncTemplateBom && { sync_template_bom: true }) },
                }));
            } catch (failure) {
                if (lastSave.current !== requestId) return;
                if (failure.status && !['IDEMPOTENCY_MISMATCH', 'invalid_json', 'unexpected_response'].includes(failure.code)) throw failure;
                const { data: receipt } = await api(endpoint + '/draft/receipts/' + requestId).catch(() => { throw failure; });
                if (lastSave.current !== requestId || receipt.request_id !== requestId || receipt.previous_token !== draftToken) return;
                const options = new URLSearchParams({ token: receipt.token });
                const inspection = await api(endpoint + '/inspection?' + options)
                    .then(({ data }) => data)
                    .catch((error) => error.status === 422 && error.details?.errors
                        ? { valid: false, errors: error.details.errors } : null);
                result = { save: receipt, draft: { token: receipt.token, design: snapshot }, inspection };
            }
            const receipt = result.save;
            if (lastSave.current !== requestId || receipt?.request_id !== requestId || receipt.previous_token !== draftToken) return;
            setData((view) => ({ ...view, draft: result.draft, draft_token: receipt.token, inspection: result.inspection }));
            setBaseline(serialized);
            const now = new Date();
            setSavedAt(`${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`);
            setInspectionErrors(routeErrors(result.inspection?.errors, snapshot));
            const sync = result.template_bom_sync;
            if (!silent) {
                const msg = sync ? `草稿已保存，并已同步 ${sync.created + sync.updated} 项物料到模板 BOM` : '草稿已保存';
                pushToast(msg, 'ok');
            }
            if (syncTemplateBom) {
                const clearSync = (entry) => (entry.pendingTemplateSync ? { ...entry, pendingTemplateSync: false } : entry);
                setHistory(({ past, present, future }) => ({
                    past: past.map(clearSync), present: clearSync(present), future: future.map(clearSync),
                }));
                await reloadBomOptions();
            }
            return receipt.token;
        } catch (failure) {
            if (lastSave.current === requestId) reportFailure(failure, snapshot, null, { openIssuesOnError });
        }
    }

    async function reloadBomOptions() {
        try {
            const { data: options } = await api(endpoint + '/options');
            setData((view) => ({
                ...view, materials: options.materials ?? view.materials,
                template_bom: options.template_bom ?? view.template_bom, erp_rows: options.erp_rows ?? view.erp_rows,
            }));
        } catch {
            pushToast('模板 BOM 数据刷新失败，请点击「刷新状态」重试', 'err');
        }
    }

    async function syncTemplate() {
        if (readOnly || dirty || busy || saving || refreshing || conflict || !data?.template?.id) return;
        setCommand('sync-template');
        try {
            const { data: result } = await api(`${engineeringApi}/templates/${data.template.id}/bom/sync-from-snapshot`, {
                method: 'POST',
                body: { source: design.source, revision_id: data.revision.id, version: data.selected_version ?? 0, mode: 'merge' },
            });
            pushToast(`已同步 ${result.created + result.updated} 项物料到模板 BOM`, 'ok');
            await reloadBomOptions();
        } catch (failure) {
            pushToast(Object.values(failure.details?.errors ?? {}).flat()[0] ?? routeErrorText(failure), 'err');
        } finally {
            setCommand('');
        }
    }

    async function mutate(kind) {
        if (busy || saving) return;
        const requests = {
            start: ['/draft', 'POST', data.selected_version > 0 ? { version: data.selected_version } : {}],
            discard: ['/draft', 'DELETE', { token }],
            publish: ['/publish', 'POST', { token }],
        };
        const [path, method, body] = requests[kind];
        setCommand(kind);
        try {
            const { data: result } = await api(endpoint + path, { method, body });
            setPublishOpen(false);
            await load(kind === 'start' ? 0 : result.version);
            if (kind === 'publish') {
                pushToast(`v${result.version} 已发布，工位将在下一工单生效`, 'ok');
            } else if (kind === 'discard') {
                pushToast('已删除草稿', 'ok');
            }
        } catch (failure) {
            reportFailure(failure, requestDesign, null, { openIssuesOnError: kind !== 'publish' });
        } finally {
            setCommand('');
        }
    }

    async function handlePublish() {
        if (busy || saving || conflict || !token) return;
        setCommand('publish');
        try {
            let activeToken = token;
            if (dirty) {
                const fresh = await persistDraft(token, pendingTemplateSync, { silent: true, openIssuesOnError: false });
                if (!fresh) return;
                activeToken = fresh;
            }
            const { data: result } = await api(endpoint + '/publish', {
                method: 'POST',
                body: { token: activeToken },
            });
            setPublishOpen(false);
            await load(result.version);
            pushToast(`v${result.version} 已发布，工位将在下一工单生效`, 'ok');
        } catch (failure) {
            reportFailure(failure, requestDesign, null, { openIssuesOnError: false });
        } finally {
            setCommand('');
        }
    }

    async function saveTemplate(stepToSave) {
        if (readOnly || busy) return;
        setCommand('template');
        try {
            const { data: template } = await api(engineeringApi + '/operation-templates', {
                method: 'POST',
                body: { name: stepToSave.name.trim(), step: sanitizeStepForSave(reusableStep(stepToSave)) },
            });
            setData((view) => ({ ...view, operation_templates: [...(view.operation_templates ?? []), template] }));
            pushToast(`已将「${template.name}」保存为工序模板`, 'ok');
        } catch (failure) {
            reportFailure(failure, design, stepToSave.id, { openIssuesOnError: false });
        } finally {
            setCommand('');
        }
    }

    async function deleteTemplate(template) {
        if (readOnly || busy || !template?.id) return;
        setCommand('delete-template');
        try {
            await api(engineeringApi + '/operation-templates/' + encodeURIComponent(template.id), { method: 'DELETE' });
            setData((view) => (view ? {
                ...view,
                operation_templates: (view.operation_templates ?? []).filter(({ id }) => id !== template.id),
            } : view));
            pushToast(`已删除工序模板「${template.name}」`, 'ok');
        } catch (failure) {
            if (failure.status === 404 || failure.code === 'NOT_FOUND') {
                setData((view) => (view ? {
                    ...view,
                    operation_templates: (view.operation_templates ?? []).filter(({ id }) => id !== template.id),
                } : view));
                pushToast(`工序模板「${template.name}」不存在或已被删除`, 'err');
            } else {
                reportFailure(failure);
            }
        } finally {
            setCommand('');
        }
    }

    function requestDeleteTemplate(template) {
        if (readOnly || busy || !template?.id) return;
        setConfirmation({
            title: '删除工序模板？',
            message: '确认删除工序模板「' + template.name + '」？已插入到工艺路线中的工序不受影响。',
            label: '删除模板',
            destructive: true,
            action: () => deleteTemplate(template),
        });
    }

    /* ---------- Graph & Step Mutations ---------- */
    const actionsCatalog = data?.actions ?? [];
    const catalogMap = useMemo(() => new Map(actionsCatalog.map((a) => [a.id, a])), [actionsCatalog]);

    const makeNewStep = useCallback((number, tpl = null) => {
        const templateStep = tpl?.step ?? tpl;
        const stepId = copyId('step_');
        if (templateStep && typeof templateStep === 'object' && Array.isArray(templateStep.actions)) {
            const actionIds = new Map(templateStep.actions.map(({ id }) => [id, copyId('act_')]));
            return {
                ...reusableStep(templateStep),
                id: stepId,
                name: templateStep.name ?? '新工序',
                number,
                station_id: templateStep.station_id ?? null,
                depends_on: [],
                actions: templateStep.actions.map((action) => ({
                    ...action,
                    id: actionIds.get(action.id) ?? copyId('act_'),
                    depends_on: (action.depends_on ?? []).map((id) => actionIds.get(id)).filter(Boolean),
                })),
            };
        }
        return {
            id: stepId,
            name: '新工序',
            number,
            responsible: '',
            station_id: null,
            capability_id: null,
            depends_on: [],
            actions: [],
        };
    }, []);

    const focusStepName = () => {
        setTimeout(() => {
            if (stepNameInputRef.current) {
                stepNameInputRef.current.focus();
                stepNameInputRef.current.select();
            }
        }, 120);
    };

    function addStepAfter(anchorId, tpl = null) {
        if (readOnly || busy || !design || design.steps.length >= 60) return;
        const defaultPos = layoutRouteV2(design.steps, design.graph.edges);
        const posOf = (id) => design.graph.positions[id] ?? defaultPos[id] ?? { x: 40, y: 240 };

        if (!anchorId || !design.steps.some((s) => s.id === anchorId)) {
            const maxNo = Math.max(0, ...design.steps.map((s) => Number(s.number) || 0));
            const ns = makeNewStep(design.steps.length === 0 ? 10 : freeStepNumber(design.steps, maxNo), tpl);
            const x = design.steps.length ? Math.max(...design.steps.map((s) => posOf(s.id).x)) + COL_GAP : 60;
            update((curr) => ({
                ...curr,
                steps: [...curr.steps, ns],
                graph: { ...curr.graph, positions: { ...curr.graph.positions, [ns.id]: { x, y: 240 } } },
            }));
            setSelectedStepId(ns.id);
            setDrawerTab(tpl ? 'actions' : 'basic');
            setFocus({ id: ns.id });
            if (!tpl) focusStepName();
            pushToast(`已新建工序 ${ns.number}`, 'ok', true);
            return;
        }

        const src = design.steps.find((s) => s.id === anchorId);
        const srcPos = posOf(anchorId);
        const outs = design.graph.edges.filter((e) => e.from === anchorId).map((e) => design.steps.find((s) => s.id === e.to)).filter(Boolean)
            .sort((a, b) => (a.number ?? 0) - (b.number ?? 0));
        const ns = makeNewStep(freeStepNumber(design.steps, Number(src.number) || 0, outs[0]?.number ? Number(outs[0].number) : null), tpl);
        update((curr) => {
            const nextPos = { ...curr.graph.positions };
            for (const s of curr.steps) {
                const p = nextPos[s.id] ?? defaultPos[s.id] ?? { x: 40, y: 240 };
                nextPos[s.id] = p.x >= srcPos.x + 10 ? { x: p.x + COL_GAP, y: p.y } : p;
            }
            nextPos[ns.id] = { x: srcPos.x + COL_GAP, y: srcPos.y };
            const nextEdges = [
                ...curr.graph.edges.map((e) => (e.from === anchorId ? { from: ns.id, to: e.to } : e)),
                { from: anchorId, to: ns.id },
            ];
            return {
                ...curr,
                steps: [...curr.steps, ns],
                graph: { ...curr.graph, positions: nextPos, edges: nextEdges },
            };
        });
        setSelectedEdge(null);
        setSelectedStepId(ns.id);
        setDrawerTab(tpl ? 'actions' : 'basic');
        setFocus({ id: ns.id });
        if (!tpl) focusStepName();
        pushToast(`已在工序 ${src.number ?? src.id} 之后串行插入工序 ${ns.number}`, 'ok', true);
    }

    function addBranchStep(srcId, x, y) {
        if (readOnly || busy || !design || design.steps.length >= 60) return;
        const src = design.steps.find((s) => s.id === srcId);
        if (!src) return;
        const ns = makeNewStep(freeStepNumber(design.steps, (Number(src.number) || 0) + 4));
        update((curr) => ({
            ...curr,
            steps: [...curr.steps, ns],
            graph: {
                ...curr.graph,
                positions: { ...curr.graph.positions, [ns.id]: { x, y } },
                edges: [...curr.graph.edges, { from: srcId, to: ns.id }],
            },
        }));
        setSelectedEdge(null);
        setSelectedStepId(ns.id);
        setDrawerTab('basic');
        focusStepName();
        const outCount = design.graph.edges.filter((e) => e.from === srcId).length + 1;
        pushToast(`已从工序 ${src.number ?? src.id} 拉出新工序 ${ns.number}${outCount > 1 ? `（${outCount} 路并行）` : ''}`, 'ok', true);
    }

    function addStandaloneStep(x, y) {
        if (readOnly || busy || !design || design.steps.length >= 60) return;
        const maxNo = Math.max(0, ...design.steps.map((s) => Number(s.number) || 0));
        const ns = makeNewStep(freeStepNumber(design.steps, maxNo));
        update((curr) => ({
            ...curr,
            steps: [...curr.steps, ns],
            graph: { ...curr.graph, positions: { ...curr.graph.positions, [ns.id]: { x, y } } },
        }));
        setSelectedEdge(null);
        setSelectedStepId(ns.id);
        setDrawerTab('basic');
        focusStepName();
        pushToast(`已新建工序 ${ns.number}，拖右侧 ⊕ 可连到下游`, 'ok', true);
    }

    function insertOnEdge(fromId, toId) {
        if (readOnly || busy || !design || design.steps.length >= 60) return;
        const F = design.steps.find((s) => s.id === fromId);
        const T = design.steps.find((s) => s.id === toId);
        if (!F || !T) return;
        const defaultPos = layoutRouteV2(design.steps, design.graph.edges);
        const fPos = design.graph.positions[fromId] ?? defaultPos[fromId] ?? { x: 40, y: 240 };
        const tPos = design.graph.positions[toId] ?? defaultPos[toId] ?? { x: 325, y: 240 };
        const ns = makeNewStep(freeStepNumber(design.steps, Number(F.number) || 0, Number(T.number) || null));

        update((curr) => {
            const nextPos = { ...curr.graph.positions };
            let nx;
            let ny;
            if (tPos.x - fPos.x >= COL_GAP * 2) {
                nx = Math.round(((fPos.x + tPos.x) / 2) / 5) * 5;
                ny = Math.round(((fPos.y + tPos.y) / 2) / 5) * 5;
            } else {
                for (const s of curr.steps) {
                    const p = nextPos[s.id] ?? defaultPos[s.id] ?? { x: 40, y: 240 };
                    nextPos[s.id] = p.x >= tPos.x - 10 ? { x: p.x + COL_GAP, y: p.y } : p;
                }
                nx = fPos.x + COL_GAP;
                ny = tPos.y;
            }
            nextPos[ns.id] = { x: nx, y: ny };
            const nextEdges = [
                ...curr.graph.edges.filter((e) => !(e.from === fromId && e.to === toId)),
                { from: fromId, to: ns.id },
                { from: ns.id, to: toId },
            ];
            return {
                ...curr,
                steps: [...curr.steps, ns],
                graph: { ...curr.graph, positions: nextPos, edges: nextEdges },
            };
        });
        setSelectedEdge(null);
        setSelectedStepId(ns.id);
        setDrawerTab('basic');
        focusStepName();
        pushToast(`已在 ${F.number ?? F.id} → ${T.number ?? T.id} 之间插入工序 ${ns.number}`, 'ok', true);
    }

    function copyStep(sid) {
        if (readOnly || busy || !design) return;
        const src = design.steps.find((s) => s.id === sid);
        if (!src) return;
        const filteredActions = (src.actions ?? []).filter((a) => {
            const kind = resolveActionKind(a, catalogMap);
            return ACTION_CATALOG[kind]?.once !== 'route';
        });
        addStepAfter(sid, {
            ...reusableStep(src),
            name: `${src.name || '工序'}（副本）`,
            actions: filteredActions,
        });
    }

    const moveStep = useCallback((id, pos) => {
        update((curr) => ({
            ...curr,
            graph: {
                ...curr.graph,
                positions: {
                    ...curr.graph.positions,
                    [id]: { x: Math.max(-100000, Math.min(100000, pos.x)), y: Math.max(-100000, Math.min(100000, pos.y)) },
                },
            },
        }));
    }, [update]);

    const connectEdge = useCallback((from, to) => {
        if (!design) return;
        const warning = connectionProblem(design.steps, design.graph.edges, { from, to });
        if (warning) {
            pushToast(warning, 'warn');
            return;
        }
        update((curr) => ({ ...curr, graph: { ...curr.graph, edges: [...curr.graph.edges, { from, to }] } }));
        setSelectedEdge(null);
        const F = design.steps.find((s) => s.id === from);
        const T = design.steps.find((s) => s.id === to);
        const o = design.graph.edges.filter((e) => e.from === from).length + 1;
        const i = design.graph.edges.filter((e) => e.to === to).length + 1;
        pushToast(
            `已连线 ${F?.number ?? from} → ${T?.number ?? to}${o > 1 ? `（${o} 路并行）` : i > 1 ? `（${i} 路汇合）` : ''}`,
            'ok',
            true,
        );
    }, [design, update, pushToast]);

    const removeEdge = useCallback((from, to) => {
        if (!design) return;
        update((curr) => ({
            ...curr,
            graph: { ...curr.graph, edges: curr.graph.edges.filter((e) => !(e.from === from && e.to === to)) },
        }));
        setSelectedEdge(null);
        const F = design.steps.find((s) => s.id === from);
        const T = design.steps.find((s) => s.id === to);
        pushToast(`已删除连线 ${F?.number ?? from} → ${T?.number ?? to}`, 'ok', true);
    }, [design, update, pushToast]);

    const setNgTarget = useCallback((sid, targetId) => {
        if (!design) return;
        update((curr) => ({
            ...curr,
            steps: curr.steps.map((s) => {
                if (s.id !== sid) return s;
                if (!targetId) {
                    const next = { ...s };
                    delete next.failure_routing;
                    return next;
                }
                return {
                    ...s,
                    failure_routing: { ...(s.failure_routing ?? {}), mode: 'route_back', target_step_id: targetId },
                };
            }),
        }));
        setSelectedEdge(null);
        const S = design.steps.find((s) => s.id === sid);
        const T = targetId ? design.steps.find((s) => s.id === targetId) : null;
        pushToast(
            T ? `工序 ${S?.number ?? sid} 的 NG 品将返回 ${T.number ?? targetId} 返修` : `已取消工序 ${S?.number ?? sid} 的 NG 返修流向`,
            'ok',
            true,
        );
    }, [design, update, pushToast]);

    function deleteStepWithBridge(sid) {
        if (!design || !sid) return;
        const target = design.steps.find((s) => s.id === sid);
        update((curr) => {
            const removedActions = new Set(curr.steps.find((s) => s.id === sid)?.actions?.map((a) => a.id) ?? []);
            const bridged = bridgeEdgesOnDelete(curr.graph.edges, sid);
            return normalizeDesign({
                ...curr,
                steps: curr.steps.filter((s) => s.id !== sid).map((s) => ({
                    ...s,
                    depends_on: s.depends_on?.filter((id) => id !== sid),
                    actions: (s.actions ?? []).map((a) => ({
                        ...a,
                        depends_on: a.depends_on?.filter((id) => !removedActions.has(id)),
                    })),
                })),
                graph: { ...curr.graph, edges: bridged },
                bom: curr.bom.map((row) => {
                    if (row.step_id === sid) {
                        const next = { ...row, step_id: null };
                        delete next.issue_step_id;
                        return next;
                    }
                    if (row.issue_step_id === sid) {
                        const next = { ...row };
                        delete next.issue_step_id;
                        return next;
                    }
                    return row;
                }),
            });
        });
        setDeleteStepId(null);
        setSelectedEdge(null);
        if (selectedStepId === sid) setSelectedStepId(null);
        pushToast(`已删除工序 ${target?.number ?? sid}，上下游已自动接上`, 'ok', true);
    }

    function autoLayout() {
        if (!design?.steps?.length) return;
        const nextPositions = layoutRouteV2(design.steps, design.graph.edges);
        update((curr) => ({ ...curr, graph: { ...curr.graph, positions: nextPositions } }));
        pushToast('已按工艺流向重新排布', 'ok', true);
    }

    function changeSelectedStep(next) {
        update((curr) => {
            const original = curr.steps.find((s) => s.id === selectedStepId);
            if (!original) return curr;
            const entry = typeof next === 'function' ? next(original) : next;
            if (!canEditStructure) {
                return { ...curr, steps: curr.steps.map((step) => step.id === original.id ? entry : step) };
            }
            const retained = new Set((entry.actions ?? []).map((a) => a.id));
            const removed = new Set((original.actions ?? []).filter((a) => !retained.has(a.id)).map((a) => a.id));
            return {
                ...curr,
                steps: curr.steps.map((s) => {
                    const updated = s.id === entry.id ? entry : s;
                    return removed.size ? {
                        ...updated,
                        actions: (updated.actions ?? []).map((a) => ({
                            ...a,
                            depends_on: a.depends_on?.filter((id) => !removed.has(id)),
                        })),
                    } : updated;
                }),
            };
        }, { stepEdit: true });
    }

    function renameSelectedStep(nextId) {
        update((curr) => renameStepReferences(curr, selectedStepId, nextId));
        setSelectedStepId(nextId);
    }

    /* ---------- BOM Mutations (unified for both Step Drawer and BOM Workspace) ---------- */
    const handleUpdateBom = useCallback((actionType, payload) => {
        if (readOnly || !design) return;
        if (actionType === 'requestUpgrade') {
            setUpgradeTarget(payload);
            return;
        }
        const rows = resolvedBomRows(design, data);
        const templateById = new Map((data?.template_bom ?? []).map((item) => [Number(item.material_id), item]));

        const mapAllEntries = (mapper) => update((curr) => ({
            ...curr,
            bom: rows.map((row) => mapper(row)),
        }));

        if (actionType === 'assign') {
            const uidSet = new Set(payload.uids);
            const nextStepId = payload.stepId ?? null;
            const catalogMap = new Map((data?.actions ?? []).map((a) => [a.id, a]));
            const allowedIssueIds = nextStepId ? new Set(validIssueSteps(design, nextStepId, catalogMap).map((s) => s.id)) : new Set();
            mapAllEntries((row) => {
                if (!uidSet.has(row.uid)) return row.entry;
                const next = { ...row.entry, step_id: nextStepId };
                if (!nextStepId || !next.issue_step_id || next.issue_step_id === nextStepId || !allowedIssueIds.has(next.issue_step_id)) {
                    delete next.issue_step_id;
                }
                return next;
            });
            return;
        }
        if (actionType === 'adoptPreIssued') {
            const targetUid = payload.uid;
            const bindStepId = payload.bindStepId;
            mapAllEntries((row) => {
                if (row.uid !== targetUid) return row.entry;
                const issueStepId = row.issueStepId ?? row.stepId;
                if (!issueStepId || issueStepId === bindStepId) return row.entry;
                const next = {
                    ...row.entry,
                    step_id: bindStepId,
                    issue_step_id: issueStepId,
                    supply_mode: 'factory_bind',
                };
                delete next.supplier_qty;
                return next;
            });
            return;
        }
        if (actionType === 'setIssueStep') {
            const uidSet = new Set(payload.uids);
            const issueStepId = payload.issueStepId ?? null;
            mapAllEntries((row) => {
                if (!uidSet.has(row.uid) || row.mode === 'supplier_provided') return row.entry;
                const next = { ...row.entry };
                if (!issueStepId || !row.stepId || issueStepId === row.stepId) {
                    delete next.issue_step_id;
                } else {
                    next.issue_step_id = issueStepId;
                }
                return next;
            });
            return;
        }
        if (actionType === 'patch') {
            mapAllEntries((row) => {
                if (row.uid !== payload.uid) return row.entry;
                const next = { ...row.entry, ...payload.changes };
                if (Object.hasOwn(payload.changes, 'capture_mode')) {
                    next.capture_mode = payload.changes.capture_mode || undefined;
                    // 未指定供料方式的行继续自动推导，已写入的旧默认值随采集方式同步。
                    if (row.entry.supply_mode === defaultSupplyMode(row.effectiveCaptureMode)) {
                        next.supply_mode = defaultSupplyMode(next.capture_mode ?? row.materialTrackingType);
                    }
                }
                if (next.supply_mode === 'supplier_provided' || !next.issue_step_id || next.issue_step_id === next.step_id) {
                    delete next.issue_step_id;
                }
                return next;
            });
            return;
        }
        if (actionType === 'batchSupply') {
            const uidSet = new Set(payload.uids);
            const mode = payload.mode;
            mapAllEntries((row) => {
                if (!uidSet.has(row.uid)) return row.entry;
                if (mode === 'supplier_provided') {
                    const next = { ...row.entry, supply_mode: mode, requires_line_sign: undefined, ...(row.source === 'trial' ? { qty: row.qty || '0', supplier_qty: row.supplierQty || '1' } : {}) };
                    delete next.issue_step_id;
                    return next;
                }
                return { ...row.entry, supply_mode: mode, supplier_qty: undefined };
            });
            return;
        }
        if (actionType === 'batchSign') {
            const uidSet = new Set(payload.uids);
            mapAllEntries((row) => (uidSet.has(row.uid) && row.mode !== 'supplier_provided' && !row.signRequired
                ? { ...row.entry, requires_line_sign: payload.on ? undefined : false } : row.entry));
            return;
        }
        if (design.source === 'trial' && (actionType === 'addTrial' || actionType === 'changeMaterial')) {
            const mat = payload.material;
            const id = Number(mat.id);
            const tpl = templateById.get(id);
            const mode = tpl?.supply_mode ?? defaultSupplyMode(mat.tracking_type ?? 'none');
            const revision = trialRevision(mat, payload.revision);
            if (actionType === 'addTrial') {
                update((curr) => ({
                    ...curr,
                    bom: [{ id, revision, qty: '1', step_id: payload.stepId ?? null, supply_mode: mode }, ...curr.bom],
                }));
                return;
            }
            mapAllEntries((row) => {
                if (row.uid !== payload.uid) return row.entry;
                if (row.materialId === id) {
                    return { ...row.entry, revision: payload.revision ?? (row.revision || revision) };
                }
                const keepSupplier = !tpl?.supply_mode && row.entry.supply_mode === 'supplier_provided';
                return {
                    ...row.entry,
                    id,
                    revision,
                    capture_mode: undefined,
                    ...(mat.is_manufactured && mat.tracking_type === 'serial' ? { requires_line_sign: undefined } : {}),
                    supply_mode: keepSupplier ? 'supplier_provided' : mode,
                    ...(keepSupplier ? {} : { supplier_qty: undefined }),
                };
            });
            return;
        }
        if (actionType === 'duplicate' && design.source === 'trial') {
            const idx = rows.findIndex((r) => r.uid === payload.uid);
            if (idx < 0) return;
            update((curr) => {
                const next = [...curr.bom];
                next.splice(idx + 1, 0, { ...curr.bom[idx] });
                return { ...curr, bom: next };
            });
            return;
        }
        if (actionType === 'delete' && design.source === 'trial') {
            const uidSet = new Set(payload.uids);
            update((curr) => ({
                ...curr,
                bom: rows.filter((r) => !uidSet.has(r.uid)).map((r) => r.entry),
            }));
        }
    }, [readOnly, design, data, update]);

    const handleMaterialUpgraded = useCallback((target, updatedMaterial) => {
        const nextTracking = updatedMaterial?.tracking_type ?? target.toType;
        const patchRow = (item) => (Number(item.id) === Number(target.materialId)
            ? { ...item, tracking_type: nextTracking }
            : item);
        setData((view) => (view ? {
            ...view,
            materials: view.materials?.map(patchRow),
            erp_rows: view.erp_rows?.map(patchRow),
            template_bom: view.template_bom?.map((row) => (Number(row.material_id) === Number(target.materialId)
                ? { ...row, tracking_type: nextTracking, effective_supply_mode: row.supply_mode ?? defaultSupplyMode(nextTracking) }
                : row)),
        } : view));
        if (design && data) {
            const rows = resolvedBomRows(design, data);
            update((curr) => ({
                ...curr,
                bom: rows.map((row) => {
                    if (row.uid !== target.uid) return row.entry;
                    const next = { ...row.entry, capture_mode: target.toType };
                    if (row.entry.supply_mode === defaultSupplyMode(row.effectiveCaptureMode)
                        && row.entry.supply_mode !== 'supplier_provided') {
                        next.supply_mode = defaultSupplyMode(target.toType);
                    }
                    return next;
                }),
            }));
        }
        setUpgradeTarget(null);
        const label = CAPTURE_MODE_LABELS[nextTracking] ?? nextTracking;
        pushToast(`已将物料 ${updatedMaterial?.code ?? target.code ?? target.materialId} 升级为${label}并应用到当前工艺行`, 'ok');
    }, [design, data, update, pushToast]);

    function handleAutoClassifyBom() {
        if (readOnly || !design) return;
        const rows = resolvedBomRows(design, data);
        let changed = 0;
        const nextBom = rows.map(({ entry, rawTrackingType, captureMode, effectiveCaptureMode, preset, source }) => {
            if (!preset && ((!captureMode && !rawTrackingType) || entry.supply_mode === 'supplier_provided')) return entry;
            const nextMode = preset ?? defaultSupplyMode(effectiveCaptureMode);
            if (entry.supply_mode !== nextMode) changed++;
            return {
                ...entry,
                supply_mode: nextMode,
                supplier_qty: nextMode === 'supplier_provided' || (!preset && source === 'erp' && effectiveCaptureMode === 'serial')
                    ? entry.supplier_qty : undefined,
                ...(nextMode === 'supplier_provided' && { requires_line_sign: undefined }),
            };
        });
        update((curr) => ({ ...curr, bom: nextBom }));
        pushToast(
            changed ? `已按追溯属性与模板预设调整 ${changed} 项供料方式` : '供料方式已全部符合物料属性',
            'ok',
            changed > 0,
        );
    }

    function handleImportTemplateBom() {
        if (readOnly || !design || !(data?.template_bom?.length)) return;
        const stepsByNumber = new Map(design.steps.filter((s) => s.number).map((s) => [Number(s.number), s.id]));
        const materials = new Map((data.materials ?? []).map((mat) => [Number(mat.id), mat]));
        update((curr) => ({
            ...curr,
            bom: data.template_bom.map((item) => ({
                id: item.material_id,
                revision: trialRevision(materials.get(Number(item.material_id)), item.revision),
                qty: String(item.quantity_per_unit),
                step_id: stepsByNumber.get(Number(item.step_number)) ?? null,
                ...(item.effective_supply_mode ? { supply_mode: item.effective_supply_mode } : {}),
            })),
        }));
        pushToast(`已从模板 BOM 导入 ${data.template_bom.length} 项物料`, 'ok', true);
    }

    function quickFixMaterialBind(stepId) {
        if (readOnly || !design) return;
        const version = latestActionVersionForKind(actionsCatalog, 'material_bind');
        if (!version) {
            pushToast('标准动作库中缺少「物料扫码安装」动作版本', 'warn');
            return;
        }
        update((curr) => ({
            ...curr,
            steps: curr.steps.map((s) => {
                if (s.id !== stepId) return s;
                if ((s.actions ?? []).some((a) => resolveActionKind(a, catalogMap) === 'material_bind')) return s;
                const entry = createActionEntry('material_bind', version);
                return { ...s, actions: orderPinnedActions([...(s.actions ?? []), entry], catalogMap) };
            }),
        }));
        setIssuesAnchor(null);
        setActiveView('flow');
        setSelectedStepId(stepId);
        setDrawerTab('actions');
        pushToast('已补加「物料扫码安装」动作', 'ok', true);
    }

    /* ---------- Blueprints ---------- */
    async function openBlueprintModal() {
        setBlueprintOpen(true);
        setBlueprintError('');
        if (blueprints.length) return;
        setCommand('load-blueprints');
        try {
            const { data: list } = await api(engineeringApi + '/route-blueprints');
            setBlueprints(list ?? []);
            if (list?.[0]?.id) setBlueprintId(list[0].id);
        } catch (failure) {
            setBlueprintError(routeErrorText(failure));
        } finally {
            setCommand('');
        }
    }

    async function applyBlueprint() {
        if (!blueprintId || !token || busy || saving || conflict) return;
        setBlueprintError('');
        setCommand('blueprint');
        try {
            await api(endpoint + '/apply-blueprint', {
                method: 'POST',
                body: { blueprint: blueprintId, edit_token: token, ...(design?.line_id ? { line_id: design.line_id } : {}) },
            });
            setBlueprintOpen(false);
            await load(0);
            pushToast('已套用选定工艺蓝图到当前草稿', 'ok');
        } catch (failure) {
            if (failure.code === 'STALE_DRAFT') setConflict(true);
            setBlueprintError(routeErrorText(failure));
        } finally {
            setCommand('');
        }
    }

    /* ---------- Derived Issues & Governance Reasons ---------- */
    const allIssues = useMemo(() => computeRouteIssues(design, data, errors, readOnly), [design, data, errors, readOnly]);
    const blockingCount = allIssues.filter((i) => i.lv === 'err').length;
    const unassignedBomCount = bomRows.filter((b) => !b.stepId).length;
    const selectedStep = design?.steps?.find((s) => s.id === selectedStepId) ?? null;

    const serverProblemsByStep = useMemo(() => Object.fromEntries((design?.steps ?? []).map((s) => [s.id, [
        ...new Set(errors.filter(({ stepId }) => stepId === s.id).map(({ message }) => message)),
    ]])), [design, errors]);

    const nextVersion = (Math.max(0, ...(data?.versions ?? []).map((v) => v.version)) || 0) + 1;
    const waitReason = busy ? '正在处理，请稍候。' : refreshing ? '正在刷新草稿状态，请稍候。' : '';
    const saveReason = saving ? '正在保存草稿，请稍候。' : '';
    const lockReason = waitReason || saveReason || (conflict ? '草稿版本已变化，请重新加载。' : '');
    const setupReason = data?.revision?.lifecycle_status && data.revision.lifecycle_status !== 'released' ? '请先发布产品版本。'
        : data && !data.template && data.revision?.lifecycle_status === 'released' ? '请先关联工艺模板。'
            : data?.template?.is_active === false ? '请先启用工艺模板。'
                : data?.product?.is_active === false ? '请先启用产品。' : '';
    const newDraftReason = waitReason || setupReason;
    const refreshReason = waitReason || saveReason || (dirty ? '请先保存或放弃当前修改。' : overlayOpen ? '请先关闭当前对话框。' : '');

    const confirmMutation = (kind, title, message, label) => setConfirmation({
        title, message, label, destructive: kind === 'discard', action: () => mutate(kind),
    });

    const jumpToIssue = useCallback((it) => {
        setIssuesAnchor(null);
        if (it.go?.bom) {
            setActiveView('bom');
            setBomScope(it.go.bom);
            return;
        }
        if (it.go?.basics) {
            setActiveView('basics');
            return;
        }
        if (it.go?.step) {
            setActiveView('flow');
            setSelectedStepId(it.go.step);
            if (it.go.tab) setDrawerTab(it.go.tab);
            setFocus({ id: it.go.step });
        }
    }, []);

    /* ---------- Global Keyboard Shortcuts ---------- */
    useEffect(() => {
        function onKeyDown(e) {
            if (overlayOpen || e.defaultPrevented) return;
            if (e.key === 'Escape') {
                if (issuesAnchor) { setIssuesAnchor(null); return; }
                if (moreAnchor) { setMoreAnchor(null); return; }
            }
            if (overlayRootRef.current?.querySelector('.rd2-pop, [role="dialog"]')) return;
            const typing = Boolean(e.target?.closest?.('input, textarea, select, [contenteditable]'));
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                save();
                return;
            }
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                if (design) setPaletteOpen((v) => !v);
                return;
            }
            if ((e.ctrlKey || e.metaKey) && !e.altKey && !typing && ['z', 'y'].includes(e.key.toLowerCase())) {
                e.preventDefault();
                travel(e.key.toLowerCase() === 'y' || e.shiftKey);
                return;
            }
            if ((e.ctrlKey || e.metaKey) && e.key === '0' && activeView === 'flow') {
                e.preventDefault();
                canvasActionsRef.current?.fitView?.(true);
                return;
            }
            if (e.key === 'Escape') {
                if (selectedEdge) { setSelectedEdge(null); return; }
                if (selectedStepId) { setSelectedStepId(null); return; }
            }
            if (typing) return;
            if ((e.key === 'Delete' || e.key === 'Backspace') && activeView === 'flow' && !readOnly) {
                if (selectedEdge) {
                    e.preventDefault();
                    if (selectedEdge.type === 'flow') removeEdge(selectedEdge.f, selectedEdge.t);
                    else setNgTarget(selectedEdge.f, null);
                    return;
                }
                if (selectedStepId) {
                    e.preventDefault();
                    setDeleteStepId(selectedStepId);
                    return;
                }
            }
            if ((e.key === '[' || e.key === ']') && selectedStepId && design?.steps?.length) {
                const sorted = [...design.steps].sort((a, b) => (a.number ?? 9999) - (b.number ?? 9999));
                const idx = sorted.findIndex((s) => s.id === selectedStepId);
                const next = sorted[idx + (e.key === '[' ? -1 : 1)];
                if (next) setSelectedStepId(next.id);
            }
            if (e.key === '/' && activeView === 'bom') {
                e.preventDefault();
                bomSearchRef.current?.focus();
            }
        }
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [save, travel, design, activeView, issuesAnchor, moreAnchor, overlayOpen, selectedEdge, selectedStepId, readOnly, removeEdge, setNgTarget]);

    const moreMenuItems = [
        ...(draft ? [{ t: '刷新状态', Icon: RefreshCw, disabled: !canRefresh, title: refreshReason || undefined, onClick: refreshDraft }] : []),
        ...(engineer && draft ? [
            { t: '套用工艺蓝图…', Icon: Layers, disabled: Boolean(lockReason) || !token, title: lockReason || (!token ? '缺少编辑凭证，请刷新' : undefined), onClick: openBlueprintModal },
            { t: '从 Excel 导入', Icon: FileSpreadsheet, disabled: Boolean(lockReason), title: lockReason || undefined, onClick: () => setExcelOpen(true) },
        ] : []),
        ...(engineer ? [{ t: '标准动作库', Icon: Library, disabled: busy, title: waitReason || undefined, onClick: () => setShowActions(true) }] : []),
        ...(canViewDocuments ? [{ t: '工程图纸 / 3D', Icon: FolderKanban, disabled: busy, title: waitReason || undefined, onClick: () => setShowDocs(true) }] : []),
        ...(design ? [{ t: '校验 / 试运行', Icon: Zap, disabled: busy, title: waitReason || undefined, onClick: () => setSimulate(true) }] : []),
        '-',
        { t: '键盘快捷键', Icon: Command, onClick: () => setShortcutsOpen(true) },
        ...(engineer && draft ? ['-', {
            t: '删除草稿', Icon: Trash2, danger: true, disabled: Boolean(lockReason), title: lockReason || undefined,
            onClick: () => confirmMutation('discard', '删除草稿？', '此操作会删除服务器草稿及当前未保存的修改。', '删除草稿'),
        }] : []),
    ];

    const stepToDelete = deleteStepId ? design?.steps?.find((s) => s.id === deleteStepId) : null;

    return (
        <OverlayRootContext.Provider value={overlayRootRef}>
            <div
                className="rd2-studio rd-editor"
                style={drawerWidth ? { '--rd-drawer-w': `${drawerWidth}px` } : undefined}
            >
                {/* Top bar */}
                <header className="rd2-topbar rd-governance">
                    <div className="rd2-tb-left">
                        <Link
                            className="rd2-btn rd2-btn-ghost rd2-btn-icon"
                            title="返回工艺路线列表"
                            aria-label="返回工艺路线列表"
                            to={routesPath}
                            onClick={(event) => {
                                if (!dirty || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                                event.preventDefault();
                                guard(() => navigate(routesPath));
                            }}
                        >
                            <ArrowLeft size={16} />
                        </Link>
                        <div className="rd2-route-mark"><Workflow size={18} /></div>
                        <div className="rd2-route-title">
                            <h1>{design?.title || data?.product?.name || '工艺路线设计器'}</h1>
                            <div className="sub">
                                <span className="rd2-mono">{design?.doc_code || data?.product?.code || '—'}</span>
                                <span className="rd2-faint">·</span>
                                <span>{design?.doc_revision || data?.revision?.revision_code || '—'}</span>
                                {data && (
                                    <select
                                        aria-label="路线版本"
                                        className={`rd2-ver-select ${data.selected_version > 0 ? 'pub' : ''}`}
                                        value={design ? data.selected_version : ''}
                                        disabled={busy || Boolean(saving)}
                                        onChange={(e) => {
                                            const ver = Number(e.target.value);
                                            guard(() => load(ver));
                                        }}
                                    >
                                        {!design && <option value="">暂无版本</option>}
                                        {data.draft && <option value={0}>v0 草稿</option>}
                                        {(data.versions ?? []).map(({ version }) => (
                                            <option key={version} value={version}>v{version} 只读快照</option>
                                        ))}
                                    </select>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Center 3-view switcher */}
                    {design ? (
                        <nav className="rd2-nav" aria-label="工艺设计器视图">
                            <button type="button" className={activeView === 'flow' ? 'on' : ''} onClick={() => setActiveView('flow')}>
                                <Workflow size={15} />工艺流程<span className="rd2-count">{design.steps?.length ?? 0}</span>
                            </button>
                            <button type="button" className={activeView === 'bom' ? 'on' : ''} onClick={() => setActiveView('bom')}>
                                <Package size={15} />物料分配
                                {unassignedBomCount > 0
                                    ? <span className="rd2-count warn" title="未分配工序">{unassignedBomCount}</span>
                                    : <span className="rd2-count">{bomRows.length}</span>}
                            </button>
                            <button type="button" className={activeView === 'basics' ? 'on' : ''} onClick={() => setActiveView('basics')}>
                                <ClipboardCheck size={15} />基础与终检
                            </button>
                        </nav>
                    ) : <div />}

                    {/* Right actions */}
                    <div className="rd2-tb-right">
                        {design && (
                            <span className={`rd2-save-state ${dirty ? 'dirty' : ''}`} role="status">
                                <span className="d" />
                                {saving ? '保存中…' : dirty ? '有未保存的更改' : !canSaveDraft ? '只读快照' : savedAt ? `已保存 · ${savedAt}` : '已同步'}
                            </span>
                        )}
                        {design && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-ghost rd2-btn-icon"
                                title="搜索工序 / 物料 / 命令（Ctrl K）"
                                aria-label="快捷搜索"
                                onClick={() => setPaletteOpen(true)}
                            >
                                <Search size={16} />
                            </button>
                        )}
                        {design && (
                            <button
                                ref={validateBtnRef}
                                type="button"
                                className="rd2-btn rd2-btn-outline rd2-vbtn"
                                onMouseDown={(e) => {
                                    if (issuesAnchor) e.stopPropagation();
                                }}
                                onClick={(e) => {
                                    const rect = rectFromElement(e.currentTarget, true);
                                    setIssuesAnchor((prev) => (prev ? null : rect));
                                }}
                            >
                                <ShieldCheck size={15} />校验
                                {allIssues.length > 0 && (
                                    <span className={`rd2-count ${blockingCount ? 'err' : 'warn'}`}>{allIssues.length}</span>
                                )}
                            </button>
                        )}
                        {data && engineer && !data.draft && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-primary"
                                disabled={Boolean(newDraftReason)}
                                aria-label={newDraftReason ? `新建草稿，${newDraftReason}` : undefined}
                                title={newDraftReason || undefined}
                                onClick={() => mutate('start')}
                            >
                                <Plus size={15} />新建草稿
                            </button>
                        )}
                        {data && canSaveDraft && (
                            <>
                                <div className="rd2-divider-v" />
                                <button
                                    type="button"
                                    className="rd2-btn rd2-btn-outline"
                                    disabled={busy || conflict || !dirty || !token || saving === serialized}
                                    aria-label={saving === serialized ? '正在保存草稿' : '保存草稿'}
                                    title={waitReason || (conflict ? '请重新加载最新草稿' : !token ? '缺少编辑凭证，请刷新' : !dirty ? '没有未保存的修改' : saving === serialized ? saveReason : 'Ctrl S')}
                                    onClick={save}
                                >
                                    <Save size={15} />{saving === serialized ? '保存中…' : '保存草稿'}
                                </button>
                                {canEditStructure && <button
                                    type="button"
                                    className="rd2-btn rd2-btn-primary"
                                    disabled={busy || Boolean(saving) || conflict}
                                    aria-label={busy || saving || conflict ? `发布 v${nextVersion}，${lockReason}` : undefined}
                                    title={lockReason || setupReason || `发布为 v${nextVersion} 正式版本`}
                                    onClick={() => setPublishOpen(true)}
                                >
                                    <Send size={15} />发布 v{nextVersion}
                                </button>}
                            </>
                        )}
                        {data && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-ghost rd2-btn-icon"
                                title="更多操作"
                                aria-label="更多操作"
                                onClick={(e) => setMoreAnchor(rectFromElement(e.currentTarget, true))}
                            >
                                <MoreHorizontal size={16} />
                            </button>
                        )}
                    </div>
                </header>

                {data && !engineer && scopes.length > 0 && (
                    <div className="rd2-banners">
                        <span className="rd2-badge rd2-b-teal" role="status">
                            {draft ? '协同维护模式：仅可编辑' + scopes.join('、')
                                : data.draft ? '当前版本只读，请切换至 v0 草稿进行协同维护。' : '请等待工艺工程师先创建工艺草稿。'}
                        </span>
                    </div>
                )}
                {((!data && (pendingView || loadError)) || conflict) && (
                    <div className="rd2-banners">
                        {pendingView && !data && <div className="rd2-callout info" role="status" style={{ margin: 0 }}>正在读取路线…</div>}
                        {loadError && !data && (
                            <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => load()}>重试</Button>}>
                                {loadError}
                            </InlineAlert>
                        )}
                        {conflict && (
                            <InlineAlert
                                tone="danger"
                                title="草稿版本已变化"
                                actions={(
                                    <Button variant="secondary" disabled={busy || Boolean(saving)} title={waitReason || saveReason || undefined}
                                        aria-label="重新加载最新草稿" onClick={() => guard(() => load())}>
                                        重新加载最新草稿
                                    </Button>
                                )}
                            >
                                当前画布中的未保存修改仍保留。重新加载前可检查或复制这些修改。
                            </InlineAlert>
                        )}
                    </div>
                )}

                {/* Main workspace views */}
                <main className="rd2-views">
                    {data && !design && !pendingView && (
                        <div className="rd2-empty-state" style={{ paddingTop: 96 }}>
                            <div className="ic"><Workflow size={22} /></div>
                            <b style={{ color: 'var(--rd-ink)', fontSize: 15 }}>该产品版本暂无工艺路线</b>
                            <div style={{ marginTop: 6 }}>{engineer ? '点击右上角「新建草稿」后即可开始编排工艺流程与物料分配。' : '工艺工程师发布路线后可在此查看。'}</div>
                        </div>
                    )}

                    {design && activeView === 'flow' && (
                        <section className="rd2-view" aria-label="工艺流程视图">
                            <RouteCanvasV2
                                design={design}
                                data={data}
                                issues={allIssues}
                                selectedStepId={selectedStepId}
                                selectedEdge={selectedEdge}
                                readOnly={readOnly || busy}
                                canUndo={history.past.length > 0 && !busy}
                                canRedo={history.future.length > 0 && !busy}
                                focusRequest={focus}
                                onSelectStep={(id) => { setSelectedStepId(id); }}
                                onSelectEdge={setSelectedEdge}
                                onMoveStep={moveStep}
                                onConnectEdge={connectEdge}
                                onRemoveEdge={removeEdge}
                                onSetNgTarget={setNgTarget}
                                onAddStepAfter={addStepAfter}
                                onAddBranchStep={addBranchStep}
                                onAddStandaloneStep={addStandaloneStep}
                                onInsertOnEdge={insertOnEdge}
                                onCopyStep={copyStep}
                                onRequestDeleteStep={(id) => setDeleteStepId(id)}
                                onAutoLayout={autoLayout}
                                onOpenExcel={() => setExcelOpen(true)}
                                onSaveTemplate={saveTemplate}
                                onDeleteTemplate={requestDeleteTemplate}
                                onUndo={() => travel(false)}
                                onRedo={() => travel(true)}
                                onToast={pushToast}
                                canvasActionsRef={canvasActionsRef}
                            />
                            <StepStudioDrawer
                                step={selectedStep}
                                revisionId={revisionId}
                                design={design}
                                data={data}
                                issues={allIssues}
                                serverProblems={serverProblemsByStep[selectedStep?.id] ?? []}
                                tab={drawerTab}
                                readOnly={readOnly || busy}
                                canEditQuality={canEditQuality && !busy}
                                canEditEhs={canEditEhs && !busy}
                                canEditTools={canEditTools && !busy}
                                busy={busy}
                                onTabChange={setDrawerTab}
                                onClose={() => { if (!busy) setSelectedStepId(null); }}
                                onSelectStep={(id) => setSelectedStepId(id)}
                                onChangeStep={changeSelectedStep}
                                onRenameStep={renameSelectedStep}
                                onCondition={(rule) => update((curr) => ({
                                    ...curr,
                                    graph: {
                                        ...curr.graph,
                                        conditions: [
                                            ...(curr.graph.conditions ?? []).filter(({ step_id }) => step_id !== selectedStepId),
                                            ...(rule ? [rule] : []),
                                        ],
                                    },
                                }))}
                                onConnectEdge={connectEdge}
                                onRemoveEdge={removeEdge}
                                onCopyStep={copyStep}
                                onSaveTemplate={saveTemplate}
                                onRequestDeleteStep={(id) => setDeleteStepId(id)}
                                onUpdateBom={handleUpdateBom}
                                onOpenBomForStep={(sid) => { setActiveView('bom'); setBomScope(sid); }}
                                onOverlayChange={setDrawerOverlayOpen}
                                onToast={pushToast}
                                nameInputRef={stepNameInputRef}
                                onResizeWidth={setDrawerWidth}
                            />
                        </section>
                    )}

                    {design && activeView === 'bom' && (
                        <section className="rd2-view" aria-label="物料分配视图">
                            <BomWorkspaceV2
                                design={design}
                                data={data}
                                readOnly={readOnly || busy}
                                dirty={dirty}
                                scope={bomScope}
                                searchQuery={bomQuery}
                                onScopeChange={setBomScope}
                                onSearchChange={setBomQuery}
                                onUpdateBom={handleUpdateBom}
                                onAutoClassify={handleAutoClassifyBom}
                                onImportTemplate={handleImportTemplateBom}
                                onSyncTemplate={saving || refreshing || conflict ? null : syncTemplate}
                                onToast={pushToast}
                                searchInputRef={bomSearchRef}
                            />
                        </section>
                    )}

                    {design && activeView === 'basics' && (
                        <section className="rd2-view" aria-label="基础与终检视图">
                            <BasicsWorkspaceV2
                                design={design}
                                data={data}
                                readOnly={readOnly || busy}
                                onUpdate={update}
                                onConfirm={setConfirmation}
                            />
                        </section>
                    )}
                </main>

                {/* Issues Popover */}
                {issuesAnchor && (
                    <PopoverBox anchorRect={issuesAnchor} width={380} onClose={() => setIssuesAnchor(null)}>
                        <div style={{ padding: '14px 14px 8px', display: 'flex', alignItems: 'center', gap: 8 }}>
                            <b style={{ fontSize: 14 }}>路线校验</b>
                            {blockingCount > 0
                                ? <span className="rd2-badge rd2-b-red">{blockingCount} 个阻断发布</span>
                                : <span className="rd2-badge rd2-b-green">可发布</span>}
                            <span className="rd2-grow" />
                            <span className="rd2-faint" style={{ fontSize: 11.5 }}>实时</span>
                        </div>
                        <div style={{ padding: '0 6px 8px', maxHeight: 400, overflow: 'auto' }}>
                            {allIssues.length === 0 ? (
                                <div className="rd2-empty-state" style={{ padding: 28 }}>
                                    <div className="ic" style={{ color: 'var(--rd-green)' }}><CheckCircle2 size={22} /></div>
                                    全部通过，可以发布
                                </div>
                            ) : allIssues.map((it, idx) => (
                                <div key={idx} className="rd2-issue" role="button" tabIndex={0} onClick={() => jumpToIssue(it)}>
                                    <span className={`ic ${it.lv}`}>
                                        {it.lv === 'err' ? <AlertCircle size={14} /> : <AlertTriangle size={14} />}
                                    </span>
                                    <div className="rd2-grow"><b>{it.t}</b><span>{it.d}</span></div>
                                    {it.fixBindStepId && !readOnly ? (
                                        <button
                                            type="button"
                                            className="rd2-btn rd2-btn-soft rd2-btn-xs"
                                            onClick={(e) => { e.stopPropagation(); quickFixMaterialBind(it.fixBindStepId); }}
                                        >
                                            <Zap size={12} />修复
                                        </button>
                                    ) : <ChevronRight size={14} className="rd2-faint" />}
                                </div>
                            ))}
                        </div>
                        <div style={{ padding: '8px 12px', borderTop: '1px solid var(--rd-line)', background: 'var(--rd-surface-2)', display: 'flex', justifyContent: 'flex-end' }}>
                            <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-xs" onClick={() => { setIssuesAnchor(null); setSimulate(true); }}>
                                <Zap size={12} />试运行 / 选配模拟
                            </button>
                        </div>
                    </PopoverBox>
                )}

                {/* More Menu */}
                {moreAnchor && (
                    <ContextMenu anchorRect={moreAnchor} width={230} items={moreMenuItems} onClose={() => setMoreAnchor(null)} />
                )}

                {/* V2 Modals */}
                <PublishModal
                    open={publishOpen}
                    design={design}
                    data={data}
                    issues={allIssues}
                    dirty={dirty}
                    setupReason={setupReason}
                    busy={busy || Boolean(saving)}
                    onNotesChange={(notes) => update((curr) => ({ ...curr, notes }))}
                    onJumpIssue={jumpToIssue}
                    onConfirm={handlePublish}
                    onClose={() => setPublishOpen(false)}
                />
                <DeleteStepModal
                    open={Boolean(stepToDelete)}
                    step={stepToDelete}
                    design={design}
                    data={data}
                    onConfirm={() => deleteStepWithBridge(stepToDelete.id)}
                    onClose={() => setDeleteStepId(null)}
                />
                <CommandPaletteModal
                    open={paletteOpen}
                    design={design}
                    data={data}
                    readOnly={readOnly}
                    onJumpStep={(sid) => { setActiveView('flow'); setSelectedStepId(sid); setFocus({ id: sid }); }}
                    onJumpBom={(q) => { setActiveView('bom'); setBomScope('all'); setBomQuery(q); }}
                    onCommand={(cmd) => {
                        if (cmd === 'add') { setActiveView('flow'); addStepAfter(selectedStepId); }
                        else if (cmd === 'layout') { setActiveView('flow'); canvasActionsRef.current?.triggerAnimatedLayout?.(); }
                        else if (cmd === 'unassigned') { setActiveView('bom'); setBomScope('unassigned'); }
                        else if (cmd === 'simulate') setSimulate(true);
                    }}
                    onClose={() => setPaletteOpen(false)}
                />
                <ShortcutsModal open={shortcutsOpen} onClose={() => setShortcutsOpen(false)} />

                {/* Existing MES Drawers & Modals */}
                <AnimatedDrawer open={showDocs} size="lg" title="工程图纸与 3D" busy={busy} onClose={() => setShowDocs(false)}>
                    {showDocs && (
                        <EngineeringDocumentsPanel
                            entityType="product_revision"
                            entityId={Number(revisionId)}
                            defaultRevision={data?.revision?.revision_code ?? ''}
                            canManage={canManageDocuments}
                        />
                    )}
                </AnimatedDrawer>
                {data && (
                    <StandardActionsDrawer
                        open={showActions}
                        onClose={() => setShowActions(false)}
                        canEdit={engineer}
                        data={data}
                        onSaved={(action) => setData((view) => {
                            const versions = view.actions ?? [];
                            if (versions.some(({ id }) => id === action.id)) return view;
                            return { ...view, actions: [action, ...versions] };
                        })}
                    />
                )}
                {design && (
                    <RouteSimulateModal
                        open={simulate}
                        onClose={() => setSimulate(false)}
                        endpoint={endpoint}
                        design={requestDesign}
                        onErrors={setInspectionErrors}
                        onSelect={(id) => { setSimulate(false); setActiveView('flow'); setSelectedStepId(id); setFocus({ id }); }}
                    />
                )}
                {design && excelOpen && (
                    <ExcelImportModal open design={design} data={data} onClose={() => setExcelOpen(false)} onApply={update} />
                )}
                <AnimatedModal open={blueprintOpen} title="套用行业标准工艺蓝图" busy={busy} onClose={() => setBlueprintOpen(false)}>
                    {blueprintOpen && (
                        <div className="rd-fields">
                            <InlineAlert tone="warning">套用蓝图将使用选中模板的工序、检验项、辅料及自由流转网络替换当前草稿内容。</InlineAlert>
                            {blueprintError && <InlineAlert tone="danger">{blueprintError}</InlineAlert>}
                            <Select
                                label="选择工艺蓝图"
                                disabled={busy || conflict}
                                value={blueprintId}
                                onChange={(e) => setBlueprintId(e.target.value)}
                                options={blueprints.map((item) => ({ value: item.id, label: `${item.name}（${item.step_count} 工序）` }))}
                            />
                            {blueprints.find((item) => item.id === blueprintId)?.summary && (
                                <p className="text-sm mes-muted">{blueprints.find((item) => item.id === blueprintId).summary}</p>
                            )}
                            <div className="mes-button-row">
                                <Button
                                    disabled={!blueprintId || busy || conflict || !token}
                                    aria-label="确认套用并重载草稿"
                                    title={lockReason || (!token ? '缺少编辑凭证，请刷新' : !blueprintId ? '请选择工艺蓝图' : undefined)}
                                    onClick={() => guard(applyBlueprint)}
                                >
                                    {command === 'blueprint' ? '套用中…' : '确认套用并重载草稿'}
                                </Button>
                                <Button variant="secondary" disabled={busy} title={waitReason || undefined} aria-label="取消套用工艺蓝图" onClick={() => setBlueprintOpen(false)}>取消</Button>
                            </div>
                        </div>
                    )}
                </AnimatedModal>
                {upgradeTarget && (
                    <RouteTrackingUpgradeModal
                        target={upgradeTarget}
                        onClose={() => setUpgradeTarget(null)}
                        onUpgraded={handleMaterialUpgraded}
                    />
                )}
                <ConfirmDialog
                    open={Boolean(confirmation)}
                    title={confirmation?.title}
                    confirmLabel={confirmation?.label}
                    busy={busy}
                    destructive={confirmation?.destructive}
                    onCancel={() => setConfirmation(null)}
                    onConfirm={() => {
                        confirmation.action();
                        setConfirmation(null);
                    }}
                >
                    {confirmation?.message}
                </ConfirmDialog>

                {/* Floating Dark Toasts with Undo & Auto-Dismiss */}
                <div className="rd2-toasts">
                    {toasts.map((t) => (
                        <div
                            key={t.id}
                            className={`rd2-toast ${t.leaving ? 'leaving' : ''}`}
                            role={t.kind === 'err' ? 'alert' : 'status'}
                        >
                            {t.kind === 'err' ? <AlertCircle size={15} className="err" />
                                : t.kind === 'warn' ? <AlertTriangle size={15} className="warn" />
                                    : t.kind === 'info' ? <Info size={15} className="info" />
                                        : <CheckCircle2 size={15} className="ok" />}
                            <span>{t.msg}</span>
                            {t.withUndo && history.past.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        travel(false);
                                        dismissToast(t.id);
                                    }}
                                >撤销</button>
                            )}
                        </div>
                    ))}
                </div>

                {/* Portal root inside studio for popovers & modals */}
                <div ref={overlayRootRef} />
            </div>
        </OverlayRootContext.Provider>
    );
}

export default function RouteDesignerPage() {
    const { revisionId } = useParams();
    return revisionId ? <RouteEditor key={revisionId} revisionId={revisionId} /> : <RoutesIndex />;
}
