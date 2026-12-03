import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import QualitySignatureDialog from '../../components/QualitySignatureDialog';

const base = '/production-containment';
const areaNames = { quality: '质量', engineering: '工艺', warehouse: '仓库', equipment: '设备' };
const impactNames = { unit: '单台', line: '整线', delivery: '交期风险' };
const card = 'space-y-3 rounded-lg border border-om-line bg-om-surface p-4';
const button = 'rounded-md border border-om-accent px-3 py-2 font-medium text-om-accent';
const input = 'w-full rounded-md border border-om-line bg-om-surface p-2';
const statusNames = { blocked: '冻结', scrapped: '报废', completed: '完工', in_production: '生产中', shipped: '已发运' };

export default function Containment({ quality, operate, query, impact, stop, stopHistory, unit, unitParts, recoveries, workRecords, corrections, issueTypes, queue }) {
    const { errors, flash } = usePage().props;
    const [signature, setSignature] = useState(null);
    const [lot, setLot] = useState(query.lot ?? '');
    const [serial, setSerial] = useState(query.serial ?? '');
    const sign = (action, id, data, title) => setSignature({
        actionUrl: base + '/' + action + '/' + id + '/sign',
        challengeUrl: base + '/' + action + '/' + id + '/challenge',
        data,
        title,
    });
    const search = (key, value) => router.get(base, { [key]: value.trim() });
    return (
        <main className="mx-auto max-w-6xl space-y-4 px-4 py-8 text-om-ink">
            <Head title="异常与质量停用" />
            <header className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">异常与质量停用</h1>
                <Link className="text-om-accent" href="/operator/execution?area=quality">生产工作台</Link>
            </header>
            {flash?.success && <p role="status">{flash.success}</p>}
            {Object.keys(errors ?? {}).length > 0 && <p role="alert" className="text-om-blocked">{Object.values(errors).join(' ')}</p>}
            <div className="grid gap-4 md:grid-cols-2">
                {quality && <Lookup kind="物料批次" value={lot} onChange={setLot} onSubmit={() => search('lot', lot)} />}
                <Lookup kind="整机 SN 或过程码" value={serial} onChange={setSerial} onSubmit={() => search('serial', serial)} />
            </div>
            {query.lot && !impact && <p>未找到该物料批次。</p>}
            {query.serial && !unit && <p>未找到该整机。</p>}

            {impact && <section className={card}>
                <h2 className="text-lg font-semibold">{impact.lot.lot_number} · {impact.lot.material?.name}</h2>
                <div className="flex flex-wrap gap-4">
                    <span>已确认直接装配 {impact.totals.direct_units}</span>
                    <span>包含受影响部件 {impact.totals.parent_units}</span>
                    <span>批次耗用候选 {impact.batch_level.totals.candidate_units}</span>
                </div>
                {impact.truncated && <p role="status">当前结果已达查询上限。</p>}
                <ul className="divide-y divide-om-line">
                    {[...impact.direct_units, ...impact.parent_units].map((row) => (
                        <li key={row.id} className="py-2">
                            <Link href={base + '?serial=' + encodeURIComponent(row.serial_no ?? row.psn)} className="font-mono text-om-accent">{row.serial_no ?? row.psn}</Link>
                            {' · '}{row.work_order?.order_no} · {row.depth ? '上层装配' : '直接装配'} · {row.status === 'shipped' ? '已发运，待追查' : statusNames[row.status] ?? row.status}
                        </li>
                    ))}
                </ul>
                {impact.batch_level.work_orders.length > 0 && <details>
                    <summary>按生产批次核实候选设备</summary>
                    <ul>
                        {impact.batch_level.work_orders.flatMap((row) => row.batches.map((batch) => <li key={batch.id}>
                            {row.work_order?.order_no} · {batch.batch_number} · 候选 {batch.candidate_units} · 直接证实 {batch.bound_units}
                        </li>))}
                    </ul>
                </details>}
                {stop ? <ActionForm label="本人签署放行" submit={(data) => sign('lot-release', stop.id, data, '放行批次停用')}>
                    <Reason />
                </ActionForm> : <ActionForm label="停用批次并冻结相关在制设备" submit={(data) => router.post(base + '/lots/' + impact.lot.id + '/stop', data)}>
                    <Reason />
                </ActionForm>}
                {stopHistory.length > 0 && <details open>
                    <summary>质量停用及放行记录</summary>
                    <ul>{stopHistory.map((row) => <li className="py-1" key={row.id}>#{row.id} · {row.stopped_at} · {row.reason}
                        {row.released_at && <> · 放行 {row.released_at} · {row.release_reason}</>}</li>)}</ul>
                </details>}
            </section>}

            {unit && <>
                <section className={card}>
                    <h2 className="text-lg font-semibold">{unit.serial_no ?? unit.psn} · {statusNames[unit.status] ?? unit.status}</h2>
                    {unitParts.length > 0 && <details open><summary>实际用料</summary>
                        <ul>{unitParts.map((part) => <li key={part.id} className="py-1">
                            {part.parent} · {part.identifier} · {part.material} · {part.lot_number
                                ? <Link href={base + '?lot=' + encodeURIComponent(part.lot_number)} className="text-om-accent">{part.lot_number}</Link> : '未登记批次'}
                            {part.unbound_at && ' · 已拆下'}
                        </li>)}</ul>
                    </details>}
                    {recoveries.filter((row) => row.removed_at || row.approved_at || unit.status === 'scrapped').map((row) => (
                        <div className="space-y-2 border-t border-om-line py-2" key={row.id}>
                            <p><strong>{row.identifier}</strong> · {Number(row.quantity)} · {row.decision
                                ? (row.decision === 'released' ? '已判定回库' : '不合格') : (row.removed_at ? '拆下待判' : (row.approved_at ? '已批准待拆' : '待指定'))}</p>
                            {quality && unit.status === 'scrapped' && !row.approved_at && !row.unbound_at &&
                                <ActionForm label="指定拆回此部件" submit={(data) => router.post(base + '/bindings/' + row.id + '/approve', data)}><Reason /></ActionForm>}
                            {operate && row.approved_at && !row.removed_at &&
                                <ActionForm label="登记拆回" submit={(data) => router.post(base + '/bindings/' + row.id + '/remove', data)}>
                                    <label>扫描部件 SN 或批次<input name="part" className={input} required /></label><Reason />
                                </ActionForm>}
                            {quality && row.removed_at && !row.decision && <RecoveryForm submit={(data) => sign('recovery-decide', row.id, data, '拆件质量判定')} />}
                        </div>
                    ))}
                </section>

                {(quality || operate) && !['scrapped', 'shipped'].includes(unit.status) && <section className={card}>
                    <h2 className="text-lg font-semibold">归口现场异常</h2>
                    <ActionForm label="登记或沿用待办" submit={(data) => router.post(base + '/units/' + unit.id + '/issue', data)}>
                        <label>责任归口<select name="owner_area" className={input}>{Object.entries(areaNames).map(([key, value]) => <option key={key} value={key}>{value}</option>)}</select></label>
                        <label>影响范围<select name="impact" className={input}>{Object.entries(impactNames).map(([key, value]) => <option key={key} value={key}>{value}</option>)}</select></label>
                        <label>已有异常编号<input name="existing_issue_id" type="number" min="1" className={input} /></label>
                        <label>异常类型<select name="issue_type_id" className={input}><option value="">请选择</option>{issueTypes.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}</select></label>
                        <label>标题<input name="title" maxLength="255" className={input} /></label>
                        <label>说明<textarea name="description" maxLength="2000" className={input} /></label>
                    </ActionForm>
                </section>}

                {workRecords.length > 0 && <section className={card}>
                    <h2 className="text-lg font-semibold">完工生产记录更正</h2>
                    {workRecords.map((record) => <details key={record.id}>
                        <summary>工序 {record.step_no} · 第 {record.cycle} 轮</summary>
                        {Object.entries(record.fields).map(([field, previous]) =>
                            <ActionForm key={field + ':' + previous} label="本人签署更正" submit={(data) => sign('record-correct', record.id, { ...data, field, previous }, '更正完工生产记录')}>
                                <label>{field}<input className={input} name="value" required maxLength="250" defaultValue={previous} /></label><Reason />
                            </ActionForm>)}
                    </details>)}
                    {corrections.length > 0 && <ul>{corrections.map((row) => <li key={row.id}>
                        {row.corrected_at} · {row.field_key} · {row.original_value} → {row.corrected_value} · {row.reason}
                    </li>)}</ul>}
                </section>}
            </>}

            {queue && <section className={card}>
                <h2 className="text-lg font-semibold">本岗未结异常</h2>
                {queue.data.length ? <ul className="divide-y divide-om-line">
                    {queue.data.map((row) => <li key={row.issue_id} className="py-2">
                        <p><strong>#{row.issue_id} {row.title}</strong> · {areaNames[row.owner_area]} · {impactNames[row.impact]}{row.impact !== 'unit' && ' · 已升级 PMC'}</p>
                        <p>{[row.order_no, row.serial_no ?? row.psn, row.shift, row.created_at].filter(Boolean).join(' · ')}</p>
                        <p>{row.description}</p>
                    </li>)}
                </ul> : <p>暂无未结异常。</p>}
                <div className="flex gap-3">
                    {queue.prev_page_url && <Link href={queue.prev_page_url}>上一页</Link>}
                    {queue.next_page_url && <Link href={queue.next_page_url}>下一页</Link>}
                </div>
            </section>}
            {signature && <QualitySignatureDialog request={signature} title={signature.title} onClose={() => setSignature(null)} onSuccess={() => setSignature(null)} />}
        </main>
    );
}

function Lookup({ kind, value, onChange, onSubmit }) {
    return <form className={card} onSubmit={(event) => { event.preventDefault(); onSubmit(); }}>
        <label className="grid gap-1">{kind}<input className={input + ' font-mono'} value={value}
            onChange={(event) => onChange(event.target.value)} required /></label>
        <button className={button}>查询</button>
    </form>;
}

function ActionForm({ label, submit, children }) {
    return <form className="grid max-w-2xl gap-2 py-2" onSubmit={(event) => {
        event.preventDefault();
        submit(Object.fromEntries(new FormData(event.currentTarget).entries()));
    }}>
        {children}
        <button className={button + ' justify-self-start'}>{label}</button>
    </form>;
}

function Reason() {
    return <label>原因<textarea required maxLength="1000" name="reason" className={input} /></label>;
}

function RecoveryForm({ submit }) {
    const [passed, setPassed] = useState(true);
    return <ActionForm label="本人签署判定" submit={(data) => submit({ ...data, passed })}>
        <label>质量判定<select className={input} value={passed ? 'pass' : 'reject'} onChange={(event) => setPassed(event.target.value === 'pass')}>
            <option value="pass">合格回库</option><option value="reject">不合格</option>
        </select></label>
        {passed && <label>扫描回库库位<input className={input} name="location" maxLength="100" required /></label>}
        <Reason />
    </ActionForm>;
}
