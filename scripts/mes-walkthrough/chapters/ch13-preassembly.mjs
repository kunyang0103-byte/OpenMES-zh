import { waitIdle } from '../helpers.mjs';
import { station, submit } from './ch12-orders-traveler.mjs';
import { available, btn, card, chapterSteps, choose, click, dialog, field, fill, firstOption, row, seen, tab } from './ch11-inventory.mjs';

async function completeBranch(p, d, fixtures, sn, shot) {
    await click(p, '首站发号/建台');
    await station(p, fixtures, 'preasm');
    await field(d, '最终 SN').fill(sn);
    await submit(p);
    await click(p, '贴码回扫确认');
    await station(p, fixtures, 'preasm');
    await field(d, '实物标签条码').fill(sn);
    await submit(p);
    const dag = p.locator('[aria-label="工序流转图"]');
    for (const name of ['阀组准备', '预装与交接']) {
        await click(dag, new RegExp(name));
        await tab(p, '工艺与执行');
        const start = btn(p, /^(开工|认领工位|恢复 \/ 接续作业)$/);
        await start.click();
        await station(p, fixtures, 'preasm');
        await field(d, '扫描本台 SN / PSN').fill(sn);
        await shot(name === '阀组准备' ? 'prepare' : 'start');
        await submit(p);
        await click(p, '完工确认');
        await station(p, fixtures, 'preasm');
        for (const box of await d.getByRole('checkbox').all()) await box.check();
        if (name === '预装与交接') await shot('check');
        await submit(p);
        await seen(btn(dag, new RegExp(name)).filter({ hasText: /已完成|已完工/ }));
    }
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch13-preassembly');
    const data = fixtures.preassembly;
    const sn = 'WT-MOD-' + Date.now();
    let created;
    const visit = (id, title, name, action, role = 'admin') => step(id, title, role, async (p, shot, go) => {
        await go('preassembly');
        await tab(p, name);
        await action(p, dialog(p), shot);
    });
    const batch = (id, title, action, role) => visit(id, title, '预装批次 PA-B-*', action, role);
    await batch('01-create', '新建通用预装批次并指定交接库位', async (p, d, shot) => {
        await click(p, '新建通用预装批次');
        await choose(field(d, '预装件、版本及支线'), 'CDU-MOD');
        await choose(field(d, '交接库位'), 'PA-A01');
        await fill(d, { 批次数量: 1 });
        await shot('draft');
        const [response] = await Promise.all([
            p.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/preassembly/batches')),
            click(d, '新建通用预装批次'),
        ]);
        await d.waitFor({ state: 'hidden' });
        created = (await response.json()).data;
        await seen(card(p, created.code));
    });
    await batch('02-allocate', '展开已放行批次件号并按主工单查找预装需求', async (p, d, shot) => {
        await field(p, '批次状态').selectOption('released');
        await waitIdle(p);
        const target = card(p, data.batchCode);
        await click(target, '预装单件与标签');
        await shot('parts');
        await click(target, '分配/预留给主工单');
        await field(d, '主工单号').fill('WO-WT-ACTIVE-01');
        await click(d, '查找主工单');
        await field(d, '主工单').selectOption(String(fixtures.orders.active.id));
        await waitIdle(p);
        const demand = field(d, '主工单工序及预装需求');
        if (await demand.locator('option:not(:disabled)').count()) await firstOption(demand);
        await fill(d, { 调配数量: 1, 作业原因: '核对主工单预装需求' });
    });
    // The reference batch is already released. Supply the new one-unit
    // branch from the warehouse and complete both operations before receipt.
    if (created) {
        for (const [role, issue] of [['warehouse', true], ['operator1', false]]) {
            await step(issue ? '03-issue' : '03-sign', issue ? '支线螺栓发料' : '支线螺栓签收', role, async (p, shot, go) => {
                await go('warehouse/issues?work_order_id=' + created.work_order_id);
                await p.locator('.mes-voucher-queue button').filter({ hasText: created.code }).click();
                const bolt = row(p.locator('.mes-voucher-detail'), 'MAT-BOLT');
                await seen(bolt);
                const button = btn(bolt, issue ? '仓库扫码发料' : '产线扫码核量签收');
                if (!issue && !await available(button)) {
                    await seen(p.locator('.mes-voucher-detail').getByText(/已签收|免产线签收|自动签收/));
                    return;
                }
                await button.click();
                const d = dialog(p);
                await click(d, /LOT-BOLT-01/);
                await field(d, issue ? '本次发料数量' : '实点签收数量').fill('2');
                await shot('lot');
                await click(d, issue ? '确认仓库发料' : '确认产线签收');
                await d.waitFor({ state: 'hidden' });
            });
        }
        await batch('03-branch', '在支线工单建台、贴码并完成阀组预装', async (p, d, shot) => {
            await card(p, created.code).getByRole('link', { name: '支线工单' }).click();
            await completeBranch(p, d, fixtures, sn, shot);
        }, 'operator1');
    }
    await batch('04-receive', '完工件接收入台账并核对待放行状态', async (p, d, shot) => {
        await field(p, '批次状态').selectOption('open');
        if (!created) throw new Error('没有可接收的本次新建批次');
        const target = card(p, created.code);
        await click(target, '完工接收入台账');
        await field(d, '完工 SN / PSN').fill(sn);
        await shot('receive');
        await click(d, '完工接收入台账');
        await d.waitFor({ state: 'hidden' });
        await field(p, '批次状态').selectOption('inspection');
        await seen(target.getByText('待质量放行', { exact: true }));
        await seen(target.getByText(/已接收 1 \/ 1 件/));
    }, 'operator1');
    await batch('04-inspect', '核对拒收选项并由独立质量人员放行', async (p, d, shot) => {
        await field(p, '批次状态').selectOption('inspection');
        if (!created) throw new Error('没有可检验的本次新建批次');
        const target = card(p, created.code);
        await click(target, '独立质量放行检验');
        await field(d, '检验结论').selectOption('no');
        await shot('reject');
        await field(d, '检验结论').selectOption('yes');
        await fill(d, { 检验记录: '现场抽检外观及预装尺寸合格' });
        await shot('accept');
        await click(d, '独立质量放行检验');
        await d.waitFor({ state: 'hidden' });
        await field(p, '批次状态').selectOption('released');
        await seen(target.getByText('已放行', { exact: true }));
    }, 'quality');
    await visit('05-detach', '按件号追查已安装预装件的拆除记录', '预装单件 PA-U-*', async (p, d, shot) => {
        await field(p, '搜索 PA-U / SN / PSN').fill(data.boundPartCode);
        const part = card(p, data.boundPartCode);
        await seen(part);
        await shot('bound');
        await click(part, '解绑/拆除（审计留痕）');
        const binding = field(d, '实际安装记录');
        await waitIdle(p);
        if (await binding.locator('option:not(:disabled)').count()) await firstOption(binding);
        await choose(field(d, '拆除工位'), fixtures.workstations.asm.code);
        await fill(d, { 作业原因: '核对实装追溯记录' });
        await field(d, '主机 SN / PSN').fill(fixtures.units.heldRework.sn);
    });
    await visit('06-release', '释放一件工单预留到通用库存', '工单预留分配', async (p, d, shot) => {
        const release = btn(p, '归还预留至通用库存').first();
        await seen(release);
        await shot('reservations');
        await release.click();
        await fill(d, { 调配数量: 1, 作业原因: '核对剩余需求，归还未用预留' });
        await shot('return');
        await click(d, '归还预留至通用库存');
        await d.waitFor({ state: 'hidden' });
        await seen(p.getByText(/归还预留至通用库存已完成/));
    });
}
