import { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import ShopfloorShell from '../../../components/operator/ShopfloorShell';

const base = '/operator/production-time';
const input = 'min-h-10 rounded border border-slate-300 px-3 py-2';
const button = 'min-h-10 rounded bg-slate-800 px-3 py-2 text-white disabled:opacity-50';
const card = 'space-y-3 rounded-lg border border-slate-200 p-4';
const duration = (seconds) =>
    `${Math.floor(seconds / 3600)} 小时 ${Math.floor(seconds / 60) % 60} 分 ${seconds % 60} 秒`;
const correctionStates = {
    pending: '待确认',
    approved: '已通过',
    rejected: '已驳回',
};
const segmentStates = {
    active: '计时中',
    missing_end: '缺少结束记录',
    closed: '已结算',
};
const stamp = (value) => value || '—';

function Errors({ errors }) {
    const messages = Object.values(errors || {});
    return (
        messages.length > 0 && (
            <p role="alert" className="text-sm text-red-700">
                {messages.join('。')}
            </p>
        )
    );
}

function Shift({ shift }) {
    return (
        <section className={card}>
            <h2 className="text-lg font-semibold">
                {shift.name} · {shift.start} 至 {shift.end}
            </h2>
            <p>
                整机完工 {shift.completed_units} 台 · 工序完工 {shift.completed_steps} 次 · 未结算时段{' '}
                {shift.pending} 条
            </p>
            <div className="grid gap-3 md:grid-cols-2">
                {[
                    ['个人工时', shift.workers],
                    ['工位设备占用', shift.equipment],
                ].map(([title, rows]) => (
                    <div key={title} className="rounded bg-slate-50 p-3">
                        <h3 className="font-medium">{title}</h3>
                        {rows.length ? (
                            rows.map((row) => (
                                <p key={row.id}>
                                    {row.label} · {duration(row.seconds)}
                                </p>
                            ))
                        ) : (
                            <p>暂无结算时段</p>
                        )}
                    </div>
                ))}
            </div>
            {shift.segments.length > 0 && (
                <details>
                    <summary>查看逐台时段</summary>
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead>
                                <tr>
                                    {[
                                        '工单',
                                        '整机',
                                        '工序 / 周次',
                                        '实际工位',
                                        '计时对象',
                                        '起止时间',
                                        '状态',
                                    ].map((title) => (
                                        <th key={title} className="p-2">
                                            {title}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {shift.segments.map((row) => (
                                    <tr key={row.id} className="border-t">
                                        <td className="p-2">{row.order_no}</td>
                                        <td className="p-2">{row.serial_no || row.psn}</td>
                                        <td className="p-2">
                                            {row.step_no} / {row.cycle}
                                        </td>
                                        <td className="p-2">
                                            {row.station_code} · {row.station}
                                        </td>
                                        <td className="p-2">{row.person || '设备占用'}</td>
                                        <td className="p-2">
                                            {row.started_at} 至 {stamp(row.ended_at)}
                                        </td>
                                        <td className="p-2">
                                            {row.source === 'correction'
                                                ? '主管确认补正'
                                                : segmentStates[row.state]}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </details>
            )}
        </section>
    );
}

function Report({ lines, line, date, report }) {
    const [selectedLine, setSelectedLine] = useState(line || '');
    const [day, setDay] = useState(date);
    return (
        <>
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(base, { line: selectedLine, date: day });
                }}
            >
                <label className="grid gap-1">
                    产线
                    <select
                        className={input}
                        value={selectedLine}
                        onChange={(event) => setSelectedLine(event.target.value)}
                    >
                        {lines.map((row) => (
                            <option key={row.id} value={row.id}>
                                {row.name}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    班次业务日期
                    <input
                        className={input}
                        type="date"
                        required
                        value={day}
                        onChange={(event) => setDay(event.target.value)}
                    />
                </label>
                <button className={button} disabled={!selectedLine}>
                    查看班报
                </button>
                <button
                    className={button}
                    type="button"
                    disabled={!report?.shifts.length}
                    onClick={() => window.print()}
                >
                    打印班报
                </button>
            </form>
            <h2 className="text-lg font-semibold">
                {lines.find((row) => row.id === line)?.name} · {date}
            </h2>
            {report?.shifts.map((shift) => (
                <Shift key={shift.start} shift={shift} />
            ))}
            {!report?.shifts.length && <p>该业务日期暂无逐台计时或完工记录。</p>}
            {(report?.issues.length > 0 || report?.holds.length > 0) && (
                <section className={card}>
                    <h2 className="font-semibold">班次异常</h2>
                    {[...report.issues, ...report.holds].map((row, index) => (
                        <p key={index}>
                            {row.order} · {row.reason} · {row.started_at} 至 {row.ended_at || '待解除'}
                        </p>
                    ))}
                </section>
            )}
        </>
    );
}

function CorrectionRequest({ unit, passes, segments }) {
    const form = useForm({
        serial: unit,
        pass_id: passes[0]?.id || '',
        kind: 'person',
        segment_id: '',
        started_at: '',
        ended_at: '',
        reason: '',
    });
    const choices = segments.filter((segment) => Number(segment.pass_id) === Number(form.data.pass_id));
    return (
        <form
            className={card}
            onSubmit={(event) => {
                event.preventDefault();
                form.post(base + '/corrections', {
                    preserveScroll: true,
                    onSuccess: () => form.reset('started_at', 'ended_at', 'reason', 'segment_id'),
                });
            }}
        >
            <h2 className="font-semibold">{unit} · 登记补正申请</h2>
            <div className="flex flex-wrap gap-3">
                <label className="grid gap-1">
                    工序
                    <select
                        className={input}
                        required
                        value={form.data.pass_id}
                        onChange={(event) =>
                            form.setData({
                                ...form.data,
                                pass_id: event.target.value,
                                segment_id: '',
                            })
                        }
                    >
                        {passes.map((row) => (
                            <option key={row.id} value={row.id}>
                                {row.step} · 第 {row.cycle} 周次
                            </option>
                        ))}
                    </select>
                </label>
                <label className="grid gap-1">
                    已有时段
                    <select
                        className={input}
                        value={form.data.segment_id}
                        onChange={(event) => {
                            const row = choices.find((segment) => segment.id === Number(event.target.value));
                            form.setData({
                                ...form.data,
                                segment_id: event.target.value,
                                started_at: row ? row.started_at.replace(' ', 'T') : '',
                                ended_at: row?.ended_at ? row.ended_at.replace(' ', 'T') : '',
                            });
                        }}
                    >
                        <option value="">新增漏扫时段</option>
                        {choices.map((row) => (
                            <option key={row.id} value={row.id}>
                                {row.person || '设备占用'} · {row.started_at} 至{' '}
                                {row.ended_at || '缺少结束记录'}
                            </option>
                        ))}
                    </select>
                </label>
                {!form.data.segment_id && (
                    <label className="grid gap-1">
                        计时对象
                        <select
                            className={input}
                            value={form.data.kind}
                            onChange={(event) => form.setData('kind', event.target.value)}
                        >
                            <option value="person">本人实际参与</option>
                            <option value="equipment">工位设备占用</option>
                        </select>
                    </label>
                )}
                <label className="grid gap-1">
                    实际开始时间
                    <input
                        className={input}
                        type="datetime-local"
                        step="1"
                        required
                        value={form.data.started_at}
                        onChange={(event) => form.setData('started_at', event.target.value)}
                    />
                </label>
                <label className="grid gap-1">
                    实际结束时间
                    <input
                        className={input}
                        type="datetime-local"
                        step="1"
                        required
                        value={form.data.ended_at}
                        onChange={(event) => form.setData('ended_at', event.target.value)}
                    />
                </label>
            </div>
            <label className="grid gap-1">
                漏扫原因和实际时段依据
                <textarea
                    className={input}
                    maxLength={1000}
                    required
                    value={form.data.reason}
                    onChange={(event) => form.setData('reason', event.target.value)}
                />
            </label>
            <Errors errors={form.errors} />
            <button className={button} disabled={form.processing}>
                提交主管确认
            </button>
        </form>
    );
}

function Review({ row, canReview }) {
    const form = useForm({
        serial: row.serial_no || row.psn,
        note: '',
        decision: '',
    });
    function submit(decision) {
        form.transform((data) => ({ ...data, decision }));
        form.post(`${base}/corrections/${row.id}`, { preserveScroll: true });
    }
    return (
        <article className={card}>
            <h3 className="font-medium">
                {form.data.serial} · 工序 {row.step_no} · {row.person || '工位设备占用'} ·{' '}
                {correctionStates[row.state]}
            </h3>
            <p>
                {row.started_at} 至 {row.ended_at} · {row.requester}申请
            </p>
            <p>{row.reason}</p>
            {row.reviewer && (
                <p>
                    {row.reviewer} · {row.review_note}
                </p>
            )}
            {canReview && row.state === 'pending' && (
                <div className="flex flex-wrap items-center gap-2">
                    <input
                        className={input}
                        aria-label="确认意见"
                        placeholder="确认意见"
                        maxLength={1000}
                        value={form.data.note}
                        onChange={(event) => form.setData('note', event.target.value)}
                    />
                    <button
                        className={button}
                        disabled={form.processing || !form.data.note.trim()}
                        onClick={() => submit('approve')}
                    >
                        通过
                    </button>
                    <button
                        className={button}
                        disabled={form.processing || !form.data.note.trim()}
                        onClick={() => submit('reject')}
                    >
                        驳回
                    </button>
                    <Errors errors={form.errors} />
                </div>
            )}
        </article>
    );
}

function Corrections({ serial, unit, passes, segments, requests, canReview, actorId }) {
    const [scan, setScan] = useState(serial || '');
    return (
        <>
            <form
                className="flex flex-wrap items-end gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    router.get(base + '/corrections', { serial: scan });
                }}
            >
                <label className="grid gap-1">
                    整机过程码或成品 SN
                    <input
                        className={input}
                        required
                        maxLength={100}
                        autoComplete="off"
                        value={scan}
                        onChange={(event) => setScan(event.target.value)}
                    />
                </label>
                <button className={button}>查询整机</button>
                {serial && (
                    <Link className="p-2 underline" href={base + '/corrections'}>
                        查看补正列表
                    </Link>
                )}
            </form>
            {unit && passes.length > 0 && (
                <CorrectionRequest key={unit} unit={unit} passes={passes} segments={segments} />
            )}
            {serial && !passes.length && <p>未找到可补正的工序记录。</p>}
            <h2 className="text-lg font-semibold">{canReview ? '补正审批' : '我的补正申请'}</h2>
            {requests.map((row) => (
                <Review
                    key={row.id}
                    row={row}
                    canReview={canReview && row.requested_by !== actorId && row.user_id !== actorId}
                />
            ))}
            {!requests.length && <p>暂无补正记录。</p>}
        </>
    );
}

export default function ProductionTime(props) {
    const corrections = props.mode === 'corrections';
    const title = corrections ? '工时补正' : '逐台生产班报';
    const { errors } = usePage().props;
    return (
        <ShopfloorShell>
            <Head title={title} />
            <main className="mx-auto max-w-6xl space-y-4 px-4 pb-8">
                <h1 className="text-2xl font-semibold">{title}</h1>
                <nav className="flex gap-4 print:hidden">
                    <Link className={corrections ? 'underline' : 'font-semibold'} href={base}>
                        逐台生产班报
                    </Link>
                    <Link
                        className={corrections ? 'font-semibold' : 'underline'}
                        href={base + '/corrections'}
                    >
                        工时补正
                    </Link>
                </nav>
                <Errors errors={errors} />
                {corrections ? <Corrections {...props} /> : <Report {...props} />}
            </main>
        </ShopfloorShell>
    );
}
