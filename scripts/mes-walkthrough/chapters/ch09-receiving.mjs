import { btn, chapter, choose, clickAndWait, dialog, field, row, tab, waitIdle } from '../helpers.mjs';

async function lookup(page, code) {
    await tab(page, '扫码收货').click();
    await field(page, '采购单号 / 电子送货单号').fill(code);
    await btn(page, '查单').click();
    await page.getByRole('table', { name: '采购待收明细' }).waitFor();
}

async function lot(root, reference) {
    await btn(root, '添加供应商批次').click();
    await field(root, '供应商批号 1').fill(reference);
    await field(root, '批次数量 1').fill('10');
}

// Receipt ids are not displayed. Read the UI's own ledger response to locate the
// exact printed delivery + line. Never infer a target from the first matching action.
async function receipt(page, exceptions, key) {
    await clickAndWait(page, tab(page, '收货与入库台账'));
    const [response] = await Promise.all([
        page.waitForResponse(r => {
            const url = new URL(r.url());
            return url.pathname.endsWith('/receipts') && url.searchParams.get('range') === 'all';
        }),
        field(page, '日期范围').selectOption('all'),
    ]);
    const { data } = await response.json();
    const item = data.find(entry => String(entry.id) === String(exceptions[key]));
    if (!item) throw new Error('台账未找到收货记录 ' + key);
    const table = page.getByRole('table', { name: '收货记录', exact: true });
    const label = item.delivery_no + ' / ' + item.delivery_line_no;
    const target = table.locator('tbody tr').filter({ has: page.getByText(label, { exact: true }) });
    await target.waitFor();
    return target;
}

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch09', 'warehouse', '/mes/warehouse/receiving');
    const unique = Date.now().toString(36).toUpperCase();
    const normal = fixtures.purchaseOrders?.normal;
    const exceptions = fixtures.purchaseOrders?.exceptions;
    const poNo = normal?.poNo ?? 'PO-2026-001';
    await step('po', '采购单查询和电子送货单提示', async (page, frame) => {
        await lookup(page, poNo);
        await frame('lines');
        await btn(page, '全选余量').click();
        await frame('all');
        await btn(page, '取消全选').click();
    });
    await step('delivery', '查电子送货单、扫码和短收超量提示', async (page, frame) => {
        await lookup(page, normal?.deliveryNo ?? 'DN-2026-001');
        const scanner = field(page, '扫描物料条码（物料编码）');
        await scanner.fill('MAT-TUBE');
        await scanner.press('Enter');
        const table = page.getByRole('table', { name: '采购待收明细' });
        const tube = row(table, 'MAT-TUBE');
        const quantity = field(tube, /^MAT-TUBE .*实收数量$/);
        const expected = Number(await quantity.inputValue());
        if (!(expected > 0)) throw new Error('扫码后没有带出实收数量');
        await quantity.fill(String(expected - 1));
        await tube.getByText('短收').waitFor();
        await frame('short');
        await quantity.fill(String(expected + 1));
        await tube.getByText('超量').waitFor();
        await frame('over');
        await quantity.fill(String(expected));
        await btn(tube, /^批次\/详情/).click();
        await lot(table, 'WT-TUBE-' + unique);
        await frame('batch');
        await btn(tube, '收起详情').click();
        await btn(page, '异常 / 手工录入').click();
        await btn(page, '手工录入一行').click();
        // Keep the purchase line, but use a delivery line outside the electronic checklist.
        const manual = page.locator('form').filter({ has: btn(page, '加入待收清单') });
        for (const [label, value] of Object.entries({
            送货行号: '99', 采购单号: poNo, 采购行号: '10', 采购组织: 'WT',
            物料编码: 'MAT-PUMP', 送货数量: '10', 实收数量: '10',
        })) await field(manual, label).fill(value);
        await lot(manual, 'WT-PUMP-' + unique);
        await btn(manual, '加入待收清单').click();
        await frame('manual');
        await btn(page, /^确认收货（2 行）/).click();
        await page.getByText(/已确认收货/).first().waitFor();
    });
    await step('today', '刷新并查看今日收货与入库记录', async (page, frame) => {
        const today = page.getByRole('table', { name: '今日收货与入库记录' });
        await today.scrollIntoViewIfNeeded();
        await btn(page, '刷新').click();
        await row(today, normal?.deliveryNo ?? 'DN-2026-001').first().waitFor();
        await frame('rows');
        await btn(page, '查看完整台账').click();
        await field(page, '查收货记录').waitFor();
    });
    await step('ledger', '台账 KPI 及收货状态切换', async (page, frame) => {
        await tab(page, '收货与入库台账').click();
        for (const [index, label] of ['今日收货', '今日已入库', '待上架', '待 IQC', '待处理异常'].entries()) {
            await clickAndWait(page, page.locator('button.mes-kpi').filter({ hasText: label }));
            await frame('kpi-' + index);
        }
        for (const [index, label] of ['待上架', '待 IQC', '已上架入库', '待处理', '全部'].entries()) {
            await clickAndWait(page, tab(page, new RegExp('^' + label)));
            await frame('status-' + index);
        }
    });
    await step('review', '核对超收数量并解除采购差异', async (page, frame) => {
        await btn(await receipt(page, exceptions, 'overReceiptId'), '采购匹配核对').click();
        const modal = dialog(page, '采购匹配核对');
        await waitIdle(page);
        const purchase = field(modal, '匹配采购行');
        if (await purchase.isVisible()) await choose(purchase, 'MAT-TUBE');
        await field(modal, '采购核对说明').fill('核对送货数量和实收数量，记录超收差异。');
        await frame('before');
        const [response] = await Promise.all([
            page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/receipts/' + exceptions.overReceiptId + '/review')),
            btn(modal, '确认').click(),
        ]);
        if (!response.ok()) throw new Error('超收采购核对失败，HTTP ' + response.status());
        const { data } = await response.json();
        if (data.id !== exceptions.overReceiptId || data.intake_hold === 'over' || !data.purchase_review_note) {
            throw new Error('超收差异未解除或未保存核对说明');
        }
        await modal.waitFor({ state: 'hidden' });
        await page.getByText('采购匹配核对已完成', { exact: true }).first().waitFor();
    });
    await step('certificate', '登记来料证书', async page => {
        await btn(await receipt(page, exceptions, 'certReceiptId'), '登记证书').click();
        const modal = dialog(page, '登记证书');
        await field(modal, /编号或出处$/).fill('WT-CERT-' + unique);
        await btn(modal, '确认').click();
        await modal.waitFor({ state: 'hidden' });
    }, { role: 'quality' });
    for (const publish of [false, true]) {
        const label = publish ? '发布收货标准' : '刷新收货标准';
        await step(publish ? 'publish' : 'refresh', label, async (page, frame) => {
            await btn(await receipt(page, exceptions, 'stdReceiptId'), label).click();
            const modal = dialog(page, label);
            if (publish) {
                await field(modal, '收货标准').selectOption('ordinary');
                await modal.getByRole('checkbox', { name: /立即应用/ }).check();
            }
            await frame('form');
            await btn(modal, '确认').click();
            await modal.waitFor({ state: 'hidden' });
        }, { role: 'quality' });
    }
    await step('putaway', '扫码上架至 RAW-A01', async (page, frame) => {
        await btn(await receipt(page, exceptions, 'putawayReceiptId'), '扫码上架').click();
        const modal = dialog(page, '扫码上架');
        await btn(modal, '填入本行条码').click();
        await field(modal, '扫描库位条码').fill('RAW-A01');
        await frame('scan');
        await btn(modal, '确认').click();
        await modal.waitFor({ state: 'hidden' });
    });
    await step('opening', '期初库存登记、预览和确认', async (page, frame) => {
        await tab(page, '期初库存登记').click();
        const panel = page.locator('#receiving-panel-opening');
        for (const [label, value] of Object.entries({
            盘点来源编号: 'WT-OPEN-' + unique, 来源行号: '1', 物料编码: 'MAT-TUBE', 库位编码: 'RAW-A01',
            批号: 'WT-LOT-' + unique, 原始标签: 'WT-' + unique, 盘点数量: '2', 质量依据: '走查盘点记录',
        })) await field(panel, label).fill(value);
        await panel.getByRole('checkbox', { name: '物料无版本' }).check();
        await field(panel, '质量状态').selectOption('pending');
        await btn(panel, '预览并生成 30 分钟凭据').click();
        await btn(panel, '确认过账').waitFor();
        await frame('preview');
        await btn(panel, '确认过账').click();
        await panel.getByText(/期初盘点已登记|期初库存已过账/).waitFor();
    });
}
