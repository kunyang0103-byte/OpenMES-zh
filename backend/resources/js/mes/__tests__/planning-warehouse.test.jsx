// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { Link, MemoryRouter, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import { canAccessPage, pages } from '../lib/navigation.js';
import PlanningPage from '../pages/planning/PlanningPage.jsx';
import ReceivingPage from '../pages/warehouse/ReceivingPage.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';
import InventoryErpPage from '../pages/warehouse/InventoryErpPage.jsx';

let container;
let root;
let fetcher;
let restoreDialog;
const json = (data, meta) => Response.json({ ok: true, data, ...(meta && { meta }) });
const listMeta = (total) => ({ page: 1, per_page: 25, last_page: 1, total });

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const prototype = HTMLDialogElement.prototype;
    const methods = Object.fromEntries(['showModal', 'close'].map((name) => [name, Object.getOwnPropertyDescriptor(prototype, name)]));
    Object.defineProperties(prototype, {
        showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
        close: { configurable: true, value() { this.removeAttribute('open'); } },
    });
    restoreDialog = () => Object.entries(methods).forEach(([name, descriptor]) => {
        if (descriptor) Object.defineProperty(prototype, name, descriptor);
        else delete prototype[name];
    });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    restoreDialog();
    sessionStorage.clear();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function SessionReady({ children }) {
    return useAuth().status === 'authenticated' ? children : null;
}

async function mount(Page, permissions, handler, { path = '/planning', roles = [] } = {}) {
    fetcher = vi.fn((request, options) => {
        const url = new URL(request, 'http://test.mes');
        if (url.pathname === '/api/mes/v1/me') return Promise.resolve(json({ id: 7, name: '产线测试员', tenant_id: 12, permissions, roles }));
        const response = handler(url, options);
        if (!response) throw new Error(`Unexpected ${options.method ?? 'GET'} ${url.pathname}${url.search}`);
        return Promise.resolve(response);
    });
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(
        <MotionConfig reducedMotion="never">
            <MemoryRouter initialEntries={[path]}>
                <AuthProvider><SessionReady><Page /></SessionReady></AuthProvider>
            </MemoryRouter>
        </MotionConfig>,
    ));
}

function button(label, scope = container) {
    const element = [...scope.querySelectorAll('button')].find((node) => node.textContent.trim() === label);
    if (!element) throw new Error(`Missing button ${label}`);
    return element;
}

function field(label, scope = container) {
    const element = [...scope.querySelectorAll('label')].find((node) => {
        const text = node.querySelector('textarea') ? node.querySelector('span').textContent : node.textContent;
        return text.trim() === label;
    })?.control
        ?? scope.querySelector(`[aria-label="${label}"]`);
    if (!element) throw new Error(`Missing field ${label}`);
    return element;
}

async function click(label, scope = container) {
    await act(async () => button(label, scope).click());
}

async function checkVoucherCancellation(blockedReason) {
    await click('更多');
    const item = button('取消发料单', container.querySelector('[role="menu"][aria-label="更多"]'));
    expect(item.disabled).toBe(Boolean(blockedReason));
    if (blockedReason) expect(item.title).toBe(blockedReason);
    await click('更多');
}

async function change(label, value, scope = container) {
    const element = field(label, scope);
    const prototype = Object.getPrototypeOf(element);
    await act(async () => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(element, value);
        element.dispatchEvent(new Event(element instanceof HTMLSelectElement ? 'change' : 'input', { bubbles: true }));
    });
}

describe('生产计划与仓库', () => {
    it('销售单深链首个请求就带查询词，切换或移除 q 后回到第一页', async () => {
        const queries = [];
        function PlanningLinks() {
            return <>
                <Link to="/planning?q=SO-B">另一个销售单</Link><Link to="/planning">移除搜索条件</Link>
                <PlanningPage />
            </>;
        }
        await mount(PlanningLinks, ['view work orders'], (url) => {
            if (url.pathname.endsWith('/planning/options')) return json({});
            if (url.pathname.endsWith('/planning/orders')) {
                queries.push([url.searchParams.get('q'), url.searchParams.get('page')]);
                return json([], { ...listMeta(30), last_page: 2 });
            }
        }, { path: '/planning?q=SO%2FA%2B1' });
        expect(field('搜索工单').value).toBe('SO/A+1');
        expect(queries).toEqual([['SO/A+1', '1']]);
        await click('下一页');
        expect(queries.at(-1)).toEqual(['SO/A+1', '2']);
        await act(async () => container.querySelector('a[href="/planning?q=SO-B"]').click());
        expect(field('搜索工单').value).toBe('SO-B');
        expect(queries.at(-1)).toEqual(['SO-B', '1']);
        await act(async () => container.querySelector('a[href="/planning"]').click());
        expect(field('搜索工单').value).toBe('');
        expect(queries.at(-1)).toEqual([null, '1']);
    });

    it('连续跨供应商扫描采购单和电子送货单，仅保留手工限定的供应商', async () => {
        const queries = [];
        await mount(ReceivingPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/receipts')) return json([], listMeta(0));
            const supplier = url.searchParams.get('supplier_code');
            if (url.pathname.endsWith('/purchase-lines')) {
                const code = url.searchParams.get('order_no');
                queries.push([code, supplier]);
                if (code.startsWith('SHD-')) return json([]);
                return json([{ order_no: code, line_no: '1', supplier_code: 'SUP-' + code.slice(3),
                    material: { code: 'MAT' }, receivable: true, remaining_qty: 1 }]);
            }
            if (url.pathname.endsWith('/delivery')) {
                const code = url.searchParams.get('barcode');
                queries.push([code, supplier]);
                return json({ header: { supplier_code: 'SUP-C', delivery_no: code, delivery_date: '2026-12-03' },
                    rows: [{ delivery_line_no: '1', order_no: 'PO-C', material_code: 'MAT-C', expected_qty: '1' }] });
            }
        }, { path: '/warehouse/receiving' });
        async function scan(code) {
            await change('采购单号 / 电子送货单号', code);
            await click('查单');
        }
        await scan('PO-A');
        expect(field('供应商编码').value).toBe('SUP-A');
        await scan('PO-B');
        expect(field('供应商编码').value).toBe('SUP-B');
        await scan('SHD-03');
        expect(field('供应商编码').value).toBe('SUP-C');
        expect(field('送货单号').value).toBe('SHD-03');
        await scan('PO-D');
        expect(field('送货单号').value).toBe('');
        expect(field('送货日期').value).toBe('');
        await change('供应商编码', 'SUP-C');
        await scan('SHD-04');
        await change('供应商编码', '');
        await scan('PO-A');
        expect(queries).toEqual([
            ['PO-A', null], ['PO-B', null], ['SHD-03', null], ['SHD-03', null], ['PO-D', null],
            ['SHD-04', 'SUP-C'], ['SHD-04', 'SUP-C'], ['PO-A', null],
        ]);
        expect(field('供应商编码').value).toBe('SUP-A');
    });

    it.each([['receiving.close', false], ['receiving.receive', true]])('%s 的收货标签链接与右键菜单使用相同权限', async (permission, printable) => {
        const receipt = { id: 95, delivery_no: 'DN-95', delivery_line_no: '1', supplier_code: 'SUP', received_qty: 1,
            intake_hold: 'over', status: 'pending', label_url: '/operator/receiving/95/label' };
        await mount(ReceivingPage, [permission], (url) => {
            if (url.pathname.endsWith('/receipts')) return json([receipt], listMeta(1));
        }, { path: '/warehouse/receiving' });
        const row = container.querySelector('tbody tr');
        expect(row.textContent).toContain('DN-95');
        expect(Boolean(row.querySelector('a[href="/operator/receiving/95/label"]'))).toBe(printable);
        await act(async () => row.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true })));
        const menu = document.querySelector('[role="menu"]');
        expect(menu.textContent.includes('打印标签')).toBe(printable);
        if (!printable) expect(menu.textContent).toContain('采购匹配核对');
    });

    it('采购核对超收后解除挂起，允许有权限的人员短关余量', async () => {
        let receipt = { id: 45, delivery_no: 'DN-O', delivery_line_no: '1', supplier_code: 'S', purchase_line_id: 4,
            row: { order_no: 'PO-O', purchase_line_no: '1', material_code: 'PUMP' },
            status: 'pending', intake_hold: 'over', receiving_state: 'over', received_qty: '5.000' };
        await mount(ReceivingPage, ['receiving.close'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json([receipt], { ...listMeta(1), counts: { all: 1 } });
            if (url.pathname.endsWith('/purchase-lines')) return json([{ id: 4, receivable: true, material: { code: 'PUMP' } }], listMeta(1));
            if (url.pathname.endsWith('/receipts/45/review')) {
                expect(JSON.parse(options.body)).toEqual({ purchase_line_id: 4, purchase_review_note: '已核对实物' });
                receipt = { ...receipt, intake_hold: null, receiving_state: 'pending_putaway', status: 'pending_putaway' };
                return json({ receipt });
            }
            if (url.pathname.endsWith('/purchase-lines/4/close')) {
                expect(JSON.parse(options.body)).toEqual({ close_reason: '余量取消' });
                receipt = { ...receipt, purchase_line_closed: true };
                return json({});
            }
        }, { path: '/warehouse/receiving' });
        expect(container.textContent).toContain('实收超量');
        await click('采购匹配核对');
        await change('采购核对说明', '已核对实物');
        await click('确认', container.querySelector('dialog[open]'));
        expect(receipt.intake_hold).toBeNull();
        await click('短关采购行');
        await change('短关原因', '余量取消');
        await click('确认', container.querySelector('dialog[open]'));
        expect(receipt.purchase_line_closed).toBe(true);
    });

    it('精确单号深链打开已取消发料单，保留独立已取消队列', async () => {
        const cancelled = { id: 32, voucher_no: 'ISS-CANCELLED-32', status: 'cancelled', lines: [],
            requested_by: 6, requested_by_name: '杨师傅', work_order: { order_no: 'WO-C' } };
        await mount(MaterialVouchersPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/vouchers')) {
                const match = url.searchParams.get('voucher_no') === cancelled.voucher_no || url.searchParams.get('status') === 'cancelled';
                return json({ vouchers: match ? [cancelled] : [], counts: { cancelled: 1 } }, listMeta(match ? 1 : 0));
            }
            if (url.pathname.endsWith('/vouchers/32')) return json(cancelled);
            if (url.pathname.endsWith('/substitutes')) return json([], listMeta(0));
        }, { path: '/warehouse/issues?voucher=ISS-CANCELLED-32' });
        expect(container.textContent).toContain('杨师傅');
        expect(container.textContent).not.toContain('请领 #6');
        expect(container.textContent).not.toContain('生产发起领料单');
        await click('已取消 1');
        expect(fetcher.mock.calls.some(([url]) => url.includes('status=cancelled'))).toBe(true);
    });

    it.each(['ISS-OUTSIDE', '31'])('深链 %s 直达后切换队列、搜索和清除工单筛选均跟随首单，空队列清除详情', async (link) => {
        const vouchers = ['OUTSIDE', 'FIRST', 'SECOND', 'SEARCH', 'ALL'].map((code, index) => ({
            id: 31 + index, voucher_no: `ISS-${code}`, status: index ? 'requested' : 'cancelled', lines: [],
        }));
        const [outside, first, second, match, all] = vouchers;
        let empty = false;
        function QueuePage() {
            const { search } = useLocation();
            return <><output data-queue-search>{search}</output><MaterialVouchersPage /></>;
        }
        await mount(QueuePage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/vouchers')) {
                const params = url.searchParams;
                let rows = [];
                if (params.get('voucher_no') === outside.voucher_no) rows = [outside];
                else if (!empty && params.get('status') === 'requested') {
                    if (!params.has('q')) rows = [first, second];
                    else if (params.get('q') === '泵体') rows = params.has('work_order_id') ? [match] : [all, match];
                }
                return json({ vouchers: rows, counts: { requested: 2 } }, listMeta(rows.length));
            }
            const row = vouchers.find((item) => url.pathname.endsWith('/vouchers/' + item.id));
            if (row) return json(row);
        }, { path: `/warehouse/issues?voucher=${link}&work_order_id=42&view=queue` });
        const search = () => new URLSearchParams(container.querySelector('[data-queue-search]').textContent);
        const detail = () => container.querySelector('.mes-voucher-document h2 span')?.textContent;
        const selectRow = async (index) => act(async () => container.querySelectorAll('.mes-voucher-queue button')[index].click());
        expect(detail()).toBe(outside.voucher_no);
        await click('待备料 2');
        expect(detail()).toBe(first.voucher_no);
        expect(Object.fromEntries(search())).toEqual({ work_order_id: '42', view: 'queue' });
        await selectRow(1);
        expect(detail()).toBe(second.voucher_no);
        expect(search().get('voucher')).toBe(String(second.id));
        await change('搜索发料单', ' 泵体 ');
        await click('查询');
        expect(detail()).toBe(match.voucher_no);
        expect(search().has('voucher')).toBe(false);
        await selectRow(0);
        await click('清除工单筛选');
        expect(detail()).toBe(all.voucher_no);
        expect(Object.fromEntries(search())).toEqual({ view: 'queue' });
        empty = true;
        await click('查询');
        expect(container.textContent).toContain('当前队列无单据');
        expect(container.querySelector('.mes-voucher-detail').textContent).toContain('选择一张发料单');
        expect(container.querySelector('.mes-voucher-document')).toBeNull();
    });

    it('无深链时切入空队列会中止旧单据请求，迟到的详情不能重新出现', async () => {
        const previous = { id: 21, voucher_no: 'ISS-PREVIOUS', status: 'requested', lines: [] };
        let resolveDetail;
        let detailSignal;
        await mount(MaterialVouchersPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/vouchers')) {
                const rows = url.searchParams.get('status') === 'closed' ? [] : [previous];
                return json({ vouchers: rows, counts: { closed: 0 } }, listMeta(rows.length));
            }
            if (url.pathname.endsWith('/vouchers/21')) {
                detailSignal = options.signal;
                return new Promise((resolve) => { resolveDetail = resolve; });
            }
        }, { path: '/warehouse/issues' });
        await click('已关闭 0');
        expect(detailSignal.aborted).toBe(true);
        await act(async () => resolveDetail(json(previous)));
        expect(container.textContent).not.toContain(previous.voucher_no);
        expect(container.querySelector('.mes-voucher-detail').textContent).toContain('选择一张发料单');
    });

    it('discards a slow delivery response when a newer purchase filter is submitted', async () => {
        let finishDelivery;
        let deliverySignal;
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json([], { ...listMeta(0), counts: { all: 0 }, today_summary: { received_lines: 0, put_away_lines: 0, pending_putaway: 0 }, bins: [] });
            if (url.pathname.endsWith('/delivery')) {
                deliverySignal = options.signal;
                return new Promise((resolve) => { finishDelivery = resolve; });
            }
            if (url.pathname.endsWith('/purchase-lines')) {
                const orderNo = url.searchParams.get('order_no');
                if (orderNo === 'DN-OLD') return json([]);
                return json([{ receivable: true, order_no: 'PO-NEW', line_no: '10', supplier_code: 'SUP', material: { code: 'NEW' }, remaining_qty: 1 }]);
            }
        });

        await change('采购单号 / 电子送货单号', 'DN-OLD');
        await click('查单');
        await change('采购单号 / 电子送货单号', 'PO-NEW');
        await click('查单');
        expect(deliverySignal.aborted).toBe(true);
        await act(async () => finishDelivery(json({
            header: { supplier_code: 'SUP', delivery_no: 'DN-OLD' },
            rows: [{ delivery_line_no: '20', order_no: 'PO-OLD', material_code: 'OLD', expected_qty: '1.000' }],
        })));

        expect(field('采购单号 / 电子送货单号').value).toBe('PO-NEW');
        expect(container.textContent).toContain('PO-NEW');
        expect(container.textContent).not.toContain('PO-OLD');
    });

    it('discards a slow purchase-line response when the purchase filter is edited', async () => {
        let finishLookup;
        let signal;
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json([], { ...listMeta(0), counts: { all: 0 }, today_summary: { received_lines: 0, put_away_lines: 0, pending_putaway: 0 }, bins: [] });
            if (url.pathname.endsWith('/purchase-lines')) {
                signal = options.signal;
                return new Promise((resolve) => { finishLookup = resolve; });
            }
        });

        await change('采购单号 / 电子送货单号', 'PO-OLD');
        await click('查单');
        await change('采购单号 / 电子送货单号', 'PO-NEW');
        await act(async () => finishLookup(json([
            { receivable: true, order_no: 'PO-OLD', line_no: '10', material: { code: 'OLD' }, remaining_qty: 1 },
        ])));

        expect(signal.aborted).toBe(true);
        expect(field('采购单号 / 电子送货单号').value).toBe('PO-NEW');
        expect(container.textContent).not.toContain('PO-OLD');
    });

    it('超销售余量时仍能下达，并链接自动发料单', async () => {
        const auto = { id: 81, voucher_no: 'ISS-202612-RELEASE', status: 'requested' };
        const order = {
            id: 21, order_no: 'WO-21', status: 'ACCEPTED', planned_qty: 10, launched_qty: 0, completed_qty: 0, unlaunched_qty: 10,
            product: { code: 'CDU', name: '冷却机组' }, revision: { revision_code: 'B' }, line: { id: 5, code: 'L-5', name: '装配线' },
            sales_line_id: 15, sales_order: 'SO-15', vouchers: [auto],
        };
        let released = false;
        await mount(PlanningPage, ['create work orders'], (url, options) => {
            if (url.pathname.endsWith('/options')) return json({
                lines: [order.line],
                revisions: [{ id: 42, label: 'CDU / B', bom_status: 'published', line_ids: [5], product: order.product }],
            });
            if (url.pathname.endsWith('/readiness-preview')) {
                expect(Object.fromEntries(url.searchParams)).toEqual({ revision_id: '42', quantity: '10', line_id: '5' });
                return json({ is_ready: false, shortage_items_count: 1, binding_shortage_count: 1, consumable_shortage_count: 0,
                    steps: [{ step_no: 1, step_name: '装泵', items: [{ material_code: 'PUMP', required_qty: 10, warehouse_available_qty: 7, shortage_qty: 3 }] }] });
            }
            if (url.pathname.endsWith('/sales-lines')) {
                expect(url.searchParams.get('order_no')).toBe('SO-15');
                expect(url.searchParams.get('revision_id')).toBe('42');
                return json([{ id: 15, order_no: 'SO-15', line_no: '10', remaining: 4, customer_code: 'BUYER' }]);
            }
            if (url.pathname.endsWith('/orders') && options.method === 'POST') {
                expect(JSON.parse(options.body)).toEqual({ revision_id: 42, line_id: 5, plan_ref: 'WO-21', quantity: 10, sales_line_id: 15, sales_order: 'SO-15' });
                released = true;
                return json({ orders: [order], vouchers: [auto], warning: '销售行 SO-15/10 计划余量 4 台，工单已下达。' });
            }
            if (url.pathname.endsWith('/orders')) return json(released ? [order] : [], listMeta(Number(released)));
        });

        await click('下达生产工单');
        const drawer = container.querySelector('dialog[open]');
        await change('工单号 / 计划编号', 'WO-21', drawer);
        await change('已发布产品版本', '42', drawer);
        expect(field('生产线', drawer).value).toBe('5');
        await change('计划数量', '10', drawer);
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 350)); });
        for (const text of ['齐套预检发现 1 项缺料', '工序 1 · 装泵', 'PUMP', '缺 3']) expect(drawer.textContent).toContain(text);
        await change('ERP 销售单号（选填）', 'SO-15', drawer);
        await click('查询销售行', drawer);
        expect(drawer.textContent).toContain('超销售余量提醒');
        expect(button('确认下达', drawer).disabled).toBe(false);

        await click('确认下达', drawer);
        const banner = [...container.querySelectorAll('[role="status"]')].find((node) => node.textContent.includes('已下达 1 张生产工单'));
        expect(banner.textContent).toContain('自动生成的仓库待备料发料单');
        const link = banner.querySelector('a[href="/warehouse/issues?voucher=81"]');
        expect(link.textContent).toBe('ISS-202612-RELEASE');
        expect(container.textContent).toContain('计划余量 4 台，工单已下达');
        expect(container.querySelector('a[href="/orders/21"]').textContent).toBe('WO-21');
    });

    it('锁定有草稿或暂存行的抬头，整单回滚时标记服务端指定的行', async () => {
        const scanHeader = { supplier_code: 'SUP-1', delivery_no: 'DN-24', delivery_date: '2026-12-04' };
        const row = {
            order_no: 'PO-9', material_code: 'PUMP', material_revision: 'A', purchase_line_no: '20',
            organization_code: 'CN', received_qty: '2.000', expected_qty: '2.000',
        };
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json([], { ...listMeta(0), counts: { all: 0 }, today_summary: { received_lines: 0, put_away_lines: 0, pending_putaway: 0 }, bins: [] });
            if (!url.pathname.endsWith('/intake-delivery')) return;
            const input = JSON.parse(options.body);
            expect(input.header).toEqual(scanHeader);
            expect(input.rows.map(({ delivery_line_no }) => delivery_line_no)).toEqual(['10', '20']);
            expect(input.rows.every((item) => !('id' in item))).toBe(true);
            return Response.json({ ok: false, code: 'VALIDATION_FAILED', message: 'Invalid', errors: {
                'rows.1.supplier_lots': ['供应商批次数量合计与实收不符。'],
            } }, { status: 422 });
        });

        for (const delivery_line_no of ['10', '20']) {
            await change('采购单号 / 电子送货单号', JSON.stringify({ header: scanHeader, row: { ...row, delivery_line_no } }));
            await click('查单');
            expect(field('供应商编码').disabled).toBe(true);
            expect(field('送货日期').disabled).toBe(true);
            expect(container.textContent).toContain('送货单抬头已锁定');
        }

        await click('移除');
        await click('撤销移除');
        expect(field('送货单号').value).toBe('DN-24');
        await click('确认收货（2 行）');
        expect(container.querySelector('[role="alert"]').textContent).toContain('已回滚。请修正第 2 行');
        const failed = container.querySelector('tr[aria-invalid="true"]');
        expect(failed.cells[0].textContent).toBe('2');
        expect(failed.cells[1].textContent).toBe('20');
        expect(failed.textContent).toContain('供应商批次数量合计与实收不符');
        expect(field('送货单号').disabled).toBe(true);
        await click('清空换单');
        expect(field('送货单号').disabled).toBe(false);
        expect(field('送货单号').value).toBe('');
    });

    it('显示队列计数，发料后锁定取消，并登记短收差异', async () => {
        const base = {
            id: 31, voucher_no: 'ISS-202612-31', voucher_type: 'auto_on_release', priority: 'urgent', status: 'requested',
            work_order_id: 21, work_order: { id: 21, order_no: 'WO-21' }, release_id: 82,
            requested_by: 3, requested_at: '2026-12-04T00:15:00Z',
        };
        const line = {
            id: 51, line_no: 1, material_code: 'PUMP', material_name: '循环泵', material_id: 3, material_revision: 'A', step_no: 2,
            qty_requested: '10.0000', qty_issued: '0.0000', qty_received: '0.0000', qty_discrepancy: '0.0000', uom: '件',
            available_lots: [{ id: 11, lot_number: 'LOT-9', material_id: 3, revision: 'A', quantity_available: 12, substitute_approval_ids: [] }],
            execution_transfers: [],
        };
        let voucher = { ...base, lines: [line], execution_transfers: [] };
        const movement = { id: 66, voucher_line_id: 51, lot: 'LOT-9', quantity: '10.000', issued_by: 8, signed_at: null };
        await mount(MaterialVouchersPage, ['receiving.receive', 'execution.material_sign'], (url, options) => {
            if (url.pathname.endsWith('/substitutes')) return json([], listMeta(0));
            if (url.pathname.endsWith('/vouchers')) return json({
                vouchers: [{ ...base, status: voucher.status }],
                counts: { urgent: 2, requested: voucher.status === 'requested' ? 3 : 2, issued: voucher.status === 'issued' ? 1 : 0,
                    discrepancy: voucher.status === 'discrepancy' ? 1 : 0, closed: 1 },
            }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.pathname.endsWith('/lines/51/issue')) {
                expect(JSON.parse(options.body)).toEqual({ lot: 'LOT-9', quantity: '10', reference: expect.any(String) });
                voucher = { ...base, status: 'issued', lines: [{ ...line, qty_issued: '10.0000', execution_transfers: [movement] }], execution_transfers: [movement] };
                return json(voucher);
            }
            if (url.pathname.endsWith('/lines/51/receive')) {
                expect(JSON.parse(options.body)).toEqual({ lot: 'LOT-9', quantity: '9', transfer_id: 66, discrepancy_reason: '少一件' });
                const signed = { ...movement, signed_at: '2026-12-04T00:20:00Z', received_qty: '9.000' };
                voucher = { ...base, status: 'discrepancy', execution_transfers: [signed],
                    lines: [{ ...line, qty_issued: '10.0000', qty_received: '9.0000', qty_discrepancy: '1.0000', discrepancy_reason: '少一件', execution_transfers: [signed] }] };
                return json(voucher);
            }
        }, { path: '/warehouse/issues?voucher=31' });

        expect(button('全部 4')).toBeTruthy();
        expect(button('紧急补发 2')).toBeTruthy();
        expect(button('待备料 3')).toBeTruthy();
        await checkVoucherCancellation();
        expect(container.querySelector('table[aria-label="发料单明细"]').textContent).toContain('工序 2');
        await click('仓库扫码发料');
        const issue = container.querySelector('dialog[open]');
        await change('扫描批次条码', 'LOT-X', issue);
        expect(issue.textContent).toContain('未匹配到本行可发料批次');
        await change('扫描批次条码', ' loT- 9 ', issue);
        expect(issue.textContent).not.toContain('未匹配到本行可发料批次');
        await change('本次发料数量', '10', issue);
        await click('确认仓库发料', issue);
        await checkVoucherCancellation('已有发料记录，不能取消');
        expect(button('待产线签收 1')).toBeTruthy();

        await click('产线扫码核量签收');
        const receive = [...container.querySelectorAll('dialog[open]')].find((node) => node.textContent.includes('产线签收员'));
        await change('扫描批次条码', 'LOT-9', receive);
        await change('实点签收数量', '9', receive);
        expect(receive.textContent).toContain('发 10 / 实收 9 / 差异 1');
        expect(field('差异原因', receive).required).toBe(true);
        await change('差异原因', '少一件', receive);
        await click('确认产线签收', receive);
        expect(container.querySelector('.mes-voucher-document').textContent).toContain('少一件');
        expect(button('差异待核 1')).toBeTruthy();
        await checkVoucherCancellation('已有发料记录，不能取消');
    });

    it.each(['execution.operate', 'execution.material_sign'])('%s 不能取消未发料的工单下达自动发料单', async (permission) => {
        const voucher = { id: 31, voucher_no: 'ISS-31', voucher_type: 'auto_on_release', work_order_id: 21, status: 'requested', lines: [] };
        await mount(MaterialVouchersPage, [permission], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
        }, { path: '/warehouse/issues?voucher=31' });
        const actions = [...container.querySelectorAll('.mes-voucher-document button')].map((node) => node.textContent.trim());
        expect(actions).toContain(permission === 'execution.material_sign' ? '打印 / 导出' : '打印发料单（网页）');
        expect(actions).not.toContain('更多');
        expect(actions).not.toContain('取消发料单');
    });

    it.each([
        ['receiving.receive', 'auto_on_release'],
        ['receiving.receive', 'production_request'],
        ['receiving.receive', 'emergency_reissue'],
        ['execution.operate', 'production_request'],
        ['execution.operate', 'emergency_reissue'],
        ['execution.material_sign', 'production_request'],
        ['execution.material_sign', 'emergency_reissue'],
    ])('%s 可填写原因取消未发料的 %s 单据，取消后禁用入口', async (permission, voucher_type) => {
        let voucher = { id: 31, voucher_no: 'ISS-31', voucher_type, work_order_id: 21, status: 'requested', lines: [] };
        let submitted;
        await mount(MaterialVouchersPage, [permission], (url, options) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.pathname.endsWith('/vouchers/31/cancel') && options.method === 'POST') {
                submitted = JSON.parse(options.body);
                voucher = { ...voucher, status: 'cancelled' };
                return json(voucher);
            }
        }, { path: '/warehouse/issues?voucher=31' });
        await click('更多');
        expect(button('取消发料单').disabled).toBe(false);
        await click('取消发料单');
        const modal = container.querySelector('dialog[open]');
        await change('原因', '重复领料', modal);
        await click('确认', modal);
        expect(submitted).toEqual({ reason: '重复领料' });
        await checkVoucherCancellation('单据已关闭或取消');
    });

    it('多台工单可按单台或剩余数量填入发料数量，且不超过所选批次库存', async () => {
        const line = {
            id: 51, material_code: 'PUMP', material_id: 3, uom: '件',
            qty_requested: '6.0000', qty_issued: '0.0000', per_unit_qty: '2.0000',
            available_lots: [
                { id: 11, lot_number: 'LOT-9', material_id: 3, quantity_available: 12 },
                { id: 12, lot_number: 'LOT-10', material_id: 3, quantity_available: 1 },
                { id: 13, lot_number: 'LOT-SUB', material_id: 4, quantity_available: 8, substitute_approval_ids: [7] },
            ],
        };
        let voucher = {
            id: 31, voucher_no: 'ISS-31', voucher_type: 'auto_on_release', status: 'requested',
            work_order_id: 21, work_order: { id: 21, planned_qty: 3 }, lines: [line],
        };
        let issued;
        await mount(MaterialVouchersPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.pathname.endsWith('/substitutes')) return json([], listMeta(0));
            if (url.pathname.endsWith('/vouchers/31/lines/51/issue') && options.method === 'POST') {
                issued = JSON.parse(options.body);
                voucher = { ...voucher, status: 'picking', lines: [{ ...line, qty_issued: '2.0000' }] };
                return json(voucher);
            }
        }, { path: '/warehouse/issues?voucher=31' });

        expect(container.querySelector('table[aria-label="发料单明细"]').textContent).toContain('单台 2 件');
        await click('仓库扫码发料');
        const issue = container.querySelector('dialog[open]');
        const amount = field('本次发料数量', issue);
        expect(button('按 1 台发料（2）', issue)).toBeTruthy();
        await click('按剩余全发（6）', issue);
        expect(amount.value).toBe('6');
        await click('LOT-10 · 1.000', issue);
        await click('按 1 台发料（1）', issue);
        expect(amount.value).toBe('1');
        expect(button('按剩余全发（1）', issue)).toBeTruthy();
        await click('LOT-SUB · 8.000', issue);
        expect(issue.textContent).toContain('替代料批准');
        expect(issue.textContent).not.toContain('按 1 台发料');
        expect(issue.textContent).not.toContain('按剩余全发');
        await click('LOT-9 · 12.000', issue);
        expect(button('按剩余全发（6）', issue)).toBeTruthy();
        await click('按 1 台发料（2）', issue);
        expect(amount.value).toBe('2');
        await click('确认仓库发料', issue);
        expect(issued).toEqual({ lot: 'LOT-9', quantity: '2', reference: expect.any(String) });
    });

    it.each([
        [{ over_issued_qty: '7.0000' }, '7'],
        [{ qty_written_off: '0.2500', qty_returned: '0.7499' }, '6.0001'],
    ])('工单减量后已签收物料提示超发 %j 并隐藏发料入口', async (quantities, excess) => {
        const voucher = {
            id: 31, voucher_no: 'ISS-31', voucher_type: 'auto_on_release', work_order_id: 21, status: 'received',
            lines: [{ id: 51, material_code: 'PUMP', uom: '件', qty_requested: '3.0000', qty_issued: '10.0000',
                qty_received: '10.0000', ...quantities }],
        };
        await mount(MaterialVouchersPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
        }, { path: '/warehouse/issues?voucher=31' });
        const details = container.querySelector('table[aria-label="发料单明细"]');
        expect(details.querySelector('.mes-badge--warning').textContent).toBe(`减量超发 ${excess} 件（请退料）`);
        expect(details.textContent).not.toContain('仓库扫码发料');
    });

    it.each(['auto_on_release', 'emergency_reissue'])('%s 核销和退料后恢复发料入口与四位小数额度', async (voucher_type) => {
        const voucher = { id: 31, voucher_no: 'ISS-31', voucher_type, work_order_id: 21, work_order: { planned_qty: 10 }, status: 'picking', lines: [{
            id: 51, material_code: 'PUMP', material_id: 3, qty_requested: '10', qty_issued: '10',
            qty_written_off: '1.0001', qty_returned: '0.25', per_unit_qty: '1.0000', uom: '件',
            available_lots: [{ id: 11, lot_number: 'LOT-9', material_id: 3, quantity_available: 12 }],
        }] };
        await mount(MaterialVouchersPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.pathname.endsWith('/substitutes')) return json([], listMeta(0));
        }, { path: '/warehouse/issues?voucher=31' });
        await checkVoucherCancellation('已有发料记录，不能取消');
        expect(container.textContent.includes('单台 1 件')).toBe(voucher_type !== 'emergency_reissue');
        await click('仓库扫码发料');
        await click('LOT-9 · 12.000');
        const amount = field('本次发料数量');
        expect(amount.max).toBe('1.2501');
        expect(amount.step).toBe('0.0001');
        expect(container.textContent.includes('按剩余全发（1.2501）')).toBe(voucher_type !== 'emergency_reissue');
    });

    it('按可退数量限制退料并兼容未提供可退数量的批次', async () => {
        const transfer = { lot: 'LOT-A', quantity: 3, signed_at: '2026-12-04T00:18:00Z' };
        const voucher = { id: 31, voucher_no: 'ISS-31', voucher_type: 'auto_on_release', work_order_id: 21, status: 'received',
            lines: [{ id: 51, material_code: 'PUMP', qty_requested: 9, qty_issued: 9 }], execution_transfers: [
                { ...transfer, id: 1, returnable_qty: '0.0000' },
                { ...transfer, id: 2, lot: 'LOT-B', returnable_qty: '1.2567' },
                { ...transfer, id: 3, lot: 'LOT-C' },
            ] };
        await mount(MaterialVouchersPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
        }, { path: '/warehouse/issues?voucher=31' });
        await click('产线退料');
        const table = container.querySelector('table[aria-label="可登记退料批次"]');
        expect(table.textContent).toContain('可退数量');
        expect(table.textContent).toContain('已被在制整机投用或占用，请先撤销误绑或完结在制');
        const row = (lot) => [...table.querySelectorAll('tbody tr')].find((node) => node.textContent.includes(lot));
        expect(button('登记退料', row('LOT-A')).disabled).toBe(true);
        expect(button('登记退料', row('LOT-C')).disabled).toBe(false);
        await click('登记退料', row('LOT-B'));
        const quantity = field('退料数量', container.querySelector('dialog[open]'));
        expect(quantity.value).toBe('1.2567');
        expect(quantity.max).toBe('1.2567');
        expect(quantity.step).toBe('0.0001');
    });

    it('发料单明细区分逐件绑 SN、仅发料和普通工位绑码，免绑属性优先', async () => {
        const voucher = {
            id: 31, voucher_no: 'ISS-31', voucher_type: 'auto_on_release', status: 'requested', work_order_id: 22,
            lines: [
                { material_code: 'PUMP', tracking_type: 'serial', supply_mode: 'factory_bind' },
                { material_code: 'SEAL', supply_mode: 'factory_consumable' },
                { material_code: 'TAPE', is_consumable: true, tracking_type: 'serial' },
                { material_code: 'BOLT', supply_mode: 'factory_bind', tracking_type: 'batch' },
            ].map((line, index) => ({ ...line, id: index + 1, line_no: index + 1, step_no: 2, qty_requested: 1, qty_issued: 0 })),
        };
        await mount(MaterialVouchersPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
        }, { path: '/warehouse/issues?voucher=31' });
        const rows = container.querySelectorAll('table[aria-label="发料单明细"] tbody tr');
        expect([...rows[0].querySelectorAll('.mes-badge--teal')].map((badge) => badge.textContent)).toEqual(['需产线签收', '核心件 · 需绑 SN']);
        expect(rows[1].querySelector('.mes-badge--neutral').textContent).toBe('一般件 · 免绑码');
        expect(rows[2].querySelector('.mes-badge--neutral').textContent).toBe('一般件 · 免绑码');
        expect(rows[2].textContent).not.toContain('需绑 SN');
        expect(rows[3].querySelector('.mes-badge--info').textContent).toBe('需工位绑码');
    });

    it('在发料明细、扫码和审批表单显示锁版工序与工位', async () => {
        const line = { id: 4, name: 'CDU 装配线' };
        const voucher = {
            id: 31, voucher_no: 'ISS-31', voucher_type: 'auto_on_release', status: 'requested', work_order_id: 22,
            line, lines: [{ id: 51, line_no: 1, material_code: 'PUMP', material_revision: 'A', step_no: 30,
                step_name: '换热补水预装', step_stage: 'offline', qty_requested: 2, qty_issued: 0,
                workstations: [{ id: 6, name: '换热补水预装工位', line }, { id: 7, name: '备用预装工位', line }] }],
        };
        await mount(MaterialVouchersPage, ['receiving.receive', 'execution.operate', 'execution.engineer'], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.pathname.endsWith('/extra-requests') || url.pathname.endsWith('/substitutes')) return json([], listMeta(0));
        }, { path: '/warehouse/issues?voucher=31' });

        const document = container.querySelector('.mes-print-voucher');
        const table = document.querySelector('table[aria-label="发料单明细"]');
        expect(document.textContent).toContain('产线 CDU 装配线');
        expect([...table.querySelectorAll('th')].map((heading) => heading.textContent.trim()).slice(1, 3))
            .toEqual(['物料 / 版本', '发料工序 / 工位']);
        expect(table.querySelector('th:last-child').textContent).toBe('扫码');
        const destination = table.querySelector('[title="工序编号 30"]');
        expect(destination.querySelector('strong').textContent).toBe('换热补水预装');
        expect(destination.querySelector('.mes-badge--teal').textContent).toBe('离线预装');
        expect(destination.textContent).toContain('工位：换热补水预装工位、备用预装工位');
        expect(table.textContent).not.toContain('工序 30');

        await click('仓库扫码发料');
        const drawer = container.querySelector('dialog[open]');
        expect(drawer.textContent).toContain('发料去向：CDU 装配线 · 换热补水预装（离线预装） · 换热补水预装工位、备用预装工位');
        await act(async () => drawer.querySelector('[aria-label="关闭"]').click());

        for (const [tab, action] of [['超领申请与审批', '申请超领'], ['替代料登记与质量确认', '登记替代料']]) {
            await click(tab);
            await click(action);
            const modal = [...container.querySelectorAll('dialog[open]')].find((dialog) => dialog.querySelector('select'));
            const select = field('锁定物料行', modal);
            expect(select.selectedOptions[0].textContent.trim()).toBe('PUMP / A · 换热补水预装（换热补水预装工位、备用预装工位）');
            expect(select.textContent).not.toContain('工序 30');
            await act(async () => modal.querySelector('[aria-label="关闭"]').click());
        }
    });

    it.each([
        ['execution.engineer', '工艺审批', '登记替代料'],
        ['execution.quality', '质量审批', '质量确认'],
    ])('%s 可进入领料单审批且没有仓库发料或产线签收操作', async (permission, extraAction, substituteAction) => {
        expect(canAccessPage(pages.issues, { hasAny: (permissions) => permissions.includes(permission) })).toBe(true);
        const transfer = { id: 9, lot: 'PUMP-LOT', quantity: '1.000', signed_at: null, issued_by: 8 };
        const voucher = { id: 31, voucher_no: 'V-31', voucher_type: 'auto_on_release', status: 'picking', work_order_id: 22,
            lines: [{ id: 4, line_no: 1, material_id: 18, material_code: 'PUMP', qty_requested: 2, qty_issued: 1,
                available_lots: [{ id: 6, lot_number: 'PUMP-LOT', quantity_available: 10 }], execution_transfers: [transfer] }] };
        await mount(MaterialVouchersPage, [permission], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.pathname.endsWith('/extra-requests')) return json([{ id: 11, quantity: 1, status: 'pending' }], listMeta(1));
            if (url.pathname.endsWith('/substitutes')) return json([{ id: 12, status: 'pending_quality', label: '替代件' }], listMeta(1));
        }, { path: '/warehouse/issues?voucher=31' });
        expect(container.textContent).toContain('V-31');
        expect(container.textContent).not.toMatch(/仓库扫码发料|产线扫码核量签收/);
        await click('超领申请与审批');
        expect(button(extraAction)).toBeTruthy();
        await click('替代料登记与质量确认');
        expect(button(substituteAction)).toBeTruthy();
    });

    it.each(['create work orders', 'edit work orders', 'tab:warehouse', 'warehouse.issue'])('%s 只读查看超领和替代料，不提供申请或审批操作', async (permission) => {
        const voucher = { id: 31, voucher_no: 'V-31', status: 'requested', work_order_id: 22, release_id: 9, lines: [] };
        await mount(MaterialVouchersPage, [permission], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [voucher], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(voucher);
            if (url.searchParams.get('work_order_id') !== '22') return;
            if (url.pathname.endsWith('/extra-requests')) return json([{ id: 11, quantity: 1, reason: '追加试装', status: 'pending' }], listMeta(1));
            if (url.pathname.endsWith('/substitutes')) return json([{ id: 12, status: 'pending_quality', label: '备选泵体' }], listMeta(1));
        }, { path: '/warehouse/issues?voucher=31' });
        for (const [tab, record] of [['超领申请与审批', '追加试装'], ['替代料登记与质量确认', '备选泵体']]) {
            await click(tab);
            const panel = container.querySelector('[id^="voucher-actions-panel-"]');
            expect(panel.textContent).toContain(record);
            expect(panel.textContent).toContain('只读');
            const actions = [...panel.querySelectorAll('button')].map((node) => node.textContent.trim());
            expect(actions).not.toContainEqual(expect.stringMatching(/申请超领|工艺审批|质量审批|登记替代料|质量确认|撤销/));
        }
    });

    it('以已下达工单锁版的 BOM 行发起紧急生产领料', async () => {
        const created = {
            id: 71, voucher_no: 'ISS-202612-PROD', voucher_type: 'production_request', status: 'requested',
            priority: 'urgent', work_order_id: 22, work_order: { id: 22, order_no: 'WO-22' }, release_id: 38, lines: [],
        };
        await mount(MaterialVouchersPage, ['execution.operate', 'view work orders'], (url, options) => {
            if (url.pathname.endsWith('/planning/orders')) {
                expect(url.searchParams.get('active_only')).toBe('true');
                return json([{ id: 22, order_no: 'WO-22', status: 'ACCEPTED', release_id: 38, planned_qty: 3,
                    issued_materials: [{ material_id: 18, material_revision: 'B', step_no: 2, issued_qty: '1.5000' }],
                }], listMeta(1));
            }
            if (url.pathname.endsWith('/orders/22/traveler')) return json({
                order: { line: { id: 4, name: 'CDU 装配线' } },
                workstations: [{ id: 6, name: '换热补水预装工位', line: { id: 5, name: '预装产线' } }],
                route: {
                    bom: [{ id: 99, code: 'PREASSEMBLY', step: 1 }],
                    steps: [{ number: 30, name: '换热补水预装', stage: 'offline', stations: ['6'] }],
                    direct_bom: [
                        { id: 17, code: 'SUPPLIED', step: 2, supply_mode: 'supplier_provided' },
                        { id: 18, code: 'PUMP', revision: 'B', step: 2, per_unit_qty: '2.0000' },
                        { id: 19, code: 'TUBE', step: 30, supply_mode: 'factory_consumable' },
                    ],
                },
            });
            if (url.pathname.endsWith('/vouchers') && options.method === 'POST') {
                expect(JSON.parse(options.body)).toEqual({
                    source: 'production_request', work_order_id: 22, release_id: 38, priority: 'urgent', notes: '试产补料',
                    lines: [{ material_id: 18, material_revision: 'B', step_no: 2, quantity: '3.1256' }],
                });
                return json(created);
            }
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [], counts: {} }, listMeta(0));
            if (url.pathname.endsWith('/vouchers/71')) return json(created);
        }, { path: '/warehouse/issues', roles: ['Operator'] });

        await click('生产发起领料单');
        const modal = container.querySelector('dialog[open]');
        await change('领料工单', '22', modal);
        expect(modal.textContent).toContain('PUMP');
        expect(modal.textContent).not.toContain('PREASSEMBLY');
        expect(modal.textContent).toContain('2 / 6 / 1.5');
        expect(modal.textContent).not.toContain('SUPPLIED');
        const bom = modal.querySelector('table[aria-label="锁定 BOM"]');
        expect(bom.querySelectorAll('tbody tr')).toHaveLength(2);
        expect(bom.querySelector('tbody tr:first-child .mes-badge--teal').textContent).toBe('核心件 · 需绑码');
        expect(bom.querySelector('tbody tr:last-child .mes-badge--neutral').textContent).toBe('一般件 · 免绑码');
        expect(bom.querySelector('th').textContent).toBe('发料工序 / 工位');
        expect(bom.querySelector('[title="工序编号 2"]').textContent).toBe('工序 2');
        const destination = bom.querySelector('[title="工序编号 30"]');
        expect(destination.textContent).toContain('换热补水预装');
        expect(destination.textContent).toContain('工位：预装产线 / 换热补水预装工位');
        expect(field('TUBE 工序 30 请领数量', modal)).toBeTruthy();
        await change('PUMP 工序 2 请领数量', '3.1256', modal);
        await change('领料优先级', 'urgent', modal);
        await change('领料备注（选填）', '试产补料', modal);
        await click('确认发起领料', modal);
        expect(container.querySelector('.mes-voucher-document').textContent).toContain('ISS-202612-PROD');
        await checkVoucherCancellation();
    });

    it('仅含供应商随件的工单不显示领料表单', async () => {
        await mount(MaterialVouchersPage, ['execution.operate', 'view work orders'], (url) => {
            if (url.pathname.endsWith('/planning/orders')) {
                expect(url.searchParams.get('active_only')).toBe('true');
                return json([{ id: 22, order_no: 'WO-22', status: 'ACCEPTED', release_id: 38, planned_qty: 3,
                    issued_materials: [{ material_id: 18, material_revision: 'B', step_no: 2, issued_qty: '1.5000' }],
                }], listMeta(1));
            }
            if (url.pathname.endsWith('/orders/22/traveler')) return json({
                route: { bom: [{ id: 17, code: 'VENDOR-KIT', step: 2, supply_mode: 'supplier_provided' }] },
            });
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [], counts: {} }, listMeta(0));
        }, { path: '/warehouse/issues', roles: ['Operator'] });
        await click('生产发起领料单');
        const modal = container.querySelector('dialog[open]');
        await change('领料工单', '22', modal);
        expect(modal.textContent).toContain('这张工单没有需要领料的锁定 BOM 行。');
        expect(modal.querySelector('table[aria-label="锁定 BOM"]')).toBeNull();
        expect(modal.textContent).not.toContain('确认发起领料');
    });

    it('仅拥有 execution.operate 的普通装配工看不到产线签收与补签按钮，且签收抽屉提示不匹配原因并支持快捷待签批次', async () => {
        const movement = { id: 66, voucher_line_id: 51, lot: 'RCV-ABC123', quantity: '4.000', issued_by: 8, signed_at: null };
        const shortage = { id: 67, voucher_line_id: 51, lot: 'RCV-SHORT', quantity: '3.000', received_qty: '2.000', issued_by: 8, signed_at: '2026-12-04T00:18:00Z' };
        const base = {
            id: 31, voucher_no: 'ISS-202612-01', voucher_type: 'auto_on_release', status: 'discrepancy', priority: 'normal',
            work_order_id: 22, work_order: { id: 22, order_no: 'WO-22' },
            lines: [{
                id: 51, line_no: 1, material_code: 'SIM125-M02', material_name: '关键阀体', material_id: 3, material_revision: 'SIM-A', step_no: 1,
                qty_requested: '7.0000', qty_issued: '7.0000', qty_received: '2.0000', qty_discrepancy: '1.0000', uom: '件',
                available_lots: [], execution_transfers: [movement, shortage],
            }],
            execution_transfers: [movement, shortage],
        };
        await mount(MaterialVouchersPage, ['execution.operate'], (url) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [base], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(base);
        }, { path: '/warehouse/issues?voucher=31' });
        const buttonLabels = [...container.querySelectorAll('button')].map((el) => el.textContent.trim());
        expect(buttonLabels).not.toContain('产线扫码核量签收');
        expect(buttonLabels).not.toContain('补签');

        await act(async () => root.unmount());
        container.remove();
        container = document.createElement('div');
        document.body.append(container);
        root = createRoot(container);

        await mount(MaterialVouchersPage, ['execution.material_sign'], (url, options) => {
            if (url.pathname.endsWith('/vouchers')) return json({ vouchers: [base], counts: {} }, listMeta(1));
            if (url.pathname.endsWith('/vouchers/31')) return json(base);
            if (url.pathname.endsWith('/lines/51/receive')) {
                expect(JSON.parse(options.body)).toEqual({ lot: 'RCV-ABC123', quantity: '4', transfer_id: 66 });
                const signed = { ...movement, signed_at: '2026-12-04T00:25:00Z', received_qty: '4.000' };
                return json({ ...base, lines: [{ ...base.lines[0], execution_transfers: [signed, shortage] }], execution_transfers: [signed, shortage] });
            }
        }, { path: '/warehouse/issues?voucher=31' });

        await click('产线扫码核量签收');
        const receive = [...container.querySelectorAll('dialog[open]')].find((node) => node.textContent.includes('产线签收员'));
        await change('扫描批次条码', 'RCV-ABC123 · 4.000', receive);
        expect(receive.textContent).toContain('未匹配到本行待签收批次');
        expect(receive.textContent).toContain('不要把后面的数量一起复制');
        expect(button('确认产线签收', receive).disabled).toBe(true);

        await change('扫描批次条码', 'rcv-abc123', receive);
        expect(receive.textContent).toContain('仓库实发 4');
        expect(field('实点签收数量', receive).value).toBe('4');
        await click('确认产线签收', receive);
    });

    it('扫码上架时按供应商批次校验序列号并只提交到有效库位', async () => {
        let putAway = false;
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json(putAway ? [] : [{
                id: 95, supplier_code: 'SUP-1', delivery_no: 'DN-12', delivery_line_no: '1', received_qty: '2.000',
                material: { code: 'SERIAL-PUMP', tracking_type: 'serial' },
                row: { material_code: 'SERIAL-PUMP', supplier_lots: [{ reference: 'A' }, { reference: 'B' }] },
                putaway_batches: [{ reference: 'A', quantity: '1.000' }, { reference: 'B', quantity: '1.000' }],
                status: 'pending_putaway', can_put_away: true, lot_code: 'RCV-95', label_url: '/operator/receiving/95/label',
            }], { ...listMeta(putAway ? 0 : 1), bins: [{ id: 12, code: 'RM-01' }, { id: 13, code: 'BLOCKED', is_quarantine: true }] });
            if (url.pathname.endsWith('/receipts/95/put-away')) {
                expect(JSON.parse(options.body)).toEqual({ lot_code: 'RCV-95', location_code: 'RM-01', serials_by_lot: [['PUMP-A'], ['PUMP-B']] });
                putAway = true;
                return json({ receipt: { id: 95, status: 'put_away' } });
            }
        }, { path: '/warehouse/receiving' });

        await click('收货与入库台账');
        expect(container.querySelector('a[href="/operator/receiving/95/label"]').rel).toBe('noopener noreferrer');
        await click('扫码上架');
        const modal = container.querySelector('dialog[open]');
        expect(fetcher.mock.calls.some(([url]) => url.includes('/opening-stock'))).toBe(false);
        expect(modal.querySelector('option[value="BLOCKED"]')).toBeNull();
        await change('扫描上架批次条码', 'RCV-95', modal);
        await change('扫描库位条码', 'RM-01', modal);
        await change('A · 扫描 1.000 个零件序列号', 'PUMP-A', modal);
        await change('B · 扫描 1.000 个零件序列号', 'PUMP-A', modal);
        await click('确认', modal);
        expect(modal.textContent).toContain('全部序列号须唯一');
        expect(putAway).toBe(false);

        await change('B · 扫描 1.000 个零件序列号', 'PUMP-B', modal);
        await click('确认', modal);
        expect(putAway).toBe(true);
        expect(container.textContent).toContain('扫码上架已完成');
    });

    it('凭预览票据确认期初盘点并刷新最近登记', async () => {
        let counts = [];
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json([], { ...listMeta(0), counts: { all: 0 }, today_summary: { received_lines: 0, put_away_lines: 0, pending_putaway: 0 }, bins: [] });
            if (url.pathname.endsWith('/opening-stock/preview')) {
                expect(JSON.parse(options.body)).toEqual({ source_reference: 'DEC-COUNT', source_row: '3', quality_state: 'pending', no_revision: false });
                return json({ token: 'opening-preview', expires_at: new Date(Date.now() + 30 * 60 * 1000).toISOString(),
                    normalized: { source_reference: 'DEC-COUNT', source_row: '3', quality_state: 'pending' } });
            }
            if (url.pathname.endsWith('/opening-stock/confirm')) {
                expect(JSON.parse(options.body)).toEqual({ token: 'opening-preview' });
                const count = { id: 91, source_reference: 'DEC-COUNT', source_row: '3', quality_state: 'pending' };
                counts = [count];
                return json(count);
            }
            if (url.pathname.endsWith('/opening-stock')) return json({ counts, bins: [], materials: [] }, listMeta(counts.length));
        }, { path: '/warehouse/receiving' });

        await click('期初库存登记');
        await change('盘点来源编号', 'DEC-COUNT');
        await change('来源行号', '3');
        await click('预览并生成 30 分钟凭据');
        expect(container.textContent).toMatch(/剩余 (30:00|29:59)/);
        await click('扫码收货');
        await click('期初库存登记');
        await click('确认过账');
        expect(container.querySelector('table[aria-label="期初盘点"]').textContent).toContain('DEC-COUNT / 3');
    });

    it('同帧连点只提交一次，网关超时沿用原单号，修改明细和成功后才生成新单号', async () => {
        const writes = [];
        let finish;
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) return json([], listMeta(0));
            if (url.pathname.endsWith('/purchase-lines')) return json([{
                id: 14, order_no: 'PO-14', line_no: '1', supplier_code: 'SUP', receivable: true,
                remaining_qty: '4.000', material: { code: 'MAT', name: '物料' },
            }]);
            if (url.pathname.endsWith('/intake-delivery')) {
                writes.push(JSON.parse(options.body));
                if (writes.length === 1) return new Promise((resolve) => { finish = resolve; });
                if (writes.length === 2) return new Response('', { status: 502 });
                return json({ summary: { total: 1 } });
            }
        });
        const load = async () => {
            await change('采购单号 / 电子送货单号', 'PO-14');
            await click('查单');
        };
        await load();
        const confirm = button('确认收货（1 行）');
        await act(async () => { confirm.click(); confirm.click(); });
        expect(writes).toHaveLength(1);
        await act(async () => finish(new Response('', { status: 502 })));
        expect(container.textContent).toContain(writes[0].header.delivery_no);
        await click('批次/详情');
        await click('确认收货（1 行）');
        expect(writes[1]).toEqual(writes[0]);
        await change('MAT 行 1 实收数量', '3');
        await click('确认收货（1 行）');
        expect(writes[2].header.delivery_no).not.toBe(writes[1].header.delivery_no);
        await load();
        await change('MAT 行 1 实收数量', '3');
        await click('确认收货（1 行）');
        expect(writes[3].header.delivery_no).not.toBe(writes[2].header.delivery_no);
        expect(writes).toHaveLength(4);
    });

    it('仅填采购单号即可查单，连扫物料条码直接勾选不弹窗，支持一步入库并在今日记录立即显示', async () => {
        let submitted = null;
        let todayReceipts = [];
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/receipts')) {
                return json(todayReceipts, {
                    ...listMeta(todayReceipts.length),
                    counts: { all: todayReceipts.length, pending_putaway: 0, pending_iqc: 0, held: 0, put_away: todayReceipts.length },
                    today_summary: {
                        date: '2026-12-10',
                        received_lines: todayReceipts.length,
                        received_deliveries: todayReceipts.length ? 1 : 0,
                        received_qty: todayReceipts.length ? '3.000' : '0.000',
                        put_away_lines: todayReceipts.length,
                        put_away_qty: todayReceipts.length ? '3.000' : '0.000',
                        pending_putaway: 0,
                        pending_iqc: 0,
                        held: 0,
                    },
                    bins: [{ id: 1, code: 'RM-A01', name: 'RM-A01', warehouse: { id: 1, code: 'RM-WH', name: '原料仓' } }],
                });
            }
            if (url.pathname.endsWith('/purchase-lines')) {
                expect(url.searchParams.get('order_no')).toBe('PO-SCAN-1');
                return json([
                    {
                        id: 101, receivable: true, order_no: 'PO-SCAN-1', line_no: '1', supplier_code: 'SUP-AUTO',
                        organization_code: 'ORG-1', project_no: 'PRJ-A', ordered_qty: '3.000', remaining_qty: '3.000',
                        material: { code: 'MAT-01', name: '开关电源', unit_of_measure: 'EA', default_intake_mode: 'quality' },
                    },
                    {
                        id: 102, receivable: true, order_no: 'PO-SCAN-1', line_no: '2', supplier_code: 'SUP-AUTO',
                        organization_code: 'ORG-1', project_no: 'PRJ-A', ordered_qty: '5.000', remaining_qty: '5.000',
                        material: { code: 'MAT-02', name: '继电器', unit_of_measure: 'EA' },
                    },
                ]);
            }
            if (url.pathname.endsWith('/intake-delivery') && options.method === 'POST') {
                submitted = JSON.parse(options.body);
                todayReceipts = [{
                    id: 901,
                    supplier_code: submitted.header.supplier_code,
                    delivery_no: submitted.header.delivery_no,
                    delivery_line_no: '1',
                    received_qty: '3.000',
                    status: 'put_away',
                    put_away_at: '2026-12-10T07:45:00Z',
                    received_at: '2026-12-10T07:45:00Z',
                    row: { order_no: 'PO-SCAN-1', material_code: 'MAT-01' },
                    material: { code: 'MAT-01', name: '开关电源', unit_of_measure: 'EA', default_intake_mode: 'quality' },
                    intake_mode: 'ordinary',
                    location: { code: 'RM-A01' },
                    stock_document_no: 'MR/2026/0001',
                }];
                return json({
                    header: submitted.header,
                    receipts: todayReceipts,
                    summary: { total: 1, put_away: 1, pending_putaway: 0, pending_iqc: 0, held: 0 },
                });
            }
        });

        await change('采购单号 / 电子送货单号', 'PO-SCAN-1');
        await click('查单');

        expect(field('供应商编码').value).toBe('SUP-AUTO');
        expect(container.textContent).toContain('物料默认质检 必检（IQC） · 版本标准优先');
        expect(container.textContent).toContain('MAT-01');
        expect(container.textContent).toContain('开关电源');
        expect(container.textContent).toContain('MAT-02');

        await change('扫描物料条码（物料编码）', 'UNKNOWN-MAT');
        await click('匹配物料');
        expect(container.querySelector('[role="alert"]').textContent).toContain('不在当前采购单/送货单待收明细中');

        await change('扫描物料条码（物料编码）', 'MAT-01');
        await click('匹配物料');
        expect(field('勾选 MAT-01 行 1').checked).toBe(true);
        expect(field('MAT-01 行 1 实收数量').value).toBe('3.000');
        expect(container.querySelector('dialog[open]')).toBeNull();
        await click('异常 / 手工录入');
        await click('手工录入一行');
        expect(field('送货行号').value).toBe('3');
        await click('取消');
        await click('批次/详情');
        await click('添加供应商批次');
        await change('供应商批号 1', 'SUP-LOT');
        await change('批次数量 1', '2');
        const confirm = [...container.querySelectorAll('button')].find(node => node.textContent.startsWith('确认收货'));
        expect(confirm.disabled).toBe(true);
        expect(confirm.title).toContain('供应商批次数量合计必须等于实收数量');
        await change('批次数量 1', '3');
        expect(confirm.disabled).toBe(false);
        await click('移除批次');

        await change('直接上架库位（选填，一步入库）', 'RM-A01');
        await click('确认收货并入库（1 行）');

        expect(submitted.header.supplier_code).toBe('SUP-AUTO');
        expect(submitted.header.delivery_no).toMatch(/^PO-PO-SCAN-1-\d{14}-[0-9a-f]{12}$/);
        expect(submitted.header.location_code).toBe('RM-A01');
        expect(submitted.rows).toHaveLength(1);
        expect(submitted.rows[0].material_code).toBe('MAT-01');
        expect(submitted.rows[0]).not.toHaveProperty('default_intake_mode');

        const todayTable = container.querySelector('table[aria-label="今日收货与入库记录"]');
        expect(todayTable.textContent).toContain('MR/2026/0001');
        expect(todayTable.textContent).toContain('RM-A01');
        expect(todayTable.textContent).toContain('已上架入库');
        expect(todayTable.textContent).toContain('物料默认质检 必检（IQC） · 本行生效 免检');
    });

    it('支持直扫 SHD 电子送货单与台账今日汇总，上架弹窗支持一键填入条码', async () => {
        let receiptStatus = 'pending_putaway';
        let putAwayBody = null;
        await mount(ReceivingPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/purchase-lines')) {
                return json([]);
            }
            if (url.pathname.endsWith('/delivery')) {
                expect(url.searchParams.get('barcode')).toBe('SHD-00000001');
                return json({
                    header: { supplier_code: 'SUP-ELEC', delivery_no: 'SHD-00000001' },
                    recorded: [],
                    rows: [{
                        delivery_line_no: '1.1',
                        order_no: 'PO-ELEC-1',
                        purchase_line_no: '1',
                        organization_code: 'ORG-1',
                        material_code: 'MAT-ELEC',
                        material_name: '传感器',
                        expected_qty: '2.000',
                    }],
                });
            }
            if (url.pathname.endsWith('/receipts')) {
                return json([{
                    id: 77,
                    supplier_code: 'SUP-ELEC',
                    delivery_no: 'SHD-00000001',
                    delivery_line_no: '1.1',
                    received_qty: '2.000',
                    status: receiptStatus,
                    can_put_away: receiptStatus === 'pending_putaway',
                    lot_code: 'RCV-77',
                    received_at: '2026-12-10T07:45:00Z',
                    put_away_at: receiptStatus === 'put_away' ? '2026-12-10T07:50:00Z' : null,
                    row: { order_no: 'PO-ELEC-1', material_code: 'MAT-ELEC' },
                    material: { code: 'MAT-ELEC', name: '传感器', unit_of_measure: 'EA', tracking_type: 'batch' },
                    location: receiptStatus === 'put_away' ? { code: 'RM-01' } : null,
                    stock_document_no: receiptStatus === 'put_away' ? 'MR/2026/0002' : null,
                }], {
                    ...listMeta(1),
                    counts: { all: 1, pending_putaway: receiptStatus === 'pending_putaway' ? 1 : 0, pending_iqc: 0, held: 0, put_away: receiptStatus === 'put_away' ? 1 : 0 },
                    today_summary: {
                        date: '2026-12-10', received_lines: 1, received_deliveries: 1, received_qty: '2.000',
                        put_away_lines: receiptStatus === 'put_away' ? 1 : 0, put_away_qty: receiptStatus === 'put_away' ? '2.000' : '0.000',
                        pending_putaway: receiptStatus === 'pending_putaway' ? 1 : 0, pending_iqc: 0, held: 0,
                    },
                    bins: [{ id: 12, code: 'RM-01', name: '原料区' }],
                });
            }
            if (url.pathname.endsWith('/receipts/77/put-away')) {
                putAwayBody = JSON.parse(options.body);
                receiptStatus = 'put_away';
                return json({ receipt: { id: 77, status: 'put_away' } });
            }
        });

        await change('采购单号 / 电子送货单号', 'SHD-00000001');
        await click('查单');
        expect(field('供应商编码').value).toBe('SUP-ELEC');
        expect(field('送货单号').value).toBe('SHD-00000001');

        await change('扫描物料条码（物料编码）', 'MAT-ELEC');
        await click('匹配物料');
        expect(field('勾选 MAT-ELEC 行 1.1').checked).toBe(true);

        await click('查看完整台账');
        expect(container.textContent).toContain('全部 (1)');
        expect(container.textContent).toContain('今日收货');

        await click('扫码上架');
        const modal = container.querySelector('dialog[open]');
        await click('填入本行条码', modal);
        expect(field('扫描上架批次条码', modal).value).toBe('RCV-77');
        await change('扫描库位条码', 'RM-01', modal);
        await click('确认', modal);

        expect(putAwayBody).toEqual({ lot_code: 'RCV-77', location_code: 'RM-01' });
        expect(container.textContent).toContain('扫码上架已完成');
    });

    it('库存各页签的搜索表单与搜索框使用不同的无障碍名称', async () => {
        await mount(InventoryErpPage, ['receiving.receive'], (url) => {
            if (url.pathname.endsWith('/reconciliation')) return json({ stock_documents: [] }, listMeta(0));
            return json([], listMeta(0));
        }, { path: '/warehouse/inventory' });
        for (const [tab, label] of [
            ['原料批次库存', '搜索原料批次'], ['半成品库存', '搜索半成品批次'], ['成品整机库存', '搜索成品'],
            ['库位管理', '搜索库位'], ['ERP 同步与凭证对账', '搜索库存凭证'],
        ]) {
            await click(tab);
            const form = container.querySelector('form[role="search"]');
            expect(form.getAttribute('aria-label')).toBe(`${label}表单`);
            expect(form.querySelector('input[type="search"]').labels[0].textContent).toBe(label);
        }
    });

    it('库存列表在分页边界说明不能继续翻页的原因', async () => {
        await mount(InventoryErpPage, ['warehouse.inventory'], (url) => {
            if (url.pathname.endsWith('/inventory/materials')) return json([], { ...listMeta(30), last_page: 2 });
        }, { path: '/warehouse/inventory' });
        expect(button('上一页').disabled).toBe(true);
        expect(button('上一页').title).toContain('第一页');
        await click('下一页');
        expect(button('下一页').disabled).toBe(true);
        expect(button('下一页').title).toContain('最后一页');
        expect(button('上一页').title).toBe('');
    });

    it('仅有库存查询权限时显示候选 SN 和待装数量，不提供无权限的追溯链接', async () => {
        await mount(InventoryErpPage, ['warehouse.inventory'], () => json([{
            id: 1, lot_number: 'SF-WO-2', quantity_available: '1', serial_pool: { outstanding_binding: 1 },
            semi_finished_units: [{ id: 8, serial_no: 'BOX-8' }, { id: 9, serial_no: 'BOX-9' }],
        }], listMeta(1)), { path: '/warehouse/inventory?tab=semi_finished' });
        const table = container.querySelector('table[aria-label="半成品库存"]');
        expect(table.textContent).toContain('已发待装 1 件');
        expect(table.textContent).toContain('BOX-8');
        expect(table.textContent).toContain('BOX-9');
        expect(table.querySelector('a')).toBeNull();
    });

    it('半成品库存独立查询并直达在库 SN 追溯，不提供原料补录入口', async () => {
        await mount(InventoryErpPage, ['receiving.receive', 'view work orders'], (url) => {
            if (!url.pathname.endsWith('/inventory/materials')) return;
            if (url.searchParams.get('scope') !== 'semi_finished') return json([{ id: 1, lot_number: 'LOT-RM' }], listMeta(1));
            return json([{
                id: 2, lot_number: 'SF-WO-1', material: { code: 'CTRL', name: '控制柜', tracking_type: 'serial' }, revision: 'V2',
                warehouse: { code: 'SF-WH' }, bin: { code: 'SF-01' }, quantity_available: '2.0000', unit_of_measure: '件',
                status: 'released', semi_finished_units: [{ id: 31, serial_no: 'CTRL/A+1' }, { id: 32, serial_no: 'CTRL#2' }],
            }], listMeta(1));
        }, { path: '/warehouse/inventory' });
        expect([...container.querySelectorAll('[role="tab"]')].slice(0, 3).map((tab) => tab.textContent))
            .toEqual(['原料批次库存', '半成品库存', '成品整机库存']);
        expect(container.textContent).toContain('LOT-RM');
        await click('半成品库存');
        const table = container.querySelector('table[aria-label="半成品库存"]');
        expect(table.textContent).not.toMatch(/LOT-RM|补录|供应商批号/);
        for (const value of ['SF-WO-1', 'CTRL', '控制柜', 'V2', 'SF-WH', 'SF-01', '2.000 件', '可用']) {
            expect(table.textContent).toContain(value);
        }
        expect([...table.querySelectorAll('a')].map((link) => link.getAttribute('href')))
            .toEqual(['/trace?type=serial&q=CTRL%2FA%2B1', '/trace?type=serial&q=CTRL%232']);
        await change('批次状态', 'released');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('scope=semi_finished');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('status=released');
        await click('原料批次库存');
        expect(fetcher.mock.calls.at(-1)[0]).not.toContain('semi_finished');
        expect(field('批次状态').value).toBe('');
        expect(container.textContent).toContain('LOT-RM');
        expect(container.textContent).not.toContain('CTRL/A+1');
    });

    it('仓库主管从库位管理新建默认半成品仓，再创建非隔离库位', async () => {
        const warehouses = [
            { id: 1, code: 'RM', name: '原料仓', kind: 'raw_material' },
            { id: 2, code: 'FG', name: '成品仓', kind: 'finished_goods' },
        ];
        const bins = [];
        await mount(InventoryErpPage, [], (url, options) => {
            if (url.pathname.endsWith('/warehouse/warehouses') && options.method === 'POST') {
                const created = { id: 3, ...JSON.parse(options.body) };
                warehouses.push(created);
                return json(created);
            }
            if (url.pathname.endsWith('/bins')) {
                if (options.method === 'POST') {
                    const bin = { id: 14, ...JSON.parse(options.body), warehouse: warehouses[2], type: warehouses[2].kind };
                    bins.push(bin);
                    return json(bin);
                }
                return json(bins, { ...listMeta(bins.length), warehouses });
            }
        }, { path: '/warehouse/inventory?tab=bins', roles: ['Warehouse Manager'] });
        await click('新建仓库');
        const warehouse = container.querySelector('dialog[open]');
        expect(field('仓库类型', warehouse).value).toBe('semi_finished');
        expect([...field('仓库类型', warehouse).options].map((option) => option.textContent))
            .toEqual(['半成品仓', '原料仓', '成品仓', '混合仓']);
        expect(button('保存仓库', warehouse).disabled).toBe(true);
        await change('仓库编码', ' SF-WH ', warehouse);
        await change('仓库名称', '半成品仓', warehouse);
        await act(async () => field('设为该类型默认仓库', warehouse).click());
        await click('保存仓库', warehouse);
        expect(warehouses[2]).toEqual({ id: 3, code: 'SF-WH', name: '半成品仓', kind: 'semi_finished', is_default: true });
        expect(field('筛选仓库').value).toBe('3');
        await click('新建库位');
        const bin = container.querySelector('dialog[open]');
        expect(field('所属仓库', bin).value).toBe('3');
        expect(bin.textContent).not.toContain('待处理隔离区');
        await change('所属仓库', '1', bin);
        await act(async () => field('待处理隔离区', bin).click());
        await change('所属仓库', '2', bin);
        expect(bin.textContent).not.toContain('待处理隔离区');
        await change('所属仓库', '1', bin);
        expect(field('待处理隔离区', bin).checked).toBe(false);
        await act(async () => field('待处理隔离区', bin).click());
        await change('所属仓库', '3', bin);
        await change('库位编码', 'SF-01', bin);
        await change('库位名称', '暂存区', bin);
        await click('保存库位', bin);
        expect(bins[0]).toMatchObject({ code: 'SF-01', name: '暂存区', warehouse_id: 3, is_active: true, is_quarantine: false });
        expect(container.querySelector('table[aria-label="库位"]').textContent).toContain('半成品库位');
    });

    it('只读库存账号通过入库引导进入库位管理时不能新建仓库或库位', async () => {
        await mount(InventoryErpPage, ['warehouse.inventory'], (url) => {
            if (url.pathname.endsWith('/bins')) return json([], { ...listMeta(0), warehouses: [] });
        }, { path: '/warehouse/inventory?tab=bins' });
        expect(container.querySelector('[role="tab"][aria-selected="true"]').textContent).toBe('库位管理');
        expect(container.textContent).not.toMatch(/新建仓库|新建库位/);
    });

    it('新建仓库提示同类型默认仓变更，编码重复时保留输入并显示服务端校验信息', async () => {
        await mount(InventoryErpPage, [], (url) => {
            if (url.pathname.endsWith('/bins')) return json([], { ...listMeta(0), warehouses: [
                { id: 3, code: 'SF-WH', name: '预装仓', kind: 'semi_finished', is_default: true },
            ] });
            if (url.pathname.endsWith('/warehouse/warehouses')) return Response.json({
                ok: false, errors: { code: ['该仓库编码已被占用。'] },
            }, { status: 422 });
        }, { path: '/warehouse/inventory?tab=bins', roles: ['Admin'] });
        await click('新建仓库');
        const drawer = container.querySelector('dialog[open]');
        await act(async () => field('设为该类型默认仓库', drawer).click());
        expect(drawer.textContent).toContain('SF-WH · 预装仓');
        await change('仓库编码', 'SF-WH', drawer);
        await change('仓库名称', '新预装仓', drawer);
        await click('保存仓库', drawer);
        expect(drawer.textContent).toContain('该仓库编码已被占用。');
        expect(field('仓库名称', drawer).value).toBe('新预装仓');
        expect(button('保存仓库', drawer).disabled).toBe(false);
    });

    it('只读库存账号可查已耗用、过期和拒收批次，不能补录或打印 SN', async () => {
        await mount(InventoryErpPage, ['warehouse.inventory'], (url) => {
            if (url.pathname.endsWith('/inventory/materials')) return json([{
                id: 1, lot_number: 'LOT-READONLY', material: { code: 'PUMP', tracking_type: 'serial' },
                status: url.searchParams.get('status') ?? 'released', bin: { code: 'Q-01', is_quarantine: true },
            }], listMeta(1));
        }, { path: '/warehouse/inventory' });
        expect(container.textContent).toContain('Q-01（隔离区）');
        expect(container.textContent).not.toContain('补录 / 打印 SN');
        for (const status of ['consumed', 'expired', 'rejected']) {
            await change('批次状态', status);
            expect(fetcher.mock.calls.at(-1)[0]).toContain(`status=${status}`);
        }
    });

    it('标明隔离区，并保存人工对账，同时库存单继续等待 ERP 回执', async () => {
        let stockDocument = { id: 16, document_no: 'STK-16', type: 'material_issue', erp_status: 'pending', posted_at: '2026-12-04T04:00:00Z' };
        await mount(InventoryErpPage, ['receiving.receive'], (url, options) => {
            if (url.pathname.endsWith('/inventory/materials')) return json([], listMeta(0));
            if (url.pathname.endsWith('/bins')) return json([{
                id: 19, code: 'Q-01', name: '异常暂存', warehouse_id: 99, is_quarantine: true, is_active: true,
                warehouse: { id: 99, code: 'RM', name: '原料仓', kind: 'raw_material' },
            }], { ...listMeta(1), warehouses: [{ id: 99, code: 'RM', name: '原料仓' }, { id: 100, code: 'FG', name: '成品仓' }] });
            if (url.pathname.endsWith('/reconciliation')) return json({
                erp_sync: { sources: [{ source: 'purchase', condition: 'stale', snapshot_at: '2026-12-01T01:00:00Z' }] },
                stock_documents: [stockDocument],
            }, listMeta(1));
            if (url.pathname.endsWith('/stock-documents/16/reconcile')) {
                expect(JSON.parse(options.body)).toEqual({ erp_reference: 'MANUAL-18', erp_notes: '采购核对' });
                stockDocument = {
                    ...stockDocument,
                    reconciled_by_name: '陈师傅',
                    manual_reconcile: { erp_reference: 'MANUAL-18', erp_notes: '采购核对', recorded_at: '2026-12-04T12:00:00Z', recorded_by: 7 },
                };
                return json(stockDocument);
            }
        }, { path: '/warehouse/inventory', roles: ['Warehouse Manager'] });

        await click('库位管理');
        expect(container.querySelector('.mes-badge--danger').textContent).toBe('待处理隔离区');
        await change('筛选仓库', '99');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('warehouse_id=99');
        await click('新建库位');
        const createDrawer = container.querySelector('dialog[open]');
        expect([...field('所属仓库', createDrawer).options].map((option) => option.value)).toEqual(['', '99', '100']);
        await act(async () => createDrawer.querySelector('[aria-label="关闭"]').click());
        await click('编辑库位');
        const drawer = container.querySelector('dialog[open]');
        expect(drawer.textContent).toContain('所属仓库创建后不可变更');
        expect(field('所属仓库', drawer).readOnly).toBe(true);
        await act(async () => drawer.querySelector('[aria-label="关闭"]').click());

        await click('ERP 同步与凭证对账');
        expect(container.textContent).toContain('快照已过期');
        await act(async () => field('仅看未回执').click());
        expect(fetcher.mock.calls.some(([url]) => url.includes('unsynced_only=true'))).toBe(true);
        await click('人工对账');
        const dialog = [...container.querySelectorAll('dialog[open]')].find((node) => node.textContent.includes('登记人工对账依据'));
        expect(dialog.textContent).toContain('正式 ERP 回执到达后才会更新库存单据的导出状态');
        await change('ERP 对账凭证号', 'MANUAL-18', dialog);
        await change('对账备注', '采购核对', dialog);
        await click('保存人工对账', dialog);
        const documentTable = container.querySelector('table[aria-label="库存单据对账"]');
        expect(documentTable.textContent).toContain('MANUAL-18');
        expect(documentTable.textContent).toContain('陈师傅');
        expect(documentTable.textContent).not.toContain('#7');
        expect(documentTable.textContent).toContain('人工已记凭证');
        expect(documentTable.textContent).toContain('仍待 ERP 回执');
    });
});
