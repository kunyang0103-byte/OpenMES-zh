import React, { useId, useState } from 'react';
import { Award, BadgeCheck, IdCard, Plus, RefreshCw, Search, UserPlus, Users, Wrench } from 'lucide-react';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import BatchBar from '../../components/workbench/BatchBar.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import BatchWorkerEditor from './BatchWorkerEditor.jsx';
import { CertificationsSettings, CraftCatalog, ResourceError, useSettingsResource, validationMessage } from './CapabilitiesSettings.jsx';
import WorkerEditor from './WorkerEditor.jsx';
import { WorkerChoices } from './WorkerFields.jsx';

const tabs = [
    { value: 'roster', label: '工人名册', icon: Users }, { value: 'crafts', label: '特殊技能库', icon: Wrench },
    { value: 'certifications', label: '特种资质证书', icon: Award },
];
const emptyFilters = { q: '', line_id: '', craft_id: '', badge_status: '' };
const purposes = [['can_operate_station', '工位作业'], ['can_material_sign', '物料签收'], ['can_countersign', '互检签核']];

function BatchAssignment({ kind, canManage, userIds, items, onClose, onSaved }) {
    const [mode, setMode] = useState('add');
    const [ids, setIds] = useState([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const lines = kind === 'lines';
    const noun = lines ? '所属产线' : '特殊技能';

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            if (canManage) {
                const changes = lines ? { line_mode: mode, line_ids: ids } : { craft_mode: mode, craft_ids: ids };
                await api(`${MES_API}/settings/workers/batch-update`, { method: 'POST', body: { user_ids: userIds, ...changes } });
            } else {
                await api(`${MES_API}/settings/user-crafts/batch`, { method: 'POST', body: { user_ids: userIds, mode, craft_ids: ids } });
            }
            onSaved(`已更新 ${userIds.length} 名工人的${noun}。`);
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); }
    }

    return <AnimatedModal open size="lg" title={lines ? '批量调整所属产线' : '批量配置特殊技能'} onClose={() => { if (!busy) onClose(); }}>
        <form onSubmit={save} className="grid gap-3">
            <p>本次调整涉及 {userIds.length} 名工人。</p>
            <fieldset className="grid gap-3" disabled={busy}>
                <Select label="操作模式" value={mode} onChange={(event) => setMode(event.target.value)}
                    options={[{ value: 'add', label: '追加' }, { value: 'remove', label: '移除' }, { value: 'replace', label: '替换' }]} />
                <WorkerChoices title={noun} items={items} selected={ids} onChange={setIds} />
            </fieldset>
            {mode === 'replace' && <InlineAlert tone="warning">{ids.length ? `所选工人的${noun}将全部替换为以上选择。`
                : `所选工人的${noun}将被清空。`}</InlineAlert>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div><Button type="submit" disabled={busy || (!ids.length && mode !== 'replace')}
                variant={mode === 'replace' && !ids.length ? 'danger' : 'primary'}>确认批量更新</Button></div>
        </form>
    </AnimatedModal>;
}

function WorkerRoster() {
    const [filters, setFilters] = useState(emptyFilters);
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState([]);
    const [dialog, setDialog] = useState(null);
    const [notice, setNotice] = useState('');
    const params = new URLSearchParams(Object.entries(filters).filter(([, value]) => value));
    if (page > 1) params.set('page', page);
    const resource = useSettingsResource(params.size ? `workers?${params}` : 'workers');
    const { items = [], lines = [], crafts = [], can_manage_workers: canManage = false } = resource.data?.data ?? {};
    const unsignedLines = lines.filter((line) => line.is_active !== false && line.material_signer_count === 0);

    function filter(next) {
        setFilters(next);
        setPage(1);
        setSelected([]);
        setNotice('');
    }
    function saved(message) {
        setDialog(null);
        setSelected([]);
        setNotice(message);
        resource.refresh();
    }
    function open(kind, worker) {
        setNotice('');
        setDialog({ kind, worker });
    }
    const editLabel = canManage ? '权限与工牌' : '配置特殊技能';
    const refresh = () => { setSelected([]); resource.refresh(); };
    useWorkbenchCommands([
        canManage && { id: 'settings:workers:create', group: '工人名册', title: '录入工人', icon: Plus, shortcut: 'n', run: () => open('create') },
        canManage && { id: 'settings:workers:batch', group: '工人名册', title: '批量录入工人', icon: UserPlus, shortcut: 'b', run: () => open('batch') },
        { id: 'settings:workers:refresh', group: '工人名册', title: '刷新工人名册', icon: RefreshCw, shortcut: 'r', run: refresh },
    ]);
    const rowMenu = (row) => [
        { label: `${row.name} · ${row.employee_code}` },
        { t: editLabel, Icon: canManage ? IdCard : Wrench, r: '双击', onClick: () => open('edit', row) },
    ];
    const columns = [
        { key: 'selection', label: '选择', sortable: false, render: (row) => <input type="checkbox"
            aria-label={`选择工人 ${row.name}（${row.employee_code}）`} checked={selected.includes(row.user_id)}
            disabled={selected.length >= 200 && !selected.includes(row.user_id)}
            onChange={(event) => setSelected(event.target.checked ? [...selected, row.user_id] : selected.filter((id) => id !== row.user_id))} /> },
        { key: 'name', label: '姓名' }, { key: 'employee_code', label: '工号', render: (row) => <span className="mes-mono">{row.employee_code}</span> },
        { key: 'lines', label: '所属产线', value: (row) => row.lines?.map(({ name }) => name).join('、') || '未分配' },
        { key: 'badge_assigned', label: '工牌状态', render: (row) => <div className="flex flex-wrap gap-1">
            <Badge tone={row.badge_assigned ? 'ok' : 'neutral'}>{row.badge_assigned ? '已生效' : '未发牌'}</Badge>
            <Badge tone={row.has_pin ? 'ok' : 'neutral'}>{row.has_pin ? '已设签名 PIN' : '未设 PIN'}</Badge>
            {row.workbench_login_enabled && <Badge tone="teal">兼工作台</Badge>}
        </div> },
        { key: 'purposes', label: '工牌用途', value: (row) => purposes.filter(([key]) => row[key]).map(([, label]) => label).join('、') || '—' },
        { key: 'crafts', label: '特殊技能', value: (row) => row.crafts?.map(({ name }) => name).join('、'),
            render: (row) => row.crafts?.length ? <div className="flex flex-wrap gap-1">
                {row.crafts.map((craft) => <Badge key={craft.id} tone="teal">{craft.name}</Badge>)}</div> : '—' },
        { key: 'certifications', label: '有效资质证书', sortable: false, render: (row) => row.certifications?.length
            ? <ul>{row.certifications.map((cert) => <li key={cert.id}>{cert.cert_name} · 到期 {cert.valid_until}</li>)}</ul> : '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) =>
            <Button variant="secondary" onClick={() => open('edit', row)}>{editLabel}</Button> },
    ];
    const meta = resource.data?.meta;
    const roster = <Card title="工人名册" className="grid gap-3" actions={canManage && <div className="mes-button-row">
        <Button title="录入工人（N）" onClick={() => open('create')}><Plus size={15} aria-hidden="true" />录入工人</Button>
        <Button variant="secondary" title="批量录入工人（B）" onClick={() => open('batch')}><UserPlus size={14} aria-hidden="true" />批量录入工人</Button>
    </div>}>
        <p className="mes-muted">录入工号即可自动生效工牌，本产线普通工位默认放行；仅工艺路线标注了特殊要求的工序，需要对应特殊技能或有效资质。</p>
        <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => { event.preventDefault(); filter({ ...filters, q: search.trim() }); }}>
            <Select label="产线" value={filters.line_id} onChange={(event) => filter({ ...filters, line_id: event.target.value })}
                options={[{ value: '', label: '全部产线' }, ...lines.map(({ id, code, name }) => ({ value: id, label: code ? `${code} · ${name}` : name }))]} />
            <Select label="特殊技能" value={filters.craft_id} onChange={(event) => filter({ ...filters, craft_id: event.target.value })}
                options={[{ value: '', label: '全部特殊技能' }, ...crafts.map(({ id, name }) => ({ value: id, label: name }))]} />
            <Select label="工牌状态" value={filters.badge_status} onChange={(event) => filter({ ...filters, badge_status: event.target.value })}
                options={[{ value: '', label: '全部' }, { value: 'assigned', label: '已发牌' }, { value: 'unassigned', label: '未发牌' }]} />
            <Input type="search" label="搜索姓名或工号" maxLength={120} value={search} onChange={(event) => setSearch(event.target.value)} />
            <Button type="submit" variant="secondary"><Search size={14} aria-hidden="true" />搜索</Button>
            <Button variant="ghost" onClick={() => { setSearch(''); filter(emptyFilters); }}>清除筛选</Button>
            <Button variant="ghost" title="刷新（R）" onClick={refresh}><RefreshCw size={14} aria-hidden="true" />刷新</Button>
        </form>
        <ResourceError resource={resource} />
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <BatchBar count={selected.length} label="人" ariaLabel="批量调整工人">
            <Button disabled={!resource.data} onClick={() => open('crafts')}><BadgeCheck size={14} aria-hidden="true" />批量配置特殊技能</Button>
            {canManage && <Button variant="ghost" onClick={() => open('lines')}>批量调整所属产线</Button>}
            <Button variant="ghost" onClick={() => setSelected([])}>清除选择</Button>
        </BatchBar>
        <DataTable label="工人名册" rows={items} rowKey={(row) => row.user_id} columns={columns} loading={resource.loading} searchable={false}
            rowMenu={rowMenu} onRowOpen={(row) => open('edit', row)} isRowSelected={(row) => selected.includes(row.user_id)}
            emptyTitle="没有符合条件的工人" emptyDescription={canManage ? '调整筛选条件，或录入新工人。' : '调整筛选条件后再试。'} />
        <Pagination meta={meta} onChange={setPage} />
        {(dialog?.kind === 'create' || dialog?.kind === 'edit') && <WorkerEditor worker={dialog.worker} canManage={canManage} lines={lines} crafts={crafts}
            onClose={() => setDialog(null)} onSaved={saved} onChanged={resource.refresh} />}
        {dialog?.kind === 'batch' && <BatchWorkerEditor lines={lines} crafts={crafts} onClose={() => setDialog(null)} onSaved={saved} />}
        {(dialog?.kind === 'lines' || dialog?.kind === 'crafts') && <BatchAssignment kind={dialog.kind} canManage={canManage}
            userIds={selected} items={dialog.kind === 'lines' ? lines : crafts} onClose={() => setDialog(null)} onSaved={saved} />}
    </Card>;
    return <div className="mes-stack">
        {unsignedLines.length > 0 && <InlineAlert tone="warning" title={`以下产线缺少物料签收人：${unsignedLines.map((line) => line.name).join('、')}`}>
            至少为 1 名工人勾选“产线物料签收”并启用工牌，否则该产线领料后无法签收装料。
        </InlineAlert>}
        {roster}
    </div>;
}

export default function WorkersSettings({ initialTab = 'roster' }) {
    const [tab, setTab] = useState(() => tabs.some(({ value }) => value === initialTab) ? initialTab : 'roster');
    const { user } = useAuth();
    const id = useId();
    return <div className="mes-stack">
        <AnimatedTabs id={id} label="车间工人与工牌" tabs={tabs} value={tab} onChange={setTab} />
        <div key={`${user?.tenant_id}:${user?.id}`} role="tabpanel" id={`${id}-panel-${tab}`} aria-labelledby={`${id}-tab-${tab}`}>
            {tab === 'roster' && <WorkerRoster />}
            {tab === 'crafts' && <CraftCatalog />}
            {tab === 'certifications' && <CertificationsSettings />}
        </div>
    </div>;
}
