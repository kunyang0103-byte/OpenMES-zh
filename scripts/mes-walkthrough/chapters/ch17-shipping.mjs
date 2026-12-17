import { btn, card, chapterSteps, click, dialog, field, fill, scan, seen } from './ch11-inventory.mjs';

const manifest = (page) => card(page, '新建受控销售发运清单');
const dock = (page) => card(page, '扫码装车与发运确认');
const mainOrder = 'SO-2026-001';

async function command(page, suffix, trigger, method = 'POST') {
    const [response] = await Promise.all([
        page.waitForResponse(r => r.request().method() === method && r.url().includes('/shipping/shipments')
            && new URL(r.url()).pathname.endsWith('/' + suffix), { timeout: 15000 }),
        trigger(),
    ]);
    if (!response.ok()) throw new Error('装车操作失败 ' + suffix + ' HTTP ' + response.status());
    return (await response.json()).data;
}

async function add(page, barcode, container = barcode) {
    const panel = manifest(page);
    await scan(field(panel, '清单扫描'), barcode);
    await seen(panel.getByText(container + ' 已加入发运清单', { exact: false }));
    await seen(panel.locator('strong').filter({ hasText: container }));
}

async function allocate(page, salesOrder = mainOrder, splits = {}) {
    const panel = manifest(page);
    await field(panel, 'ERP 销售单').selectOption(salesOrder);
    for (const summary of await panel.locator('details:not([open]) summary').all()) await summary.click();
    const lines = panel.getByLabel(/^销售行 · /);
    await seen(lines);
    const assigned = new Set();
    for (const select of await lines.all()) {
        const sn = await select.evaluate((el) => el.labels[0].textContent.split('·').pop().trim());
        const line = splits[sn] ?? (await select.inputValue() || '10');
        await select.selectOption(String(line));
        assigned.add(sn);
    }
    for (const sn of Object.keys(splits)) {
        if (!assigned.has(sn)) throw new Error('清单未包含分行整机 ' + sn);
    }
}

async function load(page, barcode, verdict = 'loaded') {
    const panel = dock(page);
    const data = await command(page, 'scan', () => scan(field(panel, '物理容器回扫'), barcode));
    const expected = { loaded: '已装车', unknown: '条码未识别', unexpected: '容器不在清单', duplicate: '重复回扫' };
    if (data.scan?.result !== verdict || data.scan.scanned_code !== barcode) throw new Error('回扫结果不符 ' + barcode);
    const banner = panel.locator('[aria-atomic="true"]').filter({ hasText: barcode + ' · ' + expected[verdict] });
    await seen(banner);
    if (verdict === 'unknown' || verdict === 'unexpected') {
        const detail = (await banner.innerText()).split(' · ').slice(2).join(' ');
        if (!/[\u4e00-\u9fff]/.test(detail) || /is not a known pallet|is not on this shipment/i.test(detail)) {
            throw new Error('异常回扫缺少中文说明');
        }
        if (data.status !== 'planned' || data.totals.loaded !== 0) throw new Error('无效回扫错误地推进了装车状态');
        await seen(panel.getByText('待装车', { exact: true }));
        if (await btn(panel, '确认装车并发运过账').isEnabled()) throw new Error('清单未装齐时可过账');
    } else {
        if (data.status !== 'loading' || (verdict === 'duplicate' && data.totals.loaded !== 1)) throw new Error('回扫状态或计数不符');
        await seen(panel.getByText('装车中', { exact: true }));
    }
}

async function create(page, mode, shot, splits) {
    await allocate(page, mainOrder, splits);
    const panel = manifest(page);
    await field(panel, '运输方式').selectOption(mode);
    if (mode === 'dedicated') {
        await fill(panel, {
            承运商: '走查物流', 车牌号: '鲁Y12345', 司机姓名: '测试司机', 司机联系方式: '13000000000',
            'ERP 出库单号': 'WT-OUT-001', 发运备注: '走查专车整托交付',
        });
    }
    await shot('manifest');
    const shipment = await command(page, 'shipments', () => click(panel, '创建装车单'));
    if (shipment.status !== 'planned' || shipment.transport_mode !== mode) throw new Error('新建装车单状态或运输方式不符');
    await seen(field(dock(page), '物理容器回扫'));
    await seen(dock(page).getByText(shipment.shipment_no, { exact: true }));
    return shipment.shipment_no;
}

async function checkDocuments(page, documents) {
    if (!documents?.length || documents.some(doc => !doc.document_no || !doc.posted_at)) {
        throw new Error('已过账发运单缺少成品出库单或过账时间');
    }
    const success = dock(page).locator('.mes-alert--ok').filter({ hasText: '装车已确认，发运已过账' });
    await seen(success, 15000);
    for (const doc of documents) await seen(success.getByText('成品出库单 ' + doc.document_no, { exact: true }));
    await seen(success.getByText(/^成品出库过账时间/));
}

async function confirm(page, splits = {}) {
    const data = await command(page, 'confirm', () => click(dock(page), '确认装车并发运过账'));
    if (data.shipment.status !== 'confirmed') throw new Error('发运确认失败');
    for (const [sn, line] of Object.entries(splits)) {
        if (!data.packing_list.items.some(item => item.serial === sn && item.sales_line === line)) throw new Error('装箱单分行不符 ' + sn);
    }
    await checkDocuments(page, data.issue_documents);
    return data.issue_documents;
}

async function cancelLoad(page) {
    const panel = dock(page);
    await seen(panel.locator('[aria-label="清单容器"]').getByText('已扫', { exact: true }));
    await click(panel, '取消装车');
    const cancelled = await command(page, 'cancel', () => click(dialog(page), '取消装车'));
    await seen(panel.getByText('已取消', { exact: true }));
    const items = panel.locator('[aria-label="清单容器"]');
    await seen(items.getByText('待扫', { exact: true }));
    if (cancelled.status !== 'cancelled' || cancelled.totals.loaded !== 0 || cancelled.items.some(item => item.loaded_at || item.loaded_by)
        || await items.getByText('已扫', { exact: true }).count()) throw new Error('已取消的装车单残留已扫记录');
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch17-shipping');
    const ship = (key, title, fn, negative = false) => step(key, title, 'shipping', async (p, shot, go) => {
        await go('shipping');
        await fn(p, shot);
    }, negative);

    const cancel = fixtures.shippingContainers.palletCancelTest.palletNo;
    await step('01-warehouse', '仓库主管查看清单、建单、回扫并取消装车', 'whManagerShip', async (p, shot, go) => {
        await go('shipping');
        await seen(card(p, '装车单列表').getByText('WT-DISPATCH-001', { exact: false }));
        await shot('list');
        await add(p, cancel);
        await create(p, 'self_pickup', shot);
        await load(p, cancel);
        await shot('granted');
        await cancelLoad(p);
    });

    // Check capacity while both loose cartons are still unreserved.
    await ship('02-capacity', '小额销售单余量不足时不可建单', async (p) => {
        await add(p, 'CTN-WT-001');
        await add(p, 'CTN-WT-002');
        await allocate(p, 'SO-2026-SMALL');
        await seen(manifest(p).getByText(/销售行余量不足/));
        if (await btn(p, '创建装车单').isEnabled()) throw new Error('余量不足仍可建单');
    }, true);

    let dedicatedNo, issued;
    await ship('03-pallet-dedicated', '专车整托装车、异常回扫、卸下重扫并过账', async (p, shot) => {
        const pallet = 'PAL-WT-001';
        await add(p, pallet);
        dedicatedNo = await create(p, 'dedicated', shot);
        await load(p, 'UNKNOWN-BARCODE-999', 'unknown');
        await shot('unknown');
        await load(p, 'CTN-WT-001', 'unexpected');
        await shot('unexpected');
        await load(p, pallet);
        await shot('loaded');
        await load(p, pallet, 'duplicate');
        await shot('duplicate');
        const unload = await command(p, 'unload', () => click(dock(p), '卸下 ' + pallet));
        if (unload.scan.result !== 'removed' || unload.totals.loaded !== 0) throw new Error('未正确撤销本次回扫');
        await seen(dock(p).locator('[aria-atomic="true"]').filter({ hasText: '已卸下' }));
        await shot('unloaded');
        await load(p, pallet);
        issued = await confirm(p);
    });
    await ship('04-logistics', '重新读取已过账的专车装车单并修改物流信息', async (p, shot) => {
        if (!dedicatedNo || !issued) throw new Error('上一笔专车发运未成功过账');
        await field(p, '筛选运输方式').selectOption('dedicated');
        await field(p, '搜索发运单 / 车牌 / 司机 / ERP 出库单').fill(dedicatedNo);
        await card(p, '装车单列表').getByRole('button').filter({ hasText: dedicatedNo }).click();
        await seen(dock(p).getByText('已发运', { exact: true }));
        await checkDocuments(p, issued);
        await shot('reloaded');
        const logistics = card(p, '物流与车辆追踪');
        await click(logistics, '编辑物流信息');
        await fill(logistics, { 发运备注: '专车已出库，补录交接信息' });
        await shot('edit');
        const updated = await command(p, 'logistics', () => click(logistics, '保存物流信息'), 'PATCH');
        if (updated.shipment_no !== dedicatedNo || updated.status !== 'confirmed') throw new Error('物流变更未保留发运状态');
        await seen(logistics.getByText('物流信息已保存。'));
        await seen(logistics.getByText('专车已出库，补录交接信息'));
    });

    for (const [key, title, mode, containers] of [
        ['05-loose', '零担双箱发运', 'ltl', ['CTN-WT-001', 'CTN-WT-002']],
        ['06-unit', '快递按成品 SN 归入整箱', 'express', ['CTN-WT-003']],
        ['07-mixed', '自提托盘和纸箱混装并拆分销售行', 'self_pickup', ['PAL-WT-002', 'CTN-WT-004']],
    ]) {
        await ship(key, title, async (p, shot) => {
            if (mode === 'express') {
                const sn = fixtures.shippingContainers.cartonByUnitSn.unitSn;
                await add(p, sn, containers[0]);
                await seen(manifest(p).getByText(/CDU200-SU-001 已归入整箱 CTN-WT-003/));
                await shot('promoted');
            } else {
                for (const code of containers) await add(p, code);
            }
            const { line1, line2 } = fixtures.salesOrders.main;
            const splits = mode === 'self_pickup' ? { 'CDU200-SM-001': line1, 'CDU200-SM-002': line2 } : {};
            await create(p, mode, shot, splits);
            for (const code of containers) await load(p, code);
            await shot('loaded');
            await confirm(p, splits);
        });
    }

    await ship('08-cancel', '取消在装托盘并验证释放后可再次加入清单', async (p, shot) => {
        await add(p, cancel);
        await create(p, 'dedicated', shot);
        await load(p, cancel);
        await shot('loading');
        await cancelLoad(p);
        await shot('cancelled');
        await add(p, cancel);
        await shot('released');
        // A draft scan alone does not prove that the previous reservation was released.
        await create(p, 'self_pickup', suffix => shot('rescan-' + suffix));
        await load(p, cancel);
        await shot('rescanned');
        await cancelLoad(p);
    });

    // Unpacked SNs hit the packaging check before the stored-unit quality checks.
    for (const [key, code, reason, expected] of [
        ['09-unpacked', 'CDU200-UNPACKED-01', '未封箱', /装箱|装托|封箱|封托/],
        ['10-no-fqc', 'CDU200-NOFQC-01', '未终检', /装箱|终检|放行/],
        ['11-hold', fixtures.units.heldRework.sn, '冻结', /装箱|冻结|返工/],
        ['11-unknown', 'CDU200-HOLD-01', '冻结整机错码', /未找到|未识别/],
        ['12-short', 'CDU200-SHORT-01', '欠料', /装箱|欠料|补齐/],
        ['13-scrap', 'PAL-WT-SCRAP', '托盘含报废整机', /报废/],
        ['14-shipped', 'PAL-WT-REF', '已发运托盘', /已.*发运|重复装车/],
        ['15-repeat', 'CDU200-SHIPPED-REF', '已发运整机', /已.*发运|重复装车/],
    ]) {
        await ship(key, '发运拦截 · ' + reason, async (p) => {
            const [response] = await Promise.all([
                p.waitForResponse(r => new URL(r.url()).pathname.endsWith('/shipping/dispatch-scan')),
                scan(field(p, '清单扫描'), code),
            ]);
            if (![409, 422].includes(response.status())) throw new Error(reason + '未触发业务拦截，HTTP ' + response.status());
            await seen(manifest(p).getByRole('alert').filter({ hasText: expected }));
            if (await field(manifest(p), 'ERP 销售单').isVisible()) throw new Error('错误加入发运清单 ' + code);
        }, true);
    }
    await ship('16-case', '小写条码归一化为同一托盘', p => add(p, cancel.toLowerCase(), cancel));
    await ship('17-cross-order', '不同销售单的容器不可混装', async (p) => {
        await add(p, cancel);
        await allocate(p);
        const [response] = await Promise.all([
            p.waitForResponse(r => new URL(r.url()).pathname.endsWith('/shipping/dispatch-scan')),
            scan(field(p, '清单扫描'), fixtures.shippingContainers.otherSalesOrderCarton.cartonNo),
        ]);
        const entries = (await response.json()).data?.rows;
        if (!entries?.length || !entries.every(entry => entry.choices.length && entry.choices.every(c => c.order_no === fixtures.salesOrders.other.orderNo))) {
            throw new Error('跨销售单样本未限定为第二张销售单');
        }
        await seen(manifest(p).getByRole('alert').filter({ hasText: '没有共同的 ERP 销售单' }));
        if (await field(manifest(p), 'ERP 销售单').inputValue() !== mainOrder
            || await manifest(p).locator('[aria-label="待建单容器"] > li').count() !== 1) throw new Error('冲突后清单被更改');
    }, true);
}
