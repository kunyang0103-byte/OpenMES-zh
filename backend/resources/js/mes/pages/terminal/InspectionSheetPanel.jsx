import React, { useEffect, useState } from 'react';
import { Camera, QrCode } from 'lucide-react';
import { AnimatedDrawer, AnimatedModal, AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import QrCodeSvg from '../../components/ui/QrCodeSvg.jsx';
import MutualSignModal from './MutualSignModal.jsx';
import { inspectionModel, inspectionRoles, inspectionRowId, itemKey, itemValue, roleName } from './inspectionState.js';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { inlineRoot, multipart } from './terminalApi.js';
import { countdownText, Pulse, StationModal, useCountdown, useObjectUrl, useStationDocument } from './TerminalUI.jsx';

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
    const url = new URL('/mes/mobile-upload', window.location.origin);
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
                        <QrCodeSvg value={url.href} size={216} />
                        <a className="mes-button mes-button--secondary" href={url.href} target="_blank" rel="noreferrer">打开拍照页</a>
                        <p role="status">等待手机上传 · {countdownText(remaining)}</p>
                    </>}
        </div>
    </AnimatedModal>;
}

function InspectionInput({ item, row, edited, editable, update }) {
    if (item.type === 'boolean' || item.type === 'enum') {
        const options = item.type === 'boolean' ? [[true, 'OK'], [false, 'NG']] : item.options.map((option) => [option, option]);
        return <div role="group" aria-label={item.label} className="mes-button-row">
            {options.map(([value, label]) => <Button key={String(value)} aria-pressed={row.value === value}
                variant={row.value === value ? (row.verdict === 'ng' ? 'danger' : 'primary') : 'secondary'}
                disabled={!editable} onClick={() => update(value, row.note)}>{label}</Button>)}
        </div>;
    }
    return <input type="text" inputMode={item.type === 'numeric' ? 'decimal' : undefined}
        maxLength={item.type === 'numeric' ? 20 : 2000} autoComplete="off"
        aria-label={item.label} aria-invalid={row.verdict === 'invalid'} disabled={!editable}
        value={item.type === 'numeric' && !edited ? displayInspectionDecimal(row.value, item.precision) : row.value}
        onChange={(event) => update(event.target.value, row.note)} />;
}

function formatNumericSpec(item) {
    const min = displayInspectionDecimal(item.min, item.precision);
    const max = displayInspectionDecimal(item.max, item.precision);
    const nominal = displayInspectionDecimal(item.nominal, item.precision);
    const tol = displayInspectionDecimal(item.tolerance, item.precision);
    const minOp = item.min_inclusive === false ? '>' : '≥';
    const maxOp = item.max_inclusive === false ? '<' : '≤';
    let range = '实测值';
    if (min != null && max != null) {
        range = item.min_inclusive === false || item.max_inclusive === false
            ? `${minOp} ${min} 且 ${maxOp} ${max}`
            : `${min}–${max}`;
    } else if (min != null) {
        range = `${minOp} ${min}`;
    } else if (max != null) {
        range = `${maxOp} ${max}`;
    }
    const target = nominal != null ? `（名义 ${nominal}${tol != null ? ` ± ${tol}` : ''}）` : '';
    return `${range}${item.unit ? ' ' + item.unit : ''}${target}`;
}

export function InspectionSheetPanel({ inspection, actionId, model: givenModel, drafts, onDraft, onSaved, busy, editable, signable,
    independentAvailable = false, photoEditable = editable, worker, request, refresh, highlight }) {
    const [zoom, setZoom] = useState(null);
    const [qr, setQr] = useState(null);
    const [invalidation, setInvalidation] = useState(null);
    const [mutual, setMutual] = useState(null);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [ipqcDrafts, setIpqcDrafts] = useState({});
    const model = givenModel && Object.keys(ipqcDrafts).length === 0
        ? givenModel
        : inspectionModel(inspection, drafts, ipqcDrafts);
    const activeSheets = model.sheets.filter((sheet) => sheet.id === actionId);
    const sessionId = worker?.session_id;

    async function invalidate(event) {
        event.preventDefault();
        const reason = new FormData(event.currentTarget).get('reason').trim();
        if (!reason) return;
        const { action, item, photo } = invalidation;
        if (await request('/inspection/evidence/' + photo.id, { action_id: action, item_id: item, reason }, 'DELETE')) setInvalidation(null);
    }

    return <section className="st-stack" aria-label="工序检验">
        {activeSheets.map(({ id, parameters: sheet }) => {
            const changed = model.unrecorded.filter((ref) => ref.action_id === id);
            const badFormat = model.invalid_values.some((ref) => ref.action_id === id);
            const ipqcChanged = Object.keys(ipqcDrafts).filter((key) => key.startsWith(id + ':')).map((key) => key.slice(id.length + 1));
            const ipqcBadFormat = model.ipqc_invalid_values?.some((ref) => ref.action_id === id);
            const stale = model.stale_signatures.some((ref) => ref.action_id === id)
                || (changed.length > 0 && inspection.signatures.some((row) => row.action_id === id));
            const missing = [...model.missing_items, ...(model.missing_ipqc_items ?? []), ...model.missing_photos, ...model.invalid_evidence]
                .some((ref) => ref.action_id === id);
            const recorded = sheet.items.filter((item) => {
                const verdict = model.items[itemKey(id, item.id)].saved?.verdict;
                return verdict === 'ok' || verdict === 'ng';
            }).length;
            const recorder = [...new Set(inspection.items.filter((row) => row.action_id === id && row.verdict !== 'pending').map((row) => row.recorded_by))];
            return <article key={id} className="st-stack">
                <div className="st-heading"><h3>{sheet.title}</h3><span className="mes-numeric">{recorded} / {sheet.items.length} 已记录</span></div>
                <AnimatedProgressBar value={recorded} max={sheet.items.length} label="检验记录进度" />
                {sheet.items.map((item) => {
                    const key = itemKey(id, item.id);
                    const row = model.items[key];
                    const ipqcRow = model.ipqcItems?.[key];
                    const rowId = inspectionRowId(id, item.id);
                    const missingPhoto = model.missing_photos.some((ref) => ref.action_id === id && ref.item_id === item.id);
                    const edited = Object.hasOwn(drafts ?? {}, key);
                    const update = (value, note) => onDraft(key, { value, note });
                    const ipqcEdited = Object.hasOwn(ipqcDrafts, key);
                    const canIpqcEdit = Boolean(item.ipqc_verify && independentAvailable && !editable && row.saved && row.saved.verdict !== 'pending');
                    const updateIpqc = (value, note) => setIpqcDrafts((prev) => ({ ...prev, [key]: { value, note } }));
                    return <div key={key} className="st-inspection-row" id={rowId} tabIndex={-1} data-highlighted={highlight?.id === rowId || undefined}>
                        <Pulse
                            className="st-inspection-body" active={highlight?.id === rowId || row.verdict === 'ng'}
                            danger={row.verdict === 'ng'}>
                            <div className="st-heading">
                                <strong>{item.label} {item.required && <span className="st-required">必填</span>}
                                    {item.ipqc_verify && <> <Badge tone="info">IPQC 复核</Badge></>}
                                    {item.category && <> <Badge tone="neutral">{item.category}</Badge></>}
                                </strong>
                                {row.verdict !== 'pending' && <Badge tone={row.verdict === 'ok' ? 'ok' : 'danger'}>
                                    {row.verdict === 'invalid' ? '格式有误' : row.verdict.toUpperCase()}
                                </Badge>}
                            </div>
                            {(item.standard || item.method) && <p className="mes-muted text-sm">
                                {[item.standard && `标准：${item.standard}`, item.method && `工具/方法：${item.method}`].filter(Boolean).join(' · ')}
                            </p>}
                            <div className="st-inspection-fields">
                                <div className="st-field">
                                    {item.type === 'numeric' && <span className="st-spec">{formatNumericSpec(item)}</span>}
                                    <InspectionInput item={item} row={row} edited={edited} editable={editable && !busy} update={update} />
                                </div>
                                <label className="st-field">备注
                                    <input type="text" aria-label={item.label + '备注'} maxLength={2000} value={row.note}
                                        disabled={!editable || busy} onChange={(event) => update(
                                            item.type === 'numeric' && !edited ? displayInspectionDecimal(row.value, item.precision) : row.value,
                                            event.target.value,
                                        )} />
                                </label>
                            </div>
                            {item.ipqc_verify && <div className="st-subpanel st-stack">
                                <div className="st-heading">
                                    <span className="text-sm font-semibold">IPQC 专检复核</span>
                                    {ipqcRow?.verdict && ipqcRow.verdict !== 'pending'
                                        ? <Badge tone={ipqcRow.verdict === 'ok' ? 'ok' : 'danger'}>
                                            {ipqcRow.verdict === 'invalid' ? '格式有误' : ipqcRow.verdict.toUpperCase()}
                                        </Badge>
                                        : <Badge tone="neutral">待 IPQC 复核</Badge>}
                                </div>
                                {ipqcRow?.saved && ipqcRow.saved.verdict !== 'pending' && !canIpqcEdit && (
                                    <p className="text-sm mes-muted">
                                        复核值：{itemValue(item, ipqcRow.saved) || '—'}{item.unit ? ` ${item.unit}` : ''}
                                        {ipqcRow.saved.note ? ` · ${ipqcRow.saved.note}` : ''}
                                    </p>
                                )}
                                {canIpqcEdit && <div className="st-inspection-fields">
                                    <div className="st-field">
                                        <span className="st-spec">专检实测（{item.label}）</span>
                                        <InspectionInput item={{ ...item, label: `${item.label} IPQC复核` }} row={ipqcRow ?? { value: '', note: '', verdict: 'pending' }}
                                            edited={ipqcEdited} editable={!busy} update={updateIpqc} />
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
                {editable && <Button disabled={!changed.length || badFormat || busy} onClick={async () => {
                    const items = changed.map(({ item_id }) => {
                        const { value, note } = drafts[itemKey(id, item_id)];
                        return { item_id, value: typeof value === 'string' ? value.trim() || null : value, note: note.trim() || null };
                    });
                    if (await request('/inspection/record', { action_id: id, items })) onSaved(changed.map((ref) => itemKey(id, ref.item_id)));
                }}>保存检验记录</Button>}
                {!editable && independentAvailable && ipqcChanged.length > 0 && <Button disabled={ipqcBadFormat || busy} onClick={async () => {
                    const items = ipqcChanged.map((item_id) => {
                        const { value, note } = ipqcDrafts[itemKey(id, item_id)];
                        return { item_id, value: typeof value === 'string' ? value.trim() || null : value, note: (note ?? '').trim() || null };
                    });
                    if (await request('/inspection/record', { action_id: id, inspector_role: 'ipqc', items })) {
                        setIpqcDrafts((prev) => Object.fromEntries(Object.entries(prev).filter(([key]) => !key.startsWith(id + ':'))));
                    }
                }}>保存 IPQC 复核</Button>}
                {inspectionRoles(sheet).length > 0 && <div className="st-signatures st-stack" id={inspectionRowId(id)} tabIndex={-1}
                    data-highlighted={highlight?.id === inspectionRowId(id) || undefined}>
                    <Pulse key={highlight?.id === inspectionRowId(id) ? highlight.sequence : 'signatures'}
                        active={highlight?.id === inspectionRowId(id)} className="st-stack">
                        {stale && <Badge tone="warning">数据已改，需重新签认</Badge>}
                        <p className="mes-muted">记录人 · {recorder.length ? recorder.map((id) => String(id) === String(worker?.user_id)
                            ? worker.name : '员工 #' + id).join('、') : '待记录'}</p>
                        <div className="mes-button-row">
                            {inspectionRoles(sheet).map((role) => {
                                const signed = inspection.signatures.find((row) => row.action_id === id && row.role_type === role && !row.invalidated_at);
                                const valid = signed && !changed.length && !model.stale_signatures.some((ref) => ref.action_id === id && ref.role_type === role);
                                const allowed = role === 'self' ? editable : role === 'supervisor' ? (signable && independentAvailable) : signable;
                                return valid ? <Badge key={role} tone="ok">{roleName(role)}已签 · {String(signed.signer_id) === String(worker?.user_id)
                                    ? worker.name : '员工 #' + signed.signer_id}</Badge>
                                    : <Button key={role} variant="secondary" disabled={!allowed || !recorded || missing || changed.length > 0 || busy}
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
