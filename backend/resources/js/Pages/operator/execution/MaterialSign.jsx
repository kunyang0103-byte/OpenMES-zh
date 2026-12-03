import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { input, panel, url } from './ActionForm';

export default function MaterialSign({ pending, orderId }) {
    const form = useForm({ lot: '', transfer_id: '', quantity: '' });
    const matches = pending.filter((row) => row.lot_number.toUpperCase() === form.data.lot.trim().toUpperCase());
    const matched = matches.length === 1 ? matches[0] : matches.find((row) => String(row.id) === form.data.transfer_id);
    const difference = matched && form.data.quantity !== ''
        ? Math.round((Number(matched.quantity) - Number(form.data.quantity)) * 1000) / 1000
        : 0;
    function submit(event) {
        event.preventDefault();
        if (!matched || form.data.quantity === '') return;
        form.transform(() => ({
            area: 'materials',
            order_id: orderId,
            transfer_id: matched.id,
            lot: matched.lot_number,
            quantity: form.data.quantity,
        }));
        form.post(url + '/sign-material', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }
    return (
        <form className={panel} onSubmit={submit}>
            <h2 className="font-semibold">待签收 {pending.length} 笔</h2>
            <label>
                扫描发来的物料批次码
                <input
                    className={input}
                    value={form.data.lot}
                    autoComplete="off"
                    required
                    onChange={(event) => {
                        form.setData({ lot: event.target.value, transfer_id: '', quantity: '' });
                    }}
                />
            </label>
            {form.data.lot && !matches.length && (
                <p aria-live="polite" className="text-sm text-om-muted">
                    这个批次没有待签收的发料。
                </p>
            )}
            {matches.length > 1 && (
                <label>
                    选择同一批次的发料记录
                    <select
                        className={input}
                        value={form.data.transfer_id}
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
                    <p>
                        {matched.reference} · 仓发 {Number(matched.quantity)}
                        {matched.substitute_approval_id && ' · 实际版本 ' + (matched.actual_revision ?? '无版号') + ' · 替代批准 #' + matched.substitute_approval_id}
                    </p>
                    <label>
                        实点签收数量
                        <input
                            className={input}
                            type="number"
                            min="0"
                            max={matched.quantity}
                            step="0.001"
                            value={form.data.quantity}
                            onChange={(event) => form.setData('quantity', event.target.value)}
                            required
                        />
                    </label>
                    {difference > 0 && <p role="status" className="text-sm text-om-muted">本次少收 {difference}，差异将留待核对。</p>}
                    <Button type="submit" disabled={form.data.quantity === ''} loading={form.processing}>
                        按实收签收
                    </Button>
                </>
            )}
        </form>
    );
}
