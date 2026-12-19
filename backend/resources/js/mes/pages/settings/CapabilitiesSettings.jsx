import React, { useRef, useState } from 'react';
import { Pencil, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';

const endpoint = `${MES_API}/settings`;
export const validationMessage = (failure, fallback = '操作失败，请重试。') =>
    Object.values(failure?.details?.errors ?? {}).flat().filter(Boolean).join('；') || failure?.message || fallback;

export function useSettingsResource(path, enabled = true) {
    const { user } = useAuth();
    return usePolledResource(({ signal }) => api(`${endpoint}/${path}`, { signal, cache: 'no-store' }), {
        deps: [user?.id, user?.tenant_id, path], enabled: Boolean(user?.id && enabled), intervalMs: 0,
    });
}

export function ResourceError({ resource }) {
    return resource.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={resource.refresh}>重试</Button>}>{resource.error.message}</InlineAlert>;
}

export function CheckOptions({ title, options, selected, onChange }) {
    return <fieldset className="grid gap-2 rounded-md border border-slate-200 p-3">
        <legend className="px-1 font-semibold">{title}</legend>
        <div className="mes-check-grid">{options.length ? options.map(([value, label]) => <label key={value} className="mes-check-pill">
            <input type="checkbox" checked={selected.includes(value)} onChange={(event) => onChange(event.target.checked
                ? [...selected, value] : selected.filter((id) => id !== value))} />{label}
        </label>) : <span className="text-sm mes-muted">暂无可选项</span>}</div>
    </fieldset>;
}

function useCapabilityWrite(resource) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    function clear() {
        setError('');
        setNotice('');
    }
    async function submit(request, message, onSaved) {
        if (busy) return;
        setBusy(true);
        clear();
        try {
            await request();
            onSaved?.();
            setNotice(message);
            resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return { busy, error, notice, clear, submit };
}

export function CraftCatalog() {
    const resource = useSettingsResource('crafts');
    const items = resource.data?.data?.items ?? [];
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const write = useCapabilityWrite(resource);

    function save(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const body = { name: fields.get('name').trim(), description: fields.get('description').trim() || null };
        write.submit(() => editing.id
            ? api(`${endpoint}/crafts/${editing.id}`, { method: 'PATCH', body })
            : api(`${endpoint}/crafts`, { method: 'POST', body }), '特殊技能已保存。', () => setEditing(null));
    }

    const edit = (row) => { write.clear(); setEditing(row); };
    useWorkbenchCommands([
        { id: 'settings:crafts:create', group: '特殊技能库', title: '新增特殊技能', icon: Plus, shortcut: 'n',
            disabled: !resource.data || write.busy, run: () => edit({}) },
        { id: 'settings:crafts:refresh', group: '特殊技能库', title: '刷新特殊技能库', icon: RefreshCw, shortcut: 'r', run: resource.refresh },
    ]);
    const columns = [
        { key: 'name', label: '名称' },
        { key: 'description', label: '适用说明', value: (row) => row.description || '—' },
        { key: 'user_count', label: '持有人数', numeric: true },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
            <Button variant="secondary" disabled={write.busy} onClick={() => edit(row)}>编辑</Button>
            <Button variant="ghost" disabled={write.busy} onClick={() => { write.clear(); setDeleting(row); }}>删除</Button>
        </div> },
    ];
    return <Card title="特殊技能库" className="grid gap-3" actions={<Button disabled={!resource.data || write.busy} title="新增特殊技能（N）"
        onClick={() => edit({})}><Plus size={15} aria-hidden="true" />新增特殊技能</Button>}>
        <ResourceError resource={resource} />
        {write.error && !editing && !deleting && <InlineAlert tone="danger">{write.error}</InlineAlert>}
        {write.notice && <InlineAlert tone="ok">{write.notice}</InlineAlert>}
        {resource.data && !items.length ? <InlineAlert title="尚未录入特殊技能">
            <p>可载入电装接线、氩弧焊、气密氦检和耐压测试，也可新增车间所需的技能。</p>
            <Button disabled={write.busy} onClick={() => write.submit(
                () => api(`${endpoint}/crafts/presets`, { method: 'POST' }), '常用车间特殊技能已载入。',
            )}>一键载入常用车间特殊技能</Button>
        </InlineAlert> : <DataTable label="特殊技能库" rows={items} columns={columns} loading={resource.loading} searchable={false}
            rowMenu={(row) => [{ label: row.name },
                { t: '编辑', Icon: Pencil, r: '双击', disabled: write.busy, onClick: () => edit(row) }, '-',
                { t: '删除', Icon: Trash2, danger: true, disabled: write.busy, onClick: () => { write.clear(); setDeleting(row); } }]}
            onRowOpen={(row) => { if (!write.busy) edit(row); }} />}
        <AnimatedModal open={Boolean(editing)} title={editing?.id ? '编辑特殊技能' : '新增特殊技能'} onClose={() => {
            if (write.busy) return;
            write.clear();
            setEditing(null);
        }}>
            {editing && <form className="grid gap-3" onSubmit={save}>
                <Input name="name" label="名称" required maxLength={100} defaultValue={editing.name} disabled={write.busy} />
                <Input name="description" label="适用说明" maxLength={255} defaultValue={editing.description} disabled={write.busy} />
                {write.error && <InlineAlert tone="danger">{write.error}</InlineAlert>}
                <Button type="submit" disabled={write.busy}>保存特殊技能</Button>
            </form>}
        </AnimatedModal>
        <ConfirmDialog open={Boolean(deleting)} title="删除特殊技能" destructive busy={write.busy} onCancel={() => { write.clear(); setDeleting(null); }}
            onConfirm={() => write.submit(() => api(`${endpoint}/crafts/${deleting.id}`, { method: 'DELETE' }), '特殊技能已删除。', () => setDeleting(null))}>
            <p>确认删除「{deleting?.name}」吗？</p>
            {write.error && <InlineAlert tone="danger">{write.error}</InlineAlert>}
        </ConfirmDialog>
    </Card>;
}

export function CertificationsSettings() {
    const expiry = useRef(null);
    const [editing, setEditing] = useState(null);
    const [filterUserId, setFilterUserId] = useState('');
    const query = filterUserId.trim() ? `certifications?user_id=${encodeURIComponent(filterUserId.trim())}` : 'certifications';
    const resource = useSettingsResource(query);
    const peopleResource = useSettingsResource('people');
    const people = peopleResource.data?.data ?? [];
    const [userId, setUserId] = useState('');
    const [certCode, setCertCode] = useState('');
    const [certName, setCertName] = useState('');
    const [certNo, setCertNo] = useState('');
    const [validUntil, setValidUntil] = useState('');
    const [pendingDelete, setPendingDelete] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    function fillCertificate(row) {
        setEditing(row);
        setUserId(row ? String(row.user_id) : '');
        setCertCode(row?.cert_code ?? '');
        setCertName(row?.cert_name ?? '');
        setCertNo(row?.cert_no ?? '');
        setValidUntil(row?.valid_until ?? '');
        setError('');
        setNotice('');
        if (row) expiry.current?.focus();
    }

    async function saveCert(event) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await api(`${endpoint}/certifications`, {
                method: 'POST',
                body: {
                    user_id: Number(userId),
                    cert_code: certCode.trim(),
                    cert_name: certName.trim(),
                    cert_no: certNo.trim() || null,
                    valid_until: validUntil,
                },
            });
            fillCertificate(null);
            setNotice('资质证书已保存。');
            resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    async function confirmDelete() {
        if (!pendingDelete || busy) return;
        setBusy(true);
        setError('');
        try {
            await api(`${endpoint}/certifications/${pendingDelete.id}`, { method: 'DELETE' });
            if (editing?.id === pendingDelete.id) fillCertificate(null);
            setPendingDelete(null);
            setNotice('资质证书已删除。');
            resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    const today = new Date();
    const todayStr = resource.data?.meta?.factory_date ?? [today.getFullYear(), today.getMonth() + 1, today.getDate()]
        .map((value) => String(value).padStart(2, '0')).join('-');
    const isValid = (row) => String(row.valid_until ?? '') >= todayStr;
    const personOptions = people.map((person) => ({ value: String(person.id), label: `${person.name} (${person.username} · #${person.id})` }));
    if (editing && !personOptions.some((item) => item.value === userId)) {
        personOptions.push({ value: userId, label: editing.user_name || `员工 #${userId}` });
    }
    const columns = [
        { key: 'user_name', label: '员工姓名', render: (row) => row.user_name ? `${row.user_name} (${row.username ?? ''}) · #${row.user_id}` : `#${row.user_id}` },
        { key: 'cert_code', label: '资质代码', render: (row) => <span className="mes-mono">{row.cert_code}</span> },
        { key: 'cert_name', label: '资质名称' },
        { key: 'cert_no', label: '证书编号', value: (row) => row.cert_no ?? '—', render: (row) => <span className="mes-mono">{row.cert_no ?? '—'}</span> },
        { key: 'valid_until', label: '有效期至', numeric: true },
        { key: 'status', label: '状态', value: (row) => isValid(row) ? '有效' : '已过期', render: (row) => {
            const valid = isValid(row);
            return <Badge tone={valid ? 'ok' : 'danger'}>{valid ? '有效' : '已过期'}</Badge>;
        } },
        { key: 'actions', label: '操作', sortable: false, render: (row) => (
            <div className="mes-button-row">
                <Button variant="secondary" disabled={busy} onClick={() => fillCertificate(row)}>编辑/续期</Button>
                <Button variant="ghost" disabled={busy} onClick={() => { setError(''); setPendingDelete(row); }}>删除</Button>
            </div>
        ) },
    ];

    return <div className="mes-stack">
        <ResourceError resource={resource} />
        <ResourceError resource={peopleResource} />
        {error && !pendingDelete && <InlineAlert tone="danger">{error}</InlineAlert>}
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <Card title="录入 / 更新人员资质证书">
            <form onSubmit={saveCert} className="grid gap-3">
                <Button variant="secondary" className="w-fit" disabled={busy || Boolean(editing)} onClick={() => {
                    setCertCode('electrician');
                    setCertName('电工证');
                }}>填入：电工证（electrician）</Button>
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    {peopleResource.loading || personOptions.length > 0 ? (
                        <Select label="员工" required disabled={busy || peopleResource.loading || Boolean(editing)} value={userId} onChange={(event) => setUserId(event.target.value)}
                            options={[{ value: '', label: '请选择员工' }, ...personOptions]} />
                    ) : (
                        <Input label="员工用户 ID" type="number" min="1" required disabled={busy} value={userId} onChange={(event) => setUserId(event.target.value)} />
                    )}
                    <Input label="资质代码" maxLength={64} required disabled={busy || Boolean(editing)} placeholder="electrician" value={certCode} onChange={(event) => setCertCode(event.target.value)} />
                    <Input label="资质名称" maxLength={100} required disabled={busy} placeholder="电工证" value={certName} onChange={(event) => setCertName(event.target.value)} />
                    <Input label="证书编号（可选）" maxLength={100} disabled={busy} value={certNo} onChange={(event) => setCertNo(event.target.value)} />
                    <Input ref={expiry} label="有效期至" type="date" required disabled={busy} value={validUntil} onChange={(event) => setValidUntil(event.target.value)} />
                </div>
                <div className="mes-button-row">
                    <Button type="submit" disabled={busy || peopleResource.loading}><Plus size={15} aria-hidden="true" />{busy ? '保存中…' : '保存资质证书'}</Button>
                    {editing && <Button variant="secondary" disabled={busy} onClick={() => fillCertificate(null)}>取消编辑</Button>}
                </div>
            </form>
        </Card>
        <Card title="人员资质证书名册" actions={peopleResource.loading || personOptions.length > 0 ? (
            <Select aria-label="按员工筛选" value={filterUserId} onChange={(event) => setFilterUserId(event.target.value)}
                options={[{ value: '', label: '全部员工' }, ...personOptions]} />
        ) : (
            <Input aria-label="按员工 ID 筛选" placeholder="按员工 ID 筛选" type="number" min="1"
                value={filterUserId} onChange={(event) => setFilterUserId(event.target.value)} />
        )}>
            <DataTable label="人员资质证书名册" columns={columns} rows={resource.data?.data ?? []} loading={resource.loading} searchable={false}
                rowMenu={(row) => [{ label: `${row.user_name ?? `#${row.user_id}`} · ${row.cert_name}` },
                    { t: '编辑/续期', Icon: Pencil, r: '双击', disabled: busy, onClick: () => fillCertificate(row) }, '-',
                    { t: '删除', Icon: Trash2, danger: true, disabled: busy, onClick: () => { setError(''); setPendingDelete(row); } }]}
                onRowOpen={(row) => { if (!busy) fillCertificate(row); }}
                emptyTitle="暂无资质证书" emptyDescription="在上方录入员工的特种作业资质，工位终端会按工序要求核对有效证书。" />
        </Card>
        <ConfirmDialog open={Boolean(pendingDelete)} title="删除资质证书" onCancel={() => { setPendingDelete(null); setError(''); }} onConfirm={confirmDelete} busy={busy} destructive>
            <p>确认删除员工 {pendingDelete?.user_name ?? `#${pendingDelete?.user_id}`} 的「{pendingDelete?.cert_name}（{pendingDelete?.cert_code}）」资质记录吗？</p>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        </ConfirmDialog>
    </div>;
}

