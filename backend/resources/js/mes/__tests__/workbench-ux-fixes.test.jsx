// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import ExcelImportModal from '../pages/engineering/ExcelImportModal.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';
import RouteSopMediaSection from '../pages/engineering/RouteSopMediaSection.jsx';
import OrderTravelerPage from '../pages/orders/OrderTravelerPage.jsx';
import WorkerEditor from '../pages/settings/WorkerEditor.jsx';

const ok = (data) => Response.json({ ok: true, data });
const step = { id: 'install', name: '安装', number: 10, actions: [] };
const design = { title: '装配工艺', source: 'trial', steps: [step], bom: [], fqc: [] };
const methods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    for (const method of ['showModal', 'close']) {
        if (methods[method]) Object.defineProperty(HTMLDialogElement.prototype, method, methods[method]);
        else delete HTMLDialogElement.prototype[method];
    }
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

const button = (text) => [...container.querySelectorAll('button')].find((entry) => entry.textContent.trim() === text);
const field = (label) => [...container.querySelectorAll('label')].find((entry) => entry.textContent.trim() === label).control;
const click = (text) => act(async () => { button(text).click(); });
const change = (input, value) => act(async () => {
    Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value').set.call(input, value);
    input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
});

it('已开通工作台登录的工人由本人设置签名 PIN，管理员仍可清除现有签名 PIN', async () => {
    const worker = { user_id: 12, employee_code: 'G012', name: '王师傅', workbench_login_enabled: true, has_pin: true,
        can_operate_station: true, can_material_sign: false };
    const fetcher = vi.fn(async () => ok({}));
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(<WorkerEditor worker={worker} canManage lines={[]} crafts={[]}
        onSaved={vi.fn()} onChanged={vi.fn()} onClose={vi.fn()} />));
    expect(container.querySelector('input[name="pin"]')).toBeNull();
    expect(container.textContent).toContain('已开通工作台登录的账号请由本人前往「账号安全」设置签名 PIN');
    await act(async () => container.querySelector('input[name="clear_pin"]').click());
    await click('保存工人资料');
    expect(fetcher).toHaveBeenCalledExactlyOnceWith('/api/mes/v1/settings/workers/12', expect.objectContaining({
        method: 'PATCH', body: JSON.stringify({ clear_pin: true }),
    }));
});

async function preview(current, data, sheet, picking = false) {
    const apply = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async () => ok({ sheets: [{ name: '总装', ...sheet }] })));
    await act(async () => root.render(<ExcelImportModal open design={current} data={data} onApply={apply} onClose={vi.fn()} />));
    if (picking) await click('领料清单 (.xlsx)');
    const input = container.querySelector('input[type="file"]');
    Object.defineProperty(input, 'files', { value: [new File(['xlsx'], '工艺.xlsx')] });
    await act(async () => { input.dispatchEvent(new Event('change', { bubbles: true })); });
    await act(async () => { input.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); });
    return apply;
}

it('按导入顺序将巡检动作放在首个完工动作之前，保留前置动作', async () => {
    const actions = [{ id: 3, kind: 'finish_step' }, { id: 4, kind: 'finish_step' }, { id: 5, kind: 'inspection_sheet' }];
    const current = { ...design, steps: [{ ...step, actions: [1, 2, 4].map((action_version_id) => ({ action_version_id })) }] };
    const drafts = ['接线检查', '通电检查'].map((title) => ({ step_name: '安装', parameters: { title } }));
    const apply = await preview(current, { actions }, { drafts, item_count: 2 });
    await click('应用到当前草稿');
    const result = apply.mock.calls[0][0](current).steps[0].actions;
    expect(result.map((row) => row.action_version_id)).toEqual([1, 2, 5, 5, 4]);
    expect(result.slice(2, 4).map((row) => row.parameters.title)).toEqual(['接线检查', '通电检查']);
    expect(current.steps[0].actions).toHaveLength(3);
});

it.each(['erp', 'trial'])('从 %s 来源导入领料清单，同一物料和工序变更供料方式后仍只有一行', async (source) => {
    const erp = source === 'erp';
    const original = { id: 8, step_id: 'install', revision: 'B', qty: '1' };
    const current = { ...design, source, bom: erp ? [{ key: 'erp-1', step_id: 'install' }] : [original, original] };
    const row = { material_code: 'A1', step_name: '安装', qty: 2 };
    const items = [row, { ...row, qty: 4 }, { ...row, supply_mode: 'supplier_provided', supplier_qty: 3 },
        { ...row, step_name: '' }, { material_code: '未知物料' }];
    const apply = await preview(current, { materials: [{ id: 8, code: 'A1' }] }, { items, item_count: items.length }, true);
    const label = '应用到当前草稿';
    expect(button(label).disabled).toBe(erp);
    if (erp) {
        expect(container.textContent).toContain('当前路线使用 ERP BOM，导入将切换为试制 BOM');
        await click(label);
        expect(apply).not.toHaveBeenCalled();
        await act(async () => field('确认将本路线物料来源切换为试制 BOM').click());
    }
    await click(label);
    const result = apply.mock.calls[0][0](current);
    expect(result.source).toBe('trial');
    expect(result.bom).toEqual([
        { id: 8, step_id: 'install', qty: '2', supply_mode: 'supplier_provided', supplier_qty: '3', ...(!erp && { revision: 'B' }) },
        { id: 8, step_id: null, qty: '2', supply_mode: 'factory_bind' },
    ]);
    expect(container.textContent).toContain(erp ? '新增 2 项，更新 0 项，未匹配 1 项' : '新增 1 项，更新 1 项，未匹配 1 项');
});

it.each([false, true])('移除工序图片只更新草稿引用，撤销无需重新下载，是否有其他图片 %s', async (hasOther) => {
    const initial = hasOther ? [91, 92] : [91];
    const changeIds = vi.fn();
    const fetcher = vi.fn(async () => ok(initial.map((id) => ({ id, caption: `接线图 ${id}`, thumb_url: `/sop/${id}` }))));
    const linked = () => [...container.querySelectorAll('img')].filter((img) => !img.closest('details')).map((img) => img.alt);
    function Holder() {
        const [ids, setIds] = React.useState(initial);
        return <>
            <RouteSopMediaSection revisionId={34} stepId="install" selectedIds={ids} onChangeIds={(next) => {
                changeIds(next);
                setIds(next);
            }} />
            <button type="button" onClick={() => setIds(initial)}>撤销</button>
        </>;
    }
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(<Holder />));
    expect(linked()).toEqual(initial.map((id) => `接线图 ${id}`));
    await click('移除');
    expect(changeIds).toHaveBeenCalledTimes(1);
    const updater = changeIds.mock.calls[0][0];
    expect(typeof updater === 'function' ? updater(initial) : updater).toEqual(hasOther ? [92] : []);
    expect(linked()).toEqual(hasOther ? ['接线图 92'] : []);
    expect(container.querySelector('details img').alt).toBe('接线图 91');
    expect(fetcher.mock.calls.some(([, options]) => options.method === 'DELETE')).toBe(false);
    await click('撤销');
    expect(linked()).toEqual(initial.map((id) => `接线图 ${id}`));
    expect(container.querySelector('details')).toBeNull();
    expect(fetcher).toHaveBeenCalledTimes(1);
});

async function mountPage(path, fetcher, role = 'Operator') {
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        if (url.endsWith('/me')) return ok({ user: { id: 1, badge_assigned: false }, tenant_id: 1, roles: [role],
            permissions: ['execution.engineer', 'execution.supervise', 'execution.quality'] });
        if (url === '/api/mes/v1/orders/18/readiness') return ok({ items: [], pending_sign_count: 0 });
        if (url === '/api/mes/v1/orders/units/102/shortages?status=all') return ok([]);
        return fetcher(url, options);
    }));
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}><AuthProvider><ToastProvider>
        <Routes>
            <Route path="/engineering/routes/:revisionId" element={<RouteDesignerPage />} />
            <Route path="/orders/:orderId" element={<OrderTravelerPage />} />
        </Routes>
    </ToastProvider></AuthProvider></MemoryRouter>));
}

it.each([true, false])('切换来源须确认，仅上一份回执成功才使用新令牌继续保存，成功为 %s', async (success) => {
    const writes = [];
    const current = { ...design, bom: [{ id: 8, step_id: 'install', qty: '2' }] };
    await mountPage('/engineering/routes/34', (url, options) => {
        if (options.method === 'PUT') return new Promise((resolve) => {
            const body = JSON.parse(options.body);
            writes.push({ body, finish: (token) => resolve(token ? ok({
                save: { request_id: body.request_id, previous_token: body.token, token }, draft: { token, design: body.design },
            }) : Response.json({ code: 'STALE_DRAFT' }, { status: 409 })) });
        });
        return ok({ revision: { id: 34 }, product: {}, selected_version: 0, design: current,
            draft: { token: 'first', design: current }, erp_rows: [{ key: 'erp-1' }] });
    });
    await click('基础与终检');
    await change(field('BOM 来源'), 'erp');
    expect(container.textContent).toContain('切换后将重置当前工序的物料映射。');
    await click('取消');
    expect(field('BOM 来源').value).toBe('trial');
    await change(field('BOM 来源'), 'erp');
    await click('确认切换');
    await act(async () => {
        const save = button('保存草稿');
        save.click();
        save.click();
    });
    expect(writes).toHaveLength(1);
    expect(writes[0].body.design.bom).toEqual([{ key: 'erp-1', step_id: null }]);
    await change(field('路线名称'), '更新路线');
    await click('保存草稿');
    expect(writes).toHaveLength(1);
    await act(async () => writes[0].finish(success ? 'second' : null));
    if (!success) {
        expect(writes).toHaveLength(1);
        expect(container.textContent).toContain('草稿版本已变化');
        expect(field('路线名称').value).toBe('更新路线');
        return;
    }
    expect(writes).toHaveLength(2);
    expect(writes[1].body).toMatchObject({ token: 'second', design: { title: '更新路线' } });
    await act(async () => writes[1].finish('third'));
    expect(container.textContent).not.toContain('有未保存的更改');
});

it.each([
    ['Operator', '主管签认', 'session'], ['Supervisor', '互检签名', 'session'], ['Admin', '互检签名', 'password'],
])('%s 的%s默认使用本人核验，仅互检允许其他员工刷牌', async (role, action, method) => {
    const unit = { id: 102, sn: 'SN-1', status: 'in_production' };
    const node = { number: 10, name: '装配' };
    const sheet = { id: 'check', kind: 'inspection_sheet', parameters: {
        title: '检查表', items: [], supervisor_sign: true, sign_policy: 'mutual', mutual_reauth: method === 'password',
    } };
    await mountPage('/orders/18?unit=102&step=10', () => ok({
        order: { id: 18, order_no: 'WO-18', status: 'IN_PROGRESS', execution_release_id: 92 },
        units: [unit], unit, current: node, route: { steps: [node] }, graph: { nodes: [node], edges: [] },
        inspections: [{ step: 10, cycle: 1, release: 92, sheets: [sheet], signatures: [], items: [] }],
        steps: [{ number: 10, release: 92, station_id: 8, station_choices: [8], cycle: 1, state: 'active' }],
    }), role);
    await click(action);
    const dialog = container.querySelector('dialog[open]');
    expect(dialog.querySelector('[name="quality_method"]').value).toBe(method);
    if (action === '互检签名') {
        expect(dialog.querySelector('option[value="badge"]')).toBeTruthy();
        await change(dialog.querySelector('[name="quality_method"]'), 'badge');
        expect(dialog.querySelector('[name="badge_code"]').required).toBe(true);
    } else {
        expect(dialog.querySelector('[name="badge_code"], option[value="badge"]')).toBeNull();
    }
    if (method === 'password') expect(dialog.querySelector('option[value="session"]')).toBeNull();
});
