import React, { useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';
import { validationMessage } from './CapabilitiesSettings.jsx';
import { defaultAccess, WorkerAccessFields, WorkerChoices, WorkerPinField } from './WorkerFields.jsx';

const endpoint = `${MES_API}/settings`;
const badgeActions = {
    employee: '按工号重绑', custom: '自定义/扫码重绑工牌码', generate: '生成随机工牌码', revoke: '吊销工牌',
};

function BadgeManager({ worker, busy, setBusy, onChanged }) {
    const [assigned, setAssigned] = useState(worker.badge_assigned);
    const [action, setAction] = useState(null);
    const [custom, setCustom] = useState('');
    const [issued, setIssued] = useState('');
    const [copyStatus, setCopyStatus] = useState('');
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    async function apply() {
        if (busy) return;
        if (action === 'custom' && !custom.trim()) { setError('请输入或扫描新工牌码。'); return; }
        setBusy(true);
        setError('');
        try {
            if (action === 'revoke') {
                await api(`${endpoint}/badges/${worker.user_id}`, { method: 'DELETE' });
            } else {
                const body = action === 'generate' ? { generate: true }
                    : { badge_code: action === 'employee' ? worker.employee_code : custom.trim() };
                const response = await api(`${endpoint}/badges/${worker.user_id}`, { method: 'POST', body });
                if (action === 'generate') {
                    setIssued(response.data.issued_code);
                    setCopyStatus('');
                }
            }
            setAssigned(action !== 'revoke');
            setNotice(action === 'revoke' ? '工牌已吊销。' : '新工牌已生效。');
            setCustom('');
            setAction(null);
            onChanged();
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); }
    }

    return <section className="grid gap-3 border-t pt-4">
        <h3 className="font-semibold">工牌管理</h3>
        <div>当前工牌状态 <Badge tone={assigned ? 'ok' : 'neutral'}>{assigned ? '已生效' : '未发牌'}</Badge></div>
        <div className="mes-button-row">{Object.entries(badgeActions).map(([key, label]) =>
            <Button key={key} variant={key === 'revoke' ? 'danger' : 'secondary'}
                disabled={busy || (key === 'revoke' ? !assigned : worker.badge_eligible === false)}
                title={busy ? '正在更新工牌，请稍候。' : key === 'revoke' && !assigned ? '该工人暂无生效工牌可吊销。'
                    : key !== 'revoke' && worker.badge_eligible === false ? '请先检查并保存工人的所属产线与工牌用途。' : undefined}
                onClick={() => { setError(''); setNotice(''); setCustom(''); setAction(key); }}>{label}</Button>)}</div>
        {worker.badge_eligible === false && <p className="mes-muted">请先检查并保存工人的所属产线与工牌用途。</p>}
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <ConfirmDialog open={Boolean(action)} title={badgeActions[action]} busy={busy} destructive={action === 'revoke'}
            onConfirm={apply} onCancel={() => { setAction(null); setCustom(''); }}>
            <p>{action === 'revoke' ? '确认吊销此工牌？' : action === 'employee' ? `使用工号 ${worker.employee_code} 作为新工牌码。` : '确认换发工牌？'}
                {assigned && '当前工牌码将失效。'}</p>
            {action === 'custom' && <Input label="新工牌码" autoComplete="off" autoFocus scanner maxLength={128} value={custom}
                disabled={busy} onChange={(event) => setCustom(event.target.value)} onKeyDown={(event) => {
                    if (event.key === 'Enter') { event.preventDefault(); apply(); }
                }} />}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        </ConfirmDialog>
        {issued && <AnimatedModal open title="已生成工牌码" onClose={() => {
            if (copyStatus === '已复制') setIssued('');
            else setCopyStatus('请先妥善保存工牌码，再点击“已保存，关闭”。');
        }}>
            <div className="grid gap-3">
                <p>新工牌码仅在此处显示一次，请在关闭前复制。</p>
                <Input label="新工牌码" value={issued} readOnly onFocus={(event) => event.currentTarget.select()} />
                <Button variant="secondary" onClick={async () => {
                    try { await navigator.clipboard.writeText(issued); setCopyStatus('已复制'); }
                    catch { setCopyStatus('请手动选中并复制工牌码。'); }
                }}>复制工牌码</Button>
                <Button onClick={() => setIssued('')}>已保存，关闭</Button>
                {copyStatus && <p role="status">{copyStatus}</p>}
            </div>
        </AnimatedModal>}
    </section>;
}

function EnableWorkbench({ worker, busy, setBusy, onSaved }) {
    const [error, setError] = useState('');
    async function enable(event) {
        event.preventDefault();
        if (busy) return;
        const fields = new FormData(event.currentTarget);
        setBusy(true);
        setError('');
        try {
            await api(`${endpoint}/workers/${worker.user_id}/enable-workbench`, { method: 'POST', body: {
                password: fields.get('password'), force_password_change: fields.has('force_password_change'),
            } });
            onSaved('工作台密码登录已开通，可在「工作台账号与权限」继续配置后台菜单权限。');
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); }
    }
    return <details className="border-t pt-4">
        <summary className="cursor-pointer font-semibold">开通工作台密码登录</summary>
        <form onSubmit={enable} className="mt-3 grid gap-3">
            {worker.has_pin && <InlineAlert tone="warning">开通工作台登录会清除现有签名 PIN，请提醒工人登录后在“账号安全”中重新设置。</InlineAlert>}
            <Input label="初始密码" name="password" type="password" autoComplete="new-password" maxLength={512} required disabled={busy} />
            <label><input type="checkbox" name="force_password_change" defaultChecked disabled={busy} /> 首次登录时修改密码</label>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div><Button type="submit" disabled={busy}>开通工作台密码登录</Button></div>
        </form>
    </details>;
}

export default function WorkerEditor({ worker, canManage, lines, crafts, onClose, onSaved, onChanged }) {
    const creating = !worker;
    const canSetPin = creating || worker.workbench_login_enabled === false;
    const assignedLines = new Map(worker?.lines?.map((line) => [line.id, line]));
    const assignedLineIds = [...new Set([...(worker?.line_ids ?? []), ...assignedLines.keys()])];
    const activeIds = new Set(lines.map((line) => line.id));
    const inactiveLines = assignedLineIds.filter((id) => !activeIds.has(id)).map((id) => {
        const line = assignedLines.get(id);
        return { id, code: line?.code, name: `${line?.name ?? `产线 #${id}`}（未启用）` };
    });
    const [access, setAccess] = useState(() => worker ? {
        line_ids: assignedLineIds, craft_ids: worker.craft_ids ?? [],
        can_operate_station: worker.can_operate_station, can_material_sign: worker.can_material_sign,
    } : defaultAccess);
    const [issueBadge, setIssueBadge] = useState(true);
    const [clearPin, setClearPin] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        const fields = new FormData(event.currentTarget);
        if (canManage && (creating || assignedLineIds.length > 0 || lines.length > 0) && !access.line_ids.length) {
            setError('请至少选择一条所属产线。');
            return;
        }
        const pin = canSetPin ? fields.get('pin') : null;
        if (creating && !access.can_operate_station && !access.can_material_sign) { setError('请至少选择一项工牌用途。'); return; }
        setError('');
        setBusy(true);
        try {
            if (!canManage) {
                await api(`${endpoint}/user-crafts/${worker.user_id}`, { method: 'PUT', body: { craft_ids: access.craft_ids } });
            } else if (creating) {
                const badgeCode = fields.get('badge_code')?.trim();
                await api(`${endpoint}/workers`, { method: 'POST', body: {
                    ...access, name: fields.get('name').trim(), employee_code: fields.get('employee_code').trim(),
                    ...(pin ? { pin } : {}),
                    issue_badge: issueBadge, ...(issueBadge && badgeCode ? { badge_code: badgeCode } : {}),
                } });
            } else {
                const body = {};
                if (clearPin) body.clear_pin = true;
                else if (pin) body.pin = pin;
                const name = fields.get('name').trim();
                if (name !== worker.name) body.name = name;
                for (const field of ['line_ids', 'craft_ids']) {
                    const before = field === 'line_ids' ? assignedLineIds : worker.craft_ids ?? [];
                    if (before.length !== access[field].length || access[field].some((id) => !before.includes(id))) body[field] = access[field];
                }
                for (const field of ['can_operate_station', 'can_material_sign']) {
                    if (access[field] !== worker[field]) body[field] = access[field];
                }
                if (Object.keys(body).length) await api(`${endpoint}/workers/${worker.user_id}`, { method: 'PATCH', body });
            }
            onSaved(creating ? '工人已录入。' : canManage ? '工人资料已保存。' : '特殊技能已保存。');
        } catch (failure) { setError(validationMessage(failure)); }
        finally { setBusy(false); }
    }

    const title = creating ? '录入工人' : `${canManage ? '权限与工牌' : '配置特殊技能'} · ${worker.name}`;
    return <AnimatedModal open size="lg" title={title} onClose={() => { if (!busy) onClose(); }}>
        <div className="grid gap-5">
            <form className="grid gap-3" onSubmit={save}>
                <fieldset className="grid gap-3" disabled={busy}>
                    {canManage ? <>
                        {!creating && <legend className="font-semibold">产线、工牌用途与特殊技能</legend>}
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input label="工号" name="employee_code" placeholder="G0108" maxLength={50} required readOnly={!creating} defaultValue={worker?.employee_code} />
                            <Input label="姓名" name="name" maxLength={255} required defaultValue={worker?.name} />
                        </div>
                        <WorkerAccessFields lines={[...lines, ...inactiveLines]} crafts={crafts} value={access} onChange={setAccess}>
                            {creating && <fieldset className="grid gap-2 rounded-md border border-slate-200 p-3">
                                <legend className="px-1 font-semibold">工牌扫码设置</legend>
                                <label><input type="checkbox" checked={issueBadge} onChange={(event) => setIssueBadge(event.target.checked)} /> 录入后立即启用工牌</label>
                                {issueBadge && <Input name="badge_code" label="自定义工牌码（可选，留空默认直接使用工号扫码）" maxLength={128} autoComplete="off" />}
                            </fieldset>}
                        </WorkerAccessFields>
                        <div className="grid gap-2">
                            {!creating && <div className="flex flex-wrap items-center gap-2">
                                <Badge tone={worker.has_pin ? 'ok' : 'neutral'}>{worker.has_pin ? '已设签名 PIN' : '未设签名 PIN'}</Badge>
                                {worker.has_pin && <label><input type="checkbox" name="clear_pin" checked={clearPin}
                                    onChange={(event) => setClearPin(event.target.checked)} /> 清除签名 PIN</label>}
                            </div>}
                            {canSetPin ? <>
                                <WorkerPinField disabled={clearPin} />
                                {!clearPin && <p className="mes-muted">{worker?.has_pin ? '输入新 PIN 可修改，留空保持不变。' : '可选，留空暂不设置。'}</p>}
                            </> : <p className="mes-muted">已开通工作台登录的账号请由本人前往「账号安全」设置签名 PIN</p>}
                        </div>
                    </> : <>
                        <p>所属产线：{worker.lines?.map(({ name }) => name).join('、') || '未分配'} · 工牌状态：{worker.badge_assigned ? '已生效' : '未发牌'}</p>
                        <WorkerChoices title="特殊技能" items={crafts} selected={access.craft_ids} onChange={(craft_ids) => setAccess({ ...access, craft_ids })} />
                    </>}
                </fieldset>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <div><Button type="submit" disabled={busy}>{creating ? '保存工人' : canManage ? '保存工人资料' : '保存特殊技能'}</Button></div>
            </form>
            {!creating && canManage && <BadgeManager worker={worker} busy={busy} setBusy={setBusy} onChanged={onChanged} />}
            {!creating && canManage && worker.workbench_login_enabled === false && <EnableWorkbench worker={worker} busy={busy} setBusy={setBusy} onSaved={onSaved} />}
        </div>
    </AnimatedModal>;
}
