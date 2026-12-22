// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { createMemoryRouter, RouterProvider } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import ProductsPage from '../pages/engineering/ProductsPage.jsx';
import {
    clampSidebarWidth, maxSidebarWidth, PRODUCTS_RAIL_DEFAULT, PRODUCTS_RAIL_MAX, PRODUCTS_RAIL_MIN,
    PRODUCTS_RAIL_STORAGE_KEY, readStoredSidebarWidth, writeStoredSidebarWidth,
} from '../pages/engineering/sidebarResize.js';

const base = '/api/mes/v1/engineering';

const finishedActive = {
    id: 10, code: 'CDU-300', name: '3.0MW 液冷分配单元（长名称用于验证侧边栏拉伸展示）',
    product_kind: 'finished', unit_of_measure: '台', is_active: true,
};
const finishedInactive = {
    id: 11, code: 'CDU-100', name: '一代液冷分配单元',
    product_kind: 'finished', unit_of_measure: '台', is_active: false,
};
const semiBox = {
    id: 20, code: 'CTRL-BOX', name: '电控箱总成',
    product_kind: 'semi_finished', unit_of_measure: '套', is_active: true,
};
const semiPcb = {
    id: 21, code: 'PCB-MAIN', name: '主控板组件',
    product_kind: 'semi_finished', unit_of_measure: '块', is_active: true,
};
const cduTemplate = { id: 100, product_type_id: 10, name: 'CDU 主装配', version: 2, is_active: true, steps: [] };

const cduTree = {
    root: {
        id: 10, code: 'CDU-300', name: finishedActive.name, product_kind: 'finished',
        is_active: true, unit_of_measure: '台', route_status: 'published', published_route_version: 3,
        template_name: 'CDU 主装配', template_version: 2,
    },
    summary: { direct_count: 1, total_count: 2, unique_count: 2, max_depth: 2, has_cycle: false },
    children: [
        {
            key: 'p:20:1:template_bom:0',
            product_id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished',
            is_active: true, unit_of_measure: '套', material_id: 500, tracking_type: 'serial',
            supply_mode: 'factory_bind', quantity_per_unit: 2, cumulative_quantity: 2,
            scrap_percentage: 1.5, per: 'unit', source_type: 'template_bom',
            source_label: '模板 BOM · CDU 主装配 V2', step_number: 20, step_name: '主装集成',
            latest_revision_code: 'B1', route_status: 'published', published_route_version: 1,
            depth: 1, cycle_detected: false,
            children: [
                {
                    key: 'p:21:2:template_bom:0',
                    product_id: 21, code: 'PCB-MAIN', name: '主控板组件', product_kind: 'semi_finished',
                    is_active: true, unit_of_measure: '块', material_id: 501, tracking_type: 'serial',
                    supply_mode: 'factory_bind', quantity_per_unit: 3, cumulative_quantity: 6,
                    scrap_percentage: 0, per: 'unit', source_type: 'template_bom',
                    source_label: '模板 BOM · 电控箱装配 V1', step_number: 10, step_name: '板卡安装',
                    latest_revision_code: 'A1', route_status: 'draft', published_route_version: null,
                    depth: 2, cycle_detected: false,
                    children: [],
                },
            ],
        },
    ],
    used_in_parents: [],
};

const emptyTree = (product) => ({
    root: { id: product.id, code: product.code, name: product.name, product_kind: product.product_kind, is_active: product.is_active, route_status: 'none' },
    summary: { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false },
    children: [],
    used_in_parents: [],
});

const semiBoxTree = {
    root: { id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished', is_active: true, route_status: 'published', published_route_version: 1 },
    summary: { direct_count: 1, total_count: 1, unique_count: 1, max_depth: 1, has_cycle: false },
    children: [cduTree.children[0].children[0]],
    used_in_parents: [
        {
            product_id: 10, code: 'CDU-300', name: finishedActive.name, product_kind: 'finished',
            is_active: true, quantity_per_unit: 2, unit_of_measure: '套', source_label: '模板 BOM · CDU 主装配 V2',
        },
    ],
};

let root;
let container;
let storageMap;

function stubLocalStorage() {
    storageMap = new Map();
    const mockStorage = {
        getItem: (key) => (storageMap.has(key) ? storageMap.get(key) : null),
        setItem: (key, value) => { storageMap.set(key, String(value)); },
        removeItem: (key) => { storageMap.delete(key); },
        clear: () => { storageMap.clear(); },
    };
    Object.defineProperty(window, 'localStorage', { configurable: true, value: mockStorage });
    return mockStorage;
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    stubLocalStorage();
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
    document.body.classList.remove('ws-resizing-col');
    vi.unstubAllGlobals();
});

async function mountProducts(overrides = {}) {
    const handlers = {
        'GET /products': [finishedActive, finishedInactive, semiBox, semiPcb],
        'GET /products/10/revisions': [],
        'GET /products/10/templates': [cduTemplate],
        'GET /products/10/subassembly-tree': cduTree,
        'GET /products/11/revisions': [],
        'GET /products/11/templates': [],
        'GET /products/11/subassembly-tree': emptyTree(finishedInactive),
        'GET /products/20/revisions': [],
        'GET /products/20/templates': [],
        'GET /products/20/subassembly-tree': semiBoxTree,
        'GET /products/21/revisions': [],
        'GET /products/21/templates': [],
        'GET /products/21/subassembly-tree': { ...emptyTree(semiPcb), used_in_parents: [{ product_id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished', is_active: true, quantity_per_unit: 3, unit_of_measure: '块', source_label: '模板 BOM · 电控箱装配 V1' }] },
        'GET /templates/100/bom': [],
        'GET /materials': [],
        ...overrides,
    };
    vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
        const { pathname } = new URL(url, 'http://mes.test');
        if (pathname === '/api/mes/v1/me') {
            return Response.json({ data: { user: { id: 1 }, tenant_id: 9, permissions: ['execution.engineer'] } });
        }
        const key = `${options.method ?? 'GET'} ${pathname.slice(base.length)}`;
        if (!Object.hasOwn(handlers, key)) throw new Error(`Unexpected request ${key}`);
        const handler = handlers[key];
        const value = typeof handler === 'function' ? await handler(options) : handler;
        return value instanceof Response ? value : Response.json({ ok: true, data: value });
    }));
    const router = createMemoryRouter([
        { path: '/engineering/products', element: <ProductsPage /> },
    ], { basename: '/mes', initialEntries: ['/mes/engineering/products'] });
    await act(async () => root.render(<AuthProvider><RouterProvider router={router} /></AuthProvider>));
    return router;
}

async function find(predicate, description) {
    for (let i = 0; i < 60; i++) {
        const el = predicate();
        if (el) return el;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`Missing ${description}. Rendered: ${container.textContent}`);
}

describe('侧边栏宽度计算与持久化工具', () => {
    it('正确钳制最小、最大与视口自适应上限，并对非法存储值安全回退默认宽度', () => {
        expect(maxSidebarWidth(1200)).toBe(PRODUCTS_RAIL_MAX);
        expect(maxSidebarWidth(800)).toBe(380);
        expect(maxSidebarWidth(500)).toBe(PRODUCTS_RAIL_MIN);

        expect(clampSidebarWidth(120, 1200)).toBe(PRODUCTS_RAIL_MIN);
        expect(clampSidebarWidth(700, 1200)).toBe(PRODUCTS_RAIL_MAX);
        expect(clampSidebarWidth(500, 800)).toBe(380);
        expect(clampSidebarWidth('not-a-number', 1200)).toBe(PRODUCTS_RAIL_DEFAULT);
        expect(clampSidebarWidth(-50, 1200)).toBe(PRODUCTS_RAIL_DEFAULT);

        window.localStorage.setItem(PRODUCTS_RAIL_STORAGE_KEY, 'invalid');
        expect(readStoredSidebarWidth()).toBe(PRODUCTS_RAIL_DEFAULT);

        writeStoredSidebarWidth(412);
        expect(readStoredSidebarWidth()).toBe(412);

        window.localStorage.setItem(PRODUCTS_RAIL_STORAGE_KEY, '9999');
        expect(readStoredSidebarWidth()).toBe(PRODUCTS_RAIL_MAX);
    });
});

describe('产品主数据页：侧边栏拉伸、类型筛选与关联半成品树', () => {
    it('支持鼠标拖拽调整左侧栏宽度、持久化到 localStorage 并双击恢复默认宽度', async () => {
        writeStoredSidebarWidth(320);
        await mountProducts();

        const split = await find(() => container.querySelector('.ws-split--resizable'), 'resizable split');
        const resizer = await find(() => container.querySelector('[role="separator"][aria-label="调整产品列表侧边栏宽度"]'), 'resize handle');

        expect(split.style.getPropertyValue('--ws-rail-w')).toBe('320px');
        expect(resizer.getAttribute('aria-valuenow')).toBe('320');

        // Simulate mouse drag +100px -> 420px
        await act(async () => {
            resizer.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, button: 0, clientX: 320 }));
        });
        expect(document.body.classList.contains('ws-resizing-col')).toBe(true);

        await act(async () => {
            window.dispatchEvent(new MouseEvent('mousemove', { bubbles: true, clientX: 420 }));
        });
        expect(split.style.getPropertyValue('--ws-rail-w')).toBe('420px');

        await act(async () => {
            window.dispatchEvent(new MouseEvent('mouseup', { bubbles: true, clientX: 420 }));
        });
        expect(document.body.classList.contains('ws-resizing-col')).toBe(false);
        expect(window.localStorage.getItem(PRODUCTS_RAIL_STORAGE_KEY)).toBe('420');

        // Double-click resets back to default
        await act(async () => {
            resizer.dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        });
        expect(split.style.getPropertyValue('--ws-rail-w')).toBe(`${PRODUCTS_RAIL_DEFAULT}px`);
        expect(window.localStorage.getItem(PRODUCTS_RAIL_STORAGE_KEY)).toBe(String(PRODUCTS_RAIL_DEFAULT));
    });

    it('成品主页渲染多级关联半成品树，支持节点展开折叠、全部收起/展开以及无半成品空态', async () => {
        await mountProducts();

        const tree = await find(() => container.querySelector('[aria-label="关联半成品结构树"]'), 'subassembly tree');
        expect(tree.textContent).toContain('电控箱总成');
        expect(tree.textContent).toContain('CTRL-BOX');
        expect(tree.textContent).toContain('2 套');
        expect(tree.textContent).toContain('主控板组件');
        expect(tree.textContent).toContain('PCB-MAIN');
        expect(tree.textContent).toContain('整机合计');
        expect(tree.textContent).toContain('6 块');
        expect(tree.textContent).toContain('工序 20 · 主装集成');
        expect(tree.textContent).toContain('工艺路线 V1');

        // Collapse CTRL-BOX branch
        const toggleBtn = tree.querySelector('button[aria-label="收起 电控箱总成 下级半成品"]');
        expect(toggleBtn.getAttribute('aria-expanded')).toBe('true');
        await act(async () => toggleBtn.click());
        expect(tree.textContent).not.toContain('主控板组件');

        // Expand all button restores nested branch
        const expandAll = [...container.querySelectorAll('button')].find((btn) => btn.textContent.trim() === '全部展开');
        await act(async () => expandAll.click());
        expect(tree.textContent).toContain('主控板组件');

        // Collapse all button hides nested branch
        const collapseAll = [...container.querySelectorAll('button')].find((btn) => btn.textContent.trim() === '全部收起');
        await act(async () => collapseAll.click());
        expect(tree.textContent).not.toContain('主控板组件');

        // Switching to finished product without subassemblies shows friendly empty state
        const secondProductBtn = container.querySelector('button[data-product-id="11"]');
        await act(async () => secondProductBtn.click());
        await find(() => container.textContent.includes('暂未关联半成品') ? container : null, 'empty subassembly state');
        expect(container.textContent).toContain('管理 BOM');
    });

    it('左侧产品类型筛选与状态筛选、搜索框联动更新计数，且从半成品树点击跳转时自动放宽类型筛选', async () => {
        await mountProducts();
        await find(() => container.querySelector('[aria-label="关联半成品结构树"]'), 'initial tree');

        const statusSelect = container.querySelector('select[aria-label="产品状态筛选"]');
        const kindSelect = container.querySelector('select[aria-label="产品类型筛选"]');
        const searchInput = container.querySelector('input[aria-label="搜索产品"]');
        const railHeader = container.querySelector('.ws-rail-h');

        expect(kindSelect).toBeTruthy();
        expect(railHeader.textContent).toContain('共 4 / 4 个产品');

        // Filter to finished products only -> 2 / 4
        await act(async () => {
            kindSelect.value = 'finished';
            kindSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(railHeader.textContent).toContain('共 2 / 4 个产品');
        expect(container.querySelector('button[data-product-id="20"]')).toBeNull();

        // Combine with active status filter -> 1 / 4 (only CDU-300)
        await act(async () => {
            statusSelect.value = 'active';
            statusSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(railHeader.textContent).toContain('共 1 / 4 个产品');

        // Clicking semi-finished node CTRL-BOX inside CDU-300's tree must relax kindFilter and select CTRL-BOX
        const semiJumpBtn = await find(
            () => [...container.querySelectorAll('button[title="点击查看该半成品"]')].find((btn) => btn.textContent.includes('电控箱总成')),
            'jump to semi-finished button',
        );
        await act(async () => semiJumpBtn.click());

        expect(kindSelect.value).toBe('');
        await find(() => container.querySelector('button[data-product-id="20"][aria-current="true"]'), 'selected semi-finished item');
        await find(() => container.textContent.includes('所属上级成品') ? container : null, 'used in parents card');
        expect(container.textContent).toContain('CDU-300');

        // Filter to semi_finished + search -> 1 / 4
        await act(async () => {
            kindSelect.value = 'semi_finished';
            kindSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(railHeader.textContent).toContain('共 2 / 4 个产品');

        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(searchInput, 'PCB');
            searchInput.dispatchEvent(new Event('input', { bubbles: true }));
        });
        expect(railHeader.textContent).toContain('共 1 / 4 个产品');
        expect(container.querySelector('ul[aria-label="产品列表"]').textContent).toContain('PCB-MAIN');
    });
});
