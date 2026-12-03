import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import { input, panel, url } from './ActionForm';
import TestReportConfig from '../../production/testing/TestReportConfig';

export default function RecipeEditor({ revisions, area }) {
    const [id, setId] = useState('');
    const revision = revisions.find((v) => String(v.id) === id);
    return (
        <section className={panel}>
            <h3 className="font-semibold">工艺与质量规则</h3>
            <label>
                产品版本
                <select aria-label="产品版本" className={input} value={id} onChange={(e) => setId(e.target.value)}>
                    <option value="">请选择</option>
                    {revisions.map((r) => (
                        <option value={r.id} key={r.id}>
                            {r.label}
                        </option>
                    ))}
                </select>
            </label>
            {revision && <RecipeForm key={revision.id} revision={revision} area={area} />}
        </section>
    );
}

function RecipeForm({ revision, area }) {
    const form = useForm({
        rules: revision.steps.map((s) => ({
            number: s.number,
            timed: false,
            critical: false,
            test: false,
            ipqc_every: 0,
            checks: [],
            ...revision.rules.find((r) => Number(r.number) === Number(s.number)),
        })),
        fqc: revision.fqc.join('\n'),
    });
    const set = (key, n, value) =>
        form.setData(
            'rules',
            form.data.rules.map((r, i) => (i === n
                ? { ...r, ...(key === 'test' && value ? { test_report: r.test_report ?? { mode: 'device', min_reports: 1, measurements: [] } } : {}), [key]: value }
                : r)),
        );
    const lines = (v) =>
        v
            .split('\n')
            .map((x) => x.trim())
            .filter(Boolean);
    return (
        <form
            className="space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({
                    ...d,
                    area,
                    revision_id: revision.id,
                    fqc: lines(d.fqc),
                    rules: d.rules.map((r) => ({
                        ...r,
                        test_report: r.test ? (r.test_report ?? null) : null,
                        checks: (r.checks ?? []).filter(Boolean),
                    })),
                }));
                form.post(url + '/configure', { preserveScroll: true });
            }}
        >
            {revision.steps.map((s, i) => (
                <fieldset key={s.number} className="rounded border border-om-line p-3 space-y-2">
                    <legend>
                        {s.number}. {s.name} · {s.station}
                    </legend>
                    {[
                        ['timed', '单独记开工'],
                        ['critical', '关键岗位资质'],
                        ['test', '必须有设备或授权补录结果'],
                    ].map(([k, label]) => (
                        <label key={k} className="mr-4 inline-flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={form.data.rules[i][k]}
                                onChange={(e) => set(k, i, e.target.checked)}
                            />
                            {label}
                        </label>
                    ))}
                    {form.data.rules[i].test && (
                        <TestReportConfig
                            value={form.data.rules[i].test_report}
                            onChange={(value) => set('test_report', i, value)}
                        />
                    )}
                    <label className="block">
                        每隔几台必做 IPQC（0 为普通巡检）
                        <input
                            type="number"
                            min="0"
                            className={input}
                            value={form.data.rules[i].ipqc_every}
                            onChange={(e) => set('ipqc_every', i, Number(e.target.value))}
                        />
                    </label>
                    <label className="block">
                        工序必检项（每行一项）
                        <textarea
                            className={input}
                            value={form.data.rules[i].checks.join('\n')}
                            onChange={(e) => set('checks', i, e.target.value.split('\n'))}
                        />
                    </label>
                </fieldset>
            ))}
            <label className="block">
                FQC 项目（每行一项）
                <textarea
                    required
                    className={input}
                    value={form.data.fqc}
                    onChange={(e) => form.setData('fqc', e.target.value)}
                />
            </label>
            <Button type="submit" loading={form.processing}>
                提交工艺规则
            </Button>
        </form>
    );
}
