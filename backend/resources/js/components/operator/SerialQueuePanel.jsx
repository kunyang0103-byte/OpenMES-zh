import { Link } from '@inertiajs/react';

export default function SerialQueuePanel({ desk, loading }) {
    if (!desk) return <div className="p-5 text-sm text-om-muted">{loading || '正在读取工单…'}</div>;
    const materials = '/operator/execution?area=materials&order=' + encodeURIComponent(desk.order_no);
    return (
        <div className="flex min-h-0 flex-col overflow-auto p-5 gap-4">
            <header>
                <h2 className="text-xl font-semibold font-mono">{desk.order_no}</h2>
                <p className="mt-1 text-sm text-om-muted">
                    {desk.product} · 已完工 {desk.done} / {desk.planned} 台
                </p>
            </header>
            {desk.tasks.length > 0 && (
                <section aria-label="本岗待办">
                    <h3 className="text-sm font-semibold mb-2">本岗待办</h3>
                    <ul className="divide-y divide-om-line">
                        {desk.tasks.map((t) => (
                            <li key={t.href + '-' + t.action}>
                                <Link className="flex items-center justify-between gap-2 py-2.5 text-sm" href={t.href}>
                                    <span>
                                        <span className="block font-mono">{t.identifier}</span>
                                        <span className="text-om-muted">{t.place}</span>
                                    </span>
                                    <span className="text-om-accent font-semibold">{t.action} ›</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {desk.material_waits?.length > 0 && (
                <section aria-label="工序待料">
                    <h3 className="mb-2 text-sm font-semibold">工序待料</h3>
                    <ul className="divide-y divide-om-line text-sm">
                        {desk.material_waits.map((row) => (
                            <li key={row.href} className="py-2">
                                <Link href={row.href} className="font-semibold text-om-accent">{row.identifier} · {row.place}</Link>
                                <p className="text-om-muted">
                                    {row.shortages.map((m) => `${m.code}${m.revision ? ` ${m.revision}` : ''} 缺 ${m.short}`).join('、')}
                                </p>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {desk.remaining > 0 && (
                <div className="text-sm">
                    <p>
                        已上线 {desk.launched} 台 · 剩余 {desk.remaining} 台
                    </p>
                    {desk.shortages.length > 0 && (
                        <p className="mt-1 text-om-muted">下一台首站缺 {desk.shortages.length} 种物料</p>
                    )}
                </div>
            )}
            {desk.can_launch && (
                <Link
                    className="rounded bg-om-ink text-om-on-ink py-2 px-3 text-center font-semibold text-sm"
                    href={desk.url + '?launch=1'}
                >
                    {desk.shortages.length ? '查看上线条件' : desk.requires_unit_label ? '登记最终 SN' : '首站上线'}
                </Link>
            )}
            {desk.pending_preparation && (
                <Link className="text-sm font-semibold text-om-accent" href={desk.url + '#order-preparation'}>
                    {desk.pending_preparation.step.name} · {desk.pending_preparation.name} ›
                </Link>
            )}
            {desk.materials_link && (
                <Link className="text-sm font-semibold text-om-accent" href={materials}>
                    查看本工单领退料 ›
                </Link>
            )}
            {desk.blocker && <p className="text-sm text-om-muted">{desk.blocker}</p>}
            {!desk.blocker && !desk.launched && !desk.can_launch && !desk.pending_preparation && desk.remaining > 0 && (
                <p className="text-sm text-om-muted">等待合格工位办理{desk.requires_unit_label ? '贴标' : '上线'}。</p>
            )}
            {desk.units.length > 0 && !desk.tasks.length && !desk.material_waits?.length && (
                <p className="text-sm text-om-muted">
                    {desk.status === 'DONE' ? '该工单已完工。' : '当前没有需要本岗位办理的工序。'}
                </p>
            )}
            <Link className="text-sm font-semibold text-om-accent" href={desk.url}>
                {desk.status === 'DONE' ? '查看完整记录' : '查看工艺流程'} ›
            </Link>
        </div>
    );
}
