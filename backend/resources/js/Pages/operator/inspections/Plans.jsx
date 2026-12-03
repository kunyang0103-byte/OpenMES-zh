import { Head, Link, router, useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { useState } from 'react';
import OperatorLayout from '../../../layouts/OperatorLayout';

const path = '/operator/inspections/plans';
const emptyCriterion = () => ({ name: '', type: 'pass_fail', required: true, unit: '', spec_min: '', spec_max: '' });
const types = { pass_fail: '通过 / 不通过', visual: '外观', functional: '功能', measurement: '测量' };
const control = 'form-input block w-full py-2';
const card = 'rounded-om border border-om-line bg-om-card p-4 space-y-3';

function PlanEditor({ plan, materialId }) {
    const form = useForm({
        material_id: String(materialId),
        name: plan?.name ?? '',
        description: plan?.description ?? '',
        criteria: plan?.criteria.map((entry) => ({ ...emptyCriterion(), ...entry, required: entry.required ?? true })) ?? [],
    });
    const publishing = useForm({});
    const [editPublished, setEditPublished] = useState(false);
    const readOnly = Boolean(plan?.published_at) && !editPublished;

    function save(event) {
        event.preventDefault();
        if (plan) form.patch(path + '/' + plan.id);
        else form.post(path);
    }
    function update(index, patch) {
        form.setData('criteria', form.data.criteria.map((entry, i) => i === index ? { ...entry, ...patch } : entry));
    }

    return (
        <div className={card}>
            <form onSubmit={save} className="space-y-4">
                <h2 className="text-lg font-semibold">
                    {plan?.published_at ? (editPublished ? '修订方案草稿' : '已发布方案 · V' + plan.version)
                        : plan ? '编辑草稿 · V' + plan.version : '新建草稿'}
                </h2>
                <label className="block">
                    方案名称
                    <input className={control} required maxLength={150} readOnly={readOnly} value={form.data.name}
                        onChange={(event) => form.setData('name', event.target.value)} />
                </label>
                <label className="block">
                    说明
                    <textarea className={control} maxLength={2000} readOnly={readOnly} value={form.data.description}
                        onChange={(event) => form.setData('description', event.target.value)} />
                </label>
                {form.data.criteria.map((entry, index) => (
                    <fieldset className="border-t border-om-line py-3 space-y-2" key={index} disabled={readOnly}>
                        <legend className="font-semibold">检项 {index + 1}</legend>
                        <div className="grid gap-2 sm:grid-cols-[2fr_1fr_auto] sm:items-end">
                            <label>
                                检项名称
                                <input required maxLength={150} className={control} value={entry.name}
                                    onChange={(event) => update(index, { name: event.target.value })} />
                            </label>
                            <label>
                                检项类型
                                <select className={control} value={entry.type} onChange={(event) => update(index, {
                                    type: event.target.value, unit: '', spec_min: '', spec_max: '',
                                })}>
                                    {Object.entries(types).map(([value, title]) => <option key={value} value={value}>{title}</option>)}
                                </select>
                            </label>
                            <label className="inline-flex gap-2 items-center py-2">
                                <input type="checkbox" checked={entry.required}
                                    onChange={(event) => update(index, { required: event.target.checked })} />必检
                            </label>
                        </div>
                        {entry.type === 'measurement' && (
                            <div className="grid gap-2 sm:grid-cols-3">
                                <label>单位<input className={control} maxLength={30} value={entry.unit ?? ''} onChange={(event) => update(index, { unit: event.target.value })} /></label>
                                <label>下限<input className={control} type="number" step="any" value={entry.spec_min ?? ''} onChange={(event) => update(index, { spec_min: event.target.value })} /></label>
                                <label>上限<input className={control} type="number" step="any" value={entry.spec_max ?? ''} onChange={(event) => update(index, { spec_max: event.target.value })} /></label>
                            </div>
                        )}
                        {!readOnly && <Button type="button" variant="secondary" onClick={() => form.setData('criteria', form.data.criteria.filter((_, i) => i !== index))}>移除此检项</Button>}
                    </fieldset>
                ))}
                {!readOnly && (
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="secondary" onClick={() => form.setData('criteria', [...form.data.criteria, emptyCriterion()])}>添加检项</Button>
                        <Button type="submit" loading={form.processing}>保存草稿</Button>
                    </div>
                )}
                {Object.values(form.errors).map((message) => <p key={message} role="alert" className="text-sm text-om-blocked">{message}</p>)}
            </form>
            {readOnly && <Button type="button" variant="secondary" onClick={() => setEditPublished(true)}>建立修订草稿</Button>}
            {plan && !plan.published_at && (
                <>
                    <Button type="button" disabled={form.isDirty} loading={publishing.processing}
                        onClick={() => publishing.post(path + '/' + plan.id + '/publish')}>发布检验方案</Button>
                    {form.isDirty && <p className="text-sm text-om-muted">保存修改后可发布。</p>}
                    {publishing.errors.criteria && <p role="alert" className="text-sm text-om-blocked">{publishing.errors.criteria}</p>}
                </>
            )}
        </div>
    );
}

export default function Plans({ materials, plans, materialId, plan }) {
    return (
        <div className="mx-auto max-w-5xl space-y-4">
            <Head title="来料检验方案" />
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h1 className="text-2xl font-semibold">来料检验方案</h1>
                <Link href="/operator/inspections" className="text-om-accent">返回来料检验</Link>
            </div>
            <div className={card}>
                <label className="block">
                    物料
                    <select className={control} value={String(materialId ?? '')}
                        onChange={(event) => router.get(path, { material_id: event.target.value })}>
                        <option value="">请选择物料</option>
                        {materials.map((material) => <option key={material.id} value={material.id}>{material.code} · {material.name}</option>)}
                    </select>
                </label>
                {materialId && (
                    <nav className="flex flex-wrap gap-3" aria-label="该物料的检验方案">
                        {plans.map((entry) => (
                            <Link className="text-om-accent" key={entry.id} href={path} data={{ plan_id: entry.id }}
                                aria-current={entry.id === plan?.id ? 'page' : undefined}>
                                {entry.name} · V{entry.version} · {entry.is_active ? '生效' : entry.published_at ? '历史版本' : '草稿'}
                            </Link>
                        ))}
                        {plan && <Link href={path} data={{ material_id: materialId }} className="text-om-accent">新建方案</Link>}
                    </nav>
                )}
            </div>
            {materialId && <PlanEditor key={plan ? plan.id + ':' + Boolean(plan.published_at) : 'new-' + materialId} plan={plan} materialId={materialId} />}
        </div>
    );
}

Plans.layout = (page) => <OperatorLayout>{page}</OperatorLayout>;
