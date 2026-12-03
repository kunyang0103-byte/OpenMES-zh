import { Field, Select, field } from './RoutingShell';

const review = 'quality_review';
const direct = 'direct_retest';
const rework = 'rework_retest';
const modes = [
    { value: review, label: '交质量处置' },
    { value: direct, label: '签字后直接复测' },
    { value: rework, label: '签字后返工并复测' },
];

function predecessorIds(step, steps) {
    const byId = new Map(steps.map((item) => [item.id, item]));
    const ids = new Set();
    const queue = [...(step.depends_on ?? [])];
    while (queue.length > 0) {
        const parent = queue.pop();
        if (!ids.has(parent)) {
            ids.add(parent);
            queue.push(...(byId.get(parent)?.depends_on ?? []));
        }
    }
    return ids;
}

export default function QualityDispositionProperty({ step, steps, actionVersions = [], onChange, readOnly = false, graph = false, conditions = [] }) {
    const kinds = (item) => (item.actions ?? []).map((action) => action.kind ?? actionVersions.find((version) => version.id === action.action_version_id)?.kind);
    const mode = step.quality_disposition?.mode ?? review;
    const isTest = step.test || kinds(step).includes('device_test');
    if (!isTest && mode === review) return null;

    const selectedTarget = step.quality_disposition?.target_step_id;
    const display = (item) => item.number + ' · ' + (item.name || '未命名工序');
    const target = steps.find((item) => item.id === selectedTarget);
    if (readOnly) {
        const label = modes.find((item) => item.value === mode)?.label;
        return <p>检验不合格处置 · {label}{mode === rework && target && ' · ' + display(target)}</p>;
    }

    const hasReport = Boolean(step.test_report?.mode || step.actions?.some((action) => action.test_report?.mode));
    const predecessors = predecessorIds(step, steps);
    const index = steps.findIndex((item) => item.id === step.id);
    const labelIndex = steps.findIndex((item) => kinds(item).includes('unit_label_confirm'));
    const label = steps[labelIndex];
    const ownerCondition = conditions.find((condition) => condition.step_id === step.id);
    const candidates = graph ? steps : steps.slice(labelIndex + 1, index);
    const targets = candidates.filter((item) => {
        const actions = kinds(item);
        const condition = conditions.find((entry) => entry.step_id === item.id);
        return (!graph || (predecessors.has(item.id) && label && predecessorIds(item, steps).has(label.id)))
            && !actions.includes('device_test') && !actions.includes('pack_to_stock')
            && (!condition || (condition.option === ownerCondition?.option && condition.equals === ownerCondition?.equals));
    });

    return (
        <fieldset className="space-y-2 rounded border border-om-line p-3">
            <legend className="px-1">检验不合格处置</legend>
            <Field label="处置方式">
                <select className={field} value={mode} onChange={(event) => {
                    const value = event.target.value;
                    onChange(value === review ? null : { mode: value });
                }}>
                    {modes.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
                </select>
            </Field>
            {mode === rework && (
                <Select label="指定返工工序" value={selectedTarget} options={targets.map((item) => ({ value: item.id, label: display(item) }))}
                    onChange={(value) => onChange({ mode, target_step_id: value || null })} />
            )}
            {mode !== review && !hasReport && <p>请先为本工序设置测试报告与判定要求。</p>}
            {mode === rework && targets.length === 0 && <p>请先设置贴码后的前置生产工序。</p>}
            <p className="text-sm text-om-muted">质量人员本人签字后才能发起复测。报告结论冲突交质量复核。</p>
        </fieldset>
    );
}
