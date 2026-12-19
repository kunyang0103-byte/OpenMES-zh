import React, { useMemo } from 'react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { multipart } from './terminalApi.js';

function formatLocalDateTimeSeconds(date = new Date()) {
    const pad = (value) => String(value).padStart(2, '0');
    const day = [date.getFullYear(), pad(date.getMonth() + 1), pad(date.getDate())].join('-');
    return day + 'T' + [date.getHours(), date.getMinutes(), date.getSeconds()].map(pad).join(':');
}

export default function InlineTestPanel({ job, busy, action, request }) {
    const { test, mode, review_pending: reviewPending, measurement_definitions: definitions = [] } = job.next;
    const defaultEndedAt = useMemo(() => formatLocalDateTimeSeconds(), [test?.task, test?.started]);
    const canRun = job.mine && test?.can_test;
    const reviews = reviewPending && job.presented
        ? test.reports.filter((report) => report.status === 'review' && report.task_id === test.task) : [];
    const pendingReports = test?.reports.filter((report) => report.status === 'pending') ?? [];
    const submitUpload = (kind) => async (event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        const values = Object.fromEntries(data);
        values.original = form.elements.original.files[0];
        if (kind !== 'interrupt' && !values.original) return;
        if (kind === 'manual') {
            values.ended_at = new Date(values.ended_at).toISOString();
            values.measurements = definitions.length ? data.getAll('measurements').map((value) => value.trim())
                : values.measurements.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
        }
        if (await request('/test/' + kind, multipart({ task: test.task, ...values }))) form.reset();
    };
    return <section className="st-stack" aria-label="本台设备测试">
        <div className="st-heading"><h3>本台设备测试</h3>
            <Badge tone={test?.started ? 'ok' : 'info'}>{test?.started ? '仪器已开测' : test?.task ? '任务已登记' : '待登记'}</Badge>
        </div>
        {(!canRun || (test.task && !test.mine)) && !reviews.length && <p className="mes-muted">等待具备资质的本台测试员提交报告。</p>}
        {canRun && !test.task && <Button disabled={busy} onClick={() => action('test_open')}>登记测试任务</Button>}
        {canRun && test.mine && !test.started && <Button disabled={busy} onClick={() => action('test_start')}>登记仪器开测</Button>}
        {canRun && test.mine && test.started && <>
            {mode === 'manual' ? <form key={test.task} className="mes-form st-subpanel" onSubmit={submitUpload('manual')}>
                <h4>获准手录 · 实测数据</h4>
                <div className="st-fields">
                    <label className="st-field">仪器运行号<input name="run_key" required maxLength={120} /></label>
                    <label className="st-field">实测结束时间<input type="datetime-local" name="ended_at" step="1" defaultValue={defaultEndedAt} required /></label>
                    <label className="st-field">测试判定<select name="verdict"><option value="pass">合格</option>
                        <option value="fail">不合格</option><option value="rework">返工</option></select></label>
                </div>
                {definitions.length > 0 ? <div className="st-fields" aria-label="实测值录入顺序">
                    {definitions.map(({ id, name, label, unit, min, max }) => <label className="st-field" key={id}>
                        {label || name || id}{unit && ` (${unit})`}{min != null && ` · 下限 ${min}`}{max != null && ` · 上限 ${max}`}
                        <input name="measurements" required inputMode="decimal" autoComplete="off" />
                    </label>)}
                </div> : <label className="st-field">实测值（按工艺规定顺序，每行一项）
                    <textarea name="measurements" required rows={4} />
                </label>}
                <label className="st-field">手录原因<textarea name="reason" required maxLength={1500} /></label>
                <label className="st-field">原始记录文件<input type="file" name="original" required /></label>
                <Button disabled={busy} type="submit">提交手录及原件</Button>
            </form> : <>
                <form className="st-inline-form" onSubmit={async (event) => {
                    event.preventDefault();
                    const form = event.currentTarget;
                    const run_key = new FormData(form).get('run_key').trim();
                    if (run_key && await action('test_match', { run_key })) form.reset();
                }}>
                    <label className="st-field">核对仪器运行号<input name="run_key" maxLength={120} required list="st-run-keys" /></label>
                    <datalist id="st-run-keys">{pendingReports.map((row) => <option key={row.id} value={row.run_key} />)}</datalist>
                    <Button disabled={busy} type="submit">关联已收到报告</Button>
                </form>
                <form className="st-inline-form" onSubmit={submitUpload('upload')}>
                    <label className="st-field">设备报告 JSON / JSONL<input type="file" name="original" accept=".json,.jsonl,.ndjson,application/json" required /></label>
                    <Button disabled={busy} type="submit">上传设备报告</Button>
                </form>
            </>}
            {test.can_interrupt && <details><summary>中断测试</summary>
                <form className="mes-form" onSubmit={submitUpload('interrupt')}>
                    <label className="st-field">中断原因<textarea name="reason" required maxLength={1500} /></label>
                    <label className="st-field">原始记录文件（选填）<input type="file" name="original" /></label>
                    <Button disabled={busy} variant="danger" type="submit">登记中断</Button>
                </form>
            </details>}
        </>}
        {reviews.map((report) => <form className="mes-form" key={report.id} onSubmit={(event) => {
            event.preventDefault();
            action('test_review', { report: report.id, reason: new FormData(event.currentTarget).get('reason') });
        }}>
            <InlineAlert tone="warning" title={'待质量复核 · ' + report.run_key}>
                {report.reason}
                {report.comparison?.measurements?.filter((row) => row.pass === false).map((row) =>
                    <p key={row.id}>{row.id} · {String(row.value)} {row.unit} · 超出限值</p>)}
            </InlineAlert>
            <label className="st-field">质量复核意见<textarea name="reason" required maxLength={1500} /></label>
            <Button disabled={busy} type="submit" variant="danger">确认不合格并要求复测</Button>
        </form>)}
    </section>;
}
