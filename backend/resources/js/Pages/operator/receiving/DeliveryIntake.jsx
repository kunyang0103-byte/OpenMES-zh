import { Link, useForm, useRemember } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { useEffect, useRef, useState } from 'react';
import { receivingStateLabel } from './receivingState';

const route = '/operator/receiving';
const rowFields = {
    delivery_line_no: '', organization_code: '', order_no: '', purchase_line_no: '',
    material_code: '', material_revision: '', expected_qty: '', received_qty: '', supplier_lots: [],
};
const scanFields = ['supplier_code', 'delivery_no', 'delivery_line_no', 'order_no', 'material_code', 'expected_qty'];
const optionalScanFields = ['purchase_line_no', 'material_revision', 'organization_code', 'delivery_date'];
const valueOf = (value) => String(value ?? '').trim();
const hasDraft = (row) => Object.values(row).some((value) => Array.isArray(value) ? value.length : value !== '');

function Field({ label, inputRef, ...input }) {
    return (
        <label className="block min-w-0">
            <span className="block mb-1.5 text-sm font-semibold">{label}</span>
            <input ref={inputRef} className="form-input w-full py-2.5" autoComplete="off" {...input} />
        </label>
    );
}

function useLookup(path, query) {
    const [response, setResponse] = useState(null);
    useEffect(() => {
        if (!query) return;
        const controller = new AbortController();
        const timer = setTimeout(async () => {
            try {
                const result = await fetch(route + path + '?' + query, {
                    signal: controller.signal, headers: { Accept: 'application/json' },
                });
                if (!result.ok) throw new Error('Lookup failed');
                const data = await result.json();
                if (!controller.signal.aborted) setResponse({ query, data });
            } catch {
                if (!controller.signal.aborted) setResponse({ query, failed: true });
            }
        }, 250);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [path, query]);
    return query && response?.query === query ? response : null;
}

function purchaseDescription(row) {
    return [
        `${row.order_no} / ${row.line_no}`,
        row.organization_code,
        row.project_no && `项目 ${row.project_no}`,
        row.revision && `版本 ${row.revision}`,
        row.receivable ? `余 ${row.remaining_qty} ${row.material.unit_of_measure ?? ''}` : '当前不可收',
    ].filter(Boolean).join(' · ');
}

export default function DeliveryIntake({ filter }) {
    const form = useForm('receiving:delivery', {
        supplier_code: filter.supplier_code ?? '', delivery_no: filter.delivery_no ?? '', delivery_date: '', rows: [],
    });
    const [draft, setDraft] = useRemember(rowFields, 'receiving:delivery-row');
    const [source, setSource] = useRemember(null, 'receiving:delivery-row-source');
    const [editing, setEditing] = useRemember(null, 'receiving:editing-row');
    const [removed, setRemoved] = useState(null);
    const [code, setCode] = useState('');
    const [feedback, setFeedback] = useState(null);
    const [completed, setCompleted] = useState([]);
    const receiptQuantity = useRef(null);
    const rowNumber = useRef(null);
    const { rows } = form.data;
    const supplier = valueOf(form.data.supplier_code);
    const delivery = valueOf(form.data.delivery_no);
    const date = form.data.delivery_date;
    const lockedHeader = Boolean(source || rows.length);
    const currentResults = completed.filter((row) => row.supplier_code === supplier && row.delivery_no === delivery);
    const order = valueOf(draft.order_no);
    const material = valueOf(draft.material_code);
    const deliveryQuery = supplier && delivery && new URLSearchParams({ supplier_code: supplier, delivery_no: delivery }).toString();
    const purchaseQuery = supplier && order && material && new URLSearchParams({
        supplier_code: supplier, order_no: order, material_code: material,
    }).toString();
    const lookup = useLookup('/delivery', deliveryQuery);
    const purchase = useLookup('/intake/purchase-lines', purchaseQuery);
    const recorded = new Set([
        ...(lookup?.data?.recorded ?? []),
        ...currentResults.map((row) => row.delivery_line_no),
    ]);
    const electronicRows = lookup?.data?.rows ?? [];
    const candidates = (purchase?.data ?? []).filter((row) =>
        (!valueOf(draft.purchase_line_no) || row.line_no === valueOf(draft.purchase_line_no))
        && (!valueOf(draft.organization_code) || row.organization_code === valueOf(draft.organization_code))
        && (!valueOf(draft.material_revision) || row.revision === valueOf(draft.material_revision))
    );

    const inform = (message) => setFeedback({ message });
    const alert = (message) => setFeedback({ message, error: true });
    const clearDraft = () => {
        setDraft(rowFields);
        setSource(null);
        setEditing(null);
    };

    function loadDraft(row, header) {
        if (hasDraft(draft) || editing !== null) {
            alert('请先暂存或取消当前行，再读取另一行。');
            return false;
        }
        const fields = Object.fromEntries(Object.keys(rowFields).filter((key) => key !== 'supplier_lots')
            .map((key) => [key, valueOf(row[key])]));
        setDraft({ ...rowFields, ...fields });
        setSource(header);
        form.setData({ ...form.data, ...header });
        inform(`已带入送货行 ${fields.delivery_line_no}。请核点实到量和供应商批号。`);
        receiptQuantity.current?.focus();
        return true;
    }

    function scan(event) {
        event.preventDefault();
        try {
            const data = JSON.parse(code.trim());
            if (!scanFields.every((key) =>
                (key === 'expected_qty' ? ['string', 'number'].includes(typeof data?.[key]) : typeof data?.[key] === 'string')
                    && valueOf(data[key]))) {
                throw new Error('Missing delivery fields');
            }
            const scanned = Object.fromEntries([...scanFields, ...optionalScanFields].map((key) => [key, valueOf(data[key])]));
            const sameDelivery = supplier === scanned.supplier_code && delivery === scanned.delivery_no;
            if (rows.length && !sameDelivery) {
                alert('当前送货单有暂存行。请先提交当前整单，再扫描其他送货单。');
                return;
            }
            if (sameDelivery && form.data.delivery_date && scanned.delivery_date && form.data.delivery_date !== scanned.delivery_date) {
                alert('行码上的送货日期与当前单据不同，请核对实际送货日期。');
                return;
            }
            if (sameDelivery
                && (recorded.has(scanned.delivery_line_no) || rows.some((row) => row.delivery_line_no === scanned.delivery_line_no))) {
                alert(`送货行 ${scanned.delivery_line_no} 已暂存或已登记，请核对当前单据。`);
                return;
            }
            if (loadDraft(scanned, {
                supplier_code: scanned.supplier_code, delivery_no: scanned.delivery_no,
                delivery_date: scanned.delivery_date || (sameDelivery ? date : ''),
            })) {
                setCode('');
            }
        } catch {
            alert('行码须包含供应商、送货单号和行号、采购单号、物料与本行应到量。请重扫或按纸单录入。');
        }
    }

    function stage(event) {
        event.preventDefault();
        if (source && (source.supplier_code !== supplier || source.delivery_no !== delivery
            || (source.delivery_date && source.delivery_date !== date))) {
            alert('当前抬头与本行来源不同。请取消本行后重新读取。');
            return;
        }
        const row = Object.fromEntries(Object.entries(draft).map(([key, value]) => [key, key === 'supplier_lots' ? value : valueOf(value)]));
        if (recorded.has(row.delivery_line_no) || rows.some((item) => item.delivery_line_no !== editing && item.delivery_line_no === row.delivery_line_no)) {
            alert(`送货行 ${row.delivery_line_no} 已暂存或已登记，请核对行号。`);
            return;
        }
        if (candidates.length > 1) {
            alert('请按纸单核对并指定采购行。');
            return;
        }
        form.clearErrors();
        form.setData({ ...form.data, supplier_code: supplier, delivery_no: delivery,
            rows: editing === null ? [...rows, row] : rows.map((item) => item.delivery_line_no === editing ? row : item) });
        clearDraft();
        inform(`送货行 ${row.delivery_line_no} 已暂存。`);
        rowNumber.current?.focus();
    }

    function submitDelivery() {
        if (!rows.length || form.processing) return;
        if (hasDraft(draft) || editing !== null) {
            alert('当前行还有未暂存的内容。请先暂存或取消，再登记整张送货单。');
            return;
        }
        form.post(route + '/intake-delivery', {
            preserveScroll: true,
            onError: () => alert('整单未登记。核对标出的送货行后，可以再次提交。'),
            onSuccess: (page) => {
                const savedRows = new Set(rows.map((row) => row.delivery_line_no));
                const receipts = (page.props.receipts ?? []).filter((row) => row.supplier_code === supplier
                    && row.delivery_no === delivery && savedRows.has(row.delivery_line_no));
                if (receipts.length !== rows.length) {
                    alert('尚未取得整单收货记录。请查看送货单记录核对结果。');
                    return;
                }
                setCompleted(receipts);
                form.setData('rows', []);
                setRemoved(null);
                inform(`整单已登记 ${rows.length} 行。`);
            },
        });
    }

    function edit(row) {
        if (editing !== null || hasDraft(draft)) {
            alert('请先暂存或取消当前行，再修改其他行。');
            return;
        }
        setDraft(row);
        setEditing(row.delivery_line_no);
        receiptQuantity.current?.focus();
    }

    function remove(index) {
        const row = rows[index];
        setRemoved({ row, index, supplier, delivery, date });
        form.setData('rows', rows.filter((_, position) => position !== index));
        form.clearErrors();
        if (editing === row.delivery_line_no) clearDraft();
        inform(`已撤回送货行 ${row.delivery_line_no}。`);
    }

    function undo() {
        const { row, index } = removed;
        if (rows.some((item) => item.delivery_line_no === row.delivery_line_no)) {
            alert(`送货行 ${row.delivery_line_no} 已重新暂存。`);
            return;
        }
        form.setData('rows', [...rows.slice(0, index), row, ...rows.slice(index)]);
        form.clearErrors();
        setRemoved(null);
        inform(`已恢复送货行 ${row.delivery_line_no}。`);
    }

    function updateLot(index, patch) {
        setDraft({ ...draft, supplier_lots: draft.supplier_lots.map((lot, i) => i === index ? { ...lot, ...patch } : lot) });
    }

    function updateHeader(key, value) {
        if (key === 'delivery_date') {
            if (!source?.delivery_date) form.setData(key, value);
        } else if (!lockedHeader) {
            const changingDelivery = supplier && delivery && valueOf(form.data[key]) !== valueOf(value);
            form.setData({ ...form.data, [key]: value, delivery_date: changingDelivery ? '' : date });
            if (changingDelivery) setRemoved(null);
        }
    }

    function switchDelivery() {
        if (rows.length) return;
        clearDraft();
        form.clearErrors();
        form.setData({ supplier_code: '', delivery_no: '', delivery_date: '', rows: [] });
        setRemoved(null);
        inform('已清空当前送货单，请重新扫码或录入。');
    }

    const header = (key, label, props) => (
        <Field label={label} value={form.data[key]} onChange={(event) => updateHeader(key, event.target.value)} {...props} />
    );
    const field = (key, label, props) => (
        <Field label={label} value={draft[key]} onChange={(event) => setDraft({ ...draft, [key]: event.target.value })} {...props} />
    );

    return (
        <section className="rounded-om bg-om-card border border-om-line p-5 space-y-4">
            <h2 className="text-lg font-semibold">送货单核收</h2>
            <fieldset disabled={form.processing} className="space-y-4">
                <legend className="sr-only">核收送货单</legend>
                <form onSubmit={scan} className="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end">
                    <Field label="扫描送货行码" value={code} onChange={(event) => setCode(event.target.value)} />
                    <Button type="submit" variant="secondary" disabled={!code.trim()}>读取行码</Button>
                </form>
                <form onSubmit={stage} className="space-y-3">
                    <div className="grid gap-3 sm:grid-cols-3">
                        {header('supplier_code', '供应商编号', { required: true, maxLength: 80, readOnly: lockedHeader })}
                        {header('delivery_no', '送货单号', { required: true, maxLength: 80, readOnly: lockedHeader })}
                        {header('delivery_date', '送货日期', { type: 'date', readOnly: Boolean(source?.delivery_date) })}
                    </div>
                    {source && <p className="text-sm text-om-muted">当前行已关联 {source.supplier_code} / {source.delivery_no}。{rows.length
                        ? '要换单，请先提交或撤回已暂存行。' : '要换单，请取消本行并换单。'}</p>}
                    {supplier && delivery && (
                        <Link className="text-sm text-om-accent" href={route} preserveState preserveScroll
                            data={{ supplier_code: supplier, delivery_no: delivery }}>查看此送货单收货记录</Link>
                    )}
                    {lookup?.failed && <p role="alert" className="text-sm text-om-blocked">读取电子送货明细失败，请核对当前送货单。</p>}
                    {electronicRows.length > 0 && (
                        <ul className="divide-y divide-om-line rounded-om-sm border border-om-line px-3">
                            {electronicRows.map((row) => (
                                <li key={row.delivery_line_no} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                    <span>电子明细 {row.delivery_line_no} · {row.order_no}{row.purchase_line_no && ` / ${row.purchase_line_no}`} · {row.material_code} · 应到 {Number(row.expected_qty)}</span>
                                    {recorded.has(row.delivery_line_no) ? <span>已登记</span>
                                        : rows.some((item) => item.delivery_line_no === row.delivery_line_no) ? <span>已暂存</span>
                                            : <Button type="button" variant="secondary" onClick={() => loadDraft(row, {
                                                supplier_code: supplier, delivery_no: delivery, delivery_date: date,
                                            })}>带入本行</Button>}
                                </li>
                            ))}
                        </ul>
                    )}
                    <div className="grid gap-3 sm:grid-cols-3">
                        {field('delivery_line_no', '送货行号', { required: true, maxLength: 40, inputRef: rowNumber })}
                        {field('order_no', '采购单号', { required: true, maxLength: 80 })}
                        {field('material_code', '物料编码', { required: true, maxLength: 100 })}
                        {field('purchase_line_no', '采购行号（有则录入）', { maxLength: 40 })}
                        {field('expected_qty', '本行应到量', { required: true, type: 'number', min: '0.001', step: '0.001' })}
                        {field('received_qty', '本行实到量', { required: true, type: 'number', min: '0', step: '0.001', inputRef: receiptQuantity })}
                    </div>
                    <details>
                        <summary className="text-sm text-om-accent cursor-pointer">采购组织和物料版本</summary>
                        <div className="mt-2 grid gap-3 sm:grid-cols-2">
                            {field('organization_code', '采购组织编码', { maxLength: 40 })}
                            {field('material_revision', '物料版本', { maxLength: 80 })}
                        </div>
                    </details>
                    {purchase?.failed && <p role="alert" className="text-sm text-om-blocked">采购行查询失败，请核对纸单上的采购行号。</p>}
                    {purchase?.data && candidates.length === 0 && <p role="status" className="text-sm text-om-muted">当前来源信息未匹配采购行，登记后由采购核对。</p>}
                    {candidates.length === 1 && <p role="status" className="text-sm">已匹配 {purchaseDescription(candidates[0])}</p>}
                    {candidates.length > 1 && (
                        <div className="space-y-2">
                            <p className="text-sm font-semibold">选择纸单对应的采购行</p>
                            {candidates.map((row) => <Button key={row.id} type="button" variant="secondary" onClick={() => setDraft({
                                ...draft, purchase_line_no: row.line_no, organization_code: row.organization_code, material_revision: row.revision ?? '',
                            })}>{purchaseDescription(row)}</Button>)}
                        </div>
                    )}
                    {draft.supplier_lots.map((batch, index) => (
                        <div key={index} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                            <Field label="供应商批号" required maxLength={100} value={batch.reference}
                                onChange={(event) => updateLot(index, { reference: event.target.value })} />
                            <Field label="该批号实到量" type="number" min="0.001" step="0.001" required value={batch.quantity}
                                onChange={(event) => updateLot(index, { quantity: event.target.value })} />
                            <Button type="button" variant="secondary"
                                onClick={() => setDraft({ ...draft, supplier_lots: draft.supplier_lots.filter((_, i) => i !== index) })}>移除此批号</Button>
                        </div>
                    ))}
                    <div className="flex flex-wrap items-center gap-3">
                        <Button type="button" variant="secondary"
                            onClick={() => setDraft({ ...draft, supplier_lots: [...draft.supplier_lots, { reference: '', quantity: '' }] })}>添加供应商批号</Button>
                        <Button type="submit" variant="secondary" disabled={Boolean(purchaseQuery && !purchase)}>
                            {editing === null ? '暂存本行' : '保存本行修改'}
                        </Button>
                        {(editing !== null || hasDraft(draft)) && <Button type="button" variant="ghost" onClick={() => {
                            clearDraft();
                            inform('已取消本行录入。');
                        }}>取消本行录入</Button>}
                        {source && !rows.length && <Button type="button" variant="ghost" onClick={switchDelivery}>取消本行并换单</Button>}
                    </div>
                </form>

                {rows.length > 0 && (
                    <ul className="divide-y divide-om-line rounded-om-sm border border-om-line px-3" aria-label="待提交的送货行">
                        {rows.map((row, index) => {
                            const errors = Object.entries(form.errors).filter(([key]) => key.startsWith(`rows.${index}.`));
                            return <li key={row.delivery_line_no} className="py-2 text-sm">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span>行 {row.delivery_line_no} · {row.order_no}{row.purchase_line_no && ` / ${row.purchase_line_no}`} · {row.material_code} · 实到 {Number(row.received_qty)} / 应到 {Number(row.expected_qty)}</span>
                                    <div className="flex gap-2">
                                        <Button type="button" size="sm" variant="secondary" onClick={() => edit(row)} aria-label={`修改行 ${row.delivery_line_no}`}>修改</Button>
                                        <Button type="button" size="sm" variant="ghost" onClick={() => remove(index)} aria-label={`撤回行 ${row.delivery_line_no}`}>撤回</Button>
                                    </div>
                                </div>
                                {row.supplier_lots.length > 0 && <p className="text-om-muted">{row.supplier_lots.map((lot) => `${lot.reference} · ${lot.quantity}`).join(' / ')}</p>}
                                {errors.length > 0 && <p role="alert" className="text-om-blocked">{errors.map(([, error]) => error).flat().join(' ')}</p>}
                            </li>;
                        })}
                    </ul>
                )}
                {Object.entries(form.errors).filter(([key]) => !/^rows\.\d+\./.test(key)).map(([key, error]) => (
                    <p key={key} role="alert" className="text-sm text-om-blocked">{error}</p>
                ))}
                <div className="flex flex-wrap items-center gap-3">
                    {rows.length > 0 && <Button type="button" onClick={submitDelivery} loading={form.processing}>登记整单实收（{rows.length} 行）</Button>}
                    {removed && removed.supplier === supplier && removed.delivery === delivery && removed.date === date && (
                        <Button type="button" variant="secondary" onClick={undo}>恢复撤回的行 {removed.row.delivery_line_no}</Button>
                    )}
                    {feedback && <p role={feedback.error ? 'alert' : 'status'} className={feedback.error ? 'text-sm text-om-blocked' : 'text-sm text-om-muted'}>{feedback.message}</p>}
                </div>
            </fieldset>
            {currentResults.length > 0 && (
                <ul className="space-y-1" aria-label="本次登记结果">
                    {currentResults.map((row) => <li key={row.id} className="text-sm">
                        行 {row.delivery_line_no} · <a className="text-om-accent" href={`#receipt-${row.id}`}>{row.putaway_lot}</a> · {receivingStateLabel(row.receiving_state)}
                    </li>)}
                </ul>
            )}
        </section>
    );
}
