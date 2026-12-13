import React, { useState } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import { AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import { quick } from './terminalApi.js';

export default function MaterialBindChecklist({ materials, scans, busy, batchScan, focusScanner,
    installedComponents = [], substituteApprovals = [], onUndoMistake, canBind = true }) {
    const [quantityEntry, setQuantityEntry] = useState(false);
    const reduced = useReducedMotion();
    const bound = materials.filter((row) => row.installed === row.required && !row.invalid).length;
    const incomplete = materials.filter((row) => Number(row.installed) < Number(row.required));
    const quantity = incomplete.length === 1
        ? Math.max(0.0001, Number((incomplete[0].required - incomplete[0].installed).toFixed(4))) : 1;
    return <section className="st-stack" aria-label="物料绑定">
        <div className="st-heading"><h3>物料绑定</h3><strong className="mes-numeric">{bound} / {materials.length} 已绑</strong></div>
        <AnimatedProgressBar value={bound} max={materials.length} label="物料绑定进度" />
        <ul className="st-materials">{materials.map((row) => {
            const key = materialKey(row);
            const complete = row.installed === row.required && !row.invalid;
            const identifiers = row.bound_identifiers ?? scans[key] ?? [];
            return <motion.li key={key} initial={false}
                animate={{ backgroundColor: complete ? '#ecfdf5' : '#f8fafc' }} transition={quick}>
                <span><strong>{row.code}</strong> {row.revision && <span className="mes-muted">版本 {row.revision}</span>}
                    {identifiers.length > 0 && <small>已绑 · {identifiers.join('、')}</small>}
                </span>
                <span className="mes-numeric">{row.installed} / {row.required}</span>
                <Badge tone={row.invalid ? 'danger' : complete ? 'ok' : 'warning'}>
                    {row.invalid ? '核对批次 / 版本' : complete ? <motion.span
                        initial={reduced ? false : { opacity: 0, scale: 0.8 }}
                        animate={{ opacity: 1, scale: 1 }} transition={quick}>✓ 已绑</motion.span> : '待绑'}
                </Badge>
            </motion.li>;
        })}</ul>
        {installedComponents.length > 0 && <ul className="st-materials" aria-label="已装组件">
            {installedComponents.map((row) => <li key={row.id}>
                <span>{[row.material_code, row.identifier].filter(Boolean).join(' · ')}
                    {row.lot_number && row.lot_number !== row.identifier && <small>批次 {row.lot_number}</small>}
                </span>
                <span className="mes-numeric">数量 {row.quantity}</span>
                {row.can_undo_mistake === true && <Button variant="ghost" disabled={busy}
                    onClick={() => onUndoMistake(row)}>撤销误绑</Button>}
            </li>)}
        </ul>}
        {canBind && <div className="mes-button-row">
            <Button onClick={focusScanner} disabled={busy}>扫描物料</Button>
            <Button variant="secondary" aria-expanded={quantityEntry} onClick={() => setQuantityEntry(!quantityEntry)}>按批录入数量</Button>
        </div>}
        {canBind && quantityEntry && <form className="st-inline-form" onSubmit={async (event) => {
            event.preventDefault();
            const form = event.currentTarget;
            const data = new FormData(form);
            const code = data.get('code').trim();
            const approval = data.get('substitute_approval_id');
            if (code && await batchScan(code, data.get('quantity'), approval ? Number(approval) : null)) {
                form.reset();
                setQuantityEntry(false);
            }
        }}>
            <label className="st-field">物料批次码<input name="code" required autoComplete="off" maxLength={100} /></label>
            <label className="st-field">绑定数量<input name="quantity" required inputMode="decimal"
                pattern="[0-9]{1,9}([.][0-9]{1,4})?" defaultValue={quantity} /></label>
            {substituteApprovals.length > 0 && <label className="st-field">代料审批（选填）
                <select name="substitute_approval_id">
                    <option value="">默认主料 / 自动匹配代料</option>
                    {substituteApprovals.map((row) => <option key={row.id} value={row.id}>{row.label}</option>)}
                </select>
            </label>}
            <Button disabled={busy} type="submit">绑定批次</Button>
        </form>}
    </section>;
}

export const materialKey = (row) => JSON.stringify([row.id, row.revision]);
