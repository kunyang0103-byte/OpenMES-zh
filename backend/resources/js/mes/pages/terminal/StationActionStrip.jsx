import React, { useEffect, useRef } from 'react';
import { Check, ChevronRight } from 'lucide-react';
import { resolveActionMeta } from '../engineering/route-designer/routeCatalog.js';

// What the worker does right now, worded for the station screen. The route designer's
// catalog text describes the action for engineers; these lines tell the operator the next move.
const NOW = {
    timed_operation: '回扫整机 SN 登记开工',
    unit_label_confirm: '打印整机码贴在机身，再回扫一次',
    instruction: '阅读作业要点后点「确认作业记录」',
    check_item: '逐条确认后点「确认作业记录」',
    record_field: '填写记录值后点「确认作业记录」',
    material_bind: '按下方清单逐件扫描关键件条码',
    bind_final_sn: '扫描正式铭牌 SN',
    inspection_sheet: '逐项填写并保存检验记录',
    device_test: '等待测试报告或按限值录入',
    pack_to_stock: '开箱/选箱后回扫整机 SN 装箱，封箱后扫成品库位码',
    finish_step: '回扫整机 SN 完工',
};

/** The current step's actions exactly as the route designer published them, in order. */
export function stationActions(job) {
    return (job?.actions ?? []).map((row) => {
        const meta = resolveActionMeta(row.kind);
        return { ...row, label: row.name || meta.name, Icon: meta.Icon, group: meta.g, now: NOW[row.kind] ?? meta.worker };
    });
}

function directive(job, current, scanMode, flow) {
    const { mode, next } = job;
    if (mode === 'inspection_hold') return '本台设备已冻结，请核对异常记录或补充照片';
    if (mode === 'confirm_label') return '打印并贴好整机标签，再使用扫码枪回扫标签';
    if (mode === 'start') return job.waiting || '回扫整机 SN 开工';
    if (job.semi_finished_stock) return '请扫描下一台设备 SN';
    if (mode === 'fqc' && job.end_mode === 'semi_finished') return job.presented ? '完成半成品检验（FQC）放行签字' : '请回扫半成品 SN，核对检验对象';
    if (mode === 'fqc') return job.presented ? '完成成品检验（FQC）放行签字' : '请回扫整机 SN，核对成品检验对象';
    if (next?.kind === 'wait') return next.name || '等待前置条件或他人放行';
    if (!job.mine) return job.time_clock?.state === 'paused'
        ? '请解除异常或回扫本台实物 SN 恢复作业计时' : '请回扫本台实物 SN 核对或接手作业';
    if (scanMode === 'bin') return '扫描成品库位码';
    if (scanMode === 'unit') return '回扫整机 SN 装箱 / 装托';
    if (next?.kind === 'finish') return NOW.finish_step;
    if (next?.kind === 'bind_final_sn') return next.pending_final_sn ? '请贴标后回扫最终 SN 确认' : NOW.bind_final_sn;
    if (next?.kind === 'material') return next.name || NOW.material_bind;
    if (next?.kind === 'inspection_sheet') {
        if (flow?.autoRescan) return '逐项填写自检，填完回扫整机 SN';
        if (flow?.signed('self') && flow.pendingRole === 'mutual') return '请互检员刷卡签认';
        if (flow?.signed('self') && flow.pendingRole === 'supervisor') return '请主管签认';
        if (flow?.missingIpqc && !flow.changed.length && next.needs_ipqc) return '请完成自检记录，等待质检员（IPQC）复核';
        return NOW.inspection_sheet;
    }
    if (next?.kind === 'sign') return `请完成责任签认 · ${next.name}`;
    if (next?.kind === 'timed') return '点击「登记开工」开始计时';
    if (next?.kind === 'test') return NOW.device_test;
    if (next?.kind === 'pack_to_stock') return job.end_mode === 'semi_finished'
        ? '开箱或选箱后回扫半成品 SN 装箱，封箱并完工后扫描半成品仓库位码' : NOW.pack_to_stock;
    return next?.name || current?.now || '请核对本站作业要求';
}

export default function StationActionStrip({ job, scanMode, flow }) {
    const actions = stationActions(job);
    const focus = useRef(null);
    const waiting = job.next?.kind === 'wait' || job.mode === 'inspection_hold';
    const current = waiting ? null : actions.find((row) => row.id != null && row.id === job.next?.action_id)
        ?? actions.find((row) => row.state !== 'done' && (row.kind !== 'finish_step' || (job.mine && job.next?.kind === 'finish')));
    useEffect(() => {
        // Keep the current pill visible without scrolling the workstation or stealing scanner focus.
        const pill = focus.current;
        if (pill) pill.parentElement.scrollLeft = Math.max(0, pill.offsetLeft - 8);
    }, [current?.id]);
    const done = actions.filter((row) => row.state === 'done').length;
    return <div className="st-action-strip">
        {actions.length > 0 && <ol className="st-actions" aria-label={`本工序动作 · 已完成 ${done} / ${actions.length}`}>
            {actions.map((row, index) => {
                const state = row.state === 'done' ? 'done' : row === current ? 'now' : 'todo';
                const { Icon } = row;
                return <li key={row.id ?? `${row.kind}-${index}`} ref={state === 'now' ? focus : null}
                    data-state={state} data-group={row.group} aria-current={state === 'now' ? 'step' : undefined}>
                    <span className="st-actions__mark" aria-hidden="true">
                        {state === 'done' ? <Check size={15} strokeWidth={3} /> : <Icon size={15} />}
                    </span>
                    <span className="st-actions__text">
                        <small>{index + 1}</small>{row.label}
                    </span>
                </li>;
            })}
        </ol>}
        <div className="st-directive" data-waiting={waiting || undefined}>
            <ChevronRight size={18} aria-hidden="true" />{directive(job, current, scanMode, flow)}
        </div>
    </div>;
}
