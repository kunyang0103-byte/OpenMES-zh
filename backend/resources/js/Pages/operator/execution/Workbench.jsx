import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import ShopfloorShell from '../../../components/operator/ShopfloorShell';
import SamplingRules from './SamplingRules';
import MaterialReadyList from '../../../components/MaterialReadyList';

import Action, { url, panel, input, field, choice, option, amount, reason, lot, reference } from './ActionForm';
import RecipeEditor from './RecipeEditor';
import Manifest from './Manifest';
const sectionNames = {
    production: '逐台作业',
    materials: '领退料',
    quality: '质量与返工',
    shipping: '上架与发运',
    trace: '产品追溯',
    setup: '计划与授权',
};
export default function Workbench() {
    const page = usePage().props;
    const {
        permissions,
        order,
        orders,
        revisions,
        stations,
        people,
        lines,
        qualifications,
        exceptions,
        sales,
        shipments,
        errors,
    } = page;
    const allowed = (permission) => permissions.includes(permission);
    const operator = allowed('execution.operate'),
        engineer = allowed('execution.engineer'),
        quality = allowed('execution.quality');
    const warehouse = allowed('receiving.receive'),
        purchasing = allowed('receiving.close');
    const area = page.area;
    const focused = page.operatorTabs?.some((tab) => tab.workspace);
    const title = page.areaLabel || sectionNames[area];
    const admin = page.auth?.user?.roles?.includes('Admin') && page.viewAs !== 'operator';
    const traveler = (id) => (admin ? '/admin/work-orders/' : '/operator/work-order/') + id + '/traveler';
    const sections = Object.entries(page.availableAreas);
    const listedOrders = orders.filter((o) => area !== 'materials' || !['DONE', 'CANCELLED'].includes(o.status));
    const showOrders = ['production', 'materials', 'trace'].includes(area) || (area === 'setup' && engineer);
    const showSerial = ['production', 'quality', 'shipping', 'trace'].includes(area);
    const [scan, setScan] = useState(page.searched || '');
    const [traceTerm, setTraceTerm] = useState(page.traceTerm || '');
    const [salesFilter, setSalesFilter] = useState(page.salesFilter || '');
    const [deliveryFilter, setDeliveryFilter] = useState(page.exceptionFilter || '');
    const [orderText, setOrderText] = useState(order?.order_no || '');
    const lookup = (params) => router.get(url, { area, ...params }, { preserveState: false });
    const revs = revisions.map((r) => option(r.id, r.label + (r.approved ? ' · 已确认' : ' · 待质量确认')));
    const lineOpts = lines.map((l) => option(l.id, l.name));
    const st = stations.map((s) => option(s.id, s.code + ' · ' + s.name));
    const selectedOrder = { order_id: order?.id };
    const station = choice('station_id', '当前工位', st);
    const extraChoices = (order?.extra ?? []).map((r) =>
        option(r.id, '#' + r.id + ' · ' + r.quantity + ' · ' + r.reason),
    );
    const transferChoices = (order?.transfers ?? []).map((t) =>
        option(t.id, t.reference + ' · ' + t.lot_number + ' · ' + Number(t.quantity)),
    );
    const actions = (title, action, fixed, fields, other = {}) => (
        <Action
            key={action + '-' + (other.keySuffix || '')}
            title={title}
            action={action}
            fixed={fixed}
            fields={fields}
            area={area}
            {...other}
        />
    );
    const err = Object.values(errors || {});
    return (
        <div className="mx-auto max-w-6xl px-3 pb-8 space-y-4">
            <Head title={title} />
            <h1 className="text-2xl font-semibold">{title}</h1>
            {!focused && (
                <nav className="flex flex-wrap gap-2" aria-label="业务环节">
                    {sections.map(([key, label]) => (
                        <Link
                            key={key}
                            className={area === key ? 'font-semibold text-om-ink' : 'text-om-accent'}
                            aria-current={area === key ? 'page' : undefined}
                            href={
                                url +
                                '?' +
                                new URLSearchParams({
                                    area: key,
                                    ...(order ? { order: order.order_no } : {}),
                                })
                            }
                        >
                            {label}
                        </Link>
                    ))}
                </nav>
            )}
            {err.length > 0 && (
                <div role="alert" className="rounded border border-om-blocked p-3 text-om-blocked">
                    {err.join(' ')}
                </div>
            )}
            {(showOrders || showSerial) && (
                <div className="grid gap-4 md:grid-cols-2">
                    {showOrders && (
                        <form
                            className={panel}
                            onSubmit={(e) => {
                                e.preventDefault();
                                lookup({ order: orderText.trim() });
                            }}
                        >
                            <label>
                                生产工单号
                                <input
                                    className={input}
                                    list="execution-orders"
                                    required
                                    value={orderText}
                                    onChange={(e) => setOrderText(e.target.value)}
                                />
                            </label>
                            <datalist id="execution-orders">
                                {orders.map((o) => (
                                    <option key={o.id} value={o.order_no} />
                                ))}
                            </datalist>
                            <Button type="submit" variant="secondary">
                                打开工单
                            </Button>
                        </form>
                    )}
                    {showSerial && (
                        <form
                            className={panel}
                            onSubmit={(e) => {
                                e.preventDefault();
                                lookup({ serial: scan.trim() });
                            }}
                        >
                            <label>
                                整机 SN 或过程码
                                <input
                                    className={input}
                                    required
                                    value={scan}
                                    onChange={(e) => setScan(e.target.value)}
                                />
                            </label>
                            <Button type="submit" variant="secondary">
                                查询整机
                            </Button>
                        </form>
                    )}
                </div>
            )}
            {page.requestedOrder && !order && <p role="status">没有找到可查看的工单 {page.requestedOrder}。</p>}
            {page.searched && !order && <p role="status">没有找到该整机，请核对扫描的编号。</p>}
            {showOrders && !order && (
                <section className={panel}>
                    <h2 className="font-semibold">可选工单</h2>
                    {listedOrders.map((o) => (
                        <p key={o.id}>
                            <Link
                                className="text-om-accent"
                                href={
                                    area === 'production'
                                        ? traveler(o.id)
                                        : url +
                                          '?' +
                                          new URLSearchParams({
                                              area,
                                              order: o.order_no,
                                          })
                                }
                            >
                                {o.order_no}
                            </Link>
                        </p>
                    ))}
                    {!listedOrders.length && <p>当前没有可选的受控工单。</p>}
                </section>
            )}
            {order && (
                <section className={panel}>
                    <div className="flex flex-wrap gap-4 items-baseline">
                        <h2 className="text-lg font-semibold">{order.order_no}</h2>
                        <span>
                            版本 {order.plan.revision} · 完工 {Number(order.produced_qty)} / {Number(order.planned_qty)}{' '}
                            台
                        </span>
                        <Link className="font-semibold text-om-accent" href={traveler(order.id)}>
                            工艺流程与记录
                        </Link>
                    </div>
                    {area === 'trace' &&
                        order.units.map((u) => (
                            <Link
                                className="mr-3 text-om-accent"
                                key={u.id}
                                href={traveler(order.id) + '?unit=' + u.id}
                            >
                                {u.serial_no || u.psn}
                            </Link>
                        ))}
                </section>
            )}
            <section key={[area, order?.id].join('-')} className="grid gap-4 md:grid-cols-2">
                {area === 'materials' && (
                    <>
                        {order && (
                            <div className="md:col-span-2">
                                <MaterialReadyList availability={order.available_materials} />
                            </div>
                        )}
                        {order &&
                            warehouse &&
                            actions('仓库扫码发料', 'dispatch-material', selectedOrder, [lot, amount, reference])}
                        {order &&
                            operator &&
                            actions('产线扫码签收', 'sign-material', selectedOrder, [
                                choice('transfer_id', '发料记录', transferChoices),
                                lot,
                                amount,
                            ])}
                        {order &&
                            warehouse &&
                            actions('登记退料', 'return-material', selectedOrder, [
                                choice('transfer_id', '原发料记录', transferChoices),
                                lot,
                                amount,
                                reference,
                                reason,
                            ])}
                        {order &&
                            operator &&
                            actions('申请超领', 'extra', selectedOrder, [
                                choice(
                                    'material_id',
                                    'BOM 物料',
                                    order.plan.bom.map((m) => option(m.id, m.code + ' · ' + (m.revision || ''))),
                                ),
                                field('material_revision', '超领物料版本', {
                                    optional: true,
                                }),
                                amount,
                                reason,
                            ])}
                        {order &&
                            engineer &&
                            actions(
                                '工艺批准超领',
                                'approve-extra',
                                { ...selectedOrder, side: 'engineering' },
                                [choice('request_id', '超领申请', extraChoices)],
                                { keySuffix: 'eng' },
                            )}
                        {order &&
                            quality &&
                            actions(
                                '质量批准超领',
                                'approve-extra',
                                { ...selectedOrder, side: 'quality' },
                                [choice('request_id', '超领申请', extraChoices)],
                                { keySuffix: 'qc' },
                            )}
                        {order?.transfers.length > 0 && (
                            <div className={panel}>
                                <h3 className="font-semibold">领退料记录</h3>
                                {order.transfers.map((t) => (
                                    <p key={t.id}>
                                        {t.reference} · {t.lot_number} · 发 {Number(t.quantity)} / 退{' '}
                                        {Number(t.returned_qty)} · {t.signed_at ? '已签收' : '待签收'}
                                    </p>
                                ))}
                            </div>
                        )}
                    </>
                )}
                {area === 'quality' && (
                    <>
                        {quality && page.sampleStats.length > 0 && (
                            <div className={panel}>
                                <h3 className="font-semibold">供应商抽检统计</h3>
                                {page.sampleStats.map((s) => (
                                    <p key={s.supplier_code}>
                                        {s.supplier_code} · 实检 {s.inspected} 件 · 不良 {s.defective} 件 · 抽检 PPM{' '}
                                        {Math.round((Number(s.defective) * 1000000) / Number(s.inspected))}
                                    </p>
                                ))}
                                {page.defectStats.map((d) => (
                                    <p key={d.defect_category}>
                                        {d.defect_category} · 不良 {d.defective} 件
                                    </p>
                                ))}
                            </div>
                        )}
                        <form
                            className={panel}
                            onSubmit={(e) => {
                                e.preventDefault();
                                lookup({ delivery: deliveryFilter.trim() });
                            }}
                        >
                            <label>
                                异常送货单号或原批次码
                                <input
                                    className={input}
                                    value={deliveryFilter}
                                    onChange={(e) => setDeliveryFilter(e.target.value)}
                                />
                            </label>
                            <Button type="submit" variant="secondary">
                                查询来料异常
                            </Button>
                        </form>
                        {exceptions.map((r) => (
                            <div key={r.id} className={panel}>
                                <h3 className="font-semibold">来料异常 · {r.delivery}</h3>
                                <p>
                                    {r.lot} · 实收 {Number(r.qty)}
                                </p>
                                {r.resolution?.held_qty > 0 &&
                                    !r.resolution.return_approved_at &&
                                    allowed('inspections.disposition') &&
                                    actions('批准隔离余量退供应商', 'allow-return', { receipt_id: r.id }, [])}
                                {warehouse &&
                                    (r.resolution?.return_approved_at ||
                                        ['reject', 'return_to_supplier'].includes(r.disposition)) &&
                                    actions('确认实物退供应商', 'supplier-return', { receipt_id: r.id }, [
                                        reference,
                                        amount,
                                        reason,
                                    ])}
                                {Number(r.returned) > 0 && <p>已实退 {Number(r.returned)} 件</p>}
                                {!r.put_away &&
                                    !r.resolution &&
                                    !['reject', 'return_to_supplier', 'scrap'].includes(r.disposition) &&
                                    allowed('inspections.disposition') &&
                                    actions('质量确认拆批处置', 'resolution', { receipt_id: r.id }, [
                                        field('quantity', '分拣合格或拟让步数量', {
                                            type: 'number',
                                            min: 0.001,
                                            step: 0.001,
                                        }),
                                        choice('deviation', '处置方式', [
                                            option(0, '分拣后部分合格'),
                                            option(1, '让步接收须会签'),
                                        ]),
                                        reason,
                                    ])}
                                {r.resolution && (
                                    <p>
                                        拟放行 {Number(r.resolution.accepted_qty)} · 隔离{' '}
                                        {Number(r.resolution.held_qty)} ·{' '}
                                        {r.put_away ? '已上架' : r.ready ? '可扫码上架' : '待会签'}
                                    </p>
                                )}
                                {r.resolution?.deviation &&
                                    !r.resolution.engineering_by &&
                                    engineer &&
                                    actions(
                                        '工艺会签让步接收',
                                        'approve-resolution',
                                        {
                                            receipt_id: r.id,
                                            side: 'engineering',
                                        },
                                        [],
                                    )}
                                {r.resolution?.deviation &&
                                    !r.resolution.purchasing_by &&
                                    purchasing &&
                                    actions(
                                        '采购会签让步接收',
                                        'approve-resolution',
                                        {
                                            receipt_id: r.id,
                                            side: 'purchasing',
                                        },
                                        [],
                                    )}
                            </div>
                        ))}
                    </>
                )}
                {area === 'shipping' && (
                    <>
                        <div className={panel}>
                            <h3 className="font-semibold">装托与装车</h3>
                            <Link className="text-om-accent" href="/operator/packaging">
                                打开包装工位
                            </Link>
                            {shipments.map((s) => (
                                <p key={s.id}>
                                    <Link className="text-om-accent" href={'/logistics/loading/' + s.id}>
                                        {s.shipment_no} · {s.erp_reference}
                                    </Link>
                                </p>
                            ))}
                        </div>
                        {allowed('execution.ship') && (
                            <>
                                <form
                                    className={panel}
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        lookup({
                                            sales_order: salesFilter.trim(),
                                        });
                                    }}
                                >
                                    <label>
                                        查找销售订单号
                                        <input
                                            className={input}
                                            value={salesFilter}
                                            onChange={(e) => setSalesFilter(e.target.value)}
                                        />
                                    </label>
                                    <Button type="submit" variant="secondary">
                                        查询销售行
                                    </Button>
                                </form>
                                <Manifest key={page.salesFilter} selected={page.salesFilter} sales={sales} />
                            </>
                        )}
                    </>
                )}
                {area === 'trace' && (
                    <>
                        <form
                            className={panel}
                            onSubmit={(e) => {
                                e.preventDefault();
                                lookup({ trace: traceTerm.trim() });
                            }}
                        >
                            <h3 className="font-semibold">按零件或批次追溯</h3>
                            <label>
                                部件码、来料批号或送货单号
                                <input
                                    className={input}
                                    required
                                    value={traceTerm}
                                    onChange={(e) => setTraceTerm(e.target.value)}
                                />
                            </label>
                            <Button type="submit">追溯关联整机</Button>
                        </form>
                        {page.traceTerm && (
                            <div className={panel}>
                                <h3 className="font-semibold">{page.traceTerm} · 追溯结果</h3>
                                {page.traceLots.map((l) => (
                                    <p key={l.id}>
                                        {l.lot_number} · {Number(l.quantity_received)} · {l.supplier_reference}
                                    </p>
                                ))}
                                {page.traceUnits.map((u, i) => (
                                    <p key={i}>
                                        <button
                                            className="text-om-accent"
                                            onClick={() =>
                                                lookup({
                                                    serial: u.serial_no || u.psn,
                                                })
                                            }
                                        >
                                            {u.serial_no || u.psn}
                                        </button>{' '}
                                        · {u.order_no} · {u.unbound_at ? '已拆下' : '在装'} {u.unbind_reason}
                                    </p>
                                ))}
                                {!page.traceLots.length && !page.traceUnits.length && <p>没有关联记录。</p>}
                            </div>
                        )}
                    </>
                )}
                {area === 'setup' && (
                    <>
                        {allowed('create work orders') &&
                            actions('下达并接收工单', 'create-order', {}, [
                                field('order_no', '新工单号'),
                                field('sales_order', '关联销售单号', {
                                    optional: true,
                                }),
                                choice('revision_id', '已发布产品版本', revs, revs.length === 1 ? revs[0].value : ''),
                                choice('line_id', '生产线', lineOpts, lineOpts.length === 1 ? lineOpts[0].value : ''),
                                field('quantity', '计划台数', {
                                    type: 'number',
                                    min: 1,
                                    step: 1,
                                }),
                            ])}
                        {quality && <SamplingRules options={page.samplingPlans} />}
                        {engineer && <RecipeEditor revisions={revisions} area={area} />}
                        {quality &&
                            actions('质量确认工艺规则', 'approve-recipe', {}, [
                                choice('revision_id', '产品版本', revs),
                            ])}
                        {engineer &&
                            order &&
                            actions('变更尚未上线范围', 'change-revision', selectedOrder, [
                                choice('revision_id', '新版本', revs),
                                reason,
                            ])}
                        {allowed('execution.supervise') &&
                            actions('主管分配工位', 'qualify', {}, [
                                choice(
                                    'person_id',
                                    '人员',
                                    people.map((p) => option(p.id, p.name + ' · ' + p.username)),
                                ),
                                station,
                                field('expiry', '有效期至', { type: 'date' }),
                            ])}
                        {(engineer || quality) &&
                            actions('确认关键工位资质', 'certify', {}, [
                                choice(
                                    'qualification_id',
                                    '待确认授权',
                                    qualifications
                                        .filter((q) => !q.approved_by)
                                        .map((q) => option(q.id, q.username + ' · ' + q.name + ' · ' + q.valid_until)),
                                ),
                            ])}
                        {qualifications.length > 0 && (
                            <div className={panel}>
                                <h3 className="font-semibold">岗位授权</h3>
                                {qualifications.map((q) => (
                                    <p key={q.id}>
                                        {q.username} · {q.name} · {q.valid_until} ·{' '}
                                        {q.approved_by ? '已核准' : '待核准'}
                                    </p>
                                ))}
                            </div>
                        )}
                    </>
                )}
            </section>
        </div>
    );
}
Workbench.layout = (page) => <ShopfloorShell>{page}</ShopfloorShell>;
