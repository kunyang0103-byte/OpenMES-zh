import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import QualitySignatureDialog from '../../../components/QualitySignatureDialog';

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

export default function Action({
    title,
    action,
    fixed = {},
    fields = [],
    area,
    children,
    submit = title,
    collapsible = false,
    requiresSignature = false,
}) {
    const [open, setOpen] = useState(false);
    const [signature, setSignature] = useState(null);
    const implied = Object.fromEntries(
        fields
            .filter((f) => !f.optional && f.options?.length === 1 && f.type !== 'checks')
            .map((f) => [f.key, f.options[0].value]),
    );
    const form = useForm(
        Object.fromEntries(fields.map((f) => [f.key, implied[f.key] ?? f.initial ?? (f.type === 'checks' ? [] : '')])),
    );
    function send(e) {
        e.preventDefault();
        const data = { ...form.data, ...implied, ...fixed, area };
        if (requiresSignature) {
            setSignature({ actionUrl: url + '/' + action, challengeUrl: url + '/' + action + '/signature', data });
            return;
        }
        form.transform(() => data);
        form.post(url + '/' + action, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    }
    if (collapsible && !open) {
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
            <div className="grid gap-3 sm:grid-cols-2">
                {fields.map((f) =>
                    f.type === 'checks' ? (
                        <fieldset key={f.key} className="space-y-2 sm:col-span-2">
                            <legend className="text-sm font-semibold">{f.label}</legend>
                            {f.options.map((label) => (
                                <label key={label} className="mr-4 inline-flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={form.data[f.key]?.includes(label) ?? false}
                                        onChange={(e) => {
                                            const selected = form.data[f.key] || [];
                                            form.setData(
                                                f.key,
                                                e.target.checked
                                                    ? [...selected, label]
                                                    : selected.filter((v) => v !== label),
                                            );
                                        }}
                                    />
                                    {label}
                                </label>
                            ))}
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
            </div>
            {form.errors.execution && (
                <p role="alert" className="text-sm text-om-blocked">
                    {form.errors.execution}
                </p>
            )}
            <div className="flex gap-2">
                <Button type="submit" loading={form.processing}>
                    {collapsible && submit === title ? '确认' + submit : submit}
                </Button>
                {collapsible && (
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={form.processing}
                        onClick={() => {
                            form.reset();
                            form.clearErrors();
                            setOpen(false);
                        }}
                    >
                        取消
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
