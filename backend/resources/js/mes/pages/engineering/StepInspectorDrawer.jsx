import React, { useState } from 'react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { X } from 'lucide-react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { newOperationId } from '../../lib/api.js';
import { ActionParameters, choices, moveItem, numberOrNull, OrderButtons, referenceChoices } from './InspectionSheetBuilder.jsx';

export const actionLabels = {
    inspection_sheet: '过程检验表', bind_final_sn: '贴最终 SN', material_bind: '物料扫码安装',
    unit_label_confirm: '首次贴码并回扫', device_test: '设备测试', pack_to_stock: '包装入库', dual_sign: '双签',
    instruction: '作业指导', check_item: '工序检查项', record_field: '数据记录', timed_operation: '登记开工',
    order_preparation: '工单级准备', finish_step: '扫码完工',
};

const emptyChoice = [{ value: '', label: '请选择' }];
const byStation = (rows, lineId) => rows?.filter((row) => !lineId || row.line_id === Number(lineId));

function ReferenceSelect({ rows, value, onChange, label, readOnly }) {
    const options = referenceChoices(rows);
    if (value != null && value !== '' && !options.some((option) => option.value === Number(value))) {
        options.push({ value, label: '#' + value });
    }
    return <Select label={label} value={value ?? ''} disabled={readOnly} options={[...emptyChoice, ...options]}
        onChange={(event) => onChange(numberOrNull(event.target.value))} />;
}

function WorkTask({ task, patch, stations, capabilities, requireStation, preassembly }) {
    const field = (key) => ({ value: task[key] ?? '', onChange: (event) => patch({ [key]: event.target.value }) });
    return <div className="rd-fields">
        <div className="rd-grid">
            <Input label="作业名称" maxLength={100} {...field('label')} />
            <Input label="责任岗位" maxLength={100} {...field('responsible')} />
            <ReferenceSelect label="工位" rows={stations} value={task.station} onChange={(station) => patch({ station })} />
            {!requireStation && <ReferenceSelect label="工位能力" rows={capabilities} value={task.capability_id}
                onChange={(capability_id) => patch({ capability_id })} />}
        </div>
        {preassembly && <>
            <Select label="预装供料模式" value={task.bom_mode ?? 'module'} options={choices({ module: '模块入库', expanded: '物料展开' })}
                onChange={(event) => patch({ bom_mode: event.target.value })} />
            <div className="rd-grid">
                <Input label="预装件编码" maxLength={100} {...field('item_code')} />
                <Input label="预装件版本" maxLength={80} {...field('revision')} />
                <Input label="预装数量" type="number" min="1" max="20" value={task.quantity ?? 1}
                    onChange={(event) => patch({ quantity: numberOrNull(event.target.value) })} />
            </div>
            <label className="rd-check"><input type="checkbox" checked={task.requires_quality ?? false}
                onChange={(event) => patch({ requires_quality: event.target.checked })} />预装件需要质检</label>
        </>}
    </div>;
}

function TestReportConfig({ value, onChange, readOnly }) {
    const measurements = value?.measurements ?? [];
    const patch = (changes) => onChange({ ...value, ...changes });
    return <fieldset disabled={readOnly} className="rd-fields">
        <Select label="测试报告方式" value={value?.mode ?? ''} options={choices({ '': '沿用设备结果', device: '设备上报', manual: '获准手录' })}
            onChange={(event) => {
                const mode = event.target.value;
                if (mode) patch({ mode, min_reports: value?.min_reports ?? 1 });
                else onChange(null);
            }} />
        {value?.mode && <>
            <Input label="最少报告份数" type="number" min="1" max="20" value={value.min_reports ?? 1}
                onChange={(event) => patch({ min_reports: numberOrNull(event.target.value) })} />
            {measurements.map((item, index) => {
                const field = (key) => ({ value: item[key] ?? '', onChange: (event) => {
                    patch({ measurements: measurements.map((entry, i) => i === index ? { ...entry, [key]: event.target.value } : entry) });
                } });
                return <section className="rd-box rd-fields" key={index}>
                    <Input label="测试测项标识" maxLength={100} {...field('id')} />
                    <Input label="测试测项单位" maxLength={30} {...field('unit')} />
                    <div className="rd-grid">
                        <Input label="测试下限" inputMode="decimal" {...field('min')} />
                        <Input label="测试上限" inputMode="decimal" {...field('max')} />
                    </div>
                    {!readOnly && <Button variant="ghost" onClick={() =>
                        patch({ measurements: measurements.filter((_, i) => i !== index) })}>删除测项</Button>}
                </section>;
            })}
            {!readOnly && <Button variant="secondary" disabled={measurements.length >= 50}
                onClick={() => patch({ measurements: [...measurements, { id: '' }] })}>添加测试测项</Button>}
        </>}
    </fieldset>;
}

function ActionEntry({ action, version, frozen, testReport, step, index, readOnly, stations, data, onChange, onMove, onDelete, onPresetStart }) {
    const kind = frozen?.kind ?? version?.kind;
    const parameters = frozen?.parameters ?? { ...version?.parameters, ...action.parameters };
    const patch = (changes) => onChange(changes);
    const [feeder] = action.parallel_preassembly ?? [];
    const signers = action.dual_sign ?? [];
    const supportsTasks = kind && !['order_preparation', 'unit_label_confirm'].includes(kind);
    const stock = Boolean(feeder?.item_code?.trim());
    return <section className="rd-box rd-fields">
        <header className="rd-row">
            <div><strong>{index + 1}. {frozen?.name ?? version?.name ?? '动作 #' + action.action_version_id}</strong>
                <small className="rd-code">{actionLabels[kind] ?? kind} · v{frozen?.version ?? version?.version ?? '—'}</small>
            </div>
            {!readOnly && <OrderButtons index={index} length={step.actions.length} label={'动作 ' + (index + 1)}
                onMove={onMove} onDelete={onDelete} />}
        </header>
        <ActionParameters kind={kind} value={parameters} onChange={(params) => patch({ parameters: params })} crafts={data.crafts}
            readOnly={readOnly} onPresetStart={onPresetStart} />
        {kind === 'device_test' && <TestReportConfig value={testReport ?? action.test_report}
            onChange={(test_report) => patch({ test_report })} readOnly={readOnly} />}
        {action.depends_on?.length > 0 && <small>前置动作 {action.depends_on.join('、')}</small>}
        {(supportsTasks || feeder || signers.length > 0) && <fieldset disabled={readOnly} className="rd-fields">
            <label className="rd-check"><input type="checkbox" checked={Boolean(feeder)}
                onChange={(event) => patch({ parallel_preassembly: event.target.checked ? [{ quantity: 1, bom_mode: 'module' }] : [] })} />并行预装</label>
            {feeder && <WorkTask task={feeder} stations={stock ? data.stations : stations} capabilities={data.capabilities}
                requireStation={stock} preassembly patch={(changes) => patch({ parallel_preassembly: [{ ...feeder, ...changes }] })} />}
            <label className="rd-check"><input type="checkbox" checked={signers.length > 0}
                onChange={(event) => patch({ dual_sign: event.target.checked ? [{ label: '一签' }, { label: '二签' }] : [] })} />双签</label>
            {signers.map((task, i) => <WorkTask key={i} task={task} stations={stations} capabilities={data.capabilities}
                patch={(changes) => patch({ dual_sign: signers.map((entry, signer) => signer === i ? { ...entry, ...changes } : entry) })} />)}
        </fieldset>}
    </section>;
}

function Inspector({ step, data, design, problems, readOnly, onClose, onChange, onRename, onRemove, onCondition, onSaveTemplate, onPresetStart }) {
    const reduced = useReducedMotion();
    const [binding, setBinding] = useState(step.station_id ? 'station' : 'capability');
    const [actionId, setActionId] = useState('');
    const [codeError, setCodeError] = useState('');
    const graph = design.graph;
    const frozen = data.published?.steps?.find(({ id }) => id === step.id);
    const condition = graph.conditions.find(({ step_id }) => step_id === step.id);
    const option = graph.options.find(({ id }) => id === condition?.option);
    const stations = byStation(data.stations, design.line_id);
    const patch = (changes) => onChange((current) => ({
        ...current, ...(typeof changes === 'function' ? changes(current) : changes),
    }));
    const field = (key) => ({ value: step[key] ?? '', onChange: (event) => patch({ [key]: event.target.value }) });
    const actions = data.actions ?? [];
    const addAction = () => {
        const version = actions.find(({ id }) => id === Number(actionId));
        if (!version) return;
        patch({ actions: [...step.actions, { id: 'act_' + newOperationId().replaceAll('-', ''), action_version_id: version.id }] });
        setActionId('');
    };

    return <motion.aside className="rd-inspector" aria-label="工序属性" initial={reduced ? false : { x: 24, opacity: 0 }}
        animate={{ x: 0, opacity: 1 }} exit={{ x: 24, opacity: 0 }} transition={{ duration: 0.18 }}>
        <header className="rd-panel-heading rd-row">
            <div><h2>工序属性</h2><small>{data.selected_version > 0 ? '只读快照' : step.id}</small></div>
            <Button variant="ghost" aria-label="关闭工序属性" onClick={onClose}><X size={18} /></Button>
        </header>
        <div className="rd-panel-body rd-fields">
            {problems.length > 0 && <InlineAlert tone="danger"><ul>{problems.map((problem) => <li key={problem}>{problem}</li>)}</ul></InlineAlert>}
            <fieldset disabled={readOnly} className="rd-fields">
                <Input label="工序名称" maxLength={120} {...field('name')} />
                <div className="rd-grid">
                    <Input label="工序编号" type="number" min="1" max="9999" value={step.number ?? ''}
                        onChange={(event) => patch({ number: numberOrNull(event.target.value) })} />
                    <Input label="工序代码" defaultValue={step.id} error={codeError} maxLength={40}
                        onBlur={(event) => {
                            const code = event.target.value.trim();
                            if (code === step.id) { setCodeError(''); return; }
                            if (!/^[a-z][a-z0-9_]{0,39}$/.test(code) || design.steps.some(({ id }) => id === code)) {
                                setCodeError('使用唯一代码，以小写字母开头，仅允许小写字母、数字和下划线。');
                                event.target.value = step.id;
                                return;
                            }
                            onRename(code);
                        }} />
                </div>
                <Input label="责任岗位" maxLength={100} {...field('responsible')} />
                <Select label="工序类别" options={choices({ general: '一般', important: '重要', key: '关键', special: '特殊' })}
                    {...field('class')} value={step.class ?? 'general'} />
                <ReferenceSelect label="工艺资质" rows={data.crafts} value={step.craft_id} onChange={(craft_id) => patch({ craft_id })} />
                <Select label="工位绑定方式" value={step.station_id ? 'station' : step.capability_id ? 'capability' : binding}
                    options={choices({ capability: '按工位能力映射', station: '指定具体工位' })} onChange={(event) => {
                        setBinding(event.target.value);
                        patch(event.target.value === 'station' ? { capability_id: null } : { station_id: null });
                    }} />
                {(step.station_id ? 'station' : step.capability_id ? 'capability' : binding) === 'capability'
                    ? <ReferenceSelect label="工位能力（推荐用于多产线）" rows={data.capabilities} value={step.capability_id}
                        onChange={(capability_id) => patch({ capability_id })} />
                    : <ReferenceSelect label="指定工位" rows={stations} value={step.station_id} onChange={(station_id) => patch({ station_id })} />}
                <Select label="适用选配项" value={condition?.option ?? ''} options={[{ value: '', label: '所有产品配置' },
                    ...graph.options.map(({ id, label }) => ({ value: id, label: label || id }))]}
                    onChange={(event) => {
                        const next = graph.options.find(({ id }) => id === event.target.value);
                        onCondition(next && { step_id: step.id, option: next.id, equals: next.selected ?? next.values?.[0]?.id ?? '' });
                    }} />
                {option && <Select label="适用选配值" value={condition.equals} options={(option.values ?? []).map(({ id, label }) => ({ value: id, label: label || id }))}
                    onChange={(event) => onCondition({ ...condition, equals: event.target.value })} />}
                <Input label="IPQC 巡检频率" hint="每生产 N 台巡检一次，0 表示关闭。" type="number" min="0" max="999999"
                    value={step.ipqc_every ?? 0} onChange={(event) => patch({ ipqc_every: numberOrNull(event.target.value) })} />
            </fieldset>
            <h3>动作列表</h3>
            {step.actions.map((action, index) => <ActionEntry key={action.id} {...{ action, index, step, readOnly, data, stations }}
                onPresetStart={onPresetStart}
                version={actions.find(({ id }) => id === action.action_version_id)}
                frozen={frozen?.actions?.find(({ id }) => id === action.id)}
                testReport={frozen?.test_report}
                onChange={(changes) => patch((current) => ({ actions: current.actions.map((item) =>
                    item.id === action.id ? { ...item, ...changes } : item) }))}
                onMove={(to) => patch({ actions: moveItem(step.actions, index, to) })}
                onDelete={() => patch({ actions: step.actions.filter(({ id }) => id !== action.id) })} />)}
            {!readOnly && <>
                <div className="rd-row">
                    <Select label="标准动作版本" value={actionId} onChange={(event) => setActionId(event.target.value)}
                        options={[...emptyChoice, ...actions.map(({ id, name, code, version, kind }) => ({
                            value: id, label: [name, code, 'v' + version, actionLabels[kind] ?? kind].join(' · '),
                        }))]} />
                    <Button variant="secondary" disabled={!actionId || step.actions.length >= 24} onClick={addAction}>添加动作</Button>
                </div>
                <Button variant="secondary" disabled={!step.actions.length || !step.name?.trim()} onClick={() => onSaveTemplate(step)}>保存为工序模板</Button>
                <Button variant="danger" onClick={onRemove}>删除工序</Button>
            </>}
        </div>
    </motion.aside>;
}

export default function StepInspectorDrawer({ step, ...props }) {
    return <AnimatePresence mode="wait">{step && <Inspector key={step.id} step={step} {...props} />}</AnimatePresence>;
}
