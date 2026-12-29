// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import BadPartClosedLoopTab from '../pages/quality/BadPartClosedLoopTab.jsx';
import DefectCodesTab from '../pages/quality/DefectCodesTab.jsx';
import FqcQueueTab from '../pages/quality/FqcQueueTab.jsx';
import HoldsReworkTab from '../pages/quality/HoldsReworkTab.jsx';
import IpqcBadPartPanel from '../pages/quality/IpqcBadPartPanel.jsx';
import IpqcReworkVerifyPanel from '../pages/quality/IpqcReworkVerifyPanel.jsx';
import IpqcTabletPage from '../pages/quality/IpqcTabletPage.jsx';
import QualityPage from '../pages/quality/QualityPage.jsx';
import LotSerialSupplementModal from '../pages/warehouse/LotSerialSupplementModal.jsx';

const defect = { id: 4, code: 'D04', name: '接头划伤', category: 'appearance', severity: 'minor', is_active: true };
const part = { id: 7, case_no: 'BP-007', serial_unit_id: 15, status: 'quarantined', quarantine_scanned_at: '2026-01-03T08:00:00Z' };
const hold = { id: 8, unit_id: 15, serial: 'SN-15', step_no: 1, order_id: 3, order_no: 'WO-3', kind: 'ipqc', reason: '接头划伤' };
const dialog = HTMLDialogElement.prototype;
const originalDialog = Object.getOwnPropertyDescriptors(dialog);
const ok = (data, meta) => Response.json({ ok: true, data, meta });
let root;
let container;
let requests;
let unexpected;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    dialog.showModal = function () { this.setAttribute('open', ''); };
    dialog.close = function () { this.removeAttribute('open'); };
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    requests = [];
    unexpected = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    for (const method of ['showModal', 'close']) {
        if (originalDialog[method]) Object.defineProperty(dialog, method, originalDialog[method]);
        else delete dialog[method];
    }
    vi.unstubAllGlobals();
    expect(unexpected).toEqual([]);
});

async function mount(element, routes, path = '/') {
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const { pathname, searchParams } = new URL(url, location.origin);
        const key = (init.method ?? 'GET') + ' ' + pathname.replace(/^\/api\/mes\/v1/, '');
        const request = { key, query: Object.fromEntries(searchParams),
            body: init.body instanceof FormData ? init.body : init.body && JSON.parse(init.body) };
        requests.push(request);
        if (!Object.hasOwn(routes, key)) {
            unexpected.push(key);
            throw new Error('意外请求 ' + key);
        }
        const result = typeof routes[key] === 'function' ? routes[key](request) : routes[key];
        return result instanceof Response ? result : ok(result);
    }));
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}>{element}</MemoryRouter>));
}

const find = (selector) => container.querySelector(selector);
const button = (text, scope = container) => [...scope.querySelectorAll('button')].find((node) => node.textContent.trim() === text);
const calls = (key) => requests.filter((request) => request.key === key);
const values = (select) => [...select.options].map((option) => option.value);

async function click(target) {
    const element = typeof target === 'string' ? button(target) : target;
    expect(element?.disabled, String(target)).toBe(false);
    await act(async () => element.click());
}

async function change(name, value, scope = container) {
    const field = scope.querySelector('[name="' + name + '"]');
    expect(field, name).toBeTruthy();
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
        field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('返工拆下预装件', () => {
    const row = {
        id: 31, preassembly_binding_id: 19, unit_id: 15, order_no: 'WO-3', identifier: 'PA-U-19',
        serial_no: 'SN-15', removed_by: 6, removed_at: '2026-01-03T08:00:00Z',
    };
    const path = 'POST /preassembly/bindings/19/disposition';
    const signature = path + '/signature';

    it.each([[HoldsReworkTab, 'recover'], [IpqcReworkVerifyPanel, 'quarantine']])(
        '核对实物后按相同载荷准备挑战并签核（%s，%s）', async (Panel, decision) => {
            let pending = true;
            const challenge = crypto.randomUUID();
            const credential = crypto.randomUUID();
            await mount(<Panel userId={7} />, {
                'GET /quality/holds': () => ok([], { pending_recoveries: pending ? [row] : [] }),
                [signature]: () => ({ challenge, methods: ['password'], expires_at: new Date(Date.now() + 90_000).toISOString() }),
                [path]: () => {
                    pending = false;
                    return { binding_id: 19, recovery_id: 31, decision, decided_at: new Date().toISOString() };
                },
            });
            expect(button('质量放行回库')).toBeUndefined();
            await click('预装件处置签核');
            await change('decision', decision);
            await change('reason', '  核对拆件记录  ');
            await change('code', 'PA-U-20');
            await click('进入签署');
            expect(container.textContent).toContain('与拆下记录不符');
            expect(calls(signature)).toHaveLength(0);
            await change('code', ' pa-u-19 ');
            await click('进入签署');
            const body = { code: row.identifier, unit_id: 15, decision, reason: '核对拆件记录' };
            expect(calls(signature).map((request) => request.body)).toEqual([body]);
            const input = find('input[type="password"]');
            await act(async () => {
                Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, credential);
                input.dispatchEvent(new Event('input', { bubbles: true }));
            });
            const confirm = button('确认签署');
            await act(async () => { confirm.click(); confirm.click(); });
            expect(calls(path).map((request) => request.body)).toEqual([{
                ...body, quality_method: 'password', quality_challenge: challenge, quality_credential: credential,
            }]);
            expect(calls('GET /quality/holds')).toHaveLength(2);
            expect(button('预装件处置签核')).toBeUndefined();
            expect(container.textContent).toContain('预装件处置签核完成');
        },
    );

    it('本人拆件、未拆件、缺少整机或已有判定均不允许发起签核', async () => {
        await mount(<HoldsReworkTab userId={6} />, {
            'GET /quality/holds': () => ok([], { pending_recoveries: [
                row, { ...row, id: 32, removed_at: null }, { ...row, id: 33, unit_id: null },
                { ...row, id: 34, removed_by: 7, decision: 'released' },
            ] }),
        });
        expect(container.textContent).toContain('拆件人以外的质量人员');
        expect(container.textContent).toContain('请先登记拆件');
        expect(container.textContent).toContain('缺少件码或整机信息');
        expect(button('预装件处置签核')).toBeUndefined();
        expect(requests).toHaveLength(1);
    });
});

describe('缺陷代码与隔离处置', () => {
    it('只有生产主管权限也能打开缺陷代码库', async () => {
        await mount(<AuthProvider><QualityPage /></AuthProvider>, {
            'GET /me': { id: 5, roles: ['supervisor'], permissions: ['execution.supervise'] },
            'GET /quality/defect-codes': [defect],
        }, '/quality?tab=defect-codes');
        expect(button('缺陷代码库').getAttribute('aria-selected')).toBe('true');
    });

    it('按七类缺陷筛选、新建代码，删除前须确认', async () => {
        let codes = [defect];
        await mount(<DefectCodesTab />, {
            'GET /quality/defect-codes': ({ query }) => codes.filter((row) => !query.category || row.category === query.category),
            'POST /quality/defect-codes': ({ body }) => {
                const created = { ...body, id: 9 };
                codes.push(created);
                return created;
            },
            'DELETE /quality/defect-codes/9': () => {
                codes = [defect];
                return {};
            },
        });
        const table = () => find('table[aria-label="缺陷代码"]');
        const categories = ['assembly', 'electrical', 'piping', 'leak_test', 'appearance', 'incoming', 'other'];
        expect(table().textContent).toContain('接头划伤');
        expect(values(find('[name="category"]'))).toEqual(['', ...categories]);
        await change('category', 'leak_test');
        expect(calls('GET /quality/defect-codes').at(-1).query).toEqual({ category: 'leak_test' });
        expect(container.textContent).not.toContain('接头划伤');
        await click('新增缺陷代码');
        const editor = find('dialog[open]');
        expect(values(editor.querySelector('[name="category"]'))).toEqual(categories);
        await change('category', 'leak_test', editor);
        await change('code', 'D09');
        await change('name', '压降超差');
        await click('保存');
        expect(calls('POST /quality/defect-codes')[0].body).toEqual({
            code: 'D09', name: '压降超差', category: 'leak_test', severity: 'major', sort_order: 0, is_active: true,
        });
        expect(table().textContent).toContain('压降超差');
        await click('删除');
        expect(calls('DELETE /quality/defect-codes/9')).toHaveLength(0);
        await click('确认删除');
        expect(calls('DELETE /quality/defect-codes/9')).toHaveLength(1);
        expect(container.textContent).toContain('缺陷代码已删除');
    });

    it.each(['A', null])('开箱登记只提交所选物料的已签收批次及其版本 %s', async (revision) => {
        await mount(<BadPartClosedLoopTab />, {
            'GET /quality/bad-parts': [],
            'GET /quality/bad-parts/options': ({ query }) => ({
                work_orders: [{ id: 3, order_no: 'WO-03' }], defect_codes: [defect],
                units: query.work_order_id === '3' ? [{ id: 15, serial_no: 'SN-15' }] : [],
                installed_components: query.unit_id === '15' ? [{ id: 25, identifier: 'P-25' }] : [],
                signed_lots: query.work_order_id === '3' ? [
                    { material_id: 11, material_code: 'P', material_lot_id: 31, lot_number: 'L-31', material_revision: revision, available_quantity: 2 },
                    { material_id: 12, material_code: 'Q', material_lot_id: 32, lot_number: 'L-32', available_quantity: 1 },
                ] : [],
            }),
            'POST /quality/bad-parts': { id: 8, serial_unit_id: null, status: 'registered' },
        });
        await click('+ 登记坏件');
        expect(find('[name="unit_id"]').disabled).toBe(true);
        await change('work_order_id', '3');
        await change('unit_id', '15');
        expect(values(find('[name="component_id"]'))).toEqual(['', '25']);
        expect(calls('GET /quality/bad-parts/options').at(-1).query).toEqual({ work_order_id: '3', unit_id: '15' });
        await click('开箱坏件（无整机）');
        expect(find('[name="unit_id"], [name="component_id"], [name="raise_hold"]')).toBeNull();
        expect(calls('GET /quality/bad-parts/options').at(-1).query).toEqual({ work_order_id: '3' });
        await change('material_id', '11');
        expect(values(find('[name="material_lot_id"]'))).toEqual(['', '31']);
        await change('material_lot_id', '31');
        expect(find('[name="quantity"]').max).toBe('2');
        await change('quantity', '1');
        await change('defect_code_id', '4');
        await change('defect_reason', '开箱发现裂纹');
        await click('登记坏件');
        expect(calls('POST /quality/bad-parts')[0].body).toEqual({ work_order_id: '3', material_id: '11',
            material_lot_id: '31', material_revision: revision, quantity: '1', defect_code_id: '4', defect_reason: '开箱发现裂纹', raise_hold: false });
    });

    it.each([
        ['quarantined', 'lineside_pool'],
        ['reissued', 'emergency_voucher'],
    ])('在 %s 状态按可用来源 %s 复装', async (status, mode) => {
        let row = { ...part, status };
        await mount(<BadPartClosedLoopTab />, {
            'GET /quality/bad-parts': () => [row],
            'POST /quality/bad-parts/7/reinstall': () => {
                row = { ...row, replacement_source_mode: mode, status: 'reinstalled' };
                return row;
            },
        });
        expect(find('[name="replacement_source_mode"]:checked').value).toBe(mode);
        expect(find('[value="emergency_voucher"]').disabled).toBe(status === 'quarantined');
        await change('part-0', 'P-42');
        await click('复装绑定新件');
        expect(calls('POST /quality/bad-parts/7/reinstall')[0].body).toEqual({
            replacement_source_mode: mode, replacements: [{ replacement_identifier: 'P-42' }],
        });
        expect(Boolean(button('为线边池申请紧急补发回补库存'))).toBe(mode === 'lineside_pool');
    });

    it('补发到账后刷新同一张坏件单，复装来源切换为紧急补发单', async () => {
        let status = 'reissue_requested';
        await mount(<BadPartClosedLoopTab />, { 'GET /quality/bad-parts': () => [{ ...part, status }] });
        const source = () => find('[name="replacement_source_mode"]:checked').value;
        expect(source()).toBe('lineside_pool');
        status = 'reissued';
        await click('刷新');
        expect(source()).toBe('emergency_voucher');
    });

    it.each(['scrapped', 'returned_to_supplier', 'reinspected_ok'])('对隔离实物登记 %s 及处置单号', async (disposition) => {
        let row = part;
        await mount(<BadPartClosedLoopTab />, {
            'GET /quality/bad-parts': () => [row],
            'POST /quality/bad-parts/7/dispose': () => {
                row = { ...row, quarantine_disposition: disposition };
                return row;
            },
        });
        await change('disposition', disposition);
        await change('reference', 'Q-42');
        await click('确认隔离处置');
        expect(calls('POST /quality/bad-parts/7/dispose')[0].body).toEqual({ disposition, reference: 'Q-42', notes: null });
        expect(button('确认隔离处置')).toBeUndefined();
    });

    it.each([
        ['开箱退回供应商', { quarantine_disposition: 'returned_to_supplier' }, true, true],
        ['复检合格回库', { quarantine_disposition: 'reinspected_ok' }, true, false],
        ['已有补发单', { emergency_voucher_id: 30 }, true, false],
        ['整机拆件', { serial_unit_id: 15 }, true, false],
        ['仅有质量权限', {}, false, false],
    ])('已关闭坏件按处置结果、来源和作业权限显示补发入口（%s）', async (_, fields, canOperate, visible) => {
        const row = { ...part, status: 'closed', serial_unit_id: null, emergency_voucher_id: null, quarantine_disposition: 'scrapped', ...fields };
        await mount(<BadPartClosedLoopTab can={(permission) => permission === 'execution.quality' || (canOperate && permission === 'execution.operate')} />, {
            'GET /quality/bad-parts': [row],
        });
        expect(button('发起紧急补发单')).toBeUndefined();
        expect(Boolean(button('发起紧急补发单（已处置待补料）'))).toBe(visible);
    });

    it.each(['quarantined', 'reissue_requested', 'reinstalled'])('平板在 %s 状态仍可处置已隔离实物，处置后隐藏入口', async (status) => {
        const path = 'POST /quality/bad-parts/7/dispose';
        let row = { ...part, status, evidences_count: 0 };
        await mount(<IpqcBadPartPanel />, {
            'GET /quality/bad-parts': () => [row],
            'GET /quality/bad-parts/options': {},
            [path]: ({ body }) => {
                row = { ...row, quarantine_disposition: body.disposition };
                return row;
            },
        });
        expect(Boolean(button('作废坏件单'))).toBe(status !== 'reinstalled');
        await click('隔离区实物处置');
        await click('退回供应商');
        expect(calls(path)[0].body).toEqual({ disposition: 'returned_to_supplier' });
        expect(button('隔离区实物处置')).toBeUndefined();
        expect(button('作废坏件单')).toBeUndefined();
        expect(button('确认作废')).toBeUndefined();
    });

    it('平板按真实 SN 展示坏件，无启用缺陷代码时可按原因登记并作废', async () => {
        await mount(<IpqcBadPartPanel />, {
            'GET /quality/bad-parts': [{ ...part, status: 'registered', serial_no: 'FG-15', evidences_count: 0 }],
            'GET /quality/bad-parts/options': { work_orders: [{ id: 3, order_no: 'WO-03' }], defect_codes: [],
                units: [{ id: 15, serial_no: 'FG-15' }], installed_components: [{ id: 25, identifier: 'P-25' }] },
            'POST /quality/bad-parts': {},
            'POST /quality/bad-parts/7/cancel': {},
        });
        expect(container.textContent).toContain('FG-15');
        expect(container.textContent).not.toContain('整机 #15');
        await click('登记坏件');
        await change('work_order_id', '3');
        await change('unit_id', '15');
        await change('component_id', '25');
        expect(find('[name="defect_code_id"]').required).toBe(false);
        await change('defect_reason', '端子破损');
        await click('确认登记坏件');
        expect(calls('POST /quality/bad-parts')[0].body).toEqual({ work_order_id: 3, unit_id: 15, component_id: 25, defect_reason: '端子破损' });
        await click('作废坏件单');
        await change('reason', '重复登记');
        await click('确认作废');
        expect(calls('POST /quality/bad-parts/7/cancel')[0].body).toEqual({ reason: '重复登记' });
    });

    it('平板为已复装件登记指定工序的复检合格记录', async () => {
        await mount(<IpqcBadPartPanel />, {
            'GET /quality/bad-parts': [{ ...part, status: 'reinstalled', psn: 'PSN-15', eligible_close_evidences: [], close_ipqc_step_no: 2, evidences_count: 0 }],
            'GET /quality/bad-parts/options': {},
            'POST /quality/ipqc': {},
        });
        expect(container.textContent).toContain('PSN-15');
        await change('notes', '外观合格');
        await click('登记 IPQC 复检合格');
        expect(calls('POST /quality/ipqc')[0].body).toEqual({ unit_id: 15, step: 2, passed: true, notes: '外观合格' });
    });

    it('展开照片后以表单文件上传并展示可预览的证据', async () => {
        const photos = [];
        await mount(<BadPartClosedLoopTab />, {
            'GET /quality/bad-parts': [part],
            'GET /quality/bad-parts/7/evidences': () => photos,
            'POST /quality/bad-parts/7/evidences': () => {
                photos.push({ id: 2, download_url: '/api/mes/v1/quality/bad-parts/7/evidences/2' });
                return photos[0];
            },
        });
        await click('坏件照片（0）');
        const input = find('input[type="file"][name="photo"]');
        expect(input.accept).toContain('image/jpeg');
        const file = new File(['sample'], '划伤.jpg', { type: 'image/jpeg' });
        Object.defineProperty(input, 'files', { value: [file], configurable: true });
        await act(async () => input.dispatchEvent(new Event('change', { bubbles: true })));
        expect(calls('POST /quality/bad-parts/7/evidences')[0].body.get('photo').name).toBe(file.name);
        expect(find('img[alt="坏件照片 1"]').getAttribute('src')).toBe(photos[0].download_url);
    });
});

describe('冻结与返工', () => {
    it('只有允许让步的冻结能签署让步放行，审批号和原因均绑定本次签署', async () => {
        const busy = vi.fn();
        await mount(<IpqcReworkVerifyPanel onBusyChange={busy} />, {
            'GET /quality/holds': [{ ...hold, allow_concession: true }, { ...hold, id: 9, allow_concession: false }],
            'POST /quality/holds/clear/signature': { challenge: 'ok', methods: ['pin'], expires_at: new Date(Date.now() + 60000).toISOString() },
        });
        expect(button('让步放行', find('[aria-label="冻结 #9"]'))).toBeUndefined();
        await click('让步放行');
        expect(busy).toHaveBeenLastCalledWith(true);
        await change('reason', '已审批');
        await change('concession_ref', 'CON-789');
        await click('进入签署');
        expect(calls('POST /quality/holds/clear/signature')[0].body).toEqual({
            unit_id: 15, hold_id: 8, disposition: 'concession', reason: '已审批', concession_ref: 'CON-789',
        });
        expect(container.textContent).toContain('让步审批单号 · CON-789');
    });

    it('平板活动冻结与返工卡片分区展示冻结信息与返工单标题键值', async () => {
        await mount(<IpqcReworkVerifyPanel onBusyChange={vi.fn()} />, {
            'GET /quality/holds': [{
                ...hold,
                id: 5,
                serial: 'CDU125-2612-0007',
                order_no: 'WO-202612-125-03',
                kind: 'process_inspection',
                step_no: 80,
                step_name: '气密试验',
                reason: '二次侧压降 0.03 MPa 超出工艺标准 (<=0.02 MPa)',
                guidance_stage: 'awaiting_reinspection',
                guidance_text: '请从R125-04 管路模组安装开始复检。',
                rework: {
                    id: 5,
                    status: 'awaiting_retest',
                    target_step: 60,
                    target_step_name: '管路模组安装',
                    test_step: 80,
                    test_step_name: '气密试验',
                    claimed_by: 1,
                    claimed_by_name: '张师傅',
                    handover_count: 1,
                    reason: '需拆检二次侧管路卡箍并更换密封件',
                },
            }],
        });
        const card = find('[aria-label="冻结 #5"]');
        const holdSec = card.querySelector('[aria-label="冻结信息"]');
        const reworkSec = card.querySelector('[aria-label="返工单 #5"]');
        expect(holdSec).toBeTruthy();
        expect(reworkSec).toBeTruthy();
        expect([...holdSec.querySelectorAll('dt')].map((node) => node.textContent)).toEqual(['冻结来源', '不合格原因']);
        expect(holdSec.textContent).toContain('WO-202612-125-03');
        expect(holdSec.textContent).toContain('工序 80 · 气密试验');
        expect(holdSec.textContent).toContain('二次侧压降 0.03 MPa 超出工艺标准 (<=0.02 MPa)');
        expect([...reworkSec.querySelectorAll('dt')].map((node) => node.textContent)).toEqual(['返工路径', '交接状态', '返工原因']);
        expect(reworkSec.querySelector('.ipqc-route-pill').textContent).toContain('返工 工序 60 · 管路模组安装');
        expect(reworkSec.querySelector('.ipqc-route-pill').textContent).toContain('复测 工序 80 · 气密试验');
        expect(reworkSec.textContent).toContain('签收人');
        expect(reworkSec.textContent).toContain('张师傅');
        expect(reworkSec.textContent).toContain('已交接 1 次');
        expect(reworkSec.textContent).toContain('需拆检二次侧管路卡箍并更换密封件');
    });

    it('终检打回超限时保留工序与打回原因，补填超限返工原因后才可重试', async () => {
        const path = 'POST /quality/fqc/reject';
        await mount(<FqcQueueTab />, {
            'GET /quality/fqc-queue': [{ card_id: 2, unit_id: 15, sn: 'SN-15', work_order_id: 3 }],
            'GET /orders/3/traveler': { steps: [{ number: 1, state: 'completed' }, { number: 2, state: 'completed' }] },
            [path]: ({ body }) => body.max_rework_override_reason ? { rework_id: 11 }
                : Response.json({ code: 'MAX_REWORK_LIMIT_REACHED' }, { status: 422 }),
        });
        await click('签署 FQC 放行');
        await click('FQC 不合格 / 打回返工');
        await change('target_step', '2');
        await change('reason', '铭牌不符');
        await click('确认打回返工');
        const original = { unit_id: 15, target_step: 2, reason: '铭牌不符', recheck_scope: 'full_downstream' };
        expect(calls(path)[0].body).toEqual(original);
        expect(find('.mes-alert--warning').textContent).toContain('已达到返工次数上限');
        expect(find('[name="max_rework_override_reason"]').required).toBe(true);
        await click('确认打回返工');
        expect(calls(path)).toHaveLength(1);
        await change('max_rework_override_reason', ' 需重新铆接铭牌 ');
        await click('确认打回返工');
        expect(calls(path)[1].body).toEqual({ ...original, max_rework_override_reason: '需重新铆接铭牌' });
        expect(container.textContent).toContain('整机 SN-15 已打回返工');
    });

    it.each([
        ['改派他人', 'reassign', { target_user_id: 6 }],
        ['释放签收（退回待认领）', 'release-claim', {}],
    ])('从活动冻结行%s并保留返工单及整机上下文', async (label, command, extra) => {
        const path = 'POST /quality/rework/' + command;
        const rework = { id: 9, status: 'claimed', claimed_by: 5, claimed_by_name: '甲' };
        await mount(<HoldsReworkTab can={(permission) => permission === 'execution.quality'} />, {
            'GET /quality/holds': () => ok([{ ...hold, guidance_stage: 'repair_rework', rework }], {
                rework_operators: [{ id: 5, name: '甲' }, { id: 6, name: '乙' }],
            }),
            [path]: {},
        });
        await click(label);
        if (command === 'reassign') {
            expect(values(find('[name="target_user_id"]'))).toEqual(['', '6']);
            await change('target_user_id', '6');
        }
        await change('reason', '换班交接');
        await click(find('dialog button[type="submit"]'));
        expect(calls(path)[0].body).toEqual({ unit_id: 15, rework_id: 9, reason: '换班交接', ...extra });
        expect(calls('GET /quality/holds')).toHaveLength(2);
    });

    it.each(['电脑', '平板'])('%s端普通抽检既可直接解冻，也可按当前工序发起返工', async (device) => {
        await mount(device === '电脑' ? <HoldsReworkTab /> : <IpqcReworkVerifyPanel onBusyChange={vi.fn()} />, {
            'GET /quality/holds': [{ ...hold, guidance_stage: 'ready_to_clear', can_open_rework: true,
                can_standard_clear: true, route_steps: [{ number: 1, name: '装配' }],
                defect_code: { ...defect, severity: 'critical' } }],
        }, '/quality?tab=holds&severity=severe');
        if (device === '电脑') {
            expect(calls('GET /quality/holds')[0].query.severity).toBe('severe');
            expect(container.textContent).toContain('致命');
        }
        expect(button('签字解冻').disabled).toBe(false);
        await click('发起返工');
        expect(find('[name="step"]').value).toBe('1');
        expect(find('[name="test_step"]').value).toBe('1');
    });

    it('达到次数上限时保留原返工表单，补填超限原因后再提交', async () => {
        const path = 'POST /quality/rework';
        await mount(<HoldsReworkTab />, {
            'GET /quality/holds': [{ ...hold, guidance_stage: 'open_rework', route_steps: [{ number: 1, name: '装配' }] }],
            [path]: ({ body }) => body.max_rework_override_reason ? { rework_id: 11 }
                : Response.json({ code: 'MAX_REWORK_LIMIT_REACHED', message: '已达到返工次数上限', max_rework_count: 3,
                    errors: { max_rework_override_reason: ['本台已达到 3 次返工上限，请填写超限返工原因。'] } }, { status: 422 }),
        });
        await click('发起返工');
        await change('reason', '更换接头');
        await click(find('dialog button[type="submit"]'));
        const original = { serial: 'SN-15', step: 1, test_step: 1, reason: '更换接头', recheck_scope: 'full_downstream' };
        expect(calls(path)[0].body).toEqual(original);
        expect(container.textContent).toContain('已达到返工次数上限');
        expect(container.textContent).toContain('本台已达到 3 次返工上限');
        expect(find('[name="max_rework_override_reason"]').required).toBe(true);
        await change('max_rework_override_reason', '复检仍有泄漏');
        await click(find('dialog button[type="submit"]'));
        expect(calls(path)[1].body).toEqual({ ...original, max_rework_override_reason: '复检仍有泄漏' });
        expect(container.textContent).toContain('发起返工完成');
    });

    it('无需搜索报废整机即可处理待判定拆回件', async () => {
        await mount(<HoldsReworkTab />, {
            'GET /quality/holds': () => ok([], { pending_recoveries: [
                { id: 19, binding_id: 22, identifier: 'REC-22', serial_no: 'SN-15', order_no: 'WO-3', removed_at: '2026-01-03T08:00:00Z' },
            ] }),
        });
        const table = find('table[aria-label="待判定拆回件"]');
        expect(table.textContent).toContain('REC-22');
        expect(button('质量放行回库', table)).toBeTruthy();
        expect(button('报废拒收', table)).toBeTruthy();
        expect(requests.map((request) => request.key)).toEqual(['GET /quality/holds']);
    });
});

it('平板质量工作台切换三个页签，巡检 NG 冻结只允许选择已启用的缺陷代码', async () => {
    const previousTitle = document.title;
    const ticket = { unit_id: 15, sn: 'SN-15', psn: 'SN-15', order_no: 'WO-3', step_no: 1, step_name: '装配',
        cycle: 2, station_id: 8, queue_state: 'ipqc_ng', total_ipqc: 1, completed_ipqc: 1 };
    const ref = { action_id: 'check', item_id: 'surface' };
    const inspection = {
        sheets: [{ id: 'check', parameters: { title: '外观检验', sign_policy: 'none', items: [
            { id: 'surface', label: '外观', type: 'boolean', ipqc_verify: true, photo_policy: 'none' },
        ] } }],
        items: [{ ...ref, verdict: 'ok', text_value: 'true' }], ipqc_items: [{ ...ref, verdict: 'ng', text_value: 'false' }],
        evidences: [], signatures: [], gate: { ng_items: [], ng_ipqc_items: [ref], missing_ipqc_items: [], missing_photos: [] },
    };
    await mount(<AuthProvider><IpqcTabletPage /></AuthProvider>, {
        'GET /me': { id: 5, name: '巡检员', roles: ['quality'], permissions: ['execution.quality'] },
        'GET /quality/ipqc-queue': [ticket],
        'GET /quality/bad-parts': [],
        'GET /quality/bad-parts/options': { work_orders: [] },
        'GET /quality/holds': [],
        'GET /quality/ipqc-units/15': () => ({ unit: { ...ticket, id: 15 }, unit_id: 15, release: 9, step: 1,
            steps: [ticket], active_step: { ...ticket, inspection } }),
        'GET /orders/units/15/shortages': [{ id: 7, kind: 'deferred_sn' }],
        'GET /quality/defect-codes': [defect, { ...defect, id: 5, is_active: false }],
        'POST /orders/units/15/inspection/ng-hold': () => {
            ticket.queue_state = 'held';
            return { hold_id: 3 };
        },
    });
    expect(document.title).toBe('平板质量工作台 · AxisOne Skip 生产执行系统');
    const tabs = [...container.querySelectorAll('[role="tablist"][aria-label="平板质量工作台"] [role="tab"]')];
    expect(tabs.map((tab) => tab.textContent)).toEqual(['过程巡检 IPQC', '坏件隔离与拍照', '返工复检与放行']);
    await click(tabs[1]);
    expect(find('[role="tabpanel"]:not([hidden])').textContent).toContain('登记坏件');
    await click(tabs[2]);
    expect(find('[role="tabpanel"]:not([hidden])').textContent).toContain('待判定拆回件');
    await click(tabs[0]);
    await click(find('.ipqc-ticket'));
    expect(container.textContent).toContain('本台仍有未关闭的欠料或待补录 SN');
    await click('一键 NG 冻结');
    expect(calls('GET /quality/defect-codes')[0].query).toEqual({ is_active: '1' });
    const select = find('dialog [name="defect_code_id"]');
    expect(values(select)).toEqual(['', '4']);
    expect(select.checkValidity()).toBe(false);
    await change('defect_code_id', '4');
    await click('确认冻结');
    expect(calls('POST /orders/units/15/inspection/ng-hold')[0].body).toEqual({
        step: 1, cycle: 2, station_id: 8, release: 9, defect_code_id: 4, reason: null,
    });
    expect(container.textContent).not.toContain('PSN SN-15');
    expect(find('a[href="/quality?tab=holds"]')).toBeNull();
    await click('前往冻结与返工');
    expect(tabs[2].getAttribute('aria-selected')).toBe('true');
    await act(async () => root.render(null));
    expect(document.title).toBe(previousTitle);
});

it('批次 SN 补录核对缺码、拦截重复码，手工提交后仅打印本次自动生成的标签', async () => {
    const onSaved = vi.fn();
    const path = '/warehouse/lots/31/serials';
    const lot = { lot_number: 'L-31', material_code: 'P', registered_count: 1, available_registered: 1,
        outstanding_binding: 5, serial_deficit: 4, supplementable_count: 4, serials: [{ serial_no: 'P-0', available: true }] };
    await mount(<LotSerialSupplementModal open lotId={31} onClose={vi.fn()} onSaved={onSaved} />, {
        ['GET ' + path]: lot,
        ['POST ' + path]: ({ body }) => {
            const created = body.serials ?? ['P+3', 'P-4'];
            lot.serials.push(...created.map((serial_no) => ({ serial_no, available: true })));
            lot.registered_count += created.length;
            lot.available_registered += created.length;
            lot.serial_deficit -= created.length;
            lot.supplementable_count -= created.length;
            return { ...lot, created_serials: created };
        },
    });
    expect(find('table[aria-label="已登记零件 SN"]').textContent).toContain('P-0');
    expect(container.textContent).toContain('还缺 4 个 SN');
    await change('serials', 'P-1,P-1');
    expect(button('确认补录').disabled).toBe(true);
    await change('serials', ' P-1\nP-2 ');
    await change('delivery_note_no', 'DN-1');
    await click('确认补录');
    expect(calls('POST ' + path)[0].body).toEqual({ serials: ['P-1', 'P-2'], delivery_note_no: 'DN-1' });
    expect(container.textContent).toContain('还缺 2 个 SN');
    await click('按规则自动生成并打印');
    await change('auto_generate_count', '2');
    await click('确认生成 SN');
    expect(calls('POST ' + path)[1].body).toEqual({ auto_generate_count: 2, delivery_note_no: 'DN-1' });
    expect(onSaved).toHaveBeenCalledTimes(2);
    expect(container.textContent).toContain('已生成 2 个 SN');
    const link = find('a[href*="/serial-labels?"]');
    expect(link.pathname).toBe('/api/mes/v1/warehouse/lots/31/serial-labels');
    expect(new URL(link.href).searchParams.getAll('serials[]')).toEqual(['P+3', 'P-4']);
    expect(container.textContent).not.toContain('还缺');
});
