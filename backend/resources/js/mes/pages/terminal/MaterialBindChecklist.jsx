import React, { useState } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import { AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import { quick } from './terminalApi.js';

export function materialBindingStatus(materials) {
    const pending = materials.filter((row) => row.installed !== row.required || row.invalid);
    return {
        bound: materials.length - pending.length,
        allPendingSerial: pending.length > 0 && pending.every((row) => row.tracking_type === 'serial'),
    };
}

export default function MaterialBindChecklist({ materials, scans, busy, batchScan, focusScanner,
    installedComponents = [], substituteApprovals = [], onUndoMistake, canBind = true }) {
    const [quantityEntry, setQuantityEntry] = useState(false);
    const reduced = useReducedMotion();
    const { bound, allPendingSerial } = materialBindingStatus(materials);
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
            const serial = row.tracking_type === 'serial';
            return <motion.li key={key} initial={false}
                animate={{ backgroundColor: complete ? '#ecfdf5' : '#f8fafc' }} transition={quick}>
                <span><strong>{row.code}</strong>{row.name ? ` · ${row.name}` : ''} {row.revision && <span className="mes-muted">版本 {row.revision}</span>}
                    {serial && <Badge tone="teal">核心件 · 扫SN</Badge>}
                    {identifiers.length > 0 && <small>{serial ? '已绑 SN' : '已绑'} · {identifiers.join('、')}</small>}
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
        {canBind && allPendingSerial && <p className="mes-muted text-sm">核心物料须逐件扫描已登记零件 SN（每次绑定 1 件）。</p>}
        {canBind && <div className="mes-button-row">
            <Button onClick={focusScanner} disabled={busy}>{allPendingSerial ? '扫描核心件 SN' : '扫描物料'}</Button>
            {!allPendingSerial && <Button variant="secondary" aria-expanded={quantityEntry}
                onClick={() => setQuantityEntry(!quantityEntry)}>按批录入数量</Button>}
        </div>}
        {canBind && !allPendingSerial && quantityEntry && <form className="st-inline-form" onSubmit={async (event) => {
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
