import { Button } from '@openmes/ui';
import { useRef, useState } from 'react';
import { StationDraftStatus } from '../../../components/operator/StationRecovery';
import { useStationOperation } from '../../../lib/stationOperation';
import { input, panel, url } from './ActionForm';

export default function MaterialSign({ pending, orderId }) {
    const [scanAttempted, setScanAttempted] = useState(false);
    const quantityInput = useRef(null);
    const transferInput = useRef(null);
    const form = useStationOperation({
        group: 'workbench:materials',
        context: ['sign-material', orderId],
        title: '确认签收',
        initial: { lot: '', transfer_id: '', quantity: '' },
        recover: ['lot', 'transfer_id', 'quantity'],
    });
    const matches = pending.filter((row) => row.lot_number.toUpperCase() === form.data.lot.trim().toUpperCase());
    const matched = matches.length === 1 ? matches[0] : matches.find((row) => String(row.id) === form.data.transfer_id);
    const locked = form.processing || form.pending || form.recorded;
    const difference = matched && form.data.quantity !== ''
        ? Math.round((Number(matched.quantity) - Number(form.data.quantity)) * 1000) / 1000
        : 0;
    function submit(event) {
        event.preventDefault();
        if (!matched || form.data.quantity === '') return;
        form.submit(url + '/sign-material', () => ({
            area: 'materials',
            order_id: orderId,
            transfer_id: matched.id,
            lot: matched.lot_number,
            quantity: form.data.quantity,
        }));
    }
    return (
        <form className={panel} onSubmit={submit}>
            <h2 className="font-semibold">待签收 {pending.length} 笔</h2>
            <details className="text-sm text-om-muted">
                <summary className="cursor-pointer">查看待签收批次</summary>
                <ul className="mt-2 space-y-1">
                    {pending.map((row) => <li key={row.id}>{row.lot_number} · {row.reference} · 仓发 {Number(row.quantity)}</li>)}
                </ul>
            </details>
            <StationDraftStatus form={form} />
            <label>
                扫描发来的物料批次码
                <input
                    className={input}
                    value={form.data.lot}
                    autoComplete="off"
                    required
                    readOnly={locked}
                    onChange={(event) => {
                        const lot = event.target.value;
                        setScanAttempted(false);
                        if (lot.trim().toUpperCase() === form.data.lot.trim().toUpperCase()) form.setData('lot', lot);
                        else form.setData({ lot, transfer_id: '', quantity: '' });
                    }}
                    onKeyDown={(event) => {
                        if (event.key !== 'Enter') return;
                        event.preventDefault();
                        setScanAttempted(true);
                        if (matched) quantityInput.current?.focus();
                        else if (matches.length > 1) transferInput.current?.focus();
                        else event.currentTarget.select();
                    }}
                />
            </label>
            {scanAttempted && !matches.length && (
                <p role="alert" className="text-sm text-om-blocked">
                    这个批次没有待签收的发料。
                </p>
            )}
            {matches.length > 1 && (
                <label>
                    选择同一批次的发料记录
                    <select
                        ref={transferInput}
                        className={input}
                        value={form.data.transfer_id}
                        disabled={locked}
                        onChange={(event) => {
                            form.setData({ ...form.data, transfer_id: event.target.value, quantity: '' });
                        }}
                    >
                        <option value="">请选择</option>
                        {matches.map((row) => (
                            <option value={row.id} key={row.id}>
                                {row.reference} · {Number(row.quantity)}
                                {row.substitute_approval_id && ' · 替代批准 #' + row.substitute_approval_id}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {matched && (
                <>
                    <p role="status">
                        {matched.reference} · 仓发 {Number(matched.quantity)}
                        {matched.substitute_approval_id && ' · 实际版本 ' + (matched.actual_revision ?? '无版号') + ' · 替代批准 #' + matched.substitute_approval_id}
                    </p>
                    <label>
                        实点签收数量
                        <input
                            ref={quantityInput}
                            className={input}
                            type="number"
                            min="0"
                            max={matched.quantity}
                            step="0.001"
                            value={form.data.quantity}
                            readOnly={locked}
                            onChange={(event) => form.setData('quantity', event.target.value)}
                            required
                        />
                    </label>
                    {difference > 0 && <p role="status" className="text-sm text-om-muted">本次少收 {difference}，差异将留待核对。</p>}
                    <Button type="submit" disabled={form.data.quantity === '' || form.recorded} loading={form.processing}>
                        按实收签收
                    </Button>
                </>
            )}
            {Object.keys(form.errors).length > 0 && <p role="alert">{Object.values(form.errors).flat().join(' ')}</p>}
        </form>
    );
}
