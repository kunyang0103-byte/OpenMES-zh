import React, { useEffect, useRef, useState } from 'react';
import { KeyRound, RotateCcw, ShieldCheck, Timer } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api } from '../../lib/api.js';

const lifetime = 120_000;
const methodLabels = { password: '密码', pin: 'PIN' };

export default function SecondaryAuthModal({ open, title, summary, endpoint, payload, onClose, onVerified }) {
    const busy = useRef(false);
    return (
        <AnimatedModal open={open} title={title} onClose={() => { if (!busy.current) onClose(); }}>
            {open && <SignatureForm
                key={endpoint}
                summary={summary}
                endpoint={endpoint}
                payload={payload}
                busy={busy}
                onVerified={onVerified}
            />}
        </AnimatedModal>
    );
}

function SignatureForm({ summary, endpoint, payload, busy, onVerified }) {
    const [attempt, setAttempt] = useState(0);
    const [challenge, setChallenge] = useState(null);
    const [remaining, setRemaining] = useState(0);
    const [method, setMethod] = useState('password');
    const [credential, setCredential] = useState('');
    const [error, setError] = useState('');
    const [credentialError, setCredentialError] = useState('');
    const [preparing, setPreparing] = useState(true);
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        // The server binds the challenge to the signing payload and session.
        api(`${endpoint}/signature`, { method: 'POST', body: payload, signal: controller.signal }).then(({ data }) => {
            if (controller.signal.aborted) return;
            const expires = Date.parse(data.expires_at);
            if (!data.challenge || !Number.isFinite(expires)) throw new Error('签字挑战未返回有效的截止时间。');
            const deadline = Math.min(expires, Date.now() + lifetime);
            const methods = data.methods.filter((choice) => Object.hasOwn(methodLabels, choice));
            setChallenge({ token: data.challenge, deadline, methods });
            setMethod(methods.includes('password') ? 'password' : methods[0]);
            setRemaining(Math.max(0, Math.ceil((deadline - Date.now()) / 1000)));
        }).catch((failure) => {
            if (!controller.signal.aborted) setError(failure.message);
        }).finally(() => {
            if (!controller.signal.aborted) setPreparing(false);
        });
        return () => controller.abort();
    }, [endpoint, payload, attempt]);

    const ticking = remaining > 0;
    useEffect(() => {
        if (!challenge || !ticking) return;
        const timer = setInterval(() => setRemaining(Math.max(0, Math.ceil((challenge.deadline - Date.now()) / 1000))), 250);
        return () => clearInterval(timer);
    }, [challenge, ticking]);

    function renew() {
        setChallenge(null);
        setPreparing(true);
        setError('');
        setCredentialError('');
        setCredential('');
        setAttempt((value) => value + 1);
    }

    async function submit(event) {
        event.preventDefault();
        if (busy.current || !challenge || !credential || !challenge.methods.includes(method)) return;
        if (Date.now() >= challenge.deadline || remaining <= 0) {
            setRemaining(0);
            return;
        }
        busy.current = true;
        setSubmitting(true);
        setError('');
        setCredentialError('');
        try {
            const { data } = await api(endpoint, { method: 'POST', skipSessionExpiry: true, body: {
                ...payload,
                quality_challenge: challenge.token,
                quality_method: method,
                quality_credential: credential,
            } });
            setCredential('');
            onVerified(data);
        } catch (failure) {
            const fields = failure.details?.errors ?? {};
            if (failure.code === 'STALE_SIGNATURE' || fields.quality_challenge) {
                setRemaining(0);
                setError('签字挑战已失效，请重新获取。');
            } else if (failure.status === 401 || (failure.status === 422 && (fields.quality_credential || !Object.keys(fields).length))) {
                setCredential('');
                setCredentialError(fields.quality_credential?.[0] ?? `${methodLabels[method]}核验未通过，请重新输入。`);
            } else {
                setError(failure.message);
            }
        } finally {
            busy.current = false;
            setSubmitting(false);
        }
    }

    return (
        <form className="grid gap-4" onSubmit={submit}>
            <div className="flex items-start gap-2 rounded-lg border border-mes-border bg-mes-canvas p-3">
                <ShieldCheck size={16} className="mt-0.5 shrink-0 text-mes-teal-hover" aria-hidden="true" />
                <div className="min-w-0 flex-1">{summary}</div>
            </div>
            {preparing && <p role="status">正在获取签字挑战…</p>}
            {challenge && <div className="mes-button-row">
                <Badge tone={remaining > 0 ? 'info' : 'danger'} className="mes-numeric">
                    <Timer size={12} aria-hidden="true" />
                    <span role="timer" aria-label="挑战剩余时间">{remaining > 0 ? `剩余 ${remaining} 秒` : '挑战已过期'}</span>
                </Badge>
            </div>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {!preparing && remaining === 0 && <Button variant="secondary" onClick={renew} disabled={submitting}><RotateCcw size={14} aria-hidden="true" />重新获取挑战</Button>}
            {challenge && <fieldset className="grid gap-3" disabled={remaining === 0 || submitting}>
                <legend className="mb-2 text-sm font-medium">核验方式</legend>
                <div className="mes-button-row">
                    {challenge.methods.map((choice) => (
                        <Button key={choice} variant={choice === method ? 'primary' : 'secondary'} aria-pressed={choice === method}
                            onClick={() => { setMethod(choice); setCredential(''); setCredentialError(''); }}>
                            <KeyRound size={14} aria-hidden="true" />{methodLabels[choice]}
                        </Button>
                    ))}
                </div>
                <Input label={`个人${methodLabels[method] ?? '凭据'}`} type="password" maxLength={512}
                    autoComplete={method === 'password' ? 'current-password' : 'off'}
                    inputMode={method === 'pin' ? 'numeric' : undefined}
                    value={credential} error={credentialError} onChange={(event) => { setCredential(event.target.value); setCredentialError(''); }} required />
            </fieldset>}
            <Button type="submit" disabled={preparing || submitting || remaining === 0 || !credential}
                title={preparing || submitting ? '正在处理签署请求，请稍候。' : remaining === 0 ? '请重新获取签字挑战。'
                    : !credential ? '请先输入本人的签字凭据。' : undefined}>
                <ShieldCheck size={15} aria-hidden="true" />确认签署
            </Button>
        </form>
    );
}
