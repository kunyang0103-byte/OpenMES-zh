import { Head } from '@inertiajs/react';
import { Activity, ArrowRight, BadgeCheck, Barcode, CheckCircle2, CircleAlert, ClipboardList, LogOut, Printer, RefreshCw, ScanLine, UserRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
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

async function request(path, data, sessionId) {
    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    if (data !== undefined) {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-TOKEN'] = document.querySelector('meta[name=csrf-token]')?.content ?? '';
    }
    if (sessionId) headers['X-Station-Session'] = sessionId;
    const response = await fetch(base + path, { method: data === undefined ? 'GET' : 'POST', headers,
        body: data === undefined ? undefined : JSON.stringify(data), cache: 'no-store' });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
        const first = Object.values(payload.errors ?? {})[0];
        throw Object.assign(new Error(first?.[0] || payload.message || '请求未完成，请刷新工位状态后重试。'), { status: response.status });
    }
    return payload;
}

async function send(path, data, sessionId) {
    try {
        return await request(path, data, sessionId);
    } catch (error) {
        if (error.status || path === '/badge') throw error;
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
    const scanInput = useRef(null);
    const busyRef = useRef(false);
    const refreshRef = useRef(false);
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

    async function sync(owned = false) {
        const version = mutationVersion.current;
        const updated = await request('/session');
        if (version !== mutationVersion.current || (busyRef.current && !owned)) return;
        if (sessionRef.current?.worker?.session_id !== updated.worker?.session_id) {
            updateDesk(null);
            setChoice(null);
        }
        sessionRef.current = updated;
        setSession(updated);
        if (!updated.worker) return;
        const selected = deskRef.current?.job?.unit;
        const work = await request('/work' + (selected ? '?unit=' + selected : ''), undefined, updated.worker.session_id);
        if (sessionRef.current.worker?.session_id !== updated.worker.session_id
            || version !== mutationVersion.current || (busyRef.current && !owned)) return;
        updateDesk(work);
        if (work.job?.finish_requested && work.job.next?.kind === 'finish') {
            if (owned) await workRequest('/action', { kind: 'continue', ...context(work.job) });
            else await run(() => workRequest('/action', { kind: 'continue', ...context(work.job) }));
        }
    }

    function focusScanner() {
        requestAnimationFrame(() => scanInput.current?.focus({ preventScroll: true }));
    }

    useEffect(() => {
        if (stationReady) focusScanner();
    }, [stationReady, station?.id, worker?.session_id]);

    useEffect(() => {
        async function refresh() {
            if (busyRef.current || refreshRef.current) return;
            refreshRef.current = true;
            try {
                await sync();
            } catch (error) {
                if (error.status === 401 || error.status === 403 || error.status === 409) {
                    updateDesk(null);
                }
                setNotice({ text: error.message, error: true });
            } finally {
                refreshRef.current = false;
            }
        }
        void refresh();
        const timer = setInterval(refresh, 5000);
        return () => clearInterval(timer);
    }, []);

    async function run(operation, { focus = false } = {}) {
        if (busyRef.current) return null;
        busyRef.current = true;
        mutationVersion.current += 1;
        setBusy(true);
        try {
            return await operation();
        } catch (error) {
            setNotice({ text: error.message || '连接暂时中断，请重试。', error: true });
            if ([401, 403, 409].includes(error.status)) await sync(true).catch(() => {});
            return null;
        } finally {
            busyRef.current = false;
            setBusy(false);
            if (focus) focusScanner();
        }
    }

    async function workRequest(path, data, code) {
        const result = await send(path, { operation: operationId(), ...data }, sessionRef.current?.worker?.session_id);
        if (result.status === 'choose') {
            setChoice({ code, items: result.choices, release: result.release });
        } else if (result.status !== 'quality_challenge') {
            setChoice(null);
        }
        if ('job' in result) updateDesk(result);
        if (result.message) setNotice({ text: result.message, error: false });
        return result;
    }

    async function badgeRequest(code, intent) {
        const current = sessionRef.current;
        const updated = await send('/badge', { code, intent, revision: current.revision });
        if (updated.status === 'choose') {
            setChoice({ badge: true, code, intent: updated.badge_intent });
            return true;
        }
        if (updated.status === 'not_badge') {
            if (!current.worker) setNotice({ text: '未识别到本工位的有效工作证。', error: true });
            return !current.worker;
        }
        if (updated.status === 'debounced') {
            setNotice({ text: '已识别重复读卡。', error: false });
            return true;
        }
        sessionRef.current = updated;
        setSession(updated);
        updateDesk(null);
        setChoice(null);
        setBadgeMode(null);
        setNotice({ text: updated.worker ? '人员身份已确认。' : '已安全离岗。', error: false });
        await sync(true);
        return true;
    }

    async function onScan(event) {
        event.preventDefault();
        const input = event.currentTarget.elements.namedItem('scan');
        const code = input.value;
        input.value = '';
        if (!code || !station) return;
        if (busyRef.current) {
            setNotice({ text: '上一条扫码正在处理，请在状态更新后重新扫描。', error: false });
            return;
        }
        setChoice(null);
        await run(async () => {
            if (await badgeRequest(code, badgeMode || 'auto')) return;
            await workRequest('/scan', { code: code.trim(), ...context(job) }, code.trim());
        }, { focus: true });
    }

    function action(kind, data = {}, focus = true) {
        const target = job?.unit ? context(job) : { order_id: job?.order_id, release: job?.release, preparation: job?.preparation };
        return run(() => workRequest('/action', { kind, ...target, ...data }), { focus });
    }

    function setBadgeIntent(intent) {
        setBadgeMode((current) => current === intent ? null : intent);
        setChoice(null);
        focusScanner();
    }

    const awaitingBadge = !worker || badgeMode;
    const scanLabel = badgeMode === 'leave' ? '扫描本人工作证离岗' : badgeMode === 'enter' ? '扫描接班人员工作证'
        : !worker ? '扫描工作证登录' : job?.finish_requested && job.next?.kind === 'material' ? '扫描物料批次码'
            : job?.next?.kind === 'store' && job.finish_requested ? '扫描成品库位码' : '扫描实物 SN';

    return (
        <main className="terminal-screen">
            <Head title="工位终端" />
            <header className="terminal-top">
                <div className="terminal-shell terminal-top-inner">
                    <div className="terminal-brand">
                        <div className="terminal-brand-icon"><Barcode aria-hidden="true" size={25} /></div>
                        <div>
                            <div className="terminal-caption">OpenMES · 工位终端</div>
                            <h1>{station?.name ?? '工位终端'}{station?.code && <span className="terminal-station-code">{station.code}</span>}</h1>
                        </div>
                    </div>
                    {worker && <div className="terminal-account">
                        <span className="terminal-account-name"><UserRound size={16} aria-hidden="true" />{worker.name}</span>
                        <button type="button" onClick={() => setBadgeIntent('enter')} aria-pressed={badgeMode === 'enter'}>交接</button>
                        <button type="button" onClick={() => setBadgeIntent('leave')} aria-pressed={badgeMode === 'leave'}><LogOut size={16} aria-hidden="true" />离岗</button>
                    </div>}
                </div>
            </header>
            <div className="terminal-shell terminal-main">
                {notice && <div className={'terminal-notice' + (notice.error ? ' is-error' : '')} role={notice.error ? 'alert' : 'status'}>
                    {notice.error ? <CircleAlert size={20} aria-hidden="true" /> : <CheckCircle2 size={20} aria-hidden="true" />}
                    {notice.text}
                </div>}
                {(!session || !station || session.personal_login) ? (
                    <section className="terminal-card terminal-empty">
                        <BadgeCheck size={36} aria-hidden="true" />
                        <h2>{!session ? '正在连接工位' : session.personal_login ? '请结束个人网页会话' : '本终端等待绑定'}</h2>
                        <p>{!session ? '正在读取终端状态。' : session.personal_login ? '结束个人登录后，在本页刷工作证。' : '由管理员在工位终端管理中绑定这台设备。'}</p>
                        <button className="terminal-button secondary" onClick={() => run(() => sync(true))} type="button"><RefreshCw size={17} aria-hidden="true" />刷新状态</button>
                    </section>
                ) : (
                    <div className={'terminal-grid' + (worker ? '' : ' terminal-grid-single')}>
                        <section className="terminal-card terminal-scan">
                            <div className="terminal-line"><span className="terminal-live" />{station.line_name ?? '生产工位'}</div>
                            <ScanLine size={46} strokeWidth={1.5} aria-hidden="true" className="terminal-scanner-icon" />
                            <h2>{scanLabel}</h2>
                            <p>{awaitingBadge ? '将工作证对准扫码器，读码成功后自动进入工位。'
                                : '扫描工牌可直接离岗或交接。键盘输入后按回车。'}</p>
                            <form onSubmit={onScan} className="terminal-scan-form">
                                <label className="terminal-sr-only" htmlFor="terminal-scan">{scanLabel}</label>
                                <input ref={scanInput} id="terminal-scan" name="scan" type="password"
                                    autoComplete="off" autoCapitalize="none" spellCheck={false} maxLength={100} placeholder={awaitingBadge ? '工作证扫码区' : '实物扫码区'} />
                                <button className="terminal-button" type="submit" disabled={busy} aria-label="提交扫码"><ArrowRight size={22} aria-hidden="true" /></button>
                            </form>
                            {badgeMode && <button className="terminal-text-button" type="button" onClick={() => setBadgeIntent(badgeMode)}>取消{badgeMode === 'leave' ? '离岗' : '交接'}</button>}
                            {choice?.badge && <div className="terminal-choices">
                                <strong>此码同时匹配工牌和作业，请确认本次用途</strong>
                                <button className="terminal-button secondary" type="button" disabled={busy}
                                    onClick={() => run(() => badgeRequest(choice.code, choice.intent), { focus: true })}>{choice.intent === 'leave' ? '按工牌离岗' : '按工牌登录或交接'}</button>
                                {worker && <button className="terminal-button secondary" type="button" disabled={busy}
                                    onClick={() => run(() => workRequest('/scan', { code: choice.code.trim(), ...context(job) }, choice.code.trim()), { focus: true })}>按作业扫码</button>}
                            </div>}
                            {choice?.items && <div className="terminal-choices">
                                <strong>选择本次办理的工序</strong>
                                {choice.items.map((item) => <button key={item.step} className="terminal-button secondary" type="button" disabled={busy}
                                    onClick={() => run(() => workRequest('/scan', { code: choice.code, selected_step: item.step,
                                        selected_cycle: item.cycle, selected_release: choice.release }, choice.code), { focus: true })}>{item.name}</button>)}
                            </div>}
                        </section>
                        {worker && !badgeMode && <section className="terminal-card terminal-work" aria-live="polite">
                            <div className="terminal-card-label"><ClipboardList size={18} aria-hidden="true" />当前作业</div>
                            {job ? <>
                                <div className="terminal-job-heading">
                                    <h2>{job.step_name}</h2>
                                    {job.active && <span className="terminal-running"><Activity size={15} aria-hidden="true" />{job.mine ? '本人作业中' : '作业已开工'}</span>}
                                </div>
                                <div className="terminal-job-meta">
                                    <span>工单 <strong>{job.order_no}</strong></span>
                                    {job.product && <span>{job.product}</span>}
                                    {job.serial && <span>SN <strong>{job.serial}</strong></span>}
                                </div>
                                <StationNext key={[job.unit, job.step, job.cycle, job.mode, job.next?.kind, job.next?.key].join(':')} job={job} action={action} busy={busy} />
                                {job.sop && <div className="terminal-sop"><h3>作业指导</h3><div>{job.sop}</div></div>}
                            </> : <div className="terminal-no-job"><h2>等待可执行作业</h2><p>{desk?.waiting ?? '正在核对当前工位的任务。'}</p></div>}
                        </section>}
                    </div>
                )}
            </div>
        </main>
    );
}

function CheckFields({ items }) {
    return items.map(({ key, label }) => <label key={key} className="terminal-check">
        <input name="checks" type="checkbox" value={key} required />{label}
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

function StationNext({ job, action, busy }) {
    const [signature, setSignature] = useState(null);
    const [method, setMethod] = useState('password');
    const next = job.next;
    if (job.waiting) return <p className="terminal-instruction">{job.waiting}</p>;
    if (job.mode === 'preparation') return <div className="terminal-action">
        <p>{job.text}</p><button type="button" className="terminal-button" disabled={busy} onClick={() => action('preparation')}>确认{job.name}</button>
    </div>;
    if (['issue_label', 'launch_process'].includes(job.mode)) {
        const issue = job.mode === 'issue_label';
        return <form className="terminal-action" onSubmit={(event) => action(job.mode, { code: formValues(event).get('label') || null })}>
            <label className="terminal-field"><span>{issue ? '已分配的 SN（可选）' : '已有过程码（可选）'}</span><input name="label" maxLength={100} autoComplete="off" /></label>
            <button className="terminal-button" type="submit" disabled={busy}>{issue ? '登记成品 SN' : '登记过程码'}</button>
        </form>;
    }
    if (job.mode === 'confirm_label') return <div className="terminal-action">
        <p>打印并粘贴 SN 标签后，扫描本台实物标签开工。</p>
        <a className="terminal-button secondary" href={base + '/label/' + job.unit} target="_blank" rel="noreferrer"><Printer size={17} aria-hidden="true" />打印 SN 标签</a>
    </div>;
    if (job.mode === 'start') return <p className="terminal-instruction">扫描本台实物 SN 开工。</p>;
    if (job.mode === 'fqc') {
        if (!job.presented) return <p className="terminal-instruction">扫描本台实物 SN 开始成品检验。</p>;
        if (signature) return <form className="terminal-action" onSubmit={async (event) => {
            const form = event.currentTarget;
            const data = formValues(event);
            const credential = data.get('quality_credential');
            form.reset();
            await action('fqc', { checks: signature.checks, quality_challenge: signature.challenge,
                quality_method: method, quality_credential: credential });
        }}>
            <h3>本人签字核验</h3>
            <label className="terminal-field"><span>核验方式</span>
                <select value={method} onChange={(e) => setMethod(e.target.value)}>{signature.methods.map((entry) => <option value={entry} key={entry}>{entry === 'pin' ? '个人 PIN' : '个人密码'}</option>)}</select>
            </label>
            <label className="terminal-field"><span>{method === 'pin' ? '个人 PIN' : '个人密码'}</span><input name="quality_credential" type="password" required maxLength={512} autoComplete="off" /></label>
            <div className="terminal-actions-row"><button className="terminal-button" type="submit" disabled={busy}>签署放行</button>
                <button className="terminal-button secondary" type="button" onClick={() => setSignature(null)}>返回检查</button></div>
        </form>;
        return <form className="terminal-action" onSubmit={async (event) => {
            const checks = formValues(event).checks;
            const result = await action('fqc_prepare', { checks }, false);
            if (result?.signature) {
                setSignature({ ...result.signature, checks });
                setMethod(result.signature.methods[0]);
            }
        }}>
            <h3>成品检验</h3><CheckFields items={job.checks.map((label) => ({ key: label, label }))} />
            <button className="terminal-button" type="submit" disabled={busy}>发起 FQC 签放行</button>
        </form>;
    }
    if (!next) return null;
    if (next.kind === 'sign') return <div className="terminal-action"><h3>{next.name}</h3><p>责任岗位 {next.role}</p>
        {job.presented ? <button className="terminal-button" type="button" disabled={busy} onClick={() => action('sign')}>本人签认</button>
            : <p>扫描本台实物 SN 后签认。</p>}
    </div>;
    if (!job.mine && !(job.presented && (next.kind === 'ipqc' || next.test?.can_review))) {
        return <p className="terminal-instruction">扫描本台实物 SN 接手。</p>;
    }
    if (next.kind === 'material') return <div className="terminal-action"><h3>{next.name}</h3>
        <ul className="terminal-materials">{next.materials.map((item) => <li key={item.code + ':' + item.revision}><strong>{item.code}</strong>
            {item.revision && <span>{item.revision}</span>}<span>已装 {item.installed} / {item.required}</span></li>)}</ul>
        <form className="terminal-actions-row" onSubmit={(event) => {
            const values = formValues(event);
            return action('material', { code: values.get('material'), quantity: values.get('quantity') });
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
            <h3>{next.name}</h3><CheckFields items={checks} /><TextFields items={records} prefix="record:" />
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
        return <div className="terminal-action"><h3>{next.name}</h3>
            {test?.can_test && !test.task && <button className="terminal-button" type="button" disabled={busy} onClick={() => action('test_open')}>登记测试任务</button>}
            {test?.mine && !test.started && <button className="terminal-button" type="button" disabled={busy} onClick={() => action('test_start')}>登记仪器开测</button>}
            {test?.mine && test.started && <form className="terminal-actions-row" onSubmit={(event) => action('test_match', { run_key: formValues(event).get('run_key') })}>
                <label className="terminal-field"><span>核对仪器运行号</span><input name="run_key" maxLength={120} autoComplete="off" required /></label>
                <button className="terminal-button secondary" type="submit" disabled={busy}>关联已收到报告</button>
            </form>}
            {test?.can_review && test.reports.filter((report) => report.status === 'review' && report.task_id === test.task).map((report) =>
                <form key={report.id} className="terminal-action" onSubmit={(event) => action('test_review', { report: report.id, reason: formValues(event).get('reason') })}>
                    <label className="terminal-field"><span>{report.run_key} · 复核意见</span><input name="reason" maxLength={1500} required /></label>
                    <button className="terminal-button secondary" type="submit" disabled={busy}>记录质量复核</button>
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
    return <p className="terminal-instruction">{job.finish_requested && next.kind === 'finish' ? '正在确认完工记录。' : next.name}</p>;
}
