// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { createMemoryRouter, RouterProvider } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import MaterialsPage from '../pages/engineering/MaterialsPage.jsx';
import ProductsPage from '../pages/engineering/ProductsPage.jsx';
import LinesWorkstationsPage from '../pages/engineering/LinesWorkstationsPage.jsx';

const base = '/api/mes/v1/engineering';
const product = { id: 2, code: 'MES-02', name: '第二款产品', unit_of_measure: 'pcs', is_active: true };
const subProduct = { id: 3, code: 'SUB-001', name: '控制组件', unit_of_measure: 'set', is_active: true };
const template = { id: 22, product_type_id: 2, name: '装配工艺模板', version: 1, is_active: true, steps: [{ id: 30, number: 10, name: '装配' }] };
const revision = { id: 42, revision_code: 'B.1', process_template_id: 22, lifecycle_status: 'released' };
const material = { id: 100, code: 'SCREW', name: '装配螺钉', unit_of_measure: 'pcs', is_active: true };
const line1 = { id: 1, code: 'L1', name: '主产线', warehouse_id: null, warehouse: null, workstations: [], product_type_ids: [], product_types: [], is_active: true };
const line2 = { ...line1, id: 2, code: 'L2', name: '第二产线' };
const rawWarehouse = { id: 5, code: 'WH-RAW', name: '主原料仓', kind: 'raw_material', is_default: true, is_active: true };
const mixedWarehouse = { id: 6, code: 'WH-MIX', name: '综合仓', kind: 'mixed', is_default: false, is_active: true };
const assembly = { id: 10, code: 'ASM', name: '装配', is_active: true, scope: 'system' };
const packing = { id: 11, code: 'PACK', name: '包装', is_active: true, scope: 'tenant' };
const laser = { id: 12, code: 'LASER', name: '激光标识', is_active: true, scope: 'tenant' };
const bomPath = '/templates/22/bom';

let root;
let container;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    if (!HTMLDialogElement.prototype.showModal) {
        HTMLDialogElement.prototype.showModal = function showModal() { this.open = true; };
        HTMLDialogElement.prototype.close = function close() { this.open = false; };
    }
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

async function mount(Page, routes = {}, permissions = ['execution.engineer']) {
    const handlers = {
        'GET /products': [product, subProduct],
        'GET /products/2/revisions': [revision],
        'GET /products/2/templates': [template],
        'GET /products/2/subassembly-tree': {
            root: { id: product.id, code: product.code, name: product.name, product_kind: 'finished', is_active: true, route_status: 'none' },
            summary: { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false },
            children: [],
            used_in_parents: [],
        },
        'GET /products/3/revisions': [],
        'GET /products/3/templates': [],
        'GET /products/3/subassembly-tree': {
            root: { id: subProduct.id, code: subProduct.code, name: subProduct.name, product_kind: 'finished', is_active: true, route_status: 'none' },
            summary: { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false },
            children: [],
            used_in_parents: [],
        },
        'GET /materials': [material],
        'GET /material-types': [],
        'GET /lines': [line1],
        'GET /warehouses': [rawWarehouse, mixedWarehouse],
        'GET /capabilities': [assembly, packing],
        'GET /crafts': [],
        ...routes,
    };
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const { pathname } = new URL(url, 'http://mes.test');
        if (pathname === '/api/mes/v1/me') {
            return Response.json({ data: { user: { id: 1 }, tenant_id: 9, permissions } });
        }
        const key = `${options.method ?? 'GET'} ${pathname.slice(base.length)}`;
        if (!Object.hasOwn(handlers, key)) throw new Error(`Unexpected request ${key}`);
        const handler = handlers[key];
        if (typeof handler === 'function') {
            const result = await handler(options);
            if (result instanceof Response) return result;
            return Response.json({ ok: true, data: result });
        }
        return Response.json({ ok: true, data: handler });
    }));
    const router = createMemoryRouter([
        { path: '/engineering/master', element: <Page /> },
        { path: '/engineering/materials', element: <MaterialsPage /> },
        { path: '/engineering/routes/42', element: <h1>版本 B.1 工艺路线</h1> },
    ], { basename: '/mes', initialEntries: ['/mes/engineering/master'] });
    await act(async () => root.render(<AuthProvider><RouterProvider router={router} /></AuthProvider>));
    return router;
}

async function find(predicate, description) {
    for (let attempts = 0; attempts < 60; attempts++) {
        const element = predicate();
        if (element) return element;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`Missing ${description}. Rendered: ${container.textContent}`);
}

const bySelector = (selector) => find(() => container.querySelector(selector), selector);
const textButton = (label, scope = container) => [...scope.querySelectorAll('button')].find((element) => element.textContent.trim() === label);
const button = (label, scope = container) => find(() => textButton(label, scope), `button ${label}`);
const heading = (label) => find(() => [...container.querySelectorAll('h1,h2,h3')].find((element) => element.textContent === label), label);
const dialog = (title) => find(() => [...container.querySelectorAll('dialog[open]')].find((element) => (
    document.getElementById(element.getAttribute('aria-labelledby'))?.textContent === title
)), `dialog ${title}`);

async function click(label, scope = container) {
    const target = await button(label, scope);
    expect(target.disabled).toBe(false);
    await act(async () => target.click());
}

async function openMaterials() {
    const link = await bySelector('a[href="/mes/engineering/materials"]');
    expect(link.textContent).toBe('物料主数据');
    await act(async () => link.click());
    await heading('物料主数据');
    expect(container.querySelector('dialog[open]')).toBeNull();
    return bySelector('table[aria-label="物料目录"]');
}

async function submit(scope, fields) {
    const form = scope.querySelector('form');
    for (const [name, value] of Object.entries(fields)) form.elements[name].value = value;
    expect(form.checkValidity()).toBe(true);
    await act(async () => form.requestSubmit());
}

async function upload(scope, contents, filename) {
    const file = new File([contents], filename, { type: 'text/csv' });
    const field = scope.querySelector('input[type="file"]');
    expect(field.accept).toBe('.csv,.xlsx,.xls');
    Object.defineProperty(field, 'files', { configurable: true, value: [file] });
    await act(async () => field.dispatchEvent(new Event('change', { bubbles: true })));
    const form = field.form;
    await act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
}

async function select(scope, label, value) {
    const element = [...scope.querySelectorAll('label')].find((labelElement) => labelElement.textContent === label).control;
    await act(async () => {
        element.value = String(value);
        element.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

async function check(scope, label) {
    const element = [...scope.querySelectorAll('label')].find((labelElement) => labelElement.textContent.includes(label));
    await act(async () => element.querySelector('input').click());
}

describe('工程主数据', () => {
    it('displays the selected product, revision, template and the #97 route canvas link', async () => {
        await mount(ProductsPage);
        expect((await bySelector('ul[aria-label="产品列表"]')).textContent).toContain(product.code);
        expect((await bySelector('table[aria-label="产品版本"] tbody tr')).textContent).toContain('B.1');
        expect((await bySelector('table[aria-label="工艺模板"] tbody tr')).textContent).toContain(template.name);
        expect((await bySelector('a[href="/mes/settings?tab=lot-sequences&product_id=2"]')).textContent.trim()).toBe('发号规则');
        expect(fetch.mock.calls.some(([url]) => url.includes('/settings/lot-sequences'))).toBe(false);
        const treeCta = await find(
            () => [...container.querySelectorAll('a[href="/mes/engineering/routes/42"]')].find((el) => el.textContent.trim() === '前往设计工艺路线'),
            'subassembly tree route CTA',
        );
        expect(treeCta.textContent.trim()).toBe('前往设计工艺路线');
        const link = await bySelector('table[aria-label="产品版本"] a[href="/mes/engineering/routes/42"]');
        expect(link.textContent).toBe('设计工艺路线 →');
        await act(async () => link.click());
        expect((await heading('版本 B.1 工艺路线')).textContent).toContain('B.1');
    });

    it('hides the numbering link from read-only product viewers', async () => {
        await mount(ProductsPage, {}, ['execution.quality']);
        await bySelector('table[aria-label="产品版本"] tbody tr');
        expect(container.querySelector('a[href^="/mes/settings?tab=lot-sequences"]')).toBeNull();
        expect(fetch.mock.calls.some(([url]) => url.includes('/settings/lot-sequences'))).toBe(false);
    });

    it('creates a draft, associates a template and releases the revision', async () => {
        let revisions = [];
        const associate = vi.fn(({ body }) => {
            expect(JSON.parse(body)).toEqual({ process_template_id: 22 });
            revisions = [{ ...revisions[0], process_template_id: 22 }];
            return revisions[0];
        });
        await mount(ProductsPage, {
            'GET /products/2/revisions': () => revisions,
            'POST /products/2/revisions': ({ body }) => {
                expect(JSON.parse(body)).toMatchObject({ revision_code: 'B.1', process_template_id: null });
                revisions = [{ ...revision, process_template_id: null, lifecycle_status: 'draft' }];
                return revisions[0];
            },
            'POST /revisions/42/associate-template': associate,
            'POST /revisions/42/release': () => {
                revisions = [{ ...revision }];
                return revisions[0];
            },
        });
        await click('新建草稿版本');
        await submit(await dialog('新建草稿版本'), { revision_code: 'B.1' });
        await click('关联模板');
        await submit(await dialog('关联工艺模板'), { process_template_id: '22' });
        await find(() => {
            const release = textButton('发布版本');
            return release && !release.disabled ? release : null;
        }, 'enabled release action');
        await click('发布版本');
        await click('发布', await dialog('发布产品版本'));
        expect(associate).toHaveBeenCalledTimes(1);
        await find(() => container.querySelector('table[aria-label="产品版本"] tbody')?.textContent.includes('已发布'), 'released status');
    });

    it('separates editable template BOM rows from formal ERP and trial route snapshots', async () => {
        const pump = { ...material, code: 'PUMP', name: '循环泵', tracking_type: 'serial' };
        await mount(ProductsPage, {
            'GET /materials': [pump],
            [`GET ${bomPath}`]: [{ id: 1, material_id: pump.id, material: pump, supply_mode: 'factory_bind', quantity_per_unit: '2.0000', scrap_percentage: 3, per: 'unit' }],
            [`GET ${bomPath}/snapshots`]: {
                execution_boms: [{ source: 'erp', revision_id: 42, revision_code: 'B.1', source_ref: 'ERP-92', rows: [
                    { id: pump.id, code: pump.code, tracking_type: 'serial', qty: 4, step: 10, supply_mode: 'factory_bind' },
                ] }],
                trial_route_boms: [{ source: 'trial', revision_id: 42, revision_code: 'B.1', version: 1, rows: [
                    { id: pump.id, code: pump.code, qty: 3, step: 10, supply_mode: 'factory_consumable' },
                ] }],
            },
        });
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        const templateTab = await button('模板 BOM', drawer);
        expect(templateTab.getAttribute('aria-selected')).toBe('true');
        const details = await bySelector('table[aria-label="模板 BOM 明细"]');
        expect(details.textContent).toContain('2.0000');
        expect(details.textContent).toContain('核心件 · 逐件绑 SN');
        expect((await button('新增 BOM 行', drawer)).disabled).toBe(false);

        await click('ERP / 试制路线 BOM 快照', drawer);
        const snapshotTab = await button('ERP / 试制路线 BOM 快照', drawer);
        const panel = document.getElementById(snapshotTab.getAttribute('aria-controls'));
        expect(snapshotTab.getAttribute('aria-selected')).toBe('true');
        expect(document.getElementById(templateTab.getAttribute('aria-controls')).hidden).toBe(true);
        await heading('ERP BOM 快照');
        expect(panel.textContent).toContain('只读');
        expect(panel.textContent).toContain('ERP-92');
        expect(panel.querySelector('table[aria-label="ERP BOM 快照"]').textContent).toContain('核心件 · 逐件绑 SN');
        expect(panel.querySelector('table[aria-label="试制路线 BOM"]').textContent).toContain(pump.code);
        expect(panel.querySelector('table[aria-label="试制路线 BOM"]').textContent).toContain('一般件 · 发料免绑码');
        expect(textButton('新增 BOM 行', panel)).toBeUndefined();
    });

    it('产品页允许质量人员通过链接查看物料，进入页面前不加载物料目录', async () => {
        const changes = vi.fn(() => [{
            id: 1, from_label: '批次', to_label: '序列号', source_label: '手动修改',
            performer_name: '质量员', performed_at: '2026-12-17T04:00:00Z', reason: '按件管理',
            impact: { counts: { active_lots_count: 2 } },
        }]);
        await mount(ProductsPage, { 'GET /materials/100/tracking-changes': changes }, ['execution.quality']);
        expect(fetch.mock.calls.some(([path]) => path.startsWith(base + '/materials'))).toBe(false);
        const catalog = await openMaterials();
        expect(catalog.textContent).toContain(material.code);
        expect(changes).not.toHaveBeenCalled();
        expect(catalog.querySelectorAll('tbody button')).toHaveLength(1);
        expect(textButton('新建物料')).toBeUndefined();
        await click('变更记录', catalog);
        const history = await dialog('追溯方式变更记录');
        expect(changes).toHaveBeenCalledOnce();
        expect(history.textContent).toContain('批次 → 序列号');
        expect(history.textContent).toContain('质量员 · 手动修改');
        expect(history.textContent).toContain('按件管理');
        expect(history.textContent).toContain('在库批次 2');
        expect(history.querySelector('time').dateTime).toBe('2026-12-17T04:00:00Z');
        expect(history.querySelector('form')).toBeNull();
    });

    it('产品写入期间禁用物料入口，完成后恢复链接', async () => {
        let finish;
        const pending = new Promise((resolve) => { finish = resolve; });
        await mount(ProductsPage, { 'POST /products/2/toggle-active': () => pending });
        await click('停用产品');
        expect(container.querySelector('a[href="/mes/engineering/materials"]')).toBeNull();
        expect((await button('物料主数据')).disabled).toBe(true);
        await act(async () => finish({ ...product, is_active: false }));
        expect((await bySelector('a[href="/mes/engineering/materials"]')).textContent).toBe('物料主数据');
    });

    it('分类加载失败时仍可从产品页进入物料目录并新建未分类物料', async () => {
        const create = vi.fn(({ body }) => ({ id: 101, ...JSON.parse(body) }));
        await mount(ProductsPage, {
            'GET /material-types': () => Response.json({ message: '分类暂不可用' }, { status: 503 }),
            'POST /materials': create,
        });
        await openMaterials();
        expect(container.textContent).toContain('分类暂不可用');
        await click('新建物料');
        await submit(await dialog('新建物料'), { code: 'NUT', name: '螺母' });
        expect(create).toHaveBeenCalledOnce();
        expect(JSON.parse(create.mock.calls[0][0].body)).not.toHaveProperty('material_type_id');
        expect(container.textContent).toContain('已创建 NUT');
    });

    it('模板 BOM 显示追溯属性，支持手动指定、修改和恢复自动供料方式', async () => {
        const screw = { ...material, tracking_type: 'batch' };
        const pump = { ...material, id: 101, code: 'PUMP', name: '循环泵', tracking_type: 'serial' };
        const tape = { ...material, id: 102, code: 'TAPE', name: '胶带', tracking_type: 'none' };
        let rows = [];
        const writes = [];
        const save = ({ body }) => {
            const fields = JSON.parse(body);
            writes.push(fields);
            rows = [{ id: 1, material_id: screw.id, material: screw, ...fields, effective_supply_mode: fields.supply_mode ?? 'factory_consumable' }];
            return rows[0];
        };
        await mount(ProductsPage, {
            'GET /materials': [screw, pump, tape],
            [`GET ${bomPath}`]: () => rows,
            [`POST ${bomPath}`]: save,
            [`PATCH ${bomPath}/1`]: save,
        });
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        const details = await bySelector('table[aria-label="模板 BOM 明细"]');
        expect(details.querySelector('thead').textContent).toContain('新路线默认供料方式');
        expect(details.querySelector('tbody td').colSpan).toBe(details.querySelectorAll('th').length);
        await click('新增 BOM 行', drawer);
        await select(drawer, '物料', pump.id);
        expect(drawer.querySelector('form').textContent).toContain('序列号 (SN)');
        await select(drawer, '物料', tape.id);
        expect(drawer.querySelector('form').textContent).toContain('无需追溯');
        await select(drawer, '物料', screw.id);
        expect(drawer.querySelector('form').textContent).toContain('批次追溯');
        expect(drawer.querySelector('[name="supply_mode"]').value).toBe('');
        await select(drawer, '新路线默认供料方式', 'factory_bind');
        await submit(drawer, { quantity_per_unit: '2' });
        expect(writes[0]).toMatchObject({ material_id: screw.id, supply_mode: 'factory_bind' });
        expect(details.textContent).toContain('批次件 · 逐台绑批');
        expect(details.textContent).toContain('手动');

        await click('编辑', details);
        expect(drawer.querySelector('[name="supply_mode"]').value).toBe('factory_bind');
        await select(drawer, '新路线默认供料方式', 'supplier_provided');
        await submit(drawer, {});
        expect(writes[1].supply_mode).toBe('supplier_provided');
        expect(details.textContent).toContain('供应商随件 · 免发料');
        await click('编辑', details);
        await select(drawer, '新路线默认供料方式', '');
        await submit(drawer, {});
        expect(writes[2].supply_mode).toBeNull();
        expect(details.textContent).toContain('一般件 · 发料免绑码');
        expect(details.textContent).toContain('自动');
    });

    it('切换为子产品时清除已选物料的供料方式', async () => {
        const create = vi.fn(({ body }) => JSON.parse(body));
        await mount(ProductsPage, { [`GET ${bomPath}`]: [], [`POST ${bomPath}`]: create });
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        await click('新增 BOM 行', drawer);
        await select(drawer, '新路线默认供料方式', 'factory_consumable');
        await select(drawer, '组件类型', 'product');
        expect(drawer.querySelector('[name="supply_mode"]')).toBeNull();
        await select(drawer, '子产品', subProduct.id);
        await submit(drawer, { quantity_per_unit: '1' });
        expect(JSON.parse(create.mock.calls[0][0].body)).toMatchObject({ product_type_id: subProduct.id, supply_mode: null });
    });

    it('从物料目录新建物料后返回产品页，可在模板 BOM 选用并保留该物料', async () => {
        const washer = { id: 101, code: 'WASHER', name: '防松垫圈', unit_of_measure: 'pcs', is_active: true };
        let materials = [material];
        let rows = [];
        const updateBom = vi.fn(({ body }) => {
            const fields = JSON.parse(body);
            expect(fields).toMatchObject({ quantity_per_unit: '4', template_step_id: 30, notes: '双侧安装' });
            expect(fields).not.toHaveProperty('material_id');
            rows = [{ ...rows[0], ...fields }];
            return rows[0];
        });
        const router = await mount(ProductsPage, {
            'GET /materials': () => materials,
            'POST /materials': ({ body }) => {
                expect(JSON.parse(body)).toMatchObject({ code: washer.code, name: washer.name, unit_of_measure: 'pcs' });
                materials = [...materials, washer];
                return washer;
            },
            [`GET ${bomPath}`]: () => rows,
            [`POST ${bomPath}`]: ({ body }) => {
                const fields = JSON.parse(body);
                expect(fields).toMatchObject({ material_id: 101, quantity_per_unit: '2', scrap_percentage: '2.5', template_step_id: 30 });
                expect(fields).not.toHaveProperty('unit_of_measure');
                rows = [{ id: 1, ...fields, material: washer }];
                return rows[0];
            },
            [`PATCH ${bomPath}/1`]: updateBom,
        });
        const catalog = await openMaterials();
        await click('新建物料');
        await submit(await dialog('新建物料'), { code: washer.code, name: washer.name });
        expect(container.textContent).toContain('已创建 WASHER');
        expect(catalog.textContent).toContain(washer.code);
        await act(async () => router.navigate(-1));
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        await click('新增 BOM 行', drawer);
        await select(drawer, '物料', washer.id);
        expect(drawer.querySelector('input[readonly]').value).toBe('pcs');
        await submit(drawer, { quantity_per_unit: '2', scrap_percentage: '2.5', template_step_id: '30' });
        const details = await bySelector('table[aria-label="模板 BOM 明细"]');
        expect(details.textContent).toContain('WASHER');
        await click('编辑', details);
        await submit(drawer, { quantity_per_unit: '4', notes: '双侧安装' });
        expect(updateBom).toHaveBeenCalledTimes(1);
        expect(details.textContent).toContain('双侧安装');
    });

    it('previews multipart CSV errors and commits the corrected preview with the same key on retry', async () => {
        const token = '01JYDXW1TB69QWY3N4N0YK6GB1';
        const importedRow = {
            id: 1, product_type_id: 3, product_type: subProduct, template_step_id: 30,
            quantity_per_unit: '2.0000', scrap_percentage: 0, per: 'unit',
        };
        let bomRows = [];
        const commit = vi.fn(({ body, headers }) => {
            expect(JSON.parse(body)).toEqual({ token });
            expect(headers.get('Idempotency-Key')).toMatch(/^[a-f0-9-]{36}$/i);
            if (commit.mock.calls.length === 1) throw new Error('Connection closed');
            expect(headers.get('Idempotency-Key')).toBe(commit.mock.calls[0][0].headers.get('Idempotency-Key'));
            bomRows = [importedRow];
            return { created: 1, updated: 0, items: bomRows };
        });
        const preview = vi.fn(({ body, headers }) => {
            expect(body).toBeInstanceOf(FormData);
            expect(headers.has('Content-Type')).toBe(false);
            expect([...body.keys()]).toEqual(['file']);
            if (body.get('file').name === 'invalid.csv') {
                return { token: null, template_id: 22, can_import: false, rows: [
                    { row: 2, action: 'error', item: null, errors: { component_product_code: ['请选择当前组织内有效的物料或子产品编码。'], supply_mode: ['供料方式无效。'] } },
                    { row: 3, action: 'update', item: { material_id: material.id, supply_mode: 'factory_consumable' }, errors: {} },
                ] };
            }
            return { token, template_id: 22, can_import: true, rows: [
                { row: 2, action: 'create', item: importedRow, errors: {} },
            ] };
        });
        await mount(ProductsPage, {
            [`GET ${bomPath}`]: () => bomRows,
            [`POST ${bomPath}/import-preview`]: preview,
            [`POST ${bomPath}/import`]: commit,
        });
        await click('管理 BOM');
        await click('CSV 导入', await dialog('管理 BOM · 装配工艺模板 · V1'));
        const modal = await dialog('CSV BOM 导入向导');
        const sample = modal.querySelector('a[download]');
        expect(sample.href).toContain('component_product_code');
        expect(sample.href).toContain('step_number');
        expect(decodeURIComponent(sample.href)).toContain('step_number,per,supply_mode,notes');
        await upload(modal, 'material_code,component_product_code,quantity_per_unit,step_number,supply_mode\n,INVALID,2,10,invalid\nSCREW,,2,10,factory_consumable\n', 'invalid.csv');
        const previewTable = await bySelector('table[aria-label="CSV 导入预览"]');
        const modeColumn = [...previewTable.querySelectorAll('th')].findIndex((cell) => cell.textContent === '供料与绑定');
        expect(previewTable.querySelector('tbody tr').cells[modeColumn].textContent).toBe('—');
        expect(previewTable.textContent).toContain('子产品编码 · 请选择当前组织内有效的物料或子产品编码。');
        expect(previewTable.textContent).toContain('供料与绑定方式 · 供料方式无效。');
        expect(previewTable.textContent).toContain('一般件 · 发料免绑码');
        expect((await button('确认导入', modal)).disabled).toBe(true);
        expect(commit).not.toHaveBeenCalled();
        await upload(modal, 'component_product_code,quantity_per_unit,step_number\nSUB-001,2,10\n', 'valid.csv');
        expect((await bySelector('table[aria-label="CSV 导入预览"]')).textContent).toContain('有效 · 新增');
        expect((await bySelector('table[aria-label="CSV 导入预览"]')).textContent).toContain('自动');
        await click('确认导入', modal);
        expect(modal.textContent).toContain('网络连接失败');
        await click('确认导入', modal);
        expect(modal.textContent).toContain('新增 1 行，更新 0 行');
        expect(preview).toHaveBeenCalledTimes(2);
        expect(commit).toHaveBeenCalledTimes(2);
        expect((await bySelector('table[aria-label="模板 BOM 明细"]')).textContent).toContain('SUB-001');
    });

    it('shows the paired terminal count separately from workstation capacity', async () => {
        const workstation = {
            id: 9, line_id: 1, code: 'WS-01', name: '装配工位', workstation_type_id: assembly.id,
            execution_capacity: 3, is_active: true, terminal_paired: true, terminal_count: 2, craft_bindings: [],
        };
        await mount(LinesWorkstationsPage, { 'GET /lines': [{ ...line1, workstations: [workstation] }] });

        const row = await bySelector('table[aria-label="工位清单"] tbody tr');
        expect(row.textContent).toContain(workstation.code);
        expect(row.textContent).toContain('已配对 2 台');
    });

    it('collapses legacy workstation craft bindings in a details block while preserving edits and saving', async () => {
        const crafts = [
            { id: 31, code: 'ELEC', name: '电气装配', is_active: true },
            { id: 32, code: 'PIPE', name: '管路装配', is_active: true },
        ];
        const workstation = {
            id: 9, line_id: 1, code: 'WS-01', name: '装配工位', workstation_type_id: assembly.id,
            execution_capacity: 1, is_active: true, terminal_paired: false,
            craft_bindings: [
                { qualification_id: 1, user_name: '王师傅', craft_ids: [31] },
                { qualification_id: 19, user_name: '赵师傅', craft_ids: [] },
                { qualification_id: 46, craft_ids: [32] },
            ],
        };
        let patchedBody = null;
        await mount(LinesWorkstationsPage, {
            'GET /lines': [{ ...line1, workstations: [workstation] }],
            'GET /crafts': crafts,
            'PATCH /workstations/9': ({ body }) => {
                patchedBody = JSON.parse(body);
                return { ...workstation, ...patchedBody };
            },
        }, ['execution.engineer', 'execution.supervise']);

        await click('编辑工位');
        const drawer = await dialog('编辑工位');
        const details = await find(() => drawer.querySelector('details'), 'legacy craft bindings details');
        expect(details.open).toBe(false);
        expect(details.hasAttribute('open')).toBe(false);
        expect(details.querySelector('summary').textContent.trim())
            .toBe('兼容历史工位授权记录（共 3 条，新人员工种请统一在「系统设置 → 车间工人与工牌」维护）');

        await act(async () => details.querySelector('summary').click());
        await find(() => details.querySelectorAll('fieldset').length === 3, 'craft binding fieldsets');
        const fieldsets = [...details.querySelectorAll('fieldset')];
        expect(fieldsets.map((node) => node.querySelector('legend').textContent)).toEqual([
            '操作员工种 · 王师傅 · 授权记录 #1',
            '操作员工种 · 赵师傅 · 授权记录 #19',
            '操作员工种 · 授权记录 #46',
        ]);
        await check(fieldsets[1], '管路装配');
        await submit(drawer, {});
        expect(patchedBody.craft_bindings).toEqual([{ qualification_id: 19, craft_ids: [32] }]);
    });

    it('creates line 2, syncs its products, and binds multiple capabilities including a newly created entry', async () => {
        let lines = [line1];
        let capabilities = [assembly, packing];
        const createStation = vi.fn(({ body }) => {
            const values = JSON.parse(body);
            expect(values).toEqual({
                code: 'WS-02', name: '第二装配工位', workstation_type_id: 10, execution_capacity: 3, execution_capability_ids: [11, 12],
            });
            const workstation = { ...values, id: 9, line_id: 2, is_active: true, terminal_paired: false, craft_bindings: [] };
            lines = [line1, { ...lines[1], workstations: [workstation] }];
            return workstation;
        });
        await mount(LinesWorkstationsPage, {
            'GET /lines': () => lines,
            'GET /capabilities': () => capabilities,
            'POST /lines': ({ body }) => {
                expect(JSON.parse(body)).toMatchObject({ code: 'L2', name: '第二产线' });
                lines = [line1, line2];
                return line2;
            },
            'POST /lines/2/product-types': ({ body }) => {
                expect(JSON.parse(body)).toEqual({ product_type_ids: [2, 3] });
                lines = [line1, { ...line2, product_type_ids: [2, 3], product_types: [product, subProduct] }];
                return lines[1];
            },
            'POST /capabilities': ({ body }) => {
                expect(JSON.parse(body)).toMatchObject({ code: 'LASER', name: '激光标识' });
                capabilities = [...capabilities, laser];
                return laser;
            },
            'POST /lines/2/workstations': createStation,
        });
        await click('新建产线');
        await submit(await dialog('新建产线'), { code: 'L2', name: '第二产线' });
        await heading('第二产线');
        await click('维护适用型号');
        const mapping = await dialog('适用产品型号');
        await check(mapping, 'MES-02');
        await check(mapping, 'SUB-001');
        await click('保存适用型号', mapping);
        expect((await bySelector('section.mes-card .mes-badge--teal')).textContent).toContain('MES-02');

        await click('工位能力字典');
        await click('新建能力');
        await submit(await dialog('新建能力'), { code: 'LASER', name: '激光标识' });
        await find(() => container.querySelector('table[aria-label="工位能力字典"]')?.textContent.includes('LASER'), 'new capability');
        await click('产线与工位');
        await click('新建工位');
        const workstation = await dialog('新建工位');
        await select(workstation, '主工位类型', 10);
        await check(workstation, 'PACK');
        await check(workstation, 'LASER');
        await submit(workstation, { code: 'WS-02', name: '第二装配工位', execution_capacity: '3' });
        await find(() => container.querySelector('table[aria-label="工位清单"]')?.textContent.includes('WS-02'), 'new workstation');
        const table = container.querySelector('table[aria-label="工位清单"]');
        expect(table.textContent).toContain('包装');
        expect(table.textContent).toContain('激光标识');
        expect(table.textContent).toContain('未配对');
        expect(createStation).toHaveBeenCalledTimes(1);
    });

    it('displays, sets and clears the optional reference warehouse on a line', async () => {
        let current = { ...line1, warehouse_id: rawWarehouse.id, warehouse: rawWarehouse };
        const patches = [];
        await mount(LinesWorkstationsPage, {
            'GET /lines': () => [current],
            'PATCH /lines/1': ({ body }) => {
                const payload = JSON.parse(body);
                patches.push(payload);
                const nextWh = payload.warehouse_id === mixedWarehouse.id ? mixedWarehouse : null;
                current = { ...current, warehouse_id: payload.warehouse_id, warehouse: nextWh };
                return current;
            },
        });

        await find(() => container.textContent.includes('WH-RAW · 主原料仓'), 'initial reference warehouse badge');
        await click('编辑产线');
        const editDrawer = await dialog('编辑产线');
        expect(editDrawer.textContent).toContain('设置后发料单会优先推荐该仓批次，仍允许从其他启用原料仓跨仓发料。');
        await select(editDrawer, '默认参考原料仓（可选）', String(mixedWarehouse.id));
        await submit(editDrawer, { code: 'L1', name: '主产线' });
        await find(() => container.textContent.includes('WH-MIX · 综合仓'), 'updated reference warehouse badge');

        await click('编辑产线');
        const clearDrawer = await dialog('编辑产线');
        await select(clearDrawer, '默认参考原料仓（可选）', '');
        await submit(clearDrawer, { code: 'L1', name: '主产线' });
        await find(() => container.textContent.includes('不限仓库（全厂原料仓共享）'), 'cleared reference warehouse text');

        expect(patches).toEqual([
            { code: 'L1', name: '主产线', description: '', warehouse_id: mixedWarehouse.id },
            { code: 'L1', name: '主产线', description: '', warehouse_id: null },
        ]);
    });

    it('omits unchanged warehouse_id when editing a line referencing an inactive or soft-deleted warehouse', async () => {
        const deletedWh = { id: 9, code: 'WH-DEL', name: '旧料仓', kind: 'raw_material', is_active: true, deleted_at: '2026-12-01T00:00:00Z' };
        let current = { ...line1, warehouse_id: deletedWh.id, warehouse: deletedWh };
        const patches = [];
        await mount(LinesWorkstationsPage, {
            'GET /lines': () => [current],
            'PATCH /lines/1': ({ body }) => {
                const payload = JSON.parse(body);
                patches.push(payload);
                current = { ...current, ...payload };
                return current;
            },
        });

        await find(() => container.textContent.includes('WH-DEL · 旧料仓（已删除）'), 'deleted reference warehouse label');
        await click('编辑产线');
        const drawer = await dialog('编辑产线');
        expect(drawer.textContent).toContain('WH-DEL · 旧料仓（已删除）');
        await submit(drawer, { code: 'L1', name: '重命名产线' });
        expect(patches).toEqual([{ code: 'L1', name: '重命名产线', description: '' }]);
    });

    it('删除工位仅在生产管理确认后发起请求，能力字典可按中文状态检索', async () => {
        const remove = vi.fn(() => ({ deleted: true }));
        await mount(LinesWorkstationsPage, {
            'GET /lines': [{ ...line1, workstations: [{ id: 9, code: 'WS-09', name: '试压工位', is_active: true }] }],
            'DELETE /workstations/9': remove,
            'GET /capabilities': [{ ...assembly, scope: 'system' }, { ...packing, is_active: false }],
        }, ['tab:production']);
        await click('删除工位');
        expect(remove).not.toHaveBeenCalled();
        const modal = await dialog('删除工位');
        expect(modal.textContent).toContain('WS-09');
        await act(async () => textButton('删除', modal).click());
        expect(remove).toHaveBeenCalledOnce();
        await click('工位能力字典');
        const search = await bySelector('input[aria-label="搜索工位能力字典"]');
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(search, '系统预置');
            search.dispatchEvent(new Event('input', { bubbles: true }));
        });
        const rows = container.querySelector('table[aria-label="工位能力字典"] tbody');
        expect(rows.textContent).toContain(assembly.name);
        expect(rows.textContent).not.toContain(packing.name);
    });

    it('产品新建与编辑保留半成品属性，标识同步物料的追溯限制', async () => {
        let component;
        const create = vi.fn(({ body }) => {
            component = { ...subProduct, ...JSON.parse(body), manufactured_material: { tracking_type: 'batch' } };
            return component;
        });
        const edit = vi.fn(({ body }) => {
            component = { ...component, ...JSON.parse(body) };
            return component;
        });
        await mount(ProductsPage, {
            'GET /products': () => component ? [product, component] : [product],
            'POST /products': create, 'PATCH /products/3': edit,
        });
        await click('新建产品');
        const drawer = await dialog('新建产品');
        expect(drawer.querySelector('[name="product_kind"]').value).toBe('finished');
        await select(drawer, '产品属性', 'semi_finished');
        expect(drawer.textContent).toContain('自动同步同编码的自制物料');
        await submit(drawer, { code: subProduct.code, name: subProduct.name });
        expect(JSON.parse(create.mock.calls[0][0].body).product_kind).toBe('semi_finished');
        await find(() => container.querySelector('ul[aria-label="产品列表"] [aria-current="true"]')?.textContent.includes('半成品'), '半成品标签');
        expect(container.textContent).toContain('同编码物料尚未按 SN 追溯');

        await click('编辑产品');
        const editing = await dialog('编辑产品');
        expect(editing.querySelector('[name="product_kind"]').value).toBe('semi_finished');
        await select(editing, '产品属性', 'finished');
        expect(editing.textContent).not.toContain('自动同步同编码的自制物料');
        await submit(editing, {});
        expect(JSON.parse(edit.mock.calls[0][0].body).product_kind).toBe('finished');
        expect(container.querySelector('ul[aria-label="产品列表"]').textContent).not.toContain('半成品');
    });

    it('一键向导创建半成品并跳转到工艺草稿', async () => {
        const quickStart = vi.fn(() => ({ route_revision_id: 42 }));
        await mount(ProductsPage, { 'GET /route-blueprints': [], 'POST /products/quick-start': quickStart });
        await click('新产品一键向导');
        const modal = await dialog('新产品一键向导');
        await select(modal, '产品属性', 'semi_finished');
        expect(modal.textContent).toContain('新物料按 SN 追溯');
        await submit(modal, { code: 'BOX', name: '控制箱' });
        expect(JSON.parse(quickStart.mock.calls[0][0].body)).toMatchObject({
            code: 'BOX', name: '控制箱', product_kind: 'semi_finished', reuse_existing_product: false,
        });
        await heading('版本 B.1 工艺路线');
    });

    it('复用已有产品时无需名称和单位，关闭重开向导后恢复默认值', async () => {
        await mount(ProductsPage, {
            'GET /route-blueprints': [{ id: 'cdu_125_full', name: '项目蓝图', step_count: 18 }],
        });
        await click('新产品一键向导');
        const modal = await dialog('新产品一键向导');
        await find(() => modal.querySelector('option[value="cdu_125_full"]'), '工艺蓝图');
        await select(modal, '初始工艺蓝图', 'cdu_125_full');
        await act(async () => modal.querySelector('input[type="checkbox"]').click());
        expect(modal.querySelector('[name="name"]')).toBeNull();
        expect(modal.querySelector('[name="unit_of_measure"]')).toBeNull();
        expect(modal.querySelector('[name="product_kind"]')).toBeNull();
        await act(async () => textButton('取消', modal).click());
        await click('新产品一键向导');
        const fresh = await dialog('新产品一键向导');
        expect(fresh.querySelector('[name="blueprint"]').value).toBe('');
        expect(fresh.querySelector('input[type="checkbox"]').checked).toBe(false);
        expect(fresh.querySelector('[name="name"]').required).toBe(true);
    });

    it('只有产品工程权限时，填已有编码可建版本，避免请求未授权的目录或打开路线编辑器', async () => {
        const quickStart = vi.fn(() => ({ product: { id: 7, code: 'EXISTING' }, revision: { revision_code: 'B' }, route_revision_id: 42 }));
        const router = await mount(ProductsPage, { 'POST /products/quick-start': quickStart }, ['tab:product_engineering']);
        await click('新产品一键向导');
        const modal = await dialog('新产品一键向导');
        await act(async () => modal.querySelector('input[type="checkbox"]').click());
        expect(modal.querySelector('[name="blueprint"]')).toBeNull();
        await submit(modal, { code: 'EXISTING', revision_code: 'B' });
        expect(JSON.parse(quickStart.mock.calls[0][0].body)).toEqual({
            code: 'EXISTING', revision_code: 'B', reuse_existing_product: true,
        });
        expect(container.textContent).toContain('已创建 EXISTING · B 和工艺路线草稿');
        expect(router.state.location.pathname).toBe('/mes/engineering/master');
        expect(fetch.mock.calls.map(([path]) => path)).toEqual(['/api/mes/v1/me', base + '/products/quick-start']);
    });

    it('creates a product, template, revision and blueprint route through quick-start and navigates to route designer', async () => {
        const quickStart = vi.fn(({ body }) => {
            expect(JSON.parse(body)).toEqual({
                code: 'CDU-300', name: '3.0MW CDU', revision_code: 'A0', unit_of_measure: 'pcs',
                reuse_existing_product: false, line_id: 1, blueprint: 'cdu_125_full',
            });
            return { product_id: 9, template_id: 31, route_revision_id: 42 };
        });
        await mount(ProductsPage, {
            [`GET ${bomPath}`]: [],
            'GET /route-blueprints': [{ id: 'cdu_125_full', name: '1.25MW 液冷 CDU 标准整机工艺', step_count: 18, summary: '含离线预装+主线合流+FQC' }],
            'POST /products/quick-start': quickStart,
        });
        await click('新产品一键向导');
        const modal = await dialog('新产品一键向导');
        await find(() => modal.querySelector('option[value="cdu_125_full"]'), 'blueprint option');
        await select(modal, '默认产线（可选）', '1');
        await select(modal, '初始工艺蓝图', 'cdu_125_full');
        await submit(modal, { code: 'CDU-300', name: '3.0MW CDU' });
        expect(quickStart).toHaveBeenCalledTimes(1);
        await heading('版本 B.1 工艺路线');
    });

    it('allows production configuration while guarding revision and snapshot permissions', async () => {
        await mount(ProductsPage, { [`GET ${bomPath}`]: [] }, ['tab:production']);
        expect((await button('新建产品')).disabled).toBe(false);
        expect((await button('删除产品')).disabled).toBe(false);
        expect((await button('物料主数据')).disabled).toBe(true);
        expect(container.querySelector('a[href="/mes/engineering/materials"]')).toBeNull();
        expect((await button('新建草稿版本')).title).toBe('需要产品工程配置权限');
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        expect((await button('新增 BOM 行', drawer)).disabled).toBe(true);
        await click('ERP / 试制路线 BOM 快照', drawer);
        expect(drawer.textContent).toContain('无权访问');
        expect(fetch.mock.calls.some(([url]) => url.endsWith('/bom/snapshots'))).toBe(false);
    });
});
