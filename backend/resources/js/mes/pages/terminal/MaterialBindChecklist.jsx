import React, { useState } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import { AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import { quick } from './terminalApi.js';

export default function MaterialBindChecklist({ materials, scans, busy, batchScan, focusScanner }) {
    const [quantityEntry, setQuantityEntry] = useState(false);
    const reduced = useReducedMotion();
    const bound = materials.filter((row) => row.installed === row.required && !row.invalid).length;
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
        <div className="mes-button-row">
            <Button onClick={focusScanner} disabled={busy}>扫描物料</Button>
            <Button variant="secondary" aria-expanded={quantityEntry} onClick={() => setQuantityEntry(!quantityEntry)}>按批录入数量</Button>
        </div>
        {quantityEntry && <form className="st-inline-form" onSubmit={async (event) => {
            event.preventDefault();
            const form = event.currentTarget;
            const data = new FormData(form);
            const code = data.get('code').trim();
            if (code && await batchScan(code, data.get('quantity'))) {
                form.reset();
                setQuantityEntry(false);
            }
        }}>
            <label className="st-field">物料批次码<input name="code" required autoComplete="off" maxLength={100} /></label>
            <label className="st-field">绑定数量<input name="quantity" required inputMode="decimal"
                pattern="[0-9]{1,9}([.][0-9]{1,3})?" defaultValue="1" /></label>
            <Button disabled={busy} type="submit">绑定批次</Button>
        </form>}
    </section>;
}

export const materialKey = (row) => JSON.stringify([row.id, row.revision]);
