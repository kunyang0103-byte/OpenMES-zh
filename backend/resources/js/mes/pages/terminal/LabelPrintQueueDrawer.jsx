import React, { useCallback, useEffect, useState } from 'react';
import { AnimatedDrawer, AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { storageKey } from '../../lib/appPath.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { ApprovalFields, StationModal, takeApproval, useObjectUrl, useStationDocument } from './TerminalUI.jsx';

const typeNames = { unit: '整机', component: '核心件', carton: '箱', pallet: '托盘' };

export function LabelReprintModal({ job, request, busy, close, previewReprint }) {
    const [mode, setMode] = useState('readable');
    const readable = mode === 'readable';
    function submit(event) {
        event.preventDefault();
        if (busy) return;
        const form = event.currentTarget;
        const fields = form.elements;
        request('/label-reprint', {
            unit_id: job.unit, mode, reason: fields.reason.value.trim(),
            ...(readable ? { scan: fields.scan.value.trim() } : { evidence: fields.evidence.value.trim(), ...takeApproval(form) }),
        }, 'POST', { unfocused: true, message: '已核准补打整机标签。', accept: previewReprint });
    }
    return <StationModal open title="补打整机标签" onClose={close}>
        <strong>{job.serial} · {job.step_name}</strong>
        <div className="mes-button-row">
            <Button disabled={busy} aria-pressed={readable} variant={readable ? 'primary' : 'secondary'}
                onClick={() => setMode('readable')}>原标可读</Button>
            <Button disabled={busy} aria-pressed={!readable} variant={readable ? 'secondary' : 'primary'}
                onClick={() => setMode('unreadable')}>原标损毁</Button>
        </div>
        <form className="mes-form" onSubmit={submit}>
            {readable ? <label className="st-field">原标可读：请回扫损坏标签上的原 SN
                <input name="scan" autoFocus required autoComplete="off" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
            </label> : <>
                <InlineAlert tone="warning">原标损毁：需主管或质量员二次刷牌核验</InlineAlert>
                <label className="st-field">核实依据<textarea name="evidence" required maxLength={500} /></label>
            </>}
            <label className="st-field">补打原因<textarea name="reason" required maxLength={500} /></label>
            {!readable && <ApprovalFields forceSecondary />}
            <Button type="submit" disabled={busy}>确认补打并预览</Button>
        </form>
    </StationModal>;
}

// Keep only recent clear markers so a poll cannot immediately requeue a printed label.
function pruneQueue(queue) {
    const cleared = Object.entries(queue).filter(([, job]) => job.cleared)
        .sort(([, a], [, b]) => (b.clearedAt ?? 0) - (a.clearedAt ?? 0));
    for (const [id] of cleared.slice(100)) delete queue[id];
    return queue;
}

export function useLabelQueue(stationId) {
    const queueKey = storageKey('mes:station-labels:' + stationId);
    const [stored, setStored] = useState(() => {
        try { return pruneQueue(JSON.parse(localStorage.getItem(queueKey)) ?? {}); } catch { return {}; }
    });
    useEffect(() => {
        try { localStorage.setItem(queueKey, JSON.stringify(stored)); } catch { /* Browser storage can be blocked. */ }
    }, [queueKey, stored]);
    const add = useCallback((labels) => setStored((previous) => {
        const next = { ...previous };
        let changed = false;
        for (const job of labels) {
            if (next[job.id]?.cleared || next[job.id]?.status === 'printed') continue;
            if (JSON.stringify(next[job.id]) === JSON.stringify(job)) continue;
            next[job.id] = job;
            changed = true;
        }
        return changed ? next : previous;
    }), []);
    const jobs = Object.values(stored).filter((job) => !job.cleared);
    return { jobs, add, clearPrinted: () => setStored((previous) => pruneQueue(Object.fromEntries(Object.entries(previous)
        .map(([id, job]) => [id, job.status === 'printed' ? { cleared: true, clearedAt: Date.now() } : job])))) };
}

export default function LabelPrintQueueDrawer({ open, close, queue, preview, show, sessionId, mark, busy }) {
    const [preferZpl, setZpl] = useState(false);
    const current = preview && (queue.jobs.find((job) => job.id === preview.id) ?? preview);
    const zpl = preferZpl && Boolean(current?.zpl_url);
    const path = current && (zpl ? current.zpl_url : current.document_url);
    const document = useStationDocument(path, sessionId, zpl ? 'zpl' : 'pdf');
    const pdf = useObjectUrl(document?.type === 'pdf' ? document.data : null);
    const closePreview = () => { show(null); setZpl(false); };
    return <>
        <AnimatedDrawer open={open} onClose={close} title="待打标签">
            <div className="st-stack">
                {queue.jobs.length === 0 && <p className="mes-muted">标签队列为空。</p>}
                {queue.jobs.map((job) => <article className="st-subpanel st-stack" key={job.id}>
                    <div className="st-heading">
                        <strong>{typeNames[job.type]}标签 · {job.code ?? job.subject_id}</strong>
                        <Badge tone={job.status === 'printed' ? 'ok' : 'warning'}>{job.status === 'printed' ? '已处理' : '待处理'}</Badge>
                    </div>
                    <div className="mes-button-row">
                        <Button variant="secondary" disabled={!sessionId} onClick={() => { setZpl(false); show(job); }}>预览标签</Button>
                        {job.status !== 'printed' && <Button disabled={busy || !sessionId} onClick={() => mark(job)}>标为已处理</Button>}
                    </div>
                </article>)}
                {queue.jobs.some((job) => job.status === 'printed') && <Button variant="secondary" onClick={queue.clearPrinted}>清理已处理</Button>}
            </div>
        </AnimatedDrawer>
        <AnimatedModal open={Boolean(preview)} title="打印标签" onClose={closePreview}>
            {current && <div className="st-stack">
                {current.type === 'component' && <InlineAlert tone="warning" title={'补录 SN · ' + current.code}>
                    按 80×60 毫米打印，将标签贴到核心件实物上，再回扫标签绑定。
                </InlineAlert>}
                {document?.error && <InlineAlert tone="danger">{document.error.message}</InlineAlert>}
                {current.zpl_url && <div className="mes-button-row">
                    <Button variant={!zpl ? 'primary' : 'secondary'} onClick={() => setZpl(false)}>PDF</Button>
                    <Button variant={zpl ? 'primary' : 'secondary'} onClick={() => setZpl(true)}>ZPL</Button>
                </div>}
                {path && !document && <p role="status">读取标签…</p>}
                {zpl && document?.data && <pre className="st-zpl">{document.data}</pre>}
                {pdf && <>
                    <a className="mes-button mes-button--primary" href={pdf} target="_blank" rel="noreferrer">在新标签页打开并打印</a>
                    <iframe className="st-pdf" src={pdf} title="标签 PDF 预览" />
                </>}
                {current.status !== 'printed' && <Button variant="secondary" disabled={busy} onClick={async () => {
                    if (await mark(current)) closePreview();
                }}>打印完成</Button>}
            </div>}
        </AnimatedModal>
    </>;
}
