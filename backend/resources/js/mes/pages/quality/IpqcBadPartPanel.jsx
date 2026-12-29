import React, { useEffect, useRef, useState } from 'react';
import { Camera, ScanBarcode } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import { prepareTabletPhoto } from '../../components/inspection/photoUpload.js';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, newOperationId } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import SopLightboxModal from '../terminal/SopLightboxModal.jsx';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';

const endpoint = `${QUALITY_API}/bad-parts`;
const statuses = {
    registered: '待隔离', quarantined: '已隔离', reissue_requested: '待紧急补发', reissued: '已补发待复装',
    reinstalled: '待复检关闭', closed: '已关闭', cancelled: '已作废',
};
const filters = ['', 'registered', 'quarantined', 'reinstalled', 'closed'];
const dispositions = { scrapped: '报废', returned_to_supplier: '退回供应商', reinspected_ok: '复检合格回库' };
const describe = (...parts) => parts.filter(Boolean).join(' · ');

function badPartError(failure) {
    const message = qualityError(failure);
    return /\p{Script=Han}/u.test(message) ? message : '坏件操作未完成，请核对物料、工序和单据状态后重试。';
}

export default function IpqcBadPartPanel({ onChange, onBusyChange }) {
    const [status, setStatus] = useState('');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [registering, setRegistering] = useState(false);
    const [busy, setBusy] = useState(false);
    const pending = useRef(false);
    const [error, setError] = useState(null);
    const [notice, setNotice] = useState('');
    const params = new URLSearchParams({ page, per_page: 12 });
    if (status) params.set('status', status);
    if (search.trim()) params.set('q', search.trim());
    const cases = useQualityQuery(`${endpoint}?${params}`, revision);
    const options = useQualityQuery(`${endpoint}/options`, revision);
    const bins = cases.meta?.quarantine_bins ?? options.data?.quarantine_bins ?? [];
    const rows = cases.data ?? [];

    useEffect(() => {
        if (cases.meta?.last_page && page > cases.meta.last_page) setPage(cases.meta.last_page);
    }, [page, cases.meta?.last_page]);

    function refresh() {
        setError(null);
        setRevision((value) => value + 1);
    }

    function saved(message) {
        setNotice(message);
        refresh();
        onChange?.();
    }

    // A scan, camera upload or disposition must finish against the card that initiated it.
    async function write(id, request, done) {
        if (pending.current) return;
        pending.current = true;
        setBusy(true);
        onBusyChange?.(true);
        setError(null);
        setNotice('');
        try {
            const response = await request();
            done(response?.data);
        } catch (failure) {
            setError({ id, message: badPartError(failure) });
        } finally {
            pending.current = false;
            setBusy(false);
            onBusyChange?.(false);
        }
    }

    return <div className="ipqc-stack">
        <section className="mes-card ipqc-stack">
            <div className="ipqc-between">
                <h3>坏件隔离与拍照</h3>
                <div className="mes-button-row">
                    <Button variant="secondary" disabled={busy || cases.loading || options.loading} onClick={refresh}>刷新</Button>
                    <Button disabled={busy} onClick={() => { setError(null); setRegistering(true); }}>登记坏件</Button>
                </div>
            </div>
            <div className="ipqc-filters mes-button-row" role="group" aria-label="坏件状态">
                {filters.map((value) => <Button key={value} aria-pressed={value === status} disabled={busy}
                    variant={value === status ? 'primary' : 'secondary'} onClick={() => { setStatus(value); setPage(1); }}>
                    {statuses[value] ?? '全部'}
                </Button>)}
            </div>
            <div className="ipqc-controls">
                <Input type="search" scanner label="坏件单号 / SN" placeholder="扫描或输入坏件单号、坏件 SN" autoComplete="off"
                    maxLength={120} disabled={busy} value={search} onChange={(event) => { setSearch(event.target.value); setPage(1); }} />
                {search && <Button variant="secondary" disabled={busy} onClick={() => { setSearch(''); setPage(1); }}>清空搜索</Button>}
            </div>
        </section>
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        {cases.loading && <p role="status">正在读取坏件记录…</p>}
        {cases.error && <InlineAlert tone="danger">{badPartError(cases.error)}</InlineAlert>}
        {!cases.loading && !cases.error && !rows.length && <EmptyState title="当前筛选下暂无坏件记录" />}
        <div className="ipqc-cards" aria-busy={cases.loading}>
            {rows.map((row) => <BadPartCard key={row.id} row={row} bins={bins} busy={busy || cases.loading} revision={revision}
                error={error?.id === row.id ? error.message : ''} clearError={() => setError(null)}
                write={(request, done) => write(row.id, request, done)} saved={saved} />)}
        </div>
        <QualityPager meta={cases.meta} onPage={(value) => { if (!busy) setPage(value); }} />
        {registering && <AnimatedModal open title="登记坏件" size="lg" onClose={() => { if (!busy) setRegistering(false); }}>
            <Registration options={options} busy={busy} error={error?.message} onRetry={refresh}
                submit={(body, key) => write(null, () => api(endpoint, {
                    method: 'POST', body, headers: { 'Idempotency-Key': key },
                }), (row) => {
                    setRegistering(false);
                    setStatus('');
                    setSearch('');
                    setPage(1);
                    saved(`坏件单 ${row?.case_no ?? ''} 已登记，请扫码隔离并拍照。`);
                })} />
        </AnimatedModal>}
    </div>;
}

function Registration({ options, busy, error, submit, onRetry }) {
    const [unboxing, setUnboxing] = useState(false);
    const [order, setOrder] = useState('');
    const [unit, setUnit] = useState('');
    const [part, setPart] = useState('');
    const [lotId, setLotId] = useState('');
    const [revision, setRevision] = useState(0);
    const receipt = useRef(null);
    const params = new URLSearchParams({ work_order_id: order });
    if (unit) params.set('unit_id', unit);
    const scoped = useQualityQuery(order ? `${endpoint}/options?${params}` : null, revision);
    const orders = options.data?.work_orders ?? [];
    const codes = (scoped.data?.defect_codes ?? options.data?.defect_codes ?? []).filter((code) => code.is_active !== false);
    const units = scoped.data?.units ?? [];
    const components = (scoped.data?.installed_components ?? []).filter((item) => item.serial_unit_id == null || String(item.serial_unit_id) === unit);
    const component = components.find((item) => String(item.id) === part);
    const needsLot = unboxing || part === 'uninstalled';
    const lots = scoped.data?.signed_lots ?? [];
    const lot = lots.find((item) => String(item.material_lot_id ?? item.id) === lotId);
    const loading = options.loading || scoped.loading;
    const loadError = options.error ?? scoped.error;
    const ready = !busy && !loading && !loadError && order && (unboxing || unit) && (needsLot ? lot : component);

    function chooseUnit(value) {
        setUnit(value);
        setPart('');
        setLotId('');
    }

    function register(event) {
        event.preventDefault();
        if (!ready) return;
        const form = new FormData(event.currentTarget);
        const defect = form.get('defect_code_id');
        const reason = form.get('defect_reason').trim();
        if ((codes.length && !defect) || !reason) return;
        const body = { work_order_id: Number(order), ...(defect && { defect_code_id: Number(defect) }), defect_reason: reason };
        if (!unboxing) body.unit_id = Number(unit);
        if (needsLot) {
            body.material_id = lot.material_id;
            body.material_lot_id = lot.material_lot_id ?? lot.id;
            body.material_revision = lot.material_revision ?? null;
            body.quantity = form.get('quantity');
            const identifier = form.get('defective_identifier').trim();
            if (identifier) body.defective_identifier = identifier;
            if (form.get('step')) body.step = Number(form.get('step'));
        } else {
            // The original binding owns the material and the equivalent quantity for substitutes.
            body.component_id = component.id;
            if (component.step_no) body.step = component.step_no;
        }
        // A retry after an interrupted response must not reserve the same batch twice.
        const payload = JSON.stringify(body);
        if (receipt.current?.payload !== payload) receipt.current = { payload, key: newOperationId() };
        submit(body, receipt.current.key);
    }

    return <form className="ipqc-stack" onSubmit={register}>
        <div className="ipqc-controls" role="group" aria-label="坏件来源">
            {[[false, '整机拆件/未装件'], [true, '开箱坏件（无整机）']].map(([value, label]) => <Button key={label}
                variant={unboxing === value ? 'primary' : 'secondary'} aria-pressed={unboxing === value}
                disabled={busy} onClick={() => {
                    if (unboxing === value) return;
                    setUnboxing(value);
                    chooseUnit('');
                }}>{label}</Button>)}
        </div>
        <div className="ipqc-fields">
            <Select name="work_order_id" label="生产工单" value={order} required disabled={busy || options.loading}
                onChange={(event) => { setOrder(event.target.value); chooseUnit(''); }} options={[
                    { value: '', label: orders.length ? '请选择工单' : '暂无可选工单' },
                    ...orders.map((row) => ({ value: row.id, label: row.order_no })),
                ]} />
            {!unboxing && <Select name="unit_id" label="整机 SN / PSN" value={unit} required disabled={busy || !order || loading}
                onChange={(event) => chooseUnit(event.target.value)} options={[
                    { value: '', label: !order ? '请先选择工单' : units.length ? '请选择整机' : '暂无可选整机' },
                    ...units.map((row) => ({ value: row.id, label: describe(row.serial_no ?? row.sn, row.psn) || `整机 #${row.id}` })),
                ]} />}
        </div>
        {loading && <p role="status">正在读取工单和物料…</p>}
        {loadError && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => {
            if (options.error) onRetry();
            else setRevision((value) => value + 1);
        }}>重新读取</Button>}>{badPartError(loadError)}</InlineAlert>}
        {unit && !loading && !loadError && <Select name="component_id" label="在装件 / 未装件" required disabled={busy}
            value={part} onChange={(event) => { setPart(event.target.value); setLotId(''); }} options={[
                { value: '', label: '请选择要拆下的在装件或未装件' },
                ...components.map((item) => ({ value: item.id, label: describe(
                    item.identifier, item.material?.code, item.material?.name, item.step_no && `工序 ${item.step_no}`,
                    item.quantity && `数量 ${item.quantity}`,
                ) })),
                { value: 'uninstalled', label: '未装件（从已签收批次选择）' },
            ]} />}
        {component && <InlineAlert tone="warning">登记后将从本台拆下 {component.identifier}，请核对实物和数量。</InlineAlert>}
        {needsLot && order && !loading && !loadError && <>
            <Select name="material_lot_id" label="已签收物料批次" required disabled={busy} value={lotId}
                onChange={(event) => setLotId(event.target.value)} options={[
                    { value: '', label: lots.length ? '请选择物料批次' : '本工单暂无可用的已签收批次' },
                    ...lots.map((item) => ({ value: item.material_lot_id ?? item.id, label: describe(
                        item.material_code, item.material_name, item.material_revision, item.lot_number,
                        item.available_quantity && `可用 ${item.available_quantity}`,
                    ) })),
                ]} />
            {lot && <div key={lotId} className="ipqc-fields">
                <Input name="quantity" label="坏件数量" type="number" inputMode="decimal" min="0.0001" step="0.0001"
                    max={lot.available_quantity} defaultValue={lot.available_quantity < 1 ? '' : '1'} required disabled={busy} />
                <Input name="defective_identifier" label="坏件 SN / 条码（选填）" scanner maxLength={128} disabled={busy} />
                {!unboxing && <Input name="step" label="工序号（同料多工序时填写）" type="number" inputMode="numeric" min="1" disabled={busy} />}
            </div>}
        </>}
        <Select name="defect_code_id" label="缺陷代码" required={codes.length > 0} disabled={busy || !codes.length} options={[
            { value: '', label: codes.length ? '请选择缺陷代码' : '暂无可用的缺陷代码' },
            ...codes.map(({ id, code, name }) => ({ value: id, label: describe(code, name) })),
        ]} />
        {!loading && !loadError && !codes.length && <InlineAlert tone="warning">暂无启用的缺陷代码，请填写缺陷原因后登记。</InlineAlert>}
        <Input name="defect_reason" label="缺陷原因" placeholder="说明缺陷部位和现象" required pattern=".*\S.*" maxLength={1500} disabled={busy} />
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        <Button type="submit" disabled={!ready}>确认登记坏件</Button>
    </form>;
}

function BadPartCard({ row, bins, busy, error, clearError, write, saved, revision }) {
    const [disposing, setDisposing] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [inspectionSaved, setInspectionSaved] = useState(false);
    const active = !['closed', 'cancelled'].includes(row.status);
    const code = row.defect_code;
    const disposition = row.quarantine_disposition;
    const canDispose = Boolean(row.quarantine_scanned_at && !disposition && !row.quarantine_disposed_at && row.status !== 'cancelled');

    function advance(action, body, message) {
        write(() => api(`${endpoint}/${row.id}/${action}`, { method: 'POST', body }), () => {
            setDisposing(false);
            setCancelling(false);
            saved(`${row.case_no} · ${message}`);
        });
    }

    return <article className="mes-card ipqc-stack" aria-label={row.case_no}>
        <header className="ipqc-between">
            <h4>{row.case_no}</h4>
            <Badge tone={row.status === 'registered' ? 'warning' : row.status === 'closed' ? 'ok' : 'info'}>
                {statuses[row.status] ?? '待核对'}
            </Badge>
        </header>
        <div className="ipqc-reference">
            <strong>{describe(row.material_code, row.defective_identifier) || '坏件'} · 数量 {row.quantity ?? '—'}</strong>
            <p>{describe(row.order_no ?? (row.work_order_id && `工单 #${row.work_order_id}`),
                row.serial_unit_id ? row.serial_no ?? row.psn ?? row.serial ?? '未分配整机编号' : '开箱坏件',
                row.step_no && `工序 ${row.step_no}`, row.quarantine_bin_code && `隔离库位 ${row.quarantine_bin_code}`)}</p>
            <p>{code && <Badge tone="danger">{typeof code === 'string' ? code : describe(code.code, code.name)}</Badge>} {row.defect_reason}</p>
            {disposition && <p>隔离处置 · {dispositions[disposition] ?? '已处置'}</p>}
        </div>
        {row.status === 'registered' && <Quarantine bins={bins} busy={busy}
            submit={(bin_code) => advance('quarantine-scan', { bin_code }, '已扫码隔离')} />}
        <Evidence row={row} editable={active} listRevision={revision} {...{ busy, error, clearError, write }} />
        {canDispose &&
            <Button disabled={busy} onClick={() => { clearError(); setDisposing(true); }}>隔离区实物处置</Button>}
        {canDispose && disposing && <Disposition row={row} busy={busy} error={error}
            close={() => { if (!busy) { clearError(); setDisposing(false); } }}
            submit={(body) => advance('dispose', body, `已处置 · ${dispositions[body.disposition]}`)} />}
        {['registered', 'quarantined', 'reissue_requested'].includes(row.status) && !row.quarantine_disposition && (cancelling
            ? <form className="ipqc-stack" onSubmit={(event) => {
                event.preventDefault();
                const reason = new FormData(event.currentTarget).get('reason').trim();
                if (reason) advance('cancel', { reason }, '坏件单已作废');
            }}>
                <Input name="reason" label="作废原因" maxLength={1500} pattern=".*\S.*" required disabled={busy} />
                <div className="ipqc-controls">
                    <Button variant="secondary" disabled={busy} onClick={() => setCancelling(false)}>取消</Button>
                    <Button type="submit" variant="danger" disabled={busy}>确认作废</Button>
                </div>
            </form> : <Button variant="ghost" disabled={busy} onClick={() => { clearError(); setCancelling(true); }}>作废坏件单</Button>)}
        {row.status === 'reinstalled' && !inspectionSaved && row.eligible_close_evidences?.length === 0
            && row.serial_unit_id && row.close_ipqc_step_no && <form className="ipqc-stack" onSubmit={(event) => {
                event.preventDefault();
                const notes = new FormData(event.currentTarget).get('notes').trim();
                if (!notes) return;
                write(() => api(`${QUALITY_API}/ipqc`, { method: 'POST', body: {
                    unit_id: row.serial_unit_id, step: row.close_ipqc_step_no, passed: true, notes,
                } }), () => {
                    setInspectionSaved(true);
                    saved(`${row.case_no} · 已登记 IPQC 复检合格，请核对合格依据后关闭坏件单。`);
                });
            }}>
                <Input name="notes" label="IPQC 复检说明" required pattern=".*\S.*" maxLength={1500} disabled={busy} />
                <Button type="submit" variant="secondary" disabled={busy}>登记 IPQC 复检合格</Button>
            </form>}
        {row.status === 'reinstalled' && <CloseCase evidences={row.eligible_close_evidences ?? []} busy={busy}
            submit={(body) => advance('close', body, '复检合格，坏件单已关闭')} />}
        {!disposing && error && <InlineAlert tone="danger">{error}</InlineAlert>}
    </article>;
}

function Quarantine({ bins, busy, submit }) {
    const [code, setCode] = useState(null);
    const value = code ?? (bins.length === 1 ? bins[0].code : '');
    const trimmed = value.trim();

    return <form className="ipqc-stack" onSubmit={(event) => {
        event.preventDefault();
        if (!busy && trimmed) submit(trimmed);
    }}>
        <div className="ipqc-fields">
            {bins.length > 0 && <Select label="选择隔离库位" disabled={busy}
                value={bins.some((bin) => bin.code === trimmed) ? trimmed : ''} onChange={(event) => setCode(event.target.value)}
                options={[{ value: '', label: '请选择隔离库位' }, ...bins.map((bin) => ({
                    value: bin.code, label: describe(bin.code, bin.name, bin.warehouse_name),
                }))]} />}
            <Input label="隔离库位码" name="bin_code" scanner autoComplete="off" placeholder="扫描或输入库位码"
                maxLength={128} value={value} disabled={busy} onChange={(event) => setCode(event.target.value)} required />
        </div>
        <Button type="submit" disabled={busy || !trimmed}><ScanBarcode size={20} />确认扫码隔离</Button>
    </form>;
}

function Disposition({ row, busy, error, close, submit }) {
    const [notes, setNotes] = useState('');
    const [reference, setReference] = useState('');
    return <AnimatedModal open title="隔离区实物处置" onClose={close}>
        <div className="ipqc-stack">
            <strong>{describe(row.case_no, row.defective_identifier, row.quarantine_bin_code)}</strong>
            <Input label="处置说明（选填）" name="notes" maxLength={1500} value={notes} disabled={busy}
                onChange={(event) => setNotes(event.target.value)} />
            <Input label="凭证编号（选填）" name="reference" maxLength={120} value={reference} disabled={busy}
                onChange={(event) => setReference(event.target.value)} />
            <InlineAlert tone="warning">请核对实物。点击下方处置方式将立即提交，不能重复处置。</InlineAlert>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {Object.entries(dispositions).map(([disposition, label]) => <Button key={disposition} disabled={busy}
                variant={disposition === 'scrapped' ? 'danger' : disposition === 'reinspected_ok' ? 'primary' : 'secondary'}
                onClick={() => submit({ disposition, ...(notes.trim() && { notes: notes.trim() }),
                    ...(reference.trim() && { reference: reference.trim() }) })}>{label}</Button>)}
            <Button variant="ghost" disabled={busy} onClick={close}>取消</Button>
        </div>
    </AnimatedModal>;
}

function CloseCase({ evidences, busy, submit }) {
    const keyOf = (item) => `${item.type}:${item.id}`;
    if (!evidences.length) return <div className="ipqc-stack">
        <InlineAlert tone="warning">暂无合格依据。请先完成复检或复测，再刷新列表关闭坏件单。</InlineAlert>
        <Button disabled>复检合格并关闭</Button>
    </div>;

    return <form className="ipqc-controls" onSubmit={(event) => {
        event.preventDefault();
        const selected = new FormData(event.currentTarget).get('evidence');
        const evidence = evidences.find((entry) => keyOf(entry) === selected);
        if (evidence && !busy) submit({ [evidence.type]: Number(evidence.id) });
    }}>
        <Select label="复检合格依据" name="evidence" required disabled={busy}
            options={evidences.map((entry) => ({ value: keyOf(entry), label: entry.label }))} />
        <Button type="submit" disabled={busy}>复检合格并关闭</Button>
    </form>;
}

function Evidence({ row, editable, busy, error, clearError, write, listRevision }) {
    const [revision, setRevision] = useState(0);
    const [viewer, setViewer] = useState(null);
    const [removing, setRemoving] = useState(null);
    const [notice, setNotice] = useState('');
    const path = `${endpoint}/${row.id}/evidences`;
    const photos = useQualityQuery(row.evidences_count !== 0 || revision > 0 ? path : null, `${listRevision}-${revision}`);
    const items = (photos.data ?? []).map((photo) => ({
        id: photo.id, url: appPath(photo.download_url), caption: photo.original_name || '坏件照片',
    }));

    function reload(message) {
        setNotice(message);
        setRemoving(null);
        setRevision((value) => value + 1);
    }

    function upload(file) {
        setNotice('');
        write(async () => {
            const body = new FormData();
            body.append('photo', await prepareTabletPhoto(file));
            return api(path, { method: 'POST', body });
        }, () => reload('坏件照片已上传。'));
    }

    if (!editable && !items.length && !photos.error && !photos.loading) return null;
    return <section className="ipqc-divider ipqc-stack" aria-label={`${row.case_no} 的坏件照片`}>
        <div className="ipqc-between">
            <strong>坏件照片 · {items.length} 张</strong>
            {editable && <label className="mes-button mes-button--secondary ipqc-upload">
                <Camera size={20} />拍照上传
                <input type="file" accept="image/*" capture="environment" aria-label={`${row.case_no} 拍照上传`}
                    disabled={busy} onChange={(event) => {
                        const file = event.target.files?.[0];
                        event.target.value = '';
                        if (file) upload(file);
                    }} />
            </label>}
        </div>
        {notice && <p role="status" className="mes-muted">{notice}</p>}
        {photos.loading && <p role="status">正在读取坏件照片…</p>}
        {photos.error && <InlineAlert tone="danger" actions={<Button variant="secondary" disabled={busy} onClick={() => reload('')}>重试</Button>}>
            {badPartError(photos.error)}
        </InlineAlert>}
        {items.length > 0 && <div className="ipqc-evidence">
            {items.map((photo, index) => <div className="ipqc-photo" key={photo.id}>
                <button type="button" onClick={() => setViewer(index)}>
                    <img loading="lazy" src={photo.url} alt={photo.caption} />
                </button>
                {editable && <Button variant="secondary" disabled={busy || photos.loading} onClick={() => {
                    clearError();
                    setRemoving(photo);
                }}>删除照片</Button>}
            </div>)}
        </div>}
        {viewer !== null && <SopLightboxModal open title="坏件照片大图" items={items} index={viewer}
            onSelect={setViewer} onClose={() => setViewer(null)} />}
        {removing && <ConfirmDialog open title="删除坏件照片" confirmLabel="确认删除" busy={busy} destructive
            onCancel={() => { clearError(); setRemoving(null); }}
            onConfirm={() => write(() => api(`${path}/${removing.id}`, { method: 'DELETE' }), () => reload('坏件照片已删除。'))}>
            <p>确认删除坏件单 {row.case_no} 的照片「{removing.caption}」？</p>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        </ConfirmDialog>}
    </section>;
}
