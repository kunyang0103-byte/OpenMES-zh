// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ExcelImportModal from '../pages/engineering/ExcelImportModal.jsx';
import InspectionSheetBuilder from '../pages/engineering/InspectionSheetBuilder.jsx';
import RouteSopMediaSection from '../pages/engineering/RouteSopMediaSection.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';
import { computeRouteIssues } from '../pages/engineering/route-designer/routeCatalog.js';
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
    revision: { id: 34, revision_code: 'R02', lifecycle_status: 'released' },
    product: { code: 'P01', name: '补水单元', is_active: true },
    template: { id: 1, name: '标准模板', is_active: true },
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
    const fetcher = vi.fn(async (path, options = {}) => {
        if (path === '/api/mes/v1/me') return ok({ ...session, permissions });
        if ((path === url || path === url + '?version=0') && !options.method) return ok(await readDraft());
        if (path === '/api/mes/v1/engineering/route-blueprints') return ok([{ id: 'cdu_125_full', name: '整机蓝图', step_count: 3 }]);
        if (path === url + '/draft' && options.method === 'PUT') return fetchDraft(JSON.parse(options.body));
        if ([url + '/publish', url + '/approve', url + '/apply-blueprint'].includes(path) && options.method === 'POST') return mutate(path, options.body ? JSON.parse(options.body) : undefined);
        if (path === operationTemplatesUrl && options.method === 'POST') return mutate(path, JSON.parse(options.body));
        if (path.startsWith(operationTemplatesUrl + '/') && options.method === 'DELETE') return mutate(path);
        if (path.startsWith('/api/mes/v1/engineering/materials/') && mutate) return mutate(path, options.body ? JSON.parse(options.body) : undefined, options.method ?? 'GET');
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
    const element = [...container.querySelectorAll('label')].find((entry) => entry.textContent.trim() === label);
    if (!element?.control) throw new Error('Missing field ' + label);
    return element.control;
}

function button(text, scope = container) {
    const match = [...scope.querySelectorAll('button')].find((entry) => entry.textContent.trim().includes(text));
    if (!match) throw new Error('Missing button ' + text);
    return match;
}

async function enter(input, value) {
    await act(async () => {
        const proto = input instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(proto, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

async function selectControl(el, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set.call(el, String(value));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

function receipt(body, token) {
    return ok({
        draft: { token, design: body.design },
        save: { request_id: body.request_id, previous_token: body.token, token },
        inspection: { valid: true, requires_quality: false, may_publish: true },
    });
}

it('adds steps on v2 canvas, attaches categorized actions via picker modal, and saves draft', async () => {
    const errors = vi.spyOn(console, 'error').mockImplementation(() => {});
    try {
        const blank = { ...design, steps: [] };
        const actions = [
            { id: 11, code: 'HYD-INSP-01', name: '过程检验表', version: 1, kind: 'inspection_sheet', parameters: { items: [] } },
            { id: 12, code: 'BIND-SN', name: '贴最终 SN', version: 1, kind: 'bind_final_sn' },
        ];
        const fetcher = await mountEditor((body) => receipt(body, newerToken), () => ({
            ...draftView, draft: { token: initialToken, design: blank }, design: blank, actions,
        }));

        await act(async () => button('新增工序').click());
        await enter(field('工序名称'), '预装');
        await act(async () => button('作业动作').click());
        await act(async () => button('添加动作').click());
        await act(async () => button('过程检验表', container.querySelector('.rd2-modal')).click());

        await act(async () => button('新增工序').click());
        await enter(field('工序名称'), '最终贴码');
        await act(async () => button('作业动作').click());
        await act(async () => button('添加动作').click());
        await act(async () => button('贴最终 SN', container.querySelector('.rd2-modal')).click());

        expect([...container.querySelectorAll('.rd-node h3')].map((node) => node.textContent)).toEqual(['预装', '最终贴码']);
        await act(async () => button('保存草稿').click());
        const [, request] = fetcher.mock.calls.find(([path, options]) => path === url + '/draft' && options.method === 'PUT');
        expect(JSON.parse(request.body).design.steps).toMatchObject([
            { number: 10, name: '预装', actions: [{ action_version_id: 11 }] },
            { number: 20, name: '最终贴码', actions: [{ action_version_id: 12, parameters: { rescan: true } }] },
        ]);
        expect(errors).not.toHaveBeenCalled();
    } finally {
        errors.mockRestore();
    }
});

it('质量协同保存旧草稿时保留原始拓扑与物料字段，只提交已编辑的质量配置', async () => {
    const raw = { title: '旧版路线', source: 'trial', steps: [{ id: 'fit', number: 10, name: '安装' }],
        bom: [{ id: 7, qty: '2', step_id: 'fit', capture_mode: null }] };
    const save = vi.fn((body) => receipt(body, newerToken));
    await mountEditor(save, () => ({ ...draftView, design: raw, draft: { token: initialToken, design: raw } }),
        undefined, ['execution.route.edit_quality']);
    expect(container.textContent).toContain('协同维护模式：仅可编辑质量字段');
    expect(container.textContent).not.toContain('发布 v1');
    expect(container.textContent).not.toContain('新增工序');
    await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
    await act(async () => button('基础与工位').click());
    expect(container.querySelector('#rd2-f-name').disabled).toBe(true);
    await act(async () => field('每日首件必检').click());
    await act(async () => button('保存草稿').click());
    expect(save).toHaveBeenCalledOnce();
    expect(save.mock.calls[0][0].design).toEqual({ ...raw, steps: [{ ...raw.steps[0], ipqc_daily_first: true }] });
    expect(save.mock.calls[0][0].sync_template_bom).toBeUndefined();
});

it('协同用户在正式版本只读且需要等待工艺工程师创建草稿', async () => {
    await mountEditor(vi.fn(), () => ({ ...draftView, draft: null, draft_token: null, selected_version: 1, versions: [{ version: 1 }] }),
        undefined, ['execution.route.edit_ehs', 'execution.route.edit_tools']);
    expect(container.textContent).toContain('请等待工艺工程师先创建工艺草稿');
    expect(container.textContent).not.toContain('保存草稿');
    expect(container.textContent).not.toContain('新建草稿');
    await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
    await act(async () => button('基础与工位').click());
    expect(field('每日首件必检').disabled).toBe(true);
});

it('flags a clear validation issue when bind_final_sn is combined with unit_label_confirm in the same route', async () => {
    const conflictDesign = {
        ...design,
        line_id: 1,
        steps: [
            { id: 'step_a', number: 10, name: '首道贴码', responsible: '标识岗', station_id: 5, actions: [{ id: 'act_label', action_version_id: 11 }] },
            { id: 'step_b', number: 20, name: '贴最终 SN', responsible: '标识岗', station_id: 5, actions: [{ id: 'act_bind', action_version_id: 12 }] },
        ],
        graph: { version: 1, edges: [{ from: 'step_a', to: 'step_b' }], options: [], conditions: [] },
    };
    const conflictActions = [
        { id: 11, code: 'STD-LABEL', name: '首次贴码并回扫', version: 1, kind: 'unit_label_confirm' },
        { id: 12, code: 'STD-BIND-FINAL-SN', name: '贴最终 SN', version: 1, kind: 'bind_final_sn', parameters: { rescan: true } },
    ];
    await mountEditor((body) => receipt(body, newerToken), () => ({
        ...draftView,
        design: conflictDesign,
        draft: { token: initialToken, design: conflictDesign },
        actions: conflictActions,
    }));
    await act(async () => button('校验').click());
    expect(container.textContent).toContain('「贴最终 SN」与「首次贴码并回扫」不能同时使用');
});

it('publishes directly without quality sign-off, auto-saving dirty changes and showing Chinese error on failure', async () => {
    const validDesign = {
        ...design,
        line_id: 1,
        bom: [{
            id: 1, code: 'M-01', name: '标准辅料', qty: 1, unit: 'pcs',
            step_id: 'step_a', supply_mode: 'factory_consumable',
        }],
        steps: [{
            id: 'step_a', number: 10, name: '安装', responsible: '装配员', station_id: 5,
            actions: [
                { id: 'act_label', action_version_id: 11 },
                { id: 'act_finish', action_version_id: 12 },
            ],
        }],
    };
    const validActions = [
        { id: 11, code: 'UNIT-LABEL', name: '机号确认', version: 1, kind: 'unit_label_confirm' },
        { id: 12, code: 'FINISH', name: '完成工序', version: 1, kind: 'finish_step' },
    ];
    const validView = {
        ...draftView,
        materials: [{ id: 1, code: 'M-01', name: '标准辅料', tracking_type: 'batch' }],
        design: validDesign,
        draft: { token: initialToken, design: validDesign },
        actions: validActions,
        inspection: { valid: true, requires_quality: false, may_publish: true },
    };

    const fetcher = await mountEditor(
        (body) => receipt(body, newerToken),
        () => validView,
        (path, body) => {
            expect(path).toBe(url + '/publish');
            expect(body).toEqual({ token: newerToken });
            return Response.json({ ok: false, code: 'FORBIDDEN', message: 'A different server message.' }, { status: 403 });
        },
        ['execution.engineer', 'execution.quality'],
    );
    expect(container.textContent).not.toContain('质量签核');

    await act(async () => button('发布 v1').click());
    expect(container.querySelector('.rd2-modal').textContent).not.toContain('待质量签核');
    await enter(container.querySelector('#rd2-pub-notes'), '首次正式发布');
    await act(async () => button('保存并发布').click());

    expect(fetcher.mock.calls.some(([path, opts]) => path === url + '/draft' && opts.method === 'PUT')).toBe(true);
    expect(container.querySelector('.rd2-toast[role="alert"]').textContent).toContain('您没有执行此工艺路线操作的权限。');
    expect(container.textContent).not.toContain('A different server message.');
});

it('auto-dismisses toasts quickly and keeps the drawer mounted for smooth CSS slide transitions', async () => {
    vi.useFakeTimers();
    try {
        await mountEditor((body) => receipt(body, newerToken));
        const drawerBefore = container.querySelector('.rd2-drawer');
        expect(drawerBefore).toBeTruthy();
        expect(drawerBefore.classList.contains('open')).toBe(false);

        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        const drawerOpen = container.querySelector('.rd2-drawer');
        expect(drawerOpen).toBe(drawerBefore);
        expect(drawerOpen.classList.contains('open')).toBe(true);

        await act(async () => container.querySelector('[aria-label="关闭工序属性"]').click());
        expect(container.querySelector('.rd2-drawer')).toBe(drawerBefore);
        expect(container.querySelector('.rd2-drawer').classList.contains('open')).toBe(false);

        await act(async () => button('新增工序').click());
        expect(container.querySelectorAll('.rd2-toast').length).toBe(1);
        await act(async () => { vi.advanceTimersByTime(4500); });
        expect(container.querySelectorAll('.rd2-toast').length).toBe(0);
    } finally {
        vi.useRealTimers();
    }
});

it('refreshes draft state on focus or via more menu while the draft is clean', async () => {
    const fetcher = await mountEditor();
    const reads = () => fetcher.mock.calls.filter(([path]) => path === url).length;

    await act(async () => window.dispatchEvent(new Event('focus')));
    expect(reads()).toBe(2);

    await act(async () => container.querySelector('button[aria-label="更多操作"]').click());
    await act(async () => button('刷新状态').click());
    expect(reads()).toBe(3);

    await act(async () => button('基础与终检').click());
    await enter(field('路线名称'), '未保存的工艺路线');
    await act(async () => window.dispatchEvent(new Event('focus')));
    expect(reads()).toBe(3);
    expect(field('路线名称').value).toBe('未保存的工艺路线');
});

it('switches cleanly between the three v2 workspace views: 工艺流程, 物料分配, 基础与终检', async () => {
    await mountEditor();
    expect(container.querySelector('[aria-label="工艺流程视图"]')).toBeTruthy();

    await act(async () => button('物料分配').click());
    expect(container.querySelector('[aria-label="物料分配视图"]')).toBeTruthy();
    expect(container.textContent).toContain('BOM 物料分配');

    await act(async () => button('基础与终检').click());
    expect(container.querySelector('[aria-label="基础与终检视图"]')).toBeTruthy();
    expect(container.textContent).toContain('路线基础与终检');
    expect(container.textContent).toContain('FQC 终检清单');
    expect(container.textContent).toContain('产品选配项');

    await act(async () => button('工艺流程').click());
    expect(container.querySelector('[aria-label="工艺流程视图"]')).toBeTruthy();
});

it('半成品路线提示终检条件，允许保存空终检清单', async () => {
    const save = vi.fn((body) => receipt(body, newerToken));
    await mountEditor(save);
    await act(async () => button('基础与终检').click());
    await selectControl(field('路线终点模式'), 'semi_finished');
    expect(container.textContent).toContain('清单为空时，半成品完工后可直接入库');
    expect(container.textContent).toContain('须通过终检才能入库');
    expect(container.textContent).toContain('含包装入库工序的路线必须设置终检项');
    await act(async () => button('保存草稿').click());
    expect(save.mock.calls[0][0].design).toMatchObject({ end_mode: 'semi_finished', fqc: [] });
});

it('空工序可切换工位绑定方式，按模式筛选候选项且不影响下一道工序', async () => {
    const current = { ...design, line_id: 1, steps: [
        { ...design.steps[0], station_id: null, capability_id: null },
        { id: 'step_b', name: '复核', number: 2 },
    ] };
    const save = vi.fn((body) => receipt(body, body.token === initialToken ? newerToken : latestToken));
    await mountEditor(save, () => ({
        ...draftView, design: current, draft: { ...draftView.draft, design: current },
        stations: [{ id: 7, line_id: 1, name: '一号工位' }, { id: 8, line_id: 2, name: '其他产线工位' }],
        capabilities: [{ id: 2, name: '装配能力' }],
    }));
    const options = () => [...container.querySelectorAll('.rd2-combo-list [role="option"] b')].map((el) => el.textContent);
    const search = () => container.querySelector('.rd2-combo-search input');
    await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
    await act(async () => button('基础与工位').click());
    await act(async () => button('指定具体工位').click());
    expect(button('指定具体工位').classList.contains('on')).toBe(true);
    await act(async () => button('未选择具体工位 — 点击搜索选择').click());
    expect(search().placeholder).toBe('搜索具体工位名称 / 编码…');
    expect(options()).toEqual(['一号工位']);
    await act(async () => container.querySelector('.rd2-combo-list [role="option"]').click());
    await act(async () => button('保存草稿').click());
    expect(save.mock.calls[0][0].design.steps[0]).toMatchObject({ station_id: 7, capability_id: null });

    await act(async () => button('按工位设备能力映射').click());
    expect(button('按工位设备能力映射').classList.contains('on')).toBe(true);
    await act(async () => button('保存草稿').click());
    expect(save.mock.calls[1][0].design.steps[0]).toMatchObject({ station_id: null, capability_id: null });
    await act(async () => button('未选择设备能力 — 点击搜索选择').click());
    expect(search().placeholder).toBe('搜索工位设备能力名称 / 编码…');
    expect(options()).toEqual(['装配能力']);
    await act(async () => container.querySelector('.rd2-combo-list [role="option"]').click());
    await act(async () => button('指定具体工位').click());
    expect(button('指定具体工位').classList.contains('on')).toBe(true);
    await act(async () => container.querySelector('[aria-label="工序 复核"]').click());
    expect(button('按工位设备能力映射').classList.contains('on')).toBe(true);
    await act(async () => button('选择工位 / 能力').click());
    expect(search().placeholder).toBe('搜索工位或设备能力名称 / 编码…');
    expect(options()).toEqual(['装配能力', '一号工位']);
});

describe('路线草稿和工序模板保存校验', () => {
    const step = { id: 'step_b', number: 20, name: '过程检验', responsible: '质检员', station_id: 5 };
    const inspection = { id: 'inspect', action_version_id: 4 };
    const numeric = { id: 'length', label: '长度', type: 'numeric', required: true };
    const failure = (errors) => Response.json({
        ok: false, code: 'VALIDATION_FAILED', message: '提交数据有误。', errors,
    }, { status: 422 });
    const toastAlert = () => container.querySelector('.rd2-toasts .rd2-toast[role="alert"]');

    function view(items, changes = {}, fqc = []) {
        const actions = [{ ...inspection, parameters: { items } }];
        const current = { ...design, steps: [design.steps[0], { ...step, ...changes, actions }], fqc };
        return {
            ...draftView, design: current, draft: { ...draftView.draft, design: current }, inspection: { valid: true },
            actions: [{ id: 4, kind: 'inspection_sheet', name: '过程检验表', version: 1 }],
        };
    }

    it.each([
        ['辅料清单', 'consumables', { name: '擦拭布' }],
        ['工装工具', 'tools', { name: '卡尺', quantity: 1 }],
    ])('删除「%s」最后一项后显示空状态，保存草稿时移除对应字段', async (title, key, item) => {
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => view([numeric], { [key]: [item] }));
        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await act(async () => button('SOP 与工装').click());
        const card = [...container.querySelectorAll('.rd2-card h3')].find((h) => h.textContent === title).closest('.rd2-card');
        expect(card.querySelector('tbody input').value).toBe(item.name);
        await act(async () => card.querySelector('tbody button').click());
        expect(card.querySelector('tbody')).toBeNull();
        expect(card.textContent).toContain('暂无，点击右上角「添加」');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.steps[1]).not.toHaveProperty(key);
    });

    it('全屏检验表打开时不接管画布快捷键，完成后一次提交工序与检验项的修改', async () => {
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => view([numeric]));
        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await enter(container.querySelector('#rd2-step-name'), '终检');
        await act(async () => button('全屏编辑').click());
        const modal = container.querySelector('.rd2-overlay');
        await enter(modal.querySelector('[placeholder="输入检验项名称"]'), '总长度');
        for (const key of ['z', 'y', 's', 'k', '0']) {
            const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ctrlKey: true });
            await act(async () => modal.dispatchEvent(event));
            expect(event.defaultPrevented).toBe(false);
            expect(container.querySelectorAll('.rd2-overlay')).toHaveLength(1);
            expect(container.querySelector('#rd2-step-name').value).toBe('终检');
            expect(modal.querySelector('[placeholder="输入检验项名称"]').value).toBe('总长度');
        }
        expect(save).not.toHaveBeenCalled();
        await act(async () => button('完成', modal).click());
        await act(async () => window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true })));
        expect(save).toHaveBeenCalledTimes(1);
        expect(save.mock.calls[0][0].design.steps[1]).toMatchObject({
            name: '终检', actions: [{ parameters: { items: [{ label: '总长度' }] } }],
        });
    });

    it('清空劳保用品、安全说明与异常流转并切回在线工序后，草稿只保留未清除的配置', async () => {
        const save = vi.fn((body) => receipt(body, newerToken));
        const changes = {
            ppe: ['护目镜'], safety_notes: '作业时佩戴护目镜', stage: 'offline', failure_routing: { mode: 'direct_recheck' },
        };
        await mountEditor(save, () => view([numeric], changes));
        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await act(async () => button('SOP 与工装').click());
        expect(button('护目镜').classList.contains('on')).toBe(true);
        await act(async () => button('护目镜').click());
        expect(button('护目镜').classList.contains('on')).toBe(false);
        await enter(field('安全注意事项'), '');
        await act(async () => button('基础与工位').click());
        await selectControl(field('NG 触发后处置路由'), '');
        const body = container.querySelector('.rd2-dr-body');
        expect(button('线下预装', body).classList.contains('on')).toBe(true);
        await act(async () => button('在线工序', body).click());
        expect(button('在线工序', body).classList.contains('on')).toBe(true);
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.steps[1]).toEqual(view([numeric]).design.steps[1]);
    });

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
        const local = view([enumItem], { ...routeFields, tools, consumables }, fqc);
        const save = vi.fn((body) => receipt(body, newerToken));
        const create = vi.fn((path, body) => ok({ id: 101, ...body }));
        await mountEditor(save, () => local, create);

        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await enter(container.querySelector('#rd2-step-name'), ' 过程检验 ');
        await act(async () => button('保存草稿').click());

        const templateStep = {
            ...step, name: ' 过程检验 ', tools, consumables,
            actions: [{ ...inspection, parameters: { items: [enumItem] } }],
        };
        expect(save.mock.calls[0][0].design.fqc).toEqual(fqc);
        expect(save.mock.calls[0][0].design.steps[1]).toEqual({ ...templateStep, ...routeFields });

        await act(async () => container.querySelector('button[aria-label="工序更多操作"]').click());
        await act(async () => button('保存为工序模板').click());
        expect(create).toHaveBeenCalledExactlyOnceWith(operationTemplatesUrl, { name: '过程检验', step: templateStep });
    });

    it('保存未填完枚举项的草稿返回 200 时提示已保存，校验弹窗可点击定位工序', async () => {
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
        await act(async () => button('基础与终检').click());
        await enter(field('路线名称'), '暂存含未勾选合格值的草稿');
        await act(async () => button('保存草稿').click());
        expect(container.querySelector('.rd2-banners')).toBeNull();
        expect(container.querySelector('.rd2-toasts .rd2-toast').textContent).toBe('草稿已保存');

        await act(async () => button('校验').click());
        expect(container.textContent).toContain(enumError);
        const issueBtn = [...container.querySelectorAll('.rd2-issue')].find((el) => el.textContent.includes(enumError));
        await act(async () => issueBtn.click());
        expect(container.querySelector('.rd-node--selected h3').textContent).toBe('过程检验');
    });

    it('工序模板的 step 字段返回 422 时在浮层提示和当前工序抽屉中显示具体原因', async () => {
        const reason = '请填写检验项名称，或删除空的检验项。';
        const create = vi.fn(() => failure({ 'step.actions.0.parameters.items.0.label': [reason] }));
        await mountEditor(undefined, () => view([numeric]), create);
        await act(async () => container.querySelector('[aria-label="工序 过程检验"]').click());
        await act(async () => container.querySelector('button[aria-label="工序更多操作"]').click());
        vi.useFakeTimers();
        try {
            await act(async () => button('保存为工序模板').click());
            expect(create).toHaveBeenCalledTimes(1);
            expect(toastAlert().textContent).toBe('工序 20「过程检验」：' + reason);
            await act(async () => { vi.advanceTimersByTime(3500); });
            expect(toastAlert()).toBeNull();
            expect(container.querySelector('.rd-inspector [role="alert"]').textContent).toBe(reason);
        } finally {
            vi.useRealTimers();
        }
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

    async function openTplMenu() {
        await act(async () => button('工序模板').click());
    }

    it('cancels without deleting and preserves unsaved changes after confirming', async () => {
        const fetcher = await mountEditor(undefined, readDraft, () => ok({ id: 101, deleted: true }));
        const deleteRequests = () => fetcher.mock.calls.filter(([, options]) => options.method === 'DELETE');

        await openTplMenu();
        await act(async () => container.querySelector('[aria-label="删除工序模板 作业前准备"]').click());
        expect(container.querySelector('dialog[open]').textContent).toContain('删除工序模板？');
        await act(async () => button('取消').click());
        expect(deleteRequests()).toHaveLength(0);

        await act(async () => button('基础与终检').click());
        await enter(field('路线名称'), '尚未保存的工艺路线');
        await act(async () => button('工艺流程').click());
        await openTplMenu();
        await act(async () => container.querySelector('[aria-label="删除工序模板 作业前准备"]').click());
        await act(async () => button('删除模板').click());

        expect(deleteRequests()).toEqual([[operationTemplatesUrl + '/101', expect.objectContaining({ method: 'DELETE' })]]);
        expect(container.textContent).toContain('已删除工序模板「作业前准备」');
        await act(async () => button('基础与终检').click());
        expect(field('路线名称').value).toBe('尚未保存的工艺路线');
        expect(fetcher.mock.calls.filter(([path, options]) => path === url && !options.method)).toHaveLength(1);
    });

    it.each([
        [403, 'FORBIDDEN', '您没有执行此工艺路线操作的权限。'],
        [404, 'NOT_FOUND', '工序模板「作业前准备」不存在或已被删除'],
    ])('shows an alert after a %i response', async (status, code, message) => {
        await mountEditor(undefined, readDraft, () => Response.json({ ok: false, code }, { status }));
        await openTplMenu();
        await act(async () => container.querySelector('[aria-label="删除工序模板 作业前准备"]').click());
        await act(async () => button('删除模板').click());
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

    const box = { id: 15, code: 'BOX', name: '控制箱', tracking_type: 'serial', is_manufactured: true, producing_revision: 'B2' };
    const tank = { id: 16, code: 'TANK', name: '储液罐', tracking_type: 'serial', is_manufactured: true, producing_revision: null };

    async function mountBom(bom, erpRows, templateBom, catalog = materials) {
        const current = { ...design, source: erpRows ? 'erp' : 'trial', bom };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({
            ...draftView, design: current, draft: { ...draftView.draft, design: current }, materials: catalog, erp_rows: erpRows, template_bom: templateBom,
        }));
        await act(async () => button('物料分配').click());
        return save;
    }

    const capture = (name) => container.querySelector(`select[aria-label="${name} 追溯采集"]`);
    const supply = (name) => container.querySelector(`select[aria-label="${name} 供料与绑定方式"]`);
    const expectNoMaterialPatch = () => {
        expect(fetch.mock.calls.some(([path, options]) => path.includes('/materials/') && options?.method === 'PATCH')).toBe(false);
    };

    async function pickMaterial(name) {
        const option = [...document.querySelectorAll('.rd2-combo-opt')].find((row) => row.textContent.includes(name));
        await act(async () => option.click());
    }

    it.each(['物料分配', '本工序物料'])('%s 加入自制半成品时带入已发布生产版本，并按 SN 绑码', async (source) => {
        const save = await mountBom([], undefined, [], [box]);
        if (source === '本工序物料') {
            await act(async () => button('工艺流程').click());
            await act(async () => container.querySelector('[data-node="step_a"]').click());
            await act(async () => button('本工序物料').click());
            await act(async () => button('添加到本工序').click());
        } else {
            await act(async () => button('添加物料').click());
        }
        expect(document.querySelector('.rd2-combo-opt').textContent).toContain('BOX · 自制半成品 · B2');
        await pickMaterial('控制箱');
        if (source === '本工序物料') await act(async () => button('物料分配').click());
        expect(container.querySelector('.rd2-mat-cell').textContent).toContain('自制半成品');
        expect(container.querySelector('input[aria-label="控制箱 物料版本"]').value).toBe('B2');
        expect(supply('控制箱').value).toBe('factory_bind');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([{
            id: 15, revision: 'B2', qty: '1', supply_mode: 'factory_bind', step_id: source === '本工序物料' ? 'step_a' : null,
        }]);
    });

    it('更换物料重算版本，保留同物料的手填版本，不沿用其他物料的版本', async () => {
        const save = await mountBom([{ id: 11, step_id: 'step_a', qty: '1', revision: 'P1', requires_line_sign: false }], undefined, [], [...materials, box, tank]);
        async function change(name) {
            await act(async () => container.querySelector('[title="点击更换物料"]').click());
            await pickMaterial(name);
            return container.querySelector(`input[aria-label="${name} 物料版本"]`);
        }
        const version = await change('控制箱');
        expect(version.value).toBe('B2');
        expect(container.querySelector('[aria-label="控制箱 产线签收"]').disabled).toBe(true);
        await enter(version, 'B1');
        expect((await change('控制箱')).value).toBe('B1');
        expect((await change('循环泵')).value).toBe('');
        expect(container.querySelector('[aria-label="循环泵 产线签收"]').getAttribute('aria-pressed')).toBe('true');
        expect((await change('控制箱')).value).toBe('B2');
        expect((await change('储液罐')).value).toBe('');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom[0]).toEqual({ id: 16, step_id: 'step_a', qty: '1', supply_mode: 'factory_bind' });
    });

    it('自制半成品按 SN 绑码时强制签收，批量关闭只影响允许免签的行', async () => {
        const save = await mountBom([
            { id: 15, step_id: 'step_a', qty: '1', requires_line_sign: false },
            { id: 11, step_id: 'step_a', qty: '1' },
            { id: 16, step_id: 'step_a', qty: '1', supply_mode: 'factory_bind', capture_mode: 'batch' },
        ], undefined, [], [...materials, box, tank]);
        const boxSign = () => container.querySelector('[aria-label="控制箱 产线签收"]');
        expect(boxSign().getAttribute('aria-pressed')).toBe('true');
        expect(boxSign().disabled).toBe(true);
        expect(boxSign().title).toContain('必须完成产线签收');
        await act(async () => container.querySelector('[aria-label="选择 控制箱"]').click());
        expect(button('关闭签收').disabled).toBe(true);
        await act(async () => container.querySelector('[aria-label="全选当前列表"]').click());
        await act(async () => button('关闭签收').click());
        expect(container.textContent).toContain('已关闭 2 项的产线签收，1 项未变更');
        await act(async () => button('工艺流程').click());
        await act(async () => container.querySelector('[data-node="step_a"]').click());
        await act(async () => button('本工序物料').click());
        expect(boxSign().disabled).toBe(true);
        expect(boxSign().getAttribute('aria-pressed')).toBe('true');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom.map((entry) => entry.requires_line_sign)).toEqual([undefined, false, false]);
    });

    it('从模板导入时采用自制件已发布版本，允许在草稿中调整版本', async () => {
        const save = await mountBom([], undefined, [{ material_id: 15, quantity_per_unit: 1, step_number: 1 }], [box]);
        await act(async () => button('从模板 BOM 导入明细').click());
        const version = container.querySelector('input[aria-label="控制箱 物料版本"]');
        expect(version.value).toBe('B2');
        await enter(version, 'B1');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom[0]).toMatchObject({ id: 15, revision: 'B1' });
    });

    it.each(['trial', 'erp'])('%s 按物料等级限制采集选项，同步默认供料方式并保留供应商随件', async (source) => {
        const erp = source === 'erp';
        const parts = materials.slice(0, 3);
        const erpRows = erp ? parts.map((part) => ({ ...part, key: part.code, qty: 1 })) : undefined;
        const bom = parts.map(({ id, code }) => ({
            ...(erp ? { key: code } : { id, qty: '1' }), step_id: 'step_a',
            ...(id === 11 && { supply_mode: 'factory_bind' }),
            ...(id === 12 && { supply_mode: 'supplier_provided', supplier_qty: '3' }),
        }));
        const save = await mountBom(bom, erpRows);
        const pump = capture('循环泵');
        expect(pump.value).toBe('');
        expect(pump.selectedOptions[0].textContent).toBe('跟随物料（当前：序列号）');
        expect(pump.querySelector('[value="serial"]').disabled).toBe(false);
        expect(capture('密封圈').querySelector('[value="serial"]').disabled).toBe(false);
        expect(capture('密封圈').querySelector('[value="serial"]').textContent).toBe('序列号 (SN) · 升主数据');
        expect(capture('密封圈').querySelector('[value="batch"]').disabled).toBe(false);
        expect(capture('胶带').querySelector('[value="serial"]').disabled).toBe(false);
        expect(capture('胶带').querySelector('[value="batch"]').disabled).toBe(false);
        expect(capture('胶带').querySelector('[value="batch"]').textContent).toBe('批次 · 升主数据');
        expect(capture('胶带').querySelector('[value="none"]').disabled).toBe(false);
        expect(container.textContent).toContain('物料：免追溯');
        expect(container.textContent).not.toContain('设为 SN');
        await selectControl(pump, 'batch');
        expect(supply('循环泵').value).toBe('factory_consumable');
        expect(pump.closest('td').textContent).toContain('物料：序列号');
        await selectControl(pump, '');
        expect(supply('循环泵').value).toBe('factory_bind');
        await selectControl(pump, 'none');
        await selectControl(capture('密封圈'), 'none');
        expect(supply('密封圈').value).toBe('supplier_provided');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { ...bom[0], capture_mode: 'none', supply_mode: 'factory_consumable' },
            { ...bom[1], capture_mode: 'none' }, bom[2],
        ]);
        expectNoMaterialPatch();
    });

    it.each(['trial', 'erp'])('%s 在工序抽屉改为批次后总表与一键归类均按采集要求供料', async (source) => {
        const erp = source === 'erp';
        const entry = { ...(erp ? { key: 'pump' } : { id: 11, qty: '1' }), step_id: 'step_a' };
        const save = await mountBom([entry], erp ? [{ key: 'pump', ...materials[0], qty: 1 }] : undefined);
        await act(async () => button('工艺流程').click());
        await act(async () => container.querySelector('[data-node="step_a"]').click());
        await act(async () => button('本工序物料').click());
        expect(supply('循环泵').value).toBe('factory_bind');
        await selectControl(capture('循环泵'), 'batch');
        expect(supply('循环泵').value).toBe('factory_consumable');
        await act(async () => button('物料分配').click());
        expect(capture('循环泵').value).toBe('batch');
        await act(async () => button('按物料属性一键归类').click());
        expect(supply('循环泵').value).toBe('factory_consumable');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([{ ...entry, capture_mode: 'batch', supply_mode: 'factory_consumable' }]);
        expectNoMaterialPatch();
    });

    it.each([
        ['step_a', { step: 'step_a', tab: 'mats' }],
        [null, { bom: 'all' }],
    ])('本地编辑清除服务端错误后，超限采集仍阻止发布并定位到物料 %s', (stepId, go) => {
        const row = { id: 12, step_id: stepId, qty: '1', capture_mode: 'serial' };
        const draft = { ...design, title: '已修改的草稿', bom: [row] };
        const issues = (current, readOnly = false) => computeRouteIssues(current, { materials }, [], readOnly)
            .filter((issue) => issue.t.includes('采集要求超过物料主数据等级'));
        expect(issues(draft)).toEqual([expect.objectContaining({ lv: 'err', go })]);
        expect(issues(draft, true)).toEqual([]);
        expect(issues({ ...draft, bom: [{ ...row, capture_mode: 'batch' }] })).toEqual([]);
    });

    it('更换试制物料会清除旧采集覆盖值并按新物料重新建议供料方式', async () => {
        const save = await mountBom([{ id: 12, step_id: 'step_a', qty: '1', capture_mode: 'none' }]);
        await act(async () => container.querySelector('[title="点击更换物料"]').click());
        const choice = [...document.querySelectorAll('.rd2-combo-opt')].find((row) => row.textContent.includes('循环泵'));
        await act(async () => choice.click());
        expect(capture('循环泵').value).toBe('');
        expect(supply('循环泵').value).toBe('factory_bind');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom[0]).not.toHaveProperty('capture_mode');
    });

    it('安装动作标签按有效采集等级展示批次件', async () => {
        const current = { ...design, steps: [{ ...design.steps[0], actions: [{ id: 'install', action_version_id: 5 }] }],
            bom: [{ id: 11, step_id: 'step_a', qty: '1', supply_mode: 'factory_bind', capture_mode: 'batch' }] };
        await mountEditor(undefined, () => ({ ...draftView, design: current, materials, actions: [{ id: 5, kind: 'material_bind' }] }));
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        expect(container.querySelector('.rd2-mat-chip .rd2-badge').textContent).toBe('批次');
    });

    it('主数据降级时警告已有草稿，改回跟随物料后不再提交采集覆盖值', async () => {
        const save = await mountBom([{ id: 12, step_id: 'step_a', qty: '1', capture_mode: 'serial' }]);
        const select = capture('密封圈');
        const warning = '已超过物料主数据等级，发布前请调整或升级物料主数据';
        expect(select.value).toBe('serial');
        expect(select.selectedOptions[0].disabled).toBe(false);
        expect(container.textContent).toContain(warning);
        expect(button('就地升级物料主数据')).toBeTruthy();
        await selectControl(select, '');
        expect(container.textContent).not.toContain(warning);
        expect(supply('密封圈').value).toBe('factory_consumable');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom[0]).not.toHaveProperty('capture_mode');
        expectNoMaterialPatch();
    });

    it('工艺中直接选择更高等级采集时原地弹窗预览影响，取消不改主数据，确认后升级并同步供料方式', async () => {
        const bom = [{ id: 12, step_id: 'step_a', qty: '1', supply_mode: 'factory_consumable' }];
        const current = { ...design, source: 'trial', bom };
        const save = vi.fn((body) => receipt(body, newerToken));
        const patchCalls = [];
        await mountEditor(
            save,
            () => ({ ...draftView, design: current, draft: { ...draftView.draft, design: current }, materials }),
            (path, body, method) => {
                if (path.endsWith('/materials/12/tracking-impact?to=serial')) {
                    return ok({
                        material_id: 12, from_type: 'batch', to_type: 'serial', changed: true, has_impact: true,
                        counts: { active_lots_count: 1, active_lots_qty: 5 },
                        items: [{ key: 'active_lots_count', label: '在库批次', count: 1, level: 'warning' }],
                    });
                }
                if (path.endsWith('/materials/12') && method === 'PATCH') {
                    patchCalls.push(body);
                    return ok({ ...materials[1], tracking_type: 'serial' });
                }
                throw new Error(`Unexpected ${method} ${path}`);
            },
        );
        await act(async () => button('物料分配').click());

        await selectControl(capture('密封圈'), 'serial');
        await act(async () => Promise.resolve());
        expect(document.body.textContent).toContain('提升物料追溯方式');
        expect(document.body.textContent).toContain('在库批次');
        expect(patchCalls).toHaveLength(0);

        await act(async () => button('取消', document.body).click());
        expect(patchCalls).toHaveLength(0);
        expect(capture('密封圈').value).toBe('');

        await selectControl(capture('密封圈'), 'serial');
        await act(async () => Promise.resolve());
        const modal = document.querySelector('dialog[open]');
        const checkbox = modal.querySelector('input[name="confirm_impact"]');
        await act(async () => checkbox.click());
        await act(async () => modal.querySelector('button[type="submit"]').click());
        await act(async () => Promise.resolve());

        expect(patchCalls).toEqual([{ tracking_type: 'serial', tracking_reason: '', confirm_impact: true }]);
        expect(capture('密封圈').value).toBe('serial');
        expect(capture('密封圈').closest('td').textContent).toContain('物料：序列号');
        expect(supply('密封圈').value).toBe('factory_bind');
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom[0]).toMatchObject({ id: 12, capture_mode: 'serial', supply_mode: 'factory_bind' });
    });

    it.each(['trial', 'erp'])('%s 已发布路线按冻结行和工序展示采集要求，不受最新 ERP 清单影响', async (source) => {
        const published = {
            ...design, source, bom: [
                { id: 11, code: 'PUMP', qty: '1', step: 1, capture_mode: 'batch', supply_mode: 'factory_consumable' },
                { id: 12, code: 'SEAL', qty: '1', step: 1 },
                { id: 15, code: 'BOX', qty: '1', step: 1, capture_mode: 'serial', requires_line_sign: false },
            ],
        };
        await mountEditor(undefined, () => ({
            ...draftView, selected_version: 1, versions: [{ version: 1 }], materials: [...materials, box],
            design: { ...design, source }, published, inspection: { valid: true, frozen: published },
            erp_rows: [{ ...materials[2], key: 'tape', qty: 1 }],
        }));
        await act(async () => button('物料分配').click());
        expect(capture('循环泵').disabled).toBe(true);
        expect(container.querySelector('[aria-label="控制箱 产线签收"]').getAttribute('aria-pressed')).toBe('false');
        expect(capture('循环泵').value).toBe('batch');
        expect(supply('循环泵').value).toBe('factory_consumable');
        expect(capture('密封圈').value).toBe('');
        expect(supply('密封圈').value).toBe('factory_bind');
        expect(capture('胶带')).toBeNull();
        expect(container.textContent).not.toContain('需更高等级采集');
        await act(async () => button('工艺流程').click());
        await act(async () => container.querySelector('[data-node="step_a"]').click());
        await act(async () => button('本工序物料').click());
        expect(capture('循环泵').disabled).toBe(true);
        expect(capture('循环泵').value).toBe('batch');
        expectNoMaterialPatch();
    });

    it('试制一键归类保留工序、版本和随件数量，保存时写入明确的绑码方式', async () => {
        const supplier = { id: 13, qty: '0', supplier_qty: '4', step_id: 'step_a', supply_mode: 'supplier_provided' };
        const legacy = { id: 14, qty: '1', step_id: 'step_a', supply_mode: 'factory_consumable' };
        const save = await mountBom([
            { id: 11, qty: '1', revision: 'A', step_id: 'step_a', supply_mode: 'factory_consumable', supplier_qty: '3' },
            { id: 12, qty: '2', step_id: 'step_a', supply_mode: 'factory_bind' }, supplier, legacy,
        ]);
        await act(async () => button('按物料属性一键归类').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { id: 11, qty: '1', revision: 'A', step_id: 'step_a', supply_mode: 'factory_bind' },
            { id: 12, qty: '2', step_id: 'step_a', supply_mode: 'factory_consumable' }, supplier, legacy,
        ]);
    });

    it('ERP 一键归类优先采用模板显式预设，未设预设的行再按追溯属性归类', async () => {
        const presetRows = [
            { key: 'pump', ...materials[0], qty: 1, template_supply_mode: 'supplier_provided' },
            { key: 'seal', ...materials[1], qty: 2, template_supply_mode: 'factory_bind' },
            { key: 'tape', ...materials[2], qty: 3, template_supply_mode: null },
        ];
        const save = await mountBom([
            { key: 'pump', step_id: 'step_a', requires_line_sign: false },
            { key: 'seal', step_id: 'step_a', supply_mode: 'factory_consumable', requires_line_sign: false },
        ], presetRows);
        await act(async () => button('按物料属性一键归类').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.bom).toEqual([
            { key: 'pump', step_id: 'step_a', supply_mode: 'supplier_provided' },
            { key: 'seal', step_id: 'step_a', requires_line_sign: false, supply_mode: 'factory_bind' },
            { key: 'tape', step_id: null, supply_mode: 'factory_consumable' },
        ]);
    });

    it('已有 ERP 快照时禁止切为试制', async () => {
        const presetRows = [{ key: 'pump', ...materials[0], qty: 1 }];
        const save = await mountBom([], presetRows);
        await act(async () => button('基础与终检').click());
        expect(field('BOM 来源').querySelector('option[value="trial"]').disabled).toBe(true);
        await selectControl(field('BOM 来源'), 'trial');
        expect(field('BOM 来源').value).toBe('erp');
        expect(button('保存草稿').disabled).toBe(true);
        expect(save).not.toHaveBeenCalled();
    });

    it('空试制清单可导入模板用量、匹配工序与生效方式，不静默舍入并支持批量指派', async () => {
        const save = await mountBom([], undefined, [
            { material_id: 11, quantity_per_unit: '1.0001', step_number: '1', supply_mode: null, effective_supply_mode: 'factory_bind' },
            { material_id: 12, quantity_per_unit: '2.5000', step_number: 88, supply_mode: null, effective_supply_mode: 'factory_consumable' },
            { material_id: 13, quantity_per_unit: 3, step_number: null, supply_mode: 'supplier_provided', effective_supply_mode: 'supplier_provided' },
        ]);
        await act(async () => button('从模板 BOM 导入明细').click());
        expect(container.textContent).toContain('最多 3 位小数');
        const qtyInput = container.querySelector('input[aria-label="循环泵 单台用量"]');
        await enter(qtyInput, '1.001');
        expect(container.textContent).not.toContain('最多 3 位小数');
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
    it('画布拖动 NG 到新目标、删除并行边后仅保留有效路径上的联动重检工序', async () => {
        const save = vi.fn((body) => receipt(body, newerToken));
        const steps = ['start', 'fit', 'left', 'right', 'test'].map((id, index) => ({
            id, name: id, number: index + 1, actions: [],
        }));
        steps[4].actions = [{ id: 'test_action', action_version_id: 4 }];
        steps[4].failure_routing = {
            mode: 'route_back', target_step_id: 'start', allow_concession: true,
            cascade_recheck_step_ids: ['start', 'fit', 'left', 'right', 'test'],
        };
        const edges = [
            { from: 'start', to: 'fit' }, { from: 'fit', to: 'left' }, { from: 'fit', to: 'right' },
            { from: 'left', to: 'test' }, { from: 'right', to: 'test' },
        ];
        const current = { ...design, steps, graph: { edges } };
        await mountEditor(save, () => ({
            ...draftView, design: current, draft: { ...draftView.draft, design: current }, actions: [{ id: 4, kind: 'check_item' }],
        }));
        const hit = document.elementFromPoint;
        document.elementFromPoint = () => container.querySelector('[data-node="fit"]');
        try {
            const port = container.querySelector('[aria-label="设置 test 的 NG 返修流向"]');
            await act(async () => {
                port.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
                document.dispatchEvent(new MouseEvent('mousemove', { clientX: 20, clientY: 20 }));
                document.dispatchEvent(new MouseEvent('mouseup', { clientX: 20, clientY: 20 }));
            });
        } finally {
            document.elementFromPoint = hit;
        }
        expect(container.querySelector('[aria-label="test NG回退 → fit"]')).not.toBeNull();
        await act(async () => container.querySelector('[aria-label="right → test"]').dispatchEvent(new MouseEvent('mousedown', { bubbles: true })));
        await act(async () => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Delete' })));
        await act(async () => button('保存草稿').click());
        const saved = save.mock.calls[0][0].design;
        expect(saved.graph.edges).toEqual(edges.slice(0, -1));
        expect(saved.steps[4].failure_routing).toEqual({
            mode: 'route_back', target_step_id: 'fit', allow_concession: true, cascade_recheck_step_ids: ['fit', 'left', 'test'],
        });
    });

    it.each(['side', 'missing'])('旧草稿中失效的重检项 %s 可直接清理保存，保留返修目标和检验工序自身', async (invalid) => {
        const current = { ...design, steps: [
            { id: 'fit', name: '装配', number: 1 }, { id: 'side', name: '支线', number: 2 },
            { id: 'test', name: '终检', number: 3, actions: [{ id: 'test_action', action_version_id: 4 }], failure_routing: {
                mode: 'route_back', target_step_id: 'fit', cascade_recheck_step_ids: ['fit', invalid, 'test'],
            } },
        ], graph: { edges: [{ from: 'fit', to: 'test' }, { from: 'side', to: 'test' }] } };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({
            ...draftView, design: current, draft: { ...draftView.draft, design: current }, actions: [{ id: 4, kind: 'check_item' }],
        }));
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.steps[2].failure_routing.cascade_recheck_step_ids).toEqual(['fit', 'test']);
    });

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
        await act(async () => button('基础与终检').click());

        const optCode = field('选配项代码');
        await enter(optCode, 'paint');
        await act(async () => optCode.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));
        const valCode = container.querySelector('input[aria-label="选配值代码"]');
        await enter(valCode, 'red');
        await act(async () => valCode.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));

        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.graph.conditions).toEqual([
            { step_id: 'step_a', match: 'any', rules: [
                { option: 'paint', equals: 'red', operator: 'neq' }, { option: 'paint', equals: 'no', operator: 'eq' }, rules[2],
            ] }, { step_id: 'step_b', option: 'paint', equals: 'red' },
        ]);
        await act(async () => container.querySelector('button[title="删除选配值"]').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[1][0].design.graph.conditions).toEqual([
            { step_id: 'step_a', match: 'any', rules: [{ option: 'paint', equals: 'no', operator: 'eq' }, rules[2]] },
        ]);
        await act(async () => button('删除选配项').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[2][0].design.graph.conditions).toEqual([{ step_id: 'step_a', match: 'any', rules: [rules[2]] }]);
    });

    it('可移除没有对应选配项的条件，删除工序弹出影响分析并自动桥接', async () => {
        const current = { ...design, graph: { conditions: [{ step_id: 'step_a', option: 'old', equals: 'yes' }] } };
        const save = vi.fn((body) => receipt(body, newerToken));
        await mountEditor(save, () => ({ ...draftView, design: current }));
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        await act(async () => button('基础与工位').click());
        await act(async () => button('移除此条件').click());
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.graph.conditions).toEqual([]);
        await act(async () => container.querySelector('button[aria-label="删除工序"]').click());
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

        // Report count in Actions tab
        const reportInput = container.querySelector('.rd-inspector input[type="number"]');
        await enter(reportInput, '');
        expect(reportInput.value).toBe('');
        await enter(reportInput, '3');

        // Failure routing & rework in Basic tab
        await act(async () => button('基础与工位').click());
        expect([...field('NG 返修目标工序').options].map((row) => row.value)).toEqual(['', 'fit']);
        await selectControl(field('返工后复测的返工工序'), 'fit');
        await selectControl(field('NG 触发后处置路由'), 'direct_recheck');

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
    const torque = { id: 'torque', label: '扭矩', type: 'numeric', unit: 'N·m', min: '6', max: '7', precision: 1 };

    it('数值检验项切换为合格判定时移除单位和数值配置', async () => {
        const onChange = vi.fn();
        await act(async () => root.render(<InspectionSheetBuilder value={{ items: [torque] }} onChange={onChange} />));
        await selectControl(field('检验项类型'), 'boolean');
        expect(onChange.mock.lastCall[0].items[0]).toStrictEqual({ id: 'torque', label: '扭矩', type: 'boolean' });
    });

    it('调整上下限不会自动清空标称值与公差，确认清除后保留上下限和单位', async () => {
        const item = { ...torque, nominal: '30', tolerance: '2' };
        let updated;
        function Sheet() {
            const [value, setValue] = useState({ items: [{ ...item, max: '32' }] });
            return <InspectionSheetBuilder value={value} onChange={(next) => { updated = next; setValue(next); }} />;
        }
        await act(async () => root.render(<Sheet />));
        expect(container.querySelector('[role="alert"]')).toBeNull();
        await enter(field('上限'), '7');
        expect(updated.items[0]).toStrictEqual(item);
        const alert = container.querySelector('[role="alert"]');
        expect(alert.textContent).toContain('标称值超出当前上下限范围');
        await act(async () => button('清除标称值与公差', alert).click());
        expect(updated.items[0]).toStrictEqual(torque);
        expect(field('标称值（可选）').value).toBe('');
        expect(field('公差 ±（可选）').value).toBe('');
        expect(container.querySelector('[role="alert"]')).toBeNull();
    });

    it.each([
        [{ nominal: '6.000000' }, false],
        [{ nominal: '6', min_inclusive: false }, true],
        [{ nominal: '7' }, false],
        [{ nominal: '7', max_inclusive: false }, true],
        [{ nominal: '7.000001' }, true],
        [{ nominal: '' }, false],
        [{ nominal: '30x' }, false],
    ])('只读检验项按上下限判断标称值且不提供清除操作 %j', async (values, conflict) => {
        await act(async () => root.render(<InspectionSheetBuilder readOnly value={{ items: [{ ...torque, ...values }] }} />));
        expect(Boolean(container.querySelector('[role="alert"]'))).toBe(conflict);
        expect(container.querySelector('[role="alert"] button')).toBeNull();
    });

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
        let updated;
        function Sheet() {
            const [value, setValue] = useState({});
            return <InspectionSheetBuilder value={value} presets={[{ id: 'water_refill_unit', name: preset.title, parameters: preset }]}
                onChange={(next) => { updated = next; setValue(next); }} />;
        }
        await act(async () => root.render(<Sheet />));
        await act(async () => button('载入「补水单元安装」样板').click());
        expect(field('检验表标题').value).toBe('补水单元安装');
        expect(field('下限').value).toBe('18.000000');
        await act(async () => container.querySelector('[aria-label="下移检验项 1"]').click());
        await enter(field('上限'), '23.000001');
        expect(updated.items.map(({ id }) => id)).toEqual(['screw_2', 'screw_1', 'screw_3', 'screw_4', 'sensor']);
        expect(updated.items[0]).toMatchObject({ min: '18.000000', max: '23.000001', precision: 1 });
    });
});

describe('作业指导图片', () => {
    const photo = (id) => ({ id, caption: `示意图 ${id}`, download_url: `/sop/${id}`, thumb_url: `/sop/${id}?thumb=1` });
    const removeButtons = (scope) => [...scope.querySelectorAll('button')].filter((entry) => entry.textContent.trim() === '移除');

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
        const active = [...container.querySelectorAll('img')].filter((img) => !img.closest('details'));
        expect(active.map((img) => img.getAttribute('src'))).toEqual(ids.map((id) => (id === 20 ? '/sop/20' : photo(id).thumb_url)));
    });

    it('移除只修改草稿引用，可以从本工序历史中重新关联，不发送删除请求', async () => {
        const fetcher = vi.fn(async () => ok([photo(12)]));
        vi.stubGlobal('fetch', fetcher);
        await act(async () => root.render(<Editor />));
        await act(async () => button('移除').click());
        expect(removeButtons(container)).toHaveLength(0);
        expect(container.querySelector('details img').alt).toBe('示意图 12');
        await act(async () => button('关联本工序').click());
        expect(removeButtons(container)).toHaveLength(1);
        expect(container.querySelector('details')).toBeNull();
        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it('刚上传的图片移除后撤销，缩略图和草稿编号均完整恢复', async () => {
        const fetcher = await mountEditor();
        const save = vi.fn((body) => receipt(body, newerToken));
        fetcher.mockImplementation(async (path, { method, body }) => {
            if (method === 'POST' && path === url + '/sop-media') return ok(photo(18));
            if (method === 'PUT' && path === url + '/draft') return save(JSON.parse(body));
            throw new Error('非预期的图片请求');
        });
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        await act(async () => button('SOP 与工装').click());
        const input = container.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['x'], 'step.png', { type: 'image/png' })] });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        const section = input.closest('.rd-box');
        await act(async () => button('移除', section).click());
        expect(removeButtons(section)).toHaveLength(0);
        await act(async () => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true })));
        expect(removeButtons(section)).toHaveLength(1);
        expect(section.querySelector('img').getAttribute('src')).toBe(photo(18).thumb_url);
        await act(async () => button('保存草稿').click());
        expect(save.mock.calls[0][0].design.steps[0].sop_media_ids).toEqual([18]);
        expect(fetcher.mock.calls.filter(([path]) => path.includes('/sop-media'))).toHaveLength(1);
    });

    it('抽屉内快速连续移除到最后一张，撤销仅恢复最后一张，无需重新请求', async () => {
        const local = { ...design, steps: [{ ...design.steps[0], sop_media_ids: [12, 13, 14] }] };
        const fetcher = await mountEditor(undefined, () => ({ ...draftView, design: local, draft: { token: initialToken, design: local } }));
        const reads = [];
        fetcher.mockImplementation(async (path) => {
            const ids = new URL(path, location.origin).searchParams.getAll('media_ids[]').map(Number);
            reads.push(ids);
            return ok(ids.map(photo));
        });
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        await act(async () => button('SOP 与工装').click());
        const section = container.querySelector('img[alt="示意图 12"]').closest('.rd-box');
        const buttons = removeButtons(section);
        expect(buttons).toHaveLength(3);
        act(() => buttons.forEach((entry) => entry.click()));
        expect(removeButtons(section)).toHaveLength(0);
        await act(async () => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'z', ctrlKey: true })));
        expect(reads).toEqual([[12, 13, 14]]);
        expect(fetcher.mock.calls.some(([, options]) => options.method === 'DELETE')).toBe(false);
        expect(removeButtons(section)).toHaveLength(1);
        expect(section.querySelector('img').alt).toBe('示意图 14');
    });
});

describe('draft save governance', () => {
    it('保留服务端中文错误并支持按需新建草稿校验', async () => {
        await mountEditor(() => Response.json({ code: 'STATE_CONFLICT', message: '产品版本关联的工艺模板已变更，请刷新后重试。' }, { status: 409 }));
        await act(async () => button('基础与终检').click());
        await enter(field('路线名称'), '修改');
        await act(async () => button('保存草稿').click());
        expect(container.textContent).toContain('产品版本关联的工艺模板已变更，请刷新后重试。');
    });

    it.each([['draft', true, { is_active: true }], ['released', true, null], ['released', false, { is_active: true }]])(
        '新建草稿校验版本、模板和产品状态 %s %s %s', async (lifecycle_status, is_active, template) => {
            await mountEditor(undefined, () => ({
                ...draftView, draft: null, design: null, template,
                product: { ...draftView.product, is_active }, revision: { ...draftView.revision, lifecycle_status },
            }));
            expect(button('新建草稿').disabled).toBe(true);
            expect(button('新建草稿').title).toBeTruthy();
        },
    );

    it('套用蓝图请求期间不允许关闭弹窗，过期草稿在弹窗内展示错误并停止重试', async () => {
        let respond;
        await mountEditor(undefined, undefined, () => new Promise((resolve) => { respond = resolve; }));
        await act(async () => container.querySelector('button[aria-label="更多操作"]').click());
        await act(async () => button('套用工艺蓝图').click());
        const modal = container.querySelector('dialog[open]');
        await act(async () => button('确认套用并重载草稿').click());
        expect(modal.querySelector('button[aria-label="关闭"]').disabled).toBe(true);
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
        await mountEditor(save);
        await act(async () => button('基础与终检').click());
        await enter(field('路线名称'), '本地未保存的工艺路线');
        await act(async () => button('保存草稿').click());
        expect(field('路线名称').value).toBe('本地未保存的工艺路线');
        expect(container.querySelector('[role=alert]').textContent).toContain('草稿版本已变化');
        expect(button('重新加载最新草稿').disabled).toBe(false);
    });

    it('queues a second save until the first receipt supplies the next draft token', async () => {
        const transactions = [];
        await mountEditor((body) => new Promise((resolve) => transactions.push({ body, resolve })));
        await act(async () => button('基础与终检').click());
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

        await act(async () => second.resolve(receipt(second.body, latestToken)));
        expect(transactions).toHaveLength(2);
        expect(container.textContent).not.toContain('有未保存的更改');
    });

    it('supports full-screen inspection presets, Excel import, blueprint application, and quick-fix material_bind', async () => {
        const appliedBlueprintDesign = {
            title: 'CDU 标准蓝图', doc_code: 'SOP-CDU-STD', doc_revision: 'A0', end_mode: 'standard', source: 'trial',
            general_standards: '穿戴绝缘手套',
            steps: [{
                id: 'step_a', name: '高压绝缘测试', number: 10, stage: 'online', join_mode: 'all', min_operators: 2,
                ppe: ['绝缘手套'], failure_routing: { mode: 'route_back', target_step_id: 'step_a', allow_concession: true },
            }],
            bom: [], fqc: [],
        };
        let currentView = {
            ...draftView,
            inspection_presets: [{
                id: 'electrical_safety_cdu', name: '安规耐压与绝缘测试',
                parameters: {
                    title: '安规耐压与绝缘测试', sign_policy: 'both', supervisor_sign: true,
                    items: [{ id: 'insul', label: '绝缘电阻', type: 'numeric', min: '2.0', min_inclusive: false, precision: 2, unit: 'MΩ', required: true, ipqc_verify: true, photo_policy: 'none' }],
                },
            }],
            actions: [
                { id: 4, kind: 'inspection_sheet', name: '过程检验表', version: 1, parameters: { title: '过程检验表', items: [] } },
                { id: 5, kind: 'material_bind', name: '物料扫码安装', version: 1 },
            ],
            materials: [{ id: 55, code: 'PUMP-01', name: '循环泵', tracking_type: 'serial' }],
            design: { ...design, bom: [{ id: 55, qty: '1', step_id: 'step_a', supply_mode: 'factory_bind' }] },
        };
        const fetcher = vi.fn(async (path, options = {}) => {
            if (path === '/api/mes/v1/me') return ok(session);
            if ((path === url || path === url + '?version=0') && !options.method) return ok(currentView);
            if (path === '/api/mes/v1/engineering/import/inspection-excel') {
                return ok({ summary: { sheet_count: 1 }, sheets: [{ name: '水路巡检', item_count: 1, drafts: [{ step_name: '安装', parameters: { title: 'Excel导入检验表', sign_policy: 'self', items: [{ id: 'tight', label: '卡箍紧固', type: 'boolean', required: true, photo_policy: 'none' }] } }] }] });
            }
            if (path === '/api/mes/v1/engineering/route-blueprints') return ok([{ id: 'cdu_125_full', name: '1.25MW 蓝图', step_count: 1, summary: '标准整机' }]);
            if (path === url + '/apply-blueprint') {
                currentView = { ...draftView, design: appliedBlueprintDesign, draft: { token: newerToken, design: appliedBlueprintDesign }, draft_token: newerToken };
                return ok(currentView);
            }
            throw new Error('Unexpected request ' + path);
        });
        vi.stubGlobal('fetch', fetcher);
        const renderEditor = () => act(async () => root.render(
            <MemoryRouter initialEntries={['/engineering/routes/34']}>
                <AuthProvider><Routes><Route path="/engineering/routes/:revisionId?" element={<RouteDesignerPage />} /></Routes></AuthProvider>
            </MemoryRouter>,
        ));
        await renderEditor();

        // Open step drawer -> sees missing material_bind warning -> click 一键补加
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        expect(container.textContent).toContain('一键补加');
        await act(async () => button('一键补加').click());
        expect(container.textContent).toContain('物料扫码安装');

        // Add inspection sheet via Action Picker -> full-screen editor opens -> load preset
        await act(async () => button('添加动作').click());
        await act(async () => button('过程检验表', container.querySelector('.rd2-modal')).click());
        await act(async () => { await new Promise((r) => setTimeout(r, 150)); });
        const presetSel = container.querySelector('select[aria-label="载入巡检样板"]');
        await selectControl(presetSel, 'electrical_safety_cdu');
        await renderEditor();
        expect(container.querySelector('input[placeholder="过程检验表标题"]').value).toBe('安规耐压与绝缘测试');
        await act(async () => button('完成').click());
        expect(container.textContent).toContain('安规耐压与绝缘测试');

        // Excel import from floating canvas toolbar
        await act(async () => button('导入 Excel').click());
        const importModal = [...container.querySelectorAll('dialog[open]')].find((d) => d.querySelector('input[type="file"]'));
        const fileInput = importModal.querySelector('input[type="file"]');
        Object.defineProperty(fileInput, 'files', { value: [new File(['xlsx'], 'inspect.xlsx')] });
        await act(async () => fileInput.dispatchEvent(new Event('change', { bubbles: true })));
        await act(async () => importModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await act(async () => button('应用到当前草稿', importModal).click());
        await act(async () => importModal.querySelector('button[aria-label="关闭"]').click());

        // Apply blueprint via More menu
        await act(async () => container.querySelector('button[aria-label="更多操作"]').click());
        await act(async () => button('套用工艺蓝图').click());
        const bpModal = [...container.querySelectorAll('dialog[open]')].at(-1);
        await act(async () => button('确认套用并重载草稿', bpModal).click());
        await act(async () => button('放弃并继续').click());
        expect(container.textContent).toContain('≥2人协同');
        await act(async () => button('基础与终检').click());
        expect(field('SOP 文件编号').value).toBe('SOP-CDU-STD');
    });
});
