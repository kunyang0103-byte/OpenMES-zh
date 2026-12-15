import React, { useEffect, useRef, useState } from 'react';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';

export const ENGINEERING_API = `${MES_API}/engineering`;

export function useEngineeringPermissions() {
    const { can } = useAuth();
    const engineer = can('execution.engineer');
    const quality = can('execution.quality');
    const production = can('tab:production');
    return {
        read: engineer || quality || production,
        configure: engineer || production,
        production,
        productEngineering: engineer || can('tab:product_engineering'),
        materialRead: engineer || quality || can('tab:materials'),
        materialWrite: engineer || can('tab:materials'),
        routeRead: engineer || quality,
        capabilityWrite: engineer || can('tab:structure'),
        supervise: can('execution.supervise'),
    };
}

export function useEngineeringData(path, { list = false } = {}) {
    const [result, setResult] = useState(null);
    const [generation, setGeneration] = useState(0);
    const reload = () => setGeneration((value) => value + 1);

    useEffect(() => {
        if (!path) return;
        const controller = new AbortController();
        const { signal } = controller;

        async function load() {
            try {
                let data;
                if (list) {
                    const entries = [];
                    const [endpoint, query] = path.split('?');
                    const params = new URLSearchParams(query);
                    params.set('per_page', '100');
                    for (let page = 1; ; page++) {
                        params.set('page', String(page));
                        const response = await api(`${ENGINEERING_API}${endpoint}?${params}`, { signal });
                        signal.throwIfAborted();
                        entries.push(...response.data);
                        if (page >= (response.meta?.last_page ?? 1)) break;
                    }
                    data = entries;
                } else {
                    ({ data } = await api(`${ENGINEERING_API}${path}`, { signal }));
                }
                if (!signal.aborted) setResult({ path, generation, data, error: null });
            } catch (error) {
                if (!signal.aborted) {
                    setResult((previous) => ({
                        path, generation, data: previous?.path === path ? previous.data : null, error,
                    }));
                }
            }
        }

        load();
        return () => controller.abort();
    }, [path, list, generation]);

    const current = result?.path === path ? result : null;
    return {
        data: current?.data ?? null,
        error: current?.generation === generation ? current.error : null,
        loading: Boolean(path && current?.generation !== generation),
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

export function SaveActions({ busy, onCancel, label = '保存', disabled = false }) {
    return (
        <div className="mes-dialog-actions">
            <Button variant="secondary" onClick={onCancel} disabled={busy}>取消</Button>
            <Button type="submit" disabled={busy || disabled}>{busy ? '处理中…' : label}</Button>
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
        <AnimatedDrawer open={open} title="物料主数据" onClose={close}>
            {open && <MaterialCatalog canRead={materialRead} canWrite={materialWrite} onClose={close} mutation={mutation} />}
        </AnimatedDrawer>
    );
}

const trackingTypes = {
    serial: { label: '核心件 · 序列号 (SN)', tone: 'teal' },
    batch: { label: '一般件 · 批次', tone: 'neutral' },
    none: { label: '一般件 · 无需追溯', tone: 'neutral' },
};

function MaterialFields({ material }) {
    return <>
        {material ? <Input label="名称" name="name" defaultValue={material.name} maxLength={255} required /> : <CodeNameFields />}
        <Input label="计量单位" name="unit_of_measure" defaultValue={material?.unit_of_measure ?? 'pcs'} maxLength={20} />
        <Select label="追溯方式" name="tracking_type" defaultValue={material?.tracking_type ?? 'none'} options={[
            { value: 'none', label: '无需追溯' },
            { value: 'batch', label: '批次' },
            { value: 'serial', label: '序列号（核心件，需逐件绑 SN）' },
        ]} />
        <Input label="说明" name="description" defaultValue={material?.description ?? ''} />
        {material && <label className="flex items-center gap-2">
            <input type="checkbox" name="is_active" defaultChecked={material.is_active} />启用物料
        </label>}
    </>;
}

function MaterialCatalog({ canRead, canWrite, onClose, mutation }) {
    const materials = useEngineeringData(canRead ? '/materials' : null, { list: true });
    const [editingId, setEditingId] = useState(null);
    const [notice, setNotice] = useState('');
    const materialRows = materials.data ?? [];

    function edit(id) {
        mutation.clearError();
        setNotice('');
        setEditingId(id);
    }

    function save(event, material) {
        event.preventDefault();
        if (!canWrite) return;
        const form = event.currentTarget;
        const fields = Object.fromEntries(new FormData(form));
        if (material) fields.is_active = form.elements.is_active.checked;
        mutation.run(async () => {
            setNotice('');
            const endpoint = `${ENGINEERING_API}/materials`;
            const { data } = await api(material ? `${endpoint}/${material.id}` : endpoint, {
                method: material ? 'PATCH' : 'POST', body: fields,
            });
            if (material) {
                setNotice(`已更新 ${data.code} · ${data.name}`);
                setEditingId(null);
            } else {
                setNotice(`已创建 ${data.code} · ${data.name}，可在模板 BOM 中选择。`);
                form.reset();
            }
            materials.reload();
        });
    }

    return (
        <div className="mes-stack">
            {canWrite ? (
                <form className="mes-form" onSubmit={save} aria-label="快速创建物料">
                    <h3 className="font-semibold">快速创建物料</h3>
                    {editingId === null && <EngineeringError error={mutation.error} title="创建物料" />}
                    <fieldset className="mes-form" disabled={mutation.busy || editingId !== null}>
                        <MaterialFields />
                    </fieldset>
                    <SaveActions busy={mutation.busy} disabled={editingId !== null} onCancel={onClose} label="创建物料" />
                </form>
            ) : <AccessDenied title="创建物料" />}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <section aria-label="物料目录">
                <h3 className="mb-2 font-semibold">物料目录</h3>
                <EngineeringError error={materials.error} title="读取物料目录" onRetry={materials.reload} />
                {materials.loading && <p className="mes-muted" role="status">正在加载物料…</p>}
                {materials.data && (
                    materialRows.length ? (
                        <ul className="max-h-[60vh] divide-y divide-slate-200 overflow-auto">
                            {materialRows.map((material) => {
                                const tracking = trackingTypes[material.tracking_type] ?? trackingTypes.none;
                                const editing = editingId === material.id;
                                return <li key={material.id} className="py-2 text-sm">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="mr-auto">{material.code} · {material.name} <small className="mes-muted">{material.unit_of_measure}</small></span>
                                        <Badge tone={tracking.tone}>{tracking.label}</Badge>
                                        <ActiveBadge active={material.is_active} />
                                        {canWrite && !editing && <Button variant="secondary" aria-label={`编辑物料 ${material.code}`}
                                            disabled={mutation.busy || editingId !== null} onClick={() => edit(material.id)}>编辑</Button>}
                                    </div>
                                    {canWrite && editing && <form className="mes-form mt-2" aria-label={`编辑物料 ${material.code}`}
                                        onSubmit={(event) => save(event, material)}>
                                        <EngineeringError error={mutation.error} title="更新物料" />
                                        <fieldset className="mes-form" disabled={mutation.busy}>
                                            <MaterialFields material={material} />
                                        </fieldset>
                                        <SaveActions busy={mutation.busy} onCancel={() => edit(null)} />
                                    </form>}
                                </li>;
                            })}
                        </ul>
                    ) : <p className="mes-muted">暂无物料</p>
                )}
            </section>
        </div>
    );
}
