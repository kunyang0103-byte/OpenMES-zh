export const edgeKey = ({ from, to }) => `${from}--${to}`;

export function normalizeDesign(design = {}) {
    const steps = (design.steps ?? []).map((step) => ({ ...step, actions: step.actions ?? [] }));
    const ids = new Set(steps.map(({ id }) => id));
    const graph = design.graph ?? {};
    // Legacy routes execute in step order, with any additional declared prerequisites.
    const legacyEdges = () => steps.flatMap((step, index) => [
        ...(step.depends_on ?? []), ...(index ? [steps[index - 1].id] : []),
    ].map((from) => ({ from, to: step.id })));
    const edges = new Map();
    for (const edge of graph.edges ?? legacyEdges()) {
        if (ids.has(edge.from) && ids.has(edge.to) && edge.from !== edge.to) {
            edges.set(edgeKey(edge), { from: edge.from, to: edge.to });
        }
    }
    return {
        ...design,
        source: design.source ?? 'trial', steps, bom: design.bom ?? [], fqc: design.fqc ?? [],
        graph: {
            version: 1,
            edges: [...edges.values()],
            positions: Object.fromEntries(Object.entries(graph.positions ?? {}).filter(([id]) => ids.has(id))),
            options: graph.options ?? [],
            conditions: (graph.conditions ?? []).filter(({ step_id }) => ids.has(step_id)),
        },
    };
}

export function connectionProblem(steps, edges, { from, to }) {
    const outgoing = new Map(steps.map(({ id }) => [id, []]));
    if (!outgoing.has(from) || !outgoing.has(to)) return '请选择路线中的两个工序。';
    if (from === to) return '工序不能连接到自身。';
    if (edges.length >= 240) return '一条路线最多包含 240 条连线。';
    for (const edge of edges) outgoing.get(edge.from)?.push(edge.to);
    if (outgoing.get(from).includes(to)) return '这条连线已存在。';
    const reachable = new Set([to]);
    for (const id of reachable) {
        if (id === from) return '这条连线会形成循环。';
        outgoing.get(id)?.forEach((next) => reachable.add(next));
    }
    return '';
}

export function executionStages(steps) {
    const stages = [];
    const depths = new Map();
    for (const step of steps) {
        const depth = Math.max(0, ...(step.depends_on ?? []).map((parent) => (depths.get(parent) ?? -1) + 1));
        depths.set(step.id, depth);
        (stages[depth] ??= []).push(step);
    }
    return stages;
}

export function routeErrors(errors = {}, design) {
    return Object.entries(errors).flatMap(([field, messages]) => [].concat(messages).flatMap((message) => {
        const index = /^(?:design\.)?steps\.(\d+)(?:\.|$)/.exec(field)?.[1];
        const edgeIndex = /^(?:design\.)?graph\.edges\.(\d+)(?:\.|$)/.exec(field)?.[1];
        const direct = design.steps[index]?.id ?? design.graph.edges[edgeIndex]?.to;
        if (direct) return [{ field, message, stepId: direct }];
        const named = design.steps.filter(({ id, name, number }) => (
            (name && message.includes(`「${name}」`)) || message.includes(`「${id}」`)
            || new RegExp(`工序\\s*${Number(number)}(?!\\d)`).test(message)
        ));
        if (named.length) return named.map(({ id }) => ({ field, message, stepId: id }));
        if (message.includes('每道工序需要名称、责任岗位和动作')) {
            const incomplete = design.steps.filter((step) => !step.name?.trim() || !step.responsible?.trim() || !step.actions.length);
            if (incomplete.length) return incomplete.map(({ id }) => ({ field, message, stepId: id }));
        }
        return [{ field, message }];
    }));
}

export function localStepIssues(design, step) {
    const issues = [];
    if (!step.name?.trim()) issues.push('填写工序名称。');
    if (!step.responsible?.trim()) issues.push('填写责任岗位。');
    if (!step.station_id && !step.capability_id) issues.push('选择执行工位或工位能力。');
    if (!step.actions.length) issues.push('添加至少一个标准动作。');
    if (!step.number || design.steps.some((other) => other.id !== step.id && +other.number === +step.number)) {
        issues.push('填写唯一的工序编号。');
    }
    return issues;
}
