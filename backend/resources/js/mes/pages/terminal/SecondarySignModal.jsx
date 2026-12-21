import React, { useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { InspectionInput, formatNumericSpec } from './InspectionInput.jsx';
import { itemKey, itemValue, verdictFor } from './inspectionState.js';
import { CredentialForm, StationModal } from './TerminalUI.jsx';
import { inlineFocus } from './terminalApi.js';

const titles = { ipqc: '质检员现场复核（IPQC）', supervisor: '主管现场签核', fqc: '终检员现场 FQC 放行' };

function selfValue(item, saved) {
    const value = itemValue(item, saved);
    return item.type === 'numeric' ? displayInspectionDecimal(value, item.precision) : value;
}

function displayValue(value) {
    if (typeof value === 'boolean') return value ? '合格' : '不合格';
    return value || '未记录';
}

export default function SecondarySignModal({ kind, job, sheet, pendingIpqc = [], model, request, busy, close }) {
    const [method, setMethod] = useState(kind === 'supervisor' ? 'username' : 'badge');
    const [identity, setIdentity] = useState('');
    const [challenge, setChallenge] = useState(null);
    const [drafts, setDrafts] = useState({});
    const [checks, setChecks] = useState([]);
    const actionId = job.next?.action_id;
    // Packaging and final inspection can have different step numbers.
    const focus = kind !== 'fqc' ? { ...inlineFocus(job), action_id: actionId }
        : job.mode === 'fqc' ? inlineFocus(job) : { unit_id: job.unit, release: job.release };
    const saved = (item) => model.items[itemKey(actionId, item.id)].saved;
    const checksRequired = challenge?.checks ?? job.checks ?? [];
    const incomplete = kind === 'ipqc'
        ? !pendingIpqc.length || pendingIpqc.some((item) => !['ok', 'ng'].includes(verdictFor(item, drafts[item.id]?.value)))
        : kind === 'fqc' && checksRequired.some((label) => !checks.includes(label));

    async function identify(event) {
        event.preventDefault();
        if (busy || !identity.trim()) return;
        const result = await request('/secondary-sign/identify', {
            ...focus, kind, method, [method === 'badge' ? 'badge_code' : 'username']: identity.trim(),
        }, 'POST', { unfocused: true, message: '已识别签核人，请核对签核内容。' });
        if (result?.challenge) {
            setIdentity('');
            setChallenge(result);
        }
    }

    async function sign({ quality_method, quality_credential }) {
        const body = { ...focus, challenge: challenge.challenge, quality_method, quality_credential };
        if (kind === 'fqc') body.checks = checksRequired.filter((label) => checks.includes(label));
        if (kind === 'ipqc') body.items = pendingIpqc.map(({ id }) => {
            const { value, note } = drafts[id];
            return { item_id: id, value: typeof value === 'string' ? value.trim() : value, note: note.trim() || null };
        });
        const result = await request('/secondary-sign/execute', body, 'POST', { unfocused: true, message: '现场签核已完成。' });
        if (result?.status === 'signed') close();
    }

    function fillPassed() {
        const filled = { ...drafts };
        for (const item of pendingIpqc) {
            if (saved(item).verdict === 'ok') filled[item.id] = { value: selfValue(item, saved(item)), note: drafts[item.id]?.note ?? '' };
        }
        setDrafts(filled);
    }

    function reset() {
        setChallenge(null);
        setChecks([]);
        setDrafts({});
    }

    return <StationModal open title={titles[kind]} onClose={close}>
        <p>{job.serial} · {sheet?.title ?? (job.end_mode === 'semi_finished' ? '半成品终检' : '成品终检')}</p>
        {!challenge ? <form className="mes-form" onSubmit={identify}>
            {kind !== 'supervisor' && <div className="mes-button-row">
                {['badge', 'username'].map((value) => <Button key={value} disabled={busy}
                    variant={method === value ? 'primary' : 'secondary'} aria-pressed={method === value}
                    onClick={() => { setMethod(value); setIdentity(''); }}>
                    {value === 'badge' ? '刷工牌' : '输入工作台账号'}
                </Button>)}
            </div>}
            <label className="st-field">{method === 'badge' ? '扫描签核人工牌' : kind === 'supervisor' ? '输入主管账号' : '工作台账号'}
                <input key={method} autoFocus required autoComplete="off" disabled={busy}
                    type={method === 'badge' ? 'password' : 'text'} maxLength={method === 'badge' ? 100 : 255}
                    value={identity} onChange={(event) => setIdentity(event.target.value)} />
            </label>
            <Button type="submit" disabled={busy || !identity.trim()}>识别签核人</Button>
        </form> : <CredentialForm {...{ challenge, busy }} disabled={incomplete} onReset={reset} onSign={sign}>
            <strong>签核人 · {challenge.signer_name}</strong>
            {kind === 'supervisor' && <ul className="st-materials">{sheet.items.map((item) => {
                const ipqc = model.ipqcItems[itemKey(actionId, item.id)]?.saved;
                return <li key={item.id}>{item.label} · 自检 {displayValue(selfValue(item, saved(item)))}
                    {ipqc && ' · 复核 ' + displayValue(selfValue(item, ipqc))}</li>;
            })}</ul>}
            {kind === 'fqc' && checksRequired.map((label) => <label className="st-check" key={label}>
                <input type="checkbox" required checked={checks.includes(label)} disabled={busy}
                    onChange={(event) => setChecks(event.target.checked ? [...checks, label] : checks.filter((entry) => entry !== label))} />
                {label}
            </label>)}
            {kind === 'ipqc' && <>
                <Button variant="secondary" disabled={busy} onClick={fillPassed}>按自检合格值填充</Button>
                {pendingIpqc.map((item) => {
                    const draft = drafts[item.id] ?? { value: '', note: '' };
                    const verdict = verdictFor(item, draft.value);
                    const update = (value, note) => setDrafts((prev) => ({ ...prev, [item.id]: { value, note } }));
                    return <div key={item.id} className="st-subpanel st-stack">
                        <strong>{item.label} · 自检值 {displayValue(selfValue(item, saved(item)))}</strong>
                        {item.standard && <p>标准 · {item.standard}</p>}
                        {item.type === 'numeric' && <p>{formatNumericSpec(item)}</p>}
                        <div className="st-field">复核实测值
                            <InspectionInput item={{ ...item, label: item.label + '复核实测值' }}
                                row={{ ...draft, verdict }} edited editable={!busy} update={update} />
                        </div>
                        {verdict !== 'pending' && <span className={verdict === 'ok' ? '' : 'st-required'}>
                            {verdict === 'ok' ? '合格' : verdict === 'ng' ? '不合格' : '数值格式有误'}
                        </span>}
                        <label className="st-field">复核备注
                            <input maxLength={2000} disabled={busy} value={draft.note}
                                onChange={(event) => update(draft.value, event.target.value)} />
                        </label>
                    </div>;
                })}
            </>}
        </CredentialForm>}
    </StationModal>;
}
