import React, { useId, useState } from 'react';
import { Plus } from 'lucide-react';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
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
export const grantOptions = [
    ['execution.operate', '逐台生产作业'], ['execution.material_sign', '产线物料签收'],
    ['execution.engineer', '工艺路线与工程审批'], ['execution.quality', '巡检、返工与质量审批'],
    ['execution.fqc', '成品逐台放行'], ['execution.supervise', '生产监督'], ['execution.ship', '成品发运'], ['execution.device', '设备测试'],
];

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
        {options.length ? options.map(([value, label]) => <label key={value} className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={selected.includes(value)} onChange={(event) => onChange(event.target.checked
                ? [...selected, value] : selected.filter((id) => id !== value))} />{label}
        </label>) : <span className="text-sm mes-muted">暂无可选项</span>}
    </fieldset>;
}

const itemOptions = (items) => items.map(({ id, name }) => [id, name]);
const itemNames = (items) => items.map(({ name }) => name).join('、') || '—';
export const mergeSelections = (current, additions) => [...new Set([...current, ...additions])];

export function CapabilityPackTemplate({ packs, onApply }) {
    const [selected, setSelected] = useState([]);
    const [applied, setApplied] = useState(false);
    const selectedPacks = packs.filter((pack) => selected.includes(pack.id));

    function apply() {
        onApply({
            role_ids: selectedPacks.flatMap((pack) => pack.role_ids),
            execution_grants: selectedPacks.flatMap((pack) => pack.execution_grants),
            craft_ids: selectedPacks.flatMap((pack) => pack.craft_ids),
        });
        setSelected([]);
        setApplied(true);
    }

    return <div className="grid gap-2">
        <CheckOptions title="快速套用岗位能力包（可选）" options={itemOptions(packs)} selected={selected} onChange={setSelected} />
        <div><Button variant="secondary" disabled={!selectedPacks.length} onClick={apply}>一键套用岗位能力包</Button></div>
        {applied && <p role="status" className="mes-muted">已套用模板，可继续单独勾选或取消下列权限与小能力。</p>}
    </div>;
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
            onSaved();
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

function MemberCraftEditor({ member, crafts, busy, error, onSave }) {
    const [ids, setIds] = useState(member.craft_ids);
    return <form className="grid gap-3" onSubmit={(event) => { event.preventDefault(); onSave(ids); }}>
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        <fieldset disabled={busy}>
            <CheckOptions title="个人小能力" options={itemOptions(crafts)} selected={ids} onChange={setIds} />
        </fieldset>
        <Button type="submit" disabled={busy}>{busy ? '正在保存…' : '保存小能力'}</Button>
    </form>;
}

function BatchCraftForm({ crafts, packs, userIds, write, onSaved }) {
    const [mode, setMode] = useState('add');
    const [craftIds, setCraftIds] = useState([]);
    const [packIds, setPackIds] = useState([]);
    const hasSelection = craftIds.length > 0 || packs.some((pack) => packIds.includes(pack.id) && pack.craft_ids.length > 0);
    const clearsCrafts = mode === 'replace' && !hasSelection;

    function apply(event) {
        event.preventDefault();
        if (!hasSelection && !clearsCrafts) return;
        const body = { user_ids: userIds, mode, craft_ids: craftIds, capability_pack_ids: packIds };
        write.submit(() => api(`${endpoint}/user-crafts/batch`, { method: 'POST', body }), '员工小能力已批量更新。', onSaved);
    }

    return <form className="grid gap-3" onSubmit={apply}>
        <fieldset disabled={write.busy} className="grid gap-3">
            <legend className="font-semibold">批量配置小能力</legend>
            <Select label="操作模式" value={mode} onChange={(event) => setMode(event.target.value)}
                options={[{ value: 'add', label: '追加赋予' }, { value: 'replace', label: '覆盖替换' }, { value: 'remove', label: '批量移除' }]} />
            <CheckOptions title="套用岗位能力包（仅提取小能力）" options={itemOptions(packs)} selected={packIds} onChange={setPackIds} />
            <CheckOptions title="直接勾选小能力" options={itemOptions(crafts)} selected={craftIds} onChange={setCraftIds} />
            {mode === 'replace' && <p className="mes-muted">所选员工的原有小能力将全部替换。未选任何小能力时会清空现有小能力。</p>}
        </fieldset>
        <div><Button type="submit" variant={clearsCrafts ? 'danger' : 'primary'} disabled={write.busy || (!hasSelection && !clearsCrafts)}>
            {write.busy ? '正在更新…' : clearsCrafts ? '清空所选员工的小能力' : '批量更新小能力'}
        </Button></div>
    </form>;
}

const emptyFilters = { line_id: '', craft_id: '', q: '' };

function MemberCrafts() {
    const [filters, setFilters] = useState(emptyFilters);
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState([]);
    const [member, setMember] = useState(null);
    const params = new URLSearchParams(Object.entries(filters).filter(([, value]) => value));
    const resource = useSettingsResource(params.size ? `user-crafts?${params}` : 'user-crafts');
    const { items = [], crafts = [], lines = [], packs = [] } = resource.data?.data ?? {};
    const write = useCapabilityWrite(resource);

    function filter(next) {
        setFilters(next);
        setSelected([]);
        write.clear();
    }

    const columns = [
        { key: 'selected', label: '选择', sortable: false, render: (row) => <input type="checkbox"
            aria-label={`选择员工 ${row.user_name}（${row.username}）`} checked={selected.includes(row.user_id)} disabled={write.busy}
            onChange={(event) => setSelected(event.target.checked ? [...selected, row.user_id] : selected.filter((id) => id !== row.user_id))} /> },
        { key: 'user_name', label: '员工', value: (row) => `${row.user_name}（${row.username}）` },
        { key: 'lines', label: '所属产线', value: (row) => row.lines.map(({ code, name }) => `${code} · ${name}`).join('、') || '—' },
        { key: 'crafts', label: '已具备小能力', value: (row) => itemNames(row.crafts) },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <Button variant="secondary" disabled={write.busy}
            onClick={() => { write.clear(); setMember(row); }}>配置小能力</Button> },
    ];
    const userIds = items.filter(({ user_id }) => selected.includes(user_id)).map(({ user_id }) => user_id);

    return <Card title="员工小能力" className="grid gap-3">
        <InlineAlert tone="info">普通工位按员工所属产线默认放行；仅当工序配置了「所需小能力」时，校验员工个人持有的小能力（跨工位通用）。</InlineAlert>
        <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
            event.preventDefault();
            if (write.busy) return;
            filter({ ...filters, q: search.trim() });
        }}>
            <Select label="产线" value={filters.line_id} disabled={write.busy} onChange={(event) => filter({ ...filters, line_id: event.target.value })}
                options={[{ value: '', label: '全部产线' }, ...lines.map(({ id, code, name }) => ({ value: id, label: `${code} · ${name}` }))]} />
            <Select label="小能力" value={filters.craft_id} disabled={write.busy} onChange={(event) => filter({ ...filters, craft_id: event.target.value })}
                options={[{ value: '', label: '全部小能力' }, ...crafts.map(({ id, name }) => ({ value: id, label: name }))]} />
            <Input label="搜索姓名/账号" type="search" value={search} maxLength={120} disabled={write.busy}
                onChange={(event) => setSearch(event.target.value)} />
            <Button type="submit" variant="secondary" disabled={write.busy}>搜索</Button>
            <Button variant="secondary" disabled={write.busy} onClick={() => { setSearch(''); filter(emptyFilters); }}>清除筛选</Button>
            <Button variant="secondary" disabled={write.busy} onClick={() => { setSelected([]); resource.refresh(); }}>刷新</Button>
        </form>
        <ResourceError resource={resource} />
        {!member && write.error && <InlineAlert tone="danger">{write.error}</InlineAlert>}
        {write.notice && <InlineAlert tone="ok">{write.notice}</InlineAlert>}
        <p role="status">已选 {userIds.length} 人</p>
        <DataTable label="员工小能力" rows={items} columns={columns} rowKey={(row) => row.user_id} loading={resource.loading} searchable={false} />
        {userIds.length > 0 && <BatchCraftForm crafts={crafts} packs={packs.filter((pack) => pack.is_active && pack.craft_ids.length > 0)} userIds={userIds}
            write={write} onSaved={() => setSelected([])} />}
        <AnimatedModal open={Boolean(member)} title={`配置小能力 · ${member?.user_name ?? ''}`}
            onClose={() => { if (!write.busy) { setMember(null); write.clear(); } }}>
            {member && <MemberCraftEditor key={member.user_id} member={member} crafts={crafts} busy={write.busy} error={write.error}
                onSave={(craft_ids) => write.submit(() => api(`${endpoint}/user-crafts/${member.user_id}`, { method: 'PUT', body: { craft_ids } }),
                    '员工小能力已保存。', () => setMember(null))} />}
        </AnimatedModal>
    </Card>;
}

const catalogColumns = [
    { key: 'name', label: '名称' },
    { key: 'description', label: '说明', value: (row) => row.description || '—' },
];
const craftColumns = [
    { key: 'user_count', label: '已授人数', numeric: true },
    { key: 'pack_count', label: '关联能力包', numeric: true },
];
const grantNames = new Map(grantOptions);
const packColumns = [
    { key: 'role_names', label: '包含角色', value: (row) => row.role_names.join('、') || '—' },
    { key: 'execution_grants', label: '包含执行权限', value: (row) => row.execution_grants.map((grant) => grantNames.get(grant) ?? grant).join('、') || '—' },
    { key: 'crafts', label: '包含小能力', value: (row) => itemNames(row.crafts) },
    { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '启用' : '停用'}</Badge> },
];

function CatalogForm({ item, noun, isPack, crafts, roles, busy, error, onSave }) {
    const [roleIds, setRoleIds] = useState(item.role_ids ?? []);
    const [grants, setGrants] = useState(item.execution_grants ?? []);
    const [craftIds, setCraftIds] = useState(item.craft_ids ?? []);
    const allowedRoles = roles.filter((role) => role.name.trim().toLowerCase() !== 'admin');

    function save(event) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const body = { name: String(fields.get('name')).trim(), description: String(fields.get('description')).trim() || null };
        if (isPack) Object.assign(body, {
            is_active: fields.has('is_active'), role_ids: roleIds.filter((id) => allowedRoles.some((role) => role.id === id)),
            execution_grants: grants, craft_ids: craftIds,
        });
        onSave(body);
    }

    return <form className="grid gap-3" onSubmit={save}>
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        <fieldset className="grid gap-3" disabled={busy}>
            <Input name="name" label="名称" required maxLength={100} defaultValue={item.name ?? ''} />
            <Input name="description" label="说明（可选）" maxLength={255} defaultValue={item.description ?? ''} />
            {isPack && <>
                <label className="flex items-center gap-2"><input name="is_active" type="checkbox" defaultChecked={item.is_active ?? true} />启用状态</label>
                <CheckOptions title="包含角色" options={itemOptions(allowedRoles)} selected={roleIds} onChange={setRoleIds} />
                <CheckOptions title="直接执行权限" options={grantOptions} selected={grants} onChange={setGrants} />
                <CheckOptions title="包含小能力" options={itemOptions(crafts)} selected={craftIds} onChange={setCraftIds} />
            </>}
        </fieldset>
        <Button type="submit" disabled={busy}>{busy ? '正在保存…' : `保存${noun}`}</Button>
    </form>;
}

function CatalogSettings({ isPack = false, canEdit = true }) {
    const path = isPack ? 'capability-packs' : 'crafts';
    const title = isPack ? '岗位能力包' : '小能力字典';
    const noun = isPack ? '岗位能力包' : '小能力';
    const resource = useSettingsResource(path);
    const { items = [], roles = [], crafts = [] } = resource.data?.data ?? {};
    const [editing, setEditing] = useState(null);
    const [pendingDelete, setPendingDelete] = useState(null);
    const write = useCapabilityWrite(resource);
    const columns = [...catalogColumns, ...(isPack ? packColumns : craftColumns)];

    function closeEditor() {
        setEditing(null);
        write.clear();
    }

    function closeDelete() {
        setPendingDelete(null);
        write.clear();
    }

    function save(body) {
        if (!editing) return;
        const { id } = editing;
        const request = () => {
            if (isPack) return id
                ? api(`${endpoint}/capability-packs/${id}`, { method: 'PATCH', body })
                : api(`${endpoint}/capability-packs`, { method: 'POST', body });
            return id
                ? api(`${endpoint}/crafts/${id}`, { method: 'PATCH', body })
                : api(`${endpoint}/crafts`, { method: 'POST', body });
        };
        write.submit(request, `${noun}已保存。`, closeEditor);
    }

    function remove() {
        if (!pendingDelete) return;
        const { id } = pendingDelete;
        write.submit(() => isPack
            ? api(`${endpoint}/capability-packs/${id}`, { method: 'DELETE' })
            : api(`${endpoint}/crafts/${id}`, { method: 'DELETE' }), `${noun}已删除。`, closeDelete);
    }

    if (canEdit) columns.push({ key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
        <Button variant="secondary" disabled={write.busy} onClick={() => { write.clear(); setEditing(row); }}>编辑</Button>
        <Button variant="ghost" disabled={write.busy} onClick={() => { write.clear(); setPendingDelete(row); }}>删除</Button>
    </div> });

    return <Card title={title} className="grid gap-3" actions={canEdit && <Button disabled={!resource.data || write.busy}
        onClick={() => { write.clear(); setEditing({}); }}>新增{noun}</Button>}>
        <ResourceError resource={resource} />
        {write.notice && <InlineAlert tone="ok">{write.notice}</InlineAlert>}
        <DataTable label={title} rows={items} columns={columns} loading={resource.loading} searchable={false} />
        <AnimatedModal open={Boolean(editing)} title={`${editing?.id ? '编辑' : '新增'}${noun}`} onClose={() => { if (!write.busy) closeEditor(); }}>
            {editing && <CatalogForm key={editing.id ?? 'new'} item={editing} noun={noun} isPack={isPack} roles={roles} crafts={crafts}
                busy={write.busy} error={write.error} onSave={save} />}
        </AnimatedModal>
        <ConfirmDialog open={Boolean(pendingDelete)} title={`删除${noun}`} onCancel={closeDelete} busy={write.busy} destructive
            onConfirm={remove}>
            <p>确认删除「{pendingDelete?.name}」吗？</p>
            {write.error && <InlineAlert tone="danger">{write.error}</InlineAlert>}
        </ConfirmDialog>
    </Card>;
}

const tabs = [
    { value: 'member-crafts', label: '员工小能力' },
    { value: 'craft-catalog', label: '小能力字典' },
    { value: 'capability-packs', label: '岗位能力包' },
];

export default function CapabilitiesSettings() {
    const [tab, setTab] = useState('member-crafts');
    const { role } = useAuth();
    const id = useId();
    return <div className="mes-stack">
        <AnimatedTabs id={id} tabs={tabs} label="小能力与能力包管理" value={tab} onChange={setTab} />
        <div role="tabpanel" id={`${id}-panel-${tab}`} aria-labelledby={`${id}-tab-${tab}`}>
            {tab === 'member-crafts' && <MemberCrafts />}
            {tab === 'craft-catalog' && <CatalogSettings key={tab} />}
            {tab === 'capability-packs' && <CatalogSettings key={tab} isPack canEdit={role === 'admin'} />}
        </div>
    </div>;
}

export function CertificationsSettings() {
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
            setUserId('');
            setCertCode('');
            setCertName('');
            setCertNo('');
            setValidUntil('');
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
            setPendingDelete(null);
            setNotice('资质证书已删除。');
            resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    const todayStr = new Date().toISOString().slice(0, 10);
    const personOptions = people.map((person) => ({ value: String(person.id), label: `${person.name} (${person.username} · #${person.id})` }));
    const columns = [
        { key: 'user_name', label: '员工姓名', render: (row) => row.user_name ? `${row.user_name} (${row.username ?? ''}) · #${row.user_id}` : `#${row.user_id}` },
        { key: 'cert_code', label: '资质代码' },
        { key: 'cert_name', label: '资质名称' },
        { key: 'cert_no', label: '证书编号', value: (row) => row.cert_no ?? '—' },
        { key: 'valid_until', label: '有效期至', numeric: true },
        { key: 'status', label: '状态', render: (row) => {
            const valid = String(row.valid_until ?? '') >= todayStr;
            return <Badge tone={valid ? 'ok' : 'danger'}>{valid ? '有效' : '已过期'}</Badge>;
        } },
        { key: 'actions', label: '操作', sortable: false, render: (row) => (
            <Button variant="ghost" disabled={busy} onClick={() => setPendingDelete(row)}>删除</Button>
        ) },
    ];

    return <div className="mes-stack">
        <ResourceError resource={resource} />
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <Card title="录入 / 更新人员资质证书">
            <form onSubmit={saveCert} className="grid gap-3">
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    {personOptions.length > 0 ? (
                        <Select label="员工" required disabled={busy} value={userId} onChange={(event) => setUserId(event.target.value)}
                            options={[{ value: '', label: '请选择员工' }, ...personOptions]} />
                    ) : (
                        <Input label="员工用户 ID" type="number" min="1" required disabled={busy} value={userId} onChange={(event) => setUserId(event.target.value)} />
                    )}
                    <Input label="资质代码" maxLength={64} required disabled={busy} placeholder="如 electrician" value={certCode} onChange={(event) => setCertCode(event.target.value)} />
                    <Input label="资质名称" maxLength={100} required disabled={busy} placeholder="如 特种电工证" value={certName} onChange={(event) => setCertName(event.target.value)} />
                    <Input label="证书编号（可选）" maxLength={100} disabled={busy} value={certNo} onChange={(event) => setCertNo(event.target.value)} />
                    <Input label="有效期至" type="date" required disabled={busy} value={validUntil} onChange={(event) => setValidUntil(event.target.value)} />
                </div>
                <div><Button type="submit" disabled={busy}><Plus size={16} />{busy ? '保存中…' : '保存资质证书'}</Button></div>
            </form>
        </Card>
        <Card title="人员资质证书名册" actions={personOptions.length > 0 ? (
            <Select aria-label="按员工筛选" value={filterUserId} onChange={(event) => setFilterUserId(event.target.value)}
                options={[{ value: '', label: '全部员工' }, ...personOptions]} />
        ) : (
            <Input aria-label="按员工 ID 筛选" placeholder="按员工 ID 筛选" type="number" min="1"
                value={filterUserId} onChange={(event) => setFilterUserId(event.target.value)} />
        )}>
            <DataTable label="人员资质证书名册" columns={columns} rows={resource.data?.data ?? []} loading={resource.loading} searchable={false} />
        </Card>
        <ConfirmDialog open={Boolean(pendingDelete)} title="删除资质证书" onCancel={() => setPendingDelete(null)} onConfirm={confirmDelete} busy={busy} destructive>
            <p>确认删除员工 {pendingDelete?.user_name ?? `#${pendingDelete?.user_id}`} 的「{pendingDelete?.cert_name}（{pendingDelete?.cert_code}）」资质记录吗？</p>
        </ConfirmDialog>
    </div>;
}

