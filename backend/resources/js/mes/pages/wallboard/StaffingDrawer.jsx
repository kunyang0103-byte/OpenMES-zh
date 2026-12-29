import React, { useId, useRef, useState } from 'react';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { usePolledResource } from '../../lib/realtime.js';

const endpoint = `${MES_API}/wallboard/staffing`;

function StaffingForm({ row, businessDate, lineId, shift, onSaved, reload, onBusy }) {
    const [existing] = useState(row.staffing);
    const [selectedShift] = useState(row.shift);
    const [planned, setPlanned] = useState(existing?.planned_headcount ?? 0);
    const [actual, setActual] = useState(existing?.actual_headcount ?? 0);
    const [multiplier, setMultiplier] = useState(Number(existing?.crew_multiplier ?? 1).toFixed(3));
    const [target, setTarget] = useState(existing?.target_output ?? '');
    const [notes, setNotes] = useState(existing?.notes ?? '');
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const operation = useRef(null);
    const notesId = useId();
    const conflict = error?.status === 409 && error.code === 'STATE_CONFLICT';

    async function save(event) {
        event.preventDefault();
        if (busy || conflict) return;
        const body = {
            line_id: Number(lineId), business_date: businessDate, version: existing?.version ?? 0,
            planned_headcount: Number(planned), actual_headcount: Number(actual),
            crew_multiplier: Number(multiplier).toFixed(3), target_output: target === '' ? null : Number(target), notes: notes.trim() || null,
        };
        if (selectedShift?.id != null) body.shift_id = selectedShift.id;
        else if (shift || selectedShift?.name) body.shift_name = shift || selectedShift.name;
        const fingerprint = JSON.stringify(body);
        if (operation.current?.fingerprint !== fingerprint) operation.current = { fingerprint, key: newOperationId() };
        const { key } = operation.current;
        setBusy(true);
        onBusy(true);
        setError(null);
        let result;
        try {
            result = (await api(endpoint, { method: 'PUT', body, headers: { 'Idempotency-Key': key, 'X-Idempotency-Key': key } })).data;
        } catch (failure) {
            setError(failure);
        } finally {
            setBusy(false);
            onBusy(false);
        }
        if (result) onSaved(result);
    }

    return <form className="mes-stack" onSubmit={save}>
        {error && <InlineAlert tone="danger" title={conflict ? '出勤记录已更新' : '出勤保存失败'}>
            {conflict ? '此产线班次的出勤记录已被修改。重新载入后核对最新数值，再提交。' : error.message}
            {conflict && <div><Button variant="secondary" onClick={reload}>重新载入出勤记录</Button></div>}
        </InlineAlert>}
        <fieldset disabled={busy || conflict} className="grid gap-3">
            <Input label="应到人数" type="number" min="0" max="2147483647" required value={planned} onChange={(event) => setPlanned(event.target.value)} />
            <Input label="实到人数" type="number" min="0" max="2147483647" required value={actual} onChange={(event) => setActual(event.target.value)} />
            <Input label="工时系数" type="number" min="0.001" max="100" step="0.001" required hint="保留三位小数，例如 3.000" value={multiplier}
                onChange={(event) => setMultiplier(event.target.value)} onBlur={(event) => { if (event.currentTarget.validity.valid) setMultiplier(Number(multiplier).toFixed(3)); }} />
            <Input label="计划产量" type="number" min="0" max="2147483647" value={target} onChange={(event) => setTarget(event.target.value)} />
            <div className="mes-field"><label htmlFor={notesId}>备注</label><textarea id={notesId} className="mes-input" maxLength={500} rows={3} value={notes} onChange={(event) => setNotes(event.target.value)} /></div>
        </fieldset>
        <p className="mes-muted">班次 {selectedShift?.name || shift || '—'}</p>
        <Button type="submit" disabled={busy || conflict}>{busy ? '正在保存…' : '保存出勤'}</Button>
    </form>;
}

function StaffingEditor({ lines, businessDate, lineId: preferredLine, shift: preferredShift, onSaved, onBusy, busy }) {
    const [date, setDate] = useState(businessDate);
    const [lineId, setLineId] = useState(String(preferredLine || lines[0]?.id || ''));
    const [shift, setShift] = useState(preferredShift || '');
    const [shiftInput, setShiftInput] = useState(preferredShift || '');
    const [revision, setRevision] = useState(0);
    const shiftsId = useId();
    const shiftNames = [...new Set(['白班', '夜班', ...lines.map((line) => line.shift?.name).filter(Boolean)])];
    const resource = usePolledResource(async ({ signal }) => {
        const params = new URLSearchParams({ line_id: lineId, business_date: date });
        if (shift) params.set('shift', shift);
        const response = await api(`${MES_API}/wallboard?${params}`, { signal, cache: 'no-store' });
        return response.data.lines.find((row) => String(row.line.id) === lineId) ?? null;
    }, { enabled: Boolean(lineId && date), intervalMs: 0, deps: [lineId, date, shift, revision] });

    return <div className="mes-stack">
        <form className="grid gap-3" onSubmit={(event) => { event.preventDefault(); setShift(shiftInput.trim()); }}>
            <fieldset className="grid gap-3" disabled={busy}>
                <Select label="产线" value={lineId} onChange={(event) => setLineId(event.target.value)}>
                    {lines.map(({ id, code, name }) => <option value={id} key={id}>{code} · {name}</option>)}
                </Select>
                <Input label="生产日期" type="date" required value={date} onChange={(event) => setDate(event.target.value)} />
                <Input label="班次" list={shiftsId} placeholder="当前班次" maxLength={64} value={shiftInput} onChange={(event) => setShiftInput(event.target.value)} />
                <datalist id={shiftsId}>{shiftNames.map((name) => <option value={name} key={name} />)}</datalist>
                <Button type="submit" variant="secondary" disabled={shiftInput.trim() === shift}
                    title={busy ? '正在保存出勤记录，请稍候。' : shiftInput.trim() === shift ? '请先选择或输入其他班次。' : undefined}>读取所选班次</Button>
            </fieldset>
        </form>
        {resource.loading && <p role="status">正在读取出勤记录…</p>}
        {resource.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={resource.refresh}>重试</Button>}>{resource.error.status === 404 ? '所选日期和产线无此班次。' : resource.error.message}</InlineAlert>}
        {resource.data === null && <InlineAlert tone="info">所选日期和产线无此班次。</InlineAlert>}
        {resource.data && shift === shiftInput.trim() && <StaffingForm key={`${lineId}:${date}:${shift}:${revision}`}
            row={resource.data} lineId={lineId} businessDate={date} shift={shift} onSaved={onSaved} onBusy={onBusy} reload={() => setRevision(revision + 1)} />}
    </div>;
}

export default function StaffingDrawer({ open, onClose, onSaved, ...props }) {
    const [busy, setBusy] = useState(false);
    return <AnimatedDrawer open={open} busy={busy} title="班组出勤填报" onClose={() => { if (!busy) onClose(); }}>
        {open && <StaffingEditor {...props} busy={busy} onBusy={setBusy} onSaved={(row) => { onSaved?.(row); onClose(); }} />}
    </AnimatedDrawer>;
}
