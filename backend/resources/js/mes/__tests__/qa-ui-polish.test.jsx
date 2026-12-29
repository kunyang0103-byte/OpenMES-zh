// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { auditValue, entityLabel, fieldLabel } from '../pages/settings/auditLabels.js';
import TracePage from '../pages/trace/TracePage.jsx';

describe('审计变更', () => {
    it.each([
        ['available', '可用'], ['maintenance', '维护中'], ['in_progress', '进行中'], ['completed', '已完成'],
        ['pending', '待处理'], ['released', '已下达'], ['draft', '草稿'], ['cancelled', '已取消'],
        ['active', '启用'], ['inactive', '停用'], ['open', '未关闭'], ['closed', '已关闭'], ['IN_PROGRESS', '进行中'],
    ])('将状态 %s 显示为 %s', (value, expected) => {
        expect(auditValue(value)).toBe(expected);
    });

    it('保留嵌套摘要、未识别值和原有布尔值语义', () => {
        expect(entityLabel('execution_route_version')).toBe('工艺路线版本');
        expect(['scopes', 'fields', 'steps', 'step_order'].map(fieldLabel)).toEqual(['编辑范围', '路线字段', '工序明细', '工序顺序']);
        const steps = JSON.stringify([{ fields: { tools: ['扳手'] } }]);
        expect(auditValue(steps)).toBe(steps);
        expect([false, true, null, 0, 'QA-08', 'constructor', 'App\\Models\\Line'].map(auditValue))
            .toEqual(['否', '是', '—', '0', 'QA-08', 'constructor', '产线']);
    });
});

describe('追溯页查询状态', () => {
    let root;
    let container;

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    async function mountTrace(lookup, afterSales = false) {
        vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        vi.stubGlobal('fetch', vi.fn(async (url) => {
            if (url === '/api/mes/v1/me') {
                return Response.json({ ok: true, data: {
                    user: { id: 1, name: '测试人员', is_after_sales: afterSales },
                    roles: [afterSales ? 'After Sales' : 'Operator'],
                    permissions: [afterSales ? 'trace.after-sales' : 'view work orders'],
                } });
            }
            return lookup(url);
        }));
        container = document.createElement('div');
        document.body.append(container);
        root = createRoot(container);
        const path = afterSales ? '/trace?serial=QA-08' : '/trace?q=QA-08&type=lot';
        await act(async () => root.render(<MemoryRouter initialEntries={[path]}>
            <AuthProvider><TracePage /></AuthProvider>
        </MemoryRouter>));
    }

    it.each([
        [false, '未找到匹配的追溯记录。'], [true, '未找到可查询的已发运整机。'],
    ])('找不到记录时显示说明并隐藏绿色徽标，售后视图为 %s', async (afterSales, message) => {
        await mountTrace(() => Response.json({ code: 'NOT_FOUND' }, { status: 404 }), afterSales);
        expect(container.textContent).toContain(message);
        expect(container.textContent).not.toContain('已加载');
        expect(container.querySelector('.ws-live')).toBeNull();
    });

    it('查询成功后重查失败时不沿用成功徽标', async () => {
        const lookup = vi.fn()
            .mockResolvedValueOnce(Response.json({ ok: true, data: { type: 'lot', lot: { lot_number: 'QA-08', status: 'received' } } }))
            .mockResolvedValueOnce(Response.json({ code: 'SERVER_ERROR' }, { status: 500 }));
        await mountTrace(lookup);
        expect(container.querySelector('.ws-live').textContent).toBe('已加载');
        await act(async () => container.querySelector('button[title="重新查询（R）"]').click());
        expect(container.querySelector('.ws-live--error').textContent).toBe('查询失败');
    });
});
