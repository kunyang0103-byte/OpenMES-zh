import { Icon } from '@openmes/ui';
import { Field, Select, field, uniqueId } from './RoutingShell';
import { RouteTool, statusLabels } from './RouteCanvas';
import { edgeKey, terminalSteps } from './routeGraph';

const stepLabel = (step) => `${step.number ?? '—'} · ${step.name || '未命名工序'}`;
const stepChoices = (steps) => steps.map((step) => ({ value: step.id, label: stepLabel(step) }));
const valueChoices = (option) => (option?.values ?? []).map((value) => ({ value: value.id, label: value.label }));
const valueRecord = (label) => ({ id: uniqueId('value'), label });

export function RouteOptions({ graph, onUpdate }) {
    const update = (id, patch) => onUpdate({ options: graph.options.map((option) => option.id === id ? { ...option, ...patch } : option) });
    return (
        <div className="route-properties space-y-4">
            <header><h3>产品配置</h3><p>为此产品版本选择配置值。工序可按配置值启用。</p></header>
            {graph.options.map((option, index) => {
                const used = graph.conditions.filter((rule) => rule.option === option.id);
                return (
                    <fieldset key={option.id} className="route-detail-block">
                        <legend>配置项 {index + 1}</legend>
                        <Field label="配置项名称">
                            <input className={field} maxLength={100} value={option.label ?? ''} onChange={(event) => update(option.id, { label: event.target.value })} />
                        </Field>
                        {option.values.map((value, i) => (
                            <div className="flex items-end gap-2" key={value.id}>
                                <div className="min-w-0 flex-1">
                                    <Field label={'选项名称 ' + (i + 1)}>
                                        <input className={field} maxLength={100} value={value.label ?? ''}
                                            onChange={(event) => update(option.id, { values: option.values.map((entry) => entry.id === value.id ? { ...entry, label: event.target.value } : entry) })} />
                                    </Field>
                                </div>
                                <RouteTool icon="x" aria-label={'移除选项 ' + (i + 1)} title={used.some((rule) => rule.equals === value.id) ? '先移除工序上的配置条件' : '移除选项'}
                                    disabled={option.values.length < 2 || used.some((rule) => rule.equals === value.id)} onClick={() => update(option.id, {
                                        values: option.values.filter((entry) => entry.id !== value.id),
                                        selected: option.selected === value.id ? null : option.selected,
                                    })} />
                            </div>
                        ))}
                        <RouteTool icon="plus" disabled={option.values.length >= 12} onClick={() => update(option.id, { values: [...option.values, valueRecord(`选项 ${option.values.length + 1}`)] })}>添加可选值</RouteTool>
                        <Select label="此产品版本采用" value={option.selected} options={valueChoices(option)}
                            onChange={(selected) => update(option.id, { selected: selected || null })} />
                        {used.length > 0 && <p className="text-xs text-om-muted">{used.length} 道工序引用了此配置项。</p>}
                        <RouteTool icon="trash-2" disabled={used.length > 0} onClick={() => onUpdate({ options: graph.options.filter((entry) => entry.id !== option.id) })}>移除配置项</RouteTool>
                    </fieldset>
                );
            })}
            <RouteTool icon="plus" disabled={graph.options.length >= 12} onClick={() => {
                const values = [valueRecord('标准'), valueRecord('选配')];
                onUpdate({ options: [...graph.options, { id: uniqueId('opt'), label: `配置项 ${graph.options.length + 1}`, values, selected: values[0].id }] });
            }}>添加配置项</RouteTool>
        </div>
    );
}

export function StepLinks({ step, steps, graph, onWire, onEdge, onRemove, onUpdate, onPosition, onConfigure }) {
    const rule = graph.conditions.find((condition) => condition.step_id === step.id);
    const selected = graph.options.find((option) => option.id === rule?.option);
    const updateRule = (option, equals) => onUpdate({ conditions: [
        ...graph.conditions.filter((entry) => entry.step_id !== step.id),
        ...(option && equals ? [{ step_id: step.id, option, equals }] : []),
    ] });
    const linked = graph.edges.filter((edge) => edge.from === step.id || edge.to === step.id);
    const choices = stepChoices(steps.filter(({ id }) => id !== step.id));

    return (
        <>
            <details className="route-detail-block">
                <summary>连线与条件</summary>
                {linked.length > 0 && <ul className="space-y-1" aria-label="相邻连线">
                    {linked.map((edge) => {
                        const incoming = edge.to === step.id;
                        const other = steps.find(({ id }) => id === (incoming ? edge.from : edge.to));
                        return other && <li key={edgeKey(edge)}><button type="button" className="route-list-link" onClick={() => onEdge(edgeKey(edge))}>
                            <Icon name={incoming ? 'arrow-right-to-line' : 'arrow-right-from-line'} size={15} />
                            <span>{incoming ? '前置' : '后继'} · {stepLabel(other)}</span>
                        </button></li>;
                    })}
                </ul>}
                <Select label="连接前置工序" value="" options={choices} onChange={(from) => from && onWire({ from, to: step.id })} />
                <Select label="连接后继工序" value="" options={choices} onChange={(to) => to && onWire({ from: step.id, to })} />
                {graph.options.length > 0 ? (
                    <>
                        <Select label="启用条件" empty="始终启用" value={rule?.option} options={graph.options.map(({ id, label }) => ({ value: id, label }))}
                            onChange={(option) => updateRule(option, graph.options.find(({ id }) => id === option)?.values[0]?.id)} />
                        {selected && <Select label="配置值等于" empty="请选择配置值" value={rule.equals} options={valueChoices(selected)}
                            onChange={(equals) => equals && updateRule(selected.id, equals)} />}
                    </>
                ) : <button type="button" className="route-list-link" onClick={onConfigure}><Icon name="list-filter" size={15} /> 设置产品配置条件</button>}
            </details>
            <details className="route-detail-block">
                <summary>画布位置</summary>
                <div className="flex flex-wrap gap-1">
                    {[
                        ['arrow-left', '左移工序', -20, 0], ['arrow-up', '上移工序', 0, -20],
                        ['arrow-down', '下移工序', 0, 20], ['arrow-right', '右移工序', 20, 0],
                    ].map(([icon, label, x, y]) => <RouteTool key={icon} icon={icon} aria-label={label} title={label} onClick={() => onPosition(x, y)} />)}
                </div>
            </details>
            <RouteTool icon="trash-2" onClick={onRemove}>移除工序</RouteTool>
        </>
    );
}

export function EdgeProperties({ edge, steps, graph, onWire, onRemove, onInsert, onInsertExisting }) {
    const id = edgeKey(edge);
    const attached = new Set(graph.edges.flatMap(({ from, to }) => [from, to]));
    const free = steps.filter((step) => !attached.has(step.id));
    return (
        <div className="route-properties space-y-4">
            <header><h3>连线属性</h3><p>目标工序等待所有适用的前置工序完成。</p></header>
            <Select label="来源工序" value={edge.from} options={stepChoices(steps.filter((step) => step.id !== edge.to))}
                onChange={(from) => from && onWire({ from, to: edge.to }, id)} />
            <Select label="目标工序" value={edge.to} options={stepChoices(steps.filter((step) => step.id !== edge.from))}
                onChange={(to) => to && onWire({ from: edge.from, to }, id)} />
            <div className="flex flex-wrap gap-2">
                <RouteTool icon="plus" disabled={steps.length >= 60 || graph.edges.length >= 240} onClick={() => onInsert(id)}>在线上插入工序</RouteTool>
                <RouteTool icon="trash-2" onClick={() => onRemove(id)}>移除连线</RouteTool>
            </div>
            {free.length > 0 && <Select label="插入已放置工序" value="" options={stepChoices(free)} disabled={graph.edges.length >= 240}
                onChange={(value) => value && onInsertExisting(edge, value)} />}
        </div>
    );
}

export function PreviewPanel({ steps, step, graph, choices, simulation, onChoice, onReset, onComplete, onSelect, role, onRole, roles, props }) {
    const state = step && simulation[step.id];
    const waiting = state?.waiting.map((id) => steps.find((entry) => entry.id === id)).filter(Boolean) ?? [];
    const ends = terminalSteps(steps, simulation);
    const finished = Object.values(simulation).filter(({ status }) => status === 'done').length;
    const active = Object.values(simulation).filter(({ status }) => status !== 'skipped').length;
    return (
        <div className="route-properties space-y-4">
            <header><h3>工程预览</h3><p>点选可执行工序并模拟完工，检查哪些后继工序随之开放。</p></header>
            <Select label="查看岗位" value={role} empty="全部岗位" options={roles} onChange={onRole} />
            {graph.options.map((option) => <Select key={option.id} label={'模拟 ' + option.label} value={choices[option.id] ?? option.selected}
                options={valueChoices(option)} onChange={(value) => onChoice(option.id, value)} />)}
            <RouteTool icon="rotate-ccw" onClick={onReset}>重置模拟</RouteTool>
            {active > 0 && <div className="route-detail-block" aria-live="polite">
                <h4 className="font-semibold">{finished === active ? '路线模拟完成' : `已完成 ${finished} / ${active} 道工序`}</h4>
                {ends.length > 1 && <p className="text-sm">全部终点完成后，才能结束工艺路线。</p>}
                {ends.length > 0 && <ul className="space-y-1 text-sm" aria-label="路线终点">
                    {ends.map((item) => <li key={item.id}><button type="button" className="route-list-link" onClick={() => onSelect(item.id)}>
                        <Icon name={simulation[item.id].status === 'done' ? 'circle-check' : 'flag'} size={14} /> {stepLabel(item)}
                    </button></li>)}
                </ul>}
            </div>}
            <Select label="预览工序" value={step?.id} options={stepChoices(steps)} onChange={onSelect} />
            {step && state && (
                <div className="route-detail-block">
                    <h4 className="font-semibold">{stepLabel(step)}</h4>
                    <span className="route-status" data-state={state.status}>{statusLabels[state.status]}</span>
                    {waiting.length > 0 && <p className="text-sm">仍需完成 {waiting.map(stepLabel).join('、')}</p>}
                    {(step.responsible || step.traveler?.responsible) && <p className="text-sm">责任岗位 · {step.responsible || step.traveler.responsible}</p>}
                    <ol className="list-decimal pl-5 text-sm">
                        {(step.actions ?? []).map((action) => {
                            const version = props.actions.find((candidate) => candidate.id === action.action_version_id);
                            return <li key={action.id}>{action.name ?? version?.name ?? '待选动作版本'}</li>;
                        })}
                    </ol>
                    {(step.bom_lines ?? []).map((item) => <p className="text-sm" key={item.id}>{item.code} · 每台 {item.qty}</p>)}
                    <RouteTool icon="circle-check" disabled={state.status !== 'ready'} onClick={() => onComplete(step.id)}>模拟完成工序</RouteTool>
                </div>
            )}
        </div>
    );
}
