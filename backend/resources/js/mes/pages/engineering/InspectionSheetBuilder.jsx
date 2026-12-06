import React, { useEffect, useRef, useState } from 'react';
import { ArrowDown, ArrowUp, Camera, Trash2, Zap } from 'lucide-react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';

const types = { numeric: '数值公差', boolean: '合格判定', enum: '枚举选项', text: '文本记录' };
const photos = { none: '不需要', optional: '可选', required: '必传照片', required_on_ng: 'NG时必传' };
const signatures = { none: '无', self: '仅自检', mutual: '仅互检', both: '自检+互检' };

export const choices = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
export const referenceChoices = (rows = []) => rows.map(({ id, code, name }) => ({
    value: id, label: [code, name].filter(Boolean).join(' · '),
}));
export const numberOrNull = (value) => value === '' ? null : Number(value);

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
    const options = item.options ?? [];
    const accepted = item.ok_values ?? [];
    return <div className="rd-fields">
        {options.map((option, index) => (
            <div className="rd-row" key={index}>
                <Input label={'选项 ' + (index + 1)} value={option} maxLength={200} onChange={(event) => {
                    const value = event.target.value;
                    onChange({ options: options.map((entry, i) => i === index ? value : entry),
                        ok_values: accepted.map((entry) => entry === option ? value : entry) });
                }} />
                <label className="rd-check"><input type="checkbox" checked={accepted.includes(option)} disabled={!option}
                    onChange={(event) => onChange({ ok_values: event.target.checked
                        ? [...accepted, option] : accepted.filter((entry) => entry !== option) })} />判为合格</label>
                <Button variant="ghost" onClick={() => onChange({ options: options.filter((_, i) => i !== index),
                    ok_values: accepted.filter((entry) => entry !== option) })}>删除选项</Button>
            </div>
        ))}
        <Button variant="secondary" disabled={options.length >= 100} onClick={() => onChange({ options: [...options, ''] })}>添加枚举选项</Button>
    </div>;
}

function SheetPreview({ sheet }) {
    return <section className="rd-preview rd-fields" aria-label="工位预览">
        <h3>工位预览</h3>
        <strong>{sheet.title || '过程检验表'}</strong>
        {sheet.items?.map((item, index) => (
            <div className="rd-fields" key={item.id}>
                <label>{index + 1}. {item.label || '检验项'} {item.required && <span aria-label="必填">*</span>}</label>
                {item.type === 'boolean' && <div className="mes-button-row"><Button variant="secondary" disabled>合格</Button><Button variant="secondary" disabled>不合格</Button></div>}
                {item.type === 'enum' && <Select aria-label={item.label || '枚举值'} disabled options={[{ value: '', label: '请选择' }, ...(item.options ?? []).map((label, i) => ({ value: i, label }))]} />}
                {['numeric', 'text'].includes(item.type) && <Input aria-label={item.label || '结果'} disabled
                    placeholder={item.type === 'numeric' ? '输入测量值 ' + (item.unit ?? '') : '输入记录'} />}
                {item.type === 'numeric' && (item.min != null || item.max != null) &&
                    <small>公差 {item.min ?? '不限'} – {item.max ?? '不限'} {item.unit}</small>}
                {item.photo_policy && item.photo_policy !== 'none' &&
                    <span className="rd-inline"><Camera size={16} />{photos[item.photo_policy]}</span>}
            </div>
        ))}
        {['self', 'both'].includes(sheet.sign_policy) && <span>自检签名 · {sheet.self_role || '操作员'}</span>}
        {['mutual', 'both'].includes(sheet.sign_policy) && <span>互检签名 · {sheet.mutual_role || '互检人员'}{sheet.mutual_reauth ? ' · 需重新认证' : ''}</span>}
    </section>;
}

export default function InspectionSheetBuilder({ value = {}, onChange, readOnly = false, crafts = [], onPresetStart }) {
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const request = useRef(null);
    useEffect(() => () => request.current?.abort(), []);
    const items = value.items ?? [];
    const patch = (changes) => onChange({ ...value, ...changes });
    const setItem = (index, item) => patch({ items: items.map((entry, i) => i === index ? item : entry) });
    const field = (key) => ({ value: value[key] ?? '', onChange: (event) => patch({ [key]: event.target.value }) });

    async function loadPreset() {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        const finish = onPresetStart?.();
        setLoading(true);
        setError('');
        try {
            const { data } = await api(MES_API + '/engineering/inspection-presets', { signal: controller.signal });
            if (controller.signal.aborted) return;
            const preset = data.find(({ id }) => id === 'water_refill_unit');
            if (!preset) throw new Error('未找到「补水单元安装」样板。');
            onChange(preset.parameters);
        } catch (failure) {
            if (!controller.signal.aborted) setError(failure.message);
        } finally {
            finish?.();
            if (!controller.signal.aborted) setLoading(false);
        }
    }

    return <div className="rd-fields">
        {!readOnly && <Button variant="secondary" onClick={loadPreset} disabled={loading} className="rd-preset">
            <Zap size={16} />{loading ? '正在载入样板…' : '载入「补水单元安装」样板（4 颗螺丝+感应器+拍照+自互检）'}
        </Button>}
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        <fieldset disabled={readOnly || loading} className="rd-fields">
            <Input label="检验表标题" maxLength={120} {...field('title')} />
            {items.map((item, index) => {
                const update = (changes) => setItem(index, { ...item, ...changes });
                const itemField = (key) => ({ value: item[key] ?? '', onChange: (event) => update({ [key]: event.target.value }) });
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
                            const { id, label, required, photo_policy, sign_policy } = item;
                            setItem(index, { id, label, required, photo_policy, sign_policy, type, ...(type === 'numeric' ? { precision: 6 } : {}) });
                        }} />
                        <Select label="拍照要求" value={item.photo_policy ?? 'none'} options={choices(photos)}
                            onChange={(event) => update({ photo_policy: event.target.value })} />
                    </div>
                    {item.type === 'numeric' && <div className="rd-grid">
                        <Input label="下限" inputMode="decimal" {...itemField('min')} />
                        <Input label="上限" inputMode="decimal" {...itemField('max')} />
                        <Input label="单位" maxLength={32} {...itemField('unit')} />
                        <Input label="小数位数" type="number" min="0" max="6" value={item.precision ?? 6}
                            onChange={(event) => update({ precision: numberOrNull(event.target.value) })} />
                    </div>}
                    {item.type === 'enum' && <EnumEditor item={item} onChange={update} />}
                    <label className="rd-check"><input type="checkbox" checked={item.required ?? true}
                        onChange={(event) => update({ required: event.target.checked })} />必填</label>
                    {!!item.sign_policy && item.sign_policy !== 'none' &&
                        <Select label="单项签名策略" options={choices(signatures)} {...itemField('sign_policy')} />}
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
            <Select label="互检工艺资质" options={[{ value: '', label: '无' }, ...referenceChoices(crafts)]}
                value={value.mutual_craft ?? ''} onChange={(event) => patch({ mutual_craft: numberOrNull(event.target.value) })} />
            <label className="rd-check"><input type="checkbox" checked={value.mutual_reauth ?? false}
                onChange={(event) => patch({ mutual_reauth: event.target.checked })} />个人登录页面互检时重新认证</label>
            <p className="mes-muted">共享固定工位互检始终核验第二人工牌与个人 PIN/密码</p>
        </fieldset>
        <SheetPreview sheet={value} />
    </div>;
}

export function ActionParameters({ kind, value = {}, onChange, crafts, readOnly, onPresetStart }) {
    const update = (key, field) => onChange({ ...value, [key]: field });
    if (kind === 'inspection_sheet') return <InspectionSheetBuilder {...{ value, onChange, crafts, readOnly, onPresetStart }} />;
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
