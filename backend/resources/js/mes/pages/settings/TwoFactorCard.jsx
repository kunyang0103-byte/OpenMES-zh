import React, { useRef, useState } from 'react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import QrCodeSvg from '../../components/ui/QrCodeSvg.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { ResourceError, useSettingsResource, validationMessage } from './CapabilitiesSettings.jsx';

const endpoint = `${MES_API}/settings/two-factor`;
const postEndpoints = {
    setup: `${endpoint}/setup`,
    confirm: `${endpoint}/confirm`,
    'recovery-codes': `${endpoint}/recovery-codes`,
};

export default function TwoFactorCard() {
    const { user } = useAuth();
    if (!user || user.account_type === 'workstation') return null;
    return <PersonalTwoFactor key={`${user.tenant_id}:${user.id}`} />;
}

function RecoveryCodes({ codes, onDismiss }) {
    const [copied, setCopied] = useState(null);

    async function copy() {
        try {
            await navigator.clipboard.writeText(codes.join('\n'));
            setCopied(true);
        } catch {
            setCopied(false);
        }
    }

    return <div className="grid gap-3 rounded-md border border-amber-300 bg-amber-50 p-4 text-slate-900">
        <strong>请妥善保存以下恢复码</strong>
        <p>每个恢复码只能使用一次。离开此页后将无法再次查看完整恢复码。</p>
        <ul className="grid grid-cols-2 gap-2 font-mono select-all">
            {codes.map((code) => <li key={code}>{code}</li>)}
        </ul>
        <div className="mes-button-row">
            <Button variant="secondary" onClick={copy}>复制全部恢复码</Button>
            <Button variant="ghost" onClick={onDismiss}>已保存，隐藏恢复码</Button>
        </div>
        {copied !== null && <InlineAlert tone={copied ? 'ok' : 'warning'}>
            {copied ? '已复制全部恢复码。' : '无法访问剪贴板，请手动复制并保存恢复码。'}
        </InlineAlert>}
    </div>;
}

function PersonalTwoFactor() {
    const resource = useSettingsResource('two-factor');
    const [updated, setUpdated] = useState(null);
    const [setup, setSetup] = useState(null);
    const [codes, setCodes] = useState([]);
    const [busy, setBusy] = useState(false);
    const [confirmDisable, setConfirmDisable] = useState(false);
    const [disableError, setDisableError] = useState('');
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const disableForm = useRef(null);
    const status = updated?.previous === resource.data ? updated?.status : resource.data?.data;

    async function submit(action, form) {
        if (busy) return;
        const disabling = action === 'disable';
        const body = form ? Object.fromEntries(new FormData(form)) : undefined;
        setBusy(true);
        setError('');
        setDisableError('');
        setNotice('');
        try {
            const { data } = disabling
                ? await api(endpoint, { method: 'DELETE', body })
                : await api(postEndpoints[action], { method: 'POST', body });
            if (action === 'setup') {
                setSetup(data);
                return;
            }
            form.reset();
            setConfirmDisable(false);
            setSetup(null);
            setCodes(data.recovery_codes ?? []);
            setUpdated({ previous: resource.data, status: {
                enabled: !disabling, confirmed_at: disabling ? null : data.confirmed_at ?? status.confirmed_at,
                recovery_codes_remaining: data.recovery_codes_remaining ?? data.recovery_codes.length, pending_setup: false,
            } });
            setNotice(disabling ? '双因素认证已停用。' : action === 'confirm' ? '双因素认证已启用。' : '已生成新恢复码，原恢复码已失效。');
        } catch (failure) {
            if (disabling) {
                setConfirmDisable(false);
                form.reset();
                setDisableError(validationMessage(failure));
                return;
            }
            setError(validationMessage(failure));
            if (action === 'confirm' && failure.status === 422 && !failure.details?.errors?.code) {
                setSetup(null);
                resource.refresh();
            }
        } finally {
            setBusy(false);
        }
    }

    return <Card title="双因素认证（2FA）" className="max-w-xl">
        <div className="grid gap-3">
            <ResourceError resource={resource} />
            {!status && resource.loading && <p className="mes-muted">正在读取认证状态…</p>}
            {error && !confirmDisable && <InlineAlert tone="danger">{error}</InlineAlert>}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            {status && !status.enabled && <>
                <p className="mes-muted">尚未启用。开启后，登录时还需输入身份验证器中的动态验证码或一次性恢复码。</p>
                {!setup ? <Button className="w-fit" disabled={busy} onClick={() => submit('setup')}>
                    {status.pending_setup ? '继续绑定双因素认证' : '开启双因素认证'}
                </Button> : <form className="grid gap-3" onSubmit={(event) => {
                    event.preventDefault();
                    submit('confirm', event.currentTarget);
                }}>
                    <p>使用身份验证器扫描二维码，或手动输入下方密钥。</p>
                    <QrCodeSvg value={setup.otpauth_url} label="双因素认证绑定二维码" />
                    <p>手动密钥 <code className="break-all select-all">{setup.secret}</code></p>
                    <Input name="code" label="6 位动态验证码" inputMode="numeric" autoComplete="one-time-code"
                        pattern="[0-9]{6}" title="请输入 6 位数字验证码" maxLength={6} required disabled={busy} />
                    <div className="mes-button-row">
                        <Button type="submit" disabled={busy}>确认启用</Button>
                        <Button variant="secondary" disabled={busy} onClick={() => { setSetup(null); setError(''); }}>稍后绑定</Button>
                    </div>
                </form>}
            </>}
            {status?.enabled && <>
                <div className="flex flex-wrap items-center gap-2">
                    <Badge tone="ok">已启用</Badge>
                    <span>剩余可用恢复码 {status.recovery_codes_remaining} 个</span>
                </div>
                {codes.length > 0 && <RecoveryCodes key={codes[0]} codes={codes} onDismiss={() => setCodes([])} />}
                <form className="grid gap-3 border-t border-slate-200 pt-3" onSubmit={(event) => {
                    event.preventDefault();
                    submit('recovery-codes', event.currentTarget);
                }}>
                    <p className="mes-muted">重新生成后，原有恢复码将立即失效。</p>
                    <Input label="当前密码（重新生成恢复码）" name="current_password" type="password"
                        autoComplete="current-password" required maxLength={512} disabled={busy} />
                    <Button className="w-fit" type="submit" variant="secondary" disabled={busy}>重新生成恢复码</Button>
                </form>
                <form ref={disableForm} className="grid gap-3 border-t border-slate-200 pt-3" onSubmit={(event) => {
                    event.preventDefault();
                    setError('');
                    setDisableError('');
                    setConfirmDisable(true);
                }}>
                    <Input label="当前密码（停用双因素认证）" name="current_password" type="password" error={disableError}
                        onChange={() => setDisableError('')}
                        autoComplete="current-password" required maxLength={512} disabled={busy} />
                    <Button className="w-fit" type="submit" variant="danger" disabled={busy}>停用双因素认证</Button>
                </form>
                <ConfirmDialog open={confirmDisable} title="停用双因素认证" confirmLabel="确认停用" destructive busy={busy}
                    onConfirm={() => submit('disable', disableForm.current)}
                    onCancel={() => { setConfirmDisable(false); setError(''); disableForm.current?.reset(); }}>
                    <p>停用后，登录将不再需要动态验证码，所有恢复码也会失效。确认停用吗？</p>
                    {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                </ConfirmDialog>
            </>}
        </div>
    </Card>;
}
