import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { api, ApiError, MES_API } from '../lib/api.js';
import { appPath, localPath } from '../lib/appPath.js';
import { inlineRoot } from '../pages/terminal/terminalApi.js';
import { useAuth } from '../lib/auth.jsx';
import { localizeApiErrorData } from '../lib/errorMessages.js';
import { usePolledResource } from '../lib/realtime.js';
import { stationHeaders } from '../pages/terminal/terminalApi.js';
import Button from './ui/Button.jsx';
import ConfirmDialog from './ui/ConfirmDialog.jsx';
import InlineAlert from './ui/InlineAlert.jsx';
import Input from './ui/Input.jsx';

const states = { draft: '草稿', released: '已发布', obsolete: '已作废' };
const formats = {
    interactive_html: '交互式模型', pdf: 'PDF 图纸', image: '图片',
    neutral_cad: '中性格式模型', native_cad: '原生模型', edrawings_native: '电子图纸',
};

function message(error) {
    const detail = Object.values(error?.details?.errors ?? {}).flat()[0] ?? error?.message;
    if (typeof detail === 'string' && /[\u4e00-\u9fff]/.test(detail)) return detail;
    return ({
        401: '请重新登录或刷卡。', 403: '当前人员无权访问该文档。',
        404: '未找到工程文档，请刷新列表。', 409: '文档状态已变化，请刷新后重试。',
        413: '文件过大，请减小文件后重试。', 429: '操作频繁，请稍后重试。',
    })[error?.status] ?? '操作失败，请重试。';
}

function viewerSource(value) {
    if (!value) return null;
    try {
        const url = new URL(value, window.location.origin);
        if (url.origin !== window.location.origin || url.username || url.password
            || !localPath(url.pathname).startsWith('/engineering/viewer/')) return null;
        // Never reserialize signed parameters with URLSearchParams.
        const path = appPath(url.pathname) + url.search + url.hash;
        return value.startsWith('/') ? path : url.origin + path;
    } catch {
        return null;
    }
}

export function InteractiveViewerModal({ open, title, viewerUrl, downloadUrl, packageType, loading, error, onRetry, onClose }) {
    const dialog = useRef(null);
    const pressedInside = useRef(false);
    const [full, setFull] = useState(false);
    const [failed, setFailed] = useState(false);
    useLayoutEffect(() => {
        if (!open) return;
        const element = dialog.current;
        if (typeof element.showModal === 'function') element.showModal();
        else element.open = true;
        return () => element.close?.();
    }, [open]);
    useEffect(() => { setFailed(false); }, [viewerUrl, downloadUrl, loading]);
    if (!open) return null;
    const interactive = packageType === 'interactive_html';
    const source = interactive ? viewerSource(viewerUrl) : appPath(downloadUrl);
    const unavailable = failed || !source || error;

    return (
        <dialog ref={dialog} aria-label={title} className="mes-overlay" style={full ? { padding: 0 } : undefined}
            onPointerDownCapture={(event) => { pressedInside.current = event.target !== event.currentTarget; }}
            onClick={(event) => {
                if (!pressedInside.current && event.target === event.currentTarget) onClose();
                pressedInside.current = false;
            }}
            onCancel={(event) => { event.preventDefault(); onClose(); }}>
            <section className="mes-overlay__panel mes-overlay__panel--xl"
                style={{ display: 'grid', gridTemplateRows: 'auto minmax(0,1fr)', height: full ? '100%' : '80dvh',
                    ...(full && { width: '100%', borderRadius: 0 }) }}>
                <header className="mes-overlay__header flex-wrap">
                    <h2 className="break-all">{title}</h2>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="secondary" onClick={onRetry} disabled={loading}>重试加载</Button>
                        <Button variant="secondary" onClick={() => setFull(!full)}>{full ? '退出全屏' : '全屏'}</Button>
                        <Button onClick={onClose}>关闭</Button>
                    </div>
                </header>
                {loading ? <p role="status" className="mes-loading">正在加载文档预览…</p>
                    : unavailable ? <InlineAlert tone="danger">{error || '预览加载失败，请重试。'}</InlineAlert>
                        : interactive ? <iframe className="size-full" sandbox="allow-scripts" referrerPolicy="no-referrer"
                            src={source} title={title} onError={() => setFailed(true)} />
                            : packageType === 'image' ? <img className="size-full object-contain" src={source} alt={title} onError={() => setFailed(true)} />
                                : packageType === 'pdf' && <iframe className="size-full" referrerPolicy="no-referrer"
                                    src={source} title={title} onError={() => setFailed(true)} />}
            </section>
        </dialog>
    );
}

function signedUrl({ workOrderId, mode, session }, id, signal) {
    if (mode === 'terminal') {
        return api(`${inlineRoot}/engineering-documents/orders/${workOrderId}/${id}/viewer-url`,
            { signal, cache: 'no-store', headers: stationHeaders(session) });
    }
    if (workOrderId) {
        return api(`${MES_API}/orders/${workOrderId}/engineering-documents/${id}/viewer-url`, { signal, cache: 'no-store' });
    }
    return api(`${MES_API}/engineering/documents/${id}/viewer-url`, { signal, cache: 'no-store' });
}

// Binary responses cannot go through the JSON client. A plain link would omit the badge session header.
async function readFile({ workOrderId, mode, session }, id, signal) {
    const options = { signal, credentials: 'same-origin', cache: 'no-store', redirect: 'error', headers: { Accept: 'application/json' } };
    let response;
    if (mode === 'terminal') {
        response = await fetch(`${inlineRoot}/engineering-documents/orders/${workOrderId}/${id}/download`,
            { ...options, headers: { ...options.headers, ...stationHeaders(session) } });
    } else if (workOrderId) {
        response = await fetch(`${MES_API}/orders/${workOrderId}/engineering-documents/${id}/download`, options);
    } else {
        response = await fetch(`${MES_API}/engineering/documents/${id}/download`, options);
    }
    if (!response.ok) {
        const details = /[/+]json\b/i.test(response.headers.get('content-type') ?? '')
            ? localizeApiErrorData(await response.json().catch(() => null)) : null;
        throw new ApiError(details?.message ?? details?.error?.message ?? '', { status: response.status, details });
    }
    return response.blob();
}

function DocumentList({ list, scope, manage }) {
    const [preview, setPreview] = useState(null);
    const [failure, setFailure] = useState('');
    const [downloading, setDownloading] = useState(null);
    const pending = useRef(null);
    const download = useRef(null);
    const rows = list.data?.data ?? [];

    useEffect(() => () => {
        pending.current?.abort();
        download.current?.abort();
    }, []);
    useEffect(() => () => {
        if (preview?.downloadUrl) URL.revokeObjectURL(preview.downloadUrl);
    }, [preview]);

    async function show(doc) {
        pending.current?.abort();
        pending.current = new AbortController();
        const { signal } = pending.current;
        const id = doc.document_id ?? doc.id;
        setPreview({ doc, loading: true });
        try {
            if (doc.package_type === 'interactive_html') {
                const { data } = await signedUrl(scope, id, signal);
                if (!signal.aborted) setPreview({ doc, viewerUrl: data.url });
            } else {
                const blob = await readFile(scope, id, signal);
                const safe = doc.package_type === 'pdf' ? blob.type === 'application/pdf'
                    : /^image\/(png|jpeg|gif|webp)$/.test(blob.type);
                if (!safe) throw new Error('文件格式不支持在线预览。');
                if (!signal.aborted) setPreview({ doc, downloadUrl: URL.createObjectURL(blob) });
            }
        } catch (error) {
            if (!signal.aborted) setPreview({ doc, error: message(error) });
        }
    }

    async function save(doc) {
        const id = doc.document_id ?? doc.id;
        download.current = new AbortController();
        const { signal } = download.current;
        setDownloading(id);
        setFailure('');
        try {
            const blob = await readFile(scope, id, signal);
            if (signal.aborted) return;
            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = doc.original_filename;
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 15_000);
        } catch (error) {
            if (!signal.aborted) setFailure(message(error));
        } finally {
            if (!signal.aborted) setDownloading(null);
        }
    }

    return (
        <>
            {failure && <InlineAlert tone="danger">{failure}</InlineAlert>}
            {list.error ? <InlineAlert tone="danger" actions={<Button onClick={list.refresh}>重试加载</Button>}>{message(list.error)}</InlineAlert>
                : !rows.length ? <p role="status" className="mes-muted">{list.loading ? '正在加载工程文档…'
                    : scope.workOrderId ? '此工单未冻结工程文档。' : '暂无工程文档。'}</p>
                    : <ul className="grid gap-3">{rows.map((doc) => {
                        const id = doc.document_id ?? doc.id;
                        return (
                            <li key={id} className="flex flex-wrap items-center justify-between gap-3">
                                <div className="min-w-0">
                                    <strong className="break-all">{doc.original_filename}</strong>
                                    <p className="mes-muted text-sm">
                                        {formats[doc.package_type] ?? '工程文件'} · 版本 {doc.revision} · {scope.workOrderId ? '已冻结' : states[doc.lifecycle_status]}
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {['interactive_html', 'pdf', 'image'].includes(doc.package_type)
                                        && <Button variant="secondary" onClick={() => show(doc)}>预览</Button>}
                                    <Button variant="secondary" disabled={downloading !== null} onClick={() => save(doc)}>
                                        {downloading === id ? '下载中…' : '下载'}
                                    </Button>
                                    {manage?.(doc)}
                                </div>
                            </li>
                        );
                    })}</ul>}
            {preview && <InteractiveViewerModal open {...preview} title={preview.doc.original_filename}
                packageType={preview.doc.package_type} onRetry={() => show(preview.doc)}
                onClose={() => { pending.current?.abort(); setPreview(null); }} />}
        </>
    );
}

export function EngineeringDocumentsPanel({ entityType, entityId, defaultRevision = '', canManage = false, title = '工程图纸与 3D 模型' }) {
    const { user } = useAuth();
    if (!entityId) return null;
    return <EntityDocuments key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}:${entityType}:${entityId}`}
        {...{ entityType, entityId, defaultRevision, canManage, title }} />;
}

function EntityDocuments({ entityType, entityId, defaultRevision, canManage, title }) {
    const [busy, setBusy] = useState(false);
    const [confirm, setConfirm] = useState(null);
    const [failure, setFailure] = useState('');
    const [notice, setNotice] = useState('');
    const params = new URLSearchParams({ entity_type: entityType, entity_id: entityId });
    const list = usePolledResource(({ signal }) => api(`${MES_API}/engineering/documents?${params}`,
        { signal, cache: 'no-store' }), { intervalMs: 0 });

    async function mutate(action, operation) {
        if (busy || !canManage) return;
        setBusy(true);
        setFailure('');
        setNotice('');
        try {
            await operation();
            setNotice(`工程文档已${action}。`);
            list.refresh();
        } catch (error) {
            setFailure(message(error));
        } finally {
            setBusy(false);
            setConfirm(null);
        }
    }

    function upload(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const body = new FormData(form);
        const file = form.elements.file.files[0];
        if (!file) {
            setFailure('请选择要上传的工程文件。');
            return;
        }
        body.set('file', file);
        body.set('entity_type', entityType);
        body.set('entity_id', entityId);
        mutate('上传', async () => {
            await api(`${MES_API}/engineering/documents`, { method: 'POST', body });
            form.reset();
        });
    }

    function controls(doc) {
        const draft = doc.lifecycle_status === 'draft';
        const released = doc.lifecycle_status === 'released';
        return (
            <>
                {draft && <Button disabled={busy} onClick={() => setConfirm({ doc, action: '发布',
                    run: () => api(`${MES_API}/engineering/documents/${doc.id}/release`, { method: 'POST' }) })}>发布</Button>}
                {released && <Button variant="danger" disabled={busy} onClick={() => setConfirm({ doc, action: '作废',
                    run: () => api(`${MES_API}/engineering/documents/${doc.id}/obsolete`, { method: 'POST' }) })}>作废</Button>}
                {!released && !doc.released_at && <Button variant="danger" disabled={busy} onClick={() => setConfirm({ doc, action: '删除',
                    run: () => api(`${MES_API}/engineering/documents/${doc.id}`, { method: 'DELETE' }) })}>删除</Button>}
            </>
        );
    }

    return (
        <section className="mes-card mes-form" aria-label={title}>
            <header className="mes-card__header"><h2>{title}</h2></header>
            {canManage && <details>
                <summary className="cursor-pointer font-semibold">上传工程文档</summary>
                <form className="mes-form mt-3" aria-label="上传工程文档" onSubmit={upload}>
                    <fieldset className="grid gap-3 sm:grid-cols-2" disabled={busy}>
                        <Input type="file" name="file" label="工程文件" required hint="单文件 HTML 最大 64 MB，其他文件最大 100 MB。" />
                        <Input label="版本号" name="revision" required defaultValue={defaultRevision} maxLength={40} />
                        <Input label="生效日期" name="effective_from" type="date" />
                        <Input label="失效日期" name="effective_to" type="date" />
                        <Input label="压缩包入口（可选）" name="entry_point" placeholder="index.html" maxLength={255} />
                    </fieldset>
                    <Button type="submit" disabled={busy}>上传</Button>
                </form>
            </details>}
            {failure && <InlineAlert tone="danger">{failure}</InlineAlert>}
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            <DocumentList list={list} scope={{}} manage={canManage ? controls : null} />
            {canManage && confirm && <ConfirmDialog open title={`${confirm.action}工程文档`} confirmLabel={`确认${confirm.action}`}
                busy={busy} destructive={confirm.action !== '发布'} onCancel={() => setConfirm(null)}
                onConfirm={() => mutate(confirm.action, confirm.run)}>
                确认{confirm.action}「{confirm.doc.original_filename}」（版本 {confirm.doc.revision}）吗？
                {confirm.action === '发布' && '发布后将保留追溯记录，无法删除。'}
                {confirm.action === '作废' && '作废后无法重新发布。'}
            </ConfirmDialog>}
        </section>
    );
}

export function OrderEngineeringDocsCard({ workOrderId, mode = 'personal', session }) {
    const { user } = useAuth();
    const worker = session?.worker?.session_id;
    if (!workOrderId || (mode === 'terminal' && !worker)) return null;
    return <FrozenDocuments key={`${mode}:${mode === 'terminal' ? (worker ?? '') : `${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`}:${workOrderId}`}
        {...{ workOrderId, mode, session }} />;
}

function FrozenDocuments({ workOrderId, mode, session }) {
    const list = usePolledResource(({ signal }) => mode === 'terminal'
        ? api(`${inlineRoot}/engineering-documents/orders/${workOrderId}`, { signal, cache: 'no-store', headers: stationHeaders(session) })
        : api(`${MES_API}/orders/${workOrderId}/engineering-documents`, { signal, cache: 'no-store' }), { intervalMs: 0 });
    return (
        <section className="mes-card" aria-label="工单冻结图纸">
            <header className="mes-card__header"><h2>工单冻结图纸与 3D 模型</h2></header>
            <DocumentList list={list} scope={{ workOrderId, mode, session }} />
        </section>
    );
}
