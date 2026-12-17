import { getRolePage, waitIdle, snap, runStep } from '../helpers.mjs';

// Shared by the second half of the walkthrough. Always work through the rendered
// controls. Keep a failed step's UI intact for its screenshot, even inside a dialog.
export function chapterSteps(ctx, fixtures, chapter) {
    return async (key, title, role, action, expectError = false) => {
        const id = chapter.split('-')[0] + '-' + key;
        await runStep(ctx, { chapter, id, title, expectError }, async () => {
            const page = typeof role === 'string' ? await getRolePage(ctx, role) : await role();
            const shot = async (suffix = '', target = page) => {
                await snap(ctx, target, id + (suffix ? '-' + suffix : '') + '.png', { chapter, step: id, title });
            };
            const go = async (path) => {
                await page.goto(new URL('/mes/' + path, fixtures.baseUrl).href, { waitUntil: 'domcontentloaded' });
                await waitIdle(page, 100);
            };
            ctx.page = page;
            await action(page, shot, go);
            await shot();
        });
    };
}

export const note = (ctx, message) => ctx.currentStep?.notes?.push(message);
const byName = (name) => ({ name, exact: typeof name === 'string' });
export const btn = (root, name) => root.getByRole('button', byName(name));
export const field = (root, name) => root.getByLabel(name, { exact: typeof name === 'string' });
export const row = (root, hasText) => root.locator('tbody tr').filter({ hasText }).first();
export const card = (root, title) => root.getByRole('heading', byName(title)).locator('xpath=ancestor::*[contains(@class,"mes-card ") or @class="mes-card"][1]');
export const dialog = (page) => page.locator('dialog[open]').last();
export const seen = (locator, timeout = 6000) => locator.first().waitFor({ state: 'visible', timeout });
export const available = (locator, ms = 900) => seen(locator, ms).then(() => true, () => false);
export const click = (root, name) => btn(root, name).click({ timeout: 6000 });
export const tab = async (page, name) => {
    await page.getByRole('tab', byName(name)).click({ timeout: 6000 });
    await waitIdle(page);
};
export const close = async (page) => {
    const count = await page.locator('dialog[open]').count();
    if (count) {
        await dialog(page).locator('header button[aria-label="关闭"]').first().click();
        await page.locator('dialog[open]').nth(count - 1).waitFor({ state: 'detached' });
    }
};
export async function fill(root, values) {
    for (const [label, value] of Object.entries(values)) await field(root, label).fill(String(value));
}
export async function scan(input, code) {
    await input.fill(String(code));
    await input.press('Enter');
}
export async function choose(select, text) {
    const option = select.locator('option:not(:disabled)').filter({ hasText: text }).first();
    await option.waitFor({ state: 'attached', timeout: 5000 });
    await select.selectOption({ label: await option.evaluate((el) => el.label) });
}
export async function firstOption(select) {
    const option = select.locator('option:not(:disabled):not([value=""])').first();
    await option.waitFor({ state: 'attached', timeout: 5000 });
    await select.selectOption(await option.evaluate((el) => el.value));
}

export async function syncErp(page, shot) {
    const trigger = btn(page, /^立即(只读同步|同步 ERP)/);
    await seen(trigger);
    await shot('status');
    if (await trigger.isEnabled()) {
        await trigger.click();
        await seen(trigger, 15000);
        await waitIdle(page);
        await shot('sync');
    }
    const details = btn(page, '查看明细').first();
    if (await available(details)) {
        await details.click();
        await seen(dialog(page));
        await shot('detail');
        await close(page);
    }
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch11-inventory');
    const inventory = 'warehouse/inventory';
    for (const [index, role, material] of [
        ['01', 'warehouse', 'MAT-PUMP'], ['02', 'warehouse', 'MAT-VALVE'], ['03', 'quality', 'MAT-PUMP'],
    ]) {
        await step(index + '-serial-' + role, material + ' 补录与打印 SN（' + role + '）', role, async (p, shot, go) => {
            await go(inventory);
            if (role === 'quality' && !await available(field(p, '批次状态'), 3000)) {
                await seen(p.getByText(/权限|无权|禁止访问/));
                return;
            }
            await tab(p, '原料批次库存');
            await field(p, '批次状态').selectOption('released');
            await waitIdle(p);
            await shot('released');
            await field(p, '批次状态').selectOption('');
            await scan(field(p, '搜索原料批次'), material);
            await waitIdle(p);
            const supplement = btn(row(p, material), '补录 / 打印 SN');
            if (role === 'quality' && !await available(supplement, 1800)) {
                await seen(row(p, material));
                note(ctx, '质检员可读取库存，未显示补录入口。');
                return;
            }
            await supplement.click();
            const d = dialog(p);
            await seen(d.getByText(/批号|权限|操作失败/).or(d.getByRole('alert')));
            if (await d.getByRole('alert').isVisible()) note(ctx, '补录窗口提示 ' + await d.getByRole('alert').innerText());
            await shot('manual');
            if (await d.getByRole('tab', { name: /自动生成/ }).isVisible()) await tab(p, '按规则自动生成并打印');
        }, role === 'quality');
    }
    await step('04-finished', '搜索在库成品并打开关联工单', 'admin', async (p, shot, go) => {
        await go(inventory);
        await tab(p, '成品整机库存');
        // Shipped units have already left the on-hand stock list.
        const sn = fixtures.shippingContainers.palletSingle.units[0];
        await scan(field(p, '搜索成品'), sn);
        const table = p.getByRole('table', { name: '成品整机库存', exact: true });
        const item = table.getByRole('row').filter({ has: p.getByRole('cell', { name: sn, exact: true }) });
        const link = item.getByRole('link', { name: fixtures.orders.shipReady.orderNo, exact: true });
        await seen(link);
        await shot('search');
        await link.click();
        await p.waitForURL('**/mes/orders/' + fixtures.orders.shipReady.id + '*');
    });
    await step('05-bin', '新建隔离库位再编辑为普通库位', 'admin', async (p, shot, go) => {
        await go(inventory);
        await tab(p, '库位管理');
        await click(p, '新建库位');
        const d = dialog(p);
        const code = 'WT-BIN-' + Date.now().toString().slice(-6);
        await choose(field(d, '所属仓库'), 'WH-RAW');
        await fill(d, { 库位编码: code, 库位名称: '走查隔离库位' });
        await field(d, '待处理隔离区').check();
        await shot('create');
        await click(d, '保存库位');
        await d.waitFor({ state: 'hidden' });
        await scan(field(p, '搜索库位'), code);
        await click(row(p, code), '编辑库位');
        await field(d, '待处理隔离区').uncheck();
        await fill(d, { 库位名称: '走查普通库位' });
        await shot('edit');
        await click(d, '保存库位');
        await d.waitFor({ state: 'hidden' });
        await seen(row(p, '走查普通库位'));
    });
    await step('06-erp', '核对 ERP 快照时效、同步结果和明细', 'admin', async (p, shot, go) => {
        await go(inventory);
        await tab(p, 'ERP 同步与凭证对账');
        await seen(card(p, 'ERP 快照时效'));
        await syncErp(p, shot);
    });
    await step('07-reconcile', '查看未回执库存单据人工对账表单', 'admin', async (p, shot, go) => {
        await go(inventory);
        await tab(p, 'ERP 同步与凭证对账');
        await field(p, '仅看未回执').check();
        await waitIdle(p);
        await btn(p, '人工对账').first().click();
        await fill(dialog(p), { 'ERP 对账凭证号': 'WT-ERP-11', 对账备注: '核对原始凭证' });
    });
}
