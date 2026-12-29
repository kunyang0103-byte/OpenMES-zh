import { createGuestPage, getRolePage, waitIdle } from '../helpers.mjs';
import { available, btn, chapterSteps, choose, click, close, dialog, field, firstOption, row, scan, seen, tab } from './ch11-inventory.mjs';

const badge = (fixtures, index) => fixtures.users['operator' + index].badge;

export function numericReading(spec) {
    const number = /-?\d+(?:\.\d+)?/g;
    const nominal = spec.match(/名义\s*(-?\d+(?:\.\d+)?)/);
    if (nominal) return nominal[1];
    const [low, high] = (spec.match(number) ?? []).map(Number);
    if (high != null && /–|且|～|~|至/.test(spec)) return String(Number(((low + high) / 2).toFixed(4)));
    return String((low ?? 1) + (/^>/.test(spec) ? 1 : /^</.test(spec) ? -1 : 0));
}

// InspectionInput is shared by the station and the tablet. Use the displayed
// limits so decimal measurements follow the actual published revision.
export async function recordInputs(root) {
    for (const group of await root.locator('[role="group"]:has(button[aria-pressed]:enabled):visible').all()) {
        const ok = btn(group, /^(OK|合格|正常|通过)$/).first();
        if (await ok.isVisible()) await ok.click();
        else await group.locator('button[aria-pressed]:enabled').first().click();
    }
    for (const input of await root.locator('input[type=text][aria-label]:enabled:visible:not([aria-label$="备注"])').all()) {
        const spec = await input.evaluate(el => el.closest('.st-inspection-row, article, tr, fieldset')?.querySelector('.st-spec, .ipqc-item > strong')?.textContent ?? el.parentElement.innerText);
        await input.fill(await input.getAttribute('inputmode') === 'decimal' ? numericReading(spec) : '外观正常');
    }
}

async function swipe(page, code) {
    const [response] = await Promise.all([
        page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/station-terminal/badge')),
        scan(page.locator('#st-scan:not([readonly])'), code),
    ]);
    if (!response.ok()) {
        throw new Error('工位刷卡请求失败，HTTP ' + response.status() + '。请核对填充与服务进程使用同一 APP_KEY、APP_ENV=local 及工位产线授权。');
    }
    await waitIdle(page, 150);
    return response.json();
}

async function clockIn(page, fixtures, index) {
    const result = await swipe(page, index === 'quality' ? fixtures.users.quality.badge : badge(fixtures, index));
    const expected = index === 'quality' ? '过程质量员' : index === 1 ? '装配一岗' : '装配二岗';
    if (result.status !== 'entered' || result.worker?.name !== expected) throw new Error('未切换至' + expected);
    await seen(page.locator('.st-operator').getByText(expected, { exact: true }));
}

async function handover(page, fixtures, worker) {
    await terminalAction(page, '换人交接');
    await seen(field(page, '扫描接班员工牌'));
    await clockIn(page, fixtures, worker);
}

async function enter(page, go, fixtures, station, shot, worker) {
    await go('settings');
    await tab(page, '工位终端');
    await click(row(page, station), '绑定当前浏览器为此工位');
    await field(dialog(page), /^终端名称/).fill('走查-' + station);
    await shot('bind');
    await click(dialog(page), '绑定并进入终端');
    await page.waitForURL('**/mes/terminal');
    await seen(field(page, '扫描员工牌上岗').or(btn(page, '退出个人登录')));
    if (await btn(page, '退出个人登录').isVisible()) await click(page, '退出个人登录');
    await seen(field(page, '扫描员工牌上岗'));
    await seen(page.getByText('未上岗', { exact: true }));
    await shot('locked');
    await clockIn(page, fixtures, worker);
    await seen(page.locator('#st-scan:not([readonly])'));
}

async function startUnit(page, sn) {
    await swipe(page, sn);
    if (await page.getByRole('dialog', { name: '选择本次工序' }).isVisible()) {
        await btn(dialog(page), /第 .* 轮/).first().click();
        await waitIdle(page);
    }
    await seen(page.locator('.st-unit').getByText(sn, { exact: true }));
    if (await page.getByText(/回扫整机 SN 开工|请回扫本台实物 SN 核对或接手作业|回扫整机 SN 开工后办理包装/).first().isVisible()) await swipe(page, sn);
    if (await btn(page, '登记开工').isVisible()) {
        await click(page, '登记开工');
        await waitIdle(page);
    }
}

async function mobilePhoto(ctx, fixtures, page, shot) {
    const photos = btn(page, /^放大照片/);
    const before = await photos.count();
    const row = page.locator('.st-inspection-row').filter({ hasText: '安装标记与现场照片' });
    await click(row, '手机扫码传图');
    const link = dialog(page).getByRole('link', { name: '打开拍照页' });
    const url = new URL(await link.getAttribute('href'), fixtures.baseUrl);
    if (url.origin !== new URL(fixtures.baseUrl).origin || url.pathname !== '/mes/mobile-upload'
        || !new URLSearchParams(url.hash.slice(1)).get('token')) throw new Error('拍照链接缺失或来源不匹配');
    await shot('qr');
    const mobile = await createGuestPage(ctx, { viewport: { width: 390, height: 844 } });
    try {
        await mobile.goto(url.href, { waitUntil: 'domcontentloaded' });
        await mobile.locator('input[type=file]').setInputFiles(fixtures.sampleFiles.photoPng);
        await seen(mobile.getByAltText('待上传照片'));
        await shot('mobile-preview', mobile);
        await click(mobile, '上传照片');
        await seen(mobile.getByText('照片已上传', { exact: true }));
        await shot('mobile-uploaded', mobile);
        await seen(dialog(page).getByText('照片已收到'), 18000);
        await shot('receipt');
        await close(page);
        await seen(photos.nth(before).locator('img'), 10000);
        await photos.nth(before).click();
        await seen(dialog(page).locator('img'));
        await shot('evidence');
        await close(page);
    } finally {
        ctx.page = page;
        await mobile.context().close();
    }
}

export async function signMutual(page, fixtures, shot) {
    await click(page, '互检签认');
    const d = dialog(page);
    await field(d, '扫描互检员工牌').fill(badge(fixtures, 2));
    await click(d, '核验工牌');
    await seen(btn(d, '核验并签认'));
    await seen(d.getByText(/互检人 · 装配二岗/));
    await shot('identified');
    await verifySignature(d, fixtures.users.operator2, fixtures);
}

async function verifySignature(d, user, fixtures) {
    const credential = d.locator('input[type=password]');
    const pin = await credential.getAttribute('inputmode') === 'numeric';
    await credential.fill(pin ? String(user.pin) : fixtures.password);
    await click(d, '核验并签认');
    await d.waitFor({ state: 'hidden' });
}

async function terminalAction(page, name) {
    await click(page, '更多');
    await page.getByRole('menu', { name: '更多工位操作' })
        .getByRole('menuitem', { name, exact: typeof name === 'string' }).click();
}

const materialRow = (page, code) => page.locator('[aria-label="物料绑定"] > ul.st-materials > li')
    .filter({ has: page.getByText(code, { exact: true }) });

async function expand(summary) {
    if (!await summary.evaluate(el => el.parentElement.open)) await summary.click();
}

async function leave(p, fixtures, worker) {
    await terminalAction(p, '离岗');
    await seen(field(p, '扫描当前员工牌离岗'));
    const result = await swipe(p, badge(fixtures, worker));
    if (result.status !== 'left' || result.worker) throw new Error('离岗后仍有员工会话');
    await seen(field(p, '扫描员工牌上岗'));
}

// The seed may already have bound the module. Only present a new code when
// the fixed station actually requests one.
export async function bindTravelerModule(ctx, fixtures, step) {
    let page;
    await step('10-preassembly', '在装配终端核对流转卡所需预装件', () => getRolePage(ctx, 'admin', { fresh: true }), async (p, shot, go) => {
        page = p;
        await enter(p, go, fixtures, 'WS-ASM', shot, 1);
        try {
            await startUnit(p, fixtures.units.travelerRun.sn);
            const verify = btn(p, '核对预装件');
            await seen(verify.or(btn(p, '保存检验记录')));
            if (await verify.isVisible()) {
                const form = verify.locator('xpath=ancestor::form[1]');
                await form.locator('input').fill(fixtures.preassembly.partCode);
                await shot('scan');
                await verify.click();
            }
            await seen(btn(p, '保存检验记录'));
            await shot('verified');
        } finally {
            if (await p.locator('.st-operator[data-on="true"]').isVisible()) await leave(p, fixtures, 1);
        }
    });
    await page?.context().close();
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch15-terminal-mobile');
    const terminalSn = fixtures.units.terminalRun.sn;
    let station;
    const current = async () => {
        if (!station || station.isClosed()) throw new Error('装配工位终端会话不可用');
        return station;
    };
    const atStation = (id, title, action, negative) => step(id, title, current, async (p, shot) => {
        while (await dialog(p).isVisible()) await close(p);
        await action(p, shot);
    }, negative);
    const fresh = () => getRolePage(ctx, 'admin', { fresh: true });
    await step('01-gate', '绑定 WS-ASM、核对锁屏并刷第一人工牌', fresh, async (p, shot, go) => {
        station = p;
        await enter(p, go, fixtures, 'WS-ASM', shot, 1);
    });
    await atStation('02-sign-desk', '查看线边物料签收专台并核对签收模式', async (p, shot) => {
        await click(p, /^物料签收/);
        const desk = p.getByRole('dialog', { name: '产线物料签收' });
        await seen(desk.getByText(/签收人 · 装配一岗/));
        await click(desk, '刷新队列');
        await shot('quick');
        await click(desk, '实收有差异 / 核量签收');
        await seen(desk.getByText('当前处于「核量签收」模式'));
        await shot('verify');
        await click(desk, '完成并退出签收');
        await desk.waitFor({ state: 'hidden' });
    });
    await atStation('03-exception', '登记工位异常并解除停工', async (p, shot) => {
        await click(p, /^异常/);
        await dialog(p).locator('[name=category]').selectOption('equipment_fault');
        await dialog(p).locator('[name=description]').fill('走查工装复位');
        await click(dialog(p), '提交异常并登记');
        await seen(btn(p, '恢复作业 / 解除异常'));
        await shot('open');
        await click(p, '恢复作业 / 解除异常');
        await dialog(p).locator('[name=resolution_note]').fill('工装复位检查正常');
        await click(dialog(p), '确认解除异常');
        await seen(btn(p, '异常 / 停工'));
    });
    await atStation('04-unit', '扫描整机并查看工程图纸、标签队列', async (p, shot) => {
        await startUnit(p, terminalSn);
        await seen(p.locator('.st-job').filter({ hasText: terminalSn }));
        await shot('job');
        await terminalAction(p, '工程图纸 / 3D');
        await seen(p.getByRole('dialog', { name: '工单工程图纸与 3D 模型' }));
        await shot('drawings');
        await close(p);
        await terminalAction(p, /^待打标签/);
        await seen(p.getByRole('dialog', { name: '待打标签' }));
    });
    await atStation('05-sop', '展开作业指导并放大参考图', async (p, shot) => {
        const sop = p.locator('aside[aria-label="作业指导"]');
        await seen(sop);
        if (await btn(sop, '展开作业指导').isVisible()) await click(sop, '展开作业指导');
        await shot('dock');
        await click(sop, /点击放大/);
        const lightbox = p.getByRole('dialog', { name: '作业指导大图' });
        await seen(lightbox.locator('img'));
        await click(lightbox, '放大');
        await seen(lightbox.locator('output').filter({ hasText: '125%' }));
        await shot('lightbox');
        await click(lightbox, '重置为 100%');
        await seen(lightbox.locator('output').filter({ hasText: '100%' }));
        await click(lightbox, '关闭大图');
    });
    await atStation('06-escape', '核心件无码应急的两种补录方式', async (p, shot) => {
        const pump = materialRow(p, fixtures.materials.pump.code);
        await expand(pump.locator('details.st-row-help > summary'));
        await click(pump, '无码应急');
        await seen(btn(dialog(p), '确认补录并绑定'));
        await shot('existing');
        await click(dialog(p), '生成并打印补录 SN 标签');
        await seen(btn(dialog(p), '确认生成并预览标签'));
    });
    await atStation('07-shortage', '质量员二次核验、放行欠料并在备料到位后撤销', async (p, shot) => {
        const tube = materialRow(p, fixtures.materials.tube.code);
        const help = tube.locator('details.st-row-help > summary');
        await expand(help);
        for (const cancel of [false, true]) {
            await click(tube, cancel ? '撤销放行' : '主管授权欠料放行');
            const d = dialog(p);
            await d.locator('[name=reason]').fill(cancel ? '线边实物已到位，恢复逐台扫码' : '线边软管在途，待核对批号');
            await d.locator('[name=badge_code]').fill(fixtures.users.quality.badge);
            await d.locator('[name=quality_method]').selectOption('pin');
            await d.locator('[name=quality_credential]').fill(String(fixtures.users.quality.pin));
            await shot(cancel ? 'cancel' : 'authorize');
            await click(d, cancel ? '确认撤销放行' : '确认授权放行');
            await d.waitFor({ state: 'hidden' });
            if (cancel) await expand(help);
            await seen(btn(tube, cancel ? '主管授权欠料放行' : '扫码补齐'));
            if (!cancel) await shot('released');
        }
    });
    await atStation('08-wrong', '错误物料条码拦截', async p => {
        await swipe(p, 'WRONG-WT-MATERIAL');
        await seen(p.locator('[role=alert][aria-atomic=true],dialog[open]'));
    }, true);
    const [first] = fixtures.materials.pump.serials;
    const pump = typeof first === 'string' ? first : first.serial_no ?? first.serial;
    await atStation('09-pump', '绑定已登记核心件 SN', async p => {
        await swipe(p, pump);
        await seen(p.locator('[aria-label="物料绑定"]').getByText(pump, { exact: false }));
    });
    await atStation('10-duplicate', '重复扫码拦截', async p => {
        await swipe(p, pump);
        await seen(p.locator('[role=alert][aria-atomic=true],dialog[open]'));
    }, true);
    await atStation('11-lot', '绑定管材批次并核对已装组件', async p => {
        await swipe(p, fixtures.materials.tube.lot);
        await expand(p.locator('details.st-fold > summary').filter({ hasText: /^本台已装物料/ }));
        await seen(materialRow(p, fixtures.materials.tube.code).getByText(fixtures.materials.tube.lot, { exact: false }));
    });
    await atStation('12-inspection', '填写工位检验表并保存', async (p, shot) => {
        const sheet = p.locator('[aria-label="工序检验"]');
        await seen(btn(sheet, '保存检验记录'));
        await recordInputs(sheet);
        await shot('readings');
        await click(sheet, '保存检验记录');
        await seen(sheet.getByText(/4\s*\/\s*4 已记录/));
    });
    await atStation('13-mobile', '手机访客上传检验照片并回传至终端', (p, shot) => mobilePhoto(ctx, fixtures, p, shot));
    await atStation('13-ipqc', '质检员工牌核验并现场复核扭矩', async (p, shot) => {
        await click(p, '质检员现场复核（IPQC）');
        const d = dialog(p);
        await click(d, '刷工牌');
        await field(d, '扫描签核人工牌').fill(fixtures.users.quality.badge);
        await click(d, '识别签核人');
        await seen(d.getByText(/签核人 · 过程质量员/));
        await click(d, '按自检合格值填充');
        await seen(d.getByText('合格', { exact: true }));
        await shot('review');
        await verifySignature(d, fixtures.users.quality, fixtures);
        await seen(p.locator('[aria-label="工序检验"]').getByText(/复核值.*20/));
    });
    await atStation('14-mutual', '本人自检和第二人工牌互检', async (p, shot) => {
        await click(p, '自检签认');
        await seen(p.getByText(/自检已签/));
        await shot('self');
        await signMutual(p, fixtures, shot);
        // The next action can immediately hide the completed sheet.
        await seen(p.getByText(/互检已签/).or(btn(p, /^查看整机装配过程检验/)));
        const review = btn(p, /^查看整机装配过程检验/);
        if (await review.isVisible() && await review.getAttribute('aria-pressed') === 'false') await review.click();
        await seen(p.getByText(/互检已签/));
    });
    await atStation('15-bad-part', '快速报坏件并核对在制和开箱两种模式', async (p, shot) => {
        await click(p, '快速报坏件');
        const d = dialog(p);
        await d.locator('[name=reason]').fill('走查外观损伤');
        if (await available(d.locator('[name=defect_code_id]'))) await firstOption(d.locator('[name=defect_code_id]'));
        await shot('installed');
        await click(d, '开箱坏件（无整机）');
        // Keep this signed valve available for the actual quarantine in chapter 16.
        await choose(d.locator('[name=material_id]'), fixtures.materials.valve.code);
        await choose(d.locator('[name=material_lot_id]'), fixtures.materials.valve.lot);
        await seen(d.locator('button[type=submit]:enabled'));
    });
    await atStation('16-ng', '操作员保存 NG 检验，质量员刷卡复判并冻结登记异常', async (p, shot) => {
        const sheet = p.locator('[aria-label="工序检验"]');
        const review = btn(p, /^查看整机装配过程检验/);
        if (await review.isVisible() && await review.getAttribute('aria-pressed') === 'false') await review.click();
        await click(sheet.getByRole('group', { name: '水泵方向正确' }), '不合格');
        await click(sheet, '保存检验记录');
        await seen(p.locator('.st-finish').getByText(/已记录 NG 检验结果，请通知质量员/));
        if (await btn(p, '提交 NG 冻结并登记异常').isVisible()) throw new Error('操作员不应有 NG 冻结权限');
        await shot('saved');
        await handover(p, fixtures, 'quality');
        await startUnit(p, terminalSn);
        await seen(btn(p, '提交 NG 冻结并登记异常'));
        await click(p, '提交 NG 冻结并登记异常');
        const d = dialog(p);
        await d.locator('[name=reason]').fill('走查复测值异常');
        if (await available(d.locator('[name=defect_code_id]'))) await firstOption(d.locator('[name=defect_code_id]'));
        await shot('reason');
        await click(d, '确认冻结并登记异常');
        await d.waitFor({ state: 'hidden' });
        await seen(p.getByText(/已冻结|本台设备已冻结/));
    });
    await atStation('16-rework', '回扫待返工整机，签收返工单并查看复测要求', async (p, shot) => {
        await handover(p, fixtures, 1);
        await startUnit(p, fixtures.units.heldRework.sn);
        const panel = p.locator('[aria-label="本站返工"]');
        await seen(panel);
        await shot('open');
        const claim = btn(panel, /签收本台返工单|接手返工单/);
        if (await claim.isVisible()) await claim.click();
        await field(panel, '返工修复记录').fill('核对阀组安装方向，待现场复测');
        await seen(btn(panel, '完成返工修复并提交复测'));
    });
    await atStation('17-handover', '换人交接并刷接班员工牌离岗', async (p, shot) => {
        await handover(p, fixtures, 2);
        await shot('successor');
        await leave(p, fixtures, 2);
    });
    await station?.context().close();

    // When the traveler has already put away PACK-001, use the first newly
    // released unit in chapter 16. Keep the unsealed negative control for shipping.
    if (ctx.steps?.some(s => s.id === 'ch12-19-packing' && s.status === 'passed')) {
        waitingForRelease.add(ctx);
    } else await runPacking(ctx, fixtures, fixtures.units.packReady.sn);
}

const waitingForRelease = new WeakSet();

export async function packAfterRelease(ctx, fixtures) {
    if (!waitingForRelease.delete(ctx)) return;
    await runPacking(ctx, fixtures, fixtures.units.fqcPending1.sn);
}

async function runPacking(ctx, fixtures, unit) {
    const step = chapterSteps(ctx, fixtures, 'ch15-terminal-mobile');
    let packPage;
    await step('18-pack', '绑定 WS-PACK 并回扫装箱、封箱、扫码入库', () => getRolePage(ctx, 'admin', { fresh: true }), async (p, shot, go) => {
        packPage = p;
        await enter(p, go, fixtures, 'WS-PACK', shot, 1);
        await startUnit(p, unit);
        await shot('status');
        const panel = p.locator('[aria-label="包装入库"]');
        await click(panel, '开新箱');
        await p.waitForFunction(() => Boolean(document.querySelector('[aria-label="包装入库"] select')?.value));
        await seen(field(p, '回扫整机 SN 装箱 / 装托'));
        await shot('carton');
        await swipe(p, unit);
        await seen(panel.getByText('待封装', { exact: true }));
        await shot('loaded');
        await click(panel, '封箱并排入标签');
        await seen(panel.getByText('已封装', { exact: true }));
        await shot('sealed');
        if (await field(p, '回扫整机 SN').isVisible()) await swipe(p, unit);
        await seen(field(p, '扫描成品库位码'));
        await seen(panel.getByText(/成品库位 · .*FG-A01/));
        await shot('bin');
        await swipe(p, fixtures.bins.fgMain);
        await seen(p.getByText(/已登记成品入库|已入库 · FG-A01/));
        await shot('put-away');
        await leave(p, fixtures, 1);
    });
    await packPage?.context().close();
}
