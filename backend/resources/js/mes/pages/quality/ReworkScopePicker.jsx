import React, { useId, useState } from 'react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';

const numberOf = (step) => Number(step?.number ?? step);
const completed = (step) => step.completed ?? step.state === 'completed';
export const isPackingStep = (step) => Boolean(step?.is_packing || step?.traveler?.pack_to_stock
    || step?.actions?.some((action) => action.kind === 'pack_to_stock'));
const label = (step) => `工序 ${numberOf(step)}${step?.name ? ' · ' + step.name : ''}`;

function reachable(edges, start, reverse = false) {
    const links = new Map();
    for (const edge of edges) {
        const from = Number(reverse ? edge.to : edge.from);
        const to = Number(reverse ? edge.from : edge.to);
        if (!links.has(from)) links.set(from, []);
        links.get(from).push(to);
    }
    const visited = new Set([start]);
    for (const number of visited) {
        for (const next of links.get(number) ?? []) visited.add(next);
    }
    return visited;
}

export function computeReworkCandidates({ routeSteps = [], edges, targetStep, testStep, mode = 'rework' }) {
    const target = Number(targetStep);
    const test = Number(testStep);
    const fqc = mode === 'fqc';
    if (!target || (!fqc && (!test || target === test))) return [];
    const downstream = Array.isArray(edges) ? reachable(edges, target) : null;
    const upstream = downstream && !fqc ? reachable(edges, test, true) : null;
    return routeSteps.filter((step) => {
        const n = numberOf(step);
        if (n === target || !(downstream ? downstream.has(n) : n > target)) return false;
        if (fqc) return completed(step) && !isPackingStep(step);
        return n !== test && (upstream ? upstream.has(n) : n < test);
    }).map(numberOf);
}

export function defaultRecheckState({ targetStep, testStep, failureRouting, candidates, mode = 'rework' }) {
    const target = Number(targetStep);
    const test = Number(testStep);
    const applicable = mode === 'authorize_retest' || (mode === 'rework' && Number(failureRouting?.target_step) === target
        && (failureRouting?.mode === 'route_back' || target === test));
    const baseline = applicable ? (failureRouting?.cascade_recheck_steps ?? []).map(Number) : [];
    const selectedSteps = candidates.map(numberOf).filter((n) => baseline.includes(n));
    const preset = selectedSteps.length || baseline.includes(target) || baseline.includes(test);
    return { scope: preset ? 'targeted' : 'full_downstream', selectedSteps };
}

export function ReworkScopeBadge({ work, routeSteps }) {
    if (!work?.recheck_scope) return null;
    if (work.recheck_scope !== 'targeted') return <Badge>全下游重做</Badge>;
    const selected = work.recheck_steps ?? [];
    const ordered = routeSteps?.map(numberOf).filter((n) => selected.includes(n));
    const steps = ordered?.length === selected.length ? ordered : selected;
    return <span className="whitespace-normal"><Badge tone="info">定向重检</Badge> {steps.map((n) => label(n)).join(' → ')}</span>;
}

function recheckOptions(props) {
    const candidates = computeReworkCandidates(props);
    const { scope, selectedSteps: mandatory } = defaultRecheckState({ ...props, candidates });
    return { candidates, mandatory, preset: scope === 'targeted' };
}

function pickedSteps({ candidates, mandatory }, selectedSteps) {
    return candidates.filter((n) => mandatory.includes(n) || selectedSteps.includes(n));
}

export function ReworkScopePicker(props) {
    const { routeSteps = [], targetStep, testStep, mode = 'rework', scope, onScopeChange,
        selectedSteps = [], onSelectedStepsChange, disabled = false } = props;
    const group = useId();
    const options = props.options ?? recheckOptions(props);
    const { candidates, mandatory } = options;
    const picked = pickedSteps(options, selectedSteps);
    const fqc = mode === 'fqc';
    const target = Number(targetStep);
    const test = Number(testStep);
    const byNumber = new Map(routeSteps.map((step) => [numberOf(step), step]));
    const describe = (n) => label(byNumber.get(n) ?? n);
    const skipped = candidates.filter((n) => !picked.includes(n) && completed(byNumber.get(n))).length;
    const path = [...new Set([target, ...picked, ...(fqc ? [] : [test])])].map(describe).join(' → ');

    return <fieldset disabled={disabled} className="grid min-w-0 gap-3 rounded-lg border border-mes-border p-3 text-sm">
        <legend className="px-1 font-semibold">重检范围</legend>
        {[
            ['targeted', '定向指定重检范围', fqc ? '仅重做返工工序和勾选的已完工工序。' : '仅重做返工工序、勾选的重检工序和复检工序，其余已完工工序跳过。'],
            ['full_downstream', '全下游重做', '从返工工序起，全部下游工序作废重跑。'],
        ].map(([value, title, hint]) => <label key={value} className="flex cursor-pointer items-start gap-2">
            <input type="radio" className="mt-1" name={group} value={value} checked={scope === value}
                aria-label={title} onChange={() => onScopeChange(value)} />
            <span><strong>{title}</strong><span className="mes-muted block">{hint}</span></span>
        </label>)}
        {scope === 'targeted' && (!target || (!fqc && !test)
            ? <p className="mes-muted">请先选择返工工序{!fqc && '和复检工序'}。</p>
            : !fqc && target === test
                ? <InlineAlert tone="info">当前为原地复检/复测，仅重做本工序，不涉及中间工序。</InlineAlert>
                : <>
                    {candidates.length > 0 && <>
                        {mandatory.length > 0 && <p className="mes-muted">工艺必检项已锁定，可额外勾选其他工序。</p>}
                        <div className="mes-button-row">
                            <Button variant="secondary" onClick={() => onSelectedStepsChange(mandatory)}>
                                {mandatory.length ? '仅保留必检' : '清空可选'}
                            </Button>
                            <Button variant="secondary" onClick={() => onSelectedStepsChange(candidates)}>全选候选工序</Button>
                        </div>
                        <div className="grid max-h-64 gap-1 overflow-auto" role="group" aria-label="候选重检工序">
                            {candidates.map((n) => <label key={n} className="flex min-h-11 items-center gap-2 rounded-lg border border-mes-border px-2">
                                <input type="checkbox" checked={picked.includes(n)} disabled={disabled || mandatory.includes(n)}
                                    onChange={(event) => onSelectedStepsChange(candidates.filter((item) =>
                                        item === n ? event.target.checked : picked.includes(item)))} />
                                <span>{describe(n)}</span>
                                {mandatory.includes(n) && <Badge tone="info">工艺必检</Badge>}
                            </label>)}
                        </div>
                    </>}
                    <div aria-live="polite"><InlineAlert tone="info">
                        {fqc && !picked.length
                            ? `仅重做返工工序：${describe(target)}（其余已完工工序跳过，完工后直接回到 FQC 终检队列）`
                            : `本次定向重做：${path}${skipped ? `（跳过${fqc ? '' : '中间'} ${skipped} 道已完工工序）` : ''}`}
                    </InlineAlert></div>
                </>)}
    </fieldset>;
}

export default ReworkScopePicker;

// Only a different report starts a new selection. Endpoint changes retain valid
// choices and apply the new craft baseline before the form can be submitted.
function ScopeFields(props) {
    const options = recheckOptions(props);
    const { mandatory, preset } = options;
    const context = JSON.stringify([Number(props.targetStep), Number(props.testStep), options]);
    const [selection, setSelection] = useState(() => ({
        context, scope: preset ? 'targeted' : 'full_downstream', selectedSteps: mandatory, explicitScope: false,
    }));
    const picked = pickedSteps(options, selection.selectedSteps);
    if (context !== selection.context) {
        setSelection((prev) => ({
            ...prev, context, selectedSteps: picked,
            scope: preset ? 'targeted' : prev.explicitScope ? prev.scope : 'full_downstream',
        }));
    }
    const { scope } = selection;
    return <>
        <ReworkScopePicker {...props} options={options} scope={scope} selectedSteps={picked}
            onScopeChange={(next) => setSelection((prev) => ({ ...prev, scope: next, explicitScope: true }))}
            onSelectedStepsChange={(next) => setSelection((prev) => ({ ...prev, selectedSteps: next }))} />
        <input type="hidden" name="recheck_scope" value={scope} />
        {scope === 'targeted' && picked.map((n) => <input key={n} type="hidden" name="recheck_steps" value={n} />)}
    </>;
}

export function readRecheckFields(form) {
    const scope = form.get('recheck_scope');
    if (!scope) return {};
    return { recheck_scope: scope, ...(scope === 'targeted' && { recheck_steps: form.getAll('recheck_steps').map(Number) }) };
}

export function RecheckSignatureSummary({ body, target }) {
    if (!body.recheck_scope) return null;
    const steps = [...new Set([target, ...(body.recheck_steps ?? []), body.step].filter(Boolean).map(Number))];
    return <p>{body.recheck_scope === 'full_downstream' && target && <>返工工序 {target} · </>}
        <ReworkScopeBadge work={{ ...body, recheck_steps: steps }} /></p>;
}

export function travelerReworkSteps(data) {
    const progress = new Map((data.steps ?? []).map((s) => [numberOf(s), s]));
    return (data.route?.steps ?? data.steps ?? [])
        .filter((s) => !progress.size || progress.has(numberOf(s)))
        .map((s) => ({ ...s, completed: completed(progress.get(numberOf(s)) ?? s) }));
}

export function ReworkFields({ row, mode = 'rework', report, offer, testLabel = '复测工序', disabled,
    lockTestStep = Boolean(row.id != null && row.step_no != null) }) {
    const routeSteps = row.route_steps ?? [];
    const edges = row.route_edges;
    const [test, setTest] = useState(row.step_no ?? '');
    const [target, setTarget] = useState(row.step_no ?? '');
    const testStep = mode === 'authorize_retest' ? report?.step ?? offer?.test_step : test;
    const step = routeSteps.find((s) => numberOf(s) === Number(testStep));
    const failing = lockTestStep && row.step_no != null && testStep !== '' && Number(testStep) === Number(row.step_no);
    const routing = offer?.failure_routing ?? step?.failure_routing ?? (failing ? row.failure_routing : null)
        ?? (offer?.baseline_recheck_steps && { cascade_recheck_steps: offer.baseline_recheck_steps });
    const disposition = offer ?? step?.quality_disposition ?? row.quality_disposition;
    const locked = mode === 'rework' && failing && ['route_back', 'direct_recheck'].includes(routing?.mode);
    const targetStep = mode === 'authorize_retest' ? disposition?.target_step : locked ? routing.target_step : target;
    const props = { mode, routeSteps, edges, targetStep, testStep, failureRouting: routing, disabled };
    const options = routeSteps.map((item) => ({ value: item.number, label: label(item) }));

    function stepField(name, title, value, onChange, fixed) {
        const field = { name, label: title, required: true, disabled: disabled || fixed, value: value ?? '',
            onChange: (event) => onChange(event.target.value) };
        return options.length
            ? <Select {...field} options={[{ value: '', label: '请选择工序' }, ...options]} />
            : <Input {...field} label={title + '号'} type="number" min="1" inputMode="numeric" />;
    }

    if (mode === 'authorize_retest' && disposition?.mode !== 'rework_retest') return null;
    return <>
        {mode === 'rework' && <>
            {stepField('step', '返工工序', targetStep, setTarget, locked)}
            {locked && <input type="hidden" name="step" value={targetStep} />}
            {stepField('test_step', testLabel, testStep, setTest, locked)}
            {locked && <input type="hidden" name="test_step" value={testStep} />}
        </>}
        {mode === 'fqc' && <Select name="target_step" label="返工工序" value={target} disabled={disabled}
            onChange={(event) => setTarget(event.target.value)} required
            options={[{ value: '', label: '请选择返工工序' }, ...options]} />}
        {(locked || mode === 'authorize_retest') && <p className="mes-muted">
            {Number(targetStep) === Number(testStep) ? '工艺已锁定原地复检' : '工艺已锁定回退至'} 工序 {targetStep}
        </p>}
        <ScopeFields key={`${mode}:${report?.id ?? offer?.report_id ?? ''}`} {...props} />
    </>;
}
