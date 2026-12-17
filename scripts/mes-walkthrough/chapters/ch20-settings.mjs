import { createHmac, randomInt } from 'node:crypto';
import { waitIdle } from '../helpers.mjs';
import { available, btn, card, chapterSteps, choose, click, close, dialog, field, fill, firstOption, note, row, scan, seen, syncErp, tab } from './ch11-inventory.mjs';

async function save(p, name) {
    await click(dialog(p), name);
    await dialog(p).waitFor({ state: 'hidden' });
    await waitIdle(p, 100);
}

async function worker(p, shot, fixtures, suffix) {
    const code = 'WTG' + suffix;
    const d = dialog(p);
    await tab(p, '工人名册');
    await field(p, '产线').selectOption(String(fixtures.lines.main.id));
    await field(p, '工牌状态').selectOption('assigned');
    await click(p, '搜索');
    await shot('assigned');
    await click(p, '清除筛选');
    await click(p, '录入工人');
    await fill(d, { 工号: code, 姓名: '走查装配工' });
    await field(d, /^L1-CDU/).check();
    await field(d, '录入后立即启用工牌').uncheck();
    await shot('worker');
    await save(p, '保存工人');
    await scan(field(p, '搜索姓名或工号'), code);
    await click(row(p, code), '权限与工牌');
    await click(d, '按工号重绑');
    await click(d, '确认');
    await seen(d.getByText('新工牌已生效。'));
    await shot('issued');
    await click(d, '吊销工牌');
    await click(d, '确认');
    await seen(d.getByText('工牌已吊销。'));
}

async function shifts(p, shot, fixtures, suffix) {
    const code = 'WT' + suffix;
    const d = dialog(p);
    await click(p, '新建班次');
    await fill(d, { 班次编码: code, 班次名称: '走查临时班', 开始时间: '06:00', 结束时间: '07:00' });
    await field(d, '适用产线').selectOption(String(fixtures.lines.second.id));
    await click(d, '工作日');
    await shot('create');
    await save(p, '保存班次');
    await scan(field(p, '搜索班次'), code);
    const shift = row(p, code);
    await click(shift, '编辑');
    await fill(d, { 班次名称: '走查交接班', 结束时间: '07:30' });
    await shot('edit');
    await save(p, '保存班次');
    await click(shift, '停用');
    await seen(btn(shift, '启用'));
    await shot('inactive');
    await click(shift, '启用');
    await seen(btn(shift, '停用'));
    await click(shift, '删除');
    await save(p, '确认删除');
    await seen(p.getByText('班次已删除。'));
}

async function report(p, fixtures) {
    await field(p, '产线').selectOption(String(fixtures.lines.main.id));
    await field(p, '班次').fill('');
    await click(p, '应用班次');
    await click(p, '刷新班报');
    await waitIdle(p);
    const sn = fixtures.units.terminalRun.sn;
    const search = field(p, '搜索扫码工时段');
    const segment = card(p, '扫码工时段').locator('tbody tr')
        .filter({ hasText: sn }).filter({ hasText: fixtures.workstations.prep.code }).filter({ hasText: '装配一岗' });
    // Filter before checking rows, since the preassembly runs can fill the first page.
    if (await available(search, 3000)) await search.fill(sn);
    // A run that crosses the start of the day shift can still have its first
    // segment on the previous plant business date.
    if (!await available(segment, 1800)) {
        const date = field(p, '生产日期');
        const current = new Date(await date.inputValue() + 'T00:00:00Z');
        current.setUTCDate(current.getUTCDate() - 1);
        await date.fill(current.toISOString().slice(0, 10));
        await waitIdle(p);
        await search.fill(sn);
    }
    await seen(segment);
    return segment;
}

async function correction(p, shot, fixtures, reason) {
    const segment = await report(p, fixtures);
    await click(segment, '发起补正');
    const start = await field(p, '补正开始时间').inputValue();
    const end = field(p, '补正结束时间');
    const minuteEarlier = await end.evaluate(el => new Date(el.valueAsNumber - 60000).toISOString().slice(0, 16));
    if (!start || minuteEarlier <= start || await field(p, '整机序列号').inputValue() !== fixtures.units.terminalRun.sn) {
        throw new Error('补正预填的整机或起止时间不符');
    }
    await end.fill(minuteEarlier);
    await field(p, '补正原因').fill(reason);
    await shot('prefill');
    await click(p, '提交补正');
    await seen(p.getByText(/工时补正已提交/));
    await seen(row(card(p, '待审批工时补正'), reason).getByText('待其他主管审批'));
}

async function decide(p, shot, fixtures, reason, approve) {
    await report(p, fixtures);
    const pending = row(card(p, '待审批工时补正'), reason);
    await click(pending, approve ? '审核通过' : '驳回');
    const note = approve ? '复核原扫码时段无误' : '缺少交接记录，请核对本次缩短时段的依据';
    await field(dialog(p), approve ? '审批备注（选填）' : '驳回原因').fill(note);
    await shot('review');
    const action = approve ? 'approve' : 'reject';
    const [response] = await Promise.all([
        p.waitForResponse(r => r.request().method() === 'POST' && r.url().includes('/shift-time/corrections/') && r.url().endsWith('/' + action)),
        save(p, approve ? '通过补正' : '确认驳回'),
    ]);
    const result = (await response.json()).data;
    if (!response.ok() || result?.state !== (approve ? 'approved' : 'rejected') || result.review_note !== note || result.reason !== reason) {
        throw new Error('补正审批结果与提交的决定或备注不一致');
    }
    await pending.waitFor({ state: 'hidden' });
}

async function labels(p, shot, suffix) {
    const name = '走查标签' + suffix;
    const d = dialog(p);
    await firstOption(field(p, '标签类型筛选'));
    await click(p, '新建标签模板');
    await fill(d, { 模板名称: name });
    await shot('template');
    await click(d, '实时预览样张');
    await seen(d.locator('iframe[title="标签样张 PDF"]'), 15000);
    await shot('draft-pdf');
    await click(d, '返回编辑');
    await save(p, '保存模板');
    await scan(field(p, '搜索标签模板'), name);
    const template = row(p, name);
    await click(template, '预览 PDF');
    await seen(d.locator('iframe[title="标签样张 PDF"]'), 15000);
    await shot('saved-pdf');
    await click(d, '关闭预览');
    await click(template, '编辑');
    await fill(d, { 模板名称: name + '改' });
    await save(p, '保存模板');
    await seen(row(p, name + '改'));
}

async function sequence(p, shot, suffix) {
    const name = '走查批号' + suffix;
    const d = dialog(p);
    await field(p, '发号类型筛选').selectOption('lot');
    await click(p, '新建发号规则');
    await field(d, '发号类型').selectOption('lot');
    await choose(field(d, '适用产品'), 'CDU-MOD');
    await fill(d, { 规则名称: name, 编码模板: 'WT-[year2][month]-[seq]', 流水位数: 5, 下一序号: 1 });
    await seen(d.getByText(/下一发号预览/));
    await shot('preview');
    await save(p, '保存规则');
    await scan(field(p, '搜索发号规则'), name);
    await click(row(p, name), '编辑');
    await field(d, '编码模板').fill('WTM-[year2][month]-[seq]');
    await seen(d.locator('code').filter({ hasText: /^WTM-/ }));
    await shot('edit');
    await save(p, '保存规则');
    await seen(row(p, name));
}

async function alias(p, shot, suffix) {
    const alias = '走查件' + suffix;
    const d = dialog(p);
    await click(p, '新建单位别名');
    await fill(d, { 单位别名: alias, 标准单位: 'pcs' });
    await d.locator('button[type=submit]').click();
    await d.waitFor({ state: 'hidden' });
    await scan(p.getByRole('searchbox', { name: '搜索单位别名' }), alias);
    await click(row(p, alias), '编辑');
    await fill(d, { 单位别名: alias + '改' });
    await shot('edit');
    await d.locator('button[type=submit]').click();
    await click(row(p, alias + '改'), '删除');
    await save(p, '确认删除');
    await seen(p.getByText('已删除单位别名。'));
}

async function integrations(p, shot, suffix, webhook, ctx) {
    const d = dialog(p);
    const name = (webhook ? '走查回调' : '走查密钥') + suffix;
    await p.addStyleTag({ content: '.mes-alert code.select-all { visibility:hidden!important }' });
    if (webhook) {
        const allowlist = p.locator('textarea[name=entries]');
        if (await allowlist.isVisible()) {
            await allowlist.focus();
            await shot('allowlist');
        } else note(ctx, '该租户管理员页面未开放内网白名单编辑。');
        await click(p, '新建 Webhook');
        await fill(d, { 'Webhook 名称': name, '回调 URL': 'https://example.com/mes-walkthrough' });
        await d.locator('.mes-check-pill input').first().check();
        await field(d, '启用 Webhook').check();
        await shot('draft');
        await save(p, '保存 Webhook');
    } else {
        await click(p, '新建 API 密钥');
        await fill(d, { 密钥名称: name });
        await d.locator('[name=scopes]').first().check();
        await d.locator('[name=ip_allowlist]').fill('127.0.0.1');
        await field(d, '启用密钥').check();
        await shot('draft');
        await save(p, '保存密钥');
    }
    await click(p, '已保存，隐藏密钥');
    const item = row(p, name);
    await seen(item);
    if (webhook) {
        const [response] = await Promise.all([
            p.waitForResponse(r => r.request().method() === 'POST' && /\/settings\/webhooks\/\d+\/test$/.test(r.url()), { timeout: 30000 }),
            click(item, '测试推送'),
        ]);
        if (response.status() !== 201) throw new Error('测试推送未创建投递记录，HTTP ' + response.status());
        const { data, message } = await response.json();
        if (!data?.delivery?.id || !data.delivery.status || !message?.includes('测试推送')) throw new Error('缺少测试投递状态或中文反馈');
        await seen(p.getByText(message, { exact: true }));
        await waitIdle(p);
        await shot('test');
        await click(item, '投递日志');
        await click(d, '刷新投递日志');
        await seen(row(d.getByRole('table', { name: '投递日志' }), '测试推送'));
        await shot('deliveries');
        await close(p);
    }
    await click(item, '停用');
    await seen(btn(item, '启用'));
    await shot('disabled');
    await click(item, webhook ? '删除' : '吊销删除');
    await save(p, webhook ? '确认删除' : '确认吊销删除');
    await item.waitFor({ state: 'hidden' });
}

// Generate a single authenticator response in memory from the disposable
// walkthrough account's enrollment screen. No seed or recovery code is logged.
function enrollmentCode(secret) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const ch of secret.toUpperCase().replace(/[=\s]/g, '')) {
        const index = alphabet.indexOf(ch);
        if (index < 0) throw new Error('双因素认证密钥格式错误');
        bits += index.toString(2).padStart(5, '0');
    }
    const key = Buffer.from(bits.match(/.{8}/g).map(byte => parseInt(byte, 2)));
    const time = Buffer.alloc(8);
    time.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
    const digest = createHmac('sha1', key).update(time).digest();
    const value = digest.readUInt32BE(digest.at(-1) & 15) & 0x7fffffff;
    return String(value % 1000000).padStart(6, '0');
}

async function twoFactor(p, shot, fixtures, ctx) {
    const panel = card(p, '双因素认证（2FA）');
    await p.addStyleTag({ content: 'code.select-all,ul.select-all,[aria-label="双因素认证绑定二维码"] { filter:brightness(0)!important; background:black!important } input[name=code]{-webkit-text-security:disc!important}' });
    await click(panel, /^(开启双因素认证|继续绑定双因素认证)$/);
    await seen(panel.getByRole('img', { name: '双因素认证绑定二维码' }));
    await shot('setup-redacted');
    const code = enrollmentCode(await panel.locator('code').innerText());
    ctx.secrets?.push(code);
    await field(panel, '6 位动态验证码').fill(code);
    await click(panel, '确认启用');
    try {
        await seen(panel.locator('ul.select-all li'));
        await shot('recovery-redacted');
        await click(panel, '已保存，隐藏恢复码');
    } finally {
        if (await available(btn(panel, '停用双因素认证'))) {
            await field(panel, '当前密码（停用双因素认证）').fill(fixtures.password);
            await click(panel, '停用双因素认证');
            await click(dialog(p), '确认停用');
            await seen(panel.getByText('双因素认证已停用。'));
        }
    }
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch20-settings');
    const suffix = Date.now().toString().slice(-6);
    const settings = (id, title, name, action, role = 'admin') => step(id, title, role, async (p, shot, go) => {
        await go('settings');
        await tab(p, name);
        await action(p, shot, fixtures, suffix);
    });
    await settings('01-terminals', '查看装配工位的终端绑定和上岗状态', '工位终端', async p => {
        await field(p, '搜索工位终端').fill('WS-ASM');
        await seen(row(p, 'WS-ASM'));
    });
    await settings('02-worker', '筛选工人名册、录入工人、按工号发牌并吊销', '车间工人与工牌', worker);
    await settings('03-batch-worker', '批量录入工人并解析 CSV', '车间工人与工牌', async (p, shot) => {
        await click(p, '批量录入工人');
        const d = dialog(p);
        await field(d, /^L1-CDU/).check();
        await click(d, 'Excel / CSV 粘贴与上传');
        await field(d, '粘贴 Excel 或 CSV 内容').fill('工号,姓名\nWTA' + suffix + ',走查工人甲\nWTB' + suffix + ',走查工人乙');
        await click(d, '解析到可编辑表格');
        await shot('rows');
        await save(p, '确认批量录入');
        await seen(p.getByText(/已批量录入 2 名工人/));
    });
    await settings('04-crafts', '特殊技能与人员资质录入', '车间工人与工牌', async (p, shot) => {
        await tab(p, '特殊技能库');
        await click(p, '新增特殊技能');
        await fill(dialog(p), { 名称: '走查装配' + suffix, 适用说明: '装配工序核查' });
        await shot('skill');
        await save(p, '保存特殊技能');
        await tab(p, '特种资质证书');
        await click(p, /填入.*电工证/);
        await choose(field(p, '员工'), '走查装配工');
        await field(p, '证书编号（可选）').fill('WT-' + suffix);
        await field(p, '有效期至').fill(new Date(Date.now() + 31536000000).toISOString().slice(0, 10));
    });
    await settings('05-users', '切换账号类型并新增工作台用户', '工作台账号与权限', async (p, shot) => {
        const group = p.getByRole('group', { name: '账号视图' });
        for (const name of ['工位账号', '全部账号', '工作台账号']) {
            await click(group, name);
            await waitIdle(p, 80);
        }
        await shot('filters');
        await click(p, '新增用户');
        const d = dialog(p);
        await fill(d, { 姓名: '走查计划员', 登录账号: 'wt_plan_' + suffix, 初始密码: fixtures.password });
        await click(d, 'PMC 计划员');
        await field(d, /^L1-CDU/).check();
        await shot('profile');
        await save(p, '保存用户');
        await scan(field(p, '搜索姓名、账号或邮箱'), 'wt_plan_' + suffix);
        await seen(row(p, 'wt_plan_' + suffix));
    });
    await settings('06-register', '批量注册用户并校对岗位授权', '工作台账号与权限', async (p, shot) => {
        await click(p, '批量注册');
        const d = dialog(p);
        await field(d, '统一初始密码').fill(fixtures.password);
        await click(d, 'PMC 计划员');
        await field(d, /^L1-CDU/).check();
        await click(d, '文本粘贴 / CSV 导入');
        await field(d, '粘贴 Excel 或 CSV 内容').fill('姓名,登录账号\n走查计划甲,wt_pa_' + suffix + '\n走查计划乙,wt_pb_' + suffix);
        await click(d, '解析到待注册列表');
        await shot('rows');
        await save(p, '注册用户');
        await seen(p.getByText(/已成功批量注册 2 个用户/));
    });
    await settings('07-shifts', '新增、编辑、停启与删除临时班次', '班次设置', shifts);
    await settings('08-report', '查看班次汇总与扫码工时段', '班报与工时补正', reportPage => report(reportPage, fixtures));
    const reason = '走查工时核对-' + suffix;
    await settings('09-correct', '第一位主管按扫码记录发起补正', '班报与工时补正',
        (p, shot) => correction(p, shot, fixtures, reason), 'supervisor1');
    await settings('10-approve', '第二位主管独立审核本次工时补正', '班报与工时补正',
        (p, shot) => decide(p, shot, fixtures, reason, true), 'supervisor2');
    const disputed = '交接时段复核-' + suffix;
    await settings('10-resubmit', '第一位主管对已生效时段再次申请补正', '班报与工时补正',
        (p, shot) => correction(p, shot, fixtures, disputed), 'supervisor1');
    await settings('10-reject', '第二位主管填写原因并驳回第二次补正', '班报与工时补正',
        (p, shot) => decide(p, shot, fixtures, disputed, false), 'supervisor2');
    await settings('11-handovers', '刷新交接班预览和历史台账', '交接班记录', async p => {
        await field(p, '交接产线').selectOption(String(fixtures.lines.main.id));
        await click(p, '刷新本班预览');
        await seen(p.getByRole('table', { name: '历史交接班台账' }));
    });
    await settings('12-labels', '筛选、新建和编辑标签模板并预览 PDF', '标签模板', (p, shot) => labels(p, shot, suffix));
    await settings('13-sequences', '新增及编辑生产批次规则并核对发号预览', '发号规则', (p, shot) => sequence(p, shot, suffix));
    await settings('14-aliases', '新建、编辑和删除单位别名', '计量单位别名', (p, shot) => alias(p, shot, suffix));
    await settings('15-erp', '检查 ERP 状态、只读同步和运行明细', 'ERP 同步状态', syncErp);
    await settings('16-webhooks', 'Webhook 创建、测试、投递日志、停用与白名单权限', 'Webhook 回调',
        (p, shot) => integrations(p, shot, suffix, true, ctx));
    await settings('17-keys', '创建受限 API 密钥、停用并吊销删除', 'API 密钥',
        (p, shot) => integrations(p, shot, suffix, false, ctx));
    await settings('18-audit', '搜索审计日志并展开字段差异', '审计日志', async (p, shot) => {
        const table = p.getByRole('table', { name: '审计日志' });
        const checkNames = async () => {
            await seen(table.locator('tbody tr'));
            const exposed = await table.evaluate(node => [
                node.innerText, ...[...node.querySelectorAll('[title], [aria-label]')]
                    .flatMap(el => [el.title, el.getAttribute('aria-label')]),
            ].join('\n'));
            if (/App\\+Models\\+/.test(exposed)) throw new Error('审计日志仍显示原始模型类名');
        };
        await checkNames();
        await shot('objects');
        const search = field(p, '搜索操作人、动作或对象类型');
        await scan(search, 'updated');
        await waitIdle(p);
        await checkNames();
        await shot('results');
        if (!await available(p.locator('details summary'))) await scan(search, '');
        await p.locator('details summary').first().click();
        await seen(p.locator('details[open] li'));
        await checkNames();
    });
    await settings('19-restore', '按类型筛选回收站并恢复走查用物料', '回收站', async (p, shot) => {
        const types = p.getByRole('group', { name: '按实体类型筛选' });
        await btn(types, /^物料/).first().click();
        await shot('type');
        await click(types, /^全部/);
        await scan(field(p, '搜索回收站'), '旧版密封圈');
        await click(row(p, /MAT-WT-OLD|旧版密封圈/), '恢复');
        await shot('confirm');
        await save(p, '确认恢复');
        await seen(p.getByText(/已恢复「/));
    });
    await settings('20-account', '检查密码确认与个人 PIN 更新恢复', '账号安全', async (p, shot) => {
        const password = card(p, '更改个人密码');
        await fill(password, { 当前密码: fixtures.password, 新密码: fixtures.password + 'X', 确认新密码: fixtures.password + 'Y' });
        await click(password, '更新密码');
        await seen(password.getByText(/两次输入的新密码不一致/));
        await shot('password-check');
        const pin = card(p, 'PIN 登录码');
        const update = async value => {
            await field(pin, '确认当前密码').fill(fixtures.password);
            await field(pin, /^新 PIN 码/).fill(String(value));
            await click(pin, /^(设置|更改) PIN 码$/);
            await waitIdle(p);
            await seen(pin.getByText('个人 PIN 登录码已保存。'));
        };
        const temporary = String(randomInt(100000, 1000000));
        ctx.secrets?.push(temporary);
        try {
            await update(temporary);
        } finally {
            await update(fixtures.users.admin.pin);
        }
    });
    await settings('21-2fa', '验证双因素绑定和恢复码显示并停用测试绑定', '账号安全', (p, shot) => twoFactor(p, shot, fixtures, ctx));
}
