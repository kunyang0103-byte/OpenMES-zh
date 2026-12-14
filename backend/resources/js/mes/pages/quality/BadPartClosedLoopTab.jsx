import React, { useEffect, useRef, useState } from 'react';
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

async function badPartError(failure) {
    const message = qualityError(failure);
    if (/\p{Script=Han}/u.test(message)) return message;
    const catalog = await import('../../../../../lang/zh-CN.json').catch(() => null);
    return Object.hasOwn(catalog?.default ?? {}, message) ? catalog.default[message] : '坏件操作未完成，请核对物料、工序和单据状态后重试。';
}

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
    const quarantineBins = cases.meta?.quarantine_bins ?? [];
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
                {rows.map((row) => <StaggerItem key={row.id}>
                    <BadPartCase row={row} onChange={refresh} can={can} quarantineBins={quarantineBins} />
                </StaggerItem>)}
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
            setError(await badPartError(failure));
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
            <Input name="quantity" label="坏件数量" type="number" min="0.0001" step="0.0001" />
            <Input name="defective_identifier" label="坏件条码" maxLength={128} scanner />
            <Input name="defect_category" label="缺陷类别" maxLength={64} />
            <Input name="defect_reason" label="缺陷描述" maxLength={1500} required />
            <label className="flex items-center gap-2"><input type="checkbox" name="raise_hold" /> 同时冻结整机</label>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <Button type="submit" disabled={busy}>登记坏件</Button>
        </form>
    );
}

function BadPartCase({ row, onChange, can, quarantineBins = [] }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [voucher, setVoucher] = useState(null);
    const [binCode, setBinCode] = useState(quarantineBins.length === 1 ? quarantineBins[0].code : '');
    const autoFilled = useRef(quarantineBins.length === 1);
    const trimmedBin = binCode.trim();
    const voucherId = row.emergency_voucher_id ?? voucher?.id;
    const canOperate = can('execution.operate');
    const canQuarantine = canOperate || can('receiving.receive') || can('execution.quality');
    const canClose = can('execution.quality');
    const canCancel = canOperate || canClose || can('execution.supervise');
    const evidences = row.eligible_close_evidences ?? [];
    const [cancelling, setCancelling] = useState(false);
    const [inspectionSaved, setInspectionSaved] = useState(false);

    useEffect(() => {
        if (!autoFilled.current && binCode === '' && quarantineBins.length === 1) {
            autoFilled.current = true;
            setBinCode(quarantineBins[0].code);
        }
    }, [binCode, quarantineBins]);

    function updateBinCode(value) {
        autoFilled.current = true;
        setBinCode(value);
    }

    async function advance(action, body) {
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${endpoint}/${row.id}/${action}`, { method: 'POST', body });
            if (data.voucher) setVoucher(data.voucher);
            onChange(data.case ?? data);
        } catch (failure) {
            setError(await badPartError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function saveIpqc(event) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            const notes = new FormData(event.currentTarget).get('notes').trim();
            await api(`${QUALITY_API}/ipqc`, { method: 'POST', body: {
                unit_id: row.serial_unit_id, step: row.close_ipqc_step_no, passed: true, notes,
            } });
            setInspectionSaved(true);
            onChange();
        } catch (failure) {
            setError(await badPartError(failure));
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
        <Card as="article" title={row.case_no} actions={<Badge tone={row.status === 'closed' ? 'ok' : 'info'}>{statuses[row.status] ?? '待核对'}</Badge>}>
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
                    <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                        event.preventDefault();
                        advance('quarantine-scan', { bin_code: trimmedBin });
                    }}>
                        {quarantineBins.length > 0 && (
                            <Select label="选择隔离库位" value={quarantineBins.some((b) => b.code === trimmedBin) ? trimmedBin : ''}
                                onChange={(event) => updateBinCode(event.target.value)} options={[
                                    { value: '', label: '请选择隔离库位' },
                                    ...quarantineBins.map((b) => ({
                                        value: b.code, label: [b.code, b.name, b.warehouse_name].filter(Boolean).join(' · '),
                                    })),
                                ]} />
                        )}
                        <Input name="bin_code" label="待处理隔离库位" placeholder="扫描或输入隔离库位码" maxLength={128} scanner required
                            pattern=".*\S.*" value={binCode} onChange={(event) => updateBinCode(event.target.value)} />
                        <Button type="submit" disabled={busy}>确认隔离入库</Button>
                        {quarantineBins.length === 0 && (
                            <p className="text-xs mes-muted">当前组织尚未启用物料隔离库位，请先在仓储库位中配置。</p>
                        )}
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
                {['registered', 'quarantined', 'reissue_requested'].includes(row.status) && canCancel &&
                    (cancelling ? <form className="flex flex-wrap items-end gap-2" onSubmit={submit('cancel', (form) => ({ reason: form.get('reason').trim() }))}>
                        <Input name="reason" label="作废原因" required pattern=".*\S.*" maxLength={1500} />
                        <Button type="submit" variant="danger" disabled={busy}>确认作废</Button>
                        <Button variant="ghost" disabled={busy} onClick={() => setCancelling(false)}>取消</Button>
                    </form> : <Button className="justify-self-start" variant="ghost" disabled={busy}
                        onClick={() => setCancelling(true)}>作废坏件单</Button>)}
                {row.status === 'reissued' && canOperate && <ReinstallForm busy={busy} candidates={row.candidate_replacement_bindings ?? []}
                    onSubmit={(body) => advance('reinstall', body)} />}
                {row.status === 'reinstalled' && canClose && <>
                    {inspectionSaved && <InlineAlert tone="ok">已登记 IPQC 复检合格，请核对合格依据后关闭坏件单。</InlineAlert>}
                    <form className="flex flex-wrap items-end gap-2" onSubmit={submit('close', (form) => {
                        const [type, id] = form.get('evidence')?.split(':') ?? [form.get('evidence_type'), form.get('evidence_id')];
                        return { [type]: Number(id) };
                    })}>
                        {evidences.length ? <Select name="evidence" label="合格依据" required
                            options={evidences.map((ev) => ({ value: `${ev.type}:${ev.id}`, label: ev.label }))} /> : <>
                            <Select name="evidence_type" label="合格依据" options={[
                                { value: 'retest_id', label: '复测记录' },
                                { value: 'reinspection_id', label: '巡检复检' },
                                { value: 'structured_reinspection_hold_id', label: '检验解冻记录' },
                                { value: 'verified_pass_id', label: '已验证的工序完工记录' },
                            ]} />
                            <Input name="evidence_id" label="记录 ID" type="number" min="1" required />
                        </>}
                        <Button type="submit" disabled={busy}>复检关闭</Button>
                    </form>
                    {!inspectionSaved && row.eligible_close_evidences?.length === 0 && row.serial_unit_id && row.close_ipqc_step_no &&
                        <form className="flex flex-wrap items-end gap-2" onSubmit={saveIpqc}>
                            <Input name="notes" label="IPQC 复检说明" required pattern=".*\S.*" maxLength={1500} />
                            <Button type="submit" variant="secondary" disabled={busy}>登记 IPQC 复检合格</Button>
                        </form>}
                </>}
                {row.replacement_binding_ids?.length > 0 && <p className="text-sm mes-numeric">新件绑定 {row.replacement_binding_ids.join('、')}</p>}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </div>
        </Card>
    );
}

function ReinstallForm({ onSubmit, busy, candidates }) {
    const [rows, setRows] = useState([0]);
    const [nextRow, setNextRow] = useState(1);
    const [selected, setSelected] = useState([]);
    const existing = candidates.filter((row) => selected.includes(row.id));

    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const notes = form.get('repair_notes').trim();
        const station = form.get('station_id');
        const fields = { ...(station && { station_id: Number(station) }), ...(notes && { repair_notes: notes }) };
        if (existing.length) {
            onSubmit({ ...fields, replacement_binding_ids: existing.map((row) => row.id) });
            return;
        }
        const replacements = rows.map((id) => ({
            replacement_identifier: form.get(`part-${id}`).trim(),
            ...(form.get(`qty-${id}`) && { quantity: form.get(`qty-${id}`) }),
            ...(form.get(`substitute-${id}`) && { substitute_approval_id: Number(form.get(`substitute-${id}`)) }),
        }));
        onSubmit({ ...fields, replacements });
    }

    return (
        <form className="grid gap-3 rounded-lg border border-mes-border p-3" onSubmit={submit}>
            <Input name="station_id" label="安装工位 ID（留空使用本台工序认领工位）" type="number" min="1" />
            {candidates.length > 0 && <fieldset className="grid gap-2" disabled={busy}>
                <legend>勾选已装新件，或在下方手动录入批次</legend>
                {candidates.map((row) => <label className="flex items-center gap-2" key={row.id}>
                    <input type="checkbox" name="replacement_binding_ids" value={row.id} checked={selected.includes(row.id)}
                        onChange={(event) => setSelected(event.target.checked ? [...selected, row.id] : selected.filter((id) => id !== row.id))} />
                    {row.identifier} · 数量 {row.quantity} · 绑定 #{row.id}
                </label>)}
            </fieldset>}
            {existing.length === 0 && rows.map((id) => <div className="flex flex-wrap items-end gap-2" key={id}>
                <Input label="新件条码 / 批号" name={`part-${id}`} maxLength={128} scanner required />
                <Input label="本批数量" name={`qty-${id}`} type="number" min="0.0001" step="0.0001" required={rows.length > 1} />
                <Input label="代料批准 ID（如有）" name={`substitute-${id}`} type="number" min="1" />
                {rows.length > 1 && <Button variant="ghost" onClick={() => setRows(rows.filter((value) => value !== id))}>移除</Button>}
            </div>)}
            <Input label="复装说明" name="repair_notes" maxLength={1500} />
            <div className="mes-button-row">
                {existing.length === 0 && <Button variant="secondary" disabled={busy || rows.length >= 50}
                    onClick={() => { setRows([...rows, nextRow]); setNextRow(nextRow + 1); }}>添加批次</Button>}
                <Button type="submit" disabled={busy}>复装绑定新件</Button>
            </div>
        </form>
    );
}
