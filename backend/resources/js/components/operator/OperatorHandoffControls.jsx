import { useEffect, useState } from 'react';
import { useForm, usePage } from '@inertiajs/react';
import { Button } from '@openmes/ui';

export default function OperatorHandoffControls() {
    const { csrf_token, handoffStation, selectedWorkstation, order, workOrder, unit, current, plan } = usePage().props;
    const station = handoffStation ?? selectedWorkstation;
    if (!station?.id) return null;

    return (
        <form action="/operator/handoff" method="POST">
            <input type="hidden" name="_token" value={csrf_token} />
            <input type="hidden" name="station_id" value={station.id} />
            <input type="hidden" name="order_id" value={(order ?? workOrder)?.id ?? ''} />
            <input type="hidden" name="unit_id" value={unit?.serial_unit_id ?? ''} />
            {plan?.graph && current && <input type="hidden" name="number" value={current.number} />}
            <button type="submit" className="shrink-0 rounded-om-sm border border-om-line px-2 py-1.5 text-xs text-om-ink" title={station.name}>
                工位换人
            </button>
        </form>
    );
}

export function TakeOverWork() {
    const form = useForm({ serial: '' });

    function submit(event) {
        event.preventDefault();
        form.post('/operator/handoff/take-over', { preserveScroll: true, onFinish: () => form.reset('serial') });
    }

    return (
        <form onSubmit={submit} className="flex flex-wrap items-center gap-3 border-b border-om-line bg-om-card px-5 py-3">
            <label className="flex flex-wrap items-center gap-2 text-sm font-medium text-om-ink">
                扫描当前整机码接手
                <input
                    className="rounded-om-sm border border-om-line bg-om-bg px-3 py-2"
                    value={form.data.serial}
                    onChange={(event) => form.setData('serial', event.target.value)}
                    autoComplete="off"
                    maxLength={100}
                    required
                />
            </label>
            <Button type="submit" variant="accent" disabled={!form.data.serial.trim() || form.processing}>接手并计时</Button>
            {(form.errors.execution || form.errors.serial) && (
                <p className="text-sm text-om-blocked" role="alert">{form.errors.execution || form.errors.serial}</p>
            )}
        </form>
    );
}

export function ShiftSupportNotice({ expiry, timezone }) {
    const [, setClock] = useState(0);
    useEffect(() => {
        if (!expiry) return;
        const remaining = Date.parse(expiry) - Date.now();
        if (remaining <= 0) return;
        const timer = setTimeout(() => setClock((tick) => tick + 1), remaining + 50);
        return () => clearTimeout(timer);
    }, [expiry]);
    if (!expiry) return null;

    const expired = Date.parse(expiry) <= Date.now();
    const date = new Intl.DateTimeFormat('zh-CN', {
        timeZone: timezone, hour: '2-digit', minute: '2-digit', month: 'numeric', day: 'numeric', hourCycle: 'h23',
    }).format(new Date(expiry));
    return (
        <p className="bg-om-chip px-5 py-2 text-sm text-om-ink" role="status">
            {expired ? '本班跨线支援已结束。' : `本班跨线支援有效至 ${date}。`}
        </p>
    );
}
