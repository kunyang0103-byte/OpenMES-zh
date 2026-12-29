import React, { useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { MES_API } from '../../lib/api.js';
import SecondaryAuthModal from './SecondaryAuthModal.jsx';

const decisions = { recover: '回收复用', quarantine: '隔离处置' };

export function PreassemblyAction({ row, userId, disabled, onOpen }) {
    if (row.decision || row.decided_at) return '已完成签核';
    if (!row.removed_at) return '请先登记拆件';
    if (!row.identifier || !(row.unit_id ?? row.serial_unit_id)) return '缺少件码或整机信息，请刷新后核对';
    if (userId != null && String(row.removed_by) === String(userId)) return '请由拆件人以外的质量人员签核';
    return <Button disabled={disabled} onClick={onOpen}>预装件处置签核</Button>;
}

export default function PreassemblyDisposition({ row, onClose, onDone }) {
    const [payload, setPayload] = useState(null);
    const [error, setError] = useState('');
    const subject = [row.order_no, row.serial_no ?? row.psn, row.identifier].filter(Boolean).join(' · ');

    function prepare(event) {
        event.preventDefault();
        if (payload) return;
        const form = new FormData(event.currentTarget);
        const code = form.get('code').trim().toUpperCase();
        const decision = form.get('decision');
        const reason = form.get('reason').trim();
        if (code !== row.identifier.toUpperCase()) return setError('扫描的预装件与拆下记录不符，请核对件码。');
        if (!Object.hasOwn(decisions, decision) || !reason) return setError('请选择处置方式并填写处置原因。');
        setError('');
        setPayload({ unit_id: row.unit_id ?? row.serial_unit_id, code, decision, reason });
    }

    return <>
        <AnimatedModal open title="拆下预装件处置" onClose={() => { if (!payload) onClose(); }}>
            <form className="grid gap-3" onSubmit={prepare}>
                <strong className="mes-numeric">{subject}</strong>
                <p>请由拆件人以外的质量人员核对实物并签字，完成后方可换件。</p>
                <Input scanner name="code" label="扫描预装件码" required maxLength={32} autoComplete="off" />
                <Select name="decision" label="处置方式" required defaultValue="">
                    <option value="">请选择处置方式</option>
                    {Object.entries(decisions).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                </Select>
                <Input name="reason" label="处置原因" required maxLength={1000} />
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <Button type="submit" disabled={Boolean(payload)}>进入签署</Button>
            </form>
        </AnimatedModal>
        <SecondaryAuthModal open={Boolean(payload)} title="预装件质量签核"
            endpoint={`${MES_API}/preassembly/bindings/${row.preassembly_binding_id}/disposition`}
            payload={payload} onClose={() => setPayload(null)} onVerified={onDone}
            summary={payload && <div className="grid gap-1">
                <strong>{subject}</strong>
                <p>处置方式 · {decisions[payload.decision]}</p>
                <p>处置原因 · {payload.reason}</p>
            </div>} />
    </>;
}
