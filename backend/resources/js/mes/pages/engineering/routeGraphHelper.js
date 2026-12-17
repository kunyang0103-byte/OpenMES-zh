export const edgeKey = ({ from, to }) => `${from}--${to}`;

export function normalizeDesign(design = {}) {
    const rawSteps = (design.steps ?? []).map((step) => ({ ...step, actions: step.actions ?? [] }));
    const ids = new Set(rawSteps.map(({ id }) => id));
    const steps = rawSteps.map((step) => {
        if (step.quality_disposition?.target_step_id && !ids.has(step.quality_disposition.target_step_id)) {
            step.quality_disposition = { ...step.quality_disposition, target_step_id: null };
        }
        if (!step.failure_routing) return step;
        const failureRouting = { ...step.failure_routing };
        if (failureRouting.target_step_id && !ids.has(failureRouting.target_step_id)) {
            failureRouting.target_step_id = null;
        }
        if (Array.isArray(failureRouting.cascade_recheck_step_ids)) {
            failureRouting.cascade_recheck_step_ids = failureRouting.cascade_recheck_step_ids.filter((id) => ids.has(id));
        }
        return { ...step, failure_routing: failureRouting };
    });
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

export function renameStepReferences(design, oldId, newId) {
    const rename = (key) => key === oldId ? newId : key;
    return {
        ...design,
        steps: design.steps.map((step) => {
            const next = { ...step, id: rename(step.id), depends_on: step.depends_on?.map(rename) };
            if (step.quality_disposition?.target_step_id) {
                next.quality_disposition = { ...step.quality_disposition, target_step_id: rename(step.quality_disposition.target_step_id) };
            }
            if (step.failure_routing) {
                next.failure_routing = {
                    ...step.failure_routing,
                    ...(step.failure_routing.target_step_id ? { target_step_id: rename(step.failure_routing.target_step_id) } : {}),
                    ...(step.failure_routing.cascade_recheck_step_ids
                        ? { cascade_recheck_step_ids: step.failure_routing.cascade_recheck_step_ids.map(rename) } : {}),
                };
            }
            return next;
        }),
        bom: design.bom.map((row) => ({ ...row, step_id: rename(row.step_id) })),
        graph: {
            ...design.graph,
            edges: design.graph.edges.map(({ from, to }) => ({ from: rename(from), to: rename(to) })),
            positions: Object.fromEntries(Object.entries(design.graph.positions).map(([key, position]) => [rename(key), position])),
            conditions: design.graph.conditions.map((condition) => ({ ...condition, step_id: rename(condition.step_id) })),
        },
    };
}

export function mapConditionRules(conditions, transform) {
    return conditions.map((condition) => {
        if (!Array.isArray(condition.rules)) return transform(condition);
        const rules = condition.rules.map(transform).filter(Boolean);
        return rules.length ? { ...condition, rules } : null;
    }).filter(Boolean);
}

export function upstreamSteps(edges, stepId) {
    const parents = new Set();
    const visit = (id) => {
        for (const edge of edges) {
            if (edge.to === id && edge.from !== stepId && !parents.has(edge.from)) {
                parents.add(edge.from);
                visit(edge.from);
            }
        }
    };
    visit(stepId);
    return parents;
}

export function reusableStep(step) {
    const { sop_media_ids, failure_routing, quality_disposition, ...reusable } = step;
    return reusable;
}

export function hasErpBom(data) {
    return data?.erp_ref != null || data?.erp_bom != null || Boolean(data?.erp_rows?.length);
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

const trimmed = (value) => String(value ?? '').trim();
const rowFields = { tools: ['model'], consumables: ['code', 'qty_note'] };

function sanitizeInspectionItem(item) {
    if (!Array.isArray(item?.options)) return item;
    const options = item.options.map(trimmed).filter(Boolean);
    const next = { ...item, options };
    if (!options.length) {
        delete next.options;
        delete next.ok_values;
    } else if (Array.isArray(item.ok_values)) {
        next.ok_values = item.ok_values.map(trimmed).filter((value) => options.includes(value));
    }
    return next;
}

export function sanitizeStepForSave(step) {
    const next = { ...step };
    for (const [key, fields] of Object.entries(rowFields)) {
        if (!Array.isArray(step[key])) continue;
        const rows = step[key].flatMap((item) => {
            const name = trimmed(item?.name);
            if (!name) return [];
            const row = { ...item, name };
            for (const field of fields) {
                if (typeof row[field] === 'string') row[field] = row[field].trim();
            }
            return [row];
        });
        if (rows.length) next[key] = rows;
        else delete next[key];
    }
    if (Array.isArray(step.actions)) {
        next.actions = step.actions.map((action) => {
            if (!Array.isArray(action?.parameters?.items)) return action;
            const items = action.parameters.items.map(sanitizeInspectionItem);
            return { ...action, parameters: { ...action.parameters, items } };
        });
    }
    return next;
}

export function sanitizeDesignForSave(design) {
    if (!design) return design;
    const next = { ...design };
    if (Array.isArray(design.steps)) next.steps = design.steps.map(sanitizeStepForSave);
    if (Array.isArray(design.fqc)) next.fqc = design.fqc.map(trimmed).filter(Boolean);
    // 模板用量保留四位小数，路线接口最多接受三位。仅移除多余的尾零，保留原值供核对。
    if (design.source === 'trial' && Array.isArray(design.bom)) {
        next.bom = design.bom.map((row) => typeof row.qty === 'string' ? { ...row, qty: row.qty.replace(/^(\d+\.\d{3})0+$/, '$1') } : row);
    }
    return next;
}

export function routeErrors(errors = {}, design, contextStepId = null) {
    const steps = design?.steps ?? [];
    return Object.entries(errors ?? {}).flatMap(([field, messages]) => [].concat(messages).flatMap((raw) => {
        const row = /^(?:design\.)?(bom|fqc)\.(\d+)(?:\.|$)/.exec(field);
        const prefix = row ? `${row[1] === 'bom' ? 'BOM ' : 'FQC 终检'}第 ${Number(row[2]) + 1} 项：` : '';
        const message = prefix && !raw.startsWith(prefix) ? prefix + raw : raw;
        const forStep = ({ id, number, name }) => ({
            field, message, stepId: id, stepLabel: `工序 ${number ?? '—'}「${name || id}」`,
        });
        const index = /^(?:design\.)?steps\.(\d+)(?:\.|$)/.exec(field)?.[1];
        const edgeIndex = /^(?:design\.)?graph\.edges\.(\d+)(?:\.|$)/.exec(field)?.[1];
        const stepId = /^step(?:\.|$)/.test(field) ? contextStepId : design?.graph?.edges?.[edgeIndex]?.to;
        const direct = steps[index] ?? (stepId && steps.find(({ id }) => id === stepId));
        if (direct) return [forStep(direct)];
        const named = steps.filter(({ id, name, number }) => (
            (name && message.includes(`「${name}」`)) || message.includes(`「${id}」`)
            || new RegExp(`工序\\s*${Number(number)}(?!\\d)`).test(message)
        ));
        if (named.length) return named.map(forStep);
        if (message.includes('每道工序需要名称、责任岗位和动作')) {
            const incomplete = steps.filter((step) => !step.name?.trim() || !step.responsible?.trim() || !step.actions?.length);
            if (incomplete.length) return incomplete.map(forStep);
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
