import React, { useId, useRef, useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { CheckOptions, validationMessage } from './CapabilitiesSettings.jsx';
import WorkbenchPermissions from './WorkbenchPermissions.jsx';

const endpoint = `${MES_API}/settings`;
const maxRows = 200;
const fields = [
    ['name', '姓名', 'text', 255],
    ['username', '登录账号', 'text', 50],
    ['email', '邮箱（可选）', 'email', 255],
    ['password', '独立密码（可选）', 'password', 512],
];
const labels = {
    ...Object.fromEntries(fields.map(([key, label]) => [key, label.replace('（可选）', '')])),
    default_password: '统一初始密码', line_ids: '分配产线', role_ids: '角色', roles: '角色',
    workbench_permissions: '工作台权限', workstation_id: '固定工位',
    account_type: '账号类型', force_password_change: '下次登录时更新密码', users: '待注册列表',
};

function parseRows(text) {
    const source = text.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
    const tabSeparated = source.split('\n').find((line) => line.trim())?.includes('\t');
    const records = [];
    let row = [];
    let cell = '';
    let quoted = false;
    for (let index = 0; index < source.length; index += 1) {
        const char = source[index];
        if (quoted) {
            if (char === '"' && source[index + 1] === '"') {
                cell += '"';
                index += 1;
            } else if (char === '"') quoted = false;
            else cell += char;
        } else if (char === '"' && !cell.trim()) quoted = true;
        else if (char === '\n') {
            records.push([...row, cell]);
            row = [];
            cell = '';
        } else if (tabSeparated ? char === '\t' : char === ',' || char === '，') {
            row.push(cell);
            cell = '';
        } else cell += char;
    }
    if (quoted) throw new Error('引号未闭合，请检查粘贴内容。');
    records.push([...row, cell]);
    const nonempty = records.filter((cells) => cells.some((value) => value.trim() !== ''));
    if (/^(姓名|name)$/i.test(nonempty[0]?.[0]?.trim() ?? '')) nonempty.shift();
    if (!nonempty.length || nonempty.length > maxRows) throw new Error('请录入 1 至 200 行待注册用户。');
    if (nonempty.some((cells) => cells.length > fields.length)) throw new Error('每行最多四列。包含分隔符的字段请用双引号包住。');

    return nonempty.map((cells) => Object.fromEntries(fields.map(([key], index) => [key, cells[index]?.trim() ?? ''])));
}

const blank = { name: '', username: '', email: '', password: '' };

function errorLines(failure, submitted) {
    const errors = failure.details?.errors ?? {};
    return Object.entries(errors).flatMap(([key, messages]) => {
        const [, index, field] = /^users\.(\d+)(?:\.(\w+))?/.exec(key) ?? [];
        const label = index == null ? labels[key.split('.')[0]] : `第 ${submitted[Number(index)] ?? Number(index) + 1} 行 ${labels[field] ?? '资料'}`;
        return [messages].flat().map((message) => `${label ?? '注册资料'}：${message}`);
    });
}

export default function BatchUserEditor({ onClose, onSaved, roles, catalog, children }) {
    const [rows, setRows] = useState(() => [0, 1, 2].map((id) => ({ id, ...blank })));
    const nextId = useRef(3);
    const newRow = (values = blank) => ({ id: nextId.current++, ...values });
    const [mode, setMode] = useState('rows');
    const [pasted, setPasted] = useState('');
    const [type, setType] = useState('user');
    const [roleIds, setRoleIds] = useState([]);
    const [grants, setGrants] = useState([]);
    const [lines, setLines] = useState([]);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState([]);
    const [parseError, setParseError] = useState('');
    const pasteId = useId();
    const personal = type === 'user';
    const header = '姓名,登录账号,邮箱,密码';
    const template = 'data:text/csv;charset=utf-8,' + encodeURIComponent(`\uFEFF${header}\r\n`);

    function parse(text) {
        setParseError('');
        try {
            const parsed = parseRows(text);
            setRows(parsed.map(newRow));
            setPasted('');
            setErrors([]);
            setMode('rows');
        } catch (error) {
            setParseError(error.message);
        }
    }

    async function loadFile(event) {
        const input = event.currentTarget;
        const file = input.files?.[0];
        if (!file) return;
        setParseError('');
        setBusy(true);
        try {
            const text = await file.text();
            setPasted(text);
            parse(text);
        } catch { setParseError('无法读取 CSV 文件，请重新选择。'); }
        finally { input.value = ''; setBusy(false); }
    }

    async function pasteClipboard() {
        setParseError('');
        setBusy(true);
        try { setPasted(await navigator.clipboard.readText()); }
        catch { setParseError('无法读取剪贴板，请手动粘贴到文本框。'); }
        finally { setBusy(false); }
    }

    async function save(event) {
        event.preventDefault();
        if (busy || mode !== 'rows') return;
        const form = new FormData(event.currentTarget);
        const submitted = rows.map((row, index) => ({ row, index: index + 1 }))
            .filter(({ row }) => fields.some(([key]) => row[key].trim() !== ''));
        if (!submitted.length) { setErrors(['请至少填写一行待注册用户。']); return; }
        const users = submitted.map(({ row }) => ({
            name: row.name.trim(), username: row.username.trim(), email: row.email.trim() || null,
            password: row.password.trim() || null,
        }));
        setErrors([]);
        setBusy(true);
        const defaultPassword = String(form.get('default_password') ?? '');
        const body = {
            default_password: defaultPassword.trim() || null,
            account_type: type, force_password_change: form.has('force_password_change'), line_ids: lines,
            ...(personal
                ? { role_ids: roleIds, workbench_permissions: grants }
                : { workstation_id: Number(form.get('workstation_id')) }),
            users,
        };
        try {
            const response = await api(`${endpoint}/users/batch`, { method: 'POST', body });
            onSaved(`已成功批量注册 ${response.data.created_count} 个用户。`);
        } catch (failure) {
            const details = errorLines(failure, submitted.map(({ index }) => index));
            setErrors(details.length ? details : [validationMessage(failure)]);
        } finally { setBusy(false); }
    }

    const validation = errors.length > 0 && <InlineAlert tone="danger"><ul>{errors.map((message, index) => <li key={index}>{message}</li>)}</ul></InlineAlert>;
    return <AnimatedModal size="xl" open busy={busy} title="批量注册用户" onClose={() => { if (!busy) onClose(); }}>
        {children}
        {roles && catalog && <form onSubmit={save} className="grid grid-cols-1 min-w-0 gap-4">
            {validation}
            <fieldset disabled={busy} className="grid grid-cols-1 min-w-0 gap-3">
                <legend className="font-semibold">公共默认设置</legend>
                <Input label="统一初始密码" name="default_password" type="password" autoComplete="new-password" maxLength={512}
                    hint="单行未填密码时使用。" />
                <Select label="账号类型" value={type} onChange={(event) => { setType(event.target.value); setParseError(''); }}>
                    <option value="user">个人工作台账号</option><option value="workstation">工位账号</option>
                </Select>
                {type === 'workstation' ? <Select label="固定工位" name="workstation_id" required>
                    <option value="">请选择工位</option>
                    {catalog.stations.map(({ station }) => <option key={station.id} value={station.id}>{station.code} · {station.name}</option>)}
                </Select> : <WorkbenchPermissions roles={roles} roleIds={roleIds} setRoleIds={setRoleIds}
                    permissions={grants} setPermissions={setGrants} />}
                <CheckOptions title="分配产线" options={catalog.lines.map((line) => [line.id, `${line.code} · ${line.name}`])}
                    selected={lines} onChange={setLines} />
                <label className="flex items-center gap-2"><input name="force_password_change" type="checkbox" defaultChecked />下次登录时更新密码</label>
            </fieldset>
            <fieldset disabled={busy} className="grid grid-cols-1 min-w-0 gap-2">
                <legend className="font-semibold">待注册列表</legend>
                <div className="mes-button-row">
                    <Button type="button" variant="secondary" aria-pressed={mode === 'rows'} onClick={() => setMode('rows')}>逐行录入</Button>
                    <Button type="button" variant="secondary" aria-pressed={mode === 'paste'} onClick={() => setMode('paste')}>文本粘贴 / CSV 导入</Button>
                </div>
                {mode === 'paste' ? <>
                    <label htmlFor={pasteId}>粘贴 Excel 或 CSV 内容</label>
                    <textarea id={pasteId} className="mes-input" rows={5} value={pasted} onChange={(event) => setPasted(event.target.value)}
                        placeholder={header} />
                    <Input label="上传 CSV 文件" type="file" accept=".csv,text/csv" onChange={loadFile} />
                    {parseError && <InlineAlert tone="danger">{parseError}</InlineAlert>}
                    <div className="mes-button-row">
                        <Button type="button" variant="secondary" onClick={pasteClipboard}>从剪贴板粘贴</Button>
                        <Button type="button" onClick={() => parse(pasted)}>解析到待注册列表</Button>
                        <a className="mes-button mes-button--secondary" href={template} download="批量注册模板.csv">下载 CSV 模板</a>
                    </div>
                </> : <>
                    <div className="mes-table"><div className="mes-table__scroll"><table className="w-full text-sm">
                        <thead><tr><th scope="col">行号</th>{fields.map(([key, label]) => <th scope="col" key={key}>{label}</th>)}
                            <th scope="col">操作</th></tr></thead>
                        <tbody>{rows.map((row, index) => <tr key={row.id}>
                            <th scope="row">{index + 1}</th>
                            {fields.map(([key, label, inputType, maxLength]) => <td key={key}>
                                <Input aria-label={`第 ${index + 1} 行 ${label}`} className="min-w-28" type={inputType} maxLength={maxLength}
                                    autoComplete={inputType === 'password' ? 'new-password' : 'off'} value={row[key]}
                                    onChange={(event) => setRows(rows.map((current) => current.id === row.id ? { ...current, [key]: event.target.value } : current))} />
                            </td>)}
                            <td><Button type="button" variant="ghost" aria-label={`删除第 ${index + 1} 行`} disabled={rows.length <= 1}
                                onClick={() => setRows(rows.filter((current) => current.id !== row.id))}>删除</Button></td>
                        </tr>)}</tbody>
                    </table></div></div>
                    <div><Button type="button" variant="secondary" disabled={rows.length >= maxRows} onClick={() => setRows([...rows, newRow()])}>增加一行</Button></div>
                </>}
            </fieldset>
            {validation}
            <Button type="submit" disabled={busy || mode !== 'rows'}>{busy ? '正在注册…' : '注册用户'}</Button>
        </form>}
    </AnimatedModal>;
}
