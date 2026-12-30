import { useCountdown } from '../../lib/useCountdown.js';
import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { useIsPresent } from 'motion/react';
import { CheckCircle2, FilterX, KeyRound, PackageCheck, ScanBarcode, ShieldAlert, SlidersHorizontal } from 'lucide-react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { countdownText } from './TerminalUI.jsx';
import { playScanTone, prepareScanAudio } from './scanAudio.js';
import { isUncertain, materialSignRead, materialSignWrite, sessionKey } from './terminalApi.js';

const SIGN_SCOPE_HINT = '物料签收仅确认「仓库 → 产线」整单收料入线边；装机时仍需在工位「物料绑定」中逐台扫码绑定到具体整机 SN。';
const SIGN_OPTIONS = '核对实物后可一键整单签收、勾选批量签收，或继续逐批核量签收。';

function formatQty(value) {
    const num = Number(value);
    if (!Number.isFinite(num)) return String(value ?? '0');
    return String(Number(num.toFixed(4)));
}

function Issuer({ item }) {
    const automatic = item.issued_source === 'erp';
    return <span className="st-sign-issuer">
        <span className="st-sign-kv whitespace-nowrap">
            <span className="st-sign-kv__label">发料人</span>{' '}
            <span className="st-sign-kv__value">{item.issued_by_name || (automatic ? 'ERP 自动发料' : '仓库')}</span>
        </span>
        {automatic && <Badge tone="info" className="whitespace-nowrap shrink-0">ERP 自动同步</Badge>}
        {item.erp_job_no && <Badge className="whitespace-nowrap shrink-0">ERP 任务 {item.erp_job_no}</Badge>}
    </span>;
}

function errorMessageOf(error) {
    const validation = error?.details?.errors && Object.values(error.details.errors).flat()[0];
    return validation || error?.message || '操作失败，请重试。';
}

export default function MaterialSignDesk({ variant = 'fullscreen', session, preferDelegation = false, ...props }) {
    // Drop credentials as soon as the modal starts closing, even during its exit animation.
    const present = useIsPresent();
    const key = `${sessionKey(session)}:${variant}:${preferDelegation}`;
    return present ? <MaterialSignSession key={key} {...{ variant, session, preferDelegation }} {...props} /> : null;
}

function MaterialSignSession({ variant, session, preferDelegation, onClose, ...props }) {
    const worker = session?.worker;
    const directAuthorized = Boolean(worker?.can_material_sign);
    const [wantDelegation, setWantDelegation] = useState(() => variant === 'modal' && Boolean(preferDelegation));
    const [delegation, setDelegation] = useState(null);
    const [authError, setAuthError] = useState('');
    const authorized = Boolean(delegation?.token) || (directAuthorized && !wantDelegation);
    const switchSigner = useCallback((delegate, message = '') => {
        setWantDelegation(delegate);
        setDelegation(null);
        setAuthError(message);
    }, []);

    if (!authorized) {
        return <SignerBadgeGate session={session} initialError={authError} onAuthorize={setDelegation} onClose={onClose}
            onUseOperator={directAuthorized ? () => switchSigner(false) : undefined} />;
    }

    // A signer owns the queue, voucher filter, scan drafts and retry operation together.
    return <SignQueue key={delegation ? 'delegated' : 'operator'}
        {...{ variant, session, delegation, switchSigner, onClose }} {...props} />;
}

function SignerBadgeGate({ session, initialError, onAuthorize, onUseOperator, onClose }) {
    const worker = session?.worker;
    const [badgeCode, setBadgeCode] = useState('');
    const [authBusy, setAuthBusy] = useState(false);
    const [authError, setAuthError] = useState(initialError);
    const badgeInput = useRef(null);

    useEffect(() => {
        if (!authBusy) badgeInput.current?.focus({ preventScroll: true });
    }, [authBusy]);

    async function authorizeWithBadge(event) {
        event.preventDefault();
        const code = badgeCode.trim();
        if (!code || authBusy) return;
        prepareScanAudio();
        setBadgeCode('');
        setAuthBusy(true);
        setAuthError('');
        try {
            const send = materialSignWrite(session, '/authorize', { badge_code: code }, null, { includeOperation: false });
            const result = await send();
            if (!badgeInput.current) return;
            if (typeof result?.token !== 'string' || !result.token.trim() || !result.signer?.name) {
                throw new Error('临时签收授权无效，请重新刷签收员工牌。');
            }
            playScanTone('ok');
            onAuthorize(result);
        } catch (error) {
            if (!badgeInput.current) return;
            playScanTone('error');
            setAuthError(errorMessageOf(error));
        } finally {
            if (badgeInput.current) setAuthBusy(false);
        }
    }

    return <div className="st-stack" data-testid="material-sign-auth-gate">
        <p className="mes-muted text-sm">{SIGN_SCOPE_HINT}</p>
        <InlineAlert tone="info" title={`当前工位操作员 ${worker?.name ?? ''} 保持在岗`}>
            不会顶掉当前装配员和工时。请产线物料签收专员或班组长刷本人有效工牌临时开启签收台。
        </InlineAlert>
        {authError && <InlineAlert tone="danger" title="工牌核验未通过">{authError}</InlineAlert>}
        <form className="mes-form" onSubmit={authorizeWithBadge}>
            <Input
                ref={badgeInput}
                label="扫描物料签收员工牌"
                scanner
                type="password"
                autoComplete="off"
                maxLength={128}
                required
                disabled={authBusy}
                value={badgeCode}
                onChange={(event) => setBadgeCode(event.target.value)}
            />
            <div className="mes-button-row">
                <Button type="submit" disabled={authBusy || !badgeCode.trim()}>
                    <KeyRound size={17} />{authBusy ? '正在核验…' : '核验工牌并进入签收'}
                </Button>
                {onUseOperator && <Button variant="secondary" onClick={onUseOperator}>
                    改用当前在岗操作员（{worker.name}）直接签收
                </Button>}
                {onClose && <Button variant="secondary" onClick={onClose}>取消</Button>}
            </div>
        </form>
    </div>;
}

function SignQueue({
    variant,
    session,
    delegation,
    switchSigner,
    intent = 'auto',
    onResetIntent,
    onBadgeScan,
    onRegisterMaterialScan,
    onClose,
    onRefreshSession,
    externalFeedback,
    retry,
    onRetryWrite,
    onDismissRetry,
}) {
    const worker = session?.worker;
    const token = delegation?.token ?? null;
    const [queueData, setQueueData] = useState(() => delegation && ({
        vouchers: delegation.vouchers, recent_signed: delegation.recent_signed,
    }));
    const queueRequest = useRef(null);
    const [loadingQueue, setLoadingQueue] = useState(false);
    const [scanBusy, setScanBusy] = useState(false);
    const [uncertain, setUncertain] = useState(null);
    const sending = useRef(false);
    const [mode, setMode] = useState('quick');
    const [lockedVoucher, setLockedVoucher] = useState(null);
    const [checkedIds, setCheckedIds] = useState([]);
    const [banner, setBanner] = useState(() => delegation && ({
        tone: 'info',
        title: `签收授权已开启（${delegation.signer.name}）`,
        detail: `当前在岗操作员 ${worker.name} 保持不变，请直接扫描物料批次条码或发料单号。`,
    }));
    const [pendingChoice, setPendingChoice] = useState(null);
    const [pendingVerify, setPendingVerify] = useState(null);
    const [verifyQty, setVerifyQty] = useState('');
    const [verifyReason, setVerifyReason] = useState('');
    const [scannerReady, setScannerReady] = useState(false);
    const [masked, setMasked] = useState(false);
    const scanInput = useRef(null);
    const sessionRef = useRef(session);
    const lockedVoucherIdRef = useRef(null);
    lockedVoucherIdRef.current = lockedVoucher?.id ?? null;
    const lastExternalFeedbackIdRef = useRef(null);
    const delegationSeconds = useCountdown(delegation?.expires_at);
    const signerName = delegation?.signer?.name ?? worker?.name;
    const busy = scanBusy || Boolean(uncertain || retry);

    useLayoutEffect(() => {
        sessionRef.current = session;
    }, [session]);
    useLayoutEffect(() => () => {
        sessionRef.current = null;
        queueRequest.current?.abort();
    }, []);

    const focusScan = useCallback(() => {
        if (pendingChoice || pendingVerify) return;
        const active = document.activeElement;
        if (active !== scanInput.current && active?.matches('input, textarea, select, [contenteditable="true"]')) return;
        scanInput.current?.focus({ preventScroll: true });
    }, [pendingChoice, pendingVerify]);

    const loadQueue = useCallback(async (voucherId = lockedVoucherIdRef.current) => {
        const currentSession = sessionRef.current;
        if (!currentSession?.worker) return;
        queueRequest.current?.abort();
        const controller = new AbortController();
        queueRequest.current = controller;
        setLoadingQueue(true);
        try {
            const path = voucherId ? `/queue?voucher_id=${encodeURIComponent(voucherId)}` : '/queue';
            const data = await materialSignRead(currentSession, path, token, controller.signal);
            if (!controller.signal.aborted) setQueueData(data);
        } catch (error) {
            if (controller.signal.aborted) return;
            if (error?.code === 'MATERIAL_SIGN_AUTH_REQUIRED' && token) {
                switchSigner(true, errorMessageOf(error));
            } else {
                setBanner({ tone: 'danger', title: '无法读取待签发料队列', detail: errorMessageOf(error) });
            }
        } finally {
            if (!controller.signal.aborted) setLoadingQueue(false);
        }
    }, [token, switchSigner]);

    useEffect(() => {
        if (!token) loadQueue(null);
    }, [token, loadQueue]);

    useLayoutEffect(() => {
        if (delegation && delegationSeconds === 0) {
            switchSigner(true, '临时签收授权已过期，请重新刷签收员工牌。');
        }
    }, [delegation, delegationSeconds, switchSigner]);

    useEffect(() => {
        if (intent !== 'auto') setMasked(true);
        else setMasked(false);
        if (variant === 'fullscreen') {
            if (scanInput.current) scanInput.current.value = '';
            scanInput.current?.focus({ preventScroll: true });
        }
    }, [intent, variant]);

    useEffect(() => {
        if (!externalFeedback?.message || externalFeedback.feedbackId === lastExternalFeedbackIdRef.current) return;
        lastExternalFeedbackIdRef.current = externalFeedback.feedbackId;
        setBanner(null);
    }, [externalFeedback?.feedbackId, externalFeedback?.message]);

    useEffect(() => {
        if (!busy) focusScan();
    }, [busy, focusScan]);

    const applyScanResult = useCallback((result) => {
        if (result.queue) {
            queueRequest.current?.abort();
            setLoadingQueue(false);
            setQueueData(result.queue);
        }
        setPendingChoice(null);
        setPendingVerify(null);

        if (result.status === 'voucher_selected') {
            setCheckedIds([]);
            setLockedVoucher({ id: result.voucher_id, voucher_no: result.voucher_no, order_no: result.order_no });
            setBanner({
                tone: 'info',
                title: result.message,
                detail: '整单和批量签收按实发数量入账，有短缺请先逐批核量。',
            });
            return;
        }
        if (result.status === 'already_signed') {
            setBanner({
                tone: 'warning',
                title: result.message,
                detail: result.signed ? `工单 ${result.signed.order_no} · 实收 ${formatQty(result.signed.received_qty)} ${result.signed.uom}` : '',
            });
            return;
        }
        if (result.status === 'choose_transfer') {
            setPendingChoice({ code: result.candidates?.[0]?.lot_number ?? '', candidates: result.candidates ?? [] });
            setBanner({ tone: 'info', title: result.message, detail: '请在下方点选对应的发料单与工单记录。' });
            return;
        }
        if (result.status === 'verify_required') {
            setPendingVerify({ code: result.transfer.lot_number, transfer: result.transfer });
            setVerifyQty(String(result.transfer.quantity));
            setVerifyReason('');
            setBanner({ tone: 'info', title: result.message, detail: `${result.transfer.material_code} · 批次 ${result.transfer.lot_number}` });
            return;
        }
        if (result.status === 'signed') {
            const signed = result.signed;
            const skipped = result.batch_result?.skipped ?? [];
            setCheckedIds([]);
            setBanner({
                tone: result.discrepancy || skipped.length ? 'warning' : 'ok',
                title: result.message,
                detail: signed ? `发料单 ${signed.voucher_no} · 工单 ${signed.order_no} · 批次 ${signed.lot_number} · 签收人 ${signed.signer_name}`
                    : skipped.slice(0, 3).map((row) => `${row.lot ?? '批次'} · ${row.reason}`).join('、'),
            });
            if (variant === 'fullscreen') onRefreshSession?.(true);
        }
    }, [variant, onRefreshSession]);

    const sendScan = useCallback(async (operation) => {
        if (sending.current) return;
        const current = () => sessionRef.current && operation.session === sessionKey(sessionRef.current) && operation.token === token;
        if (!current()) {
            setUncertain(null);
            setBanner({ tone: 'warning', title: '工位或签收人已变化，请刷新核对签收结果。' });
            return;
        }
        sending.current = true;
        prepareScanAudio();
        setScanBusy(true);
        try {
            const result = await operation.send();
            if (!current()) return;
            setUncertain(null);
            playScanTone(result.discrepancy || result.batch_result?.skipped?.length || result.status === 'already_signed' ? 'warn' : 'ok');
            applyScanResult(result);
        } catch (error) {
            if (!current()) return;
            playScanTone('error');
            if (isUncertain(error)) {
                setUncertain(operation);
                setBanner(null);
                return;
            }
            setUncertain(null);
            if (error?.code === 'MATERIAL_SIGN_AUTH_REQUIRED' && token) {
                switchSigner(true, errorMessageOf(error));
            } else {
                setBanner({ tone: 'danger', title: operation.batch ? '批量签收未通过' : '扫码签收未通过', detail: errorMessageOf(error) });
                if (operation.batch) loadQueue();
            }
        } finally {
            sending.current = false;
            setScanBusy(false);
        }
    }, [applyScanResult, token, switchSigner, loadQueue]);

    const performMaterialScan = useCallback((code, extra = {}) => {
        const trimmed = String(code ?? '').trim();
        if (!trimmed || busy || !sessionRef.current) return;
        const session = sessionRef.current;
        const send = materialSignWrite(session, '/scan', {
            code: trimmed, mode,
            ...(lockedVoucher ? { voucher_id: lockedVoucher.id } : {}),
            ...extra,
        }, token);
        return sendScan({ send, session: sessionKey(session), token });
    }, [busy, mode, lockedVoucher, sendScan, token]);

    useEffect(() => {
        onRegisterMaterialScan?.(performMaterialScan);
        return () => onRegisterMaterialScan?.(null);
    }, [onRegisterMaterialScan, performMaterialScan]);

    function submitScanForm(event) {
        event.preventDefault();
        if (busy) return;
        const code = scanInput.current?.value.trim() ?? '';
        if (!code) return;
        scanInput.current.value = '';
        if (variant === 'fullscreen' && onBadgeScan) {
            onBadgeScan(code, intent);
            return;
        }
        performMaterialScan(code);
    }

    function submitVerify(event) {
        event.preventDefault();
        if (!pendingVerify || busy) return;
        const transfer = pendingVerify.transfer;
        const qtyValue = Number(verifyQty);
        const issuedValue = Number(transfer.quantity);
        if (qtyValue < issuedValue && !verifyReason.trim()) {
            setBanner({ tone: 'danger', title: '请填写差异原因', detail: '实收数量小于仓发数量时必须说明差异原因。' });
            return;
        }
        performMaterialScan(transfer.lot_number, {
            mode: 'verify',
            transfer_id: transfer.transfer_id,
            quantity: verifyQty,
            ...(qtyValue < issuedValue ? { discrepancy_reason: verifyReason.trim() } : {}),
        });
    }

    function clearVoucherFilter() {
        setCheckedIds([]);
        setLockedVoucher(null);
        loadQueue(null);
        scanInput.current?.focus({ preventScroll: true });
    }

    function selectVoucherFilter(voucher) {
        if (lockedVoucher?.id === voucher.id) {
            clearVoucherFilter();
            return;
        }
        setCheckedIds([]);
        setLockedVoucher({ id: voucher.id, voucher_no: voucher.voucher_no, order_no: voucher.order_no });
        setBanner({
            tone: 'info',
            title: `已筛选发料单 ${voucher.voucher_no}（工单 ${voucher.order_no}）`,
            detail: SIGN_OPTIONS,
        });
        scanInput.current?.focus({ preventScroll: true });
    }

    const vouchers = queueData?.vouchers ?? [];
    const visibleVouchers = lockedVoucher ? vouchers.filter((row) => row.id === lockedVoucher.id) : vouchers;
    const visibleItems = visibleVouchers.flatMap((voucher) => voucher.items ?? []);
    const selected = visibleItems.filter((item) => item.can_sign && checkedIds.includes(item.transfer_id)).map((item) => item.transfer_id);
    const batchDisabled = busy || loadingQueue || Boolean(pendingChoice || pendingVerify);
    const activeVoucher = visibleVouchers.length === 1 ? visibleVouchers[0] : null;

    function signBatch(voucher) {
        if (batchDisabled || (!voucher && !selected.length)) return;
        const payload = voucher ? { voucher_id: voucher.id } : {
            ...(lockedVoucher ? { voucher_id: lockedVoucher.id } : {}),
            transfer_ids: selected,
        };
        const send = materialSignWrite(session, '/batch-sign', payload, token);
        return sendScan({ send, session: sessionKey(session), token, batch: true });
    }

    function wholeVoucherButton(voucher) {
        const available = voucher?.items?.some((item) => item.can_sign);
        const outsideFilter = lockedVoucher && lockedVoucher.id !== voucher?.id;
        const hint = !voucher ? '请先选择一张发料单' : outsideFilter ? '请先切换发料单筛选'
            : !available ? '暂无可签收批次' : `足量签收 ${voucher.voucher_no} 的全部可签批次`;
        return <Button variant="secondary" disabled={batchDisabled || !available || outsideFilter}
            onClick={() => signBatch(voucher)} title={hint}>一键整单签收</Button>;
    }

    const recentSigned = queueData?.recent_signed ?? [];
    const verifyShortage = pendingVerify && verifyQty !== '' && Number(verifyQty) < Number(pendingVerify.transfer.quantity);

    return <div className={`st-sign-desk st-sign-desk--${variant}`}>
        <InlineAlert tone="info">{SIGN_SCOPE_HINT}</InlineAlert>
        <section className="st-scan" aria-label="物料签收扫码区">
            <div className="st-scan-label">
                <span className="st-scanner-icon"><PackageCheck size={26} /></span>
                <div>
                    <label htmlFor={`st-sign-scan-${variant}`}>
                        {intent === 'enter' ? '扫描接班员工牌'
                            : intent === 'leave' ? '扫描当前员工牌离岗'
                                : '扫描物料批次条码或发料单号（ISS-…）'}
                    </label>
                    <button type="button" className="st-beacon" data-ready={scannerReady}
                        onClick={() => scanInput.current?.focus({ preventScroll: true })}>
                        <span />{scannerReady ? '签收扫码枪就绪' : '点击恢复扫码'}
                    </button>
                </div>
            </div>
            <form className="st-scan-form" onSubmit={submitScanForm}>
                <Input
                    id={`st-sign-scan-${variant}`}
                    ref={scanInput}
                    scanner
                    autoComplete="off"
                    autoCapitalize="none"
                    spellCheck={false}
                    maxLength={UNIT_IDENTIFIER_MAX_LENGTH}
                    type={masked ? 'password' : 'text'}
                    placeholder="扫批次条码（一扫即签）或 ISS-发料单号"
                    readOnly={busy}
                    onFocus={() => setScannerReady(true)}
                    onBlur={() => setScannerReady(false)}
                />
                {variant === 'fullscreen' && intent !== 'auto' && (
                    <Button variant="ghost" onClick={onResetIntent}>取消</Button>
                )}
                <Button type="submit" disabled={busy}>{scanBusy ? '处理中…' : '确认'}</Button>
            </form>
        </section>

        <div className="st-sign-toolbar">
            <div className="mes-button-row" role="group" aria-label="签收模式切换">
                <Button
                    variant={mode === 'quick' ? 'primary' : 'secondary'}
                    aria-pressed={mode === 'quick'}
                    onClick={() => { setMode('quick'); setPendingVerify(null); }}
                >
                    <CheckCircle2 size={17} />极速快签（一扫即签）
                </Button>
                <Button
                    variant={mode === 'verify' ? 'primary' : 'secondary'}
                    aria-pressed={mode === 'verify'}
                    onClick={() => setMode('verify')}
                >
                    <SlidersHorizontal size={17} />实收有差异 / 核量签收
                </Button>
            </div>
            <div className="mes-button-row">
                <Badge tone="teal">签收人 · {signerName}</Badge>
                {delegation && delegationSeconds != null && (
                    <Badge tone={delegationSeconds < 60 ? 'warning' : 'info'}>临时授权剩余 {countdownText(delegationSeconds)}</Badge>
                )}
                {variant === 'modal' && worker?.can_material_sign && (
                    <Button variant="secondary" disabled={busy} onClick={() => switchSigner(!delegation)}>
                        {delegation ? `切回本人（${worker.name}）` : '切换他人刷卡签收'}
                    </Button>
                )}
                <Button variant="secondary" disabled={loadingQueue} onClick={() => loadQueue()}>刷新队列</Button>
                {variant === 'modal' && onClose && (
                    <Button variant="primary" onClick={onClose}>完成并退出签收</Button>
                )}
            </div>
        </div>

        {mode === 'verify' && (
            <InlineAlert tone="warning" title="当前处于「核量签收」模式">
                扫描物料批次后将停下来弹出实收数量框，可修改实收数量并填写差异原因。
            </InlineAlert>
        )}

        {lockedVoucher && (
            <div className="st-sign-filter" role="status">
                <span>
                    已锁定发料单 <strong className="mes-numeric">{lockedVoucher.voucher_no}</strong>
                    {lockedVoucher.order_no ? `（工单 ${lockedVoucher.order_no}）` : ''}
                    · {SIGN_OPTIONS}
                </span>
                <Button variant="ghost" onClick={clearVoucherFilter}><FilterX size={16} />清除筛选</Button>
            </div>
        )}

        {uncertain && <InlineAlert tone="warning" title="签收结果待确认" actions={<div className="mes-button-row">
            <Button disabled={scanBusy} onClick={() => sendScan(uncertain)}>重试原请求</Button>
            <Button variant="secondary" disabled={scanBusy} onClick={() => {
                setUncertain(null);
                setPendingVerify(null);
                setPendingChoice(null);
                loadQueue();
            }}>放弃重试并刷新</Button>
        </div>}>暂未收到签收结果。重试会沿用原操作编号。</InlineAlert>}
        {retry && onRetryWrite && (
            <InlineAlert tone="warning" title="操作结果待确认" actions={<div className="mes-button-row">
                <Button disabled={scanBusy} onClick={onRetryWrite}>重试原请求</Button>
                <Button variant="secondary" disabled={scanBusy} onClick={onDismissRetry}>放弃重试并刷新</Button>
            </div>}>重试会沿用原操作编号。</InlineAlert>
        )}

        {externalFeedback?.message && !banner && (
            <div className={`st-sign-banner st-sign-banner--${externalFeedback.status === 'success' ? 'ok' : 'danger'}`} role="status">
                <strong>{externalFeedback.message}</strong>
            </div>
        )}

        {banner && (
            <div className={`st-sign-banner st-sign-banner--${banner.tone}`} role={banner.tone === 'danger' ? 'alert' : 'status'}>
                <div className="st-sign-banner__title">{banner.title}</div>
                {banner.detail && <div className="st-sign-banner__detail">{banner.detail}</div>}
            </div>
        )}

        {pendingChoice && (
            <Card className="st-sign-panel" title="多笔待签发料消歧">
                <div className="st-stack">
                    <p>{pendingChoice.candidates.length} 笔待签发料记录匹配同一批次，请选择本次签收的工单与发料单：</p>
                    <div className="st-stack">
                        {pendingChoice.candidates.map((candidate) => (
                            <Button
                                key={candidate.transfer_id}
                                variant="secondary"
                                disabled={busy}
                                onClick={() => performMaterialScan(candidate.lot_number, { transfer_id: candidate.transfer_id })}
                            >
                                <span className="mes-numeric">
                                    工单 {candidate.order_no} · 发料单 {candidate.voucher_no} · 仓发 {formatQty(candidate.quantity)} {candidate.uom}
                                    <Issuer item={candidate} />
                                </span>
                            </Button>
                        ))}
                    </div>
                    <div>
                        <Button variant="ghost" onClick={() => { setPendingChoice(null); scanInput.current?.focus({ preventScroll: true }); }}>取消</Button>
                    </div>
                </div>
            </Card>
        )}

        {pendingVerify && (
            <Card className="st-sign-panel" title="核量与差异签收确认">
                <form className="mes-form" onSubmit={submitVerify}>
                    <div className="mes-button-row">
                        <strong>{pendingVerify.transfer.material_code} {pendingVerify.transfer.material_name}</strong>
                        <Badge>{pendingVerify.transfer.material_revision ?? '无版本'}</Badge>
                        <Badge tone="teal">批次 {pendingVerify.transfer.lot_number}</Badge>
                    </div>
                    <p className="mes-numeric">
                        发料单 {pendingVerify.transfer.voucher_no} · 工单 {pendingVerify.transfer.order_no} · 仓库实发 {formatQty(pendingVerify.transfer.quantity)} {pendingVerify.transfer.uom}
                    </p>
                    <Issuer item={pendingVerify.transfer} />
                    <Input
                        label="实点签收数量"
                        type="number"
                        required
                        autoFocus
                        min="0"
                        max={pendingVerify.transfer.quantity}
                        step=".0001"
                        value={verifyQty}
                        onChange={(event) => setVerifyQty(event.target.value)}
                    />
                    {verifyShortage && (
                        <>
                            <InlineAlert tone="warning" title="实收短缺差异">
                                <span className="mes-numeric">
                                    仓发 {formatQty(pendingVerify.transfer.quantity)} / 实收 {formatQty(verifyQty)} / 差异 {formatQty(Number(pendingVerify.transfer.quantity) - Number(verifyQty))} {pendingVerify.transfer.uom}
                                </span>
                            </InlineAlert>
                            <Input
                                label="差异原因"
                                required
                                maxLength={1500}
                                value={verifyReason}
                                onChange={(event) => setVerifyReason(event.target.value)}
                            />
                        </>
                    )}
                    <div className="mes-button-row">
                        <Button type="submit" disabled={busy}>{scanBusy ? '正在提交…' : '确认核量签收'}</Button>
                        <Button variant="ghost" onClick={() => { setPendingVerify(null); scanInput.current?.focus({ preventScroll: true }); }}>取消</Button>
                    </div>
                </form>
            </Card>
        )}

        <div className="st-sign-grid">
            <Card title={`待签发料单 (${vouchers.length})`}>
                <div className="st-stack">
                    {lockedVoucher && (
                        <Button variant="ghost" onClick={clearVoucherFilter}>查看全部待签发料单</Button>
                    )}
                    {vouchers.map((voucher) => {
                        const pendingCount = voucher.pending_count ?? voucher.items?.length ?? 0;
                        return (
                            <div key={voucher.id} className="st-stack">
                                <Button
                                    variant={lockedVoucher?.id === voucher.id ? 'primary' : 'secondary'}
                                    className="st-sign-voucher-trigger"
                                    onClick={() => selectVoucherFilter(voucher)}
                                >
                                    <span className="st-sign-voucher-btn">
                                        <span className="st-sign-voucher-btn__head">
                                            <strong
                                                className="st-sign-code font-mono mes-numeric truncate"
                                                title={voucher.voucher_no}
                                            >
                                                {voucher.voucher_no}
                                            </strong>
                                            {voucher.priority === 'urgent' && (
                                                <Badge tone="danger" className="whitespace-nowrap shrink-0">紧急</Badge>
                                            )}
                                        </span>
                                        <span className="st-sign-voucher-btn__meta">
                                            <span className="st-sign-kv min-w-0" title={voucher.order_no ? `工单 ${voucher.order_no}` : undefined}>
                                                <span className="st-sign-kv__label whitespace-nowrap shrink-0">工单</span>{' '}
                                                <span className="st-sign-kv__value font-mono mes-numeric truncate">{voucher.order_no || '—'}</span>
                                            </span>
                                            <span className="st-sign-voucher-count whitespace-nowrap shrink-0 mes-numeric">
                                                待签 {pendingCount} 笔
                                            </span>
                                        </span>
                                    </span>
                                </Button>
                                {wholeVoucherButton(voucher)}
                            </div>
                        );
                    })}
                    {loadingQueue && !queueData && <p role="status">正在读取待签发料队列…</p>}
                    {!loadingQueue && !vouchers.length && <p className="mes-muted">本产线当前没有待签收发料单。</p>}
                </div>
            </Card>

            <Card title={`待签批次明细 (${visibleItems.length})`} actions={<div className="mes-button-row">
                {wholeVoucherButton(activeVoucher)}
                <Button disabled={batchDisabled || !selected.length || selected.length > 500} onClick={() => signBatch(null)}>
                    批量签收（{selected.length}）
                </Button>
            </div>}>
                {visibleItems.length > 0 && <p className="mes-muted">
                    {visibleVouchers.length > 1 && '选定发料单后可整单签收。'}整单和批量签收按实发数量入账，有短缺请先核量。
                    {selected.length > 500 && '每次最多勾选 500 个批次。'}
                </p>}
                {visibleItems.length > 0 ? <ul className="st-materials">
                    {visibleItems.map((item) => {
                        const deliveryStep = item.delivery_step_no ?? item.step_no ?? '—';
                        const isCrossStep = item.issue_step_no != null && item.step_no != null
                            && Number(item.issue_step_no) !== Number(item.step_no);
                        return (
                            <li key={item.transfer_id} className="st-sign-item">
                                <div className="st-sign-item__body">
                                    <div className="st-sign-item__head">
                                        <input type="checkbox" aria-label={`勾选批次 ${item.lot_number}（${item.voucher_no}，记录 ${item.transfer_id}）`}
                                            disabled={!item.can_sign || batchDisabled} checked={selected.includes(item.transfer_id)}
                                            onChange={(event) => {
                                                setCheckedIds(event.target.checked ? [...selected, item.transfer_id] : selected.filter((id) => id !== item.transfer_id));
                                            }} />
                                        <strong className="st-sign-item__title">{item.material_code} {item.material_name}</strong>
                                        {item.is_consumable || item.supply_mode === 'factory_consumable'
                                            ? <Badge tone="neutral" className="whitespace-nowrap shrink-0">一般件 · 免绑码</Badge>
                                            : item.tracking_type === 'serial' && <Badge tone="teal" className="whitespace-nowrap shrink-0">核心件 · 需绑 SN</Badge>}
                                        <Badge tone="neutral" className="whitespace-nowrap shrink-0 mes-numeric">工序 {deliveryStep}</Badge>
                                        {isCrossStep && (
                                            <Badge tone="info" className="whitespace-nowrap shrink-0 mes-numeric">供工序 {item.step_no} 绑码</Badge>
                                        )}
                                    </div>
                                    <div className="st-sign-meta-row">
                                        <span className="st-sign-kv whitespace-nowrap shrink-0">
                                            <span className="st-sign-kv__label">版本</span>{' '}
                                            <span className="st-sign-kv__value">{item.material_revision ?? '无版本'}</span>
                                        </span>
                                        <span className="st-sign-kv min-w-0 max-w-full" title={item.lot_number ? `批次 ${item.lot_number}` : undefined}>
                                            <span className="st-sign-kv__label whitespace-nowrap shrink-0">批次</span>{' '}
                                            <span className="st-sign-kv__value font-mono mes-numeric truncate">{item.lot_number || '—'}</span>
                                        </span>
                                    </div>
                                    <div className="st-sign-meta-row">
                                        <span className="st-sign-kv min-w-0 max-w-full" title={item.voucher_no ? `发料单 ${item.voucher_no}` : undefined}>
                                            <span className="st-sign-kv__label whitespace-nowrap shrink-0">发料单</span>{' '}
                                            <span className="st-sign-kv__value font-mono mes-numeric truncate">{item.voucher_no || '—'}</span>
                                        </span>
                                        <span className="st-sign-kv min-w-0 max-w-full" title={item.order_no ? `工单 ${item.order_no}` : undefined}>
                                            <span className="st-sign-kv__label whitespace-nowrap shrink-0">工单</span>{' '}
                                            <span className="st-sign-kv__value font-mono mes-numeric truncate">{item.order_no || '—'}</span>
                                        </span>
                                        <span className="st-sign-kv whitespace-nowrap shrink-0 mes-numeric">
                                            <span className="st-sign-kv__label">仓发</span>{' '}
                                            <span className="st-sign-kv__value">{formatQty(item.quantity)} {item.uom}</span>
                                        </span>
                                    </div>
                                    <div className="st-sign-meta-row">
                                        <Issuer item={item} />
                                    </div>
                                    {!item.can_sign && (
                                        <small className="st-sign-blocked">
                                            <ShieldAlert size={14} /> {item.blocked_reason}
                                        </small>
                                    )}
                                </div>
                                <div className="st-sign-item__actions">
                                    <Badge tone={item.can_sign ? 'teal' : 'danger'} className="whitespace-nowrap shrink-0 mes-numeric">
                                        {item.can_sign ? `${formatQty(item.quantity)} ${item.uom}` : '不可签'}
                                    </Badge>
                                    {item.can_sign && (
                                        <Button
                                            variant="secondary"
                                            className="whitespace-nowrap shrink-0"
                                            disabled={busy}
                                            onClick={() => {
                                                setPendingChoice(null);
                                                setPendingVerify({ code: item.lot_number, transfer: item });
                                                setVerifyQty(String(item.quantity));
                                                setVerifyReason('');
                                            }}
                                        >
                                            核量
                                        </Button>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ul> : <div className="st-empty">
                    <ScanBarcode size={34} />
                    <h2>{lockedVoucher ? '该发料单暂无待签批次' : '暂无待签物料'}</h2>
                    <p>{lockedVoucher ? '该单发料可能已全部签完，或请先清除发料单筛选。' : '仓库扫码发料或 ERP 自动同步后，点「刷新队列」查看本产线待签批次。'}</p>
                </div>}
            </Card>
        </div>

        {recentSigned.length > 0 && (
            <Card title={`今日已签记录 (${recentSigned.length})`}>
                <ul className="st-materials">
                    {recentSigned.map((row) => (
                        <li key={row.transfer_id} className="st-sign-item">
                            <div className="st-sign-item__body">
                                <div className="st-sign-item__head">
                                    <strong>{row.material_code}</strong>
                                    <span className="st-sign-kv min-w-0 max-w-full" title={row.lot_number ? `批次 ${row.lot_number}` : undefined}>
                                        <span className="st-sign-kv__label whitespace-nowrap shrink-0">批次</span>{' '}
                                        <span className="st-sign-kv__value font-mono mes-numeric truncate">{row.lot_number}</span>
                                    </span>
                                </div>
                                <div className="st-sign-meta-row">
                                    <span className="st-sign-kv min-w-0 max-w-full" title={row.voucher_no ? `发料单 ${row.voucher_no}` : undefined}>
                                        <span className="st-sign-kv__label whitespace-nowrap shrink-0">发料单</span>{' '}
                                        <span className="st-sign-kv__value font-mono mes-numeric truncate">{row.voucher_no}</span>
                                    </span>
                                    <span className="st-sign-kv min-w-0 max-w-full" title={row.order_no ? `工单 ${row.order_no}` : undefined}>
                                        <span className="st-sign-kv__label whitespace-nowrap shrink-0">工单</span>{' '}
                                        <span className="st-sign-kv__value font-mono mes-numeric truncate">{row.order_no}</span>
                                    </span>
                                    <span className="st-sign-kv whitespace-nowrap shrink-0 mes-numeric">
                                        <span className="st-sign-kv__label">实收</span>{' '}
                                        <span className="st-sign-kv__value">{formatQty(row.received_qty)} / 仓发 {formatQty(row.issued_qty)} {row.uom}</span>
                                    </span>
                                </div>
                            </div>
                            <div className="st-sign-item__actions">
                                <Badge tone={row.received_qty < row.issued_qty ? 'warning' : 'ok'} className="whitespace-nowrap shrink-0">
                                    {row.received_qty < row.issued_qty ? '差异已签' : '已签收'}
                                </Badge>
                            </div>
                        </li>
                    ))}
                </ul>
            </Card>
        )}
    </div>;
}
