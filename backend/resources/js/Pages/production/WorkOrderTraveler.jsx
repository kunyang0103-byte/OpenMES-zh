import { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../layouts/AppLayout';
import OperatorLayout from '../../layouts/OperatorLayout';
import { formatDateTime } from '../../lib/i18n';
import './traveler.css';
import MaterialReadyList from '../../components/MaterialReadyList';
import QualitySignatureDialog from '../../components/QualitySignatureDialog';
import StationRecovery, { StationDraftStatus } from '../../components/operator/StationRecovery';
import { useStationOperation } from '../../lib/stationOperation';
import UnitQualityActions from './UnitQualityActions';
import UnitLabelPanel, { PrepareUnitLabel, PrepareWorkOrder } from './UnitLabelPanel';
import TestReportPanel from './testing/TestReportPanel';
import ProductionTimeControls from './ProductionTimeControls';
import Action, { choice, option, reason } from '../operator/execution/ActionForm';

const classes = {
    key: '关键工序',
    important: '重要工序',
    general: '一般工序',
    special: '特殊工序',
};
const recordTabs = ['工艺流程', '生产记录', '检测记录', '物料与入库'];
const time = (v) =>
    v
        ? formatDateTime(v, {
              year: 'numeric',
              month: '2-digit',
              day: '2-digit',
              hour: '2-digit',
              minute: '2-digit',
              second: '2-digit',
          })
        : '—';
const stepName = (plan, n) => plan.steps.find((s) => s.number === Number(n))?.name || '—';
const resultName = (r) => ({ pass: '合格', fail: '不合格', rework: '返工' })[r] || r || '—';
const recordKey = (s, f = null) => (f ? 'f-' + s.number + '-' + f.key : 'm-' + s.number);
const values = (reference) => reference && Object.entries(reference).length > 0;
const stationDraftFields = {
    'route-task': ['reference', 'notes'], launch: ['psn', 'station_id'], label: ['sn'], start: ['station_id', 'scanned_unit'],
    bind: ['lot', 'quantity', 'substitute_approval_id'], remove: [], finish: ['checks', 'records', 'feeders', 'stock_feeders', 'scanned_unit'],
    'station-actions': ['checks', 'records'], 'install-preassembly': ['stock_feeders'],
    'store-product': ['bin', 'checks', 'records', 'feeders'],
};

function Input({ label, ...props }) {
    return (
        <label className="tr-input">
            <span>{label}</span>
            <input aria-label={label} autoComplete="off" {...props} />
        </label>
    );
}

function Submit({
    action,
    title,
    fixed,
    inputs = [],
    checks = [],
    records = [],
    feeders = [],
    stockFeeders = [],
    node,
    operationKey,
    tab = '工艺流程',
    children,
    cautious = false,
}) {
    const context = usePage().props;
    const { order, unit, selectedOperationStation } = context;
    const cycle = fixed?.number ? cycleFor({ number: fixed.number }, context) : unit?.cycle;
    const [expanded, setExpanded] = useState(false);
    const [signature, setSignature] = useState(null);
    const initial = {
        ...Object.fromEntries(inputs.map((f) => [f.key, f.initial ?? ''])),
        checks: [],
        records: {},
        feeders: {},
        stock_feeders: {},
    };
    const recoverable = Object.hasOwn(stationDraftFields, action);
    const inertia = useForm(initial);
    const station = useStationOperation({
        group: recoverable ? `traveler:${order.id}` : null,
        context: [action, unit?.id, cycle, node, fixed?.station_id, fixed?.kind, fixed?.key, fixed?.component_id,
            ...(context.plan.graph ? [unit?.release_id] : []),
            ...(operationKey ? [operationKey] : [])],
        title,
        initial,
        recover: (stationDraftFields[action] || []).filter((field) => Object.hasOwn(initial, field)),
    });
    const form = recoverable ? station : inertia;
    function send(e) {
        e.preventDefault();
        if (form.processing) return;
        const payload = (values) => {
            const scannedUnit = values.scanned_unit?.trim();
            return {
                ...values,
                ...fixed,
                serial: action === 'launch'
                    ? undefined
                    : action === 'start' && fixed?.time_mode === 'scan'
                      ? scannedUnit
                      : scannedUnit || unit?.serial_no || unit?.psn,
                traveler_tab: tab,
                return_traveler: 1,
                traveler_node: node,
                traveler_workstation: selectedOperationStation,
                ...(context.plan.graph && fixed?.number && unit ? { operation_release: unit.release_id, operation_cycle: cycle } : {}),
            };
        };
        const url = '/operator/execution/' + action;
        if (action === 'fqc') {
            setSignature({ actionUrl: url, challengeUrl: url + '/signature', data: payload(form.data) });
            return;
        }
        if (recoverable) {
            station.submit(url, payload, () => setExpanded(false));
            return;
        }
        inertia.transform(payload);
        inertia.post(url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                if (page.props.flash?.error) return;
                inertia.reset();
                setExpanded(false);
            },
        });
    }
    if (cautious && !expanded && !station.hasDraft && !station.pending) {
        return (
            <button type="button" className="tr-button tr-secondary" onClick={() => setExpanded(true)}>
                {title}
            </button>
        );
    }
    return (<>
        <form className="tr-action" onSubmit={send} aria-busy={form.processing}>
            {children}
            {recoverable && <StationDraftStatus form={station} />}
            {inputs.map((f) => f.options?.length === 1 && String(form.data[f.key]) === String(f.options[0].id) ? (
                <p className="tr-note" key={f.key}>{f.label} · {f.options[0].label || f.options[0].name}</p>
            ) : f.options ? (
                <label className="tr-input" key={f.key}>
                    <span>{f.label}</span>
                    <select aria-label={f.label} value={form.data[f.key]} required={!f.optional}
                        disabled={form.processing || station.pending || station.recorded} onChange={(e) => form.setData(f.key, e.target.value)}>
                        <option value="">{f.emptyLabel || '请选择'}</option>
                        {f.options.map((row) => <option key={row.id} value={row.id}>{row.label || `${row.code} · ${row.name}`}</option>)}
                    </select>
                </label>
            ) : (
                <Input
                    key={f.key}
                    label={f.label}
                    value={form.data[f.key]}
                    required={!f.optional}
                    type={f.type || 'text'}
                    min={f.min}
                    step={f.step}
                    maxLength={f.max || 100}
                    readOnly={form.processing || station.pending || station.recorded}
                    onChange={(e) => form.setData(f.key, e.target.value)}
                />
            ))}
            {feeders.map((f) => (
                <Input
                    key={f.key}
                    required
                    label={'复扫 · ' + f.label + '标识'}
                    value={form.data.feeders[f.key] || ''}
                    readOnly={form.processing || station.pending || station.recorded}
                    onChange={(e) =>
                        form.setData('feeders', {
                            ...form.data.feeders,
                            [f.key]: e.target.value,
                        })
                    }
                />
            ))}
            {stockFeeders.flatMap((f) => Array.from({ length: f.quantity }, (_, index) => (
                <Input
                    key={`${f.key}-${index}`}
                    required
                    maxLength={32}
                    data-preassembly-scan
                    label={`扫描 · ${f.label}（${index + 1}/${f.quantity}）`}
                    value={form.data.stock_feeders[f.key]?.[index] || ''}
                    readOnly={form.processing || station.pending || station.recorded}
                    onChange={(e) => {
                        const items = [...(form.data.stock_feeders[f.key] || [])];
                        items[index] = e.target.value;
                        form.setData('stock_feeders', { ...form.data.stock_feeders, [f.key]: items });
                    }}
                    onKeyDown={(e) => {
                        if (e.key !== 'Enter') return;
                        e.preventDefault();
                        const scans = Array.from(e.currentTarget.form.querySelectorAll('[data-preassembly-scan]'));
                        scans[scans.indexOf(e.currentTarget) + 1]?.focus();
                    }}
                />
            )))}
            {records.map((f) => (
                <Input
                    key={f.key}
                    required
                    label={f.label}
                    maxLength={250}
                    value={form.data.records[f.key] || ''}
                    readOnly={form.processing || station.pending || station.recorded}
                    onChange={(e) =>
                        form.setData('records', {
                            ...form.data.records,
                            [f.key]: e.target.value,
                        })
                    }
                />
            ))}
            {checks.map((check) => {
                const value = check.value ?? check;
                return (
                    <label className="tr-check" key={value}>
                        <input
                            type="checkbox"
                            checked={form.data.checks.includes(value)}
                            disabled={form.processing || station.recorded || (station.pending && stationDraftFields[action]?.includes('checks'))}
                            onChange={(e) =>
                                form.setData(
                                    'checks',
                                    e.target.checked ? [...form.data.checks, value] : form.data.checks.filter((x) => x !== value),
                                )
                            }
                        />
                        {check.label ?? check}
                    </label>
                );
            })}
            {Object.keys(form.errors).length > 0 && (
                <p role="alert" className="tr-error">{Object.values(form.errors).flat().join(' ')}</p>
            )}
            <div className="flex flex-wrap gap-2">
                <button
                    className="tr-button"
                    type="submit"
                    disabled={form.processing || station.recorded || (checks.length > 0 && form.data.checks.length !== checks.length)}
                >
                    {form.processing ? '正在保存…' : cautious ? '确认' + title : title}
                </button>
                {cautious && (
                    <button
                        type="button"
                        className="tr-button tr-secondary"
                        disabled={form.processing || station.pending}
                        onClick={() => {
                            setExpanded(false);
                            form.reset();
                        }}
                    >
                        取消
                    </button>
                )}
            </div>
        </form>
        {signature && (
            <QualitySignatureDialog request={signature} title={title} description={'整机 ' + signature.data.serial}
                onClose={() => setSignature(null)} onSuccess={() => { form.reset(); setSignature(null); }} />
        )}
    </>);
}

function stationField(ids, catalog) {
    return { key: 'station_id', label: '实际工位', options: ids.map((id) => catalog[id]).filter(Boolean), initial: ids.length === 1 ? ids[0] : '' };
}

function Definition({ items }) {
    return (
        <dl className="tr-def">
            {items.map(([name, value]) => (
                <div key={name}>
                    <dt>{name}</dt>
                    <dd>{value || '—'}</dd>
                </div>
            ))}
        </dl>
    );
}

function Table({ headers, rows, empty = '暂无记录。' }) {
    if (!rows.length) return <p className="tr-empty">{empty}</p>;
    return (
        <div className="tr-scroll">
            <table className="tr-table">
                <thead>
                    <tr>
                        {headers.map((h) => (
                            <th key={h} scope="col">
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r, i) => (
                        <tr key={i}>
                            {r.map((v, j) => (
                                <td key={j}>{v ?? '—'}</td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function TestList({ rows }) {
    const { plan, canTestEvidence } = usePage().props;
    return rows.length ? (
        <div>
            {rows.map((r) => (
                <article className="tr-test" key={r.id}>
                    <header>
                        <strong>{stepName(plan, r.step_no)}</strong>
                        <span className={'tr-state ' + (r.verdict === 'pass' ? 'done' : 'hold')}>
                            {resultName(r.verdict)}
                        </span>
                    </header>
                    <Definition
                        items={[
                            ['运行号', r.run_key],
                            [
                                '来源',
                                r.source === 'manual'
                                    ? (r.report_id ? '获准手录' : '质量补录')
                                    : r.source === 'simulation'
                                      ? '本机模拟测试台'
                                      : (r.intake === 'upload' ? '设备原报告上传' : '设备接口'),
                            ],
                            ['上报账号', r.person],
                            ['原始判定', r.original_verdict_declared === false ? '未声明' : (r.original_verdict ? resultName(r.original_verdict) : null)],
                            ['关联人', r.attached_by],
                            ['关联时间', r.attached_at ? time(r.attached_at) : null],
                            ['工位', r.station_name],
                            ['测试结束', time(r.ended_at)],
                            ['轮次', r.cycle],
                        ]}
                    />
                    {r.measurements?.map((s, i) => (
                        <div key={i} className="tr-measure">
                            <b>{s.name || s.id}</b> {resultName(s.verdict)}
                            {s.duration_ms != null && ' · ' + s.duration_ms + ' ms'}
                            {(s.measurements || []).map((m, j) => (
                                <div key={j}>
                                    {m.name || m.id}　{String(m.value ?? '—')} {m.unit ?? ''}
                                </div>
                            ))}
                        </div>
                    ))}
                    {r.reason && <p>{r.reason}</p>}
                    {canTestEvidence && r.evidence_sha256 && (
                        <a href={r.report_id ? '/operator/execution/test-reports/' + r.report_id + '/original' : '/operator/execution/evidence/' + r.id}>获取原始记录</a>
                    )}
                </article>
            ))}
        </div>
    ) : (
        <p className="tr-empty">暂无测试结果。</p>
    );
}

function cycleFor(step, context) {
    return context.operationCycles?.[step.number] ?? context.operationCycles?.initial ?? context.unit?.cycle;
}

function prerequisitesFor(step, plan) {
    return plan.steps.filter((candidate) => step.depends_on?.includes(candidate.id));
}

function nodeStatus(step, feeder, context) {
    const { unit, passes, tasks, current } = context;
    const preparation = (context.routePreparations || []).filter((task) => task.step.number === step.number);
    if (!feeder && preparation.length > 0 && preparation.length === step.actions?.length) {
        if (preparation.every((task) => task.performed_at)) return ['工单准备已完成', 'done'];
        if (preparation.some((task) => task.current)) return ['待工单准备', 'current'];
        return ['等待前序准备', 'pending'];
    }
    if (!unit) return ['未开工', 'pending'];
    if (feeder) {
        const valid = passes.find((p) => p.step_no === step.number && !p.invalidated_at && p.finished_at);
        const run = tasks.find(
            (t) =>
                t.step_no === step.number &&
                t.kind === 'feeder' &&
                t.task_key === feeder.key &&
                t.cycle === (valid?.cycle ?? cycleFor(step, context)),
        );
        return run ? ['已预装', 'done'] : ['待预装', 'pending'];
    }
    if (passes.some((p) => p.step_no === step.number && !p.invalidated_at && p.finished_at)) return ['已完成', 'done'];
    if (context.plan.graph) {
        if (!context.readyOperations.includes(step.number)) return ['等待前置工序', 'pending'];
        if (context.orderBlocker || (unit.serial_status === 'blocked' && !context.retestOperations.includes(step.number))) return ['已暂停', 'hold'];
        if (passes.some((p) => p.step_no === step.number && !p.invalidated_at && p.started_at)) return ['作业中', 'current'];
        return ['可作业', 'current'];
    }
    return current?.number === step.number ? ['当前工序', 'current'] : ['待加工', 'pending'];
}

function Detail({ step, feeder, node }) {
    const p = usePage().props;
    const { unit, order, plan, current, tasks, tests, passes, stock, canOperate, canSignFinal, stationPermits, shiftSupportOnly } = p;
    const meta = step.traveler ?? {};
    const [status, tone] = nodeStatus(step, feeder, p);
    const dependencies = prerequisitesFor(step, plan);
    const permit = (id, critical, operation = step) => {
        if (p.selectedOperationStation && Number(p.selectedOperationStation) !== Number(id)) return false;
        const assigned = p.stationAssignments?.[operation.number];
        const scoped = assigned?.[critical ? 'critical_qualified' : 'qualified'];
        if (assigned?.actual != null && Number(assigned.actual) === Number(id) && scoped != null) return scoped;
        return stationPermits.some((q) => Number(q.workstation_id) === Number(id) && (!critical || q.approved_by));
    };
    const cycle = cycleFor(step, p);
    const pass = passes.find((v) => v.step_no === step.number && !v.invalidated_at);
    const relevant = tasks.filter((t) => t.step_no === step.number && t.cycle === (pass?.cycle ?? cycle));
    const rework = p.reworks.find((r) => !r.closed_at);
    const openHolds = p.holds.filter((h) => !h.cleared_at);
    const retesting = rework?.status === 'awaiting_retest' && openHolds.every((h) => h.kind === 'test') &&
        (!plan.graph || p.retestOperations.includes(step.number));
    const active =
        unit &&
        (!p.unitLabel || p.unitLabel.confirmed_at) &&
        !p.orderBlocker &&
        !['shipped', 'scrapped'].includes(unit.serial_status) &&
        ((!openHolds.length && !rework && unit.serial_status !== 'blocked') || retesting);
    const acting = active && current?.number === step.number;
    const assignment = p.stationAssignments?.[step.number];
    const mapped = Array.isArray(step.stations);
    const station = mapped ? assignment?.actual : step.station;
    const canWork = canOperate && (assignment?.operable ?? true) && permit(station, step.critical);
    const timing = p.productionTime?.step === step.number ? p.productionTime : null;
    const common = {
        node,
        fixed: { number: step.number, station_id: station },
    };
    if (feeder) {
        const row = relevant.find((t) => t.kind === 'feeder' && t.task_key === feeder.key);
        return (
            <aside className="tr-panel tr-detail">
                <div className="tr-legend-item">
                    <i className={'tr-dot ' + (feeder.class || 'general')} />
                    {classes[feeder.class || 'general']} · 预装支线
                </div>
                <h2>{feeder.label}</h2>
                <span className={'tr-state ' + tone}>{status}</span>
                <Definition
                    items={[
                        ['并入工序', step.name],
                        ['责任岗位', feeder.responsible],
                        ['预装件标识', row?.reference],
                        ['实际操作人', row?.person],
                        ['完成时间', time(row?.performed_at)],
                        ['作业记录', row?.notes],
                    ]}
                />
                {unit &&
                    !row &&
                    (plan.graph ? !pass?.finished_at : current?.number <= step.number) &&
                    active &&
                    canOperate &&
                    permit(feeder.station, step.critical || ['key', 'special'].includes(feeder.class)) && (
                        <Submit
                            node={node}
                            action="route-task"
                            title="完成预装登记"
                            fixed={{
                                number: step.number,
                                station_id: feeder.station,
                                kind: 'feeder',
                                key: feeder.key,
                            }}
                            inputs={[
                                { key: 'reference', label: '预装件标识' },
                                {
                                    key: 'notes',
                                    label: '预装记录',
                                    max: 500,
                                    optional: true,
                                },
                            ]}
                        />
                    )}
            </aside>
        );
    }
    const production = pass?.production_record?.fields ?? {};
    const fitted = p.components.filter(
        (c) =>
            !c.unbound_at &&
            (c.bound_step === step.number ||
                (c.bound_step == null && plan.bom.some((m) => m.id === c.material_id && m.step === step.number))),
    );
    const substitutes = acting ? p.substitutes ?? [] : [];
    const fqcLast = meta.pack_to_stock;
    const last = plan.steps[plan.steps.length - 1];
    const inspection = plan.steps.find((s) => s.number === p.inspectionOperation) ??
        (last.traveler?.pack_to_stock ? plan.steps[plan.steps.length - 2] : last);
    const lastStation = last.stations ? p.stationAssignments?.[last.number]?.actual : last.station;
    const inspectionStation = inspection.stations ? p.stationAssignments?.[inspection.number]?.actual : inspection.station;
    const feedersReady = (meta.feeders || []).every((f) =>
        relevant.some((t) => t.kind === 'feeder' && t.task_key === f.key),
    );
    const signersReady = (meta.signers || []).every((s) =>
        relevant.some((t) => t.kind === 'signer' && t.task_key === s.key),
    );
    const clockBlocker = {
        paused: '请先恢复作业计时。',
        handoff: '待下一班扫码接续。',
        awaiting_scan: '请先由本班扫码接续。',
    }[timing?.state];
    const pendingFinish = acting ? [...p.progress.blockers, ...(clockBlocker ? [clockBlocker] : [])] : [];
    const ordered = Boolean(step.id && step.actions?.some((action) => action.kind !== 'order_preparation'));
    const sequence = acting ? p.progress.actions ?? [] : [];
    const nextAction = sequence.find((action) => action.state === 'ready');
    const actionReady = (kind) => !ordered || nextAction?.kind === kind;
    const recordedTiming = sequence.some((action) => action.kind === 'timed_operation' && action.state === 'done');
    const manual = acting ? p.progress.manual_actions ?? [] : [];
    const lastManual = manual[manual.length - 1];
    const afterManual = lastManual && sequence[sequence.findIndex((action) => action.id === lastManual.id) + 1];
    const combineManualWithFinish = Boolean(lastManual && !lastManual.pending_signers.length
        && (!afterManual || afterManual.kind === 'finish_step') && signersReady && pendingFinish.length === 0);
    const finishReady = !ordered || !nextAction || actionReady('finish_step') || combineManualWithFinish;
    const manualChecks = manual.filter((action) => action.kind !== 'record_field').map((action) => ({
        value: action.id,
        label: action.parameters.label ?? action.name,
    }));
    const manualRecords = manual.filter((action) => action.kind === 'record_field').map((action) => ({
        key: action.id,
        label: action.parameters.label,
    }));
    const configuredMaterial = step.actions?.some((action) => action.kind === 'material_bind');
    const parts = acting ? p.progress.materials : [];
    const materialShortages = acting ? p.progress.material_shortages ?? [] : [];
    const missingParts = parts.filter((part) => part.installed < part.required);
    const fixedComponentQuantity = !substitutes.length && missingParts.every((part) => part.required - part.installed === 1);
    const packAddress =
        p.line &&
        unit &&
        '/operator/packaging?' +
            new URLSearchParams({
                line: p.line.id,
                workstation: station,
                work_order: order.id,
                unit: unit.serial_unit_id,
            });
    const canPack =
        fqcLast &&
        active &&
        unit.fqc_at &&
        canWork &&
        (actionReady('pack_to_stock') || p.package?.state === 'open') &&
        p.package?.state !== 'sealed';
    const checkList = ordered ? manualChecks : [...step.checks, ...(step.sop ? ['已阅读作业指导'] : [])];
    const recordList = ordered ? manualRecords : meta.fields || [];
    return (
        <aside className="tr-panel tr-detail">
            <div className="tr-legend-item">
                <i className={'tr-dot ' + (meta.class || 'general')} />
                {classes[meta.class || 'general']} · 工序 {step.number}
            </div>
            <h2>{step.name}</h2>
            <span className={'tr-state ' + tone}>{status}</span>
            {dependencies.length > 0 && (
                <Definition items={[[tone === 'pending' ? '等待完成' : '前置工序',
                    dependencies.filter((s) => tone !== 'pending' || nodeStatus(s, null, p)[1] !== 'done').map((s) => s.name).join('、')]]} />
            )}
            <Definition
                items={[
                    ...(mapped ? [['实际工位', p.stationOptions?.[station]?.name || '待认领']] : []),
                    ['责任岗位', meta.responsible],
                    [meta.signers?.length ? '完工确认人' : '实际操作人', pass?.finisher || pass?.starter],
                    ...(step.timed ? [['工位开工', time(pass?.started_at)]] : []),
                    ['完成时间', time(pass?.finished_at)],
                ]}
            />
            {step.instruction && (!ordered || !acting) && <p className="tr-note">{step.instruction}</p>}
            {nextAction && (
                <p className="tr-note" aria-current="step">当前动作 · {nextAction.parameters.label || nextAction.name}</p>
            )}
            {sequence.length > 0 && (
                <details className="tr-note">
                    <summary>查看工序动作与进度</summary>
                    <ol aria-label="工序动作">
                    {sequence.map((action) => (
                        <li key={action.id} aria-current={action.state === 'ready' ? 'step' : undefined}>
                            {action.name}{action.parameters.label && action.parameters.label !== action.name ? ' · ' + action.parameters.label : ''}
                            {' · '}{({ done: '已完成', ready: '待执行', waiting: '待前序' })[action.state]}
                        </li>
                    ))}
                    </ol>
                </details>
            )}
            {parts.map((part) => (
                <p className="tr-item" key={`${part.code}/${part.revision}`}>
                    {part.code}{part.revision && ` · 版本 ${part.revision}`} · 应装 {part.required} / 已装 {part.installed}
                </p>
            ))}
            {materialShortages.length > 0 && (
                <div className="tr-item" role="status">
                    <strong>本工序待料</strong>
                    <ul>
                        {materialShortages.map((m) => (
                            <li key={`${m.code}/${m.revision}`}>{m.code}{m.revision && ` · 版本 ${m.revision}`} · 缺 {m.short}</li>
                        ))}
                    </ul>
                    {p.desk.materials_link && (
                        <Link className="tr-button tr-secondary" href={'/operator/execution?area=materials&order=' + encodeURIComponent(order.order_no)}>
                            查看本工单领退料
                        </Link>
                    )}
                </div>
            )}
            {(pass?.checks ?? []).map((c) => (
                <p className="tr-item" key={c}>
                    ✓ {c}
                </p>
            ))}
            {values(production) && <Definition items={(meta.fields || []).map((f) => [f.label, production[f.key]])} />}
            {(meta.feeders || []).map((f) => {
                const t = relevant.find((r) => r.kind === 'feeder' && r.task_key === f.key);
                return (
                    <p className="tr-item" key={f.key}>
                        {f.label} · {t?.reference || '待预装'}
                        {t?.person && ' · ' + t.person}
                        {pass?.production_record?.feeders?.[f.key] && ' · 安装时已复扫'}
                    </p>
                );
            })}
            {(meta.stock_feeders || []).map((feeder) => {
                const codes = pass?.production_record?.stock_feeders?.[feeder.key] || [];
                return (
                    <div className="tr-item" key={feeder.key}>
                        <div>{feeder.label} · {feeder.item_code} {feeder.revision}版 · 每台 {feeder.quantity} 件</div>
                        {codes.map((code) => (
                            <div key={code}><Link href={`/preassembly?code=${encodeURIComponent(code)}`}>{code}</Link></div>
                        ))}
                    </div>
                );
            })}
            {(meta.signers || []).map((s) => {
                const x = relevant.find((t) => t.kind === 'signer' && t.task_key === s.key);
                const signingStation = mapped && step.stations.includes(s.station) ? station : s.station;
                return (
                    <div className="tr-item" key={s.key}>
                        {s.label} · {x ? x.person + ' · ' + time(x.performed_at) : '待签认'}
                        {!x &&
                            acting &&
                            canOperate &&
                            !shiftSupportOnly &&
                            (!ordered || (nextAction?.pending_signers.includes(s.key)
                                && (nextAction.recorded || nextAction.kind === 'finish_step'))) &&
                            (!mapped || station) &&
                            permit(signingStation, step.critical) &&
                            !relevant.some(
                                (t) => t.kind === 'signer' && Number(t.performed_by) === Number(p.auth.user.id)
                                    && (!ordered || [nextAction.id + '_1', nextAction.id + '_2'].includes(t.task_key)),
                            ) && (
                                <Submit
                                    action="route-task"
                                    node={node}
                                    title={s.label}
                                    fixed={{
                                        number: step.number,
                                        station_id: signingStation,
                                        kind: 'signer',
                                        key: s.key,
                                    }}
                                />
                            )}
                    </div>
                );
            })}
            {step.test && <TestList rows={tests.filter((t) => t.step_no === step.number)} />}
            {step.test && (
                <TestReportPanel
                    step={step}
                    report={current?.number === step.number ? p.testReports : null}
                    unit={unit}
                    canOpen={acting && (ordered ? actionReady('device_test') : (!step.timed || !!pass?.started_at))}
                    canRun={acting && (ordered ? actionReady('device_test') : (!step.timed || !!pass?.started_at))}
                />
            )}
            {acting &&
                step.test &&
                (step.test_report?.min_reports ?? 1) === 1 &&
                p.canSimulateTest &&
                permit(station, true) &&
                (ordered ? actionReady('device_test') : (!step.timed || pass?.started_at)) &&
                !tests.some((t) => t.step_no === step.number && t.cycle === cycle) && (
                    <div className="tr-item">
                        <h3>本机演练测试台</h3>
                        <p>此处生成的结果会标记为模拟数据。</p>
                        <Submit
                            node={node}
                            action="training-test"
                            fixed={{ number: step.number, verdict: 'pass' }}
                            title="上报模拟合格结果"
                        />
                        <Submit
                            node={node}
                            action="training-test"
                            fixed={{ number: step.number, verdict: 'fail' }}
                            title="上报模拟不合格结果"
                        />
                    </div>
                )}
            {fqcLast && (
                <Definition
                    items={[
                        ['FQC 签放行', unit?.fqc_person],
                        ['包装时间', time(unit?.packed_at)],
                        ['托盘号', unit?.pallet],
                        ['成品库位', stock?.location],
                        ['入库单号', stock?.document_no],
                    ]}
                />
            )}
            {acting && mapped && !station && canOperate &&
                ((ordered && !actionReady('timed_operation')) ||
                    (feedersReady && !materialShortages.length && (!fqcLast || unit.fqc_at || !unit.serial_no))) && (
                assignment?.choices?.length ? (
                    <Submit
                        key={unit.serial_unit_id + '-' + step.number}
                        node={node}
                        action="start"
                        title={ordered && !actionReady('timed_operation') ? '扫描认领工位' : '扫描认领并开工'}
                        fixed={{ number: step.number, unit_id: unit.serial_unit_id, time_mode: 'scan' }}
                        inputs={[stationField(assignment.choices, p.stationOptions), { key: 'scanned_unit', label: '扫描本台整机条码' }]}
                    />
                ) : <p className="tr-note">请在本产线配置有效工位和人员资质。</p>
            )}
            {acting && mapped && station && (!p.selectedOperationStation || Number(p.selectedOperationStation) === Number(station)) && p.stationReturn && (
                p.stationReturn.blocker ? <p className="tr-note">{p.stationReturn.blocker}</p> : (
                    <Submit {...common} action="return-station" title="退回待领" cautious inputs={[{ key: 'reason', label: '退回原因', max: 1500 }]} />
                )
            )}
            {unit && station && (!ordered || step.timed) && (timing?.participating || canWork && (acting || timing)) && (
                <ProductionTimeControls
                    key={unit.serial_unit_id + '-' + step.number}
                    unit={unit}
                    step={step}
                    node={node}
                    stationId={station}
                    timing={timing}
                    actionPending={ordered && actionReady('timed_operation')}
                    enabled={canWork && acting && !p.handoffTakeover && feedersReady &&
                        (recordedTiming || (!plan.graph && timing) || (actionReady('timed_operation') && !materialShortages.length))
                        && (!fqcLast || Boolean(unit.fqc_at))}
                />
            )}
            {acting && canWork && manual.length > 0 && (
                <>
                    {manual.filter((action) => action.kind === 'instruction').map((action) => (
                        <p key={action.id} className="tr-note">{action.parameters.text}</p>
                    ))}
                    {(!combineManualWithFinish || !feedersReady || (fqcLast && p.package?.state !== 'sealed')) && (
                        <Submit
                            {...common}
                            key={manual[0].id}
                            operationKey={manual[0].id}
                            action="station-actions"
                            title="保存作业记录"
                            checks={manualChecks}
                            records={manualRecords}
                        />
                    )}
                </>
            )}
            {acting && feedersReady && canWork && !fqcLast && (
                <>
                    {actionReady('material_bind') && configuredMaterial && meta.stock_feeders?.length > 0
                        && !p.progress.preassembly_installed && (
                            <Submit {...common} action="install-preassembly" title="扫码安装预装件" stockFeeders={meta.stock_feeders} />
                    )}
                    {actionReady('material_bind') && missingParts.length > 0 && !materialShortages.length && (
                        <Submit
                            node={node}
                            action="bind"
                            title="扫描并绑定部件"
                            fixed={{
                                station_id: station,
                                number: step.number,
                                ...(fixedComponentQuantity
                                    ? { quantity: 1 }
                                    : {}),
                            }}
                            inputs={[
                                { key: 'lot', label: '物料批次或部件 SN' },
                                ...(fixedComponentQuantity
                                    ? []
                                    : [
                                          {
                                              key: 'quantity',
                                              label: '实装数量',
                                              type: 'number',
                                              min: '0.001',
                                              step: '0.001',
                                              initial: '1',
                                          },
                                      ]),
                                ...(substitutes.length ? [{
                                    key: 'substitute_approval_id',
                                    label: '替代批准（使用替代件时选择）',
                                    options: substitutes,
                                    optional: true,
                                    emptyLabel: '使用 BOM 原件',
                                }] : []),
                            ]}
                        />
                    )}
                    {fitted.length > 0 && (
                        <Action
                            action="remove"
                            title="拆下部件"
                            collapsible
                            fixed={{
                                serial: unit.serial_no || unit.psn,
                                station_id: station,
                                ...(plan.graph ? { number: step.number } : {}),
                                return_traveler: 1,
                                traveler_node: node,
                            }}
                            fields={[
                                choice(
                                    'component_id',
                                    '在装部件',
                                    fitted.map((c) => option(c.id, c.identifier)),
                                ),
                                reason,
                            ]}
                        />
                    )}
                    {signersReady && finishReady && pendingFinish.length === 0 && (
                        <Submit
                            {...common}
                            action="finish"
                            title="确认本工序完工"
                            fixed={{ ...common.fixed, unit_id: unit.serial_unit_id }}
                            inputs={[{ key: 'scanned_unit', label: '复扫整机码（可选）', optional: true }]}
                            checks={checkList}
                            records={recordList}
                            feeders={meta.feeders || []}
                            stockFeeders={configuredMaterial ? [] : meta.stock_feeders || []}
                        />
                    )}
                    {pendingFinish.length > 0 && (
                        <ul className="tr-note" aria-label="完工前还需处理">
                            {pendingFinish.map((item) => (
                                <li key={item}>{item}</li>
                            ))}
                        </ul>
                    )}
                </>
            )}
            {acting && fqcLast && (
                <>
                    {!unit.serial_no && canWork && !shiftSupportOnly && (
                        <Submit
                            node={node}
                            action="label"
                            title="绑定成品 SN"
                            fixed={{ station_id: station }}
                            inputs={[{ key: 'sn', label: '成品 SN' }]}
                        />
                    )}
                    {unit.serial_no && !unit.fqc_at && canSignFinal && permit(inspectionStation, true, inspection) && (
                        <Submit node={node} action="fqc" title="签署 FQC 放行" checks={plan.fqc} fixed={{ station_id: inspectionStation }} />
                    )}
                    {unit.fqc_at &&
                        !stock &&
                        !clockBlocker &&
                        finishReady &&
                        signersReady &&
                        p.package?.state === 'sealed' &&
                        canWork && (
                            <Submit
                                node={node}
                                action="store-product"
                                title="确认包装入库"
                                checks={checkList}
                                records={recordList}
                                feeders={meta.feeders || []}
                                fixed={{ station_id: station, ...(p.destination ? { bin: p.destination } : {}) }}
                                inputs={p.destination ? [] : [{ key: 'bin', label: '成品库位码' }]}
                            >
                                {p.destination && (
                                    <p className="tr-note">
                                        请把整机放到成品库位 <strong>{p.destination}</strong> 后确认。
                                    </p>
                                )}
                            </Submit>
                        )}
                </>
            )}
            {canPack && (
                <div className="tr-item">
                    <p>
                        {p.package?.state === 'open'
                            ? '整机已装入容器，封箱或封托后可入库。'
                            : stock
                              ? '这台已有入库凭据，补装箱或托盘后即可发运。'
                              : '请扫描整机 SN，系统会关联本工单的箱或托盘。'}
                    </p>
                    <Link className="tr-button tr-secondary" href={packAddress}>
                        {stock ? '补登记箱或托盘' : p.package?.state === 'open' ? '继续封箱或封托' : '打开包装工位'}
                    </Link>
                </div>
            )}
            {active &&
                !p.preassemblyBranch &&
                !last.traveler?.pack_to_stock &&
                (plan.graph ? p.readyOperations.length === 0 : !current) &&
                unit.completed_at &&
                step.number === last.number && (
                    <>
                        {!unit.serial_no && canOperate && !shiftSupportOnly && (p.stationAssignments?.[last.number]?.operable ?? true) && permit(lastStation, last.critical) && (
                            <Submit
                                node={node}
                                action="label"
                                title="绑定成品 SN"
                                fixed={{ station_id: lastStation }}
                                inputs={[{ key: 'sn', label: '成品 SN' }]}
                            />
                        )}
                        {unit.serial_no && !unit.fqc_at && canSignFinal && permit(inspectionStation, true, inspection) && (
                            <Submit node={node} action="fqc" title="签署 FQC 放行" checks={plan.fqc} fixed={{ station_id: inspectionStation }} />
                        )}
                        {unit.fqc_at && !stock && p.canReceive && (
                            <Submit
                                node={node}
                                action="store-product"
                                title="成品扫码入库"
                                inputs={[{ key: 'bin', label: '成品库位码' }]}
                            />
                        )}
                    </>
                )}
        </aside>
    );
}

export default function WorkOrderTraveler() {
    const page = usePage();
    const p = page.props;
    const {
        order,
        plan,
        unit,
        units,
        passes,
        tasks,
        tests,
        history,
        quality,
        stock,
        materials,
        components,
        base,
        errors,
    } = p;
    const search = new URL(page.url, window.location.origin).searchParams;
    const tabs =
        unit && (p.canQuality || p.holds.length || p.reworks.length) ? [...recordTabs, '质量与返工'] : recordTabs;
    const defaultTab = search.get('tab') || p.firstTask?.tab;
    const tab = tabs.includes(defaultTab) ? defaultTab : tabs[0];
    const showLaunch = search.has('launch') || (!unit && !search.has('hideLaunch'));
    function updateView(changes) {
        const params = new URL(page.url, window.location.origin).searchParams;
        for (const [key, value] of Object.entries(changes)) {
            if (value) params.set(key, value);
            else params.delete(key);
        }
        const query = params.toString();
        const url = base + (query ? '?' + query : '');
        if (plan.graph && Object.hasOwn(changes, 'node')) {
            router.get(url, {}, { replace: true, preserveScroll: true, preserveState: true });
        } else {
            router.replace({ url, preserveScroll: true, preserveState: true });
        }
    }
    const initial = plan.steps.find((s) => s.number === p.current?.number) || plan.steps[0];
    const nodes = plan.steps.flatMap((s) => [
        { step: s, feeder: null },
        ...(s.traveler?.feeders || []).map((f) => ({ step: s, feeder: f })),
    ]);
    const selected = search.get('node') || p.firstTask?.node || recordKey(initial);
    const active = nodes.find((n) => recordKey(n.step, n.feeder) === selected);
    const nextTask = p.firstTask;
    const state =
        unit?.serial_status === 'shipped'
            ? '已发运'
            : unit?.serial_status === 'scrapped'
              ? '已报废'
              : unit?.serial_status === 'blocked'
                ? '已冻结 · 等待质量处理'
                : stock && plan.steps.at(-1)?.traveler?.pack_to_stock && p.package?.state !== 'sealed'
                  ? '已入库 · 待补封装'
                  : stock
                    ? '成品在库'
                    : unit?.fqc_at && p.current?.traveler?.pack_to_stock
                      ? p.package?.state === 'sealed'
                          ? '待成品入库'
                          : p.package?.state === 'open'
                            ? '待封装'
                            : '待包装'
                      : unit
                        ? (plan.graph ? p.readyOperations.length > 0 : p.current)
                            ? '生产中'
                            : '待成品入库'
                        : '待上线';
    const stateTone =
        unit?.serial_status === 'shipped' || (stock && p.package?.state === 'sealed') ? 'done' : 'current';
    const done = plan.steps.filter((step) => nodeStatus(step, null, p)[1] === 'done').length;
    function selectNode(s, f) {
        const key = recordKey(s, f);
        updateView({ node: selected === key ? 'closed' : key });
    }
    const completedFeeders = nodes.filter((n) => n.feeder && nodeStatus(n.step, n.feeder, p)[1] === 'done').length;
    const productionRows = [
        ...(p.routePreparations || []).filter((task) => task.performed_at).map((task) => [
            task.performed_at, task.step.name, '工单准备', task.person, task.name + ' · ' + task.workstation,
        ]),
        ...passes
            .filter((v) => v.finished_at && v.started_at && plan.steps.find((s) => s.number === v.step_no)?.timed)
            .map((v) => [v.started_at, stepName(plan, v.step_no), '工位开工', v.starter, '轮次 ' + v.cycle]),
        ...passes.map((v) => [
            v.finished_at || v.started_at,
            stepName(plan, v.step_no),
            v.finished_at ? '工序完工' : '工位开工',
            v.finisher || v.starter,
            (v.invalidated_at ? '历史轮次 · ' : '') +
                (v.checks ?? []).join('，') +
                (values(v.production_record?.fields)
                    ? ' · ' + Object.values(v.production_record.fields).join(' / ')
                    : ''),
        ]),
        ...tasks.map((t) => {
            const s = plan.steps.find((v) => v.number === t.step_no);
            const f = (s?.traveler?.[t.kind === 'feeder' ? 'feeders' : 'signers'] || []).find(
                (v) => v.key === t.task_key,
            );
            return [
                t.performed_at,
                f?.label || t.task_key,
                t.kind === 'feeder' ? '预装完成' : '岗位签认',
                t.person,
                [t.reference, t.notes].filter(Boolean).join(' · '),
            ];
        }),
        ...history
            .filter((h) =>
                [
                    'fqc_signed',
                    'ipqc_hold_cleared',
                    'packed',
                    'finished_stock_received',
                    'label_applied',
                    'component_bound',
                    'stock_preassembly_bound',
                    'stock_preassembly_received',
                    'stock_preassembly_removed',
                    'unit_started',
                    'unit_label_prepared',
                    'unit_label_confirmed',
                    'unit_label_reprint_authorized',
                    'station_claimed',
                    'station_returned',
                    'production_time_join',
                    'production_time_leave',
                    'production_time_paused',
                    'production_time_resume',
                    'production_time_handoff',
                    'production_time_takeover',
                    'completed_record_corrected',
                ].includes(h.parameters?.event),
            )
            .map((h) => [
                h.processed_at,
                h.workstation?.name || (h.parameters?.step ? stepName(plan, h.parameters.step) : '整机'),
                {
                    fqc_signed: 'FQC 放行',
                    ipqc_hold_cleared: '解除巡检冻结',
                    packed: '完成包装',
                    finished_stock_received: '成品过账',
                    label_applied: '成品贴标',
                    component_bound: '部件绑定',
                    stock_preassembly_bound: '通用预装并入',
                    stock_preassembly_received: '预装交接',
                    stock_preassembly_removed: '预装件拆下待判',
                    unit_started: '首站上线',
                    unit_label_prepared: '确定最终 SN',
                    unit_label_confirmed: '实物回扫确认',
                    unit_label_reprint_authorized: '原 SN 补打登记',
                    station_claimed: '工位认领',
                    station_returned: '退回待领',
                    production_time_join: '加入作业',
                    production_time_leave: '结束个人参与',
                    production_time_paused: '暂停工位作业',
                    production_time_resume: '恢复工位作业',
                    production_time_handoff: '交接下一班',
                    production_time_takeover: '扫码接续作业',
                    completed_record_corrected: '完工记录更正',
                }[h.parameters.event],
                h.operator?.name,
                [
                    h.parameters?.identifier,
                    h.parameters?.reference,
                    h.parameters?.batch,
                    h.parameters?.sn,
                    h.parameters?.mode === 'unreadable' && '主管核实',
                    h.parameters?.reason,
                    h.parameters?.evidence,
                    h.parameters?.pallet_no,
                    h.parameters?.location,
                    h.parameters?.document,
                    h.parameters?.hold && '冻结记录 #' + h.parameters.hold,
                    h.parameters?.signature_id && '已本人核验',
                    h.parameters?.note,
                    h.parameters?.event === 'completed_record_corrected' &&
                        (h.parameters.field + ' · ' + h.parameters.previous + ' → ' + h.parameters.value + ' · ' + h.parameters.reason),
                ]
                    .filter(Boolean)
                    .join(' · '),
            ]),
    ].sort((a, b) => Date.parse(a[0]) - Date.parse(b[0]));
    return (
        <div className="tr-page">
            <Head title={order.title + ' · ' + order.order_no} />
            <StationRecovery group={`traveler:${order.id}`} />
            <nav className="tr-breadcrumb">
                {p.shell === 'admin' ? (
                    <Link href="/admin/work-orders">全部工单</Link>
                ) : (
                    <Link href="/operator/queue">待加工队列</Link>
                )}
                <span> / </span>
                {p.shell === 'admin' ? (
                    <Link href={'/admin/work-orders/' + order.id}>{order.order_no}</Link>
                ) : (
                    <span>{order.order_no}</span>
                )}
                <span> / 工艺流转卡</span>
                {unit && p.canOperate && (
                    <Link href={'/operator/production-time/corrections?serial=' + encodeURIComponent(unit.serial_no || unit.psn)}>
                        工时补正
                    </Link>
                )}
            </nav>
            <header className="tr-title">
                <div>
                    <h1>{order.title}</h1>
                    <p>
                        {order.order_no}　·　{order.product}　·　{plan.revision} 版　·　{p.line?.name}
                        {order.rehearsal && '　·　本机演练'}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {p.preassemblyUrl && <Link href={p.preassemblyUrl} className="tr-button tr-secondary">{p.preassemblyBranch ? '交接预装件' : '通用预装'}</Link>}
                    {order.reference_available && (
                        <a href={base + '/reference'} target="_blank" rel="noreferrer" className="tr-button tr-secondary">
                            查看来源工艺图
                        </a>
                    )}
                </div>
            </header>
            <div className="tr-bar">
                <label>
                    {p.preassemblyBranch ? '预装件' : '整机'}
                    {units.length > 1 ? (
                        <select
                            aria-label="选择整机"
                            value={unit?.serial_unit_id ?? ''}
                            onChange={(e) => router.get(base, { unit: e.target.value, ...(p.selectedOperationStation ? { workstation: p.selectedOperationStation } : {}) })}
                        >
                            {units.map((u) => (
                                <option value={u.id} key={u.id}>
                                    {u.label} {u.label !== u.psn && ' · ' + u.psn}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <span> {unit?.serial_no || unit?.psn || '尚未上线'}</span>
                    )}
                </label>
                <span>
                    主工序{' '}
                    <strong>
                        {done} / {plan.steps.length}
                    </strong>
                </span>
                <span>
                    预装{' '}
                    <strong>
                        {completedFeeders} / {nodes.length - plan.steps.length}
                    </strong>
                </span>
                <span className={'tr-state ' + stateTone}>{state}</span>
            </div>
            {p.desk.preparations?.length > 0 && (
                <section className="tr-panel" id="order-preparation" aria-label="贴码前工单准备">
                    <h2>贴码前工单准备</h2>
                    {p.desk.preparations.map((action) => (
                        <article key={action.id} className="tr-item">
                            <h3>{action.step.name} · {action.name}</h3>
                            <p>{action.text}</p>
                            {action.performed_at ? (
                                <p>{action.person} · {action.workstation} · {time(action.performed_at)}</p>
                            ) : action.current ? (
                                p.desk.preparation_stations.length > 0 ? (
                                    <PrepareWorkOrder key={p.desk.preparation_release_id + '-' + action.id}
                                        order={order.id} release={p.desk.preparation_release_id} action={action}
                                        stations={p.desk.preparation_stations.map((id) => p.stationOptions[id]).filter(Boolean)} />
                                ) : <p>等待合格工位的操作员确认。</p>
                            ) : <p>等待上一项准备完成。</p>}
                        </article>
                    ))}
                </section>
            )}
            {p.desk.can_launch && (
                <section className="tr-panel" aria-label={p.desk.requires_unit_label ? '登记最终 SN' : '首站上线'}>
                    <button
                        type="button"
                        className="tr-button tr-secondary"
                        aria-expanded={showLaunch}
                        onClick={() =>
                            updateView({ launch: showLaunch ? null : '1', hideLaunch: showLaunch ? '1' : null })
                        }
                    >
                        {showLaunch ? '收起登记信息' : p.desk.requires_unit_label ? '登记最终 SN' : unit ? '再上线一台' : '首站上线'}
                    </button>
                    {showLaunch && (
                        <>
                            <h2>{p.desk.requires_unit_label ? '贴标工序' : '首站上线'} · {p.desk.first.name}</h2>
                            <p>
                                {p.desk.requires_unit_label ? '已登记' : '已上线'} {p.desk.launched} 台，还可登记 {p.desk.remaining} 台。
                            </p>
                            {p.desk.shortages.length ? (
                                <>
                                    <p>下一台在 {p.desk.first.name} 作业缺少以下已签收物料。</p>
                                    <ul>
                                        {p.desk.shortages.map((m) => (
                                            <li key={m.code + '-' + m.revision}>
                                                {m.code} · {m.revision || '通用'} · 待签收 {Number(m.short)}
                                            </li>
                                        ))}
                                    </ul>
                                    <Link
                                        className="tr-button tr-secondary"
                                        href={
                                            '/operator/execution?area=materials&order=' +
                                            encodeURIComponent(order.order_no)
                                        }
                                    >
                                        查看领料签收
                                    </Link>
                                </>
                            ) : p.desk.requires_unit_label ? (
                                <PrepareUnitLabel order={order.id} stations={p.desk.first_stations.map((id) => p.stationOptions[id]).filter(Boolean)}
                                    node={recordKey(p.desk.first)} />
                            ) : (
                                <Submit
                                    action="launch"
                                    title="首站登记上线"
                                    fixed={{
                                        order_id: order.id,
                                        ...(!p.desk.first.stations ? { station_id: p.desk.first.station } : {}),
                                    }}
                                    node={recordKey(p.desk.first)}
                                    inputs={[
                                        ...(p.desk.first.stations ? [stationField(p.desk.first_stations, p.stationOptions)] : []),
                                        {
                                            key: 'psn',
                                            label: '过程码（留空自动发号）',
                                            optional: true,
                                        },
                                    ]}
                                />
                            )}
                        </>
                    )}
                </section>
            )}
            {p.unitLabel && !p.shiftSupportOnly && (
                <UnitLabelPanel key={unit.serial_unit_id + '-' + p.unitLabel.station_id}
                    unit={unit.serial_unit_id} label={p.unitLabel} formatTime={time} />
            )}
            <nav aria-label="工单记录" className="tr-tabs">
                {tabs.map((t) => (
                    <button key={t} type="button" aria-pressed={tab === t} onClick={() => updateView({ tab: t })}>
                        {t}
                    </button>
                ))}
            </nav>
            {p.orderBlocker && (
                <p className="tr-note" role="status">
                    {p.orderBlocker}
                </p>
            )}
            {p.shell === 'operator' && nextTask && (nextTask.node !== selected || nextTask.tab !== tab) && (
                <p className="tr-note"><Link className="tr-button tr-secondary" href={nextTask.href}>
                    返回当前作业 · {nextTask.action}
                </Link> <span>{nextTask.place}</span></p>
            )}
            {Object.values(errors || {}).length > 0 && (
                <p role="alert" className="tr-error">
                    {Object.values(errors).join(' ')}
                </p>
            )}
            {tab === '质量与返工' && (
                <>
                    <UnitQualityActions />
                    <section className="tr-panel">
                        <h2>质量处置记录</h2>
                        <Table
                            headers={['类型', '工序', '处理记录']}
                            rows={[
                                ...p.holds.map((h) => [
                                    h.cleared_at ? '已解冻' : '冻结',
                                    stepName(plan, h.step_no),
                                    [h.reason, h.clear_reason].filter(Boolean).join(' / '),
                                ]),
                                ...p.reworks.map((r) => [
                                    '返工 #' + r.id,
                                    stepName(plan, r.target_step),
                                    [r.reason, r.repair_notes].filter(Boolean).join(' / '),
                                ]),
                                ...quality.map((q) => [
                                    'IPQC',
                                    stepName(plan, q.step_no),
                                    [q.person, q.passed ? '合格' : '不合格', q.observations].join(' · '),
                                ]),
                            ]}
                        />
                    </section>
                </>
            )}
            {tab === '工艺流程' && (
                <>
                    <div className="tr-io">
                        <section>
                            <h2>输入</h2>
                            <span>原材 · {materials.length} 笔发料</span>
                            <span>
                                图纸 · {order.drawings?.length ? order.drawings.length + ' 份' : '装配图原件待提供'}
                            </span>
                            <span>生产计划 · {Number(order.planned_qty)} 台</span>
                            <span>销售计划 · {order.customer_order_no || '未关联'}</span>
                        </section>
                        <section>
                            <h2>输出</h2>
                            <span>{state}</span>
                            {unit && tests.length > 0 && <span>本台检测 {tests.length} 项</span>}
                        </section>
                    </div>
                    <div className="tr-columns">
                        <section className="tr-panel tr-diagram" aria-label="工艺流程图">
                            <div className="tr-legend">
                                {Object.entries(classes).map(([k, v]) => (
                                    <span className="tr-legend-item" key={k}>
                                        <i className={'tr-dot ' + k} />
                                        {v}
                                    </span>
                                ))}
                            </div>
                            <div className="tr-grid tr-grid-head">
                                <span>预装支线</span>
                                <span>过程</span>
                                <span>责任人</span>
                            </div>
                            {plan.steps.map((s, index) => {
                                const meta = s.traveler ?? {};
                                const [status, tone] = nodeStatus(s, null, p);
                                return (
                                    <div
                                        className={'tr-grid tr-row ' + (plan.graph || index === plan.steps.length - 1 ? 'last' : '')}
                                        key={s.number}
                                    >
                                        <div className="tr-branches">
                                            {(meta.feeders || []).map((f) => (
                                                <button
                                                    type="button"
                                                    key={f.key}
                                                    className={
                                                        'tr-branch ' +
                                                        (f.class || 'general') +
                                                        (selected === recordKey(s, f) ? ' selected' : '')
                                                    }
                                                    data-node={recordKey(s, f)}
                                                    onClick={() => selectNode(s, f)}
                                                >
                                                    {f.label}
                                                    <small>{nodeStatus(s, f, p)[0]}</small>
                                                </button>
                                            ))}
                                        </div>
                                        <div className="tr-main">
                                            <button
                                                type="button"
                                                data-node={recordKey(s)}
                                                className={
                                                    'tr-node ' +
                                                    (meta.class || 'general') +
                                                    (selected === recordKey(s) ? ' selected' : '')
                                                }
                                                onClick={() => selectNode(s, null)}
                                            >
                                                <span>
                                                    <b className="tr-num">{String(s.number).padStart(2, '0')}</b>
                                                    {s.name}
                                                </span>
                                                <small className={'tr-state ' + tone}>{status}</small>
                                            </button>
                                            {plan.graph && prerequisitesFor(s, plan).length > 0 && (
                                                <small className="tr-note">前置工序 {prerequisitesFor(s, plan).map((dependency) => dependency.name).join('、')}</small>
                                            )}
                                        </div>
                                        <span className="tr-role">{meta.responsible || '—'}</span>
                                    </div>
                                );
                            })}
                        </section>
                        {active && (
                            <Detail
                                key={
                                    recordKey(active.step, active.feeder) +
                                    '/' +
                                    (unit?.id || '') +
                                    '/' +
                                    (cycleFor(active.step, p) || 0)
                                }
                                {...active}
                                node={recordKey(active.step, active.feeder)}
                            />
                        )}
                    </div>
                </>
            )}
            {tab === '生产记录' && (
                <section className="tr-panel">
                    <h2>生产与签认记录</h2>
                    <Table
                        headers={['记录时间', '工序或工位', '作业', '实际人员', '记录内容']}
                        rows={productionRows.map(([t, ...rest]) => [time(t), ...rest])}
                    />
                    {p.reworks.length > 0 && (
                        <>
                            <h3>返工记录</h3>
                            <Table
                                headers={['返工工序', '原因', '处理记录', '关闭时间']}
                                rows={p.reworks.map((r) => [
                                    stepName(plan, r.target_step),
                                    r.reason,
                                    r.repair_notes,
                                    time(r.closed_at),
                                ])}
                            />
                        </>
                    )}
                    {p.holds.length > 0 && (
                        <>
                            <h3>冻结记录</h3>
                            <Table
                                headers={['工序', '原因', '解除依据', '解除时间']}
                                rows={p.holds.map((r) => [
                                    stepName(plan, r.step_no),
                                    r.reason,
                                    r.clear_reason,
                                    time(r.cleared_at),
                                ])}
                            />
                        </>
                    )}
                </section>
            )}
            {tab === '检测记录' && (
                <div className="tr-columns">
                    <section className="tr-panel">
                        <h2>设备测试记录 · {tests.length}</h2>
                        <TestList rows={tests} />
                    </section>
                    <aside className="tr-panel">
                        <h2>成品质量放行</h2>
                        <Definition
                            items={[
                                ['签放行人', unit?.fqc_person],
                                ['签放行时间', time(unit?.fqc_at)],
                                ['检验项', unit?.fqc_checks?.join('、')],
                            ]}
                        />
                        {quality.length > 0 && (
                            <>
                                <h3>过程检验</h3>
                                <Table
                                    headers={['工序', '人员', '结果']}
                                    rows={quality.map((q) => [
                                        stepName(plan, q.step_no),
                                        q.person,
                                        (q.passed ? '合格' : '不合格') + ' · ' + q.observations,
                                    ])}
                                />
                            </>
                        )}
                    </aside>
                </div>
            )}
            {tab === '物料与入库' && (
                <section className="tr-panel">
                    {p.desk.materials_link && (
                        <Link
                            className="tr-button tr-secondary"
                            href={'/operator/execution?area=materials&order=' + encodeURIComponent(order.order_no)}
                        >
                            本工单领退料
                        </Link>
                    )}
                    <MaterialReadyList availability={p.availableMaterials} />
                    <h2>本工单原材与领用记录</h2>
                    <Table
                        headers={['物料', '来料批号', '采购单 / 送货单', '来料检验', '发料 / 签收', '领料凭据', '数量']}
                        rows={materials.map((m) => [
                            m.code + ' · ' + m.name,
                            m.lot_number,
                            [m.order_no, m.delivery_no].filter(Boolean).join(' / '),
                            m.inspection_id ? (
                                p.canInspect ? (
                                    <Link className="text-om-accent" href={'/operator/inspections/' + m.inspection_id}>
                                        {resultName(m.inspection_status)} · #{m.inspection_id}
                                    </Link>
                                ) : (
                                    resultName(m.inspection_status)
                                )
                            ) : null,
                            [m.warehouse, m.receiver].filter(Boolean).join(' / '),
                            m.reference,
                            <span>
                                仓发 {Number(m.quantity)} · {m.signed_at
                                    ? `实收 ${m.total_received_qty} · 退 ${Number(m.returned_qty)} · 核销 ${Number(m.written_off_qty)} · 待核 ${m.pending_qty} · 净签收 ${m.net_qty}`
                                    : '待签收'}
                                {m.document_state !== 'posted' && ' · 凭据未过账'}
                            </span>,
                        ])}
                    />
                    <h3>本台装入部件</h3>
                    <Table
                        headers={['物料', '标识', '人员', '绑定时间', '状态']}
                        rows={components.map((c) => [
                            [c.material?.code, c.material?.name, c.actual_revision,
                                c.substitute_approval_id ? '替代批准 #' + c.substitute_approval_id : null].filter(Boolean).join(' · '),
                            c.identifier,
                            c.bound_by?.name,
                            time(c.bound_at),
                            c.unbound_at ? '已拆下' : '在装',
                        ])}
                    />
                    {unit && !p.unitLabel && !p.shiftSupportOnly && (
                        <a
                            className="tr-button tr-secondary"
                            target="_blank"
                            rel="noreferrer"
                            href={'/packaging/labels/serial-unit/' + unit.serial_unit_id + '/pdf'}
                        >
                            打印本台标签
                        </a>
                    )}
                    {p.shipment && (
                        <p>
                            发运单 {p.shipment.shipment_no} · {p.shipment.erp_reference}
                        </p>
                    )}
                    {p.canReceive && stock && !unit?.packed_at && unit?.serial_status !== 'shipped' && (
                        <Submit
                            action="reverse-product"
                            title="撤销未包装成品入库"
                            cautious
                            tab="物料与入库"
                            inputs={[{ key: 'reason', label: '撤销原因' }]}
                        />
                    )}
                    <h3>成品入库凭据</h3>
                    <Definition
                        items={[
                            ['成品 SN', unit?.serial_no],
                            ['托盘号', unit?.pallet],
                            ['入库单号', stock?.document_no],
                            ['成品库位', stock?.location],
                            ['实际入库人', stock?.person],
                            ['过账时间', time(stock?.posted_at)],
                        ]}
                    />
                </section>
            )}
        </div>
    );
}
function TravelerLayout({ children }) {
    return usePage().props.shell === 'admin' ? (
        <AppLayout>{children}</AppLayout>
    ) : (
        <OperatorLayout>{children}</OperatorLayout>
    );
}
WorkOrderTraveler.layout = (page) => <TravelerLayout>{page}</TravelerLayout>;
