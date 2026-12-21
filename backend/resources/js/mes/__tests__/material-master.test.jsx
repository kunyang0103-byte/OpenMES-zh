// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { trackingImpactSummary } from '../../Pages/admin/materials/fields.js';
import MaterialsPage from '../pages/engineering/MaterialsPage.jsx';
import MaterialsDrawer from '../pages/engineering/MaterialsDrawer.jsx';
import { MaterialEditForm, MaterialTypesPanel, UnitAliasesPanel } from '../pages/engineering/MaterialMasterTabs.jsx';

const base = '/api/mes/v1/engineering';

it('管理页容忍旧记录缺少影响项，同时显示非零可用库存数量', () => {
    expect(trackingImpactSummary(null)).toBe('无在库或在制影响');
    expect(trackingImpactSummary({ counts: { active_lots_qty: 0 } })).toBe('无在库或在制影响');
    expect(trackingImpactSummary({ counts: { active_lots_qty: 0.5 } })).toBe('可用库存数量 0.5');
    expect(trackingImpactSummary({ items: [{ label: '在库批次', count: 2 }], counts: { active_lots_qty: 3.125 } }))
        .toBe('在库批次 2，可用库存数量 3.125');
});

const type = { id: 4, code: 'RAW', name: '原料', read_only: false };
const shared = { id: 5, code: 'METAL', name: '金属', read_only: true };
const alias = { id: 9, alias: 'Stück', unit: 'pcs' };
const material = {
    id: 7, code: 'PLATE', name: '薄板', description: '厚度 3 毫米', unit_of_measure: 'kg',
    material_type_id: 4, tracking_type: 'batch', default_scrap_percentage: '2.50', default_intake_mode: 'quality', is_active: true,
};
const pump = { ...material, id: 8, code: 'PUMP', name: '循环泵', tracking_type: 'serial', unit_of_measure: '台' };
const tape = { ...material, id: 9, code: 'TAPE', name: '胶带', tracking_type: 'none', material_type_id: null, is_active: false };

let root;
let container;
let writes;
let queries;
let reply;
let preview;
let grants;
let materials;
let categories;
let lastPage;
let templates;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    if (!HTMLDialogElement.prototype.showModal) {
        HTMLDialogElement.prototype.showModal = function showModal() { this.open = true; };
        HTMLDialogElement.prototype.close = function close() { this.open = false; };
    }
    container = document.createElement('div');
    container.className = 'mes-shell';
    document.body.append(container);
    root = createRoot(container);
    writes = [];
    queries = [];
    grants = ['execution.engineer'];
    materials = [material, pump, tape];
    categories = [type, shared];
    templates = [{ id: 24, name: '控制箱工艺', product_type_id: 12, product_code: 'BOX', product_name: '控制箱', latest_released_revision: 'B2' }];
    lastPage = 1;
    reply = (body) => Response.json({ ok: true, data: body });
    preview = () => Response.json({ data: { changed: true, has_impact: false, affected_count: 2, items: [] } });
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const { pathname, searchParams } = new URL(url, 'http://mes.test');
        const method = options.method ?? 'GET';
        if (pathname === '/api/mes/v1/me') {
            return Response.json({ data: { user: { id: 1 }, tenant_id: 9, permissions: grants } });
        }
        if (method === 'GET') {
            queries.push({ pathname, params: Object.fromEntries(searchParams) });
            if (pathname.endsWith('/tracking-impact')) return preview(searchParams.get('to'));
            const page = Number(searchParams.get('page'));
            if (pathname === base + '/materials') {
                return Response.json({ ok: true, data: materials, meta: { page, total: materials.length, last_page: lastPage } });
            }
            if (pathname === base + '/materials/reference') return Response.json({ data: { process_templates: templates } });
            const data = pathname === base + '/material-types' ? categories : [alias];
            const all = searchParams.get('per_page') === '100';
            return Response.json({
                ok: true, data, meta: { page, total: all ? data.length : 26, last_page: all ? 1 : 2, known_units: ['pcs', '卷'] },
            });
        }
        const body = options.body ? JSON.parse(options.body) : null;
        if (pathname.endsWith('/batch-tracking-impact')) {
            queries.push({ method, pathname, body });
            return preview(body.tracking_type);
        }
        writes.push({ method, pathname, body });
        return reply(body);
    }));
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

function invalid(field, text) {
    return Response.json({ message: '校验失败', errors: { [field]: [text] } }, { status: 422 });
}

const render = (component) => act(async () => root.render(component));
const renderPage = () => render(<AuthProvider><MaterialsPage /></AuthProvider>);
const catalog = () => container.querySelector('table[aria-label="物料目录"]');
const catalogQueries = () => queries.filter(({ pathname }) => pathname === base + '/materials');
const button = (text) => [...container.querySelectorAll('button')].find((item) => item.textContent === text);
const dialog = () => container.querySelector('dialog[open]');

async function click(text) {
    const target = button(text);
    expect(target?.disabled).toBe(false);
    await act(async () => target.click());
}

async function submit(form, values) {
    for (const [key, value] of Object.entries(values)) form.elements[key].value = value;
    expect(form.checkValidity()).toBe(true);
    await act(async () => form.requestSubmit());
}

async function changeTracking(form, value) {
    await act(async () => {
        form.elements.tracking_type.value = value;
        form.elements.tracking_type.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

async function filter(name, value) {
    const field = container.querySelector(`[role="search"] [name="${name}"]`);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
        field.dispatchEvent(new Event(field.tagName === 'INPUT' ? 'input' : 'change', { bubbles: true }));
    });
}

async function check(label) {
    const field = catalog().querySelector(`input[aria-label="${label}"]`);
    expect(field.disabled).toBe(false);
    await act(async () => field.click());
}

describe('物料主数据页面', () => {
    it('默认显示目录、追溯方式和状态，切换分类及单位别名后重新读取分类', async () => {
        await renderPage();
        expect(container.querySelector('h1').textContent).toBe('物料主数据');
        expect([...container.querySelectorAll('[role="tab"]')].map((tab) => tab.textContent))
            .toEqual(['物料目录', '物料分类', '计量单位别名']);
        expect(button('物料目录').getAttribute('aria-selected')).toBe('true');
        expect([...catalog().querySelectorAll('th')].map((cell) => cell.textContent))
            .toEqual(['', '物料编码与名称', '物料分类', '计量单位', '追溯方式', '来料质检', '状态', '操作']);
        expect(catalog().textContent).toContain('必检（IQC）');
        expect(catalog().textContent).toContain('批次追溯');
        expect(catalog().querySelector('.mes-badge--teal').textContent).toBe('序列号 (SN)');
        expect(catalog().textContent).toContain('无需追溯');
        expect(catalog().textContent).toContain('未分类');
        expect(catalog().textContent).toContain('原料');
        expect(catalog().textContent).toContain('kg');
        await click('物料分类');
        expect(container.querySelector('table').textContent).toContain('共享分类，只读');
        categories = [{ ...type, name: '原材料' }];
        await click('计量单位别名');
        expect(container.querySelector('table').textContent).toContain('Stück→ pcs');
        await click('物料目录');
        expect(catalog().textContent).toContain('原材料');
        expect(container.querySelector('[name="material_type_id"]').textContent).toContain('RAW · 原材料');
    });

    it('按服务端页码和筛选条件查询，保留未分类及停用的零值，翻页与筛选清空勾选', async () => {
        lastPage = 2;
        await renderPage();
        expect(catalogQueries().map(({ params }) => params)).toEqual([{ page: '1' }]);
        await check('全选本页物料');
        expect(container.querySelector(':scope > .ws-batchbar').textContent).toContain('已选 3 种物料');
        await click('下一页');
        expect(catalogQueries().at(-1).params.page).toBe('2');
        expect(catalog().querySelector('input:checked')).toBeNull();
        await check('选择物料 PLATE');
        const beforeSearch = catalogQueries().length;
        await filter('q', '薄');
        await filter('q', '  薄板  ');
        expect(catalogQueries()).toHaveLength(beforeSearch);
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 350)); });
        expect(catalogQueries()).toHaveLength(beforeSearch + 1);
        expect(catalogQueries().at(-1).params).toEqual({ page: '1', q: '薄板' });
        expect(button('批量设为 SN 件')).toBeUndefined();
        await filter('tracking_type', 'batch');
        await filter('material_type_id', '0');
        await filter('is_active', '0');
        expect(catalogQueries().at(-1).params).toEqual({
            page: '1', q: '薄板', tracking_type: 'batch', material_type_id: '0', is_active: '0',
        });
        await filter('material_type_id', '4');
        await filter('is_active', '1');
        await click('下一页');
        expect(catalogQueries().at(-1).params).toEqual({
            page: '2', q: '薄板', tracking_type: 'batch', material_type_id: '4', is_active: '1',
        });
        await click('清空筛选');
        expect(catalogQueries().at(-1).params).toEqual({ page: '1' });
    });

    it('单行切换先预览，无影响可直接提交（原因选填），有影响还须勾选确认', async () => {
        reply = (body) => {
            materials = [{ ...materials[0], ...body }, ...materials.slice(1)];
            return Response.json({ data: materials[0] });
        };
        await renderPage();
        await click('设为 SN 件');
        expect(queries.at(-1)).toEqual({ pathname: base + '/materials/7/tracking-impact', params: { to: 'serial' } });
        expect(dialog().textContent).toContain('当前无在库或在制影响');
        const first = dialog().querySelector('form');
        expect(first.elements.confirm_impact).toBeUndefined();
        // The change reason became optional in 2798d37; only impact confirmation gates the form.
        expect(first.elements.tracking_reason.required).toBe(false);
        expect(first.checkValidity()).toBe(true);
        expect(writes).toHaveLength(0);
        await submit(first, { tracking_reason: '逐件管理' });
        expect(catalog().querySelector('tbody tr').textContent).toContain('序列号 (SN)');

        preview = () => Response.json({ data: { has_impact: true, counts: {
            serial_units_count: 3, serial_units_by_status: { shipped: 3 }, active_lots_qty: 2.125,
        } } });
        await click('改为批次');
        expect(queries.at(-1).params.to).toBe('batch');
        const second = dialog().querySelector('form');
        expect(second.textContent).toContain('已发货 3');
        expect(second.textContent).toContain('2.125');
        second.elements.tracking_reason.value = '按批管理';
        expect(second.checkValidity()).toBe(false);
        await act(async () => second.elements.confirm_impact.click());
        await submit(second, {});
        expect(catalog().querySelector('tbody tr').textContent).toContain('批次追溯');
        expect(writes).toEqual([
            { method: 'PATCH', pathname: base + '/materials/7', body: { tracking_type: 'serial', tracking_reason: '逐件管理', confirm_impact: false } },
            { method: 'PATCH', pathname: base + '/materials/7', body: { tracking_type: 'batch', tracking_reason: '按批管理', confirm_impact: true } },
        ]);
        expect(catalogQueries()).toHaveLength(3);
    });

    it.each([
        ['批量设为 SN 件', 'serial'], ['批量改为批次', 'batch'], ['批量设为无需追溯', 'none'],
    ])('%s 只提交已选行，成功后刷新并清空选择', async (label, tracking_type) => {
        grants = ['tab:materials'];
        reply = (body) => Response.json({ data: { updated_count: body.material_ids.length, tracking_type } });
        await renderPage();
        await check('选择物料 PLATE');
        expect(catalog().querySelector('thead input').indeterminate).toBe(true);
        await check('选择物料 TAPE');
        expect(container.textContent).toContain('已选 2 种物料');
        preview = () => Response.json({ data: {
            has_impact: true, affected_count: 1, totals: { active_lots_count: 3 },
            items: [{ material_id: 7, material_code: 'PLATE', material_name: '薄板', has_impact: true, counts: { active_lots_count: 3 } }],
        } });
        await click(label);
        expect(queries.at(-1)).toEqual({
            method: 'POST', pathname: base + '/materials/batch-tracking-impact', body: { material_ids: [7, 9], tracking_type },
        });
        expect(writes).toHaveLength(0);
        const form = dialog().querySelector('form');
        expect(form.textContent).toContain('本次将变更 1 种物料');
        expect(form.textContent).toContain('在库批次 3');
        expect(form.elements.reason.required).toBe(false);
        expect(form.elements.confirm_impact.required).toBe(true);
        await act(async () => form.elements.confirm_impact.click());
        await submit(form, { reason: '批量调整' });
        expect(writes).toEqual([{
            method: 'POST', pathname: base + '/materials/batch-tracking',
            body: { material_ids: [7, 9], tracking_type, reason: '批量调整', confirm_impact: true },
        }]);
        expect(catalogQueries()).toHaveLength(2);
        expect(catalog().querySelector('input:checked')).toBeNull();
        expect(button(label)).toBeUndefined();
        expect(container.querySelector('.mes-alert--ok').textContent).toContain('已将 2 种物料');
    });

    it('批量设置失败保留勾选并显示校验信息，允许取消选择', async () => {
        reply = () => invalid('material_ids', '部分物料不存在或不可用，请刷新后重新选择。');
        await renderPage();
        await check('全选本页物料');
        await check('选择物料 PUMP');
        await click('批量改为批次');
        await submit(dialog().querySelector('form'), { reason: '来料按批号管理' });
        expect(writes[0].body.material_ids).toEqual([7, 9]);
        expect(container.querySelector('[role="alert"]').textContent).toContain('部分物料不存在或不可用');
        expect(catalog().querySelectorAll('tbody input:checked')).toHaveLength(2);
        expect(catalogQueries()).toHaveLength(1);
        await click('取消');
        expect(button('取消选择')).toBeUndefined();
        await act(async () => container.querySelector('.ws-batchbar [aria-label="清除选择"]').click());
        expect(catalog().querySelector('input:checked')).toBeNull();
        expect(container.querySelector('[role="alert"]')).toBeNull();
        await click('刷新目录');
        expect(catalogQueries()).toHaveLength(2);
    });

    it('按默认来料质检筛选，编辑可设免检或清空后恢复按检验计划', async () => {
        await renderPage();
        for (const mode of ['default', 'ordinary', 'quality']) {
            await filter('default_intake_mode', mode);
            expect(catalogQueries().at(-1).params).toEqual({ page: '1', default_intake_mode: mode });
        }
        await click('清空筛选');
        expect(catalogQueries().at(-1).params).toEqual({ page: '1' });
        reply = (body) => {
            materials = [{ ...material, ...body }];
            return Response.json({ data: materials[0] });
        };
        await click('编辑');
        expect(dialog().querySelector('form').elements.default_intake_mode.value).toBe('quality');
        await submit(dialog().querySelector('form'), { default_intake_mode: 'ordinary' });
        expect(writes[0].body.default_intake_mode).toBe('ordinary');
        expect(catalog().textContent).toContain('免检');
        await click('编辑');
        await submit(dialog().querySelector('form'), { default_intake_mode: '' });
        expect(writes[1].body.default_intake_mode).toBeNull();
        expect(catalog().textContent).toContain('按检验计划');
    });

    it('自制半成品按需加载工艺模板，创建后回填模板，取消自制时清空关联', async () => {
        await renderPage();
        await click('新建物料');
        const form = dialog().querySelector('form');
        expect(form.elements.producing_process_template_id).toBeUndefined();
        expect(queries.some(({ pathname }) => pathname.endsWith('/materials/reference'))).toBe(false);
        await act(async () => form.elements.is_manufactured.click());
        expect(queries.at(-1).pathname).toBe(base + '/materials/reference');
        const template = form.elements.producing_process_template_id;
        expect(template.options[1].textContent).toBe('BOX · 控制箱 · 控制箱工艺 · 已发布 B2');
        await act(async () => {
            template.value = '24';
            template.dispatchEvent(new Event('change', { bubbles: true }));
        });
        reply = () => invalid('producing_process_template_id', '该产品已关联其他自制物料。');
        await submit(form, { code: 'BOX', name: '控制箱', tracking_type: 'serial' });
        expect(form.textContent).toContain('该产品已关联其他自制物料');
        expect(template.value).toBe('24');
        reply = (body) => {
            materials = [{ ...body, id: 10 }];
            return Response.json({ data: materials[0] });
        };
        await submit(form, {});
        expect(writes[1]).toMatchObject({
            method: 'POST', pathname: base + '/materials',
            body: { is_manufactured: true, producing_process_template_id: 24, tracking_type: 'serial' },
        });
        expect(catalog().textContent).toContain('自制半成品');
        await click('编辑');
        const editing = dialog().querySelector('form');
        expect(editing.elements.is_manufactured.checked).toBe(true);
        expect(editing.elements.producing_process_template_id.value).toBe('24');
        await act(async () => editing.elements.is_manufactured.click());
        expect(editing.elements.producing_process_template_id).toBeUndefined();
        await submit(editing, {});
        expect(writes[2]).toMatchObject({
            method: 'PATCH', pathname: base + '/materials/10',
            body: { is_manufactured: false, producing_process_template_id: null },
        });
        expect(catalog().textContent).not.toContain('自制半成品');
    });

    it('新建弹窗使用完整物料字段，校验失败后重试只发送创建请求', async () => {
        await renderPage();
        await click('新建物料');
        expect(dialog().querySelector('h2').textContent).toBe('新建物料');
        const form = dialog().querySelector('form');
        expect(form.elements.unit_of_measure.value).toBe('pcs');
        expect(form.elements.is_active.value).toBe('1');
        reply = () => invalid('code', '该物料编码已存在。');
        expect(form.getAttribute('aria-label')).toBe('新建物料');
        await submit(form, { code: 'PLATE', name: '螺母', material_type_id: '4', tracking_type: 'serial' });
        expect(dialog().textContent).toContain('该物料编码已存在。');
        expect(form.elements.name.value).toBe('螺母');
        reply = (body) => {
            const saved = { ...body, id: 10 };
            materials = [...materials, saved];
            return Response.json({ data: saved }, { status: 201 });
        };
        expect(writes[0].body.default_intake_mode).toBeNull();
        await submit(form, { code: 'NUT', default_scrap_percentage: '2.15', default_intake_mode: 'quality' });
        expect(writes.map(({ method, pathname }) => [method, pathname])).toEqual([
            ['POST', base + '/materials'], ['POST', base + '/materials'],
        ]);
        expect(writes[1].body).toEqual({
            code: 'NUT', name: '螺母', material_type_id: 4, tracking_type: 'serial', unit_of_measure: 'pcs',
            description: '', default_scrap_percentage: '2.15', default_intake_mode: 'quality', is_active: true,
        });
        expect(dialog()).toBeNull();
        expect(catalog().textContent).toContain('NUT');
    });

    it('编辑弹窗回填分类和损耗率，取消时清除错误，保存后刷新列表', async () => {
        await renderPage();
        await click('编辑');
        expect(dialog().querySelector('h2').textContent).toBe('编辑物料');
        const form = dialog().querySelector('form');
        expect(form.elements.material_type_id.value).toBe('4');
        expect(form.elements.default_scrap_percentage.value).toBe('2.50');
        reply = () => invalid('tracking_type', '物料追溯方式不可变更');
        await changeTracking(form, 'serial');
        await submit(form, { name: '试制薄板', tracking_reason: '试制逐件管理' });
        expect(dialog().textContent).toContain('物料追溯方式不可变更');
        expect(form.elements.name.value).toBe('试制薄板');
        await click('取消');
        expect(container.querySelector('[role="alert"]')).toBeNull();
        await click('编辑');
        reply = (body) => {
            materials = [{ ...material, ...body }, pump, tape];
            return Response.json({ data: materials[0] });
        };
        const reopened = dialog().querySelector('form');
        await changeTracking(reopened, 'serial');
        await submit(reopened, { name: '新薄板', is_active: '0', tracking_reason: '试制逐件管理' });
        expect(writes[1]).toMatchObject({
            method: 'PUT', pathname: base + '/materials/7', body: { name: '新薄板', is_active: false, tracking_type: 'serial', tracking_reason: '试制逐件管理', confirm_impact: false },
        });
        expect(dialog()).toBeNull();
        expect(catalog().querySelector('tbody tr').textContent).toContain('新薄板');
        expect(catalog().querySelector('tbody tr').textContent).toContain('停用');
    });

    it('预览失败时禁止提交，重试后如有新增影响则重新检查并保留原因', async () => {
        preview = () => Response.json({ message: '影响检查暂不可用' }, { status: 503 });
        await renderPage();
        await click('设为 SN 件');
        expect(dialog().textContent).toContain('影响检查暂不可用');
        expect(button('确认修改').disabled).toBe(true);
        expect(writes).toHaveLength(0);
        preview = () => Response.json({ data: { has_impact: false } });
        await click('重试');
        const form = dialog().querySelector('form');
        reply = () => invalid('confirm_impact', '该物料有在库或在制影响，请确认后再提交。');
        preview = () => Response.json({ data: { has_impact: true, counts: { active_lots_count: 1 } } });
        await submit(form, { tracking_reason: '调整来料方式' });
        expect(form.elements.tracking_reason.value).toBe('调整来料方式');
        expect(form.elements.confirm_impact.checked).toBe(false);
        expect(form.checkValidity()).toBe(false);
        expect(writes).toHaveLength(1);
    });

    it('启停物料并确认删除，删除冲突在弹窗内可见', async () => {
        await renderPage();
        reply = () => {
            materials = [{ ...material, is_active: !materials[0].is_active }, pump, tape];
            return Response.json({ data: materials[0] });
        };
        await click('停用');
        expect(writes[0]).toMatchObject({ method: 'POST', pathname: base + '/materials/7/toggle-active' });
        expect(catalog().querySelector('tbody tr:first-child .mes-badge--ok')).toBeNull();
        await click('启用');
        expect(catalog().querySelector('tbody tr:first-child .mes-badge--ok').textContent).toBe('启用');
        await click('删除');
        expect(writes).toHaveLength(2);
        reply = () => invalid('material', '该物料仍被 BOM 明细引用，无法删除，请改为停用。');
        await click('确认删除');
        expect(dialog().textContent).toContain('该物料仍被 BOM 明细引用');
        expect(writes[2]).toEqual({ method: 'DELETE', pathname: base + '/materials/7', body: null });
        reply = () => {
            materials = [pump, tape];
            return Response.json({ data: { id: material.id, deleted: true } });
        };
        await click('确认删除');
        expect(dialog()).toBeNull();
        expect(catalog().textContent).not.toContain(material.code);
    });

    it('质量人员可查询三个页签，不能勾选、批量修改或执行单行操作', async () => {
        grants = ['execution.quality'];
        await renderPage();
        expect(catalog().textContent).toContain('批次追溯');
        for (const name of ['物料目录', '物料分类', '计量单位别名']) {
            await click(name);
            expect(container.querySelector('[role="search"]')).toBeTruthy();
            expect(container.querySelector('input[type="checkbox"]')).toBeNull();
            expect([...container.querySelectorAll('tbody button')].every((entry) => entry.textContent === '变更记录')).toBe(true);
            expect(container.textContent).not.toMatch(/新建|编辑|删除|设为 SN 件|批量/);
        }
        expect(writes).toHaveLength(0);
    });
});

describe('物料主数据', () => {
    it('抽屉快速创建半成品后清空模板选择，不将关联带入下一条物料', async () => {
        reply = (body) => {
            materials = [{ id: 10 + writes.length, ...body }, ...materials];
            return Response.json({ data: materials[0] });
        };
        await render(<AuthProvider><MaterialsDrawer open onClose={vi.fn()} /></AuthProvider>);
        const create = () => container.querySelector('form[aria-label="快速创建物料"]');
        await act(async () => create().elements.is_manufactured.click());
        await submit(create(), { code: 'BOX', name: '控制箱', tracking_type: 'serial', producing_process_template_id: '24' });
        expect(writes[0].body).toMatchObject({ is_manufactured: true, producing_process_template_id: 24 });
        expect(container.querySelector('section[aria-label="物料目录"]').textContent).toContain('自制半成品');
        expect(create().elements.is_manufactured.checked).toBe(false);
        expect(create().elements.producing_process_template_id).toBeUndefined();
        await submit(create(), { code: 'RING', name: '垫圈' });
        expect(writes[1].body).not.toHaveProperty('producing_process_template_id');
    });

    it('候选模板列表缺失原模板时不静默清除关联', async () => {
        templates = [];
        await render(<MaterialEditForm material={{ ...pump, is_manufactured: true, producing_process_template_id: 24 }} />);
        const form = container.querySelector('form');
        expect(form.elements.producing_process_template_id.value).toBe('24');
        await submit(form, { name: '水泵组件' });
        expect(writes[0].body).toMatchObject({ is_manufactured: true, producing_process_template_id: 24 });
    });

    it('编辑物料时显示校验错误，重试保留输入并回传保存结果', async () => {
        const onSaved = vi.fn();
        const onCancel = vi.fn();
        await render(<MaterialEditForm material={material} materialTypes={[type, shared]} onSaved={onSaved} onCancel={onCancel} />);
        const form = container.querySelector('form');
        expect(form.elements.material_type_id.value).toBe('4');
        expect(form.elements.default_scrap_percentage.value).toBe('2.50');
        expect(form.textContent).toContain('序列号 (SN)');
        reply = () => invalid('code', '该物料编码已存在。');
        await changeTracking(form, 'serial');
        await submit(form, { code: 'TAKEN', name: '钢板', is_active: '0', tracking_reason: '按件记录', material_type_id: '5' });
        expect(container.querySelector('[role="alert"]').textContent).toContain('该物料编码已存在。');
        expect(onSaved).not.toHaveBeenCalled();
        reply = (body) => Response.json({ data: { id: 7, ...body } });
        await submit(form, { code: 'STEEL', default_scrap_percentage: '3.25' });
        const body = {
            code: 'STEEL', name: '钢板', description: material.description, unit_of_measure: 'kg', tracking_type: 'serial',
            material_type_id: 5, is_active: false, default_scrap_percentage: '3.25', default_intake_mode: 'quality',
            tracking_reason: '按件记录', confirm_impact: false,
        };
        expect(writes.at(-1)).toEqual({ method: 'PUT', pathname: base + '/materials/7', body });
        expect(onSaved).toHaveBeenCalledWith({ id: 7, ...body });
        await click('取消');
        expect(onCancel).toHaveBeenCalledOnce();
    });

    it('抽屉编辑仅在方式变化时检查影响，切回原值清空确认和原因', async () => {
        preview = () => Response.json({ data: { has_impact: true, counts: { pending_receipts_count: 1 } } });
        await render(<AuthProvider><MaterialsDrawer open onClose={vi.fn()} /></AuthProvider>);
        await click('编辑');
        const form = container.querySelector('form[aria-label="编辑物料"]');
        expect(form.elements.tracking_reason).toBeUndefined();
        await changeTracking(form, 'serial');
        expect(form.textContent).toContain('待上架收货记录');
        await act(async () => form.elements.confirm_impact.click());
        form.elements.tracking_reason.value = '临时原因';
        await changeTracking(form, 'batch');
        expect(form.elements.tracking_reason).toBeUndefined();
        expect(form.elements.confirm_impact).toBeUndefined();
        await changeTracking(form, 'none');
        expect(form.elements.tracking_reason.value).toBe('');
        expect(form.elements.confirm_impact.checked).toBe(false);
        await act(async () => form.elements.confirm_impact.click());
        await submit(form, { tracking_reason: '取消逐批记录' });
        expect(writes[0].body).toMatchObject({ tracking_type: 'none', tracking_reason: '取消逐批记录', confirm_impact: true });
        expect(queries.filter(({ pathname }) => pathname.endsWith('/tracking-impact')).map(({ params }) => params.to))
            .toEqual(['serial', 'none']);
    });

    it('不覆盖旧列表未返回的损耗率，分类列表加载前保留已有分类', async () => {
        await render(<MaterialEditForm material={{ ...material, default_scrap_percentage: undefined, default_intake_mode: undefined }} />);
        await submit(container.querySelector('form'), { name: '钢板' });
        expect(writes[0].body).not.toHaveProperty('default_scrap_percentage');
        expect(writes[0].body).not.toHaveProperty('default_intake_mode');
        expect(writes[0].body.material_type_id).toBe(4);
    });

    it('物料分类支持搜索、翻页、新建和编辑，共享分类只读，删除冲突可取消', async () => {
        await render(<MaterialTypesPanel />);
        expect(container.textContent).toContain('共享分类，只读');
        expect(container.querySelectorAll('tbody button')).toHaveLength(2);
        await submit(container.querySelector('[role="search"]'), { q: ' 原料 ' });
        await click('下一页');
        expect(queries.at(-1)).toEqual({ pathname: base + '/material-types', params: { page: '2', q: '原料' } });
        await click('新建物料分类');
        const body = { code: 'NEW', name: '新分类' };
        await submit(dialog().querySelector('form'), body);
        expect(writes[0]).toEqual({ method: 'POST', pathname: base + '/material-types', body });
        await click('编辑');
        expect(dialog().querySelector('[name="code"]').value).toBe('RAW');
        await submit(dialog().querySelector('form'), { name: '原材料' });
        expect(writes[1]).toEqual({ method: 'PUT', pathname: base + '/material-types/4', body: { code: 'RAW', name: '原材料' } });
        await click('删除');
        expect(writes).toHaveLength(2);
        reply = () => invalid('material_type_id', '该分类仍被物料引用。');
        await click('确认删除');
        expect(writes[2]).toEqual({ method: 'DELETE', pathname: base + '/material-types/4', body: null });
        expect(dialog().textContent).toContain('该分类仍被物料引用。');
        await click('取消');
        expect(dialog()).toBeNull();
    });

    it('单位别名支持标准单位建议、重复校验、编辑和确认删除', async () => {
        await render(<UnitAliasesPanel />);
        expect(container.textContent).toContain('Stück→ pcs');
        await submit(container.querySelector('[role="search"]'), { q: 'pcs' });
        expect(queries.at(-1).params.q).toBe('pcs');
        await click('新建单位别名');
        const form = dialog().querySelector('form');
        expect([...form.elements.unit.list.options].map((option) => option.value)).toEqual(['pcs', '卷']);
        reply = () => invalid('alias', '该单位别名已存在。');
        await submit(form, { alias: 'PCS', unit: 'pcs' });
        expect(dialog().textContent).toContain('该单位别名已存在。');
        reply = (data) => Response.json({ data });
        await submit(form, { alias: '箱装' });
        expect(writes[1]).toEqual({ method: 'POST', pathname: base + '/unit-aliases', body: { alias: '箱装', unit: 'pcs' } });
        await click('编辑');
        await submit(dialog().querySelector('form'), { unit: '卷' });
        expect(writes[2]).toEqual({ method: 'PUT', pathname: base + '/unit-aliases/9', body: { alias: 'Stück', unit: '卷' } });
        await click('删除');
        await click('取消');
        expect(writes).toHaveLength(3);
        await click('删除');
        await click('确认删除');
        expect(writes[3]).toEqual({ method: 'DELETE', pathname: base + '/unit-aliases/9', body: null });
        expect(container.textContent).toContain('已删除单位别名。');
    });

    it('只读模式禁用物料字段、保留查询并隐藏所有写入入口', async () => {
        await render(<>
            <MaterialEditForm material={material} canWrite={false} />
            <MaterialTypesPanel canWrite={false} />
            <UnitAliasesPanel canWrite={false} />
        </>);
        expect(container.querySelector('fieldset').disabled).toBe(true);
        expect(container.querySelectorAll('[role="search"]')).toHaveLength(2);
        for (const label of ['物料分类', '单位别名']) {
            const form = container.querySelector(`form[role="search"][aria-label="筛选${label}"]`);
            expect(form.querySelector('input[type="search"]').getAttribute('aria-label')).toBe(`搜索${label}`);
            expect(container.querySelectorAll(`[aria-label="搜索${label}"]`)).toHaveLength(1);
        }
        expect(container.textContent).toContain('金属');
        expect(container.textContent).toContain('Stück');
        expect(container.textContent).not.toMatch(/新建|保存|编辑|删除/);
        await act(async () => container.querySelector('form').requestSubmit());
        expect(writes).toHaveLength(0);
    });
});
