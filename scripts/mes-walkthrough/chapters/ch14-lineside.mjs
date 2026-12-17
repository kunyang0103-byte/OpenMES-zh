import { waitIdle } from '../helpers.mjs';
import { btn, chapterSteps, click, close, dialog, field, fill, row, seen, tab } from './ch11-inventory.mjs';

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch14-lineside');
    const warehouse = (key, title, action) => step(key, title, 'admin', async (p, shot, go) => {
        await go('lineside');
        // The menu shows warehouse and line names, not warehouse codes.
        await field(p, '线边仓').selectOption(String(fixtures.warehouses.lineside.id));
        await seen(p.locator('[aria-label="余料统计"]'));
        await waitIdle(p, 120);
        await action(p, shot);
    });
    const material = 'MAT-BOLT';
    const project = 'WT-LS-14';
    for (const [key, type, label, qty] of [
        ['01-opening', 'opening_balance', '期初录入', 5], ['02-consume', 'manual_consume', '手工耗用', 1],
    ]) {
        await warehouse(key, label + '并查询异动流水', async (p, shot) => {
            await click(p, '手工录入/核销');
            const d = dialog(p);
            await field(d, '记账类型').selectOption(type);
            await field(d, '物料类别').selectOption('consumable');
            await fill(d, { 物料编码: material, 数量: qty, 记账原因: '走查' + label, 项目号: project });
            await shot('entry');
            await click(d, '确认记账');
            await d.waitFor({ state: 'hidden' });
            await tab(p, '扣账与异动流水');
            await field(p, '异动类型').selectOption(type);
            await field(p, '项目号').fill(project);
            await click(p, '查询流水');
            await seen(row(p, '走查' + label));
        });
    }
    await warehouse('03-balance', '余料统计、按项目筛选并手动切换高值判定', async (p, shot) => {
        await tab(p, '余料统计与账面库存');
        await click(p, '一键余料统计');
        await shot('kpis');
        await fill(p, { 物料编码或名称: material, 项目号: project });
        await field(p, '物料类别').selectOption('consumable');
        await click(p, '筛选');
        await waitIdle(p);
        const flag = field(p, material + ' 高值标记').first();
        const initial = await flag.inputValue();
        await flag.selectOption('true');
        await waitIdle(p);
        await field(p, '高值筛选').selectOption('1');
        await click(p, '筛选');
        await seen(row(p, /高值 · 手动/));
        await shot('high-value');
        await flag.selectOption(initial);
        await waitIdle(p);
        await click(p, '重置');
    });
    await warehouse('04-count', '对所选物料发起盘点、保存实盘量并确认调账', async (p, shot) => {
        await tab(p, '余料统计与账面库存');
        await field(p, '物料编码或名称').fill(material);
        await click(p, '筛选');
        await waitIdle(p);
        await field(p, '选择 ' + material).first().check();
        await click(p, '发起线边盘点');
        const d = dialog(p);
        await field(d, '盘点范围').selectOption('selected');
        await fill(d, { 盘点备注: '走查勾选物料实盘' });
        await shot('selected');
        await click(d, '创建盘点单');
        const lines = d.locator('table[aria-label="盘点明细"] tbody tr');
        await seen(lines);
        for (const line of await lines.all()) {
            const book = Number(await line.locator('td').nth(3).innerText());
            if (!Number.isFinite(book)) throw new Error('未能读取盘点行账面量');
            await field(line, /实盘量$/).fill(String(Math.max(0, book)));
            await field(line, /备注$/).fill('实物清点核对');
        }
        await click(d, '保存实盘量');
        await click(d, '确认盘点');
        await seen(btn(d, '确认调账'));
        await shot('confirm');
        await click(d, '确认调账');
        await seen(d.getByText('已确认', { exact: true }));
        await shot('confirmed');
        await close(p);
        await tab(p, '线边盘点单');
        await field(p, '盘点状态').selectOption('confirmed');
        await click(p, '刷新列表');
        await seen(row(p, '已确认'));
    });
    await warehouse('05-settings', '保存线边仓阈值与设置', async (p, shot) => {
        await tab(p, '线边仓设置');
        await fill(p, { 备注: '走查核对高值阈值与产线归属' });
        await shot('edit');
        await click(p, '保存设置');
        await seen(p.getByText('线边仓设置已保存。'));
    });
    await warehouse('06-create', '核对新建线边仓的适用范围及关联产线', async (p, shot) => {
        await click(p, '新建线边仓');
        const d = dialog(p);
        await fill(d, { '线边仓编码（选填）': 'WT-LS-02', 线边仓名称: '走查备用线边仓', 高值单价阈值: 500 });
        await shot('scope');
        await field(d, '适用范围').selectOption('lines');
        await seen(d.getByText('关联产线', { exact: true }));
        await field(d, /^L2-CDU/).check();
        await seen(btn(d, '创建线边仓'));
    });
}
