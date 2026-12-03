import { Link, useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { useEffect, useState } from 'react';

const route = '/operator/receiving';
const rowFields = {
    delivery_line_no: '', organization_code: '', order_no: '', purchase_line_no: '',
    material_code: '', material_revision: '', expected_qty: '', received_qty: '', supplier_lots: [],
};
const codeFields = [
    'supplier_code', 'delivery_no', 'delivery_line_no', 'order_no', 'material_code', 'expected_qty',
];
const optionalCodeFields = ['purchase_line_no', 'material_revision', 'organization_code', 'delivery_date'];

function Field({ label, error, ...input }) {
    return (
        <label className="block min-w-0">
            <span className="block mb-1.5 text-sm font-semibold">{label}</span>
            <input className="form-input w-full py-2.5" autoComplete="off" {...input} />
            {error && <span role="alert" className="block mt-1 text-sm text-om-blocked">{error}</span>}
        </label>
    );
}

export default function DeliveryIntake({ filter }) {
    const form = useForm({
        supplier_code: filter.supplier_code ?? '', delivery_no: filter.delivery_no ?? '', delivery_date: '', ...rowFields,
    });
    const [code, setCode] = useState('');
    const [scanError, setScanError] = useState('');
    const [lookup, setLookup] = useState(null);
    const [lookupError, setLookupError] = useState(false);
    const supplier = form.data.supplier_code.trim();
    const delivery = form.data.delivery_no.trim();
    const recorded = lookup?.recorded.includes(form.data.delivery_line_no.trim());

    useEffect(() => {
        setLookup(null);
        setLookupError(false);
        if (!supplier || !delivery) return;
        const controller = new AbortController();
        const query = new URLSearchParams({ supplier_code: supplier, delivery_no: delivery });
        const timer = setTimeout(async () => {
            try {
                const response = await fetch(route + '/delivery?' + query, {
                    signal: controller.signal, headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error('Delivery lookup failed');
                const result = await response.json();
                if (!controller.signal.aborted) setLookup({ ...result, supplier, delivery });
            } catch {
                if (!controller.signal.aborted) setLookupError(true);
            }
        }, 250);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [supplier, delivery]);

    const deliveryRow = form.data.delivery_line_no.trim();
    useEffect(() => {
        if (lookup?.supplier !== supplier || lookup?.delivery !== delivery) return;
        const row = lookup?.rows.find((item) => item.delivery_line_no === deliveryRow);
        if (!row) return;
        const missing = Object.fromEntries([...codeFields, ...optionalCodeFields]
            .filter((key) => !form.data[key] && row[key] != null)
            .map((key) => [key, row[key]]));
        if (Object.keys(missing).length) form.setData({ ...form.data, ...missing });
    }, [lookup, supplier, delivery, deliveryRow]);

    function scan(event) {
        event.preventDefault();
        try {
            const data = JSON.parse(code.trim());
            if (!codeFields.every((key) =>
                (key === 'expected_qty' ? ['string', 'number'].includes(typeof data?.[key]) : typeof data?.[key] === 'string')
                    && String(data[key]).trim() !== '')) {
                throw new Error('Missing delivery fields');
            }
            const scanned = Object.fromEntries([...codeFields, ...optionalCodeFields].map((key) => [
                key, ['number', 'string'].includes(typeof data[key]) ? String(data[key]).trim() : '',
            ]));
            form.clearErrors();
            form.setData({ ...rowFields, ...scanned });
            setScanError('');
            setCode('');
        } catch {
            setScanError('行码须包含供应商、送货单号和行号、采购单号、物料与本行应到量。请重扫或按纸单录入。');
        }
    }

    function loadElectronic(row) {
        form.clearErrors();
        form.setData({
            ...form.data, ...rowFields,
            delivery_line_no: row.delivery_line_no,
            organization_code: row.organization_code ?? '',
            order_no: row.order_no,
            purchase_line_no: row.purchase_line_no ?? '',
            material_code: row.material_code,
            material_revision: row.material_revision ?? '',
            expected_qty: row.expected_qty,
        });
    }

    function updateLot(index, patch) {
        form.setData('supplier_lots', form.data.supplier_lots.map((lot, i) => i === index ? { ...lot, ...patch } : lot));
    }

    function submit(event) {
        event.preventDefault();
        if (recorded) return;
        const savedLine = form.data.delivery_line_no.trim();
        form.post(route + '/intake', {
            preserveScroll: true,
            onSuccess: () => {
                setLookup((previous) => ({
                    supplier, delivery, rows: previous?.rows ?? [], recorded: [...new Set([...(previous?.recorded ?? []), savedLine])],
                }));
                form.setData({ ...form.data, ...rowFields });
            },
        });
    }

    const field = (key, label, props) => (
        <Field label={label} value={form.data[key]} error={form.errors[key]}
            onChange={(event) => form.setData(key, event.target.value)} {...props} />
    );

    return (
        <section className="rounded-om bg-om-card border border-om-line p-5 space-y-4">
            <h2 className="text-lg font-semibold">送货单逐行核收</h2>
            <form onSubmit={scan} className="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-start">
                <Field label="扫描送货行码" value={code} error={scanError} onChange={(event) => setCode(event.target.value)} />
                <Button className="sm:mt-7" type="submit" variant="secondary" disabled={!code.trim()}>读取行码</Button>
            </form>
            <form onSubmit={submit} className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-3">
                    {field('supplier_code', '供应商编号', { required: true, maxLength: 80 })}
                    {field('delivery_no', '送货单号', { required: true, maxLength: 80 })}
                    {field('delivery_date', '送货日期', { type: 'date' })}
                </div>
                {supplier && delivery && (
                    <Link className="text-sm text-om-accent" href={route} data={{ supplier_code: supplier, delivery_no: delivery }}>
                        查看此送货单收货记录
                    </Link>
                )}
                {lookupError && <p role="alert" className="text-sm text-om-blocked">读取电子送货明细失败，请核对当前送货单。</p>}
                {lookup && !lookup.rows.length && <p className="text-sm text-om-muted">暂无电子明细，可按纸单登记。</p>}
                {lookup?.rows.length > 0 && (
                    <ul className="divide-y divide-om-line rounded-om-sm border border-om-line px-3">
                        {lookup.rows.map((row) => (
                            <li key={row.delivery_line_no} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                <span>电子明细 {row.delivery_line_no} · {row.order_no}{row.purchase_line_no && ' / ' + row.purchase_line_no} · {row.material_code} · 应到 {Number(row.expected_qty)}</span>
                                {lookup.recorded.includes(row.delivery_line_no) ? <span>已登记</span>
                                    : <Button type="button" variant="secondary" onClick={() => loadElectronic(row)}>带入本行</Button>}
                            </li>
                        ))}
                    </ul>
                )}
                <div className="grid gap-3 sm:grid-cols-4">
                    {field('delivery_line_no', '送货行号', { required: true, maxLength: 40 })}
                    {field('order_no', '采购单号', { required: true, maxLength: 80 })}
                    {field('purchase_line_no', '采购行号（有则录入）', { maxLength: 40 })}
                    {field('material_code', '物料编码', { required: true, maxLength: 100 })}
                    {field('expected_qty', '本行应到量', { required: true, type: 'number', min: '0.001', step: '0.001' })}
                    {field('received_qty', '本行实到量', { required: true, type: 'number', min: '0', step: '0.001' })}
                    {field('organization_code', '采购组织编码', { maxLength: 40 })}
                    {field('material_revision', '物料版本', { maxLength: 80 })}
                </div>
                {form.data.supplier_lots.map((batch, index) => (
                    <div key={index} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                        <Field label="供应商批号" required maxLength={100} value={batch.reference}
                            error={form.errors['supplier_lots.' + index + '.reference']}
                            onChange={(event) => updateLot(index, { reference: event.target.value })} />
                        <Field label="该批号实到量" type="number" min="0.001" step="0.001" required value={batch.quantity}
                            error={form.errors['supplier_lots.' + index + '.quantity']}
                            onChange={(event) => updateLot(index, { quantity: event.target.value })} />
                        <Button type="button" variant="secondary"
                            onClick={() => form.setData('supplier_lots', form.data.supplier_lots.filter((_, i) => i !== index))}>移除此批号</Button>
                    </div>
                ))}
                {form.errors.supplier_lots && <p role="alert" className="text-sm text-om-blocked">{form.errors.supplier_lots}</p>}
                <div className="flex flex-wrap items-center gap-3">
                    <Button type="button" variant="secondary"
                        onClick={() => form.setData('supplier_lots', [...form.data.supplier_lots, { reference: '', quantity: '' }])}>添加供应商批号</Button>
                    <Button type="submit" loading={form.processing} disabled={recorded}>登记本行实收</Button>
                    {recorded && <span role="status" className="text-sm">本行已登记，可查看原收货记录。</span>}
                </div>
            </form>
        </section>
    );
}
