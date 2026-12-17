import React, { useEffect, useRef, useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Select from '../../components/ui/Select.jsx';
import { api } from '../../lib/api.js';
import { executionStages, routeErrors } from './routeGraphHelper.js';

function Simulator({ design, endpoint, onErrors, onSelect, busy, setBusy }) {
    const [options, setOptions] = useState({});
    const [result, setResult] = useState(null);
    const request = useRef(null);
    useEffect(() => () => request.current?.abort(), []);

    async function run(mode) {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        setBusy(true);
        setResult(null);
        try {
            const { data } = await api(endpoint + '/' + mode, {
                method: 'POST',
                body: { design, ...(mode === 'simulate' ? { options } : {}) },
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;
            setResult(data);
            onErrors(routeErrors(data.errors, design));
        } catch (error) {
            if (controller.signal.aborted) return;
            const errors = error.details?.errors ?? { request: [error.message] };
            setResult({ valid: false, errors });
            onErrors(routeErrors(errors, design));
        } finally {
            if (!controller.signal.aborted) setBusy(false);
        }
    }

    const stages = executionStages(result?.applicable_steps ?? []);
    const label = (id) => design.steps.find((step) => step.id === id)?.name || id;
    return <div className="rd-fields">
        {design.graph.options.length > 0 && <fieldset className="rd-fields" disabled={busy}>
            <legend>产品选配值</legend>
            {design.graph.options.map(({ id, label: name, values, selected }) => <Select key={id} label={name || id}
                value={options[id] ?? selected ?? ''} options={(values ?? []).map((value) => ({ value: value.id, label: value.label || value.id }))}
                onChange={(event) => { setOptions({ ...options, [id]: event.target.value }); setResult(null); }} />)}
        </fieldset>}
        <div className="mes-button-row">
            <Button variant="secondary" disabled={busy} onClick={() => run('validate')}>校验设计</Button>
            <Button disabled={busy} onClick={() => run('simulate')}>运行试算</Button>
        </div>
        {busy && <p role="status">正在分析工艺路线…</p>}
        {result?.valid && <InlineAlert tone="ok">{result.applicable_steps ? '试运行通过' : '设计校验通过'}</InlineAlert>}
        {result?.valid === false && <InlineAlert tone="danger" title="发现校验问题">
            <ul className="rd-fields">{routeErrors(result.errors, design).map(({ field, message, stepId }, index) =>
                <li key={field + index}>{stepId ? <Button variant="secondary" onClick={() => onSelect(stepId)}>{label(stepId)} · {message}</Button> : message}</li>)}</ul>
        </InlineAlert>}
        {result?.valid && result.applicable_steps && <>
            <h3>预计执行阶段</h3>
            {!stages.length && <p>当前选配没有适用工序。</p>}
            <ol className="rd-fields">{stages.map((stage, index) => <li key={index} className="rd-box rd-fields">
                <strong>阶段 {index + 1}{stage.length > 1 ? ' · 并行' : ''}</strong>
                {stage.map((step) => <div key={step.id} className="rd-fields">
                    <Button variant="secondary" onClick={() => onSelect(step.id)}>{step.number} · {step.name}</Button>
                    {step.actions?.flatMap(({ parallel_preassembly }) => parallel_preassembly ?? []).map((task, i) =>
                        <small key={i}>预装 · {task.label} · {task.responsible}</small>)}
                </div>)}
            </li>)}</ol>
            {result.parallel_branches?.length > 0 && <div className="rd-preview rd-fields">
                <h3>并行分支</h3>
                {result.parallel_branches.map((ids) => <p key={ids.join(',')}>{ids.map(label).join(' / ')}</p>)}
            </div>}
        </>}
    </div>;
}

export default function RouteSimulateModal({ open, onClose, ...props }) {
    const [busy, setBusy] = useState(false);
    return <AnimatedModal open={open} title="校验 / 试运行" busy={busy} onClose={onClose}>
        {open && <Simulator {...props} busy={busy} setBusy={setBusy} />}
    </AnimatedModal>;
}
