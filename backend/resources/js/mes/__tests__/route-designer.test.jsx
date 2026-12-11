// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import InspectionSheetBuilder from '../pages/engineering/InspectionSheetBuilder.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';
import { connectionProblem, normalizeDesign } from '../pages/engineering/routeGraphHelper.js';
import { AuthProvider } from '../lib/auth.jsx';

const url = '/api/mes/v1/engineering/routes/34';
const operationTemplatesUrl = '/api/mes/v1/engineering/operation-templates';
const initialToken = '01JZ0000000000000000000001';
const newerToken = '01JZ0000000000000000000002';
const olderToken = '01JZ0000000000000000000003';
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

async function mountEditor(fetchDraft, readDraft = () => draftView, readPreset, mutate, permissions = session.permissions) {
    const fetcher = vi.fn(async (path, options) => {
        if (path === '/api/mes/v1/me') return ok({ ...session, permissions });
        if (path === url && !options.method) return ok(await readDraft());
        if (path === '/api/mes/v1/engineering/inspection-presets') return ok(await readPreset());
        if (path === url + '/draft' && options.method === 'PUT') return fetchDraft(JSON.parse(options.body));
        if ([url + '/publish', url + '/approve'].includes(path) && options.method === 'POST') return mutate(path);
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
    await mountEditor(undefined, () => ({ ...draftView, inspection: { valid: true, may_publish: true, may_approve: true } }), undefined,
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
        const fetcher = await mountEditor(undefined, readDraft, undefined, () => ok({ id: 101, deleted: true }));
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
        await mountEditor(undefined, readDraft, undefined, () => Response.json({ ok: false, code }, { status }));

        await act(async () => firstDelete().click());
        await act(async () => button('删除模板').click());

        expect(templateNames()).toEqual(remaining);
        expect(container.querySelector('[role="alert"]').textContent).toContain(message);
    });
});

describe('route graph', () => {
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
            return <InspectionSheetBuilder value={value} onChange={(next) => { updated = next; setValue(next); }} />;
        }
        await act(async () => root.render(<Sheet />));
        await act(async () => button('载入「补水单元安装」样板').click());
        expect(fetcher.mock.calls[0][0]).toBe('/api/mes/v1/engineering/inspection-presets');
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

describe('draft save governance', () => {
    it.each(['preset-first', 'refresh-first'])('keeps a pending preset when %s starts the request', async (ordering) => {
        const action = { id: 'water', action_version_id: 4 };
        const local = { ...design, steps: [{ ...design.steps[0], actions: [action] }] };
        const view = { ...draftView, design: local, actions: [{ id: 4, kind: 'inspection_sheet', parameters: { title: '初始检验表' } }] };
        let refreshDone;
        let presetDone;
        const refresh = new Promise((resolve) => { refreshDone = resolve; });
        const preset = new Promise((resolve) => { presetDone = resolve; });
        let reads = 0;
        await mountEditor(undefined, () => reads++ === 0 ? view : refresh, () => preset);
        await act(async () => container.querySelector('[aria-label="工序 安装"]').click());
        const startPreset = () => button('载入「补水单元安装」样板').click();
        const startRefresh = () => window.dispatchEvent(new Event('focus'));
        await act(async () => ordering === 'preset-first' ? startPreset() : startRefresh());
        await act(async () => ordering === 'preset-first' ? startRefresh() : startPreset());
        expect(reads).toBe(2);

        const finishPreset = () => presetDone([{ id: 'water_refill_unit', parameters: { title: '补水单元安装', items: [] } }]);
        const finishRefresh = () => refreshDone({ ...view, draft_token: newerToken, design: { ...local, title: '远端草稿' } });
        await act(async () => ordering === 'preset-first' ? finishRefresh() : finishPreset());
        await act(async () => ordering === 'preset-first' ? finishPreset() : finishRefresh());
        expect(field('检验表标题').value).toBe('补水单元安装');
        expect(field('路线名称').value).toBe(design.title);
        expect(container.textContent).toContain('未保存修改');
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

    it('ignores an older request receipt arriving after a newer save', async () => {
        const transactions = [];
        await mountEditor((body) => new Promise((resolve) => transactions.push({ body, resolve })));
        await enter(field('路线名称'), '第一次提交');
        await act(async () => button('保存草稿').click());
        await enter(field('路线名称'), '第二次提交');
        await act(async () => button('保存草稿').click());
        expect(transactions).toHaveLength(2);
        const [older, newer] = transactions;
        expect(newer.body.request_id).not.toBe(older.body.request_id);
        await act(async () => newer.resolve(receipt(newer.body, newerToken)));
        expect(container.textContent).not.toContain('未保存修改');
        await enter(field('路线名称'), '保存后继续编辑');
        await act(async () => older.resolve(receipt(older.body, olderToken)));
        expect(field('路线名称').value).toBe('保存后继续编辑');
        expect(container.textContent).toContain('未保存修改');
        await act(async () => button('保存草稿').click());
        const latest = transactions[2];
        expect(latest.body).toMatchObject({ token: newerToken, design: { title: '保存后继续编辑' } });
        await act(async () => latest.resolve(receipt(latest.body, olderToken)));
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
            actions: [{ id: 4, kind: 'inspection_sheet', name: '过程检验表', parameters: { title: '过程检验表', items: [] } }],
            materials: [{ id: 55, code: 'PUMP-01', name: '循环泵', revision: 'A' }],
        };
        const fetcher = vi.fn(async (path, options = {}) => {
            if (path === '/api/mes/v1/me') return ok(session);
            if ((path === url || path === url + '?version=0') && !options.method) return ok(currentView);
            if (path === '/api/mes/v1/engineering/inspection-presets') {
                return ok([{ id: 'electrical_safety_cdu', name: '安规耐压与绝缘测试', parameters: {
                    title: '安规耐压与绝缘测试', sign_policy: 'both', supervisor_sign: true,
                    items: [{ id: 'insul', label: '绝缘电阻', type: 'numeric', min: '2.0', min_inclusive: false, precision: 2, unit: 'MΩ', required: true, ipqc_verify: true, photo_policy: 'none', sign_policy: 'none' }],
                } }]);
            }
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
        expect(container.textContent).toContain('安规耐压与绝缘测试');
        expect([...container.querySelectorAll('label')].find((el) => el.textContent.includes('需主管三级签认'))?.querySelector('input')?.checked).toBe(true);

        await act(async () => button('导入 Excel').click());
        const importModal = container.querySelector('dialog[open]');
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
        expect(field('SOP 文件编号').value).toBe('SOP-CDU-STD');
        expect(container.textContent).toContain('≥2人协同');
    });
});
