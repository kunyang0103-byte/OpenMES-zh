import { useCountdown } from '../../lib/useCountdown.js';
import React, { useEffect, useState } from 'react';
import { Camera, QrCode } from 'lucide-react';
import { AnimatedDrawer, AnimatedModal, AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import QrCodeSvg from '../../components/ui/QrCodeSvg.jsx';
import { InspectionInput, formatNumericSpec } from './InspectionInput.jsx';
import SecondarySignModal from './SecondarySignModal.jsx';
import MutualSignModal from './MutualSignModal.jsx';
import { inspectionWorkflow, inspectionRowId, itemKey, itemValue, roleName } from './inspectionState.js';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { inlineRoot, mobileUploadPath, multipart } from './terminalApi.js';
import { countdownText, DefectCodeField, Pulse, StationModal, useDefectCodes, useObjectUrl, useStationDocument } from './TerminalUI.jsx';

export function NgHoldModal({ job, request, busy, close }) {
    const defects = useDefectCodes();
    function submit(event) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const code = data.get('defect_code_id');
        if (busy || !defects.ready || (defects.codes.length && !code)) return;
        request('/inspection/ng-hold', {
            ...(code && { defect_code_id: Number(code) }), reason: data.get('reason').trim() || null,
        }, 'POST', { message: '已冻结本台设备并登记异常。', accept: close });
    }

    return <StationModal open title="确认 NG 冻结" onClose={close}>
        <InlineAlert tone="warning">确认冻结 {job.serial} 并登记异常后，本台设备将等待质量人员处置。</InlineAlert>
        <form className="mes-form" onSubmit={submit}>
            <DefectCodeField resource={defects} />
            <label className="st-field">冻结原因（选填）<textarea name="reason" maxLength={1500} /></label>
            <Button type="submit" variant="danger" disabled={busy || !defects.ready}>确认冻结并登记异常</Button>
        </form>
    </StationModal>;
}

// A note is only needed for an NG or an unusual observation, so the field stays one tap away.
function NoteField({ label, note, open, disabled, onChange }) {
    const [shown, setShown] = useState(false);
    if (!(shown || open || note)) {
        return <button type="button" className="st-note-toggle" disabled={disabled} onClick={() => setShown(true)}>+ 备注</button>;
    }
    return <label className="st-field">备注
        <input type="text" aria-label={label + '备注'} maxLength={2000} value={note ?? ''} autoFocus={shown && !note}
            disabled={disabled} onChange={(event) => onChange(event.target.value)} />
    </label>;
}

function verifiedValue(item, saved) {
    const value = item.type === 'boolean' ? saved.text_value : itemValue(item, saved);
    if (value == null || value === '') return '—';
    if (item.type === 'boolean') return value === true || value === 'true' ? '合格' : '不合格';
    return item.type === 'numeric' ? displayInspectionDecimal(value, item.precision) : value;
}

function EvidencePhoto({ photo, sessionId, onZoom }) {
    const name = photo.original_name ?? photo.filename;
    const stream = useStationDocument(inlineRoot + '/inspection/evidence/' + photo.id, sessionId, 'image');
    const url = useObjectUrl(stream?.data);
    return <button type="button" className="st-thumbnail" onClick={() => onZoom({ photo, name })} disabled={!url}
        aria-label={'放大照片 ' + name}>
        {url ? <img src={url} alt={name} /> : stream?.error ? '照片不可用' : '加载照片…'}
    </button>;
}

function EvidenceZoom({ selected, sessionId, close }) {
    const stream = useStationDocument(selected ? inlineRoot + '/inspection/evidence/' + selected.photo.id : null, sessionId, 'image');
    const url = useObjectUrl(stream?.data);
    return <AnimatedModal open={Boolean(selected)} title={selected?.name ?? '照片预览'} onClose={close}>
        {url ? <img src={url} alt={selected.name} className="st-photo-full" />
            : <p role="status">{stream?.error?.message ?? '加载照片…'}</p>}
    </AnimatedModal>;
}

function MobileQrModal({ grant, photos, refresh, label, close }) {
    const remaining = useCountdown(grant.expires_at);
    const received = photos.some((photo) => !grant.existing.includes(photo.id));
    const grantUrl = new URL(grant.upload_url, window.location.origin);
    const url = new URL(mobileUploadPath, window.location.origin);
    url.hash = grantUrl.hash;
    const polling = !received && remaining !== 0;
    useEffect(() => {
        if (!polling) return;
        const timer = setInterval(() => refresh(), 2500);
        return () => clearInterval(timer);
    }, [polling, refresh]);
    return <AnimatedModal open title={'手机扫码传图 · ' + label} onClose={close}>
        <div className="st-qr">
            {received ? <InlineAlert tone="ok" title="照片已收到">可关闭窗口，返回检验表。</InlineAlert>
                : remaining === 0 ? <InlineAlert tone="warning">二维码已过期，请关闭后重新生成。</InlineAlert>
                    : <>
                        {['localhost', '127.0.0.1', '::1', '[::1]'].includes(window.location.hostname) &&
                            <InlineAlert tone="warning" title="当前通过本机地址访问">手机扫码无法连通本机地址，请改用局域网 IP 或域名打开后再生成二维码。</InlineAlert>}
                        <QrCodeSvg value={url.href} size={216} />
                        <a className="mes-button mes-button--secondary" href={url.href} target="_blank" rel="noreferrer">打开拍照页</a>
                        <p role="status">等待手机上传 · {countdownText(remaining)}</p>
                    </>}
        </div>
    </AnimatedModal>;
}

export function InspectionSheetPanel({ inspection, actionId, model, drafts, onDraft, saveRecords, busy, editable, signable,
    job, permissions, ipqcDrafts, setIpqcDrafts, photoEditable = editable, worker, request, refresh, highlight }) {
    const [zoom, setZoom] = useState(null);
    const [qr, setQr] = useState(null);
    const [invalidation, setInvalidation] = useState(null);
    const [mutual, setMutual] = useState(null);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [secondary, setSecondary] = useState(null);
    const canIpqc = permissions?.can_ipqc ?? permissions?.independent_available;
    const canSupervisor = permissions?.can_supervisor_sign ?? permissions?.independent_available;
    const canMutual = permissions?.can_mutual ?? permissions?.mutual_available;
    const activeSheets = model.sheets.filter((sheet) => sheet.id === actionId);
    const sessionId = worker?.session_id;

    useEffect(() => {
        setMutual(null);
        setSecondary(null);
    }, [actionId]);

    async function invalidate(event) {
        event.preventDefault();
        const reason = new FormData(event.currentTarget).get('reason').trim();
        if (!reason) return;
        const { action, item, photo } = invalidation;
        if (await request('/inspection/evidence/' + photo.id, { action_id: action, item_id: item, reason }, 'DELETE')) setInvalidation(null);
    }

    // The two inspectors share a panel, but each advances through their own measurements.
    function advance(event) {
        if (event.key !== 'Enter' || event.nativeEvent.isComposing || event.keyCode === 229 || !event.target.matches('input[type="text"]')) return;
        const self = event.target.closest('[data-self-check]');
        if (!self && !event.target.closest('[data-ipqc-check]')) return;
        event.preventDefault();
        const scope = self ? '[data-self-check]' : '[data-ipqc-check]';
        const fields = [...event.currentTarget.querySelectorAll(scope + ' .st-measure input[type="text"]:enabled')];
        const index = fields.indexOf(event.target);
        const next = index >= 0 && fields[index + 1];
        if (next) next.focus();
        else if (self) document.getElementById('st-scan')?.focus();
        else event.currentTarget.querySelector('[data-save-ipqc]:enabled')?.focus();
    }

    return <section className="st-stack" aria-label="工序检验" onKeyDown={advance}>
        {activeSheets.map(({ id, parameters: sheet }) => {
            const { roles, changed, signed, autoRescan, handover, missingIpqc } = inspectionWorkflow(job, model, id, worker);
            const badFormat = model.invalid_values.some((ref) => ref.action_id === id);
            const ipqcChanged = model.ipqc_unrecorded.some((ref) => ref.action_id === id);
            const ipqcBadFormat = model.ipqc_invalid_values?.some((ref) => ref.action_id === id);
            const stale = model.stale_signatures.some((ref) => ref.action_id === id)
                || (changed.length > 0 && inspection.signatures.some((row) => row.action_id === id));
            const missing = missingIpqc || ipqcChanged || [...model.missing_items, ...model.missing_photos, ...model.invalid_evidence]
                .some((ref) => ref.action_id === id) || sheet.items.some((item) => item.required && model.items[itemKey(id, item.id)].verdict === 'pending');
            const filled = sheet.items.filter((item) => {
                const { verdict } = model.items[itemKey(id, item.id)];
                return verdict === 'ok' || verdict === 'ng';
            }).length;
            const selfPending = roles.includes('self') && !signed('self');
            const recorder = [...new Set(inspection.items.filter((row) => row.action_id === id && row.verdict !== 'pending')
                .map((row) => row.recorded_by_name || (String(row.recorded_by) === String(worker?.user_id) ? worker.name : '姓名未知')))];
            const pendingIpqc = sheet.items.filter((item) => {
                const key = itemKey(id, item.id);
                const saved = model.items[key].saved;
                return item.ipqc_verify && saved && saved.verdict !== 'pending' && model.ipqcItems[key].saved?.verdict !== 'ok';
            });
            const needsIpqc = permissions?.needs_ipqc && (!canIpqc || editable);
            const needsSupervisor = permissions?.needs_supervisor_sign && sheet.supervisor_sign && !canSupervisor;
            return <article key={id} className="st-stack">
                <div className="st-heading">
                    <h3>{sheet.title}</h3>
                    <div className="mes-button-row">
                        {changed.length > 0 && <Badge tone="warning">{changed.length} 项待保存</Badge>}
                        <span className="mes-numeric">{filled} / {sheet.items.length} 已记录</span>
                    </div>
                </div>
                <AnimatedProgressBar value={filled} max={sheet.items.length} label="检验记录进度" />
                {sheet.items.map((item, index) => {
                    const key = itemKey(id, item.id);
                    const row = model.items[key];
                    const ipqcRow = model.ipqcItems?.[key];
                    const rowId = inspectionRowId(id, item.id);
                    const missingPhoto = model.missing_photos.some((ref) => ref.action_id === id && ref.item_id === item.id);
                    const edited = Object.hasOwn(drafts ?? {}, key);
                    const update = (value, note) => onDraft(key, { value, note });
                    const ipqcEdited = Object.hasOwn(ipqcDrafts, key);
                    const canIpqcEdit = Boolean(item.ipqc_verify && canIpqc && !editable && row.saved && row.saved.verdict !== 'pending');
                    const updateIpqc = (value, note) => setIpqcDrafts((prev) => ({ ...prev, [key]: { value, note } }));
                    return <div key={key} className="st-inspection-row" id={rowId} tabIndex={-1}
                        data-verdict={row.verdict} data-highlighted={highlight?.id === rowId || undefined}>
                        <Pulse
                            className="st-inspection-body" active={highlight?.id === rowId || row.verdict === 'ng'}
                            danger={row.verdict === 'ng'}>
                            <div className="st-heading">
                                <strong><span className="st-item-index">{index + 1}</span> {item.label} {item.required && <span className="st-required">必填</span>}
                                    {item.ipqc_verify && <> <Badge tone="info">IPQC 复核</Badge></>}
                                    {item.category && <> <Badge tone="neutral">{item.category}</Badge></>}
                                </strong>
                                {row.verdict !== 'pending' && <Badge className="st-verdict" tone={row.verdict === 'ok' ? 'ok' : 'danger'}>
                                    {row.verdict === 'invalid' ? '格式有误' : row.verdict === 'ok' ? '合格' : '不合格'}
                                </Badge>}
                            </div>
                            {(item.standard || item.method) && <p className="mes-muted text-sm">
                                {[item.standard && `标准：${item.standard}`, item.method && `工具/方法：${item.method}`].filter(Boolean).join(' · ')}
                            </p>}
                            <div className="st-inspection-fields" data-self-check="true">
                                <div className="st-field st-measure">
                                    {item.type === 'numeric' && <span className="st-spec">{formatNumericSpec(item)}</span>}
                                    <div className="st-value" data-verdict={row.verdict}>
                                        <InspectionInput item={item} row={row} edited={edited} editable={editable && !busy} update={update} booleanLabels={['合格', '不合格']} />
                                        {item.type === 'numeric' && item.unit && <span className="st-unit-suffix">{item.unit}</span>}
                                    </div>
                                </div>
                                <NoteField label={item.label} note={row.note} open={row.verdict === 'ng'}
                                    disabled={!editable || busy} onChange={(note) => update(
                                        item.type === 'numeric' && !edited ? displayInspectionDecimal(row.value, item.precision) : row.value, note,
                                    )} />
                            </div>
                            {item.ipqc_verify && <div className="st-subpanel st-stack">
                                <div className="st-heading">
                                    <span className="text-sm font-semibold">IPQC 专检复核</span>
                                    {ipqcRow?.verdict && ipqcRow.verdict !== 'pending'
                                        ? <Badge tone={ipqcRow.verdict === 'ok' ? 'ok' : 'danger'}>
                                            {ipqcRow.verdict === 'invalid' ? '格式有误' : ipqcRow.verdict === 'ok' ? '合格' : '不合格'}
                                        </Badge>
                                        : <Badge tone="neutral">待 IPQC 复核</Badge>}
                                </div>
                                {ipqcRow?.saved && ipqcRow.saved.verdict !== 'pending' && !canIpqcEdit && (
                                    <p className="text-sm mes-muted">
                                        复核值：{verifiedValue(item, ipqcRow.saved)}{item.unit ? ` ${item.unit}` : ''}
                                        {ipqcRow.saved.recorded_by_name && ` · 复核人 ${ipqcRow.saved.recorded_by_name}`}
                                        {ipqcRow.saved.note ? ` · ${ipqcRow.saved.note}` : ''}
                                    </p>
                                )}
                                {canIpqcEdit && <div className="st-inspection-fields" data-ipqc-check="true">
                                    <div className="st-field st-measure">
                                        <span className="st-spec">专检实测（{item.label}）</span>
                                        <div className="st-value" data-verdict={ipqcRow.verdict}>
                                            <InspectionInput item={{ ...item, label: `${item.label} IPQC复核` }} row={ipqcRow}
                                                edited={ipqcEdited} editable={!busy} update={updateIpqc} />
                                            {item.type === 'numeric' && item.unit && <span className="st-unit-suffix">{item.unit}</span>}
                                        </div>
                                    </div>
                                    <label className="st-field">IPQC 复核备注
                                        <input type="text" aria-label={`${item.label} IPQC复核备注`} maxLength={2000} value={ipqcRow?.note ?? ''}
                                            disabled={busy} onChange={(event) => updateIpqc(
                                                item.type === 'numeric' && !ipqcEdited ? displayInspectionDecimal(ipqcRow?.value, item.precision) : (ipqcRow?.value ?? ''),
                                                event.target.value,
                                            )} />
                                    </label>
                                </div>}
                            </div>}
                            {item.photo_policy !== 'none' && <div className="st-photo-slot">
                                <p className={missingPhoto ? 'st-required' : 'mes-muted'}>
                                    {item.photo_policy === 'required' ? '必拍照片' : item.photo_policy === 'required_on_ng' ? 'NG 时必拍' : '选拍照片'}
                                    {' · '}{row.photos.length} 张{missingPhoto ? ' · 缺少照片' : ''}
                                </p>
                                <div className="mes-button-row">
                                    {row.photos.map((photo) => <div key={photo.id} className="st-evidence">
                                        <EvidencePhoto photo={photo} sessionId={sessionId} onZoom={setZoom} />
                                        {photoEditable && <Button variant="secondary" disabled={busy}
                                            onClick={() => setInvalidation({ action: id, item: item.id, photo })}>重拍 / 作废本轮图</Button>}
                                    </div>)}
                                </div>
                                {photoEditable && <div className="mes-button-row">
                                    <label className="mes-button mes-button--secondary st-file-action"><Camera size={17} /> 本机拍照 / 选图
                                        <input type="file" aria-label={item.label + '本机拍照或选图'} accept="image/jpeg,image/png,image/webp"
                                            disabled={busy} onChange={(event) => {
                                                const photo = event.target.files[0];
                                                event.target.value = '';
                                                if (photo) request('/inspection/evidence', multipart({ action_id: id, item_id: item.id, photo }));
                                            }} />
                                    </label>
                                    <Button variant="secondary" disabled={busy} onClick={async () => {
                                        const grant = await request('/inspection/mobile-token', { action_id: id, item_id: item.id });
                                        if (grant) setQr({ ...grant, action: id, item, existing: row.photos.map((photo) => photo.id) });
                                    }}><QrCode size={17} /> 手机扫码传图</Button>
                                </div>}
                            </div>}
                        </Pulse>
                    </div>;
                })}
                {editable && <Button variant="secondary" disabled={!changed.length || badFormat || busy}
                    onClick={() => saveRecords(id)}>保存检验记录</Button>}
                {!editable && canIpqc && ipqcChanged && <Button disabled={ipqcBadFormat || busy} data-save-ipqc
                    onClick={() => saveRecords(id, true)}>保存 IPQC 复核</Button>}
                {needsIpqc && <Button disabled={busy || !pendingIpqc.length || changed.length > 0}
                    onClick={() => setSecondary('ipqc')}>质检员现场复核（IPQC）</Button>}
                {secondary && permissions?.action_id === id && <SecondarySignModal kind={secondary}
                    {...{ job, sheet, pendingIpqc, model, request, busy }} close={() => setSecondary(null)} />}
                {roles.length > 0 && <div className="st-signatures st-stack" id={inspectionRowId(id)} tabIndex={-1}
                    data-highlighted={highlight?.id === inspectionRowId(id) || undefined}>
                    <Pulse key={highlight?.id === inspectionRowId(id) ? highlight.sequence : 'signatures'}
                        active={highlight?.id === inspectionRowId(id)} className="st-stack">
                        {stale && <Badge tone="warning">数据已改，需重新签认</Badge>}
                        <p className="mes-muted">记录人 · {recorder.length ? recorder.join('、') : '待记录'}</p>
                        {handover && editable && <p className="st-required">请由原记录人签认，或交接后重新实测并保存。</p>}
                        {missingIpqc && <p className="st-required">请先完成 IPQC 复核</p>}
                        {selfPending && roles.includes('mutual') && <p className="st-required">请先完成自检签认</p>}
                        <div className="mes-button-row">
                            {roles.map((role) => {
                                const valid = signed(role);
                                const allowed = role === 'self' ? editable && signable && !handover : role === 'supervisor' ? (signable && canSupervisor)
                                    : signable && !selfPending && (editable || canMutual !== false);
                                if (!valid && role === 'supervisor' && needsSupervisor) {
                                    return <Button key={role} disabled={busy || !filled || missing || changed.length > 0}
                                        onClick={() => setSecondary('supervisor')}>主管现场签核</Button>;
                                }
                                if (!valid && role === 'self' && allowed && autoRescan) {
                                    return <Badge key={role} tone="neutral">自检：回扫整机 SN 时自动签认</Badge>;
                                }
                                return valid ? <Badge key={role} tone="ok">{roleName(role)}已签 · {valid.signer_name || (String(valid.signer_id) === String(worker?.user_id)
                                    ? worker.name : '姓名未知')}</Badge>
                                    : <Button key={role} variant="secondary" disabled={!allowed || !filled || missing || changed.length > 0 || busy}
                                        onClick={() => role === 'mutual' ? setMutual(id)
                                            : request('/inspection/sign', { action_id: id, role, quality_method: 'session' })}>{roleName(role)}签认</Button>;
                            })}
                        </div>
                    </Pulse>
                </div>}
            </article>;
        })}
        {inspection.previous_cycles?.length > 0 && <Button variant="secondary" onClick={() => setHistoryOpen(true)}>查看历史轮次</Button>}
        <AnimatedDrawer open={historyOpen} title="历史检验轮次" onClose={() => setHistoryOpen(false)}>
            <div className="st-stack">{inspection.previous_cycles?.map((cycle) => <CycleHistory key={cycle.cycle}
                cycle={cycle} sheets={model.sheets} sessionId={sessionId} onZoom={setZoom} />)}</div>
        </AnimatedDrawer>
        <EvidenceZoom selected={zoom} sessionId={sessionId} close={() => setZoom(null)} />
        {qr && <MobileQrModal grant={qr} label={qr.item.label} refresh={refresh}
            photos={model.items[itemKey(qr.action, qr.item.id)]?.photos ?? []} close={() => setQr(null)} />}
        {mutual && <MutualSignModal worker={worker} busy={busy} close={() => setMutual(null)}
            prepare={(body) => request('/inspection/sign/challenge', { ...body, action_id: mutual })}
            sign={(body) => request('/inspection/sign', { ...body, action_id: mutual })} />}
        <StationModal open={Boolean(invalidation)} title="作废本轮照片" onClose={() => setInvalidation(null)}>
            {invalidation && <form className="mes-form" onSubmit={invalidate}>
                <p>作废后可重拍。原图和作废原因会保留在检验记录中。</p>
                <label className="st-field">作废原因<textarea name="reason" required maxLength={1500} /></label>
                <Button variant="danger" disabled={busy} type="submit">作废本轮照片</Button>
            </form>}
        </StationModal>
    </section>;
}

function CycleHistory({ cycle, sheets, sessionId, onZoom }) {
    const [expanded, setExpanded] = useState(false);
    const itemDefinition = (row) => sheets.find((sheet) => sheet.id === row.action_id)?.parameters.items.find((item) => item.id === row.item_id);
    const label = (action, item) => itemDefinition({ action_id: action, item_id: item })?.label ?? item;
    return <details onToggle={(event) => setExpanded(event.currentTarget.open)}>
        <summary>第 {cycle.cycle} 轮</summary>
        {expanded && <div className="st-stack">
            {cycle.items.map((row) => <div key={row.id} className="st-heading">
                <span>{label(row.action_id, row.item_id)} · {displayInspectionDecimal(row.numeric_value, itemDefinition(row)?.precision) ?? row.text_value ?? '未填写'}</span>
                <Badge tone={row.verdict === 'ng' ? 'danger' : 'neutral'}>
                    {row.verdict === 'pending' ? '待填写' : row.verdict.toUpperCase()}{row.invalidated_at ? ' · 已作废' : ''}
                </Badge>
            </div>)}
            {cycle.evidences.map((photo) => <div key={photo.id} className="st-evidence">
                <EvidencePhoto photo={photo} sessionId={sessionId} onZoom={onZoom} />
                <span>{label(photo.action_id, photo.item_id)}{photo.invalidated_at ? ' · 已作废' : ''}</span>
            </div>)}
        </div>}
    </details>;
}

export default InspectionSheetPanel;
