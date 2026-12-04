import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import { apiGet } from '../../../lib/http';
import Action, { choice, field, input, option, panel, reason, url } from './ActionForm';

function linesFor(revisionId, revisions, lines) {
    const revision = revisions.find((row) => String(row.id) === revisionId);
    const allowed = new Set(revision ? revision.line_ids : revisions.flatMap((row) => row.line_ids));
    return lines.filter((line) => allowed.has(line.id));
}

function initialPlan(revisions, lines) {
    const revision_id = revisions.length === 1 ? String(revisions[0].id) : '';
    const available = linesFor(revision_id, revisions, lines);
    return {
        order_no: '',
        revision_id,
        sales_line_id: '',
        splits: [{ line_id: available.length === 1 ? String(available[0].id) : '', quantity: '' }],
        area: 'setup',
    };
}

export function CreateWorkOrderPlan({ revisions, lines }) {
    const form = useForm(initialPlan(revisions, lines));
    const [salesOrder, setSalesOrder] = useState('');
    const [salesLines, setSalesLines] = useState([]);
    const [message, setMessage] = useState('');
    const [reading, setReading] = useState(false);
    const total = form.data.splits.reduce((sum, split) => sum + Number(split.quantity), 0);
    const selectedSales = salesLines.find((line) => String(line.id) === form.data.sales_line_id);
    const selectedRevision = revisions.find((row) => String(row.id) === form.data.revision_id);
    const available = linesFor(form.data.revision_id, revisions, lines);
    const occupied = (line, index) => form.data.splits.some((row, i) => i !== index && row.line_id === String(line.id));
    const salesLabel = (line) => `${line.order_no}/${line.line_no} · ${line.revision_label} · 计划余量 ${line.remaining} 台`;

    function chooseRevision(revisionId, salesLineId = '') {
        const availableLines = linesFor(revisionId, revisions, lines);
        const known = new Set(availableLines.map((line) => String(line.id)));
        form.setData((data) => ({
            ...data,
            revision_id: revisionId,
            sales_line_id: salesLineId,
            splits: data.splits.map((row, i) => ({
                ...row,
                line_id: i === 0 && data.splits.length === 1 && availableLines.length === 1 ? String(availableLines[0].id)
                    : known.has(row.line_id) ? row.line_id : '',
            })),
        }));
    }

    function chooseSales(line) {
        if (line) {
            chooseRevision(String(line.revision_id), String(line.id));
        } else {
            form.setData('sales_line_id', '');
        }
    }

    function clearSales() {
        setSalesLines([]);
        setMessage('');
        form.setData('sales_line_id', '');
    }

    async function readSalesLines() {
        if (reading || !salesOrder.trim()) return;
        setReading(true);
        setMessage('');
        try {
            const params = new URLSearchParams({ order_no: salesOrder.trim() });
            const response = await apiGet(url + '/sales-lines?' + params);
            if (!response.ok) throw new Error();
            const rows = (await response.json()).flatMap((line) => {
                const revision = revisions.find((row) => row.id === line.revision_id);
                return revision ? [{ ...line, revision_label: revision.label }] : [];
            });
            const known = rows.find((line) => String(line.id) === form.data.sales_line_id);
            setSalesLines(rows);
            chooseSales(known ?? (rows.length === 1 ? rows[0] : null));
            if (rows.length === 0) setMessage('没有找到可下达的有效销售行。请核对销售单号，或清除该编号。');
        } catch {
            setMessage('销售行读取失败，请重试。');
        } finally {
            setReading(false);
        }
    }

    function setSplit(index, key, value) {
        form.setData('splits', form.data.splits.map((split, row) => row === index ? { ...split, [key]: value } : split));
    }

    function submit(event) {
        event.preventDefault();
        if (form.processing || reading || (salesOrder.trim() && !selectedSales)) return;
        const container = event.currentTarget.closest('details');
        form.post(url + '/create-order', {
            preserveScroll: true,
            onSuccess: () => {
                form.setData(initialPlan(revisions, lines));
                setSalesOrder('');
                setSalesLines([]);
                setMessage('');
                container?.removeAttribute('open');
            },
        });
    }

    return (
        <form className="space-y-3" onSubmit={submit} aria-busy={form.processing || reading}>
            <fieldset className="space-y-3" disabled={form.processing}>
                <div className="grid gap-3 sm:grid-cols-2">
                    <label>计划编号
                        <input className={input} required maxLength={form.data.splits.length > 1 ? 99 - Math.max(2, String(form.data.splits.length).length) : 100}
                            value={form.data.order_no} onChange={(event) => form.setData('order_no', event.target.value)} />
                    </label>
                    <div>
                        <label htmlFor="plan-sales-order">关联销售单号（选填）</label>
                        <div className="flex gap-2">
                            <input id="plan-sales-order" className={input} maxLength={80} disabled={reading} value={salesOrder} onChange={(event) => {
                                setSalesOrder(event.target.value);
                                clearSales();
                            }} onKeyDown={(event) => {
                                if (event.key === 'Enter' && salesOrder.trim()) {
                                    event.preventDefault();
                                    readSalesLines();
                                }
                            }} />
                            <Button className="shrink-0" type="button" variant="secondary" loading={reading}
                                disabled={reading || !salesOrder.trim()} onClick={readSalesLines}>{reading ? '正在查询' : '查询销售行'}</Button>
                        </div>
                    </div>
                    {message && <p className="sm:col-span-2 text-om-blocked" role="status">{message}</p>}
                    {salesLines.length > 0 && (salesLines.length === 1 ? (
                        <p className="sm:col-span-2">销售行 <strong>{salesLabel(salesLines[0])}</strong></p>
                    ) : (
                        <label className="sm:col-span-2">销售行
                            <select className={input} required disabled={reading} value={form.data.sales_line_id}
                                onChange={(event) => chooseSales(salesLines.find((line) => String(line.id) === event.target.value))}>
                                <option value="">请选择销售行</option>
                                {salesLines.map((line) => <option key={line.id} value={line.id}>{salesLabel(line)}</option>)}
                            </select>
                        </label>
                    ))}
                    {selectedRevision && (selectedSales || revisions.length === 1) ? (
                        <p className="sm:col-span-2">产品版本 <strong>{selectedRevision.label}</strong></p>
                    ) : (
                        <label className="sm:col-span-2">产品版本
                            <select className={input} required disabled={reading} value={form.data.revision_id}
                                onChange={(event) => chooseRevision(event.target.value)}>
                                <option value="">请选择已发布版本</option>
                                {revisions.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
                            </select>
                        </label>
                    )}
                </div>
                {form.data.splits.map((split, index) => {
                    const choices = available.filter((line) => !occupied(line, index));
                    return (
                        <div key={index} className="grid items-end gap-2 sm:grid-cols-[1fr_1fr_auto]">
                            {split.line_id && choices.length === 1 && form.data.splits.length === 1 ? (
                                <p className="py-2">生产线 <strong>{choices[0].name}</strong></p>
                            ) : (
                                <label>生产线
                                    <select className={input} required value={split.line_id} onChange={(event) => setSplit(index, 'line_id', event.target.value)}>
                                        <option value="">请选择生产线</option>
                                        {choices.map((line) => <option key={line.id} value={line.id}>{line.name}</option>)}
                                    </select>
                                </label>
                            )}
                            <label>计划台数
                                <input className={input} required type="number" min={1} max={999999} value={split.quantity}
                                    onChange={(event) => setSplit(index, 'quantity', event.target.value)} />
                            </label>
                            {form.data.splits.length > 1 && <Button type="button" variant="secondary"
                                onClick={() => form.setData('splits', form.data.splits.filter((_, i) => i !== index))}>移除此产线</Button>}
                        </div>
                    );
                })}
                {form.data.splits.length > available.length && <p role="status">所选版本只支持 {available.length} 条生产线，请移除多余的分线计划。</p>}
                <div className="flex flex-wrap items-center gap-3">
                    {available.length > 1 && <Button type="button" variant="secondary" disabled={form.data.splits.length >= available.length}
                        onClick={() => form.setData('splits', [...form.data.splits, { line_id: '', quantity: '' }])}>增加产线</Button>}
                    <p>共 {form.data.splits.length} 张工单，{total} 台</p>
                </div>
                {selectedSales && total > selectedSales.remaining && <p role="status" className="text-om-blocked">
                    超出销售行计划余量 {total - selectedSales.remaining} 台。仍可下达。
                </p>}
            </fieldset>
            <Button type="submit" loading={form.processing} disabled={form.processing || reading || Boolean(salesOrder.trim() && !selectedSales)}>
                {form.processing ? '正在下达' : '下达并接收'}
            </Button>
        </form>
    );
}

export function ManageWorkOrderPlan({ order, planning, canPlan, canRecordScrap, canReadMaterials, today }) {
    const fixed = { order_id: order.id };
    const [requestKey] = useState(planning.requestKey);
    const active = !['DONE', 'REJECTED', 'CANCELLED', 'CHANGE_HOLD'].includes(order.status);
    const unlaunched = Number(order.planned_qty) - planning.launched;
    const serial = (row) => row.serial_no || row.psn;
    const units = order.units.filter((unit) => serial(unit) && unit.status !== 'shipped');
    const decided = new Set(planning.decisions.map(serial));
    const scrapCandidates = units.filter((unit) => !decided.has(serial(unit)));
    const replaceable = planning.decisions.filter((decision) => !decision.replacement_requested_at);

    return (
        <>
            <section className={panel}>
                <h2 className="font-semibold">{planning.reference ? '计划 ' + planning.reference : '工单 ' + order.order_no}</h2>
                {planning.revision && <p>已锁定产品版本 {planning.revision}</p>}
                <p>可查看的工单 {planning.orders.length} 张 · 计划 {planning.target} 台 · 完成 {planning.produced} 台</p>
                {planning.warning && <p role="status" className="text-om-blocked">{planning.warning}</p>}
                <ul>{planning.orders.map((item) => <li key={item.id}>
                    <Link className="text-om-accent" href={`${url}?` + new URLSearchParams({ area: 'setup', order: item.order_no })}>{item.order_no}</Link>
                    {' · '}{item.line}{' · '}{Number(item.produced_qty)}/{Number(item.planned_qty)} 台
                </li>)}</ul>
                <div className="flex flex-wrap gap-4 text-om-accent">
                    <Link href={`/operator/work-order/${order.id}/traveler`}>查看工艺流程与记录</Link>
                    {canReadMaterials && <Link href={url + '?' + new URLSearchParams({ area: 'materials', order: order.order_no })}>查看工单领退料</Link>}
                </div>
            </section>
            {canPlan && active && unlaunched > 0 && <>
                <p className={panel}>本工单已上线 {planning.launched} 台，未上线 {unlaunched} 台。已上线整机继续作业或按企业流程处置。</p>
                <Action key={requestKey + '-reduce'} title="减少计划台数" action="adjust-plan" area="setup" collapsible retainOnClose
                    fixed={{ ...fixed, request_key: requestKey + '-reduce' }}
                    fields={[field('new_target', '减量后的计划台数', { type: 'number', min: planning.launched, max: Number(order.planned_qty) - 1, step: 1 }), reason]} />
                <Action key={requestKey + '-cancel'} title="取消剩余未上线台数" action="adjust-plan" area="setup" collapsible retainOnClose
                    fixed={{ ...fixed, request_key: requestKey + '-cancel', cancel_remaining: 1 }} fields={[reason]}>
                    <p>将取消 {unlaunched} 台未上线计划，已上线的 {planning.launched} 台继续作业。</p>
                </Action>
            </>}
            {canRecordScrap && scrapCandidates.length > 0 && <Action key={`scrap-${order.id}-${planning.decisions.length}`} title="登记企业已批准的报废" action="register-scrap" area="setup" collapsible
                fixed={fixed} fields={[choice('serial', '整机编号', scrapCandidates.map((unit) => option(serial(unit), serial(unit)))),
                    field('approval_reference', '批准单号或档案引用'), field('approved_by_name', '批准凭据所载批准人'),
                    field('approved_on', '批准日期', { type: 'date', initial: today }), reason]} />}
            {canPlan && active && replaceable.length > 0 && <Action key={`replace-${order.id}-${replaceable.length}`} title="授权同工单补投" action="authorize-replacement" area="setup" collapsible
                fixed={fixed} fields={[choice('serial', '已登记批准凭据的报废整机', replaceable.map((unit) => option(serial(unit), serial(unit) + ' · ' + unit.approval_reference)))]} />}
            {(planning.adjustments.length > 0 || planning.decisions.length > 0) && <details className={panel}>
                <summary className="cursor-pointer font-semibold">计划与报废记录</summary>
                {planning.adjustments.map((item, index) => <p key={index}>{item.created_at} · {item.prior_target} → {item.new_target} 台 · {item.reason}</p>)}
                {planning.decisions.map((item) => <p key={item.id}>
                    {serial(item)} · {item.approved_on} · {item.approval_reference} · {item.approved_by_name}
                    {' · '}{item.replacement_sn || item.replacement_psn || (item.replacement_requested_at ? '已授权，待新机上线' : '待计划补投')}
                </p>)}
            </details>}
        </>
    );
}
