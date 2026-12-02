import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import { input, panel, url } from './ActionForm';

export default function FinishedStock({ units, traveler }) {
    const [term, setTerm] = useState(new URLSearchParams(location.search).get('stock') || '');
    return (
        <section className={panel + ' md:col-span-2'}>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(url, { area: 'inventory', stock: term.trim() });
                }}
            >
                <label className="flex-1 min-w-[220px]">
                    整机 SN、工单号或库位
                    <input className={input} value={term} onChange={(event) => setTerm(event.target.value)} />
                </label>
                <Button type="submit">查询在库整机</Button>
                {term && (
                    <Link href={url + '?area=inventory'} className="text-om-accent px-2 py-2">
                        清除筛选
                    </Link>
                )}
            </form>
            {units.data.length ? (
                <div className="overflow-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr>
                                {['整机 SN', '工单', '库位', '入库单', '状态'].map((s) => (
                                    <th className="py-2 pr-3" key={s}>
                                        {s}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {units.data.map((unit) => (
                                <tr key={unit.id} className="border-t border-om-line">
                                    <td className="py-2 pr-3">
                                        <Link
                                            className="text-om-accent"
                                            href={
                                                traveler(unit.order_id) +
                                                '?' +
                                                new URLSearchParams({ unit: unit.id, tab: '物料与入库' })
                                            }
                                        >
                                            {unit.serial_no}
                                        </Link>
                                    </td>
                                    <td className="pr-3">{unit.order_no}</td>
                                    <td className="pr-3">{unit.location}</td>
                                    <td className="pr-3">{unit.document_no}</td>
                                    <td>{unit.status === 'blocked' ? '在库 · 冻结' : '在库'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <p className="text-sm text-om-muted">{term ? '没有匹配的在库整机。' : '当前没有在库整机。'}</p>
            )}
            {(units.prev_page_url || units.next_page_url) && (
                <nav aria-label="库存分页" className="flex justify-end gap-4">
                    {units.prev_page_url && <Link href={units.prev_page_url}>上一页</Link>}
                    {units.next_page_url && <Link href={units.next_page_url}>下一页</Link>}
                </nav>
            )}
        </section>
    );
}
