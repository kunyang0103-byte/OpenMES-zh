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

const QUEUE_LIMIT = 200;
const HISTORY_MS = 24 * 60 * 60 * 1000;

function completed(job) {
    return job.cleared || job.status === 'printed';
}

function recordedAt(job) {
    return job.clearedAt ?? job.printedAt ?? (Date.parse(job.printed_at) || job.queuedAt || 0);
}

// Preserve pending work first. The short-lived clear markers suppress immediate
// re-enqueue on the next desk read without retaining document URLs.
function pruneQueue(queue, owner, limit = QUEUE_LIMIT) {
    const cutoff = Date.now() - HISTORY_MS;
    const entries = Object.entries(queue);
    const keep = entries.filter(([, job]) => job && typeof job === 'object' && (!completed(job)
        || (job.owner === owner && recordedAt(job) > cutoff)));
    if (keep.length > limit) {
        keep.sort(([, a], [, b]) => Number(Boolean(completed(b))) - Number(Boolean(completed(a)))
            || recordedAt(a) - recordedAt(b));
        return Object.fromEntries(keep.slice(-limit));
    }
    return keep.length === entries.length ? queue : Object.fromEntries(keep);
}

function readQueue(key, owner) {
    try {
        const value = JSON.parse(localStorage.getItem(key));
        return value && typeof value === 'object' && !Array.isArray(value) ? pruneQueue(value, owner) : {};
    } catch { return {}; }
}

function persistQueue(key, entries, owner) {
    let saved = entries;
    for (;;) {
        try {
            localStorage.setItem(key, JSON.stringify(saved));
            return saved === entries;
        } catch (error) {
            const size = Object.keys(saved).length;
            if (size <= 1 || (error.name !== 'QuotaExceededError' && error.code !== 22)) return false;
            saved = pruneQueue(saved, owner, Math.ceil(size / 2));
        }
    }
}

export function useLabelQueue(stationId, owner, sessionId) {
    const queueKey = storageKey('mes:station-labels:' + stationId);
    const [queue, setQueue] = useState(() => ({ queueKey, owner, sessionId, entries: readQueue(queueKey, owner) }));
    const [storageLimited, setStorageLimited] = useState(false);
    // A session identifier is a credential. Only the non-secret operator/shift
    // revision (owner) is stored. Compare the live session in memory only.
    if (queue.queueKey !== queueKey || queue.owner !== owner || queue.sessionId !== sessionId) {
        const entries = queue.queueKey !== queueKey ? readQueue(queueKey, owner)
            : Object.fromEntries(Object.entries(queue.entries).filter(([, job]) => !completed(job)));
        setQueue({ queueKey, owner, sessionId, entries });
    }
    useEffect(() => {
        setStorageLimited(!persistQueue(queueKey, queue.entries, owner));
    }, [queueKey, owner, queue.entries]);
    useEffect(() => {
        const timer = setInterval(() => setQueue((previous) => {
            const entries = pruneQueue(previous.entries, previous.owner);
            return entries === previous.entries ? previous : { ...previous, entries };
        }), 60_000);
        return () => clearInterval(timer);
    }, []);

    const add = useCallback((labels) => setQueue((previous) => {
        if (previous.queueKey !== queueKey || previous.sessionId !== sessionId || previous.owner !== owner) return previous;
        const next = { ...previous.entries };
        let changed = false;
        const now = Date.now();
        for (const job of labels) {
            const existing = next[job.id];
            if (existing && completed(existing)) continue;
            const item = job.status === 'printed'
                ? { ...job, printedAt: Date.parse(job.printed_at) || now, owner }
                : { ...job, queuedAt: existing?.queuedAt ?? now };
            if (existing && JSON.stringify(existing) === JSON.stringify(item)) continue;
            next[job.id] = item;
            changed = true;
        }
        if (!changed) return previous;
        const entries = pruneQueue(next, owner);
        return { ...previous, entries };
    }), [queueKey, owner, sessionId]);

    const jobs = Object.values(queue.entries).filter((job) => !job.cleared);
    const clearPrinted = () => setQueue((previous) => ({
        ...previous,
        entries: pruneQueue(Object.fromEntries(Object.entries(previous.entries).map(([id, job]) =>
            [id, job.status === 'printed' ? { cleared: true, clearedAt: Date.now(), owner } : job])), owner),
    }));
    return { jobs, add, clearPrinted, storageLimited };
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
                {queue.storageLimited && <InlineAlert tone="warning">浏览器存储空间不足，部分标签仅在本页保留，请及时处理。</InlineAlert>}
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
