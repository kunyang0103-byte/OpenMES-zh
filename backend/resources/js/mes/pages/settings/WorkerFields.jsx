import React from 'react';
import Input from '../../components/ui/Input.jsx';
import { CheckOptions } from './CapabilitiesSettings.jsx';

export const defaultAccess = { line_ids: [], craft_ids: [], can_operate_station: true, can_material_sign: false };

export function WorkerPinField({ batch = false, disabled }) {
    return <Input name={batch ? 'default_pin' : 'pin'} type="password" inputMode="numeric" autoComplete="new-password"
        pattern="[0-9]{4,8}" maxLength={8} disabled={disabled} title="请输入 4–8 位数字"
        label={batch ? '统一默认签名 PIN（4–8 位数字，可选）' : '车间签名 PIN（4–8 位数字，仅用于终端互检签认，不可登录工作台）'} />;
}

export function WorkerChoices({ title, items, selected, onChange }) {
    const options = items.map(({ id, code, name }) => [id, code ? `${code} · ${name}` : name]);
    return <CheckOptions title={title} options={options} selected={selected} onChange={onChange} />;
}

export function WorkerPurposes({ value, onChange, batch = false }) {
    return <fieldset className="rounded-md border border-slate-200 p-3">
        <legend className="px-1 font-semibold">{batch ? '默认工牌用途' : '工牌用途'}</legend>
        <div className="mes-check-grid">
            <label className="mes-check-pill"><input type="checkbox" checked={value.can_operate_station}
                onChange={(event) => onChange({ ...value, can_operate_station: event.target.checked })} />工位作业（含互检签核）</label>
            <label className="mes-check-pill"><input type="checkbox" checked={value.can_material_sign}
                onChange={(event) => onChange({ ...value, can_material_sign: event.target.checked })} />产线物料签收</label>
        </div>
    </fieldset>;
}

export function WorkerAccessFields({ lines, crafts, value, onChange, batch = false, children }) {
    return <>
        <WorkerChoices title="所属产线（必填）" items={lines} selected={value.line_ids}
            onChange={(line_ids) => onChange({ ...value, line_ids })} />
        {children}
        <WorkerPurposes value={value} onChange={onChange} batch={batch} />
        <WorkerChoices title={batch ? '默认特殊技能（可选）' : '特殊岗位技能（可选，普通工位无需勾选）'} items={crafts}
            selected={value.craft_ids} onChange={(craft_ids) => onChange({ ...value, craft_ids })} />
    </>;
}
