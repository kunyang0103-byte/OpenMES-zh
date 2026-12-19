import React, { useEffect, useState } from 'react';
import { FileText, Pencil, Plus, RefreshCw, Search, Star, Trash2 } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { localizeApiErrorData } from '../../lib/errorMessages.js';
import { useAuth } from '../../lib/auth.jsx';
import { CheckOptions, ResourceError, useSettingsResource, validationMessage } from './CapabilitiesSettings.jsx';

const endpoint = `${MES_API}/settings/label-templates`;
const choices = (values) => Object.entries(values ?? {}).map(([value, label]) => ({ value, label }));

// The shared API transport decodes JSON only. Keep PDF bytes in a Blob and
// use the same session endpoints and error translations for preview requests.
async function previewPdf({ id, draft }, user, signal) {
    const headers = new Headers({ Accept: 'application/json, application/pdf' });
    const path = draft ? `${endpoint}/preview-draft` : `${endpoint}/${id}/preview`;
    const body = draft ? JSON.stringify(draft) : undefined;
    if (draft) {
        headers.set('Content-Type', 'application/json');
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (token) headers.set('X-CSRF-TOKEN', token);
    }
    const send = () => fetch(path, {
        method: draft ? 'POST' : 'GET', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
        headers: new Headers(headers), signal, body,
    });
    let response = await send();
    if (response.status === 419) {
        const options = { cache: 'no-store', signal };
        const refreshed = await api(`${MES_API}/csrf-token`, options);
        const token = refreshed.data?.csrf_token ?? refreshed.csrf_token;
        if (!token) throw new Error('无法刷新会话，请重新登录。');
        const { data } = await api(`${MES_API}/me`, options);
        const actor = data.user ?? data;
        const tenant = data.tenant_id === undefined ? actor.tenant_id : data.tenant_id;
        if (!actor.id || actor.id !== user?.id || tenant === undefined || tenant !== user.tenant_id) {
            throw new Error('当前登录人员或组织已变化，请刷新后重新预览。');
        }
        signal.throwIfAborted();
        headers.set('X-CSRF-TOKEN', token);
        response = await send();
    }
    if (!response.ok) {
        const details = localizeApiErrorData(await response.json().catch(() => null));
        const message = validationMessage({ details, message: details?.message ?? details?.error?.message });
        throw new Error(/\p{Script=Han}/u.test(message) ? message : '样张生成失败，请重试。');
    }
    return response.blob();
}

function PdfPreview({ preview, onClose }) {
    const { user } = useAuth();
    const [url, setUrl] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        const controller = new AbortController();
        let objectUrl;
        async function load() {
            try {
                const blob = await previewPdf(preview, user, controller.signal);
                if (controller.signal.aborted) return;
                if (blob.type.split(';')[0] !== 'application/pdf') {
                    setError('未收到有效的 PDF 文件，请刷新后重试。');
                    return;
                }
                objectUrl = URL.createObjectURL(blob);
                setUrl(objectUrl);
            } catch (failure) {
                if (!controller.signal.aborted) setError(/\p{Script=Han}/u.test(failure.message)
                    ? failure.message : '无法加载样张，请检查网络后重试。');
            }
        }
        load();
        return () => {
            controller.abort();
            if (objectUrl) URL.revokeObjectURL(objectUrl);
        };
    }, [preview, user]);

    return <AnimatedModal open size="lg" title={preview.draft ? '草稿样张' : `样张预览 · ${preview.name}`} onClose={onClose}>
        {error ? <InlineAlert tone="danger">{error}</InlineAlert> : url
            ? <iframe className="h-[60vh] w-full" src={url} title="标签样张 PDF" />
            : <p role="status">正在生成样张…</p>}
        <div className="mes-dialog-actions">
            {url && <a className="mes-button mes-button--secondary" href={url} download="标签样张.pdf">下载 PDF</a>}
            <Button onClick={onClose}>{preview.draft ? '返回编辑' : '关闭预览'}</Button>
        </div>
    </AnimatedModal>;
}

function TemplateEditor({ options, row, busy, error, onClose, onSave, onPreview }) {
    const editing = Boolean(row.id);
    const [form, setForm] = useState(() => {
        const type = row.type || Object.keys(options.types)[0];
        const fields = editing ? row.fields_config : options.default_fields_by_type[type];
        return {
            name: row.name ?? '', type, size: row.size ?? '100x50', barcode_format: row.barcode_format ?? 'code128',
            is_default: row.is_default ?? false, is_active: row.is_active ?? true,
            // Older templates can contain keys from unrelated label types.
            fields_config: Object.fromEntries(options.fields_by_type[type].map((key) => [key, Boolean(fields?.[key])])),
        };
    });
    const { name, type, size, barcode_format, fields_config } = form;
    const keys = options.fields_by_type[type];
    const change = (patch) => setForm((current) => ({ ...current, ...patch }));

    return <AnimatedModal open size="lg" title={editing ? '编辑标签模板' : '新建标签模板'} onClose={onClose}>
        <form className="mes-stack" onSubmit={(event) => { event.preventDefault(); onSave({ ...form, name: name.trim() }); }}>
            <fieldset disabled={busy} className="grid gap-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input label="模板名称" required maxLength={100} value={name} onChange={(event) => change({ name: event.target.value })} />
                    <Select label="标签类型" disabled={editing} options={choices(options.types)} value={type}
                        onChange={({ target }) => change({ type: target.value, fields_config: options.default_fields_by_type[target.value] })} />
                    <Select label="标签尺寸" options={choices(options.sizes)} value={size} onChange={(event) => change({ size: event.target.value })} />
                    <Select label="条码格式" options={choices(options.barcode_formats)} value={barcode_format}
                        onChange={(event) => change({ barcode_format: event.target.value })} />
                </div>
                <CheckOptions title="打印字段" options={keys.map((key) => [key, options.available_fields[key]])}
                    selected={keys.filter((key) => fields_config[key])}
                    onChange={(selected) => change({ fields_config: Object.fromEntries(keys.map((key) => [key, selected.includes(key)])) })} />
                <div className="flex flex-wrap gap-4">
                    <label className="flex items-center gap-2"><input type="checkbox" checked={form.is_default} disabled={row.is_default}
                        onChange={({ target }) => change({ is_default: target.checked, is_active: target.checked || form.is_active })} />默认模板</label>
                    <label className="flex items-center gap-2"><input type="checkbox" checked={form.is_active} disabled={form.is_default}
                        onChange={(event) => change({ is_active: event.target.checked })} />启用模板</label>
                </div>
                {form.is_default && <p className="mes-muted text-sm">默认模板必须启用。要取消默认，请先将同类型的其他模板设为默认。</p>}
            </fieldset>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="mes-dialog-actions">
                <Button variant="secondary" disabled={busy} onClick={() => onPreview({ draft: { name, type, size, barcode_format, fields_config } })}>实时预览样张</Button>
                <Button variant="ghost" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy}>{busy ? '保存中…' : '保存模板'}</Button>
            </div>
        </form>
    </AnimatedModal>;
}

export default function LabelTemplatesTab() {
    const { user } = useAuth();
    return <TemplateList key={`${user?.tenant_id}:${user?.id}`} />;
}

function TemplateList() {
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');
    const [type, setType] = useState('');
    const [editor, setEditor] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [preview, setPreview] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const params = new URLSearchParams({ page: String(page), per_page: '25' });
    if (type) params.set('type', type);
    if (query) params.set('q', query);
    const list = useSettingsResource(`label-templates?${params}`);
    const catalog = useSettingsResource('label-templates/options');
    const options = catalog.data?.data;
    const rows = list.data?.data ?? [];
    const canManage = options?.can_manage;

    function clearMessages() {
        setError('');
        setNotice('');
    }

    async function submit(path, method, body, message) {
        if (busy) return;
        setBusy(true);
        clearMessages();
        try {
            await api(endpoint + path, { method, body });
            setEditor(null);
            setDeleting(null);
            setNotice(message);
            if (method === 'DELETE' && rows.length === 1 && page > 1) setPage(page - 1);
            else list.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    const create = () => { clearMessages(); setEditor({ type }); };
    const edit = (row) => { clearMessages(); setEditor(row); };
    const makeDefault = (row) => submit(`/${row.id}/default`, 'POST', undefined, '已启用并设为默认模板。');
    useWorkbenchCommands([
        canManage && { id: 'settings:labels:create', group: '标签模板', title: '新建标签模板', icon: Plus, shortcut: 'n', disabled: busy, run: create },
        { id: 'settings:labels:refresh', group: '标签模板', title: '刷新标签模板', icon: RefreshCw, shortcut: 'r',
            run: () => { list.refresh(); catalog.refresh(); } },
    ]);
    const rowMenu = (row) => [
        { label: row.name },
        { t: '预览 PDF', Icon: FileText, r: canManage ? undefined : '双击', disabled: busy, onClick: () => setPreview(row) },
        ...(canManage ? [
            ...(!row.is_default ? [{ t: '设为默认', Icon: Star, disabled: busy, onClick: () => makeDefault(row) }] : []),
            { t: '编辑', Icon: Pencil, r: '双击', disabled: busy || !options.fields_by_type[row.type], onClick: () => edit(row) },
            '-',
            { t: '删除', Icon: Trash2, danger: true, disabled: busy, onClick: () => { clearMessages(); setDeleting(row); } },
        ] : []),
    ];
    const openRow = (row) => {
        if (busy) return;
        if (canManage && options.fields_by_type[row.type]) edit(row);
        else if (!canManage) setPreview(row);
    };

    const columns = [
        { key: 'name', label: '模板名称' },
        { key: 'type', label: '类型', value: (row) => options?.types[row.type] ?? '未知类型' },
        { key: 'size', label: '尺寸（mm）', value: (row) => row.size.replace('x', ' × ') },
        { key: 'barcode_format', label: '条码格式', value: (row) => options?.barcode_formats[row.barcode_format] ?? '—' },
        { key: 'is_default', label: '默认', render: (row) => row.is_default ? <Badge tone="info">默认模板</Badge> : '—' },
        { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
        { key: 'fields_config', label: '打印字段', sortable: false, value: (row) => options?.fields_by_type[row.type]
            ?.filter((key) => row.fields_config?.[key]).map((key) => options.available_fields[key]).join('、') || '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            <Button variant="secondary" disabled={busy} onClick={() => setPreview(row)}>预览 PDF</Button>
            {canManage && <>
                {!row.is_default && <Button variant="secondary" disabled={busy}
                    onClick={() => makeDefault(row)}>设为默认</Button>}
                <Button variant="secondary" disabled={busy || !options.fields_by_type[row.type]} onClick={() => edit(row)}>编辑</Button>
                <Button variant="ghost" disabled={busy} onClick={() => { clearMessages(); setDeleting(row); }}>删除</Button>
            </>}
        </div> },
    ];

    return <Card title="标签模板" actions={canManage && <Button disabled={busy} title="新建标签模板（N）" onClick={create}>
        <Plus size={15} aria-hidden="true" />新建标签模板</Button>}>
        <div className="mes-stack">
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => { event.preventDefault(); setQuery(search.trim()); setPage(1); }}>
                <Input type="search" aria-label="搜索标签模板" placeholder="搜索模板名称" maxLength={120} value={search}
                    onChange={(event) => setSearch(event.target.value)} />
                <Button type="submit" variant="secondary"><Search size={14} aria-hidden="true" />搜索</Button>
                <Select label="标签类型筛选" value={type} options={[{ value: '', label: '全部类型' }, ...choices(options?.types)]}
                    onChange={(event) => { setType(event.target.value); setPage(1); }} />
            </form>
            <ResourceError resource={catalog} />
            <ResourceError resource={list} />
            {error && !editor && !deleting && <InlineAlert tone="danger">{error}</InlineAlert>}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <DataTable label="标签模板" columns={columns} rows={rows} searchable={false} loading={list.loading || catalog.loading}
                rowMenu={rowMenu} onRowOpen={openRow} emptyTitle="暂无标签模板"
                emptyDescription={canManage ? '调整筛选条件，或新建一个标签模板。' : '调整筛选条件后再试。'} />
            <Pagination meta={list.data?.meta} onChange={setPage} />
        </div>
        {editor && options && <TemplateEditor row={editor} options={options} busy={busy} error={error} onPreview={setPreview}
            onClose={() => { if (!busy) { setEditor(null); clearMessages(); } }}
            onSave={(body) => submit(editor.id ? `/${editor.id}` : '', editor.id ? 'PATCH' : 'POST', body, '标签模板已保存。')} />}
        <ConfirmDialog open={Boolean(deleting)} title="删除标签模板" destructive busy={busy} confirmLabel="确认删除"
            onCancel={() => { setDeleting(null); clearMessages(); }}
            onConfirm={() => submit(`/${deleting.id}`, 'DELETE', undefined, '标签模板已删除。')}>
            <p>确定删除标签模板「{deleting?.name}」吗？</p>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        </ConfirmDialog>
        {preview && <PdfPreview preview={preview} onClose={() => setPreview(null)} />}
    </Card>;
}
