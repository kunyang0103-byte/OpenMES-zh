// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { AuthProvider, useAuth } from '../lib/auth.jsx';
import MaterialVouchersPage from '../pages/warehouse/MaterialVouchersPage.jsx';
import VoucherErpSyncModal, { VoucherErpHistoryModal } from '../pages/warehouse/VoucherErpSyncModal.jsx';

const base = '/api/mes/v1/warehouse/vouchers';
const path = base + '/21/erp-dispatches';
const lotPath = '/api/mes/v1/warehouse/lots/9/serials';
const json = (data) => Response.json({ ok: true, data });
const failed = (message) => Response.json({ errors: { execution: [message] } }, { status: 422 });
function delayedResponse() {
    let resolve;
    const response = new Promise((done) => { resolve = done; });
    return { response, resolve };
}
const voucher = {
    id: 21, voucher_no: 'ISS-21', voucher_type: 'auto_on_release', status: 'requested', work_order_id: 13,
    work_order: { id: 13, order_no: 'WO-13', planned_qty: 2 }, approval_names: {}, execution_transfers: [],
    lines: [{ id: 31, line_no: 1, material_id: 10, material_code: 'MAT-A', material_name: '泵', material_revision: 'A',
        qty_requested: 2, qty_issued: 0, per_unit_qty: 1, qty_received: 0, available_lots: [], execution_transfers: [] }],
};
const row = {
    external_reference: 'REF-01', material_code: 'MAT-A', material_name: '泵', material_revision: 'A',
    quantity: 2, lot_number: 'LOT-01', matched_line_id: 31, matched_line_no: 1, line_pending_qty: 2, eligible: true,
};
const candidate = {
    group_key: 'erp_voucher_no:OUT-1', label: 'OUT-1', erp_voucher_no: 'OUT-1', match_type: 'suggested',
    erp_job_no: 'JOB-1', can_bind_erp_job: true, rows: [row], total_row_count: 1, eligible_row_count: 1,
};
const batch = {
    id: 51, mode: 'import', match_type: 'suggested', erp_voucher_no: 'OUT-1', erp_job_no: 'JOB-1',
    transfer_count: 1, snapshot_rows: [row], can_rollback: true, synced_at: '2026-12-22T08:00:00Z',
};
const missing = { lot_id: 9, lot_number: 'LOT-01', material_code: 'MAT-A', material_name: '泵',
    missing_count: 1, serial_deficit: 1, registered_count: 1, supplementable_count: 1, serials: [] };
const proto = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
let host;
let root;
let writes;
let reads;
let current;

function Ready() {
    return useAuth().status === 'authenticated' ? <MaterialVouchersPage /> : null;
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    host = document.createElement('div');
    document.body.append(host);
    root = createRoot(host);
    current = { ...voucher };
    reads = [];
    writes = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    for (const name of ['showModal', 'close']) {
        if (proto[name]) Object.defineProperty(HTMLDialogElement.prototype, name, proto[name]);
        else delete HTMLDialogElement.prototype[name];
    }
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function mount(feed = {}, permissions = ['receiving.receive'], missingLots = [], intercept = () => null) {
    vi.stubGlobal('fetch', async (url, options) => {
        const { pathname, search } = new URL(url, location.origin);
        if (options.method === 'POST') {
            const body = JSON.parse(options.body);
            writes.push({ pathname, body });
            const override = intercept(pathname, body);
            if (override) return override;
            if (pathname === path + '/sync') {
                const synced = { ...batch, mode: body.mode };
                current = { ...current, erp_sync_batches: [synced] };
                return json({ ...current, missing_serial_lots: missingLots, sync_batch: synced });
            }
            if (pathname === path + '/rollback') {
                current = { ...current, erp_sync_batches: [{ ...batch, can_rollback: false, rolled_back_at: '2026-12-22T09:00:00Z' }] };
                return json(current);
            }
            if (pathname === lotPath) return json({ ...missing, registered_count: 2, serial_deficit: 0, supplementable_count: 0, created_serials: ['NEW'] });
        }
        reads.push(pathname + search);
        if (pathname === '/api/mes/v1/me') return json({ id: 7, tenant_id: 1, permissions, roles: [] });
        if (pathname === base) return json({ vouchers: [current], counts: {} });
        if (pathname === base + '/21') return json(current);
        if (pathname === lotPath) return json(missing);
        if (pathname === path) return intercept(pathname, search) ?? json({ configured: true, recommended_mode: 'import', voucher_has_erp_jobs: false,
            candidates: [candidate], ...feed });
        throw new Error('未预期的请求 ' + pathname);
    });
    await act(async () => root.render(
        <MotionConfig reducedMotion="always"><MemoryRouter initialEntries={['/warehouse/issues?voucher=21']}>
            <AuthProvider><ToastProvider><Ready /></ToastProvider></AuthProvider>
        </MemoryRouter></MotionConfig>,
    ));
}

const button = (name) => [...host.querySelectorAll('button')].find((node) => node.textContent.trim() === name);

async function click(target) {
    const node = typeof target === 'string' ? button(target) : target;
    expect(node?.disabled).toBe(false);
    await act(async () => node.click());
}

async function change(field, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
        field.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

describe('发料单 ERP 同步', () => {
    it('菜单在左侧展开，窗口变化后能恢复右对齐', async () => {
        await mount();
        const rect = vi.spyOn(button('更多'), 'getBoundingClientRect').mockReturnValue({ left: 12, right: 80 });
        await click('更多');
        const menu = host.querySelector('[role="menu"]');
        expect(menu.style.left).toBe('0px');
        expect(menu.style.right).toBe('auto');
        rect.mockReturnValue({ left: 420, right: 488 });
        await act(async () => window.dispatchEvent(new Event('resize')));
        expect(menu.style.left).toBe('auto');
        expect(menu.style.right).toBe('0px');
    });

    it('双权限有可签批次时仅整单签收为主按钮，勾选后批量发料仍在原位', async () => {
        const transfer = { id: 66, quantity: 1, lot: 'LOT-1', issued_by: 12 };
        current = { ...voucher, execution_transfers: [transfer], lines: [{ ...voucher.lines[0], qty_issued: 1, execution_transfers: [transfer] }] };
        await mount({}, ['receiving.receive', 'execution.material_sign']);
        const header = host.querySelector('.mes-voucher-document header');
        const issue = button('按 N 台套批量发料');
        expect(header.contains(issue)).toBe(true);
        expect([...header.querySelectorAll('.mes-button--primary')]).toEqual([button('一键整单签收')]);
        expect(button('批量签收已选（0）')).toBeUndefined();
        await click(host.querySelector('[aria-label="勾选第 1 行可签批次"]'));
        expect(button('批量签收已选（1）')).toBeDefined();
        expect(button('按 N 台套批量发料')).toBe(issue);
        expect([...header.querySelectorAll('.mes-button--primary')]).toEqual([button('一键整单签收')]);
        await click('更多');
        expect(host.querySelector('[role="menu"]').textContent).not.toContain('按 N 台套批量发料');
    });

    it.each([[0, '按 N 台套批量发料'], [2, '同步 ERP 已发料']])('已发 %i 件时唯一主按钮为 %s', async (issued, action) => {
        current = { ...voucher, lines: [{ ...voucher.lines[0], qty_issued: issued }] };
        await mount();
        const primary = host.querySelectorAll('.mes-voucher-document header .mes-button--primary');
        expect(primary).toHaveLength(1);
        expect(primary[0].textContent.trim()).toBe(action);
    });

    it('分层菜单支持键盘、外部关闭和未发料时的禁用提示', async () => {
        await mount();
        expect(button('一键整单签收')).toBeUndefined();
        expect(button('关闭发料单')).toBeUndefined();
        await click('打印 / 导出');
        expect(host.querySelector('[role="menu"]').querySelectorAll('[role="menuitem"]')).toHaveLength(4);
        expect(button('打印出库单 (PDF)').disabled).toBe(true);
        expect(button('打印出库单 (PDF)').title).toContain('请先完成发料');
        await act(async () => document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' })));
        expect(host.querySelector('[role="menu"]')).toBeNull();
        expect(document.activeElement).toBe(button('打印 / 导出'));
        await click('更多');
        expect(button('登记 ERP 凭证号（手工）')).toBeDefined();
        await act(async () => document.body.click());
        expect(host.querySelector('[role="menu"]')).toBeNull();
    });

    it('无任务号的单一推荐先预览，可绑定任务号并从成功提示回退', async () => {
        await mount();
        await click('同步 ERP 已发料');
        expect(writes).toHaveLength(0);
        expect(host.textContent).toContain('推荐匹配');
        expect(host.textContent).toContain('LOT-01');
        await click([...host.querySelectorAll('label')].find((label) => label.textContent.includes('绑定到本工单')).querySelector('input'));
        await click('确认同步到本单');
        expect(writes).toEqual([{ pathname: path + '/sync', body: {
            group_key: candidate.group_key, external_references: ['REF-01'], mode: 'import', bind_erp_job: true,
        } }]);
        await click('挂错了？一键回退');
        expect(button('确认一键回退').disabled).toBe(true);
        await click('挂错工单/发料单');
        await click('确认一键回退');
        expect(writes[1]).toEqual({ pathname: path + '/rollback', body: { batch_id: 51, reason: '挂错工单/发料单' } });
        expect(host.textContent).toContain('ERP 发料凭据可重新认领');
    });

    it('唯一精确命中自动同步一次，主动展示缺 SN 批次并在补录后刷新', async () => {
        await mount({ candidates: [{ ...candidate, match_type: 'exact' }], auto_sync_candidate_group_key: candidate.group_key },
            ['receiving.receive'], [missing]);
        await click('同步 ERP 已发料');
        expect(writes).toHaveLength(1);
        expect(writes[0].body.bind_erp_job).toBe(false);
        expect(host.textContent).toContain('ERP 同步缺 SN 提醒');
        await click('补录零件 SN');
        await change(host.querySelector('textarea[name="serials"]'), 'NEW');
        await click('确认补录');
        expect(writes[1].pathname).toBe(lotPath);
        expect(host.textContent).toContain('已全部补齐');
        expect(button('查看缺 SN 批次（1 批）')).toBeUndefined();
        expect(reads.filter((item) => item === base + '/21')).toHaveLength(3);
    });

    it('自动同步失败后可手工重试，提交期间保留明细并锁定控件', async () => {
        const retry = delayedResponse();
        const exact = { ...candidate, match_type: 'exact', rows: [{ ...row, quantity: '2.0000', line_pending_qty: '2.0000' }] };
        await mount({ candidates: [exact], auto_sync_candidate_group_key: exact.group_key }, ['receiving.receive'], [],
            (url) => url === path + '/sync' ? (writes.length === 1 ? failed('自动同步失败，请核对后重试') : retry.response) : null);
        await click('同步 ERP 已发料');
        expect(writes).toHaveLength(1);
        expect(host.textContent).toContain('自动同步失败，请核对后重试');
        expect(host.querySelector('table[aria-label="ERP 发料明细预览"]').textContent).not.toContain('2.0000');
        await click('确认同步到本单');
        expect(host.textContent).not.toContain('自动同步失败');
        expect(button('正在同步…').disabled).toBe(true);
        expect(host.querySelector('[aria-label="搜索 ERP 发料单"]').disabled).toBe(true);
        expect(host.querySelector('[aria-label="选择凭据 REF-01"]').disabled).toBe(true);
        expect(host.querySelector('.mes-erp-candidates button').disabled).toBe(true);
        expect(writes).toHaveLength(2);
        expect(writes[1]).toEqual(writes[0]);
        current = { ...voucher, erp_sync_batches: [batch] };
        await act(async () => retry.resolve(json({ ...current, sync_batch: batch })));
        expect(host.textContent).toContain('ERP 发料已同步到本单');
    });

    it('回退失败后重试先清空旧错误，可修改快捷原因', async () => {
        const retry = delayedResponse();
        current.erp_sync_batches = [batch];
        await mount({}, ['receiving.receive'], [], (url) => url === path + '/rollback'
            ? (writes.length === 1 ? failed('回退锁定失败') : retry.response) : null);
        await click('查看 ERP 同步记录与回退');
        await click('一键回退');
        await click('选错 ERP 发料单');
        await click('确认一键回退');
        expect(host.textContent).toContain('回退锁定失败');
        await click('ERP 单据冲红/作废');
        await click('确认一键回退');
        expect(host.textContent).not.toContain('回退锁定失败');
        expect(button('正在回退…').disabled).toBe(true);
        expect(writes.map((item) => item.body.reason)).toEqual(['选错 ERP 发料单', 'ERP 单据冲红/作废']);
        current = { ...voucher, erp_sync_batches: [{ ...batch, can_rollback: false, bound_erp_job_no: 'JOB-1',
            rolled_back_at: '2026-12-22T09:00:00Z', rollback_reason: 'ERP 单据冲红/作废' }] };
        await act(async () => retry.resolve(json(current)));
        await click('更多');
        const history = button('ERP 同步记录 / 挂错回退');
        expect(history.querySelector('.mes-badge')).toBeNull();
        await click(history);
        expect(host.textContent).not.toContain('回退时将解除');
        expect(host.textContent).toContain('系统 · 2026-12-22');
        expect(host.textContent).toContain('回退原因 ERP 单据冲红/作废');
    });

    it.each(['同步', '回退'])('%s提交后弹窗卸载不会触发保存回调', async (action) => {
        const pending = delayedResponse();
        const onSaved = vi.fn();
        const props = { voucher: { ...voucher, erp_sync_batches: [batch] }, onSaved, onClose: vi.fn() };
        vi.stubGlobal('fetch', async (_, options) => options.method === 'POST' ? pending.response
            : json({ configured: true, recommended_mode: 'import', candidates: [candidate] }));
        await act(async () => root.render(<MotionConfig reducedMotion="always">{action === '同步'
            ? <VoucherErpSyncModal {...props} />
            : <VoucherErpHistoryModal {...props} initialBatch={batch} refresh={vi.fn()} />}</MotionConfig>));
        if (action === '回退') await click('挂错工单/发料单');
        await click(action === '同步' ? '确认同步到本单' : '确认一键回退');
        expect(button(action === '同步' ? '正在同步…' : '正在回退…').disabled).toBe(true);
        await act(async () => root.render(null));
        await act(async () => pending.resolve(json({ ...voucher, sync_batch: batch })));
        expect(onSaved).not.toHaveBeenCalled();
    });

    it('首屏读取失败可重试，空结果可清空搜索回到候选列表', async () => {
        let first = true;
        await mount({}, ['receiving.receive'], [], (url, query) => {
            if (url !== path) return null;
            if (first) {
                first = false;
                return failed('只读源读取失败');
            }
            return query ? json({ configured: true, candidates: [] }) : null;
        });
        await click('同步 ERP 已发料');
        expect(host.textContent).toContain('只读源读取失败');
        await click('重试');
        expect(host.textContent).toContain('LOT-01');
        await change(host.querySelector('[aria-label="搜索 ERP 发料单"]'), 'EMPTY');
        await click('搜索');
        expect(host.textContent).toContain('暂无符合条件的未认领 ERP 发料单');
        expect(button('关闭')).toBeDefined();
        await click('清空搜索');
        expect(host.querySelector('[aria-label="搜索 ERP 发料单"]').value).toBe('');
        expect(host.textContent).toContain('LOT-01');
        expect(writes).toHaveLength(0);
    });

    it('多候选支持搜索、占用提示和只提交勾选的合格行', async () => {
        const other = { ...candidate, group_key: 'other', label: 'OUT-2', match_type: 'other', can_bind_erp_job: false,
            other_work_order_no: 'WO-22', rows: [row, { ...row, external_reference: 'REF-02' },
                { ...row, external_reference: 'BAD', eligible: false, ineligible_reason: '版本不一致' }] };
        await mount({ candidates: [candidate, other] });
        await click('同步 ERP 已发料');
        await change(host.querySelector('[aria-label="搜索 ERP 发料单"]'), 'LOT-01');
        await click('搜索');
        expect(reads).toContain(path + '?q=LOT-01');
        await click(host.querySelectorAll('.mes-erp-candidates button')[1]);
        expect(host.textContent).toContain('已关联其他工单 WO-22');
        expect(host.textContent).not.toContain('绑定到本工单');
        expect(host.querySelector('[aria-label="选择凭据 BAD"]').disabled).toBe(true);
        await click(host.querySelector('[aria-label="选择凭据 REF-02"]'));
        await click('确认同步到本单');
        expect(writes[0].body.external_references).toEqual(['REF-01']);
        expect(writes[0].body.group_key).toBe('other');
    });

    it('已发完仅关联凭证，即使存在精确匹配也须确认', async () => {
        await mount({ recommended_mode: 'reconcile', candidates: [{ ...candidate, match_type: 'exact' }] });
        await click('同步 ERP 已发料');
        expect(host.textContent).toContain('不会重复生成发料批次');
        expect(host.querySelector('table[aria-label="ERP 发料明细预览"]').textContent).not.toContain('本单待发量');
        expect(writes).toHaveLength(0);
        await click('确认关联 ERP 凭证');
        expect(writes[0].body.mode).toBe('reconcile');
    });

    it('未配置源可以转到手工登记', async () => {
        await mount({ configured: false, candidates: [] });
        await click('同步 ERP 已发料');
        expect(host.textContent).toContain('请联系管理员配置 ERP 发料只读接口或导入文件');
        expect(host.textContent).not.toMatch(/MES_ERP_|\.env/);
        await click('手工登记 ERP 凭证号');
        expect(host.textContent).toContain('凭证状态');
        expect(writes).toHaveLength(0);
    });

    it('受阻记录显示服务端原因并禁止提交', async () => {
        current.erp_sync_batches = [{ ...batch, match_type: 'global', can_rollback: false, rollback_blocked_reason: '已有退料记录' }];
        await mount();
        await click('更多');
        await click([...host.querySelectorAll('[role="menuitem"]')].find((node) => node.textContent.includes('挂错回退')));
        expect(host.textContent).toContain('已有退料记录');
        expect(button('确认一键回退')).toBeUndefined();
        expect(button('一键回退')).toBeUndefined();
    });

    it('产线签收人员无仓库同步操作', async () => {
        await mount({}, ['execution.material_sign']);
        expect(button('同步 ERP 已发料')).toBeUndefined();
        expect(button('更多')).toBeUndefined();
    });
});
