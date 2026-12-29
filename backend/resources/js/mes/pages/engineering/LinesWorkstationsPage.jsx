import React, { useId, useState } from 'react';
import {
    Boxes, Cpu, Factory, Monitor, Pencil, Plus, Power, RefreshCw, Trash2,
} from 'lucide-react';
import { api } from '../../lib/api.js';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import ContextMenu, { useContextMenu } from '../../components/workbench/ContextMenu.jsx';
import Workbench, { WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import {
    ActiveBadge, CodeNameFields, ENGINEERING_API, EngineeringError, SaveActions,
    useEngineeringData, useEngineeringMutation, useEngineeringPermissions,
} from './MaterialsDrawer.jsx';

const tabs = [
    { value: 'lines', label: '产线与工位', icon: Factory },
    { value: 'capabilities', label: '工位能力字典', icon: Cpu },
];
const titles = {
    line: ['新建产线', '编辑产线'],
    station: ['新建工位', '编辑工位'],
    capability: ['新建能力', '编辑能力'],
    products: ['适用产品型号', '适用产品型号'],
};

function sameIds(left, right) {
    return left.length === right.length && left.every((id) => right.includes(id));
}

function MultiChoice({ label, options, values, onChange, empty }) {
    return (
        <fieldset className="min-w-0 rounded-lg border border-slate-200 p-3">
            <legend className="px-1 text-sm font-semibold">{label}</legend>
            {options.length ? <div className="grid grid-cols-1 content-start auto-rows-max max-h-48 gap-1 overflow-auto">
                {options.map(({ id, name, code, is_active }) => (
                    <label key={id} className="flex min-h-10 items-center gap-2 rounded-md px-2 text-sm hover:bg-slate-50">
                        <input type="checkbox" checked={values.includes(id)}
                            onChange={(event) => onChange(event.target.checked ? [...values, id] : values.filter((value) => value !== id))} />
                        <span>{code ? `${code} · ${name}` : name}{is_active === false && '（已停用）'}</span>
                    </label>
                ))}
            </div> : <p className="mes-muted text-sm">{empty}</p>}
        </fieldset>
    );
}

function LineProductsForm({ line, mutation, onSave, onCancel }) {
    const products = useEngineeringData('/products', { list: true });
    const [selected, setSelected] = useState(line.product_type_ids ?? []);
    const options = (products.data ?? []).filter((product) => product.is_active || selected.includes(product.id));
    const unavailable = options.some((product) => !product.is_active && selected.includes(product.id));

    function submit(event) {
        event.preventDefault();
        if (products.data && !unavailable) onSave({ product_type_ids: selected });
    }

    return (
        <form className="mes-form" onSubmit={submit}>
            <p className="mes-muted">{line.code} · {line.name}</p>
            <EngineeringError error={mutation.error} title="同步适用产品型号" />
            <EngineeringError error={products.error} title="读取可用产品" onRetry={products.reload} />
            {products.loading && <p role="status" className="mes-muted">正在加载产品型号…</p>}
            {products.data && <fieldset disabled={mutation.busy}>
                <MultiChoice label="适用产品型号" options={options} values={selected} onChange={setSelected} empty="暂无启用产品" />
            </fieldset>}
            {unavailable && <p className="mes-muted text-sm">已停用的型号需要取消勾选后才能同步。</p>}
            <SaveActions busy={mutation.busy} onCancel={onCancel} label="保存适用型号"
                disabled={!products.data || unavailable || sameIds(selected, line.product_type_ids ?? [])} />
        </form>
    );
}

function WorkstationForm({ station, line, capabilities, crafts, canAssignCrafts, mutation, onSave, onCancel }) {
    const [primary, setPrimary] = useState(station?.workstation_type_id ?? null);
    const [additional, setAdditional] = useState(station?.execution_capability_ids ?? []);
    const [bindings, setBindings] = useState(station?.craft_bindings ?? []);
    const directory = capabilities.data ?? [];
    const currentPrimary = station?.workstation_type_id;
    const changedAdditional = !sameIds(additional, station?.execution_capability_ids ?? []);
    const inactiveAdditional = changedAdditional && additional.some((id) => directory.find((entry) => entry.id === id)?.is_active === false);

    function submit(event) {
        event.preventDefault();
        if (inactiveAdditional) return;
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        const body = { code: fields.code, name: fields.name, workstation_type_id: primary, execution_capacity: Number(fields.execution_capacity) };
        if (!station || changedAdditional) body.execution_capability_ids = additional;
        if (canAssignCrafts && station) {
            const changedBindings = bindings.filter((binding, index) => !sameIds(binding.craft_ids, station.craft_bindings[index].craft_ids));
            if (changedBindings.length) {
                body.craft_bindings = changedBindings.map(({ qualification_id, craft_ids }) => ({ qualification_id, craft_ids }));
            }
        }
        onSave(body);
    }

    return (
        <form className="mes-form" onSubmit={submit}>
            <p className="mes-muted">{line.code} · {line.name}</p>
            <EngineeringError error={mutation.error} title="保存工位" />
            <EngineeringError error={capabilities.error} title="读取工位能力字典" onRetry={capabilities.reload} />
            {capabilities.loading && !capabilities.data && <p className="mes-muted" role="status">正在加载工位能力…</p>}
            <fieldset disabled={mutation.busy} className="mes-form">
                <CodeNameFields record={station} />
                <Select label="主工位类型" value={primary ?? ''} disabled={!capabilities.data}
                    onChange={(event) => {
                        const id = event.target.value ? Number(event.target.value) : null;
                        setPrimary(id);
                        setAdditional((current) => current.filter((value) => value !== id));
                    }}
                    options={[
                        { value: '', label: '未指定' },
                        ...directory.filter(({ id, is_active }) => is_active || id === currentPrimary).map(({ id, code, name, is_active }) => ({
                            value: id, label: `${code} · ${name}${is_active ? '' : '（已停用）'}`,
                        })),
                    ]} />
                {capabilities.data && <MultiChoice label="附加设备能力" values={additional} onChange={setAdditional}
                    options={directory.filter(({ id, is_active }) => id !== primary && (is_active || additional.includes(id)))}
                    empty="暂无可选能力，可在工位能力字典中创建。" />}
                {inactiveAdditional && <p className="mes-muted text-sm">更新附加能力时，请取消勾选已停用的能力。</p>}
                <Input label="并发容量" name="execution_capacity" type="number" min="1" max="1000" step="1"
                    defaultValue={station?.execution_capacity ?? 1} required
                    hint="同一工位允许同时在制的整机台数，默认 1 台。需要并行作业时，可在系统设置中增绑终端。" />
                {canAssignCrafts && bindings.length > 0 && (
                    <details className="rounded-lg border border-slate-200 p-3">
                        <summary className="cursor-pointer text-sm font-medium text-slate-700">
                            {`兼容历史工位授权记录（共 ${bindings.length} 条，新人员工种请统一在「系统设置 → 车间工人与工牌」维护）`}
                        </summary>
                        <div className="mt-3 grid gap-3">
                            <EngineeringError error={crafts.error} title="读取工种目录" onRetry={crafts.reload} />
                            {crafts.data && bindings.map((binding) => (
                                <MultiChoice key={binding.qualification_id} label={`操作员工种 · ${binding.user_name ? binding.user_name + ' · ' : ''}授权记录 #${binding.qualification_id}`}
                                    values={binding.craft_ids} options={crafts.data} empty="暂无作业工种"
                                    onChange={(values) => setBindings((previous) => previous.map((entry) => entry.qualification_id === binding.qualification_id
                                        ? { ...entry, craft_ids: values } : entry))} />
                            ))}
                        </div>
                    </details>
                )}
            </fieldset>
            <SaveActions busy={mutation.busy} onCancel={onCancel} disabled={inactiveAdditional} />
        </form>
    );
}

function warehouseStatusSuffix(item) {
    if (item?.deleted_at) return '（已删除）';
    if (item?.is_active === false) return '（已停用）';
    return '';
}

function LineForm({ line, warehouses, mutation, onSave, onCancel }) {
    const initialWarehouseId = line?.warehouse_id ? String(line.warehouse_id) : '';
    const [warehouseId, setWarehouseId] = useState(initialWarehouseId);
    const list = warehouses.data ?? [];
    const current = line?.warehouse && !list.some((item) => item.id === line.warehouse.id) ? [line.warehouse] : [];
    const options = [
        { value: '', label: '不限仓库（全厂原料仓共享）' },
        ...[...current, ...list].map((item) => ({
            value: String(item.id),
            label: `${item.code} · ${item.name}${warehouseStatusSuffix(item)}`,
        })),
    ];

    return (
        <form className="mes-form" onSubmit={(event) => {
            event.preventDefault();
            const fields = Object.fromEntries(new FormData(event.currentTarget));
            const payload = {
                code: fields.code,
                name: fields.name,
                description: fields.description,
            };
            if (!line || warehouseId !== initialWarehouseId) {
                payload.warehouse_id = warehouseId ? Number(warehouseId) : null;
            }
            onSave(payload);
        }}>
            <EngineeringError error={mutation.error} title="保存产线" />
            {warehouses.loading && <p className="mes-muted" role="status">正在加载可用仓库…</p>}
            <EngineeringError error={warehouses.error} title="读取可用仓库" onRetry={warehouses.reload} />
            <fieldset disabled={mutation.busy} className="mes-form">
                <CodeNameFields record={line} />
                <Input label="说明" name="description" defaultValue={line?.description} />
                <Select label="默认参考原料仓（可选）" disabled={warehouses.loading} value={warehouseId}
                    onChange={(event) => setWarehouseId(event.target.value)}
                    hint="设置后发料单会优先推荐该仓批次，仍允许从其他启用原料仓跨仓发料。"
                    options={options} />
            </fieldset>
            <SaveActions busy={mutation.busy} onCancel={onCancel} />
        </form>
    );
}

function DirectoryForm({ editor, mutation, onSave, onCancel }) {
    return (
        <form className="mes-form" onSubmit={(event) => {
            event.preventDefault();
            onSave(Object.fromEntries(new FormData(event.currentTarget)));
        }}>
            <EngineeringError error={mutation.error} title="保存失败" />
            <fieldset disabled={mutation.busy} className="mes-form">
                <CodeNameFields record={editor.row} />
                <Input label="说明" name="description" defaultValue={editor.row?.description} />
            </fieldset>
            <SaveActions busy={mutation.busy} onCancel={onCancel} />
        </form>
    );
}

export function LinesWorkstationsPage() {
    const permissions = useEngineeringPermissions();
    const lines = useEngineeringData(permissions.read ? '/lines' : null, { list: true });
    const warehouses = useEngineeringData(permissions.read ? '/warehouses' : null);
    const capabilities = useEngineeringData(permissions.capabilityRead ? '/capabilities' : null, { list: true });
    const crafts = useEngineeringData(permissions.read ? '/crafts' : null);
    const mutation = useEngineeringMutation();
    const tabId = useId();
    const [selectedTab, setTab] = useState('lines');
    const tab = permissions.read ? selectedTab : 'capabilities';
    const [query, setQuery] = useState('');
    const [selectedId, setSelectedId] = useState(null);
    const [editor, setEditor] = useState(null);
    const [removal, setRemoval] = useState(null);
    const menu = useContextMenu();
    const removalLabel = removal?.station ? '删除工位' : '删除产线';

    const term = query.trim().toLowerCase();
    const visibleLines = (lines.data ?? []).filter((line) => [line.code, line.name].some((value) => value.toLowerCase().includes(term)));
    const selected = visibleLines.find(({ id }) => id === selectedId) ?? visibleLines[0];
    const linePath = selected ? `/lines/${selected.id}` : null;
    const busy = mutation.busy || Boolean(lines.loading && lines.data) || Boolean(capabilities.loading && capabilities.data);
    const configureTitle = !permissions.configure ? '需要工程配置或生产管理权限' : undefined;
    const capabilityTitle = !permissions.capabilityWrite ? '需要工程配置或组织架构管理权限' : undefined;

    function openEditor(kind, row) {
        mutation.clearError();
        setEditor({ kind, row, line: selected });
    }

    function closeEditor() {
        if (mutation.busy) return;
        mutation.clearError();
        setEditor(null);
    }

    function write(path, method, body, after) {
        mutation.run(async () => {
            const { data } = await api(`${ENGINEERING_API}${path}`, { method, body });
            after(data);
        });
    }

    function save(fields) {
        const { kind, row, line } = editor;
        const paths = {
            line: row ? `/lines/${row.id}` : '/lines',
            station: row ? `/workstations/${row.id}` : `/lines/${line?.id}/workstations`,
            capability: row ? `/capabilities/${row.id}` : '/capabilities',
            products: `/lines/${line?.id}/product-types`,
        };
        write(paths[kind], row ? 'PATCH' : 'POST', fields, (data) => {
            setEditor(null);
            if (kind === 'line' && !row) {
                setSelectedId(data.id);
                setQuery('');
            }
            if (kind === 'capability') capabilities.reload();
            if (permissions.read && (kind !== 'capability' || row)) lines.reload();
        });
    }

    function capabilityName(station, id) {
        return capabilities.data?.find((entry) => entry.id === id)?.name
            ?? station.capabilities?.find((entry) => entry.id === id)?.name ?? `#${id}`;
    }

    function selectTab(next) {
        if (busy) return;
        mutation.clearError();
        setTab(next);
    }

    function selectLine(line) {
        mutation.clearError();
        setSelectedId(line.id);
    }

    function toggleStation(station) {
        write(`/workstations/${station.id}/toggle-active`, 'POST', undefined, lines.reload);
    }

    function removeStation(station) {
        mutation.clearError();
        setRemoval({ station: true, row: station });
    }

    function toggleCapability(capability) {
        write(`/capabilities/${capability.id}/toggle-active`, 'POST', undefined, refresh);
    }

    function refresh() {
        if (permissions.read) lines.reload();
        capabilities.reload();
    }

    useWorkbenchCommands([
        permissions.read && tab === 'lines' && permissions.configure && {
            id: 'line:create', group: '产线与工位', title: '新建产线', icon: Plus, shortcut: 'n', disabled: busy, run: () => openEditor('line'),
        },
        permissions.read && tab === 'lines' && permissions.configure && selected && {
            id: 'line:station', group: '产线与工位', title: `在 ${selected.code} 新建工位`, icon: Monitor, shortcut: 'w',
            disabled: busy || !selected.is_active, run: () => openEditor('station'),
        },
        permissions.read && tab === 'lines' && permissions.configure && selected && {
            id: 'line:products', group: '产线与工位', title: `维护 ${selected.code} 适用型号`, icon: Boxes,
            disabled: busy, run: () => openEditor('products'),
        },
        tab === 'capabilities' && permissions.capabilityWrite && {
            id: 'capability:create', group: '工位能力字典', title: '新建能力', icon: Plus, shortcut: 'n', disabled: busy, run: () => openEditor('capability'),
        },
        permissions.capabilityRead && { id: 'line:refresh', group: '产线与工位', title: permissions.read ? '刷新产线与能力字典' : '刷新工位能力字典',
            icon: RefreshCw, shortcut: 'r', run: refresh },
    ]);

    function lineMenu(line) {
        return [
            { label: `${line.code} · ${line.name}` },
            { t: '编辑产线', Icon: Pencil, disabled: !permissions.configure || busy, title: configureTitle, onClick: () => openEditor('line', line) },
            { t: '维护适用型号', Icon: Boxes, disabled: !permissions.configure || busy, title: configureTitle, onClick: () => {
                mutation.clearError();
                setEditor({ kind: 'products', line });
            } },
            { t: line.is_active ? '停用产线' : '启用产线', Icon: Power, disabled: !permissions.configure || busy, title: configureTitle,
                onClick: () => write(`/lines/${line.id}/toggle-active`, 'POST', undefined, lines.reload) },
            '-',
            { t: '删除产线', Icon: Trash2, danger: true, disabled: !permissions.production || busy,
                title: !permissions.production ? '需要生产管理权限' : undefined,
                onClick: () => { mutation.clearError(); setRemoval({ row: line }); } },
        ];
    }

    const stationMenu = (station) => [
        { label: `${station.code} · ${station.name}` },
        { t: '编辑工位', Icon: Pencil, r: '双击', disabled: !permissions.configure || busy, title: configureTitle, onClick: () => openEditor('station', station) },
        { t: station.is_active ? '停用工位' : '启用工位', Icon: Power, disabled: !permissions.configure || busy, title: configureTitle, onClick: () => toggleStation(station) },
        '-',
        { t: '删除工位', Icon: Trash2, danger: true, disabled: !permissions.production || busy,
            title: !permissions.production ? '需要生产管理权限' : undefined, onClick: () => removeStation(station) },
    ];

    const capabilityMenu = (capability) => {
        const system = capability.scope === 'system';
        const blocked = !permissions.capabilityWrite || system || busy;
        const title = system ? '系统预置能力为只读' : capabilityTitle;
        return [
            { label: `${capability.code} · ${capability.name}` },
            { t: '编辑能力', Icon: Pencil, r: '双击', disabled: blocked, title, onClick: () => openEditor('capability', capability) },
            { t: capability.is_active ? '停用能力' : '启用能力', Icon: Power, disabled: blocked, title, onClick: () => toggleCapability(capability) },
        ];
    };

    const stationColumns = [
        { key: 'code', label: '工位编码' },
        { key: 'name', label: '工位名称' },
        { key: 'workstation_type_id', label: '主工位类型', value: (station) => (
            station.workstation_type_id ? capabilityName(station, station.workstation_type_id) : null
        ) },
        { key: 'execution_capability_ids', label: '附加设备能力', sortable: false, render: (station) => {
            const ids = (station.execution_capability_ids ?? []).filter((id) => id !== station.workstation_type_id);
            return ids.length ? <div className="flex flex-wrap gap-1">{ids.map((id) => (
                <Badge key={id} tone="teal">{capabilityName(station, id)}</Badge>
            ))}</div> : '—';
        } },
        { key: 'execution_capacity', label: '并发容量', numeric: true },
        { key: 'crafts', label: '操作员工种', sortable: false, render: (station) => {
            const ids = [...new Set((station.craft_bindings ?? []).flatMap(({ craft_ids }) => craft_ids))];
            return ids.length ? <div className="flex flex-wrap gap-1">{ids.map((id) => (
                <Badge key={id}>{crafts.data?.find((craft) => craft.id === id)?.name ?? `#${id}`}</Badge>
            ))}</div> : '—';
        } },
        { key: 'terminal_paired', label: '工位终端', render: (station) => (
            <Badge tone={station.terminal_paired ? 'ok' : 'neutral'}>{station.terminal_paired ? `已配对 ${station.terminal_count ?? station.terminal?.count ?? 1} 台` : '未配对'}</Badge>
        ) },
        { key: 'is_active', label: '状态', render: (station) => <ActiveBadge active={station.is_active} /> },
        { key: 'actions', label: '操作', sortable: false, render: (station) => (
            <div className="mes-button-row">
                <Button variant="ghost" disabled={!permissions.configure || busy}
                    title={configureTitle} onClick={() => openEditor('station', station)}>编辑工位</Button>
                <Button variant="ghost" disabled={!permissions.configure || busy} title={configureTitle}
                    onClick={() => toggleStation(station)}>
                    {station.is_active ? '停用工位' : '启用工位'}
                </Button>
                <Button variant="danger" disabled={!permissions.production || busy}
                    title={!permissions.production ? '需要生产管理权限' : busy ? '正在处理，请稍候' : undefined}
                    onClick={() => removeStation(station)}>删除工位</Button>
            </div>
        ) },
    ];

    const capabilityColumns = [
        { key: 'code', label: '能力编码' },
        { key: 'name', label: '能力名称' },
        { key: 'description', label: '说明' },
        { key: 'scope', label: '范围', value: (row) => row.scope === 'system' ? '系统预置' : '本组织', render: (capability) => <Badge>{capability.scope === 'system' ? '系统预置' : '本组织'}</Badge> },
        { key: 'is_active', label: '状态', value: (row) => row.is_active ? '启用' : '停用', render: (capability) => <ActiveBadge active={capability.is_active} /> },
        { key: 'actions', label: '操作', sortable: false, render: (capability) => {
            const system = capability.scope === 'system';
            const blocked = !permissions.capabilityWrite || system || busy;
            const title = system ? '系统预置能力为只读' : capabilityTitle;
            return <div className="mes-button-row">
                <Button variant="ghost" title={title} disabled={blocked} onClick={() => openEditor('capability', capability)}>编辑能力</Button>
                <Button variant="ghost" title={title} disabled={blocked}
                    onClick={() => toggleCapability(capability)}>{capability.is_active ? '停用能力' : '启用能力'}</Button>
            </div>;
        } },
    ];

    const lineRows = lines.data ?? [];
    const stations = selected?.workstations ?? [];
    const pairedStations = stations.filter((station) => station.terminal_paired).length;
    const activeStations = stations.filter((station) => station.is_active).length;
    const totalCapacity = stations.reduce((sum, station) => sum + (Number(station.execution_capacity) || 0), 0);
    const capabilityRows = capabilities.data ?? [];
    const loadError = lines.error || capabilities.error;
    const live = mutation.busy
        ? { state: 'busy', label: '正在保存…' }
        : busy || lines.loading || capabilities.loading ? { state: 'busy', label: '正在同步…' }
            : loadError ? { state: 'error', label: '读取失败' } : { state: 'ok', label: '已同步' };

    const overlays = <>
        <AnimatedDrawer busy={mutation.busy} open={Boolean(editor)} title={editor && titles[editor.kind][editor.row ? 1 : 0]} onClose={closeEditor}>
            {editor?.kind === 'station' && <WorkstationForm station={editor.row} line={editor.line} capabilities={capabilities}
                crafts={crafts} canAssignCrafts={permissions.supervise} mutation={mutation} onSave={save} onCancel={closeEditor} />}
            {editor?.kind === 'products' && <LineProductsForm line={editor.line} mutation={mutation} onSave={save} onCancel={closeEditor} />}
            {editor?.kind === 'line' && <LineForm key={editor.row?.id ?? 'new'} line={editor.row} warehouses={warehouses} mutation={mutation} onSave={save} onCancel={closeEditor} />}
            {editor?.kind === 'capability' && <DirectoryForm editor={editor}
                mutation={mutation} onSave={save} onCancel={closeEditor} />}
        </AnimatedDrawer>
        <ConfirmDialog open={Boolean(removal)} title={removalLabel} confirmLabel="删除" busy={mutation.busy} destructive
            onCancel={() => { mutation.clearError(); setRemoval(null); }}
            onConfirm={() => write(`/${removal.station ? 'workstations' : 'lines'}/${removal.row.id}`, 'DELETE', undefined, () => {
                setRemoval(null);
                lines.reload();
            })}>
            <p>确定{removalLabel} {removal?.row.code} · {removal?.row.name} 吗？</p>
            <EngineeringError error={mutation.error} title={removalLabel} />
        </ConfirmDialog>
        <ContextMenu {...menu.props} />
    </>;

    if (!permissions.capabilityRead) {
        return (
            <Workbench icon={Factory} tone="sky" title="产线与工位" subtitle="产线、工位终端与设备能力" layout="narrow">
                <AccessDenied title="产线与工位" />
                {overlays}
            </Workbench>
        );
    }

    return (
        <Workbench
            icon={Factory}
            tone="sky"
            title="产线与工位"
            subtitle={!permissions.read ? '维护工位类型与设备能力' : lines.data
                ? `${lineRows.length} 条产线 · ${lineRows.reduce((sum, line) => sum + (line.workstations?.length ?? 0), 0)} 个工位 · ${capabilityRows.length} 项能力`
                : '每个物理工位默认绑定 1 台固定 PC 终端'}
            views={permissions.read ? tabs : tabs.filter(({ value }) => value === 'capabilities')}
            view={tab}
            onViewChange={selectTab}
            viewsId={tabId}
            viewsLabel="产线配置范围"
            live={live}
            banners={!editor && !removal && mutation.error ? <EngineeringError error={mutation.error} title="产线配置操作失败" /> : null}
            layout={tab === 'lines' ? 'flush' : 'default'}
            bodyClassName="mes-numeric"
        >
            {tab === 'lines' && <div className="ws-split">
                <aside className="ws-rail" aria-label="产线目录">
                    <div className="ws-rail-h">
                        <div className="flex items-center justify-between gap-2">
                            <h2>产线列表</h2>
                            <Button title={configureTitle ?? '新建产线（N）'} disabled={!permissions.configure || busy}
                                onClick={() => openEditor('line')}><Plus size={14} aria-hidden="true" />新建产线</Button>
                        </div>
                        <p>产线划定作业范围，工序按设备能力匹配工位，操作员按工种和有效证书上岗。</p>
                    </div>
                    <div className="grid gap-2 px-3 pb-2">
                        <Input type="search" aria-label="搜索产线" placeholder="搜索产线编码或名称" value={query}
                            onChange={(event) => setQuery(event.target.value)} />
                        <EngineeringError error={lines.error} title="读取产线列表" onRetry={lines.reload} />
                        {lines.loading && <p className="mes-muted text-xs" role="status">正在加载产线…</p>}
                        {lines.data && !visibleLines.length && <EmptyState title="暂无匹配产线"
                            description={term ? '换个关键词后再试。' : '点击「新建产线」开始配置。'} />}
                    </div>
                    <ul aria-label="产线列表" className="ws-rail-list grid content-start auto-rows-max gap-0.5">
                        {visibleLines.map((line) => (
                            <li key={line.id}>
                                <button type="button" aria-current={selected?.id === line.id ? 'true' : undefined}
                                    disabled={mutation.busy}
                                    className="ws-rail-item"
                                    onClick={() => selectLine(line)}
                                    onContextMenu={(event) => { selectLine(line); menu.open(event, lineMenu(line)); }}
                                    onKeyDown={menu.keyboard(lineMenu(line))}>
                                    <span className="nm"><strong className="block truncate">{line.name}</strong>
                                        <small className="mes-muted mes-mono block truncate">{line.code} · {line.workstations?.length ?? 0} 工位</small></span>
                                    <ActiveBadge active={line.is_active} className="shrink-0" />
                                </button>
                            </li>
                        ))}
                    </ul>
                </aside>
                <div className="ws-body">
                    {selected ? <>
                        <Card title={selected.name} actions={<ActiveBadge active={selected.is_active} />}>
                            <p className="mes-muted mes-mono">{selected.code}</p>
                            {selected.description && <p className="mt-1 break-words">{selected.description}</p>}
                            <div className="mt-3 flex flex-wrap items-center gap-2 text-sm">
                                <strong>默认参考原料仓</strong>
                                {selected.warehouse ? <>
                                    <Badge tone={selected.warehouse.deleted_at || selected.warehouse.is_active === false ? 'neutral' : 'teal'}>
                                        {selected.warehouse.code} · {selected.warehouse.name}{warehouseStatusSuffix(selected.warehouse)}
                                    </Badge>
                                    <span className="mes-muted">优先推荐该仓，不限制跨仓发料</span>
                                </> : <span className="mes-muted">不限仓库（全厂原料仓共享）</span>}
                            </div>
                            <div className="mes-button-row mt-3">
                                <Button variant="secondary" title={configureTitle} disabled={!permissions.configure || busy}
                                    onClick={() => openEditor('line', selected)}><Pencil size={14} aria-hidden="true" />编辑产线</Button>
                                <Button variant="secondary" title={configureTitle} disabled={!permissions.configure || busy}
                                    onClick={() => write(`${linePath}/toggle-active`, 'POST', undefined, lines.reload)}>
                                    {selected.is_active ? '停用产线' : '启用产线'}
                                </Button>
                                <Button variant="danger" title={!permissions.production ? '需要生产管理权限' : undefined}
                                    disabled={!permissions.production || busy}
                                    onClick={() => { mutation.clearError(); setRemoval({ row: selected }); }}>删除产线</Button>
                            </div>
                            <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-200 pt-3">
                                <strong className="text-sm">适用产品型号</strong>
                                {selected.product_types?.length ? selected.product_types.map(({ id, code, name, is_active }) => (
                                    <Badge key={id} tone={is_active ? 'teal' : 'neutral'}>{code} · {name}</Badge>
                                )) : <span className="mes-muted text-sm">尚未关联</span>}
                                <Button variant="ghost" title={configureTitle} disabled={!permissions.configure || busy}
                                    onClick={() => openEditor('products')}>维护适用型号</Button>
                            </div>
                        </Card>
                        <div className="ws-stat-grid">
                            <WorkbenchStat label="工位" value={stations.length} hint={`启用 ${activeStations}`} tone="brand" />
                            <WorkbenchStat label="已配对终端" value={pairedStations} hint={`未配对 ${stations.length - pairedStations}`}
                                tone={stations.length && pairedStations < stations.length ? 'warning' : 'ok'} />
                            <WorkbenchStat label="并发容量合计" value={totalCapacity} hint="同时在制整机台数" tone="info" />
                            <WorkbenchStat label="适用产品型号" value={selected.product_types?.length ?? 0}
                                hint={selected.product_types?.length ? '可投产型号' : '尚未关联'} tone={selected.product_types?.length ? 'ok' : 'warning'} />
                        </div>
                        <Card title="工位" actions={
                            <Button title={configureTitle ?? (!selected.is_active ? '请先启用产线' : '新建工位（W）')}
                                disabled={!permissions.configure || !selected.is_active || busy}
                                onClick={() => openEditor('station')}><Plus size={14} aria-hidden="true" />新建工位</Button>
                        }>
                            <EngineeringError error={crafts.error} title="读取作业工种" onRetry={crafts.reload} />
                            <DataTable label="工位清单" columns={stationColumns} rows={stations} searchable={false}
                                rowMenu={stationMenu}
                                onRowOpen={permissions.configure ? (station) => { if (!busy) openEditor('station', station); } : undefined}
                                emptyTitle="该产线还没有工位"
                                emptyDescription={permissions.configure
                                    ? (selected.is_active ? '点击「新建工位」添加物理工位，每个工位默认绑定 1 台固定 PC 终端。' : '请先启用产线，再新建工位。')
                                    : '需要工程配置或生产管理权限才能新建工位。'} />
                        </Card>
                    </> : <Card><EmptyState title="请选择产线" description="新建产线或从列表选择产线后，可维护工位和适用产品型号。" /></Card>}
                </div>
            </div>}
            {tab === 'capabilities' && (
                <Card title="工位能力字典" actions={
                    <Button title={capabilityTitle ?? '新建能力（N）'} disabled={!permissions.capabilityWrite || busy}
                        onClick={() => openEditor('capability')}><Plus size={14} aria-hidden="true" />新建能力</Button>
                }>
                    <p className="mes-muted">主工位类型和附加设备能力都可用于匹配工序。人员工种和证书请在「车间工人与工牌」中维护。</p>
                    <EngineeringError error={capabilities.error} title="读取工位能力字典" onRetry={capabilities.reload} />
                    <DataTable label="工位能力字典" columns={capabilityColumns} rows={capabilityRows}
                        loading={capabilities.loading && !capabilities.data}
                        rowMenu={capabilityMenu}
                        onRowOpen={permissions.capabilityWrite ? (capability) => {
                            if (capability.scope !== 'system' && !busy) openEditor('capability', capability);
                        } : undefined}
                        emptyTitle="暂无工位能力"
                        emptyDescription={permissions.capabilityWrite ? '新建能力后，可在工位上绑定主工位类型与附加设备能力。' : '需要工程配置或组织架构管理权限才能新建能力。'} />
                </Card>
            )}
            {overlays}
        </Workbench>
    );
}

export default LinesWorkstationsPage;
