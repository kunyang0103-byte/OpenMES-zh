import React, { useCallback, useEffect, useState } from 'react';
import { ImagePlus, Trash2 } from 'lucide-react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';

export default function RouteSopMediaSection({ revisionId, stepId, selectedIds = [], readOnly, onChangeIds }) {
    const [media, setMedia] = useState([]);
    const [loaded, setLoaded] = useState(false);
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [caption, setCaption] = useState('');
    const [error, setError] = useState('');

    const loadMedia = useCallback(async () => {
        if (!revisionId || !stepId) return;
        setLoading(true);
        setError('');
        try {
            const { data } = await api(`${MES_API}/engineering/routes/${encodeURIComponent(revisionId)}/sop-media?step_id=${encodeURIComponent(stepId)}`);
            setMedia(data ?? []);
            setLoaded(true);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setLoading(false);
        }
    }, [revisionId, stepId]);

    useEffect(() => {
        setMedia([]);
        setLoaded(false);
        setError('');
        if (selectedIds.length > 0 && revisionId && stepId) {
            loadMedia();
        }
    }, [revisionId, stepId, selectedIds.length, loadMedia]);

    async function handleUpload(event) {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file || busy || readOnly || !revisionId) return;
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
            });
            setMedia((current) => [...current, data]);
            setLoaded(true);
            setCaption('');
            if (!selectedIds.includes(data.id)) {
                onChangeIds([...selectedIds, data.id]);
            }
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    async function removeMedia(item) {
        if (busy || readOnly || !revisionId) return;
        setBusy(true);
        setError('');
        try {
            await api(`${MES_API}/engineering/routes/${encodeURIComponent(revisionId)}/sop-media/${item.id}`, {
                method: 'DELETE',
            });
            setMedia((current) => current.filter((entry) => entry.id !== item.id));
            onChangeIds(selectedIds.filter((id) => id !== item.id));
        } catch (failure) {
            setError(`删除文件失败，当前工序的图片关联保持不变。${failure.message}`);
        } finally {
            setBusy(false);
        }
    }

    const mediaById = new Map(media.map((row) => [row.id, row]));
    const displayedIds = [...new Set([...selectedIds, ...media.map((row) => row.id)])];

    return (
        <div className="rd-box rd-fields">
            <div className="rd-row">
                <strong>作业指导图片（SOP 媒体）</strong>
                {!loaded && !loading && (
                    <Button variant="ghost" onClick={loadMedia}>加载已传图片</Button>
                )}
            </div>
            {loading && <p className="mes-muted" role="status">正在加载图片…</p>}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            {displayedIds.length > 0 && (
                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-2">
                    {displayedIds.map((id) => {
                        const row = mediaById.get(id);
                        const linked = selectedIds.includes(id);
                        return (
                            <div key={id} className="min-w-0 rounded border border-slate-200 p-2 text-xs grid gap-1">
                                {row?.download_url
                                    ? <img src={row.download_url} alt={row.caption || row.original_name || `图 #${id}`} className="h-20 w-full rounded object-cover" />
                                    : <span className="mes-muted">图片 #{id}</span>}
                                <span className="truncate">{row?.caption || row?.original_name || `#${id}`}</span>
                                {!readOnly && (
                                    <div className="mes-button-row">
                                        {!linked
                                            ? <Button variant="secondary" disabled={busy} onClick={() => onChangeIds([...selectedIds, id])}>关联本工序</Button>
                                            : <>
                                                <Button variant="secondary" disabled={busy} onClick={() => {
                                                    setError('');
                                                    onChangeIds(selectedIds.filter((entry) => entry !== id));
                                                }}>取消关联</Button>
                                                <Button variant="danger" disabled={busy || !row} onClick={() => removeMedia(row)}><Trash2 size={14} />删除文件</Button>
                                            </>}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            )}
            {!readOnly && revisionId && (
                <div className="rd-fields">
                    <Input label="图片说明（可选）" maxLength={200} value={caption} onChange={(event) => setCaption(event.target.value)} placeholder="如 正面接线实拍" />
                    <label className="mes-button mes-button--secondary w-fit cursor-pointer">
                        <ImagePlus size={16} />{busy ? '上传中…' : '上传作业图片'}
                        <input type="file" accept="image/jpeg,image/png,image/webp" disabled={busy} className="sr-only" onChange={handleUpload} />
                    </label>
                </div>
            )}
        </div>
    );
}
