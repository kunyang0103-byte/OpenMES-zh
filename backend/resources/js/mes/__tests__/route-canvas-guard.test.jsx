// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import RouteDesignerPage from '../pages/engineering/RouteDesignerPage.jsx';
import { sanitizeDesignForSave } from '../pages/engineering/routeGraphHelper.js';
import InventoryErpPage from '../pages/warehouse/InventoryErpPage.jsx';

const route = '/engineering/routes/34';
const material = { id: 12, code: 'SEAL', name: '密封圈', tracking_type: 'batch' };
const dialog = HTMLDialogElement.prototype;
const originalDialog = Object.getOwnPropertyDescriptors(dialog);
let root;
let container;
let unexpected;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    dialog.showModal = function () { this.setAttribute('open', ''); };
    dialog.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    unexpected = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    for (const method of ['showModal', 'close']) {
        if (originalDialog[method]) Object.defineProperty(dialog, method, originalDialog[method]);
        else delete dialog[method];
    }
    vi.unstubAllGlobals();
    expect(unexpected).toEqual([]);
});

async function mount(path, handler, permissions) {
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const request = new URL(url, location.origin).pathname.replace(/^\/api\/mes\/v1/, '');
        const data = request === '/me' ? { user: { id: 2 }, permissions, tenant_id: 1 } : handler(request, init);
        if (data === undefined) {
            unexpected.push(request);
            throw new Error('意外请求 ' + request);
        }
        return Response.json({ ok: true, data });
    }));
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}><AuthProvider><Routes>
        <Route path="/engineering/routes/:revisionId" element={<RouteDesignerPage />} />
        <Route path="/warehouse/inventory" element={<InventoryErpPage />} />
    </Routes></AuthProvider></MemoryRouter>));
}

const find = (selector) => container.querySelector(selector);
const button = (text) => [...container.querySelectorAll('button')].find((node) => node.textContent.trim().includes(text));
const exactButton = (text) => [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === text);

async function click(text) {
    const node = exactButton(text) ?? button(text);
    expect(node?.disabled, text).toBe(false);
    await act(async () => node.click());
}

async function mountRoute({ source = 'trial', editable = true } = {}) {
    const design = {
        title: '装配路线', source, steps: [
            { id: 'fit', name: '安装', number: 10, station_id: 7, capability_id: 2 },
            { id: 'check', name: '复核', number: 20, station_id: 7 },
        ],
        graph: { edges: [{ from: 'fit', to: 'check' }], positions: { fit: { x: 40, y: 200 }, check: { x: 325, y: 200 } } },
        bom: [source === 'trial' ? { id: 12, qty: '1', step_id: 'fit' } : { key: 'seal', step_id: 'fit' }],
    };
    const saved = [];
    await mount(route, (path, init) => {
        if (path === route) return {
            revision: { id: 34, revision_code: 'R1' }, product: { code: 'P', name: '成品' },
            draft: { design, token: 'draft-1' }, selected_version: 0, versions: [], design,
            materials: [material], erp_rows: [{ ...material, key: 'seal', qty: 1 }],
            stations: [{ id: 7, name: '一号工位' }], capabilities: [{ id: 2, name: '装配能力' }, { id: 3, name: '试压能力' }],
            inspection: { valid: true },
        };
        if (path === route + '/draft' && init.method === 'PUT') {
            const body = JSON.parse(init.body);
            saved.push(body.design);
            return { draft: { token: 'draft-2', design: body.design }, inspection: { valid: true },
                save: { request_id: body.request_id, previous_token: body.token, token: 'draft-2' } };
        }
    }, editable ? ['execution.engineer'] : ['view work orders']);
    return saved;
}

describe('路线画布与物料分配', () => {
    it.each(['trial', 'erp'])('%s 清理空采集设置，保留显式选择且不修改画布原始数据', (source) => {
        const row = source === 'trial' ? { id: 12, qty: '2.5000' } : { key: 'seal' };
        const modes = ['none', 'batch', 'serial', null, '', undefined];
        const design = { source, bom: modes.map((capture_mode) => ({ ...row, capture_mode })) };
        const saved = sanitizeDesignForSave(design);
        expect(saved.bom.slice(0, 3).map((item) => item.capture_mode)).toEqual(['none', 'batch', 'serial']);
        for (const entry of saved.bom.slice(3)) expect(entry).not.toHaveProperty('capture_mode');
        expect(saved.bom[0].qty).toBe(source === 'trial' ? '2.500' : undefined);
        expect(design.bom).toStrictEqual(modes.map((capture_mode) => ({ ...row, capture_mode })));
    });

    it('拖动节点松手后在画布保留新坐标并写入草稿', async () => {
        const saved = await mountRoute();
        const node = find('[data-node="fit"]');
        await act(async () => {
            node.dispatchEvent(new MouseEvent('mousedown', { button: 0, clientX: 100, clientY: 100, bubbles: true }));
        });
        await act(async () => {
            document.dispatchEvent(new MouseEvent('mousemove', { clientX: 270, clientY: 185, bubbles: true }));
        });
        await act(async () => {
            document.dispatchEvent(new MouseEvent('mouseup', { clientX: 270, clientY: 185, bubbles: true }));
        });
        expect(Number.parseInt(node.style.left, 10)).toBeGreaterThan(40);
        await click('保存草稿');
        expect(saved[0].graph.positions.fit.x).toBeGreaterThan(40);
    });

    it('只读画布忽略拖动且不显示保存按钮', async () => {
        const saved = await mountRoute({ editable: false });
        const node = find('[data-node="fit"]');
        await act(async () => {
            node.dispatchEvent(new MouseEvent('mousedown', { button: 0, clientX: 100, clientY: 100, bubbles: true }));
            document.dispatchEvent(new MouseEvent('mousemove', { clientX: 300, clientY: 100, bubbles: true }));
            document.dispatchEvent(new MouseEvent('mouseup', { clientX: 300, clientY: 100, bubbles: true }));
        });
        expect(node.style.left).toBe('40px');
        expect(exactButton('保存草稿')).toBeUndefined();
        expect(saved).toHaveLength(0);
    });

    it('节点和属性面板优先显示能力，切换能力后清空旧工位', async () => {
        const saved = await mountRoute();
        const node = find('[data-node="fit"]');
        expect(node.textContent).toContain('能力 · 装配能力');
        expect(node.textContent).not.toContain('一号工位');
        expect(find('[data-node="check"]').textContent).toContain('工位 · 一号工位');
        await act(async () => node.click());
        // Click header station/capability meta picker button
        await click('能力 · 装配能力');
        const capOpt = [...container.querySelectorAll('[role="option"]')].find((el) => el.textContent.includes('试压能力'));
        expect(capOpt).toBeTruthy();
        await act(async () => capOpt.click());
        expect(node.textContent).toContain('能力 · 试压能力');
        await click('保存草稿');
        expect(saved[0].steps[0]).toMatchObject({ capability_id: 3, station_id: null });
    });

    it('点击连线弹出悬浮操作条可删除连线并支持撤销', async () => {
        const saved = await mountRoute();
        const hit = find('[aria-label="fit → check"]');
        expect(hit).toBeTruthy();
        await act(async () => {
            hit.dispatchEvent(new MouseEvent('mousedown', { button: 0, bubbles: true }));
        });
        expect(find('.rd2-edge-tools').textContent).toContain('10 → 20');
        await click('删除连线');
        expect(find('[aria-label="fit → check"]')).toBeNull();
        expect(container.querySelectorAll('.rd-node')).toHaveLength(2);
        await click('保存草稿');
        expect(saved[0].graph.edges).toEqual([]);
    });

    it('只读路线点击连线不弹出删除工具条', async () => {
        await mountRoute({ editable: false });
        const hit = find('[aria-label="fit → check"]');
        await act(async () => {
            hit.dispatchEvent(new MouseEvent('mousedown', { button: 0, bubbles: true }));
        });
        expect(find('.rd2-edge-tools')).toBeNull();
        expect(find('[aria-label="fit → check"]')).toBeTruthy();
    });

    it.each(['trial', 'erp'])('%s 批次件默认仅发料，修改采集要求时保留手动指定的逐台绑定', async (source) => {
        const saved = await mountRoute({ source });
        await click('物料分配');
        const supplySelect = find('select[aria-label="密封圈 供料与绑定方式"]');
        expect(supplySelect.value).toBe('factory_consumable');
        await act(async () => {
            supplySelect.value = 'factory_bind';
            supplySelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        const captureSelect = find('select[aria-label="密封圈 追溯采集"]');
        await act(async () => {
            captureSelect.value = 'none';
            captureSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(supplySelect.value).toBe('factory_bind');
        await click('保存草稿');
        expect(saved[0].bom[0]).toMatchObject({
            ...(source === 'trial' ? { id: 12 } : { key: 'seal' }),
            step_id: 'fit', supply_mode: 'factory_bind', capture_mode: 'none',
        });
    });
});

describe('库存与 ERP 对账', () => {
    const serial = { ...material, tracking_type: 'serial' };
    async function inventory() {
        await mount('/warehouse/inventory', (path) => {
            if (path === '/warehouse/inventory/materials') return [
                { id: 31, lot_number: 'LOT-31', material: serial, serial_pool: { serial_deficit: 2 } },
                { id: 32, lot_number: 'LOT-32', material: serial, serial_pool: { serial_deficit: 0, available_registered: 5 } },
                { id: 33, lot_number: 'LOT-33', material },
            ];
            if (path === '/warehouse/lots/31/serials') return { lot_number: 'LOT-31', serials: [], serial_deficit: 2, supplementable_count: 2 };
            if (path === '/warehouse/erp/reconciliation') return { stock_documents: [
                { id: 1, document_no: 'S-1', erp_status: 'acknowledged', manual_reconciled: true },
                { id: 2, document_no: 'S-2', erp_status: 'pending', manual_reconciled: true, manual_erp_reference: 'M-2' },
                { id: 3, document_no: 'S-3', erp_status: 'pending' },
            ] };
        }, ['receiving.receive']);
    }

    it('仅序列号件显示缺码量或可用量，并可直接打开该批次补录', async () => {
        await inventory();
        const rows = container.querySelectorAll('table[aria-label="原料批次库存"] tbody tr');
        expect(rows[0].textContent).toContain('缺 2 个 SN');
        expect(rows[1].textContent).toContain('SN 已录 5');
        expect(rows[2].textContent).not.toContain('补录 / 打印 SN');
        await click('补录 / 打印 SN');
        expect(find('dialog[open]').textContent).toContain('批号 LOT-31');
    });

    it('正式回执优先于人工凭证，区分三种对账状态', async () => {
        await inventory();
        await click('ERP 同步与凭证对账');
        const rows = [...container.querySelectorAll('table[aria-label="库存单据对账"] tbody tr')];
        expect(rows.map((row) => row.querySelector('.mes-badge').textContent)).toEqual([
            'ERP 已自动同步', '人工已记凭证', '待 ERP 回执',
        ]);
        expect(rows[1].textContent).toContain('M-2');
        expect(rows[1].textContent).toContain('仍待 ERP 回执');
    });
});
