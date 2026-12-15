// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { EngineeringDocumentsPanel, OrderEngineeringDocsCard } from '../components/EngineeringDocumentsPanel.jsx';

vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ user: { tenant_id: 3 } }) }));

const base = '/api/mes/v1/engineering/documents';
const model = { id: 12, original_filename: '装配.html', revision: 'A', package_type: 'interactive_html', lifecycle_status: 'draft' };
const frozen = { document_id: 12, original_filename: '冻结模型.html', revision: 'A', package_type: 'interactive_html' };
const json = (data) => Response.json({ ok: true, data });
const panel = <EngineeringDocumentsPanel entityType="product_revision" entityId={7} defaultRevision="B" canManage />;
let container;
let root;
let requests;
let rows;
let sequence;
let urls;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    if (!HTMLDialogElement.prototype.showModal) {
        HTMLDialogElement.prototype.showModal = function showModal() { this.open = true; };
        HTMLDialogElement.prototype.close = function close() { this.open = false; };
    }
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    rows = [model];
    sequence = 0;
    requests = [];
    urls = { createObjectURL: vi.fn(() => 'blob:local'), revokeObjectURL: vi.fn() };
    vi.stubGlobal('URL', class extends URL {
        static createObjectURL = urls.createObjectURL;
        static revokeObjectURL = urls.revokeObjectURL;
    });
    vi.stubGlobal('fetch', vi.fn(async (path, options) => {
        const { method = 'GET', body, headers } = options;
        requests.push({ path, method, body, session: new Headers(headers).get('X-Station-Session') });
        if (path.endsWith('/viewer-url')) return json({ url: `/engineering/viewer/12/index.html?signature=${++sequence}` });
        if (path.endsWith('/download')) return new Response('%PDF-1.4', { headers: { 'Content-Type': 'application/pdf' } });
        if (method === 'GET') return json(path.startsWith(base) ? rows : [frozen]);
        if (method === 'DELETE') rows = rows.filter((row) => row.id !== 13);
        else if (path === base) rows = [...rows, { ...model, id: 13, original_filename: '新图纸.pdf', package_type: 'pdf', revision: 'B' }];
        else rows = [{ ...model, lifecycle_status: path.endsWith('/release') ? 'released' : 'obsolete', released_at: '2026-12-01' }];
        return json({});
    }));
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

const render = (node) => act(async () => root.render(node));
const button = (text, scope = container) => [...scope.querySelectorAll('button')].find((node) => node.textContent === text);
const frame = () => container.querySelector('iframe');
async function click(text, scope) {
    const target = button(text, scope);
    expect(target?.disabled).toBe(false);
    await act(async () => target.click());
}

describe('工程图纸与交互式模型', () => {
    it('携带对象和文件上传，发布、作废和删除均须确认', async () => {
        await render(panel);
        expect(requests[0].path).toBe(`${base}?entity_type=product_revision&entity_id=7`);
        expect(container.textContent).toContain(model.original_filename);
        const form = container.querySelector('form');
        const file = new File(['%PDF-1.4'], '新图纸.pdf', { type: 'application/pdf' });
        Object.defineProperty(form.elements.file, 'files', { value: [file] });
        await act(async () => { form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); });
        const upload = requests.find((request) => request.method === 'POST');
        expect(upload.body).toBeInstanceOf(FormData);
        expect(upload.body.get('file').name).toBe(file.name);
        expect(upload.body.get('revision')).toBe('B');
        expect(upload.body.get('entity_type')).toBe('product_revision');
        expect(upload.body.get('entity_id')).toBe('7');
        const items = container.querySelectorAll('li');
        expect(items[1].textContent).toContain(file.name);
        await click('删除', items[1]);
        expect(requests.some(({ method }) => method === 'DELETE')).toBe(false);
        await click('确认删除');
        await click('发布');
        await click('确认发布');
        expect(container.textContent).toContain('已发布');
        expect(button('删除')).toBeUndefined();
        await click('作废');
        await click('确认作废');
        expect(container.textContent).toContain('已作废');
        expect(button('删除')).toBeUndefined();
        expect(requests.filter(({ method }) => method !== 'GET').map(({ method, path }) => [method, path])).toEqual([
            ['POST', base], ['DELETE', `${base}/13`], ['POST', `${base}/12/release`], ['POST', `${base}/12/obsolete`],
        ]);
    });

    it('签名失败后重试，每次打开重新签名并严格限制沙箱', async () => {
        await render(<EngineeringDocumentsPanel entityType="material" entityId={2} />);
        expect(button('上传')).toBeUndefined();
        expect(button('发布')).toBeUndefined();
        fetch.mockResolvedValueOnce(Response.json({ message: '链接已失效。' }, { status: 422 }));
        await click('预览');
        expect(frame()).toBeNull();
        expect(container.textContent).toContain('链接已失效');
        await click('重新获取预览链接');
        expect(requests.at(-1).path).toBe(`${base}/12/viewer-url`);
        expect(frame().getAttribute('sandbox')).toBe('allow-scripts');
        expect(frame().getAttribute('referrerpolicy')).toBe('no-referrer');
        expect(frame().src).toContain('signature=1');
        await click('全屏');
        await click('退出全屏');
        await click('关闭');
        expect(frame()).toBeNull();
        await click('预览');
        expect(frame().src).toContain('signature=2');
        await render(<EngineeringDocumentsPanel entityType="material" entityId={3} />);
        expect(frame()).toBeNull();
    });

    it('个人工单仅显示冻结文档，切换工单关闭预览', async () => {
        await render(<OrderEngineeringDocsCard workOrderId={41} />);
        expect(container.textContent).toContain(frozen.original_filename);
        expect(button('上传')).toBeUndefined();
        await click('预览');
        expect(requests.at(-1)).toMatchObject({ path: '/api/mes/v1/orders/41/engineering-documents/12/viewer-url', session: null });
        expect(frame()).toBeTruthy();
        await render(<OrderEngineeringDocsCard workOrderId={42} />);
        expect(frame()).toBeNull();
        expect(requests.at(-1).path).toBe('/api/mes/v1/orders/42/engineering-documents');
    });

    it('终端列表、签名和下载携带当前刷卡会话，换人后关闭查看器', async () => {
        const card = (id) => <OrderEngineeringDocsCard workOrderId={41} mode="terminal" session={{ worker: { session_id: id } }} />;
        const prefix = '/station-terminal/inline/engineering-documents/orders/41';
        const save = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
        await render(card(null));
        expect(requests).toHaveLength(0);
        await render(card('first'));
        await click('下载');
        expect(save).toHaveBeenCalledOnce();
        await click('预览');
        expect(frame()).toBeTruthy();
        expect(requests.map(({ path }) => path)).toEqual([prefix, `${prefix}/12/download`, `${prefix}/12/viewer-url`]);
        expect(requests.every(({ session }) => session === 'first')).toBe(true);
        await render(card('second'));
        expect(frame()).toBeNull();
        expect(requests.at(-1)).toMatchObject({ path: prefix, session: 'second' });
    });

    it('仅预览允许的文件类型，关闭后释放临时地址', async () => {
        rows = [{ ...model, package_type: 'pdf', original_filename: '图纸.pdf' }];
        await render(panel);
        fetch.mockResolvedValueOnce(new Response('<svg/>', { headers: { 'Content-Type': 'image/svg+xml' } }));
        await click('预览');
        expect(frame()).toBeNull();
        expect(urls.createObjectURL).not.toHaveBeenCalled();
        await click('重新获取预览链接');
        expect(frame().getAttribute('src')).toBe('blob:local');
        await click('关闭');
        expect(urls.revokeObjectURL).toHaveBeenCalledWith('blob:local');
    });
});
