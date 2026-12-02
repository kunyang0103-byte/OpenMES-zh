import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';

export default function SamplingRules({ options }) {
    const form = useForm({
        plan_id: '',
        revision: '',
        sip_ref: '',
        aql: '',
        photo: false,
        bands: [{ min: 1, max: '', size: '', accept: '', reject: '' }],
    });
    function cell(i, key, value) {
        form.setData(
            'bands',
            form.data.bands.map((band, n) => (n === i ? { ...band, [key]: value } : band)),
        );
    }
    return (
        <form
            className="rounded-om border border-om-line bg-om-card p-4 space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/operator/execution/sampling-rule', { preserveScroll: true });
            }}
        >
            <h3 className="font-semibold">发布来料 SIP 抽样规则</h3>
            <label className="block">
                物料检验方案
                <select
                    aria-label="物料检验方案"
                    className="form-input w-full"
                    required
                    value={form.data.plan_id}
                    onChange={(e) => form.setData('plan_id', e.target.value)}
                >
                    <option value="">请选择</option>
                    {options.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.material?.code} · {p.name} v{p.version}
                        </option>
                    ))}
                </select>
            </label>
            {[
                ['revision', '适用物料版本'],
                ['sip_ref', 'SIP 文件及版本'],
                ['aql', 'AQL 标识'],
            ].map(([k, l]) => (
                <label className="block" key={k}>
                    {l}
                    <input
                        className="form-input w-full"
                        required={k !== 'revision'}
                        value={form.data[k]}
                        onChange={(e) => form.setData(k, e.target.value)}
                    />
                </label>
            ))}
            {form.data.bands.map((band, i) => (
                <fieldset className="grid grid-cols-3 gap-2" key={i}>
                    <legend>抽样档位 {i + 1}</legend>
                    {[
                        ['min', '最小批量'],
                        ['max', '最大批量'],
                        ['size', '样本数'],
                        ['accept', '接收数 Ac'],
                        ['reject', '拒收数 Re'],
                    ].map(([k, l]) => (
                        <label className="text-sm" key={k}>
                            {l}
                            <input
                                required
                                className="form-input w-full"
                                type="number"
                                min="0"
                                value={band[k]}
                                onChange={(e) => cell(i, k, e.target.value)}
                            />
                        </label>
                    ))}
                    {i > 0 && (
                        <button
                            type="button"
                            onClick={() =>
                                form.setData(
                                    'bands',
                                    form.data.bands.filter((_, n) => n !== i),
                                )
                            }
                        >
                            删除档位
                        </button>
                    )}
                </fieldset>
            ))}
            <label className="block">
                <input
                    type="checkbox"
                    checked={form.data.photo}
                    onChange={(e) => form.setData('photo', e.target.checked)}
                />{' '}
                要求上传检验照片
            </label>
            <div className="flex gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={() =>
                        form.setData('bands', [
                            ...form.data.bands,
                            { min: Number(form.data.bands.at(-1).max) + 1, max: '', size: '', accept: '', reject: '' },
                        ])
                    }
                >
                    增加档位
                </Button>
                <Button type="submit" loading={form.processing}>
                    发布抽样规则
                </Button>
            </div>
        </form>
    );
}
