import React, { useState } from 'react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import { StationModal } from './TerminalUI.jsx';
import { focusOf } from './terminalApi.js';

export const EXCEPTION_CATEGORIES = [
    { value: 'barcode_unreadable', label: '条码无法识别 / 污损' },
    { value: 'material_shortage', label: '缺料 / 待料' },
    { value: 'equipment_fault', label: '设备 / 工装异常' },
    { value: 'process_quality', label: '工艺 / 品质异常待确认' },
    { value: 'other_stop', label: '其他停工暂停' },
];

export function ExceptionSummary({ exception }) {
    const category = EXCEPTION_CATEGORIES.find((item) => item.value === exception.category);
    const code = exception.serial_no || exception.serial || exception.unit_code_input;
    return <div className="st-exception-summary">
        <div className="mes-button-row">
            <Badge tone="warning">{category?.label ?? '工位异常'}</Badge>
            {code && <strong>{code}</strong>}
            {exception.paused_clock && <Badge tone="danger">工时已暂停</Badge>}
        </div>
        <p>{exception.description}</p>
    </div>;
}

function OpenExceptionForm({ job, busy, onSubmit }) {
    const [pauseClock, setPauseClock] = useState(Boolean(job?.unit));
    const [description, setDescription] = useState('');
    function submit(event) {
        event.preventDefault();
        if (busy || !description.trim()) return;
        const form = new FormData(event.currentTarget);
        const code = form.get('unit_code_input')?.trim();
        onSubmit({
            category: form.get('category'), description: description.trim(), pause_clock: pauseClock,
            ...(code && { unit_code_input: code }), ...focusOf(job),
        });
    }
    return <form className="mes-form" onSubmit={submit}>
        {job?.unit ? <p>当前设备：{job.serial} · 工序 {job.step_name}</p>
            : <label className="st-field">相关设备 SN / 条码手录（选填）
                <input name="unit_code_input" maxLength={128} autoComplete="off" />
            </label>}
        <label className="st-field">异常类型
            <select name="category" defaultValue="barcode_unreadable">
                {EXCEPTION_CATEGORIES.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
            </select>
        </label>
        <label className="st-field">异常说明
            <textarea name="description" required maxLength={1500} value={description} onChange={(event) => setDescription(event.target.value)} />
        </label>
        {Boolean(job?.unit) && <label className="st-check">
            <input type="checkbox" name="pause_clock" checked={pauseClock} onChange={(event) => setPauseClock(event.target.checked)} />
            同时暂停当前设备工时计时
        </label>}
        <Button type="submit" variant={pauseClock ? 'danger' : 'primary'} disabled={busy || !description.trim()}>提交异常并登记</Button>
    </form>;
}

function ResolveExceptionForm({ exception, busy, onSubmit }) {
    function submit(event) {
        event.preventDefault();
        if (busy) return;
        const form = new FormData(event.currentTarget);
        onSubmit({ resolution_note: form.get('resolution_note').trim(), resume_clock: form.has('resume_clock') });
    }
    return <form className="mes-form" onSubmit={submit}>
        <ExceptionSummary exception={exception} />
        <p className="mes-muted">开始时间：{exception.started_at ? new Date(exception.started_at).toLocaleString('zh-CN', { hour12: false }) : '—'}</p>
        <label className="st-field">处理结果说明（选填）
            <textarea name="resolution_note" maxLength={1500} />
        </label>
        {exception.paused_clock && <label className="st-check">
            <input type="checkbox" name="resume_clock" defaultChecked />
            解除后自动恢复本台工时计时
        </label>}
        <Button type="submit" disabled={busy}>确认解除异常</Button>
    </form>;
}

export default function StationExceptionModal({ mode, open, onClose, job, exception, busy, onSubmit }) {
    const resolving = mode === 'resolve';
    return <StationModal open={open} onClose={onClose} title={resolving ? '解除工位异常并恢复作业' : '登记工位异常 / 停工暂停'}>
        <fieldset disabled={busy}>
            {resolving ? exception && <ResolveExceptionForm exception={exception} busy={busy} onSubmit={onSubmit} />
                : <OpenExceptionForm job={job} busy={busy} onSubmit={onSubmit} />}
        </fieldset>
    </StationModal>;
}
