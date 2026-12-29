import React, { useRef, useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';

const status = { imported: '已导入', duplicate: '重复', failed: '失败' };
const reports = { pending: '待匹配任务', review: '待质量复核', recorded: '已记录', attached: '已关联' };
const verdict = { pass: '合格', fail: '不合格', rework: '返工' };

function ImportForm({ workOrderId, stations = [], defaultStationId, unitId, stepNumber, onImported, onClose }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [summary, setSummary] = useState(null);
    const [file, setFile] = useState(null);
    const fileRef = useRef(null);
    const [jsonl, setJsonl] = useState('');
    const choices = stations.map((station) => {
        const value = station.id ?? station.value ?? station;
        return { value, label: station.label ?? ([station.code, station.name].filter(Boolean).join(' · ') || `工位 #${value}`) };
    });

    function clearFile() {
        setFile(null);
        if (fileRef.current) fileRef.current.value = '';
    }

    async function submit(event) {
        event.preventDefault();
        if (busy) return;
        const form = event.currentTarget;
        const upload = jsonl.trim() ? null : file ?? fileRef.current?.files?.[0];
        setError('');
        setSummary(null);
        if (!upload && !jsonl.trim()) return setError('请上传日志文件或粘贴日志内容。');
        if (upload?.size > 10 * 1024 * 1024) {
            clearFile();
            return setError('日志文件不能超过 10 MB。');
        }
        const body = new FormData();
        body.set('station_id', form.elements.namedItem('station_id').value);
        if (unitId != null) body.set('unit_id', String(unitId));
        if (stepNumber != null) body.set('step', String(stepNumber));
        if (upload) body.set('file', upload);
        else body.set('jsonl', jsonl);
        setBusy(true);
        try {
            const { data } = await api(`${MES_API}/orders/${workOrderId}/testing/import-jsonl`, { method: 'POST', body });
            setSummary(data);
            if (data.imported > 0) onImported?.();
        } catch (err) {
            const message = Object.values(err.details?.errors ?? {}).flat()[0] ?? err.message;
            setError(/\p{Script=Han}/u.test(message) ? message : '导入失败，请核对文件和工位。');
        } finally {
            clearFile();
            setBusy(false);
        }
    }

    return <AnimatedModal open size="lg" title="导入测试台日志" onClose={() => !busy && onClose()}>
        <form onSubmit={submit} className="mes-stack">
            <Select name="station_id" label="测试工位" required defaultValue={defaultStationId ?? (choices.length === 1 ? choices[0].value : '')}
                options={[{ value: '', label: '请选择测试工位' }, ...choices]} />
            {!choices.length && <InlineAlert tone="warning">当前产线没有可用的测试工位。</InlineAlert>}
            <Input ref={fileRef} type="file" label="日志文件" name="file" accept=".jsonl,.ndjson,.json" disabled={busy}
                hint="文件最大 10 MB，每次最多导入 200 轮。选择文件将清空粘贴内容。"
                onChange={(event) => {
                    const next = event.target.files?.[0] ?? null;
                    setFile(next);
                    if (next) setJsonl('');
                    setError('');
                }} />
            {file && <Button variant="secondary" disabled={busy} onClick={clearFile}>清除已选文件</Button>}
            <label className="mes-field">或粘贴 JSONL 日志
                <textarea className="mes-input font-mono" rows={5} name="jsonl" maxLength={2097152} disabled={busy}
                    value={jsonl} placeholder="每行一个 JSON 对象，按测试时间自动排序" onChange={(event) => {
                        if (event.target.value.trim()) clearFile();
                        setJsonl(event.target.value);
                        setError('');
                    }} />
            </label>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="flex flex-wrap justify-end gap-2">
                <Button variant="secondary" disabled={busy} onClick={onClose}>关闭窗口</Button>
                <Button type="submit" disabled={busy || !choices.length}>{busy ? '正在导入…' : '开始导入'}</Button>
            </div>
        </form>
        {summary && <section className="mes-stack mt-4" aria-label="导入结果">
            <div className="flex flex-wrap gap-2" role="status">
                <Badge>总计 {summary.total}</Badge><Badge tone="ok">导入 {summary.imported}</Badge>
                <Badge tone="warning">重复 {summary.duplicates}</Badge><Badge tone="danger">失败 {summary.failed}</Badge>
            </div>
            <DataTable label="测试轮次" searchable={false} rowKey={(row) => row.line} rows={summary.results} columns={[
                { key: 'line', label: '起始行' }, { key: 'serial_no', label: '序列号' }, { key: 'run_id', label: '运行号' },
                { key: 'verdict', label: '判定', value: (row) => verdict[row.verdict] },
                { key: 'status', label: '导入结果', value: (row) => status[row.status] },
                { key: 'message', label: '说明', value: (row) => row.message ?? reports[row.report_status] },
            ]} />
        </section>}
    </AnimatedModal>;
}

export default function TestLogImportModal({ open, ...props }) {
    const { user } = useAuth();
    return open ? <ImportForm key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}:${props.workOrderId}:${props.unitId}:${props.stepNumber}`}
        {...props} /> : null;
}

export { TestLogImportModal };
