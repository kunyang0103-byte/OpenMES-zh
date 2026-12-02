import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { useState } from 'react';
import { input, panel, url } from './ActionForm';

export default function MaterialSign({ pending, orderId }) {
    const form = useForm({ lot: '', transfer_id: '' });
    const [confirmed, setConfirmed] = useState(false);
    const matches = pending.filter((row) => row.lot_number.toUpperCase() === form.data.lot.trim().toUpperCase());
    const matched = matches.length === 1 ? matches[0] : matches.find((row) => String(row.id) === form.data.transfer_id);
    function submit(event) {
        event.preventDefault();
        if (!matched || !confirmed) return;
        form.transform(() => ({
            area: 'materials',
            order_id: orderId,
            transfer_id: matched.id,
            lot: matched.lot_number,
            quantity: matched.quantity,
        }));
        form.post(url + '/sign-material', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setConfirmed(false);
            },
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
                        form.setData({ lot: event.target.value, transfer_id: '' });
                        setConfirmed(false);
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
                            form.setData('transfer_id', event.target.value);
                            setConfirmed(false);
                        }}
                    >
                        <option value="">请选择</option>
                        {matches.map((row) => (
                            <option value={row.id} key={row.id}>
                                {row.reference} · {Number(row.quantity)}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {matched && (
                <>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={confirmed}
                            onChange={(event) => setConfirmed(event.target.checked)}
                        />
                        实点数量为 {Number(matched.quantity)}，与发料记录相符
                    </label>
                    <Button type="submit" disabled={!confirmed} loading={form.processing}>
                        确认签收
                    </Button>
                </>
            )}
        </form>
    );
}
