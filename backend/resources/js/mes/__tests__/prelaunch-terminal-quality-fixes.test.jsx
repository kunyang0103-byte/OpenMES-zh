// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Pagination from '../components/ui/Pagination.jsx';
import { AuthProvider } from '../lib/auth.jsx';
import { localizeApiErrorData } from '../lib/errorMessages.js';
import WebhooksTab from '../pages/settings/WebhooksTab.jsx';
import WorkerEditor from '../pages/settings/WorkerEditor.jsx';
import { inspectionModel } from '../pages/terminal/inspectionState.js';
import JsonImportModal from '../pages/wallboard/JsonImportModal.jsx';
import StaffingDrawer from '../pages/wallboard/StaffingDrawer.jsx';
import WallboardPage from '../pages/wallboard/WallboardPage.jsx';

it.each([
    ['Enter a valid measurement identifier and value.', '请输入有效的测试项标识与实测值。'],
    ['Enter a valid measurement value.', '请输入有效的测试实测值。'],
    ['Enter exactly one inspection result.', '每次请仅提交一项检验结果。'],
    ['The test task does not match the current station focus.', '当前测试任务与工位焦点整机不一致，请刷新后重试。'],
    ['This carton code is already assigned.', '该箱号已被占用，请更换箱号或扫描已有纸箱。'],
    ['Submit every configured measurement once.', '请逐项提交全部已配置的测试项，且每项仅提交一次。'],
])('旧接口返回 %s 时同时翻译摘要和字段提示', (message, translated) => {
    const localized = localizeApiErrorData({ message, errors: { result: [message] }, error: { message } });
    expect(localized).toEqual({ message: translated, errors: { result: [translated] }, error: { message: translated } });
});

it('更正 NG 只移除同一张表同一项的条件拍照要求，不改写服务端快照', () => {
    const target = { action_id: 'first', item_id: 'seal' };
    const others = [{ ...target, action_id: 'second' }, { ...target, item_id: 'surface' }];
    const item = { id: 'seal', type: 'boolean', photo_policy: 'required_on_ng' };
    const state = {
        sheets: [{ id: 'first', parameters: { items: [item, { ...item, id: 'surface', photo_policy: 'required' }] } },
            { id: 'second', parameters: { items: [item] } }],
        items: [target, ...others].map((ref) => ({ ...ref, text_value: 'false', verdict: 'ng' })),
        evidences: [], gate: { ng_items: [target, ...others], missing_photos: [target, ...others] },
    };
    const corrected = inspectionModel(state, { 'first:seal': { value: true }, 'first:surface': { value: true } });
    expect(corrected.missing_photos).toEqual(others);
    expect(corrected.ng_items).toEqual([others[0]]);
    expect(inspectionModel(state, { 'first:seal': { value: false } }).missing_photos).toEqual([target, ...others]);
});

describe('禁用按钮提供可操作的原因', () => {
    let root;
    let container;
    const button = (label) => [...container.querySelectorAll('button')].find((element) => element.textContent.trim() === label);
    const render = (element) => act(async () => root.render(<MemoryRouter>{element}</MemoryRouter>));

    beforeEach(() => {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        container = document.createElement('div');
        document.body.append(container);
        root = createRoot(container);
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        vi.unstubAllGlobals();
    });

    it('分页到达首尾时提示随页码切换，可操作时不保留禁用说明', async () => {
        const onChange = vi.fn();
        const show = (page) => render(<Pagination meta={{ page, last_page: 2, total: 21 }} onChange={onChange} />);
        await show(1);
        expect(button('上一页').disabled).toBe(true);
        expect(button('上一页').title).toBe('已是第一页');
        expect(button('下一页').title).toBe('');
        await act(async () => button('下一页').click());
        expect(onChange).toHaveBeenCalledWith(2);
        await show(2);
        expect(button('上一页').title).toBe('');
        expect(button('下一页').disabled).toBe(true);
        expect(button('下一页').title).toBe('已是最后一页');
    });

    it('无可用产线及停用的 Webhook 分别解释填报与测试限制', async () => {
        vi.stubGlobal('fetch', vi.fn(async (url) => {
            const path = new URL(url, location.origin).pathname;
            if (path.endsWith('/me')) return Response.json({ data: { id: 1, permissions: ['execution.supervise'] } });
            if (path.endsWith('/wallboard')) return Response.json({ data: { lines: [] } });
            if (path.endsWith('/settings/webhooks')) return Response.json({ data: {
                items: [{ id: 4, name: '工单通知', events: [], is_active: false }],
            } });
            throw new Error('意外请求 ' + path);
        }));
        await render(<AuthProvider><WallboardPage /><WebhooksTab /></AuthProvider>);
        expect(button('班组出勤填报').disabled).toBe(true);
        expect(button('班组出勤填报').title).toContain('产线');
        expect(button('测试推送').disabled).toBe(true);
        expect(button('测试推送').title).toContain('请先启用');
    });

    it('未选择其他班次或未通过预览校验时提示下一步', async () => {
        await render(<StaffingDrawer open lines={[]} businessDate="" shift="白班" onClose={vi.fn()} />);
        expect(button('读取所选班次').disabled).toBe(true);
        expect(button('读取所选班次').title).toContain('其他班次');
        await render(<JsonImportModal open onClose={vi.fn()} />);
        expect(button('确认原子导入').disabled).toBe(true);
        expect(button('确认原子导入').title).toContain('预览校验');
    });

    it('工人不符合发牌条件时重绑按钮提示先保存产线与工牌用途', async () => {
        const worker = { user_id: 15, name: '测试工人', employee_code: 'OP-15', badge_eligible: false,
            badge_assigned: true, can_operate_station: false, can_material_sign: false };
        await render(<WorkerEditor worker={worker} canManage lines={[]} crafts={[]} onClose={vi.fn()} />);
        expect(button('按工号重绑')).toMatchObject({ disabled: true, title: '请先检查并保存工人的所属产线与工牌用途。' });
    });

    it.each([false, true])('工牌生效状态为 %s 时吊销按钮与提示一致', async (assigned) => {
        const worker = { user_id: 15, name: '测试工人', employee_code: 'OP-15', badge_assigned: assigned,
            can_operate_station: true, can_material_sign: false };
        await render(<WorkerEditor worker={worker} canManage lines={[]} crafts={[]} onClose={vi.fn()} />);
        expect(button('吊销工牌').disabled).toBe(!assigned);
        expect(button('吊销工牌').title).toBe(assigned ? '' : '该工人暂无生效工牌可吊销。');
    });
});
