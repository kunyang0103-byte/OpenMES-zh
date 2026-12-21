import { btn, chapter, choose, clickAndWait, dialog, field, row, tab, waitIdle } from '../helpers.mjs';

const nodes = page => page.locator('.rd2-canvas .rd2-node[data-id]');
// The stage transform includes pan and zoom. Only the node's left/top are saved.
const position = node => node.evaluate(el => [el.style.left, el.style.top].join(', '));

async function more(page, name) {
    await btn(page, '更多操作').click();
    await clickAndWait(page, btn(page.locator('.rd2-menu'), name));
}

async function openInspectionStep(page) {
    await nodes(page).filter({ has: page.getByTitle('检验项', { exact: true }) }).first().click();
    const inspector = page.locator('aside.rd2-drawer.open[aria-label="工序属性"]');
    await inspector.waitFor();
    return inspector;
}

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
        const product = row(page, 'CDU-200').filter({ hasText: 'v0 草稿中' });
        const link = revision ? product.locator('a[href$="/' + revision + '"]')
            : product.getByRole('link', { name: '打开设计器' }).first();
        await link.waitFor();
        revision = (await link.getAttribute('href')).split('/').at(-1);
        await frame('list');
        await link.click();
        await nodes(page).first().waitFor();
    });
    const step = chapter(ctx, 'ch05', 'engineer', path + '/' + revision);
    await step('layout', '刷新、自动排布、撤销与重做', async (page, frame) => {
        await more(page, '刷新状态');
        await nodes(page).first().waitFor();
        // The layout toast can also offer 撤销.
        const toolbar = page.locator('.rd2-toolbar');
        await btn(toolbar, '自动排布').click();
        await frame('auto');
        if (await btn(toolbar, '撤销').isDisabled()) {
            // An already auto-arranged graph may have no history yet.
            await drag(page, nodes(page).first());
        }
        await btn(toolbar, '撤销').click();
        await frame('undo');
        await btn(toolbar, '重做').click();
    });
    await step('actions', '标准动作库新建作业指导', async (page, frame) => {
        await more(page, '标准动作库');
        const library = dialog(page, '标准动作库');
        await btn(library, '新建标准动作').click();
        const form = library.locator('form');
        await field(form, '动作编码').fill('WT-A-' + Date.now());
        await field(form, '动作名称').fill('走查装配复核');
        await field(form, '动作类型').selectOption('instruction');
        await field(form, '作业指导').fill('检查装配方向和标识。');
        await frame('edit');
        await btn(form, '保存标准动作版本').click();
        await form.waitFor({ state: 'hidden' });
    });
    await step('blueprint', '套用工艺蓝图选项', async page => {
        await more(page, '套用工艺蓝图…');
        await choose(field(dialog(page, '套用行业标准工艺蓝图'), '选择工艺蓝图'), /./);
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
        const inspector = await openInspectionStep(page);
        await tab(inspector, /^SOP 与工装/).click();
        await inspector.getByRole('heading', { name: 'SOP 图片' }).waitFor();
        await frame('sop');
        await inspector.getByText('作业指导图片（SOP 媒体）').scrollIntoViewIfNeeded();
        const load = btn(inspector, '加载已传图片');
        if (await load.isVisible()) await load.click();
        await frame('media');
        await tab(inspector, '基础与工位').click();
        const staffing = btn(inspector, /^安全定岗与持证门禁/);
        if (await staffing.getAttribute('aria-expanded') === 'false') await staffing.click();
        await field(inspector, /^最少上岗人数/).scrollIntoViewIfNeeded();
        await frame('safety');
        await field(inspector, 'NG 触发后处置路由').scrollIntoViewIfNeeded();
        await frame('ng');
        await btn(inspector, '关闭工序属性').click();
    });
    await step('preset', '选择巡检样板并查看工位预览', async (page, frame) => {
        const inspector = await openInspectionStep(page);
        await tab(inspector, /^作业动作/).click();
        await btn(inspector, '全屏编辑').first().click();
        const sheet = page.getByRole('dialog').filter({ has: field(page, '载入巡检样板') });
        await choose(field(sheet, '载入巡检样板'), /./);
        await btn(sheet, '确认覆盖').waitFor();
        await frame('select');
        await btn(sheet, '确认覆盖').click();
        await btn(sheet, '工位预览').click();
        await sheet.getByRole('heading', { name: /^工位端预览 · / }).scrollIntoViewIfNeeded();
        // Presets are previewed only. Discard these unsaved edits on navigation.
    });
    await step('simulate', '设计校验及运行试算', async (page, frame) => {
        await more(page, '校验 / 试运行');
        const modal = dialog(page, '校验 / 试运行');
        await btn(modal, '校验设计').click();
        await modal.getByText('设计校验通过', { exact: true }).waitFor();
        await frame('validate');
        await btn(modal, '运行试算').click();
        await modal.getByText('试运行通过', { exact: true }).waitFor();
    });
    await step('drag-save', '拖动工序并在保存重载后核对节点位置', async (page, frame) => {
        const node = nodes(page).first();
        await node.waitFor();
        const id = await node.getAttribute('data-id');
        const before = await position(node);
        await drag(page, node);
        const moved = await position(node);
        ctx.currentStep.notes.push({ id, before, moved });
        await frame('dragged');
        if (before === moved) throw new Error('拖动后工序坐标没有变化');
        await btn(page, '保存草稿').click();
        await page.getByText(/^草稿已保存/).waitFor();
        await frame('saved');
        await page.reload();
        const saved = await position(page.locator('.rd2-node[data-id="' + id + '"]'));
        ctx.currentStep.notes.push({ id, saved, persisted: saved === moved });
        if (saved !== moved) throw new Error('保存重载后工序坐标已变化');
    });
    await step('quality', '质量角色只读查看路线草稿与工序检验表', async (page, frame) => {
        await page.locator('.rd2-toolbar').getByText(/^只读模式/).waitFor();
        if (await field(page, '路线版本').inputValue() !== '0') throw new Error('质量角色未打开路线草稿');
        if (await btn(page, /^(质量签核|新增工序|保存草稿|发布 v\d+)$/).count()) {
            throw new Error('质量角色不应有工艺签核、编辑或发布入口');
        }
        await frame('review');
        const inspector = await openInspectionStep(page);
        if (await field(inspector, '当前工序标题').isEnabled()) throw new Error('质量角色可编辑工序标题');
        await btn(inspector, '查看检验表').first().click();
        await page.getByRole('dialog').getByRole('heading', { name: '检验项目' }).waitFor();
    }, { role: 'quality' });
    await step('engineer', '工程师核对路线草稿的直接发布条件', async page => {
        await btn(page, '保存草稿').waitFor();
        await btn(page, /^发布 v\d+$/).click();
        const review = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: /^发布为 v\d+ 正式版本$/ }) });
        await review.getByText(/^所有阻断检查已通过/).waitFor();
        if (!await btn(review, '确认发布').isEnabled()) throw new Error('工程师无法直接发布路线草稿');
        // Leave the draft intact for subsequent chapters.
    });
}
