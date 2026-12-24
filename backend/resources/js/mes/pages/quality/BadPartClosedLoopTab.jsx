import React, { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { motion, useReducedMotion } from 'motion/react';
import { Check, PackageX, Plus, RefreshCw } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedModal, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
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
const dispositions = { scrapped: '报废', returned_to_supplier: '退回供应商', reinspected_ok: '复检合格回库' };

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

export default function BadPartClosedLoopTab({ onChange = () => {}, can = unrestricted, userId }) {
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

    const canRegister = can('execution.operate') || can('execution.quality');
    useWorkbenchCommands([
        canRegister && { id: 'bad-part:create', group: '坏件闭环', title: '登记坏件', icon: Plus, shortcut: 'n', run: () => setRegistration(true) },
        { id: 'bad-part:refresh', group: '坏件闭环', title: '刷新坏件列表', icon: RefreshCw, disabled: cases.loading,
            run: () => setRevision((value) => value + 1) },
    ]);

    return (
        <div className="grid gap-4">
            <Card title="坏件闭环" actions={<div className="mes-button-row">
                <Button variant="secondary" disabled={cases.loading} onClick={() => setRevision((value) => value + 1)}>
                    <RefreshCw size={14} aria-hidden="true" />刷新
                </Button>
                {canRegister && <Button title="登记坏件（N）" onClick={() => setRegistration(true)}>+ 登记坏件</Button>}
            </div>}>
                <div className="flex flex-wrap gap-2" role="group" aria-label="坏件状态">
                    {filters.map(([value, label]) => (
                        <button type="button" key={value} className="ws-chip" aria-pressed={filter === value}
                            onClick={() => { setFilter(value); setPage(1); }}>
                            {label}{value && cases.meta?.counts?.[value] != null && <span className="mes-count mes-numeric">{cases.meta.counts[value]}</span>}
                        </button>
                    ))}
                </div>
            </Card>
            {cases.loading && <p className="mes-muted" role="status">正在读取坏件…</p>}
            {cases.error && <InlineAlert tone="danger">{qualityError(cases.error)}</InlineAlert>}
            {!cases.loading && !cases.error && !rows.length && <section className="mes-card"><EmptyState icon={PackageX} title="此状态暂无坏件记录"
                description={filter ? '切换到「全部」查看其他状态的坏件单。' : canRegister ? '点击「+ 登记坏件」开始，随后在这里跟踪隔离、补发、复装与复检。' : '工位或质量人员登记坏件后，会在这里跟踪隔离、补发、复装与复检。'}
                actions={filter ? <Button variant="secondary" onClick={() => { setFilter(''); setPage(1); }}>查看全部</Button> : undefined} /></section>}
            <StaggerList className="grid gap-4">
                {rows.map((row) => <StaggerItem key={row.id}>
                    <BadPartCase row={row} onChange={refresh} can={can} quarantineBins={quarantineBins} userId={userId} />
                </StaggerItem>)}
            </StaggerList>
            <QualityPager meta={cases.meta} onPage={setPage} />
            <AnimatedModal open={registration} size="lg" title="登记坏件" onClose={() => setRegistration(false)}>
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
    const [unitMode, setUnitMode] = useState(true);
    const [orderId, setOrderId] = useState('');
    const [unitId, setUnitId] = useState('');
    const [mounted, setMounted] = useState(true);
    const [materialId, setMaterialId] = useState('');
    const [lotId, setLotId] = useState('');
    const [raiseHold, setRaiseHold] = useState(false);
    const [limitWarning, setLimitWarning] = useState('');
    const [revision, setRevision] = useState(0);
    const query = new URLSearchParams();
    if (orderId) query.set('work_order_id', orderId);
    if (unitMode && unitId) query.set('unit_id', unitId);
    const resource = useQualityQuery(`${endpoint}/options${query.size ? `?${query}` : ''}`, revision);
    const options = resource.data ?? {};
    const components = unitId ? options.installed_components ?? [] : [];
    const installed = unitMode && mounted;
    const codes = options.defect_codes ?? [];
    const lots = options.signed_lots ?? [];
    const materials = [...new Map(lots.map((lot) => [lot.material_id, lot])).values()];
    const matchingLots = lots.filter((lot) => String(lot.material_id) === materialId);
    const selectedLot = matchingLots.find((lot) => String(lot.material_lot_id ?? lot.id) === lotId);

    function resetSelection() {
        setMaterialId('');
        setLotId('');
        setRaiseHold(false);
        setLimitWarning('');
        setError('');
    }

    async function submit(event) {
        event.preventDefault();
        if (busy || resource.loading || resource.error) return;
        const form = new FormData(event.currentTarget);
        const body = Object.fromEntries([...form].filter(([, value]) => value.trim()).map(([name, value]) => [name, value.trim()]));
        body.raise_hold = unitMode && raiseHold;
        if (!installed && selectedLot) body.material_revision = selectedLot.material_revision ?? null;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(endpoint, { method: 'POST', body });
            onSaved(data);
        } catch (failure) {
            if (body.raise_hold && failure.details?.code === 'MAX_REWORK_LIMIT_REACHED') {
                setLimitWarning(await badPartError(failure));
            } else setError(await badPartError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <form onSubmit={submit} className="grid gap-3">
            <fieldset className="mes-form" disabled={busy}>
                <div className="mes-button-row" role="group" aria-label="登记类型">
                    {[true, false].map((value) => <Button key={String(value)} aria-pressed={unitMode === value}
                        variant={unitMode === value ? 'primary' : 'secondary'} onClick={() => {
                            if (value === unitMode) return;
                            setUnitMode(value);
                            setUnitId('');
                            setMounted(value);
                            resetSelection();
                        }}>{value ? '在制整机坏件' : '开箱坏件（无整机）'}</Button>)}
                </div>
                {resource.loading && <p role="status">正在读取登记选项…</p>}
                {resource.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => {
                    setUnitId(''); setOrderId(''); resetSelection(); setRevision((value) => value + 1);
                }}>重新选择</Button>}>无法读取工单和坏件选项，请刷新后重试。</InlineAlert>}
                <div className="grid gap-3 sm:grid-cols-2">
                    <Select name="work_order_id" label="工单" required disabled={resource.loading} value={orderId}
                        onChange={(event) => { setOrderId(event.target.value); setUnitId(''); resetSelection(); }}>
                        <option value="">{options.work_orders?.length ? '请选择工单' : '暂无可选工单'}</option>
                        {(options.work_orders ?? []).map((order) => <option key={order.id} value={order.id}>{order.order_no}</option>)}
                    </Select>
                    {unitMode && <Select name="unit_id" label="在制整机" required disabled={!orderId || resource.loading} value={unitId}
                        onChange={(event) => { setUnitId(event.target.value); resetSelection(); }}>
                        <option value="">{orderId && !options.units?.length ? '暂无在制整机' : '请选择整机'}</option>
                        {(options.units ?? []).map((unit) => <option key={unit.id} value={unit.id}>
                            {[unit.serial_no ?? unit.sn, unit.psn].filter(Boolean).join(' · ')}
                        </option>)}
                    </Select>}
                </div>
                {unitMode && <Select label="坏件来源" value={mounted ? 'installed' : 'loose'}
                    onChange={(event) => { setMounted(event.target.value === 'installed'); resetSelection(); }}>
                    <option value="installed">已安装零件</option><option value="loose">已签收未安装物料</option>
                </Select>}
                {installed ? <Select key={unitId} name="component_id" label="原装件" required disabled={!unitId || resource.loading}>
                    <option value="">{unitId && !components.length ? '暂无原装件，可切换到未安装物料' : '请选择原装件'}</option>
                    {components.map((part) => <option key={part.id} value={part.id}>
                        {[part.material?.code ?? part.material_code, part.material?.name ?? part.material_name,
                            part.identifier, part.step_no && `工序 ${part.step_no}`, part.quantity && `数量 ${part.quantity}`].filter(Boolean).join(' · ')}
                    </option>)}
                </Select> : <div className="grid gap-3 sm:grid-cols-2">
                    <Select label="物料" name="material_id" value={materialId} required disabled={!orderId || resource.loading}
                        onChange={(event) => { setMaterialId(event.target.value); setLotId(''); }}>
                        <option value="">{orderId && !materials.length ? '工单暂无可用签收物料' : '请选择物料'}</option>
                        {materials.map((item) => <option key={item.material_id} value={item.material_id}>{item.material_code} · {item.material_name}</option>)}
                    </Select>
                    <Select label="已签收批次" name="material_lot_id" required disabled={!materialId} value={lotId}
                        onChange={(event) => setLotId(event.target.value)}>
                        <option value="">请选择已签收批次</option>
                        {matchingLots.map((lot) => <option key={lot.material_lot_id ?? lot.id} value={lot.material_lot_id ?? lot.id}>
                            {lot.lot_number} · {lot.material_revision ?? '无版本'} · 可用 {lot.available_quantity}
                        </option>)}
                    </Select>
                    <Input key={lotId} name="quantity" label="坏件数量" type="number" min="0.0001" step="0.0001"
                        max={selectedLot?.available_quantity} required />
                    <Input name="step" label="受影响工序号（可选）" type="number" min="1" />
                </div>}
                <Input key={`${orderId}-${unitId}-${lotId}`} name="defective_identifier" label="坏件条码" maxLength={128} scanner />
                <Select name="defect_code_id" label="缺陷代码" required={codes.length > 0} disabled={!codes.length}>
                    <option value="">{codes.length ? '请选择缺陷代码' : '暂无启用的缺陷代码'}</option>
                    {codes.map((code) => <option key={code.id} value={code.id}>{code.code} · {code.name}</option>)}
                </Select>
                <Input name="defect_reason" label="缺陷描述" maxLength={1500} required pattern=".*\S.*" />
                {unitMode && <label className="flex items-center gap-2"><input type="checkbox" name="raise_hold" checked={raiseHold}
                    onChange={(event) => setRaiseHold(event.target.checked)} /> 同时冻结整机</label>}
                {raiseHold && <Input name="retest_step_no" label="复检工序号" type="number" min="1" required />}
                {raiseHold && limitWarning && <>
                    <InlineAlert tone="warning" title="已达到返工次数上限">{limitWarning}</InlineAlert>
                    <Input name="max_rework_override_reason" label="超限返工原因" maxLength={1500} required pattern=".*\S.*" />
                </>}
            </fieldset>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <Button type="submit" disabled={busy || resource.loading || Boolean(resource.error) || !orderId
                || (unitMode && !unitId) || (!installed && !selectedLot)}>登记坏件</Button>
        </form>
    );
}

function PhotoEvidence({ row, writable, canManage, userId, onChange }) {
    const [open, setOpen] = useState(false);
    const [revision, setRevision] = useState(0);
    const [busy, setBusy] = useState(false);
    const [removing, setRemoving] = useState(null);
    const [error, setError] = useState('');
    const path = `${endpoint}/${row.id}/evidences`;
    const photos = useQualityQuery(open ? path : null, revision);
    const refresh = () => setRevision((value) => value + 1);

    async function save(file) {
        if (busy || (!file && !removing)) return;
        const body = new FormData();
        if (file) body.append('photo', file);
        setBusy(true);
        setError('');
        try {
            if (file) await api(path, { method: 'POST', body });
            else await api(`${path}/${removing.id}`, { method: 'DELETE' });
            setRemoving(null);
            refresh();
            onChange();
        } catch (failure) {
            setError(await badPartError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <section className="grid gap-2">
        <Button className="justify-self-start" variant="secondary" aria-expanded={open} disabled={busy}
            onClick={() => { setOpen(!open); setError(''); }}>坏件照片（{photos.data?.length ?? row.evidences_count ?? 0}）</Button>
        {open && <div className="grid gap-3 rounded-lg border border-mes-border p-3">
            {photos.loading && <p role="status">正在读取照片…</p>}
            {photos.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={refresh}>重试</Button>}>读取照片失败。</InlineAlert>}
            {photos.data?.length === 0 && <p className="mes-muted">暂无照片。</p>}
            <ul className="flex flex-wrap gap-3">
                {(photos.data ?? []).map((photo, index) => <li key={photo.id} className="grid gap-2">
                    <a href={appPath(photo.download_url)} target="_blank" rel="noopener noreferrer">
                        <img src={appPath(photo.download_url)} alt={`坏件照片 ${index + 1}`} loading="lazy" className="h-24 w-32 rounded object-cover" />
                    </a>
                    {writable && (canManage || (userId && photo.uploaded_by === userId)) && <Button variant="ghost" disabled={busy}
                        onClick={() => { setRemoving(photo); setError(''); }}>删除照片</Button>}
                </li>)}
            </ul>
            {writable && <Input name="photo" label="上传坏件照片（最大 10 MB）" type="file" accept="image/jpeg,image/png,image/webp"
                disabled={busy} onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.target.value = '';
                    if (file) save(file);
                }} />}
            {busy && !removing && <p role="status">正在上传照片…</p>}
            {error && !removing && <InlineAlert tone="danger">{error}</InlineAlert>}
            <ConfirmDialog open={Boolean(removing)} title="删除坏件照片" confirmLabel="确认删除" busy={busy} destructive
                onConfirm={() => save()} onCancel={() => { setRemoving(null); setError(''); }}>
                <p>确认删除所选坏件照片？</p>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            </ConfirmDialog>
        </div>}
    </section>;
}

function BadPartCase({ row, onChange, can, quarantineBins = [], userId }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [voucher, setVoucher] = useState(null);
    const [binCode, setBinCode] = useState(quarantineBins.length === 1 ? quarantineBins[0].code : '');
    const autoFilled = useRef(quarantineBins.length === 1);
    const trimmedBin = binCode.trim();
    const voucherId = row.emergency_voucher_id;
    const voucherNo = voucher?.id === voucherId ? voucher?.voucher_no : null;
    const canOperate = can('execution.operate');
    const canQuarantine = canOperate || can('receiving.receive') || can('execution.quality');
    const canClose = can('execution.quality');
    const canCancel = canOperate || canClose || can('execution.supervise');
    const canDispose = canClose || can('execution.supervise');
    const reissued = row.status === 'reissued';
    const replenish = row.replacement_source_mode === 'lineside_pool' && ['reinstalled', 'closed'].includes(row.status) && !voucherId;
    const unboxingNeedsReissue = !row.serial_unit_id && row.status === 'closed' && !voucherId
        && ['scrapped', 'returned_to_supplier'].includes(row.quarantine_disposition);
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
        <Card as="article" title={<span className="mes-mono">{row.case_no}</span>} actions={<Badge tone={row.status === 'closed' ? 'ok' : 'info'}>{statuses[row.status] ?? '待核对'}</Badge>}>
            <div className="grid gap-4">
                <div className="text-sm">
                    <div className="mes-button-row">
                        {row.defect_code && <Badge tone="danger">{row.defect_code.code} · {row.defect_code.name}</Badge>}
                        {!row.serial_unit_id && <Badge tone="warning">{row.status === 'registered' ? '开箱坏件（工单领料待隔离）' : '开箱坏件'}</Badge>}
                        {row.replacement_source_mode === 'lineside_pool' && <Badge tone="teal">线边库存顶替</Badge>}
                        {row.quarantine_disposition && <Badge tone={row.quarantine_disposition === 'scrapped' ? 'danger' : 'ok'}>
                            隔离处置 · {dispositions[row.quarantine_disposition] ?? '已处置'}
                            {row.quarantine_disposition_ref && ` · ${row.quarantine_disposition_ref}`}
                        </Badge>}
                    </div>
                    <p>{row.defect_reason}</p>
                    <p className="mes-muted mes-numeric">
                        {row.defective_identifier ?? row.material_code ?? '坏件'} · 数量 {row.quantity ?? '—'}
                        {row.serial_unit_id && ` · 整机 ${row.serial_no ?? row.psn ?? row.serial_unit_id}`}
                        {row.order_no && ` · 工单 ${row.order_no}`}
                        {row.quarantine_bin_code && ` · 隔离库位 ${row.quarantine_bin_code}`}
                    </p>
                </div>
                <PhotoEvidence row={row} writable={canCancel && !['closed', 'cancelled'].includes(row.status)}
                    canManage={canDispose} userId={userId} onChange={onChange} />
                {row.serial_unit_id && row.replacement_source_mode !== 'lineside_pool' && <Pipeline status={row.status} />}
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
                {(row.status === 'quarantined' || replenish || unboxingNeedsReissue) && canOperate && (
                    <Button className="justify-self-start" disabled={busy} onClick={() => advance('emergency-reissue', {})}>
                        {replenish ? '为线边池申请紧急补发回补库存' : unboxingNeedsReissue ? '发起紧急补发单（已处置待补料）' : '发起紧急补发单'}
                    </Button>
                )}
                {voucherId && <div className="mes-button-row">
                    <Link className="mes-button mes-button--secondary" to={`/warehouse/issues?voucher=${encodeURIComponent(voucherId)}`}>
                        查看补发单 {voucherNo ?? `#${voucherId}`}
                    </Link>
                    {row.status === 'reissue_requested' && <span className="text-sm mes-muted">等待仓库发料及产线签收</span>}
                </div>}
                {row.quarantine_scanned_at && !row.quarantine_disposition && row.status !== 'cancelled' && canDispose && (
                    <form className="flex flex-wrap items-end gap-2 rounded-lg border border-mes-border p-3"
                        onSubmit={submit('dispose', (form) => ({
                            disposition: form.get('disposition'), reference: form.get('reference').trim() || null, notes: form.get('notes').trim() || null,
                        }))}>
                        <Select name="disposition" label="隔离处置方式" required>
                            <option value="">请选择处置方式</option>
                            {Object.entries(dispositions).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                        </Select>
                        <Input name="reference" label="处置单号" maxLength={120} />
                        <Input name="notes" label="说明" maxLength={1500} />
                        <Button type="submit" disabled={busy}>确认隔离处置</Button>
                    </form>
                )}
                {['registered', 'quarantined', 'reissue_requested'].includes(row.status) && !row.quarantine_disposition && canCancel &&
                    (cancelling ? <form className="flex flex-wrap items-end gap-2" onSubmit={submit('cancel', (form) => ({ reason: form.get('reason').trim() }))}>
                        <Input name="reason" label="作废原因" required pattern=".*\S.*" maxLength={1500} />
                        <Button type="submit" variant="danger" disabled={busy}>确认作废</Button>
                        <Button variant="ghost" disabled={busy} onClick={() => setCancelling(false)}>取消</Button>
                    </form> : <Button className="justify-self-start" variant="ghost" disabled={busy}
                        onClick={() => setCancelling(true)}>作废坏件单</Button>)}
                {row.serial_unit_id && ['quarantined', 'reissue_requested', 'reissued'].includes(row.status) && canOperate &&
                    <ReinstallForm key={`${row.id}-${reissued}`} busy={busy} reissued={reissued} candidates={row.candidate_replacement_bindings ?? []}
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

function ReinstallForm({ onSubmit, busy, candidates, reissued }) {
    const [rows, setRows] = useState([0]);
    const [nextRow, setNextRow] = useState(1);
    const [selected, setSelected] = useState([]);
    const existing = candidates.filter((row) => selected.includes(row.id));

    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const notes = form.get('repair_notes').trim();
        const station = form.get('station_id');
        const fields = {
            replacement_source_mode: form.get('replacement_source_mode'),
            ...(station && { station_id: Number(station) }), ...(notes && { repair_notes: notes }),
        };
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
            <fieldset className="grid gap-2" disabled={busy}>
                <legend>复装物料来源</legend>
                <label><input type="radio" name="replacement_source_mode" value="lineside_pool" required defaultChecked={!reissued} /> 使用线边已签收合格库存直接顶替</label>
                <label><input type="radio" name="replacement_source_mode" value="emergency_voucher" disabled={!reissued} defaultChecked={reissued} /> 使用紧急补发单物料</label>
                {!reissued && <p className="mes-muted">紧急补发物料签收后方可选用。</p>}
            </fieldset>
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
