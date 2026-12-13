import React, { useId, useState } from 'react';
import { Link } from 'react-router-dom';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';
import SecondaryAuthModal from './SecondaryAuthModal.jsx';

const travelerPath = (row) => `/orders/${row.work_order_id}?unit=${row.unit_id}`;

export default function FqcQueueTab({ onChange = () => {} }) {
    const [selected, setSelected] = useState(null);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [receipt, setReceipt] = useState(null);
    const queue = useQualityQuery(`${QUALITY_API}/fqc-queue?page=${page}&per_page=12`, revision);
    const rows = (queue.data ?? []).filter((row) => !queue.loading || row.unit_id !== receipt?.unitId);

    function record(result) {
        setReceipt({ ...result, sn: selected.sn, unitId: selected.unit_id, orderId: selected.work_order_id });
        setSelected(null);
        setRevision((value) => value + 1);
        onChange();
    }

    return (
        <div className="grid gap-4">
            {receipt?.rejected && <InlineAlert tone="ok">整机 {receipt.sn} 已打回返工。</InlineAlert>}
            {receipt?.receipt?.verified && <Card title="FQC 放行签名回执" actions={<Badge tone="ok">签名已验证</Badge>}>
                <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-2 text-sm mes-numeric">
                    <dt>成品 SN</dt><dd>{receipt.sn}</dd>
                    <dt>签名编号</dt><dd className="break-all">{receipt.receipt.id}</dd>
                    <dt>核验方式</dt><dd>{receipt.signature?.method === 'pin' ? 'PIN' : '密码'}</dd>
                    <dt>核验时间</dt><dd>{formatDateTime(receipt.receipt.verified_at)}</dd>
                </dl>
            </Card>}
            <Card title="待 FQC 放行" actions={<Button variant="secondary" disabled={queue.loading} onClick={() => setRevision((value) => value + 1)}>刷新</Button>}>
                {queue.loading && <p role="status">正在读取待放行整机…</p>}
                {queue.error && <InlineAlert tone="danger">{qualityError(queue.error)}</InlineAlert>}
                {!queue.loading && !queue.error && !rows.length && <EmptyState title="暂无待放行整机" />}
                {rows.length > 0 && <div className="mes-table">
                    <div className="mes-table__scroll">
                        <table aria-label="待 FQC 放行">
                            <thead><tr>{['工单', '成品 SN', '产品 / 版本', '已通过工序', '操作'].map((label) => <th key={label} scope="col">{label}</th>)}</tr></thead>
                            <tbody>{rows.map((row) => <QueueRow key={row.card_id} row={row} onSelect={setSelected} />)}</tbody>
                        </table>
                    </div>
                </div>}
                <QualityPager meta={queue.meta} onPage={setPage} />
            </Card>
            <AnimatedDrawer open={Boolean(selected)} title="FQC 放行检查" onClose={() => setSelected(null)}>
                {selected && <FqcChecklist key={selected.unit_id} row={selected} onVerified={record} />}
            </AnimatedDrawer>
        </div>
    );
}

function QueueRow({ row, onSelect }) {
    const traveler = useQualityQuery(`${MES_API}/orders/${row.work_order_id}/traveler?unit_id=${row.unit_id}`);
    const detail = traveler.data;
    const product = detail?.order?.productType ?? detail?.order?.product_type;
    const steps = detail?.steps ?? [];
    return (
        <tr className="mes-numeric">
            <td><Link className="underline text-mes-teal-hover" to={travelerPath(row)}>{detail?.order?.order_no ?? `#${row.work_order_id}`}</Link></td>
            <td>{row.sn}</td>
            <td>{detail ? `${product?.name ?? product?.code ?? '—'} / ${detail.route?.revision ?? '—'}` : '—'}</td>
            <td>{detail ? `${steps.filter((step) => step.state === 'completed').length} / ${steps.length}` : '—'}</td>
            <td>
                <Button variant="secondary" disabled={!detail} onClick={() => onSelect({ ...row, detail })}>签署 FQC 放行</Button>
                {traveler.error && <p className="mes-muted text-sm">无法读取该台的检验要求</p>}
            </td>
        </tr>
    );
}

function FqcChecklist({ row, onVerified }) {
    const [checked, setChecked] = useState([]);
    const [signing, setSigning] = useState(null);
    const selectId = useId();
    const checks = row.detail.route?.fqc ?? [];
    const workstations = row.detail.workstations ?? [];
    const stationMap = new Map(workstations.map((stationRow) => [stationRow.id, stationRow]));
    const routeSteps = new Map((row.detail.route?.steps ?? []).map((step) => [Number(step.number), step]));
    const workSteps = (row.detail.steps ?? []).filter((step) => !routeSteps.get(Number(step.number))?.traveler?.pack_to_stock
        && !step.traveler?.pack_to_stock && !step.actions?.some((action) => action.kind === 'pack_to_stock'));
    const finalStep = workSteps.at(-1);
    const targets = workSteps.filter((step) => step.state === 'completed').map((step) => ({
        value: step.number, label: `工序 ${step.number} · ${routeSteps.get(Number(step.number))?.name ?? step.name ?? '已完工'}`,
    }));
    const stations = finalStep?.station_choices ?? [];
    const [station, setStation] = useState('');
    const [rejecting, setRejecting] = useState(false);
    const [error, setError] = useState('');

    async function reject(event) {
        event.preventDefault();
        if (rejecting || signing) return;
        const form = new FormData(event.currentTarget);
        setRejecting(true);
        setError('');
        try {
            await api(`${QUALITY_API}/fqc/reject`, { method: 'POST', body: {
                unit_id: row.unit_id, target_step: Number(form.get('target_step')), reason: form.get('reason').trim(),
            } });
            onVerified({ rejected: true });
        } catch (failure) {
            const message = qualityError(failure);
            setError(/\p{Script=Han}/u.test(message) ? message : '打回失败，请核对工序和终检状态后重试。');
        } finally {
            setRejecting(false);
        }
    }

    const stationLabel = (id) => {
        const info = stationMap.get(Number(id));
        return info ? `${info.code} · ${info.name}` : `工位 #${id}`;
    };

    return (
        <div className="grid gap-4">
            <p className="mes-numeric">工单 {row.detail.order?.order_no ?? row.work_order_id} · SN {row.sn}</p>
            <Link className="text-mes-teal-hover underline" to={travelerPath(row)}>查看整机流转卡</Link>
            <fieldset className="grid gap-2">
                <legend className="mb-2 font-semibold">逐项确认成品检验要求</legend>
                {!checks.length && <p className="text-sm mes-muted">此版本没有额外的终检勾选项。</p>}
                {checks.map((item) => (
                    <label key={item} className="flex min-h-11 items-center gap-3 rounded-lg border border-mes-border p-2">
                        <input type="checkbox" checked={checked.includes(item)} onChange={(event) => {
                            setChecked(event.target.checked ? [...checked, item] : checked.filter((value) => value !== item));
                        }} />
                        {item}
                    </label>
                ))}
            </fieldset>
            {stations.length > 0 && <Select id={selectId} label="终检工位（可选）" value={station} onChange={(event) => setStation(event.target.value)}
                options={[{ value: '', label: '无需指定工位（独立 FQC 放行）' }, ...stations.map((id) => ({ value: id, label: stationLabel(id) }))]} />}
            <Button disabled={rejecting || checked.length !== checks.length}
                onClick={() => setSigning({ unit_id: row.unit_id, checks: checked, ...(station ? { station_id: Number(station) } : {}) })}>
                确认清单并进入签署
            </Button>
            <details className="rounded-lg border border-mes-border p-3">
                <summary className="cursor-pointer font-semibold">FQC 不合格 / 打回返工</summary>
                {targets.length ? <form className="mt-3 grid gap-3" onSubmit={reject}>
                    <Select name="target_step" label="返工工序" options={targets} required />
                    <Input name="reason" label="打回原因" required pattern=".*\S.*" maxLength={1500} />
                    {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                    <Button type="submit" variant="danger" disabled={rejecting || Boolean(signing)}>确认打回返工</Button>
                </form> : <p className="mes-muted">暂无可返工的已完成工序。</p>}
            </details>
            <SecondaryAuthModal open={Boolean(signing)} title="签署 FQC 放行" endpoint={`${QUALITY_API}/fqc`} payload={signing}
                summary={<div><p className="mes-numeric">成品 SN <strong>{row.sn}</strong></p><p>已确认 {checked.length} 项终检要求</p></div>}
                onClose={() => setSigning(null)} onVerified={onVerified} />
        </div>
    );
}
