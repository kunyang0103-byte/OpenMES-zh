import { Head } from '@inertiajs/react';
import { Activity, ArrowRight, BadgeCheck, CheckCircle2, CircleAlert, ClipboardList, LogOut, Printer, RefreshCw, ScanLine, UserRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { apiCall, apiGet } from '../../lib/http';
import { LOGIN_EXPIRED, useVisiblePoll } from '../../lib/useVisiblePoll';
import './station-terminal.css';

const base = '/station-terminal';
const operationId = () => {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const digits = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return [digits.slice(0, 8), digits.slice(8, 12), digits.slice(12, 16), digits.slice(16, 20), digits.slice(20)].join('-');
};
const context = (job) => job?.unit ? { unit: job.unit, step: job.step, cycle: job.cycle, release: job.release } : {};
const jobKey = (job) => [job?.order_id, job?.unit, job?.step, job?.cycle, job?.release, job?.mode, job?.next?.kind].join(':');
const uncertain = (error) => !error.status || error.status >= 500;

function scannerIsNext(job) {
    if (!job || job.waiting) return false;
    if (job.choices || ['confirm_label', 'start'].includes(job.mode)) return true;
    if (job.mode === 'fqc') return !job.presented;

    const next = job.next;
    if (!next) return false;
    if (next.kind === 'sign') return !job.presented;
    if (!job.mine) return !(job.presented && (next.kind === 'ipqc' || next.review_pending));

    return ['material', 'store'].includes(next.kind) || (next.kind === 'finish' && !job.finish_requested);
}

async function request(path, data, sessionId, signal) {
    const headers = sessionId ? { 'X-Station-Session': sessionId } : {};
    const response = data === undefined
        ? await apiGet(base + path, { headers, signal, cache: 'no-store' })
        : await apiCall(base + path, 'POST', data, { headers });
    const payload = await response.json().catch(() => null);
    if (!response.ok) {
        const first = Object.values(payload?.errors ?? {})[0];
        throw Object.assign(new Error(first?.[0] || payload?.message || '请求未完成，请核对工位状态后重试。'), { status: response.status });
    }
    if (!payload) throw new Error('未收到有效的工位回执。');
    return payload;
}

async function send(path, data, sessionId) {
    try {
        return await request(path, data, sessionId);
    } catch (error) {
        if (!uncertain(error) || path === '/badge' || ['fqc_prepare', 'fqc'].includes(data.kind)) throw error;
        return request(path, data, sessionId);
    }
}

export default function StationTerminal() {
    const [session, setSession] = useState(null);
    const [desk, setDesk] = useState(null);
    const [notice, setNotice] = useState(null);
    const [badgeMode, setBadgeMode] = useState(null);
    const [choice, setChoice] = useState(null);
    const [busy, setBusy] = useState(false);
    const [retryWork, setRetryWork] = useState(false);
    const [scanHasInput, setScanHasInput] = useState(false);
    const [scannerFocusRequest, setScannerFocusRequest] = useState(null);
    const scanInput = useRef(null);
    const scanVersion = useRef(0);
    const scanTarget = useRef(null);
    const focusActivity = useRef(0);
    const busyRef = useRef(false);
    const retryRef = useRef(null);
    const mutationVersion = useRef(0);
    const sessionRef = useRef(null);
    const deskRef = useRef(null);
    const job = desk?.job;
    const worker = session?.worker;
    const station = session?.station;
    const stationReady = Boolean(station && !session?.personal_login);

    function updateDesk(value) {
        deskRef.current = value;
        setDesk(value);
    }

    function clearScanner() {
        if (scanInput.current) scanInput.current.value = '';
        scanVersion.current += 1;
        scanTarget.current = null;
        setScanHasInput(false);
    }

    function clearRetry() {
        retryRef.current = null;
        setRetryWork(false);
    }

    async function sync(owned = false, preserveScan = false, signal) {
        const version = mutationVersion.current;
        const updated = await request('/session', undefined, undefined, signal);
        signal?.throwIfAborted();
        if (version !== mutationVersion.current || (busyRef.current && !owned)) return;
        if (sessionRef.current?.worker?.session_id !== updated.worker?.session_id) {
            if (sessionRef.current?.worker) {
                if (!preserveScan) clearScanner();
                setNotice({ text: '工位人员会话已变更，请核对当前身份后重新扫码。', tone: 'info' });
            }
            updateDesk(null);
            setChoice(null);
            setBadgeMode(null);
            clearRetry();
        }
        sessionRef.current = updated;
        setSession(updated);
        if (!updated.worker) return;
        const selected = deskRef.current?.job;
        const focus = new URLSearchParams(selected?.choices ? { unit: selected.unit } : context(selected)).toString();
        let work;
        try {
            work = await request('/work' + (focus ? '?' + focus : ''), undefined, updated.worker.session_id, signal);
        } catch (error) {
            if (signal?.aborted) throw error;
            if (error.status === 401) {
                // Badge session timed out between /session and /work; drop the desk
                // and refresh /session so the terminal returns to the badge gate instead of locking out.
                updateDesk(null);
                const refreshed = await request('/session', undefined, undefined, signal);
                signal?.throwIfAborted();
                if (version !== mutationVersion.current || (busyRef.current && !owned)) return;
                sessionRef.current = refreshed;
                setSession(refreshed);
                setNotice({ text: error.message || '工位刷卡会话已超时，请重新刷卡。', tone: 'info' });
                return;
            }
            throw error;
        }
        signal?.throwIfAborted();
        if (sessionRef.current.worker?.session_id !== updated.worker.session_id
            || version !== mutationVersion.current || (busyRef.current && !owned)) return;
        updateDesk(work);
    }

    function focusScanner() {
        requestAnimationFrame(() => scanInput.current?.focus({ preventScroll: true }));
    }

    useEffect(() => {
        if (stationReady) focusScanner();
    }, [stationReady, station?.id, worker?.session_id]);

    useEffect(() => {
        if (!scannerFocusRequest) return;
        const { source, activity, version } = scannerFocusRequest;
        const active = document.activeElement;
        if (version === mutationVersion.current && activity === focusActivity.current && document.hasFocus()
            && (active === document.body || (active === source && source?.matches('button')))
            && scannerIsNext(deskRef.current?.job)) {
            scanInput.current?.focus({ preventScroll: true });
        }
    }, [scannerFocusRequest]);

    const { expired, expire, cancel } = useVisiblePoll(async (signal) => {
        if (busyRef.current) return;
        try {
            await sync(false, false, signal);
        } catch (error) {
            if (signal.aborted || busyRef.current) return;
            if ([401, 403, 409].includes(error.status)) updateDesk(null);
            if (error.status !== 401 && !retryRef.current) setNotice({ text: error.message, tone: 'error' });
            throw error;
        }
    }, 5000, { immediate: true });

    async function run(operation, { focus = false, focusAfterApply = false } = {}) {
        if (busyRef.current || expired) return null;
        cancel();
        busyRef.current = true;
        mutationVersion.current += 1;
        const focusRequest = focusAfterApply ? { source: document.activeElement, activity: focusActivity.current,
            version: mutationVersion.current } : null;
        setBusy(true);
        setNotice(null);
        try {
            const result = await operation();
            if (focusRequest && ['issued', 'recorded', 'completed', 'material_saved', 'finish_cancelled'].includes(result?.status)
                && scannerIsNext(result.job)) {
                setScannerFocusRequest(focusRequest);
            }
            return result;
        } catch (error) {
            setNotice({ text: error.message || '连接暂时中断，请重试。', tone: 'error' });
            if ([401, 403, 409].includes(error.status)) {
                updateDesk(null);
                try {
                    await sync(true);
                } catch (syncError) {
                    if (syncError.status === 401) expire();
                }
            }
            return null;
        } finally {
            busyRef.current = false;
            setBusy(false);
            if (focus) focusScanner();
        }
    }

    async function submitWork(command) {
        const { path, data, sessionId, code, target, scanned } = command;
        let result;
        try {
            result = await send(path, data, sessionId);
            if (typeof result.status !== 'string') throw new Error('未收到有效的作业回执。');
        } catch (error) {
            if (uncertain(error) && !['fqc_prepare', 'fqc'].includes(data.kind)) {
                retryRef.current = command;
                setRetryWork(true);
                throw new Error('尚未收到作业回执。请重试同一请求以核对结果。');
            }
            clearRetry();
            if (uncertain(error)) {
                await sync(true).catch(() => {});
                throw new Error('签署回执暂时不可用，请核对当前作业状态后再操作。');
            }
            throw error;
        }
        clearRetry();
        if (scanned === scanVersion.current) clearScanner();
        if (result.status === 'choose') {
            setChoice({ code, target, items: result.choices, release: result.release });
        } else if (result.status !== 'quality_challenge') {
            setChoice(null);
        }
        if ('job' in result) updateDesk(result);
        if (result.message) {
            const informational = ['choose', 'duplicate', 'pending', 'quality', 'signer'].includes(result.status);
            setNotice({ text: (result.replayed ? '已核对原请求。' : '') + result.message,
                tone: informational ? 'info' : 'success' });
        }
        return result;
    }

    function workRequest(path, data, { code, target, scanned } = {}) {
        return submitWork({ path, data: { operation: operationId(), ...data }, sessionId: sessionRef.current?.worker?.session_id,
            code, target, scanned });
    }

    async function badgeRequest(code, intent) {
        const current = sessionRef.current;
        let updated;
        try {
            updated = await request('/badge', { code, intent, revision: current.revision });
        } catch (error) {
            if (!uncertain(error)) throw error;
            await sync(true, true).catch(() => {});
            if (sessionRef.current?.revision !== current.revision) {
                setNotice({ text: '工位人员状态已更新，请核对当前身份。', tone: 'info' });
                return 'accepted';
            }
            throw new Error('暂未收到刷卡回执，请核对当前人员身份。');
        }
        if (updated.status === 'choose') {
            setChoice({ badge: true, code, intent: updated.badge_intent, target: context(deskRef.current?.job) });
            setNotice({ text: '请选择本次扫码用途。', tone: 'info' });
            return 'accepted';
        }
        if (updated.status === 'not_badge') {
            if (current.worker && intent === 'auto') return 'work';
            setNotice({ text: '未识别到本工位的有效工作证。', tone: 'error' });
            return 'rejected';
        }
        if (updated.status === 'debounced') {
            setNotice({ text: '已识别重复读卡。', tone: 'info' });
            return 'accepted';
        }
        if (!['entered', 'left'].includes(updated.status)) throw new Error('未收到有效的刷卡回执，请核对当前人员身份。');
        sessionRef.current = updated;
        setSession(updated);
        updateDesk(null);
        setChoice(null);
        setBadgeMode(null);
        setNotice({ text: updated.worker ? `已确认 ${updated.worker.name} 在岗。` : '已离岗。', tone: 'success' });
        await sync(true).catch(() => {
            setNotice({ text: '人员状态已更新，作业信息正在重新连接。', tone: 'info' });
        });
        return 'accepted';
    }

    async function onScan(event) {
        event.preventDefault();
        const input = event.currentTarget.elements.namedItem('scan');
        const code = input.value.trim();
        if (!code || !station) return;
        if (busyRef.current) {
            setNotice({ text: '上一条请求正在处理。这次扫码已保留在输入框。', tone: 'info' });
            return;
        }
        if (retryRef.current || choice) {
            setNotice({ text: '这次扫码已保留。请先处理上一条扫码提示。', tone: 'info' });
            return;
        }
        if (worker && !badgeMode && scanTarget.current !== null && scanTarget.current !== jobKey(deskRef.current?.job)) {
            input.select();
            setNotice({ text: '当前作业已更新。请核对工序后重新扫码。', tone: 'info' });
            return;
        }
        const scanned = scanVersion.current;
        const target = context(job);
        input.select();
        await run(async () => {
            const badge = await badgeRequest(code, badgeMode || 'auto');
            if (badge === 'work') await workRequest('/scan', { code, ...target }, { code, target, scanned });
            if (badge === 'accepted' && scanned === scanVersion.current) clearScanner();
        }, { focus: true });
    }

    function action(kind, data = {}) {
        if (retryRef.current || choice || badgeMode || worker?.session_id !== sessionRef.current?.worker?.session_id) return null;
        const target = job?.unit ? context(job) : { order_id: job?.order_id, release: job?.release, preparation: job?.preparation };
        return run(() => workRequest('/action', { kind, ...target, ...data }), { focusAfterApply: true });
    }

    function retry() {
        const command = retryRef.current;
        if (command) return run(() => submitWork(command), { focus: command.path === '/scan', focusAfterApply: command.path === '/action' });
    }

    function setBadgeIntent(intent) {
        if (busyRef.current || retryRef.current || choice) return;
        setBadgeMode((current) => current === intent ? null : intent);
        focusScanner();
    }

    const awaitingBadge = !worker || badgeMode;
    const scanLabel = badgeMode === 'leave' ? '扫描本人工作证离岗' : badgeMode === 'enter' ? '扫描接班人员工作证'
        : !worker ? '扫描工作证登录' : job?.mine && job.next?.kind === 'material' ? '扫描物料批次码或实物 SN'
            : job?.next?.kind === 'store' && job.finish_requested ? '扫描成品库位码' : '扫描实物 SN';
    const actionLocked = busy || retryWork || Boolean(choice);

    return (
        <main className="terminal-screen" onFocusCapture={() => { focusActivity.current += 1; }}
            onInputCapture={() => { focusActivity.current += 1; }}>
            <Head title="工位终端" />
            {expired && <p role="alert" className="bg-om-blocked-bg p-3 text-om-blocked">{LOGIN_EXPIRED}</p>}
            <header className="terminal-top">
                <div className="terminal-shell terminal-top-inner">
                    <div className="terminal-brand">
                        <div className="terminal-brand-icon"><img src="/logo_open_mes_mark.png" alt="AxisOne Skip" /></div>
                        <div>
                            <div className="terminal-caption">AxisOne Skip · 工位终端</div>
                            <h1>{station?.name ?? '工位终端'}{station?.code && <span className="terminal-station-code">{station.code}</span>}</h1>
                        </div>
                    </div>
                    {worker && <div className="terminal-account">
                        <span className="terminal-account-name"><UserRound size={16} aria-hidden="true" />{worker.name}</span>
                        <button type="button" disabled={actionLocked} onClick={() => setBadgeIntent('enter')} aria-pressed={badgeMode === 'enter'}>交接</button>
                        <button type="button" disabled={actionLocked} onClick={() => setBadgeIntent('leave')} aria-pressed={badgeMode === 'leave'}><LogOut size={16} aria-hidden="true" />离岗</button>
                    </div>}
                </div>
            </header>
            <div className="terminal-shell terminal-main">
                <div className="terminal-feedback">
                    {(busy || notice) && <div className={'terminal-notice is-' + (busy ? 'info' : notice.tone)}
                        role={!busy && notice.tone === 'error' ? 'alert' : 'status'}>
                        {busy ? <Activity size={20} aria-hidden="true" /> : notice.tone === 'error' ? <CircleAlert size={20} aria-hidden="true" /> : notice.tone === 'success' ? <CheckCircle2 size={20} aria-hidden="true" /> : <ClipboardList size={20} aria-hidden="true" />}
                        {busy ? '正在处理…' : notice.text}
                    </div>}
                </div>
                {retryWork && <div className="terminal-actions-row terminal-retry">
                    <button type="button" className="terminal-button secondary" disabled={busy} onClick={retry}>重试同一请求</button>
                </div>}
                {(!session || !station || session.personal_login) ? (
                    <section className="terminal-card terminal-empty">
                        <BadgeCheck size={36} aria-hidden="true" />
                        <h2>{!session ? '正在连接工位' : session.personal_login ? '请结束个人网页会话' : '本终端等待绑定'}</h2>
                        <p>{!session ? '正在读取终端状态。' : session.personal_login ? '结束个人登录后，在本页刷工作证。' : '由管理员在工位终端管理中绑定这台设备。'}</p>
                        <button className="terminal-button secondary" disabled={busy} onClick={() => run(() => sync(true))} type="button"><RefreshCw size={17} aria-hidden="true" />刷新状态</button>
                    </section>
                ) : (
                    <div className={'terminal-grid' + (worker ? '' : ' terminal-grid-single')}>
                        <section className="terminal-card terminal-scan">
                            <div className="terminal-line"><span className="terminal-live" />{station.line_name ?? '生产工位'}</div>
                            <ScanLine size={46} strokeWidth={1.5} aria-hidden="true" className="terminal-scanner-icon" />
                            <h2>{scanLabel}</h2>
                            <p>{awaitingBadge ? '工作证读码成功后自动更新人员状态。' : '键盘输入后按回车。'}</p>
                            <form onSubmit={onScan} className="terminal-scan-form" aria-busy={busy}>
                                <label className="terminal-sr-only" htmlFor="terminal-scan">{scanLabel}</label>
                                <input ref={scanInput} id="terminal-scan" name="scan" type="password"
                                    onChange={(event) => {
                                        scanVersion.current += 1;
                                        scanTarget.current = jobKey(job);
                                        setScanHasInput(Boolean(event.target.value));
                                    }}
                                    autoComplete="off" autoCapitalize="none" spellCheck={false}
                                    maxLength={128} placeholder={awaitingBadge ? '工作证扫码区' : '实物扫码区'} />
                                <button className="terminal-button" type="submit" disabled={actionLocked} aria-label="提交扫码"><ArrowRight size={22} aria-hidden="true" /></button>
                            </form>
                            {scanHasInput && <button className="terminal-text-button" type="button" onClick={() => { clearScanner(); focusScanner(); }}>清空扫码框</button>}
                            {badgeMode && <button className="terminal-text-button" type="button" disabled={actionLocked}
                                onClick={() => setBadgeIntent(badgeMode)}>取消{badgeMode === 'leave' ? '离岗' : '交接'}</button>}
                            {choice?.badge && <div className="terminal-choices">
                                <strong>此码同时匹配工牌和作业，请确认本次用途</strong>
                                <button className="terminal-button secondary" type="button" disabled={busy || retryWork}
                                    onClick={() => run(() => badgeRequest(choice.code, choice.intent), { focus: true })}>{choice.intent === 'leave' ? '按工牌离岗' : '按工牌登录或交接'}</button>
                                {worker && <button className="terminal-button secondary" type="button" disabled={busy || retryWork}
                                    onClick={() => run(() => workRequest('/scan', { code: choice.code, ...choice.target }, choice), { focus: true })}>按作业扫码</button>}
                            </div>}
                            {choice?.items && <div className="terminal-choices">
                                <strong>选择本次办理的工序</strong>
                                {choice.items.map((item) => <button key={item.step} className="terminal-button secondary" type="button" disabled={busy || retryWork}
                                    onClick={() => run(() => workRequest('/scan', { code: choice.code, ...choice.target,
                                        selected_step: item.step, selected_cycle: item.cycle, selected_release: choice.release }, choice), { focus: true })}>{item.name}</button>)}
                            </div>}
                            {choice && <button type="button" className="terminal-text-button" disabled={busy || retryWork}
                                onClick={() => { setChoice(null); setNotice(null); focusScanner(); }}>取消本次选择</button>}
                        </section>
                        {worker && <section className="terminal-card terminal-work" inert={Boolean(badgeMode)}>
                            <div className="terminal-card-label"><ClipboardList size={18} aria-hidden="true" />当前作业</div>
                            {job ? <>
                                <div className="terminal-job-heading">
                                    <h2>{job.choices ? '待选择工序' : job.step_name}</h2>
                                    {job.active && <span className="terminal-running"><Activity size={15} aria-hidden="true" />{job.mine ? '本人作业中' : '作业已开工'}</span>}
                                </div>
                                <div className="terminal-job-meta">
                                    <span>工单 <strong>{job.order_no}</strong></span>
                                    {job.product && <span>{job.product}</span>}
                                    {job.serial && <span>SN <strong>{job.serial}</strong></span>}
                                </div>
                                {job.sop && !job.choices && <div className="terminal-sop"><h3>作业指导</h3><div>{job.sop}</div></div>}
                                <StationNext key={[worker.session_id, job.order_id, job.unit, job.release, job.step, job.cycle, job.preparation, job.mode, job.next?.kind, job.next?.key].join(':')}
                                    job={job} station={station.id} action={action} busy={actionLocked} />
                                {job.finish_requested && <div className="terminal-actions-row">
                                    {job.next?.kind === 'finish' && <button type="button" disabled={actionLocked} className="terminal-button"
                                        onClick={() => action('continue')}>登记完工</button>}
                                    <button type="button" disabled={actionLocked} className="terminal-button secondary" onClick={() => action('cancel_finish')}>撤销待完工</button>
                                </div>}
                            </> : <div className="terminal-no-job"><h2>等待可执行作业</h2><p>{desk?.waiting ?? '正在核对当前工位的任务。'}</p></div>}
                        </section>}
                    </div>
                )}
            </div>
        </main>
    );
}

function CheckFields({ items, checked = [] }) {
    return items.map(({ key, label }) => <label key={key} className="terminal-check">
        <input name="checks" type="checkbox" value={key} defaultChecked={checked.includes(key)} required />{label}
    </label>);
}

function TextFields({ items, prefix }) {
    return items.map(({ key, label }) => <label key={key} className="terminal-field">
        <span>{label}</span><input name={prefix + key} maxLength={250} required autoComplete="off" />
    </label>);
}

function formValues(event) {
    event.preventDefault();
    const data = new FormData(event.currentTarget);
    return {
        checks: data.getAll('checks'),
        records: Object.fromEntries([...data].filter(([key]) => key.startsWith('record:')).map(([key, value]) => [key.slice(7), value])),
        feeders: Object.fromEntries([...data].filter(([key]) => key.startsWith('feeder:')).map(([key, value]) => [key.slice(7), value])),
        get: (key) => data.get(key),
    };
}

function PersonalTestEntry({ job, station }) {
    const [copied, setCopied] = useState(false);
    const query = new URLSearchParams({ unit: job.unit, node: 'm-' + job.step, workstation: station });
    const address = window.location.origin + '/operator/work-order/' + job.order_id + '/traveler?' + query;

    return <>
        <p>在已个人登录的设备打开本台工艺流转卡，在「本工位测试」登记人工实测结果。</p>
        {navigator.clipboard?.writeText ? <button type="button" className="terminal-button secondary" onClick={async () => {
            try {
                await navigator.clipboard.writeText(address);
                setCopied(true);
            } catch {
                setCopied(false);
            }
        }}>{copied ? '已复制本台流转卡地址' : '复制本台流转卡地址'}</button> : null}
        <code className="terminal-step-instruction">{address}</code>
    </>;
}

function StationNext({ job, station, action, busy }) {
    const [signature, setSignature] = useState(null);
    const [method, setMethod] = useState('password');
    const [inspectionChecks, setInspectionChecks] = useState([]);
    const next = job.next;
    if (job.choices) return <p className="terminal-instruction">扫描本台实物 SN 后选择待办工序。</p>;
    if (job.waiting) return <p className="terminal-instruction">{job.waiting}</p>;
    if (job.mode === 'preparation') return <div className="terminal-action">
        <p>{job.text}</p><button type="button" className="terminal-button" disabled={busy} onClick={() => action('preparation')}>确认{job.name}</button>
    </div>;
    if (['issue_label', 'launch_process'].includes(job.mode)) {
        const issue = job.mode === 'issue_label';
        return <form className="terminal-action" onSubmit={(event) => action(job.mode, { code: formValues(event).get('label') || null })}>
            <label className="terminal-field"><span>{issue ? '已分配的 SN（可选）' : '已有过程码（可选）'}</span><input name="label" maxLength={128} autoComplete="off" /></label>
            <button className="terminal-button" type="submit" disabled={busy}>{issue ? '登记成品 SN' : '登记过程码'}</button>
        </form>;
    }
    if (job.mode === 'confirm_label') return <div className="terminal-action">
        <p>{job.can_print ? '打印并粘贴 SN 标签后，扫描本台实物标签开工。' : '扫描已贴在本台实物上的 SN。需要打印时，请先配置带扫码字段的整机标签模板。'}</p>
        {job.can_print && <a className="terminal-button secondary" href={base + '/label/' + job.unit} target="_blank" rel="noreferrer"><Printer size={17} aria-hidden="true" />打印 SN 标签</a>}
    </div>;
    if (job.mode === 'start') return <p className="terminal-instruction">扫描本台实物 SN 开工。</p>;
    if (job.mode === 'fqc') {
        if (!job.presented) return <p className="terminal-instruction">扫描本台实物 SN 开始成品检验。</p>;
        if (signature) return <form className="terminal-action" onSubmit={async (event) => {
            const form = event.currentTarget;
            const data = formValues(event);
            const credential = data.get('quality_credential');
            form.reset();
            await action('fqc', { checks: inspectionChecks, quality_challenge: signature.challenge,
                quality_method: method, quality_credential: credential });
        }}>
            <h3>本人签字核验</h3>
            <label className="terminal-field"><span>核验方式</span>
                <select value={method} onChange={(e) => setMethod(e.target.value)}>{signature.methods.map((entry) => <option value={entry} key={entry}>{entry === 'pin' ? '个人 PIN' : '个人密码'}</option>)}</select>
            </label>
            <label className="terminal-field"><span>{method === 'pin' ? '个人 PIN' : '个人密码'}</span><input name="quality_credential" type="password" required maxLength={512} autoComplete="off" /></label>
            <div className="terminal-actions-row"><button className="terminal-button" type="submit" disabled={busy}>签署放行</button>
                <button className="terminal-button secondary" type="button" disabled={busy} onClick={() => setSignature(null)}>返回检查</button></div>
        </form>;
        return <form className="terminal-action" onSubmit={async (event) => {
            const checks = formValues(event).checks;
            const result = await action('fqc_prepare', { checks });
            if (result?.signature) {
                setInspectionChecks(checks);
                setSignature(result.signature);
                setMethod(result.signature.methods[0]);
            }
        }}>
            <h3>成品检验</h3><CheckFields items={job.checks.map((label) => ({ key: label, label }))} checked={inspectionChecks} />
            <button className="terminal-button" type="submit" disabled={busy}>发起 FQC 签放行</button>
        </form>;
    }
    if (!next) return null;
    if (next.kind === 'sign') return <div className="terminal-action"><h3>{next.name}</h3><p>责任岗位 {next.role}</p>
        {job.presented ? <button className="terminal-button" type="button" disabled={busy} onClick={() => action('sign')}>本人签认</button>
            : <p>扫描本台实物 SN 后签认。</p>}
    </div>;
    if (!job.presented && (next.kind === 'ipqc' || next.review_pending)) {
        return <p className="terminal-instruction">扫描本台实物 SN 后{next.kind === 'ipqc' ? '登记巡检' : '复核测试报告'}。</p>;
    }
    if (!job.mine && !(job.presented && (next.kind === 'ipqc' || next.review_pending))) {
        return <p className="terminal-instruction">扫描本台实物 SN 接手。</p>;
    }
    if (next.kind === 'material') return <div className="terminal-action"><h3>{next.name}</h3>
        {job.finish_requested && <p>请补扫实际已安装物料的批次。剩余要求满足后系统会登记完工。</p>}
        <ul className="terminal-materials">{next.materials.map((item) => <li key={item.code + ':' + item.revision}><strong>{item.code}</strong>
            {item.revision && <span>{item.revision}</span>}<span>已装 {item.installed} / {item.required}</span></li>)}</ul>
        <form className="terminal-actions-row" onSubmit={async (event) => {
            const form = event.currentTarget;
            const values = formValues(event);
            const code = values.get('material');
            const quantity = values.get('quantity');
            const result = await action('material', { code, quantity });
            if (result && form.elements.material?.value === code && form.elements.quantity?.value === quantity) form.reset();
        }}>
            <label className="terminal-field"><span>批次码</span><input name="material" maxLength={100} required autoComplete="off" /></label>
            <label className="terminal-field compact"><span>数量</span><input name="quantity" type="number" min="0.001" step="0.001" required defaultValue="1" /></label>
            <button className="terminal-button" type="submit" disabled={busy}>绑定</button>
        </form>
    </div>;
    if (['manual', 'legacy_manual'].includes(next.kind)) {
        const configured = next.kind === 'manual';
        const checks = configured ? next.fields.filter((entry) => entry.kind !== 'record_field').map((entry) => ({
            key: entry.id, label: entry.parameters?.label || entry.name,
        })) : (next.checks ?? []).map((label) => ({ key: label, label }));
        const records = configured ? next.fields.filter((entry) => entry.kind === 'record_field').map((entry) => ({
            key: entry.id, label: entry.parameters?.label || entry.name,
        })) : next.fields;
        return <form className="terminal-action" onSubmit={(event) => {
            const values = formValues(event);
            return action(next.kind, { checks: values.checks, records: values.records });
        }}>
            <h3>{next.name}</h3>
            {configured && next.fields.filter((entry) => entry.kind === 'instruction').map((entry) => (
                <p key={entry.id} className="terminal-step-instruction">{entry.parameters?.text}</p>
            ))}
            <CheckFields items={checks} /><TextFields items={records} prefix="record:" />
            <button className="terminal-button" type="submit" disabled={busy}>保存作业记录</button>
        </form>;
    }
    if (['legacy_feeders', 'stock_feeders'].includes(next.kind)) {
        const stock = next.kind === 'stock_feeders';
        const fields = next.feeders.flatMap((item) => Array.from({ length: stock ? item.quantity : 1 }, (_, index) => ({
            key: stock ? item.key + ':' + index : item.key, label: item.label + (stock && item.quantity > 1 ? ' ' + (index + 1) : ''),
        })));
        return <form className="terminal-action" onSubmit={(event) => {
            const { feeders } = formValues(event);
            if (!stock) return action(next.kind, { feeders });
            const grouped = Object.fromEntries(next.feeders.map((item) => [item.key, Array.from({ length: item.quantity }, (_, index) => feeders[item.key + ':' + index])]));
            return action(next.kind, { stock_feeders: grouped });
        }}><h3>{next.name}</h3><TextFields items={fields} prefix="feeder:" />
            <button className="terminal-button" type="submit" disabled={busy}>确认预装件</button></form>;
    }
    if (next.kind === 'timed') return <div className="terminal-action"><h3>{next.name}</h3>
        <button className="terminal-button" type="button" disabled={busy} onClick={() => action('timed')}>开始当前作业</button></div>;
    if (next.kind === 'test') {
        const test = next.test;
        const canRun = job.mine && test?.can_test;
        const reviews = next.review_pending && job.presented
            ? test.reports.filter((report) => report.status === 'review' && report.task_id === test.task) : [];
        return <div className="terminal-action"><h3>{next.name}</h3>
            {!reviews.length && (!canRun || (test.task && !test.mine)) && <p>{test?.task ? '等待测试员提交本台的合格报告。' : '等待有资质的测试员为本台登记测试任务。'}</p>}
            {!reviews.length && canRun && !test.task && <button className="terminal-button" type="button" disabled={busy} onClick={() => action('test_open')}>登记测试任务</button>}
            {!reviews.length && canRun && test.mine && !test.started && <>
                <p>在仪器开始本台测试后，登记开测。</p>
                <button className="terminal-button" type="button" disabled={busy} onClick={() => action('test_start')}>登记仪器开测</button>
            </>}
            {!reviews.length && canRun && test.mine && test.started && next.mode === 'manual' && <PersonalTestEntry job={job} station={station} />}
            {!reviews.length && canRun && test.mine && test.started && next.mode !== 'manual' && <form className="terminal-action" onSubmit={async (event) => {
                const form = event.currentTarget;
                const run_key = formValues(event).get('run_key');
                const result = await action('test_match', { run_key });
                if (result && form.elements.run_key?.value === run_key) form.reset();
            }}>
                <p>设备报告会按任务自动关联。已有报告待核对时，请以仪器和报告原件上的运行号关联。</p>
                <label className="terminal-field"><span>核对仪器运行号</span><input name="run_key" maxLength={120} autoComplete="off" required /></label>
                <button className="terminal-button secondary" type="submit" disabled={busy}>关联已收到报告</button>
            </form>}
            {reviews.map((report) =>
                <form key={report.id} className="terminal-action" onSubmit={(event) => action('test_review', { report: report.id, reason: formValues(event).get('reason') })}>
                    {report.reason && <p>{report.reason}</p>}
                    {report.comparison?.measurements.filter((reading) => reading.pass === false).map((reading) => (
                        <p key={reading.id}>{reading.id} · {String(reading.value)} {reading.unit} · 超出工艺限值</p>
                    ))}
                    <label className="terminal-field"><span>{report.run_key} · 复核意见</span><input name="reason" maxLength={1500} required /></label>
                    <button className="terminal-button secondary" type="submit" disabled={busy}>确认不合格并要求复测</button>
                </form>)}
        </div>;
    }
    if (next.kind === 'ipqc') return <form className="terminal-action" onSubmit={(event) => {
        const values = formValues(event);
        action('ipqc', { passed: values.get('passed') === 'yes', reason: values.get('reason') });
    }}>
        <h3>{next.name}</h3>
        <label className="terminal-field"><span>巡检结果</span><select name="passed" defaultValue="" required><option value="">选择结果</option><option value="yes">合格</option><option value="no">不合格</option></select></label>
        <label className="terminal-field"><span>巡检记录</span><input name="reason" maxLength={1500} required /></label>
        <button className="terminal-button" type="submit" disabled={busy}>登记巡检</button>
    </form>;
    return <p className="terminal-instruction">{job.finish_requested && next.kind === 'finish' ? '本工序已具备完工条件，请确认登记。' : next.name}</p>;
}
