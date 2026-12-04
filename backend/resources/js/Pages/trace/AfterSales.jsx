import { Head, Link, router } from '@inertiajs/react';
import { useRef, useState } from 'react';

export default function AfterSales({ serial, trace }) {
    const [scan, setScan] = useState(serial);
    const [looking, setLooking] = useState(false);
    const input = useRef(null);
    return (
        <main className="mx-auto max-w-5xl space-y-6 px-4 py-8 text-om-ink">
            <Head title="售后整机追溯" />
            <header className="flex items-center justify-between gap-4">
                <h1 className="text-2xl font-semibold">售后整机追溯</h1>
                <Link href="/logout" method="post" as="button" className="text-om-muted">退出</Link>
            </header>
            <form onSubmit={(event) => {
                event.preventDefault();
                const code = scan.trim();
                if (!code || looking) return;
                router.get('/after-sales', { serial: code }, {
                    preserveState: true,
                    onStart: () => setLooking(true),
                    onFinish: () => {
                        setLooking(false);
                        input.current?.focus();
                        input.current?.select();
                    },
                });
            }} className="flex flex-wrap items-end gap-2">
                <label className="grid gap-1">
                    出厂 SN
                    <input ref={input} autoFocus required autoComplete="off" maxLength={255} value={scan} onChange={(event) => setScan(event.target.value)}
                        className="rounded-md border border-om-line bg-om-surface p-2 font-mono" />
                </label>
                <button disabled={looking} className="rounded-md bg-om-accent px-4 py-2 text-white">{looking ? '查询中…' : '查询'}</button>
            </form>
            {!looking && serial && !trace && <p role="status">{serial} · 未找到可查询的已发运整机。</p>}
            {!looking && trace && <>
                <section className="rounded-lg border border-om-line bg-om-surface p-4">
                    <h2 role="status" className="font-mono text-xl font-semibold">{trace.serial}</h2>
                    <p>{[trace.product, trace.order].filter(Boolean).join(' · ')}</p>
                </section>
                <TraceSection title="实际用料" rows={trace.materials} render={(row) => (
                    <><strong>{row.identifier}</strong> · {[row.material, row.name, row.lot_number, row.supplier_lot, row.parent].filter(Boolean).join(' · ')}
                    {' · '}{row.quantity}{row.unbound_at && <span> · 已拆下 {row.unbound_at}</span>}</>
                )}/>
                <TraceSection title="测试报告" rows={trace.tests} render={(test) => (
                    <><strong>{[test.step_no && '工序 '+test.step_no, test.run_key].filter(Boolean).join(' · ')}</strong>
                    {' · '}{test.verdict} · {test.tested_at}{test.evidence && <> · <a className="text-om-accent" href={test.evidence}>{test.filename ?? '下载原件'}</a></>}</>
                )}/>
                <TraceSection title="生产返工" rows={trace.reworks} render={(row) => (
                    <><strong>工序 {row.target_step} → 复测 {row.test_step}</strong> · {row.status} · {row.created_at}
                    <p>{row.reason}</p>{row.repair_notes && <p>{row.repair_notes}</p>}</>
                )}/>
                <section className="space-y-1">
                    <h2 className="text-lg font-semibold">发运记录</h2>
                    <p>{[trace.shipment?.shipment_no, trace.shipment?.erp_reference, trace.packing.pallet, trace.packing.carton, trace.shipped_at].filter(Boolean).join(' · ')}</p>
                </section>
            </>}
        </main>
    );
}

function TraceSection({ title, rows, render }) {
    return (
        <section className="space-y-2">
            <h2 className="text-lg font-semibold">{title}</h2>
            {rows.length ? <ul className="divide-y divide-om-line rounded-lg border border-om-line bg-om-surface">
                {rows.map((row) => <li key={row.id} className="p-3">{render(row)}</li>)}
            </ul> : <p className="text-om-muted">暂无记录</p>}
        </section>
    );
}
