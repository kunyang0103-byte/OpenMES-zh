import { btn, chapter, choose, clickAndWait, dialog, field, row, tab, waitIdle } from '../helpers.mjs';

const nodes = page => page.locator('.react-flow__node:has(.rd-node)');
const transform = node => node.evaluate(el => el.style.transform);

async function drag(page, node) {
    await node.scrollIntoViewIfNeeded();
    const box = await node.boundingBox();
    const x = box.x + box.width / 2;
    const y = box.y + box.height / 2;
    await page.mouse.move(x, y);
    await page.mouse.down();
    try {
        await page.mouse.move(x + 56, y + 42, { steps: 16 });
    } finally {
        await page.mouse.up();
    }
    await waitIdle(page, 180);
}

export async function run(ctx, fixtures) {
    const path = '/mes/engineering/routes';
    const index = chapter(ctx, 'ch05', 'engineer', path);
    let revision = fixtures.products?.cdu?.draftRevisionId ?? fixtures.draftRevisionId;
    await index('index', '按产品搜索已发布版本并打开草稿画布', async (page, frame) => {
        await field(page, '搜索产品或版本').fill('CDU-200');
        const product = row(page, 'CDU-200');
        const link = revision ? product.locator('a[href$="/' + revision + '"]')
            : product.filter({ hasText: '草稿中' }).getByRole('link', { name: '打开画布' }).first();
        await link.waitFor();
        revision = (await link.getAttribute('href')).split('/').at(-1);
        await frame('list');
        await link.click();
        await nodes(page).first().waitFor();
    });
    const step = chapter(ctx, 'ch05', 'engineer', path + '/' + revision);
    await step('layout', '刷新、自动排布、撤销与重做', async (page, frame) => {
        await clickAndWait(page, btn(page, '刷新状态'));
        await nodes(page).first().waitFor();
        await btn(page, '自动排布').click();
        await frame('auto');
        if (await btn(page, '撤销').isDisabled()) {
            // An already auto-arranged graph may have no history yet.
            await drag(page, nodes(page).first());
        }
        await btn(page, '撤销').click();
        await frame('undo');
        await btn(page, '重做').click();
    });
    await step('actions', '标准动作库新建作业指导', async (page, frame) => {
        await btn(page, '标准动作库').click();
        const library = dialog(page, '标准动作库');
        await btn(library, '新建标准动作').click();
        await field(library, '动作编码').fill('WT-A-' + Date.now());
        await field(library, '动作名称').fill('走查装配复核');
        await field(library, '动作类型').selectOption('instruction');
        await field(library, '作业指导').fill('检查装配方向和标识。');
        await frame('edit');
        await btn(library, '保存标准动作版本').click();
        await field(library, '动作编码').waitFor({ state: 'hidden' });
    });
    await step('blueprint', '套用工艺蓝图选项', async page => {
        await btn(page, '套用工艺蓝图').click();
        await choose(field(dialog(page, /工艺蓝图/), '选择工艺蓝图'), /./);
    });
    await step('excel', '工艺与标准表导入的三种格式', async (page, frame) => {
        await btn(page, '导入 Excel').click();
        const modal = dialog(page, /Excel 工艺/);
        for (const [name, key] of [[/巡检标准表/, 'inspection'], [/领料清单/, 'picking'], [/定员定岗表/, 'staffing']]) {
            await tab(modal, name).click();
            await frame(key);
        }
    });
    await step('inspector', '工序属性、SOP 媒体、安全与 NG 流转', async (page, frame) => {
        const action = page.locator('.rd-node-counters span').filter({ hasText: /^(检验表 [1-9]\d*|测试)$/ });
        await nodes(page).filter({ has: action }).first().click();
        const inspector = page.locator('.rd-inspector');
        for (const [pattern, key] of [[/富图文 SOP/, 'sop'], [/安全定岗/, 'safety'], [/NG 异常/, 'ng']]) {
            const summary = inspector.locator('summary').filter({ hasText: pattern });
            await summary.click();
            await summary.scrollIntoViewIfNeeded();
            await frame(key);
            if (key === 'sop') {
                const media = inspector.getByText('作业指导图片（SOP 媒体）');
                await media.scrollIntoViewIfNeeded();
                const load = btn(inspector, '加载已传图片');
                if (await load.isVisible()) await load.click();
                await frame('media');
            }
        }
        await btn(page, '关闭工序属性').click();
    });
    await step('preset', '选择巡检样板并查看工位预览', async (page, frame) => {
        const inspected = nodes(page).filter({ hasText: /检验表 [1-9]/ }).first();
        await nodes(page).first().waitFor();
        await (await inspected.isVisible() ? inspected : nodes(page).first()).click();
        const inspector = page.locator('.rd-inspector');
        await inspector.waitFor();
        const select = field(inspector, '更多巡检样板库').first();
        if (!await select.isVisible()) {
            await choose(field(inspector, '标准动作版本'), '过程检验表');
            await btn(inspector, '添加动作').click();
        }
        await select.click();
        await page.keyboard.press('Escape');
        await choose(select, /./);
        await frame('select');
        await btn(inspector, '应用样板').first().click();
        await inspector.locator('.rd-preview').first().scrollIntoViewIfNeeded();
        // Presets are previewed only. Discard these unsaved edits on navigation.
    });
    await step('simulate', '设计校验及运行试算', async (page, frame) => {
        await btn(page, '校验 / 试运行').click();
        const modal = dialog(page, '校验 / 试运行');
        await clickAndWait(page, btn(modal, '校验设计'));
        await frame('validate');
        await clickAndWait(page, btn(modal, '运行试算'));
        await modal.locator('.mes-alert').first().waitFor();
    });
    await step('drag-save', '拖动工序并在保存重载后核对节点位置', async (page, frame) => {
        const node = nodes(page).first();
        await node.waitFor();
        const id = await node.getAttribute('data-id');
        const before = await transform(node);
        await drag(page, node);
        const moved = await transform(node);
        ctx.currentStep.notes.push({ id, before, moved });
        await frame('dragged');
        if (before === moved) throw new Error('拖动后工序坐标没有变化');
        await btn(page, '保存草稿').click();
        await page.getByText(/^草稿已保存/).waitFor();
        await frame('saved');
        await page.reload();
        const saved = await transform(page.locator('.react-flow__node[data-id="' + id + '"]'));
        ctx.currentStep.notes.push({ id, saved, persisted: saved === moved });
        if (saved !== moved) throw new Error('保存重载后工序坐标已变化');
    });
    await step('quality', '质量角色查看签核条件及指纹', async (page, frame) => {
        const approve = btn(page, '质量签核');
        await approve.waitFor();
        await frame('review');
        if (await approve.isEnabled()) {
            await approve.click();
            await dialog(page, '质量签核').waitFor();
        } else ctx.currentStep.notes.push(await page.locator('.rd-review').innerText());
    }, { role: 'quality' });
    await step('engineer', '切回工程师查看草稿', async page => {
        await btn(page, '保存草稿').waitFor();
        const review = page.locator('.rd-review');
        if (!await review.evaluate(el => el.open)) await review.locator('summary').click();
    });
}
