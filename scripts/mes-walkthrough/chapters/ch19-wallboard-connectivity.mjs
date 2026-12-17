import { waitIdle } from '../helpers.mjs';
import { available, btn, card, chapterSteps, click, close, dialog, field, fill, firstOption, row, seen, tab } from './ch11-inventory.mjs';

async function downloadTemplate(p, locale) {
    const d = dialog(p);
    await field(d, '模板字段语言').selectOption(locale);
    const [file] = await Promise.all([
        p.waitForEvent('download'),
        click(d, '下载/导出当前产线 JSON 模板'),
    ]);
    const chunks = [];
    for await (const chunk of await file.createReadStream()) chunks.push(chunk);
    const sample = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    if (!Array.isArray(sample[locale === 'en' ? 'rows' : '行'])) throw new Error('导出模板语言或行格式不正确');
    return sample;
}

async function mqtt(p, shot, fixtures) {
    const name = '走查 MQTT ' + Date.now().toString().slice(-6);
    const topic = 'walkthrough/assembly/cycle';
    const d = dialog(p);
    await click(p, '新增连接');
    await field(d, '通信协议').selectOption('mqtt');
    await field(d, '所属产线').selectOption(String(fixtures.lines.main.id));
    await fill(d, { 连接名称: name, 消息服务器地址: 'mqtt.example.invalid', 客户端标识: 'wt-assembly-' + Date.now() });
    await field(d, '启用连接').uncheck();
    await shot('connection');
    await click(d, '保存');
    await click(row(p, name), '详情');
    await click(d, '新增主题');
    await fill(d, { 主题模式: topic });
    await field(d, '报文格式').selectOption('json');
    await click(d, '保存');
    await click(card(p, topic), '新增动作映射');
    await field(d, '动作类型').selectOption('log_event');
    await fill(d, { 字段路径: 'cycle', 触发条件: 'value > 0', 优先级: 100 });
    await d.locator('[name=action_params]').fill('{}');
    await shot('mapping');
    await click(d, '保存');
    await seen(card(p, topic).getByText('记录事件'));
    await seen(d.getByRole('table', { name: '最近报文' }));
}

async function counter(p, shot, fixtures) {
    const d = dialog(p);
    const simulated = p.locator('tbody tr').filter({ has: btn(p, '模拟脉冲') }).first();
    if (!await available(simulated, 1800)) {
        await click(p, '注册计数器');
        await firstOption(field(d, '计数来源'));
        await click(d, '保存');
        await d.waitFor({ state: 'hidden' });
    }
    await click(simulated, '配置');
    await field(d, '计数模式').selectOption('cumulative');
    await field(d, '统计类型').selectOption('good');
    await field(d, '关联工位').selectOption(String(fixtures.workstations.asm.id));
    await field(d, '批次工序').selectOption('');
    await fill(d, { 变更说明: '走查模拟计数，暂不关联生产批次' });
    await shot('config');
    await click(d, '保存');
    await d.waitFor({ state: 'hidden' });
    for (const value of [100, 101]) {
        await click(simulated, '模拟脉冲');
        await fill(d, { 模拟读数: value });
        await click(d, '保存');
        await d.waitFor({ state: 'hidden' });
        await waitIdle(p, 100);
        await shot('pulse-' + value);
    }
    await click(simulated, '查看读数');
    await seen(d.getByRole('table', { name: '计数器读数' }));
    await shot('readings');
    const review = btn(d, '复核').first();
    if (await available(review)) {
        await review.click();
        await field(d, '复核决定').selectOption('dismiss');
        await fill(d, { 复核说明: '走查模拟读数不计入生产' });
        await shot('review');
        await click(d, '保存');
        await seen(d.getByText('走查模拟读数不计入生产'));
    }
    await close(p);
    await click(simulated, '重置');
    await fill(d, { 变更说明: '模拟结束，下一次读数重新建立基线' });
    await shot('reset');
    await click(d, '保存');
    await d.waitFor({ state: 'hidden' });
    await seen(p.getByText('计数器已更新。'));
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch19-wallboard-connectivity');
    const board = (id, title, action, negative) => step(id, title, 'supervisor1', async (p, shot, go) => {
        await go('wallboard');
        await seen(field(p, '班次'));
        await action(p, shot);
    }, negative);
    const devices = (id, title, name, action) => step(id, title, 'admin', async (p, shot, go) => {
        await go('connectivity');
        await tab(p, name);
        await action(p, shot, fixtures);
    });
    await board('01-display', '深浅主题、全屏及轮询开关', async (p, shot) => {
        const theme = btn(p, /^(深色 TV 大屏|亮色办公)$/);
        await shot('initial');
        await theme.click();
        await click(p, '暂停轮询');
        await seen(p.getByText(/轮询已暂停/));
        await shot('paused');
        await click(p, '手动刷新');
        await click(p, '恢复轮询');
        await click(p, '进入全屏');
        await seen(btn(p, '退出全屏'));
        await shot('fullscreen');
        await click(p, '退出全屏');
        await theme.click();
    });
    await board('02-shifts', '逐班核对排班与未排班提示', async (p, shot) => {
        await field(p, '产线').selectOption(String(fixtures.lines.main.id));
        const shifts = field(p, '班次');
        const values = await shifts.locator('option').evaluateAll(items => items.map(o => o.value).filter(Boolean));
        for (const [index, value] of values.entries()) {
            await shifts.selectOption(value);
            await shot('shift-' + index);
        }
        await shifts.selectOption('');
    }, true);
    await board('03-staffing', '选择班次、读取并保存班组出勤', async (p, shot) => {
        await click(p, '班组出勤填报');
        const d = dialog(p);
        await field(d, '产线').selectOption(String(fixtures.lines.main.id));
        const shift = field(d, '班次');
        const names = await d.locator('datalist option').evaluateAll(options => options.map(o => o.value));
        for (const name of [...names, '']) {
            if (await shift.inputValue() !== name) {
                await shift.fill(name);
                await click(d, '读取所选班次');
            }
            await waitIdle(p, 100);
            if (await field(d, '应到人数').isVisible()) break;
        }
        await fill(d, { 应到人数: 8, 实到人数: 7, 工时系数: '3.000', 计划产量: 12, 备注: '走查出勤核对' });
        await shot('headcount');
        await click(d, '保存出勤');
        await d.waitFor({ state: 'hidden' });
    });
    await board('04-json', '导出中英文出勤模板、异常 JSON 与正确预览', async (p, shot) => {
        await click(p, '导入 JSON 模板');
        const d = dialog(p);
        await downloadTemplate(p, 'zh-CN');
        const sample = await downloadTemplate(p, 'en');
        await field(d, '粘贴 JSON').fill('{"rows":[}');
        await click(d, '预览校验');
        await seen(d.getByText(/JSON 格式有误/));
        await shot('invalid');
        await field(d, '粘贴 JSON').fill(JSON.stringify(sample, null, 2));
        await click(d, '预览校验');
        await seen(d.getByRole('table', { name: '导入预览' }));
        await seen(d.getByText(/^有效 ·/));
    });
    await board('05-handover', '交接班预览、确认与历史台账', async (p, shot) => {
        await click(p, '交接班记录');
        const d = dialog(p);
        await field(d, '交接产线').selectOption(String(fixtures.lines.main.id));
        await click(d, '刷新本班预览');
        await field(d, '交接备注').fill('走查交班，核对在制品与未闭环事项');
        await shot('preview');
        await click(d, '确认交接班');
        await seen(d.getByText(/交接班已确认/));
        await seen(d.getByRole('table', { name: '历史交接班台账' }));
    });
    await devices('06-mqtt', '创建停用的 MQTT 连接、订阅主题并配置映射', '设备连接配置', mqtt);
    await devices('07-counter', '配置计数器、模拟、复核读数并重置基线', '设备计数器', counter);
    await devices('08-monitor', '手动切换装配工位设备状态', '产线设备监控', async (p, shot) => {
        const station = p.locator('section.mes-card').filter({ hasText: 'WS-ASM' }).last();
        await click(station, '手动切换状态');
        const state = field(dialog(p), '目标状态');
        const running = await state.inputValue() === 'RUNNING';
        await state.selectOption(running ? 'IDLE' : 'RUNNING');
        await fill(dialog(p), { 切换原因: '走查工位状态反馈' });
        await shot('reason');
        await click(dialog(p), '保存');
        await seen(station.getByText(running ? '空闲' : '运行中', { exact: true }));
    });
    await devices('09-token', '签发测试网关令牌并立即吊销', '网关令牌', async (p, shot) => {
        const name = '走查网关-' + Date.now();
        const d = dialog(p);
        await click(p, '签发令牌');
        await fill(d, { 令牌名称: name });
        await shot('issue');
        // Keep the one-time plaintext out of normal and failure screenshots.
        await p.addStyleTag({ content: 'dialog input[readonly]{-webkit-text-security:disc!important}' });
        await click(d, '签发');
        await seen(field(d, '网关令牌明文'));
        await click(d, '已保存，关闭');
        await click(row(p, name), '吊销');
        await shot('revoke');
        await click(d, '确认吊销');
        await d.waitFor({ state: 'hidden' });
        await row(p, name).waitFor({ state: 'hidden' });
    });
}
