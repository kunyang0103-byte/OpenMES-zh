import React, { useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import { materialKey } from './MaterialBindChecklist.jsx';
import { StationModal } from './TerminalUI.jsx';

export default function QuickBadPartModal({ open, close, job, materials, request, busy }) {
    const [selected, setSelected] = useState('');
    const installed = job?.installed_components ?? [];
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
                    ...(material ? { material_id: material.id, material_revision: material.revision } : {}),
                }),
            });
            if (result) dismiss();
        }}>
            <p className="mes-muted">{job.serial} · {job.step_name}</p>
            {installed.length > 0 && <label className="st-field">原装件
                <select value={selected} onChange={(event) => setSelected(event.target.value)}>
                    <option value="">按条码或 BOM 物料登记</option>
                    {installed.map((row) => <option key={row.id} value={row.id}>{row.identifier} · 数量 {row.quantity}</option>)}
                </select>
            </label>}
            {!selected && materials.length > 0 && <label className="st-field">BOM 物料
                <select name="material"><option value="">按标识登记</option>
                    {materials.map((row) => <option key={materialKey(row)} value={materialKey(row)}>
                        {row.code} {row.revision}
                    </option>)}
                </select>
            </label>}
            {!selected && <label className="st-field">坏件批次 / 序列号<input name="identifier" maxLength={128} autoComplete="off" /></label>}
            <div className="st-fields">
                <label className="st-field">缺陷类别<input name="category" maxLength={64} /></label>
                {!selected && <label className="st-field">数量<input name="quantity" inputMode="decimal" type="number" min="0.001" step="0.001" required defaultValue="1" /></label>}
            </div>
            <label className="st-field">缺陷描述<textarea name="reason" required maxLength={1500} /></label>
            <Button type="submit" variant="danger" disabled={busy}>登记坏件</Button>
        </form>}
    </StationModal>;
}
