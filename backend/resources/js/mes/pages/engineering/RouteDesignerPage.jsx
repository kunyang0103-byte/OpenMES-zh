import React, { useCallback, useEffect, useMemo, useReducer, useRef, useState } from 'react';
import {
    AlertCircle, AlertTriangle, ArrowLeft, CheckCircle2, ChevronRight, ClipboardCheck, Command,
    FileSpreadsheet, FolderKanban, GitBranch, Info, Layers, Library, MoreHorizontal, Package,
    Plus, RefreshCw, Save, Search, Send, ShieldCheck, Trash2, Workflow, Zap,
} from 'lucide-react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { AnimatedDrawer, AnimatedModal, PageTransition } from '../../components/MotionPrimitives.jsx';
import { EngineeringDocumentsPanel } from '../../components/EngineeringDocumentsPanel.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import ExcelImportModal from './ExcelImportModal.jsx';
import RouteSimulateModal from './RouteSimulateModal.jsx';
import StandardActionsDrawer from './StandardActionsDrawer.jsx';
import { useDebouncedSearch } from './useDebouncedSearch.js';
import {
    connectionProblem, edgeKey, localStepIssues, normalizeDesign,
    renameStepReferences, reusableStep, routeErrors, sanitizeDesignForSave, sanitizeStepForSave,
} from './routeGraphHelper.js';
import './route-designer/route-designer.css';
import {
    ACTION_CATALOG, computeRouteIssues, createActionEntry, defaultSupplyMode,
    latestActionVersionForKind, orderPinnedActions, resolveActionKind, resolvedBomRows,
} from './route-designer/routeCatalog.js';
import {
    ContextMenu, OverlayRootContext, PopoverBox, rectFromElement,
} from './route-designer/RoutePopovers.jsx';
import RouteCanvasV2, { COL_GAP, layoutRouteV2 } from './route-designer/RouteCanvasV2.jsx';
import StepStudioDrawer from './route-designer/StepStudioDrawer.jsx';
import BomWorkspaceV2 from './route-designer/BomWorkspaceV2.jsx';
import BasicsWorkspaceV2 from './route-designer/BasicsWorkspaceV2.jsx';
import {
    CommandPaletteModal, DeleteStepModal, PublishModal, ShortcutsModal,
} from './route-designer/RouteModalsV2.jsx';

const routesPath = '/engineering/routes';
const engineeringApi = MES_API + '/engineering';
const routeEndpoint = MES_API + routesPath;
const qualityLabels = { pending: '待质量签核', reviewed: '已签核', invalid: '待校验', not_required: '无需签核' };
const routeErrorMessages = {
    STALE_DRAFT: '草稿已经变更，请刷新后重新操作。',
    INDEPENDENT_REVIEW_REQUIRED: '需要独立质量人员签核。草稿的最后编辑人无法给自己的修改签核。',
    SIGN_OFF_REQUIRED: '此版本须由独立质量人员确认后，再由工艺人员发布。',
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

    return (
        <PageTransition className="mes-stack">
            <header className="mes-page-heading">
                <h1>工艺路线</h1>
                <p>按已发布的产品版本编制路线、分配 BOM 物料、独立签核和发布快照。</p>
            </header>
            <div className="mes-card rd-fields">
                <form className="rd-search" onSubmit={(event) => event.preventDefault()}>
                    <Input label="搜索产品或版本" placeholder="产品编码、产品名称或版本号" value={input} maxLength={120}
                        onChange={(event) => setInput(event.target.value)} />
                </form>
                {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRetry(retry + 1)}>重试</Button>}>{error}</InlineAlert>}
                {!response && !error && <p role="status">正在加载已发布的产品版本…</p>}
                {response && (
                    <div className="mes-table">
                        <div className="mes-table__scroll">
                            <table>
                                <thead>
                                    <tr>
                                        {['产品', '产品版本', '最新发布', '草稿', '质量签核', '工艺模板', '操作'].map((label) => (
                                            <th key={label} scope="col">{label}</th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody>
                                    {response.data.map((row) => (
                                        <tr key={row.id}>
                                            <td><strong>{row.product.name}</strong><small className="rd-code">{row.product.code}</small></td>
                                            <td>{row.revision_code}</td>
                                            <td>{row.published ? <span className="rd-pill">v{row.published.version}</span> : '—'}</td>
                                            <td>{row.has_draft ? <span className="rd-pill rd-pill--teal">v0 草稿中</span> : '—'}</td>
                                            <td>{qualityLabels[row.quality_review_status] ?? '—'}</td>
                                            <td>{row.template?.name ?? '—'}</td>
                                            <td>
                                                <Link className="mes-button mes-button--secondary" to={routesPath + '/' + row.id}>
                                                    <GitBranch size={16} />打开设计器
                                                </Link>
                                            </td>
                                        </tr>
                                    ))}
                                    {!response.data.length && <tr><td colSpan={7}>没有匹配的产品版本。</td></tr>}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
                {response?.meta?.last_page > 1 && (
                    <div className="mes-button-row">
                        <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
                        <span>第 {page} 页，共 {response.meta.last_page} 页</span>
                        <Button variant="secondary" disabled={page >= response.meta.last_page} onClick={() => setPage(page + 1)}>下一页</Button>
                    </div>
                )}
            </div>
        </PageTransition>
    );
}

function RouteEditor({ revisionId }) {
    const endpoint = routeEndpoint + '/' + encodeURIComponent(revisionId);
    const navigate = useNavigate();
    const { role, can } = useAuth();
    const engineer = can('execution.engineer');
    const canManageDocuments = role === 'admin' || role === 'supervisor' || engineer || can('manage engineering documents');
    const quality = can('execution.quality');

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
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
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
    const [toasts, setToasts] = useState([]);

    const lastSave = useRef(null);
    const savingPromiseRef = useRef(null);
    const viewRequest = useRef(null);
    const editRevisionRef = useRef(0);
    const overlayRootRef = useRef(null);
    const canvasActionsRef = useRef(null);
    const stepNameInputRef = useRef(null);
    const bomSearchRef = useRef(null);
    const toastUidRef = useRef(0);

    const { design, pendingTemplateSync } = history.present;
    const requestDesign = useMemo(() => sanitizeDesignForSave(design), [design]);
    const serialized = JSON.stringify(design);
    const dirty = Boolean(design && (serialized !== baseline || pendingTemplateSync));
    const draft = data?.selected_version === 0 && Boolean(data.draft);
    const readOnly = !engineer || !draft;
    const token = data?.draft_token ?? data?.draft?.token;
    const inspection = data?.inspection;
    const busy = Boolean(command || pendingView);

    const pushToast = useCallback((msg, kind = 'ok', withUndo = false) => {
        const id = ++toastUidRef.current;
        setToasts((prev) => [...prev.slice(-1), { id, msg, kind, withUndo }]);
        setTimeout(() => {
            setToasts((prev) => prev.filter((t) => t.id !== id));
        }, withUndo ? 4800 : 2600);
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
        setError('');
        try {
            const { data: view } = await api(endpoint + (version == null ? '' : '?version=' + version), { signal: controller.signal });
            if (stale()) return;
            const next = view.design ? normalizeDesign(view.design) : null;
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
            setBaseline(JSON.stringify(next));
            setData(view);
            setSelectedStepId(null);
            setSelectedEdge(null);
            setFocus({});
            setInspectionErrors(next ? routeErrors(view.inspection?.errors, next) : []);
            setConflict(false);
        } catch (failure) {
            if (!stale()) setError(routeErrorText(failure));
        } finally {
            if (!controller.signal.aborted) {
                setPendingView(false);
                setRefreshing(false);
            }
        }
    }, [endpoint, setInspectionErrors]);

    useEffect(() => {
        load();
        return () => {
            viewRequest.current?.abort();
            lastSave.current = null;
        };
    }, [load]);

    const overlayOpen = Boolean(
        confirmation || blueprintOpen || showActions || showDocs || simulate || excelOpen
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
        if (readOnly || busy) return;
        editRevisionRef.current++;
        setHistory(({ past, present, future }) => {
            const nextDesign = transform(present.design);
            const next = {
                design: nextDesign,
                pendingTemplateSync: meta?.syncTemplateBom ?? (present.pendingTemplateSync && nextDesign.source === present.design.source),
            };
            if (JSON.stringify(next) === JSON.stringify(present)) return { past, present, future };
            return { past: [...past.slice(-59), present], present: next, future: [] };
        });
        setErrors([]);
        setNotice('');
    }, [readOnly, busy]);

    const travel = useCallback((forward) => {
        if (readOnly || busy) return;
        editRevisionRef.current++;
        setHistory(({ past, present, future }) => {
            if (forward && future.length) return { past: [...past, present], present: future[0], future: future.slice(1) };
            if (!forward && past.length) return { past: past.slice(0, -1), present: past.at(-1), future: [present, ...future] };
            return { past, present, future };
        });
        setSelectedEdge(null);
        setErrors([]);
    }, [readOnly, busy]);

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

    function reportFailure(failure, snapshot = design, contextStepId = null) {
        if (failure.code === 'STALE_DRAFT') {
            setConflict(true);
            return;
        }
        const mapped = snapshot ? routeErrors(failure.details?.errors, snapshot, contextStepId) : [];
        setErrors(mapped);
        if (mapped.length > 0) bumpReview();
        setError(routeErrorText(failure, mapped));
    }

    const save = useCallback(() => {
        const previous = savingPromiseRef.current;
        if (readOnly || busy || conflict || !dirty || !token || previous?.serialized === serialized) return;
        const syncTemplateBom = pendingTemplateSync && !previous?.syncQueued;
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
    }, [readOnly, busy, conflict, dirty, token, serialized, pendingTemplateSync, requestDesign]);

    async function persistDraft(draftToken, syncTemplateBom) {
        const requestId = newOperationId();
        const snapshot = requestDesign;
        lastSave.current = requestId;
        setError('');
        setNotice('');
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
                const review = await api(endpoint + '/inspection?' + options).catch(() => null);
                result = { save: receipt, draft: { token: receipt.token, design: snapshot }, inspection: review?.data };
            }
            const receipt = result.save;
            if (lastSave.current !== requestId || receipt?.request_id !== requestId || receipt.previous_token !== draftToken) return;
            setData((view) => ({ ...view, draft: result.draft, draft_token: receipt.token, inspection: result.inspection }));
            setBaseline(serialized);
            const now = new Date();
            setSavedAt(`${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`);
            setInspectionErrors(routeErrors(result.inspection?.errors, snapshot));
            const sync = result.template_bom_sync;
            const msg = sync ? `草稿已保存，并已同步 ${sync.created + sync.updated} 项物料到模板 BOM。` : '草稿已保存。';
            setNotice(msg);
            pushToast(msg, 'ok');
            if (syncTemplateBom) {
                const clearSync = (entry) => (entry.pendingTemplateSync ? { ...entry, pendingTemplateSync: false } : entry);
                setHistory(({ past, present, future }) => ({
                    past: past.map(clearSync), present: clearSync(present), future: future.map(clearSync),
                }));
                await reloadBomOptions();
            }
            return receipt.token;
        } catch (failure) {
            if (lastSave.current === requestId) reportFailure(failure, snapshot);
        }
    }

    async function reloadBomOptions() {
        try {
            const { data: options } = await api(endpoint + '/options');
            setData((view) => ({
                ...view, template_bom: options.template_bom ?? view.template_bom, erp_rows: options.erp_rows ?? view.erp_rows,
            }));
        } catch {
            setError('模板 BOM 数据刷新失败，请点击「刷新状态」重试。');
        }
    }

    async function syncTemplate() {
        if (readOnly || dirty || busy || saving || refreshing || conflict || !data?.template?.id) return;
        setCommand('sync-template');
        setError('');
        setNotice('');
        try {
            const { data: result } = await api(`${engineeringApi}/templates/${data.template.id}/bom/sync-from-snapshot`, {
                method: 'POST',
                body: { source: design.source, revision_id: data.revision.id, version: data.selected_version ?? 0, mode: 'merge' },
            });
            const msg = `已同步 ${result.created + result.updated} 项物料到模板 BOM。`;
            setNotice(msg);
            pushToast(msg, 'ok');
            await reloadBomOptions();
        } catch (failure) {
            setError(Object.values(failure.details?.errors ?? {}).flat()[0] ?? routeErrorText(failure));
        } finally {
            setCommand('');
        }
    }

    async function upgradeMaterial(materialId) {
        if (readOnly || busy || saving || refreshing || conflict || !materialId) return;
        setCommand('upgrade-material');
        setError('');
        setNotice('');
        try {
            const { data: material } = await api(`${engineeringApi}/materials/${materialId}`, {
                method: 'PATCH', body: { tracking_type: 'serial' },
            });
            const upgrade = (row) => (Number(row.id) === Number(materialId) ? { ...row, tracking_type: 'serial' } : row);
            setData((view) => ({
                ...view,
                materials: view.materials?.map(upgrade),
                erp_rows: view.erp_rows?.map(upgrade),
                template_bom: view.template_bom?.map((row) => (Number(row.material_id) === Number(materialId)
                    ? { ...row, tracking_type: 'serial', effective_supply_mode: row.supply_mode ?? 'factory_bind' } : row)),
            }));
            const msg = `已将物料 ${material.code ?? materialId} 的追溯方式设为序列号 (SN)。`;
            setNotice(msg);
            pushToast(msg, 'ok');
        } catch (failure) {
            setError(Object.values(failure.details?.errors ?? {}).flat()[0] ?? failure.message ?? '设置序列号件失败，请重试。');
        } finally {
            setCommand('');
        }
    }

    async function mutate(kind) {
        if (busy || saving) return;
        const requests = {
            start: ['/draft', 'POST', data.selected_version > 0 ? { version: data.selected_version } : {}],
            discard: ['/draft', 'DELETE', { token }],
            approve: ['/approve', 'POST', { token, fingerprint: inspection?.fingerprint }],
            publish: ['/publish', 'POST', { token }],
        };
        const [path, method, body] = requests[kind];
        setCommand(kind);
        setError('');
        setNotice('');
        try {
            const { data: result } = await api(endpoint + path, { method, body });
            if (kind === 'approve') {
                setData((view) => ({ ...view, draft: result.draft, draft_token: result.draft.token, inspection: result.inspection }));
                setNotice('质量签核已记录。');
                pushToast('质量签核已记录');
            } else {
                setPublishOpen(false);
                await load(kind === 'start' ? 0 : result.version);
                if (kind === 'publish') {
                    const msg = '已发布 v' + result.version + ' 只读快照。';
                    setNotice(msg);
                    pushToast(msg, 'ok');
                }
            }
        } catch (failure) {
            setPublishOpen(false);
            reportFailure(failure);
        } finally {
            setCommand('');
        }
    }

    async function saveTemplate(stepToSave) {
        if (readOnly || busy) return;
        setCommand('template');
        setError('');
        setNotice('');
        try {
            const { data: template } = await api(engineeringApi + '/operation-templates', {
                method: 'POST',
                body: { name: stepToSave.name.trim(), step: sanitizeStepForSave(reusableStep(stepToSave)) },
            });
            setData((view) => ({ ...view, operation_templates: [...(view.operation_templates ?? []), template] }));
            const msg = '已保存工序模板「' + template.name + '」。';
            setNotice(msg);
            pushToast(msg, 'ok');
        } catch (failure) {
            reportFailure(failure, design, stepToSave.id);
        } finally {
            setCommand('');
        }
    }

    async function deleteTemplate(template) {
        if (readOnly || busy || !template?.id) return;
        setCommand('delete-template');
        setError('');
        setNotice('');
        try {
            await api(engineeringApi + '/operation-templates/' + encodeURIComponent(template.id), { method: 'DELETE' });
            setData((view) => (view ? {
                ...view,
                operation_templates: (view.operation_templates ?? []).filter(({ id }) => id !== template.id),
            } : view));
            const msg = '已删除工序模板「' + template.name + '」。';
            setNotice(msg);
            pushToast(msg, 'ok');
        } catch (failure) {
            if (failure.status === 404 || failure.code === 'NOT_FOUND') {
                setData((view) => (view ? {
                    ...view,
                    operation_templates: (view.operation_templates ?? []).filter(({ id }) => id !== template.id),
                } : view));
                setError('工序模板「' + template.name + '」不存在或已被删除。');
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
                bom: curr.bom.map((row) => (row.step_id === sid ? { ...row, step_id: null } : row)),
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
        });
    }

    function renameSelectedStep(nextId) {
        update((curr) => renameStepReferences(curr, selectedStepId, nextId));
        setSelectedStepId(nextId);
    }

    /* ---------- BOM Mutations (unified for both Step Drawer and BOM Workspace) ---------- */
    const handleUpdateBom = useCallback((actionType, payload) => {
        if (readOnly || !design) return;
        const rows = resolvedBomRows(design, data);
        const templateById = new Map((data?.template_bom ?? []).map((item) => [Number(item.material_id), item]));

        const mapAllEntries = (mapper) => update((curr) => ({
            ...curr,
            bom: rows.map((row) => mapper(row)),
        }));

        if (actionType === 'assign') {
            const uidSet = new Set(payload.uids);
            mapAllEntries((row) => (uidSet.has(row.uid) ? { ...row.entry, step_id: payload.stepId } : row.entry));
            return;
        }
        if (actionType === 'patch') {
            mapAllEntries((row) => (row.uid === payload.uid ? { ...row.entry, ...payload.changes } : row.entry));
            return;
        }
        if (actionType === 'batchSupply') {
            const uidSet = new Set(payload.uids);
            const mode = payload.mode;
            mapAllEntries((row) => {
                if (!uidSet.has(row.uid)) return row.entry;
                return mode === 'supplier_provided'
                    ? { ...row.entry, supply_mode: mode, requires_line_sign: undefined, ...(row.source === 'trial' ? { qty: row.qty || '0', supplier_qty: row.supplierQty || '1' } : {}) }
                    : { ...row.entry, supply_mode: mode, supplier_qty: undefined };
            });
            return;
        }
        if (actionType === 'batchSign') {
            const uidSet = new Set(payload.uids);
            mapAllEntries((row) => (uidSet.has(row.uid) && row.mode !== 'supplier_provided'
                ? { ...row.entry, requires_line_sign: payload.on ? undefined : false } : row.entry));
            return;
        }
        if (actionType === 'addTrial' && design.source === 'trial') {
            const mat = payload.material;
            const tpl = templateById.get(Number(mat.id));
            const mode = tpl?.supply_mode ?? defaultSupplyMode(mat.tracking_type);
            update((curr) => ({
                ...curr,
                bom: [{
                    id: Number(mat.id),
                    qty: '1',
                    step_id: payload.stepId ?? null,
                    supply_mode: mode,
                }, ...curr.bom],
            }));
            return;
        }
        if (actionType === 'changeMaterial' && design.source === 'trial') {
            const mat = payload.material;
            const tpl = templateById.get(Number(mat.id));
            const mode = tpl?.supply_mode ?? defaultSupplyMode(mat.tracking_type);
            mapAllEntries((row) => {
                if (row.uid !== payload.uid) return row.entry;
                const keepSupplier = !tpl?.supply_mode && row.entry.supply_mode === 'supplier_provided';
                return {
                    ...row.entry,
                    id: Number(mat.id),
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

    function handleAutoClassifyBom() {
        if (readOnly || !design) return;
        const rows = resolvedBomRows(design, data);
        let changed = 0;
        const nextBom = rows.map(({ entry, rawTrackingType, preset, source }) => {
            if (!preset && (!rawTrackingType || entry.supply_mode === 'supplier_provided')) return entry;
            const nextMode = preset ?? defaultSupplyMode(rawTrackingType);
            if (entry.supply_mode !== nextMode) changed++;
            return {
                ...entry,
                supply_mode: nextMode,
                supplier_qty: nextMode === 'supplier_provided' || (!preset && source === 'erp' && rawTrackingType === 'serial')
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
        update((curr) => ({
            ...curr,
            bom: data.template_bom.map((item) => ({
                id: item.material_id,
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
        setError('');
        setNotice('');
        try {
            await api(endpoint + '/apply-blueprint', {
                method: 'POST',
                body: { blueprint: blueprintId, edit_token: token, ...(design?.line_id ? { line_id: design.line_id } : {}) },
            });
            setBlueprintOpen(false);
            await load(0);
            setNotice('已套用选定工艺蓝图到当前草稿。');
            pushToast('已套用工艺蓝图');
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
    const bomRows = useMemo(() => resolvedBomRows(design, data), [design, data]);
    const unassignedBomCount = bomRows.filter((b) => !b.stepId).length;
    const selectedStep = design?.steps?.find((s) => s.id === selectedStepId) ?? null;

    const problemsByStep = useMemo(() => Object.fromEntries((design?.steps ?? []).map((s) => [s.id, [
        ...new Set([
            ...(readOnly ? [] : localStepIssues(design, s)),
            ...errors.filter(({ stepId }) => stepId === s.id).map(({ message }) => message),
        ]),
    ]])), [design, errors, readOnly]);

    const reviewReason = dirty ? '保存修改后才能签核或发布。'
        : !inspection?.valid ? '请校验并修正路线后再提交。'
            : !inspection.requires_quality ? '当前路线无需质量签核。'
                : inspection.reviewed ? (inspection.from_previous ? '已签核 · 沿用相同质量指纹的签核记录。' : '已签核')
                    : '待质量签核 · 需由独立质量人员签核，草稿编辑人无法自签。';
    const waitReason = busy ? '正在处理，请稍候。' : refreshing ? '正在刷新草稿状态，请稍候。' : '';
    const saveReason = saving ? '正在保存草稿，请稍候。' : '';
    const lockReason = waitReason || saveReason || (conflict ? '草稿版本已变化，请重新加载。' : '');
    const setupReason = data?.revision?.lifecycle_status && data.revision.lifecycle_status !== 'released' ? '请先发布产品版本。'
        : data && !data.template && data.revision?.lifecycle_status === 'released' ? '请先关联工艺模板。'
            : data?.template?.is_active === false ? '请先启用工艺模板。'
                : data?.product?.is_active === false ? '请先启用产品。' : '';
    const newDraftReason = waitReason || setupReason;
    const refreshReason = waitReason || saveReason || (dirty ? '请先保存或放弃当前修改。' : overlayOpen ? '请先关闭当前对话框。' : '');
    const approvalReason = lockReason || (dirty ? reviewReason : '') || (inspection?.may_approve ? '' : setupReason || reviewReason);
    const publishReason = lockReason || (dirty ? reviewReason : '') || (inspection?.may_publish ? ''
        : setupReason || (inspection?.reviewed ? '签核人不能发布自己签核的草稿。' : reviewReason));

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
                if (issuesAnchor) { setIssuesAnchor(null); return; }
                if (moreAnchor) { setMoreAnchor(null); return; }
                if (overlayOpen) return;
                if (selectedEdge) { setSelectedEdge(null); return; }
                if (selectedStepId) { setSelectedStepId(null); return; }
            }
            if (typing || overlayOpen) return;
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
            { t: '套用工艺蓝图…', Icon: Layers, disabled: Boolean(lockReason) || !token, onClick: openBlueprintModal },
            { t: '从 Excel 导入', Icon: FileSpreadsheet, disabled: Boolean(lockReason), onClick: () => setExcelOpen(true) },
        ] : []),
        { t: '标准动作库', Icon: Library, disabled: busy, onClick: () => setShowActions(true) },
        { t: '工程图纸 / 3D', Icon: FolderKanban, disabled: busy, onClick: () => setShowDocs(true) },
        ...(design ? [{ t: '校验 / 试运行', Icon: Zap, disabled: busy, onClick: () => setSimulate(true) }] : []),
        '-',
        { t: '键盘快捷键', Icon: Command, onClick: () => setShortcutsOpen(true) },
        ...(engineer && draft ? ['-', {
            t: '删除草稿', Icon: Trash2, danger: true, disabled: Boolean(lockReason),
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
                                {saving ? '保存中…' : dirty ? '有未保存的更改' : readOnly ? '只读快照' : savedAt ? `已保存 · ${savedAt}` : '已同步'}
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
                                type="button"
                                className="rd2-btn rd2-btn-outline rd2-vbtn"
                                onClick={(e) => setIssuesAnchor(rectFromElement(e.currentTarget, true))}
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
                                title={newDraftReason || undefined}
                                onClick={() => mutate('start')}
                            >
                                <Plus size={15} />新建草稿
                            </button>
                        )}
                        {data && quality && draft && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-outline"
                                disabled={Boolean(approvalReason)}
                                title={approvalReason || undefined}
                                onClick={() => confirmMutation('approve', '质量签核', '确认签核当前草稿的 SHA-256 指纹 ' + inspection.fingerprint + '？', '确认签核')}
                            >
                                <ShieldCheck size={15} />质量签核
                            </button>
                        )}
                        {data && engineer && draft && (
                            <>
                                <div className="rd2-divider-v" />
                                <button
                                    type="button"
                                    className="rd2-btn rd2-btn-outline"
                                    disabled={busy || conflict || !dirty || !token || saving === serialized}
                                    title={waitReason || (conflict ? '请重新加载最新草稿' : !token ? '缺少编辑凭证，请刷新' : !dirty ? '没有未保存的修改' : saving === serialized ? saveReason : 'Ctrl S')}
                                    onClick={save}
                                >
                                    <Save size={15} />{saving === serialized ? '保存中…' : '保存草稿'}
                                </button>
                                <button
                                    type="button"
                                    className="rd2-btn rd2-btn-primary"
                                    disabled={busy || Boolean(saving)}
                                    title={publishReason || '发布新版本'}
                                    onClick={() => setPublishOpen(true)}
                                >
                                    <Send size={15} />发布新版本
                                </button>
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

                {/* Status / Alert banners (only when needed) */}
                {(pendingView || command === 'upgrade-material' || error || conflict || notice) && (
                    <div className="rd2-banners">
                        {pendingView && <div className="rd2-callout info" role="status" style={{ margin: 0 }}>正在读取路线…</div>}
                        {command === 'upgrade-material' && <div className="rd2-callout info" role="status" style={{ margin: 0 }}>正在更新物料追溯方式…</div>}
                        {error && (
                            <InlineAlert tone="danger" actions={!data && <Button variant="secondary" onClick={() => load()}>重试</Button>}>
                                {error}
                            </InlineAlert>
                        )}
                        {conflict && (
                            <InlineAlert
                                tone="danger"
                                title="草稿版本已变化"
                                actions={(
                                    <Button variant="secondary" disabled={busy || Boolean(saving)} onClick={() => guard(() => load())}>
                                        重新加载最新草稿
                                    </Button>
                                )}
                            >
                                当前画布中的未保存修改仍保留。重新加载前可检查或复制这些修改。
                            </InlineAlert>
                        )}
                        {notice && !error && <InlineAlert tone="ok">{notice}</InlineAlert>}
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
                                problems={problemsByStep[selectedStep?.id] ?? []}
                                tab={drawerTab}
                                readOnly={readOnly || busy}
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
                                onUpgradeMaterial={readOnly || busy || saving || refreshing || conflict ? null : upgradeMaterial}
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
                                onUpgradeMaterial={readOnly || busy || saving || refreshing || conflict ? null : upgradeMaterial}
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
                    <PopoverBox anchorRect={issuesAnchor} width={390} onClose={() => setIssuesAnchor(null)}>
                        <div style={{ padding: '14px 14px 8px', display: 'flex', alignItems: 'center', gap: 8 }}>
                            <b style={{ fontSize: 14 }}>路线校验</b>
                            {blockingCount > 0
                                ? <span className="rd2-badge rd2-b-red">{blockingCount} 个阻断问题</span>
                                : <span className="rd2-badge rd2-b-green">无阻断</span>}
                            <span className="rd2-grow" />
                            <button type="button" className="rd2-btn rd2-btn-soft rd2-btn-xs" onClick={() => { setIssuesAnchor(null); setSimulate(true); }}>
                                <Zap size={12} />试运行校验
                            </button>
                        </div>
                        <div style={{ padding: '0 14px 8px', fontSize: 11.5, color: 'var(--rd-ink-3)', borderBottom: '1px solid var(--rd-line)' }}>
                            {reviewReason}
                        </div>
                        <div style={{ padding: '6px 6px 8px', maxHeight: 400, overflow: 'auto' }}>
                            {allIssues.length === 0 ? (
                                <div className="rd2-empty-state" style={{ padding: 28 }}>
                                    <div className="ic" style={{ color: 'var(--rd-green)' }}><CheckCircle2 size={22} /></div>
                                    全部检查通过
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
                    inspection={inspection}
                    publishReason={publishReason}
                    busy={busy}
                    onJumpIssue={jumpToIssue}
                    onConfirm={() => mutate('publish')}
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
                                    title={lockReason || (!token ? '缺少编辑凭证，请刷新' : !blueprintId ? '请选择工艺蓝图' : undefined)}
                                    onClick={() => guard(applyBlueprint)}
                                >
                                    {command === 'blueprint' ? '套用中…' : '确认套用并重载草稿'}
                                </Button>
                                <Button variant="secondary" disabled={busy} onClick={() => setBlueprintOpen(false)}>取消</Button>
                            </div>
                        </div>
                    )}
                </AnimatedModal>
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

                {/* Floating Dark Toasts with Undo */}
                <div className="rd2-toasts">
                    {toasts.map((t) => (
                        <div key={t.id} className="rd2-toast">
                            {t.kind === 'warn' ? <AlertTriangle size={15} className="warn" />
                                : t.kind === 'info' ? <Info size={15} className="info" />
                                    : <CheckCircle2 size={15} className="ok" />}
                            <span>{t.msg}</span>
                            {t.withUndo && history.past.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        travel(false);
                                        setToasts((prev) => prev.filter((x) => x.id !== t.id));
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
