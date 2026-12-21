import { btn, chapter, choose, clickAndWait, closeDialog, dialog, field, row, tab, waitIdle } from '../helpers.mjs';

const accepted = 'WO-WT-ACCEPT-01';
const backlog = 'WO-WT-UNSCHED-01';
const timeline = page => page.locator('[aria-label="产线排程时间轴"]');
const bars = page => timeline(page).locator('button[draggable=true]');

async function orderAction(page, name, order = accepted) {
    await field(page, '搜索工单').fill(order);
    await btn(page, '查询').click();
    await btn(row(page, order), name).click();
}

async function gantt(page) {
    await clickAndWait(page, tab(page, '甘特排程'));
    await timeline(page).waitFor();
}

async function releaseForm(page, fixtures, reference, mode) {
    await btn(page, '下达生产工单').click();
    const drawer = dialog(page, '下达生产工单');
    await field(drawer, '工单号 / 计划编号').fill(reference);
    const revision = field(drawer, '已发布产品版本');
    const id = fixtures.products?.cdu?.releasedRevisionId;
    await revision.locator('option').filter({ hasText: 'CDU-200' }).first().waitFor({ state: 'attached' });
    if (id && await revision.locator('option[value="' + id + '"]').count()) await revision.selectOption(String(id));
    else {
        const rev1 = /CDU-200.*(?:rev\s*1|[ARV]0?1\b)/i;
        await choose(revision, await revision.locator('option').filter({ hasText: rev1 }).count() ? rev1 : 'CDU-200');
    }
    if (mode === 'split') {
        const split = drawer.getByRole('checkbox', { name: '跨线拆分多单' });
        if (!await split.isVisible()) {
            const available = await field(drawer, '生产线').locator('option:not([value=""])').allTextContents();
            throw new Error('CDU-200 当前版本没有跨线拆分多单入口，可用产线为 ' + (available.join('、') || '无'));
        }
        await split.check();
        await field(drawer, /^L1-CDU .*计划数量/).fill('1');
        await field(drawer, /^L2-CDU .*计划数量/).fill('1');
    } else {
        await choose(field(drawer, '生产线'), 'L1-CDU');
        await field(drawer, '计划数量').fill(mode === 'over' ? '99' : '2');
    }
    const order = mode === 'over' ? 'SO-2026-SMALL' : 'SO-2026-001';
    await field(drawer, 'ERP 销售单号（选填）').fill(order);
    await btn(drawer, '查询销售行').click();
    await choose(field(drawer, /^(匹配|请确认)销售行$/), order);
    return drawer;
}

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch08', 'pmc', '/mes/planning');
    const unique = Date.now().toString(36).toUpperCase();
    const single = 'WT-' + unique + '-SINGLE';
    await step('orders', '工单统计、状态和产线查询', async (page, frame) => {
        await tab(page, '工单下达').click();
        await page.getByRole('region', { name: '本页工单统计' }).locator('.ws-stat .mes-numeric').first().waitFor();
        await frame('kpi');
        await field(page, '搜索工单').fill('WO-WT');
        await field(page, '工单状态').selectOption('ACCEPTED');
        await choose(field(page, '产线'), 'L1-CDU');
        await btn(page, '查询').click();
    });
    for (const [mode, label] of [['single', '单线下达'], ['split', '跨线拆分多单'], ['over', '超销售余量提醒']]) {
        await step(mode, label, async (page, frame) => {
            const drawer = await releaseForm(page, fixtures, 'WT-' + unique + '-' + mode.toUpperCase(), mode);
            if (mode === 'over') {
                await drawer.getByText('超销售余量提醒').waitFor();
                return;
            }
            await frame('sales');
            await btn(drawer, '确认下达').click();
            await page.getByText(mode === 'split' ? '已下达 2 张生产工单' : '已下达 1 张生产工单').waitFor();
        });
    }
    await step('erp', '维护工单 ERP 关联', async (page, frame) => {
        await orderAction(page, 'ERP 关联');
        const modal = dialog(page, /ERP 关联/);
        await field(modal, 'ERP 项目号').fill('WT-ERP-' + unique);
        await frame('form');
        await btn(modal, '保存关联').click();
        await modal.waitFor({ state: 'hidden' });
    });
    let futureStart = false;
    const launch = order => async (page, frame) => {
        await orderAction(page, '投产 / 发号', order);
        const modal = dialog(page, /预生成与打印 SN 标签/);
        await field(modal, '生成台数').fill('1');
        await frame('launch');
        const [response] = await Promise.all([
            page.waitForResponse(r => r.url().endsWith('/units/batch-launch') && r.request().method() === 'POST'),
            btn(modal, '批量生成 SN').click(),
        ]);
        if (!response.ok()) {
            const message = await modal.getByRole('alert').filter({ hasText: '批量生成失败' }).innerText();
            futureStart = response.status() === 422 && Boolean((await response.json()).errors?.planned_start_at);
            throw new Error(order + ' ' + message);
        }
        await modal.getByText('本次已生成 1 台').waitFor();
    };
    await step('sn', '待投产工单批量发号与 SN 标签', launch(accepted));
    // Keep the planned start restriction visible and exercise the positive path independently.
    if (futureStart) await step('sn-single', '对本章新下达的单线工单批量发号', launch(single));
    await step('reduce', '工单减量并记录原因', async (page, frame) => {
        await orderAction(page, '减量');
        const modal = dialog(page, '工单减量');
        const quantity = field(modal, '调整后计划数量');
        const target = Number(await quantity.getAttribute('max'));
        if (target < 1) throw new Error('减量将取消工单，停止提交');
        await quantity.fill(String(target));
        await field(modal, '变更原因').fill('走查核对：客户需求减少一台');
        await frame('reason');
        await btn(modal, '确认减量').click();
        await page.getByText('已更新计划数量').waitFor();
    });
    await step('views', '甘特日、周、月视图和周期导航', async (page, frame) => {
        await gantt(page);
        for (const label of ['日视图', '周视图', '月视图', '上一周期', '下一周期', '今天']) {
            await clickAndWait(page, btn(page, label));
            await frame(label);
        }
    });
    await step('drag', '点击与拖动甘特工单条', async (page, frame) => {
        await gantt(page);
        const bar = bars(page).first();
        await bar.click();
        const edit = dialog(page, /调整排程/);
        await edit.waitFor();
        await frame('edit');
        await closeDialog(edit);
        const track = bar.locator('..');
        const { width, height } = await track.boundingBox();
        await bar.dragTo(track, { targetPosition: { x: width * 0.45, y: height * 0.7 } });
        await edit.waitFor();
        await frame('drop');
        await clickAndWait(page, btn(edit, '保存排程'));
        ctx.currentStep.notes.push({ conflict: await edit.getByText('时段冲突').isVisible() });
    });
    await step('resize', '调整时长并校验重叠时段', async (page, frame) => {
        await gantt(page);
        // Extend the first order across another order on the same production line.
        const line = timeline(page).locator('section').filter({ has: page.locator('button[draggable=true]') });
        await line.first().waitFor();
        let target = line.first();
        for (const candidate of await line.all()) {
            if (await btn(candidate, '调整时长').count() > 1) {
                target = candidate;
                break;
            }
        }
        const next = target.locator('button[draggable=true]').nth(1);
        const overlap = (await next.count()) && (await next.getAttribute('title')).match(/\d{4}-\d{2}-\d{2} \d\d:\d\d/)?.[0];
        await btn(target, '调整时长').first().click();
        const edit = dialog(page, /调整时长/);
        const end = field(edit, '结束时间');
        const stamp = overlap ? overlap.replace(' ', 'T') : await end.inputValue();
        await end.fill(new Date(Date.parse(stamp + 'Z') + 3600000).toISOString().slice(0, 16));
        await frame('edit');
        await clickAndWait(page, btn(edit, '保存排程'));
        ctx.currentStep.notes.push({ conflict: await edit.getByText('时段冲突').isVisible() });
        // Do not force an overlapping slot.
    }, { expectError: true });
    let singleInPool = false;
    const schedule = order => async (page, frame) => {
        await gantt(page);
        const pool = page.locator('div.mes-button-row').filter({ has: btn(page, '排入排程') });
        const item = pool.filter({ hasText: order });
        if (!await item.count()) {
            singleInPool = await pool.filter({ hasText: single }).count() > 0;
            ctx.currentStep.notes.push({ backlog: await pool.locator('strong').allTextContents() });
            throw new Error('待排产工单池没有 ' + order);
        }
        await btn(item, '排入排程').click();
        const edit = dialog(page, order + ' · 调整排程');
        await edit.waitFor();
        // The pool defaults to Monday 08:00 in the displayed week, which can overlap seeded orders.
        const start = field(edit, '开始时间');
        const date = new Date((await start.inputValue()).slice(0, 10) + 'T00:00:00Z');
        date.setUTCDate(date.getUTCDate() + 14);
        const day = date.toISOString().slice(0, 10);
        await start.fill(day + 'T09:00');
        await field(edit, '结束时间').fill(day + 'T11:00');
        await frame('edit');
        await clickAndWait(page, btn(edit, '保存排程'));
        await edit.waitFor({ state: 'hidden' });
    };
    await step('pool', '从工单池排入未排产工单', schedule(backlog));
    if (singleInPool) await step('pool-single', '从工单池排入本章新下达的单线工单', schedule(single));
    await step('history', '查看排程变更记录', async page => {
        await gantt(page);
        await btn(page, '变更记录').click();
        await dialog(page, '变更记录').waitFor();
    });
    await step('load', '按日、按周查看产线和工位负荷', async (page, frame) => {
        await tab(page, '产能负荷').click();
        for (const label of ['按日', '工位负荷', '按周', '产线负荷']) {
            await clickAndWait(page, btn(page, label));
            await frame(label);
        }
        await page.locator('table[aria-label="产线负荷"] td button').first().click();
        await dialog(page, /负荷明细/).waitFor();
    });
}
