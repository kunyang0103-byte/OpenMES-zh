import React, { useState } from 'react';
import {
    Building2, CalendarClock, CircleUserRound, FolderSync, History, ListOrdered, RefreshCw, Search, Settings2, ShieldCheck, UsersRound,
} from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Workbench, { WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { formatDateTime } from '../../lib/format.js';
import { CheckOptions, ResourceError, useSettingsResource, validationMessage } from '../settings/CapabilitiesSettings.jsx';
import WorkbenchPermissions, { roleLabel } from '../settings/WorkbenchPermissions.jsx';

const endpoint = `${MES_API}/settings/ad-directory`;
const views = [
    { value: 'users', label: '目录人员', icon: UsersRound },
    { value: 'rules', label: '角色映射规则', icon: ListOrdered },
    { value: 'config', label: '连接与同步配置', icon: Settings2 },
    { value: 'runs', label: '同步记录', icon: History },
];
const statuses = { running: '同步中', succeeded: '同步成功', partial: '部分冲突', failed: '同步失败' };
const tones = { running: 'info', succeeded: 'ok', partial: 'warning', failed: 'danger' };
const triggers = { manual: '手动', schedule: '定时', cli: '命令行' };
const plans = { '0 2 * * *': '每天 02:00', '0 */6 * * *': '每 6 小时', '0 * * * *': '每小时', '*/30 * * * *': '每 30 分钟' };
const sources = { database: '本租户配置', file: '私有配置文件', env: '环境配置', unconfigured: '待配置' };
const accessSources = {
    ad_disabled: ['AD 已停用', 'danger'], override_allow: ['个人放行', 'ok'], override_deny: ['个人禁止', 'danger'],
    whitelist: ['白名单放行', 'ok'], outside_whitelist: ['白名单外', 'warning'],
};
const option = ([value, label]) => ({ value, label });
const date = (time) => time ? formatDateTime(time) : '尚未同步';
const summary = (run) => `同步 ${run.synced_count} 人，新增 ${run.created_count}，更新 ${run.updated_count}，关联 ${run.linked_count}，停用 ${run.disabled_count}，复职 ${run.reenabled_count}，跳过 ${run.skipped_non_employee_count}，冲突 ${run.conflict_count}。`;

function SearchBox({ keyword, onSearch }) {
    return <form className="flex items-end gap-2" onSubmit={(event) => {
        event.preventDefault();
        onSearch(new FormData(event.currentTarget).get('q').trim());
    }}>
        <Input label="搜索人员" placeholder="姓名、工号、域账号或岗位" name="q" type="search" defaultValue={keyword} maxLength={120} />
        <Button type="submit" variant="secondary"><Search size={15} aria-hidden="true" />搜索</Button>
    </form>;
}

function differs(left, right) {
    return left.length !== right.length || left.some((value) => !right.includes(value));
}

function LineChoices({ title = '所属产线', lines, selected, onChange }) {
    return <CheckOptions title={title} selected={selected} onChange={onChange}
        options={lines.map((line) => [line.id, `${line.code} · ${line.name}${line.is_active === false ? '（已停用）' : ''}`])} />;
}

function RightsDialog({ person, roles, lines, onClose, onSave, busy, error }) {
    const { user } = useAuth();
    const [override, setOverride] = useState(person.ad_login_override ?? '');
    const [reason, setReason] = useState(person.ad_login_override_reason ?? '');
    const [roleIds, setRoleIds] = useState(person.role_ids);
    const [permissions, setPermissions] = useState(person.workbench_permissions ?? []);
    const [lineIds, setLineIds] = useState(person.line_ids);
    const admin = roles.some((role) => role.name === 'Admin' && person.role_ids.includes(role.id));
    const mixed = roleIds.length > 1 && roles.some((role) => role.name === 'After Sales' && roleIds.includes(role.id));
    const body = {};
    if (differs(roleIds, person.role_ids)) body.role_ids = roleIds;
    if (differs(permissions, person.workbench_permissions ?? [])) body.workbench_permissions = permissions;
    if (differs(lineIds, person.line_ids)) body.line_ids = lineIds;
    if (override !== (person.ad_login_override ?? '') || (override && reason !== (person.ad_login_override_reason ?? ''))) {
        body.ad_login_override = override || null;
        if (override) body.ad_login_override_reason = reason.trim() || null;
    }
    const canSubmit = !busy && !mixed && Object.keys(body).length > 0;

    return <AnimatedModal open size="xl" busy={busy} title={`配置权限与登录例外 · ${person.name}`} onClose={onClose}>
        <form className="grid gap-4" onSubmit={(event) => { event.preventDefault(); if (canSubmit) onSave(body); }}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="mes-muted">工号 {person.employee_no} · 域账号 {person.ad_account}</p>
                {person.ad_rights_customized && !admin && <Button variant="secondary" disabled={busy}
                    onClick={() => onSave({ reset_rights_to_rules: true })}>恢复按规则自动分配</Button>}
            </div>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <fieldset className="grid gap-4" disabled={busy}>
                <Select label="工作台登录策略" name="ad_login_override" value={override} onChange={(event) => setOverride(event.target.value)}
                    hint={person.ad_disabled ? 'AD 已停用，复职前无法登录。' : '个人例外优先于部门策略，后续同步会保留此设置。'}>
                    <option value="">按部门白名单自动继承</option>
                    <option value="allow" disabled={person.ad_disabled}>单独放行登录</option>
                    <option value="deny" disabled={person.id === user?.id}>单独禁止登录</option>
                </Select>
                {override && <Input label="例外原因（选填）" name="ad_login_override_reason" value={reason} maxLength={255}
                    disabled={person.ad_disabled && override === 'allow'} onChange={(event) => setReason(event.target.value)} />}
                <p className="mes-muted">手动修改角色、模块权限或产线后，后续同步会保留这些调整。单独修改登录策略不影响权限分配。</p>
                <WorkbenchPermissions roles={roles} roleIds={roleIds} setRoleIds={setRoleIds}
                    permissions={permissions} setPermissions={setPermissions} />
                {mixed && <InlineAlert tone="warning">售后账号必须单独使用售后角色。</InlineAlert>}
                <LineChoices lines={lines} selected={lineIds} onChange={setLineIds} />
                {!lineIds.length && <p className="mes-muted">未分配产线可能导致工单和流转卡列表为空。</p>}
            </fieldset>
            <div className="flex justify-end gap-2">
                <Button variant="secondary" onClick={onClose} disabled={busy}>取消</Button>
                <Button type="submit" disabled={!canSubmit}>保存权限</Button>
            </div>
        </form>
    </AnimatedModal>;
}

function RightsSummary({ person, roles }) {
    const assigned = roles.filter((role) => person.role_ids.includes(role.id));
    const admin = assigned.some((role) => role.name === 'Admin');
    return <div className="grid max-w-56 justify-items-start gap-1 break-words">
        <strong>{assigned.map(roleLabel).join('、') || '未分配角色'}</strong>
        {admin ? <Badge>管理员保护</Badge> : person.ad_rights_customized ? <Badge tone="warning">手动调整</Badge>
            : <Badge tone="info">{person.ad_matched_rule ? `规则：${person.ad_matched_rule}` : '默认分配'}</Badge>}
        <span className="mes-muted">工作台直接权限 {person.workbench_permissions?.length ?? 0} 项</span>
        <span className="mes-muted">{person.lines.map((line) => line.name).join('、') || '未分配产线'}</span>
    </div>;
}

function AccessBadge({ person }) {
    const [label, tone] = accessSources[person.ad_disabled ? 'ad_disabled' : person.login_policy_source]
        ?? (person.workbench_login_enabled ? ['全员放行', 'ok'] : ['默认禁止', 'neutral']);
    return <div className="grid max-w-48 justify-items-start gap-1">
        <Badge tone={tone} title={person.ad_login_override_reason ?? undefined}>{label}</Badge>
        {person.ad_login_override_reason && <span className="mes-muted break-words">{person.ad_login_override_reason}</span>}
    </div>;
}

function People({ resource, overview, filters, setFilters, busy, save, resetError }) {
    const { user } = useAuth();
    const [editing, setEditing] = useState(null);
    const [dialogError, setDialogError] = useState('');
    const { items = [], departments = [] } = resource.data?.data ?? {};
    const update = (patch) => setFilters({ ...filters, page: 1, ...patch });
    const select = (person) => { resetError(); setDialogError(''); setEditing(person); };
    const columns = [
        { key: 'name', label: '姓名 / 工号', render: (row) => <><strong>{row.name}</strong><div className="mes-mono mes-muted">{row.employee_no}</div></> },
        { key: 'ad_dept_path', label: '部门 / 岗位', render: (row) => <div className="max-w-xs break-words">
            <strong>{row.ad_dept_path || '未分配部门'}</strong>
            <div className="mes-muted">{[row.ad_company, row.ad_title].filter(Boolean).join(' · ') || '—'}</div>
            {row.ad_manager_name && <div className="mes-muted">直属上级 {row.ad_manager_name}</div>}
        </div> },
        { key: 'ad_account', label: '域账号 / 邮箱', render: (row) => <>{row.ad_account}<div className="mes-muted">{row.email || '—'}</div></> },
        { key: 'roles', label: 'MES 角色 / 产线', sortable: false, render: (row) => <RightsSummary person={row} roles={overview.roles} /> },
        { key: 'login_policy_source', label: '登录准入', render: (row) => <AccessBadge person={row} /> },
        { key: 'workbench_login_enabled', label: '工作台登录', render: (row) => <Button
            role="switch" aria-checked={row.workbench_login_enabled} aria-label={`${row.name}的工作台登录`}
            variant={row.workbench_login_enabled ? 'secondary' : 'ghost'} disabled={busy || row.ad_disabled || row.id === user?.id}
            title={row.id === user?.id ? '不能关闭自己的工作台登录' : row.ad_disabled ? '域账号已停用'
                : row.workbench_login_enabled ? '关闭登录将立即吊销活跃会话' : '点击后允许该员工登录工作台'}
            onClick={() => save(row, { workbench_login_enabled: !row.workbench_login_enabled })}>
            {row.workbench_login_enabled ? '已开启' : '已关闭'}</Button> },
        { key: 'edit', label: '权限', sortable: false, render: (row) => <Button variant="secondary" disabled={busy} onClick={() => select(row)}>配置权限与登录例外</Button> },
    ];
    return <Card className="grid gap-4">
        <div className="flex flex-wrap items-end gap-3">
            <SearchBox keyword={filters.q} onSearch={(q) => update({ q })} />
            <Select label="人员状态" name="status" value={filters.status} onChange={(e) => update({ status: e.target.value })}
                options={Object.entries({ all: '全部状态', active: '在职', ad_disabled: '域账号停用', login_enabled: '允许登录', login_disabled: '禁止登录',
                    whitelisted: '命中白名单', outside_whitelist: '白名单外', override: '含个人例外' }).map(option)} />
            <Select label="所属部门" value={filters.dept} onChange={(e) => update({ dept: e.target.value })}>
                <option value="">全部部门</option>
                {departments.map((dept) => <option key={dept} value={dept}>{dept}</option>)}
            </Select>
        </div>
        <ResourceError resource={resource} />
        <DataTable label="集团 AD 目录人员" rows={items} loading={resource.loading} columns={columns} searchable={false}
            emptyTitle="暂无匹配的目录人员" emptyDescription="请调整筛选条件，或在连接与同步配置中启用目录后执行同步。" />
        <Pagination meta={resource.data?.meta} onChange={(page) => update({ page })} />
        {editing && <RightsDialog person={editing} roles={overview.roles} lines={overview.lines} onClose={() => select(null)}
            onSave={async (body) => { if (await save(editing, body, setDialogError)) setEditing(null); }} busy={busy} error={dialogError} />}
    </Card>;
}

const linePolicies = {
    none: '不自动分配产线', all_lines: '自动分配当前全部启用产线', selected_lines: '分配指定产线',
};

function MappingPermissions({ roles, roleName, permissions, onRole, onPermissions }) {
    const selected = roles.find((role) => role.name === roleName);
    return <div className="grid gap-2">
        <p className="mes-muted">系统角色仅选一个，岗位预设会同时更新角色与模块权限。自动分配不包含管理员和售后。</p>
        <WorkbenchPermissions roles={roles} roleIds={selected ? [selected.id] : []}
            setRoleIds={(ids) => {
                const role = roles.find((item) => item.id === ids.at(-1));
                if (role) onRole(role.name);
            }}
            permissions={permissions} setPermissions={onPermissions} />
    </div>;
}

function RuleDialog({ rule, roles, lines, departments, onClose, onSubmit }) {
    const [name, setName] = useState(rule?.name ?? '');
    const [dept, setDept] = useState(rule?.dept_prefix ?? '');
    const [titles, setTitles] = useState(rule?.title_keywords?.join('，') ?? '');
    const [role, setRole] = useState(rule?.role_name ?? roles.find((item) => item.name === 'Operator')?.name ?? roles[0]?.name);
    const [permissions, setPermissions] = useState(rule?.workbench_permissions ?? []);
    const [lineIds, setLineIds] = useState(rule?.line_ids ?? []);
    const [error, setError] = useState('');

    function submit(event) {
        event.preventDefault();
        const prefix = dept.replace(/^[\s/]+|[\s/]+$/g, '');
        const keywords = [...new Set(titles.split(/[,，、]/).map((value) => value.trim()).filter(Boolean))];
        if (!name.trim()) return setError('请填写规则名称。');
        if (!prefix && !keywords.length) return setError('请至少填写一个部门前缀或岗位关键字。');
        if (keywords.length > 30 || keywords.some((keyword) => keyword.length > 100)) return setError('最多填写 30 个岗位关键字，每个不超过 100 个字符。');
        if (!roles.some((item) => item.name === role)) return setError('请选择有效的系统角色。');
        if (lineIds.some((id) => !lines.some((line) => line.id === id))) return setError('请移除已失效的产线或重新选择。');
        onSubmit({ name: name.trim(), dept_prefix: prefix, title_keywords: keywords, role_name: role, workbench_permissions: permissions, line_ids: lineIds });
    }

    return <AnimatedModal open title={rule ? '编辑规则' : '新增规则'} size="xl" onClose={onClose}>
        <form className="grid gap-4" onSubmit={submit}>
            <div className="grid gap-3 sm:grid-cols-2">
                <Input label="规则名称" name="rule_name" maxLength={100} value={name} onChange={(e) => setName(e.target.value)} />
                <Input label="匹配部门前缀（可选）" name="dept_prefix" list="ad-rule-departments" maxLength={512}
                    value={dept} onChange={(e) => setDept(e.target.value)} placeholder="输入或选择已同步部门" />
                <datalist id="ad-rule-departments">{departments.map((path) => <option key={path} value={path} />)}</datalist>
            </div>
            <Input label="岗位关键字（可选）" name="title_keywords" value={titles} onChange={(e) => setTitles(e.target.value)}
                placeholder="工艺工程师，工艺技术员" hint="用逗号分隔，匹配任一关键字。填写部门前缀后，人员还需属于该部门或其下级部门。" />
            <MappingPermissions roles={roles} roleName={role} onRole={setRole} permissions={permissions} onPermissions={setPermissions} />
            <LineChoices title="指定产线（留空沿用默认产线策略）" lines={lines} selected={lineIds} onChange={setLineIds} />
            {lineIds.length > 0 && <Button variant="ghost" onClick={() => setLineIds([])}>清空指定产线</Button>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="flex justify-end gap-2">
                <Button variant="secondary" onClick={onClose}>取消</Button>
                <Button type="submit">确定规则</Button>
            </div>
        </form>
    </AnimatedModal>;
}

function MappingRules({ overview, departments, draft, setDraft, busy, save, reapply }) {
    const [editing, setEditing] = useState(null);
    const [confirming, setConfirming] = useState(false);
    const current = { ...overview.config, ...draft };
    const roles = overview.roles.filter((role) => !['Admin', 'After Sales'].includes(role.name));
    const lines = overview.lines.filter((line) => line.is_active !== false);
    const rules = current.role_mapping_rules ?? [];
    const assignment = current.default_line_assignment ?? 'none';
    const defaultIds = current.default_line_ids ?? [];
    const validIds = defaultIds.filter((id) => lines.some((line) => line.id === id));
    const staleLines = assignment === 'selected_lines' && defaultIds.length !== validIds.length;
    const dirty = Object.keys(draft).length > 0;
    const change = (key, value) => setDraft((previous) => ({ ...previous, [key]: value }));
    const roleName = (name) => {
        const role = roles.find((item) => item.name === name);
        return role ? roleLabel(role) : '角色已失效';
    };

    function move(index, offset) {
        const next = [...rules];
        next.splice(index + offset, 0, next.splice(index, 1)[0]);
        change('role_mapping_rules', next);
    }

    function setRule(rule) {
        const next = [...rules];
        next[editing] = rule;
        change('role_mapping_rules', next);
        setEditing(null);
    }

    return <div className="grid min-w-0 gap-4">
        <fieldset disabled={busy} className="grid min-w-0 gap-4">
            <Card title="默认兜底权限与产线" className="grid gap-4">
                <p>默认系统角色 · <strong>{roleName(current.default_role_name)}</strong>，未命中任何规则时使用以下权限。</p>
                <MappingPermissions roles={roles} roleName={current.default_role_name} permissions={current.default_workbench_permissions ?? []}
                    onRole={(name) => change('default_role_name', name)} onPermissions={(grants) => change('default_workbench_permissions', grants)} />
                <Select name="default_line_assignment" label="默认产线分配策略" value={assignment} options={Object.entries(linePolicies).map(option)}
                    onChange={(event) => change('default_line_assignment', event.target.value)} />
                {assignment === 'selected_lines' && <LineChoices title="默认产线" lines={lines} selected={validIds}
                    onChange={(ids) => change('default_line_ids', ids)} />}
                {staleLines && <InlineAlert tone="warning" actions={<Button variant="secondary"
                    onClick={() => change('default_line_ids', validIds)}>移除失效产线</Button>}>
                    默认产线中有 {defaultIds.length - validIds.length} 条已停用或删除，重算时会自动跳过。
                </InlineAlert>}
            </Card>
            <Card title="岗位与部门自动映射规则" className="grid gap-3"
                actions={<Button disabled={rules.length >= 100} onClick={() => setEditing(rules.length)}>新增规则</Button>}>
                <p className="mes-muted">从上到下匹配，首条命中即生效。保存后立即更新在职人员，保留手动调整，始终跳过管理员。</p>
                {!rules.length && <InlineAlert tone="info">尚未新增规则，自动分配的人员将使用默认权限与产线。</InlineAlert>}
                <ol className="grid gap-3">{rules.map((rule, i) => <li key={i} className="grid gap-2 rounded-md border border-slate-200 p-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <strong className="break-words">{i + 1}. {rule.name}</strong>
                        <div className="flex flex-wrap gap-2">
                            <Button variant="ghost" disabled={i === 0} onClick={() => move(i, -1)}>上移</Button>
                            <Button variant="ghost" disabled={i === rules.length - 1} onClick={() => move(i, 1)}>下移</Button>
                            <Button variant="secondary" onClick={() => setEditing(i)}>编辑</Button>
                            <Button variant="ghost" onClick={() => change('role_mapping_rules', rules.filter((_, index) => index !== i))}>删除</Button>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="break-all">{rule.dept_prefix || '不限部门'}</span>
                        {rule.title_keywords?.length ? rule.title_keywords.map((keyword) => <Badge key={keyword}>{keyword}</Badge>) : <Badge>不限岗位</Badge>}
                    </div>
                    <p className="mes-muted">{roleName(rule.role_name)} · 工作台权限 {rule.workbench_permissions?.length ?? 0} 项 · {rule.line_ids?.length
                        ? rule.line_ids.map((id) => lines.find((line) => line.id === id)?.name ?? '产线已失效').join('、')
                        : `沿用默认策略（${linePolicies[assignment]}）`}</p>
                </li>)}</ol>
            </Card>
            <div className="flex flex-wrap items-center justify-end gap-2">
                {dirty && <span className="mes-muted">批量重算前请先保存规则。</span>}
                <Button variant="secondary" disabled={dirty} onClick={() => setConfirming(true)}>按规则重算全部人员（含手动调整）</Button>
                <Button disabled={!dirty || staleLines || !roles.some((role) => role.name === current.default_role_name)} onClick={save}>保存规则并自动应用</Button>
            </div>
        </fieldset>
        {editing !== null && <RuleDialog rule={rules[editing]} roles={roles} lines={lines} departments={departments}
            onClose={() => setEditing(null)} onSubmit={setRule} />}
        <ConfirmDialog open={confirming} title="确认覆盖手动调整的权限？" destructive busy={busy} confirmLabel="确认重算"
            onCancel={() => setConfirming(false)} onConfirm={() => { setConfirming(false); reapply(); }}>
            <p>将按已保存的规则重新分配所有在职 AD 人员的角色、工作台权限与产线，清除手动调整。管理员和个人登录例外不受影响。</p>
        </ConfirmDialog>
    </div>;
}

function LoginAccessPolicy({ current, change, browse, reading }) {
    const [directory, setDirectory] = useState(null);
    const [keyword, setKeyword] = useState('');
    const [manualPath, setManualPath] = useState('');
    const [error, setError] = useState('');
    const prefixes = current.allowed_dept_prefixes ?? [];
    const whitelist = current.login_access_policy === 'dept_whitelist';
    const visible = directory?.items.filter(({ path }) => path.toLowerCase().includes(keyword.trim().toLowerCase())) ?? [];

    function selectPath(value, checked) {
        const path = value.replace(/^[\s/]+|[\s/]+$/gu, '');
        if (!path || path.length > 512) return setError('请填写不超过 512 个字符的有效部门路径。');
        if (checked && prefixes.includes(path)) return setError('该部门已在白名单中。');
        if (checked && prefixes.length >= 200) return setError('最多可选择 200 个部门。');
        setError('');
        change('allowed_dept_prefixes', checked ? [...prefixes, path] : prefixes.filter((item) => item !== path));
        if (checked && value === manualPath) setManualPath('');
    }

    return <Card title="登录准入范围（部门白名单）" className="grid gap-4 lg:col-span-2">
        <Select label="准入模式" name="login_access_policy" value={current.login_access_policy ?? 'all'}
            onChange={(event) => change('login_access_policy', event.target.value)}>
            <option value="dept_whitelist">仅允许白名单部门登录（推荐）</option>
            <option value="all">允许全部已同步人员登录</option>
        </Select>
        {whitelist ? <>
            <p className="mes-muted">选择部门后，其下级部门也会获准登录。保存后立即生效，失去登录权限的人员将退出工作台。个人例外优先，离职账号始终禁止登录。</p>
            {prefixes.length === 0
                ? <InlineAlert tone="warning">当前未勾选任何允许登录部门，保存后除单人放行外，所有 AD 人员将无法登录工作台。</InlineAlert>
                : <div className="flex flex-wrap gap-2" aria-label="已选部门">
                    {prefixes.map((path) => <Badge key={path} tone="ok" className="max-w-full whitespace-normal break-all">
                        {path}<button type="button" className="ml-2" aria-label={`移除部门 ${path}`} onClick={() => selectPath(path, false)}>×</button>
                    </Badge>)}
                </div>}
            <div className="flex flex-wrap items-end gap-2">
                <Input label="手动添加部门路径" name="manual_dept_path" value={manualPath} maxLength={512} placeholder="示例制造部/示例一厂"
                    onChange={(event) => setManualPath(event.target.value)} onKeyDown={(event) => {
                        if (event.key === 'Enter' && !event.nativeEvent.isComposing) {
                            event.preventDefault();
                            selectPath(manualPath, true);
                        }
                    }} />
                <Button variant="secondary" disabled={!manualPath.trim()} onClick={() => selectPath(manualPath, true)}>添加部门</Button>
                <Button variant="secondary" onClick={() => {
                    setDirectory(null);
                    setKeyword('');
                    browse(setDirectory, setError);
                }}><Building2 size={16} aria-hidden="true" />{reading ? '正在读取组织架构…' : '从 AD 读取组织架构'}</Button>
            </div>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {directory && <div className="grid gap-3">
                <p className="mes-muted" role="status">读取到 {directory.items.length} 个组织单元，在职员工 {directory.total_active_employees} 人。</p>
                <Input label="筛选组织单元" name="ou_search" type="search" value={keyword} onChange={(event) => setKeyword(event.target.value)}
                    onKeyDown={(event) => { if (event.key === 'Enter') event.preventDefault(); }} />
                <ul className="grid max-h-80 gap-2 overflow-auto" aria-label="组织单元">
                    {visible.map(({ path, dn, direct_active_count: direct, subtree_active_count: total }) => (
                        <li key={dn} className="flex flex-wrap items-center justify-between gap-2">
                            <label className="flex min-w-0 flex-1 items-center gap-2">
                                <input type="checkbox" checked={prefixes.includes(path)} onChange={(event) => selectPath(path, event.target.checked)} />
                                <span className="break-all">{path}</span>
                                <span className="mes-muted shrink-0">直属 {direct} 人 · 含子部门 {total} 人</span>
                            </label>
                            <Button variant="ghost" title={path} onClick={() => change('sync_base_dn', dn)}>设为同步范围</Button>
                        </li>
                    ))}
                </ul>
                {!visible.length && <p className="mes-muted">没有符合条件的组织单元。</p>}
            </div>}
        </> : <label className="flex items-center gap-2">
            <input type="checkbox" name="default_workbench_login_enabled" checked={current.default_workbench_login_enabled ?? true}
                onChange={(event) => change('default_workbench_login_enabled', event.target.checked)} />默认允许所有已同步人员登录工作台
        </label>}
    </Card>;
}

function Configuration({ config, draft, setDraft, busy, save, test, browse, reading }) {
    const { user } = useAuth();
    const current = { ...config, ...draft };
    const change = (key, value) => setDraft((previous) => ({
        ...previous, [key]: key === 'port' ? (value === '' ? null : Number(value)) : value,
    }));
    const field = (key, label, extra) => <Input label={label} name={key} value={current[key] ?? ''}
        onChange={(e) => change(key, e.target.value)} {...extra} />;
    const toggle = (key, label) => <label className="flex items-center gap-2">
        <input type="checkbox" name={key} checked={Boolean(current[key])} onChange={(e) => change(key, e.target.checked)} />{label}
    </label>;
    const [custom, setCustom] = useState(!Object.hasOwn(plans, current.sync_cron));
    return <form onSubmit={(e) => { e.preventDefault(); save(); }}>
        <fieldset disabled={busy} className="grid gap-4 lg:grid-cols-2">
            <Card title="连接与证书" actions={<Badge>{sources[config.config_source]}</Badge>} className="grid content-start gap-3">
                {toggle('is_enabled', '启用集团 AD 登录与同步')}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Select label="加密协议" value={current.use_starttls ? 'starttls' : 'ldaps'} options={[
                        { value: 'ldaps', label: 'LDAPS' }, { value: 'starttls', label: 'StartTLS' },
                    ]} onChange={(event) => {
                        const starttls = event.target.value === 'starttls';
                        setDraft({ ...draft, use_starttls: starttls, port: null,
                            server: current.server?.replace(/^ldaps?:\/\//i, starttls ? 'ldap://' : 'ldaps://') ?? '' });
                    }} />
                    {field('port', '端口', { type: 'number', min: 1, max: 65535, placeholder: current.use_starttls ? '389' : '636' })}
                </div>
                {field('server', '目录服务器地址', { placeholder: current.use_starttls ? 'ldap://ad.example.invalid' : 'ldaps://ad.example.invalid', maxLength: 255 })}
                {field('tls_server_name', 'TLS 证书主机名', { placeholder: '留空使用目录服务器主机名' })}
                {user?.tenant_id === null && field('ca_file', '服务器 CA 文件路径', { hint: '填写服务器上的证书绝对路径，或粘贴下方 PEM 证书。' })}
                <label className="mes-field">CA 证书（PEM）
                    <textarea className="mes-input font-mono" rows={4} name="ca_cert_pem" value={draft.ca_cert_pem ?? ''}
                        placeholder={config.has_ca_cert_pem ? '已配置，留空保持不变' : '粘贴受信任的 CA 证书'}
                        disabled={current.clear_ca_cert_pem} onChange={(e) => change('ca_cert_pem', e.target.value)} />
                </label>
                {config.has_ca_cert_pem && <label className="flex items-center gap-2">
                    <input type="checkbox" checked={Boolean(draft.clear_ca_cert_pem)}
                        onChange={(e) => setDraft({ ...draft, ca_cert_pem: '', clear_ca_cert_pem: e.target.checked })} />清空已保存的 PEM 证书
                </label>}
            </Card>
            <div className="grid content-start gap-4">
                <Card title="目录查询范围" className="grid gap-3">
                    {field('base_dn', '登录查询根 DN', { placeholder: 'DC=example,DC=invalid' })}
                    {field('sync_base_dn', '同步范围 DN', { placeholder: '留空使用登录查询根' })}
                    {field('bind_dn', '只读服务账号 DN', { autoComplete: 'off' })}
                    {field('bind_password', '只读服务账号密码', { type: 'password', autoComplete: 'new-password',
                        hint: '更换服务器、端口、加密方式、证书或只读账号时，需重新填写密码。停用时更换且留空将清除原密码。',
                        placeholder: config.has_bind_password ? '已配置，留空保持不变' : '请输入服务账号密码' })}
                </Card>
                <Card title="同步策略" className="grid gap-3">
                    {toggle('require_employee_id', '仅同步有工号的员工')}
                    {toggle('link_existing_by_employee_no', '按工号关联已有账号')}
                    {field('strip_ou_prefix', '省略部门路径前缀', { hint: '填写要省略的路径，多级用 / 分隔。填写 true 可省略首级。' })}
                    {toggle('auto_sync_enabled', '按工厂时区自动同步')}
                    <Select label="自动同步周期" value={custom ? 'custom' : current.sync_cron} onChange={(e) => {
                        setCustom(e.target.value === 'custom');
                        if (e.target.value !== 'custom') change('sync_cron', e.target.value);
                    }} options={[...Object.entries(plans).map(option), { value: 'custom', label: '自定义周期' }]} />
                    {custom && field('sync_cron', '五段 Cron 表达式', { hint: '按分钟、小时、日、月、星期填写。', required: true })}
                </Card>
            </div>
            <LoginAccessPolicy current={current} change={change} browse={browse} reading={reading}
                key={JSON.stringify([current.server, current.port, current.use_starttls, current.base_dn, current.sync_base_dn, current.strip_ou_prefix, current.require_employee_id])} />
            <p className="mes-muted lg:col-span-2">请在「角色映射规则」中设置默认权限与产线。新员工不会自动加入车间花名册。已停用的域账号将关闭工作台登录并吊销会话。</p>
            <div className="flex flex-wrap justify-end gap-2 lg:col-span-2">
                <Button variant="secondary" onClick={test} disabled={Object.keys(draft).length === 0}>使用当前草稿测试连通性</Button>
                <Button type="submit">保存配置</Button>
            </div>
        </fieldset>
    </form>;
}

function Runs({ resource, setPage }) {
    const columns = [
        { key: 'started_at', label: '开始时间', nowrap: true, value: (row) => date(row.started_at) },
        { key: 'trigger', label: '触发 / 执行人', render: (row) => <>{triggers[row.trigger]}<div className="mes-muted">{row.actor?.name ?? '系统'}</div></> },
        { key: 'status', label: '状态', render: (row) => <Badge tone={tones[row.status]}>{statuses[row.status]}</Badge> },
        { key: 'duration_ms', label: '耗时', value: (row) => row.duration_ms == null ? '—' : `${row.duration_ms} 毫秒` },
        ...Object.entries({ synced: '同步', created: '新增', updated: '更新', linked: '关联', disabled: '停用',
            reenabled: '复职', skipped_non_employee: '跳过', conflict: '冲突' }).map(([key, label]) => ({ key: `${key}_count`, label, numeric: true })),
        { key: 'details', label: '详情', sortable: false, render: (row) => row.error_message || row.error_samples?.length
            ? <details className="min-w-32"><summary className="cursor-pointer">查看原因</summary>
                {row.error_message && <p>{row.error_message}</p>}
                {row.error_samples?.map((item, index) => <p key={index}>{item.employee_no} · {item.reason}</p>)}
            </details> : '—' },
    ];
    return <Card title="同步任务" actions={<Button variant="secondary" onClick={resource.refresh}>刷新记录</Button>}>
        <ResourceError resource={resource} />
        <DataTable label="集团 AD 同步记录" rows={resource.data?.data ?? []} columns={columns} loading={resource.loading} searchable={false}
            emptyTitle="尚无同步记录" emptyDescription="首次同步后，可在这里查看任务状态及冲突原因。" />
        <Pagination meta={resource.data?.meta} onChange={setPage} />
    </Card>;
}

export default function AdDirectoryPage() {
    const { toast } = useToast();
    const [view, setView] = useState('users');
    const [runPage, setRunPage] = useState(1);
    const [filters, setFilters] = useState({ q: '', status: 'all', dept: '', page: 1 });
    const [draft, setDraft] = useState({});
    const [mappingDraft, setMappingDraft] = useState({});
    const [busy, setBusy] = useState('');
    const [error, setError] = useState('');
    const [tested, setTested] = useState(null);
    const [synced, setSynced] = useState(null);
    const overview = useSettingsResource('ad-directory');
    const users = useSettingsResource(`ad-directory/users?${new URLSearchParams({ ...filters, per_page: 25 })}`, view === 'users' || view === 'rules');
    const runs = useSettingsResource(`ad-directory/runs?page=${runPage}&per_page=25`, view === 'runs');
    const data = overview.data?.data;
    const { config, stats } = data ?? {};
    const last = data?.recent_runs?.[0];
    const testResult = busy === 'test' ? null : (tested ?? config?.last_test_summary);
    const latest = synced && (!last || synced.id >= last.id) ? synced : last;

    async function execute(action, work, report = setError) {
        if (busy) return false;
        setBusy(action);
        report('');
        try {
            await work();
            return true;
        } catch (failure) {
            report(validationMessage(failure));
            return false;
        } finally {
            setBusy('');
        }
    }

    function test(useDraft) {
        const isDraft = useDraft && Object.keys(draft).length > 0;
        return execute('test', async () => {
            try {
                const { data: result } = await api(`${endpoint}/test-connection`, { method: 'POST', body: isDraft ? draft : {} });
                setTested({ ...result, draft: isDraft });
            } catch (failure) {
                setTested({ ok: false, message: validationMessage(failure), draft: isDraft });
            } finally {
                if (!isDraft) overview.refresh();
            }
        });
    }

    function browseOus(show, report) {
        return execute('ous', async () => {
            const { data: organization } = await api(`${endpoint}/ous`, { method: 'POST', body: draft });
            show(organization);
        }, report);
    }

    function saveConfig() {
        return execute('config', async () => {
            await api(`${endpoint}/config`, { method: 'PUT', body: draft });
            setDraft({});
            setTested(null);
            users.refresh();
            overview.refresh();
            toast('集团 AD 配置已保存。', { tone: 'ok' });
        });
    }

    function saveMappings() {
        return execute('rules', async () => {
            await api(`${endpoint}/config`, { method: 'PUT', body: mappingDraft });
            setMappingDraft({});
            users.refresh();
            overview.refresh();
            toast('映射规则已保存，已更新未手动调整的人员权限。', { tone: 'ok' });
        });
    }

    function reapplyMappings() {
        return execute('apply-rules', async () => {
            const { data: counts } = await api(`${endpoint}/apply-role-rules`, { method: 'POST', body: { include_customized: true } });
            users.refresh();
            overview.refresh();
            toast(`已更新 ${counts.applied_count} 人，跳过管理员 ${counts.skipped_admin_count} 人。`, { tone: 'ok' });
        });
    }

    function sync() {
        return execute('sync', async () => {
            try {
                const { data: result } = await api(`${endpoint}/sync`, { method: 'POST', body: {} });
                setSynced(result.run);
                setRunPage(1);
                users.refresh();
            } finally {
                overview.refresh();
                runs.refresh();
            }
        });
    }

    function saveUser(person, body, report) {
        return execute('user', async () => {
            await api(`${endpoint}/users/${person.id}`, { method: 'PATCH', body });
            toast('人员权限已更新。', { tone: 'ok' });
            users.refresh();
            overview.refresh();
        }, report);
    }

    return <Workbench title="集团 AD 管理" icon={FolderSync} subtitle="目录人员与工作台访问权限"
        view={view} views={views} onViewChange={(value) => { setError(''); setView(value); }}
        actions={<>
            <Button variant="secondary" disabled={Boolean(busy) || !config} onClick={() => test(false)}>
                <ShieldCheck size={16} aria-hidden="true" />{busy === 'test' ? '正在测试…' : '测试 AD 连通性'}
            </Button>
            <Button disabled={Boolean(busy) || !config?.is_enabled} onClick={sync}>
                <RefreshCw size={16} aria-hidden="true" />{busy === 'sync' ? '正在同步…' : '立即同步目录'}
            </Button>
        </>}>
        <ResourceError resource={overview} />
        {overview.loading && !data && <p role="status">正在读取集团 AD 配置…</p>}
        {data && <div className="grid min-w-0 gap-4">
            <div className="flex flex-wrap items-center gap-2">
                <Badge tone={config.is_enabled ? 'ok' : 'neutral'}>{config.is_enabled ? '集团 AD 已启用' : '集团 AD 未启用'}</Badge>
                <Badge>{config.use_starttls ? 'StartTLS' : 'LDAPS'}</Badge>
                <Badge>{config.is_enabled && config.auto_sync_enabled ? `自动同步 · ${plans[config.sync_cron] ?? config.sync_cron}` : '自动同步已关闭'}</Badge>
                <Badge tone={config.login_access_policy === 'dept_whitelist' ? 'info' : 'neutral'}>
                    {config.login_access_policy === 'dept_whitelist' ? `部门白名单（已选 ${config.allowed_dept_prefixes?.length ?? 0} 个部门）`
                        : config.default_workbench_login_enabled === false ? '全员默认禁止登录' : '全员可登录'}
                </Badge>
                {Object.keys(draft).length > 0 && <Badge tone="warning">草稿未保存，顶部操作使用已保存的配置</Badge>}
                {Object.keys(mappingDraft).length > 0 && <Badge tone="warning">映射规则未保存，同步仍使用已保存的规则</Badge>}
            </div>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <WorkbenchStat label="AD 同步员工总数" value={stats.total_ad_users} hint={`在职 ${stats.active_ad_users} 人 · 停用 ${stats.disabled_ad_users} 人`} icon={UsersRound} />
                <WorkbenchStat label="允许登录人数" value={stats.workbench_enabled_users} hint="已开通工作台" icon={CircleUserRound} />
                <WorkbenchStat label="覆盖部门数" value={stats.department_count} hint="按部门路径统计" icon={Building2} />
                <WorkbenchStat label="最近同步" value={statuses[latest?.status] ?? '暂无记录'} hint={date(latest?.started_at ?? config.last_synced_at)} icon={CalendarClock}
                    onClick={() => setView('runs')} />
            </div>
            {error && error !== latest?.error_message && <InlineAlert tone="danger">{error}</InlineAlert>}
            {testResult && <InlineAlert tone={testResult.ok ? 'ok' : 'danger'} title={testResult.draft ? '草稿连通性' : '最近连通性测试'}>
                {testResult.message}{testResult.ok && ` 组织单元 ${testResult.ou_count} 个，在职员工 ${testResult.sample_active_employees} 人。`}
                {testResult.tested_at && ` · ${date(testResult.tested_at)}`}
            </InlineAlert>}
            {latest && latest.status !== 'running' && <InlineAlert tone={tones[latest.status]} title={statuses[latest.status]}>
                {latest.error_message || summary(latest)}
            </InlineAlert>}
            {view === 'users' && <People resource={users} overview={data} filters={filters} setFilters={setFilters} busy={Boolean(busy)}
                save={saveUser} resetError={() => setError('')} />}
            {view === 'rules' && <MappingRules overview={data} departments={users.data?.data?.departments ?? []}
                draft={mappingDraft} setDraft={setMappingDraft} busy={Boolean(busy) || overview.loading} save={saveMappings} reapply={reapplyMappings} />}
            {view === 'config' && <Configuration config={config} draft={draft} setDraft={setDraft}
                busy={Boolean(busy)} save={saveConfig} test={() => test(true)} browse={browseOus} reading={busy === 'ous'} />}
            {view === 'runs' && <Runs resource={runs} setPage={setRunPage} />}
        </div>}
    </Workbench>;
}
