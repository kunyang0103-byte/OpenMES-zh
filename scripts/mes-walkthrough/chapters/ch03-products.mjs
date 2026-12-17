import { readFile } from 'node:fs/promises';
import { btn, chapter, choose, dialog, field, row, tab, waitIdle } from '../helpers.mjs';

async function selectProduct(page) {
    await field(page, '搜索产品').fill('CDU-200');
    await field(page, '产品状态筛选').selectOption('active');
    await page.locator('ul[aria-label="产品列表"] button').filter({ has: page.getByText('CDU-200', { exact: true }) }).click();
    await waitIdle(page, 120);
}

async function openBom(page) {
    await selectProduct(page);
    await btn(page, '管理 BOM').first().click();
    const drawer = dialog(page, /^管理 BOM/);
    await tab(drawer, '模板 BOM').click();
    await waitIdle(page, 150);
    return drawer;
}

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch03', 'engineer', '/mes/engineering/products');
    const unique = Date.now().toString(36).toUpperCase();
    await step('search', '状态筛选并选中 CDU-200', async (page, frame) => {
        await field(page, '产品状态筛选').selectOption('inactive');
        await frame('inactive');
        await selectProduct(page);
    });
    await step('document', '工程图纸上传与预览', async (page, frame) => {
        await selectProduct(page);
        await btn(page, '工程图纸 / 3D').first().click();
        const drawer = dialog(page, /工程图纸与 3D/);
        await drawer.locator('summary').filter({ hasText: '上传工程文档' }).click();
        const name = 'CDU-200-' + unique + '.png';
        await field(drawer, '工程文件').setInputFiles({
            name, mimeType: 'image/png',
            buffer: await readFile(fixtures.sampleFiles?.photoPng ?? '/tmp/wt-sample-photo.png'),
        });
        await field(drawer, '版本号').fill('WT-' + unique);
        await btn(drawer, '上传').click();
        const item = drawer.locator('li').filter({ hasText: name });
        await item.waitFor();
        await frame('uploaded');
        await btn(item, '预览').click();
        await dialog(page, name).locator('img, iframe, [role=alert]').first().waitFor();
    });
    for (const duplicate of [false, true]) {
        await step(duplicate ? 'duplicate' : 'new', duplicate ? '产品编码重复校验' : '新建产品', async page => {
            const code = duplicate ? 'CDU-200' : 'WT-P-' + unique;
            await btn(page, '新建产品').click();
            const editor = dialog(page, '新建产品');
            await field(editor, '编码').fill(code);
            await field(editor, '名称').fill('走查样机');
            await btn(editor, '保存').click();
            if (duplicate) await editor.getByRole('alert').first().waitFor();
            else await page.locator('ul[aria-label="产品列表"]').getByText(code, { exact: true }).waitFor();
        }, { expectError: duplicate });
    }
    await step('revision', '新建草稿版本并关联工艺模板', async (page, frame) => {
        await selectProduct(page);
        await btn(page, '新建草稿版本').click();
        const code = 'WT-' + unique;
        await field(dialog(page, '新建草稿版本'), '版本编码').fill(code);
        await btn(dialog(page, '新建草稿版本'), '保存').click();
        const revision = row(page, code);
        await btn(revision, '关联模板').waitFor();
        await frame('draft');
        await btn(revision, '关联模板').click();
        const editor = dialog(page, '关联工艺模板');
        await choose(field(editor, '关联工艺模板'), /./);
        await btn(editor, '保存').click();
        await btn(revision, '更换模板').waitFor();
    });
    await step('wizard', '一键向导新建及复用现有产品', async (page, frame) => {
        await btn(page, '新产品一键向导').click();
        const wizard = dialog(page, '新产品一键向导');
        await frame('new');
        const reuse = wizard.getByRole('checkbox');
        await reuse.check();
        await choose(field(wizard, '已有产品编码'), /^CDU-200\b/);
        await frame('reuse');
        await reuse.uncheck();
    });
    await step('bom-row', '模板 BOM 新增并编辑组件', async (page, frame) => {
        const drawer = await openBom(page);
        await btn(drawer, '新增 BOM 行').click();
        const add = drawer.getByRole('form', { name: '新增 BOM 行' });
        const material = field(add, '物料');
        const existing = await drawer.locator('table[aria-label="模板 BOM 明细"]').innerText();
        const options = material.locator('option:not([value=""])');
        await options.first().waitFor({ state: 'attached' });
        const available = (await options.allTextContents()).find(label => !existing.includes(label.split(' · ')[0]) && !label.includes('已停用'));
        if (available) await material.selectOption({ label: available });
        else {
            await field(add, '组件类型').selectOption('product');
            await choose(field(add, '子产品'), 'WT-P-' + unique);
        }
        await field(add, '用量').fill('2');
        await field(add, '备注').fill('走查-' + unique);
        await btn(add, '保存').click();
        const item = row(drawer, '走查-' + unique);
        await item.waitFor();
        await frame('added');
        await btn(item, '编辑').click();
        const edit = drawer.getByRole('form', { name: '编辑 BOM 行' });
        await field(edit, '用量').fill('3');
        await btn(edit, '保存').click();
        await edit.waitFor({ state: 'hidden' });
    });
    await step('bom-csv', 'CSV 导入预览与提交', async (page, frame) => {
        await btn(await openBom(page), 'CSV 导入').click();
        const modal = dialog(page, 'CSV BOM 导入向导');
        await field(modal, 'CSV 或 Excel 文件').setInputFiles(fixtures.sampleFiles?.bomCsv ?? '/tmp/wt-bom.csv');
        await btn(modal, '预览文件').click();
        await modal.getByRole('table', { name: 'CSV 导入预览' }).waitFor();
        await frame('preview');
        await btn(modal, '确认导入').click();
        await modal.getByText('导入已完成').waitFor();
    });
    await step('bom-sync', '查看执行快照与合并同步', async (page, frame) => {
        const drawer = await openBom(page);
        await tab(drawer, /快照/).click();
        await frame('snapshots');
        await tab(drawer, '模板 BOM').click();
        await btn(drawer, '从路线 / ERP 快照同步').click();
        await frame('sources');
        await choose(field(drawer, '来源快照'), /./);
        await field(drawer, '同步方式').selectOption('merge');
        await btn(drawer, '确认同步').click();
        await drawer.getByText(/^已从「/).waitFor();
    });
}
