import React, { useEffect, useRef, useState } from 'react';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api } from '../../lib/api.js';
import { QUALITY_API, QualityPager, qualityError, useQualityQuery } from './QualityPage.jsx';
import { readRecheckFields, RecheckSignatureSummary, ReworkFields, ReworkScopeBadge } from './ReworkScopePicker.jsx';
import SecondaryAuthModal from './SecondaryAuthModal.jsx';
import PreassemblyDisposition, { PreassemblyAction } from './PreassemblyDisposition.jsx';

const stages = {
    open_rework: '待发起返工', claim_rework: '待签收返工', repair_rework: '待修复', awaiting_reinspection: '待复检',
    authorize_retest: '待授权复测', ready_to_clear: '待签字解冻', cleared: '已解冻',
};
const reworkStatuses = { open: '待签收', claimed: '已签收', awaiting_retest: '待复测', closed: '已关闭' };
const holdKinds = { process_inspection: '检验不合格', ipqc: '巡检冻结', test: '测试不合格', fqc: '终检冻结', bad_part: '坏件冻结', rework: '返工冻结' };
const actions = {
    open: { title: '发起返工', reason: '返工原因' },
    reassign: { title: '改派操作员', reason: '改派说明（选填）' },
    unclaim: { title: '释放签收', reason: '释放说明（选填）' },
    retest: { title: '授权复测', reason: '复测原因' },
    clear: { title: '签字解冻', reason: '解冻原因' },
    concession: { title: '让步放行', reason: '让步原因' },
    release: { title: '质量放行回库', reason: '放行原因' },
    reject: { title: '报废拒收', reason: '拒收原因' },
};
const REWORK_ENDPOINTS = {
    open: `${QUALITY_API}/rework`,
    reassign: `${QUALITY_API}/rework/reassign`,
    unclaim: `${QUALITY_API}/rework/release-claim`,
};

const describe = (...parts) => parts.filter(Boolean).join(' · ');
const unitLabel = (row) => row.serial || row.serial_no || row.psn || (row.unit_id && `整机 #${row.unit_id}`)
    || (row.batch_id && `批次 #${row.batch_id}`) || '待核对整机';
const recoveryLabel = (row) => row.identifier || `拆回件 #${row.id ?? row.binding_id}`;

function reworkError(failure) {
    const message = qualityError(failure);
    return /\p{Script=Han}/u.test(message) ? message : '操作未完成，请核对当前冻结、返工或拆件状态后重试。';
}

export default function IpqcReworkVerifyPanel({ onChange, onBusyChange, userId }) {
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const [action, setAction] = useState(null);
    const recoverySection = useRef(null);
    const holds = useQualityQuery(`${QUALITY_API}/holds?active=1&page=${page}&per_page=20`, revision);
    const rows = holds.data ?? [];
    const recoveries = holds.meta?.pending_recoveries ?? [];

    useEffect(() => {
        if (holds.meta?.last_page && page > holds.meta.last_page) setPage(holds.meta.last_page);
    }, [page, holds.meta?.last_page]);

    useEffect(() => {
        if (!action) return;
        onBusyChange?.(true);
        return () => onBusyChange?.(false);
    }, [action, onBusyChange]);

    function start(kind, row) {
        setNotice('');
        setAction({ kind, row });
    }

    function complete(result) {
        const { kind, row } = action;
        const lot = kind === 'release' && result?.recovered_lot_id ? `回收批次 REC-${result.id}` : '';
        const title = kind === 'preassembly' ? '预装件处置签核' : actions[kind].title;
        setNotice(describe(row.binding_id || row.preassembly_binding_id ? recoveryLabel(row) : unitLabel(row), `${title}完成`, lot));
        setAction(null);
        setRevision((value) => value + 1);
        onChange?.();
    }

    return <div className="ipqc-stack">
        <header className="mes-card ipqc-between">
            <h3>活动冻结与返工 · {holds.meta?.total ?? rows.length} 条</h3>
            <div className="mes-button-row">
                {recoveries.length > 0 && <Button variant="secondary"
                    onClick={() => recoverySection.current?.scrollIntoView?.({ block: 'start' })}>
                    待判定拆回件 {recoveries.length}
                </Button>}
                <Button variant="secondary" disabled={holds.loading} onClick={() => setRevision((value) => value + 1)}>刷新</Button>
            </div>
        </header>
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        {holds.loading && <p role="status">正在读取冻结与返工记录…</p>}
        {holds.error && <InlineAlert tone="danger">{reworkError(holds.error)}</InlineAlert>}
        {!holds.loading && !holds.error && !rows.length && <EmptyState title="暂无活动冻结" />}
        <div className="ipqc-cards" aria-busy={holds.loading}>
            {rows.map((row) => <HoldCard key={row.id} row={row} disabled={holds.loading} start={start} />)}
        </div>
        <QualityPager meta={holds.meta} onPage={setPage} />
        <section ref={recoverySection} className="ipqc-divider ipqc-stack" aria-label="待判定拆回件（REC）">
            <h3>待判定拆回件（REC）</h3>
            {!holds.loading && !holds.error && !recoveries.length && <EmptyState title="暂无待判定拆回件" />}
            <div className="ipqc-cards">
                {recoveries.map((row) => <RecoveryCard key={row.id ?? row.binding_id} row={row} userId={userId} disabled={holds.loading} start={start} />)}
            </div>
        </section>
        {action?.kind === 'preassembly' ? <PreassemblyDisposition row={action.row} onClose={() => setAction(null)} onDone={complete} />
            : action && <ActionDialog {...action} operators={holds.meta?.rework_operators ?? []} bins={holds.meta?.recovery_bins ?? []}
            onClose={() => setAction(null)} onDone={complete} />}
    </div>;
}

function HoldCard({ row, disabled, start }) {
    const { rework, failed_report: report, defect_code: defect } = row;
    const stage = row.guidance_stage ?? row.stage;
    const claimed = rework?.status === 'claimed';
    const manual = !stage && !rework && ['ipqc', 'process_inspection', 'manual'].includes(row.kind);
    const canClear = row.can_standard_clear ?? row.can_clear ?? (stage === 'ready_to_clear' || manual);
    const canRetest = stage === 'authorize_retest' && report?.id && report.step && !report.reviewed_at;
    const code = typeof defect === 'string' ? defect : describe(defect?.code, defect?.name);
    const stepText = describe(row.step_no != null && `工序 ${row.step_no}`, row.step_name);
    const claimedLabel = rework?.claimed_by_name || (rework?.claimed_by ? `用户 #${rework.claimed_by}` : '待签收');
    const targetStepLabel = rework?.target_step != null ? describe(`工序 ${rework.target_step}`, rework.target_step_name) : '';
    const testStepLabel = rework?.test_step != null ? describe(`工序 ${rework.test_step}`, rework.test_step_name) : '';

    return <article className="mes-card ipqc-stack" aria-label={`冻结 #${row.id}`}>
        <header className="ipqc-between">
            <h4 className="ipqc-serial">{unitLabel(row)}</h4>
            <Badge tone={canClear ? 'ok' : 'warning'}>{canClear ? stages.ready_to_clear : stages[stage] ?? '冻结中'}</Badge>
        </header>
        <div className="ipqc-hold-sections">
            <section className="ipqc-hold-section" aria-label="冻结信息">
                <header className="ipqc-hold-section__head">
                    <span className="ipqc-hold-section__title">冻结信息</span>
                    <div className="mes-button-row">
                        <Badge tone="neutral" className="mes-mono">冻结 #{row.id}</Badge>
                        {holdKinds[row.kind] && <Badge tone="danger">{holdKinds[row.kind]}</Badge>}
                    </div>
                </header>
                <dl className="ipqc-kv">
                    {(row.order_no || stepText) && <div className="ipqc-kv__row">
                        <dt>冻结来源</dt>
                        <dd className="ipqc-kv__inline">
                            {row.order_no && <strong className="mes-mono">{row.order_no}</strong>}
                            {row.order_no && stepText && <span className="ipqc-kv__sep" aria-hidden="true">·</span>}
                            {stepText && <span>{stepText}</span>}
                        </dd>
                    </div>}
                    {(code || row.defect_code_id || row.reason) && <div className="ipqc-kv__row">
                        <dt>不合格原因</dt>
                        <dd className="ipqc-kv__reason">
                            {(code || row.defect_code_id) && <Badge tone="danger">{code || `缺陷 #${row.defect_code_id}`}</Badge>}
                            {row.reason && <span>{row.reason}</span>}
                        </dd>
                    </div>}
                </dl>
            </section>
            {rework && <section className="ipqc-hold-section ipqc-hold-section--rework" aria-label={`返工单 #${rework.id}`}>
                <header className="ipqc-hold-section__head">
                    <div className="mes-button-row">
                        <span className="ipqc-hold-section__title">返工单</span>
                        <strong className="ipqc-hold-section__id mes-mono">#{rework.id}</strong>
                    </div>
                    <Badge tone="teal">{reworkStatuses[rework.status] ?? '处理中'}</Badge>
                </header>
                <dl className="ipqc-kv">
                    {targetStepLabel && testStepLabel && <div className="ipqc-kv__row">
                        <dt>返工路径</dt>
                        <dd>
                            <span className="ipqc-route-pill">
                                <span>返工 {targetStepLabel}</span>
                                <span className="ipqc-route-pill__arrow" aria-hidden="true">→</span>
                                <span>复测 {testStepLabel}</span>
                            </span>
                        </dd>
                    </div>}
                    {rework.recheck_scope && <div className="ipqc-kv__row">
                        <dt>重检范围</dt>
                        <dd><ReworkScopeBadge work={rework} routeSteps={row.route_steps} /></dd>
                    </div>}
                    <div className="ipqc-kv__row">
                        <dt>交接状态</dt>
                        <dd className="ipqc-kv__inline">
                            <span className="ipqc-kv__sublabel">签收人</span>
                            <strong>{claimedLabel}</strong>
                            <Badge tone="neutral" className="mes-numeric">已交接 {rework.handover_count ?? 0} 次</Badge>
                        </dd>
                    </div>
                    {rework.reason && rework.reason !== row.reason && <div className="ipqc-kv__row">
                        <dt>返工原因</dt>
                        <dd>{rework.reason}</dd>
                    </div>}
                </dl>
                {rework.max_rework_override_reason && <InlineAlert tone="warning" title="超限返工原因">
                    {rework.max_rework_override_reason}
                </InlineAlert>}
            </section>}
        </div>
        {row.guidance_text && <p className="ipqc-guidance">{row.guidance_text}</p>}
        {stage === 'authorize_retest' && !canRetest && <InlineAlert tone="warning">缺少可授权的失败报告，请刷新后核对。</InlineAlert>}
        <div className="ipqc-controls">
            {(stage === 'open_rework' || (stage === 'ready_to_clear' && row.can_open_rework)) && <Button disabled={disabled} onClick={() => start('open', row)}>发起返工</Button>}
            {claimed && <>
                <Button disabled={disabled} onClick={() => start('reassign', row)}>改派操作员</Button>
                <Button variant="secondary" disabled={disabled} onClick={() => start('unclaim', row)}>释放签收</Button>
            </>}
            {canRetest && <Button disabled={disabled} onClick={() => start('retest', row)}>授权复测</Button>}
            {row.allow_concession && <Button variant="secondary" disabled={disabled} onClick={() => start('concession', row)}>让步放行</Button>}
            {canClear && <Button disabled={disabled} onClick={() => start('clear', row)}>签字解冻</Button>}
        </div>
    </article>;
}

function RecoveryCard({ row, disabled, start, userId }) {
    return <article className="mes-card ipqc-stack" aria-label={recoveryLabel(row)}>
        <header className="ipqc-between">
            <h4>{recoveryLabel(row)}</h4>
            <Badge tone="warning">{row.removed_at === null ? '待拆件' : '待质量判定'}</Badge>
        </header>
        <p>{describe(row.order_no, row.serial_no ?? row.psn, row.quantity && `数量 ${row.quantity}`,
            row.binding_id && `绑定 #${row.binding_id}`)}</p>
        {row.preassembly_binding_id ? <PreassemblyAction row={row} userId={userId} disabled={disabled} onOpen={() => start('preassembly', row)} />
            : !row.binding_id ? <p className="mes-muted">该记录没有整机部件绑定，请按预装件回收流程处理。</p>
            : row.removed_at === null ? <p className="mes-muted">请先在工位登记拆件，再进行质量判定。</p>
                : <div className="ipqc-controls">
                    <Button disabled={disabled} onClick={() => start('release', row)}>质量放行回库</Button>
                    <Button variant="danger" disabled={disabled} onClick={() => start('reject', row)}>报废拒收</Button>
                </div>}
    </article>;
}

function ActionDialog({ kind, row, operators, bins, onClose, onDone }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [limit, setLimit] = useState('');
    const [signing, setSigning] = useState(null);
    const { title, reason } = actions[kind];
    const recovery = kind === 'release' || kind === 'reject';
    const managingClaim = kind === 'reassign' || kind === 'unclaim';
    const endpoint = REWORK_ENDPOINTS[kind];
    const signedEndpoint = {
        retest: `${QUALITY_API}/rework/authorize-retest`,
        clear: `${QUALITY_API}/holds/clear`,
        concession: `${QUALITY_API}/holds/clear`,
        release: `${QUALITY_API}/salvage/${row.binding_id}/release`,
        reject: `${QUALITY_API}/salvage/${row.binding_id}/reject`,
    }[kind];
    const candidates = operators.filter((operator) => String(operator.id) !== String(row.rework?.claimed_by));
    const subject = recovery ? describe(recoveryLabel(row), row.order_no, row.serial_no ?? row.psn, `绑定 #${row.binding_id}`)
        : describe(unitLabel(row), row.order_no, `冻结 #${row.id}`, row.reason);
    const report = row.failed_report;

    async function submit(event) {
        event.preventDefault();
        if (busy || signing) return;
        const form = new FormData(event.currentTarget);
        const note = form.get('reason').trim();
        const override = form.get('max_rework_override_reason')?.trim();
        if ((!managingClaim && !note) || (limit && !override)) return;
        const body = readRecheckFields(form);
        if (!recovery) {
            if (row.unit_id) body.unit_id = row.unit_id;
            else body.serial = row.serial || form.get('serial').trim();
        }
        if (note) body.reason = note;
        if (override) body.max_rework_override_reason = override;
        if (kind === 'open') {
            body.step = Number(form.get('step'));
            body.test_step = Number(form.get('test_step'));
        } else if (managingClaim) {
            body.rework_id = row.rework.id;
            if (row.rework.target_step) body.step = row.rework.target_step;
            if (row.claimed_station_id) body.station_id = row.claimed_station_id;
            if (kind === 'reassign') body.target_user_id = Number(form.get('target_user_id'));
        } else if (kind === 'retest') {
            body.report_id = report.id;
            body.step = report.step;
        } else if (kind === 'clear' || kind === 'concession') {
            body.hold_id = row.id;
            if (kind === 'concession') {
                body.disposition = 'concession';
                body.concession_ref = form.get('concession_ref').trim();
                if (!body.concession_ref || !row.allow_concession) return;
            }
        } else if (kind === 'release') {
            body.location = form.get('location').trim();
        }

        setError('');
        if (signedEndpoint) {
            // Changing a reason or a bin requires a new challenge bound to the revised payload.
            setSigning(body);
            return;
        }
        setBusy(true);
        try {
            const { data } = await api(endpoint, { method: 'POST', body });
            onDone(data);
        } catch (failure) {
            if (kind === 'open' && failure.status === 422 && (failure.code ?? failure.details?.code) === 'MAX_REWORK_LIMIT_REACHED') {
                setLimit(failure.details?.errors?.max_rework_override_reason?.[0] || '请填写超限返工原因后重新提交。');
            } else {
                setError(reworkError(failure));
            }
        } finally {
            setBusy(false);
        }
    }

    return <>
        <AnimatedModal open title={title} onClose={() => { if (!busy && !signing) onClose(); }}>
            <form className="ipqc-stack" onSubmit={submit}>
                <div className="ipqc-reference">
                    <strong>{subject}</strong>
                    {managingClaim && <p>返工单 #{row.rework.id} · 当前签收人 {row.rework.claimed_by_name || '姓名未提供'}</p>}
                    {kind === 'retest' && <p>工序 {report.step} · 失败报告 #{report.id}</p>}
                </div>
                <fieldset className="ipqc-stack" disabled={busy || Boolean(signing)}>
                    {!recovery && !row.unit_id && !row.serial && <Input label="扫描本批次整机 SN / PSN" name="serial" scanner
                        maxLength={UNIT_IDENTIFIER_MAX_LENGTH} autoComplete="off" required pattern=".*\S.*" />}
                    {kind === 'open' && <ReworkFields row={row} />}
                    {kind === 'retest' && <ReworkFields row={row} mode="authorize_retest" report={report} />}
                    {kind === 'reassign' && <Select name="target_user_id" label="接收操作员" required options={[
                        { value: '', label: candidates.length ? '请选择操作员' : '暂无其他可改派的操作员' },
                        ...candidates.map((operator) => ({ value: operator.id, label: describe(operator.name, operator.username) })),
                    ]} />}
                    {kind === 'release' && (bins.length ? <Select name="location" label="可用物料库位" required options={[
                        { value: '', label: '请选择回库库位' },
                        ...bins.map((bin) => ({ value: bin.code, label: describe(bin.code, bin.name, bin.warehouse_name) })),
                    ]} /> : <Input scanner name="location" label="可用物料库位" placeholder="扫描或输入回库库位码"
                        required pattern=".*\S.*" maxLength={100} />)}
                    {kind === 'concession' && <Input name="concession_ref" label="让步审批单号" maxLength={200} required pattern=".*\S.*" />}
                    <Input name="reason" label={reason} maxLength={recovery ? 1000 : 1500} required={!managingClaim} pattern=".*\S.*" />
                    {limit && <InlineAlert tone="warning" title="已达到返工次数上限">{limit}</InlineAlert>}
                    {(limit || kind === 'retest') && <Input name="max_rework_override_reason" label="超限返工原因"
                        placeholder="达到返工次数上限时填写" required={Boolean(limit)} maxLength={1500} pattern=".*\S.*" />}
                </fieldset>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <div className="ipqc-controls">
                    <Button variant="secondary" disabled={busy || Boolean(signing)} onClick={onClose}>取消</Button>
                    <Button type="submit" variant={kind === 'reject' ? 'danger' : 'primary'}
                        disabled={busy || Boolean(signing) || (kind === 'reassign' && !candidates.length)}>
                        {signedEndpoint ? '进入签署' : `确认${title}`}
                    </Button>
                </div>
            </form>
        </AnimatedModal>
        {signing && <SecondaryAuthModal open title={title} endpoint={signedEndpoint} payload={signing}
            onClose={() => setSigning(null)} onVerified={onDone}
            summary={<div className="ipqc-stack">
                <strong>{subject}</strong>
                {signing.serial && <p>整机 · {signing.serial}</p>}
                {signing.report_id && <p>工序 {signing.step} · 失败报告 #{signing.report_id}</p>}
                <RecheckSignatureSummary body={signing} target={row.route_steps?.find((s) => Number(s.number) === Number(report?.step))
                    ?.quality_disposition?.target_step ?? row.quality_disposition?.target_step} />
                {signing.location && <p>回库库位 · {signing.location}</p>}
                {signing.concession_ref && <p>让步审批单号 · {signing.concession_ref}</p>}
                <p>{reason} · {signing.reason}</p>
                {signing.max_rework_override_reason && <p>超限返工原因 · {signing.max_rework_override_reason}</p>}
                {kind === 'retest' && !signing.max_rework_override_reason && <p className="mes-muted">
                    如提示达到返工次数上限，请关闭签字窗口，补填超限返工原因后重新签署。
                </p>}
            </div>} />}
    </>;
}
