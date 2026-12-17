import React, { useId, useState } from 'react';
import { MonitorCheck, Plus, Server, Settings } from 'lucide-react';
import { useSearchParams } from 'react-router-dom';
import { AnimatedModal, AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
import AccessDenied from '../../components/ui/AccessDenied.jsx';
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
import { openBoundTerminal } from '../../lib/navigation.js';
import { UnitAliasesPanel } from '../engineering/MaterialMasterTabs.jsx';
import { ShiftHandoverTab } from '../wallboard/ShiftHandoverTab.jsx';
import { actionLabel, auditValue, entityLabel, fieldLabel } from './auditLabels.js';
import ApiKeysTab from './ApiKeysTab.jsx';
import WebhooksTab from './WebhooksTab.jsx';
import BatchUserEditor from './BatchUserEditor.jsx';
import { CheckOptions, CraftCatalog, ResourceError, useSettingsResource, validationMessage } from './CapabilitiesSettings.jsx';
import WorkbenchPermissions, { roleLabel } from './WorkbenchPermissions.jsx';
import WorkersSettings from './WorkersSettings.jsx';
import LabelTemplatesTab from './LabelTemplatesTab.jsx';
import ShiftsTab from './ShiftsTab.jsx';
import TrashTab from './TrashTab.jsx';
import TwoFactorCard from './TwoFactorCard.jsx';
import LotSequencesTab from './LotSequencesTab.jsx';
import ShiftTimeReportTab from './ShiftTimeReportTab.jsx';
import { ErpSyncControls, snapshotNames } from '../warehouse/InventoryErpPage.jsx';

const endpoint = `${MES_API}/settings`;
const localTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
function SearchBox({ label, onSearch, maxLength = 100 }) {
    const [query, setQuery] = useState('');
    return <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => { event.preventDefault(); onSearch(query.trim()); }}>
        <Input aria-label={label} placeholder={label} type="search" maxLength={maxLength} value={query} onChange={(event) => setQuery(event.target.value)} />
        <Button type="submit" variant="secondary">搜索</Button>
    </form>;
}

function usePageQuery() {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const params = new URLSearchParams({ page: String(page), per_page: '25' });
    if (query) params.set('q', query);
    return { params, setPage, search: (term) => { setQuery(term); setPage(1); } };
}

function TerminalSettings() {
    const resource = useSettingsResource('terminals');
    const data = resource.data?.data;
    const [pending, setPending] = useState(null);
    const [terminalLabel, setTerminalLabel] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const lineNames = new Map((data?.lines ?? []).map((line) => [line.id, line.name]));

    function choose(kind, row, terminal) {
        setError('');
        setNotice('');
        setTerminalLabel(row.terminals?.find((item) => item.is_this_browser)?.label ?? '');
        setPending({ kind, row, terminal });
    }

    async function apply() {
        if (!pending || busy) return;
        const { kind, row, terminal } = pending;
        setBusy(true);
        setError('');
        try {
            if (kind === 'bind') {
                const response = await api(`${endpoint}/terminals/${row.station.id}/bind`, { method: 'POST', body: {
                    replace: data.this_browser_station === row.station.id, label: terminalLabel.trim() || null,
                } });
                if (response?.data?.terminal_url !== '/mes/terminal') throw new Error('绑定回执缺少工位终端地址。');
                openBoundTerminal();
                return;
            }
            if (kind === 'unbind') {
                await api(`${endpoint}/terminals/bindings/${terminal.id}`, { method: 'DELETE' });
                setNotice('工位终端已解绑。');
            }
            setPending(null);
            resource.refresh();
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); }
    }

    const stations = [
        { key: 'code', label: '工位编码', value: (row) => row.station.code }, { key: 'name', label: '工位名称', value: (row) => row.station.name },
        { key: 'line', label: '产线', value: (row) => lineNames.get(row.station.line_id) },
        { key: 'execution_capacity', label: '并发容量', value: (row) => row.station.execution_capacity ?? 1, numeric: true },
        { key: 'bound_count', label: '已绑定终端', render: (row) => <div className="grid gap-2">
            <Badge tone={row.bound ? 'ok' : 'neutral'}>{row.bound_count ?? 0} / {row.station.execution_capacity ?? 1} 台</Badge>
            {(row.terminals ?? []).map((terminal) => <div key={terminal.id} className="flex flex-wrap items-center gap-2">
                <strong>{terminal.label || `终端 #${terminal.id}`}</strong>
                {terminal.is_this_browser && <Badge tone="teal">当前浏览器</Badge>}
                <span>{terminal.active_worker?.name || '未上岗'}</span><span>到期 {localTime(terminal.expires_at)}</span>
                <Button variant="ghost" onClick={() => choose('unbind', row, terminal)}>解绑</Button>
            </div>)}
        </div> },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="flex flex-wrap gap-1">
            <Button variant="secondary" disabled={data.this_browser_station != null && data.this_browser_station !== row.station.id}
                title={data.this_browser_station != null && data.this_browser_station !== row.station.id ? '请先解绑此浏览器当前使用的工位。' : undefined}
                onClick={() => choose('bind', row)}>{data.this_browser_station === row.station.id ? '替换本机绑定' : '绑定当前浏览器为此工位'}</Button>
        </div> },
    ];
    const titles = { bind: '绑定当前浏览器', unbind: '解绑工位终端' };
    const sameBrowser = pending?.kind === 'bind' && data?.this_browser_station === pending.row.station.id;
    const existingCount = pending?.row.bound_count ?? 0;
    const instructions = {
        bind: sameBrowser ? '此操作将刷新本机绑定并结束本机在岗会话。'
            : existingCount > 0 ? `将为该工位新增一台绑定终端，不影响已绑定的其他 ${existingCount} 台电脑。` : '将为该工位绑定当前浏览器。',
        unbind: `${pending?.terminal?.label || `终端 #${pending?.terminal?.id}`} 的在岗会话将结束。`,
    };

    return <div className="mes-stack">
        <ResourceError resource={resource} />
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <Card title="工位终端绑定" className="grid grid-cols-1 gap-3" actions={<MonitorCheck size={20} />}>
            <p>每个物理工位默认绑定 1 台固定 PC 终端。请在对应电脑上打开本页，绑定当前浏览器。</p>
            <p className="mes-muted">产线划定作业范围，设备能力用于匹配工位。操作员刷工牌上岗，系统按工序要求核对工种和有效证书。</p>
            <p className="mes-muted">人员录入、发牌和换牌请前往「车间工人与工牌」。</p>
            <DataTable label="工位终端" columns={stations} rows={data?.stations ?? []} loading={resource.loading} rowKey={(row) => row.station.id} />
        </Card>
        <ConfirmDialog open={Boolean(pending)} title={titles[pending?.kind]} onCancel={() => setPending(null)}
            onConfirm={apply} busy={busy} confirmLabel={pending?.kind === 'bind' ? '绑定并进入终端' : '确认'} destructive={pending?.kind === 'unbind'}>
            <div className="grid gap-3"><p>{instructions[pending?.kind]}</p>
                {pending?.kind === 'bind' && <>
                    <p>{pending.row.station.name} · 绑定成功后将退出管理员账号并进入工牌登录。</p>
                    <Input label="终端名称/编号（可选，如 125-01-PC1）" value={terminalLabel} maxLength={80} disabled={busy}
                        onChange={(event) => setTerminalLabel(event.target.value)} />
                </>}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </div>
        </ConfirmDialog>
    </div>;
}

const permissionNames = {
    'execution.engineer': '工艺路线与工程审批', 'create work orders': '创建工单', 'edit work orders': '编辑工单', 'view work orders': '查看工单',
    'receiving.receive': '收货登记', 'receiving.close': '收货结单', 'tab:warehouse': '仓库工作台',
    'warehouse.issue': '物料发放', 'warehouse.inventory': '库存管理', 'execution.quality': '过程质量审批',
    'inspections.perform': '执行检验', 'inspections.disposition': '检验处置', 'execution.fqc': '成品终检放行',
    'execution.supervise': '生产监督', 'execution.ship': '成品发运', 'execution.device': '设备测试',
    'execution.operate': '工位作业', 'execution.material_sign': '产线物料签收',
};
const effectiveLabel = '最终有效权限（含角色继承）';

function EffectivePermissions({ profile }) {
    if (!profile.effective_permissions) return '未获取权限信息';
    if (!profile.effective_permissions.length) return '暂无模块权限';
    return <div className="flex min-w-[14rem] max-w-[24rem] flex-wrap gap-1">
        {profile.effective_permissions.map((key) => <Badge key={key} tone="teal">{permissionNames[key] ?? key}</Badge>)}
    </div>;
}

function UserForm({ profile, roles, catalog, onBusy, onSaved }) {
    const { user } = useAuth();
    const [accountType, setAccountType] = useState(profile?.account_type ?? 'user');
    const previouslyEnabled = profile?.workbench_login_enabled !== false;
    const [loginEnabled, setLoginEnabled] = useState(previouslyEnabled);
    const passwordLogin = accountType === 'workstation' || loginEnabled;
    const needsInitialPassword = !profile || !previouslyEnabled;
    const ownAccount = profile?.id === user.id;
    const loginHint = useId();
    const [selectedRoles, setSelectedRoles] = useState(profile?.roles?.map((role) => role.id) ?? []);
    const [grants, setGrants] = useState(profile?.workbench_permissions ?? profile?.execution_grants ?? []);
    const [lines, setLines] = useState(profile?.line_ids ?? []);
    const exemptFromLine = roles.some(({ id, name }) => selectedRoles.includes(id) && ['Admin', 'After Sales'].includes(name));
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const lineChoices = catalog.lines.map((line) => [line.id, `${line.code} · ${line.name}`]);
    for (const id of profile?.line_ids ?? []) {
        if (!lineChoices.some(([available]) => available === id)) lineChoices.push([id, `产线 #${id}（未启用）`]);
    }

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        const fields = new FormData(event.currentTarget);
        const body = {
            name: String(fields.get('name')).trim(), username: String(fields.get('username')).trim(), email: String(fields.get('email')).trim() || null,
            account_type: accountType, line_ids: lines, force_password_change: fields.has('force_password_change'),
        };
        if (accountType === 'workstation') body.workstation_id = Number(fields.get('workstation_id'));
        else Object.assign(body, { role_ids: selectedRoles, workbench_permissions: grants });
        if (profile && passwordLogin !== previouslyEnabled) body.workbench_login_enabled = passwordLogin;
        if (fields.get('password')) body.password = fields.get('password');
        setBusy(true);
        onBusy(true);
        setError(null);
        let saved = false;
        try {
            if (profile) await api(`${endpoint}/users/${profile.id}`, { method: 'PATCH', body });
            else await api(`${endpoint}/users`, { method: 'POST', body });
            saved = true;
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); onBusy(false); }
        if (saved) onSaved();
    }

    return <form onSubmit={save} className="grid gap-3">
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        <fieldset disabled={busy} className="grid gap-3">
            <Select label="账号类型" value={accountType} onChange={(event) => setAccountType(event.target.value)}>
                <option value="user">个人工作台账号</option><option value="workstation">工位账号</option>
            </Select>
            {profile && accountType === 'user' && <div>
                <label className="flex items-center gap-2"><input type="checkbox" checked={loginEnabled} disabled={ownAccount}
                    aria-describedby={loginHint} onChange={(event) => setLoginEnabled(event.target.checked)} />允许密码登录工作台</label>
                <p className="mes-muted" id={loginHint}>当前状态：{previouslyEnabled ? '已开通密码登录' : '仅工牌'}。
                    {ownAccount && '不能关闭自己的工作台登录。'}</p>
            </div>}
            {profile && previouslyEnabled && !passwordLogin && <InlineAlert tone="warning">
                保存后将关闭工作台登录、清除该账号的 PIN 并撤销访问令牌，请提前告知使用人。
            </InlineAlert>}
            <div className="grid gap-3 sm:grid-cols-2">
                <Input label="姓名" name="name" maxLength={255} required defaultValue={profile?.name} />
                <Input label="登录账号" name="username" maxLength={50} required defaultValue={profile?.username} autoComplete="off" />
                {passwordLogin && <Input label={needsInitialPassword ? '初始密码' : '重置密码（留空保持原密码）'} name="password" type="password" maxLength={512}
                    required={needsInitialPassword} autoComplete="new-password" />}
                <Input label="邮箱（可选）" name="email" type="email" maxLength={255} defaultValue={profile?.email ?? ''} />
                <label className="flex items-center gap-2"><input name="force_password_change" type="checkbox" defaultChecked={profile?.force_password_change ?? true} />下次登录时更新密码</label>
            </div>
            {accountType === 'workstation' ? <>
                <Select label="固定工位" name="workstation_id" defaultValue={profile?.workstation_id ?? ''} required>
                    <option value="">请选择工位</option>
                    {catalog.stations.map(({ station }) => <option key={station.id} value={station.id}>{station.code} · {station.name}</option>)}
                </Select>
                <p className="mes-muted">工位账号使用操作员角色。</p>
            </> : <>
                <WorkbenchPermissions roles={roles} roleIds={selectedRoles} setRoleIds={setSelectedRoles}
                    permissions={grants} setPermissions={setGrants} />
                {grants.some((grant) => ['execution.operate', 'execution.material_sign', 'execution.quality', 'execution.fqc'].includes(grant))
                    && <p className="mes-muted">工牌状态：{profile?.badge_assigned ? '已生效' : '未发牌'}。可在「车间工人与工牌」中管理工牌。</p>}
            </>}
            {profile && <section className="grid gap-1" aria-label={effectiveLabel}>
                <strong>{effectiveLabel}</strong>
                <EffectivePermissions profile={profile} />
                <p className="mes-muted">以上为当前已保存的权限，修改角色或授权后需保存才能生效。</p>
            </section>}
            <CheckOptions title="分配产线" options={lineChoices} selected={lines} onChange={setLines} />
            {profile && accountType === 'user' && !exemptFromLine && !lines.length &&
                <InlineAlert tone="warning">未分配产线将导致工单、流转卡或大屏列表为空。</InlineAlert>}
        </fieldset>
        <Button type="submit" disabled={busy}>{busy ? '正在保存…' : '保存用户'}</Button>
    </form>;
}

function UserEditor({ selection, onClose, onSaved }) {
    const [busy, setBusy] = useState(false);
    const roles = useSettingsResource('roles?per_page=100');
    const catalog = useSettingsResource('terminals');
    const profile = useSettingsResource(`users/${selection.id ?? ''}`, Boolean(selection.id));
    const editable = !selection.id || Boolean(profile.data);
    return <AnimatedModal size="lg" open title={selection.id ? '编辑用户' : '新增用户'} onClose={() => { if (!busy) onClose(); }}>
        <div className="grid gap-3">
            {[roles, catalog, profile].map((resource, index) => <ResourceError key={index} resource={resource} />)}
            {(roles.loading || catalog.loading || profile.loading) && <p role="status">正在读取用户与权限…</p>}
            {editable && roles.data && catalog.data && <UserForm key={selection.id ?? 'new'} profile={profile.data?.data}
                roles={roles.data.data} catalog={catalog.data.data} onBusy={setBusy} onSaved={onSaved} />}
        </div>
    </AnimatedModal>;
}

function UserSettings() {
    const page = usePageQuery();
    const [accessMode, setAccessMode] = useState('workbench');
    const resource = useSettingsResource(`users?${page.params}&access_mode=${accessMode}`);
    const [selection, setSelection] = useState(null);
    const [saved, setSaved] = useState('');
    const columns = [
        { key: 'id', label: 'ID', numeric: true, value: (row) => `#${row.id}` },
        { key: 'name', label: '姓名', nowrap: true }, { key: 'username', label: '账号', nowrap: true },
        { key: 'email', label: '邮箱', value: (row) => row.email || '—' },
        { key: 'account_type', label: '类型', nowrap: true, value: (row) => row.account_type === 'workstation' ? '工位账号' : row.workbench_login_enabled === false ? '仅工牌' : '工作台账号' },
        { key: 'roles', label: '角色', value: (row) => row.roles.map(roleLabel).join('、') },
        { key: 'effective_permissions', label: effectiveLabel, sortable: false, render: (row) => <EffectivePermissions profile={row} /> },
        { key: 'line_ids', label: '分配产线', value: (row) => row.lines?.map((line) => `${line.code} · ${line.name}`).join('、') || row.line_ids.join('、') || '—' },
        { key: 'badge_assigned', label: '工牌状态', value: (row) => row.badge_assigned ? '已生效' : '未发牌' },
        { key: 'last_login_at', label: '最近登录', value: (row) => localTime(row.last_login_at) },
        { key: 'edit', label: '操作', sortable: false, render: (row) => <Button variant="secondary" onClick={() => { setSaved(''); setSelection(row); }}>编辑</Button> },
    ];
    const onSaved = (message) => { setSelection(null); setSaved(message); resource.refresh(); };
    return <Card title="工作台账号与权限" className="grid gap-3" actions={<div className="mes-button-row">
        <Button onClick={() => { setSaved(''); setSelection({}); }}><Plus size={16} />新增用户</Button>
        <Button variant="secondary" onClick={() => { setSaved(''); setSelection({ batch: true }); }}>批量注册</Button>
    </div>}>
        <div className="mes-button-row" role="group" aria-label="账号视图">
            {[['workbench', '工作台账号'], ['workstation', '工位账号'], ['all', '全部账号']].map(([value, label]) =>
                <Button key={value} variant={accessMode === value ? 'primary' : 'secondary'} aria-pressed={accessMode === value}
                    onClick={() => { setAccessMode(value); page.setPage(1); }}>{label}</Button>)}
        </div>
        <SearchBox label="搜索姓名、账号或邮箱" onSearch={page.search} />
        <ResourceError resource={resource} />
        {saved && <InlineAlert tone="ok">{saved}</InlineAlert>}
        <DataTable label="租户用户" rows={resource.data?.data ?? []} columns={columns} loading={resource.loading} searchable={false} />
        <Pagination meta={resource.data?.meta} onChange={page.setPage} />
        {selection?.batch
            ? <BatchUsers onClose={() => setSelection(null)} onSaved={onSaved} />
            : selection && <UserEditor selection={selection} onClose={() => setSelection(null)} onSaved={() => onSaved('用户资料已保存。')} />}
    </Card>;
}

function BatchUsers({ onClose, onSaved }) {
    const roles = useSettingsResource('roles?per_page=100');
    const catalog = useSettingsResource('terminals');

    return <BatchUserEditor onClose={onClose} onSaved={onSaved} roles={roles.data?.data} catalog={catalog.data?.data}>
        <ResourceError resource={roles} />
        <ResourceError resource={catalog} />
        {(roles.loading || catalog.loading) && <p role="status">正在读取角色和产线…</p>}
    </BatchUserEditor>;
}

function UnitAliasesSettings() {
    const { role, can } = useAuth();
    const admin = role === 'admin';
    return <UnitAliasesPanel canWrite={admin || can('execution.engineer') || can('tab:materials')} />;
}

function ErpStatus() {
    const resource = useSettingsResource('erp-sync/status');
    const data = resource.data?.data;
    const sources = Object.entries({ ...snapshotNames, bom: '物料清单 BOM' });
    const conditions = { fresh: ['最新', 'ok'], stale: ['已过期', 'warning'], missing: ['暂无快照', 'neutral'], unavailable: ['同步不可用', 'danger'] };

    function triggerSync(source) {
        return api(`${MES_API}/settings/erp-sync/trigger`, { method: 'POST', body: { source } });
    }

    return <Card title="ERP 同步状态" className="grid gap-3" actions={<Button variant="secondary" onClick={resource.refresh}>刷新状态</Button>}>
        <ResourceError resource={resource} />
        {resource.loading && !data && <p role="status">正在读取 ERP 同步状态…</p>}
        {data && <>
            <div className="flex flex-wrap items-center gap-3 tabular-nums">
                <Server size={20} />
                <Badge tone="info">仅只读拉取（不写回 ERP）</Badge>
                <Badge tone={data.configured ? 'ok' : 'warning'}>{data.configured ? '已配置' : '未配置'}</Badge>
                {data.configured && (data.auto_sync_enabled
                    ? <Badge tone="ok">自动轮询每 {data.interval_minutes ?? 5} 分钟</Badge>
                    : <Badge tone="neutral">自动轮询已停用</Badge>)}
                <span className="mes-muted">快照有效期 {data.max_age_hours} 小时</span>
            </div>
            <p className="mes-muted tabular-nums">最近成功 {localTime(data.last_success_at)} · 最近失败 {localTime(data.failed_at)}</p>
            <ul className="grid gap-3 sm:grid-cols-3">{sources.map(([key, label]) => {
                const snapshot = data.sources?.[key];
                const [status, tone] = conditions[snapshot?.condition] ?? ['未知', 'neutral'];
                return <li key={key} className="grid gap-2 rounded-md border border-slate-200 p-3 tabular-nums">
                    <div className="flex flex-wrap items-center gap-2"><strong>{label}</strong><Badge tone={tone}>{status}</Badge></div>
                    <span className="text-sm mes-muted">快照 {localTime(snapshot?.snapshot_at)}</span>
                </li>;
            })}</ul>
            <ErpSyncControls sync={data} trigger={triggerSync} disabled={!data.configured} onSynced={resource.refresh}
                buttonLabel="立即同步 ERP" detailTitle="ERP 同步任务明细"
                loadRun={(runId) => api(`${MES_API}/settings/erp-sync/jobs/${runId}`)} />
        </>}
    </Card>;
}

const auditColumns = [
    { key: 'created_at', label: '时间', value: (row) => localTime(row.created_at) }, { key: 'user', label: '操作人', value: (row) => row.user?.name },
    { key: 'action', label: '动作', value: (row) => actionLabel(row.action) },
    { key: 'entity_type', label: '对象类型', value: (row) => entityLabel(row.entity_type) }, { key: 'entity_id', label: '对象 ID', numeric: true },
    { key: 'changes', label: '变更内容', sortable: false, render: (row) => row.changes?.length ? <details>
        <summary>{row.changes.length} 项变更</summary>
        <ul>{row.changes.map(({ field, before, after }) => <li key={field} className="break-all">{fieldLabel(field)} · {auditValue(before)} → {auditValue(after)}</li>)}</ul>
    </details> : '—' },
];

function AuditLogs() {
    const page = usePageQuery();
    const resource = useSettingsResource(`audit-logs?${page.params}`);
    return <Card title="审计日志" className="grid gap-3">
        <SearchBox label="搜索操作人、动作或对象类型" onSearch={page.search} />
        <ResourceError resource={resource} />
        <DataTable label="审计日志" rows={resource.data?.data ?? []} columns={auditColumns} loading={resource.loading} searchable={false} />
        <Pagination meta={resource.data?.meta} onChange={page.setPage} />
    </Card>;
}

function PasswordSettings() {
    const { acceptSession } = useAuth();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [saved, setSaved] = useState(false);
    const errors = error?.details?.errors ?? {};

    async function changePassword(event) {
        event.preventDefault();
        if (busy) return;
        const form = event.currentTarget;
        const body = Object.fromEntries(new FormData(form));
        setSaved(false);
        setError(null);
        if (body.new_password !== body.new_password_confirmation) {
            setError({ details: { errors: { new_password_confirmation: ['两次输入的新密码不一致。'] } } });
            return;
        }
        setBusy(true);
        try {
            const result = await api(`${MES_API}/auth/change-password`, { method: 'POST', body });
            acceptSession(result);
            form.reset();
            setSaved(true);
        } catch (failure) { setError(failure); }
        finally { setBusy(false); }
    }

    return <Card title="更改个人密码" className="max-w-xl">
        <form onSubmit={changePassword} className="grid gap-3">
            {error?.message && <InlineAlert tone="danger">{error.message}</InlineAlert>}
            {saved && <InlineAlert tone="ok">密码已更新。</InlineAlert>}
            <fieldset disabled={busy} className="grid gap-3">
                <Input label="当前密码" name="current_password" type="password" autoComplete="current-password" maxLength={512} required error={errors.current_password?.[0]} />
                <Input label="新密码" name="new_password" type="password" autoComplete="new-password" maxLength={512} required error={errors.new_password?.[0]} />
                <Input label="确认新密码" name="new_password_confirmation" type="password" autoComplete="new-password" maxLength={512} required error={errors.new_password_confirmation?.[0]} />
            </fieldset>
            <Button type="submit" className="w-fit" disabled={busy}>{busy ? '正在更新…' : '更新密码'}</Button>
        </form>
    </Card>;
}

function PinSettings() {
    const { role } = useAuth();
    const resource = useSettingsResource('account-pin');
    const [status, setStatus] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [notice, setNotice] = useState('');
    const pin = status ?? resource.data?.data;

    async function save(event) {
        event.preventDefault();
        if (!pin || busy) return;
        const form = event.currentTarget;
        const action = event.nativeEvent.submitter?.value ?? 'save';
        if (!form.elements.current_password.reportValidity() || (action === 'save' && !form.elements.pin.reportValidity())) return;
        const fields = new FormData(form);
        const change = action === 'policy' ? { pin_login_enabled: !pin.pin_login_enabled }
            : { pin: action === 'disable' ? null : fields.get('pin') };
        setError(null);
        setNotice('');
        setBusy(true);
        try {
            const { data } = await api(`${endpoint}/account-pin`, { method: 'PUT', body: { current_password: fields.get('current_password'), ...change } });
            setStatus(data);
            form.reset();
            setNotice(action === 'policy' ? `系统 PIN 登录已${data.pin_login_enabled ? '启用' : '停用'}。`
                : data.has_pin ? '个人 PIN 登录码已保存。' : '个人 PIN 登录码已停用。');
        } catch (failure) { setError(failure); }
        finally { setBusy(false); }
    }

    return <Card title="PIN 登录码" className="max-w-xl">
        <ResourceError resource={resource} />
        {pin && <form noValidate onSubmit={save} className="grid gap-3">
            <p className="mes-muted">个人 PIN {pin.has_pin ? '已设置' : '未设置'} · 系统 PIN 登录{pin.pin_login_enabled ? '已启用' : '已停用'}</p>
            {error?.message && <InlineAlert tone="danger">{error.message}</InlineAlert>}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <fieldset disabled={busy} className="grid gap-3">
                <Input label="确认当前密码" name="current_password" type="password" autoComplete="current-password" maxLength={512}
                    required error={error?.details?.errors?.current_password?.[0]} />
                <Input label="新 PIN 码（4–8 位数字）" name="pin" type="password" inputMode="numeric" autoComplete="off"
                    pattern="[0-9]{4,8}" title="请输入 4 至 8 位数字" maxLength={8} required error={error?.details?.errors?.pin?.[0]} />
            </fieldset>
            <div className="mes-button-row">
                <Button type="submit" value="save" disabled={busy}>{pin.has_pin ? '更改 PIN 码' : '设置 PIN 码'}</Button>
                {pin.has_pin && <Button type="submit" value="disable" variant="secondary" disabled={busy}>停用个人 PIN</Button>}
                {role === 'admin' && <Button type="submit" value="policy" variant="secondary" disabled={busy}>
                    {pin.pin_login_enabled ? '停用系统 PIN 登录' : '启用系统 PIN 登录'}
                </Button>}
            </div>
        </form>}
    </Card>;
}

function AccountSecurity() {
    return <div className="mes-stack"><PasswordSettings /><PinSettings /><TwoFactorCard /></div>;
}

export default function SettingsPage() {
    const { role, user, can } = useAuth();
    const [searchParams, setSearchParams] = useSearchParams();
    const requested = searchParams.get('tab');
    const workersTab = ['certifications', 'qualifications'].includes(requested) ? 'certifications' : 'roster';
    const selected = workersTab === 'roster' ? requested : 'workers';
    const id = useId();
    const admin = role === 'admin';
    const supervisor = role === 'supervisor' || can('execution.supervise');
    const managesSettings = admin || can('manage system settings');
    const managesIntegrations = managesSettings && !['supervisor', 'operator', 'workstation', 'after-sales'].includes(role)
        && user?.account_type !== 'workstation';
    const canManageLotSequences = admin || can('execution.engineer') || can('tab:production');
    const tabs = [
        { value: 'terminals', label: '工位终端', component: TerminalSettings, allowed: admin },
        { value: 'workers', label: '车间工人与工牌', component: WorkersSettings, allowed: admin || supervisor },
        { value: 'crafts', label: '特殊技能库', component: CraftCatalog, allowed: !admin && !supervisor && can('execution.engineer') },
        { value: 'users', label: '工作台账号与权限', component: UserSettings, allowed: admin },
        { value: 'shifts', label: '班次设置', component: ShiftsTab, allowed: managesSettings || supervisor },
        { value: 'shift-time', label: '班报与工时补正', component: ShiftTimeReportTab, allowed: admin || supervisor || can('execution.operate') },
        { value: 'handovers', label: '交接班记录', component: ShiftHandoverTab, allowed: admin || supervisor },
        { value: 'labels', label: '标签模板', component: LabelTemplatesTab, allowed: managesSettings },
        { value: 'lot-sequences', label: '发号规则', component: LotSequencesTab, allowed: canManageLotSequences },
        { value: 'unit-aliases', label: '计量单位别名', component: UnitAliasesSettings, allowed: admin || can('execution.engineer') || can('tab:materials') },
        { value: 'erp', label: 'ERP 同步状态', component: ErpStatus, allowed: admin },
        { value: 'webhooks', label: 'Webhook 回调', component: WebhooksTab, allowed: managesIntegrations },
        { value: 'api-keys', label: 'API 密钥', component: ApiKeysTab, allowed: managesIntegrations },
        { value: 'audit', label: '审计日志', component: AuditLogs, allowed: admin },
        { value: 'trash', label: '回收站', component: TrashTab, allowed: managesIntegrations },
        { value: 'security', label: '账号安全', component: AccountSecurity, allowed: Boolean(user?.id) },
    ].filter((tab) => tab.allowed);
    const defaultTab = admin ? 'terminals' : supervisor ? 'shift-time' : managesSettings ? 'shifts' : canManageLotSequences ? 'lot-sequences' : 'security';
    const active = tabs.find(({ value }) => value === selected) ?? tabs.find(({ value }) => value === defaultTab) ?? tabs[0];
    const Panel = active?.component;
    const productId = searchParams.get('product_id') ?? '';
    const purpose = searchParams.get('purpose') ?? '';
    const autoCreate = searchParams.get('create') === '1';

    function selectTab(value) {
        const next = new URLSearchParams(searchParams);
        next.set('tab', value);
        if (value !== 'lot-sequences') {
            next.delete('product_id');
            next.delete('purpose');
            next.delete('create');
        }
        setSearchParams(next, { replace: true });
    }

    return <PageTransition className="mes-stack">
        <header className="mes-page-heading"><h1 className="flex items-center gap-2"><Settings size={24} />系统设置</h1></header>
        {active ? <>
            <div className="mes-settings-tabs">
                <style>{`
                    .mes-settings-tabs .mes-tabs { flex-wrap:wrap; overflow:visible; gap:.25rem; }
                    .mes-settings-tabs .mes-tabs > button { flex:1 1 9.5rem; padding-inline:.5rem; white-space:normal; }
                `}</style>
                <AnimatedTabs id={id} tabs={tabs} label="设置模块" value={active.value} onChange={selectTab} />
            </div>
            <div key={`${user?.tenant_id}:${user?.id}`} role="tabpanel" id={`${id}-panel-${active.value}`} aria-labelledby={`${id}-tab-${active.value}`}>
                {active.value === 'lot-sequences'
                    ? <LotSequencesTab key={`${productId}:${purpose}:${autoCreate}`} initialProductId={productId} initialPurpose={purpose} autoCreate={autoCreate} />
                    : active.value === 'workers' ? <WorkersSettings key={workersTab} initialTab={workersTab} /> : <Panel />}
            </div>
        </> : <AccessDenied title="系统设置" />}
    </PageTransition>;
}
