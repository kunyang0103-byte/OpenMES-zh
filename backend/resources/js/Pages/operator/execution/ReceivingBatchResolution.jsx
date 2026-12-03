import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { input, panel, url } from './ActionForm';

export default function ReceivingBatchResolution({ receipt, area }) {
    const form = useForm({
        receipt_id: receipt.id,
        area,
        batches: receipt.supplier_lots.map((batch) => ({ reference: batch.reference, accepted_qty: '' })),
        deviation: '0',
        reason: '',
    });

    return (
        <form className={panel} onSubmit={(event) => {
            event.preventDefault();
            form.post(url + '/resolution', { preserveScroll: true });
        }}>
            <h4 className="font-semibold">按供应商批号处置</h4>
            <p className="text-sm text-om-muted">填写各批实际可放行量，待核批填 0。每批余量单独隔离。</p>
            {receipt.supplier_lots.map((batch, index) => (
                <label key={batch.reference} className="block">
                    {batch.reference}放行量（实到 {Number(batch.quantity)}）
                    <input className={input} type="number" min="0" max={batch.quantity} step="0.001" required
                        value={form.data.batches[index].accepted_qty}
                        onChange={(event) => form.setData('batches', form.data.batches.map((entry, i) =>
                            i === index ? { ...entry, accepted_qty: event.target.value } : entry))} />
                </label>
            ))}
            <label className="block">
                处置方式
                <select className={input} value={form.data.deviation} onChange={(event) => form.setData('deviation', event.target.value)}>
                    <option value="0">分拣后部分合格</option>
                    <option value="1">让步接收须会签</option>
                </select>
            </label>
            <label className="block">
                原因或处理记录
                <textarea className={input} required value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} />
            </label>
            {Object.values(form.errors).map((message) => <p key={message} role="alert" className="text-sm text-om-blocked">{message}</p>)}
            <Button type="submit" loading={form.processing}>确认按批号处置</Button>
        </form>
    );
}
