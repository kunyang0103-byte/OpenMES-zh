import React, { useRef, useState } from 'react';
import { ScanBarcode } from 'lucide-react';
import { Link } from 'react-router-dom';
import { PageTransition, ScanFeedbackBanner } from '../components/MotionPrimitives.jsx';
import Badge from '../components/ui/Badge.jsx';
import Button from '../components/ui/Button.jsx';
import Card from '../components/ui/Card.jsx';
import InlineAlert from '../components/ui/InlineAlert.jsx';
import Input from '../components/ui/Input.jsx';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import { usePolledResource } from '../lib/realtime.js';

const sessionUrl = '/station-terminal/session';

export default function TerminalPage() {
    const { logout } = useAuth();
    const session = usePolledResource(({ signal }) => api(sessionUrl, { signal, cache: 'no-store' }), { intervalMs: 10_000 });
    const [feedback, setFeedback] = useState(null);
    const [sending, setSending] = useState(false);
    const [logoutError, setLogoutError] = useState('');
    const input = useRef(null);
    const scanNumber = useRef(0);
    const { station, worker, revision, personal_login: personalLogin } = session.data ?? {};
    const canScan = station && !personalLogin;

    async function exitPersonalSession() {
        setSending(true);
        setLogoutError('');
        try {
            await logout();
            await session.refresh();
        } catch (error) {
            setLogoutError(error.message);
        } finally {
            setSending(false);
        }
    }

    async function scan(event) {
        event.preventDefault();
        if (!canScan || sending) return;
        const code = input.current.value.trim();
        if (!code) return;
        input.current.value = '';
        const intent = event.nativeEvent.submitter?.value || 'enter';
        const feedbackId = ++scanNumber.current;
        setSending(true);
        try {
            const result = await api('/station-terminal/badge', {
                method: 'POST', body: { code, intent, revision }, stationSession: session.data,
            });
            setFeedback({
                feedbackId, status: 'success', message: result.status === 'left' ? '已离岗。' : `${result.worker?.name ?? '员工'}已上岗。`,
            });
        } catch (error) {
            setFeedback({ feedbackId, status: 'error', message: error.message });
        } finally {
            session.refresh();
            setSending(false);
            input.current?.focus();
        }
    }

    return (
        <main className="mes-terminal">
            <PageTransition className="mes-terminal__body">
                <header className="mes-page-heading mes-page-heading--row">
                    <div><h1>固定工位扫码终端</h1>{station && <p className="mes-numeric">{station.line_name} · {station.code} {station.name}</p>}</div>
                    <Link className="mes-button mes-button--secondary" to="/login">个人登录</Link>
                </header>
                <Card className="mes-terminal__card">
                    <div className="mes-terminal__icon"><ScanBarcode size={46} aria-hidden="true" /></div>
                    {session.error && <InlineAlert tone="danger" title="无法读取工位状态" actions={<Button variant="secondary" onClick={session.refresh}>重试</Button>}>{session.error.message}</InlineAlert>}
                    {session.loading && !session.data && <p role="status">正在读取工位状态…</p>}
                    {!session.loading && !session.error && !station && <InlineAlert tone="warning" title="浏览器未绑定工位">请联系管理员绑定此浏览器。</InlineAlert>}
                    {personalLogin && (
                        <InlineAlert tone="warning" title="当前浏览器已登录个人账号" actions={(
                            <Button variant="secondary" disabled={sending} onClick={exitPersonalSession}>退出个人登录</Button>
                        )}>退出个人登录后即可刷员工卡。</InlineAlert>
                    )}
                    {logoutError && <InlineAlert tone="danger" title="退出失败">{logoutError}</InlineAlert>}
                    {canScan && <form className="mes-form" onSubmit={scan} aria-busy={sending}>
                        {worker && <Badge tone="ok">当前操作员 · {worker.name}</Badge>}
                        <Input ref={input} label="员工卡" scanner type="password" autoFocus autoComplete="off" maxLength={128} placeholder="扫描员工卡" required />
                        <div className="mes-button-row">
                            <Button type="submit" value="enter" disabled={sending}>刷卡上岗</Button>
                            {worker && <Button type="submit" value="leave" variant="secondary" disabled={sending}>刷卡离岗</Button>}
                        </div>
                        <ScanFeedbackBanner {...feedback} />
                    </form>}
                </Card>
            </PageTransition>
        </main>
    );
}
