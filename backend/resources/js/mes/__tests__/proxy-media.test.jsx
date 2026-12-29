// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { OrderEngineeringDocsCard } from '../components/EngineeringDocumentsPanel.jsx';
import RouteSopMediaSection from '../pages/engineering/RouteSopMediaSection.jsx';

vi.hoisted(() => window.history.replaceState(null, '', '/app-test/mes/mes/engineering/routes/7'));
vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ user: null }) }));

const prefix = '/app-test/mes';
const docs = `${prefix}/station-terminal/inline/engineering-documents/orders/41`;
const card = <OrderEngineeringDocsCard workOrderId={41} mode="terminal" session={{ worker: { session_id: 'worker' } }} />;
let container;
let root;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('fetch', vi.fn());
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

it('工艺路线的缩略图和已含代理前缀的原图均使用当前环境', async () => {
    const path = '/api/mes/v1/engineering/routes/7/sop-media';
    fetch.mockResolvedValueOnce(Response.json({ data: [
        { id: 1, thumb_url: `${path}/1?thumb=1` },
        { id: 2, download_url: `${prefix}${path}/2` },
    ] }));
    await act(async () => root.render(<RouteSopMediaSection revisionId={7} stepId="A" selectedIds={[1, 2]} readOnly />));
    expect(fetch.mock.calls[0][0].split('?')[0]).toBe(prefix + path);
    expect([...container.querySelectorAll('img')].map((img) => img.getAttribute('src'))).toEqual([
        `${prefix}${path}/1?thumb=1`, `${prefix}${path}/2`,
    ]);
});

it('工位下载权限不足时不回退到根路径或其他会话', async () => {
    fetch.mockResolvedValueOnce(Response.json({ data: [{ document_id: 12, package_type: 'pdf', original_filename: '图纸.pdf' }] }))
        .mockResolvedValueOnce(new Response(null, { status: 403 }));
    await act(async () => root.render(card));
    await act(async () => container.querySelector('li button').click());
    expect(fetch.mock.calls.map(([path]) => path)).toEqual([docs, `${docs}/12/download`]);
    for (const [, options] of fetch.mock.calls) {
        expect(new Headers(options.headers).get('X-Station-Session')).toBe('worker');
    }
    expect(container.textContent).toContain('当前人员无权访问该文档');
    expect(container.querySelector('iframe')).toBeNull();
});

it.each(['', window.location.origin])('为缺少前缀的同源签名链接补齐挂载路径（%s）', async (origin) => {
    const path = '/engineering/viewer/5/pages/a.html?expires=123&signature=a%2Bb%2Fc#anchor';
    fetch.mockResolvedValueOnce(Response.json({ data: [{ document_id: 5, package_type: 'interactive_html' }] }))
        .mockResolvedValueOnce(Response.json({ data: { url: origin + path } }));
    await act(async () => root.render(card));
    await act(async () => container.querySelector('li button').click());
    expect(container.querySelector('iframe').getAttribute('src')).toBe(origin + prefix + path);
});

it.each(['/app/mes/engineering/viewer/5/index.html', 'https://other.invalid/engineering/viewer/5/index.html'])(
    '拒绝其他环境或来源的交互式图纸（%s）', async (url) => {
        fetch.mockResolvedValueOnce(Response.json({ data: [{ document_id: 5, package_type: 'interactive_html' }] }))
            .mockResolvedValueOnce(Response.json({ data: { url } }));
        await act(async () => root.render(card));
        await act(async () => container.querySelector('li button').click());
        expect(container.querySelector('iframe')).toBeNull();
        expect(container.textContent).toContain('预览加载失败');
    },
);

it('交互预览保留服务端生成的完整签名地址和沙箱', async () => {
    const url = `${window.location.origin}${prefix}/engineering/viewer/5/index.html?expires=123&signature=mock%2Bvalue`;
    fetch.mockResolvedValueOnce(Response.json({ data: [{ document_id: 5, package_type: 'interactive_html', original_filename: '装配.html' }] }))
        .mockResolvedValueOnce(Response.json({ data: { url } }));
    await act(async () => root.render(card));
    await act(async () => container.querySelector('li button').click());
    expect(fetch.mock.calls.map(([path]) => path)).toEqual([docs, `${docs}/5/viewer-url`]);
    const frame = container.querySelector('iframe');
    expect(frame.getAttribute('src')).toBe(url);
    expect(frame.getAttribute('sandbox')).toBe('allow-scripts');
});
