import React, { useState } from 'react';
import { History, Pencil, Plus, Power, RefreshCw, Search, Send, Trash2 } from 'lucide-react';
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
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { CheckOptions, ResourceError, validationMessage } from './CapabilitiesSettings.jsx';

export const displayTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';

export function useIntegrationList(load) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [secret, setSecret] = useState('');
    const [feedbackScope, setFeedbackScope] = useState('list');
    const resource = usePolledResource(({ signal }) => load(new URLSearchParams({ page, q: query }), signal),
        { deps: [query, page], intervalMs: 0 });

    function clear() {
        setError('');
        setNotice('');
    }

    function search(event) {
        event.preventDefault();
        const next = new FormData(event.currentTarget).get('q').trim();
        if (page === 1 && next === query) resource.refresh();
        setQuery(next);
        setPage(1);
    }

    async function submit(request, onSuccess, removing = false, scope = 'list') {
        if (busy) return;
        clear();
        setFeedbackScope(scope);
        setBusy(true);
        try {
            const result = await request();
            onSuccess?.(result.data);
            if (result.data?.delivery?.status === 'failed') {
                setError(result.message || '测试推送失败，请检查投递日志。');
            } else if (!result.data?.plaintext_key && !result.data?.signing_secret_once) {
                setNotice(result.message || '操作成功。');
            }
            if (removing && page > 1 && resource.data?.data?.items?.length === 1) setPage(page - 1);
            else resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    return { resource, data: resource.data?.data, setPage, search, busy, clear, error, notice, feedbackScope, submit, secret, setSecret };
}

export function IntegrationToolbar({ list, label, secretLabel, showError }) {
    const [copyMessage, setCopyMessage] = useState('');
    async function copy() {
        try {
            await navigator.clipboard.writeText(list.secret);
            setCopyMessage('已复制。');
        } catch {
            setCopyMessage('无法自动复制，请选中密钥手动复制。');
        }
    }

    return <>
        {list.secret && <InlineAlert tone="warning" title={`${secretLabel}仅展示一次，请立即妥善保存，切勿丢失。`}>
            <code className="break-all select-all">{list.secret}</code>
            <div className="mes-button-row">
                <Button onClick={copy}>复制密钥</Button>
                <Button variant="secondary" onClick={() => { list.setSecret(''); setCopyMessage(''); }}>已保存，隐藏密钥</Button>
                {copyMessage}
            </div>
        </InlineAlert>}
        <form className="flex flex-wrap items-end gap-2" onSubmit={list.search}>
            <Input name="q" type="search" label={label} maxLength={120} />
            <Button type="submit" disabled={list.busy}><Search size={14} aria-hidden="true" />搜索</Button>
            <Button variant="secondary" title="刷新（R）" disabled={list.busy || list.resource.loading} onClick={list.resource.refresh}>
                <RefreshCw size={14} aria-hidden="true" />刷新</Button>
        </form>
        <ResourceError resource={list.resource} />
        {list.feedbackScope === 'list' && list.notice && <InlineAlert tone="ok">{list.notice}</InlineAlert>}
        {list.feedbackScope === 'list' && list.error && showError && <InlineAlert tone="danger">{list.error}</InlineAlert>}
    </>;
}

function WebhookForm({ hook, events, list, onClose }) {
    const [selected, setSelected] = useState(hook.events ?? []);
    const [headers, setHeaders] = useState(() => Object.entries(hook.headers ?? {}).map(([name, value]) => ({ name, value: value ?? '' })));
    const [headerError, setHeaderError] = useState('');

    function changeHeader(index, key, value) {
        setHeaderError('');
        setHeaders(headers.map((row, i) => i === index ? { ...row, [key]: value } : row));
    }

    function save(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const pairs = headers.map(({ name, value }) => [name.trim(), value]);
        if (new Set(pairs.map(([name]) => name.toLowerCase())).size !== pairs.length) {
            setHeaderError('请求头名称不能重复。');
            return;
        }
        const body = {
            name: fields.get('name').trim(), url: fields.get('url').trim(), events: selected,
            secret: fields.get('secret').trim() || null, headers: pairs.length ? Object.fromEntries(pairs) : null,
            legacy_signature: fields.has('legacy_signature'), is_active: fields.has('is_active'),
        };
        list.submit(() => hook.id
            ? api(`${MES_API}/settings/webhooks/${hook.id}`, { method: 'PATCH', body })
            : api(`${MES_API}/settings/webhooks`, { method: 'POST', body }), (result) => {
            if (result.signing_secret_once) list.setSecret(result.signing_secret_once);
            onClose();
        });
    }

    return <form onSubmit={save}>
        <fieldset disabled={list.busy} className="grid gap-3">
            <Input name="name" label="Webhook 名称" maxLength={150} required defaultValue={hook.name} />
            <Input name="url" label="回调 URL" type="url" maxLength={2048} required defaultValue={hook.url} />
            <CheckOptions title="订阅事件（至少选择一项）" options={events.map(({ key, label }) => [key, label])}
                selected={selected} onChange={setSelected} />
            <Input name="secret" type="password" autoComplete="new-password" minLength={16} maxLength={255} label="签名密钥"
                hint={hook.id ? '留空保留原密钥，填写新值将替换原密钥。' : '留空自动生成，手动填写至少需要 16 个字符。'} />
            <label className="flex items-center gap-2"><input type="checkbox" name="legacy_signature"
                defaultChecked={hook.legacy_signature} />兼容旧版签名（仅签署请求正文）</label>
            <fieldset className="grid gap-2">
                <legend>自定义请求头</legend>
                {headers.map((row, index) => <div className="flex flex-wrap items-end gap-2" key={index}>
                    <Input label="请求头名称" required maxLength={100} value={row.name} onChange={(e) => changeHeader(index, 'name', e.target.value)} />
                    <Input label="请求头值" maxLength={1024} value={row.value} onChange={(e) => changeHeader(index, 'value', e.target.value)} />
                    <Button variant="ghost" onClick={() => { setHeaderError(''); setHeaders(headers.filter((_, i) => i !== index)); }}>移除</Button>
                </div>)}
                <Button variant="secondary" disabled={headers.length >= 20} onClick={() => setHeaders([...headers, { name: '', value: '' }])}>添加请求头</Button>
                {headerError && <InlineAlert tone="danger">{headerError}</InlineAlert>}
            </fieldset>
            <label className="flex items-center gap-2"><input name="is_active" type="checkbox" defaultChecked={hook.is_active ?? true} />启用 Webhook</label>
            {list.error && <InlineAlert tone="danger">{list.error}</InlineAlert>}
            <Button type="submit">保存 Webhook</Button>
        </fieldset>
    </form>;
}

const deliveryStates = {
    pending: ['warning', '等待投递'], delivering: ['teal', '投递中'], success: ['ok', '投递成功'], failed: ['danger', '投递失败'],
};

function Deliveries({ selected, events }) {
    const [page, setPage] = useState(1);
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/settings/webhooks/${selected.id}/deliveries?page=${page}`,
        { signal, cache: 'no-store' }), { deps: [selected.id, page], intervalMs: 0 });
    const columns = [
        { key: 'status', label: '状态', render: (row) => {
            const [tone, label] = deliveryStates[row.status] ?? ['neutral', '未知状态'];
            return <Badge tone={tone}>{label}</Badge>;
        } },
        { key: 'event_type', label: '事件类型', value: (row) => row.event_type === 'webhook.test'
            ? '测试推送' : events.find(({ key }) => key === row.event_type)?.label ?? row.event_type },
        { key: 'response_code', label: 'HTTP 状态码' },
        { key: 'attempts', label: '重试次数', value: (row) => Math.max(0, row.attempts - 1) },
        { key: 'error', label: '错误信息', render: (row) => <span className="break-all">{row.error || '—'}</span> },
        { key: 'delivered_at', label: '投递时间', render: (row) => displayTime(row.delivered_at) },
        { key: 'created_at', label: '入队时间', render: (row) => displayTime(row.created_at) },
    ];

    return <div className="grid gap-3">
        <Button variant="secondary" className="w-fit" disabled={resource.loading} onClick={resource.refresh}>
            <RefreshCw size={14} aria-hidden="true" />刷新投递日志</Button>
        <ResourceError resource={resource} />
        <DataTable label="投递日志" rows={resource.data?.data?.items ?? []} columns={columns} loading={resource.loading} searchable={false}
            emptyTitle="暂无投递记录" emptyDescription="触发订阅事件或使用「测试推送」后，投递结果会显示在这里。" />
        <Pagination meta={resource.data?.meta} onChange={setPage} />
    </div>;
}

export default function WebhooksTab() {
    const { user } = useAuth();
    return user?.id ? <Webhooks key={`${user.tenant_id}:${user.id}`} /> : null;
}

function Webhooks() {
    const list = useIntegrationList((params, signal) => api(`${MES_API}/settings/webhooks?${params}`, { signal, cache: 'no-store' }));
    const { data, resource, busy } = list;
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [selected, setSelected] = useState(null);
    const [draft, setDraft] = useState(null);
    function saveAllowlist() {
        const entries = (draft ?? data.allowlist.join('\n')).split(/\r?\n/).map((entry) => entry.trim()).filter(Boolean);
        list.submit(() => api(`${MES_API}/settings/webhooks/allowlist`, { method: 'PUT', body: { entries } }),
            () => setDraft(null), false, 'allowlist');
    }

    const edit = (row) => { list.clear(); setEditing(row); };
    const toggle = (row) => list.submit(() => api(`${MES_API}/settings/webhooks/${row.id}/toggle`, { method: 'POST' }));
    const test = (row) => list.submit(() => api(`${MES_API}/settings/webhooks/${row.id}/test`, { method: 'POST' }));
    const testHint = (row) => busy ? '正在处理，请稍候。' : !row.is_active ? '请先启用此 Webhook 再测试推送。' : undefined;
    const createDisabled = !data || busy || Boolean(list.secret);
    useWorkbenchCommands([
        { id: 'settings:webhooks:create', group: 'Webhook 回调', title: '新建 Webhook', icon: Plus, shortcut: 'n', disabled: createDisabled, run: () => edit({}) },
        { id: 'settings:webhooks:refresh', group: 'Webhook 回调', title: '刷新 Webhook 列表', icon: RefreshCw, shortcut: 'r',
            disabled: busy || resource.loading, run: resource.refresh },
    ]);
    const rowMenu = (row) => [
        { label: row.name },
        { t: '编辑', Icon: Pencil, r: '双击', disabled: busy, onClick: () => edit(row) },
        { t: row.is_active ? '停用' : '启用', Icon: Power, disabled: busy, onClick: () => toggle(row) },
        { t: '测试推送', Icon: Send, disabled: busy || !row.is_active, title: testHint(row), onClick: () => test(row) },
        { t: '投递日志', Icon: History, disabled: busy, onClick: () => setSelected(row) },
        '-',
        { t: '删除', Icon: Trash2, danger: true, disabled: busy, onClick: () => { list.clear(); setDeleting(row); } },
    ];

    const columns = [
        { key: 'name', label: '名称' },
        { key: 'url', label: '回调地址', render: (row) => <span className="mes-mono block max-w-xs break-all">{row.url}</span> },
        { key: 'events', label: '订阅事件', numeric: true, value: (row) => row.events.length, render: (row) => <Badge tone="teal">{row.events.length} 项</Badge> },
        { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
        { key: 'last_triggered_at', label: '最近触发', render: (row) => displayTime(row.last_triggered_at) },
        { key: 'deliveries_count', label: '投递次数', numeric: true },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            <Button variant="secondary" disabled={busy} onClick={() => edit(row)}>编辑</Button>
            <Button variant="secondary" disabled={busy} onClick={() => toggle(row)}>{row.is_active ? '停用' : '启用'}</Button>
            <Button variant="secondary" disabled={busy || !row.is_active} title={testHint(row)} onClick={() => test(row)}>测试推送</Button>
            <Button variant="ghost" disabled={busy} onClick={() => setSelected(row)}>投递日志</Button>
            <Button variant="ghost" disabled={busy} onClick={() => { list.clear(); setDeleting(row); }}>删除</Button>
        </div> },
    ];

    return <div className="mes-stack">
        <Card className="grid gap-3" title="Webhook 通知" actions={<Button disabled={createDisabled} title="新建 Webhook（N）"
            onClick={() => edit({})}><Plus size={15} aria-hidden="true" />新建 Webhook</Button>}>
            <IntegrationToolbar list={list} label="搜索 Webhook 名称或 URL" secretLabel="签名密钥" showError={!editing && !deleting} />
            <DataTable label="Webhook 列表" rows={data?.items ?? []} columns={columns} loading={resource.loading} searchable={false}
                rowMenu={rowMenu} onRowOpen={(row) => { if (!busy) edit(row); }}
                emptyTitle="暂无 Webhook" emptyDescription="新建 Webhook，把生产事件实时推送到外部系统。" />
            <Pagination meta={resource.data?.meta} onChange={list.setPage} />
        </Card>
        {data?.can_edit_allowlist === true && <Card className="grid gap-3" title="内网白名单">
            <label className="mes-field">每行填写一条 CIDR 网段、IP 地址或主机名
                <textarea className="mes-input" rows={4} name="entries" disabled={busy} value={draft ?? data.allowlist.join('\n')}
                    onChange={(event) => { setDraft(event.target.value); if (list.feedbackScope === 'allowlist') list.clear(); }} />
            </label>
            <p className="mes-muted">清空后禁止所有内网推送。回环地址、链路本地地址和云元数据地址始终禁止访问。</p>
            {list.feedbackScope === 'allowlist' && list.error && <InlineAlert tone="danger">{list.error}</InlineAlert>}
            {list.feedbackScope === 'allowlist' && list.notice && <InlineAlert tone="ok">{list.notice}</InlineAlert>}
            <Button disabled={busy || resource.loading} className="w-fit" onClick={saveAllowlist}>保存内网白名单</Button>
        </Card>}
        <AnimatedModal open={Boolean(editing)} busy={busy} title={editing?.id ? '编辑 Webhook' : '新建 Webhook'} size="lg"
            onClose={() => { if (!busy) { list.clear(); setEditing(null); } }}>
            {editing && <WebhookForm hook={editing} events={data?.events ?? []} list={list} onClose={() => setEditing(null)} />}
        </AnimatedModal>
        <AnimatedModal open={Boolean(selected)} title={`投递日志 · ${selected?.name ?? ''}`} size="xl" onClose={() => setSelected(null)}>
            {selected && <Deliveries selected={selected} events={data?.events ?? []} />}
        </AnimatedModal>
        <ConfirmDialog open={Boolean(deleting)} title="删除 Webhook" confirmLabel="确认删除" busy={busy} destructive
            onCancel={() => { list.clear(); setDeleting(null); }}
            onConfirm={() => list.submit(() => api(`${MES_API}/settings/webhooks/${deleting.id}`, { method: 'DELETE' }), () => setDeleting(null), true)}>
            <p>确认删除「{deleting?.name}」并停止后续推送吗？</p>
            {list.error && <InlineAlert tone="danger">{list.error}</InlineAlert>}
        </ConfirmDialog>
    </div>;
}
