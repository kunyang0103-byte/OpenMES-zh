import { useForm, usePage } from '@inertiajs/react';
import { Button } from '@openmes/ui';

export default function ReceivingSample({ inspection, editable }) {
    const { sampling } = usePage().props;
    const form = useForm({
        sampled_qty: sampling?.sampled_qty ?? '',
        defective_qty: sampling?.defective_qty ?? '',
        defect_category: sampling?.defect_category ?? '',
        notes: sampling?.notes ?? '',
        photo: null,
    });
    if (!sampling?.id) return null;
    const url = '/operator/inspections/' + inspection.id + '/sampling';
    return (
        <section className="bg-om-card rounded-om border border-om-line p-4 space-y-3">
            <h2 className="font-semibold">SIP 抽样 · {sampling.sip_ref}</h2>
            <p>
                AQL {sampling.aql} · 应抽 {sampling.required_qty} 件 · 接收数 Ac {sampling.accept_count} · 拒收数 Re{' '}
                {sampling.reject_count}
            </p>
            {editable ? (
                <form
                    className="space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(url, { preserveScroll: true });
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        {[
                            ['sampled_qty', '实检件数'],
                            ['defective_qty', '不良件数'],
                            ['defect_category', '不良类别'],
                            ['notes', '抽检备注'],
                        ].map(([key, label], i) => (
                            <label key={key}>
                                {label}
                                <input
                                    className="form-input w-full"
                                    type={i < 2 ? 'number' : 'text'}
                                    min="0"
                                    required={i < 2}
                                    value={form.data[key]}
                                    onChange={(e) => form.setData(key, e.target.value)}
                                />
                            </label>
                        ))}
                        <label>
                            检验照片{sampling.photo_required ? '（必填）' : ''}
                            <input
                                type="file"
                                accept="image/*"
                                onChange={(e) => form.setData('photo', e.target.files[0] ?? null)}
                            />
                        </label>
                    </div>
                    {Object.values(form.errors).map((error) => (
                        <p key={error} role="alert" className="text-om-blocked">
                            {error}
                        </p>
                    ))}
                    <Button type="submit" loading={form.processing}>
                        保存抽样记录
                    </Button>
                </form>
            ) : (
                <p>
                    实检 {sampling.sampled_qty} 件 · 不良 {sampling.defective_qty} 件 · {sampling.defect_category}
                </p>
            )}
            {sampling.evidence_sha256 && (
                <a href={url + '/photo'} className="text-om-accent">
                    查看原始照片
                </a>
            )}
        </section>
    );
}
