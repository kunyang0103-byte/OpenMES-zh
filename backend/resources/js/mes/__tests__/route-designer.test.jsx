// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { URL as NodeURL } from 'node:url';
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ExcelImportModal from '../pages/engineering/ExcelImportModal.jsx';
import InspectionSheetBuilder from '../pages/engineering/InspectionSheetBuilder.jsx';
import RouteSopMediaSection from '../pages/engineering/RouteSopMediaSection.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';
import { connectionProblem, normalizeDesign, renameStepReferences, routeErrors, sanitizeDesignForSave } from '../pages/engineering/routeGraphHelper.js';
import { AuthProvider } from '../lib/auth.jsx';

const url = '/api/mes/v1/engineering/routes/34';
const operationTemplatesUrl = '/api/mes/v1/engineering/operation-templates';
const initialToken = '01JZ0000000000000000000001';
const newerToken = '01JZ0000000000000000000002';
const latestToken = '01JZ0000000000000000000003';
const design = { title: '首版工艺路线', source: 'trial', steps: [{ id: 'step_a', name: '安装', number: 1 }], bom: [], fqc: [] };
let container;
let root;
let restoreDialog;

const ok = (data) => Response.json({ ok: true, data });
const session = { user: { id: 2 }, permissions: ['execution.engineer'], tenant_id: 12 };
const draftView = {
    revision: { id: 34, revision_code: 'R02' }, product: { code: 'P01', name: '补水单元' },
    draft: { token: initialToken, design }, draft_token: initialToken, selected_version: 0,
    versions: [], design, inspection: { valid: false, errors: { design: ['请设置 BOM。'] } },
};

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('ResizeObserver', class {
        observe() {}
        unobserve() {}
        disconnect() {}
    });
    const prototype = HTMLDialogElement.prototype;
    const open = prototype.showModal;
    const close = prototype.close;
    prototype.showModal = function () { this.setAttribute('open', ''); };
    prototype.close = function () { this.removeAttribute('open'); };
    restoreDialog = () => {
        prototype.showModal = open;
        prototype.close = close;
    };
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

async function mountEditor(fetchDraft, readDraft = () => draftView, mutate, permissions = session.permissions) {
    const fetcher = vi.fn(async (path, options) => {
        if (path === '/api/mes/v1/me') return ok({ ...session, permissions });
        if (path === url && !options.method) return ok(await readDraft());
        if (path === '/api/mes/v1/engineering/route-blueprints') return ok([{ id: 'cdu_125_full', name: '整机蓝图', step_count: 3 }]);
        if (path === url + '/draft' && options.method === 'PUT') return fetchDraft(JSON.parse(options.body));
        if ([url + '/publish', url + '/approve', url + '/apply-blueprint'].includes(path) && options.method === 'POST') return mutate(path);
        if (path === operationTemplatesUrl && options.method === 'POST') return mutate(path, JSON.parse(options.body));
        if (path.startsWith(operationTemplatesUrl + '/') && options.method === 'DELETE') return mutate(path);
        throw new Error('Unexpected request ' + path);
    });
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(
        <MemoryRouter initialEntries={['/engineering/routes/34']}>
            <AuthProvider><Routes><Route path="/engineering/routes/:revisionId?" element={<RouteDesignerPage />} /></Routes></AuthProvider>
        </MemoryRouter>,
    ));
    return fetcher;
}

function field(label) {
    const element = [...container.querySelectorAll('label')].find((entry) => entry.textContent === label);
    if (!element?.control) throw new Error('Missing field ' + label);
    return element.control;
}

function button(text) {
    const match = [...container.querySelectorAll('button')].find((entry) => entry.textContent.trim().includes(text));
    if (!match) throw new Error('Missing button ' + text);
    return match;
}

async function enter(input, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

function receipt(body, token) {
    return ok({
        draft: { token, design: body.design },
        save: { request_id: body.request_id, previous_token: body.token, token },
        inspection: { valid: true, requires_quality: false, may_publish: true },
    });
}

it('adds and edits consecutive blank steps in the real React Flow canvas', async () => {
    const errors = vi.spyOn(console, 'error').mockImplementation(() => {});
    try {
        const blank = { ...design, steps: [] };
        const actions = [
            { id: 11, code: 'HYD-INSP-01', name: '补水单元安装', version: 1, kind: 'inspection_sheet', parameters: { items: [] } },
            { id: 12, code: 'BIND-SN', name: '贴最终 SN', version: 1, kind: 'bind_final_sn' },
        ];
        const fetcher = await mountEditor((body) => receipt(body, newerToken), () => ({
            ...draftView, draft: { token: initialToken, design: blank }, design: blank, actions,
        }));
        const add = async () => act(async () => button('新增空白工序').click());
        async function attach(id) {
            const select = field('标准动作版本');
            await act(async () => {
                select.value = String(id);
                select.dispatchEvent(new Event('change', { bubbles: true }));
            });
            await act(async () => button('添加动作').click());
        }

        await add();
        await enter(field('工序名称'), '预装');
        await attach(11);
        await add();
        await add();
        expect([...container.querySelectorAll('.rd-node h3')].map((node) => node.textContent)).toEqual(['预装', '新工序', '新工序']);
        await add();
        for (let frame = 0; field('工序编号').value !== '4' && frame < 30; frame++) {
            await act(async () => { await new Promise(requestAnimationFrame); });
        }
        expect(field('工序编号').value).toBe('4');
        await enter(field('工序名称'), '最终贴码');
        await attach(12);
        await act(async () => button('保存草稿').click());
        const [, request] = fetcher.mock.calls.find(([path, options]) => path === url + '/draft' && options.method === 'PUT');
        expect(JSON.parse(request.body).design.steps).toMatchObject([
            { number: 1, name: '预装', actions: [{ action_version_id: 11 }] },
            { number: 2, actions: [] }, { number: 3, actions: [] },
            { number: 4, name: '最终贴码', actions: [{ action_version_id: 12 }] },
        ]);
        expect(errors).not.toHaveBeenCalled();
    } finally {
        errors.mockRestore();
    }
});

it.each([
    ['publish', '发布新版本', '确认发布', 'SIGN_OFF_REQUIRED', 422, '此版本须由独立质量人员确认后，再由工艺人员发布。'],
    ['approve', '质量签核', '确认签核', 'INDEPENDENT_REVIEW_REQUIRED', 403, '需要独立质量人员签核。草稿的最后编辑人无法给自己的修改签核。'],
])('shows a Chinese error for the structured %s error code', async (command, action, confirm, code, status, message) => {
    await mountEditor(undefined, () => ({ ...draftView, inspection: { valid: true, may_publish: true, may_approve: true } }),
        (path) => {
            expect(path).toBe(url + '/' + command);
            return Response.json({ ok: false, code, message: 'A different server message.' }, { status });
        }, ['execution.engineer', 'execution.quality']);
    await act(async () => button(action).click());
    await act(async () => button(confirm).click());
    expect(container.querySelector('[role="alert"]').textContent).toContain(message);
    expect(container.textContent).not.toContain('A different server message.');
});

it('refreshes quality approval on focus or by button while the draft is clean', async () => {
    let reviewed = false;
    const fetcher = await mountEditor(undefined, () => ({
        ...draftView, inspection: { ...draftView.inspection, may_publish: reviewed },
    }));
    const reads = () => fetcher.mock.calls.filter(([path]) => path === url).length;
    expect(button('发布新版本').disabled).toBe(true);

    reviewed = true;
    await act(async () => window.dispatchEvent(new Event('focus')));
    expect(button('发布新版本').disabled).toBe(false);
    expect(reads()).toBe(2);

    reviewed = false;
    await act(async () => button('刷新状态').click());
    expect(button('发布新版本').disabled).toBe(true);
    expect(reads()).toBe(3);

    await enter(field('路线名称'), '未保存的工艺路线');
    expect(button('刷新状态').disabled).toBe(true);
    await act(async () => window.dispatchEvent(new Event('focus')));
    expect(reads()).toBe(3);
    expect(field('路线名称').value).toBe('未保存的工艺路线');
});

it('keeps all four route configuration tabs usable below the operation templates without collapsing', async () => {
    await mountEditor();
    const palette = container.querySelector('.rd-palette');
    const templates = palette.querySelector('details.rd-box');
    const tablist = palette.querySelector('.mes-tabs[role="tablist"][aria-label="路线配置"]');
    expect(templates.querySelector('summary').textContent).toBe('工序模板');
    expect(templates.nextElementSibling).toBe(tablist);

    const panels = {
        '基础信息': '路线名称',
        'BOM 分配': '试制 BOM 分配',
        'FQC 终检清单': '添加终检项目',
        '产品选配项': '添加选配项',
    };
    const tabs = [...tablist.querySelectorAll(':scope > button[role="tab"]')];
    expect(tabs.map((tab) => tab.textContent)).toEqual(Object.keys(panels));
    // Return to the initially selected tab last so every click changes the panel.
    for (const tab of [...tabs.slice(1), tabs[0]]) {
        await act(async () => tab.click());
        const panel = palette.querySelector('[role="tabpanel"]:not([hidden])');
        expect(tab.getAttribute('aria-selected')).toBe('true');
        expect(panel.id).toBe(tab.getAttribute('aria-controls'));
        expect(panel.textContent).toContain(panels[tab.textContent]);
    }

    const rules = [...container.querySelector('style').sheet.cssRules];
    const styleFor = (selector) => rules.find((rule) => rule.selectorText === selector).style;
    expect(styleFor('.rd-fields').getPropertyValue('grid-template-columns')).toBe('minmax(0, 1fr)');
    expect(styleFor('.rd-panel-body').getPropertyValue('grid-auto-rows')).toBe('max-content');
    expect(styleFor('.rd-template-list').getPropertyValue('grid-auto-rows')).toBe('max-content');
    expect(styleFor('.rd-palette .mes-tabs').getPropertyValue('flex-wrap')).toBe('nowrap');
    expect(styleFor('.rd-palette .mes-tabs').getPropertyValue('overflow-x')).toBe('auto');
    expect(styleFor('.rd-palette .mes-tabs > button').getPropertyValue('white-space')).toBe('nowrap');

    const css = readFileSync(new NodeURL('../mes.css', import.meta.url), 'utf8');
    const sharedTabs = css.match(/^\s*\.mes-tabs\s*\{[^}]*\}/m)?.[0];
    expect(sharedTabs).toContain('flex-shrink: 0;');
    expect(sharedTabs).toContain('min-height: calc(var(--mes-touch) + .5rem);');
});

describe('路线草稿和工序模板保存校验', () => {
    const step = { id: 'step_b', number: 20, name: '过程检验', responsible: '质检员', station_id: 5 };
    const inspection = { id: 'inspect', action_version_id: 4 };
    const numeric = { id: 'length', label: '长度', type: 'numeric', required: true };
    const failure = (errors) => Response.json({
        ok: false, code: 'VALIDATION_FAILED', message: '提交数据有误。', errors,
    }, { status: 422 });
    const topAlert = () => container.querySelector('.rd-editor > .mes-alert--danger[role="alert"]');

    function view(items, changes = {}, fqc = []) {
        const actions = [{ ...inspection, parameters: { items } }];
        const current = { ...design, steps: [design.steps[0], { ...step, ...changes, actions }], fqc };
        return {
            ...draftView, design: current, draft: { ...draftView.draft, design: current }, inspection: { valid: true },
            actions: [{ id: 4, kind: 'inspection_sheet', name: '过程检验表', version: 1 }],
        };
    }

    it('保存草稿和工序模板时完整保留半成品工具、辅料及枚举项，终检清单只随草稿提交', async () => {
        const item = { id: 'finish', label: '表面', type: 'enum', required: true };
        const routeFields = {
            sop_media_ids: [42],
            failure_routing: { mode: 'route_back', target_step_id: 'step_a' },
            quality_disposition: { mode: 'rework_retest', target_step_id: 'step_a' },
        };
        const enumItem = { ...item, options: [' 光滑 ', '  ', '粗糙'], ok_values: [] };
        const tools = [{ name: ' 卡尺 ', model: ' A1 ', quantity: 2 }, { name: '  ' }];
        const consumables = [{ name: ' 擦拭布 ', code: ' C1 ', qty_note: ' 按需 ' }, { name: '' }];
        const fqc = [' 外观 ', '  ', '包装'];
        const local = view([enumItem], {
            ...routeFields,
            tools,
            consumables,
        }, fqc);
        const save = vi.fn((body) => receipt(body, newerToken));
        const create = vi.fn((path, body) => ok({ id: 101, ...body }));
        await mountEditor(save, () => local, create);
        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await enter(field('工序名称'), ' 过程检验 ');
        await act(async () => button('保存草稿').click());
        const templateStep = {
            ...step, name: ' 过程检验 ', tools,
            consumables,
            actions: [{ ...inspection, parameters: { items: [enumItem] } }],
        };
        expect(save.mock.calls[0][0].design.fqc).toEqual(fqc);
        expect(save.mock.calls[0][0].design.steps[1]).toEqual({ ...templateStep, ...routeFields });
        await act(async () => button('保存为工序模板').click());
        expect(create).toHaveBeenCalledExactlyOnceWith(operationTemplatesUrl, { name: '过程检验', step: templateStep });
        expect(field('工具名称').value).toBe(' 卡尺 ');
        expect(field('选项 2').value).toBe('  ');
    });

    it('保存未填完枚举项的草稿返回 200 时提示已保存，并自动展开错误清单可定位工序', async () => {
        const enumError = '请选择有效的枚举合格值。';
        const incompleteItem = { id: 'finish', label: '表面', type: 'enum', options: ['光滑'], ok_values: [], required: true };
        const save = vi.fn(async (body) => ok({
            save: { request_id: body.request_id, previous_token: body.token, token: newerToken },
            draft: { token: newerToken, design: body.design },
            inspection: {
                valid: false,
                errors: { 'steps.1.actions.0.parameters.items.0.ok_values': [enumError] },
            },
        }));
        await mountEditor(save, () => view([incompleteItem]));
        await enter(field('路线名称'), '暂存含未勾选合格值的草稿');
        const review = () => container.querySelector('details.rd-review');
        expect(review().open).toBe(false);
        await act(async () => button('保存草稿').click());
        expect(container.querySelector('.rd-editor > .mes-alert--ok').textContent).toBe('草稿已保存。');
        expect(container.textContent).not.toContain('未保存修改');
        expect(review().open).toBe(true);
        expect(review().textContent).toContain('工序 20「过程检验」：' + enumError);
        await act(async () => review().querySelector('button').click());
        expect(container.querySelector('.rd-node--selected h3').textContent).toBe('过程检验');
    });

    it('工艺人员重试保存遇到相同的 422 时重新展开错误清单，点击后定位对应工序', async () => {
        const reason = '数值型检验项的下限、上限、标称值与公差须填写纯数字（单位请填在“单位”栏）。';
        const duplicate = 'FQC 终检清单存在重复项目，请删除重复项。';
        const save = vi.fn(() => failure({
            'design.steps.1.actions.0.parameters.items.0.min': [reason], 'design.fqc.1': [duplicate],
        }));
        await mountEditor(save, () => view([{ ...numeric, min: '20 mm' }], {}, [' 外观 ', '', '外观']));
        await enter(field('路线名称'), '检验路线');
        const review = () => container.querySelector('details.rd-review');
        expect(review().open).toBe(false);
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.fqc).toEqual([' 外观 ', '', '外观']);
        expect(topAlert().textContent).toBe(`工序 20「过程检验」：${reason}（共 2 项校验未通过，详见下方错误清单）`);
        expect(review().open).toBe(true);
        expect(review().textContent).toContain('FQC 终检第 2 项：' + duplicate);
        await act(async () => review().querySelector('summary').click());
        expect(review().open).toBe(false);
        await act(async () => button('保存草稿').click());
        expect(save).toHaveBeenCalledTimes(2);
        expect(review().open).toBe(true);
        await act(async () => review().querySelector('button').click());
        expect(field('工序名称').value).toBe('过程检验');
        expect(field('下限').value).toBe('20 mm');
        expect(container.querySelector('.rd-node--selected h3').textContent).toBe('过程检验');
    });

    it('工序模板的 step 字段返回 422 时在顶部和当前工序属性中显示具体原因', async () => {
        const reason = '请填写检验项名称，或删除空的检验项。';
        const create = vi.fn(() => failure({ 'step.actions.0.parameters.items.0.label': [reason] }));
        await mountEditor(undefined, () => view([numeric]), create);
        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await enter(field('检验项名称'), '');
        await act(async () => button('保存为工序模板').click());
        expect(create).toHaveBeenCalledTimes(1);
        expect(topAlert().textContent).toBe('工序 20「过程检验」：' + reason);
        expect(container.querySelector('.rd-inspector [role="alert"]').textContent).toBe(reason);
        expect(container.querySelector('details.rd-review').open).toBe(true);
    });
});

describe('operation template deletion', () => {
    const readDraft = () => ({
        ...draftView,
        operation_templates: [
            { id: 101, name: '作业前准备', step: design.steps[0] },
            { id: 102, name: '作业前准备', step: design.steps[0] },
        ],
    });
    const templateNames = () => [...container.querySelectorAll('.rd-template-list .rd-template-insert')]
        .map((entry) => entry.textContent);
    const firstDelete = () => container.querySelector('.rd-template-list [aria-label="删除工序模板 作业前准备"]');

    it('cancels without deleting and preserves unsaved changes after confirming', async () => {
        const fetcher = await mountEditor(undefined, readDraft, () => ok({ id: 101, deleted: true }));
        const deleteRequests = () => fetcher.mock.calls.filter(([, options]) => options.method === 'DELETE');

        await act(async () => firstDelete().click());
        expect(container.querySelector('dialog[open]').textContent).toContain('删除工序模板？');
        await act(async () => button('取消').click());
        expect(deleteRequests()).toHaveLength(0);
        expect(templateNames()).toEqual(['作业前准备', '作业前准备']);

        await enter(field('路线名称'), '尚未保存的工艺路线');
        expect(container.textContent).toContain('未保存修改');
        await act(async () => firstDelete().click());
        await act(async () => button('删除模板').click());

        expect(deleteRequests()).toEqual([[operationTemplatesUrl + '/101', expect.objectContaining({ method: 'DELETE' })]]);
        expect(templateNames()).toEqual(['作业前准备']);
        expect(container.textContent).toContain('已删除工序模板「作业前准备」。');
        expect(field('路线名称').value).toBe('尚未保存的工艺路线');
        expect(container.textContent).toContain('未保存修改');
        expect(fetcher.mock.calls.filter(([path, options]) => path === url && !options.method)).toHaveLength(1);
    });

    it.each([
        [403, 'FORBIDDEN', ['作业前准备', '作业前准备'], '您没有执行此工艺路线操作的权限。'],
        [404, 'NOT_FOUND', ['作业前准备'], '工序模板「作业前准备」不存在或已被删除。'],
    ])('updates the list and shows an alert after a %i response', async (status, code, remaining, message) => {
        await mountEditor(undefined, readDraft, () => Response.json({ ok: false, code }, { status }));

        await act(async () => firstDelete().click());
        await act(async () => button('删除模板').click());

        expect(templateNames()).toEqual(remaining);
        expect(container.querySelector('[role="alert"]').textContent).toContain(message);
    });
});

describe('BOM 供料与绑定方式', () => {
    const materials = [
        { id: 11, code: 'PUMP', name: '循环泵', tracking_type: 'serial' },
        { id: 12, code: 'SEAL', name: '密封圈', tracking_type: 'batch' },
        { id: 13, code: 'TAPE', name: '胶带', tracking_type: 'none' },
        { id: 14, code: 'LEGACY', name: '旧物料' },
    ];

    async function mountBom(bom, erpRows, templateBom) {
        const current = { ...design, source: erpRows ? 'erp' : 'trial', bom };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({
            ...draftView, design: current, draft: { ...draftView.draft, design: current }, materials, erp_rows: erpRows, template_bom: templateBom,
        }));
        await act(async () => button('BOM 分配').click());
        return save;
    }

    async function select(label, value) {
        const input = field(label);
        await act(async () => {
            input.value = String(value);
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }

    it('试制选料时自动设置方式，缺失追溯属性和供应商随件保留原设置', async () => {
        await mountBom([]);
        expect(container.textContent).not.toContain('按物料属性一键归类');
        await act(async () => button('添加试制物料').click());
        expect(field('物料').textContent).toContain('PUMP · 循环泵（序列号 (SN)）');
        await select('物料', 12);
        expect(field('供料与绑定方式').value).toBe('factory_consumable');
        expect(container.textContent).toContain('批次追溯');
        await select('物料', 14);
        expect(field('供料与绑定方式').value).toBe('factory_consumable');
        await select('物料', 11);
        expect(field('供料与绑定方式').value).toBe('factory_bind');
        expect(container.querySelector('.rd-palette .mes-badge--teal').textContent).toBe('序列号 (SN)');
        await select('物料', 13);
        expect(field('供料与绑定方式').value).toBe('factory_consumable');
        expect(container.textContent).toContain('无需追溯');
        await select('供料与绑定方式', 'supplier_provided');
        await enter(field('供应商随件用量'), '3.5');
        await select('物料', 11);
        expect(field('供料与绑定方式').value).toBe('supplier_provided');
        expect(field('供应商随件用量').value).toBe('3.5');
        expect(container.textContent).toContain('该物料为序列号核心件，当前未要求工位逐件绑 SN。');
    });

    it('试制一键归类保留工序、版本和随件数量，保存时写入明确的绑码方式', async () => {
        const supplier = { id: 13, qty: '0', supplier_qty: '4', step_id: 'step_a', supply_mode: 'supplier_provided' };
        const legacy = { id: 14, qty: '1', step_id: 'step_a', supply_mode: 'factory_consumable' };
        const save = await mountBom([
            { id: 11, qty: '1', revision: 'A', step_id: 'step_a', supply_mode: 'factory_consumable', supplier_qty: '3' },
            { id: 12, qty: '2', step_id: 'step_a', supply_mode: 'factory_bind' }, supplier, legacy,
        ]);
        expect(container.textContent).toContain('该物料为一般件，如无需工位扫码绑码');
        expect(container.textContent).toContain('该物料为序列号核心件，当前未要求工位逐件绑 SN。');
        await act(async () => button('按物料属性一键归类').click());
        expect(container.textContent).not.toContain('提示：该物料');
        expect(container.textContent).toContain('逐台绑码 1 项 · 仅发料免绑码 2 项 · 供应商随件 1 项');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { id: 11, qty: '1', revision: 'A', step_id: 'step_a', supply_mode: 'factory_bind' },
            { id: 12, qty: '2', step_id: 'step_a', supply_mode: 'factory_consumable' }, supplier, legacy,
        ]);
    });

    it('ERP 按行键归类，优先采用快照属性并回退到主数据，缺少的分配行自动补齐', async () => {
        const supplier = { key: 'kit', step_id: 'step_a', supply_mode: 'supplier_provided' };
        const save = await mountBom([
            supplier, { key: 'pump', step_id: 'step_a', supply_mode: 'factory_consumable' },
        ], [
            { key: 'pump', id: 14, code: 'PUMP', name: '循环泵', qty: 1, tracking_type: 'serial' },
            { key: 'seal', id: '12', code: 'SEAL', qty: 2 },
            { key: 'tape', id: 11, code: 'TAPE', qty: 3, tracking_type: 'none' },
            { key: 'kit', id: 13, code: 'KIT', qty: 1 },
        ]);
        expect(container.textContent).toContain('PUMP · 循环泵 · 1');
        expect(container.textContent).toContain('序列号 (SN)');
        expect(container.textContent).toContain('批次追溯');
        expect(container.textContent).toContain('无需追溯');
        expect(container.textContent).toContain('逐台绑码 0 项 · 仅发料免绑码 3 项 · 供应商随件 1 项');
        expect(container.textContent).not.toContain('该物料为一般件，如无需工位扫码绑码');
        expect(container.textContent).toContain('该物料为序列号核心件，当前未要求工位逐件绑 SN。');
        await act(async () => button('按物料属性一键归类').click());
        expect(container.textContent).toContain('逐台绑码 1 项 · 仅发料免绑码 2 项 · 供应商随件 1 项');
        expect(container.textContent).not.toContain('提示：该物料');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { key: 'pump', step_id: 'step_a', supply_mode: 'factory_bind' },
            { key: 'seal', step_id: null, supply_mode: 'factory_consumable' },
            { key: 'tape', step_id: null, supply_mode: 'factory_consumable' }, supplier,
        ]);
    });

    const presetRows = [
        { key: 'pump', ...materials[0], qty: 1, template_supply_mode: 'supplier_provided' },
        { key: 'seal', ...materials[1], qty: 2, template_supply_mode: 'factory_bind' },
        { key: 'tape', ...materials[2], qty: 3, template_supply_mode: null },
    ];

    it('ERP 一键归类优先采用模板显式预设，未设预设的行再按追溯属性归类', async () => {
        const save = await mountBom([
            { key: 'pump', step_id: 'step_a', requires_line_sign: false },
            { key: 'seal', step_id: 'step_a', supply_mode: 'factory_consumable', requires_line_sign: false },
        ], presetRows);
        expect(container.textContent).toContain('模板 BOM 预设：供应商随件 · 免发料免绑码');
        expect(container.textContent).toContain('模板 BOM 预设：批次件 · 逐台绑批');
        expect(field('供料与绑定方式').value).toBe('factory_bind');
        await act(async () => button('按物料属性一键归类').click());
        expect(field('供料与绑定方式').value).toBe('supplier_provided');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { key: 'pump', step_id: 'step_a', supply_mode: 'supplier_provided' },
            { key: 'seal', step_id: 'step_a', requires_line_sign: false, supply_mode: 'factory_bind' },
            { key: 'tape', step_id: null, supply_mode: 'factory_consumable' },
        ]);
    });

    it('已有 ERP 快照时禁止切为试制', async () => {
        const save = await mountBom([], presetRows);
        await act(async () => button('基础信息').click());
        expect(field('BOM 来源').querySelector('option[value="trial"]').disabled).toBe(true);
        await select('BOM 来源', 'trial');
        expect(field('BOM 来源').value).toBe('erp');
        expect(button('保存草稿').disabled).toBe(true);
        expect(save).not.toHaveBeenCalled();
    });

    it('试制转入 ERP 时写入所有显式预设', async () => {
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({ ...draftView, erp_rows: presetRows }));
        await select('BOM 来源', 'erp');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { key: 'pump', step_id: null, supply_mode: 'supplier_provided' },
            { key: 'seal', step_id: null, supply_mode: 'factory_bind' }, { key: 'tape', step_id: null },
        ]);
    });

    it('试制选料与批量归类使用对应物料的模板预设', async () => {
        await mountBom([], undefined, [
            { material_id: 11, supply_mode: 'factory_consumable' },
            { material_id: '12', supply_mode: 'factory_bind' },
        ]);
        await act(async () => button('添加试制物料').click());
        expect(container.textContent).not.toContain('从模板 BOM 导入明细');
        await select('物料', 11);
        expect(field('供料与绑定方式').value).toBe('factory_consumable');
        expect(container.textContent).toContain('模板 BOM 预设：一般件 · 仅发料免绑码');
        await select('物料', 12);
        expect(field('供料与绑定方式').value).toBe('factory_bind');
        await select('供料与绑定方式', 'factory_consumable');
        await act(async () => button('按物料属性一键归类').click());
        expect(field('供料与绑定方式').value).toBe('factory_bind');
    });

    it('导入已停用的模板物料时保留原编码和名称，替换后不再提供该选项', async () => {
        await mountBom([], undefined, [{
            material_id: 99, code: 'OLD', name: '旧密封圈', tracking_type: 'batch', quantity_per_unit: '2.0000',
            step_number: 1, supply_mode: null, effective_supply_mode: 'factory_consumable',
        }]);
        await act(async () => button('从模板 BOM 导入明细').click());
        const material = field('物料');
        expect(material.value).toBe('99');
        expect(material.selectedOptions[0].textContent).toBe('OLD · 旧密封圈（已停用）');
        expect(material.selectedOptions[0].disabled).toBe(true);
        await select('物料', 12);
        expect(material.querySelector('option[value="99"]')).toBeNull();
    });

    it('空试制清单可导入模板用量、匹配工序与生效方式，不重复导入或静默舍入', async () => {
        const save = await mountBom([], undefined, [
            { material_id: 11, quantity_per_unit: '1.0001', step_number: '1', supply_mode: null, effective_supply_mode: 'factory_bind' },
            { material_id: 12, quantity_per_unit: '2.5000', step_number: 88, supply_mode: null, effective_supply_mode: 'factory_consumable' },
            { material_id: 13, quantity_per_unit: 3, step_number: null, supply_mode: 'supplier_provided', effective_supply_mode: 'supplier_provided' },
        ]);
        await act(async () => button('从模板 BOM 导入明细').click());
        expect(container.textContent).not.toContain('从模板 BOM 导入明细');
        expect(container.textContent).toContain('逐台绑码 1 项 · 仅发料免绑码 1 项 · 供应商随件 1 项');
        expect(field('单台用量').value).toBe('1.0001');
        expect(container.textContent).toContain('路线用量最多保留三位小数');
        expect(field('安装工序').value).toBe('step_a');
        await enter(field('单台用量'), '1.001');
        expect(container.textContent).not.toContain('路线用量最多保留三位小数');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { id: 11, qty: '1.001', step_id: 'step_a', supply_mode: 'factory_bind' },
            { id: 12, qty: '2.500', step_id: null, supply_mode: 'factory_consumable' },
            { id: 13, qty: '3', step_id: null, supply_mode: 'supplier_provided' },
        ]);
    });

    it('领料清单导入按匹配物料归类，保留供应商随件和独立的工序辅料', async () => {
        const items = [
            { material_code: 'pump', qty: 1, supplier_qty: 2 },
            { material_code: 'SEAL', qty: 2, supply_mode: 'factory_bind' },
            { material_code: 'TAPE', qty: 3 },
            { material_code: 'SEAL', qty: 0, supply_mode: 'supplier_provided', supplier_qty: 4 },
            { material_name: '擦拭布', qty_note: '每次一块', supply_mode: 'factory_consumable' },
            { material_name: '擦拭布', qty_note: '按需', supply_mode: 'factory_consumable' },
        ].map((item) => ({ ...item, step_name: '安装' }));
        vi.stubGlobal('fetch', vi.fn(async () => ok({ sheets: [{ name: '领料单', item_count: items.length, items }] })));
        let applied;
        await act(async () => root.render(<ExcelImportModal open data={{ materials }} design={design}
            onApply={(transform) => { applied = transform(design); }} />));
        await act(async () => button('领料清单').click());
        const input = container.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['xlsx'], 'picking.xlsx')] });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        await act(async () => input.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await act(async () => button('应用到当前草稿').click());
        expect(applied.bom).toEqual([
            { id: 11, qty: '1', supplier_qty: '2', step_id: 'step_a', supply_mode: 'factory_bind' },
            { id: 12, qty: '0', step_id: 'step_a', supply_mode: 'supplier_provided', supplier_qty: '4' },
            { id: 13, qty: '3', step_id: 'step_a', supply_mode: 'factory_consumable' },
        ]);
        expect(applied.steps[0].consumables).toEqual([{ name: '擦拭布', qty_note: '按需' }]);
    });
});

describe('route graph', () => {
    it('完整保留编辑中的可选清单、空检验表与未勾选合格值，仅无损移除试制 BOM 多余尾零', () => {
        const incompleteItem = { id: 'surface', label: '表面', type: 'enum', options: [' '], ok_values: [] };
        const local = {
            ...design,
            source: 'trial',
            fqc: [' ', '外观'],
            bom: [{ id: 1, qty: '2.5000', step_id: 'step_a' }, { id: 2, qty: '1.0001', step_id: 'step_a' }],
            steps: [{
                ...design.steps[0], tools: [{ name: ' ' }], consumables: [{ name: '' }],
                actions: [{ id: 'check', parameters: { items: [incompleteItem] } }, { id: 'empty', parameters: { items: [] } }],
            }],
        };
        const original = structuredClone(local);
        const sanitized = sanitizeDesignForSave(local);
        expect(sanitized.steps).toEqual(local.steps);
        expect(sanitized.fqc).toEqual([' ', '外观']);
        expect(sanitized.bom).toEqual([
            { id: 1, qty: '2.500', step_id: 'step_a' },
            { id: 2, qty: '1.0001', step_id: 'step_a' },
        ]);
        expect(local).toEqual(original);
    });

    it('兼容带或不带 design 前缀的校验路径，行号只添加一次', () => {
        const mapped = routeErrors({
            'bom.0.qty': ['请核对用量。'], 'design.bom.1': ['BOM 第 2 项：请核对物料。'],
            'fqc.2': ['FQC 终检第 3 项：请核对终检项目。'], 'steps.0': ['请核对工序。'],
        }, design);
        expect(mapped.map(({ message }) => message)).toEqual([
            'BOM 第 1 项：请核对用量。', 'BOM 第 2 项：请核对物料。', 'FQC 终检第 3 项：请核对终检项目。', '请核对工序。',
        ]);
        expect(mapped[3]).toMatchObject({ stepId: 'step_a', stepLabel: '工序 1「安装」' });
    });

    it('选配项和值重命名或删除时同步处理嵌套条件，保留无关规则与匹配方式', async () => {
        const options = ['color', 'speed'].map((id) => ({
            id, label: id, values: [{ id: 'yes', label: '有' }, { id: 'no', label: '无' }], selected: 'yes',
        }));
        const rules = [
            { option: 'color', equals: 'yes', operator: 'neq' }, { option: 'color', equals: 'no', operator: 'eq' },
            { option: 'speed', equals: 'yes', operator: 'eq' },
        ];
        const current = { ...design, steps: [...design.steps, { id: 'step_b', name: '试压', number: 2 }],
            graph: { options, conditions: [
                { step_id: 'step_a', match: 'any', rules }, { step_id: 'step_b', option: 'color', equals: 'yes' },
            ] } };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({ ...draftView, design: current }));
        await act(async () => button('产品选配项').click());
        for (const [label, value] of [['选配项代码', 'paint'], ['选配值代码', 'red']]) {
            const input = field(label);
            await enter(input, value);
            await act(async () => input.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));
        }
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.graph.conditions).toEqual([
            { step_id: 'step_a', match: 'any', rules: [
                { option: 'paint', equals: 'red', operator: 'neq' }, { option: 'paint', equals: 'no', operator: 'eq' }, rules[2],
            ] }, { step_id: 'step_b', option: 'paint', equals: 'red' },
        ]);
        await act(async () => button('删除选配值').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[1][0].design.graph.conditions).toEqual([
            { step_id: 'step_a', match: 'any', rules: [{ option: 'paint', equals: 'no', operator: 'eq' }, rules[2]] },
        ]);
        await act(async () => button('删除选配项').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[2][0].design.graph.conditions).toEqual([{ step_id: 'step_a', match: 'any', rules: [rules[2]] }]);
        await act(async () => button('删除选配项').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[3][0].design.graph.conditions).toEqual([]);
    });

    it('可移除没有对应选配项的条件，删除工序需要确认', async () => {
        const current = { ...design, graph: { conditions: [{ step_id: 'step_a', option: 'old', equals: 'yes' }] } };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({ ...draftView, design: current }));
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        await act(async () => button('移除此条件').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.graph.conditions).toEqual([]);
        await act(async () => button('删除工序').click());
        expect(container.querySelector('.rd-node')).toBeTruthy();
        await act(async () => button('确认删除工序').click());
        expect(container.querySelector('.rd-node')).toBeNull();
    });

    it('保留本工序重检，工序代码变更时同步清理返工与复测引用', () => {
        const current = normalizeDesign({ steps: [{ id: 'fit' }, {
            id: 'test', failure_routing: { mode: 'route_back', target_step_id: 'fit', cascade_recheck_step_ids: ['test', 'missing'] },
            quality_disposition: { mode: 'rework_retest', target_step_id: 'fit' },
        }] });
        expect(current.steps[1].failure_routing.cascade_recheck_step_ids).toEqual(['test']);
        const renamed = renameStepReferences(current, 'fit', 'install');
        expect(renamed.steps[1].quality_disposition.target_step_id).toBe('install');
        const after = normalizeDesign({ ...renamed, steps: renamed.steps.slice(1) });
        expect(after.steps[0].quality_disposition).toEqual({ mode: 'rework_retest', target_step_id: null });
        expect(after.steps[0].failure_routing.target_step_id).toBeNull();
    });

    it('只允许回退到前置工序，切换处置方式清除级联，报告份数可先清空再填', async () => {
        const current = { ...design, steps: [
            { id: 'fit', name: '装配', number: 1 },
            { id: 'test', name: '试压', number: 2,
                actions: [{ id: 'test_a', action_version_id: 4, test_report: { mode: 'manual', min_reports: 1 } }],
                quality_disposition: { mode: 'rework_retest', target_step_id: null },
                failure_routing: { mode: 'route_back', target_step_id: 'fit', cascade_recheck_step_ids: ['test'] } },
            { id: 'pack', name: '打包', number: 3 },
        ] };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({ ...draftView, design: current, actions: [{ id: 4, kind: 'device_test' }] }));
        await act(async () => container.querySelector('[aria-label="工序 试压"]').click());
        expect([...field('回退目标工序').options].map((row) => row.value)).toEqual(['', 'fit']);
        expect([...container.querySelectorAll('.rd-check')].find((label) => label.textContent.includes('2 · 试压')).control.checked).toBe(true);
        await enter(field('最少报告份数'), '');
        expect(field('最少报告份数').value).toBe('');
        await enter(field('最少报告份数'), '3');
        const rework = field('返工后复测的返工工序');
        await act(async () => {
            rework.value = 'fit';
            rework.dispatchEvent(new Event('change', { bubbles: true }));
        });
        const routing = field('NG 触发后处置路由');
        await act(async () => {
            routing.value = 'direct_recheck';
            routing.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await act(async () => button('保存草稿').click());
        const saved = save.mock.calls[0][0].design.steps[1];
        expect(saved.failure_routing).toEqual({ mode: 'direct_recheck' });
        expect(saved.quality_disposition).toEqual({ mode: 'rework_retest', target_step_id: 'fit' });
        expect(saved.actions[0].test_report.min_reports).toBe(3);
    });

    it('normalizes legacy dependencies and array-shaped empty positions', () => {
        const steps = [{ id: 'a' }, { id: 'b' }, { id: 'c', depends_on: ['a', 'b'] }];
        const legacy = normalizeDesign({ source: 'erp', steps, graph: { positions: [] } });
        expect(legacy.graph).toEqual({
            version: 1, positions: {}, options: [], conditions: [],
            edges: [{ from: 'a', to: 'b' }, { from: 'a', to: 'c' }, { from: 'b', to: 'c' }],
        });
        expect(legacy.steps[0].actions).toEqual([]);
        const explicit = normalizeDesign({ ...legacy, graph: {
            ...legacy.graph, edges: [], positions: { a: { x: 12, y: -3 }, deleted: { x: 0, y: 1 } },
        } });
        expect(explicit.graph.positions).toEqual({ a: { x: 12, y: -3 } });
        expect(explicit.graph.edges).toEqual([]);
        expect(normalizeDesign(explicit)).toEqual(explicit);
    });

    it('rejects self links and cycles through multiple steps while allowing parallel edges', () => {
        const steps = ['a', 'b', 'c', 'd'].map((id) => ({ id }));
        const edges = [{ from: 'a', to: 'b' }, { from: 'b', to: 'c' }];
        expect(connectionProblem(steps, edges, { from: 'a', to: 'a' })).toMatch(/自身/);
        expect(connectionProblem(steps, edges, { from: 'c', to: 'a' })).toMatch(/循环/);
        expect(connectionProblem(steps, edges, { from: 'a', to: 'd' })).toBe('');
    });
});

describe('inspection sheet builder', () => {
    it('加载经后端保存转为 null 的空枚举选项与合格值时不崩溃且可继续编辑', async () => {
        await act(async () => root.render(<InspectionSheetBuilder value={{ items: [
            { id: 'choice', label: '外观', type: 'enum', options: [null], ok_values: [null] },
        ] }} onChange={() => {}} />));
        expect(field('选项 1').value).toBe('');
        expect(field('判为合格').disabled).toBe(true);
        expect(field('判为合格').checked).toBe(false);
    });

    it('清空合格枚举项时同时取消勾选，精度输入允许清空后重填', async () => {
        let result;
        function Sheet() {
            const [value, setValue] = useState({ items: [
                { id: 'choice', label: '外观', type: 'enum', options: ['合格', '不合格'], ok_values: ['合格'] },
                { id: 'reading', label: '尺寸', type: 'numeric', precision: 2 },
            ] });
            return <InspectionSheetBuilder value={value} onChange={(next) => { result = next; setValue(next); }} />;
        }
        await act(async () => root.render(<Sheet />));
        await enter(field('选项 1'), '');
        expect(field('判为合格').disabled).toBe(true);
        expect(field('判为合格').checked).toBe(false);
        expect(result.items[0].ok_values).toEqual([]);
        await enter(field('小数位数'), '');
        expect(field('小数位数').value).toBe('');
        await enter(field('小数位数'), '0');
        expect(result.items[1].precision).toBe(0);
    });

    it('loads the 补水单元安装 preset and preserves decimal-string bounds when editing or reordering', async () => {
        const items = Array.from({ length: 4 }, (_, i) => ({
            id: 'screw_' + (i + 1), label: '螺丝 ' + (i + 1) + ' 扭矩', type: 'numeric',
            min: '18.000000', max: '22.000000', precision: 1, unit: 'N·m', required: true, photo_policy: 'required_on_ng',
        })).concat({ id: 'sensor', label: '感应器到位', type: 'boolean', required: true, photo_policy: 'required' });
        const preset = { title: '补水单元安装', items, sign_policy: 'both', self_role: '安装人员', mutual_role: '质检员' };
        const fetcher = vi.fn(async () => ok([{ id: 'water_refill_unit', name: preset.title, parameters: preset }]));
        vi.stubGlobal('fetch', fetcher);
        let updated;
        function Sheet() {
            const [value, setValue] = useState({});
            return <InspectionSheetBuilder value={value} presets={[{ id: 'water_refill_unit', name: preset.title, parameters: preset }]}
                onChange={(next) => { updated = next; setValue(next); }} />;
        }
        await act(async () => root.render(<Sheet />));
        await act(async () => button('载入「补水单元安装」样板').click());
        expect(fetcher).not.toHaveBeenCalled();
        expect(field('检验表标题').value).toBe('补水单元安装');
        expect(field('下限').value).toBe('18.000000');
        expect(container.querySelector('[aria-label="工位预览"]').textContent).toContain('互检签名 · 质检员');
        await act(async () => container.querySelector('[aria-label="下移检验项 1"]').click());
        await enter(field('上限'), '23.000001');
        expect(updated.items.map(({ id }) => id)).toEqual(['screw_2', 'screw_1', 'screw_3', 'screw_4', 'sensor']);
        expect(updated.items[0]).toMatchObject({ min: '18.000000', max: '23.000001', precision: 1 });
        expect(updated.items[1].min).toBe('18.000000');
    });
});

describe('作业指导图片', () => {
    const photo = (id) => ({ id, caption: `示意图 ${id}`, download_url: `/sop/${id}`, thumb_url: `/sop/${id}?thumb=1` });
    const deleteButtons = (scope) => [...scope.querySelectorAll('button')].filter((entry) => entry.textContent.trim() === '删除');

    function Editor({ initialIds = [12] }) {
        const [ids, setIds] = useState(initialIds);
        return <RouteSopMediaSection revisionId={34} stepId="renamed" selectedIds={ids} onChangeIds={setIds} />;
    }

    it('一次查询 20 张关联图片，按工序顺序懒加载缩略图，缺少缩略图时使用原图', async () => {
        const ids = Array.from({ length: 20 }, (_, index) => index + 1);
        const rows = ids.map(photo);
        delete rows[19].thumb_url;
        const fetcher = vi.fn(async () => ok([...rows.reverse(), photo(21)]));
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<Editor initialIds={ids} />));
        expect(fetcher).toHaveBeenCalledTimes(1);
        const params = new URL(fetcher.mock.calls[0][0], location.origin).searchParams;
        expect(params.get('step_id')).toBe('renamed');
        expect(params.getAll('media_ids[]')).toEqual(ids.map(String));
        const active = [...container.querySelectorAll('img')].filter((img) => !img.closest('details'));
        expect(active.map((img) => img.getAttribute('src'))).toEqual(ids.map((id) => id === 20 ? '/sop/20' : photo(id).thumb_url));
        expect(active.every((img) => img.getAttribute('loading') === 'lazy' && img.getAttribute('decoding') === 'async')).toBe(true);
        expect(button('关联本工序').disabled).toBe(true);
        expect(container.querySelector('input[type="file"]').disabled).toBe(true);
    });

    it('点击删除立即移除图片，不等待确认或后台请求，失败也不恢复', async () => {
        let rejectDelete;
        const fetcher = vi.fn(async (_path, { method }) => method === 'DELETE'
            ? new Promise((_, reject) => { rejectDelete = reject; })
            : ok([photo(12)]));
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<Editor />));
        expect(container.querySelector('img').alt).toBe('示意图 12');
        expect(container.textContent).not.toContain('取消关联');
        act(() => button('删除').click());
        expect(container.querySelector('img')).toBeNull();
        expect(deleteButtons(container)).toHaveLength(0);
        expect(document.querySelector('dialog[open]')).toBeNull();
        expect(fetcher).toHaveBeenCalledWith(url + '/sop-media/12', expect.objectContaining({ method: 'DELETE' }));
        await act(async () => rejectDelete(new Error('断网')));
        expect(container.querySelector('img')).toBeNull();
        expect(container.querySelector('[role="alert"]')).toBeNull();
    });

    it('抽屉内快速连续删除到最后一张，撤销后按恢复的编号重新加载', async () => {
        const local = { ...design, steps: [{ ...design.steps[0], sop_media_ids: [12, 13, 14] }] };
        const fetcher = await mountEditor(undefined, () => ({ ...draftView, design: local, draft: { token: initialToken, design: local } }));
        const reads = [];
        fetcher.mockImplementation(async (path, { method }) => {
            if (method === 'DELETE') return ok({ deleted: true });
            const ids = new URL(path, location.origin).searchParams.getAll('media_ids[]').map(Number);
            reads.push(ids);
            return ok(ids.map(photo));
        });
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        const section = container.querySelector('img[alt="示意图 12"]').closest('.rd-box');
        const buttons = deleteButtons(section);
        expect(buttons).toHaveLength(3);
        act(() => buttons.forEach((entry) => entry.click()));
        expect(deleteButtons(section)).toHaveLength(0);
        expect(section.querySelector('img')).toBeNull();
        expect(fetcher.mock.calls.filter(([, options]) => options.method === 'DELETE').map(([path]) => path))
            .toEqual([12, 13, 14].map((id) => url + '/sop-media/' + id));
        await act(async () => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true })));
        expect(reads).toEqual([[12, 13, 14], [14]]);
        expect(section.querySelector('img').alt).toBe('示意图 14');
    });

    it('元数据返回前也能立即删除，迟到的列表不会把已删除图片放回历史区', async () => {
        let resolveList;
        const fetcher = vi.fn(async (_path, { method }) => method === 'DELETE'
            ? ok({ deleted: true })
            : new Promise((resolve) => { resolveList = resolve; }));
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<Editor />));
        expect(button('删除').disabled).toBe(false);
        act(() => button('删除').click());
        expect(container.textContent).not.toContain('图片 #12');
        await act(async () => resolveList(ok([photo(12), photo(13)])));
        expect(container.querySelector('img[alt="示意图 12"]')).toBeNull();
        expect(container.querySelector('details img').alt).toBe('示意图 13');
    });

    it('找不到已关联图片时仅请求一次，仍可移除占位卡片', async () => {
        const fetcher = vi.fn(async () => ok([]));
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<Editor />));
        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(container.textContent).toContain('图片 #12');
        await act(async () => button('删除').click());
        expect(container.textContent).not.toContain('图片 #12');
    });

    it('上传期间允许删除已有图片，上传完成时不会重新关联该图片', async () => {
        let resolveUpload;
        vi.stubGlobal('fetch', vi.fn(async (_path, { method }) => {
            if (method === 'POST') return new Promise((resolve) => { resolveUpload = resolve; });
            return method === 'DELETE' ? ok({ deleted: true }) : ok([photo(12)]);
        }));
        await act(async () => root.render(<Editor />));
        const input = container.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['image'], 'sop.png', { type: 'image/png' })] });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        expect(input.disabled).toBe(true);
        expect(button('删除').disabled).toBe(false);
        act(() => button('删除').click());
        expect(container.querySelector('img')).toBeNull();
        await act(async () => resolveUpload(ok(photo(13))));
        expect([...container.querySelectorAll('img')].map((img) => img.alt)).toEqual(['示意图 13']);
        expect(deleteButtons(container)).toHaveLength(1);
    });

    it('历史图片收在独立折叠区，可以重新关联或直接删除', async () => {
        const fetcher = vi.fn(async (_path, { method }) => method === 'DELETE' ? ok({ deleted: true }) : ok([12, 13, 14].map(photo)));
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<Editor />));
        const history = container.querySelector('details');
        expect(history.open).toBe(false);
        expect(history.querySelector('summary').textContent).toBe('本工序未关联的历史上传图片（2）');
        expect([...history.querySelectorAll('img')].map((img) => img.alt)).toEqual(['示意图 13', '示意图 14']);
        expect(container.querySelector('img[alt="示意图 12"]').closest('details')).toBeNull();
        await act(async () => history.querySelector('summary').click());
        await act(async () => button('关联本工序').click());
        expect(container.querySelector('img[alt="示意图 13"]').closest('details')).toBeNull();
        expect(history.querySelector('summary').textContent).toContain('（1）');
        act(() => deleteButtons(history)[0].click());
        expect(container.querySelector('details')).toBeNull();
        expect([...container.querySelectorAll('img')].map((img) => img.alt)).toEqual(['示意图 12', '示意图 13']);
        expect(fetcher).toHaveBeenCalledWith(url + '/sop-media/14', expect.objectContaining({ method: 'DELETE' }));
    });
});

describe('draft save governance', () => {
    it('展开校验提示并保留服务端中文错误，禁用工具栏操作均有原因', async () => {
        await mountEditor(() => Response.json({ code: 'STATE_CONFLICT', message: '产品版本关联的工艺模板已变更，请刷新后重试。' }, { status: 409 }));
        expect(container.querySelector('.rd-review').open).toBe(true);
        expect([...container.querySelectorAll('.rd-governance button:disabled')].every((node) => node.title)).toBe(true);
        await enter(field('路线名称'), '修改');
        await act(async () => button('保存草稿').click());
        expect(container.textContent).toContain('产品版本关联的工艺模板已变更，请刷新后重试。');
    });

    it.each([['draft', true, { is_active: true }], ['released', true, null], ['released', false, { is_active: true }]])(
        '新建草稿校验版本、模板和产品状态 %s %s %s', async (lifecycle_status, is_active, template) => {
            await mountEditor(undefined, () => ({ ...draftView, draft: null, design: null, template,
                product: { ...draftView.product, is_active }, revision: { ...draftView.revision, lifecycle_status } }));
            expect(button('新建草稿').disabled).toBe(true);
            expect(button('新建草稿').title).toBeTruthy();
        },
    );

    it('从路线读取巡检样板，覆盖前确认，刷新中的旧响应不会覆盖新编辑', async () => {
        const action = { id: 'water', action_version_id: 4 };
        const local = { ...design, steps: [{ ...design.steps[0], actions: [action] }] };
        const view = {
            ...draftView, design: local, actions: [{ id: 4, kind: 'inspection_sheet', parameters: { title: '初始检验表' } }],
            inspection_presets: [{ id: 'water_refill_unit', name: '补水单元安装', parameters: { title: '补水单元安装', items: [] } }],
        };
        let refreshDone;
        const refresh = new Promise((resolve) => { refreshDone = resolve; });
        let reads = 0;
        const fetcher = await mountEditor(undefined, () => reads++ === 0 ? view : refresh);
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        await act(async () => window.dispatchEvent(new Event('focus')));
        await act(async () => button('载入「补水单元安装」样板').click());
        expect(field('检验表标题').value).toBe('初始检验表');
        await act(async () => refreshDone({ ...view, draft_token: newerToken, design: { ...local, title: '远端草稿' } }));
        await act(async () => button('确认覆盖').click());
        expect(fetcher.mock.calls.some(([path]) => path.includes('inspection-presets'))).toBe(false);
        expect(field('检验表标题').value).toBe('补水单元安装');
        expect(field('路线名称').value).toBe(design.title);
        expect(container.textContent).toContain('未保存修改');
    });

    it('套用蓝图请求期间不允许关闭弹窗，过期草稿在弹窗内展示错误并停止重试', async () => {
        let respond;
        await mountEditor(undefined, undefined, () => new Promise((resolve) => { respond = resolve; }));
        await act(async () => button('套用工艺蓝图').click());
        const modal = container.querySelector('dialog[open]');
        await act(async () => button('确认套用并重载草稿').click());
        expect(modal.querySelector('button[aria-label="关闭"]').disabled).toBe(true);
        await act(async () => modal.dispatchEvent(new Event('cancel', { bubbles: true, cancelable: true })));
        expect(modal.open).toBe(true);
        await act(async () => respond(Response.json({
            code: 'STALE_DRAFT', message: '草稿已由其他工程师更新，请加载最新工艺。',
        }, { status: 409 })));
        expect(modal.textContent).toContain('草稿已由其他工程师更新，请加载最新工艺。');
        expect(button('确认套用并重载草稿').disabled).toBe(true);
        expect(modal.querySelector('button[aria-label="关闭"]').disabled).toBe(false);
    });

    it('preserves unsaved changes after a 409 STALE_DRAFT', async () => {
        const save = vi.fn(async () => Response.json({
            ok: false, code: 'STALE_DRAFT', message: 'The route draft has changed.', details: { current_token: newerToken },
        }, { status: 409 }));
        const fetcher = await mountEditor(save);
        await enter(field('路线名称'), '本地未保存的工艺路线');
        await act(async () => button('保存草稿').click());
        expect(save).toHaveBeenCalledExactlyOnceWith({
            token: initialToken,
            request_id: expect.stringMatching(/^[a-f\d]{8}(?:-[a-f\d]{4}){3}-[a-f\d]{12}$/i),
            design: expect.objectContaining({ title: '本地未保存的工艺路线' }),
        });
        expect(field('路线名称').value).toBe('本地未保存的工艺路线');
        expect(container.textContent).toContain('未保存修改');
        expect(container.querySelector('[role=alert]').textContent).toContain('草稿版本已变化');
        expect(button('重新加载最新草稿').disabled).toBe(false);
        expect(fetcher.mock.calls.filter(([path]) => path === url)).toHaveLength(1);
    });

    it('queues a second save until the first receipt supplies the next draft token', async () => {
        const transactions = [];
        await mountEditor((body) => new Promise((resolve) => transactions.push({ body, resolve })));
        await enter(field('路线名称'), '第一次提交');
        await act(async () => button('保存草稿').click());
        await enter(field('路线名称'), '第二次提交');
        await act(async () => button('保存草稿').click());
        expect(transactions).toHaveLength(1);
        const [first] = transactions;
        expect(first.body).toMatchObject({ token: initialToken, design: { title: '第一次提交' } });

        await act(async () => first.resolve(receipt(first.body, newerToken)));
        expect(transactions).toHaveLength(2);
        const second = transactions[1];
        expect(second.body.request_id).not.toBe(first.body.request_id);
        expect(second.body).toMatchObject({ token: newerToken, design: { title: '第二次提交' } });
        expect(field('路线名称').value).toBe('第二次提交');
        expect(container.textContent).toContain('未保存修改');

        await act(async () => second.resolve(receipt(second.body, latestToken)));
        expect(transactions).toHaveLength(2);
        expect(container.textContent).not.toContain('未保存修改');
    });

    it('supports strict bounds, ipqc_verify, supervisor_sign, 3-mode BOM, SOP media, Excel import and blueprint application', async () => {
        const appliedBlueprintDesign = {
            title: 'CDU 标准蓝图', doc_code: 'SOP-CDU-STD', doc_revision: 'A0', end_mode: 'finished', source: 'trial',
            general_standards: ['穿戴绝缘手套'],
            steps: [{ id: 'step_a', name: '高压绝缘测试', number: 10, stage: 'online', join_mode: 'all', min_operators: 2,
                ppe: ['绝缘手套'], failure_routing: { mode: 'route_back', target_step_id: 'step_a', allow_concession: true } }],
            bom: [], fqc: [],
        };
        let uploadedMedia = [];
        let currentView = {
            ...draftView,
            inspection_presets: [{ id: 'electrical_safety_cdu', name: '安规耐压与绝缘测试', parameters: {
                title: '安规耐压与绝缘测试', sign_policy: 'both', supervisor_sign: true,
                items: [{ id: 'insul', label: '绝缘电阻', type: 'numeric', min: '2.0', min_inclusive: false, precision: 2, unit: 'MΩ', required: true, ipqc_verify: true, photo_policy: 'none', sign_policy: 'none' }],
            } }],
            actions: [{ id: 4, kind: 'inspection_sheet', name: '过程检验表', parameters: { title: '过程检验表', items: [] } }],
            materials: [{ id: 55, code: 'PUMP-01', name: '循环泵', revision: 'A' }],
        };
        const fetcher = vi.fn(async (path, options = {}) => {
            if (path === '/api/mes/v1/me') return ok(session);
            if ((path === url || path === url + '?version=0') && !options.method) return ok(currentView);
            if (path === url + '/sop-media' && !options.method) return ok(uploadedMedia);
            if (path === url + '/sop-media' && options.method === 'POST') {
                const created = { id: 91, caption: '接线参考', filename: 'wire.png', url: '/api/mes/v1/engineering/routes/34/sop-media/91' };
                uploadedMedia = [created];
                return ok(created);
            }
            if (path === '/api/mes/v1/engineering/import/inspection-excel') {
                return ok({ summary: { sheet_count: 1 }, sheets: [{ name: '水路巡检', item_count: 1, drafts: [{ step_name: '安装', parameters: { title: 'Excel导入检验表', sign_policy: 'self', items: [{ id: 'tight', label: '卡箍紧固', type: 'boolean', required: true, photo_policy: 'none', sign_policy: 'none' }] } }] }] });
            }
            if (path === '/api/mes/v1/engineering/route-blueprints') return ok([{ id: 'cdu_125_full', name: '1.25MW 蓝图', step_count: 1, summary: '标准整机' }]);
            if (path === url + '/apply-blueprint') {
                currentView = { ...draftView, design: appliedBlueprintDesign, draft: { token: newerToken, design: appliedBlueprintDesign }, draft_token: newerToken };
                return ok(currentView);
            }
            throw new Error('Unexpected request ' + path);
        });
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(
            <MemoryRouter initialEntries={['/engineering/routes/34']}>
                <AuthProvider><Routes><Route path="/engineering/routes/:revisionId?" element={<RouteDesignerPage />} /></Routes></AuthProvider>
            </MemoryRouter>,
        ));

        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        const actionSelect = field('标准动作版本');
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set.call(actionSelect, '4');
            actionSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await act(async () => button('添加动作').click());
        const presetSelect = container.querySelector('select[aria-label="更多巡检样板库"]');
        await act(async () => presetSelect.click());
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set.call(presetSelect, 'electrical_safety_cdu');
            presetSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await act(async () => button('应用样板').click());
        await act(async () => button('确认覆盖').click());
        expect(container.textContent).toContain('安规耐压与绝缘测试');
        expect([...container.querySelectorAll('label')].find((el) => el.textContent.includes('需主管三级签认'))?.querySelector('input')?.checked).toBe(true);

        await act(async () => button('导入 Excel').click());
        const importModal = [...container.querySelectorAll('dialog[open]')].find((dialog) => dialog.querySelector('input[type="file"]'));
        const fileInput = importModal.querySelector('input[type="file"]');
        Object.defineProperty(fileInput, 'files', { value: [new File(['xlsx'], 'inspect.xlsx')] });
        await act(async () => fileInput.dispatchEvent(new Event('change', { bubbles: true })));
        await act(async () => importModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        expect(importModal.textContent).toContain('识别 1 个检验工序');
        await act(async () => [...importModal.querySelectorAll('button')].find((b) => b.textContent.includes('应用到当前草稿')).click());
        expect(importModal.textContent).toContain('追加到已有工序 1 处');
        await act(async () => importModal.querySelector('button[aria-label="关闭"]').click());

        await act(async () => button('套用工艺蓝图').click());
        const bpModal = [...container.querySelectorAll('dialog[open]')].at(-1);
        await act(async () => [...bpModal.querySelectorAll('button')].find((b) => b.textContent.includes('确认套用并重载草稿')).click());
        expect(fetcher.mock.calls.some(([path]) => path === url + '/apply-blueprint')).toBe(false);
        await act(async () => button('放弃并继续').click());
        const request = fetcher.mock.calls.find(([path]) => path === url + '/apply-blueprint');
        expect(JSON.parse(request[1].body)).toMatchObject({ edit_token: initialToken });
        expect(field('SOP 文件编号').value).toBe('SOP-CDU-STD');
        expect(container.textContent).toContain('≥2人协同');
    });
});
