import React, { useEffect, useId, useState } from 'react';
import {
    History, Package, Pencil, Plus, Power, RefreshCw, Ruler, ScanBarcode, Shapes, Trash2,
} from 'lucide-react';
import { trackingLabels, trackingOptions } from './tracking.js';
import { useDebouncedSearch } from './useDebouncedSearch.js';
import { api } from '../../lib/api.js';
import { intakeModeOptions } from '../../lib/intakeMode.js';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import BatchBar from '../../components/workbench/BatchBar.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { useKnownUnits } from '../../components/ui/UnitCombobox.jsx';
import {
    ActiveBadge, ENGINEERING_API, EngineeringError, IntakeModeBadge, SaveActions, TrackingBadge,
    useEngineeringData, useEngineeringMutation, useEngineeringPermissions,
} from './MaterialsDrawer.jsx';
import {
    MaterialEditForm, MaterialTypesPanel, TrackingHistory, TrackingReview, UnitAliasesPanel, useTrackingReview,
} from './MaterialMasterTabs.jsx';

const endpoint = `${ENGINEERING_API}/materials`;
const tabs = [
    { value: 'catalog', label: '物料目录', icon: Package },
    { value: 'types', label: '物料分类', icon: Shapes },
    { value: 'aliases', label: '计量单位别名', icon: Ruler },
];
const initialFilters = { q: '', tracking_type: '', default_intake_mode: '', material_type_id: '', is_active: '' };

function CatalogFilters({ filters, onChange, types, disabled }) {
    function change({ target }) {
        onChange({ ...filters, [target.name]: target.value });
    }

    return (
        <fieldset disabled={disabled} role="search" aria-label="筛选物料"
            className="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-[2fr_1fr_1fr_1fr_1fr_auto]">
            <Input label="搜索物料" type="search" name="q" maxLength={120} placeholder="输入物料编码或名称"
                value={filters.q} onChange={change} />
            <Select label="追溯方式" name="tracking_type" value={filters.tracking_type} onChange={change}>
                <option value="">全部</option>
                {trackingOptions.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
            </Select>
            <Select label="默认来料质检" name="default_intake_mode" value={filters.default_intake_mode} onChange={change}>
                <option value="">全部</option>
                {intakeModeOptions.map(({ value, label }) => <option key={value} value={value || 'default'}>{label}</option>)}
            </Select>
            <Select label="物料分类" name="material_type_id" value={filters.material_type_id} onChange={change}>
                <option value="">全部</option>
                <option value="0">未分类</option>
                {types.map((type) => <option key={type.id} value={type.id}>{type.code} · {type.name}</option>)}
            </Select>
            <Select label="启用状态" name="is_active" value={filters.is_active} onChange={change}>
                <option value="">全部</option>
                <option value="1">启用</option>
                <option value="0">停用</option>
            </Select>
            <Button variant="secondary" onClick={() => onChange(initialFilters)}>清空筛选</Button>
        </fieldset>
    );
}

function TrackingDialog({ record, tracking, materialIds, mutation, onClose, onSave }) {
    const review = useTrackingReview({ materialId: record?.id, materialIds, tracking, error: mutation.error });
    const batch = Boolean(materialIds);
    const from = review.data?.from_type ?? record?.tracking_type ?? 'none';

    function submit(event) {
        event.preventDefault();
        if (review.disabled || mutation.busy) return;
        const fields = new FormData(event.currentTarget);
        const reason = String(fields.get(batch ? 'reason' : 'tracking_reason') ?? '').trim();
        const body = { tracking_type: tracking, confirm_impact: fields.has('confirm_impact') };
        if (batch) {
            onSave(() => api(`${endpoint}/batch-tracking`, {
                method: 'POST', body: { ...body, material_ids: materialIds, reason },
            }), (result) => `已将 ${result.updated_count} 种物料设为${trackingLabels[tracking]}。`);
        } else {
            onSave(() => api(`${endpoint}/${record.id}`, {
                method: 'PATCH', body: { ...body, tracking_reason: reason },
            }), () => `物料 ${record.code} 已设为${trackingLabels[tracking]}。`);
        }
    }

    return (
        <AnimatedModal open busy={mutation.busy} title={batch ? '批量修改追溯方式' : '修改追溯方式'} onClose={onClose}>
            <form className="mes-form" onSubmit={submit}>
                <EngineeringError error={mutation.error} title="修改追溯方式失败" />
                <fieldset className="mes-form" disabled={mutation.busy}>
                    <p>{batch ? `已选 ${materialIds.length} 种物料` : `${record.code} · ${record.name}`}</p>
                    <strong>{batch ? '目标追溯方式　' : `${trackingLabels[from] ?? '历史追溯方式'} → `}{trackingLabels[tracking]}</strong>
                    <TrackingReview review={review} batch={batch} />
                </fieldset>
                <SaveActions busy={mutation.busy} onCancel={onClose} label="确认修改" disabled={review.disabled}
                    disabledTitle="请先完成追溯方式变更影响检查" />
            </form>
        </AnimatedModal>
    );
}

function MaterialCatalog({ canWrite, mutation, knownUnits, onUnitUsed }) {
    const [filters, setFilters] = useState(initialFilters);
    const [page, setPage] = useState(1);
    const search = useDebouncedSearch(setPage);
    const [selection, setSelection] = useState([]);
    const [dialog, setDialog] = useState(null);
    const [notice, setNotice] = useState('');
    const types = useEngineeringData('/material-types', { list: true });
    const materialTypes = types.data ?? [];
    const typeNames = new Map(materialTypes.map((type) => [type.id, type.name]));
    const params = new URLSearchParams({ page });
    for (const [key, value] of Object.entries({ ...filters, q: search.query })) {
        if (value.trim()) params.set(key, value.trim());
    }
    const list = usePolledResource(({ signal }) => api(`${endpoint}?${params}`, { signal }), {
        deps: [params.toString()], intervalMs: 0,
    });
    const rows = list.data?.data ?? [];
    const meta = list.data?.meta;
    const selected = rows.filter((row) => selection.includes(row.id)).map((row) => row.id);
    const busy = mutation.busy || list.loading;
    const record = dialog?.record;

    // An update can move the last row off a filtered page.
    useEffect(() => {
        if (meta?.last_page && page > meta.last_page) {
            setPage(meta.last_page);
            setSelection([]);
        }
    }, [page, meta?.last_page]);

    function select(ids) {
        setSelection(ids);
        setNotice('');
        mutation.clearError();
    }

    function browse(nextPage, nextFilters = filters) {
        select([]);
        setPage(nextPage);
        setFilters(nextFilters);
    }

    function open(mode, record, options = {}) {
        mutation.clearError();
        setNotice('');
        setDialog({ mode, record, ...options });
    }

    function close() {
        if (mutation.busy) return;
        mutation.clearError();
        setDialog(null);
    }

    function refresh(message) {
        setNotice(message);
        setDialog(null);
        setSelection([]);
        list.refresh();
    }

    function write(request, message) {
        if (!canWrite) return;
        setNotice('');
        mutation.run(async () => {
            const { data } = await request();
            refresh(message(data));
        });
    }

    // MaterialEditForm normally sends PUT/PATCH. Capture only new submissions to use POST with the same fields.
    function create(event) {
        event.preventDefault();
        event.stopPropagation();
        const body = Object.fromEntries(new FormData(event.target));
        body.is_active = body.is_active === '1';
        body.default_intake_mode = body.default_intake_mode || null;
        if (body.material_type_id) body.material_type_id = Number(body.material_type_id);
        else delete body.material_type_id;
        if (body.default_scrap_percentage === '') delete body.default_scrap_percentage;
        write(() => api(endpoint, { method: 'POST', body }), (saved) => {
            onUnitUsed?.(saved?.unit_of_measure);
            return `已创建 ${saved.code} · ${saved.name}。`;
        });
    }

    function quickTracking(row) {
        const tracking = row.tracking_type === 'serial' ? 'batch' : 'serial';
        open('tracking', row, { tracking });
    }

    function batchTracking(tracking) {
        if (selected.length) open('tracking', null, { tracking, materialIds: selected });
    }

    function toggle(row) {
        write(() => api(`${endpoint}/${row.id}/toggle-active`, { method: 'POST' }),
            (saved) => `已${saved.is_active ? '启用' : '停用'}物料 ${saved.code}。`);
    }

    function remove() {
        write(() => api(`${endpoint}/${record.id}`, { method: 'DELETE' }), () => `已删除物料 ${record.code}。`);
    }

    useWorkbenchCommands([
        canWrite && { id: 'material:create', group: '物料目录', title: '新建物料', icon: Plus, shortcut: 'n',
            disabled: mutation.busy || types.loading, run: () => open('create') },
        { id: 'material:refresh', group: '物料目录', title: '刷新物料目录', icon: RefreshCw, run: () => { select([]); list.refresh(); } },
    ]);

    const rowMenu = canWrite ? (row) => [
        { label: `${row.code} · ${row.name}` },
        { t: '编辑物料', Icon: Pencil, r: '双击', disabled: busy || types.loading, onClick: () => open('edit', row) },
        { t: row.tracking_type === 'serial' ? '改为批次追溯' : '设为 SN 件', Icon: ScanBarcode, disabled: busy, onClick: () => quickTracking(row) },
        { t: '追溯方式变更记录', Icon: History, onClick: () => open('history', row) },
        '-',
        { t: row.is_active ? '停用' : '启用', Icon: Power, disabled: busy, onClick: () => toggle(row) },
        { t: '删除物料', Icon: Trash2, danger: true, disabled: busy, onClick: () => open('delete', row) },
    ] : (row) => [{ t: '追溯方式变更记录', Icon: History, onClick: () => open('history', row) }];

    const columns = [
        { key: 'code', label: '物料编码与名称', sortable: false, render: (row) => (
            <div className="min-w-36 break-words"><strong className="mes-mono">{row.code}</strong><div className="mes-muted">{row.name}</div></div>
        ) },
        { key: 'material_type_id', label: '物料分类', sortable: false, render: (row) => (
            row.material_type_id == null ? '未分类' : typeNames.get(row.material_type_id) ?? `分类 #${row.material_type_id}`
        ) },
        { key: 'unit_of_measure', label: '计量单位', sortable: false },
        { key: 'tracking_type', label: '追溯方式', sortable: false, render: (row) => (
            <div className="mes-button-row">
                <TrackingBadge type={row.tracking_type ?? 'none'} />
                <Button variant="ghost" disabled={busy} aria-label={`查看 ${row.code} 追溯方式变更记录`}
                    onClick={() => open('history', row)}>变更记录</Button>
            </div>
        ) },
        { key: 'default_intake_mode', label: '来料质检', sortable: false, render: (row) => <IntakeModeBadge mode={row.default_intake_mode} /> },
        { key: 'is_active', label: '状态', sortable: false, render: (row) => <ActiveBadge active={row.is_active} /> },
    ];
    if (canWrite) {
        columns.unshift({
            key: 'select', sortable: false,
            label: <input type="checkbox" aria-label="全选本页物料" className="size-4 accent-teal-700"
                ref={(node) => { if (node) node.indeterminate = selected.length > 0 && selected.length < rows.length; }}
                checked={rows.length > 0 && selected.length === rows.length} disabled={busy || !rows.length}
                onChange={(event) => select(event.target.checked ? rows.map((row) => row.id) : [])} />,
            render: (row) => <input type="checkbox" aria-label={`选择物料 ${row.code}`} className="size-4 accent-teal-700"
                disabled={busy} checked={selected.includes(row.id)}
                onChange={(event) => select(event.target.checked ? [...selected, row.id] : selected.filter((id) => id !== row.id))} />,
        });
        columns.push({
            key: 'actions', label: '操作', sortable: false, render: (row) => (
                <div className="mes-button-row min-w-max">
                    <Button variant="secondary" disabled={busy} onClick={() => quickTracking(row)}>
                        {row.tracking_type === 'serial' ? '改为批次' : '设为 SN 件'}
                    </Button>
                    <Button variant="ghost" aria-label={`编辑物料 ${row.code}`} disabled={busy || types.loading}
                        onClick={() => open('edit', row)}>编辑</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => toggle(row)}>{row.is_active ? '停用' : '启用'}</Button>
                    <Button variant="danger" disabled={busy} onClick={() => open('delete', row)}>删除</Button>
                </div>
            ),
        });
    }

    return (
        <div className="mes-form">
            <CatalogFilters filters={{ ...filters, q: search.input }} types={materialTypes} disabled={mutation.busy} onChange={(next) => {
                if (next === initialFilters) search.reset();
                else if (next.q !== search.input) {
                    search.setInput(next.q);
                    select([]);
                    return;
                }
                browse(1, next);
            }} />
            <EngineeringError error={types.error} title="读取物料分类失败" onRetry={types.reload} />
            <EngineeringError error={list.error} title="读取物料目录失败" onRetry={list.refresh} />
            {!dialog && <EngineeringError error={mutation.error} title="物料操作失败" />}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <div className="mes-button-row justify-between">
                <span className="mes-muted text-sm" role="status">{list.loading ? '正在加载物料…' : `共 ${meta?.total ?? rows.length} 种物料`}</span>
                <div className="mes-button-row">
                    <Button variant="secondary" disabled={busy} onClick={() => { select([]); list.refresh(); }}>
                        <RefreshCw size={14} aria-hidden="true" />刷新目录
                    </Button>
                    {canWrite && (
                        <Button disabled={mutation.busy || types.loading} onClick={() => open('create')} title="新建物料（N）">
                            <Plus size={15} aria-hidden="true" />新建物料
                        </Button>
                    )}
                </div>
            </div>
            {canWrite && (
                <BatchBar count={selected.length} label="种物料" ariaLabel="批量修改追溯方式" onClear={busy ? undefined : () => select([])}>
                    <Button disabled={busy} onClick={() => batchTracking('serial')}>批量设为 SN 件</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => batchTracking('batch')}>批量改为批次</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => batchTracking('none')}>批量设为无需追溯</Button>
                    <Button variant="ghost" disabled={busy} onClick={() => select([])}>取消选择</Button>
                </BatchBar>
            )}
            <DataTable label="物料目录" rows={rows} columns={columns} loading={list.loading && !list.data} searchable={false}
                rowMenu={rowMenu} onRowOpen={canWrite ? (row) => open('edit', row) : undefined}
                isRowSelected={canWrite ? (row) => selected.includes(row.id) : undefined}
                emptyTitle="没有符合条件的物料" emptyDescription={canWrite ? '调整筛选条件，或新建一种物料。' : '调整筛选条件后再试。'} />
            <Pagination meta={meta} onChange={(next) => { if (!mutation.busy) browse(next); }} />
            {canWrite && dialog?.mode === 'delete' && (
                <ConfirmDialog open title="删除物料" confirmLabel="确认删除" destructive busy={mutation.busy} onCancel={close} onConfirm={remove}>
                    <p>确认删除物料「{record.code} · {record.name}」吗？</p>
                    <EngineeringError error={mutation.error} title="删除物料失败" />
                </ConfirmDialog>
            )}
            {dialog?.mode === 'history' && (
                <AnimatedModal open title="追溯方式变更记录" onClose={close}>
                    <TrackingHistory material={record} />
                </AnimatedModal>
            )}
            {canWrite && dialog?.mode === 'tracking' && (
                <TrackingDialog {...dialog} mutation={mutation} onClose={close} onSave={write} />
            )}
            {canWrite && (dialog?.mode === 'create' || dialog?.mode === 'edit') && (
                <AnimatedModal open busy={mutation.busy} size="lg" title={record ? '编辑物料' : '新建物料'} onClose={close}>
                    <div onSubmitCapture={record ? undefined : create}>
                        <MaterialEditForm material={record ?? { is_active: true }} materialTypes={materialTypes}
                            knownUnits={knownUnits} mutation={mutation} canWrite={canWrite} onCancel={close}
                            onSaved={(saved) => {
                                onUnitUsed?.(saved?.unit_of_measure);
                                refresh(`已更新 ${saved.code} · ${saved.name}。`);
                            }} />
                    </div>
                </AnimatedModal>
            )}
        </div>
    );
}

export default function MaterialsPage() {
    const permissions = useEngineeringPermissions();
    const mutation = useEngineeringMutation();
    const knownUnits = useKnownUnits({ enabled: permissions.materialRead });
    const id = useId();
    const [tab, setTab] = useState('catalog');

    function selectTab(next) {
        if (mutation.busy || next === tab) return;
        mutation.clearError();
        setTab(next);
    }

    if (!permissions.materialRead) {
        return (
            <Workbench icon={Package} title="物料主数据" subtitle="物料编码、分类、追溯方式与计量单位">
                <AccessDenied title="物料主数据" />
            </Workbench>
        );
    }

    return (
        <Workbench
            icon={Package}
            title="物料主数据"
            subtitle={permissions.materialWrite ? '物料编码、分类、追溯方式与计量单位' : '只读 · 物料编码、分类、追溯方式与计量单位'}
            views={tabs}
            viewsId={id}
            viewsLabel="物料主数据"
            view={tab}
            onViewChange={selectTab}
            live={mutation.busy ? { state: 'busy', label: '正在保存…' } : { state: 'ok', label: '已同步' }}
            bodyClassName="mes-numeric"
        >
            <section className="mes-card">
                {tab === 'catalog' && (
                    <MaterialCatalog
                        canWrite={permissions.materialWrite}
                        mutation={mutation}
                        knownUnits={knownUnits.units}
                        onUnitUsed={knownUnits.remember}
                    />
                )}
                {tab === 'types' && <MaterialTypesPanel canWrite={permissions.materialWrite} />}
                {tab === 'aliases' && <UnitAliasesPanel canWrite={permissions.materialWrite} onChanged={knownUnits.reload} />}
            </section>
        </Workbench>
    );
}
