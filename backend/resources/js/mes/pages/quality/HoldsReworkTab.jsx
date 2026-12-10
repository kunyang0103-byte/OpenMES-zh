import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { AnimatedDrawer, AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';
import SecondaryAuthModal from './SecondaryAuthModal.jsx';

const reason = { name: 'reason', label: '原因 / 说明', maxLength: 1000 };
const serialField = { name: 'serial', label: '整机 SN / PSN', scanner: true, maxLength: UNIT_IDENTIFIER_MAX_LENGTH };
const clearDispositionField = {
    name: 'disposition',
    label: '处置方式',
    type: 'select',
    defaultValue: '',
    options: [
        { value: '', label: '标准解冻' },
        { value: 'concession', label: '受控让步放行' },
    ],
};
const concessionRefField = {
    name: 'concession_ref',
    label: '让步审批单号',
    maxLength: 200,
    showWhen: (values) => values.disposition === 'concession',
};
const orderField = { name: 'order_id', label: '工单 ID', type: 'number' };
const stepField = { name: 'step', label: '工序号', type: 'number' };
const stationField = { name: 'station_id', label: '实际工位 ID', type: 'number', required: false };
const bindingField = { name: 'binding_id', label: '部件绑定 ID', type: 'number' };

const reworkActions = [
    { title: '发起返工', path: '/rework', fields: [serialField, { ...stepField, label: '返工工序号' }, { name: 'test_step', label: '复测工序号', type: 'number' }, reason] },
    { title: '认领', path: '/rework/claim', fields: [serialField, { name: 'scanned_unit', label: '回扫本台 SN / PSN', scanner: true }, stationField] },
    { title: '登记修复', path: '/rework/repair', fields: [serialField, stationField, { ...reason, label: '修复与换件说明' }] },
    { title: '授权复测', path: '/rework/authorize-retest', signed: true, fields: [
        serialField, { ...stepField, label: '失败测试工序号' }, { name: 'report_id', label: '失败测试报告 ID', type: 'number' }, reason,
    ] },
];
const scrapActions = [
    { title: '登记整机报废', path: '/scrap', fields: [
        serialField, orderField, { name: 'approval_reference', label: '企业报废批准编号', maxLength: 150 },
        { name: 'approved_by_name', label: '企业批准人', maxLength: 100 },
        { name: 'approved_on', label: '批准日期', type: 'date' }, reason,
    ] },
    { title: 'PMC 授权补投', path: '/scrap/replacement', fields: [serialField, orderField] },
    { title: '批准拆件回收', path: '/salvage', fields: [bindingField, reason] },
    { title: '登记拆件', path: '/salvage', fields: [bindingField, { name: 'part', label: '回扫拆下件条码', scanner: true, maxLength: 255 }, reason] },
    { title: '回收件质量放行', path: (body) => `/salvage/${body.binding_id}/release`, signed: true, fields: [
        bindingField, { name: 'location', label: '可用物料库位', scanner: true, maxLength: 100 }, reason,
    ] },
    { title: '回收件质量拒收', path: (body) => `/salvage/${body.binding_id}/reject`, signed: true, fields: [bindingField, reason] },
];

const holdLabels = { process_inspection: '检验 NG', ipqc: '巡检冻结', test: '测试 NG', bad_part: '坏件冻结', rework: '返工冻结' };
const unitStatuses = { shipped: '已发运', scrapped: '已报废', blocked: '已冻结', ready: '待生产', in_progress: '生产中', packed: '已包装', active: '生产中' };
const reworkStatuses = { open: '待认领', claimed: '修复中', awaiting_retest: '待复测', closed: '已关闭' };

export default function HoldsReworkTab({ onChange = () => {} }) {
    const [action, setAction] = useState(null);
    const [lotOpen, setLotOpen] = useState(false);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const [serial, setSerial] = useState('');
    const [lookup, setLookup] = useState('');
    const trace = useQualityQuery(lookup ? `${MES_API}/trace/search?type=serial&q=${encodeURIComponent(lookup)}` : null, revision);
    const unit = trace.data?.unit;
    const traveler = useQualityQuery(unit ? `${MES_API}/orders/${unit.order_id}/traveler?unit_id=${unit.id}` : null, revision);
    const holds = useQualityQuery(`${QUALITY_API}/holds?active=1&page=${page}&per_page=20`, revision);
    const reworks = traveler.data?.reworks ?? [];
    const activeWork = reworks.find((work) => !work.closed_at);
    const failedReport = traveler.data?.test_reports?.flatMap((group) => (group.reports ?? []).map((report) => ({ ...report, step: group.step })))
        .filter((report) => report.failure_hold_id && !report.reviewed_at).at(-1);

    function refresh() {
        setRevision((value) => value + 1);
        onChange();
    }

    function complete(result, current) {
        const recovery = result?.decision === 'released' && result.recovered_lot_id ? ` · 回收批次 REC-${result.id}` : '';
        setNotice(`${current.title}完成${recovery}`);
        setAction(null);
        refresh();
    }

    const columns = [
        { key: 'id', label: '冻结号', numeric: true },
        { key: 'scope', label: '范围', render: (row) => row.card_id ? `单台 · 卡 #${row.card_id}` : `批次 #${row.batch_id}` },
        { key: 'kind', label: '类型', render: (row) => holdLabels[row.kind] ?? row.kind },
        { key: 'step_no', label: '工序', numeric: true },
        { key: 'reason', label: '冻结原因' },
        { key: 'action', label: '操作', sortable: false, render: (row) => (
            ['ipqc', 'process_inspection'].includes(row.kind) ? <Button variant="secondary" onClick={() => setAction({
                title: '解冻', subject: `冻结 #${row.id} · ${row.reason}`, path: '/holds/clear', signed: true,
                fields: row.kind === 'process_inspection'
                    ? [serialField, clearDispositionField, concessionRefField, { ...reason, label: '解冻原因' }]
                    : [serialField, { ...reason, label: '解冻原因' }],
                fixed: { hold_id: row.id },
            })}>解冻</Button> : <span className="mes-muted">按原处置流程解除</span>
        ) },
    ];

    function start(config, defaults = {}) {
        setAction({ ...config, defaults: { serial: unit?.sn ?? unit?.psn ?? serial.trim(), order_id: unit?.order_id, ...defaults } });
    }

    return (
        <div className="grid gap-4">
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <Card title="活动冻结" actions={<div className="mes-button-row">
                <Button variant="secondary" disabled={holds.loading} onClick={refresh}>刷新</Button>
                <Button onClick={() => setLotOpen(true)}>批次停用与影响范围追查</Button>
            </div>}>
                {holds.error && <InlineAlert tone="danger">{qualityError(holds.error)}</InlineAlert>}
                <DataTable label="活动冻结" columns={columns} rows={holds.data ?? []} loading={holds.loading} searchable={false} />
                <QualityPager meta={holds.meta} onPage={setPage} />
            </Card>
            <Card title="返工与复测" className="grid gap-3">
                <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                    event.preventDefault();
                    if (lookup === serial.trim()) refresh();
                    else setLookup(serial.trim());
                }}>
                    <Input label="查询整机 SN / PSN" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} value={serial} onChange={(event) => setSerial(event.target.value)} />
                    <Button type="submit" variant="secondary">查看返工记录</Button>
                </form>
                {(trace.error || traveler.error) && <InlineAlert tone="danger">{qualityError(trace.error ?? traveler.error)}</InlineAlert>}
                {(trace.loading || traveler.loading) && <p role="status">正在读取整机记录…</p>}
                {unit && <div className="text-sm mes-numeric">
                    <Link className="text-mes-teal-hover underline" to={`/orders/${unit.order_id}?unit_id=${unit.id}`}>{unit.sn ?? unit.psn} · 查看流转卡</Link>
                    <p>{activeWork ? `返工 #${activeWork.id} · ${reworkStatuses[activeWork.status] ?? activeWork.status} · 工序 ${activeWork.target_step} → ${activeWork.test_step}` : '暂无活动返工'}</p>
                </div>}
                <div className="mes-button-row">
                    {reworkActions.map((config) => <Button key={config.title} variant="secondary" onClick={() => start(config, {
                        step: config.signed ? failedReport?.step : undefined, report_id: failedReport?.id,
                        station_id: traveler.data?.steps?.find((step) => step.number === activeWork?.target_step)?.station_id,
                    })}>{config.title}</Button>)}
                </div>
            </Card>
            <Card title="整机报废与拆件回收（REC-*）" className="grid gap-3">
                <div className="mes-button-row">
                    {scrapActions.map((config) => <Button key={config.title} variant="secondary" onClick={() => start(config)}>{config.title}</Button>)}
                </div>
                {unit?.status === 'scrapped' && traveler.data?.materials?.length > 0 && <DataTable label="报废整机部件"
                    searchable={false} rows={traveler.data.materials} columns={[
                        { key: 'id', label: '绑定 ID', numeric: true }, { key: 'identifier', label: '部件条码' },
                        { key: 'material', label: '物料', render: (row) => row.material?.code ?? '—' },
                        { key: 'unbound_at', label: '状态', render: (row) => row.unbound_at ? '已拆下' : '仍在装' },
                    ]} />}
            </Card>
            <AnimatedDrawer open={lotOpen} title="批次停用与影响范围追查" onClose={() => setLotOpen(false)}>
                {lotOpen && <LotImpact onChange={refresh} />}
            </AnimatedDrawer>
            {action && <QualityAction key={action.title} action={action} onClose={() => setAction(null)} onDone={(result) => complete(result, action)} />}
        </div>
    );
}

function LotImpact({ onChange }) {
    const [lotId, setLotId] = useState('');
    const [lookup, setLookup] = useState('');
    const [revision, setRevision] = useState(0);
    const [action, setAction] = useState(null);
    const impact = useQualityQuery(lookup ? `${QUALITY_API}/holds/impact?lot_id=${encodeURIComponent(lookup)}` : null, revision);
    const stop = impact.data?.active_stop;
    const lot = impact.data?.lot;
    const affected = impact.data?.affected_units ?? [];

    return (
        <div className="grid gap-4">
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                event.preventDefault();
                setLookup(lotId);
                setRevision((value) => value + 1);
            }}>
                <Input label="物料批次 ID" type="number" min="1" value={lotId} onChange={(event) => setLotId(event.target.value)} required />
                <Button type="submit">查询影响范围</Button>
            </form>
            {impact.loading && <p role="status">正在追查在制及已发运整机…</p>}
            {impact.error && <InlineAlert tone="danger">{qualityError(impact.error)}</InlineAlert>}
            {lot && <>
                <div className="mes-button-row mes-numeric">
                    <strong>{lot.lot_number}</strong>
                    <Badge tone={stop ? 'danger' : 'neutral'}>{stop ? '已停用' : '未停用'}</Badge>
                    <span className="text-sm mes-muted">已发运 {affected.filter((unit) => unit.status === 'shipped').length} 台 · 共 {affected.length} 台</span>
                </div>
                <DataTable label="受影响整机" rows={affected} searchable={false} columns={[
                    { key: 'sn', label: 'SN / PSN', render: (row) => row.sn ?? row.psn },
                    { key: 'order_id', label: '工单', numeric: true },
                    { key: 'status', label: '状态', render: (row) => <Badge tone={row.status === 'shipped' ? 'warning' : 'neutral'}>{unitStatuses[row.status] ?? row.status}</Badge> },
                ]} />
                <Button disabled={impact.loading} variant={stop ? 'secondary' : 'danger'} onClick={() => setAction(stop
                    ? { title: '解冻批次', path: '/holds/clear', signed: true, subject: lot.lot_number, fields: [reason], fixed: { stop_id: stop.id } }
                    : { title: '停用批次', path: '/holds/lot-stop', subject: lot.lot_number, fields: [reason], fixed: { lot_id: lot.id } })}>
                    {stop ? '解冻批次' : '停用批次'}
                </Button>
            </>}
            {action && <QualityAction action={action} onClose={() => setAction(null)} onDone={() => {
                setAction(null);
                setRevision((value) => value + 1);
                onChange();
            }} />}
        </div>
    );
}

function QualityAction({ action, onClose, onDone }) {
    const [signing, setSigning] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [values, setValues] = useState(() => Object.fromEntries(action.fields.map((field) => [
        field.name, action.defaults?.[field.name] ?? field.defaultValue ?? '',
    ])));
    const visibleFields = action.fields.filter((field) => !field.showWhen || field.showWhen(values));

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        const form = new FormData(event.currentTarget);
        const body = { ...action.fixed };
        for (const field of visibleFields) {
            const value = form.get(field.name)?.trim();
            if (value) body[field.name] = field.type === 'number' ? Number(value) : value;
        }
        const path = typeof action.path === 'function' ? action.path(body) : action.path;
        const endpoint = `${QUALITY_API}${path}`;
        if (action.signed) {
            setSigning({ endpoint, body });
            return;
        }
        setBusy(true);
        setError('');
        try {
            const { data } = await api(endpoint, { method: 'POST', body });
            onDone(data);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <>
        <AnimatedModal open title={action.title} onClose={() => { if (!busy) onClose(); }}>
            <form className="grid gap-3" onSubmit={submit}>
                {action.subject && <p className="mes-numeric">{action.subject}</p>}
                {visibleFields.map(({ showWhen, defaultValue, ...field }) => field.type === 'select'
                    ? <Select key={field.name} name={field.name} label={field.label} options={field.options}
                        value={values[field.name] ?? ''}
                        onChange={(event) => setValues((prev) => ({ ...prev, [field.name]: event.target.value }))} />
                    : <Input key={field.name} required min={field.type === 'number' ? 1 : undefined}
                        defaultValue={action.defaults?.[field.name] ?? ''} {...field} />)}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <Button type="submit" disabled={busy}>{action.signed ? '进入签署' : action.title}</Button>
            </form>
        </AnimatedModal>
        <SecondaryAuthModal open={Boolean(signing)} title={action.title} endpoint={signing?.endpoint} payload={signing?.body}
            summary={<div className="grid gap-1 text-sm">
                {action.subject && <strong className="mes-numeric">{action.subject}</strong>}
                {visibleFields.map((field) => signing?.body[field.name] != null && (
                    <p key={field.name}>{field.label} · {signing.body[field.name]}</p>
                ))}
            </div>}
            onClose={() => setSigning(null)} onVerified={onDone} />
    </>;
}
