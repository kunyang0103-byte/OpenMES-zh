import React, { useLayoutEffect, useRef, useState } from 'react';
import { Camera } from 'lucide-react';
import { useLocation, useParams } from 'react-router-dom';
import { PageTransition } from '../components/MotionPrimitives.jsx';
import Button from '../components/ui/Button.jsx';
import Card from '../components/ui/Card.jsx';
import InlineAlert from '../components/ui/InlineAlert.jsx';
import Input from '../components/ui/Input.jsx';
import { mobilePhotoRequest, newOperationId } from '../lib/api.js';
import { usePolledResource } from '../lib/realtime.js';

export default function MobileUploadPage() {
    const params = useParams();
    const { hash } = useLocation();
    const [token] = useState(() => new URLSearchParams(window.location.hash.slice(1)).get('token') || params.token);
    const selection = useRef(null);
    const upload = useRef(null);
    const [pending, setPending] = useState(false);
    const [receipt, setReceipt] = useState(null);
    const [error, setError] = useState('');
    const grant = usePolledResource(async ({ signal }) => {
        const response = await mobilePhotoRequest(token, { signal });
        return response.data ?? response;
    }, { deps: [token], enabled: Boolean(token), intervalMs: 0 });

    useLayoutEffect(() => {
        if (hash || params.token) {
            window.history.replaceState(window.history.state, '', '/mes/mobile-upload');
        }
        return () => upload.current?.abort();
    }, [hash, params.token]);

    async function submit(event) {
        event.preventDefault();
        if (!grant.data || pending || receipt) return;
        const file = event.currentTarget.elements.file.files[0];
        if (!file) return;
        if (file.size > grant.data.max_bytes || !grant.data.media_types.includes(file.type)) {
            setError('请拍摄或选择符合此任务格式和大小限制的照片。');
            return;
        }

        if (selection.current?.file !== file) selection.current = { file, id: newOperationId() };
        const body = new FormData();
        body.append('file', file);
        body.append('upload_id', selection.current.id);
        const controller = new AbortController();
        upload.current = controller;
        setError('');
        setPending(true);
        try {
            const response = await mobilePhotoRequest(token, { body, signal: controller.signal });
            setReceipt(response.data ?? response);
        } catch (failure) {
            if (!controller.signal.aborted) setError(failure.message);
        } finally {
            if (!controller.signal.aborted) setPending(false);
        }
    }

    return (
        <main className="mes-mobile-upload">
            <PageTransition className="mes-stack">
                <header className="mes-page-heading"><Camera size={28} aria-hidden="true" /><h1>上传作业照片</h1></header>
                <Card>
                    {!token && <InlineAlert tone="warning" title="缺少上传凭证">请在工位重新获取二维码。</InlineAlert>}
                    {grant.loading && <p role="status">正在检查上传凭证…</p>}
                    {grant.error && <InlineAlert tone="danger" title="无法打开上传任务" actions={<Button variant="secondary" onClick={grant.refresh}>重试</Button>}>{grant.error.message}</InlineAlert>}
                    {receipt && <InlineAlert tone="ok" title="照片已上传">可以返回工位继续作业。</InlineAlert>}
                    {grant.data && !receipt && (
                        <form className="mes-form" onSubmit={submit} aria-busy={pending}>
                            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                            <Input
                                label={grant.data.field_label || '拍摄照片'}
                                name="file"
                                type="file"
                                accept={grant.data.media_types.join(',')}
                                capture="environment"
                                disabled={pending}
                                onChange={() => setError('')}
                                required
                            />
                            <Button type="submit" disabled={pending}>{pending ? '正在上传…' : '确认上传'}</Button>
                        </form>
                    )}
                </Card>
            </PageTransition>
        </main>
    );
}
