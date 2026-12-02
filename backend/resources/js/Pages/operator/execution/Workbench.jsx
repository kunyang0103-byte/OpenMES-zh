import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import OperatorLayout from '../../../layouts/OperatorLayout';
import SamplingRules from './SamplingRules';
import MaterialReadyList from '../../../components/MaterialReadyList';
import { formatDateTime } from '../../../lib/i18n';

const url = '/operator/execution';
const panel = 'rounded-om border border-om-line bg-om-card p-4 space-y-3';
const input = 'form-input w-full py-2';
const sectionNames = {
    production: '逐台作业',
    materials: '领退料',
    quality: '质量与返工',
    shipping: '上架与发运',
    trace: '产品追溯',
    setup: '计划与授权',
};
const field = (key, label, args = {}) => ({ key, label, ...args });
const option = (value, label) => ({ value: String(value), label });
const choice = (key, label, options, initial) => field(key, label, { options, initial });
const amount = field('quantity', '数量', { type: 'number', initial: '1', min: '0.001', step: '0.001' });
const reason = field('reason', '原因或处理记录', { type: 'textarea' });
const lot = field('lot', '物料批次码');
const reference = field('reference', '本次业务凭据号');

function Action({ title, action, fixed = {}, fields = [], area, children, submit = title }) {
    const form = useForm(Object.fromEntries(fields.map((f) => [f.key, f.initial ?? (f.type === 'checks' ? [] : '')])));
    function send(e) {
        e.preventDefault();
        form.transform((values) => ({ ...values, ...fixed, area }));
        form.post(url + '/' + action, { preserveScroll: true, preserveState: 'errors' });
    }
    return (
        <form onSubmit={send} className={panel}>
            <h3 className="font-semibold">{title}</h3>
            {children}
            <div className="grid gap-3 sm:grid-cols-2">
                {fields.map((f) =>
                    f.type === 'checks' ? (
                        <fieldset key={f.key} className="space-y-2 sm:col-span-2">
                            <legend className="text-sm font-semibold">{f.label}</legend>
                            {f.options.map((label) => (
                                <label key={label} className="mr-4 inline-flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={form.data[f.key]?.includes(label) ?? false}
                                        onChange={(e) => {
                                            const selected = form.data[f.key] || [];
                                            form.setData(
                                                f.key,
                                                e.target.checked
                                                    ? [...selected, label]
                                                    : selected.filter((v) => v !== label),
                                            );
                                        }}
                                    />
                                    {label}
                                </label>
                            ))}
                        </fieldset>
                    ) : (
                        <label key={f.key} className="block">
                            <span className="mb-1 block text-sm font-medium">{f.label}</span>
                            {f.options ? (
                                <select
                                    aria-label={f.label}
                                    className={input}
                                    required={!f.optional}
                                    value={form.data[f.key] ?? ''}
                                    onChange={(e) => form.setData(f.key, e.target.value)}
                                >
                                    <option value="">请选择</option>
                                    {f.options.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            ) : f.type === 'textarea' ? (
                                <textarea
                                    className={input}
                                    required={!f.optional}
                                    value={form.data[f.key] || ''}
                                    onChange={(e) => form.setData(f.key, e.target.value)}
                                />
                            ) : f.type === 'file' ? (
                                <input
                                    type="file"
                                    required
                                    onChange={(e) => form.setData(f.key, e.target.files[0] ?? null)}
                                />
                            ) : (
                                <input
                                    className={input}
                                    type={f.type ?? 'text'}
                                    min={f.min}
                                    step={f.step}
                                    required={!f.optional}
                                    value={form.data[f.key] ?? ''}
                                    onChange={(e) => form.setData(f.key, e.target.value)}
                                />
                            )}
                            {form.errors[f.key] && (
                                <span className="text-sm text-om-blocked">{form.errors[f.key]}</span>
                            )}
                        </label>
                    ),
                )}
            </div>
            <Button type="submit" loading={form.processing}>
                {submit}
            </Button>
        </form>
    );
}

function RecipeEditor({ revisions, area }) {
    const [id, setId] = useState('');
    const revision = revisions.find((v) => String(v.id) === id);
    return (
        <section className={panel}>
            <h3 className="font-semibold">工艺与质量规则</h3>
            <label>
                产品版本
                <select aria-label="产品版本" className={input} value={id} onChange={(e) => setId(e.target.value)}>
                    <option value="">请选择</option>
                    {revisions.map((r) => (
                        <option value={r.id} key={r.id}>
                            {r.label}
                        </option>
                    ))}
                </select>
            </label>
            {revision && <RecipeForm key={revision.id} revision={revision} area={area} />}
        </section>
    );
}

function RecipeForm({ revision, area }) {
    const form = useForm({
        rules: revision.steps.map((s) => ({
            number: s.number,
            timed: false,
            critical: false,
            test: false,
            ipqc_every: 0,
            checks: [],
            ...revision.rules.find((r) => Number(r.number) === Number(s.number)),
        })),
        fqc: revision.fqc.join('\n'),
    });
    const set = (key, n, value) =>
        form.setData(
            'rules',
            form.data.rules.map((r, i) => (i === n ? { ...r, [key]: value } : r)),
        );
    const lines = (v) =>
        v
            .split('\n')
            .map((x) => x.trim())
            .filter(Boolean);
    return (
        <form
            className="space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({
                    ...d,
                    area,
                    revision_id: revision.id,
                    fqc: lines(d.fqc),
                    rules: d.rules.map((r) => ({ ...r, checks: (r.checks ?? []).filter(Boolean) })),
                }));
                form.post(url + '/configure', { preserveScroll: true });
            }}
        >
            {revision.steps.map((s, i) => (
                <fieldset key={s.number} className="rounded border border-om-line p-3 space-y-2">
                    <legend>
                        {s.number}. {s.name} · {s.station}
                    </legend>
                    {[
                        ['timed', '单独记开工'],
                        ['critical', '关键岗位资质'],
                        ['test', '必须有设备或授权补录结果'],
                    ].map(([k, label]) => (
                        <label key={k} className="mr-4 inline-flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={form.data.rules[i][k]}
                                onChange={(e) => set(k, i, e.target.checked)}
                            />
                            {label}
                        </label>
                    ))}
                    <label className="block">
                        每隔几台必做 IPQC（0 为普通巡检）
                        <input
                            type="number"
                            min="0"
                            className={input}
                            value={form.data.rules[i].ipqc_every}
                            onChange={(e) => set('ipqc_every', i, Number(e.target.value))}
                        />
                    </label>
                    <label className="block">
                        工序必检项（每行一项）
                        <textarea
                            className={input}
                            value={form.data.rules[i].checks.join('\n')}
                            onChange={(e) => set('checks', i, e.target.value.split('\n'))}
                        />
                    </label>
                </fieldset>
            ))}
            <label className="block">
                FQC 项目（每行一项）
                <textarea
                    required
                    className={input}
                    value={form.data.fqc}
                    onChange={(e) => form.setData('fqc', e.target.value)}
                />
            </label>
            <Button type="submit" loading={form.processing}>
                提交工艺规则
            </Button>
        </form>
    );
}

function Manifest({ sales, selected }) {
    const [order, setOrder] = useState(selected || '');
    const choices = sales.filter((s) => s.order_no === order);
    const form = useForm({ shipment_no: '', rows: [{ line: '', serial: '' }] });
    const update = (i, k, v) =>
        form.setData(
            'rows',
            form.data.rows.map((r, n) => (n === i ? { ...r, [k]: v } : r)),
        );
    return (
        <form
            className={panel}
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({ ...d, sales_order: order, area: 'shipping' }));
                form.post(url + '/shipment', { preserveScroll: true });
            }}
        >
            <h3 className="font-semibold">建立销售发运清单</h3>
            <label className="block">
                ERP 销售单
                <select
                    aria-label="ERP 销售单"
                    required
                    className={input}
                    value={order}
                    onChange={(e) => {
                        setOrder(e.target.value);
                        form.setData('rows', [{ line: '', serial: '' }]);
                    }}
                >
                    <option value="">请选择</option>
                    {[...new Set(sales.map((s) => s.order_no))].map((o) => (
                        <option key={o}>{o}</option>
                    ))}
                </select>
            </label>
            <label className="block">
                发运单号
                <input
                    required
                    className={input}
                    value={form.data.shipment_no}
                    onChange={(e) => form.setData('shipment_no', e.target.value)}
                />
            </label>
            {form.data.rows.map((row, i) => (
                <div key={i} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                    <label>
                        销售行
                        <select
                            aria-label="销售行"
                            className={input}
                            required
                            value={row.line}
                            onChange={(e) => update(i, 'line', e.target.value)}
                        >
                            <option value="">请选择</option>
                            {choices.map((s) => (
                                <option key={s.id} value={s.line_no}>
                                    {s.line_no} · {s.customer_code} · {s.revision}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label>
                        整机 SN
                        <input
                            required
                            className={input}
                            value={row.serial}
                            onChange={(e) => update(i, 'serial', e.target.value)}
                        />
                    </label>
                    {form.data.rows.length > 1 && (
                        <button
                            type="button"
                            onClick={() =>
                                form.setData(
                                    'rows',
                                    form.data.rows.filter((_, n) => n !== i),
                                )
                            }
                        >
                            移除
                        </button>
                    )}
                </div>
            ))}
            <div className="flex gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={() => form.setData('rows', [...form.data.rows, { line: '', serial: '' }])}
                >
                    添加整机
                </Button>
                <Button type="submit" loading={form.processing}>
                    创建并打开装车终端
                </Button>
            </div>
        </form>
    );
}

export default function Workbench() {
    const page = usePage().props;
    const {
        permissions,
        order,
        unit,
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
        purchasing = allowed('receiving.close'),
        final = allowed('execution.fqc');
    const [area, setArea] = useState(page.area in sectionNames ? page.area : 'production');
    const [scan, setScan] = useState(page.searched || '');
    const [traceTerm, setTraceTerm] = useState(page.traceTerm || '');
    const [salesFilter, setSalesFilter] = useState(page.salesFilter || '');
    const [deliveryFilter, setDeliveryFilter] = useState(page.exceptionFilter || '');
    const [orderText, setOrderText] = useState(order?.order_no || '');
    const lookup = (params) => router.get(url, { area, ...params }, { preserveState: false });
    const revs = revisions.map((r) => option(r.id, r.label + (r.approved ? ' · 已确认' : ' · 待质量确认')));
    const lineOpts = lines.map((l) => option(l.id, l.name));
    const st = stations.map((s) => option(s.id, s.code + ' · ' + s.name));
    const selectedUnit = { serial: unit?.serial };
    const selectedOrder = { order_id: order?.id };
    const unitSteps = (unit?.plan.steps ?? []).map((s) => option(s.number, s.number + '. ' + s.name));
    const step = unit?.next;
    const station = choice('station_id', '当前工位', st);
    const unitStation = [choice('number', '工序', unitSteps, step?.number), station];
    const checks = [...(step?.checks || []), ...(step?.sop ? ['已阅读作业指导'] : [])];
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
            <Head title="逐台生产" />
            <h1 className="text-2xl font-semibold">逐台生产</h1>
            <nav className="flex flex-wrap gap-2" aria-label="业务环节">
                {Object.entries(sectionNames).map(([a, l]) => (
                    <Button key={a} variant={area === a ? 'primary' : 'secondary'} onClick={() => setArea(a)}>
                        {l}
                    </Button>
                ))}
            </nav>
            {err.length > 0 && (
                <div role="alert" className="rounded border border-om-blocked p-3 text-om-blocked">
                    {err.join(' ')}
                </div>
            )}
            <div className="grid gap-3 sm:grid-cols-2">
                <form
                    className={panel}
                    onSubmit={(e) => {
                        e.preventDefault();
                        lookup({ order: orderText.trim() });
                    }}
                >
                    <label>
                        工单号
                        <input
                            list="execution-orders"
                            className={input}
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
                <form
                    className={panel}
                    onSubmit={(e) => {
                        e.preventDefault();
                        lookup({ serial: scan.trim() });
                    }}
                >
                    <label>
                        整机 SN 或过程码
                        <input className={input} required value={scan} onChange={(e) => setScan(e.target.value)} />
                    </label>
                    <Button type="submit" variant="secondary">
                        查询整机
                    </Button>
                </form>
            </div>
            {page.searched && !unit && <p role="status">未找到有权查看的逐台生产记录。</p>}
            {order && (
                <section className={panel}>
                    <div className="flex flex-wrap gap-4 items-baseline">
                        <h2 className="text-lg font-semibold">{order.order_no}</h2>
                        <span>
                            版本 {order.plan.revision} · {Number(order.produced_qty)} / {Number(order.planned_qty)} 台
                        </span>
                        <span>{order.plan.erp_ref}</span>
                        <Link className="font-semibold text-om-accent" href={'/operator/work-order/'+order.id+'/traveler'}>工艺流程与记录</Link>
                    </div>
                    <div className="flex flex-wrap gap-3">
                        {order.units.map((u) => (
                            <button
                                className="font-mono text-om-accent"
                                key={u.ordinal}
                                onClick={() => lookup({ serial: u.serial_no || u.psn })}
                            >
                                {u.serial_no || u.psn}
                            </button>
                        ))}
                    </div>
                </section>
            )}
            {unit && (
                <section className={panel}>
                    <h2 className="text-lg font-semibold">
                        {unit.serial} · {unit.plan.revision} 版
                    </h2>
                    <a
                        target="_blank"
                        rel="noreferrer"
                        className="text-om-accent text-sm"
                        href={'/packaging/labels/serial-unit/' + unit.serial_id + '/pdf'}
                    >
                        打印本台标签
                    </a>
                    <p>
                        {step ? '当前工序 ' + step.number + ' · ' + step.name : '生产工序已完成'} ·{' '}
                        {unit.fqc_at ? 'FQC 已签' : '待 FQC'} · {unit.stored ? '已入库' : '待入库'}
                    </p>
                    {unit.holds.map((h) => (
                        <p key={h.id} className="text-om-blocked">
                            冻结 #{h.id} · {h.card_id ? '单台' : '整批'} · {h.reason}
                        </p>
                    ))}
                    {unit.rework && (
                        <p>
                            返工单 #{unit.rework.id} ·{' '}
                            {{ open: '待签收', claimed: '返工中', awaiting_retest: '待复测' }[unit.rework.status]} ·{' '}
                            {unit.rework.reason}
                        </p>
                    )}
                </section>
            )}
            <section
                key={[area, order?.id, unit?.id, step?.number, unit?.cycle].join('-')}
                className="grid gap-4 md:grid-cols-2"
            >
                {area === 'production' && (
                    <>
                        {order &&
                            operator &&
                            actions('首站登记上线', 'launch', selectedOrder, [
                                field('psn', '过程码（留空自动发号）', { optional: true }),
                                station,
                            ])}
                        {unit && operator && (
                            <>
                                {actions('绑定成品 SN', 'label', selectedUnit, [field('sn', '成品 SN'), station])}
                                {step?.timed && actions('工位开工', 'start', selectedUnit, unitStation)}
                                {step && actions('绑定部件', 'bind', selectedUnit, [station, lot, amount])}
                                {step?.traveler?.class && <Link className="text-om-accent font-semibold" href={'/operator/work-order/'+order.id+'/traveler?unit='+unit.serial_id}>打开本台工艺流转卡办理当前工序</Link>}
                                {step && !step.traveler?.class &&
                                    actions(
                                        '确认工序完工',
                                        'finish',
                                        selectedUnit,
                                        [
                                            ...unitStation,
                                            field('checks', '完工确认', {
                                                type: 'checks',
                                                initial: [],
                                                options: checks,
                                            }),
                                        ],
                                        {
                                            children: step.instruction && <p className="text-sm">{step.instruction}</p>,
                                        },
                                    )}
                                {unit.components.some((c) => !c.unbound_at) &&
                                    actions('拆下部件', 'remove', selectedUnit, [
                                        station,
                                        choice(
                                            'component_id',
                                            '在装部件',
                                            unit.components
                                                .filter((c) => !c.unbound_at)
                                                .map((c) => option(c.id, c.identifier)),
                                        ),
                                        reason,
                                    ])}
                            </>
                        )}
                    </>
                )}
                {area === 'materials' && (
                    <>
                        {order && <div className="md:col-span-2"><MaterialReadyList availability={order.available_materials}/></div>}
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
                                field('material_revision', '超领物料版本', { optional: true }),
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
                        {unit &&
                            quality &&
                            actions('登记 IPQC 巡检', 'ipqc', selectedUnit, [
                                choice('number', '巡检工序', unitSteps, step?.number),
                                choice('passed', '检验判定', [option(1, '合格'), option(0, '不合格')]),
                                choice('scope', '影响范围', [option('unit', '本台'), option('batch', '整批')], 'unit'),
                                reason,
                            ])}
                        {unit &&
                            quality &&
                            unit.holds.some((h) => h.kind === 'ipqc') &&
                            actions('解除巡检冻结', 'clear-hold', selectedUnit, [
                                choice(
                                    'hold_id',
                                    '冻结记录',
                                    unit.holds.filter((h) => h.kind === 'ipqc').map((h) => option(h.id, h.reason)),
                                ),
                                reason,
                            ])}
                        {unit &&
                            quality &&
                            actions('开单台返工单', 'rework', selectedUnit, [
                                choice('number', '返工工序', unitSteps),
                                choice(
                                    'test_step',
                                    '复测工序',
                                    unit.plan.steps.filter((s) => s.test).map((s) => option(s.number, s.name)),
                                ),
                                reason,
                            ])}
                        {unit?.rework?.status === 'open' &&
                            operator &&
                            actions('扫码签收返工单', 'claim', selectedUnit, [])}
                        {unit?.rework?.status === 'claimed' &&
                            operator &&
                            actions('登记返工完成', 'repair', selectedUnit, [reason])}
                        {unit &&
                            quality &&
                            actions('质量补录测试结果', 'supplement', selectedUnit, [
                                station,
                                field('run_id', '测试运行号'),
                                choice('verdict', '测试判定', [option('pass', '合格'), option('fail', '不合格')]),
                                field('ended_at', '实际测试结束时间', { type: 'datetime-local' }),
                                field('original', '原始测试记录', { type: 'file' }),
                                reason,
                            ])}
                        {unit &&
                            final &&
                            actions('FQC 逐台签放行', 'fqc', selectedUnit, [
                                field('checks', '成品必检项', { type: 'checks', initial: [], options: unit.plan.fqc }),
                            ])}
                        {unit && (
                            <div className={panel}>
                                <h3 className="font-semibold">检验与返工履历</h3>
                                {unit.tests.map((t) => (
                                    <p key={'t' + t.id}>
                                        {t.run_key} · {t.verdict} · {t.source === 'manual' ? '质量补录' : t.source === 'simulation' ? '本机模拟测试台' : '设备'}{' '}
                                        {t.evidence_sha256 && <a href={url + '/evidence/' + t.id}>原始记录</a>}
                                    </p>
                                ))}
                                {unit.inspections.map((q) => (
                                    <p key={'i' + q.id}>
                                        IPQC · 工序 {q.step_no} · {q.passed ? '合格' : '不合格'} · {q.observations}
                                    </p>
                                ))}
                                {unit.reworks.map((r) => (
                                    <p key={'r' + r.id}>
                                        返工 #{r.id} · {r.reason} · {r.repair_notes}
                                    </p>
                                ))}
                            </div>
                        )}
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
                                        { receipt_id: r.id, side: 'engineering' },
                                        [],
                                    )}
                                {r.resolution?.deviation &&
                                    !r.resolution.purchasing_by &&
                                    purchasing &&
                                    actions(
                                        '采购会签让步接收',
                                        'approve-resolution',
                                        { receipt_id: r.id, side: 'purchasing' },
                                        [],
                                    )}
                            </div>
                        ))}
                    </>
                )}
                {area === 'shipping' && (
                    <>
                        {unit &&
                            warehouse &&
                            actions('成品扫码入库', 'store-product', selectedUnit, [field('bin', '成品库位码')])}
                        {unit?.stored &&
                            warehouse &&
                            actions('撤销未包装成品入库', 'reverse-product', selectedUnit, [reason])}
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
                                        lookup({ sales_order: salesFilter.trim() });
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
                                            onClick={() => lookup({ serial: u.serial_no || u.psn })}
                                        >
                                            {u.serial_no || u.psn}
                                        </button>{' '}
                                        · {u.order_no} · {u.unbound_at ? '已拆下' : '在装'} {u.unbind_reason}
                                    </p>
                                ))}
                                {!page.traceLots.length && !page.traceUnits.length && <p>没有关联记录。</p>}
                            </div>
                        )}
                        {unit && (
                            <>
                                <div className={panel}>
                                    <h3 className="font-semibold">零部件与库存去向</h3>
                                    {unit.components.map((c) => (
                                        <p key={c.id}>
                                            {c.identifier} · {c.material?.name} ·{' '}
                                            {c.unbound_at ? '已拆下 · ' + c.unbind_reason : '在装'}
                                        </p>
                                    ))}
                                    {unit.stock_location && <p>成品库位 {unit.stock_location}</p>}
                                    {unit.shipment && (
                                        <p>
                                            发运单 {unit.shipment.shipment_no} · 销售单 {unit.shipment.erp_reference}
                                        </p>
                                    )}
                                </div>
                                <div className={panel}>
                                    <h3 className="font-semibold">整机作业履历</h3>
                                    {unit.history.map((h) => (
                                        <div key={h.id} className="border-b border-om-line py-2">
                                            <p>
                                                {formatDateTime(h.processed_at)} · {h.operator?.name} ·{' '}
                                                {h.workstation?.name} ·{' '}
                                                {{
                                                    unit_started: '上线',
                                                    unit_step_completed: '工序完工',
                                                    ipqc: '巡检',
                                                    test: '测试',
                                                    component_bound: '绑定部件',
                                                    component_unbound: '拆件',
                                                    fqc_signed: 'FQC 放行',
                                                    finished_stock_received: '成品入库',
                                                    serial_rework_open: '开返工单',
                                                    rework_claim: '签收返工',
                                                    rework_repair: '返工完成',
                                                    packed: '包装',
                                                    shipped: '发运',
                                                    label_applied: '贴标',
                                                    ipqc_hold_cleared: '解除巡检冻结',
                                                }[h.parameters?.event] || h.parameters?.event}
                                            </p>
                                            <span>
                                                {h.parameters?.identifier ||
                                                    h.parameters?.reason ||
                                                    h.parameters?.run_id}{' '}
                                                {h.result}
                                            </span>
                                            {(h.parameters?.steps || []).map((s, i) => (
                                                <p className="text-sm text-om-muted" key={i}>
                                                    {s.name || s.id} {s.duration_ms != null && s.duration_ms + ' ms'} ·{' '}
                                                    {(s.measurements || [])
                                                        .map((m) =>
                                                            [m.name, m.value, m.unit]
                                                                .filter((v) => v != null)
                                                                .join(' '),
                                                        )
                                                        .join('，')}
                                                </p>
                                            ))}
                                        </div>
                                    ))}
                                </div>
                            </>
                        )}
                    </>
                )}
                {area === 'setup' && (
                    <>
                        {allowed('create work orders') &&
                            actions('下达并接收工单', 'create-order', {}, [
                                field('order_no', '新工单号'),
                                field('sales_order', '关联销售单号', { optional: true }),
                                choice('revision_id', '已发布产品版本', revs, revs.length===1?revs[0].value:''),
                                choice('line_id', '生产线', lineOpts, lineOpts.length===1?lineOpts[0].value:''),
                                field('quantity', '计划台数', { type: 'number', min: 1, step: 1 }),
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
Workbench.layout = (page) => <OperatorLayout>{page}</OperatorLayout>;
