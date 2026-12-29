// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { defaultSupplyMode, SupplyModeBadge } from '../pages/engineering/BomCsvImportModal.jsx';
import BomManagerDrawer from '../pages/engineering/BomManagerDrawer.jsx';
import ExcelImportModal from '../pages/engineering/ExcelImportModal.jsx';
import ProductsPage from '../pages/engineering/ProductsPage.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';

const base = '/api/mes/v1/engineering';
const bom = base + '/templates/22/bom';
const template = { id: 22, product_type_id: 2, name: '装配模板', version: 1 };
const material = { id: 5, code: 'SCREW', name: '紧固螺钉', tracking_type: 'batch', is_active: true };
const pump = { id: 6, code: 'PUMP', name: '循环泵', tracking_type: 'serial', is_active: true };
const tape = { id: 8, code: 'TAPE', name: '胶带', tracking_type: 'none', is_active: true };
const steps = [
    { id: 31, step_number: 30, name: '预装' },
    { id: 42, step_number: 40, name: '复装' },
    { id: 53, step_number: 50, name: '终检' },
];
const bomItems = [
    { id: 7, material_id: material.id, material, quantity_per_unit: '3.0000', scrap_percentage: 0,
        supply_mode: 'factory_bind', template_step_id: null, snapshot_steps: [
            { step_number: 30, step_name: '预装', qty: '1.0000' }, { step_number: 40, step_name: '复装', qty: 2 },
        ] },
    { id: 8, material_id: pump.id, material: pump, quantity_per_unit: '1.0000', scrap_percentage: 0,
        supply_mode: 'factory_bind', template_step_id: steps[0].id, template_step: steps[0], snapshot_steps: [] },
    { id: 9, material_id: tape.id, material: tape, quantity_per_unit: '4.0000', scrap_percentage: 0,
        supply_mode: null, effective_supply_mode: 'factory_consumable' },
];
const design = { title: '装配路线', source: 'trial', steps: [{ id: 'build', name: '总装', number: 10 }], bom: [] };
const rows = [{ ...material, qty: 2, supplier_qty: 11, step: 10 }];
const snapshots = {
    trial_route_boms: [
        { source: 'trial', revision_id: 44, revision_code: 'C', version: 0, rows: [{ ...pump, step: 10, qty: 1, capture_mode: 'batch' }] },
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

async function change(label, value) {
    const control = field(label);
    await act(async () => {
        if (control instanceof HTMLSelectElement) {
            control.value = value;
            control.dispatchEvent(new Event('change', { bubbles: true }));
        } else {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(control, value);
            control.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
}

async function mountDrawer({ permissions = session.permissions, initialItems = [], inRouter = false, revisionId } = {}) {
    let items = initialItems;
    const post = vi.fn();
    const reads = vi.fn();
    const snapshotsRead = vi.fn();
    const edit = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const path = url.split('?')[0];
        if (path === '/api/mes/v1/me') return ok({ ...session, permissions });
        if (path === base + '/materials') return ok([material, pump, tape]);
        if (path === bom + '/7' && options.method === 'PATCH') {
            edit(JSON.parse(options.body));
            return ok(items[0]);
        }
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
            items = [{ id: 7, material_id: material.id, material, quantity_per_unit: '2.0000', scrap_percentage: 0, template_step_id: 31 }];
            return ok({ created: 1, updated: 0, removed: 0, skipped: { cycle: 1 }, source_label: '产品版本 B · 试制路线 V2',
                steps_created: steps.length, steps, items });
        }
        throw new Error('未预期的请求 ' + path);
    }));
    const drawer = <AuthProvider><BomManagerDrawer open template={{ ...template, route_revision_id: revisionId }} products={[]} onClose={vi.fn()} /></AuthProvider>;
    await act(async () => root.render(inRouter ? (
        <MemoryRouter initialEntries={['/engineering/products']}>
            <Routes>
                <Route path="/engineering/products" element={drawer} />
                <Route path="/engineering/materials" element={<h1>物料目录</h1>} />
                <Route path="/engineering/routes/:revisionId" element={<h1>工艺路线设计器</h1>} />
            </Routes>
        </MemoryRouter>
    ) : drawer));
    return { post, reads, snapshotsRead, edit };
}

function expectNoMaterialPatch() {
    expect(fetch.mock.calls.some(([path, options]) => path.startsWith(base + '/materials/') && options?.method === 'PATCH')).toBe(false);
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
    expect(table.textContent).toContain('30 · 预装');
    expect(field('筛选工序').textContent).toContain('50 · 终检');
    await click('编辑', table);
    expect(field('模板工序').value).toBe('31');
    expect(field('模板工序').textContent).toContain('50 · 终检');
});

it('产品页同步后刷新模板列表，切换到另一个模板再返回仍能选择新增工序', async () => {
    const product = { id: 2, name: '样件', code: 'DEMO', is_active: true, product_kind: 'finished', unit_of_measure: '台' };
    const second = { ...template, id: 23, name: '测试模板', is_active: true, steps: [] };
    let synced = false;
    const templates = vi.fn(() => ok([{ ...template, is_active: true, steps: synced ? steps : [] }, second]));
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const path = url.split('?')[0];
        if (path === '/api/mes/v1/me') return ok(session);
        if (path === base + '/products') return ok([product]);
        if (path === base + '/products/2/templates') return templates();
        if (path === base + '/products/2/revisions') return ok([]);
        if (path === base + '/products/2/subassembly-tree') return ok({
            root: { ...product, route_status: 'none' }, selected_revision: null, available_revisions: [],
            summary: { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false },
            children: [], used_in_parents: [],
        });
        if (path === base + '/materials') return ok([material, pump]);
        if (path === bom || path === base + '/templates/23/bom') return ok([]);
        if (path === bom + '/snapshots') return ok(snapshots);
        if (path === bom + '/sync-from-snapshot' && options.method === 'POST') {
            synced = true;
            return ok({ created: 1, updated: 0, steps_created: steps.length, steps });
        }
        throw new Error('未预期的请求 ' + path);
    }));
    await act(async () => root.render(<MemoryRouter initialEntries={['/engineering/products']}>
        <AuthProvider><ProductsPage /></AuthProvider>
    </MemoryRouter>));
    const openTemplate = async (name) => {
        const row = [...container.querySelectorAll('tr')].find((item) => item.textContent.includes(name));
        await click('管理 BOM', row);
    };
    const close = () => act(async () => container.querySelector('dialog[open] .mes-overlay__header button').click());
    await openTemplate(template.name);
    expect(field('筛选工序').textContent).not.toContain('50 · 终检');
    await click('从路线 / ERP 快照同步');
    await click('确认同步');
    expect(templates).toHaveBeenCalledTimes(2);
    await close();
    await openTemplate(second.name);
    expect(field('筛选工序').textContent).not.toContain('50 · 终检');
    await close();
    await openTemplate(template.name);
    await click('新增 BOM 行');
    expect(field('模板工序').textContent).toContain('50 · 终检');
    expect(templates).toHaveBeenCalledTimes(2);
});

it('从快照卡片预选对应的草稿，批次物料按属性展示，覆盖仅对物料行生效', async () => {
    const { snapshotsRead, post } = await mountDrawer();
    expect(snapshotsRead).not.toHaveBeenCalled();
    await click('ERP / 试制路线 BOM 快照');
    expect(snapshotsRead).toHaveBeenCalledTimes(1);
    const erp = container.querySelector('table[aria-label="ERP BOM 快照"]');
    expect(erp.textContent).toContain('一般件 · 发料免绑码');
    expect(erp.textContent).toContain('供应商随件用量');
    expect([...erp.querySelectorAll('td')].some((cell) => cell.textContent === '11')).toBe(true);
    const cards = [...container.querySelectorAll('button')].filter((entry) => entry.textContent === '同步到模板 BOM');
    expect(cards).toHaveLength(3);
    const draft = container.querySelector('table[aria-label="试制路线 BOM"]').closest('.mes-form');
    const published = container.querySelectorAll('table[aria-label="试制路线 BOM"]')[1];
    expect(published.textContent).toContain('批次件 · 逐台绑批');
    expect(draft.textContent).toContain('循环泵');
    expect(draft.textContent).toContain('一般件 · 发料免绑码');
    expect(draft.querySelector('[name="tracking_type"], [name="capture_mode"], select[aria-label$="追溯采集"]')).toBeNull();
    await click('同步到模板 BOM', draft);
    expect(button('模板 BOM').getAttribute('aria-selected')).toBe('true');
    expect(field('来源快照').selectedOptions[0].textContent).toContain('产品版本 C · 试制路线草稿');
    await change('同步方式', 'replace');
    expect(container.textContent).toContain('将移除本次未同步的模板物料行，保留子产品行');
    await click('确认同步');
    expect(post).toHaveBeenCalledWith({ source: 'trial', revision_id: 44, version: 0, mode: 'replace' });
    expect(snapshotsRead).toHaveBeenCalledTimes(1);
});

it('只读质量人员可以对照快照但无法写入模板', async () => {
    await mountDrawer({ permissions: ['execution.quality'], initialItems: bomItems });
    expect(button('从路线 / ERP 快照同步').disabled).toBe(true);
    expect(container.textContent).not.toContain('设为 SN');
    await click('ERP / 试制路线 BOM 快照');
    expect(container.textContent).toContain('ERP-1');
    expect(container.textContent).not.toContain('同步到模板 BOM');
});

it('工位绑定默认显示批次，序列号和免绑耗材分别显示', async () => {
    expect(defaultSupplyMode('serial')).toBe('factory_bind');
    expect(defaultSupplyMode('batch')).toBe('factory_consumable');
    expect(defaultSupplyMode('none')).toBe('factory_consumable');
    expect(defaultSupplyMode(null)).toBe('factory_bind');
    await act(async () => root.render(<>
        <SupplyModeBadge mode="factory_bind" />
        <SupplyModeBadge mode="factory_bind" trackingType="none" />
        <SupplyModeBadge mode="factory_bind" trackingType="serial" />
        <SupplyModeBadge mode="issue_exempt" />
        <SupplyModeBadge mode="consume_only" />
    </>));
    const badges = [...container.querySelectorAll('.mes-badge')];
    expect(badges.map((badge) => badge.textContent)).toEqual([
        '批次件 · 逐台绑批', '批次件 · 逐台绑批', '核心件 · 逐件绑 SN', '一般件 · 发料免绑码', '一般件 · 领用耗材',
    ]);
    expect(badges[0].className).not.toBe(badges[2].className);
});

it('模板 BOM 按物料编码、名称、追溯、供料与单个工序组合筛选，不重新请求', async () => {
    const { reads } = await mountDrawer({ initialItems: bomItems });
    const table = container.querySelector('table[aria-label="模板 BOM 明细"]');
    const codes = () => [...table.querySelectorAll('tbody tr')].map((row) => row.cells[1].textContent.split(' · ')[0]);
    expect(table.textContent).toContain('多工序：30 预装(1)、40 复装(2)');
    expect(table.textContent).toContain('30 · 预装');
    expect(codes()).toEqual(['SCREW', 'PUMP', 'TAPE']);
    await change('搜索物料', ' screw ');
    expect(codes()).toEqual(['SCREW']);
    await change('搜索物料', '循环');
    expect(codes()).toEqual(['PUMP']);
    await change('搜索物料', '');
    await change('筛选工序', '30');
    expect(codes()).toEqual(['SCREW', 'PUMP']);
    await change('筛选工序', '40');
    expect(codes()).toEqual(['SCREW']);
    await change('筛选追溯方式', 'serial');
    expect(table.textContent).toContain('没有符合筛选条件');
    await change('筛选工序', '30');
    expect(codes()).toEqual(['PUMP']);
    await click('清空筛选');
    await change('筛选供料方式', 'factory_consumable');
    expect(codes()).toEqual(['TAPE']);
    await change('筛选供料方式', 'factory_bind');
    expect(codes()).toEqual(['SCREW', 'PUMP']);
    expect(reads).toHaveBeenCalledTimes(1);
});

it('编辑多工序物料时仅显式改选工序才提交模板工序编号', async () => {
    const { edit } = await mountDrawer({ initialItems: bomItems });
    await click('编辑');
    expect(field('模板工序').selectedOptions[0].textContent).toBe('保留快照多工序分配');
    await change('备注', '保持分配');
    await click('保存');
    expect(edit.mock.calls[0][0]).toMatchObject({ notes: '保持分配' });
    expect(edit.mock.calls[0][0]).not.toHaveProperty('template_step_id');
    await click('编辑');
    await change('模板工序', '');
    await click('保存');
    expect(edit.mock.calls[1][0]).toHaveProperty('template_step_id', null);
});

it('独立抽屉只读展示主数据追溯方式，编辑只更新新路线的供料预设', async () => {
    const { edit } = await mountDrawer({ initialItems: bomItems });
    const table = container.querySelector('table[aria-label="模板 BOM 明细"]');
    expect(container.querySelector('a[href="/mes/engineering/materials"]').textContent).toBe('管理物料主数据');
    expect(container.querySelector('a[href="/mes/engineering/routes"]').textContent).toBe('前往工艺路线');
    expect(container.textContent).toContain('采集要求请在工艺路线中设置');
    expect(table.rows[0].textContent).toContain('新路线默认供料方式');
    expect(table.rows[1].textContent).toContain('批次追溯');
    expect(table.rows[2].textContent).toContain('序列号 (SN)');
    expect(table.rows[3].textContent).toContain('无需追溯');
    expect(table.textContent).not.toContain('设为 SN');
    await click('编辑', table.rows[1]);
    expect(container.querySelector('[name="tracking_type"], [name="capture_mode"]')).toBeNull();
    await change('新路线默认供料方式', 'factory_consumable');
    await click('保存');
    expect(edit.mock.calls[0][0].supply_mode).toBe('factory_consumable');
    expect(edit.mock.calls[0][0]).not.toHaveProperty('tracking_type');
    expect(edit.mock.calls[0][0]).not.toHaveProperty('capture_mode');
    expectNoMaterialPatch();
});

it('路由内直接前往关联产品版本的工艺路线', async () => {
    await mountDrawer({ initialItems: bomItems, inRouter: true, revisionId: 43 });
    expect(container.querySelector('a[href="/engineering/materials"]')).toBeTruthy();
    await act(async () => container.querySelector('a[href="/engineering/routes/43"]').click());
    expect(container.querySelector('h1').textContent).toBe('工艺路线设计器');
    expectNoMaterialPatch();
});

async function previewWorkbook() {
    const input = container.querySelector('input[type="file"]');
    Object.defineProperty(input, 'files', { value: [new File(['xlsx'], '领料.xlsx')] });
    await act(async () => { input.dispatchEvent(new Event('change', { bubbles: true })); });
    await act(async () => { input.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); });
}

async function applyPicking() {
    await previewWorkbook();
    await click('应用到当前草稿');
}

it('已有 ERP BOM 时领料单不可切换到试制', async () => {
    const onApply = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async () => ok(picking)));
    await act(async () => root.render(<ExcelImportModal open design={{ ...design, source: 'erp' }} onApply={onApply}
        data={{ materials: [material], erp_ref: 'ERP-1' }} />));
    await click('领料清单 (.xlsx)');
    await previewWorkbook();
    expect(container.textContent).toContain('不能切换为试制 BOM');
    expect(button('应用到当前草稿').disabled).toBe(true);
    expect(onApply).not.toHaveBeenCalled();
});

it('工序辅料按编码去重，保留最后的说明并限制在 40 条及每个名称 120 字以内', async () => {
    const onApply = vi.fn();
    const current = { ...design, steps: [{ ...design.steps[0], consumables: [
        { code: 'WIPES', name: '擦拭纸' }, { code: 'wipes', name: '无尘纸' },
    ] }] };
    const items = ['wipes', 'WIPES', ...Array.from({ length: 40 }, (_, i) => 'cons_' + i)]
        .map((code, i) => ({ material_code: code, material_name: '布'.repeat(121), step_name: '总装',
            supply_mode: 'factory_consumable', qty_note: '序号' + i }));
    vi.stubGlobal('fetch', vi.fn(async () => ok({ sheets: [{ name: '组装', items }] })));
    await act(async () => root.render(<ExcelImportModal open design={current} onApply={onApply} data={{}} />));
    await click('领料清单 (.xlsx)');
    await applyPicking();
    const list = onApply.mock.calls[0][0](current).steps[0].consumables;
    expect(list).toHaveLength(40);
    expect(list[0]).toEqual({ name: '布'.repeat(120), code: 'WIPES', qty_note: '序号1' });
    expect(container.textContent).toContain('未匹配 1 项，写入辅料清单 40 项');
});

it('定岗导入跳过空岗位、合并证书，提交更新前正确显示匹配数', async () => {
    const onApply = vi.fn();
    const current = { ...design, steps: [{ ...design.steps[0], required_certifications: ['焊工证'], safety_notes: '佩戴护具' }] };
    const posts = [{ post_name: ' ', min_operators: 9 },
        { post_name: '总装', min_operators: 2, required_certifications: ['焊工证', '电工证'], safety_notes: '检查工具' }];
    vi.stubGlobal('fetch', vi.fn(async () => ok({ sheets: [{ name: '总装车间', posts }] })));
    await act(async () => root.render(<ExcelImportModal open design={current} onApply={onApply} data={{}} />));
    await click('定员定岗表 (.xlsx)');
    await applyPicking();
    expect(container.textContent).toContain('已匹配并更新 1 道工序');
    expect(onApply.mock.calls[0][0](current).steps[0]).toMatchObject({
        required_certifications: ['焊工证', '电工证'], min_operators: 2, safety_notes: '佩戴护具\n检查工具',
    });
});

it('合并后的安全注意事项超过 2000 字时保留原草稿', async () => {
    const onApply = vi.fn();
    const current = { ...design, steps: [{ ...design.steps[0], safety_notes: '安'.repeat(2000) }] };
    vi.stubGlobal('fetch', vi.fn(async () => ok({ sheets: [{ posts: [{ post_name: '总装', safety_notes: '检查工具' }] }] })));
    await act(async () => root.render(<ExcelImportModal open design={current} onApply={onApply} data={{}} />));
    await click('定员定岗表 (.xlsx)');
    await applyPicking();
    expect(container.textContent).toContain('不得超过 2000 字');
    expect(onApply).not.toHaveBeenCalled();
});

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

async function renderEditor() {
    await act(async () => root.render(
        <MemoryRouter initialEntries={['/engineering/routes/43']}>
            <AuthProvider><Routes><Route path="/engineering/routes/:revisionId" element={<RouteDesignerPage />} /></Routes></AuthProvider>
        </MemoryRouter>,
    ));
}

it.each(['trial', 'erp'])('%s 相同物料分配到不同工序时可单独降级采集并撤销', async (source) => {
    const assignments = [{ id: 'build', number: 10, name: '总装' }, { id: 'pack', number: 20, name: '包装' }];
    const erpRows = assignments.map((step) => ({ ...pump, key: 'm6_s' + step.number, qty: 1, step: step.number }));
    const current = {
        ...design, source, steps: assignments,
        bom: assignments.map((step, index) => source === 'erp' ? { key: erpRows[index].key, step_id: step.id }
            : { id: pump.id, qty: '1', step_id: step.id }),
    };
    vi.stubGlobal('fetch', vi.fn(async (url) => {
        if (url === '/api/mes/v1/me') return ok(session);
        if (url === base + '/routes/43') return ok({
            template, revision: { id: 43, revision_code: 'B' }, selected_version: 0, draft: { token: 'initial', design: current },
            design: current, materials: [pump], erp_rows: source === 'erp' ? erpRows : [], versions: [],
        });
        throw new Error('未预期的请求 ' + url);
    }));
    await renderEditor();
    const nav = (label) => [...container.querySelectorAll('.rd2-nav button')].find((b) => b.textContent.includes(label));
    const selects = () => [...container.querySelectorAll('select[aria-label="循环泵 追溯采集"]')];
    await act(async () => nav('物料分配').click());
    expect(selects().map((select) => select.value)).toEqual(['', '']);
    await act(async () => {
        selects()[0].value = 'batch';
        selects()[0].dispatchEvent(new Event('change', { bubbles: true }));
    });
    expect(selects().map((select) => select.value)).toEqual(['batch', '']);
    await act(async () => nav('工艺流程').click());
    await act(async () => container.querySelector('button[aria-label="撤销"]').click());
    await act(async () => nav('物料分配').click());
    expect(selects().map((select) => select.value)).toEqual(['', '']);
    expect(button('保存草稿').disabled).toBe(true);
    expectNoMaterialPatch();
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
    await renderEditor();
    const nav = (label) => [...container.querySelectorAll('.rd2-nav button')].find((b) => b.textContent.includes(label));
    await click('导入 Excel');
    await click('领料清单 (.xlsx)');
    await applyPicking();
    await act(async () => container.querySelector('dialog[open] button[aria-label="关闭"]').click());
    await act(async () => container.querySelector('button[aria-label="撤销"]').click());
    expect(button('保存草稿').disabled).toBe(true);
    await act(async () => container.querySelector('button[aria-label="重做"]').click());
    await act(async () => nav('物料分配').click());
    expect(button('同步到模板 BOM').disabled).toBe(true);
    expect(button('同步到模板 BOM').title).toContain('请先保存草稿后再同步到模板 BOM');
    await click('保存草稿');
    expect(saves[0].sync_template_bom).toBe(true);
    expect(container.textContent).toContain('草稿已保存，并已同步 1 项物料到模板 BOM');
    expect(container.textContent).toContain('模板预设');
    await click('同步到模板 BOM');
    expect(sync).toHaveBeenCalledWith({ source: 'trial', revision_id: 43, version: 0, mode: 'merge' });
    expect(optionsRead).toHaveBeenCalledTimes(2);
    await act(async () => nav('基础与终检').click());
    await change('路线名称', '装配路线修改');
    await click('保存草稿');
    expect(saves).toHaveLength(2);
    expect(saves[1]).not.toHaveProperty('sync_template_bom');
});
