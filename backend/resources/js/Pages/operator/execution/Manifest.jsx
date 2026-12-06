import { useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { apiGet } from '../../../lib/http';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { input, panel, url } from './ActionForm';

function matchingOrders(packages) {
    const rows = packages.flatMap((item) => item.rows);
    const first = rows[0]?.choices ?? [];
    return [...new Set(first.map((choice) => choice.order_no))].filter((order) =>
        rows.every((row) => row.choices.some((choice) => choice.order_no === order)),
    );
}

export default function Manifest({ shipmentNumber }) {
    const [packages, setPackages] = useState([]);
    const [barcode, setBarcode] = useState('');
    const [orderChoice, setOrderChoice] = useState('');
    const [lines, setLines] = useState({});
    const [notice, setNotice] = useState(null);
    const [reading, setReading] = useState(false);
    const [removed, setRemoved] = useState(null);
    const scan = useRef(null);
    const form = useForm({ shipment_no: shipmentNumber });
    const orders = matchingOrders(packages);
    const order = orders.length === 1 ? orders[0] : orderChoice;
    const rows = packages
        .flatMap((item) => item.rows)
        .map((row) => {
            const choices = row.choices.filter((choice) => choice.order_no === order);
            const selected = lines[row.serial];
            const line = choices.length === 1 ? choices[0].line_no
                : (choices.some((choice) => choice.line_no === selected) ? selected : '');
            return { serial: row.serial, line, choices };
        });

    async function read(event) {
        event.preventDefault();
        if (reading || form.processing || !barcode.trim()) return;
        setReading(true);
        setNotice(null);
        try {
            const response = await apiGet(url + '/dispatch-scan?' + new URLSearchParams({ barcode: barcode.trim() }));
            const item = await response.json();
            if (!response.ok) throw new Error(item.message || '未能读取条码。');
            if (packages.some((p) => p.identifier === item.identifier && p.unit_type === item.unit_type)) {
                setNotice({ text: item.identifier + ' 已在本次清单中。' });
            } else {
                const next = [...packages, item];
                if (!matchingOrders(next).length) {
                    throw new Error('这批整机与已加入的整机没有共同的销售单，请分开建单。');
                }
                setPackages(next);
                setNotice({ text: item.identifier + ' 已加入，整机 ' + item.rows.length + ' 台。' });
            }
            setBarcode('');
        } catch (error) {
            setNotice({ error: true, text: error instanceof Error ? error.message : '未能读取条码，请重试。' });
        } finally {
            setReading(false);
            scan.current?.focus();
            scan.current?.select();
        }
    }

    function create() {
        if (reading || form.processing || !order || !rows.length || rows.some((row) => !row.line)) return;
        form.transform((data) => ({
            ...data,
            area: 'shipping',
            sales_order: order,
            rows: rows.map(({ serial, line }) => ({ serial, line })),
        }));
        form.post(url + '/shipment', { preserveScroll: true, preserveState: true });
    }

    function restore() {
        const alreadyAdded = packages.some((item) => item.identifier === removed.identifier && item.unit_type === removed.unit_type);
        if (alreadyAdded) {
            setNotice({ text: removed.identifier + ' 已在本次清单中。' });
            setRemoved(null);
            return;
        }
        const next = [...packages, removed];
        if (!matchingOrders(next).length) {
            setNotice({ error: true, text: '当前清单的销售单已变化，无法恢复该容器。' });
            return;
        }
        setPackages(next);
        setNotice({ text: removed.identifier + ' 已恢复到清单。' });
        setRemoved(null);
        scan.current?.focus();
    }

    return (
        <section className={panel + ' md:col-span-2'}>
            <h2 className="text-lg font-semibold">新建发运清单</h2>
            <form onSubmit={read} className="flex flex-wrap items-end gap-3">
                <label className="flex-1 min-w-[220px]">
                    扫描托盘、箱或整机 SN
                    <input
                        ref={scan}
                        className={input}
                        autoComplete="off"
                        maxLength={UNIT_IDENTIFIER_MAX_LENGTH}
                        required
                        readOnly={form.processing}
                        value={barcode}
                        onChange={(event) => setBarcode(event.target.value)}
                    />
                </label>
                <Button type="submit" loading={reading} disabled={form.processing}>
                    加入清单
                </Button>
            </form>
            <p className={notice?.error ? 'text-sm text-om-blocked' : 'text-sm text-om-muted'} role={notice?.error ? 'alert' : 'status'}>
                {notice?.text || '系统会带出该容器内的整机和符合条件的销售行。'}
            </p>
            {removed && <Button type="button" variant="secondary" onClick={restore} disabled={reading || form.processing}>
                恢复 {removed.identifier}
            </Button>}
            {packages.length > 0 && (
                <>
                    <ul className="divide-y divide-om-line">
                        {packages.map((item) => (
                            <li
                                key={item.unit_type + item.identifier}
                                className="flex items-center justify-between gap-3 py-2"
                            >
                                <span>
                                    {item.identifier} · {item.rows.length} 台
                                </span>
                                <button
                                    type="button"
                                    className="text-sm text-om-accent"
                                    aria-label={'移除 ' + item.identifier}
                                    disabled={reading || form.processing}
                                    onClick={() => {
                                        setPackages(packages.filter((p) => p !== item));
                                        setRemoved(item);
                                        setNotice({ text: item.identifier + ' 已从本次清单移除。' });
                                    }}
                                >
                                    移除
                                </button>
                            </li>
                        ))}
                    </ul>
                    {orders.length > 1 ? (
                        <label>
                            ERP 销售单
                            <select
                                className={input}
                                disabled={form.processing}
                                value={orders.includes(order) ? order : ''}
                                onChange={(event) => {
                                    setOrderChoice(event.target.value);
                                    setLines({});
                                }}
                            >
                                <option value="">请选择</option>
                                {orders.map((n) => (
                                    <option key={n}>{n}</option>
                                ))}
                            </select>
                        </label>
                    ) : (
                        <p>
                            ERP 销售单 <strong>{order}</strong>
                        </p>
                    )}
                    {orders.includes(order) &&
                        rows.map((row) =>
                            row.choices.length === 1 ? (
                                <p key={row.serial} className="text-sm text-om-muted">
                                    {row.serial} · 销售行 {row.line}
                                </p>
                            ) : (
                                <label className="block" key={row.serial}>
                                    {row.serial} 的销售行
                                    <select
                                        className={input}
                                        disabled={form.processing}
                                        value={row.line}
                                        onChange={(event) => setLines({ ...lines, [row.serial]: event.target.value })}
                                    >
                                        <option value="">请选择</option>
                                        {row.choices.map((choice) => (
                                            <option key={choice.line_no} value={choice.line_no}>
                                                {choice.line_no} · {choice.customer_code} · 余 {Number(choice.remaining_qty)} 台
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            ),
                        )}
                    <Button
                        type="button"
                        loading={form.processing}
                        onClick={create}
                        disabled={reading || !orders.includes(order) || rows.some((row) => !row.line)}
                    >
                        创建并打开装车
                    </Button>
                </>
            )}
        </section>
    );
}
