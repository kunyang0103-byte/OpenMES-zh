// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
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
        'GET /products/3/revisions': [],
        'GET /products/3/templates': [],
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
    await act(async () => root.render(
        <MemoryRouter basename="/mes" initialEntries={['/mes/engineering/master']}>
            <AuthProvider>
                <Routes>
                    <Route path="/engineering/master" element={<Page />} />
                    <Route path="/engineering/routes/42" element={<h1>版本 B.1 工艺路线</h1>} />
                </Routes>
            </AuthProvider>
        </MemoryRouter>,
    ));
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

async function submit(scope, fields) {
    const form = scope.querySelector('form');
    for (const [name, value] of Object.entries(fields)) form.elements[name].value = value;
    expect(form.checkValidity()).toBe(true);
    await act(async () => form.requestSubmit());
}

async function upload(scope, contents, filename) {
    const file = new File([contents], filename, { type: 'text/csv' });
    const field = scope.querySelector('input[type="file"]');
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
        const link = await bySelector('a[href="/mes/engineering/routes/42"]');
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
        await mount(ProductsPage, {
            [`GET ${bomPath}`]: [{ id: 1, material_id: 100, material, quantity_per_unit: '2.0000', scrap_percentage: 3, per: 'unit' }],
            [`GET ${bomPath}/snapshots`]: {
                execution_boms: [{ source: 'erp', revision_id: 42, revision_code: 'B.1', source_ref: 'ERP-92', rows: [{ id: 100, code: 'SCREW', qty: 4, step: 10 }] }],
                trial_route_boms: [{ source: 'trial', revision_id: 42, revision_code: 'B.1', version: 1, rows: [{ id: 100, code: 'SCREW', qty: 3, step: 10, supply_mode: 'factory_consumable' }] }],
            },
        });
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        const templateTab = await button('模板 BOM', drawer);
        expect(templateTab.getAttribute('aria-selected')).toBe('true');
        const details = await bySelector('table[aria-label="模板 BOM 明细"]');
        expect(details.textContent).toContain('2.0000');
        expect((await button('新增 BOM 行', drawer)).disabled).toBe(false);

        await click('ERP / 试制路线 BOM 快照', drawer);
        const snapshotTab = await button('ERP / 试制路线 BOM 快照', drawer);
        const panel = document.getElementById(snapshotTab.getAttribute('aria-controls'));
        expect(snapshotTab.getAttribute('aria-selected')).toBe('true');
        expect(document.getElementById(templateTab.getAttribute('aria-controls')).hidden).toBe(true);
        await heading('ERP BOM 快照');
        expect(panel.textContent).toContain('只读');
        expect(panel.textContent).toContain('ERP-92');
        expect(panel.querySelector('table[aria-label="ERP BOM 快照"]').textContent).toContain('核心件 · 逐台绑码');
        expect(panel.querySelector('table[aria-label="试制路线 BOM"]').textContent).toContain('SCREW');
        expect(panel.querySelector('table[aria-label="试制路线 BOM"]').textContent).toContain('一般件 · 发料免绑码');
        expect(textButton('新增 BOM 行', panel)).toBeUndefined();
    });

    it('keeps all three material tabs read-only for quality readers', async () => {
        await mount(ProductsPage, {
            'GET /material-types': [{ id: 8, code: 'FIX', name: '紧固件' }],
            'GET /unit-aliases': [{ id: 5, alias: '件', unit: 'pcs' }],
        }, ['execution.quality']);
        await click('物料主数据');
        const drawer = await dialog('物料主数据');
        expect(drawer.querySelector('li').textContent).toContain(material.code);
        expect(drawer.querySelector('form[aria-label="快速创建物料"]')).toBeNull();
        expect(drawer.querySelector('li button')).toBeNull();
        for (const [tab, name] of [['物料分类', '紧固件'], ['计量单位别名', 'pcs']]) {
            await click(tab, drawer);
            expect(drawer.querySelector('table').textContent).toContain(name);
            expect(drawer.querySelector('tbody button')).toBeNull();
            expect(drawer.querySelector('[role="search"]').textContent).not.toContain('新建');
        }
    });

    it.each([true, false])('quick-creates with a selected category or without one when lookup fails (%s)', async (available) => {
        const create = vi.fn(({ body }) => ({ id: 101, ...JSON.parse(body) }));
        await mount(ProductsPage, {
            'GET /material-types': () => available ? [{ id: 8, code: 'FIX', name: '紧固件' }]
                : Response.json({ message: '分类暂不可用' }, { status: 503 }),
            'POST /materials': create,
        });
        await click('物料主数据');
        const drawer = await dialog('物料主数据');
        if (!available) expect(drawer.textContent).toContain('分类暂不可用');
        await submit(drawer, { code: 'NUT', name: '螺母', ...(available && { material_type_id: '8' }) });
        expect(create).toHaveBeenCalledOnce();
        const body = JSON.parse(create.mock.calls[0][0].body);
        if (available) expect(body.material_type_id).toBe(8);
        else expect(body).not.toHaveProperty('material_type_id');
        expect(drawer.textContent).toContain('已创建 NUT');
    });

    it('edits a material and refreshes the category choices after switching drawer tabs', async () => {
        let row = { ...material, material_type_id: 8, default_scrap_percentage: 2.5 };
        let type = { id: 8, code: 'FIX', name: '紧固件' };
        await mount(ProductsPage, {
            'GET /materials': () => [row],
            'GET /material-types': () => [type],
            'GET /unit-aliases': [{ id: 5, alias: '件', unit: 'pcs' }],
            'PUT /materials/100': ({ body }) => {
                row = { ...row, ...JSON.parse(body) };
                return row;
            },
        });
        await click('物料主数据');
        const drawer = await dialog('物料主数据');
        expect(drawer.querySelector('li').textContent).toContain('紧固件');
        await click('编辑', drawer);
        const form = drawer.querySelector('form[aria-label="编辑物料"]');
        expect(form.elements.default_scrap_percentage.value).toBe('2.5');
        expect(form.elements.material_type_id.value).toBe('8');
        await submit(drawer.querySelector('li'), { name: '新螺钉' });
        expect(drawer.querySelector('li').textContent).toContain('新螺钉');
        await click('物料分类', drawer);
        expect(drawer.querySelector('table').textContent).toContain('紧固件');
        type = { ...type, name: '标准紧固件' };
        await click('计量单位别名', drawer);
        expect(drawer.querySelector('table').textContent).toContain('pcs');
        await click('物料目录', drawer);
        expect(drawer.querySelector('select[name="material_type_id"]').textContent).toContain('标准紧固件');
    });

    it('toggles a material and keeps a rejected deletion visible in the confirmation dialog', async () => {
        let row = material;
        const remove = vi.fn(() => Response.json({
            message: '删除失败', errors: { material: ['该物料仍被 BOM 明细引用，无法删除，请改为停用。'] },
        }, { status: 422 }));
        await mount(ProductsPage, {
            'GET /materials': () => [row],
            'POST /materials/100/toggle-active': () => {
                row = { ...row, is_active: !row.is_active };
                return row;
            },
            'DELETE /materials/100': remove,
        });
        await click('物料主数据');
        const drawer = await dialog('物料主数据');
        await click('停用', drawer);
        expect(textButton('启用', drawer)).toBeTruthy();
        await click('删除', drawer);
        expect(remove).not.toHaveBeenCalled();
        const confirmation = await dialog('删除物料');
        await click('确认删除', confirmation);
        expect(remove).toHaveBeenCalledOnce();
        expect(confirmation.textContent).toContain('该物料仍被 BOM 明细引用');
        await click('取消', confirmation);
        expect(drawer.querySelector('li').textContent).toContain(material.code);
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
        expect(details.querySelector('thead').textContent).toContain('供料与绑定');
        expect(details.querySelector('tbody td').colSpan).toBe(details.querySelectorAll('th').length);
        await click('新增 BOM 行', drawer);
        await select(drawer, '物料', pump.id);
        expect(drawer.querySelector('form').textContent).toContain('核心件 · 序列号 (SN)');
        await select(drawer, '物料', tape.id);
        expect(drawer.querySelector('form').textContent).toContain('一般件 · 无需追溯');
        await select(drawer, '物料', screw.id);
        expect(drawer.querySelector('form').textContent).toContain('一般件 · 批次');
        expect(drawer.querySelector('[name="supply_mode"]').value).toBe('');
        await select(drawer, '供料与绑定方式', 'factory_bind');
        await submit(drawer, { quantity_per_unit: '2' });
        expect(writes[0]).toMatchObject({ material_id: screw.id, supply_mode: 'factory_bind' });
        expect(details.textContent).toContain('核心件 · 逐台绑码');
        expect(details.textContent).toContain('手动');

        await click('编辑', details);
        expect(drawer.querySelector('[name="supply_mode"]').value).toBe('factory_bind');
        await select(drawer, '供料与绑定方式', 'supplier_provided');
        await submit(drawer, {});
        expect(writes[1].supply_mode).toBe('supplier_provided');
        expect(details.textContent).toContain('供应商随件 · 免发料');
        await click('编辑', details);
        await select(drawer, '供料与绑定方式', '');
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
        await select(drawer, '供料与绑定方式', 'factory_consumable');
        await select(drawer, '组件类型', 'product');
        expect(drawer.querySelector('[name="supply_mode"]')).toBeNull();
        await select(drawer, '子产品', subProduct.id);
        await submit(drawer, { quantity_per_unit: '1' });
        expect(JSON.parse(create.mock.calls[0][0].body)).toMatchObject({ product_type_id: subProduct.id, supply_mode: null });
    });

    it('按追溯方式标记物料，行内修改后刷新物料目录并保留快速创建表单', async () => {
        let items = [
            { ...material, tracking_type: 'batch', description: '按批入库' },
            { ...material, id: 101, code: 'PUMP', name: '循环泵', tracking_type: 'serial' },
            { ...material, id: 102, code: 'WASHER', name: '垫圈', tracking_type: 'none' },
        ];
        const patch = vi.fn(({ body }) => {
            items = [{ ...items[0], ...JSON.parse(body) }, ...items.slice(1)];
            return items[0];
        });
        await mount(ProductsPage, { 'GET /materials': () => items, 'PATCH /materials/100': patch });
        await click('物料主数据');
        const catalog = await dialog('物料主数据');
        const quickCreate = catalog.querySelector('form');
        expect(quickCreate.getAttribute('aria-label')).toBe('快速创建物料');
        expect(quickCreate.querySelector('option[value="serial"]').textContent).toBe('序列号（核心件，需逐件绑 SN）');
        const list = await bySelector('section[aria-label="物料目录"] ul');
        expect(list.querySelector('.mes-badge--teal').textContent).toBe('核心件 · 序列号 (SN)');
        expect(list.textContent).toContain('一般件 · 批次');
        expect(list.textContent).toContain('一般件 · 无需追溯');

        const row = list.querySelector('[aria-label="编辑物料 SCREW"]').closest('li');
        await click('编辑', row);
        expect(row.querySelector('select[name="tracking_type"]').value).toBe('batch');
        expect(row.querySelector('[name="description"]').value).toBe('按批入库');
        await select(row, '启用状态', '0');
        const changes = { name: '定位螺钉', unit_of_measure: '件', tracking_type: 'serial', description: '逐件绑码' };
        await submit(row, changes);
        expect(patch).toHaveBeenCalledTimes(1);
        expect(JSON.parse(patch.mock.calls[0][0].body)).toEqual({ ...changes, is_active: false });
        expect(catalog.querySelector('.mes-alert--ok').textContent).toBe('已更新 SCREW · 定位螺钉');
        expect(row.querySelector('form')).toBeNull();
        expect(row.textContent).toContain('定位螺钉');
        expect(row.textContent).toContain('核心件 · 序列号 (SN)');
        expect(row.textContent).toContain('停用');
        expect(catalog.querySelector('form')).toBe(quickCreate);
    });

    it('修改物料校验失败时保留行内输入，取消时清除错误', async () => {
        await mount(ProductsPage, {
            'PATCH /materials/100': () => Response.json({ message: '物料追溯方式不可变更' }, { status: 422 }),
        });
        await click('物料主数据');
        const row = await bySelector('section[aria-label="物料目录"] li');
        await click('编辑', row);
        await submit(row, { name: '试制螺钉', tracking_type: 'serial' });
        expect(row.querySelector('[role="alert"]').textContent).toContain('物料追溯方式不可变更');
        expect(row.querySelector('[name="name"]').value).toBe('试制螺钉');
        await click('取消', row);
        expect(row.querySelector('form')).toBeNull();
        expect((await dialog('物料主数据')).textContent).not.toContain('物料追溯方式不可变更');
    });

    it('仅有质量读取权限时可查看追溯方式，不能创建或编辑物料', async () => {
        await mount(ProductsPage, { 'GET /materials': [{ ...material, tracking_type: 'batch' }] }, ['execution.quality']);
        await click('物料主数据');
        const row = await bySelector('section[aria-label="物料目录"] li');
        expect(row.textContent).toContain('一般件 · 批次');
        expect(textButton('编辑', row)).toBeUndefined();
        expect((await dialog('物料主数据')).querySelector('form')).toBeNull();
    });

    it('uses a quick-created material in an inline template BOM row and preserves it when editing quantities', async () => {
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
        await mount(ProductsPage, {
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
        await click('物料主数据');
        const catalog = await dialog('物料主数据');
        await submit(catalog, { code: washer.code, name: washer.name });
        expect(catalog.textContent).toContain('已创建 WASHER');
        await act(async () => catalog.querySelector('button[aria-label="关闭"]').click());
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

        await click('工位能力字典（Capabilities）');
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
        expect((await button('新建草稿版本')).title).toBe('需要产品工程配置权限');
        await click('管理 BOM');
        const drawer = await dialog('管理 BOM · 装配工艺模板 · V1');
        expect((await button('新增 BOM 行', drawer)).disabled).toBe(true);
        await click('ERP / 试制路线 BOM 快照', drawer);
        expect(drawer.textContent).toContain('无权访问');
        expect(fetch.mock.calls.some(([url]) => url.endsWith('/bom/snapshots'))).toBe(false);
    });
});
