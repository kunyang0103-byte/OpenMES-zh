import React, { useId, useState } from 'react';
import { Copy, KeyRound, MonitorCheck, Plus, Server, Settings } from 'lucide-react';
import { useSearchParams } from 'react-router-dom';
import { AnimatedDrawer, AnimatedModal, AnimatedTabs, PageTransition } from '../../components/MotionPrimitives.jsx';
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
import { usePolledResource } from '../../lib/realtime.js';
import BatchUserEditor from './BatchUserEditor.jsx';
import LotSequencesTab from './LotSequencesTab.jsx';
import ShiftTimeReportTab from './ShiftTimeReportTab.jsx';

const endpoint = `${MES_API}/settings`;
const validationMessage = (failure) =>
    Object.values(failure.details?.errors ?? {}).flat().filter(Boolean).join('；') || failure.message;
const localTime = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
const grantOptions = [
    ['execution.operate', '逐台生产作业'], ['execution.material_sign', '产线物料签收'],
    ['execution.engineer', '工艺路线与工程审批'], ['execution.quality', '巡检、返工与质量审批'],
    ['execution.fqc', '成品逐台放行'], ['execution.supervise', '生产监督'], ['execution.ship', '成品发运'], ['execution.device', '设备测试'],
];

function useSettingsResource(path, enabled = true) {
    const { user } = useAuth();
    return usePolledResource(({ signal }) => api(`${endpoint}/${path}`, { signal, cache: 'no-store' }), {
        deps: [user?.id, user?.tenant_id, path], enabled: Boolean(user?.id && enabled), intervalMs: 0,
    });
}

function ResourceError({ resource }) {
    return resource.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={resource.refresh}>重试</Button>}>{resource.error.message}</InlineAlert>;
}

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
    const [customCode, setCustomCode] = useState('');
    const [terminalLabel, setTerminalLabel] = useState('');
    const [issued, setIssued] = useState(null);
    const [copied, setCopied] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const lineNames = new Map((data?.lines ?? []).map((line) => [line.id, line.name]));

    function choose(kind, row, terminal) {
        setError('');
        setNotice('');
        setCustomCode('');
        setTerminalLabel(row.terminals?.find((item) => item.is_this_browser)?.label ?? '');
        setPending({ kind, row, terminal });
    }

    async function apply() {
        if (!pending || busy) return;
        const { kind, row, terminal } = pending;
        if (kind === 'custom' && !customCode.trim()) { setError('请输入工牌码。'); return; }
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
            } else if (kind === 'revoke') {
                await api(`${endpoint}/badges/${row.user_id}`, { method: 'DELETE' });
                setNotice('工牌已吊销。');
            } else {
                const body = kind === 'generate' ? { generate: true } : { badge_code: customCode.trim() };
                const response = await api(`${endpoint}/badges/${row.user_id}`, { method: 'POST', body });
                if (response.data.issued_code) { setCopied(false); setIssued({ name: row.name, code: response.data.issued_code }); }
                else setNotice('工牌已设置。');
            }
            setCustomCode('');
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
    const workers = [
        { key: 'name', label: '人员' }, { key: 'username', label: '账号' }, { key: 'personnel_code', label: '人员编号' },
        { key: 'assigned', label: '工牌状态', render: (row) => <Badge tone={row.assigned ? 'ok' : 'neutral'}>{row.assigned ? '已发放' : '未发放'}</Badge> },
        { key: 'can_operate_station', label: '工牌用途', render: (row) => [
            row.can_operate_station && '工位作业',
            row.can_material_sign && '产线物料签收',
            row.can_countersign && '互检签核',
        ].filter(Boolean).join('、') || '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="flex flex-wrap gap-1">
            {row.eligible && <><Button variant="secondary" onClick={() => choose('generate', row)}>生成随机工牌码</Button>
                <Button variant="ghost" onClick={() => choose('custom', row)}>自定义工牌</Button></>}
            {row.assigned && <Button variant="ghost" onClick={() => choose('revoke', row)}>吊销</Button>}
        </div> },
    ];
    const titles = { bind: '绑定当前浏览器', unbind: '解绑工位终端', generate: '生成随机工牌码', custom: '自定义工牌', revoke: '吊销工牌' };
    const sameBrowser = pending?.kind === 'bind' && data?.this_browser_station === pending.row.station.id;
    const existingCount = pending?.row.bound_count ?? 0;
    const instructions = {
        bind: sameBrowser ? '此操作将刷新本机绑定并结束本机在岗会话。'
            : existingCount > 0 ? `将为该工位新增一台绑定终端，不影响已绑定的其他 ${existingCount} 台电脑。` : '将为该工位绑定当前浏览器。',
        unbind: `${pending?.terminal?.label || `终端 #${pending?.terminal?.id}`} 的在岗会话将结束。`,
        generate: `为 ${pending?.row.name ?? ''} 生成新工牌码。${pending?.row.assigned ? '现有工牌将失效。' : ''}`,
        custom: `为 ${pending?.row.name ?? ''} 设置工牌码。${pending?.row.assigned ? '现有工牌将失效。' : ''}`,
        revoke: `${pending?.row.name ?? ''} 的现有工牌将失效。`,
    };

    return <div className="mes-stack">
        <ResourceError resource={resource} />
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <Card title="工位终端" actions={<MonitorCheck size={20} />}>
            <DataTable label="工位终端" columns={stations} rows={data?.stations ?? []} loading={resource.loading} rowKey={(row) => row.station.id} />
        </Card>
        <Card title="工牌名册" actions={<KeyRound size={20} />}>
            <DataTable label="工牌名册" columns={workers} rows={data?.workers ?? []} loading={resource.loading} rowKey={(row) => row.user_id} />
        </Card>
        <ConfirmDialog open={Boolean(pending)} title={titles[pending?.kind]} onCancel={() => { setPending(null); setCustomCode(''); }}
            onConfirm={apply} busy={busy} confirmLabel={pending?.kind === 'bind' ? '绑定并进入终端' : '确认'} destructive={['revoke', 'unbind'].includes(pending?.kind)}>
            <div className="grid gap-3"><p>{instructions[pending?.kind]}</p>
                {pending?.kind === 'bind' && <>
                    <p>{pending.row.station.name} · 绑定成功后将退出管理员账号并进入工牌登录。</p>
                    <Input label="终端名称/编号（可选，如 125-01-PC1）" value={terminalLabel} maxLength={80} disabled={busy}
                        onChange={(event) => setTerminalLabel(event.target.value)} />
                </>}
                {pending?.kind === 'custom' && <Input label="工牌码" value={customCode} maxLength={128} autoComplete="off" disabled={busy} onChange={(event) => setCustomCode(event.target.value)} />}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </div>
        </ConfirmDialog>
        <AnimatedModal open={Boolean(issued)} title="已生成工牌码" onClose={() => setIssued(null)}>
            {issued && <div className="grid gap-3">
                <p>{issued.name} 的新工牌码仅在此处显示一次。</p>
                <Input label="新工牌码" value={issued.code} readOnly onFocus={(event) => event.currentTarget.select()} className="font-mono" />
                <Button variant="secondary" onClick={async () => {
                    try { await navigator.clipboard.writeText(issued.code); setCopied(true); }
                    catch { setCopied(false); setNotice('复制失败，可手动选择并复制工牌码。'); }
                }}><Copy size={16} />{copied ? '已复制' : '复制工牌码'}</Button>
                {notice && <p role="status">{notice}</p>}
            </div>}
        </AnimatedModal>
    </div>;
}

function CheckOptions({ title, options, selected, onChange }) {
    return <fieldset className="grid gap-2 rounded-md border border-slate-200 p-3">
        <legend className="px-1 font-semibold">{title}</legend>
        {options.length ? options.map(([value, label]) => <label key={value} className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={selected.includes(value)} onChange={(event) => onChange(event.target.checked
                ? [...selected, value] : selected.filter((id) => id !== value))} />{label}
        </label>) : <span className="text-sm mes-muted">暂无可选项</span>}
    </fieldset>;
}

function UserForm({ profile, roles, catalog, onBusy, onSaved }) {
    const [accountType, setAccountType] = useState(profile?.account_type ?? 'user');
    const [selectedRoles, setSelectedRoles] = useState(profile?.roles?.map((role) => role.id) ?? []);
    const [grants, setGrants] = useState(profile?.execution_grants ?? []);
    const [lines, setLines] = useState(profile?.line_ids ?? []);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const roleChoices = roles.map((role) => [role.id, role.name]);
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
        else { body.role_ids = selectedRoles; body.execution_grants = grants; }
        if (!profile) body.password = fields.get('password');
        setBusy(true);
        onBusy(true);
        setError(null);
        let saved = false;
        try {
            await api(`${endpoint}/users${profile ? `/${profile.id}` : ''}`, { method: profile ? 'PATCH' : 'POST', body });
            saved = true;
        } catch (failure) { setError(failure); }
        finally { setBusy(false); onBusy(false); }
        if (saved) onSaved();
    }

    const details = error?.details?.errors;
    return <form onSubmit={save} className="grid gap-3">
        {error && <InlineAlert tone="danger"><p>{error.message}</p>{details && <ul>{Object.entries(details).map(([key, value]) => <li key={key}>{[value].flat().join(' · ')}</li>)}</ul>}</InlineAlert>}
        <fieldset disabled={busy} className="grid gap-3">
            <Input label="姓名" name="name" maxLength={255} required defaultValue={profile?.name} />
            <Input label="登录账号" name="username" maxLength={50} required defaultValue={profile?.username} autoComplete="off" />
            <Input label="邮箱（可选）" name="email" type="email" maxLength={255} defaultValue={profile?.email ?? ''} />
            {!profile && <Input label="初始密码" name="password" type="password" maxLength={512} required autoComplete="new-password" />}
            <Select label="账号类型" value={accountType} onChange={(event) => setAccountType(event.target.value)}>
                <option value="user">个人账号</option><option value="workstation">工位账号</option>
            </Select>
            {accountType === 'workstation' ? <>
                <Select label="固定工位" name="workstation_id" defaultValue={profile?.workstation_id ?? ''} required>
                    <option value="">请选择工位</option>
                    {catalog.stations.map(({ station }) => <option key={station.id} value={station.id}>{station.code} · {station.name}</option>)}
                </Select>
                <p className="mes-muted">工位账号使用操作员角色。</p>
            </> : <>
                <CheckOptions title="角色" options={roleChoices} selected={selectedRoles} onChange={setSelectedRoles} />
                <CheckOptions title="直接执行权限" options={grantOptions} selected={grants} onChange={setGrants} />
            </>}
            <CheckOptions title="分配产线" options={lineChoices} selected={lines} onChange={setLines} />
            <label className="flex items-center gap-2"><input name="force_password_change" type="checkbox" defaultChecked={profile?.force_password_change ?? true} />下次登录时更新密码</label>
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
    return <AnimatedDrawer open title={selection.id ? '编辑用户' : '新增用户'} onClose={() => { if (!busy) onClose(); }}>
        <div className="grid gap-3">
            {[roles, catalog, profile].map((resource, index) => <ResourceError key={index} resource={resource} />)}
            {(roles.loading || catalog.loading || profile.loading) && <p role="status">正在读取用户与权限…</p>}
            {editable && roles.data && catalog.data && <UserForm profile={profile.data?.data} roles={roles.data.data} catalog={catalog.data.data} onBusy={setBusy} onSaved={onSaved} />}
        </div>
    </AnimatedDrawer>;
}

function UserSettings() {
    const page = usePageQuery();
    const resource = useSettingsResource(`users?${page.params}`);
    const [selection, setSelection] = useState(null);
    const [saved, setSaved] = useState('');
    const columns = [
        { key: 'id', label: 'ID', numeric: true, value: (row) => `#${row.id}` },
        { key: 'name', label: '姓名' }, { key: 'username', label: '账号' }, { key: 'email', label: '邮箱', value: (row) => row.email || '—' },
        { key: 'account_type', label: '类型', value: (row) => row.account_type === 'workstation' ? '工位账号' : '个人账号' },
        { key: 'roles', label: '角色', value: (row) => row.roles.map((role) => role.name).join('、') },
        { key: 'line_ids', label: '分配产线', value: (row) => row.lines?.map((line) => `${line.code} · ${line.name}`).join('、') || row.line_ids.join('、') || '—' },
        { key: 'last_login_at', label: '最近登录', value: (row) => localTime(row.last_login_at) },
        { key: 'edit', label: '操作', sortable: false, render: (row) => <Button variant="secondary" onClick={() => { setSaved(''); setSelection(row); }}>编辑</Button> },
    ];
    const onSaved = (message) => { setSelection(null); setSaved(message); resource.refresh(); };
    return <Card title="用户与权限" className="grid gap-3" actions={<div className="mes-button-row">
        <Button onClick={() => { setSaved(''); setSelection({}); }}><Plus size={16} />新增用户</Button>
        <Button variant="secondary" onClick={() => { setSaved(''); setSelection({ batch: true }); }}>批量注册</Button>
    </div>}>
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

    return <BatchUserEditor onClose={onClose} onSaved={onSaved} CheckOptions={CheckOptions}
        roles={roles.data?.data} catalog={catalog.data?.data} grantOptions={grantOptions}>
        <ResourceError resource={roles} />
        <ResourceError resource={catalog} />
        {(roles.loading || catalog.loading) && <p role="status">正在读取角色和产线…</p>}
    </BatchUserEditor>;
}

const labelColumns = [
    { key: 'name', label: '模板名称' }, { key: 'type', label: '类型' }, { key: 'size', label: '尺寸（mm）' }, { key: 'barcode_format', label: '条码格式' },
    { key: 'is_default', label: '默认', value: (row) => row.is_default ? '默认模板' : '—' },
    { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '已启用' : '已停用'}</Badge> },
    { key: 'fields_config', label: '打印字段', value: (row) => Object.entries(row.fields_config ?? {}).filter(([, active]) => active).map(([key]) => key).join('、') || '—' },
];

function LabelTemplates() {
    const page = usePageQuery();
    const resource = useSettingsResource(`label-templates?${page.params}`);
    return <Card title="标签模板" className="grid gap-3">
        <SearchBox label="搜索标签模板" onSearch={page.search} />
        <ResourceError resource={resource} />
        <DataTable label="标签模板" columns={labelColumns} rows={resource.data?.data ?? []} loading={resource.loading} searchable={false} />
        <Pagination meta={resource.data?.meta} onChange={page.setPage} />
    </Card>;
}

function ErpStatus() {
    const resource = useSettingsResource('erp-sync/status');
    const data = resource.data?.data;
    const sources = [['purchase', '采购'], ['bom', '物料清单 BOM'], ['sales', '销售']];
    const conditions = { fresh: ['最新', 'ok'], stale: ['已过期', 'warning'], missing: ['暂无快照', 'neutral'], unavailable: ['同步不可用', 'danger'] };
    return <Card title="ERP 同步状态" className="grid gap-3" actions={<Button variant="secondary" onClick={resource.refresh}>刷新状态</Button>}>
        <ResourceError resource={resource} />
        {resource.loading && !data && <p role="status">正在读取 ERP 同步状态…</p>}
        {data && <>
            <div className="flex flex-wrap items-center gap-3 tabular-nums"><Server size={20} /><Badge tone={data.configured ? 'ok' : 'warning'}>{data.configured ? '已配置' : '未配置'}</Badge>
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
        </>}
    </Card>;
}

const actions = { created: '新增', updated: '修改', deleted: '删除' };
const auditColumns = [
    { key: 'created_at', label: '时间', value: (row) => localTime(row.created_at) }, { key: 'user', label: '操作人', value: (row) => row.user?.name },
    { key: 'action', label: '动作', value: (row) => actions[row.action] ?? row.action }, { key: 'entity_type', label: '对象类型' }, { key: 'entity_id', label: '对象 ID', numeric: true },
    { key: 'changes', label: '变更内容', sortable: false, render: (row) => row.changes?.length ? <details>
        <summary>{row.changes.length} 项变更</summary>
        <ul>{row.changes.map(({ field, before, after }) => <li key={field} className="break-all">{field} · {String(before ?? '—')} → {String(after ?? '—')}</li>)}</ul>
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
                    pattern="[0-9]{4,8}" maxLength={8} required error={error?.details?.errors?.pin?.[0]} />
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
    return <div className="mes-stack"><PasswordSettings /><PinSettings /></div>;
}

function CertificationsSettings() {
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
            setError(failure.message);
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
            setError(failure.message);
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

function QualificationsSettings() {
    const [mode, setMode] = useState('capability');
    const id = useId();
    return <div className="mes-stack">
        <AnimatedTabs id={id} label="授权方式" value={mode} onChange={setMode} tabs={[
            { value: 'capability', label: '按能力授权（推荐）' },
            { value: 'station', label: '按工位直授（特例）' },
        ]} />
        <div role="tabpanel" id={`${id}-panel-${mode}`} aria-labelledby={`${id}-tab-${mode}`}>
            <QualificationRoster key={mode} capabilityMode={mode === 'capability'} />
        </div>
    </div>;
}

function QualificationRoster({ capabilityMode }) {
    const { role, can, user } = useAuth();
    const canAssign = role === 'admin' || can('execution.supervise');
    const canApprove = (capabilityMode && role === 'admin') || can('execution.engineer') || can('execution.quality');
    const [filterUserId, setFilterUserId] = useState('');
    const [filterStationId, setFilterStationId] = useState('');
    const [craftIds, setCraftIds] = useState(null);
    const params = new URLSearchParams();
    const listPath = capabilityMode ? 'capability-qualifications' : 'qualifications';
    const qualificationName = capabilityMode ? '能力资格' : '工位上岗资格';
    const targetName = capabilityMode ? '工位能力' : '工位';
    const approveName = capabilityMode ? '关键能力确认' : '关键工位确认';
    if (filterUserId) params.set('user_id', filterUserId);
    if (filterStationId) params.set(capabilityMode ? 'capability_id' : 'workstation_id', filterStationId);
    const query = params.size ? `qualifications?${params}` : 'qualifications';
    const resource = useSettingsResource(query);
    const payload = resource.data?.data;
    const rows = (capabilityMode ? payload?.capability_items : payload?.items) ?? [];
    const users = payload?.users ?? [];
    const workstations = payload?.workstations ?? [];
    const capabilities = payload?.capabilities ?? [];
    const crafts = payload?.crafts ?? [];
    const [userId, setUserId] = useState('');
    const [stationId, setStationId] = useState('');
    const existingCraftIds = capabilityMode
        ? rows.find((row) => String(row.user_id) === userId && String(row.workstation_type_id) === stationId)?.craft_ids
        : undefined;
    const selectedCraftIds = craftIds ?? existingCraftIds;
    const [validUntil, setValidUntil] = useState(() => new Date(Date.now() + 365 * 86400_000).toISOString().slice(0, 10));
    const [pendingDelete, setPendingDelete] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    async function saveQualification(event) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await api(`${endpoint}/${listPath}`, {
                method: 'POST',
                body: {
                    user_id: Number(userId), valid_until: validUntil,
                    ...(capabilityMode
                        ? { workstation_type_id: Number(stationId), ...(selectedCraftIds ? { craft_ids: selectedCraftIds } : {}) }
                        : { workstation_id: Number(stationId) }),
                },
            });
            setNotice(`${qualificationName}已授予。`);
            setCraftIds(null);
            setUserId('');
            setStationId('');
            resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    async function approveQualification(row) {
        if (busy) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await api(`${endpoint}/${listPath}/${row.id}/approve`, { method: 'POST', body: {} });
            setNotice(`已确认 ${row.user_name} 的${capabilityMode ? '关键能力' : '关键工位资质'} · ${row.capability_code ?? row.workstation_code}。`);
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
            await api(`${endpoint}/${listPath}/${pendingDelete.id}`, { method: 'DELETE' });
            setPendingDelete(null);
            setNotice(`${qualificationName}已撤销。`);
            resource.refresh();
        } catch (failure) {
            setError(validationMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    const todayStr = new Date().toISOString().slice(0, 10);
    const userOptions = users.map((u) => ({ value: String(u.id), label: `${u.name} (${u.username} · #${u.id})` }));
    const stationOptions = capabilityMode
        ? capabilities.map((item) => ({ value: String(item.id), label: `${item.code} · ${item.name}` }))
        : workstations.map((w) => ({ value: String(w.id), label: `${w.line_code ?? ''} · ${w.code} · ${w.name}` }));
    const target = (row) => capabilityMode ? `${row.capability_code} · ${row.capability_name}` : `${row.workstation_code} · ${row.workstation_name}`;
    const craftNames = new Map(crafts.map((craft) => [craft.id, craft.name]));
    const approvalBlocker = (row) => {
        if (row.user_id === user?.id || row.assigned_by === user?.id) return '须由授权人和被授权人之外的人员确认。';
        if (row.valid_until < todayStr) return '请先续期，已过期的资格不能确认。';
        return undefined;
    };
    const columns = [
        { key: 'user_name', label: '员工', value: (row) => `${row.user_name} (${row.username} · #${row.user_id})` },
        ...(!capabilityMode ? [{ key: 'line_code', label: '产线', value: (row) => `${row.line_code} · ${row.line_name}` }] : []),
        { key: 'target', label: targetName, value: target },
        ...(capabilityMode && crafts.length ? [{ key: 'craft_ids', label: '作业工种', value: (row) =>
            (row.craft_ids ?? []).map((craft) => craftNames.get(craft)).filter(Boolean).join('、') || '—' }] : []),
        { key: 'valid_until', label: '有效期至', numeric: true },
        { key: 'assigned_by_name', label: '授权人', value: (row) => row.assigned_by_name ?? `#${row.assigned_by}` },
        { key: 'approved_by_name', label: approveName, render: (row) => row.approved_by_name
            ? <Badge tone="ok">{row.approved_by_name}</Badge>
            : <Badge tone="neutral">未确认</Badge> },
        { key: 'status', label: '状态', render: (row) => {
            const valid = String(row.valid_until ?? '') >= todayStr;
            return <Badge tone={valid ? 'ok' : 'danger'}>{valid ? '有效' : '已过期'}</Badge>;
        } },
        { key: 'actions', label: '操作', sortable: false, render: (row) => (
            <div className="mes-button-row">
                {canApprove && !row.approved_by && (
                    <Button variant="secondary" disabled={busy || Boolean(approvalBlocker(row))} title={approvalBlocker(row)}
                        onClick={() => approveQualification(row)}>{approveName}</Button>
                )}
                {canAssign && (
                    <Button variant="ghost" disabled={busy} onClick={() => setPendingDelete(row)}>撤销</Button>
                )}
            </div>
        ) },
    ];

    return <div className="mes-stack">
        <ResourceError resource={resource} />
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        {canAssign && <Card title={`授予${qualificationName}`}>
            <form onSubmit={saveQualification} className="grid gap-3">
                {capabilityMode && <p>拥有能力资格的员工，在其已分配产线下所有具备该能力的工位均可上岗。</p>}
                <div className="grid gap-3 sm:grid-cols-3">
                    <Select label={capabilityMode ? '员工' : '员工（须已分配目标产线）'} required disabled={busy} value={userId}
                        onChange={(event) => { setUserId(event.target.value); setCraftIds(null); }}
                        options={[{ value: '', label: '请选择员工' }, ...userOptions]} />
                    <Select label={targetName} required disabled={busy} value={stationId}
                        onChange={(event) => { setStationId(event.target.value); setCraftIds(null); }}
                        options={[{ value: '', label: `请选择${targetName}` }, ...stationOptions]} />
                    <Input label="有效期至" type="date" required disabled={busy} value={validUntil} onChange={(event) => setValidUntil(event.target.value)} />
                </div>
                {capabilityMode && crafts.length > 0 && <fieldset disabled={busy}>
                    <CheckOptions title="作业工种（可选）" options={crafts.map(({ id, name }) => [id, name])} selected={selectedCraftIds ?? []} onChange={setCraftIds} />
                </fieldset>}
                <div><Button type="submit" disabled={busy}><Plus size={16} />{busy ? '保存中…' : `授予${qualificationName}`}</Button></div>
            </form>
        </Card>}
        <Card title={`${qualificationName}名册`} actions={<div className="mes-button-row">
            <Select aria-label="按员工筛选" value={filterUserId} onChange={(event) => setFilterUserId(event.target.value)}
                options={[{ value: '', label: '全部员工' }, ...userOptions]} />
            <Select aria-label={capabilityMode ? '按能力筛选' : '按工位筛选'} value={filterStationId} onChange={(event) => setFilterStationId(event.target.value)}
                options={[{ value: '', label: `全部${targetName}` }, ...stationOptions]} />
        </div>}>
            <DataTable label={`${qualificationName}名册`} columns={columns} rows={rows} loading={resource.loading} searchable={false} />
        </Card>
        <ConfirmDialog open={Boolean(pendingDelete)} title={`撤销${qualificationName}`} onCancel={() => setPendingDelete(null)} onConfirm={confirmDelete} busy={busy} destructive>
            {pendingDelete && <p>确认撤销 {pendingDelete.user_name} 的上岗资格（{target(pendingDelete)}）吗？</p>}
        </ConfirmDialog>
    </div>;
}

export default function SettingsPage() {
    const { role, user, can } = useAuth();
    const [searchParams, setSearchParams] = useSearchParams();
    const selected = searchParams.get('tab');
    const id = useId();
    const admin = role === 'admin';
    const supervisor = role === 'supervisor' || can('execution.supervise');
    const canManageLotSequences = admin || can('execution.engineer') || can('tab:production');
    const qualReviewer = can('execution.engineer') || can('execution.quality');
    const tabs = [
        { value: 'terminals', label: '工位终端与工牌', component: TerminalSettings, allowed: admin },
        { value: 'qualifications', label: '工位上岗资格', component: QualificationsSettings, allowed: admin || supervisor || qualReviewer },
        { value: 'shift-time', label: '班报与工时补正', component: ShiftTimeReportTab, allowed: admin || supervisor || can('execution.operate') },
        { value: 'certifications', label: '人员资质证书', component: CertificationsSettings, allowed: admin || supervisor },
        { value: 'users', label: '用户与权限', component: UserSettings, allowed: admin },
        { value: 'labels', label: '标签模板', component: LabelTemplates, allowed: admin },
        { value: 'lot-sequences', label: '发号规则', component: LotSequencesTab, allowed: canManageLotSequences },
        { value: 'erp', label: 'ERP 同步状态', component: ErpStatus, allowed: admin },
        { value: 'audit', label: '审计日志', component: AuditLogs, allowed: admin },
        { value: 'security', label: '账号安全', component: AccountSecurity, allowed: Boolean(user?.id) },
    ].filter((tab) => tab.allowed);
    const defaultTab = admin ? 'terminals' : supervisor ? 'shift-time' : canManageLotSequences ? 'lot-sequences' : 'security';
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
            <div className="overflow-x-auto"><div className="min-w-max"><AnimatedTabs id={id} tabs={tabs} label="设置模块" value={active.value} onChange={selectTab} /></div></div>
            <div role="tabpanel" id={`${id}-panel-${active.value}`} aria-labelledby={`${id}-tab-${active.value}`}>
                {active.value === 'lot-sequences'
                    ? <LotSequencesTab key={`${productId}:${purpose}:${autoCreate}`} initialProductId={productId} initialPurpose={purpose} autoCreate={autoCreate} />
                    : <Panel />}
            </div>
        </> : <AccessDenied title="系统设置" />}
    </PageTransition>;
}
