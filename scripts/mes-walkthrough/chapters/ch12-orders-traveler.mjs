import { waitIdle } from '../helpers.mjs';
import { available, btn, card, chapterSteps, choose, click, close, dialog, field, fill, firstOption, note, row, scan, seen, tab } from './ch11-inventory.mjs';
import { bindTravelerModule, numericReading } from './ch15-terminal-mobile.mjs';

const unitSn = 'CDU200-TRV-001';
const dag = p => p.locator('[aria-label="工序流转图"]');
export const submit = async p => {
    await dialog(p).locator('button[type=submit]').click();
    await dialog(p).waitFor({ state: 'hidden' });
    await waitIdle(p, 100);
};

export async function station(p, fixtures, key = 'asm') {
    const control = dialog(p).locator('[name=station_id]');
    if (!await control.isVisible()) return;
    const value = String(fixtures.workstations[key].id);
    if (await control.evaluate(el => el.tagName === 'SELECT')) {
        if (await control.locator('option[value="' + value + '"]').count()) await control.selectOption(value);
        else if (!await control.inputValue()) await firstOption(control);
    } else await control.fill(value);
}

async function selectStep(p, name) {
    const button = btn(dag(p), name).first();
    if (await available(button) && await button.isEnabled()) {
        await button.click();
        await waitIdle(p, 120);
    }
}

async function inspection(p, shot, fixtures) {
    const sheet = btn(p, '保存过程检验').first().locator('xpath=ancestor::section[1]');
    await seen(sheet);
    for (const group of await sheet.getByRole('group').all()) {
        if ((await group.getAttribute('aria-label'))?.includes('IPQC')) continue;
        await group.getByRole('button').first().click();
    }
    for (const input of await sheet.locator('input[aria-invalid][aria-label]:not([aria-label$="IPQC 复核"])').all()) {
        const text = await input.evaluate(el => el.parentElement.parentElement.innerText.split('限值').at(-1));
        await input.fill(await input.getAttribute('inputmode') === 'decimal' ? numericReading(text) : '符合要求');
    }
    await shot('values');
    await click(sheet, '保存过程检验');
    await station(p, fixtures);
    await submit(p);
}

async function manualTest(p, shot, fixtures, ctx) {
    await shot('tasks');
    for (const name of ['开测试任务', '开始测试']) {
        if (await btn(p, name).isVisible()) {
            await click(p, name);
            await station(p, fixtures, 'test');
            await submit(p);
        }
    }
    if (!await btn(p, '录入批准的人工实测').isVisible()) {
        await seen(p.getByText(/暂无测试任务|待开测|已开测|本工序暂无报告/));
        note(ctx, '当前工序未开放人工实测，未提交人工记录。');
        return;
    }
    await click(p, '录入批准的人工实测');
    const d = dialog(p);
    const ended = await p.evaluate(() => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16));
    await fill(d, { '运行号 run_key': 'WT-MANUAL-' + Date.now(), 测试结束时间: ended, 人工记录原因: '台架离线，留存走查实测证据' });
    await field(d, '实测判定').selectOption('pass');
    for (const input of await d.locator('[name^="measurement-"]').all()) await input.fill('1');
    await field(d, '原始证据文件').setInputFiles(fixtures.sampleFiles.testLogCsv);
    await shot('manual');
    await submit(p);
}

async function pack(p, shot, fixtures) {
    const stationField = field(p, '包装工位');
    if (await stationField.isVisible()) await choose(stationField, 'WS-PACK');
    await click(p, '开新箱');
    await click(p, '确认装入容器');
    await seen(btn(p, '封箱'));
    await shot('packed');
    await click(p, '封箱');
    await seen(btn(p, '扫码上架'));
    await shot('sealed');
    await click(p, '扫码上架');
    await station(p, fixtures, 'pack');
    await field(dialog(p), '成品库位码').fill('FG-A01');
    for (const box of await dialog(p).getByRole('checkbox').all()) await box.check();
    for (const input of await dialog(p).locator('input[name^="record"]').all()) await input.fill('核对完成');
    await submit(p);
    await seen(card(p, '成品入库').getByText(/FG-A01/));
}

export async function run(ctx, fixtures) {
    const step = chapterSteps(ctx, fixtures, 'ch12-orders-traveler');
    const { active } = fixtures.orders;
    const traveler = (key, title, panel, action, { role = 'operator1', unit = 'travelerRun', operation = /装配|组装/, negative = false } = {}) =>
        step(key, title, role, async (p, shot, go) => {
            const target = fixtures.units[unit];
            await go('orders/' + (target.orderId ?? target.workOrderId ?? active.id) + '?unit=' + target.id);
            const selector = field(p, '单台 SN / PSN');
            await seen(selector);
            if (await selector.inputValue() !== String(target.id)) {
                await selector.selectOption(String(target.id));
                await waitIdle(p);
            }
            if (panel) {
                await selectStep(p, operation);
                await tab(p, panel);
            }
            await action(p, shot);
        }, negative);

    await step('01-list', '按整机、状态和产线筛选工单并查看齐套诊断', 'admin', async (p, shot, go) => {
        await go('orders');
        await click(p, '表格');
        await field(p, '产线').selectOption(String(fixtures.lines.main.id));
        await field(p, '工单状态').selectOption('in_progress');
        await scan(field(p, '工单、产品或 SN'), unitSn);
        const order = row(p, 'WO-WT-ACTIVE-01');
        await seen(order);
        await shot('filtered');
        await click(order, '齐套诊断');
        await click(dialog(p), '刷新诊断');
        await shot('readiness');
        await close(p);
        await order.getByRole('link', { name: '打开电子流转卡' }).click();
        await click(p, '工单控制与变更');
        await seen(dialog(p));
    });
    await traveler('02-control', '暂停并恢复工单', null, async (p, shot) => {
        await click(p, '工单控制与变更');
        const d = dialog(p);
        await firstOption(field(d, '暂停类型'));
        await fill(d, { 暂停原因: '走查现场物料核对' });
        await click(d, '暂停工单');
        await field(d, '恢复备注').fill('核对完成，恢复作业');
        await shot('paused');
        await click(d, '恢复生产');
        await seen(btn(d, '暂停工单'));
    }, { role: 'admin' });
    await traveler('03-change', '发起交期变更申请', null, async (p, shot) => {
        await click(p, '工单控制与变更');
        const d = dialog(p);
        await seen(field(d, '变更类型'));
        if (await field(d, '变更类型').locator('option').filter({ hasText: /交期|日期/ }).count()) await choose(field(d, '变更类型'), /交期|日期/);
        const date = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10);
        await fill(d, { 变更标题: '走查交期调整', 变更原因: '核验排产调整流程', 拟变更交期: date });
        await shot('request');
        await click(d, '发起变更单');
        await seen(d.getByText('走查交期调整'));
    }, { role: 'pmc' });
    await traveler('04-labels', '首站建台与批量打印标签选择', null, async (p, shot) => {
        const launch = btn(p, '首站发号/建台');
        const sn = 'WT-LABEL-' + Date.now();
        const canLaunch = await launch.isEnabled();
        if (canLaunch) {
            await launch.click();
            await station(p, fixtures, 'prep');
            await field(dialog(p), '最终 SN').fill(sn);
            await shot('launch');
            await submit(p);
            await seen(btn(p, '贴码回扫确认'));
        } else await seen(p.getByText(/工单已无可建台数量/));
        await click(p, '批量打印标签');
        const picker = dialog(p);
        const list = picker.getByRole('list', { name: '设备标签' });
        await seen(list);
        const pending = list.getByRole('listitem').filter({ hasText: '未贴码' }).locator('input:enabled');
        const select = btn(picker, '全选未贴码');
        if (canLaunch) await seen(list.getByRole('listitem').filter({ hasText: sn }).getByText('未贴码'));
        const count = await pending.count();
        if (count > 0) {
            await select.click();
            if (await list.locator('input:checked').count() !== count || !await pending.evaluateAll(boxes => boxes.every(box => box.checked))) {
                throw new Error('全选未贴码的选择数量与可打印台数不一致');
            }
            await shot('pending');
            await click(picker, '清空选择');
        } else if (await select.isEnabled()) throw new Error('无待贴码整机时仍可全选未贴码');
        await click(picker, '全选在制');
        await seen(picker.getByText(/已选 [1-9]\d* 台/));
    }, { role: 'admin' });
    await traveler('05-custom-op', '产线专岗操作员核对取消待确认 SN 权限', null, async p => {
        if (await btn(p, '取消待确认 SN').isVisible()) {
            await click(p, '取消待确认 SN');
            await seen(dialog(p));
        } else note(ctx, '本台没有可取消的待确认 SN 或专岗账号无此入口。');
    }, { role: 'customOp' });
    await traveler('06-route', '逐个切换冻结工序流转图节点', null, async (p, shot) => {
        let i = 0;
        for (const node of await dag(p).getByRole('button').all()) {
            if (!await node.isEnabled()) continue;
            await node.click();
            await waitIdle(p, 80);
            await shot('node-' + ++i);
        }
        if (!i) throw new Error('无可切换的工序');
    });
    await traveler('07-claim', '认领工位并扫描整机开工', '工艺与执行', async (p, shot) => {
        const start = btn(p, /^(认领工位|开工|恢复 \/ 接续作业)$/);
        if (await start.isVisible()) {
            await start.click();
            await station(p, fixtures);
            await field(dialog(p), '扫描本台 SN / PSN').fill(unitSn);
            await shot('start');
            await submit(p);
        } else await seen(btn(dag(p), /进行中|并行中/));
    });
    await traveler('08-crew', '协同人员工牌签到', '工艺与执行', async (p, shot) => {
        const crew = btn(p, '协作者签到');
        if (await crew.isVisible()) {
            await crew.click();
            await station(p, fixtures);
            await field(dialog(p), '协同人员工牌').fill(fixtures.users.operator2.badge);
            await shot('checkin');
            await submit(p);
        } else note(ctx, '当前工序没有协作者签到入口。');
    });
    await traveler('09-shortage', '授权欠料放行表单', '物料与绑定', async p => {
        await click(p, '新增欠料放行');
        await firstOption(field(dialog(p), '工序物料'));
        await field(dialog(p), '放行原因').fill('核查物料供应延迟');
    }, { role: 'admin' });
    for (const [key, code] of [['pump', fixtures.materials.pump.serials[1]], ['valve', fixtures.materials.valve.serials?.[0]]]) {
        if (!code) continue;
        await traveler('10-' + key, '绑定核心件 ' + key, '物料与绑定', async p => {
            await click(p, '绑定组件');
            await station(p, fixtures);
            await fill(dialog(p), { '实际批次码 / 组件 SN': code, 实装数量: 1 });
            await submit(p);
        });
    }
    await traveler('10-bind', '绑定管材实际批次', '物料与绑定', async (p, shot) => {
        await click(p, '绑定组件');
        await station(p, fixtures);
        await fill(dialog(p), { '实际批次码 / 组件 SN': 'LOT-TUBE-01', 实装数量: 1 });
        await shot('batch');
        await submit(p);
    });
    await bindTravelerModule(ctx, fixtures, step);
    await traveler('11-return', '查看退回未用工位物料的领料和交接要求', '物料与绑定', async p => {
        await click(p, '退回未用工位物料');
        await fill(dialog(p), { 退回批次码: 'LOT-TUBE-01', 退回数量: 1, 退料单号: 'WT-RETURN-12', 退料原因: '工位余料' });
    }, { role: 'admin' });
    await traveler('12-inspect', '录入并保存过程检验', '工艺与执行', (p, shot) => inspection(p, shot, fixtures));
    await traveler('13-qr', '生成手机拍照二维码并上传必拍检验照片', '工艺与执行', async (p, shot) => {
        await btn(p, '手机拍照二维码').first().click();
        await station(p, fixtures);
        await dialog(p).locator('button[type=submit]').click();
        await seen(dialog(p).getByText(/用手机扫码上传/));
        await shot('qr');
        await close(p);
        await btn(p, '上传照片').first().click();
        await station(p, fixtures);
        await dialog(p).locator('input[name=photo]').setInputFiles(fixtures.sampleFiles.photoPng);
        await submit(p);
    });
    await traveler('13-ipqc', '由质检人员独立复核扭矩实测值', '工艺与执行', async p => {
        await field(p, '接头拧紧扭矩 IPQC 复核').fill('20.0');
        await click(p, '保存 IPQC 复核');
        await station(p, fixtures);
        await submit(p);
    }, { role: 'quality' });
    for (const [key, name] of [['14-self', '自检签名'], ['15-mutual', '互检签名']]) {
        await traveler(key, name, '工艺与执行', async (p, shot) => {
            await btn(p, name).first().click();
            await station(p, fixtures);
            if (name === '互检签名') {
                // Deliberately leave the optional badge blank to observe the personal-session path.
                await field(dialog(p), '互检人员签署核验方式').selectOption('pin');
                await dialog(p).locator('[name=quality_credential]').fill(String(fixtures.users.operator2.pin));
            }
            await shot('form');
            await dialog(p).locator('button[type=submit]').click();
            await waitIdle(p);
            const alert = dialog(p).getByRole('alert');
            if (await alert.isVisible()) throw new Error(name + '未通过，' + await alert.innerText());
            await dialog(p).waitFor({ state: 'hidden' });
        }, { role: name === '互检签名' ? 'operator2' : 'operator1' });
    }
    await traveler('15-finish', '检查检验签认并确认装配完工', '工艺与执行', async (p, shot) => {
        await click(p, '完工确认');
        await station(p, fixtures);
        const d = dialog(p);
        for (const box of await d.getByRole('checkbox').all()) await box.check();
        if (await d.locator('[name="stock-install"]').isVisible()) {
            await d.locator('[name="stock-install"]').fill(fixtures.preassembly.partCode);
        }
        await shot('confirm');
        await submit(p);
    });
    const testOptions = { role: 'admin', operation: /测试|台架|试验/ };
    await traveler('16-manual', '开始测试任务与人工实测提交', '测试与报告', (p, shot) => manualTest(p, shot, fixtures, ctx), testOptions);
    await traveler('17-import', '选择测试工位并导入测试台日志', '测试与报告', async (p, shot) => {
        await click(p, '导入 JSONL 日志');
        await choose(field(dialog(p), '测试工位'), 'WS-TEST');
        await field(dialog(p), '日志文件').setInputFiles(fixtures.sampleFiles.testLogCsv);
        await shot('file');
        await click(dialog(p), '开始导入');
        await seen(dialog(p).locator('[aria-label="导入结果"], [role=alert]'));
    }, testOptions);
    await traveler('18-quality', '查看冻结、返工与 FQC 放行条件', '质量与返工', async p => {
        await seen(card(p, '质量冻结'));
        await seen(card(p, '返工与不良品'));
        await seen(card(p, 'FQC 终检放行'));
    }, { role: 'admin', unit: 'heldRework' });
    await traveler('19-packing', '选择包装工位，装箱、封箱并扫码上架', '包装与入库', (p, shot) => pack(p, shot, fixtures),
        { role: 'admin', unit: 'packReady', operation: /包装|装箱/ });
}
