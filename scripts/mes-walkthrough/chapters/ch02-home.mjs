import { chapter, inspectPageHealth, waitIdle } from '../helpers.mjs';

export async function run(ctx, fixtures) {
    const step = chapter(ctx, 'ch02', 'admin', '/mes');
    for (const role of ['admin', 'supervisor1']) {
        await step(role + '-overview', '生产总览、近期工单与紧急通知', async page => {
            await page.locator('.mes-kpi .mes-numeric').first().waitFor();
            await page.getByText('近期在制工单', { exact: true }).waitFor();
            await page.getByText('紧急通知', { exact: true }).waitFor();
            ctx.currentStep.notes.push({
                kpis: await page.locator('.mes-kpi').allInnerTexts(),
                workflows: await page.locator('main nav a').allInnerTexts(),
                recent: await page.locator('main li:has([role=progressbar])').allInnerTexts(),
                notices: await page.locator('main li:has(a[aria-label^=查看])').allInnerTexts(),
            });
        }, { role });
        for (const [key, label, selector] of [
            ['workflow', '端到端业务流程', 'main nav[aria-label="端到端业务流程"] a'],
            ['order', '近期在制工单', 'main a[href^="/mes/orders/"]'],
            ['alert', '紧急通知', 'main a[aria-label^="查看"]'],
        ]) {
            await step(role + '-' + key, label + '的可访问入口', async (page, frame) => {
                await page.locator('.mes-kpi .mes-numeric').first().waitFor();
                const links = page.locator(selector);
                const count = await links.count();
                ctx.currentStep.notes.push({ links: count });
                for (let index = 0; index < count; index++) {
                    const link = links.nth(index);
                    const href = await link.getAttribute('href');
                    await link.click();
                    await page.waitForURL(new URL(href, fixtures.baseUrl).href);
                    await waitIdle(page, 100);
                    await inspectPageHealth(page, href);
                    if (index === 0) await frame('destination');
                    await page.goBack();
                    await page.locator('.mes-kpi .mes-numeric').first().waitFor();
                }
            }, { role });
        }
    }
}
