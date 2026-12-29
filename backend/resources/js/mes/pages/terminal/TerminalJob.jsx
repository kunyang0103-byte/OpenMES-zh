import React, { useEffect, useRef, useState } from 'react';
import SopDock from './SopDock.jsx';
import SecondarySignModal from './SecondarySignModal.jsx';
import SemiFinishedReceipt from '../../components/SemiFinishedReceipt.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Card from '../../components/ui/Card.jsx';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import InspectionSheetPanel, { NgHoldModal } from './InspectionSheetPanel.jsx';
import TerminalReworkPanel, { TargetedReworkAlert } from './TerminalReworkPanel.jsx';
import InlineTestPanel from './InlineTestPanel.jsx';
import InlinePackagingPanel, { packagingScanMode } from './InlinePackagingPanel.jsx';
import MaterialBindChecklist from './MaterialBindChecklist.jsx';
import { inspectionModel, inspectionRowId, inspectionWorkflow, itemKey, matchesSavedDraft, roleName } from './inspectionState.js';
import { CredentialForm, Pulse, StationModal } from './TerminalUI.jsx';
import StationActionStrip from './StationActionStrip.jsx';

function CrewPanel({ job, busy, crewCheckin, crewCheckout }) {
    const [open, setOpen] = useState(false);
    const [method, setMethod] = useState('badge');
    const [role, setRole] = useState('assistant');
    const [badge, setBadge] = useState('');
    const [userId, setUserId] = useState('');
    const [identifier, setIdentifier] = useState('');
    const [credential, setCredential] = useState('');
    const crew = job.crew_checkins ?? [];
    const minOps = job.min_operators ?? 1;
    if (!job.unit || (minOps <= 1 && crew.length === 0)) return null;
    const totalActive = crew.length + (job.mine ? 1 : 0);
    const candidates = job.crew_candidates ?? [];
    const selected = candidates.find((person) => String(person.id) === userId);
    const target = candidates.length ? selected?.id : identifier.trim();
    const disabled = busy || !job.mine || (method === 'badge' ? !badge.trim() : !target || !credential);

    function close() {
        setOpen(false);
        setBadge('');
        setUserId('');
        setIdentifier('');
        setCredential('');
    }

    async function submit(event) {
        event.preventDefault();
        if (disabled) return;
        const body = method === 'badge'
            ? { method, badge_code: badge.trim(), role }
            : { method, ...(candidates.length ? { user_id: Number(selected.id) } : { identifier: target }), credential, role };
        const result = await crewCheckin?.(body);
        if (result) close();
    }

    return <section className="st-subpanel st-stack" aria-label="协同作业人员">
        <div className="st-heading">
            <strong>多人协同与安全监护</strong>
            <Badge tone={totalActive >= minOps ? 'ok' : 'warning'}>
                当前在岗 {totalActive} / 要求 ≥ {minOps} 人
            </Badge>
        </div>
        {crew.length > 0 && <ul className="st-materials">
            {crew.map((member) => <li key={member.id ?? member.user_id}>
                <span>{member.user_name ? `${member.user_name} (${member.username ?? ''})` : member.username || '协同人员'} · {member.role === 'guardian' ? '安全监护人' : '协同操作员'}</span>
                {job.mine && <Button variant="secondary" disabled={busy} onClick={() => crewCheckout?.(member.user_id)}>签退</Button>}
            </li>)}
        </ul>}
        {job.mine && <div>
            <Button variant="secondary" disabled={busy} onClick={() => setOpen(true)}>协作者签到</Button>
        </div>}
        <StationModal open={open} title="协同 / 监护人员签到" onClose={close} busy={busy}>
            <form className="mes-form" onSubmit={submit}>
                <label className="st-field">角色
                    <select name="role" value={role} onChange={(event) => setRole(event.target.value)}>
                        <option value="assistant">协作者</option>
                        <option value="guardian">监护人</option>
                    </select>
                </label>
                <label className="st-field">核验方式
                    <select name="method" value={method} onChange={(event) => {
                        setMethod(event.target.value);
                        setBadge('');
                        setCredential('');
                    }}>
                        <option value="badge">刷员工卡</option>
                        <option value="pin">个人 PIN</option>
                        <option value="password">个人密码</option>
                    </select>
                </label>
                {method === 'badge' ? <>
                    <label className="st-field">协同人员工牌码
                        <input autoFocus required maxLength={100} type="password" autoComplete="off" value={badge}
                            onChange={(event) => setBadge(event.target.value)} />
                    </label>
                    <small className="mes-muted">注：主管/管理员账号请切至「个人 PIN」或「个人密码」签到。</small>
                </> : <>
                    {candidates.length > 0 ? <label className="st-field">协同人员
                        <select name="user_id" autoFocus required value={selected?.id ?? ''} onChange={(event) => setUserId(event.target.value)}>
                            <option value="">请选择协同人员</option>
                            {candidates.map((person) => <option key={person.id} value={person.id}>
                                {person.name} ({person.worker_code || person.username})
                            </option>)}
                        </select>
                    </label> : <label className="st-field">协同人员工号 / 用户名
                        <input name="identifier" autoFocus required type="text" autoComplete="off" maxLength={120} value={identifier}
                            onChange={(event) => setIdentifier(event.target.value)} />
                    </label>}
                    <label className="st-field">{method === 'pin' ? '个人 PIN' : '个人密码'}
                        <input name="credential" required type="password" maxLength={512} autoComplete="off" value={credential}
                            onChange={(event) => setCredential(event.target.value)} />
                    </label>
                </>}
                <Button type="submit" disabled={disabled}>确认签到</Button>
            </form>
        </StationModal>
    </section>;
}

function ManualFields({ next, busy, action }) {
    const configured = next.kind === 'manual';
    const checks = configured ? next.fields.filter((entry) => entry.kind !== 'record_field')
        .map((entry) => ({ key: entry.id, label: entry.parameters.label || entry.name }))
        : next.checks.map((label) => ({ key: label, label }));
    const fields = configured ? next.fields.filter((entry) => entry.kind === 'record_field')
        .map((entry) => ({ key: entry.id, label: entry.parameters.label || entry.name })) : next.fields;
    return <form className="mes-form" onSubmit={(event) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        action(next.kind, { checks: data.getAll('checks'), records: Object.fromEntries(fields.map(({ key }) => [key, data.get('record:' + key)])) });
    }}>
        <h3>{next.name}</h3>
        {checks.map(({ key, label }) => <label className="st-check" key={key}>
            <input type="checkbox" required name="checks" value={key} />{label}
        </label>)}
        {fields.map(({ key, label }) => <label className="st-field" key={key}>{label}
            <input name={'record:' + key} maxLength={250} required />
        </label>)}
        <Button type="submit" disabled={busy}>确认作业记录</Button>
    </form>;
}

function FqcPanel({ job, busy, action }) {
    const [challenge, setChallenge] = useState(null);
    const [checks, setChecks] = useState([]);
    const semiFinished = job.end_mode === 'semi_finished';
    const product = semiFinished ? '半成品' : '成品';
    if (!job.presented) return <InlineAlert tone="info">请回扫{semiFinished ? product : '整机'} SN，核对{product}检验对象。</InlineAlert>;
    return <section className="st-stack">
        <form className="mes-form" onSubmit={async (event) => {
            event.preventDefault();
            const nextChecks = new FormData(event.currentTarget).getAll('checks');
            const result = await action('fqc_prepare', { checks: nextChecks });
            if (result) { setChecks(nextChecks); setChallenge(result.signature); }
        }}>
            <h3>{product}检验（FQC）</h3>
            {(job.checks ?? []).map((check) => <label className="st-check" key={check}><input required type="checkbox" name="checks" value={check} />{check}</label>)}
            <Button type="submit" disabled={busy}>发起放行签字核验</Button>
        </form>
        <StationModal title={product + '检验放行签字'} open={Boolean(challenge)} onClose={() => setChallenge(null)}>
            {challenge && <CredentialForm challenge={challenge} busy={busy} onReset={() => setChallenge(null)}
                onSign={async (credentials) => { if (await action('fqc', { checks, ...credentials })) setChallenge(null); }} />}
        </StationModal>
    </section>;
}

function FeederFields({ next, action, busy }) {
    const stock = next.kind === 'stock_feeders';
    return <form className="mes-form" onSubmit={(event) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const values = next.feeders.map((row) => [row.key, stock ? data.getAll(row.key) : data.get(row.key)]);
        action(next.kind, { [stock ? 'stock_feeders' : 'feeders']: Object.fromEntries(values) });
    }}>
        <h3>{next.name}</h3>
        {next.feeders.flatMap((row) => Array.from({ length: stock ? row.quantity : 1 }, (_, index) => (
            <label className="st-field" key={row.key + ':' + index}>{row.label}{stock ? ' · ' + (index + 1) : ''}
                <input name={row.key} maxLength={stock ? 32 : 100} required autoComplete="off" />
            </label>
        )))}
        <Button type="submit" disabled={busy}>核对预装件</Button>
    </form>;
}

// Keep browser-owned inputs (including FileList) alive if polling temporarily
// selects another action. TerminalJob itself is keyed by worker and unit cycle.
function WorkForms({ job, action, request, busy }) {
    const manual = job.mine && ['manual', 'legacy_manual'].includes(job.next?.kind) ? job.next : null;
    const test = job.next?.kind === 'test' ? job : null;
    const [lastManual, setLastManual] = useState(manual);
    const [lastTest, setLastTest] = useState(test);
    useEffect(() => { if (manual) setLastManual(manual); }, [manual]);
    useEffect(() => { if (test) setLastTest(test); }, [test]);
    const fields = manual ?? lastManual;
    const device = test ?? lastTest;
    return <>
        {fields && <div hidden={!manual} inert={!manual}>
            <ManualFields key={fields.action_id ?? fields.kind} next={fields} {...{ action, busy }} />
        </div>}
        {device && <div hidden={!test} inert={!test}>
            <InlineTestPanel key={device.next.test?.task ?? device.next.action_id} job={device} {...{ busy, action, request }} />
        </div>}
    </>;
}

function OtherActions({ job, action, busy }) {
    const next = job.next;
    if (['legacy_feeders', 'stock_feeders'].includes(next?.kind) && job.mine) return <FeederFields key={next.kind} {...{ next, action, busy }} />;
    if (next?.kind === 'timed' && job.mine) return <Button disabled={busy} onClick={() => action('timed')}>登记开工</Button>;
    if (next?.kind === 'sign' && job.presented) return <div className="st-stack">
        <h3>责任签认 · {next.name}</h3><p>{next.role}</p><Button disabled={busy} onClick={() => action('sign')}>本人签认</Button>
    </div>;
    if (next?.kind === 'ipqc' && job.presented) return <form className="mes-form" onSubmit={(event) => {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        action('ipqc', { passed: data.get('passed') === 'ok', reason: data.get('reason') });
    }}>
        <h3>本台巡检（IPQC）</h3>
        <label className="st-field">巡检结果<select name="passed" required defaultValue=""><option value="">选择结果</option>
            <option value="ok">合格</option><option value="ng">不合格</option></select></label>
        <label className="st-field">巡检记录<textarea name="reason" maxLength={1500} required /></label>
        <Button type="submit" disabled={busy}>登记巡检</Button>
    </form>;
    return null;
}

const gapLabels = {
    ipqc_unrecorded: '复核尚未保存', ipqc_invalid_values: '复核数值格式有误',
    missing_items: '缺少实测记录', missing_ipqc_items: '缺少 IPQC 复核', missing_photos: '缺少照片', invalid_evidence: '照片无法核验',
    missing_signatures: '缺少签认', stale_signatures: '签认已过期', unrecorded: '尚未保存', invalid_values: '数值格式有误',
};

function operatorNgHint(pending) {
    return pending ? '存在 NG 检验项，请先保存检验记录并通知质量员现场复判。'
        : '已记录 NG 检验结果，请通知质量员现场复判并执行冻结。等待期间如需暂停计时，可点击「异常 / 停工」，或刷卡交接、离岗处理其他任务。';
}

function FinishBar({ job, worker, model, flow, busy, goToGap, request, openBadPart, focusScanner, scanMode, saveRecords }) {
    const [holdOpen, setHoldOpen] = useState(false);
    const autoCommitted = (type, ref) => job.mine && job.next?.kind === 'inspection_sheet' && job.next.action_id === ref.action_id
        && (type === 'unrecorded' || (flow?.autoRescan && !flow.handover
            && ['missing_signatures', 'stale_signatures'].includes(type) && ref.role_type === 'self'));
    const gaps = Object.entries(gapLabels).flatMap(([type, label]) => (model[type] ?? [])
        .filter((ref) => !autoCommitted(type, ref)
            && !(type === 'missing_items' && ['ok', 'ng'].includes(model.items[itemKey(ref.action_id, ref.item_id)]?.verdict)))
        .map((ref) => ({ ...ref, label, type })));
    const named = (ref) => {
        const sheet = model.sheets.find((sheet) => sheet.id === ref.action_id)?.parameters;
        return ref.item_id ? sheet?.items.find((item) => item.id === ref.item_id)?.label ?? ref.item_id
            : (sheet?.title ?? ref.action_id) + ' · ' + roleName(ref.role_type);
    };
    const allNg = [...model.ng_items, ...(model.ng_ipqc_items ?? [])];
    const ready = !gaps.length && !allNg.length && job.mine && job.next?.kind === 'finish';
    const mayNgHold = Boolean(job.next?.can_ng_hold ?? job.can_ng_hold ?? worker?.can_quality);
    const canHold = mayNgHold && !model.unrecorded.length && !model.ipqc_unrecorded.length;
    const pending = job.mine ? model.unrecorded[0] : model.ipqc_unrecorded[0];
    const invalid = (job.mine ? model.invalid_values : model.ipqc_invalid_values).find((ref) => ref.action_id === pending?.action_id);
    const filling = job.mine && job.next?.kind === 'inspection_sheet';
    if (job.mode !== 'inspection_hold' && !allNg.length && !gaps.length && !ready && !scanMode && !filling) return null;
    return <section className="st-stack st-finish" aria-label="完工就绪与回扫" data-ready={ready || undefined}>
        {job.mode === 'inspection_hold' ? <InlineAlert tone="danger" title="已冻结">等待质量人员处置。</InlineAlert>
            : allNg.length > 0 && <>
                <Pulse active danger key={allNg.map((ref) => itemKey(ref.action_id, ref.item_id)).join(',')}>
                    <InlineAlert tone="danger" title="存在 NG，完工已阻止">
                        <div className="st-gap-list">{allNg.map((ref, idx) => <Button key={`${itemKey(ref.action_id, ref.item_id)}-${idx}`} variant="ghost"
                            onClick={() => goToGap(ref)}>{named(ref)} · NG</Button>)}</div>
                    </InlineAlert>
                </Pulse>
                <div className="mes-button-row">
                    {(job.mine || job.next?.can_ipqc) && pending && <Button disabled={busy}
                        onClick={() => invalid ? goToGap(invalid) : saveRecords(pending.action_id, !job.mine)}>
                        {invalid ? '先修正检验数值' : '先保存检验记录'}
                    </Button>}
                    {mayNgHold && <Button variant="danger" disabled={busy || !canHold}
                        onClick={() => setHoldOpen(true)}>提交 NG 冻结并登记异常</Button>}
                    <Button variant="secondary" onClick={openBadPart}>登记坏件</Button>
                </div>
                {!mayNgHold && <p className="mes-muted">{operatorNgHint(pending)}</p>}
                {holdOpen && canHold && <NgHoldModal {...{ job, request, busy }} close={() => setHoldOpen(false)} />}
            </>}
        {gaps.length > 0 && <InlineAlert tone="warning" title="完工前还需">
            <ul className="st-gap-list">{gaps.map((ref) => <li key={ref.type + ':' + ref.action_id + ':' + (ref.item_id ?? ref.role_type) + ':' + (ref.evidence_id ?? '')}>
                <Button variant="ghost" onClick={() => goToGap(ref)}>{named(ref)} · {ref.label}</Button>
            </li>)}</ul>
        </InlineAlert>}
        {ready && <button type="button" className="st-finish-cta" onClick={focusScanner} disabled={busy}>
            <strong>全部条件齐备，请回扫整机 SN 完工</strong><span>{job.serial}</span>
        </button>}
        {filling && !allNg.length && !gaps.length && <p className="st-finish-hint">
            {flow?.autoRescan && !flow.handover ? '填完后直接回扫整机 SN，自动保存自检、签认并完工。' : '请按检验表要求完成记录和签认。'}
        </p>}
        {scanMode && <InlineAlert tone="info" title={scanMode === 'bin' ? '扫描成品库位码' : '回扫整机 SN 装箱 / 装托'}>
            <Button onClick={focusScanner}>恢复扫码</Button>
        </InlineAlert>}
    </section>;
}

function CancelMisscan({ job, busy, action }) {
    const [open, setOpen] = useState(false);
    return <>
        <Button variant="ghost" disabled={busy} onClick={() => setOpen(true)}>误扫撤销（退出本工位）</Button>
        <StationModal open={open} title="确认撤销误扫" onClose={() => setOpen(false)}>
            <p>确定撤销 {job.serial} 在本工位的开工记录并退出作业吗？仅限尚无作业进度的设备。</p>
            <form className="mes-form" onSubmit={async (event) => {
                event.preventDefault();
                if (busy) return;
                const reason = new FormData(event.currentTarget).get('reason').trim();
                const result = await action('cancel_misscan', { reason: reason || null });
                if (result?.status === 'misscan_cancelled') setOpen(false);
            }}>
                <label className="st-field">撤销原因（选填）<textarea name="reason" maxLength={500} /></label>
                <Button type="submit" variant="danger" disabled={busy}>确认撤销误扫</Button>
            </form>
        </StationModal>
    </>;
}

function reconcileDrafts(inspection, drafts, ipqc = false) {
    if (!inspection || !Object.keys(drafts).length) return drafts;
    const rows = ipqc ? inspection.ipqc_items : inspection.items;
    const pending = { ...drafts };
    for (const sheet of inspection.sheets) {
        for (const item of sheet.parameters.items) {
            const key = itemKey(sheet.id, item.id);
            const draft = drafts[key];
            if (!draft) continue;
            const row = rows?.find((entry) => entry.action_id === sheet.id && entry.item_id === item.id);
            if (matchesSavedDraft(item, row, draft)) delete pending[key];
        }
    }
    return Object.keys(pending).length === Object.keys(drafts).length ? drafts : pending;
}

export default function TerminalJob({ job, worker, busy, action, request, refresh, materials, scans, batchScan, focusScanner,
    previewUnit, packing, selection, select, pack, openBadPart, crewCheckin, crewCheckout, onResolveException,
    openReprint, openSnEscape, openShortage, allowShortage, registerFinish }) {
    const [fqcOpen, setFqcOpen] = useState(false);
    const [ipqcDrafts, setIpqcDrafts] = useState({});
    const [drafts, setDrafts] = useState({});
    const [highlight, setHighlight] = useState(null);
    const [reviewAction, setReviewAction] = useState(null);
    const next = job.next;
    const rework = ['rework_open', 'rework_handover', 'rework_claimed'].includes(job.mode);
    const binding = {
        job, materials, scans, busy, focusScanner, request, openSnEscape, openShortage, allowShortage,
        canBind: next?.kind === 'material', installedComponents: job.installed_components ?? [],
        substituteApprovals: job.substitute_approvals ?? [],
        batchScan: (code, quantity, approval) => approval
            ? action('material', { code, quantity, substitute_approval_id: approval }) : batchScan(code, quantity),
        onUndoMistake: (comp) => action('unbind_mistake', { component_id: comp.id, reason: '现场误扫撤销' }),
    };
    const model = inspectionModel(job.inspection, drafts, ipqcDrafts);
    const inspectionAction = next?.action_id && next.kind === 'inspection_sheet' ? next.action_id
        : job.mode === 'inspection_hold' ? model.ng_items[0]?.action_id ?? model.sheets[0]?.id : null;
    const shownAction = reviewAction ?? inspectionAction;
    const completedSheets = model.sheets.filter((sheet) =>
        job.actions?.some((row) => row.id === sheet.id && row.state === 'done'));
    const canEdit = job.mine && shownAction && (shownAction === inspectionAction || completedSheets.some((sheet) => sheet.id === shownAction));
    const flow = inspectionWorkflow(job, model, inspectionAction, worker);
    const scanMode = packagingScanMode(job, packing);
    const bindingNow = next?.kind === 'material';
    const hasShortage = materials.some((row) => row.open_shortages?.length > 0);
    const commit = useRef(null);
    commit.current = () => commitForFinish();

    useEffect(() => {
        if (!registerFinish) return undefined;
        registerFinish(() => commit.current());
        return () => registerFinish(null);
    }, [registerFinish]);
    useEffect(() => {
        if (!highlight) return;
        const timer = setTimeout(() => {
            const row = document.getElementById(highlight.id);
            if (document.querySelector('dialog[open]')) return;
            const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            row?.scrollIntoView?.({ block: 'nearest', behavior: reduced ? 'instant' : 'smooth' });
            row?.focus({ preventScroll: true });
        }, 210);
        return () => clearTimeout(timer);
    }, [highlight]);
    useEffect(() => {
        setDrafts((previous) => reconcileDrafts(job.inspection, previous));
        setIpqcDrafts((previous) => reconcileDrafts(job.inspection, previous, true));
    }, [job.inspection]);

    async function saveRecords(id, ipqc = false) {
        const source = ipqc ? ipqcDrafts : drafts;
        const changed = (ipqc ? model.ipqc_unrecorded : model.unrecorded).filter((ref) => ref.action_id === id);
        if (!changed.length) return null;
        const items = changed.map(({ item_id }) => {
            const { value, note } = source[itemKey(id, item_id)];
            return { item_id, value: typeof value === 'string' ? value.trim() || null : value, note: (note ?? '').trim() || null };
        });
        const result = await request('/inspection/record', { action_id: id, items, ...(ipqc && { inspector_role: 'ipqc' }) },
            'POST', { message: ipqc ? 'IPQC 复核已保存。' : '自检已保存。' });
        if (result) {
            const update = ipqc ? setIpqcDrafts : setDrafts;
            update((previous) => {
                const pending = { ...previous };
                for (const { item_id } of changed) {
                    const key = itemKey(id, item_id);
                    if (pending[key] === source[key]) delete pending[key];
                }
                return pending;
            });
        }
        return result;
    }

    function goToGap(ref) {
        setReviewAction(ref.action_id === inspectionAction ? null : ref.action_id);
        setHighlight((previous) => ({ id: inspectionRowId(ref.action_id, ref.item_id), sequence: (previous?.sequence ?? 0) + 1 }));
    }

    // Rescanning the unit SN is the worker's single "done" gesture: it saves the self-check values,
    // signs them as the badged-in worker and then lets the scan finish the step. Other people's
    // signatures (mutual, supervisor, IPQC) and NG handling stay explicit.
    async function commitForFinish() {
        if (!job.mine || !job.inspection) return { ok: true };
        const label = (ref) => model.sheets.find((sheet) => sheet.id === ref.action_id)?.parameters.items
            .find((item) => item.id === ref.item_id)?.label ?? '检验项';
        const stop = (ref, message) => {
            goToGap(ref);
            return { ok: false, message };
        };
        if (model.ipqc_unrecorded.length) return stop(model.ipqc_unrecorded[0], 'IPQC 复核值尚未保存，请先点「保存 IPQC 复核」。');
        const ng = [...model.ng_items, ...model.ng_ipqc_items];
        const mayNgHold = Boolean(job.next?.can_ng_hold ?? job.can_ng_hold ?? worker?.can_quality);
        if (ng.length) return stop(ng[0], mayNgHold
            ? `「${label(ng[0])}」不合格，不能完工。请提交 NG 冻结或登记坏件。`
            : `「${label(ng[0])}」不合格，不能完工。${operatorNgHint(model.unrecorded.length)}`);
        const elsewhere = model.unrecorded.find((ref) => ref.action_id !== inspectionAction);
        if (elsewhere) return stop(elsewhere, `「${label(elsewhere)}」的修改尚未保存，请先保存该检验表。`);
        if (next?.kind !== 'inspection_sheet' || !flow) return { ok: true };
        const id = inspectionAction;
        const { sheet, changed } = flow;
        const invalid = model.invalid_values.find((ref) => ref.action_id === id);
        if (invalid) return stop(invalid, `「${label(invalid)}」数值格式有误，请重新填写。`);
        const empty = sheet.items.filter((item) => item.required && model.items[itemKey(id, item.id)].verdict === 'pending');
        if (empty.length) {
            return stop({ action_id: id, item_id: empty[0].id },
                `还有 ${empty.length} 项自检未填：${empty.map((item) => item.label).join('、')}`);
        }
        const invalidPhoto = model.invalid_evidence.find((ref) => ref.action_id === id);
        if (invalidPhoto) return stop(invalidPhoto, '有照片无法核验，请作废后重新拍摄。');
        const photo = model.missing_photos.find((ref) => ref.action_id === id);
        if (photo) return stop(photo, `「${label(photo)}」需要拍照留证。`);
        let state = flow;
        if (changed.length) {
            const saved = await saveRecords(id);
            if (!saved) return { ok: false };
            // Recording can invalidate an earlier IPQC result. Prefer the returned
            // sheet over the snapshot from before the write.
            if (saved.sheets && saved.items && saved.evidences && saved.signatures) {
                const updated = inspectionModel(saved);
                state = inspectionWorkflow({ ...job, inspection: saved }, updated, id, worker) ?? flow;
                const evidence = updated.invalid_evidence.find((ref) => ref.action_id === id);
                if (evidence) return stop(evidence, '有照片无法核验，请作废后重新拍摄。');
            }
        }
        const pause = (message) => ({ ok: false, tone: 'success', message });
        if (state.missingIpqc) return pause('自检记录已保存，请等待质检员（IPQC）复核。');
        if (state.handover) return stop({ action_id: id }, '本表由其他人员记录，请由原记录人签认，或交接后重新实测并保存。');
        const self = state.roles.includes('self');
        if (self && !state.signed('self')) {
            if (!await request('/inspection/sign', { action_id: id, role: 'self', quality_method: 'session' }, 'POST', { message: '自检已签认。' })) {
                return { ok: false };
            }
        }
        const saved = self ? '自检已保存并签认' : '检验记录已保存';
        if (state.pendingRole === 'mutual') return pause(`${saved}，请互检员刷卡签认。`);
        if (state.pendingRole === 'supervisor') return pause(`${saved}，请主管签认。`);
        if (state.following) return pause(`${saved}，请继续下一步作业。`);
        return { ok: true };
    }

    return <Card className="st-job" as="section">
        <div className="st-job-heading">
            <div className="st-job-context">
                <span className="st-kicker">{[job.order_no, job.product].filter(Boolean).join(' · ')}</span>
                <div className="mes-button-row">
                    <h2>{job.step_name}</h2>
                    {job.time_clock && <Badge tone={job.time_clock.state === 'paused' ? 'warning' : 'teal'}>
                        {job.time_clock.state === 'paused' ? '已暂停' : '计时中'}
                    </Badge>}
                </div>
            </div>
            <div className="st-unit"><span>{job.unit ? '当前设备' : '当前工单'}</span><strong>{job.serial ?? job.order_no}</strong></div>
            <div className="mes-button-row st-job-utilities">
                {job.mode === 'work' && job.mine && next?.kind !== 'store_semi_finished' && !job.finish_requested && !job.installed_components?.length &&
                    <CancelMisscan {...{ job, action, busy }} />}
                {Boolean(job.unit && job.serial) && <Button variant="secondary" disabled={busy} onClick={openReprint}>补打整机标签</Button>}
            </div>
            {!rework && <StationActionStrip {...{ job, scanMode, flow }} />}
        </div>
        <div className="st-cockpit-grid">
            <SopDock job={job} sessionId={worker.session_id} />
            {rework ? <TerminalReworkPanel key={job.rework_id} {...{ job, busy, action, request, openBadPart, binding, FeederFields }} />
                : <section className="st-work st-stack" aria-label="本站作业">
                <TargetedReworkAlert job={job} />
                {job.waiting && <InlineAlert tone="warning" title="作业等待">{job.waiting}</InlineAlert>}
                {job.mode === 'start' && <InlineAlert tone="info" title="回扫整机 SN 开工"><Button onClick={focusScanner}>恢复扫码</Button></InlineAlert>}
                {job.mode === 'fqc' && job.can_fqc !== false && <FqcPanel {...{ job, busy, action }} />}
                {job.needs_fqc && job.fqc_status !== 'released' && !(job.mode === 'fqc' && job.can_fqc) &&
                    <Button disabled={busy} onClick={() => setFqcOpen(true)}>终检员现场 FQC 放行</Button>}
                {fqcOpen && job.needs_fqc && <SecondarySignModal kind="fqc" {...{ job, request, busy }} close={() => setFqcOpen(false)} />}
                {job.mode === 'inspection_hold' && <InlineAlert tone="danger" title="本台设备已冻结">核对异常记录或补充照片。</InlineAlert>}
                {job.mode === 'confirm_label' && <InlineAlert tone="info" actions={previewUnit &&
                    <Button variant="secondary" disabled={!job.can_print || busy} onClick={() => previewUnit(job)}>打印整机标签</Button>}>
                    打印并贴好整机标签，再使用扫码枪回扫标签。
                </InlineAlert>}
                {job.semi_finished_stock && <SemiFinishedReceipt receipt={job.semi_finished_stock} />}
                {job.mine && next?.kind === 'store_semi_finished' && <InlineAlert tone="info"
                    title={[next.material?.code, next.material?.name].filter(Boolean).join(' · ') || '半成品入库'}
                    actions={<Button disabled={busy} onClick={focusScanner}>恢复扫码</Button>}>
                    请扫描半成品仓库位码，完成半成品入库。
                </InlineAlert>}
                {next?.kind === 'bind_final_sn' && <div className="st-subpanel st-stack">
                    <h3>绑定最终 SN</h3>
                    {next.pending_final_sn ? <>
                        <p className="mes-numeric">{next.pending_final_sn}</p>
                        <p>请贴标后回扫最终 SN 确认。</p>
                        <div className="mes-button-row">
                            <Button disabled={busy} onClick={focusScanner}>回扫最终 SN</Button>
                            <Button variant="secondary" disabled={busy || !job.mine}
                                onClick={() => action('cancel_bind_final_sn')}>取消待确认 SN</Button>
                        </div>
                    </> : <form className="st-stack" onSubmit={(event) => {
                        event.preventDefault();
                        const code = new FormData(event.currentTarget).get('code').trim();
                        if (code && !busy && job.mine) action('bind_final_sn', { code });
                    }}>
                        <label className="st-field">扫描最终 SN
                            <input name="code" required autoComplete="off" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} disabled={busy || !job.mine} />
                        </label>
                        <Button className="st-next" type="submit" disabled={busy || !job.mine}>{next.rescan ? '登记最终 SN' : '绑定最终 SN'}</Button>
                    </form>}
                </div>}
                {job.mode === 'work' && !job.mine && (job.time_clock?.state === 'paused'
                    ? <InlineAlert tone="warning" title="当前设备作业计时已暂停"
                        actions={job.active_exception && onResolveException && <Button disabled={busy}
                            onClick={() => onResolveException(job.active_exception)}>解除异常并恢复计时</Button>}>
                        请解除异常或回扫本台实物 SN 恢复作业计时后继续办理。
                    </InlineAlert>
                    : <InlineAlert tone="info">请回扫本台实物 SN 核对或接手作业。</InlineAlert>)}
                {!job.semi_finished_stock && next?.kind !== 'store_semi_finished' &&
                    <CrewPanel job={job} busy={busy} crewCheckin={crewCheckin} crewCheckout={crewCheckout} />}
                {job.mine && bindingNow && <MaterialBindChecklist {...binding} />}
                {job.mine && !bindingNow && next?.kind !== 'store_semi_finished' && (materials.length > 0 || binding.installedComponents.length > 0) &&
                    <details className="st-fold" open={hasShortage}>
                        <summary>本台已装物料（{binding.installedComponents.length || materials.length} 项）· 查看 / 撤销误绑
                            {hasShortage && <Badge tone="warning">有待闭环欠料</Badge>}
                        </summary>
                        <MaterialBindChecklist {...binding} />
                    </details>}
                {completedSheets.length > 0 && <div className="mes-button-row">
                    {completedSheets.filter((sheet) => sheet.id !== inspectionAction).map((sheet) => <Button key={sheet.id}
                        variant="secondary" aria-pressed={reviewAction === sheet.id}
                        onClick={() => setReviewAction(reviewAction === sheet.id ? null : sheet.id)}>
                        查看{sheet.parameters.title}
                    </Button>)}
                    {inspectionAction && reviewAction && <Button onClick={() => setReviewAction(null)}>返回当前检验表</Button>}
                </div>}
                {job.inspection && <InspectionSheetPanel
                    inspection={job.inspection} actionId={shownAction} model={model} drafts={drafts}
                    onDraft={(key, patch) => setDrafts((previous) => ({ ...previous, [key]: patch }))} saveRecords={saveRecords}
                    editable={canEdit}
                    photoEditable={canEdit || (job.mode === 'inspection_hold' && job.presented)}
                    signable={job.presented && shownAction === inspectionAction && job.mode !== 'inspection_hold'}
                    permissions={shownAction === inspectionAction ? next : null}
                    {...{ job, ipqcDrafts, setIpqcDrafts }}
                    {...{ busy, worker, request, refresh, highlight }} />}
                <WorkForms {...{ job, busy, action, request }} />
                {packing.enabled && <InlinePackagingPanel {...{ job, packing, selection, select, busy, pack, action, focusScanner }} />}
                <OtherActions {...{ job, busy, action }} />
                {Boolean(job.unit) && <FinishBar {...{ job, worker, model, flow, busy, goToGap, request, openBadPart, focusScanner, scanMode, saveRecords }} />}
            </section>}
        </div>
    </Card>;
}
