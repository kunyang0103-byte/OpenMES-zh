import React, { createContext, useContext, useEffect, useState } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import { api } from '../../lib/api.js';
import { usePolledResource } from '../../lib/realtime.js';
import { fetchDocument, inlineRoot, payload, quick, stationHeaders } from './terminalApi.js';
import { playScanTone } from './scanAudio.js';

export const StationFeedback = createContext(null);

function DialogFeedback({ initialId }) {
    const state = useContext(StationFeedback);
    if (!state?.feedback || state.feedback.feedbackId === initialId || state.feedback.status !== 'error') return null;
    return <InlineAlert tone={state.retry ? 'warning' : 'danger'}
        actions={state.retry && <Button disabled={state.busy} onClick={state.retryWrite}>重试原请求</Button>}>
        {state.feedback.message}
    </InlineAlert>;
}

function DialogBody({ children }) {
    const state = useContext(StationFeedback);
    const [initialId] = useState(() => state?.feedback?.feedbackId);
    return <div className="st-stack"><DialogFeedback initialId={initialId} />{children}</div>;
}

export function StationModal({ children, ...props }) {
    return <AnimatedModal {...props}>{props.open && <DialogBody>{children}</DialogBody>}</AnimatedModal>;
}

function useInlineOptions(path, version) {
    const { session } = useContext(StationFeedback);
    const sessionId = session?.worker?.session_id;
    const resource = usePolledResource(async ({ signal }) => payload(await api(inlineRoot + path, {
        headers: stationHeaders(session), cache: 'no-store', signal,
    })), { enabled: Boolean(path && sessionId), deps: [sessionId, path, version], intervalMs: 0 });
    useEffect(() => { if (resource.error) playScanTone('error'); }, [resource.error]);
    return resource;
}

export function useBadPartOptions(orderId, unitJob, version) {
    const query = new URLSearchParams({ work_order_id: orderId });
    if (unitJob?.unit && unitJob.step) {
        query.set('unit_id', unitJob.unit);
        query.set('step', unitJob.step);
    }
    const options = useInlineOptions(orderId ? '/bad-parts/options?' + query : null, version);
    const installedComponents = (options.data?.installed_components ?? []).filter((row) =>
        Number(row.serial_unit_id) === Number(unitJob?.unit) && Number(row.step_no) === Number(unitJob?.step));
    return { ...options, installedComponents };
}

export function useDefectCodes() {
    const resource = useInlineOptions('/defect-codes');
    const rows = resource.data?.defect_codes ?? resource.data;
    const codes = Array.isArray(rows) ? rows.filter((row) => row.is_active !== false && row.is_active !== 0) : null;
    return { ...resource, codes, ready: Boolean(codes && !resource.loading && !resource.error) };
}

export function DefectCodeField({ resource }) {
    if (resource.loading && !resource.codes) return <p role="status">正在读取缺陷代码…</p>;
    if (resource.error || !resource.codes) return <InlineAlert tone="danger"
        actions={<Button variant="secondary" onClick={resource.refresh}>重新读取</Button>}>
        {resource.error?.message || '无法读取缺陷代码。'}
    </InlineAlert>;
    if (!resource.codes.length) return <p className="mes-muted">暂无启用的缺陷代码。</p>;
    return <label className="st-field">缺陷代码
        <select name="defect_code_id" required defaultValue="">
            <option value="">请选择缺陷代码</option>
            {resource.codes.map((row) => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
        </select>
    </label>;
}

// Older station sessions do not expose the authorization flags. In that case
// the worker may request self-approval, which the server must still verify.
export function ApprovalFields({ worker, permission, forceSecondary = false, allowUsername = false }) {
    const [identity, setIdentity] = useState('badge');
    const [self, setSelf] = useState(false);
    const [method, setMethod] = useState('pin');
    const permitted = worker?.[permission] ?? (worker?.can_supervise || worker?.can_quality);
    if (!forceSecondary && permitted) return <p className="mes-muted">由当前上岗人员授权，系统将核验权限。</p>;
    const optional = !forceSecondary && permitted == null;
    return <fieldset className="st-stack st-subpanel">
        <legend>主管或质量员核验</legend>
        {optional && <label className="st-check"><input type="checkbox" checked={self}
            onChange={(event) => setSelf(event.target.checked)} />本人有主管或质量权限，使用当前工牌授权</label>}
        {(!optional || !self) && <>
            {allowUsername && <label className="st-field">次签身份
                <select name="auth_method" value={identity} onChange={(event) => {
                    setIdentity(event.target.value);
                    setMethod(event.target.value === 'username' ? 'password' : 'pin');
                }}>
                    <option value="badge">刷工牌</option>
                    <option value="username">主管账号或邮箱</option>
                </select>
            </label>}
            {allowUsername && identity === 'username' ? <label className="st-field">主管账号或邮箱
                <input key="username" name="username" required autoComplete="off" maxLength={255} />
            </label> : <label className="st-field">主管或质量员工牌
                <input key="badge" name="badge_code" type="password" required autoComplete="off" maxLength={100}
                    onKeyDown={(event) => {
                        if (event.key !== 'Enter') return;
                        event.preventDefault();
                        event.currentTarget.form.elements.quality_credential.focus();
                    }} />
            </label>}
            <div className="st-fields">
                <label className="st-field">核验方式
                    <select name="quality_method" value={method} onChange={(event) => setMethod(event.target.value)}>
                        <option value="pin">个人 PIN</option><option value="password">个人密码</option>
                    </select>
                </label>
                <label className="st-field">{method === 'pin' ? '车间签名 PIN（4–8 位数字）' : '个人密码'}
                    <input key={identity + method} type="password" name="quality_credential" autoComplete="off" required
                        maxLength={method === 'pin' ? 8 : 512} inputMode={method === 'pin' ? 'numeric' : undefined}
                        pattern={method === 'pin' ? '[0-9]{4,8}' : undefined} />
                </label>
            </div>
        </>}
    </fieldset>;
}

export function takeApproval(form) {
    const { auth_method, username, badge_code, quality_method, quality_credential } = form.elements;
    if (auth_method?.value === 'username' && username) {
        const credentials = { auth_method: 'username', username: username.value.trim(),
            quality_method: quality_method.value, quality_credential: quality_credential.value };
        username.value = '';
        quality_credential.value = '';
        return credentials;
    }
    if (!badge_code) return {};
    const credentials = { badge_code: badge_code.value.trim(), quality_method: quality_method.value, quality_credential: quality_credential.value };
    badge_code.value = '';
    quality_credential.value = '';
    return credentials;
}

export function useCountdown(expiresAt) {
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        if (!expiresAt) return;
        setNow(Date.now());
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [expiresAt]);
    return expiresAt ? Math.max(0, Math.ceil((Date.parse(expiresAt) - now) / 1000)) : null;
}

export function countdownText(seconds) {
    return seconds == null ? '' : String(Math.floor(seconds / 60)).padStart(2, '0') + ':' + String(seconds % 60).padStart(2, '0');
}

export function useObjectUrl(blob) {
    const [current, setCurrent] = useState(null);
    useEffect(() => {
        if (!blob || !URL.createObjectURL) return;
        const url = URL.createObjectURL(blob);
        setCurrent({ blob, url });
        return () => URL.revokeObjectURL(url);
    }, [blob]);
    return blob && current?.blob === blob ? current.url : null;
}

export function useStationDocument(path, sessionId, type) {
    const [result, setResult] = useState(null);
    useEffect(() => {
        if (!path || !sessionId) return;
        const controller = new AbortController();
        fetchDocument(path, sessionId, controller.signal, type)
            .then((data) => { if (!controller.signal.aborted) setResult({ path, sessionId, type, data }); })
            .catch((error) => { if (!controller.signal.aborted) setResult({ path, sessionId, type, error }); });
        return () => controller.abort();
    }, [path, sessionId, type]);
    return result?.path === path && result?.sessionId === sessionId && result?.type === type ? result : null;
}

export function Pulse({ active, danger, children, ...props }) {
    const reduced = useReducedMotion();
    return <motion.div {...props} animate={active && !reduced
        ? { x: [0, -5, 5, -3, 0], backgroundColor: danger ? ['#fee2e2', '#fff'] : ['#fde68a', '#fff'] }
        : { x: 0 }}
    transition={quick}>{children}</motion.div>;
}

export function PhotoPreview({ url, title, close }) {
    return <AnimatedModal open={Boolean(url)} onClose={close} title={title || '照片预览'}>
        {url && <img className="st-photo-full" src={url} alt={title || '作业照片'} />}
    </AnimatedModal>;
}

export function CredentialForm({ challenge, busy, onSign, onReset, children, disabled = false }) {
    const remaining = useCountdown(challenge.expires_at);
    const [method, setMethod] = useState(challenge.methods[0]);
    const [credential, setCredential] = useState('');
    return <form className="mes-form" onSubmit={(event) => {
        event.preventDefault();
        if (remaining === 0 || busy || disabled || !method) return;
        onSign({ quality_challenge: challenge.challenge, quality_method: method, quality_credential: credential });
        setCredential('');
    }}>
        {children}
        <p>核验剩余 <strong className="mes-numeric">{countdownText(remaining)}</strong></p>
        {remaining === 0 && <InlineAlert tone="warning">核验已过期，请重新发起。</InlineAlert>}
        {challenge.methods.length > 1 && <label className="st-field">核验方式
            <select value={method} onChange={(event) => { setMethod(event.target.value); setCredential(''); }}>
                {challenge.methods.map((item) => <option key={item} value={item}>{item === 'pin' ? '个人 PIN' : '个人密码'}</option>)}
            </select>
        </label>}
        <label className="st-field">{method === 'pin' ? '车间签名 PIN（4–8 位数字）' : '个人密码'}
            <input autoFocus type="password" autoComplete="off" inputMode={method === 'pin' ? 'numeric' : undefined}
                required value={credential} maxLength={method === 'pin' ? 8 : 512}
                pattern={method === 'pin' ? '[0-9]{4,8}' : undefined} onChange={(event) => setCredential(event.target.value)} />
        </label>
        <div className="mes-button-row">
            <Button type="submit" disabled={busy || disabled || !method || remaining === 0}>核验并签认</Button>
            <Button variant="secondary" disabled={busy} onClick={onReset}>重新核验</Button>
        </div>
    </form>;
}
