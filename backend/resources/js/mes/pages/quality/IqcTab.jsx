import React, { useEffect, useState } from 'react';
import { ClipboardList, FolderOpen, Plus, RefreshCw } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';

const iqc = `${QUALITY_API}/iqc`;
const statuses = { pending: '待检验', pass: '合格', fail: '不合格', conditional_pass: '有条件合格' };
const dispositions = {
    accept: '接收', accept_with_deviation: '让步接收', rework: '返工', scrap: '报废',
    return_to_supplier: '退回供应商', quarantine: '隔离', reject: '拒收',
};
const criterionTypes = { visual: '外观', measurement: '测量', functional: '功能', pass_fail: '合格判定' };
const options = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
const unrestricted = () => true;

export default function IqcTab({ onChange = () => {}, can = unrestricted }) {
    const [selected, setSelected] = useState(null);
    const [plansOpen, setPlansOpen] = useState(false);
    const [status, setStatus] = useState('pending');
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const list = useQualityQuery(`${iqc}?page=${page}&per_page=20${status ? `&status=${status}` : ''}`, revision);

    function refresh() {
        setRevision((value) => value + 1);
        onChange();
    }

    const canPlans = can('execution.quality');
    const statusTone = { pass: 'ok', fail: 'danger', conditional_pass: 'warning', pending: 'info' };

    useWorkbenchCommands([
        canPlans && { id: 'iqc:plans', group: 'IQC 来料检验', title: '来料检验方案', icon: ClipboardList, shortcut: 'p',
            run: () => setPlansOpen(true) },
        { id: 'iqc:refresh', group: 'IQC 来料检验', title: '刷新来料检验列表', icon: RefreshCw, disabled: list.loading, run: refresh },
    ]);

    return (
        <>
            <Card title="来料检验" actions={<div className="mes-button-row">
                <Button variant="ghost" disabled={list.loading} onClick={refresh}><RefreshCw size={14} aria-hidden="true" />刷新</Button>
                {canPlans && <Button variant="secondary" title="来料检验方案（P）" onClick={() => setPlansOpen(true)}>
                    <ClipboardList size={14} aria-hidden="true" />来料检验方案
                </Button>}
            </div>}>
                <div className="ws-toolbar mb-3">
                    <Select label="检验状态" value={status} options={[{ value: '', label: '全部' }, ...options(statuses)]}
                        onChange={(event) => { setStatus(event.target.value); setPage(1); }} />
                    <span className="mes-muted text-sm mes-numeric" role="status">
                        {list.loading ? '正在读取来料检验…' : `本页 ${list.data?.length ?? 0} 条${list.meta?.total != null ? ` · 共 ${list.meta.total} 条` : ''}`}
                    </span>
                </div>
                {list.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={refresh}>重试</Button>}>{qualityError(list.error)}</InlineAlert>}
                <DataTable label="来料检验" rows={list.data ?? []} loading={list.loading} columns={[
                    { key: 'lot_number', label: '来料批次', render: (row) => <span className="mes-mono">{row.lot_number}</span>, value: (row) => row.lot_number },
                    { key: 'material', label: '物料', value: (row) => [row.material?.code, row.material?.name].filter(Boolean).join(' · ') },
                    { key: 'quantity_received', label: '来料数量', numeric: true },
                    { key: 'status', label: '状态', render: (row) => <Badge tone={statusTone[row.status] ?? 'neutral'}>{statuses[row.status] ?? row.status}</Badge> },
                    { key: 'action', label: '操作', sortable: false, render: (row) => <Button variant="secondary" onClick={() => setSelected(row.id)}>打开检验</Button> },
                ]}
                rowMenu={(row) => [
                    { label: `${row.lot_number ?? '来料批次'} · ${row.material?.code ?? ''}` },
                    { t: '打开检验', Icon: FolderOpen, r: '双击', onClick: () => setSelected(row.id) },
                    ...(canPlans ? ['-', { t: '来料检验方案', Icon: ClipboardList, onClick: () => setPlansOpen(true) }] : []),
                ]}
                onRowOpen={(row) => setSelected(row.id)}
                isRowSelected={(row) => row.id === selected}
                emptyTitle={status === 'pending' ? '暂无待检验来料' : '没有符合条件的来料检验'}
                emptyDescription={status ? '切换检验状态为「全部」可查看历史检验记录。' : '收货登记需检验的来料后会自动生成检验任务。'}
                emptyActions={status ? <Button variant="secondary" onClick={() => { setStatus(''); setPage(1); }}>查看全部</Button> : undefined} />
                <QualityPager meta={list.meta} onPage={setPage} />
            </Card>
            <AnimatedDrawer open={selected !== null} size="lg" title="来料检验记录" onClose={() => setSelected(null)}>
                {selected !== null && <InspectionDrawer key={selected} id={selected} onChange={refresh} can={can} />}
            </AnimatedDrawer>
            <AnimatedDrawer open={plansOpen} size="lg" title="来料检验方案" onClose={() => setPlansOpen(false)}>
                {plansOpen && <InspectionPlans />}
            </AnimatedDrawer>
        </>
    );
}

function InspectionDrawer({ id, onChange, can }) {
    const path = `${iqc}/${id}`;
    const query = useQualityQuery(path);
    const [updated, setUpdated] = useState(null);
    const [dirty, setDirty] = useState([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const row = updated ?? query.data;
    if (query.error) return <InlineAlert tone="danger">{qualityError(query.error)}</InlineAlert>;
    if (!row) return <p role="status">正在读取检验要求…</p>;
    const pending = row.status === 'pending';
    const canDispose = can('inspections.disposition') || can('execution.quality');
    const editable = pending && (can('inspections.perform') || canDispose);
    const results = row.results;
    const completeReady = results.length > 0 && results.every((result) => !result.required || result.is_passed != null)
        && (!row.sample || row.sample.recorded_at);

    async function finish(event, action) {
        event.preventDefault();
        if (busy) return;
        const form = new FormData(event.currentTarget);
        const body = { notes: form.get('notes').trim() || null };
        if (action === 'disposition') body.disposition = form.get('disposition');
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${path}/${action}`, { method: 'POST', body });
            setUpdated(data);
            onChange();
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="grid gap-4">
            <div className="grid gap-1">
                <h3 className="font-semibold mes-numeric"><span className="mes-mono">{row.lot_number}</span> · <span className="mes-mono">{row.material?.code}</span> {row.material?.name}</h3>
                <p className="text-sm mes-muted">来料 {row.quantity_received} · {row.plan?.name ?? '检验方案'} {row.plan_version && `v${row.plan_version}`}</p>
                <div className="mes-button-row">
                    <Badge tone={row.status === 'fail' ? 'danger' : row.status === 'pass' ? 'ok' : 'neutral'}>{statuses[row.status] ?? row.status}</Badge>
                    {dispositions[row.disposition] && <Badge>{dispositions[row.disposition]}</Badge>}
                </div>
            </div>
            <section className="grid gap-2" aria-label="检验项目">
                {results.map((result) => <Criterion key={result.id} result={result} disabled={!editable || busy}
                    endpoint={`${path}/results/${result.id}`} onDirty={(isDirty) => setDirty((values) => (
                        isDirty ? [...new Set([...values, result.id])] : values.filter((value) => value !== result.id)
                    ))} onSaved={(saved) => setUpdated((current) => ({
                        ...(current ?? row), results: (current ?? row).results.map((value) => value.id === saved.id ? saved : value),
                    }))} />)}
            </section>
            {row.sample && <Sampling key={row.sample.id} sample={row.sample} path={path} pending={editable && !busy}
                onSaved={(sample) => setUpdated((current) => ({ ...(current ?? row), sample }))} />}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {editable && <form className="grid gap-2 border-t border-mes-border pt-3" onSubmit={(event) => finish(event, 'complete')}>
                <Input name="notes" label="检验备注" defaultValue={row.notes ?? ''} maxLength={2000} />
                {!completeReady && <p className="text-sm mes-muted">完成全部必检项和 SIP 抽样后可提交。</p>}
                {dirty.length > 0 && <p className="text-sm mes-muted">请先保存已更改的检验值。</p>}
                <Button type="submit" disabled={busy || !completeReady || dirty.length > 0}>完成检验</Button>
            </form>}
            {!pending && <>
                {canDispose && <form className="grid gap-2 border-t border-mes-border pt-3" onSubmit={(event) => finish(event, 'disposition')}>
                    <Select name="disposition" label="检验处置" required defaultValue={dispositions[row.disposition] ? row.disposition : ''}
                        options={[{ value: '', label: '请选择处置', disabled: true }, ...options(dispositions)]} />
                    <Input name="notes" label="处置说明" maxLength={2000} />
                    <Button type="submit" disabled={busy}>提交处置</Button>
                </form>}
                {['inspections.disposition', 'receiving.receive', 'receiving.close', 'execution.engineer'].some((grant) => can(grant))
                    && <ReceivingResolution inspection={row} onChange={onChange} can={can} />}
            </>}
        </div>
    );
}

function Criterion({ result, endpoint, disabled, onSaved, onDirty }) {
    const numeric = result.criterion_type === 'measurement';
    const saved = numeric ? result.value_numeric : result.value_boolean;
    const initial = saved == null ? '' : String(numeric ? Number(saved) : saved);
    const [value, setValue] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const number = Number(value);
    const verdict = value === '' || (numeric && !Number.isFinite(number)) ? null : numeric
        ? (result.spec_min == null || number >= Number(result.spec_min)) && (result.spec_max == null || number <= Number(result.spec_max))
        : value === 'true';

    function change(event) {
        const next = event.target.value;
        setValue(next);
        onDirty(next !== initial);
    }

    async function save(event) {
        event.preventDefault();
        if (busy || verdict === null) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(endpoint, { method: 'PATCH', body: numeric ? { value_numeric: number } : { value_boolean: verdict } });
            setValue(numeric ? String(Number(data.value_numeric)) : String(data.value_boolean));
            onSaved(data);
            onDirty(false);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <form onSubmit={save} className="grid gap-2 rounded-lg border border-mes-border p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <strong className="text-sm">{result.criterion_name} {result.required && <span className="mes-muted font-normal">· 必检</span>}</strong>
                <span aria-live="polite"><Badge tone={verdict === null ? 'neutral' : verdict ? 'ok' : 'danger'}>
                    {verdict === null ? '待判定' : verdict ? 'OK 合格' : 'NG 不合格'}
                </Badge></span>
            </div>
            {numeric && <p className="text-sm mes-muted mes-numeric">
                规格 {result.spec_min ?? '不限'} ～ {result.spec_max ?? '不限'} {result.unit ?? ''}
            </p>}
            {numeric ? <Input label={`${result.criterion_name} 实测值`} type="number" step="any" value={value} onChange={change} disabled={disabled || busy} required />
                : <Select label={`${result.criterion_name} 判定`} value={value} onChange={change} disabled={disabled || busy}
                    options={[{ value: '', label: '请选择' }, { value: 'true', label: '合格' }, { value: 'false', label: '不合格' }]} required />}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {!disabled && <Button type="submit" variant="secondary" disabled={busy || verdict === null || value === initial}>保存检验值</Button>}
        </form>
    );
}

function Sampling({ sample, path, pending, onSaved }) {
    const [file, setFile] = useState(null);
    const [defects, setDefects] = useState(sample.defective_qty ?? '');
    const photoRequired = Boolean(sample.photo_required && !sample.photo?.url);
    const photoUrl = `${path}/sampling/photo${sample.photo?.sha256 ? `?v=${encodeURIComponent(sample.photo.sha256)}` : ''}`;
    const [preview, setPreview] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        if (!file) {
            setPreview('');
            return;
        }
        const url = URL.createObjectURL(file);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        const formElement = event.currentTarget;
        const form = new FormData(formElement);
        if (file) form.set('photo', file);
        else form.delete('photo');
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${path}/sampling`, { method: 'POST', body: form });
            formElement.elements.namedItem('photo').value = '';
            setFile(null);
            onSaved(data);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <section className="grid gap-2 rounded-lg border border-mes-border p-3">
            <h3 className="font-semibold">SIP 抽样</h3>
            <p className="text-sm mes-muted mes-numeric">应抽 {sample.required_qty} · 接收上限 {sample.accept_count} · 拒收下限 {sample.reject_count}</p>
            {sample.recorded_at && <p className="text-sm mes-numeric">已抽 {sample.sampled_qty} · 不良 {sample.defective_qty} · {sample.defect_category ?? '—'}</p>}
            {(preview || sample.photo?.url) && <img src={preview || photoUrl} alt={preview ? '待上传抽样照片' : '已上传抽样照片'}
                className="max-h-52 w-full rounded object-contain bg-mes-canvas" />}
            {pending && <form className="grid gap-2" onSubmit={save}>
                <p className="text-sm mes-muted">不良数必填{Number(defects) > 0 && '，不良类别必填'}{photoRequired && '，须上传抽样照片'}。</p>
                <Input name="sampled_qty" label="实际抽样数" type="number" readOnly value={sample.required_qty} />
                <Input name="defective_qty" label="不良数" type="number" min="0" max={sample.required_qty} value={defects} onChange={(event) => setDefects(event.target.value)} required />
                <Input name="defect_category" label="不良类别" required={Number(defects) > 0} pattern=".*\S.*" defaultValue={sample.defect_category ?? ''} maxLength={100} />
                <Input name="notes" label="抽样备注" defaultValue={sample.notes ?? ''} maxLength={1200} />
                <Input name="photo" label="抽样照片" type="file" required={photoRequired} accept="image/jpeg,image/png,image/webp" onChange={(event) => setFile(event.target.files[0] ?? null)} />
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <Button type="submit" variant="secondary" disabled={busy}>保存抽样记录</Button>
            </form>}
        </section>
    );
}

function ReceivingResolution({ inspection, onChange, can }) {
    const disposition = can('inspections.disposition');
    const canReadReceipts = disposition || can('receiving.receive') || can('receiving.close') || can('execution.quality');
    const query = useQualityQuery(canReadReceipts && inspection.lot_number
        ? `${MES_API}/warehouse/receiving/receipts?q=${encodeURIComponent(inspection.lot_number)}&per_page=100` : null);
    const receipt = query.data?.find((row) => row.inspection_id === inspection.id);
    const [receiptId, setReceiptId] = useState('');
    const [split, setSplit] = useState(false);
    const [batches, setBatches] = useState([0]);
    const [nextBatch, setNextBatch] = useState(1);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const resolvedId = receiptId || receipt?.id;

    async function send(action, fields = {}) {
        if (busy || !resolvedId) return;
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await api(`${QUALITY_API}/receiving/${action}`, { method: 'POST', body: { receipt_id: Number(resolvedId), ...fields } });
            setNotice({ resolution: '已保存分拣 / 让步处置', 'approve-resolution': '已保存会签',
                'allow-return': '已批准退货', 'supplier-return': '已登记实物退货' }[action]);
            onChange();
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    function propose(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        send('resolution', {
            deviation: form.has('deviation'), reason: form.get('reason').trim(),
            ...(split ? { batches: batches.map((id) => ({
                reference: form.get(`ref-${id}`).trim(), accepted_qty: form.get(`qty-${id}`),
            })) } : { quantity: form.get('quantity') }),
        });
    }

    function returnToSupplier(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        send('supplier-return', Object.fromEntries([...form].filter(([, value]) => value.trim())));
    }

    return (
        <details className="rounded-lg border border-mes-border p-3">
            <summary className="cursor-pointer font-semibold">收货分批、让步与供应商退货</summary>
            <div className="mt-3 grid gap-3">
                {receipt ? <p className="text-sm mes-numeric">关联收货单 #{receipt.id} · {receipt.delivery_no}</p>
                    : <Input label="关联收货单 ID" type="number" min="1" value={receiptId} onChange={(event) => setReceiptId(event.target.value)} />}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
                {disposition && <form className="grid gap-2 border-t border-mes-border pt-3" onSubmit={propose}>
                    <label className="flex gap-2"><input type="checkbox" checked={split} onChange={(event) => setSplit(event.target.checked)} /> 按实物批次分拣</label>
                    <label className="flex gap-2"><input name="deviation" type="checkbox" /> 提请让步接收会签</label>
                    {split ? <>
                        {batches.map((id) => <div className="grid gap-2 rounded border border-mes-border p-2" key={id}>
                            <Input name={`ref-${id}`} label="实物批次标识" maxLength={100} required />
                            <Input name={`qty-${id}`} label="可接收数量" type="number" min="0" step="0.001" required />
                            {batches.length > 1 && <Button variant="ghost" onClick={() => setBatches(batches.filter((value) => value !== id))}>移除该批</Button>}
                        </div>)}
                        <Button variant="secondary" disabled={batches.length >= 100} onClick={() => { setBatches([...batches, nextBatch]); setNextBatch(nextBatch + 1); }}>添加分批</Button>
                    </> : <Input name="quantity" label="可接收数量" type="number" min="0.001" step="0.001" required />}
                    <Input name="reason" label="分拣 / 让步原因" maxLength={1500} required />
                    <Button type="submit" disabled={busy || !resolvedId}>保存收货处置</Button>
                </form>}
                <div className="mes-button-row">
                    {can('execution.engineer') && <Button variant="secondary" disabled={busy || !resolvedId} onClick={() => send('approve-resolution', { side: 'engineering' })}>工艺会签</Button>}
                    {can('receiving.close') && <Button variant="secondary" disabled={busy || !resolvedId} onClick={() => send('approve-resolution', { side: 'purchasing' })}>采购会签</Button>}
                    {disposition && <Button variant="secondary" disabled={busy || !resolvedId} onClick={() => send('allow-return')}>批准供应商退货</Button>}
                </div>
                {can('receiving.receive') && <form className="grid gap-2 border-t border-mes-border pt-3" onSubmit={returnToSupplier}>
                    <Input name="reference" label="实物退货单号" maxLength={100} required />
                    <Input name="supplier_batch" label="供应商批次（如有）" maxLength={100} />
                    <Input name="quantity" label="退货数量" type="number" min="0.001" step="0.001" required />
                    <Input name="reason" label="退货原因" maxLength={1500} required />
                    <Button type="submit" disabled={busy || !resolvedId}>登记实物退货</Button>
                </form>}
            </div>
        </details>
    );
}

const newCriterion = { name: '', type: 'measurement', required: true, unit: '', spec_min: '', spec_max: '' };

function InspectionPlans() {
    const path = `${iqc}/plans`;
    const [plan, setPlan] = useState(null);
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const plans = useQualityQuery(`${path}?page=${page}&per_page=20`, revision);

    return (
        <div className="grid gap-3">
            <Button onClick={() => setPlan({ criteria: [] })}><Plus size={15} aria-hidden="true" />新建方案</Button>
            {plans.loading && <p role="status">正在读取方案…</p>}
            {plans.error && <InlineAlert tone="danger">{qualityError(plans.error)}</InlineAlert>}
            {plan && <PlanEditor key={plan.id ?? 'new'} path={path} plan={plan}
                onDone={(saved) => { setPlan(saved); setRevision((value) => value + 1); }} />}
            <ul className="grid gap-2">
                {plans.data?.map((row) => <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-mes-border p-2">
                    <span className="text-sm">{row.name} · v{row.version} <Badge tone={row.is_active ? 'ok' : 'neutral'}>
                        {row.published_at ? row.is_active ? '已发布' : '已替代' : '草稿'}
                    </Badge></span>
                    <Button variant="secondary" onClick={() => setPlan(row)}>编辑项目</Button>
                </li>)}
            </ul>
            <QualityPager meta={plans.meta} onPage={setPage} />
        </div>
    );
}

function PlanEditor({ path, plan, onDone }) {
    const [criteria, setCriteria] = useState(() => (plan.criteria ?? []).map((item, id) => ({
        ...newCriterion, ...(typeof item === 'string' ? { name: item, type: 'pass_fail' } : item), id,
    })));
    const [nextId, setNextId] = useState(criteria.length);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    function update(id, field, value) {
        setCriteria(criteria.map((item) => item.id === id ? { ...item, [field]: value } : item));
        setDirty(true);
    }

    async function write(event, publish = false) {
        event.preventDefault();
        if (busy) return;
        const form = publish ? null : new FormData(event.currentTarget);
        const endpoint = plan.id ? `${path}/${plan.id}${publish ? '/publish' : ''}` : path;
        const body = publish ? {} : {
            name: form.get('name').trim(), description: form.get('description').trim() || null,
            ...(!plan.id && form.get('material_id') && { material_id: Number(form.get('material_id')) }),
            ...(!plan.id && form.get('material_type_id') && { material_type_id: Number(form.get('material_type_id')) }),
            criteria: criteria.map(({ name, type, required, unit, spec_min, spec_max }) => ({
                name: name.trim(), type, required,
                ...(type === 'measurement' && {
                    unit: unit?.trim() || null, spec_min: spec_min === '' ? null : spec_min, spec_max: spec_max === '' ? null : spec_max,
                }),
            })),
        };
        const reversed = body.criteria?.findIndex(({ spec_min, spec_max }) => spec_min != null && spec_max != null
            && Number(spec_max) < Number(spec_min));
        if (reversed >= 0) {
            setError(`第 ${reversed + 1} 个检验项上限不能小于下限。`);
            return;
        }
        setBusy(true);
        setError('');
        try {
            const { data } = await api(endpoint, { method: plan.id && !publish ? 'PUT' : 'POST', body });
            setDirty(false);
            onDone(data);
        } catch (failure) {
            setError(qualityError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <form className="grid gap-3 rounded-lg border border-mes-border p-3" onSubmit={write} onChange={() => setDirty(true)}>
            <Input name="name" label="方案名称" defaultValue={plan.name ?? ''} maxLength={150} required />
            <Input name="description" label="方案说明" defaultValue={plan.description ?? ''} maxLength={2000} />
            {plan.id ? <p className="text-sm mes-muted">适用范围 · {plan.material_id ? `物料 #${plan.material_id}`
                : plan.material_type_id ? `物料类别 #${plan.material_type_id}` : '通用'} · v{plan.version}</p> : <>
                <Input name="material_id" label="适用物料 ID" type="number" min="1" />
                <Input name="material_type_id" label="或适用物料类别 ID" type="number" min="1" />
            </>}
            {plan.published_at && <p className="text-sm mes-muted">保存后生成新版草稿。</p>}
            {criteria.map((item) => <fieldset key={item.id} className="grid gap-2 rounded-lg border border-mes-border p-2">
                <Input label="检验项目" value={item.name} maxLength={150} required onChange={(event) => update(item.id, 'name', event.target.value)} />
                <Select label="判定类型" value={item.type} options={options(criterionTypes)} onChange={(event) => update(item.id, 'type', event.target.value)} />
                {item.type === 'measurement' && <div className="grid grid-cols-2 gap-2">
                    <Input label="下限" type="number" step="any" value={item.spec_min ?? ''} onChange={(event) => update(item.id, 'spec_min', event.target.value)} />
                    <Input label="上限" type="number" step="any" value={item.spec_max ?? ''} onChange={(event) => update(item.id, 'spec_max', event.target.value)} />
                    <Input label="单位" value={item.unit ?? ''} maxLength={30} onChange={(event) => update(item.id, 'unit', event.target.value)} />
                </div>}
                <label className="flex gap-2"><input type="checkbox" checked={item.required} onChange={(event) => update(item.id, 'required', event.target.checked)} /> 必检</label>
                <Button variant="ghost" onClick={() => { setCriteria(criteria.filter((value) => value.id !== item.id)); setDirty(true); }}>移除项目</Button>
            </fieldset>)}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="mes-button-row">
                <Button variant="secondary" disabled={busy || criteria.length >= 100} onClick={() => {
                    setCriteria([...criteria, { ...newCriterion, id: nextId }]);
                    setNextId(nextId + 1);
                    setDirty(true);
                }}>添加项目</Button>
                <Button type="submit" disabled={busy}>保存草稿</Button>
                {plan.id && !plan.published_at && <Button variant="secondary" disabled={busy || dirty || !criteria.some((item) => item.required)}
                    onClick={(event) => write(event, true)}>发布方案</Button>}
            </div>
        </form>
    );
}
