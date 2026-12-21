// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { canAccessRoute, pages } from '../lib/navigation.js';
import StepStudioDrawer from '../pages/engineering/route-designer/StepStudioDrawer.jsx';

const actions = [
    { id: 1, code: 'SHEET', kind: 'inspection_sheet', name: '检验表', version: 1, parameters: {
        title: '装配检验', sign_policy: 'none',
        items: [{ id: 'visual', label: '外观', type: 'boolean', required: true, photo_policy: 'optional' }],
    } },
    { id: 2, code: 'FINISH', kind: 'finish_step', name: '扫码完工', version: 1 },
];
const data = { selected_version: 0, actions, stations: [], capabilities: [], lines: [], materials: [] };
const finish = { id: 'done', action_version_id: 2 };
const sheet = { id: 'check', action_version_id: 1 };
const initial = { id: 'fit', number: 20, name: '装配', actions: [sheet, finish], tools: [{ name: '扳手' }] };
let root;
let container;
let current;

function Harness({ tab, ...permissions }) {
    const [step, setStep] = useState(initial);
    current = step;
    const design = { steps: [step], bom: [], graph: { edges: [], conditions: [], options: [] } };
    return <StepStudioDrawer revisionId={1} data={data} step={step} tab={tab} design={design} readOnly
        onChangeStep={setStep} {...permissions} />;
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('fetch', vi.fn(async () => Response.json({ ok: true, data: [] })));
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

const button = (text) => [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === text);
const daily = () => [...container.querySelectorAll('label')].find((label) => label.textContent.trim() === '每日首件必检').control;

it.each(['quality', 'ehs', 'tools'])('协同权限 %s 可以单独打开工艺路线', (scope) => {
    const hasAny = (permissions) => permissions.includes('execution.route.edit_' + scope);
    expect(canAccessRoute(pages.routes, { hasAny }, '')).toBe(true);
    expect(canAccessRoute(pages.routes, { hasAny, user: { account_type: 'workstation' } }, '')).toBe(false);
});

it('质量协同可以配置组合频次、NG 流向和检验表必拍，不能改工位或其他动作', async () => {
    await act(async () => root.render(<Harness tab="basic" canEditQuality />));
    expect(container.querySelector('#rd2-f-name').disabled).toBe(true);
    expect(container.querySelector('#rd2-f-ng-mode').disabled).toBe(false);
    await act(async () => daily().click());
    await act(async () => button('每 5 台').click());
    expect(current).toMatchObject({ ipqc_daily_first: true, ipqc_every: 5 });
    await act(async () => root.render(<Harness tab="actions" canEditQuality />));
    expect(container.querySelector('[draggable="true"]')).toBeNull();
    await act(async () => button('全屏编辑').click());
    const photos = [...document.querySelectorAll('.rd2-modal select')].find((s) => s.querySelector('option[value="required_on_ng"]'));
    expect(photos.disabled).toBe(false);
    await act(async () => {
        photos.value = 'required';
        photos.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await act(async () => root.render(<Harness tab="actions" canEditQuality />));
    expect(photos.value).toBe('required');
    await act(async () => button('完成').click());
    expect(current.actions[0].parameters.items[0].photo_policy).toBe('required');
    expect(current.actions[1]).toEqual(finish);
    await act(async () => button('移除检验表').click());
    expect(current.actions).toEqual([finish]);
    await act(async () => button('添加检验表').click());
    expect(current.actions[0].action_version_id).toBe(1);
    expect(current.actions[1]).toEqual(finish);
});

it.each([[true, false], [false, true], [true, true]])('安环 %s、工具 %s 按权限组合编辑，其余区域只读', async (ehs, tools) => {
    const permissions = { canEditEhs: ehs, canEditTools: tools };
    await act(async () => root.render(<Harness tab="sop" {...permissions} />));
    expect(container.querySelector('#rd2-f-safety').disabled).toBe(!ehs);
    expect(button('安全帽').disabled).toBe(!ehs);
    expect(container.querySelector('input[placeholder="工具名称"]').disabled).toBe(!tools);
    await act(async () => button('安全帽').click());
    expect(current.ppe ?? []).toEqual(ehs ? ['安全帽'] : []);
    await act(async () => root.render(<Harness tab="basic" {...permissions} />));
    expect(daily().disabled).toBe(true);
    expect(container.querySelector('#rd2-f-ng-mode').disabled).toBe(true);
    await act(async () => root.render(<Harness tab="actions" {...permissions} />));
    expect(button('移除检验表')).toBeUndefined();
    await act(async () => button('查看检验表').click());
    expect(document.querySelector('input[placeholder="过程检验表标题"]').disabled).toBe(true);
});
