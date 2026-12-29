import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Search } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';
import { formatDateTime, formatQty } from '../../lib/format.js';
import LotSerialSupplementModal from './LotSerialSupplementModal.jsx';

const pathFor = (voucher) => `${MES_API}/warehouse/vouchers/${voucher.id}/erp-dispatches`;
const matchLabels = { exact: '精确匹配', suggested: '推荐匹配', other: '其他未认领', manual: '手工选择', global: '全局同步' };
const eligible = (group) => group.rows.filter((row) => row.eligible).map((row) => row.external_reference);
const modeLabel = (mode) => mode === 'reconcile' ? '凭证关联' : '发料导入';

function useMountedRef() {
    const mountedRef = useRef(false);
    useLayoutEffect(() => {
        mountedRef.current = true;
        return () => { mountedRef.current = false; };
    }, []);
    return mountedRef;
}

function errorText(error) {
    if (error.status === 403) return '当前账号无权使用此 ERP 发料只读源。';
    if (error.status === 404) return '发料单或同步批次不可用，请刷新后重试。';
    const message = Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;
    if (/MES_ERP_|\.env\b/i.test(message)) return '请联系管理员检查 ERP 发料只读数据源配置。';
    return /\p{Script=Han}/u.test(message) ? message : '操作未完成，请刷新后核对发料单与 ERP 凭据。';
}

function CandidateRows({ group, selected, onChange, busy, reconcile }) {
    const choices = eligible(group);
    const columns = [
        { key: 'choose', label: '选择', sortable: false, render: (row) => <input type="checkbox"
            aria-label={`选择凭据 ${row.external_reference}`} checked={selected.includes(row.external_reference)}
            disabled={busy || !row.eligible}
            onChange={(event) => onChange(event.target.checked ? [...selected, row.external_reference]
                : selected.filter((key) => key !== row.external_reference))} /> },
        { key: 'material_code', label: '物料 / 版本', render: (row) => <>
            <strong>{row.material_code}</strong> {row.material_revision}<div>{row.material_name}</div>
        </> },
        { key: 'lot_number', label: '批次 / 凭据', render: (row) => <>
            {row.lot_number}<div className="mes-muted">{row.external_reference}</div>
            {row.warehouse_code && <div>仓库 {row.warehouse_code}</div>}
        </> },
        { key: 'quantity', label: '实发量', numeric: true, render: (row) => <>
            {formatQty(row.quantity)} {row.unit_of_measure}
            {row.serials_count > 0 && <div>随单 SN {row.serials_count} 个</div>}
        </> },
        ...(!reconcile ? [{ key: 'line_pending_qty', label: '本单待发量', numeric: true, render: (row) => formatQty(row.line_pending_qty) }] : []),
        { key: 'eligible', label: '匹配状态', render: (row) => row.eligible
            ? <Badge tone="ok">匹配第 {row.matched_line_no} 行</Badge>
            : <Badge tone="warning">{row.ineligible_reason || '暂不可选'}</Badge> },
    ];

    return <>
        <div className="mes-button-row">
            <strong>ERP 单号 {group.erp_voucher_no || group.label}</strong>
            <Badge>ERP 任务号 {group.erp_job_no || '未填写'}</Badge>
            {group.erp_project_no && <Badge>项目号 {group.erp_project_no}</Badge>}
            {group.issued_at && <span className="mes-muted">{formatDateTime(group.issued_at)}</span>}
        </div>
        {group.other_work_order_no && <InlineAlert tone="warning">
            已关联其他工单 {group.other_work_order_no}，请核对实物和工单后再确认。
        </InlineAlert>}
        <label><input type="checkbox" checked={choices.length > 0 && selected.length === choices.length}
            disabled={busy || !choices.length} onChange={(event) => onChange(event.target.checked ? choices : [])} />
            {' '}全选可同步明细（已选 {selected.length} / {choices.length}）</label>
        <DataTable label="ERP 发料明细预览" rows={group.rows} columns={columns} searchable={false} rowKey={(row) => row.external_reference} />
    </>;
}

export default function VoucherErpSyncModal({ voucher, onClose, onManual, onSaved }) {
    const path = pathFor(voucher);
    const [query, setQuery] = useState('');
    const [request, setRequest] = useState({ term: '', initial: true });
    const [data, setData] = useState(null);
    const [group, setGroup] = useState(null);
    const [selected, setSelected] = useState([]);
    const [bind, setBind] = useState(false);
    const [notes, setNotes] = useState('');
    const [loading, setLoading] = useState(true);
    const [submission, setSubmission] = useState(null);
    const busy = submission !== null;
    const [error, setError] = useState('');
    const submitting = useRef(false);
    const mountedRef = useMountedRef();
    const reconcile = data?.recommended_mode === 'reconcile';

    function choose(candidate) {
        setGroup(candidate);
        setSelected(candidate ? eligible(candidate) : []);
        setBind(false);
        setError('');
    }

    function search(term) {
        if (submitting.current || loading) return;
        setQuery(term);
        setData(null);
        choose(null);
        setRequest({ term, initial: false });
    }

    async function submit(candidate, references, mode, automatic = false) {
        if (submitting.current || !references.length || references.length > 200) return;
        submitting.current = true;
        setSubmission(automatic ? 'automatic' : 'manual');
        setError('');
        try {
            const { data: updated } = await api(`${path}/sync`, { method: 'POST', body: {
                group_key: candidate.group_key, external_references: references, mode,
                bind_erp_job: !automatic && Boolean(candidate.can_bind_erp_job && bind),
                ...(!automatic && notes.trim() && { notes: notes.trim() }),
            } });
            if (mountedRef.current) onSaved(updated);
        } catch (failure) {
            if (!mountedRef.current) return;
            setError(errorText(failure));
            setSubmission(null);
            submitting.current = false;
        }
    }

    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        setLoading(true);
        setError('');
        const suffix = request.term ? '?' + new URLSearchParams({ q: request.term }) : '';
        api(path + suffix, { signal }).then(({ data: result }) => {
            if (signal.aborted) return;
            setData(result);
            const candidates = result.candidates ?? [];
            const auto = request.initial && result.recommended_mode === 'import' && result.auto_sync_candidate_group_key
                && candidates.find((item) => item.group_key === result.auto_sync_candidate_group_key && item.match_type === 'exact'
                    && item.rows.length > 0 && item.rows.length <= 200 && item.rows.every((row) => row.eligible));
            choose(auto || candidates[0] || null);
            setLoading(false);
            if (auto) submit(auto, eligible(auto), 'import', true);
        }).catch((failure) => {
            if (!signal.aborted) {
                setError(errorText(failure));
                setLoading(false);
            }
        });
        return () => controller.abort();
    }, [path, request]);

    return <AnimatedModal open title="同步 ERP 已发料" size="xl" onClose={onClose} busy={busy}>
        <div className="mes-form">
            <strong>发料单 {voucher.voucher_no} · 工单 {voucher.work_order?.order_no}</strong>
            {error && <InlineAlert tone="danger" title="同步未完成" actions={!data &&
                <Button variant="secondary" onClick={() => search(request.term)}>重试</Button>}>{error}</InlineAlert>}
            {submission === 'automatic' || (loading && request.initial)
                ? <p role="status">{submission === 'automatic' ? '正在自动匹配并同步唯一 ERP 发料单…' : '正在读取 ERP 发料单…'}</p>
                : data?.configured === false ? <InlineAlert tone="warning" title="尚未配置 ERP 发料只读数据源。"
                    actions={<Button variant="secondary" onClick={onManual}>手工登记 ERP 凭证号</Button>}>
                    请联系管理员配置 ERP 发料只读接口或导入文件。
                </InlineAlert> : <>
                    {reconcile && <InlineAlert tone="info">{voucher.voucher_type === 'emergency_reissue' ? '本单为紧急补发单' : '本发料单已在 MES 完成发料'}，确认后仅关联所选物料的 ERP 发料凭证号，不会重复生成发料批次。全部单据同步后，本单将标记为「ERP 已入账」。</InlineAlert>}
                    {!reconcile && data?.voucher_has_erp_jobs === false && <InlineAlert tone="info">
                        本工单未绑定 ERP 任务号，请核对推荐的发料单、物料与批次。
                    </InlineAlert>}
                    <form className="mes-button-row" onSubmit={(event) => {
                        event.preventDefault();
                        search(query.trim());
                    }}>
                        <Input aria-label="搜索 ERP 发料单" value={query} maxLength={100} disabled={busy || loading} wrapperClassName="grow"
                            placeholder="单号、任务号、项目号、物料、批次或凭据" onChange={(event) => setQuery(event.target.value)} />
                        <Button variant="secondary" type="submit" disabled={busy || loading}><Search size={15} aria-hidden="true" />{loading ? '正在搜索…' : '搜索'}</Button>
                    </form>
                    {data && !group && <InlineAlert actions={<div className="mes-button-row">
                        <Button variant="secondary" onClick={() => search('')}>清空搜索</Button>
                        <Button variant="secondary" onClick={onClose}>关闭</Button>
                    </div>}>暂无符合条件的未认领 ERP 发料单，请核对搜索内容或查看同步记录。</InlineAlert>}
                    {group && <fieldset className="mes-form" disabled={busy}>
                        <div className="mes-erp-candidates" role="group" aria-label="候选 ERP 发料单">
                            {data.candidates.map((item) => <Button key={item.group_key} variant="secondary" disabled={busy}
                                aria-pressed={item.group_key === group.group_key} onClick={() => choose(item)}>
                                <strong>{item.label}</strong>
                                <Badge tone={item.match_type === 'exact' ? 'ok' : item.match_type === 'suggested' ? 'info' : 'neutral'}>
                                    {matchLabels[item.match_type]}
                                </Badge>
                                {item.other_work_order_no && <Badge tone="warning">已关联其他工单 {item.other_work_order_no}</Badge>}
                                <small>可选 {item.eligible_row_count} / {item.total_row_count} 行</small>
                            </Button>)}
                        </div>
                        <CandidateRows group={group} selected={selected} onChange={setSelected} busy={busy} reconcile={reconcile} />
                        {group.can_bind_erp_job && <label>
                            <input type="checkbox" checked={bind} disabled={busy} onChange={(event) => setBind(event.target.checked)} />
                            {' '}同步后将 ERP 任务号 {group.erp_job_no} 绑定到本工单
                        </label>}
                        <Input label="同步备注（选填）" maxLength={1000} value={notes} disabled={busy} onChange={(event) => setNotes(event.target.value)} />
                        {selected.length > 200 && <InlineAlert tone="warning">每次最多选择 200 条明细，请分批同步。</InlineAlert>}
                        <div className="mes-button-row">
                            <Button disabled={busy || !selected.length || selected.length > 200}
                                onClick={() => submit(group, selected, data.recommended_mode)}>{busy ? '正在同步…' : reconcile ? '确认关联 ERP 凭证' : '确认同步到本单'}</Button>
                            <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
                        </div>
                    </fieldset>}
                </>}
        </div>
    </AnimatedModal>;
}

export function VoucherErpHistoryModal({ voucher, initialBatch, onClose, onSaved, refresh }) {
    const [batchId, setBatchId] = useState(initialBatch?.id);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const mountedRef = useMountedRef();
    const batches = voucher.erp_sync_batches ?? [];
    const batch = batches.find((item) => item.id === batchId);
    function select(id) {
        setBatchId(id);
        setReason('');
        setError('');
    }

    async function rollback(event) {
        event.preventDefault();
        if (busy || !batch?.can_rollback || !reason.trim()) return;
        setError('');
        setBusy(true);
        try {
            const { data } = await api(`${pathFor(voucher)}/rollback`, {
                method: 'POST', body: { batch_id: batch.id, reason: reason.trim() },
            });
            if (mountedRef.current) onSaved(data);
        } catch (failure) {
            if (!mountedRef.current) return;
            setError(errorText(failure));
            setBusy(false);
            refresh();
        }
    }

    return <AnimatedModal open title={batch ? 'ERP 同步挂错回退' : 'ERP 同步记录 / 挂错回退'} size="lg" busy={busy} onClose={onClose}>
        <div className="mes-form">
            {error && <InlineAlert tone="danger" title="回退未完成">{error}</InlineAlert>}
            {(batch ? [batch] : batches).map((item) => <section key={item.id} className="mes-form mes-batch-line">
                <div className="mes-button-row">
                    <strong>ERP 单号 {item.erp_voucher_no || item.external_references?.[0]}</strong>
                    <Badge tone="info">{modeLabel(item.mode)}</Badge>
                    <Badge>{matchLabels[item.match_type]}</Badge>
                    {item.rolled_back_at && <Badge>已回退</Badge>}
                </div>
                <div>ERP 任务号 {item.erp_job_no || '未填写'} · {item.synced_by_name || '系统'} · {formatDateTime(item.synced_at)}</div>
                {item.voucher_nos?.length > 1 && <InlineAlert tone="warning">
                    同一凭据拆分到多张发料单，{item.rolled_back_at ? '已一起回退' : '将一起回退'} {item.voucher_nos.join('、')}。
                </InlineAlert>}
                {item.bound_erp_job_no && <div>本次新增绑定 {item.bound_erp_job_no}{!item.rolled_back_at && '，回退时将解除无其他引用的绑定'}。</div>}
                <ul>{item.snapshot_rows?.map((row) => <li key={row.external_reference}>
                    {row.material_code} {row.material_revision} · 批次 {row.lot_number} · {formatQty(row.quantity)} {row.unit_of_measure}
                </li>)}</ul>
                {item.rolled_back_at ? <p>{item.rolled_back_by_name || '系统'} · {formatDateTime(item.rolled_back_at)} · 回退原因 {item.rollback_reason}</p>
                    : !item.can_rollback ? <InlineAlert tone="danger">{item.rollback_blocked_reason || '该批次无法回退。'}</InlineAlert>
                        : !batch && <Button variant="secondary" onClick={() => select(item.id)}>一键回退</Button>}
            </section>)}
            {batch?.can_rollback && <form className="mes-form" onSubmit={rollback}>
                <InlineAlert tone="warning">{batch.mode === 'reconcile' ? '将撤销本次凭证关联，保留原发料记录。'
                    : '将冲销本次出库和签收，移除本次随单登记且未使用的零件 SN。'}回退成功后 ERP 凭据可重新认领。</InlineAlert>
                <Input label="回退原因" value={reason} onChange={(event) => setReason(event.target.value)} maxLength={500} required disabled={busy} />
                <div className="mes-button-row">
                    {['挂错工单/发料单', '选错 ERP 发料单', 'ERP 单据冲红/作废'].map((text) =>
                        <Button key={text} variant="secondary" disabled={busy} onClick={() => setReason(text)}>{text}</Button>)}
                    <Button variant="danger" type="submit" disabled={busy || !reason.trim()}>{busy ? '正在回退…' : '确认一键回退'}</Button>
                </div>
            </form>}
            {batch && <Button variant="ghost" disabled={busy} onClick={() => select(null)}>查看全部同步记录</Button>}
        </div>
    </AnimatedModal>;
}

export function VoucherMissingSerialModal({ lots, onChange, onClose, refresh }) {
    const [lotId, setLotId] = useState(null);
    function saved(data) {
        onChange(lots.map((lot) => lot.lot_id === lotId ? {
            ...lot, missing_count: Number(data.serial_deficit), registered_count: data.registered_count,
            can_supplement: Number(data.supplementable_count) > 0,
        } : lot).filter((lot) => lot.missing_count > 0));
        refresh();
    }
    return <AnimatedModal open title="ERP 同步缺 SN 提醒" size="lg" onClose={onClose}>
        <div className="mes-form">
            {lots.length ? <InlineAlert tone="warning">本次同步有 {lots.length} 批物料缺少零件 SN，请按批次补录。</InlineAlert>
                : <InlineAlert tone="ok">本次 ERP 同步的零件 SN 已全部补齐。</InlineAlert>}
            {lots.map((lot) => <div key={lot.lot_id} className="mes-button-row mes-batch-line">
                <strong>{lot.material_code} {lot.material_name}</strong>
                <span>批次 {lot.lot_number}</span>
                <Badge tone="warning">缺 {lot.missing_count} 个 SN</Badge>
                <Button variant="secondary" disabled={lot.can_supplement === false}
                    title={lot.can_supplement === false ? '该批次暂无可补录数量，请先核对已登记的零件 SN 和可用数量。' : undefined}
                    onClick={() => setLotId(lot.lot_id)}>补录零件 SN</Button>
            </div>)}
            <LotSerialSupplementModal open={Boolean(lotId)} lotId={lotId} onSaved={saved} onClose={() => setLotId(null)} />
        </div>
    </AnimatedModal>;
}
