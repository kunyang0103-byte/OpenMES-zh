import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import ShopfloorShell from '../../../components/operator/ShopfloorShell';
import SamplingRules from './SamplingRules';
import MaterialReadyList from '../../../components/MaterialReadyList';
import ErpSnapshotWarning from '../../../components/operator/ErpSnapshotWarning';
import StationRecovery from '../../../components/operator/StationRecovery';

import Action, { url, panel, input, field, choice, option, amount, reason, lot, reference } from './ActionForm';
import RecipeEditor from './RecipeEditor';
import Manifest from './Manifest';
import FinishedStock from './FinishedStock';
import MaterialSign from './MaterialSign';
import { CreateWorkOrderPlan, ManageWorkOrderPlan } from './WorkOrderPlanning';
import SubstituteApprovals from './SubstituteApprovals';
import EngineeringChange from './EngineeringChange';
import ReceivingBatchResolution from './ReceivingBatchResolution';
const sectionNames = {
    production: '逐台作业',
    materials: '领退料',
    quality: '质量与返工',
    shipping: '销售发运',
    inventory: '成品库存',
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
        crafts = [],
        exceptions,
        shipments,
        errors,
    } = page;
    const allowed = (permission) => permissions.includes(permission);
    const operator = allowed('execution.operate'),
        materialSign = allowed('execution.material_sign'),
        engineer = allowed('execution.engineer'),
        quality = allowed('execution.quality');
    const changeApprover = allowed('approve work order changes');
    const warehouse = allowed('receiving.receive'),
        purchasing = allowed('receiving.close');
    const area = page.area;
    const focused = page.operatorTabs?.some((tab) => tab.workspace);
    const title = page.areaLabel || sectionNames[area];
    const admin = page.auth?.user?.roles?.includes('Admin') && page.viewAs !== 'operator';
    const traveler = (id) => (admin ? '/admin/work-orders/' : '/operator/work-order/') + id + '/traveler';
    const sections = Object.entries(page.availableAreas);
    const listedOrders = orders.filter((o) => area !== 'materials' || !['DONE', 'CANCELLED'].includes(o.status));
    const showOrders = ['production', 'materials', 'trace'].includes(area) || (area === 'setup' && (engineer || quality || page.canPlan || changeApprover));
    const RecentOrders = area === 'setup' ? 'details' : 'section';
    const showSerial = ['production', 'quality', 'trace'].includes(area);
    const [scan, setScan] = useState(page.searched || '');
    const [traceTerm, setTraceTerm] = useState(page.traceTerm || '');
    const [deliveryFilter, setDeliveryFilter] = useState(page.exceptionFilter || '');
    const [orderText, setOrderText] = useState(page.requestedOrder || order?.order_no || '');
    const lookup = (params) => router.get(url, { area, ...params }, { preserveState: area === 'setup' });
    const approvals = revisions.filter((r) => r.approval);
    const pendingQualifications = qualifications.filter(
        (q) =>
            !q.approved_by &&
            q.assigned_by !== page.auth.user.id &&
            q.user_id !== page.auth.user.id &&
            q.valid_until >= page.today,
    );
    const craftOptions = crafts.map((craft) => option(craft.id, craft.name));
    const alternatives = revisions
        .filter(
            (r) => r.product_id === order?.product_type_id && r.approved && r.released,
        )
        .map((r) => option(r.id, r.label));
    const st = stations.map((s) => option(s.id, s.code + ' · ' + s.name));
    const selectedOrder = { order_id: order?.id };
    const station = choice('station_id', '授权工位', st);
    const roleId = page.auth.user.id;
    const extraChoices = (side, other) =>
        (order?.extra ?? [])
            .filter((row) => !row[side] && row[other] !== roleId && row.requested_by !== roleId)
            .map((row) => option(row.id, row.quantity + ' · ' + row.reason));
    const engineeringExtra = extraChoices('engineering_by', 'quality_by');
    const substitutes = order?.substitute_dispatch_options ?? [];
    const qualityExtra = extraChoices('quality_by', 'engineering_by');
    const postedTransfers = (order?.transfers ?? []).filter((row) => row.document_state === 'posted');
    const unreceived = postedTransfers.filter((row) => !row.signed_at);
    const pendingTransfers = unreceived.filter((row) => row.issued_by !== roleId && ['released', 'consumed'].includes(row.lot_state));
    const discrepancies = postedTransfers.filter((row) => row.pending_qty > 0);
    const canIssue = warehouse && ['ACCEPTED', 'IN_PROGRESS'].includes(order?.status);
    const hasIssueStock = substitutes.length > 0 || order?.available_materials?.items.some((item) => item.available > 0);
    const discrepancyChoices = (rows) => rows.map((row) => option(row.id, `${row.reference} · ${row.lot_number} · 待核 ${row.pending_qty}`));
    const supplemental = discrepancyChoices(discrepancies.filter((row) => row.issued_by !== roleId && ['released', 'consumed'].includes(row.lot_state)));
    const toWriteOff = discrepancyChoices(discrepancies);
    const returns = (order?.transfers ?? [])
        .filter((row) => row.returnable > 0)
        .map((row) => option(row.id, row.lot_number + ' · 最多可退 ' + Number(row.returnable) + ' · ' + row.reference));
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
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">{title}</h1>
                {(operator || engineer || quality || warehouse || allowed('create work orders')) && (
                    <Link className="text-om-accent" href="/production-containment">异常与质量停用</Link>
                )}
                {['materials', 'quality'].includes(area) && (warehouse || allowed('inspections.disposition')) && (
                    <Link href="/operator/receiving/opening-stock" className="text-om-accent">期初物料库存</Link>
                )}
            </div>
            {(operator || quality || allowed('create work orders') || allowed('execution.supervise') || page.auth?.user?.can?.editWorkOrders) && (
                <Link href="/preassembly" className="text-sm font-semibold text-om-accent hover:underline">通用预装与追溯</Link>
            )}
            {(operator || allowed('execution.supervise')) && (
                <nav className="flex gap-4 text-sm">
                    <Link className="text-om-accent underline" href="/operator/production-time">逐台生产班报</Link>
                    <Link className="text-om-accent underline" href="/operator/production-time/corrections">工时补正</Link>
                </nav>
            )}
            <StationRecovery group={`workbench:${area}`} />
            <ErpSnapshotWarning warning={page.erpWarning} />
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
                                {area === 'setup' ? '计划编号或工单号' : '生产工单号'}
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
                <RecentOrders className={panel}>
                    {area === 'setup' ? <summary className="cursor-pointer font-semibold">最近下达的工单</summary> : <h2 className="font-semibold">可选工单</h2>}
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
                </RecentOrders>
            )}
            {order && area !== 'setup' && (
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
                        {warehouse && (unreceived.length > 0 || discrepancies.length > 0) && (
                            <p role="status" className="text-sm md:col-span-2">
                                待产线签收 {unreceived.length} 笔 · 收货差异待核 {discrepancies.length} 笔
                            </p>
                        )}
                        {canIssue && !hasIssueStock && order.available_materials && (
                            <p className="text-sm text-om-muted md:col-span-2">当前没有可发库存。物料上架并有可用量后可扫码发料。</p>
                        )}
                        {canIssue && hasIssueStock &&
                            actions(
                                '仓库扫码发料',
                                'dispatch-material',
                                { ...selectedOrder, reference: page.operations.issue },
                                [lot, amount, ...(substitutes.length ? [{
                                    ...choice('substitute_selection', '替代批准（使用替代料时选择）', substitutes),
                                    optional: true,
                                }] : [])],
                            )}
                        {order && materialSign && pendingTransfers.length > 0 && (
                            <MaterialSign pending={pendingTransfers} orderId={order.id} />
                        )}
                        {order && (engineer || quality) && (
                            <SubstituteApprovals order={order} engineer={engineer} quality={quality} person={roleId} today={page.today} />
                        )}
                        {order && materialSign && !pendingTransfers.length && (
                            <p className="text-sm text-om-muted">
                                当前没有待签收的发料。仓库发料后，在这里扫描实收批次。
                            </p>
                        )}
                        {materialSign && supplemental.length > 0 && actions(
                            '补签待核数量', 'supplement-material', { ...selectedOrder, reference: page.operations.supplement },
                            [choice('transfer_id', '原发料记录', supplemental), lot, amount, reason], { collapsible: true },
                        )}
                        {warehouse && toWriteOff.length > 0 && actions(
                            '核销待核差异', 'write-off-material', { ...selectedOrder, reference: page.operations.write_off },
                            [choice('transfer_id', '原发料记录', toWriteOff), lot, amount, reason], { collapsible: true },
                        )}
                        {order &&
                            warehouse &&
                            returns.length > 0 &&
                            actions(
                                '登记退料',
                                'return-material',
                                { ...selectedOrder, reference: page.operations.return },
                                [choice('transfer_id', '原发料记录', returns), lot, amount, reason],
                                { collapsible: true },
                            )}
                        {order &&
                            (operator || materialSign) &&
                            !['DONE', 'CANCELLED'].includes(order.status) &&
                            actions(
                                '申请超领',
                                'extra',
                                selectedOrder,
                                [
                                    choice('material_id', 'BOM 物料', [
                                        ...new Map(
                                            (order.plan.direct_bom ?? order.plan.bom).map((m) => [
                                                m.id,
                                                option(m.id, m.code + ' · ' + (m.revision || '')),
                                            ]),
                                        ).values(),
                                    ]),
                                    field('material_revision', '超领物料版本', { optional: true }),
                                    amount,
                                    reason,
                                ],
                                { collapsible: true },
                            )}
                        {order &&
                            engineer &&
                            engineeringExtra.length > 0 &&
                            actions(
                                '工艺批准超领',
                                'approve-extra',
                                { ...selectedOrder, side: 'engineering' },
                                [choice('request_id', '超领申请', engineeringExtra)],
                                { keySuffix: 'engineer' },
                            )}
                        {order &&
                            quality &&
                            qualityExtra.length > 0 &&
                            actions(
                                '质量批准超领',
                                'approve-extra',
                                { ...selectedOrder, side: 'quality' },
                                [choice('request_id', '超领申请', qualityExtra)],
                                { keySuffix: 'quality' },
                            )}
                        {order?.transfers.length > 0 && (
                            <details className={panel}>
                                <summary className="cursor-pointer font-semibold">
                                    领退料记录 · {order.transfers.length} 笔
                                </summary>
                                {order.transfers.map((t) => (
                                    <div key={t.id} className="border-t border-om-line py-2 text-sm">
                                        <p>
                                            {t.reference} · {t.lot_number} · 仓发 {Number(t.quantity)} ·{' '}
                                            {t.signed_at ? `初收 ${t.initial_received_qty} / 实收合计 ${t.total_received_qty}` : '待签收'}
                                            {t.substitute_approval_id && ' · 实际版本 ' + (t.actual_revision ?? '无版号') + ' · 替代批准 #' + t.substitute_approval_id}
                                            {t.document_state !== 'posted' && ' · 凭据未过账'}
                                        </p>
                                        {t.signed_at && <p>退 {Number(t.returned_qty)} · 核销 {Number(t.written_off_qty)} · 待核 {t.pending_qty} · 净签收 {t.net_qty}</p>}
                                        {t.adjustments.map((a) => (
                                            <p key={a.reference}>{a.kind === 'supplement' ? '补签' : '核销'} {Number(a.quantity)} · {a.reference} · {a.person} · {a.reason}</p>
                                        ))}
                                    </div>
                                ))}
                            </details>
                        )}
                    </>
                )}
                {area === 'quality' && (
                    <>
                        {page.qualityQueue && (
                            <section className={panel}>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h2 className="font-semibold">生产质量待办</h2>
                                    <span className="text-sm text-om-muted">当前办理人 {page.auth.user.name}</span>
                                </div>
                                {page.qualityQueue.ready.length > 0 ? (
                                    <ul className="divide-y divide-om-line">
                                        {page.qualityQueue.ready.map((row) => (
                                            <li key={row.id} className="flex flex-wrap items-baseline justify-between gap-2 py-2">
                                                <Link className="font-medium text-om-accent" href={row.href}>{row.order_no} · {row.reason}</Link>
                                                <span className="text-sm text-om-muted">待本人办理</span>
                                            </li>
                                        ))}
                                    </ul>
                                ) : <p role="status">当前没有符合本人授权的可办质量任务。</p>}
                                {page.qualityQueue.waiting.length > 0 && (
                                    <details>
                                        <summary className="cursor-pointer">等待前置条件的工单（{page.qualityQueue.waiting.length}）</summary>
                                        <ul className="mt-2 space-y-2">
                                            {page.qualityQueue.waiting.map((row) => <li key={row.id}>
                                                <Link className="text-om-accent" href={row.href}>{row.order_no}</Link>
                                                <span> · {row.reason}</span>
                                            </li>)}
                                        </ul>
                                    </details>
                                )}
                            </section>
                        )}
                        {quality && <Link href="/operator/inspections/plans" className="text-om-accent">来料检验方案</Link>}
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
                                        ...(r.supplier_lots.length > 1 ? [
                                            field('supplier_batch', '实际退货供应商批号'),
                                        ] : []),
                                        amount,
                                        reason,
                                    ])}
                                {Number(r.returned) > 0 && <p>已实退 {Number(r.returned)} 件</p>}
                                {!r.put_away &&
                                    !r.resolution &&
                                    !['reject', 'return_to_supplier', 'scrap'].includes(r.disposition) &&
                                    allowed('inspections.disposition') &&
                                    (r.supplier_lots.length > 1
                                        ? <ReceivingBatchResolution receipt={r} area={area} />
                                        : actions('质量确认拆批处置', 'resolution', { receipt_id: r.id }, [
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
                                    ]))}
                                {r.resolution?.batch_allocations?.map((batch) => (
                                    <p key={batch.reference}>{batch.reference} · 拟放行 {Number(batch.accepted_qty)} · 隔离待核 {Number(batch.held_qty)}</p>
                                ))}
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
                        {page.canDispatch ? (
                            <Manifest shipmentNumber={page.shipmentNumber} />
                        ) : (
                            <p className={panel}>请联系主管为此账号分配发运产线，分配后即可扫码建单。</p>
                        )}
                        {shipments.some((s) => ['planned', 'loading'].includes(s.status)) && (
                            <section className={panel + ' md:col-span-2'}>
                                <h2 className="font-semibold">待装车 {shipments.filter((s) => ['planned', 'loading'].includes(s.status)).length} 单</h2>
                                {shipments
                                    .filter((s) => ['planned', 'loading'].includes(s.status))
                                    .map((s) => (
                                        <p key={s.id}>
                                            <Link className="text-om-accent" href={'/logistics/loading/' + s.id}>
                                                {s.shipment_no} · {s.erp_reference}
                                            </Link>
                                        </p>
                                    ))}
                            </section>
                        )}
                        {shipments.some((s) => !['planned', 'loading'].includes(s.status)) && (
                            <details className={panel + ' md:col-span-2'}>
                                <summary className="cursor-pointer font-semibold">历史发运清单</summary>
                                {shipments
                                    .filter((s) => !['planned', 'loading'].includes(s.status))
                                    .map((s) => (
                                        <p key={s.id}>
                                            <Link className="text-om-accent" href={'/logistics/loading/' + s.id}>
                                                {s.shipment_no} · {s.erp_reference}
                                            </Link>
                                        </p>
                                    ))}
                            </details>
                        )}
                    </>
                )}
                {area === 'inventory' && <FinishedStock units={page.stockedUnits} traveler={traveler} />}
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
                        {order && page.planning && <ManageWorkOrderPlan key={order.id + ':' + page.planning.adjustments.length}
                            order={order} planning={page.planning} travelerUrl={traveler(order.id)} canPlan={page.canPlan} canRecordScrap={quality}
                            canReadMaterials={operator || warehouse || engineer || quality} today={page.today} />}
                        {page.canPlan && page.planningOptions.length > 0 && (
                            <details className={panel} open={!page.requestedOrder}>
                                <summary className="cursor-pointer font-semibold">下达并接收工单</summary>
                                <CreateWorkOrderPlan revisions={page.planningOptions} lines={lines} />
                            </details>
                        )}
                        {page.canPlan && !page.planningOptions.length && (
                            <p className={panel}>{lines.length ? '已发布的工艺版本暂未匹配可用产线。请核对版本与工位配置。' : '当前没有可下达工单的启用产线。'}</p>
                        )}
                        {quality && page.samplingPlans.length > 0 && <SamplingRules options={page.samplingPlans} />}
                        {(engineer || quality) && (
                            <div className={panel + ' flex flex-wrap gap-4 text-om-accent'}>
                                {engineer && <Link href="/operator/standard-actions">标准动作库</Link>}
                                {page.engineeringWorkspace
                                    ? <Link href={page.engineeringWorkspace.products}>产品型号</Link>
                                    : <Link href="/operator/product-routes">产品工艺路线</Link>}
                            </div>
                        )}
                        {engineer && revisions.some((revision) => !revision.designed) && (
                            <RecipeEditor revisions={revisions.filter((revision) => !revision.designed)} area={area} />
                        )}
                        {quality &&
                            approvals.map((r) =>
                                actions(
                                    '质量确认工艺规则',
                                    'approve-recipe',
                                    { revision_id: r.id, recipe: r.approval },
                                    [],
                                    {
                                        keySuffix: r.id,
                                        children: (
                                            <div>
                                                <p className="font-medium">{r.label}</p>
                                                <p>成品检验 {r.fqc.join('、')}</p>
                                                <details>
                                                    <summary className="cursor-pointer text-om-accent">
                                                        核对工序规则
                                                    </summary>
                                                    {r.rules.map((rule) => (
                                                        <p key={rule.number}>
                                                            {r.steps.find((step) => step.number === rule.number)?.name}
                                                            {rule.critical && ' · 关键工序'}
                                                            {rule.test && ' · 设备测试'}
                                                            {rule.timed && ' · 计时'}
                                                            {rule.ipqc_every > 0 &&
                                                                ' · 巡检间隔 ' + rule.ipqc_every + ' 台'}
                                                            {!!rule.checks.length && ' · ' + rule.checks.join('、')}
                                                        </p>
                                                    ))}
                                                </details>
                                            </div>
                                        ),
                                    },
                                ),
                            )}
                        {order && (engineer || quality || changeApprover) && <EngineeringChange order={order} change={page.engineeringChange}
                            revisions={alternatives} engineer={engineer} quality={quality} approver={changeApprover} actorId={roleId} />}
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
                        {allowed('execution.supervise') &&
                            actions('新增作业工种', 'create-craft', {}, [field('name', '工种名称')], {
                                collapsible: true,
                            })}
                        {(engineer || quality) &&
                            pendingQualifications.length > 0 &&
                            actions('确认关键工位资质', 'certify', {}, [
                                choice(
                                    'qualification_id',
                                    '待确认授权',
                                    pendingQualifications.map((q) =>
                                        option(q.id, q.username + ' · ' + q.name + ' · ' + q.valid_until),
                                    ),
                                ),
                            ])}
                        {qualifications.length > 0 && (
                            <details className={panel}>
                                <summary className="cursor-pointer font-semibold">查看已有岗位授权</summary>
                                {qualifications.map((q) => (
                                    <div key={q.id} className="space-y-1 py-2">
                                        <p>
                                            {q.username} · {q.name} · {q.valid_until} ·{' '}
                                            {q.approved_by ? '已核准' : '待核准'}
                                        </p>
                                        {!!q.crafts?.length && <p className="text-sm">{q.crafts.map((craft) => craft.name).join('、')}</p>}
                                        {allowed('execution.supervise') && craftOptions.length > 0 &&
                                            actions('编辑工种', 'qualification-crafts', { qualification_id: q.id }, [
                                                field('craft_ids', '该人员在本工位可执行的工种', {
                                                    type: 'checks',
                                                    options: craftOptions,
                                                    initial: (q.crafts ?? []).map((craft) => String(craft.id)),
                                                }),
                                            ], {
                                                collapsible: true,
                                                keySuffix: [q.id, ...(q.crafts ?? []).map((craft) => craft.id)].join('-'),
                                                submit: '保存工种授权',
                                            })}
                                    </div>
                                ))}
                            </details>
                        )}
                    </>
                )}
            </section>
        </div>
    );
}
Workbench.layout = (page) => <ShopfloorShell>{page}</ShopfloorShell>;
