import { useState } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import QualitySignatureDialog from '../../components/QualitySignatureDialog';

function Detach({ binding, unit, station }) {
    const form = useForm({ serial: unit.serial_no || unit.psn, station, code: '', reason: '' });
    return (
        <form className="tr-action" onSubmit={(event) => {
            event.preventDefault();
            form.post(`/preassembly/bindings/${binding.id}/detach`, { preserveScroll: true });
        }}>
            <label className="tr-input">扫描拆下的预装件码<input required maxLength={32} autoComplete="off" value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} /></label>
            <label className="tr-input">拆下原因<input required maxLength={1000} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} /></label>
            <button type="submit" className="tr-button" disabled={form.processing}>登记拆下并转待判</button>
        </form>
    );
}

function Decision({ binding, onSign }) {
    const [reason, setReason] = useState('');
    return (
        <form className="tr-action" onSubmit={(event) => {
            event.preventDefault();
            const path = `/production-containment/stock-preassembly-decide/${binding.id}`;
            onSign({ challengeUrl: `${path}/challenge`, actionUrl: `${path}/sign`, data: { reason } });
        }}>
            <label className="tr-input">检验判定依据<input required maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} /></label>
            <button type="submit" className="tr-button">本人签署隔离与更换</button>
        </form>
    );
}

export default function PreassemblyRework({ canDetach, step, rework }) {
    const { unit, canQuality, preassemblyBindings = [], stationAssignments = {} } = usePage().props;
    const [signature, setSignature] = useState(null);
    const rows = preassemblyBindings.filter((row) => row.step_no === step?.number && (!row.detached_at || row.rework_id === rework?.id));
    if (!rework || rows.length === 0) return null;
    return (
        <section className="tr-panel space-y-2">
            <h3>预装件换件</h3>
            {rows.map((binding) => (
                <div key={binding.id} className="space-y-2 border-t border-om-line pt-2">
                    <p><Link className="text-om-accent" href={`/preassembly?code=${encodeURIComponent(binding.code)}`}>{binding.code}</Link>
                        {' · '}{binding.detached_at ? (binding.recovery?.decision === 'rejected' ? '已判隔离，可领新件更换' : '拆下待判') : '在装'}</p>
                    {binding.detach_reason && <p>{binding.detach_reason}</p>}
                    {binding.recovery?.decision_reason && <p>{binding.recovery.decision_reason}</p>}
                    {canDetach && !binding.detached_at && <Detach binding={binding} unit={unit} station={stationAssignments[step.number]?.actual ?? step.station} />}
                    {canQuality && binding.detached_at && !binding.recovery?.decision && <Decision binding={binding} onSign={setSignature} />}
                </div>
            ))}
            {signature && <QualitySignatureDialog request={signature} title="判定拆下预装件" description="原预装件保留原装配记录并转隔离，主线使用已预留的新件。" onClose={() => setSignature(null)} onSuccess={() => setSignature(null)} />}
        </section>
    );
}
