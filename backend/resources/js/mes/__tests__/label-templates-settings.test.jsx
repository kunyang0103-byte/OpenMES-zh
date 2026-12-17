// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import LabelTemplatesTab from '../pages/settings/LabelTemplatesTab.jsx';

const endpoint = '/api/mes/v1/settings/label-templates';
const options = {
    can_manage: true,
    types: { work_order: '生产工单', pallet: '托盘' },
    sizes: { '100x50': '100 × 50 mm（标准）', '80x40': '80 × 40 mm（小号）' },
    barcode_formats: { code128: 'CODE 128', code39: 'CODE 39' },
    available_fields: { wo_number: '工单号', pallet_no: '托盘号', qr: '二维码' },
    fields_by_type: { work_order: ['wo_number', 'qr'], pallet: ['pallet_no', 'qr'] },
    default_fields_by_type: { work_order: { wo_number: true, qr: false }, pallet: { pallet_no: true, qr: true } },
};
const template = {
    id: 12, name: '工单贴纸', type: 'work_order', size: '100x50', barcode_format: 'code128',
    fields_config: { wo_number: true, qr: false, pallet_no: false }, is_active: true, is_default: false,
};
const ok = (data, meta) => Response.json({ ok: true, data, meta });
const invalid = (message) => Response.json({ ok: false, errors: { name: [message] } }, { status: 422 });
const pdf = () => new Response('%PDF-1.7', { headers: { 'Content-Type': 'application/pdf' } });

let root;
let container;
let requests;
let restore;
let rows;

function replace(object, key, value) {
    const original = Object.getOwnPropertyDescriptor(object, key);
    Object.defineProperty(object, key, { value, configurable: true });
    restore.push(() => {
        if (original) Object.defineProperty(object, key, original);
        else delete object[key];
    });
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    restore = [];
    replace(HTMLDialogElement.prototype, 'showModal', function () { this.setAttribute('open', ''); });
    replace(HTMLDialogElement.prototype, 'close', function () { this.removeAttribute('open'); });
    replace(URL, 'createObjectURL', vi.fn(() => 'blob:label'));
    replace(URL, 'revokeObjectURL', vi.fn());
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    rows = [template];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restore.reverse().forEach((reset) => reset());
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function mount(handle, catalog = options) {
    requests = vi.fn(async (path, init) => {
        if (path === '/api/mes/v1/me') return ok({ user: { id: 2, tenant_id: 5 }, roles: ['Admin'] });
        if (path === `${endpoint}/options`) return ok(catalog);
        if (path.startsWith(`${endpoint}?`)) {
            const params = new URLSearchParams(path.split('?')[1]);
            const matches = rows.filter((row) => !params.has('type') || params.get('type') === row.type);
            return ok(matches, { page: Number(params.get('page')), last_page: 2, total: 26 });
        }
        return handle(path, init);
    });
    vi.stubGlobal('fetch', requests);
    await act(async () => root.render(<AuthProvider><LabelTemplatesTab /></AuthProvider>));
}

function field(text) {
    return [...container.querySelectorAll('label')].find((label) => label.textContent.trim() === text)?.control;
}

async function change(element, value) {
    const { set } = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value');
    await act(async () => {
        set.call(element, value);
        element.dispatchEvent(new Event(element.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

async function click(text) {
    const button = [...container.querySelectorAll('button')].find((item) => item.textContent.trim() === text);
    expect(button, text).toBeDefined();
    await act(async () => button.click());
}

describe('标签模板设置', () => {
    it('显示中文字段并按名称、页码和类型查询列表', async () => {
        await mount();
        const table = container.querySelector('table');
        for (const value of ['工单贴纸', '生产工单', '100 × 50', 'CODE 128', '工单号', '已启用']) {
            expect(table.textContent).toContain(value);
        }
        expect(table.textContent).not.toContain('二维码');
        await change(container.querySelector('input[type="search"]'), ' 工单 ');
        await click('搜索');
        await click('下一页');
        expect(requests.mock.calls.at(-1)[0]).toContain('page=2');
        await change(field('标签类型筛选'), 'pallet');
        const params = new URLSearchParams(requests.mock.calls.at(-1)[0].split('?')[1]);
        expect(Object.fromEntries(params)).toMatchObject({ page: '1', type: 'pallet', q: '工单' });
        expect(table.textContent).not.toContain('工单贴纸');
    });

    it('切换类型重置字段，实时预览不保存，返回编辑后可创建模板', async () => {
        await mount((path) => path.endsWith('/preview-draft') ? pdf() : ok({ id: 15 }));
        await click('新建标签模板');
        expect(field('工单号').checked).toBe(true);
        expect(field('二维码').checked).toBe(false);
        await change(field('标签类型'), 'pallet');
        expect(field('工单号')).toBeUndefined();
        expect(field('托盘号').checked).toBe(true);
        expect(field('二维码').checked).toBe(true);
        await act(async () => field('二维码').click());
        await change(field('标签尺寸'), '80x40');
        await change(field('条码格式'), 'code39');
        await click('实时预览样张');
        const [path, init] = requests.mock.calls.at(-1);
        expect(path).toBe(`${endpoint}/preview-draft`);
        expect(init).toMatchObject({ method: 'POST', credentials: 'same-origin' });
        const draft = { type: 'pallet', name: '', size: '80x40', barcode_format: 'code39', fields_config: { pallet_no: true, qr: false } };
        expect(JSON.parse(init.body)).toEqual(draft);
        expect(requests.mock.calls.some(([url]) => url === endpoint)).toBe(false);
        expect(URL.createObjectURL).toHaveBeenCalledOnce();
        expect(container.querySelector('iframe').getAttribute('src')).toBe('blob:label');
        await click('返回编辑');
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:label');
        await change(field('模板名称'), '小托盘');
        await click('保存模板');
        const create = requests.mock.calls.find(([url]) => url === endpoint)[1];
        expect(create.method).toBe('POST');
        expect(JSON.parse(create.body)).toEqual({ ...draft, name: '小托盘', is_active: true, is_default: false });
        expect(container.textContent).toContain('标签模板已保存');
    });

    it('草稿样张 419 后核对当前用户并携带新令牌重试一次，校验错误保留编辑内容', async () => {
        let attempts = 0;
        await mount((path, options) => {
            if (path.endsWith('/csrf-token')) return ok({ csrf_token: 'new-session' });
            if (++attempts === 1) return new Response(null, { status: 419 });
            if (options.headers.get('X-CSRF-TOKEN') !== 'new-session') return new Response(null, { status: 419 });
            return invalid('请选择至少一个打印字段。');
        });
        await click('新建标签模板');
        await change(field('模板名称'), '留存草稿');
        await click('实时预览样张');
        expect(attempts).toBe(2);
        expect(requests.mock.calls.filter(([path]) => path.endsWith('/me'))).toHaveLength(2);
        expect(container.textContent).toContain('请选择至少一个打印字段。');
        await click('返回编辑');
        expect(field('模板名称').value).toBe('留存草稿');
        expect(URL.createObjectURL).not.toHaveBeenCalled();
    });

    it('会话刷新后已切换组织时，不向新组织重发原草稿', async () => {
        await mount(() => new Response(null, { status: 419 }));
        await click('新建标签模板');
        await change(field('模板名称'), '切换前草稿');
        requests.mockImplementationOnce(async () => new Response(null, { status: 419 }))
            .mockImplementationOnce(async () => ok({ csrf_token: 'new-session' }))
            .mockImplementationOnce(async () => ok({ user: { id: 2, tenant_id: 6 } }));
        await click('实时预览样张');
        expect(requests.mock.calls.filter(([path]) => path.endsWith('/preview-draft'))).toHaveLength(1);
        expect(container.textContent).toContain('当前登录人员或组织已变化');
        expect(URL.createObjectURL).not.toHaveBeenCalled();
    });

    it('只读用户可以预览已有模板，卸载时释放地址', async () => {
        await mount(pdf, { ...options, can_manage: false });
        expect(container.textContent).not.toContain('新建标签模板');
        expect(container.textContent).not.toContain('设为默认');
        await click('预览 PDF');
        expect(requests).toHaveBeenCalledWith(`${endpoint}/12/preview`, expect.objectContaining({ method: 'GET', credentials: 'same-origin' }));
        expect(URL.createObjectURL).toHaveBeenCalledOnce();
        await act(async () => root.render(null));
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:label');
    });

    it('设为默认后刷新列表，编辑失败保留输入，重试时只提交本类型字段', async () => {
        let attempts = 0;
        await mount((path, init) => {
            if (path.endsWith('/default')) rows = [{ ...template, is_default: true }];
            else if (++attempts === 1) return invalid('模板名称无效。');
            else rows = [{ ...rows[0], ...JSON.parse(init.body) }];
            return ok(rows[0]);
        });
        await click('设为默认');
        expect(requests).toHaveBeenCalledWith(`${endpoint}/12/default`, expect.objectContaining({ method: 'POST' }));
        expect(container.querySelector('table').textContent).toContain('默认模板');
        await click('编辑');
        expect(field('标签类型').disabled).toBe(true);
        expect(field('启用模板').disabled).toBe(true);
        await change(field('模板名称'), '新工单');
        await click('保存模板');
        expect(container.querySelector('dialog [role="alert"]').textContent).toContain('模板名称无效。');
        expect(field('模板名称').value).toBe('新工单');
        await click('保存模板');
        const updates = requests.mock.calls.filter(([path, init]) => path === `${endpoint}/12` && init.method === 'PATCH');
        expect(updates).toHaveLength(2);
        expect(JSON.parse(updates[1][1].body).fields_config).toEqual({ wo_number: true, qr: false });
        expect(container.querySelector('table').textContent).toContain('新工单');
    });

    it('删除前二次确认并显示后端阻止原因', async () => {
        let attempts = 0;
        await mount(() => {
            if (++attempts === 1) return invalid('每种标签类型至少需保留一个模板');
            rows = [];
            return ok({ deleted: true });
        });
        await click('删除');
        expect(container.querySelector('dialog').textContent).toContain('工单贴纸');
        expect(attempts).toBe(0);
        await click('确认删除');
        expect(container.querySelector('dialog').textContent).toContain('每种标签类型至少需保留一个模板');
        await click('确认删除');
        expect(requests).toHaveBeenCalledWith(`${endpoint}/12`, expect.objectContaining({ method: 'DELETE' }));
        expect(container.querySelector('table').textContent).not.toContain('工单贴纸');
    });
});
