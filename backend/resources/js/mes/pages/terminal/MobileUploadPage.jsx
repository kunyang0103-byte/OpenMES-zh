import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Camera } from 'lucide-react';
import { useParams } from 'react-router-dom';
import { PageTransition } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { countdownText, useCountdown, useObjectUrl } from './TerminalUI.jsx';
import { mobileRequest } from './terminalApi.js';
import './terminal.css';

function closedMessage(error) {
    if (error?.status === 429 && /limit/i.test(error.message)) return '上传次数已用完。';
    if ([401, 403, 404, 409, 410].includes(error?.status)) return '上传链接已失效、撤销或过期。';
    return '';
}

export function MobileUploadPage() {
    const { token: pathToken } = useParams();
    const [token] = useState(() => new URLSearchParams(window.location.hash.slice(1)).get('token') || pathToken);
    const [photo, setPhoto] = useState(null);
    const [receipt, setReceipt] = useState(null);
    const [failure, setFailure] = useState(null);
    const [pending, setPending] = useState(false);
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
        if (window.location.hash || window.location.pathname !== '/mes/mobile-upload') {
            window.history.replaceState(window.history.state, '', '/mes/mobile-upload');
        }
    }, [pathToken]);
    useEffect(() => () => upload.current?.abort(), []);

    async function submit(event) {
        event.preventDefault();
        if (!photo || !data || closed || upload.current || receipt) return;
        if (photo.size > 10 * 1024 * 1024 || (photo.type && !['image/jpeg', 'image/png', 'image/webp'].includes(photo.type))) {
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
            <Card className="st-stack">
                {data && <div className="st-stack">
                    <div className="st-meta"><span>{data.step_label}</span><span>{data.masked_ref}</span></div>
                    <h2>{data.item_label}</h2>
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
                {data && !closed && !receipt && <form className="mes-form" onSubmit={submit}>
                    <label className="st-camera">
                        <Camera size={28} />{photo ? '重新拍摄' : '拍摄照片'}
                        <input type="file" accept="image/*" capture="environment" aria-label="拍摄照片" disabled={pending}
                            onChange={(event) => { setPhoto(event.target.files[0] ?? null); setFailure(null); }} />
                    </label>
                    <Button type="submit" disabled={!photo || pending}>{pending ? '正在上传…' : '上传照片'}</Button>
                </form>}
                {receipt && !closed && <Button variant="secondary" onClick={() => { setReceipt(null); setPhoto(null); }}>再拍一张</Button>}
            </Card>
        </PageTransition>
    </main>;
}

export default MobileUploadPage;
