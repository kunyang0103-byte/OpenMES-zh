import React, { useCallback, useEffect, useId, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Camera, ScanBarcode, TabletSmartphone } from 'lucide-react';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import { prepareTabletPhoto } from '../../components/inspection/photoUpload.js';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import { roleLabel, useAuth } from '../../lib/auth.jsx';
import { formatDateTime } from '../../lib/format.js';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { formatNumericSpec, InspectionInput } from '../terminal/InspectionInput.jsx';
import { inspectionModel, inspectionRoles, itemKey, itemValue, roleName } from '../terminal/inspectionState.js';
import SopLightboxModal from '../terminal/SopLightboxModal.jsx';
import IpqcBadPartPanel from './IpqcBadPartPanel.jsx';
import IpqcReworkVerifyPanel from './IpqcReworkVerifyPanel.jsx';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';
import './ipqc.css';

const tabs = [
    { value: 'ipqc', label: '过程巡检 IPQC' },
    { value: 'bad-parts', label: '坏件隔离与拍照' },
    { value: 'rework', label: '返工复检与放行' },
];

const filters = {
    actionable: '待处理', ready: '可立即复核', ng: '有 NG', waiting_self: '待自检', held: '已冻结', all: '全部',
};
const states = {
    ipqc_ng: ['有 NG 待冻结', 'danger'], ready_for_ipqc: ['可复核', 'teal'], held: ['已冻结', 'warning'],
    waiting_self: ['待自检', 'neutral'], unavailable: ['暂不可检', 'neutral'], completed: ['已完成', 'ok'],
};
const countKeys = { ready: 'ready_for_ipqc', ng: 'ipqc_ng' };
const photoPolicies = { required: '必拍照片', required_on_ng: 'NG 时必拍', optional: '选拍照片' };

function CameraScanner({ onScan, close }) {
    const video = useRef(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        let stopped = false;
        let stream;
        let timer;
        const stop = () => {
            stopped = true;
            clearTimeout(timer);
            stream?.getTracks().forEach((track) => track.stop());
            stream = null;
        };
        const fail = () => {
            if (!stopped) setFailed(true);
            stop();
        };
        async function start() {
            const detector = new window.BarcodeDetector();
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } } });
            if (stopped) return stop();
            const player = video.current;
            player.srcObject = stream;
            await player.play();
            async function read() {
                if (stopped) return;
                const matches = player.readyState >= 2 && player.videoWidth > 0 ? await detector.detect(player) : [];
                if (stopped) return;
                const code = matches.find((item) => item.rawValue?.trim())?.rawValue.trim();
                if (code) {
                    stop();
                    onScan(code);
                } else {
                    timer = setTimeout(() => read().catch(fail), 250);
                }
            }
            await read();
        }
        start().catch(fail);
        return stop;
    }, [onScan]);

    return <AnimatedModal open title="扫描单台条码" onClose={close}>
        {failed ? <InlineAlert tone="danger">无法使用摄像头，请检查相机权限或手动输入条码。</InlineAlert>
            : <video ref={video} muted playsInline aria-label="条码取景框" className="w-full" />}
        <Button variant="secondary" onClick={close}>关闭扫码</Button>
    </AnimatedModal>;
}

function ScanBar({ mode, onSelect, disabled, camera, setCamera, setBusy }) {
    const [code, setCode] = useState('');
    const [looking, setLooking] = useState(false);
    const [error, setError] = useState('');
    const request = useRef(null);
    useEffect(() => () => request.current?.abort(), []);
    const scan = useCallback(async (value) => {
        setCamera(false);
        setError('');
        setLooking(true);
        setBusy(true);
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        try {
            const { data } = await api(`${QUALITY_API}/ipqc-lookup?q=${encodeURIComponent(value)}${mode === 'spot' ? '&all_steps=1' : ''}`,
                { signal: controller.signal });
            if (controller.signal.aborted) return;
            onSelect(data.unit_id, data.step, data.active_step ? data : null);
            setCode('');
        } catch (failure) {
            if (!controller.signal.aborted) setError(qualityError(failure));
        } finally {
            if (!controller.signal.aborted) {
                setLooking(false);
                setBusy(false);
            }
        }
    }, [mode, onSelect, setCamera, setBusy]);
    const canScan = typeof window !== 'undefined' && window.isSecureContext && 'BarcodeDetector' in window
        && navigator.mediaDevices?.getUserMedia;

    return <>
        <form className="ipqc-scan" onSubmit={(event) => {
            event.preventDefault();
            if (!disabled && !looking && code.trim()) scan(code.trim());
        }}>
            <Input scanner label="扫描或输入 SN / PSN" placeholder="扫描单台条码后回车" autoComplete="off"
                value={code} disabled={disabled || looking} onChange={(event) => setCode(event.target.value)} />
            <Button type="submit" disabled={disabled || looking || !code.trim()}
                title={disabled || looking ? '正在处理，请稍候。' : !code.trim() ? '请先扫描或输入整机 SN / PSN。' : undefined}>
                <ScanBarcode size={20} />{looking ? '查询中…' : '查找单台'}
            </Button>
            {canScan && <Button variant="secondary" disabled={disabled || looking} onClick={() => setCamera(true)}>相机扫码</Button>}
        </form>
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        {camera && <CameraScanner onScan={scan} close={() => setCamera(false)} />}
    </>;
}

function Serial({ unit }) {
    return <strong className="ipqc-serial">{unit.sn && <>SN {unit.sn} </>}{unit.psn && unit.psn !== unit.sn && <>PSN {unit.psn}</>}</strong>;
}

function StepInfo({ step }) {
    const [label, tone] = step.has_sheets === false && step.queue_state !== 'held'
        ? (step.can_spot_check ? ['可现场抽检', 'teal'] : ['暂不可抽检', 'neutral'])
        : states[step.queue_state] ?? states.waiting_self;
    return <>
        <span>工序 {step.step_no} · {step.step_name} · {step.station_name || '待认领工位'}</span>
        <span className="mes-button-row">
            <Badge tone={tone}>{label}</Badge>
            <span>第 {step.cycle} 轮</span>
            {step.reinspection && <Badge tone="warning">返工复测</Badge>}
        </span>
    </>;
}

function Queue({ mode, query, selected, select, setPage, disabled }) {
    const rows = query.data ?? [];
    return <aside className="ipqc-queue" aria-label="待检列表" aria-busy={query.loading}>
        {query.loading && !query.data && <p role="status">正在读取巡检队列…</p>}
        {query.error && <InlineAlert tone="danger">{qualityError(query.error)}</InlineAlert>}
        {!query.loading && !query.error && !rows.length && <EmptyState title="当前筛选下暂无待检单台" />}
        {rows.map((row) => mode === 'spot' ? <button type="button" className="ipqc-ticket mes-card" key={row.unit_id}
            aria-pressed={selected?.unitId === row.unit_id} disabled={disabled} onClick={() => select(row.unit_id, null)}>
            <Serial unit={row} />
            <span className="mes-muted">{row.order_no} · {row.line_name}</span>
            <span>{row.product_name}</span>
            <span className="ipqc-between">
                <strong>已抽检 {row.spot_check_count ?? 0} 次</strong>
                {row.has_open_hold && <Badge tone="danger">有活动冻结</Badge>}
            </span>
        </button> : <button type="button" className="ipqc-ticket mes-card" key={`${row.unit_id}-${row.step_no}-${row.cycle}`}
            aria-pressed={selected?.unitId === row.unit_id && selected.step === row.step_no}
            disabled={disabled} onClick={() => select(row.unit_id, row.step_no)}>
            <Serial unit={row} />
            <span className="mes-muted">{row.order_no} · {row.line_name}</span>
            <StepInfo step={row} />
            <span className="ipqc-between">
                <strong>{row.total_ipqc === 0 && row.needs_mutual_sign
                    ? '待互检签字' : `已复核 ${row.completed_ipqc} / ${row.total_ipqc}`}</strong>
                <span className="mes-muted">{row.operator_name || '暂无操作工'}</span>
            </span>
        </button>)}
        <QualityPager meta={query.meta} onPage={setPage} />
    </aside>;
}

function Gallery({ items, zoom, remove, disabled }) {
    return <div className="mes-button-row">
        {items.map((photo, index) => <div className="ipqc-photo" key={photo.id ?? photo.url}>
            <button type="button" onClick={() => zoom({ items, index })}>
                <img src={appPath(photo.thumb_url || photo.url)} loading="lazy" alt={photo.caption || '检验照片'} />
            </button>
            {remove && <Button variant="secondary" disabled={disabled} onClick={() => remove(photo)}>作废照片</Button>}
        </div>)}
    </div>;
}

function SopGuide({ sop, zoom, close }) {
    const lists = [['劳保要求', sop.ppe], ['工装设备 / 量具', sop.tools], ['车间辅料', sop.consumables]];
    return <AnimatedModal open size="lg" title="作业指导（SOP）" onClose={close}>
        <div className="ipqc-stack">
            {sop.safety_notes && <InlineAlert tone="warning" title="安全警示">{sop.safety_notes}</InlineAlert>}
            {sop.instruction && <p className="whitespace-pre-wrap">{sop.instruction}</p>}
            {lists.map(([title, rows]) => rows?.length > 0 && <section key={title}>
                <strong>{title}</strong>
                {rows.map((entry, index) => <p key={index}>{typeof entry === 'string' ? entry :
                    [entry.name, entry.model || entry.spec, entry.code, entry.qty_note, entry.quantity || entry.qty].filter(Boolean).join(' · ')}</p>)}
            </section>)}
            {sop.media?.length ? <Gallery items={sop.media} zoom={zoom} /> : <p className="mes-muted">本工序暂无图纸。</p>}
        </div>
    </AnimatedModal>;
}

function Verdict({ value }) {
    const [tone, text] = {
        ok: ['ok', '合格'], ng: ['danger', '不合格'], invalid: ['danger', '数值格式有误'],
    }[value] ?? ['neutral', '待复核'];
    return <Badge tone={tone}>{text}</Badge>;
}

function showValue(item, value) {
    if (typeof value === 'boolean') return value ? '合格 / OK' : '不合格 / NG';
    if (item.type === 'numeric') return [displayInspectionDecimal(value, item.precision), item.unit].filter(Boolean).join(' ');
    return value;
}

function advanceMeasurement(event) {
    if (event.key !== 'Enter' || event.defaultPrevented || event.repeat || event.nativeEvent.isComposing || event.keyCode === 229) return;
    const selector = '.ipqc-review-fields input[inputmode="decimal"]:enabled';
    if (!event.target.matches(selector)) return;
    event.preventDefault();
    const detail = event.currentTarget.closest('.ipqc-detail');
    const inputs = [...detail.querySelectorAll(selector)];
    const next = inputs[inputs.indexOf(event.target) + 1] ?? detail.querySelector('.ipqc-save:enabled');
    next?.focus();
}

function InspectionItem({ item, self, review, edited, operator, editable, canCapture, busy, update, upload, remove, zoom, missing }) {
    const photos = self.photos.map((photo) => ({ ...photo, caption: photo.original_name || photo.filename || item.label }));
    const ready = ['ok', 'ng'].includes(self.verdict) && self.value != null && self.value !== '';
    const allowPhoto = Object.hasOwn(photoPolicies, item.photo_policy) && canCapture;
    return <article className="ipqc-item ipqc-stack" data-ipqc-verify={item.ipqc_verify ? 'true' : undefined}>
        <div className="mes-button-row">
            <h4>{item.label}</h4>
            {item.required && <Badge>必检</Badge>}
            {item.ipqc_verify && <Badge tone="info">IPQC 复核</Badge>}
            {item.category && <Badge>{item.category}</Badge>}
        </div>
        {(item.standard || item.method) && <p className="mes-muted">
            {[item.standard && '标准 · ' + item.standard, item.method && '方法 · ' + item.method].filter(Boolean).join('　')}
        </p>}
        {item.type === 'numeric' && <strong>{formatNumericSpec(item)}</strong>}
        <div className="ipqc-reference">
            {ready ? <>
                <div className="mes-button-row">
                    <strong>自检值 {showValue(item, self.value)}</strong>
                    <Verdict value={self.verdict} />
                    <span>记录人 {self.saved.recorded_by_name || operator || '未提供'}</span>
                </div>
                <p>自检备注 · {self.note || '无'}</p>
            </> : <Badge>待工人自检</Badge>}
        </div>
        {review && <div className="ipqc-stack">
            <div className="mes-button-row">
                <strong>IPQC 复核</strong><Verdict value={review.verdict} />
                {edited && <Badge tone="warning">未保存</Badge>}
            </div>
            {editable && !ready && <p className="mes-muted">等待工人完成自检后方可复核</p>}
            {editable && ready ? <div className="ipqc-review-fields" onKeyDown={advanceMeasurement}>
                <InspectionInput item={{ ...item, label: item.label + ' IPQC 复核' }} inputClassName="mes-input"
                    booleanLabels={['合格 / OK', '不合格 / NG']} row={review} edited={edited} editable={!busy} update={update} />
                <Input label="复核备注" aria-label={item.label + '复核备注'} maxLength={2000} disabled={busy}
                    value={review.note} onChange={(event) => update(
                        item.type === 'numeric' && !edited ? displayInspectionDecimal(review.value, item.precision) : review.value,
                        event.target.value,
                    )} />
            </div> : review.verdict !== 'pending' && <p>复核值 {showValue(item, review.value)} · 复核备注 {review.note || '无'}</p>}
        </div>}
        {(photos.length > 0 || allowPhoto) && <div className="ipqc-stack">
            <Gallery items={photos} zoom={zoom} remove={allowPhoto ? remove : null} disabled={busy} />
            <div className="mes-button-row">
                {allowPhoto && <label className="mes-button mes-button--secondary ipqc-upload">
                    <Camera size={18} />平板拍照 / 上传照片
                    <input type="file" accept="image/*" capture="environment" aria-label={item.label + '拍照或上传照片'}
                        disabled={busy} onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (file) upload(file);
                        }} />
                </label>}
                {missing ? <Badge tone="danger">缺少照片</Badge> : <span className="mes-muted">{photoPolicies[item.photo_policy]}</span>}
            </div>
        </div>}
    </article>;
}

function ActionDialog({ dialog, busy, error, close, submit }) {
    const signing = dialog.kind === 'sign';
    const holding = dialog.kind === 'hold';
    const methods = [{ value: 'pin', label: '个人 PIN' }, { value: 'password', label: '个人密码' }]
        .filter(({ value }) => dialog.methods?.includes(value));
    const defectCodes = useQualityQuery(holding ? `${QUALITY_API}/defect-codes?is_active=1` : null);
    const codes = (defectCodes.data ?? []).filter((item) => item.is_active !== false);
    const title = signing ? '互检签字' : holding ? '确认 NG 冻结' : '作废检验照片';
    return <AnimatedModal open title={title} onClose={close}>
        <form className="ipqc-stack" onSubmit={(event) => {
            event.preventDefault();
            if (busy || (holding && defectCodes.loading) || (signing && !methods.length)) return;
            const values = Object.fromEntries(new FormData(event.currentTarget));
            if (!signing) {
                values.reason = values.reason.trim() || null;
                if (holding) {
                    if (codes.length && !values.defect_code_id) return;
                    values.defect_code_id = Number(values.defect_code_id) || null;
                } else if (!values.reason) return;
            }
            submit(values);
        }}>
            {signing ? <>
                <strong>{dialog.sheet.parameters.title}</strong>
                {methods.length ? <>
                    <Select name="quality_method" label="本人核验方式" options={methods} />
                    <Input name="quality_credential" type="password" label="个人 PIN 或密码" autoComplete="off" maxLength={512} required />
                </> : <InlineAlert tone="warning">没有可用的核验方式，请联系管理员设置个人 PIN 或开通工作台登录。</InlineAlert>}
            </> : holding ? <>
                <p>冻结本台并通知质量人员处理。</p>
                {defectCodes.loading && <p role="status">正在读取缺陷代码…</p>}
                {!defectCodes.loading && !defectCodes.error && <Select name="defect_code_id" label="缺陷代码"
                    required={codes.length > 0} disabled={busy || !codes.length} options={[
                    { value: '', label: codes.length ? '请选择缺陷代码' : '暂无启用的缺陷代码' },
                    ...codes.map(({ id, code, name }) => ({ value: id, label: `${code} · ${name}` })),
                ]} />}
                {defectCodes.error ? <>
                    <InlineAlert tone="warning">缺陷代码读取失败，可填写冻结原因后直接冻结，或关闭后重试。</InlineAlert>
                    <Input name="reason" label="冻结原因" required pattern=".*\S.*" maxLength={1500} disabled={busy} />
                </> : <label className="mes-field">冻结原因（选填）
                    <textarea className="mes-input" name="reason" rows={3} maxLength={1500} disabled={busy || defectCodes.loading}
                        placeholder="可补充缺陷部位、实测结果或其他说明" />
                </label>}
            </> : <>
                <p>作废后需重新核对照片和签字。</p>
                <Input name="reason" label="作废原因" required pattern=".*\S.*" maxLength={1500} />
            </>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="mes-dialog-actions">
                <Button variant="secondary" disabled={busy} onClick={close}>取消</Button>
                <Button type="submit" variant={signing ? 'primary' : 'danger'} disabled={busy || (holding && defectCodes.loading) || (signing && !methods.length)}>
                    {signing ? '确认签字' : holding ? '确认冻结' : '确认作废'}
                </Button>
            </div>
        </form>
    </AnimatedModal>;
}

function needsPhoto(item, self, review, gateMissing) {
    if (item.photo_policy === 'required' || (item.photo_policy === 'required_on_ng' && [self.verdict, review?.verdict].includes('ng'))) {
        return !self.photos.length || gateMissing;
    }
    return false;
}

function needsMutual(sheet, signatures) {
    return inspectionRoles(sheet.parameters).includes('mutual')
        && !signatures.some((row) => row.action_id === sheet.id && row.role_type === 'mutual');
}

function SheetSignatures({ signatures }) {
    if (!signatures.length) return null;
    return <div className="mes-button-row">
        {signatures.map((row) => <Badge key={row.role_type} tone="ok">
            {row.role_type === 'supervisor' ? '主管签认' : roleName(row.role_type) + '签名'} · {row.signer_name || '姓名未提供'} · {formatDateTime(row.signed_at)}
        </Badge>)}
    </div>;
}

function mutualSignHint(id, model) {
    const has = (key) => model[key].some((entry) => entry.action_id === id);
    if (has('missing_items')) return '请先完成本表自检记录。';
    if (has('missing_ipqc_items') || has('ipqc_unrecorded')) return '请先完成并保存本表的 IPQC 复核。';
    if (has('invalid_evidence')) return '请先作废无法核验的照片并重新拍摄。';
    if (has('missing_photos')) return '请先补齐本表必拍照片。';
}

function SpotCheckList({ entries, showStep = false }) {
    return <ul className="grid grid-cols-1 content-start auto-rows-max max-h-48 gap-2 overflow-y-auto text-sm">
        {entries.map((entry) => <li key={entry.id} className="grid gap-1 rounded-md bg-slate-50 p-2">
            <div className="mes-button-row">
                <Badge tone={entry.passed ? 'ok' : 'danger'}>{entry.passed ? '抽检合格' : '抽检不合格'}</Badge>
                {showStep && <span>工序 {entry.step_no}{entry.step_name && ` · ${entry.step_name}`}</span>}
                <span>第 {entry.cycle} 轮 · {entry.inspector_name || '巡检员'} · {formatDateTime(entry.created_at)}</span>
            </div>
            <p>{entry.observations}</p>
        </li>)}
    </ul>;
}

function ReworkLink({ openRework, children }) {
    return openRework ? <Button variant="ghost" className="underline" onClick={openRework}>{children}</Button>
        : <Link className="underline font-semibold" to="/quality?tab=holds">{children}</Link>;
}

function SpotChecks({ unitId, step, query, noSheets, busy, setBusy, refresh, openRework }) {
    const [spotPassed, setSpotPassed] = useState(true);
    const [spotScope, setSpotScope] = useState('unit');
    const [spotNotes, setSpotNotes] = useState('');
    const [defectId, setDefectId] = useState('');
    const codes = useQualityQuery(!spotPassed ? `${QUALITY_API}/defect-codes?is_active=1` : null);
    const [error, setError] = useState('');
    const [result, setResult] = useState(null);
    const detail = query.data;
    const otherSteps = (detail?.unit_spot_checks ?? []).filter((entry) => Number(entry.step_no) !== Number(step.step_no));
    const disabled = busy || (!detail && query.loading) || !spotNotes.trim();

    async function submitSpotCheck(event) {
        event.preventDefault();
        if (disabled || !step.can_spot_check) return;
        setBusy(true);
        setError('');
        setResult(null);
        try {
            await api(`${QUALITY_API}/ipqc`, { method: 'POST', body: {
                unit_id: unitId, step: step.step_no, ...(step.station_id ? { station_id: step.station_id } : {}),
                ...(!spotPassed && defectId && { defect_code_id: Number(defectId) }),
                passed: spotPassed, batch_scope: !spotPassed && spotScope === 'batch', notes: spotNotes.trim(),
            } });
            setSpotNotes('');
            setDefectId('');
            setResult(spotPassed ? 'passed' : 'held');
            setSpotPassed(true);
            setSpotScope('unit');
            refresh();
        } catch (failure) {
            setError(qualityError(failure));
            if (failure.status === 409) refresh();
        } finally {
            setBusy(false);
        }
    }

    return <section className="mes-card ipqc-stack" aria-label="现场抽检（不阻塞工序）">
        <h3>现场抽检（不阻塞工序）</h3>
        {noSheets && <InlineAlert tone="info">本工序未配置结构化过程检验表，可直接核对现场作业并登记非阻塞抽检结果。</InlineAlert>}
        {step.spot_checks?.length > 0 && <SpotCheckList entries={step.spot_checks} />}
        {otherSteps.length > 0 && <details>
            <summary className="cursor-pointer py-2 font-medium">本台近期抽检记录</summary>
            <SpotCheckList entries={otherSteps} showStep />
        </details>}
        {step.can_spot_check === false && step.spot_check_blocker && <InlineAlert tone="warning">{step.spot_check_blocker}</InlineAlert>}
        {step.can_spot_check === true && <form className="ipqc-stack" onSubmit={submitSpotCheck}>
            <p className="mes-muted">现场抽检不影响正常工位流转；仅当发现乱填或实物不合格时，选择「抽检不合格并冻结」拦截后续流转。</p>
            <div className="mes-button-row" role="group" aria-label="抽检结论">
                <Button aria-pressed={spotPassed} variant={spotPassed ? 'primary' : 'secondary'} disabled={busy}
                    onClick={() => { setSpotPassed(true); setSpotScope('unit'); }}>抽检合格（继续流转）</Button>
                <Button aria-pressed={!spotPassed} variant={spotPassed ? 'secondary' : 'danger'} disabled={busy}
                    onClick={() => setSpotPassed(false)}>抽检不合格并冻结</Button>
            </div>
            {!spotPassed && <Select label="冻结范围" value={spotScope} disabled={busy} onChange={(event) => setSpotScope(event.target.value)}
                options={[{ value: 'unit', label: '仅冻结本台' }, { value: 'batch', label: '冻结同批次全部在制' }]} />}
            {!spotPassed && <Select label="缺陷代码（选填）" value={defectId} disabled={busy || codes.loading}
                onChange={(event) => setDefectId(event.target.value)} options={[
                    { value: '', label: codes.error ? '暂时无法加载，仍可提交冻结' : '请选择缺陷代码' },
                    ...(codes.data ?? []).filter((item) => item.is_active !== false).map(({ id, code, name, severity }) => ({
                        value: id, label: [code, name, { minor: '轻微', major: '严重', critical: '致命' }[severity]].filter(Boolean).join(' · '),
                    })),
                ]} />}
            <Input label="现场抽检说明" value={spotNotes} disabled={busy} onChange={(event) => setSpotNotes(event.target.value)}
                placeholder="填写核对结果、实测复查值或异常原因" maxLength={1500} required />
            <Button type="submit" variant={spotPassed ? 'primary' : 'danger'} disabled={disabled}
                title={busy || (!detail && query.loading) ? '正在处理，请稍候。' : !spotNotes.trim() ? '请先填写现场抽检说明。' : undefined}>提交现场抽检</Button>
        </form>}
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        {result && <InlineAlert tone="ok">{result === 'passed' ? '现场抽检合格，已登记。' : <>
            现场抽检不合格，已冻结。<ReworkLink openRework={openRework}>前往冻结与返工</ReworkLink>
        </>}</InlineAlert>}
    </section>;
}

function UnitDetail({ selected, select, nextUnit, query, revision, refresh, busy, setBusy, modal, setModal, openRework }) {
    const [drafts, setDrafts] = useState({});
    const [error, setError] = useState('');
    const [message, setMessage] = useState(null);
    const [viewer, setViewer] = useState(null);
    const detail = query.data;
    const disabled = busy || (!detail && query.loading);
    const step = detail?.active_step;
    const cycle = step?.cycle;
    const summaries = [detail?.unit, detail];
    const hasSummary = summaries.some((item) => item?.open_shortages_count != null || Array.isArray(item?.open_shortages));
    // Some inspection responses only include unit identity, without the traveler's shortage summary.
    const shortages = useQualityQuery(detail?.unit?.id && !hasSummary
        ? `${MES_API}/orders/units/${detail.unit.id}/shortages?status=open` : null, revision);
    const previousCycle = useRef(null);
    useEffect(() => {
        // A failed poll has no cycle. Keep the draft until the server confirms a different round.
        if (query.error && !detail) {
            setModal(null);
            setViewer(null);
        }
        if (cycle == null) return;
        if (previousCycle.current != null && cycle !== previousCycle.current) {
            setDrafts({});
            setModal(null);
            setViewer(null);
            setError('');
            setMessage({ text: '检验轮次已更新，请重新填写本轮复核值。' });
        }
        previousCycle.current = cycle;
    }, [cycle, query.error, detail, setModal]);

    const readError = query.error && <InlineAlert tone="danger" title="巡检详情读取失败">
        {detail && '已保留上次结果与未保存的输入，请刷新后核对。'}{qualityError(query.error)}
    </InlineAlert>;
    if (readError && !detail) return readError;
    const hasShortages = summaries.some((item) => item?.open_shortages_count > 0 || item?.open_shortages?.length > 0)
        || shortages.data?.length > 0;
    const warning = hasShortages ? <InlineAlert tone="warning" title="本台仍有未关闭的欠料或待补录 SN">
        请在 FQC 终检前完成补料或补录序列号，并关闭相关记录。
    </InlineAlert> : shortages.error && <InlineAlert tone="info">暂时无法核对欠料和待补录 SN，请刷新后重试。</InlineAlert>;
    if (!step) return query.loading ? <p role="status">正在读取巡检详情…</p> : <>{readError}{warning}<EmptyState title="本台暂无可巡检工序" /></>;

    const { unitId } = selected;
    const state = step.inspection ?? {};
    const gate = state.gate ?? {};
    const held = step.queue_state === 'held';
    const editable = typeof step.editable === 'boolean'
        ? step.editable
        : (!['held', 'unavailable', 'completed'].includes(step.queue_state) && step.station_id != null);
    const model = inspectionModel(state, {}, editable ? drafts : {});
    const noSheets = !step.has_sheets && model.sheets.length === 0;
    const signatures = (state.signatures ?? []).filter((row) => !row.invalidated_at
        && !model.stale_signatures.some((ref) => ref.action_id === row.action_id && ref.role_type === row.role_type));
    const focus = { step: step.step_no, cycle, release: detail.release, station_id: step.station_id };
    const failed = [...(gate.ng_items ?? []), ...(gate.ng_ipqc_items ?? [])];
    const failures = step.hold?.inspection_failures ?? failed;
    const reviewRows = Object.values(model.ipqcItems);
    const reviewed = reviewRows.filter((row) => ['ok', 'ng'].includes(row.verdict)).length;
    const hasDrafts = model.ipqc_unrecorded.length > 0;
    const incomplete = model.ipqc_unrecorded.some(({ action_id, item_id }) => {
        const key = itemKey(action_id, item_id);
        return !['ok', 'ng'].includes(model.ipqcItems[key].verdict) || model.items[key].verdict === 'pending';
    });
    const saveHint = disabled ? '正在处理，请稍候。' : !hasDrafts ? '请先填写或修改 IPQC 复核值。'
        : incomplete ? '请核对自检记录并补全有效的复核值。' : undefined;
    const missing = new Set();
    for (const sheet of model.sheets) {
        for (const item of sheet.parameters.items) {
            const key = itemKey(sheet.id, item.id);
            const gateMissing = model.missing_photos.some((row) => row.action_id === sheet.id && row.item_id === item.id);
            if (needsPhoto(item, model.items[key], model.ipqcItems[key], gateMissing)) missing.add(key);
        }
    }

    function updateDraft(key, item, value, note) {
        setMessage(null);
        const saved = model.ipqcItems[key].saved;
        const savedValue = itemValue(item, saved);
        const nextNote = note ?? '';
        const unchanged = value === savedValue || (item.type === 'numeric'
            && value === displayInspectionDecimal(savedValue, item.precision));
        setDrafts((current) => {
            if (unchanged && nextNote === (saved?.note ?? '')) {
                const next = { ...current };
                delete next[key];
                return next;
            }
            return { ...current, [key]: { value, note: nextNote } };
        });
    }
    function open(dialog) {
        setError('');
        setMessage(null);
        setModal(dialog);
    }
    function close() {
        if (!busy) open(null);
    }
    function zoom(value) {
        setViewer(value);
        if (!modal) setModal({ kind: 'photo' });
    }
    async function write(operation, success) {
        if (busy) return;
        setBusy(true);
        setError('');
        setMessage(null);
        try {
            await operation();
            setModal(null);
            setMessage(success);
            refresh();
        } catch (failure) {
            setError(qualityError(failure));
            if (!modal || failure.status === 409) refresh();
        } finally {
            setBusy(false);
        }
    }

    function save() {
        write(async () => {
            for (const sheet of model.sheets) {
                const items = model.ipqc_unrecorded.filter((row) => row.action_id === sheet.id).map(({ item_id }) => {
                    const { value, note } = drafts[itemKey(sheet.id, item_id)];
                    return { item_id, value: typeof value === 'string' ? value.trim() : value, note: note.trim() || null };
                });
                if (!items.length) continue;
                await api(`${MES_API}/orders/units/${unitId}/inspection/record`, {
                    method: 'POST', body: { ...focus, inspector_role: 'ipqc', action_id: sheet.id, items },
                });
                // Partial success must never resubmit a completed sheet or lose the remaining ones.
                setDrafts((current) => {
                    const next = { ...current };
                    for (const item of items) delete next[itemKey(sheet.id, item.item_id)];
                    return next;
                });
            }
        }, { text: 'IPQC 复核已保存。', canAdvance: true });
    }
    function upload(action_id, item_id, file) {
        write(async () => {
            const body = new FormData();
            Object.entries({ ...focus, action_id, item_id }).forEach(([key, value]) => body.append(key, value));
            body.append('photo', await prepareTabletPhoto(file));
            await api(`${MES_API}/orders/units/${unitId}/inspection/evidence`, { method: 'POST', body });
        }, { text: '检验照片已上传。' });
    }
    function sign(sheet, credentials = { quality_method: 'session' }) {
        write(() => api(`${MES_API}/orders/units/${unitId}/inspection/sign`, {
            skipSessionExpiry: Object.hasOwn(credentials, 'quality_credential'),
            method: 'POST', body: { ...focus, action_id: sheet.id, role: 'mutual', ...credentials },
        }), { text: '互检签字已完成。', canAdvance: true });
    }
    function submit(values) {
        if (modal.kind === 'sign') return sign(modal.sheet, values);
        if (modal.kind === 'hold') {
            return write(() => api(`${MES_API}/orders/units/${unitId}/inspection/ng-hold`, {
                method: 'POST', body: { ...focus, defect_code_id: values.defect_code_id, reason: values.reason },
            }), { text: '已冻结本台，请前往「返工复检与放行」处理。', canAdvance: true });
        }
        const { photo } = modal;
        write(() => api(`${MES_API}/orders/units/${unitId}/inspection/evidence/${photo.id}`, {
            method: 'DELETE', body: { ...focus, action_id: photo.action_id, item_id: photo.item_id, reason: values.reason },
        }), { text: '检验照片已作废。' });
    }

    return <>
        {readError}
        <header className="mes-card ipqc-stack">
            <div className="ipqc-between">
                <Serial unit={detail.unit} />
                <Button variant="secondary" disabled={busy} onClick={() => open({ kind: 'sop' })}>查看 SOP 图纸</Button>
            </div>
            <p>{detail.order_no} · {detail.product} · {detail.line_name}</p>
            <StepInfo step={step} />
            {detail.steps.length > 1 && <div className="mes-button-row" aria-label="切换工序">
                {detail.steps.map((entry) => <Button key={entry.step_no} disabled={busy} aria-pressed={entry.step_no === step.step_no}
                    variant={entry.step_no === step.step_no ? 'primary' : 'secondary'} onClick={() => select(unitId, entry.step_no)}>
                    {entry.step_no} · {entry.step_name}
                </Button>)}
            </div>}
        </header>
        {warning}
        {!noSheets && !step.station_id && <InlineAlert tone="warning">本工序尚未被操作工认领工位，暂不可提交 IPQC 复核。</InlineAlert>}
        {held && <InlineAlert tone="danger" title="本台已冻结">
            {step.hold?.reason} <ReworkLink openRework={openRework}>前往冻结与返工</ReworkLink>
        </InlineAlert>}
        {!noSheets && step.reinspection && <InlineAlert tone="warning" title={`返工复测 · 第 ${cycle} 轮`}>
            请完成本轮检验、照片及签字，再前往<ReworkLink openRework={openRework}>冻结与返工</ReworkLink>解除冻结。
        </InlineAlert>}
        {model.invalid_evidence.length > 0 && <InlineAlert tone="danger">
            有检验照片未通过校验，请作废异常照片并重新拍摄后再签字。
        </InlineAlert>}
        {model.sheets.map((sheet) => <section className="ipqc-stack ipqc-sheet" key={sheet.id}>
            <h3>{sheet.parameters.title || sheet.name}</h3>
            <SheetSignatures signatures={signatures.filter((row) => row.action_id === sheet.id)} />
            {sheet.parameters.items.map((item) => {
                const key = itemKey(sheet.id, item.id);
                const failedWhileHeld = held && failures.some((row) => row.action_id === sheet.id && row.item_id === item.id);
                return <InspectionItem key={item.id} item={item} self={model.items[key]} review={model.ipqcItems[key]}
                    edited={editable && Boolean(drafts[key])} operator={step.operator_name} editable={editable} busy={busy}
                    canCapture={step.station_id != null && (editable || failedWhileHeld)} missing={missing.has(key)}
                    update={(value, note) => updateDraft(key, item, value, note)}
                    upload={(file) => upload(sheet.id, item.id, file)} remove={(photo) => open({ kind: 'remove', photo })} zoom={zoom} />;
            })}
        </section>)}
        {(step.can_spot_check !== undefined || step.spot_checks?.length > 0) && <SpotChecks key={`${step.step_no}-${cycle}`}
            {...{ unitId, step, query, noSheets, busy, setBusy, refresh, openRework }} />}
        {!noSheets && <footer className="ipqc-actions ipqc-stack">
            {error && !modal && <InlineAlert tone="danger">{error}</InlineAlert>}
            {message && <InlineAlert tone="ok" actions={message.canAdvance && nextUnit && !hasDrafts &&
                <Button disabled={disabled} onClick={() => select(nextUnit.unit_id, nextUnit.step_no)}>下一台待检 →</Button>}>
                {message.text}
            </InlineAlert>}
            <div className="mes-button-row" aria-live="polite">
                <strong>IPQC 复核 {reviewed} / {reviewRows.length}</strong>
                <Badge tone={model.ng_items.length + model.ng_ipqc_items.length ? 'danger' : 'neutral'}>
                    NG {model.ng_items.length + model.ng_ipqc_items.length}
                </Badge>
                <Badge tone={missing.size ? 'warning' : 'neutral'}>缺照 {missing.size}</Badge>
                {incomplete && <span className="mes-muted">请检查未保存的复核值。</span>}
            </div>
            {editable && <div className="mes-button-row">
                <Button className="ipqc-save" disabled={Boolean(saveHint)} title={saveHint} onClick={save}>保存 IPQC 复核</Button>
                {model.sheets.filter((sheet) => needsMutual(sheet, signatures)).map((sheet) => {
                    const hint = disabled ? '正在处理，请稍候。' : mutualSignHint(sheet.id, model);
                    return <Button key={sheet.id} variant="secondary" disabled={Boolean(hint)} title={hint}
                        onClick={() => sheet.parameters.mutual_reauth ? open({ kind: 'sign', sheet, methods: detail.mutual_reauth_methods }) : sign(sheet)}>
                        {model.sheets.length > 1 && (sheet.parameters.title || sheet.name) + ' · '}互检签字
                    </Button>;
                })}
                {hasDrafts && (model.ng_items.length + model.ng_ipqc_items.length > 0 || failed.length > 0)
                    && <span className="text-amber-800">请先保存 IPQC 复核，再执行一键 NG 冻结。</span>}
                {failed.length > 0 && <Button variant="danger" disabled={disabled || hasDrafts}
                    title={disabled ? '正在处理，请稍候。' : hasDrafts ? '请先保存当前检验草稿后再冻结。' : undefined}
                    onClick={() => open({ kind: 'hold' })}>一键 NG 冻结</Button>}
            </div>}
        </footer>}
        {modal?.kind === 'sop' && <SopGuide sop={step.sop ?? {}} zoom={zoom} close={close} />}
        {viewer && <SopLightboxModal open items={viewer.items} index={viewer.index} sessionId={null}
            title={modal?.kind === 'photo' ? '检验照片大图' : undefined}
            onSelect={(index) => setViewer({ ...viewer, index })} onClose={() => {
                setViewer(null);
                if (modal?.kind === 'photo') close();
            }} />}
        {['hold', 'sign', 'remove'].includes(modal?.kind) && <ActionDialog dialog={modal} {...{ busy, error, close, submit }} />}
    </>;
}

export default function IpqcWorkspace({ standalone = false, onChange = () => {} }) {
    const { user, role } = useAuth();
    const tabId = useId();
    const [tab, setTab] = useState('ipqc');
    const [busy, setBusy] = useState(false);
    const [revision, setRevision] = useState(0);

    function switchTab(next) {
        if (busy || tab === next) return;
        setTab(next);
        if (next === 'ipqc') setRevision((value) => value + 1);
    }

    return <div className={`ipqc ipqc-stack${standalone ? ' ipqc-standalone' : ''}`}>
        <header className="ipqc-between">
            {standalone ? <>
                <Link className="mes-button mes-button--secondary" to="/quality">← 返回质量工作台</Link>
                <h1>平板质量工作台</h1>
                <span className="mes-button-row">{user?.name ?? user?.username}<Badge tone="teal">{roleLabel(role)}</Badge></span>
            </> : <Link className="mes-button mes-button--secondary" to="/ipqc"><TabletSmartphone size={14} aria-hidden="true" />进入平板全屏巡检</Link>}
        </header>
        <fieldset className="ipqc-tabs" disabled={busy}>
            <AnimatedTabs tabs={tabs} value={tab} onChange={switchTab} label="平板质量工作台" id={tabId} />
        </fieldset>
        {/* Keep inspection drafts mounted when the inspector visits another panel. */}
        <section role="tabpanel" hidden={tab !== 'ipqc'} id={`${tabId}-panel-ipqc`} aria-labelledby={`${tabId}-tab-ipqc`}>
            <InspectionPanel openRework={standalone ? () => switchTab('rework') : null} active={tab === 'ipqc'} {...{ busy, setBusy, onChange, revision, setRevision }} />
        </section>
        <section role="tabpanel" hidden={tab !== 'bad-parts'} id={`${tabId}-panel-bad-parts`} aria-labelledby={`${tabId}-tab-bad-parts`}>
            {tab === 'bad-parts' && <IpqcBadPartPanel onChange={onChange} onBusyChange={setBusy} />}
        </section>
        <section role="tabpanel" hidden={tab !== 'rework'} id={`${tabId}-panel-rework`} aria-labelledby={`${tabId}-tab-rework`}>
            {tab === 'rework' && <IpqcReworkVerifyPanel userId={user?.id} onChange={onChange} onBusyChange={setBusy} />}
        </section>
    </div>;
}

function InspectionPanel({ active, busy, setBusy, onChange, revision, setRevision, openRework }) {
    const [mode, setMode] = useState('queue');
    const [search, setSearch] = useState('');
    const [line, setLine] = useState('');
    const [status, setStatus] = useState('actionable');
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState(null);
    const [showList, setShowList] = useState(true);
    const [camera, setCamera] = useState(false);
    const [modal, setModal] = useState(null);
    const params = new URLSearchParams({ status, page, per_page: 20 });
    if (line) params.set('line_id', line);
    const spotParams = new URLSearchParams({ page, per_page: 20 });
    if (line) spotParams.set('line_id', line);
    if (search.trim()) spotParams.set('q', search.trim());
    const queue = useQualityQuery(mode === 'queue' ? `${QUALITY_API}/ipqc-queue?${params}`
        : `${QUALITY_API}/ipqc-spot-units?${spotParams}`, revision);
    const nextUnit = mode === 'queue' && queue.data?.find((row) => row.unit_id !== selected?.unitId
        && ['ready_for_ipqc', 'ipqc_ng'].includes(row.queue_state));
    const detailParams = new URLSearchParams();
    if (selected?.step != null) detailParams.set('step', selected.step);
    if (mode === 'spot') detailParams.set('all_steps', '1');
    const detail = useQualityQuery(selected ? `${QUALITY_API}/ipqc-units/${selected.unitId}?${detailParams}` : null,
        revision, selected?.revision === revision ? selected.snapshot : null);
    const layout = useRef(null);
    const select = useCallback((unitId, step, snapshot) => {
        setSelected({ unitId, step, snapshot, revision });
        setShowList(false);
    }, [revision]);
    // Keep the chosen step stable when a spot-check candidate was opened without a step number.
    useEffect(() => {
        if (mode === 'spot' && selected?.step === null && !detail.loading && detail.data?.active_step) {
            setSelected({ ...selected, step: detail.data.active_step.step_no, snapshot: detail.data, revision });
        }
    }, [mode, selected, detail.loading, detail.data, revision]);
    useEffect(() => {
        if (selected && layout.current?.getBoundingClientRect().top < 0) {
            layout.current.scrollIntoView({ block: 'start' });
        }
    }, [selected, showList]);

    function refresh() {
        setRevision((value) => value + 1);
        onChange();
    }
    useEffect(() => {
        if (!active || busy || modal || camera || queue.loading || detail.loading) return;
        const poll = () => { if (!document.hidden) setRevision((value) => value + 1); };
        const timer = setInterval(poll, 15_000);
        document.addEventListener('visibilitychange', poll);
        return () => {
            clearInterval(timer);
            document.removeEventListener('visibilitychange', poll);
        };
    }, [active, busy, modal, camera, queue.loading, detail.loading, setRevision]);

    return <div className="ipqc-stack" data-view={showList ? 'queue' : 'detail'}>
        <div className="mes-card ipqc-stack ipqc-toolbar">
            <div role="group" aria-label="巡检模式" className="mes-button-row">
                {[['queue', '待复核队列'], ['spot', '现场抽检（不阻塞）']].map(([key, label]) => <Button key={key}
                    aria-pressed={mode === key} variant={mode === key ? 'primary' : 'secondary'} disabled={busy}
                    onClick={() => {
                        if (mode === key) return;
                        setMode(key);
                        setPage(1);
                        setSelected(null);
                        setShowList(true);
                    }}>{label}</Button>)}
            </div>
            <ScanBar key={mode} onSelect={select} disabled={busy} {...{ mode, camera, setCamera, setBusy }} />
            <div className="ipqc-filters mes-button-row">
                <Select aria-label="产线" value={line} onChange={(event) => { setLine(event.target.value); setPage(1); }}
                    options={[{ value: '', label: '全部产线' }, ...(queue.lines ?? []).map((row) => ({ value: row.id, label: row.name }))]} />
                {mode === 'spot' ? <Input label="筛选整机 SN / PSN / 工单号" value={search} maxLength={120}
                    onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                    : Object.entries(filters).map(([key, label]) => <Button key={key} aria-pressed={status === key}
                        variant={status === key ? 'primary' : 'secondary'} onClick={() => { setStatus(key); setPage(1); }}>
                        {label} {queue.counts?.[countKeys[key] ?? key] ?? '—'}
                    </Button>)}
                <Button variant="secondary" disabled={busy || queue.loading || detail.loading} onClick={refresh}>刷新</Button>
            </div>
        </div>
        <div className="ipqc-layout" ref={layout}>
            <Queue query={queue} {...{ mode, selected, select, setPage }} disabled={busy} />
            <section className="ipqc-detail ipqc-stack" aria-label="巡检详情">
                <Button className="ipqc-back" variant="secondary" disabled={busy} onClick={() => setShowList(true)}>← 返回待检列表</Button>
                {selected ? <UnitDetail key={`${selected.unitId}-${selected.step}`} query={detail}
                    {...{ selected, select, nextUnit, revision, refresh, busy, setBusy, modal, setModal, openRework }} />
                    : <EmptyState title="请选择待检单台" description="点击左侧工序卡片或扫描 SN / PSN 条码开始巡检。" />}
            </section>
        </div>
    </div>;
}
