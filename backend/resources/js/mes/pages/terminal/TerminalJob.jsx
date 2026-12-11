import React, { useEffect, useState } from 'react';
import { AnimatePresence, motion } from 'motion/react';
import { Check, ClipboardList, ListChecks, ScanBarcode } from 'lucide-react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Card from '../../components/ui/Card.jsx';
import { AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import InspectionSheetPanel from './InspectionSheetPanel.jsx';
import InlineTestPanel from './InlineTestPanel.jsx';
import InlinePackagingPanel, { packagingScanMode } from './InlinePackagingPanel.jsx';
import MaterialBindChecklist from './MaterialBindChecklist.jsx';
import { inspectionModel, inspectionRowId, itemKey, itemValue, roleName } from './inspectionState.js';
import { CredentialForm, PhotoPreview, Pulse, StationModal, useObjectUrl, useStationDocument } from './TerminalUI.jsx';
import { quick } from './terminalApi.js';

const steps = [
    [1, '作业指导', ClipboardList],
    [2, '本站作业', ListChecks],
    [3, '回扫整机 SN 完工', ScanBarcode],
];

function instructionParts(text) {
    const images = [];
    const wording = text.replace(/!\[([^\]]*)\]\(([^\s)]+)\)/g, (match, title, source) => {
        try {
            const url = new URL(source, window.location.origin);
            if (!['http:', 'https:'].includes(url.protocol)) return title;
            images.push({ title: title || '作业参考图', url: url.href });
            return '';
        } catch { return title; }
    });
    return { images, wording };
}

function ReferencePhoto({ photo, sessionId, onZoom }) {
    const stream = useStationDocument(photo.url, sessionId, 'image');
    const url = useObjectUrl(stream?.data);
    const title = photo.caption || '作业参考图';
    if (!url) return <p role="status">{stream?.error?.message ?? '正在读取参考图…'}</p>;

    return <button type="button" className="st-thumbnail" onClick={() => onZoom({ url, title })}>
        <img src={url} alt={title} />
    </button>;
}

function normalizeStandards(value) {
    if (Array.isArray(value)) {
        return value.map((line) => String(line ?? '').trim()).filter(Boolean);
    }
    if (typeof value === 'string') {
        return value.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
    }
    return [];
}

function Sop({ job, sessionId }) {
    const [zoom, setZoom] = useState(null);
    const instructions = job.actions?.filter((row) => ['instruction', 'check_item'].includes(row.kind)) ?? [];
    const photos = job.reference_photos ?? [];
    const sopMedia = job.sop_media ?? [];
    const ppe = job.ppe ?? [];
    const tools = job.tools ?? [];
    const consumables = job.consumables ?? [];
    const standards = normalizeStandards(job.general_standards);
    const parts = [job.sop, ...instructions.filter((row) => row.kind === 'instruction').map((row) => row.parameters.text)]
        .filter(Boolean).filter((text, index, all) => all.indexOf(text) === index).map(instructionParts);
    const hasRichSop = Boolean(job.safety_notes || ppe.length || tools.length || consumables.length || standards.length || sopMedia.length);
    return <div className="st-stack">
        <h3>作业指导（SOP）</h3>
        {job.doc_code && <p className="mes-muted text-sm">工艺文件 {job.doc_code}{job.doc_revision ? ` · ${job.doc_revision}` : ''}</p>}
        {job.safety_notes && <InlineAlert tone="warning" title="安全警示">{job.safety_notes}</InlineAlert>}
        {ppe.length > 0 && <div className="mes-button-row" aria-label="劳保防护要求">
            <span className="text-sm font-semibold">劳保要求：</span>
            {ppe.map((item) => <Badge key={item} tone="warning">{item}</Badge>)}
        </div>}
        {parts.length === 0 && instructions.length === 0 && photos.length === 0 && !hasRichSop && <p className="mes-muted">本工序未配置作业指导。</p>}
        {standards.length > 0 && <div className="st-subpanel st-stack">
            <strong className="text-sm">通用工艺标准</strong>
            <ul className="st-sop-list">{standards.map((line, idx) => <li key={idx}>{line}</li>)}</ul>
        </div>}
        {parts.map(({ images, wording }, index) => <div key={index} className="st-stack">
            {wording.trim() && <ul className="st-sop-list">{wording.split('\n').map((line) => line.trim()).filter(Boolean)
                .map((line, lineIndex) => <li key={lineIndex}>{line.replace(/^[-*]\s+/, '')}</li>)}</ul>}
            <div className="mes-button-row">{images.map((photo) => <button key={photo.url} type="button" className="st-thumbnail"
                onClick={() => setZoom(photo)}><img src={photo.url} alt={photo.title} /></button>)}</div>
        </div>)}
        {(photos.length > 0 || sopMedia.length > 0) && <div className="mes-button-row">
            {photos.map((photo) => <ReferencePhoto key={`ref-${photo.id}`} photo={photo} sessionId={sessionId} onZoom={setZoom} />)}
            {sopMedia.map((media) => <ReferencePhoto key={`sop-${media.id}`} photo={media} sessionId={sessionId} onZoom={setZoom} />)}
        </div>}
        {tools.length > 0 && <div className="st-subpanel st-stack">
            <strong className="text-sm">工装设备 / 量具</strong>
            <ul className="st-materials">{tools.map((tool, idx) => <li key={idx}>
                <span>{tool.name}</span>
                <small>{[tool.model || tool.spec, (tool.quantity ?? tool.qty) ? `×${tool.quantity ?? tool.qty}` : ''].filter(Boolean).join(' · ') || '—'}</small>
            </li>)}</ul>
        </div>}
        {consumables.length > 0 && <div className="st-subpanel st-stack">
            <strong className="text-sm">车间辅料（非扫码绑定）</strong>
            <ul className="st-materials">{consumables.map((item, idx) => <li key={idx}>
                <span>{item.name}</span>
                <small>{[item.code, item.qty_note].filter(Boolean).join(' · ') || '—'}</small>
            </li>)}</ul>
        </div>}
        {instructions.length > 0 && <ul className="st-materials">
            {instructions.map((row) => <li key={row.id}><span>{row.parameters.label || row.name}</span>
                <Badge tone={row.recorded ? 'ok' : 'info'}>{row.recorded ? '✓ 已确认' : '待确认'}</Badge></li>)}
        </ul>}
        <PhotoPreview url={zoom?.url} title={zoom?.title} close={() => setZoom(null)} />
    </div>;
}

function CrewPanel({ job, busy, crewCheckin, crewCheckout }) {
    const [open, setOpen] = useState(false);
    const [method, setMethod] = useState('badge');
    const [role, setRole] = useState('assistant');
    const [badge, setBadge] = useState('');
    const [userId, setUserId] = useState('');
    const [credential, setCredential] = useState('');
    const crew = job.crew_checkins ?? [];
    const minOps = job.min_operators ?? 1;
    if (!job.unit || (minOps <= 1 && crew.length === 0)) return null;
    const totalActive = crew.length + (job.mine ? 1 : 0);

    async function submit(event) {
        event.preventDefault();
        const body = method === 'badge'
            ? { method, badge_code: badge.trim(), role }
            : { method, user_id: Number(userId), credential, role };
        const result = await crewCheckin?.(body);
        if (result) {
            setOpen(false);
            setBadge('');
            setUserId('');
            setCredential('');
        }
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
                <span>{member.user_name ? `${member.user_name} (${member.username ?? ''})` : `员工 #${member.user_id}`} · {member.role === 'guardian' ? '安全监护人' : '协同操作员'}</span>
                {job.mine && <Button variant="secondary" disabled={busy} onClick={() => crewCheckout?.(member.user_id)}>签退</Button>}
            </li>)}
        </ul>}
        {job.mine && <div>
            <Button variant="secondary" disabled={busy} onClick={() => setOpen(true)}>协作者签到</Button>
        </div>}
        <StationModal open={open} title="协同 / 监护人员签到" onClose={() => setOpen(false)}>
            <form className="mes-form" onSubmit={submit}>
                <label className="st-field">角色
                    <select value={role} onChange={(event) => setRole(event.target.value)}>
                        <option value="assistant">协作者 (assistant)</option>
                        <option value="guardian">监护人 (guardian)</option>
                    </select>
                </label>
                <label className="st-field">核验方式
                    <select value={method} onChange={(event) => setMethod(event.target.value)}>
                        <option value="badge">刷员工卡 (badge)</option>
                        <option value="pin">个人 PIN</option>
                        <option value="password">个人密码</option>
                    </select>
                </label>
                {method === 'badge' ? <label className="st-field">协同人员工牌码
                    <input autoFocus required maxLength={100} type="password" autoComplete="off" value={badge}
                        onChange={(event) => setBadge(event.target.value)} />
                </label> : <>
                    <label className="st-field">协同人员用户 ID
                        <input autoFocus required type="number" min="1" value={userId}
                            onChange={(event) => setUserId(event.target.value)} />
                    </label>
                    <label className="st-field">{method === 'pin' ? '个人 PIN' : '个人密码'}
                        <input required type="password" maxLength={512} autoComplete="off" value={credential}
                            onChange={(event) => setCredential(event.target.value)} />
                    </label>
                </>}
                <Button type="submit" disabled={busy || (method === 'badge' ? !badge.trim() : (!userId || !credential))}>确认签到</Button>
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
    if (!job.presented) return <InlineAlert tone="info">请回扫整机 SN，核对成品检验对象。</InlineAlert>;
    return <section className="st-stack">
        <form className="mes-form" onSubmit={async (event) => {
            event.preventDefault();
            const nextChecks = new FormData(event.currentTarget).getAll('checks');
            const result = await action('fqc_prepare', { checks: nextChecks });
            if (result) { setChecks(nextChecks); setChallenge(result.signature); }
        }}>
            <h3>成品检验（FQC）</h3>
            {job.checks.map((check) => <label className="st-check" key={check}><input required type="checkbox" name="checks" value={check} />{check}</label>)}
            <Button type="submit" disabled={busy}>发起放行签字核验</Button>
        </form>
        <StationModal title="成品检验放行签字" open={Boolean(challenge)} onClose={() => setChallenge(null)}>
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

function OtherActions({ job, action, busy }) {
    const next = job.next;
    if (['manual', 'legacy_manual'].includes(next?.kind) && job.mine) return <ManualFields key={next.kind} {...{ next, action, busy }} />;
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
    missing_items: '缺少实测记录', missing_ipqc_items: '缺少 IPQC 复核', missing_photos: '缺少照片', invalid_evidence: '照片无法核验',
    missing_signatures: '缺少签认', stale_signatures: '签认已过期', unrecorded: '尚未保存', invalid_values: '数值格式有误',
};

function FinishStep({ job, model, busy, goToGap, action, request, openBadPart, focusScanner, packing }) {
    const gaps = Object.entries(gapLabels).flatMap(([type, label]) => (model[type] ?? []).map((ref) => ({ ...ref, label, type })));
    const named = (ref) => {
        const sheet = model.sheets.find((sheet) => sheet.id === ref.action_id)?.parameters;
        return ref.item_id ? sheet?.items.find((item) => item.id === ref.item_id)?.label ?? ref.item_id
            : (sheet?.title ?? ref.action_id) + ' · ' + roleName(ref.role_type);
    };
    const allNg = [...model.ng_items, ...(model.ng_ipqc_items ?? [])];
    const ready = !gaps.length && !allNg.length && job.mine && job.next?.kind === 'finish';
    const canHold = job.mine && !model.unrecorded.length;
    const packingMode = packagingScanMode(job, packing);
    return <section className="st-stack">
        <div className="st-heading"><h3>回扫整机 SN 完工</h3><Badge tone={ready ? 'ok' : 'warning'}>{ready ? '已就绪' : '待完成'}</Badge></div>
        {model.sheets.length > 0 && <AnimatedProgressBar value={Object.values(model.items).filter(({ verdict }) => verdict === 'ok').length}
            max={Object.keys(model.items).length} label="完工条件进度" />}
        {job.mode === 'inspection_hold' ? <InlineAlert tone="danger" title="已冻结">等待质量人员处置。</InlineAlert>
            : allNg.length > 0 && <>
                <Pulse active danger key={allNg.map((ref) => itemKey(ref.action_id, ref.item_id)).join(',')}>
                    <InlineAlert tone="danger" title="存在 NG，完工已阻止">
                        {allNg.map((ref, idx) => <Button key={`${itemKey(ref.action_id, ref.item_id)}-${idx}`} variant="ghost"
                            onClick={() => goToGap(ref)}>{named(ref)} · NG</Button>)}
                    </InlineAlert>
                </Pulse>
                <div className="mes-button-row">
                    <Button variant="danger" disabled={busy || !canHold}
                        onClick={() => request('/inspection/ng-hold', {})}>提交 NG 冻结并登记异常</Button>
                    <Button variant="secondary" onClick={openBadPart}>登记坏件</Button>
                </div>
                {!canHold && <p className="mes-muted">请先保存检验记录。</p>}
            </>}
        {gaps.length > 0 && <InlineAlert tone="warning" title="待补齐的完工条件">
            <ul className="st-gap-list">{gaps.map((ref) => <li key={ref.type + ':' + ref.action_id + ':' + (ref.item_id ?? ref.role_type) + ':' + (ref.evidence_id ?? '')}>
                <Button variant="ghost" onClick={() => goToGap(ref)}>{named(ref)} · {ref.label}</Button>
            </li>)}</ul>
        </InlineAlert>}
        {ready && <InlineAlert tone="ok" title="全部条件齐备，请回扫整机 SN 完工">
            <Button onClick={job.finish_requested ? () => action('continue') : focusScanner} disabled={busy}>
                {job.finish_requested ? '确认登记完工' : '恢复扫码'}
            </Button>
        </InlineAlert>}
        {packingMode && <InlineAlert tone="info" title={packingMode === 'bin' ? '扫描成品库位码' : '回扫整机 SN 装箱 / 装托'}>
            <Button onClick={focusScanner}>恢复扫码</Button>
        </InlineAlert>}
        {!ready && !gaps.length && !allNg.length && !packingMode && job.mode !== 'inspection_hold'
            && <InlineAlert tone="warning" title="等待当前工序">请完成本站作业或扫描实物接手。</InlineAlert>}
        {job.finish_requested && <Button variant="secondary" disabled={busy} onClick={() => action('cancel_finish')}>撤销待完工</Button>}
    </section>;
}

export default function TerminalJob({ job, worker, busy, action, request, refresh, materials, scans, batchScan, focusScanner,
    previewUnit, packing, selection, select, pack, openBadPart, setInspectionGate, crewCheckin, crewCheckout }) {
    const [step, setStep] = useState(job.next?.kind === 'finish' ? 3 : job.mode === 'work' || job.mode === 'fqc' || job.mode === 'inspection_hold' ? 2 : 1);
    const [drafts, setDrafts] = useState({});
    const [highlight, setHighlight] = useState(null);
    const [reviewAction, setReviewAction] = useState(null);
    const next = job.next;
    const model = inspectionModel(job.inspection, drafts);
    const inspectionAction = next?.action_id && next.kind === 'inspection_sheet' ? next.action_id
        : job.mode === 'inspection_hold' ? model.ng_items[0]?.action_id ?? model.sheets[0]?.id : null;
    const shownAction = reviewAction ?? inspectionAction;
    const completedSheets = model.sheets.filter((sheet) =>
        job.actions?.some((row) => row.id === sheet.id && row.state === 'done'));
    const canEdit = job.mine && shownAction && (shownAction === inspectionAction || completedSheets.some((sheet) => sheet.id === shownAction));
    const blocked = Boolean(model.ng_items.length || (model.ng_ipqc_items?.length ?? 0) || model.unrecorded.length || Object.keys(gapLabels).some((key) => (model[key] ?? []).length));

    useEffect(() => {
        setInspectionGate(blocked);
        return () => setInspectionGate(false);
    }, [blocked, setInspectionGate]);
    useEffect(() => {
        if (!highlight || step !== 2) return;
        const timer = setTimeout(() => {
            const row = document.getElementById(highlight.id);
            const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            row?.scrollIntoView?.({ block: 'nearest', behavior: reduced ? 'instant' : 'smooth' });
            row?.focus({ preventScroll: true });
        }, 210);
        return () => clearTimeout(timer);
    }, [highlight, step]);
    useEffect(() => {
        if (!job.inspection || !Object.keys(drafts).length) return;
        const recorded = Object.keys(drafts).filter((key) => {
            const row = job.inspection.items.find((item) => itemKey(item.action_id, item.item_id) === key);
            if (!row) return false;
            const [actionId, itemId] = key.split(':');
            const item = job.inspection.sheets.find((sheet) => sheet.id === actionId)?.parameters.items.find((item) => item.id === itemId);
            if (!item) return false;
            const value = itemValue(item, row);
            return value === drafts[key].value && (row.note ?? '') === drafts[key].note;
        });
        if (recorded.length) dropDrafts(recorded);
    }, [job.inspection, drafts]);

    function dropDrafts(keys) {
        setDrafts((previous) => Object.fromEntries(Object.entries(previous).filter(([key]) => !keys.includes(key))));
    }

    function goToGap(ref) {
        setStep(2);
        setReviewAction(ref.action_id);
        setHighlight((previous) => ({ id: inspectionRowId(ref.action_id, ref.item_id), sequence: (previous?.sequence ?? 0) + 1 }));
    }

    return <Card className="st-job" as="section">
        <div className="st-heading st-job-heading">
            <div><span className="st-kicker">{job.product || job.order_no}</span><h2>{job.step_name}</h2></div>
            <div className="st-unit"><span>{job.unit ? '当前设备' : '当前工单'}</span><strong>{job.serial ?? job.order_no}</strong></div>
        </div>
        <nav className="st-stepper" aria-label="作业步骤">{steps.map(([number, name, Icon]) => <button key={number}
            aria-current={step === number ? 'step' : undefined} onClick={() => { setStep(number); setReviewAction(null); setHighlight(null); }}>
            <span className="st-step-number">{number < step ? <Check size={16} /> : number}</span>
            <span>{name}</span><Icon size={16} aria-hidden="true" />
        </button>)}</nav>
        <AnimatePresence mode="wait" initial={false}>
            <motion.div className="st-step-content st-stack" key={step} initial={{ opacity: 0, y: 5 }} animate={{ opacity: 1, y: 0 }}
                exit={{ opacity: 0, y: -5 }} transition={quick}>
                {step === 1 && <><Sop job={job} sessionId={worker.session_id} /><Button className="st-next" onClick={() => setStep(2)}>进入本站作业</Button></>}
                {step === 2 && <>
                    {job.waiting && <InlineAlert tone="warning" title="作业等待">{job.waiting}</InlineAlert>}
                    {job.mode === 'start' && <InlineAlert tone="info" title="回扫整机 SN 开工"><Button onClick={focusScanner}>恢复扫码</Button></InlineAlert>}
                    {job.mode === 'fqc' && <FqcPanel {...{ job, busy, action }} />}
                    {job.mode === 'inspection_hold' && <InlineAlert tone="danger" title="本台设备已冻结">核对异常记录或补充照片。</InlineAlert>}
                    {job.mode === 'confirm_label' && <InlineAlert tone="info" actions={previewUnit &&
                        <Button variant="secondary" disabled={!job.can_print || busy} onClick={() => previewUnit(job)}>打印整机标签</Button>}>
                        打印并贴好整机标签，再使用扫码枪回扫标签。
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
                    {job.mode === 'work' && !job.mine && <InlineAlert tone="info">请回扫本台实物 SN 核对或接手作业。</InlineAlert>}
                    <CrewPanel job={job} busy={busy} crewCheckin={crewCheckin} crewCheckout={crewCheckout} />
                    {next?.kind === 'material' && job.mine && <MaterialBindChecklist {...{ materials, scans, busy, batchScan, focusScanner }} />}
                    {completedSheets.length > 0 && <div className="mes-button-row">
                        {completedSheets.filter((sheet) => sheet.id !== inspectionAction).map((sheet) => <Button key={sheet.id}
                            variant="secondary" aria-pressed={reviewAction === sheet.id}
                            onClick={() => setReviewAction(reviewAction === sheet.id ? null : sheet.id)}>
                            查看{sheet.parameters.title}
                        </Button>)}
                        {inspectionAction && reviewAction && <Button onClick={() => setReviewAction(null)}>返回当前检验表</Button>}
                    </div>}
                    {job.inspection && (shownAction || job.inspection.previous_cycles?.length > 0) && <InspectionSheetPanel
                        inspection={job.inspection} actionId={shownAction} model={model} drafts={drafts}
                        onDraft={(key, patch) => setDrafts((previous) => ({ ...previous, [key]: patch }))} onSaved={dropDrafts}
                        editable={canEdit}
                        photoEditable={canEdit || (job.mode === 'inspection_hold' && job.presented)}
                        signable={job.presented && shownAction === inspectionAction && job.mode !== 'inspection_hold'}
                        independentAvailable={Boolean(next?.independent_available)}
                        {...{ busy, worker, request, refresh, highlight }} />}
                    {next?.kind === 'test' && <InlineTestPanel {...{ job, busy, action, request }} />}
                    {packing.enabled && <InlinePackagingPanel {...{ job, packing, selection, select, busy, pack, action, focusScanner }} />}
                    <OtherActions {...{ job, busy, action }} />
                    {next?.kind === 'wait' && !packing.enabled && !shownAction && <InlineAlert tone="warning">{next.name}</InlineAlert>}
                    {job.unit && <Button className="st-next" variant="secondary" onClick={() => setStep(3)}>检查完工条件</Button>}
                </>}
                {step === 3 && <FinishStep {...{ job, model, busy, goToGap, action, request, openBadPart, focusScanner, packing }} />}
            </motion.div>
        </AnimatePresence>
    </Card>;
}
