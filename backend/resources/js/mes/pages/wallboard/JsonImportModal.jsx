import React, { useId, useRef, useState } from 'react';
import { Download, FileJson } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';

const endpoint = `${MES_API}/wallboard/staffing`;
const actionLabels = { insert: '有效 · 新增', update: '有效 · 更新', unchanged: '有效 · 无改动', error: '错误' };
const chineseFields = {
    business_date: '生产日期', line_code: '产线编码', shift_code: '班次编码', headcount: '实到人数',
    shift_name: '班次', actual_headcount: '实到人数', planned_headcount: '应到人数', notes: '备注', unknown: '未知字段',
    crew_multiplier: '工时系数', target_output: '计划产量',
};

function ImportWorkflow({ filters, businessDate, onImported, onBusy }) {
    const [text, setText] = useState('');
    const [file, setFile] = useState(null);
    const [locale, setLocale] = useState('zh-CN');
    const [preview, setPreview] = useState(null);
    const [receipt, setReceipt] = useState(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState('');
    const [dragging, setDragging] = useState(false);
    const commitKey = useRef(null);
    const jsonId = useId();
    const fileId = useId();

    function resetPreview() {
        setPreview(null);
        setReceipt(null);
        commitKey.current = null;
        setError('');
    }

    function selectFile(selected) {
        if (!selected || busy) return;
        resetPreview();
        setFile(null);
        if (!/\.json$/i.test(selected.name) || selected.size > 2 * 1024 * 1024) {
            setError('请选择不超过 2 MB 的 .json 文件。');
            return;
        }
        setText('');
        setFile(selected);
    }

    async function run(action, operation) {
        if (busy) return;
        setBusy(action);
        onBusy(true);
        setError('');
        try { await operation(); }
        catch (failure) {
            if (action === 'commit' && failure.status === 409 && failure.code === 'STALE_PREVIEW') {
                setPreview(null);
                setError('预览已失效。请重新预览校验后再导入。');
            } else {
                const errors = failure.details?.errors ?? failure.details?.error?.details;
                const details = errors && typeof errors === 'object' ? Object.values(errors).flat().filter((item) => typeof item === 'string') : [];
                setError(details.length ? details.join(' · ') : failure.message);
            }
        } finally {
            setBusy('');
            onBusy(false);
        }
    }

    function validate() {
        resetPreview();
        return run('preview', async () => {
            let body;
            if (file) {
                body = new FormData();
                body.append('file', file);
            } else {
                try { body = JSON.parse(text); }
                catch { throw new Error('JSON 格式有误，请检查括号、引号和逗号。'); }
                if (!body || typeof body !== 'object' || Array.isArray(body)) throw new Error('请粘贴完整的 JSON 模板对象。');
            }
            setPreview((await api(`${endpoint}/import-preview`, { method: 'POST', body })).data);
        });
    }

    function commit() {
        if (!preview?.can_import || !preview.token || receipt) return;
        return run('commit', async () => {
            commitKey.current ??= newOperationId();
            const key = commitKey.current;
            const { data } = await api(`${endpoint}/import`, { method: 'POST', body: { token: preview.token },
                headers: { 'Idempotency-Key': key, 'X-Idempotency-Key': key } });
            setReceipt(data);
            onImported?.(data);
        });
    }

    function download() {
        return run('export', async () => {
            const query = new URLSearchParams(filters);
            if (businessDate) query.set('business_date', businessDate);
            query.set('locale', 'en');
            const template = await api(`${endpoint}/export-template?${query}`, { cache: 'no-store' });
            // Translate the full English export so the Chinese download includes every selected line.
            const payload = locale === 'zh-CN' ? { 模板: template.template, 版本: template.version,
                行: template.rows.map((row) => Object.fromEntries(Object.entries(row).map(([key, value]) => [chineseFields[key] ?? key, value]))) } : template;
            const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }));
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = `shift-staffing-${locale}.json`;
            anchor.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        });
    }

    const importHint = busy ? '正在处理，请稍候。' : receipt ? '本次导入已完成，请选择新文件或修改内容。'
        : preview && !preview.can_import ? '请修正全部错误后重新预览。'
            : !preview?.token ? '请先完成预览校验。' : undefined;

    return <div className="mes-staffing-json grid gap-4">
        <style>{'.mes-staffing-json { grid-template-columns: minmax(0, 1fr); min-width: 0; }'}</style>
        <div className="flex flex-wrap items-center gap-2">
            <Button variant="secondary" onClick={download} disabled={Boolean(busy)}><Download size={16} />下载/导出当前产线 JSON 模板</Button>
            <select className="mes-input" style={{ width: 'auto' }} aria-label="模板字段语言" value={locale} onChange={(event) => setLocale(event.target.value)}>
                <option value="zh-CN">中文字段</option><option value="en">英文字段</option>
            </select>
        </div>
        <p className="mes-muted">支持中英文字段。产线编码 / line_code · 实到人数 / headcount · 工时系数 / crew_multiplier · 计划产量 / target_output</p>
        <div className="mes-field rounded-md border-2 border-dashed p-3" style={{ borderColor: dragging ? '#087974' : '#bdcfd9' }}
            onDragOver={(event) => { event.preventDefault(); if (!busy) setDragging(true); }} onDragLeave={() => setDragging(false)}
            onDrop={(event) => { event.preventDefault(); setDragging(false); selectFile(event.dataTransfer.files[0]); }}>
            <label htmlFor={fileId}><FileJson size={17} className="inline" /> 拖入 .json 文件或选择文件</label>
            <input id={fileId} type="file" accept=".json,application/json" disabled={Boolean(busy)} onChange={(event) => { selectFile(event.target.files[0]); event.target.value = ''; }} />
            {file && <div><span className="break-all">{file.name}</span> <Button variant="ghost" disabled={Boolean(busy)} onClick={() => { setFile(null); resetPreview(); }}>移除文件</Button></div>}
        </div>
        <div className="mes-field"><label htmlFor={jsonId}>粘贴 JSON</label>
            <textarea id={jsonId} className="mes-input font-mono" rows={7} spellCheck={false} value={text} disabled={Boolean(busy)}
                onChange={(event) => { setText(event.target.value); setFile(null); resetPreview(); }} />
        </div>
        {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        {preview && <div className="mes-table"><div className="mes-table__scroll"><table aria-label="导入预览" className="tabular-nums">
            <thead><tr><th>行号</th><th>状态</th><th>产线 / 班次</th><th>实到</th><th>工时系数</th><th>校验说明</th></tr></thead>
            <tbody>{preview.rows.map(({ row, entry, action, errors }) => <tr key={row}>
                <td>{row}</td><td><Badge tone={action === 'error' ? 'danger' : 'ok'}>{actionLabels[action]}</Badge></td>
                <td>{entry ? `${entry.line_code} / ${entry.shift_code ?? entry.shift_name ?? '—'}` : '—'}</td>
                <td>{entry?.headcount ?? entry?.actual_headcount ?? '—'}</td><td>{entry ? Number(entry.crew_multiplier).toFixed(3) : '—'}</td>
                <td>{Object.entries(errors ?? {}).map(([key, messages]) => <div key={key}>{chineseFields[key] ?? key} · {[messages].flat().join('、')}</div>)}</td>
            </tr>)}</tbody>
        </table></div>{!preview.can_import && <p className="mes-muted">请修正全部错误后重新预览。</p>}</div>}
        {receipt && <InlineAlert tone="ok">导入完成。新增 {receipt.inserted} 行，更新 {receipt.updated} 行，无改动 {receipt.unchanged} 行。</InlineAlert>}
        <div className="mes-dialog-actions">
            <Button variant="secondary" onClick={validate} disabled={Boolean(busy) || (!file && !text.trim())}>{busy === 'preview' ? '正在校验…' : '预览校验'}</Button>
            <Button onClick={commit} disabled={Boolean(importHint)} title={importHint}>{busy === 'commit' ? '正在导入…' : '确认原子导入'}</Button>
        </div>
    </div>;
}

export default function JsonImportModal({ open, onClose, ...props }) {
    const [busy, setBusy] = useState(false);
    return <AnimatedModal open={open} size="lg" title="导入 JSON 模板" onClose={() => { if (!busy) onClose(); }}>
        {open && <ImportWorkflow {...props} onBusy={setBusy} />}
    </AnimatedModal>;
}
