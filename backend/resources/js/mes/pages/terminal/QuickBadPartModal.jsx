import React from 'react';
import Button from '../../components/ui/Button.jsx';
import { materialKey } from './MaterialBindChecklist.jsx';
import { StationModal } from './TerminalUI.jsx';

export default function QuickBadPartModal({ open, close, job, materials, request, busy }) {
    return <StationModal open={open} title="快速报坏件" onClose={close}>
        {open && job && <form className="mes-form" onSubmit={async (event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            const material = materials.find((row) => materialKey(row) === form.get('material'));
            const result = await request('/bad-part', {
                defective_identifier: form.get('identifier').trim() || null,
                defect_reason: form.get('reason').trim(),
                defect_category: form.get('category').trim() || null,
                quantity: form.get('quantity'),
                ...(material ? { material_id: material.id, material_revision: material.revision } : {}),
            });
            if (result) close();
        }}>
            <p className="mes-muted">{job.serial} · {job.step_name}</p>
            {materials.length > 0 && <label className="st-field">BOM 物料
                <select name="material"><option value="">按标识登记</option>
                    {materials.map((row) => <option key={materialKey(row)} value={materialKey(row)}>
                        {row.code} {row.revision}
                    </option>)}
                </select>
            </label>}
            <label className="st-field">坏件批次 / 序列号<input name="identifier" maxLength={128} autoComplete="off" /></label>
            <div className="st-fields">
                <label className="st-field">缺陷类别<input name="category" maxLength={64} /></label>
                <label className="st-field">数量<input name="quantity" inputMode="decimal" type="number" min="0.001" step="0.001" required defaultValue="1" /></label>
            </div>
            <label className="st-field">缺陷描述<textarea name="reason" required maxLength={1500} /></label>
            <Button type="submit" variant="danger" disabled={busy}>登记坏件</Button>
        </form>}
    </StationModal>;
}
