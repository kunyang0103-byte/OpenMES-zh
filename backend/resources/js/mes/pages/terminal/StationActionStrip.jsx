import React from 'react';
import { Check } from 'lucide-react';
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
    inspection_sheet: '逐项填写自检，填完回扫整机 SN',
    device_test: '等待测试报告或按限值录入',
    pack_to_stock: '依次扫整机码、铭牌 SN、外箱码',
    finish_step: '回扫整机 SN 完工',
};

/** The current step's actions exactly as the route designer published them, in order. */
export function stationActions(job) {
    return (job?.actions ?? []).map((row) => {
        const meta = resolveActionMeta(row.kind);
        return { ...row, label: row.name || meta.name, Icon: meta.Icon, group: meta.g, now: NOW[row.kind] ?? meta.worker };
    });
}

export function currentAction(actions) {
    return actions.find((row) => row.state !== 'done') ?? null;
}

export default function StationActionStrip({ actions, current }) {
    if (!actions.length) return null;
    const done = actions.filter((row) => row.state === 'done').length;
    return <ol className="st-actions" aria-label={`本工序动作 · 已完成 ${done} / ${actions.length}`}>
        {actions.map((row, index) => {
            const state = row.state === 'done' ? 'done' : row.id === current?.id ? 'now' : 'todo';
            const { Icon } = row;
            return <li key={row.id} data-state={state} data-group={row.group} aria-current={state === 'now' ? 'step' : undefined}>
                <span className="st-actions__mark" aria-hidden="true">
                    {state === 'done' ? <Check size={15} strokeWidth={3} /> : <Icon size={15} />}
                </span>
                <span className="st-actions__text">
                    <small>{index + 1}</small>{row.label}
                </span>
            </li>;
        })}
    </ol>;
}
