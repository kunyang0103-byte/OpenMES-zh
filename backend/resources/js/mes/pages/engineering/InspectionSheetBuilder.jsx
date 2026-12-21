import React, { useEffect, useState } from 'react';
import { ArrowDown, ArrowUp, Camera, Trash2, Zap } from 'lucide-react';
import Button from '../../components/ui/Button.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { newOperationId } from '../../lib/api.js';
import { verdictFor } from '../terminal/inspectionState.js';

const types = { numeric: '数值公差', boolean: '合格判定', enum: '枚举选项', text: '文本记录' };
const photos = { none: '不需要', optional: '可选', required: '必传照片', required_on_ng: 'NG时必传' };
const signatures = { none: '无', self: '仅自检', mutual: '仅互检', both: '自检+互检' };

export const choices = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
export const referenceChoices = (rows = []) => rows.map(({ id, code, name }) => ({
    value: id, label: [code, name].filter(Boolean).join(' · '),
}));
export const numberOrNull = (value) => value === '' ? null : Number(value);

// A partially typed integer belongs to the input, not to the saved design.
export function IntegerInput({ value, onChange, min, max, ...props }) {
    const [partial, setPartial] = useState(null);
    return <Input {...props} type="number" min={min} max={max} value={partial ?? value ?? ''}
        onBlur={() => setPartial(null)} onChange={(event) => {
            const raw = event.target.value;
            const number = event.target.valueAsNumber;
            if (raw === '' || !Number.isInteger(number) || number < min || number > max) {
                setPartial(raw);
                return;
            }
            setPartial(null);
            onChange(number);
        }} />;
}

export function moveItem(items, from, to) {
    const next = [...items];
    next.splice(to, 0, ...next.splice(from, 1));
    return next;
}

export function OrderButtons({ index, length, onMove, onDelete, label }) {
    return <div className="mes-button-row">
        <Button variant="ghost" title="上移" aria-label={'上移' + label} disabled={index === 0} onClick={() => onMove(index - 1)}><ArrowUp size={16} /></Button>
        <Button variant="ghost" title="下移" aria-label={'下移' + label} disabled={index === length - 1} onClick={() => onMove(index + 1)}><ArrowDown size={16} /></Button>
        <Button variant="ghost" title="删除" aria-label={'删除' + label} onClick={onDelete}><Trash2 size={16} /></Button>
    </div>;
}

function EnumEditor({ item, onChange }) {
    const options = (item.options ?? []).map((entry) => entry ?? '');
    const accepted = (item.ok_values ?? []).map((entry) => entry ?? '').filter((entry) => entry.trim());
    return <div className="rd-fields">
        {options.map((option, index) => (
            <div className="rd-row" key={index}>
                <Input label={'选项 ' + (index + 1)} value={option} maxLength={200} onChange={(event) => {
                    const value = event.target.value;
                    onChange({ options: options.map((entry, i) => i === index ? value : entry),
                        ok_values: accepted.map((entry) => entry === option ? value : entry).filter((entry) => entry.trim()) });
                }} />
                <label className="rd-check"><input type="checkbox" checked={Boolean(option.trim()) && accepted.includes(option)} disabled={!option.trim()}
                    onChange={(event) => onChange({ ok_values: event.target.checked
                        ? [...accepted, option] : accepted.filter((entry) => entry !== option) })} />判为合格</label>
                <Button variant="ghost" onClick={() => onChange({ options: options.filter((_, i) => i !== index),
                    ok_values: accepted.filter((entry) => entry !== option) })}>删除选项</Button>
            </div>
        ))}
        <Button variant="secondary" disabled={options.length >= 100} onClick={() => onChange({ options: [...options, ''] })}>添加枚举选项</Button>
    </div>;
}

const cleanOptionalField = (item, key, value) => {
    const trimmed = typeof value === 'string' ? value.trim() : value;
    if (trimmed === '' || trimmed == null) {
        const next = { ...item };
        delete next[key];
        return next;
    }
    return { ...item, [key]: value };
};

const cleanBooleanFlag = (obj, key, checked, defaultValue = false) => {
    if (Boolean(checked) === defaultValue) {
        const next = { ...obj };
        delete next[key];
        return next;
    }
    return { ...obj, [key]: checked };
};

function hasNominalBoundsConflict(item) {
    // Limits and nominal values allow six decimal places regardless of measurement precision.
    return verdictFor({ ...item, precision: 6 }, item.nominal) === 'ng';
}

function numericBoundsText(item) {
    const loOp = item.min_inclusive === false ? '>' : '≥';
    const hiOp = item.max_inclusive === false ? '<' : '≤';
    const hasMin = item.min != null && String(item.min) !== '';
    const hasMax = item.max != null && String(item.max) !== '';
    const nomTol = item.nominal != null && item.tolerance != null && String(item.nominal) !== '' && String(item.tolerance) !== ''
        ? `${item.nominal} ± ${item.tolerance}` : '';
    const range = hasMin && hasMax
        ? `${loOp} ${item.min} 且 ${hiOp} ${item.max}`
        : hasMin ? `${loOp} ${item.min}` : hasMax ? `${hiOp} ${item.max}` : '';
    return [range, nomTol && `(${nomTol})`].filter(Boolean).join(' ');
}

function SheetPreview({ sheet }) {
    return <section className="rd-preview rd-fields" aria-label="工位预览">
        <h3>工位预览</h3>
        <strong>{sheet.title || '过程检验表'}</strong>
        {sheet.items?.map((item, index) => {
            const bounds = item.type === 'numeric' ? numericBoundsText(item) : '';
            return <div className="rd-fields" key={item.id}>
                <label>
                    {index + 1}. {item.label || '检验项'} {item.required && <span aria-label="必填">*</span>}
                    {item.ipqc_verify && <small className="rd-pill rd-pill--teal"> IPQC专检</small>}
                </label>
                {item.type === 'boolean' && <div className="mes-button-row"><Button variant="secondary" disabled>合格</Button><Button variant="secondary" disabled>不合格</Button></div>}
                {item.type === 'enum' && <Select aria-label={item.label || '枚举值'} disabled options={[{ value: '', label: '请选择' }, ...(item.options ?? []).map((label, i) => ({ value: i, label }))]} />}
                {['numeric', 'text'].includes(item.type) && <Input aria-label={item.label || '结果'} disabled
                    placeholder={item.type === 'numeric' ? '输入测量值 ' + (item.unit ?? '') : '输入记录'} />}
                {bounds && <small>公差 {bounds} {item.unit}</small>}
                {(item.category || item.standard || item.method) && (
                    <small className="mes-muted">{[item.category, item.standard, item.method].filter(Boolean).join(' · ')}</small>
                )}
                {item.photo_policy && item.photo_policy !== 'none' &&
                    <span className="rd-inline"><Camera size={16} />{photos[item.photo_policy]}</span>}
            </div>;
        })}
        {['self', 'both'].includes(sheet.sign_policy) && <span>自检签名 · {sheet.self_role || '操作员'}</span>}
        {['mutual', 'both'].includes(sheet.sign_policy) && <span>互检签名 · {sheet.mutual_role || '互检人员'}{sheet.mutual_reauth ? ' · 需重新认证' : ''}</span>}
        {sheet.supervisor_sign && <span>主管三级签认 · 生产主管</span>}
    </section>;
}

export default function InspectionSheetBuilder({ value = {}, onChange, readOnly = false, crafts = [], presets = [], onPresetStart }) {
    const [chosenPreset, setChosenPreset] = useState('');
    const [pending, setPending] = useState(null);
    useEffect(() => {
        if (pending) return onPresetStart?.();
    }, [pending, onPresetStart]);
    const items = value.items ?? [];
    const patch = (changes) => onChange({ ...value, ...changes });
    const setItem = (index, item) => patch({ items: items.map((entry, i) => i === index ? item : entry) });
    const field = (key) => ({ value: value[key] ?? '', onChange: (event) => patch({ [key]: event.target.value }) });

    function loadPreset(id) {
        const preset = presets.find((row) => row.id === id);
        if (!preset || readOnly) return;
        if (Object.keys(value).length) setPending(preset);
        else onChange(preset.parameters);
    }

    return <div className="rd-fields">
        {!readOnly && presets.length > 0 && <div className="rd-fields">
            {presets.some(({ id }) => id === 'water_refill_unit') &&
                <Button variant="secondary" onClick={() => loadPreset('water_refill_unit')} className="rd-preset">
                    <Zap size={16} />载入「补水单元安装」样板（4 颗螺丝+感应器+拍照+自互检）
                </Button>}
            <div className="rd-row">
                <Select aria-label="更多巡检样板库" value={chosenPreset} onChange={(event) => setChosenPreset(event.target.value)}
                    options={[
                        { value: '', label: '选择巡检样板（水冷 / CDU 等）' },
                        ...presets.map((preset) => ({ value: preset.id, label: preset.name })),
                    ]} />
                <Button variant="secondary" disabled={!chosenPreset} onClick={() => loadPreset(chosenPreset)}>应用样板</Button>
            </div>
        </div>}
        <ConfirmDialog open={Boolean(pending)} title="覆盖当前检验表？" confirmLabel="确认覆盖" destructive
            onCancel={() => setPending(null)} onConfirm={() => {
                if (!readOnly) onChange(pending.parameters);
                setPending(null);
            }}>样板「{pending?.name}」将替换现有检验项、判定标准及签名设置。</ConfirmDialog>
        <fieldset disabled={readOnly} className="rd-fields">
            <Input label="检验表标题" maxLength={120} {...field('title')} />
            {items.map((item, index) => {
                const update = (changes) => setItem(index, { ...item, ...changes });
                const itemField = (key) => ({ value: item[key] ?? '', onChange: (event) => update({ [key]: event.target.value }) });
                const itemOptField = (key) => ({
                    value: item[key] ?? '',
                    onChange: (event) => setItem(index, cleanOptionalField(item, key, event.target.value)),
                });
                return <section className="rd-box rd-fields" key={item.id}>
                    <header className="rd-row">
                        <div><strong>检验项 {index + 1}</strong><small className="rd-code">{item.id}</small></div>
                        {!readOnly && <OrderButtons index={index} length={items.length} label={'检验项 ' + (index + 1)}
                            onMove={(to) => patch({ items: moveItem(items, index, to) })}
                            onDelete={() => patch({ items: items.filter((_, i) => i !== index) })} />}
                    </header>
                    <Input label="检验项名称" maxLength={200} {...itemField('label')} />
                    <div className="rd-grid">
                        <Select label="检验项类型" value={item.type} options={choices(types)} onChange={(event) => {
                            const type = event.target.value;
                            const { min, max, min_inclusive, max_inclusive, nominal, tolerance, precision, unit, options, ok_values, ...base } = item;
                            setItem(index, {
                                ...base, type,
                                ...(type === 'numeric' ? { precision: 6 } : {}),
                            });
                        }} />
                        <Select label="拍照要求" value={item.photo_policy ?? 'none'} options={choices(photos)}
                            onChange={(event) => update({ photo_policy: event.target.value })} />
                    </div>
                    {item.type === 'numeric' && <>
                        <div className="rd-grid">
                            <Input label="下限" inputMode="decimal" {...itemOptField('min')} />
                            <Input label="上限" inputMode="decimal" {...itemOptField('max')} />
                            <Input label="标称值（可选）" inputMode="decimal" {...itemOptField('nominal')} />
                            <Input label="公差 ±（可选）" inputMode="decimal" {...itemOptField('tolerance')} />
                            <Input label="单位" maxLength={32} {...itemOptField('unit')} />
                            <IntegerInput label="小数位数" min={0} max={6} value={item.precision ?? 6}
                                onChange={(precision) => update({ precision })} />
                        </div>
                        <div className="rd-row">
                            <label className="rd-check"><input type="checkbox" checked={item.min_inclusive !== false}
                                onChange={(event) => setItem(index, cleanBooleanFlag(item, 'min_inclusive', event.target.checked, true))} />含下限 ≥（不勾为 &gt;）</label>
                            <label className="rd-check"><input type="checkbox" checked={item.max_inclusive !== false}
                                onChange={(event) => setItem(index, cleanBooleanFlag(item, 'max_inclusive', event.target.checked, true))} />含上限 ≤（不勾为 &lt;）</label>
                        </div>
                        {hasNominalBoundsConflict(item) && <InlineAlert tone="warning" role="alert" actions={
                            !readOnly && <Button variant="secondary" onClick={() => {
                                const { nominal, tolerance, ...rest } = item;
                                setItem(index, rest);
                            }}>清除标称值与公差</Button>
                        }>标称值超出当前上下限范围，请在发布前调整或清除标称值与公差。</InlineAlert>}
                    </>}
                    {item.type === 'enum' && <EnumEditor item={item} onChange={update} />}
                    <details className="rd-fields">
                        <summary className="text-xs mes-muted">过程分类、检验标准与方法</summary>
                        <div className="rd-grid">
                            <Input label="过程分类" maxLength={100} placeholder="如 电气安规" {...itemOptField('category')} />
                            <Input label="检验方法 / 量具" maxLength={200} placeholder="如 安规测试仪" {...itemOptField('method')} />
                        </div>
                        <Input label="检验标准描述" maxLength={500} placeholder="如 500V DC 绝缘电阻 > 2 MΩ" {...itemOptField('standard')} />
                    </details>
                    <div className="rd-row">
                        <label className="rd-check"><input type="checkbox" checked={item.required ?? true}
                            onChange={(event) => update({ required: event.target.checked })} />必填</label>
                        <label className="rd-check"><input type="checkbox" checked={Boolean(item.ipqc_verify)}
                            onChange={(event) => setItem(index, cleanBooleanFlag(item, 'ipqc_verify', event.target.checked, false))} />需 IPQC 专检复核</label>
                    </div>
                    {!!item.sign_policy && item.sign_policy !== 'none' &&
                        <Select label="遗留单项签名策略（建议改为无）" options={choices(signatures)} {...itemField('sign_policy')} />}
                </section>;
            })}
            {!readOnly && <Button variant="secondary" disabled={items.length >= 100} onClick={() => patch({
                items: [...items, { id: 'item_' + newOperationId().replaceAll('-', ''), label: '', type: 'text', required: true, photo_policy: 'none' }],
            })}>添加检验项</Button>}
            <Select label="整表签名策略" options={choices(signatures)} {...field('sign_policy')} value={value.sign_policy ?? 'none'} />
            <div className="rd-grid">
                <Input label="自检角色" maxLength={100} {...field('self_role')} />
                <Input label="互检角色" maxLength={100} {...field('mutual_role')} />
            </div>
            <Select label="互检人员小能力要求（可选）" options={[{ value: '', label: '无' }, ...referenceChoices(crafts)]}
                value={value.mutual_craft ?? ''} onChange={(event) => patch({ mutual_craft: numberOrNull(event.target.value) })} />
            <label className="rd-check"><input type="checkbox" checked={value.mutual_reauth ?? false}
                onChange={(event) => patch({ mutual_reauth: event.target.checked })} />个人登录页面互检时重新认证</label>
            <label className="rd-check"><input type="checkbox" checked={Boolean(value.supervisor_sign)}
                onChange={(event) => onChange(cleanBooleanFlag(value, 'supervisor_sign', event.target.checked, false))} />需主管三级签认</label>
            <p className="mes-muted">共享固定工位互检始终核验第二人工牌与个人 PIN/密码</p>
        </fieldset>
        <SheetPreview sheet={value} />
    </div>;
}

export function ActionParameters({ kind, value = {}, onChange, crafts, readOnly, presets, onPresetStart }) {
    const update = (key, field) => onChange({ ...value, [key]: field });
    if (kind === 'inspection_sheet') return <InspectionSheetBuilder {...{ value, onChange, crafts, readOnly, presets, onPresetStart }} />;
    if (kind === 'bind_final_sn') return <label className="rd-check">
        <input type="checkbox" disabled={readOnly} checked={value.rescan ?? false} onChange={(event) => update('rescan', event.target.checked)} />要求回扫最终 SN
    </label>;
    if (['instruction', 'order_preparation'].includes(kind)) return <label className="mes-field">
        {kind === 'instruction' ? '作业指导' : '准备内容'}
        <textarea className="mes-input" rows="3" maxLength={1500} readOnly={readOnly} value={value.text ?? ''}
            onChange={(event) => update('text', event.target.value)} />
    </label>;
    if (kind === 'record_field' || kind === 'check_item') return <Input label={kind === 'record_field' ? '记录项' : '检查内容'}
        maxLength={100} readOnly={readOnly} value={value.label ?? ''} onChange={(event) => update('label', event.target.value)} />;
    return null;
}
