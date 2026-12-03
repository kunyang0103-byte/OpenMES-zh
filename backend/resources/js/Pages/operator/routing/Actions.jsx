import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import RoutingShell, { Field, Select, actionsUrl, field, panel, routingLayout } from './RoutingShell';

function ActionForm({ action, executors, close }) {
    const form = useForm({
        code: action?.code ?? '', name: action?.name ?? '',
        kind: action?.kind ?? '', description: action?.description ?? '', parameters: action?.parameters ?? {},
    });
    const executor = executors[form.data.kind];

    function submit(event) {
        event.preventDefault();
        form.post(actionsUrl + (action ? '/' + action.segment_id : ''), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                close?.();
            },
        });
    }

    return (
        <form onSubmit={submit} className={panel}>
            <h2 className="font-semibold">{action ? '新增版本 · ' + action.code : '新建标准动作'}</h2>
            <div className="grid gap-3 md:grid-cols-3">
                <Field label="动作编码">
                    <input className={field} required readOnly={!!action} maxLength={60} value={form.data.code}
                        onChange={(event) => form.setData('code', event.target.value)} />
                </Field>
                <Field label="动作名称">
                    <input className={field} required maxLength={120} value={form.data.name}
                        onChange={(event) => form.setData('name', event.target.value)} />
                </Field>
                <Select label="动作执行器" required value={form.data.kind}
                    options={Object.entries(executors).map(([key, entry]) => ({ value: key, label: entry.label }))}
                    onChange={(kind) => form.setData({ ...form.data, kind, parameters: {} })} />
            </div>
            {Object.entries(executor?.parameters ?? {}).map(([key, label]) => (
                <Field key={key} label={label + '默认值'}>
                    <textarea className={field} value={form.data.parameters[key] ?? ''}
                        onChange={(event) => form.setData('parameters', { ...form.data.parameters, [key]: event.target.value })} />
                </Field>
            ))}
            <Field label="动作说明">
                <textarea className={field} maxLength={1000} value={form.data.description}
                    onChange={(event) => form.setData('description', event.target.value)} />
            </Field>
            <div className="flex gap-3">
                <Button type="submit" loading={form.processing}>{action ? '保存新版本' : '保存标准动作'}</Button>
                {close && <Button type="button" variant="secondary" onClick={close}>取消</Button>}
            </div>
        </form>
    );
}

export default function Actions() {
    const { actions, executors } = usePage().props;
    const [editing, setEditing] = useState(null);
    const latest = Array.from(new Set(actions.map((row) => row.segment_id)))
        .map((id) => actions.find((row) => row.segment_id === id));

    return (
        <RoutingShell title="标准动作库">
            {!editing && <ActionForm executors={executors} />}
            {editing && <ActionForm key={editing.id} action={editing} executors={executors} close={() => setEditing(null)} />}
            {latest.length > 0 && (
                <section className="grid gap-3 md:grid-cols-2" aria-label="版本清单">
                    {latest.map((action) => (
                        <article key={action.segment_id} className={panel}>
                            <header className="flex flex-wrap items-baseline justify-between gap-2">
                                <h2 className="font-semibold">{action.name}</h2><span className="font-mono text-sm">{action.code}</span>
                            </header>
                            <p>{executors[action.kind].label} · 版本 {action.version}</p>
                            {action.description && <p>{action.description}</p>}
                            <Button type="button" variant="secondary" onClick={() => setEditing(action)}>新增动作版本</Button>
                            {action.version > 1 && (
                                <details>
                                    <summary>历史版本</summary>
                                    <ul className="mt-2 text-sm">
                                        {actions.filter((row) => row.segment_id === action.segment_id && row.id !== action.id).map((row) => (
                                            <li key={row.id}>版本 {row.version} · {row.name} · {executors[row.kind].label}</li>
                                        ))}
                                    </ul>
                                </details>
                            )}
                        </article>
                    ))}
                </section>
            )}
        </RoutingShell>
    );
}

Actions.layout = routingLayout;
