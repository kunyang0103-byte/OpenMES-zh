import React, { Fragment, useId, useMemo, useState } from 'react';
import { motion } from 'motion/react';
import { Link, useInRouterContext } from 'react-router-dom';
import { api } from '../../lib/api.js';
import { AnimatedDrawer, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import BomCsvImportModal, { automaticSupplyHint, bindingLabel, defaultSupplyMode, SupplyModeBadge } from './BomCsvImportModal.jsx';
import {
    ENGINEERING_API, EngineeringError, SaveActions, TrackingBadge, useEngineeringData, useEngineeringMutation, useEngineeringPermissions,
} from './MaterialsDrawer.jsx';

const tabs = [
    { value: 'template', label: '模板 BOM' },
    { value: 'snapshots', label: 'ERP / 试制路线 BOM 快照' },
];
const basisOptions = [
    { value: 'unit', label: '每台 / 件' },
    { value: 'carton', label: '每箱' },
    { value: 'pallet', label: '每托' },
];
const header = ['类型', '组件', '用量', '单位', '损耗率', '工序', '供料与绑定', '备注', '操作'];
const supplyModeOptions = [
    { value: 'factory_bind', label: '发料并绑定 SN 或批次' },
    { value: 'factory_consumable', label: '一般件 · 仅发料免绑码' },
    { value: 'supplier_provided', label: '供应商随件 · 免发料免绑码' },
];
const emptyFilters = { search: '', tracking: '', mode: '', step: '' };
const stepNumber = (step) => step.step_number ?? step.number;
const stepLabel = (step) => `${stepNumber(step)} · ${step.name ?? step.step_name}`;
const formatQty = (qty) => Number.isFinite(Number(qty)) ? String(Number(qty)) : '—';

function prepareBomTable(items, materials, products, steps) {
    const materialById = new Map(materials.map((entry) => [entry.id, entry]));
    const productById = new Map(products.map((entry) => [entry.id, entry]));
    const stepById = new Map(steps.map((step) => [step.id, step]));
    const byNumber = new Map(steps.map((step) => [stepNumber(step), step]));
    const rows = items.map((row) => {
        const material = Boolean(row.material_id);
        const master = material ? materialById.get(row.material_id) : productById.get(row.product_type_id);
        const component = (material ? row.material : row.product_type) ?? master;
        const tracking = material ? component?.tracking_type ?? master?.tracking_type : null;
        const mode = row.supply_mode || row.effective_supply_mode || defaultSupplyMode(tracking);
        const single = row.template_step ?? stepById.get(row.template_step_id);
        const assigned = row.snapshot_steps?.length > 1 ? row.snapshot_steps : single ? [single] : [];
        for (const step of assigned) {
            if (!byNumber.has(stepNumber(step))) byNumber.set(stepNumber(step), step);
        }
        const stepText = assigned.length > 1
            ? '多工序：' + assigned.map((s) => `${s.step_number} ${s.step_name}(${formatQty(s.qty)})`).join('、')
            : single ? stepLabel(single) : '—';
        return { row, material, master, component, tracking, mode, assigned, stepText };
    });
    const stepOptions = [...byNumber.values()].sort((a, b) => stepNumber(a) - stepNumber(b))
        .map((step) => ({ value: stepNumber(step), label: stepLabel(step) }));
    return { rows, stepOptions };
}

function BomItemForm({ row, materials, products, steps, canReadMaterials, busy, onSave, onCancel }) {
    const [component, setComponent] = useState(() => ({
        type: row?.product_type_id || (!row?.material_id && !canReadMaterials) ? 'product' : 'material',
        id: String(row?.material_id ?? row?.product_type_id ?? ''),
    }));
    const material = component.type === 'material';
    const catalog = material ? materials : products;
    const current = catalog.find(({ id }) => String(id) === component.id);
    const initialType = row?.material_id ? 'material' : 'product';
    const initialId = String(row?.material_id ?? row?.product_type_id ?? '');
    const retained = component.type === initialType && component.id === initialId;
    const keepBreakdown = retained && row?.snapshot_steps?.length > 1;
    const tracking = current?.tracking_type ?? (retained ? row?.material?.tracking_type : null);
    const automaticMode = defaultSupplyMode(tracking);
    const supplyOptions = supplyModeOptions.map((option) => option.value === 'factory_bind' && tracking
        ? { ...option, label: bindingLabel(tracking) } : option);
    const automaticLabel = supplyOptions.find(({ value }) => value === automaticMode)?.label;
    const options = catalog.filter(({ id, is_active }) => is_active || (retained && String(id) === initialId));
    const currentLabel = row?.material?.code ?? row?.product_type?.code;

    function submit(event) {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        if (!retained) fields[material ? 'material_id' : 'product_type_id'] = Number(component.id);
        fields.supply_mode = material ? fields.supply_mode || null : null;
        if (fields.template_step_id === 'snapshot') delete fields.template_step_id;
        else fields.template_step_id = fields.template_step_id ? Number(fields.template_step_id) : null;
        fields.scrap_percentage = fields.scrap_percentage || null;
        fields.notes = fields.notes.trim() || null;
        onSave(fields);
    }

    return (
        <form className="mes-form rounded-lg border border-teal-200 bg-teal-50/50 p-3" onSubmit={submit} aria-label={row ? '编辑 BOM 行' : '新增 BOM 行'}>
            <h3 className="font-semibold">{row ? `编辑 BOM 行 · ${currentLabel ?? row.id}` : '新增 BOM 行'}</h3>
            <fieldset disabled={busy} className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Select label="组件类型" value={component.type} options={[
                    { value: 'material', label: '物料', disabled: !canReadMaterials },
                    { value: 'product', label: '子产品' },
                ]} onChange={(event) => setComponent({ type: event.target.value, id: '' })} />
                <div className="space-y-1">
                    <Select label={material ? '物料' : '子产品'} value={component.id} required
                        onChange={(event) => setComponent({ ...component, id: event.target.value })}
                        options={[
                            { value: '', label: '请选择组件' },
                            ...(retained && component.id && !current && currentLabel ? [{ value: component.id, label: currentLabel }] : []),
                            ...options.map(({ id, code, name, is_active }) => ({ value: id, label: `${code} · ${name}${is_active ? '' : '（已停用）'}` })),
                        ]} />
                    {material && <TrackingBadge type={tracking} />}
                </div>
                {material && <Select label="供料与绑定方式" name="supply_mode" defaultValue={row?.supply_mode ?? ''}
                    options={[
                        { value: '', label: automaticLabel ? `自动 · ${automaticLabel}` : '按物料属性自动归类' },
                        ...supplyOptions,
                    ]} />}
                <Input label="用量" name="quantity_per_unit" type="number" required min="0.0001" max="99999999.9999"
                    step="0.0001" defaultValue={row?.quantity_per_unit} />
                <Input label="计量单位" value={current?.unit_of_measure ?? ''} placeholder="取自组件主数据" readOnly />
                <Select label="计量基准" name="per" options={basisOptions} defaultValue={row?.per ?? 'unit'} />
                <Input label="损耗率（%）" name="scrap_percentage" type="number" min="0" max="100" step="0.01"
                    defaultValue={row?.scrap_percentage} />
                <Select label="模板工序" name="template_step_id" defaultValue={keepBreakdown ? 'snapshot' : row?.template_step_id ?? ''} options={[
                    ...(keepBreakdown ? [{ value: 'snapshot', label: '保留快照多工序分配' }] : []),
                    { value: '', label: '不指定工序' },
                    ...steps.map((step) => ({ value: step.id, label: stepLabel(step) })),
                    ...(row?.template_step_id && !steps.some(({ id }) => id === row.template_step_id)
                        ? [{ value: row.template_step_id, label: row.template_step ? stepLabel(row.template_step) : `工序 #${row.template_step_id}` }] : []),
                ]} />
                <Input label="备注" name="notes" defaultValue={row?.notes} />
            </fieldset>
            {material && <p className="mes-muted text-sm">{automaticSupplyHint} 可手动指定供料方式。</p>}
            <SaveActions busy={busy} onCancel={onCancel} disabled={!component.id} />
        </form>
    );
}

const snapshotColumns = [
    { key: 'code', label: '物料', render: (row) => [row.code, row.name].filter(Boolean).join(' · ') || row.key || `物料 #${row.id}` },
    { key: 'qty', label: '用量', numeric: true },
    { key: 'step', label: '工序', value: (row) => row.step ?? row.step_id },
    { key: 'supply_mode', label: '供料与绑定', render: (row) => (
        <SupplyModeBadge mode={row.supply_mode || defaultSupplyMode(row.tracking_type)} trackingType={row.tracking_type} />
    ) },
    { key: 'revision', label: '物料版本' },
];

function snapshotKey(snapshot) {
    return `${snapshot.source}:${snapshot.revision_id}:${snapshot.version ?? ''}`;
}

function snapshotLabel(snapshot) {
    const source = snapshot.source === 'erp' ? `ERP BOM（${snapshot.source_ref}）`
        : snapshot.version === 0 ? '试制路线草稿' : `试制路线 V${snapshot.version}`;
    return `产品版本 ${snapshot.revision_code} · ${source}`;
}

function availableSnapshots(data) {
    const timestamp = (entry) => Date.parse(entry.snapshot_at?.replace(' ', 'T')) || 0;
    const trials = (data?.trial_route_boms ?? []).filter((entry) => entry.rows?.length)
        .sort((a, b) => b.version - a.version || b.revision_id - a.revision_id);
    const erp = (data?.execution_boms ?? []).filter((entry) => entry.rows?.length)
        .sort((a, b) => timestamp(b) - timestamp(a) || b.revision_id - a.revision_id);
    return [...trials, ...erp];
}

function SnapshotGroup({ title, description, snapshots, trial, onSync, disabled }) {
    return (
        <section className="mes-form">
            <div>
                <h3 className="font-semibold">{title}</h3>
                <p className="mes-muted text-sm">{description}</p>
            </div>
            {!snapshots.length && <p className="mes-muted">暂无记录</p>}
            {snapshots.map((snapshot) => (
                <div key={`${snapshot.revision_id}:${snapshot.version ?? snapshot.source_ref}`} className="mes-form">
                    <div className="mes-button-row text-sm">
                        <strong>产品版本 {snapshot.revision_code}</strong>
                        {trial ? <Badge>{snapshot.version === 0 ? '路线草稿' : `路线 V${snapshot.version}`}</Badge> : <>
                            <Badge tone="info">{snapshot.source_ref}</Badge>
                            {snapshot.snapshot_at && <time dateTime={snapshot.snapshot_at} className="mes-muted">{snapshot.snapshot_at}</time>}
                        </>}
                        {onSync && snapshot.rows?.length > 0 && (
                            <Button variant="secondary" disabled={disabled} onClick={() => onSync(snapshot)}>同步到模板 BOM</Button>
                        )}
                    </div>
                    <DataTable columns={snapshotColumns} rows={snapshot.rows ?? []}
                        rowKey={(row) => row.key ?? `${row.id}:${row.step ?? row.step_id}`} label={title} searchable={false} />
                </div>
            ))}
        </section>
    );
}

export default function BomManagerDrawer({ open, template, products, onClose }) {
    const inRouter = useInRouterContext();
    const permissions = useEngineeringPermissions();
    const mutation = useEngineeringMutation();
    const tabId = useId();
    const [tab, setTab] = useState('template');
    const [editor, setEditor] = useState(null);
    const [remove, setRemove] = useState(null);
    const [importOpen, setImportOpen] = useState(false);
    const [syncOpen, setSyncOpen] = useState(false);
    const [syncNotice, setSyncNotice] = useState('');
    const [selectedSnapshotKey, setSelectedSnapshotKey] = useState('');
    const [syncMode, setSyncMode] = useState('merge');
    const [steps, setSteps] = useState(template.steps ?? []);
    const [filters, setFilters] = useState(emptyFilters);
    const [upgrading, setUpgrading] = useState(null);
    const path = `/templates/${template.id}/bom`;
    const bom = useEngineeringData(open ? path : null, { list: true });
    const materials = useEngineeringData(open && permissions.materialRead ? '/materials' : null, { list: true });
    const snapshots = useEngineeringData(open && permissions.routeRead && (tab === 'snapshots' || syncOpen) ? `${path}/snapshots` : null);
    const choices = availableSnapshots(snapshots.data);
    const selected = selectedSnapshotKey ? choices.find((entry) => snapshotKey(entry) === selectedSnapshotKey) : choices[0];
    const materialRows = materials.data ?? [];
    const components = products.filter(({ id }) => id !== template.product_type_id);
    const { rows, stepOptions } = useMemo(() => prepareBomTable(bom.data ?? [], materials.data ?? [], products, steps),
        [bom.data, materials.data, products, steps]);
    const search = filters.search.trim().toLowerCase();
    const visible = rows.filter(({ component, tracking, mode, assigned }) => (
        (!search || [component?.code, component?.name].some((text) => text?.toLowerCase().includes(search)))
        && (!filters.tracking || tracking === filters.tracking)
        && (!filters.mode || mode === filters.mode)
        && (!filters.step || (filters.step === 'unassigned' ? !assigned.length
            : assigned.some((step) => String(stepNumber(step)) === filters.step)))
    ));
    const filterField = (key) => ({
        value: filters[key], onChange: (event) => setFilters({ ...filters, [key]: event.target.value }),
    });
    const blocked = Boolean(editor) || mutation.busy || Boolean(bom.loading && bom.data) || syncOpen;
    const editingBlocked = !permissions.productEngineering || blocked;

    function closeSync() {
        setSyncOpen(false);
        setSelectedSnapshotKey('');
        setSyncMode('merge');
        mutation.clearError();
    }

    function openSync(snapshot) {
        // Invalidate cached options when reopening, but keep the exact card the user just reviewed.
        if (!snapshot) snapshots.reload();
        mutation.clearError();
        setSyncNotice('');
        setSelectedSnapshotKey(snapshot ? snapshotKey(snapshot) : '');
        setSyncMode('merge');
        setSyncOpen(true);
        setTab('template');
    }

    function syncSnapshot(event) {
        event.preventDefault();
        if (!selected || snapshots.loading || snapshots.error || !permissions.productEngineering || !permissions.routeRead) return;
        mutation.run(async () => {
            const { data: result } = await api(`${ENGINEERING_API}${path}/sync-from-snapshot`, {
                method: 'POST',
                body: { source: selected.source, revision_id: selected.revision_id, version: selected.version ?? null, mode: syncMode },
            });
            const skipped = Object.values(result.skipped ?? {}).reduce((sum, count) => sum + count, 0);
            if (Array.isArray(result.steps)) setSteps(result.steps);
            setFilters(emptyFilters);
            const added = result.steps_created ? `已补充 ${result.steps_created} 道工序。` : '';
            setSyncNotice(`已从「${result.source_label ?? snapshotLabel(selected)}」同步：新增 ${result.created} 项，更新 ${result.updated} 项，移除 ${result.removed ?? 0} 项，跳过 ${skipped} 行。${added}`);
            closeSync();
            bom.reload();
        });
    }

    function close() {
        if (mutation.busy) return;
        setTab('template');
        setEditor(null);
        setRemove(null);
        setImportOpen(false);
        setFilters(emptyFilters);
        closeSync();
        setSyncNotice('');
        onClose();
    }

    function edit(row) {
        mutation.clearError();
        setSyncNotice('');
        setEditor({ row });
    }

    function save(fields) {
        mutation.run(async () => {
            const itemPath = editor.row ? `${path}/${editor.row.id}` : path;
            await api(`${ENGINEERING_API}${itemPath}`, { method: editor.row ? 'PATCH' : 'POST', body: fields });
            setEditor(null);
            bom.reload();
        });
    }

    function deleteItem() {
        mutation.run(async () => {
            await api(`${ENGINEERING_API}${path}/${remove.id}`, { method: 'DELETE' });
            setRemove(null);
            bom.reload();
        });
    }

    function upgradeTracking(material) {
        if (blocked || !permissions.materialWrite || !material?.id) return;
        mutation.run(async () => {
            setSyncNotice('');
            setUpgrading(material.id);
            try {
                await api(`${ENGINEERING_API}/materials/${material.id}`, { method: 'PATCH', body: { tracking_type: 'serial' } });
                setSyncNotice(`已将物料 ${material.code} 的追溯方式设为序列号 (SN)。`);
                bom.reload();
                materials.reload();
            } finally {
                setUpgrading(null);
            }
        });
    }

    const form = editor && (
        <BomItemForm key={editor.row?.id ?? 'new'} row={editor.row} materials={materialRows} products={components}
            steps={steps} canReadMaterials={permissions.materialRead} busy={mutation.busy} onSave={save} onCancel={() => {
                mutation.clearError();
                setEditor(null);
            }} />
    );

    return (
        <>
            <div className="[&_.mes-overlay\_\_panel]:w-[min(100%,66rem)]!">
                <AnimatedDrawer open={open} title={`管理 BOM · ${template.name} · V${template.version}`} onClose={close}>
                    <div className="mes-form mes-numeric">
                        <AnimatedTabs tabs={tabs} value={tab} id={tabId} label="BOM 数据来源" onChange={(next) => {
                            if (mutation.busy) return;
                            if (next === 'snapshots' && tab !== next && !syncOpen) snapshots.reload();
                            if (syncOpen && next !== 'template') closeSync();
                            setTab(next);
                        }} />
                        <section role="tabpanel" id={`${tabId}-panel-template`} aria-labelledby={`${tabId}-tab-template`} hidden={tab !== 'template'}>
                            <div className="mes-form">
                                <InlineAlert title="模板 BOM">
                                    在此维护工艺模板的物料清单和供料预设。执行用的 ERP BOM 与试制路线 BOM 可在「快照」页签查看。
                                </InlineAlert>
                                <div className="mes-button-row">
                                    <Button disabled={editingBlocked}
                                        title={!permissions.productEngineering ? '需要产品工程配置权限' : undefined}
                                        onClick={() => edit(null)}>新增 BOM 行</Button>
                                    <Button variant="secondary" disabled={editingBlocked}
                                        title={!permissions.productEngineering ? '需要产品工程配置权限' : undefined}
                                        onClick={() => { setSyncNotice(''); setImportOpen(true); }}>CSV 导入</Button>
                                    <Button variant="secondary" disabled={editingBlocked || !permissions.routeRead}
                                        title={!permissions.productEngineering ? '需要产品工程配置权限' : !permissions.routeRead ? '需要路线查看权限' : undefined}
                                        onClick={() => openSync()}>从路线 / ERP 快照同步</Button>
                                    {permissions.materialRead && (inRouter
                                        ? <Link className="mes-button mes-button--secondary" to="/engineering/materials">管理物料主数据</Link>
                                        : <a className="mes-button mes-button--secondary" href="/mes/engineering/materials">管理物料主数据</a>)}
                                </div>
                                {syncNotice && <InlineAlert tone="ok">{syncNotice}</InlineAlert>}
                                {syncOpen && <form className="mes-form rounded-lg border border-teal-200 bg-teal-50/50 p-3"
                                    aria-label="从快照同步到模板 BOM" onSubmit={syncSnapshot}>
                                    <h3 className="font-semibold">从快照同步到模板 BOM</h3>
                                    <EngineeringError error={snapshots.error} title="读取执行 BOM 快照" onRetry={snapshots.reload} />
                                    {snapshots.loading && <p className="mes-muted" role="status">正在加载执行 BOM 快照…</p>}
                                    {!snapshots.loading && !snapshots.error && (choices.length > 0 ? <>
                                        <fieldset disabled={mutation.busy} className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            <Select label="来源快照" value={selected ? snapshotKey(selected) : ''}
                                                onChange={(event) => setSelectedSnapshotKey(event.target.value)}
                                                options={[
                                                    ...(!selected ? [{ value: '', label: '快照已变更，请重新选择' }] : []),
                                                    ...choices.map((entry) => ({ value: snapshotKey(entry), label: `${snapshotLabel(entry)} · ${entry.rows.length} 行` })),
                                                ]} />
                                            <Select label="同步方式" value={syncMode} onChange={(event) => setSyncMode(event.target.value)} options={[
                                                { value: 'merge', label: '合并更新（默认，保留子产品行）' },
                                                { value: 'replace', label: '全量覆盖物料行（与快照对齐，保留子产品行）' },
                                            ]} />
                                        </fieldset>
                                        {syncMode === 'replace' && <InlineAlert tone="warning">将移除本次未同步的模板物料行，保留子产品行。</InlineAlert>}
                                    </> : <p className="mes-muted">暂无可同步的路线或 ERP 物料快照。</p>)}
                                    <SaveActions label="确认同步" busy={mutation.busy} onCancel={closeSync}
                                        disabled={!selected || snapshots.loading || Boolean(snapshots.error)} />
                                </form>}
                                {!remove && <EngineeringError error={mutation.error} title="维护模板 BOM" />}
                                <EngineeringError error={bom.error} title="读取模板 BOM" onRetry={bom.reload} />
                                <EngineeringError error={materials.error} title="读取物料单位与编码" onRetry={materials.reload} />
                                {editor && !editor.row && form}
                                <fieldset className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4" aria-label="筛选模板 BOM"
                                    disabled={Boolean(editor) || mutation.busy}>
                                    <Input label="搜索物料" type="search" placeholder="物料编码或名称" {...filterField('search')} />
                                    <Select label="筛选追溯方式" {...filterField('tracking')} options={[
                                        { value: '', label: '全部追溯方式' }, { value: 'serial', label: '序列号 (SN)' },
                                        { value: 'batch', label: '批次' }, { value: 'none', label: '无需追溯' },
                                    ]} />
                                    <Select label="筛选供料方式" {...filterField('mode')} options={[
                                        { value: '', label: '全部供料方式' }, ...supplyModeOptions,
                                    ]} />
                                    <Select label="筛选工序" {...filterField('step')} options={[
                                        { value: '', label: '全部工序' }, { value: 'unassigned', label: '未指定工序' }, ...stepOptions,
                                    ]} />
                                </fieldset>
                                {Object.values(filters).some(Boolean) && <div className="mes-button-row">
                                    <small className="mes-muted" role="status">匹配 {visible.length} / {rows.length} 行</small>
                                    <Button variant="ghost" disabled={Boolean(editor) || mutation.busy} onClick={() => setFilters(emptyFilters)}>清空筛选</Button>
                                </div>}
                                <div className="mes-table">
                                    <div className="mes-table__scroll" aria-busy={bom.loading}>
                                        <table aria-label="模板 BOM 明细">
                                            <thead><tr>{header.map((label, index) => (
                                                <th key={label} scope="col" className={index === 2 || index === 4 ? 'mes-table__number' : ''}>{label}</th>
                                            ))}</tr></thead>
                                            <tbody>
                                                {visible.map(({ row, material, master, component, tracking, mode, stepText }) => {
                                                    return (
                                                        <Fragment key={row.id}>
                                                            <tr>
                                                                <td>{material ? '物料' : '子产品'}</td>
                                                                <td>{component ? `${component.code} · ${component.name}` : '—'}</td>
                                                                <td className="mes-table__number">{row.quantity_per_unit}</td>
                                                                <td>{master?.unit_of_measure ?? '—'} · {basisOptions.find(({ value }) => value === (row.per ?? 'unit'))?.label}</td>
                                                                <td className="mes-table__number">{row.scrap_percentage}%</td>
                                                                <td className="min-w-32 break-words">{stepText}</td>
                                                                <td>
                                                                    <SupplyModeBadge mode={mode} trackingType={tracking} /> <small className="mes-muted">{row.supply_mode ? '手动' : '自动'}</small>
                                                                    {permissions.materialWrite && row.material?.id && row.supply_mode === 'factory_bind' && tracking !== 'serial' && (
                                                                        <Button variant="ghost" disabled={blocked} title="修改物料主数据，所有使用该物料的模板都会生效"
                                                                            onClick={() => upgradeTracking(row.material)}>
                                                                            {upgrading === row.material.id ? '设置中…' : '设为 SN'}
                                                                        </Button>
                                                                    )}
                                                                </td>
                                                                <td className="break-words">{row.notes ?? '—'}</td>
                                                                <td><div className="mes-button-row">
                                                                    <Button variant="ghost" disabled={editingBlocked}
                                                                        title={!permissions.productEngineering ? '需要产品工程配置权限' : undefined}
                                                                        onClick={() => edit(row)}>编辑</Button>
                                                                    <Button variant="ghost" disabled={editingBlocked}
                                                                        title={!permissions.productEngineering ? '需要产品工程配置权限' : undefined}
                                                                        onClick={() => { mutation.clearError(); setRemove(row); }}>删除</Button>
                                                                </div></td>
                                                            </tr>
                                                            {editor?.row?.id === row.id && <tr><td colSpan={header.length}>{form}</td></tr>}
                                                        </Fragment>
                                                    );
                                                })}
                                                {!visible.length && !bom.error && (
                                                    <tr><td colSpan={header.length} className="mes-muted">
                                                        {bom.loading ? '正在加载模板 BOM…' : rows.length ? '没有符合筛选条件的 BOM 行。'
                                                            : '暂无模板 BOM 行。若已在工艺路线或 ERP 中维护执行 BOM，可点击「从路线 / ERP 快照同步」一键导入。'}
                                                    </td></tr>
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section role="tabpanel" id={`${tabId}-panel-snapshots`} aria-labelledby={`${tabId}-tab-snapshots`} hidden={tab !== 'snapshots'}>
                            {tab === 'snapshots' && <motion.div className="mes-form" initial={{ opacity: 0 }} animate={{ opacity: 1 }} transition={{ duration: 0.18 }}>
                                <InlineAlert title="执行 BOM 快照 · 只读">
                                    按关联的产品版本与路线版本对照执行清单。修改模板 BOM 不会改变已发布路线的快照。
                                </InlineAlert>
                                {!permissions.routeRead && <AccessDenied title="ERP / 试制路线 BOM 快照" />}
                                <EngineeringError error={snapshots.error} title="读取执行 BOM 快照" onRetry={snapshots.reload} />
                                {snapshots.loading && <p className="mes-muted" role="status">正在加载执行 BOM 快照…</p>}
                                {!snapshots.loading && !snapshots.error && snapshots.data && <>
                                    <SnapshotGroup title="ERP BOM 快照" description="来源为产品版本导入的正式 ERP 执行物料清单。"
                                        snapshots={snapshots.data.execution_boms} disabled={editingBlocked} onSync={permissions.productEngineering ? openSync : null} />
                                    <SnapshotGroup title="试制路线 BOM" description="来源为路线画布中的试制草稿，或已发布试制路线的冻结清单。"
                                        snapshots={snapshots.data.trial_route_boms} trial disabled={editingBlocked} onSync={permissions.productEngineering ? openSync : null} />
                                </>}
                            </motion.div>}
                        </section>
                    </div>
                </AnimatedDrawer>
            </div>
            <ConfirmDialog open={Boolean(remove)} title="删除 BOM 行" confirmLabel="删除" busy={mutation.busy} destructive
                onCancel={() => { mutation.clearError(); setRemove(null); }} onConfirm={deleteItem}>
                <p>删除组件 {remove?.material?.code ?? remove?.product_type?.code} 的模板 BOM 行？</p>
                <EngineeringError error={mutation.error} title="删除 BOM 行" />
            </ConfirmDialog>
            <BomCsvImportModal open={importOpen} onClose={() => setImportOpen(false)} templateId={template.id}
                materials={materialRows} products={components} steps={steps} onImported={bom.reload} />
        </>
    );
}
