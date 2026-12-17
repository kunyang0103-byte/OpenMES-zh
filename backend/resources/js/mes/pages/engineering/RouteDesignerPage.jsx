import React, { useCallback, useEffect, useMemo, useReducer, useRef, useState } from 'react';
import { ArrowLeft, FileSpreadsheet, GitBranch, Layers, LayoutGrid, Library, PanelLeftClose, PanelLeftOpen, Plus, Redo2, Trash2, Undo2 } from 'lucide-react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { AnimatedDrawer, AnimatedModal, AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
import { EngineeringDocumentsPanel } from '../../components/EngineeringDocumentsPanel.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import { trackingLabels } from './tracking.js';
import { useDebouncedSearch } from './useDebouncedSearch.js';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { bindingLabel, SupplyModeBadge } from './BomCsvImportModal.jsx';
import ExcelImportModal from './ExcelImportModal.jsx';
import { choices, numberOrNull, referenceChoices } from './InspectionSheetBuilder.jsx';
import RouteFlowCanvas, { layoutRoute, routePaletteType } from './RouteFlowCanvas.jsx';
import RouteSimulateModal from './RouteSimulateModal.jsx';
import StandardActionsDrawer from './StandardActionsDrawer.jsx';
import StepInspectorDrawer from './StepInspectorDrawer.jsx';
import {
    connectionProblem, edgeKey, hasErpBom, localStepIssues, mapConditionRules, normalizeDesign,
    renameStepReferences, reusableStep, routeErrors, sanitizeDesignForSave, sanitizeStepForSave,
} from './routeGraphHelper.js';

const routesPath = '/engineering/routes';
const engineeringApi = MES_API + '/engineering';
const routeEndpoint = MES_API + routesPath;
const qualityLabels = { pending: '待质量签核', reviewed: '已签核', invalid: '待校验', not_required: '无需签核' };
const keyPattern = '[a-z][a-z0-9_]{0,39}';
const none = [{ value: '', label: '请选择' }];
const sections = [
    { value: 'base', label: '基础信息' }, { value: 'bom', label: 'BOM 分配' },
    { value: 'fqc', label: 'FQC 终检清单' }, { value: 'options', label: '产品选配项' },
];
const routeErrorMessages = {
    STALE_DRAFT: '草稿已经变更，请刷新后重新操作。',
    INDEPENDENT_REVIEW_REQUIRED: '需要独立质量人员签核。草稿的最后编辑人无法给自己的修改签核。',
    SIGN_OFF_REQUIRED: '此版本须由独立质量人员确认后，再由工艺人员发布。',
    STALE_FINGERPRINT: '待审核路线已变更，请刷新状态后重新核对。',
    FORBIDDEN: '您没有执行此工艺路线操作的权限。',
    network_error: '网络连接失败，请重试。',
};
const fieldErrorText = ({ stepLabel, message }) => stepLabel ? stepLabel + '：' + message : message;

function routeErrorText(failure, mappedErrors = []) {
    if (mappedErrors.length > 0) {
        const first = fieldErrorText(mappedErrors[0]);
        return mappedErrors.length > 1 ? `${first}（共 ${mappedErrors.length} 项校验未通过，详见下方错误清单）` : first;
    }
    const rawErrors = failure.details?.errors ?? failure.details?.error?.errors ?? {};
    const localized = [...Object.values(rawErrors).flat(), failure.details?.message, failure.details?.error?.message]
        .find((message) => typeof message === 'string' && /[\u3400-\u9fff]/.test(message));
    return localized ?? routeErrorMessages[failure.code]
        ?? (/[\u3400-\u9fff]/.test(failure.message ?? '') ? failure.message : '工艺路线操作失败，请核对当前状态后重试。');
}

const copyId = (prefix) => prefix + newOperationId().replaceAll('-', '');
const emptyHistory = { past: [], present: { design: null, pendingTemplateSync: false }, future: [] };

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

    return <PageTransition className="mes-stack">
        <header className="mes-page-heading"><h1>工艺路线</h1><p>按已发布的产品版本编制路线、独立签核和发布快照。</p></header>
        <div className="mes-card rd-fields">
            <form className="rd-search" onSubmit={(event) => event.preventDefault()}>
                <Input label="搜索产品或版本" placeholder="产品编码、产品名称或版本号" value={input} maxLength={120}
                    onChange={(event) => setInput(event.target.value)} />
            </form>
            {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRetry(retry + 1)}>重试</Button>}>{error}</InlineAlert>}
            {!response && !error && <p role="status">正在加载已发布的产品版本…</p>}
            {response && <div className="mes-table">
                <div className="mes-table__scroll"><table>
                    <thead><tr>{['产品', '产品版本', '最新发布', '草稿', '质量签核', '工艺模板', '操作'].map((label) =>
                        <th key={label} scope="col">{label}</th>)}</tr></thead>
                    <tbody>{response.data.map((row) => <tr key={row.id}>
                        <td><strong>{row.product.name}</strong><small className="rd-code">{row.product.code}</small></td>
                        <td>{row.revision_code}</td>
                        <td>{row.published ? <span className="rd-pill">v{row.published.version}</span> : '—'}</td>
                        <td>{row.has_draft ? <span className="rd-pill rd-pill--teal">v0 草稿中</span> : '—'}</td>
                        <td>{qualityLabels[row.quality_review_status] ?? '—'}</td>
                        <td>{row.template?.name ?? '—'}</td>
                        <td><Link className="mes-button mes-button--secondary" to={routesPath + '/' + row.id}><GitBranch size={16} />打开画布</Link></td>
                    </tr>)}
                    {!response.data.length && <tr><td colSpan={7}>没有匹配的产品版本。</td></tr>}</tbody>
                </table></div>
            </div>}
            {response?.meta?.last_page > 1 && <div className="mes-button-row">
                <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>上一页</Button>
                <span>第 {page} 页，共 {response.meta.last_page} 页</span>
                <Button variant="secondary" disabled={page >= response.meta.last_page} onClick={() => setPage(page + 1)}>下一页</Button>
            </div>}
        </div>
    </PageTransition>;
}

const supplyModeLabels = {
    factory_bind: '发料并绑定 SN 或批次',
    factory_consumable: '一般件 · 仅发料免绑码',
    supplier_provided: '供应商随件 · 免发料免绑码',
};
const supplyModeOptions = choices(supplyModeLabels);
const supplyOverride = (mode) => mode ? { supply_mode: mode } : {};
const defaultSupplyMode = (trackingType) => trackingType === 'serial' ? 'factory_bind' : 'factory_consumable';
const erpAssignment = (row) => ({ key: row.key, step_id: null, ...supplyOverride(row.template_supply_mode) });

function LineSignOption({ required, onChange }) {
    return <div>
        <label className="rd-check">
            <input type="checkbox" checked={required}
                onChange={(event) => onChange({ requires_line_sign: event.target.checked ? undefined : false })} />
            需要产线双人签收
        </label>
        {!required && <small className="mes-muted">关闭后仓库发料即自动签收，产线可直接投用（建议仅对普通/低值物料关闭）</small>}
    </div>;
}

function TrackingBadge({ type }) {
    const label = trackingLabels[type];
    return label ? <span className="rd-inline">
        <small className="mes-muted">物料属性</small>
        <Badge tone={type === 'serial' ? 'teal' : 'neutral'}>{label}</Badge>
    </span> : null;
}

function TrackingHint({ type, mode, preset, materialId, onUpgrade }) {
    const bind = mode === 'factory_bind';
    const batch = type === 'batch' || type === 'none';
    return <>
        {bind && Boolean(materialId) && <div className="rd-inline">
            <SupplyModeBadge mode={mode} trackingType={type} />
            {batch && onUpgrade && <Button variant="secondary" onClick={() => onUpgrade(materialId)}
                title="修改物料主数据，所有使用该物料的模板都会生效">设为序列号件 (SN)</Button>}
        </div>}
        {preset && <small className="mes-muted">模板 BOM 预设：{preset === 'factory_bind' ? bindingLabel(type) : supplyModeLabels[preset]}</small>}
        {!preset && type === 'serial' && !bind && <small className="mes-muted">提示：该物料为序列号核心件，当前未要求工位逐件绑 SN。</small>}
        {!preset && batch && bind && <small className="mes-muted">提示：按主数据，该物料为一般件，如无需工位扫码绑码，可设为「一般件 · 仅发料免绑码」。</small>}
    </>;
}

function BomConfig({ design, data, update, readOnly, dirty, onSyncTemplate, onUpgrade }) {
    const { bom, steps, source } = design;
    const materialsById = new Map((data.materials ?? []).map((item) => [Number(item.id), item]));
    const templateById = new Map((data.template_bom ?? []).map((item) => [Number(item.material_id), item]));
    const stepOptions = [...none, ...steps.map(({ id, name, number }) => ({ value: id, label: number + ' · ' + (name || id) }))];
    const sourceRows = source === 'erp' ? data.erp_rows ?? [] : bom;
    const erpAssignments = source === 'erp' ? new Map(bom.map((entry) => [entry.key, entry])) : null;
    const rows = sourceRows.map((row) => {
        const entry = erpAssignments ? erpAssignments.get(row.key) ?? erpAssignment(row) : row;
        const template = templateById.get(Number(row.id));
        const preset = source === 'erp' ? row.template_supply_mode : template?.supply_mode;
        const type = materialsById.get(Number(row.id))?.tracking_type;
        const trackingType = source === 'erp' ? row.tracking_type ?? type : type ?? template?.tracking_type;
        return { row, entry, trackingType, preset, mode: entry.supply_mode ?? row.supply_mode ?? defaultSupplyMode(trackingType) };
    });
    const assign = (index, changes) => update({ bom: rows.map(({ entry }, i) => i === index ? { ...entry, ...changes } : entry) });

    function classifyMaterial(entry, trackingType, preset) {
        if (!preset && (!trackingType || entry.supply_mode === 'supplier_provided')) return entry;
        const nextMode = preset ?? defaultSupplyMode(trackingType);
        return {
            ...entry, supply_mode: nextMode,
            supplier_qty: nextMode === 'supplier_provided' || (!preset && source === 'erp' && trackingType === 'serial')
                ? entry.supplier_qty : undefined,
            ...(nextMode === 'supplier_provided' && { requires_line_sign: undefined }),
        };
    }

    function importTemplate() {
        const stepsByNumber = new Map(steps.filter((step) => step.number).map((step) => [Number(step.number), step.id]));
        update({ bom: data.template_bom.map((item) => ({
            id: item.material_id, qty: String(item.quantity_per_unit),
            step_id: stepsByNumber.get(Number(item.step_number)) ?? null,
            ...supplyOverride(item.effective_supply_mode),
        })) });
    }

    const bindCount = rows.filter(({ mode }) => mode === 'factory_bind').length;
    const consumableCount = rows.filter(({ mode }) => mode === 'factory_consumable').length;
    const supplierCount = rows.filter(({ mode }) => mode === 'supplier_provided').length;
    const summary = <>
        <small className="mes-muted">逐台绑码 {bindCount} 项 · 仅发料免绑码 {consumableCount} 项 · 供应商随件 {supplierCount} 项</small>
        {rows.length > 0 && <Button variant="secondary" type="button"
            onClick={() => update({ bom: rows.map(({ entry, trackingType, preset }) => classifyMaterial(entry, trackingType, preset)) })}>
            按物料属性一键归类
        </Button>}
        {!readOnly && bom.length > 0 && data.template?.id && <>
            <Button variant="secondary" disabled={dirty || !onSyncTemplate}
                title={dirty ? '请先保存草稿后再同步' : !onSyncTemplate ? '请等待草稿刷新或解决版本冲突' : undefined} onClick={onSyncTemplate}>同步到模板 BOM</Button>
            {dirty && <small className="mes-muted">请先保存草稿后再同步到模板 BOM</small>}
        </>}
    </>;
    if (source === 'erp') {
        return <div className="rd-fields">
            <strong>ERP BOM 分配</strong>
            {summary}
            {!rows.length && <p>此产品版本暂无 ERP BOM 快照。</p>}
            {rows.map(({ row, entry, trackingType, preset, mode }, index) => {
                return <div className="rd-box rd-fields" key={row.key}>
                    <div className="rd-inline">
                        <strong>{row.code}{row.name ? ` · ${row.name}` : ''} · {row.qty}</strong>
                        <TrackingBadge type={trackingType} />
                    </div>
                    <Select label="安装工序" value={entry.step_id ?? ''} options={stepOptions}
                        onChange={(event) => assign(index, { step_id: event.target.value || null })} />
                    <Select label="供料与绑定方式" value={mode} options={supplyModeOptions}
                        onChange={(event) => {
                            const nextMode = event.target.value;
                            assign(index, {
                                supply_mode: nextMode,
                                ...(nextMode === 'supplier_provided' && { requires_line_sign: undefined }),
                            });
                        }} />
                    <TrackingHint type={trackingType} mode={mode} preset={preset} materialId={row.id} onUpgrade={onUpgrade} />
                    {mode !== 'supplier_provided' && <LineSignOption required={entry.requires_line_sign !== false}
                        onChange={(changes) => assign(index, changes)} />}
                </div>;
            })}
        </div>;
    }
    const materialOptions = [...none, ...referenceChoices(data.materials ?? []).map((option) =>
        materialsById.get(Number(option.value))?.tracking_type === 'serial'
            ? { ...option, label: option.label + '（' + trackingLabels.serial + '）' } : option)];
    return <div className="rd-fields">
        <strong>试制 BOM 分配</strong>
        {summary}
        {data.template_bom?.length > 0 && bom.length === 0 && (
            <Button variant="secondary" onClick={importTemplate}>从模板 BOM 导入明细</Button>
        )}
        {rows.map(({ row, trackingType, preset, mode }, index) => {
            const inactive = !materialsById.has(Number(row.id)) && templateById.get(Number(row.id));
            const options = inactive ? [...materialOptions, {
                value: row.id, label: `${inactive.code} · ${inactive.name}（已停用）`, disabled: true,
            }] : materialOptions;
            return <div className="rd-box rd-fields" key={index}>
                <Select label="物料" value={row.id ?? ''} options={options}
                    onChange={(event) => {
                        const id = numberOrNull(event.target.value);
                        const template = templateById.get(Number(id));
                        const type = materialsById.get(Number(id))?.tracking_type ?? template?.tracking_type;
                        assign(index, classifyMaterial({ ...row, id }, type, template?.supply_mode));
                    }} />
                <TrackingBadge type={trackingType} />
                <div className="rd-grid">
                    <Input label="物料版本" maxLength={80} value={row.revision ?? ''} onChange={(event) => assign(index, { revision: event.target.value })} />
                    <Input label={mode === 'supplier_provided' ? '工厂领料用量 (可为 0)' : '单台用量'} inputMode="decimal"
                        value={row.qty ?? ''} onChange={(event) => assign(index, { qty: event.target.value })} />
                </div>
                {/\.\d{3}\d*[1-9]/.test(row.qty) && <small className="text-amber-800">路线用量最多保留三位小数，请核对并调整用量。</small>}
                <Select label="供料与绑定方式" value={mode} options={supplyModeOptions}
                    onChange={(event) => {
                        const nextMode = event.target.value;
                        assign(index, nextMode === 'supplier_provided'
                            ? { supply_mode: nextMode, requires_line_sign: undefined, qty: row.qty ?? '0', supplier_qty: row.supplier_qty ?? '1' }
                            : { supply_mode: nextMode, supplier_qty: undefined });
                    }} />
                <TrackingHint type={trackingType} mode={mode} preset={preset} materialId={row.id} onUpgrade={onUpgrade} />
                {mode === 'supplier_provided' ? (
                    <Input label="供应商随件用量" inputMode="decimal" value={row.supplier_qty ?? ''}
                        onChange={(event) => assign(index, { supplier_qty: event.target.value })} />
                ) : <LineSignOption required={row.requires_line_sign !== false} onChange={(changes) => assign(index, changes)} />}
                <Select label="安装工序" value={row.step_id ?? ''} options={stepOptions} onChange={(event) => assign(index, { step_id: event.target.value || null })} />
                <Button variant="ghost" onClick={() => update({ bom: bom.filter((_, i) => i !== index) })}>删除物料分配</Button>
            </div>;
        })}
        <Button variant="secondary" disabled={bom.length >= 500} onClick={() => update({ bom: [...bom, { id: null, qty: '1', step_id: null }] })}>添加试制物料</Button>
    </div>;
}

function RouteOptions({ graph, onChange }) {
    const { options, conditions } = graph;
    const replaceOption = (index, next, transform = (rule) => rule) => onChange({
        ...graph,
        options: options.map((option, i) => i === index ? next : option),
        conditions: mapConditionRules(conditions, transform),
    });
    const uniqueId = (value, entries, id) => new RegExp('^' + keyPattern + '$').test(value)
        && entries.every((entry) => entry.id === id || entry.id !== value);
    function rename(event, entries, oldId, apply) {
        const id = event.target.value.trim();
        if (id !== oldId && uniqueId(id, entries, oldId)) apply(id);
        else event.target.value = oldId;
    }
    return <div className="rd-fields">
        {options.map((option, index) => {
            const values = option.values ?? [];
            const change = (changes, transform) => replaceOption(index, { ...option, ...changes }, transform);
            return <section className="rd-box rd-fields" key={option.id}>
                <Input label="选配项名称" maxLength={100} value={option.label ?? ''} onChange={(event) => change({ label: event.target.value })} />
                <Input label="选配项代码" maxLength={40} defaultValue={option.id} pattern={keyPattern}
                    onBlur={(event) => rename(event, options, option.id, (id) =>
                        change({ id }, (rule) => rule.option === option.id ? { ...rule, option: id } : rule))} />
                {values.map((value, vi) => <div className="rd-fields" key={value.id}>
                    <Input label={'选配值 ' + (vi + 1)} maxLength={100} value={value.label ?? ''} onChange={(event) =>
                        change({ values: values.map((entry, i) => i === vi ? { ...entry, label: event.target.value } : entry) })} />
                    <Input label="选配值代码" maxLength={40} defaultValue={value.id} pattern={keyPattern}
                        onBlur={(event) => rename(event, values, value.id, (id) => change({
                            values: values.map((entry, i) => i === vi ? { ...entry, id } : entry),
                            selected: option.selected === value.id ? id : option.selected,
                        }, (rule) => rule.option === option.id && rule.equals === value.id ? { ...rule, equals: id } : rule))} />
                    <Button variant="ghost" disabled={values.length < 2} onClick={() => {
                        const remaining = values.filter((entry) => entry.id !== value.id);
                        change({ values: remaining, selected: option.selected === value.id ? remaining[0]?.id : option.selected },
                            (rule) => rule.option === option.id && rule.equals === value.id ? null : rule);
                    }}>删除选配值</Button>
                </div>)}
                <Button variant="secondary" disabled={values.length >= 12} onClick={() => {
                    const id = copyId('value_');
                    change({ values: [...values, { id, label: '' }], selected: option.selected ?? id });
                }}>添加选配值</Button>
                <Select label="默认选配值" value={option.selected ?? ''} options={values.map(({ id, label }) => ({ value: id, label: label || id }))}
                    onChange={(event) => change({ selected: event.target.value })} />
                <Button variant="ghost" onClick={() => onChange({
                    ...graph, options: options.filter((entry) => entry.id !== option.id),
                    conditions: mapConditionRules(conditions, (rule) => rule.option === option.id ? null : rule),
                })}>删除选配项</Button>
            </section>;
        })}
        <Button variant="secondary" disabled={options.length >= 12} onClick={() => onChange({
            ...graph,
            options: [...options, { id: copyId('opt_'), label: '', selected: 'yes',
                values: [{ id: 'yes', label: '启用' }, { id: 'no', label: '关闭' }] }],
        })}>添加选配项</Button>
    </div>;
}

function RoutePalette({ design, data, readOnly, dirty, onSyncTemplate, onUpgrade, onInsert, onDeleteTemplate, onUpdate, onConfirm }) {
    const [collapsed, setCollapsed] = useState(false);
    const [tab, setTab] = useState('base');
    const update = (changes) => onUpdate((current) => ({ ...current, ...changes }));
    const field = (key) => ({ value: design[key] ?? '', onChange: (event) => update({ [key]: event.target.value }) });
    const disabled = readOnly || design.steps.length >= 60;
    const erpOnly = hasErpBom(data);
    const insert = (id) => ({
        disabled, onClick: () => onInsert(id), draggable: !disabled,
        onDragStart: (event) => {
            event.dataTransfer.setData(routePaletteType, id);
            event.dataTransfer.effectAllowed = 'copy';
        },
    });

    return <aside className={'rd-palette' + (collapsed ? ' rd-palette--collapsed' : '')} aria-label="工序和路线配置">
        <header className="rd-panel-heading rd-row">
            {!collapsed && <h2>工序与配置</h2>}
            <Button variant="ghost" aria-label={collapsed ? '展开工序面板' : '收起工序面板'} aria-expanded={!collapsed}
                onClick={() => setCollapsed(!collapsed)}>{collapsed ? <PanelLeftOpen size={18} /> : <PanelLeftClose size={18} />}</Button>
        </header>
        {!collapsed && <div className="rd-panel-body rd-fields">
            {!readOnly && <>
                <Button variant="secondary" {...insert('blank')}><Plus size={16} />新增空白工序</Button>
                <details className="rd-box" open>
                    <summary>工序模板</summary>
                    <div className="rd-template-list rd-fields">
                        {!data.operation_templates?.length && <small>暂无可复用工序模板。</small>}
                        {data.operation_templates?.map((template) => <div key={template.id} className="rd-template-row">
                            <Button variant="secondary" className="rd-template-insert" title={template.name}
                                {...insert(String(template.id))}>
                                <Plus size={14} /><span>{template.name}</span>
                            </Button>
                            <Button variant="ghost" className="mes-icon-button rd-template-delete" disabled={readOnly}
                                title={'删除工序模板「' + template.name + '」'} aria-label={'删除工序模板 ' + template.name}
                                onClick={() => onDeleteTemplate(template)}>
                                <Trash2 size={15} />
                            </Button>
                        </div>)}
                    </div>
                </details>
            </>}
            <AnimatedTabs tabs={sections} value={tab} onChange={setTab} label="路线配置" id="route-config" />
            <fieldset disabled={readOnly} className="rd-fields" role="tabpanel" id={'route-config-panel-' + tab} aria-labelledby={'route-config-tab-' + tab}>
                {tab === 'base' && <>
                    <Input label="路线名称" maxLength={120} {...field('title')} />
                    <div className="rd-grid">
                        <Input label="SOP 文件编号" maxLength={80} placeholder="如 SOP-CDU-001" {...field('doc_code')} />
                        <Input label="文件版次" maxLength={40} placeholder="如 A/1" {...field('doc_revision')} />
                    </div>
                    <Select label="路线终点模式" value={design.end_mode ?? 'standard'}
                        options={choices({ standard: '成品入库放行（默认 FQC）', semi_finished: '半成品 / 子总成完工出站' })}
                        onChange={(event) => update({ end_mode: event.target.value === 'standard' ? undefined : event.target.value })} />
                    <label className="mes-field">整机通用作业与检验标准<textarea className="mes-input" maxLength={6000} rows="3" {...field('general_standards')}
                        placeholder="如 整机无划痕、紧固件防松标记线完整" /></label>
                    <label className="mes-field">备注<textarea className="mes-input" maxLength={1500} rows="2" {...field('notes')} /></label>
                    <Select label="BOM 来源" value={design.source} options={[
                        { value: 'erp', label: 'ERP 已发布 BOM' }, { value: 'trial', label: '试制 BOM', disabled: erpOnly },
                    ]} hint={erpOnly ? '此版本已关联 ERP BOM，试制请使用独立产品版本。' : undefined}
                        onChange={(event) => {
                            const source = event.target.value;
                            if (source === design.source || (source === 'trial' && erpOnly)) return;
                            const action = () => update({ source, bom: source === 'erp' ? (data.erp_rows ?? []).map(erpAssignment) : [] });
                            if (design.bom?.length) onConfirm({
                                title: '切换 BOM 来源？', message: '切换后将重置当前工序的物料映射。', label: '确认切换', destructive: true, action,
                            });
                            else action();
                        }} />
                    {design.source === 'trial' && <Input label="试制参考号" maxLength={120} {...field('trial_ref')} />}
                    <Select label="默认产线" value={design.line_id ?? ''} options={[...none, ...referenceChoices(data.lines)]}
                        onChange={(event) => update({ line_id: numberOrNull(event.target.value) })} />
                </>}
                {tab === 'bom' && <BomConfig design={design} data={data} update={update} readOnly={readOnly}
                    dirty={dirty} onSyncTemplate={onSyncTemplate} onUpgrade={onUpgrade} />}
                {tab === 'fqc' && <>
                    {design.fqc.map((check, index) => <div className="rd-fields" key={index}>
                        <Input label={'终检项目 ' + (index + 1)} value={check ?? ''} maxLength={200}
                            onChange={(event) => update({ fqc: design.fqc.map((value, i) => i === index ? event.target.value : value) })} />
                        {!readOnly && <Button variant="ghost" onClick={() => update({ fqc: design.fqc.filter((_, i) => i !== index) })}>删除终检项目</Button>}
                    </div>)}
                    {!readOnly && <Button variant="secondary" disabled={design.fqc.length >= 30} onClick={() => update({ fqc: [...design.fqc, ''] })}>添加终检项目</Button>}
                </>}
                {tab === 'options' && <RouteOptions graph={design.graph} onChange={(graph) => update({ graph })} />}
            </fieldset>
        </div>}
    </aside>;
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
    const [selected, setSelected] = useState(null);
    const [focus, setFocus] = useState(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [errors, setErrors] = useState([]);
    // 用户收起错误清单后，即使下次校验结果相同也要重新展开。
    const [reviewVersion, bumpReview] = useReducer((version) => version + 1, 0);
    const [conflict, setConflict] = useState(false);
    const [saving, setSaving] = useState(null);
    const [command, setCommand] = useState('');
    const [confirmation, setConfirmation] = useState(null);
    const [showActions, setShowActions] = useState(false);
    const [showDocs, setShowDocs] = useState(false);
    const [simulate, setSimulate] = useState(false);
    const [excelOpen, setExcelOpen] = useState(false);
    const [blueprintOpen, setBlueprintOpen] = useState(false);
    const [blueprintError, setBlueprintError] = useState('');
    const [blueprints, setBlueprints] = useState([]);
    const [blueprintId, setBlueprintId] = useState('');
    const lastSave = useRef(null);
    const savingPromiseRef = useRef(null);
    const viewRequest = useRef(null);
    const editRevisionRef = useRef(0);
    const pendingPresets = useRef(0);
    const { design, pendingTemplateSync } = history.present;
    const requestDesign = useMemo(() => sanitizeDesignForSave(design), [design]);
    const serialized = JSON.stringify(design);
    const dirty = Boolean(design && (serialized !== baseline || pendingTemplateSync));
    const draft = data?.selected_version === 0 && Boolean(data.draft);
    const readOnly = !engineer || !draft;
    const token = data?.draft_token ?? data?.draft?.token;
    const inspection = data?.inspection;
    const busy = Boolean(command || pendingView);

    const setInspectionErrors = useCallback((issues) => {
        setErrors(issues);
        if (issues.length > 0) bumpReview();
    }, []);

    const load = useCallback(async (version, currentDraftToken) => {
        viewRequest.current?.abort();
        const controller = new AbortController();
        viewRequest.current = controller;
        const revision = editRevisionRef.current;
        const refresh = currentDraftToken != null;
        const stale = () => controller.signal.aborted || (refresh && (revision !== editRevisionRef.current || pendingPresets.current > 0));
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
            setSelected(null);
            setFocus(null);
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

    const overlayOpen = Boolean(confirmation || blueprintOpen || showActions || showDocs || simulate || excelOpen);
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
            const design = transform(present.design);
            // Undoing the import must also undo the request to update the template.
            const next = { design, pendingTemplateSync: meta?.syncTemplateBom ?? (present.pendingTemplateSync && design.source === present.design.source) };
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
        setErrors([]);
    }, [readOnly, busy]);

    const beginPreset = useCallback(() => {
        editRevisionRef.current++;
        pendingPresets.current++;
        return () => { pendingPresets.current--; };
    }, []);

    useEffect(() => {
        function keydown(event) {
            if (!(event.ctrlKey || event.metaKey) || event.altKey
                || event.target.closest?.('input, textarea, select, [contenteditable], dialog')) return;
            const key = event.key.toLowerCase();
            if (key === 'y' || key === 'z') {
                event.preventDefault();
                travel(key === 'y' || event.shiftKey);
            }
        }
        globalThis.addEventListener('keydown', keydown);
        return () => globalThis.removeEventListener('keydown', keydown);
    }, [travel]);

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

    function save() {
        const previous = savingPromiseRef.current;
        if (readOnly || busy || conflict || !dirty || !token || previous?.serialized === serialized) return;
        // Each queued snapshot must use the preceding receipt's token. A failed save stops the queue.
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
    }

    async function persistDraft(token, syncTemplateBom) {
        const requestId = newOperationId();
        const snapshot = requestDesign;
        lastSave.current = requestId;
        setError('');
        setNotice('');
        try {
            let result;
            try {
                ({ data: result } = await api(endpoint + '/draft', {
                    method: 'PUT', body: { token, request_id: requestId, design: snapshot, ...(syncTemplateBom && { sync_template_bom: true }) },
                }));
            } catch (failure) {
                if (lastSave.current !== requestId) return;
                // A lost response can follow a successful save. The receipt lookup is read-only.
                if (failure.status && !['IDEMPOTENCY_MISMATCH', 'invalid_json', 'unexpected_response'].includes(failure.code)) throw failure;
                const { data: receipt } = await api(endpoint + '/draft/receipts/' + requestId).catch(() => { throw failure; });
                if (lastSave.current !== requestId || receipt.request_id !== requestId || receipt.previous_token !== token) return;
                const options = new URLSearchParams({ token: receipt.token });
                const review = await api(endpoint + '/inspection?' + options).catch(() => null);
                result = { save: receipt, draft: { token: receipt.token, design: snapshot }, inspection: review?.data };
            }
            const receipt = result.save;
            if (lastSave.current !== requestId || receipt?.request_id !== requestId || receipt.previous_token !== token) return;
            setData((view) => ({ ...view, draft: result.draft, draft_token: receipt.token, inspection: result.inspection }));
            setBaseline(serialized);
            setInspectionErrors(routeErrors(result.inspection?.errors, snapshot));
            const sync = result.template_bom_sync;
            setNotice(sync ? `草稿已保存，并已同步 ${sync.created + sync.updated} 项物料到模板 BOM。` : '草稿已保存。');
            if (syncTemplateBom) {
                // A recovered save receipt also confirms the transaction, even without its counts.
                const clearSync = (entry) => entry.pendingTemplateSync ? { ...entry, pendingTemplateSync: false } : entry;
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
        if (readOnly || dirty || busy || saving || refreshing || conflict || !data.template?.id) return;
        setCommand('sync-template');
        setError('');
        setNotice('');
        try {
            const { data: result } = await api(`${engineeringApi}/templates/${data.template.id}/bom/sync-from-snapshot`, {
                method: 'POST',
                body: { source: design.source, revision_id: data.revision.id, version: data.selected_version ?? 0, mode: 'merge' },
            });
            setNotice(`已同步 ${result.created + result.updated} 项物料到模板 BOM。`);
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
            // The master data change applies to every assignment, independently of draft edits and undo history.
            const upgrade = (row) => Number(row.id) === Number(materialId) ? { ...row, tracking_type: 'serial' } : row;
            setData((view) => ({
                ...view,
                materials: view.materials?.map(upgrade),
                erp_rows: view.erp_rows?.map(upgrade),
                template_bom: view.template_bom?.map((row) => Number(row.material_id) === Number(materialId)
                    ? { ...row, tracking_type: 'serial', effective_supply_mode: row.supply_mode ?? 'factory_bind' } : row),
            }));
            setNotice(`已将物料 ${material.code ?? materialId} 的追溯方式设为序列号 (SN)。`);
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
            } else {
                await load(kind === 'start' ? 0 : result.version);
                if (kind === 'publish') setNotice('已发布 v' + result.version + ' 只读快照。');
            }
        } catch (failure) {
            reportFailure(failure);
        } finally {
            setCommand('');
        }
    }

    async function saveTemplate(step) {
        if (readOnly || busy) return;
        setCommand('template');
        setError('');
        setNotice('');
        try {
            const { data: template } = await api(engineeringApi + '/operation-templates', {
                method: 'POST', body: { name: step.name.trim(), step: sanitizeStepForSave(reusableStep(step)) },
            });
            setData((view) => ({ ...view, operation_templates: [...(view.operation_templates ?? []), template] }));
            setNotice('已保存工序模板「' + template.name + '」。');
        } catch (failure) {
            reportFailure(failure, design, step.id);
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
            await api(engineeringApi + '/operation-templates/' + encodeURIComponent(template.id), {
                method: 'DELETE',
            });
            setData((view) => view ? {
                ...view,
                operation_templates: (view.operation_templates ?? []).filter(({ id }) => id !== template.id),
            } : view);
            setNotice('已删除工序模板「' + template.name + '」。');
        } catch (failure) {
            if (failure.status === 404 || failure.code === 'NOT_FOUND') {
                setData((view) => view ? {
                    ...view,
                    operation_templates: (view.operation_templates ?? []).filter(({ id }) => id !== template.id),
                } : view);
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

    function insertStep(choice, position) {
        if (readOnly || busy || design.steps.length >= 60) return;
        const template = data.operation_templates?.find(({ id }) => String(id) === choice)?.step;
        if (!template && choice !== 'blank') return;
        const stepId = copyId('step_');
        const numbers = new Set(design.steps.map(({ number }) => Number(number)));
        let number = Math.max(0, ...numbers) + 1;
        if (number > 9999) {
            number = 1;
            while (numbers.has(number)) number++;
        }
        const actionIds = new Map((template?.actions ?? []).map(({ id }) => [id, copyId('act_')]));
        const step = {
            ...reusableStep(template ?? {}), id: stepId, name: template?.name ?? '新工序', station_id: null,
            number,
            depends_on: [],
            actions: (template?.actions ?? []).map((action) => ({
                ...action, id: actionIds.get(action.id),
                depends_on: (action.depends_on ?? []).map((id) => actionIds.get(id)).filter(Boolean),
            })),
        };
        update((current) => ({
            ...current, steps: [...current.steps, step],
            graph: { ...current.graph, positions: position ? { ...current.graph.positions, [stepId]: position } : current.graph.positions },
        }));
        setSelected(stepId);
        if (!position) setFocus({ id: stepId });
    }

    const selectStep = useCallback((id) => {
        setSelected(id);
        setFocus((current) => current?.id === id ? current : null);
    }, []);

    const moveSteps = useCallback((entries) => {
        update((current) => ({ ...current, graph: { ...current.graph, positions: {
            ...current.graph.positions,
            ...Object.fromEntries(entries.map(([id, { x, y }]) => [
                id, { x: Math.max(-100000, Math.min(100000, x)), y: Math.max(-100000, Math.min(100000, y)) },
            ])),
        } } }));
    }, [update]);

    function connect(edge) {
        const warning = connectionProblem(design.steps, design.graph.edges, edge);
        if (warning) { setError(warning); return; }
        setError('');
        update((current) => ({ ...current, graph: { ...current.graph, edges: [...current.graph.edges, edge] } }));
    }

    function renameStep(id) {
        update((current) => renameStepReferences(current, selected, id));
        setSelected(id);
    }

    function removeStep() {
        update((current) => {
            const removed = new Set(current.steps.find(({ id }) => id === selected)?.actions.map(({ id }) => id));
            return normalizeDesign({
                ...current,
                steps: current.steps.filter(({ id }) => id !== selected).map((step) => ({
                    ...step, depends_on: step.depends_on?.filter((id) => id !== selected),
                    actions: step.actions.map((action) => ({ ...action, depends_on: action.depends_on?.filter((id) => !removed.has(id)) })),
                })),
                bom: current.bom.map((row) => row.step_id === selected ? { ...row, step_id: null } : row),
            });
        });
        setSelected(null);
    }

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
        } catch (failure) {
            if (failure.code === 'STALE_DRAFT') setConflict(true);
            setBlueprintError(routeErrorText(failure));
        } finally {
            setCommand('');
        }
    }

    function changeStep(next) {
        update((current) => {
            const original = current.steps.find(({ id }) => id === selected);
            if (!original) return current;
            const entry = typeof next === 'function' ? next(original) : next;
            const retained = new Set(entry.actions.map(({ id }) => id));
            const removed = new Set(original.actions.filter(({ id }) => !retained.has(id)).map(({ id }) => id));
            return { ...current, steps: current.steps.map((step) => {
                const updated = step.id === entry.id ? entry : step;
                return removed.size ? { ...updated, actions: updated.actions.map((action) => ({
                    ...action, depends_on: action.depends_on?.filter((id) => !removed.has(id)),
                })) } : updated;
            }) };
        });
    }

    const problems = useMemo(() => Object.fromEntries((design?.steps ?? []).map((step) => [step.id, [
        ...new Set([...(readOnly ? [] : localStepIssues(design, step)), ...errors.filter(({ stepId }) => stepId === step.id).map(({ message }) => message)]),
    ]])), [design, errors, readOnly]);

    const step = design?.steps.find(({ id }) => id === selected);
    const reviewReason = dirty ? '保存修改后才能签核或发布。'
        : !inspection?.valid ? '请校验并修正路线后再提交。'
            : !inspection.requires_quality ? '当前路线无需质量签核。'
                : inspection.reviewed ? (inspection.from_previous ? '已签核 · 沿用相同质量指纹的签核记录。' : '已签核')
                    : '待质量签核 · 需由独立质量人员签核，草稿编辑人无法自签。';
    const waitReason = busy ? '正在处理，请稍候。' : refreshing ? '正在刷新草稿状态，请稍候。' : '';
    const saveReason = saving ? '正在保存草稿，请稍候。' : '';
    const lockReason = waitReason || saveReason || (conflict ? '草稿版本已变化，请重新加载。' : '');
    const setupReason = data?.revision?.lifecycle_status !== 'released' ? '请先发布产品版本。'
        : !data.template ? '请先关联工艺模板。'
            : data.template.is_active === false ? '请先启用工艺模板。'
                : data.product?.is_active === false ? '请先启用产品。' : '';
    const newDraftReason = waitReason || setupReason;
    const refreshReason = waitReason || saveReason || (dirty ? '请先保存或放弃当前修改。' : overlayOpen ? '请先关闭当前对话框。' : '');
    const approvalReason = lockReason || (dirty ? reviewReason : '') || (inspection?.may_approve ? '' : setupReason || reviewReason);
    const publishReason = lockReason || (dirty ? reviewReason : '') || (inspection?.may_publish ? ''
        : setupReason || (inspection?.reviewed ? '签核人不能发布自己签核的草稿。' : reviewReason));
    const confirmMutation = (kind, title, message, label) => setConfirmation({
        title, message, label, destructive: kind === 'discard', action: () => mutate(kind),
    });

    return <PageTransition className="rd-editor rd-fields">
        <header className="rd-governance rd-fields">
            <div className="rd-row">
                <Link className="mes-button mes-button--secondary" to={routesPath} onClick={(event) => {
                    if (!dirty || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                    event.preventDefault();
                    guard(() => navigate(routesPath));
                }}><ArrowLeft size={16} />返回路线列表</Link>
                <h1>{data?.product?.name || '工艺路线画布'}</h1>
                {data && <span className="rd-pill rd-pill--teal">{data.product?.code} · {data.revision.revision_code}</span>}
                {data && <Select aria-label="路线版本" value={design ? data.selected_version : ''} disabled={busy || Boolean(saving)} title={waitReason || saveReason || undefined}
                    options={[
                        ...(!design ? [{ value: '', label: '暂无版本' }] : []),
                        ...(data.draft ? [{ value: 0, label: 'v0 草稿' }] : []),
                        ...(data.versions ?? []).map(({ version }) => ({ value: version, label: 'v' + version + ' 只读快照' })),
                    ]} onChange={(event) => {
                        const version = Number(event.target.value);
                        guard(() => load(version));
                    }} />}
                {dirty && <span className="rd-dirty" role="status"><i />未保存修改</span>}
            </div>
            {data && <div className="rd-tools">
                <div className="mes-button-row" role="group" aria-label="草稿操作">
                    {engineer && !data.draft && <Button disabled={Boolean(newDraftReason)} title={newDraftReason || undefined}
                        onClick={() => mutate('start')}>新建草稿</Button>}
                    {draft && <Button variant="secondary" disabled={!canRefresh} title={refreshReason || undefined} onClick={refreshDraft}>刷新状态</Button>}
                    {engineer && draft && <>
                        <Button variant="secondary" title={waitReason || (!history.past.length ? '没有可撤销的修改' : 'Ctrl+Z')}
                            disabled={busy || !history.past.length} onClick={() => travel(false)}><Undo2 size={16} />撤销</Button>
                        <Button variant="secondary" title={waitReason || (!history.future.length ? '没有可重做的修改' : 'Ctrl+Y')}
                            disabled={busy || !history.future.length} onClick={() => travel(true)}><Redo2 size={16} />重做</Button>
                        <Button variant="secondary" disabled={busy || !design?.steps.length} title={waitReason || (!design?.steps.length ? '请先添加工序' : undefined)}
                            onClick={() => {
                                moveSteps(Object.entries(layoutRoute(design.steps, design.graph.edges)));
                                setFocus({});
                            }}><LayoutGrid size={16} />自动排布</Button>
                        <Button disabled={busy || conflict || !dirty || !token || saving === serialized}
                            title={waitReason || (conflict ? '请重新加载最新草稿' : !token ? '缺少编辑凭证，请刷新' : !dirty ? '没有未保存的修改' : saving === serialized ? saveReason : undefined)}
                            onClick={save}>{saving === serialized ? '保存中…' : '保存草稿'}</Button>
                        <Button variant="danger" disabled={Boolean(lockReason)} title={lockReason || undefined} onClick={() => confirmMutation(
                            'discard', '删除草稿？', '此操作会删除服务器草稿及当前未保存的修改。', '删除草稿',
                        )}>删除草稿</Button>
                    </>}
                </div>
                <div className="mes-button-row" role="group" aria-label="工艺资源">
                    {engineer && draft && <>
                        <Button variant="secondary" disabled={Boolean(lockReason) || !token} title={lockReason || (!token ? '缺少编辑凭证，请刷新' : undefined)}
                            onClick={openBlueprintModal}><Layers size={16} />套用工艺蓝图</Button>
                        <Button variant="secondary" disabled={Boolean(lockReason)} title={lockReason || undefined}
                            onClick={() => setExcelOpen(true)}><FileSpreadsheet size={16} />导入 Excel</Button>
                    </>}
                    <Button variant="secondary" disabled={busy} title={waitReason || undefined} onClick={() => setShowActions(true)}><Library size={16} />标准动作库</Button>
                    <Button variant="secondary" disabled={busy} title={waitReason || undefined} onClick={() => setShowDocs(true)}>工程图纸 / 3D</Button>
                </div>
                {design && <div className="mes-button-row" role="group" aria-label="校验与发布">
                    <Button variant="secondary" disabled={busy} title={waitReason || undefined} onClick={() => setSimulate(true)}>校验 / 试运行</Button>
                    {quality && draft && <Button variant="secondary" disabled={Boolean(approvalReason)} title={approvalReason || undefined}
                        onClick={() => confirmMutation('approve', '质量签核', '确认签核当前草稿的 SHA-256 指纹 ' + inspection.fingerprint + '？', '确认签核')}>质量签核</Button>}
                    {engineer && draft && <Button disabled={Boolean(publishReason)} title={publishReason || undefined}
                        onClick={() => confirmMutation('publish', '发布新版本？', '当前草稿将冻结为新的只读版本。', '确认发布')}>发布新版本</Button>}
                </div>}
            </div>}
        </header>
        {pendingView && <p role="status">正在读取路线…</p>}
        {command === 'upgrade-material' && <p role="status">正在更新物料追溯方式…</p>}
        {error && <InlineAlert tone="danger" actions={!data && <Button variant="secondary" onClick={() => load()}>重试</Button>}>{error}</InlineAlert>}
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        {conflict && <InlineAlert tone="danger" title="草稿版本已变化"
            actions={<Button variant="secondary" disabled={busy || Boolean(saving)} title={waitReason || saveReason || undefined} onClick={() => guard(() => load())}>重新加载最新草稿</Button>}>
            当前画布中的未保存修改仍保留。重新加载前可检查或复制这些修改。
        </InlineAlert>}
        {design && <details className="rd-review" key={reviewVersion} open={errors.length > 0 || (quality && draft) ? true : undefined}>
            <summary>{reviewReason}</summary>
            {inspection?.fingerprint && <p>SHA-256 <code>{inspection.fingerprint}</code></p>}
            {errors.length > 0 && <ul className="rd-fields">{errors.map((issue, i) =>
                <li key={issue.field + i}>{issue.stepId ? <Button variant="secondary" onClick={() => {
                    setSelected(issue.stepId);
                    setFocus({ id: issue.stepId });
                }}>{fieldErrorText(issue)}</Button> : issue.message}</li>)}</ul>}
        </details>}
        {data && !design && !pendingView && <div className="mes-card"><p>该产品版本暂无路线。{engineer && '新建草稿后即可编排工序。'}</p></div>}
        {design && <div className="rd-workbench">
            <RoutePalette design={design} data={data} readOnly={readOnly || busy} onInsert={insertStep}
                dirty={dirty} onSyncTemplate={saving || refreshing || conflict ? null : syncTemplate}
                onUpgrade={readOnly || busy || saving || refreshing || conflict ? null : upgradeMaterial}
                onDeleteTemplate={requestDeleteTemplate} onUpdate={update} onConfirm={setConfirmation} />
            <RouteFlowCanvas design={design} data={data} problems={problems} selected={step?.id} focusRequest={focus}
                readOnly={readOnly || busy} onSelect={selectStep} onMove={moveSteps} onConnect={connect} onInsert={insertStep}
                onRemoveEdge={(id) => update((current) => ({
                    ...current, graph: { ...current.graph, edges: current.graph.edges.filter((edge) => edgeKey(edge) !== id) },
                }))} />
            <StepInspectorDrawer step={step} revisionId={revisionId} data={data} design={design} readOnly={readOnly || busy} problems={problems[step?.id] ?? []}
                onPresetStart={beginPreset}
                busy={busy} onClose={() => { if (!busy) selectStep(null); }} onChange={changeStep} onRename={renameStep} onSaveTemplate={saveTemplate}
                onRemove={() => setConfirmation({
                    title: '删除工序？', message: '确认删除工序「' + (step.name || step.id) + '」及相关连线？请重新核对物料分配及返工规则。',
                    label: '确认删除工序', destructive: true, action: removeStep,
                })}
                onCondition={(rule) => update((current) => ({
                    ...current, graph: { ...current.graph, conditions: [
                        ...current.graph.conditions.filter(({ step_id }) => step_id !== selected), ...(rule ? [rule] : []),
                    ] },
                }))} />
        </div>}
        <AnimatedDrawer open={showDocs} size="lg" title="工程图纸与 3D" busy={busy} onClose={() => setShowDocs(false)}>
            {showDocs && <EngineeringDocumentsPanel entityType="product_revision" entityId={Number(revisionId)}
                defaultRevision={data?.revision?.revision_code ?? ''} canManage={canManageDocuments} />}
        </AnimatedDrawer>
        {data && <StandardActionsDrawer open={showActions} onClose={() => setShowActions(false)} canEdit={engineer} data={data}
            onSaved={(action) => setData((view) => {
                const versions = view.actions ?? [];
                if (versions.some(({ id }) => id === action.id)) return view;
                return { ...view, actions: [action, ...versions] };
            })} />}
        {design && <RouteSimulateModal open={simulate} onClose={() => setSimulate(false)} endpoint={endpoint} design={requestDesign} onErrors={setInspectionErrors}
            onSelect={(id) => { setSimulate(false); setSelected(id); setFocus({ id }); }} />}
        {design && excelOpen && <ExcelImportModal open design={design} data={data} onClose={() => setExcelOpen(false)} onApply={update} />}
        <AnimatedModal open={blueprintOpen} title="套用行业标准工艺蓝图" busy={busy} onClose={() => setBlueprintOpen(false)}>
            {blueprintOpen && <div className="rd-fields">
                <InlineAlert tone="warning">套用蓝图将使用选中模板的工序、检验项、辅料及自由流转网络替换当前草稿内容。</InlineAlert>
                {blueprintError && <InlineAlert tone="danger">{blueprintError}</InlineAlert>}
                <Select label="选择工艺蓝图" disabled={busy || conflict} value={blueprintId} onChange={(e) => setBlueprintId(e.target.value)}
                    options={blueprints.map((item) => ({ value: item.id, label: `${item.name}（${item.step_count} 工序）` }))} />
                {blueprints.find((item) => item.id === blueprintId) && (
                    <p className="text-sm mes-muted">{blueprints.find((item) => item.id === blueprintId).summary}</p>
                )}
                <div className="mes-button-row">
                    <Button disabled={!blueprintId || busy || conflict || !token} title={lockReason || (!token ? '缺少编辑凭证，请刷新' : !blueprintId ? '请选择工艺蓝图' : undefined)}
                        onClick={() => guard(applyBlueprint)}>{command === 'blueprint' ? '套用中…' : '确认套用并重载草稿'}</Button>
                    <Button variant="secondary" disabled={busy} onClick={() => setBlueprintOpen(false)}>取消</Button>
                </div>
            </div>}
        </AnimatedModal>
        <ConfirmDialog open={Boolean(confirmation)} title={confirmation?.title} confirmLabel={confirmation?.label}
            busy={busy} destructive={confirmation?.destructive} onCancel={() => setConfirmation(null)} onConfirm={() => {
                confirmation.action();
                setConfirmation(null);
            }}>{confirmation?.message}</ConfirmDialog>
    </PageTransition>;
}

const styles = `
    .rd-fields { display: grid; grid-template-columns: minmax(0, 1fr); gap: .75rem; align-content: start; min-width: 0; }
    .rd-row, .rd-inline, .rd-check { display: flex; align-items: center; gap: .6rem; flex-wrap: wrap; }
    .rd-row { justify-content: space-between; }
    .rd-row > .mes-field { flex: 1; min-width: 8rem; }
    .rd-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .65rem; }
    .rd-fields fieldset { min-inline-size: 0; }
    .rd-editor h1 { color: #0f2740; font-size: 1.4rem; font-weight: 750; }
    .rd-fields :is(h2, h3, legend) { color: #0f2740; font-weight: 700; }
    .rd-governance, .rd-review { background: #fff; border: 1px solid #d6e1eb; border-radius: 10px; padding: .85rem; }
    .rd-governance > .rd-row { justify-content: flex-start; }
    .rd-tools { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem 1rem; }
    .rd-tools .mes-button-row { gap: .35rem; }
    .rd-tools .mes-button { padding: .45rem .6rem; }
    .rd-review summary, .rd-box summary { cursor: pointer; }
    .rd-review ul { margin-top: .5rem; }
    .rd-review code { overflow-wrap: anywhere; }
    .rd-pill {
        display: inline-flex; align-items: center; gap: .3rem; max-width: 100%;
        border-radius: 5px; padding: .22rem .42rem; background: #edf2f7;
        color: #334e68; font-size: .73rem; font-weight: 700; overflow-wrap: anywhere;
    }
    .rd-pill--teal { background: #d9f2ed; color: #115e59; }
    .rd-pill--danger { background: #fee2e2; color: #b91c1c; }
    .rd-dirty { display: inline-flex; align-items: center; gap: .4rem; color: #92400e; font-size: .875rem; }
    .rd-dirty i { width: 8px; height: 8px; border-radius: 50%; background: #d97706; }
    .rd-workbench {
        position: relative; display: flex; min-height: 38rem; height: 69vh;
        overflow: hidden; background: #f5f8fb; border: 1px solid #d6e1eb; border-radius: 12px;
    }
    .rd-palette, .rd-inspector {
        display: flex; flex-direction: column; flex-shrink: 0; z-index: 2; background: #fff;
    }
    .rd-palette { width: min(330px, 29%); border-right: 1px solid #d6e1eb; }
    .rd-inspector { width: min(350px, 33%); border-left: 1px solid #d6e1eb; box-shadow: -6px 0 16px #0f274009; }
    .rd-palette--collapsed { width: 54px; }
    .rd-panel-heading { flex-shrink: 0; padding: .55rem .65rem; border-bottom: 1px solid #e2e8f0; }
    .rd-panel-body { flex: 1; min-height: 0; grid-auto-rows: max-content; padding: .75rem; overflow: auto; }
    .rd-palette .mes-tabs { flex-wrap: nowrap; gap: .15rem; overflow-x: auto; }
    .rd-palette .mes-tabs > button { flex: 1 0 auto; white-space: nowrap; padding: .45rem .18rem; font-size: .75rem; }
    .rd-template-list { grid-auto-rows: max-content; margin-top: .55rem; max-height: 12rem; overflow: auto; }
    .rd-template-row { display: flex; align-items: stretch; gap: .35rem; min-width: 0; }
    .rd-template-insert { flex: 1; min-width: 0; justify-content: flex-start; text-align: left; }
    .rd-template-insert span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .rd-template-delete { flex-shrink: 0; color: #64748b; }
    .rd-template-delete:hover:not(:disabled) { color: #b91c1c; background: #fee2e2; }
    .rd-box, .rd-preview { padding: .7rem; border: 1px solid #dbe5ee; border-radius: 8px; }
    .rd-preview { background: #f1f7fa; }
    .rd-box summary + div { margin-top: .55rem; }
    .rd-code { display: block; color: #526b82; font-size: .74rem; overflow-wrap: anywhere; }
    .rd-preset { text-align: left; white-space: normal; }
    .rd-search { max-width: 28rem; }
    .rd-canvas { position: relative; flex: 1; min-width: 0; min-height: 0; overflow: hidden; }
    .rd-canvas .react-flow__handle { background: #0d9488; width: 10px; height: 10px; border: 2px solid white; }
    .rd-canvas-empty {
        pointer-events: none; position: absolute; left: 50%; top: 44%; transform: translate(-50%, -50%);
        color: #526b82; text-align: center;
    }
    .rd-node {
        display: grid; gap: .4rem; padding: .7rem; background: #fff; color: #0f2740;
        border: 1px solid #cbd8e4; border-radius: 10px; box-shadow: 0 4px 14px #0f274017;
    }
    .rd-node--selected { outline: 3px solid #0d9488; }
    .rd-node--invalid { border-color: #dc2626; box-shadow: 0 0 0 2px #dc262655; }
    .rd-node h3 { font-size: .98rem; overflow-wrap: anywhere; }
    .rd-node-meta, .rd-node-pills, .rd-node-counters { display: flex; align-items: center; flex-wrap: wrap; gap: .38rem; }
    .rd-node-meta span { white-space: nowrap; min-width: 0; color: #526b82; font-size: .72rem; overflow: hidden; text-overflow: ellipsis; }
    .rd-node-meta strong { color: #0d7169; }
    .rd-node-counters span { display: inline-flex; align-items: center; gap: .2rem; font-size: .71rem; color: #365570; }
    @media (max-width: 840px) {
        .rd-workbench { min-height: 42rem; }
        .rd-workbench:has(.rd-inspector) {
            display: grid; grid-template-columns: minmax(54px, 32%) minmax(0, 1fr);
            grid-template-rows: minmax(16rem, 1fr) minmax(14rem, 1fr);
        }
        .rd-workbench:has(.rd-inspector):has(.rd-palette--collapsed) { grid-template-columns: 54px minmax(0, 1fr); }
        .rd-workbench:has(.rd-inspector) .rd-palette { width: 100%; min-height: 0; }
        .rd-inspector { grid-column: 1 / -1; width: 100%; min-height: 0; border-left: 0; border-top: 1px solid #d6e1eb; }
        .rd-palette:not(.rd-palette--collapsed) { width: min(235px, 40%); }
        .rd-canvas .react-flow__minimap { display: none; }
    }
    @media (max-width: 520px) {
        .rd-grid { grid-template-columns: minmax(0, 1fr); }
        .rd-workbench { min-height: 30rem; height: 70vh; }
        .rd-palette:not(.rd-palette--collapsed) { width: 45%; }
    }
`;

export default function RouteDesignerPage() {
    const { revisionId } = useParams();
    return <><style>{styles}</style>{revisionId ? <RouteEditor key={revisionId} revisionId={revisionId} /> : <RoutesIndex />}</>;
}
