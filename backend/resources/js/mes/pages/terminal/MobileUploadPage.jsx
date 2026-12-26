import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Camera } from 'lucide-react';
import { PageTransition } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { storageKey } from '../../lib/appPath.js';
import { usePolledResource } from '../../lib/realtime.js';
import { decodeOrientedBitmap } from '../../components/inspection/photoUpload.js';
import { countdownText, useCountdown, useObjectUrl } from './TerminalUI.jsx';
import { mobileRequest, mobileUploadPath } from './terminalApi.js';
import './terminal.css';

const tokenKey = storageKey('mes:mobile-photo-grant');
const jpegLimit = 8 * 1024 * 1024;

function readGrant() {
    const { hash, pathname, search } = window.location;
    if (hash) return { token: new URLSearchParams(hash.slice(1)).get('token'), expires: Date.now() + 15 * 60_000 };
    if (pathname !== mobileUploadPath || search) return {};
    try {
        const grant = JSON.parse(sessionStorage.getItem(tokenKey));
        return grant?.expires > Date.now() ? grant : {};
    } catch { return {}; }
}

const photoTypes = ['image/jpeg', 'image/png', 'image/webp'];
const unsupportedPhoto = '仅支持 JPG、PNG、WebP 照片；若为 iPhone 拍摄的 HEIC 原图，请在“设置 → 相机 → 格式”切换为“兼容性最佳”后重拍。';

export async function preparePhoto(file) {
    const mime = (file.type || '').toLowerCase();
    const largeJpeg = file.size > jpegLimit && (/^image\/jpe?g$/.test(mime) || /\.jpe?g$/i.test(file.name));
    if (!largeJpeg && (photoTypes.includes(mime) || mime === 'image/jpg' || (mime === '' && /\.(?:jpe?g|png|webp)$/i.test(file.name)))
        && !/\.hei[cf]$/i.test(file.name)) return file;

    const canvas = document.createElement('canvas');
    const bitmap = await decodeOrientedBitmap(file);
    try {
        let scale = Math.min(1, Math.sqrt((largeJpeg ? 8_000_000 : 12_000_000) / (bitmap.width * bitmap.height)));
        for (const quality of [0.9, 0.82, 0.75]) {
            canvas.width = Math.max(1, Math.floor(bitmap.width * scale));
            canvas.height = Math.max(1, Math.floor(bitmap.height * scale));
            const ctx = canvas.getContext('2d');
            if (!ctx) break;
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
            if (blob && blob.size <= jpegLimit) {
                return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
            }
            scale *= 0.8;
        }
        throw new Error(unsupportedPhoto);
    } finally {
        canvas.width = 0;
        canvas.height = 0;
        bitmap.close?.();
    }
}

function closedMessage(error) {
    if (error?.status === 429 && /limit/i.test(error.message)) return '上传次数已用完。';
    if ([401, 403, 404, 409, 410].includes(error?.status)) return '上传链接已失效、撤销或过期。';
    return '';
}

export function MobileUploadPage() {
    const [{ token, expires }] = useState(readGrant);
    const [photo, setPhoto] = useState(null);
    const [receipt, setReceipt] = useState(null);
    const [failure, setFailure] = useState(null);
    const [pending, setPending] = useState(false);
    const [preparing, setPreparing] = useState(false);
    const upload = useRef(null);
    const grant = usePolledResource(({ signal }) => mobileRequest(token, { signal }), {
        enabled: Boolean(token), deps: [token], intervalMs: 0,
    });
    const data = grant.data;
    const remaining = useCountdown(data?.expires_at);
    const preview = useObjectUrl(photo);
    const closed = !token ? '缺少上传凭证。' : closedMessage(failure || grant.error)
        || (remaining === 0 ? '上传链接已过期。' : data?.remaining_uploads === 0 ? '上传次数已用完。' : '');

    useLayoutEffect(() => {
        if (window.location.hash || window.location.search) {
            window.history.replaceState(window.history.state, '', mobileUploadPath);
        }
    }, []);
    useEffect(() => {
        const deadline = Math.min(expires, Date.parse(data?.expires_at) || Infinity);
        const discard = () => {
            try { sessionStorage.removeItem(tokenKey); } catch { /* Private browsing may block storage. */ }
        };
        if (closed || deadline <= Date.now()) {
            discard();
            return;
        }
        try { sessionStorage.setItem(tokenKey, JSON.stringify({ token, expires: deadline })); } catch { /* Upload still works. */ }
        const timer = setTimeout(discard, deadline - Date.now());
        return () => clearTimeout(timer);
    }, [token, expires, data?.expires_at, closed]);
    useEffect(() => () => upload.current?.abort(), []);

    async function selectPhoto(event) {
        const file = event.target.files[0];
        event.target.value = '';
        setPhoto(null);
        setFailure(null);
        if (!file) return;
        setPreparing(true);
        try {
            setPhoto(await preparePhoto(file));
        } catch {
            setFailure(new Error(unsupportedPhoto));
        } finally {
            setPreparing(false);
        }
    }

    async function submit(event) {
        event.preventDefault();
        if (!photo || !data || closed || upload.current || receipt) return;
        if (photo.size > 10 * 1024 * 1024) {
            setFailure(new Error('请选择 10 MB 以内的 JPG、PNG 或 WebP 照片。'));
            return;
        }
        const controller = new AbortController();
        upload.current = controller;
        setPending(true);
        setFailure(null);
        try {
            const result = await mobileRequest(token, { photo, signal: controller.signal });
            setReceipt(result.evidence);
            grant.refresh();
        } catch (error) {
            if (!controller.signal.aborted) setFailure(error);
        } finally {
            upload.current = null;
            if (!controller.signal.aborted) setPending(false);
        }
    }

    return <main className="mes-mobile-upload st-mobile">
        <PageTransition className="mes-stack">
            <header className="mes-page-heading"><Camera size={26} /><h1>上传作业照片</h1></header>
            <Card as="form" className="st-stack" onSubmit={submit}>
                {data && <div className="st-stack">
                    <div className="st-meta [overflow-wrap:anywhere]"><span>{data.step_label}</span><span>{data.masked_ref}</span></div>
                    <h2 className="[overflow-wrap:anywhere]">{data.item_label}</h2>
                    <div className="mes-button-row">
                        <Badge tone="teal">剩余 {data.remaining_uploads} 次</Badge>
                        <Badge tone={remaining < 60 ? 'warning' : 'info'}>有效期 {countdownText(remaining)}</Badge>
                    </div>
                </div>}
                {grant.loading && !data && <p role="status">正在读取拍照任务…</p>}
                {receipt && <InlineAlert tone="ok" title="照片已上传">工位将自动显示照片。</InlineAlert>}
                {closed && <InlineAlert tone="warning" title={closed}>如需继续，请在工位获取新的二维码。</InlineAlert>}
                {grant.error && !closed && <InlineAlert tone="danger" title="无法读取拍照任务"
                    actions={<Button onClick={grant.refresh}>重试</Button>}>{grant.error.message}</InlineAlert>}
                {failure && !closed && <InlineAlert tone="danger">{failure.message}</InlineAlert>}
                {preview && <img className="st-mobile-preview" src={preview} alt={receipt ? '已上传照片' : '待上传照片'} />}
                {data && !closed && !receipt && <>
                    <label className="st-camera">
                        <Camera size={28} />{preparing ? '正在处理照片…' : photo ? '重新选择照片' : '拍摄或选择照片'}
                        <input type="file" accept={photoTypes.join(',')} capture="environment" aria-label="拍摄照片"
                            disabled={pending || preparing} onChange={selectPhoto} />
                    </label>
                    {photo ? <footer className="st-mobile-actions">
                        <Button type="submit" disabled={pending}>{pending ? '正在上传…' : '上传照片'}</Button>
                    </footer> : <Button type="submit" disabled>上传照片</Button>}
                </>}
                {receipt && !closed && <Button variant="secondary" onClick={() => { setReceipt(null); setPhoto(null); }}>再拍一张</Button>}
            </Card>
        </PageTransition>
    </main>;
}

export default MobileUploadPage;
