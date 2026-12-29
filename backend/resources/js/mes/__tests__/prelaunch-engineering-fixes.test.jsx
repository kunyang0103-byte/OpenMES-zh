// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import ExcelImportModal from '../pages/engineering/ExcelImportModal.jsx';
import RouteSopMediaSection from '../pages/engineering/RouteSopMediaSection.jsx';
import StandardActionsDrawer from '../pages/engineering/StandardActionsDrawer.jsx';
import { InspectionSheetModal } from '../pages/engineering/route-designer/RouteModalsV2.jsx';

let root;
let container;
let restoreDialog;
const ok = (data, meta) => Response.json({ ok: true, data, meta });
const button = (text) => [...container.querySelectorAll('button')].find((el) => el.textContent.trim() === text);

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    const prototype = HTMLDialogElement.prototype;
    const { showModal, close } = prototype;
    prototype.showModal = function () { this.open = true; };
    prototype.close = function () { this.open = false; };
    restoreDialog = () => Object.assign(prototype, { showModal, close });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restoreDialog();
    vi.unstubAllGlobals();
});

async function type(input, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

async function chooseFile(input, file) {
    Object.defineProperty(input, 'files', { configurable: true, value: [file] });
    Object.defineProperty(input, 'value', { configurable: true, writable: true, value: file.name });
    await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
}

async function openSheet(items) {
    const save = vi.fn();
    await act(async () => root.render(<InspectionSheetModal open step={{ id: 'check', number: 3 }}
        initialValue={{ title: '装配检验', items }} onSave={save} onClose={vi.fn()} />));
    return save;
}

it('逐字输入枚举选项不吞分隔符和空格，失焦和直接完成时均清洗草稿及合格值', async () => {
    const save = await openSheet([
        { id: 'status', type: 'enum', options: ['合格', '待定'], ok_values: ['合格', '待定'] },
        { id: 'pressure', type: 'enum', options: ['旧选项'], ok_values: ['旧选项'] },
    ]);
    const [status, pressure] = container.querySelectorAll('input[aria-label$="枚举选项"]');
    await type(status, '合格、');
    expect(status.value).toBe('合格、');
    await type(status, '合格、不合格，，');
    await act(async () => status.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));
    expect(status.value).toBe('合格、不合格');
    await type(pressure, '100 ');
    expect(pressure.value).toBe('100 ');
    await type(pressure, '100 kPa、200 kPa, ，');
    await act(async () => button('完成').click());
    expect(save.mock.calls[0][0].items).toEqual([
        { id: 'status', type: 'enum', options: ['合格', '不合格'], ok_values: ['合格'] },
        { id: 'pressure', type: 'enum', options: ['100 kPa', '200 kPa'], ok_values: ['100 kPa'] },
    ]);
});

it('标称值冲突考虑开闭边界与六位小数，切换合格判定后不提交单位或数值字段', async () => {
    const save = await openSheet([{
        id: 'pressure', label: '压力', type: 'numeric', min: '1', max: '2', max_inclusive: false, nominal: '2',
        unit: 'kPa', tolerance: '1', precision: 1, required: true,
    }]);
    expect(container.querySelector('[role="alert"]').textContent).toContain('标称值超出允许范围');
    const max = container.querySelector('[placeholder="上限"]');
    await type(max, '2.000001');
    expect(container.querySelector('[role="alert"]')).toBeNull();
    await type(max, '1.9');
    expect(container.querySelector('[role="alert"]').textContent).toContain('标称值');
    const select = container.querySelector('tbody select');
    await act(async () => {
        select.value = 'boolean';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    expect(container.querySelector('[role="alert"]')).toBeNull();
    await act(async () => button('完成').click());
    expect(save.mock.calls[0][0].items).toEqual([{ id: 'pressure', label: '压力', type: 'boolean', required: true }]);
});

it('精度可清空重填，允许零和六，越界值和小数不进入检验表', async () => {
    const save = await openSheet([{ id: 'length', type: 'numeric', precision: 2 }]);
    await act(async () => container.querySelector('[title^="更多设置"]').click());
    const precision = container.querySelector('[aria-label="小数位数"]');
    await type(precision, '');
    expect(precision.value).toBe('');
    await type(precision, '0');
    await type(precision, '7');
    expect(precision.getAttribute('aria-invalid')).toBe('true');
    await act(async () => precision.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));
    expect(precision.value).toBe('0');
    await type(precision, '6');
    await type(precision, '2.5');
    await act(async () => button('完成').click());
    expect(save.mock.calls[0][0].items[0].precision).toBe(6);
});

it('同名工作簿重选清除旧错误，原生表单可提交新的文件内容', async () => {
    const fetcher = vi.fn()
        .mockResolvedValueOnce(Response.json({ message: '工作簿格式错误' }, { status: 422 }))
        .mockResolvedValueOnce(ok({ sheets: [{ name: '巡检', item_count: 2 }], summary: { sheet_count: 1 } }));
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(<ExcelImportModal open data={{}} design={{ steps: [] }} onClose={vi.fn()} />));
    const input = container.querySelector('input[type="file"]');
    await chooseFile(input, new File(['a'], 'preview.xlsx'));
    expect(input.value).toBe('');
    expect(input.form.checkValidity()).toBe(true);
    await act(async () => button('解析预览').click());
    expect(container.textContent).toContain('工作簿格式错误');
    await chooseFile(input, new File(['bbb'], 'preview.xlsx'));
    expect(container.textContent).not.toContain('工作簿格式错误');
    expect(input.value).toBe('');
    await act(async () => button('解析预览').click());
    expect(fetcher.mock.calls.map(([, options]) => options.body.get('file').size)).toEqual([1, 3]);
    expect(container.textContent).toContain('共 2 个检验项');
});

it.each(['切换工序', '关闭面板'])('%s中止上传，即使请求仍然成功也不回写旧图', async (action) => {
    let resolve;
    const fetcher = vi.fn(() => new Promise((done) => { resolve = done; }));
    vi.stubGlobal('fetch', fetcher);
    const change = vi.fn();
    const media = (id) => <RouteSopMediaSection revisionId={2} stepId={id} selectedIds={[]} onChangeIds={change} />;
    await act(async () => root.render(media('first')));
    await chooseFile(container.querySelector('input[type="file"]'), new File(['a'], 'guide.png'));
    const { signal, body } = fetcher.mock.calls[0][1];
    expect(body.get('step_id')).toBe('first');
    expect(signal.aborted).toBe(false);
    await act(async () => root.render(action === '切换工序' ? media('second') : null));
    expect(signal.aborted).toBe(true);
    await act(async () => resolve(ok({ id: 22, caption: '旧工序图片' })));
    expect(change).not.toHaveBeenCalled();
    expect(container.textContent).not.toContain('旧工序图片');
    if (action === '切换工序') expect(container.querySelector('input[type="file"]').disabled).toBe(false);
});

it('标准动作库分页及提交中的关闭图标说明禁用原因，完成后恢复', async () => {
    let resolve;
    const list = () => ok([], { last_page: 2, executors: { check_item: { label: '检查项' } } });
    vi.stubGlobal('fetch', vi.fn(async (_url, options) => options.method === 'POST'
        ? new Promise((done) => { resolve = done; }) : list()));
    await act(async () => root.render(<StandardActionsDrawer open canEdit data={{}} onClose={vi.fn()} onSaved={vi.fn()} />));
    expect(button('上一页').disabled).toBe(true);
    expect(button('上一页').title).toContain('第一页');
    await act(async () => button('新建标准动作').click());
    await act(async () => container.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    const close = container.querySelector('.mes-overlay__header button');
    expect(close.disabled).toBe(true);
    expect(close.title).toContain('正在保存');
    expect(close.getAttribute('aria-label')).toContain('暂时无法关闭');
    expect(button('新建标准动作').title).toContain('正在保存');
    await act(async () => resolve(ok({ id: 1 })));
    expect(close.disabled).toBe(false);
    expect(close.getAttribute('aria-label')).toBe('关闭');
});
