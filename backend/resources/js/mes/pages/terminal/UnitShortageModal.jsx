import React, { useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { ApprovalFields, StationModal, takeApproval } from './TerminalUI.jsx';
import { remainingToBind } from './MaterialBindChecklist.jsx';

export default function UnitShortageModal({ job, worker, material, shortage, initialKind = 'missing_material', request, busy, close }) {
    const [choice, setKind] = useState(initialKind);
    const remaining = remainingToBind(material);
    const kind = choice === 'deferred_sn' && remaining >= 1 && material.tracking_type === 'serial' ? choice : 'missing_material';
    const deferred = kind === 'deferred_sn';
    const cancelling = Boolean(shortage);
    const title = cancelling ? '撤销放行' : '主管授权欠料放行';

    function submit(event) {
        event.preventDefault();
        if (busy || (!cancelling && remaining <= 0)) return;
        const form = event.currentTarget;
        const fields = form.elements;
        const path = cancelling ? '/shortages/' + shortage.id + '/cancel' : '/shortages/authorize';
        request(path, {
            step_no: job.step, reason: fields.reason.value.trim(),
            ...(!cancelling && {
                material_id: material.id, material_revision: material.revision ?? null,
                kind, qty_short: fields.qty_short.value,
            }),
            ...takeApproval(form),
        }, 'POST', { accept: close, message: cancelling ? '已撤销放行，请核对物料。' : '已授权放行，请在包装前补齐。' });
    }

    return <StationModal open onClose={close} title={title}>
        <strong>{job.serial} · {material.code} {material.name} {material.revision}</strong>
        {cancelling
            ? <InlineAlert tone="warning">放行单 #{shortage.id} · 剩余 {shortage.remaining_qty} · {shortage.reason}。撤销后需重新核对实际用料。</InlineAlert>
            : <InlineAlert tone="warning">尚缺 {remaining}。放行后仍须扫码补齐，未补齐不能包装入库。</InlineAlert>}
        <form className="mes-form" onSubmit={submit}>
            {!cancelling && <div className="st-fields">
                <label className="st-field">放行类型
                    <select name="kind" value={kind} onChange={(event) => setKind(event.target.value)}>
                        <option value="missing_material">欠料</option>
                        {material.tracking_type === 'serial' && <option value="deferred_sn" disabled={remaining < 1}>待补录 SN</option>}
                    </select>
                </label>
                <label className="st-field">放行数量
                    <input key={kind + remaining} name="qty_short" type="number" inputMode={deferred ? 'numeric' : 'decimal'} required
                        min={deferred ? 1 : 0.0001} step={deferred ? 1 : 0.0001} max={remaining} defaultValue={deferred ? Math.floor(remaining) : remaining} />
                </label>
            </div>}
            <label className="st-field">{cancelling ? '撤销原因' : '放行原因'}
                <textarea name="reason" required maxLength={1500} />
            </label>
            <ApprovalFields worker={worker} permission="can_authorize_shortage" />
            <Button type="submit" variant={cancelling ? 'danger' : 'primary'} disabled={busy || (!cancelling && remaining <= 0)}>
                {cancelling ? '确认撤销放行' : '确认授权放行'}
            </Button>
        </form>
    </StationModal>;
}
