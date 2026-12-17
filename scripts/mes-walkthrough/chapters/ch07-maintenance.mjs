import { btn, chapter, choose, clickAndWait, dialog, field, row, tab } from '../helpers.mjs';

const localTime = (days = 0) => new Date(Date.now() + (8 + 24 * days) * 3600000).toISOString().slice(0, 16);

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch07', 'admin', '/mes/maintenance');
    const code = 'WT-T-' + Date.now().toString(36).toUpperCase();
    await step('calibration', '校准到期提醒与筛选', async (page, frame) => {
        await tab(page, '工装与计量仪器').click();
        await page.getByText('计量与校准到期提醒').waitFor();
        await btn(page, /^已超期/).click();
        await frame('overdue');
        await btn(page, /^7 天内到期/).click();
        await frame('soon');
        await btn(page, '查看全部工装').click();
    });
    await step('tools', '新增仪器并维护校准日期', async (page, frame) => {
        await btn(page, '新建工装或仪器').click();
        const editor = dialog(page, '新建工装或仪器');
        await field(editor, '编码').fill(code);
        await field(editor, '名称').fill('走查压力表');
        const type = field(editor, '工位类型');
        if (await type.evaluate(s => s.required || s.options.length > 1)) await choose(type, /./);
        await field(editor, '下次校准日期').fill(localTime(4).slice(0, 10));
        await btn(editor, '保存').click();
        const item = row(page, code);
        await item.waitFor();
        await frame('created');
        await btn(item, '编辑').click();
        const edit = dialog(page, '编辑工装或仪器');
        await field(edit, '下次校准日期').fill(localTime(6).slice(0, 10));
        await field(edit, '说明').fill('走查校准周期调整');
        await btn(edit, '保存').click();
        await edit.waitFor({ state: 'hidden' });
    });
    await step('generate', '检查维保计划并生成到期工单', async (page, frame) => {
        await clickAndWait(page, tab(page, '校准与维保计划'));
        await frame('plans');
        await clickAndWait(page, btn(page, '立即生成到期工单'));
    });
    for (const cancel of [false, true]) {
        const name = (cancel ? '取消检查-' : '校准检查-') + code;
        await step(cancel ? 'cancel' : 'complete', cancel ? '新建与取消维保工单' : '创建、开工与完工登记', async (page, frame) => {
            await tab(page, '维保工单').click();
            await btn(page, '新建维保工单').click();
            const editor = dialog(page, '新建维保工单');
            await field(editor, '工单标题').fill(name);
            await field(editor, '维保类型').selectOption('inspection');
            const tool = field(editor, '工装或仪器');
            if (await tool.locator('option').filter({ hasText: code }).count()) await choose(tool, code);
            else await choose(field(editor, '产线'), 'L1-CDU');
            await field(editor, '计划执行时间').fill(localTime());
            await btn(editor, '保存').click();
            const item = row(page, name);
            await item.waitFor();
            await frame('created');
            if (cancel) {
                await btn(item, '取消工单').click();
                await btn(dialog(page, '取消工单'), '确认取消').click();
                await item.getByText('已取消', { exact: true }).waitFor();
            } else {
                await btn(item, '开始执行').click();
                await btn(item, '完工登记').waitFor();
                await frame('started');
                await btn(item, '完工登记').click();
                const complete = dialog(page, '完工登记');
                await field(complete, '处理说明').fill('检查与校准合格');
                await field(complete, '实际费用').fill('25');
                await btn(complete, '确认完工').click();
                await item.getByText('已完工', { exact: true }).waitFor();
            }
        });
    }
}
