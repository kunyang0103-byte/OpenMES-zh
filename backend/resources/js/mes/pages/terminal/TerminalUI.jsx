import React, { createContext, useContext, useEffect, useState } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import { fetchDocument, quick } from './terminalApi.js';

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
    return seconds == null ? '' : Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
}

export function useObjectUrl(blob) {
    const [current, setCurrent] = useState(null);
    useEffect(() => {
        if (!blob) return;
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
