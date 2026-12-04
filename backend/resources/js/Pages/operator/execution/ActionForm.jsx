import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import QualitySignatureDialog from '../../../components/QualitySignatureDialog';
import { StationDraftStatus } from '../../../components/operator/StationRecovery';
import { useStationOperation } from '../../../lib/stationOperation';

export const url = '/operator/execution';
export const panel = 'rounded-om border border-om-line bg-om-card p-4 space-y-3';
export const input = 'form-input w-full py-2';
export const field = (key, label, args = {}) => ({ key, label, ...args });
export const option = (value, label) => ({ value: String(value), label });
export const choice = (key, label, options, initial) => field(key, label, { options, initial });
export const amount = field('quantity', '数量', {
    type: 'number',
    initial: '1',
    min: '0.001',
    step: '0.001',
});
export const reason = field('reason', '原因或处理记录', { type: 'textarea' });
export const lot = field('lot', '物料批次码');
export const reference = field('reference', '本次业务凭据号');

const recoverable = {
    'dispatch-material': ['lot', 'quantity', 'substitute_approval_id', 'release_id'],
    'return-material': ['transfer_id', 'lot', 'quantity', 'reason'],
    extra: ['material_id', 'material_revision', 'quantity', 'reason'],
    'approve-extra': ['request_id'],
    bind: ['lot', 'quantity'],
    remove: ['component_id', 'reason'],
    ipqc: ['number', 'passed', 'scope', 'reason'],
    rework: ['number', 'test_step', 'reason'],
    claim: ['station_id', 'scanned_unit'],
    repair: ['reason'],
};

export default function Action({
    title,
    action,
    fixed = {},
    fields = [],
    area,
    children,
    submit = title,
    collapsible = false,
    retainOnClose = false,
    requiresSignature = false,
}) {
    const { order, unit, plan, operationCycles, selectedOperationStation } = usePage().props;
    const cycle = operationCycles?.[fixed.number] ?? operationCycles?.initial ?? unit?.cycle;
    const [open, setOpen] = useState(false);
    const [signature, setSignature] = useState(null);
    const implied = Object.fromEntries(
        fields
            .filter((f) => !f.optional && f.options?.length === 1 && f.type !== 'checks')
            .map((f) => [f.key, f.options[0].value]),
    );
    const initial = Object.fromEntries(fields.map((f) => [f.key, implied[f.key] ?? f.initial ?? (f.type === 'checks' ? [] : '')]));
    const enabled = !requiresSignature && Object.hasOwn(recoverable, action);
    const inertia = useForm(initial);
    const station = useStationOperation({
        group: enabled ? (area ? `workbench:${area}` : `traveler:${order?.id}`) : null,
        context: [action, fixed.order_id, unit?.id, cycle, fixed.station_id, fixed.traveler_node, fixed.side,
            ...(plan?.graph ? [unit?.release_id, fixed.number] : [])],
        title,
        initial,
        recover: enabled ? recoverable[action].filter((key) => Object.hasOwn(initial, key)) : [],
    });
    const form = enabled ? station : inertia;
    function send(e) {
        e.preventDefault();
        const context = fixed.return_traveler ? { traveler_workstation: selectedOperationStation } : {};
        const payload = (values) => {
            const data = { ...values, ...implied, ...fixed, area, ...context };
            if (plan?.graph && unit && data.number) {
                data.operation_release = unit.release_id;
                data.operation_cycle = operationCycles?.[data.number] ?? operationCycles?.initial ?? unit.cycle;
            }
            return data;
        };
        const data = payload(form.data);
        if (requiresSignature) {
            setSignature({ actionUrl: url + '/' + action, challengeUrl: url + '/' + action + '/signature', data });
            return;
        }
        if (enabled) {
            station.submit(url + '/' + action, (values, operation) => ({
                ...payload(values),
                ...(action === 'dispatch-material' ? { reference: 'FL-' + operation } : {}),
                ...(action === 'return-material' ? { reference: 'TL-' + operation } : {}),
            }), () => setOpen(false));
            return;
        }
        inertia.transform(payload);
        inertia.post(url + '/' + action, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                inertia.reset();
                setOpen(false);
            },
        });
    }
    if (collapsible && !open && !station.hasDraft && !station.pending) {
        return (
            <button
                type="button"
                className="text-sm font-semibold text-om-accent py-2 justify-self-start"
                onClick={() => setOpen(true)}
            >
                {title}
            </button>
        );
    }
    return (<>
        <form onSubmit={send} className={panel} aria-busy={form.processing}>
            {title !== submit && <h3 className="font-semibold">{title}</h3>}
            {children}
            {enabled && <StationDraftStatus form={station} />}
            <fieldset className="grid gap-3 sm:grid-cols-2" disabled={form.processing || station.pending || station.recorded}>
                {fields.map((f) =>
                    f.type === 'checks' ? (
                        <fieldset key={f.key} className="space-y-2 sm:col-span-2">
                            <legend className="text-sm font-semibold">{f.label}</legend>
                            {f.options.map((item) => {
                                const { value, label } = typeof item === 'string' ? option(item, item) : item;
                                return <label key={value} className="mr-4 inline-flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={form.data[f.key]?.includes(value) ?? false}
                                        onChange={(e) => {
                                            const selected = form.data[f.key] || [];
                                            form.setData(
                                                f.key,
                                                e.target.checked
                                                    ? [...selected, value]
                                                    : selected.filter((v) => v !== value),
                                            );
                                        }}
                                    />
                                    {label}
                                </label>;
                            })}
                        </fieldset>
                    ) : (
                        <label key={f.key} className="block">
                            <span className="mb-1 block text-sm font-medium">{f.label}</span>
                            {implied[f.key] ? (
                                <span className="block py-2">{f.options[0].label}</span>
                            ) : f.options ? (
                                <select
                                    aria-label={f.label}
                                    className={input}
                                    required={!f.optional}
                                    value={form.data[f.key] ?? ''}
                                    onChange={(e) => form.setData(f.key, e.target.value)}
                                >
                                    <option value="">请选择</option>
                                    {f.options.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </select>
                            ) : f.type === 'textarea' ? (
                                <textarea
                                    className={input}
                                    required={!f.optional}
                                    value={form.data[f.key] || ''}
                                    onChange={(e) => form.setData(f.key, e.target.value)}
                                />
                            ) : f.type === 'file' ? (
                                <input
                                    type="file"
                                    required
                                    onChange={(e) => form.setData(f.key, e.target.files[0] ?? null)}
                                />
                            ) : (
                                <input
                                    className={input}
                                    type={f.type ?? 'text'}
                                    min={f.min}
                                    max={f.max}
                                    step={f.step}
                                    required={!f.optional}
                                    value={form.data[f.key] ?? ''}
                                    onChange={(e) => form.setData(f.key, e.target.value)}
                                />
                            )}
                            {form.errors[f.key] && (
                                <span className="text-sm text-om-blocked">{form.errors[f.key]}</span>
                            )}
                        </label>
                    ),
                )}
            </fieldset>
            {form.errors.execution && (
                <p role="alert" className="text-sm text-om-blocked">
                    {form.errors.execution}
                </p>
            )}
            <div className="flex gap-2">
                <Button type="submit" loading={form.processing} disabled={station.recorded}>
                    {collapsible && submit === title ? '确认' + submit : submit}
                </Button>
                {collapsible && (
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={form.processing || station.pending}
                        onClick={() => {
                            if (!retainOnClose) {
                                form.reset();
                                if (!enabled) inertia.clearErrors();
                            }
                            setOpen(false);
                        }}
                    >
                        {retainOnClose ? '收起' : '取消'}
                    </Button>
                )}
            </div>
        </form>
        {signature && (
            <QualitySignatureDialog request={signature} title={submit} description={'冻结记录 #' + signature.data.hold_id}
                onClose={() => setSignature(null)} onSuccess={() => { form.reset(); setSignature(null); }} />
        )}
    </>);
}
