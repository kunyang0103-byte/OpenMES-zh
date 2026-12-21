import { btn, chapter, dialog, field, row, tab, waitIdle } from '../helpers.mjs';

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch04', 'engineer', '/mes/engineering/materials');
    const unique = Date.now().toString(36).toUpperCase();
    const prefix = 'WT-M-' + unique;
    await step('catalog', '物料目录搜索、追溯方式、分类与启用状态', async (page, frame) => {
        await tab(page, '物料目录').click();
        await field(page, '搜索物料').fill('MAT-TUBE');
        await field(page, '追溯方式').selectOption('batch');
        await field(page, '启用状态').selectOption('1');
        await frame('active');
        await field(page, '物料分类').selectOption('0');
        await frame('uncategorized');
        await btn(page, '清空筛选').click();
        await btn(page, '刷新目录').click();
    });
    for (const suffix of ['A', 'B', 'duplicate']) {
        const duplicate = suffix === 'duplicate';
        await step('new-' + suffix, duplicate ? '重复物料编码校验' : '新建走查物料', async page => {
            const code = duplicate ? 'MAT-TUBE' : prefix + suffix;
            await btn(page, '新建物料').click();
            const editor = dialog(page, '新建物料');
            await field(editor, '物料编码').fill(code);
            await field(editor, '物料名称').fill('走查配件' + suffix);
            await field(editor, '追溯方式').selectOption('none');
            await btn(editor, '保存').click();
            if (duplicate) await editor.getByRole('alert').first().waitFor();
            else await editor.waitFor({ state: 'hidden' });
        }, { expectError: duplicate });
    }
    const code = prefix + 'A';
    const find = async page => {
        await field(page, '搜索物料').fill(prefix);
        await row(page, code).waitFor();
    };
    await step('edit', '编辑物料名称和损耗率', async page => {
        await find(page);
        await btn(page, '编辑物料 ' + code).click();
        const editor = dialog(page, '编辑物料');
        await field(editor, '物料名称').fill('走查配件（调整）');
        await field(editor, '默认损耗率（%）').fill('1.5');
        await btn(editor, '保存').click();
        await row(page, code).getByText('走查配件（调整）').waitFor();
    });
    await step('batch', '勾选多行并批量设置追溯方式', async (page, frame) => {
        await find(page);
        await field(page, '选择物料 ' + code).check();
        await field(page, '选择物料 ' + prefix + 'B').check();
        await frame('checked');
        await btn(page, '批量改为批次').click();
        const review = dialog(page, '批量修改追溯方式');
        await review.getByText(/本次将变更 2 种物料/).waitFor();
        const impact = review.getByRole('checkbox', { name: /^已知晓上述影响并确认修改/ });
        if (await impact.isVisible()) await impact.check();
        await btn(review, '确认修改').click();
        await page.getByText(/已将 2 种物料/).waitFor();
    });
    await step('active', '停用与重新启用走查物料', async (page, frame) => {
        await find(page);
        const item = row(page, code);
        await btn(item, '停用').click();
        await btn(item, '启用').waitFor();
        await frame('inactive');
        await btn(item, '启用').click();
        await btn(item, '停用').waitFor();
    });
    for (const alias of [false, true]) {
        const label = alias ? '单位别名' : '物料分类';
        const id = (alias ? 'WTU' : 'WTT') + unique;
        const key = alias ? '单位别名' : '分类编码';
        const value = alias ? '标准单位' : '分类名称';
        await step(alias ? 'alias' : 'type', '新建并编辑' + label, async (page, frame) => {
            await tab(page, alias ? '计量单位别名' : label).click();
            await btn(page, '新建' + label).click();
            const add = dialog(page, '新建' + label);
            await field(add, key).fill(id);
            await field(add, value).fill(alias ? 'pcs' : '走查分类');
            await btn(add, '保存').click();
            await add.waitFor({ state: 'hidden' });
            const search = page.getByRole('searchbox', { name: '搜索' + label });
            await search.fill(id);
            await search.press('Enter');
            await row(page, id).waitFor();
            await frame('created');
            await btn(row(page, id), '编辑').click();
            const edit = dialog(page, '编辑' + label);
            await field(edit, alias ? key : value).fill(alias ? id + 'X' : '走查分类（调整）');
            await btn(edit, '保存').click();
            await edit.waitFor({ state: 'hidden' });
            await waitIdle(page, 100);
        });
    }
}
