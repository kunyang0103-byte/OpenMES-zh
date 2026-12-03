import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { useRef, useState } from 'react';
import OperatorLayout from '../../../layouts/OperatorLayout';

const route = '/operator/receiving/opening-stock';
const panel = 'rounded-om border border-om-line bg-om-card p-5 space-y-4';
const states = { pending: '待核', frozen: '已核清 · 冻结', cleared: '已核清 · 已放行' };
const documentStates = { posted: '已入库', cancelled: '已冲销', draft: '草稿' };
const lotStates = { received: '待放行', quarantine: '已冻结', consumed: '已领完', rejected: '已拒收', expired: '已过期' };
const empty = {
    source_reference: '', source_row: '', review_id: null, material_code: '', revision: '', location_code: '',
    lot_number: '', serial_labels: '', original_label: '', quantity: '', quality_state: 'pending', no_revision: false,
    quality_reference: '', notes: '',
};

function Details({ data, unit }) {
    const entries = [
        ['盘点来源', `${data.source_reference} / ${data.source_row}`], ['核对状态', states[data.quality_state]],
        ['物料编码', data.material_code], ['版本', data.no_revision ? '无版本' : data.revision], ['库位编码', data.location_code],
        ['实点数量', data.quantity == null ? null : `${Number(data.quantity)} ${unit ?? ''}`],
        ['原批号', data.lot_number], ['原序列号', data.serial_labels], ['原标签', data.original_label],
        ['已有质量依据', data.quality_reference], ['备注', data.notes],
    ];

    return (
        <dl className="grid grid-cols-1 gap-x-5 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
            {entries.map(([label, value]) => (
                <div key={label} className="min-w-0">
                    <dt className="text-sm text-om-muted">{label}</dt>
                    <dd className="whitespace-pre-wrap break-words">{value ?? '—'}</dd>
                </div>
            ))}
        </dl>
    );
}

function Field({ name, label, value, change, multiline = false, ...props }) {
    const Control = multiline ? 'textarea' : 'input';

    return (
        <label className="block min-w-0">
            <span className="mb-1 block text-sm font-semibold">{label}</span>
            <Control className="form-input w-full" name={name} value={value ?? ''} onChange={(event) => change(name, event.target.value)} {...props} />
        </label>
    );
}

export default function OpeningStock() {
    const { filters, records, preview, canClear, canReceive, errors = {} } = usePage().props;
    const form = useForm({ ...empty, ...(preview?.data ?? {}) });
    const [previewCurrent, setPreviewCurrent] = useState(Boolean(preview));
    const [confirming, setConfirming] = useState(false);
    const formRef = useRef(null);
    const messages = [...new Set(Object.values(errors))];
    const busy = form.processing || confirming;
    const reviewing = Boolean(form.data.review_id);
    const resolved = form.data.quality_state !== 'pending';
    const activePreview = previewCurrent ? preview : null;

    function change(name, value) {
        setPreviewCurrent(false);
        form.setData(name, value);
    }

    function review(count) {
        form.setData({ ...empty, ...count.initial_count, review_id: count.id, quality_state: 'cleared', quality_reference: '' });
        setPreviewCurrent(false);
        formRef.current?.scrollIntoView({ block: 'start' });
        formRef.current?.focus({ preventScroll: true });
    }

    function confirm() {
        router.post(`${route}/confirm`, { token: activePreview.token }, {
            onStart: () => setConfirming(true),
            onFinish: () => setConfirming(false),
            onSuccess: () => {
                form.setData({ ...empty });
                setPreviewCurrent(false);
            },
        });
    }

    const field = (name, label, props = {}) => <Field name={name} label={label} change={change} value={form.data[name]} {...props} />;

    return (
        <div className="mx-auto max-w-6xl space-y-5 px-3 pb-6">
            <Head title="期初物料库存" />
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">期初物料库存</h1>
                {canReceive && <Link href="/operator/receiving" className="text-om-accent">扫码收货</Link>}
            </div>
            {messages.length > 0 && (
                <ul role="alert" className="list-disc rounded-om border border-om-blocked p-3 pl-8 text-om-blocked">
                    {messages.map((message) => <li key={message}>{message}</li>)}
                </ul>
            )}
            <form ref={formRef} tabIndex={-1} className={panel} onSubmit={(event) => {
                event.preventDefault();
                form.post(`${route}/preview`, { preserveScroll: true, onSuccess: () => setPreviewCurrent(true) });
            }}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-lg font-semibold">{reviewing ? '复核盘点记录' : '登记盘点记录'}</h2>
                    {reviewing && <Button type="button" variant="secondary" disabled={busy} onClick={() => {
                        form.setData({ ...empty });
                        setPreviewCurrent(false);
                    }}>取消复核</Button>}
                </div>
                <fieldset disabled={busy} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {field('source_reference', '盘点来源编号', { maxLength: 100, required: true, readOnly: reviewing })}
                    {field('source_row', '来源行号', { maxLength: 80, required: true, readOnly: reviewing })}
                    <label className="block">
                        <span className="mb-1 block text-sm font-semibold">核对状态</span>
                        <select className="form-input w-full" value={form.data.quality_state} disabled={reviewing} onChange={(event) => change('quality_state', event.target.value)}>
                            {Object.entries(states).filter(([key]) => key !== 'cleared' || canClear).map(([key, text]) => (
                                <option key={key} value={key}>{text}</option>
                            ))}
                        </select>
                    </label>
                    {field('material_code', '物料编码', { maxLength: 100, required: resolved })}
                    <div>
                        {field('revision', '版本', { maxLength: 80, required: resolved && !form.data.no_revision, disabled: form.data.no_revision })}
                        <label className="mt-1.5 flex items-center gap-2 text-sm">
                            <input type="checkbox" checked={form.data.no_revision} onChange={(event) => {
                                setPreviewCurrent(false);
                                form.setData({ ...form.data, no_revision: event.target.checked, revision: '' });
                            }} />
                            已核实无版本
                        </label>
                    </div>
                    {field('location_code', '库位编码', { maxLength: 100, required: resolved })}
                    {field('lot_number', '原批号', { maxLength: 100 })}
                    {field('quantity', '实点数量（物料库存单位）', { type: 'number', min: resolved ? 0.001 : 0, max: 99999999.999, step: 0.001, required: resolved })}
                    {field('original_label', '原标签', { maxLength: 500, required: resolved })}
                    {field('serial_labels', '原序列号（每行一个）', { multiline: true, rows: 3, maxLength: 10000 })}
                    {field('quality_reference', '已有质量依据（放行或冻结记录）', { multiline: true, rows: 3, maxLength: 500, required: resolved })}
                    {field('notes', '备注', { multiline: true, rows: 3, maxLength: 500 })}
                </fieldset>
                <p className="text-sm text-om-muted">数量或质量状态核不清时选择「待核」，保留已知信息。待核和冻结数量不计入可领用库存。</p>
                <Button type="submit" loading={form.processing} disabled={confirming}>预览</Button>
            </form>
            {activePreview && (
                <section className={panel} aria-labelledby="opening-preview">
                    <h2 id="opening-preview" className="text-lg font-semibold">核对预览</h2>
                    {(activePreview.material || activePreview.location) && <p className="text-sm">{[
                        activePreview.material?.name, activePreview.warehouse, activePreview.location?.name,
                    ].filter(Boolean).join(' · ')}</p>}
                    <Details data={activePreview.data} unit={activePreview.material?.unit_of_measure} />
                    <Button type="button" loading={confirming} disabled={form.processing} onClick={confirm}>
                        {activePreview.data.quality_state === 'cleared' ? '确认登记并写入 MES 库存' : '确认登记盘点记录'}
                    </Button>
                </section>
            )}
            <section className={panel} aria-labelledby="opening-records">
                <h2 id="opening-records" className="text-lg font-semibold">盘点记录</h2>
                <form key={`${filters.reference ?? ''}/${filters.state ?? ''}`} className="flex flex-wrap items-end gap-3" onSubmit={(event) => {
                    event.preventDefault();
                    const values = new FormData(event.currentTarget);
                    router.get(route, Object.fromEntries([...values].filter(([, value]) => value)), { preserveState: true });
                }}>
                    <label>
                        <span className="mb-1 block text-sm">盘点来源编号</span>
                        <input className="form-input" name="reference" maxLength={100} defaultValue={filters.reference ?? ''} />
                    </label>
                    <label>
                        <span className="mb-1 block text-sm">核对状态</span>
                        <select className="form-input" name="state" defaultValue={filters.state ?? ''}>
                            <option value="">全部</option>
                            {Object.entries(states).map(([key, value]) => <option value={key} key={key}>{value}</option>)}
                        </select>
                    </label>
                    <Button type="submit" variant="secondary">筛选</Button>
                </form>
                {records.data.length === 0 && <p className="text-sm text-om-muted">没有匹配的盘点记录。</p>}
                <ul className="divide-y divide-om-line">
                    {records.data.map((count) => (
                        <li key={count.id} className="py-3">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <details className="min-w-0 flex-1">
                                    <summary className="cursor-pointer break-words font-semibold">
                                        {count.source_reference} / {count.source_row} · {states[count.quality_state]}
                                        {count.document && ` · ${count.document.document_no}（${documentStates[count.document.status]}）`}
                                    </summary>
                                    <div className="mt-3 space-y-3">
                                        <p className="text-sm text-om-muted">登记 {count.recorded_by} · {new Date(count.created_at).toLocaleString()}</p>
                                        <Details data={count.initial_count} unit={count.initial_unit} />
                                        {count.reviewed_at && <p className="text-sm text-om-muted">核清 {count.reviewed_by} · {new Date(count.reviewed_at).toLocaleString()}</p>}
                                        {count.review_count && <Details data={count.review_count} unit={count.review_unit} />}
                                        {count.lot && <p className="break-words">
                                            MES 批次码 {count.lot.lot_number}
                                            {lotStates[count.lot.status] && ` · ${lotStates[count.lot.status]}`}
                                        </p>}
                                    </div>
                                </details>
                                {canClear && count.quality_state !== 'cleared' && <Button type="button" variant="secondary" disabled={busy} onClick={() => review(count)}>复核</Button>}
                            </div>
                        </li>
                    ))}
                </ul>
                {(records.prev_page_url || records.next_page_url) && (
                    <nav className="flex gap-4 text-om-accent" aria-label="盘点记录分页">
                        {records.prev_page_url && <Link href={records.prev_page_url} preserveState>上一页</Link>}
                        {records.next_page_url && <Link href={records.next_page_url} preserveState>下一页</Link>}
                    </nav>
                )}
            </section>
        </div>
    );
}

OpeningStock.layout = (page) => <OperatorLayout>{page}</OperatorLayout>;
