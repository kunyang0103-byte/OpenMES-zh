// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import { BalancePanel } from '../pages/lineside/BalancePanel.jsx';
import StepInspectorDrawer from '../pages/engineering/StepInspectorDrawer.jsx';
import LinesWorkstationsPage from '../pages/engineering/LinesWorkstationsPage.jsx';
import ShippingPage from '../pages/shipping/ShippingPage.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';

const json = (data, meta) => Response.json({ ok: true, data, ...(meta && { meta }) });
const dialogMethods = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let container;
let root;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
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
        if (dialogMethods[method]) Object.defineProperty(HTMLDialogElement.prototype, method, dialogMethods[method]);
        else delete HTMLDialogElement.prototype[method];
    }
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function Ready({ children }) {
    return useAuth().status === 'authenticated' ? children : null;
}

async function waitFor(predicate, description = 'expected UI') {
    for (let attempt = 0; attempt < 60; attempt++) {
        const value = predicate();
        if (value) return value;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw new Error(`Missing ${description}. Rendered: ${container.textContent}`);
}

function button(label, scope = container) {
    return [...scope.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
}

function dialogByTitle(title) {
    return [...container.querySelectorAll('dialog[open]')].find((node) => (
        document.getElementById(node.getAttribute('aria-labelledby'))?.textContent === title
    ));
}

function field(label, scope = container) {
    const node = [...scope.querySelectorAll('label')].find((entry) => entry.textContent.trim() === label);
    return node?.control ?? (node?.htmlFor ? document.getElementById(node.htmlFor) : null);
}

async function click(target, scope = container) {
    const node = typeof target === 'string'
        ? await waitFor(() => {
            const match = button(target, scope);
            return match && !match.disabled ? match : null;
        }, `enabled button ${target}`)
        : target;
    expect(node).toBeTruthy();
    await act(async () => node.click());
}

async function change(input, value) {
    const proto = input.tagName === 'SELECT' ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
    await act(async () => {
        Object.getOwnPropertyDescriptor(proto, 'value').set.call(input, value);
        input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('车间/仓储/工程页去困惑 UX 提示与防混淆', () => {
    it('#13a 线边仓账面库存为空时展示签收入账与自动倒冲引导说明', async () => {
        await act(async () => root.render(
            <MotionConfig reducedMotion="never">
                <ToastProvider>
                    <BalancePanel
                        summary={{ balances: [], preassemblies: [] }}
                        filters={{}}
                        apply={vi.fn()}
                        selected={new Set()}
                        setSelected={vi.fn()}
                        canCreate={false}
                        canManage={false}
                        refresh={vi.fn()}
                    />
                </ToastProvider>
            </MotionConfig>,
        ));

        expect(container.querySelector('table[aria-label="账面库存"]')).toBeNull();
        expect(container.textContent).toContain(
            '暂无匹配的线边仓账面库存。线边仓仅在「仓库发料并完成产线/工位物料签收」后入账，随后在工位扫码绑料或一般件完工过站时自动倒冲扣减；请确认是否已完成签收，或调整筛选条件。',
        );
    });

    it('#13b & #7 工序编辑抽屉展示工位绑定方式场景说明与辅料清单 SOP 边界提示', async () => {
        const initialStep = {
            id: 'step_asm', name: '总装', number: 10, capability_id: 2, station_id: null, actions: [], consumables: [],
        };
        function Harness() {
            const [step, setStep] = useState(initialStep);
            const design = { line_id: 1, steps: [step], graph: { options: [], conditions: [], edges: [] } };
            const data = {
                selected_version: 0,
                crafts: [],
                stations: [{ id: 7, line_id: 1, code: 'WS-01', name: '一号工位' }],
                capabilities: [{ id: 2, code: 'ASM', name: '装配能力' }],
                actions: [],
            };
            return (
                <MotionConfig reducedMotion="never">
                    <StepInspectorDrawer
                        step={step}
                        revisionId={34}
                        data={data}
                        design={design}
                        problems={[]}
                        readOnly={false}
                        onClose={vi.fn()}
                        onChange={(updater) => setStep((current) => (typeof updater === 'function' ? updater(current) : { ...current, ...updater }))}
                        onRename={vi.fn()}
                        onRemove={vi.fn()}
                        onCondition={vi.fn()}
                        onSaveTemplate={vi.fn()}
                        onPresetStart={vi.fn()}
                    />
                </MotionConfig>
            );
        }

        await act(async () => root.render(<Harness />));

        expect(container.textContent).toContain(
            '产线仅固定单个工位执行时选「指定具体工位」；多个同能力工位并行分流时选「按工位设备能力映射」。',
        );
        const bindingSelect = field('工位绑定方式');
        expect(bindingSelect.value).toBe('capability');
        await change(bindingSelect, 'station');
        expect(field('指定工位')).toBeTruthy();

        const sopDetails = [...container.querySelectorAll('details')].find((node) => node.textContent.includes('富图文 SOP、工具与辅料'));
        expect(sopDetails).toBeTruthy();
        await act(async () => sopDetails.querySelector('summary').click());
        expect(sopDetails.textContent).toContain(
            '此处仅作工位 SOP 文本指导展示，不触发仓库发料与线边仓扣账；需走领料及完工倒冲的一般件请在左侧「BOM 分配」或产品主数据「管理 BOM」中配置。',
        );
        await click('添加辅料', sopDetails);
        expect(field('辅料名称', sopDetails)).toBeTruthy();
        await click('删除', sopDetails);
        expect(field('辅料名称', sopDetails)).toBeNull();
        await change(field('生产阶段'), 'offline');
        expect(field('生产阶段').value).toBe('offline');
        await change(field('生产阶段'), 'online');
        expect(field('生产阶段').value).toBe('online');
    });

    it('#6 工位抽屉默认折叠历史授权记录并保留展开编辑保存能力', async () => {
        const station = {
            id: 18, line_id: 1, code: 'WS-18', name: '主装工位', workstation_type_id: 10,
            execution_capacity: 1, is_active: true, terminal_paired: false,
            craft_bindings: [
                { qualification_id: 1, craft_ids: [101] },
                { qualification_id: 19, craft_ids: [] },
                { qualification_id: 46, craft_ids: [101] },
                { qualification_id: 61, craft_ids: [] },
                { qualification_id: 74, craft_ids: [] },
            ],
        };
        let savedPayload = null;
        vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
            const { pathname } = new URL(url, 'http://mes.test');
            if (pathname === '/api/mes/v1/me') {
                return json({ user: { id: 1 }, tenant_id: 9, permissions: ['execution.engineer', 'execution.supervise'] });
            }
            if (pathname === '/api/mes/v1/engineering/lines') {
                return json([{ id: 1, code: 'L1', name: '总装线', is_active: true, product_type_ids: [], product_types: [], workstations: [station] }]);
            }
            if (pathname === '/api/mes/v1/engineering/capabilities') {
                return json([{ id: 10, code: 'ASM', name: '装配', is_active: true, scope: 'system' }]);
            }
            if (pathname === '/api/mes/v1/engineering/crafts') {
                return json([
                    { id: 101, code: 'C1', name: '总装工', is_active: true },
                    { id: 102, code: 'C2', name: '接线工', is_active: true },
                ]);
            }
            if (pathname === '/api/mes/v1/engineering/workstations/18' && options.method === 'PATCH') {
                savedPayload = JSON.parse(options.body);
                return json({ ...station, ...savedPayload });
            }
            throw new Error(`Unexpected request ${options.method ?? 'GET'} ${pathname}`);
        }));

        await act(async () => root.render(
            <MotionConfig reducedMotion="never">
                <MemoryRouter>
                    <AuthProvider><Ready><LinesWorkstationsPage /></Ready></AuthProvider>
                </MemoryRouter>
            </MotionConfig>,
        ));

        await click('编辑工位');
        const drawer = await waitFor(() => dialogByTitle('编辑工位'), '编辑工位 drawer');
        const details = await waitFor(() => drawer.querySelector('details'), 'legacy craft bindings details');
        expect(details.open).toBe(false);
        expect(details.hasAttribute('open')).toBe(false);
        expect(details.querySelector('summary').textContent.trim()).toBe(
            '兼容历史工位授权记录（共 5 条，新人员工种请统一在「系统设置 → 车间工人与工牌」维护）',
        );

        await act(async () => details.querySelector('summary').click());
        await waitFor(() => details.querySelectorAll('fieldset').length === 5, '5 legacy craft fieldsets');
        const record19 = [...details.querySelectorAll('fieldset')].find((node) => node.querySelector('legend')?.textContent === '操作员工种 · 授权记录 #19');
        expect(record19).toBeTruthy();
        const checkbox = [...record19.querySelectorAll('label')].find((node) => node.textContent.includes('接线工')).querySelector('input');
        await click(checkbox);
        await act(async () => drawer.querySelector('form').requestSubmit());
        expect(savedPayload.craft_bindings).toEqual([{ qualification_id: 19, craft_ids: [102] }]);
    });

    it('#14 发运页销售行下拉区显示 ERP 销售行业务说明', async () => {
        vi.stubGlobal('fetch', vi.fn(async (url) => {
            const { pathname } = new URL(url, 'http://mes.test');
            if (pathname === '/api/mes/v1/shipping/shipments') return json([]);
            if (pathname === '/api/mes/v1/shipping/dispatch-scan') {
                return json({
                    unit_type: 'carton',
                    identifier: 'BOX-14',
                    rows: [{
                        serial: 'SN-14',
                        choices: [
                            { order_no: 'SO-14A', line_no: '10', customer_code: 'CUST-A', remaining_qty: 2 },
                            { order_no: 'SO-14B', line_no: '20', customer_code: 'CUST-B', remaining_qty: 1 },
                        ],
                    }],
                });
            }
            throw new Error(`Unexpected request ${pathname}`);
        }));

        await act(async () => root.render(
            <MotionConfig reducedMotion="never">
                <MemoryRouter><ShippingPage /></MemoryRouter>
            </MotionConfig>,
        ));

        const scanInput = field('清单扫描');
        await change(scanInput, 'BOX-14');
        await act(async () => scanInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));

        const details = await waitFor(() => container.querySelector('ul[aria-label="待建单容器"] details'), 'dispatch manifest details');
        expect(details.textContent).toContain(
            '销售行对应 ERP 销售订单明细行，用于校验客户/产品并冲减待发余量；若下拉为空，请核对 ERP 销售订单是否已同步且产品匹配。',
        );
        expect(field('销售行 · SN-14').value).toBe('');
    });

    it('#1 发料单扫码发料与批量发料在无可用放行批次时给出排查引导', async () => {
        const missingLine = {
            id: 51, line_no: 1, material_id: 3, material_code: 'PUMP-01', material_name: '循环泵', material_revision: 'A',
            step_no: 10, per_unit_qty: '1.0000', qty_requested: '2.0000', qty_issued: '0.0000', qty_received: '0.0000',
            qty_discrepancy: '0.0000', uom: '件', available_lots: [], execution_transfers: [],
        };
        const availableLine = {
            id: 52, line_no: 2, material_id: 4, material_code: 'VALVE-02', material_name: '电磁阀', material_revision: 'A',
            step_no: 10, per_unit_qty: '1.0000', qty_requested: '2.0000', qty_issued: '0.0000', qty_received: '0.0000',
            qty_discrepancy: '0.0000', uom: '件',
            available_lots: [{ id: 9, material_id: 4, revision: 'A', lot_number: 'LOT-OK', quantity_available: 5 }],
            execution_transfers: [],
        };
        const voucher = {
            id: 31, voucher_no: 'ISS-202612-31', voucher_type: 'auto_on_release', priority: 'normal', status: 'requested',
            work_order_id: 21, work_order: { id: 21, order_no: 'WO-21', planned_qty: 2 },
            lines: [missingLine, availableLine], execution_transfers: [],
        };
        const guidance = '所有启用原料/混合仓暂无可用放行批次；若刚完成来料收货，请先确认已完成 IQC 放行与上架。';

        vi.stubGlobal('fetch', vi.fn(async (url) => {
            const { pathname } = new URL(url, 'http://mes.test');
            if (pathname === '/api/mes/v1/me') {
                return json({ id: 7, name: '仓库员', tenant_id: 12, permissions: ['receiving.receive'], roles: [] });
            }
            if (pathname === '/api/mes/v1/warehouse/vouchers') return json({ vouchers: [voucher], counts: {} });
            if (pathname === '/api/mes/v1/warehouse/vouchers/31') return json(voucher);
            if (pathname === '/api/mes/v1/warehouse/substitutes') return json([]);
            throw new Error(`Unexpected request ${pathname}`);
        }));

        await act(async () => root.render(
            <MotionConfig reducedMotion="never">
                <MemoryRouter initialEntries={['/warehouse/issues?voucher=31']}>
                    <AuthProvider><Ready><ToastProvider><MaterialVouchersPage /></ToastProvider></Ready></AuthProvider>
                </MemoryRouter>
            </MotionConfig>,
        ));

        const issueButtons = await waitFor(() => {
            const buttons = [...container.querySelectorAll('table[aria-label="发料单明细"] tbody button')]
                .filter((node) => node.textContent.trim() === '仓库扫码发料');
            return buttons.length === 2 ? buttons : null;
        }, 'two issue buttons');

        await click(issueButtons[0]);
        const scanDrawer = await waitFor(() => dialogByTitle('仓库扫码发料'), '仓库扫码发料 drawer');
        expect(scanDrawer.textContent).toContain('当前没有可用的放行批次');
        expect(scanDrawer.textContent).toContain(guidance);
        await act(async () => scanDrawer.querySelector('[aria-label="关闭"]').click());

        await click('按 N 台套批量发料');
        const batchDrawer = await waitFor(() => dialogByTitle('按台套批量扫码发料'), '按台套批量扫码发料 drawer');
        const [firstRow, secondRow] = batchDrawer.querySelectorAll('.mes-batch-line');
        expect(firstRow.textContent).toContain('暂无可用批次');
        expect(firstRow.textContent).toContain(guidance);
        expect(firstRow.querySelector('input[type="checkbox"]').disabled).toBe(true);
        expect(secondRow.textContent).not.toContain(guidance);
        expect(secondRow.querySelector('input[type="checkbox"]').disabled).toBe(false);
    });
});
