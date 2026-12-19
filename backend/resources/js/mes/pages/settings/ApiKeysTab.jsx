import React, { useState } from 'react';
import { KeyRound, Pencil, Plus, Power, RefreshCw, Trash2 } from 'lucide-react';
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
import { useAuth } from '../../lib/auth.jsx';
import { displayTime, IntegrationToolbar, useIntegrationList } from './WebhooksTab.jsx';

function localExpiry(value) {
    if (!value) return '';
    const instant = new Date(value);
    return new Date(instant.getTime() - instant.getTimezoneOffset() * 60_000).toISOString().slice(0, 19).replace(/:00$/, '');
}

function ApiKeyForm({ item, list, onClose }) {
    const configs = list.data?.integration_configs ?? [];
    const originalExpiry = localExpiry(item.expires_at);
    const missing = item.integration_config_id && !configs.some((config) => config.id === item.integration_config_id);

    function save(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const expiry = fields.get('expires_at').replace(/\.000$/, '');
        const ips = fields.get('ip_allowlist').split(/\r?\n/).map((ip) => ip.trim()).filter(Boolean);
        const body = {
            name: fields.get('name').trim(), scopes: fields.getAll('scopes'), is_active: fields.has('is_active'),
            ip_allowlist: ips.length ? ips : null,
            expires_at: expiry === originalExpiry ? item.expires_at ?? null : expiry ? new Date(expiry).toISOString() : null,
        };
        if (fields.has('integration_config_id')) {
            const configId = fields.get('integration_config_id');
            if (configId !== 'unchanged') body.integration_config_id = configId ? Number(configId) : null;
        }

        list.submit(() => item.id
            ? api(`${MES_API}/settings/api-keys/${item.id}`, { method: 'PATCH', body })
            : api(`${MES_API}/settings/api-keys`, { method: 'POST', body }), (result) => {
            if (result.plaintext_key) list.setSecret(result.plaintext_key);
            onClose();
        });
    }

    return <form onSubmit={save}>
        <fieldset disabled={list.busy} className="grid gap-3">
            <Input name="name" label="密钥名称" required maxLength={120} defaultValue={item.name} />
            {(configs.length > 0 || Boolean(missing)) && <Select label="关联 ERP 集成" name="integration_config_id"
                defaultValue={missing ? 'unchanged' : item.integration_config_id ?? ''}>
                <option value="">不关联</option>
                {missing && <option value="unchanged">{item.integration_config_name || '原关联集成'}（不可用，保留关联）</option>}
                {configs.map((config) => <option key={config.id} value={config.id}>{config.system_name}</option>)}
            </Select>}
            <fieldset className="grid gap-2 rounded-md border border-slate-200 p-3">
                <legend className="px-1 font-semibold">授权范围（至少选择一项）</legend>
                {list.data?.scopes?.map(({ value, label, description }) => <label key={value} className="flex items-start gap-2">
                    <input type="checkbox" name="scopes" value={value} defaultChecked={item.scopes?.includes(value)} />
                    <span>{label}<span className="mes-muted block text-sm">{description}</span></span>
                </label>)}
            </fieldset>
            <label className="mes-field">IP 白名单（每行一个 IP 地址，留空允许任意来源）
                <textarea className="mes-input" name="ip_allowlist" rows={3} defaultValue={item.ip_allowlist?.join('\n') ?? ''} />
            </label>
            <Input type="datetime-local" step="1" name="expires_at" label="过期时间" defaultValue={originalExpiry}
                hint="使用本地时间，留空表示永不过期。" />
            <label className="flex items-center gap-2"><input type="checkbox" name="is_active" defaultChecked={item.is_active ?? true} />启用密钥</label>
            {item.id && <p className="mes-muted">停用密钥会同时停用关联的 Webhook，重新启用密钥后需单独启用这些推送。</p>}
            {list.error && <InlineAlert tone="danger">{list.error}</InlineAlert>}
            <Button type="submit">保存密钥</Button>
        </fieldset>
    </form>;
}

export default function ApiKeysTab() {
    const { user } = useAuth();
    return user?.id ? <ApiKeys key={`${user.tenant_id}:${user.id}`} /> : null;
}

function ApiKeys() {
    const list = useIntegrationList((params, signal) => api(`${MES_API}/settings/api-keys?${params}`, { signal, cache: 'no-store' }));
    const { data, busy, resource } = list;
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const scopeLabels = new Map(data?.scopes?.map(({ value, label }) => [value, label]));
    const edit = (row) => { list.clear(); setEditing(row); };
    const toggle = (row) => list.submit(() => api(`${MES_API}/settings/api-keys/${row.id}/toggle`, { method: 'POST' }));
    const createDisabled = !data || busy || Boolean(list.secret);
    useWorkbenchCommands([
        { id: 'settings:api-keys:create', group: 'API 密钥', title: '新建 API 密钥', icon: Plus, shortcut: 'n', disabled: createDisabled, run: () => edit({}) },
        { id: 'settings:api-keys:refresh', group: 'API 密钥', title: '刷新 API 密钥列表', icon: RefreshCw, shortcut: 'r',
            disabled: busy || resource.loading, run: resource.refresh },
    ]);
    const rowMenu = (row) => [
        { label: `${row.name} · ${row.key_prefix}…` },
        { t: '编辑', Icon: Pencil, r: '双击', disabled: busy, onClick: () => edit(row) },
        { t: row.is_active ? '停用' : '启用', Icon: Power, disabled: busy, onClick: () => toggle(row) },
        '-',
        { t: '吊销删除', Icon: Trash2, danger: true, disabled: busy, onClick: () => { list.clear(); setDeleting(row); } },
    ];
    const columns = [
        { key: 'name', label: '名称' },
        { key: 'key_prefix', label: '密钥前缀', render: (row) => <code className="mes-mono">{row.key_prefix}…</code> },
        { key: 'integration_config_name', label: '关联 ERP 集成' },
        { key: 'scopes', label: '授权范围', value: (row) => row.scopes.map((scope) => scopeLabels.get(scope) ?? scope).join('、'),
            render: (row) => <div className="flex flex-wrap gap-1">
            {row.scopes.map((scope) => <Badge key={scope} tone="teal">{scopeLabels.get(scope) ?? scope}</Badge>)}
        </div> },
        { key: 'ip_allowlist', label: 'IP 白名单', value: (row) => row.ip_allowlist?.join('、') || '不限来源' },
        { key: 'expires_at', label: '过期时间', render: (row) => <>
            {row.expires_at ? displayTime(row.expires_at) : '永不过期'} {row.is_expired && <Badge tone="danger">已过期</Badge>}
        </> },
        { key: 'last_used_at', label: '最近使用', render: (row) => displayTime(row.last_used_at) },
        { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            <Button variant="secondary" disabled={busy} onClick={() => edit(row)}>编辑</Button>
            <Button variant="secondary" disabled={busy} title={row.is_active ? '同时停用关联的 Webhook' : '仅启用密钥'}
                onClick={() => toggle(row)}>
                {row.is_active ? '停用' : '启用'}
            </Button>
            <Button variant="ghost" disabled={busy} onClick={() => { list.clear(); setDeleting(row); }}>吊销删除</Button>
        </div> },
    ];

    return <Card className="grid gap-3" title="API 密钥" actions={<Button disabled={createDisabled} title="新建 API 密钥（N）"
        onClick={() => edit({})}><KeyRound size={15} aria-hidden="true" />新建 API 密钥</Button>}>
        <IntegrationToolbar list={list} label="搜索密钥名称或前缀" secretLabel="明文密钥" showError={!editing && !deleting} />
        <DataTable label="API 密钥列表" rows={data?.items ?? []} columns={columns} loading={resource.loading} searchable={false}
            rowMenu={rowMenu} onRowOpen={(row) => { if (!busy) edit(row); }}
            emptyTitle="暂无 API 密钥" emptyDescription="新建 API 密钥，供 ERP 或其他系统按授权范围访问 OpenMES。" />
        <Pagination meta={resource.data?.meta} onChange={list.setPage} />
        <AnimatedModal open={Boolean(editing)} busy={busy} title={editing?.id ? '编辑 API 密钥' : '新建 API 密钥'} size="lg"
            onClose={() => { if (!busy) { list.clear(); setEditing(null); } }}>
            {editing && <ApiKeyForm item={editing} list={list} onClose={() => setEditing(null)} />}
        </AnimatedModal>
        <ConfirmDialog open={Boolean(deleting)} title="吊销并删除 API 密钥" confirmLabel="确认吊销删除" busy={busy} destructive
            onCancel={() => { list.clear(); setDeleting(null); }}
            onConfirm={() => list.submit(() => api(`${MES_API}/settings/api-keys/${deleting.id}`, { method: 'DELETE' }), () => setDeleting(null), true)}>
            <p>确认吊销并删除「{deleting?.name}」吗？使用该密钥的集成将无法访问，关联的 Webhook 也会停用。</p>
            {list.error && <InlineAlert tone="danger">{list.error}</InlineAlert>}
        </ConfirmDialog>
    </Card>;
}
