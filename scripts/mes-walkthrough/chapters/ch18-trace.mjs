import { card, chapterSteps, click, close, dialog, field, scan, seen, tab, btn } from './ch11-inventory.mjs';

// These links open a separate tab or an attachment. Observe the browser context
// so both delivery modes are checked, including the initial navigation response.
async function verifyDownload(page, link, pdf = false) {
    const context = page.context();
    const href = await link.evaluate(a => a.href);
    const previous = new Set(context.pages());
    try {
        const [response] = await Promise.all([
            context.waitForEvent('response', { predicate: r => r.url() === href, timeout: 15000 }),
            link.click(),
        ]);
        const type = response.headers()['content-type'] ?? '';
        if (!response.ok() || (pdf ? !/^application\/pdf\b/i.test(type) : /^text\/html/i.test(type))) {
            throw new Error('下载响应不正确，HTTP ' + response.status() + '，文件类型 ' + type);
        }
    } finally {
        for (const popup of context.pages()) {
            if (!previous.has(popup) && await popup.opener() === page) await popup.close();
        }
    }
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch18-trace');
    const sn = 'CDU200-SHIPPED-REF';
    let installedPump;
    for (const [id, type, name, code] of [
        ['01', 'serial', '整机序列号', sn],
        ['02', 'component_sn', '关键件 SN', fixtures.materials.pump.serials[0]],
        ['03', 'lot', '物料批次', 'LOT-TUBE-01'],
        ['04', 'work_order', '生产工单', 'WO-WT-ACTIVE-01'],
        ['05', 'pallet', '托盘', 'PAL-WT-REF'],
        ['06', 'preassembly', '预装件', fixtures.preassembly.boundPartCode],
    ]) {
        await step(id + '-' + type, '内部追溯 · ' + name, 'admin', async (p, shot, go) => {
            await go('trace?view=internal');
            await field(p, '标识类型').selectOption(type);
            const target = type === 'component_sn' && installedPump ? installedPump : code;
            await scan(field(p, '追溯标识'), target);
            await seen(p.getByRole('heading', { name: target, exact: true }));
            if (type === 'serial') {
                // A standalone trace run can precede the new terminal bindings.
                await shot('unit');
                await tab(p, '平铺明细表');
                const tree = card(p, '实际用料与预装追溯');
                installedPump = (await tree.innerText()).match(/PUMP-SN-[A-Z0-9-]+/)?.[0];
            }
        });
    }
    const dossier = (key, title, action) => step(key, title, 'afterSales', async (p, shot, go) => {
        await go('trace?view=after-sales');
        await scan(field(p, '出厂 SN'), sn);
        await seen(card(p, sn));
        await action(p, shot);
    });

    await dossier('07-tree', '售后出厂档案与嵌套用料去向', async (p, shot) => {
        await tab(p, '核心件与半成品树');
        const tree = card(p, '实际用料与预装追溯');
        const table = tree.getByRole('table', { name: '核心件与半成品树' });
        await seen(table);
        const branch = table.locator('button[aria-expanded=false]').first();
        while (await branch.isVisible()) await branch.click();
        await shot('expanded');
        await tab(p, '平铺明细表');
        await seen(tree.getByRole('table', { name: '用料清单' }));
    });
    await dossier('08-photos', '展开过程检验并查看和缩放原图', async (p, shot) => {
        const gallery = card(p, '过程检验与原图画廊');
        const group = btn(gallery, /[1-9]\d* 张原图/).first();
        await seen(group);
        if (await group.getAttribute('aria-expanded') === 'false') await group.click();
        await shot('inspection');
        await btn(gallery, /^查看原图/).first().click();
        await click(dialog(p), '放大原图');
        await shot('zoom');
        await click(dialog(p), '适合窗口');
        await close(p);
    });
    await dossier('09-reports', '测试报告原件与返工坏件履历', async (p, shot) => {
        const history = card(p, '返工与坏件记录');
        await history.scrollIntoViewIfNeeded();
        await shot('history');
        const report = card(p, '测试报告与原件');
        await verifyDownload(p, report.getByRole('link', { name: '下载原件' }).first());
    });
    await dossier('10-packing-list', '核验出厂装箱单 PDF 响应与文件类型', async p => {
        await verifyDownload(p, p.getByRole('link', { name: '下载出厂装箱单 PDF' }), true);
    });
}
