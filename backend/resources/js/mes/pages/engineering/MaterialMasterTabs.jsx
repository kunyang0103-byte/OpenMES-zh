import React, { useEffect, useId, useState } from 'react';
import { trackingOptions } from './tracking.js';
import { intakeModeOptions } from '../../lib/intakeMode.js';
import { api } from '../../lib/api.js';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import UnitCombobox from '../../components/ui/UnitCombobox.jsx';
import { ENGINEERING_API, SaveActions, useEngineeringData, useEngineeringMutation } from './MaterialsDrawer.jsx';

function MasterError({ error, onRetry }) {
    if (!error) return null;
    const errors = Object.values(error.details?.errors ?? {}).flat();
    const message = {
        401: '请重新登录。',
        403: '当前账号无权执行此操作。',
        404: '记录已不存在，请刷新列表。',
        419: '会话已过期，请刷新页面。',
    }[error.status] ?? (/[\u4e00-\u9fff]/.test(error.message) ? error.message : '操作失败，请重试。');

    return (
        <InlineAlert tone="danger" actions={onRetry && <Button variant="secondary" onClick={onRetry}>重试</Button>}>
            {errors.length ? [...new Set(errors)].map((text) => <div key={text}>{text}</div>) : message}
        </InlineAlert>
    );
}

export function useTrackingReview({ materialId, materialIds, tracking, error }) {
    const enabled = Boolean(tracking && (materialId || materialIds?.length));
    const preview = usePolledResource(async ({ signal }) => {
        const endpoint = `${ENGINEERING_API}/materials`;
        const { data } = materialIds
            ? await api(`${endpoint}/batch-tracking-impact`, {
                method: 'POST', signal, body: { material_ids: materialIds, tracking_type: tracking },
            })
            : await api(`${endpoint}/${materialId}/tracking-impact?to=${tracking}`, { signal });
        return data;
    }, { enabled, deps: [materialId, materialIds, tracking], intervalMs: 0 });

    // A receipt can arrive between preview and save. Show the new impact before retrying.
    const refresh = preview.refresh;
    useEffect(() => {
        if (error?.details?.errors?.confirm_impact) refresh();
    }, [error, refresh]);

    const ready = !preview.loading && !preview.error && typeof preview.data?.has_impact === 'boolean';
    const unchanged = ready && (preview.data.changed === false || preview.data.affected_count === 0);
    return { ...preview, enabled, unchanged, disabled: enabled && (!ready || unchanged) };
}

const impactLabels = {
    active_lots_count: '在库批次', active_lots_qty: '可用库存数量', available_sublots_count: '可用子批次',
    serial_units_count: '序列号记录', open_voucher_lines_count: '未结发料单行',
    running_batch_allocations_count: '在制批次分配', pending_receipts_count: '待上架收货记录',
    draft_routes_count: '引用物料的工艺草稿', published_routes_exceeding_target_count: '采集要求高于目标的已发布工艺',
};
const serialStatuses = { in_production: '在制', completed: '已完工', scrapped: '已报废', shipped: '已发货', blocked: '已暂停' };

function impactSummary(impact) {
    const counts = impact?.counts ?? impact?.totals ?? {};
    const parts = Object.entries(impactLabels).filter(([key]) => counts[key] > 0)
        .map(([key, label]) => `${label} ${counts[key]}`);
    return parts.join('，') || '无在库或在制影响';
}

export function TrackingReview({ review, batch = false }) {
    if (!review.enabled) return null;
    const { data, loading, error, refresh, unchanged } = review;
    const counts = data?.counts ?? data?.totals;
    const statuses = Object.entries(counts?.serial_units_by_status ?? {});
    return (
        <section className="mes-form" aria-label="追溯方式变更影响">
            {loading && <p className="mes-muted" role="status">正在检查变更影响…</p>}
            <MasterError error={error} onRetry={refresh} />
            {unchanged && <InlineAlert>已是目标追溯方式，无需重复变更。请刷新物料目录。</InlineAlert>}
            {!loading && !error && !unchanged && data && <>
                {batch && <p>本次将变更 {data.affected_count} 种物料，已是目标方式的物料将跳过。</p>}
                {data.has_impact ? (
                    <InlineAlert tone="warning" title="变更影响">
                        <dl className="mt-2 grid grid-cols-1 gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                            {Object.entries(impactLabels).map(([key, label]) => (
                                <div key={key} className="flex justify-between gap-3">
                                    <dt>{label}</dt><dd className="font-semibold tabular-nums">{counts?.[key] ?? 0}</dd>
                                </div>
                            ))}
                        </dl>
                        {statuses.length > 0 && <p className="mt-2 text-sm">
                            {statuses.map(([status, n]) => `${serialStatuses[status] ?? '其他'} ${n}`).join('，')}
                        </p>}
                        {batch && <details className="mt-2 text-sm">
                            <summary className="cursor-pointer">查看受影响物料</summary>
                            <ul className="mt-1 max-h-40 space-y-1 overflow-y-auto">
                                {data.items.filter((item) => item.has_impact).map((item) => (
                                    <li key={item.material_id}>{item.material_code} · {item.material_name}　{impactSummary(item)}</li>
                                ))}
                            </ul>
                        </details>}
                    </InlineAlert>
                ) : <InlineAlert>当前无在库或在制影响</InlineAlert>}
            </>}
            {!unchanged && <Input label="变更原因（选填）" name={batch ? 'reason' : 'tracking_reason'}
                maxLength={500} placeholder="选填，可说明调整追溯方式的原因" />}
            {!review.disabled && data?.has_impact && (
                <label className="flex items-start gap-2 text-sm">
                    <input type="checkbox" className="mt-0.5 size-4 shrink-0 accent-teal-700" name="confirm_impact" required />
                    已知晓上述影响并确认修改（仅对后续收货与新下达工单生效）
                </label>
            )}
        </section>
    );
}

export function TrackingHistory({ material }) {
    const [page, setPage] = useState(1);
    const history = usePolledResource(({ signal }) => api(
        `${ENGINEERING_API}/materials/${material.id}/tracking-changes${page === 1 ? '' : `?page=${page}`}`, { signal },
    ), { deps: [material.id, page], intervalMs: 0 });
    const rows = history.data?.data;
    return (
        <section className="mes-stack w-full" aria-label="追溯方式变更记录">
            <strong>{material.code} · {material.name}</strong>
            <MasterError error={history.error} onRetry={history.refresh} />
            {history.loading && <p role="status">正在读取变更记录…</p>}
            {rows?.length === 0 && <p className="mes-muted">暂无追溯方式变更记录。</p>}
            <ol className="divide-y divide-slate-200 text-sm">
                {rows?.map((change) => (
                    <li key={change.id} className="space-y-1 py-3">
                        <div className="flex flex-wrap justify-between gap-2">
                            <strong>{change.from_label} → {change.to_label}</strong>
                            <time dateTime={change.performed_at}>{new Date(change.performed_at).toLocaleString('zh-CN')}</time>
                        </div>
                        <p>{change.performer_name ?? '系统或已注销用户'} · {change.source_label}</p>
                        {change.reason
                            ? <p className="whitespace-pre-wrap break-words">{change.reason}</p>
                            : <p className="mes-muted">未填写原因</p>}
                        <p className="mes-muted">{impactSummary(change.impact)}</p>
                    </li>
                ))}
            </ol>
            <Pagination meta={history.data?.meta} onChange={setPage} />
        </section>
    );
}

export function materialFormFields(form, material) {
    const fields = Object.fromEntries(new FormData(form));
    fields.default_intake_mode = fields.default_intake_mode || null;
    fields.material_type_id = fields.material_type_id ? Number(fields.material_type_id) : null;
    if (fields.default_scrap_percentage === '') delete fields.default_scrap_percentage;
    if ('is_active' in fields) fields.is_active = fields.is_active === '1';
    // Older list responses omit master fields. Do not clear unseen values.
    if (material?.material_type_id === undefined && fields.material_type_id === null) delete fields.material_type_id;
    if (material?.id && material.default_intake_mode === undefined && fields.default_intake_mode === null) delete fields.default_intake_mode;
    // Leave ordinary materials and older responses alone unless a previous link is being removed.
    if (fields.is_manufactured || material?.is_manufactured) {
        fields.is_manufactured = Boolean(fields.is_manufactured);
        fields.producing_process_template_id = fields.is_manufactured && fields.producing_process_template_id
            ? Number(fields.producing_process_template_id) : null;
    }
    return fields;
}

export function ManufacturedMaterialFields({ material }) {
    const [manufactured, setManufactured] = useState(Boolean(material?.is_manufactured));
    const [templateId, setTemplateId] = useState(material?.producing_process_template_id ?? '');
    const reference = useEngineeringData(manufactured ? '/materials/reference' : null);
    const templates = reference.data?.process_templates ?? [];
    const missingTemplate = templateId !== '' && !templates.some(({ id }) => Number(id) === Number(templateId));

    return (
        <>
            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" className="size-4 accent-teal-700" name="is_manufactured" checked={manufactured}
                    onChange={(event) => setManufactured(event.target.checked)} />
                自制半成品
            </label>
            {manufactured && <>
                <Select label="对应生产工艺模板" name="producing_process_template_id" value={templateId}
                    onChange={(event) => setTemplateId(event.target.value)}
                    hint={reference.loading ? '正在加载工艺模板…' : !reference.error && !templates.length ? '暂无可选工艺模板，可稍后关联。' : undefined}>
                    <option value="">暂不关联</option>
                    {missingTemplate && <option value={templateId}>保留当前模板（#{templateId}）</option>}
                    {templates.map((template) => (
                        <option key={template.id} value={template.id}>
                            {[template.product_code, template.product_name, template.name,
                                template.latest_released_revision && `已发布 ${template.latest_released_revision}`].filter(Boolean).join(' · ')}
                        </option>
                    ))}
                </Select>
                <p className="mes-muted text-sm">按原 SN 入库和装配的半成品需要选择序列号追溯。</p>
                <MasterError error={reference.error} onRetry={reference.reload} />
            </>}
        </>
    );
}

export function MaterialEditForm({ material, materialTypes = [], knownUnits, onSaved, onCancel, canWrite = true, mutation: sharedMutation }) {
    const ownMutation = useEngineeringMutation();
    const mutation = sharedMutation ?? ownMutation;
    const original = material.tracking_type ?? 'none';
    const [tracking, setTracking] = useState(original);
    const review = useTrackingReview({
        materialId: material.id, tracking: tracking !== original ? tracking : null, error: mutation.error,
    });
    const missingType = material.material_type_id != null
        && !materialTypes.some((type) => String(type.id) === String(material.material_type_id));

    function save(event) {
        event.preventDefault();
        if (!canWrite || review.disabled) return;
        const fields = materialFormFields(event.currentTarget, material);
        if (review.enabled) {
            fields.tracking_reason = String(fields.tracking_reason ?? '').trim();
            fields.confirm_impact = Boolean(fields.confirm_impact);
        }
        const partial = fields.material_type_id === undefined || fields.default_scrap_percentage === undefined || fields.default_intake_mode === undefined;
        if (material.id && partial && fields.code === material.code) delete fields.code;
        mutation.run(async () => {
            const endpoint = `${ENGINEERING_API}/materials`;
            const { data } = material.id
                ? await api(`${endpoint}/${material.id}`, { method: partial ? 'PATCH' : 'PUT', body: fields })
                : await api(endpoint, { method: 'POST', body: fields });
            onSaved?.(data);
        });
    }

    return (
        <form key={material.id} className="mes-form w-full" aria-label={material.id ? '编辑物料' : '新建物料'} onSubmit={save}>
            <MasterError error={mutation.error} />
            <fieldset className="mes-form" disabled={!canWrite || mutation.busy}>
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input label="物料编码" name="code" defaultValue={material.code} maxLength={50} required />
                    <Input label="物料名称" name="name" defaultValue={material.name} maxLength={255} required />
                </div>
                <label className="mes-field">规格说明
                    <textarea className="mes-input" name="description" defaultValue={material.description ?? ''} rows={3} />
                </label>
                <div className="grid gap-3 sm:grid-cols-2">
                    <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue={material.unit_of_measure ?? 'pcs'} units={knownUnits} maxLength={20} />
                    <Select label="物料分类" name="material_type_id" defaultValue={material.material_type_id ?? ''}>
                        <option value="">未分类</option>
                        {missingType && <option value={material.material_type_id}>保留当前分类</option>}
                        {materialTypes.map((type) => <option key={type.id} value={type.id}>{type.code} · {type.name}</option>)}
                    </Select>
                    <Select label="追溯方式" name="tracking_type" defaultValue={original} options={trackingOptions}
                        onChange={(event) => { mutation.clearError(); setTracking(event.target.value); }} />
                    <Select label="默认来料质检" name="default_intake_mode" defaultValue={material.default_intake_mode ?? ''} options={intakeModeOptions} />
                    <Input label="默认损耗率（%）" name="default_scrap_percentage" type="number" min="0" max="100" step="0.01"
                        defaultValue={material.default_scrap_percentage ?? ''} required={material.default_scrap_percentage != null} />
                    <Select label="启用状态" name="is_active" defaultValue={material.is_active ? '1' : '0'}>
                        <option value="1">启用</option>
                        <option value="0">停用</option>
                    </Select>
                </div>
                <ManufacturedMaterialFields material={material} />
                <TrackingReview key={tracking} review={review} />
            </fieldset>
            <p className="mes-muted text-sm">同版本的收货标准优先。按检验计划时，有可用计划则送检，无计划则免检。必检物料缺少计划时暂停上架。</p>
            {canWrite ? <SaveActions busy={mutation.busy} onCancel={onCancel}
                disabled={review.disabled} disabledTitle="请先完成追溯方式变更影响检查" />
                : onCancel && <Button variant="secondary" onClick={onCancel}>关闭</Button>}
        </form>
    );
}

export function MaterialTypesPanel({ canWrite = true }) {
    return <DirectoryPanel canWrite={canWrite} label="物料分类" />;
}

export function UnitAliasesPanel({ canWrite = true, onChanged }) {
    return <DirectoryPanel canWrite={canWrite} isAlias label="单位别名" onChanged={onChanged} />;
}

function DirectoryPanel({ canWrite, isAlias = false, label, onChanged }) {
    const endpoint = isAlias ? `${ENGINEERING_API}/unit-aliases` : `${ENGINEERING_API}/material-types`;
    const unitsId = useId();
    const [page, setPage] = useState(1);
    const [query, setQuery] = useState('');
    const [dialog, setDialog] = useState(null);
    const [notice, setNotice] = useState('');
    const mutation = useEngineeringMutation();
    const params = new URLSearchParams({ page, ...(query && { q: query }) });
    const list = usePolledResource(({ signal }) => api(`${endpoint}?${params}`, { signal }), {
        deps: [endpoint, page, query], intervalMs: 0,
    });
    const rows = list.data?.data ?? [];
    const meta = list.data?.meta;
    const record = dialog?.record;

    function search(event) {
        event.preventDefault();
        const term = event.currentTarget.elements.q.value.trim();
        setNotice('');
        if (term === query && page === 1) list.refresh();
        setPage(1);
        setQuery(term);
    }

    function open(mode, record) {
        setNotice('');
        mutation.clearError();
        setDialog({ mode, record });
    }

    function close() {
        if (!mutation.busy) setDialog(null);
    }

    function write(body) {
        if (!canWrite || record?.read_only) return;
        const deleting = dialog.mode === 'delete';
        mutation.run(async () => {
            if (deleting) await api(`${endpoint}/${record.id}`, { method: 'DELETE' });
            else if (record) await api(`${endpoint}/${record.id}`, { method: 'PUT', body });
            else await api(endpoint, { method: 'POST', body });
            setDialog(null);
            setNotice(deleting ? `已删除${label}。` : `已保存${label}。`);
            onChanged?.();
            if (deleting && page > 1 && rows.length === 1) setPage(page - 1);
            else list.refresh();
        });
    }

    function save(event) {
        event.preventDefault();
        write(Object.fromEntries(new FormData(event.currentTarget)));
    }

    const columns = isAlias ? [
        { key: 'alias', label: '单位别名', sortable: false },
        { key: 'unit', label: '标准单位', sortable: false, render: (row) => <>→ {row.unit}</> },
    ] : [
        { key: 'code', label: '分类编码', sortable: false },
        { key: 'name', label: '分类名称', sortable: false },
    ];
    if (canWrite) columns.push({
        key: 'actions', label: '操作', sortable: false,
        render: (row) => row.read_only ? <span className="mes-muted">共享分类，只读</span> : (
            <div className="mes-button-row">
                <Button variant="secondary" onClick={() => open('edit', row)}>编辑</Button>
                <Button variant="danger" onClick={() => open('delete', row)}>删除</Button>
            </div>
        ),
    });

    return (
        <section className="mes-stack" aria-label={label}>
            <form className="mes-button-row" role="search" aria-label={`搜索${label}`} onSubmit={search}>
                <Input type="search" name="q" aria-label={`搜索${label}`} maxLength={120}
                    placeholder={isAlias ? '别名或标准单位' : '分类编码或名称'} />
                <Button type="submit" variant="secondary">搜索</Button>
                {canWrite && <Button onClick={() => open('create')}>新建{label}</Button>}
            </form>
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <MasterError error={list.error} onRetry={list.refresh} />
            <DataTable columns={columns} label={label} rows={rows} loading={list.loading} searchable={false} />
            <Pagination meta={meta} onChange={setPage} />
            {canWrite && dialog?.mode === 'delete' && (
                <ConfirmDialog open title={`删除${label}`} confirmLabel="确认删除" destructive busy={mutation.busy}
                    onCancel={close} onConfirm={() => write()}>
                    <p>确认删除{label}「{isAlias ? record.alias : record.name}」吗？</p>
                    <MasterError error={mutation.error} />
                </ConfirmDialog>
            )}
            {canWrite && dialog && dialog.mode !== 'delete' && (
                <AnimatedModal open title={`${record ? '编辑' : '新建'}${label}`} onClose={close}>
                    <form className="mes-form" onSubmit={save}>
                        <MasterError error={mutation.error} />
                        <fieldset className="mes-form" disabled={mutation.busy}>
                            {isAlias ? <>
                                <Input label="单位别名" name="alias" defaultValue={record?.alias} maxLength={20} required />
                                <Input label="标准单位" name="unit" list={unitsId} defaultValue={record?.unit} maxLength={20} required />
                                <datalist id={unitsId}>
                                    {meta?.known_units?.map((unit) => <option key={unit} value={unit} />)}
                                </datalist>
                            </> : <>
                                <Input label="分类编码" name="code" defaultValue={record?.code} maxLength={30} required />
                                <Input label="分类名称" name="name" defaultValue={record?.name} maxLength={100} required />
                            </>}
                        </fieldset>
                        <SaveActions busy={mutation.busy} onCancel={close} />
                    </form>
                </AnimatedModal>
            )}
        </section>
    );
}
