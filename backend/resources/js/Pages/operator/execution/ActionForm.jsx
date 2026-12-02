import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';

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

export default function Action({ title, action, fixed = {}, fields = [], area, children, submit = title }) {
    const form = useForm(Object.fromEntries(fields.map((f) => [f.key, f.initial ?? (f.type === 'checks' ? [] : '')])));
    function send(e) {
        e.preventDefault();
        form.transform((values) => ({ ...values, ...fixed, area }));
        form.post(url + '/' + action, {
            preserveScroll: true,
            preserveState: 'errors',
        });
    }
    return (
        <form onSubmit={send} className={panel}>
            <h3 className="font-semibold">{title}</h3>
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
                            {f.options ? (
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
            <Button type="submit" loading={form.processing}>
                {submit}
            </Button>
        </form>
    );
}
