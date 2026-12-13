import React, { useEffect, useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import { materialKey } from './MaterialBindChecklist.jsx';
import { StationModal } from './TerminalUI.jsx';

export default function QuickBadPartModal({ open, close, job, materials, request, busy }) {
    const [selected, setSelected] = useState('');
    const installed = job?.installed_components ?? [];
    const onlyBinding = installed.length === 1 ? String(installed[0].id) : '';
    useEffect(() => {
        setSelected(open ? onlyBinding : '');
    }, [open, onlyBinding]);
    const dismiss = () => { setSelected(''); close(); };
    return <StationModal open={open} title="快速报坏件" onClose={dismiss}>
        {open && job && <form className="mes-form" onSubmit={async (event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            const material = materials.find((row) => materialKey(row) === form.get('material'));
            const result = await request('/bad-part', {
                defect_reason: form.get('reason').trim(),
                defect_category: form.get('category').trim() || null,
                ...(selected ? { component_binding_id: Number(selected) } : {
                    defective_identifier: form.get('identifier').trim() || null,
                    quantity: form.get('quantity'),
                    ...(material ? { material_id: material.id, material_revision: material.revision ?? null } : {}),
                }),
            });
            if (result) dismiss();
        }}>
            <p className="mes-muted">{job.serial} · {job.step_name}</p>
            <p className="mes-muted">误扫未坏请使用物料清单中的“撤销误绑”，仅实物损坏无法继续使用时登记坏件。</p>
            {installed.length > 0 && <label className="st-field">原装件
                <select value={selected} onChange={(event) => setSelected(event.target.value)}>
                    <option value="">按条码或 BOM 物料登记</option>
                    {installed.map((row) => <option key={row.id} value={row.id}>{row.identifier} · 数量 {row.quantity}</option>)}
                </select>
            </label>}
            {!selected && materials.length > 0 && <label className="st-field">BOM 物料
                <select name="material" required>
                    {materials.map((row) => <option key={materialKey(row)} value={materialKey(row)}>
                        {row.code} {row.revision}
                    </option>)}
                </select>
            </label>}
            {!selected && <label className="st-field">坏件批次 / 序列号<input name="identifier" maxLength={128} autoComplete="off" /></label>}
            <div className="st-fields">
                <label className="st-field">缺陷类别<input name="category" maxLength={64} /></label>
                {!selected && <label className="st-field">数量<input name="quantity" inputMode="decimal" type="number" min="0.0001" step="0.0001" required defaultValue="1" /></label>}
            </div>
            <label className="st-field">缺陷描述<textarea name="reason" required maxLength={1500} /></label>
            <Button type="submit" variant="danger" disabled={busy}>登记坏件</Button>
        </form>}
    </StationModal>;
}
