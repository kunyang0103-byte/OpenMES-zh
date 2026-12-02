import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Button, InlineAlert } from '@openmes/ui';
import { useEffect, useRef, useState } from 'react';
import OperatorLayout from '../../../layouts/OperatorLayout';
import { __ } from '../../../lib/i18n';

const route = '/operator/receiving';
const panel = 'rounded-om bg-om-card border border-om-line p-5 space-y-4';

function Field({ label, error, inputRef, ...input }) {
    return (
        <label className="block min-w-0">
            <span className="block mb-1.5 text-sm font-semibold">{__(label)}</span>
            <input ref={inputRef} className="form-input w-full py-2.5" autoComplete="off" {...input} />
            {error && (
                <span role="alert" className="block mt-1 text-sm text-om-blocked">
                    {error}
                </span>
            )}
        </label>
    );
}

export default function Receiving() {
    const { filter, purchaseLines, receipts, can, errors } = usePage().props;
    const [orderNo, setOrderNo] = useState(filter.order_no ?? '');
    const [material, setMaterial] = useState(filter.material_code ?? '');
    const [chosen, setChosen] = useState('');
    const [lot, setLot] = useState(filter.lot_code ?? '');
    const materialInput = useRef(null);
    const [looking, setLooking] = useState(false);
    const available = purchaseLines.filter((row) => row.receivable && Number(row.remaining_qty) > 0);
    const visibleLines = available.length ? available : purchaseLines;

    const matchKey = [filter.order_no, filter.material_code].join('|');
    const matched =
        visibleLines.find((row) => String(row.id) === chosen) ?? (visibleLines.length === 1 ? visibleLines[0] : null);

    useEffect(() => {
        setChosen('');
    }, [matchKey]);

    function search(event) {
        event.preventDefault();
        router.get(
            route,
            { order_no: orderNo.trim(), material_code: material.trim() },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setLooking(true),
                onFinish: () => setLooking(false),
            },
        );
    }

    function searchLot(event) {
        event.preventDefault();
        router.get(route, { ...filter, lot_code: lot.trim() }, { preserveState: true, preserveScroll: true });
    }

    return (
        <div className="mx-auto max-w-6xl space-y-5 px-3 pb-6">
            <Head title={__('Scan receiving')} />
            <h1 className="text-2xl font-semibold">{__('Scan receiving')}</h1>

            <form onSubmit={search} className={panel}>
                <h2 className="text-lg font-semibold">{__('Find purchase lines')}</h2>
                <div className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                    <Field
                        label="Purchase order number"
                        value={orderNo}
                        onChange={(event) => setOrderNo(event.target.value)}
                        required
                        error={errors.order_no}
                        maxLength={80}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                materialInput.current?.focus();
                                materialInput.current?.select();
                            }
                        }}
                    />
                    <Field
                        label="Material barcode"
                        inputRef={materialInput}
                        value={material}
                        onChange={(event) => setMaterial(event.target.value)}
                        required
                        error={errors.material_code}
                        maxLength={100}
                    />
                    <Button type="submit" loading={looking}>
                        {__('Find purchase lines')}
                    </Button>
                </div>
            </form>

            {filter.order_no && !purchaseLines.length && (
                <InlineAlert severity="warning" title={__('No matching purchase line in the loaded ERP snapshot.')} />
            )}

            {purchaseLines.length > 0 && (
                <section className={panel}>
                    <h2 className="text-lg font-semibold">
                        {visibleLines.length > 1 ? __('Select the matching purchase line') : '已匹配采购行'}
                    </h2>
                    <fieldset className="grid gap-2 sm:grid-cols-2">
                        <legend className="sr-only">{__('Purchase line')}</legend>
                        {visibleLines.map((row) => (
                            <label
                                key={row.id}
                                className="cursor-pointer rounded-om-sm border border-om-line p-3 has-[:checked]:border-om-accent"
                            >
                                <div className="flex items-center gap-2 font-semibold">
                                    {visibleLines.length > 1 && (
                                        <input
                                            type="radio"
                                            name="purchase-line"
                                            checked={matched?.id === row.id}
                                            onChange={() => setChosen(String(row.id))}
                                        />
                                    )}
                                    {row.order_no} / {row.line_no}
                                </div>
                                <p className="mt-1 text-sm">
                                    {row.material.code} · {row.material.name}
                                </p>
                                <p className="mt-1 text-sm text-om-muted">
                                    {row.organization_code} · {row.supplier_code}
                                    {row.project_no && ' · ' + row.project_no}
                                    {row.revision && ' · ' + __('Product Revision') + ' ' + row.revision}
                                </p>
                                <p className="mt-1 text-sm">
                                    {row.receivable
                                        ? __('Remaining to receive :qty', { qty: row.remaining_qty })
                                        : __('Receiving closed')}{' '}
                                    {row.material.unit_of_measure}
                                </p>
                                {row.close_reason && <p className="mt-1 text-sm text-om-muted">{row.close_reason}</p>}
                            </label>
                        ))}
                    </fieldset>
                    {available.length > 0 && available.length < purchaseLines.length && (
                        <details>
                            <summary className="text-sm text-om-muted cursor-pointer">查看已收齐或关闭的采购行</summary>
                            {purchaseLines
                                .filter((row) => !available.includes(row))
                                .map((row) => (
                                    <p key={row.id} className="ml-4 text-sm">
                                        {row.order_no} / {row.line_no} · {row.project_no || row.material.name} ·{' '}
                                        {row.close_reason || '无可执行收货量'}
                                    </p>
                                ))}
                        </details>
                    )}

                    {matched?.receivable && matched.remaining_qty > 0 && can.receive && (
                        <ReceiptForm key={matched.id} row={matched} />
                    )}
                    {matched?.receivable && matched.remaining_qty > 0 && can.close && (
                        <CloseForm key={'close-' + matched.id} row={matched} />
                    )}
                </section>
            )}

            <section className={panel}>
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <h2 className="text-lg font-semibold">{__('Receiving records')}</h2>
                    <form onSubmit={searchLot} className="flex gap-2 items-end">
                        <Field
                            label="Receiving batch barcode"
                            value={lot}
                            onChange={(event) => setLot(event.target.value)}
                            maxLength={100}
                        />
                        <Button type="submit" variant="secondary">
                            {__('Find receipt')}
                        </Button>
                    </form>
                </div>
                {receipts.length === 0 && <p className="text-sm text-om-muted">{__('No receiving records found.')}</p>}
                <ul className="divide-y divide-om-line">
                    {receipts.map((receipt) => (
                        <ReceiptRow key={receipt.id} receipt={receipt} can={can} scannedLot={filter.lot_code} />
                    ))}
                </ul>
            </section>
        </div>
    );
}

function ReceiptForm({ row }) {
    const form = useForm({
        purchase_line_id: row.id,
        order_no: row.order_no,
        material_code: row.material.code,
        delivery_no: '',
        delivery_line_no: '',
        supplier_code: row.supplier_code,
        delivery_date: '',
        material_revision: '',
        supplier_lot_ref: '',
        received_qty: '',
    });
    function submit(event) {
        event.preventDefault();
        form.post(route, { onSuccess: () => form.reset('delivery_line_no', 'supplier_lot_ref', 'received_qty') });
    }
    const field = (key, label, props) => (
        <Field
            label={label}
            value={form.data[key]}
            onChange={(event) => form.setData(key, event.target.value)}
            error={form.errors[key]}
            {...props}
        />
    );
    return (
        <form onSubmit={submit} className="border-t border-om-line pt-4 space-y-3">
            <h3 className="font-semibold">{__('Register delivery row')}</h3>
            <div className="grid gap-3 sm:grid-cols-4">
                {field('delivery_no', 'Delivery note number', { required: true, maxLength: 80 })}
                {field('delivery_line_no', 'Delivery row number', { required: true, maxLength: 40 })}
                {form.errors.supplier_code && (
                    <p role="alert" className="text-om-blocked">
                        {form.errors.supplier_code}
                    </p>
                )}
                {row.revision &&
                    field('material_revision', 'Scanned material revision', { required: true, maxLength: 80 })}
                {field('received_qty', 'Quantity received', {
                    required: true,
                    type: 'number',
                    min: '0.001',
                    step: '0.001',
                })}
            </div>
            <details open={form.errors.delivery_date || form.errors.supplier_lot_ref ? true : undefined}>
                <summary className="cursor-pointer text-sm text-om-muted">补充送货日期或供应商批号</summary>
                <div className="mt-2 grid gap-3 sm:grid-cols-2">
                    {field('delivery_date', 'Delivery date', { type: 'date' })}
                    {field('supplier_lot_ref', 'Supplier lot ref', { maxLength: 100 })}
                </div>
            </details>
            {form.errors.purchase_line_id && (
                <p role="alert" className="text-sm text-om-blocked">
                    {form.errors.purchase_line_id}
                </p>
            )}
            <Button type="submit" loading={form.processing}>
                {__('Register and send to inspection')}
            </Button>
        </form>
    );
}

function CloseForm({ row }) {
    const form = useForm({ close_reason: '' });
    const [open, setOpen] = useState(false);
    if (!open)
        return (
            <Button type="button" variant="secondary" onClick={() => setOpen(true)}>
                办理短收结单
            </Button>
        );
    return (
        <form
            className="border-t border-om-line pt-4 flex flex-wrap gap-3 items-end"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(route + '/purchase-lines/' + row.id + '/close', {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                });
            }}
        >
            <Field
                label="Short receipt closure reason"
                value={form.data.close_reason}
                required
                maxLength={500}
                error={form.errors.close_reason}
                onChange={(event) => form.setData('close_reason', event.target.value)}
            />
            <Button type="submit" variant="secondary" loading={form.processing}>
                {__('Confirm short receipt closure')}
            </Button>
            <Button
                type="button"
                variant="secondary"
                disabled={form.processing}
                onClick={() => {
                    form.clearErrors();
                    setOpen(false);
                }}
            >
                取消
            </Button>
        </form>
    );
}

function ReceiptRow({ receipt, can, scannedLot }) {
    const verifiedLot = scannedLot && scannedLot === receipt.putaway_lot;
    const form = useForm({ lot_code: '', location_code: '' });
    const locationInput = useRef(null);
    const [serials, setSerials] = useState('');
    const inspection = receipt.inspection;
    const state = receipt.put_away_at
        ? 'Put away in MES'
        : receipt.can_put_away
          ? 'Ready for put-away'
          : inspection.status === 'pending'
            ? 'Awaiting inspection'
            : 'Held for quality decision';
    return (
        <li className="py-3 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="font-semibold">
                        {receipt.delivery_no} / {receipt.delivery_line_no} · {inspection.material.name}
                    </p>
                    <p className="font-mono text-sm">
                        {receipt.putaway_lot ?? inspection.lot_number} ·{' '}
                        {Number(receipt.resolution?.accepted_qty ?? receipt.received_qty)}
                    </p>
                </div>
                <span className="text-sm text-om-muted">
                    {__(state)}
                    {receipt.location && ' · ' + receipt.location.code}
                    {receipt.put_away_at &&
                        (receipt.erp_synced ? ' · ERP 已过账 ' + receipt.erp_reference : ' · ERP 待核对')}
                    {['reject', 'return_to_supplier', 'scrap', 'quarantine'].includes(inspection.disposition) &&
                        !receipt.resolution &&
                        ' · ' +
                            { reject: '拒收', return_to_supplier: '退供应商', scrap: '报废', quarantine: '已隔离' }[
                                inspection.disposition
                            ]}
                </span>
                <div className="flex gap-3 text-sm font-semibold text-om-accent">
                    {receipt.resolution?.held_lot_id && can.receive && (
                        <a target="_blank" rel="noreferrer" href={route + '/' + receipt.id + '/label?part=held'}>
                            隔离批标签 · {Number(receipt.resolution.held_qty)}
                        </a>
                    )}
                    {can.inspect && (
                        <Link href={'/operator/inspections/' + inspection.id}>{__('Open inspection')}</Link>
                    )}
                    {can.receive && (
                        <a target="_blank" rel="noreferrer" href={route + '/' + receipt.id + '/label'}>
                            {__('Receiving batch label')}
                        </a>
                    )}
                </div>
            </div>
            {can.receive && receipt.can_put_away && (
                <form
                    className="flex flex-wrap gap-3 items-end"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform((v) => ({
                            ...v,
                            lot_code: verifiedLot ? scannedLot : v.lot_code,
                            serials: serials.split(/\s+/).filter(Boolean),
                        }));
                        form.post(route + '/' + receipt.id + '/put-away', { preserveScroll: true });
                    }}
                >
                    {!verifiedLot && (
                        <Field
                            label="Receiving batch barcode"
                            value={form.data.lot_code}
                            required
                            maxLength={100}
                            error={form.errors.lot_code}
                            onChange={(event) => form.setData('lot_code', event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    locationInput.current?.focus();
                                }
                            }}
                        />
                    )}
                    <Field
                        label="Storage location barcode"
                        inputRef={locationInput}
                        value={form.data.location_code}
                        required
                        maxLength={100}
                        error={form.errors.location_code}
                        onChange={(event) => form.setData('location_code', event.target.value)}
                    />
                    {inspection.material.tracking_type === 'serial' && (
                        <label>
                            零件序列号（逐件扫码）
                            <textarea
                                className="form-input w-full"
                                required
                                value={serials}
                                onChange={(e) => setSerials(e.target.value)}
                            />
                        </label>
                    )}
                    {form.errors.execution && (
                        <p role="alert" className="text-om-blocked">
                            {form.errors.execution}
                        </p>
                    )}
                    <Button type="submit" loading={form.processing}>
                        {__('Confirm put-away')}
                    </Button>
                </form>
            )}
        </li>
    );
}

Receiving.layout = (page) => <OperatorLayout>{page}</OperatorLayout>;
