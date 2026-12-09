import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { motion, useReducedMotion } from 'motion/react';
import { Check } from 'lucide-react';
import { AnimatedModal, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api } from '../../lib/api.js';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';

const endpoint = `${QUALITY_API}/bad-parts`;
const statuses = {
    registered: '已登记', quarantined: '已入待处理区', reissue_requested: '待紧急补发',
    reissued: '已补发待复装', reinstalled: '已复装待复检', closed: '已关闭', cancelled: '已取消',
};
const stages = ['坏件登记', '扫待处理隔离库位', '发起紧急补发单', '仓库发料/产线签收', '复装绑定新件', '复检关闭'];
const nextStage = { registered: 1, quarantined: 2, reissue_requested: 3, reissued: 4, reinstalled: 5, closed: 6 };
const filters = [['', '全部'], ...Object.entries(statuses).filter(([value]) => value !== 'cancelled')];
const unrestricted = () => true;

function Pipeline({ status }) {
    const current = nextStage[status] ?? -1;
    const reduced = useReducedMotion();
    return (
        <ol aria-label="坏件闭环六步流程" className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-6">
            {stages.map((stage, index) => {
                const done = index < current;
                const active = index === current;
                const style = active ? 'border-mes-teal bg-teal-50 text-mes-teal-hover' : 'border-mes-border bg-mes-canvas';
                return (
                    <motion.li key={stage} aria-current={active ? 'step' : undefined}
                        className={`flex min-h-16 items-center gap-2 rounded-lg border px-2 py-2 text-sm ${style}`}
                        initial={false} animate={{ scale: active && !reduced ? [1, 1.02, 1] : 1 }} transition={{ duration: 0.2 }}>
                        <span className={`grid size-6 shrink-0 place-items-center rounded-full text-xs font-semibold mes-numeric ${done ? 'bg-teal-100 text-mes-teal-hover' : 'bg-white'}`}>
                            {done ? <Check size={14} aria-label="已完成" /> : index + 1}
                        </span>
                        <span>{stage}</span>
                    </motion.li>
                );
            })}
        </ol>
    );
}

export default function BadPartClosedLoopTab({ onChange = () => {}, can = unrestricted }) {
    const [filter, setFilter] = useState('');
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [registration, setRegistration] = useState(false);
    const [updated, setUpdated] = useState(null);
    const query = new URLSearchParams({ page, per_page: 20 });
    if (filter) query.set('status', filter);
    const cases = useQualityQuery(`${endpoint}?${query}`, revision);
    const rows = (cases.data ?? []).map((row) => cases.loading && row.id === updated?.id ? updated : row)
        .filter((row) => !filter || row.status === filter);

    function refresh(row) {
        setUpdated(row);
        setRevision((value) => value + 1);
        onChange();
    }

    return (
        <div className="grid gap-4">
            <Card title="坏件闭环" actions={<div className="mes-button-row">
                <Button variant="secondary" disabled={cases.loading} onClick={() => setRevision((value) => value + 1)}>刷新</Button>
                {(can('execution.operate') || can('execution.quality')) && <Button onClick={() => setRegistration(true)}>+ 登记坏件</Button>}
            </div>}>
                <div className="mes-button-row" role="group" aria-label="坏件状态">
                    {filters.map(([value, label]) => (
                        <Button key={value} variant={filter === value ? 'primary' : 'secondary'} aria-pressed={filter === value}
                            onClick={() => { setFilter(value); setPage(1); }}>
                            {label}{value && cases.meta?.counts?.[value] != null && <span className="mes-numeric">{cases.meta.counts[value]}</span>}
                        </Button>
                    ))}
                </div>
            </Card>
            {cases.loading && <p className="mes-muted" role="status">正在读取坏件…</p>}
            {cases.error && <InlineAlert tone="danger">{qualityError(cases.error)}</InlineAlert>}
            {!cases.loading && !cases.error && !rows.length && <EmptyState title="此状态暂无坏件记录" />}
            <StaggerList className="grid gap-4">
                {rows.map((row) => <StaggerItem key={row.id}><BadPartCase row={row} onChange={refresh} can={can} /></StaggerItem>)}
            </StaggerList>
            <QualityPager meta={cases.meta} onPage={setPage} />
            <AnimatedModal open={registration} title="登记坏件" onClose={() => setRegistration(false)}>
                {registration && <RegisterBadPart onSaved={(row) => {
                    setRegistration(false);
                    setFilter('');
                    setPage(1);
                    refresh(row);
                }} />}
            </AnimatedModal>
        </div>
    );
}

function RegisterBadPart({ onSaved }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        const form = new FormData(event.currentTarget);
        const body = Object.fromEntries([...form].filter(([, value]) => value.trim()).map(([name, value]) => [name, value.trim()]));
        body.raise_hold = form.has('raise_hold');
        setBusy(true);
        setError('');
        try {
            const { data } = await api(endpoint, { method: 'POST', body });
            onSaved(data);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <form onSubmit={submit} className="grid gap-3">
            <Input name="unit_id" label="整机 ID" type="number" min="1" required />
            <Input name="component_id" label="原装件绑定 ID" type="number" min="1" />
            <Input name="material_id" label="物料 ID" type="number" min="1" />
            <Input name="material_revision" label="物料版本" maxLength={80} />
            <Input name="step" label="工序号" type="number" min="1" />
            <Input name="station_id" label="安装工位 ID（留空使用本台工序认领工位）" type="number" min="1" />
            <Input name="retest_step_no" label="复检工序号" type="number" min="1" />
            <Input name="quantity" label="坏件数量" type="number" min="0.001" step="0.001" />
            <Input name="defective_identifier" label="坏件条码" maxLength={128} scanner />
            <Input name="defect_category" label="缺陷类别" maxLength={64} />
            <Input name="defect_reason" label="缺陷描述" maxLength={1500} required />
            <label className="flex items-center gap-2"><input type="checkbox" name="raise_hold" /> 同时冻结整机</label>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <Button type="submit" disabled={busy}>登记坏件</Button>
        </form>
    );
}

function BadPartCase({ row, onChange, can }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [voucher, setVoucher] = useState(null);
    const voucherId = row.emergency_voucher_id ?? voucher?.id;
    const canOperate = can('execution.operate');
    const canQuarantine = canOperate || can('receiving.receive') || can('execution.quality');
    const canClose = can('execution.quality');

    async function advance(action, body) {
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${endpoint}/${row.id}/${action}`, { method: 'POST', body });
            if (data.voucher) setVoucher(data.voucher);
            onChange(data.case ?? data);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    function submit(action, readFields) {
        return (event) => {
            event.preventDefault();
            advance(action, readFields(new FormData(event.currentTarget)));
        };
    }

    return (
        <Card as="article" title={row.case_no} actions={<Badge tone={row.status === 'closed' ? 'ok' : 'info'}>{statuses[row.status] ?? row.status}</Badge>}>
            <div className="grid gap-4">
                <div className="text-sm">
                    <p>{row.defect_reason}</p>
                    <p className="mes-muted mes-numeric">
                        {row.defective_identifier ?? row.material_code ?? '坏件'} · 数量 {row.quantity ?? '—'} · 整机 {row.serial_unit_id}
                        {row.quarantine_bin_code && ` · 隔离库位 ${row.quarantine_bin_code}`}
                    </p>
                </div>
                <Pipeline status={row.status} />
                {row.status === 'registered' && canQuarantine && (
                    <form className="flex flex-wrap items-end gap-2" onSubmit={submit('quarantine-scan', (form) => ({ bin_code: form.get('bin_code').trim() }))}>
                        <Input name="bin_code" label="待处理隔离库位" placeholder="扫描隔离库位码" maxLength={128} scanner required />
                        <Button type="submit" disabled={busy}>确认隔离入库</Button>
                    </form>
                )}
                {row.status === 'quarantined' && canOperate && (
                    <Button className="justify-self-start" disabled={busy} onClick={() => advance('emergency-reissue', {})}>发起紧急补发单</Button>
                )}
                {voucherId && <div className="mes-button-row">
                    <Link className="mes-button mes-button--secondary" to={`/warehouse/issues?voucher=${encodeURIComponent(voucherId)}`}>
                        查看补发单 {voucher?.voucher_no ?? `#${voucherId}`}
                    </Link>
                    {row.status === 'reissue_requested' && <span className="text-sm mes-muted">等待仓库发料及产线签收</span>}
                </div>}
                {row.status === 'reissued' && canOperate && <ReinstallForm busy={busy} onSubmit={(body) => advance('reinstall', body)} />}
                {row.status === 'reinstalled' && canClose && (
                    <form className="flex flex-wrap items-end gap-2" onSubmit={submit('close', (form) => ({ [form.get('evidence_type')]: Number(form.get('evidence_id')) }))}>
                        <Select name="evidence_type" label="合格依据" options={[
                            { value: 'retest_id', label: '复测记录' },
                            { value: 'reinspection_id', label: '巡检复检' },
                            { value: 'structured_reinspection_hold_id', label: '检验解冻记录' },
                        ]} />
                        <Input name="evidence_id" label="记录 ID" type="number" min="1" required />
                        <Button type="submit" disabled={busy}>复检关闭</Button>
                    </form>
                )}
                {row.replacement_binding_ids?.length > 0 && <p className="text-sm mes-numeric">新件绑定 {row.replacement_binding_ids.join('、')}</p>}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </div>
        </Card>
    );
}

function ReinstallForm({ onSubmit, busy }) {
    const [rows, setRows] = useState([0]);
    const [nextRow, setNextRow] = useState(1);

    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const replacements = rows.map((id) => ({
            replacement_identifier: form.get(`part-${id}`).trim(),
            ...(form.get(`qty-${id}`) && { quantity: form.get(`qty-${id}`) }),
            ...(form.get(`substitute-${id}`) && { substitute_approval_id: Number(form.get(`substitute-${id}`)) }),
        }));
        const notes = form.get('repair_notes').trim();
        const station = form.get('station_id');
        onSubmit({ replacements, ...(station && { station_id: Number(station) }), ...(notes && { repair_notes: notes }) });
    }

    return (
        <form className="grid gap-3 rounded-lg border border-mes-border p-3" onSubmit={submit}>
            <Input name="station_id" label="安装工位 ID（留空使用本台工序认领工位）" type="number" min="1" />
            {rows.map((id) => <div className="flex flex-wrap items-end gap-2" key={id}>
                <Input label="新件条码 / 批号" name={`part-${id}`} maxLength={128} scanner required />
                <Input label="本批数量" name={`qty-${id}`} type="number" min="0.001" step="0.001" required={rows.length > 1} />
                <Input label="代料批准 ID（如有）" name={`substitute-${id}`} type="number" min="1" />
                {rows.length > 1 && <Button variant="ghost" onClick={() => setRows(rows.filter((value) => value !== id))}>移除</Button>}
            </div>)}
            <Input label="复装说明" name="repair_notes" maxLength={1500} />
            <div className="mes-button-row">
                <Button variant="secondary" disabled={busy || rows.length >= 50}
                    onClick={() => { setRows([...rows, nextRow]); setNextRow(nextRow + 1); }}>添加批次</Button>
                <Button type="submit" disabled={busy}>复装绑定新件</Button>
            </div>
        </form>
    );
}
