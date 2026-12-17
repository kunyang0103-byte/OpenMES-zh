import React, { useId, useState } from 'react';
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
import { ENGINEERING_API, SaveActions, useEngineeringMutation } from './MaterialsDrawer.jsx';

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

export function MaterialEditForm({ material, materialTypes = [], onSaved, onCancel, canWrite = true, mutation: sharedMutation }) {
    const ownMutation = useEngineeringMutation();
    const mutation = sharedMutation ?? ownMutation;
    const missingType = material.material_type_id != null
        && !materialTypes.some((type) => String(type.id) === String(material.material_type_id));

    function save(event) {
        event.preventDefault();
        if (!canWrite) return;
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        fields.is_active = fields.is_active === '1';
        fields.material_type_id = fields.material_type_id ? Number(fields.material_type_id) : null;
        fields.default_intake_mode = fields.default_intake_mode || null;
        // Older list responses omit master fields. Do not clear unseen values.
        if (material.material_type_id === undefined && fields.material_type_id === null) delete fields.material_type_id;
        if (material.default_intake_mode === undefined && fields.default_intake_mode === null) delete fields.default_intake_mode;
        if (fields.default_scrap_percentage === '') delete fields.default_scrap_percentage;
        const partial = fields.material_type_id === undefined || fields.default_scrap_percentage === undefined || fields.default_intake_mode === undefined;
        if (partial && fields.code === material.code) delete fields.code;
        mutation.run(async () => {
            const { data } = await api(`${ENGINEERING_API}/materials/${material.id}`, { method: partial ? 'PATCH' : 'PUT', body: fields });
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
                    <Input label="计量单位" name="unit_of_measure" defaultValue={material.unit_of_measure ?? 'pcs'} maxLength={20} />
                    <Select label="物料分类" name="material_type_id" defaultValue={material.material_type_id ?? ''}>
                        <option value="">未分类</option>
                        {missingType && <option value={material.material_type_id}>保留当前分类</option>}
                        {materialTypes.map((type) => <option key={type.id} value={type.id}>{type.code} · {type.name}</option>)}
                    </Select>
                    <Select label="追溯方式" name="tracking_type" defaultValue={material.tracking_type ?? 'none'} options={trackingOptions} />
                    <Select label="默认来料质检" name="default_intake_mode" defaultValue={material.default_intake_mode ?? ''} options={intakeModeOptions} />
                    <Input label="默认损耗率（%）" name="default_scrap_percentage" type="number" min="0" max="100" step="0.01"
                        defaultValue={material.default_scrap_percentage ?? ''} required={material.default_scrap_percentage != null} />
                    <Select label="启用状态" name="is_active" defaultValue={material.is_active ? '1' : '0'}>
                        <option value="1">启用</option>
                        <option value="0">停用</option>
                    </Select>
                </div>
            </fieldset>
            <p className="mes-muted text-sm">同版本的收货标准优先。按检验计划时，有可用计划则送检，无计划则免检。必检物料缺少计划时暂停上架。</p>
            {canWrite ? <SaveActions busy={mutation.busy} onCancel={onCancel} />
                : onCancel && <Button variant="secondary" onClick={onCancel}>关闭</Button>}
        </form>
    );
}

export function MaterialTypesPanel({ canWrite = true }) {
    return <DirectoryPanel canWrite={canWrite} label="物料分类" />;
}

export function UnitAliasesPanel({ canWrite = true }) {
    return <DirectoryPanel canWrite={canWrite} isAlias label="单位别名" />;
}

function DirectoryPanel({ canWrite, isAlias = false, label }) {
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
