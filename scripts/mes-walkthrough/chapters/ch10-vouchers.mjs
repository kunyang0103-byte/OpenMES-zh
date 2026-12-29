import { btn, chapter, choose, clickAndWait, dialog, field, row, tab, visit, waitIdle } from '../helpers.mjs';

const path = '/mes/warehouse/issues';
const detail = page => page.locator('.mes-voucher-detail');
const lines = page => detail(page).getByRole('table', { name: '发料单明细' });
const date = days => new Date(Date.now() + (8 + 24 * days) * 3600000).toISOString().slice(0, 10);

async function openVoucher(page, fixture) {
    if (!fixture) throw new Error('夹具中缺少发料单');
    const number = fixture.voucherNo ?? fixture.voucher_no ?? (typeof fixture === 'string' ? fixture : null);
    if (number) {
        await field(page, '搜索发料单').fill(number);
        await btn(page, '查询').click();
        await page.locator('.mes-voucher-queue button').filter({ has: page.getByText(number, { exact: true }) }).click();
        await detail(page).getByRole('heading', { name: '发料单 ' + number }).waitFor();
    } else {
        await visit(page, path + '?voucher=' + encodeURIComponent(fixture.id ?? fixture));
    }
    await lines(page).waitFor();
}

async function submit(modal, label = '确认') {
    await btn(modal, label).click();
    await modal.waitFor({ state: 'hidden' });
}

async function voucherMenu(page, name, item) {
    const panel = detail(page);
    await btn(panel, name).click();
    await panel.getByRole('menu', { name, exact: true }).getByRole('menuitem', { name: item, exact: true }).click();
}

async function scan(drawer, lot) {
    const input = field(drawer, '扫描批次条码');
    await input.fill(lot);
    await input.press('Enter');
}

async function sign(page, frame, short) {
    const signable = btn(lines(page), '产线扫码核量签收');
    await signable.first().click();
    const drawer = dialog(page, '产线扫码核量签收');
    const batch = drawer.locator('[aria-label="待签收批次"] button').first();
    const lot = (await batch.innerText()).split('·')[0].trim();
    await scan(drawer, lot);
    const transfer = field(drawer, '本次签收的发料记录');
    if (await transfer.isVisible()) await choose(transfer, /./);
    const received = field(drawer, '实点签收数量');
    const issued = Number(await received.getAttribute('max'));
    if (!(issued > 0)) throw new Error('签收批次没有匹配到实发数量');
    await received.fill(String(short ? Math.max(0, issued - 1) : issued));
    if (short) {
        await drawer.getByText('实收短缺').waitFor();
        await field(drawer, '差异原因').fill('实点比仓库发出数量少一件，请复核。');
    }
    await frame('scanned');
    await submit(drawer, '确认产线签收');
}

async function adjust(page, frame, action) {
    const returns = action === '登记退料';
    await tab(page, returns ? '产线退料' : '差异补签/核销').click();
    const table = detail(page).getByRole('table', { name: returns ? '可登记退料批次' : '待核差异' });
    // Return consumables so the component lots stay available to later assembly chapters.
    const scope = returns ? row(table, 'LOT-BOLT-01') : table;
    const actions = btn(scope, action).and(table.locator('button:enabled'));
    await actions.first().waitFor();
    const remaining = await actions.count();
    await actions.first().click();
    const modal = dialog(page, returns ? '产线退料' : '差异' + action);
    const lot = (await modal.locator('p.mes-numeric').innerText()).match(/原发料批次 (.+?) ·/)[1];
    await field(modal, '扫描原发料批次').fill(lot);
    const quantity = field(modal, returns ? '退料数量' : '处理数量');
    const limit = Number(await quantity.getAttribute('max'));
    // Preserve part of the discrepancy for the separate warehouse write-off.
    const amount = action === '补签' && remaining === 1 ? Math.min(1, limit / 2) : Math.min(1, limit);
    await quantity.fill(String(amount));
    await field(modal, '原因').fill(returns ? '产线清点后退回未使用物料' : '仓库与产线共同复点，登记' + action);
    await frame('confirm');
    await submit(modal);
}

async function download(ctx, page, locator) {
    const [file] = await Promise.all([page.waitForEvent('download', { timeout: 12000 }), locator.click()]);
    const failure = await file.failure();
    if (failure) throw new Error('下载未完成 ' + failure);
    ctx.currentStep.notes.push({ downloaded: file.suggestedFilename() });
}

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch10', 'warehouse', path);
    const vouchers = fixtures.vouchers ?? {};
    const unique = Date.now().toString(36).toUpperCase();
    const reason = '走查装配损耗-' + unique;
    const voucherStep = (id, title, role, key, action) => step(id, title, async (page, frame) => {
        await openVoucher(page, vouchers[key]);
        await action(page, frame);
    }, { role });
    await step('queue', '队列九种状态与物料搜索', async (page, frame) => {
        const queue = page.getByRole('group', { name: '发料单队列状态' });
        for (const [index, label] of ['全部', '紧急补发', '待备料', '拣料中', '待产线签收', '部分签收', '差异待核', '已签收', '已关闭'].entries()) {
            await clickAndWait(page, btn(queue, new RegExp('^' + label)));
            await frame('status-' + index);
        }
        await btn(queue, /^全部/).click();
        await field(page, '搜索发料单').fill('MAT-TUBE');
        await btn(page, '查询').click();
    });
    await step('request', '生产人员主动发起领料', async (page, frame) => {
        await btn(page, '生产发起领料单').click();
        const modal = dialog(page, '生产发起领料单');
        const order = fixtures.orders?.active?.orderNo ?? 'WO-WT-ACTIVE-01';
        await field(modal, '查找已下达工单').fill(order);
        await clickAndWait(page, btn(modal, '查询'));
        await choose(field(modal, '领料工单'), order);
        await field(modal, /^MAT-TUBE .*请领数量/).first().fill('1');
        await field(modal, '领料备注（选填）').fill('生产领料走查-' + unique);
        await frame('form');
        await submit(modal, '确认发起领料');
        await page.getByText(/^已创建领料单/).waitFor();
    }, { role: 'operator1' });

    for (const byStation of [false, true]) {
        const label = byStation ? '按工位打印备料单' : '导出 ERP 备料清单';
        await voucherStep(byStation ? 'print' : 'export', label, 'warehouse', 'pendingIssue', async (page, frame) => {
            await voucherMenu(page, '打印 / 导出', byStation ? '按工位打印备料单' : '导出 / 打印备料清单');
            const modal = dialog(page, byStation ? '按工位分组备料与发料单' : label);
            await btn(modal, '打印备料单').waitFor();
            await frame('preview');
            if (byStation) {
                await btn(modal, '打印备料单').click();
            } else {
                await download(ctx, page, modal.getByRole('link', { name: '下载 Excel (.xlsx)' }));
                await clickAndWait(page, btn(modal, '按 ERP 任务号展开'));
                await download(ctx, page, modal.getByRole('link', { name: '下载 CSV' }));
            }
        });
    }
    await voucherStep('serial', '查看序列号缺口、补录与打印入口', 'warehouse', 'pendingIssue', async (page, frame) => {
        const item = row(lines(page), /MAT-PUMP|MAT-VALVE/).first();
        await btn(item, '仓库扫码发料').click();
        const drawer = dialog(page, '仓库扫码发料');
        const lot = drawer.locator('[aria-label="可发料批次"] button').first();
        const inventory = await lot.innerText();
        await lot.click();
        const free = Number(inventory.match(/已录 SN\s*(\d+)/)?.[1] ?? 0);
        // A fully serialized lot hides this button. Preview the shortage prompt without submitting an over-issue.
        await field(drawer, '本次发料数量').fill(String(free + 1));
        await btn(drawer, '去补录本批零件 SN').click();
        const modal = dialog(page, '补录 / 打印 SN');
        await modal.getByText(/^批号 /).waitFor();
        await frame('capacity');
        if (await tab(modal, '手工/扫码粘贴补录').isVisible()) {
            await tab(modal, '按规则自动生成并打印').click();
            await frame('auto');
            await tab(modal, '手工/扫码粘贴补录').click();
            await modal.locator('textarea[name=serials]').fill('WT-SN-' + unique);
            await btn(modal, '确认补录').click();
            await modal.getByText(/已补录 1 个 SN/).waitFor();
        } else ctx.currentStep.notes.push('当前批次没有可补录的名额。');
        const print = modal.getByRole('link', { name: /打印全部本批/ });
        const [response] = await Promise.all([
            page.context().waitForEvent('response', { predicate: r => r.url().includes('/serial-labels'), timeout: 12000 }),
            print.click(),
        ]);
        ctx.currentStep.notes.push({ labelStatus: response.status(), type: response.headers()['content-type'] });
        if (!response.ok()) throw new Error('SN 标签读取失败');
    });
    for (const cross of [false, true]) {
        await voucherStep(cross ? 'cross' : 'issue', cross ? '从 WH-AUX 跨仓发料' : '单行扫码发料', 'warehouse', 'pendingIssue', async (page, frame) => {
            const line = row(lines(page), 'MAT-TUBE').first();
            await btn(line, '仓库扫码发料').click();
            const drawer = dialog(page, '仓库扫码发料');
            const lot = cross ? 'LOT-TUBE-AUX' : 'LOT-TUBE-01';
            if (cross) await btn(drawer, /LOT-TUBE-AUX .*WH-AUX/).waitFor();
            await scan(drawer, lot);
            // Only one tube is outstanding. Split it across the two released lots,
            // keeping the separate pump line for the subsequent batch issue.
            await field(drawer, '本次发料数量').fill('0.5');
            await frame('lot');
            await submit(drawer, '确认仓库发料');
        });
    }
    await voucherStep('batch', '按台套批量发料并核对批次', 'warehouse', 'pendingIssue', async (page, frame) => {
        await btn(detail(page), '按 N 台套批量发料').click();
        const drawer = dialog(page, '按台套批量扫码发料');
        await btn(drawer, '剩余可配台套').click();
        await frame('remaining');
        await field(drawer, '发料台套数').fill('1');
        await btn(drawer, '按当前台套数重算用量').click();
        await drawer.locator('.mes-batch-line input:checked').first().waitFor();
        await frame('one');
        await submit(drawer, '确认批量发料');
    });
    await voucherStep('erp', '登记 ERP 凭证号', 'warehouse', 'pendingIssue', async page => {
        await voucherMenu(page, '更多', '登记 ERP 凭证号（手工）');
        const modal = dialog(page, '登记 ERP 凭证号');
        await field(modal, '凭证状态').selectOption('posted');
        await field(modal, 'ERP 凭证号').fill('WT-ERP-' + unique);
        await field(modal, 'ERP 备注').fill('已核对发料清单');
        await submit(modal);
    });
    // The fixture contains one unsigned transfer. A short receipt followed by a
    // write-off permits a new, independently signable transfer on this voucher.
    await voucherStep('short', '实点短签并填写差异原因', 'operator1', 'awaitingSign',
        (page, frame) => sign(page, frame, true));
    await voucherStep('reissue', '短签核销后按原单补发', 'warehouse', 'awaitingSign', async (page, frame) => {
        await adjust(page, frame, '核销');
        await btn(row(lines(page), 'MAT-BOLT'), '仓库扫码发料').click();
        const drawer = dialog(page, '仓库扫码发料');
        await scan(drawer, fixtures.materials?.bolt?.lot ?? 'LOT-BOLT-01');
        await field(drawer, '本次发料数量').fill('1');
        await submit(drawer, '确认仓库发料');
    });
    await voucherStep('sign', '补发批次整批扫码签收', 'operator1', 'awaitingSign',
        (page, frame) => sign(page, frame, false));
    for (const [id, role, action] of [['supplement', 'operator1', '补签'], ['writeoff', 'warehouse', '核销'], ['return', 'warehouse', '登记退料']]) {
        await voucherStep(id, action, role, id === 'return' ? 'signedReturnable' : 'discrepancy',
            (page, frame) => adjust(page, frame, action));
    }
    await voucherStep('extra', '操作员申请超领', 'operator1', 'pendingIssue', async (page, frame) => {
        await tab(page, '超领申请与审批').click();
        await btn(page, '申请超领').click();
        const modal = dialog(page, '发起超领申请');
        await choose(field(modal, '锁定物料行'), 'MAT-TUBE');
        await field(modal, '超领数量').fill('1');
        await field(modal, '原因').fill(reason);
        await frame('apply');
        await submit(modal);
        await row(detail(page), reason).waitFor();
    });
    for (const [role, label] of [['engineer', '工艺审批'], ['quality', '质量审批']]) {
        await voucherStep('approve-' + role, label + '超领申请', role, 'pendingIssue', async (page, frame) => {
            await tab(page, '超领申请与审批').click();
            await btn(row(detail(page), reason), label).click();
            const modal = dialog(page, '审批超领申请');
            await modal.getByText(new RegExp(reason)).waitFor();
            await frame('review');
            await submit(modal);
        });
    }
    await voucherStep('substitute', '登记本工单临时替代料', 'engineer', 'pendingIssue', async (page, frame) => {
        await tab(page, '替代料登记与质量确认').click();
        await btn(page, '登记替代料').click();
        const modal = dialog(page, '登记替代料');
        await choose(field(modal, '锁定物料行'), 'MAT-TUBE');
        await field(modal, '批准范围').selectOption('order');
        for (const [label, value] of Object.entries({
            替代物料编码: 'MAT-ALT-TUBE', 原料折算量: '1', 替代料用量: '1', 生效日期: date(0),
            失效日期: date(7), 工艺批准依据: 'WT-ENG-' + unique, 原因: '等规格软管替代走查',
        })) await field(modal, label).fill(value);
        await modal.getByRole('checkbox', { name: '需要质量确认' }).check();
        await frame('form');
        await submit(modal);
    });
    await voucherStep('confirm-substitute', '质量人员确认替代料', 'quality', 'pendingIssue', async page => {
        await tab(page, '替代料登记与质量确认').click();
        const pending = row(detail(page), '待质量确认').filter({ hasText: date(7) });
        await btn(pending, '质量确认').click();
        const modal = dialog(page, '质量确认替代料');
        await field(modal, '质量确认依据').fill('WT-QA-' + unique);
        await submit(modal);
    });
}
