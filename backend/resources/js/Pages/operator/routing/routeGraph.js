export const edgeKey = ({ from, to }) => `${from}--${to}`;

export function routeGraph(design) {
    const steps = design.steps ?? [];
    const graph = design.graph;
    const legacyEdges = steps.flatMap((step, index) => {
        const predecessors = new Set(step.depends_on ?? []);
        if (index > 0) predecessors.add(steps[index - 1].id);
        return [...predecessors].map((from) => ({ from, to: step.id }));
    });
    return {
        version: 1,
        edges: graph?.edges ?? legacyEdges,
        positions: graph?.positions ?? {},
        options: graph?.options ?? [],
        conditions: graph?.conditions ?? [],
    };
}

export function relations(steps, edges) {
    const incoming = new Map(steps.map((step) => [step.id, []]));
    const outgoing = new Map(steps.map((step) => [step.id, []]));
    for (const { from, to } of edges) {
        if (!outgoing.has(from) || !incoming.has(to)) continue;
        incoming.get(to).push(from);
        outgoing.get(from).push(to);
    }
    return { incoming, outgoing };
}

export function ancestorIds(id, incoming) {
    const seen = new Set(incoming.get(id));
    for (const predecessor of seen) incoming.get(predecessor)?.forEach((parent) => seen.add(parent));
    return seen;
}

export function connectionProblem(steps, edges, proposed, previous) {
    const { from, to } = proposed;
    const remaining = edges.filter((edge) => edgeKey(edge) !== previous);
    const { outgoing } = relations(steps, remaining);
    if (!outgoing.has(from) || !outgoing.has(to)) return '请选择路线中的两个工序。';
    if (from === to) return '工序不能连接到自身。';
    if (outgoing.get(from).includes(to)) return '这条连线已存在。';
    if (remaining.length >= 240) return '一条路线最多包含 240 条连线。';

    const queue = [to];
    const seen = new Set(queue);
    for (const id of queue) {
        for (const next of outgoing.get(id)) {
            if (next === from) return '这条连线会形成循环。';
            if (seen.has(next)) continue;
            seen.add(next);
            queue.push(next);
        }
    }
    return '';
}

export function simulateRoute(steps, graph, choices, completed) {
    const { incoming } = relations(steps, graph.edges);
    const selections = Object.fromEntries(graph.options.map((option) => [option.id, choices[option.id] ?? option.selected]));
    const skipped = new Set(graph.conditions.filter((rule) => selections[rule.option] !== rule.equals).map((rule) => rule.step_id));
    return Object.fromEntries(steps.map(({ id }) => {
        if (skipped.has(id)) return [id, { status: 'skipped', waiting: [], predecessors: [] }];

        const queue = [...incoming.get(id)];
        const seen = new Set(queue);
        const predecessors = [];
        for (const predecessor of queue) {
            if (skipped.has(predecessor)) {
                for (const prior of incoming.get(predecessor)) {
                    if (seen.has(prior)) continue;
                    seen.add(prior);
                    queue.push(prior);
                }
            } else {
                predecessors.push(predecessor);
            }
        }
        const waiting = predecessors.filter((predecessor) => !completed.has(predecessor));
        const status = completed.has(id) ? 'done' : waiting.length ? 'waiting' : 'ready';
        return [id, { status, waiting, predecessors }];
    }));
}

export function terminalSteps(steps, simulation) {
    const upstream = new Set(Object.values(simulation).flatMap((state) => state.predecessors));
    return steps.filter(({ id }) => simulation[id].status !== 'skipped' && !upstream.has(id));
}

export function stepProblems(design, graph, props, requestErrors) {
    const steps = design.steps ?? [];
    const stations = new Map(props.stations.map((station) => [station.id, station]));
    const versions = new Map(props.actions.map(({ id, kind }) => [id, kind]));
    const numbers = new Map();
    const conditions = new Map(graph.conditions.map((rule) => [rule.step_id, rule]));
    const graphOptions = new Map(graph.options.map((option) => [option.id, option]));
    const pack = steps.find((step) => step.actions?.some((action) => versions.get(action.action_version_id) === 'pack_to_stock'));
    const incoming = relations(steps, graph.edges).incoming;
    const packAncestors = pack && ancestorIds(pack.id, incoming);
    for (const step of steps) numbers.set(step.number, (numbers.get(step.number) ?? 0) + 1);
    return Object.fromEntries(steps.map((step, index) => {
        const list = step.actions ?? [];
        const problems = new Set(Object.entries(requestErrors)
            .filter(([key]) => key === `design.steps.${index}` || key.startsWith(`design.steps.${index}.`))
            .flatMap(([, value]) => value));
        if (!step.name?.trim()) problems.add('填写工序名称。');
        if (!Number.isInteger(step.number) || step.number < 1 || step.number > 9999) problems.add('工序编号须在 1 到 9999 之间。');
        else if (numbers.get(step.number) > 1) problems.add('工序编号重复。');
        if (!step.responsible?.trim()) problems.add('填写责任岗位。');
        if (!step.station_id && !step.capability_id) problems.add('设置执行工位或工位能力。');
        const station = stations.get(step.station_id);
        if (step.station_id && (!station || (design.line_id && station.line_id !== design.line_id))) problems.add('选择当前生产线已启用的执行工位。');
        if (step.capability_id && station?.capability_ids && !station.capability_ids.includes(step.capability_id)) problems.add('执行工位须具备所选能力。');
        if (step.capability_id && design.line_id && !step.station_id && !props.stations.some(({ line_id, capability_ids }) =>
            line_id === design.line_id && capability_ids?.includes(step.capability_id))) problems.add('当前产线没有具备所选能力的启用工位。');
        if (list.length === 0) problems.add('添加至少一个标准动作。');
        if (list.some((action) => !versions.has(action.action_version_id))) problems.add('选择有效的标准动作版本。');
        if (list.slice(0, -1).some((action) => versions.get(action.action_version_id) === 'finish_step')) problems.add('扫码完工须排在最后。');
        if (list.some((action, i) => action.depends_on?.some((id) => list.slice(i).some((candidate) => candidate.id === id)))) {
            problems.add('动作依赖须指向本工序中的前置动作或已连接的前序工序。');
        }
        const rule = conditions.get(step.id);
        if (rule && !graphOptions.get(rule.option)?.values.some(({ id }) => id === rule.equals)) problems.add('设置有效的产品配置条件。');
        if (pack && step.id !== pack.id && !packAncestors.has(step.id)) problems.add(`连到包装入库工序「${pack.name || pack.number}」。`);
        return [step.id, [...problems]];
    }));
}
