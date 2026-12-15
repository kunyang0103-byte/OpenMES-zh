import React, { Fragment, useId, useState } from 'react';
import { motion } from 'motion/react';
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
import BomCsvImportModal, { SupplyModeBadge } from './BomCsvImportModal.jsx';
import {
    ENGINEERING_API, EngineeringError, SaveActions, useEngineeringData, useEngineeringMutation, useEngineeringPermissions,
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
    { value: '', label: '随物料属性自动（核心件绑码 / 一般件免绑码）' },
    { value: 'factory_bind', label: '核心件 · 发料并逐台绑码' },
    { value: 'factory_consumable', label: '一般件 · 仅发料免绑码' },
    { value: 'supplier_provided', label: '供应商随件 · 免发料免绑码' },
];

function TrackingBadge({ type }) {
    if (type === 'serial') return <Badge tone="teal">核心件 · 序列号 (SN)</Badge>;
    if (type === 'batch') return <Badge tone="neutral">一般件 · 批次</Badge>;
    if (type === 'none') return <Badge tone="neutral">一般件 · 无需追溯</Badge>;
    return null;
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
    const options = catalog.filter(({ id, is_active }) => is_active || (retained && String(id) === initialId));
    const currentLabel = row?.material?.code ?? row?.product_type?.code;

    function submit(event) {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        if (!retained) fields[material ? 'material_id' : 'product_type_id'] = Number(component.id);
        fields.supply_mode = material ? fields.supply_mode || null : null;
        fields.template_step_id = fields.template_step_id ? Number(fields.template_step_id) : null;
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
                    {material && <TrackingBadge type={current?.tracking_type ?? (retained ? row?.material?.tracking_type : null)} />}
                </div>
                {material && <Select label="供料与绑定方式" name="supply_mode" defaultValue={row?.supply_mode ?? ''} options={supplyModeOptions} />}
                <Input label="用量" name="quantity_per_unit" type="number" required min="0.0001" max="99999999.9999"
                    step="0.0001" defaultValue={row?.quantity_per_unit} />
                <Input label="计量单位" value={current?.unit_of_measure ?? ''} placeholder="取自组件主数据" readOnly />
                <Select label="计量基准" name="per" options={basisOptions} defaultValue={row?.per ?? 'unit'} />
                <Input label="损耗率（%）" name="scrap_percentage" type="number" min="0" max="100" step="0.01"
                    defaultValue={row?.scrap_percentage} />
                <Select label="模板工序" name="template_step_id" defaultValue={row?.template_step_id ?? ''} options={[
                    { value: '', label: '不指定工序' },
                    ...steps.map(({ id, number, name }) => ({ value: id, label: `${number} · ${name}` })),
                    ...(row?.template_step_id && !steps.some(({ id }) => id === row.template_step_id)
                        ? [{ value: row.template_step_id, label: `工序 #${row.template_step_id}` }] : []),
                ]} />
                <Input label="备注" name="notes" defaultValue={row?.notes} />
            </fieldset>
            <SaveActions busy={busy} onCancel={onCancel} disabled={!component.id} />
        </form>
    );
}

const snapshotColumns = [
    { key: 'code', label: '物料', render: (row) => row.code ?? row.key ?? `物料 #${row.id}` },
    { key: 'qty', label: '用量', numeric: true },
    { key: 'step', label: '工序', value: (row) => row.step ?? row.step_id },
    { key: 'supply_mode', label: '供料与绑定', render: (row) => <SupplyModeBadge mode={row.supply_mode || 'factory_bind'} /> },
    { key: 'revision', label: '物料版本' },
];

function SnapshotGroup({ title, description, snapshots, trial }) {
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
                    </div>
                    <DataTable columns={snapshotColumns} rows={snapshot.rows ?? []}
                        rowKey={(row) => row.key ?? `${row.id}:${row.step ?? row.step_id}`} label={title} searchable={false} />
                </div>
            ))}
        </section>
    );
}

export default function BomManagerDrawer({ open, template, products, onClose }) {
    const permissions = useEngineeringPermissions();
    const mutation = useEngineeringMutation();
    const tabId = useId();
    const [tab, setTab] = useState('template');
    const [editor, setEditor] = useState(null);
    const [remove, setRemove] = useState(null);
    const [importOpen, setImportOpen] = useState(false);
    const path = `/templates/${template.id}/bom`;
    const bom = useEngineeringData(open ? path : null, { list: true });
    const materials = useEngineeringData(open && permissions.materialRead ? '/materials' : null, { list: true });
    const snapshots = useEngineeringData(open && tab === 'snapshots' && permissions.routeRead ? `${path}/snapshots` : null);
    const materialRows = materials.data ?? [];
    const components = products.filter(({ id }) => id !== template.product_type_id);
    const steps = template.steps ?? [];
    const editingBlocked = !permissions.productEngineering || Boolean(editor) || mutation.busy || Boolean(bom.loading && bom.data);

    function close() {
        if (mutation.busy) return;
        setTab('template');
        setEditor(null);
        setRemove(null);
        mutation.clearError();
        onClose();
    }

    function edit(row) {
        mutation.clearError();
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
                        <AnimatedTabs tabs={tabs} value={tab} id={tabId} label="BOM 数据来源" onChange={setTab} />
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
                                        onClick={() => setImportOpen(true)}>CSV 导入</Button>
                                </div>
                                {!remove && <EngineeringError error={mutation.error} title="维护模板 BOM" />}
                                <EngineeringError error={bom.error} title="读取模板 BOM" onRetry={bom.reload} />
                                <EngineeringError error={materials.error} title="读取物料单位与编码" onRetry={materials.reload} />
                                {editor && !editor.row && form}
                                <div className="mes-table">
                                    <div className="mes-table__scroll" aria-busy={bom.loading}>
                                        <table aria-label="模板 BOM 明细">
                                            <thead><tr>{header.map((label, index) => (
                                                <th key={label} scope="col" className={index === 2 || index === 4 ? 'mes-table__number' : ''}>{label}</th>
                                            ))}</tr></thead>
                                            <tbody>
                                                {(bom.data ?? []).map((row) => {
                                                    const material = Boolean(row.material_id);
                                                    const catalog = material ? materialRows : components;
                                                    const component = material ? row.material : row.product_type;
                                                    const master = catalog.find(({ id }) => id === (row.material_id ?? row.product_type_id));
                                                    const tracking = material && (component?.tracking_type ?? master?.tracking_type);
                                                    const mode = row.effective_supply_mode || row.supply_mode
                                                        || (['batch', 'none'].includes(tracking) ? 'factory_consumable' : 'factory_bind');
                                                    const step = steps.find(({ id }) => id === row.template_step_id);
                                                    return (
                                                        <Fragment key={row.id}>
                                                            <tr>
                                                                <td>{material ? '物料' : '子产品'}</td>
                                                                <td>{component ? `${component.code} · ${component.name}` : '—'}</td>
                                                                <td className="mes-table__number">{row.quantity_per_unit}</td>
                                                                <td>{master?.unit_of_measure ?? '—'} · {basisOptions.find(({ value }) => value === (row.per ?? 'unit'))?.label}</td>
                                                                <td className="mes-table__number">{row.scrap_percentage}%</td>
                                                                <td>{step ? `${step.number} · ${step.name}` : row.template_step_id ?? '—'}</td>
                                                                <td>
                                                                    <SupplyModeBadge mode={mode} /> <small className="mes-muted">{row.supply_mode ? '手动' : '自动'}</small>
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
                                                {!bom.data?.length && !bom.error && (
                                                    <tr><td colSpan={header.length} className="mes-muted">
                                                        {bom.loading ? '正在加载模板 BOM…' : '暂无模板 BOM 行'}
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
                                {snapshots.data && <>
                                    <SnapshotGroup title="ERP BOM 快照" description="来源为产品版本导入的正式 ERP 执行物料清单。"
                                        snapshots={snapshots.data.execution_boms} />
                                    <SnapshotGroup title="试制路线 BOM" description="来源为路线画布中的试制草稿，或已发布试制路线的冻结清单。"
                                        snapshots={snapshots.data.trial_route_boms} trial />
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
