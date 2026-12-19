import React, { useState } from 'react';
import { RefreshCw, RotateCcw, Search } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { ResourceError, useSettingsResource, validationMessage } from './CapabilitiesSettings.jsx';

export default function TrashTab() {
    const { user } = useAuth();
    return <TrashList key={`${user?.tenant_id}:${user?.id}`} />;
}

function TrashList() {
    const [type, setType] = useState('');
    const [query, setQuery] = useState('');
    const [pending, setPending] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const params = new URLSearchParams();
    if (type) params.set('type', type);
    if (query) params.set('q', query);
    const resource = useSettingsResource(params.size ? `trash?${params}` : 'trash');
    const data = resource.data?.data;
    const counts = Object.entries(data?.counts ?? {}).filter(([, count]) => count > 0);
    const total = counts.reduce((sum, [, count]) => sum + count, 0);

    async function restore() {
        if (!pending || busy) return;
        setBusy(true);
        setError('');
        try {
            await api(`${MES_API}/settings/trash/${pending.type}/${pending.id}/restore`, { method: 'POST' });
            setNotice(`已恢复「${pending.label}」及随其删除的关联记录。`);
            setPending(null);
            resource.refresh();
        } catch (failure) {
            setError(failure.status === 404 ? '该记录已恢复或不再可用，请刷新列表。' : validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    const ask = (row) => {
        setNotice('');
        setError('');
        setPending(row);
    };
    useWorkbenchCommands([
        { id: 'settings:trash:refresh', group: '回收站', title: '刷新回收站', icon: RefreshCw, shortcut: 'r',
            disabled: busy || resource.loading, run: resource.refresh },
    ]);

    const columns = [
        { key: 'type_label', label: '实体类型', render: (row) => <Badge tone="teal">{row.type_label}</Badge> },
        { key: 'label', label: '对象名称或标识' },
        { key: 'deleted_by', label: '删除人', value: (row) => row.deleted_by || '—' },
        { key: 'deleted_at', label: '删除时间', render: (row) => row.deleted_at
            ? new Date(row.deleted_at).toLocaleString('zh-CN', { hour12: false }) : '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => (
            <Button variant="secondary" disabled={busy || resource.loading} onClick={() => ask(row)}>恢复</Button>
        ) },
    ];

    return <Card title="回收站" actions={<Button variant="secondary" title="刷新（R）" disabled={busy || resource.loading} onClick={resource.refresh}>
        <RefreshCw size={14} aria-hidden="true" />刷新</Button>}>
        <div className="mes-stack">
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                event.preventDefault();
                const next = new FormData(event.currentTarget).get('q').trim();
                if (next === query) resource.refresh();
                setQuery(next);
                setNotice('');
            }}>
                <Input name="q" type="search" label="搜索回收站" placeholder="对象名称、标识或删除人" maxLength={120} />
                <Button type="submit" disabled={busy}><Search size={14} aria-hidden="true" />搜索</Button>
            </form>
            <div className="flex flex-wrap gap-1.5" role="group" aria-label="按实体类型筛选">
                {[['', total], ...counts].map(([key, count]) => (
                    <button key={key} type="button" className="ws-chip" aria-pressed={type === key}
                        disabled={busy} onClick={() => { setType(key); setNotice(''); }}>
                        {key ? data.type_labels[key] : '全部'} <span className="mes-count">{count}</span>
                    </button>
                ))}
            </div>
            {type && data && !data.counts[type] && <p className="mes-muted">此类型已无记录，请选择“全部”查看其他类型。</p>}
            <ResourceError resource={resource} />
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            {data?.items.length === 100 && <p className="mes-muted">仅显示最近删除的 100 条匹配记录，请缩小搜索范围。</p>}
            <DataTable label="已删除记录" rows={data?.items ?? []} columns={columns} searchable={false}
                rowKey={(row) => `${row.type}:${row.id}`} loading={resource.loading}
                rowMenu={(row) => [{ label: `${row.type_label} · ${row.label}` },
                    { t: '恢复', Icon: RotateCcw, r: '双击', disabled: busy || resource.loading, onClick: () => ask(row) }]}
                onRowOpen={(row) => { if (!busy && !resource.loading) ask(row); }}
                emptyTitle="回收站为空" emptyDescription={type || query ? '调整类型或搜索条件后再试。' : '删除的主数据会在这里保留，可随时恢复。'} />
        </div>
        <ConfirmDialog open={Boolean(pending)} title="恢复记录" confirmLabel="确认恢复" busy={busy}
            onCancel={() => setPending(null)} onConfirm={restore}>
            <p>确认恢复「{pending?.label}」吗？随该记录一起删除的关联子记录也会一并恢复。</p>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        </ConfirmDialog>
    </Card>;
}
