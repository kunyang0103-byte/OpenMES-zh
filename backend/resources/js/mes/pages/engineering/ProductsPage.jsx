import React, { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { api } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { AnimatedDrawer, AnimatedModal, PageTransition } from '../../components/MotionPrimitives.jsx';
import { EngineeringDocumentsPanel } from '../../components/EngineeringDocumentsPanel.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import UnitCombobox, { useKnownUnits } from '../../components/ui/UnitCombobox.jsx';
import BomManagerDrawer from './BomManagerDrawer.jsx';
import {
    ActiveBadge, CodeNameFields, ENGINEERING_API, EngineeringError, SaveActions,
    useEngineeringData, useEngineeringMutation, useEngineeringPermissions,
} from './MaterialsDrawer.jsx';

const lifecycle = {
    draft: { label: '草稿', tone: 'neutral' },
    released: { label: '已发布', tone: 'ok' },
    obsolete: { label: '已作废', tone: 'warning' },
};

const activeOptions = [
    { value: '', label: '全部状态' },
    { value: 'active', label: '启用' },
    { value: 'inactive', label: '停用' },
];

const editorTitles = {
    product: ['新建产品', '编辑产品'],
    revision: ['新建草稿版本'],
    association: ['关联工艺模板', '更换工艺模板'],
    template: ['新建工艺模板', '编辑工艺模板'],
};

function ProductEditor({ editor, templates, knownUnits, mutation, onClose, onSave }) {
    const { kind, row } = editor;
    const activeTemplates = templates.filter((template) => template.is_active);

    function submit(event) {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        if ('process_template_id' in fields) {
            fields.process_template_id = fields.process_template_id ? Number(fields.process_template_id) : null;
        }
        onSave(fields);
    }

    return (
        <form className="mes-form" onSubmit={submit}>
            <EngineeringError error={mutation.error} title="保存失败" />
            <fieldset className="mes-form" disabled={mutation.busy}>
                {kind === 'product' && <>
                    <CodeNameFields record={row} />
                    <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue={row?.unit_of_measure ?? 'pcs'} units={knownUnits} maxLength={20} />
                    <Input label="产品说明" name="description" defaultValue={row?.description} />
                </>}
                {kind === 'revision' && <>
                    <Input label="版本编码" name="revision_code" placeholder="例如 B.1" maxLength={50} pattern="[A-Za-z0-9.\-]+" required />
                    <Input label="版本说明" name="description" maxLength={255} />
                    <Input label="变更原因" name="change_reason" maxLength={255} />
                    <Input label="外部编号" name="external_ref" maxLength={255} />
                    <div className="grid grid-cols-2 gap-3">
                        <Input label="生效日期" name="effective_from" type="date" />
                        <Input label="失效日期" name="effective_to" type="date" />
                    </div>
                </>}
                {(kind === 'revision' || kind === 'association') && (
                    <Select
                        label="关联工艺模板"
                        name="process_template_id"
                        defaultValue={activeTemplates.some((template) => template.id === row?.process_template_id) ? row.process_template_id : ''}
                        required={kind === 'association'}
                        options={[
                            { value: '', label: kind === 'revision' ? '暂未关联' : '请选择启用的模板' },
                            ...activeTemplates.map(({ id, name, version }) => ({ value: id, label: `${name} · V${version}` })),
                        ]}
                    />
                )}
                {kind === 'template' && <>
                    <Input label="模板名称" name="name" defaultValue={row?.name} maxLength={255} required />
                    {row && <p className="mes-muted">模板版本 V{row.version}</p>}
                </>}
            </fieldset>
            <SaveActions busy={mutation.busy} onCancel={onClose} />
        </form>
    );
}

function QuickStartModal({ open, products, knownUnits, onClose, onCreated }) {
    const { can } = useAuth();
    const engineer = can('execution.engineer');
    const { read, routeRead } = useEngineeringPermissions();
    const navigate = useNavigate();
    const [blueprints, setBlueprints] = useState([]);
    const [lines, setLines] = useState([]);
    const [loadingMeta, setLoadingMeta] = useState(false);
    const [metaError, setMetaError] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [reuse, setReuse] = useState(false);
    const [blueprint, setBlueprint] = useState('');

    useEffect(() => {
        setReuse(false);
        setBlueprint('');
        setMetaError(null);
        setError(null);
        setBlueprints([]);
        setLines([]);
        if (!open || !read) {
            setLoadingMeta(false);
            return;
        }
        const controller = new AbortController();
        setLoadingMeta(true);
        Promise.all([
            engineer ? api(`${ENGINEERING_API}/route-blueprints`, { signal: controller.signal }).then((res) => res.data ?? []) : [],
            api(`${ENGINEERING_API}/lines?per_page=100`, { signal: controller.signal }).then((res) => res.data ?? []),
        ]).then(([nextBlueprints, nextLines]) => {
            if (controller.signal.aborted) return;
            setBlueprints(nextBlueprints);
            setLines(nextLines.filter((line) => line.is_active !== false));
        }).catch((failure) => {
            if (!controller.signal.aborted) setMetaError(failure);
        }).finally(() => {
            if (!controller.signal.aborted) setLoadingMeta(false);
        });
        return () => controller.abort();
    }, [open, read, engineer]);

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        const form = new FormData(event.currentTarget);
        const body = {
            code: String(form.get('code') ?? '').trim(),
            revision_code: String(form.get('revision_code') ?? '').trim(),
            ...(!reuse && {
                name: String(form.get('name') ?? '').trim(),
                unit_of_measure: String(form.get('unit_of_measure') ?? '').trim() || 'pcs',
            }),
            reuse_existing_product: reuse,
        };
        const templateName = String(form.get('template_name') ?? '').trim();
        const description = String(form.get('description') ?? '').trim();
        const lineId = form.get('line_id');
        if (templateName) body.template_name = templateName;
        if (description) body.description = description;
        if (lineId) body.line_id = Number(lineId);
        if (blueprint) body.blueprint = blueprint;
        setBusy(true);
        setError(null);
        try {
            const { data } = await api(`${ENGINEERING_API}/products/quick-start`, { method: 'POST', body });
            onClose();
            if (routeRead) navigate(`/engineering/routes/${data.route_revision_id}`);
            else onCreated(data);
        } catch (failure) {
            setError(failure);
        } finally {
            setBusy(false);
        }
    }

    const activeProducts = products.filter((item) => item.is_active);
    const chosenBlueprint = blueprints.find((item) => item.id === blueprint);

    return (
        <AnimatedModal open={open} title="新产品一键向导" busy={busy} onClose={onClose}>
            {open && <form className="mes-form" onSubmit={submit}>
                <EngineeringError error={metaError} title="读取工艺蓝图与产线失败" />
                <EngineeringError error={error} title="一键建档失败" />
                {loadingMeta && <p className="mes-muted" role="status">正在加载工艺蓝图与产线…</p>}
                <fieldset className="mes-form" disabled={busy}>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={reuse} onChange={(event) => setReuse(event.target.checked)} />
                        基于已有启用产品新增版本与路线
                    </label>
                    {reuse && activeProducts.length > 0 ? (
                        <Select label="已有产品编码" name="code" required options={[
                            { value: '', label: '请选择已有产品' },
                            ...activeProducts.map((item) => ({ value: item.code, label: `${item.code} · ${item.name}` })),
                        ]} />
                    ) : (
                        <Input label="产品编码" name="code" maxLength={50} placeholder="如 CDU-300" required />
                    )}
                    {!reuse && <Input label="产品名称" name="name" maxLength={255} placeholder="如 3.0MW 液冷 CDU" required />}
                    <div className="grid grid-cols-2 gap-3">
                        <Input label="版本编码" name="revision_code" defaultValue="A0" maxLength={50} pattern="[A-Za-z0-9.\-]+" required />
                        {!reuse && <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={knownUnits} maxLength={20} />}
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <Input label="工艺模板名称（可选）" name="template_name" maxLength={255} placeholder="默认同产品名称" />
                        {read && <Select label="默认产线（可选）" name="line_id" options={[
                            { value: '', label: '自动匹配或暂不指定' },
                            ...lines.map((line) => ({ value: line.id, label: `${line.code} · ${line.name}` })),
                        ]} />}
                    </div>
                    {engineer && <Select label="初始工艺蓝图" name="blueprint" value={blueprint} onChange={(event) => setBlueprint(event.target.value)} options={[
                        { value: '', label: '空白工艺路线（从零编排）' },
                        ...blueprints.map((item) => ({ value: item.id, label: `${item.name}（${item.step_count} 工序）` })),
                    ]} />}
                    {chosenBlueprint && <InlineAlert title={chosenBlueprint.name}>{chosenBlueprint.summary}</InlineAlert>}
                    {!reuse && <Input label="产品说明（可选）" name="description" maxLength={255} />}
                </fieldset>
                <SaveActions busy={busy} onCancel={onClose} />
            </form>}
        </AnimatedModal>
    );
}

export function ProductsPage() {
    const { role, can } = useAuth();
    const canManageDocuments = role === 'admin' || role === 'supervisor' || can('execution.engineer') || can('manage engineering documents');
    const permissions = useEngineeringPermissions();
    const canManageLotSequences = role === 'admin' || permissions.configure;
    const products = useEngineeringData(permissions.read ? '/products' : null, { list: true });
    const mutation = useEngineeringMutation();
    const [query, setQuery] = useState('');
    const [activeFilter, setActiveFilter] = useState('');
    const [selectedId, setSelectedId] = useState(null);
    const [editor, setEditor] = useState(null);
    const [docsTarget, setDocsTarget] = useState(null);
    const [confirmation, setConfirmation] = useState(null);
    const [bomTemplate, setBomTemplate] = useState(null);
    const [bomOpen, setBomOpen] = useState(false);
    const [quickStartOpen, setQuickStartOpen] = useState(false);
    const [quickStartNotice, setQuickStartNotice] = useState('');
    const knownUnits = useKnownUnits({ enabled: permissions.materialRead && (editor?.kind === 'product' || quickStartOpen) });

    const term = query.trim().toLowerCase();
    const visibleProducts = (products.data ?? []).filter((product) => (
        [product.code, product.name].some((value) => value.toLowerCase().includes(term))
        && (!activeFilter || Boolean(product.is_active) === (activeFilter === 'active'))
    ));
    const selected = visibleProducts.find(({ id }) => id === selectedId) ?? visibleProducts[0];
    const productPath = selected ? `/products/${selected.id}` : null;
    const revisions = useEngineeringData(productPath && `${productPath}/revisions`, { list: true });
    const templates = useEngineeringData(productPath && `${productPath}/templates`, { list: true });
    const templateRows = templates.data ?? [];
    const refreshing = [products, revisions, templates].some(({ loading, data }) => loading && data);
    const busy = mutation.busy || refreshing;
    const hasActiveTemplate = templateRows.some((template) => template.is_active);

    function openEditor(kind, row) {
        mutation.clearError();
        const editing = kind === 'association' ? Boolean(row.process_template_id) : Boolean(row);
        setEditor({ kind, row, productPath, title: editorTitles[kind][Number(editing)] });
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
        const { kind, row, productPath: parent } = editor;
        const paths = {
            product: row ? `/products/${row.id}` : '/products',
            revision: `${parent}/revisions`,
            association: row?.process_template_id ? `/revisions/${row.id}` : `/revisions/${row?.id}/associate-template`,
            template: row ? `/templates/${row.id}` : `${parent}/templates`,
        };
        const editing = row && (kind !== 'association' || row.process_template_id);
        write(paths[kind], editing ? 'PATCH' : 'POST', fields, (data) => {
            setEditor(null);
            if (kind === 'product' && !row) {
                setQuery('');
                setActiveFilter('');
                setSelectedId(data.id);
            }
            if (kind === 'revision' || kind === 'association') revisions.reload();
            if (kind === 'template') templates.reload();
            if (kind === 'product') {
                knownUnits.remember(data?.unit_of_measure);
                products.reload();
            }
        });
    }

    function ask(path, method, title, description, label, after) {
        mutation.clearError();
        setConfirmation({ path, method, title, description, label, after });
    }

    const revisionColumns = [
        { key: 'revision_code', label: '版本', render: (revision) => <strong>{revision.revision_code}</strong> },
        { key: 'lifecycle_status', label: '状态', render: (revision) => {
            const status = lifecycle[revision.lifecycle_status];
            return <Badge tone={status?.tone}>{status?.label ?? revision.lifecycle_status}</Badge>;
        } },
        { key: 'process_template_id', label: '工艺模板', sortable: false, render: (revision) => (
            templateRows.find(({ id }) => id === revision.process_template_id)?.name
                ?? (revision.process_template_id ? `模板 #${revision.process_template_id}` : '未关联')
        ) },
        { key: 'actions', label: '操作', sortable: false, render: (revision) => {
            const draft = revision.lifecycle_status === 'draft';
            const released = revision.lifecycle_status === 'released';
            const canRelease = selected.is_active && templateRows.some(({ id, is_active }) => id === revision.process_template_id && is_active);
            return (
                <div className="mes-button-row">
                    {draft && <>
                        <Button variant="ghost" disabled={!permissions.productEngineering || !hasActiveTemplate || busy}
                            title={!permissions.productEngineering ? '需要产品工程配置权限' : !hasActiveTemplate ? '请先新建或启用工艺模板' : undefined}
                            onClick={() => openEditor('association', revision)}>
                            {revision.process_template_id ? '更换模板' : '关联模板'}
                        </Button>
                        <Button variant="secondary" disabled={!permissions.productEngineering || !canRelease || busy}
                            title={!permissions.productEngineering ? '需要产品工程配置权限' : !canRelease ? '请启用产品并关联启用的模板' : undefined}
                            onClick={() => ask(`/revisions/${revision.id}/release`, 'POST', '发布产品版本',
                                `确认发布版本 ${revision.revision_code}？发布后将锁定版本内容。`, '发布', revisions.reload)}>
                            发布版本
                        </Button>
                    </>}
                    {released && <Button variant="ghost" disabled={!permissions.productEngineering || busy}
                        title={!permissions.productEngineering ? '需要产品工程配置权限' : undefined}
                        onClick={() => ask(`/revisions/${revision.id}/obsolete`, 'POST', '作废产品版本',
                            `作废后，版本 ${revision.revision_code} 将停止用于新工单。`, '作废', revisions.reload)}>
                        作废版本
                    </Button>}
                    {permissions.routeRead
                        ? <Link className={`mes-button mes-button--${released ? 'primary' : 'secondary'}`} to={`/engineering/routes/${revision.id}`}>
                            {revision.lifecycle_status === 'obsolete' ? '查看工艺路线 →' : '设计工艺路线 →'}
                        </Link>
                        : <Button variant="secondary" disabled title="需要工艺工程或质量权限">设计工艺路线 →</Button>}
                    <Button variant="secondary" onClick={() => setDocsTarget({
                        entityType: 'product_revision', entityId: revision.id, defaultRevision: revision.revision_code,
                        title: `${selected.code} ${revision.revision_code} · 工程图纸与 3D`,
                    })}>工程图纸 / 3D</Button>
                </div>
            );
        } },
    ];

    const templateColumns = [
        { key: 'name', label: '模板名称' },
        { key: 'version', label: '版本', numeric: true },
        { key: 'is_active', label: '状态', render: (template) => <ActiveBadge active={template.is_active} /> },
        { key: 'actions', label: '操作', sortable: false, render: (template) => (
            <div className="mes-button-row">
                <Button variant="secondary" onClick={() => { setBomTemplate(template); setBomOpen(true); }}>管理 BOM</Button>
                <Button variant="secondary" onClick={() => setDocsTarget({
                    entityType: 'process_template', entityId: template.id, title: `${template.name} · 工艺工程文档`,
                })}>工程图纸 / 3D</Button>
                <Button variant="ghost" disabled={!permissions.configure || busy}
                    title={!permissions.configure ? '需要工程配置或生产管理权限' : undefined}
                    onClick={() => openEditor('template', template)}>编辑模板</Button>
                <Button variant="ghost" disabled={!permissions.configure || busy}
                    title={!permissions.configure ? '需要工程配置或生产管理权限' : undefined}
                    onClick={() => write(`/templates/${template.id}/toggle-active`, 'POST', undefined, templates.reload)}>
                    {template.is_active ? '停用模板' : '启用模板'}
                </Button>
            </div>
        ) },
    ];

    return (
        <PageTransition className="mes-stack mes-numeric">
            <header className="mes-page-heading mes-page-heading--row">
                <h1>产品主数据</h1>
                <div className="mes-button-row">
                    {permissions.productEngineering && (
                        <Button disabled={busy} onClick={() => setQuickStartOpen(true)}>新产品一键向导</Button>
                    )}
                    {permissions.materialRead && !busy
                        ? <Link className="mes-button mes-button--secondary" to="/engineering/materials">物料主数据</Link>
                        : <Button variant="secondary" disabled title={!permissions.materialRead ? '需要物料读取权限' : '正在处理，请稍候'}>物料主数据</Button>}
                </div>
            </header>
            {quickStartNotice && <InlineAlert tone="ok">{quickStartNotice}</InlineAlert>}
            {!permissions.read ? (permissions.productEngineering
                ? <InlineAlert>可使用一键向导新建产品，或输入已有产品编码新增版本。当前权限无法查看产品列表。</InlineAlert>
                : <AccessDenied title="产品主数据" />) : <>
                <InlineAlert title="新产品投产流程">
                    1. 建产品与版本 → 2. 关联模板并维护 BOM → 3. 发布版本 → 4. 进入可视化画布设计并发布工艺路线 → 5. 在产线与工位映射能力 → 6. 配置成品 SN / 过程码发号规则
                </InlineAlert>
                {!editor && !confirmation && <EngineeringError error={mutation.error} title="产品主数据操作失败" />}
                <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-[minmax(14rem,18rem)_minmax(0,1fr)]">
                    <Card title="产品列表" className="min-w-0" actions={
                        <Button disabled={!permissions.configure || busy} title={!permissions.configure ? '需要工程配置或生产管理权限' : undefined}
                            onClick={() => openEditor('product')}>新建产品</Button>
                    }>
                        <div className="grid gap-3">
                            <Input type="search" aria-label="搜索产品" placeholder="搜索产品编码或名称" value={query}
                                onChange={(event) => setQuery(event.target.value)} />
                            <Select aria-label="产品状态筛选" value={activeFilter} options={activeOptions}
                                onChange={(event) => setActiveFilter(event.target.value)} />
                            <EngineeringError error={products.error} title="读取产品列表" onRetry={products.reload} />
                            {products.loading && <p className="mes-muted" role="status">正在加载产品…</p>}
                            {products.data && !visibleProducts.length && <EmptyState title="暂无匹配产品" />}
                            <ul aria-label="产品列表" className="grid grid-cols-1 content-start auto-rows-max max-h-[36rem] gap-1 overflow-auto">
                                {visibleProducts.map((product) => (
                                    <li key={product.id}>
                                        <button type="button" aria-current={selected?.id === product.id ? 'true' : undefined}
                                            disabled={mutation.busy}
                                            className="flex w-full items-start justify-between gap-2 rounded-lg border border-transparent px-3 py-2 text-left hover:bg-slate-50 aria-[current=true]:border-teal-200 aria-[current=true]:bg-teal-50"
                                            onClick={() => { mutation.clearError(); setSelectedId(product.id); }}>
                                            <span className="min-w-0 break-words"><strong className="block">{product.name}</strong>
                                                <small className="mes-muted">{product.code}</small></span>
                                            <ActiveBadge active={product.is_active} className="shrink-0" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </Card>
                    {selected ? <div className="mes-stack min-w-0">
                        <Card title={selected.name} actions={<ActiveBadge active={selected.is_active} />}>
                            <p className="mes-muted">{selected.code} · {selected.unit_of_measure ?? '—'}</p>
                            {selected.description && <p className="mt-1 break-words">{selected.description}</p>}
                            <div className="mes-button-row mt-3">
                                <Button variant="secondary" disabled={!permissions.configure || busy}
                                    title={!permissions.configure ? '需要工程配置或生产管理权限' : undefined}
                                    onClick={() => openEditor('product', selected)}>编辑产品</Button>
                                <Button variant="secondary" disabled={!permissions.configure || busy}
                                    title={!permissions.configure ? '需要工程配置或生产管理权限' : undefined}
                                    onClick={() => write(`${productPath}/toggle-active`, 'POST', undefined, products.reload)}>
                                    {selected.is_active ? '停用产品' : '启用产品'}
                                </Button>
                                <Button variant="secondary" onClick={() => setDocsTarget({
                                    entityType: 'product_type', entityId: selected.id, title: `${selected.name} · 工程图纸与 3D`,
                                })}>工程图纸 / 3D</Button>
                                {canManageLotSequences && <Link className="mes-button mes-button--secondary" to={`/settings?tab=lot-sequences&product_id=${selected.id}`}>
                                    发号规则
                                </Link>}
                                <Button variant="danger" disabled={!permissions.production || busy}
                                    title={!permissions.production ? '需要生产管理权限' : undefined}
                                    onClick={() => ask(productPath, 'DELETE', '删除产品', `确定删除产品 ${selected.code} 吗？`, '删除', products.reload)}>
                                    删除产品
                                </Button>
                            </div>
                        </Card>
                        <Card title="产品版本" actions={
                            <Button disabled={!permissions.productEngineering || !selected.is_active || busy}
                                title={!permissions.productEngineering ? '需要产品工程配置权限' : !selected.is_active ? '请先启用产品' : undefined}
                                onClick={() => openEditor('revision')}>新建草稿版本</Button>
                        }>
                            <EngineeringError error={revisions.error} title="读取产品版本" onRetry={revisions.reload} />
                            <DataTable label="产品版本" columns={revisionColumns} rows={revisions.data ?? []} loading={revisions.loading && !revisions.data} searchable={false} />
                        </Card>
                        <Card title="工艺模板" actions={
                            <Button disabled={!permissions.configure || !selected.is_active || busy}
                                title={!permissions.configure ? '需要工程配置或生产管理权限' : !selected.is_active ? '请先启用产品' : undefined}
                                onClick={() => openEditor('template')}>新建工艺模板</Button>
                        }>
                            <EngineeringError error={templates.error} title="读取工艺模板" onRetry={templates.reload} />
                            <DataTable label="工艺模板" columns={templateColumns} rows={templateRows} loading={templates.loading && !templates.data} searchable={false} />
                        </Card>
                    </div> : <Card><EmptyState title="请选择产品" description="新建产品或从列表选择产品后，维护版本和工艺模板。" /></Card>}
                </div>
            </>}
            <AnimatedDrawer size="lg" open={Boolean(docsTarget)} title={docsTarget?.title ?? '工程图纸与 3D'} onClose={() => setDocsTarget(null)}>
                {docsTarget && <EngineeringDocumentsPanel entityType={docsTarget.entityType} entityId={docsTarget.entityId}
                    defaultRevision={docsTarget.defaultRevision} canManage={canManageDocuments} />}
            </AnimatedDrawer>
            <AnimatedDrawer busy={mutation.busy} open={Boolean(editor)} title={editor?.title} onClose={closeEditor}>
                {editor && <ProductEditor editor={editor} templates={templateRows} knownUnits={knownUnits.units} mutation={mutation} onClose={closeEditor} onSave={save} />}
            </AnimatedDrawer>
            <ConfirmDialog open={Boolean(confirmation)} title={confirmation?.title} confirmLabel={confirmation?.label}
                busy={mutation.busy} destructive={confirmation?.label !== '发布'}
                onCancel={() => { mutation.clearError(); setConfirmation(null); }}
                onConfirm={() => write(confirmation.path, confirmation.method, undefined, () => {
                    confirmation.after();
                    setConfirmation(null);
                })}>
                {confirmation?.description}
                <EngineeringError error={mutation.error} title="操作失败" />
            </ConfirmDialog>
            {bomTemplate && <BomManagerDrawer key={bomTemplate.id} open={bomOpen} template={templateRows.find(({ id }) => id === bomTemplate.id) ?? bomTemplate} products={products.data ?? []}
                onClose={() => setBomOpen(false)} />}
            <QuickStartModal open={quickStartOpen} products={products.data ?? []} knownUnits={knownUnits.units} onClose={() => setQuickStartOpen(false)}
                onCreated={({ product, revision }) => {
                    knownUnits.remember(product?.unit_of_measure);
                    setQuickStartNotice(`已创建 ${product.code} · ${revision.revision_code} 和工艺路线草稿。`);
                    setSelectedId(product.id);
                    products.reload();
                    revisions.reload();
                    templates.reload();
                }} />
        </PageTransition>
    );
}

export default ProductsPage;
