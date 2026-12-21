import React, { useEffect, useState } from 'react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { Plus, Trash2, X } from 'lucide-react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { newOperationId } from '../../lib/api.js';
import { ActionParameters, choices, IntegerInput, moveItem, numberOrNull, OrderButtons, referenceChoices } from './InspectionSheetBuilder.jsx';
import { upstreamSteps } from './routeGraphHelper.js';
import RouteSopMediaSection from './RouteSopMediaSection.jsx';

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
            {!requireStation && <ReferenceSelect label="工位设备能力（匹配产线工位）" rows={capabilities} value={task.capability_id}
                onChange={(capability_id) => patch({ capability_id })} />}
        </div>
        {preassembly && <>
            <Select label="预装供料模式" value={task.bom_mode ?? 'module'} options={choices({ module: '模块入库', expanded: '物料展开' })}
                onChange={(event) => patch({ bom_mode: event.target.value })} />
            <div className="rd-grid">
                <Input label="预装件编码" maxLength={100} {...field('item_code')} />
                <Input label="预装件版本" maxLength={80} {...field('revision')} />
                <IntegerInput label="预装数量" min={1} max={20} value={task.quantity ?? 1}
                    onChange={(quantity) => patch({ quantity })} />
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
            <IntegerInput label="最少报告份数" min={1} max={20} value={value.min_reports ?? 1}
                onChange={(min_reports) => patch({ min_reports })} />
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
            readOnly={readOnly} presets={data.inspection_presets} onPresetStart={onPresetStart} />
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

const omitEmpty = (obj, key, value) => {
    const empty = value == null || value === '' || (Array.isArray(value) && value.length === 0);
    if (empty) {
        const next = { ...obj };
        delete next[key];
        return next;
    }
    return { ...obj, [key]: value };
};

function ConditionEditor({ step, graph, condition, onCondition }) {
    const options = graph.options ?? [];
    if (!options.length) return condition ? <div className="rd-fields">
        <small>原选配项已删除，请移除失效条件。</small>
        <Button variant="danger" onClick={() => onCondition(null)}>移除此条件</Button>
    </div> : null;
    const isMulti = Boolean(condition?.rules);
    const rules = isMulti ? condition.rules
        : condition?.option ? [{ option: condition.option, operator: 'eq', equals: condition.equals }] : [];
    const optMap = new Map(options.map((entry) => [entry.id, entry]));

    function applyRules(nextRules, nextMatch = condition?.match ?? 'all') {
        const valid = nextRules.filter((rule) => rule.option && rule.equals);
        if (!valid.length) {
            onCondition(null);
            return;
        }
        if (valid.length === 1 && (valid[0].operator ?? 'eq') === 'eq' && nextMatch === 'all') {
            onCondition({ step_id: step.id, option: valid[0].option, equals: valid[0].equals });
            return;
        }
        onCondition({
            step_id: step.id,
            match: nextMatch,
            rules: valid.map((rule) => ({ option: rule.option, equals: rule.equals, operator: rule.operator ?? 'eq' })),
        });
    }

    if (!isMulti && rules.length <= 1) {
        const currentOption = optMap.get(condition?.option);
        return <div className="rd-fields">
            <Select label="适用选配项" value={condition?.option ?? ''} options={[{ value: '', label: '所有产品配置' },
                ...options.map(({ id, label }) => ({ value: id, label: label || id }))]}
                onChange={(event) => {
                    const next = optMap.get(event.target.value);
                    onCondition(next ? { step_id: step.id, option: next.id, equals: next.selected ?? next.values?.[0]?.id ?? '' } : null);
                }} />
            {condition && !currentOption && <Button variant="danger" onClick={() => onCondition(null)}>移除此条件</Button>}
            {currentOption && <div className="rd-row">
                <Select label="适用选配值" value={condition.equals}
                    options={(currentOption.values ?? []).map(({ id, label }) => ({ value: id, label: label || id }))}
                    onChange={(event) => onCondition({ ...condition, equals: event.target.value })} />
                <Button variant="ghost" onClick={() => onCondition({
                    step_id: step.id, match: 'all', rules: [{ option: condition.option, operator: 'eq', equals: condition.equals }],
                })}>升级多条件</Button>
            </div>}
        </div>;
    }

    return <details className="rd-box rd-fields" open>
        <summary>多条件选配规则（{rules.length} 条）</summary>
        <Select label="条件匹配方式" value={condition?.match ?? 'all'}
            options={choices({ all: '同时满足以下全部条件 (AND)', any: '满足以下任一条件即可 (OR)' })}
            onChange={(event) => applyRules(rules, event.target.value)} />
        {rules.map((rule, index) => {
            const opt = optMap.get(rule.option) ?? options[0];
            const updateRule = (changes) => applyRules(rules.map((entry, idx) => idx === index ? { ...entry, ...changes } : entry));
            return <div key={index} className="rd-box rd-fields">
                <Select label={'选配项 #' + (index + 1)} value={rule.option}
                    options={options.map(({ id, label }) => ({ value: id, label: label || id }))}
                    onChange={(event) => {
                        const nextOpt = optMap.get(event.target.value);
                        updateRule({ option: event.target.value, equals: nextOpt?.selected ?? nextOpt?.values?.[0]?.id ?? '' });
                    }} />
                <div className="rd-grid">
                    <Select label="判断" value={rule.operator ?? 'eq'} options={choices({ eq: '等于', neq: '不等于' })}
                        onChange={(event) => updateRule({ operator: event.target.value })} />
                    <Select label="选配值" value={rule.equals}
                        options={(opt?.values ?? []).map(({ id, label }) => ({ value: id, label: label || id }))}
                        onChange={(event) => updateRule({ equals: event.target.value })} />
                </div>
                <Button variant="ghost" onClick={() => applyRules(rules.filter((_, idx) => idx !== index))}>移除此条件</Button>
            </div>;
        })}
        <Button variant="secondary" disabled={rules.length >= 12 || !options.length} onClick={() => {
            const first = options[0];
            applyRules([...rules, { option: first.id, operator: 'eq', equals: first.selected ?? first.values?.[0]?.id ?? '' }]);
        }}><Plus size={14} />增加一条规则</Button>
    </details>;
}

function StringListEditor({ label, items = [], onChange, placeholder, quickItems = [], addLabel = '添加' }) {
    const [draft, setDraft] = useState('');
    const add = (value) => {
        const cleaned = value.trim();
        if (!cleaned || items.includes(cleaned)) return;
        onChange([...items, cleaned]);
        setDraft('');
    };
    return <div className="rd-fields">
        <span className="text-sm font-medium">{label}</span>
        {items.length > 0 && <div className="flex flex-wrap gap-1">
            {items.map((entry) => <span key={entry} className="rd-pill rd-pill--teal">
                {entry}
                <button type="button" aria-label={`移除 ${entry}`} onClick={() => onChange(items.filter((item) => item !== entry))}>×</button>
            </span>)}
        </div>}
        <div className="rd-row">
            <Input aria-label={label} placeholder={placeholder} maxLength={80} value={draft}
                onChange={(event) => setDraft(event.target.value)}
                onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); add(draft); } }} />
            <Button variant="secondary" disabled={!draft.trim()} onClick={() => add(draft)}>{addLabel}</Button>
        </div>
        {quickItems.length > 0 && <div className="mes-button-row">
            {quickItems.map((quick) => <Button key={quick} variant="ghost" disabled={items.includes(quick)} onClick={() => add(quick)}>+ {quick}</Button>)}
        </div>}
    </div>;
}

function Inspector({ step, revisionId, data, design, problems, readOnly, busy, onClose, onChange, onRename, onRemove, onCondition, onSaveTemplate, onPresetStart }) {
    const reduced = useReducedMotion();
    const assignedBinding = step.capability_id ? 'capability' : step.station_id ? 'station' : null;
    const [emptyBinding, setEmptyBinding] = useState(assignedBinding ?? 'capability');
    const binding = assignedBinding ?? emptyBinding;
    useEffect(() => {
        setEmptyBinding(step.capability_id ? 'capability' : step.station_id ? 'station' : 'capability');
    }, [step.id]);
    const [actionId, setActionId] = useState('');
    const [codeError, setCodeError] = useState('');
    const graph = design.graph;
    const frozen = data.published?.steps?.find(({ id }) => id === step.id);
    const condition = graph.conditions.find(({ step_id }) => step_id === step.id);
    const stations = byStation(data.stations, design.line_id);
    const patch = (changes) => onChange((current) => ({
        ...current, ...(typeof changes === 'function' ? changes(current) : changes),
    }));
    const patchClean = (key, value) => onChange((current) => omitEmpty(current, key, value));
    const field = (key) => ({ value: step[key] ?? '', onChange: (event) => patch({ [key]: event.target.value }) });
    const actions = data.actions ?? [];
    const addAction = () => {
        const version = actions.find(({ id }) => id === Number(actionId));
        if (!version) return;
        patch({ actions: [...step.actions, { id: 'act_' + newOperationId().replaceAll('-', ''), action_version_id: version.id }] });
        setActionId('');
    };
    const kindOf = (action) => action.kind ?? actions.find(({ id }) => id === action.action_version_id)?.kind;
    const canRoute = (list) => list.some((action) => ['inspection_sheet', 'check_item', 'device_test'].includes(kindOf(action)));
    const upstream = upstreamSteps(graph.edges, step.id);
    const label = design.steps.find((row) => row.actions.some((action) => kindOf(action) === 'unit_label_confirm'));
    const priorSteps = design.steps.filter((row) => upstream.has(row.id)
        && !row.actions.some((action) => kindOf(action) === 'order_preparation')
        && (!label || upstreamSteps(graph.edges, row.id).has(label.id)));
    const tools = step.tools ?? [];
    const consumables = step.consumables ?? [];
    const failureRouting = step.failure_routing;
    const target = failureRouting?.target_step_id;
    const cascadeSteps = design.steps.filter(({ id }) => id === step.id || (upstream.has(id)
        && (id === target || upstreamSteps(graph.edges, id).has(target))));

    return <motion.aside className="rd-inspector" aria-label="工序属性" initial={reduced ? false : { x: 24, opacity: 0 }}
        animate={{ x: 0, opacity: 1 }} exit={{ x: 24, opacity: 0 }} transition={{ duration: 0.18 }}>
        <header className="rd-panel-heading rd-row">
            <div><h2>工序属性</h2><small>{data.selected_version > 0 ? '只读快照' : step.id}</small></div>
            <Button variant="ghost" aria-label="关闭工序属性" disabled={busy} onClick={onClose}><X size={18} /></Button>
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
                <ReferenceSelect label="所需人员小能力（作业技能，可选）" rows={data.crafts} value={step.craft_id} onChange={(craft_id) => patch({ craft_id })} />
                <p className="mes-muted">留空则本产线作业员均可轮岗上机；指定后仅具备该小能力的员工可操作此工序。</p>
                <Select label="工位绑定方式" value={binding}
                    options={choices({ capability: '按工位设备能力映射', station: '指定具体工位' })} onChange={(event) => {
                        setEmptyBinding(event.target.value);
                        patch(event.target.value === 'station' ? { capability_id: null } : { station_id: null });
                    }} />
                <p className="mes-muted">产线仅固定单个工位执行时选「指定具体工位」；多个同能力工位并行分流时选「按工位设备能力映射」。</p>
                {binding === 'capability'
                    ? <ReferenceSelect label="工位设备能力（匹配产线工位）" rows={data.capabilities} value={step.capability_id}
                        onChange={(capability_id) => { setEmptyBinding('capability'); patch({ capability_id, station_id: null }); }} />
                    : <ReferenceSelect label="指定工位" rows={stations} value={step.station_id}
                        onChange={(station_id) => { setEmptyBinding('station'); patch({ station_id, capability_id: null }); }} />}
                <div className="rd-grid">
                    <Select label="生产阶段" value={step.stage ?? 'online'}
                        options={choices({ online: '在线组装', offline: '离线预装' })}
                        onChange={(event) => patchClean('stage', event.target.value === 'online' ? null : event.target.value)} />
                    <Select label="前置汇聚方式" value={step.join_mode ?? 'all'}
                        options={choices({ all: '全部前置完工', any: '任一前置完工 (OR)' })}
                        onChange={(event) => patchClean('join_mode', event.target.value === 'all' ? null : event.target.value)} />
                </div>
                <ConditionEditor step={step} graph={graph} condition={condition} onCondition={onCondition} />
                <IntegerInput label="IPQC 巡检频率" hint="每生产 N 台巡检一次，0 表示关闭按台数抽检。" min={0} max={999999}
                    value={step.ipqc_every ?? 0} onChange={(ipqc_every) => patch({ ipqc_every })} />
                <label className="mes-field">
                    <input type="checkbox" disabled={readOnly} checked={Boolean(step.ipqc_daily_first)}
                        onChange={(event) => patch({ ipqc_daily_first: event.target.checked })} />
                    每日首件必检
                </label>
                <p className="mes-muted">按工厂自然日判断，同一工单在该工序每天首台须通过 IPQC 才能过站。可单独开启，也可与每 N 台抽检组合。</p>

                <details className="rd-box rd-fields">
                    <summary><strong>富图文 SOP、工具与辅料</strong></summary>
                    <label className="mes-field">安全注意事项<textarea className="mes-input" rows="2" maxLength={2000}
                        value={step.safety_notes ?? ''} onChange={(event) => patchClean('safety_notes', event.target.value)}
                        placeholder="如 高压测试需双人协同，严禁带电触碰端子" /></label>
                    <StringListEditor label="防护用品 (PPE)" items={step.ppe ?? []}
                        onChange={(list) => patchClean('ppe', list)}
                        quickItems={['绝缘手套', '安全帽', '防砸鞋', '护目镜']} placeholder="如 绝缘鞋" />
                    <div className="rd-fields">
                        <span className="text-sm font-medium">工装与扭矩工具</span>
                        {tools.map((tool, idx) => <div key={idx} className="rd-box rd-fields">
                            <div className="rd-grid">
                                <Input label="工具名称" maxLength={100} value={tool.name ?? ''}
                                    onChange={(e) => patchClean('tools', tools.map((t, i) => i === idx ? { ...t, name: e.target.value } : t))} />
                                <Input label="型号 / 规格" maxLength={100} value={tool.model ?? ''}
                                    onChange={(e) => patchClean('tools', tools.map((t, i) => i === idx ? omitEmpty(t, 'model', e.target.value) : t))} />
                            </div>
                            <div className="rd-row">
                                <IntegerInput label="数量" min={1} max={999} value={tool.quantity ?? 1}
                                    onChange={(quantity) => patchClean('tools', tools.map((t, i) => i === idx ? { ...t, quantity } : t))} />
                                <Button variant="ghost" onClick={() => patchClean('tools', tools.filter((_, i) => i !== idx))}><Trash2 size={14} />删除</Button>
                            </div>
                        </div>)}
                        <Button variant="secondary" disabled={tools.length >= 30}
                            onClick={() => patchClean('tools', [...tools, { name: '', quantity: 1 }])}>添加工具</Button>
                    </div>
                    <div className="rd-fields">
                        <span className="text-sm font-medium">辅料清单</span>
                        <p className="mes-muted text-sm">此处仅作工位 SOP 文本指导展示，不触发仓库发料与线边仓扣账；需走领料及完工倒冲的一般件请在左侧「BOM 分配」或产品主数据「管理 BOM」中配置。</p>
                        {consumables.map((item, idx) => <div key={idx} className="rd-box rd-fields">
                            <div className="rd-grid">
                                <Input label="辅料名称" maxLength={120} value={item.name ?? ''}
                                    onChange={(e) => patchClean('consumables', consumables.map((c, i) => i === idx ? { ...c, name: e.target.value } : c))} />
                                <Input label="辅料编码（可选）" maxLength={80} value={item.code ?? ''}
                                    onChange={(e) => patchClean('consumables', consumables.map((c, i) => i === idx ? omitEmpty(c, 'code', e.target.value) : c))} />
                            </div>
                            <div className="rd-row">
                                <Input label="用量说明" maxLength={80} value={item.qty_note ?? ''} placeholder="如 按需 / 2 ml"
                                    onChange={(e) => patchClean('consumables', consumables.map((c, i) => i === idx ? omitEmpty(c, 'qty_note', e.target.value) : c))} />
                                <Button variant="ghost" onClick={() => patchClean('consumables', consumables.filter((_, i) => i !== idx))}><Trash2 size={14} />删除</Button>
                            </div>
                        </div>)}
                        <Button variant="secondary" disabled={consumables.length >= 40}
                            onClick={() => patchClean('consumables', [...consumables, { name: '' }])}>添加辅料</Button>
                    </div>
                    <RouteSopMediaSection revisionId={revisionId} stepId={step.id} selectedIds={step.sop_media_ids ?? []}
                        readOnly={readOnly} onChangeIds={(next) => onChange((current) => omitEmpty(
                            current,
                            'sop_media_ids',
                            typeof next === 'function' ? next(current.sop_media_ids ?? []) : next,
                        ))} />
                </details>

                <details className="rd-box rd-fields">
                    <summary><strong>安全定岗与持证门禁</strong></summary>
                    <div className="rd-grid">
                        <IntegerInput label="最少上岗人数（双人监护设为 2）" min={1} max={10}
                            value={step.min_operators ?? 1} onChange={(count) => patchClean('min_operators', count === 1 ? null : count)} />
                        <Input label="岗位定编人数（可选）" type="number" min="1" max="50"
                            value={step.role_headcount ?? ''}
                            onChange={(e) => {
                                const count = numberOrNull(e.target.value);
                                patchClean('role_headcount', !Number.isFinite(count) || count <= 0 ? null : Math.trunc(count));
                            }} />
                    </div>
                    <StringListEditor label="上岗必持资质证书" items={step.required_certifications ?? []}
                        onChange={(list) => patchClean('required_certifications', list)}
                        quickItems={['电工证', '焊工证', '行车工证']} placeholder="如 电工证" />
                    <StringListEditor label="可交叉顶岗工位（可选）" items={step.cross_role_stations ?? []}
                        onChange={(list) => patchClean('cross_role_stations', list)} placeholder="如 管路预装岗" />
                </details>

                {step.quality_disposition?.mode === 'rework_retest' && <Select label="返工后复测的返工工序"
                    value={step.quality_disposition.target_step_id ?? ''}
                    options={[{ value: '', label: '请选择返工工序' }, ...priorSteps
                        .filter((row) => !row.actions.some((action) => ['device_test', 'pack_to_stock'].includes(kindOf(action))))
                        .map((row) => ({ value: row.id, label: `${row.number} · ${row.name || row.id}` }))]}
                    onChange={(event) => patch({ quality_disposition: {
                        ...step.quality_disposition, target_step_id: event.target.value || null,
                    } })} />}
                {canRoute(frozen?.actions ?? step.actions) && <details className="rd-box rd-fields">
                    <summary><strong>NG 异常流转与级联重检</strong></summary>
                    <Select label="NG 触发后处置路由" value={failureRouting?.mode ?? ''}
                        options={[...choices({ '': '默认（冻结待质量处理）', quality_review: '进入质量评审冻结', direct_recheck: '原位复检关闭' }),
                            { value: 'route_back', label: '回退到指定前置工序', disabled: !priorSteps.length }]}
                        onChange={(event) => {
                            const mode = event.target.value;
                            if (!mode) { patchClean('failure_routing', null); return; }
                            patchClean('failure_routing', {
                                ...(failureRouting ?? {}),
                                mode,
                                ...(mode === 'route_back' ? {} : { target_step_id: undefined, cascade_recheck_step_ids: undefined }),
                            });
                        }} />
                    {failureRouting?.mode === 'route_back' && (
                        <Select label="回退目标工序" value={failureRouting.target_step_id ?? ''}
                            options={[{ value: '', label: '请选择目标工序' }, ...priorSteps.map((s) => ({ value: s.id, label: `${s.number} · ${s.name || s.id}` }))]}
                            onChange={(e) => {
                                const id = e.target.value;
                                const retained = failureRouting.cascade_recheck_step_ids?.filter((key) =>
                                    key === step.id || key === id || upstreamSteps(graph.edges, key).has(id));
                                patchClean('failure_routing', omitEmpty({ ...failureRouting, cascade_recheck_step_ids: retained }, 'target_step_id', id));
                            }} />
                    )}
                    {failureRouting && <>
                        {failureRouting.mode === 'route_back' && <div className="rd-fields">
                            <span className="text-sm font-medium">联动失效重检工序</span>
                            <p className="mes-muted text-sm">配置后，质量发起返工默认走「定向重检」，仅作废返工工序、复检工序及此处勾选的必检工序（质量可额外加选，不可取消工艺必检项）；不勾时默认全下游重做。</p>
                            {cascadeSteps.map((other) => {
                                const selectedList = failureRouting.cascade_recheck_step_ids ?? [];
                                const checked = selectedList.includes(other.id);
                                return <label key={other.id} className="rd-check">
                                    <input type="checkbox" checked={checked} disabled={!checked && selectedList.length >= 20} onChange={(e) => {
                                        const nextList = e.target.checked ? [...selectedList, other.id] : selectedList.filter((id) => id !== other.id);
                                        patchClean('failure_routing', omitEmpty(failureRouting, 'cascade_recheck_step_ids', nextList));
                                    }} />{other.number} · {other.name || other.id}
                                </label>;
                            })}
                        </div>}
                        <label className="rd-check">
                            <input type="checkbox" checked={Boolean(failureRouting.allow_concession)}
                                onChange={(e) => patchClean('failure_routing', { ...failureRouting, allow_concession: e.target.checked })} />
                            允许主管/质量凭证受控让步放行（需写审批单号）
                        </label>
                    </>}
                </details>}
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
                onDelete={() => {
                    const remaining = step.actions.filter(({ id }) => id !== action.id);
                    patch({ actions: remaining, ...(!canRoute(remaining) && { failure_routing: undefined }) });
                }} />)}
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
