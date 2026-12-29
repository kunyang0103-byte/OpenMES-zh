import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { ImagePlus, Trash2 } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import { OverlayPortal } from './route-designer/RoutePopovers.jsx';

const imageLabel = (row) => row.caption || row.original_name || `图 #${row.id}`;

export default function RouteSopMediaSection({ revisionId, stepId, selectedIds = [], readOnly, onChangeIds }) {
    const [media, setMedia] = useState([]);
    const [previewId, setPreviewId] = useState(null);
    const [loaded, setLoaded] = useState(false);
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [caption, setCaption] = useState('');
    const [error, setError] = useState('');

    const request = useRef(null);
    const upload = useRef(null);
    const currentStepId = useRef(stepId);
    const lastFetchKeyRef = useRef('');
    const mediaById = new Map(media.map((row) => [row.id, row]));
    const preview = mediaById.get(previewId);
    const missing = selectedIds.some((id) => !mediaById.has(id));
    const unlinked = media.filter((row) => !selectedIds.includes(row.id));

    const loadMedia = useCallback(async (ids) => {
        if (!revisionId || !stepId) return;
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        const params = new URLSearchParams({ step_id: stepId });
        // The draft can rename a step before it is saved. Resolve its linked
        // images by ID as well, within the same revision and tenant.
        for (const id of ids) params.append('media_ids[]', id);
        setLoading(true);
        setError('');
        try {
            const { data } = await api(`${MES_API}/engineering/routes/${encodeURIComponent(revisionId)}/sop-media?${params}`, {
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;
            setMedia(data ?? []);
            setLoaded(true);
        } catch (failure) {
            if (!controller.signal.aborted) setError(failure.message);
        } finally {
            if (!controller.signal.aborted) setLoading(false);
        }
    }, [revisionId, stepId]);

    useLayoutEffect(() => {
        currentStepId.current = stepId;
        setMedia([]);
        setPreviewId(null);
        setLoaded(false);
        setLoading(false);
        setBusy(false);
        setCaption('');
        setError('');
        lastFetchKeyRef.current = '';
        return () => {
            currentStepId.current = null;
            request.current?.abort();
            upload.current?.abort();
            upload.current = null;
        };
    }, [revisionId, stepId]);

    useEffect(() => {
        // Undo can restore a detached ID. Only retry missing metadata once per selection.
        if (!selectedIds.length || loading || busy || (loaded && !missing)) return;
        const key = `${revisionId}:${stepId}:${selectedIds.join(',')}`;
        if (lastFetchKeyRef.current === key) return;
        lastFetchKeyRef.current = key;
        loadMedia(selectedIds);
    }, [revisionId, stepId, selectedIds, loaded, loading, busy, missing, loadMedia]);

    async function handleUpload(event) {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file || busy || upload.current || loading || readOnly || !revisionId || !stepId || selectedIds.length >= 20) return;
        const controller = new AbortController();
        upload.current = controller;
        const stale = () => controller.signal.aborted || currentStepId.current !== stepId;
        const body = new FormData();
        body.append('photo', file);
        body.append('step_id', stepId);
        if (caption.trim()) body.append('caption', caption.trim());
        body.append('sort_order', String(media.length));
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${MES_API}/engineering/routes/${encodeURIComponent(revisionId)}/sop-media`, {
                method: 'POST',
                body,
                signal: controller.signal,
            });
            if (stale()) return;
            setMedia((current) => [...current, data]);
            setLoaded(true);
            setCaption('');
            onChangeIds((current) => current.includes(data.id) || current.length >= 20 ? current : [...current, data.id]);
        } catch (failure) {
            if (!stale()) setError(failure.message);
        } finally {
            if (!stale()) {
                upload.current = null;
                setBusy(false);
            }
        }
    }

    function removeMedia(id) {
        if (readOnly) return;
        setError('');
        lastFetchKeyRef.current = '';
        // Keep the upload and its metadata available for undo and re-linking.
        onChangeIds((current) => current.filter((entry) => entry !== id));
    }

    function mediaCard(id, linked) {
        const row = mediaById.get(id);
        return (
            <div key={id} className="min-w-0 rounded border border-slate-200 p-2 text-xs grid gap-1">
                {row?.thumb_url || row?.download_url ? (
                    <button type="button" className="cursor-zoom-in rounded" aria-haspopup="dialog"
                        aria-label={`预览图片 ${imageLabel(row)}`} onClick={() => setPreviewId(id)}>
                        <img src={appPath(row.thumb_url || row.download_url)} alt={imageLabel(row)}
                            loading="lazy" decoding="async" className="h-20 w-full rounded object-cover" />
                    </button>
                ) : <span className="mes-muted">图片 #{id}</span>}
                <span className="truncate">{row?.caption || row?.original_name || `#${id}`}</span>
                {!readOnly && (
                    <div className="mes-button-row">
                        {!linked && <Button variant="secondary" disabled={busy || selectedIds.length >= 20}
                            onClick={() => onChangeIds((current) => current.includes(id) || current.length >= 20 ? current : [...current, id])}>
                            关联本工序
                        </Button>}
                        {linked && <Button variant="danger" title="从当前工序移除图片，可撤销" onClick={() => removeMedia(id)}><Trash2 size={14} />移除</Button>}
                    </div>
                )}
            </div>
        );
    }

    const gridClass = 'grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-2';

    return (
        <div className="rd-box rd-fields">
            <div className="rd-row">
                <strong>作业指导图片（SOP 媒体）</strong>
                {!loaded && !loading && (
                    <Button variant="ghost" disabled={busy} onClick={() => loadMedia(selectedIds)}>加载已传图片</Button>
                )}
            </div>
            {loading && <p className="mes-muted" role="status">正在加载图片…</p>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <OverlayPortal>
                <AnimatedModal open={Boolean(preview)} role="dialog" size="xl" title="作业指导图片预览" onClose={() => setPreviewId(null)}>
                    {preview && <figure>
                        <img className="mx-auto max-h-[70vh] max-w-full object-contain"
                            src={appPath(preview.download_url || preview.thumb_url)} alt={imageLabel(preview)} />
                        <figcaption className="mt-2 break-all text-center text-sm">{imageLabel(preview)}</figcaption>
                    </figure>}
                </AnimatedModal>
            </OverlayPortal>
            {selectedIds.length > 0 && (
                <div className={gridClass}>{selectedIds.map((id) => mediaCard(id, true))}</div>
            )}
            {unlinked.length > 0 && (
                <details className="rd-fields">
                    <summary className="text-xs mes-muted cursor-pointer">本工序未关联的历史上传图片（{unlinked.length}）</summary>
                    <div className={gridClass}>{unlinked.map(({ id }) => mediaCard(id, false))}</div>
                </details>
            )}
            {!readOnly && revisionId && (
                <div className="rd-fields">
                    <Input label="图片说明（可选）" maxLength={200} value={caption} onChange={(event) => setCaption(event.target.value)} placeholder="如 正面接线实拍" />
                    <label className="mes-button mes-button--secondary w-fit cursor-pointer">
                        <ImagePlus size={16} />{busy ? '上传中…' : '上传作业图片'}
                        <input type="file" accept="image/jpeg,image/png,image/webp" disabled={busy || loading || selectedIds.length >= 20} className="sr-only" onChange={handleUpload} />
                    </label>
                </div>
            )}
        </div>
    );
}
