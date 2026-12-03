import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import TestReportConfig from '../../production/testing/TestReportConfig';
import { Field, Select, field, options, panel, uniqueId } from './RoutingShell';

const nullableNumber = (value) => value === '' || value == null ? null : Number(value);
const replace = (items, index, item) => items.map((value, i) => i === index ? item : value);

function move(items, index, delta) {
    const result = [...items];
    [result[index], result[index + delta]] = [result[index + delta], result[index]];
    return result;
}

function OrderButtons({ list, index, update, type }) {
    return (
        <div className="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" disabled={index === 0} onClick={() => update(move(list, index, -1))}>上移{type}</Button>
            <Button type="button" variant="secondary" disabled={index === list.length - 1} onClick={() => update(move(list, index, 1))}>下移{type}</Button>
            <Button type="button" variant="secondary" onClick={() => update(list.filter((_, i) => i !== index))}>移除{type}</Button>
        </div>
    );
}

function Dependencies({ label, entries, value, onChange }) {
    if (entries.length === 0 && !value?.length) return null;
    return (
        <Field label={label}>
            <select className={field} size={Math.min(4, Math.max(2, entries.length))} multiple value={value ?? []}
                onChange={(event) => onChange(Array.from(event.target.selectedOptions, (option) => option.value))}>
                {entries.map((entry) => <option key={entry.id} value={entry.id}>{entry.label}</option>)}
            </select>
        </Field>
    );
}

function TaskFields({ task, stockAllowed, stations, capabilities, prefix, onChange }) {
    const stock = !!task.item_code;
    const update = (key, value) => onChange({ ...task, [key]: value });
    return (
        <fieldset className="grid gap-3 rounded border border-om-line p-3 md:grid-cols-2">
            <legend>{prefix}</legend>
            <Field label={prefix + '作业名称'}>
                <input className={field} value={task.label ?? ''} onChange={(event) => update('label', event.target.value)} />
            </Field>
            <Field label={prefix + '责任岗位'}>
                <input className={field} value={task.responsible ?? ''} onChange={(event) => update('responsible', event.target.value)} />
            </Field>
            <Select label={prefix + '工位'} options={stations} value={task.station}
                onChange={(value) => update('station', nullableNumber(value))} />
            {!stock && <Select label={prefix + '工位能力'} options={capabilities} value={task.capability_id}
                onChange={(value) => update('capability_id', nullableNumber(value))} />}
            {stockAllowed && (
                <Field label="预装半成品编码">
                    <input className={field} value={task.item_code ?? ''} onChange={(event) => update('item_code', event.target.value)} />
                </Field>
            )}
            {stock && (
                <>
                    <Field label="半成品版本">
                        <input className={field} value={task.revision ?? ''} onChange={(event) => update('revision', event.target.value)} />
                    </Field>
                    <Field label="单台预装件数量">
                        <input className={field} type="number" min="1" max="20" value={task.quantity ?? ''}
                            onChange={(event) => update('quantity', nullableNumber(event.target.value))} />
                    </Field>
                    <Select label="预装件 BOM 模式" value={task.bom_mode ?? 'module'}
                        options={[{ value: 'module', label: '主工序使用整件' }, { value: 'expanded', label: '主工序展开子件' }]}
                        onChange={(value) => update('bom_mode', value)} />
                    <Field label="预装件须质量放行">
                        <input type="checkbox" checked={task.requires_quality ?? false}
                            onChange={(event) => update('requires_quality', event.target.checked)} />
                    </Field>
                </>
            )}
        </fieldset>
    );
}

function RouteAction({ action, index, list, setList, versions, actionChoices, earlier, executors, stations, allStations, capabilities }) {
    const standard = versions.find((version) => version.id === action.action_version_id);
    const executor = standard ? executors[standard.kind] : null;
    const update = (data) => setList(replace(list, index, { ...action, ...data }));
    const signers = action.dual_sign ?? [];
    const feeders = action.parallel_preassembly ?? [];

    return (
        <fieldset className="space-y-3 rounded border border-om-line p-3">
            <legend className="px-1 font-medium">动作 {index + 1}{executor && ' · ' + executor.label}</legend>
            <Select label={'动作版本 ' + (index + 1)} value={action.action_version_id} options={actionChoices}
                onChange={(value) => {
                    const version = versions.find((candidate) => candidate.id === nullableNumber(value));
                    update({
                        action_version_id: nullableNumber(value), parameters: {},
                        ...(version && !executors[version.kind]?.trace ? { parallel_preassembly: [], dual_sign: [] } : {}),
                        ...(version?.kind !== 'device_test' ? { test_report: null } : {}),
                    });
                }} />
            {Object.entries(executor?.parameters ?? {}).map(([key, label]) => (
                <Field key={key} label={label}>
                    <textarea className={field} placeholder={standard.parameters[key] ?? ''} value={action.parameters?.[key] ?? ''}
                        onChange={(event) => update({ parameters: { ...(action.parameters ?? {}), [key]: event.target.value } })} />
                </Field>
            ))}
            {standard?.kind === 'device_test' && (
                <TestReportConfig value={action.test_report ?? null} onChange={(value) => update({ test_report: value })} />
            )}
            <Dependencies label="前置动作" value={action.depends_on} entries={earlier}
                onChange={(value) => update({ depends_on: value })} />
            {executor?.trace && (
                <details className="space-y-3">
                    <summary>并行预装与双签</summary>
                    <Field label="并行预装">
                        <input type="checkbox" checked={feeders.length > 0}
                            onChange={(event) => update({ parallel_preassembly: event.target.checked ? [{}] : [] })} />
                    </Field>
                    {feeders.length > 0 && <TaskFields task={feeders[0]} stockAllowed prefix="预装" stations={allStations} capabilities={capabilities}
                        onChange={(task) => update({ parallel_preassembly: [task] })} />}
                    <Field label="双签">
                        <input type="checkbox" checked={signers.length > 0}
                            onChange={(event) => update({ dual_sign: event.target.checked ? [{}, {}] : [] })} />
                    </Field>
                    {signers.map((task, i) => (
                        <TaskFields key={i} task={task} prefix={'签认岗位 ' + (i + 1)} stations={stations} capabilities={capabilities}
                            onChange={(value) => update({ dual_sign: replace(signers, i, value) })} />
                    ))}
                </details>
            )}
            <OrderButtons list={list} index={index} update={setList} type="动作" />
        </fieldset>
    );
}

function Operation({ step, index, steps, setSteps, props, actionChoices, stationChoices, capabilities, url }) {
    const [templateName, setTemplateName] = useState('');
    const update = (delta) => setSteps(replace(steps, index, { ...step, ...delta }));
    const list = step.actions ?? [];
    const previousActions = steps.slice(0, index).flatMap((row) => row.actions ?? []);
    const display = (action) => props.actions.find((version) => version.id === action.action_version_id)?.name ?? '尚未选版本';

    return (
        <section className={panel}>
            <h2 className="font-semibold">工序 {index + 1}{step.name && ' · ' + step.name}</h2>
            <div className="grid gap-3 md:grid-cols-3">
                <Field label={'工序编号 ' + (index + 1)}>
                    <input className={field} type="number" min="1" max="9999" value={step.number ?? ''}
                        onChange={(event) => update({ number: nullableNumber(event.target.value) })} />
                </Field>
                <Field label={'工序名称 ' + (index + 1)}>
                    <input className={field} value={step.name ?? ''} maxLength={120} onChange={(event) => update({ name: event.target.value })} />
                </Field>
                <Field label="责任岗位">
                    <input className={field} value={step.responsible ?? ''} maxLength={100}
                        onChange={(event) => update({ responsible: event.target.value })} />
                </Field>
                <Select label="执行工位" value={step.station_id} options={stationChoices.selected}
                    onChange={(value) => update({ station_id: nullableNumber(value) })} />
                <Select label="工位能力" value={step.capability_id} options={capabilities}
                    onChange={(value) => update({ capability_id: nullableNumber(value) })} />
                <Select label="工序类别" value={step.class ?? 'general'}
                    options={Object.entries({ general: '一般', important: '重要', key: '关键', special: '特殊' }).map(([value, label]) => ({ value, label }))}
                    onChange={(value) => update({ class: value })} />
                <Field label="IPQC 间隔台数">
                    <input className={field} type="number" min="0" value={step.ipqc_every ?? 0}
                        onChange={(event) => update({ ipqc_every: nullableNumber(event.target.value) })} />
                </Field>
                <Dependencies label="前置工序" entries={steps.slice(0, index).map((entry) => ({ id: entry.id, label: entry.name ?? entry.number }))}
                    value={step.depends_on} onChange={(value) => update({ depends_on: value })} />
            </div>
            {list.map((action, i) => (
                <RouteAction key={action.id} action={action} index={i} list={list}
                    setList={(actions) => update({ actions })} versions={props.actions} actionChoices={actionChoices}
                    earlier={[...previousActions, ...list.slice(0, i)].map((entry) => ({ id: entry.id, label: display(entry) }))}
                    executors={props.executors} stations={stationChoices.selected} allStations={stationChoices.all} capabilities={capabilities} />
            ))}
            <Select label="添加动作版本" options={actionChoices} value="" onChange={(value) => {
                if (value) update({ actions: [...list, { id: uniqueId('action'), action_version_id: Number(value), parameters: {}, depends_on: [] }] });
            }} />
            <OrderButtons list={steps} index={index} update={setSteps} type="工序" />
            {list.length > 0 && (
                <details>
                    <summary>工序模板</summary>
                    <div className="mt-2 flex flex-wrap items-end gap-2">
                        <Field label="工序模板名称">
                            <input className={field} value={templateName} onChange={(event) => setTemplateName(event.target.value)} />
                        </Field>
                        <Button type="button" variant="secondary" disabled={!templateName.trim()} onClick={() => {
                            router.post(url + '/operation-templates', { name: templateName, step }, {
                                preserveScroll: true, preserveState: true, onSuccess: () => setTemplateName(''),
                            });
                        }}>保存为工序模板</Button>
                    </div>
                </details>
            )}
        </section>
    );
}

function Materials({ design, update, props }) {
    const stepOptions = options(design.steps ?? [], (step) => step.number + ' · ' + (step.name || '未命名工序'));
    const list = design.bom ?? [];
    const patch = (index, key, value) => update('bom', replace(list, index, { ...list[index], [key]: value }));
    return (
        <section className={panel} aria-label="工序 BOM">
            <h2 className="font-semibold">工序 BOM</h2>
            {design.source === 'erp' ? (
                <>
                    <p>{props.erpRef ? 'ERP BOM ' + props.erpRef : '尚未导入该产品版本的已发布 ERP BOM。'}</p>
                    {props.erpRows.map((row) => {
                        const assignment = list.find((entry) => entry.key === row.key);
                        return (
                            <div key={row.key} className="grid items-center gap-2 md:grid-cols-2">
                                <span>{row.code} · {row.revision ?? '无版本'} · 每台 {row.qty}</span>
                                <Select label={'安装工序 · ' + row.code + '（来源工序 ' + row.step + '）'} options={stepOptions}
                                    value={assignment?.step_id} onChange={(value) => update('bom', [
                                        ...list.filter((entry) => entry.key !== row.key), { key: row.key, step_id: value || null },
                                    ])} />
                            </div>
                        );
                    })}
                </>
            ) : (
                <>
                    <Field label="试制 BOM 版本标识（可选）">
                        <input className={field} value={design.trial_ref ?? ''} onChange={(event) => update('trial_ref', event.target.value)} />
                    </Field>
                    {list.map((row, index) => (
                        <fieldset key={row.key} className="grid gap-3 rounded border border-om-line p-3 md:grid-cols-4">
                            <legend>试制物料 {index + 1}</legend>
                            <Select label="物料" value={row.id} options={options(props.materials, (item) => item.code + ' · ' + item.name)}
                                onChange={(value) => patch(index, 'id', nullableNumber(value))} />
                            <Field label="物料版本">
                                <input className={field} value={row.revision ?? ''} onChange={(event) => patch(index, 'revision', event.target.value)} />
                            </Field>
                            <Field label="每台数量">
                                <input className={field} type="number" min="0.001" step="0.001" value={row.qty ?? ''}
                                    onChange={(event) => patch(index, 'qty', event.target.value)} />
                            </Field>
                            <Select label="安装工序" value={row.step_id} options={stepOptions}
                                onChange={(value) => patch(index, 'step_id', value || null)} />
                            <Button type="button" variant="secondary" onClick={() => update('bom', list.filter((_, i) => i !== index))}>移除物料</Button>
                        </fieldset>
                    ))}
                    <Button type="button" variant="secondary" onClick={() => update('bom', [...list, { key: uniqueId('bom') }])}>添加试制物料</Button>
                </>
            )}
        </section>
    );
}

function fromTemplate(step, number) {
    const ids = Object.fromEntries((step.actions ?? []).map((entry) => [entry.id, uniqueId('action')]));
    return {
        ...step, id: uniqueId('step'), number, station_id: null, depends_on: [],
        actions: (step.actions ?? []).map((entry) => ({
            ...entry, id: ids[entry.id],
            depends_on: (entry.depends_on ?? []).map((id) => ids[id]).filter(Boolean),
        })),
    };
}

export default function RouteEditor({ props, url, draft, onDirty }) {
    const form = useForm({ token: draft.token, design: draft.design });
    const design = form.data.design;
    const steps = design.steps ?? [];
    const update = (key, value) => {
        onDirty(true);
        form.setData('design', { ...design, [key]: value });
    };
    const replaceSteps = (rows) => {
        // Numbers are order slot identifiers and remain stable when possible.
        const slots = steps.map((row) => row.number);
        const changedOrder = rows.length === steps.length && rows.some((row, index) => row.id !== steps[index].id);
        update('steps', changedOrder ? rows.map((row, i) => ({ ...row, number: slots[i] })) : rows);
    };
    const actionChoices = options(props.actions, (action) => action.code + ' · V' + action.version + ' · ' + action.name);
    const stations = options(props.stations, (row) => row.code + ' · ' + row.name);
    const available = new Set(props.stations.filter((row) => !design.line_id || row.line_id === design.line_id).map((row) => row.id));
    const stationChoices = { all: stations, selected: stations.filter((option) => available.has(option.value)) };
    const capabilityChoices = options(props.capabilities);
    const nextNumber = Math.max(0, ...steps.map((row) => row.number ?? 0)) + 1;

    return (
        <form className="space-y-4" onSubmit={(event) => {
            event.preventDefault();
            form.put(url + '/draft', { preserveScroll: true, onSuccess: () => onDirty(false) });
        }}>
            <section className={panel}>
                <div className="grid gap-3 md:grid-cols-3">
                    <Field label="路线名称">
                        <input className={field} value={design.title ?? ''} maxLength={120} onChange={(event) => update('title', event.target.value)} />
                    </Field>
                    <Select label="生产线" value={design.line_id} options={options(props.lines)}
                        onChange={(value) => update('line_id', nullableNumber(value))} />
                    <Select label="BOM 来源" value={design.source}
                        options={props.erpRef ? [{ value: 'erp', label: 'ERP 已发布 BOM' }] : [{ value: 'trial', label: '独立试制 BOM' }, { value: 'erp', label: 'ERP 已发布 BOM' }]}
                        onChange={(value) => {
                            if (!value || value === design.source) return;
                            onDirty(true);
                            form.setData('design', { ...design, source: value, bom: [] });
                        }} />
                </div>
                <Field label="版面备注">
                    <textarea className={field} value={design.notes ?? ''} onChange={(event) => update('notes', event.target.value)} />
                </Field>
            </section>
            {steps.map((step, index) => (
                <Operation key={step.id} step={step} index={index} steps={steps} setSteps={replaceSteps} props={props}
                    actionChoices={actionChoices} stationChoices={stationChoices} capabilities={capabilityChoices} url={url} />
            ))}
            <div className="grid items-end gap-3 md:grid-cols-[auto_1fr]">
                <Button type="button" variant="secondary" onClick={() => update('steps', [...steps, {
                    id: uniqueId('step'), number: nextNumber, name: '', responsible: '', class: 'general', actions: [], depends_on: [],
                }])}>添加工序</Button>
                {props.operationTemplates.length > 0 && (
                    <Select label="引用工序模板" value="" options={options(props.operationTemplates)} onChange={(value) => {
                        const template = props.operationTemplates.find((item) => item.id === Number(value));
                        if (template) update('steps', [...steps, fromTemplate(template.step, nextNumber)]);
                    }} />
                )}
            </div>
            <Materials design={design} update={update} props={props} />
            <section className={panel}>
                <Field label="成品检验项目（每行一项）">
                    <textarea className={field} rows="4" defaultValue={(design.fqc ?? []).join('\n')}
                        onChange={(event) => update('fqc', event.target.value.split('\n').map((value) => value.trim()).filter(Boolean))} />
                </Field>
                {design.source === 'trial' && <p className="text-sm text-om-muted">基础试制可留空，包含包装入库时须填写。</p>}
            </section>
            <Button type="submit" loading={form.processing}>保存草稿</Button>
        </form>
    );
}
