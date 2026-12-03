import { router, usePage } from '@inertiajs/react';
import { Button, Modal } from '@openmes/ui';
import { useEffect, useState } from 'react';
import { apiCall } from '../lib/http';

function errorText(errors) {
    const first = Object.values(errors ?? {})[0];
    return Array.isArray(first) ? first[0] : first;
}

export default function QualitySignatureDialog({ request, title, description, onClose, onSuccess }) {
    const { auth } = usePage().props;
    const [challenge, setChallenge] = useState(null);
    const [method, setMethod] = useState('password');
    const [methods, setMethods] = useState([]);
    const [error, setError] = useState('');
    const [preparing, setPreparing] = useState(true);
    const [submitting, setSubmitting] = useState(false);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        let active = true;
        async function prepare() {
            setPreparing(true);
            setChallenge(null);
            setError('');
            try {
                const response = await apiCall(request.challengeUrl, 'POST', request.data);
                const data = await response.json();
                if (!active) return;
                if (!response.ok) {
                    setError(errorText(data.errors) || '无法发起核验，请检查登录及签字权限。');
                    return;
                }
                setChallenge(data.challenge);
                setMethod(data.methods[0]);
                setMethods(data.methods);
            } catch {
                if (active) setError('无法发起核验，请重新尝试。');
            } finally {
                if (active) setPreparing(false);
            }
        }
        prepare();
        return () => {
            active = false;
        };
    }, [request, attempt]);

    async function submit(event) {
        event.preventDefault();
        event.stopPropagation();
        if (submitting || !challenge) return;
        const field = event.currentTarget.elements.namedItem('quality_credential');
        const data = {
            ...request.data,
            quality_challenge: challenge,
            quality_method: method,
            quality_credential: field.value,
        };
        field.value = '';
        setSubmitting(true);
        setError('');
        const showErrors = (errors, message) => {
            if (errors?.quality_challenge) setChallenge(null);
            setError(errorText(errors) || message || '提交未完成，请重新尝试。');
        };
        if (request.transport === 'json') {
            try {
                const response = await apiCall(request.actionUrl, 'POST', data);
                const result = await response.json();
                if (response.ok) onSuccess(result);
                else showErrors(result.errors, result.message);
            } catch {
                showErrors({});
            } finally {
                setSubmitting(false);
            }
            return;
        }
        router.post(request.actionUrl, data, {
            preserveScroll: true,
            preserveState: true,
            onSuccess,
            onError: showErrors,
            onFinish: () => setSubmitting(false),
        });
    }

    return (
        <Modal open title={title} subtitle={description} onClose={() => !submitting && onClose()} closeLabel="取消签字">
            <form onSubmit={submit} className="space-y-4" aria-busy={preparing || submitting}>
                <p className="text-sm">签字人 {auth.user.name}（{auth.user.username}）</p>
                {preparing && <p role="status">正在发起本人核验…</p>}
                {challenge && (
                    <>
                        {methods.length > 1 && (
                            <label className="block text-sm">
                                核验方式
                                <select
                                    className="form-input mt-1 w-full"
                                    value={method}
                                    disabled={submitting}
                                    onChange={(event) => setMethod(event.target.value)}
                                >
                                    <option value="pin">个人 PIN</option>
                                    <option value="password">个人密码</option>
                                </select>
                            </label>
                        )}
                        <label className="block text-sm">
                            {method === 'pin' ? '个人 PIN' : '个人密码'}
                            <input
                                key={method}
                                className="form-input mt-1 w-full"
                                name="quality_credential"
                                type="password"
                                inputMode={method === 'pin' ? 'numeric' : undefined}
                                autoComplete="off"
                                maxLength={512}
                                required
                                disabled={submitting}
                            />
                        </label>
                    </>
                )}
                {error && <p role="alert" className="text-sm text-om-blocked">{error}</p>}
                <div className="flex gap-2">
                    {challenge && <Button type="submit" loading={submitting}>确认签字</Button>}
                    {!challenge && !preparing && (
                        <Button type="button" onClick={() => setAttempt(attempt + 1)}>重新发起核验</Button>
                    )}
                    <Button type="button" variant="secondary" disabled={submitting} onClick={onClose}>取消</Button>
                </div>
            </form>
        </Modal>
    );
}
