// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import BomManagerDrawer from '../pages/engineering/BomManagerDrawer.jsx';
import ExcelImportModal from '../pages/engineering/ExcelImportModal.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';

const base = '/api/mes/v1/engineering';
const bom = base + '/templates/22/bom';
const template = { id: 22, product_type_id: 2, name: '装配模板', version: 1 };
const material = { id: 5, code: 'SCREW', name: '紧固螺钉', tracking_type: 'batch', is_active: true };
const design = { title: '装配路线', source: 'trial', steps: [{ id: 'build', name: '总装', number: 10 }], bom: [] };
const rows = [{ ...material, qty: 2, step: 10 }];
const snapshots = {
    trial_route_boms: [
        { source: 'trial', revision_id: 44, revision_code: 'C', version: 0, rows },
        { source: 'trial', revision_id: 43, revision_code: 'B', version: 2, rows },
        { source: 'trial', revision_id: 43, revision_code: 'B', version: 3, rows: [] },
    ],
    execution_boms: [{ source: 'erp', revision_id: 42, revision_code: 'A', source_ref: 'ERP-1', rows }],
};
const picking = { sheets: [{ name: '领料单', item_count: 1, items: [{ material_code: material.code, step_name: '总装', qty: 2 }] }] };
const session = { user: { id: 1 }, tenant_id: 9, permissions: ['execution.engineer'] };
const ok = (data) => Response.json({ ok: true, data });
let root;
let container;
let restoreDialog;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('ResizeObserver', class {
        observe() {}
        unobserve() {}
        disconnect() {}
    });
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

function button(text, scope = container) {
    const match = [...scope.querySelectorAll('button')].find((entry) => entry.textContent.trim() === text);
    if (!match) throw new Error('未找到按钮 ' + text);
    return match;
}

async function click(text, scope) {
    const target = button(text, scope);
    expect(target.disabled).toBe(false);
    await act(async () => target.click());
}

function field(text) {
    const label = [...container.querySelectorAll('label')].find((entry) => entry.textContent.trim() === text);
    if (!label?.control) throw new Error('未找到字段 ' + text);
    return label.control;
}

async function mountDrawer(permissions = session.permissions) {
    let items = [];
    const post = vi.fn();
    const reads = vi.fn();
    const snapshotsRead = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const path = url.split('?')[0];
        if (path === '/api/mes/v1/me') return ok({ ...session, permissions });
        if (path === base + '/materials') return ok([material]);
        if (path === bom) {
            reads();
            return ok(items);
        }
        if (path === bom + '/snapshots') {
            snapshotsRead();
            return ok(snapshots);
        }
        if (path === bom + '/sync-from-snapshot' && options.method === 'POST') {
            const body = JSON.parse(options.body);
            post(body);
            items = [{ id: 7, material_id: material.id, material, quantity_per_unit: '2.0000', scrap_percentage: 0 }];
            return ok({ created: 1, updated: 0, removed: 0, skipped: { cycle: 1 }, source_label: '产品版本 B · 试制路线 V2' });
        }
        throw new Error('未预期的请求 ' + path);
    }));
    await act(async () => root.render(
        <AuthProvider><BomManagerDrawer open template={template} products={[]} onClose={vi.fn()} /></AuthProvider>,
    ));
    return { post, reads, snapshotsRead };
}

it('打开模板时延迟加载快照，优先合并最新非空发布版本并刷新明细和结果提示', async () => {
    const { reads, snapshotsRead, post } = await mountDrawer();
    const table = container.querySelector('table[aria-label="模板 BOM 明细"]');
    expect(table.textContent).toContain('暂无模板 BOM 行。');
    expect(snapshotsRead).not.toHaveBeenCalled();
    await click('从路线 / ERP 快照同步');
    expect(snapshotsRead).toHaveBeenCalledTimes(1);
    expect(field('来源快照').options).toHaveLength(3);
    expect(field('来源快照').selectedOptions[0].textContent).toContain('产品版本 B · 试制路线 V2');
    expect(field('同步方式').value).toBe('merge');
    await click('确认同步');
    expect(post).toHaveBeenCalledWith({ source: 'trial', revision_id: 43, version: 2, mode: 'merge' });
    expect(reads).toHaveBeenCalledTimes(2);
    expect(table.textContent).toContain('SCREW · 紧固螺钉');
    expect(table.textContent).toContain('2.0000');
    expect(container.querySelector('form[aria-label="从快照同步到模板 BOM"]')).toBeNull();
    expect(container.querySelector('.mes-alert--ok').textContent).toContain('已从「产品版本 B · 试制路线 V2」同步：新增 1 项，更新 0 项，移除 0 项，跳过 1 行');
});

it('从快照卡片预选对应的草稿，批次物料按属性展示，覆盖仅对物料行生效', async () => {
    const { snapshotsRead, post } = await mountDrawer();
    expect(snapshotsRead).not.toHaveBeenCalled();
    await click('ERP / 试制路线 BOM 快照');
    expect(snapshotsRead).toHaveBeenCalledTimes(1);
    expect(container.querySelector('table[aria-label="ERP BOM 快照"]').textContent).toContain('一般件 · 发料免绑码');
    const cards = [...container.querySelectorAll('button')].filter((entry) => entry.textContent === '同步到模板 BOM');
    expect(cards).toHaveLength(3);
    const draft = container.querySelector('table[aria-label="试制路线 BOM"]').closest('.mes-form');
    await click('同步到模板 BOM', draft);
    expect(button('模板 BOM').getAttribute('aria-selected')).toBe('true');
    expect(field('来源快照').selectedOptions[0].textContent).toContain('产品版本 C · 试制路线草稿');
    const mode = field('同步方式');
    await act(async () => {
        mode.value = 'replace';
        mode.dispatchEvent(new Event('change', { bubbles: true }));
    });
    expect(container.textContent).toContain('将移除本次未同步的模板物料行，保留子产品行');
    await click('确认同步');
    expect(post).toHaveBeenCalledWith({ source: 'trial', revision_id: 44, version: 0, mode: 'replace' });
    expect(snapshotsRead).toHaveBeenCalledTimes(1);
});

it('只读质量人员可以对照快照但无法写入模板', async () => {
    await mountDrawer(['execution.quality']);
    expect(button('从路线 / ERP 快照同步').disabled).toBe(true);
    await click('ERP / 试制路线 BOM 快照');
    expect(container.textContent).toContain('ERP-1');
    expect(container.textContent).not.toContain('同步到模板 BOM');
});

async function applyPicking() {
    const input = container.querySelector('input[type="file"]');
    Object.defineProperty(input, 'files', { value: [new File(['xlsx'], '领料.xlsx')] });
    await act(async () => { input.dispatchEvent(new Event('change', { bubbles: true })); });
    await act(async () => { input.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); });
    await click('应用到当前草稿');
}

it.each([true, false])('模板为空时默认同步，已有明细时保留原模板，空模板为 %s', async (empty) => {
    const onApply = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async () => ok(picking)));
    await act(async () => root.render(<ExcelImportModal open design={design} onApply={onApply} onClose={vi.fn()}
        data={{ materials: [material], template_bom: empty ? [] : [{ material_id: material.id }] }} />));
    await click('领料清单 (.xlsx)');
    const label = '保存草稿时同步导入明细到模板 BOM';
    expect(field(label).checked).toBe(empty);
    await act(async () => field(label).click());
    await click('定员定岗表 (.xlsx)');
    await click('领料清单 (.xlsx)');
    expect(field(label).checked).toBe(empty);
    await applyPicking();
    expect(onApply).toHaveBeenCalledWith(expect.any(Function), { syncTemplateBom: empty });
    expect(onApply.mock.calls[0][0](design).bom).toEqual([
        { id: material.id, qty: '2', step_id: 'build', supply_mode: 'factory_consumable' },
    ]);
});

it('路线画布随导入撤销和重做同步选择，只随首次保存提交，保存后可手动同步', async () => {
    const route = base + '/routes/43';
    const saves = [];
    const sync = vi.fn();
    const optionsRead = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        if (url === '/api/mes/v1/me') return ok(session);
        if (url === route) return ok({
            template, revision: { id: 43, revision_code: 'B' }, selected_version: 0, draft: { token: 'initial', design },
            design, template_bom: [], materials: [material], versions: [],
        });
        if (url === base + '/import/picking-excel') return ok(picking);
        if (url === route + '/draft' && options.method === 'PUT') {
            const body = JSON.parse(options.body);
            saves.push(body);
            const token = 'saved-' + saves.length;
            return ok({
                draft: { token, design: body.design }, save: { token, request_id: body.request_id, previous_token: body.token },
                ...(body.sync_template_bom && { template_bom_sync: { created: 1, updated: 0 } }),
            });
        }
        if (url === route + '/options') {
            optionsRead();
            return ok({ template_bom: [{ material_id: 5, supply_mode: 'factory_consumable' }] });
        }
        if (url === bom + '/sync-from-snapshot' && options.method === 'POST') {
            sync(JSON.parse(options.body));
            return ok({ created: 0, updated: 1 });
        }
        throw new Error('未预期的请求 ' + url);
    }));
    await act(async () => root.render(
        <MemoryRouter initialEntries={['/engineering/routes/43']}>
            <AuthProvider><Routes><Route path="/engineering/routes/:revisionId" element={<RouteDesignerPage />} /></Routes></AuthProvider>
        </MemoryRouter>,
    ));
    await click('导入 Excel');
    await click('领料清单 (.xlsx)');
    await applyPicking();
    await act(async () => container.querySelector('dialog[open] button[aria-label="关闭"]').click());
    await click('撤销');
    expect(button('保存草稿').disabled).toBe(true);
    await click('重做');
    await click('BOM 分配');
    expect(button('同步到模板 BOM').disabled).toBe(true);
    expect(container.textContent).toContain('请先保存草稿后再同步到模板 BOM');
    await click('保存草稿');
    expect(saves[0].sync_template_bom).toBe(true);
    expect(container.textContent).toContain('草稿已保存，并已同步 1 项物料到模板 BOM');
    expect(container.textContent).toContain('模板 BOM 预设');
    await click('同步到模板 BOM');
    expect(sync).toHaveBeenCalledWith({ source: 'trial', revision_id: 43, version: 0, mode: 'merge' });
    expect(optionsRead).toHaveBeenCalledTimes(2);
    await click('基础信息');
    await act(async () => {
        const title = field('路线名称');
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(title, '装配路线修改');
        title.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await click('保存草稿');
    expect(saves).toHaveLength(2);
    expect(saves[1]).not.toHaveProperty('sync_template_bom');
});
