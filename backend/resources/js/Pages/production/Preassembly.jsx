import { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Button, InlineAlert } from '@openmes/ui';
import ShopfloorShell from '../../components/operator/ShopfloorShell';
import { randomId } from '../../lib/operatorHeartbeat';

const root = '/preassembly';
const field = 'rounded-om-sm border border-om-line bg-om-surface px-3 py-2 text-sm';
const card = 'space-y-3 rounded-om border border-om-line p-4';
const link = 'font-semibold text-om-accent hover:underline';
const states = { open: '生产及交接中', inspection: '待检', released: '可分配', rejected: '检验拒收' };

function Quantity({ value, change, max = 9999 }) {
    return <label>数量 <input className={`${field} w-24`} type="number" required min="1" max={max} value={value} onChange={(e) => change(e.target.value)} /></label>;
}

function CreateBatch({ order, demand, locations, catalog = [] }) {
    const [request] = useState(randomId);
    const form = useForm({ request_id: request, quantity: '', location: '', option: '', ...(demand ? {
        target_order: order.id, release: demand.release, step: demand.step, feeder: demand.feeder.key,
    } : {}) });
    return (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); form.post(`${root}/batches`); }}>
            {!demand && (
                <label>预装件 <select className={field} required value={form.data.option} onChange={(e) => form.setData('option', e.target.value)}>
                    <option value="">选择编码、版本和支线</option>
                    {catalog.map((option) => <option key={option.option} value={option.option}>{option.item_code} · {option.revision} · {option.station_name}{option.requires_quality ? ' · 待检' : ''}</option>)}
                </select></label>
            )}
            <label>交接位 <select className={field} required value={form.data.location} onChange={(e) => form.setData('location', e.target.value)}>
                <option value="">选择交接位</option>
                {locations.map((location) => <option key={location.id} value={location.id}>{location.code} · {location.name}</option>)}
            </select></label>
            <Quantity value={form.data.quantity} max={demand ? Math.min(demand.shortage - demand.scheduled, 9999) : 9999} change={(value) => form.setData('quantity', value)} />
            <Button type="submit" disabled={form.processing || !locations.length || (!demand && !catalog.length)}>下达预装批次</Button>
        </form>
    );
}

function Allocation({ order, demand, batch, from }) {
    const [request, setRequest] = useState(randomId);
    const form = useForm({ quantity: '', reason: '', batch: batch.id, from: from?.id || '', ...(demand ? {
        target_order: order.id, release: demand.release, step: demand.step, feeder: demand.feeder.key,
    } : {}) });
    const max = Math.min(from?.remaining_qty ?? batch.available, demand?.shortage ?? Number.MAX_SAFE_INTEGER, 9999);
    return (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => {
            e.preventDefault();
            form.transform((data) => ({ ...data, request_id: request }));
            form.post(`${root}/allocations`, {
                preserveScroll: true, onSuccess: () => { form.reset('quantity', 'reason'); setRequest(randomId()); },
            });
        }}>
            <Quantity value={form.data.quantity} max={max} change={(value) => form.setData('quantity', value)} />
            <label>调配原因 <input className={field} required maxLength={1500} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} /></label>
            <Button type="submit" disabled={form.processing || max < 1}>{from ? (demand ? '确认跨单调配' : '归还至可分配库存') : '确认预留'}</Button>
        </form>
    );
}

function Receive({ batch }) {
    const form = useForm({ serial: '' });
    return (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => {
            e.preventDefault();
            form.post(`${root}/batches/${batch.id}/receive`, { preserveScroll: true, onSuccess: () => form.reset() });
        }}>
            <label>支线完工件码 <input className={field} maxLength={100} autoComplete="off" required value={form.data.serial} onChange={(e) => form.setData('serial', e.target.value)} /></label>
            <Button type="submit" disabled={form.processing}>登记交接</Button>
        </form>
    );
}

function Inspect({ batch }) {
    const form = useForm({ note: '', passed: '' });
    return (
        <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => {
            e.preventDefault();
            form.post(`${root}/batches/${batch.id}/inspect`, { preserveScroll: true });
        }}>
            <label>检验结果 <select className={field} required value={form.data.passed} onChange={(e) => form.setData('passed', e.target.value)}>
                <option value="">选择结果</option><option value="1">合格放行</option><option value="0">拒收</option>
            </select></label>
            <label>检验依据或原因 <input className={field} maxLength={1500} required value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} /></label>
            <Button type="submit" disabled={form.processing}>签署检验结果</Button>
        </form>
    );
}

function Pagination({ collection }) {
    return <div className="flex gap-3 text-sm">
        {collection.prev_page_url && <Link className={link} href={collection.prev_page_url}>上一页</Link>}
        {collection.next_page_url && <Link className={link} href={collection.next_page_url}>下一页</Link>}
    </div>;
}

function Demand({ order, demand, locations, canPlan, canCreate }) {
    const { feeder, batches } = demand;
    const url = `${root}?${new URLSearchParams({ work_order: order.id, release: demand.release, step: demand.step, feeder: feeder.key })}`;
    return (
        <section className={card}>
            <h2 className="font-semibold">{demand.label} · {feeder.label} · 工单锁版 {demand.version}</h2>
            <p>{feeder.item_code} · {feeder.revision}版 · 每台 {feeder.quantity} 件{feeder.requires_quality && ' · 需独立检验'}</p>
            <p>剩余需求 {demand.demand} 件 · 已预留 {demand.reserved} 件 · 支线已排产 {demand.scheduled} 件 · 预留缺口 {demand.shortage} 件</p>
            {canPlan && demand.shortage > 0 && !demand.selected && <Link className={link} href={url}>办理排产和库存预留</Link>}
            {canCreate && demand.selected && demand.shortage > demand.scheduled && <CreateBatch order={order} demand={demand} locations={locations} />}
            {canPlan && demand.selected && demand.shortage > 0 && (batches.length > 0 ? batches.map((batch) => (
                <details className="border-t border-om-line pt-3" key={batch.id}>
                    <summary>批次 {batch.code} · 交接位 {batch.location} · 可预留 {batch.available} 件</summary>
                    {batch.available > 0 && <div className="py-3"><Allocation order={order} demand={demand} batch={batch} /></div>}
                    {batch.reservations.map((from) => <div key={from.id} className="space-y-2 py-3">
                        <p>调出工单 {from.order_no} · 可调出 {from.remaining_qty} 件</p>
                        <Allocation order={order} demand={demand} batch={batch} from={from} />
                    </div>)}
                </details>
            )) : <p>暂无合格库存可预留。</p>)}
        </section>
    );
}

function Batch({ batch, canReceive, canInspect, canPlan }) {
    const reservations = new Map(batch.reservations.map((row) => [row.id, `${row.order_no} · 锁版 ${row.version} · 工序 ${row.step_no} / ${row.feeder_key}`]));
    return (
        <>
            <section className={card}>
                <h2 className="font-semibold">批次 {batch.code}</h2>
                <p>{batch.item} · {batch.revision}版 · {states[batch.status]} · 交接位 {batch.location}</p>
                <p>已交接 {batch.received} / {batch.planned_qty} 件 · 可分配 {batch.available} 件</p>
                <Link className={link} href={`/operator/work-order/${batch.work_order_id}/traveler`}>支线工单及原料作业记录</Link>
                {canReceive && batch.status === 'open' && <Receive batch={batch} />}
                {canInspect && batch.status === 'inspection' && <Inspect batch={batch} />}
                {batch.inspected_at && <p>检验时间 {batch.inspected_at} · {batch.inspection_note}</p>}
            </section>
            <section className={card}>
                <h2 className="font-semibold">预装件码</h2>
                {batch.parts.data.length === 0 && <p>等待支线完工交接。</p>}
                <ul className="space-y-2">
                    {batch.parts.data.map((part) => <li key={part.code} className="flex flex-wrap gap-3">
                        <Link className={link} href={`${root}?code=${encodeURIComponent(part.code)}`}>{part.code}</Link>
                        <span>{part.serial_no || part.psn}</span><span>{part.detached_at ? '已拆下' : part.bound_at ? '已并入' : '待并入'}</span>
                        <a className={link} href={`${root}/labels/${part.code}`} target="_blank" rel="noreferrer">打开条码</a>
                    </li>)}
                </ul>
                <Pagination collection={batch.parts} />
            </section>
            <section className={card}>
                <h2 className="font-semibold">预留与调配记录</h2>
                {batch.reservations.map((row) => <div className="space-y-2" key={row.id}>
                    <Link className={link} href={`${root}?work_order=${row.order_id}`}>{reservations.get(row.id)}</Link> · 剩余 {row.remaining_qty} 件
                    {canPlan && row.remaining_qty > 0 && <Allocation batch={batch} from={row} />}
                </div>)}
                {batch.events.data.length === 0 && <p>暂无预留或调配记录。</p>}
                <ul className="space-y-2">
                    {batch.events.data.map((event) => <li key={event.id} className="border-t border-om-line pt-2">
                        {(event.from_reservation_id ? reservations.get(event.from_reservation_id) || '工单预留' : '可分配库存')}
                        {' → '}{(event.to_reservation_id ? reservations.get(event.to_reservation_id) || '工单预留' : '可分配库存')}
                        {' · '}{event.quantity} 件 · {event.actor} · {event.created_at} · {event.reason}
                    </li>)}
                </ul>
                <Pagination collection={batch.events} />
            </section>
        </>
    );
}

export default function Preassembly() {
    const p = usePage().props;
    const [term, setTerm] = useState(p.code);
    const title = p.order ? `通用预装 · ${p.order.order_no}` : '通用预装排产与库存';
    return (
        <main className="mx-auto max-w-5xl space-y-4 p-4 sm:p-6">
            <Head title={title} />
            <nav className="flex gap-4"><Link className={link} href={p.back}>返回工单</Link>{(p.batch || p.order || p.code) && <Link className={link} href={root}>查看预装库存</Link>}</nav>
            <h1 className="text-2xl font-semibold">{title}</h1>
            {Object.values(p.errors || {}).map((error, index) => <InlineAlert key={index} severity="error">{error}</InlineAlert>)}
            <form className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); router.get(root, { code: term }); }}>
                <label>追溯预装件码 <input className={field} autoComplete="off" required maxLength={32} value={term} onChange={(e) => setTerm(e.target.value)} /></label>
                <Button type="submit">查询去向与来源</Button>
            </form>
            {p.code && (p.trace ? <section className={card}>
                <h2 className="font-semibold">{p.trace.code}</h2>
                <p>批次 {p.trace.batch_id ? <Link className={link} href={`${root}?batch=${p.trace.batch_id}`}>{p.trace.batch}</Link> : p.trace.batch}</p>
                {p.trace.source && <p>原料及支线作业记录 · <Link className={link} href={p.trace.source.url}>{p.trace.source.order_no} / {p.trace.source.serial_no || p.trace.source.psn}</Link></p>}
                {p.trace.destination && <p>{p.trace.detached_at ? '原并入设备' : '实际去向'} · <Link className={link} href={p.trace.destination.url}>{p.trace.destination.order_no} / {p.trace.destination.serial_no || p.trace.destination.psn}</Link> · 工序 {p.trace.step} · {p.trace.bound_at}</p>}
                {p.trace.detached_at && <p>已拆下 · {p.trace.decision === 'rejected' ? '质量已判隔离' : '待质量判定'} · {p.trace.detached_at}</p>}
                {!p.trace.destination && <p>{p.trace.bound ? '已并入 · 去向受工单权限限制' : '尚未并入主线'}</p>}
            </section> : <p>未找到可查阅的预装件码。</p>)}
            {p.batches && p.canCreate && <section className={card}>
                <h2 className="font-semibold">备库排产</h2>
                <CreateBatch catalog={p.catalog} locations={p.locations} />
                {p.catalog.length === 0 && <p>暂无已确认的通用预装工艺。</p>}
            </section>}
            {p.order && !p.batch && p.demands.length === 0 && <p>此工单没有已锁定的通用预装需求。</p>}
            {p.demands.map((demand) => <Demand key={`${demand.release}-${demand.step}-${demand.feeder.key}-${demand.selected}`} order={p.order} demand={demand} locations={p.locations} canPlan={p.canPlan} canCreate={p.canCreate} />)}
            {p.batch && <Batch batch={p.batch} canReceive={p.canReceive} canInspect={p.canInspect} canPlan={p.canPlan} />}
            {p.batches && <section className={card}>
                <h2 className="font-semibold">预装批次</h2>
                {!p.batches.data.length && <p>暂无预装批次。</p>}
                <ul className="divide-y divide-om-line">
                    {p.batches.data.map((batch) => <li className="flex flex-wrap justify-between gap-2 py-3" key={batch.id}>
                        <Link className={link} href={`${root}?batch=${batch.id}`}>{batch.item} · {batch.revision}版 · {batch.code}</Link>
                        <span>{states[batch.status]} · {batch.location} · 可分配 {batch.available} 件</span>
                    </li>)}
                </ul>
                <Pagination collection={p.batches} />
            </section>}
        </main>
    );
}

Preassembly.layout = (page) => <ShopfloorShell>{page}</ShopfloorShell>;
