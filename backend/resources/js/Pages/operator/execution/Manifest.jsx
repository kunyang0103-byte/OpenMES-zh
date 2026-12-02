import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { input, panel, url } from './ActionForm';

export default function Manifest({ sales, selected }) {
    const [order, setOrder] = useState(selected || '');
    const choices = sales.filter((s) => s.order_no === order);
    const form = useForm({ shipment_no: '', rows: [{ line: '', serial: '' }] });
    const update = (i, k, v) =>
        form.setData(
            'rows',
            form.data.rows.map((r, n) => (n === i ? { ...r, [k]: v } : r)),
        );
    return (
        <form
            className={panel}
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({
                    ...d,
                    sales_order: order,
                    area: 'shipping',
                }));
                form.post(url + '/shipment', { preserveScroll: true });
            }}
        >
            <h3 className="font-semibold">建立销售发运清单</h3>
            <label className="block">
                ERP 销售单
                <select
                    aria-label="ERP 销售单"
                    required
                    className={input}
                    value={order}
                    onChange={(e) => {
                        setOrder(e.target.value);
                        form.setData('rows', [{ line: '', serial: '' }]);
                    }}
                >
                    <option value="">请选择</option>
                    {[...new Set(sales.map((s) => s.order_no))].map((o) => (
                        <option key={o}>{o}</option>
                    ))}
                </select>
            </label>
            <label className="block">
                发运单号
                <input
                    required
                    className={input}
                    value={form.data.shipment_no}
                    onChange={(e) => form.setData('shipment_no', e.target.value)}
                />
            </label>
            {form.data.rows.map((row, i) => (
                <div key={i} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                    <label>
                        销售行
                        <select
                            aria-label="销售行"
                            className={input}
                            required
                            value={row.line}
                            onChange={(e) => update(i, 'line', e.target.value)}
                        >
                            <option value="">请选择</option>
                            {choices.map((s) => (
                                <option key={s.id} value={s.line_no}>
                                    {s.line_no} · {s.customer_code} · {s.revision}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        整机 SN
                        <input
                            required
                            className={input}
                            value={row.serial}
                            onChange={(e) => update(i, 'serial', e.target.value)}
                        />
                    </label>
                    {form.data.rows.length > 1 && (
                        <button
                            type="button"
                            onClick={() =>
                                form.setData(
                                    'rows',
                                    form.data.rows.filter((_, n) => n !== i),
                                )
                            }
                        >
                            移除
                        </button>
                    )}
                </div>
            ))}
            <div className="flex gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={() => form.setData('rows', [...form.data.rows, { line: '', serial: '' }])}
                >
                    添加整机
                </Button>
                <Button type="submit" loading={form.processing}>
                    创建并打开装车终端
                </Button>
            </div>
        </form>
    );
}
