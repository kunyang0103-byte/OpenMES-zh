import { btn, chapter, choose, closeDialog, dialog, field, row, tab } from '../helpers.mjs';

async function selectLine(page) {
    await tab(page, '产线与工位').click();
    await field(page, '搜索产线').fill('L1-CDU');
    await page.locator('ul[aria-label="产线列表"] button').filter({ hasText: 'L1-CDU' }).click();
}

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch06', 'engineer', '/mes/engineering/lines');
    const suffix = Date.now().toString(36).toUpperCase();
    const capability = 'WT-C-' + suffix;
    const station = 'WT-S-' + suffix;
    await step('models', '核对并维护产线适用产品型号', async (page, frame) => {
        await selectLine(page);
        await btn(page, '维护适用型号').click();
        const drawer = dialog(page, '适用产品型号');
        const product = drawer.getByRole('checkbox', { name: /^CDU-200\b/ });
        const selected = await product.isChecked();
        await product.setChecked(!selected);
        await frame('changed');
        if (selected) {
            // Never remove a model needed by planning.
            await product.check();
            await closeDialog(drawer);
        } else await btn(drawer, '保存适用型号').click();
    });
    await step('capability', '工位能力字典新增与编辑', async (page, frame) => {
        await tab(page, '工位能力字典').click();
        await btn(page, '新建能力').click();
        const drawer = dialog(page, '新建能力');
        await field(drawer, '编码').fill(capability);
        await field(drawer, '名称').fill('走查工装能力');
        await btn(drawer, '保存').click();
        const item = row(page, capability);
        await item.waitFor();
        await frame('created');
        await btn(item, '编辑能力').click();
        const edit = dialog(page, '编辑能力');
        await field(edit, '说明').fill('走查用设备能力');
        await btn(edit, '保存').click();
        await item.getByText('走查用设备能力').waitFor();
    });
    await step('station', '新建工位并编辑并发容量', async (page, frame) => {
        await selectLine(page);
        await btn(page, '新建工位').click();
        const editor = dialog(page, '新建工位');
        await field(editor, '编码').fill(station);
        await field(editor, '名称').fill('走查工位');
        const type = field(editor, '主工位类型');
        await type.locator('option:not([value=""])').first().waitFor({ state: 'attached' });
        const ownType = type.locator('option').filter({ hasText: capability });
        await choose(type, await ownType.count() ? capability : /./);
        await btn(editor, '保存').click();
        const item = row(page, station);
        await item.waitFor();
        await frame('created');
        await btn(item, '编辑工位').click();
        const edit = dialog(page, '编辑工位');
        await field(edit, '并发容量').fill('2');
        await btn(edit, '保存').click();
        await edit.waitFor({ state: 'hidden' });
    });
    await step('toggle', '停用并重新启用新工位', async (page, frame) => {
        await selectLine(page);
        const item = row(page, station);
        await btn(item, '停用工位').click();
        await btn(item, '启用工位').waitFor();
        await frame('inactive');
        await btn(item, '启用工位').click();
        await btn(item, '停用工位').waitFor();
    });
}
