import React, { useEffect, useState } from 'react';
import { ArrowRight, Eye, EyeOff, KeyRound, ScanBarcode } from 'lucide-react';
import { Link, Navigate, useLocation, useNavigate } from 'react-router-dom';
import { Brand } from '../layouts/MesShell.jsx';
import { AnimatedTabs, PageTransition } from '../components/MotionPrimitives.jsx';
import Button from '../components/ui/Button.jsx';
import Input from '../components/ui/Input.jsx';
import InlineAlert from '../components/ui/InlineAlert.jsx';
import { api, MES_API } from '../lib/api.js';
import { appPath } from '../lib/appPath.js';
import { useAuth } from '../lib/auth.jsx';
import { toMesRoute } from '../lib/navigation.js';

const methods = [{ value: 'password', label: '密码登录' }, { value: 'pin', label: 'PIN 登录' }];
const credentials = {
    password: { endpoint: 'login', title: '登录生产工作台', submit: '登录' },
    pin: { endpoint: 'pin', title: '登录生产工作台', submit: '登录' },
    twoFactor: { endpoint: '2fa', title: '两步验证', submit: '验证并登录' },
    changePassword: { endpoint: 'change-password', title: '更改初始密码', submit: '保存新密码' },
};

function PasswordInput({ label, ...props }) {
    const [visible, setVisible] = useState(false);
    const Icon = visible ? EyeOff : Eye;
    const action = `${visible ? '隐藏' : '显示'}${label}`;
    return <Input label={label} maxLength={512} required {...props} type={visible ? 'text' : 'password'} trailing={(
        <Button variant="ghost" className="mes-icon-button" title={action} aria-label={action} onClick={() => setVisible((value) => !value)}>
            <Icon size={18} aria-hidden="true" />
        </Button>
    )} />;
}

export default function LoginPage() {
    const auth = useAuth();
    const location = useLocation();
    const navigate = useNavigate();
    const [method, setMethod] = useState('password');
    const [pinEnabled, setPinEnabled] = useState(false);
    const [adEnabled, setAdEnabled] = useState(false);
    const [username, setUsername] = useState('');
    const [twoFactor, setTwoFactor] = useState(false);
    const [recovery, setRecovery] = useState(false);
    const [pending, setPending] = useState(false);
    const [error, setError] = useState(null);
    const mode = auth.status === 'password-change' ? 'changePassword' : twoFactor ? 'twoFactor' : pinEnabled ? method : 'password';
    const credential = credentials[mode];
    const choosingMethod = mode === 'password' || mode === 'pin';
    const showMethods = choosingMethod && pinEnabled;
    const resume = auth.status === 'authenticated' ? auth.resumePath : null;
    const mesDestination = /^\/mes(?:[/?#]|$)/.test(resume ?? '');
    useEffect(() => {
        if (resume && !mesDestination) window.location.replace(appPath(resume));
    }, [resume, mesDestination]);
    useEffect(() => {
        if (auth.status !== 'guest') return;
        const controller = new AbortController();
        api(`${MES_API}/csrf-token`, { cache: 'no-store', signal: controller.signal }).then((response) => {
            if (controller.signal.aborted) return;
            const data = response?.data ?? response;
            setPinEnabled(data?.pin_enabled === undefined || data.pin_enabled === true);
            setAdEnabled(data?.ad_enabled === true);
        }).catch(() => {
            if (controller.signal.aborted) return;
            setPinEnabled(false);
            setAdEnabled(false);
        });
        return () => controller.abort();
    }, [auth.status]);

    if (auth.status === 'loading') return <p role="status" className="mes-loading">正在读取登录状态…</p>;
    if (auth.status === 'authenticated') {
        if (resume && !mesDestination) return <p role="status" className="mes-loading">正在打开目标页面…</p>;
        return <Navigate to={toMesRoute(mesDestination ? resume : auth.home)} replace />;
    }

    async function submit(event) {
        event.preventDefault();
        const body = Object.fromEntries(new FormData(event.currentTarget));
        if (body.remember) body.remember = true;
        if (choosingMethod && location.state?.from) body.intended = '/mes' + location.state.from;
        setPending(true);
        setError(null);

        try {
            if (mode === 'changePassword' && body.new_password !== body.new_password_confirmation) {
                setError({ details: { errors: { new_password_confirmation: ['两次输入的新密码不一致。'] } } });
                return;
            }
            const response = await api(`${MES_API}/auth/${credential.endpoint}`, { method: 'POST', body });
            const data = response?.data ?? response;

            // Password, PIN and 2FA can regenerate Laravel's session. Refresh
            // the token before the next step so it can submit on the first try.
            await api(`${MES_API}/csrf-token`, { cache: 'no-store' }).catch(() => {});
            if (data?.state === 'two_factor_required') {
                setTwoFactor(true);
                return;
            }
            if (data?.state === 'password_change_required') {
                if (data.session) auth.acceptSession({ ...data.session, force_password_change: true });
                else auth.requirePasswordChange();
                return;
            }

            const session = mode === 'changePassword' ? data : data?.session;
            const result = session ? auth.acceptSession(session) : await auth.refresh();
            if (result?.status === 'guest') setError({ message: '未能建立登录会话，请重试。' });
        } catch (failure) {
            if (failure.details?.force_password_change) auth.requirePasswordChange();
            else if (failure.status === 409 && mode !== 'changePassword') {
                try {
                    const current = await auth.refresh();
                    if (current?.status === 'guest') setError(failure);
                } catch (refreshError) {
                    setError(refreshError);
                }
            } else setError(failure);
        } finally {
            setPending(false);
        }
    }

    async function cancelChange() {
        setPending(true);
        setError(null);
        try {
            await auth.logout();
            navigate('/login', { replace: true, state: null });
            setMethod('password');
            setTwoFactor(false);
            setRecovery(false);
        } catch (failure) {
            setError(failure);
        } finally {
            setPending(false);
        }
    }

    const errors = error?.details?.errors;
    const fieldError = (name) => errors?.[name]?.[0];

    return (
        <div className="mes-login">
            <aside className="mes-login__side">
                <Brand variant="dark" />
                <div className="mes-login__side-content">
                    <div className="mes-login__side-mark">
                        <img src={appPath('/logo_open_mes_mark.png')} alt="" aria-hidden="true" className="mes-login__side-emblem" />
                    </div>
                    <h2>车间生产工作台</h2>
                    <p>查看生产计划、现场作业与质量记录。</p>
                </div>
            </aside>
            <main className="mes-login__body">
                <PageTransition className="mes-login__form-wrap">
                    <div className="mes-login__mobile-brand"><Brand variant="light" /></div>
                    <h1>{credential.title}</h1>
                    {auth.expiredFrom && <p role="status" className="mes-muted">登录已过期，请重新登录后继续操作。</p>}
                    {mode === 'twoFactor' && <p className="mes-muted">输入验证器中的六位验证码，或使用恢复码。</p>}
                    {mode === 'changePassword' && <p className="mes-muted">请设置至少 8 位的新密码，区分大小写。</p>}
                    {showMethods && <AnimatedTabs tabs={methods} label="登录方式" id="mes-login-method" value={method} onChange={(value) => {
                        if (!pending) { setError(null); setMethod(value); }
                    }} />}
                    <form
                        key={mode}
                        className="mes-form"
                        onSubmit={submit}
                        role={showMethods ? 'tabpanel' : undefined}
                        id={showMethods ? `mes-login-method-panel-${mode}` : undefined}
                        aria-labelledby={showMethods ? `mes-login-method-tab-${mode}` : undefined}
                        aria-busy={pending}
                    >
                        {error?.message && <InlineAlert tone="danger">{error.message}</InlineAlert>}
                        {choosingMethod && <Input label={adEnabled && mode === 'password' ? '工号 / 账号' : '账号'} name="username" autoComplete="username" value={username} onChange={(event) => setUsername(event.target.value)} error={fieldError('username')} required />}
                        {mode === 'password' && <>
                            {adEnabled && <p className="mes-muted">支持集团工号与域密码登录，也兼容本地管理员账号。</p>}
                            <PasswordInput label="密码" name="password" autoComplete="current-password" hint="密码区分大小写。" error={fieldError('password')} />
                            <label className="mes-login__remember"><input type="checkbox" name="remember" />记住登录</label>
                        </>}
                        {mode === 'pin' && <Input label="PIN 码" name="pin" type="password" inputMode="numeric" pattern="[0-9]{4,8}" maxLength={8}
                            hint="请输入 4 至 8 位数字。" autoComplete="off" error={fieldError('pin')} required />}
                        {mode === 'twoFactor' && (
                            <Input
                                key={recovery ? 'recovery' : 'verification'}
                                label={recovery ? '恢复码' : '验证码'}
                                name={recovery ? 'recovery_code' : 'code'}
                                inputMode={recovery ? 'text' : 'numeric'}
                                autoComplete="one-time-code"
                                pattern={recovery ? undefined : '[0-9]{6}'}
                                maxLength={recovery ? 255 : 6}
                                error={fieldError(recovery ? 'recovery_code' : 'code')}
                                required
                            />
                        )}
                        {mode === 'changePassword' && <>
                            <PasswordInput label="当前密码" name="current_password" autoComplete="current-password" error={fieldError('current_password')} />
                            <PasswordInput label="新密码" name="new_password" autoComplete="new-password" error={fieldError('new_password')} />
                            <PasswordInput label="确认新密码" name="new_password_confirmation" autoComplete="new-password" error={fieldError('new_password_confirmation')} />
                        </>}
                        <Button type="submit" disabled={pending} className="mes-login__submit">
                            {pending ? '正在提交…' : credential.submit}<ArrowRight size={18} aria-hidden="true" />
                        </Button>
                        {mode === 'twoFactor' && <div className="mes-login__options">
                            <Button variant="ghost" disabled={pending} onClick={() => { setError(null); setTwoFactor(false); setRecovery(false); }}>返回登录</Button>
                            <Button variant="ghost" disabled={pending} onClick={() => { setError(null); setRecovery((value) => !value); }}>
                                <KeyRound size={16} aria-hidden="true" />{recovery ? '使用验证码' : '使用恢复码'}
                            </Button>
                        </div>}
                        {mode === 'changePassword' && <Button variant="ghost" disabled={pending} onClick={cancelChange}>退出登录</Button>}
                    </form>
                    {mode !== 'changePassword' && <Link to="/terminal" className="mes-login__terminal">
                        <span className="mes-login__terminal-icon"><ScanBarcode size={26} aria-hidden="true" /></span>
                        <span><strong>固定工位扫码终端</strong><small>在已绑定工位刷员工卡</small></span>
                        <ArrowRight size={20} aria-hidden="true" />
                    </Link>}
                </PageTransition>
            </main>
        </div>
    );
}
