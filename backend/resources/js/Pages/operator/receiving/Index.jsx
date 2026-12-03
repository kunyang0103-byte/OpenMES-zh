import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Button, InlineAlert } from '@openmes/ui';
import { useEffect, useRef, useState } from 'react';
import OperatorLayout from '../../../layouts/OperatorLayout';
import { __ } from '../../../lib/i18n';
import DeliveryIntake from './DeliveryIntake';
import { useStationOperation } from '../../../lib/stationOperation';
import StationRecovery, { StationDraftStatus } from '../../../components/operator/StationRecovery';
import ErpSnapshotWarning from '../../../components/operator/ErpSnapshotWarning';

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
    const { filter, purchaseLines, receipts, can, errors, erpWarning } = usePage().props;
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
            { ...filter, order_no: orderNo.trim(), material_code: material.trim() },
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
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{__('Scan receiving')}</h1>
                {can.receive && <Link href={`${route}/opening-stock`} className="text-om-accent">期初物料库存</Link>}
            </div>

            <StationRecovery group="receiving" />
            <ErpSnapshotWarning warning={erpWarning} />
            {can.receive && <DeliveryIntake filter={filter} />}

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

                    {matched && can.publish_standard && <StandardForm key={'standard-' + matched.id} row={matched} />}
                    {matched?.receivable && matched.remaining_qty > 0 && can.close && (
                        <CloseForm key={'close-' + matched.id} row={matched} />
                    )}
                </section>
            )}

            <section className={panel}>
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h2 className="text-lg font-semibold">
                            {filter.delivery_no ? filter.supplier_code + ' / ' + filter.delivery_no : __('Receiving records')}
                        </h2>
                        <p className="text-sm text-om-muted">ERP 状态来自只读快照和回读凭据。</p>
                        {filter.delivery_no && <Link href={route}>查看近期所有送货单</Link>}
                    </div>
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
                        <ReceiptRow key={receipt.id} receipt={receipt} can={can} scannedLot={filter.lot_code} purchaseLines={purchaseLines} filter={filter} />
                    ))}
                </ul>
            </section>
        </div>
    );
}

function StandardForm({ row }) {
    const form = useForm({ mode: 'quality', certificate_name: '' });
    return (
        <form className="border-t border-om-line pt-4 flex flex-wrap gap-3 items-end" onSubmit={(event) => {
            event.preventDefault();
            form.post(route + '/purchase-lines/' + row.id + '/standard', { preserveScroll: true });
        }}>
            <label>
                <span className="block mb-1.5 text-sm font-semibold">物料版本收货标准</span>
                <select className="form-input" value={form.data.mode} onChange={(event) => form.setData('mode', event.target.value)}>
                    <option value="quality">质量检验及签放</option>
                    <option value="ordinary">普通收货</option>
                </select>
            </label>
            <Field label="必需证件名称（选填）" maxLength={120} value={form.data.certificate_name} error={form.errors.certificate_name}
                onChange={(event) => form.setData('certificate_name', event.target.value)} />
            <Button type="submit" variant="secondary" loading={form.processing}>发布收货标准</Button>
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

const holdLabels = {
    unmatched: '暂收待采购核对',
    electronic_mismatch: '送货明细不符 · 暂收待核',
    purchase_unavailable: '采购行不可收或超出采购余额 · 暂收待核',
    short: '短少 · 待采购核对',
    over: '超出本行应到量 · 暂收待核',
    no_arrival: '采购已核对 · 实到为零',
    certificate_pending: '待补资料',
    standard_pending: '待核对收货标准或检验方案',
};

function ReviewControls({ receipt, can, purchaseLines, filter }) {
    const buyer = useForm({ purchase_review_note: '', purchase_line_id: '' });
    const quality = useForm({ certificate_ref: '' });
    const standard = useForm({});
    if (receipt.intake_hold === 'certificate_pending' && can.record_certificate) {
        return <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
            event.preventDefault();
            quality.post(route + '/' + receipt.id + '/certificate', { preserveScroll: true });
        }}>
            <Field label={receipt.certificate_name + '的证件编号或存档索引'} required maxLength={150}
                value={quality.data.certificate_ref} error={quality.errors.certificate_ref}
                onChange={(event) => quality.setData('certificate_ref', event.target.value)} />
            <Button type="submit" variant="secondary" loading={quality.processing}>质量确认资料齐全</Button>
        </form>;
    }
    if (receipt.intake_hold === 'standard_pending' && can.publish_standard) {
        return <Button type="button" variant="secondary" loading={standard.processing}
            onClick={() => standard.post(route + '/' + receipt.id + '/refresh-standard', { preserveScroll: true })}>重新核对标准</Button>;
    }
    if (!can.close || !['unmatched', 'electronic_mismatch', 'purchase_unavailable', 'short', 'over'].includes(receipt.intake_hold)) return null;

    const source = receipt.source_line;
    const candidates = purchaseLines.filter((row) =>
        row.order_no === source.order_no && row.material.code === source.material_code && row.supplier_code === receipt.supplier_code
        && (source.purchase_line_no == null || row.line_no === source.purchase_line_no)
        && (source.organization_code == null || row.organization_code === source.organization_code)
        && (source.material_revision == null || row.revision === source.material_revision)
    );
    return (
        <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
            event.preventDefault();
            buyer.post(route + '/' + receipt.id + '/review', { preserveScroll: true });
        }}>
            {receipt.intake_hold === 'unmatched' && candidates.length > 1 && (
                <label>
                    <span className="block mb-1.5 text-sm font-semibold">核对采购行</span>
                    <select className="form-input" required value={buyer.data.purchase_line_id}
                        onChange={(event) => buyer.setData('purchase_line_id', event.target.value)}>
                        <option value="">选择采购行</option>
                        {candidates.map((row) => <option key={row.id} value={row.id}>
                            {[row.organization_code, row.order_no, row.line_no, row.project_no].filter(Boolean).join(' / ')}
                        </option>)}
                    </select>
                </label>
            )}
            {receipt.intake_hold === 'unmatched' && candidates.length === 0 && (
                <Link className="text-om-accent" href={route} data={{ ...filter, supplier_code: receipt.supplier_code, delivery_no: receipt.delivery_no, order_no: source.order_no, material_code: source.material_code }}>
                    查找候选采购行
                </Link>
            )}
            <Field label="采购核对依据" required maxLength={500} value={buyer.data.purchase_review_note} error={buyer.errors.purchase_review_note}
                onChange={(event) => buyer.setData('purchase_review_note', event.target.value)} />
            <Button type="submit" variant="secondary" loading={buyer.processing}>确认实收及采购行</Button>
        </form>
    );
}

function ReceiptRow({ receipt, can, scannedLot, purchaseLines, filter }) {
    const initial = { lot_code: scannedLot === receipt.putaway_lot ? scannedLot : '', location_code: '', serials: '', batchSerials: {} };
    const form = useStationOperation({
        group: 'receiving', context: ['put-away', receipt.id], title: '扫码上架',
        initial, recover: ['lot_code', 'location_code', 'serials', 'batchSerials'],
    });
    const verifiedLot = scannedLot && scannedLot === form.data.lot_code && scannedLot === receipt.putaway_lot;
    const locked = form.processing || form.pending || form.recorded;
    const locationInput = useRef(null);
    const inspection = receipt.inspection;
    const lots = receipt.supplier_lots ?? [];
    const allocation = receipt.resolution?.batch_allocations;
    const releasedBatches = receipt.putaway_batches ?? [];
    const state = receipt.put_away_at
        ? 'Put away in MES'
        : receipt.intake_hold ? holdLabels[receipt.intake_hold]
        : receipt.can_put_away ? 'Ready for put-away'
        : inspection?.status === 'pending' ? 'Awaiting inspection'
        : inspection?.status === 'pass' && (!inspection.disposition || inspection.disposition === 'pending') ? '待质量签放'
        : 'Held for quality decision';
    return (
        <li className="py-3 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="font-semibold">
                        {receipt.supplier_code} · {receipt.delivery_no} / {receipt.delivery_line_no} · {receipt.material?.name ?? receipt.source_line?.material_code}
                    </p>
                    <p className="font-mono text-sm">
                        {receipt.putaway_lot} · 实到 {Number(receipt.received_qty)}
                        {receipt.expected_qty != null && ' / 应到 ' + Number(receipt.expected_qty)}
                        {receipt.resolution && ' · 放行 ' + Number(receipt.resolution.accepted_qty)}
                    </p>
                    {(receipt.purchase_line || receipt.source_line) && <p className="text-sm text-om-muted">
                        采购单 {receipt.purchase_line?.order_no ?? receipt.source_line?.order_no}
                        {(receipt.purchase_line?.line_no ?? receipt.source_line?.purchase_line_no) &&
                            ' / ' + (receipt.purchase_line?.line_no ?? receipt.source_line?.purchase_line_no)}
                    </p>}
                    {receipt.certificate_name && <p className="text-sm">{receipt.certificate_name} · {receipt.certificate_ref ?? '待补'}</p>}
                    {receipt.purchase_review_note && <p className="text-sm">采购核对 · {receipt.purchase_review_note}</p>}
                    {lots.map((batch, index) => (
                        <p className="text-sm" key={batch.reference}>
                            {batch.reference} · {Number(batch.quantity)}
                            {allocation && <> · 放行 {Number(allocation[index].accepted_qty)} · 隔离待核 {Number(allocation[index].held_qty)}</>}
                            {lots.length > 1 && can.receive && (!allocation || Number(allocation[index].accepted_qty) > 0) && (
                                <a className="ml-2 text-om-accent" target="_blank" rel="noreferrer" href={route + '/' + receipt.id + '/label?batch=' + index}>放行批次标签</a>
                            )}
                            {allocation?.[index]?.held_lot_id && can.receive && (
                                <a className="ml-2 text-om-accent" target="_blank" rel="noreferrer" href={route + '/' + receipt.id + '/label?part=held&batch=' + index}>隔离批次标签</a>
                            )}
                        </p>
                    ))}
                </div>
                <span className="text-sm text-om-muted">
                    {__(state)}
                    {receipt.location && ' · ' + receipt.location.code}
                    {receipt.put_away_at &&
                        (receipt.erp_synced ? ' · ERP 回读已匹配 ' + receipt.erp_reference : ' · ERP 回读待核对')}
                    {['reject', 'return_to_supplier', 'scrap', 'quarantine'].includes(inspection?.disposition) &&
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
                    {can.inspect && inspection && (
                        <Link href={'/operator/inspections/' + inspection.id}>{__('Open inspection')}</Link>
                    )}
                    {can.receive && receipt.putaway_lot && (
                        <a target="_blank" rel="noreferrer" href={route + '/' + receipt.id + '/label'}>
                            {__('Receiving batch label')}
                        </a>
                    )}
                </div>
            </div>
            <ReviewControls receipt={receipt} can={can} purchaseLines={purchaseLines} filter={filter} />
            {can.receive && receipt.can_put_away && (
                <form
                    className="flex flex-wrap gap-3 items-end"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.submit(route + '/' + receipt.id + '/put-away', (v) => ({
                            location_code: v.location_code,
                            lot_code: verifiedLot ? scannedLot : v.lot_code,
                            serials: v.serials.split(/\s+/).filter(Boolean),
                            serials_by_lot: receipt.material?.tracking_type === 'serial' && lots.length > 1
                                ? releasedBatches.map((batch) => (v.batchSerials[batch.reference] ?? '').split(/\s+/).filter(Boolean))
                                : [],
                        }));
                    }}
                >
                    <StationDraftStatus form={form} />
                    {!verifiedLot && (
                        <Field
                            label="Receiving batch barcode"
                            value={form.data.lot_code}
                            required
                            maxLength={100}
                            readOnly={locked}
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
                        readOnly={locked}
                        error={form.errors.location_code}
                        onChange={(event) => form.setData('location_code', event.target.value)}
                    />
                    {receipt.material?.tracking_type === 'serial' && lots.length <= 1 && (
                        <label>
                            零件序列号（逐件扫码）
                            <textarea
                                className="form-input w-full"
                                required
                                value={form.data.serials}
                                readOnly={locked}
                                onChange={(e) => form.setData('serials', e.target.value)}
                            />
                        </label>
                    )}
                    {receipt.material?.tracking_type === 'serial' && lots.length > 1 && releasedBatches.map((batch) => (
                        <label key={batch.reference}>
                            {batch.reference}序列号
                            <textarea className="form-input w-full" required readOnly={locked} value={form.data.batchSerials[batch.reference] ?? ''}
                                onChange={(event) => form.setData('batchSerials', { ...form.data.batchSerials, [batch.reference]: event.target.value })} />
                        </label>
                    ))}
                    {Object.keys(form.errors).length > 0 && (
                        <p role="alert" className="text-om-blocked">
                            {Object.values(form.errors).flat().join(' ')}
                        </p>
                    )}
                    <Button type="submit" loading={form.processing} disabled={form.recorded}>
                        {__('Confirm put-away')}
                    </Button>
                </form>
            )}
        </li>
    );
}

Receiving.layout = (page) => <OperatorLayout>{page}</OperatorLayout>;
