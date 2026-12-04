import { Link, router, useRemember } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Button, Icon } from '@openmes/ui';
import TestReportConfig from '../../production/testing/TestReportConfig';
import { Field, Select, actionsUrl, field, options, uniqueId } from './RoutingShell';
import RouteCanvas, { layoutRoute, nodeHeight, nodeWidth, RoutePalette, RouteTool } from './RouteCanvas';
import { EdgeProperties, PreviewPanel, RouteOptions, StepLinks } from './RoutePanels';
import QualityDispositionProperty from './QualityDispositionProperty';
import { ancestorIds, connectionProblem, edgeKey, relations, routeGraph, simulateRoute, stepProblems } from './routeGraph';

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

const actionDragType = 'application/openmes-action';

function RouteActionOrder({ list, display, update }) {
    if (list.length < 2) return null;
    return (
        <div className="route-detail-block">
            <h4 className="font-semibold text-sm">动作顺序</h4>
            <ol className="space-y-1" aria-label="动作顺序">
                {list.map((action, index) => (
                    <li key={action.id} onDragOver={(event) => {
                        if (!event.dataTransfer.types.includes(actionDragType)) return;
                        event.preventDefault();
                        event.dataTransfer.dropEffect = 'move';
                    }} onDrop={(event) => {
                        if (!event.dataTransfer.types.includes(actionDragType)) return;
                        event.preventDefault();
                        const from = list.findIndex((entry) => entry.id === event.dataTransfer.getData(actionDragType));
                        if (from < 0 || from === index) return;
                        const next = list.filter((entry) => entry.id !== list[from].id);
                        next.splice(index, 0, list[from]);
                        update(next);
                    }}>
                        <button type="button" className="route-action-grip" draggable data-testid={'route-action-order-' + action.id}
                            title="拖动调整顺序，点击查看动作属性" onClick={() => document.getElementById('route-action-' + action.id)?.scrollIntoView({ block: 'nearest' })}
                            onDragStart={(event) => {
                                event.dataTransfer.setData(actionDragType, action.id);
                                event.dataTransfer.effectAllowed = 'move';
                            }}><Icon name="grip-vertical" size={16} /><span>{index + 1}. {display(action)}</span></button>
                    </li>
                ))}
            </ol>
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
        <fieldset className="route-detail-block" id={'route-action-' + action.id}>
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

function Operation({ step, index, steps, graph, setStep, props, actionChoices, stationChoices, capabilities, url, problems, connections, focusWorkstations }) {
    const [templateName, setTemplateName] = useState('');
    const update = (delta) => setStep({ ...step, ...delta });
    const list = step.actions ?? [];
    const { incoming } = relations(steps, graph.edges);
    const predecessors = ancestorIds(step.id, incoming);
    const previousActions = steps.filter((row) => predecessors.has(row.id) && row.id !== step.id).flatMap((row) => row.actions ?? []);
    const display = (action) => props.actions.find((version) => version.id === action.action_version_id)?.name ?? '尚未选版本';
    const linkedSteps = steps.map((entry) => ({ ...entry, depends_on: incoming.get(entry.id) }));
    const eligibleStations = step.capability_id ? stationChoices.selected.filter(({ value }) =>
        stationChoices.capabilities.get(value)?.includes(step.capability_id)) : stationChoices.selected;
    const invalidStation = step.station_id && !eligibleStations.some(({ value }) => value === step.station_id);
    const stationOptions = invalidStation ? [...eligibleStations, { value: step.station_id,
        label: `${stationChoices.all.find(({ value }) => value === step.station_id)?.label ?? step.station_id}（当前不可用）` }] : eligibleStations;
    const stationFields = <>
        <Select label="执行工位" value={step.station_id} options={stationOptions} disabled={!stationOptions.length}
            empty={step.capability_id ? '按工位能力匹配' : '请选择'}
            onChange={(value) => update({ station_id: nullableNumber(value) })} />
        {(capabilities.length > 0 || step.capability_id) && <Select label="工位能力" value={step.capability_id} options={capabilities}
            empty="不限制能力" onChange={(value) => update({ capability_id: nullableNumber(value) })} />}
    </>;

    return (
        <section className="route-properties space-y-4">
            <header><h3>{step.name || '未命名工序'}</h3><p>工序 {step.number ?? '—'} · {list.length} 个动作</p></header>
            {focusWorkstations && (
                <fieldset data-workstation-assignment className="grid gap-3 rounded-om-sm border border-om-line p-3 sm:grid-cols-2">
                    <legend className="px-1 text-sm font-semibold">工位分配</legend>
                    {stationFields}
                </fieldset>
            )}
            {problems.length > 0 && <ul className="route-issues" aria-label="工序检查问题">{problems.map((problem) => <li key={problem}>{problem}</li>)}</ul>}
            <div className="grid gap-3 sm:grid-cols-2">
                <Field label="工序编号">
                    <input className={field} type="number" min="1" max="9999" value={step.number ?? ''}
                        onChange={(event) => update({ number: nullableNumber(event.target.value) })} />
                </Field>
                <Field label="工序名称">
                    <input className={field} data-operation-name value={step.name ?? ''} maxLength={120} onChange={(event) => update({ name: event.target.value })} />
                </Field>
                <Field label="责任岗位">
                    <input className={field} value={step.responsible ?? ''} maxLength={100}
                        onChange={(event) => update({ responsible: event.target.value })} />
                </Field>
                {(props.crafts ?? []).length > 0 && <Select label="作业工种" empty="不限工种" value={step.craft_id} options={options(props.crafts)}
                    onChange={(value) => update({ craft_id: nullableNumber(value) })} />}
                {!focusWorkstations && stationFields}
                <Select label="工序类别" value={step.class ?? 'general'}
                    options={Object.entries({ general: '一般', important: '重要', key: '关键', special: '特殊' }).map(([value, label]) => ({ value, label }))}
                    onChange={(value) => update({ class: value })} />
                <Field label="IPQC 间隔台数">
                    <input className={field} type="number" min="0" value={step.ipqc_every ?? 0}
                        onChange={(event) => update({ ipqc_every: nullableNumber(event.target.value) })} />
                </Field>
            </div>
            {step.craft_id && <p className="text-xs text-om-muted">执行者须同时拥有工位授权和所选工种。</p>}
            {connections}
            <QualityDispositionProperty step={linkedSteps[index]} steps={linkedSteps} actionVersions={props.actions}
                graph conditions={graph.conditions} onChange={(value) => update({ quality_disposition: value })} />
            <RouteActionOrder list={list} display={display} update={(actions) => update({ actions })} />
            {list.map((action, i) => (
                <RouteAction key={action.id} action={action} index={i} list={list}
                    setList={(actions) => update({ actions })} versions={props.actions} actionChoices={actionChoices}
                    earlier={[...previousActions, ...list.slice(0, i)].map((entry) => ({ id: entry.id, label: display(entry) }))}
                    executors={props.executors} stations={stationChoices.selected} allStations={stationChoices.all} capabilities={capabilities} />
            ))}
            {actionChoices.length > 0 ? <Select label="添加动作版本" disabled={list.length >= 24} options={actionChoices} value="" onChange={(value) => {
                if (value) update({ actions: [...list, { id: uniqueId('action'), action_version_id: Number(value), parameters: {}, depends_on: [] }] });
            }} /> : <Link className="text-sm text-om-accent hover:underline" href={actionsUrl}>先在标准动作库建立动作版本</Link>}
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
        <section className="route-properties space-y-3" aria-label="工序 BOM">
            <header><h3>工序 BOM</h3></header>
            {design.source === 'erp' ? (
                <>
                    <p>{props.erpRef ? 'ERP BOM ' + props.erpRef : '尚未导入该产品版本的已发布 ERP BOM。'}</p>
                    {props.erpRows.map((row) => {
                        const assignment = list.find((entry) => entry.key === row.key);
                        return (
                            <div key={row.key} className="route-detail-block">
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
                        <fieldset key={row.key} className="route-detail-block">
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
        ...(step.quality_disposition?.target_step_id ? { quality_disposition: null } : {}),
        actions: (step.actions ?? []).map((entry) => ({
            ...entry, id: ids[entry.id],
            depends_on: (entry.depends_on ?? []).map((id) => ids[id]).filter(Boolean),
        })),
    };
}

function RouteSettings({ design, props, update, commit }) {
    const source = props.erpRef === null ? { value: 'trial', label: '独立试制 BOM' }
        : { value: 'erp', label: 'ERP 已发布 BOM' };
    return (
        <section className="route-properties space-y-3">
            <header><h3>路线属性</h3></header>
            <Field label="路线名称">
                <input className={field} value={design.title ?? ''} maxLength={120} onChange={(event) => update('title', event.target.value)} />
            </Field>
            <Select label="生产线" value={design.line_id} options={options(props.lines)} onChange={(value) => update('line_id', nullableNumber(value))} />
            {design.source === source.value ? <p className="text-sm">BOM 来源 · {source.label}</p>
                : <Button type="button" variant="secondary" onClick={() => commit({ ...design, source: source.value, bom: [] })}>
                    改用{source.label}并重新分配物料
                </Button>}
            <Field label="版面备注">
                <textarea className={field} value={design.notes ?? ''} maxLength={1500} onChange={(event) => update('notes', event.target.value)} />
            </Field>
            <Field label="成品检验项目（每行一项）">
                <textarea className={field} rows="4" value={(design.fqc ?? []).join('\n')}
                    onChange={(event) => update('fqc', event.target.value.split('\n'))} />
            </Field>
            {design.source === 'trial' && <p className="text-sm text-om-muted">包含包装入库的试制路线须填写成品检验项目。</p>}
        </section>
    );
}

const tabs = [['step', '工序'], ['route', '路线'], ['bom', 'BOM'], ['configuration', '产品配置']];
const bound = (value) => Math.max(-99000, Math.min(99000, Math.round(value / 20) * 20));
const snap = ({ x, y }) => ({ x: bound(x), y: bound(y) });
const clamped = ({ x, y }) => ({ x: Math.max(-99000, Math.min(99000, x)), y: Math.max(-99000, Math.min(99000, y)) });
const edgeCenter = (edge, positions) => ({ x: (positions[edge.from].x + positions[edge.to].x) / 2, y: (positions[edge.from].y + positions[edge.to].y) / 2 });
const withInserted = (edges, edge, id) => edges.flatMap((item) => edgeKey(item) === edgeKey(edge)
    ? [{ from: item.from, to: id }, { from: id, to: item.to }]
    : [item]);

export default function RouteEditor({ props, url, draft, serverToken, onDirty, initialTab = 'step', focusSection }) {
    const focusWorkstations = focusSection === 'workstations';
    const [remembered, remember] = useRemember(null, `route-draft:${props.product.id}`);
    const restored = remembered?.token === draft.token ? remembered.design : null;
    const [history, setHistory] = useState(() => ({ past: [], current: restored ?? draft.design, future: [] }));
    const [saved, setSaved] = useState(draft.design);
    const [editToken, setEditToken] = useState(draft.token);
    const [processing, setProcessing] = useState(false);
    const [selection, setSelection] = useState(() => {
        const steps = (restored ?? draft.design).steps ?? [];
        const incomplete = focusWorkstations ? steps.find((step) => !step.station_id && !step.capability_id)
            : focusSection === 'steps' ? steps.find((step) => !step.name?.trim() || !step.responsible?.trim() || !step.actions?.length) : null;
        return { step: (incomplete ?? steps[0])?.id };
    });
    const [tab, setTab] = useState(initialTab);
    const [notice, setNotice] = useState('');
    const [saveError, setSaveError] = useState('');
    const [preview, setPreview] = useState(false);
    const [role, setRole] = useState('');
    const [choices, setChoices] = useState({});
    const [completed, setCompleted] = useState(() => new Set());
    const api = useRef(null);
    const inspector = useRef(null);
    const design = history.current;
    const steps = design.steps ?? [];
    const graph = useMemo(() => routeGraph(design), [design]);
    // Keep the default placement stable while properties are edited.
    const layoutKey = JSON.stringify([steps.map(({ id }) => id), graph.edges]);
    const layout = useMemo(() => layoutRoute(...JSON.parse(layoutKey)), [layoutKey]);
    const positions = { ...layout, ...graph.positions };
    const selectedStep = steps.find((step) => step.id === selection?.step);
    const selectedEdge = graph.edges.find((edge) => edgeKey(edge) === selection?.edge);
    const currentSelection = selectedStep ? { step: selectedStep.id } : selectedEdge ? { edge: edgeKey(selectedEdge) } : null;
    const dirty = design !== saved;
    const conflict = editToken !== serverToken;
    const problems = stepProblems(design, graph, props, saveError ? props.errors ?? {} : {});
    if (!dirty) for (const step of steps) {
        if (step.name) problems[step.id].push(...(props.inspection?.errors ?? []).filter((message) => message.includes(`工序「${step.name}」`)));
    }

    useEffect(() => onDirty(dirty), [dirty, onDirty]);
    useEffect(() => {
        remember(dirty ? { token: editToken, design } : null);
    }, [design, dirty, editToken, remember]);
    useEffect(() => { inspector.current?.scrollTo({ top: 0 }); }, [preview, tab, selectedStep?.id, selection?.edge]);
    useEffect(() => {
        const field = focusWorkstations ? '[data-workstation-assignment] select:not(:disabled)' : '[data-operation-name]';
        if (focusSection) inspector.current?.querySelector(field)?.focus({ preventScroll: true });
    }, [focusSection, focusWorkstations]);

    const focusStep = (id, position) => {
        const point = position ?? positions[id];
        const canvas = api.current;
        if (point && canvas) canvas.setCenter(point.x + nodeWidth / 2, point.y + nodeHeight / 2, { zoom: Math.max(0.85, canvas.getZoom()), duration: 220 });
    };
    const select = (next) => { setSelection(next); setTab('step'); setNotice(''); };
    const commit = (next) => {
        if (processing) return;
        setNotice('');
        setSaveError('');
        setHistory(({ past, current }) => ({ past: [...past.slice(-79), current], current: next, future: [] }));
    };
    const review = (redo) => {
        if (processing || preview) return;
        setNotice('');
        setSaveError('');
        setHistory(({ past, current, future }) => {
            if (redo && future.length) return { past: [...past, current], current: future[0], future: future.slice(1) };
            if (!redo && past.length) return { past: past.slice(0, -1), current: past.at(-1), future: [current, ...future] };
            return { past, current, future };
        });
    };
    const update = (key, value) => commit({ ...design, [key]: value });
    const updateGraph = (patch) => update('graph', { ...graph, positions, ...patch });
    const updateStep = (step) => update('steps', steps.map((entry) => entry.id === step.id ? step : entry)
        .sort((a, b) => (a.number ?? Number.MAX_SAFE_INTEGER) - (b.number ?? Number.MAX_SAFE_INTEGER)));
    const add = (templateId, point, insertOn) => {
        if (steps.length >= 60) return setNotice('一条路线最多包含 60 道工序。');
        const edge = graph.edges.find((item) => edgeKey(item) === insertOn);
        if (edge && graph.edges.length >= 240) return setNotice('一条路线最多包含 240 条连线。');
        const candidate = Math.max(0, ...steps.map((step) => step.number ?? 0)) + 1;
        const occupied = new Set(steps.map((step) => step.number));
        const number = candidate <= 9999 ? candidate : Array.from({ length: 61 }, (_, i) => i + 1).find((slot) => !occupied.has(slot));
        const template = props.operationTemplates.find(({ id }) => id === Number(templateId));
        if (!template && templateId !== 'operation') return;
        const step = template ? fromTemplate(template.step, number) : {
            id: uniqueId('step'), number, name: '', responsible: '', class: 'general', actions: [], depends_on: [],
        };
        const locations = Object.values(positions);
        const laneEnd = Math.max(-nodeWidth - 76, ...locations.map(({ x }) => x));
        const middle = edge && edgeCenter(edge, positions);
        const position = snap(point ?? middle ?? { x: laneEnd + nodeWidth + 90, y: Math.min(40, ...locations.map(({ y }) => y)) });
        commit({ ...design, steps: [...steps, step].sort((a, b) => (a.number ?? 10000) - (b.number ?? 10000)), graph: {
            ...graph, positions: { ...positions, [step.id]: position },
            edges: edge ? withInserted(graph.edges, edge, step.id) : graph.edges,
        } });
        select({ step: step.id });
        if (!point) focusStep(step.id, position);
    };
    const wire = (next, previous) => {
        const problem = connectionProblem(steps, graph.edges, next, previous);
        if (problem) return setNotice(problem);
        if (edgeKey(next) === previous) return;
        const edges = previous ? graph.edges.map((edge) => edgeKey(edge) === previous ? next : edge) : [...graph.edges, next];
        updateGraph({ edges });
        setSelection({ edge: edgeKey(next) });
    };
    const place = (moved, insertOn) => {
        const edge = graph.edges.find((item) => edgeKey(item) === insertOn);
        const entries = Object.entries(moved).map(([id, position]) => [id, clamped(position)]);
        const changed = entries.some(([id, position]) => positions[id]?.x !== position.x || positions[id]?.y !== position.y);
        if (!changed) return;
        updateGraph({
            positions: { ...positions, ...Object.fromEntries(entries) },
            ...(edge && graph.edges.length < 240 ? { edges: withInserted(graph.edges, edge, entries[0][0]) } : {}),
        });
    };
    const removeEdge = (id) => {
        updateGraph({ edges: graph.edges.filter((edge) => edgeKey(edge) !== id) });
        select(null);
    };
    const removeStep = (step) => {
        const id = step.id;
        const actionIds = new Set(step.actions?.map((action) => action.id));
        const { [id]: removed, ...remaining } = positions;
        commit({ ...design,
            steps: steps.filter((entry) => entry.id !== id).map((entry) => ({
                ...entry,
                depends_on: (entry.depends_on ?? []).filter((predecessor) => predecessor !== id),
                actions: (entry.actions ?? []).map((action) => ({ ...action, depends_on: (action.depends_on ?? []).filter((key) => !actionIds.has(key)) })),
            })),
            bom: (design.bom ?? []).map((row) => row.step_id === id ? { ...row, step_id: null } : row),
            graph: { ...graph, positions: remaining, edges: graph.edges.filter((edge) => edge.from !== id && edge.to !== id),
                conditions: graph.conditions.filter((rule) => rule.step_id !== id) },
        });
        select(null);
    };

    const shortcuts = (event) => {
        if (preview || processing || event.target.closest('input, select, textarea, [contenteditable=true]')) return;
        if ((event.metaKey || event.ctrlKey) && ['z', 'y'].includes(event.key.toLowerCase())) {
            event.preventDefault();
            review(event.shiftKey || event.key.toLowerCase() === 'y');
        } else if (event.key === 'Delete' && currentSelection) {
            event.preventDefault();
            if (selectedEdge) removeEdge(edgeKey(selectedEdge));
            else if (selectedStep) removeStep(selectedStep);
        }
    };
    const save = (event) => {
        event.preventDefault();
        if (processing || !dirty || preview || conflict) return;
        const fqc = (design.fqc ?? []).map((item) => item.trim()).filter(Boolean);
        const requestId = uniqueId('save');
        let responded = false;
        setSaveError('');
        router.put(url + '/draft', { token: editToken, request_id: requestId, design: { ...design, fqc } }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onSuccess: (page) => {
                responded = true;
                const { draft: currentDraft, saveReceipt } = page.props.routeDesign ?? page.props;
                if (!saveReceipt || saveReceipt.request_id !== requestId || saveReceipt.previous_token !== editToken) {
                    return setSaveError('未能核实本次保存结果，修改仍保留在此页。');
                }
                if (currentDraft?.token !== saveReceipt.token) {
                    return setSaveError('当前草稿已变更。此页保留你的修改。');
                }
                setEditToken(saveReceipt.token);
                setSaved(design);
                setNotice('');
            },
            onError: (errors) => {
                responded = true;
                setSaveError(Object.values(errors).flat().join(' ') || '保存失败。');
            },
            onFinish: () => {
                setProcessing(false);
                if (!responded) setSaveError('未收到保存结果，修改仍保留在此页。请检查连接后重试。');
            },
        });
    };

    const actionChoices = options(props.actions, (action) => action.code + ' · V' + action.version + ' · ' + action.name);
    const stations = options(props.stations, (row) => row.code + ' · ' + row.name);
    const availableLines = new Set(props.lines.map(({ id }) => id));
    const available = new Set(props.stations.filter((row) => design.line_id ? row.line_id === design.line_id && availableLines.has(row.line_id)
        : availableLines.has(row.line_id)).map((row) => row.id));
    const stationChoices = { all: stations, selected: stations.filter((option) => available.has(option.value)),
        capabilities: new Map(props.stations.map(({ id, capability_ids }) => [id, capability_ids])) };
    const capabilityChoices = options(props.capabilities);
    const roles = [...new Set(steps.map((step) => step.responsible?.trim()).filter(Boolean))].map((name) => ({ label: name, value: name }));
    const simulation = preview ? simulateRoute(steps, graph, choices, completed) : null;
    const firstIssue = steps.find(({ id }) => problems[id].length > 0);

    return (
        <form className="route-workspace" aria-label="工艺路线设计器" onSubmit={save} onKeyDown={shortcuts}>
            <div className="route-workspace-toolbar">
                <div className="route-workspace-heading"><span><Icon name="waypoints" size={19} /></span><h2>工艺路线设计</h2></div>
                <div className="route-workspace-actions">
                    <RouteTool icon="undo-2" disabled={preview || processing || !history.past.length} onClick={() => review(false)} title="撤销 (Ctrl+Z)">撤销</RouteTool>
                    <RouteTool icon="redo-2" disabled={preview || processing || !history.future.length} onClick={() => review(true)} title="重做 (Ctrl+Shift+Z)">重做</RouteTool>
                    <RouteTool icon="maximize" onClick={() => api.current?.frame()}>适应画布</RouteTool>
                    <RouteTool icon="layout-grid" disabled={preview || processing || !steps.length} onClick={() => {
                        updateGraph({ positions: layout });
                        requestAnimationFrame(() => api.current?.frame());
                    }}>自动排版</RouteTool>
                    <RouteTool icon="play" disabled={processing || !steps.length} aria-pressed={preview} data-testid="route-preview" onClick={() => {
                        setCompleted(new Set()); setChoices({}); setNotice(''); setPreview(!preview);
                    }}>{preview ? '返回设计' : '工程预览'}</RouteTool>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="submit" loading={processing} disabled={preview || !dirty || processing || conflict}>保存草稿</Button>
                        <span role="status" className="text-xs text-om-muted">{processing ? '正在保存…' : dirty ? '有未保存修改' : '草稿已保存，发布后供新工单使用。'}</span>
                    </div>
                </div>
            </div>
            {conflict && <p role="alert" className="route-notice">草稿已被更新。此页保留你的修改，请在新标签页打开当前草稿并核对。</p>}
            {saveError && !conflict && <p role="alert" className="route-notice">{saveError}</p>}
            {notice && <p role="status" className="route-notice">{notice}</p>}
            {preview && firstIssue && <div className="route-notice flex flex-wrap items-center justify-between gap-2">
                <p>「{firstIssue.name || `工序 ${firstIssue.number ?? '—'}`}」{problems[firstIssue.id][0]}</p>
                <RouteTool onClick={() => { setPreview(false); select({ step: firstIssue.id }); focusStep(firstIssue.id); }}>去修改工序</RouteTool>
            </div>}
            <fieldset className="route-workspace-body" disabled={processing} data-preview={preview}>
                {!preview && <RoutePalette templates={props.operationTemplates} onAdd={add} disabled={processing || steps.length >= 60} />}
                <RouteCanvas steps={steps} graph={graph} positions={positions} props={props} selection={currentSelection} onSelect={select}
                    editable={!preview && !processing} problems={problems} simulation={simulation}
                    showRole={preview && role ? (step) => step.responsible?.trim() === role : undefined}
                    onAdd={add} onPlace={place} onWire={wire} onNotice={setNotice} api={api} />
                <aside ref={inspector} className="route-inspector" aria-label="属性面板" data-testid="route-inspector">
                    {preview ? <PreviewPanel steps={steps} step={selectedStep} graph={graph} choices={choices} simulation={simulation}
                        onChoice={(option, value) => { setChoices({ ...choices, [option]: value }); setCompleted(new Set()); }}
                        onReset={() => { setCompleted(new Set()); setChoices({}); }} onComplete={(id) => setCompleted(new Set([...completed, id]))}
                        onSelect={(id) => { select(id ? { step: id } : null); if (id) focusStep(id); }}
                        role={role} onRole={setRole} roles={roles} props={props} /> : (
                        <>
                            <nav className="route-inspector-tabs" aria-label="属性类别">
                                {tabs.map(([id, title]) => <button type="button" key={id} aria-current={tab === id ? 'true' : undefined} onClick={() => setTab(id)}>{title}</button>)}
                            </nav>
                            {tab === 'route' && <RouteSettings design={design} props={props} update={update} commit={commit} />}
                            {tab === 'bom' && <Materials design={design} update={update} props={props} />}
                            {tab === 'configuration' && <RouteOptions graph={graph} onUpdate={updateGraph} />}
                            {tab === 'step' && <>
                                <div className="route-inspector-picker">
                                    <Select label="选择工序" value={selectedStep?.id} options={options(steps, (step) => `${step.number ?? '—'} · ${step.name || '未命名工序'}`)}
                                        onChange={(id) => { select(id ? { step: id } : null); if (id) focusStep(id); }} />
                                </div>
                                {selectedEdge && <EdgeProperties edge={selectedEdge} steps={steps} graph={graph} onWire={wire} onRemove={removeEdge}
                                    onInsert={(id) => add('operation', null, id)} onInsertExisting={(edge, id) => {
                                        const location = snap(edgeCenter(edge, positions));
                                        updateGraph({ positions: { ...positions, [id]: location }, edges: withInserted(graph.edges, edge, id) });
                                        select({ step: id });
                                        focusStep(id, location);
                                    }} />}
                                {selectedStep && <>
                                    <Operation key={selectedStep.id} step={selectedStep} index={steps.indexOf(selectedStep)} steps={steps} graph={graph}
                                        setStep={updateStep} props={props} actionChoices={actionChoices} stationChoices={stationChoices}
                                        capabilities={capabilityChoices} url={url} problems={[...new Set(problems[selectedStep.id])]} focusWorkstations={focusWorkstations}
                                        connections={<StepLinks step={selectedStep} steps={steps} graph={graph} onWire={wire} onEdge={(id) => select({ edge: id })}
                                            onRemove={() => removeStep(selectedStep)} onUpdate={updateGraph} onConfigure={() => setTab('configuration')}
                                            onPosition={(x, y) => place({ [selectedStep.id]: { x: positions[selectedStep.id].x + x, y: positions[selectedStep.id].y + y } })} />} />
                                </>}
                                {!selectedEdge && !selectedStep && <p className="route-properties text-sm text-om-muted">
                                    {focusWorkstations
                                        ? steps.length ? '选择要分配工位的工序。' : '添加工序后，即可在此为工序分配工位或能力。'
                                        : '选择工序或连线，在这里编辑属性。'}
                                </p>}
                            </>}
                        </>
                    )}
                </aside>
            </fieldset>
        </form>
    );
}
