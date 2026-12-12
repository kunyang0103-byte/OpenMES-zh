import React, { useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import { CredentialForm, StationModal } from './TerminalUI.jsx';

export default function MutualSignModal({ busy, close, prepare, sign, worker }) {
    const [badge, setBadge] = useState('');
    const [challenge, setChallenge] = useState(null);
    async function identify(event) {
        event.preventDefault();
        if (busy || !badge.trim()) return;
        const result = await prepare({ role: 'mutual', badge_code: badge.trim() });
        if (result?.methods?.length) setChallenge(result);
    }
    async function verify(credentials) {
        const result = await sign({ role: 'mutual', badge_code: badge.trim(), ...credentials });
        if (result) close();
    }

    return <StationModal open title="第二人互检签认" onClose={close}>
        <div className="st-stack">
            <p className="mes-muted">当前操作员 · {worker?.name}</p>
            {challenge?.signer_name && <strong>互检人 · {challenge.signer_name}</strong>}
            {challenge ? <CredentialForm challenge={challenge} busy={busy} onSign={verify}
                onReset={() => { setChallenge(null); setBadge(''); }} />
                : <form className="mes-form" onSubmit={identify}>
                    <label className="st-field">扫描互检员工牌
                        <input autoFocus required maxLength={100} type="password" autoComplete="off" value={badge}
                            onChange={(event) => setBadge(event.target.value)} />
                    </label>
                    <Button type="submit" disabled={busy || !badge.trim()}>核验工牌</Button>
                </form>}
        </div>
    </StationModal>;
}
