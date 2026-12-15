// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MaterialEditForm, MaterialTypesPanel, UnitAliasesPanel } from '../pages/engineering/MaterialMasterTabs.jsx';

const base = '/api/mes/v1/engineering';
const type = { id: 4, code: 'RAW', name: '原料', read_only: false };
const shared = { id: 5, code: 'METAL', name: '金属', read_only: true };
const alias = { id: 9, alias: 'Stück', unit: 'pcs' };
const material = {
    id: 7, code: 'PLATE', name: '薄板', description: '厚度 3 毫米', unit_of_measure: 'kg',
    material_type_id: 4, tracking_type: 'batch', default_scrap_percentage: '2.50', is_active: true,
};

let root;
let container;
let writes;
let queries;
let reply;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    if (!HTMLDialogElement.prototype.showModal) {
        HTMLDialogElement.prototype.showModal = function showModal() { this.open = true; };
        HTMLDialogElement.prototype.close = function close() { this.open = false; };
    }
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    writes = [];
    queries = [];
    reply = (body) => Response.json({ ok: true, data: body });
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const { pathname, searchParams } = new URL(url, 'http://mes.test');
        const method = options.method ?? 'GET';
        if (method === 'GET') {
            queries.push({ pathname, params: Object.fromEntries(searchParams) });
            const data = pathname === base + '/material-types' ? [type, shared] : [alias];
            return Response.json({
                ok: true, data, meta: { page: Number(searchParams.get('page')), total: 26, last_page: 2, known_units: ['pcs', '卷'] },
            });
        }
        const body = options.body ? JSON.parse(options.body) : null;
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

describe('物料主数据', () => {
    it('编辑物料时显示校验错误，重试保留输入并回传保存结果', async () => {
        const onSaved = vi.fn();
        const onCancel = vi.fn();
        await render(<MaterialEditForm material={material} materialTypes={[type, shared]} onSaved={onSaved} onCancel={onCancel} />);
        const form = container.querySelector('form');
        expect(form.elements.material_type_id.value).toBe('4');
        expect(form.elements.default_scrap_percentage.value).toBe('2.50');
        expect(form.textContent).toContain('按序列号');
        reply = () => invalid('code', '该物料编码已存在。');
        await submit(form, { code: 'TAKEN', name: '钢板', is_active: '0', tracking_type: 'serial', material_type_id: '5' });
        expect(container.querySelector('[role="alert"]').textContent).toContain('该物料编码已存在。');
        expect(onSaved).not.toHaveBeenCalled();
        reply = (body) => Response.json({ data: { id: 7, ...body } });
        await submit(form, { code: 'STEEL', default_scrap_percentage: '3.25' });
        const body = {
            code: 'STEEL', name: '钢板', description: material.description, unit_of_measure: 'kg', tracking_type: 'serial',
            material_type_id: 5, is_active: false, default_scrap_percentage: '3.25',
        };
        expect(writes.at(-1)).toEqual({ method: 'PUT', pathname: base + '/materials/7', body });
        expect(onSaved).toHaveBeenCalledWith({ id: 7, ...body });
        await click('取消');
        expect(onCancel).toHaveBeenCalledOnce();
    });

    it('不覆盖旧列表未返回的损耗率，分类列表加载前保留已有分类', async () => {
        await render(<MaterialEditForm material={{ ...material, default_scrap_percentage: undefined }} />);
        await submit(container.querySelector('form'), { name: '钢板' });
        expect(writes[0].body).not.toHaveProperty('default_scrap_percentage');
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
        expect(container.textContent).toContain('金属');
        expect(container.textContent).toContain('Stück');
        expect(container.textContent).not.toMatch(/新建|保存|编辑|删除/);
        await act(async () => container.querySelector('form').requestSubmit());
        expect(writes).toHaveLength(0);
    });
});
