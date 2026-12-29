import {
    BookOpen, CheckSquare, ClipboardCheck, ClipboardList, Flag, Gauge, IdCard,
    PackageCheck, Pencil, Play, ScanLine, ShieldCheck, Tag, Wrench,
} from 'lucide-react';
import { newOperationId } from '../../../lib/api.js';
import { conditionCovers, mandatoryUpstreamSteps, upstreamSteps } from '../routeGraphHelper.js';

export const actionLabels = {
    inspection_sheet: '过程检验表',
    bind_final_sn: '贴最终 SN',
    material_bind: '物料扫码安装',
    unit_label_confirm: '首次贴码并回扫',
    device_test: '设备测试',
    pack_to_stock: '包装入库',
    dual_sign: '双签',
    instruction: '作业指导',
    check_item: '工序检查项',
    record_field: '数据记录',
    timed_operation: '登记开工',
    order_preparation: '工单级准备',
    finish_step: '扫码完工',
};

export const ACTION_GROUPS = {
    flow: { name: '流程控制', color: 'indigo', sw: '#4f46e5', desc: '开工、贴码、完工、入库等节拍控制' },
    asm: { name: '装配追溯', color: 'teal', sw: '#0d9488', desc: '作业指导、扫码装配、最终 SN' },
    qa: { name: '质量检测', color: 'amber', sw: '#d97706', desc: '检验表、点检、数据记录、设备测试' },
};

export const ACTION_CATALOG = {
    order_preparation: {
        g: 'flow', Icon: ClipboardList, name: '工单级准备',
        desc: '开工前整批核对工装、环境与首件',
        worker: '整个工单只确认 1 次，不按单台重复扫码',
        rule: '须排在「首次贴码」之前', once: 'step',
    },
    unit_label_confirm: {
        g: 'flow', Icon: Tag, name: '首次贴码并回扫',
        desc: '给整机绑定唯一追溯码并建档',
        worker: '打印/领取整机码贴在机身，回扫一次确认',
        rule: '整条路线只能设置 1 次', once: 'route',
    },
    timed_operation: {
        g: 'flow', Icon: Play, name: '登记开工',
        desc: '进站扫码，开始计时并记录操作员',
        worker: '扫整机码进站，系统自动开始计时',
        rule: '每道工序最多 1 个', once: 'step',
    },
    finish_step: {
        g: 'flow', Icon: Flag, name: '扫码完工',
        desc: '本工序要求全部满足后出站流转',
        worker: '扫码报工，系统校验通过后推送到下道工序',
        rule: '自动固定在最后，无需手动排序', once: 'step', pin: true,
    },
    pack_to_stock: {
        g: 'flow', Icon: PackageCheck, name: '包装入库',
        desc: '核对三码一致后完工入库',
        worker: '依次扫整机码、铭牌 SN、外箱码，一致即入库',
        rule: '只能放在最后一道工序', once: 'route', pin: true,
    },
    instruction: {
        g: 'asm', Icon: BookOpen, name: '作业指导 SOP',
        desc: '向工位推送作业要点与实拍图',
        worker: '工位大屏展示要点和图片，工人确认已阅读',
        rule: '可填写作业要点，并配合「SOP 与工装」图片展示', once: 'step',
    },
    material_bind: {
        g: 'asm', Icon: ScanLine, name: '物料扫码安装',
        desc: '关键件 SN / 批次逐件扫码绑定',
        worker: '屏幕列出待装关键件，逐件扫码，装错即拦截',
        rule: '自动读取「本工序物料」中的绑码件', once: 'step',
    },
    bind_final_sn: {
        g: 'asm', Icon: IdCard, name: '贴最终 SN',
        desc: '临时追溯码转为正式出厂序列号',
        worker: '扫描正式铭牌 SN，与整机码自动关联',
        rule: '须在「包装入库」之前，路线内 1 次', once: 'route',
    },
    inspection_sheet: {
        g: 'qa', Icon: ClipboardCheck, name: '过程检验表',
        desc: '多项目巡检：数值、判定、拍照、签认',
        worker: '逐项录入，自动判 OK/NG，按要求拍照并签字',
        rule: '表格化编辑，支持拖动排序',
    },
    check_item: {
        g: 'qa', Icon: CheckSquare, name: '工序检查项',
        desc: '单条防呆确认，合格 / 不合格',
        worker: '屏幕弹出 1 条确认项，点「合格」才能继续',
        rule: '超过 2 条建议改用检验表',
    },
    record_field: {
        g: 'qa', Icon: Pencil, name: '数据记录',
        desc: '采集一个追溯字段，不判定 NG',
        worker: '录入 1 个值（如固件版本），写入流转卡',
        rule: '只留档，不拦截',
    },
    device_test: {
        g: 'qa', Icon: Gauge, name: '设备测试',
        desc: '对接测试台报告，或按限值手录判定',
        worker: '自动拉取测试报告；或按上下限手动录入',
        rule: 'NG 时按工序设置的返修流向处理',
    },
};

export const ACTION_SCENES = [
    { key: 'std', name: '标准装配', sub: '开工 · SOP · 扫码 · 完工', Icon: Wrench, kinds: ['timed_operation', 'instruction', 'material_bind', 'finish_step'] },
    { key: 'key', name: '装配 + 巡检', sub: '在标准装配上加检验表', Icon: ShieldCheck, kinds: ['timed_operation', 'material_bind', 'inspection_sheet', 'finish_step'] },
    { key: 'first', name: '首道贴码', sub: '工单准备 · 贴码回扫', Icon: Tag, kinds: ['order_preparation', 'unit_label_confirm', 'finish_step'] },
    { key: 'test', name: '设备测试', sub: '设备测试 · 数据记录', Icon: Gauge, kinds: ['timed_operation', 'device_test', 'record_field', 'finish_step'] },
    { key: 'pack', name: '终检入库', sub: 'FQC 检验 · 三码入库', Icon: PackageCheck, kinds: ['inspection_sheet', 'pack_to_stock'] },
];

export const TRACKING_META = {
    serial: { name: '序列号 SN', cls: 'rd2-b-sn', short: 'SN', bg: 'var(--rd-violet-50)', fg: 'var(--rd-violet)' },
    batch: { name: '批次', cls: 'rd2-b-batch', short: '批次', bg: 'var(--rd-sky-50)', fg: 'var(--rd-sky)' },
    none: { name: '一般件', cls: 'rd2-b-none', short: '一般', bg: 'var(--rd-surface-3)', fg: 'var(--rd-ink-3)' },
};

export const SUPPLY_MODE_SHORT = {
    factory_bind: '逐台扫码绑定',
    factory_consumable: '仅发料 · 免绑码',
    supplier_provided: '供应商随件',
};

export const PPE_PRESETS = ['安全帽', '防砸鞋', '防护手套', '绝缘手套', '护目镜', '耳塞', '防尘口罩'];
export const CERT_PRESETS = ['电工证', '焊工证', '行车工证', '压力容器证'];
export const STEP_CLASSES = { general: '一般', important: '重要', key: '关键', special: '特殊' };

export const TRACKING_RANK = { none: 0, batch: 1, serial: 2 };
export const CAPTURE_MODE_LABELS = { none: '不采集', batch: '批次', serial: '序列号' };
export const defaultSupplyMode = (trackingType) => (trackingType === 'batch' || trackingType === 'none') ? 'factory_consumable' : 'factory_bind';

export function resolveActionKind(action, catalogMap, frozenStep) {
    const frozen = frozenStep?.actions?.find((item) => item.id === action.id);
    return frozen?.kind ?? action.kind ?? catalogMap.get(action.action_version_id)?.kind ?? null;
}

export function resolveActionMeta(kind) {
    return ACTION_CATALOG[kind] ?? {
        g: 'flow', Icon: ClipboardList, name: actionLabels[kind] ?? kind ?? '标准动作',
        desc: '自定义标准动作', worker: '按工位标准作业要求执行', rule: '',
    };
}

export function latestActionVersionForKind(actions = [], kind) {
    const matching = actions.filter((item) => item.kind === kind);
    if (!matching.length) return null;
    return [...matching].sort((a, b) => (b.version ?? 0) - (a.version ?? 0) || (b.id ?? 0) - (a.id ?? 0))[0];
}

export function versionsForKind(actions = [], kind) {
    return actions.filter((item) => item.kind === kind)
        .sort((a, b) => (b.version ?? 0) - (a.version ?? 0) || (b.id ?? 0) - (a.id ?? 0));
}

export function defaultParametersForKind(kind) {
    if (kind === 'inspection_sheet') {
        return {
            title: '过程检验表',
            sign_policy: 'both',
            self_role: '装配操作员',
            mutual_role: '班组长 / 质检',
            mutual_reauth: true,
            items: [{ id: 'item_' + newOperationId().replaceAll('-', ''), label: '新检验项', type: 'boolean', required: true, photo_policy: 'none' }],
        };
    }
    if (kind === 'bind_final_sn') return { rescan: true };
    if (kind === 'check_item' || kind === 'record_field') return { label: '' };
    if (kind === 'instruction' || kind === 'order_preparation') return { text: '' };
    return {};
}

export function createActionEntry(kind, version) {
    return {
        id: 'act_' + newOperationId().replaceAll('-', ''),
        action_version_id: version.id,
        ...(Object.keys(version.parameters ?? {}).length ? {} : (() => {
            const defaults = defaultParametersForKind(kind);
            return Object.keys(defaults).length ? { parameters: defaults } : {};
        })()),
    };
}

export function orderPinnedActions(actions, catalogMap) {
    const pinned = [];
    const rest = [];
    for (const action of actions) {
        const kind = action.kind ?? catalogMap.get(action.action_version_id)?.kind;
        if (ACTION_CATALOG[kind]?.pin) pinned.push(action);
        else rest.push(action);
    }
    return [...rest, ...pinned];
}

export function canAddAction(kind, step, design, actions = []) {
    const version = latestActionVersionForKind(actions, kind);
    if (!version) return '标准动作库中尚未配置此类型动作版本';
    const meta = ACTION_CATALOG[kind];
    if (!meta) return '';
    const catalogMap = new Map(actions.map((item) => [item.id, item]));
    const stepKinds = (step.actions ?? []).map((a) => resolveActionKind(a, catalogMap));
    if (meta.once === 'step' && stepKinds.includes(kind)) return '本工序已有该动作';
    if (meta.once === 'route') {
        const holder = (design?.steps ?? []).find((s) => (s.actions ?? []).some((a) => resolveActionKind(a, catalogMap) === kind));
        if (holder) return `已在工序 ${holder.number ?? holder.id} 使用（路线内仅 1 次）`;
    }
    const outgoing = (design?.graph?.edges ?? []).filter((e) => e.from === step.id);
    if (kind === 'pack_to_stock' && outgoing.length > 0) return '只能放在最后一道工序';
    if (kind === 'finish_step' && stepKinds.includes('pack_to_stock')) return '包装入库已包含完工';
    return '';
}

export function materialOptionLabel(material) {
    if (!material.is_manufactured) return material.code;
    return [material.code, '自制半成品', material.producing_revision].filter(Boolean).join(' · ');
}

export function resolvedBomRows(design, data) {
    // 已发布版本使用冻结的物料行和安装工序，不能按当前 ERP 快照重新分配。
    const published = data?.selected_version > 0 ? data.published ?? data.inspection?.frozen : null;
    const frozen = published?.bom ?? (data?.selected_version !== 0 && design?.bom?.[0]?.step != null ? design.bom : null);
    const source = published?.source ?? design?.source ?? 'trial';
    const erp = source === 'erp';
    const bom = design?.bom ?? [];
    const erpRows = data?.erp_rows ?? [];
    const materialsById = new Map((data?.materials ?? []).map((item) => [Number(item.id), item]));
    const templateById = new Map((data?.template_bom ?? []).map((item) => [Number(item.material_id), item]));
    const assignments = erp && !frozen ? new Map(bom.map((entry) => [entry.key, entry])) : null;
    const erpById = frozen && erp ? new Map(erpRows.map((item) => [Number(item.id), item])) : null;
    const stepIds = frozen ? new Map((published?.steps ?? design?.steps ?? []).map((step) => [Number(step.number), step.id])) : null;

    return (frozen ?? (erp ? erpRows : bom)).map((row, index) => {
        const materialId = row.id != null ? Number(row.id) : null;
        const mat = materialsById.get(materialId);
        const tpl = templateById.get(materialId);
        const reference = erp ? erpById?.get(materialId) ?? row : tpl;
        const preset = frozen ? null : (erp ? row.template_supply_mode : tpl?.supply_mode) ?? null;
        const entry = assignments ? assignments.get(row.key) ?? {
            key: row.key, step_id: null, ...(preset ? { supply_mode: preset } : {}),
        } : row;
        const rawTrackingType = erp
            ? reference?.tracking_type ?? mat?.tracking_type ?? null
            : mat?.tracking_type ?? tpl?.tracking_type ?? null;
        const materialTrackingType = rawTrackingType ?? 'none';
        const captureMode = entry.capture_mode || null;
        const effectiveCaptureMode = captureMode ?? materialTrackingType;
        // 冻结行省略供料方式表示逐台绑定，即使主数据后来发生了变化。
        const mode = entry.supply_mode ?? row.supply_mode ?? (frozen ? 'factory_bind' : defaultSupplyMode(effectiveCaptureMode));
        const signRequired = !frozen && Boolean(mat?.is_manufactured) && mode === 'factory_bind' && effectiveCaptureMode === 'serial';
        const resolvedStepId = entry.step_id ?? stepIds?.get(Number(row.step)) ?? null;
        const rawIssueStepId = entry.issue_step_id
            ?? (row.issue_step != null ? stepIds?.get(Number(row.issue_step)) ?? null : null);
        const issueStepId = rawIssueStepId && rawIssueStepId !== resolvedStepId ? rawIssueStepId : null;
        return {
            uid: frozen ? `frozen:${row.id}:${row.step}` : erp ? `erp:${row.key}` : `trial:${index}`,
            index,
            source,
            key: row.key ?? null,
            materialId,
            manufactured: Boolean(mat?.is_manufactured),
            code: row.code ?? mat?.code ?? reference?.code ?? '',
            name: row.name ?? mat?.name ?? reference?.name ?? row.code ?? (row.id ? `物料 #${row.id}` : '未选择物料'),
            revision: row.revision ?? '',
            qty: erp ? String(row.qty ?? '') : row.qty ?? '',
            supplierQty: erp ? String(row.supplier_qty ?? '') : row.supplier_qty ?? '',
            rawTrackingType,
            materialTrackingType,
            trackingType: materialTrackingType,
            captureMode,
            effectiveCaptureMode,
            published: Boolean(frozen),
            preset,
            mode,
            signRequired,
            sign: signRequired || entry.requires_line_sign !== false,
            stepId: resolvedStepId,
            issueStepId,
            entry,
            raw: row,
            inactive: Boolean(!erp && row.id && !mat && tpl),
        };
    });
}

export function canRouteFailure(actions = [], catalogMap) {
    return actions.some((action) => {
        const kind = resolveActionKind(action, catalogMap);
        return ['inspection_sheet', 'check_item', 'device_test'].includes(kind);
    });
}

export function validNgTargets(design, stepId, catalogMap) {
    const edges = design?.graph?.edges ?? [];
    const upstream = upstreamSteps(edges, stepId);
    const labelStep = (design?.steps ?? []).find((row) =>
        (row.actions ?? []).some((action) => resolveActionKind(action, catalogMap) === 'unit_label_confirm'),
    );
    return (design?.steps ?? []).filter((row) =>
        upstream.has(row.id)
        && !(row.actions ?? []).some((action) => resolveActionKind(action, catalogMap) === 'order_preparation')
        && (!labelStep || upstreamSteps(edges, row.id).has(labelStep.id)),
    );
}

export function validIssueSteps(design, installStepId, catalogMap) {
    if (!design || !installStepId) return [];
    const steps = design.steps ?? [];
    const edges = design.graph?.edges ?? [];
    const mandatory = mandatoryUpstreamSteps(steps, edges, installStepId);
    const condByStep = new Map((design.graph?.conditions ?? []).map((c) => [c.step_id, c]));
    const ownerCond = condByStep.get(installStepId) ?? null;
    return steps
        .filter((s) => s.id !== installStepId
            && mandatory.has(s.id)
            && !(s.actions ?? []).some((a) => resolveActionKind(a, catalogMap) === 'pack_to_stock')
            && conditionCovers(condByStep.get(s.id) ?? null, ownerCond))
        .sort((a, b) => (Number(a.number) || 9999) - (Number(b.number) || 9999));
}

function serverIssueTarget({ field, message, stepId }) {
    if (field === 'execution' && message?.includes('物料清单')) return { bom: 'all' };
    if (stepId) return { step: stepId, tab: field?.includes('actions') ? 'actions' : 'basic' };
    if (field?.includes('bom')) return { bom: 'all' };
    return field?.includes('fqc') ? { basics: true } : {};
}

export function computeRouteIssues(design, data, serverErrors = [], readOnly = false) {
    if (!design) return [];
    const out = [];
    const steps = design.steps ?? [];
    const edges = design.graph?.edges ?? [];
    const actions = data?.actions ?? [];
    const catalogMap = new Map(actions.map((a) => [a.id, a]));
    const bomRows = resolvedBomRows(design, data);
    const inEdges = (id) => edges.filter((e) => e.to === id);
    const outEdges = (id) => edges.filter((e) => e.from === id);

    if (!readOnly) {
        if (!design.title?.trim()) {
            out.push({ lv: 'err', t: '未填写路线名称', d: '基础与终检 · 路线信息', go: { basics: true } });
        }
        if (!design.line_id) {
            out.push({ lv: 'err', t: '未选择默认产线', d: '基础与终检 · 路线信息', go: { basics: true } });
        }
        let hasLabelOrFinalSn = false;
        let hasPackToStock = false;
        let labelStep = null;
        let finalSnStep = null;
        let prepStep = null;
        for (const s of steps) {
            const label = `工序 ${s.number ?? '—'}`;
            const stepName = s.name?.trim() || s.id;
            if (!s.name?.trim()) {
                out.push({ lv: 'err', t: `${label} 未填写名称`, d: '基础与工位', go: { step: s.id, tab: 'basic' } });
            }
            if (!s.responsible?.trim()) {
                out.push({ lv: 'err', t: `${label} 未填写责任岗位`, d: `${stepName} · 基础与工位`, go: { step: s.id, tab: 'basic' } });
            }
            if (!s.station_id && !s.capability_id) {
                out.push({ lv: 'err', t: `${label} 未选择工位或能力`, d: `${stepName} · 基础与工位`, go: { step: s.id, tab: 'basic' } });
            }
            if (!s.number || steps.some((o) => o.id !== s.id && Number(o.number) === Number(s.number))) {
                out.push({ lv: 'err', t: `${label} 工序编号缺失或重复`, d: `${stepName} · 基础与工位`, go: { step: s.id, tab: 'basic' } });
            }
            const binds = bomRows.filter((b) => b.stepId === s.id && b.mode === 'factory_bind');
            const kinds = (s.actions ?? []).map((a) => resolveActionKind(a, catalogMap));
            if (kinds.includes('unit_label_confirm')) labelStep ??= s;
            if (kinds.includes('bind_final_sn')) finalSnStep ??= s;
            if (kinds.includes('order_preparation')) prepStep ??= s;
            if (kinds.includes('unit_label_confirm') || kinds.includes('bind_final_sn')) hasLabelOrFinalSn = true;
            if (kinds.includes('pack_to_stock')) hasPackToStock = true;
            if (binds.length && !kinds.includes('material_bind')) {
                out.push({
                    lv: 'err',
                    t: `${label} 缺少「物料扫码安装」`,
                    d: `${binds.length} 个逐台绑码件无法在工位扫码`,
                    go: { step: s.id, tab: 'actions' },
                    fixBindStepId: s.id,
                });
            }
            if (!binds.length && kinds.includes('material_bind')) {
                out.push({
                    lv: 'err',
                    t: `${label} 未分配逐台绑码物料`,
                    d: '已配置「物料扫码安装」，请在本工序物料中添加绑码件或移除该动作',
                    go: { step: s.id, tab: 'mats' },
                });
            }
            (s.actions ?? []).forEach((a) => {
                const kind = resolveActionKind(a, catalogMap);
                const params = { ...catalogMap.get(a.action_version_id)?.parameters, ...a.parameters };
                if (kind === 'inspection_sheet' && !(params.items?.length > 0)) {
                    out.push({ lv: 'err', t: `${label} 检验表没有检验项`, d: stepName, go: { step: s.id, tab: 'actions' } });
                }
            });
            if (!(s.actions?.length)) {
                out.push({ lv: 'err', t: `${label} 还没有作业动作`, d: `${stepName} · 作业动作`, go: { step: s.id, tab: 'actions' } });
            }
            if (kinds.includes('instruction') && !(s.sop_media_ids?.length)) {
                out.push({ lv: 'warn', t: `${label} 作业指导缺少 SOP 图片`, d: '工位将只显示文字要点', go: { step: s.id, tab: 'sop' } });
            }
        }
        if (finalSnStep && labelStep) {
            out.push({
                lv: 'err',
                t: '「贴最终 SN」与「首次贴码并回扫」不能同时使用',
                d: `工序 ${finalSnStep.number ?? '—'} 与工序 ${labelStep.number ?? '—'} 请择一保留`,
                go: { step: finalSnStep.id, tab: 'actions' },
            });
        }
        if (finalSnStep && prepStep) {
            out.push({
                lv: 'err',
                t: '使用「贴最终 SN」时不能同时配置「工单级准备」',
                d: `请移除工序 ${prepStep.number ?? '—'} 的工单级准备，或改用首次贴码并回扫`,
                go: { step: prepStep.id, tab: 'actions' },
            });
        }
        if (steps.length > 0 && !hasLabelOrFinalSn) {
            out.push({
                lv: 'err',
                t: '缺少「首次贴码并回扫」或「贴最终 SN」',
                d: '请在首道或对应工序中添加贴码动作',
                go: { step: steps[0].id, tab: 'actions' },
            });
        }
        const semiFinished = design.end_mode === 'semi_finished';
        const needsFqc = hasPackToStock || (design.source === 'erp' && !semiFinished);
        const fqcCount = (design.fqc ?? []).filter((x) => String(x ?? '').trim()).length;
        if (needsFqc && fqcCount === 0) {
            out.push({
                lv: 'err',
                t: '未设置 FQC 终检项目',
                d: '正式生产或包装入库路线须至少配置 1 项终检项目',
                go: { basics: true },
            });
        }
        if (steps.length > 1) {
            for (const s of steps) {
                if (!inEdges(s.id).length && !outEdges(s.id).length) {
                    out.push({ lv: 'warn', t: `工序 ${s.number ?? '—'} 没有接入流程`, d: '拖动工序右侧圆点连到上下游', go: { step: s.id, tab: 'basic' } });
                }
            }
            const sinks = steps.filter((s) => !outEdges(s.id).length && inEdges(s.id).length);
            if (sinks.length > 1) {
                sinks
                    .filter((s) => !(s.actions ?? []).some((a) => resolveActionKind(a, catalogMap) === 'pack_to_stock'))
                    .forEach((s) => {
                        out.push({ lv: 'warn', t: `工序 ${s.number ?? '—'} 的分支没有汇合`, d: '并行分支建议连回主线', go: { step: s.id, tab: 'basic' } });
                    });
            }
        }
        const stepMap = new Map(steps.map((s) => [s.id, s]));
        if (design.source === 'trial' && !bomRows.some((row) => row.stepId && stepMap.has(row.stepId))) {
            out.push({
                lv: 'err',
                t: '试制工艺路线至少需要分配一项物料清单。',
                d: '请在物料分配中选择物料和安装工序',
                go: { bom: 'all' },
            });
        }
        const condByStep = new Map((design.graph?.conditions ?? []).map((c) => [c.step_id, c]));
        for (const b of bomRows) {
            if (b.captureMode && TRACKING_RANK[b.captureMode] > TRACKING_RANK[b.materialTrackingType]) {
                out.push({
                    lv: 'err',
                    t: `${b.code || b.name} 的采集要求超过物料主数据等级`,
                    d: '请降低采集要求，或先到物料主数据修改追溯方式',
                    go: b.stepId ? { step: b.stepId, tab: 'mats' } : { bom: 'all' },
                });
            }
            if (b.issueStepId) {
                const target = stepMap.get(b.issueStepId);
                const mandatory = b.stepId ? mandatoryUpstreamSteps(steps, edges, b.stepId) : new Set();
                if (!target) {
                    out.push({
                        lv: 'err',
                        t: `${b.code || b.name} 的提前领料工序不存在`,
                        d: '请重新选择提前领料工序或恢复为跟随安装工序',
                        go: b.stepId ? { step: b.stepId, tab: 'mats' } : { bom: 'all' },
                    });
                } else if (b.mode === 'supplier_provided') {
                    out.push({
                        lv: 'err',
                        t: `${b.code || b.name} 为供应商随件，不能设置提前领料工序`,
                        d: '请清除提前领料工序或改为工厂供料',
                        go: b.stepId ? { step: b.stepId, tab: 'mats' } : { bom: 'all' },
                    });
                } else if ((target.actions ?? []).some((a) => resolveActionKind(a, catalogMap) === 'pack_to_stock')) {
                    out.push({
                        lv: 'err',
                        t: `${b.code || b.name} 不能在包装入库工序提前领料`,
                        d: '请将提前领料工序改为前序作业工序',
                        go: b.stepId ? { step: b.stepId, tab: 'mats' } : { bom: 'all' },
                    });
                } else if (!b.stepId || !mandatory.has(b.issueStepId)) {
                    out.push({
                        lv: 'err',
                        t: `${b.code || b.name} 的提前领料工序不是必经前置工序`,
                        d: '请调整连线，或重新选择安装工序的必经前置工序',
                        go: b.stepId ? { step: b.stepId, tab: 'mats' } : { bom: 'all' },
                    });
                } else if (!conditionCovers(condByStep.get(b.issueStepId) ?? null, condByStep.get(b.stepId) ?? null)) {
                    out.push({
                        lv: 'err',
                        t: `${b.code || b.name} 的提前领料工序可能被选配跳过`,
                        d: '提前领料工序的选配条件须覆盖安装工序',
                        go: b.stepId ? { step: b.stepId, tab: 'mats' } : { bom: 'all' },
                    });
                }
            }
        }
        const unassigned = bomRows.filter((b) => !b.stepId).length;
        if (unassigned > 0) {
            out.push({ lv: 'warn', t: `${unassigned} 项物料未分配安装工序`, d: '未分配物料不会在任何工位发料', go: { bom: 'unassigned' } });
        }
    }

    // Merge server-reported validation issues (avoid duplicates by message)
    const existingKeys = new Set(out.map((item) => `${item.go?.step ?? ''}:${item.t}:${item.d}`));
    for (const err of serverErrors ?? []) {
        const title = err.stepLabel ? `${err.stepLabel}` : err.message;
        const desc = err.stepLabel ? err.message : '后端路线校验';
        const key = `${err.stepId ?? ''}:${title}:${desc}`;
        if (existingKeys.has(key)) continue;
        existingKeys.add(key);
        out.push({
            lv: 'err',
            t: title,
            d: desc,
            server: true,
            go: serverIssueTarget(err),
        });
    }
    return out;
}
