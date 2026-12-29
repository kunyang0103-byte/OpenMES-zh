// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import TestLogImportModal from '../pages/orders/TestLogImportModal.jsx';
import { ErpSyncControls } from '../pages/warehouse/InventoryErpPage.jsx';

vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ user: { id: 4, tenant_id: 2 } }) }));

let host;
let root;
const button = (label) => [...host.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
const render = (element) => act(async () => root.render(element));
const click = (label) => act(async () => button(label).click());

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    const dialog = HTMLDialogElement.prototype;
    if (dialog.showModal) vi.spyOn(dialog, 'showModal').mockImplementation(function () { this.open = true; });
    if (dialog.close) vi.spyOn(dialog, 'close').mockImplementation(function () { this.open = false; });
    host = document.createElement('div');
    document.body.append(host);
    root = createRoot(host);
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('工单测试日志导入', () => {
    const success = () => Response.json({ ok: true, data: { total: 1, imported: 1, duplicates: 0, failed: 0, results: [] } });
    const modal = <TestLogImportModal open workOrderId={11} stations={[{ id: 7, name: '测试工位' }]} onClose={() => {}} />;

    async function selectFile(content) {
        const input = host.querySelector('input[type="file"]');
        // Model the browser clearing its FileList when the native value is reset.
        let files = [new File([content], 'run.jsonl')];
        Object.defineProperties(input, {
            files: { configurable: true, get: () => files },
            value: { configurable: true, get: () => files[0]?.name ?? '', set: (value) => { if (value === '') files = []; } },
        });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        return input;
    }

    async function paste(text) {
        const input = host.querySelector('textarea');
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set.call(input, text);
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
    }

    it('清除文件后不能误传，重新选文件后粘贴只提交 JSONL', async () => {
        const request = vi.fn(async () => success());
        vi.stubGlobal('fetch', request);
        await render(modal);
        const input = await selectFile('{"serial_no":"A"}');
        await click('清除已选文件');
        expect(input.files).toHaveLength(0);
        await click('开始导入');
        expect(request).not.toHaveBeenCalled();
        expect(host.textContent).toContain('请上传日志文件或粘贴日志内容');
        await selectFile('{"serial_no":"B"}');
        await paste('{"serial_no":"C"}');
        expect(input.value).toBe('');
        expect(button('清除已选文件')).toBeUndefined();
        await click('开始导入');
        expect(request).toHaveBeenCalledTimes(1);
        const body = request.mock.calls[0][1].body;
        expect(body.get('jsonl')).toBe('{"serial_no":"C"}');
        expect(body.has('file')).toBe(false);
    });

    it('导入失败和成功均清空文件选择，同名文件修改后可重新导入', async () => {
        const request = vi.fn().mockResolvedValueOnce(Response.json({ errors: { file: ['首行格式错误'] } }, { status: 422 }))
            .mockResolvedValueOnce(success());
        vi.stubGlobal('fetch', request);
        await render(modal);
        await paste('{"serial_no":"OLD"}');
        const input = await selectFile('{');
        expect(host.querySelector('textarea').value).toBe('');
        await click('开始导入');
        expect(host.textContent).toContain('首行格式错误');
        expect(input.value).toBe('');
        expect(button('清除已选文件')).toBeUndefined();
        const corrected = '{"serial_no":"NEW"}';
        await selectFile(corrected);
        await click('开始导入');
        expect(input.value).toBe('');
        expect(button('清除已选文件')).toBeUndefined();
        expect(host.textContent).toContain('导入 1');
        const uploads = request.mock.calls.map(([, { body }]) => [body.get('file').name, body.get('file').size, body.has('jsonl')]);
        expect(uploads).toEqual([['run.jsonl', 1, false], ['run.jsonl', corrected.length, false]]);
    });
});

describe('库存和系统设置共用的 ERP 同步操作', () => {
    it.each(['立即只读同步', '立即同步 ERP'])('%s 提示未配置、无范围和同步中的原因', async (buttonLabel) => {
        let finish;
        const trigger = vi.fn(() => new Promise((resolve) => { finish = resolve; }));
        const controls = (disabled, scopes) => <ErpSyncControls buttonLabel={buttonLabel} disabled={disabled}
            trigger={trigger} sync={{ available_scopes: scopes }} />;
        await render(controls(true, []));
        expect(button(buttonLabel).disabled).toBe(true);
        expect(button(buttonLabel).title).toContain('尚未配置 ERP');
        await render(controls(false, []));
        expect(button(buttonLabel).disabled).toBe(true);
        expect(button(buttonLabel).title).toContain('暂无可用的同步范围');
        await render(controls(false, ['inventory']));
        expect(button(buttonLabel).title).toBe('');
        await click(buttonLabel);
        expect(trigger).toHaveBeenCalledWith('inventory');
        expect(button('同步中…').disabled).toBe(true);
        expect(button('同步中…').title).toContain('正在同步 ERP');
        await act(async () => finish({ data: { id: 8, status: 'succeeded' } }));
        expect(button(buttonLabel).disabled).toBe(false);
        expect(button(buttonLabel).title).toBe('');
    });
});
