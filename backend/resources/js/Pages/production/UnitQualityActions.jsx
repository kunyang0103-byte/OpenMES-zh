import { usePage } from '@inertiajs/react';
import Action, { choice, field, option, reason } from '../operator/execution/ActionForm';
import PreassemblyRework from './PreassemblyRework';
import QualityDispositionActions from './testing/QualityDispositionActions';

export default function UnitQualityActions() {
    const {
        unit,
        plan,
        current,
        readyOperations = [],
        retestOperations = [],
        operationCycles,
        selectedOperationStation,
        reworks,
        holds,
        components,
        preassemblyBindings = [],
        stationPermits,
        stock,
        passes,
        canQuality,
        qualityDispositionOffers = [],
        canOperate,
        auth,
        progress,
        orderBlocker,
        routePreparations = [],
        stationAssignments = {},
        stationOptions = {},
    } = usePage().props;
    if (!unit) return null;
    const station = (step) => step?.stations ? stationAssignments[step.number]?.actual : step?.station;
    const permits = (step, critical) => {
        if (!step || (selectedOperationStation && Number(selectedOperationStation) !== Number(station(step)))) return false;
        return stationAssignments[step.number]?.[critical ? 'critical_qualified' : 'qualified']
            ?? stationPermits.some((p) => Number(p.workstation_id) === Number(station(step)) && (!critical || p.approved_by));
    };
    const steps = plan.steps.filter((step) => !step.actions?.length ||
        routePreparations.filter((task) => task.step.number === step.number).length !== step.actions.length);
    const toOptions = (rows) => rows.map((s) => option(s.number, s.number + '. ' + s.name));
    const open = reworks.find((r) => !r.closed_at);
    const held = holds.filter((h) => !h.cleared_at && h.kind === 'ipqc');
    const target = steps.find((s) => s.number === open?.target_step);
    const repairChoices = target?.stations && open?.status === 'open' ? stationAssignments[target.number]?.choices ?? [] : [];
    const canRepair = canOperate && !orderBlocker && (repairChoices.length > 0 ||
        permits(target, target?.critical) && (stationAssignments[target.number]?.operable ?? true));
    const isOwner = open?.status === 'claimed' && Number(open.claimed_by) === Number(auth.user.id);
    const eligible = !['shipped', 'scrapped'].includes(unit.serial_status);
    const tests = steps.filter((s) => s.test);
    const arrived = plan.graph ? steps.filter((s) => readyOperations.includes(s.number) ||
        passes.some((p) => p.step_no === s.number && p.finished_at && !p.invalidated_at))
        : steps.filter((s) => !current || s.number <= current.number);
    const activeTests = plan.graph ? tests.filter((s) => readyOperations.includes(s.number) &&
        (!open || retestOperations.includes(s.number))) : current?.test ? [current] : [];
    const testStations = (unit.completed_at ? tests : activeTests).filter(
        (s) =>
            !s.test_report &&
            permits(s, true) &&
            (!s.timed ||
                passes.some(
                    (p) => p.step_no === s.number && p.cycle === (operationCycles?.[s.number] ?? operationCycles?.initial ?? unit.cycle) &&
                        p.started_at && !p.invalidated_at,
                )),
    );
    const inspected = arrived.filter((s) => permits(s, true));
    const missing = (plan.graph ? progress.rework_materials ?? [] : progress.materials)
        .filter((part) => part.required !== part.installed);
    const pendingPreassembly = preassemblyBindings.some((row) => row.rework_id === open?.id && row.detached_at && !row.recovery?.decision);
    const singlePiece = missing.length > 0 && missing.every((part) => part.required - part.installed === 1);
    const fitted = components.filter(
        (c) =>
            !c.unbound_at &&
            (c.bound_step === target?.number ||
                (c.bound_step == null && plan.bom.some((m) => m.id === c.material_id && m.step === target?.number))),
    );
    const form = (title, action, fields, fixed = {}, collapsible = false) => (
        <Action
            key={action + (fixed.number ?? '')}
            title={title}
            action={action}
            fields={fields}
            collapsible={collapsible}
            requiresSignature={action === 'clear-hold'}
            fixed={{
                serial: unit.serial_no || unit.psn,
                return_traveler: 1,
                traveler_tab: '质量与返工',
                ...fixed,
            }}
        />
    );
    return (
        <div className="grid gap-4 md:grid-cols-2">
            <QualityDispositionActions offers={qualityDispositionOffers} unit={unit} steps={plan.steps} />
            {open && (
                <section className="tr-panel">
                    <h3>返工单 #{open.id}</h3>
                    <p>
                        {target?.name} · {open.reason}
                    </p>
                    <p>
                        {
                            {
                                open: '待签收',
                                claimed: '返工中',
                                awaiting_retest: '待复测',
                            }[open.status]
                        }
                    </p>
                </section>
            )}
            {eligible &&
                canQuality &&
                inspected.length > 0 &&
                form('登记 IPQC 巡检', 'ipqc', [
                    choice(
                        'number',
                        '巡检工序',
                        toOptions(inspected),
                        inspected.find((s) => s.number === current?.number)?.number,
                    ),
                    choice('passed', '检验判定', [option(1, '合格'), option(0, '不合格')]),
                    choice('scope', '影响范围', [option('unit', '本台'), option('batch', '整批')], 'unit'),
                    reason,
                ])}
            {canQuality &&
                held.length > 0 &&
                form('解除巡检冻结', 'clear-hold', [
                    choice(
                        'hold_id',
                        '冻结记录',
                        held.map((h) => option(h.id, h.reason)),
                    ),
                    reason,
                ])}
            {eligible &&
                canQuality &&
                !open &&
                qualityDispositionOffers.length === 0 &&
                !stock &&
                !unit.packed_at &&
                tests.length > 0 &&
                form('开单台返工单', 'rework', [
                    choice(
                        'number',
                        '返工工序',
                        toOptions(arrived),
                    ),
                    choice('test_step', '复测工序', toOptions(tests)),
                    reason,
                ])}
            {open?.status === 'open' && canRepair && form('签收返工单', 'claim', target.stations ? [choice(
                'station_id', '实际返工工位', repairChoices.map((id) => option(id, stationOptions[id]?.name || id)),
                repairChoices.length === 1 ? repairChoices[0] : '',
            ), field('scanned_unit', '扫描本台整机条码')] : [])}
            <PreassemblyRework canDetach={canRepair && isOwner} step={target} rework={open} />
            {canRepair && isOwner && missing.length === 0 && !pendingPreassembly && form('登记返工完成', 'repair', [reason])}
            {canRepair && isOwner && missing.length > 0 && (
                <div className="tr-panel space-y-2">
                    <p className="font-semibold">先补齐换件</p>
                    <ul>
                        {missing.map((part) => (
                            <li key={part.code}>
                                {part.code} · 应装 {part.required} · 已装 {part.installed}
                            </li>
                        ))}
                    </ul>
                    {form(
                        '扫描并绑定部件',
                        'bind',
                        [
                            field('lot', '物料批次或部件 SN'),
                            ...(singlePiece
                                ? []
                                : [
                                      field('quantity', '实装数量', {
                                          type: 'number',
                                          initial: 1,
                                          min: 0.001,
                                          step: 0.001,
                                      }),
                                  ]),
                        ],
                        { station_id: station(target), ...(plan.graph ? { number: target.number } : {}), ...(singlePiece ? { quantity: 1 } : {}) },
                    )}
                </div>
            )}
            {canRepair &&
                isOwner &&
                fitted.length > 0 &&
                form(
                    '拆下部件',
                    'remove',
                    [
                        choice(
                            'component_id',
                            '在装部件',
                            fitted.map((c) => option(c.id, c.material?.name + ' · ' + c.identifier)),
                        ),
                        reason,
                    ],
                    { station_id: station(target), ...(plan.graph ? { number: target.number } : {}) },
                    true,
                )}
            {eligible &&
                canQuality &&
                testStations.length > 0 &&
                (!open || open.status === 'awaiting_retest') &&
                (plan.graph ? testStations : [null]).map((step) => form(
                    step ? '质量补录测试结果 · ' + step.name : '质量补录测试结果', 'supplement', [
                    ...(!step ? [choice(
                        'station_id',
                        '测试工位',
                        testStations.map((s) => option(station(s), s.name)),
                        testStations.length === 1 ? station(testStations[0]) : '',
                    )] : []),
                    field('run_id', '测试运行号'),
                    choice('verdict', '测试判定', [option('pass', '合格'), option('fail', '不合格')]),
                    field('ended_at', '实际测试结束时间', {
                        type: 'datetime-local',
                        step: 1,
                    }),
                    field('original', '原始测试记录', { type: 'file' }),
                    reason,
                ], step ? { number: step.number, station_id: station(step), traveler_node: 'm-' + step.number } : {}))}
        </div>
    );
}
