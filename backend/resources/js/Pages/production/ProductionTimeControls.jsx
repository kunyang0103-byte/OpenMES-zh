import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

const states = {
    active: '工位计时中',
    paused: '已暂停',
    handoff: '已交接，等待下一班',
    awaiting_scan: '等待本班扫码接续',
};

export default function ProductionTimeControls({ unit, step, node, stationId, timing, enabled, actionPending }) {
    const { plan, operationCycles, selectedOperationStation } = usePage().props;
    const serial = unit?.serial_no || unit?.psn;
    const current = timing?.step === step.number ? timing : null;
    const [scanOpen, setScanOpen] = useState(false);
    const [handoffOpen, setHandoffOpen] = useState(false);
    const start = useForm({ scan: '' });
    const stop = useForm({ note: '' });

    if (!serial || (!current && !enabled)) return null;

    const awaitingScan = current?.state === 'awaiting_scan';
    const confirmAction = actionPending && current?.state === 'active' && current.participating;
    const canStart = enabled && current?.state !== 'handoff' && (!current?.participating || confirmAction);
    const startLabel =
        confirmAction ? '确认工序计时' : current?.state === 'paused' ? '恢复作业' : current?.state === 'active' ? '加入作业' : '开始计时';
    const startAtStation = (mode) => {
        start.transform((data) => ({
            serial: mode === 'scan' ? data.scan : serial,
            unit_id: unit.serial_unit_id,
            station_id: Number(current?.station_id || stationId),
            number: step.number,
            time_mode: mode,
            return_traveler: 1,
            traveler_node: node,
            traveler_workstation: selectedOperationStation,
            ...(plan.graph ? { operation_release: unit.release_id,
                operation_cycle: operationCycles?.[step.number] ?? operationCycles?.initial ?? unit.cycle } : {}),
        }));
        start.post('/operator/execution/start', {
            preserveScroll: true,
            onSuccess: () => {
                start.reset();
                setScanOpen(false);
            },
        });
    };
    const stopAtStation = (action) => {
        stop.transform((data) => ({
            ...data,
            serial,
            run_id: current.id,
            revision: current.revision,
            action,
        }));
        stop.post('/operator/production-time/stop', {
            preserveScroll: true,
            onSuccess: () => {
                stop.reset();
                setHandoffOpen(false);
            },
        });
    };

    return (
        <div className="tr-item">
            {current && (
                <p>
                    {states[current.state]}
                    {current.state === 'active' && ` · ${current.participant_count} 人参与`}
                    {current.participating && ' · 本人工时已开始'}
                </p>
            )}
            {current?.handoff_note && <p>交接说明 · {current.handoff_note}</p>}
            {canStart && !awaitingScan && (
                <>
                    <button
                        type="button"
                        className="tr-button"
                        disabled={start.processing}
                        onClick={() => startAtStation('manual')}
                    >
                        {startLabel}
                    </button>
                    <button
                        type="button"
                        className="tr-button tr-secondary"
                        onClick={() => setScanOpen(!scanOpen)}
                    >
                        扫码{startLabel}
                    </button>
                </>
            )}
            {canStart && (scanOpen || awaitingScan) && (
                <form
                    className="tr-action"
                    onSubmit={(event) => {
                        event.preventDefault();
                        startAtStation('scan');
                    }}
                >
                    <label className="tr-input">
                        <span>整机过程码或成品 SN</span>
                        <input
                            autoFocus
                            autoComplete="off"
                            maxLength={100}
                            required
                            value={start.data.scan}
                            onChange={(event) => start.setData('scan', event.target.value)}
                        />
                    </label>
                    <button className="tr-button" disabled={start.processing}>
                        {awaitingScan ? '扫码接续' : '确认扫码'}
                    </button>
                </form>
            )}
            {current?.participating && (
                <button
                    type="button"
                    className="tr-button tr-secondary"
                    disabled={stop.processing}
                    onClick={() => stopAtStation('leave')}
                >
                    结束个人参与
                </button>
            )}
            {current?.can_stop && current.state === 'active' && (
                <button
                    type="button"
                    className="tr-button tr-secondary"
                    disabled={stop.processing}
                    onClick={() => stopAtStation('paused')}
                >
                    暂停工位作业
                </button>
            )}
            {current?.can_stop && ['active', 'paused'].includes(current.state) && (
                <button
                    type="button"
                    className="tr-button tr-secondary"
                    onClick={() => setHandoffOpen(!handoffOpen)}
                >
                    交接下一班
                </button>
            )}
            {handoffOpen && current?.can_stop && (
                <form
                    className="tr-action"
                    onSubmit={(event) => {
                        event.preventDefault();
                        stopAtStation('handoff');
                    }}
                >
                    <label className="tr-input">
                        <span>交接说明</span>
                        <input
                            maxLength={500}
                            required
                            value={stop.data.note}
                            onChange={(event) => stop.setData('note', event.target.value)}
                        />
                    </label>
                    <button className="tr-button" disabled={stop.processing}>
                        确认交接
                    </button>
                </form>
            )}
            {(start.errors.execution || stop.errors.execution) && (
                <p className="tr-note" role="alert">
                    {start.errors.execution || stop.errors.execution}
                </p>
            )}
        </div>
    );
}
