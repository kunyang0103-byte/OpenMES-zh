// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { MemoryRouter } from 'react-router-dom';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { TerminalPage } from '../pages/terminal/TerminalPage.jsx';

let root;
let container;
let fetcher;

const dialog = HTMLDialogElement.prototype;
const nativeShow = Object.getOwnPropertyDescriptor(dialog, 'showModal');
const nativeClose = Object.getOwnPropertyDescriptor(dialog, 'close');

beforeAll(() => {
    Object.defineProperty(dialog, 'showModal', { configurable: true, value() { this.setAttribute('open', ''); } });
    Object.defineProperty(dialog, 'close', { configurable: true, value() { this.removeAttribute('open'); } });
});

afterAll(() => {
    if (nativeShow) Object.defineProperty(dialog, 'showModal', nativeShow);
    else delete dialog.showModal;
    if (nativeClose) Object.defineProperty(dialog, 'close', nativeClose);
    else delete dialog.close;
});

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    localStorage.clear();
    sessionStorage.clear();
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function stub(handler) {
    fetcher = vi.fn(async (url, options) => {
        const path = new URL(url, location.origin).pathname;
        const response = handler(path, options, new URL(url, location.origin).search);
        if (!response) throw Error('Unexpected request ' + path);
        return response;
    });
    vi.stubGlobal('fetch', fetcher);
}

async function until(read) {
    for (let i = 0; i < 45; i++) {
        const result = read();
        if (result) return result;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw Error('Timed out waiting for element.');
}

async function button(label) {
    return until(() => [...container.querySelectorAll('button')].find((el) => el.textContent.trim().includes(label)));
}

async function click(label) {
    const el = await button(label);
    expect(el.disabled).toBe(false);
    await act(async () => el.click());
}

async function write(selector, value) {
    const el = await until(() => (typeof selector === 'string' ? container.querySelector(selector) : selector));
    await act(async () => {
        const proto = el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, value);
        el.dispatchEvent(new Event('input', { bubbles: true }));
    });
    return el;
}

function inputByLabel(label, scope = container) {
    const lbl = [...scope.querySelectorAll('label')].find((el) => el.textContent.includes(label));
    if (!lbl) return null;
    const forId = lbl.getAttribute('for');
    return lbl.querySelector('input') ?? lbl.control ?? (forId ? document.getElementById(forId) : null);
}

function calls(path) {
    return fetcher.mock.calls.filter(([url]) => new URL(url, location.origin).pathname === path);
}

describe('fixed terminal material sign-off', () => {
    const station = { id: 3, code: 'S03', name: '线边签收台', line_id: 9, line_name: '组装一线' };
    const transferA = {
        transfer_id: 101, voucher_id: 11, voucher_no: 'ISS-202612-AAA', voucher_line_id: 21, line_no: 1,
        work_order_id: 31, order_no: 'WO-1001', material_id: 5, material_code: 'SIM125-M02', material_name: '关键阀体',
        material_revision: 'SIM-A', step_no: 1, uom: '件', lot_number: 'RCV-LOT-1', quantity: 5,
        issued_by_name: '仓管甲', can_sign: true, blocked_reason: null,
    };
    const transferB = {
        ...transferA, transfer_id: 102, voucher_id: 12, voucher_no: 'ISS-202612-BBB', work_order_id: 32, order_no: 'WO-1002',
        lot_number: 'RCV-LOT-2', quantity: 4,
    };

    it('纯签收专员刷卡直入全屏签收台：不请求 work，支持扫发料单定位、一扫即签、核量短签及刷卡离岗', async () => {
        let queuePayload = {
            signer: { user_id: 8, name: '李物料' },
            pending_count: 2,
            vouchers: [
                { id: 11, voucher_no: 'ISS-202612-AAA', voucher_type: 'auto_on_release', status: 'issued', priority: 'urgent', work_order_id: 31, order_no: 'WO-1001', pending_count: 1, signable_count: 1, items: [transferA] },
                { id: 12, voucher_no: 'ISS-202612-BBB', voucher_type: 'auto_on_release', status: 'issued', priority: 'normal', work_order_id: 32, order_no: 'WO-1002', pending_count: 1, signable_count: 1, items: [transferB] },
            ],
            recent_signed: [],
        };
        let sessionState = {
            station,
            worker: { id: 88, user_id: 8, name: '李物料', session_id: 'sign-sess', expires_at: '2099-01-01T00:00:00Z', can_operate: false, can_material_sign: true },
            pending_material_sign_count: 2,
            revision: 5,
            personal_login: false,
        };

        stub((path, options) => {
            if (path === '/station-terminal/session') return Response.json(sessionState);
            if (path === '/station-terminal/material-sign/queue') return Response.json(queuePayload);
            if (path === '/station-terminal/badge') {
                const body = JSON.parse(options.body);
                if (body.code === 'CLERK-BADGE') {
                    sessionState = { ...sessionState, worker: null, pending_material_sign_count: null, revision: 6 };
                    return Response.json({ status: 'left', ...sessionState });
                }
                return Response.json({ status: 'not_badge', ...sessionState });
            }
            if (path === '/station-terminal/material-sign/scan') {
                const body = JSON.parse(options.body);
                if (body.code === 'ISS-202612-AAA') {
                    return Response.json({
                        status: 'voucher_selected', voucher_id: 11, voucher_no: 'ISS-202612-AAA', order_no: 'WO-1001',
                        message: '已锁定发料单 ISS-202612-AAA，可一键整单签收、勾选批量签收，或继续逐批核量签收。',
                        queue: queuePayload,
                    });
                }
                if (body.code === 'RCV-LOT-1' && body.mode === 'quick') {
                    expect(body.voucher_id).toBe(11);
                    queuePayload = {
                        ...queuePayload,
                        pending_count: 1,
                        vouchers: [queuePayload.vouchers[1]],
                        recent_signed: [{ transfer_id: 101, voucher_no: 'ISS-202612-AAA', order_no: 'WO-1001', material_code: 'SIM125-M02', material_revision: 'SIM-A', lot_number: 'RCV-LOT-1', issued_qty: 5, received_qty: 5, uom: '件' }],
                    };
                    return Response.json({
                        status: 'signed', discrepancy: false, message: '已签收 SIM125-M02（SIM-A）× 5 件',
                        signed: { ...transferA, received_qty: 5, signer_name: '李物料' },
                        queue: queuePayload,
                    });
                }
                if (body.code === 'RCV-LOT-2' && body.mode === 'verify' && !body.transfer_id) {
                    return Response.json({ status: 'verify_required', message: '请核对实收数量并确认签收。', transfer: transferB, queue: queuePayload });
                }
                if (body.code === 'RCV-LOT-2' && body.mode === 'verify' && body.transfer_id === 102) {
                    expect(body.quantity).toBe('3');
                    expect(body.discrepancy_reason).toBe('少 1 件');
                    queuePayload = { ...queuePayload, pending_count: 0, vouchers: [] };
                    return Response.json({
                        status: 'signed', discrepancy: true, message: '已差异签收 SIM125-M02（SIM-A）实收 3 / 仓发 4 件',
                        signed: { ...transferB, received_qty: 3, signer_name: '李物料' },
                        queue: queuePayload,
                    });
                }
            }
        });

        await act(async () => root.render(<MotionConfig reducedMotion="always"><MemoryRouter><AuthProvider enabled={false}><TerminalPage /></AuthProvider></MemoryRouter></MotionConfig>));
        await until(() => container.textContent.includes('ISS-202612-AAA'));
        expect(calls('/station-terminal/work')).toHaveLength(0);
        expect(container.textContent).toContain('线边物料签收专台');

        const scanInput = await until(() => container.querySelector('#st-sign-scan-fullscreen'));
        await write(scanInput, 'ISS-202612-AAA');
        await act(async () => scanInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await until(() => container.textContent.includes('已锁定发料单'));
        expect(container.textContent).toContain('勾选批量签收');
        expect(calls('/station-terminal/material-sign/batch-sign')).toHaveLength(0);

        await write(scanInput, 'RCV-LOT-1');
        await act(async () => scanInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await until(() => container.textContent.includes('已签收 SIM125-M02（SIM-A）× 5 件'));

        await click('清除筛选');
        await click('实收有差异 / 核量签收');
        await write(scanInput, 'RCV-LOT-2');
        await act(async () => scanInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await until(() => container.textContent.includes('核量与差异签收确认'));

        await write(inputByLabel('实点签收数量'), '3');
        await write(inputByLabel('差异原因'), '少 1 件');
        await click('确认核量签收');
        await until(() => container.textContent.includes('已差异签收 SIM125-M02（SIM-A）实收 3 / 仓发 4 件'));

        await write(scanInput, 'CLERK-BADGE');
        await act(async () => scanInput.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await until(() => container.textContent.includes('刷卡上岗'));
    });

    it('装配工在岗终端点击「物料签收」临时刷卡签收，不顶掉在岗人员且关闭后清理令牌', async () => {
        let queuePayload = {
            signer: { user_id: 8, name: '李物料' },
            pending_count: 1,
            vouchers: [{ id: 11, voucher_no: 'ISS-202612-AAA', voucher_type: 'auto_on_release', status: 'issued', priority: 'normal', work_order_id: 31, order_no: 'WO-1001', pending_count: 1, signable_count: 1, items: [transferA] }],
            recent_signed: [],
        };
        const opSession = {
            station,
            worker: { id: 12, user_id: 4, name: '王师傅', session_id: 'op-sess', expires_at: '2099-01-01T00:00:00Z', can_operate: true, can_material_sign: false },
            pending_material_sign_count: 1,
            revision: 19,
            personal_login: false,
        };

        stub((path, options) => {
            if (path === '/station-terminal/session') return Response.json(opSession);
            if (path === '/station-terminal/work') return Response.json({ job: null, waiting: '等待扫码作业' });
            if (path === '/station-terminal/material-sign/authorize') {
                expect(JSON.parse(options.body)).toEqual({ badge_code: 'CLERK-001' });
                return Response.json({
                    token: 'MEM-SIGN-TOKEN',
                    signer: { user_id: 8, name: '李物料' },
                    expires_at: '2099-01-01T00:05:00Z',
                    ...queuePayload,
                });
            }
            if (path === '/station-terminal/material-sign/scan') {
                const headers = new Headers(options.headers);
                expect(headers.get('X-Material-Sign-Token')).toBe('MEM-SIGN-TOKEN');
                expect(headers.get('X-Station-Session')).toBe('op-sess');
                queuePayload = { ...queuePayload, pending_count: 0, vouchers: [] };
                return Response.json({
                    status: 'signed', discrepancy: false, message: '已签收 SIM125-M02（SIM-A）× 5 件',
                    signed: { ...transferA, received_qty: 5, signer_name: '李物料' },
                    queue: queuePayload,
                });
            }
        });

        await act(async () => root.render(<MotionConfig reducedMotion="always"><MemoryRouter><AuthProvider enabled={false}><TerminalPage /></AuthProvider></MemoryRouter></MotionConfig>));
        const signBtn = await button('物料签收 (1)');
        expect(signBtn.getAttribute('title')).toBe('仓库→产线整单收料（区别于本站单台装机绑码）');
        await click('物料签收 (1)');
        const modal = await until(() => container.querySelector('dialog[open]'));
        expect(modal.textContent).toContain('物料签收仅确认「仓库 → 产线」整单收料入线边；装机时仍需在工位「物料绑定」中逐台扫码绑定到具体整机 SN。');
        expect(modal.textContent).toContain('不会顶掉当前装配员和工时');

        await write(inputByLabel('扫描物料签收员工牌', modal), 'CLERK-001');
        await click('核验工牌并进入签收');
        await until(() => modal.textContent.includes('ISS-202612-AAA'));
        expect(JSON.stringify(Object.entries(localStorage))).not.toContain('MEM-SIGN-TOKEN');
        expect(sessionStorage.length).toBe(0);

        const modalScan = await until(() => modal.querySelector('#st-sign-scan-modal'));
        await write(modalScan, 'RCV-LOT-1');
        await act(async () => modalScan.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await until(() => modal.textContent.includes('已签收 SIM125-M02（SIM-A）× 5 件'));
        expect(calls('/station-terminal/badge')).toHaveLength(0);

        await click('完成并退出签收');
        await until(() => container.querySelector('dialog[open]') === null);
        expect(container.textContent).toContain('王师傅');
    });

    it('跨单勾选排除冻结批次，重试沿用原操作编号，锁单后可整单签收', async () => {
        const writes = [];
        const blocked = { ...transferA, transfer_id: 103, lot_number: 'LOT-STOP', can_sign: false, blocked_reason: '该批次已停用' };
        const last = { ...transferB, transfer_id: 104, lot_number: 'LOT-LAST' };
        const queue = (a, b) => ({
            vouchers: [
                { id: 11, voucher_no: transferA.voucher_no, order_no: transferA.order_no, items: a },
                { id: 12, voucher_no: transferB.voucher_no, order_no: transferB.order_no, items: b },
            ].filter((voucher) => voucher.items.length),
            pending_count: a.length + b.length, recent_signed: [],
        });
        let current = queue([transferA, blocked], [transferB, last]);
        stub((path, options) => {
            if (path === '/station-terminal/session') return Response.json({
                station, worker: { id: 88, user_id: 8, name: '签收员', session_id: 'batch-session', expires_at: '2099-01-01T00:00:00Z',
                    can_operate: false, can_material_sign: true },
                revision: 5, personal_login: false, pending_material_sign_count: current.pending_count,
            });
            if (path === '/station-terminal/material-sign/queue') return Response.json(current);
            if (path === '/station-terminal/material-sign/batch-sign') {
                writes.push(JSON.parse(options.body));
                if (writes.length === 1) return Response.json({ message: '未收到结果' }, { status: 503 });
                const all = writes.length === 3;
                current = queue([blocked], all ? [] : [last]);
                return Response.json({ status: 'signed', message: all ? '已整单签收' : '已签收两批', queue: current,
                    batch_result: { signed_count: all ? 1 : 2, skipped: [] } });
            }
        });
        await act(async () => root.render(<MotionConfig reducedMotion="always"><MemoryRouter><AuthProvider enabled={false}><TerminalPage /></AuthProvider></MemoryRouter></MotionConfig>));
        const boxes = await until(() => container.querySelectorAll('.st-sign-item input[type=checkbox]').length === 4 && container.querySelectorAll('.st-sign-item input[type=checkbox]'));
        expect(boxes[1].disabled).toBe(true);
        expect(container.textContent).toContain('该批次已停用');
        await act(async () => boxes[0].click());
        await act(async () => boxes[2].click());
        await click('批量签收（2）');
        await click('重试原请求');
        expect(writes[0]).toEqual({ transfer_ids: [101, 102], operation: expect.stringMatching(/^[0-9a-f-]{36}$/i) });
        expect(writes[1]).toEqual(writes[0]);
        await click('ISS-202612-BBB');
        const action = container.querySelector('.st-sign-grid > :last-child header button');
        expect(action.textContent).toContain('一键整单签收');
        await act(async () => action.click());
        expect(writes[2]).toEqual({ voucher_id: 12, operation: expect.any(String) });
        expect(writes[2].operation).not.toBe(writes[1].operation);
        expect(container.textContent).toContain('已整单签收');
    });

    it('兼岗班组长免二次刷卡，签收超时后使用原操作编号重试', async () => {
        const scans = [];
        const leadSession = {
            station,
            worker: { id: 15, user_id: 9, name: '张班长', session_id: 'lead-sess', expires_at: '2099-01-01T00:00:00Z', can_operate: true, can_material_sign: true },
            pending_material_sign_count: 1,
            revision: 22,
            personal_login: false,
        };
        stub((path, options) => {
            if (path === '/station-terminal/session') return Response.json(leadSession);
            if (path === '/station-terminal/material-sign/scan') {
                scans.push(JSON.parse(options.body));
                if (scans.length === 1) return Response.json({ message: '未收到结果' }, { status: 503 });
                return Response.json({ status: 'signed', message: '已签收', replayed: true, signed: transferA });
            }
            if (path === '/station-terminal/work') return Response.json({ job: null, waiting: '等待扫码作业' });
            if (path === '/station-terminal/material-sign/queue') {
                return Response.json({
                    signer: { user_id: 9, name: '张班长' },
                    pending_count: 1,
                    vouchers: [{ id: 11, voucher_no: 'ISS-202612-AAA', voucher_type: 'auto_on_release', status: 'issued', priority: 'normal', work_order_id: 31, order_no: 'WO-1001', pending_count: 1, signable_count: 1, items: [transferA] }],
                    recent_signed: [],
                });
            }
        });

        await act(async () => root.render(<MotionConfig reducedMotion="always"><MemoryRouter><AuthProvider enabled={false}><TerminalPage /></AuthProvider></MemoryRouter></MotionConfig>));
        await click('物料签收 (1)');
        const modal = await until(() => container.querySelector('dialog[open]'));
        await until(() => modal.textContent.includes('ISS-202612-AAA'));
        expect(modal.textContent).toContain('物料签收仅确认「仓库 → 产线」整单收料入线边；装机时仍需在工位「物料绑定」中逐台扫码绑定到具体整机 SN。');
        expect(calls('/station-terminal/material-sign/authorize')).toHaveLength(0);
        const scanner = modal.querySelector('input[id^="st-sign-scan"]');
        await write(scanner, 'RCV-LOT-1');
        await act(async () => scanner.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        await click('重试原请求');
        expect(scans[0].operation).toBeTruthy();
        expect(scans[1]).toEqual(scans[0]);
        expect(modal.textContent).not.toContain('重试原请求');
    });

    it('长发料单号、长批号与跨工序提示采用结构化不拆行布局，完整保留悬浮提示与徽章', async () => {
        const longVoucherNo = 'ISS-202612-01MA6RGFKWWH7XFZJBYY56PWFE';
        const longOrderNo = 'WO-ACC-PREISSUE-001';
        const longLotNo = 'ERP:SZ1:ZYCL::B088001321::20261105';
        const crossStepItem = {
            transfer_id: 201, voucher_id: 21, voucher_no: longVoucherNo, voucher_line_id: 31, line_no: 1,
            work_order_id: 41, order_no: longOrderNo, material_id: 8, material_code: 'B088001321', material_name: '过滤器',
            material_revision: null, tracking_type: 'serial', step_no: 30, issue_step_no: 20, delivery_step_no: 20,
            uom: 'pcs', lot_number: longLotNo, quantity: 2, issued_by_name: '合成仓库收货员',
            can_sign: true, blocked_reason: null,
        };
        const sameStepItem = {
            ...crossStepItem, transfer_id: 202, material_code: 'B088001322', material_name: '密封垫',
            tracking_type: 'batch', step_no: 20, issue_step_no: 20, delivery_step_no: 20,
            material_revision: 'REV-A', lot_number: 'LOT-LOCAL-202612', quantity: 5,
        };
        const leadSession = {
            station,
            worker: { id: 15, user_id: 9, name: 'QA2612 操作员1', session_id: 'lead-layout', expires_at: '2099-01-01T00:00:00Z', can_operate: true, can_material_sign: true },
            pending_material_sign_count: 2,
            revision: 30,
            personal_login: false,
        };

        stub((path) => {
            if (path === '/station-terminal/session') return Response.json(leadSession);
            if (path === '/station-terminal/work') return Response.json({ job: null, waiting: '等待扫码作业' });
            if (path === '/station-terminal/material-sign/queue') {
                return Response.json({
                    signer: { user_id: 9, name: 'QA2612 操作员1' },
                    pending_count: 2,
                    vouchers: [{
                        id: 21, voucher_no: longVoucherNo, voucher_type: 'auto_on_release', status: 'issued', priority: 'normal',
                        work_order_id: 41, order_no: longOrderNo, pending_count: 1, signable_count: 2,
                        items: [crossStepItem, sameStepItem],
                    }],
                    recent_signed: [],
                });
            }
        });

        await act(async () => root.render(<MotionConfig reducedMotion="always"><MemoryRouter><AuthProvider enabled={false}><TerminalPage /></AuthProvider></MemoryRouter></MotionConfig>));
        await click('物料签收 (2)');
        const modal = await until(() => container.querySelector('dialog[open]'));
        await until(() => modal.textContent.includes(longVoucherNo));

        // 左侧待签发料单：单号使用 font-mono + truncate 配完整 title，工单与「待签 N 笔」各自成组防拆散
        const voucherBtn = modal.querySelector('.st-sign-voucher-trigger');
        expect(voucherBtn).toBeTruthy();
        const voucherCode = voucherBtn.querySelector('.st-sign-code');
        expect(voucherCode.textContent).toBe(longVoucherNo);
        expect(voucherCode.getAttribute('title')).toBe(longVoucherNo);
        expect(voucherCode.classList.contains('font-mono')).toBe(true);
        expect(voucherCode.classList.contains('truncate')).toBe(true);

        const voucherOrderKv = voucherBtn.querySelector('.st-sign-kv');
        expect(voucherOrderKv.textContent).toBe(`工单 ${longOrderNo}`);
        expect(voucherOrderKv.getAttribute('title')).toBe(`工单 ${longOrderNo}`);
        expect(voucherOrderKv.querySelector('.st-sign-kv__value').classList.contains('truncate')).toBe(true);

        const voucherCount = voucherBtn.querySelector('.st-sign-voucher-count');
        expect(voucherCount.textContent.trim()).toBe('待签 1 笔');
        expect(voucherCount.classList.contains('whitespace-nowrap')).toBe(true);

        // 右侧待签批次明细：跨工序条目展示胶囊徽章，各键值独立成单元且不再用 ' · ' 串联
        const items = [...modal.querySelectorAll('.st-sign-item')];
        expect(items).toHaveLength(2);

        const [first, second] = items;
        const firstBadges = [...first.querySelectorAll('.st-sign-item__head .mes-badge')].map((el) => el.textContent.trim());
        expect(firstBadges).toEqual(['核心件 · 需绑 SN', '工序 20', '供工序 30 绑码']);
        expect(first.querySelectorAll('.st-sign-item__head .mes-badge.whitespace-nowrap')).toHaveLength(3);

        const firstKvs = [...first.querySelectorAll('.st-sign-kv')];
        const kvTexts = firstKvs.map((el) => el.textContent.trim());
        expect(kvTexts).toEqual([
            '版本 无版本',
            `批次 ${longLotNo}`,
            `发料单 ${longVoucherNo}`,
            `工单 ${longOrderNo}`,
            '仓发 2 pcs',
            '发料人 合成仓库收货员',
        ]);
        expect(firstKvs[1].getAttribute('title')).toBe(`批次 ${longLotNo}`);
        expect(firstKvs[1].querySelector('.st-sign-kv__value').classList.contains('font-mono')).toBe(true);
        expect(firstKvs[1].querySelector('.st-sign-kv__value').classList.contains('truncate')).toBe(true);
        expect(firstKvs[2].getAttribute('title')).toBe(`发料单 ${longVoucherNo}`);
        expect(firstKvs[3].getAttribute('title')).toBe(`工单 ${longOrderNo}`);
        expect(firstKvs[4].classList.contains('whitespace-nowrap')).toBe(true);

        const actions = first.querySelector('.st-sign-item__actions');
        expect(actions.textContent).toContain('2 pcs');
        expect(actions.querySelector('button').classList.contains('whitespace-nowrap')).toBe(true);

        // 同工序非跨工序条目仅展示本工序徽章，不显示「供工序 X 绑码」
        const secondBadges = [...second.querySelectorAll('.st-sign-item__head .mes-badge')].map((el) => el.textContent.trim());
        expect(secondBadges).toEqual(['工序 20']);
        expect(second.textContent).not.toContain('绑码');
    });
});
