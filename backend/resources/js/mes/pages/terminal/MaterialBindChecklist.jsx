import React, { useState } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import { AnimatedProgressBar } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { quick } from './terminalApi.js';

const units = (value) => Math.round(Number(value ?? 0) * 10000);
export function remainingToBind(row, allowShortage = true) {
    const credited = Number(row.installed ?? 0) + (allowShortage ? Number(row.authorized_short_qty ?? 0) : 0);
    return (units(row.required) - units(credited)) / 10000;
}

export function pendingShortQty(row) {
    return (row.pending_shortages ?? []).reduce((sum, item) => sum + units(item.qty_short), 0) / 10000;
}

export function materialBindingStatus(materials, allowShortage = true) {
    const pending = materials.filter((row) => remainingToBind(row, allowShortage) !== 0 || row.invalid);
    return {
        bound: materials.length - pending.length,
        allPendingSerial: pending.length > 0 && pending.every((row) => row.tracking_type === 'serial'),
    };
}

function ShortageBadges({ material }) {
    const total = units(material.authorized_short_qty);
    if (total <= 0) return null;
    const deferred = (material.open_shortages ?? []).filter((item) => !item.previous_cycle && item.kind === 'deferred_sn')
        .reduce((sum, item) => sum + units(item.remaining_qty), 0);
    return <>
        {total > deferred && <Badge tone="warning">已授权欠料 {(total - deferred) / 10000}</Badge>}
        {deferred > 0 && <Badge tone="warning">待补录 SN {deferred / 10000}</Badge>}
    </>;
}

function OpenShortage({ shortage, material, job, request, openShortage, busy }) {
    const [resolving, setResolving] = useState(false);
    const deferred = shortage.kind === 'deferred_sn';
    const serial = deferred || material.tracking_type === 'serial';
    function resolve(event) {
        event.preventDefault();
        if (busy) return;
        const data = new FormData(event.currentTarget);
        request('/shortages/' + shortage.id + '/resolve', {
            step_no: job.step, scanned_identifier: data.get('scanned_identifier').trim(), quantity: data.get('quantity'),
        }, 'POST', { message: '已登记补料。', accept: () => setResolving(false) });
    }
    return <div className="st-shortage st-stack">
        <div className="st-heading">
            <span><Badge tone="warning">{deferred ? '待补录 SN' : '欠料'}</Badge> 剩余 {shortage.remaining_qty} · {shortage.reason}</span>
            <div className="mes-button-row">
                {shortage.previous_cycle ? <span>第 {shortage.cycle} 轮放行已失效，请先撤销再核对实物。</span>
                    : <Button variant="secondary" disabled={busy} aria-expanded={resolving}
                    onClick={() => setResolving(!resolving)}>{resolving ? '取消扫码' : '扫码补齐'}</Button>}
                <Button variant="ghost" disabled={busy} onClick={() => openShortage(material, shortage.kind, shortage)}>撤销放行</Button>
            </div>
        </div>
        {!shortage.previous_cycle && resolving && <form className="st-inline-form" onSubmit={resolve}>
            <label className="st-field">{serial ? '零件 SN' : '补料批次码'}
                <input autoFocus name="scanned_identifier" required autoComplete="off" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
            </label>
            <label className="st-field">补齐数量
                <input type="number" name="quantity" min={serial ? 1 : 0.0001} step={serial ? 1 : 0.0001}
                    max={shortage.remaining_qty} defaultValue={serial ? 1 : shortage.remaining_qty} readOnly={serial} required />
            </label>
            <Button type="submit" disabled={busy}>确认补齐</Button>
        </form>}
    </div>;
}

export default function MaterialBindChecklist({ materials, scans, busy, batchScan, focusScanner,
    installedComponents = [], substituteApprovals = [], onUndoMistake, canBind = true,
    job, request, openSnEscape, openShortage, allowShortage = true }) {
    const [quantityEntry, setQuantityEntry] = useState(false);
    const reduced = useReducedMotion();
    const { bound, allPendingSerial } = materialBindingStatus(materials, allowShortage);
    const hasReleases = allowShortage && materials.some((row) => Number(row.authorized_short_qty) > 0);
    const canScan = canBind && bound < materials.length;
    const incomplete = materials.filter((row) => remainingToBind(row, allowShortage) > 0);
    const quantity = incomplete.length === 1 ? remainingToBind(incomplete[0], allowShortage) : 1;
    return <section className="st-stack" aria-label="物料绑定">
        <div className="st-heading">
            <div className="min-w-0">
                <h3>关键件扫码</h3>
                <p className="mes-muted text-sm">本台逐件扫码装机；整单收料请用「物料签收」</p>
            </div>
            <strong className="mes-numeric">{bound} / {materials.length} {hasReleases ? '已绑或已放行' : '已绑'}</strong>
        </div>
        <AnimatedProgressBar value={bound} max={materials.length} label="物料绑定进度" />
        <ul className="st-materials">{materials.map((row) => {
            const key = materialKey(row);
            const remaining = remainingToBind(row, allowShortage);
            const complete = remaining === 0 && !row.invalid;
            const released = allowShortage && Number(row.authorized_short_qty) > 0;
            const identifiers = row.bound_identifiers ?? scans[key] ?? [];
            const serial = row.tracking_type === 'serial';
            return <motion.li key={key} initial={false}
                data-state={row.invalid ? 'invalid' : released ? 'released' : complete ? 'done' : 'todo'}
                animate={{ backgroundColor: released ? '#fffbeb' : complete ? '#ecfdf5' : '#f8fafc' }} transition={quick}>
                <span><strong>{row.code}</strong>{row.name ? ` · ${row.name}` : ''} {row.revision && <span className="mes-muted">版本 {row.revision}</span>}
                    {serial && <Badge tone="teal">核心件 · 扫SN</Badge>}
                    {row.issue_step_no != null && <Badge tone="info">工序 {row.issue_step_no} 提前领料</Badge>}
                    {identifiers.length > 0 && <small>{serial ? '已绑 SN' : '已绑'} · {identifiers.join('、')}</small>}
                </span>
                <span className="mes-numeric">{row.installed} / {row.required}</span>
                <ShortageBadges material={row} />
                {pendingShortQty(row) > 0 && <Badge tone="info">待主管审批 {pendingShortQty(row)}</Badge>}
                <Badge tone={row.invalid ? 'danger' : complete ? 'ok' : 'warning'}>
                    {row.invalid ? '核对批次 / 版本' : complete && released ? '已放行' : complete ? <motion.span
                        initial={reduced ? false : { opacity: 0, scale: 0.8 }}
                        animate={{ opacity: 1, scale: 1 }} transition={quick}>✓ 已绑</motion.span> : '待绑'}
                </Badge>
                {remaining > 0 && (serial || allowShortage) && <details className="st-row-help">
                    <summary>{serial ? '无码 / 缺件？' : '缺件？'}</summary>
                    <div className="mes-button-row st-material-actions">
                        {serial && <Button variant="secondary" disabled={busy} onClick={() => openSnEscape(row)}>无码应急</Button>}
                        {allowShortage && <Button variant="secondary" disabled={busy}
                            onClick={() => openShortage(row)}>主管授权欠料放行</Button>}
                    </div>
                </details>}
                {row.open_shortages?.map((shortage) => <OpenShortage key={shortage.id} material={row}
                    {...{ shortage, job, request, openShortage, busy }} />)}
            </motion.li>;
        })}</ul>
        {installedComponents.length > 0 && <details className="st-fold st-fold--inner">
            <summary>装机明细（{installedComponents.length}）</summary>
            <ul className="st-materials" aria-label="已装组件">
            {installedComponents.map((row) => <li key={row.id}>
                <span>{[row.material_code ?? row.material?.code, row.identifier].filter(Boolean).join(' · ')}
                    {row.lot_number && row.lot_number !== row.identifier && <small>批次 {row.lot_number}</small>}
                </span>
                <span className="mes-numeric">数量 {row.quantity}</span>
                {row.can_undo_mistake === true && onUndoMistake && <Button variant="ghost" disabled={busy}
                    onClick={() => onUndoMistake(row)}>撤销误绑</Button>}
            </li>)}
            </ul>
        </details>}
        {canScan && allPendingSerial && <p className="mes-muted text-sm">核心物料须逐件扫描已登记零件 SN（每次绑定 1 件）。</p>}
        {canScan && <div className="mes-button-row">
            <Button onClick={focusScanner} disabled={busy}>{allPendingSerial ? '扫描核心件 SN' : '扫描物料'}</Button>
            {!allPendingSerial && <Button variant="secondary" aria-expanded={quantityEntry}
                onClick={() => setQuantityEntry(!quantityEntry)}>按批录入数量</Button>}
        </div>}
        {canScan && !allPendingSerial && quantityEntry && <form className="st-inline-form" onSubmit={async (event) => {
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
