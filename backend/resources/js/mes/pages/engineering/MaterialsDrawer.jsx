import React, { useEffect, useId, useRef, useState } from 'react';
import { trackingLabels, trackingOptions } from './tracking.js';
import { api, MES_API } from '../../lib/api.js';
import { intakeModeLabel, intakeModeOptions } from '../../lib/intakeMode.js';
import { useAuth } from '../../lib/auth.jsx';
import { AnimatedDrawer, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import UnitCombobox, { useKnownUnits } from '../../components/ui/UnitCombobox.jsx';
import {
    ManufacturedMaterialFields, MaterialEditForm, MaterialTypesPanel, TrackingHistory, UnitAliasesPanel, materialFormFields,
} from './MaterialMasterTabs.jsx';

export const ENGINEERING_API = `${MES_API}/engineering`;

export function useEngineeringPermissions() {
    const { can } = useAuth();
    const engineer = can('execution.engineer');
    const quality = can('execution.quality');
    const production = can('tab:production');
    const read = engineer || quality || production;
    const capabilityWrite = engineer || can('tab:structure');
    return {
        read,
        configure: engineer || production,
        production,
        productEngineering: engineer || can('tab:product_engineering'),
        materialRead: engineer || quality || can('tab:materials'),
        materialWrite: engineer || can('tab:materials'),
        routeRead: engineer || quality,
        capabilityRead: read || capabilityWrite,
        capabilityWrite,
        supervise: can('execution.supervise'),
    };
}

const MAX_LIST_PAGES = 25;

export function useEngineeringData(path, { list = false, keepPreviousKey = null, signal: externalSignal } = {}) {
    const [result, setResult] = useState(null);
    const [generation, setGeneration] = useState(0);
    const reload = () => setGeneration((value) => value + 1);

    useEffect(() => {
        if (!path || externalSignal?.aborted) return;
        const controller = new AbortController();
        const { signal } = controller;
        const abort = () => controller.abort();
        externalSignal?.addEventListener('abort', abort, { once: true });

        async function load() {
            try {
                let data;
                let truncated = false;
                if (list) {
                    const entries = [];
                    const [endpoint, query] = path.split('?');
                    const params = new URLSearchParams(query);
                    params.set('per_page', '100');
                    for (let page = 1; page <= MAX_LIST_PAGES; page++) {
                        signal.throwIfAborted();
                        params.set('page', String(page));
                        const response = await api(`${ENGINEERING_API}${endpoint}?${params}`, { signal });
                        signal.throwIfAborted();
                        entries.push(...response.data);
                        if (page >= (response.meta?.last_page ?? 1)) break;
                        if (page === MAX_LIST_PAGES || !response.data.length) {
                            truncated = true;
                            break;
                        }
                    }
                    data = entries;
                } else {
                    ({ data } = await api(`${ENGINEERING_API}${path}`, { signal }));
                }
                if (!signal.aborted) setResult({ path, keepKey: keepPreviousKey, generation, data, truncated, error: null });
            } catch (error) {
                if (!signal.aborted) {
                    setResult((previous) => ({
                        path,
                        keepKey: keepPreviousKey,
                        generation,
                        data: previous?.path === path || (keepPreviousKey != null && previous?.keepKey === keepPreviousKey)
                            ? previous.data
                            : null,
                        error,
                    }));
                }
            }
        }

        load();
        return () => {
            externalSignal?.removeEventListener('abort', abort);
            abort();
        };
    }, [path, list, generation, keepPreviousKey, externalSignal]);

    const exact = result?.path === path ? result : null;
    const kept = !exact && keepPreviousKey != null && result?.keepKey === keepPreviousKey ? result : null;
    const effective = exact ?? kept;
    return {
        data: effective?.data ?? null,
        truncated: Boolean(effective?.truncated),
        error: exact?.generation === generation ? exact.error : null,
        loading: Boolean(path && !externalSignal?.aborted && exact?.generation !== generation),
        reload,
    };
}

export function useEngineeringMutation() {
    const pending = useRef(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    async function run(task) {
        if (pending.current) return;
        pending.current = true;
        setBusy(true);
        setError(null);
        try {
            await task();
        } catch (failure) {
            setError(failure);
        } finally {
            pending.current = false;
            setBusy(false);
        }
    }

    return { busy, error, run, clearError: () => setError(null) };
}

export function EngineeringError({ error, title, onRetry }) {
    if (!error) return null;
    if (error.status === 403) return <AccessDenied title={title} />;
    const messages = [...new Set([error.message, ...Object.values(error.details?.errors ?? {}).flat()])];
    return (
        <InlineAlert tone="danger" title={title} actions={onRetry && (
            <Button variant="secondary" onClick={onRetry}>重试</Button>
        )}>
            {messages.map((message) => <div key={message}>{message}</div>)}
        </InlineAlert>
    );
}

export function ActiveBadge({ active, className }) {
    return <Badge tone={active ? 'ok' : 'neutral'} className={className}>{active ? '启用' : '停用'}</Badge>;
}

export function CodeNameFields({ record }) {
    return (
        <>
            <Input label="编码" name="code" defaultValue={record?.code} maxLength={50} required />
            <Input label="名称" name="name" defaultValue={record?.name} maxLength={255} required />
        </>
    );
}

export function SaveActions({ busy, onCancel, label = '保存', disabled = false, disabledTitle }) {
    return (
        <div className="mes-dialog-actions">
            <Button variant="secondary" onClick={onCancel} disabled={busy}>取消</Button>
            <Button type="submit" disabled={busy || disabled} title={busy ? '正在处理，请稍候' : disabled ? disabledTitle : undefined}>{busy ? '处理中…' : label}</Button>
        </div>
    );
}

export default function MaterialsDrawer({ open, onClose }) {
    const { materialRead, materialWrite } = useEngineeringPermissions();
    const mutation = useEngineeringMutation();
    function close() {
        if (mutation.busy) return;
        mutation.clearError();
        onClose();
    }
    return (
        <AnimatedDrawer open={open} busy={mutation.busy} title="物料主数据" onClose={close}>
            {open && (materialRead
                ? <MaterialTabs canWrite={materialWrite} onClose={close} mutation={mutation} />
                : <AccessDenied title="物料主数据" />)}
        </AnimatedDrawer>
    );
}

export function TrackingBadge({ type }) {
    return trackingLabels[type] ? <Badge tone={type === 'serial' ? 'teal' : 'neutral'}>{trackingLabels[type]}</Badge> : null;
}

export function ManufacturedBadge({ material }) {
    return material.is_manufactured ? <Badge tone="info">自制半成品</Badge> : null;
}

export function IntakeModeBadge({ mode }) {
    return <Badge tone={mode === 'quality' ? 'warning' : mode === 'ordinary' ? 'info' : 'neutral'}>{intakeModeLabel(mode)}</Badge>;
}

const tabs = [
    { value: 'catalog', label: '物料目录' },
    { value: 'types', label: '物料分类' },
    { value: 'aliases', label: '计量单位别名' },
];

function MaterialTabs({ canWrite, onClose, mutation }) {
    const id = useId();
    const [tab, setTab] = useState('catalog');
    const knownUnits = useKnownUnits({ enabled: true });

    function selectTab(value) {
        if (mutation.busy || value === tab) return;
        mutation.clearError();
        setTab(value);
    }

    return (
        <div className="mes-stack">
            <AnimatedTabs id={id} tabs={tabs} label="物料主数据" value={tab} onChange={selectTab} />
            <div role="tabpanel" id={`${id}-panel-${tab}`} aria-labelledby={`${id}-tab-${tab}`}>
                {tab === 'catalog' && (
                    <MaterialCatalog
                        canWrite={canWrite}
                        onClose={onClose}
                        mutation={mutation}
                        knownUnits={knownUnits.units}
                        onUnitUsed={knownUnits.remember}
                    />
                )}
                {tab === 'types' && <MaterialTypesPanel canWrite={canWrite} />}
                {tab === 'aliases' && <UnitAliasesPanel canWrite={canWrite} onChanged={knownUnits.reload} />}
            </div>
        </div>
    );
}

function MaterialCatalog({ canWrite, onClose, mutation, knownUnits, onUnitUsed }) {
    const materials = useEngineeringData('/materials', { list: true });
    const types = useEngineeringData('/material-types', { list: true });
    const [notice, setNotice] = useState('');
    const [createKey, setCreateKey] = useState(0);
    const [editing, setEditing] = useState(null);
    const [historyId, setHistoryId] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const materialRows = materials.data ?? [];
    const materialTypes = types.data ?? [];
    const typeNames = new Map(materialTypes.map((type) => [type.id, type.name]));
    const rowBusy = mutation.busy || materials.loading;

    function refresh(message) {
        setNotice(message);
        materials.reload();
    }

    function save(event) {
        event.preventDefault();
        if (!canWrite || editing) return;
        const fields = materialFormFields(event.currentTarget);
        setNotice('');
        mutation.run(async () => {
            const { data } = await api(`${ENGINEERING_API}/materials`, { method: 'POST', body: fields });
            onUnitUsed?.(data?.unit_of_measure);
            setCreateKey((key) => key + 1);
            refresh(`已创建 ${data.code} · ${data.name}，可在模板 BOM 中选择。`);
        });
    }

    function toggle(material) {
        setNotice('');
        mutation.run(async () => {
            const { data } = await api(`${ENGINEERING_API}/materials/${material.id}/toggle-active`, { method: 'POST' });
            refresh(`已${data.is_active ? '启用' : '停用'}物料 ${data.code}。`);
        });
    }

    function remove() {
        mutation.run(async () => {
            await api(`${ENGINEERING_API}/materials/${deleting.id}`, { method: 'DELETE' });
            setDeleting(null);
            refresh(`已删除物料 ${deleting.code}。`);
        });
    }

    function openAction(setTarget, material) {
        setHistoryId(null);
        mutation.clearError();
        setNotice('');
        setTarget(material);
    }

    return (
        <div className="mes-stack">
            {(materials.truncated || types.truncated) && <InlineAlert tone="warning">
                {materials.truncated ? '物料目录' : '物料分类'}数据较多，最多加载前 {MAX_LIST_PAGES} 页，请缩小检索范围。
            </InlineAlert>}
            <EngineeringError error={types.error} title="读取物料分类" onRetry={types.reload} />
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            {!editing && !deleting && <EngineeringError error={mutation.error} title="物料操作失败" />}
            {canWrite && (
                <form key={createKey} className="mes-form" onSubmit={save} aria-label="快速创建物料">
                    <h3 className="font-semibold">快速创建物料</h3>
                    <fieldset className="mes-form" disabled={mutation.busy || Boolean(editing)}>
                        <CodeNameFields />
                        <Select label="物料分类" name="material_type_id" defaultValue="">
                            <option value="">未分类</option>
                            {materialTypes.map((type) => <option key={type.id} value={type.id}>{type.code} · {type.name}</option>)}
                        </Select>
                        <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={knownUnits} maxLength={20} />
                        <Select label="追溯方式" name="tracking_type" options={trackingOptions} defaultValue="none" />
                        <ManufacturedMaterialFields />
                        <Select label="默认来料质检" name="default_intake_mode" options={intakeModeOptions} defaultValue="" />
                        <Input label="说明" name="description" />
                    </fieldset>
                    <SaveActions busy={mutation.busy && !editing} disabled={Boolean(editing)} onCancel={onClose} label="创建物料" />
                </form>
            )}
            <section aria-label="物料目录">
                <h3 className="mb-2 font-semibold">物料目录</h3>
                <EngineeringError error={materials.error} title="读取物料目录" onRetry={materials.reload} />
                {materials.loading && <p className="mes-muted" role="status">正在加载物料…</p>}
                {materials.data && (
                    materialRows.length ? (
                        <ul className="max-h-[60vh] divide-y divide-slate-200 overflow-auto">
                            {materialRows.map((material) => (
                                <li key={material.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                    <span>{material.code} · {material.name} <small className="mes-muted">
                                        {material.unit_of_measure} · {material.material_type_id == null ? '未分类'
                                            : typeNames.get(material.material_type_id) ?? `分类 #${material.material_type_id}`}
                                    </small></span>
                                    <ManufacturedBadge material={material} />
                                    <TrackingBadge type={material.tracking_type ?? 'none'} />
                                    <IntakeModeBadge mode={material.default_intake_mode} />
                                    <ActiveBadge active={material.is_active} />
                                    {!editing && <Button variant="ghost" disabled={rowBusy} aria-expanded={historyId === material.id}
                                        aria-label={`查看 ${material.code} 追溯方式变更记录`}
                                        onClick={() => setHistoryId(historyId === material.id ? null : material.id)}>
                                        {historyId === material.id ? '收起记录' : '变更记录'}
                                    </Button>}
                                    {canWrite && !editing && <div className="mes-button-row">
                                        <Button variant="secondary" aria-label={`编辑物料 ${material.code}`}
                                            disabled={rowBusy || types.loading} onClick={() => openAction(setEditing, material)}>编辑</Button>
                                        <Button variant="secondary" disabled={rowBusy} onClick={() => toggle(material)}>
                                            {material.is_active ? '停用' : '启用'}
                                        </Button>
                                        <Button variant="danger" disabled={rowBusy} onClick={() => openAction(setDeleting, material)}>删除</Button>
                                    </div>}
                                    {historyId === material.id && <TrackingHistory material={material} />}
                                    {canWrite && editing?.id === material.id && (
                                        <MaterialEditForm material={editing} materialTypes={materialTypes} knownUnits={knownUnits} mutation={mutation}
                                            onCancel={() => openAction(setEditing, null)} onSaved={(saved) => {
                                                onUnitUsed?.(saved?.unit_of_measure);
                                                setEditing(null);
                                                refresh(`已更新 ${saved.code} · ${saved.name}`);
                                            }} />
                                    )}
                                </li>
                            ))}
                        </ul>
                    ) : <p className="mes-muted">暂无物料</p>
                )}
            </section>
            {canWrite && deleting && (
                <ConfirmDialog open title="删除物料" confirmLabel="确认删除" destructive busy={mutation.busy}
                    onCancel={() => openAction(setDeleting, null)} onConfirm={remove}>
                    <p>确认删除物料「{deleting.code} · {deleting.name}」吗？</p>
                    <EngineeringError error={mutation.error} title="删除物料失败" />
                </ConfirmDialog>
            )}
        </div>
    );
}
