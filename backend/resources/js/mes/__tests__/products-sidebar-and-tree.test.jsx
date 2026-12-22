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

const cduRevisions = [
    { id: 101, product_type_id: 10, revision_code: 'A2', lifecycle_status: 'released', process_template_id: 100 },
    { id: 102, product_type_id: 10, revision_code: 'A3', lifecycle_status: 'draft', process_template_id: 100 },
];

const cduAvailableRevisions = [
    {
        id: 101, code: 'A2', lifecycle_status: 'released',
        has_published_route: true, published_route_version: 3, has_draft_route: false, route_status: 'published', is_default: true,
    },
    {
        id: 102, code: 'A3', lifecycle_status: 'draft',
        has_published_route: false, published_route_version: null, has_draft_route: true, route_status: 'draft', is_default: false,
    },
];

const cduTree = {
    root: {
        id: 10, code: 'CDU-300', name: finishedActive.name, product_kind: 'finished',
        is_active: true, unit_of_measure: '台',
        latest_revision_id: 101, latest_revision_code: 'A2', latest_revision_status: 'released',
        route_status: 'published', published_route_version: 3,
        source_revision_id: 101, source_revision_code: 'A2', source_route_version: 3, source_route_is_draft: false,
    },
    selected_revision: cduAvailableRevisions[0],
    available_revisions: cduAvailableRevisions,
    summary: { direct_count: 1, total_count: 2, unique_count: 2, max_depth: 2, has_cycle: false },
    children: [
        {
            key: 'p:20:1:route_bom:0',
            product_id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished',
            is_active: true, unit_of_measure: '套', material_id: 500, tracking_type: 'serial',
            supply_mode: 'factory_bind', quantity_per_unit: 3, cumulative_quantity: 3,
            scrap_percentage: 0, per: 'unit', source_type: 'route_bom',
            source_label: '工艺路线 · A2 V3',
            step_number: 10, step_name: '预装配',
            step_labels: ['工序 10 · 预装配', '工序 20 · 主装集成'],
            step_summary: '工序 10 · 预装配、工序 20 · 主装集成',
            latest_revision_id: 201, latest_revision_code: 'B1', route_status: 'published', published_route_version: 1,
            depth: 1, cycle_detected: false,
            children: [
                {
                    key: 'p:21:2:route_bom:0',
                    product_id: 21, code: 'PCB-MAIN', name: '主控板组件', product_kind: 'semi_finished',
                    is_active: true, unit_of_measure: '块', material_id: 501, tracking_type: 'serial',
                    supply_mode: 'factory_bind', quantity_per_unit: 2, cumulative_quantity: 6,
                    scrap_percentage: 0, per: 'unit', source_type: 'route_bom',
                    source_label: '工艺路线 · B1 V1',
                    step_number: 10, step_name: '板卡安装',
                    step_labels: ['工序 10 · 板卡安装'],
                    step_summary: '工序 10 · 板卡安装',
                    latest_revision_id: 211, latest_revision_code: 'A1', route_status: 'draft', published_route_version: null,
                    depth: 2, cycle_detected: false,
                    children: [],
                },
            ],
        },
    ],
    used_in_parents: [],
};

const cduDraftA3Tree = {
    root: {
        id: 10, code: 'CDU-300', name: finishedActive.name, product_kind: 'finished',
        is_active: true, unit_of_measure: '台',
        latest_revision_id: 102, latest_revision_code: 'A3', latest_revision_status: 'draft',
        route_status: 'draft', published_route_version: null,
        source_revision_id: 102, source_revision_code: 'A3', source_route_version: 0, source_route_is_draft: true,
    },
    selected_revision: cduAvailableRevisions[1],
    available_revisions: cduAvailableRevisions,
    summary: { direct_count: 1, total_count: 1, unique_count: 1, max_depth: 1, has_cycle: false },
    children: [
        {
            key: 'p:21:1:preassembly_draft_feeder:0',
            product_id: 21, code: 'PCB-MAIN', name: '主控板组件', product_kind: 'semi_finished',
            is_active: true, unit_of_measure: '块', material_id: 501, tracking_type: 'serial',
            supply_mode: 'factory_bind', quantity_per_unit: 4, cumulative_quantity: 4,
            scrap_percentage: 0, per: 'unit', source_type: 'preassembly_draft_feeder',
            source_label: '预装支线 · A3 草稿',
            step_number: 30, step_name: '预装合装',
            step_labels: ['工序 30 · 预装合装'],
            step_summary: '工序 30 · 预装合装',
            latest_revision_id: 211, latest_revision_code: 'A1', route_status: 'draft', published_route_version: null,
            depth: 1, cycle_detected: false,
            children: [],
        },
    ],
    used_in_parents: [],
};

const emptyTree = (product, revision = null) => ({
    root: {
        id: product.id, code: product.code, name: product.name, product_kind: product.product_kind,
        is_active: product.is_active, route_status: 'none',
        latest_revision_id: revision?.id ?? null, latest_revision_code: revision?.code ?? null,
        published_route_version: null, source_revision_id: null, source_revision_code: null,
        source_route_version: null, source_route_is_draft: false,
    },
    selected_revision: revision,
    available_revisions: revision ? [revision] : [],
    summary: { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false },
    children: [],
    used_in_parents: [],
});

const finishedInactiveRev = {
    id: 111, code: 'R1', lifecycle_status: 'released',
    has_published_route: false, published_route_version: null, has_draft_route: false, route_status: 'none', is_default: true,
};

const semiBoxTree = {
    root: {
        id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished', is_active: true,
        route_status: 'published', published_route_version: 1,
        source_revision_id: 201, source_revision_code: 'B1', source_route_version: 1, source_route_is_draft: false,
    },
    selected_revision: {
        id: 201, code: 'B1', lifecycle_status: 'released',
        has_published_route: true, published_route_version: 1, has_draft_route: false, route_status: 'published', is_default: true,
    },
    available_revisions: [
        {
            id: 201, code: 'B1', lifecycle_status: 'released',
            has_published_route: true, published_route_version: 1, has_draft_route: false, route_status: 'published', is_default: true,
        },
    ],
    summary: { direct_count: 1, total_count: 1, unique_count: 1, max_depth: 1, has_cycle: false },
    children: [cduTree.children[0].children[0]],
    used_in_parents: [
        {
            product_id: 10, code: 'CDU-300', name: finishedActive.name, product_kind: 'finished',
            is_active: true, quantity_per_unit: 3, unit_of_measure: '套', source_label: '工艺路线 · A2 V3',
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
    const requests = [];
    const handlers = {
        'GET /products': [finishedActive, finishedInactive, semiBox, semiPcb],
        'GET /products/10/revisions': cduRevisions,
        'GET /products/10/templates': [cduTemplate],
        'GET /products/10/subassembly-tree': cduTree,
        'GET /products/10/subassembly-tree?revision_id=102': cduDraftA3Tree,
        'GET /products/11/revisions': [{ id: 111, product_type_id: 11, revision_code: 'R1', lifecycle_status: 'released', process_template_id: null }],
        'GET /products/11/templates': [],
        'GET /products/11/subassembly-tree': emptyTree(finishedInactive, finishedInactiveRev),
        'GET /products/20/revisions': [],
        'GET /products/20/templates': [],
        'GET /products/20/subassembly-tree': semiBoxTree,
        'GET /products/21/revisions': [],
        'GET /products/21/templates': [],
        'GET /products/21/subassembly-tree': {
            ...emptyTree(semiPcb),
            used_in_parents: [{ product_id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished', is_active: true, quantity_per_unit: 2, unit_of_measure: '块', source_label: '工艺路线 · B1 V1' }],
        },
        'GET /templates/100/bom': [],
        'GET /templates/100/bom/snapshots': { execution_boms: [], trial_route_boms: [] },
        'GET /materials': [],
        ...overrides,
    };
    vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
        const parsed = new URL(url, 'http://mes.test');
        const { pathname, search } = parsed;
        if (pathname === '/api/mes/v1/me') {
            return Response.json({ data: { user: { id: 1 }, tenant_id: 9, permissions: ['execution.engineer'] } });
        }
        const relPath = pathname.slice(base.length);
        const method = options.method ?? 'GET';
        requests.push({ method, path: relPath, search });
        const fullKey = `${method} ${relPath}${search}`;
        const pathKey = `${method} ${relPath}`;
        const key = Object.hasOwn(handlers, fullKey) ? fullKey : pathKey;
        if (!Object.hasOwn(handlers, key)) throw new Error(`Unexpected request ${fullKey}`);
        const handler = handlers[key];
        const value = typeof handler === 'function' ? await handler(options) : handler;
        return value instanceof Response ? value : Response.json({ ok: true, data: value });
    }));
    const router = createMemoryRouter([
        { path: '/engineering/products', element: <ProductsPage /> },
        { path: '/engineering/routes/:revisionId', element: <div data-testid="route-designer-page">路线设计器</div> },
    ], { basename: '/mes', initialEntries: ['/mes/engineering/products'] });
    await act(async () => root.render(<AuthProvider><RouterProvider router={router} /></AuthProvider>));
    return { router, requests };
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

describe('产品主数据页：侧边栏拉伸、类型筛选与基于工艺路线的半成品树', () => {
    it('支持鼠标拖拽调整左侧栏宽度、持久化到 localStorage 并双击恢复默认宽度', async () => {
        writeStoredSidebarWidth(320);
        await mountProducts();

        const split = await find(() => container.querySelector('.ws-split--resizable'), 'resizable split');
        const resizer = await find(() => container.querySelector('[role="separator"][aria-label="调整产品列表侧边栏宽度"]'), 'resize handle');

        expect(split.style.getPropertyValue('--ws-rail-w')).toBe('320px');
        expect(resizer.getAttribute('aria-valuenow')).toBe('320');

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

        await act(async () => {
            resizer.dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        });
        expect(split.style.getPropertyValue('--ws-rail-w')).toBe(`${PRODUCTS_RAIL_DEFAULT}px`);
        expect(window.localStorage.getItem(PRODUCTS_RAIL_STORAGE_KEY)).toBe(String(PRODUCTS_RAIL_DEFAULT));
    });

    it('按工艺路线渲染多级半成品树，展示多工序合并用量、支持多版本切换与草稿徽章，空态引导前往设计工艺路线', async () => {
        const { requests } = await mountProducts();

        const tree = await find(() => container.querySelector('[aria-label="关联半成品结构树"]'), 'subassembly tree');
        expect(tree.textContent).toContain('数据来源：版本 A2 · 工艺路线 V3');
        expect(tree.textContent).not.toContain('主模板：');
        expect(tree.textContent).toContain('电控箱总成');
        expect(tree.textContent).toContain('CTRL-BOX');
        expect(tree.textContent).toContain('3 套');
        expect(tree.textContent).toContain('工序 10 · 预装配、工序 20 · 主装集成');
        expect(tree.textContent).toContain('主控板组件');
        expect(tree.textContent).toContain('整机合计');
        expect(tree.textContent).toContain('6 块');

        // Collapse / expand controls
        const toggleBtn = tree.querySelector('button[aria-label="收起 电控箱总成 下级半成品"]');
        expect(toggleBtn.getAttribute('aria-expanded')).toBe('true');
        await act(async () => toggleBtn.click());
        expect(tree.textContent).not.toContain('主控板组件');

        const expandAll = [...container.querySelectorAll('button')].find((btn) => btn.textContent.trim() === '全部展开');
        await act(async () => expandAll.click());
        expect(tree.textContent).toContain('主控板组件');

        const collapseAll = [...container.querySelectorAll('button')].find((btn) => btn.textContent.trim() === '全部收起');
        await act(async () => collapseAll.click());
        expect(tree.textContent).not.toContain('主控板组件');

        // Multi-revision switcher dropdown: switch from A2 (published V3) to A3 (draft)
        const revSelect = await find(() => container.querySelector('select[aria-label="切换产品版本"]'), 'revision switcher');
        expect(revSelect.value).toBe('101');
        expect(revSelect.textContent).toContain('A2 · 工艺路线 V3（已发布）');
        expect(revSelect.textContent).toContain('A3 · 工艺路线草稿（草稿）');

        await act(async () => {
            revSelect.value = '102';
            revSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });

        await find(
            () => container.querySelector('[aria-label="关联半成品结构树"]')?.textContent.includes('版本 A3 · 工艺路线草稿')
                ? container.querySelector('[aria-label="关联半成品结构树"]')
                : null,
            'draft revision tree',
        );
        expect(requests.some((r) => r.path === '/products/10/subassembly-tree' && r.search === '?revision_id=102')).toBe(true);
        const draftTreeEl = container.querySelector('[aria-label="关联半成品结构树"]');
        expect(draftTreeEl.textContent).toContain('草稿');
        expect(draftTreeEl.textContent).toContain('版本 A3 · 工艺路线草稿');
        expect(draftTreeEl.textContent).toContain('4 块');

        // Switching to finished product without subassemblies shows route-designer empty state CTA
        const secondProductBtn = container.querySelector('button[data-product-id="11"]');
        await act(async () => secondProductBtn.click());
        await find(() => container.textContent.includes('暂未关联半成品') ? container : null, 'empty subassembly state');
        expect(container.textContent).toContain('工艺路线设计器');
        const routeCta = [...container.querySelectorAll('a')].find((a) => a.textContent.trim() === '前往设计工艺路线');
        expect(routeCta).toBeTruthy();
        expect(routeCta.getAttribute('href')).toBe('/mes/engineering/routes/111');
        expect(container.textContent).not.toContain('前往管理 BOM');
    });

    it('打开并关闭模板「管理 BOM」抽屉不再触发 subassembly-tree 重载', async () => {
        const { requests } = await mountProducts();
        await find(() => container.querySelector('[aria-label="关联半成品结构树"]'), 'initial tree');

        const initialTreeRequests = requests.filter((r) => r.path === '/products/10/subassembly-tree').length;
        expect(initialTreeRequests).toBe(1);

        const openBomBtn = await find(
            () => [...container.querySelectorAll('button')].find((btn) => btn.textContent.trim() === '管理 BOM'),
            'open bom button',
        );
        await act(async () => openBomBtn.click());

        const closeDrawerBtn = await find(
            () => container.querySelector('button[aria-label="关闭"]'),
            'close bom drawer button',
        );
        await act(async () => closeDrawerBtn.click());

        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 30)); });
        const afterCloseTreeRequests = requests.filter((r) => r.path === '/products/10/subassembly-tree').length;
        expect(afterCloseTreeRequests).toBe(initialTreeRequests);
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

        await act(async () => {
            kindSelect.value = 'finished';
            kindSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(railHeader.textContent).toContain('共 2 / 4 个产品');
        expect(container.querySelector('button[data-product-id="20"]')).toBeNull();

        await act(async () => {
            statusSelect.value = 'active';
            statusSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(railHeader.textContent).toContain('共 1 / 4 个产品');

        const semiJumpBtn = await find(
            () => [...container.querySelectorAll('button[title="点击查看该半成品"]')].find((btn) => btn.textContent.includes('电控箱总成')),
            'jump to semi-finished button',
        );
        await act(async () => semiJumpBtn.click());

        expect(kindSelect.value).toBe('');
        await find(() => container.querySelector('button[data-product-id="20"][aria-current="true"]'), 'selected semi-finished item');
        await find(() => container.textContent.includes('所属上级成品') ? container : null, 'used in parents card');
        expect(container.textContent).toContain('CDU-300');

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

    it('多版本半成品默认版本无子件时仍渲染卡片与版本下拉框，且文案清晰不歧义', async () => {
        const semiRevs = [
            {
                id: 211, code: 'B1', lifecycle_status: 'released',
                has_published_route: false, published_route_version: null, has_draft_route: true, route_status: 'draft', is_default: true,
            },
            {
                id: 212, code: 'B2', lifecycle_status: 'draft',
                has_published_route: false, published_route_version: null, has_draft_route: true, route_status: 'draft', is_default: false,
            },
        ];
        const semiDefaultEmptyTree = {
            root: {
                id: 21, code: 'PCB-MAIN', name: '主控板组件', product_kind: 'semi_finished', is_active: true,
                latest_revision_id: 211, latest_revision_code: 'B1', latest_revision_status: 'released',
                route_status: 'draft', published_route_version: null,
                source_revision_id: 211, source_revision_code: 'B1', source_route_version: 0, source_route_is_draft: true,
            },
            selected_revision: semiRevs[0],
            available_revisions: semiRevs,
            summary: { direct_count: 0, total_count: 0, unique_count: 0, max_depth: 0, has_cycle: false },
            children: [],
            used_in_parents: [
                { product_id: 20, code: 'CTRL-BOX', name: '电控箱总成', product_kind: 'semi_finished', is_active: true, quantity_per_unit: 2, unit_of_measure: '块', source_label: '工艺路线 · B1 V1' },
            ],
        };
        const semiDraftB2Tree = {
            ...semiDefaultEmptyTree,
            root: {
                ...semiDefaultEmptyTree.root,
                latest_revision_id: 212, latest_revision_code: 'B2', latest_revision_status: 'draft',
                source_revision_id: 212, source_revision_code: 'B2',
            },
            selected_revision: semiRevs[1],
            summary: { direct_count: 1, total_count: 1, unique_count: 1, max_depth: 1, has_cycle: false },
            children: [
                {
                    key: 'm:900:1:route_draft_bom:0',
                    product_id: null, code: 'MCU-MOD', name: '核心控制模组', product_kind: 'semi_finished',
                    is_active: true, unit_of_measure: '片', material_id: 900, tracking_type: 'serial',
                    supply_mode: 'factory_bind', quantity_per_unit: 1, cumulative_quantity: 1,
                    scrap_percentage: 0, per: 'unit', source_type: 'route_draft_bom',
                    source_label: '工艺路线 · B2 草稿',
                    step_number: 10, step_name: '贴片装配',
                    step_labels: ['工序 10 · 贴片装配'],
                    step_summary: '工序 10 · 贴片装配',
                    latest_revision_id: null, latest_revision_code: null, route_status: 'none', published_route_version: null,
                    depth: 1, cycle_detected: false, children: [],
                },
            ],
        };

        const { requests } = await mountProducts({
            'GET /products/21/subassembly-tree': semiDefaultEmptyTree,
            'GET /products/21/subassembly-tree?revision_id=212': semiDraftB2Tree,
        });

        const semiBtn = await find(() => container.querySelector('button[data-product-id="21"]'), 'semi-finished item');
        await act(async () => semiBtn.click());

        const revSelect = await find(() => container.querySelector('select[aria-label="切换产品版本"]'), 'semi-finished revision select');
        expect(container.textContent).toContain('下级半成品结构树');
        expect(container.textContent).toContain('所属上级成品');
        expect(revSelect.value).toBe('211');
        // P2-3: released product revision + draft route must show unambiguous wording
        expect(revSelect.textContent).toContain('B1 · 工艺路线草稿（已发布）');
        expect(revSelect.textContent).not.toContain('B1 · 草稿（已发布）');
        expect(revSelect.textContent).toContain('B2 · 工艺路线草稿（草稿）');

        await act(async () => {
            revSelect.value = '212';
            revSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });

        await find(() => container.textContent.includes('核心控制模组') ? container : null, 'B2 nested child');
        expect(requests.some((r) => r.path === '/products/21/subassembly-tree' && r.search === '?revision_id=212')).toBe(true);
    });

    it('切换产品 A→B→A 时重置版本选择不残留旧 revision_id，且切换版本期间保留下拉框不卸载失焦', async () => {
        let resolveSwitch;
        const switchPromise = new Promise((resolve) => { resolveSwitch = resolve; });

        const { requests } = await mountProducts({
            'GET /products/10/subassembly-tree?revision_id=102': () => switchPromise,
        });

        const revSelect = await find(() => container.querySelector('select[aria-label="切换产品版本"]'), 'initial revision select');
        revSelect.focus();
        expect(document.activeElement).toBe(revSelect);

        // Start revision switch (remains pending)
        await act(async () => {
            revSelect.value = '102';
            revSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });

        // P2-2: Select must NOT unmount or lose focus while loading
        const selectDuringLoad = container.querySelector('select[aria-label="切换产品版本"]');
        expect(selectDuringLoad).toBe(revSelect);
        expect(selectDuringLoad.getAttribute('aria-busy')).toBe('true');
        expect(selectDuringLoad.value).toBe('102');
        expect(document.activeElement).toBe(revSelect);
        expect(container.textContent).toContain('正在切换版本…');

        await act(async () => { resolveSwitch(cduDraftA3Tree); });
        await find(
            () => container.querySelector('[aria-label="关联半成品结构树"]')?.textContent.includes('版本 A3 · 工艺路线草稿')
                ? container.querySelector('[aria-label="关联半成品结构树"]')
                : null,
            'resolved A3 tree',
        );

        // P2-1: Switch A (id=10, rev=102) -> B (id=11) -> A (id=10): must request default without ?revision_id=102
        const beforeSwitchBackCount = requests.filter((r) => r.path === '/products/10/subassembly-tree').length;
        const productBBtn = container.querySelector('button[data-product-id="11"]');
        await act(async () => productBBtn.click());
        await find(() => container.textContent.includes('暂未关联半成品') ? container : null, 'product B empty tree');

        const productABtn = container.querySelector('button[data-product-id="10"]');
        await act(async () => productABtn.click());
        await find(
            () => container.querySelector('[aria-label="关联半成品结构树"]')?.textContent.includes('版本 A2 · 工艺路线 V3')
                ? container.querySelector('[aria-label="关联半成品结构树"]')
                : null,
            'product A default tree after return',
        );

        const productARequests = requests.filter((r) => r.path === '/products/10/subassembly-tree');
        expect(productARequests.length).toBeGreaterThan(beforeSwitchBackCount);
        expect(productARequests[productARequests.length - 1].search).toBe('');
    });
});
