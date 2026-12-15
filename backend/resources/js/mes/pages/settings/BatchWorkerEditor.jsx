import React, { useRef, useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';
import { validationMessage } from './CapabilitiesSettings.jsx';
import { defaultAccess, WorkerAccessFields, WorkerPinField } from './WorkerFields.jsx';

const fields = [
    ['employee_code', '工号', 50], ['name', '姓名', 255], ['badge_code', '自定义工牌码', 128], ['craftNames', '特殊技能'],
];
const header = '工号,姓名,工牌码（留空默认同工号）,特殊技能（可选，顿号分隔）';
const templateUrl = 'data:text/csv;charset=utf-8,' + encodeURIComponent(`\uFEFF${header}\r\n`);
const labels = { employee_code: '工号', name: '姓名', badge_code: '工牌码', craft_ids: '特殊技能', line_ids: '所属产线',
    can_operate_station: '工位作业', can_material_sign: '物料签收', workers: '工人列表', default_pin: '统一默认签名 PIN' };
const maxWorkers = 200;

// Excel copies cells as TSV. CSV uploads may contain quoted commas, line breaks and escaped quotes.
function readRows(input) {
    const text = input.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
    let delimiter = text.split('\n').find((line) => line.trim())?.includes('\t') ? '\t' : null;
    const records = [];
    let cells = [], cell = '', quoted = false;
    function finishRow() {
        cells.push(cell.trim());
        if (cells.some(Boolean)) records.push(cells);
        cells = [];
        cell = '';
    }
    for (let i = 0; i < text.length; i++) {
        const char = text[i];
        if (!delimiter && !quoted && (char === ',' || char === '，')) delimiter = char;
        if (quoted && char === '"' && text[i + 1] === '"') { cell += '"'; i++; }
        else if (char === '"' && (quoted || cell === '')) quoted = !quoted;
        else if (!quoted && char === delimiter) { cells.push(cell.trim()); cell = ''; }
        else if (!quoted && char === '\n') finishRow();
        else cell += char;
    }
    if (quoted) throw new Error('引号未闭合，请检查粘贴内容。');
    finishRow();
    if (records[0]?.[0] === '工号' && records[0]?.[1] === '姓名') records.shift();
    if (!records.length || records.length > maxWorkers) throw new Error('请录入 1 至 200 行工人资料。');
    return records.map((values, index) => {
        if (values.length > fields.length) throw new Error(`第 ${index + 1} 行超过四列，请用顿号分隔特殊技能。`);
        return Object.fromEntries(fields.map(([key], column) => [key, values[column] ?? '']));
    });
}

function workerPayload(row, number, crafts) {
    const employee_code = row.employee_code?.trim();
    const name = row.name?.trim();
    if (!employee_code || !name) throw new Error(`第 ${number} 行 ${employee_code ? '姓名' : '工号'}：请填写此项。`);
    const body = { employee_code, name };
    const badgeCode = row.badge_code?.trim();
    if (badgeCode) body.badge_code = badgeCode;
    const names = row.craftNames?.split('、').map((value) => value.trim()).filter(Boolean) ?? [];
    if (names.length) {
        body.craft_ids = [...new Set(names.map((value) => {
            const craft = crafts.find((item) => item.name === value);
            if (!craft) throw new Error(`第 ${number} 行 特殊技能：未找到「${value}」。`);
            return craft.id;
        }))];
    }
    return body;
}

function batchErrors(failure, submitted) {
    const errors = Object.entries(failure?.details?.errors ?? {}).flatMap(([key, messages]) => {
        const [root, index, field] = key.split('.');
        const label = root === 'workers' && submitted[index]
            ? `第 ${submitted[index].number} 行 ${labels[field] ?? '工人资料'}` : labels[root] ?? '批次设置';
        return [messages].flat().map((message) => `${label}：${message}`);
    });
    return errors.length ? errors : [validationMessage(failure)];
}

export default function BatchWorkerEditor({ lines, crafts, onClose, onSaved }) {
    const [access, setAccess] = useState(defaultAccess);
    const [rows, setRows] = useState([{ id: 0 }]);
    const nextId = useRef(1);
    const [mode, setMode] = useState('rows');
    const [pasted, setPasted] = useState('');
    const [errors, setErrors] = useState([]);
    const [busy, setBusy] = useState(false);
    const pasteBox = useRef(null);
    function changeMode(value) { setMode(value); setErrors([]); }
    function parse(text) {
        try {
            const parsed = readRows(text).map((row) => ({ ...row, id: nextId.current++ }));
            setRows(parsed);
            changeMode('rows');
        } catch (failure) { setErrors([failure.message]); }
    }

    async function loadFile(event) {
        const file = event.currentTarget.files?.[0];
        event.currentTarget.value = '';
        if (!file) return;
        setBusy(true);
        try { const text = await file.text(); setPasted(text); parse(text); }
        catch { setErrors(['无法读取文件，请重新选择 CSV 文件。']); }
        finally { setBusy(false); }
    }

    async function pasteClipboard() {
        try {
            const text = await navigator.clipboard.readText();
            setPasted(text);
            parse(text);
        } catch {
            pasteBox.current?.focus();
            setErrors(['请在文本框中粘贴内容，再解析到表格。']);
        }
    }

    async function save(event) {
        event.preventDefault();
        if (busy || mode !== 'rows') return;
        const submitted = rows.map((row, index) => ({ row, number: index + 1 }))
            .filter(({ row }) => fields.some(([key]) => row[key]?.trim()));
        if (!access.line_ids.length) { setErrors(['请至少选择一条所属产线。']); return; }
        if (!access.can_operate_station && !access.can_material_sign) { setErrors(['请至少选择一项默认工牌用途。']); return; }
        if (!submitted.length) { setErrors(['请至少填写一行工人资料。']); return; }
        setErrors([]);
        setBusy(true);
        try {
            const workers = submitted.map(({ row, number }) => workerPayload(row, number, crafts));
            const defaultPin = new FormData(event.currentTarget).get('default_pin');
            const result = await api(`${MES_API}/settings/workers/batch`, { method: 'POST', body: {
                ...access, issue_badge: true, workers, ...(defaultPin ? { default_pin: defaultPin } : {}),
            } });
            onSaved(`已批量录入 ${result.data.created_count} 名工人。`);
        } catch (failure) { setErrors(batchErrors(failure, submitted)); }
        finally { setBusy(false); }
    }

    return <AnimatedModal open size="xl" title="批量录入工人" onClose={() => { if (!busy) onClose(); }}>
        <form onSubmit={save} className="grid grid-cols-1 min-w-0 gap-4">
            <fieldset disabled={busy} className="grid grid-cols-1 min-w-0 gap-3">
                <legend className="mb-2 font-semibold">批次公共设置</legend>
                <WorkerAccessFields lines={lines} crafts={crafts} value={access} onChange={setAccess} batch />
                <WorkerPinField batch />
                <div className="mes-button-row">
                    <Button variant="secondary" aria-pressed={mode === 'rows'} onClick={() => changeMode('rows')}>逐行录入</Button>
                    <Button variant="secondary" aria-pressed={mode === 'paste'} onClick={() => changeMode('paste')}>Excel / CSV 粘贴与上传</Button>
                </div>
                {mode === 'paste' ? <>
                    <label className="grid gap-1">粘贴 Excel 或 CSV 内容
                        <textarea className="mes-input" rows={6} ref={pasteBox} value={pasted} onChange={(event) => setPasted(event.target.value)}
                            placeholder={header} />
                    </label>
                    <Input label="上传 CSV 文件" type="file" accept=".csv,text/csv" onChange={loadFile} />
                    <div className="mes-button-row">
                        <Button variant="secondary" onClick={pasteClipboard}>从剪贴板粘贴</Button>
                        <Button disabled={!pasted.trim()} onClick={() => parse(pasted)}>解析到可编辑表格</Button>
                        <a className="mes-button mes-button--secondary" href={templateUrl} download="车间工人批量录入模板.csv">下载 CSV 模板</a>
                    </div>
                    <p className="mes-muted">解析文本或上传文件会替换下方录入表格，核对后再提交。</p>
                </> : <>
                    <p className="mes-muted">工牌码留空时使用工号。特殊技能留空时沿用批次设置，填写多项时用顿号分隔。</p>
                    <div className="mes-table"><div className="mes-table__scroll"><table className="w-full min-w-[52rem]" aria-label="批量录入工人明细">
                        <thead><tr>{['行号', '工号（必填）', '姓名（必填）', '自定义工牌码', '特殊技能（可选）', '操作'].map((label) =>
                            <th key={label} scope="col">{label}</th>)}</tr></thead>
                        <tbody>{rows.map((row, index) => <tr key={row.id}>
                            <th scope="row">{index + 1}</th>
                            {fields.map(([key, label, maxLength]) => <td key={key}>
                                <Input aria-label={`第 ${index + 1} 行 ${label}`} maxLength={maxLength} value={row[key] ?? ''}
                                    onChange={(event) => setRows(rows.map((item) => item.id === row.id ? { ...item, [key]: event.target.value } : item))} />
                            </td>)}
                            <td><Button variant="ghost" aria-label={`删除第 ${index + 1} 行`} disabled={rows.length <= 1}
                                onClick={() => setRows(rows.filter((item) => item.id !== row.id))}>删除</Button></td>
                        </tr>)}</tbody>
                    </table></div></div>
                    <div><Button variant="secondary" disabled={rows.length >= maxWorkers} onClick={() => setRows([...rows, { id: nextId.current++ }])}>增加一行</Button></div>
                </>}
            </fieldset>
            {errors.length > 0 && <InlineAlert tone="danger"><ul>{errors.map((message, index) => <li key={index}>{message}</li>)}</ul></InlineAlert>}
            {mode === 'rows' && <div><Button type="submit" disabled={busy}>{busy ? '正在录入…' : '确认批量录入'}</Button></div>}
        </form>
    </AnimatedModal>;
}
