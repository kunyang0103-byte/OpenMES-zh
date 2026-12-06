import { useRef } from 'react';
import { router, useForm } from '@inertiajs/react';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';

const root = '/operator/execution/test-reports';
const labels = { pending: '待核对', review: '待质量复核', recorded: '已登记' };
const verdicts = { pass: '合格', fail: '不合格', rework: '返工' };

function Field({ label, ...props }) {
    return (
        <label className="tr-input">
            <span>{label}</span>
            <input autoComplete="off" {...props} />
        </label>
    );
}

function ReportForm({ action, title, form, children }) {
    const element = useRef(null);
    return (
        <form
            ref={element}
            className="tr-action"
            onSubmit={(event) => {
                event.preventDefault();
                if (!form.processing) form.post(root + action, { preserveScroll: true, onSuccess: (page) => {
                    if (page.props.flash?.error) return;
                    element.current?.reset();
                    form.reset();
                } });
            }}
        >
            {children}
            {Object.values(form.errors).map((error) => <p key={error} role="alert">{error}</p>)}
            <button type="submit" className="tr-button" disabled={form.processing}>{title}</button>
        </form>
    );
}

function Claim({ step, station, unit }) {
    const form = useForm({ sn: '', unit_id: unit.serial_unit_id, number: step.number, station_id: station });
    return (
        <ReportForm action="/tasks" title="核对 SN 并领取测试任务" form={form}>
            <Field label="回扫本台出厂 SN" required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} value={form.data.sn}
                onChange={(event) => form.setData('sn', event.target.value)} />
            <p className="tr-note">当前整机 {unit.serial_no}</p>
        </ReportForm>
    );
}

function Upload({ station }) {
    const form = useForm({ station_id: station, original: null });
    return (
        <ReportForm action="/upload" title="上传设备原始报告" form={form}>
            <Field label="原始报告文件" type="file" required onChange={(event) => form.setData('original', event.target.files[0])} />
        </ReportForm>
    );
}

function Match({ task }) {
    const form = useForm({ run_key: '', confirmed: false });
    return (
        <ReportForm action={'/tasks/' + task + '/match'} title="按运行号关联本台" form={form}>
            <Field label="仪器唯一运行号" required maxLength={120} value={form.data.run_key}
                onChange={(event) => form.setData('run_key', event.target.value)} />
            <label>
                <input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData('confirmed', event.target.checked)} />
                已核对本次仪器屏幕与报告原件上的运行号
            </label>
        </ReportForm>
    );
}

function Start({ task }) {
    const form = useForm({});
    return <ReportForm action={'/tasks/' + task + '/start'} title="登记仪器已开测" form={form} />;
}

function Interrupt({ task }) {
    const form = useForm({ reason: '', original: null });
    return (
        <ReportForm action={'/tasks/' + task + '/interrupt'} title="登记测试中断" form={form}>
            <Field label="中断原因" required maxLength={1500} value={form.data.reason}
                onChange={(event) => form.setData('reason', event.target.value)} />
            <Field label="中断时的原始凭据（如有）" type="file" onChange={(event) => form.setData('original', event.target.files[0])} />
        </ReportForm>
    );
}

function Manual({ task, policy }) {
    const form = useForm({ run_key: '', verdict: '', ended_at: '', measurements: policy.measurements.map(() => ''), reason: '', original: null });
    form.transform((data) => ({ ...data, ended_at: data.ended_at ? new Date(data.ended_at).toISOString() : '' }));
    return (
        <ReportForm action={'/tasks/' + task + '/manual'} title="登记获准人工实测结果" form={form}>
            <Field label="唯一运行号" required maxLength={120} value={form.data.run_key}
                onChange={(event) => form.setData('run_key', event.target.value)} />
            <Field label="测试结束时间" required type="datetime-local" step="1" value={form.data.ended_at}
                onChange={(event) => form.setData('ended_at', event.target.value)} />
            {policy.measurements.map((spec, index) => (
                <Field key={spec.id} label={[spec.id, spec.unit].filter(Boolean).join(' · ')} required maxLength={200}
                    value={form.data.measurements[index]} onChange={(event) => form.setData(
                        'measurements', form.data.measurements.map((value, i) => i === index ? event.target.value : value),
                    )} />
            ))}
            <label className="tr-input">
                <span>原始判定</span>
                <select required value={form.data.verdict} onChange={(event) => form.setData('verdict', event.target.value)}>
                    <option value="">请选择</option>
                    <option value="pass">合格</option>
                    <option value="fail">不合格</option>
                    <option value="rework">返工</option>
                </select>
            </label>
            <Field label="手录说明" required maxLength={1500} value={form.data.reason}
                onChange={(event) => form.setData('reason', event.target.value)} />
            <Field label="原始凭据" type="file" required onChange={(event) => form.setData('original', event.target.files[0])} />
        </ReportForm>
    );
}

function Review({ id }) {
    const form = useForm({ reason: '' });
    return (
        <ReportForm action={'/' + id + '/review'} title="确认不合格并要求复测" form={form}>
            <Field label="质量处置说明" required maxLength={1500} value={form.data.reason}
                onChange={(event) => form.setData('reason', event.target.value)} />
        </ReportForm>
    );
}

export default function TestReportPanel({ step, report, unit, canOpen, canRun = true }) {
    const policy = step.test_report;
    if (!policy || !report) return null;
    const record = policy.mode === 'manual' ? <Manual key={report.task} task={report.task} policy={policy} />
        : <><Upload key={report.station} station={report.station} /><Match key={report.task} task={report.task} /></>;
    return (
        <section className="tr-item">
            <h3>本工位测试</h3>
            <p>{policy.min_reports} 份独立合格报告 · {report.satisfied ? '报告齐备' : '等待合格报告'}</p>
            {policy.measurements.length > 0 && <details>
                <summary>查看检测项目和工艺限值</summary>
                {policy.measurements.map((spec) => (
                    <p key={spec.id}>
                        {spec.id} {spec.unit}{spec.min != null && ' · 下限 ' + spec.min}{spec.max != null && ' · 上限 ' + spec.max}
                    </p>
                ))}
            </details>}
            {report?.task && <p>测试任务号 <code>{report.task}</code></p>}
            {report?.task && <p>{report.started ? '已登记仪器开测' : '等待仪器实际开测'}</p>}
            {!report.satisfied && report.can_test && !report.task && unit?.serial_no && canOpen && (
                <Claim key={unit.serial_unit_id} step={step} station={report.station} unit={unit} />
            )}
            {canRun && !report.satisfied && report.can_test && report.mine && (
                <>
                    {!report.started && <>
                        <p>在仪器上开始测试后，登记本台开测。</p>
                        <Start key={report.task + '-start'} task={report.task} />
                    </>}
                    <details open={report.started || undefined}>
                        <summary>登记已完成测试的报告</summary>
                        {record}
                    </details>
                    {report.can_interrupt && <details>
                        <summary>登记仪器中断</summary>
                        <Interrupt key={report.task + '-interrupt'} task={report.task} />
                    </details>}
                </>
            )}
            {report.task && !report.satisfied && (
                <button className="tr-button tr-secondary" type="button" onClick={() => router.reload()}>刷新设备报告</button>
            )}
            {(report?.can_test || report?.can_review) && report.ended.map((previous) => (
                <p key={previous.id}>
                    已作废任务 {previous.id} · {previous.void_reason}
                    {previous.void_evidence_id && (
                        <> · <a href={root + '/' + previous.void_evidence_id + '/original'}>获取中断凭据</a></>
                    )}
                </p>
            ))}
            {(report?.reports ?? []).map((row) => (
                <article className="tr-test" key={row.id}>
                    <strong>{row.run_key || row.filename} · {labels[row.status]}</strong>
                    {row.intake === 'upload' && <p>设备原报告上传</p>}
                    {row.reason && <p>{row.reason}</p>}
                    {row.status === 'review' && row.comparison && (
                        <>
                            <p>原始判定 {verdicts[row.comparison.reported_verdict] ?? '未声明'}</p>
                            {row.comparison.measurements.map((item) => (
                                <p key={item.id}>
                                    {item.id} {String(item.value)} {item.unit}{item.pass === false && ' · 超出工艺限值'}
                                </p>
                            ))}
                        </>
                    )}
                    {row.attached_by && <p>关联人 {row.attached_by}</p>}
                    {(report.mine || report.can_review || (report.can_test && !row.task_id)) && (
                        <a href={root + '/' + row.id + '/original'}>获取原始报告</a>
                    )}
                    {canRun && row.status === 'review' && report.can_review && row.task_id === report.task && <Review id={row.id} />}
                </article>
            ))}
        </section>
    );
}
