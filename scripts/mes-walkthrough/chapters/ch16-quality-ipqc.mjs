import { createGuestPage, getRolePage, login, visit, waitIdle } from '../helpers.mjs';
import { available, btn, card, chapterSteps, choose, click, dialog, field, fill, firstOption, row, scan, seen, tab } from './ch11-inventory.mjs';
import { numericReading, packAfterRelease, recordInputs } from './ch15-terminal-mobile.mjs';

// The tables show lot/case numbers but hide IDs. Observe the list the UI itself
// loaded and map the fixture ID back to the visible record before making changes.
async function targetRecord(page, go, resource, id) {
    const [response] = await Promise.all([
        page.waitForResponse(r => new URL(r.url()).pathname.endsWith('/quality/' + resource) && r.request().method() === 'GET'),
        go('quality?tab=' + resource),
    ]);
    const { data } = await response.json();
    const record = data?.find(item => String(item.id) === String(id));
    if (!record) throw new Error('列表中未找到指定记录 ' + resource + ' #' + id);
    return record;
}

async function sign(p, pin) {
    const d = dialog(p);
    await click(d, 'PIN');
    await field(d, '个人PIN').fill(String(pin));
    await click(d, '确认签署');
}

async function inspectIncoming(p, shot, go, fixtures) {
    const item = await targetRecord(p, go, 'iqc', fixtures.iqc.pendingInspectionId);
    await click(row(p, item.lot_number), '打开检验');
    const d = dialog(p);
    const criteria = d.locator('[aria-label="检验项目"] form');
    await seen(criteria);
    for (const form of await criteria.all()) {
        const input = form.locator('input[type=number]');
        if (await input.isVisible()) await input.fill(numericReading(await form.locator('p').innerText()));
        else await form.locator('select').selectOption('true');
        if (await btn(form, '保存检验值').isEnabled()) {
            await click(form, '保存检验值');
            await waitIdle(p, 80);
        }
        await seen(form.getByText('OK 合格'));
    }
    await shot('criteria');
    await fill(d, { 不良数: 0, 抽样备注: '按应抽数量核验' });
    await field(d, '抽样照片').setInputFiles(fixtures.sampleFiles.photoPng);
    await click(d, '保存抽样记录');
    await seen(d.getByText(/^已抽/));
    await shot('sampling');
    await fill(d, { 检验备注: '检验项目和抽样合格' });
    await click(d, '完成检验');
    await field(d, '检验处置').selectOption('accept');
    await fill(d, { 处置说明: '检验符合方案，接收' });
    await click(d, '提交处置');
    await seen(d.locator('span').filter({ hasText: /^接收$/ }));
    await shot('accepted');
    await d.locator('summary').filter({ hasText: '收货分批、让步与供应商退货' }).click();
    await field(d, '按实物批次分拣').check();
    await click(d, '添加分批');
    await field(d, '提请让步接收会签').check();
}

async function plans(p, shot) {
    await click(p, /^来料检验方案/);
    const d = dialog(p);
    await click(d, '新建方案');
    const name = '走查来料检验-' + Date.now().toString().slice(-6);
    await fill(d, { 方案名称: name, 方案说明: '来料外观复核' });
    await click(d, '添加项目');
    await field(d, '检验项目').fill('外观完整无破损');
    await field(d, '必检').check();
    await click(d, '保存草稿');
    await click(d.locator('li').filter({ hasText: name }), '编辑项目');
    await shot('draft');
    await field(d, '方案说明').fill('外观与标识复核');
    await click(d, '添加项目');
    await field(d, '检验项目').last().fill('标识一致');
    await click(d, '保存草稿');
    await waitIdle(p);
    await seen(btn(d, '发布方案'));
}

async function registerUnboxing(p, shot, fixtures) {
    // The traveler has completed assembly by now. Use a signed, uninstalled valve
    // instead of attempting to remove a component from a finished step.
    const reason = '走查开箱阀体受损-' + Date.now();
    await click(p, '+ 登记坏件');
    const d = dialog(p);
    await click(d, '开箱坏件（无整机）');
    await field(d, '工单').selectOption(String(fixtures.orders.active.id));
    const { valve } = fixtures.materials;
    await choose(field(d, '物料'), valve.code);
    await choose(field(d, '已签收批次'), valve.lot);
    await fill(d, { 坏件数量: 1, '受影响工序号（可选）': 20, 坏件条码: valve.serials[1] });
    await firstOption(field(d, '缺陷代码'));
    await field(d, '缺陷描述').fill(reason);
    await shot('register');
    await click(d, '登记坏件');
    await d.waitFor({ state: 'hidden' });
    const record = p.locator('article').filter({ hasText: reason });
    await seen(record);
    return record;
}

async function badPart(p, shot, go, fixtures) {
    const target = await targetRecord(p, go, 'bad-parts', fixtures.badParts.openCaseId);
    let item = card(p, target.case_no);
    await seen(item);
    await click(item, /^坏件照片/);
    await field(item, /^上传坏件照片/).setInputFiles(fixtures.sampleFiles.photoPng);
    await seen(item.getByAltText(/^坏件照片/));
    await shot('photo');
    // The seeded case is already quarantined and has an emergency voucher.
    if (target.status !== 'registered') item = await registerUnboxing(p, shot, fixtures);
    await field(item, '待处理隔离库位').fill('QUAR-01');
    await click(item, '确认隔离入库');
    await seen(item.getByText(/隔离库位 QUAR-01/));
    await shot('quarantine');
    await click(item, '发起紧急补发单');
    await seen(item.getByRole('link', { name: /^查看补发单/ }));
    await shot('reissue');
    if (await btn(item, '添加批次').isVisible()) {
        await click(item, '添加批次');
        await btn(item, '移除').last().click();
        await item.locator('input[value=lineside_pool]').check();
        await fill(item, { '安装工位 ID（留空使用本台工序认领工位）': fixtures.workstations.asm.id,
            '新件条码 / 批号': 'LOT-TUBE-01', 本批数量: 1, 复装说明: '领用已签收管材，复查安装方向' });
        await shot('reinstall');
        await click(item, '复装绑定新件');
        await seen(btn(item, '复检关闭'));
        await shot('recheck');
    }
    if (await btn(item, '登记 IPQC 复检合格').isVisible()) {
        await field(item, 'IPQC 复检说明').fill('走查复装检查');
        await click(item, '登记 IPQC 复检合格');
        await waitIdle(p);
    }
    if (await item.locator('[name=evidence]').isVisible()) {
        await firstOption(field(item, '合格依据'));
        await click(item, '复检关闭');
        await seen(item.getByText('已关闭', { exact: true }));
    }
}

async function fqc(p, shot, fixtures) {
    await click(row(p, 'CDU200-FQC-001'), '签署 FQC 放行');
    const d = dialog(p);
    await click(d, /^关键物料绑定与台架测试/);
    await shot('overview');
    for (const box of await d.getByRole('checkbox').all()) await box.check();
    const station = field(d, '终检工位（可选）');
    if (await station.isVisible()) {
        if (await station.locator('option').filter({ hasText: 'WS-FQC' }).count()) await choose(station, 'WS-FQC');
        else await station.selectOption(String(fixtures.workstations.fqc.id));
    }
    await shot('checklist');
    await click(d, '确认清单并进入签署');
    const pin = String(fixtures.users.fqcFull.pin);
    await sign(p, pin === '000000' ? '111111' : '000000');
    await seen(dialog(p).locator('.mes-field__error, [role=alert]'));
    await shot('wrong-pin');
    if (await btn(dialog(p), '重新获取挑战').isVisible()) await click(dialog(p), '重新获取挑战');
    await sign(p, pin);
    await seen(card(p, 'FQC 放行签名回执').getByText('CDU200-FQC-001'));
    await seen(p.getByText('签名已验证'));
}

async function lotStop(p, shot, fixtures) {
    await click(p, '批次停用与影响范围追查');
    const d = dialog(p);
    await scan(field(d, '物料批次号 / 物料关键词'), 'LOT-TUBE-01');
    if (await available(btn(d, /^LOT-TUBE-01 ·/), 1800)) await click(d, /^LOT-TUBE-01 ·/);
    await seen(d.getByRole('table', { name: '受影响整机' }));
    await shot('impact');
    await click(d, '停用批次');
    await field(d, '原因 / 说明').fill('走查来料异常，暂时停用');
    await click(d, '停用批次');
    await seen(btn(d, '解冻批次'));
    await shot('stopped');
    await click(d, '解冻批次');
    await field(d, '原因 / 说明').fill('复核通过，解除本次走查停用');
    await click(d, '进入签署');
    await sign(p, fixtures.users.quality.pin);
    await seen(btn(d, '停用批次'));
}

async function tablet(p, shot, go, fixtures) {
    await go('ipqc');
    for (const [name, key] of [['坏件隔离与拍照', 'parts'], ['返工复检与放行', 'rework'], ['过程巡检 IPQC', 'queue']]) {
        await tab(p, name);
        await shot(key);
    }
    await scan(field(p, '扫描或输入 SN / PSN'), 'CDU200-IPQC-001');
    const detail = p.locator('[aria-label="巡检详情"]');
    await seen(detail.getByText(/CDU200-IPQC-001/));
    await shot('unit');
    const passed = btn(detail, '抽检合格（继续流转）');
    if (await passed.isVisible()) {
        await passed.click();
        await field(detail, '现场抽检说明').fill('走查外观、标识与实测值一致');
        await click(detail, '提交现场抽检');
        await seen(detail.getByText('现场抽检合格，已登记。'));
        await shot('spot');
    }
    const sheet = detail.locator('.ipqc-sheet');
    await recordInputs(sheet);
    await click(detail, '保存 IPQC 复核');
    await seen(detail.getByText('IPQC 复核已保存。'));
    await shot('saved');
    await sheet.locator('input[type=file]').first().setInputFiles(fixtures.sampleFiles.photoPng);
    await seen(detail.getByText('检验照片已上传。'));
    await shot('photo');
    await btn(detail, /互检签字$/).first().click();
    if (await available(field(dialog(p), '本人核验方式'))) {
        await field(dialog(p), '本人核验方式').selectOption('pin');
        await field(dialog(p), '个人 PIN 或密码').fill(String(fixtures.users.quality.pin));
        await click(dialog(p), '确认签字');
    }
    await seen(detail.getByText(/互检签字已完成|互检签名/));
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch16-quality-ipqc');
    const quality = (key, title, section, action, role = 'quality', negative = false) =>
        step(key, title, role, async (p, shot, go) => {
            await go('quality');
            await p.locator('#quality-tab-' + section).click();
            await seen(p.locator('#quality-panel-' + section));
            await waitIdle(p, 100);
            await action(p, shot);
        }, negative);
    await quality('01-ipqc', '过程检测与待复核队列', 'ipqc', async (p, shot) => {
        const sn = fixtures.units.ipqcPending.sn;
        await click(p, '待复核队列');
        await shot('queue');
        await scan(field(p, '扫描或输入 SN / PSN'), sn);
        const detail = p.locator('[aria-label="巡检详情"]');
        await seen(detail.getByText(sn, { exact: false }));
        await seen(detail.getByText(/接头拧紧扭矩/));
    });
    await step('02-iqc', '来料判定、SIP 抽样上传、接收和分批处置', 'quality', (p, shot, go) => inspectIncoming(p, shot, go, fixtures));
    await quality('03-plans', '创建并编辑来料检验方案草稿', 'iqc', plans);
    await quality('04-register', '坏件状态、开箱登记和在制整机登记', 'bad-parts', async (p, shot) => {
        const filters = p.getByRole('group', { name: '坏件状态' });
        for (const pill of await filters.getByRole('button').all()) {
            await pill.click();
            await waitIdle(p, 60);
        }
        await click(filters, '全部');
        await click(p, '+ 登记坏件');
        const d = dialog(p);
        await click(d, '开箱坏件（无整机）');
        await choose(field(d, '工单'), 'WO-WT-ACTIVE-01');
        await waitIdle(p);
        if (await field(d, '物料').locator('option:not([value=""])').count()) {
            await firstOption(field(d, '物料'));
            await firstOption(field(d, '已签收批次'));
        }
        await fill(d, { 缺陷描述: '走查开箱损伤' });
        await shot('unboxing');
        await click(d, '在制整机坏件');
        await choose(field(d, '工单'), 'WO-WT-ACTIVE-01');
        await choose(field(d, '在制整机'), 'CDU200-TRV-001');
        await firstOption(field(d, '缺陷代码'));
        await fill(d, { 缺陷描述: '走查在装件外观异常' });
    });
    await step('05-quarantine', '上传坏件证据、开箱隔离和紧急补发', 'admin', (p, shot, go) => badPart(p, shot, go, fixtures));
    await quality('06-fqc-only', '仅终检权限账号核对放行清单', 'fqc', async (p, shot) => {
        const target = row(p, fixtures.units.fqcPending1.sn);
        await seen(target);
        await shot('queue');
        await click(target, '签署 FQC 放行');
        await seen(dialog(p));
    }, 'fqcOnly');
    await quality('07-fqc-release', '逐项确认终检要求、错 PIN 拦截、正确 PIN 放行', 'fqc', (p, shot) => fqc(p, shot, fixtures), 'fqcFull', true);
    await packAfterRelease(ctx, fixtures);
    await quality('08-reject', '终检不合格打回返工', 'fqc', async (p, shot) => {
        await click(row(p, 'CDU200-FQC-002'), '签署 FQC 放行');
        const d = dialog(p);
        await click(d, 'FQC 不合格 / 打回返工');
        await choose(field(d, '返工工序'), /工序 20|整机装配/);
        await fill(d, { 打回原因: '走查终检发现外观损伤，需复测' });
        await shot('reason');
        await click(d, '确认打回返工');
        await seen(p.getByText(/CDU200-FQC-002 已打回返工/));
    }, 'fqcFull');
    await quality('09-holds', '活动冻结与单台返工复测记录', 'holds', async (p, shot) => {
        await seen(p.getByText(fixtures.units.heldRework.sn, { exact: false }));
        await shot('holds');
        await scan(field(p, '查询整机 SN / PSN'), 'CDU200-HOLD-001');
        await seen(card(p, '返工与复测').getByRole('link', { name: /查看流转卡/ }));
    });
    await quality('10-stop', '追查物料批次、停用并签署解冻', 'holds', (p, shot) => lotStop(p, shot, fixtures));
    await quality('11-scrap', '登记候选整机报废并核对拆件回收', 'holds', async (p, shot) => {
        await scan(field(p, '查询整机 SN / PSN'), 'CDU200-SCRAP-001');
        await seen(card(p, /^整机报废与拆件回收/).getByText(/CDU200-SCRAP-001/));
        await click(p, '登记整机报废');
        await fill(dialog(p), {
            企业报废批准编号: 'WT-SCRAP-16', 企业批准人: '走查模拟审批人',
            批准日期: new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Shanghai' }).format(new Date()),
            '原因 / 说明': '走查报废与拆件判定',
        });
        await shot('form');
        await click(dialog(p), '登记整机报废');
        await seen(p.getByText(/登记整机报废完成/));
        if (await available(btn(p, '批准拆件回收'))) await btn(p, '批准拆件回收').first().click();
    });
    await quality('12-defects', '搜索、新增、编辑和删除缺陷代码', 'defect-codes', async (p, shot) => {
        const code = 'WT' + String(Date.now()).slice(-7);
        await click(p, '新增缺陷代码');
        const d = dialog(p);
        await fill(d, { 编码: code, 名称: '走查外观异常' });
        await firstOption(field(d, '分类'));
        await firstOption(field(d, '严重程度'));
        await click(d, '保存');
        await d.waitFor({ state: 'hidden' });
        await scan(field(p, '搜索缺陷代码'), code);
        await click(row(p, code), '编辑');
        await fill(d, { 名称: '走查外观偏差' });
        await shot('edit');
        await click(d, '保存');
        await click(row(p, '走查外观偏差'), '删除');
        await click(d, '确认删除');
        await seen(p.getByText('缺陷代码已删除'));
    });
    await quality('13-route', '核对工艺路线待签核草稿与刷新结果', 'routes', async p => {
        const queue = card(p, '待签核工艺路线');
        const empty = queue.getByRole('heading', { name: '本页暂无待签核草稿' });
        const drafts = queue.getByRole('article');
        await seen(empty.or(drafts));
        const [response] = await Promise.all([
            p.waitForResponse(r => {
                const url = new URL(r.url());
                return r.request().method() === 'GET' && url.pathname.endsWith('/engineering/routes')
                    && url.searchParams.get('quality_review_status') === 'pending';
            }),
            click(queue, '刷新'),
        ]);
        const { data } = await response.json();
        if (!response.ok() || !Array.isArray(data) || data.some(row => !row.has_draft || row.quality_review_status !== 'pending')) {
            throw new Error('工艺路线队列未返回有效的待签核草稿列表');
        }
        const revision = fixtures.products?.cdu?.draftRevisionId ?? fixtures.draftRevisionId;
        const cdu = data.find(row => row.product.code === 'CDU-200' && (!revision || String(row.id) === String(revision)));
        if (!cdu && ctx.steps?.some(step => step.id === 'ch05-drag-save' && step.status === 'passed')) {
            throw new Error('未找到前序章节保存的 CDU-200 待签核草稿');
        }
        if (!data.length) return seen(empty);
        const draft = cdu ?? data[0];
        const article = drafts.filter({ has: p.getByText(draft.product.code, { exact: true }) })
            .filter({ has: p.locator('a[href$="/engineering/routes/' + draft.id + '"]') });
        await seen(article.getByRole('heading'));
        await seen(btn(article, '质量签核通过'));
    });
    await quality('14-analytics', '对比日期范围与异常、报废原因帕累托', 'analytics', async (p, shot) => {
        for (const [preset, name] of [['近 7 天', 'week'], ['近 30 天', 'month'], ['本月', 'current']]) {
            await click(p, preset);
            await seen(p.getByText('异常类型帕累托'));
            await seen(p.getByText('报废原因帕累托'));
            await shot(name);
        }
    });
    // Tenant administrators correctly have read-only access to this shared
    // dictionary. Use the standalone editor without changing the public fixture.
    const dictionaryEditor = async () => {
        const p = await createGuestPage(ctx);
        await visit(p, '/mes/login');
        const editor = { username: fixtures.users.admin.username + '_reasons' };
        await login(p, { ...fixtures, users: { editor } }, 'editor');
        return p;
    };
    await quality('15-reasons', '新增、停用并删除报废原因', 'analytics', async (p, shot) => {
        const code = 'WT' + String(Date.now()).slice(-7);
        await click(p, '新建报废原因');
        await fill(p, { 原因编码: code, 原因名称: '走查报废原因', 排序号: 1 });
        await firstOption(field(p, '5M 分类'));
        await shot('draft');
        await click(p, '保存原因');
        await seen(p.getByText('报废原因已保存'));
        await field(p, '搜索报废原因').fill(code);
        await click(row(p, code), '停用');
        await seen(btn(row(p, code), '启用'));
        await shot('disabled');
        await click(row(p, code), '删除');
        await click(dialog(p), '确认删除');
        await seen(p.getByText('报废原因已删除'));
    }, dictionaryEditor);
    await step('16-tablet', '平板巡检、现场抽检、照片、IPQC 复核与互检签字',
        () => getRolePage(ctx, 'quality', { fresh: true, viewport: { width: 1024, height: 768 } }),
        (p, shot, go) => tablet(p, shot, go, fixtures));
}
