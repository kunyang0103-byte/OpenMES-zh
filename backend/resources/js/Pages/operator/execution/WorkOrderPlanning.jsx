import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import { apiGet } from '../../../lib/http';
import Action, { choice, field, input, option, panel, reason, url } from './ActionForm';

function emptySplit(lines) {
    return { line_id: lines.length === 1 ? lines[0].value : '', quantity: '' };
}

export function CreateWorkOrderPlan({ revisions, lines }) {
    const form = useForm({
        order_no: '',
        revision_id: revisions.length === 1 ? revisions[0].value : '',
        sales_line_id: '',
        splits: [emptySplit(lines)],
        area: 'setup',
    });
    const [salesOrder, setSalesOrder] = useState('');
    const [salesLines, setSalesLines] = useState([]);
    const [message, setMessage] = useState('');
    const [reading, setReading] = useState(false);
    const total = form.data.splits.reduce((sum, split) => sum + Number(split.quantity), 0);
    const selectedSales = salesLines.find((line) => String(line.id) === form.data.sales_line_id);

    function clearSalesLine() {
        form.setData('sales_line_id', '');
        setSalesLines([]);
        setMessage('');
    }

    async function readSalesLines() {
        setReading(true);
        clearSalesLine();
        try {
            const params = new URLSearchParams({ order_no: salesOrder.trim(), revision_id: form.data.revision_id });
            const response = await apiGet(url + '/sales-lines?' + params);
            if (!response.ok) throw new Error('销售行读取失败，请核对销售单号。');
            const rows = await response.json();
            setSalesLines(rows);
            if (rows.length === 1) form.setData('sales_line_id', String(rows[0].id));
            if (!rows.length) setMessage('没有与当前产品版本匹配的有效销售行。');
        } catch (error) {
            setMessage(error.message);
        } finally {
            setReading(false);
        }
    }

    function setSplit(index, key, value) {
        form.setData('splits', form.data.splits.map((split, row) => row === index ? { ...split, [key]: value } : split));
    }

    return (
        <form className={panel} onSubmit={(event) => {
            event.preventDefault();
            form.post(url + '/create-order', { preserveScroll: true, onSuccess: () => {
                form.reset();
                setSalesOrder('');
                setSalesLines([]);
            } });
        }}>
            <h2 className="font-semibold">下达并接收工单</h2>
            <div className="grid gap-3 sm:grid-cols-2">
                <label>计划编号
                    <input className={input} required maxLength={form.data.splits.length > 1 ? 99 - Math.max(2, String(form.data.splits.length).length) : 100}
                        value={form.data.order_no} onChange={(event) => form.setData('order_no', event.target.value)} />
                </label>
                <label>产品版本
                    <select className={input} required disabled={reading} value={form.data.revision_id} onChange={(event) => {
                        clearSalesLine();
                        form.setData('revision_id', event.target.value);
                    }}>
                        <option value="">请选择</option>
                        {revisions.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                    </select>
                </label>
                <label>关联销售单号（选填）
                    <input className={input} maxLength={80} disabled={reading} value={salesOrder} onChange={(event) => {
                        setSalesOrder(event.target.value);
                        clearSalesLine();
                    }} onKeyDown={(event) => {
                        if (event.key === 'Enter' && salesOrder.trim() && form.data.revision_id) {
                            event.preventDefault();
                            readSalesLines();
                        }
                    }} />
                </label>
                <div className="flex items-end"><Button type="button" variant="secondary"
                    disabled={reading || !salesOrder.trim() || !form.data.revision_id} onClick={readSalesLines}>查询销售行</Button></div>
                {!!salesLines.length && <label className="sm:col-span-2">销售行
                    <select className={input} required value={form.data.sales_line_id} onChange={(event) => form.setData('sales_line_id', event.target.value)}>
                        <option value="">请选择</option>
                        {salesLines.map((line) => <option key={line.id} value={line.id}>{line.order_no}/{line.line_no} · 计划余量 {line.remaining} 台</option>)}
                    </select>
                </label>}
            </div>
            {message && <p role="status">{message}</p>}
            {form.data.splits.map((split, index) => (
                <div key={index} className="grid items-end gap-2 sm:grid-cols-[1fr_1fr_auto]">
                    <label>生产线
                        <select className={input} required value={split.line_id} onChange={(event) => setSplit(index, 'line_id', event.target.value)}>
                            <option value="">请选择</option>
                            {lines.map((line) => <option key={line.value} value={line.value}
                                disabled={form.data.splits.some((row, i) => i !== index && row.line_id === line.value)}>{line.label}</option>)}
                        </select>
                    </label>
                    <label>计划台数
                        <input className={input} required type="number" min={1} max={999999} value={split.quantity}
                            onChange={(event) => setSplit(index, 'quantity', event.target.value)} />
                    </label>
                    {form.data.splits.length > 1 && <Button type="button" variant="secondary"
                        onClick={() => form.setData('splits', form.data.splits.filter((_, i) => i !== index))}>移除此产线</Button>}
                </div>
            ))}
            <div className="flex flex-wrap items-center gap-3">
                <Button type="button" variant="secondary" disabled={form.data.splits.length >= lines.length}
                    onClick={() => form.setData('splits', [...form.data.splits, emptySplit(lines)])}>增加产线</Button>
                <p>共 {form.data.splits.length} 张工单，{total} 台</p>
            </div>
            {selectedSales && total > selectedSales.remaining && <p role="status" className="text-om-blocked">
                超出销售行计划余量 {total - selectedSales.remaining} 台。仍可下达。
            </p>}
            <Button type="submit" disabled={form.processing || reading || Boolean(salesOrder.trim() && !selectedSales)}>下达并接收</Button>
        </form>
    );
}

export function ManageWorkOrderPlan({ order, planning, canPlan, canRecordScrap, today }) {
    const fixed = { order_id: order.id };
    const active = !['DONE', 'REJECTED', 'CANCELLED', 'CHANGE_HOLD'].includes(order.status);
    const unlaunched = Number(order.planned_qty) - planning.launched;
    const serial = (row) => row.serial_no || row.psn;
    const units = order.units.filter((unit) => serial(unit) && unit.status !== 'shipped');
    const decided = new Set(planning.decisions.map(serial));
    const scrapCandidates = units.filter((unit) => !decided.has(serial(unit)));
    const replaceable = planning.decisions.filter((decision) => !decision.replacement_requested_at);

    return (
        <>
            {planning.reference && <section className={panel}>
                <h2 className="font-semibold">计划 {planning.reference}</h2>
                <p>可查看的工单 {planning.orders.length} 张 · 计划 {planning.target} 台 · 完成 {planning.produced} 台</p>
                {planning.warning && <p role="status" className="text-om-blocked">{planning.warning}</p>}
                <ul>{planning.orders.map((item) => <li key={item.id}>
                    <Link className="text-om-accent" href={`${url}?` + new URLSearchParams({ area: 'setup', order: item.order_no })}>{item.order_no}</Link>
                    {' · '}{item.line}{' · '}{Number(item.produced_qty)}/{Number(item.planned_qty)} 台
                </li>)}</ul>
            </section>}
            {canPlan && active && unlaunched > 0 && <>
                <p className={panel}>本工单已上线 {planning.launched} 台，未上线 {unlaunched} 台。已上线整机继续作业或按企业流程处置。</p>
                <Action key={planning.requestKey + '-reduce'} title="减少计划台数" action="adjust-plan" area="setup" collapsible
                    fixed={{ ...fixed, request_key: planning.requestKey + '-reduce' }}
                    fields={[field('new_target', '减量后的计划台数', { type: 'number', min: planning.launched, step: 1 }), reason]} />
                <Action key={planning.requestKey + '-cancel'} title="取消剩余未上线台数" action="adjust-plan" area="setup" collapsible
                    fixed={{ ...fixed, request_key: planning.requestKey + '-cancel', cancel_remaining: 1 }} fields={[reason]} />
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
